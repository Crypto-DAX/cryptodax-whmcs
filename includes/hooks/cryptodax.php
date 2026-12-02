<?php
/**
 * CryptoDAX background check: on every WHMCS cron run, re-check recent
 * CryptoDAX invoices that are not settled yet, in case a webhook was missed
 * or the client closed the tab after paying.
 *
 * WHMCS cron should run every 5 minutes (System Settings → Automation Settings).
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

add_hook('AfterCronJob', 1, function ($vars) {
    $base = ROOTDIR . '/modules/gateways/cryptodax/lib/';
    if (!file_exists($base . 'Gateway.php')) {
        return;
    }
    require_once ROOTDIR . '/includes/gatewayfunctions.php';
    require_once ROOTDIR . '/includes/invoicefunctions.php';
    require_once $base . 'Api.php';
    require_once $base . 'Store.php';
    require_once $base . 'Gateway.php';

    try {
        // Real WHMCS throws when the module is not activated.
        $params = getGatewayVariables('cryptodax');
    } catch (\Throwable $e) {
        return;
    }
    if (empty($params['type'])) {
        return; // module not activated
    }

    try {
        $gw = new \CryptoDAX\WHMCS\Gateway($params);
        $gw->checkPending();
    } catch (\Throwable $e) {
        logActivity('CryptoDAX background check failed: ' . $e->getMessage());
    }
});
