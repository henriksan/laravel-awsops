<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Connections\ActResult;
use LaravelAwsOps\Connections\OperatorAct;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * An AppConnection that records every read and sleeps on the listed ones
 * before delegating to the inner connection; acts delegate unchanged.
 * Tests bind it as LocalConnection to see whether, and how long, a page
 * reads this console.
 */
final class SlowConnection implements AppConnection
{
    /** @var list<string> every read asked, in order */
    public array $calls = [];

    /**
     * @param  list<string>|null  $slowReads  the reads that sleep; null: all
     */
    public function __construct(
        private readonly AppConnection $inner,
        public float $delaySeconds = 1.0,
        public ?array $slowReads = null,
    ) {}

    public function key(): string
    {
        return $this->inner->key();
    }

    public function name(): string
    {
        return $this->inner->name();
    }

    public function isLocal(): bool
    {
        return $this->inner->isLocal();
    }

    public function health(): ReadOutcome
    {
        return $this->read('health', fn (): ReadOutcome => $this->inner->health());
    }

    public function queues(): ReadOutcome
    {
        return $this->read('queues', fn (): ReadOutcome => $this->inner->queues());
    }

    public function cache(): ReadOutcome
    {
        return $this->read('cache', fn (): ReadOutcome => $this->inner->cache());
    }

    public function database(): ReadOutcome
    {
        return $this->read('database', fn (): ReadOutcome => $this->inner->database());
    }

    public function schedule(): ReadOutcome
    {
        return $this->read('schedule', fn (): ReadOutcome => $this->inner->schedule());
    }

    public function horizon(): ReadOutcome
    {
        return $this->read('horizon', fn (): ReadOutcome => $this->inner->horizon());
    }

    public function about(): ReadOutcome
    {
        return $this->read('about', fn (): ReadOutcome => $this->inner->about());
    }

    public function artisanRun(string $id): ReadOutcome
    {
        return $this->read('artisan run', fn (): ReadOutcome => $this->inner->artisanRun($id));
    }

    public function apmContext(): ReadOutcome
    {
        return $this->read('apm context', fn (): ReadOutcome => $this->inner->apmContext());
    }

    public function apmOverview(ApmQuery $query): ReadOutcome
    {
        return $this->read('apm overview', fn (): ReadOutcome => $this->inner->apmOverview($query));
    }

    public function apmRoutes(ApmQuery $query): ReadOutcome
    {
        return $this->read('apm routes', fn (): ReadOutcome => $this->inner->apmRoutes($query));
    }

    public function apmRoute(string $hash, ApmQuery $query): ReadOutcome
    {
        return $this->read('apm route', fn (): ReadOutcome => $this->inner->apmRoute($hash, $query));
    }

    public function apmTimeline(string $trace, string $environment): ReadOutcome
    {
        return $this->read('apm timeline', fn (): ReadOutcome => $this->inner->apmTimeline($trace, $environment));
    }

    public function apmIssues(ApmQuery $query, ?string $status): ReadOutcome
    {
        return $this->read('apm issues', fn (): ReadOutcome => $this->inner->apmIssues($query, $status));
    }

    public function apmIssue(int $id, ApmQuery $query): ReadOutcome
    {
        return $this->read('apm issue', fn (): ReadOutcome => $this->inner->apmIssue($id, $query));
    }

    public function apmBreakdown(string $type, ApmQuery $query): ReadOutcome
    {
        return $this->read('apm breakdown', fn (): ReadOutcome => $this->inner->apmBreakdown($type, $query));
    }

    public function retryFailedJob(string $id, OperatorAct $act): ActResult
    {
        return $this->inner->retryFailedJob($id, $act);
    }

    public function forgetFailedJob(string $id, OperatorAct $act): ActResult
    {
        return $this->inner->forgetFailedJob($id, $act);
    }

    public function forgetCacheKey(string $key, OperatorAct $act): ActResult
    {
        return $this->inner->forgetCacheKey($key, $act);
    }

    public function runArtisan(string $line, OperatorAct $act): ActResult
    {
        return $this->inner->runArtisan($line, $act);
    }

    public function setIssueStatus(string $environment, int $id, string $status, OperatorAct $act): ActResult
    {
        return $this->inner->setIssueStatus($environment, $id, $status, $act);
    }

    /**
     * @param  callable(): ReadOutcome  $read
     */
    private function read(string $name, callable $read): ReadOutcome
    {
        $this->calls[] = $name;

        if ($this->slowReads === null || in_array($name, $this->slowReads, true)) {
            usleep((int) round($this->delaySeconds * 1_000_000));
        }

        return $read();
    }
}
