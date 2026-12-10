<?php

declare(strict_types=1);

namespace LaravelAwsOps\Contracts;

use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Connections\ActResult;
use LaravelAwsOps\Connections\OperatorAct;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * One app as the console sees it: every console page reads an app through
 * this. APM reads go through the app's own agent reader (Agent\AppApm):
 * the app's own environments and NightOwl data, text redacted and clipped.
 * A filter the app refuses answers unavailable with the app's fixed message.
 *
 * This console itself ("self") is read in-process; a paired app is read
 * over its signed agent API. Both answer with the same shapes, as plain
 * wire types (what json_decode gives: no objects, no dates). Acts are
 * called only through Connections\AppWrites, which has checked the
 * permission and the step-up and written the console's audit row.
 *
 * Internal: not bound in the container and not for host apps to implement.
 */
interface AppConnection
{
    /** The registry key; 'self' for this console. */
    public function key(): string;

    public function name(): string;

    public function isLocal(): bool;

    /** {database: ok|unavailable, cache: ok|unavailable} */
    public function health(): ReadOutcome;

    /** The QueueReader shape. */
    public function queues(): ReadOutcome;

    /** The CacheReader shape. */
    public function cache(): ReadOutcome;

    /** The DatabaseReader shape. */
    public function database(): ReadOutcome;

    /** {runs: [...]} */
    public function schedule(): ReadOutcome;

    /** The HorizonReader shape. */
    public function horizon(): ReadOutcome;

    /** {env, laravel, php, package, deploy_commit} */
    public function about(): ReadOutcome;

    /** The AppActs::runView shape. */
    public function artisanRun(string $id): ReadOutcome;

    /** {environments: list<string>, configured: bool, issue_status: bool} */
    public function apmContext(): ReadOutcome;

    /** The OverviewRead shape. */
    public function apmOverview(ApmQuery $query): ReadOutcome;

    /** The RequestsRead::routes shape; the query's limit slices it. */
    public function apmRoutes(ApmQuery $query): ReadOutcome;

    /** The RequestsRead::route shape, or null. */
    public function apmRoute(string $hash, ApmQuery $query): ReadOutcome;

    /** The RequestsRead::timeline shape, or null. */
    public function apmTimeline(string $trace, string $environment): ReadOutcome;

    /** The IssuesRead::issues shape; a null status means all. */
    public function apmIssues(ApmQuery $query, ?string $status): ReadOutcome;

    /** The IssuesRead::issue shape, or null. */
    public function apmIssue(int $id, ApmQuery $query): ReadOutcome;

    /** The BreakdownRead shape; $type is one of Breakdown::Types. */
    public function apmBreakdown(string $type, ApmQuery $query): ReadOutcome;

    public function retryFailedJob(string $id, OperatorAct $act): ActResult;

    public function forgetFailedJob(string $id, OperatorAct $act): ActResult;

    public function forgetCacheKey(string $key, OperatorAct $act): ActResult;

    /** On success the data holds ['run' => id]. */
    public function runArtisan(string $line, OperatorAct $act): ActResult;

    /**
     * Resolve, ignore or reopen a NightOwl issue of $environment ($status is
     * one of IssuesRead::STATUSES). On success the data holds
     * {previous: ?string, status: string}.
     */
    public function setIssueStatus(string $environment, int $id, string $status, OperatorAct $act): ActResult;
}
