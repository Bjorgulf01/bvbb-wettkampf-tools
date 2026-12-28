// Turnierplan, Ansicht „Athleten“ (Plan Turnierplanung, Task 10): Wer noch nirgends vorgemerkt ist, steht oben.
// Reihenfolge, Altersklassen und passende Turniere (Priorität 1 oder 2) kommen vom Server.
import { api, errorText, ApiError } from './api.js';
import { el, clear, flash } from './dom.js';
import { formatTerm } from './money.js';
import { showError } from './planning.js';
import { PRIORITIES, akGroup, effective, fetchEvents, fullName, pickAk, planChoice } from './planning-list.js';

export async function renderPlanAthletes(box, sess) {
  const showPriority = sess.can('calendar.priority');
  let run = 0; // nur die letzte Anfrage zählt
  let data = null;
  let athletes = [];
  const yearSelect = el('select', { onchange: () => load(Number(yearSelect.value)) });
  const count = el('span', { class: 'count', 'aria-live': 'polite' });
  const filters = el('div', { class: 'cal-filters' });
  const search = el('input', { type: 'search', placeholder: 'Name', oninput: () => draw() });
  const list = el('div', { class: 'cal-list' });
  const page = el('div', {},
    el('div', { class: 'toolbar' }, el('label', {}, 'Jahr', yearSelect), count), filters,
    el('div', { class: 'toolbar' }, el('label', {}, 'Name', search),
      showPriority ? el('small', {}, 'Farbfelder: passende Turniere mit Priorität 1 oder 2') : null),
    list);
  await load(planChoice.year);

  async function load(year) {
    const mine = ++run;
    try {
      const events = await fetchEvents(year);
      const res = await api('GET', '/api/calendar/athletes?year=' + events.year);
      if (mine !== run || !box.isConnected) return; // überholt oder inzwischen auf einer anderen Seite
      data = events;
      athletes = res.athletes;
    } catch (e) {
      if (mine !== run || !box.isConnected || (e instanceof ApiError && e.status === 401)) return;
      if (!data) { showError(box, e); return; }
      yearSelect.value = String(data.year); // die letzte Anzeige bleibt stehen
      flash(errorText(e), 'err');
      return;
    }
    planChoice.year = data.year;
    if (!page.isConnected) clear(box).append(page);
    const years = data.years.length ? data.years : [data.year];
    clear(yearSelect).append(...years.map((y) => el('option', { value: String(y), selected: y === data.year }, String(y))));
    draw();
  }

  function draw() {
    const focused = filters.contains(document.activeElement) ? document.activeElement.dataset.key : null;
    const { aks } = planChoice;
    const events = new Map(data.events.map((e) => [e.id, e]));
    const q = search.value.trim().toLowerCase();
    const open = (a) => a.nominated.every((id) => !events.has(id) || events.get(id).cancelled);
    const shown = athletes.filter((a) => (!aks.length || aks.includes(a.ak)) && `${fullName(a)} ${a.first_name} ${a.last_name}`.toLowerCase().includes(q));
    count.textContent = `${shown.length === 1 ? '1 Kaderathlet' : shown.length + ' Kaderathleten'}, ${shown.filter(open).length} noch für kein Turnier vorgemerkt`;
    clear(filters).append(akGroup(aks, data.roster_counts, (ak) => { planChoice.aks = pickAk(aks, ak); draw(); }));
    if (focused) filters.querySelector(`[data-key="${CSS.escape(focused)}"]`)?.focus();
    clear(list).append(...shown.map((a) => row(a, events)));
    if (!shown.length) list.append(el('p', {}, 'Kein Athlet passt zu dieser Auswahl.'));
  }

  function row(a, events) {
    const matching = a.matching.map((id) => events.get(id)).filter(Boolean);
    const nominated = a.nominated.map((id) => events.get(id)).filter(Boolean);
    const priority = (e) => effective(e, [a.ak])[0];
    const label = (e) => `${formatTerm(e.start_date, e.end_date)} ${e.title}`;
    const facts = [a.ak || 'Jahrgang fehlt', a.birth_year, a.roster_status, a.club_short].filter(Boolean).join(', ');
    return el('article', { class: 'cal-athlete' },
      el('div', {}, el('h3', {}, fullName(a)), el('div', {}, facts),
        a.up_class ? el('div', {}, `letztes Jahr ${a.ak}, kann ${a.up_class} spielen`) : null),
      el('div', {},
        !showPriority ? null : !matching.length ? el('div', { class: 'cal-alert' }, 'kein passendes Turnier') : el('details', {},
          el('summary', {}, matching.map((e) => [el('i', { class: 'cal-mark p' + priority(e) }), ' ']),
            matching.length === 1 ? '1 passendes Turnier' : `${matching.length} passende Turniere`),
          el('ul', {}, matching.map((e) => el('li', {}, `${label(e)}, ${PRIORITIES[priority(e)]}`)))),
        el('div', {}, nominated.length ? 'Vorgemerkt: ' + nominated.map((e) => label(e) + (e.cancelled ? ' (abgesagt)' : '')).join('; ') : 'Noch nicht vorgemerkt')),
      showPriority ? el('a', { href: '#/planung/druck/' + a.player_id, 'aria-label': 'Plan für Eltern: ' + fullName(a) }, 'Plan für Eltern') : null);
  }
}
