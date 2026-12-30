<?php
namespace AuthressSdk\Login;

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

class LifetimeJwksLoginClient extends LoginClient
{
    public array $keys = [];
    public ?\Throwable $failure = null;
    public int $fetches = 0;
    public int $now = 1900000000;

    public function __construct(string $host)
    {
        parent::__construct($host, 'app_fixture');
    }

    protected function fetchJwks(string $jwksPath = '/.well-known/openid-configuration/jwks'): array
    {
        $this->fetches++;
        if ($this->failure !== null) {
            throw $this->failure;
        }
        return $this->keys;
    }

    protected function now(): int
    {
        return $this->now;
    }
}

/**
 * @covers \AuthressSdk\Login\LoginClient
 */
class LoginClientVerificationKeyLifetimeTest extends TestCase
{
    private const HOUR = 60 * 60;
    private const MINUTE = 60;
    private const ACCEPTED = 'accepted';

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

    private static function jwksWithKey(): array
    {
        return self::fixtures()->jwks->jwksAllWithAlg->keys;
    }

    private function client(): LifetimeJwksLoginClient
    {
        $client = new LifetimeJwksLoginClient(self::fixtures()->issuer);
        $client->keys = self::jwksWithKey();
        return $client;
    }

    private function outcome(LoginClient $client): string
    {
        try {
            $client->verifyToken(self::fixtures()->tokens->validEdDSA->token);
            return self::ACCEPTED;
        } catch (\Throwable $error) {
            return get_class($error) . ': ' . $error->getMessage();
        }
    }

    public function testATokenVerifiedEveryMinuteForAnHourAsksForTheJwksOnce(): void
    {
        $client = $this->client();
        for ($minute = 0; $minute < 60; $minute++) {
            $this->assertSame(self::ACCEPTED, $this->outcome($client));
            $client->now += self::MINUTE;
        }

        $this->assertSame(1, $client->fetches);
    }

    public function testTheTokenIsRejectedAnHourLaterWhenTheKeyWasDeletedInTheMeantimeAlthoughTheKeyWasUsedEveryMinuteUntilThen(): void
    {
        $client = $this->client();
        for ($minute = 0; $minute < 60; $minute++) {
            $this->assertSame(self::ACCEPTED, $this->outcome($client));
            $client->now += self::MINUTE;
        }
        $client->keys = [];

        $this->assertSame('Exception: Unauthorized', $this->outcome($client));
    }

    public function testTheKeyIsKeptInTheSessionOnlyForAnHourToo(): void
    {
        $first = $this->client();
        $this->assertSame(self::ACCEPTED, $this->outcome($first));
        (new ReflectionProperty(LoginClient::class, 'jwkCache'))->setValue(null, []);
        $second = $this->client();
        $second->now = $first->now + self::HOUR - 1;
        $this->assertSame(self::ACCEPTED, $this->outcome($second));
        $this->assertSame(0, $second->fetches);

        $second->now = $first->now + self::HOUR;
        $second->keys = [];

        $this->assertSame('Exception: Unauthorized', $this->outcome($second));
        $this->assertSame(1, $second->fetches);
    }

    public function testTheTokenIsStillAcceptedAfterTheHourWhenTheJwksCannotBeFetched(): void
    {
        $client = $this->client();
        $this->assertSame(self::ACCEPTED, $this->outcome($client));
        $client->now += self::HOUR;
        $client->failure = new RuntimeException('Authress is down');

        $this->assertSame(self::ACCEPTED, $this->outcome($client));
    }

    public function testTheJwksIsAskedForOnceAMinuteAtMostWhileTheKeyDoesNotExistAndAKeyCreatedInTheMeantimeIsThenFound(): void
    {
        $client = $this->client();
        $client->keys = [];
        $this->assertSame('Exception: Unauthorized', $this->outcome($client));
        $this->assertSame('Exception: Unauthorized', $this->outcome($client));
        $this->assertSame(1, $client->fetches);

        $client->keys = self::jwksWithKey();
        $client->now += self::MINUTE;

        $this->assertSame(self::ACCEPTED, $this->outcome($client));
        $this->assertSame(2, $client->fetches);
    }

    public function testAJwksThatAnswers404IsTheSameAsAKeyThatDoesNotExistAndIsRememberedForAMinute(): void
    {
        $client = $this->client();
        $client->failure = new ClientException('Not Found', new Request('GET', '/jwks'), new Response(404));

        $this->assertSame('Exception: Unauthorized', $this->outcome($client));
        $this->assertSame('Exception: Unauthorized', $this->outcome($client));
        $this->assertSame(1, $client->fetches);
    }

    public function testTheFailureIsThrownWhenTheJwksCannotBeFetchedAndNothingWasCached(): void
    {
        $client = $this->client();
        $client->failure = new RuntimeException('Authress is down');

        $this->assertSame('RuntimeException: Authress is down', $this->outcome($client));
        $this->assertSame('RuntimeException: Authress is down', $this->outcome($client));
        $this->assertSame(2, $client->fetches);
    }

    public function testTheSameKeyIdOfTwoDifferentLoginHostsHasTwoDifferentAnswers(): void
    {
        $other = new LifetimeJwksLoginClient('https://other.example.com');
        $other->keys = [];
        $client = $this->client();
        $this->assertSame(self::ACCEPTED, $this->outcome($client));

        $this->assertSame('Exception: Unauthorized', $this->outcome($other));
        $this->assertSame(self::ACCEPTED, $this->outcome($client));
        $this->assertSame(0, $other->fetches);
        $this->assertSame(1, $client->fetches);
    }

    public function testAKeyCachedInTheSessionByAnOlderSdkVersionWithNoFetchTimeIsNotTrusted(): void
    {
        $key = self::fixtures()->jwks->jwksAllWithAlg->keys[0];
        $_SESSION['authress_jwk'][$key->kid] = \Lcobucci\JWT\Signer\Key\InMemory::plainText(base64_decode(strtr($key->x, '-_', '+/')), true);
        $client = $this->client();
        $client->keys = [];

        $this->assertSame('Exception: Unauthorized', $this->outcome($client));
        $this->assertSame(1, $client->fetches);
    }

    public function testAtMost1000KeysAreKeptAndTheOneFetchedLongestAgoIsRemovedFirst(): void
    {
        $client = $this->client();
        $cache = new ReflectionProperty(LoginClient::class, 'jwkCache');
        $keyOf = static fn (int $index) => [
            'jwk' => ['EdDSA', \Lcobucci\JWT\Signer\Key\InMemory::plainText(str_repeat('a', 32), true)],
            'fetchedAt' => 1900000000 + $index
        ];
        $store = [];
        for ($index = 0; $index <= 1000; $index++) {
            $store["https://fixture|key$index"] = $keyOf($index);
        }
        $cache->setValue(null, []);
        $method = new \ReflectionMethod(LoginClient::class, 'storeEntry');
        foreach ($store as $cacheKey => $entry) {
            $method->invoke($client, $cacheKey, $entry['jwk']);
        }

        $kept = array_keys($cache->getValue());
        $this->assertCount(1000, $kept);
        $this->assertNotContains('https://fixture|key0', $kept);
        $this->assertContains('https://fixture|key1000', $kept);
    }

    public function testAtMost1000EmptyAnswersAreKeptSeparatelyFromTheKeys(): void
    {
        $client = $this->client();
        $cache = new ReflectionProperty(LoginClient::class, 'jwkCache');
        $method = new \ReflectionMethod(LoginClient::class, 'storeEntry');
        $method->invoke($client, 'https://fixture|real-key', ['EdDSA', \Lcobucci\JWT\Signer\Key\InMemory::plainText(str_repeat('a', 32), true)]);
        for ($index = 0; $index <= 1000; $index++) {
            $method->invoke($client, "https://fixture|unknown$index", null);
        }

        $kept = array_keys($cache->getValue());
        $this->assertCount(1001, $kept);
        $this->assertContains('https://fixture|real-key', $kept);
        $this->assertNotContains('https://fixture|unknown0', $kept);
        $this->assertContains('https://fixture|unknown1000', $kept);
    }
}
