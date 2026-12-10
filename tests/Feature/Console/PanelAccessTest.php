<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Contracts\Integrations;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Http\Middleware\AuthenticateOperator;
use LaravelAwsOps\Tests\Fixtures\User;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;

uses(InteractsWithConsole::class);

it('registers the ops panel at the configured path', function (): void {
    $this->bootConsole();

    expect(Filament::getPanel('ops')->getPath())->toBe('ops')
        ->and($this->routeUris())->toContain('ops')->toContain('ops/audit')->toContain('ops-mfa');

    $this->bootConsole(['ops.console.path' => 'admin/ops']);

    expect(Filament::getPanel('ops')->getPath())->toBe('admin/ops')
        ->and($this->routeUris())->toContain('admin/ops')->toContain('admin/ops/audit')->toContain('admin/ops-mfa')
        ->not->toContain('ops/audit');
});

it('sends a guest to the host\'s login route, or 401 without one', function (): void {
    $this->bootConsole();

    $this->get('/ops')->assertStatus(401);
    $this->get('/ops/audit')->assertStatus(401);

    Route::get('login', static fn (): string => 'sign in')->name('login');
    Route::getRoutes()->refreshNameLookups();

    $this->get('/ops')->assertRedirect(url('login'));
});

it('answers on any host without a sign-in page of its own while no domain is set', function (): void {
    $this->bootConsole();
    $this->actingAsVerifiedOperator();

    expect(Filament::getPanel('ops')->getLoginUrl())->toBeNull()
        ->and(AuthenticateOperator::signInUrl())->toBeNull();

    $this->followingRedirects()->get('http://other.test/ops')->assertOk()->assertSee('Audit');
});

it('refuses a signed-in user without the view ability', function (): void {
    $this->bootConsole();
    $this->actingAs($this->operator([]));

    $this->get('/ops')->assertForbidden();
    $this->get('/ops/audit')->assertForbidden();
});

it('refuses operate and artisan without view', function (): void {
    $this->bootConsole();
    $this->actingAsVerifiedOperator(['infra_ops.operate', 'infra_ops.artisan']);

    $this->get('/ops')->assertForbidden();
    $this->get('/ops/audit')->assertForbidden();
});

it('opens the panel to a user with view and this session\'s MFA check', function (): void {
    $this->bootConsole();
    $user = $this->actingAsVerifiedOperator();

    expect($user)->toBeInstanceOf(User::class)
        ->and($user)->not->toBeInstanceOf(FilamentUser::class);

    $this->get('/ops')->assertRedirect(url('/ops/self/nodes'));
    $this->followingRedirects()->get('/ops')->assertOk()->assertSee('Audit');
});

it('registers the console link once with the console URL', function (): void {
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

    $this->bootConsole();

    expect($integrations->links)->toBe(['http://localhost/ops'])
        ->and(ConsolePanelProvider::consoleUrl())->toBe('http://localhost/ops');
});

it('shows a help link only when Integrations returns one', function (): void {
    $this->bootConsole();
    $this->actingAsVerifiedOperator();

    $this->get('/ops/audit')->assertOk()->assertDontSee('help.example.test')->assertDontSee('>Help</a>', false);

    $pages = [];
    app()->instance(Integrations::class, new class($pages) implements Integrations
    {
        /** @param  list<string>  $pages */
        public function __construct(public array &$pages) {}

        public function registerConsoleLink(string $consoleUrl): void {}

        public function helpUrl(string $page): ?string
        {
            $this->pages[] = $page;

            return 'https://help.example.test/'.$page;
        }
    });

    $this->get('/ops/audit')->assertOk()->assertSee('href="https://help.example.test/Audit"', false)->assertSee('>Help</a>', false);

    expect($pages)->toContain('Audit');
});

it('never renders a help link that is not http or https', function (): void {
    $this->bootConsole();
    $this->actingAsVerifiedOperator();

    app()->instance(Integrations::class, new class implements Integrations
    {
        public function registerConsoleLink(string $consoleUrl): void {}

        public function helpUrl(string $page): ?string
        {
            return 'javascript:alert(1)';
        }
    });

    $this->get('/ops/audit')->assertOk()->assertDontSee('javascript:alert(1)', false)->assertDontSee('>Help</a>', false);
});
