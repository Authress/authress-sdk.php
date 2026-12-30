<?php
/**
 * LoginClient
 *
 * @category Class
 *
 * @author   Authress Developers
 *
 * @link     https://authress.io/app/#/api
 */

namespace AuthressSdk\Login;

use AuthressSdk\ApiException;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\CookieJarInterface;
use GuzzleHttp\Exception\RequestException;
use Lcobucci\Clock\SystemClock;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Validation\Validator;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Validation\Constraint;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;

/**
 * LoginClient Class Doc Comment
 *
 * @category Class
 *
 * @author   Authress Developers
 *
 * @link     https://authress.io/app/#/api
 */
class LoginClient
{
    private static array $jwkCache = [];

    private const FOUND_KEY_LIFETIME_SECONDS = 60 * 60;
    private const KEY_NOT_FOUND_LIFETIME_SECONDS = 60;
    private const MAXIMUM_ENTRIES_PER_KIND = 1000;
    private const MINIMUM_RSA_MODULUS_BITS = 2048;
    private const MAXIMUM_RSA_MODULUS_BITS = 8192;

    /** The DER SubjectPublicKeyInfo header of each ML-DSA parameter set (FIPS 204 OIDs), which the raw `pub` of an AKP JWK follows. */
    private const ML_DSA_SPKI_PREFIX = [
        'ML-DSA-44' => '30820532300b06096086480165030403110382052100',
        'ML-DSA-65' => '308207b2300b0609608648016503040312038207a100',
        'ML-DSA-87' => '30820a32300b060960864801650304031303820a2100',
    ];

    private const ML_DSA_PUBLIC_KEY_LENGTH = ['ML-DSA-44' => 1312, 'ML-DSA-65' => 1952, 'ML-DSA-87' => 2592];
    /**
     * @var ClientInterface
     */
    protected $client;
    /**
     * @var \GuzzleHttp\Cookie\CookieJarInterface|\GuzzleHttp\Cookie\CookieJar
     */
    protected CookieJarInterface $cookieJar;

    private string $authressLoginHostUrl;

    private string $applicationId;

    public function __construct(string $authressLoginHostUrl, string $applicationId)
    {
        $this->authressLoginHostUrl = rtrim($authressLoginHostUrl, '/');
        $this->applicationId = $applicationId;

        $this->cookieJar = new CookieJar();

        $this->client = new Client(
            [
                'base_uri' => $this->authressLoginHostUrl,
                'cookies' => $this->cookieJar,
            ]
        );
    }

    /**
     * unlinkIdentity
     *
     * Unlink an identity from the user's account. Throws an error if identity cannot be unlinked.
     *
     * @param  string Specify the provider connection id that user would like to unlink - see https://authress.io/app/#/manage?focus=connections (required)
     *
     * @throws InvalidArgumentException
     * @throws \AuthressSdk\ApiException
     */
    public function unlinkIdentity(string $connectionId)
    {
        $userSessionExists = $this->userSessionExists();
        $token = $this->getToken();
        if (!$userSessionExists || !$token) {
            throw new Exception("User must be logged into an existing account before linking a second account.");
        }

        if ($connectionId === null) {
            throw new InvalidArgumentException("connectionId must be specified");
        }

        try {
            $response = $this->client->request(
                'DELETE',
                '/api/identities/' . $connectionId,
                [
                    'headers' => [
                        'Cookie' => 'authress-session=' . ($_COOKIE["authress-session"] ?? ''),
                        'Authorization' => 'Bearer ' . $token,
                        'User-Agent' => 'Authress SDK; PHP; ;',
                        'Origin' => $this->authressLoginHostUrl
                    ]
                ]
            );
            $statusCode = $response->getStatusCode();

            if ($statusCode < 200 || $statusCode > 299) {
                throw new ApiException(
                    sprintf(
                        '[%d] Error connecting to the API',
                        $statusCode
                    ),
                    $statusCode,
                    $response->getHeaders(),
                    $response->getBody()
                );
            }
        } catch (RequestException $e) {
            throw new ApiException(
                "[{$e->getCode()}] {$e->getMessage()}",
                $e->getCode(),
                $e->getResponse() ? $e->getResponse()->getHeaders() : null,
                $e->getResponse() ? $e->getResponse()->getBody()->getContents() : null
            );
        }
    }

    /**
     * userSessionExists
     *
     * Call this function on every route change. It will check if the user just logged in or is still logged in.
     */
    public function userSessionExists(): bool
    {
        $authRequest = $_SESSION["authenticationRequest"] ?? null;

        // Your app was redirected to from the Authress Hosted Login page. The next step is to show the user the login widget and enable them to login.
        $state = $_GET['state'] ?? null;
        $flow = $_GET['flow'] ?? null;
        if ($state !== null && $flow === 'oauthLogin') {
            return false;
        }

        $userData = $this->getUserIdentity();
        // User is already logged in
        if (isset($userData)) {
            return true;
        }

        $authCode = $_GET['code'] ?? null;
        $nonce = isset($authRequest) && isset($authRequest->nonce) ? $authRequest->nonce : null;
        if (isset($authCode) && isset($nonce)) {
            try {
                $response = $this->client->request(
                    'POST',
                    '/api/authentication/' . $nonce . '/tokens',
                    [
                        'headers' => [
                            'User-Agent' => 'Authress SDK; PHP; ;',
                            'Origin' => $this->authressLoginHostUrl
                        ],
                        'json' => [
                            'code' => $authCode,
                            'grant_type' => 'authorization_code',
                            'redirect_uri' => $authRequest->redirectUrl,
                            'code_verifier' => $authRequest->codeVerifier,
                            'client_id' => $this->applicationId
                        ]
                    ]
                );

                $json = json_decode($response->getBody());
                $idToken = $json->id_token ?? null;
                $accessTokenCookie = $this->cookieJar->getCookieByName('authorization') !== null ? $this->cookieJar->getCookieByName('authorization')->getValue() : null;
                $accessToken = $json->access_token ?? $accessTokenCookie;
                $_SESSION['authorization'] = $accessToken;
                $_SESSION['user'] = $idToken;
                unset($_SESSION["authenticationRequest"]);
                return true;
            } catch (Exception $e) {
                unset($_SESSION["authenticationRequest"]);
                throw $e;
            }
        }

        try {
            $response = $this->client->request(
                'GET',
                '/api/session',
                [
                    'headers' => [
                        'Cookie' => 'authress-session=' . ($_COOKIE["authress-session"] ?? ''),
                        'User-Agent' => 'Authress SDK; PHP; ;',
                        'Origin' => $this->authressLoginHostUrl
                    ]
                ]
            );
            $authressSession = $this->cookieJar->getCookieByName('authress-session') !== null ? $this->cookieJar->getCookieByName('authress-session')->getValue() : null;
            setcookie(
                'authress-session',
                $authressSession,
                [
                    'expires' => time() + 60 * 60 * 24 * 90,
                    'domain' => str_replace("https://", "", $this->authressLoginHostUrl),
                    'path' => '/',
                    'httponly' => true,
                    'secure' => true,
                    'samesite' => 'Strict'
                ]
            );

            $json = json_decode($response->getBody());
            $idToken = $json->id_token ?? null;
            $accessTokenCookie = $this->cookieJar->getCookieByName('authorization') !== null ? $this->cookieJar->getCookieByName('authorization')->getValue() : null;
            $accessToken = $json->access_token ?? $accessTokenCookie;
            $_SESSION['authorization'] = $accessToken;
            $_SESSION['user'] = $idToken;
            if (!isset($idToken) || $idToken === null || $idToken === '') {
                return false;
            }

            return true;
        } catch (Exception $e) {
            if ($e->getCode() !== 403 && $e->getCode() !== 404) {
                throw $e;
            }
        }

        return false;
    }

    /**
     * @description Gets the user's profile data and returns it if it exists. Should be called after {@link userSessionExists} or it will be empty.
     *
     * @return object The user data object.
     */
    public function getUserIdentity()
    {
        $idToken = $_SESSION['user'] ?? null;
        if ($idToken === null) {
            return null;
        }
        $decoded = json_decode(base64_decode(strtr($this->decodeToken($idToken)->toString(), '-_', '+/')));
        if ($decoded->exp < time()) {
            return null;
        }
        return $decoded;
    }

    private function decodeToken(string $token)
    {
        $token = (new Parser(new JoseEncoder()))->parse($token);
        return $token->claims();
    }

    /**
     * getToken
     *
     * Returns the user's bearer token if it exists.
     *
     * @return string the authorization token ready to be used if it exists.
     */
    public function getToken(): ?string
    {
        return $_SESSION['authorization'] ?? null;
    }

    /**
     * linkIdentity
     *
     * Link a new identity to the currently logged in user. The user will be asked to authenticate to a new connection. This will navigate the user to their selected connection/provider and then redirect back to the LinkIdentityParameters.redirectUrl.
     *
     * @param \AuthressSdk\Login\LinkIdentityParameters $linkIdentityParameters
     *
     * @throws \AuthressSdk\ApiException
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function linkIdentity(LinkIdentityParameters $linkIdentityParameters)
    {
        $userSessionExists = $this->userSessionExists();
        $token = $this->getToken();
        if (!$userSessionExists || !$token) {
            throw new Exception("User must be logged into an existing account before linking a second account.");
        }

        if ($linkIdentityParameters->connectionId === null && $linkIdentityParameters->tenantLookupIdentifier === null) {
            throw new InvalidArgumentException("connectionId or tenantLookupIdentifier must be specified");
        }

        $codeVerifier = Pkce::generateCodeVerifier();
        $codeChallenge = Pkce::generateCodeChallenge($codeVerifier);

        $redirectUrl = $linkIdentityParameters->redirectUrl ?? $this->getCurrentUrl();

        try {
            $response = $this->client->request(
                'POST',
                '/api/authentication',
                [
                    'headers' => [
                        'Cookie' => 'authress-session=' . ($_COOKIE["authress-session"] ?? ''),
                        'Authorization' => 'Bearer ' . $token,
                        'User-Agent' => 'Authress SDK; PHP; ;',
                        'Origin' => $this->authressLoginHostUrl
                    ],
                    'json' => [
                        'linkIdentity' => true,
                        'redirectUrl' => $redirectUrl,
                        'codeChallengeMethod' => 'S256',
                        'codeChallenge' => $codeChallenge,
                        'connectionId' => $linkIdentityParameters->connectionId,
                        'tenantLookupIdentifier' => $linkIdentityParameters->tenantLookupIdentifier,
                        'applicationId' => $this->applicationId
                    ]
                ]
            );
            $statusCode = $response->getStatusCode();

            if ($statusCode < 200 || $statusCode > 299) {
                throw new ApiException(
                    sprintf(
                        '[%d] Error connecting to the API',
                        $statusCode
                    ),
                    $statusCode,
                    $response->getHeaders(),
                    $response->getBody()
                );
            }

            $json = json_decode($response->getBody());
            header("Location: " . $json->authenticationUrl);
            exit();
        } catch (RequestException $e) {
            throw new ApiException(
                "[{$e->getCode()}] {$e->getMessage()}",
                $e->getCode(),
                $e->getResponse() ? $e->getResponse()->getHeaders() : null,
                $e->getResponse() ? $e->getResponse()->getBody()->getContents() : null
            );
        }
    }

    private function getCurrentUrl()
    {
        $s = $_SERVER;
        $ssl = (!empty($s['HTTPS']) && $s['HTTPS'] == 'on');
        $sp = strtolower($s['SERVER_PROTOCOL']);
        $protocol = substr($sp, 0, strpos($sp, '/')) . (($ssl) ? 's' : '');
        $port = $s['SERVER_PORT'];
        $port = ((!$ssl && $port == '80') || ($ssl && $port == '443')) ? '' : ':' . $port;
        $host = $s['HTTP_HOST'] ?? null;
        $host = $host ?? $s['SERVER_NAME'] . $port;

        // Remove specific parameter from query string
        $filteredURL = $_SERVER['REQUEST_URI'];
        $filteredURL = preg_replace('~(\?|&)' . 'iss' . '=[^&]*~', '$1', $filteredURL);
        $filteredURL = preg_replace('~(\?|&)' . 'nonce' . '=[^&]*~', '$1', $filteredURL);
        $filteredURL = preg_replace('~(\?|&)' . 'code' . '=[^&]*~', '$1', $filteredURL);
        $filteredURL = preg_replace('~(\?|&)' . 'state' . '=[^&]*~', '$1', $filteredURL);
        $filteredURL = preg_replace('~(\?|&)' . 'access_token' . '=[^&]*~', '$1', $filteredURL);
        $filteredURL = preg_replace('~(\?|&)' . 'id_token' . '=[^&]*~', '$1', $filteredURL);
        $filteredURL = preg_replace('~(\?|&)' . 'expires_in' . '=[^&]*~', '$1', $filteredURL);

        return $protocol . '://' . $host . $filteredURL;
    }

    /**
     * authenticate
     *
     * Logs a user in, if the user is not logged in, will redirect the user to their selected connection/provider and then redirect back to the authenticationParameters.redirectUrl
     *
     * @param \AuthressSdk\Login\AuthenticationParameters $authenticationParameters Parameters for controlling how and when users should be authenticated for the app. (required)
     *
     * @throws \InvalidArgumentException
     */
    public function authenticate(AuthenticationParameters $authenticationParameters): bool
    {
        if (!$authenticationParameters->force) {
            $userSessionExists = $this->userSessionExists();
            if ($userSessionExists) {
                return true;
            }
        }

        if ($authenticationParameters->connectionId === null && $authenticationParameters->tenantLookupIdentifier === null) {
            throw new InvalidArgumentException("connectionId or tenantLookupIdentifier must be specified");
        }

        $codeVerifier = Pkce::generateCodeVerifier();
        $codeChallenge = Pkce::generateCodeChallenge($codeVerifier);

        $redirectUrl = $authenticationParameters->redirectUrl ?? $this->getCurrentUrl();

        try {
            $response = $this->client->request(
                'POST',
                '/api/authentication',
                [
                    'headers' => [
                        'User-Agent' => 'Authress SDK; PHP; ;',
                        'Origin' => $this->authressLoginHostUrl
                    ],
                    'json' => [
                        'redirectUrl' => $redirectUrl,
                        'codeChallengeMethod' => 'S256',
                        'codeChallenge' => $codeChallenge,
                        'connectionId' => $authenticationParameters->connectionId,
                        'tenantLookupIdentifier' => $authenticationParameters->tenantLookupIdentifier,
                        'applicationId' => $this->applicationId,
                        'responseLocation' => 'query',
                        'flowType' => 'code'
                    ]
                ]
            );
            $statusCode = $response->getStatusCode();

            if ($statusCode < 200 || $statusCode > 299) {
                throw new ApiException(
                    sprintf(
                        '[%d] Error connecting to the API',
                        $statusCode
                    ),
                    $statusCode,
                    $response->getHeaders(),
                    $response->getBody()
                );
            }

            $json = json_decode($response->getBody());

            $_SESSION["authenticationRequest"] = (object)[
                'nonce' => $json->authenticationRequestId,
                'codeVerifier' => $codeVerifier,
                'lastConnectionId' => $authenticationParameters->connectionId,
                'tenantLookupIdentifier' => $authenticationParameters->tenantLookupIdentifier,
                'redirectUrl' => $redirectUrl
            ];
            header("Location: " . $json->authenticationUrl);
            exit();
        } catch (RequestException $e) {
            throw new ApiException(
                "[{$e->getCode()}] {$e->getMessage()}",
                $e->getCode(),
                $e->getResponse() ? $e->getResponse()->getHeaders() : null,
                $e->getResponse() ? $e->getResponse()->getBody()->getContents() : null
            );
        }
    }

    public function verifyToken(?string $overrideToken = null)
    {
        $token = $overrideToken ?? $this->getToken();

        if (!is_string($token) || $token === '') {
            throw new Exception("Unauthorized");
        }

        try {
            $token = (new Parser(new JoseEncoder()))->parse($token);
        } catch (\InvalidArgumentException $e) {
            throw new Exception("Unauthorized");
        }
        $keyId = $token->headers()->get('kid');
        if (!is_string($keyId)) {
            throw new Exception("Unauthorized");
        }

        $claims = $token->claims();
        $issuer = $claims->get('iss');
        if (!is_string($issuer)) {
            throw new Exception("Unauthorized");
        }
        [$expectedIssuer, $jwksPath] = $this->resolveIssuerAndJwksPath(
            $issuer,
            $claims->get('sub'),
            $claims->get('client_id')
        );

        [$algorithm, $jwk] = $this->getJwk($keyId, $jwksPath);

        $constraints = [
            new Constraint\LooseValidAt(SystemClock::fromUTC()),
            new Constraint\IssuedBy($expectedIssuer),
            new Constraint\SignedWith(self::signerFor($algorithm), $jwk)
        ];

        try {
            (new Validator())->assert($token, ...$constraints);
            return (object)$token->claims()->all();
        } catch (RequiredConstraintsViolated $e) {
            throw new Exception("Unauthorized");
        } catch (Exception $e) {
            throw new Exception("Unexpected exception verifying user token");
        }
    }

    /**
     * The issuer must either be exactly the configured Authress host, or a service client issuer for that host.
     * Service client tokens must have the sub and the client_id exactly match the clientId in the issuer, and the keys
     * are only ever fetched from that client's jwks. The clientId is everything after /v1/clients/ up until the next
     * path separator, and the jwks path is built from it, so any trailing parts of the issuer are never used and a
     * token can never steer the key lookup to a host it chose.
     *
     * @return array{0: string, 1: string} The exact issuer to bind the signature to, and the jwks path to fetch.
     */
    private function resolveIssuerAndJwksPath(string $issuer, $sub, $clientIdClaim): array
    {
        $origin = $this->authressLoginHostUrl;
        if ($issuer === $origin || $issuer === "{$origin}/") {
            return [$issuer, '/.well-known/openid-configuration/jwks'];
        }

        $serviceClientIssuerPrefix = "{$origin}/v1/clients/";
        if (!str_starts_with($issuer, $serviceClientIssuerPrefix)) {
            throw new Exception("Unauthorized");
        }
        $clientId = explode('/', substr($issuer, strlen($serviceClientIssuerPrefix)))[0];
        if ($clientId === '' || $clientId === '.' || $clientId === '..'
            || !is_string($clientIdClaim) || $clientId !== $clientIdClaim
            || !is_string($sub) || $clientId !== $sub) {
            throw new Exception("Unauthorized");
        }
        return [$issuer, "/v1/clients/" . rawurlencode($clientId) . "/.well-known/openid-configuration/jwks"];
    }

    protected function fetchJwks(string $jwksPath = '/.well-known/openid-configuration/jwks'): array
    {
        $client = new Client(['base_uri' => $this->authressLoginHostUrl, 'decode_content' => false]);

        $response = $client->request('GET', $jwksPath);
        $jwks = json_decode($response->getBody()->getContents());
        return is_object($jwks) && isset($jwks->keys) && is_array($jwks->keys) ? $jwks->keys : [];
    }

    /**
     * The algorithm always comes from the JWK, the token header never selects it. A JWK without an alg uses the Authress default for its key type.
     */
    private static function resolveAlgorithm(object $element): ?string
    {
        if (isset($element->alg) && is_string($element->alg) && $element->alg !== '') {
            return $element->alg;
        }
        $keyType = $element->kty ?? null;
        if ($keyType === 'OKP' && ($element->crv ?? null) === 'Ed25519') {
            return 'EdDSA';
        }
        if ($keyType === 'RSA') {
            return 'RS512';
        }
        // P-256 has no default, ES256 is not verified.
        if ($keyType === 'EC' && ($element->crv ?? null) === 'P-384') {
            return 'ES384';
        }
        if ($keyType === 'EC' && ($element->crv ?? null) === 'P-521') {
            return 'ES512';
        }
        return null;
    }

    /**
     * JWS ECDSA keys are an uncompressed point, so the PEM is the fixed SubjectPublicKeyInfo prefix for the curve followed by 0x04 || x || y.
     */
    private static function ecJwkToPem(string $curve, string $x, string $y): string
    {
        $prefixes = [
            'P-384' => ['3076301006072a8648ce3d020106052b81040022036200', 48],
            'P-521' => ['30819b301006072a8648ce3d020106052b8104002303818600', 66],
        ];
        [$prefix, $coordinateLength] = $prefixes[$curve];
        $xBytes = base64_decode(strtr($x, '-_', '+/'), true);
        $yBytes = base64_decode(strtr($y, '-_', '+/'), true);
        if ($xBytes === false || $yBytes === false || strlen($xBytes) !== $coordinateLength || strlen($yBytes) !== $coordinateLength) {
            throw new Exception("Unauthorized");
        }
        $der = hex2bin($prefix) . "\x04" . $xBytes . $yBytes;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function derInteger(string $unsignedBigEndian): string
    {
        $value = ltrim($unsignedBigEndian, "\x00");
        if ($value === '' || (ord($value[0]) & 0x80)) {
            $value = "\x00" . $value;
        }
        return "\x02" . self::derLength(strlen($value)) . $value;
    }

    /**
     * @return array{0: string, 1: int} The SubjectPublicKeyInfo PEM and the modulus size in bits.
     */
    private static function rsaJwkToPem(string $n, string $e): array
    {
        $modulus = base64_decode(strtr($n, '-_', '+/'), true);
        $exponent = base64_decode(strtr($e, '-_', '+/'), true);
        if ($modulus === false || $exponent === false || ltrim($modulus, "\x00") === '') {
            throw new Exception("Unauthorized");
        }
        $modulus = ltrim($modulus, "\x00");
        $modulusBits = (strlen($modulus) - 1) * 8 + strlen(decbin(ord($modulus[0])));

        $rsaPublicKey = self::derInteger($modulus) . self::derInteger($exponent);
        $rsaPublicKey = "\x30" . self::derLength(strlen($rsaPublicKey)) . $rsaPublicKey;
        $bitString = "\x03" . self::derLength(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey;
        $algorithmIdentifier = hex2bin('300d06092a864886f70d0101010500');
        $spki = $algorithmIdentifier . $bitString;
        $der = "\x30" . self::derLength(strlen($spki)) . $spki;
        return ["-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n", $modulusBits];
    }

    private static function signerFor(string $algorithm): Signer
    {
        return match ($algorithm) {
            'ES384' => new Signer\Ecdsa\Sha384(),
            'ES512' => new Signer\Ecdsa\Sha512(),
            'RS256' => new Signer\Rsa\Sha256(),
            'RS512' => new Signer\Rsa\Sha512(),
            'ML-DSA-44', 'ML-DSA-65', 'ML-DSA-87' => new MlDsaSigner($algorithm),
            default => new Signer\Eddsa(),
        };
    }

    /**
     * @return array{0: string, 1: InMemory} The resolved algorithm and the key to verify with.
     */
    private function getJwk($kid, string $jwksPath = '/.well-known/openid-configuration/jwks')
    {
        $cacheKey = $this->authressLoginHostUrl . $jwksPath . '|' . $kid;
        $entry = self::cachedEntry($cacheKey);
        if ($entry !== null && $this->now() < $entry['fetchedAt'] + ($entry['jwk'] !== null ? self::FOUND_KEY_LIFETIME_SECONDS : self::KEY_NOT_FOUND_LIFETIME_SECONDS)) {
            return self::keyOfEntry($entry);
        }

        try {
            $element = $this->findJwkElement($kid, $jwksPath);
        } catch (\Throwable $error) {
            // Authress cannot be reached, so the last answer is used, whether that was a key or empty.
            if ($entry !== null) {
                return self::keyOfEntry($entry);
            }
            throw $error;
        }

        $jwk = $element === null ? null : self::verificationKeyOf($element);
        $this->storeEntry($cacheKey, $jwk);
        return self::keyOfEntry(['jwk' => $jwk]);
    }

    /**
     * Seconds since the epoch, replaceable so that the lifetime of a cached key can be tested.
     */
    protected function now(): int
    {
        return time();
    }

    /**
     * @return object|null The JWK with the key id, null when Authress does not have it.
     */
    private function findJwkElement($kid, string $jwksPath = '/.well-known/openid-configuration/jwks'): ?object
    {
        try {
            $keys = $this->fetchJwks($jwksPath);
        } catch (RequestException $error) {
            // A deleted account has no JWKS, which is the same answer as a key that does not exist.
            if ($error->getResponse()?->getStatusCode() === 404) {
                return null;
            }
            throw $error;
        }

        // Authress adds new key types to the JWKS over time, so only the entry matching the kid is ever interpreted.
        foreach ($keys as $candidate) {
            if (is_object($candidate) && isset($candidate->kid) && is_string($candidate->kid) && $candidate->kid === $kid) {
                return $candidate;
            }
        }
        return null;
    }

    private static function isEntry($entry): bool
    {
        return is_array($entry) && isset($entry['fetchedAt']) && array_key_exists('jwk', $entry);
    }

    /**
     * Keys cached by older SDK versions have no fetch time, so they are never trusted.
     */
    private static function cachedEntry(string $cacheKey): ?array
    {
        foreach ([self::$jwkCache[$cacheKey] ?? null, $_SESSION['authress_jwk'][$cacheKey] ?? null] as $entry) {
            if (self::isEntry($entry)) {
                return $entry;
            }
        }
        return null;
    }

    private static function keyOfEntry(array $entry): array
    {
        if ($entry['jwk'] === null) {
            throw new Exception("Unauthorized");
        }
        return $entry['jwk'];
    }

    /**
     * Keeps the answer in memory and in the session, so that the next request of the same user does not fetch it again.
     * At most 1000 keys and 1000 empty answers are kept, the ones fetched longest ago are removed first.
     */
    private function storeEntry(string $cacheKey, ?array $jwk): void
    {
        $entry = ['jwk' => $jwk, 'fetchedAt' => $this->now()];
        self::$jwkCache = self::withEntry(self::$jwkCache, $cacheKey, $entry);
        $_SESSION['authress_jwk'] = self::withEntry($_SESSION['authress_jwk'] ?? [], $cacheKey, $entry);
    }

    private static function withEntry(array $entries, string $cacheKey, array $entry): array
    {
        // Older SDK versions stored the key itself under the key id, those are dropped as soon as the session is written.
        $entries = array_filter($entries, [self::class, 'isEntry']);
        unset($entries[$cacheKey]);
        $entries[$cacheKey] = $entry;
        $isFound = $entry['jwk'] !== null;
        $sameKind = array_keys(array_filter($entries, static fn ($other) => ($other['jwk'] !== null) === $isFound));
        foreach (array_slice($sameKind, 0, max(0, count($sameKind) - self::MAXIMUM_ENTRIES_PER_KIND)) as $oldest) {
            unset($entries[$oldest]);
        }
        return $entries;
    }

    private static function verificationKeyOf(object $element): array
    {

        $keyType = isset($element->kty) && is_string($element->kty) ? $element->kty : null;
        $curve = isset($element->crv) && is_string($element->crv) ? $element->crv : null;
        $algorithm = self::resolveAlgorithm($element);
        $hasX = isset($element->x) && is_string($element->x) && $element->x !== '';

        // Older SDK versions only read alg and x, so an EdDSA key without kty must keep verifying.
        if ($algorithm === 'EdDSA' && ($keyType === null || $keyType === 'OKP') && ($curve === null || $curve === 'Ed25519')) {
            if (!$hasX) {
                throw new Exception("Unauthorized");
            }
            $jwk = ['EdDSA', InMemory::plainText(base64_decode(strtr($element->x, '-_', '+/')), true)];
        } elseif (($algorithm === 'ES384' && $keyType === 'EC' && $curve === 'P-384') || ($algorithm === 'ES512' && $keyType === 'EC' && $curve === 'P-521')) {
            if (!$hasX || !isset($element->y) || !is_string($element->y)) {
                throw new Exception("Unauthorized");
            }
            $jwk = [$algorithm, InMemory::plainText(self::ecJwkToPem($curve, $element->x, $element->y))];
        } elseif (($algorithm === 'RS256' || $algorithm === 'RS512') && $keyType === 'RSA') {
            if (!isset($element->n, $element->e) || !is_string($element->n) || !is_string($element->e)) {
                throw new Exception("Unauthorized");
            }
            [$pem, $modulusBits] = self::rsaJwkToPem($element->n, $element->e);
            if ($modulusBits < self::MINIMUM_RSA_MODULUS_BITS || $modulusBits > self::MAXIMUM_RSA_MODULUS_BITS) {
                $range = self::MINIMUM_RSA_MODULUS_BITS . ' to ' . self::MAXIMUM_RSA_MODULUS_BITS;
                throw new Exception("Unauthorized", 0, new \RangeException("RSA key size $modulusBits bits is outside $range"));
            }
            $jwk = [$algorithm, InMemory::plainText($pem)];
        } elseif (isset(self::ML_DSA_SPKI_PREFIX[$algorithm ?? '']) && $keyType === 'AKP') {
            $publicKey = isset($element->pub) && is_string($element->pub) ? base64_decode(strtr($element->pub, '-_', '+/'), true) : false;
            if ($publicKey === false || strlen($publicKey) !== self::ML_DSA_PUBLIC_KEY_LENGTH[$algorithm]) {
                throw new Exception("Unauthorized");
            }
            $der = hex2bin(self::ML_DSA_SPKI_PREFIX[$algorithm]) . $publicKey;
            $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
            // The key is well formed for its parameter set, so OpenSSL refusing it means this OpenSSL has no ML-DSA
            if (openssl_pkey_get_public($pem) === false) {
                throw new PQC_Algorithm_Not_Supported_Error($algorithm, $keyType);
            }
            $jwk = [$algorithm, InMemory::plainText($pem)];
        } else {
            throw new UnsupportedAlgorithmException($algorithm, $keyType);
        }

        return $jwk;
    }
}
