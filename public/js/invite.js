// Einladungstext für Spond (Plan Turnierplanung, S8). Ohne DOM. Im Text stehen nie Namen von Athleten.

const WEEKDAYS = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
const DAYS_BEFORE_DEADLINE = 7;

/** Datum JJJJ-MM-TT als lokaler Tag, um offset Tage verschoben. */
const day = (iso, offset = 0) => new Date(Number(iso.slice(0, 4)), Number(iso.slice(5, 7)) - 1, Number(iso.slice(8, 10)) + offset);

const long = (d) => `${WEEKDAYS[d.getDay()]}, ${String(d.getDate()).padStart(2, '0')}.${String(d.getMonth() + 1).padStart(2, '0')}.${d.getFullYear()}`;

/** Rückmeldefrist: sieben Tage vor Meldeschluss. null, wenn sie fehlt oder nicht in der Zukunft liegt. */
export function inviteDeadline(event, today) {
  if (!event.entry_deadline) return null;
  const limit = day(event.entry_deadline, -DAYS_BEFORE_DEADLINE);
  return limit > today ? limit : null;
}

export function inviteText(event, today) {
  const limit = inviteDeadline(event, today);
  const place = [event.place, event.country && event.country !== 'Deutschland' ? event.country : null].filter(Boolean).join(', ');
  const until = limit ? 'bis ' + long(limit) : event.entry_deadline ? 'so schnell wie möglich' : 'möglichst bald';
  const midnight = new Date(today.getFullYear(), today.getMonth(), today.getDate());
  const deadline = event.entry_deadline ? day(event.entry_deadline) : null;
  const facts = [
    `Termin: ${long(day(event.start_date))}${event.end_date !== event.start_date ? ' bis ' + long(day(event.end_date)) : ''}`,
    `Ort: ${place || 'steht noch nicht fest'}`,
    event.classes.length ? `Altersklassen: ${event.classes.map((c) => c.ak).join(', ')}` : null,
    event.announcement_url ? `Ausschreibung: ${event.announcement_url}` : null,
    event.tournament_url ? `Turnierseite: ${event.tournament_url}` : null,
  ].filter(Boolean);
  return [
    'Hallo zusammen,',
    `wir planen die Teilnahme am Turnier „${event.title}“ und möchten euch dazu einladen.`,
    facts.join('\n'),
    `Bitte sagt ${until} hier in Spond zu oder ab.${deadline ? ` Meldeschluss ${deadline < midnight ? 'war' : 'ist'} am ${long(deadline)}.` : ''}`,
    'Treffpunkt, Unterkunft und Eigenanteil teilen wir euch noch mit.',
    'Viele Grüße\nEuer Trainerteam',
  ].join('\n\n');
}
