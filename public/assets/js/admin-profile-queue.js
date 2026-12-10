(() => {
  'use strict';
  const status = document.getElementById('queue-status');
  const say = (message) => { if (status) status.textContent = message; };
  async function refreshCsrf() {
    const response = await fetch('/account/session/refresh-csrf', {
      method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' }
    });
    if (!response.ok) throw new Error('Your session has expired. Sign in again.');
    const data = await response.json();
    return data.csrf_token;
  }
  (async () => {
    try {
      const csrf = await refreshCsrf();
      document.querySelectorAll('.assignment-form').forEach((form) => {
        form.addEventListener('submit', async (event) => {
          event.preventDefault();
          if (!window.confirm('Assign this moderation case to the selected MFA-qualified reviewer?')) return;
          try {
            const body = new URLSearchParams(new FormData(form));
            const response = await fetch('/admin/profile/assign', {
              method: 'POST', credentials: 'same-origin',
              headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
              body: body.toString()
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.status || 'Reviewer assignment rejected.');
            say('Reviewer assigned. Refreshing the moderation queue.');
            window.location.reload();
          } catch (error) { say(error.message); }
        });
      });
      document.querySelectorAll('.moderation-form').forEach((form) => {
        form.addEventListener('submit', async (event) => {
          event.preventDefault();
          const decision = event.submitter ? event.submitter.value : '';
          if (!decision || !window.confirm('Record this moderation decision?')) return;
          const body = new URLSearchParams(new FormData(form));
          body.set('decision', decision);
          try {
            const response = await fetch('/admin/profile/decision', {
              method: 'POST', credentials: 'same-origin',
              headers: { 'X-CSRF-Token': csrf, 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
              body: body.toString()
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.status || 'Decision rejected.');
            say('Decision recorded. Refreshing the moderation queue.');
            window.location.reload();
          } catch (error) { say(error.message); }
        });
      });
      say('Moderation queue ready.');
    } catch (error) { say(error.message); }
  })();
})();
