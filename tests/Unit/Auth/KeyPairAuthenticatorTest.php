<?php

declare(strict_types=1);

use LaravelGtm\SnowflakeSdk\Auth\KeyPairAuthenticator;
use LaravelGtm\SnowflakeSdk\Exceptions\AuthenticationException;
use LaravelGtm\SnowflakeSdk\Requests\ExecuteStatementRequest;
use LaravelGtm\SnowflakeSdk\SnowflakeConnector;
use Saloon\Http\Auth\TokenAuthenticator;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

/**
 * Fingerprint of the fixture's public key, from
 * `openssl pkey -in test_rsa_key.p8 -pubout -outform DER | openssl dgst -sha256 -binary | base64`.
 */
const FIXTURE_FINGERPRINT = 'R+4QaJbRs4S0IZiIKNtNyTz+hJSa+X18OTmMln7bL6M=';

function fixtureKey(): string
{
    return (string) file_get_contents(__DIR__.'/../../Fixtures/test_rsa_key.p8');
}

/**
 * @return array{header: array<string, mixed>, claims: array<string, mixed>}
 */
function verifiedJwt(string $jwt): array
{
    [$header, $claims, $signature] = explode('.', $jwt);
    $decode = fn (string $part): string => (string) base64_decode(strtr($part, '-_', '+/'));

    $privateKey = openssl_pkey_get_private(fixtureKey());
    assert($privateKey !== false);
    $publicKey = (string) (openssl_pkey_get_details($privateKey)['key'] ?? '');
    expect(openssl_verify("{$header}.{$claims}", $decode($signature), $publicKey, OPENSSL_ALGO_SHA256))->toBe(1);

    return [
        'header' => json_decode($decode($header), true),
        'claims' => json_decode($decode($claims), true),
    ];
}

describe('KeyPairAuthenticator', function () {
    it('signs the claims Snowflake expects', function () {
        $jwt = verifiedJwt((new KeyPairAuthenticator('laravel-rpb57418', 'drew_user', fixtureKey()))->token());

        expect($jwt['header'])->toBe(['alg' => 'RS256', 'typ' => 'JWT']);
        expect($jwt['claims']['iss'])->toBe('LARAVEL-RPB57418.DREW_USER.SHA256:'.FIXTURE_FINGERPRINT);
        expect($jwt['claims']['sub'])->toBe('LARAVEL-RPB57418.DREW_USER');
        expect($jwt['claims']['exp'] - $jwt['claims']['iat'])->toBeLessThanOrEqual(3600);
    });

    it('drops the region from a legacy account locator', function () {
        $jwt = verifiedJwt((new KeyPairAuthenticator('xy12345.us-east-1', 'u', fixtureKey()))->token());

        expect($jwt['claims']['sub'])->toBe('XY12345.U');
    });

    it('accepts the key as a one-line base64 body or with escaped newlines', function () {
        $body = (string) preg_replace('/-----[^-]+-----|\s+/', '', fixtureKey());
        $escaped = str_replace("\n", '\n', fixtureKey());

        foreach ([$body, $escaped] as $key) {
            $jwt = verifiedJwt((new KeyPairAuthenticator('acct', 'u', $key))->token());

            expect($jwt['claims']['iss'])->toEndWith(FIXTURE_FINGERPRINT);
        }
    });

    it('loads an encrypted key with its passphrase', function () {
        $privateKey = openssl_pkey_get_private(fixtureKey());
        assert($privateKey !== false);
        openssl_pkey_export($privateKey, $encrypted, 'secret');

        $jwt = verifiedJwt((new KeyPairAuthenticator('acct', 'u', $encrypted, 'secret'))->token());

        expect($jwt['claims']['iss'])->toEndWith(FIXTURE_FINGERPRINT);
    });

    it('reuses a token until it nears expiry', function () {
        $authenticator = new KeyPairAuthenticator('acct', 'u', fixtureKey());
        $cache = function (string $token, int $expiresIn) use ($authenticator): void {
            (new ReflectionProperty($authenticator, 'token'))->setValue($authenticator, $token);
            (new ReflectionProperty($authenticator, 'expiresAt'))->setValue($authenticator, time() + $expiresIn);
        };

        $cache('cached-token', 301);
        expect($authenticator->token())->toBe('cached-token');

        $cache('cached-token', 299);
        expect(verifiedJwt($authenticator->token())['claims']['sub'])->toBe('ACCT.U');
    });

    it('throws a clear error for an unreadable key', function () {
        expect(fn () => (new KeyPairAuthenticator('acct', 'u', 'not-a-key'))->token())
            ->toThrow(AuthenticationException::class, 'Failed to load the Snowflake private key');
    });
});

describe('SnowflakeConnector::fromConfig', function () {
    it('sends a key-pair JWT when user and private key are set', function () {
        $connector = SnowflakeConnector::fromConfig([
            'account' => 'laravel-rpb57418',
            'user' => 'drew_user',
            'private_key' => fixtureKey(),
            'bearer_token' => 'ignored-when-key-pair-is-set',
        ]);
        /** @var array<string, string> $sent */
        $sent = [];
        $connector->withMockClient(new MockClient([
            ExecuteStatementRequest::class => function (PendingRequest $request) use (&$sent): MockResponse {
                $sent = $request->headers()->all();

                return MockResponse::make(['statementHandle' => 'h', 'data' => [], 'resultSetMetaData' => ['numRows' => 0, 'rowType' => []]]);
            },
        ]));

        $connector->send(new ExecuteStatementRequest('SELECT 1', [], 'request-id'));

        expect($sent['X-Snowflake-Authorization-Token-Type'])->toBe('KEYPAIR_JWT');
        expect(verifiedJwt(substr($sent['Authorization'], 7))['claims']['sub'])->toBe('LARAVEL-RPB57418.DREW_USER');
    });

    it('falls back to the bearer token without a user', function () {
        $connector = SnowflakeConnector::fromConfig([
            'account' => 'acct',
            'private_key' => fixtureKey(),
            'bearer_token' => 'pat-token',
        ]);

        $auth = $connector->getAuthenticator();

        assert($auth instanceof TokenAuthenticator);
        expect($auth->token)->toBe('pat-token');
    });
});
