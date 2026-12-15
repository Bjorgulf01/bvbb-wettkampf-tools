// Seitenleiste der Kaderliste: einen Spieler lesen und bearbeiten oder einen neuen anlegen.
// Gezeigt wird nur, was die Antwort von GET /api/players enthält; bearbeitbar ist nur, was laut
// GET /api/me schreibbar ist (writable). Dazu die Beschriftungen und Hilfen für Anzeige und Eingabe,
// die auch roster.js (Tabelle, Export) nutzt.
import { api, errorText } from './api.js';
import { el, clear, formatDate } from './dom.js';
import { ROSTER_STATUS_ORDER, panelSections } from './roster-view.js';

export const LABELS = {
  list_no: 'Nummer', nuliga_id: 'nuLiga-ID', last_name: 'Name', first_name: 'Vorname', ak: 'AK', gender: 'm/w',
  roster_status: 'Kaderstatus', active: 'Status', club_name: 'Verein', club_short: 'Kürzel', state: 'Bundesland',
  birth_year: 'Jahrgang', birth_date: 'Geburtstag', trainer_info: 'Trainer Mail/Verein', school: 'Schule/Klasse/Lehrer',
  school_contact: 'Kontakt Schulbefreiungen', training_site: 'Trainingsort', sportmed_status: 'SpoMed (Ampel)',
  sportmed_note: 'SpoMed', antidoping_status: 'Anti Doping (Ampel)', antidoping_note: 'Anti Doping',
  email1: 'E-Mail 1', email2: 'E-Mail 2', phone_player: 'Telefon Spieler', phone_mother: 'Telefon Mutter',
  phone_father: 'Telefon Vater', shirt_size: 'T-Shirt-Größe',
};

export const LIGHT = { done: ['●', 'erledigt'], scheduled: ['●', 'terminiert'], open: ['●', 'offen'], unclear: ['?', 'unklar'] };
export const LONG = ['trainer_info', 'school_contact', 'sportmed_note', 'antidoping_note'];
const HEALTH_NOTES = ['sportmed_note', 'antidoping_note'];
export const HEALTH_HINT = 'Nur Datum und Status eintragen, keine Befunde oder medizinischen Angaben.';
const BIRTH_YEAR_HINT = 'wird aus dem Geburtstag übernommen';
const LEAVE_QUESTION = 'Änderungen verwerfen?';

export function display(key, v) {
  if (v === null || v === undefined) return '';
  if (key === 'active') return v ? 'aktiv' : 'passiv';
  if (key === 'birth_date') return formatDate(v);
  if (key.endsWith('_status')) return LIGHT[v] ? LIGHT[v][1] : String(v);
  return String(v);
}

function inputFor(key, v) {
  if (key === 'active') return el('select', {}, el('option', { value: '1', selected: v !== false }, 'aktiv'),
    el('option', { value: '0', selected: v === false }, 'passiv'));
  if (key === 'gender') return select(['', 'm', 'w'], v);
  if (key === 'roster_status') return select(['', ...ROSTER_STATUS_ORDER], v);
  if (key === 'birth_date') return el('input', { type: 'date', value: v || '' });
  if (key === 'list_no' || key === 'birth_year') return el('input', { type: 'text', inputmode: 'numeric', value: v ?? '' });
  if (key === 'nuliga_id') return el('input', { type: 'text', placeholder: '08-000000', maxlength: '9', value: v ?? '' });
  if (LONG.includes(key)) return el('textarea', { rows: '3', maxlength: HEALTH_NOTES.includes(key) ? '200' : null, value: v ?? '' });
  return el('input', { type: key.startsWith('email') ? 'email' : 'text', value: v ?? '' });
}

function select(values, v) {
  const opts = values.includes(v ?? '') ? values : [...values, v];
  return el('select', {}, opts.map((o) => el('option', { value: o, selected: (v ?? '') === o }, o === '' ? '–' : o)));
}

/** Wert aus dem Formular: leer wird null, Zahlen werden Zahlen (sonst Text, die Prüfung lehnt ihn ab). */
function readInput(key, input) {
  const raw = input.value;
  if (key === 'active') return raw === '1';
  const t = raw.trim();
  if (t === '') return null;
  if (key === 'list_no' || key === 'birth_year') return /^\d+$/.test(t) ? Number(t) : t;
  return t;
}

/** Vergleich mit dem gespeicherten Wert; Zeilenumbrüche aus Excel (\r\n) gelten wie die des Formulars (\n). */
function same(a, b) {
  const n = (v) => (typeof v === 'string' ? v.replace(/\r\n?/g, '\n') : (v ?? null));
  return n(a) === n(b);
}

/** Startwert eines Felds beim Neuanlegen. */
const initial = (k) => (k === 'active' ? true : null);

export class PlayerPanel {
  /**
   * @param {HTMLElement} aside  leere Seitenleiste (hidden)
   * @param {{writable: Set<string>, order: string[], onSaved: (id: number) => Promise<void>,
   *          onNavigate: (id: number, which: 'prev'|'next') => void, onClose: () => void}} opts
   */
  constructor(aside, opts) {
    this.aside = aside;
    this.opts = opts;
    this.row = null;
    this.isNew = false;
    this.inputs = {};
    this.currentId = null;
    // Esc schließt (über onClose, das bei Änderungen nachfragt), auch wenn der Fokus in der Tabelle steht.
    // Nicht, solange ein Dialog offen ist (zum Beispiel aus einem anderen Bereich der Seite).
    this.onKey = (e) => {
      if (e.key !== 'Escape' || !this.isOpen() || !this.aside.isConnected || document.querySelector('dialog[open]')) return;
      e.preventDefault();
      this.opts.onClose();
    };
    document.addEventListener('keydown', this.onKey);
  }

  /** Entfernt den Listener für Esc; danach wird die Leiste nicht mehr benutzt. */
  destroy() {
    document.removeEventListener('keydown', this.onKey);
  }

  /** Fokus nach dem Öffnen: 'title' (Überschrift), 'prev' oder 'next' (Schaltfläche, falls frei, sonst Überschrift). */
  focus(which) {
    const btn = which === 'prev' ? this.prevBtn : which === 'next' ? this.nextBtn : null;
    if (btn && !btn.disabled && btn.isConnected) btn.focus();
    else this.aside.querySelector('h2')?.focus();
  }

  isOpen() {
    return !this.aside.hidden;
  }

  /** Zeigt einen Spieler (row) oder ein leeres Formular für „Neuer Spieler“ (row null). */
  show(row, cols) {
    this.row = row;
    this.isNew = row === null;
    this.currentId = row ? row.id : null;
    this.inputs = {};
    const { writable } = this.opts;
    const keys = this.isNew ? this.opts.order.filter((k) => writable.has(k)) : cols;
    clear(this.aside);
    this.prevBtn = el('button', { type: 'button', disabled: true, onclick: () => this.opts.onNavigate(this.prev, 'prev') }, '‹ Vorheriger');
    this.nextBtn = el('button', { type: 'button', disabled: true, onclick: () => this.opts.onNavigate(this.next, 'next') }, 'Nächster ›');
    const sub = row ? [row.ak, row.roster_status, row.club_name ? row.club_name + (row.state ? ` (${row.state})` : '') : '']
      .filter(Boolean).join(' · ') : '';
    this.aside.append(el('div', { class: 'side-head' },
      el('div', { class: 'side-title' },
        el('h2', { tabindex: '-1' }, row ? `${row.last_name || ''}, ${row.first_name || ''}` : 'Neuer Spieler'),
        sub ? el('p', { class: 'sub' }, sub) : null),
      el('button', { type: 'button', class: 'x', 'aria-label': 'Schließen', onclick: () => this.opts.onClose() }, '✕')));
    if (row) this.aside.append(el('div', { class: 'side-nav' }, this.prevBtn, this.nextBtn));

    const body = el('div', { class: 'side-body' });
    for (const sec of panelSections(keys)) {
      const section = el('section', {}, el('h3', {}, sec.title));
      for (const k of sec.keys) {
        if (writable.has(k)) section.append(this.field(k));
        else if (!this.isNew) section.append(el('div', { class: 'ro', dataset: { field: k } },
          el('span', { class: 'lbl' }, LABELS[k] || k), el('span', {}, display(k, row[k]) || '–')));
      }
      body.append(section);
    }
    this.lockBirthYear();
    this.msg = el('p', { class: 'msg err', hidden: true });
    body.append(this.msg);
    this.aside.append(body);
    this.savedNode = el('span', { class: 'saved', 'aria-live': 'polite' });
    if (Object.keys(this.inputs).length) {
      this.aside.append(el('div', { class: 'actions side-foot' }, this.savedNode,
        el('button', { type: 'button', onclick: () => this.opts.onClose() }, 'Abbrechen'),
        this.saveBtn = el('button', { type: 'button', class: 'p', onclick: () => this.save() }, 'Speichern')));
    }
    this.aside.hidden = false;
  }

  field(k) {
    const input = inputFor(k, this.isNew ? initial(k) : this.row[k]);
    this.inputs[k] = input;
    input.addEventListener('input', () => { this.savedNode.textContent = ''; });
    const label = el('label', { dataset: { field: k } }, LABELS[k] || k, input, el('span', { class: 'fe' }));
    if (HEALTH_NOTES.includes(k)) label.append(el('span', { class: 'warn' }, HEALTH_HINT));
    return label;
  }

  /** Jahrgang gesperrt, solange ein Geburtstag eingetragen ist (der Server übernimmt das Jahr). */
  lockBirthYear() {
    const { birth_date: bd, birth_year: by } = this.inputs;
    if (!bd || !by) return;
    const hint = el('span', { class: 'hint', hidden: true }, BIRTH_YEAR_HINT);
    by.closest('label').append(hint);
    const sync = () => {
      const locked = bd.value !== '';
      by.disabled = locked;
      hint.hidden = !locked;
      if (locked) by.value = bd.value.slice(0, 4);
    };
    bd.addEventListener('input', sync);
    bd.addEventListener('change', sync);
    sync();
  }

  yearLocked() {
    return Boolean(this.inputs.birth_date && this.inputs.birth_year && this.inputs.birth_date.value !== '');
  }

  /** Geänderte Felder (beim Neuanlegen: alle, die vom Startwert abweichen). */
  changes() {
    const body = {};
    for (const [k, input] of Object.entries(this.inputs)) {
      if (k === 'birth_year' && this.yearLocked()) continue; // gesperrt: nicht mitschicken
      const v = readInput(k, input);
      if (!same(v, this.isNew ? initial(k) : this.row[k])) body[k] = v;
    }
    return body;
  }

  isDirty() {
    return this.isOpen() && Object.keys(this.changes()).length > 0;
  }

  /** true, wenn die Leiste den Spieler wechseln oder schließen darf (fragt bei ungespeicherten Änderungen). */
  confirmLeave() {
    return !this.isDirty() || window.confirm(LEAVE_QUESTION);
  }

  /** Vorheriger und Nächster in der angezeigten Liste; null schaltet die Schaltfläche ab. */
  setNav(prev, next) {
    this.prev = prev;
    this.next = next;
    if (this.prevBtn) this.prevBtn.disabled = prev === null;
    if (this.nextBtn) this.nextBtn.disabled = next === null;
  }

  setSaved() {
    if (this.savedNode) this.savedNode.textContent = 'Gespeichert.';
  }

  close() {
    this.aside.hidden = true;
    clear(this.aside);
    this.row = null;
    this.currentId = null;
    this.inputs = {};
  }

  async save() {
    if (this.saving) return; // Doppelklick: nur eine Anfrage (ein doppelter Spieler ließe sich nicht löschen)
    this.saving = true;
    if (this.saveBtn) this.saveBtn.disabled = true;
    try {
      await this.trySave();
    } finally {
      this.saving = false;
      if (this.saveBtn) this.saveBtn.disabled = false;
    }
  }

  async trySave() {
    for (const l of this.aside.querySelectorAll('label[data-field]')) {
      l.classList.remove('bad');
      l.querySelector('.fe').textContent = '';
    }
    this.msg.hidden = true;
    const body = this.isNew ? { active: true, ...this.changes() } : this.changes();
    if (!this.isNew && !Object.keys(body).length) { this.setSaved(); return; }
    let id = this.currentId;
    try {
      if (this.isNew) id = (await api('POST', '/api/players', body)).id;
      else await api('PUT', '/api/players/' + id, body);
    } catch (e) {
      for (const f of (e.body && e.body.fields) || []) {
        const l = this.aside.querySelector(`label[data-field="${CSS.escape(f)}"]`);
        if (l) { l.classList.add('bad'); l.querySelector('.fe').textContent = e.body.reason === 'duplicate' ? 'schon vergeben' : 'ungültig'; }
      }
      this.msg.textContent = errorText(e);
      this.msg.hidden = false;
      return;
    }
    await this.opts.onSaved(id);
  }
}
