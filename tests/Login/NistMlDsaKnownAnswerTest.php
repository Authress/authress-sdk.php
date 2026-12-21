<?php

namespace AuthressSdk\Login;

use Lcobucci\JWT\Signer\Key\InMemory;
use PHPUnit\Framework\TestCase;

/**
 * @covers \AuthressSdk\Login\MlDsaSigner
 */
class NistMlDsaKnownAnswerTest extends TestCase
{
    private static function knownAnswerTests(): object
    {
        return json_decode(file_get_contents(__DIR__ . '/../fixtures/nist-ml-dsa-known-answer-tests.json'));
    }

    /** The SubjectPublicKeyInfo the token verifier builds from an AKP JWK: the DER header for the parameter set followed by the raw public key. */
    private static function publicKeyPem(string $parameterSet, string $publicKeyHex): string
    {
        $headers = [
            'ML-DSA-44' => '30820532300b06096086480165030403110382052100',
            'ML-DSA-65' => '308207b2300b0609608648016503040312038207a100',
            'ML-DSA-87' => '30820a32300b060960864801650304031303820a2100',
        ];
        $der = hex2bin($headers[$parameterSet] . $publicKeyHex);
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    public function testPinsTheNistAcvpServerCommitTheKnownAnswerTestsComeFrom(): void
    {
        $this->assertSame('c719d09ba78c58c8a2083f0967c23fafb2e088bc', self::knownAnswerTests()->source->commit);
    }

    public static function signatureVerificationKnownAnswers(): iterable
    {
        foreach (self::knownAnswerTests()->signatureVerification as $knownAnswer) {
            yield "$knownAnswer->vectorSet $knownAnswer->parameterSet tcId $knownAnswer->tcId ($knownAnswer->reason)" => [$knownAnswer];
        }
    }

    /**
     * @dataProvider signatureVerificationKnownAnswers
     */
    public function testTheTokenVerifierMlDsaSignerVerifiesTheKnownAnswer(object $knownAnswer): void
    {
        $signer = new MlDsaSigner($knownAnswer->parameterSet);

        $verified = $signer->verify(hex2bin($knownAnswer->signature), hex2bin($knownAnswer->message), InMemory::plainText(self::publicKeyPem($knownAnswer->parameterSet, $knownAnswer->pk)));

        $this->assertSame($knownAnswer->testPassed, $verified);
    }
}
