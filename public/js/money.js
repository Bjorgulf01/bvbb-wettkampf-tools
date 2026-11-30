// Beträge und Termine für die Anzeige (ohne DOM). Gerechnet wird auf dem Server in ganzen Cent;
// der Browser wandelt nur Eingaben um und zeigt Werte an.

const EURO = new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR' });

/**
 * Betrag auf Deutsch in Cent, sonst null.
 * „€“ und Leerraum (auch geschützter) werden entfernt. Mit Komma sind Punkte Tausendertrenner und das Komma
 * ist Dezimaltrenner. Ohne Komma gilt 1.234 als Tausender, sonst ist ein Punkt Dezimaltrenner.
 * Höchstens zwei Nachkommastellen; ein führendes Minus nur mit {allowNegative: true}.
 */
export function parseEuro(text, { allowNegative = false } = {}) {
  let t = String(text ?? '').replace(/€/g, '').replace(/\s/g, '');
  let sign = 1;
  if (t.startsWith('-')) {
    if (!allowNegative) return null;
    sign = -1;
    t = t.slice(1);
  }
  let whole;
  let frac = '';
  let m;
  if (t.includes(',')) {
    m = /^(\d{1,3}(?:\.\d{3})+|\d+),(\d{1,2})$/.exec(t);
    if (!m) return null;
    whole = m[1].replace(/\./g, '');
    frac = m[2];
  } else if ((m = /^\d{1,3}(?:\.\d{3})+$/.exec(t))) {
    whole = t.replace(/\./g, '');
  } else if ((m = /^(\d+)(?:\.(\d{1,2}))?$/.exec(t))) {
    whole = m[1];
    frac = m[2] || '';
  } else {
    return null;
  }
  const cents = Number(whole) * 100 + Number(frac.padEnd(2, '0'));
  return Number.isSafeInteger(cents) ? sign * cents : null;
}

/** Cent als „1.234,56 €“. */
export function formatEuro(cents) {
  return EURO.format(cents / 100);
}

/** Termin: „27.02.–01.03.2026“, gleicher Tag „09.05.2026“, über den Jahreswechsel „30.12.2026–02.01.2027“. */
export function formatTerm(start, end) {
  const s = /^(\d{4})-(\d{2})-(\d{2})$/.exec(start || '');
  const e = /^(\d{4})-(\d{2})-(\d{2})$/.exec(end || '');
  if (!s || !e) return [start, end].filter(Boolean).join('–');
  const full = (m) => `${m[3]}.${m[2]}.${m[1]}`;
  if (start === end) return full(s);
  if (s[1] === e[1]) return `${s[3]}.${s[2]}.–${full(e)}`;
  return `${full(s)}–${full(e)}`;
}
