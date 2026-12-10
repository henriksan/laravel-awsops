<?php

declare(strict_types=1);

use LaravelAwsOps\Secrets\SensitiveKeys;

it('treats keys that look secret as sensitive', function (string $key): void {
    expect(shippedSensitiveKeys()->isSensitiveKey($key))->toBeTrue()
        ->and(shippedSensitiveKeys()->isSensitive($key, 'anything'))->toBeTrue();
})->with([
    'APP_KEY', 'STRIPE_SECRET', 'CLIENT_SECRET', 'DB_PASSWORD', 'MAIL_PASSWORD', 'REDIS_PASSWORD', 'GITHUB_TOKEN',
    'SLACK_BOT_TOKEN', 'MAILGUN_API_KEY', 'OPENAI_API_KEY', 'PUSHER_APP_KEY', 'PUSHER_APP_SECRET',
    'AWS_SECRET_ACCESS_KEY', 'JWT_PRIVATE_KEY', 'GOOGLE_CREDENTIALS', 'BASIC_AUTH', 'OAUTH_CLIENT', 'HASH_SALT',
    'WEBHOOK_SIGNATURE', 'SENTRY_LARAVEL_DSN', 'SLACK_WEBHOOK', 'SMTP_PASS', 'FTP_PWD', 'APIKEY', 'PASSKEY',
    'lower_case_secret',
]);

it('shows ordinary configuration, and IDs, in full', function (string $key): void {
    expect(shippedSensitiveKeys()->isSensitiveKey($key))->toBeFalse()
        ->and(shippedSensitiveKeys()->isSensitive($key, 'https://example.com/path'))->toBeFalse();
})->with([
    'APP_URL', 'APP_ENV', 'APP_DEBUG', 'APP_NAME', 'DB_HOST', 'MAIL_HOST', 'REDIS_PORT', 'DB_PORT', 'MAIL_FROM_ADDRESS',
    'GOOGLE_CLIENT_ID', 'PUSHER_APP_ID', 'AWS_ACCESS_KEY_ID', 'OAUTH_CLIENT_ID', 'FEATURE_NEW_LOBBY', 'QUEUE_CONNECTION',
    'LOG_LEVEL', 'SESSION_DRIVER', 'CACHE_STORE', 'PUSHER_APP_CLUSTER', 'AWS_DEFAULT_REGION', 'INFRA_OPS_ENABLED',
]);

it('masks a URL with credentials whatever its key, and only such a URL', function (): void {
    $keys = shippedSensitiveKeys();

    expect($keys->isSensitive('DATABASE_URL', 'postgres://app:s3cret@db.internal:5432/app'))->toBeTrue()
        ->and($keys->isSensitive('REDIS_URL', 'rediss://default:pw@cache:6379'))->toBeTrue()
        ->and($keys->isSensitive('FEED', 'https://token@feeds.example.com/x'))->toBeTrue()
        ->and($keys->isSensitive('APP_URL', 'https://portal.rho.test'))->toBeFalse()
        ->and($keys->isSensitive('REDIS_URL', 'redis://cache:6379'))->toBeFalse()
        ->and($keys->isSensitive('CONTACT', 'ops@example.com'))->toBeFalse()
        ->and($keys->isSensitive('LINK', 'https://example.com/a?mail=x@y.z'))->toBeFalse();
});

it('reads its patterns from the config, upper-cased', function (): void {
    expect((new SensitiveKeys(['SECRET']))->isSensitiveKey('MY_SECRET'))->toBeTrue()
        ->and((new SensitiveKeys(['SECRET']))->isSensitiveKey('DB_PASSWORD'))->toBeFalse()
        ->and(shippedSensitiveKeys()->patterns)->toContain('SECRET', 'PASSWORD', 'PASS', 'PWD', 'TOKEN', 'KEY', 'PRIVATE', 'CREDENTIAL', 'AUTH', 'SALT', 'SIGNATURE', 'DSN', 'WEBHOOK');
});
