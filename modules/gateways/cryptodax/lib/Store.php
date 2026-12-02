<?php
/**
 * Storage for CryptoDAX invoices linked to WHMCS invoices, plus a small
 * key/value table (key check result, last cron run).
 *
 * WHMCS has no per-invoice meta like WooCommerce orders, so the module keeps
 * its own tables. They are created on first use.
 */

namespace CryptoDAX\WHMCS;

use PDO;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Store
{
    const T_INVOICES = 'mod_cryptodax_invoices';
    const T_KV       = 'mod_cryptodax_kv';

    /** Statuses after which an invoice is not reused or polled any more. */
    const FINAL_STATUSES = array('paid', 'overpaid', 'expired', 'cancelled', 'canceled', 'failed', 'mismatch', 'amount_mismatch');

    /** @var PDO|null */
    private static $pdo;
    /** @var bool */
    private static $ready = false;

    /** For tests: inject a PDO instead of the WHMCS connection. */
    public static function setPdo(PDO $pdo)
    {
        self::$pdo   = $pdo;
        self::$ready = false;
    }

    public static function pdo()
    {
        if (!self::$pdo) {
            self::$pdo = \WHMCS\Database\Capsule::connection()->getPdo();
        }
        if (!self::$ready) {
            self::$ready = true;
            self::install(self::$pdo);
        }
        return self::$pdo;
    }

    private static function install(PDO $pdo)
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $id     = 'INTEGER PRIMARY KEY AUTOINCREMENT';
            $suffix = '';
        } else {
            $id     = 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
            $suffix = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        }

        $pdo->exec('CREATE TABLE IF NOT EXISTS ' . self::T_INVOICES . " (
            id $id,
            whmcs_invoice_id INT NOT NULL,
            cdx_invoice_id VARCHAR(64) NOT NULL,
            order_ref VARCHAR(40) NOT NULL,
            attempt INT NOT NULL DEFAULT 1,
            cb_token VARCHAR(64) NOT NULL,
            usd_amount DECIMAL(16,2) NOT NULL,
            local_amount DECIMAL(16,2) NOT NULL,
            last_status VARCHAR(32) NOT NULL DEFAULT '',
            tx_hash VARCHAR(128) NOT NULL DEFAULT '',
            locked_until INT NOT NULL DEFAULT 0,
            created_at INT NOT NULL,
            updated_at INT NOT NULL
        )" . $suffix);

        $pdo->exec('CREATE TABLE IF NOT EXISTS ' . self::T_KV . " (
            k VARCHAR(64) NOT NULL PRIMARY KEY,
            v TEXT NOT NULL
        )" . $suffix);

        // Indexes (ignore "already exists").
        foreach (array(
            'CREATE INDEX cdx_whmcs_inv ON ' . self::T_INVOICES . ' (whmcs_invoice_id)',
            'CREATE UNIQUE INDEX cdx_ref ON ' . self::T_INVOICES . ' (order_ref)',
        ) as $sql) {
            try {
                $pdo->exec($sql);
            } catch (\Exception $e) {
                // index exists
            }
        }
    }

    /* ---------------- invoices ---------------- */

    public static function insert(array $row)
    {
        $now                 = time();
        $row['created_at']   = $now;
        $row['updated_at']   = $now;
        $row['locked_until'] = 0;
        $cols                = array_keys($row);
        $sql                 = 'INSERT INTO ' . self::T_INVOICES . ' (' . implode(',', $cols) . ') VALUES (:' . implode(',:', $cols) . ')';
        self::pdo()->prepare($sql)->execute($row);
        return self::find((int) self::pdo()->lastInsertId());
    }

    public static function update($id, array $fields)
    {
        $fields['updated_at'] = time();
        $set                  = array();
        foreach (array_keys($fields) as $c) {
            $set[] = "$c = :$c";
        }
        $fields['id'] = (int) $id;
        self::pdo()->prepare('UPDATE ' . self::T_INVOICES . ' SET ' . implode(',', $set) . ' WHERE id = :id')->execute($fields);
    }

    public static function find($id)
    {
        $st = self::pdo()->prepare('SELECT * FROM ' . self::T_INVOICES . ' WHERE id = ?');
        $st->execute(array((int) $id));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function findByRef($ref)
    {
        $st = self::pdo()->prepare('SELECT * FROM ' . self::T_INVOICES . ' WHERE order_ref = ?');
        $st->execute(array((string) $ref));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function latestForInvoice($whmcsInvoiceId)
    {
        $st = self::pdo()->prepare('SELECT * FROM ' . self::T_INVOICES . ' WHERE whmcs_invoice_id = ? ORDER BY id DESC LIMIT 1');
        $st->execute(array((int) $whmcsInvoiceId));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function nextAttempt($whmcsInvoiceId)
    {
        $st = self::pdo()->prepare('SELECT MAX(attempt) FROM ' . self::T_INVOICES . ' WHERE whmcs_invoice_id = ?');
        $st->execute(array((int) $whmcsInvoiceId));
        return (int) $st->fetchColumn() + 1;
    }

    /** Recent invoices that may still change, for the cron check. */
    public static function pending($sinceTs, $limit = 50)
    {
        $final = "'" . implode("','", self::FINAL_STATUSES) . "'";
        $st    = self::pdo()->prepare('SELECT * FROM ' . self::T_INVOICES . " WHERE created_at > ? AND last_status NOT IN ($final) ORDER BY id DESC LIMIT " . (int) $limit);
        $st->execute(array((int) $sinceTs));
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Short DB lock so webhook, return page and cron don't apply a payment twice. */
    public static function lock($id, $seconds = 30)
    {
        $now = time();
        $st  = self::pdo()->prepare('UPDATE ' . self::T_INVOICES . ' SET locked_until = ? WHERE id = ? AND locked_until < ?');
        $st->execute(array($now + $seconds, (int) $id, $now));
        return $st->rowCount() === 1;
    }

    public static function unlock($id)
    {
        self::pdo()->prepare('UPDATE ' . self::T_INVOICES . ' SET locked_until = 0 WHERE id = ?')->execute(array((int) $id));
    }

    /** Was this transaction id already applied to any WHMCS invoice? */
    public static function transactionExists($transId)
    {
        $st = self::pdo()->prepare('SELECT COUNT(*) FROM tblaccounts WHERE transid = ?');
        $st->execute(array((string) $transId));
        return (int) $st->fetchColumn() > 0;
    }

    /* ---------------- key/value ---------------- */

    public static function get($k, $default = null)
    {
        $st = self::pdo()->prepare('SELECT v FROM ' . self::T_KV . ' WHERE k = ?');
        $st->execute(array((string) $k));
        $v = $st->fetchColumn();
        if ($v === false) {
            return $default;
        }
        $decoded = json_decode($v, true);
        return $decoded === null ? $default : $decoded;
    }

    public static function set($k, $value)
    {
        $pdo = self::pdo();
        $pdo->prepare('DELETE FROM ' . self::T_KV . ' WHERE k = ?')->execute(array((string) $k));
        $pdo->prepare('INSERT INTO ' . self::T_KV . ' (k, v) VALUES (?, ?)')->execute(array((string) $k, json_encode($value)));
    }
}
