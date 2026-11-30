// Reiter „Betreuer“: Betreuerliste (Design Turnierabrechnung 8.1). Lesen mit Leserecht coaches, Anlegen und
// Ändern mit Schreibrecht coaches. Betreuer werden nie gelöscht, nur auf passiv gesetzt. Keine Kontodaten.
import { api, errorText, ApiError } from './api.js';
import { el, clear, flash } from './dom.js';

const DUPLICATE = {
  user_id: 'Dieses Benutzerkonto gehört schon zu einem anderen Betreuer.',
  player_id: 'Dieser Kaderspieler gehört schon zu einem anderen Betreuer.',
};

export async function renderCoaches(box, sess) {
  let data;
  try {
    data = await api('GET', '/api/coaches');
  } catch (e) {
    if (!(e instanceof ApiError && e.status === 401)) clear(box).append(el('p', { class: 'msg err' }, errorText(e)));
    return;
  }
  const canWrite = sess.can('coaches', 'write');
  const reload = () => renderCoaches(box, sess);
  // Natives append setzt null als Text „null“ ein: deshalb über el() (lässt null weg).
  clear(box).append(el('div', {},
    el('div', { class: 'toolbar' },
      el('span', { class: 'count' }, `${data.coaches.length} Betreuer`),
      canWrite ? el('button', { type: 'button', onclick: () => edit(null, data.users || [], reload) }, 'Betreuer hinzufügen') : null),
    canWrite ? el('p', { class: 'msg' }, 'Betreuer werden nicht gelöscht, sondern auf passiv gesetzt. '
      + 'Das Benutzerkonto bestimmt, wer als dieser Betreuer Turniere sieht.') : null,
    el('div', { class: 'sc' }, el('table', { class: 'coaches' },
      el('thead', {}, el('tr', {}, ['Name', 'Vorname', 'aktiv', 'Benutzerkonto', 'Kaderspieler', canWrite ? '' : null]
        .filter((h) => h !== null).map((h) => el('th', {}, h)))),
      el('tbody', {}, data.coaches.map((c) => el('tr', { class: c.active ? null : 'passive' },
        el('td', {}, c.last_name),
        el('td', {}, c.first_name),
        el('td', {}, c.active ? 'aktiv' : 'passiv'),
        el('td', {}, c.user_name || ''),
        el('td', {}, c.player_name || ''),
        canWrite ? el('td', {}, el('button', { type: 'button', class: 'link', onclick: () => edit(c, data.users || [], reload) }, 'Bearbeiten')) : null)))),
    ),
  ));
}

/** Auswahl mit Suchfeld: Die Suche blendet nicht passende Einträge aus, „keine Verknüpfung“ bleibt immer da. */
function pickList(items, selected, label) {
  const select = el('select', { 'aria-label': label },
    el('option', { value: '' }, 'keine Verknüpfung'),
    items.map((it) => el('option', { value: String(it.id), selected: it.id === selected }, it.label)));
  const search = el('input', { type: 'search', placeholder: 'suchen …', 'aria-label': label + ' suchen' });
  search.addEventListener('input', () => {
    const q = search.value.trim().toLocaleLowerCase('de-DE');
    for (const o of select.options) {
      o.hidden = o.value !== '' && q !== '' && !o.textContent.toLocaleLowerCase('de-DE').includes(q) && !o.selected;
    }
  });
  return { search, select, value: () => (select.value === '' ? null : Number(select.value)) };
}

async function edit(row, users, reload) {
  const isNew = row === null;
  let players = [];
  try {
    players = (await api('GET', '/api/players')).players
      .map((p) => ({ id: p.id, label: `${p.last_name}, ${p.first_name}` }))
      .sort((a, b) => a.label.localeCompare(b.label, 'de'));
  } catch (e) {
    if (e instanceof ApiError && e.status === 401) return;
    flash(errorText(e), 'err');
    return;
  }
  const inputs = {
    last_name: el('input', { type: 'text', maxlength: '100', value: isNew ? '' : row.last_name }),
    first_name: el('input', { type: 'text', maxlength: '100', value: isNew ? '' : row.first_name }),
    active: el('input', { type: 'checkbox', checked: isNew ? true : row.active }),
  };
  const user = pickList(users.map((u) => ({ id: u.id, label: u.name })), isNew ? null : row.user_id, 'Benutzerkonto');
  const player = pickList(players, isNew ? null : row.player_id, 'Kaderspieler');
  const field = (key, text, ...nodes) => el('label', { dataset: { field: key } }, text, ...nodes, el('span', { class: 'fe' }));
  const form = el('div', { class: 'form' },
    field('last_name', 'Name', inputs.last_name),
    field('first_name', 'Vorname', inputs.first_name),
    field('user_id', 'Benutzerkonto', user.search, user.select),
    field('player_id', 'Kaderspieler', player.search, player.select),
    el('label', { dataset: { field: 'active' }, class: 'check' }, inputs.active, ' aktiv', el('span', { class: 'fe' })));
  const msg = el('p', { class: 'msg err', hidden: true });
  const dlg = el('dialog', {},
    el('h2', {}, isNew ? 'Neuer Betreuer' : `${row.last_name}, ${row.first_name}`),
    el('p', { class: 'warn' }, 'Keine Kontodaten eintragen, sie liegen in DiGS.'),
    form, msg,
    el('div', { class: 'actions' },
      el('button', { type: 'button', onclick: () => dlg.close() }, 'Abbrechen'),
      el('button', { type: 'button', class: 'p', onclick: () => save() }, 'Speichern')));
  const save = async () => {
    for (const l of form.querySelectorAll('label')) { l.classList.remove('bad'); l.querySelector('.fe').textContent = ''; }
    msg.hidden = true;
    const now = {
      last_name: inputs.last_name.value.trim(),
      first_name: inputs.first_name.value.trim(),
      active: inputs.active.checked,
      user_id: user.value(),
      player_id: player.value(),
    };
    const body = {};
    for (const [k, v] of Object.entries(now)) {
      if (isNew ? (v !== null || k === 'last_name' || k === 'first_name') : v !== row[k]) body[k] = v;
    }
    if (isNew && body.active === true) delete body.active; // Standard auf dem Server
    if (!isNew && !Object.keys(body).length) { dlg.close(); return; }
    try {
      if (isNew) await api('POST', '/api/coaches', body);
      else await api('PUT', '/api/coaches/' + row.id, body);
    } catch (e) {
      const fields = (e.body && e.body.fields) || [];
      for (const f of fields) {
        const l = form.querySelector(`label[data-field="${CSS.escape(f)}"]`);
        if (l) { l.classList.add('bad'); l.querySelector('.fe').textContent = e.body.reason === 'duplicate' ? 'schon vergeben' : 'ungültig'; }
      }
      msg.textContent = e.body && e.body.reason === 'duplicate' && DUPLICATE[fields[0]] ? DUPLICATE[fields[0]] : errorText(e);
      msg.hidden = false;
      return;
    }
    dlg.close();
    flash(isNew ? 'Betreuer angelegt.' : 'Gespeichert.');
    reload();
  };
  dlg.addEventListener('close', () => dlg.remove());
  document.body.append(dlg);
  dlg.showModal();
}
