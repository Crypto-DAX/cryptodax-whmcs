# CryptoDAX Payment Gateway for WHMCS — 1.3.1

Accept BTC, ETH, USDT (TRC-20, ERC-20, BEP-20), TRX, BNB, LTC, DOGE, DASH and more in WHMCS through the CryptoDAX payment gateway. Same behaviour as the WooCommerce plugin 1.3.0.

The client clicks **Pay Now** on the invoice and is sent to the CryptoDAX payment page. CryptoDAX notifies WHMCS with a signed webhook. The payment is applied only after the module re-checks the invoice and its transaction hash against the CryptoDAX API. The webhook body itself is never trusted.

## Requirements

- WHMCS 8.x or 9.x (tested on 9.1.2), PHP 7.4 or later with cURL
- A CryptoDAX merchant account and API key (no KYC): https://pay.cryptodax.io/register
- WHMCS cron running every 5 minutes (recommended)

## Files

```
modules/gateways/cryptodax.php            gateway module
modules/gateways/callback/cryptodax.php   webhook + client return URL
modules/gateways/cryptodax/               library, API check page, logo, whmcs.json (Apps & Integrations card)
includes/hooks/cryptodax.php              background check on every cron run
```

## Installation

Step-by-step guide with screenshots: [English](docs/INSTALL.md) · [Deutsch](docs/INSTALL.de.md) · [العربية](docs/INSTALL.ar.md)


1. Upload the `modules` and `includes` folders to your WHMCS root. They merge with the existing folders.
2. Go to **System Settings → Payment Gateways**, activate **CryptoDAX**, paste the API key and save. The key is checked on save, and a rejected key is not saved.
3. If clients pay in a currency other than USD, set **Convert To For Processing** to **USD**. CryptoDAX invoices are priced in USD.
4. In the CryptoDAX dashboard, open **Profile → Business Information** and set **Storefront Website** to your WHMCS System URL. Payment callbacks are sent only to that domain.
5. Optional: set a webhook secret. Use the same value in the CryptoDAX dashboard and in the gateway settings. The API check page can generate one.
6. In the gateway settings, click **Open API check**, then **Run API check**. **Create test invoice (1 USD)** gives a definite end-to-end answer.

## How it works

| Step | What happens |
|---|---|
| Pay Now | Creates a CryptoDAX invoice (order reference `WH<invoice>A<attempt>`, for example `WH42A1`) and redirects. An open invoice with the same amount is reused until 2 minutes before it expires. |
| Webhook | `X-Webhook-Signature` (HMAC-SHA256 of the raw body) is checked when a secret is set. The invoice is then verified via `GET /v1/invoices/{id}` and `GET /v1/merchant/payment/{id}`. |
| Paid | Status `paid` or `overpaid`, a transaction hash that belongs to the invoice, a matching reference, and an amount not below the requested USD amount → `addInvoicePayment` with the tx hash as the transaction ID. The same tx hash is never applied twice. |
| Client returns | The return URL re-checks the invoice, then opens the invoice with `paymentsuccess` or `paymentfailed`. While confirmations are pending, the invoice page says so. |
| Cron | Every WHMCS cron run re-checks CryptoDAX invoices from the last 2 days that are not settled yet, in case a webhook was missed. |

Problems are written to **Billing → Gateway Log**: reference mismatch, amount below the invoice, paid without a matching transaction, and underpaid. With **Debug log** on, API traffic goes to **Utilities → Logs → Module Log** with keys masked. The admin invoice page shows the CryptoDAX invoice, its status and the tx hash.

## Data

The module creates two tables: `mod_cryptodax_invoices` (links WHMCS invoices to CryptoDAX invoices) and `mod_cryptodax_kv` (last key check, last cron run). It sends the amount, an order reference, a description (`Invoice #42 at <company>`) and a callback URL to CryptoDAX. No client name or email is sent.

## Differences from the WooCommerce plugin

- WHMCS cannot hide a gateway per request. With a missing or rejected key, or a non-USD invoice, the gateway still appears, but the invoice shows a short "temporarily unavailable" or "USD only" message in place of the button.
- Underpaid invoices stay **Unpaid** (WHMCS has no "on hold"). The reason goes to the Gateway Log.
- The key check on save uses WHMCS `_config_validate`. If your WHMCS version does not call it, use the API check page.

## Changelog

= 1.3.1 =
* whmcs.json: name, description, features, logo, category, support links and developer now show on the Apps & Integrations card.
* Fix: the API check page, the callback and the cron hook no longer fail with "Gateway Module Not Activated" while the module is inactive.

= 1.3.0 =
* First WHMCS release, ported from the WooCommerce plugin 1.3.0: key check, API check page, test invoice, signed webhooks, background check, invoice reuse.
