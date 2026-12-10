<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Closure;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

/**
 * An AWS handler for pages that read on every render (Livewire actions
 * render again after each step): replies by command name, as often as
 * asked, and records every command sent. A command without a route fails
 * loudly.
 */
final class AwsRouter
{
    /** @var list<array{name: string, args: array<string, mixed>, endpoint: string}> the endpoint is the request host's first label (ecs, monitoring, sts, …) */
    public array $sent = [];

    /**
     * @param  array<string, array<string, mixed>|Throwable|(Closure(array<string, mixed>): (array<string, mixed>|Throwable))>  $routes
     */
    public function __construct(private array $routes) {}

    /**
     * @param  array<string, mixed>|Throwable|(Closure(array<string, mixed>): (array<string, mixed>|Throwable))  $reply
     */
    public function route(string $command, array|Throwable|Closure $reply): self
    {
        $this->routes[$command] = $reply;

        return $this;
    }

    public function __invoke(CommandInterface $command, RequestInterface $request): mixed
    {
        $name = $command->getName();
        $args = array_filter($command->toArray(), fn (string $key): bool => ! str_starts_with($key, '@'), ARRAY_FILTER_USE_KEY);
        $this->sent[] = ['name' => $name, 'args' => $args, 'endpoint' => explode('.', $request->getUri()->getHost())[0]];

        if (! array_key_exists($name, $this->routes)) {
            throw new RuntimeException("No AWS route for {$name}.");
        }

        $reply = $this->routes[$name];

        if ($reply instanceof Closure) {
            $reply = $reply($args);
        }

        return (new MockHandler([$reply instanceof Throwable ? $reply : new Result($reply)]))($command, $request);
    }

    /**
     * @return list<array<string, mixed>> the arguments of each $command sent, in order
     */
    public function calls(string $command): array
    {
        return array_values(array_map(fn (array $sent): array => $sent['args'], array_filter($this->sent, fn (array $sent): bool => $sent['name'] === $command)));
    }
}
