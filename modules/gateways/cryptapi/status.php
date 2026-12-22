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
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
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

/**
 * Takes the callback's per-invoice lock without waiting.
 *
 * @param int $invoiceId
 * @return string|null '1' taken, '0' held by another request (a callback or
 *                     another poll), null when locking is unavailable
 */
function cryptapi_status_lock($invoiceId)
{
    try {
        $row = \WHMCS\Database\Capsule::connection()->selectOne('SELECT GET_LOCK(?, 0) AS l', ['cryptapi_invoice_' . (int) $invoiceId]);

        return $row !== null ? (string) $row->l : null;
    } catch (\Throwable $e) {
        // Without the lock, the paid status and transaction checks still stop
        // a double credit.
        return null;
    }
}

/**
 * Releases what cryptapi_status_lock() took.
 *
 * @param int         $invoiceId
 * @param string|null $locked cryptapi_status_lock()'s result
 * @return void
 */
function cryptapi_status_unlock($invoiceId, $locked)
{
    if ($locked !== '1') {
        return;
    }

    try {
        \WHMCS\Database\Capsule::connection()->select('SELECT RELEASE_LOCK(?)', ['cryptapi_invoice_' . (int) $invoiceId]);
    } catch (\Throwable $e) {
        // The lock also goes when the connection closes.
    }
}

/**
 * Credit the invoice when its confirmed payments already cover the quote.
 *
 * The callback normally does this, but a re-quote can lower the total below
 * what was paid after the last callback, and then no callback comes to credit
 * the invoice. Takes the callback's lock without waiting and re-reads the
 * session and the invoice under it, so the two can't both credit the invoice,
 * and an invoice paid or cancelled meanwhile is left alone.
 *
 * @param int               $invoiceId
 * @param PaymentRepository $payments
 * @param PaymentCalculator $calculator
 * @param string            $gatewayModuleName
 * @param int               $timeLimit Seconds to finish paying, 0 for no limit.
 * @return bool true when the invoice was credited here
 */
function cryptapi_status_settle($invoiceId, PaymentRepository $payments, PaymentCalculator $calculator, $gatewayModuleName, $timeLimit)
{
    // The latest confirmed payment's transaction id (its txid, or its uuid for
    // payments recorded before the txid was kept) when the confirmed total
    // covers the tolerance-adjusted quote, else null.
    $coveredBy = function ($session) use ($calculator, $timeLimit) {
        if ($session === null || $session->status === PaymentRepository::STATUS_PAID
            || !Money::isPositive((string) $session->crypto_total)) {
            return null;
        }

        $history = json_decode((string) $session->history, true);
        if (!is_array($history) || empty($history)) {
            return null;
        }
        $history = $calculator->paymentsInTime($history, $timeLimit);

        $target = $calculator->toleranceAdjustedTotal((string) $session->crypto_total, (int) $session->tolerance);
        $calc = $calculator->calc($history, $target, (string) $session->fiat_total);
        if (Money::compare($calc['remaining'], '0') > 0) {
            return null;
        }

        $transactionId = null;
        foreach ($history as $key => $item) {
            if (isset($item['pending']) && (int) $item['pending'] === 0) {
                $transactionId = !empty($item['txid_in']) ? (string) $item['txid_in'] : (string) $key;
            }
        }

        return $transactionId;
    };

    if ($coveredBy($payments->findLatestByInvoice($invoiceId)) === null) {
        return false;
    }

    $locked = cryptapi_status_lock($invoiceId);

    if ($locked === '0') {
        // A callback is working on this invoice; the next poll tries again.
        return false;
    }

    try {
        $session = $payments->findLatestByInvoice($invoiceId);
        $transactionId = $coveredBy($session);

        if ($transactionId === null) {
            return false;
        }

        // The invoice may have been paid another way or cancelled meanwhile.
        $context = (new InvoiceService())->getContext($invoiceId);
        if ($context['status'] !== 'Unpaid') {
            return false;
        }

        $exists = \WHMCS\Database\Capsule::table('tblaccounts')
            ->where('transid', $transactionId)
            ->where('gateway', $gatewayModuleName)
            ->exists();

        if ($exists) {
            $payments->markPaid((int) $session->id, $transactionId);

            return false;
        }

        $invoiceId = checkCbInvoiceID($invoiceId, $gatewayModuleName);
        $amount = Money::format((string) $session->fiat_total);

        addInvoicePayment($invoiceId, $transactionId, $amount, 0, $gatewayModuleName);
        $payments->markPaid((int) $session->id, $transactionId);

        logTransaction($gatewayModuleName, [
            'invoice_id' => $invoiceId,
            'transaction_id' => $transactionId,
            'amount' => $amount,
            'crypto_total' => (string) $session->crypto_total,
        ], 'Success (Covered After Re-quote)');

        return true;
    } finally {
        cryptapi_status_unlock($invoiceId, $locked);
    }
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
    $timeLimit = $config->paymentTimeLimit();

    $isPaid = $context['status'] === 'Paid' || $session->status === PaymentRepository::STATUS_PAID;

    $history = json_decode((string) $session->history, true);
    if (!is_array($history)) {
        $history = [];
    }

    // Re-quote the conversion when due. Only safe while no payment is in
    // flight: a pending transaction means the customer is part-way through
    // paying the current quote.
    if (!$isPaid
        && $context['status'] === 'Unpaid'
        && $refreshInterval > 0
        && ((int) $session->last_price_update + $refreshInterval) <= time()
    ) {
        // Under the callback's lock, without waiting: a callback recording a
        // payment, or another poll already re-quoting, goes first, and this
        // poll tries again next time.
        $locked = cryptapi_status_lock($invoiceId);

        if ($locked !== '0') {
            try {
                // Re-read under the lock: a callback may have just recorded a
                // payment, or another poll re-quoted.
                $session = $payments->findLatestByInvoice($invoiceId);
                $history = json_decode((string) $session->history, true);
                if (!is_array($history)) {
                    $history = [];
                }

                if ($session->status !== PaymentRepository::STATUS_PAID
                    && ((int) $session->last_price_update + $refreshInterval) <= time()
                ) {
                    $calcBefore = $calculator->calc($history, (string) $session->crypto_total, (string) $session->fiat_total);

                    // A total that is not positive is always priced again, even with a
                    // payment in flight: there is no quote to protect, and the callback
                    // will not credit the invoice until it is repaired.
                    $invalidTotal = !Money::isPositive((string) $session->crypto_total);

                    if ($invalidTotal || (!$calculator->hasPendingTx($history)
                        // After the time limit, the last price stands.
                        && !$calculator->timeLimitPassed($history, $timeLimit)
                        && Money::compare($calcBefore['remaining_pending'], '0') > 0)
                    ) {
                        try {
                            // Short timeouts and no retry: a callback waits at most
                            // 10 s for this lock.
                            $client = new CryptApiClient(
                                new HttpClient(['timeout' => 4, 'connect_timeout' => 2, 'max_retries' => 0]),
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
                }
            } finally {
                cryptapi_status_unlock($invoiceId, $locked);
            }

            $session = $payments->findLatestByInvoice($invoiceId);
        }
    }

    // Credit an invoice whose confirmed payments already cover the quote.
    if (!$isPaid && $context['status'] === 'Unpaid'
        && cryptapi_status_settle($invoiceId, $payments, $calculator, $gatewayModuleName, $timeLimit)) {
        $isPaid = true;
        $session = $payments->findLatestByInvoice($invoiceId);
    }

    // The session may have changed above.
    $history = json_decode((string) $session->history, true);
    if (!is_array($history)) {
        $history = [];
    }

    $minTx = Money::crypto((string) $session->min_tx);
    $calc = $calculator->calc($history, (string) $session->crypto_total, (string) $session->fiat_total);

    $remainingPending = $calc['remaining_pending'];
    // Only with a payment on record: a total of 0 alone must not read as "payment
    // detected".
    // Payments that came after the time limit don't count here.
    $inTime = $calculator->paymentsInTime($history, $timeLimit);
    $dueInTime = $calculator->calc($inTime, (string) $session->crypto_total, (string) $session->fiat_total);
    $isPending = (!$isPaid && !empty($history) && Money::compare($dueInTime['remaining_pending'], '0') <= 0) ? 1 : 0;
    $isCancelled = !$isPaid && $context['status'] === 'Cancelled';

    // The time to finish paying ran out before enough was paid.
    $isExpired = false;
    if (!$isPaid && $context['status'] === 'Unpaid' && $calculator->timeLimitPassed($history, $timeLimit)) {
        $target = $calculator->toleranceAdjustedTotal((string) $session->crypto_total, (int) $session->tolerance);
        $dueInTime = $calculator->calc($inTime, $target, (string) $session->fiat_total);
        $isExpired = Money::compare($dueInTime['remaining_pending'], '0') > 0;
    }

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

    echo json_encode([
        'is_paid' => $isPaid,
        'is_pending' => $isPending,
        'cancelled' => $isCancelled,
        'expired' => $isExpired,
        'expired_message' => 'The time to finish paying this invoice has run out. Please don\'t send any more'
            . ' payments, and contact us about the payment you already sent.',
        // The "complete your payment" line shows only while the invoice waits for payment.
        'prompt_order_eligible' => !$isPaid && !$isCancelled,
        'qr_code_value' => (string) $session->qr_code_value,
        'coin' => Coins::displaySymbol((string) $session->coin),
        'show_min_fee' => $showMinFee,
        'order_history' => $history,
        'counter' => (string) $counter,
        'crypto_total' => $trim((string) $session->crypto_total),
        'already_paid' => $trim($calc['already_paid']),
        'already_paid_fiat' => Money::format($calc['already_paid_fiat']),
        'remaining' => $trim($remainingPending),
        'fiat_remaining' => $context['currency_prefix'] . Money::format($remainingFiat) . $context['currency_suffix'],
        'fiat_symbol_left' => $context['currency_prefix'],
        'fiat_symbol_right' => $context['currency_suffix'],
    ]);
    exit;
} catch (\Throwable $e) {
    cryptapi_status_error('Not a valid invoice');
}
