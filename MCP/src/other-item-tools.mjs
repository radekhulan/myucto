/**
 * Ostatní pohledávky a závazky: nájem, půjčka, úvěr, leasing, kauce, pojistné,
 * poplatky. Jediná zapisovatelná část účetní vrstvy, a to jen v konceptech.
 *
 * Token smí založit, upravit a smazat KONCEPT, připojit k němu dokument
 * (smlouvu), nastavit jeho dimenze, splátkový kalendář
 * a založit nebo pozastavit opakování bez automatického účtování. Nic z toho
 * nezapisuje do deníku. Výjimkou je přiřazení úhrady (allocate_other_item_payment):
 * spáruje existující platbu s potvrzenou položkou, nic neúčtuje. Potvrzení a zaúčtování,
 * storno, přeúčtování, odpárování úhrad, generování opakování a zapnutí automatického účtování tu nejsou
 * a server je tokenu odmítne (ApiScopeMiddleware::BEARER_WRITE_EXCEPTIONS).
 *
 * Kontroly tvaru (součet kontace, součet a pořadí splátek, stav dokladu) běží
 * před zápisem, aby model dostal srozumitelnou chybu dřív než 422 ze serveru
 * a aby se nic nezapsalo napůl.
 */

import { NOT_IN_CLIENT_CATALOG } from './api-contracts.mjs';
import { CONFIRM, requireConfirm, changed, merged, seg } from './tool-shared.mjs';

const str = (description, extra = {}) => ({ type: 'string', description, ...extra });
const int = (description, extra = {}) => ({ type: 'integer', description, ...extra });
const num = (description, extra = {}) => ({ type: 'number', description, ...extra });
const date = (description) => str(description, { format: 'date' });
const id = (description) => int(description, { minimum: 1 });
const nullable = (prop) => ({ ...prop, type: [prop.type, 'null'] });
const schema = (properties = {}, required = []) => ({
  type: 'object', properties, required, additionalProperties: false,
});

const BASE = '/accounting/other-items';
const TITLE_TEMPLATE = 'Šablona názvu budoucích dokladů se zástupnými znaky opakované faktury: {YYYY} {YY} {M} {MM} '
  + '{MMMM} (český název měsíce) {Q} {D} {DD} {DATE} {BOM} {EOM}, s posunem např. {MM+1} nebo {YYYY+1M}. '
  + 'Dosazují se podle data vzniku dokladu. Neznámý znak server odmítne. Prázdné nebo null = název vzorového dokladu.';
const TITLE_SYNC = 'Srovnat měsíc a rok ve tvaru 03/2027 nebo 2027-03 v názvu s datem vzniku dokladu (jako u opakované faktury).';
const NO_POSTING = 'Nic se nezaúčtuje: potvrzení a zaúčtování provede účetní ve webovém rozhraní.';
const KINDS = ['other', 'rent', 'loan', 'deposit', 'insurance', 'fee', 'claim'];
const ACTIVE = ['draft', 'confirmed', 'posted'];

const POSTING_LINES = {
  type: 'array',
  description: 'Protiřádky kontace (protiúčty) v Kč. Součet musí přesně odpovídat přepočtené částce dokladu. '
    + 'Pro jediný protiúčet stačí `counter_account_code`.',
  minItems: 1,
  maxItems: 50,
  items: schema({
    account_code: str('Protiúčet, např. 518 nebo 548.', { minLength: 1, maxLength: 20 }),
    amount: num('Částka protiřádku v Kč na haléře.', { exclusiveMinimum: 0 }),
  }, ['account_code', 'amount']),
};

const PAYMENT_RULE = nullable({
  type: 'object',
  additionalProperties: false,
  description: 'Vlastní kontace úhrady. Strana položky zůstává prázdná (úhrada jde vždy proti účtu položky), '
    + 'peněžní účet je u pohledávky debit_account_code, u závazku credit_account_code. null vrátí kontaci zděděnou '
    + 'z druhu.',
  properties: {
    debit_account_code: nullable(str('MD.', { maxLength: 20 })),
    credit_account_code: nullable(str('D.', { maxLength: 20 })),
    description_template: nullable(str('Popis zápisu se zástupnými znaky {title}, {document_no}, {partner}, '
      + '{variable_symbol}.', { maxLength: 255 })),
  },
});

const POSTING_OVERRIDES = {
  type: 'object',
  additionalProperties: false,
  description: 'Vlastní kontace úhrad konceptu (jen podvojné účetnictví). Vynechaná událost se nemění. Bez vlastní '
    + 'kontace platí účetní profil druhu (list_other_item_kinds, posting_profiles), jinak výchozí 221 / 211. '
    + 'Kontaci vzniku nesou account_code, counter_account_code a posting_lines; prázdné doplní profil druhu.',
  properties: {
    payment_bank: { ...PAYMENT_RULE, description: `Úhrada z banky (221 nebo analytika). ${PAYMENT_RULE.description}` },
    payment_cash: { ...PAYMENT_RULE, description: `Úhrada z pokladny (211 nebo analytika). ${PAYMENT_RULE.description}` },
  },
};

const ITEM_INPUT = {
  side: str('receivable = pohledávka (dluží firmě někdo jiný), payable = závazek (firma dluží).', {
    enum: ['receivable', 'payable'],
  }),
  kind: str('Druh: other = ostatní, rent = nájem, loan = půjčka nebo úvěr, deposit = kauce či záloha, '
    + 'insurance = pojistné, fee = poplatek, claim = jiný nárok. Výchozí other. Skrytý druh (list_other_item_kinds, '
    + 'is_active false) nový koncept nedostane.', { enum: KINDS }),
  kind_id: nullable(id('Vlastní druh firmy (list_other_item_kinds, builtin false) se stejnou stranou a is_active. '
    + 'Má-li druh vlastní řadu, doklad dostane číslo z ní. S kind_id se `kind` uloží jako other.')),
  title: str('Popis dokladu, např. „Nájem kanceláře 10/2026".', { minLength: 1, maxLength: 255 }),
  partner_id: nullable(id('ID protistrany z adresáře (search_clients).')),
  partner_name: nullable(str('Název protistrany, když není v adresáři.', { maxLength: 190 })),
  issued_on: date('Datum vzniku pohledávky nebo závazku (YYYY-MM-DD).'),
  accounting_on: nullable(date('Datum účetního případu; bez zadání stejné jako datum vzniku.')),
  due_on: date('Splatnost (YYYY-MM-DD).'),
  accrual_from: nullable(date('Časové rozlišení od (YYYY-MM-DD), spolu s accrual_to. Jen v podvojném účetnictví; uzávěrka odloží '
    + 'část výsledku za koncem roku: výnos pohledávky na 384, náklad závazku na 381. Změna strany uložené období zahodí, pokud ho nezadáte výslovně; období zadané spolu se změnou strany (i shodné s uloženým) patří nové straně. Null = bez rozlišení.')),
  accrual_to: nullable(date('Časové rozlišení do (YYYY-MM-DD), nejdříve v den accrual_from.')),
  currency: str('Měna konceptu. Výchozí CZK. EUR je dostupné pro koncepty a plánování.', { enum: ['CZK', 'EUR'] }),
  exchange_rate: nullable(num('Kurz CZK za 1 EUR, nejvýše osm desetinných míst. Neznámý kurz nechte prázdný.', { exclusiveMinimum: 0 })),
  amount: num('Celková částka v měně dokladu na dvě desetinná místa.', { exclusiveMinimum: 0 }),
  variable_symbol: nullable(str('Variabilní symbol, jen číslice.', { pattern: '^[0-9]{1,20}$' })),
  counterparty_account: nullable(str('Účet protistrany pro párování úhrad: český účet ve tvaru '
    + '„předčíslí-číslo/kód banky" (ověří se modulo 11) nebo IBAN. Prázdná hodnota účet smaže.', { maxLength: 60 })),
  counterparty_bank_code: nullable(str('Kód banky českého účtu, když ho counterparty_account neobsahuje za lomítkem. '
    + 'U IBANu se nezadává.', { pattern: '^[0-9]{4}$' })),
  account_code: nullable(str('Rozvahový účet pohledávky nebo závazku (např. 378, 379, 461). '
    + 'Musí být aktivní a odpovídat straně (pohledávka aktiva, závazek pasiva; oboustranné 336, 342, 345, 346, 348, 373 '
    + 'bez normální strany v osnově, typicky 504, obě); ověří se při zaúčtování k datu zápisu. Prázdný doplní účetní profil druhu, '
    + 'bez profilu 315 nebo 325.', { maxLength: 20 })),
  counter_account_code: nullable(str('Jediný protiúčet (jednořádková kontace). Nekombinuj s posting_lines.', {
    maxLength: 20,
  })),
  posting_lines: POSTING_LINES,
  note: nullable(str('Interní poznámka.', { maxLength: 10000 })),
  posting_overrides: POSTING_OVERRIDES,
};

/** Pole hlavičky, která PUT přepisuje vždy celá. Kontace se skládá zvlášť. */
const HEAD_KEYS = [
  'side', 'kind', 'kind_id', 'title', 'partner_id', 'partner_name', 'issued_on', 'accounting_on',
  'due_on', 'accrual_from', 'accrual_to', 'currency', 'exchange_rate', 'amount', 'variable_symbol', 'counterparty_account', 'counterparty_bank_code', 'account_code', 'note',
];
const ITEM_KEYS = [...HEAD_KEYS, 'counter_account_code', 'posting_lines', 'posting_overrides'];

const DATE_RE = /^\d{4}-\d{2}-\d{2}$/;

function isDate(value) {
  if (typeof value !== 'string' || !DATE_RE.test(value)) return false;
  const parsed = new Date(`${value}T00:00:00Z`);
  return !Number.isNaN(parsed.getTime()) && parsed.toISOString().slice(0, 10) === value;
}

/** Částka v haléřích, nebo null, když není kladná a zadaná na haléře. */
function cents(value) {
  const n = typeof value === 'string' ? Number(value) : value;
  if (typeof n !== 'number' || !Number.isFinite(n) || n <= 0) return null;
  const scaled = Math.round(n * 100);
  return Math.abs(n * 100 - scaled) < 1e-6 ? scaled : null;
}

const czk = (c) => `${(c / 100).toFixed(2)} Kč`;
const amountLabel = (c, currency) => currency === 'EUR' ? `${(c / 100).toFixed(2)} EUR` : czk(c);

function assertPostingLines(lines, amount) {
  if (!Array.isArray(lines) || lines.length < 1 || lines.length > 50) {
    throw new Error('NEPROVEDENO: kontace musí mít 1 až 50 protiřádků.');
  }
  const total = cents(amount);
  let sum = 0;
  for (const [i, line] of lines.entries()) {
    const c = cents(line?.amount);
    if (!line?.account_code || c === null) {
      throw new Error(`NEPROVEDENO: protiřádek ${i + 1} potřebuje účet a kladnou částku na haléře.`);
    }
    sum += c;
  }
  if (total === null || sum !== total) {
    throw new Error(`NEPROVEDENO: součet protiřádků ${czk(sum)} neodpovídá částce dokladu `
      + `${total === null ? String(amount) : czk(total)}.`);
  }
}

function assertKontace(a) {
  if (a.posting_lines !== undefined && a.counter_account_code !== undefined && a.counter_account_code !== null) {
    throw new Error('NEPROVEDENO: zadej buď `counter_account_code` (jeden protiúčet), nebo `posting_lines`, ne obojí.');
  }
}

const sideLabel = (side) => (side === 'receivable' ? 'pohledávka' : 'závazek');
const itemLabel = (row) => `${row?.title ?? `#${row?.id ?? '?'}`} (${sideLabel(row?.side)} `
  + `${cents(row?.amount) !== null ? amountLabel(cents(row.amount), row.currency) : row?.amount}, splatnost ${row?.due_on ?? '?'})`;

/** DB vrací čísla jako řetězce; do těla PUT je posíláme jako čísla. */
const numeric = (value) => (typeof value === 'string' && /^-?\d+(\.\d+)?$/.test(value) ? Number(value) : value);

function postingAmountCzk(input) {
  if (input.currency !== 'EUR') return numeric(input.amount);
  if (!(numeric(input.exchange_rate) > 0)) return null;
  return Math.round(numeric(input.amount) * numeric(input.exchange_rate) * 100) / 100;
}

/**
 * Úplné tělo PUT pro úpravu konceptu.
 *
 * PUT konceptu je úplná náhrada: chybějící volitelné pole se vynuluje a bez
 * `posting_lines` server kontaci smaže. Proto se hlavička skládá ze současného
 * stavu a kontace se přenáší výslovně. Jediný protiřádek se při změně částky
 * přepočte, u více protiřádků to nástroj nehádá.
 */
function updateBody(current, a) {
  assertKontace(a);
  const body = merged(current, a, HEAD_KEYS);
  for (const key of ['amount', 'partner_id']) body[key] = numeric(body[key]);
  if (a.currency !== undefined && a.currency !== current?.currency && a.exchange_rate === undefined) {
    body.exchange_rate = null;
  }
  if (body.exchange_rate !== undefined) body.exchange_rate = numeric(body.exchange_rate);
  if (body.kind_id !== undefined) body.kind_id = numeric(body.kind_id);
  // Jiný vestavěný druh než other bez kind_id = přepnutí z vlastního druhu (shodně se serverem).
  if (a.kind !== undefined && a.kind !== 'other' && a.kind_id === undefined) body.kind_id = null;
  // Nový účet nese kód banky za lomítkem nebo je to IBAN; uložený kód by mu odporoval (shodně se serverem).
  if (a.counterparty_account !== undefined && a.counterparty_bank_code === undefined) body.counterparty_bank_code = null;
  // Období je u pohledávky výnos, u závazku náklad: změna strany uložené období zahodí (shodně se serverem).
  if (a.side !== undefined && a.side !== current?.side && (current?.accrual_from || current?.accrual_to)
    && a.accrual_from === undefined && a.accrual_to === undefined) {
    body.accrual_from = null;
    body.accrual_to = null;
  }
  // Období zadané výslovně spolu se změnou strany patří nové straně, i když se shoduje s uloženým.
  if (a.side !== undefined && a.side !== current?.side && (a.accrual_from !== undefined || a.accrual_to !== undefined)) {
    body.accrual_side = a.side;
  }
  if (a.issued_on !== undefined && a.accounting_on === undefined
    && current?.accounting_on && current.accounting_on === current.issued_on) {
    body.accounting_on = a.issued_on;
  }

  // Vlastní kontace úhrad: server vynechanou událost nemění, proto jde jen to, co model poslal.
  if (a.posting_overrides !== undefined) body.posting_overrides = a.posting_overrides;

  const postingAmount = postingAmountCzk(body);
  if (a.currency === undefined) delete body.currency;
  if (a.exchange_rate === undefined && a.currency === undefined) delete body.exchange_rate;
  if (a.posting_lines !== undefined) {
    assertPostingLines(a.posting_lines, postingAmount);
    body.posting_lines = a.posting_lines;
    return body;
  }
  if (a.counter_account_code !== undefined) {
    body.counter_account_code = a.counter_account_code;
    return body;
  }
  const lines = Array.isArray(current?.posting_lines) ? current.posting_lines : [];
  if (lines.length === 1) {
    if (postingAmount === null) body.counter_account_code = lines[0].account_code;
    else body.posting_lines = [{ account_code: lines[0].account_code, amount: postingAmount }];
  } else if (lines.length > 1) {
    const sum = lines.reduce((total, line) => total + (cents(line.amount) ?? 0), 0);
    if (sum !== cents(postingAmount)) {
      throw new Error(`NEPROVEDENO: koncept má ${lines.length} protiřádků kontace a změnou částky by `
        + 'přestaly sedět. Pošli nové `posting_lines` se součtem rovným nové částce.');
    }
    body.posting_lines = lines.map((line) => ({ account_code: line.account_code, amount: numeric(line.amount) }));
  }
  return body;
}

async function loadDraft(c, itemId, tool, verb) {
  const current = await c.get(`${BASE}/${seg(itemId)}`, null, tool);
  if (current?.status !== 'draft') {
    throw new Error(`NEPROVEDENO: ${verb} lze jen koncept; doklad ${itemLabel(current)} je ve stavu `
      + `„${current?.status ?? '?'}". Potvrzený nebo zaúčtovaný doklad mění účetní ve webovém rozhraní.`);
  }
  return current;
}

/**
 * Kontrola splátkového kalendáře před zápisem. Pravidla zrcadlí
 * OtherItemScheduleService::setInstallments, ať model vidí chybu konkrétně
 * a ne až jako 422 po odeslání.
 */
function assertInstallments(item, rows) {
  if (!ACTIVE.includes(item?.status)) {
    throw new Error(`NEPROVEDENO: splátky nelze nastavit u dokladu ve stavu „${item?.status ?? '?'}".`);
  }
  if (Number(item?.paid_amount ?? 0) > 0) {
    throw new Error('NEPROVEDENO: doklad už má spárovanou úhradu, splátkový kalendář se nemění.');
  }
  if (rows.length < 2 || rows.length > 120) {
    throw new Error('NEPROVEDENO: kalendář musí mít 2 až 120 splátek. Celý kalendář zrušíš nástrojem '
      + 'clear_other_item_installments.');
  }
  let previous = '';
  let sum = 0;
  let split = false;
  const formatted = (amount) => amountLabel(amount, item.currency);
  for (const [i, row] of rows.entries()) {
    if (!isDate(row?.due_on)) {
      throw new Error(`NEPROVEDENO: splátka ${i + 1} má neplatné datum „${row?.due_on}" (čekám YYYY-MM-DD).`);
    }
    if (row.due_on <= previous) {
      throw new Error(`NEPROVEDENO: termíny musí být vzestupné a bez opakování; splátka ${i + 1} (${row.due_on}) `
        + `nenásleduje po ${previous}.`);
    }
    if (item.issued_on && row.due_on < item.issued_on) {
      throw new Error(`NEPROVEDENO: splátka ${i + 1} (${row.due_on}) je před datem vzniku dokladu ${item.issued_on}.`);
    }
    const c = cents(row.amount);
    if (c === null) {
      throw new Error(`NEPROVEDENO: splátka ${i + 1} musí mít kladnou částku na haléře.`);
    }
    const parts = componentCents(row, i);
    if (parts !== null && parts.principal + parts.interest + parts.fee !== c) {
      throw new Error(`NEPROVEDENO: splátka ${i + 1}: jistina, úrok a poplatek dávají `
        + `${formatted(parts.principal + parts.interest + parts.fee)}, ale částka splátky je ${formatted(c)}.`);
    }
    sum += parts === null ? c : parts.principal;
    if (parts !== null) split = true;
    previous = row.due_on;
  }
  const total = cents(item.amount);
  if (sum !== total) {
    throw new Error(`NEPROVEDENO: součet ${split ? 'jistiny ' : ''}splátek ${formatted(sum)} neodpovídá částce dokladu `
      + `${total === null ? String(item.amount) : formatted(total)} (rozdíl ${formatted((total ?? 0) - sum)}). `
      + 'U úvěru a leasingu je částkou dokladu jistina; úrok a poplatek patří do interest_amount a fee_amount '
      + 'splátky (s jistinou v principal_amount).');
  }
}

const COMPONENTS = ['principal_amount', 'interest_amount', 'fee_amount'];

/** Složky splátky v haléřích; null, když splátka rozdělená není. */
function componentCents(row, i) {
  if (!COMPONENTS.some((key) => row?.[key] !== undefined && row?.[key] !== null)) return null;
  const out = {};
  for (const key of COMPONENTS) {
    const value = row[key] ?? 0;
    const c = value === 0 ? 0 : cents(value);
    if (c === null) {
      throw new Error(`NEPROVEDENO: splátka ${i + 1}: ${key} musí být nezáporná částka na haléře.`);
    }
    out[key.replace('_amount', '')] = c;
  }
  return out;
}

const read = (name, title, description, properties, path, query = () => null, required = []) => ({
  api: false, apiReason: NOT_IN_CLIENT_CATALOG,
  name, title, description, inputSchema: schema(properties, required), write: false,
  run: (c, a, tool) => c.get(path(a), query(a), tool),
});

export const OTHER_ITEM_TOOLS = [
  read('list_other_items', 'Ostatní pohledávky a závazky',
    'Ruční ostatní pohledávky a závazky (nájem, půjčky, úvěry, kauce, pojistné, poplatky) se stavem a zbývající '
    + 'částkou, k tomu odděleně převzaté předpisy ze mzdového a daňového modulu (`sources`, jen ke čtení). '
    + 'Bez filtru data vrací ruční položky i předpisy se splatností od roku zpět do roku dopředu (i pro `totals`); ruční položky ve stavu open bez dolní meze. První stránka nese `totals`: zbývá uhradit za celý '
    + 'výběr ručních položek po straně a měně (jen potvrzené a zaúčtované, přeplatek = 0). S právem číst dokumenty '
    + 'nese každá ruční položka `document_count` (počet připojených dokumentů).', {
      side: str('Strana.', { enum: ['receivable', 'payable'] }),
      status: str('Stav: open = neuhrazené aktivní (zbývá jistina, nebo úrok či poplatek rozdělené splátky), all = vše.', {
        enum: ['open', 'all', 'draft', 'confirmed', 'posted', 'reversed', 'cancelled'],
      }),
      kind: str('Vestavěný druh dokladu (položky bez vlastního druhu).', { enum: KINDS }),
      kind_id: id('Vlastní druh firmy (list_other_item_kinds); má přednost před kind.'),
      from: date('Splatnost od.'),
      to: date('Splatnost do.'),
      query: str('Hledaný text v popisu, protistraně, čísle dokladu nebo VS.'),
      sort_by: str('Řazení; číslo dokladu přirozeně (OP-2026-9 před OP-2026-10).', { enum: ['document_no', 'title', 'partner_name', 'due_on', 'amount', 'remaining_amount', 'status'] }),
      sort_dir: str('Směr řazení.', { enum: ['asc', 'desc'] }),
      page: int('Stránka od 1.', { minimum: 1 }),
      per_page: int('Záznamů na stránce (1 až 200).', { minimum: 1, maximum: 200 }),
    }, () => BASE, (a) => {
      const q = changed(a, ['side', 'status', 'kind', 'kind_id', 'from', 'to', 'sort_by', 'sort_dir', 'page', 'per_page']);
      if (a.query !== undefined) q.q = a.query;
      return q;
    }),
  read('get_other_item', 'Detail ostatní pohledávky nebo závazku',
    'Detail dokladu včetně kontace (`posting_lines`), stavu, uhrazené a zbývající částky. `posting_rules` ukazuje '
    + 'účinnou kontaci vzniku a úhrad s původem (item = vlastní, kind = účetní profil druhu, default = výchozí), '
    + '`posting_overrides` vlastní kontaci úhrad. `occurrence` u dokladu vytvořeného opakováním uvádí rozvrh, '
    + 'zdrojovou položku a kdo rozvrh založil; po zrušení opakování zůstane se zdrojem a `schedule_id` null.',
    { id: id('ID dokladu.') }, (a) => `${BASE}/${seg(a.id)}`, () => null, ['id']),
  read('list_other_item_allocations', 'Úhrady ostatní položky',
    'Spárované bankovní a pokladní úhrady dokladu s odkazem na výpis (`bank_statement_id`), číslem pokladního '
    + 'dokladu (`cash_doc_number`) a zaúčtovaným zápisem platby (`journal_entry_id`, jen s právem číst '
    + 'účetnictví). U EUR uvádí účetní hodnotu jistiny `principal_czk` a datum případného storna. '
    + 'Vyrovnání zápočtem (`journal_allocation_id`, zápis `journal_entry_id`, číslo `offset_document_no`, '
    + 'interní doklad zápočtu `internal_document_id`) vrací jen s právem číst účetnictví. Párování se dělá ve webovém rozhraní.',
    { id: id('ID dokladu.') }, (a) => `${BASE}/${seg(a.id)}/allocations`, () => null, ['id']),
  read('other_item_payment_candidates', 'Kandidáti úhrady ostatní položky',
    'Volné bankovní a pokladní platby v Kč, u dokladu v EUR nezaúčtované pohyby eurového výpisu a korunové pohyby, '
    + 'kterými eura zaplatila banka. Jen k přehledu, nic nepáruje. '
    + 'Vyžaduje právo číst banku nebo pokladnu.', {
      id: id('ID dokladu.'),
      query: str('Hledaný text v popisu platby.'),
      limit: int('Počet kandidátů (1 až 50).', { minimum: 1, maximum: 50 }),
    }, (a) => `${BASE}/${seg(a.id)}/payment-candidates`, (a) => {
      const q = changed(a, ['limit']);
      if (a.query !== undefined) q.q = a.query;
      return q;
    }, ['id']),
  {
    name: 'adopt_other_item_ledger_balance',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Převzít zůstatek řádku deníku do ostatních položek',
    description: 'Založí potvrzenou položku z už zaúčtovaného řádku. Nic se znovu nezaúčtuje. Vyžaduje token '
      + 'system_write a oprávnění k deníku a ostatním položkám. U zůstatku v EUR uveďte celou doloženou účetní '
      + 'hodnotu řádku v Kč na haléře. Částku v EUR a původní kurz přečte server ze zápisu.',
    inputSchema: schema({
      confirm: CONFIRM,
      line_id: id('ID doloženého řádku deníku.'),
      amount: num('Účetní hodnota řádku v Kč.', { exclusiveMinimum: 0 }),
      title: str('Název položky.'),
      due_on: date('Datum splatnosti, je-li doložené.'),
      partner_id: id('ID partnera v dané firmě.'),
    }, ['line_id', 'amount']),
    write: true,
    run: (c, a, tool) => {
      requireConfirm(a, 'převzít zůstatek řádku deníku', 'řádek ' + a.line_id);
      return c.post('/accounting/saldo-settlements/other-item', changed(a, ['line_id', 'amount', 'title', 'due_on', 'partner_id']), tool);
    },
  },
  {
    name: 'match_other_item_euro_payment',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Spárovat a zaúčtovat eurovou úhradu jiné pohledávky nebo závazku',
    description: 'Zaúčtuje jeden skutečný nezaúčtovaný pohyb a realizovaný kurzový rozdíl. Pohyb je z eurového výpisu '
      + 'vlastního EUR účtu, nebo korunový pohyb, kterým eura zaplatila banka: pak zadejte foreign_amount, '
      + 'kolik EUR pohyb uhradil (podle výpisu nebo potvrzení banky). Jeden pohyb může uhradit víc položek v EUR '
      + '(items); u eurového pohybu musí úhrady dát dohromady celý pohyb. Vyžaduje token '
      + 'system_write a oprávnění účtovat banku. Nejdřív ukažte uživateli doklad, pohyb a doložené složky a vyžádejte '
      + 'si výslovný souhlas. Je-li doklad úvěr bez kalendáře, předejte všechny tři doložené složky. '
      + 'U úvěru s kalendářem je načte server. Odhady a nevyčíslené částky se do účtování nepoužívají.',
    inputSchema: schema({
      confirm: CONFIRM,
      id: id('ID potvrzené nebo zaúčtované položky v EUR.'),
      bank_transaction_id: id('ID nezaúčtovaného pohybu eurového výpisu nebo korunového pohybu vlastního účtu.'),
      foreign_amount: num('Doložená částka v EUR, kterou pohyb hradí u této položky. Povinná u korunového pohybu '
        + 'a při rozdělení pohybu mezi víc položek.', { exclusiveMinimum: 0 }),
      principal_amount: num('Doložená jistina v EUR.', { minimum: 0 }),
      interest_amount: num('Doložený úrok v EUR.', { minimum: 0 }),
      fee_amount: num('Doložený poplatek v EUR.', { minimum: 0 }),
      items: {
        type: 'array',
        maxItems: 49,
        description: 'Další položky v EUR hrazené stejným pohybem.',
        items: schema({
          other_item_id: id('ID další položky v EUR.'),
          foreign_amount: num('Doložená částka v EUR pro tuto položku.', { exclusiveMinimum: 0 }),
          principal_amount: num('Doložená jistina v EUR.', { minimum: 0 }),
          interest_amount: num('Doložený úrok v EUR.', { minimum: 0 }),
          fee_amount: num('Doložený poplatek v EUR.', { minimum: 0 }),
        }, ['other_item_id']),
      },
    }, ['id', 'bank_transaction_id']),
    write: true,
    run: async (c, a, tool) => {
      requireConfirm(a, 'zaúčtovat a přiřadit eurovou úhradu', 'pohyb ' + a.bank_transaction_id);
      const item = await c.get(`${BASE}/${seg(a.id)}`, null, tool);
      if (item?.currency !== 'EUR') throw new Error('NEPROVEDENO: nástroj je určen pro položku v EUR.');
      return c.post(`${BASE}/${seg(a.id)}/match-bank-transaction`,
        changed(a, ['bank_transaction_id', 'foreign_amount', 'principal_amount', 'interest_amount', 'fee_amount', 'items']), tool);
    },
  },
  {
    name: 'reverse_other_item_euro_payment',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Stornovat eurovou bankovní úhradu jiné pohledávky nebo závazku',
    description: 'Stornuje celý bankovní zápis eurové úhrady včetně kurzového rozdílu. Zachová historii a obnoví zůstatek. '
      + 'Vyžaduje token system_write a právo účtovat banku. Před potvrzením ukažte uživateli přesnou úhradu a doklad.',
    inputSchema: schema({
      confirm: CONFIRM,
      id: id('ID položky, jíž patří eurová bankovní úhrada.'),
      allocation_id: id('ID aktivní eurové úhrady z list_other_item_allocations.'),
    }, ['id', 'allocation_id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      requireConfirm(a, 'stornovat eurovou úhradu', 'úhrada ' + a.allocation_id);
      const base = `${BASE}/${seg(a.id)}/allocations`;
      const result = await c.get(base, null, tool);
      const payment = result?.items?.find((row) => Number(row.id) === a.allocation_id);
      if (payment?.principal_czk == null || payment?.reversed_on != null) {
        throw new Error('NEPROVEDENO: aktivní úhrada v EUR nebyla nalezena.');
      }
      return c.del(`${base}/${seg(a.allocation_id)}`, tool);
    },
  },
  read('list_other_item_kinds', 'Druhy ostatních položek',
    'Vestavěné druhy (builtin_code = hodnota `kind`) a vlastní druhy firmy po stranách, s příznakem vlastní číselné '
    + 'řady (own_series, series_prefix) a skrytí (is_active). `id` vlastního druhu se zadává jako `kind_id`, vestavěný '
    + 'druh se volí přes `kind`. V podvojném účetnictví nese druh účetní profil (`posting_profiles`: vznik, úhrada '
    + 'z banky a z pokladny; null na straně položky = účet položky) a vestavěný druh nezávazný návrh '
    + '(`posting_suggestion`). Nastavení druhů a profilů se mění ve webovém rozhraní.',
    {}, () => `${BASE}/kinds`),
  read('list_other_item_schedules', 'Opakování ostatních položek',
    'Rozvrhy opakování (měsíčně, čtvrtletně, ročně) se šablonou, stavem a příznakem automatického účtování, '
    + 'datem příští položky (`next_on`), číslem zdrojové položky a kdo rozvrh založil (`created_by_name`). '
    + '`source_item_id` vrátí jen rozvrh dané zdrojové položky.',
    { source_item_id: id('ID zdrojové položky; bez něj všechny rozvrhy firmy.') }, () => `${BASE}/schedules`,
    (a) => (a.source_item_id !== undefined ? { source_item_id: a.source_item_id } : null)),
  read('get_other_item_schedule', 'Detail opakování ostatní položky',
    'Rozvrh opakování včetně všech vygenerovaných dokladů (číslo, datum, stav) a data příští položky (`next_on`).',
    { id: id('ID rozvrhu.') }, (a) => `${BASE}/schedules/${seg(a.id)}`, () => null, ['id']),
  read('get_other_item_installments', 'Splátkový kalendář ostatní položky',
    'Termíny a částky splátek dokladu. Prázdný seznam znamená, že doklad kalendář nemá.',
    { item_id: id('ID dokladu.') }, (a) => `${BASE}/${seg(a.item_id)}/installments`, () => null, ['item_id']),

  {
    name: 'create_other_item',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Založit koncept ostatní pohledávky nebo závazku',
    description:
      'Založí KONCEPT ostatní pohledávky nebo závazku, např. nájem, půjčku, úvěr, leasing, kauci nebo pojistné. '
      + `${NO_POSTING} Kontaci zadej jedním protiúčtem (\`counter_account_code\`) nebo protiřádky `
      + '(`posting_lines`, součet v Kč). Pro EUR zadej částku v EUR; neznámý kurz vynech. Splátky nastav potom '
      + 'nástrojem set_other_item_installments, opakování create_other_item_schedule. Smlouvu nahranou '
      + 'nástrojem upload_document připojíš rovnou přes `document_id`.',
    inputSchema: schema({
      ...ITEM_INPUT,
      document_id: id('ID dokumentu (např. smlouvy z upload_document), který se ke konceptu připojí.'),
    }, ['side', 'title', 'issued_on', 'due_on', 'amount']),
    write: true,
    run: async (c, a, tool) => {
      assertKontace(a);
      if (cents(a.amount) === null) throw new Error('NEPROVEDENO: částka musí být kladná a zadaná na haléře.');
      if (a.posting_lines !== undefined) assertPostingLines(a.posting_lines, postingAmountCzk(a));
      // Dokument se ověří PŘED založením, ať po chybném ID nezůstane koncept bez smlouvy.
      if (a.document_id !== undefined) await c.get(`/documents/${seg(a.document_id)}`, null, tool);
      const item = await c.post(BASE, changed(a, ITEM_KEYS), tool);
      if (a.document_id === undefined) return item;
      const link = await c.post(`/documents/${seg(a.document_id)}/links`, {
        entity_type: 'other_item',
        entity_id: item?.id,
      }, tool);
      return { ...item, document_links: link?.links ?? link };
    },
  },
  read('get_other_item_loan_plan', 'Importovaný splátkový plán v EUR',
    'Vrátí složky, odhady, nevyčíslené hodnoty a zdroje importovaného úvěrového plánu.',
    { id: id('ID konceptu.') }, (a) => `${BASE}/${seg(a.id)}/loan-plan`, () => null, ['id']),
  {
    name: 'import_other_item_loan_plan',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Importovat EUR splátkový plán jako koncept',
    description: 'Nejdříve vrať náhled rozpisu. Bez rows načte rozpis přímo ze zdrojového CSV v Dokumentech. '
      + 'Po výslovném potvrzení ulož koncepty a jejich splátky v EUR. Opakování stejného rozpisu se přeskočí. '
      + 'Nedoložené částky ve strukturovaných rows musí být null a označeny unknown. '
      + 'Plán nic nezaúčtuje a nevytváří čerpání úvěru ani úhradu.',
    inputSchema: schema({
      confirm: CONFIRM,
      source_document_id: id('ID zdrojového dokumentu této firmy.'),
      rows: { type: 'array', minItems: 1, maxItems: 2500, items: schema({
        loan_reference: str('Identifikátor smlouvy nebo úvěrového účtu.', { minLength: 1, maxLength: 120 }),
        due_on: date('Termín splátky (YYYY-MM-DD).'),
        component: str('Složka splátky.', { enum: ['principal', 'interest', 'fee'] }),
        amount: nullable(num('Částka v EUR na centy. null znamená nevyčísleno.', { minimum: 0 })),
        quality: str('Doloženo v podkladu, odhad nebo nevyčísleno.', { enum: ['documented', 'estimate', 'unknown'] }),
      }, ['loan_reference', 'due_on', 'component', 'amount', 'quality']) },
    }, ['source_document_id']),
    write: true,
    run: (c, a, tool) => c.post(`${BASE}/loan-plan-import`, {
      ...changed(a, ['source_document_id', 'rows']), preview: a.confirm !== true,
    }, tool),
  },
  {
    name: 'set_other_item_dimensions',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Nastavit dimenze konceptu ostatní položky',
    description:
      'Nastaví dimenze hlavičky KONCEPTU ostatní pohledávky nebo závazku (středisko, projekt, vozidlo, '
      + 'vlastní dimenze). Hodnoty a jejich typy vrací list_dimensions; dosavadní dimenze vypíše '
      + 'get_document_dimensions s `document_type: other-items`. Uložení NAHRADÍ celou sadu hlavičky: typ, '
      + 'který nepošleš, se z dokladu odebere. Potvrzený či zaúčtovaný doklad a koncept z opakování '
      + `s automatickým účtováním nástroj odmítne. ${NO_POSTING}`,
    inputSchema: schema({
      id: id('ID konceptu.'),
      dimensions: {
        type: 'array',
        description: 'Všechny dimenze hlavičky, nejvýše jedna hodnota na typ. Prázdný seznam dimenze odebere.',
        maxItems: 50,
        items: schema({
          type_id: id('ID typu dimenze z list_dimensions.'),
          value_id: id('ID hodnoty dimenze z list_dimensions.'),
        }, ['type_id', 'value_id']),
      },
    }, ['id', 'dimensions']),
    write: true,
    run: async (c, a, tool) => {
      const rows = Array.isArray(a.dimensions) ? a.dimensions : [];
      const header = {};
      for (const [i, row] of rows.entries()) {
        if (!Number.isInteger(row?.type_id) || !Number.isInteger(row?.value_id)) {
          throw new Error(`NEPROVEDENO: dimenze ${i + 1} potřebuje celočíselné type_id a value_id.`);
        }
        if (Object.hasOwn(header, String(row.type_id))) {
          throw new Error(`NEPROVEDENO: typ dimenze ${row.type_id} je zadaný víckrát; na typ patří jedna hodnota.`);
        }
        header[String(row.type_id)] = row.value_id;
      }
      await loadDraft(c, a.id, tool, 'nastavit dimenze');
      return c.put(`/accounting/dimensions/documents/other-items/${seg(a.id)}`, { header }, tool);
    },
  },
  {
    name: 'update_other_item',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Upravit koncept ostatní pohledávky nebo závazku',
    description:
      'Upraví KONCEPT. Pošli jen pole, která se mají změnit; ostatní nástroj převezme ze současného stavu '
      + '(server přijímá jen celý doklad). Jediný protiřádek kontace se při změně částky přepočte, '
      + `u více protiřádků pošli nové \`posting_lines\`. Potvrzený či zaúčtovaný doklad nástroj odmítne. ${NO_POSTING} `
      + 'Koncept z opakování s automatickým účtováním lze upravit jen ve webovém rozhraní.',
    inputSchema: schema({ id: id('ID konceptu.'), ...ITEM_INPUT }, ['id']),
    write: true,
    run: async (c, a, tool) => {
      if (!ITEM_KEYS.some((key) => a[key] !== undefined)) {
        throw new Error('NEPROVEDENO: není co měnit; zadej aspoň jedno pole dokladu.');
      }
      const current = await loadDraft(c, a.id, tool, 'upravit');
      const body = updateBody(current, a);
      if (cents(body.amount) === null) throw new Error('NEPROVEDENO: částka musí být kladná a zadaná na haléře.');
      return c.put(`${BASE}/${seg(a.id)}`, body, tool);
    },
  },
  {
    name: 'delete_other_item',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Smazat koncept ostatní pohledávky nebo závazku',
    description:
      'Smaže KONCEPT (koncept z opakování se zruší). Potvrzený nebo zaúčtovaný doklad smazat nejde, '
      + 'to řeší účetní stornem v aplikaci. Koncept z opakování s automatickým účtováním lze smazat '
      + `jen ve webovém rozhraní. Bez \`confirm: true\` jen vypíše, co by se smazalo. ${NO_POSTING}`,
    inputSchema: schema({ id: id('ID konceptu.'), confirm: CONFIRM }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const current = await loadDraft(c, a.id, tool, 'smazat');
      requireConfirm(a, 'Smazat se má koncept', itemLabel(current));
      return { deleted: current, result: await c.del(`${BASE}/${seg(a.id)}`, tool) };
    },
  },
  {
    name: 'set_other_item_installments',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Nastavit splátkový kalendář',
    description:
      'Nastaví splátkový kalendář dokladu a NAHRADÍ JÍM CELÝ DOSAVADNÍ KALENDÁŘ; pošli vždy všechny splátky, '
      + 'ne jen změněné. Kalendář lze vyčíst z dokumentu (úvěrová nebo leasingová smlouva, splátkový '
      + 'kalendář banky): asistent ho z přiloženého dokumentu analyzuje a pošle jako data. Pravidla: 2 až 120 '
      + 'splátek, vzestupné termíny ne dříve než datum vzniku dokladu a kladné částky na haléře. Splátku úvěru '
      + 'nebo leasingu lze rozdělit na jistinu, úrok a poplatek (principal_amount, interest_amount, fee_amount; '
      + 'jejich součet je částka splátky). Částka dokladu je jistina: součet jistiny (u nerozdělené splátky celé '
      + 'částky) musí být přesně částka dokladu. Jen u neuhrazeného dokladu. Kalendář slouží k plánu cashflow, '
      + 'úrok a poplatek se zaúčtují až s úhradou splátky v aplikaci. '
      + `${NO_POSTING} Zrušení kalendáře: clear_other_item_installments.`,
    inputSchema: schema({
      item_id: id('ID dokladu.'),
      installments: {
        type: 'array',
        description: 'Všechny splátky v pořadí termínů.',
        minItems: 2,
        maxItems: 120,
        items: schema({
          due_on: date('Termín splátky (YYYY-MM-DD).'),
          amount: num('Částka splátky v měně dokladu (jistina + úrok + poplatek).', { exclusiveMinimum: 0 }),
          principal_amount: nullable(num('Jistina v měně dokladu.', { minimum: 0 })),
          interest_amount: nullable(num('Úrok v měně dokladu.', { minimum: 0 })),
          fee_amount: nullable(num('Poplatek v měně dokladu.', { minimum: 0 })),
          deductible_interest_amount: nullable(num('Jen daňová evidence, položka v Kč: daňově uznatelná '
            + 'část úroku splátky (0 až interest_amount). Vynechaná hodnota se převezme ze stávající splátky '
            + 'se stejným termínem, null ji smaže.', { minimum: 0 })),
        }, ['due_on', 'amount']),
      },
    }, ['item_id', 'installments']),
    write: true,
    run: async (c, a, tool) => {
      const rows = Array.isArray(a.installments) ? a.installments : [];
      const item = await c.get(`${BASE}/${seg(a.item_id)}`, null, tool);
      assertInstallments(item, rows);
      // Náhrada celého kalendáře nesmí tiše smazat uznatelnou část úroku zadanou v aplikaci.
      const existing = (await c.get(`${BASE}/${seg(a.item_id)}/installments`, null, tool))?.items ?? [];
      const keptDeductible = new Map(existing
        .filter((row) => row.deductible_interest_amount !== undefined && row.deductible_interest_amount !== null)
        .map((row) => [String(row.due_on), row.deductible_interest_amount]));
      return c.put(`${BASE}/${seg(a.item_id)}/installments`, {
        items: rows.map((row) => {
          if (!COMPONENTS.some((key) => row[key] !== undefined && row[key] !== null)) {
            return { due_on: row.due_on, amount: row.amount };
          }
          const out = { due_on: row.due_on, amount: row.amount, principal_amount: row.principal_amount ?? 0,
            interest_amount: row.interest_amount ?? 0, fee_amount: row.fee_amount ?? 0 };
          const deductible = row.deductible_interest_amount !== undefined
            ? row.deductible_interest_amount
            : keptDeductible.get(String(row.due_on));
          if (deductible !== undefined && deductible !== null && Number(deductible) <= Number(out.interest_amount)) {
            out.deductible_interest_amount = deductible;
          }
          return out;
        }),
      }, tool);
    },
  },
  {
    name: 'clear_other_item_installments',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Zrušit splátkový kalendář',
    description:
      'Zruší celý splátkový kalendář dokladu. Bez `confirm: true` jen vypíše, kolik splátek by zmizelo. '
      + NO_POSTING,
    inputSchema: schema({ item_id: id('ID dokladu.'), confirm: CONFIRM }, ['item_id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const item = await c.get(`${BASE}/${seg(a.item_id)}`, null, tool);
      const existing = (await c.get(`${BASE}/${seg(a.item_id)}/installments`, null, tool))?.items ?? [];
      if (existing.length === 0) {
        return { cleared: false, message: 'Doklad splátkový kalendář nemá, není co rušit.' };
      }
      requireConfirm(a, `Zrušit se má splátkový kalendář (${existing.length} splátek)`, itemLabel(item));
      return { cleared: existing, result: await c.put(`${BASE}/${seg(a.item_id)}/installments`, { items: [] }, tool) };
    },
  },
  {
    name: 'allocate_other_item_payment',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Přiřadit úhradu k ostatní položce',
    description:
      'Přiřadí jednu bankovní transakci (`bank_transaction_id`) NEBO jeden pokladní doklad (`cash_document_id`) '
      + 'k potvrzené nebo zaúčtované ostatní položce na zadanou částku. Kandidáty vypíše other_item_payment_candidates. '
      + 'Splátku, kterou úhrada hradí, určí server sám: otevřená splátka se zbytkem přesně ve výši částky, jinak první '
      + 'otevřená; přebytek pokryje další splátky. Server odmítne přeplatek, jinou měnu než Kč, platbu opačného směru, '
      + 'platbu bez volné částky i koncept. Je to zápis do evidence úhrad a vyžaduje potvrzení uživatele; nic se nezaúčtuje, '
      + 'jen se spáruje existující platba. Odpárování a účtování řeší účetní ve webovém rozhraní.',
    inputSchema: schema({
      item_id: id('ID ostatní položky.'),
      bank_transaction_id: id('ID bankovní transakce z other_item_payment_candidates. Zadej právě jedno z '
        + 'bank_transaction_id a cash_document_id.'),
      cash_document_id: id('ID pokladního dokladu z other_item_payment_candidates.'),
      amount: num('Přiřazená částka v Kč na haléře; nejvýše zbývající dluh položky a volná část platby.',
        { exclusiveMinimum: 0 }),
    }, ['item_id', 'amount']),
    write: true,
    run: (c, a, tool) => {
      if ((a.bank_transaction_id === undefined) === (a.cash_document_id === undefined)) {
        throw new Error('NEPROVEDENO: zadej právě jedno z bank_transaction_id a cash_document_id.');
      }
      if (!Number.isFinite(a.amount) || a.amount <= 0 || Math.round(a.amount * 100) / 100 !== a.amount) {
        throw new Error('NEPROVEDENO: amount musí být kladná částka na haléře.');
      }
      return c.post(`${BASE}/${seg(a.item_id)}/allocations`, {
        ...(a.bank_transaction_id !== undefined ? { bank_transaction_id: a.bank_transaction_id } : {}),
        ...(a.cash_document_id !== undefined ? { cash_document_id: a.cash_document_id } : {}),
        amount: a.amount,
      }, tool);
    },
  },
  {
    name: 'create_other_item_schedule',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Založit opakování ostatní položky',
    description:
      'Založí pravidelné opakování z existujícího dokladu (vzor se zkopíruje). Aplikace pak dopředu vytváří '
      + 'další doklady jako KONCEPTY; automatické účtování se přes API nezapíná a zůstává vypnuté. '
      + `${NO_POSTING} Doklad smí patřit jen do jednoho opakování.`,
    inputSchema: schema({
      item_id: id('ID vzorového dokladu (koncept, potvrzený nebo zaúčtovaný).'),
      frequency: str('Četnost.', { enum: ['monthly', 'quarterly', 'yearly'] }),
      ends_on: date('Poslední možné datum vzniku dokladu; bez zadání bez konce.'),
      title_template: nullable(str(TITLE_TEMPLATE, { maxLength: 255 })),
      title_sync_period: { type: 'boolean', description: TITLE_SYNC },
    }, ['item_id', 'frequency']),
    write: true,
    run: (c, a, tool) => c.post(`${BASE}/${seg(a.item_id)}/schedule`, {
      frequency: a.frequency,
      ...(a.ends_on !== undefined ? { ends_on: a.ends_on } : {}),
      ...(a.title_template !== undefined ? { title_template: a.title_template } : {}),
      ...(a.title_sync_period !== undefined ? { title_sync_period: a.title_sync_period } : {}),
      auto_post: false,
    }, tool),
  },
  {
    name: 'set_other_item_schedule_title',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Nastavit název dokladů opakování',
    description:
      'Nastaví šablonu názvu dokladů, které opakování ostatní položky vytvoří od teď. Už vytvořené doklady se '
      + 'nepřejmenují. Vynechané pole zachová uloženou hodnotu (server); šablonu zrušíte hodnotou null. U opakování '
      + `s automatickým účtováním název mění jen účetní ve webovém rozhraní. ${NO_POSTING}`,
    inputSchema: schema({
      id: id('ID rozvrhu opakování.'),
      title_template: nullable(str(TITLE_TEMPLATE, { maxLength: 255 })),
      title_sync_period: { type: 'boolean', description: TITLE_SYNC },
    }, ['id']),
    write: true,
    // Vynechané pole server zachová, proto se posílají jen zadaná.
    run: (c, a, tool) => c.put(`${BASE}/schedules/${seg(a.id)}/title`, {
      ...(a.title_template !== undefined ? { title_template: a.title_template } : {}),
      ...(a.title_sync_period !== undefined ? { title_sync_period: a.title_sync_period } : {}),
    }, tool),
  },
  {
    name: 'set_other_item_schedule_status',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Pozastavit nebo obnovit opakování',
    description:
      'Pozastaví (paused) nebo obnoví (active) opakování ostatní položky. Obnovit lze jen opakování bez '
      + 'automatického účtování; to s automatikou obnovuje účetní ve webovém rozhraní. Automatiku nástroj '
      + `nemění. ${NO_POSTING}`,
    inputSchema: schema({
      id: id('ID rozvrhu opakování.'),
      status: str('Nový stav.', { enum: ['active', 'paused'] }),
    }, ['id', 'status']),
    write: true,
    run: async (c, a, tool) => {
      if (a.status === 'active') {
        const schedule = await c.get(`${BASE}/schedules/${seg(a.id)}`, null, tool);
        if (schedule?.auto_post) {
          throw new Error('NEPROVEDENO: opakování má zapnuté automatické účtování; obnovit ho může jen '
            + 'účetní ve webovém rozhraní.');
        }
      }
      return c.put(`${BASE}/schedules/${seg(a.id)}/status`, { status: a.status }, tool);
    },
  },
];
