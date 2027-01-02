/**
 * Jediné místo, které ví, jak spolu souvisí agendy: ze zapisujícího API požadavku
 * odvodí dotčená data a pro adresu okna pozná, zda je změna zajímá a jak se smí obnovit.
 *
 * Mapa je záměrně hrubá (agendy, ne konkrétní záznamy). Faktura se váže na proformu,
 * dobropis nebo úhradu jiného dokladu, takže shoda podle id by obnovu občas vynechala.
 * Skrytá okna se obnovují až při zobrazení, takže hrubost nestojí skoro nic.
 */
export type DataArea =
  | 'sales' | 'quotes' | 'purchases' | 'recurring' | 'clients' | 'projects' | 'crm'
  | 'bank' | 'cash' | 'eet' | 'ledger' | 'assets' | 'other-items' | 'tax'
  | 'stock' | 'eshop' | 'documents' | 'messages' | 'payroll' | 'property' | 'logbook' | 'settings'

export type AreaSet = readonly DataArea[] | 'all'

/**
 * `auto` = stránka jen zobrazuje data, smí se znovu načíst sama.
 * `manual` = formulář, průvodce nebo výsledek akce drží stav, který nejde z adresy obnovit.
 * Okno dostane jen značku a o obnově rozhodne uživatel.
 */
export type WindowRefreshMode = 'auto' | 'manual'

export interface WindowDataProfile {
  reads: AreaSet
  mode: WindowRefreshMode
}

/** Co se kromě zapsané agendy změní. Jen jedna úroveň: tranzitivně by souviselo všechno se vším. */
const EFFECTS: Record<DataArea, readonly DataArea[]> = {
  sales: ['clients', 'ledger', 'bank', 'cash', 'stock', 'projects', 'recurring', 'documents', 'tax', 'eet'],
  quotes: [],
  purchases: ['clients', 'ledger', 'bank', 'cash', 'stock', 'projects', 'documents', 'tax'],
  recurring: ['sales', 'clients'],
  clients: ['sales', 'purchases', 'recurring', 'crm', 'projects', 'bank'],
  projects: ['sales', 'purchases', 'ledger'],
  crm: ['clients'],
  bank: ['sales', 'purchases', 'clients', 'cash', 'ledger', 'other-items', 'payroll', 'property', 'tax'],
  cash: ['sales', 'purchases', 'clients', 'ledger', 'eet', 'tax'],
  eet: ['sales', 'cash'],
  ledger: ['sales', 'purchases', 'bank', 'cash', 'assets', 'other-items', 'payroll', 'stock', 'property', 'tax'],
  assets: ['ledger', 'tax'],
  'other-items': ['ledger', 'bank', 'tax'],
  tax: [],
  stock: ['sales', 'purchases', 'ledger', 'eshop'],
  eshop: ['stock', 'sales'],
  documents: ['sales', 'purchases', 'other-items'],
  messages: [],
  payroll: ['ledger', 'bank', 'tax'],
  property: ['ledger', 'bank', 'sales', 'tax'],
  logbook: ['tax'],
  settings: [],
}

/** Zapisující metodou se volají i výpočty, které nic nemění. */
const NON_WRITE = /(?:^|[/-])(?:preview|dry-run|quote|test|lookup|estimate)(?:[/-]|$)|\/exports?$/

/**
 * Cesta, agendy, kam patří, a volitelně další agendy, které zápis na ní změní nad rámec EFFECTS.
 * První shoda vyhrává, konkrétnější cesty proto stojí před obecnými.
 */
const MUTATION_RULES: readonly (readonly [RegExp, AreaSet, (readonly DataArea[])?])[] = [
  [/^\/(?:auth|user|license|mcp|ai|instance-admin|whats-new)(?:\/|$)/, []],
  [/^\/accounting\/cash-/, ['cash']],
  [/^\/accounting\/(?:small-)?assets(?:\/|$)/, ['assets']],
  [/^\/accounting\/other-items(?:\/|$)/, ['other-items']],
  [/^\/accounting\/payroll(?:\/|$)/, ['payroll']],
  [/^\/accounting\/(?:bank-|gopay)/, ['bank', 'ledger']],
  [/^\/(?:accounting|tax-evidence)(?:\/|$)/, ['ledger']],
  [/^\/invoices(?:\/|$)/, ['sales']],
  [/^\/sales-quotes\/\d+\/invoice$/, ['quotes', 'sales']],
  [/^\/sales-quotes\/\d+\/order$/, ['quotes', 'stock']],
  [/^\/sales-quotes(?:\/|$)/, ['quotes']],
  [/^\/recurring(?:\/|$)/, ['recurring']],
  [/^\/purchase-approval-workflow\/settings$/, ['settings', 'purchases']],
  [/^\/procurement\/(?:settings|budgets)$/, ['settings', 'purchases']],
  [/^\/procurement(?:\/|$)/, ['purchases']],
  [/^\/(?:portal\/)?purchase-invoice(?:s|-submissions|-approvals)(?:\/|$)/, ['purchases']],
  [/^\/clients(?:\/|$)/, ['clients']],
  [/^\/projects(?:\/|$)/, ['projects']],
  [/^\/work-report-billing-templates(?:\/|$)/, ['projects']],
  [/^\/crm(?:\/|$)/, ['crm']],
  [/^\/(?:bank|bank-statements|bank-transactions|bank-match-suggestions|payment-cards|credit-cards)(?:\/|$)/, ['bank']],
  [/^\/cash(?:\/|$)/, ['cash']],
  [/^\/eet(?:\/|$)/, ['eet']],
  [/^\/stock\/reports\//, []],
  [/^\/(?:stock|price-list-items)(?:\/|$)/, ['stock']],
  [/^\/(?:eshop|catalog)(?:\/|$)/, ['eshop']],
  [/^\/document-messages\/\d+\/attachments\/\d+\/intake$/, ['documents']],
  [/^\/document-messages(?:\/|$)/, ['messages']],
  [/^\/(?:portal\/)?(?:documents|document-folders|document-requests|document-collections|scan-attach|attachment-checks)(?:\/|$)/, ['documents']],
  [/^\/payroll\/taxpayer-declarations\/(?:pdf|zip)$/, []],
  [/^\/payroll(?:\/|$)/, ['payroll']],
  [/^\/property(?:\/|$)/, ['property']],
  [/^\/logbook(?:\/|$)/, ['logbook']],
  [/^\/(?:tax|tax-return|reports)(?:\/|$)/, ['tax']],
  // Plátcovství DPH a údaje firmy mění výpočet daní a výkazů.
  [/^\/settings\/(?:supplier|vat-status-history)(?:\/|$)/, ['settings'], ['tax']],
  [/^\/(?:settings|suppliers|admin|codebooks|vat-classifications|revenue-categories|expense-categories)(?:\/|$)/, ['settings']],
]

const LEDGER_READ: readonly DataArea[] = ['ledger']
// Výkazy a daně počítají i z nastavení firmy (plátcovství DPH, periodicita, typ poplatníka).
const REPORT_READ: readonly DataArea[] = ['sales', 'purchases', 'ledger', 'tax', 'settings']
// Daňová evidence: peněžní deník a odhad daně počítá server z deníku, daňového profilu
// (`/tax/profile`, oblast tax) a nastavení firmy (plátcovství DPH, typ poplatníka).
const TAX_EVIDENCE_READ: readonly DataArea[] = ['ledger', 'tax', 'settings']
const NOTHING: readonly DataArea[] = []

type RouteRule = readonly [RegExp, AreaSet, WindowRefreshMode?]

/** Cesty bez úvodního lomítka a dotazu. První shoda vyhrává. */
const ROUTE_RULES: readonly RouteRule[] = [
  // Nový záznam ještě nečetl data žádného záznamu, načtené číselníky obnoví až nová stránka.
  [/(?:^|\/)new$/, NOTHING, 'manual'],
  [/^$/, 'all'],
  [/^invoices\/(?:export|import|ai-import)$/, NOTHING, 'manual'],
  [/^invoices\/\d+\/edit$/, ['sales', 'clients', 'assets', 'settings'], 'manual'],
  [/^invoices(?:\/\d+)?$/, ['sales']],
  [/^sales-quotes\/\d+$/, ['quotes', 'sales', 'clients', 'projects'], 'manual'],
  [/^sales-quotes$/, ['quotes', 'sales']],
  // Kandidáti příkazu k úhradě jsou i ostatní závazky, DPH a zálohy na daň a vratky dobropisů.
  [/^purchase-invoices\/payment-orders$/, ['purchases', 'other-items', 'tax', 'sales'], 'manual'],
  [/^purchase-invoices\/(?:export|import|ai-import|renumber)$/, ['purchases'], 'manual'],
  [/^purchase-invoices\/\d+\/edit$/, ['purchases', 'clients', 'settings'], 'manual'],
  [/^purchase-invoices(?:\/\d+|\/incoming|\/email)?$/, ['purchases']],
  [/^purchase-approvals$/, ['purchases', 'messages', 'documents', 'stock']],
  [/^purchase\/procurement\/\d+\/edit$/, ['purchases', 'clients', 'settings'], 'manual'],
  [/^purchase\/procurement(?:\/\d+)?$/, ['purchases', 'stock', 'settings', 'clients', 'bank', 'documents']],
  [/^recurring\/\d+\/edit$/, ['recurring', 'clients', 'stock', 'settings'], 'manual'],
  [/^recurring(?:\/\d+)?$/, ['recurring']],
  [/^clients\/\d+\/edit$/, ['clients'], 'manual'],
  [/^clients\/\d+$/, ['clients', 'quotes', 'documents']],
  [/^clients$/, ['clients']],
  [/^projects\/\d+\/edit$/, ['projects'], 'manual'],
  // Ekonomiku zakázky počítá server z dokladů, deníku a pokladny (ProjectProfitService).
  [/^projects\/\d+$/, ['projects', 'sales', 'purchases', 'ledger', 'cash', 'documents']],
  [/^projects$/, ['projects']],
  [/^other-items\/\d+\/edit$/, ['other-items'], 'manual'],
  [/^other-items(?:\/\d+)?$/, ['other-items']],
  [/^documents\/messages$/, ['messages'], 'manual'],
  [/^documents\/collection$/, ['documents', 'purchases'], 'manual'],
  [/^documents\/scan-attach$/, ['documents'], 'manual'],
  [/^(?:documents(?:\/\d+)?|document-requests)$/, ['documents']],
  [/^crm$/, ['crm', 'clients']],
  // Stránka banky vkládá i správu účtů, která čte nastavení firmy a měny.
  [/^(?:bank|gopay|payment-cards|credit-cards)(?:\/\d+)?$/, ['bank', 'cash', 'settings']],
  [/^eet\/settings$/, ['settings', 'eet', 'cash', 'stock'], 'manual'],
  [/^eet\/records/, ['eet']],
  [/^accounting\/cash\/\d+\/edit$/, ['cash', 'documents'], 'manual'],
  [/^accounting\/assets\/\d+\/edit$/, ['assets'], 'manual'],
  [/^accounting\/internal-documents\/\d+\/edit$/, ['ledger', 'documents'], 'manual'],
  [/^accounting\/cash(?:\/|$)/, ['cash']],
  [/^accounting\/internal-documents\/\d+$/, ['ledger', 'documents']],
  [/^accounting\/(?:small-)?assets(?:\/|$)/, ['assets']],
  [/^accounting\/(?:journal|account-statement|general-ledger|trial-balance|balance-sheet|balance-inventory|income-statement|income-statement-by-function|saldo|offsets|monthly-report|monthly-check|document-completeness|manual-posting-queue|transition-report|dimension-profit|reports|archive|internal-documents)(?:\/|$)/, LEDGER_READ],
  [/^accounting\/accruals(?:\/\d+)?$/, LEDGER_READ],
  // Balíček uzávěrky a DPPO neziskové organizace čtou přiznání (`/reports`, `/tax-return`).
  [/^accounting\/(?:periods\/\d+\/closing-package|nonprofit-dppo)(?:\/|$)/, ['ledger', 'tax', 'settings'], 'manual'],
  [/^accounting(?:\/|$)/, LEDGER_READ, 'manual'],
  [/^tax-evidence\/(?:cash-journal|tax-estimate)$/, TAX_EVIDENCE_READ],
  [/^tax-evidence\/receivables-payables$/, LEDGER_READ],
  // Pravidla výdajů a banky se zapisují přes `/accounting/expense-rules` a `/tax-evidence/bank-rules` (ledger).
  [/^tax-evidence\/(?:expense-rules|bank-rules)$/, ['ledger', 'settings'], 'manual'],
  [/^tax-evidence(?:\/|$)/, ['settings'], 'manual'],
  [/^(?:stats|purchase-stats|group-stats|dimension-stats)$/, REPORT_READ],
  [/^reports\/(?:dph-book|vat-by-dimension|cnb-rate-audit|invoice-series-completeness)$/, REPORT_READ],
  // Evidence úpravy odpočtu (§ 78a) vyhledává karty majetku.
  [/^reports\/vat-corrections$/, [...REPORT_READ, 'assets'], 'manual'],
  [/^reports(?:\/|$)/, REPORT_READ, 'manual'],
  [/^tax$/, REPORT_READ],
  [/^stock\/reports$/, ['stock', 'tax']],
  [/^stock\/(?:documents|items|sales-orders|purchase-orders|takes)$/, ['stock']],
  [/^stock(?:\/|$)/, ['stock'], 'manual'],
  [/^eshop(?:\/|$)/, ['eshop', 'stock'], 'manual'],
  // Podání mezd vkládá archiv podání (`/reports/submissions`) a nastavení datové schránky.
  [/^payroll\/submissions(?:\/|$)/, ['payroll', 'tax', 'settings', 'documents'], 'manual'],
  [/^payroll(?:\/|$)/, ['payroll', 'settings'], 'manual'],
  [/^property(?:\/|$)/, ['property'], 'manual'],
  // Tankování se páruje s přijatými a pokladními doklady, pokladní doklad ho umí i založit.
  [/^logbook$/, ['logbook', 'purchases', 'cash'], 'manual'],
  [/^admin\/databox$/, 'all'],
  [/^admin\/approvals$/, ['purchases', 'settings']],
  [/^admin\/price-list(?:\/|$)/, ['stock', 'settings'], 'manual'],
  [/^admin\/settings$/, ['settings', 'ledger', 'cash', 'stock'], 'manual'],
  [/^company\/dimensions$/, ['settings', 'ledger', 'projects', 'logbook'], 'manual'],
  [/^admin\/work-report-billing-templates$/, ['projects'], 'manual'],
  [/^(?:admin|company)(?:\/|$)/, ['settings'], 'manual'],
  [/^portfolio$/, 'all'],
  [/^automation$/, 'all', 'manual'],
  [/^portal\/settings$/, ['settings'], 'manual'],
  [/^portal(?:\/|$)/, 'all', 'manual'],
  // Vlastní profil, licence a nástroje nečtou data dokladů.
  [/^(?:profile|whats-new|activation|hosting|utilities|imports|exchange|templates|isds-gateway)(?:\/|$)/, NOTHING, 'manual'],
  // Nová záložka čeká na hledání; rozepsaný dotaz se nesmí přepsat obnovou.
  [/^new-tab$/, NOTHING, 'manual'],
]

function normalize(path: string): string {
  return path.split(/[?#]/, 1)[0]!.replace(/^\/api(?=\/)/, '').replace(/\/+$/, '')
}

/**
 * Agendy, které zápis na API cestě změnil, včetně jejich přímých vazeb.
 * Neznámá cesta změnila cokoli: obnovit víc je levnější než ukazovat stará data.
 */
export function changedAreas(apiPath: string): AreaSet {
  const path = normalize(apiPath)
  if (NON_WRITE.test(path)) return []
  const rule = MUTATION_RULES.find(([pattern]) => pattern.test(path))
  if (!rule) return 'all'
  const areas = rule[1]
  if (areas === 'all') return 'all'
  return [...new Set([...areas.flatMap(areaWithEffects), ...(rule[2] ?? [])])]
}

/** Agendy, které zápis do agendy změní: ona sama a její přímé vazby. */
export function areaWithEffects(area: DataArea): readonly DataArea[] {
  return [area, ...EFFECTS[area]]
}

/**
 * Agendy, kam API cesta patří, bez přímých vazeb; `null` = cesta nemá pravidlo.
 * Slouží testu, který hlídá, že okno čte agendy všech API, ze kterých stránka načítá.
 */
export function apiPathAreas(apiPath: string): AreaSet | null {
  const path = normalize(apiPath)
  const rule = MUTATION_RULES.find(([pattern]) => pattern.test(path))
  return rule ? rule[1] : null
}

/** Neznámá adresa čte cokoli a nesmí se načíst sama, protože může držet rozepsanou práci. */
export function windowDataProfile(fullPath: string): WindowDataProfile {
  const path = normalize(fullPath).replace(/^\//, '')
  if (path === 'stock/reports' && /[?&](?:accounting_tab=(?:reconciliation|fulfillment|tax|review)|reconciliation=\d{4}-\d{2}-\d{2})(?:&|#|$)/.test(fullPath)) {
    return { reads: ['stock', 'ledger', 'purchases', 'tax'], mode: 'manual' }
  }
  const rule = ROUTE_RULES.find(([pattern]) => pattern.test(path))
  return rule ? { reads: rule[1], mode: rule[2] ?? 'auto' } : { reads: 'all', mode: 'manual' }
}

/** Zda je route pokrytá pravidlem. Slouží testu, který hlídá nové routy bez zařazení. */
export function hasWindowDataRule(fullPath: string): boolean {
  const path = normalize(fullPath).replace(/^\//, '')
  return ROUTE_RULES.some(([pattern]) => pattern.test(path))
}

export function isWindowAffected(fullPath: string, changed: AreaSet): boolean {
  const { reads } = windowDataProfile(fullPath)
  if (reads !== 'all' && reads.length === 0) return false
  if (changed === 'all') return true
  if (changed.length === 0) return false
  return reads === 'all' || reads.some(area => changed.includes(area))
}
