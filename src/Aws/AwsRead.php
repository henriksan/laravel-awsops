<?php

declare(strict_types=1);

namespace LaravelAwsOps\Aws;

use Aws\Exception\AwsException;
use Aws\Exception\CredentialsException;
use Closure;
use Illuminate\Support\Facades\Log;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * Runs an AWS read and turns the SDK's failures into a ReadOutcome: a
 * refused call is "not permitted" (never a crash), anything else
 * "unavailable".
 */
final class AwsRead
{
    /** AWS error codes meaning "the caller may not do this". */
    public const array DeniedCodes = [
        'AccessDenied',
        'AccessDeniedException',
        'UnauthorizedOperation',
        'UnauthorizedException',
        'NotAuthorized',
        'AuthorizationError',
        'AuthorizationErrorException',
        'UnrecognizedClientException',
    ];

    /**
     * @param  string  $service  the IAM prefix shown in the message (ecs, logs, rds…)
     * @param  Closure(): mixed  $read  its return value becomes the outcome's data
     * @param  array<string, string>  $unavailableWhen  a lower-case fragment of the AWS error message => the
     *                                                  outcome's message (fixed text, never the AWS message);
     *                                                  checked before the denial codes
     */
    public static function attempt(string $service, Closure $read, array $unavailableWhen = []): ReadOutcome
    {
        try {
            return ReadOutcome::ok($read());
        } catch (AwsException $exception) {
            $awsMessage = strtolower((string) $exception->getAwsErrorMessage());

            foreach ($unavailableWhen as $fragment => $message) {
                if ($fragment !== '' && str_contains($awsMessage, $fragment)) {
                    return ReadOutcome::unavailable($message);
                }
            }

            $operation = $service.':'.($exception->getCommand()->getName());

            if (in_array($exception->getAwsErrorCode(), self::DeniedCodes, true) || $exception->getStatusCode() === 403) {
                return ReadOutcome::notPermitted($operation);
            }

            Log::warning('laravel-awsops: AWS read failed', ['operation' => $operation, 'code' => $exception->getAwsErrorCode()]);

            return ReadOutcome::unavailable("{$operation} failed: ".($exception->getAwsErrorCode() ?? 'no response').'.');
        } catch (CredentialsException) {
            return ReadOutcome::unavailable("No AWS credentials: the SDK's default chain (on ECS, the task role) gave none, or the app's role could not be assumed.");
        }
    }
}
