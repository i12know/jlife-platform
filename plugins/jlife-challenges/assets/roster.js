/* The My Group page never starts with roster names. Keep them out of history snapshots too. */
(() => {
  'use strict';
  const details = document.querySelector('.jl-group-roster');
  if (!details) return;

  // The wide layout follows this class, not :has() (#394): set at load, so a server-opened roster is covered, and on every toggle.
  const head = details.parentElement;
  const syncOpen = () => {
    if (head && head.classList && head.classList.contains('jl-group-head')) head.classList.toggle('is-roster-open', details.open);
  };
  syncOpen();
  details.addEventListener('toggle', syncOpen);
  if (!window.fetch || !window.AbortController) return;

  const panel = details.querySelector('[data-roster-url]');
  const names = panel.querySelector('[data-roster-names]');
  const loading = panel.querySelector('[data-roster-loading]');
  const status = panel.querySelector('[data-roster-status]');
  const count = details.querySelector('.jl-member-count');
  let pending;
  let onPage = true;

  function clear() {
    names.textContent = '';
    loading.hidden = true;
    status.hidden = false;
    if (pending) pending.abort();
    pending = undefined;
  }

  function canShow() {
    return onPage && details.open && !document.hidden && navigator.onLine !== false;
  }

  async function refresh() {
    clear();
    if (!canShow()) return;
    const request = new AbortController();
    pending = request;
    loading.hidden = false;
    status.hidden = true;
    try {
      const response = await fetch(panel.dataset.rosterUrl, {
        method: 'POST',
        mode: 'same-origin',
        credentials: 'same-origin',
        redirect: 'error',
        cache: 'no-store',
        headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': panel.dataset.rosterNonce },
        body: JSON.stringify({ campaign_id: Number(panel.dataset.rosterCampaign), group_id: Number(panel.dataset.rosterGroup) }),
        signal: request.signal,
      });
      if (!response.ok) return;
      const data = await response.json();
      if (pending !== request || !canShow() || typeof data?.html !== 'string' || typeof data.count !== 'string') return;
      // Only this same-origin, nonce-checked route supplies the already-escaped fragment.
      names.innerHTML = data.html;
      count.textContent = data.count;
    } catch {
      // The empty roster and localized status remain in place on a failed request.
    } finally {
      if (pending === request) {
        pending = undefined;
        loading.hidden = true;
        status.hidden = !canShow() || names.hasChildNodes();
      }
    }
  }

  details.addEventListener('toggle', refresh);
  window.addEventListener('pagehide', () => {
    onPage = false;
    clear();
  });
  window.addEventListener('pageshow', (event) => {
    const restored = event.persisted || !onPage;
    onPage = true;
    if (restored) refresh();
  });
  document.addEventListener('visibilitychange', refresh);
  window.addEventListener('offline', clear);
  window.addEventListener('online', refresh);
  refresh();
})();
