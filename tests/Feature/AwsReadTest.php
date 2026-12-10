<?php

declare(strict_types=1);

use Aws\Command;
use Aws\Exception\AwsException;
use Aws\Exception\CredentialsException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use LaravelAwsOps\Aws\AwsRead;
use LaravelAwsOps\Support\AwsValue;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Support\AwsFixtures;

it('returns the read\'s value as an ok outcome', function (): void {
    $outcome = AwsRead::attempt('ecs', fn (): array => ['a']);

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($outcome->data)->toBe(['a'])
        ->and($outcome->message)->toBeNull()
        ->and($outcome->isOk())->toBeTrue()
        ->and($outcome->isNotPermitted())->toBeFalse();
});

it('reads a refused call as not permitted', function (string $code): void {
    $outcome = AwsRead::attempt('logs', function () use ($code): never {
        throw new AwsException('refused', new Command('StartQuery'), [
            'code' => $code,
            'response' => new Response(400),
        ]);
    });

    expect($outcome->state)->toBe(ReadState::NotPermitted)
        ->and($outcome->isNotPermitted())->toBeTrue()
        ->and($outcome->message)->toContain('Not permitted')
        ->and($outcome->message)->toContain('logs:StartQuery');
})->with(AwsRead::DeniedCodes);

it('reads any 403 as not permitted', function (): void {
    $outcome = AwsRead::attempt('ecs', function (): never {
        throw AwsFixtures::error('DescribeServices', 'SomethingNew', 403);
    });

    expect($outcome->state)->toBe(ReadState::NotPermitted)
        ->and($outcome->message)->toContain('ecs:DescribeServices');
});

it('reads other AWS failures as unavailable and logs them without values', function (): void {
    Log::spy();

    $outcome = AwsRead::attempt('ecs', function (): never {
        throw AwsFixtures::error('DescribeServices');
    });

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('ecs:DescribeServices failed: ThrottlingException.');

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('laravel-awsops: AWS read failed', ['operation' => 'ecs:DescribeServices', 'code' => 'ThrottlingException']);
});

it('says "no response" when AWS sent no code', function (): void {
    $outcome = AwsRead::attempt('cloudwatch', function (): never {
        throw new AwsException('x', new Command('GetMetricData'));
    });

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('cloudwatch:GetMetricData failed: no response.');
});

it('reads missing credentials as unavailable', function (): void {
    Log::spy();

    $outcome = AwsRead::attempt('ecs', function (): never {
        throw new CredentialsException('no credentials');
    });

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toContain('No AWS credentials');

    Log::shouldNotHaveReceived('warning');
});

it('reads a matching AWS message as unavailable, before a denial', function (): void {
    $outcome = AwsRead::attempt('ce', function (): never {
        throw new AwsException('not enabled', new Command('GetCostAndUsage'), [
            'code' => 'AccessDeniedException',
            'message' => 'User not enabled for cost explorer access',
            'response' => new Response(400),
        ]);
    }, ['not enabled for cost explorer' => 'X']);

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('X');
});

it('matches the AWS message case-insensitively', function (): void {
    $outcome = AwsRead::attempt('ce', function (): never {
        throw new AwsException('not enabled', new Command('GetCostAndUsage'), [
            'code' => 'AccessDeniedException',
            'message' => 'User Not Enabled For Cost Explorer Access',
            'response' => new Response(400),
        ]);
    }, ['not enabled for cost explorer' => 'X']);

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe('X');
});

it('keeps a non-matching refusal as not permitted', function (): void {
    $outcome = AwsRead::attempt('ce', function (): never {
        throw new AwsException('refused', new Command('GetCostAndUsage'), [
            'code' => 'AccessDeniedException',
            'message' => 'User: arn:aws:sts::123456789012:assumed-role/ops-read/x is not authorized to perform: ce:GetCostAndUsage',
            'response' => new Response(400),
        ]);
    }, ['not enabled for cost explorer' => 'X']);

    expect($outcome->state)->toBe(ReadState::NotPermitted)
        ->and($outcome->message)->toContain('ce:GetCostAndUsage');
});

it('keeps a "not enabled" refusal as not permitted without a map', function (): void {
    $outcome = AwsRead::attempt('ce', function (): never {
        throw new AwsException('not enabled', new Command('GetCostAndUsage'), [
            'code' => 'AccessDeniedException',
            'message' => 'User not enabled for cost explorer access',
            'response' => new Response(400),
        ]);
    });

    expect($outcome->state)->toBe(ReadState::NotPermitted)
        ->and($outcome->message)->toContain('ce:GetCostAndUsage');
});

it('ignores the map for missing credentials', function (): void {
    $outcome = AwsRead::attempt('ce', function (): never {
        throw new CredentialsException('not enabled for cost explorer');
    }, ['not enabled for cost explorer' => 'X']);

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toContain('No AWS credentials');
});

it('lets a non-AWS exception through', function (): void {
    AwsRead::attempt('ecs', function (): never {
        throw new RuntimeException('Mock queue is empty');
    });
})->throws(RuntimeException::class, 'Mock queue is empty');

it('restores a cached outcome', function (): void {
    $refused = ReadOutcome::restored(ReadState::NotPermitted, 'ignored', 'msg');

    expect(ReadOutcome::restored(ReadState::Ok, 'd', null))->toEqual(ReadOutcome::ok('d'))
        ->and($refused->state)->toBe(ReadState::NotPermitted)
        ->and($refused->data)->toBeNull()
        ->and($refused->message)->toBe('msg');
});

it('words its messages for any host', function (): void {
    $credentials = AwsRead::attempt('ecs', function (): never {
        throw new CredentialsException('none');
    });

    foreach ([ReadOutcome::notPermitted('ecs:X')->message, $credentials->message] as $message) {
        expect($message)->toBeString();

        foreach (['RHO', 'rhoaws', 'platform', 'infra-ops', 'Infra Ops', 'INFRA_OPS'] as $word) {
            expect($message)->not->toContain($word);
        }
    }
});

it('converts AWS times', function (mixed $value, ?int $timestamp): void {
    $time = AwsValue::time($value);

    if ($timestamp === null) {
        expect($time)->toBeNull();

        return;
    }

    expect($time?->getTimestamp())->toBe($timestamp);
})->with([
    'a DateTimeImmutable' => [new DateTimeImmutable('@1764000000'), 1764000000],
    'an int' => [1764000000, 1764000000],
    'a float' => [1764000000.0, 1764000000],
    'an ISO string' => ['2026-11-24T08:00:00Z', 1795507200],
    'an empty string' => ['', null],
    'null' => [null, null],
    'an array' => [[], null],
]);

it('names the last ARN part', function (): void {
    expect(AwsValue::arnName('arn:aws:ecs:eu-central-1:1:task-definition/web:12'))->toBe('web:12')
        ->and(AwsValue::arnName('plain'))->toBe('plain')
        ->and(AwsValue::arnName(null))->toBeNull()
        ->and(AwsValue::arnName(''))->toBeNull();
});
