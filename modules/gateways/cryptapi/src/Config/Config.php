<?php

namespace CryptApiGateway\Config;

/**
 * Typed accessor over the WHMCS gateway variables array returned by
 * getGatewayVariables('cryptapi').
 *
 * Centralises the config field names so the gateway definition, the payment
 * flow, the status endpoint and the callback all read the same keys.
 */
class Config
{
    /** @var array<string,mixed> */
    private $params;

    /**
     * @param array<string,mixed> $params The output of getGatewayVariables().
     */
    public function __construct(array $params)
    {
        $this->params = $params;
    }

    /**
     * @param string $key
     * @param mixed  $default
     * @return mixed
     */
    public function get($key, $default = null)
    {
        return array_key_exists($key, $this->params) ? $this->params[$key] : $default;
    }

    /**
     * Underpayment tolerance in percent, clamped to 0-10 (mirrors the
     * server-side clamp in the official WooCommerce plugin).
     *
     * @return int
     */
    public function tolerance()
    {
        return min(10, max(0, (int) $this->get('tolerance', 0)));
    }

    /**
     * QR code image size in pixels, kept within sane rendering bounds.
     *
     * @return int
     */
    public function qrCodeSize()
    {
        $size = (int) $this->get('qrCodeSize', 300);
        if ($size < 100) {
            $size = 100;
        }
        if ($size > 800) {
            $size = 800;
        }
        return $size;
    }

    /**
     * Seconds between automatic re-quotes of the FIAT->crypto conversion.
     * 0 disables refreshing.
     *
     * @return int
     */
    public function refreshInterval()
    {
        $allowed = [0, 300, 600, 900, 1800, 3600];
        $value = (int) $this->get('refreshValueInterval', 300);
        return in_array($value, $allowed, true) ? $value : 300;
    }

    /**
     * Seconds the customer has to finish paying, counted from their first
     * payment. 0 means no limit; an hour until the setting is saved.
     *
     * @return int
     */
    public function paymentTimeLimit()
    {
        $value = $this->get('paymentTimeLimit', '3600');
        return is_numeric($value) ? max(0, (int) $value) : 3600;
    }

    /**
     * Payment panel colour scheme: "light", "dark" or "auto".
     *
     * @return string
     */
    public function colorScheme()
    {
        $scheme = strtolower(trim((string) $this->get('colorScheme', 'light')));
        return in_array($scheme, ['light', 'dark', 'auto'], true) ? $scheme : 'light';
    }

    /**
     * @return bool
     */
    public function showBranding()
    {
        return $this->toBool($this->get('showBranding', 'on'));
    }

    /**
     * Whether the gateway is active. WHMCS only returns variables for an
     * activated module, but this guards direct/CLI use.
     *
     * @return bool
     */
    public function isActive()
    {
        return trim((string) $this->get('type', '')) !== '';
    }

    /**
     * @return bool
     */
    public function isDebug()
    {
        return $this->toBool($this->get('debugMode'));
    }

    /**
     * The WHMCS system URL.
     *
     * Note: getGatewayVariables() does NOT include this — the entry files
     * inject it into the params array from WHMCS\Config\Setting ('SystemURL')
     * before constructing Config.
     *
     * @return string
     * @throws \CryptApiGateway\Exception\ConfigException when unavailable.
     */
    public function systemUrl()
    {
        $url = rtrim(trim((string) $this->get('systemurl', '')), '/');
        if ($url === '') {
            throw new \CryptApiGateway\Exception\ConfigException('WHMCS system URL is unavailable.');
        }
        return $url;
    }

    /**
     * The WHMCS gateway module name (defaults to "cryptapi").
     *
     * @return string
     */
    public function moduleName()
    {
        $name = trim((string) $this->get('paymentmethod', ''));
        return $name !== '' ? $name : 'cryptapi';
    }

    /**
     * Interpret WHMCS "yesno" checkbox values as booleans.
     *
     * @param mixed $value
     * @return bool
     */
    private function toBool($value)
    {
        if (is_bool($value)) {
            return $value;
        }
        $normalized = strtolower(trim((string) $value));
        return in_array($normalized, ['1', 'on', 'yes', 'true'], true);
    }
}
