<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LaravelAwsOps\Filament\Pages\Cache;
use LaravelAwsOps\Filament\Pages\Database;
use LaravelAwsOps\Filament\Pages\Queues;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\CacheFixtures;
use LaravelAwsOps\Tests\Support\InteractsWithFleet;
use LaravelAwsOps\Tests\Support\IsolationFixtures;
use Livewire\Livewire;

// The same page for this console (in-process) and for a paired app (over
// its signed agent API) shows the same app state: both read one app here,
// so every difference would come from the connection.

uses(InteractsWithFleet::class);

$boot = static function (): void {
    $test = test();
    $test->bootFleet(['app.name' => 'Console Self']);
    $test->useTwoAwsApps();
    $test->routeAws(IsolationFixtures::routes());
    $test->fakeRedis(CacheFixtures::redisInfo(400));
    Queue::fake();

    Schema::create('failed_jobs', static function (Blueprint $table): void {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });
    config()->set('queue.failed', ['driver' => 'database-uuids', 'database' => config('database.default'), 'table' => 'failed_jobs']);
    app()->forgetInstance('queue.failer');

    foreach (['App\Jobs\Ship', 'App\Jobs\Invoice'] as $job) {
        app('queue.failer')->log('sync', 'default', (string) json_encode(['uuid' => (string) Str::uuid(), 'displayName' => $job, 'job' => 'x', 'data' => ['secret' => 'payload-value']]), new RuntimeException('message-with-a-secret'));
    }

    $test->registerApp($test->member(), 'portal', ['read']);
    $test->actingAsVerifiedOperator();
    Filament::setCurrentPanel('ops');
};

/** The outer HTML of the page's data-ops-app-state element, with the app's name and key replaced. */
$appState = static function (string $html, string $section, string $name, string $key): string {
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
    libxml_clear_errors();
    $node = (new DOMXPath($document))->query("//*[@data-ops-app-state='{$section}']")->item(0);

    expect($node)->not->toBeNull();

    return str_replace([$name, $key], ['{app-name}', '{app-key}'], (string) $document->saveHTML($node));
};

it('shows the same app state for this console and a paired app', function (string $page, string $section, string $read) use ($boot, $appState): void {
    $boot();

    $self = Livewire::test($page, ['app' => 'self']);
    $selfOutcome = $self->instance()->{$read}();
    $selfHtml = $appState($self->html(), $section, 'Console Self', 'self');

    $portal = Livewire::test($page, ['app' => 'portal']);
    $portalOutcome = $portal->instance()->{$read}();
    $portalHtml = $appState($portal->html(), $section, 'Portal', 'portal');

    expect($this->member()->paths)->toContain('/ops-agent/v1/'.$section)
        ->and($selfOutcome->isOk())->toBeTrue()
        ->and($portalOutcome->state)->toBe($selfOutcome->state)
        ->and($portalOutcome->data)->toBe($selfOutcome->data)
        ->and($portalHtml)->toBe($selfHtml)
        ->and($selfHtml)->toContain('{app-name}')
        ->and($selfHtml)->not->toContain('payload-value')
        ->and($selfHtml)->not->toContain('message-with-a-secret');
})->with([
    'Queues' => [Queues::class, 'queues', 'appQueues'],
    'Cache' => [Cache::class, 'cache', 'appCache'],
    'Database' => [Database::class, 'database', 'appDatabase'],
]);

it('shows the queues and failed jobs read through the connection', function () use ($boot): void {
    $boot();

    Livewire::test(Queues::class, ['app' => 'portal'])
        ->assertSee(['Queues on Portal', 'Failed jobs: 2', 'App\Jobs\Ship', 'App\Jobs\Invoice', 'RuntimeException'])
        ->assertDontSee(['payload-value', 'message-with-a-secret']);
});

it('shows an unreachable app as its own state and still renders the AWS mapping', function () use ($boot): void {
    $boot();
    $config = AwsAppsFixture::twoApps();
    $config['apps']['portal'] = $config['apps']['platform'];
    $this->useAwsConfig($config);
    $this->fakeRedis(['llen rho_database_queues:default' => 17]);
    $this->member()->unreachable = true;

    Livewire::test(Queues::class, ['app' => 'portal'])
        ->assertSee('Could not reach Portal within 2 s.')
        ->assertSee(['Queue depths (Redis, AWS mapping)', 'RHO', '17']);
});

it('embeds Horizon for this console only', function () use ($boot): void {
    Requirements::detectHorizonUsing(static fn (): bool => true);
    $boot();

    Livewire::test(Queues::class, ['app' => 'self'])
        ->assertSeeHtml('<iframe');

    Livewire::test(Queues::class, ['app' => 'portal'])
        ->assertDontSeeHtml('<iframe')
        ->assertSeeHtml('Horizon is embedded for this console\'s own app only.');
});
