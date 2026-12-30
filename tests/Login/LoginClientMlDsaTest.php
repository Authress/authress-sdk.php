<?php

namespace AuthressSdk\Login;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Throwable;

class MlDsaFixtureJwksLoginClient extends LoginClient
{
    public function __construct(string $host, private array $keys)
    {
        parent::__construct($host, 'app_fixture');
    }

    protected function fetchJwks(string $jwksPath = '/.well-known/openid-configuration/jwks'): array
    {
        return $this->keys;
    }
}

/**
 * @covers \AuthressSdk\Login\LoginClient
 */
class LoginClientMlDsaTest extends TestCase
{
    private static ?object $fixtures = null;

    protected function setUp(): void
    {
        (new ReflectionProperty(LoginClient::class, 'jwkCache'))->setValue(null, []);
        unset($_SESSION['jwk'], $_SESSION['authress_jwk']);
    }

    private static function fixtures(): object
    {
        if (self::$fixtures === null) {
            self::$fixtures = json_decode(file_get_contents(__DIR__ . '/../fixtures/pqc-fixtures.json'));
        }
        return self::$fixtures;
    }

    private function outcome(string $token, array $keys): string
    {
        try {
            $claims = (new MlDsaFixtureJwksLoginClient(self::fixtures()->issuer, $keys))->verifyToken($token);
            return 'accepted sub=' . $claims->sub;
        } catch (UnsupportedAlgorithmException $e) {
            return get_class($e) . ': ' . $e->getMessage() . ' alg=' . ($e->getAlgorithm() ?? '(none)') . ' kty=' . $e->getKeyType();
        } catch (Throwable $e) {
            return get_class($e) . ': ' . $e->getMessage();
        }
    }

    private static function tamperedSignature(string $token): string
    {
        [$header, $payload, $signature] = explode('.', $token);
        return $header . '.' . $payload . '.' . ($signature[0] === 'A' ? 'B' : 'A') . substr($signature, 1);
    }

    public static function mlDsaFixtures(): iterable
    {
        yield 'ML-DSA-44' => ['ML-DSA-44', 'validMlDsa44', 'jwksWithMlDsa44'];
        yield 'ML-DSA-65' => ['ML-DSA-65', 'validMlDsa65', 'jwksWithMlDsa65'];
        yield 'ML-DSA-87' => ['ML-DSA-87', 'validMlDsa87', 'jwksWithMlDsa87'];
    }

    /**
     * @dataProvider mlDsaFixtures
     */
    public function testAValidTokenIsAccepted(string $algorithm, string $tokenName, string $jwksName): void
    {
        $this->assertSame('accepted sub=user_fixture', $this->outcome(self::fixtures()->tokens->$tokenName->token, self::fixtures()->jwks->$jwksName->keys));
    }

    /**
     * @dataProvider mlDsaFixtures
     */
    public function testATokenWithAChangedSignatureIsUnauthorized(string $algorithm, string $tokenName, string $jwksName): void
    {
        $this->assertSame('Exception: Unauthorized', $this->outcome(self::tamperedSignature(self::fixtures()->tokens->$tokenName->token), self::fixtures()->jwks->$jwksName->keys));
    }

    /**
     * @dataProvider mlDsaFixtures
     */
    public function testAnAkpKeyWithoutAnAlgIsUnsupportedBecauseTheHeaderNeverChoosesTheParameterSet(string $algorithm, string $tokenName, string $jwksName): void
    {
        $keys = array_map(function ($key) {
            $copy = clone $key;
            unset($copy->alg);
            return $copy;
        }, self::fixtures()->jwks->$jwksName->keys);

        $this->assertSame('AuthressSdk\Login\UnsupportedAlgorithmException: Unauthorized alg=(none) kty=AKP', $this->outcome(self::fixtures()->tokens->$tokenName->token, $keys));
    }

    /**
     * @dataProvider mlDsaFixtures
     */
    public function testAnAkpKeyWhosePublicKeyIsNotTheLengthOfItsParameterSetIsUnauthorized(string $algorithm, string $tokenName, string $jwksName): void
    {
        $key = clone self::fixtures()->jwks->$jwksName->keys[0];
        $key->pub = substr($key->pub, 0, -4);

        $this->assertSame('Exception: Unauthorized', $this->outcome(self::fixtures()->tokens->$tokenName->token, [$key]));
    }

    public function testAnMlDsa65TokenIsUnauthorizedWhenTheKeyWithItsKidIsPublishedAsMlDsa44(): void
    {
        $key = clone self::fixtures()->jwks->jwksWithMlDsa65->keys[0];
        $key->alg = 'ML-DSA-44';
        $key->pub = self::fixtures()->jwks->jwksWithMlDsa44->keys[0]->pub;

        $this->assertSame('Exception: Unauthorized', $this->outcome(self::fixtures()->tokens->validMlDsa65->token, [$key]));
    }
}
