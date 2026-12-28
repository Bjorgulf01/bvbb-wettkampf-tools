// Turnierplan, Ansicht „Plan für Eltern“ (Plan Turnierplanung, S9): ein Blatt zum Drucken oder Speichern als PDF.
// Allgemein: Turniere mit Priorität 1 oder 2, ohne Namen. Persönlich: ein Athlet mit seinen Vormerkungen.
// Auf dem Blatt stehen nie Namen anderer Athleten, nie Prioritäten und keine abgesagten Turniere.
import { api, errorText, ApiError } from './api.js';
import { el, clear, flash, formatDate } from './dom.js';
import { formatTerm } from './money.js';
import { showError } from './planning.js';
import { akGroup, effective, fetchEvents, fullName, pickAk, planChoice } from './planning-list.js';
import { san } from './print.js';

const NOTICE = 'Vorläufige Planung, Änderungen möglich. Verbindlich ist die Einladung in Spond.';

/** Gerade einen anderen Athleten gewählt: Die Seite baut sich neu auf, die Auswahl behält den Fokus. */
let keepFocus = false;

export async function renderPlanPrint(box, sess, playerId) {
  const canNames = sess.can('calendar.nominations');
  let run = 0; // nur die letzte Anfrage zählt
  let data = null;
  let athletes = [];
  const pageTitle = document.title;
  await load(planChoice.year);

  async function load(year) {
    const mine = ++run;
    try {
      const events = await fetchEvents(year);
      const res = canNames ? await api('GET', '/api/calendar/athletes?year=' + events.year) : { athletes: [] };
      if (mine !== run || !box.isConnected) return; // inzwischen auf einer anderen Seite
      data = events;
      athletes = res.athletes;
    } catch (e) {
      if (mine !== run || !box.isConnected || (e instanceof ApiError && e.status === 401)) return;
      if (!data) { showError(box, e); return; }
      flash(errorText(e), 'err'); // die letzte Anzeige bleibt stehen
      draw();
      return;
    }
    planChoice.year = data.year;
    draw();
  }

  function draw() {
    const focused = keepFocus ? 'who' : box.contains(document.activeElement) ? document.activeElement.dataset.key : null;
    keepFocus = false;
    const { aks } = planChoice;
    const athlete = athletes.find((a) => a.player_id === playerId);
    const missing = playerId !== null && !athlete;
    const years = data.years.length ? data.years : [data.year];
    const yearSelect = el('select', { dataset: { key: 'year' }, onchange: () => load(Number(yearSelect.value)) },
      years.map((y) => el('option', { value: String(y), selected: y === data.year }, String(y))));
    const who = el('select', { dataset: { key: 'who' }, onchange: () => { keepFocus = true; location.hash = '#/planung/druck' + (who.value ? '/' + who.value : ''); } },
      el('option', { value: '', selected: !athlete }, 'Allgemeiner Plan ohne Namen'),
      [...athletes].sort((a, b) => fullName(a).localeCompare(fullName(b), 'de')).map((a) => el('option', { value: String(a.player_id), selected: a === athlete }, `${fullName(a)}${a.ak ? ', ' + a.ak : ''}`)));
    clear(box).append(
      el('div', { class: 'toolbar noprint' }, el('label', {}, 'Jahr', yearSelect), canNames ? el('label', {}, 'Plan für', who) : null,
        missing ? null : el('button', { type: 'button', class: 'p', onclick: () => window.print() }, 'Drucken / Als PDF speichern')),
      playerId === null ? el('div', { class: 'cal-filters noprint' }, akGroup(aks, data.roster_counts, (ak) => { planChoice.aks = pickAk(aks, ak); draw(); })) : '',
      missing ? el('p', { class: 'msg err' }, 'Athlet nicht gefunden oder nicht mehr aktiv.') : sheet(athlete, aks));
    // Vorgeschlagener Dateiname beim Speichern als PDF. Beim Verlassen setzen Navigation und Abmelden ihren Titel.
    document.title = missing ? pageTitle : ['Turnierplan', data.year, ...(athlete ? [san(athlete.last_name), san(athlete.first_name)] : [])].join('_');
    if (focused) box.querySelector(`[data-key="${CSS.escape(focused)}"]`)?.focus();
  }

  /** Das Blatt. Stand und Hinweis stehen im Kopf der äußeren Tabelle, den der Druck auf jeder Seite wiederholt. */
  function sheet(athlete, aks) {
    // Altersklassen eines Turniers, die im allgemeinen Plan stehen: die mit Priorität 1 oder 2
    const planned = (e) => e.classes.map((c) => c.ak).filter((ak) => (!aks.length || aks.includes(ak)) && [1, 2].includes(effective(e, [ak])[0]));
    // Fehlt die Altersklasse noch, gehört das Turnier trotzdem in den Plan, solange nicht nach einer gefiltert ist
    const unclassed = (e) => !e.classes.length && !aks.length && [1, 2].includes(e.priority);
    const events = data.events.filter((e) => !e.cancelled && (athlete ? athlete.nominated.includes(e.id) : planned(e).length > 0 || unclassed(e)));
    const scope = athlete ? [`${athlete.first_name} ${athlete.last_name}`, athlete.ak].filter(Boolean).join(', ')
      : aks.length === 1 ? 'Altersklasse ' + aks[0] : aks.length ? 'Altersklassen ' + aks.join(', ') : 'Alle Altersklassen';
    const today = new Date();
    const stand = [today.getDate(), today.getMonth() + 1].map((n) => String(n).padStart(2, '0')).join('.') + '.' + today.getFullYear();
    const place = (e) => [e.place || 'Ort offen', e.country && e.country !== 'Deutschland' ? e.country : null].filter(Boolean).join(', ');
    const head = ['Termin', 'Turnier', 'Ort', ...(athlete ? [] : ['Altersklassen']), 'Meldeschluss'];
    return el('table', { class: 'print-paper cal-sheet' },
      el('thead', {}, el('tr', {}, el('td', {}, el('div', { class: 'cal-stand' }, el('b', {}, `Stand ${stand}`), ' · ', NOTICE)))),
      el('tbody', {}, el('tr', {}, el('td', { class: 'print-body' },
        el('h1', {}, 'Turnierplan ' + data.year),
        el('p', { class: 'org' }, scope),
        events.length ? el('table', {}, el('thead', {}, el('tr', {}, head.map((h) => el('th', {}, h)))),
          el('tbody', {}, events.map((e) => el('tr', {},
            el('td', { class: 'nowrap' }, formatTerm(e.start_date, e.end_date)),
            el('td', { class: 'cal-title' }, e.title),
            el('td', { dataset: { label: 'Ort' } }, place(e)),
            athlete ? null : el('td', { dataset: { label: 'Altersklassen' } }, planned(e).join(', ') || 'offen'),
            el('td', { dataset: { label: 'Meldeschluss' } }, e.entry_deadline ? formatDate(e.entry_deadline) : 'offen')))))
          : el('p', {}, athlete ? 'Noch für kein Turnier vorgemerkt.' : 'Noch kein Turnier ausgewählt.'),
        el('footer', { class: 'print-foot' }, 'Badminton-Verband Berlin-Brandenburg e.V.')))));
  }
}
