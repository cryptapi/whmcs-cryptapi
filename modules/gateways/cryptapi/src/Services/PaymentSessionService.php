<?php

namespace CryptApiGateway\Services;

use CryptApiGateway\Api\CryptApiClient;
use CryptApiGateway\Config\Config;
use CryptApiGateway\Exception\ApiException;
use CryptApiGateway\Exception\BelowMinimumException;
use CryptApiGateway\Logger\Logger;
use CryptApiGateway\Support\Money;
use CryptApiGateway\Support\Url;

/**
 * Creates a payment session for a WHMCS invoice: quotes the invoice's amount
 * due in the chosen coin, generates the CryptAPI payment address bound to a
 * per-session nonce, fetches the QR codes and persists everything.
 */
class PaymentSessionService
{
    /** @var CryptApiClient */
    private $client;

    /** @var Config */
    private $config;

    /** @var PaymentRepository */
    private $payments;

    /** @var Logger */
    private $logger;

    /**
     * @param CryptApiClient    $client
     * @param Config            $config
     * @param PaymentRepository $payments
     * @param Logger            $logger
     */
    public function __construct(CryptApiClient $client, Config $config, PaymentRepository $payments, Logger $logger)
    {
        $this->client = $client;
        $this->config = $config;
        $this->payments = $payments;
        $this->logger = $logger;
    }

    /**
     * Create a payment session for an invoice.
     *
     * @param int          $invoiceId
     * @param string       $coin        Ticker, validated by the caller against
     *                                  the enabled-coin list.
     * @param string       $ownAddress  The merchant's receiving address.
     * @param string|float $amountDue   In the invoice currency.
     * @param string       $currency    Invoice currency code (e.g. "usd").
     * @param string       $notifyUrl   Absolute URL of the callback endpoint.
     * @return void
     * @throws BelowMinimumException when the amount converts below the coin minimum.
     * @throws \CryptApiGateway\Exception\ApiException on API failure.
     */
    public function createForInvoice($invoiceId, $coin, $ownAddress, $amountDue, $currency, $notifyUrl)
    {
        $fiatTotal = Money::format($amountDue);

        // Coin minimum: creating an address for an amount below it would leave
        // the customer unable to complete the payment.
        $info = $this->client->getCoinInfo($coin);
        $minTx = Money::crypto(isset($info['minimum_transaction_coin']) ? $info['minimum_transaction_coin'] : '0');

        $conversion = $this->client->convert($currency, $coin, $fiatTotal);
        $cryptoTotal = Money::crypto($conversion['value_coin']);

        // convert() throws when the call fails, but a "success" reply can still
        // carry "0" or a value that is not a number. Never make a session
        // without a price.
        if (!Money::isPositive($cryptoTotal)) {
            throw new ApiException('CryptAPI /convert/ returned no usable amount.', ['value_coin' => $conversion['value_coin']]);
        }

        if (Money::compare($cryptoTotal, $minTx) < 0) {
            throw new BelowMinimumException(
                'Invoice value converts below the minimum transaction amount for this coin.',
                ['coin' => $coin, 'minimum' => $minTx, 'crypto_total' => $cryptoTotal]
            );
        }

        // The nonce is an unguessable per-session value embedded in the
        // callback URL; the callback endpoint only honours notifications whose
        // nonce matches the stored copy (in addition to the RSA signature).
        $nonce = bin2hex(random_bytes(16));
        $callbackUrl = Url::withQuery($notifyUrl, [
            'invoice_id' => (int) $invoiceId,
            'nonce' => $nonce,
        ]);

        $addressIn = $this->client->createAddress($coin, $callbackUrl, $ownAddress);

        $size = $this->config->qrCodeSize();
        $qrValue = $this->client->getQrCode($coin, $addressIn, $cryptoTotal, $size);
        $qrPlain = $this->client->getQrCode($coin, $addressIn, '', $size);

        $this->payments->create($invoiceId, [
            'nonce' => $nonce,
            'coin' => $coin,
            'address_in' => $addressIn,
            'crypto_total' => $cryptoTotal,
            'fiat_total' => $fiatTotal,
            'currency' => strtolower($currency),
            'min_tx' => $minTx,
            'tolerance' => $this->config->tolerance(),
            'qr_code' => $qrPlain['qr_code'],
            'qr_code_value' => $qrValue['qr_code'],
        ]);

        $this->logger->debug('Payment session created', [
            'invoice_id' => $invoiceId,
            'coin' => $coin,
            'address_in' => $addressIn,
            'crypto_total' => $cryptoTotal,
            'fiat_total' => $fiatTotal,
        ]);
    }

    /**
     * Re-quote a session's conversion rate and refresh the with-value QR code.
     *
     * Only safe while no payment is in flight; the caller enforces that (see
     * status.php). Mirrors the official plugin's refresh_value().
     *
     * @param object            $session    Row from PaymentRepository.
     * @param PaymentCalculator $calculator
     * @return bool Whether the quote changed.
     */
    public function refreshQuote($session, PaymentCalculator $calculator)
    {
        $history = json_decode((string) $session->history, true);
        if (!is_array($history)) {
            $history = [];
        }

        $conversion = $this->client->convert(
            (string) $session->currency,
            (string) $session->coin,
            (string) $session->fiat_total
        );
        $cryptoTotal = Money::crypto($conversion['value_coin']);

        // Keep the old quote rather than store one that is not positive; the
        // caller catches this and tries again at the next interval.
        if (!Money::isPositive($cryptoTotal)) {
            throw new ApiException('CryptAPI /convert/ returned no usable amount.', ['value_coin' => $conversion['value_coin']]);
        }

        // The QR code should request what is still outstanding at the new
        // rate (per-tx crypto already received stays deducted).
        $calc = $calculator->calc($history, $cryptoTotal, (string) $session->fiat_total);
        $remainingPending = $calc['remaining_pending'];

        $qrAmount = $remainingPending;
        $minTx = Money::crypto((string) $session->min_tx);
        if (Money::compare($remainingPending, '0') > 0 && Money::compare($remainingPending, $minTx) < 0) {
            $qrAmount = $minTx;
        }

        // Nothing left to pay at the new rate: keep the current QR code. The
        // API refuses a value of 0 or less, and that error would keep the old
        // quote, so the status page could never settle the invoice.
        $qrCode = isset($session->qr_code_value) ? (string) $session->qr_code_value : '';
        if (Money::compare($remainingPending, '0') > 0) {
            $qr = $this->client->getQrCode(
                (string) $session->coin,
                (string) $session->address_in,
                $qrAmount,
                $this->config->qrCodeSize()
            );
            $qrCode = $qr['qr_code'];
        }

        $this->payments->updateQuote((int) $session->id, $cryptoTotal, $qrCode);

        $this->logger->debug('Quote refreshed', [
            'invoice_id' => (int) $session->invoiceid,
            'coin' => (string) $session->coin,
            'crypto_total' => $cryptoTotal,
        ]);

        return $cryptoTotal !== (string) $session->crypto_total;
    }
}
