<?php
/**
 * CryptoDAX Payment Gateway for WHMCS
 *
 * Accept crypto payments (BTC, ETH, USDT, TRX, BNB, LTC and more) through
 * the CryptoDAX payment gateway. Port of the WooCommerce plugin 1.3.0.
 *
 * Files:
 *   modules/gateways/cryptodax.php            this file
 *   modules/gateways/callback/cryptodax.php   webhook + client return URL
 *   modules/gateways/cryptodax/               library, admin check page, logo
 *   includes/hooks/cryptodax.php              background check on every cron run
 *
 * @see https://cryptodax.io
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/cryptodax/lib/Api.php';
require_once __DIR__ . '/cryptodax/lib/Store.php';
require_once __DIR__ . '/cryptodax/lib/Gateway.php';

use CryptoDAX\WHMCS\Gateway;

function cryptodax_MetaData()
{
    return array(
        'DisplayName'                => 'CryptoDAX',
        'APIVersion'                 => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage'           => false,
    );
}

function cryptodax_config()
{
    $check = '../modules/gateways/cryptodax/check.php';

    $notes  = '<div style="margin:6px 0;padding:10px 12px;border-left:4px solid #d63638;background:#fcf0f1;color:#8a2424;">';
    $notes .= '<strong>Required:</strong> save your WHMCS address (System URL) as <em>Storefront Website</em> in the ';
    $notes .= '<a href="' . Gateway::DASHBOARD_URL . '" target="_blank" rel="noopener noreferrer">CryptoDAX dashboard</a> (Profile → Business Information). ';
    $notes .= 'If the domain does not match, CryptoDAX refuses the payment callback and invoices only update through the background check on each cron run.';
    $notes .= '</div>';
    $notes .= 'Invoices are priced in <strong>USD</strong>. If your clients pay in another currency, set <em>Convert To For Processing</em> below to USD.<br>';
    $notes .= 'No key yet? <a href="' . Gateway::DASHBOARD_URL . '" target="_blank" rel="noopener noreferrer">Create a free CryptoDAX merchant account</a> (no KYC), then create a key in Profile → API Key (it is shown only once).<br>';
    $notes .= '<a href="' . $check . '" target="_blank" class="btn btn-default btn-sm" style="margin-top:6px;">Open API check</a> — tests key, server, currency, webhook URL and the cron check; can create a 1 USD test invoice.';

    return array(
        'FriendlyName' => array(
            'Type'  => 'System',
            'Value' => 'CryptoDAX (Crypto)',
        ),
        'UsageNotes' => array(
            'Type'  => 'System',
            'Value' => $notes,
        ),
        'apiKey' => array(
            'FriendlyName' => 'API key',
            'Type'         => 'password',
            'Size'         => '60',
            'Description'  => 'Starts with "CD". Checked when you save.',
        ),
        'webhookSecret' => array(
            'FriendlyName' => 'Webhook secret (optional)',
            'Type'         => 'password',
            'Size'         => '60',
            'Description'  => 'Same value as in your CryptoDAX webhook settings. Without it every webhook is still re-checked against the API; with it, forged webhooks are rejected right away. The API check page can generate one.',
        ),
        'expireMinutes' => array(
            'FriendlyName' => 'Invoice lifetime (minutes)',
            'Type'         => 'text',
            'Size'         => '5',
            'Default'      => '30',
            'Description'  => 'Minimum 5.',
        ),
        'apiUrl' => array(
            'FriendlyName' => 'API URL',
            'Type'         => 'text',
            'Size'         => '50',
            'Default'      => 'https://pay.cryptodax.io/api',
            'Description'  => 'Change only for the sandbox you received from CryptoDAX support.',
        ),
        'checkoutUrl' => array(
            'FriendlyName' => 'Checkout URL',
            'Type'         => 'text',
            'Size'         => '50',
            'Default'      => 'https://pay.cryptodax.io',
        ),
        'debug' => array(
            'FriendlyName' => 'Debug log',
            'Type'         => 'yesno',
            'Description'  => 'Log API traffic to Utilities → Logs → Module Log (keys are masked).',
        ),
    );
}

/**
 * Check the key when the settings are saved. A rejected key blocks the save;
 * an outage does not.
 */
function cryptodax_config_validate(array $params)
{
    $gw = new Gateway($params);
    if ($gw->apiKey() === '') {
        return;
    }
    $r = $gw->checkKey();
    if ($r['state'] === 'invalid') {
        $msg = 'CryptoDAX rejected this API key (' . $r['message'] . '). Check that you copied the whole key, that it has the "invoices" permission, and that it matches the API URL (live or sandbox).';
        if (class_exists('\WHMCS\Exception\Module\InvalidConfiguration')) {
            throw new \WHMCS\Exception\Module\InvalidConfiguration($msg);
        }
        throw new \Exception($msg);
    }
}

/**
 * Payment button on the invoice page. Clicking it creates (or reuses) a
 * CryptoDAX invoice and sends the client to the CryptoDAX payment page.
 */
function cryptodax_link(array $params)
{
    $gw        = new Gateway($params);
    $invoiceId = (int) $params['invoiceid'];
    $h         = function ($s) {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    };

    if ($gw->apiKey() === '' || $gw->keyState() === 'invalid') {
        return '<div class="alert alert-warning">Crypto payment is temporarily unavailable. Please choose another payment method or contact support.</div>';
    }
    if (strtoupper((string) $params['currency']) !== 'USD') {
        return '<div class="alert alert-warning">Crypto payment is only available for USD amounts. Please contact support.</div>';
    }

    $row     = \CryptoDAX\WHMCS\Store::latestForInvoice($invoiceId);
    $waiting = '';
    if ($row && in_array($row['last_status'], array('confirming', 'processing', 'pending_confirmation'), true)) {
        $waiting = '<p class="text-info">Payment detected — waiting for blockchain confirmations. This invoice updates automatically.</p>';
    } elseif ($row && in_array($row['last_status'], array('underpaid', 'partially_paid'), true)) {
        $waiting = '<p class="text-warning">The crypto payment received is less than the invoice amount. Please contact support.</p>';
    }

    // Button clicked: create or reuse the CryptoDAX invoice, then redirect.
    if (isset($_GET['cryptodax_pay'], $_GET['cdx']) && (int) $_GET['cryptodax_pay'] === $invoiceId
        && hash_equals($gw->payToken($invoiceId), (string) $_GET['cdx'])) {

        $whmcs       = $gw->whmcsInvoice($invoiceId);
        $localAmount = $whmcs ? (float) $whmcs['balance'] : (float) $params['amount'];
        $company     = isset($params['companyname']) ? $params['companyname'] : '';
        $description = trim('Invoice #' . $invoiceId . ($company !== '' ? ' at ' . $company : ''));

        $r = $gw->createOrReuse($invoiceId, $params['amount'], $localAmount, $description);
        if ($r['ok']) {
            if (!headers_sent()) {
                header('Location: ' . $r['url'], true, 302);
                exit;
            }
            return '<p>Redirecting to the CryptoDAX payment page…</p>'
                . '<script>window.location.href=' . json_encode($r['url']) . ';</script>'
                . '<p><a class="btn btn-primary" href="' . $h($r['url']) . '">Continue to payment</a></p>';
        }
        return '<div class="alert alert-danger">Could not start the crypto payment. Please try again or choose another payment method.</div>';
    }

    $label = isset($params['langpaynow']) && $params['langpaynow'] !== '' ? $params['langpaynow'] : 'Pay with crypto';
    $logo  = $gw->systemUrl() . 'modules/gateways/cryptodax/logo.png';

    // GET form: WHMCS auto-submits the first form on the "forwarding to gateway" page.
    $html  = $waiting;
    $html .= '<form method="get" action="' . $h($gw->systemUrl() . 'viewinvoice.php') . '">';
    $html .= '<input type="hidden" name="id" value="' . $invoiceId . '">';
    $html .= '<input type="hidden" name="cryptodax_pay" value="' . $invoiceId . '">';
    $html .= '<input type="hidden" name="cdx" value="' . $h($gw->payToken($invoiceId)) . '">';
    $html .= '<button type="submit" class="btn btn-primary">';
    $html .= '<img src="' . $h($logo) . '" alt="" width="20" height="20" style="width:20px;height:20px;vertical-align:middle;margin-right:6px;border-radius:4px;">';
    $html .= $h($label) . '</button>';
    $html .= '<div class="small text-muted" style="margin-top:6px;">BTC, ETH, USDT, TRX, BNB, LTC and more — secure CryptoDAX checkout.</div>';
    $html .= '</form>';
    return $html;
}

/**
 * Status box on the admin invoice page.
 */
function cryptodax_adminstatusmsg($vars)
{
    $invoiceId = isset($vars['invoiceid']) ? (int) $vars['invoiceid'] : 0;
    if (!$invoiceId) {
        return array();
    }
    $row = \CryptoDAX\WHMCS\Store::latestForInvoice($invoiceId);
    if (!$row) {
        return array();
    }
    $msg = 'CryptoDAX invoice ' . $row['cdx_invoice_id'] . ' (ref ' . $row['order_ref'] . ', ' . $row['usd_amount'] . ' USD) — status: '
        . ($row['last_status'] !== '' ? $row['last_status'] : 'waiting for payment')
        . ($row['tx_hash'] !== '' ? ' — TX ' . $row['tx_hash'] : '');
    $type = in_array($row['last_status'], array('mismatch', 'amount_mismatch', 'unverified', 'underpaid', 'partially_paid'), true) ? 'error' : 'info';
    return array('type' => $type, 'title' => 'CryptoDAX', 'msg' => htmlspecialchars($msg, ENT_QUOTES, 'UTF-8'));
}
