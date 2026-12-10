<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Ops: two-factor check</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #f4f4f5; color: #18181b; margin: 0; }
        main { max-width: 26rem; margin: 6rem auto; background: #fff; border-radius: .75rem; padding: 2rem; box-shadow: 0 1px 3px rgba(0,0,0,.1); }
        h1 { font-size: 1.25rem; margin: 0 0 1rem; }
        p { line-height: 1.5; }
        input { width: 100%; box-sizing: border-box; font-size: 1.5rem; letter-spacing: .3em; padding: .5rem; border: 1px solid #d4d4d8; border-radius: .5rem; }
        button { margin-top: 1rem; width: 100%; padding: .65rem; font-size: 1rem; background: #dc2626; color: #fff; border: 0; border-radius: .5rem; cursor: pointer; }
        .error { color: #b91c1c; }
        button.secondary { background: #fff; color: #18181b; border: 1px solid #d4d4d8; }
        .or { text-align: center; color: #71717a; margin: 1rem 0 0; }
    </style>
</head>
<body>
<main>
    <h1>Ops</h1>
    @if ($enrolled)
        @if ($hasTotp)
            <p>Enter the six-digit code from your authenticator app.</p>
            <form method="POST" action="{{ route('ops.console.mfa.verify') }}">
                @csrf
                <input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="16" autofocus required aria-label="Authentication code">
                @error('code')
                    <p class="error">{{ $message }}</p>
                @enderror
                <button type="submit">Continue</button>
            </form>
        @endif
        @if ($hasPasskey)
            @if ($hasTotp)
                <p class="or">or</p>
            @else
                <p>Confirm with your passkey (fingerprint, face or device PIN).</p>
            @endif
            <button type="button" class="secondary" id="opsPasskeyButton">Use a passkey</button>
            <p class="error" id="opsPasskeyError" hidden></p>
            @include('ops::partials.passkey-script')
            <script>
                document.getElementById('opsPasskeyButton').addEventListener('click', async function () {
                    const error = document.getElementById('opsPasskeyError');
                    error.hidden = true;
                    this.disabled = true;

                    const result = await window.opsPasskey(@js(route('ops.console.mfa.passkey.options')), @js(route('ops.console.mfa.passkey')));
                    this.disabled = false;

                    if (result.ok && result.payload.callback) {
                        window.location.href = result.payload.callback;
                        return;
                    }

                    error.textContent = (result.payload && result.payload.message) || 'The passkey could not be verified.';
                    error.hidden = false;
                });
            </script>
        @endif
    @else
        <p class="error">The ops console needs two-factor authentication.</p>
        <p>
            Enrol a second factor (an authenticator app or a passkey) in the host app,
            then come back to <a href="{{ \LaravelAwsOps\Filament\ConsolePanelProvider::consoleUrl() }}">the console</a>.
        </p>
    @endif
</main>
</body>
</html>
