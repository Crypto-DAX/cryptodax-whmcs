<?php
/**
 * Shared logic for the payment link, the callback file, the cron hook and
 * the admin check page.
 *
 * Flow (same as the WooCommerce plugin):
 *  1. link()      -> creates a CryptoDAX invoice and sends the client to
 *                    https://pay.cryptodax.io/invoice/{id}.
 *  2. callback    -> CryptoDAX POSTs a signed webhook (HMAC-SHA256 of the raw
 *                    body, X-Webhook-Signature). The invoice is then re-checked
 *                    against the API; the webhook body itself is never trusted.
 *  3. cron hook   -> every WHMCS cron run re-checks recent unpaid invoices in
 *                    case a webhook was missed.
 */

namespace CryptoDAX\WHMCS;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Gateway
{
    const MODULE        = 'cryptodax';
    const VERSION       = '1.3.1';
    const DASHBOARD_URL = 'https://pay.cryptodax.io/register';

    /** @var array WHMCS gateway params */
    public $params;

    public function __construct(array $params)
    {
        $this->params = $params;
    }

    /* ---------------- settings ---------------- */

    public function apiKey()
    {
        return trim((string) $this->opt('apiKey'));
    }

    public function webhookSecret()
    {
        return trim((string) $this->opt('webhookSecret'));
    }

    public function apiUrl()
    {
        return $this->opt('apiUrl') !== '' ? $this->opt('apiUrl') : 'https://pay.cryptodax.io/api';
    }

    public function checkoutBase()
    {
        return $this->opt('checkoutUrl') !== '' ? $this->opt('checkoutUrl') : 'https://pay.cryptodax.io';
    }

    public function expireMinutes()
    {
        $m = (int) $this->opt('expireMinutes');
        return max(5, $m ? $m : 30);
    }

    public function debug()
    {
        $v = $this->opt('debug');
        return $v === 'on' || $v === 'yes' || $v === '1' || $v === true;
    }

    public function systemUrl()
    {
        $url = $this->opt('systemurl');
        if ($url === '' && class_exists('\WHMCS\Config\Setting')) {
            $url = (string) \WHMCS\Config\Setting::getValue('SystemURL');
        }
        return rtrim($url, '/') . '/';
    }

    private function opt($k)
    {
        return isset($this->params[$k]) ? (string) $this->params[$k] : '';
    }

    /* ---------------- helpers ---------------- */

    public function api()
    {
        $self = $this;
        return new Api($this->apiKey(), $this->apiUrl(), $this->checkoutBase(), function ($action, $request, $response) use ($self) {
            $self->moduleLog($action, $request, $response);
        });
    }

    /** Module Log (Utilities → Logs → Module Log), only when Debug is on. Secrets are masked. */
    public function moduleLog($action, $request, $response)
    {
        if (!$this->debug() || !function_exists('logModuleCall')) {
            return;
        }
        logModuleCall(self::MODULE, $action, $request, $response, '', array_filter(array($this->apiKey(), $this->webhookSecret())));
    }

    /** Gateway Log (Billing → Gateway Log), always on. */
    public function gatewayLog($data, $status)
    {
        if (function_exists('logTransaction')) {
            $name = isset($this->params['name']) ? $this->params['name'] : self::MODULE;
            logTransaction($name, $data, $status);
        }
    }

    public function callbackUrl($ref = '', $token = '')
    {
        $url = $this->systemUrl() . 'modules/gateways/callback/' . self::MODULE . '.php';
        if ($ref !== '') {
            $url .= '?ref=' . rawurlencode($ref) . '&t=' . rawurlencode($token);
        }
        return $url;
    }

    public function invoiceUrl($whmcsInvoiceId, $flag = '')
    {
        return $this->systemUrl() . 'viewinvoice.php?id=' . (int) $whmcsInvoiceId . ($flag ? '&' . $flag . '=true' : '');
    }

    /** Token for the "Pay now" button: ties the request to this invoice. */
    public function payToken($whmcsInvoiceId)
    {
        return substr(hash_hmac('sha256', 'pay|' . (int) $whmcsInvoiceId, $this->apiKey() . '|cryptodax'), 0, 32);
    }

    /** WHMCS invoice via the internal API: status, balance, total… */
    public function whmcsInvoice($id)
    {
        if (!function_exists('localAPI')) {
            return null;
        }
        $r = localAPI('GetInvoice', array('invoiceid' => (int) $id));
        return isset($r['result']) && $r['result'] === 'success' ? $r : null;
    }

    /* ---------------- key status ---------------- */

    /** @return string valid|invalid|unknown|empty|unchecked */
    public function keyState()
    {
        $key = $this->apiKey();
        if ($key === '') {
            return 'empty';
        }
        $saved = Store::get('key_status', array());
        if (empty($saved['hash']) || !hash_equals($saved['hash'], hash('sha256', $key))) {
            return 'unchecked';
        }
        return (string) $saved['state'];
    }

    public function storeKeyStatus($state, $code = 0, $message = '')
    {
        $key = $this->apiKey();
        Store::set('key_status', array(
            'state'   => (string) $state,
            'code'    => (int) $code,
            'message' => (string) $message,
            'hash'    => $key === '' ? '' : hash('sha256', $key),
            'checked' => time(),
        ));
    }

    /** Run the key check now and remember the result. */
    public function checkKey()
    {
        $r = $this->api()->checkKey();
        $this->storeKeyStatus($r['state'], $r['code'], $r['message']);
        return $r;
    }

    /* ---------------- checkout ---------------- */

    /**
     * Create a CryptoDAX invoice for a WHMCS invoice, or reuse the open one.
     *
     * @param int    $whmcsId     WHMCS invoice id.
     * @param string $usdAmount   Amount in USD (after "Convert To For Processing").
     * @param float  $localAmount Amount in the invoice's own currency (applied on payment).
     * @param string $description Shown on the CryptoDAX payment page.
     * @return array{ok:bool,url?:string,message?:string,code?:int}
     */
    public function createOrReuse($whmcsId, $usdAmount, $localAmount, $description)
    {
        $api   = $this->api();
        $usd   = number_format((float) $usdAmount, 2, '.', '');
        $reuse = $this->reusable($whmcsId, $usd);
        if ($reuse) {
            return array('ok' => true, 'url' => $api->checkoutUrl($reuse['cdx_invoice_id']));
        }

        $attempt = Store::nextAttempt($whmcsId);
        // API accepts only [A-Za-z0-9]: e.g. invoice 42, attempt 1 -> "WH42A1".
        $ref   = 'WH' . (int) $whmcsId . 'A' . $attempt;
        $token = bin2hex(random_bytes(16));
        $cb    = $this->callbackUrl($ref, $token);

        $result = $api->request(
            $usd,
            $ref,
            $description,
            $cb,
            $cb,                                          // buyer comes back through the callback (GET), which re-checks and redirects to the invoice
            $this->invoiceUrl($whmcsId, 'paymentfailed'),
            $this->expireMinutes()
        );

        if (!$result['ok']) {
            if ($result['code'] === 401 || $result['code'] === 403) {
                // Key refused: stop offering the button until the admin fixes it.
                $this->storeKeyStatus('invalid', $result['code'], $result['message']);
            }
            $this->gatewayLog(array('invoice' => $whmcsId, 'ref' => $ref, 'error' => $result['message'], 'http' => $result['code']), 'Invoice creation failed');
            return array('ok' => false, 'message' => $result['message'], 'code' => $result['code']);
        }

        $cdxId = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $result['data']['invoice_id']);
        try {
            Store::insert(array(
                'whmcs_invoice_id' => (int) $whmcsId,
                'cdx_invoice_id'   => $cdxId,
                'order_ref'        => $ref,
                'attempt'          => $attempt,
                'cb_token'         => $token,
                'usd_amount'       => $usd,
                'local_amount'     => number_format((float) $localAmount, 2, '.', ''),
                'last_status'      => '',
                'tx_hash'          => '',
            ));
        } catch (\Exception $e) {
            // Another request created the same attempt a moment ago: use that one.
            $row = Store::latestForInvoice($whmcsId);
            if ($row) {
                return array('ok' => true, 'url' => $api->checkoutUrl($row['cdx_invoice_id']));
            }
            return array('ok' => false, 'message' => 'Could not save the invoice link.', 'code' => 0);
        }

        $this->moduleLog('Invoice created', array('invoice' => $whmcsId, 'ref' => $ref), $cdxId);
        return array('ok' => true, 'url' => $api->checkoutUrl($cdxId));
    }

    /** An open CryptoDAX invoice is reused while it has not expired and the amount is unchanged. */
    private function reusable($whmcsId, $usd)
    {
        $row = Store::latestForInvoice($whmcsId);
        if (!$row || in_array($row['last_status'], Store::FINAL_STATUSES, true)) {
            return null;
        }
        if (abs((float) $row['usd_amount'] - (float) $usd) > 0.004) {
            return null;
        }
        // 2-minute margin so the client isn't sent to an invoice about to expire.
        if (time() > (int) $row['created_at'] + ($this->expireMinutes() - 2) * 60) {
            return null;
        }
        return $row;
    }

    /* ---------------- verification ---------------- */

    /**
     * Check one CryptoDAX invoice against the API and apply the payment.
     *
     * @param array       $row     Row from mod_cryptodax_invoices.
     * @param string|null $txHint  tx hash from the webhook (verified, never trusted).
     * @return string Status as reported by verify(), or our own mismatch flags.
     */
    public function sync(array $row, $txHint = null)
    {
        $last  = (string) $row['last_status'];
        $whmcs = $this->whmcsInvoice($row['whmcs_invoice_id']);

        if ($whmcs && strtolower((string) $whmcs['status']) === 'paid') {
            if (!in_array($last, array('paid', 'overpaid'), true)) {
                Store::update($row['id'], array('last_status' => 'paid'));
            }
            return 'paid';
        }

        if (!Store::lock($row['id'])) {
            return $last;
        }

        try {
            $r = $this->api()->verify($row['cdx_invoice_id'], $txHint);
            if (isset($r['error'])) {
                return $last;
            }
            $status = (string) $r['status'];

            if (in_array($status, Api::PAID_STATUSES, true) && !empty($r['tx_hash'])) {
                // Already flagged for manual review: don't log again every cron run.
                if (in_array($last, array('mismatch', 'amount_mismatch'), true)) {
                    return $last;
                }

                $returnedRef = isset($r['order_ref']) ? (string) $r['order_ref'] : '';
                if ($returnedRef !== '' && $returnedRef !== $row['order_ref']) {
                    $this->gatewayLog(array('invoice' => $row['whmcs_invoice_id'], 'expected_ref' => $row['order_ref'], 'returned_ref' => $returnedRef), 'Reference mismatch — not applied');
                    Store::update($row['id'], array('last_status' => 'mismatch'));
                    return 'mismatch';
                }

                if ($r['amount'] !== null && (float) $r['amount'] + 0.01 < (float) $row['usd_amount']) {
                    $this->gatewayLog(array('invoice' => $row['whmcs_invoice_id'], 'cryptodax_amount' => $r['amount'], 'requested_usd' => $row['usd_amount']), 'Amount below invoice — check manually');
                    Store::update($row['id'], array('last_status' => 'amount_mismatch'));
                    return 'amount_mismatch';
                }

                $tx = preg_replace('/[^A-Za-z0-9:_-]/', '', (string) $r['tx_hash']);

                if (Store::transactionExists($tx)) {
                    Store::update($row['id'], array('last_status' => $status, 'tx_hash' => $tx));
                    return $status;
                }

                $balance = $whmcs ? (float) $whmcs['balance'] : (float) $row['local_amount'];
                $pay     = min((float) $row['local_amount'], $balance);
                if ($pay > 0 && function_exists('addInvoicePayment')) {
                    addInvoicePayment((int) $row['whmcs_invoice_id'], $tx, $pay, 0, self::MODULE);
                }

                $this->gatewayLog(array(
                    'invoice'    => $row['whmcs_invoice_id'],
                    'cryptodax'  => $row['cdx_invoice_id'],
                    'ref'        => $row['order_ref'],
                    'status'     => $status,
                    'tx_hash'    => $tx,
                    'usd'        => $r['amount'],
                    'applied'    => $pay,
                ), 'Success');
                Store::update($row['id'], array('last_status' => $status, 'tx_hash' => $tx));
                return $status;
            }

            if ($status === $last) {
                return $status;
            }

            $labels = array(
                'unverified'     => 'Paid on CryptoDAX but no matching transaction found — not applied',
                'underpaid'      => 'Underpaid — settle it from the CryptoDAX dashboard',
                'partially_paid' => 'Underpaid — settle it from the CryptoDAX dashboard',
                'expired'        => 'Invoice expired',
                'cancelled'      => 'Invoice cancelled',
                'canceled'       => 'Invoice cancelled',
                'failed'         => 'Invoice failed',
            );
            if (isset($labels[$status])) {
                $this->gatewayLog(array('invoice' => $row['whmcs_invoice_id'], 'cryptodax' => $row['cdx_invoice_id'], 'status' => $status), $labels[$status]);
            }

            Store::update($row['id'], array('last_status' => $status));
            return $status;
        } finally {
            Store::unlock($row['id']);
        }
    }

    /** Cron: re-check recent CryptoDAX invoices that are not settled yet. */
    public function checkPending()
    {
        Store::set('cron_last_run', time());
        $n = 0;
        foreach (Store::pending(time() - 2 * 86400) as $row) {
            $this->sync($row);
            $n++;
        }
        return $n;
    }
}
