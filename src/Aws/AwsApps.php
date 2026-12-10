<?php

declare(strict_types=1);

namespace LaravelAwsOps\Aws;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use LaravelAwsOps\Exceptions\UnknownAwsApp;

/**
 * The typed reader of config('ops.aws'). It parses eagerly: a malformed
 * entry throws on construction, naming its config path.
 */
final class AwsApps
{
    public const string DefaultRegion = 'us-east-1';

    public const string IdPattern = '/\A[a-z0-9][a-z0-9_-]{0,39}\z/';

    public const string RegionPattern = '/\A[a-z]{2}(?:-[a-z]+)+-\d{1,2}\z/';

    public const string RoleArnPattern = '/\Aarn:aws(?:-[a-z]+)*:iam::\d{12}:role\/[\w+=,.@\/-]{1,512}\z/';

    private readonly string $region;

    /** @var array<string, AwsApp> */
    private readonly array $apps;

    private readonly ?string $hostingApp;

    /**
     * @param  array<mixed>  $aws  the ops.aws value
     */
    public function __construct(array $aws)
    {
        $this->region = self::parseRegion($aws['region'] ?? null);

        $apps = $aws['apps'] ?? [];

        if (! is_array($apps)) {
            throw new InvalidArgumentException('ops.aws.apps: an array keyed by app id.');
        }

        $parsed = [];

        foreach ($apps as $key => $value) {
            // PHP turns a digit-only key such as "42" into an int.
            $id = (string) $key;

            if (preg_match(self::IdPattern, $id) !== 1) {
                throw new InvalidArgumentException(
                    "ops.aws.apps: invalid app id \"{$id}\" (lower-case letters, digits, - and _, at most 40 characters)."
                );
            }

            if (! is_array($value)) {
                throw new InvalidArgumentException("ops.aws.apps.{$id}: an array.");
            }

            $parsed[$id] = AwsApp::fromArray($id, $this->region, $value);
        }

        $this->apps = $parsed;
        $this->hostingApp = self::parseHostingApp($aws['hosting_app'] ?? null, $parsed);
    }

    public static function fromConfig(Repository $config): self
    {
        return new self((array) $config->get('ops.aws', []));
    }

    public function region(): string
    {
        return $this->region;
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_map(strval(...), array_keys($this->apps));
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->apps);
    }

    public function get(string $id): AwsApp
    {
        return $this->apps[$id] ?? throw UnknownAwsApp::named($id);
    }

    /**
     * @return array<string, AwsApp>
     */
    public function all(): array
    {
        return $this->apps;
    }

    /**
     * The app this console runs in: ops.aws.hosting_app, never derived from
     * console.app or the first app. The only target of AWS writes.
     */
    public function hostingApp(): ?AwsApp
    {
        return $this->hostingApp === null ? null : $this->apps[$this->hostingApp];
    }

    /**
     * @param  array<string, AwsApp>  $apps
     */
    private static function parseHostingApp(mixed $id, array $apps): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        if (! is_string($id)) {
            throw new InvalidArgumentException('ops.aws.hosting_app: an app id.');
        }

        if (! array_key_exists($id, $apps)) {
            throw new InvalidArgumentException('ops.aws.hosting_app: not a configured app.');
        }

        return $id;
    }

    private static function parseRegion(mixed $region): string
    {
        if ($region === null || (is_string($region) && trim($region) === '')) {
            return self::DefaultRegion;
        }

        if (! is_string($region) || preg_match(self::RegionPattern, trim($region)) !== 1) {
            throw new InvalidArgumentException('ops.aws.region: not an AWS region name.');
        }

        return trim($region);
    }
}
