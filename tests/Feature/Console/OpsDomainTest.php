<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use LaravelAwsOps\Filament\Pages\Auth\SignIn;
use LaravelAwsOps\Http\Middleware\OpsHostOnly;
use LaravelAwsOps\Tests\Fixtures\User;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/*
| ops.console.domain set: the panel and the MFA routes answer only on that
| host, the host serves nothing else, and the console signs in on its own
| page there. Passkey sign-in on the console's domain is not part of the
| package (no usernameless ceremony on PasskeyVerifier).
*/

uses(InteractsWithConsole::class);

$domain = 'ops.example.test';

$url = static fn (string $path = ''): string => 'https://'.$domain.'/'.ltrim($path, '/');

$pass = static function (Request $request): string {
    $response = app(OpsHostOnly::class)->handle($request, static fn (): Response => new Response('passed'));

    return (string) $response->getContent();
};

/**
 * A wrong-password attempt's errors, to compare refusals with.
 *
 * @return array<string, list<string>>
 */
$wrongPasswordErrors = static function (User $user): array {
    $component = Livewire::test(SignIn::class)
        ->fillForm(['email' => $user->email, 'password' => 'not-the-password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email']);

    return $component->errors()->toArray();
};

beforeEach(function () use ($domain): void {
    $this->bootConsole(['ops.console.domain' => $domain]);
});

describe('domain binding', function () use ($domain, $url): void {
    it('binds the panel and the MFA routes to the console domain', function () use ($domain): void {
        $panel = Filament::getPanel('ops');

        expect($panel->getDomains())->toBe([$domain])
            ->and(Route::getRoutes()->getByName('filament.ops.pages.audit')?->getDomain())->toBe($domain)
            ->and(Route::getRoutes()->getByName('ops.console.mfa')?->getDomain())->toBe($domain)
            ->and(Route::getRoutes()->getByName('ops.console.step-up.passkey')?->getDomain())->toBe($domain)
            ->and($panel->getLoginUrl())->toEndWith($domain.'/ops/login');
    });

    it('answers 404 for the console paths on any other host', function (string $path): void {
        $this->actingAsVerifiedOperator();

        $this->get('http://app.example.test/'.$path)->assertNotFound();
    })->with(['ops', 'ops/audit', 'ops/queues', 'ops-mfa', 'ops/login']);

    it('sends a guest on the console domain to the console sign-in page', function () use ($url): void {
        $this->get($url('ops'))->assertRedirect($url('ops/login'));
        $this->get($url('ops/audit'))->assertRedirect($url('ops/login'));
        $this->get($url('ops-mfa'))->assertRedirect($url('ops/login'));
    });

    it('opens the panel on the console domain after sign-in and MFA', function () use ($url): void {
        $this->actingAsVerifiedOperator();

        $this->get($url('ops/audit'))->assertOk()->assertSee('Audit');
    });

    it('asks for MFA on the console domain', function () use ($url): void {
        $this->actingAs($this->operator());

        $this->get($url('ops/audit'))->assertRedirect($url('ops-mfa'));
    });

    it('points to the panel on its domain', function () use ($domain): void {
        expect(ConsolePanelProvider::consoleUrl())->toBe('https://'.$domain.'/ops');
    });
});

describe('the console host', function () use ($url, $pass): void {
    beforeEach(function (): void {
        Route::get('anything-else', static fn (): string => 'host page');
        Route::get('up', static fn (): string => 'healthy');
    });

    it('sends the bare host to the panel', function () use ($url): void {
        $this->get($url('/'))->assertRedirect($url('ops'));

        $this->actingAsVerifiedOperator();
        $this->get($url('/'))->assertRedirect($url('ops'));
    });

    it('serves nothing but the panel', function (string $method, string $path) use ($url): void {
        $this->actingAsVerifiedOperator();

        $this->call($method, $url($path))->assertNotFound();
    })->with([
        'home by POST' => ['POST', '/'],
        'a host route' => ['GET', 'anything-else'],
        'a host API' => ['POST', 'api/orders'],
        'look-alike path' => ['GET', 'opsx'],
        'look-alike mfa path' => ['GET', 'ops-mfax'],
    ]);

    it('still answers the health check', function () use ($url): void {
        $this->get($url('up'))->assertOk()->assertSee('healthy');
    });

    it('lets through the panel paths and Livewire\'s endpoints', function (string $path) use ($url, $pass): void {
        $path = $path === 'livewire update' ? ltrim(EndpointResolver::updatePath(), '/') : $path;

        expect($pass(Request::create($url($path), 'POST')))->toBe('passed');
    })->with([
        'ops',
        'ops/audit',
        'ops/horizon/api/stats',
        'ops-mfa',
        'ops-mfa/step-up/passkey',
        'livewire update',
    ]);

    it('matches the console host without regard to case', function (): void {
        $this->get('https://OPS.Example.TEST/anything-else')->assertNotFound();
    });

    it('leaves other hosts alone', function () use ($pass): void {
        $this->get('http://app.example.test/anything-else')->assertOk()->assertSee('host page');

        expect($pass(Request::create('http://app.example.test/api/orders', 'POST')))->toBe('passed');
    });

    it('refuses the rest before routing', function () use ($url, $pass): void {
        $pass(Request::create($url('no-route-at-all'), 'GET'));
    })->throws(NotFoundHttpException::class);
});

it('follows a custom path', function () use ($domain, $url, $pass): void {
    $this->bootConsole(['ops.console.domain' => $domain, 'ops.console.path' => 'admin/ops']);

    expect(OpsHostOnly::allowedPaths())->toContain('admin/ops', 'admin/ops/*', 'admin/ops-mfa', 'admin/ops-mfa/*')
        ->and($pass(Request::create($url('admin/ops-mfa'), 'POST')))->toBe('passed')
        ->and($pass(Request::create($url('admin/ops/audit'), 'GET')))->toBe('passed');

    expect(fn (): string => $pass(Request::create($url('ops-mfa'), 'GET')))->toThrow(NotFoundHttpException::class);

    $this->get($url('/'))->assertRedirect($url('admin/ops'));
});

it('pushes OpsHostOnly only with a domain', function (): void {
    expect(app(HttpKernelContract::class)->hasMiddleware(OpsHostOnly::class))->toBeTrue();

    $this->bootConsole();

    expect(app(HttpKernelContract::class)->hasMiddleware(OpsHostOnly::class))->toBeFalse();
});

describe('sign-in on the console domain', function () use ($url, $wrongPasswordErrors): void {
    beforeEach(function (): void {
        Filament::setCurrentPanel('ops');
    });

    it('renders the console sign-in page on its domain', function () use ($url): void {
        $this->get($url('ops/login'))->assertOk()->assertSee('password');
    });

    it('signs in an operator with a password, then asks for MFA', function () use ($url): void {
        $user = $this->operator();
        $user->forceFill(['password' => bcrypt('password')])->save();

        Livewire::test(SignIn::class)
            ->fillForm(['email' => $user->email, 'password' => 'password'])
            ->call('authenticate')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $this->assertAuthenticatedAs($user);

        $this->get($url('ops/audit'))->assertRedirect($url('ops-mfa'));
    });

    it('refuses a user without view at sign-in with the wrong-password error', function () use ($wrongPasswordErrors): void {
        $user = $this->operator(['infra_ops.operate']);
        $user->forceFill(['password' => bcrypt('password')])->save();
        $wrong = $wrongPasswordErrors($user);

        $component = Livewire::test(SignIn::class)
            ->fillForm(['email' => $user->email, 'password' => 'password'])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        expect($component->errors()->toArray())->toBe($wrong);
        $this->assertGuest();
    });

    it('signs out again, regenerating the session, a user who loses view while signing in', function () use ($wrongPasswordErrors): void {
        $user = $this->operator([]);
        $user->forceFill(['password' => bcrypt('password')])->save();
        $wrong = $wrongPasswordErrors($user);

        // View until the guard signs the user in, then none.
        $view = true;
        Gate::define('infra_ops.view', static function () use (&$view): bool {
            return $view;
        });
        Event::listen(Login::class, static function () use (&$view): void {
            $view = false;
        });
        $before = session()->getId();

        $component = Livewire::test(SignIn::class)
            ->fillForm(['email' => $user->email, 'password' => 'password'])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);

        expect($component->errors()->toArray())->toBe($wrong)
            ->and(session()->getId())->not->toBe($before);
        $this->assertGuest();
    });
});
