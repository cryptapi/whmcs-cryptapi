<?php

namespace CryptApiGateway\Api;

use CryptApiGateway\Exception\ApiException;
use CryptApiGateway\Logger\Logger;

/**
 * CryptAPI REST client.
 *
 * Knows the CryptAPI endpoints; delegates the actual transport (timeouts,
 * retries) to HttpClient. Requests are unauthenticated — CryptAPI needs no
 * API key, only receiving addresses. (Merchants who prefer dashboard-managed
 * addresses via a BlockBee API key should use the BlockBee WHMCS module
 * instead.) Token tickers use underscores ("trc20_usdt") and are mapped to
 * URL paths ("trc20/usdt").
 *
 * @see https://docs.cryptapi.io/
 */
class CryptApiClient
{
    const BASE_URL = 'https://api.cryptapi.io';

    /** @var HttpClient */
    private $http;

    /** @var Logger */
    private $logger;

    /**
     * @param HttpClient $http
     * @param Logger     $logger
     */
    public function __construct(HttpClient $http, Logger $logger)
    {
        $this->http = $http;
        $this->logger = $logger;
    }

    /**
     * Create a payment address for a coin.
     *
     * Payments sent to the returned address_in are forwarded to the
     * configured receiving address and notified to the callback URL.
     * pending=1 requests zero-confirmation callbacks too (for UI feedback);
     * convert=1 makes callbacks include the FIAT value of each payment;
     * post=1 delivers callbacks as POST so the signature is verified over
     * the raw request body — more robust than reconstructing the signed GET
     * URL behind proxies/rewrites (same choice as the BlockBee module).
     *
     * @param string $coin        Ticker, e.g. "btc" or "trc20_usdt".
     * @param string $callbackUrl Absolute callback URL (with tracking params).
     * @param string $ownAddress  The merchant's receiving address.
     * @return string The generated address_in.
     * @throws ApiException
     */
    public function createAddress($coin, $callbackUrl, $ownAddress)
    {
        if ((string) $ownAddress === '') {
            throw new ApiException(
                'No receiving address configured for "' . $coin . '".',
                ['coin' => $coin]
            );
        }

        $params = [
            'callback' => $callbackUrl,
            'address' => $ownAddress,
            'pending' => 1,
            'convert' => 1,
            'post' => 1,
        ];

        $data = $this->requestSuccess($coin, 'create', $params);

        if (empty($data['address_in'])) {
            throw new ApiException(
                'CryptAPI create response is missing "address_in".',
                ['coin' => $coin, 'response' => $data]
            );
        }

        $this->logger->apiCall(
            'Create Address',
            ['coin' => $coin] + $params,
            $data,
            ['address_in' => $data['address_in']]
        );

        return (string) $data['address_in'];
    }

    /**
     * The full supported-coin map, normalised to
     * ticker => ['name' => ..., 'logo' => ...] (tokens become
     * "chain_token" tickers), mirroring the official plugin.
     *
     * @return array<string,array{name:string,logo:string}>
     * @throws ApiException
     */
    public function getSupportedCoins()
    {
        $info = $this->request(null, 'info', ['prices' => '0']);

        // The no-coin /info/ response carries no "status" field; sanity-check
        // its shape instead.
        if (!is_array($info) || empty($info)) {
            throw new ApiException('CryptAPI /info/ returned an unexpected payload.');
        }

        unset($info['fee_tiers']);

        $coins = [];
        foreach ($info as $chain => $data) {
            if (!is_array($data)) {
                continue;
            }
            if (array_key_exists('ticker', $data)) {
                $coins[strtolower((string) $chain)] = [
                    'name' => (string) (isset($data['coin']) ? $data['coin'] : $chain),
                    'logo' => (string) (isset($data['logo']) ? $data['logo'] : ''),
                ];
                continue;
            }
            foreach ($data as $token => $subdata) {
                if (!is_array($subdata)) {
                    continue;
                }
                $ticker = strtolower((string) $chain) . '_' . strtolower((string) $token);
                $chainUpper = strtoupper((string) $chain);
                $coins[$ticker] = [
                    'name' => (string) (isset($subdata['coin']) ? $subdata['coin'] : $token) . ' (' . $chainUpper . ')',
                    'logo' => (string) (isset($subdata['logo']) ? $subdata['logo'] : ''),
                ];
            }
        }

        if (empty($coins)) {
            throw new ApiException('CryptAPI /info/ returned no coins.');
        }

        return $coins;
    }

    /**
     * Per-coin info (minimums, fees, prices).
     *
     * @param string $coin
     * @return array<string,mixed>
     * @throws ApiException
     */
    public function getCoinInfo($coin)
    {
        return $this->requestSuccess($coin, 'info', []);
    }

    /**
     * Convert a FIAT value to a crypto amount at the current rate.
     *
     * @param string       $fromFiat Currency code, e.g. "usd".
     * @param string       $toCoin   Ticker, e.g. "btc".
     * @param string|float $value
     * @return array{value_coin:string,exchange_rate:string}
     * @throws ApiException
     */
    public function convert($fromFiat, $toCoin, $value)
    {
        $data = $this->requestSuccess(null, 'convert', [
            'from' => $fromFiat,
            'to' => $toCoin,
            'value' => $value,
        ]);

        if (!isset($data['value_coin'])) {
            throw new ApiException('CryptAPI /convert/ response is missing "value_coin".', ['response' => $data]);
        }

        return [
            'value_coin' => (string) $data['value_coin'],
            'exchange_rate' => isset($data['exchange_rate']) ? (string) $data['exchange_rate'] : '',
        ];
    }

    /**
     * Fetch a payment QR code as base64 PNG data.
     *
     * @param string       $coin
     * @param string       $address The generated address_in.
     * @param string|float $value   Crypto amount to embed, '' for none.
     * @param int          $size    Image size in px.
     * @return array{qr_code:string,payment_uri:string}
     * @throws ApiException
     */
    public function getQrCode($coin, $address, $value = '', $size = 300)
    {
        $params = [
            'address' => $address,
            'size' => (int) $size,
        ];
        if ((string) $value !== '') {
            $params['value'] = $value;
        }

        $data = $this->requestSuccess($coin, 'qrcode', $params);

        if (empty($data['qr_code'])) {
            throw new ApiException('CryptAPI /qrcode/ response is missing "qr_code".', ['coin' => $coin]);
        }

        return [
            'qr_code' => (string) $data['qr_code'],
            'payment_uri' => isset($data['payment_uri']) ? (string) $data['payment_uri'] : '',
        ];
    }

    /**
     * Fetch the CryptAPI RSA public key (PEM) used to verify callback
     * signatures.
     *
     * @return string PEM-encoded public key.
     * @throws ApiException
     */
    public function getPublicKey()
    {
        $data = $this->requestSuccess(null, 'pubkey', []);

        if (empty($data['pubkey'])) {
            throw new ApiException('CryptAPI pubkey response is missing the key.', ['response' => $data]);
        }

        return (string) $data['pubkey'];
    }

    /**
     * Perform a request and assert the response reports success.
     *
     * @param string|null         $coin
     * @param string              $endpoint
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     * @throws ApiException
     */
    private function requestSuccess($coin, $endpoint, array $params)
    {
        $data = $this->request($coin, $endpoint, $params);

        $status = isset($data['status']) ? $data['status'] : null;
        if ($status !== 'success') {
            $message = isset($data['error']) ? (string) $data['error'] : 'Unexpected CryptAPI response.';
            $this->logger->error('API Error (' . $endpoint . ')', $message, ['coin' => $coin]);
            throw new ApiException(
                'CryptAPI error during ' . $endpoint . ': ' . $message,
                ['coin' => $coin, 'response' => $data]
            );
        }

        return $data;
    }

    /**
     * Perform a GET request against the appropriate base URL and decode JSON.
     *
     * @param string|null         $coin     Ticker to embed in the path, or null.
     * @param string              $endpoint e.g. "create", "info", "qrcode".
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     * @throws ApiException
     */
    private function request($coin, $endpoint, array $params)
    {
        if ($coin !== null && $coin !== '') {
            $path = str_replace('_', '/', strtolower((string) $coin));
            $url = self::BASE_URL . '/' . $path . '/' . $endpoint . '/';
        } else {
            $url = self::BASE_URL . '/' . $endpoint . '/';
        }

        $response = $this->http->get($url, $params);

        return $response->json();
    }
}
