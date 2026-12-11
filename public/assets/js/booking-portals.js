(() => {
  'use strict';

  const root = document.getElementById('booking-portal');
  if (!root) return;
  const role = root.dataset.portal || '';
  const status = document.getElementById('portal-status');
  const itemsHost = document.getElementById('portal-items');
  const detailHost = document.getElementById('portal-detail');
  const actionsHost = document.getElementById('portal-actions');
  let csrfToken = null;

  const element = (tag, className, text) => {
    const item = document.createElement(tag);
    if (className) item.className = className;
    if (text !== undefined && text !== null) item.textContent = String(text);
    return item;
  };
  const setStatus = (message, isError = false) => {
    status.textContent = message;
    status.dataset.state = isError ? 'error' : 'info';
  };
  const clear = node => { while (node.firstChild) node.removeChild(node.firstChild); };
  const button = (label, action, variant = '') => {
    const control = element('button', variant ? 'button ' + variant : 'button', label);
    control.type = 'button';
    control.addEventListener('click', action);
    return control;
  };
  const field = (labelText, name, type = 'text', value = '', required = true) => {
    const wrapper = element('label', 'field');
    wrapper.append(element('span', 'field-label', labelText));
    const input = element('input', 'field-input');
    input.name = name;
    input.type = type;
    input.value = value;
    input.required = required;
    wrapper.append(input);
    return { wrapper, input };
  };
  const selectField = (labelText, name, choices) => {
    const wrapper = element('label', 'field');
    wrapper.append(element('span', 'field-label', labelText));
    const select = element('select', 'field-input');
    select.name = name;
    for (const [value, label] of choices) {
      const option = element('option', '', label);
      option.value = value;
      select.append(option);
    }
    wrapper.append(select);
    return { wrapper, input: select };
  };
  const form = (title, fields, submitLabel, onSubmit) => {
    const panel = element('form', 'action-form');
    panel.addEventListener('submit', async event => {
      event.preventDefault();
      const values = Object.fromEntries(new FormData(panel).entries());
      const submit = panel.querySelector('button[type="submit"]');
      if (submit) submit.disabled = true;
      try {
        await onSubmit(values);
      } finally {
        if (submit) submit.disabled = false;
      }
    });
    panel.append(element('h3', 'form-title', title));
    for (const item of fields) panel.append(item.wrapper);
    const submit = element('button', 'button button-primary', submitLabel);
    submit.type = 'submit';
    panel.append(submit);
    return panel;
  };
  const csrf = async () => {
    if (csrfToken) return csrfToken;
    const response = await fetch('/account/csrf-token', {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'Accept': 'application/json' }
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok || typeof data.csrf_token !== 'string') {
      throw new Error(response.status === 401 ? 'Sign in to use this portal.' : 'Secure session validation failed.');
    }
    csrfToken = data.csrf_token;
    return csrfToken;
  };
  const api = async (path, method = 'GET', values = null, extraHeaders = {}) => {
    const headers = Object.assign({ 'Accept': 'application/json' }, extraHeaders);
    const options = { method, credentials: 'same-origin', cache: 'no-store', headers };
    if (method !== 'GET') {
      headers['Content-Type'] = 'application/x-www-form-urlencoded;charset=UTF-8';
      headers['X-CSRF-TOKEN'] = await csrf();
      options.body = new URLSearchParams(values || {}).toString();
    }
    const response = await fetch(path, options);
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
      if (response.status === 401) throw new Error('Sign in again to continue.');
      if (response.status === 403) throw new Error('Your session or role is not authorized for this action.');
      if (response.status === 404) throw new Error('The requested record is unavailable.');
      throw new Error(data.status ? String(data.status).replaceAll('_', ' ').toLowerCase() : 'The request could not be completed.');
    }
    return data;
  };
  const idempotencyKey = () => {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    const bytes = new Uint8Array(24);
    window.crypto.getRandomValues(bytes);
    return Array.from(bytes, value => value.toString(16).padStart(2, '0')).join('');
  };
  const utcValue = value => {
    if (!value) return '';
    const parsed = new Date(value);
    if (Number.isNaN(parsed.getTime())) throw new Error('Enter a valid date and time.');
    return parsed.toISOString().slice(0, 19).replace('T', ' ');
  };
  const recordCard = (title, subtitle) => {
    const card = element('article', 'record-card');
    const heading = element('div', 'record-heading');
    heading.append(element('h2', 'record-title', title));
    if (subtitle) heading.append(element('span', 'record-status', subtitle));
    card.append(heading);
    return card;
  };
  const showDetails = (title, object) => {
    clear(detailHost);
    detailHost.hidden = false;
    detailHost.append(element('h2', 'section-title', title));
    const list = element('dl', 'detail-list');
    for (const [key, value] of Object.entries(object || {})) {
      const term = element('dt', '', key.replaceAll('_', ' '));
      const description = element('dd', '', value === null ? '—' : typeof value === 'object' ? JSON.stringify(value) : value);
      list.append(term, description);
    }
    detailHost.append(list);
  };
  const runAction = async (work, successMessage) => {
    try {
      await work();
      setStatus(successMessage);
    } catch (error) {
      setStatus(error instanceof Error ? error.message : 'The action could not be completed.', true);
    }
  };

  async function loadClient() {
    setStatus('Loading your booking requests…');
    clear(actionsHost);
    clear(itemsHost);
    clear(detailHost);
    detailHost.hidden = true;
    const codes = await api('/account/booking-activity-codes');
    const allowedActivityCodes = Array.isArray(codes.items) ? codes.items : [];

    const serviceCode = field('Service code', 'service_code', 'text', 'CUSTOM_REQUEST');
    const jurisdiction = field('Jurisdiction country code (ISO alpha-2)', 'jurisdiction_code', 'text', '');
    const timezone = field('IANA timezone', 'timezone_name', 'text', 'Africa/Lagos');
    const contactName = field('Contact name', 'contact_name');
    const contactEmail = field('Contact email', 'contact_email', 'email');
    const contactPhone = field('Contact phone (optional)', 'contact_phone', 'tel', '', false);
    const itinerary = field('General itinerary or timing (optional)', 'itinerary', 'text', '', false);
    const requirements = field('Special requirements (optional)', 'special_requirements', 'text', '', false);
    let lastDraftFingerprint = null;
    let draftIdempotencyKey = null;
    actionsHost.append(form('Create a private enquiry draft', [
      serviceCode, jurisdiction, timezone, contactName, contactEmail, contactPhone, itinerary, requirements
    ], 'Save private draft', values => runAction(async () => {
      const privatePayload = {};
      for (const key of ['contact_name', 'contact_email', 'contact_phone', 'itinerary', 'special_requirements']) {
        if (typeof values[key] === 'string' && values[key].trim() !== '') privatePayload[key] = values[key].trim();
      }
      const requestValues = {
        service_code: values.service_code.trim().toUpperCase(),
        jurisdiction_code: values.jurisdiction_code.trim().toUpperCase(),
        timezone_name: values.timezone_name.trim(),
        private_payload: JSON.stringify(privatePayload)
      };
      const fingerprint = JSON.stringify(requestValues);
      if (fingerprint !== lastDraftFingerprint) {
        lastDraftFingerprint = fingerprint;
        draftIdempotencyKey = idempotencyKey();
      }
      await api('/account/bookings', 'POST', requestValues, { 'Idempotency-Key': draftIdempotencyKey });
      await loadClient();
    }, 'Private enquiry draft saved. It has not been submitted or confirmed.')));
    actionsHost.append(element('p', 'record-meta', 'Do not include payment details or an exact meeting address in this initial enquiry. A saved draft is not a booking.'));

    const data = await api('/account/bookings');
    for (const booking of data.items || []) {
      const card = recordCard(booking.service_code || 'Booking request', booking.status);
      const meta = element('p', 'record-meta', booking.jurisdiction_code + ' · ' + (booking.created_at || ''));
      card.append(meta);
      if (booking.status === 'DRAFT') {
        card.append(button('Submit enquiry', () => runAction(async () => {
          await api('/account/bookings/' + encodeURIComponent(booking.id) + '/submit', 'POST', {});
          await loadClient();
        }, 'Enquiry submitted for concierge review.')));
      }
      card.append(button('View private details', async () => {
        try {
          const detail = await api('/account/bookings/' + encodeURIComponent(booking.id));
          clear(detailHost);
          detailHost.hidden = false;
          detailHost.append(element('h2', 'section-title', 'Booking details'));
          const summary = element('dl', 'detail-list');
          for (const [key, value] of Object.entries(detail.booking || {})) {
            summary.append(element('dt', '', key.replaceAll('_', ' ')), element('dd', '', value ?? '—'));
          }
          detailHost.append(summary);
          detailHost.append(element('h3', 'form-title', 'Private enquiry details'));
          const privateList = element('dl', 'detail-list');
          for (const [key, value] of Object.entries(detail.private_details || {})) {
            privateList.append(element('dt', '', key.replaceAll('_', ' ')), element('dd', '', value));
          }
          detailHost.append(privateList);
          detailHost.append(element('h3', 'form-title', 'Audit timeline'));
          const timeline = element('ol', 'timeline');
          for (const event of detail.timeline || []) {
            timeline.append(element('li', '', event.occurred_at + ' · ' + event.from_state + ' → ' + event.to_state + ' · ' + (event.reason_code || 'state update')));
          }
          detailHost.append(timeline);
          const actions = element('div', 'action-grid');
          actions.append(button('Acknowledge current policy', () => runAction(
            () => api('/account/bookings/' + encodeURIComponent(booking.id) + '/policy-acknowledgement', 'POST', {}),
            'Policy acknowledgement recorded.'
          )));
          if (['DRAFT', 'SUBMITTED', 'TRIAGED', 'NEEDS_INFORMATION', 'OFFERED', 'ACCEPTED', 'CONFIRMED'].includes(booking.status)) {
            actions.append(button('Cancel request', () => runAction(async () => {
              await api('/account/bookings/' + encodeURIComponent(booking.id) + '/cancel', 'POST', { reason_code: 'CLIENT_CHANGED_MIND' });
              await loadClient();
            }, 'Cancellation submitted.'), 'button-danger'));
          }
          detailHost.append(actions);
          if (['CONFIRMED', 'COMPLETED'].includes(booking.status)) {
            const disputeReason = selectField('Dispute reason', 'reason_code', [
              ['SAFETY_CONCERN', 'Safety concern'],
              ['SERVICE_ISSUE', 'Service issue'],
              ['OTHER_CONCERN', 'Other concern']
            ]);
            detailHost.append(form('Raise a booking dispute', [disputeReason], 'Submit dispute', values => runAction(async () => {
              await api('/account/bookings/' + encodeURIComponent(booking.id) + '/dispute', 'POST', values);
              await loadClient();
            }, 'Dispute recorded. The request is now in the disputed state.')));
          }

          if (booking.status === 'NEEDS_INFORMATION') {
            const clarification = field('Additional information requested by the concierge', 'clarification_response');
            const meetingAddress = field('Meeting address (only if explicitly requested)', 'meeting_address', 'text', '', false);
            const itineraryDetails = field('Additional itinerary details (optional)', 'itinerary', 'text', '', false);
            const specialRequirements = field('Special requirements (optional)', 'special_requirements', 'text', '', false);
            let lastClarification = null;
            let clarificationKey = null;
            detailHost.append(form('Respond to clarification request', [clarification, meetingAddress, itineraryDetails, specialRequirements], 'Send clarification', values => runAction(async () => {
              const privatePayload = { clarification_response: values.clarification_response.trim() };
              for (const key of ['meeting_address', 'itinerary', 'special_requirements']) {
                if (typeof values[key] === 'string' && values[key].trim() !== '') privatePayload[key] = values[key].trim();
              }
              const requestValues = { private_payload: JSON.stringify(privatePayload) };
              const fingerprint = JSON.stringify(requestValues);
              if (fingerprint !== lastClarification) {
                lastClarification = fingerprint;
                clarificationKey = idempotencyKey();
              }
              await api('/account/bookings/' + encodeURIComponent(booking.id) + '/information', 'POST', requestValues, { 'Idempotency-Key': clarificationKey });
              await loadClient();
            }, 'Clarification submitted. The request has returned to concierge triage.')));
          }

          if (booking.status === 'CONFIRMED' && allowedActivityCodes.length > 0) {
            const activity = selectField('Specific activity covered by this consent', 'activity_code',
              allowedActivityCodes.map(code => [code, code.replaceAll('_', ' ').toLowerCase()]));
            detailHost.append(form('Grant separate activity-specific consent', [activity], 'Record consent', values => runAction(
              () => api('/account/bookings/' + encodeURIComponent(booking.id) + '/activity-consent', 'POST', values),
              'Consent grant recorded. It remains specific and withdrawable.'
            )));
          } else if (booking.status === 'CONFIRMED') {
            detailHost.append(element('p', 'record-meta', 'No activity-specific consent categories are currently configured. Booking confirmation does not imply consent to any activity.'));
          }

          const history = await api('/account/bookings/' + encodeURIComponent(booking.id) + '/activity-consents');
          detailHost.append(element('h3', 'form-title', 'Your consent history'));
          for (const consent of history.items || []) {
            const row = element('div', 'consent-row', consent.activity_code + ' · ' + consent.event_type + ' · ' + consent.occurred_at);
            if (consent.event_type === 'GRANTED') {
              row.append(button('Withdraw consent', () => runAction(
                () => api('/account/activity-consents/' + encodeURIComponent(consent.consent_id) + '/withdraw', 'POST', {}),
                'Consent withdrawal recorded.'
              ), 'button-danger'));
            }
            detailHost.append(row);
          }
        } catch (error) {
          setStatus(error instanceof Error ? error.message : 'Details are unavailable.', true);
        }
      }));
      itemsHost.append(card);
    }
    setStatus((data.items || []).length ? 'Your private booking requests are shown below.' : 'No booking requests are available yet.');
  }

  async function loadCompanion() {
    setStatus('Loading offers addressed to your companion profile…');
    clear(actionsHost);
    clear(itemsHost);
    const [data, codes] = await Promise.all([
      api('/companion/offers'),
      api('/account/booking-activity-codes')
    ]);
    const allowedActivityCodes = Array.isArray(codes.items) ? codes.items : [];
    for (const offer of data.items || []) {
      const card = recordCard(offer.service_code || 'Private offer', offer.offer_status);
      card.append(element('p', 'record-meta', 'Jurisdiction ' + offer.jurisdiction_code + ' · Expires ' + offer.expires_at));
      card.append(button('View offer details', async () => {
        try {
          const detail = await api('/companion/offers/' + encodeURIComponent(offer.offer_id));
          showDetails('Private offer details', detail);
        } catch (error) {
          setStatus(error instanceof Error ? error.message : 'Offer details are unavailable.', true);
        }
      }));
      if (offer.offer_status === 'OPEN') {
        card.append(button('Accept offer', () => runAction(async () => {
          await api('/companion/offers/' + encodeURIComponent(offer.offer_id) + '/respond', 'POST', { decision: 'ACCEPT' });
          await loadCompanion();
        }, 'Offer response recorded.'), 'button-primary'));
        card.append(button('Decline offer', () => runAction(async () => {
          await api('/companion/offers/' + encodeURIComponent(offer.offer_id) + '/respond', 'POST', {
            decision: 'DECLINE', reason_code: 'COMPANION_UNAVAILABLE'
          });
          await loadCompanion();
        }, 'Offer declined.')));
      }
      if (offer.booking_status === 'ACCEPTED') {
        card.append(button('Acknowledge booking policy', () => runAction(async () => {
          await api('/account/bookings/' + encodeURIComponent(offer.booking_id) + '/policy-acknowledgement', 'POST', {});
          await loadCompanion();
        }, 'Policy acknowledgement recorded.')));
      }
      if (['ACCEPTED', 'CONFIRMED'].includes(offer.booking_status)) {
        card.append(button('Cancel booking', () => runAction(async () => {
          await api('/companion/bookings/' + encodeURIComponent(offer.booking_id) + '/cancel', 'POST', { reason_code: 'COMPANION_CANCELLED' });
          await loadCompanion();
        }, 'Cancellation submitted.'), 'button-danger'));
      }
      if (['CONFIRMED', 'COMPLETED'].includes(offer.booking_status)) {
        const disputeReason = selectField('Dispute reason', 'reason_code', [
          ['SAFETY_CONCERN', 'Safety concern'],
          ['SERVICE_ISSUE', 'Service issue'],
          ['OTHER_CONCERN', 'Other concern']
        ]);
        card.append(form('Raise a booking dispute', [disputeReason], 'Submit dispute', values => runAction(async () => {
          await api('/companion/bookings/' + encodeURIComponent(offer.booking_id) + '/dispute', 'POST', values);
          await loadCompanion();
        }, 'Dispute recorded.')));
      }
      if (offer.booking_status === 'CONFIRMED' && allowedActivityCodes.length > 0) {
        const activity = selectField('Specific activity covered by this consent', 'activity_code',
          allowedActivityCodes.map(code => [code, code.replaceAll('_', ' ').toLowerCase()]));
        card.append(form('Grant separate activity-specific consent', [activity], 'Record consent', values => runAction(async () => {
          await api('/account/bookings/' + encodeURIComponent(offer.booking_id) + '/activity-consent', 'POST', values);
          await loadCompanion();
        }, 'Consent grant recorded. It remains specific and withdrawable.')));
      } else if (offer.booking_status === 'CONFIRMED') {
        card.append(element('p', 'record-meta', 'No activity-specific consent categories are currently configured. Booking confirmation does not imply consent.'));
      }
      if (['CONFIRMED', 'COMPLETED'].includes(offer.booking_status)) {
        card.append(button('View activity-consent history', async () => {
          try {
            const history = await api('/account/bookings/' + encodeURIComponent(offer.booking_id) + '/activity-consents');
            clear(detailHost);
            detailHost.hidden = false;
            detailHost.append(element('h2', 'section-title', 'Your activity-consent history'));
            for (const consent of history.items || []) {
              const row = element('div', 'consent-row', consent.activity_code + ' · ' + consent.event_type + ' · ' + consent.occurred_at);
              if (consent.event_type === 'GRANTED') {
                row.append(button('Withdraw consent', () => runAction(async () => {
                  await api('/account/activity-consents/' + encodeURIComponent(consent.consent_id) + '/withdraw', 'POST', {});
                  await loadCompanion();
                }, 'Consent withdrawal recorded.'), 'button-danger'));
              }
              detailHost.append(row);
            }
            if (!(history.items || []).length) detailHost.append(element('p', 'record-meta', 'No activity-specific consent has been recorded.'));
          } catch (error) {
            setStatus(error instanceof Error ? error.message : 'Consent history is unavailable.', true);
          }
        }));
      }
      itemsHost.append(card);
    }
    const profileId = field('Your companion profile ID', 'profile_id');
    const start = field('Window starts (your local time)', 'starts_at', 'datetime-local');
    const end = field('Window ends (your local time)', 'ends_at', 'datetime-local');
    actionsHost.append(form('Create availability window', [profileId, start, end], 'Create window', async values => runAction(async () => {
      await api('/companion/profiles/' + encodeURIComponent(values.profile_id) + '/availability-windows', 'POST', {
        starts_at_utc: utcValue(values.starts_at), ends_at_utc: utcValue(values.ends_at)
      });
      await loadWindows(values.profile_id);
    }, 'Availability window created.')));
    const listProfile = field('Profile ID to view availability', 'list_profile_id');
    actionsHost.append(form('View your availability windows', [listProfile], 'Load windows', values => runAction(
      () => loadWindows(values.list_profile_id),
      'Availability windows loaded.'
    )));
    setStatus((data.items || []).length ? 'Offers are shown below. Client identifiers and private enquiry details remain hidden.' : 'No open offers are available.');
  }

  async function loadWindows(profileId) {
    const data = await api('/companion/profiles/' + encodeURIComponent(profileId) + '/availability-windows');
    const panel = element('section', 'window-list');
    panel.append(element('h3', 'form-title', 'Availability windows'));
    for (const window of data.items || []) {
      const row = element('div', 'consent-row', window.starts_at_utc + ' — ' + window.ends_at_utc + ' · ' + window.status);
      if (window.status === 'OPEN') row.append(button('Close window', () => runAction(
        () => api('/companion/availability-windows/' + encodeURIComponent(window.id) + '/close', 'POST', {}),
        'Availability window closed.'
      ), 'button-danger'));
      panel.append(row);
    }
    actionsHost.append(panel);
  }

  async function loadConcierge() {
    setStatus('Loading the concierge queue…');
    const data = await api('/concierge/bookings');
    clear(itemsHost);
    for (const booking of data.items || []) {
      const card = recordCard(booking.service_code || 'Booking request', booking.status);
      card.append(element('p', 'record-meta', booking.jurisdiction_code + ' · ' + (booking.assigned ? 'Assigned to you' : 'Unassigned')));
      card.append(button('Open request', async () => {
        try {
          const detail = await api('/concierge/bookings/' + encodeURIComponent(booking.booking_id));
          clear(detailHost);
          detailHost.hidden = false;
          detailHost.append(element('h2', 'section-title', 'Authorized booking detail'));
          const summary = element('dl', 'detail-list');
          for (const [key, value] of Object.entries(detail.booking || {})) {
            summary.append(element('dt', '', key.replaceAll('_', ' ')), element('dd', '', value ?? '—'));
          }
          detailHost.append(summary);
          const privateList = element('dl', 'detail-list');
          for (const [key, value] of Object.entries(detail.private_details || {})) {
            privateList.append(element('dt', '', key.replaceAll('_', ' ')), element('dd', '', value));
          }
          detailHost.append(element('h3', 'form-title', 'Private enquiry details'), privateList);
          const timeline = element('ol', 'timeline');
          for (const event of detail.timeline || []) {
            timeline.append(element('li', '', event.occurred_at + ' · ' + event.from_state + ' → ' + event.to_state + ' · ' + (event.reason_code || 'state update')));
          }
          detailHost.append(element('h3', 'form-title', 'Audit timeline'), timeline);
          if (detail.availability_hold) {
            const hold = detail.availability_hold;
            detailHost.append(element('h3', 'form-title', 'Availability reservation'));
            const holdSummary = element('p', 'record-meta',
              hold.status + ' · ' + hold.starts_at_utc + ' — ' + hold.ends_at_utc + ' · expires ' + hold.expires_at);
            detailHost.append(holdSummary);
            if (hold.status === 'HELD' && booking.status === 'ACCEPTED') {
              detailHost.append(button('Release temporary availability hold', () => runAction(async () => {
                await api('/concierge/availability-holds/' + encodeURIComponent(hold.id) + '/release', 'POST', {});
                await loadConcierge();
              }, 'Temporary availability hold released.'), 'button-danger'));
            }
          }
          const controls = element('div', 'action-grid');
          const state = booking.status;
          const path = '/concierge/bookings/' + encodeURIComponent(booking.booking_id);
          if (state === 'SUBMITTED') {
            controls.append(button('Triage request', () => runAction(async () => {
              await api(path + '/triage', 'POST', {});
              await loadConcierge();
            }, 'Request triaged.')));
          }
          if (['SUBMITTED', 'TRIAGED', 'NEEDS_INFORMATION', 'OFFERED', 'ACCEPTED', 'CONFIRMED', 'DISPUTED'].includes(state)) {
            controls.append(button('Cancel booking', () => runAction(async () => {
              await api(path + '/cancel', 'POST', { reason_code: 'OPERATOR_CANCELLED' });
              await loadConcierge();
            }, 'Booking cancelled.'), 'button-danger'));
          }
          if (state === 'CONFIRMED') {
            const disputeReason = selectField('Dispute reason', 'reason_code', [
              ['SAFETY_CONCERN', 'Safety concern'],
              ['SERVICE_ISSUE', 'Service issue'],
              ['OTHER_CONCERN', 'Other concern']
            ]);
            detailHost.append(form('Escalate booking to disputed state', [disputeReason], 'Record dispute', values => runAction(
              async () => {
                await api(path + '/dispute', 'POST', values);
                await loadConcierge();
              },
              'Dispute recorded.'
            )));
          }
          detailHost.append(controls);

          if (['SUBMITTED', 'TRIAGED', 'NEEDS_INFORMATION'].includes(state)) {
            const assignment = field('Target concierge user ID', 'concierge_user_id');
            detailHost.append(form('Assign or reassign request', [assignment], 'Assign request', values => runAction(
              async () => {
                await api(path + '/assign', 'POST', values);
                await loadConcierge();
              },
              'Assignment recorded.'
            )));
          }
          if (state === 'TRIAGED') {
            const clarification = field('Clarification reason code', 'reason_code', 'text', 'CLARIFY_REQUIREMENTS');
            detailHost.append(form('Request more information', [clarification], 'Request information', values => runAction(
              async () => {
                await api(path + '/request-information', 'POST', values);
                await loadConcierge();
              },
              'Clarification requested.'
            )));
            const profile = field('Companion profile ID', 'companion_profile_id');
            const offerExpiry = field('Offer expiry (your local time)', 'expires_at', 'datetime-local');
            detailHost.append(form('Create companion offer', [profile, offerExpiry], 'Create offer', values => runAction(
              async () => {
                await api(path + '/offer', 'POST', {
                  companion_profile_id: values.companion_profile_id,
                  expires_at_utc: utcValue(values.expires_at)
                });
                await loadConcierge();
              },
              'Offer created.'
            )));
          }
          if (state === 'ACCEPTED') {
            controls.append(button('Confirm booking', () => runAction(async () => {
              await api(path + '/confirm', 'POST', {});
              await loadConcierge();
            }, 'Booking confirmed.'), 'button-primary'));
            const holdWindow = field('Availability window ID', 'availability_window_id');
            const holdStart = field('Reservation starts (your local time)', 'starts_at', 'datetime-local');
            const holdEnd = field('Reservation ends (your local time)', 'ends_at', 'datetime-local');
            const holdExpiry = field('Temporary hold expires (your local time)', 'expires_at', 'datetime-local');
            detailHost.append(form('Reserve companion availability', [holdWindow, holdStart, holdEnd, holdExpiry], 'Place hold', values => runAction(
              async () => {
                await api(path + '/availability-holds', 'POST', {
                  availability_window_id: values.availability_window_id,
                  starts_at_utc: utcValue(values.starts_at),
                  ends_at_utc: utcValue(values.ends_at),
                  expires_at_utc: utcValue(values.expires_at)
                });
                await loadConcierge();
              },
              'Availability held.'
            )));
          }
          if (state === 'CONFIRMED' || (state === 'DISPUTED' && !detail.completion_recorded)) {
            const reason = field('Completion reason code', 'reason_code', 'text', state === 'DISPUTED' ? 'DISPUTE_RESOLVED' : 'SERVICE_COMPLETED');
            detailHost.append(form('Complete booking after required review', [reason], 'Complete booking', values => runAction(
              async () => {
                await api(path + '/complete', 'POST', values);
                await loadConcierge();
              },
              'Completion review recorded.'
            )));
          } else if (state === 'DISPUTED' && detail.completion_recorded) {
            detailHost.append(element('p', 'record-meta', 'This dispute was raised after completion. A second completion is not permitted; use the documented dispute-handling and privacy/safeguarding procedures.'));
          }
        } catch (error) {
          setStatus(error instanceof Error ? error.message : 'Booking detail is unavailable.', true);
        }
      }));
      itemsHost.append(card);
    }
    setStatus((data.items || []).length ? 'Operational queue loaded. Private details are available only after assignment.' : 'No booking requests are currently in your queue.');
  }

  async function loadSafety() {
    setStatus('Loading safeguarding review queue…');
    const data = await api('/safety/bookings');
    clear(itemsHost);
    for (const booking of data.items || []) {
      const card = recordCard(booking.service_code || 'Safeguarding case', booking.status);
      card.append(element('p', 'record-meta', booking.jurisdiction_code + ' · ' + (booking.review_outcome || 'Review required')));
      const outcome = selectField('Review outcome', 'outcome', [
        ['CLEARED', 'Cleared'], ['BLOCKED', 'Blocked'], ['ESCALATE', 'Escalate']
      ]);
      const reason = field('Reason code', 'reason_code', 'text', 'SAFEGUARDING_REVIEW');
      card.append(form('Record independent safeguarding decision', [outcome, reason], 'Record decision', values => runAction(async () => {
        await api('/safety/bookings/' + encodeURIComponent(booking.booking_id) + '/review', 'POST', values);
        await loadSafety();
      }, 'Safeguarding decision recorded.')));
      itemsHost.append(card);
    }
    setStatus((data.items || []).length ? 'Review queue loaded. Only limited operational metadata is displayed.' : 'No safeguarding reviews are waiting.');
  }

  const loaders = {
    client: loadClient,
    companion: loadCompanion,
    concierge: loadConcierge,
    safety: loadSafety
  };
  if (!loaders[role]) {
    setStatus('This portal is not configured.', true);
    return;
  }
  loaders[role]().catch(error => setStatus(error instanceof Error ? error.message : 'Portal could not be loaded.', true));
})();
