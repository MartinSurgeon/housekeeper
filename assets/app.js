/*
 * AQ 3 Housekeeping: enhancements on top of the PHP pages.
 * - Ticks save at once through api.php; the page updates in place.
 * - Room tabs switch without reloading. Housekeepers tick only their own rooms.
 * - Today, Week and locked apartments refresh themselves when something changes.
 * - Problem sheet, dialogs, toasts, copy, print, PIN picker, Assign form.
 */
(() => {
  'use strict';

  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const buzz = (p) => { if (navigator.vibrate) navigator.vibrate(p); };

  // ---------- Toasts ----------
  const region = document.querySelector('.toast-region');
  let toastTimer;

  function hideLater(el, ms) {
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => {
      el.classList.add('is-hiding');
      setTimeout(() => el.remove(), 250);
    }, ms);
  }

  function toast(message, type = 'ok') {
    if (!region) return;
    region.replaceChildren();
    const el = document.createElement('div');
    el.className = 'toast is-' + type;
    el.textContent = message;
    region.appendChild(el);
    hideLater(el, type === 'error' ? 6000 : 3200);
  }

  const firstToast = region?.querySelector('.toast');
  if (firstToast) hideLater(firstToast, firstToast.classList.contains('is-error') ? 6000 : 3500);

  // ---------- Dialogs, print, copy, PIN picker (delegated, so they survive live refreshes) ----------
  document.addEventListener('click', (e) => {
    const t = e.target;
    if (t instanceof HTMLDialogElement) { t.close(); return; } // tap on the dimmed area

    const opener = t.closest('[data-open]');
    if (opener) {
      const dlg = document.getElementById(opener.dataset.open);
      if (dlg && typeof dlg.showModal === 'function') {
        dlg.dispatchEvent(new Event('beforeopen'));
        dlg.showModal();
      }
    }
    if (t.closest('[data-close]')) t.closest('dialog')?.close();
    if (t.closest('[data-print]')) window.print();

    const copy = t.closest('[data-copy]');
    if (copy) copyText(copy.dataset.copy);

    if (t.closest('[data-new-pin]')) {
      const input = document.getElementById('pin');
      if (input) { input.value = randomPin(); input.focus(); input.select(); }
    }
  });

  function copyText(text) {
    const done = () => toast('Copied. Paste it into a message to them.');
    const fallback = () => {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', '');
      ta.style.cssText = 'position:fixed;opacity:0';
      document.body.appendChild(ta);
      ta.select();
      let ok = false;
      try { ok = document.execCommand('copy'); } catch (_) { /* not supported */ }
      ta.remove();
      ok ? done() : toast('Copy did not work here. Write the details down instead.', 'error');
    };
    if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(done, fallback);
    else fallback();
  }

  function randomPin() {
    const weak = (p) => /^(\d)\1+$/.test(p) || '0123456789'.includes(p) || '9876543210'.includes(p);
    let p;
    do {
      const a = new Uint32Array(1);
      crypto.getRandomValues(a);
      p = String(a[0] % 10000).padStart(4, '0');
    } while (weak(p));
    return p;
  }

  // Stop double taps from sending a form twice.
  document.addEventListener('submit', (e) => {
    if (e.defaultPrevented) return;
    const btn = e.target.querySelector('button:not([type="button"])');
    if (btn) setTimeout(() => { btn.disabled = true; }, 0);
  });

  // Coming back with the browser's back button shows fresh counts.
  window.addEventListener('pageshow', (e) => { if (e.persisted) window.location.reload(); });

  // ---------- Page parts (run again after a live refresh) ----------
  function enhance(scope) {
    scope.querySelectorAll('[data-unit]').forEach(initUnit);
    scope.querySelectorAll('[data-assign]').forEach(initAssign);
    scope.querySelectorAll('[data-rota]').forEach(initRota);
  }

  // ---------- Assign: one person per apartment, or room by room ----------
  function initAssign(form) {
    form.querySelectorAll('.assign-unit').forEach((box) => {
      const pick = box.querySelector('[data-assign-unit]');
      const split = box.querySelector('[data-assign-split]');
      const rooms = [...box.querySelectorAll('[data-assign-room]')];
      pick.addEventListener('change', () => {
        if (pick.value === 'split') {
          split.open = true;
          rooms[0]?.focus();
        } else {
          rooms.forEach((r) => { r.value = pick.value; });
          split.open = false;
        }
      });
      rooms.forEach((r) => r.addEventListener('change', () => {
        const values = new Set(rooms.map((x) => x.value));
        pick.value = values.size === 1 ? [...values][0] : 'split';
      }));
    });
  }

  // ---------- Usual rota: same every day, or a tab per weekday ----------
  function initRota(form) {
    const same = form.querySelector('#mode-same');
    const days = form.querySelector('#mode-days');
    const tabbar = form.querySelector('.daytabs');
    const tabs = [...tabbar.querySelectorAll('[data-day]')];
    const panels = [...form.querySelectorAll('.rota-day')];
    let active = '1';

    // Switching to "different days" starts every day from the list you see now.
    function copyFirstDay() {
      const first = panels[0];
      panels.slice(1).forEach((panel) => {
        const n = panel.dataset.day;
        first.querySelectorAll('select').forEach((sel) => {
          const twin = panel.querySelector(`select[name="${sel.name.replace(/^w1\[/, `w${n}[`)}"]`);
          if (twin) twin.value = sel.value;
        });
        const openNow = [...first.querySelectorAll('[data-assign-split]')].map((d) => d.open);
        panel.querySelectorAll('[data-assign-split]').forEach((d, i) => { d.open = openNow[i]; });
      });
    }

    function sync() {
      const perDay = days.checked;
      tabbar.hidden = !perDay;
      panels.forEach((p) => { p.hidden = p.dataset.day !== (perDay ? active : '1'); });
      tabs.forEach((t) => {
        const on = t.dataset.day === active;
        t.setAttribute('aria-selected', String(on));
        t.tabIndex = on ? 0 : -1;
      });
    }

    days.addEventListener('change', () => {
      if (form.dataset.uniform === '1') { copyFirstDay(); form.dataset.uniform = '0'; }
      sync();
    });
    same.addEventListener('change', () => { active = '1'; sync(); });
    tabs.forEach((t) => t.addEventListener('click', () => { active = t.dataset.day; sync(); }));
    tabbar.addEventListener('keydown', (e) => {
      const i = tabs.findIndex((t) => t.dataset.day === active);
      const to = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[e.key];
      if (to === undefined) return;
      e.preventDefault();
      active = tabs[(to + tabs.length) % tabs.length].dataset.day;
      sync();
      tabs.find((t) => t.dataset.day === active).focus();
    });
    form.querySelectorAll('[data-set-date]').forEach((b) => b.addEventListener('click', () => {
      form.querySelector('#starts').value = b.dataset.setDate;
    }));
    sync();
  }

  // ---------- One apartment: rooms and tasks ----------
  function initUnit(root) {
    const date = root.dataset.d;
    const unit = root.dataset.u;
    const editable = root.dataset.editable === '1';
    const tabs = [...root.querySelectorAll('.room-tab')];
    const panels = [...root.querySelectorAll('.room-panel')];
    const tablist = root.querySelector('.rooms');
    const band = root.querySelector('[data-band]');
    const bar = root.querySelector('[data-actionbar]');
    let active = root.dataset.room;

    const panelOf = (code) => panels.find((p) => p.dataset.roomPanel === code);
    const tabOf = (code) => tabs.find((t) => t.dataset.room === code);
    const nameOf = (code) => panelOf(code)?.dataset.roomName || '';
    const isMine = (code) => tabOf(code)?.dataset.mine === '1';
    const isHandled = (li) => li.classList.contains('is-done') || li.classList.contains('is-fault');
    const countsOf = (code) => {
      const items = [...panelOf(code).querySelectorAll('.task')];
      return {
        done: items.filter(isHandled).length,
        total: items.length,
        faults: items.filter((li) => li.classList.contains('is-fault')).length,
      };
    };
    const roomUrl = (code) => {
      const u = new URL(root.dataset.self, window.location.href);
      u.searchParams.set('r', code);
      return u.toString();
    };
    const andList = (names) => (names.length < 2 ? names.join('') : `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`);

    // Room tabs
    function showRoom(code, focusTab) {
      if (!panelOf(code)) return;
      active = code;
      root.dataset.room = code;
      tabs.forEach((t) => {
        const on = t.dataset.room === code;
        t.setAttribute('aria-selected', String(on));
        t.tabIndex = on ? 0 : -1;
        if (on && focusTab) t.focus();
      });
      panels.forEach((p) => { p.hidden = p.dataset.roomPanel !== code; });
      history.replaceState(null, '', roomUrl(code));
      const top = tablist.getBoundingClientRect().top + window.scrollY - 8;
      if (window.scrollY > top) window.scrollTo({ top, behavior: reduceMotion ? 'auto' : 'smooth' });
      refresh(false);
    }

    tabs.forEach((t) => t.addEventListener('click', (e) => {
      e.preventDefault();
      showRoom(t.dataset.room, false);
    }));
    tablist.addEventListener('keydown', (e) => {
      const i = tabs.findIndex((t) => t.dataset.room === active);
      const to = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[e.key];
      if (to === undefined) return;
      e.preventDefault();
      showRoom(tabs[(to + tabs.length) % tabs.length].dataset.room, true);
    });

    // The next of your rooms, after the open one, that still has tasks left.
    function nextOpenRoom(per) {
      const i = tabs.findIndex((t) => t.dataset.room === active);
      for (let step = 1; step < tabs.length; step++) {
        const code = tabs[(i + step) % tabs.length].dataset.room;
        if (isMine(code) && per[code].done < per[code].total) return code;
      }
      return null;
    }

    // Bring every count, the band and the bottom bar in line with the ticks.
    function refresh(celebrate) {
      const per = {};
      let done = 0;
      let total = 0;
      let faults = 0;
      let myLeft = 0;
      const finished = [];
      tabs.forEach((t) => {
        const code = t.dataset.room;
        const c = countsOf(code);
        per[code] = c;
        done += c.done;
        total += c.total;
        faults += c.faults;
        if (isMine(code)) myLeft += c.total - c.done;
        const complete = c.done >= c.total;
        if (complete && !t.classList.contains('is-complete')) finished.push(code);
        t.classList.toggle('is-complete', complete);
        t.classList.toggle('has-fault', c.faults > 0);
        t.querySelector('[data-room-count]').textContent = complete ? 'Done' : `${c.done}/${c.total}`;
      });

      root.querySelectorAll('.task-group').forEach((g) => {
        const el = g.querySelector('[data-group-count]');
        if (!el) return;
        const items = [...g.querySelectorAll('.task')];
        el.textContent = `${items.filter(isHandled).length}/${items.length}`;
      });

      if (band && editable) {
        band.querySelector('[data-band-done]').textContent = String(done);
        if (!band.classList.contains('st-returned')) {
          band.classList.toggle('st-progress', done > 0);
          band.classList.toggle('st-new', done === 0);
          band.querySelector('[data-band-status]').textContent = done > 0 ? 'Cleaning' : 'Not started';
        }
      }

      const all = total > 0 && done >= total;
      let allNow = false;
      if (bar) {
        const info = bar.querySelector('[data-ab-info]');
        const next = bar.querySelector('[data-ab-next]');
        const send = bar.querySelector('[data-ab-send]');
        if (all) {
          info.hidden = true;
          next.hidden = true;
          if (send.hidden) {
            send.hidden = false;
            allNow = true;
          }
        } else {
          send.hidden = true;
          info.hidden = false;
          info.replaceChildren();
          const c = per[active];
          const left = c.total - c.done;
          const to = nextOpenRoom(per);
          const count = (n, text) => {
            const strong = document.createElement('strong');
            strong.textContent = String(n);
            info.append(strong, text);
          };
          if (isMine(active) && left > 0) {
            count(left, ` left in ${nameOf(active).toLowerCase()}`);
          } else if (myLeft > 0) {
            if (isMine(active)) info.append(`${nameOf(active)} done`);
            else count(myLeft, ' left in your rooms');
          } else {
            const others = [...new Set(tabs.filter((t) => !isMine(t.dataset.room) && per[t.dataset.room].done < per[t.dataset.room].total)
              .map((t) => t.dataset.who).filter(Boolean))];
            info.append(others.length
              ? `Your rooms are done. Waiting for ${andList(others)}.`
              : 'Your rooms are done. The other rooms have no one assigned yet.');
          }
          next.hidden = !to;
          if (to) {
            next.textContent = 'Next: ' + nameOf(to);
            next.href = roomUrl(to);
            next.dataset.room = to;
            const urgent = !(isMine(active) && left > 0);
            next.classList.toggle('btn-primary', urgent);
            next.classList.toggle('btn-secondary', !urgent);
          }
        }
      }

      if (celebrate) {
        if (allNow) {
          toast('Every room is done. Send it for checking.');
          buzz([15, 70, 15, 70, 30]);
        } else if (finished.length) {
          buzz([12, 60, 12]);
        }
      }
      return { per, done, total, faults };
    }

    // The "Next: room" button switches tabs without reloading.
    bar?.querySelector('[data-ab-next]')?.addEventListener('click', (e) => {
      const to = e.currentTarget.dataset.room;
      if (to) { e.preventDefault(); showRoom(to, false); }
    });

    // The send sheet mentions reported problems.
    const sendDlg = document.getElementById('dlg-send');
    sendDlg?.addEventListener('beforeopen', () => {
      const { faults } = refresh(false);
      sendDlg.querySelector('[data-send-faults]').textContent = faults
        ? ` ${faults} ${faults === 1 ? 'problem was' : 'problems were'} reported. Your admin will see ${faults === 1 ? 'it' : 'them'}.`
        : '';
    });

    refresh(false);
    if (!editable) return;

    // ----- Ticking -----
    const chains = new Map();
    const faultDlg = document.getElementById('dlg-fault');
    let current = null;

    function snapshot(li) {
      return {
        state: li.classList.contains('is-fault') ? 'fault' : li.classList.contains('is-done') ? 'done' : null,
        type: li.dataset.faultType || '',
        note: li.dataset.faultNote || '',
      };
    }

    function setState(li, state, type = '', note = '') {
      li.classList.toggle('is-done', state === 'done');
      li.classList.toggle('is-fault', state === 'fault');
      li.querySelector('.task-check').checked = Boolean(state);
      li.dataset.faultType = type || '';
      li.dataset.faultNote = note || '';
      li.querySelector('.task-fault').textContent = state === 'fault' ? `Problem: ${type}${note ? '. ' + note : ''}` : '';
    }

    async function send(payload) {
      const res = await fetch('api.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ d: date, u: unit, ...payload }),
      });
      let data = {};
      try { data = await res.json(); } catch (_) { /* not JSON */ }
      if (!res.ok) {
        const err = new Error(data.error || 'That change was not saved. Try again.');
        err.status = res.status;
        err.signin = Boolean(data.signin);
        throw err;
      }
      return data;
    }

    // Requests for the same task go one after another, so the last tap wins.
    function save(li, payload, before, okMessage) {
      const id = li.dataset.task;
      li.dataset.pending = String((Number(li.dataset.pending) || 0) + 1);
      const run = () => send({ ...payload, task: Number(id) })
        .then((data) => {
          const left = Number(li.dataset.pending) - 1;
          li.dataset.pending = String(left);
          if (left === 0) {
            const t = data.task;
            setState(li, t.state, t.fault_type, t.note);
            refresh(false);
          }
          if (okMessage) toast(okMessage);
        })
        .catch((err) => {
          li.dataset.pending = String(Math.max(0, Number(li.dataset.pending) - 1));
          setState(li, before.state, before.type, before.note);
          refresh(false);
          const offline = err instanceof TypeError;
          toast(offline ? 'No connection, so that was not saved. Try again when you have signal.' : err.message, 'error');
          if (err.signin) setTimeout(() => { window.location.href = 'login.php'; }, 1500);
          if (err.status === 409) setTimeout(() => window.location.reload(), 2000);
        });
      const p = (chains.get(id) || Promise.resolve()).then(run);
      chains.set(id, p);
    }

    root.addEventListener('change', (e) => {
      const input = e.target.closest('.task-check');
      if (!input) return;
      const li = input.closest('.task');
      const before = snapshot(li);
      const done = input.checked;
      setState(li, done ? 'done' : null);
      refresh(done);
      if (done) buzz(10);
      save(li, { action: 'mark', done }, before);
    });

    // A row with a problem opens the problem sheet instead of unticking.
    root.addEventListener('click', (e) => {
      const flag = e.target.closest('[data-flag]');
      if (flag) { openFault(flag.closest('.task')); return; }
      const hit = e.target.closest('.task-hit');
      if (!hit) return;
      const li = hit.closest('.task');
      if (li.classList.contains('is-fault') && faultDlg) {
        e.preventDefault();
        openFault(li);
      }
    });

    if (!faultDlg) return;
    const form = faultDlg.querySelector('form');
    const saveBtn = faultDlg.querySelector('[data-fault-save]');
    const removeBtn = faultDlg.querySelector('[data-fault-remove]');

    function openFault(li) {
      current = li;
      form.reset();
      const existing = li.classList.contains('is-fault');
      faultDlg.querySelector('[data-fault-task]').textContent = li.querySelector('.task-label').textContent;
      form.querySelectorAll('input[name="fault_type"]').forEach((r) => { r.checked = r.value === li.dataset.faultType; });
      form.elements.note.value = li.dataset.faultNote || '';
      removeBtn.hidden = !existing;
      saveBtn.textContent = existing ? 'Save changes' : 'Save problem';
      saveBtn.disabled = !form.querySelector('input[name="fault_type"]:checked');
      faultDlg.showModal();
    }

    form.addEventListener('change', () => {
      saveBtn.disabled = !form.querySelector('input[name="fault_type"]:checked');
    });

    form.addEventListener('submit', (e) => {
      e.preventDefault();
      const type = form.querySelector('input[name="fault_type"]:checked')?.value;
      if (!type || !current) return;
      const li = current;
      const note = form.elements.note.value.trim();
      const before = snapshot(li);
      setState(li, 'fault', type, note);
      refresh(true);
      faultDlg.close();
      save(li, { action: 'fault', fault_type: type, note }, before, 'Problem saved. It counts as done.');
    });

    removeBtn.addEventListener('click', () => {
      if (!current) return;
      const li = current;
      const before = snapshot(li);
      setState(li, null);
      refresh(false);
      faultDlg.close();
      save(li, { action: 'mark', done: false }, before, 'Problem removed. Tick the task when it is done.');
    });
  }

  // ---------- Live: screens that only show information refresh themselves ----------
  function initLive() {
    const main = document.querySelector('main[data-live]');
    if (!main) return;
    let sig = main.dataset.live;
    const date = main.dataset.liveDate;
    const every = (Number(main.dataset.liveEvery) || 15) * 1000;
    let busy = false;

    async function check() {
      if (busy || document.hidden || document.querySelector('dialog[open]')) return;
      busy = true;
      try {
        const r = await fetch(`api.php?action=pulse&d=${encodeURIComponent(date)}`, { credentials: 'same-origin', cache: 'no-store' });
        if (r.status === 401) { window.location.href = 'login.php'; return; }
        if (!r.ok) return;
        const j = await r.json();
        if (j.sig && j.sig !== sig) {
          const page = await fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' });
          const doc = new DOMParser().parseFromString(await page.text(), 'text/html');
          const fresh = doc.querySelector('main[data-live]');
          if (!fresh) { window.location.reload(); return; } // the screen changed kind (for example, it can be edited again)
          sig = fresh.dataset.live;
          const y = window.scrollY;
          main.innerHTML = fresh.innerHTML;
          document.body.className = doc.body.className;
          window.scrollTo(0, y);
          enhance(main);
        }
      } catch (_) {
        /* offline: try again next time */
      } finally {
        busy = false;
      }
    }

    setInterval(check, every);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) check(); });
  }

  enhance(document);
  initLive();
})();
