(() => {
  'use strict';
  const status = document.getElementById('verification-status');
  const say = (message) => { if (status) status.textContent = message; };
  async function refreshCsrf() {
    const response = await fetch('/account/session/refresh-csrf', {
      method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' }
    });
    if (!response.ok) throw new Error('Your session has expired. Sign in again.');
    return (await response.json()).csrf_token;
  }
  async function main() {
    const csrf = await refreshCsrf();
    document.querySelectorAll('form').forEach((form) => {
      form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const decision = event.submitter ? event.submitter.value : '';
        const body = new URLSearchParams(new FormData(form));
        if (decision) body.set('decision', decision);
        try {
          const response = await fetch(form.action, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
            body: body.toString()
          });
          const data = await response.json();
          if (!response.ok) throw new Error(data.status || 'The operation was rejected.');
          say(data.status || 'Operation completed.');
          window.location.reload();
        } catch (error) { say(error.message); }
      });
    });
    say('Verification workspace ready.');
  }
  main().catch(error => say(error.message));
})();
