(() => {
  'use strict';
  const status = document.getElementById('portal-status');
  const profileForm = document.getElementById('profile-form');
  if (!profileForm) return;
  let csrf = '';
  let profileId = '';
  let assetId = '';
  let grantId = '';
  const say = (message) => { status.textContent = message; };
  const formValues = (form) => new URLSearchParams(new FormData(form));
  async function refreshCsrf() {
    const response = await fetch('/account/session/refresh-csrf', {
      method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' }
    });
    if (!response.ok) throw new Error('Your session has expired. Sign in again.');
    const data = await response.json();
    csrf = data.csrf_token;
  }
  async function post(path, body, multipart = false) {
    const headers = { 'X-CSRF-Token': csrf, 'Accept': 'application/json' };
    if (!multipart) headers['Content-Type'] = 'application/x-www-form-urlencoded';
    const response = await fetch(path, {
      method: 'POST', credentials: 'same-origin', headers,
      body: multipart ? body : body.toString()
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.status || 'The request could not be completed.');
    return data;
  }
  async function loadProfile() {
    const response = await fetch('/companion/profile/data', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
    if (response.status === 404) {
      document.getElementById('profile-state').textContent = 'No profile draft yet.';
      return;
    }
    if (!response.ok) throw new Error('Unable to load your profile.');
    const data = await response.json();
    const p = data.profile;
    profileId = p.id;
    document.getElementById('profile-id').value = p.id;
    document.getElementById('display-name').value = p.display_name;
    document.getElementById('headline').value = p.headline;
    document.getElementById('biography').value = p.biography;
    document.getElementById('region-label').value = p.region_label;
    document.getElementById('country-code').value = p.country_code;
    document.getElementById('profile-state').textContent = 'Profile status: ' + p.lifecycle_state;
  }
  profileForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
      const body = formValues(profileForm);
      const result = await post(profileId ? '/companion/profile/save' : '/companion/profile/create', body);
      if (!profileId) {
        profileId = result.profile_id;
        document.getElementById('profile-id').value = profileId;
      }
      say('Draft saved.');
      await loadProfile();
    } catch (error) { say(error.message); }
  });
  document.getElementById('submit-profile').addEventListener('click', async () => {
    if (!profileId) { say('Save a draft before submitting it.'); return; }
    try {
      await post('/companion/profile/submit', new URLSearchParams({ profile_id: profileId }));
      say('Your profile revision has been submitted for review.');
      await loadProfile();
    } catch (error) { say(error.message); }
  });
  document.getElementById('withdraw-profile').addEventListener('click', async () => {
    if (!profileId || !window.confirm('Withdraw this profile from the platform?')) return;
    try {
      await post('/companion/profile/withdraw', new URLSearchParams({ profile_id: profileId }));
      say('Profile withdrawn.');
      await loadProfile();
    } catch (error) { say(error.message); }
  });
  document.getElementById('grant-consent').addEventListener('click', async () => {
    if (!profileId) { say('Create a profile first.'); return; }
    try {
      await post('/companion/profile/consent/grant', new URLSearchParams({ profile_id: profileId, consent_version: '2026-12-10' }));
      say('Publication consent recorded.');
      await loadProfile();
    } catch (error) { say(error.message); }
  });
  document.getElementById('revoke-consent').addEventListener('click', async () => {
    if (!profileId) return;
    if (!window.confirm('Withdraw publication consent? This immediately blocks public delivery.')) return;
    try {
      await post('/companion/profile/consent/revoke', new URLSearchParams({ profile_id: profileId, consent_version: '2026-12-10' }));
      say('Publication consent withdrawn.');
      await loadProfile();
    } catch (error) { say(error.message); }
  });
  document.getElementById('media-upload-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
      const result = await post('/companion/profile/media/upload', new FormData(event.currentTarget), true);
      assetId = result.asset_id;
      document.getElementById('media-asset-state').textContent = 'Private quarantined asset: ' + assetId;
      say('Image uploaded to private quarantine. Grant publication permission separately if you want it considered for a public profile.');
    } catch (error) { say(error.message); }
  });
  document.getElementById('grant-media-rights').addEventListener('click', async () => {
    if (!assetId) { say('Upload an image first.'); return; }
    try {
      const result = await post('/companion/profile/media/rights/grant', new URLSearchParams({ asset_id: assetId }));
      grantId = result.grant_id;
      say('Public-profile media permission recorded for this image.');
    } catch (error) { say(error.message); }
  });
  document.getElementById('attach-media').addEventListener('click', async () => {
    if (!profileId || !assetId || !grantId) { say('Save or submit your profile, upload an image and grant its public-profile rights first.'); return; }
    try {
      await post('/companion/profile/media/attach', new URLSearchParams({
        profile_id: profileId, asset_id: assetId, grant_id: grantId,
        alt_text: document.getElementById('media-alt-text').value
      }));
      say('Image associated with the submitted revision. It remains private pending review.');
    } catch (error) { say(error.message); }
  });
  (async () => {
    try { await refreshCsrf(); await loadProfile(); say('Profile workspace ready.'); }
    catch (error) { say(error.message); }
  })();
})();
