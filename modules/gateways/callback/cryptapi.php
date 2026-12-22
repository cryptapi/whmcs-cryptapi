<?php

/**
 * CryptAPI payment callback (IPN) handler.
 *
 * CryptAPI sends a signed notification to this endpoint for every payment
 * seen on a generated address — first with pending=1 (unconfirmed), then with
 * pending=0 once confirmed. Addresses are created with post=1, so
 * notifications arrive as POST. The handler:
 *
 *   1. verifies the x-ca-signature header — RSA-SHA256 over the raw request
 *      body for POST callbacks, or over the full request URL for GET
 *      deliveries (request scheme + Host + URI, with the configured system
 *      URL as a fallback reconstruction), failing closed;
 *   2. binds the notification to the payment session it belongs to by
 *      comparing the per-session nonce embedded in the callback URL against
 *      the stored copy (constant-time; empty values never match), AND by
 *      requiring the funds to have arrived at the session's own generated
 *      address (so even a leaked callback URL cannot be re-registered by an
 *      attacker with their own forwarding address);
 *   3. serialises concurrent callbacks for the same invoice with an advisory
 *      lock so the read-modify-write on the payment history cannot race;
 *   4. accumulates the uuid-keyed payment history and, once the confirmed
 *      total covers the (tolerance-adjusted) quote, records the payment
 *      against the invoice idempotently.
 *
 * CryptAPI retries until it receives a body of exactly "*ok*", so every
 * definitively-handled notification (including duplicates and rejected ones)
 * returns "*ok*"; only an unverifiable signature returns an error.
 *
 * @see https://docs.cryptapi.io/
 */

use CryptApiGateway\Api\CryptApiClient;
use CryptApiGateway\Api\HttpClient;
use CryptApiGateway\Config\Config;
use CryptApiGateway\Logger\Logger;
use CryptApiGateway\Models\AddressCallback;
use CryptApiGateway\Services\GatewaySettingCache;
use CryptApiGateway\Services\InvoiceService;
use CryptApiGateway\Services\PaymentCalculator;
use CryptApiGateway\Services\PaymentRepository;
use CryptApiGateway\Services\PaymentSessionService;
use CryptApiGateway\Services\PublicKeyProvider;
use CryptApiGateway\Support\Money;
use CryptApiGateway\Support\Url;
use CryptApiGateway\Validators\SignatureValidator;

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../cryptapi/autoload.php';

$gatewayModuleName = basename(__FILE__, '.php');
$gatewayParams = getGatewayVariables($gatewayModuleName);

if (empty($gatewayParams['type'])) {
    cryptapi_callback_fail(503, 'Gateway not activated');
}

// getGatewayVariables() only returns the module's own config fields — the
// system URL is not among them. Inject it from the WHMCS configuration so
// Config::systemUrl() (used to rebuild the signed callback URL) works here.
if (empty($gatewayParams['systemurl']) && class_exists('\\WHMCS\\Config\\Setting')) {
    $gatewayParams['systemurl'] = (string) \WHMCS\Config\Setting::getValue('SystemURL');
}

$config = new Config($gatewayParams);
$logger = new Logger($gatewayModuleName, $config->isDebug());

// Addresses are created with post=1, so notifications arrive as POST and the
// signature covers the raw request body — the most robust verification since
// no URL reconstruction is involved. GET deliveries are still supported as a
// fallback, where the signature covers the full URL.
$requestMethod = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
$rawBody = file_get_contents('php://input');
$signatureHeader = SignatureValidator::extractSignature(cryptapi_callback_headers());

if ($requestMethod === 'POST') {
    $payload = $_POST;
    if (empty($payload) && $rawBody !== '') {
        parse_str($rawBody, $payload);
    }
    // The tracking params (invoice_id, nonce) live in the callback URL's
    // query string; merge them in (body values win).
    if (!empty($_GET)) {
        $payload = array_merge($_GET, $payload);
    }
    $signedCandidates = [$rawBody];
} else {
    $payload = $_GET;
    $signedCandidates = Url::candidateSignedUrls($config->systemUrl(), $_SERVER);
}

$httpClient = new HttpClient();
$client = new CryptApiClient($httpClient, $logger);
$pubKeyProvider = new PublicKeyProvider($client, new GatewaySettingCache($gatewayModuleName));

// --- 1. Verify the signature (fail closed) -------------------------------- //
if (!cryptapi_callback_signature_valid($pubKeyProvider, $signedCandidates, $signatureHeader, $logger)) {
    $diagnostics = [
        'request_method' => $requestMethod,
        'signed_data' => $requestMethod === 'POST'
            ? 'raw body (' . strlen($rawBody) . ' bytes)'
            : $signedCandidates,
        'request_uri' => isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '',
        'host_header' => isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '',
        'configured_system_url' => (string) $config->get('systemurl', ''),
        'signature_header_present' => $signatureHeader !== '',
        'signature_header_length' => strlen($signatureHeader),
        'remote_ip' => isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '',
    ];
    $logger->error('Signature verification failed', 'Callback signature did not verify.', $diagnostics);
    logTransaction(
        $gatewayModuleName,
        ['params' => $payload, 'diagnostics' => $diagnostics],
        'Signature Verification Failed'
    );
    cryptapi_callback_fail(401, 'Sig not valid');
}

if (empty($payload)) {
    cryptapi_callback_fail(400, 'Empty callback');
}

$callback = AddressCallback::fromArray($payload);
$invoiceId = $callback->invoiceId();

$logger->debug('Callback received', [
    'invoice_id' => $invoiceId,
    'uuid' => $callback->uuid(),
    'coin' => $callback->coin(),
    'value_coin' => $callback->valueCoin(),
    'pending' => $callback->pending(),
]);

// --- 2. Serialise concurrent callbacks for this invoice ------------------- //
cryptapi_callback_lock($invoiceId);

$payments = new PaymentRepository();

// --- 3. Bind the notification to the originating payment session ---------- //
// The nonce embedded in the callback URL at address creation must match the
// stored copy. Empty stored/received values never match, and the comparison
// is constant-time.
$session = $payments->findByInvoiceAndNonce($invoiceId, $callback->nonce());

if ($session === null) {
    // Authentic signature but no matching session — acknowledge so CryptAPI
    // stops retrying, but do not credit anything.
    $logger->error('Session binding mismatch', 'Callback did not match a known payment session (nonce).', [
        'invoice_id' => $invoiceId,
    ]);
    logTransaction($gatewayModuleName, $callback->all(), 'Nonce Mismatch');
    cryptapi_callback_ok();
}

// Defense-in-depth on top of the nonce: the payment must have arrived at the
// address THIS session generated. CryptAPI's /create/ is unauthenticated, so
// if a callback URL ever leaked, an attacker could register their own
// address (forwarding to their own wallet) against it and pay themselves —
// producing validly-signed callbacks with a matching nonce but a different
// address_in. Those must never be counted.
if ($callback->addressIn() === '' || !hash_equals((string) $session->address_in, $callback->addressIn())) {
    $logger->error('Address mismatch', 'Callback address_in does not belong to this payment session.', [
        'invoice_id' => $invoiceId,
        'expected' => (string) $session->address_in,
        'received' => $callback->addressIn(),
    ]);
    logTransaction($gatewayModuleName, $callback->all(), 'Address Mismatch - Review');
    cryptapi_callback_ok();
}

// A payment in a different coin than the session requested cannot be counted
// towards the quote (the conversion would be wrong). The funds were still
// forwarded to the merchant, so it is logged loudly for manual review.
if ($callback->coin() !== (string) $session->coin) {
    $logger->error('Mismatched coin', 'Payment arrived in a different coin than requested.', [
        'invoice_id' => $invoiceId,
        'expected' => (string) $session->coin,
        'received' => $callback->coin(),
        'value_coin' => $callback->valueCoin(),
    ]);
    logTransaction($gatewayModuleName, $callback->all(), 'Mismatched Payment - Review');
    cryptapi_callback_ok();
}

// Without a uuid the notification cannot be recorded idempotently.
if ($callback->uuid() === '') {
    logTransaction($gatewayModuleName, $callback->all(), 'Missing UUID');
    cryptapi_callback_ok();
}

// Idempotency: session already settled -> acknowledge and stop.
if ($session->status === PaymentRepository::STATUS_PAID) {
    $logger->debug('Duplicate callback ignored', ['invoice_id' => $invoiceId, 'uuid' => $callback->uuid()]);
    logTransaction($gatewayModuleName, $callback->all(), 'Duplicate');
    cryptapi_callback_ok();
}

// --- 4. Accumulate the uuid-keyed payment history -------------------------- //
$history = json_decode((string) $session->history, true);
if (!is_array($history)) {
    $history = [];
}

$uuid = $callback->uuid();
$isNewTx = empty($history[$uuid]);
$wasPending = !$isNewTx && (int) $history[$uuid]['pending'] === 1;

if ($isNewTx) {
    $history[$uuid] = [
        'timestamp' => time(),
        'value_paid' => Money::crypto($callback->valueCoin()),
        'value_paid_fiat' => Money::format($callback->valueFiat((string) $session->currency)),
        'pending' => $callback->pending(),
        // The WHMCS transaction id the callback records; the status page uses
        // it when it settles the invoice.
        'txid_in' => $callback->transactionId(),
    ];
} else {
    $history[$uuid]['pending'] = $callback->pending();
}

$payments->updateHistory((int) $session->id, $history);

if ($isNewTx) {
    logTransaction(
        $gatewayModuleName,
        $callback->all(),
        $callback->isConfirmed() ? 'Transaction Confirmed' : 'Transaction Pending'
    );
} elseif ($wasPending && $callback->isConfirmed()) {
    logTransaction($gatewayModuleName, $callback->all(), 'Transaction Confirmed');
}

// --- 5. Never settle against a total that is not positive ------------------ //
// Quotes are checked when they are made, so this only fires if a bad value got
// in some other way. With a total of 0, "remaining" starts at 0 and even a
// pending payment would credit the invoice. Price the invoice once more; if that
// fails, keep the payment in the history and have CryptAPI send a confirmed
// callback again later.
$calculator = new PaymentCalculator();

if (!Money::isPositive((string) $session->crypto_total)) {
    try {
        (new PaymentSessionService($client, $config, $payments, $logger))->refreshQuote($session, $calculator);
        $session = $payments->findByInvoiceAndNonce($invoiceId, $callback->nonce());
    } catch (\Throwable $e) {
        $logger->error('Quote unavailable', $e->getMessage(), ['invoice_id' => $invoiceId]);
    }

    if ($session === null || !Money::isPositive((string) $session->crypto_total)) {
        logTransaction($gatewayModuleName, $callback->all(), 'Invalid Quote - Not Credited');

        if ($callback->isConfirmed()) {
            cryptapi_callback_fail(503, 'Quote unavailable');
        }

        cryptapi_callback_ok();
    }
}

// --- 6. Credit the invoice once the confirmed total covers the quote ------- //
$target = $calculator->toleranceAdjustedTotal((string) $session->crypto_total, (int) $session->tolerance);
// Only payments that came within the time limit count.
$timeLimit = $config->paymentTimeLimit();
$calc = $calculator->calc($calculator->paymentsInTime($history, $timeLimit), $target, (string) $session->fiat_total);

if (Money::compare($calc['remaining'], '0') <= 0) {
    $transactionId = $callback->transactionId();

    try {
        // Look the invoice up through the library first: a missing invoice
        // throws an exception we can acknowledge, whereas checkCbInvoiceID()
        // would die() without "*ok*" and leave CryptAPI retrying forever.
        $context = (new InvoiceService())->getContext($invoiceId);
    } catch (\Throwable $e) {
        $logger->error('Invoice lookup failed', $e->getMessage(), ['invoice_id' => $invoiceId]);
        logTransaction($gatewayModuleName, $callback->all(), 'Invoice Missing');
        cryptapi_callback_ok();
    }

    // Second idempotency net: the transaction id may already be recorded
    // (e.g. a concurrent callback that beat this one to settlement).
    if (cryptapi_transaction_exists($transactionId, $gatewayModuleName)) {
        $payments->markPaid((int) $session->id, $transactionId);
        $logger->debug('Duplicate transaction ignored', ['transid' => $transactionId]);
        logTransaction($gatewayModuleName, $callback->all(), 'Duplicate');
        cryptapi_callback_ok();
    }

    // WHMCS-canonical invoice validation (passes: existence checked above).
    $invoiceId = checkCbInvoiceID($invoiceId, $gatewayModuleName);

    // The FIAT amount owed when the session was created is what the crypto
    // quote represented, so that is what gets recorded. A shortfall against
    // the CURRENT balance can only mean the invoice changed afterwards; the
    // payment is still real, so it is recorded and flagged instead of dropped.
    $amount = Money::format((string) $session->fiat_total);
    $coversDue = Money::covers($amount, $context['amount_due'], 0.01);

    addInvoicePayment(
        $invoiceId,
        $transactionId,
        $amount,
        0, // CryptAPI fees are taken in crypto, not deducted from the FIAT total.
        $gatewayModuleName
    );

    $payments->markPaid((int) $session->id, $transactionId);

    logTransaction(
        $gatewayModuleName,
        $callback->all(),
        $coversDue ? 'Success' : 'Success (Below Balance - Review)'
    );
    $logger->debug('Payment recorded', [
        'invoice_id' => $invoiceId,
        'transaction_id' => $transactionId,
        'amount' => $amount,
    ]);

    cryptapi_callback_ok();
}

// Out of time and not fully paid: the store owner decides.
if ($calculator->timeLimitPassed($history, $timeLimit) && Money::compare($calc['remaining_pending'], '0') > 0) {
    logTransaction($gatewayModuleName, $callback->all(), 'Time Limit Passed - Review');
    cryptapi_callback_ok();
}

// --- 7. Partial payment: refresh the with-value QR for the new remainder --- //
$remainingPending = $calc['remaining_pending'];
$minTx = Money::crypto((string) $session->min_tx);
if (Money::compare($remainingPending, '0') > 0) {
    $qrAmount = Money::compare($remainingPending, $minTx) < 0 ? $minTx : $remainingPending;
    try {
        $qr = $client->getQrCode((string) $session->coin, (string) $session->address_in, $qrAmount, $config->qrCodeSize());
        $payments->updateQrValue((int) $session->id, $qr['qr_code']);
    } catch (\Throwable $e) {
        // Cosmetic only — the customer still sees the correct remaining amount.
        $logger->error('QR refresh failed', $e->getMessage(), ['invoice_id' => $invoiceId]);
    }
}

cryptapi_callback_ok();

/**
 * Send CryptAPI's expected success acknowledgement and stop.
 *
 * @return never
 */
function cryptapi_callback_ok()
{
    http_response_code(200);
    echo '*ok*';
    exit;
}

/**
 * Emit an error response (no "*ok*"), causing CryptAPI to retry later.
 *
 * @param int    $status
 * @param string $message
 * @return never
 */
function cryptapi_callback_fail($status, $message)
{
    http_response_code($status);
    echo $message;
    exit;
}

/**
 * Verify the signature against the candidate URL reconstructions, refetching
 * the public key once if the cached copy fails (it may be stale).
 *
 * @param PublicKeyProvider $provider
 * @param string[]          $candidates
 * @param string            $signatureHeader
 * @param Logger            $logger
 * @return bool
 */
function cryptapi_callback_signature_valid(PublicKeyProvider $provider, array $candidates, $signatureHeader, Logger $logger)
{
    foreach ([false, true] as $forceRefresh) {
        try {
            $validator = new SignatureValidator($provider->get($forceRefresh));
            foreach ($candidates as $candidate) {
                if ($validator->verify((string) $candidate, $signatureHeader)) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            $logger->error('Signature verification error', $e->getMessage(), []);
        }
    }
    return false;
}

/**
 * Acquire a MySQL advisory lock for the invoice so concurrent callbacks are
 * processed one at a time. The lock is released automatically when the request
 * ends; a shutdown handler releases it explicitly for pooled connections.
 *
 * @param int $invoiceId
 * @return void
 */
function cryptapi_callback_lock($invoiceId)
{
    if ($invoiceId <= 0 || !class_exists('\\WHMCS\\Database\\Capsule')) {
        return;
    }
    $lockName = 'cryptapi_invoice_' . (int) $invoiceId;
    try {
        \WHMCS\Database\Capsule::connection()->select('SELECT GET_LOCK(?, ?)', [$lockName, 10]);
        register_shutdown_function(function () use ($lockName) {
            try {
                \WHMCS\Database\Capsule::connection()->select('SELECT RELEASE_LOCK(?)', [$lockName]);
            } catch (\Throwable $e) {
                // Best effort — the lock also releases when the connection closes.
            }
        });
    } catch (\Throwable $e) {
        // If locking is unavailable, the idempotency checks still prevent
        // double-crediting; proceed without the lock.
    }
}

/**
 * Best-effort retrieval of request headers across SAPIs.
 *
 * @return array<string,string>
 */
function cryptapi_callback_headers()
{
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            return $headers;
        }
    }

    $headers = [];
    foreach ($_SERVER as $key => $value) {
        if (strpos($key, 'HTTP_') === 0) {
            $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
            $headers[$name] = $value;
        }
    }
    return $headers;
}

/**
 * Whether a payment with the given transaction id has already been recorded
 * for this gateway.
 *
 * @param string $transactionId
 * @param string $gatewayModuleName
 * @return bool
 */
function cryptapi_transaction_exists($transactionId, $gatewayModuleName)
{
    if ($transactionId === '' || !class_exists('\\WHMCS\\Database\\Capsule')) {
        return false;
    }

    return \WHMCS\Database\Capsule::table('tblaccounts')
        ->where('transid', $transactionId)
        ->where('gateway', $gatewayModuleName)
        ->exists();
}
