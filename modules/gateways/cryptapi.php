<?php

/**
 * CryptAPI Cryptocurrency Payment Gateway for WHMCS.
 *
 * CryptAPI has no hosted checkout page, so — like the official WooCommerce
 * plugin this module mirrors — the payment UI lives on the WHMCS invoice
 * itself: the customer picks a coin, the module generates a CryptAPI payment
 * address for the invoice's outstanding balance, and the invoice page shows
 * the address, QR codes, live payment progress and history while CryptAPI
 * notifies the callback endpoint about each (pending and confirmed) payment.
 *
 * Files:
 *   modules/gateways/cryptapi.php            - this gateway definition + UI
 *   modules/gateways/cryptapi/pay.php        - creates the payment address
 *   modules/gateways/cryptapi/status.php     - AJAX status polling endpoint
 *   modules/gateways/callback/cryptapi.php   - handles CryptAPI callbacks
 *   modules/gateways/cryptapi/src/           - shared library (CryptApiGateway\)
 *
 * @see https://docs.cryptapi.io/
 */

use CryptApiGateway\Config\Config;
use CryptApiGateway\Services\PaymentCalculator;
use CryptApiGateway\Services\PaymentRepository;
use CryptApiGateway\Support\Coins;
use CryptApiGateway\Support\Money;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/cryptapi/autoload.php';

/**
 * Gateway metadata.
 *
 * @return array<string,mixed>
 */
function cryptapi_MetaData()
{
    return [
        'DisplayName' => 'CryptAPI Cryptocurrency',
        'APIVersion' => '1.1',
        // The module renders its own payment UI; WHMCS must not show local
        // credit card fields.
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    ];
}

/**
 * Gateway configuration options rendered in the WHMCS admin area under
 * Configuration > Apps & Integrations > CryptAPI.
 *
 * Mirrors the official WooCommerce plugin's settings form: after the general
 * options, every coin CryptAPI currently supports gets its own address field
 * (the list comes from /info/, cached for an hour). A coin is offered to
 * customers exactly when its address is filled in — leaving a field empty
 * disables that coin, so no separate enable checkbox is needed.
 *
 * The field keys here are the same keys read by CryptApiGateway\Config\Config
 * and CryptApiGateway\Services\CoinRegistry ("{ticker}_address").
 *
 * @return array<string,array<string,mixed>>
 */
function cryptapi_config()
{
    $fields = [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => 'CryptAPI Cryptocurrency',
        ],
        'domainVerified' => [
            'FriendlyName' => 'Domain Verified',
            'Type' => 'yesno',
            'Description' => 'Tick once you have verified your domain with CryptAPI.'
                . ' This only hides the verification notice.',
        ],
        'tolerance' => [
            'FriendlyName' => 'Payment Tolerance (%)',
            'Type' => 'text',
            'Size' => '3',
            'Default' => '0',
            'Description' => 'Accept underpayments up to this percentage (0-10). 1% is a safe value to'
                . ' absorb exchange withdrawal fees and small customer mistakes; 0 requires the exact amount.'
                . ' Higher values may result in fund loss.',
        ],
        'refreshValueInterval' => [
            'FriendlyName' => 'Refresh Converted Value',
            'Type' => 'dropdown',
            'Options' => [
                '300' => 'Every 5 Minutes',
                '600' => 'Every 10 Minutes',
                '900' => 'Every 15 Minutes',
                '1800' => 'Every 30 Minutes',
                '3600' => 'Every 60 Minutes',
                '0' => 'Never',
            ],
            'Default' => '300',
            'Description' => 'How often the FIAT-to-crypto conversion is re-quoted with real-time rates while'
                . ' the customer has not paid yet. Keeping this at 5 minutes is recommended for volatile coins.',
        ],
        'qrCodeSize' => [
            'FriendlyName' => 'QR Code Size',
            'Type' => 'text',
            'Size' => '4',
            'Default' => '300',
            'Description' => 'QR code image size in pixels (100-800).',
        ],
        'colorScheme' => [
            'FriendlyName' => 'Color Scheme',
            'Type' => 'dropdown',
            'Options' => [
                'light' => 'Light',
                'dark' => 'Dark',
                'auto' => 'Auto',
            ],
            'Default' => 'light',
            'Description' => 'Color scheme of the payment panel; Auto follows the visitor\'s system preference.',
        ],
        'showBranding' => [
            'FriendlyName' => 'Show CryptAPI Branding',
            'Type' => 'yesno',
            'Default' => 'on',
            'Description' => 'Show the CryptAPI logo and credits below the payment panel.',
        ],
        'debugMode' => [
            'FriendlyName' => 'Debug Logging',
            'Type' => 'yesno',
            'Description' => 'Log API requests and incoming callbacks to Utilities > Logs > Module Log.',
        ],
    ];

    $notice = cryptapi_admin_domain_notice();
    if ($notice !== '') {
        $fields['UsageNotes'] = [
            'Type' => 'System',
            'Value' => $notice,
        ];
    }

    return $fields + cryptapi_admin_coin_fields();
}

/**
 * The domain verification notice shown at the top of the settings page.
 *
 * CryptAPI only creates payment addresses for callbacks on a verified
 * domain, and the callbacks go to the WHMCS System URL. Ported from the
 * official WooCommerce plugin's notice. WHMCS gateway settings have no room
 * for that plugin's one-click "hide this notice" button, so the notice stays
 * until the admin ticks "Domain Verified" and saves.
 *
 * WHMCS also loads this config outside the admin area (getGatewayVariables()
 * in pay.php, status.php and the callback), so the notice is only built for
 * admin pages and never runs during a payment.
 *
 * @return string HTML, or '' outside the admin area or once the admin has
 *                ticked "Domain Verified".
 */
function cryptapi_admin_domain_notice()
{
    if (!defined('ADMINAREA')) {
        return '';
    }

    $verified = (new \CryptApiGateway\Services\GatewaySettingCache('cryptapi'))->get('domainVerified');
    if (in_array(strtolower(trim((string) $verified)), ['1', 'on', 'yes', 'true'], true)) {
        return '';
    }

    $systemUrl = class_exists('\\WHMCS\\Config\\Setting')
        ? trim((string) \WHMCS\Config\Setting::getValue('SystemURL'))
        : '';
    $domain = (string) parse_url($systemUrl, PHP_URL_HOST);
    if ($domain === '') {
        $domain = $systemUrl;
    }
    $domainHtml = $domain !== '' ? '<code>' . cryptapi_ui_e($domain) . '</code>' : 'your domain';

    return '<strong>Verify your domain so customers can pay</strong><br />'
        . 'CryptAPI only creates payment addresses for verified domains. Until you verify ' . $domainHtml
        . ', customers can\'t pay with CryptAPI. You only need to do this once, with a DNS TXT record or an'
        . ' HTTPS file. Payment addresses you already created keep working.<br /><br />'
        . '<a class="btn btn-primary btn-sm" href="https://cryptapi.io/verify_domain/" target="_blank"'
        . ' rel="noopener">Verify your domain</a> '
        . '<a class="btn btn-default btn-sm"'
        . ' href="https://docs.cryptapi.io/kb/developers/how-to-verify-your-callback-domain" target="_blank"'
        . ' rel="noopener">Step-by-step guide</a><br /><br />'
        . 'When you\'re done, tick <strong>Domain Verified</strong> below and save to hide this notice.';
}

/**
 * One address field per supported coin, sorted by display name.
 *
 * The list is served from the 1-hour database cache. On API failure the old
 * list is kept and tried again after 5 minutes; when there is no old list, no
 * coin fields are rendered — WHMCS leaves the unrendered fields' saved values
 * untouched, so a temporary outage never wipes configured addresses.
 *
 * @return array<string,array<string,mixed>>
 */
function cryptapi_admin_coin_fields()
{
    try {
        $logger = new \CryptApiGateway\Logger\Logger('cryptapi', false);
        $client = new \CryptApiGateway\Api\CryptApiClient(
            new \CryptApiGateway\Api\HttpClient(['timeout' => 10, 'connect_timeout' => 5, 'max_retries' => 1]),
            $logger
        );
        $registry = new \CryptApiGateway\Services\CoinRegistry(
            $client,
            new \CryptApiGateway\Services\GatewaySettingCache('cryptapi')
        );
        $coins = $registry->supportedCoins();
    } catch (\Throwable $e) {
        return [];
    }

    uasort($coins, function ($a, $b) {
        return strcasecmp($a['name'], $b['name']);
    });

    $fields = [];
    foreach ($coins as $ticker => $coin) {
        // The API name already disambiguates tokens ("USDT (TRC20)"), so the
        // ticker would only repeat it. The logo rides along in the label;
        // the instruction sits under the input in small print (styles are
        // inline — gateway config pages don't load the module's CSS).
        $logo = trim((string) $coin['logo']);
        $label = ($logo !== ''
                ? '<img src="' . cryptapi_ui_e($logo) . '" alt="" width="20" height="20"'
                    . ' style="vertical-align:middle;margin-right:6px;" loading="lazy" />'
                : '')
            . cryptapi_ui_e($coin['name']);
        $hint = 'Insert your ' . $coin['name'] . ' address here.'
            . ' Leave empty to skip this cryptocurrency.';
        $fields[$ticker . '_address'] = [
            'FriendlyName' => $label,
            'Type' => 'text',
            'Size' => '60',
            'Description' => '<br /><span style="font-size:12px;color:#8a8a8a;">'
                . cryptapi_ui_e($hint) . '</span>',
        ];
    }

    return $fields;
}

/**
 * Renders the payment UI on the invoice.
 *
 * Two states:
 *  - no active payment session: a coin-selection form that POSTs to pay.php,
 *    which generates the address only on an explicit click;
 *  - active session: the full payment panel (QR codes, address, amounts,
 *    conversion countdown, live status) fed by status.php polling.
 *
 * @param array<string,mixed> $params WHMCS gateway/invoice parameters.
 * @return string HTML.
 */
function cryptapi_link($params)
{
    $config = new Config($params);
    $invoiceId = (int) $params['invoiceid'];

    try {
        $payments = new PaymentRepository();
        $session = $payments->findLatestByInvoice($invoiceId);
    } catch (\Throwable $e) {
        $session = null;
    }

    $wantsSwitch = !empty($_GET['cryptapiswitch']);

    $body = null;
    if ($session !== null && $session->status === PaymentRepository::STATUS_PENDING) {
        $history = json_decode((string) $session->history, true);
        $hasHistory = is_array($history) && !empty($history);

        // Switching coin is only offered while nothing was paid yet; once a
        // payment (even unconfirmed) exists the session must stay visible.
        if (!$wantsSwitch || $hasHistory) {
            $body = cryptapi_ui_payment_panel($config, $params, $session);
        }
    }
    if ($body === null) {
        $body = cryptapi_ui_coin_form($config, $params);
    }

    // WHMCS injects this HTML into the invoice header's half-width
    // payment-button column. The wrapper is relocated by payment.js to sit
    // full-width below that header row (there is no template hook for
    // full-width gateway output).
    return '<div class="ca_invoice_ui">'
        . cryptapi_ui_assets($config, $params)
        . cryptapi_ui_notice()
        . $body
        . '</div>';
}

/*
 * No cryptapi_refund() — intentionally.
 *
 * Cryptocurrency payments are not reversible and CryptAPI has no refund API;
 * returning funds to a customer is a manual payout performed outside WHMCS.
 * Omitting the function keeps WHMCS' "Refund through gateway" option disabled,
 * so admins can only record refunds as credit/manual entries. Do not add this
 * function.
 */

/**
 * Stylesheet + script tags for the payment UI (loaded from the module's
 * static folder so the module stays template-agnostic).
 *
 * @param Config              $config
 * @param array<string,mixed> $params
 * @return string
 */
function cryptapi_ui_assets(Config $config, $params)
{
    $base = rtrim((string) $params['systemurl'], '/') . '/modules/gateways/cryptapi/static';
    $dir = __DIR__ . '/cryptapi/static';

    // File mtime as cache buster so browsers pick up updated assets.
    $cssVersion = @filemtime($dir . '/cryptapi.css') ?: '1.0.0';
    $jsVersion = @filemtime($dir . '/payment.js') ?: '1.0.0';

    return '<link rel="stylesheet" href="' . cryptapi_ui_e($base . '/cryptapi.css?v=' . $cssVersion) . '" />'
        . '<script src="' . cryptapi_ui_e($base . '/payment.js?v=' . $jsVersion) . '" defer></script>';
}

/**
 * A user-facing notice for errors bounced back from pay.php via query params.
 *
 * @return string
 */
function cryptapi_ui_notice()
{
    if (empty($_GET['cryptapierror'])) {
        return '';
    }

    switch ($_GET['cryptapierror']) {
        case 'nocoin':
            $message = 'Please select a cryptocurrency.';
            break;
        case 'belowmin':
            $message = 'The invoice value is below the minimum for the selected cryptocurrency'
                . (isset($_GET['min']) ? ' (minimum: ' . cryptapi_ui_e($_GET['min']) . ')' : '')
                . '. Please choose a different one.';
            break;
        default:
            $message = 'There was an error setting up the payment. Please try again or choose a'
                . ' different payment method.';
            break;
    }

    return '<div class="ca_error">' . $message . '</div>';
}

/**
 * The coin-selection form shown before a payment session exists.
 *
 * Each enabled coin renders as a radio "card" with the logo CryptAPI serves
 * in /info/ — a native <select> cannot show images, and a JS select library
 * would be template-dependent (the reason the official WooCommerce plugin
 * gates its logo dropdown behind a "may break templates" warning).
 *
 * @param Config              $config
 * @param array<string,mixed> $params
 * @return string
 */
function cryptapi_ui_coin_form(Config $config, $params)
{
    $coins = cryptapi_ui_enabled_coins($config, $params);

    if (empty($coins)) {
        return '<div class="ca_error">Cryptocurrency payments are temporarily unavailable.'
            . ' Please choose a different payment method or try again later.</div>';
    }

    $systemUrl = rtrim((string) $params['systemurl'], '/');
    $action = $systemUrl . '/modules/gateways/cryptapi/pay.php';
    $invoiceId = (int) $params['invoiceid'];
    $payNow = isset($params['langpaynow']) && $params['langpaynow'] !== ''
        ? (string) $params['langpaynow']
        : 'Pay Now';

    $preselect = count($coins) === 1;
    $options = '';
    foreach ($coins as $ticker => $coin) {
        $logo = trim((string) $coin['logo']);
        $options .= '<label class="ca_coin_option">'
            . '<input type="radio" name="coin" value="' . cryptapi_ui_e($ticker) . '"'
            . ($preselect ? ' checked' : '') . ' required />'
            . ($logo !== ''
                ? '<img src="' . cryptapi_ui_e($logo) . '" alt="" width="24" height="24" loading="lazy" />'
                : '')
            . '<span>' . cryptapi_ui_e($coin['name']) . '</span>'
            . '</label>';
    }

    // The submit control carries a name/value pair, which browsers only
    // include when the button itself triggers the submission. WHMCS templates
    // auto-submit gateway payment forms in some flows (the "redirecting you
    // to the gateway" behaviour) via form.submit(), which sends no button
    // value — pay.php requires it, so only a real click creates a session.
    return '<form action="' . cryptapi_ui_e($action) . '" method="post"'
        . ' class="ca_coin_form ' . cryptapi_ui_e($config->colorScheme()) . '">'
        . '<input type="hidden" name="invoice_id" value="' . $invoiceId . '" />'
        . '<div class="ca_coin_prompt">Choose a cryptocurrency to pay with:</div>'
        . '<div class="ca_coin_grid">' . $options . '</div>'
        . '<button type="submit" name="cryptapi_confirm" value="1" class="btn btn-primary">'
        . cryptapi_ui_e($payNow) . '</button>'
        . '</form>';
}

/**
 * The full payment panel for an active session (WHMCS port of the official
 * WooCommerce plugin's order-received payment UI).
 *
 * @param Config              $config
 * @param array<string,mixed> $params
 * @param object              $session Row from PaymentRepository.
 * @return string
 */
function cryptapi_ui_payment_panel(Config $config, $params, $session)
{
    $systemUrl = rtrim((string) $params['systemurl'], '/');
    $invoiceId = (int) $session->invoiceid;
    $coin = Coins::displaySymbol((string) $session->coin);
    $coinLabel = cryptapi_ui_coin_name((string) $session->coin, $config);
    $address = (string) $session->address_in;
    $cryptoTotal = (string) $session->crypto_total;
    $minTx = (string) $session->min_tx;
    $scheme = $config->colorScheme();
    $refreshInterval = $config->refreshInterval();

    $history = json_decode((string) $session->history, true);
    if (!is_array($history)) {
        $history = [];
    }

    $calculator = new PaymentCalculator();
    $calc = $calculator->calc($history, $cryptoTotal, (string) $session->fiat_total);
    $remainingPending = $calc['remaining_pending'];
    if (Money::compare($remainingPending, '0') <= 0) {
        $remainingPending = '0';
    } elseif (Money::compare($remainingPending, $minTx) < 0) {
        // A positive remainder below the coin minimum can only be paid by
        // sending the minimum.
        $remainingPending = $minTx;
    }

    // Currency display decoration (e.g. "$" prefix).
    $prefix = '';
    $suffix = '';
    try {
        $context = (new \CryptApiGateway\Services\InvoiceService())->getContext($invoiceId);
        $prefix = $context['currency_prefix'];
        $suffix = $context['currency_suffix'];
    } catch (\Throwable $e) {
        // Cosmetic only; fall back to the bare amount.
    }

    // Only base coins render a scannable amount-embedding QR (mirrors the
    // official plugin's allowed list); tokens show the address QR only.
    $valueQrCoins = ['btc', 'eth', 'bch', 'ltc', 'miota'];
    $hasValueQr = in_array(strtolower((string) $session->coin), $valueQrCoins, true);

    $statusUrl = $systemUrl . '/modules/gateways/cryptapi/status.php?invoice_id=' . $invoiceId;
    $switchUrl = $systemUrl . '/viewinvoice.php?id=' . $invoiceId . '&cryptapiswitch=1';
    $counter = max(0, ((int) $session->last_price_update + $refreshInterval) - time());
    $qrSizeCss = $config->qrCodeSize() + 20;

    $displayTotal = cryptapi_ui_trim_crypto($remainingPending);
    $displayFiat = Money::format((string) $session->fiat_total);
    $displayMin = cryptapi_ui_trim_crypto($minTx);

    ob_start();
    ?>
<div class="ca_payment-panel <?php echo cryptapi_ui_e($scheme); ?>"
     data-status-url="<?php echo cryptapi_ui_e($statusUrl); ?>"
     data-counter="<?php echo (int) $counter; ?>"
     data-refresh-enabled="<?php echo $refreshInterval > 0 ? '1' : '0'; ?>">
    <div class="ca_payment_details">
        <div class="ca_payments_wrapper">
            <div class="ca_qrcode_wrapper" style="width: <?php echo (int) $qrSizeCss; ?>px;">
                <div class="inner-wrapper">
                    <figure>
                        <img class="ca_qrcode no_value"
                             src="data:image/png;base64,<?php echo cryptapi_ui_e((string) $session->qr_code); ?>"
                             alt="QR Code without amount"/>
                        <?php if ($hasValueQr) { ?>
                        <img class="ca_qrcode value" style="display:none;"
                             src="data:image/png;base64,<?php echo cryptapi_ui_e((string) $session->qr_code_value); ?>"
                             alt="QR Code with amount"/>
                        <?php } ?>
                        <div class="ca_qrcode_coin"><?php echo cryptapi_ui_e($coinLabel); ?></div>
                    </figure>
                    <?php if ($hasValueQr) { ?>
                    <div class="ca_qrcode_buttons">
                        <button type="button" class="ca_qrcode_btn no_value active" aria-label="Show QR Code without amount">ADDRESS</button>
                        <button type="button" class="ca_qrcode_btn value" aria-label="Show QR Code with amount">WITH AMOUNT</button>
                    </div>
                    <?php } ?>
                </div>
            </div>
            <div class="ca_details_box">
                <div class="ca_details_text">
                    PLEASE SEND
                    <button type="button" class="ca_copy ca_details_copy" data-tocopy="<?php echo cryptapi_ui_e($displayTotal); ?>">
                        <span><b class="ca_value"><?php echo cryptapi_ui_e($displayTotal); ?></b></span>
                        <span><b><?php echo cryptapi_ui_e($coin); ?></b></span>
                        <span class="ca_tooltip ca_copy_icon_tooltip tip">COPY</span>
                        <span class="ca_tooltip ca_copy_icon_tooltip success" style="display: none">COPIED!</span>
                    </button>
                    <strong>(<?php echo cryptapi_ui_e($prefix); ?><span class="ca_fiat_total"><?php echo cryptapi_ui_e($displayFiat); ?></span><?php echo cryptapi_ui_e($suffix); ?>)</strong>
                </div>
                <div class="ca_payment_notification ca_notification_payment_received" style="display: none;">
                    So far you sent <strong><span class="ca_notification_ammount"></span></strong>. Please send a
                    new payment to complete the invoice, as requested above.
                </div>
                <div class="ca_payment_notification ca_notification_remaining" style="display: none">
                    <strong>Notice</strong>: For technical reasons, the minimum amount for each transaction is
                    <?php echo cryptapi_ui_e($displayMin . ' ' . $coin); ?>, so we adjusted the value by adding
                    the remaining to it.
                </div>
                <?php if ($refreshInterval > 0) { ?>
                <div class="ca_time_refresh">
                    The <?php echo cryptapi_ui_e($coin); ?> conversion rate will be adjusted in
                    <span class="ca_time_seconds_count" data-soon="a moment"
                          data-seconds="<?php echo (int) $counter; ?>"><?php echo cryptapi_ui_e(cryptapi_ui_timer($counter)); ?></span>
                </div>
                <?php } ?>
                <div class="ca_send_warning">
                    Note: If using an exchange please add the exchange fee to the sent amount. Exchanges
                    usually deduct the fee from the sent amount.
                </div>
                <div class="ca_details_input">
                    <span><?php echo cryptapi_ui_e($address); ?></span>
                    <button type="button" class="ca_copy ca_copy_icon" data-tocopy="<?php echo cryptapi_ui_e($address); ?>">
                        <span class="ca_tooltip ca_copy_icon_tooltip tip">COPY</span>
                        <span class="ca_tooltip ca_copy_icon_tooltip success" style="display: none">COPIED!</span>
                    </button>
                    <div class="ca_loader"></div>
                </div>
                <?php if ((float) $minTx > 0) { ?>
                <div class="ca_min_amount">
                    Minimum amount per transaction:
                    <strong><?php echo cryptapi_ui_e($displayMin . ' ' . $coin); ?></strong>
                </div>
                <?php } ?>
            </div>
            <div class="ca_buttons_container">
                <a class="ca_show_qr active" href="#" aria-label="Show or hide the QR code">
                    <span class="ca_show_qr_open">Open QR CODE</span>
                    <span class="ca_show_qr_close active">Close QR CODE</span>
                </a>
            </div>
            <?php if (empty($history)) { ?>
            <div class="ca_switch_coin">
                <a href="<?php echo cryptapi_ui_e($switchUrl); ?>">Pay with a different cryptocurrency</a>
            </div>
            <?php } ?>
            <?php if ($config->showBranding()) { ?>
            <div class="ca_branding">
                <a href="https://cryptapi.io/" target="_blank" rel="noopener">
                    <span>Powered by</span>
                    <img width="94" src="<?php echo cryptapi_ui_e($systemUrl . '/modules/gateways/cryptapi/static/files/200_logo_ca.png'); ?>" alt="CryptAPI Logo"/>
                </a>
            </div>
            <?php } ?>
        </div>
        <div class="ca_payment_processing" style="display: none;">
            <div class="ca_payment_processing_icon">
                <div class="ca_loader_payment_processing"></div>
            </div>
            <h2>Your payment is being processed!</h2>
            <h5>Processing can take some time depending on the blockchain.</h5>
        </div>
        <div class="ca_payment_confirmed" style="display: none;">
            <div class="ca_payment_confirmed_icon">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">
                    <path fill="#66BB6A"
                          d="M504 256c0 136.967-111.033 248-248 248S8 392.967 8 256 119.033 8 256 8s248 111.033 248 248zM227.314 387.314l184-184c6.248-6.248 6.248-16.379 0-22.627l-22.627-22.627c-6.248-6.249-16.379-6.249-22.628 0L216 308.118l-70.059-70.059c-6.248-6.248-16.379-6.248-22.628 0l-22.627 22.627c-6.248 6.248-6.248 16.379 0 22.627l104 104c6.249 6.249 16.379 6.249 22.628.001z"></path>
                </svg>
            </div>
            <h2>Your payment has been confirmed!</h2>
        </div>
        <div class="ca_history" style="display: none;">
            <table class="ca_history_fill">
                <tr class="ca_history_header">
                    <th><strong>Time</strong></th>
                    <th><strong>Value Paid</strong></th>
                    <th><strong>FIAT Value</strong></th>
                </tr>
            </table>
        </div>
        <div class="ca_progress">
            <div class="ca_progress_icon waiting_payment done">
                <svg width="60" height="60" viewBox="0 0 50 50" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <path d="M49.2188 25C49.2188 38.3789 38.3789 49.2188 25 49.2188C11.6211 49.2188 0.78125 38.3789 0.78125 25C0.78125 11.6211 11.6211 0.78125 25 0.78125C38.3789 0.78125 49.2188 11.6211 49.2188 25ZM35.1953 22.1777L28.125 29.5508V11.7188C28.125 10.4199 27.0801 9.375 25.7812 9.375H24.2188C22.9199 9.375 21.875 10.4199 21.875 11.7188V29.5508L14.8047 22.1777C13.8965 21.2305 12.3828 21.2109 11.4551 22.1387L10.3906 23.2129C9.47266 24.1309 9.47266 25.6152 10.3906 26.5234L23.3398 39.4824C24.2578 40.4004 25.7422 40.4004 26.6504 39.4824L39.6094 26.5234C40.5273 25.6055 40.5273 24.1211 39.6094 23.2129L38.5449 22.1387C37.6172 21.2109 36.1035 21.2305 35.1953 22.1777V22.1777Z"
                          fill="#0B4B70"/>
                </svg>
                <p>Waiting for payment</p>
            </div>
            <div class="ca_progress_icon waiting_network">
                <svg width="60" height="60" viewBox="0 0 50 50" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <path d="M46.875 15.625H3.125C1.39912 15.625 0 14.2259 0 12.5V6.25C0 4.52412 1.39912 3.125 3.125 3.125H46.875C48.6009 3.125 50 4.52412 50 6.25V12.5C50 14.2259 48.6009 15.625 46.875 15.625ZM42.1875 7.03125C40.8931 7.03125 39.8438 8.08057 39.8438 9.375C39.8438 10.6694 40.8931 11.7188 42.1875 11.7188C43.4819 11.7188 44.5312 10.6694 44.5312 9.375C44.5312 8.08057 43.4819 7.03125 42.1875 7.03125ZM35.9375 7.03125C34.6431 7.03125 33.5938 8.08057 33.5938 9.375C33.5938 10.6694 34.6431 11.7188 35.9375 11.7188C37.2319 11.7188 38.2812 10.6694 38.2812 9.375C38.2812 8.08057 37.2319 7.03125 35.9375 7.03125ZM46.875 31.25H3.125C1.39912 31.25 0 29.8509 0 28.125V21.875C0 20.1491 1.39912 18.75 3.125 18.75H46.875C48.6009 18.75 50 20.1491 50 21.875V28.125C50 29.8509 48.6009 31.25 46.875 31.25ZM42.1875 22.6562C40.8931 22.6562 39.8438 23.7056 39.8438 25C39.8438 26.2944 40.8931 27.3438 42.1875 27.3438C43.4819 27.3438 44.5312 26.2944 44.5312 25C44.5312 23.7056 43.4819 22.6562 42.1875 22.6562ZM35.9375 22.6562C34.6431 22.6562 33.5938 23.7056 33.5938 25C33.5938 26.2944 34.6431 27.3438 35.9375 27.3438C37.2319 27.3438 38.2812 26.2944 38.2812 25C38.2812 23.7056 37.2319 22.6562 35.9375 22.6562ZM46.875 46.875H3.125C1.39912 46.875 0 45.4759 0 43.75V37.5C0 35.7741 1.39912 34.375 3.125 34.375H46.875C48.6009 34.375 50 35.7741 50 37.5V43.75C50 45.4759 48.6009 46.875 46.875 46.875ZM42.1875 38.2812C40.8931 38.2812 39.8438 39.3306 39.8438 40.625C39.8438 41.9194 40.8931 42.9688 42.1875 42.9688C43.4819 42.9688 44.5312 41.9194 44.5312 40.625C44.5312 39.3306 43.4819 38.2812 42.1875 38.2812ZM35.9375 38.2812C34.6431 38.2812 33.5938 39.3306 33.5938 40.625C33.5938 41.9194 34.6431 42.9688 35.9375 42.9688C37.2319 42.9688 38.2812 41.9194 38.2812 40.625C38.2812 39.3306 37.2319 38.2812 35.9375 38.2812Z"
                          fill="#0B4B70"/>
                </svg>
                <p>Waiting for network confirmation</p>
            </div>
            <div class="ca_progress_icon payment_done">
                <svg width="60" height="60" viewBox="0 0 50 50" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <path d="M45.0391 12.5H7.8125C6.94922 12.5 6.25 11.8008 6.25 10.9375C6.25 10.0742 6.94922 9.375 7.8125 9.375H45.3125C46.1758 9.375 46.875 8.67578 46.875 7.8125C46.875 5.22363 44.7764 3.125 42.1875 3.125H6.25C2.79785 3.125 0 5.92285 0 9.375V40.625C0 44.0771 2.79785 46.875 6.25 46.875H45.0391C47.7754 46.875 50 44.7725 50 42.1875V17.1875C50 14.6025 47.7754 12.5 45.0391 12.5ZM40.625 32.8125C38.8994 32.8125 37.5 31.4131 37.5 29.6875C37.5 27.9619 38.8994 26.5625 40.625 26.5625C42.3506 26.5625 43.75 27.9619 43.75 29.6875C43.75 31.4131 42.3506 32.8125 40.625 32.8125Z"
                          fill="#0B4B70"/>
                </svg>
                <p>Payment confirmed</p>
            </div>
        </div>
    </div>
</div>
    <?php
    return ob_get_clean();
}

/**
 * The enabled-coin list for the coin form, resolved through the registry
 * (with its 1-hour DB cache).
 *
 * @param Config              $config
 * @param array<string,mixed> $params
 * @return array<string,array{name:string,logo:string,address:string}>
 */
function cryptapi_ui_enabled_coins(Config $config, $params)
{
    $registry = cryptapi_ui_registry($config);
    if ($registry === null) {
        return [];
    }
    try {
        return $registry->enabledCoins($config);
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * A CoinRegistry wired for client-area page renders (short timeouts, DB
 * cache), or null when construction fails.
 *
 * @param Config $config
 * @return \CryptApiGateway\Services\CoinRegistry|null
 */
function cryptapi_ui_registry(Config $config)
{
    try {
        $logger = new \CryptApiGateway\Logger\Logger('cryptapi', $config->isDebug());
        $client = new \CryptApiGateway\Api\CryptApiClient(
            new \CryptApiGateway\Api\HttpClient(['timeout' => 10, 'connect_timeout' => 5, 'max_retries' => 1]),
            $logger
        );
        return new \CryptApiGateway\Services\CoinRegistry(
            $client,
            new \CryptApiGateway\Services\GatewaySettingCache('cryptapi')
        );
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * The coin's display name from the registry ("Solana (SOL)", "USDT (TRC20)"),
 * falling back to the bare symbol when the coin list is unavailable.
 *
 * @param string $ticker
 * @param Config $config
 * @return string
 */
function cryptapi_ui_coin_name($ticker, Config $config)
{
    $registry = cryptapi_ui_registry($config);
    if ($registry !== null) {
        try {
            $supported = $registry->supportedCoins();
            if (isset($supported[$ticker]['name'])) {
                return (string) $supported[$ticker]['name'];
            }
        } catch (\Throwable $e) {
            // Fall through to the symbol.
        }
    }
    return Coins::displaySymbol($ticker);
}

/**
 * Trim trailing zeros from an 8-decimal crypto string for display.
 *
 * @param string $value
 * @return string
 */
function cryptapi_ui_trim_crypto($value)
{
    $value = (string) $value;
    if (strpos($value, '.') !== false) {
        $value = rtrim(rtrim($value, '0'), '.');
    }
    return $value === '' ? '0' : $value;
}

/**
 * Format seconds as HH:MM:SS / MM:SS for the countdown's initial render.
 *
 * @param int $seconds
 * @return string
 */
function cryptapi_ui_timer($seconds)
{
    $seconds = max(0, (int) $seconds);
    if ($seconds >= 3600) {
        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
    return sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
}

/**
 * HTML-escape helper.
 *
 * @param mixed $value
 * @return string
 */
function cryptapi_ui_e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
