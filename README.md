# AzamPay Payment Adapter for FOSSBilling

This is the FOSSBilling payment gateway adapter converted from the AzamPay WHMCS module.

## Files

- `library/Payment/Adapter/AzamPay.php` — Main FOSSBilling payment adapter (`Payment_Adapter_AzamPay`)
- `library/Payment/Adapter/AzamPay/logo.png` — Gateway logo displayed in FOSSBilling
- `library/Payment/Adapter/AzamPay/btn.svg` — AzamPay button asset

## Installation

1. Copy the `library/` directory into the root directory of your FOSSBilling installation (so `AzamPay.php` resides at `<FOSSBilling>/library/Payment/Adapter/AzamPay.php`).
2. Log in to your FOSSBilling Admin panel and navigate to **System -> Payment Gateways -> New Payment Gateway**.
3. Enable **AzamPay** and configure the settings:
   - **App Name**: Your AzamPay App Name
   - **Client ID**: Your AzamPay Client ID
   - **Vendor Name (optional)**: Defaults to App Name if left blank
   - **Checkout Language**: `English` or `Swahili`
   - **Test Mode**: Toggle FOSSBilling's built-in Test Mode checkbox to switch between AzamPay Sandbox (`sandbox.azampay.co.tz`) and Production (`checkout.azampay.co.tz`).
4. Copy the **IPN / Callback URL** shown on the AzamPay gateway settings page in FOSSBilling (typically `https://yourdomain.com/ipn.php?gateway_id=<ID>`) and configure it as your callback URL in your AzamPay merchant dashboard.

## Notes

- **Currency**: FOSSBilling invoices in `TZS` are automatically mapped to `Tsh` as expected by AzamPay's `Partner/PostCheckout` API.
- **Callback / IPN**: Incoming JSON callbacks (`transactionstatus`, `transid`, `amount`, `utilityref`) are validated against the invoice total and duplicate transaction IDs before marking the invoice as paid.
