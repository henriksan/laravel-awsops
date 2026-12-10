<?php

declare(strict_types=1);

namespace LaravelAwsOps\Fleet;

/**
 * What an operator typed to add an app to the registry. fromInput() only
 * tidies the input; AppRegistry::problem() validates it.
 */
final readonly class NewApp
{
    /**
     * @param  list<string>  $scopes
     * @param  list<string>  $awsServices
     * @param  list<string>  $awsLogGroups
     * @param  list<string>  $awsQueues
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $environment,
        public string $baseUrl,
        public array $scopes = [],
        public ?string $awsCluster = null,
        public array $awsServices = [],
        public array $awsLogGroups = [],
        public array $awsQueues = [],
        public ?string $awsRoleArn = null,
    ) {}

    /**
     * Strings are trimmed; lists are arrays or comma- or newline-separated
     * strings, without empty items; an empty cluster or role is null.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromInput(array $data): self
    {
        return new self(
            key: self::text($data['key'] ?? null),
            name: self::text($data['name'] ?? null),
            environment: self::text($data['environment'] ?? null),
            baseUrl: self::text($data['base_url'] ?? null),
            scopes: self::list($data['scopes'] ?? null),
            awsCluster: self::optional($data['aws_cluster'] ?? null),
            awsServices: self::list($data['aws_services'] ?? null),
            awsLogGroups: self::list($data['aws_log_groups'] ?? null),
            awsQueues: self::list($data['aws_queues'] ?? null),
            awsRoleArn: self::optional($data['aws_role_arn'] ?? null),
        );
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private static function optional(mixed $value): ?string
    {
        $text = self::text($value);

        return $text === '' ? null : $text;
    }

    /**
     * @return list<string>
     */
    private static function list(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[,\r\n]+/', $value) ?: [];
        }

        if (! is_array($value)) {
            return [];
        }

        $items = [];

        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $items[] = trim($item);
            }
        }

        return $items;
    }
}
