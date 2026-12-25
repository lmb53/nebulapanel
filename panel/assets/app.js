// Nebula Panel — live control panel client
(function () {
  const META = (n) => document.querySelector(`meta[name="${n}"]`)?.content || '';
  const BASE = META('base-url');
  const CSRF = META('csrf-token');
  const api = (endpoint) => {
    endpoint = String(endpoint);
    const separator = endpoint.indexOf('&');
    const name = separator === -1 ? endpoint : endpoint.slice(0, separator);
    const query = separator === -1 ? '' : endpoint.slice(separator + 1);
    const target = new URL(`${BASE || ''}/`, window.location.origin);
    target.searchParams.set('r', `api/${name}`);
    new URLSearchParams(query).forEach((value, key) => target.searchParams.append(key, value));
    return target.pathname + target.search;
  };

  // Apply the persisted theme immediately (before any DOMContentLoaded handler,
  // e.g. code editors) so light/dark is settled when views initialise.
  // With no saved choice the panel follows the operating system preference.
  const prefersLight = () => { try { return window.matchMedia('(prefers-color-scheme: light)').matches; } catch (e) { return false; } };
  const savedTheme = () => { try { return localStorage.getItem('nebula-theme'); } catch (e) { return null; } };
  document.documentElement.classList.toggle('light', savedTheme() === 'light' || (!savedTheme() && prefersLight()));

  // A 401 means the panel session ended (idle timeout, password change, or
  // the account was disabled). Say so once instead of failing every poll with
  // a cryptic error, and stop background polling so the toast stays readable.
  let sessionLost = false;
  function noteSessionExpired(status) {
    if (status !== 401 || sessionLost) return;
    sessionLost = true;
    toast('Your session has expired. Reload the page to sign in again. Unsaved editor drafts are kept in this tab.', 'error');
  }

  // Background polls (live metrics, auto-refreshing lists) pass
  // {background: true}: the server then does not count them as activity, so
  // an unattended tab still reaches the idle timeout.
  async function apiGet(endpoint, opts = {}) {
    let r;
    const headers = { Accept: 'application/json' };
    if (opts.background) headers['X-Nebula-Background'] = '1';
    try {
      r = await fetch(api(endpoint), { headers });
    } catch (e) {
      throw new Error('Network request failed — check your connection to the server.');
    }
    noteSessionExpired(r.status);
    const type = (r.headers.get('content-type') || '').toLowerCase();
    const text = await r.text();
    let data;
    try { data = JSON.parse(text); }
    catch (e) {
      const detail = text.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 2000);
      data = { ok: false, error: detail || `Invalid server response (HTTP ${r.status})` };
    }
    if (!type.includes('application/json') && r.ok) {
      throw new Error(data.error || `Unexpected response type (HTTP ${r.status})`);
    }
    if (!r.ok) throw new Error(data.error || 'HTTP ' + r.status);
    return data;
  }
  // Sensitive actions (API tokens, panel users) need a recent sign-in. When
  // the server answers reauth_required, ask for the password (and a
  // two-factor code when the account uses one), confirm it, and retry once.
  async function reauthenticate(info) {
    const password = await promptDialog('Password', '', {
      title: 'Confirm it’s you', icon: 'lock-keyhole', type: 'password', autocomplete: 'current-password', confirmLabel: 'Continue',
      message: info.message || 'This change needs you to confirm your password.',
    });
    if (password === null) return false;
    let code = '';
    if (info.mfa) {
      const entered = await promptDialog('Authentication code', '', {
        title: 'Two-factor code', mono: true, autocomplete: 'one-time-code', confirmLabel: 'Confirm',
        message: 'Enter the 6-digit code from your authenticator app, or a recovery code.',
      });
      if (entered === null) return false;
      code = entered;
    }
    const res = await apiPostOnce('account', { action: 'reauth', password, code });
    if (!res.ok) toast(res.error || 'That did not match.', 'error');
    return !!res.ok;
  }
  async function apiPost(endpoint, body) {
    const res = await apiPostOnce(endpoint, body);
    if (res && res.code === 'reauth_required' && await reauthenticate(res.reauth || {})) {
      return apiPostOnce(endpoint, body);
    }
    return res;
  }
  async function apiPostOnce(endpoint, body) {
    try {
      const r = await fetch(api(endpoint), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF, Accept: 'application/json' },
        body: JSON.stringify(body || {}),
      });
      noteSessionExpired(r.status);
      const type = (r.headers.get('content-type') || '').toLowerCase();
      const text = await r.text();
      if (!type.includes('application/json')) {
        const detail = text.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 2000);
        return { ok: false, error: detail || `Unexpected response type (HTTP ${r.status})` };
      }
      try {
        const data = JSON.parse(text);
        return r.ok ? data : { ...data, ok: false, error: data.message || data.error || `HTTP ${r.status}` };
      } catch (e) {
        return {
          ok: false,
          error: text.trim().slice(0, 8000) || `Invalid server response (HTTP ${r.status})`,
        };
      }
    } catch (e) {
      return { ok: false, error: e?.message || 'Network request failed' };
    }
  }

  // ---- Background jobs ----------------------------------------------------
  // Long actions run on the server as background jobs, so a closed tab or a
  // dropped connection cannot stop a backup or install half way. streamPost()
  // starts the job and follows its event log; the Jobs menu re-attaches later.
  const JOB_ENDPOINTS = new Set(['apps', 'backups', 'compose', 'file-extract', 'git', 'mail', 'php', 'pma',
    'provision', 'sites', 'ssl', 'updates', 'databases']);
  const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
  async function followJob(id, onEvent) {
    let offset = 0, delay = 300, failures = 0;
    for (;;) {
      let res;
      try {
        res = await apiGet(`jobs&id=${encodeURIComponent(id)}&offset=${offset}`, { background: true });
        failures = 0;
      } catch (e) {
        if (sessionLost) return { ok: false, error: 'Your session ended. The action keeps running on the server; sign in again and open Jobs to see how it finished.' };
        failures += 1;
        if (failures > 40) return { ok: false, error: (e?.message || 'Lost contact with the server') + ' — the action may still be running; check Jobs.' };
        await sleep(Math.min(5000, 500 * failures));
        continue;
      }
      (res.events || []).forEach((event) => { if (onEvent) onEvent(event); });
      offset = Number.isFinite(res.offset) ? res.offset : offset;
      const job = res.job || {};
      if (job.status === 'done' || job.status === 'failed') {
        // The log arrives in parts of about a megabyte: fetch the rest first.
        if ((res.events || []).length) continue;
        refreshJobs();
        return job.result || { ok: job.status === 'done', error: job.status === 'failed' ? 'The action failed' : undefined };
      }
      await sleep(delay);
      delay = Math.min(1500, delay + 150);
    }
  }
  async function streamPost(endpoint, body, onEvent) {
    const name = String(endpoint).split('&')[0];
    if (!JOB_ENDPOINTS.has(name)) return streamPostDirect(endpoint, body, onEvent);
    const started = await apiPost('jobs', { action: 'start', endpoint: name, body: body || {} });
    if (!started.ok || !started.job) return started;
    if (onEvent) onEvent({ type: 'job', job: started.job });
    refreshJobs();
    return followJob(started.job.id, onEvent);
  }

  /** POST JSON and consume newline-delimited progress events as they arrive. */
  async function streamPostDirect(endpoint, body, onEvent) {
    try {
      const r = await fetch(api(endpoint) + '&stream=1', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF, Accept: 'application/x-ndjson' },
        body: JSON.stringify(body || {}),
      });
      noteSessionExpired(r.status);
      if (!r.body || !r.body.getReader) return await r.json();
      const reader = r.body.getReader();
      const decoder = new TextDecoder();
      let pending = '';
      let result = null;
      let rawError = '';
      const consumeLine = (line) => {
        if (!line.trim()) return;
        let event;
        try {
          event = JSON.parse(line);
        } catch (e) {
          // Preserve PHP/proxy errors in the visible output without letting one
          // malformed line discard the rest of a long-running operation.
          rawError += (rawError ? '\n' : '') + line;
          if (onEvent) onEvent({ type: 'output', channel: 'stderr', text: line + '\n' });
          return;
        }
        if (event.type === 'result') result = event.result;
        else if (typeof event.ok === 'boolean') result = event;
        if (onEvent) onEvent(event);
      };
      while (true) {
        const { value, done } = await reader.read();
        pending += decoder.decode(value || new Uint8Array(), { stream: !done });
        const lines = pending.split(/\r?\n/);
        pending = lines.pop() || '';
        for (const line of lines) consumeLine(line);
        if (done) break;
      }
      consumeLine(pending);
      return result || {
        ok: false,
        error: rawError.trim().slice(0, 8000) || `Stream ended without a result (HTTP ${r.status})`,
      };
    } catch (e) {
      return { ok: false, error: e?.message || 'Network request failed' };
    }
  }

  function fmtBytes(b) {
    b = Number(b);
    if (!Number.isFinite(b) || b <= 0) return '0 B';
    const u = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    // Clamp: values under 1 byte would index -1, and huge values past PB.
    const i = Math.max(0, Math.min(u.length - 1, Math.floor(Math.log(b) / Math.log(1024))));
    return (b / Math.pow(1024, i)).toFixed(i === 0 ? 0 : 1) + ' ' + u[i];
  }

  // ---- CodeMirror theming -------------------------------------------------
  // Editors registered here follow the active light/dark panel theme.
  const codeMirrors = new Set();
  const cmTheme = () => (document.documentElement.classList.contains('light') ? 'default' : 'material-darker');
  function registerCM(cm) {
    if (!cm) return cm;
    codeMirrors.add(cm);
    cm.setOption('theme', cmTheme());
    // CodeMirror types into its own hidden field, which needs a name too.
    cm.getInputField?.()?.setAttribute('aria-label', cm.getTextArea?.()?.getAttribute('aria-label') || 'Code editor');
    return cm;
  }
  function syncCmThemes() {
    const theme = cmTheme();
    codeMirrors.forEach((cm) => cm.setOption('theme', theme));
  }

  // Copy text to the clipboard with a fallback for insecure contexts. The
  // async Clipboard API is unavailable over plain HTTP (the panel's default
  // when accessed by IP), where navigator.clipboard is undefined — fall back to
  // a hidden textarea + execCommand so "Copy" works there too. Returns a promise.
  async function copyText(text) {
    text = String(text ?? '');
    if (navigator.clipboard && window.isSecureContext) {
      try { await navigator.clipboard.writeText(text); return true; } catch (e) { /* fall through */ }
    }
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.cssText = 'position:fixed;top:0;left:0;opacity:0;pointer-events:none';
    document.body.appendChild(ta);
    ta.focus(); ta.select();
    let ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    ta.remove();
    return ok;
  }

  // ---- Cross-widget refresh bus -------------------------------------------
  // A page can render the same server state through several independent view
  // scripts (Docker draws containers in one block and compose stacks in
  // another). Without a shared signal, an action handled by one block leaves
  // every other block showing pre-action state until a full page reload.
  // Each block registers its own loader here; any mutation calls refreshAll().
  const refreshers = new Set();
  function registerRefresh(fn) {
    if (typeof fn === 'function') { refreshers.add(fn); }
    return fn;
  }
  // `delay` re-runs the refresh once more after the given ms. Some backends
  // (docker compose up) return before the daemon has finished registering
  // every container, so an immediate read can still miss it.
  function refreshAll(delay) {
    refreshers.forEach((fn) => { try { fn(); } catch (e) { /* a stale widget must not block the rest */ } });
    if (delay) { setTimeout(() => refreshers.forEach((fn) => { try { fn(); } catch (e) {} }), delay); }
  }

  // Public API for per-module view scripts (available by DOMContentLoaded).
  window.Nebula = { api, apiGet, apiPost, streamPost, followJob, toast, copyText, fmtBytes, fmtDate, cmTheme, registerCM, registerRefresh, refreshAll,
    confirm: confirmDialog, prompt: promptDialog, runTask, bulkSelect: (table, actions) => bulkSelect(table, actions), updateSvcBadge, updateSvcEnabled, dialog, validateForm, setFieldError, clearFieldError, setBusy, colorFor, openEditor,
    fmtRelative: (value) => fmtRelative(value), cssVar: (name) => cssVar(name), withAlpha: (color, alpha) => withAlpha(color, alpha) };

  // ---- Toasts -------------------------------------------------------------
  function toast(msg, type = 'success') {
    const stack = document.getElementById('toastStack');
    if (!stack) return;
    const icons = { success: 'check-circle-2', error: 'x-circle', warning: 'alert-triangle', info: 'info' };
    const el = document.createElement('div');
    el.className = 'toast toast-' + (icons[type] ? type : 'info');
    const icon = document.createElement('i');
    icon.dataset.lucide = icons[type] || 'info';
    icon.className = 'toast-icon';
    const copy = document.createElement('div');
    copy.className = 'toast-msg';
    copy.style.whiteSpace = 'pre-wrap';
    copy.style.wordBreak = 'break-word';
    copy.style.flex = '1';
    copy.textContent = String(msg);
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'toast-close';
    close.setAttribute('aria-label', 'Dismiss message');
    close.textContent = '×';
    close.addEventListener('click', () => el.remove());
    el.append(icon, copy, close);
    stack.appendChild(el);
    if (window.lucide) lucide.createIcons();
    // Errors remain until explicitly dismissed, so command output and
    // certificate failures cannot disappear before the user has read them.
    if (type !== 'error') {
      setTimeout(() => { el.style.opacity = '0'; el.style.transition = '.3s'; setTimeout(() => el.remove(), 300); }, 3500);
    }
  }
  window.nebulaToast = toast;

  // Many actions reload the page shortly after a partial success (a batch
  // upload or delete where some items failed). Undismissed error toasts must
  // survive that reload, or the reason for the failure vanishes unread.
  const CARRY_KEY = 'nebula-carry-errors';
  const pageKey = () => location.pathname + location.search;
  window.addEventListener('pagehide', () => {
    const msgs = Array.from(document.querySelectorAll('#toastStack .toast-error .toast-msg')).map((el) => el.textContent).filter(Boolean);
    try {
      if (msgs.length) sessionStorage.setItem(CARRY_KEY, JSON.stringify({ page: pageKey(), at: Date.now(), msgs: msgs.slice(-5) }));
      else sessionStorage.removeItem(CARRY_KEY);
    } catch (e) { /* storage unavailable */ }
  });
  function restoreCarriedErrors() {
    let saved = null;
    try { saved = JSON.parse(sessionStorage.getItem(CARRY_KEY) || 'null'); sessionStorage.removeItem(CARRY_KEY); } catch (e) { return; }
    if (!saved || saved.page !== pageKey() || Date.now() - (saved.at || 0) > 60000 || !Array.isArray(saved.msgs)) return;
    saved.msgs.forEach((msg) => toast(String(msg), 'error'));
  }


  // ---- Shared formatting --------------------------------------------------
  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  // Times are shown in the server's timezone everywhere, matching the pages
  // the server renders (cron schedules and logs use it too); hovering a time
  // shows the zone and how long ago it was.
  const SERVER_TZ = META('server-timezone');
  let tzFormatter = null;
  try {
    tzFormatter = new Intl.DateTimeFormat('en-GB', { timeZone: SERVER_TZ || undefined, day: 'numeric', month: 'numeric', year: 'numeric',
      hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
  } catch (e) { tzFormatter = null; }
  /** One date format across the panel: "7 Oct 2026, 09:21" (server time). */
  function fmtDate(value, withTime = true) {
    if (value === null || value === undefined || value === '' || value === 0) return '—';
    const d = value instanceof Date ? value : new Date(typeof value === 'number' && value < 1e12 ? value * 1000 : value);
    if (Number.isNaN(d.getTime())) return String(value);
    if (tzFormatter) {
      const p = {};
      tzFormatter.formatToParts(d).forEach((part) => { p[part.type] = part.value; });
      // Month names come from MONTHS: Intl's en-GB says "Sept", the server "Sep".
      const date = `${Number(p.day)} ${MONTHS[Number(p.month) - 1]} ${p.year}`;
      return withTime ? `${date}, ${p.hour}:${p.minute}` : date;
    }
    const date = `${d.getDate()} ${MONTHS[d.getMonth()]} ${d.getFullYear()}`;
    if (!withTime) return date;
    return `${date}, ${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
  }
  /** Hover text for <time datetime> elements: zone and relative age. */
  function decorateTimes(root = document) {
    root.querySelectorAll?.('time[datetime]:not([title])').forEach((el) => {
      const when = new Date(el.getAttribute('datetime'));
      if (Number.isNaN(when.getTime())) return;
      el.title = `${fmtDate(when)} ${SERVER_TZ ? '(' + SERVER_TZ + ')' : ''} · ${fmtRelative(when.getTime())}`.trim();
    });
  }

  // ---- Theme-aware colours -----------------------------------------------
  const cssVar = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  // Canvas (Chart.js) cannot resolve CSS variables, so charts read the
  // resolved theme colour and derive translucent fills from it.
  const withAlpha = (color, alpha) => {
    const m = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(String(color).trim());
    if (!m) return color;
    let h = m[1];
    if (h.length === 3) h = h.split('').map((c) => c + c).join('');
    const n = parseInt(h, 16);
    return `rgba(${(n >> 16) & 255},${(n >> 8) & 255},${n & 255},${alpha})`;
  };
  const themeColor = (name, fallback) => cssVar(name) || fallback;
  const thresholds = (() => {
    const [warn, crit] = META('health-thresholds').split(',').map(Number);
    return { warn: Number.isFinite(warn) && warn > 0 ? warn : 80, crit: Number.isFinite(crit) && crit > 0 ? crit : 90 };
  })();
  /** Meter colour from the configured health thresholds (Settings). */
  function colorFor(pct) {
    if (pct == null) return 'var(--slate-500)';
    if (pct >= thresholds.crit) return 'var(--red-500)';
    if (pct >= thresholds.warn) return 'var(--orange-500)';
    return 'var(--emerald-500)';
  }

  // ---- Busy state + inline validation ------------------------------------
  function setBusy(button, busy) {
    if (!button) return;
    button.disabled = !!busy;
    button.classList.toggle('btn-loading', !!busy);
    button.setAttribute('aria-busy', busy ? 'true' : 'false');
  }
  function clearFieldError(input) {
    input.removeAttribute('aria-invalid');
    const next = input.parentElement?.querySelector(`.field-error[data-for="${input.id}"]`);
    next?.remove();
  }
  function setFieldError(input, message) {
    clearFieldError(input);
    input.setAttribute('aria-invalid', 'true');
    const err = document.createElement('div');
    err.className = 'field-error';
    err.dataset.for = input.id || '';
    err.id = (input.id || 'field') + '-error';
    err.textContent = message;
    input.setAttribute('aria-describedby', [input.getAttribute('aria-describedby') || '', err.id].join(' ').trim());
    input.insertAdjacentElement('afterend', err);
    input.addEventListener('input', () => clearFieldError(input), { once: true });
  }
  /** Run native constraint validation plus extra [input, message] pairs; shows messages inline. */
  function validateForm(form, extra = []) {
    let first = null;
    form.querySelectorAll('input, select, textarea').forEach((input) => {
      if (input.type === 'hidden' || input.hidden) return;
      clearFieldError(input);
      if (!input.checkValidity()) {
        setFieldError(input, (input.validity.patternMismatch && input.dataset.patternMessage) || (input.validity.valueMissing && input.dataset.requiredMessage) || input.validationMessage);
        first = first || input;
      }
    });
    extra.forEach(([input, message]) => { if (input && !input.hasAttribute('aria-invalid')) { setFieldError(input, message); first = first || input; } });
    first?.focus();
    return !first;
  }

  // ---- In-app dialogs (replace window.confirm / window.prompt) -----------
  /**
   * Nebula.dialog({title, message, confirmLabel, cancelLabel, danger, icon,
   *   input: {label, value, placeholder, validate}, option: {label, checked, help}})
   * resolves {ok, value, option}. input.choices: [...] shows a dropdown instead.
   */
  function dialog(opts = {}) {
    return new Promise((resolve) => {
      const returnFocus = document.activeElement;
      const overlay = document.createElement('div');
      overlay.className = 'modal-overlay';
      const box = document.createElement('div');
      box.className = 'modal';
      box.setAttribute('role', opts.danger ? 'alertdialog' : 'dialog');
      box.setAttribute('aria-modal', 'true');
      const titleId = 'dlg-' + Math.random().toString(36).slice(2);
      box.setAttribute('aria-labelledby', titleId);
      const head = document.createElement('div'); head.className = 'modal-header';
      const icon = document.createElement('div');
      icon.className = 'modal-icon' + (opts.danger ? ' danger' : (opts.warning ? ' warning' : ''));
      icon.innerHTML = `<i data-lucide="${opts.icon || (opts.danger ? 'triangle-alert' : (opts.input ? 'pencil' : 'circle-help'))}"></i>`;
      const title = document.createElement('h2'); title.className = 'modal-title'; title.id = titleId; title.textContent = opts.title || 'Are you sure?';
      head.append(icon, title);
      const body = document.createElement('div'); body.className = 'modal-body';
      if (opts.message) { const p = document.createElement('div'); p.textContent = opts.message; body.appendChild(p); }
      let input = null, option = null;
      const form = document.createElement('form'); form.noValidate = true;
      if (opts.input) {
        const id = titleId + '-input';
        const label = document.createElement('label'); label.className = 'field-label'; label.htmlFor = id; label.textContent = opts.input.label || 'Value';
        // input.choices turns the field into a dropdown.
        const choices = opts.input.choices;
        input = document.createElement(choices ? 'select' : 'input'); input.className = choices ? 'select' : 'input'; input.id = id; input.required = opts.input.required !== false;
        if (choices) choices.forEach((choice) => input.add(new Option(choice, choice)));
        else { input.placeholder = opts.input.placeholder || ''; input.autocomplete = 'off'; }
        if (opts.input.value) input.value = opts.input.value;
        if (opts.input.mono) input.classList.add('mono');
        if (opts.input.type) input.type = opts.input.type;
        if (opts.input.autocomplete) input.autocomplete = opts.input.autocomplete;
        body.append(label, input);
      }
      if (opts.option) {
        const wrap = document.createElement('label'); wrap.className = 'modal-option';
        option = document.createElement('input'); option.type = 'checkbox'; option.checked = !!opts.option.checked;
        const text = document.createElement('span'); text.textContent = opts.option.label;
        if (opts.option.help) { const help = document.createElement('div'); help.className = 'field-help'; help.textContent = opts.option.help; text.appendChild(help); }
        wrap.append(option, text); body.appendChild(wrap);
      }
      const foot = document.createElement('div'); foot.className = 'modal-footer';
      const cancel = document.createElement('button'); cancel.type = 'button'; cancel.className = 'btn btn-secondary'; cancel.textContent = opts.cancelLabel || 'Cancel';
      const ok = document.createElement('button'); ok.type = 'submit'; ok.className = 'btn ' + (opts.danger ? 'btn-danger-solid' : 'btn-primary'); ok.textContent = opts.confirmLabel || (opts.danger ? 'Delete' : 'OK');
      if (opts.danger && opts.option && opts.optionConfirmLabel) {
        option.addEventListener('change', () => { ok.textContent = option.checked ? opts.optionConfirmLabel : (opts.confirmLabel || 'Delete'); });
      }
      foot.append(cancel, ok);
      form.append(body, foot);
      box.append(head, form);
      overlay.appendChild(box);
      document.body.appendChild(overlay);
      if (window.lucide) lucide.createIcons();
      // Spaces around a name are typing slips; in a password they count.
      const inputValue = () => (input.type === 'password' ? input.value : input.value.trim());
      const finish = (confirmed) => {
        overlay.remove();
        document.removeEventListener('keydown', onKey, true);
        returnFocus?.focus?.();
        resolve({ ok: confirmed, value: input ? inputValue() : null, option: option ? option.checked : null });
      };
      const onKey = (event) => {
        if (event.key === 'Escape') { event.stopPropagation(); event.preventDefault(); finish(false); }
        else if (event.key === 'Tab') {
          const items = Array.from(box.querySelectorAll('button, input, select')).filter((el) => !el.disabled);
          const first = items[0], last = items[items.length - 1];
          if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
          else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        }
      };
      document.addEventListener('keydown', onKey, true);
      cancel.addEventListener('click', () => finish(false));
      overlay.addEventListener('mousedown', (event) => { if (event.target === overlay) finish(false); });
      form.addEventListener('submit', (event) => {
        event.preventDefault();
        if (input) {
          const error = !inputValue() && input.required ? 'This field is required.' : (opts.input.validate ? opts.input.validate(inputValue()) : '');
          if (error) { setFieldError(input, error); input.focus(); return; }
        }
        finish(true);
      });
      (input || (opts.danger ? cancel : ok)).focus();
      if (input && opts.input.selectStem) {
        const dot = input.value.lastIndexOf('.');
        input.setSelectionRange(0, dot > 0 ? dot : input.value.length);
      } else input?.select?.();
    });
  }
  async function confirmDialog(message, opts = {}) {
    if (typeof message === 'object') { opts = message; message = opts.message; }
    return (await dialog({ ...opts, message })).ok;
  }
  /**
   * Run a slow streamed action with visible progress instead of a spinning
   * button. Lines that start with "==> " become the step shown above the log.
   * Resolves with the action's result once the dialog closes (a success closes
   * itself after a moment; a failure stays open so its output can be read).
   */
  function runTask(opts = {}) {
    return new Promise((resolve) => {
      const returnFocus = document.activeElement;
      const overlay = document.createElement('div');
      overlay.className = 'modal-overlay';
      const box = document.createElement('div');
      box.className = 'modal modal-wide';
      box.setAttribute('role', 'dialog');
      box.setAttribute('aria-modal', 'true');
      const titleId = 'task-' + Math.random().toString(36).slice(2);
      box.setAttribute('aria-labelledby', titleId);
      const head = document.createElement('div'); head.className = 'modal-header';
      const icon = document.createElement('div'); icon.className = 'modal-icon task-icon';
      icon.innerHTML = '<span class="task-spinner" aria-hidden="true"></span>';
      const titleWrap = document.createElement('div'); titleWrap.style.minWidth = '0'; titleWrap.style.flex = '1';
      const title = document.createElement('h2'); title.className = 'modal-title'; title.id = titleId; title.textContent = opts.title || 'Working…';
      const step = document.createElement('div'); step.className = 'task-step'; step.setAttribute('aria-live', 'polite');
      step.textContent = opts.initialStep || 'Starting…';
      titleWrap.append(title, step);
      const timer = document.createElement('span'); timer.className = 'task-timer mono'; timer.textContent = '0:00';
      head.append(icon, titleWrap, timer);
      const body = document.createElement('div'); body.className = 'task-body';
      const log = document.createElement('pre'); log.className = 'log-pre task-log'; log.setAttribute('aria-label', 'Command output');
      const details = document.createElement('details'); details.className = 'task-details';
      const summary = document.createElement('summary'); summary.textContent = 'Show output';
      details.append(summary, log);
      if (opts.showOutput) details.open = true;
      body.appendChild(details);
      const foot = document.createElement('div'); foot.className = 'modal-footer';
      const hint = document.createElement('span'); hint.className = 'field-help'; hint.style.marginRight = 'auto';
      hint.textContent = 'This keeps running on the server if you close it or leave the page — reopen it from Jobs in the top bar.';
      const close = document.createElement('button'); close.type = 'button'; close.className = 'btn btn-secondary'; close.textContent = 'Run in background';
      foot.append(hint, close);
      box.append(head, body, foot);
      overlay.appendChild(box);
      document.body.appendChild(overlay);
      const started = Date.now();
      const tick = setInterval(() => {
        const s = Math.floor((Date.now() - started) / 1000);
        timer.textContent = `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
      }, 1000);
      let result = null, logged = 0;
      const finish = () => {
        clearInterval(tick);
        overlay.remove();
        document.removeEventListener('keydown', onKey, true);
        returnFocus?.focus?.();
        resolve(result || { ok: false, background: true, error: 'Still running in the background — see Jobs.' });
      };
      const onKey = (event) => { if (event.key === 'Escape') { event.preventDefault(); finish(); } };
      document.addEventListener('keydown', onKey, true);
      close.addEventListener('click', finish);
      const append = (text) => {
        const atEnd = log.scrollTop + log.clientHeight >= log.scrollHeight - 8;
        // Appending a node keeps long output cheap; rewriting all of it on
        // every event made the page slower the longer an install ran.
        log.append(text);
        logged += text.length;
        if (logged > 200000) { log.textContent = log.textContent.slice(-150000); logged = log.textContent.length; }
        if (atEnd) log.scrollTop = log.scrollHeight;
        const steps = text.split(/\r?\n/).filter((line) => line.startsWith('==> '));
        if (steps.length) step.textContent = steps[steps.length - 1].slice(4);
      };
      const onEvent = (event) => {
        if (event.type === 'output' && typeof event.text === 'string') append(event.text);
        if (event.type === 'step' && event.text) { step.textContent = event.text; append('==> ' + event.text + '\n'); }
      };
      (opts.jobId ? followJob(opts.jobId, onEvent) : streamPost(opts.endpoint, opts.body, onEvent)).then((res) => {
        if (!document.body.contains(overlay)) return; // closed while it ran: the job carries on server-side
        result = res || { ok: false, error: 'No result' };
        clearInterval(tick);
        close.textContent = 'Close';
        hint.textContent = '';
        icon.classList.add(result.ok ? 'success' : 'danger');
        icon.innerHTML = `<i data-lucide="${result.ok ? 'circle-check' : 'circle-x'}"></i>`;
        step.textContent = result.ok ? (opts.successMessage || 'Done') : (result.error || 'The action failed');
        if (!result.ok) { details.open = true; if (result.error && !log.textContent.includes(result.error)) append('\n' + result.error + '\n'); }
        if (window.lucide) lucide.createIcons();
        close.focus();
        if (result.ok && opts.autoClose !== false) setTimeout(() => { if (document.body.contains(overlay)) finish(); }, 1200);
      });
    });
  }
  async function promptDialog(label, value = '', opts = {}) {
    if (typeof label === 'object') { opts = label; label = opts.label; value = opts.value || ''; }
    const res = await dialog({ title: opts.title || label, ...opts, input: { label, value, placeholder: opts.placeholder, validate: opts.validate, mono: opts.mono, selectStem: opts.selectStem, type: opts.type, autocomplete: opts.autocomplete }, confirmLabel: opts.confirmLabel || 'Save' });
    return res.ok ? res.value : null;
  }

  // ---- Chart defaults -----------------------------------------------------
  function applyChartTheme() {
    if (!window.Chart) return;
    Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
    Chart.defaults.color = cssVar('--chart-text') || '#8B9AA0';
    Chart.defaults.borderColor = cssVar('--chart-grid') || 'rgba(255,255,255,.06)';
    if (liveChart) {
      const c1 = themeColor('--chart-1', '#3CC4B8'), c2 = themeColor('--chart-2', '#E0A84A');
      liveChart.data.datasets[0].borderColor = c1;
      liveChart.data.datasets[0].backgroundColor = withAlpha(c1, 0.12);
      liveChart.data.datasets[1].borderColor = c2;
      liveChart.options.scales.y.grid.color = cssVar('--chart-grid');
      liveChart.options.scales.y.ticks.color = cssVar('--chart-text');
      liveChart.options.plugins.legend.labels.color = cssVar('--chart-text');
      liveChart.update('none');
    }
  }

  // ---- Metrics rendering --------------------------------------------------
  function setBar(sel, pct, color) {
    document.querySelectorAll(sel).forEach((el) => {
      el.style.width = (pct == null ? 0 : Math.min(100, pct)) + '%';
      if (color) el.style.background = color;
      el.parentElement?.setAttribute('aria-valuenow', pct == null ? '' : String(pct));
    });
  }

  let liveChart = null;
  const SERIES_KEY = 'nebula-live-series';
  const series = (() => {
    try {
      const saved = JSON.parse(sessionStorage.getItem(SERIES_KEY) || 'null');
      if (saved && Array.isArray(saved.cpu) && Date.now() - (saved.at || 0) < 10 * 60 * 1000) return saved;
    } catch (e) { /* storage unavailable */ }
    return { cpu: [], mem: [], labels: [], at: 0 };
  })();

  function initLiveChart() {
    const ctx = document.getElementById('liveChart');
    if (!ctx || !window.Chart) return;
    applyChartTheme();
    const seed = ctx.dataset;
    if (!series.cpu.length && seed.cpu !== undefined) {
      series.labels.push(''); series.cpu.push(Number.isFinite(Number(seed.cpu)) && seed.cpu !== null ? Number(seed.cpu) : null); series.mem.push(Number(seed.mem) || 0);
    }
    const point = (c) => (c.dataset.data.length < 2 ? 3 : 0);
    liveChart = new Chart(ctx, {
      type: 'line',
      data: {
        labels: series.labels,
        datasets: [
          { label: 'CPU %', data: series.cpu, borderColor: themeColor('--chart-1', '#3CC4B8'), backgroundColor: withAlpha(themeColor('--chart-1', '#3CC4B8'), 0.12), fill: true, tension: .35, pointRadius: point, borderWidth: 1.75 },
          { label: 'Memory %', data: series.mem, borderColor: themeColor('--chart-2', '#E0A84A'), pointRadius: point, borderWidth: 1.75, tension: .35 },
        ],
      },
      options: {
        animation: false,
        spanGaps: false,
        maintainAspectRatio: false,
        plugins: { legend: { position: 'top', labels: { boxWidth: 8, boxHeight: 8, usePointStyle: true, color: cssVar('--chart-text') } } },
        scales: { x: { display: false }, y: { min: 0, max: 100, grid: { color: cssVar('--chart-grid') }, ticks: { color: cssVar('--chart-text') } } },
      },
    });
  }

  function applyMetrics(m) {
    const cpuPct = m.cpu, memPct = m.mem?.pct, diskPct = m.disk?.pct;
    const put = (attr, val) => document.querySelectorAll(`[data-mh="${attr}"]`).forEach((e) => (e.textContent = val));
    put('cpu', cpuPct == null ? 'n/a' : cpuPct + '%');
    put('mem', memPct == null ? 'n/a' : memPct + '%');
    put('disk', diskPct == null ? 'n/a' : diskPct + '%');
    setBar('[data-mh-bar="cpu"]', cpuPct, colorFor(cpuPct));
    setBar('[data-mh-bar="mem"]', memPct, colorFor(memPct));
    setBar('[data-mh-bar="disk"]', diskPct, colorFor(diskPct));

    const stat = (attr, value) => document.querySelectorAll(`[data-stat="${attr}"]`).forEach((e) => {
      e.textContent = value == null ? 'n/a' : value;
      if (value != null) { const unit = document.createElement('span'); unit.className = 'unit'; unit.textContent = '%'; e.appendChild(unit); }
    });
    const text = (attr, value) => document.querySelectorAll(`[data-stat="${attr}"]`).forEach((e) => (e.textContent = value));
    if (document.querySelector('[data-stat="cpu"]')) {
      stat('cpu', cpuPct);
      if (m.load) text('load', `Load ${m.load.map((n) => (+n).toFixed(2)).join(', ')}`);
      stat('mem', memPct);
      if (m.mem) text('mem-detail', `${fmtBytes(m.mem.used)} / ${fmtBytes(m.mem.total)}`);
      stat('disk', diskPct);
      if (m.disk) text('disk-detail', `${fmtBytes(m.disk.used)} / ${fmtBytes(m.disk.total)}`);
      setBar('[data-stat-bar="cpu"]', cpuPct, colorFor(cpuPct));
      setBar('[data-stat-bar="mem"]', memPct, colorFor(memPct));
      setBar('[data-stat-bar="disk"]', diskPct, colorFor(diskPct));
    }

    if (liveChart) {
      series.labels.push('');
      // Unknown readings are gaps, not a dip to 0%.
      series.cpu.push(cpuPct ?? null);
      series.mem.push(memPct ?? null);
      if (series.labels.length > 60) { series.labels.shift(); series.cpu.shift(); series.mem.shift(); }
      series.at = Date.now();
      try { sessionStorage.setItem(SERIES_KEY, JSON.stringify(series)); } catch (e) { /* ignore */ }
      liveChart.update();
    }
  }

  const METRICS_INTERVAL = { dashboard: 5000, other: 12000 };
  let metricsTimer = null, metricsBusy = false;
  async function pollMetrics() {
    if (metricsBusy || document.hidden || sessionLost) return;
    metricsBusy = true;
    try { applyMetrics(await apiGet('metrics', { background: true })); } catch (e) { /* silent: the top bar keeps its last values */ }
    finally { metricsBusy = false; }
  }
  function startMetricsPolling(page) {
    const interval = page === 'dashboard' ? METRICS_INTERVAL.dashboard : METRICS_INTERVAL.other;
    const tick = async () => { await pollMetrics(); clearTimeout(metricsTimer); metricsTimer = setTimeout(tick, interval); };
    tick();
    document.addEventListener('visibilitychange', () => { clearTimeout(metricsTimer); if (!document.hidden) tick(); });
  }

  // ---- Services -----------------------------------------------------------
  const SVC_BADGE = {
    active: ['badge-emerald', 'Running'], inactive: ['badge-slate', 'Stopped'],
    failed: ['badge-red', 'Failed'], 'not-installed': ['badge-slate', 'Not installed'], unknown: ['badge-slate', 'Unknown'],
  };
  function updateSvcBadge(tr, status) {
    const [cls, label] = SVC_BADGE[status] || ['badge-slate', status];
    const badge = tr.querySelector('[data-svc-badge]');
    if (badge) { badge.className = 'badge ' + cls; badge.innerHTML = '<span class="bdot"></span>'; badge.append(document.createTextNode(label)); }
    // Offer only the actions that make sense for the current state.
    const running = status === 'active';
    const installed = status !== 'not-installed';
    tr.querySelectorAll('[data-action]').forEach((btn) => {
      const action = btn.dataset.action;
      if (action === 'start') btn.disabled = !installed || running;
      else if (action === 'stop' || action === 'restart') btn.disabled = !installed || !running;
      else btn.disabled = !installed;
    });
  }
  function updateSvcEnabled(tr, enabled) {
    const badge = tr.querySelector('[data-svc-enabled]');
    if (badge) {
      badge.className = 'badge ' + (enabled === true ? 'badge-blue' : 'badge-slate');
      badge.textContent = enabled === true ? 'Enabled' : (enabled === false ? 'Disabled' : 'N/A');
    }
    const toggle = tr.querySelector('[data-enable-toggle]');
    if (toggle && enabled !== null) toggle.dataset.action = enabled ? 'disable' : 'enable';
  }

  const SVC_ICONS = [[/^nginx|^apache/, 'server-cog'], [/^mariadb|^mysql/, 'database'], [/^php/, 'code-2'], [/^redis|^memcached/, 'zap'], [/^docker/, 'container'],
    [/^ssh/, 'key-round'], [/^cron/, 'clock'], [/^ufw|^fail2ban/, 'shield'], [/^postfix|^dovecot|^opendkim/, 'mail'], [/^named|^bind/, 'network']];
  const serviceIcon = (name) => (SVC_ICONS.find(([pattern]) => pattern.test(name)) || [null, 'server'])[1];
  async function loadSvcSummary() {
    const box = document.getElementById('svcSummary');
    if (!box) return;
    try {
      const res = await apiGet('services');
      if (!res.ok) return;
      box.innerHTML = '';
      res.services.filter((s) => s.status !== 'not-installed').forEach((s) => {
        const [cls, label] = SVC_BADGE[s.status] || ['badge-slate', s.status];
        const row = document.createElement('a');
        row.className = 'service-row';
        row.href = `${BASE}/?r=service&name=${encodeURIComponent(s.name)}`;
        const iconWrap = document.createElement('div');
        iconWrap.className = 'svc-icon';
    iconWrap.innerHTML = `<i data-lucide="${serviceIcon(s.name)}" aria-hidden="true"></i>`;
        const nameWrap = document.createElement('div');
        nameWrap.style.flex = '1';
        const name = document.createElement('div');
        name.className = 'svc-name'; name.textContent = s.label || s.name;
        nameWrap.appendChild(name);
        const badge = document.createElement('span');
        badge.className = `badge ${cls}`;
        badge.innerHTML = '<span class="bdot"></span>';
        badge.append(document.createTextNode(label));
        row.append(iconWrap, nameWrap, badge);
        box.appendChild(row);
      });
      if (!box.children.length) box.innerHTML = '<div class="text-tertiary" style="font-size:13px">No managed services are installed.</div>';
      if (window.lucide) lucide.createIcons();
    } catch (e) { box.innerHTML = '<div class="text-tertiary" style="font-size:13px">Could not load services.</div>'; }
  }

  // ---- Dropdown menus (notifications, account) ---------------------------
  const menus = [];
  function closeMenus(except) {
    menus.forEach(({ trigger, menu }) => {
      if (menu === except || menu.classList.contains('hidden')) return;
      menu.classList.add('hidden'); trigger.setAttribute('aria-expanded', 'false');
    });
  }
  function wireMenu(trigger, menu, onOpen) {
    if (!trigger || !menu) return;
    menus.push({ trigger, menu });
    trigger.addEventListener('click', (event) => {
      event.stopPropagation();
      const opening = menu.classList.contains('hidden');
      closeMenus(menu);
      menu.classList.toggle('hidden', !opening);
      trigger.setAttribute('aria-expanded', opening ? 'true' : 'false');
      if (opening) {
        onOpen?.();
        menu.querySelector('a[href], button:not([disabled])')?.focus({ preventScroll: true });
      }
    });
    menu.addEventListener('click', (event) => event.stopPropagation());
    menu.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape') return;
      event.stopPropagation();
      menu.classList.add('hidden'); trigger.setAttribute('aria-expanded', 'false'); trigger.focus();
    });
  }
  document.addEventListener('click', () => closeMenus());

  // ---- Top-bar notifications ---------------------------------------------
  function wireNotifications() {
    const trigger = document.getElementById('notificationTrigger');
    const menu = document.getElementById('notificationMenu');
    const list = document.getElementById('notificationMenuList');
    const dot = document.getElementById('notificationDot');
    const count = document.getElementById('notificationCount');
    if (!trigger || !menu || !list) return;

    const color = (level) => level === 'critical' ? 'var(--red-400)' : (level === 'warning' ? 'var(--orange-400)' : 'var(--blue-400)');
    const render = async () => {
      try {
        const res = await apiGet('notifications');
        dot?.classList.toggle('hidden', !res.unread);
        trigger.setAttribute('aria-label', res.unread ? `Notifications (${res.unread} unread)` : 'Notifications');
        if (count) count.textContent = `${res.unread} unread`;
        list.innerHTML = '';
        const items = (res.items || []).slice(0, 6);
        if (!items.length) {
          const empty = document.createElement('div'); empty.className = 'fm-empty-hint'; empty.textContent = 'You’re all caught up.'; list.appendChild(empty); return;
        }
        items.forEach((item) => {
          const row = document.createElement('div'); row.className = 'notification-menu-item' + (item.read ? '' : ' unread');
          const href = item.route ? `${BASE}/?r=${encodeURIComponent(item.route)}` : null;
          const icon = document.createElement(href ? 'a' : 'span'); icon.className = 'notif-icon'; if (href) icon.href = href; icon.innerHTML = `<i data-lucide="${/^[a-z0-9-]+$/.test(item.icon || '') ? item.icon : 'bell'}" aria-hidden="true"></i>`; icon.style.color = color(item.level); icon.tabIndex = -1;
          const copy = document.createElement(href ? 'a' : 'div'); copy.className = 'notification-menu-copy'; if (href) copy.href = href;
          const title = document.createElement('strong'); title.textContent = item.title || '';
          const detail = document.createElement('span'); detail.textContent = item.detail || ''; detail.title = item.detail || '';
          copy.append(title, detail);
          const actions = document.createElement('div'); actions.className = 'notification-menu-actions';
          if (!item.read) {
            const read = document.createElement('button'); read.type = 'button'; read.className = 'icon-btn'; read.title = 'Mark as read'; read.setAttribute('aria-label', `Mark “${item.title}” as read`); read.innerHTML = '<i data-lucide="check"></i>';
            read.addEventListener('click', async () => { await apiPost('notifications', { action: 'mark-read', id: item.id }); await render(); }); actions.appendChild(read);
          }
          const del = document.createElement('button'); del.type = 'button'; del.className = 'icon-btn'; del.title = 'Dismiss'; del.setAttribute('aria-label', `Dismiss “${item.title}”`); del.innerHTML = '<i data-lucide="x"></i>';
          del.addEventListener('click', async () => { await apiPost('notifications', { action: 'delete', id: item.id }); await render(); }); actions.appendChild(del);
          row.append(icon, copy, actions); list.appendChild(row);
        });
        if (window.lucide) lucide.createIcons();
      } catch (e) {
        list.innerHTML = '<div class="fm-empty-hint">Could not load notifications.</div>';
      }
    };
    wireMenu(trigger, menu, render);
    document.getElementById('notificationReadAll')?.addEventListener('click', async () => { await apiPost('notifications', { action: 'mark-all-read' }); await render(); });
    render();
  }

  // ---- File manager: open editor links in the shared popup ---------------
  function openEditor(href) {
    const popup = window.open(href, 'nebulaFileEditor', 'popup,width=1280,height=840,resizable=yes,scrollbars=yes');
    if (popup) popup.focus(); else toast('Allow pop-ups to use the multi-tab file editor', 'warning');
  }
  function wireFiles() {
    const wireEditorLinks = (root) => root.querySelectorAll('a[href*="r=file-edit"]').forEach((link) => {
      if (link.dataset.editorWired) return;
      link.dataset.editorWired = '1';
      link.addEventListener('click', (event) => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        openEditor(link.href);
      });
    });
    wireEditorLinks(document);
    const treePane = document.querySelector('.fm-tree-pane');
    treePane?.addEventListener('click', async (event) => {
      const toggle = event.target.closest('.tree-toggle');
      if (!toggle || !treePane.contains(toggle)) return;
      event.preventDefault(); event.stopPropagation();
      const row = toggle.closest('[data-tree-row]');
      const path = toggle.dataset.treePath || '';
      let children = row?.nextElementSibling;
      if (!children?.hasAttribute?.('data-tree-children') || children.dataset.treeParent !== path) {
        children = document.createElement('div');
        children.className = 'tree-children hidden';
        children.dataset.treeChildren = '';
        children.dataset.treeParent = path;
        row?.after(children);
      }
      const opening = children.classList.contains('hidden');
      children.classList.toggle('hidden', !opening);
      toggle.classList.toggle('open', opening);
      toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
      toggle.innerHTML = `<i data-lucide="${opening ? 'chevron-down' : 'chevron-right'}"></i>`;
      if (opening && !children.dataset.loaded && !children.children.length) {
        children.innerHTML = '<div class="tree-loading">Loading…</div>';
        try {
          const res = await apiGet('file-tree&path=' + encodeURIComponent(path));
          children.replaceChildren();
          (res.entries || []).forEach((entry) => {
            const item = document.createElement(entry.dir ? 'div' : 'a');
            item.className = 'tree-node';
            if (entry.dir) {
              item.dataset.treeRow = '';
              item.innerHTML = '<button class="tree-toggle" type="button" aria-expanded="false"><i data-lucide="chevron-right"></i></button><i data-lucide="folder" class="folder-ic" style="color:var(--purple-400)"></i><a><span></span></a>';
              const btn = item.querySelector('.tree-toggle');
              btn.dataset.treePath = entry.path; btn.setAttribute('aria-label', `Expand ${entry.name}`);
              const link = item.querySelector('a'); link.href = entry.href; link.querySelector('span').textContent = entry.name; link.title = entry.name;
            } else {
              item.href = entry.href; item.title = entry.name;
              item.innerHTML = '<i data-lucide="file" class="folder-ic" style="color:var(--text-tertiary)"></i><span></span>';
              item.querySelector('span').textContent = entry.name;
            }
            children.appendChild(item);
          });
          if (!children.children.length) children.innerHTML = '<div class="tree-loading">Empty folder</div>';
          children.dataset.loaded = '1';
          wireEditorLinks(children);
        } catch (error) {
          children.innerHTML = '<div class="tree-loading">Preview unavailable</div>';
        }
      }
      if (window.lucide) lucide.createIcons();
    });
  }

  // ---- Chrome (sidebar, theme) -------------------------------------------
  const store = {
    get(key) { try { return localStorage.getItem(key); } catch (e) { return null; } },
    set(key, value) { try { localStorage.setItem(key, value); } catch (e) { /* ignore */ } },
  };
  const isLight = () => document.documentElement.classList.contains('light');
  function syncThemeIcon() {
    const themeBtn = document.getElementById('themeToggle');
    if (!themeBtn) return;
    themeBtn.innerHTML = `<i data-lucide="${isLight() ? 'sun' : 'moon'}"></i>`;
    const label = isLight() ? 'Switch to dark theme' : 'Switch to light theme';
    themeBtn.title = label; themeBtn.setAttribute('aria-label', label);
    if (window.lucide) lucide.createIcons();
  }
  function applyTheme(light) {
    document.documentElement.classList.toggle('light', light);
    syncThemeIcon();
    syncCmThemes();
    applyChartTheme();
    document.dispatchEvent(new CustomEvent('nebula:theme', { detail: { light } }));
  }
  // ---- Pinned pages (star in the top bar) ---------------------------------
  // Pins live in this browser only; each is a route already present in the
  // role-filtered sidebar, so a pin can never expose a page the user lacks.
  const PIN_KEY = 'nebula-pins';
  const readPins = () => { try { const v = JSON.parse(store.get(PIN_KEY) || '[]'); return Array.isArray(v) ? v.filter((r) => typeof r === 'string') : []; } catch (e) { return []; } };
  function renderPins() {
    const host = document.getElementById('navPinnedItems');
    const group = document.getElementById('navPinned');
    if (!host || !group) return;
    host.textContent = '';
    const pins = readPins();
    pins.forEach((route) => {
      const source = document.querySelector(`.nav-group[data-nav-group] .nav-item[data-route="${CSS.escape(route)}"]`);
      if (!source) return;
      const copy = source.cloneNode(true);
      copy.removeAttribute('aria-current');
      copy.dataset.pinned = '1';
      host.appendChild(copy);
    });
    group.classList.toggle('hidden', !host.children.length);
    const btn = document.getElementById('pinToggle');
    if (btn) {
      const on = pins.includes(btn.dataset.route);
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
      const label = on ? 'Unpin this page from the sidebar' : 'Pin this page to the sidebar';
      btn.title = label; btn.setAttribute('aria-label', label);
    }
  }
  function wirePins() {
    renderPins();
    document.getElementById('pinToggle')?.addEventListener('click', (event) => {
      const route = event.currentTarget.dataset.route;
      if (!route) return;
      let pins = readPins();
      const on = pins.includes(route);
      pins = on ? pins.filter((r) => r !== route) : [...pins, route].slice(-8);
      store.set(PIN_KEY, JSON.stringify(pins));
      renderPins();
      toast(on ? 'Removed from pinned pages' : 'Pinned to the sidebar', 'info');
    });
    window.addEventListener('storage', (event) => { if (event.key === PIN_KEY) renderPins(); });
  }

  function wireChrome() {
    const sidebar = document.getElementById('sidebar');
    const collapseBtn = document.getElementById('collapseBtn');
    const setCollapsed = (collapsed) => {
      sidebar?.classList.toggle('collapsed', collapsed);
      collapseBtn?.setAttribute('aria-pressed', collapsed ? 'true' : 'false');
      if (collapseBtn) collapseBtn.title = collapsed ? 'Expand sidebar' : 'Collapse sidebar';
      const label = collapseBtn?.querySelector('.nav-label'); if (label) label.textContent = collapsed ? 'Expand' : 'Collapse';
    };
    setCollapsed(store.get('nebula-sidebar-collapsed') === '1');
    collapseBtn?.addEventListener('click', () => {
      const collapsed = !sidebar.classList.contains('collapsed');
      setCollapsed(collapsed);
      store.set('nebula-sidebar-collapsed', collapsed ? '1' : '0');
    });

    // Collapsible nav sections; the section holding the current page stays open.
    let closedGroups = [];
    try { closedGroups = JSON.parse(store.get('nebula-nav-closed') || '[]'); } catch (e) { closedGroups = []; }
    document.querySelectorAll('[data-nav-group]').forEach((group) => {
      const name = group.dataset.navGroup;
      const button = group.querySelector('.nav-section-title');
      const setOpen = (open) => { group.classList.toggle('collapsed', !open); button.setAttribute('aria-expanded', open ? 'true' : 'false'); };
      setOpen(group.querySelector('.nav-item.active') ? true : !closedGroups.includes(name));
      button.addEventListener('click', () => {
        const open = group.classList.contains('collapsed');
        setOpen(open);
        closedGroups = closedGroups.filter((g) => g !== name);
        if (!open) closedGroups.push(name);
        store.set('nebula-nav-closed', JSON.stringify(closedGroups));
      });
    });
    document.querySelector('.nav-item.active')?.scrollIntoView({ block: 'nearest' });

    // Off-canvas navigation on small screens.
    const navToggle = document.getElementById('navToggle');
    const backdrop = document.getElementById('sidebarBackdrop');
    const setNav = (open) => {
      sidebar?.classList.toggle('open', open);
      backdrop?.classList.toggle('open', open);
      navToggle?.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) sidebar?.querySelector('.nav-item.active, .nav-item')?.focus();
      else if (document.activeElement && sidebar?.contains(document.activeElement)) navToggle?.focus();
    };
    navToggle?.addEventListener('click', () => setNav(!sidebar.classList.contains('open')));
    backdrop?.addEventListener('click', () => setNav(false));
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && sidebar?.classList.contains('open')) setNav(false); });
    window.matchMedia('(min-width: 901px)').addEventListener?.('change', (event) => { if (event.matches) setNav(false); });

    syncThemeIcon();
    const toggleTheme = () => {
      const light = !isLight();
      applyTheme(light);
      store.set('nebula-theme', light ? 'light' : 'dark');
    };
    document.getElementById('themeToggle')?.addEventListener('click', toggleTheme);
    document.querySelectorAll('[data-theme-toggle]').forEach((btn) => btn.addEventListener('click', () => { toggleTheme(); closeMenus(); }));
    // Restart / shut down the server (administrators only; rendered server-side).
    document.querySelectorAll('[data-power-action]').forEach((btn) => btn.addEventListener('click', async () => {
      closeMenus();
      const reboot = btn.dataset.powerAction === 'reboot';
      const ok = await confirmDialog({
        title: reboot ? 'Restart the server?' : 'Shut down the server?',
        message: reboot
          ? 'Every website, database and service goes offline while the server restarts, usually for a minute or two. The panel reconnects by itself.'
          : 'Every website, database and service stops, and the panel becomes unreachable. You will need your hosting provider\'s console to power the server back on.',
        danger: true,
        confirmLabel: reboot ? 'Restart server' : 'Shut down',
      });
      if (!ok) return;
      const body = { action: btn.dataset.powerAction };
      let res = await apiPost('power', body);
      if (!res.ok && res.busy && await confirmDialog({
        title: 'Packages are being installed',
        message: (res.error || 'A package operation is running.') + '. Interrupting it can leave packages half-installed. Continue anyway?',
        danger: true,
        confirmLabel: reboot ? 'Restart anyway' : 'Shut down anyway',
      })) res = await apiPost('power', { ...body, force: true });
      if (!res.ok) { if (res.error) toast(res.error, 'error'); return; }
      toast(reboot ? 'Server restarting in 5 seconds…' : 'Server shutting down in 5 seconds…', 'warning');
      if (reboot) waitForServerReturn();
    }));
    // After a restart, wait until the server has gone down and come back,
    // then reload (which also lands on the sign-in page if needed).
    function waitForServerReturn() {
      let wentDown = false;
      const started = Date.now();
      const probe = async () => {
        let up = false;
        try { up = (await fetch(location.href, { method: 'HEAD', cache: 'no-store' })).status < 500; } catch (e) { up = false; }
        if (!up) wentDown = true;
        if (up && (wentDown || Date.now() - started > 120000)) { location.reload(); return; }
        if (Date.now() - started < 600000) setTimeout(probe, 4000);
      };
      setTimeout(probe, 8000);
    }
    // Follow theme changes made in another window (e.g. the editor popup).
    window.addEventListener('storage', (event) => {
      if (event.key === 'nebula-theme') applyTheme(event.newValue === 'light' || (!event.newValue && prefersLight()));
    });
    // Track the OS theme live until the user picks one explicitly.
    window.matchMedia?.('(prefers-color-scheme: light)').addEventListener?.('change', (event) => {
      if (!savedTheme()) applyTheme(event.matches);
    });

    wirePins();

    wireMenu(document.getElementById('accountTrigger'), document.getElementById('accountMenu'));
    document.getElementById('refreshBtn')?.addEventListener('click', () => { pollMetrics(); refreshAll(); toast('Dashboard refreshed', 'info'); });
  }

  // Shared tab behaviour used by service instances and mockup-parity pages.
  function wireTabs() {
    document.querySelectorAll('.tabs').forEach((group) => {
      const tabs = Array.from(group.querySelectorAll(':scope > .tab[data-tab-target]'));
      if (!tabs.length) return;
      group.setAttribute('role', 'tablist');
      const activate = (tab, focus) => {
        tabs.forEach((item) => {
          const on = item === tab;
          item.classList.toggle('active', on);
          item.setAttribute('aria-selected', on ? 'true' : 'false');
          item.tabIndex = on ? 0 : -1;
        });
        const panels = document.querySelector(tab.dataset.tabPanelGroup || '[data-tab-panels]');
        panels?.querySelectorAll(':scope > [data-tab-panel]').forEach((panel) => panel.classList.add('hidden'));
        document.getElementById(tab.dataset.tabTarget)?.classList.remove('hidden');
        if (focus) tab.focus();
        if (tab.dataset.tabHash) history.replaceState(null, '', '#' + tab.dataset.tabHash);
      };
      tabs.forEach((tab) => {
        tab.setAttribute('role', 'tab');
        tab.setAttribute('aria-controls', tab.dataset.tabTarget);
        tab.setAttribute('aria-selected', tab.classList.contains('active') ? 'true' : 'false');
        tab.tabIndex = tab.classList.contains('active') ? 0 : -1;
        tab.addEventListener('click', () => activate(tab));
        tab.addEventListener('keydown', (event) => {
          const i = tabs.indexOf(tab);
          if (event.key === 'ArrowRight') { event.preventDefault(); activate(tabs[(i + 1) % tabs.length], true); }
          else if (event.key === 'ArrowLeft') { event.preventDefault(); activate(tabs[(i - 1 + tabs.length) % tabs.length], true); }
        });
      });
      // Restore a tab named in the URL hash (survives reloads after actions).
      const fromHash = tabs.find((tab) => tab.dataset.tabHash && '#' + tab.dataset.tabHash === location.hash);
      // click(), so views that load a tab's data when it opens do so here too.
      if (fromHash) fromHash.click();
    });
  }

  // ---- Command palette (⌘K / Ctrl+K) -------------------------------------
  function wireCmdk() {
    const overlay = document.getElementById('cmdk');
    if (!overlay) return;
    const input = document.getElementById('cmdkInput');
    const list = document.getElementById('cmdkList');
    const empty = document.getElementById('cmdkEmpty');
    const items = Array.from(list.querySelectorAll('.cmdk-item'));
    let ordered = items; // As shown: best match first.
    let sel = 0;
    // Websites, zones, mailboxes, databases and stacks join the page list the
    // first time the palette opens.
    let entitiesLoaded = false;
    async function loadEntities() {
      if (entitiesLoaded) return;
      entitiesLoaded = true;
      let res;
      try { res = await apiGet('search', { background: true }); } catch (e) { return; }
      (res.items || []).forEach((entry) => {
        const it = document.createElement('div');
        it.className = 'cmdk-item'; it.setAttribute('role', 'option');
        it.dataset.href = entry.href; it.dataset.label = entry.label;
        const icon = document.createElement('i'); icon.dataset.lucide = /^[a-z0-9-]+$/.test(entry.icon || '') ? entry.icon : 'circle'; icon.setAttribute('aria-hidden', 'true');
        const title = document.createElement('span'); title.textContent = entry.title;
        const section = document.createElement('span'); section.className = 'cmdk-section'; section.textContent = entry.section;
        it.append(icon, title, section);
        it.addEventListener('click', () => (window.location.href = it.dataset.href));
        list.insertBefore(it, empty);
        items.push(it);
      });
      if (window.lucide) lucide.createIcons();
      filter(input.value);
    }
    const visible = () => ordered.filter((it) => !it.classList.contains('hidden'));
    function setSel(i) {
      const vis = visible();
      items.forEach((it) => { it.classList.remove('sel'); it.setAttribute('aria-selected', 'false'); });
      if (!vis.length) return;
      sel = (i + vis.length) % vis.length;
      vis[sel].classList.add('sel');
      vis[sel].setAttribute('aria-selected', 'true');
      vis[sel].scrollIntoView({ block: 'nearest' });
    }
    function filter(q) {
      const words = q.toLowerCase().trim().split(/\s+/).filter(Boolean);
      items.forEach((it) => it.classList.toggle('hidden', words.some((w) => !it.dataset.label.includes(w))));
      // Names beat keywords: "se" offers Services before pages that only mention it.
      const query = words.join(' ');
      const rank = (it) => {
        const title = (it.querySelector('span')?.textContent || '').toLowerCase();
        if (!query || title.startsWith(query)) return 0;
        if (title.split(/[^a-z0-9]+/).some((word) => word.startsWith(words[0]))) return 1;
        return title.includes(query) ? 2 : 3;
      };
      ordered = items.map((it, i) => [rank(it), i, it]).sort((x, y) => x[0] - y[0] || x[1] - y[1]).map((entry) => entry[2]);
      ordered.forEach((it) => list.insertBefore(it, empty));
      empty?.classList.toggle('hidden', visible().length > 0);
      setSel(0);
    }
    let returnFocus = null;
    function open() {
      returnFocus = document.activeElement;
      closeMenus();
      overlay.classList.remove('hidden');
      input.value = '';
      filter('');
      input.focus();
      loadEntities();
    }
    function close() {
      overlay.classList.add('hidden');
      (returnFocus && returnFocus !== document.body ? returnFocus : document.getElementById('searchTrigger'))?.focus?.();
    }
    function go() { const vis = visible(); if (vis[sel]) window.location.href = vis[sel].dataset.href; }

    document.getElementById('searchTrigger')?.addEventListener('click', open);
    document.querySelectorAll('[data-open-search]').forEach((btn) => btn.addEventListener('click', open));
    document.addEventListener('keydown', (e) => {
      if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); open(); }
      else if (e.key === 'Escape' && !overlay.classList.contains('hidden')) { e.stopPropagation(); close(); }
    });
    input.addEventListener('input', () => filter(input.value));
    input.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowDown') { e.preventDefault(); setSel(sel + 1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); setSel(sel - 1); }
      else if (e.key === 'Enter') { e.preventDefault(); go(); }
      else if (e.key === 'Tab') { e.preventDefault(); }
    });
    items.forEach((it) => it.addEventListener('click', () => (window.location.href = it.dataset.href)));
    overlay.addEventListener('mousedown', (e) => { if (e.target === overlay) close(); });
  }

  // ---- Jobs menu ----------------------------------------------------------
  let jobsTimer = null;
  function refreshJobs() { clearTimeout(jobsTimer); jobsTimer = setTimeout(loadJobs, 250); }
  const JOB_BADGE = { queued: ['badge-slate', 'Queued'], running: ['badge-blue', 'Running'], done: ['badge-emerald', 'Done'], failed: ['badge-red', 'Failed'] };
  async function loadJobs() {
    const trigger = document.getElementById('jobsTrigger');
    const list = document.getElementById('jobsMenuList');
    if (!trigger || !list || sessionLost) return;
    let res;
    try { res = await apiGet('jobs', { background: true }); } catch (e) { return; }
    const jobs = res.jobs || [];
    const running = jobs.filter((job) => job.status === 'running' || job.status === 'queued').length;
    trigger.classList.toggle('has-running', running > 0);
    document.getElementById('jobsCount').textContent = running ? `${running} running` : (jobs.length ? 'Nothing running' : 'No recent jobs');
    trigger.setAttribute('aria-label', running ? `Jobs (${running} running)` : 'Jobs');
    list.innerHTML = '';
    if (!jobs.length) { list.innerHTML = '<div class="fm-empty-hint">Long actions such as backups and installs appear here.</div>'; }
    jobs.slice(0, 10).forEach((job) => {
      const row = document.createElement('button'); row.type = 'button'; row.className = 'job-row';
      const title = document.createElement('span'); title.className = 'job-title'; title.textContent = job.title || job.endpoint;
      const meta = document.createElement('span'); meta.className = 'job-meta';
      meta.textContent = fmtRelative(job.started_at || job.created_at) + (job.result && job.result.error && job.status === 'failed' ? ' · ' + job.result.error : '');
      const [cls, label] = JOB_BADGE[job.status] || JOB_BADGE.queued;
      const badge = document.createElement('span'); badge.className = 'badge ' + cls; badge.textContent = label;
      const text = document.createElement('span'); text.className = 'job-text'; text.append(title, meta);
      row.append(text, badge);
      row.addEventListener('click', () => {
        document.getElementById('jobsMenu')?.classList.add('hidden');
        runTask({ jobId: job.id, title: job.title || 'Job', autoClose: false, showOutput: true });
      });
      list.appendChild(row);
    });
    if (running) jobsTimer = setTimeout(loadJobs, 5000);
  }
  /** "just now", "5 min ago", "3 h ago", else the full date. */
  function fmtRelative(value) {
    const t = typeof value === 'number' && value < 1e12 ? value * 1000 : new Date(value).getTime();
    if (!Number.isFinite(t) || !t) return '—';
    const s = Math.round((Date.now() - t) / 1000);
    if (s < 45) return 'just now';
    if (s < 3600) return `${Math.round(s / 60)} min ago`;
    if (s < 86400) return `${Math.round(s / 3600)} h ago`;
    return fmtDate(t);
  }

  // ---- Accessibility ------------------------------------------------------
  const ICON_LABELS = { x: 'Close', 'trash-2': 'Delete', pencil: 'Edit', 'square-pen': 'Edit', 'refresh-cw': 'Refresh', play: 'Start', square: 'Stop', 'rotate-cw': 'Restart', 'rotate-ccw': 'Restart', download: 'Download', copy: 'Copy', check: 'Confirm', info: 'Details', eye: 'View', 'scroll-text': 'Logs' };
  // Any button with data-copy-text copies that text (used by command hints).
  document.addEventListener('click', (event) => {
    const button = event.target.closest?.('[data-copy-text]');
    if (!button) return;
    copyText(button.dataset.copyText).then((ok) => toast(ok ? 'Copied to the clipboard' : 'Copy failed — select the text instead', ok ? 'success' : 'error'));
  });
  function wireAccessibility() {
    const dialogState = new WeakMap();
    // Name every icon-only control (aria-label + visible tooltip).
    const labelIcons = (root = document) => {
      const candidates = [];
      if (root instanceof Element && root.matches('button, a')) candidates.push(root);
      root.querySelectorAll?.('button, a').forEach((el) => candidates.push(el));
      candidates.forEach((el) => {
        if (el.textContent.trim() || el.hasAttribute('aria-label')) {
          if (!el.title && el.getAttribute('aria-label') && !el.textContent.trim()) el.title = el.getAttribute('aria-label');
          return;
        }
        const iconName = el.querySelector('[data-lucide]')?.getAttribute('data-lucide') || el.querySelector('svg')?.getAttribute('class')?.match(/lucide-([a-z0-9-]+)/)?.[1] || '';
        const label = el.getAttribute('title') || ICON_LABELS[iconName] || iconName.replace(/-/g, ' ').replace(/^\w/, (l) => l.toUpperCase());
        if (label) { el.setAttribute('aria-label', label); if (!el.title) el.title = label; }
      });
    };
    const setBackgroundInert = (overlay, inert) => {
      const state = dialogState.get(overlay) || {};
      if (inert) {
        state.inerted = [];
        let branch = overlay;
        while (branch.parentElement) {
          Array.from(branch.parentElement.children).forEach((sibling) => {
            if (sibling === branch || sibling.inert || sibling.matches('.toast-stack, .modal-overlay')) return;
            sibling.inert = true;
            state.inerted.push(sibling);
          });
          branch = branch.parentElement;
        }
      } else {
        (state.inerted || []).forEach((element) => { element.inert = false; });
        state.inerted = [];
      }
      dialogState.set(overlay, state);
    };
    const firstField = (dialog) => dialog.querySelector('[autofocus]')
      || dialog.querySelector('.drawer-body input:not([disabled]):not([type=hidden]), .drawer-body select:not([disabled]), .drawer-body textarea:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled])')
      || dialog.querySelector('button:not([disabled]), a[href]');
    const prepareDialog = (overlay) => {
      const dialog = overlay.querySelector('.drawer, .modal, .cmdk');
      if (!dialog) return;
      dialog.setAttribute('role', 'dialog');
      dialog.setAttribute('aria-modal', 'true');
      const heading = dialog.querySelector('.drawer-header strong, .modal-title');
      if (heading && !dialog.hasAttribute('aria-labelledby')) {
        heading.id = heading.id || 'dlg-title-' + Math.random().toString(36).slice(2);
        dialog.setAttribute('aria-labelledby', heading.id);
      }
      const open = !overlay.classList.contains('hidden');
      const state = dialogState.get(overlay) || { open: false, returnFocus: null, inerted: [] };
      overlay.setAttribute('aria-hidden', open ? 'false' : 'true');
      if (open && !state.open) {
        state.returnFocus = document.activeElement;
        dialogState.set(overlay, state);
        setBackgroundInert(overlay, true);
        const first = firstField(dialog);
        if (first) first.focus();
        else { dialog.setAttribute('tabindex', '-1'); dialog.focus(); }
      } else if (!open && state.open) {
        touched.delete(overlay);
        setBackgroundInert(overlay, false);
        state.returnFocus?.focus?.();
      }
      state.open = open;
      dialogState.set(overlay, state);
    };
    labelIcons();
    document.querySelectorAll('.drawer-overlay, #cmdk').forEach(prepareDialog);
    // Escape and a click on the dimmed backdrop close a drawer, but not
    // silently when the person has typed into it: ask before discarding.
    const touched = new WeakSet();
    document.addEventListener('input', (event) => {
      const overlay = event.isTrusted && event.target instanceof Element ? event.target.closest('.drawer-overlay') : null;
      if (overlay) touched.add(overlay);
    }, true);
    const requestClose = async (overlay) => {
      if (touched.has(overlay) && !await confirmDialog({ title: 'Discard your changes?', message: 'What you entered in this panel has not been saved.', confirmLabel: 'Discard', cancelLabel: 'Keep editing', danger: true })) return;
      touched.delete(overlay);
      overlay.classList.add('hidden');
    };
    document.addEventListener('mousedown', (event) => {
      if (event.target instanceof Element && event.target.matches('.drawer-overlay:not(.hidden)')) {
        requestClose(event.target);
      }
    });

    let labelQueued = false;
    const observer = new MutationObserver((changes) => {
      const added = changes.some((change) => change.addedNodes.length);
      changes.forEach((change) => {
        change.addedNodes.forEach((node) => {
          if (!(node instanceof Element)) return;
          if (node.matches('.drawer-overlay, #cmdk')) prepareDialog(node);
          node.querySelectorAll?.('.drawer-overlay, #cmdk').forEach(prepareDialog);
        });
        if (change.type === 'attributes' && change.target instanceof Element
            && change.target.matches('.drawer-overlay, #cmdk')) {
          prepareDialog(change.target);
        }
      });
      // lucide replaces <i> with <svg> after insertion; label once per frame.
      if (added && !labelQueued) { labelQueued = true; requestAnimationFrame(() => { labelQueued = false; labelIcons(); }); }
    });
    observer.observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['class'] });

    document.addEventListener('keydown', (event) => {
      const overlay = Array.from(document.querySelectorAll('.drawer-overlay:not(.hidden)')).pop();
      if (!overlay) return;
      if (event.key === 'Escape') {
        if (document.querySelector('.modal-overlay')) return; // a confirm dialog is on top
        requestClose(overlay);
        return;
      }
      if (event.key !== 'Tab') return;
      const focusable = Array.from(overlay.querySelectorAll(
        'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
      )).filter((el) => !el.closest('.hidden'));
      if (!focusable.length) return;
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault(); last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault(); first.focus();
      }
    });
  }

  // ---- Idle sign-out warning ---------------------------------------------
  // Background polling does not keep a session alive, so warn before the
  // idle timeout ends it, and tell the server about real activity (typing in
  // the editor sends no requests) every few minutes.
  function wireIdleWarning() {
    const timeout = Number(META('session-timeout')) * 1000;
    if (!timeout || !document.querySelector('.topbar')) return;
    let lastActivity = Date.now(), lastPing = Date.now(), warning = null;
    const ping = () => { lastPing = Date.now(); apiGet('jobs').catch(() => {}); };
    ['keydown', 'pointerdown', 'wheel', 'touchstart'].forEach((type) => document.addEventListener(type, () => {
      lastActivity = Date.now();
      if (!warning && Date.now() - lastPing > Math.min(300000, timeout / 3)) ping();
    }, { passive: true, capture: true }));
    setInterval(async () => {
      if (sessionLost || warning) return;
      const left = timeout - (Date.now() - Math.max(lastActivity, lastPing));
      if (left > 120000 || left <= 0) return;
      warning = dialog({ title: 'Still there?', icon: 'clock', confirmLabel: 'Stay signed in', cancelLabel: 'Sign out',
        message: `You will be signed out in about ${Math.max(1, Math.round(left / 60000))} minute${left > 90000 ? 's' : ''} because of inactivity.` });
      const answer = await warning;
      warning = null;
      if (answer.ok) { lastActivity = Date.now(); ping(); }
      else document.querySelector('form[action*="logout"]')?.submit();
    }, 15000);
  }

  // ---- Sortable tables -----------------------------------------------------
  // Every data table sorts by clicking a column header (sizes, numbers and
  // <time datetime> cells sort by value). Rows that JS re-renders keep the
  // chosen order. Tables opt out with data-nosort; columns with data-nosort.
  const SIZE_UNITS = { B: 1, KB: 1024, MB: 1024 ** 2, GB: 1024 ** 3, TB: 1024 ** 4, PB: 1024 ** 5 };
  function cellValue(cell) {
    if (!cell) return '';
    const time = cell.querySelector('time[datetime]');
    if (time) return new Date(time.getAttribute('datetime')).getTime() || 0;
    if (cell.dataset.sortValue !== undefined) return isNaN(Number(cell.dataset.sortValue)) ? cell.dataset.sortValue : Number(cell.dataset.sortValue);
    const text = cell.textContent.trim();
    const size = /^([\d.]+)\s*(B|KB|MB|GB|TB|PB)$/i.exec(text);
    if (size) return parseFloat(size[1]) * SIZE_UNITS[size[2].toUpperCase()];
    if (/^-?[\d.,]+%?$/.test(text) && text !== '') return parseFloat(text.replace(/,/g, ''));
    return text.toLowerCase();
  }
  function sortTable(table, column, dir) {
    const body = table.tBodies[0];
    if (!body) return;
    const rows = Array.from(body.rows).filter((row) => row.cells.length > 1 && !row.querySelector('td[colspan]'));
    if (rows.length < 2) return;
    rows.sort((a, b) => {
      const x = cellValue(a.cells[column]), y = cellValue(b.cells[column]);
      const cmp = typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y), undefined, { numeric: true });
      return dir * cmp;
    });
    rows.forEach((row) => body.appendChild(row));
  }
  function wireSortableTables(root = document) {
    root.querySelectorAll?.('table.data-table:not([data-nosort]):not([data-sort-wired])').forEach((table) => {
      table.dataset.sortWired = '1';
      const head = table.tHead?.rows[0];
      if (!head) return;
      Array.from(head.cells).forEach((th, column) => {
        const label = th.textContent.trim();
        if (!label || th.hasAttribute('data-nosort') || th.querySelector('input,button')) return;
        th.classList.add('sortable');
        th.tabIndex = 0;
        th.setAttribute('aria-sort', 'none');
        const activate = () => {
          const dir = th.getAttribute('aria-sort') === 'ascending' ? -1 : 1;
          Array.from(head.cells).forEach((cell) => cell.hasAttribute('aria-sort') && cell.setAttribute('aria-sort', 'none'));
          th.setAttribute('aria-sort', dir === 1 ? 'ascending' : 'descending');
          table.dataset.sortColumn = column;
          table.dataset.sortDir = dir;
          sortTable(table, column, dir);
        };
        th.addEventListener('click', activate);
        th.addEventListener('keydown', (event) => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); activate(); } });
      });
      // Keep the order when a view script re-renders the rows.
      if (table.tBodies[0]) {
        new MutationObserver(() => {
          if (table.dataset.sortColumn === undefined || table.dataset.sorting) return;
          table.dataset.sorting = '1';
          sortTable(table, Number(table.dataset.sortColumn), Number(table.dataset.sortDir));
          requestAnimationFrame(() => { delete table.dataset.sorting; });
        }).observe(table.tBodies[0], { childList: true });
      }
    });
  }
  // Phones show each row as a labelled card (see .table-stack): copy the
  // column headings into the cells, including rows a view renders later.
  function labelTableCells() {
    document.querySelectorAll('table.data-table:not(.fm-table):not([data-nostack])').forEach((table) => {
      const head = table.tHead?.rows[0];
      if (!head) return;
      table.classList.add('table-stack');
      const labels = Array.from(head.cells).map((th) => (th.querySelector('.sr-only, input') ? '' : th.textContent.trim()));
      const titleColumn = labels.findIndex((label) => label && label !== '#');
      Array.from(table.tBodies).forEach((body) => Array.from(body.rows).forEach((row) => {
        if (row.dataset.labelled || row.querySelector('td[colspan]')) return;
        Array.from(row.cells).forEach((cell, i) => {
          if (labels[i] && !cell.dataset.label) cell.dataset.label = labels[i];
          if (i === titleColumn) cell.classList.add('stack-title');
        });
        row.dataset.labelled = '1';
      }));
      Array.from(table.tFoot?.rows || []).forEach((row) => {
        if (row.cells.length !== labels.length) return; // merged cells: the inputs carry their own names
        Array.from(row.cells).forEach((cell, i) => { if (labels[i]) cell.dataset.label = labels[i]; });
      });
    });
  }
  // A text box with data-table-filter="<table selector>" hides rows that do not match.
  function wireTableFilters() {
    document.querySelectorAll('input[data-table-filter]').forEach((input) => {
      input.addEventListener('input', () => {
        const q = input.value.trim().toLowerCase();
        document.querySelectorAll(input.dataset.tableFilter + ' tbody tr').forEach((row) => {
          if (row.querySelector('td[colspan]')) return;
          row.classList.toggle('hidden', q !== '' && !row.textContent.toLowerCase().includes(q));
        });
      });
    });
  }

  // ---- Bulk selection -------------------------------------------------------
  /**
   * Nebula.bulkSelect(table, actions): rows carrying data-bulk-id get a
   * checkbox, the header a select-all box, and a bar above the table offers
   * the actions for the selection. actions: [{label, icon, danger, run(ids)}].
   * Call the returned refresh() after re-rendering the rows.
   */
  function bulkSelect(table, actions) {
    if (!table) return { refresh() {} };
    const wrap = table.closest('.table-wrap') || table;
    let bar = wrap.previousElementSibling?.classList.contains('bulk-bar') ? wrap.previousElementSibling : null;
    if (!bar) {
      bar = document.createElement('div'); bar.className = 'bulk-bar hidden'; bar.setAttribute('role', 'toolbar'); bar.setAttribute('aria-label', 'Selected items');
      const count = document.createElement('span'); count.className = 'bulk-count';
      bar.appendChild(count);
      actions.forEach((action) => {
        const btn = document.createElement('button'); btn.type = 'button'; btn.className = 'btn btn-sm ' + (action.danger ? 'btn-danger-solid' : 'btn-secondary');
        btn.innerHTML = action.icon ? `<i data-lucide="${action.icon}"></i>` : '';
        btn.append(document.createTextNode(action.label));
        btn.addEventListener('click', async () => {
          const ids = selected();
          if (!ids.length) return;
          setBusy(btn, true);
          try { await action.run(ids); } finally { setBusy(btn, false); }
        });
        bar.appendChild(btn);
      });
      const clear = document.createElement('button'); clear.type = 'button'; clear.className = 'btn btn-ghost btn-sm'; clear.textContent = 'Clear selection';
      clear.addEventListener('click', () => { boxes().forEach((b) => { b.checked = false; }); update(); });
      bar.appendChild(clear);
      wrap.parentNode.insertBefore(bar, wrap);
    }
    const boxes = () => Array.from(table.querySelectorAll('tbody input[data-bulk-box]'));
    const selected = () => boxes().filter((b) => b.checked).map((b) => b.value);
    let all = table.querySelector('thead input[data-bulk-all]');
    function update() {
      const n = selected().length, total = boxes().length;
      bar.classList.toggle('hidden', n === 0);
      bar.querySelector('.bulk-count').textContent = `${n} selected`;
      if (all) { all.disabled = total === 0; all.checked = n > 0 && n === total; all.indeterminate = n > 0 && n < total; }
    }
    function refresh() {
      const headRow = table.tHead?.rows[0];
      if (headRow && !all) {
        const th = document.createElement('th'); th.className = 'c-check'; th.setAttribute('data-nosort', '');
        all = document.createElement('input'); all.type = 'checkbox'; all.dataset.bulkAll = '1'; all.setAttribute('aria-label', 'Select all');
        all.addEventListener('change', () => { boxes().forEach((b) => { b.checked = all.checked; }); update(); });
        th.appendChild(all); headRow.insertBefore(th, headRow.firstChild);
      }
      Array.from(table.tBodies[0]?.rows || []).forEach((row) => {
        if (row.querySelector('[data-bulk-box]')) return;
        const td = document.createElement('td'); td.className = 'c-check';
        if (row.dataset.bulkId) {
          const box = document.createElement('input'); box.type = 'checkbox'; box.dataset.bulkBox = '1'; box.value = row.dataset.bulkId;
          box.setAttribute('aria-label', 'Select ' + row.dataset.bulkId);
          box.addEventListener('change', update);
          td.appendChild(box);
        } else if (row.querySelector('td[colspan]')) {
          row.querySelector('td[colspan]').colSpan += 1;
          return;
        }
        row.insertBefore(td, row.firstChild);
      });
      // Keep an "add" row in the footer aligned with the shifted columns.
      Array.from(table.tFoot?.rows || []).forEach((row) => {
        if (row.querySelector('.c-check')) return;
        const td = document.createElement('td'); td.className = 'c-check'; row.insertBefore(td, row.firstChild);
      });
      if (window.lucide) lucide.createIcons();
      update();
    }
    refresh();
    return { refresh, selected };
  }

  // ---- Top bar title ------------------------------------------------------
  // The page heading already names the page; repeat it in the top bar only
  // after it has scrolled out of view.
  function wireStickyTitle() {
    const topbar = document.querySelector('.topbar');
    const heading = document.querySelector('main .page-title');
    if (!topbar || !heading || !('IntersectionObserver' in window)) return;
    topbar.classList.add('title-hidden');
    new IntersectionObserver(([entry]) => topbar.classList.toggle('title-hidden', entry.isIntersecting), { rootMargin: '-64px 0px 0px 0px' }).observe(heading);
  }

  // ---- Boot ---------------------------------------------------------------
  document.addEventListener('DOMContentLoaded', () => {
    if (window.lucide) lucide.createIcons();
    wireChrome();
    wireStickyTitle();
    wireIdleWarning();
    decorateTimes();
    wireSortableTables();
    wireTableFilters();
    labelTableCells();
    new MutationObserver(() => { wireSortableTables(); labelTableCells(); }).observe(document.querySelector('main') || document.body, { childList: true, subtree: true });
    wireCmdk();
    wireTabs();
    wireNotifications();
    wireMenu(document.getElementById('jobsTrigger'), document.getElementById('jobsMenu'), loadJobs);
    loadJobs();
    wireAccessibility();
    restoreCarriedErrors();

    const page = window.NEBULA_PAGE;
    if (document.getElementById('miniHealth')) {
      if (page === 'dashboard') { initLiveChart(); registerRefresh(loadSvcSummary); }
      startMetricsPolling(page);
    }
    if (page === 'dashboard') loadSvcSummary();
    if (page === 'files') wireFiles();
  });
})();
