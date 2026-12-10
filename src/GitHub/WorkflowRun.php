<?php

declare(strict_types=1);

namespace LaravelAwsOps\GitHub;

use Carbon\CarbonImmutable;

/**
 * One run of the infra workflow (GitHub Actions REST, workflow runs).
 */
final readonly class WorkflowRun
{
    public function __construct(
        public int $id,
        public string $title,
        public string $status,
        public ?string $conclusion,
        public string $event,
        public ?string $actor,
        public ?CarbonImmutable $startedAt,
        public ?string $url,
    ) {}

    /**
     * @param  array<string, mixed>  $run
     */
    public static function fromApi(array $run): self
    {
        $started = $run['run_started_at'] ?? $run['created_at'] ?? null;
        $title = $run['display_title'] ?? $run['name'] ?? null;
        $actor = is_array($run['triggering_actor'] ?? null) ? ($run['triggering_actor']['login'] ?? null) : null;

        return new self(
            id: (int) ($run['id'] ?? 0),
            title: is_string($title) ? $title : '',
            status: is_string($run['status'] ?? null) ? $run['status'] : 'unknown',
            conclusion: is_string($run['conclusion'] ?? null) ? $run['conclusion'] : null,
            event: is_string($run['event'] ?? null) ? $run['event'] : '',
            actor: is_string($actor) ? $actor : null,
            startedAt: is_string($started) ? CarbonImmutable::parse($started) : null,
            url: is_string($run['html_url'] ?? null) ? $run['html_url'] : null,
        );
    }

    /** queued, in_progress, waiting, requested, pending: not finished. */
    public function isInProgress(): bool
    {
        return $this->status !== 'completed';
    }

    /** The badge colour of its state. */
    public function color(): string
    {
        return match (true) {
            $this->isInProgress() => 'warning',
            $this->conclusion === 'success' => 'success',
            in_array($this->conclusion, ['failure', 'timed_out', 'startup_failure'], true) => 'danger',
            default => 'gray',
        };
    }

    public function stateLabel(): string
    {
        return str_replace('_', ' ', $this->isInProgress() ? $this->status : ($this->conclusion ?? $this->status));
    }
}
