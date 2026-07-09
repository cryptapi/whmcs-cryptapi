<?php

namespace CryptApiGateway\Services;

use CryptApiGateway\Exception\CallbackException;

/**
 * Persists per-payment-session state (generated address, crypto quote, QR
 * codes, payment history) in a dedicated WHMCS table.
 *
 * WHMCS third-party gateway modules have no activation hook to create schema,
 * so the table is created lazily on first use. This is the WHMCS equivalent
 * of the order-meta the official WooCommerce plugin stores (cryptapi_address,
 * cryptapi_total, cryptapi_history, ...): it lets the callback bind each
 * notification to the exact session it belongs to (via the nonce) and gives
 * us idempotent, race-free settlement.
 *
 * An invoice may accumulate several rows (e.g. the customer switched coin
 * before paying); every generated address stays monitored by CryptAPI, so
 * callbacks for any of them are honoured. The row a callback belongs to is
 * identified by its unique nonce.
 */
class PaymentRepository
{
    const TABLE = 'mod_cryptapi_payments';

    const STATUS_PENDING = 'pending';
    const STATUS_PAID = 'paid';

    /** @var string */
    private $capsule;

    /**
     * @param string|null $capsuleClass Overridable for testing.
     */
    public function __construct($capsuleClass = null)
    {
        $this->capsule = $capsuleClass !== null ? $capsuleClass : '\\WHMCS\\Database\\Capsule';
    }

    /**
     * Create the backing table if it does not yet exist.
     *
     * @return void
     * @throws CallbackException when the database layer is unavailable.
     */
    public function ensureSchema()
    {
        $capsule = $this->requireCapsule();
        $schema = $capsule::schema();

        if ($schema->hasTable(self::TABLE)) {
            return;
        }

        $schema->create(self::TABLE, function ($table) {
            $table->increments('id');
            $table->integer('invoiceid')->index();
            $table->string('nonce', 64)->unique();
            $table->string('coin', 32);
            $table->string('address_in', 191);
            // Decimal amounts are stored as strings: crypto values carry 8
            // decimals and must never round-trip through floats.
            $table->string('crypto_total', 64);
            $table->string('fiat_total', 64);
            $table->string('currency', 10);
            $table->string('min_tx', 64)->default('0');
            $table->integer('tolerance')->default(0);
            $table->mediumText('qr_code')->nullable();
            $table->mediumText('qr_code_value')->nullable();
            $table->integer('last_price_update')->default(0);
            $table->text('history')->nullable();
            $table->string('status', 20)->default(self::STATUS_PENDING);
            $table->string('transid', 191)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });
    }

    /**
     * Record a freshly-created payment session.
     *
     * @param int                 $invoiceId
     * @param array<string,mixed> $data Keys: nonce, coin, address_in,
     *                                  crypto_total, fiat_total, currency,
     *                                  min_tx, tolerance, qr_code,
     *                                  qr_code_value.
     * @return void
     */
    public function create($invoiceId, array $data)
    {
        $this->ensureSchema();
        $capsule = $this->requireCapsule();
        $now = date('Y-m-d H:i:s');

        $capsule::table(self::TABLE)->insert([
            'invoiceid' => (int) $invoiceId,
            'nonce' => (string) $data['nonce'],
            'coin' => (string) $data['coin'],
            'address_in' => (string) $data['address_in'],
            'crypto_total' => (string) $data['crypto_total'],
            'fiat_total' => (string) $data['fiat_total'],
            'currency' => (string) $data['currency'],
            'min_tx' => (string) $data['min_tx'],
            'tolerance' => (int) $data['tolerance'],
            'qr_code' => (string) $data['qr_code'],
            'qr_code_value' => (string) $data['qr_code_value'],
            'last_price_update' => time(),
            'history' => json_encode([]),
            'status' => self::STATUS_PENDING,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * The most recent session for an invoice, if any (paid or pending).
     *
     * @param int $invoiceId
     * @return object|null
     */
    public function findLatestByInvoice($invoiceId)
    {
        if (!$this->tableExists()) {
            return null;
        }
        $capsule = $this->capsule;

        return $capsule::table(self::TABLE)
            ->where('invoiceid', (int) $invoiceId)
            ->orderBy('id', 'desc')
            ->first();
    }

    /**
     * Locate the session a callback belongs to: the row for this invoice
     * whose nonce matches in constant time. Empty nonces never match.
     *
     * @param int    $invoiceId
     * @param string $nonce
     * @return object|null
     */
    public function findByInvoiceAndNonce($invoiceId, $nonce)
    {
        $nonce = (string) $nonce;
        if ($nonce === '' || !$this->tableExists()) {
            return null;
        }
        $capsule = $this->capsule;

        $rows = $capsule::table(self::TABLE)
            ->where('invoiceid', (int) $invoiceId)
            ->get();

        foreach ($rows as $row) {
            $stored = (string) $row->nonce;
            if ($stored !== '' && hash_equals($stored, $nonce)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Persist the uuid-keyed payment history for a session.
     *
     * @param int                 $id      Row id.
     * @param array<string,array> $history
     * @return void
     */
    public function updateHistory($id, array $history)
    {
        $this->update($id, ['history' => json_encode($history)]);
    }

    /**
     * Persist a re-quoted conversion (crypto total + refreshed value QR).
     *
     * @param int    $id
     * @param string $cryptoTotal
     * @param string $qrCodeValue
     * @return void
     */
    public function updateQuote($id, $cryptoTotal, $qrCodeValue)
    {
        $this->update($id, [
            'crypto_total' => (string) $cryptoTotal,
            'qr_code_value' => (string) $qrCodeValue,
            'last_price_update' => time(),
        ]);
    }

    /**
     * Advance the price-update timestamp without changing the quote (used so
     * the on-page countdown resets even when re-quoting was skipped).
     *
     * @param int $id
     * @return void
     */
    public function touchPriceUpdate($id)
    {
        $this->update($id, ['last_price_update' => time()]);
    }

    /**
     * Refresh the with-value QR code (after a partial payment changed the
     * remaining amount).
     *
     * @param int    $id
     * @param string $qrCodeValue
     * @return void
     */
    public function updateQrValue($id, $qrCodeValue)
    {
        $this->update($id, ['qr_code_value' => (string) $qrCodeValue]);
    }

    /**
     * Mark a session as settled.
     *
     * @param int    $id
     * @param string $transId
     * @return void
     */
    public function markPaid($id, $transId)
    {
        $this->update($id, [
            'status' => self::STATUS_PAID,
            'transid' => (string) $transId,
        ]);
    }

    /**
     * @param int                 $id
     * @param array<string,mixed> $fields
     * @return void
     */
    private function update($id, array $fields)
    {
        $capsule = $this->requireCapsule();
        $fields['updated_at'] = date('Y-m-d H:i:s');

        $capsule::table(self::TABLE)
            ->where('id', (int) $id)
            ->update($fields);
    }

    /**
     * @return bool
     */
    private function tableExists()
    {
        if (!class_exists($this->capsule)) {
            return false;
        }
        $capsule = $this->capsule;
        try {
            return $capsule::schema()->hasTable(self::TABLE);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @return string Capsule class name.
     * @throws CallbackException
     */
    private function requireCapsule()
    {
        if (!class_exists($this->capsule)) {
            throw new CallbackException('WHMCS database layer is unavailable.');
        }
        return $this->capsule;
    }
}
