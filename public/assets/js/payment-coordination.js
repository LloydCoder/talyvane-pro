(() => {
  'use strict';

  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const feedback = document.querySelector('[data-payment-feedback]');
  const setFeedback = (message, error = false) => {
    if (!feedback) return;
    feedback.textContent = message;
    feedback.dataset.state = error ? 'error' : 'success';
  };
  const request = async (url, options = {}) => {
    const response = await fetch(url, {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { Accept: 'application/json', ...(options.headers || {}) },
      ...options
    });
    const type = response.headers.get('content-type') || '';
    const body = type.includes('application/json') ? await response.json() : null;
    if (!response.ok || !body || body.status === 'NOT_AVAILABLE' || body.status === 'REQUEST_REJECTED') {
      throw new Error(body?.message || 'This action is unavailable. Refresh the page or contact administration.');
    }
    return body;
  };
  const post = (url, data) => {
    data.set('_csrf', csrf);
    return request(url, { method: 'POST', body: data });
  };
  const node = (tag, text, className) => {
    const element = document.createElement(tag);
    if (text !== undefined) element.textContent = String(text);
    if (className) element.className = className;
    return element;
  };
  const money = (minor, currency) => {
    const value = Number(minor);
    return Number.isFinite(value) ? currency + ' ' + (value / 100).toFixed(2) : 'Amount unavailable';
  };
  const formData = form => new FormData(form);
  const addButton = (parent, label, action, id, kind = 'button') => {
    const button = node('button', label);
    button.type = kind;
    button.dataset.action = action;
    button.dataset.id = id;
    parent.append(button);
    return button;
  };

  const loadApprovals = async () => {
    const target = document.querySelector('[data-payment-approvals]');
    if (!target) return;
    target.replaceChildren(node('p', 'Loading approval queue…'));
    try {
      const result = await request('/admin/payments/approvals/pending');
      target.replaceChildren();
      if (!result.approvals.length) target.append(node('p', 'No provider approvals are waiting for review.'));
      for (const approval of result.approvals) {
        const card = node('article', undefined, 'payment-list-card');
        card.append(node('h3', approval.provider_name + ' · ' + approval.method_code));
        card.append(node('p', approval.legal_entity + ' · ' + approval.jurisdiction_code));
        card.append(node('p', approval.activity_scope));
        card.append(node('p', 'Evidence reference: ' + approval.evidence_reference));
        card.append(node('p', 'Effective: ' + approval.effective_at + ' UTC · Expires: ' + approval.expires_at + ' UTC'));
        addButton(card, 'Approve independently', 'approve-approval', approval.id);
        target.append(card);
      }
    } catch (error) {
      target.replaceChildren(node('p', error.message));
    }
  };

  const loadActiveApprovals = async () => {
    const target = document.querySelector('[data-payment-active-approvals]');
    if (!target) return;
    try {
      const result = await request('/admin/payments/approvals/active');
      target.replaceChildren();
      if (!result.approvals.length) target.append(node('p', 'No currently effective provider approvals.'));
      for (const approval of result.approvals) {
        const card = node('article', undefined, 'payment-list-card');
        card.append(node('h3', approval.provider_name + ' · ' + approval.method_code));
        card.append(node('p', approval.legal_entity + ' · ' + approval.jurisdiction_code));
        card.append(node('p', approval.activity_scope));
        card.append(node('p', 'Expires: ' + approval.expires_at + ' UTC'));
        addButton(card, 'Suspend approval', 'suspend-approval', approval.id);
        target.append(card);
      }
    } catch (error) { target.replaceChildren(node('p', error.message)); }
  };

  const loadReceipts = async () => {
    const target = document.querySelector('[data-payment-receipts]');
    if (!target) return;
    try {
      const result = await request('/admin/payments/receipts');
      target.replaceChildren();
      if (!result.receipts.length) target.append(node('p', 'No receipts are awaiting manual review.'));
      for (const receipt of result.receipts) {
        const card = node('article', undefined, 'payment-list-card');
        card.append(node('h3', 'Receipt ' + receipt.id));
        card.append(node('p', 'Booking: ' + receipt.booking_id));
        card.append(node('p', money(receipt.amount_minor, receipt.currency_code) + ' · Submitted: ' + receipt.created_at));
        addButton(card, 'Review receipt', 'open-receipt', receipt.id);
        target.append(card);
      }
    } catch (error) {
      target.replaceChildren(node('p', error.message));
    }
  };

  const openReceipt = async id => {
    const target = document.querySelector('[data-payment-receipt-detail]');
    if (!target) return;
    try {
      const result = await request('/admin/payments/receipts/' + encodeURIComponent(id));
      target.replaceChildren();
      const card = node('article', undefined, 'payment-list-card');
      card.append(node('h3', 'Manual receipt review'));
      card.append(node('p', 'Booking: ' + result.receipt.booking_id));
      card.append(node('p', money(result.receipt.amount_minor, result.receipt.currency_code)));
      const reference = node('pre', result.receipt.reference);
      reference.className = 'payment-sensitive-reference';
      card.append(node('p', 'Client-submitted reference (verify independently with the provider):'));
      card.append(reference);
      const form = node('form');
      form.dataset.paymentAction = 'receipt-review';
      form.dataset.id = id;
      const reason = node('input');
      reason.name = 'reason_code';
      reason.required = true;
      reason.maxLength = 64;
      reason.placeholder = 'MANUAL_PROVIDER_CONFIRMATION';
      const label = node('label', 'Decision reason code');
      label.append(reason);
      form.append(label);
      addButton(form, 'Mark manually verified', 'receipt-verify', id, 'submit');
      addButton(form, 'Reject receipt', 'receipt-reject', id, 'submit');
      card.append(form);
      target.append(card);
    } catch (error) {
      setFeedback(error.message, true);
    }
  };

  const loadClientTerms = async () => {
    const target = document.querySelector('[data-client-terms]');
    if (!target) return;
    try {
      const result = await request('/account/payment/terms');
      target.replaceChildren();
      if (!result.terms.length) target.append(node('p', 'No payment terms have been prepared for your bookings.'));
      for (const terms of result.terms) {
        const card = node('article', undefined, 'payment-list-card');
        card.append(node('h3', 'Booking ' + terms.booking_id));
        card.append(node('p', money(terms.deposit_amount_minor, terms.currency_code) + ' reservation deposit'));
        card.append(node('p', terms.acknowledged_at ? 'Acknowledged' : 'Acknowledgement required'));
        addButton(card, 'View terms', 'open-terms', terms.id);
        if (!terms.acknowledged_at) addButton(card, 'Acknowledge terms', 'acknowledge-terms', terms.id);
        target.append(card);
      }
    } catch (error) { target.replaceChildren(node('p', error.message)); }
  };

  const openTerms = async id => {
    const target = document.querySelector('[data-client-terms]');
    try {
      const result = await request('/account/payment/terms/' + encodeURIComponent(id));
      const terms = result.terms;
      const card = node('article', undefined, 'payment-list-card');
      card.append(node('h3', 'Terms for booking ' + terms.booking_id));
      card.append(node('p', 'Total: ' + money(terms.total_amount_minor, terms.currency_code)));
      card.append(node('p', 'Deposit: ' + money(terms.deposit_amount_minor, terms.currency_code)));
      card.append(node('p', 'Deposit due: ' + terms.deposit_due_at + ' UTC'));
      for (const [label, value] of [['Balance due', terms.balance_due_condition], ['Cancellation', terms.cancellation_terms], ['Rescheduling', terms.reschedule_terms], ['Refunds', terms.refund_terms]]) {
        card.append(node('h4', label));
        card.append(node('p', value));
      }
      target.prepend(card);
    } catch (error) { setFeedback(error.message, true); }
  };

  const loadClientInstructions = async () => {
    const target = document.querySelector('[data-client-instructions]');
    if (!target) return;
    try {
      const result = await request('/account/payment/instructions');
      target.replaceChildren();
      if (!result.instructions.length) target.append(node('p', 'No active private payment instructions are available.'));
      for (const item of result.instructions) {
        const card = node('article', undefined, 'payment-list-card');
        card.append(node('h3', 'Booking ' + item.booking_id));
        card.append(node('p', 'Expires: ' + item.expires_at + ' UTC'));
        addButton(card, 'View secure instructions', 'open-instructions', item.id);
        target.append(card);
      }
    } catch (error) { target.replaceChildren(node('p', error.message)); }
  };

  const openInstructions = async id => {
    const target = document.querySelector('[data-client-instruction-detail]');
    if (!target) return;
    try {
      const result = await request('/account/payment/instructions/' + encodeURIComponent(id));
      target.replaceChildren();
      const card = node('article', undefined, 'payment-list-card');
      card.append(node('h2', 'Private payment instructions'));
      card.append(node('p', 'Expires: ' + result.expires_at + ' UTC'));
      const instructions = node('pre', result.instructions);
      instructions.className = 'payment-sensitive-reference';
      card.append(instructions);
      const form = node('form');
      form.dataset.paymentAction = 'receipt';
      form.dataset.id = id;
      const amount = node('input'); amount.name = 'amount_minor'; amount.type = 'number'; amount.min = '1'; amount.required = true;
      const currency = node('input'); currency.name = 'currency_code'; currency.maxLength = 3; currency.pattern = '[A-Z]{3}'; currency.required = true;
      const reference = node('input'); reference.name = 'reference'; reference.maxLength = 512; reference.required = true;
      for (const [labelText, input] of [['Amount paid (minor units)', amount], ['Currency', currency], ['Transaction reference', reference]]) {
        const label = node('label', labelText); label.append(input); form.append(label);
      }
      addButton(form, 'Submit receipt for manual review', 'submit-receipt', id, 'submit');
      card.append(form);
      target.append(card);
    } catch (error) { setFeedback(error.message, true); }
  };

  document.addEventListener('submit', async event => {
    const form = event.target.closest('form[data-payment-action]');
    if (!form) return;
    event.preventDefault();
    const action = form.dataset.paymentAction;
    const data = formData(form);
    try {
      let url = '';
      if (action === 'approval') url = '/admin/payments/approvals';
      if (action === 'terms') url = '/admin/payments/bookings/' + encodeURIComponent(data.get('booking_id')) + '/terms';
      if (action === 'instructions') {
        url = '/admin/payments/bookings/' + encodeURIComponent(data.get('booking_id')) + '/instructions';
        data.set('expires_at', String(Math.floor(new Date(data.get('expires_at') + 'Z').getTime() / 1000)));
      }
      if (action === 'receipt') url = '/account/payment/instructions/' + encodeURIComponent(form.dataset.id) + '/receipt';
      if (action === 'receipt-review') {
        url = '/admin/payments/receipts/' + encodeURIComponent(form.dataset.id) + '/review';
        data.set('decision', form.dataset.decision || 'VERIFY');
      }
      const result = await post(url, data);
      setFeedback('Saved: ' + result.status);
      if (action === 'approval') { form.reset(); await loadApprovals(); }
      if (action === 'terms') form.reset();
      if (action === 'instructions') form.reset();
      if (action === 'receipt') { form.reset(); await loadClientInstructions(); }
      if (action === 'receipt-review') { await loadReceipts(); document.querySelector('[data-payment-receipt-detail]')?.replaceChildren(); }
    } catch (error) { setFeedback(error.message, true); }
  });

  document.addEventListener('click', async event => {
    const button = event.target.closest('button[data-action],button[data-payment-refresh]');
    if (!button) return;
    if (button.dataset.paymentRefresh) {
      if (button.dataset.paymentRefresh === 'approvals') await loadApprovals();
      if (button.dataset.paymentRefresh === 'active-approvals') await loadActiveApprovals();
      if (button.dataset.paymentRefresh === 'receipts') await loadReceipts();
      if (button.dataset.paymentRefresh === 'terms') await loadClientTerms();
      if (button.dataset.paymentRefresh === 'instructions') await loadClientInstructions();
      return;
    }
    const id = button.dataset.id;
    try {
      if (button.dataset.action === 'approve-approval') {
        const data = new FormData(); data.set('review_reason', 'INDEPENDENT_WRITTEN_APPROVAL_REVIEW');
        await post('/admin/payments/approvals/' + encodeURIComponent(id) + '/approve', data);
        setFeedback('Approval independently recorded.'); await loadApprovals();
      }
      if (button.dataset.action === 'suspend-approval') {
        const data = new FormData(); data.set('reason_code', 'ADMIN_REQUESTED_SUSPENSION');
        await post('/admin/payments/approvals/' + encodeURIComponent(id) + '/suspend', data);
        setFeedback('Approval suspended and its active instructions revoked.');
        await loadActiveApprovals();
      }
      if (button.dataset.action === 'open-receipt') await openReceipt(id);
      if (button.dataset.action === 'open-terms') await openTerms(id);
      if (button.dataset.action === 'acknowledge-terms') {
        await post('/account/payment/terms/' + encodeURIComponent(id) + '/acknowledge', new FormData());
        setFeedback('Terms acknowledgement recorded.'); await loadClientTerms();
      }
      if (button.dataset.action === 'open-instructions') await openInstructions(id);
      if (button.dataset.action === 'receipt-verify' || button.dataset.action === 'receipt-reject') {
        const form = button.closest('form');
        form.dataset.paymentAction = 'receipt-review';
        form.dataset.decision = button.dataset.action === 'receipt-verify' ? 'VERIFY' : 'REJECT';
        form.requestSubmit(button);
      }
    } catch (error) { setFeedback(error.message, true); }
  });

  loadApprovals();
  loadActiveApprovals();
  loadReceipts();
  loadClientTerms();
  loadClientInstructions();
})();
