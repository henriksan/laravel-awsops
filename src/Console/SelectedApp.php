<?php

declare(strict_types=1);

namespace LaravelAwsOps\Console;

use Illuminate\Contracts\Session\Session;
use LaravelAwsOps\Models\OpsApp;
use Throwable;

/**
 * The app a console request is about, by registry key ('self' is this
 * console). Request-scoped: an app-scoped page selects the key its URL
 * names; global pages never select, so key() stays null there. The
 * operator's session only remembers the last app for links and the
 * switcher; it never selects one by itself.
 */
final class SelectedApp
{
    public const string SessionKey = 'ops.selected_app';

    private ?string $key = null;

    private ?OpsApp $row = null;

    private bool $rowLoaded = false;

    private ?string $remembered = null;

    public function select(string $key): void
    {
        if ($key !== $this->key) {
            $this->row = null;
            $this->rowLoaded = false;
        }

        $this->key = $key;
    }

    public function key(): ?string
    {
        return $this->key;
    }

    /** The selected app's registry row, or null for none, self or a missing one. */
    public function row(): ?OpsApp
    {
        if ($this->rowLoaded) {
            return $this->row;
        }

        $this->rowLoaded = true;
        $this->row = $this->key === null || $this->key === OpsApp::SelfKey ? null : self::find($this->key);

        return $this->row;
    }

    public function exists(string $key): bool
    {
        if ($key === OpsApp::SelfKey) {
            return true;
        }

        if (in_array($key, OpsApp::RouteReservedKeys, true)) {
            return false;
        }

        return ($this->key === $key ? $this->row() : self::find($key)) !== null;
    }

    public function remember(string $key): void
    {
        try {
            $this->session()?->put(self::SessionKey, $key);
            $this->remembered = null;
        } catch (Throwable) {
            // Remembering is a convenience: never break the page.
        }
    }

    /** The last app the operator chose when it still exists, else self. */
    public function remembered(): string
    {
        if ($this->remembered !== null) {
            return $this->remembered;
        }

        $value = null;

        try {
            $value = $this->session()?->get(self::SessionKey);
        } catch (Throwable) {
            $value = null;
        }

        return $this->remembered = is_string($value) && $value !== '' && $this->exists($value) ? $value : OpsApp::SelfKey;
    }

    private function session(): ?Session
    {
        try {
            $request = request();

            return $request->hasSession() ? $request->session() : null;
        } catch (Throwable) {
            // Console commands and queue workers have no session.
            return null;
        }
    }

    private static function find(string $key): ?OpsApp
    {
        try {
            $row = OpsApp::query()->where('key', $key)->first();
        } catch (Throwable) {
            // No registry table (yet): no paired apps.
            return null;
        }

        return $row instanceof OpsApp ? $row : null;
    }
}
