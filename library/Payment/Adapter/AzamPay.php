<?php

declare(strict_types=1);

/**
 * AzamPay Payment Gateway Adapter for FOSSBilling.
 *
 * Converted from the AzamPay WHMCS module for FOSSBilling.
 */
class Payment_Adapter_AzamPay implements FOSSBilling\InjectionAwareInterface
{
    private const SANDBOX_CHECKOUT_URL = 'https://sandbox.azampay.co.tz/api/v1/Partner/PostCheckout';
    private const PRODUCTION_CHECKOUT_URL = 'https://checkout.azampay.co.tz/api/v1/Partner/PostCheckout';

    protected ?Pimple\Container $di = null;

    public function __construct(private array $config)
    {
        if (empty($this->config['app_name'])) {
            throw new Payment_Exception(
                'The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing',
                [':pay_gateway' => 'AzamPay', ':missing' => 'App Name'],
                4001
            );
        }

        if (empty($this->config['client_id'])) {
            throw new Payment_Exception(
                'The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing',
                [':pay_gateway' => 'AzamPay', ':missing' => 'Client ID'],
                4001
            );
        }
    }

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public static function getConfig(): array
    {
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => 'Accept mobile money payments (AzamPesa, Airtel Money, Halopesa, TigoPesa) via AzamPay.',
            'logo' => [
                'logo' => 'AzamPay/logo.png',
                'height' => '50px',
                'width' => '50px',
            ],
            'form' => [
                'app_name' => [
                    'text',
                    [
                        'label' => 'App Name:',
                        'description' => 'Enter your AzamPay App Name',
                        'validators' => ['notempty'],
                    ],
                ],
                'client_id' => [
                    'text',
                    [
                        'label' => 'Client ID:',
                        'description' => 'Enter your AzamPay Client ID',
                        'validators' => ['notempty'],
                    ],
                ],
                'vendor_name' => [
                    'text',
                    [
                        'label' => 'Vendor Name (optional):',
                        'description' => 'Defaults to App Name if left blank',
                        'required' => false,
                    ],
                ],
                'language' => [
                    'select',
                    [
                        'multiOptions' => [
                            'en' => 'English',
                            'sw' => 'Swahili',
                        ],
                        'label' => 'Checkout Language:',
                    ],
                ],
            ],
        ];
    }

    /**
     * Generate checkout button / auto-redirect HTML for the invoice page.
     */
    public function getHtml(FOSSBilling\Api\Proxy $api_admin, int $invoice_id, bool $subscription): string
    {
        $invoice = $api_admin->invoice_get(['id' => $invoice_id]);

        $appName = (string) $this->config['app_name'];
        $clientId = (string) $this->config['client_id'];
        $vendorName = !empty($this->config['vendor_name']) ? (string) $this->config['vendor_name'] : $appName;
        $language = !empty($this->config['language']) ? (string) $this->config['language'] : 'en';

        $returnUrl = (string) ($this->config['return_url'] ?? $this->config['redirect_url'] ?? '');
        $failUrl = (string) ($this->config['cancel_url'] ?? $returnUrl);

        $currency = strtoupper((string) ($invoice['currency'] ?? 'TZS'));
        if ($currency === 'TZS') {
            $currency = 'Tsh';
        }

        $items = $this->buildCartItems($invoice);

        $payload = [
            'source' => 'FOSSBilling',
            'VendorName' => $vendorName,
            'ClientId' => $clientId,
            'AppName' => $appName,
            'ExternalId' => (string) $invoice['id'],
            'Language' => $language,
            'Amount' => (string) $invoice['total'],
            'Currency' => $currency,
            'RedirectSuccessURL' => $returnUrl,
            'RedirectFailURL' => $failUrl,
            'Cart' => [
                'Items' => $items,
            ],
        ];

        $checkoutUrl = $this->requestCheckoutUrl($payload);
        $escapedUrl = htmlspecialchars($checkoutUrl, ENT_QUOTES, 'UTF-8');

        return sprintf(
            '<form action="%1$s" method="get" id="azampay_payment_form">'
            . '<button type="submit" class="btn btn-primary">Pay with AzamPay</button>'
            . '</form>'
            . '<script>document.getElementById("azampay_payment_form").submit();</script>',
            $escapedUrl
        );
    }

    /**
     * Process incoming IPN / webhook callback from AzamPay.
     */
    public function processTransaction(FOSSBilling\Api\Proxy $api_admin, int $id, array $data, int $gateway_id): void
    {
        $rawBody = (string) ($data['http_raw_post_data'] ?? '');
        $payload = $rawBody !== '' ? json_decode($rawBody, true) : ($data['post'] ?? []);

        if (!is_array($payload)) {
            throw new Payment_Exception('Invalid AzamPay callback payload.');
        }

        $status = strtolower(trim((string) ($payload['transactionstatus'] ?? '')));
        $transId = trim((string) ($payload['transid'] ?? ''));
        $amount = (float) ($payload['amount'] ?? 0);
        $invoiceId = (int) ($payload['utilityref'] ?? 0);

        if ($invoiceId <= 0 || $transId === '') {
            throw new Payment_Exception('Missing required AzamPay transaction fields (utilityref or transid).');
        }

        if ($this->isDuplicateTransaction($api_admin, $transId, $id)) {
            throw new Payment_Exception('Duplicate AzamPay transaction: :txn', [':txn' => $transId]);
        }

        $invoice = $api_admin->invoice_get(['id' => $invoiceId]);
        $isSuccess = ($status === 'success');

        if ($isSuccess && $amount + 0.0001 < (float) $invoice['total']) {
            $api_admin->invoice_transaction_update([
                'id' => $id,
                'invoice_id' => $invoiceId,
                'txn_id' => $transId,
                'txn_status' => $status,
                'amount' => $amount,
                'currency' => $invoice['currency'],
                'type' => 'payment',
                'status' => 'error',
                'error' => 'Paid amount is less than invoice total.',
            ]);
            throw new Payment_Exception('Paid amount does not match invoice total.');
        }

        $api_admin->invoice_transaction_update([
            'id' => $id,
            'invoice_id' => $invoiceId,
            'txn_id' => $transId,
            'txn_status' => $status !== '' ? $status : 'failed',
            'amount' => $amount,
            'currency' => $invoice['currency'],
            'type' => 'payment',
            'status' => $isSuccess ? 'complete' : 'error',
        ]);

        if ($isSuccess && ($invoice['status'] ?? '') !== 'paid') {
            $api_admin->invoice_mark_as_paid([
                'id' => $invoiceId,
                'execute' => true,
            ]);
        }
    }

    private function buildCartItems(array $invoice): array
    {
        $items = [];
        if (!empty($invoice['lines']) && is_array($invoice['lines'])) {
            foreach ($invoice['lines'] as $line) {
                if (!empty($line['title'])) {
                    $items[] = ['Name' => (string) $line['title']];
                }
            }
        }

        if (empty($items)) {
            $serieNr = ($invoice['serie'] ?? '') . ($invoice['nr'] ?? $invoice['id']);
            $items[] = ['Name' => 'Invoice #' . $serieNr];
        }

        return $items;
    }

    private function requestCheckoutUrl(array $payload): string
    {
        $isTestMode = !empty($this->config['test_mode']);
        $endpoint = $isTestMode ? self::SANDBOX_CHECKOUT_URL : self::PRODUCTION_CHECKOUT_URL;

        $jsonPayload = json_encode($payload);
        if ($jsonPayload === false) {
            throw new Payment_Exception('Failed to encode AzamPay checkout payload.');
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $endpoint,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonPayload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json-patch+json'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $result = curl_exec($curl);
        $curlError = curl_error($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($result === false) {
            throw new Payment_Exception('AzamPay API request failed: :err', [':err' => $curlError]);
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            throw new Payment_Exception(
                'AzamPay API returned HTTP :code: :body',
                [':code' => $httpCode, ':body' => (string) $result]
            );
        }

        $checkoutUrl = trim((string) $result, " \t\n\r\0\x0B\"'");
        $scheme = parse_url($checkoutUrl, PHP_URL_SCHEME);
        if (!filter_var($checkoutUrl, FILTER_VALIDATE_URL) || !in_array($scheme, ['https', 'http'], true)) {
            throw new Payment_Exception('Invalid checkout URL returned by AzamPay.');
        }

        return $checkoutUrl;
    }

    private function isDuplicateTransaction(FOSSBilling\Api\Proxy $api_admin, string $transId, int $currentTxId): bool
    {
        try {
            $result = $api_admin->invoice_transaction_get_list([
                'txn_id' => $transId,
                'per_page' => 5,
            ]);
            if (!empty($result['list']) && is_array($result['list'])) {
                foreach ($result['list'] as $tx) {
                    if ((int) ($tx['id'] ?? 0) !== $currentTxId && ($tx['status'] ?? '') === 'complete') {
                        return true;
                    }
                }
            }
        } catch (Throwable) {
            // If listing is unavailable, allow processing to continue.
        }

        return false;
    }
}
