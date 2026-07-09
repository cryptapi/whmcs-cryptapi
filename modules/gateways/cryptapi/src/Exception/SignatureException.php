<?php

namespace CryptApiGateway\Exception;

/**
 * Raised when a callback signature is missing or fails RSA verification.
 *
 * Kept distinct from CallbackException so the callback endpoint can log
 * potential tampering/forgery attempts separately from ordinary validation
 * failures.
 */
class SignatureException extends CallbackException
{
}
