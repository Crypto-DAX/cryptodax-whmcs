<?php
/**
 * Thin client for the CryptoDAX merchant API (cURL, no WordPress).
 *
 * Same behaviour as the WooCommerce plugin 1.3.0:
 *   request()  -> POST /v1/invoices, returns invoice_id
 *   verify()   -> GET /v1/invoices/{id} + GET /v1/merchant/payment/{id}
 *                 and checks the tx hash against that invoice.
 */

namespace CryptoDAX\WHMCS;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Api
{
    const PAID_STATUSES = array('paid', 'overpaid');

    /** @var string */
    private $apiKey;
    /** @var string */
    private $apiUrl;
    /** @var string */
    private $checkoutUrl;
    /** @var callable|null fn(string $action, $request, $response) */
    private $logger;

    public function __construct($apiKey, $apiUrl = 'https://pay.cryptodax.io/api', $checkoutUrl = 'https://pay.cryptodax.io', $logger = null)
    {
        $this->apiKey      = trim((string) $apiKey);
        $this->apiUrl      = rtrim((string) $apiUrl, '/');
        $this->checkoutUrl = rtrim((string) $checkoutUrl, '/');
        $this->logger      = $logger;
    }

    /**
     * Create an invoice.
     *
     * @return array{ok:bool,code:int,data:mixed,message:string}
     */
    public function request($amount, $orderId, $description, $callbackUrl, $successUrl = '', $cancelUrl = '', $expireMinutes = 30)
    {
        $body = array(
            'amount'         => (string) $amount,
            'currency'       => 'USD',
            'order_id'       => (string) $orderId,
            'description'    => (string) $description,
            'callback_url'   => (string) $callbackUrl,
            'success_url'    => (string) $successUrl,
            'cancel_url'     => (string) $cancelUrl,
            'expire_minutes' => (int) $expireMinutes,
        );
        if ($body['success_url'] === '') {
            unset($body['success_url']);
        }
        if ($body['cancel_url'] === '') {
            unset($body['cancel_url']);
        }

        $r = $this->raw('POST', '/v1/invoices', $body, true, 30);
        if ($r['error']) {
            return array('ok' => false, 'code' => 0, 'data' => null, 'message' => $r['error']);
        }
        if ($r['code'] !== 201 || !is_array($r['data']) || empty($r['data']['invoice_id'])) {
            return array('ok' => false, 'code' => $r['code'], 'data' => $r['data'], 'message' => self::errorMessage($r['code'], $r['data']));
        }
        return array('ok' => true, 'code' => 201, 'data' => $r['data'], 'message' => '');
    }

    /**
     * Verify an invoice.
     *
     * @param string      $invoiceId CryptoDAX invoice id.
     * @param string|null $transId   Optional tx hash that must belong to the invoice.
     * @return array {status, amount?, tx_hash?, tx_hashes?, order_ref?} or {error}
     */
    public function verify($invoiceId, $transId = null)
    {
        $invoice = $this->get('/v1/invoices/' . rawurlencode($invoiceId));
        if (isset($invoice['__error'])) {
            return array('error' => $invoice['__error']);
        }
        $payment = $this->get('/v1/merchant/payment/' . rawurlencode($invoiceId), false);
        if (isset($payment['__error'])) {
            return array('error' => $payment['__error']);
        }

        $txHashes = array();
        $payments = isset($payment['payments']) && is_array($payment['payments']) ? $payment['payments'] : array();
        foreach ($payments as $p) {
            $txs = isset($p['transactions']) && is_array($p['transactions']) ? $p['transactions'] : array();
            foreach ($txs as $tx) {
                if (!empty($tx['tx_hash'])) {
                    $txHashes[] = (string) $tx['tx_hash'];
                }
            }
        }

        $status = isset($invoice['status']) ? (string) $invoice['status'] : '';
        $paid   = in_array($status, self::PAID_STATUSES, true);

        if ($transId !== null && $transId !== '') {
            $matched = in_array((string) $transId, $txHashes, true);
            $txHash  = (string) $transId;
        } else {
            $matched = !empty($txHashes);
            $txHash  = $matched ? end($txHashes) : '';
        }

        if ($paid && !$matched) {
            return array('status' => 'unverified');
        }

        $result = array('status' => $status);
        if ($paid && $matched) {
            $result['amount']    = isset($invoice['amount']) ? $invoice['amount'] : null;
            $result['tx_hash']   = $txHash;
            $result['tx_hashes'] = $txHashes;
            $result['order_ref'] = isset($invoice['order_id']) ? (string) $invoice['order_id'] : null;
        }
        return $result;
    }

    /**
     * Is the key accepted and allowed to use invoices?
     * Reads an invoice that does not exist: 404 = valid, 401/403 = invalid,
     * anything else = unknown (never marks the key invalid).
     *
     * @return array{state:string,code:int,message:string,ms:int}
     */
    public function checkKey()
    {
        if ($this->apiKey === '') {
            return array('state' => 'empty', 'code' => 0, 'message' => '', 'ms' => 0);
        }
        if (strpos($this->apiKey, 'CD') !== 0) {
            return array('state' => 'invalid', 'code' => 0, 'message' => 'CryptoDAX API keys start with "CD".', 'ms' => 0);
        }

        $r = $this->raw('GET', '/v1/invoices/cdxkeycheck000000');
        if ($r['error']) {
            return array('state' => 'unknown', 'code' => 0, 'message' => $r['error'], 'ms' => $r['ms']);
        }
        if ($r['code'] === 404 || ($r['code'] >= 200 && $r['code'] < 300)) {
            return array('state' => 'valid', 'code' => $r['code'], 'message' => '', 'ms' => $r['ms']);
        }
        if ($r['code'] === 401) {
            return array('state' => 'invalid', 'code' => 401, 'message' => self::errorMessage(401, $r['data'], 'Invalid API key'), 'ms' => $r['ms']);
        }
        if ($r['code'] === 403) {
            return array('state' => 'invalid', 'code' => 403, 'message' => self::errorMessage(403, $r['data'], 'Merchant inactive or key lacks the "invoices" scope'), 'ms' => $r['ms']);
        }
        return array('state' => 'unknown', 'code' => $r['code'], 'message' => self::errorMessage($r['code'], $r['data']), 'ms' => $r['ms']);
    }

    /**
     * Is the API reachable? Public endpoint, no key sent.
     *
     * @return array{code:int,ms:int,error:string}
     */
    public function ping()
    {
        $r = $this->raw('GET', '/v1/merchant/payment/cdxping000000', null, false);
        return array('code' => $r['code'], 'ms' => $r['ms'], 'error' => $r['error']);
    }

    /**
     * @return array Invoice data, or ['__error' => message].
     */
    public function getInvoice($invoiceId)
    {
        return $this->get('/v1/invoices/' . rawurlencode($invoiceId));
    }

    public function checkoutUrl($invoiceId)
    {
        return $this->checkoutUrl . '/invoice/' . rawurlencode($invoiceId);
    }

    /**
     * Low-level request.
     *
     * @return array{code:int,body:string,data:mixed,ms:int,error:string}
     */
    public function raw($method, $path, $body = null, $auth = true, $timeout = 15)
    {
        $headers = array('Accept: application/json');
        if ($auth) {
            $headers[] = 'Authorization: Bearer ' . $this->apiKey;
        }

        $ch = curl_init($this->apiUrl . $path);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, (int) $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        $json = null;
        if ($body !== null) {
            $json      = json_encode($body);
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $start = microtime(true);
        $raw   = curl_exec($ch);
        $ms    = (int) round((microtime(true) - $start) * 1000);
        $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err   = $raw === false ? curl_error($ch) : '';
        curl_close($ch);

        $this->log($method . ' ' . $path, $json, $err ? 'ERROR: ' . $err : 'HTTP ' . $code . ' ' . $raw);

        if ($err) {
            return array('code' => 0, 'body' => '', 'data' => null, 'ms' => $ms, 'error' => $err);
        }
        return array('code' => $code, 'body' => (string) $raw, 'data' => json_decode((string) $raw, true), 'ms' => $ms, 'error' => '');
    }

    /**
     * Human-readable error from an API body (Huma or FastAPI shape).
     */
    public static function errorMessage($code, $data, $fallback = '')
    {
        $message = $fallback !== '' ? $fallback : sprintf('HTTP %d', $code);
        if (!is_array($data)) {
            return $message;
        }

        $parts  = array();
        $errors = isset($data['errors']) && is_array($data['errors']) ? $data['errors'] : array();
        foreach ($errors as $err) {
            if (is_array($err) && !empty($err['message'])) {
                $field   = isset($err['location']) ? preg_replace('/^body\./', '', (string) $err['location']) : '';
                $parts[] = ($field ? $field . ': ' : '') . $err['message'];
            }
        }
        if (isset($data['detail']) && is_array($data['detail'])) {
            foreach ($data['detail'] as $err) {
                if (is_array($err) && isset($err['msg'])) {
                    $field   = isset($err['loc']) && is_array($err['loc']) ? end($err['loc']) : '';
                    $parts[] = ($field ? $field . ': ' : '') . $err['msg'];
                }
            }
        }

        $detail = isset($data['detail']) && is_string($data['detail']) ? $data['detail'] : '';
        if ($detail && $parts) {
            return $detail . ' — ' . implode('; ', $parts);
        }
        if ($detail) {
            return $detail;
        }
        if ($parts) {
            return sprintf('HTTP %d — %s', $code, implode('; ', $parts));
        }
        return $message;
    }

    private function get($path, $auth = true)
    {
        $r = $this->raw('GET', $path, null, $auth, 30);
        if ($r['error']) {
            return array('__error' => $r['error']);
        }
        if ($r['code'] < 200 || $r['code'] >= 300) {
            return array('__error' => sprintf('HTTP %d', $r['code']), '__code' => $r['code']);
        }
        if (!is_array($r['data'])) {
            return array('__error' => 'Invalid JSON from CryptoDAX');
        }
        return $r['data'];
    }

    private function log($action, $request, $response)
    {
        if (is_callable($this->logger)) {
            // Never log the key.
            call_user_func($this->logger, $action, $request, $response);
        }
    }
}
