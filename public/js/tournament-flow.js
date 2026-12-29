// Ablauf, Prüfung und Export eines Turniers (Design Turnierabrechnung 8.8, 8.10 und 8.15), oben im Turnier ab „In Abrechnung“.
// Schaltflächen entstehen nur aus can und can_confirm des Servers, nie aus der Rolle. Nach jeder Aktion wird neu geladen.
import { api, errorText, ApiError } from './api.js';
import { el, flash, formatDateTime } from './dom.js';
import { formatEuro } from './money.js';

const COMMENT_HINT = 'Bitte angeben, was geändert werden soll.';
const COMMENT_MAX = 1000;
const NOT_IN_LIST = 'nicht dabei';

const day = (isoUtc) => formatDateTime(isoUtc).slice(0, 10);
const fullName = (c) => [c.first_name, c.last_name].filter(Boolean).join(' ');

/** Was außer offenen Bestätigungen den Wechsel auf „Zur Prüfung“ aufhält. */
export function blockerText(code, revision = 1) {
  const texts = {
    no_submission: 'Mindestens ein Betreuer muss etwas einreichen.',
    // Ab Fassung 2 sind die Vereine eingefroren: Eine Änderung am Verein kommt nur mit einem neuen Eintrag an.
    no_state: revision > 1
      ? 'Einem Athleten fehlt das Bundesland. Bitte den Verein prüfen, danach den Athleten entfernen und neu hinzufügen.'
      : 'Einem Athleten fehlt das Bundesland. Bitte den Verein prüfen.',
    no_athletes: 'Es ist kein Athlet eingetragen.',
    no_coach: 'Es ist kein Betreuer eingetragen.',
  };
  return texts[code] || code;
}

/** Stand eines Betreuers: offen, bestätigt (durch wen) oder „reicht nichts ein“. */
export function confirmationText(c) {
  const by = c.confirmed_by_name;
  if (c.confirmation === 'none') return by ? `reicht nichts ein (festgehalten durch ${by})` : 'reicht nichts ein';
  if (c.confirmation !== 'submitted') return 'offen';
  const at = c.confirmed_at ? ` am ${day(c.confirmed_at)}` : '';
  return by && by !== fullName(c) ? `bestätigt durch ${by}${at}` : `bestätigt${at}`;
}

/** Eine Abweichung vom letzten Export, zum Beispiel „Muster, Kim 60,00 € → 30,00 €“. */
export function changeText(c) {
  const amount = (cents) => (cents === null ? NOT_IN_LIST : formatEuro(cents));
  const parts = [];
  if (c.old_cents !== c.new_cents) parts.push(`${amount(c.old_cents)} → ${amount(c.new_cents)}`);
  if (c.old_cents !== null && c.new_cents !== null) {
    if (c.old_attended !== c.new_attended) parts.push(c.new_attended ? 'nimmt doch teil' : 'abgesagt');
    const moved = c.kind === 'guests' ? c.old_club !== c.new_club : c.old_member_no !== c.new_member_no;
    if (moved) {
      const club = (name, no) => (c.kind !== 'guests' && no === null ? 'keinem Verein mit Nummer zugeordnet' : [name || 'ohne Verein', no ? `(${no})` : ''].filter(Boolean).join(' '));
      parts.push(`${club(c.old_club, c.old_member_no)} → ${club(c.new_club, c.new_member_no)}`);
    }
  }
  return `${c.name} ${parts.join(', ')}`;
}

/** Verständliche Meldung, wenn der Export nicht geht. */
export function exportError(e) {
  const b = e.body || {};
  if (b.error === 'empty') return 'Es gibt niemanden mit einem Betrag für diese Liste.';
  if (b.error !== 'member_no_missing') return flowError(e);
  const out = [];
  if (b.clubs && b.clubs.length) out.push(`Diesen Vereinen fehlt die Vereinsnummer: ${b.clubs.join(', ')}. Bitte in der Kaderliste unter „Vereine“ eintragen.`);
  if (b.athletes && b.athletes.length) {
    out.push(`Ohne Verein der Vereinsliste: ${b.athletes.join('; ')}. Bitte den Verein zuordnen. Für Gastspieler den Fall „anderer Landesverband“ wählen, bei einer Absage mit eigenem Betrag.`);
  }
  return `Nicht exportiert. ${out.join(' ')}`;
}

function flowError(e) {
  const texts = {
    wrong_status: 'Das Turnier hat inzwischen einen anderen Status. Die Ansicht ist jetzt aktuell.',
    has_expenses: 'Für diesen Betreuer sind Auslagen oder ein Vorschuss eingetragen. „Reicht nichts ein“ geht deshalb nicht.',
  };
  return (e.body && texts[e.body.error]) || errorText(e);
}

function saveFile(filename, text) {
  const url = URL.createObjectURL(new Blob([text], { type: 'text/csv;charset=utf-8' }));
  const a = el('a', { href: url, download: filename, hidden: true });
  document.body.append(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 10000);
}

/**
 * Rückfrage vor einem Schritt, auf Wunsch mit Pflichtkommentar. run(comment) liefert bei einem Fehler dessen Text.
 */
function ask({ title, text, button, comment = false, run }) {
  const input = comment ? el('textarea', { rows: '4', maxlength: String(COMMENT_MAX) }) : null;
  const err = el('p', { class: 'msg err', hidden: true });
  let busy = false;
  const submit = async () => {
    if (busy) return;
    const value = input ? input.value.trim() : null;
    if (input && !value) {
      err.textContent = COMMENT_HINT;
      err.hidden = false;
      input.focus();
      return;
    }
    busy = true;
    err.hidden = true;
    const problem = await run(value);
    busy = false;
    if (problem) {
      err.textContent = problem;
      err.hidden = false;
    } else dlg.close();
  };
  const dlg = el('dialog', { class: 'flow-ask' }, el('h2', {}, title), el('p', {}, text),
    input ? el('div', { class: 'form' }, el('label', { class: 'full' }, 'Was soll geändert werden?', input)) : null, err,
    el('div', { class: 'actions' },
      el('button', { type: 'button', onclick: () => dlg.close() }, 'Abbrechen'),
      el('button', { type: 'button', class: 'p', onclick: submit }, button)));
  dlg.addEventListener('close', () => dlg.remove());
  document.body.append(dlg);
  dlg.showModal();
}

/** Abschnitt oben im Turnier; v ist die Ansicht aus renderTournament. Vor „In Abrechnung“ null. */
export function flowSection(v) {
  const { t, data } = v;
  if (t.status === 'planning') return null;
  const path = `/api/tournaments/${t.id}`;
  let busy = false; // bleibt nach Erfolg gesetzt: danach ersetzt die neu geladene Ansicht diese hier

  /** Eine Aktion zur Zeit. Liefert bei einem Fehler dessen Text, sonst null. */
  const act = async (fn, describe = flowError) => {
    if (busy) return null;
    busy = true;
    try {
      const done = await fn();
      if (done) flash(done);
      await v.reload();
      return null;
    } catch (e) {
      busy = false;
      if (e instanceof ApiError && e.status === 401) return null;
      if (e.body && e.body.error === 'wrong_status') {
        flash(flowError(e), 'err');
        await v.reload();
        return null;
      }
      return describe(e);
    }
  };
  const now = async (fn, describe) => {
    const problem = await act(fn, describe);
    if (problem) flash(problem, 'err');
  };

  const confirm = (c, value) => now(async () => {
    const res = await api('PUT', `${path}/coaches/${c.coach_id}/confirmation`, { confirmation: value });
    if (res.status === 'review') return 'Alle Betreuer sind bestätigt. Das Turnier ist jetzt zur Prüfung.';
    return value === null ? 'Bestätigung zurückgenommen.' : 'Gespeichert.';
  });
  const labels = { submitted: (c) => (c.is_me ? 'Meine Eingaben sind vollständig' : `Für ${fullName(c)} bestätigen`), none: () => 'Reicht nichts ein', undo: () => 'Zurücknehmen' };
  const coachRow = (c) => el('tr', { dataset: { coach: String(c.coach_id) } },
    el('td', {}, `${c.last_name}, ${c.first_name}`, c.is_me ? ' (ich)' : ''),
    el('td', { class: 'state' }, confirmationText(c)),
    el('td', { class: 'do' }, c.can_confirm.map((k) => el('button', {
      type: 'button', class: k === 'submitted' ? 'p' : null, onclick: () => confirm(c, k === 'undo' ? null : k),
    }, labels[k](c)))));

  const step = (action, message, body) => act(async () => {
    await api('POST', `${path}/${action}`, body);
    return message;
  });
  const review = [
    data.can.review ? el('button', { type: 'button', class: 'p', onclick: () => ask({
      title: 'Als geprüft markieren?', text: `„${t.title}“ ist damit sachlich und rechnerisch richtig. Ihr Name und das Datum werden gespeichert.`,
      button: 'Geprüft', run: () => step('check', 'Das Turnier ist geprüft.'),
    }) }, 'Als geprüft markieren') : null,
    data.can.review ? el('button', { type: 'button', onclick: () => ask({
      title: 'Turnier zurückgeben?', text: 'Das Turnier geht zurück auf „In Abrechnung“. Alle Betreuer müssen neu bestätigen.',
      button: 'Turnier zurückgeben', comment: true, run: (comment) => step('return', 'Das Turnier ist zurückgegeben.', { comment }),
    }) }, 'Zurückgeben') : null,
    data.can.reopen ? el('button', { type: 'button', onclick: () => ask({
      title: 'Turnier wieder öffnen?', text: 'Das Turnier geht zurück auf „In Abrechnung“. Danach wird neu bestätigt und geprüft, und es entsteht eine korrigierte Fassung.',
      button: 'Turnier öffnen', comment: true, run: (comment) => step('reopen', 'Das Turnier ist wieder geöffnet.', { comment }),
    }) }, 'Wieder öffnen') : null,
  ].filter(Boolean);

  const last = Object.fromEntries(data.exports.map((e) => [e.kind, e]));
  const download = (kind) => act(async () => {
    const res = await api('POST', `${path}/exports`, { kind });
    saveFile(res.filename, res.csv);
    return 'Die Liste ist heruntergeladen.';
  }, exportError);
  const exportButton = (kind, text) => el('button', { type: 'button', onclick: async () => {
    if (last[kind]) {
      ask({ title: text, text: `Zuletzt exportiert am ${day(last[kind].at)}. Noch einmal exportieren?`, button: 'Exportieren', run: () => download(kind) });
      return;
    }
    const problem = await download(kind);
    if (problem) flash(problem, 'err');
  } }, text);
  const guests = last.guests || t.participants.some((p) => p.fee_case === 'guest');
  const exportsBar = data.can.export ? el('div', { class: 'toolbar exports' }, exportButton('netxp', 'Liste für netXP'),
    guests ? exportButton('guests', 'Gastspieler (von Hand abrechnen)') : null) : null;

  const changed = (kind, label) => {
    const list = data.export_changes.filter((c) => c.kind === kind);
    if (!list.length) return null;
    return el('div', { class: 'warn export-changes', dataset: { kind } }, `${label}: `, list.length === 1 ? changeText(list[0])
      : el('ul', {}, list.map((c) => el('li', {}, changeText(c)))));
  };

  const total = t.coaches.length;
  const confirmed = t.coaches.filter((c) => c.confirmation !== null).length;
  const accounting = t.status === 'accounting';
  return el('section', { class: 'panel flow' },
    el('h2', {}, 'Ablauf'),
    t.return_comment ? el('p', { class: 'warn return-comment' }, `${t.revision > 1 ? 'Wieder geöffnet' : 'Zurückgegeben'}: ${t.return_comment}`) : null,
    changed('netxp', 'Nach dem netXP-Export geändert'),
    changed('guests', 'Nach dem Export der Gastspieler geändert'),
    accounting ? el('p', { class: 'hint' }, `${confirmed} von ${total} bestätigt. Sind alle bestätigt, geht das Turnier von selbst zur Prüfung.`) : null,
    data.blockers.map((code) => el('p', { class: 'warn blocker' }, blockerText(code, t.revision))),
    t.status === 'review' ? el('p', { class: 'hint' }, 'Zur Prüfung: Die Daten sind eingefroren und lassen sich nicht mehr ändern.') : null,
    t.status === 'checked' ? el('p', { class: 'reviewed' }, `Geprüft durch ${t.reviewed_name || '?'} am ${day(t.reviewed_at)}.`) : null,
    total ? el('table', { class: 'confirmations' }, el('tbody', {}, t.coaches.map(coachRow))) : null,
    review.length ? el('div', { class: 'toolbar review' }, review) : null,
    exportsBar);
}
