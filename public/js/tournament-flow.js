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

/** Verständliche Meldung, wenn der Export nicht geht. Ab „Zur Prüfung“ sind Vereine eingefroren und Fälle gesperrt. */
export function exportError(e, t = {}) {
  const b = e.body || {};
  if (b.error === 'empty') return 'Es gibt niemanden mit einem Betrag für diese Liste.';
  if (b.error !== 'member_no_missing') return flowError(e);
  const out = [];
  if (b.clubs && b.clubs.length) out.push(`Diesen Vereinen fehlt die Vereinsnummer: ${b.clubs.join(', ')}. Sie wird in der Kaderliste unter „Vereine“ eingetragen.`);
  if (b.athletes && b.athletes.length) {
    if (t.status === 'review' || t.status === 'checked') out.push('Zum Berichtigen muss das Turnier zuerst wieder in Abrechnung.');
    out.push(`Ohne Verein der Vereinsliste: ${b.athletes.join('; ')}. Der Verein wird in der Kaderliste zugeordnet.`);
    if (t.revision > 1) out.push('Danach den Athleten im Turnier entfernen und neu hinzufügen.');
    out.push('Für Gastspieler den Fall „anderer Landesverband“ wählen, bei einer Absage mit eigenem Betrag.');
  }
  return `Nicht exportiert. ${out.join(' ')}`;
}

/** Fehler, nach denen die angezeigte Ansicht nicht mehr stimmt. */
const OUTDATED = ['wrong_status', 'forbidden', 'not_found', 'has_expenses'];

function flowError(e) {
  const texts = {
    wrong_status: 'Das Turnier hat inzwischen einen anderen Status. Die Ansicht ist jetzt aktuell.',
    forbidden: 'Das geht nicht mehr, der Stand hat sich geändert. Die Ansicht ist jetzt aktuell.',
    not_found: 'Das geht nicht mehr, der Stand hat sich geändert. Die Ansicht ist jetzt aktuell.',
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
 * Solange die Anfrage läuft, lässt sich der Dialog nicht schließen: Sonst sähe niemand, ob sie gelungen ist.
 */
function ask({ title, text, button, comment = false, run }) {
  const input = comment ? el('textarea', { rows: '4', maxlength: String(COMMENT_MAX) }) : null;
  const err = el('p', { class: 'msg err', role: 'alert', hidden: true });
  let busy = false;
  const setBusy = (on) => {
    busy = on;
    for (const b of dlg.querySelectorAll('button')) b.disabled = on;
  };
  const submit = async () => {
    if (busy) return;
    const value = input ? input.value.trim() : null;
    if (input && !value) {
      err.textContent = COMMENT_HINT;
      err.hidden = false;
      input.focus();
      return;
    }
    setBusy(true);
    err.hidden = true;
    const problem = await run(value);
    setBusy(false);
    if (problem) {
      err.textContent = problem;
      err.hidden = false;
    } else dlg.close();
  };
  const dlg = el('dialog', { class: 'flow-ask', 'aria-labelledby': 'flow-ask-title' }, el('h2', { id: 'flow-ask-title' }, title), el('p', {}, text),
    input ? el('div', { class: 'form' }, el('label', { class: 'full' }, 'Was soll geändert werden?', input)) : null, err,
    el('div', { class: 'actions' },
      el('button', { type: 'button', onclick: () => dlg.close() }, 'Abbrechen'),
      el('button', { type: 'button', class: 'p', onclick: submit }, button)));
  dlg.addEventListener('cancel', (e) => { if (busy) e.preventDefault(); });
  dlg.addEventListener('close', () => dlg.remove());
  document.body.append(dlg);
  dlg.showModal();
}

/** Steht in einem Formular für Ausgaben oder Einnahmen noch etwas, das nicht gespeichert ist? */
function hasUnsaved(root) {
  return [...root.querySelectorAll('.expense-form label[data-field="description"] input, .expense-form label[data-field="amount"] input')]
    .some((i) => i.value.trim() !== '');
}

/**
 * Abschnitt oben im Turnier; v ist die Ansicht aus renderTournament. In „Planung“ nur, wenn es nach einem späteren
 * Enddatum noch einen Kommentar oder Hinweis zum Export gibt.
 */
export function flowSection(v) {
  const { t, data } = v;
  const planning = t.status === 'planning';
  if (planning && !t.return_comment && !data.export_changes.length) return null;
  const path = `/api/tournaments/${t.id}`;
  const section = el('section', { class: 'panel flow' });
  const problemBox = el('p', { class: 'msg err', role: 'alert', hidden: true });
  let busy = false; // bleibt nach Erfolg gesetzt: danach ersetzt die neu geladene Ansicht diese hier
  const setBusy = (on) => {
    busy = on;
    for (const b of section.querySelectorAll('button')) b.disabled = on;
  };
  const refresh = async () => {
    await v.reload();
    const head = v.root.querySelector('section.flow h2');
    if (head) head.focus({ preventScroll: true }); // die gedrückte Schaltfläche gibt es nicht mehr
  };

  /** Eine Aktion zur Zeit. Liefert bei einem Fehler dessen Text, sonst null. */
  const act = async (fn, describe = flowError) => {
    if (busy) return 'Es läuft noch eine andere Aktion. Bitte gleich noch einmal versuchen.';
    setBusy(true);
    problemBox.hidden = true;
    try {
      const done = await fn();
      if (done) flash(done);
      await refresh();
      return null;
    } catch (e) {
      if (e instanceof ApiError && e.status === 401) return null;
      if (e.body && OUTDATED.includes(e.body.error)) {
        flash(flowError(e), 'err');
        await refresh();
        return null;
      }
      setBusy(false);
      return describe(e);
    }
  };
  const now = async (fn, describe) => {
    if (busy) return;
    const problem = await act(fn, describe);
    problemBox.textContent = problem || '';
    problemBox.hidden = !problem;
  };

  const send = (c, value) => async () => {
    const res = await api('PUT', `${path}/coaches/${c.coach_id}/confirmation`, { confirmation: value });
    if (res.status === 'review') return 'Alle Betreuer sind bestätigt. Das Turnier ist jetzt zur Prüfung.';
    return value === null ? 'Bestätigung zurückgenommen.' : 'Gespeichert.';
  };
  const confirm = (c, value) => {
    // Das Bestätigen lädt neu, und beim letzten Betreuer ist das Turnier danach gesperrt.
    if (value === null || !hasUnsaved(v.root)) return now(send(c, value));
    return ask({ title: 'Nicht gespeicherte Eingaben', text: 'Im Formular für Ausgaben oder Einnahmen steht noch etwas, das nicht gespeichert ist. Es geht beim Bestätigen verloren.',
      button: 'Trotzdem bestätigen', run: () => act(send(c, value)) });
  };
  const labels = { submitted: (c) => (c.is_me ? 'Meine Eingaben sind vollständig' : `Für ${fullName(c)} bestätigen`), none: () => 'Reicht nichts ein', undo: () => 'Zurücknehmen' };
  const coachRow = (c) => el('tr', { dataset: { coach: String(c.coach_id) } },
    el('td', {}, `${c.last_name}, ${c.first_name}`, c.is_me ? ' (ich)' : ''),
    el('td', { class: 'state' }, confirmationText(c)),
    el('td', { class: 'do' }, c.can_confirm.map((k) => el('button', {
      type: 'button', class: k === 'submitted' ? 'p' : null, 'aria-label': k === 'submitted' ? null : `${labels[k](c)}: ${fullName(c)}`, onclick: () => confirm(c, k === 'undo' ? null : k),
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
  const fetchList = (kind) => async () => {
    const res = await api('POST', `${path}/exports`, { kind });
    saveFile(res.filename, res.csv);
    return 'Die Liste ist heruntergeladen.';
  };
  const describeExport = (e) => exportError(e, t);
  const exportButton = (kind, text) => el('button', { type: 'button', onclick: () => {
    if (last[kind]) {
      ask({ title: text, text: `Zuletzt exportiert am ${day(last[kind].at)}. Noch einmal exportieren?`, button: 'Exportieren', run: () => act(fetchList(kind), describeExport) });
    } else now(fetchList(kind), describeExport);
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
  section.append(...[
    el('h2', { tabindex: '-1' }, 'Ablauf'),
    t.return_comment ? el('p', { class: 'warn return-comment' }, `${t.revision > 1 ? 'Wieder geöffnet' : 'Zurückgegeben'}: ${t.return_comment}`) : null,
    changed('netxp', 'Nach dem netXP-Export geändert'),
    changed('guests', 'Nach dem Export der Gastspieler geändert'),
    accounting ? el('p', { class: 'hint' }, `${confirmed} von ${total} bestätigt. Sind alle bestätigt, geht das Turnier von selbst zur Prüfung.`) : null,
    ...data.blockers.map((code) => el('p', { class: 'warn blocker' }, blockerText(code, t.revision))),
    t.status === 'review' ? el('p', { class: 'hint' }, 'Zur Prüfung: Die Daten sind eingefroren und lassen sich nicht mehr ändern.') : null,
    t.status === 'checked' ? el('p', { class: 'reviewed' }, `Geprüft durch ${t.reviewed_name || '?'} am ${day(t.reviewed_at)}.`) : null,
    total && !planning ? el('table', { class: 'confirmations' }, el('tbody', {}, t.coaches.map(coachRow))) : null,
    review.length ? el('div', { class: 'toolbar review' }, review) : null,
    exportsBar,
    problemBox,
  ].filter(Boolean));
  return section;
}
