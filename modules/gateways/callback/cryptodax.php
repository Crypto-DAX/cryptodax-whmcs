<?php
/**
 * CryptoDAX callback for WHMCS.
 *
 *   POST  webhook from CryptoDAX (server to server). Signature checked when a
 *         webhook secret is set; the invoice is always re-checked against the
 *         API before a payment is applied. Answers JSON.
 *   GET   the client's browser coming back from the payment page. Re-checks
 *         the invoice, then redirects to viewinvoice.php.
 *
 * URL: /modules/gateways/callback/cryptodax.php?ref=WH42A1&t=<random token>
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../cryptodax/lib/Api.php';
require_once __DIR__ . '/../cryptodax/lib/Store.php';
require_once __DIR__ . '/../cryptodax/lib/Gateway.php';

use CryptoDAX\WHMCS\Gateway;
use CryptoDAX\WHMCS\Store;

function cryptodax_cb_json($code, array $body)
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($body);
    exit;
}

$isPost = isset($_SERVER['REQUEST_METHOD']) && strtoupper($_SERVER['REQUEST_METHOD']) === 'POST';

try {
    $params = getGatewayVariables(Gateway::MODULE);
} catch (\Throwable $e) {
    $params = array(); // WHMCS throws when the module is not activated
}
if (empty($params['type'])) {
    if ($isPost) {
        cryptodax_cb_json(503, array('ok' => false, 'error' => 'module not activated'));
    }
    die('Module Not Activated');
}

$gw    = new Gateway($params);
$ref   = isset($_GET['ref']) ? preg_replace('/[^A-Za-z0-9]/', '', (string) $_GET['ref']) : '';
$token = isset($_GET['t']) ? (string) $_GET['t'] : '';

$txHint = null;
foreach (array('tx_hash', 'trans_id', 'txid') as $field) {
    if (!empty($_REQUEST[$field])) {
        $txHint = preg_replace('/[^A-Za-z0-9:_-]/', '', (string) $_REQUEST[$field]);
        break;
    }
}

if ($isPost) {
    // Raw body: the signature is over the exact bytes, never re-encode it.
    $raw    = (string) file_get_contents('php://input');
    $sig    = isset($_SERVER['HTTP_X_WEBHOOK_SIGNATURE']) ? strtolower(trim((string) $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'])) : '';
    $event  = isset($_SERVER['HTTP_X_WEBHOOK_EVENT']) ? (string) $_SERVER['HTTP_X_WEBHOOK_EVENT'] : '';
    $secret = $gw->webhookSecret();

    if ($secret !== '') {
        $expected = hash_hmac('sha256', $raw, $secret);
        if ($sig === '' || !hash_equals($expected, $sig)) {
            if ($ref !== '') { // skip the API check page's probe
                $gw->gatewayLog(array('ref' => $ref, 'event' => $event, 'body' => $raw), 'Webhook rejected: bad signature');
            }
            cryptodax_cb_json(401, array('ok' => false, 'error' => 'invalid signature'));
        }
    }

    $gw->moduleLog('Webhook ' . $event, $raw, 'ref ' . $ref);

    // tx hash from the payload is only a hint; verify() checks it against the API.
    $payload = json_decode($raw, true);
    if ($txHint === null && is_array($payload) && !empty($payload['payment']['transactions']) && is_array($payload['payment']['transactions'])) {
        $last = end($payload['payment']['transactions']);
        if (is_array($last) && !empty($last['tx_hash'])) {
            $txHint = preg_replace('/[^A-Za-z0-9:_-]/', '', (string) $last['tx_hash']);
        }
    }
}

$row = $ref !== '' ? Store::findByRef($ref) : null;
if (!$row || $token === '' || !hash_equals((string) $row['cb_token'], $token)) {
    if ($isPost) {
        cryptodax_cb_json(404, array('ok' => false));
    }
    header('Location: ' . $gw->systemUrl() . 'clientarea.php', true, 302);
    exit;
}

$status = $gw->sync($row, $txHint);

if ($isPost) {
    cryptodax_cb_json(200, array('ok' => true, 'status' => $status));
}

// Browser return.
if (in_array($status, array('paid', 'overpaid'), true)) {
    $flag = 'paymentsuccess';
} elseif (in_array($status, array('expired', 'cancelled', 'canceled', 'failed'), true)) {
    $flag = 'paymentfailed';
} else {
    $flag = ''; // still confirming: the invoice page shows the waiting message
}
header('Location: ' . $gw->invoiceUrl($row['whmcs_invoice_id'], $flag), true, 302);
exit;
