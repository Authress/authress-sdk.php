<?php

namespace AuthressSdk\Login;

use Exception;

/**
 * The token was signed by a key whose algorithm this SDK version does not verify, so the user must be treated as unauthorized.
 * The message stays "Unauthorized" like every other verification failure; upgrading the SDK adds newer algorithms published in the Authress JWKS.
 */
class UnsupportedAlgorithmException extends Exception
{
    public function __construct(private ?string $algorithm, private ?string $keyType)
    {
        parent::__construct("Unauthorized");
    }

    /**
     * The algorithm resolved from the JWK, or null when the key type has no default algorithm.
     */
    public function getAlgorithm(): ?string
    {
        return $this->algorithm;
    }

    public function getKeyType(): ?string
    {
        return $this->keyType;
    }
}
