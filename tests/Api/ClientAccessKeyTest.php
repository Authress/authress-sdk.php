<?php

namespace AuthressSdk\Api;

use AuthressSdk\Model\ClientAccessKey;
use AuthressSdk\ObjectSerializer;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AuthressSdk\Model\ClientAccessKey
 * @covers \AuthressSdk\ObjectSerializer
 */
class ClientAccessKeyTest extends TestCase
{
    public function testDeserializePopulatesAlgorithmAndPublicKey(): void
    {
        $json = '{"keyId":"key_1","clientId":"client_1","algorithm":"RS512","publicKey":"MIIBIjANBgkqhkiG9w0B"}';

        $accessKey = ObjectSerializer::deserialize(json_decode($json), ClientAccessKey::class);

        $this->assertSame('RS512', $accessKey->getAlgorithm());
        $this->assertSame('MIIBIjANBgkqhkiG9w0B', $accessKey->getPublicKey());
        $this->assertSame('client_1', $accessKey->getClientId());
    }

    public function testSerializeIncludesAlgorithmAndPublicKeyWhenSet(): void
    {
        $accessKey = new ClientAccessKey(['client_id' => 'client_1']);
        $accessKey->setAlgorithm('EdDSA')->setPublicKey('MCowBQYDK2VwAyEA');

        $serialized = json_decode(json_encode(ObjectSerializer::sanitizeForSerialization($accessKey)), true);

        $this->assertSame(['clientId' => 'client_1', 'publicKey' => 'MCowBQYDK2VwAyEA', 'algorithm' => 'EdDSA'], $serialized);
    }

    public function testSerializeOmitsAlgorithmAndPublicKeyWhenUnset(): void
    {
        $accessKey = new ClientAccessKey(['client_id' => 'client_1']);

        $serialized = json_decode(json_encode(ObjectSerializer::sanitizeForSerialization($accessKey)), true);

        $this->assertSame(['clientId' => 'client_1'], $serialized);
    }

    public function testUnknownAlgorithmIsAcceptedAndModelStaysValid(): void
    {
        $accessKey = new ClientAccessKey(['client_id' => 'client_1']);
        $accessKey->setAlgorithm('ML-DSA-44');

        $this->assertSame('ML-DSA-44', $accessKey->getAlgorithm());
        $this->assertTrue($accessKey->valid());
    }
}
