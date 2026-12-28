// Kachel „Turnierplanung“: Rahmen mit den Unterpunkten „Turniere importieren“ und „Turnierplan“, dazu der Dialog
// zum Anlegen und Bearbeiten eines Kalenderturniers. Anlegen, Ändern und Import nur mit Schreibrecht calendar.import.
import { api, errorText, ApiError } from './api.js';
import { el, clear, flash, formatDate } from './dom.js';
import { formatTerm } from './money.js';
import { END_BEFORE_START } from './tournaments.js';
import { renderPlanningImport } from './planning-import.js';

/** Altersklassen eines Turniers, wie auf dem Server (RowBuilder::CLASSES). */
const CLASSES = ['U09', 'U11', 'U13', 'U15', 'U17', 'U19', 'O19'];

/** Gewähltes Jahr im Turnierplan, bleibt beim Wechsel der Unterpunkte erhalten. run: nur die letzte Anfrage zählt. */
const state = { year: null, run: 0 };

/** sub: 'import', 'turniere' oder null (dann entscheidet der Inhalt des Kalenders). */
export async function renderPlanning(root, sess, sub) {
  const canImport = sess.can('calendar.import', 'write');
  const box = el('div');
  const page = el('div', { class: 'planning' }, box);
  clear(root).append(page);
  try {
    if (!canImport) sub = 'turniere';
    else if (!sub) sub = (await api('GET', '/api/calendar/events')).years.length ? 'turniere' : 'import';
  } catch (e) {
    showError(box, e);
    return;
  }
  if (!page.isConnected) return; // inzwischen auf einer anderen Seite
  const hash = '#/planung/' + sub;
  if (location.hash !== hash) history.replaceState(null, '', hash); // ohne eigenen Schritt für „Zurück“
  const tab = (key, text) => el('button', {
    type: 'button', 'aria-selected': String(sub === key), onclick: () => { location.hash = '#/planung/' + key; },
  }, text);
  page.prepend(el('nav', { class: 'tabs', 'aria-label': 'Turnierplanung' },
    canImport ? tab('import', 'Turniere importieren') : null, tab('turniere', 'Turnierplan')));
  await (sub === 'import' ? renderPlanningImport(box) : renderPlan(box, canImport));
}

export function showError(box, e) {
  if (!(e instanceof ApiError && e.status === 401)) clear(box).append(el('p', { class: 'msg err' }, errorText(e)));
}

/** Ab Oktober das folgende Jahr, sonst das laufende. Ohne Turniere darin das nächste spätere, sonst das letzte. */
export function defaultYear(years, today = new Date()) {
  const wanted = today.getFullYear() + (today.getMonth() >= 9 ? 1 : 0);
  const candidates = [wanted, today.getFullYear(), ...years.filter((y) => y > wanted), ...[...years].reverse()];
  return candidates.find((y) => years.includes(y)) ?? wanted;
}

/** Vorläufiger Turnierplan: einfache Tabelle eines Jahres (Bewerten und Vormerken folgen mit Teil B). */
async function renderPlan(box, canEdit) {
  const run = ++state.run;
  const wanted = state.year;
  let events;
  let years;
  try {
    const first = await api('GET', '/api/calendar/events' + (wanted ? '?year=' + wanted : ''));
    years = first.years;
    const shown = years.includes(wanted) ? wanted : defaultYear(years);
    events = shown === wanted ? first.events : (await api('GET', '/api/calendar/events?year=' + shown)).events;
    if (run !== state.run) return;
    state.year = shown;
  } catch (e) {
    if (run !== state.run) return;
    state.year = null; // beim nächsten Aufruf neu wählen, sonst hinge die Ansicht an diesem Jahr fest
    showError(box, e);
    return;
  }
  // Nach dem Speichern das Jahr des Turniers zeigen, sonst wäre ein neues Turnier womöglich nicht zu sehen.
  const reload = (savedYear) => { if (savedYear) state.year = savedYear; return renderPlan(box, canEdit); };
  const year = el('select', { onchange: async () => {
    state.year = Number(year.value);
    await reload();
    box.querySelector('.toolbar select')?.focus(); // die Auswahl ist neu gezeichnet
  } },
    (years.length ? years : [state.year]).map((y) => el('option', { value: String(y), selected: y === state.year }, String(y))));
  const count = events.length === 1 ? '1 Turnier' : `${events.length} Turniere`;
  clear(box).append(
    el('div', { class: 'toolbar' },
      el('label', {}, 'Jahr', year),
      el('span', { class: 'count' }, `${count} im Jahr ${state.year}`),
      canEdit ? el('button', { type: 'button', onclick: () => eventDialog(null, reload) }, 'Turnier von Hand anlegen') : null),
    el('div', { class: 'sc' }, el('table', { class: 'cal-plan' },
      el('thead', {}, el('tr', {}, ['Termin', 'Name', 'Ort', 'AK', 'Meldeschluss', canEdit ? '' : null]
        .filter((h) => h !== null).map((h) => el('th', {}, h)))),
      el('tbody', {}, events.length ? events.map((e) => eventRow(e, canEdit, reload))
        : el('tr', {}, el('td', { colspan: canEdit ? '6' : '5' }, 'Keine Turniere.'))))),
  );
}

/** Tabellenzeile eines Turniers, auch für die Liste „Altersklasse fehlt“. */
export function eventRow(e, canEdit, onSaved) {
  return el('tr', { dataset: { id: String(e.id) }, class: e.cancelled ? 'passive' : null },
    el('td', { class: 'nowrap' }, formatTerm(e.start_date, e.end_date)),
    el('td', {}, el('b', {}, e.title), e.cancelled ? [' ', el('span', { class: 'cal-cancelled' }, 'abgesagt')] : null),
    el('td', {}, [e.place, e.country && e.country !== 'Deutschland' ? e.country : null].filter(Boolean).join(', ') || '–'),
    el('td', {}, e.classes.map((c) => c.ak).join(', ') || 'fehlt'),
    el('td', { class: 'nowrap' }, e.entry_deadline ? formatDate(e.entry_deadline) : '–'),
    canEdit ? el('td', {}, el('button', { type: 'button', 'aria-label': 'Bearbeiten: ' + e.title, onclick: () => eventDialog(e, onSaved) }, 'Bearbeiten')) : null);
}

const FIELDS = {
  title: ['Name', { type: 'text', maxlength: '190' }],
  start_date: ['von', { type: 'date' }],
  end_date: ['bis', { type: 'date' }],
  place: ['Ort', { type: 'text', maxlength: '190' }],
  postal_code: ['Postleitzahl', { type: 'text', maxlength: '12' }],
  country: ['Land', { type: 'text', maxlength: '60' }],
  entry_deadline: ['Meldeschluss', { type: 'date' }],
  organizer: ['Veranstalter', { type: 'text', maxlength: '40' }],
  category: ['Kategorie', { type: 'text', maxlength: '100' }],
  tournament_url: ['Link zum Turnier', { type: 'url', maxlength: '500', placeholder: 'https://…' }],
  announcement_url: ['Link zur Ausschreibung', { type: 'url', maxlength: '500', placeholder: 'https://…' }],
};

/**
 * Turnier anlegen (event null) oder bearbeiten. Beim Bearbeiten gehen nur geänderte Felder an den Server.
 * onSaved bekommt das Jahr des gespeicherten Turniers, nach dem Löschen nichts.
 */
export function eventDialog(event, onSaved) {
  const inputs = {};
  const label = (key, text, ...children) => el('label', { dataset: { field: key } }, text, ...children, el('span', { class: 'fe' }));
  const labels = [];
  for (const [key, [text, attrs]] of Object.entries(FIELDS)) {
    if (event && key === 'organizer') continue; // gehört zum Schlüssel der Quelle, nicht änderbar
    inputs[key] = el('input', { ...attrs, value: event ? event[key] ?? '' : key === 'organizer' ? 'BVBB' : key === 'country' ? 'Deutschland' : '' });
    labels.push(label(key, text, inputs[key]));
  }
  const before = event ? event.classes.map((c) => c.ak) : [];
  const boxes = CLASSES.map((ak) => el('input', { type: 'checkbox', value: ak, checked: before.includes(ak) }));
  const cancelled = el('input', { type: 'checkbox', checked: !!(event && event.cancelled) });
  const form = el('div', { class: 'form' }, labels,
    el('fieldset', { class: 'full cal-classes', dataset: { field: 'classes' } }, el('legend', {}, 'Altersklassen'),
      boxes.map((b) => el('label', {}, b, ' ' + b.value)), el('span', { class: 'fe' })),
    event ? el('label', { class: 'check', dataset: { field: 'cancelled' } }, cancelled, 'abgesagt', el('span', { class: 'fe' })) : null);
  const msg = el('p', { class: 'msg err', hidden: true });
  const manual = event && event.sources.length === 1 && event.sources[0] === 'manual';
  const buttons = [
    manual ? el('button', { type: 'button', class: 'danger', onclick: () => remove() }, 'Löschen') : null,
    el('button', { type: 'button', onclick: () => dlg.close() }, 'Abbrechen'),
    el('button', { type: 'button', class: 'p', onclick: () => save() }, event ? 'Speichern' : 'Anlegen'),
  ];
  const dlg = el('dialog', {}, el('h2', {}, event ? 'Turnier bearbeiten' : 'Turnier von Hand anlegen'),
    event && !manual ? el('p', { class: 'hint' }, 'Geänderte Felder überschreibt der nächste Import nicht mehr.') : null,
    form, msg, el('div', { class: 'actions' }, buttons));

  const fail = (text, fields = [], texts = {}) => {
    for (const f of fields) {
      const l = form.querySelector(`[data-field="${CSS.escape(f)}"]`);
      if (l) { l.classList.add('bad'); l.querySelector('.fe').textContent = texts[f] || 'ungültig'; }
    }
    msg.textContent = text;
    msg.hidden = false;
  };
  /** Schickt die Anfrage mit gesperrten Schaltflächen und schließt den Dialog bei Erfolg. */
  const send = async (method, path, body, done, year, onError) => {
    for (const b of buttons) if (b) b.disabled = true;
    try {
      await api(method, path, body);
    } catch (e) {
      for (const b of buttons) if (b) b.disabled = false;
      onError(e);
      return;
    }
    dlg.close();
    flash(done);
    onSaved(year);
  };
  const save = () => {
    for (const l of form.querySelectorAll('[data-field]')) { l.classList.remove('bad'); l.querySelector('.fe').textContent = ''; }
    msg.hidden = true;
    // Ein halb ausgefülltes Datum liefert der Browser als leer. Ohne diese Prüfung ginge es still verloren.
    const partial = Object.keys(inputs).filter((k) => inputs[k].validity.badInput);
    if (partial.length) {
      fail('Bitte die markierten Felder prüfen.', partial, Object.fromEntries(partial.map((k) => [k, 'Datum unvollständig'])));
      return;
    }
    const now = Object.fromEntries(Object.entries(inputs).map(([k, i]) => [k, i.value.trim() || null]));
    now.classes = boxes.filter((b) => b.checked).map((b) => b.value);
    if (event) now.cancelled = cancelled.checked;
    const body = event
      ? Object.fromEntries(Object.entries(now).filter(([k, v]) => (k === 'classes' ? v.join() !== before.join() : v !== event[k])))
      : now;
    if (!Object.keys(body).length) { dlg.close(); flash('Keine Änderungen.'); return; }
    // Beim Anlegen verlangt der Server mindestens eine Altersklasse. Beim Bearbeiten darf sie nicht wieder verschwinden.
    const empty = ['title', 'start_date', 'end_date', 'classes'].filter((k) => k in body && (body[k] === null || body[k].length === 0));
    if (empty.length) {
      fail('Bitte die markierten Felder ausfüllen.', empty, Object.fromEntries(empty.map((k) => [k, 'fehlt'])));
      return;
    }
    if (now.end_date < now.start_date) { fail(END_BEFORE_START, ['end_date'], { end_date: END_BEFORE_START }); return; }
    send(event ? 'PUT' : 'POST', '/api/calendar/events' + (event ? '/' + event.id : ''), body, event ? 'Gespeichert.' : 'Turnier angelegt.', Number(now.start_date.slice(0, 4)), (e) => {
      const fields = (e.body && e.body.error === 'invalid' && e.body.fields) || [];
      const url = 'Bitte mit https:// oder http:// beginnen.';
      const day = 'ungültig, Jahr vierstellig eingeben';
      fail(fields.length ? 'Bitte die markierten Felder prüfen.' : errorText(e), fields,
        { tournament_url: url, announcement_url: url, start_date: day, end_date: day, entry_deadline: day });
    });
  };
  const remove = () => {
    if (!window.confirm(`„${event.title}“ endgültig löschen?`)) return;
    send('DELETE', '/api/calendar/events/' + event.id, undefined, 'Turnier gelöscht.', null, (e) => fail(
      e.body && e.body.error === 'not_deletable'
        ? 'Dieses Turnier hat Vormerkungen oder eine Abrechnung und lässt sich nicht löschen. Bitte auf „abgesagt“ setzen.'
        : errorText(e)));
  };
  dlg.addEventListener('close', () => dlg.remove());
  document.body.append(dlg);
  dlg.showModal();
}
