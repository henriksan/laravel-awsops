<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LaravelAwsOps\GitHub\InfraModeClient;

/**
 * A fake GitHub for the Infra mode page: the two files on the ref, the
 * workflow's runs and its dispatch, under the configuration config().
 */
final class InfraModeFixtures
{
    public const string Token = 'ghp_TESTTOKEN123';

    public const string Repo = 'acme/infra';

    public const string Workflow = 'infra-aws.yml';

    public const string ApiRepo = 'https://api.github.com/repos/acme/infra';

    /**
     * ops.infra_mode.github for the tests.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function config(array $overrides = []): array
    {
        return [
            'ops.infra_mode.github' => [
                'api_url' => 'https://api.github.com',
                'repo' => self::Repo,
                'ref' => 'main',
                'workflow' => self::Workflow,
                'modes_path' => 'aws/terraform/infra-modes.json',
                'mode_path' => 'aws/terraform/mode.auto.tfvars',
                ...$overrides,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function definitions(): array
    {
        return [
            'normal' => ['label' => 'Normal', 'description' => 'Small load, cheapest sizes.', 'web_cpu' => 1024, 'web_memory' => 2048, 'aurora_max_acu' => 8, 'redis_node_type' => 'cache.t4g.small', 'aurora_reader' => false, 'mystery_dial' => 1],
            'baseline' => ['label' => 'Baseline', 'description' => 'The load-test sizes.', 'web_cpu' => 2048, 'web_memory' => 4096, 'aurora_max_acu' => 32, 'redis_node_type' => 'cache.t4g.small', 'aurora_reader' => false, 'mystery_dial' => 1],
            'production' => ['label' => 'Production', 'description' => 'High load.', 'web_cpu' => 4096, 'web_memory' => 8192, 'aurora_max_acu' => 64, 'redis_node_type' => 'cache.r7g.large', 'aurora_reader' => false, 'mystery_dial' => 1],
        ];
    }

    /**
     * A Contents API reply for a file.
     *
     * @return array<string, mixed>
     */
    public static function contents(string $contents): array
    {
        return ['type' => 'file', 'encoding' => 'base64', 'content' => chunk_split(base64_encode($contents), 60, "\n")];
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    public static function run(array $run = []): array
    {
        return [
            'id' => 101,
            'name' => 'AWS infrastructure',
            'display_title' => 'AWS infrastructure',
            'status' => 'completed',
            'conclusion' => 'success',
            'event' => 'workflow_dispatch',
            'run_started_at' => '2026-11-26T10:00:00Z',
            'html_url' => 'https://github.com/acme/infra/actions/runs/101',
            'triggering_actor' => ['login' => 'octo-operator'],
            ...$run,
        ];
    }

    /**
     * Fakes GitHub: the two files, the runs and the dispatch. A reply may
     * be replaced by a response or a closure.
     *
     * @param  array<string, PromiseInterface|Closure>  $replies  modes|mode|runs|dispatch => reply
     */
    public static function fake(array $replies = []): void
    {
        $replies = [
            'modes' => Http::response(self::contents((string) json_encode(self::definitions())), 200, [InfraModeClient::ExpiryHeader => '2027-02-01 00:00:00 UTC']),
            'mode' => Http::response(self::contents("# Written by Actions\ninfra_mode = \"normal\"\n")),
            'runs' => Http::response(['total_count' => 1, 'workflow_runs' => [self::run()]]),
            'dispatch' => Http::response(null, 204),
            ...$replies,
        ];

        Http::fake([
            self::ApiRepo.'/contents/aws/terraform/infra-modes.json*' => $replies['modes'],
            self::ApiRepo.'/contents/aws/terraform/mode.auto.tfvars*' => $replies['mode'],
            self::ApiRepo.'/actions/workflows/'.self::Workflow.'/runs*' => $replies['runs'],
            self::ApiRepo.'/actions/workflows/'.self::Workflow.'/dispatches' => $replies['dispatch'],
        ]);
    }

    public static function dispatchesSent(): int
    {
        return count(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/dispatches')));
    }
}
