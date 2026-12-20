<?php

namespace AuthressSdk\Login;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Throwable;

class FixtureJwksLoginClient extends LoginClient
{
    public function __construct(string $host, private array $keys)
    {
        parent::__construct($host, 'app_fixture');
    }

    protected function fetchJwks(): array
    {
        return $this->keys;
    }
}

/**
 * Pins the current verifyToken behavior against the shared PQC fixtures (Phase 0).
 *
 * @covers \AuthressSdk\Login\LoginClient
 */
class LoginClientPqcCharacterizationTest extends TestCase
{
    private static ?object $fixtures = null;
    private array $raisedPhpErrors = [];

    protected function setUp(): void
    {
        (new ReflectionProperty(LoginClient::class, 'jwkCache'))->setValue(null, []);
        unset($_SESSION['jwk'], $_SESSION['authress_jwk']);
        // Loads Guzzle before recording so its own PHP 8.5 autoload deprecations are not attributed to verifyToken.
        new FixtureJwksLoginClient('https://fixture.invalid', []);
        $this->raisedPhpErrors = [];
        // PHPUnit would turn warnings into exceptions, but production PHP only logs them; pin the production behavior.
        set_error_handler(function (int $level, string $message): bool {
            $this->raisedPhpErrors[] = $message;
            return true;
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
    }

    private static function fixtures(): object
    {
        if (self::$fixtures === null) {
            self::$fixtures = json_decode(file_get_contents(__DIR__ . '/../fixtures/pqc-fixtures.json'));
        }
        return self::$fixtures;
    }

    private function outcomeOfVerifying(string $tokenName): string
    {
        $fixtures = self::fixtures();
        $fixtureToken = $fixtures->tokens->$tokenName;
        $client = new FixtureJwksLoginClient($fixtures->issuer, $fixtures->jwks->{$fixtureToken->jwks}->keys);

        try {
            $claims = $client->verifyToken($fixtureToken->token);
            $outcome = 'accepted sub=' . $claims->sub;
        } catch (UnsupportedAlgorithmException $e) {
            $outcome = get_class($e) . ': ' . $e->getMessage() . ' alg=' . ($e->getAlgorithm() ?? '(none)') . ' kty=' . $e->getKeyType();
        } catch (Throwable $e) {
            $outcome = get_class($e) . ': ' . $e->getMessage();
        }
        return $outcome . ($this->raisedPhpErrors ? ' | php errors: ' . implode(' / ', $this->raisedPhpErrors) : '');
    }

    private function outcomeOfVerifyingWithKeys(string $token, array $keys): string
    {
        try {
            $claims = (new FixtureJwksLoginClient(self::fixtures()->issuer, $keys))->verifyToken($token);
            $outcome = 'accepted sub=' . $claims->sub;
        } catch (UnsupportedAlgorithmException $e) {
            $outcome = get_class($e) . ': ' . $e->getMessage() . ' alg=' . ($e->getAlgorithm() ?? '(none)') . ' kty=' . $e->getKeyType();
        } catch (Throwable $e) {
            $outcome = get_class($e) . ': ' . $e->getMessage();
        }
        return $outcome . ($this->raisedPhpErrors ? ' | php errors: ' . implode(' / ', $this->raisedPhpErrors) : '');
    }

    private static function eddsaJwk(): object
    {
        foreach (self::fixtures()->jwks->jwksAllWithAlg->keys as $key) {
            if ($key->kid === 'ed-1') {
                return clone $key;
            }
        }
        throw new \LogicException('ed-1 missing from the fixtures');
    }

    public function testJwksEntriesThatAreNullNotObjectsOrHaveANonStringKidAreIgnored(): void
    {
        $keys = [null, 'not-a-key', (object) ['kid' => ['ed-1'], 'kty' => 'OKP'], self::eddsaJwk()];
        $this->assertSame(self::ACCEPTED, $this->outcomeOfVerifyingWithKeys(self::fixtures()->tokens->validEdDSA->token, $keys));
    }

    public function testMatchingKeyWhoseDeclaredAlgDoesNotFitItsKeyTypeIsUnsupported(): void
    {
        $key = self::eddsaJwk();
        $key->alg = 'RS512';
        $this->assertSame(self::unsupported('RS512', 'OKP'), $this->outcomeOfVerifyingWithKeys(self::fixtures()->tokens->validEdDSA->token, [$key]));
    }

    public function testMatchingKeyWithAnUnknownKeyTypeAndNoAlgIsUnsupported(): void
    {
        $keys = [(object) ['kid' => 'ed-1', 'kty' => 'XYZ']];
        $this->assertSame(self::unsupported(null, 'XYZ'), $this->outcomeOfVerifyingWithKeys(self::fixtures()->tokens->validEdDSA->token, $keys));
    }

    private static function jwkOf(string $variant, string $kid): object
    {
        foreach (self::fixtures()->jwks->$variant->keys as $key) {
            if ($key->kid === $kid) {
                return clone $key;
            }
        }
        throw new \LogicException("$kid missing from $variant");
    }

    public function testEcKeyWhoseDeclaredAlgDoesNotMatchItsCurveIsUnsupported(): void
    {
        $key = self::jwkOf('jwksEcWithAlg', 'es384-1');
        $key->alg = 'ES512';
        $this->assertSame(self::unsupported('ES512', 'EC'), $this->outcomeOfVerifyingWithKeys(self::fixtures()->tokens->validES384->token, [$key]));
    }

    public function testP256KeyWithoutAnAlgIsUnsupportedBecauseP256HasNoDefault(): void
    {
        $key = self::jwkOf('jwksAllWithAlg', 'es256-1');
        unset($key->alg);
        $this->assertSame(self::unsupported(null, 'EC'), $this->outcomeOfVerifyingWithKeys(self::fixtures()->tokens->validES256->token, [$key]));
    }

    public function testEs384TokenWithATamperedSignatureIsUnauthorized(): void
    {
        [$header, $body, $signature] = explode('.', self::fixtures()->tokens->validES384->token);
        $tampered = "$header.$body." . ($signature[0] === 'A' ? 'B' : 'A') . substr($signature, 1);
        $this->assertSame(self::UNAUTHORIZED, $this->outcomeOfVerifyingWithKeys($tampered, [self::jwkOf('jwksEcWithAlg', 'es384-1')]));
    }

    public function testEdDsaKeyCachedInTheSessionByAnOlderSdkVersionStillVerifies(): void
    {
        $key = self::eddsaJwk();
        $_SESSION['authress_jwk']['ed-1'] = \Lcobucci\JWT\Signer\Key\InMemory::plainText(base64_decode(strtr($key->x, '-_', '+/')), true);
        $this->assertSame(self::ACCEPTED, $this->outcomeOfVerifyingWithKeys(self::fixtures()->tokens->validEdDSA->token, []));
    }

    /**
     * @testWith ["validRS512With1024BitKey", "RSA key size 1024 bits is outside 2048 to 8192"]
     *           ["validRS512With8200BitKey", "RSA key size 8200 bits is outside 2048 to 8192"]
     */
    public function testRsaKeyOutsideTheSizeBoundsIsUnauthorizedWithTheSizeAsTheCause(string $tokenName, string $cause): void
    {
        $fixtureToken = self::fixtures()->tokens->$tokenName;
        $client = new FixtureJwksLoginClient(self::fixtures()->issuer, self::fixtures()->jwks->{$fixtureToken->jwks}->keys);
        try {
            $client->verifyToken($fixtureToken->token);
            $this->fail("$tokenName was accepted");
        } catch (\Exception $e) {
            $this->assertSame('Unauthorized', $e->getMessage());
            $this->assertInstanceOf(\RangeException::class, $e->getPrevious());
            $this->assertSame($cause, $e->getPrevious()->getMessage());
        }
    }

    public function testMatchingEdDsaKeyWithoutXIsUnauthorized(): void
    {
        $key = self::eddsaJwk();
        unset($key->x);
        $this->assertSame(self::UNAUTHORIZED, $this->outcomeOfVerifyingWithKeys(self::fixtures()->tokens->validEdDSA->token, [$key]));
    }

    /**
     * @testWith ["not-a-jwt"]
     *           ["a.b"]
     *           [""]
     */
    public function testMalformedTokenIsUnauthorized(string $token): void
    {
        $this->assertSame(self::UNAUTHORIZED, $this->outcomeOfVerifyingWithKeys($token, [self::eddsaJwk()]));
    }

    public function testFixtureTokensAreAllCovered(): void
    {
        $covered = array_merge(
            array_keys(iterator_to_array($this->expectedOutcomesMatchingSpec())),
            array_keys(iterator_to_array($this->expectedOutcomesDifferingFromSpec()))
        );
        $covered = array_map(fn ($name) => explode(' ', $name)[0], $covered);

        $this->assertEqualsCanonicalizing(array_keys((array) self::fixtures()->tokens), $covered);
    }

    /**
     * @dataProvider expectedOutcomesMatchingSpec
     */
    public function testTokenOutcomeThatMatchesTheSpec(string $tokenName, string $expectedOutcome): void
    {
        $this->assertSame($expectedOutcome, $this->outcomeOfVerifying($tokenName));
    }

    /**
     * @dataProvider expectedOutcomesDifferingFromSpec
     */
    public function testWillChangeInPhase1TokenOutcome(string $tokenName, string $expectedOutcome): void
    {
        $this->assertSame($expectedOutcome, $this->outcomeOfVerifying($tokenName));
    }

    private const ACCEPTED = 'accepted sub=user_fixture';
    private const UNAUTHORIZED = 'Exception: Unauthorized';

    public static function expectedOutcomesMatchingSpec(): iterable
    {
        yield 'validEdDSA' => ['validEdDSA', self::ACCEPTED];
        yield 'validEdDSAWithAkpKeyInJwks' => ['validEdDSAWithAkpKeyInJwks', self::ACCEPTED];
        yield 'validEdDSAWithUnknownKeyTypeInJwks' => ['validEdDSAWithUnknownKeyTypeInJwks', self::ACCEPTED];
        yield 'validEdDSAWithNonStringJwkMembers' => ['validEdDSAWithNonStringJwkMembers', self::ACCEPTED];
        yield 'tamperedSignature' => ['tamperedSignature', self::UNAUTHORIZED];
        yield 'tamperedPayload' => ['tamperedPayload', self::UNAUTHORIZED];
        yield 'unknownKid' => ['unknownKid', self::UNAUTHORIZED];
        yield 'expired' => ['expired', self::UNAUTHORIZED];
        yield 'wrongIssuer' => ['wrongIssuer', self::UNAUTHORIZED];
        yield 'algNoneUnsigned' => ['algNoneUnsigned', self::UNAUTHORIZED];
        yield 'validEdDSAWhenJwkHasNoAlg' => ['validEdDSAWhenJwkHasNoAlg', self::ACCEPTED];
        yield 'headerAlgDiffersFromJwkAlg' => ['headerAlgDiffersFromJwkAlg', self::UNAUTHORIZED];
        yield 'validES256' => ['validES256', self::unsupported('ES256', 'EC')];
        yield 'validRS512With1024BitKey' => ['validRS512With1024BitKey', self::UNAUTHORIZED];
        yield 'validRS512With8200BitKey' => ['validRS512With8200BitKey', self::UNAUTHORIZED];
        yield 'validRS512With2048BitKey' => ['validRS512With2048BitKey', self::ACCEPTED];
        yield 'validRS512With4096BitKey' => ['validRS512With4096BitKey', self::ACCEPTED];
        yield 'validRS256With2048BitKey' => ['validRS256With2048BitKey', self::ACCEPTED];
        yield 'validRS512WhenJwkHasNoAlg' => ['validRS512WhenJwkHasNoAlg', self::ACCEPTED];
        yield 'headerAlgRS256ForRS512Key' => ['headerAlgRS256ForRS512Key', self::UNAUTHORIZED];
        yield 'validRS512With3072BitKey' => ['validRS512With3072BitKey', self::ACCEPTED];
        yield 'validRS512With8192BitKey' => ['validRS512With8192BitKey', self::ACCEPTED];
        yield 'validRS256With3072BitKey' => ['validRS256With3072BitKey', self::ACCEPTED];
        yield 'validES384' => ['validES384', self::ACCEPTED];
        yield 'validES512' => ['validES512', self::ACCEPTED];
        yield 'validES384WhenJwkHasNoAlg' => ['validES384WhenJwkHasNoAlg', self::ACCEPTED];
        yield 'validES512WhenJwkHasNoAlg' => ['validES512WhenJwkHasNoAlg', self::ACCEPTED];
    }

    private static function unsupported(?string $algorithm, string $keyType): string
    {
        return 'AuthressSdk\Login\UnsupportedAlgorithmException: Unauthorized alg=' . ($algorithm ?? '(none)') . ' kty=' . $keyType;
    }

    public static function expectedOutcomesDifferingFromSpec(): iterable
    {
        $nativeMlDsa = PHP_VERSION_ID >= 80400 && OPENSSL_VERSION_NUMBER >= 0x30500000;
        foreach (['validMlDsa44' => 'ML-DSA-44', 'validMlDsa65' => 'ML-DSA-65', 'validMlDsa87' => 'ML-DSA-87'] as $tokenName => $algorithm) {
            $expected = $nativeMlDsa ? self::ACCEPTED : 'AuthressSdk\Login\PQC_Algorithm_Not_Supported_Error: Unauthorized alg=' . $algorithm . ' kty=AKP';
            yield $tokenName . ($nativeMlDsa ? ' on PHP 8.4 with OpenSSL 3.5' : ' without PHP 8.4 and OpenSSL 3.5') => [$tokenName, $expected];
        }
    }
}
