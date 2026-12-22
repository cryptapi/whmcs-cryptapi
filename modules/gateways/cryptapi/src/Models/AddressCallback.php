<?php

namespace CryptApiGateway\Models;

/**
 * Immutable representation of a CryptAPI payment-notification callback.
 *
 * CryptAPI notifies the callback URL with GET parameters describing one
 * transaction to the generated address. Field names mirror the parameters
 * CryptAPI sends; invoice_id and nonce are the tracking parameters this
 * module appended to the callback URL at address creation.
 *
 * @see https://docs.cryptapi.io/#operation/create (callback parameters)
 */
class AddressCallback
{
    /** @var array<string,mixed> */
    private $data;

    /**
     * @param array<string,mixed> $data
     */
    private function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * @param array<string,mixed> $data Raw callback parameters ($_GET).
     * @return self
     */
    public static function fromArray(array $data)
    {
        return new self($data);
    }

    /**
     * Unique id CryptAPI assigns to each payment (stable across the pending
     * and confirmed notifications for the same transaction).
     *
     * @return string
     */
    public function uuid()
    {
        return (string) $this->raw('uuid', '');
    }

    /**
     * Ticker of the coin the payment arrived in.
     *
     * @return string
     */
    public function coin()
    {
        return strtolower((string) $this->raw('coin', ''));
    }

    /**
     * Crypto amount paid by the customer (before fees), in the coin's units.
     *
     * @return string
     */
    public function valueCoin()
    {
        return (string) $this->raw('value_coin', '0');
    }

    /**
     * FIAT value of this payment in the given currency, from the
     * value_coin_convert JSON included when the address was created with
     * convert=1.
     *
     * @param string $currency Currency code, e.g. "usd".
     * @return string '0' when unavailable.
     */
    public function valueFiat($currency)
    {
        $raw = (string) $this->raw('value_coin_convert', '');
        if ($raw === '') {
            return '0';
        }

        // WHMCS turns quotes in request values into HTML entities ("&quot;"),
        // and some transports escape them with backslashes. Undo either.
        $decoded = null;
        foreach ([$raw, html_entity_decode($raw, ENT_QUOTES, 'UTF-8')] as $candidate) {
            foreach ([$candidate, stripcslashes($candidate)] as $json) {
                $decoded = json_decode($json, true);
                if (is_array($decoded)) {
                    break 2;
                }
            }
        }
        if (!is_array($decoded)) {
            return '0';
        }

        $currency = strtoupper(trim((string) $currency));
        return isset($decoded[$currency]) ? (string) $decoded[$currency] : '0';
    }

    /**
     * 1 while the transaction awaits confirmation, 0 once confirmed.
     *
     * @return int
     */
    public function pending()
    {
        return (int) $this->raw('pending', 0);
    }

    /**
     * @return bool
     */
    public function isConfirmed()
    {
        return $this->pending() === 0;
    }

    /**
     * Blockchain transaction hash of the customer's payment.
     *
     * @return string
     */
    public function txidIn()
    {
        return (string) $this->raw('txid_in', '');
    }

    /**
     * The generated payment address the funds arrived at.
     *
     * @return string
     */
    public function addressIn()
    {
        return (string) $this->raw('address_in', '');
    }

    /**
     * The best available identifier for duplicate protection: the blockchain
     * txid when present, otherwise the (unique) payment uuid.
     *
     * @return string
     */
    public function transactionId()
    {
        $txid = $this->txidIn();
        return $txid !== '' ? $txid : $this->uuid();
    }

    /**
     * The invoice id tracking parameter appended to the callback URL.
     *
     * @return int
     */
    public function invoiceId()
    {
        return (int) $this->raw('invoice_id', 0);
    }

    /**
     * The per-session nonce tracking parameter appended to the callback URL.
     *
     * @return string
     */
    public function nonce()
    {
        return (string) $this->raw('nonce', '');
    }

    /**
     * @return array<string,mixed>
     */
    public function all()
    {
        return $this->data;
    }

    /**
     * @param string $key
     * @param mixed  $default
     * @return mixed
     */
    private function raw($key, $default = null)
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }
}
