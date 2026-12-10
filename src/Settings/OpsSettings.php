<?php

declare(strict_types=1);

namespace LaravelAwsOps\Settings;

use InvalidArgumentException;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Telemetry\TelemetryConfig;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * The settings the console's Settings page may change, and their stored
 * values. A stored value wins over config/env (SettingsOverlay lays it
 * over the config repository); without one the config value applies.
 * Values are kept, already checked, as one JSON object under the
 * SettingsStore key StoreKey. Secrets are not settings: the infra mode
 * token stays under its own key (InfraModeClient::TokenKey).
 */
final class OpsSettings
{
    public const string StoreKey = 'settings.overrides';

    public const string GroupInfraMode = 'Infra mode';

    public const string GroupTelemetry = 'Telemetry';

    public const string GroupApm = 'APM';

    public const string GroupAgent = 'Agent limits';

    public const array Groups = [self::GroupInfraMode, self::GroupTelemetry, self::GroupApm, self::GroupAgent];

    public function __construct(private readonly SettingsStore $store) {}

    /** @return array<string, SettingDefinition> config key => definition */
    public static function definitions(): array
    {
        $connections = static function (): array {
            $connections = config('database.connections');

            return is_array($connections) ? array_values(array_filter(array_keys($connections), is_string(...))) : [];
        };

        $definitions = [
            new SettingDefinition('ops.infra_mode.github.repo', self::GroupInfraMode, 'GitHub repository',
                'owner/name of the repository whose infra modes the page shows and switches.', SettingType::Text,
                pattern: '/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})\/[A-Za-z0-9._-]{1,100}\z/'),
            new SettingDefinition('ops.infra_mode.github.workflow', self::GroupInfraMode, 'Workflow',
                'The workflow file that switches the mode (input "mode"), e.g. infra.yml.', SettingType::Text,
                pattern: '/^[A-Za-z0-9._-]{1,100}\.ya?ml\z/'),
            new SettingDefinition('ops.infra_mode.github.ref', self::GroupInfraMode, 'Ref',
                'The branch or tag the modes are read from and the workflow runs on.', SettingType::Text,
                pattern: '/^(?!\/)(?!.*\.\.)(?!.*\/\/)[A-Za-z0-9._\/-]{1,200}(?<![\/.])\z/'),
            new SettingDefinition('ops.telemetry.enabled', self::GroupTelemetry, 'Telemetry on',
                'Sends Nightwatch records through the queue to NightOwl. Applies after the app restarts (a deploy or a worker restart).', SettingType::Bool,
                restart: true),
        ];

        foreach (TelemetryConfig::SamplingKeys as $key) {
            $definitions[] = new SettingDefinition("ops.telemetry.sampling.{$key}", self::GroupTelemetry, 'Sample rate: '.str_replace('_', ' ', $key),
                $key === 'exceptions'
                    ? 'Share of batches the other rates dropped that are kept anyway because they hold an exception, 0 to 1.'
                    : "Share of {$key} batches kept, 0 to 1 (1 keeps all).", SettingType::Ratio);
        }

        $definitions = [
            ...$definitions,
            new SettingDefinition('ops.telemetry.max_pending', self::GroupTelemetry, 'Max pending batches',
                'Backpressure: new batches are dropped while the queue holds this many.', SettingType::Integer, min: 1, max: 1_000_000),
            new SettingDefinition('ops.apm.connection', self::GroupApm, 'Read connection',
                "The database connection the Application pages read NightOwl's tables through (a SELECT-only login).", SettingType::Choice,
                options: $connections),
            new SettingDefinition('ops.apm.write_connection', self::GroupApm, 'Write connection',
                'Used only to resolve, ignore or reopen an issue; none hides those buttons.', SettingType::Choice,
                options: $connections),
            new SettingDefinition('ops.apm.environments', self::GroupApm, 'Environments',
                'NightOwl environment names the pickers offer; empty offers this app\'s own.', SettingType::List,
                pattern: '/^[A-Za-z0-9._-]{1,64}\z/'),
            new SettingDefinition('ops.agent.scopes', self::GroupAgent, 'Scopes',
                'What any console key may do here at most. None refuses every read and act.', SettingType::Subset,
                options: static fn (): array => array_map(static fn (Scope $scope): string => $scope->value, Scope::cases())),
            new SettingDefinition('ops.agent.allowed_ips', self::GroupAgent, 'Allowed IPs',
                'IPs or CIDRs that may reach the agent; empty lets any.', SettingType::List,
                pattern: 'ip'),
            new SettingDefinition('ops.agent.rate_limit', self::GroupAgent, 'Rate limit',
                'Agent requests per minute per client IP.', SettingType::Integer, min: 1, max: 100_000),
            new SettingDefinition('ops.agent.artisan.allowed', self::GroupAgent, 'Artisan commands',
                'Exact command names a console may run here. Commands that wipe data, change the key or never end stay refused.', SettingType::List,
                pattern: '/^[a-z][a-z0-9:_-]{0,99}\z/'),
        ];

        $keyed = [];

        foreach ($definitions as $definition) {
            $keyed[$definition->key] = $definition;
        }

        return $keyed;
    }

    public static function definition(string $key): ?SettingDefinition
    {
        return self::definitions()[$key] ?? null;
    }

    /**
     * The stored values, keyed by config key; only known keys. A store that
     * cannot be read or holds anything else counts as none.
     *
     * @return array<string, mixed>
     */
    public function stored(): array
    {
        return $this->read() ?? [];
    }

    /**
     * The stored values, or null when the store cannot be read (the overlay
     * then tries again at its next check).
     *
     * @return array<string, mixed>|null
     */
    public function read(): ?array
    {
        try {
            $raw = $this->store->get(self::StoreKey);
        } catch (Throwable) {
            return null;
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($decoded)) {
            return [];
        }

        return array_intersect_key($decoded, self::definitions());
    }

    /**
     * Checks one entered value and returns it as it is stored and applied.
     *
     * @throws InvalidArgumentException with a message for the page
     */
    public static function parse(SettingDefinition $definition, string $input): mixed
    {
        $input = trim($input);

        return match ($definition->type) {
            SettingType::Text => self::text($definition, $input),
            SettingType::Bool => match (strtolower($input)) {
                'true', '1', 'on', 'yes' => true,
                'false', '0', 'off', 'no' => false,
                default => throw new InvalidArgumentException("{$definition->label}: enter true or false."),
            },
            SettingType::Ratio => self::ratio($definition, $input),
            SettingType::Integer => self::integer($definition, $input),
            SettingType::List => self::list($definition, $input),
            SettingType::Choice => self::choice($definition, $input),
            SettingType::Subset => self::subset($definition, $input),
        };
    }

    /** A value as the page shows and edits it. */
    public static function display(SettingDefinition $definition, mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value) => implode(', ', array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value)),
            is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /**
     * Stores the values (already parsed), keeping the others.
     *
     * @param  array<string, mixed>  $values
     */
    public function put(array $values): void
    {
        $this->write([...$this->stored(), ...array_intersect_key($values, self::definitions())]);
    }

    /** Removes a stored value: the config value applies again. */
    public function forget(string $key): void
    {
        $stored = $this->stored();
        unset($stored[$key]);
        $this->write($stored);
    }

    /** @param  array<string, mixed>  $values */
    private function write(array $values): void
    {
        ksort($values);
        $values === []
            ? $this->store->forget(self::StoreKey)
            : $this->store->set(self::StoreKey, json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        SettingsOverlay::changed();
    }

    private static function text(SettingDefinition $definition, string $input): string
    {
        if ($input === '' || ($definition->pattern !== null && preg_match($definition->pattern, $input) !== 1)) {
            throw new InvalidArgumentException("{$definition->label}: \"{$input}\" is not valid. {$definition->help}");
        }

        return $input;
    }

    private static function ratio(SettingDefinition $definition, string $input): float
    {
        if (preg_match('/^(0(\.\d+)?|1(\.0+)?|\.\d+)\z/', $input) !== 1) {
            throw new InvalidArgumentException("{$definition->label}: enter a share from 0 to 1, e.g. 0.1.");
        }

        return (float) $input;
    }

    private static function integer(SettingDefinition $definition, string $input): int
    {
        $min = $definition->min ?? 0;
        $max = $definition->max ?? PHP_INT_MAX;

        if (preg_match('/^\d{1,10}\z/', $input) !== 1 || (int) $input < $min || (int) $input > $max) {
            throw new InvalidArgumentException("{$definition->label}: enter a whole number from {$min} to {$max}.");
        }

        return (int) $input;
    }

    /** @return list<string> */
    private static function list(SettingDefinition $definition, string $input): array
    {
        $items = array_values(array_unique(array_filter(array_map(trim(...), preg_split('/[\s,]+/', $input) ?: []), static fn (string $item): bool => $item !== '')));

        foreach ($items as $item) {
            $valid = $definition->pattern === 'ip'
                ? self::isIpOrCidr($item)
                : $definition->pattern === null || preg_match($definition->pattern, $item) === 1;

            if (! $valid) {
                throw new InvalidArgumentException("{$definition->label}: \"{$item}\" is not valid. {$definition->help}");
            }
        }

        return $items;
    }

    private static function choice(SettingDefinition $definition, string $input): ?string
    {
        if ($input === '') {
            return null;
        }

        if (! in_array($input, $definition->options(), true)) {
            throw new InvalidArgumentException("{$definition->label}: \"{$input}\" is not one of ".implode(', ', $definition->options()).'.');
        }

        return $input;
    }

    /** @return list<string> */
    private static function subset(SettingDefinition $definition, string $input): array
    {
        $items = array_values(array_unique(array_filter(array_map(trim(...), preg_split('/[\s,]+/', $input) ?: []), static fn (string $item): bool => $item !== '')));
        $unknown = array_diff($items, $definition->options());

        if ($unknown !== []) {
            throw new InvalidArgumentException("{$definition->label}: unknown ".implode(', ', $unknown).'; choose from '.implode(', ', $definition->options()).'.');
        }

        return array_values(array_intersect($definition->options(), $items));
    }

    private static function isIpOrCidr(string $item): bool
    {
        [$address, $bits] = array_pad(explode('/', $item, 2), 2, null);

        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if ($bits === null) {
            return true;
        }

        $max = str_contains((string) $address, ':') ? 128 : 32;

        return preg_match('/^\d{1,3}\z/', $bits) === 1 && (int) $bits <= $max && IpUtils::checkIp((string) $address, $item);
    }
}
