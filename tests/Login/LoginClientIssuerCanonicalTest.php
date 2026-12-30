<?php

namespace AuthressSdk\Login;

use DateTimeImmutable;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Key\InMemory;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Records the jwks path every fetch asks for and answers with the stubbed keys, so a test can assert both the verify
 * outcome and that the key lookup only ever targets the origin the verifier matched, never the raw token issuer.
 */
class RecordingJwksLoginClient extends LoginClient
{
    /** @var string[] */
    public array $fetchedJwksPaths = [];

    public function __construct(string $host, private array $jwks)
    {
        parent::__construct($host, 'app_test');
    }

    protected function fetchJwks(string $jwksPath = '/.well-known/openid-configuration/jwks'): array
    {
        $this->fetchedJwksPaths[] = $jwksPath;
        return $this->jwks;
    }
}

/**
 * Pins that the PHP verifier derives the expected issuer solely from the injected Authress host: the host is the only
 * accepted issuer for account tokens, and host/v1/clients/{clientId} is the only accepted issuer for service client
 * minted tokens, where the clientId must equal both the sub and the client_id claims. The jwks is always fetched from
 * the matched origin path, never from the raw token issuer, so a token can never steer the key lookup to a lookalike host.
 *
 * @covers \AuthressSdk\Login\LoginClient
 */
class LoginClientIssuerCanonicalTest extends TestCase
{
    private const HOST = 'https://authress.company.com';
    private const CLIENT_ID = 'client_abc';
    private const SUBJECT_CLAIM = '<sub>';

    protected function setUp(): void
    {
        (new ReflectionProperty(LoginClient::class, 'jwkCache'))->setValue(null, []);
        unset($_SESSION['jwk'], $_SESSION['authress_jwk']);
    }

    private function newKeyPair(): array
    {
        $keyPair = sodium_crypto_sign_keypair();
        return [sodium_crypto_sign_secretkey($keyPair), sodium_crypto_sign_publickey($keyPair)];
    }

    private function jwk(string $kid, string $publicKey): object
    {
        return (object) ['kid' => $kid, 'alg' => 'EdDSA', 'x' => rtrim(strtr(base64_encode($publicKey), '+/', '-_'), '=')];
    }

    private function token(string $kid, string $secretKey, string $issuer, string $subject, ?string $clientId): string
    {
        $config = Configuration::forSymmetricSigner(new Signer\Eddsa(), InMemory::plainText($secretKey, true));
        $now = new DateTimeImmutable();
        $builder = $config->builder()
            ->issuedBy($issuer)
            ->relatedTo($subject)
            ->issuedAt($now->modify('-2 hours'))
            ->expiresAt($now->modify('+1 hour'))
            ->withHeader('kid', $kid);
        if ($clientId !== null) {
            $builder = $builder->withClaim('client_id', $clientId);
        }
        return $builder->getToken($config->signer(), $config->signingKey())->toString();
    }

    /**
     * @return array{0: string, 1: string[]} The outcome ("accepted"/"rejected") and the jwks paths fetched.
     */
    private function verifyOutcome(string $issuerPath, string $subject, ?string $clientIdClaim = self::SUBJECT_CLAIM, string $host = self::HOST): array
    {
        [$secretKey, $publicKey] = $this->newKeyPair();
        $kid = 'kid-' . bin2hex(random_bytes(4));
        $client = new RecordingJwksLoginClient(self::HOST, [$this->jwk($kid, $publicKey)]);
        $resolvedClientId = $clientIdClaim === self::SUBJECT_CLAIM ? $subject : $clientIdClaim;
        $token = $this->token($kid, $secretKey, "{$host}{$issuerPath}", $subject, $resolvedClientId);
        try {
            $client->verifyToken($token);
            return ['accepted', $client->fetchedJwksPaths];
        } catch (\Throwable $error) {
            return ['rejected', $client->fetchedJwksPaths];
        }
    }

    public function issuerCases(): array
    {
        $clientId = self::CLIENT_ID;
        $sub = self::SUBJECT_CLAIM;
        return [
            ['issuer with no path',                                     '',                                'user_alice', $sub,           'accepted'],
            ['issuer with only a trailing slash',                       '/',                               'user_alice', $sub,           'accepted'],
            ['service client token with its own sub',                   "/v1/clients/{$clientId}",         $clientId,    $sub,           'accepted'],
            ['service client with trailing slash and its own sub',      "/v1/clients/{$clientId}/",        $clientId,    $sub,           'accepted'],
            ['service client with trailing parts after the client id',  "/v1/clients/{$clientId}/extra",   $clientId,    $sub,           'accepted'],
            ['service client token claiming another sub',               "/v1/clients/{$clientId}",         'user_alice', $clientId,      'rejected'],
            ['service client token claiming another sub and client_id', "/v1/clients/{$clientId}",         'user_alice', $sub,           'rejected'],
            ['service client token with a different client_id',         "/v1/clients/{$clientId}",         $clientId,    'client_other', 'rejected'],
            ['service client token without a client_id',                "/v1/clients/{$clientId}",         $clientId,    null,           'rejected'],
            ['service client with trailing parts claiming another sub', "/v1/clients/{$clientId}/extra",   'user_alice', $sub,           'rejected'],
            ['uppercase version segment',                               "/V1/clients/{$clientId}",         'user_alice', $sub,           'rejected'],
            ['uppercase clients segment',                               "/v1/Clients/{$clientId}",         'user_alice', $sub,           'rejected'],
            ['other version segment',                                   "/v10/clients/{$clientId}",        'user_alice', $sub,           'rejected'],
            ['arbitrary non-client path',                               '/tenant/custom',                  'user_alice', $sub,           'rejected'],
            ['client path nested below another prefix',                 "/tenant/v1/clients/{$clientId}",  'user_alice', $sub,           'rejected'],
            ['empty client id',                                         '/v1/clients/',                    '',           $sub,           'rejected'],
            ['empty client id followed by more path',                   "/v1/clients//{$clientId}",        $clientId,    $sub,           'rejected'],
            ['dot segment as the client id',                            '/v1/clients/.',                   '.',          $sub,           'rejected'],
            ['parent segment as the client id',                         '/v1/clients/..',                  '..',         $sub,           'rejected'],
        ];
    }

    /**
     * @dataProvider issuerCases
     */
    public function testIssuerCanonicalForm(string $label, string $issuerPath, string $subject, ?string $clientIdClaim, string $expected): void
    {
        [$outcome, $fetchedPaths] = $this->verifyOutcome($issuerPath, $subject, $clientIdClaim);
        $this->assertSame($expected, $outcome, $label);
        if ($expected === 'rejected') {
            $this->assertSame([], $fetchedPaths, "{$label}: no key fetch on rejection");
        }
    }

    public function testJwksIsFetchedFromTheTopLevelIssuerForAnAccountToken(): void
    {
        [$outcome, $fetchedPaths] = $this->verifyOutcome('/', 'user_alice');
        $this->assertSame('accepted', $outcome);
        $this->assertSame(['/.well-known/openid-configuration/jwks'], $fetchedPaths);
    }

    public function testJwksIsFetchedFromTheClientPathAndNeverFromTrailingPartsOfTheIssuer(): void
    {
        $clientId = self::CLIENT_ID;
        [$outcome, $fetchedPaths] = $this->verifyOutcome("/v1/clients/{$clientId}/extra/", $clientId);
        $this->assertSame('accepted', $outcome);
        $this->assertSame(["/v1/clients/{$clientId}/.well-known/openid-configuration/jwks"], $fetchedPaths);
    }

    public function testJwksIsFetchedWithTheClientIdUrlEncoded(): void
    {
        $encoded = '%63lient_abc';
        [$outcome, $fetchedPaths] = $this->verifyOutcome("/v1/clients/{$encoded}", $encoded);
        $this->assertSame('accepted', $outcome);
        $this->assertSame(['/v1/clients/%2563lient_abc/.well-known/openid-configuration/jwks'], $fetchedPaths);
    }

    public function lookalikeHostCases(): array
    {
        $bareHost = substr(self::HOST, strlen('https://'));
        $clientId = self::CLIENT_ID;
        return [
            ['lookalike host with the configured host as a subdomain prefix', self::HOST . '.evil.example'],
            ['attacker host with the configured origin embedded in the path', "https://evil.example/{$bareHost}"],
            ['attacker host with the configured origin as userinfo',          "https://{$bareHost}@evil.example"],
        ];
    }

    /**
     * @dataProvider lookalikeHostCases
     */
    public function testLookalikeIssuerHostIsRejectedWithoutFetching(string $label, string $host): void
    {
        $clientId = self::CLIENT_ID;
        [$outcome, $fetchedPaths] = $this->verifyOutcome("/v1/clients/{$clientId}", $clientId, self::SUBJECT_CLAIM, $host);
        $this->assertSame('rejected', $outcome, $label);
        $this->assertSame([], $fetchedPaths, "{$label}: no key fetch on rejection");
    }
}
