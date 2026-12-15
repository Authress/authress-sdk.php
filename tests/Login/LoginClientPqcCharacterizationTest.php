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
        } catch (Throwable $e) {
            $outcome = get_class($e) . ': ' . $e->getMessage();
        }
        return $outcome . ($this->raisedPhpErrors ? ' | php errors: ' . implode(' / ', $this->raisedPhpErrors) : '');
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
    private const CRASH_ON_KEY_WITHOUT_X = 'Lcobucci\JWT\Signer\InvalidKeyProvided: Key cannot be empty'
        . ' | php errors: Undefined property: stdClass::$x'
        . ' / strtr(): Passing null to parameter #1 ($string) of type string is deprecated';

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
    }

    public static function expectedOutcomesDifferingFromSpec(): iterable
    {
        yield 'validRS512With2048BitKey' => ['validRS512With2048BitKey', self::CRASH_ON_KEY_WITHOUT_X];
        yield 'validRS512With4096BitKey' => ['validRS512With4096BitKey', self::CRASH_ON_KEY_WITHOUT_X];
        yield 'validRS256With2048BitKey' => ['validRS256With2048BitKey', self::CRASH_ON_KEY_WITHOUT_X];
        yield 'validRS512WhenJwkHasNoAlg' => ['validRS512WhenJwkHasNoAlg', self::CRASH_ON_KEY_WITHOUT_X];
        yield 'validMlDsa44' => ['validMlDsa44', self::CRASH_ON_KEY_WITHOUT_X];
        yield 'headerAlgRS256ForRS512Key' => ['headerAlgRS256ForRS512Key', self::CRASH_ON_KEY_WITHOUT_X];
        yield 'validES256' => ['validES256', self::UNAUTHORIZED];
        yield 'validEdDSAWhenJwkHasNoAlg' => ['validEdDSAWhenJwkHasNoAlg', self::ACCEPTED];
        yield 'headerAlgDiffersFromJwkAlg' => ['headerAlgDiffersFromJwkAlg', self::UNAUTHORIZED];
        yield 'validES384' => ['validES384', self::UNAUTHORIZED];
        yield 'validES512' => ['validES512', self::UNAUTHORIZED];
        yield 'validES384WhenJwkHasNoAlg' => ['validES384WhenJwkHasNoAlg', self::UNAUTHORIZED];
        yield 'validES512WhenJwkHasNoAlg' => ['validES512WhenJwkHasNoAlg', self::UNAUTHORIZED];
        yield 'validMlDsa65' => ['validMlDsa65', self::CRASH_ON_KEY_WITHOUT_X];
        yield 'validMlDsa87' => ['validMlDsa87', self::CRASH_ON_KEY_WITHOUT_X];
        yield 'validRS512With1024BitKey' => ['validRS512With1024BitKey', self::CRASH_ON_KEY_WITHOUT_X];
        yield 'validRS512With3072BitKey' => ['validRS512With3072BitKey', self::CRASH_ON_KEY_WITHOUT_X];
        yield 'validRS512With8192BitKey' => ['validRS512With8192BitKey', self::CRASH_ON_KEY_WITHOUT_X];
        yield 'validRS512With8200BitKey' => ['validRS512With8200BitKey', self::CRASH_ON_KEY_WITHOUT_X];
        yield 'validRS256With3072BitKey' => ['validRS256With3072BitKey', self::CRASH_ON_KEY_WITHOUT_X];
    }
}
