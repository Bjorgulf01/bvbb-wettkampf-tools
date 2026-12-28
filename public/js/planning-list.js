// Turnierplan, Ansicht „Turniere“ (Plan Turnierplanung, Task 8): Jahresleiste, Filter, Prioritäten und Vormerken.
// Zahlen, Überschneidungen und Altersklassen rechnet der Server. Nach jedem Speichern wird die Liste neu geladen,
// weil sich Überschneidungen anderer Turniere mit ändern. Prioritäten fehlen in den Daten ohne calendar.priority.
import { api, errorText, query, ApiError } from './api.js';
import { el, clear, flash, formatDate, formatDateTime } from './dom.js';
import { inviteText } from './invite.js';
import { formatTerm } from './money.js';
import { CLASSES, defaultYear, eventDialog, showError } from './planning.js';
import { tournamentDialog } from './tournaments.js';

export const PRIORITIES = ['offen', 'sehr interessant', 'interessant', 'möglich für einzelne', 'uninteressant', 'ausgeblendet'];
const ORGANIZERS = { DBV: 'DBV', GRN: 'Gruppe Nord', GRW: 'Gruppe West', GRM: 'Gruppe Mitte', GRSO: 'Gruppe Süd-Ost' };
const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
const SORTS = { date: 'Termin', deadline: 'Meldeschluss', fit: 'Zahl der Athleten' };
const DEADLINE_DAYS = 21;
const MAX_FOUND = 8;
const TOAST_MS = 10000;
const DAY = 864e5;

/** 0 steht für offen. Zu Beginn alles außer 5, damit man das ganze Jahr überblickt. */
const freshFilter = () => ({ aks: [], prios: [0, 1, 2, 3, 4], orgs: [], q: '', sort: 'date' });

const STORE = 'bvbb.turnierplan.filter';

/** Gemerkte Filter. Der Browser kann den Speicher sperren oder dort etwas Unbrauchbares haben. */
function loadFilter() {
  const f = freshFilter();
  try {
    const s = JSON.parse(localStorage.getItem(STORE)) || {};
    if (Array.isArray(s.aks)) f.aks = CLASSES.filter((ak) => s.aks.includes(ak));
    if (Array.isArray(s.prios)) f.prios = PRIORITIES.map((_, i) => i).filter((i) => s.prios.includes(i));
    if (Array.isArray(s.orgs)) f.orgs = s.orgs.filter((o) => typeof o === 'string');
    if (typeof s.q === 'string') f.q = s.q;
    if (Object.hasOwn(SORTS, s.sort)) f.sort = s.sort;
  } catch { /* ohne Speicher gilt die Voreinstellung */ }
  return f;
}

function saveFilter(f) {
  try { localStorage.setItem(STORE, JSON.stringify(f)); } catch { /* dann merkt sich der Browser nichts */ }
}

/** Jahr und Filter bleiben beim Wechsel der Unterpunkte erhalten. run: nur die letzte Anfrage zählt. */
const state = { year: null, run: 0, filter: null };

/** Gewähltes Jahr und Altersklassen, gemeinsam für die drei Ansichten des Turnierplans. */
export const planChoice = {
  get year() { return state.year; },
  set year(year) { state.year = year; },
  get aks() { return (state.filter ??= loadFilter()).aks; },
  set aks(aks) { (state.filter ??= loadFilter()).aks = aks; saveFilter(state.filter); },
};

/** Turniere des Jahres; ohne Jahr oder ohne Turniere darin die des voreingestellten. */
export async function fetchEvents(year, aks = []) {
  const get = (y) => api('GET', '/api/calendar/events' + query({ year: y, ak: aks.join(',') }));
  let data = year ? await get(year) : null;
  if (!data || !data.years.includes(year)) {
    year = defaultYear((data || await api('GET', '/api/calendar/events')).years);
    data = await get(year);
  }
  return { ...data, year };
}

/** Auswahl der Altersklassen mit der Zahl der aktiven Athleten im Kader. onPick bekommt die AK oder null für „Alle“. */
export function akGroup(aks, rosterCounts, onPick) {
  const chip = (ak, pressed, ...text) => el('button', { type: 'button', class: 'chip', 'aria-pressed': String(pressed), dataset: { key: 'ak-' + (ak || 'all') }, onclick: () => onPick(ak) }, ...text);
  return el('div', { class: 'chips', role: 'group', 'aria-label': 'Altersklasse' }, el('span', { class: 'chips-label' }, 'Altersklasse'),
    chip(null, !aks.length, 'Alle'),
    CLASSES.map((ak) => chip(ak, aks.includes(ak), ak, ' ', el('small', { title: `${rosterCounts[ak]} aktive Athleten im Kader` }, String(rosterCounts[ak])))));
}

/** Neue Auswahl nach einem Klick auf eine AK, null hebt sie auf. */
export const pickAk = (aks, ak) => (ak ? toggle(aks, ak) : []);

const toggle = (values, v) => (values.includes(v) ? values.filter((x) => x !== v) : [...values, v]);

/** Kalendertag als Zahl, unabhängig von Uhrzeit und Sommerzeit. */
const dayNumber = (iso) => Date.UTC(Number(iso.slice(0, 4)), Number(iso.slice(5, 7)) - 1, Number(iso.slice(8, 10))) / DAY;

/** Text zum Meldeschluss; soon hebt ihn in den letzten 21 Tagen hervor. */
export function deadlineText(iso, today = new Date()) {
  if (!iso) return { text: 'Meldeschluss offen', soon: false };
  const days = dayNumber(iso) - Date.UTC(today.getFullYear(), today.getMonth(), today.getDate()) / DAY;
  const text = 'Meldeschluss ' + formatDate(iso);
  if (days < 0) return { text: text + ' (vorbei)', soon: false };
  if (days > DEADLINE_DAYS) return { text, soon: false };
  return { text: `${text}, ${days === 0 ? 'heute' : days === 1 ? 'morgen' : `noch ${days} Tage`}`, soon: true };
}

/** Wirksame Prioritäten (0 = offen) der gefilterten Altersklassen, ohne Altersklasse die des Turniers. */
export function effective(e, aks) {
  const classes = aks.length ? e.classes.filter((c) => aks.includes(c.ak)) : e.classes;
  return classes.length ? classes.map((c) => c.priority ?? e.priority ?? 0) : [e.priority ?? 0];
}

/** Farbe eines Turniers: die beste vergebene Priorität, sonst offen. */
const bestPriority = (e, aks) => Math.min(...effective(e, aks).map((p) => p || 9)) % 9;

export const fullName = (a) => `${a.last_name}, ${a.first_name}`;

export async function renderPlanList(box, sess) {
  const can = {
    edit: sess.can('calendar.import', 'write'),
    priority: sess.can('calendar.priority'),
    rate: sess.can('calendar.priority', 'write'),
    athletes: sess.can('calendar.nominations'),
    nominate: sess.can('calendar.nominations', 'write'),
    handover: sess.can('tournaments', 'write') || sess.can('tournaments.all', 'write'),
  };
  const filter = state.filter ??= loadFilter();
  // Verlangte Auswahl. Angezeigt wird sie erst, wenn der Server geantwortet hat (shownYear, filter.aks).
  let wanted = { year: state.year, aks: filter.aks };
  let shownYear = null;
  let years = [];
  let events = [];
  let rosterCounts = {};
  let open = null; // aufgeklapptes Turnier
  let athletes = null; // seine Athleten, null solange sie laden
  let search = ''; // Suche nach einer Ausnahme
  let invite = null; // Einladungstext des aufgeklappten Turniers, null solange er zu ist. Wird nicht gespeichert.
  let saving = Promise.resolve();
  let handingOver = false;
  let waiting = 0;
  let errors = []; // Fehler beim Speichern, bis zur nächsten Anzeige
  const rated = new Map(); // seit der letzten Anzeige bewertet: Schlüssel zu { id, path, before }
  let focusNext = null; // Turnier, das nach dem Neuladen den Fokus bekommt
  let toastTimer = null;

  const yearSelect = el('select', { dataset: { key: 'year' }, onchange: () => { wanted.year = Number(yearSelect.value); load(); } });
  const count = el('span', { class: 'count', 'aria-live': 'polite' });
  const chips = el('div', { class: 'cal-filters' });
  const searchField = el('input', { type: 'search', value: filter.q, placeholder: 'Turnier oder Ort',
    oninput: () => { filter.q = searchField.value; draw(); } });
  const sortSelect = el('select', { onchange: () => { filter.sort = sortSelect.value; draw(); } },
    Object.entries(SORTS).map(([key, text]) => el('option', { value: key, selected: key === filter.sort }, text)));
  const yearBar = el('div', { class: 'cal-year', 'aria-hidden': 'true' });
  const list = el('div', { class: 'cal-list' });
  const toast = el('div', { class: 'cal-toast', role: 'status', hidden: true });
  const page = el('div', {},
    el('div', { class: 'toolbar' }, el('label', {}, 'Jahr', yearSelect), count,
      can.edit ? el('button', { type: 'button', onclick: () => eventDialog(null, saved) }, 'Turnier von Hand anlegen') : null),
    yearBar, chips,
    el('div', { class: 'toolbar' }, el('label', {}, 'Suche', searchField), el('label', {}, 'Sortierung', sortSelect)),
    list, toast);

  await load();

  /** Nach dem Dialog das Jahr des Turniers zeigen, sonst wäre ein neues Turnier womöglich nicht zu sehen. */
  function saved(year) {
    if (year) wanted.year = year;
    return load();
  }

  /**
   * Lädt die verlangte Auswahl und das aufgeklappte Turnier. Verworfen wird die Antwort, wenn inzwischen etwas anderes
   * gewählt wurde oder noch gespeichert wird (dann lädt das letzte Speichern neu).
   */
  async function load() {
    const run = ++state.run;
    const { aks } = wanted;
    let data;
    let id;
    let loaded;
    try {
      data = await fetchEvents(wanted.year, aks);
      id = data.events.some((e) => e.id === open) ? open : null;
      loaded = id && can.athletes ? await api('GET', `/api/calendar/events/${id}/athletes`) : null;
    } catch (e) {
      if (run === state.run && waiting === 0 && box.isConnected) loadFailed(e);
      return;
    }
    if (run !== state.run || waiting > 0 || !box.isConnected) return; // überholt oder inzwischen auf einer anderen Seite
    state.year = shownYear = data.year;
    filter.aks = aks;
    wanted = { year: shownYear, aks };
    ({ years, events, roster_counts: rosterCounts } = data);
    if (open === id) athletes = loaded;
    else if (!events.some((e) => e.id === open)) { open = null; athletes = null; invite = null; } // sonst lädt toggleOpen gerade die Athleten
    if (!page.isConnected) clear(box).append(page);
    clear(yearSelect).append(...(years.length ? years : [shownYear]).map((y) => el('option', { value: String(y), selected: y === shownYear }, String(y))));
    draw();
    report();
  }

  /** Beim ersten Laden eine Fehlerseite. Danach bleibt die letzte Anzeige stehen, mit „Erneut laden“. */
  function loadFailed(e) {
    if (e instanceof ApiError && e.status === 401) return;
    if (!page.isConnected) {
      state.year = null; // beim nächsten Aufruf neu wählen, sonst hinge die Ansicht an diesem Jahr fest
      showError(box, e);
      return;
    }
    const missed = wanted;
    wanted = { year: shownYear, aks: filter.aks };
    yearSelect.value = String(shownYear);
    const text = [...errors, 'Die Anzeige ist vielleicht nicht aktuell.', errorText(e)].join(' ');
    errors = [];
    showToast(text, () => { wanted = missed; load(); }, 'Erneut laden');
  }

  /** Speichert nacheinander und lädt neu, wenn nichts mehr wartet. So entspricht die Anzeige auch nach einem Fehler dem Server. */
  function save(method, path, body) {
    waiting++;
    saving = saving.then(async () => {
      try {
        await api(method, path, body);
      } catch (e) {
        if (!(e instanceof ApiError && e.status === 401)) {
          if (page.isConnected) errors.push(saveError(e));
          else flash(saveError(e), 'err'); // inzwischen auf einer anderen Seite
        }
      }
      if (--waiting === 0 && page.isConnected) await load();
    });
  }

  /** Nach dem Neuladen: Fehler nennen und Turniere, die durch das Bewerten verschwunden sind, zum Zurückholen anbieten. */
  function report() {
    const hidden = [...rated.values()].filter(({ id }) => events.some((e) => e.id === id && matches(e) && !isShown(e)));
    const titles = [...new Set(hidden.map(({ id }) => `„${events.find((e) => e.id === id).title}“`))];
    const texts = [...new Set(errors)];
    rated.clear();
    errors = [];
    if (titles.length) texts.push(titles.length === 1 ? `${titles[0]} ist jetzt ausgeblendet.` : `${titles.length} Turniere sind jetzt ausgeblendet: ${titles.join(', ')}.`);
    if (texts.length) {
      showToast(texts.join(' '), hidden.length ? () => {
        focusNext = hidden[0].id;
        for (const { path, before } of hidden) save('PUT', path, before);
      } : null, 'Rückgängig');
    }
  }

  function matches(e) {
    const q = filter.q.trim().toLowerCase();
    return (!filter.orgs.length || filter.orgs.includes(e.organizer)) && `${e.title} ${e.place || ''}`.toLowerCase().includes(q);
  }

  function isShown(e) {
    return matches(e) && (!can.priority || effective(e, filter.aks).some((p) => filter.prios.includes(p)));
  }

  function draw() {
    saveFilter(filter);
    const active = page.contains(document.activeElement) ? document.activeElement : null;
    const focused = active?.dataset.key;
    const place = [...list.querySelectorAll('.cal-event')].indexOf(active?.closest('.cal-event'));
    const shown = events.filter(isShown);
    if (filter.sort === 'deadline') shown.sort((a, b) => (a.entry_deadline || '9').localeCompare(b.entry_deadline || '9'));
    if (filter.sort === 'fit') shown.sort((a, b) => b.fit_own - a.fit_own || b.fit_up - a.fit_up);
    count.textContent = `${shown.length} von ${events.length === 1 ? '1 Turnier' : events.length + ' Turnieren'} im Jahr ${shownYear}`;
    drawFilters();
    drawYear(shown);
    drawList(shown);
    restoreFocus(focused, place);
  }

  /** Fokus wie vor dem Zeichnen. Ist das Turnier verschwunden, auf dem Turnier, das an seine Stelle gerückt ist. */
  function restoreFocus(key, place) {
    const cards = [...list.querySelectorAll('.cal-event')];
    const next = cards.find((c) => c.dataset.id === String(focusNext));
    focusNext = null;
    const target = next?.querySelector('h3')
      || (key ? page.querySelector(`[data-key="${CSS.escape(key)}"]`) : null)
      || (place >= 0 ? cards[Math.min(place, cards.length - 1)]?.querySelector('h3') : null);
    target?.focus({ preventScroll: true });
  }

  function drawFilters() {
    const chip = (key, pressed, onclick, ...text) => el('button', { type: 'button', class: 'chip', 'aria-pressed': String(pressed), dataset: { key }, onclick }, ...text);
    const group = (name, ...children) => el('div', { class: 'chips', role: 'group', 'aria-label': name }, el('span', { class: 'chips-label' }, name), ...children);
    const matching = events.filter(matches);
    // Gemerkte Veranstalter bleiben sichtbar, auch wenn sie in diesem Jahr nicht vorkommen, sonst ließe sich der Filter nicht lösen.
    const orgs = [...new Set([...Object.keys(ORGANIZERS).filter((o) => events.some((e) => e.organizer === o)), ...events.map((e) => e.organizer), ...filter.orgs])];
    clear(chips).append(
      akGroup(filter.aks, rosterCounts, (ak) => { wanted.aks = pickAk(wanted.aks, ak); load(); }),
      can.priority ? group('Priorität', PRIORITIES.map((text, i) => chip('prio-' + i, filter.prios.includes(i),
        () => { filter.prios = toggle(filter.prios, i); draw(); }, el('i', { class: 'cal-mark p' + i }), i ? `${i} ${text}` : text, ' ',
        el('small', {}, String(matching.filter((e) => effective(e, filter.aks).includes(i)).length))))) : '',
      group('Veranstalter', chip('org-all', !filter.orgs.length, () => { filter.orgs = []; draw(); }, 'Alle'),
        orgs.map((o) => el('label', { class: 'chip' }, el('input', { type: 'checkbox', checked: filter.orgs.includes(o), dataset: { key: 'org-' + o },
          onchange: () => { filter.orgs = toggle(filter.orgs, o); draw(); } }), ORGANIZERS[o] || o, ' ',
        el('small', {}, String(events.filter((e) => e.organizer === o).length))))));
  }

  /** Ein Kästchen je Turnier in der Woche seines Beginns. Verborgen für Vorleseprogramme, die Liste enthält dasselbe. */
  function drawYear(shown) {
    const first = Date.UTC(shownYear, 0, 1) / DAY;
    const week = (day) => Math.floor((day - first) / 7);
    const weeks = Array.from({ length: 53 }, () => el('div', { class: 'cal-week' }));
    for (const e of [...shown].sort((a, b) => a.start_date.localeCompare(b.start_date))) {
      weeks[week(dayNumber(e.start_date))].append(el('i', { class: 'cal-mark p' + (can.priority ? bestPriority(e, filter.aks) : 0),
        title: `${formatTerm(e.start_date, e.end_date)} ${e.title}`, onclick: () => jump(e.id) }));
    }
    const months = MONTHS.map((m, i) => {
      const label = el('span', { class: 'cal-month' }, m.slice(0, 3));
      label.style.gridColumnStart = String(week(Date.UTC(shownYear, i, 1) / DAY) + 1); // über das Skript erlaubt, als Attribut sperrt es die CSP
      return label;
    });
    clear(yearBar).append(...months, ...weeks);
  }

  function jump(id) {
    const card = list.querySelector(`[data-id="${id}"]`);
    card.scrollIntoView({ block: 'start' });
    card.querySelector('h3').focus({ preventScroll: true });
  }

  function drawList(shown) {
    clear(list);
    let month = null;
    for (const e of shown) {
      const m = Number(e.start_date.slice(5, 7)) - 1;
      if (filter.sort === 'date' && m !== month) {
        month = m;
        list.append(el('h2', {}, MONTHS[m]));
      }
      list.append(eventCard(e));
    }
    if (!shown.length) {
      list.append(el('p', {}, events.length || filter.aks.length ? 'Kein Turnier passt zu dieser Auswahl. ' : 'Keine Turniere. ',
        events.length || filter.aks.length ? el('button', { type: 'button', onclick: () => {
          Object.assign(filter, freshFilter(), { aks: filter.aks });
          wanted.aks = [];
          searchField.value = '';
          sortSelect.value = filter.sort;
          load();
        } }, 'Filter zurücksetzen') : null));
    }
  }

  function eventCard(e) {
    const isOpen = e.id === open;
    const deadline = deadlineText(e.entry_deadline);
    const place = [e.place || 'Ort offen', e.country && e.country !== 'Deutschland' ? e.country : null].filter(Boolean).join(', ');
    const deviations = e.classes.filter((c) => c.priority);
    // Ein Turnier aus dem Nachbarjahr steht nicht in der Liste.
    const clashes = (e.clashes || []).map((id) => events.find((x) => x.id === id)?.title || 'ein Turnier im Nachbarjahr');
    const fit = el('span', { class: 'cal-fit' }, el('b', {}, String(e.fit_own)), e.fit_up ? ` +${e.fit_up}` : null);
    const action = isOpen ? 'schließen' : can.nominate ? 'vormerken' : 'Athleten';
    const fitTitle = `${e.fit_own} aktive Athleten mit passender AK` + (e.fit_up ? `, dazu ${e.fit_up} im letzten Jahr der AK darunter` : '');
    return el('article', { class: 'cal-event' + (e.cancelled ? ' cancelled' : ''), dataset: { id: String(e.id) } },
      el('div', { class: 'cal-term' }, formatTerm(e.start_date, e.end_date)),
      el('div', { class: 'cal-info' },
        el('h3', { tabindex: '-1' }, e.title),
        e.cancelled ? el('span', { class: 'cal-cancelled' }, 'abgesagt') : null,
        el('div', {}, `${place} · ${ORGANIZERS[e.organizer] || e.organizer} · ${e.classes.map((c) => c.ak).join(', ') || 'Altersklasse fehlt'}`),
        el('div', { class: deadline.soon ? 'cal-alert' : null }, deadline.text),
        deviations.length ? el('div', {}, 'abweichend: ' + deviations.map((c) => `${c.ak} Priorität ${c.priority}`).join(', ')) : null,
        e.nominated ? el('div', { class: 'cal-nominated' }, `${e.nominated} vorgemerkt`) : null,
        e.linked ? el('div', {}, 'In die Turnierabrechnung übernommen',
          e.tournament_id_visible ? [': ', el('a', { href: '#/turniere/' + e.tournament_id_visible }, 'Turnier öffnen')] : null) : null,
        clashes.length ? el('div', { class: 'cal-clash cal-alert' }, 'Überschneidung mit: ' + clashes.join('; ')) : null,
        can.edit ? el('button', { type: 'button', class: 'link', 'aria-label': 'Bearbeiten: ' + e.title, dataset: { key: 'edit-' + e.id }, onclick: () => eventDialog(e, saved) }, 'Bearbeiten') : null),
      can.athletes
        ? el('button', { type: 'button', class: 'cal-open-btn', 'aria-expanded': String(isOpen), title: fitTitle, 'aria-label': `${fit.textContent} ${action}: ${e.title}`, dataset: { key: 'open-' + e.id }, onclick: () => toggleOpen(e.id) },
          fit, el('small', {}, action))
        : el('div', { class: 'cal-open-btn', title: fitTitle }, fit, el('small', {}, 'passende AK')),
      can.priority ? priorityButtons(e) : null,
      isOpen ? details(e) : null);
  }

  function changedBy(e) {
    return e.priority_by_name ? `zuletzt geändert von ${e.priority_by_name} am ${formatDateTime(e.priority_at)}` : null;
  }

  function priorityButtons(e) {
    const by = changedBy(e);
    return el('div', { class: 'cal-prio', role: 'group', 'aria-label': 'Priorität für ' + e.title }, [1, 2, 3, 4, 5].map((i) => el('button', {
      type: 'button', class: 'p' + i, 'aria-pressed': String(e.priority === i), 'aria-label': `Priorität ${i}, ${PRIORITIES[i]}`,
      title: PRIORITIES[i] + (by ? ', ' + by : ''), disabled: !can.rate, dataset: { key: `prio-${e.id}-${i}` },
      onclick: () => setPriority(e, null, e.priority === i ? null : i), // zweiter Klick: wieder offen
    }, String(i))));
  }

  /** Setzt die Priorität des Turniers oder die Abweichung einer AK. */
  function setPriority(e, ak, priority) {
    const before = ak ? e.classes.find((c) => c.ak === ak).priority : e.priority;
    const body = (value) => (ak ? { ak, priority: value } : { priority: value });
    const path = `/api/calendar/events/${e.id}/priority`;
    const key = path + (ak || '');
    if (!rated.has(key)) rated.set(key, { id: e.id, path, before: body(before) }); // bei mehreren Klicks zählt der angezeigte Stand
    hideToast();
    save('PUT', path, body(priority));
  }

  function hideToast() {
    clearTimeout(toastTimer);
    toast.hidden = true;
  }

  /** Meldung am unteren Rand: Die Liste ist lang, oben auf der Seite sähe man sie nicht. */
  function showToast(text, action = null, label = '') {
    clear(toast).append(el('span', {}, text),
      action ? el('button', { type: 'button', onclick: () => { hideToast(); action(); } }, label) : '');
    toast.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(hideToast, TOAST_MS);
  }

  async function toggleOpen(id) {
    open = open === id ? null : id;
    athletes = null;
    search = '';
    invite = null;
    draw();
    if (open === null) return;
    try {
      const loaded = await api('GET', `/api/calendar/events/${id}/athletes`);
      if (open !== id) return;
      athletes = loaded;
    } catch (e) {
      if (open !== id || (e instanceof ApiError && e.status === 401)) return;
      open = null;
      showToast(errorText(e));
    }
    draw();
  }

  /** Aufgeklapptes Turnier: Athleten je AK, Ausnahmen, Abweichungen der Priorität und Links. */
  function details(e) {
    if (!athletes) return el('div', { class: 'cal-details' }, 'Athleten werden geladen …');
    const by = changedBy(e);
    const groups = e.classes.map((c) => {
      const own = athletes.own.filter((a) => a.ak === c.ak);
      return el('section', {}, el('div', { class: 'cal-group' },
        el('h4', {}, `${c.ak}: ${own.length} (${own.filter((a) => a.gender === 'w').length} w, ${own.filter((a) => a.gender === 'm').length} m)`),
        can.rate && (e.classes.length > 1 || c.priority) ? el('select', {
          'aria-label': 'Priorität nur für ' + c.ak, dataset: { key: `dev-${e.id}-${c.ak}` },
          onchange: (ev) => setPriority(e, c.ak, Number(ev.target.value) || null),
        }, el('option', { value: '' }, 'Priorität wie Turnier'),
        [1, 2, 3, 4, 5].map((i) => el('option', { value: String(i), selected: c.priority === i }, `nur ${c.ak}: ${i} ${PRIORITIES[i]}`))) : null),
      athleteList(e, own));
    });
    const link = (url, text) => (url ? el('a', { href: url, target: '_blank', rel: 'noopener noreferrer' }, text) : null);
    return el('div', { class: 'cal-details' },
      e.linked ? el('p', {}, 'Das Turnier ist in die Turnierabrechnung übernommen. Die Vormerkungen sind gesperrt.') : null,
      filter.aks.length ? el('p', { class: 'hint' }, `Hier stehen alle Altersklassen des Turniers. Die Zahl oben zählt nur ${filter.aks.join(', ')}.`) : null,
      groups,
      athletes.up.length ? el('section', {}, el('h4', {}, `Letztes Jahr ihrer AK, können höher spielen: ${athletes.up.length}`), athleteList(e, athletes.up)) : null,
      el('section', {}, el('h4', {}, `Ausnahmen: ${athletes.exceptions.length}`), athleteList(e, athletes.exceptions),
        can.nominate && !e.linked ? exceptionSearch(e) : null),
      el('p', { class: 'cal-links' }, link(e.tournament_url, 'Turnierseite') || 'Noch kein Link zur Turnierseite', e.announcement_url ? ' · ' : null, link(e.announcement_url, 'Ausschreibung')),
      by ? el('p', { class: 'hint' }, 'Priorität ' + by) : null,
      el('div', { class: 'cal-next' },
        can.handover && !e.linked ? el('button', { type: 'button', dataset: { key: 'handover' }, onclick: () => handover(e) }, 'In Turnierabrechnung übernehmen') : null,
        can.nominate && !e.cancelled ? el('button', { type: 'button', 'aria-expanded': String(invite !== null), dataset: { key: 'invite' },
          onclick: () => { invite = invite === null ? inviteText(e, new Date()) : null; draw(); } }, 'Einladungstext für Spond') : null,
        sess.can('calendar.school_letters') && e.nominated > 0 && !e.cancelled ? el('button', { type: 'button', dataset: { key: 'letters' },
          onclick: async () => { await saving; if (page.isConnected) location.hash = '#/planung/schulbefreiung/' + e.id; } }, 'Schulbefreiungen') : null),
      invite !== null && !e.cancelled ? inviteBox(e) : null);
  }

  /** Text zum Bearbeiten und Kopieren. Die Namen stehen getrennt darunter, nie im Text. */
  function inviteBox(e) {
    const names = [...athletes.own, ...athletes.up, ...athletes.exceptions].filter((a) => a.nominated).map(fullName);
    const area = el('textarea', { rows: '16', value: invite, 'aria-label': 'Einladungstext', dataset: { key: 'invite-text' }, oninput: () => { invite = area.value; } });
    const list = el('div', { class: 'cal-names' }, names.map((n) => el('div', {}, n)));
    return el('section', { class: 'cal-invite' }, area,
      el('div', { class: 'cal-next' },
        el('button', { type: 'button', onclick: () => copy(area.value, 'Text', () => { area.focus(); area.select(); }) }, 'Text kopieren'),
        el('button', { type: 'button', dataset: { key: 'invite-new' }, onclick: () => { invite = inviteText(e, new Date()); draw(); } }, 'Neu erzeugen')),
      names.length ? [el('p', {}, 'Einladen (die Namen stehen nicht im Text):'), list,
        el('button', { type: 'button', onclick: () => copy(names.join('\n'), 'Namen', () => getSelection().selectAllChildren(list)) }, 'Namen kopieren')]
        : el('p', {}, 'Noch niemand vorgemerkt.'));
  }

  /** Ohne HTTPS oder Erlaubnis gibt es keine Zwischenablage, dann ist der Inhalt markiert. */
  async function copy(text, what, select) {
    try {
      await navigator.clipboard.writeText(text);
      showToast(what + ' kopiert.');
    } catch {
      select();
      showToast(what + ' markiert. Bitte mit Strg+C oder ⌘C kopieren.');
    }
  }

  /** Fragt Eigenanteil und Konto ab und legt das Turnier der Abrechnung an. */
  async function handover({ id }) {
    if (handingOver) return; // ein Doppelklick öffnet nur einen Dialog
    handingOver = true;
    let options;
    try {
      await saving; // erst laufende Vormerkungen speichern, der Dialog nennt ihre Zahl
      ({ options } = await api('GET', '/api/tournaments'));
    } catch (err) {
      if (!(err instanceof ApiError && err.status === 401)) showToast(errorText(err));
      return;
    } finally {
      handingOver = false;
    }
    const e = events.find((x) => x.id === id);
    if (!page.isConnected || !e || e.linked) return;
    const reload = () => { if (page.isConnected) load(); };
    tournamentDialog({
      accounts: options.accounts, title: 'In Turnierabrechnung übernehmen', button: 'Übernehmen', path: `/api/calendar/events/${e.id}/tournament`,
      intro: `Vorgemerkte Athleten: ${e.nominated}. Danach sind die Vormerkungen im Turnierplan gesperrt, geändert wird im Turnier der Abrechnung.`,
      values: { title: e.title, place: e.place, start_date: e.start_date, end_date: e.end_date },
      onCreated: (res) => {
        reload();
        handoverDone(res, () => list.querySelector(`[data-id="${id}"] h3`)?.focus());
      },
      onError: (err) => { if (err.body?.error === 'linked') reload(); }, // jemand war schneller, der Plan zeigt es dann
    });
  }

  const describe = (a) => [a.ak || 'Jahrgang fehlt', a.ak ? a.birth_year : null, a.roster_status, a.club_short].filter(Boolean).join(', ');

  function athleteList(e, players) {
    return players.length ? el('ul', {}, players.map((a) => el('li', {}, el('label', {},
      el('input', { type: 'checkbox', checked: a.nominated, disabled: !can.nominate || e.linked, dataset: { key: `nom-${e.id}-${a.player_id}` },
        onchange: (ev) => nominate(e, a, ev.target.checked) }),
      el('span', {}, el('b', {}, fullName(a)), ' ', el('small', {}, describe(a)),
        a.other_events.length ? el('span', { class: 'cal-alert' }, 'Zeitgleich vorgemerkt: ' + a.other_events.map((o) => o.title).join('; ')) : null))))) : null;
  }

  function nominate(e, a, on) {
    save(on ? 'PUT' : 'DELETE', `/api/calendar/events/${e.id}/nominations/${a.player_id}`);
  }

  /** Jeder andere aktive Athlet lässt sich als Ausnahme vormerken, gesucht nach dem Namen. */
  function exceptionSearch(e) {
    const found = el('div', { class: 'cal-found' });
    const show = () => {
      const q = search.trim().toLowerCase();
      const hits = q ? athletes.others.filter((a) => `${fullName(a)} ${a.first_name} ${a.last_name}`.toLowerCase().includes(q)) : [];
      clear(found).append(
        ...hits.slice(0, MAX_FOUND).map((a) => el('button', { type: 'button', dataset: { key: 'exception' }, onclick: () => { search = ''; nominate(e, a, true); } }, `${fullName(a)} (${describe(a)})`)),
        hits.length > MAX_FOUND ? `und ${hits.length - MAX_FOUND} weitere` : q && !hits.length ? 'Kein anderer aktiver Athlet gefunden.' : '');
    };
    const input = el('input', { type: 'search', value: search, placeholder: 'Name', dataset: { key: 'exception' }, oninput: () => { search = input.value; show(); } });
    show();
    return el('div', { class: 'cal-exception' }, el('label', {}, 'Ausnahme hinzufügen', input), found);
  }
}

/** Ergebnis der Übergabe. Nicht übernommene Athleten müssen in der Abrechnung von Hand dazu. */
function handoverDone(res, onClose) {
  const dlg = el('dialog', {}, el('h2', {}, 'Turnier angelegt'),
    el('p', {}, res.added === 1 ? '1 Athlet übernommen.' : `${res.added} Athleten übernommen.`),
    res.skipped.length ? [
      el('p', {}, 'Nicht übernommen, weil kein Verein der Vereinsliste zugeordnet ist und es keinen Satz für Gäste gibt. Bitte im Turnier von Hand mit Eigenanteil hinzufügen:'),
      el('ul', {}, res.skipped.map((s) => el('li', {}, s.name))),
    ] : null,
    el('div', { class: 'actions' },
      el('button', { type: 'button', onclick: () => dlg.close() }, 'Schließen'),
      el('button', { type: 'button', class: 'p', onclick: () => { dlg.close(); location.hash = '#/turniere/' + res.tournament_id; } }, 'Turnier öffnen')));
  dlg.addEventListener('close', () => { dlg.remove(); onClose(); });
  document.body.append(dlg);
  dlg.showModal();
}

function saveError(e) {
  if (e instanceof ApiError && e.body.error === 'linked') return 'Das Turnier ist schon in die Turnierabrechnung übernommen. Die Vormerkungen sind gesperrt.';
  if (e instanceof ApiError && e.body.fields?.includes('player_id')) return 'Dieser Athlet ist nicht mehr aktiv.';
  return 'Nicht gespeichert. ' + errorText(e);
}
