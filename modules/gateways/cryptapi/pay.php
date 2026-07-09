<?php

/**
 * CryptAPI payment-session creation endpoint.
 *
 * Invoked when a customer picks a coin and clicks Pay on an invoice. It quotes
 * the invoice's outstanding balance in the chosen coin, generates a CryptAPI
 * payment address bound to a per-session nonce, stores the session and sends
 * the customer back to the invoice, which now renders the payment panel.
 *
 * Creating the session here (rather than in cryptapi_link) means an address is
 * only generated on an explicit click, not on every invoice page view.
 */

use CryptApiGateway\Api\CryptApiClient;
use CryptApiGateway\Api\HttpClient;
use CryptApiGateway\Config\Config;
use CryptApiGateway\Exception\BelowMinimumException;
use CryptApiGateway\Logger\Logger;
use CryptApiGateway\Services\CoinRegistry;
use CryptApiGateway\Services\GatewaySettingCache;
use CryptApiGateway\Services\InvoiceService;
use CryptApiGateway\Services\PaymentRepository;
use CryptApiGateway\Services\PaymentSessionService;

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/autoload.php';

$gatewayModuleName = 'cryptapi';
$gatewayParams = getGatewayVariables($gatewayModuleName);

// Bail if the gateway is not activated.
if (empty($gatewayParams['type'])) {
    die('CryptAPI payment gateway is not activated.');
}

// getGatewayVariables() only returns the module's own config fields — the
// system URL is not among them. Inject it from the WHMCS configuration.
if (empty($gatewayParams['systemurl']) && class_exists('\\WHMCS\\Config\\Setting')) {
    $gatewayParams['systemurl'] = (string) \WHMCS\Config\Setting::getValue('SystemURL');
}

$config = new Config($gatewayParams);
$logger = new Logger($gatewayModuleName, $config->isDebug());

$systemUrl = $config->systemUrl();
$invoiceId = isset($_REQUEST['invoice_id']) ? (int) $_REQUEST['invoice_id'] : 0;
$coin = isset($_REQUEST['coin']) ? strtolower(trim((string) $_REQUEST['coin'])) : '';
$invoiceUrl = $systemUrl . '/viewinvoice.php?id=' . $invoiceId;

/**
 * Redirect the browser and stop execution.
 *
 * @param string $url
 * @return never
 */
$redirectAndExit = function ($url) {
    header('Location: ' . $url);
    exit;
};

if ($invoiceId <= 0) {
    $redirectAndExit($systemUrl . '/clientarea.php');
}

// Only an explicit click on the Pay button may create a session. The button's
// name/value is included by browsers solely when the button itself triggered
// the submission; WHMCS templates auto-submit gateway payment forms in some
// flows via form.submit(), which carries no button value (and bypasses the
// coin "required" validation). Those submissions bounce back to the invoice.
if (empty($_POST['cryptapi_confirm'])) {
    $redirectAndExit($invoiceUrl);
}

// The customer must be logged in and own the invoice. This keeps invoice
// details private and prevents third parties from probing invoice values.
$loggedInClientId = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
if ($loggedInClientId <= 0) {
    $redirectAndExit($systemUrl . '/login.php');
}

try {
    $invoices = new InvoiceService();
    $context = $invoices->getContext($invoiceId);

    if ($context['userid'] !== $loggedInClientId) {
        // Do not disclose whether the invoice exists; send them to their area.
        $logger->error('Ownership check failed', 'Client attempted to pay an invoice they do not own.', [
            'invoice_id' => $invoiceId,
            'client_id' => $loggedInClientId,
        ]);
        $redirectAndExit($systemUrl . '/clientarea.php');
    }

    // Only invoices that can actually take a payment may start a session.
    $unpayable = ['Paid', 'Cancelled', 'Refunded', 'Draft'];
    if (in_array($context['status'], $unpayable, true) || (float) $context['amount_due'] <= 0) {
        $redirectAndExit($invoiceUrl);
    }

    $httpClient = new HttpClient();
    $client = new CryptApiClient($httpClient, $logger);
    $registry = new CoinRegistry($client, new GatewaySettingCache($gatewayModuleName));

    // The submitted coin must be one this installation enabled AND CryptAPI
    // supports — it flows into outbound API URL paths.
    $enabled = $registry->enabledCoins($config);
    if ($coin === '' || !isset($enabled[$coin])) {
        $redirectAndExit($invoiceUrl . '&cryptapierror=nocoin');
    }

    $payments = new PaymentRepository();

    // Reuse an existing un-paid session instead of generating another
    // address when it is for the same coin — and never abandon a session
    // that already received a payment (even an unconfirmed one): its funds
    // must stay visible on the invoice until settled.
    $existing = $payments->findLatestByInvoice($invoiceId);
    if ($existing !== null && $existing->status === PaymentRepository::STATUS_PENDING) {
        $history = json_decode((string) $existing->history, true);
        if ((string) $existing->coin === $coin || (is_array($history) && !empty($history))) {
            $redirectAndExit($invoiceUrl);
        }
    }

    $sessions = new PaymentSessionService($client, $config, $payments, $logger);
    $sessions->createForInvoice(
        $invoiceId,
        $coin,
        $enabled[$coin]['address'],
        $context['amount_due'],
        $context['currency'],
        $systemUrl . '/modules/gateways/callback/' . $gatewayModuleName . '.php'
    );

    $redirectAndExit($invoiceUrl);
} catch (BelowMinimumException $e) {
    $ctx = $e->getContext();
    $min = isset($ctx['minimum']) ? rawurlencode($ctx['minimum'] . ' ' . strtoupper($coin)) : '';
    $logger->debug('Below-minimum payment refused', $ctx);
    $redirectAndExit($invoiceUrl . '&cryptapierror=belowmin' . ($min !== '' ? '&min=' . $min : ''));
} catch (\Throwable $e) {
    $logger->error('Payment session creation failed', $e->getMessage(), [
        'invoice_id' => $invoiceId,
        'coin' => $coin,
    ]);
    $redirectAndExit($invoiceUrl . '&cryptapierror=api');
}
