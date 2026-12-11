(() => {
    'use strict';

    const decodeBase64Url = (value) => {
        const normalized = value.replace(/-/g, '+').replace(/_/g, '/');
        const padded = normalized + '='.repeat((4 - (normalized.length % 4)) % 4);
        const binary = atob(padded);
        const bytes = new Uint8Array(binary.length);
        for (let index = 0; index < binary.length; index += 1) {
            bytes[index] = binary.charCodeAt(index);
        }
        return bytes;
    };

    const encodeBase64Url = (value) => {
        const bytes = new Uint8Array(value);
        let binary = '';
        for (let index = 0; index < bytes.length; index += 1) {
            binary += String.fromCharCode(bytes[index]);
        }
        return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
    };

    const requireBrowserSupport = () => {
        if (!window.isSecureContext || !navigator.credentials
            || typeof navigator.credentials.create !== 'function'
            || typeof navigator.credentials.get !== 'function') {
            throw new Error('Passkeys require a supported browser and a secure HTTPS context.');
        }
    };

    const creationOptions = (options) => ({
        ...options,
        challenge: decodeBase64Url(options.challenge),
        user: { ...options.user, id: decodeBase64Url(options.user.id) },
        excludeCredentials: (options.excludeCredentials || []).map((item) => ({
            ...item,
            id: decodeBase64Url(item.id),
        })),
    });

    const requestOptions = (options) => ({
        ...options,
        challenge: decodeBase64Url(options.challenge),
        allowCredentials: (options.allowCredentials || []).map((item) => ({
            ...item,
            id: decodeBase64Url(item.id),
        })),
    });

    const serializeCredential = (credential) => {
        const response = credential.response;
        const payload = {
            id: credential.id,
            rawId: encodeBase64Url(credential.rawId),
            type: credential.type,
            clientExtensionResults: credential.getClientExtensionResults
                ? credential.getClientExtensionResults()
                : {},
        };

        if ('attestationObject' in response) {
            payload.response = {
                clientDataJSON: encodeBase64Url(response.clientDataJSON),
                attestationObject: encodeBase64Url(response.attestationObject),
                transports: typeof response.getTransports === 'function' ? response.getTransports() : [],
            };
            return payload;
        }

        payload.response = {
            clientDataJSON: encodeBase64Url(response.clientDataJSON),
            authenticatorData: encodeBase64Url(response.authenticatorData),
            signature: encodeBase64Url(response.signature),
            userHandle: response.userHandle ? encodeBase64Url(response.userHandle) : null,
        };
        return payload;
    };

    const post = async (path, fields) => {
        const body = new URLSearchParams();
        Object.entries(fields).forEach(([key, value]) => {
            body.set(key, typeof value === 'string' ? value : String(value));
        });
        const response = await fetch(path, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body,
        });
        const result = await response.json();
        if (!response.ok) {
            throw new Error(result.status || 'PASSKEY_REQUEST_FAILED');
        }
        return result;
    };

    const registerPasskey = async (csrfToken) => {
        requireBrowserSupport();
        const issued = await post('/account/mfa/webauthn/register/options', { _csrf: csrfToken });
        const credential = await navigator.credentials.create({
            publicKey: creationOptions(issued.publicKey),
        });
        if (!credential) {
            throw new Error('PASSKEY_REGISTRATION_CANCELLED');
        }
        return post('/account/mfa/webauthn/register/complete', {
            _csrf: csrfToken,
            credential: JSON.stringify(serializeCredential(credential)),
        });
    };

    const revokePasskey = async (credentialId, csrfToken) => post('/account/mfa/webauthn/revoke', {
        _csrf: csrfToken,
        credential_id: credentialId,
    });

    const completeMfaWithPasskey = async (challengeToken, csrfToken) => {
        requireBrowserSupport();
        const issued = await post('/account/mfa/webauthn/options', {
            _csrf: csrfToken,
            challenge_token: challengeToken,
        });
        const credential = await navigator.credentials.get({
            publicKey: requestOptions(issued.publicKey),
        });
        if (!credential) {
            throw new Error('PASSKEY_AUTHENTICATION_CANCELLED');
        }
        return post('/account/mfa/webauthn/complete', {
            _csrf: csrfToken,
            challenge_token: challengeToken,
            credential: JSON.stringify(serializeCredential(credential)),
        });
    };

    window.TalyvaneWebAuthn = Object.freeze({
        registerPasskey,
        completeMfaWithPasskey,
        revokePasskey,
    });
})();
