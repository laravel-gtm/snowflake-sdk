# Snowflake SDK for Laravel

[![Tests](https://github.com/laravel-gtm/snowflake-sdk/actions/workflows/tests.yml/badge.svg)](https://github.com/laravel-gtm/snowflake-sdk/actions/workflows/tests.yml)
[![PHP Version](https://img.shields.io/packagist/php-v/laravel-gtm/snowflake-sdk.svg?style=flat-square)](https://packagist.org/packages/laravel-gtm/snowflake-sdk)
[![License](https://img.shields.io/packagist/l/laravel-gtm/snowflake-sdk.svg?style=flat-square)](https://packagist.org/packages/laravel-gtm/snowflake-sdk)

A Laravel database driver for Snowflake using the REST SQL API and [Saloon](https://docs.saloon.dev). No PHP extensions or ODBC drivers required.

## Features

- Pure PHP implementation using Snowflake's REST API via Saloon v4
- Full Eloquent support with models and relationships
- Laravel Query Builder with Snowflake-specific SQL
- Migrations with Snowflake-specific column types
- ULID primary keys optimized for Snowflake clustering
- Native support for VARIANT, OBJECT, and ARRAY types
- Large result set streaming via partitions
- Key-pair (JWT) or bearer token authentication

## Requirements

- PHP 8.4+
- Laravel 11.0+, 12.0+, or 13.0+
- Snowflake account with REST API access

## Installation

```bash
composer require laravel-gtm/snowflake-sdk
```

The package will auto-register its service provider.

## Configuration

### 1. Publish the config file

```bash
php artisan vendor:publish --tag=snowflake-sdk-config
```

This creates `config/snowflake-sdk.php` with all available options.

### 2. Environment Variables

```env
SNOWFLAKE_ACCOUNT=your-account-identifier
SNOWFLAKE_USER=YOUR_SERVICE_USER
SNOWFLAKE_PRIVATE_KEY=your-private-key
SNOWFLAKE_WAREHOUSE=COMPUTE_WH
SNOWFLAKE_DATABASE=MY_DATABASE
SNOWFLAKE_SCHEMA=PUBLIC
SNOWFLAKE_ROLE=SYSADMIN
```

### Authentication

When both `SNOWFLAKE_USER` and `SNOWFLAKE_PRIVATE_KEY` are set, the SDK uses [key-pair authentication](https://docs.snowflake.com/en/user-guide/key-pair-auth). It signs a JWT with the private key, reuses it for up to an hour, and signs a new one five minutes before it expires.

`SNOWFLAKE_PRIVATE_KEY` accepts a PKCS#8 PEM key, the same PEM with `\n` in place of line breaks, or the key's base64 body on one line. For an encrypted key, also set `SNOWFLAKE_PRIVATE_KEY_PASSPHRASE`.

```bash
openssl genrsa 2048 | openssl pkcs8 -topk8 -inform PEM -out rsa_key.p8 -nocrypt
openssl rsa -in rsa_key.p8 -pubout -out rsa_key.pub
```

Register the public key on the user with `ALTER USER YOUR_SERVICE_USER SET RSA_PUBLIC_KEY='MIIBIj...'`. Use `RSA_PUBLIC_KEY_2` to rotate without downtime.

Without a user and private key, the SDK sends `SNOWFLAKE_BEARER_TOKEN`, such as a programmatic access token, as a bearer token.

### 3. Database Configuration

Add the Snowflake connection to `config/database.php`:

```php
'connections' => [
    'snowflake' => [
        'driver' => 'snowflake',
        'account' => env('SNOWFLAKE_ACCOUNT'),
        'user' => env('SNOWFLAKE_USER'),
        'private_key' => env('SNOWFLAKE_PRIVATE_KEY'),
        'warehouse' => env('SNOWFLAKE_WAREHOUSE'),
        'database' => env('SNOWFLAKE_DATABASE'),
        'schema' => env('SNOWFLAKE_SCHEMA', 'PUBLIC'),
        'role' => env('SNOWFLAKE_ROLE'),
    ],
],
```

## Usage

### Standalone SDK Usage

You can use the SDK directly without the database driver:

```php
use LaravelGtm\SnowflakeSdk\SnowflakeSdk;

// Via the container
$sdk = app(SnowflakeSdk::class);

// Or create standalone
$sdk = SnowflakeSdk::make([
    'account' => 'your-account',
    'user' => 'YOUR_SERVICE_USER',
    'private_key' => file_get_contents('rsa_key.p8'),
]);

$result = $sdk->execute('SELECT * FROM my_table LIMIT 10');
```

### Timeouts

Set `SNOWFLAKE_TIMEOUT` to the maximum number of seconds a statement may run. The SDK sends this timeout to Snowflake and applies the same deadline while polling asynchronous statements. When the deadline is reached, the SDK requests cancellation and throws a `SnowflakeException`.

Override the configured timeout for one call with the context argument:

```php
$result = $sdk->execute(
    'SELECT * FROM large_table WHERE account_id = ?',
    [$accountId],
    ['timeout' => 15],
);
```

A timeout of `0`, which is the default, disables the per-statement deadline.

### Associative rows

Use `fetchAssoc()` when array rows are more convenient than the objects returned by `fetchAll()`. Keys are lowercase by default because Snowflake uppercases unquoted identifiers:

```php
$rows = $result->fetchAssoc();

echo $rows[0]['account_id'];
```

Pass `false` to preserve Snowflake's original column names, or stream associative rows from the result set:

```php
$rows = $result->fetchAssoc(lowercaseKeys: false);

foreach ($result->getResultSet()->assocRows() as $row) {
    // $row['account_id']
}
```

### Eloquent Models

Add the `UsesSnowflake` trait to any model that connects to Snowflake:

```php
use Illuminate\Database\Eloquent\Model;
use LaravelGtm\SnowflakeSdk\Eloquent\Concerns\UsesSnowflake;

class User extends Model
{
    use UsesSnowflake;

    protected $connection = 'snowflake';
    protected $table = 'users';
}
```

The trait automatically generates ULID primary keys and handles Snowflake timestamp formats.

### Query Builder

```php
$users = DB::connection('snowflake')->table('users')->get();

DB::connection('snowflake')->table('users')->insert([
    'id' => Str::ulid()->toLower(),
    'name' => 'John Doe',
    'email' => 'john@example.com',
]);

DB::connection('snowflake')
    ->table('events')
    ->where('payload->type', 'purchase')
    ->get();
```

### Migrations

```php
use Illuminate\Database\Migrations\Migration;
use LaravelGtm\SnowflakeSdk\Schema\SnowflakeBlueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'snowflake';

    public function up(): void
    {
        Schema::connection('snowflake')->create('users', function (SnowflakeBlueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->variant('preferences');
            $table->timestamps();
            $table->clusterBy(['created_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::connection('snowflake')->dropIfExists('users');
    }
};
```

### Snowflake Column Types

| Method | Snowflake Type |
|--------|---------------|
| `id()` | `CHAR(26)` |
| `variant()` | `VARIANT` |
| `object()` | `OBJECT` |
| `array()` | `ARRAY` |
| `geography()` | `GEOGRAPHY` |
| `geometry()` | `GEOMETRY` |
| `timestampNtz()` | `TIMESTAMP_NTZ` |
| `timestampLtz()` | `TIMESTAMP_LTZ` |
| `timestampTz()` | `TIMESTAMP_TZ` |
| `number()` | `NUMBER(p,s)` |
| `identity()` | `INTEGER IDENTITY` |

### Custom Casts

```php
use LaravelGtm\SnowflakeSdk\Casts\VariantCast;
use LaravelGtm\SnowflakeSdk\Casts\SnowflakeTimestamp;

class Event extends Model
{
    use UsesSnowflake;

    protected $connection = 'snowflake';

    protected $casts = [
        'payload' => VariantCast::class,
        'occurred_at' => SnowflakeTimestamp::class,
    ];
}
```

### Warehouse & Role Switching

```php
$connection = DB::connection('snowflake');

$connection->useWarehouse('ANALYTICS_WH');
$connection->useRole('ANALYST');
$connection->useSchema('STAGING');
```

### Transactions

```php
DB::connection('snowflake')->transaction(function ($db) {
    $db->table('accounts')->where('id', 1)->decrement('balance', 100);
    $db->table('accounts')->where('id', 2)->increment('balance', 100);
});
```

### Cursors

```php
foreach (DB::connection('snowflake')->table('events')->cursor() as $event) {
    // Process one row at a time
}
```

## Development

```bash
composer test        # Run tests (Pest)
composer analyse     # Run static analysis (PHPStan level 8)
composer lint        # Check code style (Pint)
composer format      # Fix code style (Pint)
```

## Limitations

- No savepoints (Snowflake limitation)
- No row locking (Snowflake is append-only)
- No traditional indexes (use clustering keys instead)

## License

MIT License. See [LICENSE](LICENSE) for details.
