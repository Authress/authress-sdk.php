<?php

namespace AuthressSdk\Api;

use AuthressSdk\AuthressClient;
use AuthressSdk\Model\ClientAccessKey;
use DateTime;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AuthressSdk\Api\ServiceClientsApi
 */
class ServiceClientsApiTest extends TestCase
{
    private const LINKS_JSON = ['Content-Type' => 'application/links+json'];
    private const FULL_ACCESS_KEY = '{"keyId":"abcd","clientId":"sc_fixture","publicKey":"MCowBQYDK2VwAyEA",'
        . '"algorithm":"EdDSA","generationDate":"2024-01-15T12:00:00.000Z","clientSecret":"secret",'
        . '"accessKey":"sc_fixture.abcd.acc_fixture.key"}';

    private array $history = [];

    private function apiWithResponses(array $responses): ServiceClientsApi
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $guzzle = new Client(['handler' => $stack]);

        return new class (new AuthressClient('https://fixture.authress.test'), $guzzle) extends ServiceClientsApi {
            public function __construct(AuthressClient $config, Client $guzzle)
            {
                parent::__construct($config);
                $this->client = $guzzle;
            }
        };
    }

    public function testRequestAccessKeyPostsPublicKeyAndAlgorithm(): void
    {
        $api = $this->apiWithResponses([new Response(201, self::LINKS_JSON, self::FULL_ACCESS_KEY)]);
        $accessKey = (new ClientAccessKey())->setPublicKey('MCowBQYDK2VwAyEA')->setAlgorithm('RS512');

        $api->requestAccessKey('sc_fixture', $accessKey);

        $this->assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://fixture.authress.test/v1/clients/sc_fixture/access-keys', (string)$request->getUri());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('application/links+json', $request->getHeaderLine('Accept'));
        $this->assertJsonStringEqualsJsonString(
            '{"publicKey":"MCowBQYDK2VwAyEA","algorithm":"RS512"}',
            (string)$request->getBody()
        );
    }

    public function testRequestAccessKeyNeverSendsReadOnlyProperties(): void
    {
        $api = $this->apiWithResponses([new Response(201, self::LINKS_JSON, self::FULL_ACCESS_KEY)]);
        $accessKey = (new ClientAccessKey())
            ->setKeyId('abcd')
            ->setClientId('sc_fixture')
            ->setGenerationDate(new DateTime('2024-01-15T12:00:00.000Z'))
            ->setClientSecret('secret')
            ->setAccessKey('x')
            ->setPublicKey('MCowBQYDK2VwAyEA');

        $api->requestAccessKey('sc_fixture', $accessKey);

        $this->assertJsonStringEqualsJsonString(
            '{"publicKey":"MCowBQYDK2VwAyEA"}',
            (string)$this->history[0]['request']->getBody()
        );
    }

    public function testRequestAccessKeyWithoutModelSendsEmptyBody(): void
    {
        $api = $this->apiWithResponses([new Response(201, self::LINKS_JSON, self::FULL_ACCESS_KEY)]);

        $api->requestAccessKey('sc_fixture');

        $this->assertSame('', (string)$this->history[0]['request']->getBody());
    }

    public function testRequestAccessKeyReadsEveryPropertyFromLinksJsonResponse(): void
    {
        $api = $this->apiWithResponses([new Response(201, self::LINKS_JSON, self::FULL_ACCESS_KEY)]);

        $accessKey = $api->requestAccessKey('sc_fixture');

        $this->assertSame('abcd', $accessKey->getKeyId());
        $this->assertSame('sc_fixture', $accessKey->getClientId());
        $this->assertSame('MCowBQYDK2VwAyEA', $accessKey->getPublicKey());
        $this->assertSame('EdDSA', $accessKey->getAlgorithm());
        $this->assertInstanceOf(DateTime::class, $accessKey->getGenerationDate());
        $this->assertSame(
            (new DateTime('2024-01-15T12:00:00.000Z'))->getTimestamp(),
            $accessKey->getGenerationDate()->getTimestamp()
        );
        $this->assertSame('secret', $accessKey->getClientSecret());
        $this->assertSame('sc_fixture.abcd.acc_fixture.key', $accessKey->getAccessKey());
    }

    public function testGetClientExposesEachVerificationKeysAlgorithm(): void
    {
        $body = '{"clientId":"sc_fixture","createdTime":"2024-01-15T12:00:00.000Z","verificationKeys":['
            . '{"keyId":"abcd","clientId":"sc_fixture","publicKey":"MCowBQYDK2VwAyEA","algorithm":"EdDSA",'
            . '"generationDate":"2024-01-15T12:00:00.000Z"},{"keyId":"efgh","algorithm":"RS512"}]}';
        $api = $this->apiWithResponses([new Response(200, self::LINKS_JSON, $body)]);

        $client = $api->getClient('sc_fixture');

        $request = $this->history[0]['request'];
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://fixture.authress.test/v1/clients/sc_fixture', (string)$request->getUri());
        $keys = $client->getVerificationKeys();
        $this->assertCount(2, $keys);
        $this->assertSame('abcd', $keys[0]->getKeyId());
        $this->assertSame('EdDSA', $keys[0]->getAlgorithm());
        $this->assertSame('MCowBQYDK2VwAyEA', $keys[0]->getPublicKey());
        $this->assertSame('efgh', $keys[1]->getKeyId());
        $this->assertSame('RS512', $keys[1]->getAlgorithm());
    }

    public function testRequestAccessKeyAcceptsResponseWithOnlyKeyId(): void
    {
        $api = $this->apiWithResponses([new Response(201, self::LINKS_JSON, '{"keyId":"abcd"}')]);

        $accessKey = $api->requestAccessKey('sc_fixture');

        $this->assertSame('abcd', $accessKey->getKeyId());
        $this->assertNull($accessKey->getClientId());
        $this->assertNull($accessKey->getPublicKey());
        $this->assertNull($accessKey->getAlgorithm());
        $this->assertNull($accessKey->getGenerationDate());
        $this->assertNull($accessKey->getClientSecret());
        $this->assertNull($accessKey->getAccessKey());
    }
}
