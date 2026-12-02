<?php
/**
 * CryptoDAX "API check" page for WHMCS admins.
 *
 * Opened from Setup → Payments → Payment Gateways → CryptoDAX → "Open API check".
 * Uses the SAVED gateway settings, so save first after changing the key.
 *
 *   Run API check        read-only: server, key, currency, visibility, webhook URL, cron
 *   Create test invoice  real 1 USD CryptoDAX invoice that expires after 5 minutes
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/lib/Api.php';
require_once __DIR__ . '/lib/Store.php';
require_once __DIR__ . '/lib/Gateway.php';

use CryptoDAX\WHMCS\Gateway;
use CryptoDAX\WHMCS\Store;

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
if (empty($_SESSION['adminid'])) {
    http_response_code(403);
    die('Please log in to the WHMCS admin area first.');
}

if (empty($_SESSION['cryptodax_csrf'])) {
    $_SESSION['cryptodax_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['cryptodax_csrf'];

function cdx_h($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function cdx_row($label, $status, $detail = '')
{
    return array('label' => $label, 'status' => $status, 'detail' => $detail);
}

try {
    $params = getGatewayVariables(Gateway::MODULE);
} catch (\Throwable $e) {
    $params = array(); // WHMCS throws when the module is not activated
}
$active = !empty($params['type']);
$gw     = new Gateway($params ?: array());
$pdo    = Store::pdo();

/**
 * Read-only checks.
 */
function cdx_run_checks(Gateway $gw, array $params, $active, PDO $pdo)
{
    $checks = array();
    $api    = $gw->api();
    $key    = $gw->apiKey();
    $url    = $gw->apiUrl();

    // 0. Module activated.
    $checks[] = $active
        ? cdx_row('Module', 'ok', 'Activated (version ' . Gateway::VERSION . ').')
        : cdx_row('Module', 'fail', 'Not activated. Activate CryptoDAX in Setup → Payments → Payment Gateways.');

    // 1. Key present / format.
    if ($key === '') {
        $checks[] = cdx_row('API key', 'fail', 'No key saved. Paste the key from your CryptoDAX dashboard and save.');
    } elseif (strpos($key, 'CD') !== 0) {
        $checks[] = cdx_row('API key', 'fail', 'CryptoDAX keys start with "CD". The saved value looks incomplete or wrong.');
    } else {
        $checks[] = cdx_row('API key', 'ok', sprintf('Saved: %s…%s (%d characters)', substr($key, 0, 4), substr($key, -4), strlen($key)));
    }

    // 2. API reachable.
    $scheme = parse_url($url, PHP_URL_SCHEME);
    $ping   = $api->ping();
    if ($ping['error']) {
        $checks[] = cdx_row('API server', 'fail', sprintf('Cannot reach %s from this server: %s', $url, $ping['error']));
    } elseif ($ping['code'] >= 500) {
        $checks[] = cdx_row('API server', 'warn', sprintf('%s answered HTTP %d (server error). Try again in a few minutes.', $url, $ping['code']));
    } else {
        $detail = sprintf('%s reachable (%d ms).', $url, $ping['ms']);
        if ($scheme !== 'https') {
            $detail .= ' Warning: not HTTPS — the key is sent unencrypted.';
        }
        $checks[] = cdx_row('API server', $scheme === 'https' ? 'ok' : 'warn', $detail);
    }

    // 3. Key accepted + invoices scope.
    if ($key !== '' && !$ping['error']) {
        $r = $gw->checkKey();
        if ($r['state'] === 'valid') {
            $checks[] = cdx_row('Key permissions', 'ok', 'Key accepted and allowed to use invoices.');
        } elseif ($r['state'] === 'invalid') {
            $hint = '';
            if ($r['code'] === 403) {
                $hint = 'The key is recognised but may not create invoices. In the CryptoDAX dashboard (Profile → API Key) create a key with the "invoices" permission, or check that the merchant account is active.';
            } elseif ($r['code'] === 401) {
                $hint = 'The key is not known to this API. Copy the whole key again and make sure it belongs to the same environment as the API URL (live vs sandbox).';
            }
            $checks[] = cdx_row('Key permissions', 'fail', trim(sprintf('HTTP %d: %s. %s', $r['code'], $r['message'], $hint)));
        } else {
            $checks[] = cdx_row('Key permissions', 'warn', sprintf('Could not confirm (%s). Use "Create test invoice" for a definite answer.', $r['message']));
        }
    }

    // 4. Currency.
    $currencies = $pdo->query('SELECT id, code, `default` FROM tblcurrencies')->fetchAll(PDO::FETCH_ASSOC);
    $byId       = array();
    $defaultCode = '';
    foreach ($currencies as $c) {
        $byId[(int) $c['id']] = strtoupper($c['code']);
        if ((int) $c['default'] === 1) {
            $defaultCode = strtoupper($c['code']);
        }
    }
    $convertTo = isset($params['convertto']) ? (int) $params['convertto'] : 0;
    $nonUsd    = array_diff(array_values($byId), array('USD'));
    if ($convertTo) {
        $code     = isset($byId[$convertTo]) ? $byId[$convertTo] : '?';
        $checks[] = $code === 'USD'
            ? cdx_row('Currency', 'ok', 'Convert To For Processing = USD, so every client can pay.')
            : cdx_row('Currency', 'fail', sprintf('Convert To For Processing is %s. CryptoDAX invoices are in USD — set it to USD.', $code));
    } elseif (!in_array('USD', $byId, true)) {
        $checks[] = cdx_row('Currency', 'fail', 'There is no USD currency in WHMCS. Add USD (System Settings → Currencies) and set Convert To For Processing to USD.');
    } elseif ($nonUsd) {
        $checks[] = cdx_row('Currency', 'warn', sprintf('Clients billed in %s will not see the crypto button. Set Convert To For Processing to USD to accept them too.', implode(', ', $nonUsd)));
    } else {
        $checks[] = cdx_row('Currency', 'ok', 'USD (default: ' . $defaultCode . ').');
    }

    // 5. Shown to clients?
    $st = $pdo->prepare("SELECT value FROM tblpaymentgateways WHERE gateway = ? AND setting = 'visible'");
    $st->execute(array(Gateway::MODULE));
    $visible = $st->fetchColumn() === 'on';
    $state   = $gw->keyState();
    if (!$visible) {
        $checks[] = cdx_row('Client area', 'warn', 'The gateway is hidden ("Show on Order Form" is off). Clients can only pay if an admin assigns it to the invoice.');
    } elseif ($key === '' || $state === 'invalid') {
        $checks[] = cdx_row('Client area', 'fail', 'Shown, but the Pay button is replaced by "temporarily unavailable" until a valid key is saved.');
    } else {
        $checks[] = cdx_row('Client area', 'ok', 'Shown to clients.');
    }

    // 6. Webhook endpoint answers (loopback).
    $hook = $gw->callbackUrl();
    $ch   = curl_init($hook);
    curl_setopt_array($ch, array(
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => '{}',
        CURLOPT_HTTPHEADER     => array('Content-Type: application/json'),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
    ));
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = $body === false ? curl_error($ch) : '';
    curl_close($ch);
    if ($err) {
        $checks[] = cdx_row('Webhook URL', 'warn', sprintf('This server could not call its own webhook URL %s (%s). Many hosts block loopback calls, so CryptoDAX may still reach it — check the firewall if invoices do not update.', $hook, $err));
    } else {
        $json = json_decode((string) $body, true);
        $checks[] = is_array($json) && array_key_exists('ok', $json)
            ? cdx_row('Webhook URL', 'ok', $hook . ' answers correctly.')
            : cdx_row('Webhook URL', 'fail', sprintf('%s returned HTTP %d without the expected JSON. Is callback/cryptodax.php uploaded? A cache, firewall or Cloudflare rule may be intercepting it.', $hook, $code));
    }

    // 7. Webhook secret.
    $checks[] = $gw->webhookSecret() !== ''
        ? cdx_row('Webhook secret', 'ok', 'Set — forged webhooks are rejected immediately.')
        : cdx_row('Webhook secret', 'info', 'Not set (optional). Webhooks are still re-checked against the API.');

    // 8. Background check (cron hook).
    $last = (int) Store::get('cron_last_run', 0);
    if (!file_exists(ROOTDIR . '/includes/hooks/cryptodax.php')) {
        $checks[] = cdx_row('Background check', 'fail', 'includes/hooks/cryptodax.php is missing. Upload it — it re-checks unpaid invoices on every cron run.');
    } elseif (!$last) {
        $checks[] = cdx_row('Background check', 'warn', 'Has not run yet. It runs with the WHMCS cron (every 5 minutes recommended).');
    } elseif ($last < time() - 15 * 60) {
        $checks[] = cdx_row('Background check', 'warn', sprintf('Last run %d minutes ago — is the WHMCS cron running every 5 minutes?', (int) ((time() - $last) / 60)));
    } else {
        $checks[] = cdx_row('Background check', 'ok', sprintf('Last run %d minutes ago.', (int) ((time() - $last) / 60)));
    }

    // 9. Storefront domain reminder.
    $checks[] = cdx_row('Storefront Website', 'info', sprintf('Must be saved in the CryptoDAX dashboard as %s, or webhooks are refused.', rtrim($gw->systemUrl(), '/')));

    return $checks;
}

$action = isset($_POST['action']) ? (string) $_POST['action'] : '';
$valid  = $action !== '' && isset($_POST['csrf']) && hash_equals($csrf, (string) $_POST['csrf']);
$checks = null;
$test   = null;

if ($valid && $action === 'check') {
    $checks = cdx_run_checks($gw, $params ?: array(), $active, $pdo);
} elseif ($valid && $action === 'test') {
    $api = $gw->api();
    $ref = 'WHTEST' . time();
    $r   = $api->request('1.00', $ref, 'Test invoice from WHMCS settings (safe to ignore)', $gw->callbackUrl(), $gw->systemUrl(), $gw->systemUrl(), 5);
    if ($r['ok']) {
        $gw->storeKeyStatus('valid', 201);
        $id   = (string) $r['data']['invoice_id'];
        $read = $api->getInvoice($id);
        $test = array(
            'ok'      => true,
            'id'      => $id,
            'ref'     => $ref,
            'url'     => $api->checkoutUrl($id),
            'read_ok' => !isset($read['__error']),
            'status'  => isset($read['__error']) ? $read['__error'] : (isset($read['status']) ? $read['status'] : ''),
        );
        $gw->gatewayLog(array('cryptodax' => $id, 'ref' => $ref), 'Test invoice created from the API check page');
    } else {
        if ($r['code'] === 401 || $r['code'] === 403) {
            $gw->storeKeyStatus('invalid', $r['code'], $r['message']);
        }
        $hint = $r['code'] === 403
            ? 'The key may not create invoices. Create a key with the "invoices" permission in the CryptoDAX dashboard (Profile → API Key), paste it in the gateway settings and save.'
            : ($r['code'] === 401 ? 'Key not recognised. Copy the full key again and check live vs sandbox API URL.' : '');
        if ($hint === '' && stripos((string) $r['message'], 'website') !== false) {
            $host = (string) parse_url($gw->systemUrl(), PHP_URL_HOST);
            $hint = sprintf(
                'Your CryptoDAX merchant profile has no Website set, so return URLs are refused. In the CryptoDAX dashboard open Profile and set Website to https://%s (the domain WHMCS runs on), save, then create the test invoice again. Real checkouts fail with the same error until this is set.',
                $host !== '' ? $host : 'your-whmcs-domain'
            );
        }
        $test = array('ok' => false, 'code' => $r['code'], 'message' => $r['message'], 'hint' => $hint);
    }
}

$saved = Store::get('key_status', array());
$icons = array('ok' => '✔', 'warn' => '⚠', 'fail' => '✖', 'info' => 'ℹ');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex">
<title>CryptoDAX — API check</title>
<style>
body { font: 14px/1.5 -apple-system, "Segoe UI", Roboto, sans-serif; background: #f6f7f7; color: #1d2327; margin: 0; padding: 24px; }
.wrap { max-width: 920px; margin: 0 auto; }
h1 { font-size: 22px; display: flex; align-items: center; gap: 10px; }
h1 img { width: 32px; height: 32px; border-radius: 6px; }
.card { background: #fff; border: 1px solid #dcdcde; border-radius: 6px; padding: 16px 20px; margin-bottom: 16px; }
button { font: inherit; padding: 7px 14px; border-radius: 4px; border: 1px solid #2271b1; background: #2271b1; color: #fff; cursor: pointer; }
button.secondary { background: #fff; color: #2271b1; }
table { border-collapse: collapse; width: 100%; }
td { padding: 8px 10px; border-bottom: 1px solid #e2e4e7; vertical-align: top; }
td.i { width: 22px; font-weight: 700; text-align: center; }
td.l { width: 170px; font-weight: 600; }
.ok { color: #008a20; } .warn { color: #996800; } .fail { color: #d63638; } .info { color: #2271b1; }
.box { padding: 10px 12px; border-left: 4px solid; background: #fff; }
.box.ok { border-color: #008a20; } .box.fail { border-color: #d63638; }
code, input.mono { font-family: ui-monospace, Menlo, monospace; word-break: break-all; }
input.mono { width: 100%; max-width: 560px; padding: 6px; }
.muted { color: #646970; }
</style>
</head>
<body>
<div class="wrap">
<h1><img src="logo.png" alt=""> CryptoDAX — API check</h1>

<div class="card">
    <p class="muted">Tests the <strong>saved</strong> gateway settings against the CryptoDAX API. Save first if you changed anything.
    <?php if (!empty($saved['checked'])) : ?>
        <br>Last key check: <?php echo (int) ((time() - (int) $saved['checked']) / 60); ?> minutes ago — <strong><?php echo cdx_h($saved['state']); ?></strong>.
    <?php endif; ?></p>
    <form method="post" style="display:inline">
        <input type="hidden" name="csrf" value="<?php echo cdx_h($csrf); ?>">
        <button name="action" value="check">Run API check</button>
    </form>
    <form method="post" style="display:inline" onsubmit="return confirm('Create a real 1 USD test invoice on CryptoDAX? It expires in 5 minutes.');">
        <input type="hidden" name="csrf" value="<?php echo cdx_h($csrf); ?>">
        <button class="secondary" name="action" value="test">Create test invoice (1 USD)</button>
    </form>
    <p class="muted">The test invoice is real but expires after 5 minutes; nobody is charged unless they pay it. It is the definite proof that checkout will work.</p>
</div>

<?php if ($action !== '' && !$valid) : ?>
<div class="card"><div class="box fail">Session expired — reload the page and try again.</div></div>
<?php endif; ?>

<?php if ($checks !== null) :
    $n = array('ok' => 0, 'warn' => 0, 'fail' => 0, 'info' => 0);
    foreach ($checks as $c) {
        $n[$c['status']]++;
    }
    ?>
<div class="card">
    <p><strong class="<?php echo $n['fail'] ? 'fail' : ($n['warn'] ? 'warn' : 'ok'); ?>"><?php echo (int) $n['ok']; ?> passed, <?php echo (int) $n['warn']; ?> warnings, <?php echo (int) $n['fail']; ?> failed.</strong></p>
    <table>
    <?php foreach ($checks as $c) : ?>
        <tr><td class="i <?php echo cdx_h($c['status']); ?>"><?php echo $icons[$c['status']]; ?></td><td class="l"><?php echo cdx_h($c['label']); ?></td><td><?php echo cdx_h($c['detail']); ?></td></tr>
    <?php endforeach; ?>
    </table>
</div>
<?php endif; ?>

<?php if ($test !== null) : ?>
<div class="card">
    <?php if ($test['ok']) : ?>
    <div class="box ok"><strong class="ok">Test invoice created — the key works for checkout.</strong><br>
        Invoice: <code><?php echo cdx_h($test['id']); ?></code> (<?php echo cdx_h($test['ref']); ?>)<br>
        Payment page: <a href="<?php echo cdx_h($test['url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo cdx_h($test['url']); ?></a><br>
        <?php echo $test['read_ok'] ? 'Status read back: <strong>' . cdx_h($test['status']) . '</strong>' : '<span class="warn">Created, but reading it back failed: ' . cdx_h($test['status']) . '</span>'; ?>
    </div>
    <?php else : ?>
    <div class="box fail"><strong class="fail">CryptoDAX refused the test invoice<?php echo $test['code'] ? ' (HTTP ' . (int) $test['code'] . ')' : ''; ?>:</strong> <?php echo cdx_h($test['message']); ?>
        <?php echo $test['hint'] ? '<br>' . cdx_h($test['hint']) : ''; ?></div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
    <strong>Webhook secret generator</strong>
    <p class="muted">Optional. Generate a value, save it in the CryptoDAX dashboard webhook settings, and paste the same value in the gateway's "Webhook secret" field.</p>
    <input class="mono" id="cdx-secret" readonly placeholder="Click Generate">
    <button type="button" onclick="cdxGen()">Generate</button>
    <button type="button" class="secondary" onclick="cdxCopy(this)">Copy</button>
    <p class="muted">Webhooks are sent to: <code><?php echo cdx_h($gw->callbackUrl()); ?></code> (each invoice adds its own <code>?ref=…&amp;t=…</code>).</p>
</div>
</div>
<script>
function cdxGen() {
    var b = new Uint8Array(32); window.crypto.getRandomValues(b);
    document.getElementById('cdx-secret').value = Array.prototype.map.call(b, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
}
function cdxCopy(btn) {
    var v = document.getElementById('cdx-secret').value; if (!v) { return; }
    navigator.clipboard.writeText(v).then(function () { var t = btn.textContent; btn.textContent = 'Copied ✓'; setTimeout(function () { btn.textContent = t; }, 1500); });
}
</script>
</body>
</html>
