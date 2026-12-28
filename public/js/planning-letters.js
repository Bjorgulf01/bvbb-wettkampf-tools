// Schulbefreiungen zu einem Turnier (Plan Schulbefreiungen, Task 2): Athleten und Tage wählen, dann ein Blatt je Athlet
// zum Drucken oder Speichern als PDF. Die Schule kommt erst mit „Schreiben erstellen“ vom Server. Gespeichert wird nichts.
import { api, errorText, ApiError } from './api.js';
import { el, clear } from './dom.js';
import { formatTerm } from './money.js';
import { showError } from './planning.js';
import { fetchEvents, fullName, planChoice } from './planning-list.js';
import { san } from './print.js';
import { letterText, schoolDays, shortDate } from './school-letter.js';

const BAD_DAYS = 'Bitte die Tage prüfen: höchstens 14 Tage vor dem Beginn oder nach dem Ende des Turniers, und „bis“ nicht vor „befreit von“.';

/** Das Turnier aus den Jahren des Kalenders, zuerst aus dem zuletzt gewählten. null, wenn es fehlt. */
async function findEvent(id) {
  const first = await fetchEvents(planChoice.year);
  for (const year of [first.year, ...first.years.filter((y) => y !== first.year)]) {
    const { events } = year === first.year ? first : await fetchEvents(year);
    const event = events.find((e) => e.id === id);
    if (event) return event;
  }
  return null;
}

export async function renderSchoolLetters(box, sess, eventId) {
  const pageTitle = document.title;
  const { hash } = location;
  const here = () => box.isConnected && location.hash === hash; // sonst inzwischen auf einer anderen Seite
  const back = el('div', { class: 'toolbar noprint' },
    el('button', { type: 'button', onclick: () => { location.hash = '#/planung/turniere'; } }, 'Zurück zum Turnierplan'));
  let event;
  let athletes = [];
  try {
    event = await findEvent(eventId);
    if (event && !event.cancelled) {
      const lists = await api('GET', `/api/calendar/events/${eventId}/athletes`);
      athletes = [...lists.own, ...lists.up, ...lists.exceptions].filter((a) => a.nominated);
    }
  } catch (e) {
    if (here()) showError(box, e);
    return;
  }
  if (!here()) return;
  const problem = !event ? 'Turnier nicht gefunden.' : event.cancelled ? 'Das Turnier ist abgesagt.' : athletes.length ? null : 'Für dieses Turnier ist noch niemand vorgemerkt.';
  if (problem) {
    clear(box).append(back, el('p', { class: 'msg err' }, problem));
    return;
  }

  let run = 0; // Jede Änderung im Formular macht eine laufende Anfrage ungültig
  const suggested = schoolDays(event.start_date, event.end_date);
  const output = el('div', { class: 'letters' });
  const message = el('p', { class: 'msg err', role: 'alert', hidden: true });
  const boxes = athletes.map((a) => el('input', { type: 'checkbox', value: String(a.player_id), checked: true }));
  const from = el('input', { type: 'date', value: suggested ? suggested.from : '' });
  const to = el('input', { type: 'date', value: suggested ? suggested.to : '' });
  const make = el('button', { type: 'button', class: 'p', onclick: create }, 'Schreiben erstellen');
  const form = el('section', { class: 'panel letter-form noprint', oninput: reset },
    el('h2', {}, 'Schulbefreiungen'),
    el('p', {}, el('b', {}, event.title), ` · ${formatTerm(event.start_date, event.end_date)}`),
    el('fieldset', {}, el('legend', {}, 'Vorgemerkte Athleten'), athletes.map((a, i) => el('label', {}, boxes[i], ' ', fullName(a)))),
    el('div', { class: 'letter-days' }, el('label', {}, 'befreit von', from), el('label', {}, 'bis', to)),
    suggested ? el('p', { class: 'hint' }, 'Vorgeschlagen sind die Turniertage von Montag bis Freitag. Einen Tag für die Anreise bitte ergänzen.')
      : el('p', { class: 'warn' }, 'Das Turnier liegt am Wochenende. Bitte den Tag der Anreise eintragen.'),
    message, make);
  clear(box).append(back, form, output);

  /** Nach jeder Änderung verschwinden die Blätter, damit nie ein veralteter Stand gedruckt wird. */
  function reset() {
    run += 1;
    clear(output);
    message.hidden = true;
    make.disabled = false;
    document.title = pageTitle;
  }

  function fail(text) {
    message.textContent = text;
    message.hidden = false;
  }

  async function create() {
    reset();
    const ids = boxes.filter((b) => b.checked).map((b) => Number(b.value));
    if (!ids.length) { fail('Bitte mindestens einen Athleten auswählen.'); return; }
    const days = [from.value, to.value];
    if (days.includes('')) { fail('Bitte beide Tage eintragen.'); return; }
    if (days[1] < days[0]) { fail(BAD_DAYS); return; }
    const mine = run;
    make.disabled = true;
    try {
      const data = await api('POST', `/api/calendar/events/${eventId}/school-letters`, { player_ids: ids, from: days[0], to: days[1] });
      if (mine === run && here()) show(data, ...days);
    } catch (e) {
      if (mine !== run || !here() || (e instanceof ApiError && e.status === 401)) return;
      const fields = e.body?.fields || [];
      fail(fields.includes('player_ids') ? 'Die Vormerkungen haben sich geändert. Bitte neu laden.'
        : fields.length ? BAD_DAYS : e.body?.error === 'cancelled' ? 'Das Turnier ist abgesagt.' : errorText(e));
    } finally {
      if (mine === run) make.disabled = false;
    }
  }

  function show(data, first, last) {
    const missing = data.athletes.filter((a) => !a.school).map((a) => `${a.first_name} ${a.last_name}`);
    const status = el('span', { role: 'status' });
    clear(output).append(
      el('div', { class: 'toolbar noprint' }, el('button', { type: 'button', class: 'p', onclick: () => window.print() }, 'Drucken / Als PDF speichern'), status),
      missing.length ? el('p', { class: 'warn letter-missing noprint' }, `Ohne Schule in der Kaderliste: ${missing.join(', ')}. Bitte auf dem Blatt ergänzen.`) : '',
      ...data.athletes.map((a) => sheet(data.event, a, first, last)));
    status.textContent = `${data.athletes.length} Schreiben erstellt.`; // erst im Dokument füllen, dann wird es vorgelesen
    // Vorgeschlagener Dateiname beim Speichern als PDF, ohne Namen von Athleten
    document.title = `Schulbefreiung_${data.event.start_date}_${san(data.event.title)}`;
  }
}

function sheet(event, athlete, from, to) {
  const text = letterText(event, athlete, from, to);
  return el('article', { class: 'print-paper letter' },
    el('header', { class: 'print-head' }, el('div', { class: 'org' }, 'Badminton-Verband Berlin-Brandenburg e.V.'),
      el('img', { class: 'logo', src: 'img/bvbb-logo.svg', alt: 'BVBB-Logo' })),
    el('div', { class: 'letter-to' }, el('div', {}, 'An die Schulleitung'),
      athlete.school ? el('div', { class: 'letter-school' }, athlete.school) : el('div', { class: 'letter-blank' })),
    el('p', { class: 'letter-date' }, `Datum: ${shortDate(new Date())}`),
    el('h1', {}, text.subject),
    el('p', {}, 'Sehr geehrte Damen und Herren,'),
    el('p', {}, text.intro),
    el('dl', {}, text.facts.map(([label, value]) => [el('dt', {}, label), el('dd', {}, value)])),
    el('p', {}, text.request),
    el('p', {}, 'Vielen Dank für Ihre Unterstützung.'),
    el('p', {}, 'Mit freundlichen Grüßen'),
    el('div', { class: 'sign letter-sign' }, el('div', { class: 'line' }), el('small', {}, 'Name, Funktion')));
}
