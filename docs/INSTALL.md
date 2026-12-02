# Installing the CryptoDAX payment gateway in WHMCS

**English** · [Deutsch](INSTALL.de.md) · [العربية](INSTALL.ar.md)

This guide installs and sets up the CryptoDAX crypto payment gateway module (version 1.3.1) in WHMCS. The screenshots come from a real WHMCS installation; important areas are marked with a red frame.

## Requirements

| Item | Value |
| --- | --- |
| WHMCS | 8.x or 9.x (tested on 9.1.2) |
| PHP | 7.4 or later, with the cURL extension |
| Module code | Latest version at [github.com/Crypto-DAX/cryptodax-whmcs](https://github.com/Crypto-DAX/cryptodax-whmcs) |
| CryptoDAX account | Free, no KYC: [pay.cryptodax.io/register](https://pay.cryptodax.io/register) |
| API key | Create it in the CryptoDAX dashboard under **Profile → API Key**. It starts with `CD` and is shown only once. |
| WHMCS cron | Running every 5 minutes (step 5) |

## Step 1: Upload the files to the server

Get the latest version from [github.com/Crypto-DAX/cryptodax-whmcs](https://github.com/Crypto-DAX/cryptodax-whmcs): click **Code → Download ZIP** on the repository page, or run `git clone https://github.com/Crypto-DAX/cryptodax-whmcs.git` on the server. Upload only the `modules` and `includes` folders to the WHMCS root, the folder that contains `init.php` and `configuration.php`. The `docker` and `tests` folders are for development and are not needed on the server. The uploaded folders merge with the existing ones and do not replace any WHMCS file.

| File or folder | Destination on the server | Purpose |
| --- | --- | --- |
| `cryptodax.php` | `modules/gateways/` | The gateway itself |
| `callback/cryptodax.php` | `modules/gateways/callback/` | Webhook and client return URL |
| `cryptodax/` folder | `modules/gateways/cryptodax/` | Library, API check page, logo, `whmcs.json` |
| `hooks/cryptodax.php` | `includes/hooks/` | Re-checks unpaid invoices on every cron run |

The library files must stay inside `modules/gateways/cryptodax/`. WHMCS treats every PHP file placed directly in `modules/gateways/` as a gateway.

![Folder layout after upload](images/01-folder-tree.jpg)

*The green files are the ones you upload from the GitHub repository.*

## Step 2: Activate the module

Since WHMCS 8, gateways are activated from **Apps & Integrations**. While no gateway is active, the **Payment Gateways** page only shows "No Payment Gateways Active".

![Payment Gateways page before activation](images/02-no-gateways.jpg)

1. Go to **System Settings → Apps & Integrations**.
2. Type `CryptoDAX` in the search box at the top right. The **CryptoDAX** card appears with a short description and the PAYMENTS category.
3. Click the card and press **Activate** in the window that opens.
4. After activation the button changes to **Manage**, which takes you to the gateway settings.

![Searching for Apps in System Settings](images/03-settings-apps.jpg)

*In System Settings, search for "Apps" and open the Apps & Integrations card.*

![Wrench menu and Apps & Integrations](images/04-wrench-menu.png)

*Shortcut: wrench icon at the top right → Apps & Integrations.*

![CryptoDAX card before activation](images/05-app-card.jpg)

*The CryptoDAX card before activation. After activation a green Active label appears on it.*

![Details window with the Activate button](images/06-activate.jpg)

*Details window: description, features, version 1.3.1 and the Activate button.*

## Step 3: API key and gateway settings

Go to **System Settings → Payment Gateways** and open the **CryptoDAX (Crypto)** section. Come back here whenever you want to change the settings. Only the API key is required; the other fields already have the right defaults.

| Field | What to enter |
| --- | --- |
| Show on Order Form | Ticked, so clients can see the gateway |
| Display Name | The name clients see, e.g. `Pay with crypto` |
| API key | Your key starting with `CD` |
| Webhook secret | Optional. You can generate one in step 6. |
| Invoice lifetime | Default 30 minutes, minimum 5 |
| API URL and Checkout URL | Leave unchanged, except for the sandbox |
| Debug log | Turn on only while troubleshooting |

Click **Save Changes**. The key is checked with CryptoDAX right away. If CryptoDAX rejects the key, WHMCS refuses to save and shows the reason.

![Gateway settings after Activate](images/07-gateway-settings.jpg)

*After Activate, a Success message and the settings form appear. Enter the API key and click Save Changes.*

If you have more than one currency in WHMCS, a **Convert To For Processing** field also appears in this form. Set it to **USD**, because CryptoDAX invoices are priced in USD. If USD is your only currency, the field is not shown.

## Step 4: System URL and Storefront Website

CryptoDAX sends webhooks only to the domain saved as the Storefront Website in its dashboard. That domain must match the System URL in WHMCS.

1. In WHMCS go to **System Settings → General Settings**, tab **General**, and check **WHMCS System URL**. It must be the full WHMCS address with https, e.g. `https://your-whmcs.com/`.
2. In the CryptoDAX dashboard go to **Profile → Business Information** and enter the WHMCS site address in **Storefront Website**, e.g. `https://your-whmcs.com`. The domain must match the System URL exactly, including whether it has `www`.
3. On the same General Settings page, set **Company Name** to your real company name. It is shown on the CryptoDAX payment page (e.g. "Invoice #42 at Company Name").

![WHMCS System URL field](images/08-system-url.jpg)

*The WHMCS System URL field in General Settings.*

## Step 5: Set up the cron

If the cron has never run, **System Settings → Automation Settings** shows Error and "Last Cron Invocation: Never". Without the cron, a paid invoice stays Unpaid if its webhook does not arrive, and WHMCS's own tasks (creating invoices, suspensions) do not run either.

![Cron status in Automation Settings](images/09-cron-status.jpg)

*Cron never ran: Error and Last Cron Invocation: Never.*

In cPanel open **Cron Jobs** (or run `crontab -e` on the server) and add:

```bash
*/5 * * * * php -q /path/to/whmcs/crons/cron.php
```

Replace `/path/to/whmcs` with the real WHMCS path, e.g. `/home/USER/public_html`. Your host or the cPanel File Manager shows the exact path. After 5 to 10 minutes, Last Cron Invocation should show the time of the run.

## Step 6: API check and test invoice

The API check page verifies all the previous steps at once. Open it with **Open API check** in the gateway settings, or go to `https://your-whmcs.com/modules/gateways/cryptodax/check.php`. The page opens only for a logged-in admin.

![API check page](images/10-api-check.jpg)

*The Run API check button.*

1. Click **Run API check**. The check is read-only and creates no invoice.
2. Every row should be a green ✔. Rows marked ℹ are reminders only.
3. For a definite answer, click **Create test invoice (1 USD)**. A real 1 USD invoice is created and expires after 5 minutes. No money moves unless someone pays it.
4. The webhook secret is optional. To use one, click Generate under **Webhook secret generator** and save the value both in the CryptoDAX dashboard and in the gateway's Webhook secret field.

With a valid key and correct settings, the result looks like the screenshot below: 7 passed and no failures. The Background check warning stays until the cron runs (step 5). If a row shows ✖, the table below tells you which step to go back to.

![API check result with a valid key](images/11-api-check-result.jpg)

*The API key and domain are hidden in this screenshot.*

| Failed row | What to do |
| --- | --- |
| API key or Key permissions | Enter and save a valid key (step 3) |
| Client area | Fixed by saving a valid key |
| Currency | Set Convert To For Processing to USD (step 3) |
| Webhook URL | Exclude the callback path in Cloudflare and the firewall (Troubleshooting) |
| Background check | Set up the cron (step 5) |

## Step 7: Test purchase

For testing, create a product group **Test** with only the CryptoDAX gateway enabled, and a product **CryptoDAX Test** with a one-time price of 1 USD, under **System Settings → Products/Services**. A test purchase then goes like this from the client's side:

1. The client logs in, opens the store (`index.php?rp=/store/test`) and clicks **Order Now**.

![CryptoDAX Test product in the store](images/12-store.jpg)

2. In the cart, the client clicks **Checkout**.

![Cart and Checkout button](images/13-cart.jpg)

3. On the Checkout page, **CryptoDAX (Crypto)** is selected as the payment method. The client clicks **Complete Order**.

![Checkout page with CryptoDAX selected](images/14-checkout.jpg)

*The client's account details and IP address are hidden in this screenshot.*

4. WHMCS creates the invoice and redirects the client to the gateway automatically. If the redirect does not happen, a **Pay Now** button is shown.

![Automatic redirect with the Pay Now button](images/15-redirect.jpg)

5. The CryptoDAX payment page opens: amount 1.00 USD, a 30-minute countdown, and the list of coins and networks. The client picks a coin and pays.

![CryptoDAX payment page](images/16-cryptodax-checkout.jpg)

6. After payment, CryptoDAX shows **Payment complete** and returns the client to the store a few seconds later. In this test, 0.001666 BNB was paid on BSC with order reference WH5A1 (invoice 5, first attempt).

![Payment complete on CryptoDAX](images/17-payment-complete.jpg)

7. The invoice in WHMCS turns **PAID** automatically. The tx hash is recorded as the Reference in the Ledger and the balance is zero.

![Paid invoice with the tx hash in the Ledger](images/18-invoice-paid.jpg)

*The client's details and address are hidden.*

8. In the admin area, **Billing → Gateway Log** shows the payment with the invoice number, CryptoDAX invoice ID, order reference, status paid, tx hash and result **Success**.

![Success entry in the Gateway Log](images/19-gateway-log.jpg)

Test result: the whole flow, from placing the order to the invoice being marked Paid, worked on WHMCS 9.1.2 without any manual step.

## Troubleshooting

| Problem | Solution |
| --- | --- |
| The module does not appear in Apps & Integrations | Make sure `cryptodax.php` is directly inside `modules/gateways/`, not in a subfolder. |
| Saving shows "CryptoDAX rejected this API key" | Copy the whole key again. The key needs the invoices permission and must match the API URL (live or sandbox). |
| Clients see "temporarily unavailable" instead of the button | The key is empty or was rejected. Save a valid key. |
| Clients see "only available for USD" | Set Convert To For Processing to USD. |
| Paid, but the invoice stays Unpaid | Check the Storefront Website (step 4) and that the cron runs (step 5). The reason is recorded in **Billing → Gateway Log**. |
| Gateway Log says "Amount below invoice" or "Reference mismatch" | The payment was deliberately not applied. Check it in the CryptoDAX dashboard and decide manually. |
| Webhooks are rejected with "bad signature" | The webhook secret must be identical in WHMCS and in the CryptoDAX dashboard. |
| Webhook URL shows ✖ in the API check | Cloudflare, a firewall or a cache is probably intercepting `modules/gateways/callback/`. Exclude this path from their rules. |

For more detail, turn on Debug log in the gateway settings and open **Utilities → Logs → Module Log**. API keys are masked in the log.
