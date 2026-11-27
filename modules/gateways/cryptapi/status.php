<?php

/**
 * CryptAPI payment status endpoint (AJAX).
 *
 * Polled by the invoice payment panel. Returns the session's live state
 * (paid/pending flags, amounts, QR code, history, conversion countdown) and
 * re-quotes the FIAT->crypto conversion when the configured refresh interval
 * has elapsed — the WHMCS port of the official WooCommerce plugin's
 * order_status + refresh_value AJAX action.
 *
 * Only the logged-in owner of the invoice can read it: payment addresses and
 * amounts are not public data, and the re-quote writes must not be
 * triggerable for arbitrary invoices.
 */

use CryptApiGateway\Api\CryptApiClient;
use CryptApiGateway\Api\HttpClient;
use CryptApiGateway\Config\Config;
use CryptApiGateway\Logger\Logger;
use CryptApiGateway\Services\InvoiceService;
use CryptApiGateway\Services\PaymentCalculator;
use CryptApiGateway\Services\PaymentRepository;
use CryptApiGateway\Services\PaymentSessionService;
use CryptApiGateway\Support\Coins;
use CryptApiGateway\Support\Money;

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/autoload.php';

header('Content-Type: application/json');
// Owner-only payment data: never cacheable by browsers or intermediaries.
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

/**
 * Emit a JSON error and stop.
 *
 * @param string $error
 * @return never
 */
function cryptapi_status_error($error)
{
    echo json_encode(['status' => 'error', 'error' => $error]);
    exit;
}

$gatewayModuleName = 'cryptapi';
$gatewayParams = getGatewayVariables($gatewayModuleName);

if (empty($gatewayParams['type'])) {
    cryptapi_status_error('Gateway not activated');
}

if (empty($gatewayParams['systemurl']) && class_exists('\\WHMCS\\Config\\Setting')) {
    $gatewayParams['systemurl'] = (string) \WHMCS\Config\Setting::getValue('SystemURL');
}

$config = new Config($gatewayParams);
$logger = new Logger($gatewayModuleName, $config->isDebug());

$invoiceId = isset($_REQUEST['invoice_id']) ? (int) $_REQUEST['invoice_id'] : 0;
$loggedInClientId = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;

if ($invoiceId <= 0 || $loggedInClientId <= 0) {
    cryptapi_status_error('Not a valid invoice');
}

try {
    $invoices = new InvoiceService();
    $context = $invoices->getContext($invoiceId);

    if ($context['userid'] !== $loggedInClientId) {
        // Debug-gated: a stale invoice tab keeps polling after re-login as a
        // different client, which would flood an always-on log. Enable Debug
        // Logging to observe probing attempts.
        $logger->debug('Ownership check failed', [
            'invoice_id' => $invoiceId,
            'client_id' => $loggedInClientId,
        ]);
        cryptapi_status_error('Not a valid invoice');
    }

    $payments = new PaymentRepository();
    $session = $payments->findLatestByInvoice($invoiceId);

    if ($session === null) {
        cryptapi_status_error('No payment session');
    }

    $calculator = new PaymentCalculator();
    $refreshInterval = $config->refreshInterval();

    $isPaid = $context['status'] === 'Paid' || $session->status === PaymentRepository::STATUS_PAID;

    $history = json_decode((string) $session->history, true);
    if (!is_array($history)) {
        $history = [];
    }

    // Re-quote the conversion when due. Only safe while no payment is in
    // flight: a pending transaction means the customer is part-way through
    // paying the current quote.
    if (!$isPaid
        && $refreshInterval > 0
        && ((int) $session->last_price_update + $refreshInterval) <= time()
    ) {
        $calcBefore = $calculator->calc($history, (string) $session->crypto_total, (string) $session->fiat_total);

        // A total that is not positive is always priced again, even with a
        // payment in flight: there is no quote to protect, and the callback
        // will not credit the invoice until it is repaired.
        $invalidTotal = !Money::isPositive((string) $session->crypto_total);

        if ($invalidTotal || (!$calculator->hasPendingTx($history)
            && Money::compare($calcBefore['remaining_pending'], '0') > 0)
        ) {
            try {
                $client = new CryptApiClient(
                    new HttpClient(['timeout' => 15, 'connect_timeout' => 5, 'max_retries' => 1]),
                    $logger
                );
                $sessions = new PaymentSessionService($client, $config, $payments, $logger);
                $sessions->refreshQuote($session, $calculator);
            } catch (\Throwable $e) {
                // Keep serving the old quote; advance the timestamp so the
                // countdown resets instead of hammering the API every poll.
                $payments->touchPriceUpdate((int) $session->id);
                $logger->error('Quote refresh failed', $e->getMessage(), ['invoice_id' => $invoiceId]);
            }
        } else {
            // Not safe (or nothing left) to re-quote — just reset the timer.
            $payments->touchPriceUpdate((int) $session->id);
        }

        $session = $payments->findLatestByInvoice($invoiceId);
    }

    $minTx = Money::crypto((string) $session->min_tx);
    $calc = $calculator->calc($history, (string) $session->crypto_total, (string) $session->fiat_total);

    $remainingPending = $calc['remaining_pending'];
    $isPending = (!$isPaid && Money::compare($remainingPending, '0') <= 0) ? 1 : 0;

    $showMinFee = 0;
    if (Money::compare($remainingPending, '0') > 0 && Money::compare($remainingPending, $minTx) < 0) {
        $remainingPending = $minTx;
        $showMinFee = 1;
    }
    if (Money::compare($remainingPending, '0') < 0) {
        $remainingPending = '0';
    }

    $remainingFiat = $calc['remaining_fiat'];
    if (Money::compare($remainingFiat, '0') < 0) {
        $remainingFiat = '0';
    }

    $counter = $refreshInterval > 0
        ? max(0, ((int) $session->last_price_update + $refreshInterval) - time())
        : 0;

    $trim = function ($value) {
        $value = (string) $value;
        if (strpos($value, '.') !== false) {
            $value = rtrim(rtrim($value, '0'), '.');
        }
        return $value === '' ? '0' : $value;
    };

    $fiatSymbol = $context['currency_prefix'] !== ''
        ? $context['currency_prefix']
        : strtoupper($context['currency']);

    echo json_encode([
        'is_paid' => $isPaid,
        'is_pending' => $isPending,
        'qr_code_value' => (string) $session->qr_code_value,
        'coin' => Coins::displaySymbol((string) $session->coin),
        'show_min_fee' => $showMinFee,
        'order_history' => $history,
        'counter' => (string) $counter,
        'hide_refresh' => $refreshInterval > 0 ? 0 : 1,
        'crypto_total' => $trim((string) $session->crypto_total),
        'already_paid' => $trim($calc['already_paid']),
        'already_paid_fiat' => Money::format($calc['already_paid_fiat']),
        'remaining' => $trim($remainingPending),
        'fiat_remaining' => Money::format($remainingFiat),
        'fiat_symbol' => $fiatSymbol,
    ]);
    exit;
} catch (\Throwable $e) {
    cryptapi_status_error('Not a valid invoice');
}
