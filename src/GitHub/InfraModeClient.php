<?php

declare(strict_types=1);

namespace LaravelAwsOps\GitHub;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LaravelAwsOps\Contracts\SettingsStore;
use LaravelAwsOps\Support\ReadOutcome;
use Throwable;

/**
 * Every GitHub call of the Infra mode page, with the fine-grained token
 * held in the SettingsStore (key infra_mode.github_token): the mode
 * definitions and current mode (Contents, read), the infra workflow's runs
 * (Actions, read) and starting it with a mode (Actions, write; the only
 * write). Settings come from ops.infra_mode.github. Errors come back as
 * ReadOutcome::unavailable with a message that says what to fix; the token
 * never appears in one, and is only ever sent to an https api_url.
 */
final class InfraModeClient
{
    public const string TokenKey = 'infra_mode.github_token';

    public const string ApiVersion = '2022-11-28';

    public const string ExpiryHeader = 'github-authentication-token-expiration';

    /** Successful reads of the two files are kept this long. */
    public const int CacheSeconds = 60;

    public const string NoToken = 'No GitHub token: store a fine-grained token (Actions read/write, Contents read on the repository) under the settings key '.self::TokenKey.', e.g. app(LaravelAwsOps\Contracts\SettingsStore::class)->set(\''.self::TokenKey.'\', …).';

    public const string NotConfigured = 'Infra mode is not configured: set ops.infra_mode.github.repo (owner/name, OPS_GITHUB_REPO) and ops.infra_mode.github.workflow (OPS_GITHUB_INFRA_WORKFLOW).';

    public const string NotHttps = 'Infra mode is not available: ops.infra_mode.github.api_url (OPS_GITHUB_API_URL) must start with https://; the token is never sent elsewhere.';

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly Repository $config,
    ) {}

    public function hasToken(): bool
    {
        return $this->token() !== null;
    }

    /** A repository and a workflow are configured. */
    public function isConfigured(): bool
    {
        return $this->repo() !== '' && $this->workflow() !== '';
    }

    /**
     * Why nothing can be called (not configured, not https, no token), or
     * null when calls can go out.
     */
    public function unavailableReason(): ?string
    {
        return match (true) {
            ! $this->isConfigured() => self::NotConfigured,
            ! str_starts_with($this->apiUrl(), 'https://') => self::NotHttps,
            ! $this->hasToken() => self::NoToken,
            default => null,
        };
    }

    /**
     * @return ReadOutcome data: InfraModes|null (null: the file is not on the ref yet)
     */
    public function modes(bool $fresh = false): ReadOutcome
    {
        return $this->cachedFile('modes', $this->modesPath(), $fresh, fn (string $contents): InfraModes => InfraModes::fromJson($contents));
    }

    /**
     * @return ReadOutcome data: CurrentMode|null (null: the file is not on the ref)
     */
    public function currentMode(bool $fresh = false): ReadOutcome
    {
        return $this->cachedFile('mode', $this->modePath(), $fresh, fn (string $contents): CurrentMode => CurrentMode::fromTfvars($contents));
    }

    /**
     * The infra workflow's latest runs, newest first.
     *
     * @return ReadOutcome data: list<WorkflowRun>
     */
    public function runs(int $count = 5): ReadOutcome
    {
        return $this->call(function (PendingRequest $http) use ($count): ReadOutcome {
            $response = $http->get($this->workflowPath().'/runs', ['per_page' => $count]);

            if (! $response->successful()) {
                return ReadOutcome::unavailable($this->failure($response, 'the workflow runs'));
            }

            $runs = $response->json('workflow_runs');

            return ReadOutcome::ok(array_values(array_map(
                fn (array $run): WorkflowRun => WorkflowRun::fromApi($run),
                array_filter(is_array($runs) ? $runs : [], 'is_array'),
            )));
        });
    }

    /**
     * Starts the infra workflow on the ref with input mode (workflow_dispatch).
     *
     * @return ReadOutcome data: null
     */
    public function dispatch(string $mode): ReadOutcome
    {
        $outcome = $this->call(function (PendingRequest $http) use ($mode): ReadOutcome {
            $response = $http->post($this->workflowPath().'/dispatches', [
                'ref' => $this->ref(),
                'inputs' => ['mode' => $mode],
            ]);

            return $response->successful()
                ? ReadOutcome::ok(null)
                : ReadOutcome::unavailable($this->failure($response, 'the workflow dispatch'));
        });

        $this->forgetCache();

        return $outcome;
    }

    /**
     * When the token expires, as GitHub said on the last call with it
     * (header github-authentication-token-expiration); null if it never
     * expires or no call has been made with this token.
     */
    public function tokenExpiresAt(): ?CarbonImmutable
    {
        $token = $this->token();
        $value = $token === null ? null : Cache::get(self::expiryKey($token));

        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    public function forgetCache(): void
    {
        Cache::forget($this->cacheKey('modes'));
        Cache::forget($this->cacheKey('mode'));
    }

    /** owner/name, or "" when unset or not of that form. */
    public function repo(): string
    {
        $repo = $this->setting('repo');

        return preg_match('#\A[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+\z#', $repo) === 1 ? $repo : '';
    }

    public function ref(): string
    {
        $ref = $this->setting('ref');

        return $ref !== '' ? $ref : 'main';
    }

    /** The workflow file name or id, or "" when unset. */
    public function workflow(): string
    {
        return $this->setting('workflow');
    }

    public function modesPath(): string
    {
        return ltrim($this->setting('modes_path'), '/');
    }

    public function modePath(): string
    {
        return ltrim($this->setting('mode_path'), '/');
    }

    public function workflowUrl(): string
    {
        return 'https://github.com/'.$this->repo().'/actions/workflows/'.rawurlencode($this->workflow());
    }

    /**
     * @param  callable(string): (InfraModes|CurrentMode)  $parse
     */
    private function cachedFile(string $name, string $path, bool $fresh, callable $parse): ReadOutcome
    {
        $key = $this->cacheKey($name);

        if (! $fresh && $this->unavailableReason() === null && Cache::has($key)) {
            $cached = Cache::get($key);

            if ($cached === false || $cached instanceof InfraModes || $cached instanceof CurrentMode) {
                return ReadOutcome::ok($cached === false ? null : $cached);
            }
        }

        $outcome = $this->call(function (PendingRequest $http) use ($path, $parse): ReadOutcome {
            $response = $http->get('/repos/'.$this->repo().'/contents/'.$path, ['ref' => $this->ref()]);

            if ($response->status() === 404) {
                return ReadOutcome::ok(null);
            }

            if (! $response->successful()) {
                return ReadOutcome::unavailable($this->failure($response, $path));
            }

            $contents = base64_decode(str_replace(["\n", "\r"], '', (string) $response->json('content')), true);

            if ($contents === false) {
                return ReadOutcome::unavailable("GitHub returned {$path} in a form this page cannot read.");
            }

            try {
                return ReadOutcome::ok($parse($contents));
            } catch (InvalidArgumentException $exception) {
                return ReadOutcome::unavailable($exception->getMessage());
            }
        });

        if ($outcome->isOk()) {
            Cache::put($key, $outcome->data ?? false, self::CacheSeconds);
        }

        return $outcome;
    }

    /**
     * @param  callable(PendingRequest): ReadOutcome  $request
     */
    private function call(callable $request): ReadOutcome
    {
        $reason = $this->unavailableReason();
        $token = $this->token();

        if ($reason !== null || $token === null) {
            return ReadOutcome::unavailable($reason ?? self::NoToken);
        }

        $expiryKey = self::expiryKey($token);

        $http = Http::baseUrl(rtrim($this->apiUrl(), '/'))
            ->withToken($token)
            ->withHeaders(['X-GitHub-Api-Version' => self::ApiVersion, 'Accept' => 'application/vnd.github+json'])
            ->withoutRedirecting()
            ->connectTimeout(5)
            ->timeout(10)
            ->withResponseMiddleware(function ($response) use ($expiryKey) {
                $expiry = $response->getHeaderLine(self::ExpiryHeader);

                if ($expiry !== '') {
                    Cache::put($expiryKey, $expiry, now()->addDay());
                }

                return $response;
            });

        unset($token);

        try {
            return $request($http);
        } catch (ConnectionException) {
            return ReadOutcome::unavailable('GitHub could not be reached. Try again in a moment.');
        }
    }

    private function failure(Response $response, string $what): string
    {
        $message = $response->json('message');
        $detail = is_string($message) && $message !== '' ? ' GitHub said: '.mb_strimwidth($message, 0, 200, '…') : '';

        return match ($response->status()) {
            401 => 'GitHub refused the token (401): it is wrong, revoked or expired. Store a new one under the settings key '.self::TokenKey.'.',
            403 => "GitHub forbade reading or starting {$what} (403): the token needs Actions read/write and Contents read on {$this->repo()}, or the rate limit was hit.".$detail,
            404 => "GitHub has no {$what} (404): check the repository ({$this->repo()}) and workflow ({$this->workflow()}), and that the token can see them.",
            422 => "GitHub rejected {$what} (422).".$detail,
            default => "GitHub answered {$response->status()} for {$what}.".$detail,
        };
    }

    private function workflowPath(): string
    {
        return '/repos/'.$this->repo().'/actions/workflows/'.rawurlencode($this->workflow());
    }

    private function apiUrl(): string
    {
        return $this->setting('api_url');
    }

    private function cacheKey(string $name): string
    {
        return 'ops:infra-mode:'.$name.':'.hash('sha256', $this->apiUrl().'|'.$this->repo().'@'.$this->ref());
    }

    private static function expiryKey(#[\SensitiveParameter] string $token): string
    {
        return 'ops:infra-mode:token-expiry:'.substr(hash('sha256', $token), 0, 16);
    }

    private function setting(string $key): string
    {
        $value = $this->config->get('ops.infra_mode.github.'.$key);

        return is_string($value) ? trim($value) : '';
    }

    private function token(): ?string
    {
        $token = $this->settings->get(self::TokenKey);

        return is_string($token) && trim($token) !== '' ? trim($token) : null;
    }
}
