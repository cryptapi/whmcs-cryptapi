<?php

namespace CryptApiGateway\Logger;

/**
 * Gateway logger.
 *
 * Wraps WHMCS' native logModuleCall() so entries appear under
 * Utilities > Logs > Module Log in the admin area. Sensitive values (the API
 * key, signatures) are masked. Debug-level entries are only written when the
 * gateway's "Debug Mode" option is enabled.
 *
 * The class is safe to instantiate outside of WHMCS (e.g. in unit tests):
 * when logModuleCall() is unavailable it silently no-ops.
 */
class Logger
{
    /** @var string The WHMCS gateway module name, e.g. "cryptapi". */
    private $module;

    /** @var bool Whether debug-level logging is enabled. */
    private $debug;

    /** @var string[] Substrings that must be masked in every log entry. */
    private $maskValues;

    /**
     * @param string   $module
     * @param bool     $debug
     * @param string[] $maskValues Sensitive values to redact (e.g. the API key).
     */
    public function __construct($module, $debug = false, array $maskValues = [])
    {
        $this->module = (string) $module;
        $this->debug = (bool) $debug;
        $this->maskValues = array_values(array_filter($maskValues, 'strlen'));
    }

    /**
     * Record a completed API call. Only written when debug mode is on.
     *
     * @param string              $action
     * @param mixed               $request
     * @param mixed               $response
     * @param array<string,mixed> $processed
     * @return void
     */
    public function apiCall($action, $request, $response, array $processed = [])
    {
        if (!$this->debug) {
            return;
        }
        $this->write($action, $request, $response, $processed);
    }

    /**
     * Record a debug event. Only written when debug mode is on.
     *
     * @param string              $action
     * @param array<string,mixed> $context
     * @return void
     */
    public function debug($action, array $context = [])
    {
        if (!$this->debug) {
            return;
        }
        $this->write($action, $context, 'debug', []);
    }

    /**
     * Record an error. Always written, regardless of debug mode.
     *
     * @param string              $action
     * @param string              $message
     * @param array<string,mixed> $context
     * @return void
     */
    public function error($action, $message, array $context = [])
    {
        $this->write($action, $context, ['error' => $message], []);
    }

    /**
     * @param string $action
     * @param mixed  $request
     * @param mixed  $response
     * @param array<string,mixed>  $processed
     * @return void
     */
    private function write($action, $request, $response, array $processed)
    {
        if (!function_exists('logModuleCall')) {
            return;
        }

        // logModuleCall masks any value passed in $replaceVars from the stored
        // request/response, protecting the API key and signatures.
        logModuleCall(
            $this->module,
            $action,
            $request,
            $response,
            $processed,
            $this->maskValues
        );
    }
}
