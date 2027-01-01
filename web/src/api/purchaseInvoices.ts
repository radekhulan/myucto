import type { DocumentListFilterParams, DocumentListInsights } from './documentList'
import { requestSupplierId } from '@/workspace/supplierContext'
import { api } from './client'
import { purchaseListFilterParams } from './listQueries'
import type { DocumentLock } from './locks'
import type { PartnerDocumentCheck } from './partnerIdentity'
import type { JournalSourceSummary } from './accounting'
import type { DocItem } from './documents'
import type { CashSettlementResult, CnbRateDeviationMeta, OpeningBalanceState, PaymentMethod, PaymentMethodSource } from './invoices'
import { appIsoDate } from '@/utils/date'
import type { PurchaseApprovalRow, PurchaseApprovalStatus } from './purchaseApprovals'
import type { PaymentAccountVerified } from './paymentOrders'
import type { RenumberSelection } from './renumber'

export interface PurchasePaymentRegistryCheck {
  status: PaymentAccountVerified
  checked_at: string
}

export type PurchaseInvoiceStatus = 'draft' | 'received' | 'booked' | 'paid' | 'cancelled'
export type PurchaseDocumentKind = 'invoice' | 'receipt' | 'credit_note' | 'advance' | 'tax_document'
export type StructuredPurchaseImportSource = 'isdoc' | 'isdocx' | 'isdoc_embedded'

export interface StructuredPurchaseImportResult {
  purchase_invoice_id: number
  purchase_invoice_ids: number[]
  source: StructuredPurchaseImportSource
  duplicate: boolean
  /** Odběratel z ISDOC je jiná firma uživatele: faktura vznikla v ní. */
  target_supplier_id?: number
  target_supplier_name?: string | null
}

/**
 * Druhy dokladů přijaté faktury pro výběr v editoru (pořadí = pořadí v dropdownu).
 * `tax_document` = DDKP „daňový doklad k poskytnuté záloze" (§28 ZDPH) — účtuje jen DPH
 * (343/314), do nákladů nevstupuje, váže se na uhrazenou zálohu přes `parent_purchase_invoice_id`.
 * Label se bere přes i18n `purchase_invoice.document_kind.<kind>`.
 */
export const PURCHASE_DOCUMENT_KINDS: PurchaseDocumentKind[] =
  ['invoice', 'receipt', 'credit_note', 'advance', 'tax_document']
/**
 * Kdo kurz na dokladu nastavil (migrace 1303). Rozhoduje o tom, jestli ho smí přepsat
 * automatické přenačtení po změně rozhodného data (DUZP) nebo měny:
 *   - `cnb`, `fixed` = odvozeno z data (denní kurz ČNB / pevný kurz §24/7) → přepíše se
 *   - `import`, `idoklad`, `fakturoid` = přinesl cizí systém nebo doklad dodavatele → nepřepíše
 *   - `manual` = DEPRECATED, „neznámý / historický zápis" → nepřepíše
 *   - `user` = člověk vepsal kurz do formuláře → nepřepíše nikdy
 */
export type ExchangeRateSource = 'cnb' | 'manual' | 'idoklad' | 'fakturoid' | 'fixed' | 'import' | 'user'

/** Kurz, který server po změně rozhodného data / měny sám dosadil. */
export interface ResolvedExchangeRateMeta {
  currency: string
  rate: number
  rate_date: string
  fallback_used: boolean
  source: 'cache' | 'fresh' | 'last_known' | 'fixed'
  fixed_missing: boolean
}

/** Existující doklad dodavatele se stejným číslem a jiným datem vystavení (možná duplicita). */
export interface VendorInvoiceLikelyDuplicate {
  id: number
  vendor_invoice_number: string
  issue_date: string
  total_with_vat: number
  currency: string
  status: string
  varsymbol: string | null
}

/** Proč se kurz po změně rozhodného data / měny NEpřenačetl. */
export interface ExchangeRateNotReloadedMeta {
  reason: 'source_locked' | 'cnb_unavailable'
  rate: number | null
  rate_date: string | null
  source: ExchangeRateSource
}
/** Provenience platebního účtu pro QR platbu (viz migrace 0107). */
export type PaymentAccountSource = 'isdoc' | 'ai' | 'ai_reextract' | 'qr_image' | 'manual'

/**
 * §DM — druh nákladu na položce. Řídí nákladový účet i evidenci majetku:
 * service=518, material=501 (vč. PHM), small_asset=501 + karta drobného majetku,
 * fixed_asset=042 + odpisy. NULL = neurčeno (chová se jako dosud → 518).
 */
export type ExpenseKind = 'service' | 'material' | 'small_asset' | 'small_intangible' | 'fixed_asset'

/** Návrh druhu nákladu z AI extrakce pro řádek (klíčem je order_index). */
export interface ExtractionExpenseKindProposal {
  order_index: number
  kind: ExpenseKind
  confidence: number
  reason: string
}

/** Strukturované podklady ke kontrole AI extrakce (migrace 1893). */
export interface ExtractionReview {
  expense_kinds?: ExtractionExpenseKindProposal[]
  /** Podle PDF už uhrazeno — import nechal koncept, úhradu potvrdí uživatel. */
  paid_per_document?: boolean
}

/** Odkud návrh přišel: pravidlo tenanta / klíčové slovo / práh §26/2 ZDP / AI. */
export type ExpenseKindSuggestionSource = 'rule' | 'keyword' | 'threshold' | 'ai'

/**
 * §DM — návrh druhu nákladu pro JEDNU položku + PROČ. Důvod není kosmetika: bez něj
 * uživatel nepozná, jestli se návrhu dá věřit, a klikal by naslepo.
 *
 * Návrh nic nemění — `expense_kind` na řádek zapíše až uživatel.
 */
export interface ExpenseKindSuggestion {
  expense_kind: ExpenseKind
  expense_account_code?: string | null
  /** 0..1. */
  confidence: number
  /** Lidský důvod, např. „text obsahuje „tablet" ⇒ drobný majetek". */
  reason: string
  source: ExpenseKindSuggestionSource
  /** false → slabý důkaz, patří do fronty „ke kontrole". Nikdy se neaplikuje samo. */
  auto: boolean
  /** Co je na řádku teď — aby UI nenabízelo „použít" tam, kde se nic nezmění. */
  current_expense_kind: ExpenseKind | null
}

export interface ExpenseSuggestionsResponse {
  purchase_invoice_id: number
  /** Klíč = id položky (`PurchaseInvoiceItem.id`). Nové neuložené řádky tu nejsou. */
  items: Record<string, ExpenseKindSuggestion>
  /** „Účet jako minule": převažující účet z dříve zaúčtovaných dokladů dodavatele. */
  vendor_history?: VendorPostingHistory | null
  /** Účet, na který spadne položka bez účtu, pravidla a druhu výdaje. */
  default_account_code?: string
}

export interface VendorPostingHistory {
  account_code: string
  account_name: string | null
  hits: number
  total: number
  last_date: string
  recent: boolean
  /** Z čeho účet plyne: stejná položka dodavatele, jeho doklady celkem, stejný text u jiných dodavatelů. */
  basis?: 'item' | 'vendor' | 'other_vendor'
}

/** Strukturovaný platební účet dodavatele (pro QR platbu / ruční editaci). */
export interface PaymentQrAccount {
  account_number: string | null
  bank_code: string | null
  iban: string | null
  bic: string | null
  variable_symbol: string | null
}

/** Odpověď „Zaplatit pomocí QR" endpointu. */
export interface PaymentQrResponse {
  ok: boolean
  qr_data_uri: string | null
  source: PaymentAccountSource | null
  amount: number
  currency: string
  account: PaymentQrAccount
  editable: boolean
  needs_account: boolean
  /** true → účet ještě nikdo nezkusil doplnit, frontend smí spustit extract-account. */
  can_extract?: boolean
  vat_split_ordered?: boolean
  vat_risk?: {
    status: 'unreliable' | 'not_listed'
    fingerprint: string
  }
}

export interface PurchaseInvoiceItem {
  item_kind?: 'standard' | 'text'
  id?: number
  purchase_invoice_id?: number
  description: string
  quantity: number
  unit: string
  duration_minutes?: number | null
  unit_price_without_vat: number
  vat_rate_id: number
  vat_rate_snapshot?: number
  total_without_vat?: number
  total_vat?: number
  total_with_vat?: number
  order_index: number
  vat_classification_code?: string | null
  vat_code?: string
  vat_label_cs?: string
  vat_label_en?: string
  /** §DM — druh nákladu. Autoritativní klasifikace, BE z ní odvozuje `is_fixed_asset`. */
  expense_kind?: ExpenseKind | null
  /** Účet MD řádku (náklad). */
  expense_account_code?: string | null
  /** Účet Dal řádku (závazek); NULL = z předkontace řádku nebo dokladu. Jeden na doklad. */
  counter_account_code?: string | null
  /** Předkontace řádku — doplní účty, které řádek sám nemá. */
  posting_rule_key?: string | null
  /** §DČR — časové rozlišení nákladu (381): období od–do, do kterého náklad věcně patří. NULL = bez rozlišení. */
  accrual_from?: string | null
  accrual_to?: string | null
  /** Vazba na skladovou kartu (Epic SKLAD) — FE MUSÍ posílat zpět v round-tripu, jinak se DELETE+INSERT tiše smaže. */
  stock_item_id?: number | null
  stock_direct_consumption?: boolean
  /** Joined (read-only, jen v GET odpovědi) — pro label vybrané karty po reloadu. */
  stock_sku?: string | null
  stock_name?: string | null
  /** Kód položky dodavatele a EAN z dokladu: párují řádek s kartou. FE je MUSÍ posílat zpět (DELETE+INSERT). */
  seller_item_code?: string | null
  item_ean?: string | null
  /** Intrastat z dokladu: při příjmu se doplní na kartu, pokud tam chybí. FE je MUSÍ posílat zpět. */
  intrastat_cn8_code?: string | null
  intrastat_country_of_origin?: string | null
  /** Odpočet poskytnuté zálohy s DDKP (migrace 2307): záloha, kterou záporný řádek odečítá. FE ho MUSÍ posílat zpět. */
  advance_purchase_invoice_id?: number | null
  /** Řádek nákupní objednávky, ke kterému položka patří. FE ho MUSÍ posílat zpět (DELETE+INSERT). */
  purchase_order_line_id?: number | null
  /** Karta drobného majetku vzniklá z téhle položky (§DM), pokud existuje — read-only join. */
  small_asset?: { id: number; name: string; status: 'in_use' | 'disposed' | 'sold' } | null
}

export interface PurchaseVatBreakdownRow {
  vat_rate: number
  without_vat: number
  vat: number
  with_vat: number
}

/**
 * Ruční override rekapitulace DPH dle dokladu dodavatele (§ 73 ZDPH).
 * Per sazba lze přepsat základ i daň; kalkulátor reziduum zapeče do řádkových totálů.
 */
export interface PurchaseVatOverride {
  rate: number
  base: number
  vat: number
}

export type PurchaseVatAllocationUsage = 'business' | 'personal' | 'mixed' | 'non_deductible'
export type PurchaseVatAllocationTaxTreatment = 'deductible' | 'non_deductible' | 'not_expense'

export interface PurchaseVatAllocation {
  id?: number
  purchase_invoice_id?: number
  description: string
  usage_type: PurchaseVatAllocationUsage
  vat_rate: number
  base_amount: number
  vat_amount: number
  total_amount: number
  vat_deduction: VatDeduction
  vat_deduction_percent: number
  tax_treatment: PurchaseVatAllocationTaxTreatment
  account_code: string
  vat_classification_code?: string | null
  order_index: number
}

export interface PurchaseInvoiceTotals {
  without_vat: number
  vat: number
  with_vat: number
  rounding: number
  advance_paid_amount: number
  amount_to_pay: number
}

export interface VendorSnapshot {
  id?: number
  company_name?: string
  first_name?: string | null
  last_name?: string | null
  ic?: string | null
  dic?: string | null
  street?: string
  city?: string
  zip?: string
  main_email?: string
  phone?: string | null
  language?: 'cs' | 'en'
  country_iso2?: string
  country_name_cs?: string
  country_name_en?: string
}

/** Nárok na odpočet DPH: plný / bez nároku / krácený (poměrný §75, viz vat_deduction_percent). */
export type VatDeduction = 'full' | 'none' | 'proportional' | 'reduced'

export type PurchaseVatTreatmentWarning =
  | 'header_differs_from_allocations'
  | 'items_claim_code_without_header_claim'
  | 'header_no_claim_code_with_claim_items'

/** `rc_no_claim` = samovyměření bez nároku na odpočet: daň na výstupu se přizná, odpočet ř. 43 ne. */
export type PurchaseVatItemState = 'allocations' | 'no_claim_header' | 'no_claim_code' | 'claim' | 'unclassified' | 'rc_no_claim'

/**
 * Režim vynucené úpravy zaúčtovaného dokladu v uzavřeném období: `reconcile` = storno
 * a nový zápis v běžném období, `notes_only` = jen neúčetní pole (poznámky, jazyk).
 */
export type PurchaseForceMode = 'reconcile' | 'notes_only'

/** Tělo opravy DPH zařazení — posílají se jen změněné klíče. */
export interface PurchaseVatTreatmentPayload {
  vat_deduction?: VatDeduction
  vat_deduction_percent?: number
  vat_classification_code?: string | null
  items?: { id: number; vat_classification_code: string }[]
  vat_allocations?: { id: number; vat_deduction: VatDeduction; vat_deduction_percent?: number; vat_classification_code?: string | null }[]
  confirm_filed_period?: boolean
}

/** Skutečný nárok na odpočet dokladu (SSOT PurchaseVatTreatment na serveru). */
export interface PurchaseVatTreatment {
  source: 'header' | 'allocations'
  effective: VatDeduction | 'mixed'
  parts: { vat_deduction: VatDeduction; vat_deduction_percent: number; base_amount: number; vat_amount: number }[]
  items: { id: number; effective_code: string | null; state: PurchaseVatItemState }[]
  warnings: PurchaseVatTreatmentWarning[]
  /** Firma je k datu dokladu plátcem DPH (neplátce ani identifikovaná osoba tuzemský odpočet nemá). */
  tenant_is_vat_payer?: boolean
}

/** Stručné shrnutí navázané přijaté faktury (záloha ↔ vyúčtovací). */
export interface PurchaseInvoiceBrief {
  id: number
  varsymbol: string | null
  vendor_invoice_number: string | null
  document_kind: PurchaseDocumentKind | null
  status: PurchaseInvoiceStatus
  issue_date: string | null
  total_with_vat: number
  currency: string
  /** Kandidát k propojení: zbytek zálohy k čerpání v její měně (null = záloha odečítaná hlavičkou, zatím nečerpaná). */
  remaining?: number | null
  /** Kandidát k propojení: `remaining` nezahrnuje odpočet ze zdroje převodu, jehož výši zápis nedokládá. */
  source_draw_unverified?: boolean
  /**
   * Kandidát k propojení: jak ji faktura odečte. `tax_document` = řádky podle daňového dokladu
   * k platbě, `opening` = řádek s DPH (záloha z počátečních stavů), `header` = uhrazená záloha v hlavičce.
   */
  deduction_mode?: 'tax_document' | 'opening' | 'header'
  /** Záloha z počátečních stavů: vazba na otevírací zápis, nebo uhrazená před začátkem účetnictví v MyÚčtu. */
  opening_reason?: 'opening_entry' | 'before_accounting_start' | null
  /** Čísla daňových dokladů k platbě navázaných na zálohovou fakturu. */
  tax_document_numbers?: string | null
}

/** Čerpání zálohy konečnými fakturami v měně zálohy. */
export interface PurchaseAdvanceBalance {
  paid: number
  drawn: number
  remaining: number
  /** Zálohu smí čerpat další faktura (bez daňového dokladu k platbě a bez čerpání v saldokontu). */
  shareable: boolean
  /** Zálohu odečetl zdroj převodu, ale převzatý zápis nedokládá kolik: čerpání v `drawn` chybí. */
  source_draw_unverified?: boolean
}

export interface AiPostingSuggestion {
  id: number
  source: 'knn' | 'llm'
  payload: {
    debit_account_code: string
    credit_account_code?: string | null
    expense_category_id?: number | null
  }
  confidence: number
  /** Jistota modelu nebo KNN 0..1; chybí u starších návrhů. */
  raw_confidence?: number | null
  confidence_band?: 'suggest' | 'review' | null
  reasoning: string | null
}

/** Bankovní úhrada přijaté faktury — proklik z detailu na příslušný bankovní výpis. */
export interface PurchaseInvoiceBankPayment {
  bank_transaction_id: number
  statement_id: number
  amount: number
  posted_at: string
  counterparty: string | null
  currency: string
  /** Zaúčtování úhrady (deník) — proklik na řádek deníku; null = spárováno, nezaúčtováno. */
  journal_entry_id: number | null
  /** Platba má živý bank zápis v deníku. */
  posted?: boolean
  /** Důvod čekajícího návrhu zaúčtování z fronty (např. cross_currency). */
  posting_note?: string | null
  /** Původní částka platby v jiné měně, kterou uvádí banka (karta 5,00 USD z korunového účtu). */
  original_amount?: number | null
  original_currency?: string | null
}

/** Hotovostní úhrada přijaté faktury — pokladní doklad (PPD/VPD) POSTED přes journal_entry_id. */
export interface PurchaseInvoiceCashPayment {
  cash_document_id: number
  doc_number: string | null
  amount: number
  date: string
  register_id: number
  register_name: string | null
  /** Zaúčtování úhrady (deník) — proklik na řádek deníku. */
  journal_entry_id: number
  currency: string
}

/** Úhrada zápočtem proti zvolenému účtu (invoice_settlements, migrace 1126). */
export interface PurchaseInvoiceSettlementPayment {
  settlement_id: number
  amount: number
  date: string
  account_code: string
  account_name: string
  note: string | null
  /** Zaúčtování zápočtu (deník); NULL v daňové evidenci. */
  journal_entry_id: number | null
}

/** Chybějící povinná dimenze podle pravidel dimenzí (vynucení error) na účtech položek. */
export interface PurchaseInvoiceMissingDimension {
  type_id: number
  type_name: string
  account_codes: string[]
}

/** Proč doklad potřebuje okno Kontrola vytěžených dokladů (SSOT je backend). */
export interface PurchaseInvoiceReview {
  /** `extraction_warning`, `missing_required_dimension`; další mohou přibýt. */
  reasons: string[]
  details: {
    missing_required_dimension?: { missing_dimensions: PurchaseInvoiceMissingDimension[] }
  }
}

export interface PurchaseInvoice {
  payment_registry_check?: PurchasePaymentRegistryCheck | null
  id: number
  supplier_id: number
  vendor_id: number
  varsymbol: string | null
  vendor_invoice_number: string
  document_kind: PurchaseDocumentKind
  issue_date: string
  tax_date: string | null
  /**
   * Datum dodání / převzetí z dokladu (migrace 1785). Evidenční vstup § 25 ZDPH:
   * u pořízení zboží z EU z něj vzniká zákonné DUZP (15. den následujícího měsíce,
   * příp. dřívější datum vystavení). Prázdné se NEDOMÝŠLÍ — doklad jen dostane varování.
   */
  delivery_date?: string | null
  due_date: string
  received_at: string
  /**
   * Odkud se datum přijetí vzalo (migrace 1037): 'manual' = účetní ho vědomě zadala,
   * 'import' = jen otisk dne importu / AI vytěžení. Řídí, zda datum přijetí vstoupí
   * do období odpočtu podle § 73 odst. 1 písm. a) ZDPH (issue #9).
   */
  received_at_source?: 'manual' | 'import'
  currency_id: number
  currency: string
  currency_symbol?: string
  currency_decimals?: number
  exchange_rate: number | null
  exchange_rate_date: string | null
  exchange_rate_source: ExchangeRateSource
  reverse_charge: boolean
  prices_include_vat?: boolean
  is_fixed_asset: boolean
  /**
   * Plátcovství dodavatele k datu plnění (snapshot na dokladu, migrace 0133). U legacy
   * dokladů (snapshot NULL) backend fallbackuje na živý příznak klienta. Řídí nárok na odpočet.
   */
  vendor_is_vat_payer: boolean
  /** Nárok na odpočet DPH (full=plný, none=bez nároku → mimo DPH evidenci, proportional=krácený §75). */
  vat_deduction: VatDeduction
  /** Procento odpočtu při vat_deduction='proportional' (§75 poměrný; 0–100, default 100). */
  vat_deduction_percent: number
  stock_vat_reduced?: boolean
  /** Daňová uznatelnost nákladu pro daň z příjmů (DPFO/DPPO). */
  tax_deductible: boolean
  language: 'cs' | 'en'
  note_above_items: string | null
  note_below_items: string | null
  vendor_snapshot: VendorSnapshot | null
  own_snapshot: Record<string, unknown> | null
  total_without_vat: number
  total_vat: number
  total_with_vat: number
  rounding: number
  advance_paid_amount: number
  /** Vyúčtování s přeplatkem: odpočty záloh smí převýšit částku faktury (migrace 2471). */
  advance_overpayment?: boolean
  amount_to_pay: number
  /** Uhrazeno / zbývá uhradit v měně dokladu (banka, pokladna, zápočty). */
  paid_amount?: number
  remaining_amount?: number
  /** Uhrazeno s rozdílem: stav paid, ale zbytek po úhradách je vyšší než 1 Kč. */
  paid_shortfall?: boolean
  /** Evidované úhrady převyšují částku k úhradě (dvě platby na jedné faktuře). */
  overpaid?: boolean
  // Multi-currency platba (USD faktura placená z CZK účtu)
  payment_currency_id: number | null
  payment_currency: string | null
  payment_exchange_rate: number | null
  paid_amount_payment_ccy: number | null
  paid_amount_invoice_ccy: number | null
  exchange_diff_base: number | null
  // Platební účet dodavatele pro „Zaplatit pomocí QR" (migrace 0107)
  payment_account_number: string | null
  payment_bank_code: string | null
  payment_iban: string | null
  payment_bic: string | null
  payment_variable_symbol: string | null
  payment_account_source: PaymentAccountSource | null
  /** Forma úhrady (migrace 1128). `direct_debit` = inkaso → netvoří se platební příkaz. */
  payment_method: PaymentMethod
  payment_method_source: PaymentMethodSource
  /**
   * Hotovostní vyrovnání (migrace 1327): pokladna, ze které se faktura hradí.
   * Platí jen s `payment_method = 'cash'`; při přijetí dokladu z ní vznikne
   * zaúčtovaný VPD a faktura přejde na `paid`. NULL = bez vyrovnání.
   */
  cash_register_id: number | null
  status: PurchaseInvoiceStatus
  /** Schvalování manažerem střediska (F6). Chybí ve starší odpovědi = `none`. */
  approval_status?: PurchaseApprovalStatus
  /** Jen v odpovědi přechodu draft → received: doklad čeká na schválení a zůstal konceptem. */
  approval_requested?: boolean
  approvals?: PurchaseApprovalRow[]
  booked_at: string | null
  paid_at: string | null
  cancelled_at: string | null
  pdf_path: string | null
  pdf_hash: string | null
  pdf_size_bytes: number | null
  pdf_original_name: string | null
  pdf_uploaded_at: string | null
  /** Strojově čitelný zdrojový originál (ISDOC/ISDOCX/…) — důkazní stopa. */
  source_path: string | null
  source_hash: string | null
  source_size_bytes: number | null
  source_original_name: string | null
  source_format: 'isdoc' | 'isdocx' | 'pdf' | 'pohoda_xml' | 'idoklad_json' | 'fakturoid_json' | null
  source_uploaded_at: string | null
  vat_classification_code: string | null
  expense_category_id: number | null
  /** Název + kód kategorie nákladu (join z expense_categories, jen v detailu). */
  expense_category_label?: string | null
  expense_category_code?: string | null
  /** Zakázka (issue #29) — analytická dimenze nákladu, nezávislá na dodavateli. */
  project_id?: number | null
  project_name?: string | null
  project_number?: string | null
  ai_posting_suggestion?: AiPostingSuggestion | null
  /**
   * Podle čeho se určil druh nákladu a účet (jen detail, migrace 1751).
   * `source: 'rule'` + `rule_id` = rozhodlo firemní pravidlo z Pravidel nákladů;
   * ostatní zdroje pravidlo nemají a UI to musí říct, ne pravidlo předstírat.
   * `rule_exists: false` = pravidlo se od zaúčtování smazalo, stopa zůstala.
   */
  expense_classification?: {
    source: 'rule' | 'catalog' | 'keyword' | 'threshold' | 'ai' | 'mixed' | null
    rule_id: number | null
    rule_name: string | null
    rule_exists: boolean
    rule_is_active: boolean | null
    classified_items: number
    total_items: number
  } | null
  /** Záloha (advance), kterou tato finální faktura vyúčtovává (vazba uložená na finální). */
  advance_purchase_invoice_id: number | null
  /** AI návrh propojení se zálohou (čeká na potvrzení uživatelem). */
  advance_link_suggested_id: number | null
  /** Shrnutí navázané zálohy (pokud advance_purchase_invoice_id != null). */
  linked_advance?: PurchaseInvoiceBrief | null
  /** Všechny zálohy, které tato konečná faktura vyúčtovává (linked_advance = první z nich). */
  linked_advances?: PurchaseInvoiceBrief[]
  /** Dobropis (credit_note): opravovaná přijatá faktura (migrace 1096). */
  parent_purchase_invoice_id?: number | null
  /** Shrnutí opravované faktury (pokud parent_purchase_invoice_id != null). */
  linked_parent?: PurchaseInvoiceBrief | null
  /** Dobropis bez vazby: existuje faktura téhož dodavatele k propojení? */
  has_parent_candidates?: boolean
  /** Reverzní pohled: dobropisy, které tuto fakturu opravují (migrace 1096). */
  corrected_by?: PurchaseInvoiceBrief[] | null
  /** Doklad se účastní zápočtu dobropisu (i jako cíl dohody o zápočtu). */
  has_credit_note_offset?: boolean
  /** Shrnutí AI-navržené zálohy (suggest & confirm). */
  advance_link_suggestion?: PurchaseInvoiceBrief | null
  /** U zálohy (advance): finální faktura, která ji vyúčtovává (reverzní pohled). */
  settled_by?: PurchaseInvoiceBrief | null
  /** U zálohy: všechny konečné faktury, které ji čerpají. */
  settled_by_all?: PurchaseInvoiceBrief[]
  /** Převzatý zápis konečné faktury odečítá zálohu, ale nedokládá kolik. */
  source_deduction_unverified?: boolean
  /** U zálohy: uhrazeno, čerpáno fakturami a zbytek. */
  advance_balance?: PurchaseAdvanceBalance | null
  /** Bankovní úhrady dokladu (POSTED bank zápisy) — proklik na bankovní výpis. */
  bank_payments?: PurchaseInvoiceBankPayment[] | null
  /** Hotovostní úhrady dokladu (POSTED pokladní doklady) — proklik na pokladnu + deník. */
  cash_payments?: PurchaseInvoiceCashPayment[] | null
  /** Úhrady zápočtem proti účtu (355/365 apod.) — proklik na zaúčtování zápočtu. */
  settlement_payments?: PurchaseInvoiceSettlementPayment[] | null
  /**
   * Ručně/legacy uhrazeno (status='paid') BEZ evidované úhrady (banka, pokladna, zápočet
   * proti účtu) a bez zápočtu, který by závazek v deníku vyrovnal celý (dohoda, dobropis).
   * FE zobrazí výrazné upozornění.
   */
  mark_paid_unposted?: boolean
  /** Některá spárovaná bankovní platba není zaúčtovaná → závazek 321 zůstává otevřený. */
  bank_payments_unposted?: boolean
  /**
   * Konečná faktura navázaná na zálohovou fakturu, jejíž úhrada není zaúčtovaná
   * (podvojné účetnictví) — zúčtování 321/314 v zápisu faktury proto chybí.
   */
  linked_advance_unpaid?: boolean
  /** Vyúčtovací faktura bez vazby: existuje nespárovaná záloha téhož dodavatele? */
  has_advance_candidates?: boolean
  /** Konečná faktura k záloze s DDKP bez odpočtu zálohy (hrozí dvojí odpočet DPH). */
  advance_deduction_missing?: boolean
  /** Záloha bez vyúčtování: existuje nepropojená finální faktura téhož dodavatele? */
  has_settlement_candidates?: boolean
  /**
   * Záloha/DDKP zůstává nespárovaná, ale na 314 je otevřený zůstatek a od stejného
   * dodavatele existuje nespárovaná faktura, která k němu pravděpodobně patří (task #17).
   * `remaining_vat_on_343` je vyplněné jen u DDKP (document_kind='tax_document') — kolik
   * DPH z kandidátní faktury zbývá doúčtovat na 343 nad rámec už uplatněné DPH z DDKP.
   */
  unsettled_notice?: {
    paid_amount: number
    candidate: {
      id: number
      varsymbol: string | null
      vendor_invoice_number: string | null
      total_with_vat: number
    }
    remaining_vat_on_343: number | null
    message: string
  } | null
  /**
   * Diagnostický popis problému z AI extrakce (např. AI sečetla mezisoučty
   * jako další položky → suma řádků se výrazně liší od AI-vráceného totalu).
   * NULL = vše OK / faktura nebyla AI-importována.
   */
  extraction_warning: string | null
  /** Strukturované návrhy ke kontrole — maže se spolu s extraction_warning. */
  extraction_review?: ExtractionReview | null
  /** Proč doklad potřebuje okno kontroly vytěžení (jen detail; v seznamu s include_review). */
  review?: PurchaseInvoiceReview
  created_by: number
  created_at: string
  updated_at: string
  /**
   * Non-blocking varování z create/update endpointu (kódy překládané přes
   * t('purchase_invoice.warning.<code>')). Např. `credit_note_positive_total`
   * = dobropis má kladný součet (dvojí negace znaménka). Viz issue #35.
   */
  _warnings?: string[]
  /** Detaily k vybraným `_warnings` kódům pro interpolaci v UI (§C kurz vs ČNB). */
  _warning_meta?: {
    exchange_rate_cnb_deviation?: CnbRateDeviationMeta
    exchange_rate_not_reloaded?: ExchangeRateNotReloadedMeta
    vendor_invoice_likely_duplicate?: { matches: VendorInvoiceLikelyDuplicate[] }
  }
  /** Metadata k serverem provedenému přenačtení kurzu (migrace 1303). */
  _meta?: {
    exchange_rate?: ResolvedExchangeRateMeta
  }
  /** Výsledek hotovostního vyrovnání z posledního uložení (migrace 1327). */
  _cash_settlement?: CashSettlementResult
  // Joined fields
  vendor_company_name?: string
  vendor_ic?: string | null
  /** DIČ dodavatele, se kterým doklad jde do Knihy DPH a KH (snapshot dokladu, jinak karta). */
  vendor_dic?: string | null
  /** DIČ na aktuální kartě dodavatele. */
  vendor_card_dic?: string | null
  /** Plátcovství podle aktuální karty dodavatele (0/1). */
  vendor_current_is_vat_payer?: boolean | number | null
  /** Údaje dodavatele na dokladu proti kartě (detail dokladu). */
  vendor_dic_check?: PartnerDocumentCheck | null
  vendor_main_email?: string
  vendor_language?: 'cs' | 'en'
  /** Ruční rekapitulace DPH dle dokladu (§ 73). NULL = počítá se standardně. */
  vat_overrides: PurchaseVatOverride[] | null
  /** Volitelné rozdělení rekapitulace DPH na účetní a odpočtové režimy. */
  vat_allocations: PurchaseVatAllocation[]
  /** Nárok a členění, se kterými doklad do evidence DPH opravdu jde (rozpis má přednost před hlavičkou). */
  vat_treatment?: PurchaseVatTreatment
  // Related
  items: PurchaseInvoiceItem[]
  vat_breakdown: PurchaseVatBreakdownRow[]
  totals: PurchaseInvoiceTotals
  /** Zámek dokladu (F6) — jediný zdroj pravdy je BE, FE nic nedopočítává. Optional = BC. */
  locked?: DocumentLock
}

export interface PurchaseInvoiceListItem {
  payment_registry_check?: PurchasePaymentRegistryCheck | null
  country?: string | null
  note_above_items?: string | null
  note_below_items?: string | null
  journal_notes?: string[]
  document_tags?: string[]
  vat_classification_codes?: string[]
  vat_return_lines?: string[]
  payment_variable_symbol?: string | null
  payment_method?: PaymentMethod
  id: number
  supplier_id: number
  vendor_id: number
  varsymbol: string | null
  vendor_invoice_number: string
  document_kind: PurchaseDocumentKind
  issue_date: string
  tax_date: string | null
  due_date: string
  received_at: string
  currency_id: number
  currency: string
  currency_symbol?: string
  currency_decimals?: number
  exchange_rate: number | null
  exchange_rate_date: string | null
  total_without_vat: number
  total_vat: number
  total_with_vat: number
  advance_paid_amount: number
  amount_to_pay: number
  /** Uhrazeno / zbývá uhradit v měně dokladu. */
  paid_amount?: number
  remaining_amount?: number
  /** Uhrazeno s rozdílem: stav paid, ale zbytek po úhradách je vyšší než 1 Kč. */
  paid_shortfall?: boolean
  overpaid?: boolean
  status: PurchaseInvoiceStatus
  approval_status?: PurchaseApprovalStatus
  approval_workflow_status?: PurchaseApprovalStatus | 'blocked' | 'returned'
  booked_at: string | null
  paid_at: string | null
  cancelled_at: string | null
  /** Nárok na odpočet DPH (full/none/proportional) — pro doplňkový sloupec listu. */
  vat_deduction?: VatDeduction
  vat_deduction_percent?: number
  tax_deductible?: boolean
  /** Název + kód kategorie nákladu (LEFT JOIN expense_categories v list SELECTu). */
  expense_category_label?: string | null
  expense_category_code?: string | null
  vendor_company_name: string
  vendor_ic: string | null
  vendor_dic?: string | null
  month_bucket: string
  project_name?: string | null
  kh_sections?: string[]
  vat_breakdown?: Array<{ rate: number; base: number; vat: number }>
  debit_accounts?: string[]
  credit_accounts?: string[]
  dimension_labels?: string[]
  /** §DM — aspoň jedna položka je drobný majetek (EXISTS v list SELECTu) → ikonka v seznamu. */
  has_small_asset?: boolean
  extraction_warning: string | null
  /** Jen s include_review — chybějící povinná dimenze se v seznamu počítá jen u konceptů. */
  review?: PurchaseInvoiceReview
  payment_ordered_at: string | null
  /** Zámek dokladu (F6) — jediný zdroj pravdy je BE, FE nic nedopočítává. Optional = BC. */
  locked?: DocumentLock
}

export interface PurchaseMonthGroup {
  month: string
  count: number
  totals_per_currency: Array<{
    currency: string
    without_vat: number
    vat: number
    with_vat: number
  }>
  invoices: PurchaseInvoiceListItem[]
}

export type PurchaseClonePreview = Omit<PurchaseInvoicePayload, 'items' | 'received_at' | 'vendor_is_vat_payer' | 'cloned_from_id'> & {
  vendor_company_name?: string | null
  vendor_is_vat_payer?: boolean | null
  received_at: null
  tax_date: null
  varsymbol: null
  payment_variable_symbol: ''
  items: Array<Partial<PurchaseInvoiceItem> & { description: string; item_kind?: 'standard' | 'text' }>
}

export interface PurchaseInvoicePayload {
  cloned_from_id?: number
  /** Řada z číselníku (jen doklad bez čísla); vynechané = beze změny, null = výchozí řada. */
  number_series_id?: number | null
  /** Staging originál, který účetní tímto ručním zápisem zpracovává. */
  submission_id?: number
  /** Vědomě potvrzená shoda čísla dokladu u dodavatele (platby platebního kalendáře). */
  allow_duplicate_number?: boolean
  vendor_id: number
  vendor_invoice_number: string
  document_kind?: PurchaseDocumentKind
  varsymbol?: string | null
  issue_date: string
  tax_date?: string | null
  delivery_date?: string | null
  due_date: string
  received_at?: string
  currency_id: number
  exchange_rate?: number | null
  exchange_rate_date?: string | null
  exchange_rate_source?: ExchangeRateSource
  reverse_charge?: boolean
  prices_include_vat?: boolean
  is_fixed_asset?: boolean
  /** Snapshot plátcovství dodavatele k datu plnění (migrace 0133). */
  vendor_is_vat_payer?: boolean
  vat_deduction?: VatDeduction
  vat_deduction_percent?: number
  stock_vat_reduced?: boolean
  tax_deductible?: boolean
  language?: 'cs' | 'en'
  note_above_items?: string | null
  note_below_items?: string | null
  advance_paid_amount?: number
  advance_overpayment?: boolean
  rounding?: number
  payment_currency_id?: number | null
  payment_exchange_rate?: number | null
  paid_amount_payment_ccy?: number | null
  paid_amount_invoice_ccy?: number | null
  exchange_diff_base?: number | null
  vat_classification_code?: string | null
  expense_category_id?: number | null
  /** Zakázka (issue #29). */
  project_id?: number | null
  /** Dobropis (credit_note): ID opravované přijaté faktury (migrace 1096). */
  parent_purchase_invoice_id?: number | null
  /** Jen při založení: záloha, kterou nová konečná faktura vyúčtovává (u uloženého dokladu link-advance). */
  advance_purchase_invoice_id?: number | null
  /** Jen při založení: víc záloh téhož dodavatele, které nová konečná faktura vyúčtovává. */
  advance_purchase_invoice_ids?: number[]
  /** Ruční rekapitulace DPH dle dokladu (§ 73). null/[] = počítat standardně. */
  vat_overrides?: PurchaseVatOverride[] | null
  /** Prázdné pole = použít hlavičkový režim faktury. */
  vat_allocations?: PurchaseVatAllocation[]
  /** Platební účet dodavatele pro QR platbu (migrace 0107). */
  payment?: {
    account_number?: string | null
    bank_code?: string | null
    iban?: string | null
    bic?: string | null
    variable_symbol?: string | null
    source?: PaymentAccountSource
  }
  /**
   * Forma úhrady (migrace 1128). Backend jí u téhle cesty vždy nastaví
   * `payment_method_source = 'manual'` — volba v editoru je vědomý úkon účetní.
   */
  payment_method?: PaymentMethod
  /**
   * Hotovostní vyrovnání (migrace 1327) — pokladna pro úhradu hotově.
   * Zapisuje se jen když je klíč přítomen; null volbu i dřív založený VPD zruší.
   */
  cash_register_id?: number | null
  items: Array<{
    item_kind?: 'standard' | 'text'
    description: string
    quantity: number
    unit: string
    duration_minutes?: number | null
    unit_price_without_vat: number
    vat_rate_id: number
    order_index: number
    vat_classification_code?: string | null
    expense_kind?: ExpenseKind | null
    accrual_from?: string | null
    accrual_to?: string | null
    stock_item_id?: number | null
    stock_direct_consumption?: boolean
    advance_purchase_invoice_id?: number | null
  }>
}

/**
 * Řádek odpočtu zálohy podle DDKP (GET /purchase-invoices/advance-deduction-lines). Částky záporné.
 * Záloha z počátečních stavů DDKP v systému nemá: řádek je navržený z její částky (`opening_balance`).
 */
export interface PurchaseAdvanceDeductionLine {
  tax_document_id: number | null
  tax_document_number: string | null
  opening_balance?: boolean
  vat_rate_id: number
  vat_rate: number
  vat_classification_code: string | null
  base: number
  vat: number
  gross: number
}

/**
 * Odečtení zálohy konečnou fakturou (GET /purchase-invoices/advance-deduction-lines). Zálohu
 * s DDKP může odečítat víc konečných faktur postupně: `total` = DDKP s DPH, `drawn` = odpočet
 * ostatních faktur, `remaining` = zbytek, `lines` = řádky za `amount` (bez ní celý zbytek).
 */
export interface PurchaseAdvanceDeduction {
  advance_id: number
  opening_balance: boolean
  /** Proč je záloha z počátečních stavů (vazba na otevírací zápis / uhrazená před začátkem účetnictví). */
  opening_reason: 'opening_entry' | 'before_accounting_start' | null
  tax_document: boolean
  total: number
  drawn: number
  remaining: number
  amount: number
  lines: PurchaseAdvanceDeductionLine[]
}

export interface PurchaseListFilters extends DocumentListFilterParams {
  has_visual_document?: '0' | '1'
  has_structured_source?: '0' | '1'
  include_vat_classification?: boolean
  include_journal_notes?: boolean
  include_document_tags?: boolean
  sort_key?: string
  sort_dir?: 'asc' | 'desc'
  group_by_month?: boolean
  include_kh?: boolean
  include_vat_breakdown?: boolean
  include_posting_accounts?: boolean
  include_dimensions?: boolean
  /** Doplnit `review` — proč doklad potřebuje kontrolu vytěžení. */
  include_review?: boolean
  status?: PurchaseInvoiceStatus | PurchaseInvoiceStatus[]
  document_kind?: PurchaseDocumentKind | PurchaseDocumentKind[]
  vendor_id?: number
  /** Zakázka (issue #29); 'none' = doklady bez zakázky. */
  project_id?: number | 'none'
  year?: number
  month?: number
  date_from?: string
  date_to?: string
  currency?: string
  unpaid_only?: boolean
  overdue?: boolean
  /**
   * Neuhrazené K DATU X (YYYY-MM-DD) — na rozdíl od `unpaid_only` (dnešní status) jde
   * o stav, jaký doklad měl k historickému dni: vystavený do X, u kterého k X nebyl
   * uhrazen celý `amount_to_pay`. Stejná definice jako v Saldokontu (BE zdroj pravdy
   * je společný), ať si sestavy neodporují.
   */
  unpaid_as_of?: string
  /** Bez zaúčtované úhrady (banka ani pokladna) — odhalí ručně/legacy uhrazené doklady. */
  unmatched?: boolean
  /** Uhrazené doklady, které evidované úhrady nepokrývají (nedoplatek). */
  paid_shortfall?: boolean
  needs_review?: boolean
  /** Souhrnný stav schvalování (F6). */
  approval_status?: Exclude<PurchaseApprovalStatus, 'none'> | 'returned' | 'blocked' | 'awaiting' | 'declined'
  /** '1' = předané k úhradě, '0' = nepředané (odvozeno z payment_ordered_at). */
  payment_ordered?: '1' | '0'
  /** Zaúčtování (jen podvojné účetnictví): '1' = zaúčtováno, '0' = nezaúčtováno. */
  booked?: '1' | '0'
  /** Filtr na dávku hromadného AI importu (#232). */
  import_batch_id?: string
  /**
   * Hodnoty dimenzí oddělené čárkou (max 10). Doklad vyhovuje, když hodnotu (nebo
   * podřízenou) má na hlavičce, na položce nebo ve splitu; rozdělený doklad se ukáže celý.
   */
  dimension_value_id?: string
  /** false = jen vybrané hodnoty bez podřízených (výchozí je včetně podřízených). */
  dimension_descendants?: boolean
  q?: string
  page?: number
  per_page?: number
}

export interface ImportBatch {
  import_batch_id: string
  created_at: string
  count: number
}

export interface PurchaseListMeta {
  total: number
  page?: number
  per_page?: number
  pages?: number
}

export interface InboxScanResultDetail {
  file: string
  status: 'created' | 'imported' | 'queued' | 'skipped' | 'failed' | 'rejected' | 'mapper_pending' | 'config_missing' | 'inbox_missing' | 'limit_reached'
  reason?: string
  purchase_invoice_id?: number
  submission_id?: number
  isdoc_invoice_count?: number
  supplier_ic?: string | null
  /** PDF spárované s ISDOC podle shodného základu jména (bez volání AI). */
  paired_pdf?: string | null
  /** Upozornění na nesoulad PDF s daty nebo problém při přesunu originálů. */
  warning?: string
}

export interface InboxScanResult {
  already_running?: boolean
  moved?: number
  created: number
  queued?: number
  skipped: number
  failed: number
  dry_run: boolean
  inbox_dir: string
  details: InboxScanResultDetail[]
}

export interface PurchaseRenumberRow {
  filed_kh_section?: string
  filed_kh_aggregate_period?: boolean
  id: number
  varsymbol: string
  vendor_invoice_number: string
  vendor_name: string
  document_kind: PurchaseDocumentKind
  issue_date: string
  received_at: string
  tax_date: string
  /** Datum podle zvolené volby, podle kterého se doklad vybral a seřadil. */
  date: string
  /** Doklad zvolené datum nemá, řadí se podle data vystavení. */
  date_fallback: boolean
  new_varsymbol?: string
  series?: string
  changed?: boolean
  /** Období (YYYYMM, u roční řady YYYY) automatického čísla jiného měsíce, které doklad opouští. */
  from_period?: string | null
  reason?: 'year_closed' | 'period_closed' | 'period_closing' | 'date_locked' | 'manual_number' | 'date_other_month'
    | 'document_locked' | 'number_month_locked' | 'month_locked' | 'native_series' | 'number_outside_period'
}

/** Datum pro číslování přijatých dokladů (nastavení firmy i přečíslování): vystavení, přijetí, DUZP. */
export type PurchaseRenumberBasis = 'issue' | 'received' | 'tax'

export interface PurchaseRenumberPlan {
  plan_hash?: string
  period: string
  date_basis: PurchaseRenumberBasis
  changes: PurchaseRenumberRow[]
  kept: PurchaseRenumberRow[]
  blocked: PurchaseRenumberRow[]
}


/** Záloha k navázání samostatného DDKP (GET /purchase-invoices/{id}/tax-document-advance-candidates). */
export interface TaxDocumentAdvanceCandidate {
  id: number
  varsymbol: string | null
  vendor_invoice_number: string | null
  issue_date: string
  status: string
  total_with_vat: number
  /** Součet DDKP už navázaných na zálohu. */
  covered: number
  remaining: number
  /** DDKP se vejde do zbytku zálohy. */
  fits: boolean
  /** Návrh podle pravidla párování; `key` = klíč, podle kterého. */
  suggested: boolean
  key: 'advance_number_in_text' | 'same_vendor_document_number' | 'vendor_amount_payment_date' | null
}

export const purchaseInvoicesApi = {
  previewPaymentRegistry: (input: { vendor_id: number; invoice_id?: number | null; account_number: string; bank_code: string; iban: string }) =>
    api.post<{ account_verified: PaymentAccountVerified; checked_at: string | null; unreliable: boolean | null }>(
      '/purchase-invoices/payment-registry/preview', input,
    ).then(r => r.data),
  listGrouped: (filters: PurchaseListFilters = {}) => {
    const params = purchaseListFilterParams(filters)
    if (filters.page)        params.page                   = filters.page
    if (filters.per_page)    params.per_page               = filters.per_page
    if (filters.sort_key)    params.sort_key               = filters.sort_key
    if (filters.sort_dir)    params.sort_dir               = filters.sort_dir
    if (filters.group_by_month === false) params['filter[group_by_month]'] = 0
    if (filters.include_kh) params['filter[include_kh]'] = 1
    if (filters.include_vat_classification) params['filter[include_vat_classification]'] = 1
    if (filters.include_journal_notes) params['filter[include_journal_notes]'] = 1
    if (filters.include_document_tags) params['filter[include_document_tags]'] = 1
    if (filters.include_vat_breakdown) params['filter[include_vat_breakdown]'] = 1
    if (filters.include_posting_accounts) params['filter[include_posting_accounts]'] = 1
    if (filters.include_dimensions) params['filter[include_dimensions]'] = 1
    if (filters.include_review) params['filter[include_review]'] = 1
    return api.get<{ data: PurchaseMonthGroup[]; meta: PurchaseListMeta; insights?: DocumentListInsights }>(
      '/purchase-invoices',
      { params },
    ).then(r => r.data)
  },

  clonePreview: (id: number) => api.get<PurchaseClonePreview>(`/purchase-invoices/${id}/clone`).then(r => r.data),
  get:    (id: number) => api.get<PurchaseInvoice>(`/purchase-invoices/${id}`).then(r => r.data),
  openingBalance: (id: number) =>
    api.get<{ opening_balance: OpeningBalanceState }>(`/purchase-invoices/${id}/opening-balance`).then(r => r.data.opening_balance),
  markOpeningBalance: (id: number) =>
    api.put<{ opening_balance: OpeningBalanceState }>(`/purchase-invoices/${id}/opening-balance`).then(r => r.data.opening_balance),
  unmarkOpeningBalance: (id: number) =>
    api.delete<{ opening_balance: OpeningBalanceState }>(`/purchase-invoices/${id}/opening-balance`).then(r => r.data.opening_balance),
  items:(id: number) => api.get<{ items: PurchaseInvoiceItem[] }>(`/purchase-invoices/${id}/items`).then(r => r.data.items),
  preview: (id: number) => api.get<JournalSourceSummary>(`/purchase-invoices/${id}/preview`).then(r => r.data),
  acceptAiPostingSuggestion: (id: number, override?: Partial<AiPostingSuggestion['payload']>) =>
    api.post<{ status: 'accepted'; applied: AiPostingSuggestion['payload'] }>(
      `/ai/suggestions/${id}/accept`, override ? { override } : {},
    ).then(r => r.data),
  rejectAiPostingSuggestion: (id: number) =>
    api.post<{ status: 'rejected' }>(`/ai/suggestions/${id}/reject`, {}).then(r => r.data),
  /**
   * §DM — návrhy druhu nákladu pro položky dokladu (read-only, nic neúčtuje).
   * Jen podvojné účetnictví; u daňové evidence vrací BE 4xx → volající to smí ignorovat.
   */
  expenseSuggestions: (id: number) =>
    api.get<ExpenseSuggestionsResponse>(
      `/accounting/purchase-invoices/${id}/expense-suggestions`,
    ).then(r => r.data),
  create: (payload: PurchaseInvoicePayload) =>
    api.post<PurchaseInvoice>('/purchase-invoices', payload).then(r => r.data),

  /** Platební kalendář (issue #140): další platby se stejným číslem dokladu podle vzoru {id}. */
  createPaymentCalendar: (id: number, installments: Array<{ due_date: string; amount: number }>) =>
    api.post<{ created_ids: number[] }>(`/purchase-invoices/${id}/payment-calendar`, { installments }).then(r => r.data),

  /**
   * Deterministický jednosouborový import z editoru nové PF. Nevstupuje do admin
   * dávkového importu ani do AI: podporuje .isdoc, .isdocx a PDF/A-3 s embedded ISDOC.
   */
  importStructured: (file: File) => {
    const fd = new FormData()
    fd.append('file', file, file.name)
    return api.post<StructuredPurchaseImportResult>(
      '/purchase-invoices/import-structured',
      fd,
      { headers: { 'Content-Type': 'multipart/form-data' } },
    ).then(r => r.data)
  },

  /**
   * `forceMode` je povinný u vynucené úpravy zaúčtovaného dokladu v uzavřeném období
   * (server jinak vrací 422 force_mode_required).
   */
  update: (id: number, payload: PurchaseInvoicePayload, force = false, forceMode?: PurchaseForceMode) =>
    api.put<PurchaseInvoice>(
      `/purchase-invoices/${id}`,
      payload,
      { params: { ...(force ? { force: 1 } : {}), ...(force && forceMode ? { force_mode: forceMode } : {}) } },
    ).then(r => r.data),
  delete: (id: number, force = false) =>
    api.delete<{ ok: boolean; pdf_deleted?: boolean }>(
      `/purchase-invoices/${id}${force ? '?force=1' : ''}`,
    ).then(r => r.data),

  setItems: (id: number, items: PurchaseInvoicePayload['items']) =>
    api.put<PurchaseInvoice>(`/purchase-invoices/${id}/items`, { items }).then(r => r.data),

  setExchangeRate: (id: number, rate: number | null, rateDate: string | null, source: ExchangeRateSource = 'user') =>
    api.post<PurchaseInvoice>(`/purchase-invoices/${id}/exchange-rate`, {
      rate, rate_date: rateDate, source,
    }).then(r => r.data),

  transition: (id: number, target: PurchaseInvoiceStatus, paidDate?: string) =>
    api.post<PurchaseInvoice>(`/purchase-invoices/${id}/transition`, {
      target,
      ...(target === 'paid' ? { paid_date: paidDate || appIsoDate() } : {}),
    }).then(r => r.data),

  /** Bez `section` smaže celé hlášení, se `section` jen tuto jeho část (vyřešený bod). */
  dismissExtractionWarning: (id: number, section?: string) =>
    api.post<PurchaseInvoice>(`/purchase-invoices/${id}/dismiss-extraction-warning`, section ? { section } : undefined)
      .then(r => r.data),

  /**
   * Oprava DPH zařazení (nárok na odpočet, klasifikace hlavičky, položek a rozpisu) bez
   * storna, i u zaúčtovaného dokladu. `force` přebije uzavřené období (správce),
   * `forceMode: 'reconcile'` stornuje a přeúčtuje zápis do běžného období.
   */
  changeVatTreatment: (id: number, payload: PurchaseVatTreatmentPayload, opts: { force?: boolean; forceMode?: 'reconcile' } = {}) =>
    api.post<PurchaseInvoice & { _repost?: { entry_id: number }; _reconcile?: { new_entry_id: number } }>(
      `/purchase-invoices/${id}/vat-treatment`,
      payload,
      { params: { ...(opts.force ? { force: 1 } : {}), ...(opts.forceMode ? { force_mode: opts.forceMode } : {}) } },
    ).then(r => r.data),

  /** Druh nákladu po položkách — kontrolní okno po AI importu, i u zaplaceného dokladu. */
  setExpenseKinds: (id: number, items: { id: number; expense_kind: ExpenseKind | null; expense_account_code?: string | null; vat_classification_code?: string }[]) =>
    api.put<PurchaseInvoice & { _repost?: { entry_id: number } }>(`/purchase-invoices/${id}/expense-kinds`, { items })
      .then(r => r.data),

  /**
   * Náhled přečíslování měsíce (period = 'RRRR-MM') podle zvoleného data. Bez volby
   * platí volba uložená při posledním přečíslování (vrací se v date_basis).
   */
  renumberPreview: (period: string, dateBasis?: PurchaseRenumberBasis, selection?: RenumberSelection) =>
    api.get<PurchaseRenumberPlan>('/purchase-invoices/renumber', { params: { ...selection, period, date_basis: dateBasis } }).then(r => r.data),

  /** Přečíslování měsíce podle zvoleného data; volba se uloží firmě. */
  renumber: (period: string, dateBasis?: PurchaseRenumberBasis, selection?: RenumberSelection) =>
    api.post<PurchaseRenumberPlan & { renumbered: number }>('/purchase-invoices/renumber', { ...selection, period, date_basis: dateBasis }).then(r => r.data),

  /** Rychlá změna typu dokladu (#232) — oprava AI klasifikace po importu. */
  setDocumentKind: (id: number, documentKind: PurchaseDocumentKind) =>
    api.post<PurchaseInvoice>(`/purchase-invoices/${id}/document-kind`, {
      document_kind: documentKind,
    }).then(r => r.data),

  /**
   * Zařazení dokladu k zakázce (issue #29). Funguje i u ZAÚČTOVANÉ faktury — zakázka
   * je analytická dimenze, takže se jen přerazítkují řádky deníku (§35 se neporušuje).
   */
  setProject: (id: number, projectId: number | null) =>
    api.post<PurchaseInvoice>(`/purchase-invoices/${id}/project`, {
      project_id: projectId,
    }).then(r => r.data),

  /** Posledních N dávek hromadného AI importu (#232) — pro „dohledat import". */
  listImportBatches: (limit = 20) =>
    api.get<{ data: ImportBatch[] }>('/purchase-invoices/import-batches', { params: { limit } })
      .then(r => r.data.data),

  // „Zaplatit pomocí QR" — QR z uloženého účtu (GET), jednorázové lazy doplnění
  // účtu z ISDOC/AI (POST), ruční editace účtu (PUT).
  paymentQr: (id: number, confirmation?: string) =>
    api.get<PaymentQrResponse>(`/purchase-invoices/${id}/payment-qr`, {
      params: { vat_confirmation: confirmation },
    }).then(r => r.data),
  extractPaymentAccount: (id: number) =>
    api.post<PaymentQrResponse>(`/purchase-invoices/${id}/payment-qr/extract-account`).then(r => r.data),
  updatePaymentAccount: (id: number, payload: Partial<PaymentQrAccount>) =>
    api.put<PaymentQrResponse>(`/purchase-invoices/${id}/payment-account`, payload).then(r => r.data),

  // Propojení se zálohovou fakturou (advance) — proti dvojímu započtení nákladu
  advanceCandidates: (id: number) =>
    api.get<{ candidates: PurchaseInvoiceBrief[] }>(`/purchase-invoices/${id}/advance-candidates`)
      .then(r => r.data.candidates),
  // Opačný směr — z detailu zálohy nabídni nepropojené vyúčtovací faktury téhož dodavatele
  settlementCandidates: (id: number) =>
    api.get<{ candidates: PurchaseInvoiceBrief[] }>(`/purchase-invoices/${id}/settlement-candidates`)
      .then(r => r.data.candidates),
  // append = přidat další zálohu k už navázaným (konečná faktura vyúčtuje víc záloh).
  linkAdvance: (id: number, advanceId: number, opts?: { append?: boolean }) =>
    api.post<PurchaseInvoice>(`/purchase-invoices/${id}/link-advance`,
      opts?.append ? { advance_id: advanceId, append: true } : { advance_id: advanceId })
      .then(r => r.data),
  // Bez advanceId odpojí všechny navázané zálohy.
  unlinkAdvance: (id: number, advanceId?: number) =>
    api.delete<PurchaseInvoice>(`/purchase-invoices/${id}/link-advance`,
      advanceId !== undefined ? { params: { advance_id: advanceId } } : undefined).then(r => r.data),
  // Samostatný DDKP → uhrazená záloha (vazba parent_purchase_invoice_id bez úpravy dokladu).
  taxDocumentAdvanceCandidates: (id: number) =>
    api.get<{ candidates: TaxDocumentAdvanceCandidate[] }>(`/purchase-invoices/${id}/tax-document-advance-candidates`)
      .then(r => r.data.candidates),
  linkTaxDocumentAdvance: (id: number, advanceId: number) =>
    api.post<PurchaseInvoice>(`/purchase-invoices/${id}/tax-document-advance`, { advance_id: advanceId }).then(r => r.data),
  unlinkTaxDocumentAdvance: (id: number) =>
    api.delete<PurchaseInvoice>(`/purchase-invoices/${id}/tax-document-advance`).then(r => r.data),
  dismissAdvanceSuggestion: (id: number) =>
    api.delete<PurchaseInvoice>(`/purchase-invoices/${id}/advance-suggestion`).then(r => r.data),
  // Nová (neuložená) konečná faktura: zálohy dodavatele k navázání při uložení.
  newInvoiceAdvanceCandidates: (params: { vendor_id: number; currency_id: number; total?: number }) =>
    api.get<{ candidates: PurchaseInvoiceBrief[] }>('/purchase-invoices/advance-candidates', { params })
      .then(r => r.data.candidates),
  // Řádky odpočtu zálohy podle jejích DDKP (prázdné = záloha bez DDKP). `final_id` = uložená
  // konečná faktura (její odpočty se do čerpání ostatních nepočítají), `amount` = odečítaná
  // část zálohy s DPH (bez ní celý zbytek), `invoice_total` = neuložená částka faktury s DPH
  // před odpočtem (část zálohy nad ni server odmítne, kromě celého zbytku).
  advanceDeduction: (advanceId: number, opts: { final_id?: number | null; amount?: number | null; invoice_total?: number | null; overpayment?: boolean | null } = {}) =>
    api.get<PurchaseAdvanceDeduction>('/purchase-invoices/advance-deduction-lines', {
      params: {
        advance_id: advanceId,
        ...(opts.final_id ? { final_id: opts.final_id } : {}),
        ...(opts.amount !== undefined && opts.amount !== null ? { amount: opts.amount } : {}),
        ...(opts.invoice_total !== undefined && opts.invoice_total !== null ? { invoice_total: opts.invoice_total } : {}),
        ...(opts.overpayment !== undefined && opts.overpayment !== null ? { overpayment: opts.overpayment ? 1 : 0 } : {}),
      },
    }).then(r => r.data),

  uploadPdf: (id: number, file: File) => {
    const fd = new FormData()
    fd.append('file', file, file.name)
    return api.post<{ ok: boolean; pdf_path: string; pdf_hash: string; pdf_size_bytes: number; pdf_original_name: string }>(
      `/purchase-invoices/${id}/pdf`,
      fd,
      { headers: { 'Content-Type': 'multipart/form-data' } },
    ).then(r => r.data)
  },

  deletePdf: (id: number) =>
    api.delete<{ ok: boolean; file_deleted: boolean; still_used_by: number }>(
      `/purchase-invoices/${id}/pdf`,
    ).then(r => r.data),

  activity: (id: number) =>
    api.get<Array<{
      id: number; user_id: number | null; user_name: string | null;
      action: string; payload: Record<string, unknown> | null; created_at: string;
    }>>(`/purchase-invoices/${id}/activity`).then(r => r.data),

  pdfUrl: (id: number, inline = false) => {
    // Přímá navigace v prohlížeči — supplier_id v query param (X-Supplier-Id header se neposílá).
    // inline=true → Content-Disposition: inline (iframe preview; bez tohoto Edge/IE blokuje pro attachment).
    const sid = requestSupplierId()
    const params = new URLSearchParams()
    if (sid && /^\d+$/.test(sid)) params.set('supplier_id', sid)
    if (inline) params.set('inline', '1')
    const qs = params.toString()
    return `/api/purchase-invoices/${id}/pdf${qs ? '?' + qs : ''}`
  },
  /** URL ke stažení strojového zdrojového originálu (ISDOC/ISDOCX/…) — vždy attachment. */
  sourceUrl: (id: number) => {
    const sid = requestSupplierId()
    const params = new URLSearchParams()
    if (sid && /^\d+$/.test(sid)) params.set('supplier_id', sid)
    const qs = params.toString()
    return `/api/purchase-invoices/${id}/source${qs ? '?' + qs : ''}`
  },

  /** Naše vygenerované PDF (mPDF z dat). Když nemáme originál nebo chceme vlastní layout. */
  ourPdfUrl: (id: number, inline = false) => {
    const sid = requestSupplierId()
    const params = new URLSearchParams()
    if (sid && /^\d+$/.test(sid)) params.set('supplier_id', sid)
    if (inline) params.set('inline', '1')
    const qs = params.toString()
    return `/api/purchase-invoices/${id}/our-pdf${qs ? '?' + qs : ''}`
  },

  /** ISDOC XML export přijaté faktury (role inversion — vendor=supplier, my=customer). */
  isdocUrl: (id: number) => {
    const sid = requestSupplierId()
    const params = new URLSearchParams()
    if (sid && /^\d+$/.test(sid)) params.set('supplier_id', sid)
    const qs = params.toString()
    return `/api/purchase-invoices/${id}/isdoc${qs ? '?' + qs : ''}`
  },

  /** Pohoda XML export přijaté faktury (dataPackItem s `<pur:purchase>`). */
  pohodaUrl: (id: number) => {
    const sid = requestSupplierId()
    const params = new URLSearchParams()
    if (sid && /^\d+$/.test(sid)) params.set('supplier_id', sid)
    const qs = params.toString()
    return `/api/purchase-invoices/${id}/pohoda${qs ? '?' + qs : ''}`
  },

  // ── Přílohy: link/unlink DMS dokumentů (Epic F7) ──
  // Vazba přes document_links(entity_type='purchase_invoice'); fixní pdf_*/source_*
  // sloupce PF netknuté (subsystém B).
  listDmsDocuments: (id: number) =>
    api.get<{ documents: DocItem[] }>(`/purchase-invoices/${id}/documents`).then(r => r.data.documents ?? []),
  linkDmsDocument: (id: number, documentId: number) =>
    api.post<{ documents: DocItem[] }>(`/purchase-invoices/${id}/documents`, { document_id: documentId })
      .then(r => r.data.documents ?? []),
  unlinkDmsDocument: (id: number, documentId: number) =>
    api.delete<{ documents: DocItem[] }>(`/purchase-invoices/${id}/documents`, { params: { document_id: documentId } })
      .then(r => r.data.documents ?? []),

  scanInbox: (dryRun = false) =>
    api.post<InboxScanResult>('/purchase-invoices/scan-inbox', { dry_run: dryRun }).then(r => r.data),

  /**
   * Export přijatých faktur za měsíc nebo čtvrtletí.
   * Vrací URL pro přímou navigaci (axios by stáhl jako blob).
   */
  exportUrl: (
    period: { type: 'monthly'; year: number; month: number } | { type: 'quarterly'; year: number; quarter: number },
    dateBy: 'tax' | 'issue' | 'received' = 'tax',
    format: 'pdf-zip' | 'pohoda' | 'isdoc' | 'csv' = 'pdf-zip',
  ) => {
    const sid = requestSupplierId()
    const params = new URLSearchParams({
      period: period.type,
      year: String(period.year),
      format,
      date_by: dateBy,
    })
    if (period.type === 'quarterly') {
      params.set('quarter', String(period.quarter))
    } else {
      params.set('month', String(period.month))
    }
    if (sid && /^\d+$/.test(sid)) params.set('supplier_id', sid)
    return `/api/purchase-invoices/export?${params.toString()}`
  },

  /** Kniha přijatých faktur nad filtrem seznamu (bez stránkování). */
  bookUrl: (filters: PurchaseListFilters, format: 'pdf' | 'xlsx') => {
    const query = new URLSearchParams({ format })
    for (const [key, value] of Object.entries(purchaseListFilterParams(filters))) query.set(key, String(value))
    return `/api/purchase-invoices/book?${query.toString()}`
  },
}
