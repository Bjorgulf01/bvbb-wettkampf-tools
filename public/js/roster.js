// Kaderliste: Tabelle, Bearbeiten, Import mit Vorschau, Datenprüfung, Export; Reiter „Vereine“.
// Die Spalten entstehen aus den Schlüsseln der Antwort von GET /api/players: Was der Server nicht
// liefert (weil die Rolle es nicht lesen darf), gibt es hier nicht. Bearbeiten nur für Felder, die die
// Antwort enthält und die laut GET /api/me schreibbar sind.
import { api, query, errorText, ApiError } from './api.js';
import { el, clear, flash, loadXlsx } from './dom.js';
import { PlayerPanel, HEALTH_HINT, LABELS, LIGHT, LONG, display } from './roster-panel.js';
import { renderClubs } from './clubs.js';
import { renderCoaches } from './coaches.js';
import {
  MULTI_KEYS, ROSTER_STATUS_ORDER, availableViews, defaultFilters, filterOptions, filterRows, neighborId, sortRows,
  viewColumns, visibleFilterKeys,
} from './roster-view.js';

/**
 * Die 22 Spalten der Excel-Kaderliste in ihrer Reihenfolge; null: Spalte wird nicht übernommen
 * (AK und Alter: die AK berechnet der Server aus dem Jahrgang).
 */
export const COLUMN_KEYS = [
  'list_no', 'last_name', 'first_name', null, 'gender', 'roster_status', 'active', 'club_name',
  'birth_date', 'trainer_info', 'school', 'school_contact', 'training_site', null, 'sportmed_note',
  'antidoping_note', 'email1', 'email2', 'phone_player', 'phone_mother', 'phone_father', 'shirt_size',
];

/**
 * Erwartete Kopfzeile, je Spalte A bis V ein Muster für den Text ohne Leerraum in Kleinbuchstaben,
 * dazu die Anzeige für die Meldung. Alle 22 Spalten werden geprüft: Fehlt eine Spalte oder kommt eine
 * hinzu, verschieben sich sonst alle folgenden Felder, und zum Beispiel Text aus SpoMed landete in einem
 * Feld, das Trainer sehen dürfen.
 */
const HEADERS = [
  [/^nummer$/, 'Nummer'], [/^name$/, 'Name'], [/^vorname$/, 'Vorname'], [/^ak$/, 'AK'], [/^m\/w$/, 'm/w'],
  [/^kaderstatus$/, 'Kaderstatus'], [/^status$/, 'Status'], [/^verein$/, 'Verein'], [/^jg$/, 'JG'],
  [/^trainer/, 'Trainer Mail/Verein'], [/^schule/, 'Schule/Klasse/Lehrer'], [/^kontaktschul/, 'Kontakt Schulbefreiungen'],
  [/^trainingsort$/, 'Trainingsort'], [/^alter$/, 'Alter'], [/^spomed$/, 'SpoMed'], [/^antidoping$/, 'Anti Doping'],
  [/^e-?mail1/, 'email 1'], [/^e-?mail2/, 'email 2'], [/^(telefon)?spieler$/, 'Spieler'], [/^(telefon)?mutter$/, 'Mutter'],
  [/^(telefon)?vater$/, 'Vater'], [/^(t-?shirt.*)?$/, 'T-Shirt Größe oder leer'],
];

/** Anzeigereihenfolge wie in der Kaderliste. Felder, die hier fehlen, kommen ans Ende. */
const ORDER = ['list_no', 'nuliga_id', 'last_name', 'first_name', 'ak', 'gender', 'roster_status', 'active',
  'club_name', 'club_short', 'state', 'birth_year', 'birth_date', 'trainer_info', 'school', 'school_contact',
  'training_site', 'sportmed_status', 'sportmed_note', 'antidoping_status', 'antidoping_note', 'email1', 'email2',
  'phone_player', 'phone_mother', 'phone_father', 'shirt_size'];

/** Kaderstatus in fachlicher Reihenfolge; steht in roster-view.js (ohne Ringabhängigkeit) und wird hier weitergegeben. */
export { ROSTER_STATUS_ORDER };

/** Beschriftungen der Filterleiste. */
const FILTER_LABELS = { ak: 'AK', birth_year: 'Jahrgang', roster_status: 'Kaderstatus', club_name: 'Verein', gender: 'm/w', active: 'Status' };

export const ISSUE_TEXT = {
  missing_birth_year: 'Jahrgang fehlt', bad_birth_year: 'Jahrgang ungültig', missing_club: 'Verein fehlt',
  unknown_club: 'Verein nicht in der Vereinsliste', bad_gender: 'm/w fehlt oder ungültig',
  missing_roster_status: 'Kaderstatus fehlt', training_site_looks_like_ak: 'Trainingsort enthält eine AK',
  duplicate_name: 'Name doppelt',
};

const SKIP_TEXT = {
  placeholder: 'Platzhalter- oder Legendenzeile', missing_last_name: 'Name fehlt', missing_first_name: 'Vorname fehlt',
  invalid: 'ungültige Werte', duplicate_in_file: 'Name doppelt in der Datei (die erste Zeile zählt)',
  ambiguous_match: 'Name in der Datenbank mehrfach vorhanden, nicht zugeordnet',
};

/** Geöffnete Spielerliste, damit ein Seitenwechsel bei ungespeicherten Änderungen nachfragen kann. */
let activeView = null;

/** true, wenn die Kaderliste verlassen werden darf (fragt bei ungespeicherten Änderungen in der Seitenleiste). */
export function confirmLeaveRoster() {
  if (!activeView || !activeView.sidePanel || !activeView.root.isConnected) return true;
  if (!activeView.sidePanel.confirmLeave()) return false;
  activeView.sidePanel.destroy();
  activeView = null;
  return true;
}

// Neu laden oder Fenster schließen: der Browser fragt selbst (eigener Text ist dort nicht möglich).
window.addEventListener('beforeunload', (e) => {
  if (activeView?.root.isConnected && activeView.sidePanel?.isDirty()) e.preventDefault();
});

export function renderRoster(root, sess, tab) {
  clear(root);
  activeView?.sidePanel?.destroy();
  activeView = null;
  root.append(el('nav', { class: 'tabs', 'aria-label': 'Ansicht' },
    el('button', { type: 'button', 'aria-selected': String(tab === 'players'), onclick: () => { location.hash = '#/kader'; } }, 'Spieler'),
    sess.can('clubs') ? el('button', { type: 'button', 'aria-selected': String(tab === 'clubs'), onclick: () => { location.hash = '#/kader/vereine'; } }, 'Vereine') : null,
    sess.can('coaches') ? el('button', { type: 'button', 'aria-selected': String(tab === 'coaches'), onclick: () => { location.hash = '#/kader/betreuer'; } }, 'Betreuer') : null,
  ));
  const body = el('div');
  root.append(body);
  if (tab === 'clubs' && sess.can('clubs')) renderClubs(body, sess);
  else if (tab === 'coaches' && sess.can('coaches')) renderCoaches(body, sess);
  else {
    activeView = new PlayersView(body, sess);
    activeView.load();
  }
}

class PlayersView {
  constructor(root, sess) {
    this.root = root;
    this.sess = sess;
    this.year = new Date().getFullYear();
    this.rows = [];
    // Ansicht bleibt erhalten, solange die Seite offen ist (auch nach dem Speichern); nicht dauerhaft gespeichert.
    this.filters = defaultFilters();
    this.sortKey = 'last_name';
    this.sortDir = 'asc';
    this.highlight = null;
    this.selected = null; // in der Seitenleiste geöffneter Spieler
    this.view = 'overview';
    this.scrollToId = null; // einmal zu dieser Zeile scrollen (nach Speichern oder Sprung), danach nicht mehr
    this.writable = new Set(sess.me.write_fields || []);
  }

  async load() {
    try {
      const res = await api('GET', '/api/players' + query({ year: this.year }));
      this.rows = res.players;
    } catch (e) {
      if (e instanceof ApiError && e.status === 401) return;
      clear(this.root).append(el('p', { class: 'msg err' }, errorText(e)));
      return;
    }
    this.render();
  }

  columns() {
    const keys = [];
    for (const r of this.rows) for (const k of Object.keys(r)) if (k !== 'id' && !keys.includes(k)) keys.push(k);
    const rank = (k) => (ORDER.includes(k) ? ORDER.indexOf(k) : ORDER.length);
    return keys.sort((a, b) => rank(a) - rank(b));
  }

  /** Angezeigte Zeilen: gefiltert, dann sortiert (Tabelle und Export). */
  visibleRows() {
    return sortRows(filterRows(this.rows, this.filters), this.sortKey, this.sortDir);
  }

  /** Filterleiste: Suche, Klick-Filter für AK und Kaderstatus, Umschalter für den Status, sonst Auswahllisten. */
  filterBar() {
    this.sync = {}; // je Filter: Bedienelement aus this.filters nachziehen
    const changed = () => this.renderTable();
    const search = el('input', { type: 'search', placeholder: 'Name oder Vorname', value: this.filters.search,
      oninput: (e) => { this.filters.search = e.target.value; changed(); } });
    this.sync.search = () => { search.value = this.filters.search; };
    const bar = el('div', { class: 'filters', role: 'search' },
      el('label', { dataset: { filter: 'search' } }, 'Suche', search));
    for (const key of visibleFilterKeys(this.rows)) {
      if (MULTI_KEYS.includes(key) || key === 'active') bar.append(this.chipGroup(key, changed));
      else bar.append(this.selectFilter(key, changed));
    }
    bar.append(el('button', { type: 'button', class: 'reset', onclick: () => { this.setFilters(defaultFilters()); } }, 'Filter zurücksetzen'));
    return bar;
  }

  /** Gruppe von Schaltflächen: Mehrfachauswahl (AK, Kaderstatus) oder Umschalter aktiv | passiv | alle. */
  chipGroup(key, changed) {
    const multi = MULTI_KEYS.includes(key);
    let opts = multi ? filterOptions(this.rows, key)
      : [{ value: 'true', label: 'aktiv' }, { value: 'false', label: 'passiv' }, { value: '', label: 'alle' }];
    if (multi) { // gesetzte Werte, die nicht mehr vorkommen, bleiben wählbar
      for (const v of this.filters[key]) if (!opts.some((o) => o.value === v)) opts = [...opts, { value: v, label: v }];
    }
    const isOn = (v) => (multi ? this.filters[key].includes(v) : this.filters[key] === v);
    const buttons = opts.map((o) => el('button', {
      type: 'button', class: 'chip', dataset: { value: o.value }, 'aria-pressed': String(isOn(o.value)),
      onclick: () => {
        if (multi) {
          const cur = this.filters[key];
          this.filters[key] = cur.includes(o.value) ? cur.filter((x) => x !== o.value) : [...cur, o.value];
        } else {
          this.filters[key] = o.value;
        }
        this.sync[key]();
        changed();
      },
    }, o.label));
    this.sync[key] = () => { for (const b of buttons) b.setAttribute('aria-pressed', String(isOn(b.dataset.value))); };
    return el('div', { class: 'chips', role: 'group', 'aria-label': FILTER_LABELS[key], dataset: { filter: key } },
      el('span', { class: 'chips-label', 'aria-hidden': 'true' }, FILTER_LABELS[key]), buttons);
  }

  /** Auswahlliste mit den vorkommenden Werten, dazu „alle“. */
  selectFilter(key, changed) {
    const opts = filterOptions(this.rows, key);
    const current = this.filters[key];
    if (current !== '' && !opts.some((o) => o.value === current)) opts.push({ value: current, label: current });
    const sel = el('select', { onchange: (e) => { this.filters[key] = e.target.value; changed(); } },
      el('option', { value: '' }, 'alle'),
      opts.map((o) => el('option', { value: o.value }, o.label)));
    sel.value = current;
    this.sync[key] = () => { sel.value = this.filters[key] ?? ''; };
    return el('label', { dataset: { filter: key } }, FILTER_LABELS[key], sel);
  }

  /** Filter setzen und die Bedienelemente nachziehen (ohne den Bereich darüber neu aufzubauen). */
  setFilters(filters) {
    this.filters = filters;
    for (const fn of Object.values(this.sync || {})) fn();
    this.renderTable();
  }

  sortBy(key) {
    if (this.sortKey === key) this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc';
    else { this.sortKey = key; this.sortDir = 'asc'; }
    this.renderTable();
    // Der Kopf wird neu aufgebaut: Fokus zurück auf die Schaltfläche, damit Enter die Richtung dreht.
    this.tableBox.querySelector('th[aria-sort] button.sort')?.focus();
  }

  /** Reiterleiste der Ansichten; ohne Reiterleiste, wenn es nur eine Ansicht gibt. */
  viewTabs(views) {
    if (views.length < 2) return null;
    const buttons = views.map((v) => el('button', {
      type: 'button', dataset: { view: v.key }, 'aria-pressed': String(v.key === this.view),
      onclick: () => {
        this.view = v.key;
        for (const b of buttons) b.setAttribute('aria-pressed', String(b.dataset.view === this.view));
        this.renderTable();
      },
    }, v.label));
    return el('nav', { class: 'views', 'aria-label': 'Ansicht' }, buttons);
  }

  render() {
    clear(this.root);
    const cols = this.columns();
    const canEdit = this.writable.size > 0;
    const views = availableViews(cols);
    if (!views.some((v) => v.key === this.view)) this.view = views[0]?.key ?? 'overview';
    const yearSel = el('select', { 'aria-label': 'Jahr', onchange: (e) => {
      if (!this.sidePanel.confirmLeave()) { e.target.value = String(this.year); return; }
      this.year = Number(e.target.value);
      this.load();
    } },
      [-1, 0, 1, 2].map((d) => {
        const y = new Date().getFullYear() + d;
        return el('option', { value: String(y), selected: y === this.year }, String(y));
      }));
    this.countNode = el('span', { class: 'count', 'aria-live': 'polite' });
    this.root.append(el('div', { class: 'rhead' },
      el('h1', {}, 'Spieler'),
      this.countNode,
      el('div', { class: 'ractions' },
        el('label', {}, 'Jahr', yearSel),
        this.sess.canImport() ? el('button', { type: 'button', onclick: () => this.pickImport() }, 'Import') : null,
        this.sess.canImport() ? el('button', { type: 'button', onclick: () => this.showIssues() }, 'Datenprüfung') : null,
        el('button', { type: 'button', onclick: () => this.export() }, 'Export'),
        canEdit && this.writable.has('last_name') && this.writable.has('first_name')
          ? el('button', { type: 'button', class: 'p', onclick: () => this.openPanel(null) }, 'Neuer Spieler') : null),
    ));
    this.panel = el('div');
    this.root.append(this.panel);
    this.tableBox = el('div', { class: 'sc' });
    this.side = el('aside', { class: 'side', hidden: true, 'aria-label': 'Spieler' });
    this.sidePanel?.destroy();
    this.sidePanel = new PlayerPanel(this.side, {
      writable: this.writable,
      order: ORDER,
      onSaved: (id) => this.saved(id),
      onNavigate: (id, which) => this.openPanel(id, which),
      onClose: () => this.closePanel(),
    });
    this.root.append(el('div', { class: 'rcard' },
      this.viewTabs(views),
      this.rows.length ? this.filterBar() : null,
      el('div', { class: 'rbody' }, this.tableBox, this.side)));
    // Nach dem Neuladen (Speichern, Jahr) bleibt der geöffnete Spieler offen, sofern es ihn noch gibt.
    const open = this.rows.find((r) => r.id === this.selected);
    if (open) this.sidePanel.show(open, cols);
    else this.selected = null;
    this.renderTable();
  }

  /** Spaltenkopf als Schaltfläche; ▲ ▼ und aria-sort zeigen die Sortierung. Name und Vorname bleiben stehen. */
  head(c) {
    const active = this.sortKey === c;
    const asc = this.sortDir === 'asc';
    return el('th', { scope: 'col', class: stickClass(c) || null, 'aria-sort': active ? (asc ? 'ascending' : 'descending') : null },
      el('button', { type: 'button', class: 'sort', onclick: () => this.sortBy(c) },
        LABELS[c] || c, active ? el('span', { class: 'arrow', 'aria-hidden': 'true' }, asc ? ' ▲' : ' ▼') : null));
  }

  renderTable(rows = this.visibleRows()) {
    const cols = viewColumns(this.view, this.columns());
    this.countNode.textContent = `${rows.length} von ${this.rows.length} Spielern`;
    clear(this.tableBox);
    if (!this.rows.length) {
      this.tableBox.append(el('p', { class: 'msg' }, 'Keine Spieler vorhanden.'));
      return;
    }
    const table = el('table', { class: 'roster' },
      el('thead', {}, el('tr', {}, cols.map((c) => this.head(c)))),
      el('tbody', {}, rows.map((r) => el('tr', {
        id: 'p' + r.id,
        dataset: { id: String(r.id) },
        class: [r.id === this.highlight ? 'hl' : '', r.id === this.selected ? 'sel' : '', r.active === false ? 'passive' : '']
          .join(' ').trim() || null,
        onclick: () => this.openPanel(r.id),
      },
      cols.map((c) => this.cell(c, r[c]))))),
    );
    this.tableBox.append(table);
    if (this.selected !== null && this.sidePanel.isOpen()) {
      this.sidePanel.setNav(neighborId(rows, this.selected, -1), neighborId(rows, this.selected, 1));
    }
    if (this.scrollToId) {
      document.getElementById('p' + this.scrollToId)?.scrollIntoView({ block: 'center' });
      this.scrollToId = null;
    }
  }

  cell(key, v) {
    if (key === 'last_name') {
      // Für die Tastatur: der Name öffnet die Seitenleiste (der Klick geht über die Zeile).
      return el('td', { class: stickClass(key) }, el('button', { type: 'button', class: 'name' }, display(key, v)));
    }
    if (key.endsWith('_status') && LIGHT[v]) {
      const [sym, text] = LIGHT[v];
      return el('td', { title: text }, el('span', { class: 'light ' + v, 'aria-hidden': 'true' }, sym), ' ', text);
    }
    if (key === 'roster_status' && v) return el('td', {}, el('span', { class: 'ks ' + v }, v));
    const cls = [stickClass(key), LONG.includes(key) ? 'wrap' : (typeof v === 'number' ? 'num' : '')].join(' ').trim() || null;
    return el('td', { class: cls }, display(key, v));
  }

  /** Öffnet einen Spieler (id) oder „Neuer Spieler“ (null) in der Seitenleiste; fragt bei ungespeicherten Änderungen. */
  openPanel(id, focus = 'title') {
    const row = id === null ? null : this.rows.find((r) => r.id === id);
    if (id !== null && !row) return;
    if (id !== null && this.sidePanel.isOpen() && this.sidePanel.currentId === id) return;
    if (!this.sidePanel.confirmLeave()) return;
    this.selected = id;
    this.sidePanel.show(row, this.columns());
    this.renderTable();
    this.sidePanel.focus(focus); // nach renderTable: erst dann sind Vorheriger und Nächster freigegeben
  }

  closePanel() {
    if (!this.sidePanel.confirmLeave()) return;
    const id = this.sidePanel.currentId;
    this.sidePanel.close();
    this.selected = null;
    this.renderTable();
    if (id !== null) document.querySelector(`#p${id} button.name`)?.focus(); // Fokus zurück in die Tabelle
  }

  /** Nach dem Speichern: neu laden, Spieler bleibt offen und hervorgehoben, Filter und Sortierung bleiben. */
  async saved(id) {
    this.selected = id;
    this.highlight = id;
    this.scrollToId = id;
    await this.load();
    this.sidePanel.setSaved();
    this.sidePanel.focus('title');
    flash('Gespeichert.');
  }

  // ---------- Import ----------

  pickImport() {
    const input = el('input', { type: 'file', accept: '.xlsx,.xls,.xlsm', hidden: true });
    input.addEventListener('change', () => { if (input.files[0]) this.readFile(input.files[0]); input.remove(); });
    document.body.append(input);
    input.click();
  }

  async readFile(file) {
    let parsed;
    try {
      const XLSX = await loadXlsx();
      const wb = XLSX.read(await file.arrayBuffer(), { type: 'array', cellDates: false });
      parsed = parseRoster(XLSX, wb);
    } catch (e) {
      this.showPanel(el('p', { class: 'msg err' }, 'Die Datei konnte nicht gelesen werden: ' + e.message));
      return;
    }
    if (parsed.error) {
      this.showPanel(el('p', { class: 'msg err' }, parsed.error));
      return;
    }
    let preview;
    try {
      preview = await api('POST', '/api/players/import', { rows: parsed.rows, dry_run: true, year: this.year });
    } catch (e) {
      this.showPanel(el('p', { class: 'msg err' }, errorText(e)));
      return;
    }
    this.showPreview(file.name, parsed, preview);
  }

  showPreview(name, parsed, res, applied = false) {
    const excelRow = (n) => parsed.excelRows[n - 1];
    const who = (n) => {
      const r = parsed.rows[n - 1] || {};
      return [r.last_name, r.first_name].filter((x) => typeof x === 'string' && x.trim()).join(', ');
    };
    const box = el('section', { class: 'panel' },
      el('h2', {}, applied ? `Import übernommen: ${name}` : `Vorschau Import: ${name} (noch nicht gespeichert)`),
      el('p', { class: 'warn' }, 'SpoMed und Anti Doping: ' + HEALTH_HINT),
      el('div', { class: 'stats' },
        el('span', {}, el('b', {}, String(res.create)), applied ? ' angelegt' : ' neu'),
        el('span', {}, el('b', {}, String(res.update)), applied ? ' zugeordnet und aktualisiert' : ' vorhanden (werden aktualisiert)'),
        el('span', {}, el('b', {}, String(res.skipped.length)), ' übersprungen')),
      res.skipped.length ? [el('h3', {}, 'Übersprungene Zeilen'), el('ul', {}, res.skipped.map((s) => el('li', {},
        `Excel-Zeile ${excelRow(s.row)}`, who(s.row) ? ` (${who(s.row)})` : '', ': ', SKIP_TEXT[s.reason] || s.reason,
        s.fields ? ' – ' + s.fields.map((f) => LABELS[f] || f).join(', ') : '')))] : null,
      issuesList(res.issues, null),
      el('div', { class: 'actions' },
        el('button', { type: 'button', onclick: () => clear(this.panel) }, applied ? 'Schließen' : 'Abbrechen'),
        applied ? null : el('button', { type: 'button', class: 'p', onclick: async (e) => {
          if (!this.sidePanel.confirmLeave()) return; // das Neuladen verwürfe ungespeicherte Änderungen
          e.target.disabled = true;
          try {
            const done = await api('POST', '/api/players/import', { rows: parsed.rows, dry_run: false, year: this.year });
            flash('Import übernommen.');
            await this.load();
            this.showPreview(name, parsed, done, true);
          } catch (err) {
            e.target.disabled = false;
            flash(errorText(err), 'err');
          }
        } }, 'Übernehmen')));
    this.showPanel(box);
  }

  showPanel(node) {
    clear(this.panel).append(node);
    this.panel.scrollIntoView({ block: 'start' });
  }

  // ---------- Datenprüfung ----------

  async showIssues() {
    let res;
    try {
      res = await api('GET', '/api/players/issues' + query({ year: this.year }));
    } catch (e) {
      flash(errorText(e), 'err');
      return;
    }
    this.showPanel(el('section', { class: 'panel' },
      el('h2', {}, `Datenprüfung ${this.year}: ${res.issues.length} Befunde`),
      issuesList(res.issues, (id) => this.jumpTo(id)),
      el('div', { class: 'actions' }, el('button', { type: 'button', onclick: () => clear(this.panel) }, 'Schließen'))));
  }

  /** Springt zum Spieler eines Befunds: alle Filter auf „alle“ (auch passive), damit er sichtbar ist. */
  jumpTo(id) {
    this.highlight = id;
    this.scrollToId = id;
    this.setFilters({ ...defaultFilters(), active: '' });
    this.openPanel(id);
  }

  // ---------- Export ----------

  /** Export der aktuellen Ansicht: sichtbare Spalten, gefilterte Zeilen, aktuelle Sortierung. */
  async export(cols = this.columns()) {
    try {
      const XLSX = await loadXlsx();
      const aoa = [cols.map((c) => LABELS[c] || c)];
      for (const r of this.visibleRows()) {
        aoa.push(cols.map((c) => {
          const v = r[c];
          if (c.endsWith('_status') && LIGHT[v]) return LIGHT[v][1];
          if (typeof v === 'number') return v;
          return display(c, v);
        }));
      }
      const wb = XLSX.utils.book_new();
      XLSX.utils.book_append_sheet(wb, XLSX.utils.aoa_to_sheet(aoa), 'Kaderliste');
      const d = new Date();
      const stamp = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
      XLSX.writeFile(wb, `Kaderliste_${stamp}.xlsx`);
    } catch (e) {
      flash('Export fehlgeschlagen: ' + e.message, 'err');
    }
  }
}

/** Liste der Befunde; mit onPick werden Namen zu Schaltflächen, die zum Spieler springen. */
function issuesList(issues, onPick) {
  if (!issues.length) return el('p', {}, 'Keine Befunde.');
  return [el('h3', {}, 'Befunde der Datenprüfung'), el('ul', {}, issues.map((i) => el('li', {},
    onPick && i.id ? el('button', { type: 'button', class: 'link', onclick: () => onPick(i.id) }, i.player) : i.player,
    ': ', ISSUE_TEXT[i.code] || i.code, i.detail ? ` (${i.detail})` : '')))];
}

/**
 * Liest das erste Blatt mit der Kopfzeile der Kaderliste (in den ersten zehn Zeilen), prüft alle 22 Spalten und ordnet jede Zeile
 * nach COLUMN_KEYS zu. Zellwerte bleiben roh (Zahl, Text); JG kommt als Excel-Seriennummer oder
 * Text, nie als JavaScript-Datum (der Server deutet sie, ohne dass die Zeitzone den Tag verschiebt).
 */
export function parseRoster(XLSX, wb) {
  if (wb.Workbook && wb.Workbook.WBProps && wb.Workbook.WBProps.date1904) {
    return { error: 'Die Datei nutzt das Datumssystem 1904 (ältere Mac-Excel-Dateien). Bitte in Excel auf das Datumssystem 1900 umstellen und neu speichern.' };
  }
  let firstError = null;
  for (const name of wb.SheetNames) {
    const res = parseSheet(XLSX, wb.Sheets[name]);
    if (!res.error) return res;
    if (!firstError || res.headerSeen) firstError = res;
    if (res.headerSeen) break;
  }
  return firstError || { error: 'Die Datei enthält kein Blatt.' };
}

const colName = (c) => String.fromCharCode(65 + c);
const headerNorm = (v) => (v === null || v === undefined ? '' : String(v)).replace(/\s+/g, '').toLowerCase();

function parseSheet(XLSX, sheet) {
  if (!sheet || !sheet['!ref']) return { error: 'Das Blatt ist leer.' };
  // Immer ab A1 lesen, damit Spalten- und Zeilennummern denen in Excel entsprechen.
  const end = XLSX.utils.decode_range(sheet['!ref']).e;
  const all = XLSX.utils.sheet_to_json(sheet, { header: 1, raw: true, defval: null, blankrows: true,
    range: { s: { r: 0, c: 0 }, e: end } });
  const headerIdx = all.slice(0, 10).findIndex((r) => headerNorm(r[1]) === 'name' && headerNorm(r[2]) === 'vorname');
  if (headerIdx < 0) {
    return { error: 'Kopfzeile der Kaderliste nicht gefunden: In den ersten zehn Zeilen braucht Spalte B „Name“ und Spalte C „Vorname“.' };
  }
  const head = all[headerIdx];
  const wrong = [];
  HEADERS.forEach(([re, label], c) => {
    if (!re.test(headerNorm(head[c]))) wrong.push(`${colName(c)}: „${head[c] ?? ''}“ statt „${label}“`);
  });
  for (let c = HEADERS.length; c < head.length; c++) {
    if (headerNorm(head[c]) !== '') wrong.push(`${colName(c)}: zusätzliche Spalte „${head[c]}“`);
  }
  if (wrong.length) {
    return { headerSeen: true, error: `Die Spalten in Zeile ${headerIdx + 1} passen nicht zur Kaderliste (A bis V). `
      + 'Nichts wurde gesendet. Abweichungen: ' + wrong.join('; ') };
  }
  const rows = [];
  const excelRows = [];
  all.slice(headerIdx + 1).forEach((r, i) => {
    const row = {};
    let filled = false;
    COLUMN_KEYS.forEach((key, c) => {
      if (!key) return;
      let v = r[c] === undefined ? null : r[c];
      if (typeof v === 'string' && v.trim() === '') v = null;
      if (typeof v === 'boolean') v = v ? 'ja' : 'nein';
      if (v !== null) filled = true;
      row[key] = v;
    });
    if (filled) {
      rows.push(row);
      excelRows.push(headerIdx + 2 + i);
    }
  });
  if (!rows.length) return { error: 'Die Datei enthält unter der Kopfzeile keine Daten.' };
  return { rows, excelRows };
}

/** Name und Vorname bleiben beim waagerechten Scrollen stehen. */
function stickClass(key) {
  if (key === 'last_name') return 'stick';
  if (key === 'first_name') return 'stick stick2';
  return '';
}

