<?php
namespace AuthressSdk\Login;

use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\CannotSignPayload;
use Lcobucci\JWT\Signer\Key;

/**
 * lcobucci/jwt has no ML-DSA signer, so ML-DSA tokens are verified through the OpenSSL extension, which supports ML-DSA on PHP 8.4 with OpenSSL 3.5.
 */
final class MlDsaSigner implements Signer
{
    public function __construct(private string $algorithm)
    {
    }

    public function algorithmId(): string
    {
        return $this->algorithm;
    }

    public function sign(string $payload, Key $key): string
    {
        throw new CannotSignPayload('The Authress SDK only verifies ML-DSA tokens');
    }

    public function verify(string $expected, string $payload, Key $key): bool
    {
        $publicKey = openssl_pkey_get_public($key->contents());
        return $publicKey !== false && openssl_verify($payload, $expected, $publicKey, 0) === 1;
    }
}
