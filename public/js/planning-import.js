// „Turniere importieren“: DBV-Export oder BVBB-Turnierliste hochladen, Vorschau prüfen, übernehmen.
// Der Browser liest die Datei nicht aus, er schickt sie unverändert. Format, Abgleich und Zahlen bestimmt der Server.
import { api, errorText } from './api.js';
import { el, clear, flash, formatDate, formatDateTime } from './dom.js';
import { formatTerm } from './money.js';
import { eventDialog, eventRow, showError } from './planning.js';

/** Grenze des Servers (CalendarImportController::MAX_BYTES). */
const MAX_BYTES = 2 * 1024 * 1024;
const TOO_LARGE = 'Die Datei ist zu groß (höchstens 2 MB und 2000 Turniere).';

const BAD_FILE = {
  empty: () => 'Die Datei ist leer.',
  not_csv: () => 'Das ist keine CSV-Datei.',
  not_utf8: () => 'Die Datei hat einen anderen Zeichensatz. Bitte unverändert hochladen, nicht vorher in Excel speichern.',
  unknown_format: () => 'Diese Datei ist weder ein DBV-Export noch eine BVBB-Turnierliste.',
  unsupported_version: (b) => 'Dieses Format kennt die App noch nicht: ' + (b.detail || 'unbekannt'),
  missing_columns: (b) => 'Es fehlen die Spalten: ' + (b.columns || []).join(', '),
  mixed_sources: () => 'Die Datei enthält mehrere Quellen.',
  bad_source: () => 'Das Kürzel der Quelle ist nicht erlaubt (2 bis 20 Großbuchstaben oder Ziffern, nicht DBV oder MANUAL).',
};

const ISSUE_TEXT = {
  broken_row: () => 'Zeile nicht lesbar, nicht übernommen',
  missing_name: () => 'Name fehlt, nicht übernommen',
  bad_date: (d) => `Termin ungültig (${d}), nicht übernommen`,
  missing_organizer: (d) => `Veranstalter fehlt: ${d}`,
  missing_class: (d) => `Altersklasse fehlt: ${d}`,
  bad_class: (d) => `unbekannte Altersklasse „${d}“`,
  bad_deadline: (d) => `Meldeschluss ungültig: ${d}`,
  bad_area: (d) => `unbekannter Bereich „${d}“`,
  bad_cancelled: (d) => `„Abgesagt“ ist weder „ja“ noch „nein“: „${d}“`,
  bad_id: (d) => `Kennung ungültig: ${d}`,
  bad_list_date: (d) => `Stand ungültig: ${d}`,
  bad_url: (d) => `Link ungültig, nicht übernommen: ${d}`,
  too_long: (d) => `Text zu lang: ${d}`,
};

const FIELD_TEXT = {
  title: 'Name', place: 'Ort', postal_code: 'Postleitzahl', country: 'Land', start_date: 'Anfang', end_date: 'Ende',
  entry_deadline: 'Meldeschluss', organizer: 'Veranstalter', event_type: 'Turnierart', category: 'Kategorie', cancelled: 'abgesagt',
  tournament_url: 'Link zum Turnier', announcement_url: 'Link zur Ausschreibung', classes: 'Altersklassen', disciplines: 'Disziplinen',
};

const RESULT_TEXT = { new: 'neu', updated: 'geändert', unchanged: 'unverändert', suspect: 'zu prüfen' };

const FILTERS = [
  ['alle', () => true],
  ['nur neue', (i) => i.result === 'new'],
  ['nur geänderte', (i) => i.result === 'updated'],
  ['nur zu prüfende', (i) => i.result === 'suspect'],
  ['nicht für die Turnierplanung', (i) => i.reason === 'out_of_scope'],
];

function fileError(e) {
  if (e.body && e.body.error === 'bad_file') return (BAD_FILE[e.body.reason] || BAD_FILE.unknown_format)(e.body);
  if (e.body && e.body.error === 'too_large') return TOO_LARGE;
  if (e.body && e.body.error === 'busy') return 'Gerade läuft ein anderer Import. Bitte gleich noch einmal versuchen.';
  return errorText(e);
}

/** Inhalt der Datei als Base64, ohne ihn zu deuten. Eine leere Datei ergibt ''. */
function readBase64(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result).split(',')[1] || '');
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(file);
  });
}

function value(field, v) {
  if (v === null || v === '' || (Array.isArray(v) && !v.length)) return 'leer';
  if (typeof v === 'boolean') return v ? 'ja' : 'nein';
  if (Array.isArray(v)) return v.join(', ');
  return field.endsWith('_date') || field === 'entry_deadline' ? formatDate(v) : String(v);
}

function changeText(c) {
  const name = FIELD_TEXT[c.field] || c.field;
  return c.kept_manual
    ? `${name}: ${value(c.field, c.old)} bleibt (von Hand geändert, in der Datei: ${value(c.field, c.new)})`
    : `${name}: ${value(c.field, c.old)} → ${value(c.field, c.new)}`;
}

export async function renderPlanningImport(box) {
  const noClass = el('div', { class: 'cal-noclass' });
  const sources = el('div', { class: 'cal-sources' });
  const result = el('div', { class: 'cal-import' });
  const field = el('input', { type: 'file', accept: '.csv,text/csv' });
  const reload = () => Promise.all([showNoClass(noClass, reload), showSources(sources)]);

  let run = 0; // Nur die zuletzt gewählte Datei zählt.
  const fail = (text) => clear(result).append(el('p', { class: 'msg err' }, text));

  /**
   * Vorschau holen. decisions: Zeile zu {action, event_id?, seen}, bleibt beim erneuten Prüfen erhalten.
   * seen: Verdächtige, die beim Entscheiden zu sehen waren. note: Hinweis über der Vorschau.
   */
  const check = async (file, content, decisions = new Map(), note = null) => {
    const mine = ++run;
    clear(result).append(el('p', { class: 'msg' }, 'Datei wird geprüft …'));
    let res;
    try {
      res = await api('POST', '/api/calendar/import', { content_base64: content, dry_run: true });
    } catch (e) {
      if (mine === run && e.status !== 401) {
        fail((note ? note + ' ' : '') + fileError(e));
        if (note) result.append(el('div', { class: 'toolbar' }, el('button', { type: 'button', onclick: () => check(file, content, decisions, note) }, 'Noch einmal prüfen')));
      }
      return;
    }
    if (mine !== run) return;
    // Entscheidungen behalten, die noch zur neuen Vorschau passen.
    const open = new Map(res.items.filter((i) => i.result === 'suspect').map((i) => [i.line, i.suspects.map((s) => s.event_id)]));
    const kept = new Map([...decisions].filter(([line, d]) => open.has(line)
      && (d.action === 'new' ? open.get(line).every((id) => d.seen.includes(id)) : open.get(line).includes(d.event_id))));
    clear(result).append(preview(file, res, kept, note, {
      cancel: () => { run++; clear(result); field.focus(); },
      apply: () => apply(file, content, kept),
    }));
  };

  const apply = async (file, content, decisions) => {
    field.disabled = true; // eine andere Datei würde die Antwort auf diesen Import verdecken
    let res;
    try {
      res = await api('POST', '/api/calendar/import', {
        content_base64: content,
        dry_run: false,
        decisions: [...decisions].map(([line, { action, event_id }]) => (action === 'merge' ? { line, action, event_id } : { line, action })),
      });
    } catch (e) {
      if (e.status === 401) return;
      field.disabled = false;
      // Ohne Antwort oder bei einem Serverfehler ist offen, ob der Server noch gespeichert hat.
      const unclear = e.status === undefined || e.status === 0 || e.status >= 500;
      const text = unclear
        ? 'Unklar, ob gespeichert wurde. Bitte die Datei noch einmal hochladen: Schon übernommene Turniere stehen dann als „unverändert“ da. ' + errorText(e)
        : 'Nichts gespeichert. ' + fileError(e);
      if (!result.isConnected) { flash('Import: ' + text, 'err'); return; } // inzwischen auf einer anderen Seite
      const code = e.body && e.body.error;
      if (code === 'undecided' || (code === 'invalid' && Array.isArray(e.body.lines))) {
        for (const line of e.body.lines) decisions.delete(line);
        await check(file, content, decisions, 'Nichts gespeichert: Der Kalender hat sich inzwischen geändert. Bitte die Vorschau noch einmal prüfen.');
        return;
      }
      const box = result.querySelector('.cal-apply-error');
      box.textContent = text;
      box.hidden = false;
      throw e; // Schaltfläche wieder freigeben
    }
    field.disabled = false;
    if (!result.isConnected) { flash(`Import übernommen: ${file}`); return; }
    await reload();
    clear(result).append(preview(file, res, new Map(), null, { cancel: () => clear(result), apply: null }));
  };

  field.addEventListener('change', async () => {
    const file = field.files[0];
    if (!file) return;
    const mine = ++run;
    if (file.size > MAX_BYTES) { fail(TOO_LARGE); field.value = ''; return; }
    let content;
    try {
      content = await readBase64(file);
    } catch {
      if (mine === run) fail('Die Datei konnte nicht gelesen werden.');
      return;
    } finally {
      field.value = ''; // dieselbe Datei lässt sich danach noch einmal wählen
    }
    if (mine === run) check(file.name, content);
  });

  clear(box).append(noClass, sources,
    el('div', { class: 'toolbar' },
      el('label', {}, 'Kalenderdatei (CSV)', field),
      el('button', { type: 'button', onclick: () => eventDialog(null, reload) }, 'Turnier von Hand anlegen')),
    result);
  await reload();
}

/** Anleitung je Dateiart mit dem letzten Import. */
async function showSources(box) {
  let list;
  try {
    list = (await api('GET', '/api/calendar/sources')).sources;
  } catch (e) {
    showError(box, e);
    return;
  }
  const last = (s, name) => el('p', { class: 'last' }, name ? el('b', {}, name + ': ') : null, s.last_import
    ? `letzter Import ${formatDateTime(s.last_import.at)} von ${s.last_import.by}, `
      + `${s.last_import.created + s.last_import.updated + s.last_import.unchanged + s.last_import.merged} Turniere`
      + (s.last_import.list_date ? `, Stand der Liste ${formatDate(s.last_import.list_date)}` : '')
    : 'noch kein Import');
  const dbv = list.find((s) => s.key === 'dbv') || { key: 'dbv', last_import: null };
  clear(box).append(
    el('section', { class: 'panel cal-source' }, el('h2', {}, 'DBV-Turnierkalender'),
      el('ol', {},
        el('li', {}, el('a', { href: 'https://turniere.badminton.de/', target: '_blank', rel: 'noopener noreferrer' }, 'turniere.badminton.de'), ' öffnen'),
        el('li', {}, 'Jahr und Filter wählen, dann „Download Liste“'),
        el('li', {}, 'Datei unverändert hier hochladen')),
      el('p', { class: 'hint' }, 'Der voreingestellte JWS-Kalender enthält keine Turniere des BVBB. Dafür den großen Turnierkalender wählen und ein zweites Mal exportieren.'),
      last(dbv)),
    el('section', { class: 'panel cal-source' }, el('h2', {}, 'Badminton Europe und andere Webseiten'),
      el('ol', {},
        el('li', {}, 'Liste im Format „BVBB-Turnierliste-1“ im Projekt-Chat von Claude erstellen lassen, höchstens einmal im Quartal'),
        el('li', {}, 'Datei unverändert hier hochladen')),
      list.filter((s) => s.key !== 'dbv').map((s) => last(s, s.key === 'bec' ? 'Badminton Europe' : s.key.toUpperCase()))),
  );
}

/** Turniere ohne Altersklasse ab dem laufenden Jahr, zum Nachtragen. */
async function showNoClass(box, onSaved) {
  let events;
  try {
    const { years } = await api('GET', '/api/calendar/events');
    const lists = await Promise.all(years.filter((y) => y >= new Date().getFullYear())
      .map((y) => api('GET', '/api/calendar/events?year=' + y)));
    events = lists.flatMap((l) => l.events).filter((e) => !e.classes.length);
  } catch (e) {
    showError(box, e);
    return;
  }
  clear(box);
  if (!events.length) return;
  box.append(el('section', { class: 'panel' }, el('h2', {}, `Altersklasse fehlt (${events.length})`),
    el('p', { class: 'hint' }, 'Diese Turniere passen zu keinem Athleten, bis eine Altersklasse eingetragen ist.'),
    el('div', { class: 'sc' }, el('table', {},
      el('thead', {}, el('tr', {}, ['Termin', 'Name', 'Ort', 'AK', 'Meldeschluss', ''].map((h) => el('th', {}, h)))),
      el('tbody', {}, events.map((e) => eventRow(e, true, onSaved)))))));
}

/** Vorschau (on.apply gesetzt) oder Ergebnis nach dem Übernehmen. decisions wird durch die Schaltflächen gefüllt. */
function preview(file, res, decisions, note, on) {
  const c = res.counts;
  const dbv = res.source === 'dbv';
  const suspects = on.apply ? res.items.filter((i) => i.result === 'suspect') : [];
  const items = res.items;

  const tbody = el('tbody');
  const chips = FILTERS.map(([text, test]) => {
    const n = items.filter(test).length;
    return el('button', { type: 'button', class: 'chip', disabled: !n, 'aria-pressed': 'false', onclick: () => show(text) }, `${text} (${n})`);
  });
  const show = (text) => {
    FILTERS.forEach(([t], i) => chips[i].setAttribute('aria-pressed', String(t === text)));
    const test = FILTERS.find(([t]) => t === text)[1];
    clear(tbody).append(...items.filter(test).map((i) => el('tr', {},
      el('td', { class: 'num' }, String(i.line)),
      el('td', { class: 'nowrap' }, formatTerm(i.start_date, i.end_date)),
      el('td', {}, i.title),
      el('td', {}, i.place || '–'),
      el('td', {}, i.classes.join(', ') || '–'),
      el('td', {}, i.result === 'skipped'
        ? (i.reason === 'duplicate_in_file' ? 'doppelt in der Datei' : 'nicht für die Turnierplanung')
        : RESULT_TEXT[i.result] || i.result,
      i.changes.map((ch) => el('small', { class: 'sub cal-change' }, changeText(ch)))))));
  };

  let busy = false; // während des Speicherns ist alles gesperrt
  const open = el('span', { class: 'cal-open', role: 'status' });
  const applyButton = on.apply ? el('button', { type: 'button', class: 'p', onclick: async () => {
    if (busy) return;
    busy = true;
    update();
    try {
      await on.apply();
    } catch {
      busy = false;
      update();
    }
  } }, 'Übernehmen') : null;
  const cancelButton = el('button', { type: 'button', onclick: on.cancel }, on.apply ? 'Abbrechen' : 'Schließen');

  // Mögliche Dubletten: beide Turniere nebeneinander, je Treffer eine Schaltfläche.
  const redraw = []; // Zustand der Schaltflächen nach jeder Entscheidung
  const update = () => {
    for (const fn of redraw) fn();
    const left = suspects.filter((i) => !decisions.has(i.line)).length;
    open.textContent = busy ? 'Wird gespeichert …' : left ? (left === 1 ? 'Noch 1 Entscheidung offen' : `Noch ${left} Entscheidungen offen`) : '';
    if (applyButton) applyButton.disabled = busy || left > 0;
    cancelButton.disabled = busy;
  };
  const choice = (item, decision, text) => {
    const hint = el('small', { class: 'sub' });
    const same = (d) => !!d && d.action === decision.action && d.event_id === decision.event_id;
    const button = el('button', { type: 'button', onclick: () => {
      decisions.set(item.line, { ...decision, seen: item.suspects.map((s) => s.event_id) });
      update();
    } }, text);
    redraw.push(() => {
      button.setAttribute('aria-pressed', String(same(decisions.get(item.line))));
      // Ein Turnier der App kann nur zu einer Zeile der Datei gehören.
      const taken = decision.action === 'merge'
        && [...decisions].find(([line, d]) => line !== item.line && d.action === 'merge' && d.event_id === decision.event_id);
      button.disabled = busy || !!taken;
      hint.textContent = taken ? `schon Zeile ${taken[0]} zugeordnet` : '';
    });
    return [button, hint];
  };
  const card = (head, title, rows, button) => el('div', { class: 'cal-card' }, el('small', { class: 'sub' }, head), el('b', {}, title),
    rows.filter(Boolean).map((r) => el('span', {}, r)), button);
  const dups = suspects.map((i) => el('div', { class: 'cal-dup', role: 'group', 'aria-label': 'Mögliche Dublette: ' + i.title },
    card(`In der Datei, Zeile ${i.line}`, i.title, [formatTerm(i.start_date, i.end_date), i.place || 'Ort offen', i.classes.join(', ')],
      choice(i, { action: 'new' }, 'ist ein anderes Turnier')),
    i.suspects.map((s) => card('Schon in der App', s.title, ['ab ' + formatDate(s.start_date), s.place || 'Ort offen'],
      choice(i, { action: 'merge', event_id: s.event_id }, 'ist dasselbe Turnier')))));

  const stat = (n, text) => el('span', {}, el('b', {}, String(n)), ' ' + text);
  const list = (title, texts, hint = null) => (texts.length
    ? el('details', {}, el('summary', {}, `${title} (${texts.length})`), hint ? el('p', { class: 'hint' }, hint) : null,
      el('ul', {}, texts.map((t) => el('li', {}, t)))) : null);
  const issues = res.issues.map((i) => `Zeile ${i.line}: ` + (ISSUE_TEXT[i.code] ? ISSUE_TEXT[i.code](i.detail) : `${i.code} ${i.detail}`));

  const panel = el('section', { class: 'panel' },
    el('h2', {}, on.apply ? `Vorschau: ${file} (noch nicht gespeichert)` : `Import übernommen: ${file}`),
    note ? el('p', { class: 'warn' }, note) : null,
    el('p', {}, dbv ? `Erkannt: ${res.format}`
      : `Erkannt: ${res.format}, Quelle ${res.source.toUpperCase()}` + (res.list_date ? `, Stand ${formatDate(res.list_date)}` : '')),
    on.apply && res.source_is_new ? el('p', { class: 'warn' }, `Neue Quelle „${res.source.toUpperCase()}“: Bitte prüfen, ob das Kürzel stimmt.`) : null,
    el('div', { class: 'stats' }, stat(c.new, 'neu'), stat(c.updated, 'geändert'), stat(c.unchanged, 'unverändert'),
      on.apply ? stat(c.suspect, 'zu prüfen') : null, stat(c.skipped, 'übersprungen'), c.merged ? stat(c.merged, 'zusammengeführt') : null),
    dups.length ? [el('h3', {}, 'Ist das dasselbe Turnier?'), dups] : null,
    list('Hinweise zur Datei', issues),
    list('Fehlen in dieser Datei', res.missing.map((m) => `${formatDate(m.start_date)} ${m.title}`),
      'Diese Turniere derselben Quelle bleiben unverändert in der App. Vielleicht wurden sie gestrichen, umbenannt'
      + (res.issues.some((i) => i.code === 'broken_row') ? ' oder stehen in einer nicht lesbaren Zeile.' : '.')),
    list('Unbekannte Spalten, nicht übernommen', res.unknown_columns),
    el('div', { class: 'chips' }, chips),
    el('div', { class: 'sc' }, el('table', { class: 'cal-items' },
      el('thead', {}, el('tr', {}, ['Zeile', 'Termin', 'Name', 'Ort', 'AK', 'Ergebnis'].map((h) => el('th', {}, h)))), tbody)),
    el('p', { class: 'msg err cal-apply-error', hidden: true }),
    el('div', { class: 'actions' }, open, cancelButton, applyButton));
  show('alle');
  update();
  return panel;
}
