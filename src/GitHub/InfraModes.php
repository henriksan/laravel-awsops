<?php

declare(strict_types=1);

namespace LaravelAwsOps\GitHub;

use InvalidArgumentException;

/**
 * The mode definitions (ops.infra_mode.github.modes_path): a JSON
 * object keyed by mode name, each mode an object with label and
 * description plus any attributes. Read generically: every attribute is a
 * row (nested objects flattened to dotted keys), labelled from Labels or
 * humanised from its key, and formatted by its key's suffix (CPU units,
 * memory MiB, ACU). Keys starting with "_" or "//" are comments.
 */
final readonly class InfraModes
{
    /** @var array<string, string> attribute key => label */
    public const array Labels = [
        'web_cpu' => 'Web task CPU',
        'web_memory' => 'Web task memory',
        'web_min_tasks' => 'Web min tasks',
        'web_max_tasks' => 'Web max tasks',
        'ops_cpu' => 'Ops task CPU',
        'ops_memory' => 'Ops task memory',
        'rds_instance_class' => 'RDS instance class',
        'rds_multi_az' => 'RDS Multi-AZ',
        'aurora_min_acu' => 'Aurora min capacity',
        'aurora_max_acu' => 'Aurora max capacity',
        'aurora_reader' => 'Aurora reader',
        'redis_node_type' => 'Redis node type',
        'redis_replicas' => 'Redis replicas',
        'redis_queue_node_type' => 'Queue Redis node type',
        'redis_queue_replicas' => 'Queue Redis replicas',
        'db_proxy' => 'RDS Proxy',
        'nat_gateway_count' => 'NAT gateways',
    ];

    /** @var array<string, string> words written in capitals when a key is humanised */
    private const array Acronyms = [
        'cpu' => 'CPU', 'acu' => 'ACU', 'db' => 'DB', 'nat' => 'NAT', 'az' => 'AZ',
        'ecs' => 'ECS', 'rds' => 'RDS', 'ttl' => 'TTL', 'api' => 'API', 'vcpu' => 'vCPU', 'mb' => 'MB', 'gb' => 'GB',
    ];

    /**
     * @param  array<string, array{label: string, description: ?string, values: array<string, mixed>}>  $modes  in file order
     */
    private function __construct(public array $modes) {}

    /**
     * @throws InvalidArgumentException not a JSON object of mode objects
     */
    public static function fromJson(string $json): self
    {
        $decoded = json_decode($json, true);

        if (! is_array($decoded) || $decoded === [] || array_is_list($decoded)) {
            throw new InvalidArgumentException('infra-modes.json is not a JSON object keyed by mode name.');
        }

        $modes = [];

        foreach ($decoded as $name => $definition) {
            $name = (string) $name;

            if (self::isComment($name)) {
                continue;
            }

            if (! is_array($definition) || ($definition !== [] && array_is_list($definition))) {
                throw new InvalidArgumentException("Mode {$name} in infra-modes.json is not an object.");
            }

            $label = $definition['label'] ?? null;
            $description = $definition['description'] ?? null;
            unset($definition['label'], $definition['description']);

            $modes[$name] = [
                'label' => is_string($label) && $label !== '' ? $label : self::humanise($name),
                'description' => is_string($description) && $description !== '' ? $description : null,
                'values' => self::flatten($definition),
            ];
        }

        if ($modes === []) {
            throw new InvalidArgumentException('infra-modes.json defines no modes.');
        }

        return new self($modes);
    }

    public function has(string $mode): bool
    {
        return array_key_exists($mode, $this->modes);
    }

    public function label(string $mode): string
    {
        return $this->modes[$mode]['label'] ?? $mode;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->modes);
    }

    /**
     * Every attribute of any mode, in the order they first appear.
     *
     * @return list<string>
     */
    public function attributes(): array
    {
        $keys = [];

        foreach ($this->modes as $mode) {
            foreach (array_keys($mode['values']) as $key) {
                $keys[$key] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * One row per attribute: its label, each mode's formatted value ("—"
     * when a mode lacks it), and whether the modes differ on it.
     *
     * @return list<array{key: string, label: string, values: array<string, string>, differs: bool}>
     */
    public function rows(): array
    {
        $rows = [];

        foreach ($this->attributes() as $key) {
            $values = [];
            $raw = [];

            foreach ($this->modes as $name => $mode) {
                $present = array_key_exists($key, $mode['values']);
                $values[$name] = $present ? self::format($key, $mode['values'][$key]) : '—';
                $raw[] = $present ? json_encode($mode['values'][$key]) : "\0missing";
            }

            $rows[] = ['key' => $key, 'label' => self::labelFor($key), 'values' => $values, 'differs' => count(array_unique($raw)) > 1];
        }

        return $rows;
    }

    /**
     * The attributes whose values differ between two modes.
     *
     * @return list<array{key: string, label: string, from: string, to: string}>
     */
    public function changes(string $from, string $to): array
    {
        $changes = [];

        foreach ($this->attributes() as $key) {
            $fromValues = $this->modes[$from]['values'] ?? [];
            $toValues = $this->modes[$to]['values'] ?? [];
            $old = array_key_exists($key, $fromValues) ? json_encode($fromValues[$key]) : "\0missing";
            $new = array_key_exists($key, $toValues) ? json_encode($toValues[$key]) : "\0missing";

            if ($old !== $new) {
                $changes[] = [
                    'key' => $key,
                    'label' => self::labelFor($key),
                    'from' => array_key_exists($key, $fromValues) ? self::format($key, $fromValues[$key]) : '—',
                    'to' => array_key_exists($key, $toValues) ? self::format($key, $toValues[$key]) : '—',
                ];
            }
        }

        return $changes;
    }

    public static function labelFor(string $key): string
    {
        return self::Labels[$key] ?? self::humanise($key);
    }

    /** web_octane_workers → "Web octane workers"; nested keys a.b → "A · b". */
    public static function humanise(string $key): string
    {
        $parts = array_map(function (string $segment): string {
            $words = array_map(
                fn (string $word): string => self::Acronyms[strtolower($word)] ?? strtolower($word),
                preg_split('/[_\-\s]+/', $segment, -1, PREG_SPLIT_NO_EMPTY) ?: [$segment],
            );

            return implode(' ', $words);
        }, explode('.', $key));

        $text = implode(' · ', $parts);

        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    /**
     * A value as the table shows it: CPU units (1024 = 1 vCPU), memory MiB
     * as GB, Aurora capacity in ACU, booleans as Yes/No.
     */
    public static function format(string $key, mixed $value): string
    {
        $leaf = strtolower((string) substr((string) strrchr('.'.$key, '.'), 1));

        return match (true) {
            $value === null => '—',
            is_bool($value) => $value ? 'Yes' : 'No',
            is_array($value) => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            is_int($value) || is_float($value) => match (true) {
                str_ends_with($leaf, '_cpu') || $leaf === 'cpu' => self::number($value / 1024).' vCPU',
                str_ends_with($leaf, '_memory') || str_ends_with($leaf, '_mem') || $leaf === 'memory' => self::number($value / 1024).' GB',
                str_ends_with($leaf, '_acu') || $leaf === 'acu' => self::number($value).' ACU',
                default => self::number($value),
            },
            default => (string) (is_scalar($value) ? $value : ''),
        };
    }

    private static function number(int|float $value): string
    {
        if ((float) (int) $value === (float) $value) {
            return (string) (int) $value;
        }

        return rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
    }

    private static function isComment(string $key): bool
    {
        return str_starts_with($key, '_') || str_starts_with($key, '//') || str_starts_with($key, '$');
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    private static function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];

        foreach ($values as $key => $value) {
            $key = (string) $key;

            if (self::isComment($key)) {
                continue;
            }

            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $flat = [...$flat, ...self::flatten($value, $prefix.$key.'.')];

                continue;
            }

            $flat[$prefix.$key] = $value;
        }

        return $flat;
    }
}
