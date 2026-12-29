// Turnier (Design Turnierabrechnung 8.2 bis 8.5), oben der Ablauf aus tournament-flow.js: Stammdaten, Betreuer, Athleten mit Eigenanteil, Ausgaben.
// Nach jeder Änderung wird das Turnier neu geladen und alles aus der Antwort angezeigt; der Browser rechnet nichts.
// Ohne can.edit ist alles nur lesend. Beträge werden mit parseEuro umgewandelt und bei null nicht gesendet.
import { api, errorText, ApiError } from './api.js';
import { el, clear, flash, formatDate } from './dom.js';
import { parseEuro, formatEuro, formatTerm } from './money.js';
import { STATUS_TEXT, AMOUNT_HINT, END_BEFORE_START } from './tournaments.js';
import { flowSection } from './tournament-flow.js';

const CASES = [['normal', 'normal'], ['sibling', 'Geschwisterkind'], ['cancel', 'Absage'], ['guest', 'anderer Landesverband'], ['special', 'Sonderregelung']];
const CASE_TEXT = Object.fromEntries(CASES);
/** Zahler ohne Betreuer (payer_coach_id null): immer die Kreditkarte des Verbands (Design 8.5, 02.12.2026). */
export const CARD = 'Kreditkarte (BVBB)';

const WARNINGS = {
  athlete_is_coach: (d) => `${d} ist Athlet und zugleich Betreuer dieses Turniers.`,
  club_without_state: (d) => `Beim Verein „${d}“ fehlt das Bundesland (Kaderliste, Reiter „Vereine“).`,
  no_state: (d) => `${d} ist keinem Verein der Vereinsliste zugeordnet und zählt bei der Aufteilung nicht mit.`,
};

/** Betrag für ein Eingabefeld: 15000 → „150,00“. */
function centsInput(cents) {
  return cents === null || cents === undefined ? '' : formatEuro(cents).replace(/\s*€$/, '').replace(/ /g, '');
}

const LOCKED = 'Für Sie ist oben schon „vollständig“ oder „reicht nichts ein“ festgehalten. Zum Ändern dort „Zurücknehmen“ wählen.';

function fail(e) {
  if (e instanceof ApiError && e.status === 401) return;
  flash(e.body && e.body.error === 'confirmed' ? LOCKED : errorText(e), 'err');
}

export async function renderTournament(root, sess, id) {
  let data;
  let players = [];
  let coaches = [];
  try {
    data = await api('GET', '/api/tournaments/' + id);
  } catch (e) {
    if (e instanceof ApiError && e.status === 401) return;
    clear(root).append(
      el('div', { class: 'toolbar' }, el('button', { type: 'button', onclick: () => { location.hash = '#/turniere'; } }, '← Übersicht')),
      el('p', { class: 'msg err' }, e instanceof ApiError && e.status === 404 ? 'Turnier nicht gefunden.' : errorText(e)));
    return;
  }
  const t = data.tournament;
  const edit = data.can.edit;
  const admin = sess.can('tournaments.all', 'write');
  if (edit) {
    try {
      const [p, c] = await Promise.all([api('GET', '/api/players'), api('GET', '/api/coaches')]);
      players = p.players;
      coaches = c.coaches;
    } catch (e) {
      fail(e);
    }
  }
  // Inzwischen auf einer anderen Seite: deren Inhalt nicht überschreiben.
  if (!new RegExp(`^#/turniere/${id}/?$`).test(location.hash)) return;
  const scroll = window.scrollY;
  const reload = () => renderTournament(root, sess, id);
  // Wer selbst bestätigt ist, ändert Ausgaben und Vorschuss erst nach dem Zurücknehmen; der Server lehnt es sonst ab.
  const locked = edit && !admin && t.coaches.some((c) => c.is_me && c.confirmation !== null);
  const view = { root, sess, id, t, data, edit, admin, locked, players, coaches, reload };

  // Natives append setzt null als Text „null“ ein: leere Abschnitte vorher herausfiltern.
  clear(root).append(...[
    el('div', { class: 'toolbar' },
      el('button', { type: 'button', onclick: () => { location.hash = '#/turniere'; } }, '← Übersicht'),
      el('span', { class: 'count' }, `${formatTerm(t.start_date, t.end_date)} · ${STATUS_TEXT[t.status] || t.status}`),
      el('button', { type: 'button', onclick: () => { location.hash = `#/turniere/${t.id}/druck`; } }, 'Druckansicht'),
      data.can.delete ? el('button', { type: 'button', class: 'danger', onclick: () => confirmDelete(view) }, 'Turnier löschen') : null),
    el('h1', { class: 'thead' }, t.title, el('small', {}, ' · ', t.place)),
    data.warnings.length ? el('div', { class: 'warn warnings' }, el('ul', {},
      data.warnings.map((w) => el('li', {}, WARNINGS[w.code] ? WARNINGS[w.code](w.detail) : w.code)))) : null,
    flowSection(view),
    masterSection(view),
    coachesSection(view),
    athletesSection(view),
    expensesSection(view),
    incomesSection(view),
    settlementSection(view),
    reimbursementsSection(view),
  ].filter(Boolean));
  window.scrollTo(0, scroll);
}

// ---------- Stammdaten ----------

function masterSection(v) {
  const { t, edit } = v;
  // Anordnung (Plan 2b, Task 0b): Maßnahme und Ort je eine volle Zeile, dann von, bis und Eigenanteil, dann Hinweise.
  // Sätze und Konto stehen hier nicht mehr: die Sätze kommen beim Anlegen aus der Verwaltung, das Konto aus dem Dialog.
  const inputs = {
    title: el('input', { type: 'text', maxlength: '190', value: t.title }),
    place: el('input', { type: 'text', maxlength: '190', value: t.place }),
    start_date: el('input', { type: 'date', value: t.start_date }),
    end_date: el('input', { type: 'date', value: t.end_date }),
    base_fee: el('input', { type: 'text', inputmode: 'decimal', value: centsInput(t.base_fee_cents) }),
    info: el('textarea', { rows: '3', maxlength: '2000' }, t.info || ''),
  };
  const labels = {
    title: 'Maßnahme', place: 'Ort', start_date: 'von', end_date: 'bis', base_fee: 'Eigenanteil je Athlet (€)', info: 'Hinweise',
  };
  const wide = ['title', 'place', 'info'];
  for (const input of Object.values(inputs)) input.disabled = !edit;
  const form = el('div', { class: 'form master-grid' }, Object.entries(inputs).map(([k, input]) =>
    el('label', { dataset: { field: k }, class: wide.includes(k) ? 'full' : null }, labels[k], input, el('span', { class: 'fe' }))));
  const msg = el('p', { class: 'msg err', hidden: true });
  const mark = (field, text) => {
    const l = form.querySelector(`label[data-field="${CSS.escape(field)}"]`);
    if (l) { l.classList.add('bad'); l.querySelector('.fe').textContent = text; }
  };
  const save = async () => {
    for (const l of form.querySelectorAll('label')) { l.classList.remove('bad'); l.querySelector('.fe').textContent = ''; }
    msg.hidden = true;
    const problems = [];
    const now = {
      title: inputs.title.value, place: inputs.place.value,
      start_date: inputs.start_date.value || null, end_date: inputs.end_date.value || null,
      base_fee_cents: parseEuro(inputs.base_fee.value),
      info: inputs.info.value,
    };
    if (now.base_fee_cents === null) { mark('base_fee', AMOUNT_HINT); problems.push(AMOUNT_HINT); }
    if (now.start_date && now.end_date && now.end_date < now.start_date) { mark('end_date', END_BEFORE_START); problems.push(END_BEFORE_START); }
    if (problems.length) { msg.textContent = [...new Set(problems)].join(' '); msg.hidden = false; return; }
    const body = {};
    for (const [k, val] of Object.entries(now)) {
      const old = k === 'info' ? (t.info || '') : t[k];
      if (val !== old) body[k] = val;
    }
    if (!Object.keys(body).length) { flash('Keine Änderungen.'); return; }
    try {
      await api('PUT', '/api/tournaments/' + t.id, body);
    } catch (e) {
      const fields = (e.body && e.body.fields) || [];
      for (const f of fields) mark(f === 'base_fee_cents' ? 'base_fee' : f, f === 'end_date' ? END_BEFORE_START : 'ungültig');
      msg.textContent = e.body && e.body.reason === 'needs_override'
        ? 'Für Athleten aus anderen Landesverbänden gibt es dann keinen Satz mehr. Bitte zuerst deren Beträge von Hand eintragen.'
        : fields.includes('end_date') ? END_BEFORE_START : errorText(e);
      msg.hidden = false;
      return;
    }
    flash('Gespeichert.');
    v.reload();
  };
  return el('section', { class: 'panel master' },
    el('h2', {}, 'Stammdaten'),
    form, msg,
    edit ? el('div', { class: 'actions' }, el('button', { type: 'button', class: 'p', onclick: save }, 'Stammdaten speichern')) : null);
}

// ---------- Betreuer ----------

function coachesSection(v) {
  const { t, edit, admin } = v;
  const ids = t.coaches.map((c) => c.coach_id);
  const put = async (coachIds) => {
    try {
      await api('PUT', `/api/tournaments/${t.id}/coaches`, { coach_ids: coachIds });
    } catch (e) {
      if (e.body && e.body.error === 'self_removal') flash('Sich selbst kann man nicht als Betreuer entfernen.', 'err');
      else if (e.body && e.body.error === 'advance_set') flash('Dieser Betreuer hat einen Vorschuss. Bitte erst den Vorschuss auf 0 setzen.', 'err');
      else if (e.body && e.body.error === 'confirmed') flash('Dieser Betreuer hat seine Eingaben bestätigt. Entfernen kann ihn nur der Administrator.', 'err');
      else fail(e);
      return;
    }
    v.reload();
  };
  const free = v.coaches.filter((c) => c.active && !ids.includes(c.id));
  const pick = el('select', { class: 'pick', 'aria-label': 'Betreuer auswählen' },
    el('option', { value: '' }, '– Betreuer wählen –'),
    free.map((c) => el('option', { value: String(c.id) }, `${c.last_name}, ${c.first_name}`)));
  return el('section', { class: 'panel tcoaches' },
    el('h2', {}, 'Betreuer'),
    t.coaches.length ? el('table', {}, el('tbody', {}, t.coaches.map((c) => el('tr', { class: c.active ? null : 'passive' },
      el('td', {}, `${c.last_name}, ${c.first_name}`, c.active ? '' : ' (passiv)', c.is_me ? ' (ich)' : ''),
      edit && (admin || !c.is_me)
        ? el('td', {}, el('button', { type: 'button', class: 'link', onclick: () => put(ids.filter((x) => x !== c.coach_id)) }, 'entfernen'))
        : null)))) : el('p', {}, 'Noch keine Betreuer eingetragen.'),
    edit ? el('div', { class: 'toolbar' }, pick, el('button', { type: 'button', onclick: () => {
      if (pick.value) put([...ids, Number(pick.value)]);
    } }, 'Betreuer hinzufügen')) : null);
}

// ---------- Athleten ----------

function athletesSection(v) {
  const { t, edit } = v;
  const inTournament = new Set(t.participants.map((p) => p.player_id));
  const candidates = v.players.filter((p) => !inTournament.has(p.id))
    .map((p) => ({ id: p.id, label: `${p.last_name}, ${p.first_name}`, club: p.club_name || '' }))
    .sort((a, b) => a.label.localeCompare(b.label, 'de'));
  const pick = el('select', { class: 'pick', 'aria-label': 'Athlet auswählen' },
    el('option', { value: '' }, '– Athlet wählen –'),
    candidates.map((c) => el('option', { value: String(c.id) }, c.label)));
  const search = el('input', { type: 'search', placeholder: 'Name suchen …', 'aria-label': 'Athlet suchen' });
  search.addEventListener('input', () => {
    const q = search.value.trim().toLocaleLowerCase('de-DE');
    for (const o of pick.options) o.hidden = o.value !== '' && q !== '' && !o.textContent.toLocaleLowerCase('de-DE').includes(q);
  });
  const addBox = el('div', { class: 'addbox' });
  const add = async (extra = {}) => {
    const playerId = Number(pick.value);
    if (!playerId) return;
    try {
      await api('POST', `/api/tournaments/${t.id}/participants`, { player_id: playerId, ...extra });
    } catch (e) {
      const fields = (e.body && e.body.fields) || [];
      if (e.status === 422 && fields.includes('fee_override_cents') && !('fee_override_cents' in extra)) {
        // Kein Satz für diesen Fall (zum Beispiel anderer Landesverband): Betrag und Grund abfragen.
        const editor = overrideEditor(null, '', async (cents, reason) => add({ fee_override_cents: cents, fee_reason: reason }),
          () => clear(addBox), 'Mit Betrag hinzufügen');
        clear(addBox).append(el('p', { class: 'warn' }, 'Für diesen Athleten gibt es keinen Satz. Bitte Betrag und Grund eintragen.'), editor);
        return;
      }
      if (e.body && e.body.error === 'duplicate_participant') flash('Der Athlet ist schon im Turnier.', 'err');
      else fail(e);
      return;
    }
    v.reload();
  };
  const head = ['Name', 'Verein', 'BL', 'm/w', 'Jg.', 'AK', 'Kader', 'Fall', 'Betrag', 'Grund', edit ? '' : null].filter((h) => h !== null);
  return el('section', { class: 'panel athletes' },
    el('h2', {}, `Athleten (${t.participants.filter((p) => p.attended).length} teilgenommen, ${t.participants.length} gesamt)`),
    edit ? el('div', { class: 'toolbar' }, search, pick, el('button', { type: 'button', onclick: () => add() }, 'Hinzufügen')) : null,
    edit ? addBox : null,
    el('div', { class: 'sc' }, el('table', { class: 'athletes' },
      el('thead', {}, el('tr', {}, head.map((h) => el('th', {}, h)))),
      el('tbody', {}, t.participants.map((p) => athleteRow(v, p))))));
}

function athleteRow(v, p) {
  const { t, edit } = v;
  const tr = el('tr', { dataset: { player: String(p.player_id) }, class: p.attended ? null : 'passive' });
  const put = async (body) => {
    try {
      await api('PUT', `/api/tournaments/${t.id}/participants/${p.id}`, body);
    } catch (e) {
      fail(e);
      return false;
    }
    v.reload();
    return true;
  };
  const amount = el('td', { class: 'num amount' + (p.fee_overridden ? ' overridden' : ''), title: p.fee_overridden ? 'von Hand eingetragen' : null },
    formatEuro(p.fee_cents));
  const actions = el('td', { class: 'nowrap' });
  const openEditor = (pendingCase) => {
    const editor = overrideEditor(p.fee_cents, p.fee_reason || '', async (cents, reason) => {
      const body = { fee_override_cents: cents, fee_reason: reason };
      if (pendingCase) body.fee_case = pendingCase;
      await put(body);
    }, () => v.reload(), 'Übernehmen');
    clear(actions).append(editor);
    editor.querySelector('input').focus();
  };
  let caseCell;
  if (edit) {
    const select = el('select', { class: 'case', 'aria-label': 'Fall' },
      CASES.map(([val, text]) => el('option', { value: val, selected: val === p.fee_case }, text)));
    select.addEventListener('change', () => {
      const c = select.value;
      // Ohne berechneten Betrag (Sonderregelung, Gast ohne Satz) gleich das Betragsfeld öffnen.
      if (!p.fee_overridden && (c === 'special' || (c === 'guest' && t.guest_pct === null))) openEditor(c);
      else put({ fee_case: c });
    });
    caseCell = el('td', {}, select);
    actions.append(
      el('button', { type: 'button', class: 'link', onclick: () => openEditor(null) }, 'Betrag ändern'),
      ...(p.fee_overridden ? [' · ', el('button', { type: 'button', class: 'link', onclick: () => put({ fee_override_cents: null }) }, 'zurücksetzen')] : []),
      ' · ', el('button', { type: 'button', class: 'link', onclick: async () => {
        try {
          await api('DELETE', `/api/tournaments/${t.id}/participants/${p.id}`);
        } catch (e) {
          fail(e);
          return;
        }
        v.reload();
      } }, 'entfernen'));
  } else {
    caseCell = el('td', {}, CASE_TEXT[p.fee_case] || p.fee_case);
  }
  tr.append(
    el('td', { class: 'nowrap' }, `${p.last_name}, ${p.first_name}`),
    el('td', {}, p.club_short || p.club_name || ''),
    el('td', {}, p.state || ''),
    el('td', {}, p.gender || ''),
    el('td', {}, p.birth_year === null ? '' : String(p.birth_year)),
    el('td', {}, p.ak || ''),
    el('td', {}, p.roster_status || ''),
    caseCell, amount,
    el('td', { class: 'wrap' }, p.fee_reason || ''),
    ...(edit ? [actions] : []));
  return tr;
}

/** Betrag und Grund von Hand. onSave(cents, reason) wird nur mit gültigem Betrag aufgerufen. */
function overrideEditor(cents, reason, onSave, onCancel, saveText) {
  const amount = el('input', { type: 'text', class: 'override-amount', inputmode: 'decimal', value: centsInput(cents), 'aria-label': 'Betrag (€)', size: '8' });
  const why = el('input', { type: 'text', class: 'override-reason', maxlength: '190', value: reason, 'aria-label': 'Grund', placeholder: 'Grund' });
  const err = el('span', { class: 'fe', hidden: true });
  return el('span', { class: 'override' }, amount, ' ', why, ' ',
    el('button', { type: 'button', class: 'p', onclick: () => {
      const c = parseEuro(amount.value);
      if (c === null) { err.textContent = AMOUNT_HINT; err.hidden = false; amount.classList.add('bad'); return; }
      if (!why.value.trim()) { err.textContent = 'Bitte einen Grund angeben.'; err.hidden = false; why.classList.add('bad'); return; }
      onSave(c, why.value.trim());
    } }, saveText), ' ',
    el('button', { type: 'button', onclick: onCancel }, 'Abbrechen'), ' ', err);
}

// ---------- Ausgaben ----------

function expensesSection(v) {
  const { t, edit, admin, locked } = v;
  const formBox = el('div');
  const payerName = (e) => e.payer_name || CARD;
  const remove = async (e) => {
    try {
      await api('DELETE', `/api/tournaments/${t.id}/expenses/${e.id}`);
    } catch (err) {
      fail(err);
      return;
    }
    v.reload();
  };
  const table = el('div', { class: 'sc' }, el('table', { class: 'expenses' },
    el('thead', {}, el('tr', {}, ['Datum', 'Kostenpunkt', 'Beschreibung', 'Betrag', 'Zahler', 'Fremdwährung', 'eingetragen von', edit ? '' : null]
      .filter((h) => h !== null).map((h) => el('th', {}, h)))),
    el('tbody', {}, t.expenses.length ? t.expenses.map((e) => el('tr', {},
      el('td', { class: 'nowrap' }, e.spent_on ? formatDate(e.spent_on) : ''),
      el('td', {}, e.cost_item),
      el('td', { class: 'wrap' }, e.description),
      el('td', { class: 'num nowrap' }, formatEuro(e.amount_cents)),
      el('td', {}, payerName(e)),
      el('td', {}, e.foreign_note || ''),
      el('td', {}, e.created_by_name || ''),
      edit ? el('td', { class: 'nowrap' }, e.can_edit ? [
        el('button', { type: 'button', class: 'link', onclick: () => clear(formBox).append(expenseForm(v, e)) }, 'Bearbeiten'), ' · ',
        el('button', { type: 'button', class: 'link', onclick: () => remove(e) }, 'entfernen')] : null) : null))
      : el('tr', {}, el('td', { colspan: edit ? '8' : '7' }, 'Noch keine Ausgaben.')))));
  if (locked) formBox.append(el('p', { class: 'hint locked' }, LOCKED));
  else if (edit) formBox.append(expenseForm(v, null));
  return el('section', { class: 'panel expenses' }, el('h2', {}, 'Ausgaben'),
    el('p', { class: 'hint' }, admin ? `Zahler: ${CARD} oder ein Betreuer dieses Turniers.`
      : `Zahler: ${CARD} oder Sie selbst.`),
    table, edit ? formBox : null);
}

/** Formular für eine neue (row null) oder bestehende Ausgabe. */
function expenseForm(v, row) {
  const { t, admin } = v;
  const items = [...v.data.options.cost_items];
  if (row && !items.includes(row.cost_item)) items.unshift(row.cost_item); // gespeicherter, inzwischen inaktiver Kostenpunkt
  const payers = t.coaches.filter((c) => admin || c.is_me);
  if (row && row.payer_coach_id !== null && !payers.some((c) => c.coach_id === row.payer_coach_id)) {
    payers.push({ coach_id: row.payer_coach_id, last_name: row.payer_name || '?', first_name: '' });
  }
  const payerLabel = (c) => (c.first_name ? `${c.last_name}, ${c.first_name}` : c.last_name);
  const inputs = {
    spent_on: el('input', { type: 'date', value: row ? row.spent_on || '' : '' }),
    cost_item: el('select', {}, el('option', { value: '' }, '–'), items.map((i) => el('option', { value: i, selected: row && row.cost_item === i }, i))),
    description: el('input', { type: 'text', maxlength: '190', value: row ? row.description : '' }),
    amount: el('input', { type: 'text', inputmode: 'decimal', value: row ? centsInput(row.amount_cents) : '' }),
    payer: el('select', {}, el('option', { value: '' }, CARD),
      payers.map((c) => el('option', { value: String(c.coach_id), selected: row && row.payer_coach_id === c.coach_id }, payerLabel(c)))),
    foreign_note: el('input', { type: 'text', maxlength: '100', value: row ? row.foreign_note || '' : '', placeholder: 'zum Beispiel 120 CHF' }),
  };
  const labels = { spent_on: 'Datum', cost_item: 'Kostenpunkt', description: 'Beschreibung', amount: 'Betrag (€)', payer: 'Zahler', foreign_note: 'Fremdwährung' };
  const form = el('div', { class: 'form' }, Object.entries(inputs).map(([k, input]) =>
    el('label', { dataset: { field: k } }, labels[k], input, el('span', { class: 'fe' }))));
  const msg = el('p', { class: 'msg err', hidden: true });
  const names = { spent_on: 'spent_on', cost_item: 'cost_item', description: 'description', amount_cents: 'amount', payer_coach_id: 'payer', foreign_note: 'foreign_note' };
  const save = async () => {
    for (const l of form.querySelectorAll('label')) { l.classList.remove('bad'); l.querySelector('.fe').textContent = ''; }
    msg.hidden = true;
    const cents = parseEuro(inputs.amount.value, { allowNegative: true });
    if (cents === null || cents === 0) {
      const l = form.querySelector('label[data-field="amount"]');
      l.classList.add('bad');
      l.querySelector('.fe').textContent = AMOUNT_HINT;
      msg.textContent = AMOUNT_HINT;
      msg.hidden = false;
      return;
    }
    const now = {
      spent_on: inputs.spent_on.value || null,
      cost_item: inputs.cost_item.value || null,
      description: inputs.description.value.trim(),
      amount_cents: cents,
      payer_coach_id: inputs.payer.value ? Number(inputs.payer.value) : null,
      foreign_note: inputs.foreign_note.value.trim() || null,
    };
    let body = now;
    if (row) {
      body = {};
      for (const [k, val] of Object.entries(now)) if (val !== row[k]) body[k] = val;
      if (!Object.keys(body).length) { v.reload(); return; }
    }
    try {
      if (row) await api('PUT', `/api/tournaments/${t.id}/expenses/${row.id}`, body);
      else await api('POST', `/api/tournaments/${t.id}/expenses`, body);
    } catch (e) {
      for (const f of (e.body && e.body.fields) || []) {
        const l = form.querySelector(`label[data-field="${CSS.escape(names[f] || f)}"]`);
        if (l) { l.classList.add('bad'); l.querySelector('.fe').textContent = 'ungültig'; }
      }
      msg.textContent = e.body && e.body.error === 'confirmed' ? LOCKED : errorText(e);
      msg.hidden = false;
      return;
    }
    flash(row ? 'Ausgabe gespeichert.' : 'Ausgabe hinzugefügt.');
    v.reload();
  };
  return el('div', { class: 'expense-form' },
    el('h3', {}, row ? 'Ausgabe bearbeiten' : 'Neue Ausgabe'),
    el('p', { class: 'hint' }, 'Gutschriften mit Minus eintragen, zum Beispiel -12,50.'),
    form, msg,
    el('div', { class: 'actions' },
      row ? el('button', { type: 'button', onclick: () => v.reload() }, 'Abbrechen') : null,
      el('button', { type: 'button', class: 'p', onclick: save }, row ? 'Ausgabe speichern' : 'Ausgabe hinzufügen')));
}

// ---------- Einnahmen, Abrechnung, Erstattungen (Plan 2b, Task 4) ----------
// Alle Summen kommen aus data.settlement (Server, Settlement::compute); der Browser rechnet nichts.

function incomesSection(v) {
  const { t, edit, data } = v;
  const income = data.settlement.income;
  const formBox = el('div');
  const remove = async (i) => {
    try {
      await api('DELETE', `/api/tournaments/${t.id}/incomes/${i.id}`);
    } catch (e) {
      fail(e);
      return;
    }
    v.reload();
  };
  const rows = [
    el('tr', { class: 'fees' }, el('td', {}, 'Eigenanteile ', el('small', { class: 'sub' }, '(aus den Athleten)')),
      el('td', { class: 'num nowrap' }, formatEuro(income.fees)), el('td', {}), edit ? el('td', {}) : null),
    ...t.incomes.map((i) => el('tr', { dataset: { income: String(i.id) } },
      el('td', { class: 'wrap' }, i.description),
      el('td', { class: 'num nowrap' }, formatEuro(i.amount_cents)),
      el('td', {}, i.created_by_name || ''),
      edit ? el('td', { class: 'nowrap' },
        el('button', { type: 'button', class: 'link', onclick: () => clear(formBox).append(incomeForm(v, i)) }, 'Bearbeiten'), ' · ',
        el('button', { type: 'button', class: 'link', onclick: () => remove(i) }, 'entfernen')) : null)),
    el('tr', { class: 'total' }, el('th', {}, 'Gesamteinnahmen'), el('th', { class: 'num nowrap' }, formatEuro(income.total)),
      el('th', {}), edit ? el('th', {}) : null),
  ];
  if (edit) formBox.append(incomeForm(v, null));
  return el('section', { class: 'panel incomes' }, el('h2', {}, 'Einnahmen'),
    el('p', { class: 'hint' }, 'Eigenanteile der Athleten und sonstige Einnahmen, zum Beispiel ein Zuschuss eines Vereins.'),
    el('div', { class: 'sc' }, el('table', { class: 'incomes' },
      el('thead', {}, el('tr', {}, ['Einnahme', 'Betrag', 'eingetragen von', edit ? '' : null].filter((h) => h !== null).map((h) => el('th', {}, h)))),
      el('tbody', {}, rows))),
    edit ? formBox : null);
}

/** Formular für eine neue (row null) oder bestehende sonstige Einnahme. */
function incomeForm(v, row) {
  const { t } = v;
  const inputs = {
    description: el('input', { type: 'text', maxlength: '190', value: row ? row.description : '' }),
    amount: el('input', { type: 'text', inputmode: 'decimal', value: row ? centsInput(row.amount_cents) : '' }),
  };
  const labels = { description: 'Beschreibung', amount: 'Betrag (€)' };
  const form = el('div', { class: 'form' }, Object.entries(inputs).map(([k, input]) =>
    el('label', { dataset: { field: k } }, labels[k], input, el('span', { class: 'fe' }))));
  const msg = el('p', { class: 'msg err', hidden: true });
  const mark = (field, text) => {
    const l = form.querySelector(`label[data-field="${field}"]`);
    l.classList.add('bad');
    l.querySelector('.fe').textContent = text;
  };
  const save = async () => {
    for (const l of form.querySelectorAll('label')) { l.classList.remove('bad'); l.querySelector('.fe').textContent = ''; }
    msg.hidden = true;
    const cents = parseEuro(inputs.amount.value, { allowNegative: true });
    const description = inputs.description.value.trim();
    const problems = [];
    if (!description) { mark('description', 'Bitte eine Beschreibung angeben.'); problems.push('Bitte eine Beschreibung angeben.'); }
    if (cents === null || cents === 0) { mark('amount', AMOUNT_HINT); problems.push(AMOUNT_HINT); }
    if (problems.length) { msg.textContent = problems.join(' '); msg.hidden = false; return; }
    let body = { description, amount_cents: cents };
    if (row) {
      body = Object.fromEntries(Object.entries(body).filter(([k, val]) => val !== row[k]));
      if (!Object.keys(body).length) { v.reload(); return; }
    }
    try {
      if (row) await api('PUT', `/api/tournaments/${t.id}/incomes/${row.id}`, body);
      else await api('POST', `/api/tournaments/${t.id}/incomes`, body);
    } catch (e) {
      for (const f of (e.body && e.body.fields) || []) {
        const k = f === 'amount_cents' ? 'amount' : f;
        if (inputs[k]) mark(k, 'ungültig');
      }
      msg.textContent = errorText(e);
      msg.hidden = false;
      return;
    }
    flash(row ? 'Einnahme gespeichert.' : 'Einnahme hinzugefügt.');
    v.reload();
  };
  return el('div', { class: 'expense-form' },
    el('h3', {}, row ? 'Einnahme bearbeiten' : 'Neue Einnahme'),
    el('p', { class: 'hint' }, 'Korrekturen mit Minus eintragen, zum Beispiel -12,50.'),
    form, msg,
    el('div', { class: 'actions' },
      row ? el('button', { type: 'button', onclick: () => v.reload() }, 'Abbrechen') : null,
      el('button', { type: 'button', class: 'p', onclick: save }, row ? 'Einnahme speichern' : 'Einnahme hinzufügen')));
}

/** Tabelle Gesamt / Berlin / Brandenburg, ohne Aufteilung „–“. Zählt niemand (mode bvbb): Gesamt / BVBB. Auch für die Druckansicht. */
export function splitTable(s) {
  const h = s.heads;
  const dash = (x) => (x === null ? '–' : formatEuro(x));
  const rows = [['Ausgaben', 'expenses'], ['Einnahmen', 'income'], ['Zuschuss', 'subsidy']];
  const totals = { expenses: s.expenses.total, income: s.income.total, subsidy: s.subsidy_cents };
  const bvbb = s.mode === 'bvbb';
  const heads = bvbb ? ['BVBB'] : [`Berlin (${h.ber}/${h.total})`, `Brandenburg (${h.bra}/${h.total})`];
  const shares = (key) => (bvbb ? [totals[key]] : [s.split ? s.split[key].ber : null, s.split ? s.split[key].bra : null]);
  return el('table', { class: 'split' },
    el('thead', {}, el('tr', {}, el('th', {}, ''), el('th', { class: 'num' }, 'Gesamt'),
      heads.map((text) => el('th', { class: 'num' }, text)))),
    el('tbody', {}, rows.map(([label, key]) => el('tr', { class: key === 'subsidy' ? 'total' : null },
      el('th', {}, label),
      el('td', { class: 'num nowrap' }, formatEuro(totals[key])),
      shares(key).map((cents) => el('td', { class: 'num nowrap' }, dash(cents)))))));
}

/** Hinweise zur Aufteilung (keine zählenden Köpfe, Athleten ohne Bundesland). */
export function splitHints(s) {
  const out = [];
  if (s.mode === 'bvbb') out.push('Niemand zählt für die Aufteilung auf Berlin und Brandenburg. Den Rest trägt der BVBB.');
  else if (s.split === null) out.push('Keine zählenden Athleten mit Bundesland. Abgesagte und Gastspieler zählen nicht.');
  if (s.heads.no_state > 0) {
    out.push(s.heads.no_state === 1 ? '1 Athlet ohne Bundesland zählt nicht. Verein in der Vereinsliste prüfen.'
      : `${s.heads.no_state} Athleten ohne Bundesland zählen nicht. Verein in der Vereinsliste prüfen.`);
  }
  return out;
}

function settlementSection(v) {
  const s = v.data.settlement;
  return el('section', { class: 'panel settlement' }, el('h2', {}, 'Abrechnung'),
    ...splitHints(s).map((text) => el('p', { class: 'warn' }, text)),
    el('div', { class: 'sc' }, splitTable(s)));
}

/** „Erstattung 5,20 €“ oder „Rückzahlung an den Verband 100,00 €“, ausgeglichen „–“. */
export function balanceText(cents) {
  if (cents > 0) return `Erstattung ${formatEuro(cents)}`;
  if (cents < 0) return `Rückzahlung an den Verband ${formatEuro(-cents)}`;
  return '–';
}

function reimbursementsSection(v) {
  const { t, edit, admin, locked, data } = v;
  const mine = new Set(t.coaches.filter((c) => c.is_me).map((c) => c.coach_id));
  const list = data.settlement.reimbursements;
  const row = (r) => {
    const canSet = edit && !locked && r.is_coach && (admin || mine.has(r.coach_id));
    let advance = el('td', { class: 'num nowrap' }, formatEuro(r.advance_cents));
    if (canSet) {
      const input = el('input', { type: 'text', class: 'advance', inputmode: 'decimal', size: '8', value: centsInput(r.advance_cents),
        'aria-label': `Vorschuss ${r.name}` });
      const err = el('span', { class: 'fe', hidden: true });
      const save = async () => {
        const cents = parseEuro(input.value);
        if (cents === null) { err.textContent = AMOUNT_HINT; err.hidden = false; input.classList.add('bad'); return; }
        if (cents === r.advance_cents) { flash('Keine Änderungen.'); return; }
        try {
          await api('PUT', `/api/tournaments/${t.id}/coaches/${r.coach_id}`, { advance_cents: cents });
        } catch (e) {
          fail(e);
          return;
        }
        flash('Vorschuss gespeichert.');
        v.reload();
      };
      advance = el('td', { class: 'nowrap' }, input, ' ', el('button', { type: 'button', onclick: save }, 'Vorschuss speichern'), ' ', err);
    }
    return el('tr', { dataset: { coach: String(r.coach_id) } },
      el('td', { class: 'nowrap' }, r.name, r.is_coach ? '' : ' (nicht mehr Betreuer)'),
      el('td', { class: 'num nowrap' }, formatEuro(r.expenses_cents)),
      advance,
      el('td', { class: 'nowrap' }, balanceText(r.balance_cents)));
  };
  return el('section', { class: 'panel reimbursements' }, el('h2', {}, 'Erstattungen'),
    el('p', { class: 'hint' }, 'Auslagen minus Vorschuss je Betreuer. Den Vorschuss trägt jeder Betreuer selbst ein.'),
    list.length ? el('div', { class: 'sc' }, el('table', { class: 'reimbursements' },
      el('thead', {}, el('tr', {}, ['Name', 'Auslagen', 'Vorschuss', 'Ergebnis'].map((h) => el('th', {}, h)))),
      el('tbody', {}, list.map(row)))) : el('p', {}, 'Keine Betreuer und keine Auslagen.'));
}

// ---------- Löschen ----------

function confirmDelete(v) {
  const dlg = el('dialog', {},
    el('h2', {}, 'Turnier löschen?'),
    el('p', {}, `„${v.t.title}“ mit allen Athleten, Betreuern, Ausgaben und Einnahmen wird gelöscht. Das lässt sich nicht rückgängig machen.`),
    el('div', { class: 'actions' },
      el('button', { type: 'button', onclick: () => dlg.close() }, 'Abbrechen'),
      el('button', { type: 'button', class: 'p danger', onclick: async () => {
        try {
          await api('DELETE', '/api/tournaments/' + v.t.id);
        } catch (e) {
          dlg.close();
          fail(e);
          return;
        }
        dlg.close();
        flash('Turnier gelöscht.');
        location.hash = '#/turniere';
      } }, 'Löschen')));
  dlg.addEventListener('close', () => dlg.remove());
  document.body.append(dlg);
  dlg.showModal();
}
