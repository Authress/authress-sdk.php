<?php

namespace AuthressSdk;

use PHPUnit\Framework\TestCase;

/**
 * Every generated api builds its request url as the configured host followed by a resource path that starts with "/",
 * so the host must never keep a trailing slash or every request goes to "//v1/...".
 *
 * @covers \AuthressSdk\AuthressClient
 */
class BaseUrlTest extends TestCase
{
    public function testTrailingSlashesOnTheBaseUrlAreStripped(): void
    {
        $client = new AuthressClient('https://auth.example.com//');
        self::assertSame('https://auth.example.com', $client->getHost());
    }

    public function testEveryGeneratedApiResourcePathStartsWithASlash(): void
    {
        $sources = glob(__DIR__ . '/../../lib/Api/*Api.php');
        self::assertNotEmpty($sources);
        $resourcePathCount = 0;
        foreach ($sources as $source) {
            preg_match_all("/\\\$resourcePath = '([^']*)'/", file_get_contents($source), $matches);
            foreach ($matches[1] as $resourcePath) {
                $resourcePathCount++;
                self::assertStringStartsWith('/', $resourcePath, basename($source));
            }
        }
        self::assertGreaterThan(0, $resourcePathCount);
    }
}
