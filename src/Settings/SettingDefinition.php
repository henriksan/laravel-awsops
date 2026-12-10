<?php

declare(strict_types=1);

namespace LaravelAwsOps\Settings;

use Closure;

/**
 * One setting the Settings page may change: its config key, how it is
 * entered and checked, and whether it applies at once or only after the
 * app restarts.
 */
final readonly class SettingDefinition
{
    /**
     * @param  (Closure(): list<string>)|null  $options  for Choice and Subset
     */
    public function __construct(
        public string $key,
        public string $group,
        public string $label,
        public string $help,
        public SettingType $type,
        public ?string $pattern = null,
        public ?int $min = null,
        public ?int $max = null,
        public ?Closure $options = null,
        public bool $restart = false,
    ) {}

    /** @return list<string> */
    public function options(): array
    {
        return $this->options === null ? [] : ($this->options)();
    }
}
