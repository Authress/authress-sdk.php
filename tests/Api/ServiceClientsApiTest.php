<?php

namespace AuthressSdk\Api;

use AuthressSdk\AuthressClient;
use AuthressSdk\Model\ClientAccessKey;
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
    private const CREATED_ACCESS_KEY = '{"clientId":"sc_fixture","keyId":"abcd","algorithm":"EdDSA","accessKey":"x"}';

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
        $api = $this->apiWithResponses([new Response(201, [], self::CREATED_ACCESS_KEY)]);
        $accessKey = (new ClientAccessKey())->setPublicKey('MCowBQYDK2VwAyEA')->setAlgorithm('RS512');

        $api->requestAccessKey('sc_fixture', $accessKey);

        $this->assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://fixture.authress.test/v1/clients/sc_fixture/access-keys', (string)$request->getUri());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('{"publicKey":"MCowBQYDK2VwAyEA","algorithm":"RS512"}', (string)$request->getBody());
    }

    public function testRequestAccessKeyWithoutModelSendsEmptyBody(): void
    {
        $api = $this->apiWithResponses([new Response(201, [], self::CREATED_ACCESS_KEY)]);

        $api->requestAccessKey('sc_fixture');

        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://fixture.authress.test/v1/clients/sc_fixture/access-keys', (string)$request->getUri());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('', (string)$request->getBody());
    }

    public function testRequestAccessKeyReturnsAlgorithmFromResponse(): void
    {
        $api = $this->apiWithResponses([new Response(201, [], self::CREATED_ACCESS_KEY)]);

        $accessKey = $api->requestAccessKey('sc_fixture');

        $this->assertSame('EdDSA', $accessKey->getAlgorithm());
    }
}
