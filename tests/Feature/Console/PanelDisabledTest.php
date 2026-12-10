<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use LaravelAwsOps\Contracts\Integrations;
use LaravelAwsOps\Tests\Fixtures\User;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;

uses(InteractsWithConsole::class);

it('registers no panel and no console route while the console is off', function (): void {
    $this->rebootWith(agent: true);

    $filamentLoaded = class_exists(Filament::class, false) && app()->bound('filament');

    expect($filamentLoaded ? Filament::getPanel('ops') : null)->toBeNull()
        ->and(preg_grep('#^ops(/|$)#', $this->routeUris()))->toBe([])
        ->and(preg_grep('#^ops-mfa#', $this->routeUris()))->toBe([]);
});

it('answers 404 on /ops and /ops-mfa while off, even for a user holding every ability', function (): void {
    $this->rebootWith();
    $this->createUsersTable();
    $user = User::query()->create(['name' => 'Ada Operator', 'email' => 'ops@example.test']);
    Gate::before(static fn (): bool => true);

    $this->actingAs($user);

    $this->get('/ops')->assertNotFound();
    $this->get('/ops/audit')->assertNotFound();
    $this->get('/ops-mfa')->assertNotFound();
    $this->post('/ops-mfa', ['code' => '123456'])->assertNotFound();
    $this->post('/ops-mfa/step-up/passkey')->assertNotFound();
});

it('registers no ops view namespace while off', function (): void {
    $this->rebootWith(agent: true);

    expect(view()->exists('ops::mfa-challenge'))->toBeFalse();
});

it('registers no console link while off', function (): void {
    $integrations = new class implements Integrations
    {
        /** @var list<string> */
        public array $links = [];

        public function registerConsoleLink(string $consoleUrl): void
        {
            $this->links[] = $consoleUrl;
        }

        public function helpUrl(string $page): ?string
        {
            return null;
        }
    };
    $this->bindBeforeBoot(Integrations::class, $integrations);

    $this->rebootWith(agent: true);

    expect(app(Integrations::class))->toBe($integrations)
        ->and($integrations->links)->toBe([]);
});
