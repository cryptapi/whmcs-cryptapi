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
        'paymentTimeLimit' => [
            'FriendlyName' => 'Time to Finish Paying',
            'Type' => 'dropdown',
            'Options' => [
                '900' => '15 Minutes',
                '1800' => '30 Minutes',
                '2700' => '45 Minutes',
                '3600' => '1 Hour',
                '21600' => '6 Hours',
                '43200' => '12 Hours',
                '64800' => '18 Hours',
                '86400' => '24 Hours',
                '0' => 'No Limit',
            ],
            'Default' => '3600',
            'Description' => 'How long a customer who paid a part has to pay the rest, counted from their'
                . ' first payment. After that the price stops updating, and later payments are not credited:'
                . ' the invoice waits for your review. With no limit, customers can wait for a better rate'
                . ' before paying the rest, at your own risk.',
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
        . ' class="ca_payment-panel ca_coin_form ' . cryptapi_ui_e($config->colorScheme()) . '">'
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

    $remainingFiat = Money::compare($calc['remaining_fiat'], '0') > 0 ? $calc['remaining_fiat'] : '0';

    // How long the customer has to pay the rest, e.g. "1 hour" ('' = no limit).
    $timeLimit = $config->paymentTimeLimit();
    $timeLimitText = '';
    if ($timeLimit > 0) {
        $timeLimitText = $timeLimit % 3600 === 0
            ? ($timeLimit / 3600) . ($timeLimit === 3600 ? ' hour' : ' hours')
            : max(1, (int) round($timeLimit / 60)) . ' minutes';
    }

    // What goes on each side of a fiat amount (e.g. "$" and " USD").
    $prefix = '';
    $suffix = '';
    try {
        $context = (new \CryptApiGateway\Services\InvoiceService())->getContext($invoiceId);
        $prefix = $context['currency_prefix'];
        $suffix = $context['currency_suffix'];
    } catch (\Throwable $e) {
        // Cosmetic only; fall back to the bare amount.
    }

    // Only base coins get a QR code with the amount in it (mirrors the
    // official plugin's allowed list); tokens show the address QR only.
    $valueQrCoins = ['btc', 'eth', 'bch', 'ltc', 'miota'];
    $hasValueQr = in_array(strtolower((string) $session->coin), $valueQrCoins, true);

    $statusUrl = $systemUrl . '/modules/gateways/cryptapi/status.php?invoice_id=' . $invoiceId;
    $switchUrl = $systemUrl . '/viewinvoice.php?id=' . $invoiceId . '&cryptapiswitch=1';
    $counter = max(0, ((int) $session->last_price_update + $refreshInterval) - time());
    $qrSize = $config->qrCodeSize();

    $displayTotal = cryptapi_ui_trim_crypto($remainingPending);
    $displayFiat = $prefix . Money::format($remainingFiat) . $suffix;
    $displayMin = cryptapi_ui_trim_crypto($minTx) . ' ' . $coin;

    ob_start();
    ?>
<div id="ca_payment_section" class="ca_payment-panel <?php echo cryptapi_ui_e($scheme); ?>"
     data-status-url="<?php echo cryptapi_ui_e($statusUrl); ?>">
    <div class="ca_payment_details">
        <div class="ca_payment_notification ca_status_offline" role="status" style="display: none;">
            We can't check your payment status right now. If you have already paid, your payment will still
            be recorded. Keep this page open or refresh it in a moment.
        </div>
        <div class="ca_payments_wrapper">
            <p class="ca_payment_prompt" hidden>Please complete your payment using the details below.</p>
            <div class="ca_payments_main">
                <div class="ca_details_box">
                    <div class="ca_details_heading">
                        <h2 class="ca_coin_heading"><?php echo cryptapi_ui_e($coinLabel); ?></h2>
                        <div class="ca_loader" aria-hidden="true"></div>
                    </div>
                    <div class="ca_details_text">
                        <button type="button" class="ca_copy ca_details_copy" data-tocopy="<?php echo cryptapi_ui_e($displayTotal); ?>">
                            <span><b class="ca_value"><?php echo cryptapi_ui_e($displayTotal); ?></b></span>
                            <span class="ca_ticker"><b><?php echo cryptapi_ui_e($coin); ?></b></span>
                            <span class="ca_copy_affordance" aria-hidden="true">
                                <svg class="ca_icon_svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <g class="ca_copy_glyph">
                                        <rect width="14" height="14" x="8" y="8" rx="2" ry="2"/>
                                        <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>
                                    </g>
                                    <path class="ca_check_glyph" d="M4 12l5 5L20 6" pathLength="1" opacity="0"/>
                                </svg>
                            </span>
                            <span class="ca_tooltip ca_copy_icon_tooltip tip">COPY</span>
                            <span class="ca_tooltip ca_copy_icon_tooltip success" role="status" style="display: none">COPIED!</span>
                        </button>
                        <div class="ca_fiat_equiv">&#8776; <span class="ca_fiat_total"><?php echo cryptapi_ui_e($displayFiat); ?></span></div>
                    </div>
                    <div class="ca_payment_notification ca_notification_payment_received" style="display: none;">
                        So far you sent <strong><span class="ca_notification_amount"></span></strong>. Please send a
                        new payment to complete the invoice, as requested above<?php
                        echo $timeLimitText !== '' ? ', within ' . cryptapi_ui_e($timeLimitText) . ' of your first payment' : ''; ?>.
                    </div>
                    <div class="ca_payment_notification ca_notification_remaining" style="display: none">
                        <strong>Notice</strong>: For technical reasons, the minimum amount for each transaction is
                        <?php echo cryptapi_ui_e($displayMin); ?>, so we adjusted the value by adding the remaining to it.
                    </div>
                    <div class="ca_address_section">
                        <div class="ca_address_label">ADDRESS</div>
                        <div class="ca_details_input">
                            <span class="ca_address_value"><?php echo cryptapi_ui_e($address); ?></span>
                            <button type="button" class="ca_copy ca_copy_icon" aria-label="COPY" data-tocopy="<?php echo cryptapi_ui_e($address); ?>">
                                <svg class="ca_icon_svg" aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <g class="ca_copy_glyph">
                                        <rect width="14" height="14" x="8" y="8" rx="2" ry="2"/>
                                        <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>
                                    </g>
                                    <path class="ca_check_glyph" d="M4 12l5 5L20 6" pathLength="1" opacity="0"/>
                                </svg>
                                <span class="ca_tooltip ca_copy_icon_tooltip tip">COPY</span>
                                <span class="ca_tooltip ca_copy_icon_tooltip success" role="status" style="display: none">COPIED!</span>
                            </button>
                        </div>
                    </div>
                    <?php if ((float) $minTx > 0) { ?>
                    <div class="ca_min_amount">
                        Minimum amount per transaction: <strong><?php echo cryptapi_ui_e($displayMin); ?></strong>
                    </div>
                    <?php } ?>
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
                </div>
                <div class="ca_qr_column" style="--ca-qr-size: <?php echo (int) $qrSize; ?>px;">
                    <div class="ca_qrcode_wrapper">
                        <div class="inner-wrapper">
                            <figure>
                                <div class="ca_qrcode_frame">
                                    <img class="ca_qrcode no_value"
                                         src="data:image/png;base64,<?php echo cryptapi_ui_e((string) $session->qr_code); ?>"
                                         alt="QR Code without amount"/>
                                    <?php if ($hasValueQr) { ?>
                                    <img class="ca_qrcode value" style="display:none;"
                                         src="data:image/png;base64,<?php echo cryptapi_ui_e((string) $session->qr_code_value); ?>"
                                         alt="QR Code with amount"/>
                                    <?php } ?>
                                </div>
                            </figure>
                            <div class="ca_qrcode_buttons">
                                <button type="button" class="ca_qrcode_btn no_value active" aria-pressed="true"
                                        aria-label="Show QR Code without amount">ADDRESS</button>
                                <?php if ($hasValueQr) { ?>
                                <button type="button" class="ca_qrcode_btn value" aria-pressed="false"
                                        aria-label="Show QR Code with amount">WITH AMOUNT</button>
                                <?php } ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <?php if (empty($history)) { ?>
            <div class="ca_switch_coin">
                <a href="<?php echo cryptapi_ui_e($switchUrl); ?>">Pay with a different cryptocurrency</a>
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
        <div class="ca_payment_cancelled" style="display: none;">
            <div class="ca_payment_cancelled_icon">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">
                    <path fill="#c62828"
                          d="M504 256c0 136.997-111.043 248-248 248S8 392.997 8 256C8 119.083 119.043 8 256 8s248 111.083 248 248zm-248 50c-25.405 0-46 20.595-46 46s20.595 46 46 46 46-20.595 46-46-20.595-46-46-46zm-43.673-165.346l7.418 136c.347 6.364 5.609 11.346 11.982 11.346h48.546c6.373 0 11.635-4.982 11.982-11.346l7.418-136c.375-6.874-5.098-12.654-11.982-12.654h-63.383c-6.884 0-12.356 5.78-11.981 12.654z"></path>
                </svg>
            </div>
            <h2>This invoice has been cancelled. Please don't send any payment to the address.</h2>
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
                <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="9"/>
                    <path d="M12 7v5l3 2"/>
                </svg>
                <p>Waiting for payment</p>
            </div>
            <div class="ca_progress_icon waiting_network">
                <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="5" r="2.5"/>
                    <circle cx="5.5" cy="18" r="2.5"/>
                    <circle cx="18.5" cy="18" r="2.5"/>
                    <path d="M10.9 7.2 6.6 15.8M13.1 7.2l4.3 8.6M8 18h8"/>
                </svg>
                <p>Waiting for network confirmation</p>
            </div>
            <div class="ca_progress_icon payment_done">
                <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M5 12.5 9.5 17 19 7.5"/>
                </svg>
                <p>Payment confirmed</p>
            </div>
        </div>
        <?php if ($config->showBranding()) { ?>
        <div class="ca_branding">
            <a href="https://cryptapi.io/" target="_blank" rel="noopener">
                <span>Powered by</span>
                <img width="94" src="<?php echo cryptapi_ui_e($systemUrl . '/modules/gateways/cryptapi/static/files/200_logo_ca.png'); ?>" alt="CryptAPI"/>
            </a>
        </div>
        <?php } ?>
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
