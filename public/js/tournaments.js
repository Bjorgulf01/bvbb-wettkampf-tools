// Turnierübersicht (Design Turnierabrechnung 8.12, Variante A). Welche Turniere erscheinen, entscheidet der Server;
// die Filter wirken nur auf die gelieferte Liste. „Neues Turnier“ mit Schreibrecht tournaments oder tournaments.all.
import { api, errorText, ApiError } from './api.js';
import { el, clear } from './dom.js';
import { parseEuro, formatEuro, formatTerm } from './money.js';

export const STATUS_TEXT = { planning: 'Planung', accounting: 'In Abrechnung', review: 'Zur Prüfung', checked: 'Geprüft' };
export const AMOUNT_HINT = 'Bitte einen Betrag wie 12,50 eingeben.';
export const END_BEFORE_START = 'Das Ende liegt vor dem Anfang.';

/** Filter bleiben beim Zurückkehren zur Übersicht erhalten (nur in dieser Sitzung des Browsers). */
const state = { status: '', year: null, mine: null, search: '' };

export async function renderTournaments(root, sess) {
  const hash = location.hash;
  let list;
  let accounts;
  try {
    const data = await api('GET', '/api/tournaments');
    list = data.tournaments;
    accounts = (data.options && data.options.accounts) || [];
  } catch (e) {
    if (!(e instanceof ApiError && e.status === 401)) clear(root).append(el('p', { class: 'msg err' }, errorText(e)));
    return;
  }
  if (location.hash !== hash) return; // inzwischen weiternavigiert: die neue Seite nicht überschreiben
  const all = sess.can('tournaments.all');
  const canCreate = sess.can('tournaments', 'write') || sess.can('tournaments.all', 'write');
  const thisYear = String(new Date().getFullYear());
  const years = [...new Set([thisYear, ...list.map((t) => t.start_date.slice(0, 4))])].sort().reverse();
  if (state.year === null || (state.year !== '' && !years.includes(state.year))) state.year = thisYear;
  if (!all) state.mine = true;
  else if (state.mine === null) state.mine = false;

  const status = el('select', {}, [['', 'Alle'], ...Object.entries(STATUS_TEXT)].map(([v, t]) =>
    el('option', { value: v, selected: state.status === v }, t)));
  const year = el('select', {}, el('option', { value: '', selected: state.year === '' }, 'alle'),
    years.map((y) => el('option', { value: y, selected: state.year === y }, y)));
  const mine = el('input', { type: 'checkbox', checked: state.mine, disabled: !all });
  const search = el('input', { type: 'search', value: state.search, placeholder: 'Maßnahme oder Ort' });
  const count = el('span', { class: 'count' });
  const tbody = el('tbody');

  const show = () => {
    Object.assign(state, { status: status.value, year: year.value, mine: mine.checked, search: search.value });
    const q = state.search.trim().toLocaleLowerCase('de-DE');
    const rows = list.filter((t) => (!state.status || t.status === state.status)
      && (!state.year || t.start_date.startsWith(state.year))
      && (!state.mine || t.mine)
      && (!q || `${t.title} ${t.place}`.toLocaleLowerCase('de-DE').includes(q)));
    count.textContent = `${rows.length} von ${list.length} Turnieren`;
    clear(tbody).append(...rows.map((t) => el('tr', {
      class: 'click', dataset: { id: String(t.id) }, tabindex: '0',
      onclick: () => { location.hash = '#/turniere/' + t.id; },
      onkeydown: (e) => { if (e.key === 'Enter') location.hash = '#/turniere/' + t.id; },
    },
    el('td', { class: 'nowrap' }, formatTerm(t.start_date, t.end_date)),
    el('td', {}, el('b', {}, t.title), ' · ', t.place),
    el('td', {}, STATUS_TEXT[t.status] || t.status,
      t.status === 'accounting' ? el('small', { class: 'sub' }, ` ${t.coaches_confirmed} von ${t.coaches_total} bestätigt`) : null),
    el('td', { class: 'num' }, String(t.athletes)),
    el('td', { class: 'num nowrap' }, typeof t.subsidy_cents === 'number' ? formatEuro(t.subsidy_cents) : '–'))));
    if (!rows.length) tbody.append(el('tr', {}, el('td', { colspan: '5' }, 'Keine Turniere.')));
  };
  for (const c of [status, year, mine]) c.addEventListener('change', show);
  search.addEventListener('input', show);

  clear(root).append(
    el('div', { class: 'toolbar' }, count,
      canCreate ? el('button', { type: 'button', class: 'p', onclick: () => tournamentDialog({
        accounts, title: 'Neues Turnier', button: 'Anlegen', path: '/api/tournaments', onCreated: (res) => { location.hash = '#/turniere/' + res.id; },
      }) }, 'Neues Turnier') : null),
    el('div', { class: 'filters' },
      el('label', { dataset: { filter: 'status' } }, 'Status', status),
      el('label', { dataset: { filter: 'year' } }, 'Jahr', year),
      el('label', { dataset: { filter: 'mine' }, class: 'inline' }, mine, ' nur meine'),
      el('label', { dataset: { filter: 'search' } }, 'Suche', search)),
    el('div', { class: 'sc' }, el('table', { class: 'tournaments' },
      el('thead', {}, el('tr', {}, ['Termin', 'Maßnahme · Ort', 'Status', 'Athleten', 'Zuschuss'].map((h) => el('th', {}, h)))),
      tbody)),
  );
  show();
}

/**
 * Dialog zum Anlegen eines Turniers, auch aus der Turnierplanung. Sätze kommen auf dem Server aus der Verwaltung.
 * values: vorausgefüllte Felder; intro: Absatz über den Feldern; onCreated bekommt die Antwort des Servers,
 * onError den Fehler, den der Dialog schon anzeigt.
 */
export function tournamentDialog({ accounts, title, button, path, values = {}, intro = null, onCreated, onError = () => {} }) {
  const inputs = {
    title: el('input', { type: 'text', maxlength: '190' }),
    place: el('input', { type: 'text', maxlength: '190' }),
    start_date: el('input', { type: 'date' }),
    end_date: el('input', { type: 'date' }),
    base_fee: el('input', { type: 'text', inputmode: 'decimal', placeholder: '150,00' }),
    account: el('select', {}, el('option', { value: '' }, '–'), accounts.map((a) => el('option', { value: a }, a))),
  };
  for (const [k, v] of Object.entries(values)) inputs[k].value = v ?? '';
  const labels = { title: 'Maßnahme', place: 'Ort', start_date: 'von', end_date: 'bis', base_fee: 'Eigenanteil je Athlet (€)', account: 'Konto' };
  const form = el('div', { class: 'form' }, Object.entries(inputs).map(([k, input]) =>
    el('label', { dataset: { field: k } }, labels[k], input, el('span', { class: 'fe' }))));
  const msg = el('p', { class: 'msg err', hidden: true });
  const dlg = el('dialog', {}, el('h2', {}, title), intro ? el('p', {}, intro) : null, form, msg,
    el('div', { class: 'actions' },
      el('button', { type: 'button', onclick: () => dlg.close() }, 'Abbrechen'),
      el('button', { type: 'button', class: 'p', onclick: () => save() }, button)));
  const mark = (fields, texts) => {
    for (const f of fields) {
      const l = form.querySelector(`label[data-field="${CSS.escape(f)}"]`);
      if (l) { l.classList.add('bad'); l.querySelector('.fe').textContent = texts[f] || 'ungültig'; }
    }
  };
  let busy = false;
  const save = async () => {
    if (busy) return; // ein Doppelklick legt nur ein Turnier an
    for (const l of form.querySelectorAll('label')) { l.classList.remove('bad'); l.querySelector('.fe').textContent = ''; }
    msg.hidden = true;
    const fee = parseEuro(inputs.base_fee.value);
    const problems = [];
    if (fee === null) { mark(['base_fee'], { base_fee: AMOUNT_HINT }); problems.push(AMOUNT_HINT); }
    if (inputs.start_date.value && inputs.end_date.value && inputs.end_date.value < inputs.start_date.value) {
      mark(['end_date'], { end_date: END_BEFORE_START });
      problems.push(END_BEFORE_START);
    }
    if (problems.length) { msg.textContent = problems.join(' '); msg.hidden = false; return; }
    const body = {
      title: inputs.title.value, place: inputs.place.value,
      start_date: inputs.start_date.value || null, end_date: inputs.end_date.value || null,
      base_fee_cents: fee,
    };
    if (inputs.account.value) body.account = inputs.account.value;
    let res;
    busy = true;
    try {
      res = await api('POST', path, body);
    } catch (e) {
      busy = false;
      const fields = ((e.body && e.body.fields) || []).map((f) => (f === 'base_fee_cents' ? 'base_fee' : f));
      mark(fields, { end_date: END_BEFORE_START });
      msg.textContent = e.body && e.body.error === 'no_coach_link'
        ? 'Ihr Konto ist mit keinem Betreuer verknüpft. Bitte bei der Kaderpflege melden.'
        : e.body && e.body.error === 'linked' ? 'Das Turnier ist schon in die Turnierabrechnung übernommen.'
        : fields.includes('end_date') ? END_BEFORE_START : errorText(e);
      msg.hidden = false;
      onError(e);
      return;
    }
    dlg.close();
    onCreated(res);
  };
  dlg.addEventListener('close', () => dlg.remove());
  document.body.append(dlg);
  dlg.showModal();
}
