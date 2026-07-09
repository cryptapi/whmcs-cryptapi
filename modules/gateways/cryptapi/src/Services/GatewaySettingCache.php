<?php

namespace CryptApiGateway\Services;

/**
 * Small key-value cache backed by the tblpaymentgateways table.
 *
 * WHMCS stores each gateway's settings as (gateway, setting, value) rows, and
 * modules conventionally persist extra runtime state (tokens, cached keys)
 * as additional rows there. Unlike a file in the system temp directory, the
 * database is not writable by other local users on shared hosting, so cached
 * security material (e.g. CryptAPI's callback public key) cannot be swapped
 * out from under the module.
 *
 * Settings stored here are invisible in the admin UI (WHMCS only renders the
 * fields declared in the module's _config) and are removed when the gateway
 * is deactivated. All methods degrade to no-ops when the WHMCS database layer
 * is unavailable (e.g. in unit tests).
 */
class GatewaySettingCache
{
    /** @var string Gateway module name, e.g. "cryptapi". */
    private $gateway;

    /** @var string */
    private $capsule;

    /**
     * @param string      $gateway
     * @param string|null $capsuleClass Overridable for testing.
     */
    public function __construct($gateway, $capsuleClass = null)
    {
        $this->gateway = (string) $gateway;
        $this->capsule = $capsuleClass !== null ? $capsuleClass : '\\WHMCS\\Database\\Capsule';
    }

    /**
     * @param string $setting
     * @return string|null
     */
    public function get($setting)
    {
        if (!class_exists($this->capsule)) {
            return null;
        }

        $capsule = $this->capsule;
        try {
            $value = $capsule::table('tblpaymentgateways')
                ->where('gateway', $this->gateway)
                ->where('setting', (string) $setting)
                ->value('value');
        } catch (\Throwable $e) {
            return null;
        }

        return $value !== null ? (string) $value : null;
    }

    /**
     * @param string $setting
     * @param string $value
     * @return void
     */
    public function set($setting, $value)
    {
        if (!class_exists($this->capsule)) {
            return;
        }

        $capsule = $this->capsule;
        try {
            $capsule::table('tblpaymentgateways')->updateOrInsert(
                ['gateway' => $this->gateway, 'setting' => (string) $setting],
                ['value' => (string) $value, 'order' => 0]
            );
        } catch (\Throwable $e) {
            // Cache write failures are non-fatal; callers fall back to live data.
        }
    }
}
