<?php

namespace CryptApiGateway\Exception;

/**
 * Raised while processing an incoming CryptAPI callback when the request is
 * invalid, cannot be matched to an invoice, or fails validation.
 */
class CallbackException extends CryptApiException
{
}
