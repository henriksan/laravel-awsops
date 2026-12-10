<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages\Apm;

use Closure;
use LaravelAwsOps\Apm\ApmQuery;
use LaravelAwsOps\Apm\ApmRange;
use LaravelAwsOps\Apm\ApmScope;
use LaravelAwsOps\Contracts\AppConnection;
use LaravelAwsOps\Filament\Concerns\ScopedToApp;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Filament\Pages\OpsPage;
use LaravelAwsOps\Support\ReadOutcome;
use Livewire\Attributes\Url;

/**
 * Base of the "Application" pages: NightOwl's telemetry of one app, one of
 * its environments over one range, all in the URL so a view can be linked.
 * Per app at {path}/{app}/application…; every read goes through the
 * selected app's AppConnection (this console in-process, a paired app over
 * its signed agent API with scope apm), never through the console's own
 * NightOwl for a paired app. The environments and whether APM and issue
 * status are configured come from that app's APM context. Reads only; not
 * audited per view like the AWS pages.
 */
abstract class ApmPage extends OpsPage
{
    use ScopedToApp;

    protected static string|\UnitEnum|null $navigationGroup = 'Application';

    #[Url]
    public ?string $environment = null;

    #[Url]
    public ?string $range = null;

    /** The selected app's APM context, per request (never sent to the browser). */
    protected ?ReadOutcome $apmContextOutcome = null;

    /** The key of the app $apmContextOutcome belongs to. */
    protected ?string $apmContextApp = null;

    /**
     * The pickers show what the page shows: a missing or unknown
     * environment or range in the query string becomes the default it
     * falls back to. Left as asked while the app's context is unavailable.
     */
    public function mount(): void
    {
        // Livewire runs the trait's mount hook in no fixed order: this page's
        // app is checked and selected before its context is read.
        $this->resolveScopedApp();

        if (! $this->apmContext()->isOk()) {
            return;
        }

        $scope = $this->scope();
        $this->environment = $scope->environment;
        $this->range = $scope->range->value;
    }

    /**
     * The selected app's APM context: {environments, configured,
     * issue_status}; unavailable when it has no app or names no
     * environments.
     */
    public function apmContext(): ReadOutcome
    {
        $connection = $this->connection();

        if ($this->apmContextOutcome !== null && $this->apmContextApp === $connection?->key()) {
            return $this->apmContextOutcome;
        }

        $this->apmContextApp = $connection?->key();

        if ($connection === null) {
            return $this->apmContextOutcome = ReadOutcome::unavailable('There is no such app.');
        }

        $context = $connection->apmContext();

        if ($context->isOk() && ! self::namesEnvironments($context->data)) {
            $context = ReadOutcome::unavailable("{$connection->name()} did not say which APM environments it has.");
        }

        return $this->apmContextOutcome = $context;
    }

    public function scope(): ApmScope
    {
        return ApmScope::fromInputAmong($this->environmentOptions() ?: [$this->fallbackEnvironment()], $this->environment, $this->range);
    }

    /** @return array<string, string> */
    public function rangeOptions(): array
    {
        return ApmRange::options();
    }

    /**
     * The selected app's environments, or none while its context is unavailable.
     *
     * @return list<string>
     */
    public function environmentOptions(): array
    {
        $context = $this->apmContext();

        return $context->isOk() ? array_values($context->data['environments']) : [];
    }

    public function isApmConfigured(): bool
    {
        $context = $this->apmContext();

        return $context->isOk() && ($context->data['configured'] ?? null) === true;
    }

    /**
     * The query string that keeps this page's environment and range on a link.
     *
     * @return array{environment: string, range: string}
     */
    public function linkScope(): array
    {
        $scope = $this->scope();

        return ['environment' => $scope->environment, 'range' => $scope->range->value];
    }

    /**
     * One APM read of the selected app under this page's scope; the
     * context's outcome while that is unavailable.
     *
     * @param  Closure(AppConnection, ApmQuery): ReadOutcome  $read
     */
    protected function apmRead(Closure $read): ReadOutcome
    {
        $connection = $this->connection();

        if ($connection === null) {
            return ReadOutcome::unavailable('There is no such app.');
        }

        $context = $this->apmContext();

        if (! $context->isOk()) {
            return $context;
        }

        return $read($connection, ApmQuery::of($this->scope()));
    }

    /**
     * @param  class-string<ApmPage>  $page
     * @param  array<string, scalar>  $parameters
     */
    protected static function urlTo(string $page, array $parameters = []): string
    {
        return $page::getUrl($parameters, panel: ConsolePanelProvider::PanelId);
    }

    /** Only to render while the context is unavailable: the URL's environment, cut, else production. */
    private function fallbackEnvironment(): string
    {
        $environment = mb_substr((string) $this->environment, 0, 128);

        return $environment !== '' ? $environment : 'production';
    }

    /** Whether a context names a non-empty list of 1–128-character environments. */
    private static function namesEnvironments(mixed $data): bool
    {
        $environments = is_array($data) ? ($data['environments'] ?? null) : null;

        if (! is_array($environments) || $environments === [] || ! array_is_list($environments)) {
            return false;
        }

        foreach ($environments as $environment) {
            if (! is_string($environment) || $environment === '' || mb_strlen($environment) > 128) {
                return false;
            }
        }

        return true;
    }
}
