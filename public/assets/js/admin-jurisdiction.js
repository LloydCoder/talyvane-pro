(() => {
  "use strict";

  const status = document.getElementById("jurisdiction-status");
  if (!(status instanceof HTMLElement)) return;

  document.addEventListener("submit", async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches("[data-admin-form]")) return;
    event.preventDefault();

    const submit = form.querySelector('button[type="submit"]');
    if (submit instanceof HTMLButtonElement) submit.disabled = true;
    status.textContent = "Submitting securely…";

    try {
      const response = await fetch(form.action, {
        method: "POST",
        body: new FormData(form),
        credentials: "same-origin",
        headers: { Accept: "application/json" },
        cache: "no-store",
      });
      const payload = await response.json().catch(() => ({}));
      if (!response.ok) {
        const message = typeof payload.message === "string"
          ? payload.message
          : "The operation was rejected. Check permissions, MFA freshness, CSRF and submitted values.";
        status.textContent = message;
        return;
      }
      status.textContent = typeof payload.status === "string"
        ? payload.status.replaceAll("_", " ")
        : "Operation completed.";
      window.location.reload();
    } catch {
      status.textContent = "The request could not be completed. Check the connection and retry.";
    } finally {
      if (submit instanceof HTMLButtonElement) submit.disabled = false;
    }
  });
})();
