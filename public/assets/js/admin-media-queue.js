(() => {
  'use strict';
  const status = document.getElementById('media-queue-status');
  const say = (message) => { if (status) status.textContent = message; };

  async function refreshCsrf() {
    const response = await fetch('/account/session/refresh-csrf', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    });
    if (!response.ok) throw new Error('Your session has expired. Sign in again.');
    const data = await response.json();
    if (typeof data.csrf_token !== 'string' || data.csrf_token === '') {
      throw new Error('Unable to refresh the security token. Sign in again.');
    }
    return data.csrf_token;
  }

  async function submit(form, csrf, field, value) {
    const body = new URLSearchParams(new FormData(form));
    if (field) body.set(field, value);
    const response = await fetch(form.action, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'X-CSRF-Token': csrf,
        'Content-Type': 'application/x-www-form-urlencoded',
        'Accept': 'application/json'
      },
      body: body.toString()
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.status || 'The media action was rejected.');
    return data;
  }

  (async () => {
    try {
      const csrf = await refreshCsrf();
      document.querySelectorAll('.media-review-form').forEach((form) => {
        form.addEventListener('submit', async (event) => {
          event.preventDefault();
          const result = event.submitter ? event.submitter.value : '';
          if (!['CLEAN', 'REJECTED'].includes(result)) return;
          const confirmation = result === 'CLEAN'
            ? 'Confirm the image is a safe, policy-compliant image after manual inspection?'
            : 'Reject this image and keep it unavailable for publication?';
          if (!window.confirm(confirmation)) return;
          try {
            await submit(form, csrf, 'result', result);
            say('Image inspection recorded. Refreshing the queue.');
            window.location.reload();
          } catch (error) { say(error.message); }
        });
      });
      document.querySelectorAll('.media-approve-form').forEach((form) => {
        form.addEventListener('submit', async (event) => {
          event.preventDefault();
          if (!window.confirm('Approve this image for public-profile use? Rights and profile publication checks remain separate.')) return;
          try {
            await submit(form, csrf, null, null);
            say('Media approval recorded. Refreshing the queue.');
            window.location.reload();
          } catch (error) { say(error.message); }
        });
      });
      say('Private media review queue ready.');
    } catch (error) { say(error.message); }
  })();
})();
