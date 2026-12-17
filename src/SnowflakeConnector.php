<?php

declare(strict_types=1);

namespace LaravelGtm\SnowflakeSdk;

use LaravelGtm\SnowflakeSdk\Auth\KeyPairAuthenticator;
use Saloon\Contracts\Authenticator;
use Saloon\Http\Auth\TokenAuthenticator;
use Saloon\Http\Connector;
use Saloon\Traits\Plugins\HasTimeout;

class SnowflakeConnector extends Connector
{
    use HasTimeout;

    protected int $connectTimeout = 10;

    protected int $requestTimeout = 0;

    public function __construct(
        private readonly string $account,
        Authenticator $authenticator,
        int $timeout = 0,
    ) {
        $this->authenticate($authenticator);
        $this->requestTimeout = $timeout;
    }

    /**
     * Key-pair auth when `user` and `private_key` are set, else `bearer_token`.
     * Missing credentials are not checked here; Snowflake rejects the request.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $account = (string) ($config['account'] ?? '');
        $user = (string) ($config['user'] ?? '');
        $privateKey = (string) ($config['private_key'] ?? '');
        $passphrase = (string) ($config['private_key_passphrase'] ?? '');

        $authenticator = $user !== '' && $privateKey !== ''
            ? new KeyPairAuthenticator($account, $user, $privateKey, $passphrase !== '' ? $passphrase : null)
            : new TokenAuthenticator((string) ($config['bearer_token'] ?? ''));

        return new self($account, $authenticator, (int) ($config['timeout'] ?? 0));
    }

    public function resolveBaseUrl(): string
    {
        return 'https://'.rtrim($this->account, '/').'.snowflakecomputing.com';
    }

    /**
     * @return array<string, string>
     */
    protected function defaultHeaders(): array
    {
        return [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'User-Agent' => 'LaravelGtm-SnowflakeSdk/1.0',
        ];
    }
}
