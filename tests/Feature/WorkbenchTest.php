<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use LaravelAwsOps\Filament\Pages\Fleet;
use LaravelAwsOps\Security\OperatorMfa;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use LaravelAwsOps\Tests\Support\PackageFiles;
use Livewire\Livewire;
use Workbench\App\Models\User;
use Workbench\App\Providers\WorkbenchServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

// The demo workbench behind docs/images (testbench.yaml): its provider does
// nothing outside the local environment, its sign-in answers loopback
// clients only and redirects inside the console only, and every outbound
// call it makes is faked.

uses(InteractsWithConsole::class);

/** Boot the console, switch to the local environment, register the workbench provider and seed the demo. */
$bootLocal = static function (): User {
    test()->bootConsole(['session.driver' => 'array', 'cache.default' => 'array']);
    app()['env'] = 'local';
    app()->register(WorkbenchServiceProvider::class);
    (new DemoSeeder)->run();

    return User::query()->where('email', WorkbenchServiceProvider::OperatorEmail)->firstOrFail();
};

it('registers no demo login outside the local environment', function (): void {
    $this->rebootWith(console: true, providers: [WorkbenchServiceProvider::class]);

    expect(app()->environment())->toBe('testing');

    $this->get('/workbench/login')->assertNotFound();
    $this->assertGuest();
});

it('refuses a non-loopback client', function () use ($bootLocal): void {
    $bootLocal();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])
        ->get('/workbench/login?to=/ops/nodes')
        ->assertForbidden();
    $this->assertGuest();
});

it('signs in the demo operator with MFA confirmed and redirects inside the console only', function () use ($bootLocal): void {
    $user = $bootLocal();

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->get('/workbench/login?to=/ops/nodes')
        ->assertRedirect('/ops/nodes');

    $this->assertAuthenticatedAs($user);
    expect(session(OperatorMfa::SessionKey)['user_id'] ?? null)->toBe($user->getAuthIdentifier())
        ->and(app(OperatorMfa::class)->isVerified($user))->toBeTrue();

    foreach (['https://evil.test/x', '//evil.test', '/ops/../x', '/opsx', '/other'] as $to) {
        $this->withServerVariables(['REMOTE_ADDR' => '::1'])
            ->get('/workbench/login?to='.rawurlencode($to))
            ->assertRedirect('/ops');
    }
});

it('no shipped file references the workbench', function (): void {
    $offending = PackageFiles::matching(
        PackageFiles::phpFiles(['src', 'config', 'routes', 'resources', 'database']),
        '/Workbench\\\\/',
    );

    expect($offending)->toBe([], 'Workbench\\ referenced in: '.implode(', ', $offending));
});

it('fakes every outbound call', function () use ($bootLocal): void {
    $user = $bootLocal();
    $this->actingAs($user)->withSession([
        OperatorMfa::SessionKey => ['user_id' => $user->getAuthIdentifier(), 'at' => now()->getTimestamp()],
    ]);
    Filament::setCurrentPanel('ops');

    $this->get(Fleet::getUrl())->assertOk();

    $page = Livewire::test(Fleet::class)->call('load')->call('loadAlarms');
    $rows = collect($page->get('rows'))->keyBy('key');

    expect($rows['rho']['reach'])->toBe('ok')
        ->and($rows['shop']['reach'])->toBe('ok')
        ->and($rows['shop']['openAlarms'])->toBe(2);

    $hosts = collect(Http::recorded())->map(fn (array $pair): string => (string) parse_url($pair[0] instanceof ClientRequest ? $pair[0]->url() : '', PHP_URL_HOST))->unique()->sort()->values()->all();

    expect($hosts)->toBe(['rho.example.test', 'shop.example.test']);
});
