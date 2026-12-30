// Progressive enhancement for passkeys (WebAuthn). The server issues options,
// stores the single-use challenge in the PHP session and verifies signatures.

(() => {
  'use strict';

  const csrfMeta = document.querySelector('meta[name="csrf"]');
  const csrf = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';

  const b64urlToBytes = (value) => {
    const normalized = String(value || '').replace(/-/g, '+').replace(/_/g, '/');
    const padded = normalized + '='.repeat((4 - (normalized.length % 4)) % 4);
    const binary = atob(padded);
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
    return bytes;
  };

  const bytesToB64url = (value) => {
    const bytes = value instanceof Uint8Array ? value : new Uint8Array(value);
    let binary = '';
    for (let i = 0; i < bytes.length; i++) binary += String.fromCharCode(bytes[i]);
    return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  };

  const postForm = async (action, fields) => {
    const body = new URLSearchParams({ csrf, ...fields });
    const response = await fetch(`?action=${action}`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body,
    });
    let data;
    try {
      data = await response.json();
    } catch {
      throw new Error('Сервер вернул неожиданный ответ.');
    }
    if (!response.ok || !data.ok) {
      throw new Error(data.error || 'Не удалось выполнить операцию.');
    }
    return data;
  };

  const registerForm = document.querySelector('[data-passkey-register-form]');
  const registerButton = document.querySelector('[data-passkey-register]');
  if (registerForm && registerButton) {
    const status = registerForm.querySelector('[data-passkey-status]');
    registerButton.addEventListener('click', async () => {
      if (!window.PublicKeyCredential || !navigator.credentials) {
        if (status) status.textContent = 'Браузер не поддерживает passkeys.';
        return;
      }
      registerButton.disabled = true;
      if (status) status.textContent = 'Ожидаем подтверждение на устройстве…';
      try {
        const data = await postForm('webauthn-register-options', {});
        const options = data.publicKey;
        const publicKey = {
          ...options,
          challenge: b64urlToBytes(options.challenge),
          user: { ...options.user, id: b64urlToBytes(options.user.id) },
          excludeCredentials: (options.excludeCredentials || []).map((item) => ({
            ...item,
            id: b64urlToBytes(item.id),
          })),
        };
        const credential = await navigator.credentials.create({ publicKey });
        const nameInput = registerForm.querySelector('input[name="passkey_name"]');
        await postForm('webauthn-register', {
          payload: JSON.stringify({
            id: credential.id,
            clientDataJSON: bytesToB64url(credential.response.clientDataJSON),
            attestationObject: bytesToB64url(credential.response.attestationObject),
            name: nameInput ? nameInput.value : '',
          }),
        });
        window.location.reload();
      } catch (error) {
        if (status) status.textContent = error?.message || 'Не удалось добавить passkey.';
        registerButton.disabled = false;
      }
    });
  }

  const loginButton = document.querySelector('[data-passkey-login]');
  if (loginButton) {
    const loginForm = loginButton.closest('[data-passkey-login-form]');
    const status = document.querySelector('[data-passkey-login-status]');
    const usernameInput = document.querySelector('#login-username');
    loginButton.addEventListener('click', async () => {
      if (!window.PublicKeyCredential || !navigator.credentials) {
        if (status) status.textContent = 'Браузер не поддерживает passkeys.';
        return;
      }
      const username = usernameInput ? usernameInput.value.trim() : '';
      if (!username) {
        if (status) status.textContent = 'Сначала укажите логин в поле выше.';
        if (usernameInput) usernameInput.focus();
        return;
      }
      loginButton.disabled = true;
      if (status) status.textContent = 'Ожидаем подтверждение на устройстве…';
      try {
        const data = await postForm('webauthn-login-options', { username });
        const options = data.publicKey;
        const publicKey = {
          ...options,
          challenge: b64urlToBytes(options.challenge),
          allowCredentials: (options.allowCredentials || []).map((item) => ({
            ...item,
            id: b64urlToBytes(item.id),
          })),
        };
        const assertion = await navigator.credentials.get({ publicKey });
        await postForm('webauthn-login', {
          payload: JSON.stringify({
            username,
            id: assertion.id,
            clientDataJSON: bytesToB64url(assertion.response.clientDataJSON),
            authenticatorData: bytesToB64url(assertion.response.authenticatorData),
            signature: bytesToB64url(assertion.response.signature),
          }),
        });
        window.location.href = './';
      } catch (error) {
        if (status) status.textContent = error?.message || 'Не удалось войти по passkey.';
        loginButton.disabled = false;
      }
    });
  }
})();
