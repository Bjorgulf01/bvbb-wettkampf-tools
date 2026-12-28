// Text der Schulbefreiungen (Plan Schulbefreiungen, Task 2). Ohne DOM. Wortlaut: Entwurf, Abschnitt „Das Schreiben“.
import { formatTerm } from './money.js';

const WEEKDAYS = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];

/** Datum JJJJ-MM-TT als lokaler Tag. */
const day = (iso, offset = 0) => new Date(Number(iso.slice(0, 4)), Number(iso.slice(5, 7)) - 1, Number(iso.slice(8, 10)) + offset);

const pad = (n) => String(n).padStart(2, '0');
const isoOf = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

/** TT.MM.JJJJ */
export const shortDate = (d) => `${pad(d.getDate())}.${pad(d.getMonth() + 1)}.${d.getFullYear()}`;
const longDate = (iso) => `${WEEKDAYS[day(iso).getDay()]}, ${shortDate(day(iso))}`;

/** Erster und letzter Tag von Montag bis Freitag im Zeitraum, null bei reinem Wochenende. Ferien und Feiertage zählen mit. */
export function schoolDays(start, end) {
  const days = [];
  for (let i = 0, iso = start; iso <= end; iso = isoOf(day(start, ++i))) {
    if (![0, 6].includes(day(iso).getDay())) days.push(iso);
  }
  return days.length ? { from: days[0], to: days[days.length - 1] } : null;
}

export function letterPeriod(from, to) {
  return from === to ? `am ${longDate(from)},` : `von ${longDate(from)}, bis einschließlich ${longDate(to)},`;
}

/** Inhalt eines Schreibens. facts sind Paare aus Beschriftung und Wert. */
export function letterText(event, athlete, from, to) {
  const name = `${athlete.first_name} ${athlete.last_name}`;
  const place = [event.place, event.country && event.country !== 'Deutschland' ? event.country : null].filter(Boolean).join(', ');
  return {
    subject: `Bitte um Befreiung vom Unterricht: ${name}`,
    intro: `${name} ist vom Badminton-Verband Berlin-Brandenburg für folgende Veranstaltung vorgesehen:`,
    facts: [['Veranstaltung', event.title], ['Ort', place || 'steht noch nicht fest'], ['Termin', formatTerm(event.start_date, event.end_date)]],
    request: `Wir bitten Sie, ${name} ${letterPeriod(from, to)} vom Unterricht zu befreien.`,
  };
}
