<?php

declare(strict_types=1);

namespace LaravelGtm\SnowflakeSdk;

use Closure;
use Illuminate\Support\Str;
use LaravelGtm\SnowflakeSdk\Exceptions\AuthenticationException;
use LaravelGtm\SnowflakeSdk\Exceptions\QueryException;
use LaravelGtm\SnowflakeSdk\Exceptions\SnowflakeException;
use LaravelGtm\SnowflakeSdk\Requests\CancelStatementRequest;
use LaravelGtm\SnowflakeSdk\Requests\ExecuteStatementRequest;
use LaravelGtm\SnowflakeSdk\Requests\GetStatementPartitionRequest;
use LaravelGtm\SnowflakeSdk\Requests\GetStatementStatusRequest;
use LaravelGtm\SnowflakeSdk\Responses\SnowflakeResult;
use LaravelGtm\SnowflakeSdk\Support\TypeConverter;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Response;

class SnowflakeSdk
{
    /** @var array<string, mixed> */
    private readonly array $config;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly SnowflakeConnector $connector,
        private readonly TypeConverter $typeConverter,
        array $config = [],
    ) {
        $this->config = $config;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function make(array $config): self
    {
        if (($config['account'] ?? '') === '') {
            throw new SnowflakeException('Snowflake account is required');
        }

        $hasKeyPair = ($config['user'] ?? '') !== '' && ($config['private_key'] ?? '') !== '';

        if (! $hasKeyPair && ($config['bearer_token'] ?? '') === '') {
            throw new SnowflakeException('Snowflake credentials are required: set user and private_key, or bearer_token');
        }

        return new self(SnowflakeConnector::fromConfig($config), new TypeConverter, $config);
    }

    /**
     * @param  array<int, mixed>  $bindings
     * @param  array<string, mixed>  $context
     */
    public function execute(string $sql, array $bindings = [], array $context = []): SnowflakeResult
    {
        $requestId = (string) Str::uuid();
        $interpolatedSql = $this->interpolateBindings($sql, $bindings);

        $mergedContext = [
            'database' => $context['database'] ?? $this->config['database'] ?? '',
            'schema' => $context['schema'] ?? $this->config['schema'] ?? 'PUBLIC',
            'warehouse' => $context['warehouse'] ?? $this->config['warehouse'] ?? '',
            'role' => $context['role'] ?? $this->config['role'] ?? null,
        ];

        $timeout = max(0, (int) ($context['timeout'] ?? $this->config['timeout'] ?? 0));
        $deadline = $timeout > 0 ? $this->currentTime() + $timeout : null;

        $request = new ExecuteStatementRequest($interpolatedSql, $mergedContext, $requestId, $timeout);

        try {
            $response = $this->connector->send($request);
        } catch (FatalRequestException $e) {
            throw new SnowflakeException('Failed to connect to Snowflake: '.$e->getMessage(), 0, $e);
        }

        return $this->handleResponse($response, $sql, $bindings, $timeout, $deadline);
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    private function handleResponse(
        Response $response,
        string $sql,
        array $bindings,
        int $timeout,
        ?float $deadline,
    ): SnowflakeResult {
        /** @var array<string, mixed> $data */
        $data = $response->json() ?? [];

        if ($response->status() === 401 || $response->status() === 403) {
            throw AuthenticationException::invalidCredentials((string) ($data['message'] ?? 'Authentication failed'));
        }

        if ($response->status() === 422) {
            throw QueryException::fromApiResponse($data, $sql, $bindings);
        }

        if (! $response->successful() && $response->status() !== 202) {
            throw new SnowflakeException(
                (string) ($data['message'] ?? 'Request failed with status '.$response->status()),
                $response->status(),
            );
        }

        if ($response->status() === 202) {
            $handle = (string) ($data['statementHandle'] ?? '');

            return $this->pollForCompletion($handle, $sql, $bindings, $timeout, $deadline);
        }

        return new SnowflakeResult($data, $this->createPartitionFetcher());
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    private function pollForCompletion(
        string $statementHandle,
        string $sql,
        array $bindings,
        int $timeout,
        ?float $deadline,
    ): SnowflakeResult {
        $interval = max(0, (int) ($this->config['async_polling_interval'] ?? 500));

        while (true) {
            $this->throwIfDeadlineExceeded($statementHandle, $timeout, $deadline);

            $sleepMilliseconds = $interval;
            if ($deadline !== null) {
                $remainingMilliseconds = (int) ceil(($deadline - $this->currentTime()) * 1000);
                $sleepMilliseconds = min($sleepMilliseconds, max(0, $remainingMilliseconds));
            }

            $this->sleep($sleepMilliseconds);
            $this->throwIfDeadlineExceeded($statementHandle, $timeout, $deadline);

            $request = new GetStatementStatusRequest($statementHandle);

            try {
                $response = $this->connector->send($request);
            } catch (FatalRequestException $e) {
                throw new SnowflakeException('Failed to poll Snowflake: '.$e->getMessage(), 0, $e);
            }

            $this->throwIfDeadlineExceeded($statementHandle, $timeout, $deadline);

            /** @var array<string, mixed> $data */
            $data = $response->json() ?? [];

            if ($response->status() === 422) {
                throw QueryException::fromApiResponse($data, $sql, $bindings);
            }

            if (! $response->successful() && $response->status() !== 202) {
                throw new SnowflakeException(
                    (string) ($data['message'] ?? 'Request failed with status '.$response->status()),
                    $response->status(),
                );
            }

            if ($this->isQueryComplete($data)) {
                return new SnowflakeResult($data, $this->createPartitionFetcher());
            }
        }
    }

    private function throwIfDeadlineExceeded(string $statementHandle, int $timeout, ?float $deadline): void
    {
        if ($deadline === null || $this->currentTime() < $deadline) {
            return;
        }

        $this->cancelStatement($statementHandle);

        $unit = $timeout === 1 ? 'second' : 'seconds';

        throw new SnowflakeException("Query timed out after {$timeout} {$unit}");
    }

    /**
     * @return array<int, mixed>
     */
    public function fetchPartition(string $statementHandle, int $partitionIndex): array
    {
        $request = new GetStatementPartitionRequest($statementHandle, $partitionIndex);

        try {
            $response = $this->connector->send($request);
        } catch (FatalRequestException $e) {
            throw new SnowflakeException('Failed to fetch partition: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            throw new SnowflakeException("Failed to fetch partition {$partitionIndex}: {$response->status()}");
        }

        /** @var array<int, mixed> */
        return $response->json('data') ?? [];
    }

    public function cancelStatement(string $statementHandle): bool
    {
        try {
            $response = $this->connector->send(
                new CancelStatementRequest($statementHandle)
            );

            return $response->successful();
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * @param  array<int, mixed>  $bindings
     */
    private function interpolateBindings(string $sql, array $bindings): string
    {
        if ($bindings === []) {
            return $sql;
        }

        $index = 0;

        return (string) preg_replace_callback('/\?/', function () use ($bindings, &$index) {
            /** @var int $index */
            $value = $bindings[$index++] ?? null;

            return $this->typeConverter->toSqlLiteral($value);
        }, $sql);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function isQueryComplete(array $data): bool
    {
        if (isset($data['data'])) {
            return true;
        }

        $code = $data['code'] ?? null;

        return $code === '090001' || $code === 'success';
    }

    private function createPartitionFetcher(): Closure
    {
        return fn (string $handle, int $partition): array => $this->fetchPartition($handle, $partition);
    }

    protected function currentTime(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    protected function sleep(int $milliseconds): void
    {
        usleep($milliseconds * 1000);
    }

    public function getConnector(): SnowflakeConnector
    {
        return $this->connector;
    }
}
