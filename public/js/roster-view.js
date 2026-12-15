// Ansicht der Kaderliste: Sortieren, Filtern und die Werte der Auswahllisten als reine Funktionen
// (keine DOM-Zugriffe). Alles läuft im Browser über die schon geladene Liste; der Server liefert nur
// Felder, die die Rolle lesen darf, deshalb gibt es auch nur Filter für diese Felder.

/** Kaderstatus in fachlicher Reihenfolge (Auswahl und Sortierung). roster.js exportiert ihn weiter. */
export const ROSTER_STATUS_ORDER = ['NK1', 'NK2', 'LK', 'SK'];

/** Altersklassen in fachlicher Reihenfolge. */
const AK_ORDER = ['U09', 'U11', 'U13', 'U15', 'U17', 'U19', 'O19'];

/** Wert der Auswahl „(leer)“. */
export const EMPTY = '__empty__';

/** Filter der Leiste in ihrer Reihenfolge; die Suche kommt davor. */
export const FILTER_KEYS = ['ak', 'birth_year', 'roster_status', 'club_name', 'gender', 'active'];

const NUMERIC = ['birth_year', 'list_no'];

/** Filter mit Mehrfachauswahl (Schaltflächen): Wert ist ein Array, leer heißt „alle“, innerhalb gilt „oder“. */
export const MULTI_KEYS = ['ak', 'roster_status'];

/** Standard: alles anzeigen außer passiven Spielern. '' und [] heißen „alle“. */
export function defaultFilters() {
  return { search: '', ak: [], birth_year: '', roster_status: [], club_name: '', gender: '', active: 'true' };
}

function isEmpty(v) {
  return v === null || v === undefined || (typeof v === 'string' && v.trim() === '');
}

/** Wert einer Zeile als Wert der Auswahlliste. */
function filterValue(key, v) {
  if (isEmpty(v)) return EMPTY;
  if (key === 'active') return v ? 'true' : 'false';
  return String(v);
}

function rankIn(order, v) {
  const i = order.indexOf(v);
  return i < 0 ? order.length : i;
}

/** Vergleich zweier nicht leerer Werte einer Spalte. */
export function compareValues(key, a, b) {
  if (key === 'ak' || key === 'roster_status') {
    const order = key === 'ak' ? AK_ORDER : ROSTER_STATUS_ORDER;
    const d = rankIn(order, a) - rankIn(order, b);
    if (d !== 0) return d;
  }
  if (NUMERIC.includes(key) || (typeof a === 'number' && typeof b === 'number')) {
    const d = Number(a) - Number(b);
    if (!Number.isNaN(d) && d !== 0) return d;
  }
  if (key === 'birth_date') return String(a) < String(b) ? -1 : (String(a) > String(b) ? 1 : 0);
  if (typeof a === 'boolean' && typeof b === 'boolean') return a === b ? 0 : (a ? -1 : 1); // aktiv vor passiv
  return String(a).localeCompare(String(b), 'de', { sensitivity: 'base' });
}

const byName = (a, b) => compareValues('last_name', a.last_name ?? '', b.last_name ?? '')
  || compareValues('first_name', a.first_name ?? '', b.first_name ?? '')
  || (Number(a.id) || 0) - (Number(b.id) || 0);

/** Neue, sortierte Liste. Leere Werte stehen in beiden Richtungen am Ende; Gleichstand: Name, Vorname, id. */
export function sortRows(rows, key, dir) {
  const sign = dir === 'desc' ? -1 : 1;
  return [...rows].sort((a, b) => {
    const ea = isEmpty(a[key]);
    const eb = isEmpty(b[key]);
    if (ea !== eb) return ea ? 1 : -1;
    const d = ea ? 0 : sign * compareValues(key, a[key], b[key]);
    return d || byName(a, b);
  });
}

/** Zeilen, auf die alle gesetzten Filter zutreffen. Filter auf Schlüssel, die eine Zeile nicht hat, gelten nicht. */
export function filterRows(rows, filters) {
  const q = (filters.search || '').trim().toLocaleLowerCase('de-DE');
  return rows.filter((r) => {
    if (q && !['last_name', 'first_name'].some((k) => typeof r[k] === 'string' && r[k].toLocaleLowerCase('de-DE').includes(q))) {
      return false;
    }
    return FILTER_KEYS.every((k) => {
      const f = filters[k];
      if (f === '' || f === undefined || !(k in r)) return true;
      if (Array.isArray(f)) return f.length === 0 || f.includes(filterValue(k, r[k]));
      return filterValue(k, r[k]) === f;
    });
  });
}

/** Vorkommende Werte einer Spalte ohne „alle“, sortiert wie beim Sortieren, „(leer)“ am Ende. */
export function filterOptions(rows, key) {
  const seen = new Map();
  let hasEmpty = false;
  for (const r of rows) {
    if (!(key in r)) continue;
    if (isEmpty(r[key])) { hasEmpty = true; continue; }
    const value = filterValue(key, r[key]);
    if (!seen.has(value)) seen.set(value, r[key]);
  }
  const opts = [...seen.entries()]
    .sort(([, a], [, b]) => compareValues(key, a, b))
    .map(([value, raw]) => ({ value, label: key === 'active' ? (raw ? 'aktiv' : 'passiv') : String(raw) }));
  if (hasEmpty) opts.push({ value: EMPTY, label: '(leer)' });
  return opts;
}

/** Filter, deren Spalte in den Zeilen vorkommt (also für diese Rolle lesbar ist). */
export function visibleFilterKeys(rows) {
  return FILTER_KEYS.filter((k) => rows.some((r) => k in r));
}

// ---------- Ansichten und Seitenleiste ----------

/** Name und Vorname stehen in jeder Ansicht vorn. */
export const NAME_KEYS = ['last_name', 'first_name'];

/** Ansichten (Reiter) mit ihren Spalten; keys null: alle lesbaren Spalten in der heutigen Reihenfolge. */
export const VIEWS = [
  { key: 'overview', label: 'Übersicht', keys: ['ak', 'roster_status', 'club_name', 'club_short', 'state', 'birth_year', 'gender',
    'sportmed_status', 'antidoping_status', 'active'] },
  { key: 'contact', label: 'Kontakte', keys: ['email1', 'email2', 'phone_player', 'phone_mother', 'phone_father'] },
  { key: 'school', label: 'Schule & Training', keys: ['school', 'school_contact', 'training_site', 'trainer_info'] },
  { key: 'health', label: 'Gesundheit', keys: ['sportmed_status', 'sportmed_note', 'antidoping_status', 'antidoping_note'] },
  { key: 'all', label: 'Alle Spalten', keys: null },
];

/**
 * Spalten einer Ansicht aus den lesbaren Spalten cols: Name und Vorname vorn, dann die Spalten der Ansicht
 * (bei „Alle Spalten“ alle übrigen in der Reihenfolge von cols). Unbekannte Ansicht gilt als Übersicht.
 */
export function viewColumns(viewKey, cols) {
  const view = VIEWS.find((v) => v.key === viewKey) || VIEWS[0];
  const names = NAME_KEYS.filter((k) => cols.includes(k));
  if (view.keys === null) return [...names, ...cols.filter((k) => !NAME_KEYS.includes(k))];
  return [...names, ...view.keys.filter((k) => cols.includes(k))];
}

/**
 * Ansichten mit mindestens einer Spalte außer Name und Vorname. „Alle Spalten“ entfällt, wenn es nur eine
 * andere Ansicht gibt und sie dieselben Spalten zeigt. Bei genau einer Ansicht gibt es keine Reiterleiste.
 */
export function availableViews(cols) {
  const own = (key) => viewColumns(key, cols).filter((k) => !NAME_KEYS.includes(k));
  const views = VIEWS.filter((v) => own(v.key).length > 0);
  const others = views.filter((v) => v.key !== 'all');
  if (others.length === 1) {
    const a = new Set(viewColumns('all', cols));
    const b = viewColumns(others[0].key, cols);
    if (a.size === b.length && b.every((k) => a.has(k))) return others.map(({ key, label }) => ({ key, label }));
  }
  return views.map(({ key, label }) => ({ key, label }));
}

/** Abschnitte der Seitenleiste in ihrer Reihenfolge. */
export const SECTIONS = [
  { title: 'Stammdaten', keys: ['list_no', 'nuliga_id', 'last_name', 'first_name', 'gender', 'birth_year', 'birth_date', 'club_name',
    'club_short', 'state', 'shirt_size'] },
  { title: 'Kader & Training', keys: ['roster_status', 'active', 'ak', 'training_site', 'trainer_info'] },
  { title: 'Kontakte', keys: ['email1', 'email2', 'phone_player', 'phone_mother', 'phone_father'] },
  { title: 'Schule', keys: ['school', 'school_contact'] },
  { title: 'Gesundheit', keys: ['sportmed_status', 'sportmed_note', 'antidoping_status', 'antidoping_note'] },
];

/** Abschnitte mit den vorhandenen Schlüsseln; leere entfallen, unbekannte Schlüssel kommen in „Weitere Angaben“. */
export function panelSections(keys) {
  const known = new Set(SECTIONS.flatMap((s) => s.keys));
  const out = SECTIONS.map((s) => ({ title: s.title, keys: s.keys.filter((k) => keys.includes(k)) })).filter((s) => s.keys.length);
  const rest = keys.filter((k) => k !== 'id' && !known.has(k));
  if (rest.length) out.push({ title: 'Weitere Angaben', keys: rest });
  return out;
}

/** ID des Nachbarn (dir 1 oder -1) in rows; am Rand null. Fehlt id in rows: erste bzw. letzte ID. */
export function neighborId(rows, id, dir) {
  if (!rows.length) return null;
  const i = rows.findIndex((r) => r.id === id);
  if (i < 0) return dir > 0 ? rows[0].id : rows[rows.length - 1].id;
  const n = rows[i + dir];
  return n ? n.id : null;
}
