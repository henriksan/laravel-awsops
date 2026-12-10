{{--
    window.opsPasskey(optionsUrl, verifyUrl): asks the server for request
    options, runs navigator.credentials.get() and posts the assertion back.
    Resolves to { ok, status, payload }. Shared by the console's MFA challenge and
    the step-up "Confirm with passkey" button.
--}}
@once
<script>
    (function () {
        function bufferToBase64Url(buffer) {
            const bytes = new Uint8Array(buffer);
            let binary = '';
            for (let i = 0; i < bytes.byteLength; i++) {
                binary += String.fromCharCode(bytes[i]);
            }
            return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
        }

        function base64ToBuffer(value) {
            const base64 = value.replace(/-/g, '+').replace(/_/g, '/');
            const padded = base64 + '=='.slice(0, (4 - (base64.length % 4)) % 4);
            const binary = atob(padded);
            const bytes = new Uint8Array(binary.length);
            for (let i = 0; i < binary.length; i++) {
                bytes[i] = binary.charCodeAt(i);
            }
            return bytes.buffer;
        }

        async function post(url, body) {
            return fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': @js(csrf_token()),
                },
                body: JSON.stringify(body),
            });
        }

        window.opsPasskey = async function (optionsUrl, verifyUrl) {
            if (!window.PublicKeyCredential) {
                return { ok: false, status: 0, payload: { message: 'This browser does not support passkeys.' } };
            }

            const optionsResponse = await post(optionsUrl, {});

            if (!optionsResponse.ok) {
                return { ok: false, status: optionsResponse.status, payload: { message: 'Could not start the passkey check.' } };
            }

            const publicKey = await optionsResponse.json();
            publicKey.challenge = base64ToBuffer(publicKey.challenge);
            publicKey.allowCredentials = (publicKey.allowCredentials || []).map((credential) => ({ ...credential, id: base64ToBuffer(credential.id) }));

            let credential;
            try {
                credential = await navigator.credentials.get({ publicKey });
            } catch (error) {
                return { ok: false, status: 0, payload: { message: 'The passkey check was cancelled or failed on this device.' } };
            }

            if (!credential) {
                return { ok: false, status: 0, payload: { message: 'No passkey was selected.' } };
            }

            const verifyResponse = await post(verifyUrl, {
                id: credential.id,
                rawId: bufferToBase64Url(credential.rawId),
                type: credential.type,
                response: {
                    authenticatorData: bufferToBase64Url(credential.response.authenticatorData),
                    clientDataJSON: bufferToBase64Url(credential.response.clientDataJSON),
                    signature: bufferToBase64Url(credential.response.signature),
                    userHandle: credential.response.userHandle ? bufferToBase64Url(credential.response.userHandle) : null,
                },
            });

            let payload = {};
            try {
                payload = await verifyResponse.json();
            } catch (error) {
                payload = {};
            }

            return { ok: verifyResponse.ok, status: verifyResponse.status, payload };
        };
    })();
</script>
@endonce
