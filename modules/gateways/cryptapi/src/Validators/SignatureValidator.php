<?php

namespace CryptApiGateway\Validators;

use CryptApiGateway\Exception\SignatureException;

/**
 * Verifies CryptAPI callback signatures.
 *
 * CryptAPI signs every callback and places a base64 RSA signature in the
 * `x-ca-signature` header. The signature is computed with RSA-SHA256 (PKCS#1
 * v1.5) over:
 *   - the raw request body, for POST webhooks; or
 *   - the full request URL (including query string), for GET webhooks.
 *
 * The verifying public key is published at https://api.cryptapi.io/pubkey/.
 *
 * @see https://docs.cryptapi.io/#operation/pubkey
 */
class SignatureValidator
{
    const HEADER = 'x-ca-signature';

    /** @var string PEM-encoded RSA public key. */
    private $publicKeyPem;

    /**
     * @param string $publicKeyPem
     */
    public function __construct($publicKeyPem)
    {
        $this->publicKeyPem = (string) $publicKeyPem;
    }

    /**
     * Verify the signature over the signed data, throwing on any failure.
     *
     * @param string $signedData         Raw POST body or full GET URL.
     * @param string $base64Signature    Value of the x-ca-signature header.
     * @return void
     * @throws SignatureException when the signature is absent, malformed, or invalid.
     */
    public function assertValid($signedData, $base64Signature)
    {
        if (!$this->verify($signedData, $base64Signature)) {
            throw new SignatureException('CryptAPI callback signature verification failed.');
        }
    }

    /**
     * @param string $signedData
     * @param string $base64Signature
     * @return bool
     * @throws SignatureException when the key cannot be parsed.
     */
    public function verify($signedData, $base64Signature)
    {
        $base64Signature = trim((string) $base64Signature);
        if ($base64Signature === '') {
            return false;
        }

        $signature = base64_decode($base64Signature, true);
        if ($signature === false) {
            return false;
        }

        if (trim($this->publicKeyPem) === '') {
            throw new SignatureException('No CryptAPI public key available to verify the signature.');
        }

        $publicKey = openssl_pkey_get_public($this->publicKeyPem);
        if ($publicKey === false) {
            throw new SignatureException('CryptAPI public key could not be parsed.');
        }

        $result = openssl_verify($signedData, $signature, $publicKey, OPENSSL_ALGO_SHA256);

        // PHP < 8.0 requires an explicit free; harmless on newer versions.
        if (is_resource($publicKey)) {
            openssl_free_key($publicKey);
        }

        return $result === 1;
    }

    /**
     * Extract the signature from a case-insensitive header map (e.g. the array
     * returned by getallheaders()).
     *
     * @param array<string,mixed> $headers
     * @return string Empty string when the header is absent.
     */
    public static function extractSignature(array $headers)
    {
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === self::HEADER) {
                return is_array($value) ? (string) reset($value) : (string) $value;
            }
        }
        return '';
    }
}
