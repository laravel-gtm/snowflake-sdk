<?php

declare(strict_types=1);

namespace LaravelGtm\SnowflakeSdk\Auth;

use LaravelGtm\SnowflakeSdk\Exceptions\AuthenticationException;
use OpenSSLAsymmetricKey;
use Saloon\Contracts\Authenticator;
use Saloon\Http\PendingRequest;

/**
 * Signs Snowflake key-pair JWTs (RS256) and sends them as bearer tokens.
 *
 * Snowflake rejects a JWT that lives longer than an hour, so a token is reused
 * until five minutes before it expires, then signed again. Long-running workers
 * that keep one connector therefore never send an expired token.
 */
class KeyPairAuthenticator implements Authenticator
{
    private const int LIFETIME_SECONDS = 3540;

    private const int REFRESH_BUFFER_SECONDS = 300;

    private ?string $token = null;

    private int $expiresAt = 0;

    public function __construct(
        private readonly string $account,
        private readonly string $user,
        private readonly string $privateKey,
        private readonly ?string $passphrase = null,
    ) {}

    public function set(PendingRequest $pendingRequest): void
    {
        $pendingRequest->headers()->add('Authorization', 'Bearer '.$this->token());
        $pendingRequest->headers()->add('X-Snowflake-Authorization-Token-Type', 'KEYPAIR_JWT');
    }

    public function token(): string
    {
        $now = time();

        if ($this->token === null || $now >= $this->expiresAt - self::REFRESH_BUFFER_SECONDS) {
            $this->expiresAt = $now + self::LIFETIME_SECONDS;
            $this->token = $this->sign($now, $this->expiresAt);
        }

        return $this->token;
    }

    private function sign(int $issuedAt, int $expiresAt): string
    {
        $key = $this->loadPrivateKey();

        // Snowflake identifies the account without its region or cloud suffix,
        // so "xy12345.us-east-1" signs as "XY12345" and "org-account" as-is.
        $account = strtoupper(explode('.', $this->account)[0]);
        $subject = $account.'.'.strtoupper($this->user);

        $segments = [
            self::base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            self::base64Url((string) json_encode([
                'iss' => $subject.'.SHA256:'.$this->publicKeyFingerprint($key),
                'sub' => $subject,
                'iat' => $issuedAt,
                'exp' => $expiresAt,
            ])),
        ];

        if (! openssl_sign(implode('.', $segments), $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new AuthenticationException('Failed to sign the Snowflake key-pair JWT: '.openssl_error_string());
        }

        $segments[] = self::base64Url($signature);

        return implode('.', $segments);
    }

    /**
     * Accepts a PEM key, a PEM key with literal "\n" escapes (common in env
     * files), or the bare base64 body of a PKCS#8 key on one line.
     */
    private function loadPrivateKey(): OpenSSLAsymmetricKey
    {
        $pem = trim(str_replace('\n', "\n", $this->privateKey));

        if (! str_starts_with($pem, '-----BEGIN')) {
            $label = $this->passphrase === null ? 'PRIVATE KEY' : 'ENCRYPTED PRIVATE KEY';
            $pem = "-----BEGIN {$label}-----\n".chunk_split($pem, 64, "\n")."-----END {$label}-----";
        }

        $key = openssl_pkey_get_private($pem, $this->passphrase);

        if ($key === false) {
            throw new AuthenticationException('Failed to load the Snowflake private key: '.openssl_error_string());
        }

        return $key;
    }

    /**
     * SHA-256 of the DER public key, base64 encoded: the value Snowflake shows
     * as RSA_PUBLIC_KEY_FP on the user.
     */
    private function publicKeyFingerprint(OpenSSLAsymmetricKey $key): string
    {
        $details = openssl_pkey_get_details($key);

        if ($details === false) {
            throw new AuthenticationException('Failed to read the public key from the Snowflake private key');
        }

        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $details['key']));

        return base64_encode(hash('sha256', $der, true));
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
