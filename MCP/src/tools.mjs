/**
 * Katalog MCP nástrojů nad veřejným API MyÚčta.
 *
 * ZÁMĚRNÝ ROZSAH: fakturace (vč. vystavování), zakázky, dokumenty, kniha jízd,
 * přehled zaplacených a nezaplacených dokladů, statistika a reporting, daně
 * a účetnictví ke čtení, e-shop se skladem.
 *
 * ÚČETNÍ A DAŇOVÁ VRSTVA JE JEDNOSMĚRNÁ — jen čtení, nikdy zápis. Odhad DPH,
 * obratovka, rozvaha, výsledovka i saldo jsou přesně ta čísla, kvůli kterým se
 * integrace staví, takže je nabízíme. Ale zaúčtování, storno zápisu, uzavření
 * období, zaevidování opravy podle § 46 / § 74b ani odeslání podání na EPO
 * v katalogu nejsou a nikdy nesmí být: jsou to úkony s daňovou odpovědností,
 * kde chyba znamená opravné podání, a model nemá jak doložit jejich správnost.
 * Vynucuje to i server ({@see \MyInvoice\Middleware\ApiScopeMiddleware}), takže
 * i kdyby sem někdo zápisový nástroj přidal, dostane 403.
 *
 * Výjimkou jsou KONCEPTY OSTATNÍCH POHLEDÁVEK A ZÁVAZKŮ
 * (other-item-tools.mjs): založení, úprava a smazání konceptu, splátkový
 * kalendář a opakování bez automatického účtování. Do deníku se tím nic
 * nezapisuje. Přiřazení úhrady k ostatní položce (allocate_other_item_payment) jen
 * spáruje existující platbu. Potvrzení a zaúčtování, storno, přeúčtování, odpárování úhrad,
 * generování opakování ani zapnutí automatického účtování v katalogu nejsou
 * a server je tokenu odmítne (`BEARER_WRITE_EXCEPTIONS` je výčet metoda + cesta).
 * Druhou výjimkou jsou ANALYTICKÉ ÚČTY OSNOVY (create_analytic_account,
 * update_analytic_account): koncept potřebuje analytiku dřív, než ho účetní
 * zaúčtuje, a založení účtu nic neúčtuje. Syntetiku a mazání účtu server
 * tokenu odmítne. Třetí jsou DIMENZE KONCEPTU vydané a přijaté faktury
 * (set_invoice_dimensions, set_purchase_invoice_dimensions): koncept nemá
 * v deníku nic, co by se přerazítkovalo.
 *
 * Storno ani zrušení storna ZAÚČTOVANÉ faktury (cancel_invoice, cancel_purchase_invoice,
 * uncancel_invoice) MCP neprovede: stornovalo by nebo mazalo zápis v deníku. Odmítne
 * ho nástroj i server (`SessionOnlyAccountingAct`). Automatické zaúčtování při
 * vystavení a přijetí, které si firma zapnula, je volba firmy a probíhá stejně jako
 * z aplikace.
 *
 * E-SHOP A SKLAD JSOU NAOPAK OBOUSMĚRNÉ — katalog zboží, číselníky, ceny,
 * dodavatelé, média, sklady, skladové doklady i inventury se dají přes API
 * i zapisovat. Zápis do skladu není daňový úkon: pohyb jde vždy dohledat ve
 * skladové knize a zaúčtovaný doklad lze stornovat protidokladem, takže se
 * chyba dá napravit v aplikaci. Účetní dopad vzniká až v účetní vrstvě, která
 * pro token zůstává jen ke čtení.
 *
 * Každý nástroj: { name, title, description, inputSchema, write, destructive,
 *                  run(client, args, toolName) }
 * `write: true`      = mění data; klient je odmítne v režimu MYUCTO_READ_ONLY.
 * `destructive: true`= maže nebo nevratně přepisuje; vyžaduje `confirm: true`
 *                      (viz {@see confirmed}) a hlásí se jako destructiveHint.
 */

import { NOT_IN_CLIENT_CATALOG } from './api-contracts.mjs';
import { ACCOUNTING_CONTEXT_TOOLS } from './accounting-context-tools.mjs';
import { PROPERTY_ACCOUNTING_READ_TOOLS } from './property-accounting-read-tools.mjs';
import { PROPERTY_UNIT_LEGAL_ROLE_TOOLS } from './property-unit-legal-role-tools.mjs';
import { NONPROFIT_RESOURCE_TOOLS } from './nonprofit-resource-tools.mjs';
import { NONPROFIT_MEMBERSHIP_READ_TOOLS } from './nonprofit-membership-read-tools.mjs';
import { DIMENSION_TOOLS, DIMENSION_FILTER, dimensionQuery } from './dimension-tools.mjs';
import { AUDIT_TOOLS } from './audit-tools.mjs';
import {
  INVOICE_TOOLS, PAYMENT_SCHEDULE_INPUT, withPaymentSchedule, checkCreatedSchedule,
} from './invoice-tools.mjs';
import { PURCHASE_TOOLS } from './purchase-tools.mjs';
import { OTHER_ITEM_TOOLS } from './other-item-tools.mjs';
import {
  CONFIRM, DOCUMENT_ENTITY_TYPES, ISSUED_PAYMENT_METHODS, PAYMENT_METHOD_HELP, changed, confirmed, merged,
  nullIfEmpty, requireConfirm, seg,
} from './tool-shared.mjs';
import { FILE_TOOLS } from './file-tools.mjs';
import { BANK_TOOLS } from './bank-tools.mjs';
import { CLIENT_TOOLS } from './client-tools.mjs';
import { ACCOUNTING_READ_TOOLS } from './accounting-read-tools.mjs';
// Faktury: číselníky a dimenze konceptu (track mcp-fix).
import { CODEBOOK_TOOLS } from './codebook-tools.mjs';
import { DOCUMENT_DIMENSION_TOOLS } from './document-dimension-tools.mjs';

import { API_INVOICES_TOOLS } from './invoices-api-tools.mjs';

import { API_BANK_TOOLS } from './bank-api-tools.mjs';

import { API_PURCHASE_TOOLS } from './purchase-api-tools.mjs';



import { API_DOCUMENTS_TOOLS } from './documents-api-tools.mjs';

import { API_LOGBOOK_TOOLS } from './logbook-api-tools.mjs';

import { API_ACCOUNTING_TOOLS } from './accounting-api-tools.mjs';

import { API_ASSETS_TOOLS } from './assets-api-tools.mjs';

import { API_REPORTS_TOOLS } from './reports-api-tools.mjs';

import { API_OTHER_ITEMS_TOOLS } from './other-items-api-tools.mjs';

import { API_CODEBOOKS_TOOLS } from './codebooks-api-tools.mjs';

import { API_SUPPLIERS_TOOLS } from './suppliers-api-tools.mjs';

import { API_PROPERTY_TOOLS } from './property-api-tools.mjs';

import { API_NONPROFIT_TOOLS } from './nonprofit-api-tools.mjs';

import { API_STOCK_TOOLS } from './stock-api-tools.mjs';

const str = (description, extra = {}) => ({ type: 'string', description, ...extra });
const int = (description, extra = {}) => ({ type: 'integer', description, ...extra });
const num = (description, extra = {}) => ({ type: 'number', description, ...extra });
const bool = (description) => ({ type: 'boolean', description });
const date = (description) => ({ type: 'string', format: 'date', description });

const schema = (properties = {}, required = []) => ({
  type: 'object',
  properties,
  required,
  additionalProperties: false,
});

const ACCOUNT_CODE_RE = /^[0-9A-Za-z.]{3,10}$/;

/**
 * Syntetický účet, pod který analytika patří: 378.800 → 378, 378800 → 378.
 * Server bere `parent_code` doslova a neexistující rodič vrátí 404.
 */
function analyticParentCode(a) {
  if (a.parent_code !== undefined) return a.parent_code;
  const code = String(a.account_code ?? '');
  if (code.includes('.')) return code.slice(0, code.indexOf('.'));
  if (/^\d{4,}$/.test(code)) return code.slice(0, 3);
  throw new Error('NEPROVEDENO: z čísla účtu nejde poznat syntetický účet; zadej `parent_code`, např. 378.');
}

const PAGING = {
  page: int('Stránka, od 1.', { minimum: 1 }),
  per_page: int('Počet záznamů na stránku (5–200, výchozí 50).', { minimum: 5, maximum: 200 }),
};

/** Stránkování endpointů, které jedou na limit/offset místo page/per_page. */
const WINDOW = {
  limit: int('Počet záznamů (1–500, výchozí 100).', { minimum: 1, maximum: 500 }),
  offset: int('Kolik záznamů přeskočit (výchozí 0).', { minimum: 0 }),
};

// ────────────────────────────────────────────────────────────────────────────
// Pojistka nevratných operací
// ────────────────────────────────────────────────────────────────────────────

// CONFIRM, requireConfirm, confirmed, changed a merged žijí v tool-shared.mjs,
// aby je mohly sdílet i doménové katalogy bez cyklického importu.

/** Popisek záznamu do potvrzovací hlášky — kód a název tak, jak je vidí uživatel. */
const nameOf = (row, fallbackId) => {
  const code = row?.code ?? row?.sku ?? row?.doc_number ?? '';
  const name = row?.name ?? row?.description ?? row?.title ?? '';
  const text = [code, name].filter(Boolean).join(' — ');
  return text || `#${row?.id ?? fallbackId ?? '?'}`;
};

const PROJECT_FIELDS = [
  'client_id', 'name', 'status', 'currency_id', 'hourly_rate', 'payment_due_days',
  'payment_due_unit', 'default_revenue_category_id', 'project_number', 'contract_number',
  'budget_total', 'budget_yearly', 'budget_monthly', 'requires_work_report_approval',
  'note', 'billing_emails', 'billing_emails_mode',
];

const PROJECT_INPUT = {
  id: int('ID zakázky při úpravě; bez ID se založí nová.'),
  client_id: int('ID odběratele. U nové zakázky povinné; při úpravě se nemění.'),
  name: str('Název zakázky.', { maxLength: 190 }),
  status: str('Stav zakázky.', { enum: ['active', 'paused', 'closed'] }),
  currency_id: int('ID měny; bez zadání výchozí měna firmy.'),
  hourly_rate: num('Výchozí hodinová sazba.', { minimum: 0 }),
  payment_due_days: int('Splatnost 1–365 dní. U nové zakázky povinné.', { minimum: 1, maximum: 365 }),
  payment_due_unit: str('Jednotka splatnosti.', { enum: ['days', 'month'] }),
  default_revenue_category_id: int(
    'Výchozí kategorie tržby. Změna může doplnit kategorii i do dosavadních nezařazených faktur zakázky.',
  ),
  project_number: str('Interní číslo zakázky.', { maxLength: 50 }),
  contract_number: str('Číslo smlouvy.', { maxLength: 50 }),
  budget_total: num('Celkový rozpočet.', { minimum: 0 }),
  budget_yearly: num('Roční rozpočet.', { minimum: 0 }),
  budget_monthly: num('Měsíční rozpočet.', { minimum: 0 }),
  requires_work_report_approval: bool('Vyžadovat schválení výkazu práce před vystavením.'),
  note: str('Interní poznámka.'),
  billing_emails: {
    type: 'array',
    description: 'Až tři fakturační e-maily zakázky.',
    maxItems: 3,
    items: schema({
      email: str('E-mailová adresa.'),
      position: int('Pozice 1–3.', { minimum: 1, maximum: 3 }),
      label: str('Volitelný popisek, např. účetní.'),
      usages: {
        type: 'array',
        description: 'Použití e-mailu; prázdné pole znamená všechny typy zpráv.',
        items: { type: 'string', enum: ['documents', 'reminders', 'approvals'] },
      },
    }, ['email', 'position']),
  },
  billing_emails_mode: str('Kombinace s kontakty odběratele.', { enum: ['auto', 'append', 'replace'] }),
};

const LOGBOOK_CAR_FIELDS = [
  'registration', 'name', 'brand', 'model', 'vin', 'fuel_type', 'odometer_start',
  'odometer_start_date', 'is_default', 'is_archived', 'note',
];
const LOGBOOK_CAR_INPUT = {
  id: int('ID vozidla při úpravě; bez ID se založí nové.'),
  registration: str('Registrační značka. U nového vozidla povinná.', { maxLength: 20 }),
  name: str('Vlastní název vozidla.'),
  brand: str('Značka.'),
  model: str('Model.'),
  vin: str('VIN.'),
  fuel_type: str('Druh paliva.', { enum: ['diesel', 'petrol', 'lpg', 'cng', 'electric', 'hybrid', 'other'] }),
  odometer_start: int('Počáteční stav tachometru v km.', { minimum: 0 }),
  odometer_start_date: date('Datum počátečního stavu tachometru.'),
  is_default: bool('Výchozí vozidlo knihy jízd.'),
  is_archived: bool('Archivované vozidlo.'),
  note: str('Poznámka.'),
};

const LOGBOOK_TRIP_FIELDS = [
  'car_id', 'trip_date', 'time_start', 'time_end', 'odometer_start', 'odometer_end',
  'distance_km', 'category_id', 'purpose', 'origin', 'destination', 'note',
];
const LOGBOOK_TRIP_INPUT = {
  id: int('ID jízdy při úpravě; bez ID se založí nová.'),
  car_id: int('ID vozidla. U nové jízdy povinné.'),
  trip_date: date('Datum jízdy. U nové jízdy povinné.'),
  time_start: str('Čas odjezdu, např. 08:30.'),
  time_end: str('Čas příjezdu, např. 10:15.'),
  odometer_start: int('Tachometr před jízdou.', { minimum: 0 }),
  odometer_end: int('Tachometr po jízdě.', { minimum: 0 }),
  distance_km: num('Ujetá vzdálenost; bez zadání se dopočte z tachometru.', { exclusiveMinimum: 0 }),
  category_id: int('Kategorie cesty. U nové jízdy povinná — soukromou/služební povahu nikdy neodhaduj.'),
  purpose: str('Účel cesty.'),
  origin: str('Místo odjezdu.'),
  destination: str('Cíl cesty.'),
  note: str('Poznámka.'),
};

const LOGBOOK_FUELING_FIELDS = [
  'car_id', 'fueled_date', 'fueled_time', 'fuel_type', 'quantity', 'unit', 'unit_price',
  'amount_without_vat', 'amount_vat', 'amount_with_vat', 'currency', 'odometer', 'station',
  'vendor_id', 'receipt_number', 'note',
];

const payrollEmploymentFrom = (detail, employmentId) => {
  const person = detail?.person ?? detail;
  const employment = person?.employments?.find((row) => Number(row?.id) === Number(employmentId));
  if (!employment) throw new Error(`Pracovní vztah #${employmentId} u zaměstnance nebyl nalezen.`);
  return employment;
};

const LOGBOOK_FUELING_INPUT = {
  id: int('ID tankování při úpravě; bez ID se založí nové.'),
  car_id: int('ID vozidla.'),
  fueled_date: date('Datum tankování. U nového záznamu povinné.'),
  fueled_time: str('Čas tankování.'),
  fuel_type: str('Druh paliva.'),
  quantity: num('Množství paliva.', { exclusiveMinimum: 0 }),
  unit: str('Jednotka, typicky l nebo kWh.'),
  unit_price: num('Cena za jednotku.', { minimum: 0 }),
  amount_without_vat: num('Částka bez DPH.', { minimum: 0 }),
  amount_vat: num('Částka DPH.', { minimum: 0 }),
  amount_with_vat: num('Celková částka včetně DPH. U nového záznamu povinná.', { exclusiveMinimum: 0 }),
  currency: str('Kód měny, např. CZK.', { minLength: 3, maxLength: 3 }),
  odometer: int('Stav tachometru.', { minimum: 0 }),
  station: str('Čerpací stanice.'),
  vendor_id: int('ID dodavatele.'),
  receipt_number: str('Číslo účtenky.'),
  note: str('Poznámka.'),
};

// ────────────────────────────────────────────────────────────────────────────
// Pomocné funkce pro výkazy práce
// ────────────────────────────────────────────────────────────────────────────

const rows = (payload) => {
  if (Array.isArray(payload)) return payload;
  return payload?.data ?? payload?.items ?? payload?.projects ?? [];
};

/**
 * Hodinová sazba pro řádek výkazu: zakázka → odběratel → výchozí sazba firmy.
 *
 * Stejné pořadí, v jakém se sazba dědí v aplikaci. Nulová hodnota se bere jako
 * „nevyplněno" a jde se o úroveň výš — jinak by prázdná sazba na zakázce tiše
 * vyrobila výkaz za nula korun.
 */
async function resolveHourlyRate(client, { projectId, clientId }, tool) {
  const source = [];

  if (projectId) {
    const project = await client.get(`/projects/${seg(projectId)}`, null, tool);
    const rate = Number(project?.hourly_rate ?? 0);
    if (rate > 0) return { rate, from: `zakázka „${project.name ?? projectId}"` };
    source.push('zakázka nemá sazbu');
  }
  if (clientId) {
    const c = await client.get(`/clients/${seg(clientId)}`, null, tool);
    const rate = Number(c?.hourly_rate ?? 0);
    if (rate > 0) return { rate, from: `odběratel „${c.company_name ?? clientId}"` };
    source.push('odběratel nemá sazbu');
  }

  const supplier = await client.get('/settings/supplier', null, tool);
  const rate = Number(supplier?.default_hourly_rate ?? 0);
  if (rate > 0) return { rate, from: 'výchozí sazba firmy' };

  throw new Error(
    'Nepodařilo se určit hodinovou sazbu ('
    + [...source, 'firma nemá výchozí sazbu'].join(', ')
    + '). Zadejte ji parametrem `rate`, nebo ji doplňte na zakázce.',
  );
}

/**
 * Najde koncept faktury, do jehož výkazu se má zapisovat.
 *
 * Když uživatel jmenuje jen zakázku nebo odběratele („výkaz pro AVYX"), musíme
 * doklad dohledat. Při víc než jednom konceptu se ZÁMĚRNĚ nehádá — vrátí se
 * seznam kandidátů a rozhodne uživatel. Zapsat hodiny na cizí doklad je horší
 * než se doptat.
 */
async function resolveDraftInvoice(client, args, tool) {
  if (args.invoice_id) {
    return { invoiceId: Number(args.invoice_id) };
  }

  const needle = String(args.project ?? args.client ?? '').trim();
  if (needle === '') {
    throw new Error('Zadejte `invoice_id`, nebo název zakázky (`project`) či odběratele (`client`).');
  }

  let projectId = null;
  let clientId = null;

  if (args.project) {
    const found = rows(await client.get('/projects', { per_page: 200 }, tool))
      .filter((p) => String(p.name ?? '').toLowerCase().includes(needle.toLowerCase()));
    if (found.length === 0) throw new Error(`Zakázka „${needle}" nenalezena.`);
    if (found.length > 1) {
      throw new Error(
        `Názvu „${needle}" odpovídá víc zakázek: `
        + found.map((p) => `${p.name} (id ${p.id})`).join(', ')
        + '. Upřesněte prosím, o kterou jde.',
      );
    }
    projectId = found[0].id;
    clientId = found[0].client_id ?? null;
  } else {
    const found = rows(await client.get('/clients', { q: needle, per_page: 50 }, tool));
    if (found.length === 0) throw new Error(`Odběratel „${needle}" nenalezen.`);
    if (found.length > 1) {
      throw new Error(
        `Názvu „${needle}" odpovídá víc odběratelů: `
        + found.map((c) => `${c.company_name} (id ${c.id})`).join(', ')
        + '. Upřesněte prosím, o kterého jde.',
      );
    }
    clientId = found[0].id;
  }

  // Výkaz i položky jde měnit jen u konceptu — vystavený doklad je uzamčený.
  const grouped = await client.get('/invoices', {
    per_page: 200,
    filter: { status: 'draft', client_id: clientId, project_id: projectId },
  }, tool);

  const drafts = rows(grouped).flatMap((g) => g.invoices ?? [g]);
  if (drafts.length === 0) {
    throw new Error(
      `Pro „${needle}" není žádný koncept faktury, který by šlo upravit. `
      + 'Založte koncept v aplikaci, nebo použijte `create_invoice`.',
    );
  }
  if (drafts.length > 1) {
    throw new Error(
      `Konceptů je víc: `
      + drafts.map((i) => `#${i.id}${i.varsymbol ? ` (${i.varsymbol})` : ''}`).join(', ')
      + '. Zadejte prosím `invoice_id`.',
    );
  }

  return { invoiceId: Number(drafts[0].id), projectId, clientId };
}

// ────────────────────────────────────────────────────────────────────────────
// Úprava konceptu faktury
//
// PUT /invoices/{id} přepisuje sloupce hlavičky tím, co přijde (chybějící pole
// by vynuloval nebo nahradil výchozí hodnotou odběratele), a položky nahrazuje
// celé (DELETE + INSERT). Nástroje proto vždy posílají kompletní hlavičku
// a všechny položky sloučené ze současného stavu, stejně jako editor v aplikaci.
// ────────────────────────────────────────────────────────────────────────────

/** Pole hlavičky, která editor posílá zpět; bez nich by je PUT přepsal. */
const INVOICE_HEADER_FIELDS = [
  'invoice_type', 'client_id', 'project_id', 'issue_date', 'tax_date', 'due_date',
  'currency_id', 'reverse_charge', 'is_simplified', 'price_level_id', 'prices_include_vat',
  'income_tax_exempt', 'income_tax_exempt_reason', 'language', 'supplier_order_number', 'invoice_description', 'internal_note',
  'payment_variable_symbol', 'note_above_items', 'note_below_items', 'advance_paid_amount',
  'discount_percent', 'payment_method', 'rounding_mode', 'auto_send_reminders', 'varsymbol',
  'vat_classification_code', 'revenue_category', 'revenue_category_id', 'calendar_contract_ref',
];

/**
 * Změna některého z těchto polí mění daňové zařazení řádků (tuzemsko / EU / OSS,
 * přenesená povinnost, rok sazby). Klasifikaci a OSS sloupce položek pak musí
 * server odvodit znovu, jinak by na dokladu zůstaly kódy pro starý stav.
 */
const INVOICE_TAX_CONTEXT = ['invoice_type', 'client_id', 'issue_date', 'tax_date', 'reverse_charge'];

const INVOICE_ITEM_OSS_FIELDS = [
  'oss_applicable', 'oss_consumer_country', 'oss_rate_type', 'oss_supply_type',
  'oss_exchange_rate', 'oss_exchange_rate_date', 'oss_taxable_amount_return',
  'oss_vat_amount_return', 'oss_original_period', 'oss_needs_manual_review',
];

/**
 * Všechna pole řádku, která server při náhradě položek přijímá (`InvoiceRepository::replaceItems`,
 * DELETE + INSERT). Co tu chybí, to úprava konceptu přes MCP na řádku smaže. Ceníková cena
 * (`list_unit_price`) jde zpět i po změně ceny, procento slevy dopočítá server. `id` řádku
 * server neukládá, ale páruje podle něj vazbu na výkaz práce a výběr sériových čísel.
 *
 * Úplnost hlídá test `item-field-coverage.test.mjs` proti sloupcům `invoice_items`
 * v `db/schema.snapshot.json`: nový sloupec tabulky test shodí, dokud ho někdo nepřidá
 * sem, nebo vědomě mezi sloupce, které dopočítává server.
 */
export const INVOICE_ITEM_FIELDS = [
  'id', 'item_kind', 'description', 'quantity', 'duration_minutes', 'unit', 'unit_price_without_vat',
  'list_unit_price', 'manual_price', 'vat_rate_id', 'order_index', 'vat_classification_code',
  'stock_item_id', 'warehouse_id', 'small_asset_id', 'asset_id', 'accrual_from', 'accrual_to',
  'tracking_allocations', 'revenue_account_code', 'counter_account_code', 'posting_rule_key',
  'seller_item_code', 'linked_work_report_id', 'work_report_billing_key', 'advance_invoice_id', ...INVOICE_ITEM_OSS_FIELDS,
  // Řádek recyklačního příspěvku: typ, vazba na řádek zboží a snímek sazby (migrace 2408).
  'fee_type_id', 'parent_item_id', 'fee_rate_basis', 'fee_weight_kg', 'fee_rate', 'fee_rate_currency', 'fee_exchange_rate',
];

/**
 * Účetní a daňová pole položky vydané faktury, která jde zadat nebo změnit. Účet položky
 * ověří server proti osnově firmy (`ProductPostingDefaults::validateIssuedItemAccount`).
 */
const INVOICE_ITEM_ACCOUNTING = {
  revenue_account_code: str(
    'Účet položky (Dal), typicky výnos 6xx, u přefakturace i rozvahový nebo nákladový. Bez zadání '
    + 'se vezme účet zboží, kategorie nebo předkontace dokladu. Seznam účtů vrátí `chart_of_accounts`.',
    { maxLength: 10 },
  ),
  counter_account_code: str(
    'Protiúčet řádku (MD), pohledávka, typicky 311. Na jednom dokladu smí být jen jeden protiúčet.',
    { maxLength: 10 },
  ),
  posting_rule_key: str('Předkontace řádku: `key` z `list_posting_rules`. Doplní účty, které řádek sám nemá.', { maxLength: 64 }),
  vat_classification_code: str(
    'Kód členění pro přiznání DPH a kontrolní hlášení: `code` z `list_vat_classifications` (strana `sale`), '
    + 'např. 1m (prodej dlouhodobého majetku) nebo 26 (vývoz). Zadávej jen na výslovný pokyn; bez něj ho '
    + 'server odvodí ze sazby, odběratele a přenesené povinnosti.',
  ),
};
const INVOICE_ITEM_ACCOUNTING_KEYS = Object.keys(INVOICE_ITEM_ACCOUNTING);

/** Slevové řádky generuje server z `discount_percent`; zpět se neposílají. */
const isDiscountRow = (item) => (item?.item_kind ?? 'standard') === 'discount';

/** Textový řádek (`item_kind: "text"`) nese jen popis, bez částky. */
const isTextRow = (item) => item?.item_kind === 'text';

/** Položky dokladu bez systémových slevových řádků, v pořadí jako na dokladu. */
export const invoiceLines = (invoice) => (invoice?.items ?? []).filter((item) => !isDiscountRow(item));

/** Načte doklad a ověří, že je to koncept; vystavený se opravuje jinak. */
export async function loadDraftInvoice(c, invoiceId, tool) {
  const invoice = await c.get(`/invoices/${seg(invoiceId)}`, null, tool);
  if (invoice?.status !== 'draft') {
    throw new Error(
      `Faktura #${invoiceId}${invoice?.varsymbol ? ` (${invoice.varsymbol})` : ''} není koncept `
      + `(stav „${invoice?.status ?? '?'}"), proto ji nelze upravit. Vystavený doklad se opravuje `
      + 'opravným daňovým dokladem (dobropisem), nebo se stornuje: `cancel_invoice`.',
    );
  }
  return invoice;
}

/**
 * Řádek tak, jak ho vrátil server, připravený k odeslání zpět.
 *
 * Nezměněné řádky si nesou všechna skrytá pole (časové rozlišení, sklad, majetek,
 * OSS, pořadí). `rederive` je zahodí jen tam, kde by po změně sazby nebo daňového
 * kontextu hlavičky lhala; server je pak dopočítá stejně jako u nové položky.
 */
export function lineForPut(item, { rederive = false } = {}) {
  const out = {};
  for (const key of INVOICE_ITEM_FIELDS) {
    if (item[key] !== undefined) out[key] = item[key];
  }
  if (rederive) {
    delete out.vat_classification_code;
    for (const key of INVOICE_ITEM_OSS_FIELDS) delete out[key];
  }
  return out;
}

/**
 * Najde řádek podle `item_id`, nebo podle pořadí (1 = první položka, slevové
 * řádky se nepočítají). Pořadí odpovídá tomu, jak položky vidí uživatel.
 */
function pickInvoiceLine(lines, a) {
  if (a.item_id !== undefined) {
    const index = lines.findIndex((item) => Number(item.id) === Number(a.item_id));
    if (index < 0) throw new Error(`Položka #${a.item_id} na dokladu není.`);
    return index;
  }
  if (a.row !== undefined) {
    const row = Number(a.row);
    if (!(row >= 1 && row <= lines.length)) {
      throw new Error(`Doklad má ${lines.length} položek, položka ${a.row} neexistuje.`);
    }
    return row - 1;
  }
  throw new Error('Zadejte `item_id`, nebo pořadí položky `row` (od 1). Obojí vrátí `get_invoice`.');
}

/**
 * Kompletní PUT payload konceptu: hlavička ze současného stavu přebitá změnami
 * a celý seznam položek. Měna se mění kódem (`currency`), server k ní načte kurz.
 *
 * Odvozené hodnoty hlavičky se po změně vstupu neposílají, jinak by uložená
 * hodnota přebila přepočet: kód členění DPH hlavičky po změně daňového kontextu
 * (`rederive`, server ho odvodí znovu, `UpdateInvoiceAction::mergeStoredHeader`)
 * a starý text kategorie tržby po změně `revenue_category_id`.
 */
export function draftPayload(invoice, changes, lines, { rederive = false } = {}) {
  const header = merged(invoice, changes, INVOICE_HEADER_FIELDS);
  if (changes.currency !== undefined) {
    // Explicitní null: server pak měnu dohledá podle kódu (InvoiceDefaults) místo toho,
    // aby doplnil uloženou (`UpdateInvoiceAction::mergeStoredHeader`); bez něj byla změna měny tichý no-op.
    header.currency_id = null;
    header.currency = changes.currency;
  }
  if (rederive && changes.vat_classification_code === undefined) delete header.vat_classification_code;
  if (changes.revenue_category_id !== undefined) delete header.revenue_category;
  for (const key of INVOICE_OPTIONAL_HEADER_FIELDS) {
    if (changes[key] !== undefined) header[key] = changes[key];
  }
  return { ...header, items: lines };
}

/**
 * Sloupce hlavičky, které server zapisuje jen s klíčem v těle a jinak je nechá být.
 * Posílají se proto jen při změně.
 */
const INVOICE_OPTIONAL_HEADER_FIELDS = [
  'exchange_rate', 'number_series_id', 'branding_profile_id', 'cash_register_id', 'hide_customer_on_pdf',
];

/**
 * Pole hlavičky vydané faktury společná pro `create_invoice` a `update_invoice`.
 * Číselníky k ID: `list_number_series`, `list_price_levels`, `list_cash_registers`,
 * `list_branding_profiles`, `list_revenue_categories`, `list_vat_classifications`.
 */
const INVOICE_HEADER_INPUT = {
  payment_method: str(`${PAYMENT_METHOD_HELP} Kartou přes platební bránu na e-shopu \`card_online\`.`, { enum: ISSUED_PAYMENT_METHODS }),
  cash_register_id: int(
    'Jen `payment_method: "cash"`: pokladna (`list_cash_registers`), do které se platba inkasuje. Po vystavení '
    + 'z ní vznikne příjmový pokladní doklad. 0 volbu zruší.',
    { minimum: 0 },
  ),
  number_series_id: int(
    'Číselná řada dokladu (`list_number_series` s `document: "invoices"`). Bez zadání výchozí řada; '
    + 'číslo se přidělí při vystavení.',
    { minimum: 1 },
  ),
  price_level_id: int('Cenová hladina dokladu (`list_price_levels`). 0 = hladina odběratele.', { minimum: 0 }),
  branding_profile_id: int(
    'Brandingový profil (logo, hlavička, bankovní účet na PDF), `list_branding_profiles`. 0 = výchozí identita firmy.',
    { minimum: 0 },
  ),
  is_simplified: bool('Zjednodušený daňový doklad (§ 30 ZDPH, do 10 000 Kč s DPH). U nového nemusí mít odběratele.'),
  hide_customer_on_pdf: bool('Nevypisovat odběratele na PDF (jen u zjednodušeného dokladu).'),
  rounding_mode: str(
    'Zaokrouhlení celkové částky: `auto` = na koruny jen u hotovosti, `none` = bez zaokrouhlení, '
    + '`whole_czk` = na celé koruny kromě platby kartou, `whole_czk_card` = na celé koruny i u karty, `whole_czk_advance` = totéž i pro zálohové faktury.',
    { enum: ['auto', 'none', 'whole_czk', 'whole_czk_card', 'whole_czk_advance'] },
  ),
  vat_classification_code: str(
    'Kód členění DPH hlavičky (`list_vat_classifications`, strana `sale`). Jen na výslovný pokyn; '
    + 'bez něj ho server odvodí z položek, odběratele a přenesené povinnosti.',
  ),
  auto_send_reminders: bool('Posílat k dokladu automatické upomínky po splatnosti.'),
  income_tax_exempt: bool('Příjem osvobozený od daně z příjmů (nezahrne se do základu daně).'),
  income_tax_exempt_reason: str('Důvod osvobození, např. paragraf zákona.', { maxLength: 255 }),
  supplier_order_number: str('Číslo objednávky odběratele.', { maxLength: 80 }),
  invoice_description: str(
    'Popis faktury pro přehled (např. „Dofakturace hodin nad paušál"), nejvýše 255 znaků. V seznamu faktur '
    + 'se ukazuje pod odběratelem místo zakázky, na PDF se netiskne. Prázdný text popis odebere.',
    { maxLength: 255 },
  ),
  internal_note: str(
    'Interní poznámka dokladu jen pro firmu, nejvýše 5000 znaků. Netiskne se na PDF a nejde do e-mailu, '
    + 'web faktury ani ISDOC; hledá se podle ní v `list_invoices` (`q`). Prázdný text poznámku odebere.',
    { maxLength: 5000 },
  ),
  payment_variable_symbol: str('Variabilní symbol pro platbu, liší-li se od čísla dokladu (jen číslice).', { maxLength: 10 }),
  note_above_items: str('Poznámka nad položkami.'),
  retention_mode: str(
    'Pozastávka, jen u faktury (`invoice_type: "invoice"`) a jen na výslovný pokyn: `percent` = procento '
    + 'z Celkem s DPH, `amount` = pevná částka, `none` pozastávku odebere. Nemění základ, DPH ani součty; '
    + 'PDF ukáže „K úhradě nyní" a QR platba je jen na tuto část. Musí být kladná a menší než částka k úhradě.',
    { enum: ['percent', 'amount', 'none'] },
  ),
  retention_percent: num('Procento pozastávky pro `retention_mode: "percent"`.', { exclusiveMinimum: 0, exclusiveMaximum: 100 }),
  retention_amount: num('Pevná pozastávka v měně dokladu pro `retention_mode: "amount"`.', { exclusiveMinimum: 0 }),
  retention_due_date: str('Splatnost pozastávky (RRRR-MM-DD), nejdříve splatnost dokladu. Prázdný text = do dokončení díla.'),
  retention_note: str('Poznámka k pozastávce na PDF, např. odkaz na smlouvu.', { maxLength: 255 }),
};
const INVOICE_HEADER_INPUT_KEYS = Object.keys(INVOICE_HEADER_INPUT);

/** Pozastávka: `none` a prázdné texty znamenají pro server null. */
function retentionNulls(body) {
  if (body.retention_mode === 'none') body.retention_mode = null;
  for (const key of ['retention_due_date', 'retention_note']) {
    if (body[key] === '') body[key] = null;
  }
  return body;
}

/** Nula v ID číselníku znamená „bez volby"; server čeká null. */
function zeroIdsToNull(body) {
  for (const key of ['project_id', 'revenue_category_id', 'price_level_id', 'branding_profile_id', 'cash_register_id']) {
    if (body[key] === 0) body[key] = null;
  }
  return body;
}

/** Hotovostní pokladna bez platby v hotovosti by nikdy nic nezaúčtovala. */
function checkCashRegister(paymentMethod, cashRegisterId) {
  if (cashRegisterId != null && cashRegisterId !== 0 && paymentMethod !== 'cash') {
    throw new Error('Pokladna (`cash_register_id`) patří jen k platbě v hotovosti (`payment_method: "cash"`).');
  }
}

/** Výsledek úpravy: co se změnilo a doklad tak, jak ho po uložení vrátil server. */
export const draftResult = (invoiceId, summary, saved) => ({ invoice_id: invoiceId, ...summary, invoice: saved });

/** Název výkazu podle období dokladu — stejný tvar, jaký nabízí aplikace. */
function workReportLine(item) {
  return {
    description: item.description,
    work_date: item.work_date ?? null,
    hours: Number(item.hours),
    rate: Number(item.rate),
    ...(item.duration_minutes == null ? {} : { duration_minutes: Number(item.duration_minutes) }),
  };
}

function defaultReportTitle(invoice) {
  const period = String(invoice?.tax_date || invoice?.issue_date || '').slice(0, 7);
  return period ? `Výkaz práce ${period}` : 'Výkaz práce';
}

// ────────────────────────────────────────────────────────────────────────────
// Opakované tvary polí (e-shop a sklad)
//
// Několik zdrojů přijímá kolekci, kterou při zápisu NAHRAZUJÍ celou — ceny,
// dodavatele, překlady i řádky dokladu. Tvar je proto na jednom místě i s
// varováním, že vynechaný prvek znamená smazání; kdyby se popis lišil nástroj
// od nástroje, model by si u jednoho z nich domyslel, že jde o přírůstek.
// ────────────────────────────────────────────────────────────────────────────

const arrayOf = (description, properties, required = [], extra = {}) => ({
  type: 'array',
  description,
  items: {
    type: 'object',
    properties,
    required,
    additionalProperties: false,
  },
  ...extra,
});

const PRICE_ROWS = arrayOf(
  'Kompletní sada cen po měnách. Měna, která tu není, se ze zboží SMAŽE.',
  {
    currency_code: str('Kód měny podle ISO 4217, např. CZK.', { minLength: 3, maxLength: 3 }),
    price_mode: str('Režim `markup` používá přirážku k pořizovací ceně, `target_margin` cílovou marži a `fixed` pevnou cenu.', { enum: ['markup', 'target_margin', 'fixed'] }),
    markup_pct: num('Přirážka v procentech, u `target_margin` cílová marže od 0 do méně než 100 %.', { type: ['number', 'null'] }),
    fixed_price: num('Pevná prodejní cena. Povinná u režimu `fixed` bez cenových pravidel.', { type: ['number', 'null'], minimum: 0 }),
    rounding: str('Zaokrouhlení výsledné ceny.', { enum: ['none', '0.01', '0.10', '0.50', '1', '9_ending'] }),
    is_manual_override: bool('Cenu needituje automatický přepočet.'),
    use_pricing_rules: bool('Použít cenový profil a pravidlo firmy místo lokálního výpočtu.'),
  },
  ['currency_code'],
);

const VENDOR_ROWS = arrayOf(
  'Kompletní seznam dodavatelů zboží. Dodavatel, který tu není, se ze zboží SMAŽE.',
  {
    client_id: int('ID dodavatele — karta odběratele s příznakem „je dodavatel" (`search_clients` s `role: "vendors"`).'),
    vendor_sku: str('Kód zboží u dodavatele.'),
    purchase_price: num('Nákupní cena bez DPH.'),
    currency_code: str('Měna nákupní ceny (ISO 4217). Výchozí CZK.', { minLength: 3, maxLength: 3 }),
    delivery_days: int('Dodací lhůta ve dnech.', { minimum: 0 }),
    stock_qty: num('Množství, které dodavatel hlásí skladem.'),
    is_preferred: bool('Hlavní dodavatel. Nejvýš jeden v seznamu.'),
    note: str('Poznámka.'),
  },
  ['client_id'],
);

const PRODUCT_I18N_ROWS = arrayOf(
  'Kompletní sada jazykových verzí. Jazyk, který tu není, se ze zboží SMAŽE.',
  {
    locale: str('Kód jazyka, max 5 znaků — např. cs, en, de.', { maxLength: 5 }),
    name: str('Název zboží v tomto jazyce. Povinný — řádek bez názvu se přeskočí.'),
    short_desc: str('Krátký popis.'),
    description: str('Podrobný popis.'),
    seo_title: str('Titulek pro vyhledávače.'),
    seo_description: str('Popis pro vyhledávače.'),
    seo_slug: str('Část URL.'),
  },
  ['locale', 'name'],
);

const CATALOG_BATCH_FIELDS = [
  'sku', 'name', 'item_type', 'unit', 'ean', 'manufacturer_id', 'vat_rate_id',
  'is_active', 'is_stocked', 'export_eshop', 'min_qty', 'weight_g',
  'warranty_months', 'delivery_days', 'i18n', 'categories', 'tag_ids',
  'attributes', 'fees', 'media', 'prices', 'availability', 'costs',
];

const CATALOG_BATCH_IDS = {
  type: 'array',
  description: 'ID skladových karet v požadovaném pořadí, nejvýš 500.',
  items: { type: 'integer', minimum: 1 },
  minItems: 1,
  maxItems: 500,
  uniqueItems: true,
};

const STOCK_DOC_LINES = arrayOf(
  'Řádky dokladu. Při úpravě dokladu se stávající řádky NAHRAZUJÍ tímto seznamem.',
  {
    stock_item_id: int('ID skladové karty — dohledej přes `search_products`.'),
    qty: num('Množství v měrné jednotce karty. Vždy kladné, směr pohybu určuje `doc_type`.', { exclusiveMinimum: 0 }),
    unit_cost: num('Pořizovací cena za MJ bez DPH. Jen u příjemky (`receipt`) — u výdeje a převodky si ji doplní zaúčtování.'),
    extra_cost: num('Vedlejší pořizovací náklady rozpočítané na řádek (doprava, clo). Jen u příjemky.'),
    fill_intrastat: {
      type: 'boolean',
      description: 'Po zaúčtování doplní na kartu chybějící kód KN8 a zemi původu ze zdrojového řádku přijaté faktury. Nastavení vyžaduje právo upravovat skladové karty.',
    },
    note: str('Poznámka k řádku.', { type: ['string', 'null'] }),
    source_description: str('Popis ze zdrojového dokladu.', { type: ['string', 'null'] }),
    source_qty: num('Množství ze zdrojového dokladu.', { type: ['number', 'null'], exclusiveMinimum: 0 }),
    tracking_allocations: arrayOf('Rozdělení množství mezi šarže, sériová čísla a skladové lokace.', {
      quantity: num('Množství v alokaci.', { exclusiveMinimum: 0 }),
      stock_tracking_unit_id: int('ID existující šarže nebo sériového kusu.', { type: ['integer', 'null'], minimum: 1 }),
      unit_code: str('Kód měrné jednotky alokace.', { maxLength: 20 }),
      serial_number: str('Sériové číslo.', { type: ['string', 'null'], maxLength: 184 }),
      lot_code: str('Kód šarže.', { type: ['string', 'null'], maxLength: 100 }),
      expires_on: str('Datum expirace.', { type: ['string', 'null'], format: 'date' }),
      location_id: int('Zdrojová lokace.', { type: ['integer', 'null'], minimum: 1 }),
      location_to_id: int('Cílová lokace.', { type: ['integer', 'null'], minimum: 1 }),
    }, ['quantity'], { maxItems: 10000 }),
    invoice_item_id: int('ID zdrojového řádku vydané faktury.', { type: ['integer', 'null'], minimum: 1 }),
    purchase_order_line_id: int('ID řádku nákupní objednávky, ke kterému se příjem počítá.', { type: ['integer', 'null'], minimum: 1 }),
    purchase_invoice_item_id: int('ID zdrojového řádku přijaté faktury, ze kterého příjemka vznikla.', { type: ['integer', 'null'], minimum: 1 }),
    remember_seller_code: {
      type: 'boolean',
      description: 'Po zaúčtování uloží ke kartě dodavatelský kód ze zdrojového řádku přijaté faktury a odebere ho z ostatních karet téhož dodavatele. Nastavení vyžaduje právo upravovat skladové karty.',
    },
  },
  ['stock_item_id', 'qty'],
  { minItems: 1 },
);

const STOCK_DOC_LINE_FIELDS = Object.keys(STOCK_DOC_LINES.items.properties);
const STOCK_DOC_SOURCE_FIELDS = [
  'invoice_item_id', 'purchase_invoice_item_id', 'purchase_order_line_id', 'source_description', 'source_qty',
];

function mergeStockDocumentLines(current, proposed) {
  if (!Array.isArray(current)) throw new Error('Detail skladového dokladu neobsahuje řádky. Změna se neprovedla.');
  const byId = new Map(current.map((line) => [line.id, line]));
  const seen = new Set();
  const lines = proposed.map(({ id, ...input }) => {
    if (id === undefined) return input;
    const stored = byId.get(id);
    if (!stored || seen.has(id)) throw new Error(`Řádek #${id} na dokladu chybí nebo byl zadán vícekrát. Načtěte znovu get_stock_document.`);
    if (stored.stock_item_id !== input.stock_item_id) {
      throw new Error(`Řádek #${id} patří k jiné skladové kartě. Pro novou kartu zadejte nový řádek bez ID.`);
    }
    seen.add(id);
    return merged(stored, input, STOCK_DOC_LINE_FIELDS);
  });
  for (const line of current) {
    if (seen.has(line.id)) continue;
    if (line.tracking_allocations?.length || STOCK_DOC_SOURCE_FIELDS.some((key) => line[key] != null)) {
      throw new Error(`Chybí řádek #${line.id}, který má zdrojovou vazbu nebo alokaci. Zahrňte jej s původním ID z get_stock_document.`);
    }
  }
  return lines;
}

// ────────────────────────────────────────────────────────────────────────────
// Číselníky e-shopu
// ────────────────────────────────────────────────────────────────────────────

/**
 * Vygeneruje pětici nástrojů (seznam / detail / založit / upravit / smazat) nad
 * plochým číselníkem e-shopu.
 *
 * Výrobci, štítky, poplatky i parametry mají na serveru stejný tvar: `active`
 * jako filtr seznamu, partial update, kolize kódu jako 409 a odmítnuté mazání
 * u referencovaného záznamu. Psát to pětkrát ručně znamená pět příležitostí,
 * jak se v jednom z nich rozejít se zbytkem — a hlavně je díky tomu levné
 * přidat další číselník, až přibude (třeba katalog dodavatelů).
 *
 * Texty se předávají celé, ne skládají z podstatného jména: popis nástroje je
 * to jediné, podle čeho se model rozhoduje, a šroubovaná čeština z generátoru
 * ho mate víc, než kolik ušetří.
 */
function codebookTools({ names, titles, descriptions, path, fields, required, listFields = {} }) {
  const idField = int(`ID záznamu v číselníku (${names.list}).`);

  return [
    {
      name: names.list,
      api: false,
      apiReason: NOT_IN_CLIENT_CATALOG,
      title: titles.list,
      description: descriptions.list,
      inputSchema: schema({
        active_only: bool('Jen aktivní (nearchivované) záznamy.'),
        ...listFields,
      }),
      write: false,
      run: (c, a, tool) => c.get(path, { active: a.active_only, ...changed(a, Object.keys(listFields)) }, tool),
    },
    {
      name: names.get,
      api: false,
      apiReason: NOT_IN_CLIENT_CATALOG,
      title: titles.get,
      description: descriptions.get,
      inputSchema: schema({ id: idField }, ['id']),
      write: false,
      run: (c, a, tool) => c.get(`${path}/${seg(a.id)}`, null, tool),
    },
    {
      name: names.create,
      api: false,
      apiReason: NOT_IN_CLIENT_CATALOG,
      title: titles.create,
      description: descriptions.create,
      inputSchema: schema(fields, required),
      write: true,
      run: (c, a, tool) => c.post(path, changed(a, Object.keys(fields)), tool),
    },
    {
      name: names.update,
      api: false,
      apiReason: NOT_IN_CLIENT_CATALOG,
      title: titles.update,
      description: descriptions.update,
      inputSchema: schema({ id: idField, ...fields }, ['id']),
      write: true,
      run: (c, a, tool) => c.put(`${path}/${seg(a.id)}`, changed(a, Object.keys(fields)), tool),
    },
    {
      name: names.delete,
      api: false,
      apiReason: NOT_IN_CLIENT_CATALOG,
      title: titles.delete,
      description: descriptions.delete,
      inputSchema: schema({ id: idField, confirm: CONFIRM }, ['id']),
      write: true,
      destructive: true,
      run: async (c, a, tool) => {
        const target = `${path}/${seg(a.id)}`;
        const was = await confirmed(c, a, tool, {
          path: target,
          action: descriptions.deleteAction,
          label: (row) => nameOf(row, a.id),
        });
        return { deleted: was, result: await c.del(target, tool) };
      },
    },
  ];
}

export const TOOLS = [
  ...ACCOUNTING_CONTEXT_TOOLS,
  ...PROPERTY_ACCOUNTING_READ_TOOLS,
  ...PROPERTY_UNIT_LEGAL_ROLE_TOOLS,
  ...NONPROFIT_RESOURCE_TOOLS,
  ...NONPROFIT_MEMBERSHIP_READ_TOOLS,
  ...DIMENSION_TOOLS,
  ...AUDIT_TOOLS,
  ...INVOICE_TOOLS,
  ...PURCHASE_TOOLS,
  ...OTHER_ITEM_TOOLS,
  ...FILE_TOOLS,
  // Banka, karta partnera, dokumenty a čtení účetnictví mimo faktury (rozšíření katalogu).
  ...BANK_TOOLS,
  ...CLIENT_TOOLS,
  ...ACCOUNTING_READ_TOOLS,
  ...CODEBOOK_TOOLS,
  ...DOCUMENT_DIMENSION_TOOLS,
  ...API_STOCK_TOOLS,
  ...API_NONPROFIT_TOOLS,
  ...API_PROPERTY_TOOLS,
  ...API_SUPPLIERS_TOOLS,
  ...API_CODEBOOKS_TOOLS,
  ...API_OTHER_ITEMS_TOOLS,
  ...API_REPORTS_TOOLS,
  ...API_ASSETS_TOOLS,
  ...API_ACCOUNTING_TOOLS,
  ...API_LOGBOOK_TOOLS,
  ...API_DOCUMENTS_TOOLS,
  ...API_PURCHASE_TOOLS,
  ...API_BANK_TOOLS,
  ...API_INVOICES_TOOLS,
  // ──────────────────────────────────────────────────────────────────────────
  // Diagnostika
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'whoami',
    api: [
      ['GET', '/api/auth/api-me'],
    ],
    title: 'Ověření připojení',
    description:
      'Ověří API token a vrátí, pod jakým uživatelem, rolí a firmou (supplier) se volá '
      + 'a jaký má token rozsah (čtení / čtení a zápis). Volej jako první, když si nejsi '
      + 'jistý připojením nebo když jiný nástroj vrátí chybu oprávnění.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/auth/api-me', null, tool),
  },
  {
    name: 'list_suppliers',
    api: [
      ['GET', '/api/suppliers'],
    ],
    title: 'Seznam firem',
    description:
      'Firmy (supplier), ke kterým má uživatel aktuálně přístup. Starší token vázaný '
      + 'na jednu firmu vrátí jen ji. U vzdáleného MCP použij ID jako supplier_id v dalších nástrojích; '
      + 'u lokálního .mjs lze nastavit MYUCTO_SUPPLIER_ID.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/suppliers', null, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Mzdy - personální údaje a vstupy bez řízení mzdového běhu
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_payroll_people',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Seznam zaměstnanců',
    description:
      'Najde zaměstnance a vrátí lehký přehled jejich pracovních vztahů. '
      + 'Pro sjednanou mzdu a úplné podmínky načti následně `get_payroll_person`.',
    inputSchema: schema({
      filter: str('Filtr zaměstnanců. Pro run_finding uveď také finding a period.', {
        enum: ['all', 'active', 'needs_setup', 'needs_data', 'blocking_data', 'tax_declaration_signed_on', 'dpp_hours_limit', 'run_finding'],
      }),
      finding: str('Kód nálezu pro filtr run_finding.', { pattern: '^[a-z0-9_]{1,100}$' }),
      period: str('Měsíc YYYY-MM pro filtr run_finding.', { pattern: '^[0-9]{4}-(0[1-9]|1[0-2])$' }),
      payment_date: date('Datum výplaty pro filtr run_finding. Při vynechání se použije návrh ze mzdové politiky.'),
      query: str('Hledání podle jména.', { maxLength: 100 }),
      limit: int('Počet záznamů, nejvýše 200.', { minimum: 1, maximum: 200 }),
      offset: int('Kolik záznamů přeskočit.', { minimum: 0 }),
    }),
    write: false,
    run: (c, a, tool) => c.get('/payroll/people', {
      filter: a.filter,
      finding: a.finding,
      period: a.period,
      payment_date: a.payment_date,
      q: a.query,
      limit: a.limit,
      offset: a.offset,
    }, tool),
  },
  {
    name: 'create_payroll_person',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Založit zaměstnance',
    description:
      'Založí osobu i její první pracovní vztah. Slouží k onboardingu z jiné '
      + 'agendy — z personálního systému, z docházky, ze skriptu. Nová osoba do '
      + 'mzdy sama nevstoupí: mzdový běh, schválení a podání zůstávají jen pro '
      + 'webové rozhraní. `monthly_gross` je v KORUNÁCH, na rozdíl od '
      + '`change_payroll_salary`, které pracuje v haléřích. Bez výslovného režimu zůstává '
      + '`remuneration_type` NULL (dosavadní chování); nástroj režim nemění. Hodinové '
      + 'podmínky se nastavují na kartě pracovního vztahu ve webu.',
    inputSchema: schema({
      full_name: str('Celé jméno tak, jak má být na mzdových dokladech.', { minLength: 1, maxLength: 191 }),
      first_name: str('Křestní jméno pro JMHZ. Z full_name se neodvozuje.', { maxLength: 96 }),
      last_name: str('Příjmení pro JMHZ. Z full_name se neodvozuje.', { maxLength: 96 }),
      birth_surname: str('Rodné příjmení pro registraci u ČSSZ.', { maxLength: 96 }),
      birth_number: str('Rodné číslo bez lomítka nebo s ním.', { maxLength: 11 }),
      birth_date: date('Datum narození. Při vynechání se odvodí z rodného čísla, pokud je zadané.'),
      relation_type: str('Druh pracovního vztahu.', {
        enum: ['employment', 'small_scale_employment', 'dpp', 'dpc', 'partner_dependent', 'statutory_body'],
      }),
      planned_start_on: date('Den nástupu.'),
      fixed_term_end_on: date('Sjednaný konec doby určité.'),
      monthly_gross: int('Sjednaná měsíční hrubá mzda v korunách.', { minimum: 0, maximum: 10000000 }),
      weekly_hours: {
        type: ['integer', 'string', 'null'], minimum: 1, maximum: 168,
        pattern: '^[0-9]{1,3}([.][0-9]{1,2})?$',
        description: 'Kladný týdenní úvazek do 168 hodin. Zlomky hodin zadej jako text, např. "37.50". U DPP a DPČ lze zadat null.',
      },
      work_place: str('Místo výkonu práce.', { maxLength: 255 }),
      regular_workplace: str('Pravidelné pracoviště.', { maxLength: 255 }),
      office_id: int('Pracoviště, pod které vztah spadá.'),
      health_insurer_code: str('Kód zdravotní pojišťovny.', { maxLength: 8 }),
    }, ['full_name', 'relation_type', 'planned_start_on']),
    write: true,
    run: (c, a, tool) => c.post('/payroll/people', {
      full_name: a.full_name,
      first_name: a.first_name,
      last_name: a.last_name,
      birth_surname: a.birth_surname,
      birth_number: a.birth_number,
      birth_date: a.birth_date,
      relation_type: a.relation_type,
      planned_start_on: a.planned_start_on,
      fixed_term_end_on: a.fixed_term_end_on,
      monthly_gross: a.monthly_gross,
      weekly_hours: a.weekly_hours,
      work_place: a.work_place,
      regular_workplace: a.regular_workplace,
      office_id: a.office_id,
      health_insurer_code: a.health_insurer_code,
    }, tool),
  },
  {
    name: 'get_payroll_person',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Detail zaměstnance a sjednané mzdy',
    description:
      'Vrátí osobu a všechny pracovní vztahy. `monthly_gross_minor` je aktuálně '
      + 'sjednaná měsíční hrubá mzda v haléřích; u hodinového vztahu je NULL. `terms` '
      + 'obsahují historii, `remuneration_type` NULL/monthly/hourly (NULL zachovává dosavadní '
      + 'chování), `hourly_rate_minor` a druh podkladu `remuneration_basis_kind` s označením '
      + '`remuneration_basis`. Sjednaná sazba je oddělená od průměrného a pravděpodobného '
      + 'hodinového výdělku; ze sazby ani úvazku se měsíční mzda neodvozuje.',
    inputSchema: schema({ employee_id: int('ID zaměstnance.') }, ['employee_id']),
    write: false,
    run: (c, a, tool) => c.get(`/payroll/people/${seg(a.employee_id)}`, null, tool),
  },
  {
    name: 'change_payroll_salary',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Změnit sjednanou mzdu',
    description:
      'Změní měsíční hrubou mzdu pracovního vztahu. `new_terms` založí novou verzi '
      + 'od `effective_from`, takže starší období zachovají původní mzdu. `correction` opraví '
      + 'chybnou částku v aktuální verzi bez změny účinnosti; server ji odmítne, pokud už byla '
      + 'verze použita ve mzdovém běhu. U hodinového vztahu nástroj změnu měsíční mzdy '
      + 'odmítne; sazbu upravte na kartě vztahu. NULL režim zachová dosavadní chování. '
      + 'Nástroj nesmí měnit režim odměňování ani ostatní pracovní podmínky.',
    inputSchema: schema({
      employee_id: int('ID zaměstnance.'),
      employment_id: int('ID pracovního vztahu, jehož mzda se mění.'),
      change_kind: str('`new_terms` pro změnu od data, `correction` pro opravu překlepu.', {
        enum: ['new_terms', 'correction'],
      }),
      effective_from: date('Datum účinnosti změny; povinné pro `new_terms`.'),
      monthly_gross_minor: int('Nová měsíční hrubá mzda v haléřích.', { minimum: 0 }),
      reason: str('Věcný důvod změny nebo opravy.', { minLength: 3, maxLength: 500 }),
    }, ['employee_id', 'employment_id', 'change_kind', 'monthly_gross_minor', 'reason']),
    write: true,
    run: async (c, a, tool) => {
      const detail = await c.get(`/payroll/people/${seg(a.employee_id)}`, null, tool);
      const employment = payrollEmploymentFrom(detail, a.employment_id);
      if (employment.terms?.[0]?.remuneration_type === 'hourly') {
        throw new Error('Tento vztah má hodinové odměňování. Nástroj mění pouze měsíční mzdu; sjednanou hodinovou sazbu a podmínky upravte na kartě pracovního vztahu.');
      }
      const body = {
        row_version: employment.row_version,
        monthly_gross_minor: a.monthly_gross_minor,
        change_reason: a.reason,
      };
      if (a.change_kind === 'new_terms') {
        if (!a.effective_from) throw new Error('Pro změnu mzdy je povinné effective_from.');
        return c.put(`/payroll/employments/${seg(a.employment_id)}/terms`, {
          ...body,
          effective_from: a.effective_from,
        }, tool);
      }
      return c.patch(`/payroll/employments/${seg(a.employment_id)}/terms/current`, body, tool);
    },
  },
  {
    name: 'list_payroll_components',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Seznam mzdových složek',
    description:
      'Vrátí mzdové složky a jejich ID pro zadání odměny, srážky nebo jiného měsíčního vstupu.',
    inputSchema: schema({ effective_on: date('Datum, ke kterému mají složky platit.') }),
    write: false,
    run: (c, a, tool) => c.get('/payroll/components', { effective_on: a.effective_on }, tool),
  },
  {
    name: 'list_payroll_inputs',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Měsíční mzdové vstupy',
    description: 'Rozpracované, schválené i uzamčené vstupy mzdy za měsíc. Nástroj je pouze čte.',
    inputSchema: schema({
      period: str('Měsíc YYYY-MM.', { pattern: '^\\d{4}-\\d{2}$' }),
      employment_id: int('Volitelně jen jeden pracovní vztah.'),
      q: str('Hledání ve jméně zaměstnance nebo v osobním čísle.'),
      status: str('Stavy oddělené čárkou: draft, approved, locked.'),
      source_kind: str('Zdroje oddělené čárkou (manual, recurring, time, absence, import, correction, travel).'),
      component_code: str('Kódy mzdových složek oddělené čárkou.'),
      import_id: int('Jen vstupy z jedné importní dávky.'),
      limit: int('Počet záznamů, nejvýše 200.', { minimum: 1, maximum: 200 }),
      offset: int('Kolik záznamů přeskočit.', { minimum: 0 }),
    }, ['period']),
    write: false,
    run: (c, a, tool) => c.get('/payroll/inputs', {
      period: a.period,
      employment_id: a.employment_id,
      q: a.q,
      status: a.status,
      source_kind: a.source_kind,
      component_code: a.component_code,
      import_id: a.import_id,
      limit: a.limit,
      offset: a.offset,
    }, tool),
  },
  {
    name: 'create_payroll_input',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Zadat mzdový vstup',
    description:
      'Založí odměnu, srážku nebo jinou mzdovou složku jako koncept. ID složky zjisti přes '
      + '`list_payroll_components`. Tohle vstup NESCHVÁLÍ a nespustí výpočet mzdy.',
    inputSchema: schema({
      employee_id: int('ID zaměstnance.'),
      employment_id: int('ID pracovního vztahu.'),
      component_id: int('ID mzdové složky.'),
      period: str('Měsíc YYYY-MM.', { pattern: '^[0-9]{4}-(0[1-9]|1[0-2])$' }),
      source_period: str('Zdrojový měsíc YYYY-MM, pokud se liší.', { type: ['string', 'null'], pattern: '^([0-9]{4}-(0[1-9]|1[0-2]))?$' }),
      amount_minor: int('Částka v haléřích. Znaménko určuje definice mzdové složky.'),
      quantity_milliunits: int('Množství v tisícinách jednotky.', { type: ['integer', 'null'] }),
      source_kind: str('Původ ručního vstupu.', { enum: ['manual', 'correction'], default: 'manual' }),
      external_id: str('Volitelný identifikátor externího systému.', { type: ['string', 'null'], maxLength: 190 }),
    }, ['employee_id', 'employment_id', 'component_id', 'period', 'amount_minor']),
    write: true,
    run: (c, a, tool) => c.post('/payroll/inputs', {
      employee_id: a.employee_id,
      employment_id: a.employment_id,
      component_id: a.component_id,
      period: a.period,
      source_period: a.source_period ?? null,
      amount_minor: a.amount_minor,
      quantity_milliunits: a.quantity_milliunits ?? null,
      source_kind: a.source_kind ?? 'manual',
      external_id: a.external_id ?? null,
    }, tool),
  },
  {
    name: 'update_payroll_input',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Upravit mzdový vstup',
    description:
      'Upraví vybraná pole mzdového vstupu ve stavu `draft`. Původ vstupu nelze změnit.',
    inputSchema: schema({
      id: int('ID mzdového vstupu.'),
      row_version: int('Aktuální verze vstupu.', { minimum: 1 }),
      employee_id: int('ID zaměstnance.'),
      employment_id: int('ID pracovního vztahu.'),
      component_id: int('ID mzdové složky.'),
      period: str('Měsíc YYYY-MM.', { pattern: '^[0-9]{4}-(0[1-9]|1[0-2])$' }),
      source_period: str('Zdrojový měsíc YYYY-MM. Hodnota null jej smaže.', { type: ['string', 'null'], pattern: '^([0-9]{4}-(0[1-9]|1[0-2]))?$' }),
      amount_minor: int('Částka v haléřích.'),
      quantity_milliunits: int('Množství v tisícinách jednotky. Hodnota null jej smaže.', { type: ['integer', 'null'] }),
      external_id: str('Identifikátor externího systému. Hodnota null jej smaže.', { type: ['string', 'null'], maxLength: 190 }),
    }, ['id', 'row_version']),
    write: true,
    // Vynechaný argument zůstane uložený (PUT je částečný), proto bez `?? null`.
    run: (c, a, tool) => c.put(`/payroll/inputs/${seg(a.id)}`, {
      row_version: a.row_version,
      employee_id: a.employee_id,
      employment_id: a.employment_id,
      component_id: a.component_id,
      period: a.period,
      source_period: a.source_period,
      amount_minor: a.amount_minor,
      quantity_milliunits: a.quantity_milliunits,
      external_id: a.external_id,
    }, tool),
  },
  {
    name: 'list_payroll_runs',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Seznam mzdových běhů',
    description:
      'Najde mzdové běhy a jejich aktuální revize. Pouze čtení: MCP neumí běh vytvořit, '
      + 'počítat, schválit, zaúčtovat, připravit platby ani uzavřít.',
    inputSchema: schema({
      period: str('Volitelný měsíc YYYY-MM.', { pattern: '^\\d{4}-\\d{2}$' }),
      limit: int('Počet záznamů, nejvýše 200.', { minimum: 1, maximum: 200 }),
      offset: int('Kolik záznamů přeskočit.', { minimum: 0 }),
    }),
    write: false,
    run: (c, a, tool) => c.get('/payroll/runs', {
      period: a.period,
      limit: a.limit,
      offset: a.offset,
    }, tool),
  },
  {
    name: 'get_payroll_salary_result',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Výsledek mzdy zaměstnance',
    description:
      'Vrátí vypočtený rozpad mzdy konkrétního zaměstnance. Lze zadat přímo `revision_id`, '
      + 'nebo měsíc; v tom případě nástroj vybere nejnovější dostupnou revizi měsíce. '
      + 'Jen čte již vypočtený výsledek a žádný výpočet nespouští.',
    inputSchema: schema({
      employee_id: int('ID zaměstnance.'),
      revision_id: int('ID konkrétní revize mzdového běhu.'),
      period: str('Měsíc YYYY-MM, pokud není zadáno revision_id.', { pattern: '^\\d{4}-\\d{2}$' }),
    }, ['employee_id']),
    write: false,
    run: async (c, a, tool) => {
      let revisionId = a.revision_id;
      let run = null;
      if (!revisionId) {
        if (!a.period) throw new Error('Zadej revision_id nebo period.');
        const page = await c.get('/payroll/runs', { period: a.period, limit: 200, offset: 0 }, tool);
        const runs = page?.runs ?? [];
        run = runs.find((row) => Number(row?.revision_id) > 0) ?? null;
        revisionId = run?.revision_id;
        if (!revisionId) throw new Error(`Pro období ${a.period} není dostupná vypočtená revize mzdy.`);
      }
      const result = await c.get(
        `/payroll/revisions/${seg(revisionId)}/net-results/${seg(a.employee_id)}`,
        null,
        tool,
      );
      return { ...(run ? { run } : {}), ...result };
    },
  },
  {
    name: 'get_payroll_time_month',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Docházka za měsíc',
    description: 'Vrátí směny, zápisy docházky, součty a stav přesčasových limitů. Nic neschvaluje.',
    inputSchema: schema({
      period: str('Měsíc YYYY-MM.', { pattern: '^\\d{4}-\\d{2}$' }),
      employment_id: int('Volitelně jen jeden pracovní vztah.'),
      incomplete_only: bool('Jen neúplné vztahy.'),
      limit: int('Počet vztahů, nejvýše 200.', { minimum: 1, maximum: 200 }),
      offset: int('Kolik vztahů přeskočit.', { minimum: 0 }),
    }, ['period']),
    write: false,
    run: (c, a, tool) => c.get('/payroll/time/month', {
      period: a.period,
      employment_id: a.employment_id,
      incomplete: a.incomplete_only ? 1 : 0,
      limit: a.limit,
      offset: a.offset,
    }, tool),
  },
  {
    name: 'save_payroll_time_entry',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Zadat docházku nebo přesčas',
    description:
      'Uloží versionovaný záznam docházky. Pro přesčas nastav `category: overtime`. '
      + 'Nový řádek používá `supersedes_id: null` a `row_version: 0`; při opravě pošli '
      + 'ID a verzi původního řádku. `month_row_version` vezmi z `get_payroll_time_month`. '
      + 'Tento nástroj měsíc NESCHVÁLÍ.',
    inputSchema: schema({
      employment_id: int('ID pracovního vztahu.'),
      category: str('Kategorie práce.', {
        enum: ['regular', 'overtime', 'night', 'weekend', 'holiday', 'difficult_environment'],
      }),
      starts_at: str('Začátek v ISO 8601 včetně časové zóny.'),
      ends_at: str('Konec v ISO 8601 včetně časové zóny.'),
      timezone: str('IANA časová zóna.', { default: 'Europe/Prague' }),
      break_minutes: int('Neplacená přestávka v minutách.', { minimum: 0 }),
      supersedes_id: int('ID nahrazovaného záznamu při opravě.'),
      row_version: int('Verze nahrazovaného záznamu, pro nový řádek 0.', { minimum: 0 }),
      month_row_version: int('Aktuální verze měsíce docházky.', { minimum: 0 }),
      difficulty_factor_count: int('Počet ztěžujících vlivů, jen pro difficult_environment.', { minimum: 1, maximum: 255 }),
    }, ['employment_id', 'category', 'starts_at', 'ends_at', 'break_minutes', 'row_version', 'month_row_version']),
    write: true,
    run: (c, a, tool) => c.post('/payroll/time/entries', {
      employment_id: a.employment_id,
      category: a.category,
      starts_at: a.starts_at,
      ends_at: a.ends_at,
      timezone: a.timezone ?? 'Europe/Prague',
      break_minutes: a.break_minutes,
      supersedes_id: a.supersedes_id ?? null,
      row_version: a.row_version,
      month_row_version: a.month_row_version,
      ...(a.difficulty_factor_count === undefined ? {} : { difficulty_factor_count: a.difficulty_factor_count }),
    }, tool),
  },
  {
    name: 'list_payroll_absences',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Seznam absencí',
    description: 'Absence, dovolené a DPN v zadaném období.',
    inputSchema: schema({
      from: date('Začátek období.'),
      to: date('Konec období.'),
      employment_id: int('Volitelně jen jeden pracovní vztah.'),
      limit: int('Počet záznamů, nejvýše 200.', { minimum: 1, maximum: 200 }),
      offset: int('Kolik záznamů přeskočit.', { minimum: 0 }),
    }, ['from', 'to']),
    write: false,
    run: (c, a, tool) => c.get('/payroll/time/absences', {
      from: a.from,
      to: a.to,
      employment_id: a.employment_id,
      limit: a.limit,
      offset: a.offset,
    }, tool),
  },
  {
    name: 'list_payroll_average_earnings',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Průměrné výdělky pro náhrady',
    description:
      'Vrátí snapshoty průměrného hodinového výdělku. Jejich ID je povinné pro DPN, '
      + 'dovolenou a některé překážky v práci.',
    inputSchema: schema({ employment_id: int('ID pracovního vztahu.') }, ['employment_id']),
    write: false,
    run: (c, a, tool) => c.get('/payroll/time/averages', { employment_id: a.employment_id }, tool),
  },
  {
    name: 'create_payroll_absence',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Zadat absenci nebo neschopenku',
    description:
      'Založí absenci ve stavu `requested`. Pro neschopenku použij `dpn`. '
      + 'Průměr z `list_payroll_average_earnings` lze doplnit až před schválením. '
      + 'Samotné založení absenci neschvaluje.',
    inputSchema: schema({
      employment_id: int('ID pracovního vztahu.'),
      absence_type: str('Druh absence.', {
        enum: [
          'vacation', 'dpn', 'quarantine', 'ocr', 'long_term_care', 'ppm',
          'paternity', 'parental', 'unpaid_leave', 'employee_obstacle',
          'employer_obstacle', 'compensatory_time_off', 'unexcused', 'other',
          'public_function', 'employee_obstacle_unpaid', 'invalid_termination', 'holiday_compensatory_time_off',
        ],
      }),
      date_from: date('První den absence.'),
      date_to: date('Poslední den absence.'),
      expected_childbirth_date: date('Očekávaný den porodu. Povinný u ppm, jinak vynech.'),
      childbirth_date: date('Skutečný den porodu. Pouze u ppm, pokud je již známý.'),
      lone_carer: bool('Osamělý zaměstnanec pečující o dítě do 16 let. Pouze u ocr.'),
      obstacle_kind: str('Povinný u placené překážky. Pro employer_obstacle použij downtime, weather_interruption, other_employer_obstacle, partial_unemployment nebo partial_work. Ostatní druhy patří k employee_obstacle.', {
        type: ['string', 'null'],
        enum: [
          'medical_examination', 'commute_prevented_disabled', 'own_wedding', 'child_wedding',
          'childbirth_transport', 'death_close_relative', 'death_relative', 'family_escort',
          'disabled_child_escort', 'coworker_funeral', 'relocation_employer_interest', 'job_search_redundancy',
          'blood_donation', 'employee_representation', 'qualification_training', 'other_paid_employee',
          'downtime', 'weather_interruption', 'other_employer_obstacle', 'partial_unemployment', 'partial_work', null,
        ],
      }),
      compensation_rate_basis_points: int('Pouze pro placenou překážku. 10000 odpovídá 100 %. Při vynechání se použije sazba podle druhu překážky.', { minimum: 6000, maximum: 10000 }),
      compensation_rate_reason: str('Důvod sazby u placené překážky. Povinný při změně sazby a u partial_unemployment nebo other_paid_employee.', { maxLength: 500 }),
      timezone_name: str('IANA časová zóna.', { default: 'Europe/Prague' }),
      partial_first_minutes: int('Minuty absence v prvním dni při částečném dni.', { minimum: 1 }),
      partial_last_minutes: int('Minuty absence v posledním dni při částečném dni.', { minimum: 1 }),
      average_snapshot_id: int('ID schváleného snapshotu průměrného výdělku.'),
      note: str('Poznámka.', { maxLength: 1000 }),
    }, ['employment_id', 'absence_type', 'date_from', 'date_to']),
    write: true,
    run: (c, a, tool) => c.post('/payroll/time/absences', {
      employment_id: a.employment_id,
      absence_type: a.absence_type,
      date_from: a.date_from,
      date_to: a.date_to,
      expected_childbirth_date: a.expected_childbirth_date,
      childbirth_date: a.childbirth_date,
      lone_carer: a.lone_carer,
      obstacle_kind: a.obstacle_kind,
      compensation_rate_basis_points: a.compensation_rate_basis_points,
      compensation_rate_reason: a.compensation_rate_reason,
      timezone_name: a.timezone_name ?? 'Europe/Prague',
      partial_first_minutes: a.partial_first_minutes ?? null,
      partial_last_minutes: a.partial_last_minutes ?? null,
      average_snapshot_id: a.average_snapshot_id ?? null,
      note: a.note ?? null,
    }, tool),
  },
  // ──────────────────────────────────────────────────────────────────────────
  // Odběratelé
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'search_clients',
    api: [
      ['GET', '/api/clients'],
    ],
    title: 'Hledat odběratele',
    description:
      'Najde odběratele/dodavatele podle názvu, IČO nebo e-mailu. Používej k získání '
      + '`client_id` před vystavením faktury.',
    inputSchema: schema({
      query: str('Hledaný text — název firmy, IČO, e-mail.'),
      role: str('Filtr na roli.', { enum: ['all', 'customers', 'vendors'] }),
      ...PAGING,
    }),
    write: false,
    run: (c, a, tool) => c.get('/clients', {
      q: a.query, role: a.role, page: a.page, per_page: a.per_page,
    }, tool),
  },
  {
    name: 'get_client',
    api: [
      ['GET', '/api/clients/{id}'],
    ],
    title: 'Detail odběratele',
    description: 'Kompletní karta odběratele včetně fakturačních údajů a splatnosti.',
    inputSchema: schema({ id: int('ID odběratele.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/clients/${seg(a.id)}`, null, tool),
  },
  {
    name: 'lookup_company_in_ares',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Vyhledat firmu v ARES',
    description:
      'Načte údaje firmy z rejstříku ARES podle IČO — název, adresu, DIČ, právní formu '
      + 'a registraci k DPH. Nic neukládá, jen vrací data.\n\n'
      + 'Používej k ověření údajů před založením odběratele; `create_client` si ale '
      + 'ARES zavolá sám, když mu dáš IČO.\n\n'
      + 'Pozn.: endpoint je v API řešený jako POST, takže i tenhle čtecí dotaz '
      + 'vyžaduje token s rozsahem „čtení a zápis".',
    inputSchema: schema({ ic: str('IČO — 8 číslic.') }, ['ic']),
    write: false,
    run: (c, a, tool) => c.post('/clients/lookup-ares', { ic: String(a.ic).replace(/\D/g, '') }, tool),
  },
  {
    name: 'create_client',
    api: [
      ['POST', '/api/clients'],
      ['POST', '/api/clients/lookup-ares'],
      ['GET', '/api/clients'],
    ],
    title: 'Založit odběratele',
    description:
      'Založí nového odběratele (nebo dodavatele). Typické zadání: '
      + '„založ klienta podle IČO 12345678".\n\n'
      + 'KDYŽ ZADÁŠ `ic`, ÚDAJE SE DOTÁHNOU Z ARES — název, adresa, DIČ i registrace '
      + 'k DPH. Cokoli vyplníš ručně má přednost před tím, co vrátí ARES.\n\n'
      + 'Bez IČO je nutné vyplnit `company_name`, `street`, `city` a `zip`.\n\n'
      + 'Drobný zákazník (`simplified_only: true`, např. stálý zákazník z prodejny) stačí se '
      + 'jménem a e-mailem nebo telefonem, adresa ani IČO nejsou potřeba. Plátce mu ale smí '
      + 'vystavit jen zjednodušený daňový doklad (§ 30 ZDPH) do 10 000 Kč s DPH.\n\n'
      + 'Před založením se kontroluje, jestli odběratel se stejným IČO nebo DIČ už '
      + 'neexistuje — pokud ano, nic se nevytvoří a vrátí se odkaz na stávající '
      + 'kartu. Vědomý duplicitní zápis povolíš přes `allow_duplicate`.',
    inputSchema: schema({
      ic: str('IČO (8 číslic). Když je vyplněné, zbytek se dotáhne z ARES. U zahraničního partnera (`country_iso2` jiné než CZ) identifikátor jeho země, bez ARES.'),
      company_name: str('Firma nebo jméno. Povinné, pokud se nedotáhne z ARES.'),
      street: str('Ulice a číslo popisné.'),
      city: str('Město.'),
      zip: str('PSČ.'),
      country_iso2: str('Kód země, dvě písmena. Výchozí CZ.', { minLength: 2, maxLength: 2 }),
      dic: str('DIČ.'),
      main_email: str('Hlavní e-mail pro zasílání dokladů.'),
      phone: str('Telefon.'),
      language: str('Jazyk dokladů.', { enum: ['cs', 'en'] }),
      hourly_rate: num('Hodinová sazba pro výkazy práce.', { minimum: 0 }),
      is_customer: bool('Je odběratel (výchozí ano).'),
      is_vendor: bool('Je i dodavatel (výchozí ne).'),
      note: str('Interní poznámka.'),
      simplified_only: bool('Drobný zákazník bez adresy — jen zjednodušené daňové doklady (§ 30 ZDPH).'),
      allow_duplicate: bool('Založit i když už odběratel se stejným IČO/DIČ existuje.'),
    }),
    write: true,
    run: async (c, a, tool) => {
      // IČO o 8 číslicích a ARES jen u tuzemského partnera (stejně jako Validation::icError
      // v API); zahraniční partner nese identifikátor své země a ten ověří API.
      const country = String(a.country_iso2 ?? '').trim().toUpperCase();
      const domestic = country === '' || country === 'CZ';
      const ic = domestic ? String(a.ic ?? '').replace(/\D/g, '') : String(a.ic ?? '').trim();
      if (domestic && a.ic && ic.length !== 8) {
        throw new Error(`IČO musí mít 8 číslic, dostal jsem „${a.ic}".`);
      }

      // ── ARES ────────────────────────────────────────────────────────────
      let ares = null;
      let aresNote = domestic ? 'nepoužit (IČO nezadáno)' : 'nepoužit (zahraniční partner)';
      if (ic !== '' && domestic) {
        try {
          const res = await c.post('/clients/lookup-ares', { ic }, tool);
          if (res?.found === false || !res?.data) {
            aresNote = `IČO ${ic} v ARES nenalezeno — údaje se berou jen ze zadání`;
          } else {
            ares = res.data;
            aresNote = `údaje doplněny z ARES (${ares.company_name ?? ''})`;
          }
        } catch (e) {
          // Výpadek rejstříku nesmí zablokovat založení, když má uživatel údaje sám.
          aresNote = `ARES nedostupný (${e.message}) — údaje se berou jen ze zadání`;
        }
      }

      // Ruční zadání má přednost před rejstříkem: uživatel může vědět
      // o změně, která se do ARES ještě nepropsala.
      const pick = (own, fromAres) => {
        const v = own ?? fromAres ?? '';
        return typeof v === 'string' ? v.trim() : v;
      };

      const payload = {
        company_name: pick(a.company_name, ares?.company_name),
        street: pick(a.street, ares?.street),
        city: pick(a.city, ares?.city),
        zip: pick(a.zip, ares?.zip),
        country_iso2: pick(a.country_iso2, ares?.country_iso2) || 'CZ',
        ic: ic || '',
        dic: pick(a.dic, ares?.dic),
        main_email: String(a.main_email ?? '').trim(),
        phone: a.phone ?? null,
        language: a.language ?? 'cs',
        is_customer: a.is_customer !== false,
        is_vendor: a.is_vendor === true,
        note: a.note ?? '',
        simplified_only: a.simplified_only === true,
      };
      if (a.hourly_rate !== undefined) payload.hourly_rate = Number(a.hourly_rate);
      // ARES je pro CZ autoritativní zdroj registrace k DPH.
      if (ares && typeof ares.is_vat_payer === 'boolean') payload.is_vat_payer = ares.is_vat_payer;

      if (payload.simplified_only && payload.main_email === '' && !payload.phone) {
        throw new Error('Drobný zákazník musí mít e-mail nebo telefon.');
      }
      const required = payload.simplified_only ? ['company_name'] : ['company_name', 'street', 'city', 'zip'];
      const missing = required.filter((f) => payload[f] === '');
      if (missing.length > 0) {
        throw new Error(
          `Chybí povinné údaje: ${missing.join(', ')}. `
          + (ic === ''
            ? 'Zadej je, nebo předej `ic` a doplní se z ARES.'
            : `Z ARES se nedotáhly (${aresNote}), doplň je ručně.`),
        );
      }

      // ── Kontrola duplicity ──────────────────────────────────────────────
      if (!a.allow_duplicate) {
        for (const [field, value] of [['IČO', payload.ic], ['DIČ', payload.dic]]) {
          if (!value) continue;
          const found = rows(await c.get('/clients', { q: value, per_page: 10 }, tool));
          const hit = found.find((x) => String(x[field === 'IČO' ? 'ic' : 'dic'] ?? '').trim() === value);
          if (hit) {
            throw new Error(
              `Odběratel se stejným ${field} už existuje: „${hit.company_name}" (id ${hit.id}). `
              + 'Nic jsem nezakládal. Pokud má vzniknout druhá karta, zavolej znovu '
              + 's `allow_duplicate: true`.',
            );
          }
        }
      }

      const created = await c.post('/clients', payload, tool);
      return { ares: aresNote, client: created };
    },
  },
  {
    name: 'update_client',
    api: [
      ['GET', '/api/clients/{id}'],
      ['PUT', '/api/clients/{id}'],
      ['POST', '/api/clients/lookup-ares'],
    ],
    title: 'Upravit odběratele',
    description:
      'Změní údaje existujícího odběratele. Uveď jen to, co se má změnit — zbytek '
      + 'karty se zachová.\n\n'
      + '`refresh_from_ares: true` znovu natáhne název, adresu a DIČ z rejstříku '
      + 'podle IČO na kartě. Ručně zadané hodnoty mají i tady přednost před tím, '
      + 'co vrátí ARES. Plátcovství DPH (`is_vat_payer`) se mění VÝHRADNĚ '
      + 'explicitním zadáním — ani ARES ho tady tiše nepřepíše.',
    inputSchema: schema({
      id: int('ID odběratele.'),
      refresh_from_ares: bool('Přenačíst údaje z ARES podle IČO na kartě.'),
      company_name: str('Firma nebo jméno.'),
      street: str('Ulice a číslo popisné.'),
      city: str('Město.'),
      zip: str('PSČ.'),
      country_iso2: str('Kód země, dvě písmena.', { minLength: 2, maxLength: 2 }),
      ic: str('IČO (8 číslic), u zahraničního partnera identifikátor jeho země.'),
      dic: str('DIČ.'),
      is_vat_payer: bool('Plátce DPH. Bez zadání se stávající hodnota na kartě nemění.'),
      main_email: str('Hlavní e-mail pro zasílání dokladů.'),
      phone: str('Telefon.'),
      language: str('Jazyk dokladů.', { enum: ['cs', 'en'] }),
      hourly_rate: num('Hodinová sazba pro výkazy práce.', { minimum: 0 }),
      payment_due_days: int('Splatnost ve dnech.', { minimum: 0 }),
      is_customer: bool('Je odběratel.'),
      is_vendor: bool('Je dodavatel.'),
      note: str('Interní poznámka.'),
      simplified_only: bool('Drobný zákazník bez adresy — jen zjednodušené daňové doklady (§ 30 ZDPH). Vypnutí vyžaduje adresu.'),
    }, ['id']),
    write: true,
    run: async (c, a, tool) => {
      const current = await c.get(`/clients/${seg(a.id)}`, null, tool);
      if (!current?.id) throw new Error(`Odběratel #${a.id} nenalezen.`);

      let ares = null;
      let aresNote = 'nepoužit';
      if (a.refresh_from_ares) {
        const ic = String(a.ic ?? current.ic ?? '').replace(/\D/g, '');
        if (ic.length !== 8) {
          throw new Error('Přenačtení z ARES vyžaduje platné IČO — karta ho nemá a nebylo zadané.');
        }
        try {
          const res = await c.post('/clients/lookup-ares', { ic }, tool);
          if (res?.found === false || !res?.data) aresNote = `IČO ${ic} v ARES nenalezeno`;
          else { ares = res.data; aresNote = 'údaje přenačteny z ARES'; }
        } catch (e) {
          throw new Error(`ARES je nedostupný (${e.message}), údaje jsem neměnil.`);
        }
      }

      const payload = changed(a, [
        'company_name', 'street', 'city', 'zip', 'country_iso2', 'ic', 'dic', 'main_email', 'phone',
        'language', 'hourly_rate', 'is_customer', 'is_vendor', 'is_vat_payer', 'note', 'simplified_only',
      ]);
      for (const key of ['company_name', 'street', 'city', 'zip', 'country_iso2', 'dic']) {
        if (payload[key] === undefined && ares?.[key] !== undefined) payload[key] = ares[key];
      }
      if (a.payment_due_days !== undefined) {
        payload.payment_due_default = a.payment_due_days;
        payload.payment_due_unit = 'days';
      }

      const updated = await c.put(`/clients/${seg(a.id)}`, payload, tool);
      return { ares: aresNote, client: updated };
    },
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Fakturace
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_invoices',
    api: [
      ['GET', '/api/invoices'],
    ],
    title: 'Seznam vystavených faktur',
    description:
      'Vystavené doklady seskupené po měsících. Filtruje se přes stav, typ, odběratele, '
      + 'období a měnu. Pro dotazy typu „co nám nezaplatili" použij raději '
      + '`list_unpaid_invoices` — má správně nastavené filtry včetně záloh.',
    inputSchema: schema({
      query: str('Fulltext — variabilní symbol, odběratel, popis.'),
      status: str('Stav dokladu, více hodnot čárkou.', { examples: ['draft,issued', 'paid'] }),
      type: str('Typ dokladu, více hodnot čárkou.', { examples: ['invoice,proforma'] }),
      client_id: int('Jen doklady tohoto odběratele.'),
      project_id: int('Jen doklady této zakázky.'),
      year: int('Rok podle data zdanitelného plnění (jinak data vystavení).'),
      month: int('Měsíc 1–12; dává smysl spolu s `year`.', { minimum: 1, maximum: 12 }),
      date_from: date('Doklady od tohoto data (RRRR-MM-DD).'),
      date_to: date('Doklady do tohoto data (RRRR-MM-DD).'),
      currency: str('Kód měny, např. CZK nebo EUR.'),
      unpaid_only: bool('Jen neuhrazené doklady.'),
      overdue: bool('Jen doklady po splatnosti. Faktura s pozastávkou jen tehdy, když po splatnosti zbývá neuhrazená část.'),
      retention: str('Faktury s pozastávkou: `open` = s neuhrazenou pozastávkou, `any` = všechny.', { enum: ['open', 'any'] }),
      include_dimensions: bool('Přidat dimenze dokladů; vyžaduje právo číst účetnictví.'),
      unpaid_as_of: date('Historický stav neuhrazených dokladů k datu.'),
      booked: bool('Zaúčtované (true) nebo dosud nezaúčtované účtovatelné doklady (false).'),
      revenue_category_id: str('Kategorie tržeb, ID oddělená čárkou; none = bez kategorie.'),
      revenue_category_exclude: str('Vyloučené kategorie tržeb, ID oddělená čárkou; none = bez kategorie.'),
      oss_review: str('Doklady vyžadující posouzení OSS.', { enum: ['domestic', 'oss', 'any'] }),
      group_by_month: bool('Seskupit po měsících. Výchozí ano.'),
      include_vat_breakdown: bool('Přidat rozpis DPH.'),
      include_posting_accounts: bool('Přidat předkontace účetních účtů.'),
      include_kh: bool('Přidat části kontrolního hlášení.'),
      include_vat_classification: bool('Přidat členění plnění z evidence DPH a skutečné řádky přiznání.'),
      sort_key: str('Řazení podle sloupce.', { enum: [
        'number', 'client', 'type', 'issued', 'due', 'amount', 'status', 'paid_at', 'payment_method', 'booked_at',
        'amount_czk', 'base', 'vat', 'total', 'project', 'sent_at', 'paid_total', 'remaining_amount',
      ] }),
      sort_dir: str('Směr řazení, výchozí sestupně.', { enum: ['asc', 'desc'] }),
      ...PAGING,
    }),
    write: false,
    run: (c, a, tool) => c.get('/invoices', {
      q: a.query,
      page: a.page,
      per_page: a.per_page,
      sort_key: a.sort_key,
      sort_dir: a.sort_dir,
      filter: {
        status: a.status,
        type: a.type,
        client_id: a.client_id,
        project_id: a.project_id,
        year: a.year,
        month: a.month,
        date_from: a.date_from,
        date_to: a.date_to,
        currency: a.currency,
        unpaid_only: a.unpaid_only,
        overdue: a.overdue,
        retention: a.retention,
        include_dimensions: a.include_dimensions === undefined ? undefined : a.include_dimensions ? 1 : 0,
        unpaid_as_of: a.unpaid_as_of,
        booked: a.booked === undefined ? undefined : a.booked ? 1 : 0,
        revenue_category_id: a.revenue_category_id,
        revenue_category_exclude: a.revenue_category_exclude,
        oss_review: a.oss_review,
        group_by_month: a.group_by_month === undefined ? undefined : a.group_by_month ? 1 : 0,
        include_vat_breakdown: a.include_vat_breakdown === undefined ? undefined : a.include_vat_breakdown ? 1 : 0,
        include_posting_accounts: a.include_posting_accounts === undefined ? undefined : a.include_posting_accounts ? 1 : 0,
        include_kh: a.include_kh === undefined ? undefined : a.include_kh ? 1 : 0,
        include_vat_classification: a.include_vat_classification === undefined ? undefined : a.include_vat_classification ? 1 : 0,
      },
    }, tool),
  },
  {
    name: 'list_unpaid_invoices',
    api: [
      ['GET', '/api/invoices'],
    ],
    title: 'Nezaplacené faktury',
    description:
      'Přehled neuhrazených vystavených dokladů — volitelně jen ty po splatnosti. '
      + 'Tohle je správný nástroj na dotazy „kdo nám dluží", „co je po splatnosti" '
      + 'a „kolik máme v pohledávkách".',
    inputSchema: schema({
      overdue_only: bool('Jen doklady po splatnosti (výchozí ne).'),
      client_id: int('Omezit na jednoho odběratele.'),
      ...PAGING,
    }),
    write: false,
    run: (c, a, tool) => c.get('/invoices', {
      page: a.page,
      per_page: a.per_page ?? 200,
      filter: {
        unpaid_only: true,
        overdue: a.overdue_only,
        client_id: a.client_id,
      },
    }, tool),
  },
  {
    name: 'get_invoice',
    api: [
      ['GET', '/api/invoices/{id}'],
    ],
    title: 'Detail faktury',
    description: 'Hlavička, položky, rozpis DPH, stav úhrady a historie dokladu.',
    inputSchema: schema({ id: int('ID faktury.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/invoices/${seg(a.id)}`, null, tool),
  },
  {
    name: 'list_invoice_payments',
    api: [
      ['GET', '/api/invoices/{id}/payments'],
    ],
    title: 'Úhrady faktury',
    description: 'Zaevidované úhrady konkrétního dokladu (částka, datum, zdroj).',
    inputSchema: schema({ id: int('ID faktury.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/invoices/${seg(a.id)}/payments`, null, tool),
  },
  {
    name: 'create_invoice',
    api: [
      ['GET', '/api/invoices/{id}'],
      ['POST', '/api/invoices'],
    ],
    title: 'Vytvořit fakturu (koncept)',
    description:
      'Založí NOVÝ DOKLAD JAKO KONCEPT. Číslo dokladu se přiděluje až při vystavení '
      + '(`issue_invoice`), takže je pořád možné koncept zkontrolovat nebo smazat.\n\n'
      + 'Před voláním si zjisti `client_id` (`search_clients`) a `vat_rate_id` '
      + '(`list_vat_rates`). Ceny položek se zadávají BEZ DPH, pokud nenastavíš '
      + '`prices_include_vat`. Číselníky k dalším polím: `list_number_series`, `list_revenue_categories`, '
      + '`list_price_levels`, `list_cash_registers`, `list_branding_profiles`, `list_posting_rules`, '
      + '`list_vat_classifications`.\n\n'
      + 'Zjednodušený daňový doklad (`is_simplified: true`) nemusí mít odběratele, server ho naváže na '
      + 'koncového zákazníka. Dobropis (`credit_note`) vzniká k vystavenému dokladu a vyžaduje '
      + '`parent_invoice_id`; obvykle je jednodušší `cancel_invoice` s `mode: "credit_note"`, který položky '
      + 'zkopíruje se zápornými částkami.\n\n'
      + 'Splátkový kalendář k nájmu (§ 31 ZDPH) je `invoice_type: "rent_calendar"`, vyžaduje '
      + '`calendar_contract_ref` a splátky mají vlastní DUZP (`tax_date` v řádku rozpisu). Platební kalendář '
      + 'záloh, typicky energie (§ 31a ZDPH), je `invoice_type: "advance_calendar"` a DUZP nemá. Rozpis plateb '
      + 'je v `payment_schedule`; součty základu, DPH i celkové částky musí sedět na doklad, jinak ho nepůjde '
      + 'vystavit. Rozpis jde doplnit i později přes `set_invoice_payment_schedule`. Kalendář v cizí měně '
      + 'vystavit nejde. Při vystavení vznikne ke každé splátce interní doklad, na kterém běží úhrady.',
    inputSchema: schema({
      client_id: int('ID odběratele. Povinné, kromě zjednodušeného dokladu (`is_simplified`) a dobropisu (převezme ho z opravované faktury).'),
      items: {
        type: 'array',
        description: 'Fakturované položky, alespoň jedna. Mezi ně lze vložit textový řádek '
          + '(`item_kind: "text"`, jen `description`); do částek ani DPH nevstupuje.',
        minItems: 1,
        items: schema({
          item_kind: str('„text" = textový řádek jen s popisem; jinak běžná položka.', { enum: ['standard', 'text'] }),
          description: str('Text položky.'),
          quantity: num('Množství. Nesmí být nula. U běžné položky povinné.'),
          unit: str('Měrná jednotka, výchozí "ks".'),
          unit_price_without_vat: num('Jednotková cena bez DPH. U běžné položky povinná.'),
          vat_rate_id: int('ID sazby DPH, viz `list_vat_rates`. U běžné položky povinné.'),
          stock_item_id: int('Volitelná vazba na skladovou kartu.'),
          warehouse_id: int('Sklad k výdeji; jen spolu se `stock_item_id`.'),
          accrual_from: date('Časové rozlišení výnosu od (RRRR-MM-DD), jen spolu s `accrual_to`.'),
          accrual_to: date('Časové rozlišení výnosu do (RRRR-MM-DD).'),
          ...INVOICE_ITEM_ACCOUNTING,
        }, ['description']),
      },
      invoice_type: str('Typ dokladu, výchozí "invoice".', {
        enum: ['invoice', 'proforma', 'credit_note', 'rent_calendar', 'advance_calendar'],
      }),
      parent_invoice_id: int('Jen `credit_note`: vystavený doklad, který dobropis opravuje. Povinné.', { minimum: 1 }),
      payment_schedule: PAYMENT_SCHEDULE_INPUT,
      calendar_contract_ref: str('Jen `rent_calendar`: nájemní smlouva, ke které splátkový kalendář patří (§ 31 ZDPH). Bez ní ho nepůjde vystavit.', { maxLength: 190 }),
      project_id: int('Zakázka; musí patřit odběrateli.'),
      issue_date: date('Datum vystavení (výchozí dnes).'),
      due_date: date('Datum splatnosti (výchozí podle nastavení odběratele).'),
      tax_date: date('Datum zdanitelného plnění. U proformy a kalendáře se ignoruje.'),
      currency: str('Kód měny, např. CZK. Výchozí je měna odběratele.'),
      exchange_rate: num('Ruční kurz místo kurzu ČNB (Kč za jednotku měny). Jen na výslovný pokyn.', { exclusiveMinimum: 0 }),
      language: str('Jazyk dokladu.', { enum: ['cs', 'en'] }),
      prices_include_vat: bool('Ceny položek jsou včetně DPH (DPH se dopočítá shora).'),
      reverse_charge: bool('Přenesená daňová povinnost.'),
      discount_percent: num('Sleva z celé faktury v procentech (0–100). Slevovou položku NEposílej v `items`.', { minimum: 0, maximum: 100 }),
      revenue_category_id: int('Kategorie tržby (`list_revenue_categories`). Bez zadání ji doplní server podle zakázky nebo pravidel.'),
      note: str('Poznámka pod položkami.'),
      varsymbol: str('Ruční číslo dokladu; jinak se přidělí automaticky při vystavení.'),
      ...INVOICE_HEADER_INPUT,
    }, ['items']),
    write: true,
    run: async (c, a, tool) => {
      const body = retentionNulls(zeroIdsToNull(withPaymentSchedule({ ...a })));
      checkCashRegister(body.payment_method, body.cash_register_id);
      if (body.invoice_type === 'credit_note') {
        if (body.parent_invoice_id === undefined) {
          throw new Error(
            'Dobropis musí odkazovat na opravovaný doklad (`parent_invoice_id`), jinak nepůjde do kontrolního '
            + 'hlášení ani k zápočtu. Nejjednodušší je `cancel_invoice` s `mode: "credit_note"` u původního dokladu.',
          );
        }
        const parent = await c.get(`/invoices/${seg(body.parent_invoice_id)}`, null, tool);
        if (!['issued', 'sent', 'reminded', 'paid'].includes(parent?.status) || parent?.invoice_type === 'credit_note') {
          throw new Error(`Doklad #${body.parent_invoice_id} není vystavená faktura, dobropis k němu založit nejde.`);
        }
        if (body.client_id !== undefined && Number(body.client_id) !== Number(parent.client_id)) {
          throw new Error('Dobropis musí mít stejného odběratele jako opravovaný doklad.');
        }
        body.client_id ??= parent.client_id;
      } else if (body.parent_invoice_id !== undefined) {
        throw new Error('`parent_invoice_id` patří jen dobropisu (`invoice_type: "credit_note"`).');
      }
      if (body.client_id === undefined && body.is_simplified !== true) {
        throw new Error('Zadejte odběratele (`client_id`, viz `search_clients`). Bez něj jde založit jen zjednodušený doklad (`is_simplified: true`).');
      }
      if (body.currency !== undefined) body.currency = String(body.currency).trim().toUpperCase();
      return checkCreatedSchedule(body, await c.post('/invoices', body, tool));
    },
  },
  {
    name: 'issue_invoice',
    api: [
      ['POST', '/api/invoices/{id}/issue'],
    ],
    title: 'Vystavit fakturu',
    description:
      'Vystaví koncept — přidělí číslo dokladu a uzamkne ho pro editaci. '
      + 'NEVRATNÝ KROK: vystavený doklad už nelze prostě smazat, jen stornovat nebo dobropisovat. '
      + 'Vystavuj až po potvrzení uživatelem.',
    inputSchema: schema({ id: int('ID konceptu faktury.') }, ['id']),
    write: true,
    run: (c, a, tool) => c.post(`/invoices/${seg(a.id)}/issue`, {}, tool),
  },
  {
    name: 'update_invoice',
    api: [
      ['GET', '/api/invoices/{id}'],
      ['PUT', '/api/invoices/{id}'],
      ['GET', '/api/projects'],
      ['GET', '/api/clients'],
      ['GET', '/api/invoices'],
    ],
    title: 'Upravit hlavičku konceptu faktury',
    description:
      'Změní hlavičku KONCEPTU faktury (odběratele, data, splatnost, měnu, kurz, jazyk, způsob úhrady, '
      + 'pokladnu, číselnou řadu, cenovou hladinu, branding, zaokrouhlení, poznámky, zakázku, slevu…). '
      + 'Zadaná pole se změní, ostatní zůstanou, položky beze změny včetně účtů a předkontací. Na položky '
      + 'jsou `add_invoice_item`, `update_invoice_item` a `remove_invoice_item`.\n\n'
      + 'Doklad určíš `invoice_id`, nebo názvem odběratele (`client`) či zakázky (`project`). '
      + 'Když má odběratel víc konceptů, nástroj nehádá a vypíše je.\n\n'
      + 'Po změně odběratele, DUZP, data vystavení nebo přenesené povinnosti server znovu odvodí členění DPH '
      + 'hlavičky i položek. Po změně měny nebo data načte kurz ČNB (ruční kurz zadej `exchange_rate`). '
      + 'Součty a DPH přepočítá server; vrátí upravený doklad. Vystavenou fakturu nástroj odmítne: ta se '
      + 'opravuje dobropisem nebo stornem (`cancel_invoice`).',
    inputSchema: schema({
      invoice_id: int('ID konceptu faktury. Když chybí, dohledá se podle `client` / `project`.'),
      client: str('Název odběratele, alternativa k `invoice_id`.'),
      project: str('Název zakázky, alternativa k `invoice_id`.'),
      client_id: int('Nový odběratel konceptu (`search_clients`). Zakázka jiného odběratele se z dokladu odebere.', { minimum: 1 }),
      issue_date: date('Datum vystavení.'),
      due_date: date('Datum splatnosti. „Posuň o 14 dní" si spočítej z `get_invoice`.'),
      tax_date: date('Datum zdanitelného plnění (DUZP).'),
      currency: str('Kód měny, např. EUR. Kurz se po změně měny načte znovu z ČNB.', { minLength: 3, maxLength: 3 }),
      exchange_rate: num('Ruční kurz místo kurzu ČNB. Zadávej jen na výslovný pokyn.', { exclusiveMinimum: 0 }),
      language: str('Jazyk dokladu.', { enum: ['cs', 'en'] }),
      note: str('Poznámka pod položkami. Prázdný text poznámku smaže.'),
      project_id: int('Zakázka; musí patřit odběrateli. 0 zakázku z dokladu odebere.', { minimum: 0 }),
      discount_percent: num('Sleva z celé faktury v procentech (0–100); slevový řádek dopočítá server.', { minimum: 0, maximum: 100 }),
      prices_include_vat: bool(
        'Ceny položek jsou včetně DPH. POZOR: čísla na položkách zůstanou stejná, změní se '
        + 'jen jejich význam, takže se změní celková částka. Ověř si to s uživatelem.',
      ),
      reverse_charge: bool('Přenesená daňová povinnost.'),
      varsymbol: str('Ruční číslo dokladu; prázdný text = přidělí se při vystavení.'),
      revenue_category_id: int('Kategorie tržby (`list_revenue_categories`). 0 kategorii z dokladu odebere.', { minimum: 0 }),
      invoice_type: str('Typ konceptu. Rozpis plateb kalendáře nastaví `set_invoice_payment_schedule`.', {
        enum: ['invoice', 'proforma', 'credit_note', 'rent_calendar', 'advance_calendar'],
      }),
      calendar_contract_ref: str('Jen `rent_calendar`: nájemní smlouva, ke které splátkový kalendář patří (§ 31 ZDPH).', { maxLength: 190 }),
      ...INVOICE_HEADER_INPUT,
    }),
    write: true,
    run: async (c, a, tool) => {
      const { invoiceId } = await resolveDraftInvoice(c, a, tool);
      const invoice = await loadDraftInvoice(c, invoiceId, tool);

      const changes = changed(a, [
        'client_id', 'issue_date', 'due_date', 'tax_date', 'exchange_rate', 'language',
        'project_id', 'discount_percent', 'prices_include_vat', 'reverse_charge', 'varsymbol',
        'invoice_type', 'revenue_category_id', 'calendar_contract_ref', ...INVOICE_HEADER_INPUT_KEYS,
      ]);
      if (a.note !== undefined) changes.note_below_items = a.note;
      zeroIdsToNull(changes);
      retentionNulls(changes);
      for (const key of ['vat_classification_code', 'income_tax_exempt_reason', 'supplier_order_number', 'payment_variable_symbol', 'invoice_description', 'internal_note']) {
        if (changes[key] !== undefined) changes[key] = nullIfEmpty(changes[key]);
      }
      const currencyCode = a.currency !== undefined ? String(a.currency).trim().toUpperCase() : undefined;
      if (currencyCode !== undefined && currencyCode !== String(invoice.currency ?? '').toUpperCase()) {
        changes.currency = currencyCode;
      }
      if (Object.keys(changes).length === 0) {
        throw new Error('Není co měnit. Zadejte aspoň jedno pole hlavičky, které se liší od dokladu.');
      }
      checkCashRegister(changes.payment_method ?? invoice.payment_method,
        changes.cash_register_id !== undefined ? changes.cash_register_id : null);
      if (changes.invoice_type === 'credit_note' && !invoice.parent_invoice_id) {
        throw new Error(
          'Koncept nemá vazbu na opravovaný doklad, dobropis z něj udělat nejde. Dobropis k vystavené faktuře '
          + 'založí `cancel_invoice` s `mode: "credit_note"`.',
        );
      }
      if (changes.client_id !== undefined && Number(changes.client_id) !== Number(invoice.client_id)
        && changes.project_id === undefined) {
        // Zakázka patří odběrateli; server by ji u jiného odběratele odmítl.
        changes.project_id = null;
      }

      const rederive = INVOICE_TAX_CONTEXT.some(
        (key) => changes[key] !== undefined && changes[key] !== invoice[key],
      );
      const recalculate = rederive || ['discount_percent', 'prices_include_vat', 'currency', 'price_level_id']
        .some((key) => changes[key] !== undefined);
      const payload = recalculate
        ? draftPayload(invoice, changes, invoiceLines(invoice).map((item) => lineForPut(item, { rederive })), { rederive })
        : changes;

      const saved = await c.put(`/invoices/${seg(invoiceId)}`, payload, tool);
      return draftResult(invoiceId, { changed: changes }, saved);
    },
  },
  {
    name: 'add_invoice_item',
    api: [
      ['GET', '/api/invoices/{id}'],
      ['PUT', '/api/invoices/{id}'],
      ['GET', '/api/projects'],
      ['GET', '/api/clients'],
      ['GET', '/api/invoices'],
    ],
    title: 'Přidat položku na koncept faktury',
    description:
      'Přidá položku na KONCEPT faktury, např. „přidej na koncept pro ACME dopravu, 1 ks, 350 Kč". '
      + 'Existující položky zůstanou beze změny, včetně skrytých údajů (účty a předkontace, časové '
      + 'rozlišení, sklad, OSS, vazba na výkaz, dimenze).\n\n'
      + 'S `kind: "text"` přidá TEXTOVÝ ŘÁDEK mezi položky (nadpis, poznámka k části dokladu): '
      + 'stačí `description`, množství, cenu ani sazbu nezadávej. Do částek ani DPH nevstupuje.\n\n'
      + 'Doklad určíš `invoice_id`, nebo názvem odběratele (`client`) či zakázky (`project`); '
      + 'při víc konceptech nástroj nehádá a vypíše je.\n\n'
      + 'Sazbu DPH NEHÁDEJ: `vat_rate_id` je povinné (seznam vrátí `list_vat_rates`). '
      + 'Cena je bez DPH, pokud doklad nemá `prices_include_vat`; pak je s DPH.\n\n'
      + 'Zboží se skladovou kartou, která nese recyklační příspěvek (typ poplatku s `is_recycling_fee`), '
      + 'dostane pod sebe řádek příspěvku sám (server ho doplní, množství drží se zbožím). Řádek příspěvku '
      + 'nese `fee_type_id` a `parent_item_id`; odebrání zboží odebere i jeho příspěvek.',
    inputSchema: schema({
      invoice_id: int('ID konceptu faktury. Když chybí, dohledá se podle `client` / `project`.'),
      client: str('Název odběratele, alternativa k `invoice_id`.'),
      project: str('Název zakázky, alternativa k `invoice_id`.'),
      kind: str('Druh řádku: „item" = položka s cenou (výchozí), „text" = jen textový řádek.', { enum: ['item', 'text'] }),
      description: str('Text položky.'),
      quantity: num('Množství. Nesmí být nula. U položky povinné.'),
      unit: str('Měrná jednotka, výchozí „ks".'),
      unit_price_without_vat: num('Jednotková cena (bez DPH, u dokladu s `prices_include_vat` s DPH). U položky povinná.'),
      vat_rate_id: int('ID sazby DPH, viz `list_vat_rates`. U položky povinné.'),
      position: int('Pořadí, na které se položka vloží (1 = první). Výchozí je na konec.', { minimum: 1 }),
      accrual_from: date('Časové rozlišení od (RRRR-MM-DD).'),
      accrual_to: date('Časové rozlišení do (RRRR-MM-DD).'),
      stock_item_id: int('Volitelná vazba na skladovou kartu.'),
      warehouse_id: int('Sklad k výdeji; jen spolu se `stock_item_id`.'),
      ...INVOICE_ITEM_ACCOUNTING,
    }, ['description']),
    write: true,
    run: async (c, a, tool) => {
      const text = a.kind === 'text';
      if (String(a.description ?? '').trim() === '') throw new Error('Zadejte text položky.');
      const quantity = Number(a.quantity);
      if (!text) {
        if (!Number.isFinite(quantity) || quantity === 0) throw new Error('Množství nesmí být nula.');
        if (a.unit_price_without_vat === undefined || !Number.isFinite(Number(a.unit_price_without_vat))) {
          throw new Error('Zadejte jednotkovou cenu položky (`unit_price_without_vat`).');
        }
        if (a.vat_rate_id === undefined) throw new Error('Zadejte sazbu DPH (`vat_rate_id`), viz `list_vat_rates`.');
      }

      const { invoiceId } = await resolveDraftInvoice(c, a, tool);
      const invoice = await loadDraftInvoice(c, invoiceId, tool);
      const lines = invoiceLines(invoice).map((item) => lineForPut(item));

      const added = text
        ? { item_kind: 'text', description: String(a.description).trim() }
        : {
          description: String(a.description).trim(),
          quantity,
          unit: String(a.unit ?? 'ks').trim() || 'ks',
          unit_price_without_vat: Number(a.unit_price_without_vat),
          vat_rate_id: a.vat_rate_id,
          ...changed(a, ['accrual_from', 'accrual_to', 'stock_item_id', 'warehouse_id', ...INVOICE_ITEM_ACCOUNTING_KEYS]),
        };
      const at = a.position !== undefined ? Math.min(Number(a.position), lines.length + 1) - 1 : lines.length;
      lines.splice(at, 0, added);
      // Pořadí se počítá znovu, ať nová položka nesdílí `order_index` s tou, za kterou se vložila.
      lines.forEach((line, index) => { line.order_index = index; });

      const saved = await c.put(`/invoices/${seg(invoiceId)}`, draftPayload(invoice, {}, lines), tool);
      return draftResult(invoiceId, { added: { ...added, row: at + 1 } }, saved);
    },
  },
  {
    name: 'update_invoice_item',
    api: [
      ['GET', '/api/invoices/{id}'],
      ['PUT', '/api/invoices/{id}'],
    ],
    title: 'Upravit položku konceptu faktury',
    description:
      'Změní jednu položku KONCEPTU faktury, např. „změň cenu druhé položky na 1 800 Kč". '
      + 'Položku určíš `item_id`, nebo pořadím `row` (1 = první, jak je vidí uživatel; '
      + 'slevový řádek se nepočítá). Oboje vrátí `get_invoice`.\n\n'
      + 'Změní se jen zadaná pole. Ostatní pole položky (účty, předkontace, časové rozlišení, sklad, '
      + 'OSS, vazba na výkaz) i ostatní položky zůstanou. Sazbu DPH měň jen na výslovný pokyn; daňové '
      + 'zařazení řádku pak server odvodí znovu. Účet, protiúčet, předkontaci nebo kód členění DPH '
      + 'zrušíš prázdným textem (server pak použije výchozí).',
    inputSchema: schema({
      invoice_id: int('ID konceptu faktury.'),
      item_id: int('ID položky.'),
      row: int('Pořadí položky, od 1. Alternativa k `item_id`.', { minimum: 1 }),
      description: str('Nový text položky.'),
      quantity: num('Nové množství. Nesmí být nula.'),
      unit: str('Nová měrná jednotka.'),
      unit_price_without_vat: num('Nová jednotková cena (bez DPH, u dokladu s `prices_include_vat` s DPH).'),
      vat_rate_id: int('Nová sazba DPH, viz `list_vat_rates`. Jen na výslovný pokyn.'),
      accrual_from: str('Časové rozlišení od (RRRR-MM-DD); prázdný text ho zruší.'),
      accrual_to: str('Časové rozlišení do (RRRR-MM-DD); prázdný text ho zruší.'),
      ...INVOICE_ITEM_ACCOUNTING,
    }, ['invoice_id']),
    write: true,
    run: async (c, a, tool) => {
      const changes = changed(a, [
        'description', 'quantity', 'unit', 'unit_price_without_vat', 'vat_rate_id',
        'accrual_from', 'accrual_to', ...INVOICE_ITEM_ACCOUNTING_KEYS,
      ]);
      if (Object.keys(changes).length === 0) throw new Error('Není co měnit. Zadejte aspoň jedno pole položky.');
      if (changes.quantity !== undefined && !(Number(changes.quantity) !== 0)) {
        throw new Error('Množství nesmí být nula.');
      }

      const invoice = await loadDraftInvoice(c, a.invoice_id, tool);
      const items = invoiceLines(invoice);
      const index = pickInvoiceLine(items, a);
      const before = items[index];
      if (isTextRow(before) && Object.keys(changes).some((key) => key !== 'description')) {
        throw new Error('Textový řádek nese jen text, změnit jde jen `description`.');
      }

      const rateChanged = changes.vat_rate_id !== undefined && Number(changes.vat_rate_id) !== Number(before.vat_rate_id);
      const lines = items.map((item, i) => lineForPut(item, {
        rederive: i === index && rateChanged && changes.vat_classification_code === undefined,
      }));
      const line = lines[index];
      for (const key of ['accrual_from', 'accrual_to', ...INVOICE_ITEM_ACCOUNTING_KEYS]) {
        if (changes[key] !== undefined) changes[key] = nullIfEmpty(changes[key]);
      }
      Object.assign(line, changes);
      if (changes.unit !== undefined && changes.unit !== before.unit) {
        line.duration_minutes = null;
      } else if (changes.quantity !== undefined && line.duration_minutes != null) {
        // U časové položky platí délka v minutách a množství z ní server dopočítá.
        line.duration_minutes = Math.round(Number(changes.quantity) * 60);
      }

      const saved = await c.put(`/invoices/${seg(a.invoice_id)}`, draftPayload(invoice, {}, lines), tool);
      return draftResult(Number(a.invoice_id), {
        row: index + 1,
        before: { description: before.description, quantity: before.quantity, unit: before.unit,
          unit_price_without_vat: before.unit_price_without_vat, vat_rate_id: before.vat_rate_id },
        changed: changes,
      }, saved);
    },
  },
  {
    name: 'remove_invoice_item',
    api: [
      ['GET', '/api/invoices/{id}'],
      ['PUT', '/api/invoices/{id}'],
    ],
    title: 'Odebrat položku z konceptu faktury',
    description:
      'Odebere jednu položku KONCEPTU faktury, určenou `item_id` nebo pořadím `row` '
      + '(1 = první, slevový řádek se nepočítá). Ostatní položky zůstanou beze změny včetně svých dimenzí. '
      + 'Jedinou položku odebrat nejde, doklad musí nějakou mít.\n\n'
      + 'Bez `confirm: true` nic neodebere a jen vrátí, která položka by zmizela.',
    inputSchema: schema({
      invoice_id: int('ID konceptu faktury.'),
      item_id: int('ID položky.'),
      row: int('Pořadí položky, od 1. Alternativa k `item_id`.', { minimum: 1 }),
      confirm: CONFIRM,
    }, ['invoice_id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const invoice = await loadDraftInvoice(c, a.invoice_id, tool);
      const items = invoiceLines(invoice);
      const index = pickInvoiceLine(items, a);
      const target = items[index];
      // Textové řádky nejsou plnění: doklad musí mít aspoň jednu skutečnou položku.
      if (!isTextRow(target) && items.filter((item) => !isTextRow(item)).length === 1) {
        throw new Error('Doklad má jen tuto položku a bez položek ho uložit nejde. Upravte ji, nebo koncept smažte (`delete_invoice_draft`).');
      }
      requireConfirm(a, 'Z konceptu se má odebrat položka',
        `${index + 1}. ${target.description} (${target.quantity} ${target.unit ?? ''} × ${target.unit_price_without_vat})`);

      const lines = items.filter((_, i) => i !== index).map((item) => lineForPut(item));
      const saved = await c.put(`/invoices/${seg(a.invoice_id)}`, draftPayload(invoice, {}, lines), tool);
      return draftResult(Number(a.invoice_id), { removed: { row: index + 1, ...lineForPut(target) } }, saved);
    },
  },
  {
    name: 'send_invoice',
    api: [
      ['POST', '/api/invoices/{id}/send'],
    ],
    title: 'Odeslat fakturu e-mailem',
    description:
      'Odešle vystavenou fakturu e-mailem odběrateli. Bez `to` se použijí fakturační '
      + 'adresy z karty odběratele. ODESLANÝ E-MAIL SE NEDÁ VZÍT ZPĚT — posílej jen na výslovný pokyn.',
    inputSchema: schema({
      id: int('ID faktury.'),
      to: { type: 'array', items: { type: 'string' }, description: 'Přepis příjemců; jinak adresy odběratele.' },
      cc: { type: 'array', items: { type: 'string' }, description: 'Kopie.' },
      bcc: { type: 'array', items: { type: 'string' }, description: 'Skrytá kopie.' },
      subject_override: str('Vlastní předmět zprávy.'),
      note: str('Text doplněný do těla e-mailu.'),
      email_profile_id: int('Odesílací profil firmy (musí být aktivní). Bez něj se použije profil brandingu, výchozí profil, profil s adresou odesílatele dokladu nebo jediný aktivní profil.'),
    }, ['id']),
    write: true,
    run: (c, a, tool) => c.post(`/invoices/${seg(a.id)}/send`, {
      to: a.to, cc: a.cc, bcc: a.bcc, subject_override: a.subject_override, note: a.note,
      email_profile_id: a.email_profile_id,
    }, tool),
  },
  {
    name: 'mark_invoice_paid',
    api: [
      ['POST', '/api/invoices/{id}/mark-paid'],
    ],
    title: 'Označit fakturu jako uhrazenou',
    description:
      'Zaeviduje úhradu dokladu. Používej jen tam, kde platba nepřijde z bankovního '
      + 'výpisu (hotovost, ruční dohledání) — spárované platby z výpisu se evidují samy.\n\n'
      + 'U faktury s pozastávkou uhradí celý zbytek VČETNĚ pozastávky. Jen část k úhradě nyní zaeviduje '
      + '`add_invoice_payment` s částkou `retention_state.outstanding_now` z `get_invoice`.',
    inputSchema: schema({
      id: int('ID faktury.'),
      paid_at: date('Datum úhrady (RRRR-MM-DD). Výchozí dnes.'),
      send_payment_thanks: bool('Poslat odběrateli děkovný e-mail za úhradu. E-mail nejde vzít zpět, jen na výslovný pokyn.'),
    }, ['id']),
    write: true,
    run: (c, a, tool) => c.post(`/invoices/${seg(a.id)}/mark-paid`, changed(a, ['paid_at', 'send_payment_thanks']), tool),
  },
  {
    name: 'send_invoice_reminder',
    api: [
      ['POST', '/api/invoices/{id}/reminder'],
    ],
    title: 'Poslat upomínku',
    description:
      'Odešle upomínku k nezaplacené faktuře po splatnosti. Stejně jako `send_invoice` '
      + 'jde o nevratné odeslání e-mailu zákazníkovi — jen na výslovný pokyn.',
    inputSchema: schema({
      id: int('ID faktury.'),
      to: { type: 'array', items: { type: 'string' }, description: 'Přepis příjemců; jinak adresy pro upomínky z karty odběratele (`get_invoice_recipients` s `type: "reminders"`).' },
      cc: { type: 'array', items: { type: 'string' }, description: 'Kopie.' },
      bcc: { type: 'array', items: { type: 'string' }, description: 'Skrytá kopie.' },
    }, ['id']),
    write: true,
    run: (c, a, tool) => c.post(`/invoices/${seg(a.id)}/reminder`, changed(a, ['to', 'cc', 'bcc']), tool),
  },
  // ──────────────────────────────────────────────────────────────────────────
  // Výkazy práce a materiálu
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_projects',
    api: [
      ['GET', '/api/projects'],
    ],
    title: 'Seznam zakázek',
    description:
      'Zakázky s hodinovou sazbou, měnou a splatností. Používej k dohledání '
      + '`project_id` a k ověření sazby před zápisem do výkazu práce.',
    inputSchema: schema({
      status: str('Stav zakázky.', { enum: ['active', 'paused', 'closed'] }),
      client_id: int('Jen zakázky tohoto odběratele.'),
      ...PAGING,
    }),
    write: false,
    run: (c, a, tool) => c.get('/projects', {
      page: a.page,
      per_page: a.per_page,
      filter: { status: a.status, client_id: a.client_id },
    }, tool),
  },
  {
    name: 'get_project',
    api: [
      ['GET', '/api/projects/{id}'],
    ],
    title: 'Detail zakázky',
    description:
      'Vrátí kartu zakázky včetně obratu po měsících a letech, počtu faktur '
      + 'a souhrnu nezaplacených dokladů. Použij před úpravou zakázky.',
    inputSchema: schema({ id: int('ID zakázky.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/projects/${seg(a.id)}`, null, tool),
  },
  {
    name: 'project_stats',
    api: [
      ['GET', '/api/projects/stats'],
    ],
    title: 'Statistiky zakázek',
    description:
      'Agregovaný přehled zakázek: nejlepší zakázky letos, loni a za posledních '
      + '12 měsíců, obraty po letech a rozpad podle stavu.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/projects/stats', null, tool),
  },
  {
    name: 'project_profitability',
    api: [
      ['GET', '/api/projects/profitability'],
      ['GET', '/api/projects/{id}/profit'],
    ],
    title: 'Ziskovost zakázek',
    description:
      'Výnosy, náklady a ziskovost všech zakázek; s `id` vrátí detail jedné zakázky. '
      + 'Jde o analytický přehled, nic se nemění.',
    inputSchema: schema({
      id: int('ID zakázky; bez ID přehled všech zakázek.'),
      date_from: date('Začátek období.'),
      date_to: date('Konec období.'),
      include_archived: bool('V přehledu zahrnout archivované zakázky.'),
    }),
    write: false,
    run: (c, a, tool) => a.id
      ? c.get(`/projects/${seg(a.id)}/profit`, { date_from: a.date_from, date_to: a.date_to }, tool)
      : c.get('/projects/profitability', {
        date_from: a.date_from,
        date_to: a.date_to,
        include_archived: a.include_archived ? 1 : undefined,
      }, tool),
  },
  {
    name: 'save_project',
    api: [
      ['GET', '/api/projects/{id}'],
      ['POST', '/api/projects'],
      ['PUT', '/api/projects/{id}'],
    ],
    title: 'Založit nebo upravit zakázku',
    description:
      'Bez `id` založí novou zakázku; tehdy vyžaduje `client_id`, `name` '
      + 'a `payment_due_days`. S `id` načte současný stav a změní jen zadaná pole, '
      + 'aby se ostatní nastavení neztratilo.',
    inputSchema: schema(PROJECT_INPUT),
    write: true,
    run: async (c, a, tool) => {
      if (!a.id) {
        const missing = ['client_id', 'name', 'payment_due_days'].filter(
          (key) => a[key] === undefined || a[key] === '',
        );
        if (missing.length > 0) {
          throw new Error(`Pro novou zakázku chybí: ${missing.join(', ')}.`);
        }
        return c.post('/projects', changed(a, PROJECT_FIELDS), tool);
      }

      const current = await c.get(`/projects/${seg(a.id)}`, null, tool);
      return c.put(`/projects/${seg(a.id)}`, merged(current, a, PROJECT_FIELDS), tool);
    },
  },
  {
    name: 'archive_project',
    api: [
      ['GET', '/api/projects/{id}'],
      ['POST', '/api/projects/{id}/archive'],
    ],
    title: 'Archivovat zakázku',
    description:
      'Skryje zakázku z běžných seznamů, ale zachová její doklady a historii. '
      + 'Bez `confirm: true` pouze načte a vypíše zakázku k potvrzení.',
    inputSchema: schema({ id: int('ID zakázky.'), confirm: CONFIRM }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const project = await confirmed(c, a, tool, {
        path: `/projects/${seg(a.id)}`,
        action: 'Archivovat se má zakázka',
        label: (row) => nameOf(row, a.id),
      });
      return { archived: project, result: await c.post(`/projects/${seg(a.id)}/archive`, {}, tool) };
    },
  },
  {
    name: 'delete_project',
    api: [
      ['GET', '/api/projects/{id}'],
      ['DELETE', '/api/projects/{id}'],
    ],
    title: 'Smazat nepoužitou zakázku',
    description:
      'Nevratně smaže pouze zakázku bez vystavených dokladů; zakázku s historií '
      + 'API odmítne a má se archivovat. Bez `confirm: true` nic nesmaže.',
    inputSchema: schema({ id: int('ID zakázky.'), confirm: CONFIRM }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const project = await confirmed(c, a, tool, {
        path: `/projects/${seg(a.id)}`,
        action: 'Smazat se má zakázka',
        label: (row) => nameOf(row, a.id),
      });
      return { deleted: project, result: await c.del(`/projects/${seg(a.id)}`, tool) };
    },
  },
  {
    name: 'get_work_report',
    api: [
      ['GET', '/api/invoices/{id}/work-report'],
    ],
    title: 'Výkaz práce a materiálu',
    description:
      'Výkaz navázaný na konkrétní fakturu — řádky práce (popis, datum, hodiny, sazba), '
      + 'řádky materiálu a součty. Vrátí `null`, pokud faktura výkaz zatím nemá.',
    inputSchema: schema({ invoice_id: int('ID faktury.') }, ['invoice_id']),
    write: false,
    run: (c, a, tool) => c.get(`/invoices/${seg(a.invoice_id)}/work-report`, null, tool),
  },
  {
    name: 'add_work_report_entry',
    api: [
      ['GET', '/api/invoices/{id}'],
      ['GET', '/api/invoices/{id}/work-report'],
      ['GET', '/api/projects'],
      ['GET', '/api/clients'],
      ['GET', '/api/invoices'],
      ['GET', '/api/projects/{id}'],
      ['GET', '/api/clients/{id}'],
      ['GET', '/api/settings/supplier'],
      ['PUT', '/api/invoices/{id}/work-report'],
    ],
    title: 'Přidat práci do výkazu',
    description:
      'Přidá řádek odvedené práce do výkazu u KONCEPTU faktury. Typické zadání: '
      + '„přidej do výkazu pro AVYX 3 hodiny práce na MCP serveru".\n\n'
      + 'Doklad určíš buď přímo `invoice_id`, nebo názvem zakázky (`project`) '
      + 'či odběratele (`client`) — nástroj si koncept dohledá sám. Když je konceptů '
      + 'víc, nehádá a vypíše je, ať vybereš.\n\n'
      + 'HODINOVOU SAZBU DOPLNÍ SÁM v pořadí zakázka → odběratel → výchozí sazba firmy. '
      + 'Parametrem `rate` ji lze přebít. Existující řádky výkazu zůstávají beze změny.\n\n'
      + 'Funguje jen na konceptu — u vystaveného dokladu vrátí server chybu.',
    inputSchema: schema({
      description: str('Co se dělalo, např. „Vývoj MCP serveru".'),
      hours: num('Počet hodin. Musí být větší než 0.', { exclusiveMinimum: 0 }),
      invoice_id: int('ID konceptu faktury. Když chybí, dohledá se podle `project` / `client`.'),
      project: str('Název zakázky — alternativa k `invoice_id`.'),
      client: str('Název odběratele — alternativa k `invoice_id`.'),
      work_date: date('Datum provedení práce (RRRR-MM-DD). Nepovinné.'),
      rate: num('Hodinová sazba. Bez zadání se převezme ze zakázky / odběratele / firmy.', { minimum: 0 }),
    }, ['description', 'hours']),
    write: true,
    run: async (c, a, tool) => {
      const hours = Number(a.hours);
      if (!(hours > 0)) throw new Error('Počet hodin musí být větší než 0.');
      if (String(a.description ?? '').trim() === '') throw new Error('Zadejte popis práce.');

      const target = await resolveDraftInvoice(c, a, tool);
      const invoiceId = target.invoiceId;

      const [invoice, report] = await Promise.all([
        c.get(`/invoices/${seg(invoiceId)}`, null, tool),
        c.get(`/invoices/${seg(invoiceId)}/work-report`, null, tool),
      ]);

      const projectId = report?.project_id ?? invoice?.project_id ?? target.projectId ?? null;
      const clientId = invoice?.client_id ?? target.clientId ?? null;

      let rate = Number(a.rate ?? 0);
      let rateFrom = 'zadáno ručně';
      if (!(rate > 0)) {
        // Existující řádky mají přednost před číselníkem: když se výkaz už jednou
        // vyplnil jinou sazbou, nová hodina má sedět s ním, ne s ceníkem.
        const previous = Number(report?.items?.at(-1)?.rate ?? 0);
        if (previous > 0) {
          rate = previous;
          rateFrom = 'poslední řádek výkazu';
        } else {
          const resolved = await resolveHourlyRate(c, { projectId, clientId }, tool);
          rate = resolved.rate;
          rateFrom = resolved.from;
        }
      }

      const items = (report?.items ?? []).map(workReportLine);

      items.push({
        description: String(a.description).trim(),
        work_date: a.work_date ?? null,
        hours,
        rate,
      });

      const saved = await c.put(`/invoices/${seg(invoiceId)}/work-report`, {
        project_id: projectId,
        title: report?.title || defaultReportTitle(invoice),
        vat_rate_id: report?.vat_rate_id ?? null,
        items,
      }, tool);

      return {
        added: { description: String(a.description).trim(), hours, rate, work_date: a.work_date ?? null },
        rate_source: rateFrom,
        invoice_id: invoiceId,
        work_report: saved,
      };
    },
  },
  {
    name: 'add_work_report_material',
    api: [
      ['GET', '/api/invoices/{id}'],
      ['GET', '/api/invoices/{id}/work-report'],
      ['GET', '/api/projects'],
      ['GET', '/api/clients'],
      ['GET', '/api/invoices'],
      ['PUT', '/api/invoices/{id}/work-report/materials'],
    ],
    title: 'Přidat materiál do výkazu',
    description:
      'Přidá řádek materiálu do výkazu u KONCEPTU faktury (spotřebovaný materiál, '
      + 'nakoupené díly). Doklad se určuje stejně jako u `add_work_report_entry`.\n\n'
      + 'Sazbu DPH materiálu nástroj NEHÁDÁ: převezme ji z už existujícího výkazu, '
      + 'jinak ji musíš zadat v `vat_rate_id` (seznam vrátí `list_vat_rates`). '
      + 'Špatná sazba by se propsala do přiznání k DPH.',
    inputSchema: schema({
      description: str('Název materiálu.'),
      quantity: num('Množství. Musí být větší než 0.', { exclusiveMinimum: 0 }),
      unit_price: num('Cena za jednotku bez DPH.', { minimum: 0 }),
      unit: str('Měrná jednotka, výchozí „ks".'),
      invoice_id: int('ID konceptu faktury. Když chybí, dohledá se podle `project` / `client`.'),
      project: str('Název zakázky — alternativa k `invoice_id`.'),
      client: str('Název odběratele — alternativa k `invoice_id`.'),
      vat_rate_id: int('Sazba DPH materiálu. Povinná, pokud výkaz zatím žádnou nemá.'),
    }, ['description', 'quantity', 'unit_price']),
    write: true,
    run: async (c, a, tool) => {
      const quantity = Number(a.quantity);
      if (!(quantity > 0)) throw new Error('Množství musí být větší než 0.');
      if (String(a.description ?? '').trim() === '') throw new Error('Zadejte název materiálu.');

      const target = await resolveDraftInvoice(c, a, tool);
      const invoiceId = target.invoiceId;

      const [invoice, report] = await Promise.all([
        c.get(`/invoices/${seg(invoiceId)}`, null, tool),
        c.get(`/invoices/${seg(invoiceId)}/work-report`, null, tool),
      ]);

      const vatRateId = a.vat_rate_id ?? report?.material_vat_rate_id ?? null;
      if (!vatRateId) {
        throw new Error(
          'Výkaz materiálu zatím nemá sazbu DPH. Zavolej `list_vat_rates` a předej '
          + '`vat_rate_id` — sazbu nelze odvodit automaticky.',
        );
      }

      const materials = (report?.materials ?? []).map((m) => ({
        description: m.description,
        quantity: Number(m.quantity),
        unit: m.unit,
        unit_price: Number(m.unit_price),
      }));

      materials.push({
        description: String(a.description).trim(),
        quantity,
        unit: String(a.unit ?? 'ks').trim() || 'ks',
        unit_price: Number(a.unit_price ?? 0),
      });

      const saved = await c.put(`/invoices/${seg(invoiceId)}/work-report/materials`, {
        project_id: report?.project_id ?? invoice?.project_id ?? target.projectId ?? null,
        material_title: report?.material_title || 'Materiál',
        material_vat_rate_id: vatRateId,
        materials,
      }, tool);

      return { invoice_id: invoiceId, work_report: saved };
    },
  },
  {
    name: 'remove_work_report_entry',
    api: [
      ['GET', '/api/invoices/{id}'],
      ['GET', '/api/invoices/{id}/work-report'],
      ['PUT', '/api/invoices/{id}/work-report'],
    ],
    title: 'Odebrat řádek z výkazu práce',
    description:
      'Smaže jeden řádek práce z výkazu podle pořadí (1 = první řádek). '
      + 'Pořadí zjistíš z `get_work_report`. Ostatní řádky zůstanou beze změny.',
    inputSchema: schema({
      invoice_id: int('ID konceptu faktury.'),
      row: int('Pořadí řádku, od 1.', { minimum: 1 }),
    }, ['invoice_id', 'row']),
    write: true,
    run: async (c, a, tool) => {
      const [invoice, report] = await Promise.all([
        c.get(`/invoices/${seg(a.invoice_id)}`, null, tool),
        c.get(`/invoices/${seg(a.invoice_id)}/work-report`, null, tool),
      ]);

      const items = report?.items ?? [];
      const row = Number(a.row);
      if (row < 1 || row > items.length) {
        throw new Error(`Výkaz má ${items.length} řádků práce, řádek ${row} neexistuje.`);
      }

      const kept = items
        .filter((_, i) => i !== row - 1)
        .map(workReportLine);

      const saved = await c.put(`/invoices/${seg(a.invoice_id)}/work-report`, {
        project_id: report?.project_id ?? invoice?.project_id ?? null,
        title: report?.title || defaultReportTitle(invoice),
        vat_rate_id: report?.vat_rate_id ?? null,
        items: kept,
      }, tool);

      return { removed: items[row - 1], work_report: saved };
    },
  },
  {
    name: 'list_vat_rates',
    api: [
      ['GET', '/api/settings/vat-rates'],
    ],
    title: 'Sazby DPH',
    description:
      'Číselník sazeb DPH s jejich ID. `vat_rate_id` z tohoto seznamu se používá '
      + 'v položkách faktury.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/settings/vat-rates', null, tool),
  },
  {
    name: 'list_currencies',
    api: [
      ['GET', '/api/codebooks/currencies'],
    ],
    title: 'Měny dokladů',
    description:
      'Měny firmy s jejich ID. `currency_id` z tohoto seznamu patří do objednávek '
      + 'u dodavatele a do `resolve_price_list_item`. Bez `include_inactive` jen aktivní měny.',
    inputSchema: schema({
      include_inactive: bool('Vrátit i neaktivní měny (typicky kvůli přijatým fakturám).'),
    }),
    write: false,
    run: (c, a, tool) => c.get('/codebooks/currencies', { include_inactive: a.include_inactive }, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Statistika a přehledy
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'dashboard_summary',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Souhrn nástěnky',
    description:
      'Rychlý přehled: tržby, pohledávky, doklady po splatnosti, stav za aktuální období. '
      + 'Dobrý první dotaz na „jak jsme na tom".',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/dashboard/summary', null, tool),
  },
  {
    name: 'revenue_overview',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Přehled tržeb a zisku',
    description: 'Souhrnné ukazatele obratu, nákladů a zisku za aktuální měsíc, minulý měsíc a od začátku roku.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/crm/overview', null, tool),
  },
  {
    name: 'revenue_monthly',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Tržby po měsících',
    description: 'Časová řada obratu a zisku po měsících — pro trendy a meziroční srovnání.',
    inputSchema: schema({
      months: int('Počet posledních měsíců.', { minimum: 1, maximum: 36 }),
      currency: str('Měna výstupu, například CZK.'),
    }),
    write: false,
    run: (c, a, tool) => c.get('/crm/monthly', { months: a.months, currency: a.currency }, tool),
  },
  {
    name: 'top_clients',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Nejvýznamnější odběratelé',
    description: 'Žebříček odběratelů podle obratu za období — kdo dělá tržby.',
    inputSchema: schema({
      months: int('Počet posledních měsíců.', { minimum: 1, maximum: 36 }),
      currency: str('Měna výstupu, například CZK.'),
      limit: int('Kolik odběratelů vrátit.', { minimum: 1, maximum: 50 }),
    }),
    write: false,
    run: (c, a, tool) => c.get('/crm/top-clients', { months: a.months, currency: a.currency, limit: a.limit }, tool),
  },
  {
    name: 'aging_receivables',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Pohledávky podle stáří',
    description:
      'Rozpad neuhrazených pohledávek do pásem po splatnosti (do 30 / 30–60 / 60–90 / 90+ dní). '
      + 'Používej na otázky typu „jak staré jsou naše nedoplatky".',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/crm/aging-receivables', null, tool),
  },
  {
    name: 'cash_flow_forecast',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Výhled cash flow',
    description: 'Očekávané příjmy a výdaje podle splatností vystavených a přijatých dokladů.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/crm/cash-flow-forecast', null, tool),
  },
  {
    name: 'payment_punctuality',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Platební morálka odběratelů',
    description: 'Jak rychle kdo platí — průměrné zpoždění a podíl včasných úhrad.',
    inputSchema: schema({ months: int('Počet posledních měsíců.', { minimum: 1, maximum: 36 }) }),
    write: false,
    run: (c, a, tool) => c.get('/crm/payment-punctuality', { months: a.months }, tool),
  },
  {
    name: 'revenue_yearly',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Tržby po letech',
    description: 'Meziroční srovnání obratu, nákladů a zisku.',
    inputSchema: schema({ currency: str('Měna výstupu, například CZK.') }),
    write: false,
    run: (c, a, tool) => c.get('/crm/yearly', { currency: a.currency }, tool),
  },
  {
    name: 'revenue_breakdown',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Rozpad tržeb podle kategorií',
    description: 'Z čeho se skládá obrat — podle kategorií tržeb.',
    inputSchema: schema({
      months: int('Počet posledních měsíců.', { minimum: 1, maximum: 36 }),
      currency: str('Měna výstupu, například CZK.'),
    }),
    write: false,
    run: (c, a, tool) => c.get('/crm/revenue-breakdown', { months: a.months, currency: a.currency }, tool),
  },
  {
    name: 'expense_breakdown',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Rozpad nákladů podle kategorií',
    description: 'Za co utrácíme — náklady po kategoriích. Pro dotazy „kde nám utíkají peníze".',
    inputSchema: schema({
      months: int('Počet posledních měsíců.', { minimum: 1, maximum: 36 }),
      currency: str('Měna výstupu, například CZK.'),
    }),
    write: false,
    run: (c, a, tool) => c.get('/crm/expense-breakdown', { months: a.months, currency: a.currency }, tool),
  },
  {
    name: 'top_vendors',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Největší dodavatelé',
    description: 'Žebříček dodavatelů podle objemu nákupů za období.',
    inputSchema: schema({
      months: int('Počet posledních měsíců.', { minimum: 1, maximum: 36 }),
      currency: str('Měna výstupu, například CZK.'),
      limit: int('Kolik dodavatelů vrátit.', { minimum: 1, maximum: 50 }),
    }),
    write: false,
    run: (c, a, tool) => c.get('/crm/top-vendors', { months: a.months, currency: a.currency, limit: a.limit }, tool),
  },
  {
    name: 'aging_payables',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Závazky podle stáří',
    description: 'Neuhrazené přijaté faktury v pásmech po splatnosti — komu dlužíme my.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/crm/aging-payables', null, tool),
  },
  {
    name: 'dso_dpo',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Doba inkasa a doba splatnosti (DSO / DPO)',
    description:
      'DSO = za jak dlouho v průměru inkasujeme pohledávky, DPO = za jak dlouho platíme závazky. '
      + 'Vrací obojí najednou, protože se čtou spolu.',
    inputSchema: schema({ months: int('Počet posledních měsíců.', { minimum: 1, maximum: 36 }) }),
    write: false,
    run: async (c, a, tool) => ({
      dso: await c.get('/crm/dso', { months: a.months }, tool),
      dpo: await c.get('/crm/dpo', { months: a.months }, tool),
    }),
  },
  {
    name: 'client_concentration',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Koncentrace odběratelů a dodavatelů',
    description:
      'Jak moc obrat závisí na několika málo partnerech — riziko koncentrace na obou stranách.',
    inputSchema: schema({ months: int('Počet posledních měsíců.', { minimum: 1, maximum: 36 }), currency: str('Měna výstupu, například CZK.') }),
    write: false,
    run: async (c, a, tool) => ({
      clients: await c.get('/crm/concentration', { months: a.months, currency: a.currency }, tool),
      vendors: await c.get('/crm/vendor-concentration', { months: a.months, currency: a.currency }, tool),
    }),
  },
  {
    name: 'churn_risk',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Odběratelé s rizikem odchodu',
    description: 'Zákazníci, kteří přestali objednávat oproti svému zvyku.',
    inputSchema: schema({ days: int('Dní bez nového odběru.', { minimum: 7, maximum: 365 }), limit: int('Počet výsledků.', { minimum: 1, maximum: 100 }) }),
    write: false,
    run: (c, a, tool) => c.get('/crm/churn-risk', { days: a.days, limit: a.limit }, tool),
  },
  {
    name: 'late_payment_risk',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Riziko pozdní úhrady',
    description: 'Odhad, které vystavené faktury se pravděpodobně zaplatí pozdě.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/crm/late-risk', null, tool),
  },
  {
    name: 'reminder_effectiveness',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Účinnost upomínek',
    description: 'Kolik upomínek vede k úhradě a jak rychle — má smysl upomínat?',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/crm/reminder-effectiveness', null, tool),
  },
  {
    name: 'payment_time_histogram',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Rozložení doby úhrady',
    description: 'Histogram — za kolik dní od vystavení nám kdo platí.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/crm/payment-time-histogram', null, tool),
  },
  {
    name: 'action_items',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Na co si dát pozor',
    description:
      'Automaticky odvozené položky k řešení — nezaplacené doklady, blížící se termíny, '
      + 'nesrovnalosti. Dobrý nástroj na dotaz „co bych měl dneska řešit".',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/crm/action-items', null, tool),
  },
  {
    name: 'tax_calendar',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Daňový kalendář',
    description: 'Blížící se daňové termíny a povinnosti firmy.',
    inputSchema: schema({ max_days_ahead: int('Výhled v počtu dnů.', { minimum: 1, maximum: 365 }) }),
    write: false,
    run: (c, a, tool) => c.get('/crm/tax-calendar', { max_days_ahead: a.max_days_ahead }, tool),
  },
  {
    name: 'purchase_summary',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Souhrn nákupů',
    description: 'Přehled přijatých faktur — objem, závazky, stav úhrad.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/dashboard/purchase-summary', null, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Hledání
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'search',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Globální vyhledávání',
    description:
      'Prohledá najednou odběratele, vystavené faktury a přijaté faktury. '
      + 'Použij, když uživatel jmenuje doklad nebo firmu a nevíš, kde ji hledat. '
      + 'Dotaz musí mít alespoň 2 znaky.',
    inputSchema: schema({ query: str('Hledaný text — název firmy, číslo dokladu, IČO.') }, ['query']),
    write: false,
    run: (c, a, tool) => c.get('/search', { q: a.query }, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Přijaté faktury (závazky)
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_purchase_invoices',
    api: [
      ['GET', '/api/purchase-invoices'],
    ],
    title: 'Seznam přijatých faktur',
    description: 'Přijaté faktury (závazky) s filtry na stav, dodavatele a období.',
    inputSchema: schema({
      query: str('Fulltext — dodavatel, číslo dokladu, popis.'),
      status: str('Stav dokladu, více hodnot čárkou.'),
      vendor_id: int('Jen doklady tohoto dodavatele.'),
      date_from: date('Doklady od tohoto data (RRRR-MM-DD).'),
      date_to: date('Doklady do tohoto data (RRRR-MM-DD).'),
      unpaid_only: bool('Jen neuhrazené závazky.'),
      document_kind: str('Typ dokladu, více hodnot čárkou.'),
      project_id: int('ID zakázky.'),
      year: int('Rok podle DUZP, jinak vystavení.'),
      month: int('Měsíc.', { minimum: 1, maximum: 12 }),
      currency: str('Kód měny.'),
      overdue: bool('Jen závazky po splatnosti.'),
      unpaid_as_of: date('Historický stav neuhrazených závazků k datu.'),
      unmatched: bool('Jen doklady bez párování.'),
      needs_review: bool('Jen doklady s varováním vytěžení.'),
      paid_shortfall: bool('Jen doklady označené jako uhrazené s nedostatečnou úhradou.'),
      payment_ordered: bool('Předané (true) nebo nepředané (false) k úhradě.'),
      booked: bool('Zaúčtované (true) nebo nezaúčtované účtovatelné doklady (false).'),
      import_batch_id: str('ID importní dávky.'),
      group_by_month: bool('Seskupit po měsících. Výchozí ano.'),
      include_vat_breakdown: bool('Přidat rozpis DPH.'),
      include_posting_accounts: bool('Přidat předkontace účetních účtů.'),
      include_kh: bool('Přidat části kontrolního hlášení.'),
      include_dimensions: bool('Přidat dimenze dokladů; vyžaduje právo číst účetnictví.'),
      approval_status: str('Schvalování manažerem střediska.', { enum: ['none', 'pending', 'approved', 'rejected'] }),
      has_visual_document: bool('Doklady s PDF nebo obrázkem dokladu (true), nebo bez něj (false), např. k doplnění originálu.'),
      has_structured_source: bool('Doklady ze strukturovaného zdroje ISDOC nebo Pohoda XML (true), nebo bez něj (false).'),
      include_review: bool('Přidat důvod, proč doklad potřebuje kontrolu vytěžení.'),
      include_vat_classification: bool('Přidat členění plnění z evidence DPH a skutečné řádky přiznání.'),
      sort_key: str('Řazení podle sloupce.', { enum: [
        'number', 'vendor', 'vendor_number', 'kind', 'tax_date', 'due_date', 'amount', 'status', 'paid_at', 'booked_at',
        'received_at', 'expense_category', 'base', 'vat', 'remaining_amount', 'project', 'payment_method',
      ] }),
      sort_dir: str('Směr řazení, výchozí sestupně.', { enum: ['asc', 'desc'] }),
      ...PAGING,
    }),
    write: false,
    run: (c, a, tool) => c.get('/purchase-invoices', {
      q: a.query,
      page: a.page,
      per_page: a.per_page,
      sort_key: a.sort_key,
      sort_dir: a.sort_dir,
      filter: {
        status: a.status,
        vendor_id: a.vendor_id,
        document_kind: a.document_kind,
        project_id: a.project_id,
        year: a.year,
        month: a.month,
        currency: a.currency,
        overdue: a.overdue,
        unpaid_as_of: a.unpaid_as_of,
        unmatched: a.unmatched,
        needs_review: a.needs_review,
        paid_shortfall: a.paid_shortfall,
        payment_ordered: a.payment_ordered === undefined ? undefined : a.payment_ordered ? 1 : 0,
        booked: a.booked === undefined ? undefined : a.booked ? 1 : 0,
        import_batch_id: a.import_batch_id,
        group_by_month: a.group_by_month === undefined ? undefined : a.group_by_month ? 1 : 0,
        include_vat_breakdown: a.include_vat_breakdown === undefined ? undefined : a.include_vat_breakdown ? 1 : 0,
        include_posting_accounts: a.include_posting_accounts === undefined ? undefined : a.include_posting_accounts ? 1 : 0,
        include_kh: a.include_kh === undefined ? undefined : a.include_kh ? 1 : 0,
        date_from: a.date_from,
        date_to: a.date_to,
        unpaid_only: a.unpaid_only,
        include_dimensions: a.include_dimensions === undefined ? undefined : a.include_dimensions ? 1 : 0,
        approval_status: a.approval_status,
        has_visual_document: a.has_visual_document === undefined ? undefined : a.has_visual_document ? 1 : 0,
        has_structured_source: a.has_structured_source === undefined ? undefined : a.has_structured_source ? 1 : 0,
        include_review: a.include_review === undefined ? undefined : a.include_review ? 1 : 0,
        include_vat_classification: a.include_vat_classification === undefined ? undefined : a.include_vat_classification ? 1 : 0,
      },
    }, tool),
  },
  {
    name: 'get_purchase_invoice',
    api: [
      ['GET', '/api/purchase-invoices/{id}'],
    ],
    title: 'Detail přijaté faktury',
    description: 'Hlavička, položky, rozpis DPH a stav úhrady přijaté faktury.',
    inputSchema: schema({ id: int('ID přijaté faktury.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/purchase-invoices/${seg(a.id)}`, null, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Dokumenty — metadata, vytěžený text a vazby (nahrání a stažení souboru
  // je v `file-tools.mjs`)
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_documents',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Seznam dokumentů',
    description:
      'Dokumenty a podsložky ve vybrané složce DMS. Vrací metadata, ne bajty souboru. '
      + 'Pro hledání uvnitř vytěženého textu použij `search_documents`.',
    inputSchema: schema({
      folder_id: int('ID složky; bez zadání kořen.'),
      doc_type: str('Typ dokumentu.', { enum: ['pdf', 'docx', 'xlsx', 'xml', 'zfo', 'p7s', 'zip', 'image', 'other'] }),
      tag: str('Filtrovat podle tagu.'),
      scope: str('Firemní nebo osobní dokumenty.', { enum: ['company', 'user'] }),
      ...PAGING,
    }),
    write: false,
    run: (c, a, tool) => c.get('/documents', {
      folder_id: a.folder_id,
      doc_type: a.doc_type,
      tag: a.tag,
      scope: a.scope,
      page: a.page,
      per_page: a.per_page,
    }, tool),
  },
  {
    name: 'search_documents',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Hledat v dokumentech',
    description:
      'Fulltextově hledá v názvu, popisu i vytěženém textu dokumentů. '
      + 'Vrátí bezpečně scoped metadata; obsah vybraného výsledku načti přes `get_document`.',
    inputSchema: schema({ query: str('Hledaný text, alespoň 2 znaky.', { minLength: 2 }) }, ['query']),
    write: false,
    run: (c, a, tool) => c.get('/documents/search', { q: a.query }, tool),
  },
  {
    name: 'get_document',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Detail a text dokumentu',
    description:
      'Vrátí metadata, tagy, vazby a přílohy dokumentu. S `include_text: true` přidá '
      + 'bezpečně omezený úsek vytěženého textu; binární obsah souboru nevrací.',
    inputSchema: schema({
      id: int('ID dokumentu.'),
      include_text: bool('Připojit vytěžený text, pokud je dostupný.'),
      text_offset: int('Posun ve znacích pro pokračování dlouhého textu.', { minimum: 0 }),
      text_max_chars: int('Délka úseku 1 000–50 000 znaků, výchozí 20 000.', { minimum: 1000, maximum: 50000 }),
    }, ['id']),
    write: false,
    run: async (c, a, tool) => {
      const document = await c.get(`/documents/${seg(a.id)}`, null, tool);
      if (!a.include_text) return document;
      const extractedText = await c.get(`/documents/${seg(a.id)}/text`, {
        offset: a.text_offset,
        max_chars: a.text_max_chars,
      }, tool);
      return { document, extracted_text: extractedText };
    },
  },
  {
    name: 'list_entity_documents',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Dokumenty připojené k záznamu',
    description:
      'Vrátí dokumenty navázané na odběratele, fakturu, přijatou fakturu, zakázku, '
      + 'účetní zápis, bankovní transakci, pokladní doklad, ostatní pohledávku či závazek '
      + '(`other_item`) nebo úhradu faktury.',
    inputSchema: schema({
      entity_type: str('Typ záznamu.', { enum: DOCUMENT_ENTITY_TYPES }),
      entity_id: int('ID záznamu.'),
    }, ['entity_type', 'entity_id']),
    write: false,
    run: (c, a, tool) => c.get(`/documents/by-entity/${seg(a.entity_type)}/${seg(a.entity_id)}`, null, tool),
  },
  {
    name: 'update_document',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Upravit metadata dokumentu',
    description:
      'Změní jen zadaný název, popis, kompletní sadu tagů (list_document_tags) nebo složku dokumentu '
      + '(`folder_id` z list_document_folders, 0 = přesun do kořene). '
      + 'Samotný soubor ani jeho vytěžený text nemění.',
    inputSchema: schema({
      id: int('ID dokumentu.'),
      title: str('Název dokumentu.'),
      description: str('Popis dokumentu; prázdný text popis odstraní.'),
      tags: { type: 'array', items: { type: 'string' }, description: 'Kompletní sada tagů.' },
      folder_id: int('Cílová složka; 0 = kořen bez složky.', { minimum: 0 }),
    }, ['id']),
    write: true,
    run: async (c, a, tool) => {
      const fields = changed(a, ['title', 'description', 'tags']);
      if (Object.keys(fields).length === 0 && a.folder_id === undefined) {
        throw new Error('Zadej aspoň jedno z title, description, tags a folder_id.');
      }
      const result = Object.keys(fields).length > 0 ? await c.patch(`/documents/${seg(a.id)}`, fields, tool) : null;
      if (a.folder_id === undefined) return result;
      const moved = await c.post(`/documents/${seg(a.id)}/move`, { folder_id: a.folder_id === 0 ? null : a.folder_id }, tool);
      return result === null ? moved : { ...result, moved };
    },
  },
  {
    name: 'link_document',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Připojit dokument k záznamu',
    description:
      'Přidá vazbu existujícího dokumentu na záznam stejné firmy, např. smlouvu k ostatní '
      + 'pohledávce či závazku (`other_item`). Nevytváří ani nepřepisuje soubor.',
    inputSchema: schema({
      id: int('ID dokumentu.'),
      entity_type: str('Typ záznamu.', { enum: DOCUMENT_ENTITY_TYPES }),
      entity_id: int('ID záznamu.'),
    }, ['id', 'entity_type', 'entity_id']),
    write: true,
    run: (c, a, tool) => c.post(`/documents/${seg(a.id)}/links`, {
      entity_type: a.entity_type,
      entity_id: a.entity_id,
    }, tool),
  },
  {
    name: 'unlink_document',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Odpojit dokument od záznamu',
    description:
      'Odstraní jen vazbu dokumentu na záznam; dokument ani cílový záznam nemaže. '
      + 'Bez `confirm: true` vypíše aktuální dokument k potvrzení.',
    inputSchema: schema({
      id: int('ID dokumentu.'),
      entity_type: str('Typ záznamu.', { enum: DOCUMENT_ENTITY_TYPES }),
      entity_id: int('ID záznamu.'),
      confirm: CONFIRM,
    }, ['id', 'entity_type', 'entity_id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const document = await confirmed(c, a, tool, {
        path: `/documents/${seg(a.id)}`,
        action: 'Odpojit se má dokument',
        label: (row) => `${nameOf(row, a.id)} od ${a.entity_type} #${a.entity_id}`,
      });
      return {
        unlinked: document,
        result: await c.del(`/documents/${seg(a.id)}/links`, tool, {
          entity_type: a.entity_type,
          entity_id: a.entity_id,
        }),
      };
    },
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Kniha jízd — evidence je zapisovatelná, daňové souhrny zůstávají jen čtecí
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_logbook_cars',
    api: [
      ['GET', '/api/logbook/cars'],
      ['GET', '/api/logbook/cars/{id}'],
    ],
    title: 'Vozidla knihy jízd',
    description: 'Seznam vozidel; s `id` vrátí detail jednoho vozidla.',
    inputSchema: schema({
      id: int('ID vozidla; bez ID seznam.'),
      include_archived: bool('Zahrnout archivovaná vozidla.'),
    }),
    write: false,
    run: (c, a, tool) => a.id
      ? c.get(`/logbook/cars/${seg(a.id)}`, null, tool)
      : c.get('/logbook/cars', { include_archived: a.include_archived ? 1 : undefined }, tool),
  },
  {
    name: 'save_logbook_car',
    api: [
      ['GET', '/api/logbook/cars/{id}'],
      ['POST', '/api/logbook/cars'],
      ['PUT', '/api/logbook/cars/{id}'],
    ],
    title: 'Založit nebo upravit vozidlo',
    description:
      'Bez `id` založí vozidlo a vyžaduje registrační značku. S `id` načte současný '
      + 'stav a změní jen zadaná pole.',
    inputSchema: schema(LOGBOOK_CAR_INPUT),
    write: true,
    run: async (c, a, tool) => {
      if (!a.id) {
        if (!String(a.registration ?? '').trim()) throw new Error('Pro nové vozidlo chybí registration.');
        return c.post('/logbook/cars', changed(a, LOGBOOK_CAR_FIELDS), tool);
      }
      const current = await c.get(`/logbook/cars/${seg(a.id)}`, null, tool);
      return c.put(`/logbook/cars/${seg(a.id)}`, merged(current, a, LOGBOOK_CAR_FIELDS), tool);
    },
  },
  {
    name: 'delete_logbook_car',
    api: [
      ['GET', '/api/logbook/cars/{id}'],
      ['DELETE', '/api/logbook/cars/{id}'],
    ],
    title: 'Smazat nepoužité vozidlo',
    description:
      'Smaže jen vozidlo bez jízd a tankování; používané vozidlo je nutné archivovat '
      + 'přes `save_logbook_car`. Bez `confirm: true` nic nesmaže.',
    inputSchema: schema({ id: int('ID vozidla.'), confirm: CONFIRM }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const car = await confirmed(c, a, tool, {
        path: `/logbook/cars/${seg(a.id)}`,
        action: 'Smazat se má vozidlo',
        label: (row) => row?.registration ?? nameOf(row, a.id),
      });
      return { deleted: car, result: await c.del(`/logbook/cars/${seg(a.id)}`, tool) };
    },
  },
  {
    name: 'list_logbook_trip_categories',
    api: [
      ['GET', '/api/logbook/trip-categories'],
    ],
    title: 'Kategorie cest',
    description:
      'Kategorie určují mimo jiné soukromou nebo služební povahu cesty. '
      + 'Před založením jízdy vždy nech uživatele vybrat kategorii; nikdy ji neodhaduj.',
    inputSchema: schema({ include_archived: bool('Zahrnout archivované kategorie.') }),
    write: false,
    run: (c, a, tool) => c.get('/logbook/trip-categories', {
      include_archived: a.include_archived ? 1 : undefined,
    }, tool),
  },
  {
    name: 'list_logbook_trips',
    api: [
      ['GET', '/api/logbook/trips'],
      ['GET', '/api/logbook/trips/{id}'],
    ],
    title: 'Jízdy',
    description: 'Seznam jízd s filtry; s `id` vrátí detail jedné jízdy.',
    inputSchema: schema({
      id: int('ID jízdy; bez ID seznam.'),
      car_id: int('Jen vybrané vozidlo.'),
      category_id: int('Jen vybraná kategorie.'),
      year: int('Rok.'),
      month: int('Měsíc 1–12.', { minimum: 1, maximum: 12 }),
      date_from: date('Jízdy od data.'),
      date_to: date('Jízdy do data.'),
      query: str('Fulltext účelu a míst.'),
      ...PAGING,
    }),
    write: false,
    run: (c, a, tool) => a.id
      ? c.get(`/logbook/trips/${seg(a.id)}`, null, tool)
      : c.get('/logbook/trips', {
        car_id: a.car_id,
        category_id: a.category_id,
        year: a.year,
        month: a.month,
        date_from: a.date_from,
        date_to: a.date_to,
        q: a.query,
        page: a.page,
        per_page: a.per_page,
      }, tool),
  },
  {
    name: 'save_logbook_trip',
    api: [
      ['GET', '/api/logbook/trips/{id}'],
      ['POST', '/api/logbook/trips'],
      ['PUT', '/api/logbook/trips/{id}'],
    ],
    title: 'Přidat nebo upravit jízdu',
    description:
      'Bez `id` založí jízdu a vyžaduje vozidlo, datum a výslovně vybranou kategorii. '
      + 'Soukromou/služební povahu cesty nikdy neodhaduj. S `id` změní jen zadaná pole.',
    inputSchema: schema(LOGBOOK_TRIP_INPUT),
    write: true,
    run: async (c, a, tool) => {
      if (!a.id) {
        const missing = ['car_id', 'trip_date', 'category_id'].filter(
          (key) => a[key] === undefined || a[key] === '',
        );
        if (missing.length > 0) throw new Error(`Pro novou jízdu chybí: ${missing.join(', ')}.`);
        if (a.distance_km === undefined && (a.odometer_start === undefined || a.odometer_end === undefined)) {
          throw new Error('Zadej distance_km, nebo oba stavy tachometru.');
        }
        return c.post('/logbook/trips', changed(a, LOGBOOK_TRIP_FIELDS), tool);
      }
      const current = await c.get(`/logbook/trips/${seg(a.id)}`, null, tool);
      return c.put(`/logbook/trips/${seg(a.id)}`, merged(current, a, LOGBOOK_TRIP_FIELDS), tool);
    },
  },
  {
    name: 'delete_logbook_trip',
    api: [
      ['GET', '/api/logbook/trips/{id}'],
      ['DELETE', '/api/logbook/trips/{id}'],
    ],
    title: 'Smazat jízdu',
    description: 'Nevratně smaže jízdu. Bez `confirm: true` ji pouze načte k potvrzení.',
    inputSchema: schema({ id: int('ID jízdy.'), confirm: CONFIRM }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const trip = await confirmed(c, a, tool, {
        path: `/logbook/trips/${seg(a.id)}`,
        action: 'Smazat se má jízda',
        label: (row) => `${row?.trip_date ?? '?'}: ${row?.origin ?? '?'} → ${row?.destination ?? '?'}`,
      });
      return { deleted: trip, result: await c.del(`/logbook/trips/${seg(a.id)}`, tool) };
    },
  },
  {
    name: 'list_logbook_fuelings',
    api: [
      ['GET', '/api/logbook/fuelings'],
      ['GET', '/api/logbook/fuelings/{id}'],
    ],
    title: 'Tankování',
    description: 'Seznam tankování s filtry; s `id` vrátí detail jednoho záznamu.',
    inputSchema: schema({
      id: int('ID tankování; bez ID seznam.'),
      car_id: int('Jen vybrané vozidlo.'),
      vendor_id: int('Jen vybraný dodavatel.'),
      unassigned: bool('Jen tankování bez přiřazeného vozidla.'),
      source: str('Zdroj záznamu.', { enum: ['manual', 'invoice', 'axigon', 'axigon_ai', 'import'] }),
      year: int('Rok.'),
      month: int('Měsíc 1–12.', { minimum: 1, maximum: 12 }),
      date_from: date('Tankování od data.'),
      date_to: date('Tankování do data.'),
      ...PAGING,
    }),
    write: false,
    run: (c, a, tool) => a.id
      ? c.get(`/logbook/fuelings/${seg(a.id)}`, null, tool)
      : c.get('/logbook/fuelings', {
        car_id: a.car_id,
        vendor_id: a.vendor_id,
        unassigned: a.unassigned ? 1 : undefined,
        source: a.source,
        year: a.year,
        month: a.month,
        date_from: a.date_from,
        date_to: a.date_to,
        page: a.page,
        per_page: a.per_page,
      }, tool),
  },
  {
    name: 'save_logbook_fueling',
    api: [
      ['GET', '/api/logbook/fuelings/{id}'],
      ['POST', '/api/logbook/fuelings'],
      ['PUT', '/api/logbook/fuelings/{id}'],
    ],
    title: 'Přidat nebo upravit tankování',
    description:
      'Bez `id` založí ruční tankování a vyžaduje datum a celkovou částku. '
      + 'S `id` načte současný záznam a změní jen zadaná pole.',
    inputSchema: schema(LOGBOOK_FUELING_INPUT),
    write: true,
    run: async (c, a, tool) => {
      if (!a.id) {
        const missing = ['fueled_date', 'amount_with_vat'].filter(
          (key) => a[key] === undefined || a[key] === '',
        );
        if (missing.length > 0) throw new Error(`Pro nové tankování chybí: ${missing.join(', ')}.`);
        return c.post('/logbook/fuelings', changed(a, LOGBOOK_FUELING_FIELDS), tool);
      }
      const current = await c.get(`/logbook/fuelings/${seg(a.id)}`, null, tool);
      return c.put(`/logbook/fuelings/${seg(a.id)}`, merged(current, a, LOGBOOK_FUELING_FIELDS), tool);
    },
  },
  {
    name: 'delete_logbook_fueling',
    api: [
      ['GET', '/api/logbook/fuelings/{id}'],
      ['DELETE', '/api/logbook/fuelings/{id}'],
    ],
    title: 'Smazat tankování',
    description: 'Nevratně smaže záznam tankování. Bez `confirm: true` ho pouze načte k potvrzení.',
    inputSchema: schema({ id: int('ID tankování.'), confirm: CONFIRM }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const fueling = await confirmed(c, a, tool, {
        path: `/logbook/fuelings/${seg(a.id)}`,
        action: 'Smazat se má tankování',
        label: (row) => `${row?.fueled_date ?? '?'}: ${row?.amount_with_vat ?? '?'} ${row?.currency ?? ''}`,
      });
      return { deleted: fueling, result: await c.del(`/logbook/fuelings/${seg(a.id)}`, tool) };
    },
  },
  {
    name: 'logbook_summary',
    api: [
      ['GET', '/api/logbook/summary'],
    ],
    title: 'Souhrn knihy jízd',
    description:
      'Roční souhrn kilometrů, služebních a soukromých jízd, tankování, spotřeby '
      + 'a návaznosti tachometru. Jde o daňově citlivý přehled pouze ke čtení.',
    inputSchema: schema({ year: int('Rok; bez zadání aktuální.') }),
    write: false,
    run: (c, a, tool) => c.get('/logbook/summary', { year: a.year }, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Daně — VÝHRADNĚ KE ČTENÍ (server zápis odmítne, viz hlavička souboru)
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'vat_return_preview',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Odhad DPH za období',
    description:
      'Náhled přiznání k DPH za zvolené období — jednotlivé řádky i výsledná daňová '
      + 'povinnost či nadměrný odpočet. Tohle je správný nástroj na dotazy typu '
      + '„kolik letos v červenci zaplatíme na DPH" nebo „jak vychází DPH za tenhle kvartál".\n\n'
      + 'U čtvrtletního plátce zadej `period: "quarterly"` a jako `month` libovolný '
      + 'měsíc daného kvartálu. Bez `period` se použije nastavení firmy.\n\n'
      + 'Jde o NÁHLED z aktuálních dat, ne o podané přiznání — podání se dělá v aplikaci.',
    inputSchema: schema({
      year: int('Rok, např. 2026.', { minimum: 2020, maximum: 2050 }),
      month: int('Měsíc 1–12. U čtvrtletního plátce stačí libovolný měsíc kvartálu.', { minimum: 1, maximum: 12 }),
      period: str('Zdaňovací období.', { enum: ['monthly', 'quarterly'] }),
    }),
    write: false,
    run: (c, a, tool) => c.get('/reports/dphdp3/preview', {
      year: a.year, month: a.month, period: a.period,
    }, tool),
  },
  {
    name: 'vat_trend',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Vývoj DPH po měsících',
    description: 'Časová řada daňové povinnosti a odpočtů — kolik DPH odvádíme v čase.',
    inputSchema: schema({
      months: int('Kolik měsíců zpět (1–36, výchozí 12).', { minimum: 1, maximum: 36 }),
    }),
    write: false,
    run: (c, a, tool) => c.get('/reports/dphdp3/trend', { months: a.months }, tool),
  },
  {
    name: 'vat_drafts_prediction',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Dopad konceptů na DPH',
    description:
      'O kolik se změní DPH, až se vystaví doklady, které jsou zatím v konceptu. '
      + 'Pro dotaz „kolik nám ještě přibude do přiznání".',
    inputSchema: schema({
      year: int('Rok.', { minimum: 2020, maximum: 2050 }),
      month: int('Měsíc 1–12.', { minimum: 1, maximum: 12 }),
    }),
    write: false,
    run: (c, a, tool) => c.get('/reports/dphdp3/drafts-prediction', { year: a.year, month: a.month }, tool),
  },
  {
    name: 'vat_control_statement_preview',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Náhled kontrolního hlášení',
    description: 'Kontrolní hlášení za období po sekcích (A1–A5, B1–B3) — náhled, ne podání.',
    inputSchema: schema({
      year: int('Rok.', { minimum: 2020, maximum: 2050 }),
      month: int('Měsíc 1–12.', { minimum: 1, maximum: 12 }),
      period: str('Zdaňovací období.', { enum: ['monthly', 'quarterly'] }),
    }),
    write: false,
    run: (c, a, tool) => c.get('/reports/dphkh1/preview', {
      year: a.year, month: a.month, period: a.period,
    }, tool),
  },
  {
    name: 'vat_ledger',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Záznamní evidence DPH',
    description:
      'Doklady, ze kterých se DPH za období skládá — na dohledání, proč vychází taková částka. '
      + 'S parametrem kh_section vrátí soupis dokladů oddílu kontrolního hlášení (zařazení stejnou logikou jako KH) se součty. '
      + 'S dimension_value_id jen díl dokladů připadající na hodnotu dimenze (položka, jinak hlavička, rozpad podílem; '
      + 'bez oprav § 43/46/74b/79) — doklady k řádku sestavy vat_by_dimension.',
    inputSchema: schema({
      year: int('Rok.', { minimum: 2020, maximum: 2050 }),
      month: int('Měsíc 1–12.', { minimum: 1, maximum: 12 }),
      period: str('Zdaňovací období.', { enum: ['monthly', 'quarterly'] }),
      kh_section: str('Oddíl kontrolního hlášení; none = doklady mimo KH, all = všechny oddíly.', {
        enum: ['all', 'A.1', 'A.2', 'A.4', 'A.5', 'B.1', 'B.2', 'B.3', 'none'],
      }),
      ...DIMENSION_FILTER,
    }),
    write: false,
    run: (c, a, tool) => (a.kh_section
      ? c.get('/reports/kh-evidence/preview', {
        year: a.year, month: a.month, period: a.period ?? 'monthly', section: a.kh_section, ...dimensionQuery(a),
      }, tool)
      : c.get('/reports/dph-book/preview', {
        year: a.year, month: a.month, period: a.period, ...dimensionQuery(a),
      }, tool)),
  },
  {
    name: 'vat_summary_report_preview',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Náhled souhrnného hlášení',
    description: 'Souhrnné hlášení k plnění do EU za období — náhled, ne podání.',
    inputSchema: schema({
      year: int('Rok.', { minimum: 2020, maximum: 2050 }),
      month: int('Měsíc 1–12.', { minimum: 1, maximum: 12 }),
      period: str('Zdaňovací období.', { enum: ['monthly', 'quarterly'] }),
    }),
    write: false,
    run: (c, a, tool) => c.get('/reports/dphshv/preview', {
      year: a.year, month: a.month, period: a.period,
    }, tool),
  },
  {
    name: 'income_tax_analysis',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Odhad daně z příjmů',
    description:
      'Rozbor základu daně a odhad daňové povinnosti za rok, včetně záloh. '
      + 'Pro dotazy „kolik letos zaplatíme na dani z příjmů".',
    inputSchema: schema({
      year: int('Rok, výchozí aktuální.', { minimum: 2020, maximum: 2050 }),
    }),
    write: false,
    run: (c, a, tool) => c.get('/tax/analysis', { year: a.year }, tool),
  },
  {
    name: 'list_tax_submissions',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Historie daňových podání',
    description: 'Odeslaná i připravená podání (DPH, KH, SH) s jejich stavem.',
    inputSchema: schema({
      ...WINDOW,
      status: str('Stav podání, jinak všechny.'),
      form_code: str('Kód výkazu, například dphdp3.'),
    }),
    write: false,
    run: (c, a, tool) => c.get('/reports/submissions', { limit: a.limit, offset: a.offset, status: a.status, form_code: a.form_code }, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Účetnictví — VÝHRADNĚ KE ČTENÍ (server zápis odmítne, viz hlavička souboru)
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_accounting_periods',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Účetní období',
    description:
      'Seznam účetních období s jejich ID a stavem (otevřené / uzavřené). '
      + 'Většina účetních sestav potřebuje `period_id` — začni tímhle nástrojem.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/accounting/periods', null, tool),
  },
  {
    name: 'trial_balance',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Obratová předvaha',
    description:
      'Obratovka za období — počáteční stavy, obraty MD/D a konečné zůstatky po účtech. '
      + 'Základní pohled na to, co se v účetnictví za období stalo.',
    inputSchema: schema({
      period_id: int('ID účetního období — viz `list_accounting_periods`.'),
      analytics: bool('Rozpad na analytické účty (jinak jen syntetika).'),
      after_closing: bool('Stav po uzávěrkových operacích.'),
      from: date('Začátek rozsahu uvnitř účetního období.'),
      to: date('Konec rozsahu uvnitř účetního období.'),
      ...DIMENSION_FILTER,
    }, ['period_id']),
    write: false,
    run: (c, a, tool) => c.get('/accounting/reports/trial-balance', {
      period_id: a.period_id,
      analytics: a.analytics ? 1 : undefined,
      after_closing: a.after_closing ? 1 : undefined,
      from: a.from,
      to: a.to,
      ...dimensionQuery(a),
    }, tool),
  },
  {
    name: 'balance_sheet',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Rozvaha',
    description: 'Aktiva a pasiva k datu — majetek firmy a jak je financovaný.',
    inputSchema: schema({
      period_id: int('ID účetního období.'),
      as_of: date('Stav k datu (RRRR-MM-DD). Bez zadání dřívější z dneška a konce období.'),
      scope: str('Rozsah výkazu.', { enum: ['auto', 'full', 'small', 'micro'] }),
      ...DIMENSION_FILTER,
    }, ['period_id']),
    write: false,
    run: (c, a, tool) => c.get('/accounting/reports/balance-sheet', {
      period_id: a.period_id, as_of: a.as_of, scope: a.scope, ...dimensionQuery(a),
    }, tool),
  },
  {
    name: 'income_statement',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Výsledovka',
    description: 'Výkaz zisku a ztráty — výnosy, náklady a hospodářský výsledek za období.',
    inputSchema: schema({
      period_id: int('ID účetního období.'),
      as_of: date('Stav k datu (RRRR-MM-DD). Bez zadání dřívější z dneška a konce období.'),
      scope: str('Rozsah výkazu.', { enum: ['auto', 'full', 'small', 'micro'] }),
      ...DIMENSION_FILTER,
    }, ['period_id']),
    write: false,
    run: (c, a, tool) => c.get('/accounting/reports/income-statement', {
      period_id: a.period_id, as_of: a.as_of, scope: a.scope, ...dimensionQuery(a),
    }, tool),
  },
  {
    name: 'general_ledger',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Hlavní kniha',
    description: 'Zápisy po účtech za období — pro dohledání, z čeho se zůstatek účtu skládá.',
    inputSchema: schema({
      period_id: int('ID účetního období.'),
      analytics: bool('Rozpad na analytické účty.'),
      client: str('Filtr na odběratele.'),
      vendor: str('Filtr na dodavatele.'),
      item: str('Filtr na text položky.'),
      from: date('Začátek rozsahu uvnitř účetního období.'),
      to: date('Konec rozsahu uvnitř účetního období.'),
      after_closing: bool('Stav po uzávěrkových operacích.'),
      account_from: str('Účet od, včetně; stačí začátek kódu (5, 501).'),
      account_to: str('Účet do, včetně analytik (5 až 5 = celá třída 5).'),
      ...DIMENSION_FILTER,
    }, ['period_id']),
    write: false,
    run: (c, a, tool) => c.get('/accounting/reports/general-ledger', {
      period_id: a.period_id,
      analytics: a.analytics ? 1 : undefined,
      client: a.client,
      vendor: a.vendor,
      item: a.item,
      from: a.from,
      to: a.to,
      after_closing: a.after_closing ? 1 : undefined,
      account_from: a.account_from,
      account_to: a.account_to,
      ...dimensionQuery(a),
    }, tool),
  },
  {
    name: 'account_statement',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Výpis z účtu',
    description:
      'Všechny pohyby na jednom účtu účtové osnovy za období. U každého pohybu je `counter_accounts` (protiúčet); '
      + 'řádek jednoduchého zápisu nese jediný protiúčet (`counter_account_id`) a číslo dvojice (`pair_no`). '
      + 'Starší složený zápis 1 : N je rozložený na pohyby po dílech (`pair_piece` = pořadí dílu), zápis M : N zůstává v původním tvaru. '
      + '`pair_status` řádku je `paired` (nese `pair_no`), `derived` (rozložený za běhu) nebo `composite_mn`; u firmy s jednoduchým zápisem '
      + 'je odpověď označená `layout: "pairs"`. '
      + 'Podle protiúčtu jde filtrovat a součty protiúčtů přicházejí s první stránkou (`counter_totals`). '
      + '`group_by_dimension_type` přidá `dimension_breakdown` s počátečním a konečným stavem, obraty a kontrolním součtem.',
    inputSchema: schema({
      account_id: int('ID účtu — viz `chart_of_accounts`.'),
      from: date('Počátek rozsahu.'),
      to: date('Konec rozsahu.'),
      after_closing: bool('Stav po uzávěrkových operacích.'),
      counter_account_id: int('Jen řádky s tímto protiúčtem nebo jeho analytikou; zůstatek zůstává za celý účet. Nejde kombinovat s filtry dodavatele, odběratele, položky a dimenze.'),
      client: str('Filtr na odběratele; zúží řádky i počáteční stav.'),
      vendor: str('Filtr na dodavatele; zúží řádky i počáteční stav.'),
      item: str('Filtr na text položky; zúží řádky i počáteční stav.'),
      opening_date: date('Den, jehož otevírací zápis patří do počátečního stavu (začátek rozsahu hlavní knihy).'),
      include_analytics: bool('false = jen účet sám, bez analytik.'),
      group_by_dimension_type: int('ID typu dimenze pro rozpad výpisu, viz list_dimensions.', { minimum: 1 }),
      ...DIMENSION_FILTER,
      ...PAGING,
    }, ['account_id', 'from', 'to']),
    write: false,
    run: (c, a, tool) => c.get(`/accounting/reports/account-statement/${seg(a.account_id)}`, {
      from: a.from, to: a.to, page: a.page, per_page: a.per_page,
      after_closing: a.after_closing ? 1 : undefined,
      counter_account_id: a.counter_account_id,
      client: a.client,
      vendor: a.vendor,
      item: a.item,
      opening_date: a.opening_date,
      include_analytics: a.include_analytics === false ? 0 : undefined,
      group_by_dimension_type: a.group_by_dimension_type,
      ...dimensionQuery(a),
    }, tool),
  },
  {
    name: 'saldo',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Saldo (nespárované pohledávky a závazky)',
    description:
      'Saldokonto — nevyrovnané zůstatky vůči odběratelům a dodavatelům podle účetnictví. '
      + 'Doplňuje `aging_receivables`, které počítá z dokladů.',
    inputSchema: schema({
      period_id: int('ID účetního období.'),
      as_of: date('Stav k datu (RRRR-MM-DD).'),
      account: str('Omezení na účet, jinak všechny saldokontní účty.'),
      partner_id: int('Jen tento obchodní partner.'),
    }, ['period_id']),
    write: false,
    run: (c, a, tool) => c.get('/accounting/reports/saldo', {
      period_id: a.period_id, as_of: a.as_of, account: a.account, partner_id: a.partner_id,
    }, tool),
  },
  {
    name: 'chart_of_accounts',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Účtová osnova',
    description: 'Účty firmy s jejich ID a názvy — potřeba pro `account_statement` a `update_analytic_account`. '
      + 'Chybí-li analytika, založ ji nástrojem `create_analytic_account`.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/accounting/accounts', null, tool),
  },
  {
    name: 'create_analytic_account',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Založit analytický účet',
    description:
      'Založí analytický účet v účtové osnově pod existujícím syntetickým účtem, např. 378.800 Zápůjčka '
      + 'nebo 378.810 Úroky pod 378. Typ účtu a stranu zdědí po syntetice. Číslo zapiš s tečkou; bez tečky '
      + 'ji server doplní (378800 → 378.800). Číslo účtu se později změnit nedá, jen název, a založení samo '
      + 'nic nezaúčtuje. Syntetický účet ani jiné změny osnovy přes API nejdou. Funguje jen u firmy '
      + 's podvojným účetnictvím.',
    inputSchema: schema({
      account_code: str('Číslo analytiky, např. 378.800.', { pattern: '^[0-9A-Za-z.]{3,10}$' }),
      name: str('Název účtu, např. „Zápůjčka společníka".', { minLength: 1, maxLength: 190 }),
      parent_code: str('Syntetický účet, pod který analytika patří (např. 378). Bez zadání se vezme část '
        + 'čísla před tečkou.', { pattern: '^[0-9A-Za-z.]{1,10}$' }),
    }, ['account_code', 'name']),
    write: true,
    run: async (c, a, tool) => {
      if (!ACCOUNT_CODE_RE.test(String(a.account_code ?? ''))) {
        throw new Error('NEPROVEDENO: číslo účtu musí mít 3 až 10 znaků (číslice, písmena, tečka).');
      }
      if (!String(a.name ?? '').trim()) throw new Error('NEPROVEDENO: zadej název účtu.');
      return c.post('/accounting/accounts', {
        parent_code: analyticParentCode(a),
        account_code: a.account_code,
        name: a.name,
      }, tool);
    },
  },
  {
    name: 'update_analytic_account',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Přejmenovat nebo deaktivovat analytický účet',
    description:
      'Změní název analytického účtu nebo ho deaktivuje (is_active=false) či znovu aktivuje. Číslo účtu se '
      + 'nemění. Syntetické účty server přes API odmítne. Deaktivovaný účet zůstává v historii, jen ho nejde '
      + 'použít v nových zápisech. Nic se nezaúčtuje.',
    inputSchema: schema({
      id: int('ID účtu — viz `chart_of_accounts`.', { minimum: 1 }),
      name: str('Nový název.', { minLength: 1, maxLength: 190 }),
      is_active: bool('false = deaktivovat, true = znovu aktivovat.'),
    }, ['id']),
    write: true,
    run: async (c, a, tool) => {
      const body = changed(a, ['name', 'is_active']);
      if (Object.keys(body).length === 0) {
        throw new Error('NEPROVEDENO: není co měnit; zadej `name` nebo `is_active`.');
      }
      return c.patch(`/accounting/accounts/${seg(a.id)}`, body, tool);
    },
  },
  {
    name: 'list_journal_entries',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Účetní deník',
    description:
      'Účetní zápisy s filtry na období, datum, zdrojový doklad a text. '
      + 'Pro dotazy „jak se zaúčtovala tahle faktura" použij `source_type` + `source_id`. '
      + 'U firmy s jednoduchým zápisem nese každý zápis `pair_status` (`composite_mn` = M : N k ruční úpravě, `ineligible` = převod nepřipadá v úvahu, jinak null) '
      + 'a filtr `pair_status` vybere jen takové zápisy. Dvojice (`pairs`) jsou v detailu zápisu (`get_journal_entry`).',
    inputSchema: schema({
      query: str('Fulltext přes popis zápisu.'),
      period_id: int('ID účetního období.'),
      date_from: date('Zápisy od data (RRRR-MM-DD).'),
      date_to: date('Zápisy do data (RRRR-MM-DD).'),
      document_no: str('Číslo účetního dokladu.'),
      source_type: str('Typ zdrojového dokladu.', { examples: ['invoice', 'purchase_invoice'] }),
      source_id: int('ID zdrojového dokladu.'),
      entry_id: int('ID konkrétního účetního zápisu.'),
      automation: str('Původ zaúčtování.', { enum: ['auto', 'approved', 'manual'] }),
      reversal: str('Stav storna.', { enum: ['reversed', 'reversal', 'any', 'none'] }),
      integrity: str('Jen zjištěné rozdíly částek dokladu a deníku.', { enum: ['amount_mismatch'] }),
      pair_status: str('Jednoduchý zápis: jen zápisy bez dvojic s daným posouzením.', { enum: ['composite_mn', 'ineligible'] }),
      account_from: str('Účet od, včetně; stačí začátek kódu (5, 501).'),
      account_to: str('Účet do, včetně analytik (5 až 5 = celá třída 5).'),
      amount_from: num('Částka od, včetně.'),
      amount_to: num('Částka do, včetně.'),
      ...DIMENSION_FILTER,
      posted: bool('Jen zaúčtované (true) nebo jen nezaúčtované (false).'),
      include_dimensions: bool('Přidat dimenze účetních zápisů.'),
      ...PAGING,
    }),
    write: false,
    run: (c, a, tool) => c.get('/accounting/journal', {
      q: a.query,
      period_id: a.period_id,
      date_from: a.date_from,
      date_to: a.date_to,
      document_no: a.document_no,
      source_type: a.source_type,
      source_id: a.source_id,
      entry_id: a.entry_id,
      automation: a.automation,
      reversal: a.reversal,
      integrity: a.integrity,
      pair_status: a.pair_status,
      account_from: a.account_from,
      account_to: a.account_to,
      amount_from: a.amount_from,
      amount_to: a.amount_to,
      ...dimensionQuery(a),
      posted: a.posted === undefined ? undefined : String(a.posted),
      include_dimensions: a.include_dimensions === undefined ? undefined : a.include_dimensions ? 1 : 0,
      page: a.page,
      per_page: a.per_page,
    }, tool),
  },
  {
    name: 'get_journal_entry',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Detail účetního zápisu',
    description:
      'Řádky zápisu (MD / D), účty, částky a vazba na zdrojový doklad. U firmy s jednoduchým zápisem také `pairs` '
      + '(dvojice: číslo, účet MD a Dal s názvy, částka, text, případný opravný zápis `reversed_by_entry_id`), `pair_no` / `line_text` na řádcích '
      + 'a `entry_form` (forma zápisu k datu zápisu). '
      + 'Zápis bez dvojic nese případně `pair_status` = `{status, reason}` (`composite_mn` = M : N k ruční úpravě, `ineligible` = převod nepřipadá v úvahu). '
      + 'Formu zápisu firmy vrací `journal_entry_form`.',
    inputSchema: schema({ id: int('ID účetního zápisu.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/accounting/journal/${seg(a.id)}`, null, tool),
  },
  {
    name: 'journal_entry_form',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Forma účetního zápisu firmy',
    description:
      'Forma účetního zápisu firmy (`composite` = složený, `single` = jednoduchý po dvojicích účet MD / účet Dal) '
      + 'k dnešnímu dni a historie změn s datem účinnosti. Firma bez historie účtuje složeným zápisem. Jen čtení, '
      + 'změna formy se dělá v aplikaci.',
    inputSchema: schema({}),
    write: false,
    run: (c, a, tool) => c.get('/accounting/entry-form', null, tool),
  },
  {
    name: 'cash_journal',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Peněžní deník (daňová evidence)',
    description:
      'Peněžní deník OSVČ v daňové evidenci — příjmy a výdaje na hotovostní bázi. '
      + 'Dává smysl jen u firem, které vedou daňovou evidenci, ne účetnictví.',
    inputSchema: schema({
      year: int('Rok.', { minimum: 2020, maximum: 2050 }),
      from: date('Od data (RRRR-MM-DD).'),
      to: date('Do data (RRRR-MM-DD).'),
    }),
    write: false,
    run: (c, a, tool) => c.get('/tax-evidence/cash-journal', {
      year: a.year, from: a.from, to: a.to,
    }, tool),
  },
  {
    name: 'get_vat_status_history',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Historie plátcovství DPH firmy',
    description:
      'Historie plátcovství DPH vlastní firmy (tabulka supplier_vat_status_history) — '
      + 'řádky {effective_from, is_vat_payer, annual_deduction_percent} vzestupně podle '
      + 'účinnosti. Stav k datu D = poslední řádek s effective_from <= D. Pole '
      + '`is_vat_payer` na firmě je jen cache dnešního stavu; pro otázky „byla firma '
      + 'plátce v roce X / k datu Y" použij tuhle historii.',
    inputSchema: schema(),
    write: false,
    run: async (c, _a, tool) => {
      const supplier = await c.get('/settings/supplier', null, tool);
      const history = Array.isArray(supplier?.vat_status_history) ? supplier.vat_status_history : [];
      return {
        is_vat_payer_today: Boolean(supplier?.is_vat_payer),
        history: [...history].sort(
          (x, y) => String(x?.effective_from ?? '').localeCompare(String(y?.effective_from ?? '')),
        ),
      };
    },
  },

  // ──────────────────────────────────────────────────────────────────────────
  // E-shop — zboží (skladová karta)
  //
  // Zboží je jedna entita ve dvou pohledech. `/stock/items` drží skladovou
  // identitu (SKU, název, MJ, sazba DPH, minimální zásoba) a je jediné místo,
  // kde karta vzniká a zaniká; `/eshop/products/{id}` je nadstavba s obsahem
  // pro e-shop. Nástroje to kopírují, aby bylo z názvu poznat, co se mění.
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'search_products',
    api: [
      ['GET', '/api/stock/items/search'],
    ],
    title: 'Rychlé hledání zboží',
    description:
      'Našeptávač nad skladovými kartami — hledá podle názvu, kódu/SKU a EAN. '
      + 'Pro filtrování a stránkování použij `list_products`.',
    inputSchema: schema({
      query: str('Hledaný text — název, kód nebo EAN zboží.'),
      limit: int('Maximální počet výsledků (1–200, výchozí 50).', { minimum: 1, maximum: 200 }),
    }, ['query']),
    write: false,
    run: (c, a, tool) => c.get('/stock/items/search', { q: a.query, limit: a.limit }, tool),
  },
  {
    name: 'list_products',
    api: [
      ['GET', '/api/stock/items'],
    ],
    title: 'Seznam zboží',
    description:
      'Skladové karty s filtry. `type: "goods"` vrátí jen e-shopové zboží, '
      + '`only_below_min: true` položky pod minimální zásobou (kandidáti na doobjednání).',
    inputSchema: schema({
      query: str('Fulltext přes název, kód a EAN.'),
      type: str('Typ karty.', { enum: ['goods', 'material', 'product'] }),
      active: bool('Jen aktivní (true) nebo jen neaktivní (false) karty.'),
      only_below_min: bool('Jen položky pod minimální zásobou.'),
      manufacturer_id: int('ID výrobce.', { minimum: 1 }),
      vendor_id: int('ID dodavatele.', { minimum: 1 }),
      category_id: int('ID kategorie včetně podkategorií.', { minimum: 1 }),
      warehouse_id: int('Sklad pro dostupnost.', { minimum: 1 }),
      tag_ids: { type: 'array', items: { type: 'integer', minimum: 1 }, maxItems: 100, description: 'Požadované štítky.' },
      availability: str('Dostupnost.', { enum: ['in_stock', 'out_of_stock', 'below_min'] }),
      missing: { type: 'array', items: { type: 'string', enum: ['manufacturer', 'category', 'image', 'price', 'ean'] }, maxItems: 5 },
      ...PAGING,
    }),
    write: false,
    run: (c, a, tool) => c.get('/stock/items', {
      q: a.query,
      type: a.type,
      active: a.active === undefined ? undefined : (a.active ? 1 : 0),
      only_below_min: a.only_below_min,
      manufacturer_id: a.manufacturer_id,
      vendor_id: a.vendor_id,
      category_id: a.category_id,
      warehouse_id: a.warehouse_id,
      tag_ids: a.tag_ids?.join(','),
      availability: a.availability,
      missing: a.missing?.join(','),
      page: a.page,
      per_page: a.per_page,
    }, tool),
  },
  {
    name: 'get_product',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Karta zboží',
    description:
      'Kompletní e-shopová karta zboží — popis, kategorie, výrobce, parametry, štítky a média. '
      + 'Skladovou identitu (SKU, MJ, sazbu DPH) vrací tenhle agregát taky, ale mění se přes '
      + '`update_product`; e-shopový obsah přes `update_product_card`.',
    inputSchema: schema({ id: int('ID zboží (skladové karty).') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/eshop/products/${seg(a.id)}`, null, tool),
  },
  {
    name: 'get_catalog_facets',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Počty hodnot katalogových filtrů',
    description: 'Vrací počty výrobců, dodavatelů, kategorií, štítků a dostupnosti v celé filtrované množině. Každá faseta uvádí případné omezení počtu hodnot příznakem truncated.',
    inputSchema: schema({
      query: str('Název, SKU nebo EAN.'),
      manufacturer_id: int('ID výrobce.', { minimum: 1 }),
      vendor_id: int('ID dodavatele.', { minimum: 1 }),
      category_id: int('ID kategorie včetně podkategorií.', { minimum: 1 }),
      warehouse_id: int('ID skladu.', { minimum: 1 }),
      active: bool('Jen aktivní nebo jen neaktivní karty.'),
      limit: int('Nejvýše hodnot v každé fasetě.', { minimum: 1, maximum: 500 }),
    }),
    write: false,
    run: (c, a, tool) => c.get('/catalog/facets', {
      q: a.query, manufacturer_id: a.manufacturer_id, vendor_id: a.vendor_id,
      category_id: a.category_id, warehouse_id: a.warehouse_id,
      active: a.active === undefined ? undefined : Number(a.active), limit: a.limit,
    }, tool),
  },
  {
    name: 'get_catalog_job',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Průběh katalogové úlohy',
    description: 'Načte průběh a souhrnný výsledek katalogové úlohy v aktuální firmě. Dostupnost závisí na oprávnění pro konkrétní druh úlohy.',
    inputSchema: schema({ id: int('ID úlohy.', { minimum: 1 }) }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/eshop/jobs/${seg(a.id)}`, null, tool),
  },
  {
    name: 'get_products_batch',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Dávkový detail zboží',
    description:
      'Načte vybraná pole až 500 karet v jednom čtecím požadavku. Položky odpovědi '
      + 'zůstávají ve stejném pořadí jako `ids`; cizí nebo chybějící karta je označena '
      + 'jako `unavailable`, bez rozlišení důvodu. Bez `fields` vrací SKU, název, EAN a aktivitu.',
    inputSchema: schema({
      ids: CATALOG_BATCH_IDS,
      fields: {
        type: 'array',
        description: 'Sekce karty k načtení. `costs` vyžaduje interní oprávnění pro zápis.',
        items: { type: 'string', enum: CATALOG_BATCH_FIELDS },
        minItems: 1,
        maxItems: CATALOG_BATCH_FIELDS.length,
        uniqueItems: true,
      },
      locales: {
        type: 'array',
        description: 'Omezí překlady na uvedené kódy jazyků.',
        items: {
          type: 'string',
          pattern: '^[a-z]{2}(?:-[A-Z]{2})?$',
        },
        minItems: 1,
        maxItems: 20,
        uniqueItems: true,
      },
      currencies: {
        type: 'array',
        description: 'Omezí ceny na uvedené ISO kódy měn.',
        items: { type: 'string', pattern: '^[A-Za-z]{3}$' },
        minItems: 1,
        maxItems: 10,
        uniqueItems: true,
      },
      warehouse_ids: {
        type: 'array',
        description: 'Sklady pro výpočet dostupnosti.',
        items: { type: 'integer', minimum: 1 },
        minItems: 1,
        maxItems: 50,
        uniqueItems: true,
      },
    }, ['ids']),
    write: false,
    run: (c, a, tool) => c.postRead('/catalog/products/batch', changed(a, [
      'ids', 'fields', 'locales', 'currencies', 'warehouse_ids',
    ]), tool),
  },
  {
    name: 'create_product',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Založit zboží',
    description:
      'Založí novou skladovou kartu. Pro e-shopové zboží nech `item_type` na `goods`.\n\n'
      + 'Bez `sku` se kód odvodí z názvu; duplicitní SKU server odmítne (409). '
      + 'Karta vzniká prázdná — popisy, kategorie a parametry doplní `update_product_card`, '
      + 'ceny `set_product_prices`. Naskladnění je samostatný krok: '
      + '`create_stock_document` s `doc_type: "receipt"` a `post_stock_document`.',
    inputSchema: schema({
      name: str('Název zboží.', { maxLength: 255 }),
      sku: str('Kód/SKU. Bez zadání se odvodí z názvu.', { maxLength: 50 }),
      item_type: str('Typ karty. Výchozí `goods` (zboží e-shopu).', { enum: ['goods', 'material', 'product'] }),
      unit: str('Měrná jednotka. Výchozí `ks`.'),
      ean: str('Čárový kód EAN.'),
      vat_rate_id: int('ID sazby DPH — číselník vrací `list_vat_rates`.'),
      sale_price_without_vat: num('Základní prodejní cena bez DPH.', { minimum: 0 }),
      sale_price_with_vat: num('Prodejní cena s DPH. Uloží se přesně a cenu bez DPH server dopočte podle sazby karty; má přednost před `sale_price_without_vat`.', { minimum: 0 }),
      min_qty: num('Minimální zásoba pro hlídání podlimitních položek.', { minimum: 0 }),
      is_active: bool('Aktivní karta (výchozí ano).'),
      note: str('Interní poznámka.'),
    }, ['name']),
    write: true,
    run: (c, a, tool) => c.post('/stock/items', changed(a, [
      'name', 'sku', 'item_type', 'unit', 'ean', 'vat_rate_id',
      'sale_price_without_vat', 'sale_price_with_vat', 'min_qty', 'is_active', 'note',
    ]), tool),
  },
  {
    name: 'update_product',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Upravit skladovou identitu zboží',
    description:
      'Změní SKU, název, měrnou jednotku, EAN, sazbu DPH, minimální zásobu nebo aktivitu karty. '
      + 'Uveď jen to, co se má změnit — nevyplněné údaje zůstanou beze změny.\n\n'
      + 'POZOR na `unit` a `vat_rate_id`: obojí se propisuje do nových dokladů, takže změna '
      + 'u zavedené karty mění chování fakturace. Popisky, kategorie a parametry pro e-shop '
      + 'sem NEPATŘÍ — na ty je `update_product_card`.',
    inputSchema: schema({
      id: int('ID zboží (skladové karty).'),
      name: str('Název zboží.', { maxLength: 255 }),
      sku: str('Kód/SKU.', { maxLength: 50 }),
      item_type: str('Typ karty.', { enum: ['goods', 'material', 'product'] }),
      unit: str('Měrná jednotka.'),
      ean: str('Čárový kód EAN.'),
      vat_rate_id: int('ID sazby DPH.'),
      sale_price_without_vat: num('Základní prodejní cena bez DPH.', { minimum: 0 }),
      sale_price_with_vat: num('Prodejní cena s DPH. Uloží se přesně a cenu bez DPH server dopočte podle sazby karty; má přednost před `sale_price_without_vat`.', { minimum: 0 }),
      min_qty: num('Minimální zásoba.', { minimum: 0 }),
      is_active: bool('Aktivní karta. `false` kartu skryje, aniž by přišla o historii pohybů — '
        + 'tohle je náhrada za mazání u zboží, se kterým se už obchodovalo.'),
      note: str('Interní poznámka.'),
    }, ['id']),
    write: true,
    run: (c, a, tool) => c.put(`/stock/items/${seg(a.id)}`, changed(a, [
      'name', 'sku', 'item_type', 'unit', 'ean', 'vat_rate_id',
      'sale_price_without_vat', 'sale_price_with_vat', 'min_qty', 'is_active', 'note',
    ]), tool),
  },
  {
    name: 'delete_product',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Smazat zboží',
    description:
      'Smaže skladovou kartu i s jejím e-shopovým obsahem, cenami a médii.\n\n'
      + 'Kartu, která má jakýkoli skladový pohyb, server smazat NEDOVOLÍ (409) — a je to '
      + 'správně, historie skladu musí zůstat průkazná. V takovém případě kartu jen '
      + 'deaktivuj: `update_product` s `is_active: false`.',
    inputSchema: schema({ id: int('ID zboží (skladové karty).'), confirm: CONFIRM }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const was = await confirmed(c, a, tool, {
        path: `/stock/items/${seg(a.id)}`,
        action: 'Smazat se má skladová karta',
        label: (row) => nameOf(row, a.id),
      });
      return { deleted: was, result: await c.del(`/stock/items/${seg(a.id)}`, tool) };
    },
  },
  {
    name: 'product_movements',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Skladová kniha zboží',
    description:
      'Pohyby jedné karty (příjmy, výdeje, převody, inventurní rozdíly) s běžnou bilancí '
      + 'po každém řádku. Odpověď na „proč máme skladem tolik kusů".',
    inputSchema: schema({
      id: int('ID zboží (skladové karty).'),
      warehouse_id: int('Jen pohyby na tomto skladu.'),
      from: date('Od data (RRRR-MM-DD).'),
      to: date('Do data (RRRR-MM-DD).'),
      ...WINDOW,
    }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/stock/items/${seg(a.id)}/movements`, {
      warehouse_id: a.warehouse_id, from: a.from, to: a.to, limit: a.limit, offset: a.offset,
    }, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // E-shop — obsah karty zboží
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'update_product_card',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Upravit e-shopový obsah zboží',
    description:
      'Uloží e-shopovou část karty: výrobce, záruku, dodací lhůtu, hmotnost, publikaci do '
      + 'e-shopu, jazykové verze, kategorie, štítky, parametry a poplatky.\n\n'
      + 'Zapisují se JEN sekce, které pošleš — vynechaná sekce zůstane beze změny. Uvnitř '
      + 'poslané sekce jde ale o úplnou náhradu: `tag_ids: [3]` znamená, že zboží bude mít '
      + 'jediný štítek, ostatní se odeberou. Před úpravou si proto načti `get_product` '
      + 'a pošli současný obsah i s doplněnou změnou.\n\n'
      + 'Číselníky pro vazby: `list_manufacturers`, `list_categories`, `list_product_tags`, '
      + '`list_product_attributes`, `list_fee_types`.',
    inputSchema: schema({
      id: int('ID zboží (skladové karty).'),
      row_version: int('Aktuální verze karty z `get_product`; chrání před přepsáním souběžné změny.', { minimum: 1 }),
      manufacturer_id: int('ID výrobce. `null` výrobce odebere.', { type: ['integer', 'null'] }),
      warranty_months: int('Záruka v měsících.', { minimum: 0 }),
      delivery_days: int('Obvyklá dodací lhůta ve dnech.', { minimum: 0 }),
      weight_g: int('Hmotnost v gramech (pro dopravu).', { minimum: 0 }),
      export_eshop: bool('Publikovat zboží do e-shopového exportu.'),
      is_stocked: bool('Zboží se drží skladem (jinak se objednává na zakázku).'),
      pricing_base: str(
        'Základ pro výpočet prodejní ceny: `weighted_avg` = vážený průměr skladu, '
        + '`last_purchase` = poslední nákupní cena, `manual` = ruční. Změna spustí přepočet cen.',
        { enum: ['weighted_avg', 'last_purchase', 'manual'] },
      ),
      i18n: PRODUCT_I18N_ROWS,
      categories: arrayOf(
        'Kompletní zařazení do kategorií. Kategorie, která tu není, se odebere. '
        + 'Nejvýš jedna smí mít `is_primary: true`.',
        {
          category_id: int('ID kategorie.'),
          is_primary: bool('Hlavní kategorie zboží.'),
          display_order: int('Pořadí.'),
        },
        ['category_id'],
      ),
      tag_ids: {
        type: 'array',
        items: { type: 'integer' },
        description: 'Kompletní seznam ID štítků. Štítek, který tu není, se odebere.',
      },
      attributes: arrayOf(
        'Kompletní sada hodnot parametrů. Parametr, který tu není, se odebere. '
        + 'Hodnotu vyplň podle typu parametru: `value_text` (text), `value_num` (číslo), '
        + '`value_bool` (ano/ne), `option_id` (výběr z hodnot — viz `list_attribute_options`).',
        {
          attribute_id: int('ID parametru.'),
          value_text: str('Hodnota u parametru typu `text`.'),
          value_num: num('Hodnota u parametru typu `number`.'),
          value_bool: bool('Hodnota u parametru typu `bool`.'),
          option_id: int('ID zvolené hodnoty u parametru typu `enum`.'),
          display_order: int('Pořadí.'),
        },
        ['attribute_id'],
      ),
      fees: arrayOf(
        'Kompletní sada poplatků zboží (autorský, recyklační, WEEE). Poplatek, který tu není, se odebere.',
        {
          fee_type_id: int('ID typu poplatku.'),
          amount: num('Částka poplatku.'),
          currency_code: str('Měna (ISO 4217).', { minLength: 3, maxLength: 3 }),
          vat_included: bool('Částka je včetně DPH.'),
        },
        ['fee_type_id', 'amount'],
      ),
    }, ['id', 'row_version']),
    write: true,
    run: (c, a, tool) => c.put(`/eshop/products/${seg(a.id)}`, changed(a, [
      'row_version',
      'manufacturer_id', 'warranty_months', 'delivery_days', 'weight_g',
      'export_eshop', 'is_stocked', 'pricing_base',
      'i18n', 'categories', 'tag_ids', 'attributes', 'fees',
    ]), tool),
  },
  {
    name: 'get_product_i18n',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Jazykové verze zboží',
    description:
      'Překlady karty zboží po jazycích — název, popisy a SEO. Načti je před úpravou '
      + 'textů, protože `update_product_card` sekci `i18n` nahrazuje celou.',
    inputSchema: schema({ id: int('ID zboží (skladové karty).') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/eshop/products/${seg(a.id)}/i18n`, null, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // E-shop — ceny a dodavatelé
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'get_product_prices',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Cenotvorba zboží',
    description:
      'Prodejní ceny zboží po měnách — režim (přirážka / pevná cena), procento přirážky, '
      + 'zaokrouhlení a spočítaná cena.',
    inputSchema: schema({ id: int('ID zboží.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/eshop/products/${seg(a.id)}/prices`, null, tool),
  },
  {
    name: 'get_product_prices_batch',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Dávkové efektivní ceny zboží',
    description:
      'Vrátí efektivní prodejní cenu až 500 položek pro požadované množství. '
      + 'Měna je výchozí CZK; položky odpovědi zachovávají pořadí vstupu.',
    inputSchema: schema({
      items: arrayOf(
        'Položky s ID zboží a množstvím jako desetinný řetězec.',
        {
          id: int('ID skladové karty.', { minimum: 1 }),
          qty: str('Kladné množství jako desetinný řetězec, například `2.5`.', {
            pattern: '^[0-9]{1,11}(?:\\.[0-9]{1,3})?$',
          }),
        },
        ['id', 'qty'],
        { minItems: 1, maxItems: 500 },
      ),
      currency: str('ISO kód měny. Výchozí CZK.', {
        minLength: 3,
        maxLength: 3,
        default: 'CZK',
      }),
      on_date: date('Datum účinnosti ceny (RRRR-MM-DD).'),
    }, ['items']),
    write: false,
    run: (c, a, tool) => c.postRead('/catalog/prices/batch', {
      items: a.items,
      currency: a.currency ?? 'CZK',
      ...(a.on_date === undefined ? {} : { on_date: a.on_date }),
    }, tool),
  },
  {
    name: 'set_product_prices',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Změnit ceny zboží',
    description:
      'Uloží cenotvorbu zboží a hned ji přepočítá. MĚNÍ PRODEJNÍ CENY V OSTRÉM E-SHOPU.\n\n'
      + 'Seznam je ÚPLNÝ: měna, která v něm chybí, se ze zboží smaže. Vždycky si tedy '
      + 'nejdřív načti `get_product_prices`, uprav jen dotčený řádek a pošli zpátky '
      + 'všechny měny. Změnu si nech potvrdit uživatelem.',
    inputSchema: schema({
      id: int('ID zboží.'),
      prices: PRICE_ROWS,
    }, ['id', 'prices']),
    write: true,
    run: (c, a, tool) => c.put(`/eshop/products/${seg(a.id)}/prices`, { prices: a.prices }, tool),
  },
  {
    name: 'recompute_product_prices',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Přepočítat ceny zboží',
    description:
      'Vynutí přepočet prodejních cen z aktuální pořizovací ceny a nastavené přirážky. '
      + 'Nemění pravidla cenotvorby, jen dopočítá výsledek — hodí se po naskladnění za '
      + 'jinou nákupní cenu. Ceny s ručním přepisem (`is_manual_override`) zůstanou.',
    inputSchema: schema({ id: int('ID zboží.') }, ['id']),
    write: true,
    run: (c, a, tool) => c.post(`/eshop/products/${seg(a.id)}/prices/recompute`, {}, tool),
  },
  {
    name: 'get_product_vendors',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Dodavatelé zboží',
    description:
      'Dodavatelé jednoho zboží s nákupní cenou, kódem u dodavatele, dodací lhůtou '
      + 'a jejich hlášeným stavem skladem.',
    inputSchema: schema({ id: int('ID zboží.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/eshop/products/${seg(a.id)}/vendors`, null, tool),
  },
  {
    name: 'set_product_vendors',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Změnit dodavatele zboží',
    description:
      'Uloží seznam dodavatelů zboží. Seznam je ÚPLNÝ — dodavatel, který v něm chybí, '
      + 'se ze zboží odebere; načti proto nejdřív `get_product_vendors`.\n\n'
      + 'Každý `client_id` musí být karta s příznakem „je dodavatel" (`search_clients` '
      + 's `role: "vendors"`), jinak server vrátí 422. Hlavní dodavatel smí být nejvýš '
      + 'jeden. Při cenotvorbě z nákupní ceny se po zápisu přepočtou prodejní ceny.',
    inputSchema: schema({
      id: int('ID zboží.'),
      vendors: VENDOR_ROWS,
    }, ['id', 'vendors']),
    write: true,
    run: (c, a, tool) => c.put(`/eshop/products/${seg(a.id)}/vendors`, { vendors: a.vendors }, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // E-shop — balení, cenové hladiny a individuální ceny zákazníků
  //
  // Cena pro konkrétního odběratele vzniká v pořadí individuální cena zákazníka
  // → cenová hladina odběratele → standardní cena; akce vyhraje, jen když je
  // levnější. Počítá to jediný kód na serveru, proto `quote_product_prices`
  // volá tentýž endpoint jako editor faktury, místo aby si cenu skládal sám.
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'get_product_packaging',
    api: [
      ['GET', '/api/stock/items/{id}/packaging'],
    ],
    title: 'Balení zboží',
    description:
      'Nadřazené jednotky karty (karton, paleta) — kód balení, poměr k základní jednotce '
      + '(`factor` a přesný zlomek `numerator`/`denominator`), EAN balení a výchozí prodejní '
      + 'jednotka. `in_use: true` = balení už nese řádek faktury, takže mu nejde změnit poměr.',
    inputSchema: schema({ id: int('ID zboží (skladové karty).') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/stock/items/${seg(a.id)}/packaging`, null, tool),
  },
  {
    name: 'get_product_customer_prices',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Individuální ceny zákazníků u zboží',
    description:
      'Smluvní ceny jednotlivých odběratelů na kartě: pevná cena nebo sleva v %, měna, '
      + 'platnost od–do a `resulting_price` = výsledná cena za základní jednotku bez DPH '
      + 'podle dnešní standardní ceny. Cenu pro konkrétní doklad (k datu, v balení, '
      + 's akcí) spočítá `quote_product_prices`.',
    inputSchema: schema({ id: int('ID zboží (skladové karty).') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/stock/items/${seg(a.id)}/customer-prices`, null, tool),
  },
  {
    name: 'get_product_price_levels',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Ceny zboží v cenových hladinách',
    description:
      'Cena karty v každé aktivní cenové hladině a měně: standardní cena, výsledná cena '
      + 'v hladině a odkud pochází (`source`: výjimka produktu, kategorie, výrobce nebo '
      + 'výchozí hodnota hladiny), včetně případné výjimky produktu. `discount_pct` je sleva v %, '
      + 'záporná hodnota je přirážka. Počítá se dnes, pro množství 1 a bez akce.',
    inputSchema: schema({ id: int('ID zboží (skladové karty).') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/stock/items/${seg(a.id)}/price-levels`, null, tool),
  },
  {
    name: 'quote_product_prices',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Nacenit zboží pro odběratele',
    description:
      'Spočítá prodejní cenu řádků přesně tak, jak je nacení faktura: pro zadaného '
      + 'odběratele (individuální cena → cenová hladina → standardní cena; akce jen když '
      + 'je levnější), v měně a k datu. Řádek jde zadat v balení (`unit: "KT"`) — '
      + '`unit_price` je pak cena za balení a `base_quantity` množství v základní jednotce. '
      + 'Odkud cena je, říká `price_source`. Nic neukládá.\n\n'
      + 'Karta bez ceny v měně vrací `unit_price: null`, nikdy 0.',
    inputSchema: schema({
      client_id: int('ID odběratele (`search_clients`). Bez něj se počítá standardní cena.', { minimum: 1 }),
      currency: str('ISO kód měny. Výchozí CZK.', { minLength: 3, maxLength: 3 }),
      date: date('Datum, ke kterému se cena počítá (typicky DUZP). Výchozí dnes.'),
      lines: arrayOf(
        'Řádky k nacenění, nejvýš 500.',
        {
          stock_item_id: int('ID skladové karty.', { minimum: 1 }),
          quantity: str('Množství v jednotce řádku jako desetinný řetězec, např. `10` nebo `2.5`.', {
            pattern: '^[0-9]{1,11}(?:\\.[0-9]{1,3})?$',
          }),
          unit: str('Kód balení z `get_product_packaging`. Bez zadání základní jednotka karty.', { maxLength: 20 }),
          key: str('Vlastní klíč řádku, vrátí se v odpovědi. Výchozí pořadí řádku.'),
        },
        ['stock_item_id', 'quantity'],
        { minItems: 1, maxItems: 500 },
      ),
    }, ['lines']),
    write: false,
    run: (c, a, tool) => c.postRead('/stock/items/quote', {
      ...changed(a, ['client_id', 'date']),
      currency: a.currency ?? 'CZK',
      lines: a.lines,
    }, tool),
  },
  {
    name: 'list_price_levels',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Cenové hladiny odběratelů',
    description:
      'Číselník cenových hladin (např. Bronze / Silver / Gold) s výchozí slevou nebo přirážkou '
      + '(`default_discount_pct`, záporná hodnota = přirážka), počtem '
      + 'odběratelů a počtem pravidel. Hladinu odběratele ukazuje `get_client` '
      + '(`price_level_id`, `price_level_name`); odběratel bez hladiny se naceňuje standardní cenou.',
    inputSchema: schema({ active_only: bool('Jen aktivní hladiny.') }),
    write: false,
    run: (c, a, tool) => c.get('/eshop/price-levels', { active: a.active_only }, tool),
  },
  {
    name: 'get_price_level',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Detail cenové hladiny',
    description:
      'Jedna cenová hladina i s pravidly: sleva v % (záporná = přirážka) nebo pevná cena podle '
      + 'produktu, kategorie nebo výrobce, volitelně jen v jedné měně. Při nacenění vyhrává produkt '
      + 'před kategorií a výrobcem, pak vyšší `priority`; bez pravidla platí výchozí hodnota hladiny.',
    inputSchema: schema({
      id: int('ID cenové hladiny (z `list_price_levels`).'),
      include_rules: bool('Načíst i pravidla hladiny (výchozí ano).'),
    }, ['id']),
    write: false,
    run: async (c, a, tool) => {
      const level = await c.get(`/eshop/price-levels/${seg(a.id)}`, null, tool);
      if (a.include_rules === false) return level;
      return { ...level, rules: await c.get(`/eshop/price-levels/${seg(a.id)}/rules`, null, tool) };
    },
  },
  {
    name: 'list_packaging_units',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Číselník balení',
    description:
      'Kódy nadřazených jednotek firmy (KT = karton, PAL = paleta) s počtem karet, které je '
      + 'používají (`usage_count`). Poměr ke kusům drží každá karta zvlášť — viz `get_product_packaging`.',
    inputSchema: schema({ active_only: bool('Jen aktivní balení.') }),
    write: false,
    run: (c, a, tool) => c.get('/eshop/packaging-units', { active: a.active_only }, tool),
  },
  {
    name: 'list_sales_currencies',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Prodejní měny zboží',
    description:
      'Měny, ve kterých má zboží prodejní a akční ceny (číselník e-shopu). Nezaměňovat '
      + 's měnami dokladů firmy — ty vrací `list_currencies`.',
    inputSchema: schema({ active_only: bool('Jen aktivní měny.') }),
    write: false,
    run: (c, a, tool) => c.get('/eshop/currencies', { active: a.active_only }, tool),
  },
  {
    name: 'list_eshop_locales',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Jazyky zboží',
    description:
      'Jazykové mutace karet zboží a kategorií. Kód jazyka patří do `locale` '
      + 'v `update_product_card` a do `locales` v `get_products_batch`.',
    inputSchema: schema({ active_only: bool('Jen aktivní jazyky.') }),
    write: false,
    run: (c, a, tool) => c.get('/eshop/locales', { active: a.active_only }, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // E-shop — média zboží
  //
  // Nahrání souboru je v `file-tools.mjs` (`upload_product_media`), tady se
  // s nahranými médii pracuje (popisky, pořadí, hlavní obrázek, smazání).
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_product_media',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Média zboží',
    description:
      'Obrázky a přílohy karty zboží s jejich id, pořadím a příznakem hlavního obrázku.',
    inputSchema: schema({ id: int('ID zboží.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/eshop/products/${seg(a.id)}/media`, null, tool),
  },
  {
    name: 'update_product_media',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Upravit médium zboží',
    description:
      'Změní popisky média (`title`, `alt_text`), pořadí, publikaci do e-shopu, nebo ho '
      + 'nastaví jako hlavní obrázek. Hlavní obrázek je vždy jen jeden — nastavením '
      + '`is_primary: true` se ten předchozí odznačí. Id média zjistíš z `list_product_media`.',
    inputSchema: schema({
      media_id: int('ID média (z `list_product_media`).'),
      title: str('Titulek.'),
      alt_text: str('Alternativní text pro čtečky a vyhledávače.'),
      display_order: int('Pořadí v galerii.'),
      export_eshop: bool('Publikovat do e-shopu.'),
      is_primary: bool('Nastavit jako hlavní obrázek karty.'),
    }, ['media_id']),
    write: true,
    run: (c, a, tool) => c.put(`/eshop/media/${seg(a.media_id)}`, changed(a, [
      'title', 'alt_text', 'display_order', 'export_eshop', 'is_primary',
    ]), tool),
  },
  {
    name: 'reorder_product_media',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Přeuspořádat média zboží',
    description:
      'Nastaví pořadí médií karty. Pošli id médií v pořadí, v jakém se mají zobrazovat; '
      + 'id, která ke kartě nepatří, server ignoruje.',
    inputSchema: schema({
      id: int('ID zboží.'),
      order: {
        type: 'array',
        items: { type: 'integer' },
        description: 'ID médií v cílovém pořadí.',
        minItems: 1,
      },
    }, ['id', 'order']),
    write: true,
    run: (c, a, tool) => c.put(`/eshop/products/${seg(a.id)}/media/reorder`, { order: a.order }, tool),
  },
  {
    name: 'delete_product_media',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Smazat médium zboží',
    description:
      'Odebere obrázek nebo přílohu z karty zboží. Nevratné — soubor se z aplikace '
      + 'nedá nahrát zpět přes API, jen ručně.',
    inputSchema: schema({
      id: int('ID zboží — kontroluje se, že médium opravdu patří téhle kartě.'),
      media_id: int('ID média (z `list_product_media`).'),
      confirm: CONFIRM,
    }, ['id', 'media_id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      // Médium se maže globální cestou /eshop/media/{mid}, takže příslušnost ke
      // kartě ověřujeme sami — jinak by překlep v id smazal fotku cizímu zboží.
      const media = rows(await c.get(`/eshop/products/${seg(a.id)}/media`, null, tool));
      const hit = media.find((m) => Number(m?.id) === Number(a.media_id));
      if (!hit) {
        throw new Error(
          `Zboží #${a.id} nemá médium #${a.media_id}. Dostupná média: `
          + (media.map((m) => `#${m.id} ${m.title ?? m.file_name ?? ''}`).join(', ') || 'žádná') + '.',
        );
      }
      requireConfirm(a, 'Smazat se má médium zboží', `#${hit.id} ${hit.title ?? hit.file_name ?? ''}`);
      return { deleted: hit, result: await c.del(`/eshop/media/${seg(a.media_id)}`, tool) };
    },
  },

  // ──────────────────────────────────────────────────────────────────────────
  // E-shop — kategorie
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_categories',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Kategorie e-shopu',
    description:
      'Celý strom kategorií zboží. Zanoření je v `path` a `depth`, takže se z plochého '
      + 'seznamu dá strom složit bez dalších dotazů.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/eshop/categories', null, tool),
  },
  {
    name: 'get_category',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Detail kategorie',
    description: 'Jedna kategorie včetně jazykových verzí.',
    inputSchema: schema({ id: int('ID kategorie.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/eshop/categories/${seg(a.id)}`, null, tool),
  },
  {
    name: 'create_category',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Založit kategorii',
    description:
      'Vytvoří kategorii pod zadaným rodičem, nebo v kořeni (bez `parent_id`). '
      + 'Zanoření se dopočítá samo. Kód musí být v rámci firmy unikátní (jinak 409).',
    inputSchema: schema({
      code: str('Unikátní kód kategorie.', { maxLength: 50 }),
      name: str('Název kategorie.', { maxLength: 150 }),
      parent_id: int('ID nadřazené kategorie. Bez zadání vznikne v kořeni.'),
      display_order: int('Pořadí mezi sourozenci.'),
      export_eshop: bool('Publikovat do e-shopu (výchozí ano).'),
      archived: bool('Založit rovnou jako archivovanou.'),
    }, ['code', 'name']),
    write: true,
    run: (c, a, tool) => c.post('/eshop/categories', changed(a, [
      'code', 'name', 'parent_id', 'display_order', 'export_eshop', 'archived',
    ]), tool),
  },
  {
    name: 'update_category',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Upravit kategorii',
    description:
      'Změní kód, název, pořadí, publikaci nebo archivaci kategorie. Uveď jen to, co se '
      + 'má změnit. Přeřazení pod jiného rodiče tímhle nástrojem NEJDE — na to je '
      + '`move_category`.',
    inputSchema: schema({
      id: int('ID kategorie.'),
      code: str('Kód kategorie.', { maxLength: 50 }),
      name: str('Název kategorie.', { maxLength: 150 }),
      display_order: int('Pořadí mezi sourozenci.'),
      export_eshop: bool('Publikovat do e-shopu.'),
      archived: bool('Archivovaná kategorie — zůstane v datech, ale nenabízí se.'),
    }, ['id']),
    write: true,
    run: (c, a, tool) => c.put(`/eshop/categories/${seg(a.id)}`, changed(a, [
      'code', 'name', 'display_order', 'export_eshop', 'archived',
    ]), tool),
  },
  {
    name: 'move_category',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Přesunout kategorii',
    description:
      'Přeřadí kategorii pod jiného rodiče i s celým jejím podstromem. Bez `parent_id` '
      + '(nebo s `null`) se kategorie přesune do kořene. Přesun do vlastního podstromu '
      + 'server odmítne (422) — vznikl by cyklus.',
    inputSchema: schema({
      id: int('ID přesouvané kategorie.'),
      parent_id: int('ID nového rodiče. Vynech (nebo `null`) pro přesun do kořene.', { type: ['integer', 'null'] }),
    }, ['id']),
    write: true,
    run: (c, a, tool) => c.post(`/eshop/categories/${seg(a.id)}/move`, {
      parent_id: a.parent_id ?? null,
    }, tool),
  },
  {
    name: 'delete_category',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Smazat kategorii',
    description:
      'Smaže kategorii. Zvaž místo toho archivaci (`update_category` s `archived: true`) — '
      + 'archivovaná kategorie zmizí z nabídky, ale zůstane u historických dat.',
    inputSchema: schema({ id: int('ID kategorie.'), confirm: CONFIRM }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const was = await confirmed(c, a, tool, {
        path: `/eshop/categories/${seg(a.id)}`,
        action: 'Smazat se má kategorie',
        label: (row) => nameOf(row, a.id),
      });
      return { deleted: was, result: await c.del(`/eshop/categories/${seg(a.id)}`, tool) };
    },
  },
  {
    name: 'get_category_i18n',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Jazykové verze kategorie',
    description: 'Překlady názvu, popisu a URL kategorie po jazycích.',
    inputSchema: schema({ id: int('ID kategorie.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/eshop/categories/${seg(a.id)}/i18n`, null, tool),
  },
  {
    name: 'set_category_i18n',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Uložit jazykové verze kategorie',
    description:
      'Uloží překlady kategorie. Uvedené jazyky se založí nebo přepíšou, ostatní zůstanou. '
      + 'Vynechaný `description` nebo `seo_slug` si jazyk ponechá, prázdný řetězec ho smaže.',
    inputSchema: schema({
      id: int('ID kategorie.'),
      translations: arrayOf(
        'Jazykové verze kategorie k uložení.',
        {
          locale: str('Kód jazyka, max 5 znaků — např. cs, en, de.', { maxLength: 5 }),
          name: str('Název kategorie v tomto jazyce.'),
          description: str('Popis kategorie.'),
          seo_slug: str('Část URL.'),
        },
        ['locale', 'name'],
      ),
    }, ['id', 'translations']),
    write: true,
    run: (c, a, tool) => c.put(`/eshop/categories/${seg(a.id)}/i18n`, {
      translations: a.translations,
    }, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // E-shop — číselníky (výrobci, štítky, poplatky, parametry)
  // ──────────────────────────────────────────────────────────────────────────
  ...codebookTools({
    path: '/eshop/manufacturers',
    names: {
      list: 'list_manufacturers',
      get: 'get_manufacturer',
      create: 'create_manufacturer',
      update: 'update_manufacturer',
      delete: 'delete_manufacturer',
    },
    titles: {
      list: 'Výrobci / značky',
      get: 'Detail výrobce',
      create: 'Založit výrobce',
      update: 'Upravit výrobce',
      delete: 'Smazat výrobce',
    },
    descriptions: {
      list: 'Číselník výrobců a značek e-shopu. `id` se dosazuje do `manufacturer_id` v `update_product_card`.',
      get: 'Jeden výrobce i s webem a příznakem publikace.',
      create: 'Založí výrobce/značku. Kód musí být v rámci firmy unikátní (jinak 409).',
      update: 'Změní údaje výrobce. Uveď jen to, co se má změnit.',
      delete: 'Smaže výrobce. Server to odmítne (409), pokud je výrobce použitý u zboží — '
        + 'v tom případě ho archivuj (`update_manufacturer` s `archived: true`).',
      deleteAction: 'Smazat se má výrobce',
    },
    fields: {
      code: str('Unikátní kód.', { maxLength: 50 }),
      name: str('Název výrobce nebo značky.', { maxLength: 150 }),
      website: str('Web výrobce.'),
      display_order: int('Pořadí v nabídce.'),
      export_eshop: bool('Publikovat do e-shopu.'),
      archived: bool('Archivovaný — zůstane u historických dat, ale nenabízí se.'),
    },
    required: ['code', 'name'],
  }),
  ...codebookTools({
    path: '/eshop/tags',
    names: {
      list: 'list_product_tags',
      get: 'get_product_tag',
      create: 'create_product_tag',
      update: 'update_product_tag',
      delete: 'delete_product_tag',
    },
    titles: {
      list: 'Štítky zboží',
      get: 'Detail štítku',
      create: 'Založit štítek',
      update: 'Upravit štítek',
      delete: 'Smazat štítek',
    },
    descriptions: {
      list: 'Číselník štítků zboží (novinka, výprodej, doporučujeme). `id` patří do `tag_ids` v `update_product_card`.',
      get: 'Jeden štítek i s barvou.',
      create: 'Založí štítek zboží. Kód musí být v rámci firmy unikátní (jinak 409).',
      update: 'Změní název, kód, barvu nebo archivaci štítku. Uveď jen to, co se má změnit.',
      delete: 'Smaže štítek a odebere ho ze všech zboží, kde je nasazený. '
        + 'Zvaž místo toho archivaci (`update_product_tag` s `archived: true`).',
      deleteAction: 'Smazat se má štítek zboží',
    },
    fields: {
      code: str('Unikátní kód.', { maxLength: 50 }),
      name: str('Název štítku.', { maxLength: 100 }),
      color: str('Barva ve tvaru #RRGGBB.', { pattern: '^#[0-9a-fA-F]{6}$' }),
      archived: bool('Archivovaný štítek.'),
    },
    required: ['code', 'name'],
  }),
  ...codebookTools({
    path: '/eshop/fee-types',
    names: {
      list: 'list_fee_types',
      get: 'get_fee_type',
      create: 'create_fee_type',
      update: 'update_fee_type',
      delete: 'delete_fee_type',
    },
    titles: {
      list: 'Typy poplatků',
      get: 'Detail poplatku',
      create: 'Založit typ poplatku',
      update: 'Upravit typ poplatku',
      delete: 'Smazat typ poplatku',
    },
    descriptions: {
      list: 'Číselník poplatků ke zboží — autorský, recyklační, WEEE. Konkrétní částky se '
        + 'nastavují u zboží v sekci `fees` nástroje `update_product_card`. Typ s `is_recycling_fee` '
        + 'je recyklační příspěvek (zákon č. 542/2020 Sb., § 73): na vydanou fakturu se propíše '
        + 'samostatným řádkem pod zboží; `rate_basis` říká, zda je sazba karty za kus, nebo za kg hmotnosti.',
      get: 'Jeden typ poplatku i s navázanou sazbou DPH.',
      create: 'Založí typ poplatku. Kód musí být v rámci firmy unikátní (jinak 409).',
      update: 'Změní název, kód, sazbu DPH nebo archivaci poplatku. Uveď jen to, co se má změnit.',
      delete: 'Smaže typ poplatku. Server to odmítne (409), pokud je poplatek použitý u zboží — '
        + 'v tom případě ho archivuj (`update_fee_type` s `archived: true`).',
      deleteAction: 'Smazat se má typ poplatku',
    },
    fields: {
      code: str('Unikátní kód.', { maxLength: 30 }),
      name: str('Název poplatku.', { maxLength: 120 }),
      vat_rate_id: int('ID sazby DPH poplatku — číselník vrací `list_vat_rates`.'),
      is_recycling_fee: bool('Recyklační příspěvek: prodej zboží s tímto poplatkem doplní na fakturu samostatný řádek příspěvku.'),
      rate_basis: str('Sazba na kartě je za kus (`piece`), nebo za kg hmotnosti karty (`kg`).', { enum: ['piece', 'kg'] }),
      collective_category: str('Skupina kolektivního systému (podklad k přehledu prodaného množství).', { maxLength: 60 }),
      archived: bool('Archivovaný poplatek.'),
    },
    required: ['code', 'name'],
  }),
  ...codebookTools({
    path: '/eshop/attributes',
    names: {
      list: 'list_product_attributes',
      get: 'get_product_attribute',
      create: 'create_product_attribute',
      update: 'update_product_attribute',
      delete: 'delete_product_attribute',
    },
    titles: {
      list: 'Parametry zboží',
      get: 'Detail parametru',
      create: 'Založit parametr',
      update: 'Upravit parametr',
      delete: 'Smazat parametr',
    },
    descriptions: {
      list: 'Číselník parametrů zboží (barva, velikost, výkon). U parametrů typu `enum` '
        + 'je v odpovědi i výčet hodnot. Hodnoty konkrétního zboží se nastavují v sekci '
        + '`attributes` nástroje `update_product_card`.',
      get: 'Jeden parametr včetně výčtu hodnot, jde-li o typ `enum`.',
      create: 'Založí parametr zboží. `data_type` určuje, čím se pak vyplňuje hodnota u zboží. '
        + 'Kód musí být v rámci firmy unikátní (jinak 409).',
      update: 'Změní parametr. Uveď jen to, co se má změnit. Změnu `data_type` u parametru, '
        + 'který už je u zboží vyplněný, si rozmysli — dosavadní hodnoty typu neodpovídají.',
      delete: 'Smaže parametr. Server to odmítne (409), pokud je parametr použitý u zboží — '
        + 'v tom případě ho archivuj (`update_product_attribute` s `archived: true`).',
      deleteAction: 'Smazat se má parametr zboží',
    },
    fields: {
      code: str('Unikátní kód.', { maxLength: 50 }),
      name: str('Název parametru.', { maxLength: 120 }),
      data_type: str(
        'Typ hodnoty: `text`, `number`, `bool`, nebo `enum` (výběr z připravených hodnot). Výchozí `text`.',
        { enum: ['text', 'number', 'bool', 'enum'] },
      ),
      unit: str('Jednotka hodnoty (mm, W, kg).'),
      is_filterable: bool('Podle parametru se dá v e-shopu filtrovat.'),
      is_multivalue: bool('Zboží může mít víc hodnot tohoto parametru zároveň.'),
      display_order: int('Pořadí v kartě zboží.'),
      archived: bool('Archivovaný parametr.'),
    },
    required: ['code', 'name'],
  }),
  {
    name: 'list_attribute_options',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Hodnoty parametru',
    description:
      'Výčet hodnot parametru typu `enum` (např. u parametru „Barva" hodnoty červená, modrá). '
      + '`id` hodnoty se dosazuje do `option_id` v sekci `attributes` nástroje `update_product_card`.',
    inputSchema: schema({ attribute_id: int('ID parametru (musí být typu `enum`).') }, ['attribute_id']),
    write: false,
    run: (c, a, tool) => c.get(`/eshop/attributes/${seg(a.attribute_id)}/options`, null, tool),
  },
  {
    name: 'create_attribute_option',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Přidat hodnotu parametru',
    description: 'Přidá další volitelnou hodnotu k parametru typu `enum`.',
    inputSchema: schema({
      attribute_id: int('ID parametru (musí být typu `enum`).'),
      code: str('Unikátní kód hodnoty.', { maxLength: 50 }),
      label: str('Zobrazovaný text hodnoty.', { maxLength: 120 }),
      display_order: int('Pořadí v nabídce.'),
    }, ['attribute_id', 'code', 'label']),
    write: true,
    run: (c, a, tool) => c.post(`/eshop/attributes/${seg(a.attribute_id)}/options`, changed(a, [
      'code', 'label', 'display_order',
    ]), tool),
  },
  {
    name: 'update_attribute_option',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Upravit hodnotu parametru',
    description:
      'Přejmenuje hodnotu parametru. Pošli jen to, co měníš; vynechané pole zůstane beze změny.',
    inputSchema: schema({
      option_id: int('ID hodnoty (z `list_attribute_options`).'),
      code: str('Kód hodnoty.', { maxLength: 50 }),
      label: str('Zobrazovaný text hodnoty.', { maxLength: 120 }),
      display_order: int('Pořadí v nabídce.'),
    }, ['option_id']),
    write: true,
    run: (c, a, tool) => c.put(`/eshop/attribute-options/${seg(a.option_id)}`, changed(a, [
      'code', 'label', 'display_order',
    ]), tool),
  },
  {
    name: 'delete_attribute_option',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Smazat hodnotu parametru',
    description:
      'Odebere jednu volitelnou hodnotu parametru typu `enum`. Zboží, které tuhle hodnotu '
      + 'mělo nastavenou, o ni přijde.',
    inputSchema: schema({
      attribute_id: int('ID parametru — kontroluje se, že hodnota patří opravdu k němu.'),
      option_id: int('ID hodnoty (z `list_attribute_options`).'),
      confirm: CONFIRM,
    }, ['attribute_id', 'option_id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      // Mazací cesta je globální (/eshop/attribute-options/{oid}), takže si
      // příslušnost k parametru ověříme sami — jinak by překlep v id smazal
      // hodnotu úplně jinému parametru.
      const options = rows(await c.get(`/eshop/attributes/${seg(a.attribute_id)}/options`, null, tool));
      const hit = options.find((o) => Number(o?.id) === Number(a.option_id));
      if (!hit) {
        throw new Error(
          `Parametr #${a.attribute_id} nemá hodnotu #${a.option_id}. Dostupné hodnoty: `
          + (options.map((o) => `#${o.id} ${o.label ?? o.code ?? ''}`).join(', ') || 'žádné') + '.',
        );
      }
      requireConfirm(a, 'Smazat se má hodnota parametru', `#${hit.id} ${hit.label ?? hit.code ?? ''}`);
      return { deleted: hit, result: await c.del(`/eshop/attribute-options/${seg(a.option_id)}`, tool) };
    },
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Sklad — sklady
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_warehouses',
    api: [
      ['GET', '/api/stock/warehouses'],
    ],
    title: 'Seznam skladů',
    description:
      'Sklady firmy s jejich ID a aktuální hodnotou zásob (hodnotu vidí jen interní role). ID se používá ve filtrech '
      + 'ostatních skladových nástrojů a na skladových dokladech.',
    inputSchema: schema({ active_only: bool('Jen aktivní sklady.') }),
    write: false,
    run: (c, a, tool) => c.get('/stock/warehouses', { active: a.active_only }, tool),
  },
  {
    name: 'get_warehouse',
    api: [
      ['GET', '/api/stock/warehouses/{id}'],
    ],
    title: 'Detail skladu',
    description: 'Jeden sklad včetně aktuální hodnoty zásob (hodnotu vidí jen interní role).',
    inputSchema: schema({ id: int('ID skladu.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/stock/warehouses/${seg(a.id)}`, null, tool),
  },
  {
    name: 'create_warehouse',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Založit sklad',
    description:
      'Vytvoří nový sklad. Kód musí být v rámci firmy unikátní (jinak 409). '
      + '`is_default: true` z něj udělá výchozí sklad pro nové doklady.',
    inputSchema: schema({
      code: str('Unikátní kód skladu.', { maxLength: 20 }),
      name: str('Název skladu.', { maxLength: 100 }),
      is_default: bool('Výchozí sklad firmy.'),
      is_active: bool('Aktivní sklad (výchozí ano).'),
      note: str('Poznámka.'),
    }, ['code', 'name']),
    write: true,
    run: (c, a, tool) => c.post('/stock/warehouses', changed(a, [
      'code', 'name', 'is_default', 'is_active', 'note',
    ]), tool),
  },
  {
    name: 'update_warehouse',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Upravit sklad',
    description: 'Změní kód, název, výchozí příznak, aktivitu nebo poznámku skladu. Uveď jen to, co se má změnit.',
    inputSchema: schema({
      id: int('ID skladu.'),
      code: str('Kód skladu.', { maxLength: 20 }),
      name: str('Název skladu.', { maxLength: 100 }),
      is_default: bool('Výchozí sklad firmy.'),
      is_active: bool('Aktivní sklad. `false` sklad skryje, ale historie zůstane — '
        + 'tohle je náhrada za mazání u skladu, kde se už hospodařilo.'),
      note: str('Poznámka.'),
    }, ['id']),
    write: true,
    run: (c, a, tool) => c.put(`/stock/warehouses/${seg(a.id)}`, changed(a, [
      'code', 'name', 'is_default', 'is_active', 'note',
    ]), tool),
  },
  {
    name: 'delete_warehouse',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Smazat sklad',
    description:
      'Smaže sklad. Server to dovolí jen u skladu s nulovým stavem a bez jediného pohybu '
      + '(jinak 409) — jindy sklad jen deaktivuj přes `update_warehouse` s `is_active: false`.',
    inputSchema: schema({ id: int('ID skladu.'), confirm: CONFIRM }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const was = await confirmed(c, a, tool, {
        path: `/stock/warehouses/${seg(a.id)}`,
        action: 'Smazat se má sklad',
        label: (row) => nameOf(row, a.id),
      });
      return { deleted: was, result: await c.del(`/stock/warehouses/${seg(a.id)}`, tool) };
    },
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Sklad — zásoby a sestavy
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'stock_levels',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Stav zásob',
    description:
      'Aktuální množství po dvojicích karta × sklad, s filtrem na sklad, typ karty '
      + 'a podlimitní zásobu.',
    inputSchema: schema({
      query: str('Fulltext přes název a kód.'),
      warehouse_id: int('Jen tento sklad.'),
      item_type: str('Typ karty.', { enum: ['goods', 'material', 'product'] }),
      below_min: bool('Jen položky pod minimální zásobou.'),
      active: bool('Jen aktivní (true) nebo jen neaktivní (false) karty.'),
    }),
    write: false,
    run: (c, a, tool) => c.get('/stock/levels', {
      q: a.query,
      warehouse_id: a.warehouse_id,
      item_type: a.item_type,
      below_min: a.below_min,
      active: a.active === undefined ? undefined : (a.active ? 1 : 0),
    }, tool),
  },
  {
    name: 'stock_availability',
    api: [
      ['GET', '/api/stock/availability'],
    ],
    title: 'Dostupnost konkrétního zboží',
    description:
      'Množství vyjmenovaných karet ve skladech určených k prodeji. Rezervace neodečítá; '
      + 'prodejné množství po rezervacích vrací `stock_quantities`.',
    inputSchema: schema({
      item_ids: {
        type: 'array',
        items: { type: 'integer' },
        description: 'ID skladových karet.',
        minItems: 1,
      },
      warehouse_id: int('Jen tento sklad.'),
    }, ['item_ids']),
    write: false,
    run: (c, a, tool) => c.get('/stock/availability', {
      item_ids: a.item_ids, warehouse_id: a.warehouse_id,
    }, tool),
  },
  {
    name: 'stock_status_report',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Sestava stavu zásob',
    description:
      'Sestava „stav zásob" — množství a hodnota po kartách, se stejnými filtry jako '
      + '`stock_levels`, ale v podobě sestavy včetně souhrnů.',
    inputSchema: schema({
      query: str('Fulltext přes název a kód.'),
      warehouse_id: int('Jen tento sklad.'),
      item_type: str('Typ karty.', { enum: ['goods', 'material', 'product'] }),
      below_min: bool('Jen položky pod minimální zásobou.'),
      active: bool('Jen aktivní (true) nebo jen neaktivní (false) karty.'),
    }),
    write: false,
    run: (c, a, tool) => c.get('/stock/reports/status', {
      q: a.query,
      warehouse_id: a.warehouse_id,
      item_type: a.item_type,
      below_min: a.below_min,
      active: a.active === undefined ? undefined : (a.active ? 1 : 0),
    }, tool),
  },
  {
    name: 'stock_accounting_history',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Historie účtování zásob',
    description: 'Přečte změny způsobu A a B. Po zadání dokladu způsobu A také zápis, revize ocenění a storno. Vyžaduje povolení účetních údajů v integracích firmy.',
    inputSchema: schema({ document_id: int('ID dokladu způsobu A.', { minimum: 1 }) }),
    write: false,
    run: (c, a, tool) => c.get('/stock/reports/accounting-history', { document_id: a.document_id }, tool),
  },
  {
    name: 'stock_accounting_report',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Kontrola účtování zásob',
    description: 'Porovná sklad s deníkem k datu. U způsobu B vrátí pouze způsob a datum. '
      + 'Pro A vyžaduje povolení účetních údajů v integracích firmy a čtení skladu i účetnictví. '
      + 'Prověřte i otevřená pořízení při shodě celkových částek.',
    inputSchema: schema({ date: date('Datum kontroly (RRRR-MM-DD), výchozí dnes.') }),
    write: false,
    run: (c, a, tool) => c.get('/stock/reports/accounting', { date: a.date }, tool),
  },
  {
    name: 'stock_valuation',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Ocenění skladu',
    description:
      'Hodnota zásob k datu — pro otázky „kolik máme uloženo ve skladu". Ocenění '
      + 'ke zpětnému datu se rekonstruuje z pohybů.',
    inputSchema: schema({
      warehouse_id: int('Jen tento sklad.'),
      category_id: int('ID kategorie včetně podkategorií.', { minimum: 1 }),
      date: date('Ocenění k datu (RRRR-MM-DD). Výchozí dnes.'),
    }),
    write: false,
    run: (c, a, tool) => c.get('/stock/reports/valuation', {
      warehouse_id: a.warehouse_id, category_id: a.category_id, date: a.date,
    }, tool),
  },
  {
    name: 'get_product_tracking',
    api: [
      ['GET', '/api/stock/items/{id}/tracking'],
    ],
    title: 'Šarže a sériová čísla zboží',
    description:
      'Režim sledování karty (`none`, `lot` šarže, `serial` sériová čísla), převodní jednotky '
      + 'šarží, aktuální rozpis zásoby po šaržích a sériových číslech včetně expirace a úplná '
      + 'historie jejich pohybů. Odpověď na „ze které šarže jsme to vydali". '
      + 'Klientská role dostane režim, jednotky a aktuální zásobu; historie pohybů je pro ni prázdná.',
    inputSchema: schema({ id: int('ID zboží (skladové karty).') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/stock/items/${seg(a.id)}/tracking`, null, tool),
  },
  {
    name: 'list_stock_locations',
    api: [
      ['GET', '/api/stock/locations'],
    ],
    title: 'Skladové lokace',
    description: 'Lokace (regály, pozice) uvnitř skladů firmy, volitelně jen jednoho skladu.',
    inputSchema: schema({ warehouse_id: int('Jen lokace tohoto skladu.', { minimum: 1 }) }),
    write: false,
    run: (c, a, tool) => c.get('/stock/locations', { warehouse_id: a.warehouse_id }, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Sklad — u dodavatele (nabídky dodavatelů)
  //
  // Odpovídá na „kdo to má, za kolik a kolik kusů" JEŠTĚ NEŽ se cokoli objedná.
  // Katalogová karta nemusí mít jediný skladový pohyb — `on_hand` je pak 0, ne
  // chybějící údaj, takže nabídku lze evidovat i u zboží, které firma nikdy
  // nekupovala.
  //
  // Proti `set_product_vendors` (celá sada dodavatelů jedné karty, chybějící
  // řádek = smazání) je tohle pohled „řádek = nabídka": mění se jedna dvojice
  // zboží × dodavatel a zbytek zůstává, jak byl. Obojí píše do stejných dat.
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'vendor_offers_list',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Nabídky dodavatelů',
    description:
      'Dvojice zboží × dodavatel: nákupní cena a měna, kód u dodavatele, dodací lhůta, '
      + 'množství hlášené dodavatelem, dostupnost, minimální objednávka a balení. '
      + 'Přidává i `on_hand` = kolik má firma sama na skladě, takže se dá rovnou '
      + 'porovnat „naše zásoba vs. co má dodavatel".\n\n'
      + '`stock_qty_updated_at` říká, kdy hlášené množství naposled přišlo. Je to jen '
      + 'informace — množství platí, dokud ho dodavatel nezmění, nic po čase '
      + 'nevyprší.',
    inputSchema: schema({
      stock_item_id: int('Jen nabídky k tomuto zboží.'),
      client_id: int('Jen nabídky tohoto dodavatele (`search_clients` s `role: "vendors"`).'),
      availability_state: str('Filtr na dostupnost u dodavatele.', {
        enum: ['in_stock', 'on_order', 'unavailable', 'unknown'],
      }),
      active: bool('Jen aktivní (true) nebo jen vyřazené (false) nabídky.'),
      preferred: bool('Jen hlavní dodavatele.'),
      query: str('Fulltext přes SKU, název zboží, kód u dodavatele a název dodavatele.'),
      ...WINDOW,
    }),
    write: false,
    run: (c, a, tool) => c.get('/stock/vendor-offers', {
      stock_item_id: a.stock_item_id,
      client_id: a.client_id,
      availability_state: a.availability_state,
      active: a.active === undefined ? undefined : (a.active ? 1 : 0),
      preferred: a.preferred === undefined ? undefined : (a.preferred ? 1 : 0),
      q: a.query,
      limit: a.limit,
      offset: a.offset,
    }, tool),
  },
  {
    name: 'vendor_offer_upsert',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Uložit nabídku dodavatele',
    description:
      'Založí nebo upraví nabídku pro dvojici zboží × dodavatel. Jestli už dvojice '
      + 'existuje, nástroj si zjistí sám — proto „upsert": stejné volání jde použít '
      + 'na první zadání i na pozdější aktualizaci ceníku.\n\n'
      + 'Mění se JEN předaná pole; co nepošleš, zůstane, jak bylo. Vynechané pole '
      + 'tedy neznamená „vynuluj" (to je rozdíl proti `set_product_vendors`, kde '
      + 'chybějící dodavatel ze zboží zmizí).\n\n'
      + '`client_id` musí být karta s příznakem „je dodavatel" (`search_clients` '
      + 's `role: "vendors"`), jinak server vrátí 422. `is_preferred: true` odznačí '
      + 'předchozího hlavního dodavatele téhož zboží — nejvýš jeden na kartu. '
      + 'Po zápisu se přepočítají prodejní ceny, pokud je cenotvorba karty vázaná '
      + 'na nákupní cenu.',
    inputSchema: schema({
      stock_item_id: int('ID zboží (skladové karty).'),
      client_id: int('ID dodavatele — karta odběratele s příznakem „je dodavatel".'),
      vendor_sku: str('Kód zboží u dodavatele.', { maxLength: 80 }),
      purchase_price: num('Nákupní cena bez DPH.', { minimum: 0 }),
      currency_code: str('Měna nákupní ceny (ISO 4217). Výchozí CZK.', { minLength: 3, maxLength: 3 }),
      delivery_days: int('Dodací lhůta ve dnech.', { minimum: 0, maximum: 65535 }),
      stock_qty: num('Množství, které dodavatel hlásí skladem.', { minimum: 0 }),
      availability_state: str('Co dodavatel hlásí o dostupnosti.', {
        enum: ['in_stock', 'on_order', 'unavailable', 'unknown'],
      }),
      min_order_qty: num('Minimální objednací množství.', { exclusiveMinimum: 0 }),
      package_qty: num('Velikost balení — objednávka se na ni zaokrouhluje nahoru.', { exclusiveMinimum: 0 }),
      price_valid_to: date('Do kdy platí ceníková cena (RRRR-MM-DD).'),
      data_source: str('Odkud hodnoty přišly.', { enum: ['manual', 'import', 'feed'] }),
      is_active: bool('Aktivní nabídka. `false` ji skryje, ale historie zůstane.'),
      is_preferred: bool('Hlavní dodavatel zboží. Nejvýš jeden — ostatní se odznačí.'),
      note: str('Poznámka.', { maxLength: 255 }),
    }, ['stock_item_id', 'client_id']),
    write: true,
    run: async (c, a, tool) => {
      const fields = [
        'vendor_sku', 'purchase_price', 'currency_code', 'delivery_days', 'stock_qty',
        'availability_state', 'min_order_qty', 'package_qty', 'price_valid_to',
        'data_source', 'is_active', 'is_preferred', 'note',
      ];
      const existing = await c.get('/stock/vendor-offers', {
        stock_item_id: a.stock_item_id, client_id: a.client_id, limit: 1,
      }, tool);
      const current = existing?.items?.[0] ?? null;
      if (current) {
        return c.patch(`/stock/vendor-offers/${seg(current.id)}`, changed(a, fields), tool);
      }
      return c.post('/stock/vendor-offers', {
        stock_item_id: a.stock_item_id,
        client_id: a.client_id,
        ...changed(a, fields),
      }, tool);
    },
  },
  {
    name: 'vendor_offer_delete',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Smazat nabídku dodavatele',
    description:
      'Odebere nabídku dodavatele u zboží. Většinou stačí `vendor_offer_upsert` '
      + 's `is_active: false` — vyřazená nabídka se nenabízí, ale zůstane dohledatelné, '
      + 'za kolik se kdysi nakupovalo. Mazat má smysl u překlepu, ne u ukončené '
      + 'spolupráce.',
    inputSchema: schema({ id: int('ID nabídky (z `vendor_offers_list`).'), confirm: CONFIRM }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const was = await confirmed(c, a, tool, {
        path: `/stock/vendor-offers/${seg(a.id)}`,
        action: 'Smazat se má nabídka dodavatele',
        label: (row) => `${row?.sku ?? '?'} — ${row?.client_name ?? '?'}`,
      });
      return { deleted: was, result: await c.del(`/stock/vendor-offers/${seg(a.id)}`, tool) };
    },
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Sklad — tři dimenze množství
  //
  // „Kolik toho máme" má tři různé odpovědi a plete se to i lidem, takže je
  // katalog nabízí pohromadě a pojmenovaně:
  //   skladem (on_hand)      — co fyzicky leží ve skladu,
  //   rezervováno (reserved) — kusy, které drží vystavená faktura bez výdejky,
  //   na cestě (in_transit)  — objednané u dodavatele, ještě nedorazilo,
  //   u dodavatele           — co hlásí dodavatel, že má on.
  //
  // Prodat se dá `sellable` = skladem − rezervováno. „Na cestě" se do prodejní
  // dostupnosti ZÁMĚRNĚ nepočítá (zboží u dopravce nelze zákazníkovi vydat),
  // vstupuje až do `available_to_promise`, což je číslo pro plánování nákupu.
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'stock_quantities',
    api: [
      ['GET', '/api/stock/quantities'],
    ],
    title: 'Množství ve třech dimenzích',
    description:
      'Pro každé zboží vrátí `on_hand` (skladem), `reserved` (drží vystavená faktura), '
      + '`sellable` = skladem − rezervováno, `in_transit` (objednáno a na cestě), '
      + '`at_vendor` (co hlásí dodavatelé) a `available_to_promise` = skladem − '
      + 'rezervováno + na cestě. K tomu rozpad po skladech, seznam objednávek, '
      + 'které zboží vezou, a nabídky dodavatelů. Klientská role nedostane seznam '
      + 'zdrojových objednávek ani nabídky dodavatelů.\n\n'
      + 'Zákazníkovi slibuj `sellable`, ne `on_hand` — jinak prodáš kus, který už '
      + 'někdo koupil. `available_to_promise` je interní číslo pro plánování nákupu, '
      + 'protože zahrnuje i to, co teprve dorazí; může vyjít i záporně (prodalo se '
      + 'víc, než je skladem), a to je signál k urgentnímu doobjednání.\n\n'
      + 'Karta bez jediného pohybu vrátí samé nuly, ne chybu — zboží se dá mít '
      + 'v katalogu dřív, než se poprvé nakoupí.',
    inputSchema: schema({
      item_ids: arrayOf('ID zboží. Bez nich projde celý katalog (max 500 karet).', undefined, [], {
        items: { type: 'integer' },
      }),
      warehouse_id: int('Omezit na jeden sklad.'),
    }),
    write: false,
    run: (c, a, tool) => c.get('/stock/quantities', {
      item_ids: Array.isArray(a.item_ids) && a.item_ids.length > 0 ? a.item_ids.join(',') : undefined,
      warehouse_id: a.warehouse_id,
    }, tool),
  },
  {
    name: 'stock_in_transit',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Zboží na cestě',
    description:
      'Kolik kusů je objednáno u dodavatelů a ještě nedorazilo, s rozpadem na konkrétní '
      + 'objednávky (číslo, dodavatel, očekávaný termín) a nejbližší očekávané datum.\n\n'
      + 'Počítá se od stavu, který má firma nastavený (výchozí „odeslaná objednávka"), '
      + 'a odečítá se z něj to, co už na příjemkách dorazilo. Stornovaná příjemka vrátí '
      + 'kusy zpátky na cestu.',
    inputSchema: schema({
      item_ids: arrayOf('ID zboží. Bez nich všechno, co je na cestě.', undefined, [], {
        items: { type: 'integer' },
      }),
      warehouse_id: int('Jen zboží mířící na tento sklad.'),
    }),
    write: false,
    run: (c, a, tool) => c.get('/stock/in-transit', {
      item_ids: Array.isArray(a.item_ids) && a.item_ids.length > 0 ? a.item_ids.join(',') : undefined,
      warehouse_id: a.warehouse_id,
    }, tool),
  },
  {
    name: 'stock_reservations',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Rezervované zboží',
    description:
      'Kusy, které jsou fyzicky skladem, ale drží je vystavená faktura bez zaúčtované '
      + 'výdejky — s rozpadem na konkrétní faktury (číslo, odběratel, množství, datum), '
      + 'aby šlo dohledat, co který kus drží.\n\n'
      + 'Zálohová faktura nerezervuje (není závazek dodat), rozpracovaná a stornovaná '
      + 'taky ne. Firmy, kde výdejka vzniká rovnou při vystavení faktury, tu budou mít '
      + 'trvale nulu — u nich žádné okno mezi závazkem a výdejem není a je to správně.',
    inputSchema: schema({
      item_ids: arrayOf('ID zboží. Bez nich všechny rezervace.', undefined, [], {
        items: { type: 'integer' },
      }),
      warehouse_id: int('Jen rezervace na tomto skladu.'),
    }),
    write: false,
    run: (c, a, tool) => c.get('/stock/reservations', {
      item_ids: Array.isArray(a.item_ids) && a.item_ids.length > 0 ? a.item_ids.join(',') : undefined,
      warehouse_id: a.warehouse_id,
    }, tool),
  },
  {
    name: 'replenishment_suggest',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Co objednat',
    description:
      'Zboží pod minimální zásobou i s návrhem, kolik ho doobjednat:\n\n'
      + '    návrh = minimum × koeficient − skladem + rezervováno − na cestě\n\n'
      + 'Odečtení „na cestě" je celý smysl téhle sestavy: bez něj by se navrhlo '
      + 'doobjednat zboží, které už je objednané, a koupilo by se dvakrát. Rezervace '
      + 'se naopak přičítá — ty kusy sice leží ve skladu, ale jsou fakticky pryč.\n\n'
      + 'Výsledek se zaokrouhlí nahoru na balení preferovaného dodavatele a podlahuje '
      + 'se jeho minimální objednávkou. Návrh můžeš poslat rovnou do '
      + '`purchase_orders_bulk_create`, který ho rozdělí po dodavatelích.',
    inputSchema: schema({
      warehouse_id: int('Počítat zásobu jen na tomto skladu.'),
      below_min: bool('Jen zboží, které je vážně pod minimem (ne to, co jen chybí do cíle).'),
      item_ids: arrayOf('Omezit na konkrétní zboží.', undefined, [], { items: { type: 'integer' } }),
      coefficient: num('Kolikanásobek minima doplňovat. Výchozí 1.', { exclusiveMinimum: 0 }),
      ...WINDOW,
    }),
    write: false,
    run: (c, a, tool) => c.get('/stock/replenishment', {
      warehouse_id: a.warehouse_id,
      below_min: a.below_min === undefined ? undefined : (a.below_min ? 1 : 0),
      item_ids: Array.isArray(a.item_ids) && a.item_ids.length > 0 ? a.item_ids.join(',') : undefined,
      coefficient: a.coefficient,
      limit: a.limit,
      offset: a.offset,
    }, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Sklad — objednávky dodavatelům
  //
  // Objednávka NENÍ účetní doklad: nepřešlo vlastnictví, nevznikl závazek,
  // nic se neúčtuje. Proto je celá agenda zapisovatelná — chyba se opraví
  // v aplikaci a nemá daňovou dohru.
  //
  // Stejně jako u skladových dokladů má dvě fáze: `draft` se dá libovolně
  // měnit i smazat a do „na cestě" nevstupuje, teprve `purchase_orders_send`
  // přidělí číslo OBJ a zboží se začne počítat jako objednané. Nástroje ty
  // fáze schválně nespojují.
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'purchase_orders_list',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Objednávky dodavatelům',
    description:
      'Objednávky vydané dodavatelům s dodavatelem, skladem, termínem, stavem '
      + 'a plněním (objednáno / přijato / zbývá).\n\n'
      + 'Stavy: `draft` (rozpracovaná, nepočítá se na cestě), `sent` (odeslaná), '
      + '`confirmed` (dodavatel potvrdil), `partially_received` (část dorazila), '
      + '`received` (vše dorazilo), `closed` (zbytek už nepřijde), `cancelled`. '
      + 'Pro „co ještě čekáme" použij `open: true`.',
    inputSchema: schema({
      state: str('Jen objednávky v tomto stavu.', {
        enum: ['draft', 'sent', 'confirmed', 'partially_received', 'received', 'closed', 'cancelled'],
      }),
      open: bool('Jen objednávky, ze kterých ještě něco může dorazit.'),
      vendor_id: int('Jen objednávky tomuto dodavateli.'),
      warehouse_id: int('Jen objednávky na tento sklad.'),
      stock_item_id: int('Jen objednávky obsahující tohle zboží.'),
      from: date('Objednávky od tohoto data.'),
      to: date('Objednávky do tohoto data.'),
      expected_to: date('Jen objednávky s očekávaným dodáním do tohoto data.'),
      query: str('Fulltext přes číslo objednávky, referenci dodavatele a název dodavatele.'),
      ...WINDOW,
    }),
    write: false,
    run: (c, a, tool) => c.get('/stock/purchase-orders', {
      state: a.state,
      open: a.open === undefined ? undefined : (a.open ? 1 : 0),
      vendor_id: a.vendor_id,
      warehouse_id: a.warehouse_id,
      stock_item_id: a.stock_item_id,
      from: a.from,
      to: a.to,
      expected_to: a.expected_to,
      q: a.query,
      limit: a.limit,
      offset: a.offset,
    }, tool),
  },
  {
    name: 'purchase_orders_get',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Detail objednávky',
    description:
      'Jedna objednávka včetně řádků a plnění. U každého řádku je `qty_ordered` '
      + '(objednáno), `qty_confirmed` (co potvrdil dodavatel — má přednost), '
      + '`qty_cancelled` (uzavřený nedodaný zbytek), `qty_received` (skutečně přijato '
      + 'podle příjemek) a `qty_remaining` (kolik ještě čekáme). Navíc napárované '
      + 'přijaté faktury a vystavené příjemky.',
    inputSchema: schema({ id: int('ID objednávky.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/stock/purchase-orders/${seg(a.id)}`, null, tool),
  },
  {
    name: 'purchase_orders_create',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Založit objednávku',
    description:
      'Vytvoří objednávku jako ROZPRACOVANOU (draft): číslo zatím nedostane a do '
      + '„na cestě" se nepočítá. Odešli ji až `purchase_orders_send`.\n\n'
      + 'Sklad z hlavičky platí pro všechny řádky, jednotlivý řádek ho může přebít. '
      + 'Řádek bez `stock_item_id` je služba (doprava, balné) — započítá se do ceny, '
      + 'ale ne do skladového plnění.',
    inputSchema: schema({
      vendor_id: int('ID dodavatele (`search_clients` s `role: "vendors"`).'),
      order_date: date('Datum objednávky.'),
      warehouse_id: int('Sklad, kam se má dodat.'),
      currency_id: int('Měna objednávky (`list_currencies`).'),
      expected_date: date('Požadovaný termín dodání.'),
      exchange_rate: num('Orientační kurz. Skutečné ocenění určí až příjemka nebo faktura.', { exclusiveMinimum: 0 }),
      vendor_reference: str('Číslo objednávky u dodavatele.', { maxLength: 50 }),
      note: str('Poznámka pro dodavatele (tiskne se na objednávku).'),
      internal_note: str('Interní poznámka (netiskne se).'),
      lines: arrayOf(
        'Řádky objednávky.',
        {
          stock_item_id: int('ID zboží. Vynech u služby (doprava, balné).'),
          warehouse_id: int('Přebije sklad z hlavičky jen pro tenhle řádek.'),
          description: str('Popis položky. U zboží se doplní z karty.', { maxLength: 500 }),
          vendor_sku: str('Kód položky u dodavatele.', { maxLength: 80 }),
          unit: str('Měrná jednotka.', { maxLength: 20 }),
          qty_ordered: num('Objednané množství.', { exclusiveMinimum: 0 }),
          unit_price: num('Cena za jednotku bez DPH.', { minimum: 0 }),
          vat_rate_id: int('Sazba DPH (jen pro orientační celkovou cenu).'),
          expected_date: date('Termín pro tenhle řádek, liší-li se od hlavičky.'),
          note: str('Poznámka k řádku.', { maxLength: 255 }),
        },
        ['qty_ordered'],
        { minItems: 1 },
      ),
    }, ['vendor_id', 'order_date', 'warehouse_id', 'currency_id', 'lines']),
    write: true,
    run: (c, a, tool) => c.post('/stock/purchase-orders', changed(a, [
      'vendor_id', 'order_date', 'warehouse_id', 'currency_id', 'expected_date',
      'exchange_rate', 'vendor_reference', 'note', 'internal_note', 'lines',
    ]), tool),
  },
  {
    name: 'purchase_orders_update',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Upravit objednávku',
    description:
      'Upraví rozpracovanou objednávku. Vynechaná pole se zachovají. Pokud měníš řádky, '
      + 'načti je přes `purchase_orders_get` a pošli celý seznam. Při změně měny zadej i nový kurz.\n\n'
      + 'Odeslanou objednávku upravit nejde (409): u dodavatele už existuje. '
      + 'Změnu množství zaznamenej přes `purchase_orders_confirm`, nedodaný zbytek '
      + 'přes `purchase_orders_close`.',
    inputSchema: schema({
      id: int('ID rozpracované objednávky.'),
      vendor_id: int('ID dodavatele.'),
      order_date: date('Datum objednávky.'),
      warehouse_id: int('Sklad, kam se má dodat.'),
      currency_id: int('Měna objednávky.'),
      expected_date: date('Požadovaný termín dodání.'),
      exchange_rate: num('Orientační kurz.', { exclusiveMinimum: 0 }),
      vendor_reference: str('Číslo objednávky u dodavatele.', { maxLength: 50 }),
      note: str('Poznámka pro dodavatele.'),
      internal_note: str('Interní poznámka.'),
      lines: arrayOf(
        'ÚPLNÝ seznam řádků po úpravě.',
        {
          stock_item_id: int('ID zboží. Vynech u služby.'),
          warehouse_id: int('Přebije sklad z hlavičky.'),
          description: str('Popis položky.', { maxLength: 500 }),
          vendor_sku: str('Kód u dodavatele.', { maxLength: 80 }),
          unit: str('Měrná jednotka.', { maxLength: 20 }),
          qty_ordered: num('Objednané množství.', { exclusiveMinimum: 0 }),
          unit_price: num('Cena za jednotku bez DPH.', { minimum: 0 }),
          vat_rate_id: int('Sazba DPH.'),
          expected_date: date('Termín pro tenhle řádek.'),
          note: str('Poznámka k řádku.', { maxLength: 255 }),
        },
        ['qty_ordered'],
        { minItems: 1 },
      ),
    }, ['id']),
    write: true,
    run: (c, a, tool) => c.put(`/stock/purchase-orders/${seg(a.id)}`, changed(a, [
      'vendor_id', 'order_date', 'warehouse_id', 'currency_id', 'expected_date',
      'exchange_rate', 'vendor_reference', 'note', 'internal_note', 'lines',
    ]), tool),
  },
  {
    name: 'purchase_orders_send',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Odeslat objednávku',
    description:
      'Přepne rozpracovanou objednávku na odeslanou, přidělí jí číslo z řady OBJ '
      + 'a od té chvíle se její zboží počítá jako „na cestě" — objeví se v '
      + '`stock_in_transit` a přestane se navrhovat v `replenishment_suggest`.\n\n'
      + 'Samotný e-mail dodavateli nástroj neposílá; PDF objednávky je na '
      + '`GET /api/stock/purchase-orders/{id}/pdf`. Opakované volání číslo znovu '
      + 'nepřidělí, jen vrátí objednávku beze změny.',
    inputSchema: schema({ id: int('ID rozpracované objednávky.') }, ['id']),
    write: true,
    run: (c, a, tool) => c.post(`/stock/purchase-orders/${seg(a.id)}/send`, {}, tool),
  },
  {
    name: 'purchase_orders_confirm',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Potvrdit objednávku dodavatelem',
    description:
      'Zaznamená, že dodavatel objednávku potvrdil — volitelně s JINÝM množstvím '
      + 'nebo termínem, než jsme chtěli.\n\n'
      + 'Potvrzené množství (`qty_confirmed`) NAHRAZUJE objednané ve všech dalších '
      + 'výpočtech: „na cestě" i „zbývá přijmout" se od té chvíle počítají z něj. '
      + 'Když dodavatel potvrdil vše beze změny, stačí zavolat nástroj bez řádků.',
    inputSchema: schema({
      id: int('ID odeslané objednávky.'),
      expected_date: date('Termín potvrzený dodavatelem pro celou objednávku.'),
      lines: arrayOf(
        'Řádky, u kterých dodavatel něco změnil. Ostatní zůstanou beze změny.',
        {
          id: int('ID řádku objednávky (z `purchase_orders_get`, NE id zboží).'),
          qty_confirmed: num('Množství potvrzené dodavatelem.', { minimum: 0 }),
          expected_date: date('Termín pro tenhle řádek.'),
        },
        ['id'],
        { minItems: 1 },
      ),
    }, ['id']),
    write: true,
    run: (c, a, tool) => c.post(`/stock/purchase-orders/${seg(a.id)}/confirm`, changed(a, [
      'expected_date', 'lines',
    ]), tool),
  },
  {
    name: 'purchase_orders_close',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Uzavřít nedodaný zbytek',
    description:
      'Uzavře objednávku s tím, že co nedorazilo, už nedorazí: nedodaný zbytek se '
      + 'označí za stornovaný, zmizí z „na cestě" a zboží se zase začne navrhovat '
      + 'k doobjednání.\n\n'
      + 'Tohle je správný krok u částečně dodané objednávky — `purchase_orders_cancel` '
      + 'tam server odmítne, protože přijaté zboží už na skladě leží. Uzavření lze '
      + 'vzít zpět přes `purchase_orders_reopen`.',
    inputSchema: schema({
      id: int('ID objednávky.'),
      reason: str('Proč zbytek nedorazí (uloží se k objednávce).', { maxLength: 255 }),
      confirm: CONFIRM,
    }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const order = await c.get(`/stock/purchase-orders/${seg(a.id)}`, null, tool);
      requireConfirm(
        a,
        'Uzavřít se má nedodaný zbytek objednávky',
        `${order?.order_number ?? `#${a.id}`} (${order?.vendor_name ?? '?'}) — objednáno `
        + `${order?.qty_ordered_total ?? '?'}, přijato ${order?.qty_received_total ?? '?'}, `
        + `neuzavřený zbytek ${order?.qty_remaining_total ?? '?'}`,
      );
      return c.post(`/stock/purchase-orders/${seg(a.id)}/close`, { reason: a.reason }, tool);
    },
  },
  {
    name: 'purchase_orders_cancel',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Stornovat objednávku',
    description:
      'Stornuje objednávku a vyřadí ji z „na cestě". Jde to JEN dokud se z ní nic '
      + 'nepřijalo — jinak server vrátí 409 a je potřeba `purchase_orders_close`, '
      + 'protože přijaté zboží na skladě leží a nesmí ztratit svůj původ.\n\n'
      + 'Rozpracovanou objednávku, která nikdy neodešla, můžeš rovnou smazat přes '
      + '`purchase_orders_delete`.',
    inputSchema: schema({
      id: int('ID objednávky.'),
      reason: str('Důvod storna.', { maxLength: 255 }),
      confirm: CONFIRM,
    }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const order = await c.get(`/stock/purchase-orders/${seg(a.id)}`, null, tool);
      requireConfirm(
        a,
        'Stornovat se má objednávka',
        `${order?.order_number ?? `#${a.id}`} (${order?.vendor_name ?? '?'}) `
        + `za ${order?.total_without_vat ?? '?'} bez DPH`,
      );
      return c.post(`/stock/purchase-orders/${seg(a.id)}/cancel`, { reason: a.reason }, tool);
    },
  },
  {
    name: 'purchase_orders_reopen',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Znovu otevřít objednávku',
    description:
      'Vrátí uzavřenou objednávku zpět mezi živé: vynuluje uzavřený zbytek a stav '
      + 'dopočítá podle toho, co už reálně dorazilo. Zboží se tím vrátí do „na cestě".',
    inputSchema: schema({ id: int('ID uzavřené objednávky.') }, ['id']),
    write: true,
    run: (c, a, tool) => c.post(`/stock/purchase-orders/${seg(a.id)}/reopen`, {}, tool),
  },
  {
    name: 'purchase_orders_delete',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Smazat objednávku',
    description:
      'Smaže objednávku i s řádky. Server to dovolí jen u ROZPRACOVANÉ (draft) '
      + 'objednávky — odeslaná se stornuje přes `purchase_orders_cancel`, ať po ní '
      + 'zůstane stopa.',
    inputSchema: schema({ id: int('ID rozpracované objednávky.'), confirm: CONFIRM }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const was = await confirmed(c, a, tool, {
        path: `/stock/purchase-orders/${seg(a.id)}`,
        action: 'Smazat se má objednávka',
        label: (row) => `${row?.order_number ?? `#${a.id}`} — ${row?.vendor_name ?? '?'}`,
      });
      return { deleted: was, result: await c.del(`/stock/purchase-orders/${seg(a.id)}`, tool) };
    },
  },
  {
    name: 'purchase_orders_receipt',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Příjem z objednávky na sklad',
    description:
      'Založí PŘÍJEMKU z objednávky — jako DRAFT, takže se stavem skladu zatím nic '
      + 'nedělá. Pohyb provede až `post_stock_document` s vráceným `id`, a ten '
      + 'zároveň posune stav objednávky na částečně/plně přijatou.\n\n'
      + 'Bez `lines` se přijme celý zbývající zbytek. Pořizovací cena se bere '
      + 'z napárované přijaté faktury; když ještě nedorazila, použije se cena '
      + 'z objednávky jako ODHAD (odpověď to hlásí v `cost_is_estimate`) — po '
      + 'doručení faktury je pak potřeba ocenění zkontrolovat.\n\n'
      + 'Přijmout víc, než bylo objednáno, server odmítne (409); vědomou nadměrnou '
      + 'dodávku pusť přes `allow_over_delivery`. Objednané množství se tím nikdy '
      + 'nezvyšuje, jen se řádek označí.',
    inputSchema: schema({
      id: int('ID objednávky.'),
      doc_date: date('Datum příjemky.'),
      warehouse_id: int('Sklad příjmu. Výchozí je sklad z objednávky.'),
      description: str('Popis příjemky.', { maxLength: 255 }),
      allow_over_delivery: bool('Přijmout i víc, než bylo objednáno.'),
      lines: arrayOf(
        'Co se přijímá. Bez tohohle pole se přijme celý zbývající zbytek.',
        {
          purchase_order_line_id: int('ID řádku objednávky (z `purchase_orders_get`).'),
          qty: num('Přijímané množství.', { exclusiveMinimum: 0 }),
          unit_cost: num('Pořizovací cena za MJ. Bez ní se použije cena z faktury nebo odhad z objednávky.', { minimum: 0 }),
        },
        ['purchase_order_line_id', 'qty'],
        { minItems: 1 },
      ),
    }, ['id', 'doc_date']),
    write: true,
    run: async (c, a, tool) => {
      let lines = a.lines;
      if (!Array.isArray(lines) || lines.length === 0) {
        const proposal = await c.get(`/stock/purchase-orders/${seg(a.id)}/receipt`, null, tool);
        lines = rows(proposal?.lines ?? [])
          .filter((l) => Number(l?.remaining_qty ?? 0) > 0)
          .map((l) => ({ purchase_order_line_id: l.purchase_order_line_id, qty: Number(l.remaining_qty) }));
        if (lines.length === 0) {
          throw new Error(
            `NEPROVEDENO — z objednávky #${a.id} už není co přijmout. `
            + 'Zkontroluj `purchase_orders_get`, jestli není celá přijatá nebo uzavřená.',
          );
        }
      }
      return c.post(`/stock/purchase-orders/${seg(a.id)}/receipt`, {
        doc_date: a.doc_date,
        warehouse_id: a.warehouse_id,
        description: a.description,
        allow_over_delivery: a.allow_over_delivery,
        lines,
      }, tool);
    },
  },
  {
    name: 'purchase_orders_bulk_create',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Hromadně objednat',
    description:
      'Z plochého seznamu „tohle zboží v tomhle množství" založí objednávky '
      + 'SESKUPENÉ PO DODAVATELÍCH — jedna objednávka na dodavatele. Přesně tak se '
      + 'zpracuje výstup `replenishment_suggest`.\n\n'
      + 'Dodavatel se bere z `vendor_id` u položky, jinak z hlavního dodavatele zboží '
      + '(`vendor_offers_list`). Zboží, které dodavatele nemá, se do žádné objednávky '
      + 'nedostane a vrátí se ve `skipped` — projdi ten seznam, jinak objednáš míň, '
      + 'než sis myslel.\n\n'
      + 'Objednávky vzniknou jako ROZPRACOVANÉ. Do „na cestě" se dostanou až po '
      + '`purchase_orders_send`, které je potřeba zavolat na každou zvlášť.',
    inputSchema: schema({
      order_date: date('Datum objednávek. Výchozí dnešek.'),
      expected_date: date('Požadovaný termín dodání pro všechny.'),
      warehouse_id: int('Sklad dodání. Výchozí je výchozí sklad firmy.'),
      currency_id: int('Měna objednávek. Výchozí je výchozí měna firmy.'),
      note: str('Poznámka pro dodavatele na všechny objednávky.'),
      items: arrayOf(
        'Zboží k objednání.',
        {
          stock_item_id: int('ID zboží.'),
          qty: num('Objednávané množství.', { exclusiveMinimum: 0 }),
          vendor_id: int('Dodavatel. Bez něj se vezme hlavní dodavatel zboží.'),
          warehouse_id: int('Sklad jen pro tuhle položku.'),
          unit_price: num('Nákupní cena bez DPH. Bez ní se vezme z nabídky dodavatele.', { minimum: 0 }),
        },
        ['stock_item_id', 'qty'],
        { minItems: 1 },
      ),
    }, ['items']),
    write: true,
    run: (c, a, tool) => c.post('/stock/purchase-orders/bulk', changed(a, [
      'order_date', 'expected_date', 'warehouse_id', 'currency_id', 'note', 'items',
    ]), tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Sklad — příjemky, výdejky, převodky
  //
  // Doklad má dvě fáze: draft se dá libovolně upravovat i smazat a se stavem
  // skladu nic nedělá, teprve `post_stock_document` pohyb provede. Nástroje ty
  // dvě fáze nespojují schválně — agent má mít možnost doklad připravit
  // a nechat si ho zkontrolovat, než se zásoby pohnou.
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_stock_documents',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Skladové doklady',
    description:
      'Příjemky, výdejky a převodky s filtry na typ, stav, původ, sklad a období.',
    inputSchema: schema({
      doc_type: str('Typ dokladu: `receipt` příjemka, `issue` výdejka, `transfer` převodka.', {
        enum: ['receipt', 'issue', 'transfer'],
      }),
      status: str('Stav: `draft` rozpracovaný, `posted` zaúčtovaný, `reversed` stornovaný.', {
        enum: ['draft', 'posted', 'reversed'],
      }),
      origin: str('Původ dokladu.', {
        enum: ['manual', 'invoice', 'credit_note', 'purchase_invoice', 'inventory', 'purchase_order', 'serial_assignment'],
      }),
      warehouse_id: int('Jen tento sklad.'),
      query: str('Fulltext přes číslo dokladu a popis.'),
      from: date('Od data (RRRR-MM-DD).'),
      to: date('Do data (RRRR-MM-DD).'),
      ...WINDOW,
    }),
    write: false,
    run: (c, a, tool) => c.get('/stock/documents', {
      doc_type: a.doc_type,
      status: a.status,
      origin: a.origin,
      warehouse_id: a.warehouse_id,
      q: a.query,
      from: a.from,
      to: a.to,
      limit: a.limit,
      offset: a.offset,
    }, tool),
  },
  {
    name: 'get_stock_document',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Detail skladového dokladu',
    description: 'Hlavička a řádky jednoho skladového dokladu včetně ocenění.',
    inputSchema: schema({ id: int('ID skladového dokladu.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/stock/documents/${seg(a.id)}`, null, tool),
  },
  {
    name: 'create_stock_document',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Založit skladový doklad',
    description:
      'Založí ROZPRACOVANÝ skladový doklad (draft). Stav zásob se tím ještě NEMĚNÍ — '
      + 'pohyb provede až `post_stock_document`.\n\n'
      + '`receipt` = naskladnění (u řádků zadej `unit_cost`, jinak se zboží naskladní za nulu), '
      + '`issue` = vyskladnění, `transfer` = převod mezi sklady (povinný `warehouse_to_id`).\n\n'
      + 'Tímhle nástrojem dělej jen ruční pohyby. Naskladnění z přijaté faktury má vlastní '
      + 'cestu v aplikaci, která doklad naváže na fakturu a převezme z ní ceny.',
    inputSchema: schema({
      doc_type: str('Typ dokladu: `receipt` příjemka, `issue` výdejka, `transfer` převodka.', {
        enum: ['receipt', 'issue', 'transfer'],
      }),
      doc_date: date('Datum dokladu (RRRR-MM-DD).'),
      description: str('Popis dokladu — proč pohyb vzniká.', { maxLength: 255 }),
      warehouse_id: int('ID skladu. U převodky sklad, ze kterého se vydává.'),
      warehouse_to_id: int('ID cílového skladu. Povinné a jen u převodky (`transfer`).'),
      partner_name: str('Protistrana (dodavatel, odběratel) pro tisk dokladu.'),
      lines: STOCK_DOC_LINES,
    }, ['doc_type', 'doc_date', 'description', 'warehouse_id', 'lines']),
    write: true,
    run: (c, a, tool) => c.post('/stock/documents', {
      ...changed(a, ['doc_type', 'doc_date', 'description', 'warehouse_id', 'warehouse_to_id', 'partner_name', 'lines']),
      origin: 'manual',
    }, tool),
  },
  {
    name: 'update_stock_document',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Upravit skladový doklad',
    description:
      'Přepíše rozpracovaný doklad. Zaúčtovaný ani stornovaný doklad upravit NEJDE (422) — '
      + 'tam se chyba řeší stornem přes `reverse_stock_document`.\n\n'
      + 'Pokud předáš `lines`, použij celý výsledný seznam. U stávajících řádků zadej jejich `id` z `get_stock_document`. '
      + 'Vynechaná pole těchto řádků se převezmou z detailu. Řádky se zdrojovou vazbou nebo alokací musí zůstat v seznamu se svým ID.',
    inputSchema: schema({
      id: int('ID skladového dokladu (musí být ve stavu `draft`).'),
      doc_date: date('Datum dokladu (RRRR-MM-DD).'),
      description: str('Popis dokladu.', { maxLength: 255 }),
      warehouse_id: int('ID skladu.'),
      warehouse_to_id: int('ID cílového skladu u převodky.'),
      partner_name: str('Protistrana.'),
      lines: {
        ...STOCK_DOC_LINES,
        items: {
          ...STOCK_DOC_LINES.items,
          properties: {
            id: int('ID stávajícího řádku z detailu skladového dokladu. U nového řádku vynechte.', { minimum: 1 }),
            ...STOCK_DOC_LINES.items.properties,
          },
        },
      },
    }, ['id']),
    write: true,
    run: async (c, a, tool) => {
      const path = `/stock/documents/${seg(a.id)}`;
      const body = changed(a, ['doc_date', 'description', 'warehouse_id', 'warehouse_to_id', 'partner_name']);
      if (a.lines !== undefined) {
        const current = await c.get(path, null, tool);
        body.lines = mergeStockDocumentLines(current.lines, a.lines);
      }
      return c.put(path, body, tool);
    },
  },
  {
    name: 'post_stock_document',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Zaúčtovat skladový doklad',
    description:
      'Provede pohyb: naskladní, vyskladní, nebo převede zboží, přidělí dokladu číslo '
      + 'a uzamkne ho. TEPRVE TÍMHLE KROKEM SE MĚNÍ STAV SKLADU.\n\n'
      + 'Zaúčtovaný doklad už nejde upravit ani smazat, jen stornovat protidokladem. '
      + 'Pouštěj to až po odsouhlasení uživatelem.\n\n'
      + 'Server odmítne (409) pohyb do minusu, sklad s rozběhnutou inventurou a uzavřené '
      + 'účetní období. Opakované zavolání na už zaúčtovaném dokladu nic nezmění.',
    inputSchema: schema({ id: int('ID rozpracovaného skladového dokladu.') }, ['id']),
    write: true,
    run: (c, a, tool) => c.post(`/stock/documents/${seg(a.id)}/post`, {}, tool),
  },
  {
    name: 'reverse_stock_document',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Stornovat skladový doklad',
    description:
      'Vystaví ke zaúčtovanému dokladu opačný protidoklad v původních cenách a rovnou ho '
      + 'zaúčtuje; původní doklad se označí jako stornovaný. Hodnotově je to neutrální, '
      + 'ale ve skladové knize zůstanou oba doklady — storno se nedá vzít zpět.\n\n'
      + 'Storno příjemky, po které se už vydávalo a sklad by šel do minusu, server odmítne (409).',
    inputSchema: schema({
      id: int('ID zaúčtovaného skladového dokladu.'),
      reason: str('Důvod storna — propíše se do popisu protidokladu.'),
      confirm: CONFIRM,
    }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const was = await confirmed(c, a, tool, {
        path: `/stock/documents/${seg(a.id)}`,
        action: 'Stornovat se má skladový doklad',
        label: (row) => `${nameOf(row, a.id)} ze dne ${row?.doc_date ?? '?'} (stav ${row?.status ?? '?'})`,
      });
      const result = await c.post(`/stock/documents/${seg(a.id)}/reverse`, { reason: a.reason }, tool);
      return { reversed: was, result };
    },
  },
  {
    name: 'delete_stock_document',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Smazat skladový doklad',
    description:
      'Smaže ROZPRACOVANÝ doklad. Zaúčtovaný doklad smazat nejde (422) — na ten je '
      + '`reverse_stock_document`.',
    inputSchema: schema({ id: int('ID skladového dokladu ve stavu `draft`.'), confirm: CONFIRM }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const was = await confirmed(c, a, tool, {
        path: `/stock/documents/${seg(a.id)}`,
        action: 'Smazat se má rozpracovaný skladový doklad',
        label: (row) => `${nameOf(row, a.id)} ze dne ${row?.doc_date ?? '?'} (stav ${row?.status ?? '?'})`,
      });
      return { deleted: was, result: await c.del(`/stock/documents/${seg(a.id)}`, tool) };
    },
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Sklad — inventury
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_stock_takes',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Seznam inventur',
    description: 'Inventury s filtrem na sklad a fázi (rozpracovaná / připravuje se / počítá se / uzavřená).',
    inputSchema: schema({
      warehouse_id: int('Jen tento sklad.'),
      status: str('Fáze inventury. `draft` rozpracovaná, `preparing` připravuje se, `counting` probíhá počítání, `closed` uzavřená.', {
        enum: ['draft', 'preparing', 'counting', 'closed'],
      }),
    }),
    write: false,
    run: (c, a, tool) => c.get('/stock/takes', {
      warehouse_id: a.warehouse_id, status: a.status,
    }, tool),
  },
  {
    name: 'get_stock_take',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Detail inventury',
    description:
      'Inventura i s řádky: očekávané množství, napočítané množství a rozdíl. '
      + 'Řádky s `counted_qty: null` ještě nikdo nespočítal a při uzavření se přeskočí.',
    inputSchema: schema({ id: int('ID inventury.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/stock/takes/${seg(a.id)}`, null, tool),
  },
  {
    name: 'create_stock_take',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Založit inventuru',
    description:
      'Založí rozpracovanou inventuru skladu. Odpovědné osoby jsou povinné, protože '
      + 'se tisknou na inventurní soupis — vyplň skutečná jména, ne zástupný text.\n\n'
      + 'Na jednom skladu smí být rozpracovaná jen jedna inventura (jinak 409). '
      + 'Se stavem zásob to zatím nic nedělá.',
    inputSchema: schema({
      warehouse_id: int('ID inventarizovaného skladu.'),
      take_date: date('Datum inventury (RRRR-MM-DD).'),
      counting_method: str('Způsob zjištění: `physical_count` přepočtení, `measurement` přeměření, '
        + '`weighing` převážení, `other` jiný.', {
        enum: ['physical_count', 'measurement', 'weighing', 'other'],
      }),
      responsible_count_name: str('Jméno osoby odpovědné za zjištění skutečného stavu.', { maxLength: 255 }),
      responsible_inventory_name: str('Jméno osoby odpovědné za inventarizaci.', { maxLength: 255 }),
      note: str('Poznámka.'),
    }, ['warehouse_id', 'take_date', 'counting_method', 'responsible_count_name', 'responsible_inventory_name']),
    write: true,
    run: (c, a, tool) => c.post('/stock/takes', changed(a, [
      'warehouse_id', 'take_date', 'counting_method',
      'responsible_count_name', 'responsible_inventory_name', 'note',
    ]), tool),
  },
  {
    name: 'start_stock_take',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Spustit inventuru',
    description:
      'Přepne inventuru do fáze počítání a udělá snímek očekávaných stavů všech aktivních '
      + 'karet skladu. Od té chvíle je sklad ZABLOKOVANÝ pro zaúčtování skladových dokladů, '
      + 'dokud se inventura neuzavře — spouštěj to až ve chvíli, kdy se opravdu počítá.',
    inputSchema: schema({ id: int('ID inventury ve stavu `draft`.') }, ['id']),
    write: true,
    run: (c, a, tool) => c.post(`/stock/takes/${seg(a.id)}/start`, {}, tool),
  },
  {
    name: 'set_stock_take_counts',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Zapsat napočítané množství',
    description:
      'Zapíše skutečně napočítané množství na řádky inventury. Jde to jen ve fázi počítání.\n\n'
      + 'Řádky se adresují svým `id` z `get_stock_take` (NE id zboží). Posílej jen řádky, '
      + 'které se mají změnit — ostatní zůstanou, jak byly. `counted_qty: null` znamená '
      + '„nepočítáno" a při uzavření se takový řádek přeskočí.',
    inputSchema: schema({
      id: int('ID inventury ve fázi `counting`.'),
      lines: arrayOf(
        'Řádky inventury, které se mají zapsat.',
        {
          line_id: int('ID řádku inventury z `get_stock_take`.'),
          counted_qty: num('Napočítané množství. Vynecháním ponecháš uložený počet, hodnotou null jej smažeš.', { type: ['number', 'null'], minimum: 0 }),
          surplus_unit_cost: num('Reprodukční pořizovací cena za MJ přebytku. Vynecháním ponecháš uloženou cenu, hodnotou null ji smažeš.', { type: ['number', 'null'], minimum: 0 }),
        },
        ['line_id'],
        { minItems: 1 },
      ),
    }, ['id', 'lines']),
    write: true,
    run: (c, a, tool) => c.put(`/stock/takes/${seg(a.id)}`, {
      lines: a.lines.map((l) => ({
        id: l.line_id,
        ...changed(l, ['counted_qty', 'surplus_unit_cost']),
      })),
    }, tool),
  },
  {
    name: 'close_stock_take',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Uzavřít inventuru',
    description:
      'Uzavře inventuru: spočítá rozdíly proti očekávání a vygeneruje rozdílové skladové '
      + 'doklady — souhrnnou příjemku na přebytky a výdejku na manka. Doklady se rovnou '
      + 'zaúčtují, takže SE TÍM MĚNÍ STAV SKLADU a vzniká účetní dopad.\n\n'
      + 'Nevratné a s daňovou dohrou (manko a přebytek se vypořádávají v účetnictví), '
      + 'takže před uzavřením ověř přes `get_stock_take`, že jsou opravdu všechny řádky '
      + 'spočítané — nespočítané se tiše přeskočí — a nech si krok potvrdit uživatelem.',
    inputSchema: schema({ id: int('ID inventury ve fázi `counting`.'), confirm: CONFIRM }, ['id']),
    write: true,
    destructive: true,
    run: async (c, a, tool) => {
      const take = await c.get(`/stock/takes/${seg(a.id)}`, null, tool);
      const lines = rows(take?.lines ?? take);
      const uncounted = lines.filter((l) => l?.counted_qty === null || l?.counted_qty === undefined).length;
      requireConfirm(
        a,
        'Uzavřít se má inventura',
        `#${a.id} na skladu ${take?.warehouse_name ?? take?.warehouse_id ?? '?'} `
        + `ze dne ${take?.take_date ?? '?'} — ${lines.length} řádků, z toho ${uncounted} nespočítaných`,
      );
      return c.post(`/stock/takes/${seg(a.id)}/close`, {}, tool);
    },
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Sklad — prodejní objednávky a cyklické inventury (jen čtení)
  //
  // Potvrzení, storno a fakturace prodejní objednávky hýbou rezervacemi
  // i doklady, uzavření cyklické inventury rovnou zaúčtuje rozdíly. Zápisové
  // kroky proto zůstávají v aplikaci; asistent tu jen odpovídá na „co čeká".
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_sales_orders',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Prodejní objednávky',
    description:
      'Objednávky odběratelů s odděleným obchodním, platebním a expedičním stavem. '
      + '`shortage: true` vrátí jen objednávky, na které nestačí zásoba.',
    inputSchema: schema({
      query: str('Číslo objednávky, název odběratele nebo externí ID (např. z e-shopu).'),
      commercial_status: str('Obchodní stav.', { enum: ['draft', 'confirmed', 'cancelled', 'completed'] }),
      payment_status: str('Stav platby.', {
        enum: ['unpaid', 'authorized', 'partially_paid', 'paid', 'refunded', 'partially_refunded'],
      }),
      fulfillment_status: str('Stav expedice.', {
        enum: ['unfulfilled', 'partially_reserved', 'reserved', 'partially_fulfilled', 'fulfilled', 'cancelled'],
      }),
      shortage: bool('Jen objednávky s nedostatkem zásoby.'),
      ...WINDOW,
    }),
    write: false,
    run: (c, a, tool) => c.get('/stock/sales-orders', {
      q: a.query,
      commercial_status: a.commercial_status,
      payment_status: a.payment_status,
      fulfillment_status: a.fulfillment_status,
      shortage: a.shortage,
      limit: a.limit,
      offset: a.offset,
    }, tool),
  },
  {
    name: 'get_sales_order',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Detail prodejní objednávky',
    description: 'Objednávka i s řádky (neměnné snapshoty ceny a názvu) a zbývajícími rezervacemi zásoby.',
    inputSchema: schema({ id: int('ID prodejní objednávky.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/stock/sales-orders/${seg(a.id)}`, null, tool),
  },
  {
    name: 'sales_order_shortages',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Objednávky čekající na zboží',
    description:
      'Fronta řádků prodejních objednávek, na které chybí zásoba — od nejstarší. '
      + 'Podklad pro doobjednání (`replenishment_suggest`).',
    inputSchema: schema({ limit: int('Nejvýš řádků (1–500, výchozí 200).', { minimum: 1, maximum: 500 }) }),
    write: false,
    run: (c, a, tool) => c.get('/stock/sales-orders/shortages', { limit: a.limit }, tool),
  },
  {
    name: 'list_cycle_counts',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Cyklické inventury',
    description:
      'Poslední průběžné (cyklické) inventury části skladu se stavem přípravy. '
      + 'Klasické roční inventury vrací `list_stock_takes`.',
    inputSchema: schema(),
    write: false,
    run: (c, _a, tool) => c.get('/stock/cycle-counts', null, tool),
  },
  {
    name: 'get_cycle_count',
    api: false,
    apiReason: NOT_IN_CLIENT_CATALOG,
    title: 'Detail cyklické inventury',
    description: 'Stav přípravy, okamžik uzamčení stavu (cutoff) a řádky s očekávaným a napočítaným množstvím.',
    inputSchema: schema({ id: int('ID cyklické inventury.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/stock/cycle-counts/${seg(a.id)}`, null, tool),
  },

  // ──────────────────────────────────────────────────────────────────────────
  // Ceník služeb (jen čtení)
  //
  // Ceník je určený firmám BEZ skladového modulu — služby a paušály s cenami po
  // měnách a individuálními cenami zákazníků. Se zapnutým skladem ho server
  // vypíná (409 `price_list_unavailable`) a ceny drží skladové karty. Správu
  // ceníku dělá administrátor v aplikaci.
  // ──────────────────────────────────────────────────────────────────────────
  {
    name: 'list_price_list_items',
    api: [
      ['GET', '/api/price-list-items'],
    ],
    title: 'Ceník služeb',
    description:
      'Položky ceníku s cenami po měnách. Se zadanou měnou (`currency`) vrátí jen položky '
      + 'použitelné v té měně a u každé doplní `resolved_price` — výslednou cenu včetně '
      + 'individuální ceny odběratele (`client_id`) a případného přepočtu kurzem.',
    inputSchema: schema({
      query: str('Kód, název nebo popis položky.'),
      include_archived: bool('Zahrnout i archivované položky.'),
      prices_include_vat: bool('Jen položky s cenami včetně DPH (true), nebo bez DPH (false).'),
      currency: str('ISO kód měny — zapne vyhodnocení ceny.', { minLength: 3, maxLength: 3 }),
      client_id: int('Odběratel pro individuální ceny (jen spolu s `currency`).', { minimum: 1 }),
      rate_date: date('Datum kurzu pro přepočet z jiné měny. Výchozí dnes.'),
      page: int('Stránka, od 1.', { minimum: 1 }),
      per_page: int('Počet položek na stránku (1–200, výchozí 50).', { minimum: 1, maximum: 200 }),
    }),
    write: false,
    run: (c, a, tool) => c.get('/price-list-items', {
      q: a.query,
      include_archived: a.include_archived,
      prices_include_vat: a.prices_include_vat === undefined ? undefined : (a.prices_include_vat ? 1 : 0),
      currency: a.currency,
      client_id: a.client_id,
      rate_date: a.rate_date,
      page: a.page,
      per_page: a.per_page,
    }, tool),
  },
  {
    name: 'get_price_list_item',
    api: [
      ['GET', '/api/price-list-items/{id}'],
    ],
    title: 'Detail položky ceníku',
    description:
      'Položka ceníku s cenami po měnách, individuálními cenami zákazníků '
      + '(`customer_overrides`) a použitím v šablonách pravidelné fakturace (`usage`).',
    inputSchema: schema({ id: int('ID položky ceníku.') }, ['id']),
    write: false,
    run: (c, a, tool) => c.get(`/price-list-items/${seg(a.id)}`, null, tool),
  },
  {
    name: 'resolve_price_list_item',
    api: [
      ['GET', '/api/price-list-items/{id}/resolve'],
    ],
    title: 'Cena položky ceníku pro odběratele',
    description:
      'Výsledná jednotková cena jedné položky ceníku v měně dokladu: individuální cena '
      + 'odběratele → explicitní cena v měně → přepočet základní ceny kurzem k datu. Zdroj '
      + 'říká `catalog_price_source`. Když cenu určit nejde (archivovaná položka, jiný režim '
      + 'DPH, chybí kurz), server vrátí 409 s konkrétním kódem.',
    inputSchema: schema({
      id: int('ID položky ceníku.'),
      currency_id: int('ID měny dokladu (`list_currencies`).', { minimum: 1 }),
      client_id: int('ID odběratele; bez něj ceníková cena.', { minimum: 1 }),
      prices_include_vat: bool('Doklad je v cenách včetně DPH. Musí odpovídat režimu položky.'),
      rate_date: date('Datum kurzu. Výchozí dnes.'),
    }, ['id', 'currency_id']),
    write: false,
    run: (c, a, tool) => c.get(`/price-list-items/${seg(a.id)}/resolve`, {
      currency_id: a.currency_id,
      client_id: a.client_id,
      prices_include_vat: a.prices_include_vat,
      rate_date: a.rate_date,
    }, tool),
  },
];

export const TOOLS_BY_NAME = new Map(TOOLS.map((t) => [t.name, t]));
