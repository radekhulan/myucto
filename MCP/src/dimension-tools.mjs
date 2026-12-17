import { NOT_IN_CLIENT_CATALOG } from './api-contracts.mjs';
import { seg } from './tool-shared.mjs';

const str = (description, extra = {}) => ({ type: 'string', description, ...extra });
const int = (description) => ({ type: 'integer', minimum: 1, description });
const bool = (description) => ({ type: 'boolean', description });
const date = (description) => str(description, { format: 'date' });
const instant = (description) => str(description, { pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\\.[0-9]{1,6})?(?:Z|[+-][0-9]{2}:[0-9]{2})$', maxLength: 32 });
const schema = (properties = {}, required = []) => ({ type: 'object', properties, required, additionalProperties: false });
const flag = (value) => value === undefined ? undefined : value ? 1 : 0;
const scope = str('Jedna firma, nebo dostupné firmy ve skupině pro globální dimenzi.', { enum: ['company', 'group'] });
const range = { from: date('Počátek rozsahu.'), to: date('Konec rozsahu.') };

export const DIMENSION_FILTER = {
  dimension_value_id: int('ID hodnoty dimenze z `list_dimensions`; omezuje sestavu na tuto hodnotu.'),
  dimension_descendants: bool('Zahrnout podřízené hodnoty dimenze. Výchozí ano; false znamená jen přesnou hodnotu.'),
};

export const dimensionQuery = (args) => ({
  dimension_value_id: args.dimension_value_id,
  dimension_descendants: flag(args.dimension_descendants),
});

const read = (name, title, description, properties, required, run) => ({
  api: false, apiReason: NOT_IN_CLIENT_CATALOG,
  name, title, description, inputSchema: schema(properties, required), write: false, run,
});

export const DIMENSION_TOOLS = [
  read('list_property_service_settlements', 'Vyúčtování služeb SVJ',
    'Stránkované doložené S8 dokumenty s popisem jednotky/služby, obdobím a původními částkami. current_summary odděluje aktuální evidované S8 kredity a nové nároky; nejde o úplné saldo firmy ani oprávnění k zápisu. Bez právních podkladů, osob a finančních hashů.',
    { after_id: { type: 'integer', minimum: 0 }, limit: { type: 'integer', minimum: 1, maximum: 100 }, unit_id: int('Volitelná jednotka.'), service_id: int('Volitelná služba.') }, [],
    (c, a, tool) => c.get('/property/catalog/service-settlements', { after_id: a.after_id, limit: a.limit, unit_id: a.unit_id, service_id: a.service_id }, tool)),
  read('get_property_service_settlement', 'Doklad vyúčtování služeb SVJ',
    'Kurátorovaný S8 dokument. Původní prescribed/paid/actual jsou neměnné částky k cutoff, nikoli dnešní dostupná pohledávka nebo kredit. Nezpřístupňuje interní zdrojové důkazy ani mutace.',
    { id: int('ID dokumentu z list_property_service_settlements.') }, ['id'],
    (c, a, tool) => c.get(`/property/catalog/service-settlements/${seg(a.id)}`, null, tool)),
  read('property_service_settlement_current', 'Aktuální S8 kredity a nové nároky',
    'Aktuální vlastněné S8 kredity (balance/reserved/available) a nové nároky (principal/paid/accessories odděleně). Původní dluhy a ostatní operace nejsou součástí tohoto omezeného výřezu; complete_financial_position je false. Částky v centech ponechte jako řetězce.',
    { id: int('ID dokumentu z list_property_service_settlements.') }, ['id'],
    (c, a, tool) => c.get(`/property/catalog/service-settlements/${seg(a.id)}/current`, null, tool)),

  read('list_property_openings', 'Převzaté počáteční stavy SVJ',
    'Ověřené účetní dávky a hrubé role po jednotkách a službách bez právních podkladů osob. Historie zahrnuje i stornované dávky; částky nejsou dnešní dostupný kredit. next_cursor předávejte jako after_id. Nejde o úplnou finanční pozici ani oprávnění k zápisu.',
    { after_id: { type: 'integer', minimum: 0 }, limit: { type: 'integer', minimum: 1, maximum: 100 } }, [],
    (c, a, tool) => c.get('/property/catalog/openings', { after_id: a.after_id, limit: a.limit }, tool)),
  read('list_property_saldo', 'Stránkované saldo jednotek SVJ',
    'Samostatný souhrn zaznamenaných S3/S4/S6 pohledávek, příslušenství, kreditů a rezervací. Neúplné pokrytí není úplná finanční pozice. Zachovejte null, precision a coverage. Cursor je vázaný na firmu a oba časy; každá stránka má vlastní snapshot, stránky nejsou atomický součet firmy. read_scope_digest ověřuje pouze úplnou návaznost zdrojů vybraných jednotek a neautorizuje platbu. Detaily a úplné historie poskytuje property_receivable_card.',
    { as_of: instant('Rozhodný okamžik s offsetem.'), known_at: instant('Okamžik znalosti s offsetem.'), cursor: str('Nezměněný next_cursor předchozí stránky.', { maxLength: 1000 }), limit: { type: 'integer', minimum: 1, maximum: 100, description: 'Počet jednotek; výchozí 25.' } }, ['as_of', 'known_at'],
    (c, a, tool) => c.get('/property/catalog/payments/saldo', { as_of: a.as_of, known_at: a.known_at, cursor: a.cursor, limit: a.limit }, tool)),
  read('property_receivable_card', 'Saldo a karta jednotky SVJ',
    'Hrubé pohledávky a oddělené kredity jedné jednotky k as_of podle znalosti known_at, včetně doložených dlužníků a ručitelů. Popisky osob a jednotek jsou aktuální. Zachovejte null, precision a coverage; neúplné podklady nejsou nulový dluh. Čte celou historii firmy, výstup není stránkovaný. Otisk source_snapshot_hash patří původní doménové projekci, nikoli tomuto JSON. Nenahrazuje potvrzení dluhu ani oprávnění k platbě.',
    { unit_id: int('ID jednotky této firmy.'), as_of: instant('Rozhodný okamžik s offsetem.'), known_at: instant('Okamžik tehdejší znalosti s offsetem.') }, ['unit_id', 'as_of', 'known_at'],
    (c, a, tool) => c.get('/property/catalog/payments/card', { unit_id: a.unit_id, as_of: a.as_of, known_at: a.known_at }, tool)),
  read('list_property_payment_operations', 'Operace úhrad a kreditů SVJ',
    'Aktuální stav evidovaných operací a přesné alokace bez interních požadavků. Vzestupně podle ID; next_cursor předávejte jako after_id. Nejvýše 100 operací; coverage zůstává částečná a neautorizuje zápis.',
    { unit_id: int('Volitelný filtr jednotky této firmy.'), after_id: { type: 'integer', minimum: 0, description: 'next_cursor předchozí stránky; výchozí 0.' }, limit: { type: 'integer', minimum: 1, maximum: 100, description: 'Velikost stránky; výchozí 25.' } }, [],
    (c, a, tool) => c.get('/property/catalog/payments/operations', { unit_id: a.unit_id, after_id: a.after_id, limit: a.limit }, tool)),
  read('property_payment_history', 'Historie potvrzených úhrad SVJ',
    'Potvrzená bankovní a pokladní workflow s ověřeným otiskem uloženého plánu. Částky jsou stav v okamžiku potvrzení, nikoli aktuální dostupný kredit. Sestupně podle ID; next_cursor předávejte jako before_id. Nejvýše 100 položek.',
    { before_id: { type: 'integer', minimum: 0, description: 'next_cursor předchozí stránky; výchozí 0.' }, limit: { type: 'integer', minimum: 1, maximum: 100, description: 'Velikost stránky; výchozí 25.' } }, [],
    (c, a, tool) => c.get('/property/catalog/payments/history', { before_id: a.before_id, limit: a.limit }, tool)),
  read('property_receivable_reconciliation', 'Rekonciliace salda jednotky SVJ',
    'Porovnání evidence pohledávek s účty 315 a 379.910 jedné jednotky k účetnímu datu před uzavřením. knowledge_basis=current_ledger používá dnešní znalost účetnictví; nejde o historický snapshot podle known_at. Pokrytí počátečních stavů dokládá opening_import_coverage; technická 315.2xx SVJ není osobním dluhem. Vyúčtování služeb není pokryto. Čte celou finanční historii firmy.',
    { unit_id: int('ID jednotky této firmy.'), date: date('Účetní datum rekonsiliace.') }, ['unit_id', 'date'],
    (c, a, tool) => c.get('/property/catalog/payments/reconciliation', { unit_id: a.unit_id, date: a.date }, tool)),

  read('property_registry_profile', 'Profil registru SVJ',
    'Časově účinný profil registru SVJ bez právní historie osob. Samotný profil nevytváří pohledávku ani nárok na kredit.',
    { as_of: instant('Rozhodný okamžik ISO 8601 včetně času a offsetu.'), known_at: instant('Volitelný okamžik tehdejší znalosti.') }, ['as_of'],
    (c, a, tool) => c.get('/property/catalog/profile', { as_of: a.as_of, known_at: a.known_at }, tool)),
  read('list_property_charge_components', 'Složky předpisů SVJ',
    'Číselník složek záloh a příspěvků. Samotná složka ani uložená sazba nevytváří pohledávku nebo účetní zápis.',
    {}, [], (c, _a, tool) => c.get('/property/catalog/charges/components', null, tool)),
  read('list_property_charge_issues', 'Vydané předpisy SVJ',
    'Vydané předpisy, jejich stav, účetní vazby a přesné částky v haléřích. Nejde o saldo po úhradách. Bez osob, právních podkladů a interních požadavků.',
    {}, [], (c, _a, tool) => c.get('/property/catalog/charges/issues', null, tool)),
  read('get_property_charge_issue', 'Konkrétní vydaný předpis SVJ',
    'Finanční řádky a společné dimenze neměnného předpisu s jeho aktuálním stavem. Původní částka není aktuálním dluhem po úhradách.',
    { id: int('ID vydaného předpisu.') }, ['id'],
    (c, a, tool) => c.get(`/property/catalog/charges/issues/${seg(a.id)}`, null, tool)),
  read('list_property_charge_versions', 'Verze sazeb SVJ',
    'Neměnné výpočty po jednotkách včetně časově vybrané verze. Částky v haléřích a zlomky zůstávají řetězce; bez právní historie osob a rozhodovacích podkladů.',
    { house_id: int('ID domu.'), as_of: instant('Rozhodný okamžik včetně času a offsetu.'), known_at: instant('Volitelný okamžik tehdejší znalosti.') }, ['house_id', 'as_of'],
    (c, a, tool) => c.get('/property/catalog/charges/versions', { house_id: a.house_id, as_of: a.as_of, known_at: a.known_at }, tool)),
  read('get_property_charge_version', 'Výpočet konkrétní verze sazeb SVJ',
    'Původní přesný výpočet neměnné verze. Nejde o vystavený předpis ani potvrzení dluhu.',
    { id: int('ID verze sazeb.') }, ['id'],
    (c, a, tool) => c.get(`/property/catalog/charges/versions/${seg(a.id)}`, null, tool)),
  read('list_property_registry', 'Domy, jednotky a služby SVJ',
    'Kurátorovaný časový pohled na číselník a systémové dimenze. Přesné zlomky zůstávají řetězce. Neobsahuje účastníky ani platební dispozice; review_required upozorňuje na neúplné podklady.',
    { kind: str('Druh číselníku.', { enum: ['houses', 'units', 'services'] }), as_of: instant('Rozhodný okamžik ISO 8601 včetně času a offsetu.'), known_at: instant('Volitelný okamžik tehdejší znalosti.') }, ['kind', 'as_of'],
    (c, a, tool) => c.get(`/property/catalog/${seg(a.kind)}`, { as_of: a.as_of, known_at: a.known_at }, tool)),
  read('property_registry_summary', 'Úplnost registru SVJ',
    'Součet přesných podílů, úplnost deklarovaného okruhu domů a počet jednotek vyžadujících doplnění podkladů. Nejde o saldo ani potvrzení dluhů.',
    { as_of: instant('Rozhodný okamžik ISO 8601 včetně času a offsetu.'), known_at: instant('Volitelný okamžik tehdejší znalosti.') }, ['as_of'],
    (c, a, tool) => c.get('/property/catalog/summary', { as_of: a.as_of, known_at: a.known_at }, tool)),
  read('nonprofit_tax_assessment', 'Daňové posouzení činností',
    'Souhrn aktuálních účetních podkladů 504 (počty řádků a zjištění, otisk) a poslední revize posouzení bez celého seznamu řádků. Jde o klasifikační most před obecnými úpravami základu daně, nikoli o výpočet nebo podání DPPO. conversion_required=true znamená starší revizi, kterou musí oprávněný uživatel nejprve výslovně převést.',
    { period_id: int('ID účetního období.') }, ['period_id'],
    (c, a, tool) => c.get(`/accounting/periods/${seg(a.period_id)}/nonprofit-tax/summary`, null, tool)),
  read('nonprofit_tax_assessment_history', 'Historie daňových posouzení',
    'Neměnné potvrzené a odvolané revize po stránkách vzestupně podle revize. Kurzor after je vázaný na hlavu historie; po nové revizi vrátí 409 a historii je nutné načíst znovu.',
    { period_id: int('ID účetního období.'), after: str('Nezměněný kurzor after předchozí stránky.', { maxLength: 8192 }),
      limit: { type: 'integer', minimum: 1, maximum: 100, description: 'Velikost stránky; výchozí 100.' } }, ['period_id'],
    (c, a, tool) => c.get(`/accounting/periods/${seg(a.period_id)}/nonprofit-tax/history`, { after: a.after, limit: a.limit }, tool)),
  read('get_nonprofit_tax_assessment', 'Revize daňového posouzení',
    'Souhrn konkrétní neměnné revize: stav, důvod, výsledek klasifikačního mostu v haléřích, otisky zmrazených podkladů a připnutá revize právního profilu DPPO, ze které postavení pochází. Historická revize není automaticky aktuálním potvrzením.',
    { assessment_id: int('ID revize z historie posouzení.') }, ['assessment_id'],
    (c, a, tool) => c.get(`/accounting/nonprofit-tax-assessments/${seg(a.assessment_id)}`, null, tool)),
  read('nonprofit_tax_assessment_page', 'Stránka podkladů revize posouzení',
    'Ověřená stránka zmrazených zdrojů, rozhodnutí, výsledků, pokrytí nebo čerpání financování konkrétní revize. Pokračujte nezměněným kurzorem after; stránka nemá víc než limit řádků.',
    { assessment_id: int('ID revize z historie posouzení.'),
      kind: str('Část podkladů.', { enum: ['source', 'decision', 'result', 'coverage', 'usage'] }),
      after: str('Nezměněný kurzor after předchozí stránky.', { maxLength: 8192 }),
      limit: { type: 'integer', minimum: 1, maximum: 100, description: 'Velikost stránky; výchozí 100.' } }, ['assessment_id', 'kind'],
    (c, a, tool) => c.get(`/accounting/nonprofit-tax-assessments/${seg(a.assessment_id)}/${seg(a.kind)}`, { after: a.after, limit: a.limit }, tool)),
  read('list_joint_allocation_keys', 'Klíče společných alokací',
    'Neměnné verze doložených klíčů, účinnost a společné kombinace dimenzí. Předběžné daňové zařazení není potvrzeným daňovým posouzením.',
    {}, [], (c, _a, tool) => c.get('/accounting/joint-allocations/keys', null, tool)),
  read('list_joint_allocation_candidates', 'Zdroje společné alokace',
    'Poradní výběr výsledkových řádků pro cílové datum. Ruční zúčtování fondu (výnos 648 proti řádku fondu) a jeho storno se nenabízí. Pokračujte přes next_before_id i po prázdné stránce; zápis znovu ověřuje aktuální podklady.',
    { target_date: date('Datum přeúčtování do otevřeného období rámce 504.'), ...range,
      search: str('Text v čísle dokladu, popisu nebo účtu.'), before_id: int('Kurzor next_before_id z předchozí stránky.') },
    ['target_date'], (c, a, tool) => c.get('/accounting/joint-allocations/candidates',
      { target_date: a.target_date, from: a.from, to: a.to, search: a.search, before_id: a.before_id }, tool)),
  read('list_joint_allocations', 'Historie společných alokací',
    'Historie zaúčtovaných a stornovaných alokací. Stránka má nejvýše 100 položek; další stránku načtěte s before_id poslední položky.',
    { before_id: int('ID poslední položky předchozí stránky.') }, [],
    (c, a, tool) => c.get('/accounting/joint-allocations/batches', { before_id: a.before_id }, tool)),
  read('get_joint_allocation', 'Detail společné alokace',
    'Neměnné zdrojové a cílové řádky, částky v CZK i cizí měně, dokladové podklady, audit a případné storno.',
    { id: int('ID alokace z list_joint_allocations.') }, ['id'],
    (c, a, tool) => c.get(`/accounting/joint-allocations/batches/${seg(a.id)}`, null, tool)),
  read('list_dimensions', 'Dimenze a jejich hodnoty',
    'Typy a hierarchie dimenzí dostupné pro firmu: střediska, projekty, vozidla a vlastní dimenze. Vrací ID pro filtry sestav i informaci, zda jsou dimenze zapnuté.',
    {}, [], (c, _a, tool) => c.get('/accounting/dimensions', null, tool)),
  read('dimension_profit', 'Zisk podle dimenze',
    'Účetní výnosy, náklady a zisk podle hodnot zvoleného typu dimenze. U globálních dimenzí lze scope=group sečíst přes dostupné firmy skupiny. Vrací i nepřiřazené částky; nemění účetnictví.',
    { type_id: int('ID typu dimenze z `list_dimensions`.'), ...range, scope,
      value_id: int('Volitelná větev hierarchie dimenze.'), responsible_user_id: int('Omezit na odpovědnou osobu.'),
      accounts: bool('Přidat rozpad po účetních účtech.'), companies: bool('Přidat rozpad po firmách.') },
    ['type_id', 'from', 'to'], (c, a, tool) => c.get('/accounting/reports/dimension-profit', {
      type_id: a.type_id, from: a.from, to: a.to, scope: a.scope === 'group' ? 'group' : undefined,
      value_id: a.value_id, responsible_user_id: a.responsible_user_id, accounts: flag(a.accounts), companies: flag(a.companies),
    }, tool)),
  read('dimension_analytics', 'Roční statistika dimenzí',
    'Měsíční a kumulované výnosy, náklady a zisk podle dimenze, včetně srovnání s minulým rokem. Odpovídá stránce Statistiky dimenzí. scope=group zahrne dostupné firmy skupiny u globálního typu.',
    { type_id: int('ID typu dimenze.'), year: { type: 'integer', minimum: 2000, maximum: 2100, description: 'Rok.' }, scope },
    ['type_id', 'year'], (c, a, tool) => c.get('/accounting/reports/dimension-analytics', {
      type_id: a.type_id, year: a.year, supplier_id: a.scope === 'group' ? 'all' : undefined,
    }, tool)),
  read('dimension_cash_flow', 'Cash flow podle dimenze',
    'Manažerský peněžní tok nepřímou metodou z hospodářského výsledku a změn rozvahových účtů. Vrací také skutečný pohyb peněz, nepřiřazený rozdíl a kontrolu shody. scope=group u globální hodnoty zahrne dostupné firmy skupiny; bez hodnoty dimenze vrací pouze zvolenou firmu.',
    { ...range, ...DIMENSION_FILTER, scope }, ['from', 'to'], (c, a, tool) => c.get('/accounting/reports/dimension-cash-flow', {
      from: a.from, to: a.to, ...dimensionQuery(a), scope: a.scope === 'group' ? 'group' : undefined,
    }, tool)),
  read('vat_by_dimension', 'DPH podle dimenze',
    'Evidence DPH za zdaňovací období (stejná data jako přiznání, bez konceptů) po hodnotách jednoho typu dimenze '
      + 'a řádek „bez dimenze": DPH na výstupu, nárok na odpočet, výsledek a základy podle sazeb. DPH dokladu patří '
      + 'dimenzi položky, jinak hlavičky, u rozpadu podílem. control.ok/difference ověřuje, že součet sedí na evidenci '
      + 'za období; control.return jsou ř. 62–64 přiznání a bridge opravy a zaokrouhlení. account343 porovná obraty '
      + 'účtu 343 po dimenzích (bez úhrad finančnímu úřadu a počátečních stavů). Řádek kind=corrections nese opravy '
      + '§ 43/46/74b, kind=vat_allocation rozpis DPH bez vazby na položky. preliminary=true znamená, že u dokladu '
      + 'v cizí měně chybí kurz (missing_rates) a částky jsou jen předběžné — uveď to vždy u odpovědi. '
      + 'Doklady hodnoty vypíše vat_ledger s dimension_value_id. Nemění data.',
    { year: { type: 'integer', minimum: 2020, maximum: 2050, description: 'Rok.' },
      month: { type: 'integer', minimum: 1, maximum: 12, description: 'Měsíc 1–12; u čtvrtletí libovolný měsíc čtvrtletí.' },
      period: str('Zdaňovací období.', { enum: ['monthly', 'quarterly'] }),
      type_id: int('ID typu dimenze z `list_dimensions`.') },
    ['year', 'month', 'type_id'], (c, a, tool) => c.get('/reports/vat-by-dimension/preview', {
      year: a.year, month: a.month, period: a.period ?? 'monthly', type_id: a.type_id,
    }, tool)),
  read('statement_accounts', 'Rozvaha a výsledovka po účtech',
    'Rozvaha, výsledovka a hospodářský výsledek v členění po účtech. Lze omezit na hodnotu dimenze.',
    { period_id: int('ID účetního období.'), as_of: date('Stav k datu; výchozí dřívější z dneška a konce období.'), ...DIMENSION_FILTER },
    ['period_id'], (c, a, tool) => c.get('/accounting/reports/statement-accounts', {
      period_id: a.period_id, as_of: a.as_of, ...dimensionQuery(a),
    }, tool)),
  read('income_statement_by_function', 'Účelová výsledovka',
    'Výkaz zisku a ztráty v účelovém členění podle nastavení účetních účtů firmy. Podporuje filtr dimenze.',
    { period_id: int('ID účetního období.'), as_of: date('Stav k datu.'), ...DIMENSION_FILTER,
      scope: str('Rozsah výkazu.', { enum: ['auto', 'full', 'small', 'micro'] }) },
    ['period_id'], (c, a, tool) => c.get('/accounting/reports/income-statement-by-function', {
      period_id: a.period_id, as_of: a.as_of, scope: a.scope, ...dimensionQuery(a),
    }, tool)),
  read('get_document_dimensions', 'Dimenze dokladu', 'Přiřazené dimenze na hlavičce, položkách a rozdělení dokladu.',
    { document_type: str('Typ dokladu.', { enum: ['purchase-invoices', 'invoices', 'cash-documents', 'bank-transactions', 'journal-templates', 'other-items'] }), id: int('ID dokladu.') },
    ['document_type', 'id'], (c, a, tool) => c.get(`/accounting/dimensions/documents/${seg(a.document_type)}/${seg(a.id)}`, null, tool)),
  read('get_journal_dimensions', 'Dimenze účetního zápisu', 'Dimenze přiřazené jednotlivým řádkům účetního zápisu.',
    { id: int('ID účetního zápisu.') }, ['id'], (c, a, tool) => c.get(`/accounting/dimensions/journal/${seg(a.id)}`, null, tool)),
  read('get_client_dimensions', 'Výchozí dimenze odběratele', 'Výchozí hodnoty dimenzí na kartě odběratele.',
    { id: int('ID odběratele.') }, ['id'], (c, a, tool) => c.get(`/clients/${seg(a.id)}/dimensions`, null, tool)),
  read('get_project_dimensions', 'Výchozí dimenze zakázky', 'Výchozí hodnoty dimenzí na kartě zakázky.',
    { id: int('ID zakázky.') }, ['id'], (c, a, tool) => c.get(`/projects/${seg(a.id)}/dimensions`, null, tool)),
  read('list_dimension_rules', 'Pravidla dimenzí', 'Pravidla povinného vyplnění a předvyplnění dimenzí podle účtů.',
    {}, [], (c, _a, tool) => c.get('/accounting/dimensions/rules', null, tool)),
  ...[
    ['dimension_rule_audit', 'Chybějící povinné dimenze', 'Zaúčtované řádky porušující pravidla povinných dimenzí.', 'audit'],
    ['dimension_rule_coverage', 'Pokrytí účtů dimenzemi', 'Pokrytí zaúčtovaných řádků dimenzemi pro návrh pravidel.', 'coverage'],
  ].map(([name, title, description, endpoint]) => read(name, title, description,
    { date_from: date('Od data; výchozí začátek aktuálního roku.'), date_to: date('Do data; výchozí konec aktuálního roku.') }, [],
    (c, a, tool) => c.get(`/accounting/dimensions/rules/${endpoint}`, { date_from: a.date_from, date_to: a.date_to }, tool))),
];
