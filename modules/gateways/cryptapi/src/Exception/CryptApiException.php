<?php

namespace CryptApiGateway\Exception;

/**
 * Base exception for every error raised by the CryptAPI gateway library.
 *
 * Catching this type lets the WHMCS integration handle any library failure
 * with a single catch block while still allowing granular handling of the
 * specific subclasses when needed.
 */
class CryptApiException extends \Exception
{
    /** @var array<string,mixed> Structured context useful for logging. */
    private $context;

    /**
     * @param string               $message
     * @param array<string,mixed>  $context
     * @param int                  $code
     * @param \Throwable|null      $previous
     */
    public function __construct($message, array $context = [], $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
        $this->context = $context;
    }

    /**
     * @return array<string,mixed>
     */
    public function getContext()
    {
        return $this->context;
    }
}
