{{--
    "Confirm with passkey" for a step-up before a write. On success the
    document receives an `ops-stepped-up` event; the page can refresh.
--}}
@include('ops::partials.passkey-script')
<div class="ops-step-up-passkey">
    <button type="button" data-ops-step-up-passkey>Confirm with passkey</button>
    <p class="error" data-ops-step-up-error hidden></p>
</div>
@once
<script>
    document.addEventListener('click', async function (event) {
        const button = event.target.closest('[data-ops-step-up-passkey]');
        if (!button) {
            return;
        }

        const error = button.parentElement.querySelector('[data-ops-step-up-error]');
        error.hidden = true;
        button.disabled = true;

        const result = await window.opsPasskey(@js(route('ops.console.step-up.passkey.options')), @js(route('ops.console.step-up.passkey')));
        button.disabled = false;

        if (result.ok) {
            document.dispatchEvent(new CustomEvent('ops-stepped-up', { detail: { method: 'passkey' } }));
            return;
        }

        error.textContent = (result.payload && result.payload.message) || 'The passkey could not be verified.';
        error.hidden = false;
    });
</script>
@endonce
