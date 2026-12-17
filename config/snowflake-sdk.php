<?php

declare(strict_types=1);

return [
    'account' => env('SNOWFLAKE_ACCOUNT'),
    'warehouse' => env('SNOWFLAKE_WAREHOUSE'),
    'database' => env('SNOWFLAKE_DATABASE'),
    'schema' => env('SNOWFLAKE_SCHEMA', 'PUBLIC'),
    'role' => env('SNOWFLAKE_ROLE'),

    // Maximum seconds per statement for Snowflake and async polling. Set to 0 for no deadline.
    'timeout' => (int) env('SNOWFLAKE_TIMEOUT', 0),
    'async_polling_interval' => (int) env('SNOWFLAKE_POLLING_INTERVAL', 500),

    // Key-pair auth is used when both SNOWFLAKE_USER and SNOWFLAKE_PRIVATE_KEY are set.
    // SNOWFLAKE_PRIVATE_KEY takes a PEM key or the base64 body of a PKCS#8 key on one line.
    'user' => env('SNOWFLAKE_USER'),
    'private_key' => env('SNOWFLAKE_PRIVATE_KEY'),
    'private_key_passphrase' => env('SNOWFLAKE_PRIVATE_KEY_PASSPHRASE'),

    // Otherwise a programmatic access token (or other bearer token) is sent as-is.
    'bearer_token' => env('SNOWFLAKE_BEARER_TOKEN'),
];
