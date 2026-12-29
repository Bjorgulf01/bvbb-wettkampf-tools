// Druckansicht einer Turnierabrechnung (Plan 2b, Task 5; Design 8.11, Layout wie prototype/turnierabrechnung.html).
// Alle Beträge und Summen kommen aus GET /api/tournaments/{id} (settlement); der Browser rechnet nichts.
// Im Ausdruck stehen nie Kontaktdaten, Geburtsdatum oder SpoMed-/Anti-Doping-Text: die Schnittstelle liefert sie hier gar nicht.
import { api, errorText, ApiError } from './api.js';
import { el, clear, formatDate, formatDay } from './dom.js';
import { formatEuro, formatTerm } from './money.js';
import { CARD, splitTable, splitHints } from './tournament.js';

const CASE_PRINT = { normal: 'Eigenanteil', sibling: 'Geschwisterkind', cancel: 'Absage', guest: 'anderer Landesverband', special: 'Sonderregelung' };
const NOTE = { cancel: 'abgesagt', guest: 'anderer LV' };

let version = null;

/** Laufende Version aus /api/health (einmal je Seite). */
async function appVersion() {
  if (version === null) {
    try {
      version = (await api('GET', '/api/health')).version || null; // bei einem Fehler beim nächsten Mal neu fragen
    } catch (e) {
      return null;
    }
  }
  return version;
}

/** Teil eines Dateinamens wie san() im Prototyp. */
export function san(x) {
  return String(x || '').trim().replace(/[\\/:*?"<>|]+/g, '-').replace(/\s+/g, '-').replace(/-+/g, '-').replace(/^-|-$/g, '');
}

/** Geprüfte Fassung ab der zweiten: Sie ersetzt eine schon geprüfte. */
function isCorrected(t) {
  return t.status === 'checked' && t.revision > 1;
}

/** Vorgeschlagener PDF-Dateiname: JJJJ-MM-TT_Ort_Maßnahme, bei einer korrigierten Fassung mit _Fassung-n. */
export function printTitle(t) {
  return [t.start_date || 'ohne-Termin', san(t.place) || 'ohne-Ort', san(t.title) || 'ohne-Massnahme',
    ...(isCorrected(t) ? [`Fassung-${t.revision}`] : [])].join('_');
}

function todayIso() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

const table = (head, rows, cls) => el('table', { class: cls || null },
  el('thead', {}, el('tr', {}, head.map(([h, num]) => el('th', { class: num ? 'num' : null }, h)))),
  el('tbody', {}, rows));
const euro = (cents) => el('td', { class: 'num nowrap' }, formatEuro(cents));

export async function renderPrint(root, sess, id) {
  const hash = location.hash;
  let data;
  try {
    data = await api('GET', '/api/tournaments/' + id);
  } catch (e) {
    if (e instanceof ApiError && e.status === 401) return;
    clear(root).append(
      el('div', { class: 'toolbar noprint' }, el('button', { type: 'button', onclick: () => { location.hash = '#/turniere'; } }, '← Übersicht')),
      el('p', { class: 'msg err' }, e instanceof ApiError && e.status === 404 ? 'Turnier nicht gefunden.' : errorText(e)));
    return;
  }
  const ver = await appVersion();
  if (location.hash !== hash) return; // inzwischen weiternavigiert: die neue Seite nicht überschreiben
  const t = data.tournament;
  const s = data.settlement;

  // Vorgeschlagener Dateiname beim Speichern als PDF; beim Verlassen setzt die Navigation ihren Titel,
  // sonst kommt der vorige zurück.
  const previous = document.title;
  const name = printTitle(t);
  document.title = name;
  window.addEventListener('hashchange', () => { if (document.title === name) document.title = previous; }, { once: true });

  const participants = t.participants.map((p, i) => el('tr', {},
    el('td', { class: 'num' }, String(i + 1)),
    el('td', { class: 'nowrap' }, `${p.last_name}, ${p.first_name}`),
    el('td', {}, p.club_short || p.club_name || ''),
    el('td', {}, p.state || ''),
    el('td', {}, p.gender || ''),
    el('td', {}, p.birth_year === null ? '' : String(p.birth_year)),
    el('td', {}, p.ak || ''),
    el('td', {}, p.roster_status || ''),
    el('td', {}, NOTE[p.fee_case] || '')));

  const expenses = t.expenses.map((e, i) => el('tr', {},
    el('td', { class: 'num' }, String(i + 1)),
    el('td', { class: 'nowrap' }, e.spent_on ? formatDate(e.spent_on) : ''),
    el('td', {}, e.cost_item),
    el('td', { class: 'wrap' }, e.description),
    euro(e.amount_cents),
    el('td', {}, e.payer_name || CARD),
    el('td', {}, e.foreign_note || '')));
  const paid = s.reimbursements.filter((r) => r.expenses_cents !== 0);
  const expenseSums = el('table', { class: 'sums' }, el('tbody', {},
    el('tr', { class: 'total' }, el('th', {}, 'Gesamtausgaben'), euro(s.expenses.total)),
    el('tr', {}, el('td', {}, `davon mit ${CARD} gezahlt`), euro(s.expenses.card)),
    paid.map((r) => el('tr', {}, el('td', {}, `davon verauslagt von ${r.name}`), euro(r.expenses_cents)))));

  const fees = t.participants.map((p) => el('tr', {},
    el('td', { class: 'nowrap' }, `${p.last_name}, ${p.first_name}`),
    el('td', {}, CASE_PRINT[p.fee_case] || p.fee_case),
    el('td', { class: 'wrap' }, p.fee_overridden ? p.fee_reason || '' : ''),
    euro(p.fee_cents)));
  const incomeRows = [
    ...fees,
    el('tr', { class: 'sub' }, el('th', { colspan: '3' }, 'Summe Eigenanteile'), euro(s.income.fees)),
    ...t.incomes.map((i) => el('tr', {}, el('td', { colspan: '3', class: 'wrap' }, i.description), euro(i.amount_cents))),
    el('tr', { class: 'total' }, el('th', { colspan: '3' }, 'Gesamteinnahmen'), euro(s.income.total)),
  ];

  const balances = s.reimbursements.filter((r) => r.balance_cents !== 0).map((r) => el('p', { class: 'balance' },
    el('b', {}, r.balance_cents > 0 ? `Erstattungsbetrag an ${r.name}: ${formatEuro(r.balance_cents)}`
      : `Rückzahlung an den Verband von ${r.name}: ${formatEuro(-r.balance_cents)}`),
    el('span', { class: 'sub' }, ` (Auslagen ${formatEuro(r.expenses_cents)}, Vorschuss ${formatEuro(r.advance_cents)}`,
      r.is_coach ? ')' : ', nicht mehr Betreuer)')));

  const checked = t.status === 'checked';
  let mark = null;
  if (!checked) mark = el('div', { class: 'draft-mark' }, 'Entwurf, nicht geprüft');
  else if (isCorrected(t)) mark = el('div', { class: 'revision-mark' }, `Korrigierte Fassung ${t.revision}, ersetzt die Fassung vom ${formatDay(t.replaced_checked_at)}`);
  const signs = [['Ort, Datum'], ['Unterschrift Abrechnende/r'],
    ['sachlich und rechnerisch richtig', checked ? `${t.reviewed_name || ''}, ${formatDay(t.reviewed_at)}` : null]];

  clear(root).append(
    el('div', { class: 'toolbar print-bar noprint' },
      el('button', { type: 'button', onclick: () => { location.hash = `#/turniere/${t.id}`; } }, 'Zurück'),
      el('button', { type: 'button', class: 'p', onclick: () => window.print() }, 'Drucken / Als PDF speichern')),
    // Äußere Tabelle: ihr Kopf mit dem Vermerk wiederholt sich im Druck auf jeder Seite (display: table-header-group).
    el('table', { class: 'print-paper' },
      mark ? el('thead', {}, el('tr', {}, el('td', {}, mark))) : null,
      el('tbody', {}, el('tr', {}, el('td', { class: 'print-body' },
      el('header', { class: 'print-head' },
        el('div', {}, el('h1', {}, 'Abrechnung'), el('div', { class: 'org' }, 'Badminton-Verband Berlin-Brandenburg e.V.')),
        el('img', { class: 'logo', src: 'img/bvbb-logo.svg', alt: 'BVBB-Logo' })),
      el('table', { class: 'master' }, el('tbody', {},
        [['Maßnahme', t.title], ['Ort', t.place], ['Termin', formatTerm(t.start_date, t.end_date)], ['Konto', t.account || '–']]
          .map(([k, val]) => el('tr', {}, el('th', {}, k), el('td', {}, val))))),
      el('h2', {}, 'Teilnehmer'),
      table([['Nr.', true], ['Name'], ['Verein'], ['BL'], ['m/w'], ['Jg.'], ['AK'], ['Kader'], ['Vermerk']], participants, 'participants'),
      el('p', {}, `Teilnehmer gesamt: ${t.participants.length}`,
        s.mode === 'bvbb' ? null : ` · zählend Berlin: ${s.heads.ber} · Brandenburg: ${s.heads.bra}`),
      el('p', { class: 'sub' }, 'Kader: LK = Landeskader, SK = Sparringkader, NK1/NK2 = Bundeskader'),
      el('h2', {}, 'Betreuer'),
      el('p', {}, t.coaches.length ? t.coaches.map((c) => `${c.last_name}, ${c.first_name}`).join(' · ') : '–'),
      el('h2', {}, 'Ausgaben'),
      table([['Nr.', true], ['Datum'], ['Kostenpunkt'], ['Beschreibung'], ['Betrag', true], ['gezahlt durch'], ['Fremdwährung']],
        expenses.length ? expenses : [el('tr', {}, el('td', { colspan: '7' }, 'Keine Ausgaben.'))], 'expenses'),
      expenseSums,
      el('h2', {}, 'Einnahmen'),
      table([['Athlet'], ['Fall'], ['Grund'], ['Betrag', true]], incomeRows, 'incomes'),
      el('h2', {}, 'Aufteilung und Verbuchung'),
      ...splitHints(s).map((text) => el('p', { class: 'sub' }, text)),
      splitTable(s),
      el('h2', {}, 'Erstattungen'),
      ...(balances.length ? balances : [el('p', {}, 'Keine Erstattungen.')]),
      t.info ? el('h2', {}, 'Informationen') : null,
      t.info ? el('p', { class: 'wrap info' }, t.info) : null,
      el('div', { class: 'signs' },
        signs.map(([label, value]) =>
          el('div', { class: 'sign' }, el('div', { class: 'line' }, value), el('small', {}, label)))),
      el('footer', { class: 'print-foot' }, `Turnierabrechnung${ver ? ' v' + ver : ''} · Ausdruck vom ${formatDate(todayIso())}`))))));
}
