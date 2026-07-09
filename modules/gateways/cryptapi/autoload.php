<?php

/**
 * PSR-4 autoloader for the CryptApiGateway library.
 *
 * WHMCS does not guarantee a Composer autoloader is available to third-party
 * gateway modules, so the library ships a small, dependency-free autoloader.
 * Requiring this file more than once is safe.
 *
 * Namespace root  CryptApiGateway\  ->  modules/gateways/cryptapi/src/
 */

if (!defined('CRYPTAPI_GATEWAY_AUTOLOADER_REGISTERED')) {
    define('CRYPTAPI_GATEWAY_AUTOLOADER_REGISTERED', true);

    spl_autoload_register(function ($class) {
        $prefix = 'CryptApiGateway\\';
        $baseDir = __DIR__ . '/src/';

        $len = strlen($prefix);
        if (strncmp($prefix, $class, $len) !== 0) {
            return;
        }

        $relativeClass = substr($class, $len);
        $file = $baseDir . str_replace('\\', '/', $relativeClass) . '.php';

        if (is_file($file)) {
            require $file;
        }
    });
}
