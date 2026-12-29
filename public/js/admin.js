// Verwaltung: Benutzer und Rollen (Schreibrecht users, nur admin) und Änderungsprotokoll (Leserecht audit).
import { api, errorText, ApiError } from './api.js';
import { el, clear, flash, formatDateTime } from './dom.js';
import { roleName } from './login.js';

const ACTIONS = {
  create: 'angelegt', update: 'geändert', import_create: 'beim Import angelegt', import_update: 'beim Import geändert',
  user_created: 'Person angelegt (erste Anmeldung)', roles: 'Rollen geändert', activate: 'aktiviert', deactivate: 'deaktiviert',
  delete: 'gelöscht', settings_update: 'Einstellungen geändert', coaches: 'Betreuer geändert',
  participant_add: 'Athlet hinzugefügt', participant_update: 'Athlet geändert', participant_remove: 'Athlet entfernt',
  school_letters: 'Schulbefreiungen erstellt', status: 'Status geändert', confirm: 'Eingaben bestätigt', unconfirm: 'Bestätigung aufgehoben', export: 'Liste exportiert',
  expense_add: 'Ausgabe hinzugefügt', expense_update: 'Ausgabe geändert', expense_remove: 'Ausgabe entfernt',
};
const OBJECTS = { player: 'Spieler', club: 'Verein', user: 'Person', coach: 'Betreuer', tournament: 'Turnier', calendar_event: 'Kalenderturnier', settings: 'Einstellungen' };

const PCT_FIELDS = [
  ['sibling_pct', 'Geschwisterkind (%)', true],
  ['cancel_pct', 'Absage (%)', true],
  ['guest_pct', 'anderer Landesverband (%)', false],
];
const LISTS = [['cost_items', 'Kostenpunkte'], ['accounts', 'Konten']];

export async function renderAdmin(root, sess) {
  clear(root);
  const usersBox = el('div');
  const feesBox = el('div');
  const auditBox = el('div');
  root.append(usersBox, feesBox, auditBox);
  if (sess.can('users', 'write')) await renderUsers(usersBox, sess);
  if (sess.can('settings.fees', 'write')) await renderFees(feesBox);
  if (sess.can('audit')) await renderAudit(auditBox);
}

/**
 * Sätze für den Eigenanteil und die Listen Kostenpunkte und Konten (Schreibrecht settings.fees).
 * Einträge werden nie gelöscht, nur inaktiv gesetzt. Die angezeigte Reihenfolge wird gespeichert.
 */
async function renderFees(box) {
  let data;
  try {
    data = await api('GET', '/api/settings/fees');
  } catch (e) {
    if (!(e instanceof ApiError && e.status === 401)) clear(box).append(el('p', { class: 'msg err' }, errorText(e)));
    return;
  }
  const msg = el('p', { class: 'msg err', hidden: true });
  const pct = {};
  const pctLabels = PCT_FIELDS.map(([key, text]) => {
    const v = data.fees[key];
    pct[key] = el('input', { type: 'text', inputmode: 'numeric', maxlength: '4', value: v === null ? '' : String(v) });
    return el('label', { dataset: { field: key } }, text, pct[key], el('span', { class: 'fe' }));
  });
  const lists = {};
  const listBoxes = LISTS.map(([key, title]) => {
    const tbody = el('tbody');
    const rows = []; // {id, label, active, tr}
    const addRow = (item) => {
      const label = el('input', { type: 'text', maxlength: '100', value: item.label, 'aria-label': title + ': Bezeichnung' });
      const active = el('input', { type: 'checkbox', checked: item.active, 'aria-label': 'aktiv' });
      const entry = { id: item.id, label, active, tr: null };
      const move = (d) => {
        const i = rows.indexOf(entry);
        const j = i + d;
        if (j < 0 || j >= rows.length) return;
        [rows[i], rows[j]] = [rows[j], rows[i]];
        for (const r of rows) tbody.append(r.tr);
      };
      entry.tr = el('tr', { class: item.active ? null : 'passive' },
        el('td', {}, label),
        el('td', {}, el('label', {}, active, ' aktiv')),
        el('td', {}, el('button', { type: 'button', onclick: () => move(-1) }, 'hoch'), ' ',
          el('button', { type: 'button', onclick: () => move(1) }, 'runter')));
      rows.push(entry);
      tbody.append(entry.tr);
    };
    data[key].forEach(addRow);
    const fresh = el('input', { type: 'text', class: 'new', maxlength: '100', 'aria-label': title + ': neuer Eintrag' });
    lists[key] = rows;
    return el('div', { class: 'slist', dataset: { list: key } },
      el('h3', {}, title),
      el('table', {}, el('thead', {}, el('tr', {}, ['Bezeichnung', 'Status', 'Reihenfolge'].map((h) => el('th', {}, h)))), tbody),
      el('div', { class: 'toolbar' }, fresh, el('button', { type: 'button', onclick: () => {
        const text = fresh.value.trim();
        if (!text) return;
        addRow({ id: undefined, label: text, active: true });
        fresh.value = '';
      } }, 'Hinzufügen')));
  });

  const save = async () => {
    msg.hidden = true;
    for (const l of box.querySelectorAll('label[data-field]')) { l.classList.remove('bad'); l.querySelector('.fe').textContent = ''; }
    for (const i of box.querySelectorAll('input.bad')) i.classList.remove('bad');
    const fees = {};
    const bad = [];
    for (const [key, , required] of PCT_FIELDS) {
      const t = pct[key].value.trim();
      if (t === '' && !required) fees[key] = null;
      else if (/^\d{1,4}$/.test(t)) fees[key] = Number(t);
      else bad.push(key);
    }
    if (bad.length) {
      for (const key of bad) {
        const l = box.querySelector(`label[data-field="${key}"]`);
        l.classList.add('bad');
        l.querySelector('.fe').textContent = 'ganze Zahl eingeben';
      }
      msg.textContent = 'Bitte die Prozentwerte als ganze Zahl eingeben.';
      msg.hidden = false;
      return;
    }
    const body = { fees };
    for (const [key] of LISTS) {
      body[key] = lists[key].map((r) => (r.id === undefined
        ? { label: r.label.value.trim(), active: r.active.checked }
        : { id: r.id, label: r.label.value.trim(), active: r.active.checked }));
    }
    try {
      await api('PUT', '/api/settings/fees', body);
    } catch (e) {
      for (const f of (e.body && e.body.fields) || []) {
        let m = /^fees\.(\w+)$/.exec(f);
        if (m) {
          const l = box.querySelector(`label[data-field="${CSS.escape(m[1])}"]`);
          if (l) { l.classList.add('bad'); l.querySelector('.fe').textContent = 'ungültig'; }
          continue;
        }
        m = /^(cost_items|accounts)\.(\d+)\./.exec(f);
        const row = m && lists[m[1]][Number(m[2])];
        if (row) row.label.classList.add('bad');
      }
      msg.textContent = e.body && e.body.reason === 'duplicate' ? 'Eine Bezeichnung kommt doppelt vor.' : errorText(e);
      msg.hidden = false;
      return;
    }
    flash('Gespeichert.');
    renderFees(box);
  };

  clear(box).append(el('section', { class: 'panel fees' },
    el('h2', {}, 'Eigenanteile und Listen'),
    el('p', { class: 'warn' }, 'Änderungen gelten nur für neu angelegte Turniere.'),
    el('p', {}, 'Sätze in Prozent vom Grundbetrag eines Turniers. Ohne Satz für „anderer Landesverband“ wird der Betrag je Athlet von Hand eingetragen.'),
    el('div', { class: 'form' }, pctLabels),
    el('div', { class: 'slists' }, listBoxes),
    msg,
    el('div', { class: 'actions' }, el('button', { type: 'button', class: 'p', onclick: save }, 'Speichern'))));
}

async function renderUsers(box, sess) {
  let data;
  try {
    data = await api('GET', '/api/users');
  } catch (e) {
    if (!(e instanceof ApiError && e.status === 401)) clear(box).append(el('p', { class: 'msg err' }, errorText(e)));
    return;
  }
  const reload = () => renderUsers(box, sess);
  clear(box).append(el('section', { class: 'panel' },
    el('h2', {}, 'Benutzer und Rollen'),
    el('p', {}, 'Name und E-Mail kommen aus dem Anmeldedienst. Personen werden nicht gelöscht, nur deaktiviert.'),
    el('div', { class: 'sc' }, el('table', { class: 'users' },
      el('thead', {}, el('tr', {}, ['Name', 'E-Mail', 'Rollen', 'Status', ''].map((h) => el('th', {}, h)))),
      el('tbody', {}, data.users.map((u) => {
        const boxes = data.role_keys.map((k) => el('input', { type: 'checkbox', value: k, checked: u.roles.includes(k) }));
        const saveRoles = async () => {
          const roles = boxes.filter((b) => b.checked).map((b) => b.value);
          try {
            await api('PUT', `/api/users/${u.id}/roles`, { roles });
          } catch (e) {
            flash(errorText(e), 'err');
            reload();
            return;
          }
          // Eigene Rollen geändert: Seite neu laden, damit Kacheln und Rechte stimmen.
          if (u.id === sess.me.id) { location.reload(); return; }
          flash('Rollen gespeichert.');
          reload();
        };
        const toggle = async () => {
          try {
            await api('PUT', `/api/users/${u.id}`, { active: !u.active });
          } catch (e) {
            flash(errorText(e), 'err');
            reload();
            return;
          }
          if (u.id === sess.me.id) { location.reload(); return; } // selbst deaktiviert: Sitzung ist beendet
          flash(u.active ? 'Person deaktiviert.' : 'Person aktiviert.');
          reload();
        };
        return el('tr', { class: u.active ? null : 'passive' },
          el('td', {}, u.name, u.id === sess.me.id ? ' (ich)' : ''),
          el('td', {}, u.email || ''),
          el('td', {}, el('div', { class: 'roles' }, boxes.map((b, i) => el('label', {}, b, roleName(data.role_keys[i])))),
            el('button', { type: 'button', onclick: saveRoles }, 'Rollen speichern')),
          el('td', {}, u.active ? 'aktiv' : 'inaktiv'),
          el('td', {}, el('button', { type: 'button', onclick: toggle }, u.active ? 'Deaktivieren' : 'Aktivieren')));
      })))),
  ));
}

async function renderAudit(box) {
  let entries;
  try {
    entries = (await api('GET', '/api/audit?limit=200')).entries;
  } catch (e) {
    if (!(e instanceof ApiError && e.status === 401)) clear(box).append(el('p', { class: 'msg err' }, errorText(e)));
    return;
  }
  clear(box).append(el('section', { class: 'panel' },
    el('h2', {}, 'Änderungsprotokoll (neueste 200)'),
    el('p', {}, 'Das Protokoll nennt nur Feldnamen und Rollen, keine Werte und keine Gesundheitsinhalte.'),
    el('div', { class: 'sc' }, el('table', {},
      el('thead', {}, el('tr', {}, ['Zeit', 'Wer', 'Was', 'Objekt', 'Details'].map((h) => el('th', {}, h)))),
      el('tbody', {}, entries.map((a) => el('tr', {},
        el('td', {}, formatDateTime(a.at)),
        el('td', {}, a.user_name || 'System'),
        el('td', {}, ACTIONS[a.action] || a.action),
        el('td', {}, `${OBJECTS[a.object_type] || a.object_type} ${a.object_id ?? ''}`.trim()),
        el('td', { class: 'wrap' }, a.summary))))))));
}
