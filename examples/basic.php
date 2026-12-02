<?php

declare(strict_types=1);

/**
 * Smoke example — set VEILIO_API_KEY (and optional VEILIO_BASE_URL).
 *
 *   composer require veilio/sdk:@dev --working-dir=/tmp/veilio-php-test \
 *     --repository='{"type":"path","url":"/absolute/path/to/packages/veilio-sdk-php"}'
 *   php examples/basic.php
 */

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Run composer dump-autoload in packages/veilio-sdk-php (or path-require the package).\n");
    exit(1);
}
require $autoload;

use Veilio\Sdk\Exception\VeilioException;
use Veilio\Sdk\VeilioClient;

$apiKey = getenv('VEILIO_API_KEY') ?: '';
if ($apiKey === '') {
    fwrite(STDERR, "VEILIO_API_KEY is required\n");
    exit(1);
}

$client = new VeilioClient(
    apiKey: $apiKey,
    baseUrl: getenv('VEILIO_BASE_URL') ?: 'https://app.veilio.fr/api',
);

try {
    $tokenized = $client->tokenize(
        data: 'sdk-php-test@example.com',
        type: 'email',
        retention: ['ttlDays' => 1],
    );
    echo "token=" . $tokenized['token'] . PHP_EOL;

    $clear = $client->detokenize(
        token: $tokenized['token'],
        reason: 'PHP SDK smoke test',
        username: 'sdk-php-example',
    );
    echo "data=" . $clear['data'] . PHP_EOL;

    $shredded = $client->shredToken(
        token: $tokenized['token'],
        reason: 'PHP SDK smoke cleanup',
    );
    echo "shreddedAt=" . $shredded['shreddedAt'] . PHP_EOL;
} catch (VeilioException $e) {
    fwrite(STDERR, $e->getErrorCode() . ' ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
