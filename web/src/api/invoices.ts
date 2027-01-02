import type { DocumentListFilterParams, DocumentListInsights } from './documentList'
import type { PartnerDocumentCheck } from './partnerIdentity'
import type { EntityTag } from './entityTags'
import type { WorkReportBillingSnapshot, WorkReportBillingPreview } from './workReportBilling'
import { requestSupplierId } from '@/workspace/supplierContext'
import { api } from './client'
import { invoiceListFilterParams } from './listQueries'
import type { DocumentLock } from './locks'
import type { EetCreditNoteRefundResult } from './eet'
import { appIsoDate } from '@/utils/date'

export type InvoiceType = 'invoice' | 'proforma' | 'credit_note' | 'cancellation' | 'tax_document' | 'penalty' | 'payment_calendar' | 'rent_calendar' | 'advance_calendar'

/** Jeden segment výpočtu úroku z prodlení (rozpad jen kvůli hranici kalendářního roku — sazba je napříč segmenty stejná). */
export interface PenaltyInterestSegment {
  from: string
  to: string
  days: number
  repo_rate: number
  annual_rate: number
  day_count_basis: number
  interest: number
}

/** Náhled výpočtu úroku z prodlení (NV č. 351/2013 Sb.). */
export interface PenaltyPreview {
  principal: number
  due_date: string
  as_of: string
  total_days: number
  total_interest: number
  surcharge_points: number
  segments: PenaltyInterestSegment[]
  source_invoice_id: number
  source_varsymbol: string
  currency: string
  /** Do kdy pokrývá dřívější (nestornovaná) penalizace tohoto dokladu — null když žádná není. */
  previously_covered_through: string | null
}
export type InvoiceStatus = 'draft' | 'issued' | 'sent' | 'reminded' | 'paid' | 'cancelled'
export type ApprovalStatus = 'none' | 'requested' | 'approved' | 'rejected'
/** Odvozený platební stav (#89) — počítá se z paid_total vs. amount_to_pay; null pro draft/cancelled. */
export type PaymentStatus = 'unpaid' | 'partially_paid' | 'paid' | 'overpaid'

/** Evidovaná platba faktury (#89). */
export interface InvoicePayment {
  id: number
  invoice_id: number
  paid_on: string
  amount: number
  currency: string
  variable_symbol: string | null
  bank_reference: string | null
  note: string | null
  source: 'manual' | 'mark_paid' | 'bank' | 'legacy' | 'cash' | 'settlement' | 'credit_note'
  bank_transaction_id: number | null
  bank_statement_id?: number | null
  bank_counterparty_name?: string | null
  tax_document_invoice_id: number | null
  tax_document_varsymbol?: string | null
  tax_document_status?: InvoiceStatus | null
  /** Nestornovaný pokladní doklad, ze kterého platba vznikla: ruší ji jen storno dokladu v Pokladně. */
  cash_document_number?: string | null
  /** Platbu založil převod z jiného systému (POHODA, Money S3). */
  taken_over?: boolean
  /** Převzatá platba bez protějšku v MyÚčtu: server ji nesmaže. */
  taken_over_locked?: boolean
  /** Úhrada minulého roku převzatá z POHODY: daňový doklad k ní se nevystavuje. */
  prior_year?: boolean
  /** Daň z platby přiznal původní program (POHODA minulý rok, Money S3): daňový doklad k ní se nevystavuje. */
  tax_declared_by_origin?: boolean
  /** Výplň Money S3 (úhrada bez dokladu úhrady): smaže ji správce nebo právo invoices.edit_issued v nezamčeném období. */
  money_s3_filler?: boolean
  created_at: string
}

export interface InvoicePaymentsResponse {
  payments: InvoicePayment[]
  bank_transactions: RelatedBankTransaction[]
  paid_total: number
  amount_to_pay: number
  remaining: number
  payment_status: PaymentStatus | null
}

export interface RelatedBankTransaction {
  id: number
  statement_id: number
  statement_source: 'gpc' | 'pdf' | 'email_notice' | 'idoklad' | 'bank_api' | 'import'
  posted_at: string
  amount: number
  currency: string | null
  variable_symbol: string | null
  constant_symbol: string | null
  specific_symbol: string | null
  counterparty_account: string | null
  counterparty_bank: string | null
  counterparty_name: string | null
  description: string | null
  bank_ref: string | null
  match_status: 'unmatched' | 'auto_exact' | 'auto_partial' | 'manual' | 'ignored'
}

/** Nespárovaná zálohová faktura (proforma) nabídnutá k propojení s daňovým dokladem. */
export interface AdvanceDrawdownCandidate {
  id: number
  varsymbol: string | null
  issue_date: string | null
  total_with_vat: number
  /** Nevyčerpaná částka zálohy s DPH (bez čerpání tohoto konceptu). */
  available: number
  /** Totéž bez DPH. */
  available_base?: number
  /** Kolik z ní koncept čerpá teď (s DPH / bez DPH). */
  drawn?: number
  drawn_base?: number
  /** Čísla daňových dokladů k platbě zálohy. */
  tax_documents?: string
  /** Podvojné účetnictví: úhrada zálohy je zaúčtovaná (banka, pokladna nebo počáteční stavy). */
  receipt_posted?: boolean
  payment_variable_symbol?: string | null
  /** Variabilní symbol platby zálohy odpovídá VS vyúčtování. */
  vs_match?: boolean
  /** Čerpání zálohy konečnými fakturami v saldokontu (Kč). */
  saldo_drawn?: number
  /** Zálohu nejde odečíst: čerpá ji faktura v saldokontu, nebo tato faktura sama čerpá zálohu v saldokontu. */
  saldo_blocked?: boolean
  /** Záloha je navržená k odečtení (shoda VS, úhrada zaúčtovaná, vystavená nejpozději k DUZP). */
  suggested?: boolean
}

/** Zálohy se stejným VS na kartě jiného klienta (nelze je odečíst, jen upozornit). */
export interface AdvanceVsOtherClient {
  client_id: number
  client_name: string
  advances: number
  total_with_vat: number
}

export interface AdvanceDrawdownSuggestions {
  variable_symbol: string | null
  suggested_ids: number[]
  suggested_gross: number
  header_advance_paid: number
  /** Hlavičková „Zaplaceno zálohou" odpovídá navrženým zálohám (null = hlavička je prázdná). */
  header_advance_matches: boolean | null
  /** Firma smí vystavit vyúčtování s přeplatkem k vrácení (Povolit vyúčtování s částkou k vyplacení). */
  refund_allowed: boolean
  other_clients: AdvanceVsOtherClient[]
}

export interface AdvanceVsPreviewRow {
  invoice_id: number
  varsymbol: string | null
  status: string
  client_id: number | null
  client_name: string | null
  currency: string | null
  variable_symbol: string | null
  amount_to_pay: number
  advances: Array<{ id: number; varsymbol: string | null; issue_date: string | null; available: number }>
  advances_gross: number
  amount_to_pay_after: number
  overpayment: number
  replace_header_advance: boolean
  ready: boolean
  reason: string | null
  message: string | null
  other_clients: AdvanceVsOtherClient[]
  applied?: boolean
}

export interface AdvanceVsBulkResult {
  invoices: AdvanceVsPreviewRow[]
  summary: { invoices: number; ready: number; applied: number; skipped: number; advances: number; advances_gross: number; overpayments: number }
}

/** Vazba dokladu na otevírací zápis (doklad převzatý z počátečních stavů). */
export interface OpeningBalanceState {
  in_opening: boolean
  entry_id: number | null
  entry_date: string | null
}

export interface AdvanceDrawdownResult {
  drawdown: { proforma_id: number; amount: number; base?: number; available: number; remaining: number }
  invoice: Invoice
}

/** Čerpání zálohy fakturou podle odpočtových řádků § 37a (v měně dokladu). */
export interface InvoiceAdvanceDrawdown {
  proforma_id: number
  varsymbol: string | null
  gross: number
  base: number
  vat: number
}

export interface InvoiceAdvanceDrawdownSummary {
  /** Plnění faktury: součet řádků mimo odpočty záloh. */
  supply: { gross: number; base: number }
  drawdowns: InvoiceAdvanceDrawdown[]
}

export type AdvanceDrawdownBasis = 'gross' | 'net'

export interface InvoiceOtherItem {
  id: number
  document_no: string | null
  title: string
  partner_name: string | null
  variable_symbol: string | null
  issued_on: string
  amount: number
  currency: string
  status: string
  journal_entry_id: number | null
  paid_amount: number
  remaining_amount: number
}

export interface InvoiceOtherItemCandidate extends InvoiceOtherItem {
  partner_id: number | null
  due_on: string
  vs_match: boolean
  partner_match: boolean
  amount_match: boolean
}

export interface AdvanceCandidate {
  id: number
  varsymbol: string | null
  invoice_type: InvoiceType
  status: InvoiceStatus
  issue_date: string | null
  total_with_vat: number
  currency: string
}

export interface TaxDocumentAdvanceLink {
  advance_id: number
  payment_id: number | null
  filed_vat_period: string | null
  accounting_period_locked: boolean
}

/** Vybraný kus (sériové číslo) nebo šarže na řádku faktury; množství v základní jednotce karty. */
export interface InvoiceItemTrackingAllocation {
  quantity: string
  serial_number: string | null
  lot_code: string | null
  expires_on: string | null
}

export interface InvoiceItem {
  id?: number
  invoice_id?: number
  description: string
  quantity: number
  unit: string
  duration_minutes?: number | null
  unit_price_without_vat: number
  /**
   * Ceníková cena za jednotku před slevou (stejný základ jako unit_price_without_vat), informační údaj.
   * Round-trip jako karta, jinak ji replaceItems (DELETE+INSERT) smaže.
   */
  list_unit_price?: number | null
  /** Cenu řádku má zadat člověk (cena je zatím 0). Round-trip jako karta, zhasne se zadanou cenou. */
  manual_price?: boolean
  /** Sleva z ceníkové ceny v %, dopočítá ji server (záporná = přirážka). Jen ke čtení. */
  line_discount_pct?: number | null
  vat_rate_id: number
  vat_rate_snapshot?: number
  total_without_vat?: number
  total_vat?: number
  total_with_vat?: number
  order_index: number
  // 'discount' = systémově generovaná záporná slevová položka (z invoices.discount_percent).
  // Editor ji při načtení vyfiltruje — needituje se a negeneruje znovu při uložení.
  // 'text' = textový řádek mezi položkami: jen popis, do částek ani DPH nevstupuje.
  item_kind?: 'standard' | 'discount' | 'text'
  linked_work_report_id?: number | null
  work_report_billing_key?: string | null
  vat_code?: string
  vat_label_cs?: string
  vat_label_en?: string
  /** Klasifikace DPH řádku (`invoice_items.vat_classification_code`); null = odvozená ze SSOT. */
  vat_classification_code?: string | null
  /** Vazba na skladovou kartu (Epic SKLAD, B5) — FE MUSÍ posílat zpět v round-tripu, jinak se DELETE+INSERT tiše smaže. */
  stock_item_id?: number | null
  /** Sklad, ze kterého se položka vydá při vystavení (auto-výdejka); null = default sklad supplieru. */
  warehouse_id?: number | null
  /**
   * Vybraná sériová čísla / šarže karty se sledováním. Stejně jako stock_item_id se MUSÍ
   * posílat zpět, jinak je replaceItems (DELETE+INSERT) smaže.
   */
  tracking_allocations?: InvoiceItemTrackingAllocation[]
  /** Prodávaná karta drobného majetku (1177) — výnos 642 a po vystavení karta → prodáno. */
  small_asset_id?: number | null
  /** Prodávaná karta dlouhodobého majetku (1177) — výnos 641 a po vystavení vyřazení type=sold. */
  asset_id?: number | null
  /** Období časového rozlišení výnosu (384) — RRRR-MM-DD, obojí nebo nic; čte ho uzávěrka. */
  accrual_from?: string | null
  accrual_to?: string | null
  /** Výnosový účet položky (6xx); null = produkt > kategorie > předkontace dokladu. Round-trip jako ostatní pole položky. */
  revenue_account_code?: string | null
  /** Účet MD řádku (pohledávka, analytika 311); NULL = z předkontace řádku nebo dokladu. Jeden na doklad. */
  counter_account_code?: string | null
  /** Předkontace řádku — doplní účty, které řádek sám nemá. */
  posting_rule_key?: string | null
  /** Kód položky prodávajícího z importu (ISDOC SellersItemIdentification), páruje podle něj pravidla výnosů. */
  seller_item_code?: string | null
  /** Snímek kódu skladové karty z uložení řádku (read-only, migrace 2385); PDF ho tiskne ve sloupci Kód, když chybí seller_item_code. */
  readonly stock_item_code?: string | null
  /** Snímek EAN z uložení řádku se skladovou kartou (read-only, migrace 2480); PDF ho tiskne ve sloupci EAN. */
  readonly stock_item_ean?: string | null
  /** Záloha, ze které odpočtový řádek § 37a čerpá. Round-trip, jinak replaceItems vazbu zahodí. */
  advance_invoice_id?: number | null
  /** Název karty z JOINu (read-only) — našeptávač jím zobrazí vybranou položku bez dalšího dotazu. */
  small_asset_name?: string | null
  asset_name?: string | null
  /** Stav navázané karty: po vystavení faktury nemá zůstat `in_use`. */
  small_asset_status?: string | null
  asset_status?: string | null
  oss_applicable?: boolean
  oss_consumer_country?: string | null
  oss_rate_type?: 'standard' | 'reduced' | 'second_reduced' | 'super_reduced' | 'parking' | string | null
  oss_supply_type?: 'goods' | 'services' | null
  oss_exchange_rate?: number | null
  oss_exchange_rate_date?: string | null
  oss_taxable_amount_return?: number | null
  oss_vat_amount_return?: number | null
  oss_original_period?: string | null
  /**
   * „Místo plnění systém neurčil" (migrace 1293) — nastavuje odvození při importu.
   * FE ho MUSÍ posílat zpět v round-tripu, jinak ho replaceItems (DELETE+INSERT) tiše
   * smaže; není to editovatelné pole, uživatel ho zhasíná vypnutím OSS na položce.
   */
  oss_needs_manual_review?: boolean
  /**
   * Řádek recyklačního příspěvku (§ 73 z. 542/2020 Sb., migrace 2408): typ poplatku z číselníku.
   * Round-trip jako karta, jinak replaceItems (DELETE+INSERT) z řádku udělá běžnou položku.
   */
  fee_type_id?: number | null
  /** Řádek zboží, ke kterému příspěvek patří (id uloženého řádku). */
  parent_item_id?: number | null
  /** Snímek sazby pro tisk: za kus, nebo za kg hmotnosti karty. */
  fee_rate_basis?: RecyclingFeeRateBasis | null
  fee_weight_kg?: number | null
  /** Sazba z karty v původní měně (`fee_rate_currency`), před přepočtem kurzem dokladu. */
  fee_rate?: number | null
  fee_rate_currency?: string | null
  /** Kurz přepočtu sazby, jak ho tiskne PDF (CZK za 1 jednotku cizí měny). */
  fee_exchange_rate?: number | null
  readonly fee_type_name?: string | null
  readonly fee_type_code?: string | null
  readonly fee_collective_category?: string | null
}

export type RecyclingFeeRateBasis = 'piece' | 'kg'

/** Šablona řádku recyklačního příspěvku pro skladovou kartu (POST /invoices/recycling-fee-templates). */
export interface RecyclingFeeTemplate {
  fee_type_id: number
  fee_type_code: string
  fee_type_name: string
  collective_category: string | null
  fee_vat_rate_id: number | null
  fee_rate_basis: RecyclingFeeRateBasis
  fee_weight_kg: number | null
  fee_rate: number
  fee_rate_currency: string
  fee_exchange_rate: number | null
  /** Sazba na kartě je včetně DPH. */
  amount_includes_vat: boolean
  /** Částka za 1 základní jednotku karty v měně dokladu (bez DPH, pokud amount_includes_vat=false). */
  unit_amount: number
  unit: string
  description: string
}

export interface RecyclingFeeTemplatesResponse {
  /** false = firma nemá žádný typ poplatku označený jako recyklační příspěvek. */
  enabled: boolean
  templates: Record<string, RecyclingFeeTemplate[]>
  exchange_rate: number | null
  warnings: Array<{ code: string; stock_item_id: number; fee_type_id: number }>
}

export interface RecyclingFeeSummaryRow {
  fee_type_id: number
  code: string
  name: string
  collective_category: string | null
  rate_basis: RecyclingFeeRateBasis
  sold_quantity: number
  returned_quantity: number
  quantity: number
  weight_kg: number
  amount_czk: number
  documents: number
}

export interface RecyclingFeeSummary {
  date_from: string
  date_to: string
  types: RecyclingFeeSummaryRow[]
  categories: Array<Omit<RecyclingFeeSummaryRow, 'fee_type_id' | 'code' | 'name' | 'rate_basis' | 'documents'>>
  totals: { sold_quantity: number; returned_quantity: number; quantity: number; weight_kg: number; amount_czk: number; documents: number }
}

export interface VatBreakdownRow {
  rate: number
  base: number
  vat: number
}

export interface InvoiceTotals {
  without_vat: number
  vat: number
  with_vat: number
  rounding?: number
  advance_paid_amount?: number
  amount_to_pay?: number
  discount_percent?: number
  discount_amount?: number
}

export type InvoiceRoundingMode = 'auto' | 'none' | 'whole_czk' | 'whole_czk_card' | 'whole_czk_advance'

/** Pozastávka (zádržné): zadaná procentem z „Celkem" nebo pevnou částkou. */
export type RetentionMode = 'percent' | 'amount'

/** Stav pozastávky odvozený serverem (null = doklad pozastávku nemá). */
export interface RetentionState {
  amount: number
  /** amount_to_pay − pozastávka */
  amount_now: number
  /** Neuhrazený zbytek části k úhradě nyní. */
  outstanding_now: number
  /** Neuhrazená pozastávka. */
  outstanding: number
  paid: boolean
  due_date: string | null
  is_due: boolean
  is_overdue: boolean
}

/** Pozastávka na veřejné web faktuře. */
export interface PublicInvoiceRetention {
  amount: number
  percent: number | null
  due_date: string | null
  note: string | null
  amount_now: number
  outstanding_retention: number
  payable_now: number
}

/**
 * Forma úhrady (migrace 1128) — sdílená doména pro vydané i přijaté faktury,
 * zrcadlí PHP `MyInvoice\Support\PaymentMethods`. `direct_debit` (inkaso/SIPO) je
 * důvod, proč pole vzniklo: na takovou přijatou fakturu se NESMÍ vystavit platební
 * příkaz, jinak se platí dvakrát. `card_online` (platební brána) mají jen vydané doklady.
 */
export type PaymentMethod =
  | 'bank_transfer'
  | 'direct_debit'
  | 'card'
  | 'card_online'
  | 'cash'
  | 'cash_on_delivery'
  | 'offset'
  | 'other'

/** Pořadí pro selecty přijatých faktur a dodavatelů (bez `card_online`); klíč i18n je `payment_method.<hodnota>`. */
export const PAYMENT_METHODS: PaymentMethod[] = [
  'bank_transfer',
  'direct_debit',
  'card',
  'cash',
  'cash_on_delivery',
  'offset',
  'other',
]

/** Zdroj hodnoty `payment_method` — priorita manual > ai > vendor > default. */
export type PaymentMethodSource = 'default' | 'vendor' | 'ai' | 'manual'

export interface InvoiceCashDocument {
  id: number
  register_id: number
  doc_type: 'in' | 'out'
  doc_number: string
  issue_date: string
  total_amount: number
  status: 'draft' | 'posted'
}

/** Dobropis k faktuře v jejím detailu (i koncept a stornovaný). */
export interface InvoiceCreditNote {
  id: number
  varsymbol: string | null
  status: InvoiceStatus
  issue_date: string
  total_with_vat: number
  currency: string
}

/**
 * § 31 a § 31a ZDPH — jedna platba rozpisu splátkového nebo platebního kalendáře.
 *
 * Kalendář je sám o sobě daňovým dokladem právě proto, že rozpis obsahuje; bez něj
 * ho nelze vystavit a odběratel z něj nemůže uplatnit odpočet.
 */
export interface PaymentScheduleRow {
  id?: number
  due_on: string
  /** DUZP splátky splátkového kalendáře (§ 21 odst. 7 ZDPH); prázdné = den splatnosti. Platební kalendář DUZP nemá. */
  tax_date?: string | null
  /** Interní doklad splátky, vzniká při vystavení kalendáře. */
  instalment_invoice_id?: number | null
  base_amount: number
  vat_amount: number
  total_amount: number
  note: string | null
}

/** Metadata uloženého originálu PDF vydané faktury. */
export interface InvoiceOriginalPdfMeta {
  imported_pdf_path: string
  imported_pdf_hash: string
  imported_pdf_size_bytes: number
  imported_pdf_original_name: string
  replaced: boolean
}

export interface InvoiceOriginalPdfCandidate {
  id: number
  varsymbol: string | null
  payment_variable_symbol: string | null
  invoice_type: string
  status: string
  issue_date: string | null
  total_with_vat: number | null
  currency: string | null
  client_name: string | null
  has_original: boolean
}

export interface InvoiceOriginalPdfMatch {
  file: string
  status: 'matched' | 'unmatched' | 'ambiguous'
  reason: 'multiple_invoices' | 'duplicate_file' | null
  invoice_id: number | null
  candidate_ids: number[]
  invoice: InvoiceOriginalPdfCandidate | null
  candidates: InvoiceOriginalPdfCandidate[]
}

export interface InvoicePublicLink {
  url: string
  token: string
  public_viewed_at: string | null
  published_at: string | null
}

export interface Invoice {
  is_zero_invoice?: boolean
  nothing_to_pay?: boolean
  nothing_to_post?: boolean
  tags?: EntityTag[]
  id: number
  varsymbol: string | null
  /** Samostatný platební VS (#249); null = odvodí se z čísla dokladu. */
  payment_variable_symbol?: string | null
  /** Efektivní platební VS (payment_variable_symbol, jinak číslice z čísla dokladu). */
  payment_varsymbol?: string
  /** Párovací symbol záloh z importu (číslo zákazníka), jen ke čtení. */
  advance_pairing_symbol?: string | null
  /** Odkaz na doklad ve zdrojovém systému importu (`inv:extId`), jen ke čtení. */
  import_ext_ref?: string | null
  import_ext_system?: string | null
  invoice_type: InvoiceType
  parent_invoice_id: number | null
  /** Kalendář, ke kterému patří interní doklad splátky nebo daňový doklad k její úhradě. */
  calendar_id?: number | null
  /** Nájemní smlouva splátkového kalendáře (§ 31 ZDPH). */
  calendar_contract_ref?: string | null
  client_id: number
  project_id: number | null
  branding_profile_id: number | null
  issue_date: string
  tax_date: string | null
  due_date: string
  /** Dávka importu souborů, ze které doklad vznikl (jinak null). */
  import_batch_id?: string | null
  currency_id: number
  currency: string
  reverse_charge: boolean
  /** Zjednodušený daňový doklad plátce nebo doklad neplátce s volitelným odběratelem. */
  is_simplified: boolean
  is_consumer_sale?: boolean
  supplier_snapshot?: string | null
  /** Zjednodušený doklad bez údajů odběratele na PDF a webové faktuře (migrace 2037). */
  hide_customer_on_pdf?: boolean
  /** Cenová hladina zvolená na dokladu (přepíše hladinu odběratele); null = hladina odběratele. */
  price_level_id?: number | null
  /** § 31/31a ZDPH — rozpis plateb kalendáře (prázdné u ostatních typů). */
  payment_schedule?: PaymentScheduleRow[]
  /** Nestornované pokladní doklady k faktuře (úhrada PPD, výplata VPD); jen v detailu. */
  cash_documents?: InvoiceCashDocument[]
  /** Dobropisy k dokladu (parent_invoice_id), i koncepty a stornované; jen v detailu. */
  credit_notes?: InvoiceCreditNote[]
  /** Ceny položek zadané včetně DPH (brutto) — DPH se počítá shora koeficientem. */
  prices_include_vat: boolean
  /** Doklad není základem daně z příjmů (§4 osvobození / přefakturace) → vyloučen z DPFO/DPPO i SP/ZP. DPH/KH/tržby nedotčeny. */
  income_tax_exempt: boolean
  income_tax_exempt_reason: string | null
  language: 'cs' | 'en'
  supplier_order_number: string | null
  /** Popis faktury pro přehled (#522); na PDF se netiskne. Starší server klíč nevrací. */
  invoice_description?: string | null
  /** Interní poznámka dokladu (#389); nikam se netiskne. */
  internal_note?: string | null
  /** Kdo doklad vystavil (migrace 2032); null u konceptu a dokladů vystavených bez uživatele. */
  issued_by?: number | null
  /** Jméno vystavitele v okamžiku vystavení. */
  issued_by_name?: string | null
  /** Autor dokladu (JOIN users), záloha pro „Vystavil" u starších dokladů. */
  created_by_name?: string | null
  note_above_items: string | null
  note_below_items: string | null
  revenue_category_id: number | null
  /** Řada z číselníku: na konceptu volba, na vystaveném dokladu nová řada (null = dosavadní číslování). */
  number_series_id?: number | null
  revenue_category_label?: string | null
  revenue_category_code?: string | null
  /** Klasifikace plnění pro DPHDP3/KH nastavená na hlavičce (položky mohou mít vlastní). */
  vat_classification_code?: string | null
  // Cross-link na související doklady (z find()): u proformy → vystavený daňový doklad;
  // u dokladu s parent_invoice_id → rodič (proforma / původní faktura).
  final_invoice?: { id: number; varsymbol: string | null; status: InvoiceStatus } | null
  parent_invoice?: { id: number; varsymbol: string | null; status: InvoiceStatus; invoice_type: InvoiceType } | null
  advance_tax_documents?: { id: number; varsymbol: string | null; status: InvoiceStatus }[]
  can_unlink_tax_document_advance?: boolean
  /** Konečná faktura: plnění a čerpání záloh odpočtovými řádky (i víc záloh). */
  advance_drawdown?: InvoiceAdvanceDrawdownSummary | null
  // U daňového dokladu bez vazby: existují u odběratele nespárované zálohy k propojení?
  has_advance_candidates?: boolean
  // U nepropojené proformy: existují u odběratele nepropojené daňové doklady k propojení?
  has_final_candidates?: boolean
  /** Ostatní pohledávka, jejíž zápis fakturu účtuje (faktura vlastní zápis nemá). */
  other_item_id?: number | null
  other_item_link?: InvoiceOtherItem | null
  /** Jediná pohledávka se shodným VS i částkou, na kterou lze fakturu navázat. */
  other_item_suggestion?: InvoiceOtherItem | null
  recurring_template_id: number | null
  advance_paid_amount: number
  discount_percent: number
  payment_method: PaymentMethod
  payment_gateway_name?: string | null
  rounding_mode?: InvoiceRoundingMode
  /** Pozastávka: null = bez pozastávky. */
  retention_mode?: RetentionMode | null
  retention_percent?: number | null
  /** Výsledná částka pozastávky v měně dokladu (0 = bez pozastávky). */
  retention_amount?: number
  /** null = do dokončení díla / dle smlouvy */
  retention_due_date?: string | null
  retention_note?: string | null
  retention_state?: RetentionState | null
  /**
   * Hotovostní vyrovnání (migrace 1327): pokladna, do které se doklad inkasuje.
   * Platí jen s `payment_method = 'cash'`; při vystavení z ní vznikne zaúčtovaný
   * PPD a faktura je uhrazená. NULL = bez vyrovnání.
   */
  cash_register_id: number | null
  auto_send_reminders: boolean
  amount_to_pay: number
  /** Suma evidovaných plateb (#89); zbývá k úhradě = amount_to_pay - paid_total. */
  paid_total: number
  payment_status?: PaymentStatus | null
  total_without_vat: number
  total_vat: number
  total_with_vat: number
  rounding: number
  status: InvoiceStatus
  approval_status: ApprovalStatus
  approval_token_expires_at: string | null
  approval_requested_at: string | null
  approval_decided_at: string | null
  approval_decided_by_email: string | null
  approval_rejection_reason: string | null
  approval_reminder_at: string | null
  approval_reminder_count: number
  project_requires_approval?: boolean
  /** Token trvalého veřejného odkazu „web faktura" (/invoice/{token}); null dokud odkaz nevznikl. */
  public_token: string | null
  /** Poslední zobrazení web faktury klientem (anonymní přístup); null = zatím nezobrazeno. */
  public_viewed_at: string | null
  sent_at: string | null
  last_reminder_at: string | null
  reminder_count: number
  paid_at: string | null
  booked_at?: string | null
  cancelled_at: string | null
  pdf_path: string | null
  /** Originál PDF (z importu iDoklad/Fakturoid nebo ručně nahraný) — oddělený od našeho rendered `pdf_path`. */
  imported_pdf_path: string | null
  imported_pdf_original_name?: string | null
  imported_pdf_size_bytes?: number | string | null
  created_at: string
  updated_at: string
  /** Výsledek děkovného e-mailu (issue #57) — vrací mark-paid, jen když se odesílalo. */
  payment_thanks?: { status: 'sent' | 'skipped' | 'failed' | 'queued'; reason?: string; recipients?: string[] } | null
  client_company_name?: string
  client_main_email?: string
  client_ic?: string | null
  client_dic?: string | null
  /** Plátcovství podle aktuální karty odběratele (0/1). */
  client_current_is_vat_payer?: boolean | number | null
  /** Údaje odběratele na dokladu (snapshot vystavené faktury) proti kartě (detail dokladu). */
  client_dic_check?: PartnerDocumentCheck | null
  client_language?: 'cs' | 'en'
  client_currency_default?: string
  client_currency_default_id?: number
  client_reverse_charge?: boolean
  /** Odběratelem je systémový koncový zákazník (zjednodušený doklad bez odběratele, § 30). */
  client_is_walk_in?: boolean
  /** Odběratel je drobný zákazník bez adresy (#310): jen zjednodušený doklad do limitu § 30. */
  client_simplified_only?: boolean
  project_name?: string | null
  project_billing_template_id?: number | null
  project_hourly_rate?: number | null
  project_payment_due_days?: number | null
  currency_symbol?: string
  currency_decimals?: number
  bank_account_number?: string | null
  bank_code?: string | null
  bank_name?: string | null
  bank_iban?: string | null
  bank_bic?: string | null
  project_billing_emails?: Array<{ email: string; label: string | null }>
  items: InvoiceItem[]
  vat_breakdown: VatBreakdownRow[]
  totals: InvoiceTotals
  exchange_rate?: number | null
  exchange_rate_date?: string | null
  czk_recap?: CzkRecap | null
  /** Zámek dokladu (F6) — jediný zdroj pravdy je BE, FE nic nedopočítává. Optional = BC. */
  locked?: DocumentLock
  _meta?: {
    exchange_rate?: ExchangeRateMeta
  }
  /** Non-blocking varování z create/update (kódy → t('invoice.warning.<code>')). */
  _warnings?: string[]
  /**
   * Karty majetku (1177), které se po vystavení nepodařilo uzavřít — faktura je platná,
   * ale kartu musí účetní dořešit ručně. `message` je adresný důvod z backendu.
   */
  asset_sale_warnings?: Array<{ code: string; name: string; message: string }>
  /** Detaily k `_warnings` kódům pro interpolaci v UI (§C kurz vs ČNB). */
  _warning_meta?: {
    exchange_rate_cnb_deviation?: CnbRateDeviationMeta
    oss_document_contradiction?: OssDocumentContradictionMeta
  }
  /** Výsledek hotovostního vyrovnání z posledního uložení/vystavení (migrace 1327). */
  _cash_settlement?: CashSettlementResult
}

/**
 * Hotovostní vyrovnání faktury (migrace 1327) — co backend s pokladním dokladem
 * udělal při posledním uložení. `reason` je strojový kód pro
 * `t('cash_settlement.reason.<reason>')`, u `failed` může být i chybový kód pokladny.
 */
export interface CashSettlementResult {
  status: 'noop' | 'created' | 'removed' | 'unchanged' | 'skipped' | 'failed'
  cash_document_id: number | null
  doc_number: string | null
  reason: string | null
  message?: string
}

/**
 * Doklad rozpadlý mezi OSS podání a tuzemské přiznání. Hláška v UI je bez parametrů
 * (`invoice.warning.oss_document_contradiction`), tohle je strojově čitelný detail
 * pro klienty API a pro budoucí adresnější zobrazení.
 */
export interface OssDocumentContradictionMeta {
  consumer_countries: string[]
  domestic_rates: string[]
  domestic_country: string
  affected_items: number
  message: string
}

/** Detail odchylky účetního kurzu na dokladu od denního ČNB kurzu (§C / K4). */
export interface CnbRateDeviationMeta {
  used_rate: number
  cnb_rate: number
  cnb_rate_date: string
  diff_percent: number
}

export interface CzkRecap {
  rate: number
  rate_date: string
  fallback_used: boolean
  breakdown: Array<{
    rate: number
    base_czk: number
    vat_czk: number
    with_vat_czk: number
  }>
  total_without_vat_czk: number
  total_vat_czk: number
  total_with_vat_czk: number
}

export interface ExchangeRateMeta {
  currency: string
  rate: number
  rate_date: string
  fallback_used: boolean
  /** `original` = dobropis převzal kurz opravovaného dokladu (§ 42 odst. 7 ZDPH). */
  source: 'cache' | 'fresh' | 'last_known' | 'fixed' | 'original'
  /** Firma je v pevném kurzovém režimu (§24/7), ale pro toto období/měnu není
   *  pevný kurz nastavený — doklad se přesto uložil s denním kurzem ČNB. */
  fixed_missing?: boolean
}

export interface InvoiceListItem {
  nothing_to_post?: boolean
  is_zero_invoice?: boolean
  nothing_to_pay?: boolean
  is_simplified?: boolean
  is_consumer_sale?: boolean
  tags?: EntityTag[]
  country?: string | null
  note_above_items?: string | null
  note_below_items?: string | null
  journal_notes?: string[]
  document_tags?: string[]
  vat_classification_codes?: string[]
  vat_return_lines?: string[]
  id: number
  varsymbol: string | null
  payment_varsymbol?: string
  supplier_order_number?: string | null
  /** Popis faktury (#522); v seznamu má pod odběratelem přednost před zakázkou. */
  invoice_description?: string | null
  /** Interní poznámka dokladu (#389) pro volitelný sloupec seznamu. */
  internal_note?: string | null
  invoice_type: InvoiceType
  parent_invoice_id: number | null
  /** Kalendář, ke kterému patří interní doklad splátky nebo daňový doklad k její úhradě. */
  calendar_id?: number | null
  recurring_template_id?: number | null
  client_id: number
  project_id: number | null
  issue_date: string
  tax_date: string | null
  due_date: string
  currency_id?: number
  currency: string
  total_without_vat: number
  total_vat: number
  total_with_vat: number
  advance_paid_amount: number
  amount_to_pay: number
  paid_total?: number
  /** Zbývá uhradit v měně dokladu (0 u finálního dokladu k zaplacené proformě a u „Uhrazeno" bez platby). */
  remaining_amount?: number
  payment_status?: PaymentStatus | null
  retention_amount?: number
  retention_due_date?: string | null
  retention_state?: RetentionState | null
  status: InvoiceStatus
  payment_method: PaymentMethod
  payment_gateway_name?: string | null
  /** Kurz CZK / 1 jednotka měny dokladu; null u CZK dokladů. */
  exchange_rate?: number | null
  sent_at: string | null
  last_reminder_at: string | null
  reminder_count: number
  paid_at: string | null
  cancelled_at: string | null
  booked_at?: string | null
  client_company_name: string
  client_ic?: string | null
  client_dic?: string | null
  project_name: string | null
  project_requires_approval?: boolean
  has_work_report?: boolean
  /**
   * Doklad má řádek k ručnímu posouzení místa plnění MIMO OSS — tiše vstupuje na
   * ř. 1/2 tuzemského přiznání. Otázka zní „patří sem vůbec?".
   */
  oss_review_domestic?: boolean
  /**
   * Doklad má řádek k ručnímu posouzení místa plnění V OSS podání. Otázka zní
   * „sedí země a typ sazby, nebo to patří do tuzemska?".
   */
  oss_review_oss?: boolean
  month_bucket: string
  kh_sections?: string[]
  vat_breakdown?: Array<{ rate: number; base: number; vat: number }>
  debit_accounts?: string[]
  credit_accounts?: string[]
  dimension_labels?: string[]
  /** Zámek dokladu (F6) — jediný zdroj pravdy je BE, FE nic nedopočítává. Optional = BC. */
  locked?: DocumentLock
}

export interface MonthGroup {
  month: string
  count: number
  totals_per_currency: Array<{
    currency: string
    without_vat: number
    vat: number
    with_vat: number
    /** Predikce — součet konceptů (draft) vystavených faktur/dobropisů v měsíci. */
    draft_without_vat: number
    draft_vat: number
    draft_with_vat: number
  }>
  invoices: InvoiceListItem[]
}

export type ZeroInvoiceConfirmation = { confirm_zero_invoice: true }

export interface InvoicePayload {
  confirm_zero_invoice?: true
  tags?: string[]
  invoice_type?: InvoiceType
  /** Řada z číselníku (jen koncept); vynechané = beze změny, null = výchozí řada druhu. */
  number_series_id?: number | null
  /** null jen u zjednodušeného dokladu (§ 30) — backend doplní koncového zákazníka. */
  client_id: number | null
  project_id?: number | null
  branding_profile_id?: number | null
  issue_date?: string
  tax_date?: string | null
  due_date?: string
  currency_id?: number
  reverse_charge?: boolean
  /** § 30 ZDPH; server ověří limit i výjimky § 30 odst. 2. */
  is_simplified?: boolean
  /** Netisknout odběratele; platí jen u zjednodušeného dokladu. Bez klíče se při založení
   *  převezme výchozí hodnota firmy, při úpravě se nemění. */
  hide_customer_on_pdf?: boolean
  /** Cenová hladina dokladu; chybějící klíč hodnotu NEMĚNÍ, null ji zruší. */
  price_level_id?: number | null
  /** § 31/31a ZDPH; chybějící klíč rozpis NEMĚNÍ, prázdné pole ho smaže. */
  payment_schedule?: PaymentScheduleRow[]
  /** Nájemní smlouva splátkového kalendáře; chybějící klíč hodnotu NEMĚNÍ. */
  calendar_contract_ref?: string | null
  prices_include_vat?: boolean
  income_tax_exempt?: boolean
  income_tax_exempt_reason?: string | null
  language?: 'cs' | 'en'
  supplier_order_number?: string | null
  /** Popis faktury (#522); chybějící klíč hodnotu NEMĚNÍ, null ji vymaže. */
  invoice_description?: string | null
  /** Interní poznámka (#389); chybějící klíč hodnotu NEMĚNÍ, null ji vymaže. */
  internal_note?: string | null
  note_above_items?: string | null
  note_below_items?: string | null
  advance_paid_amount?: number
  discount_percent?: number
  payment_method?: PaymentMethod
  rounding_mode?: InvoiceRoundingMode
  /** Pozastávka; null ji zruší, chybějící klíč ji nemění. */
  retention_mode?: RetentionMode | null
  retention_percent?: number | null
  retention_amount?: number
  retention_due_date?: string | null
  retention_note?: string | null
  /**
   * Hotovostní vyrovnání (migrace 1327) — pokladna pro inkaso hotově.
   * Zapisuje se jen když je klíč přítomen; null volbu i dřív založený PPD zruší.
   */
  cash_register_id?: number | null
  auto_send_reminders?: boolean
  exchange_rate?: number | null
  // Volitelný ruční override čísla faktury (varsymbol). Prázdný řetězec / null =
  // generuje se automaticky při issue dle supplier templatu (Settings → Číslování faktur)
  // s fallbackem na cfg.varsymbol.templates. Backend ho akceptuje jen u draftu;
  // po vystavení je číslo immutable (snapshot).
  varsymbol?: string | null
  // Platební VS (#249) — jen číslice, max 10, nemusí být unikátní; null = z čísla dokladu.
  payment_variable_symbol?: string | null
  vat_classification_code?: string | null
  revenue_category?: string | null
  revenue_category_id?: number | null
  items: Array<{
    id?: number | null
    description: string
    quantity: number
    unit: string
    duration_minutes?: number | null
    unit_price_without_vat: number
    list_unit_price?: number | null
    manual_price?: boolean
    vat_rate_id: number
    order_index: number
    linked_work_report_id?: number | null
    work_report_billing_key?: string | null
    stock_item_id?: number | null
    warehouse_id?: number | null
    tracking_allocations?: InvoiceItemTrackingAllocation[]
    small_asset_id?: number | null
    asset_id?: number | null
    accrual_from?: string | null
    accrual_to?: string | null
    revenue_account_code?: string | null
    seller_item_code?: string | null
    oss_applicable?: boolean
    oss_consumer_country?: string | null
    oss_rate_type?: string | null
    oss_supply_type?: 'goods' | 'services' | null
    oss_exchange_rate?: number | null
    oss_exchange_rate_date?: string | null
    oss_taxable_amount_return?: number | null
    oss_vat_amount_return?: number | null
    oss_original_period?: string | null
    /** Round-trip příznaku „místo plnění systém neurčil" — viz InvoiceItem. */
    oss_needs_manual_review?: boolean
    fee_type_id?: number | null
    /** Index řádku zboží v tomto poli `items` (vazba řádku recyklačního příspěvku). */
    parent_index?: number | null
    fee_rate_basis?: RecyclingFeeRateBasis | null
    fee_weight_kg?: number | null
    fee_rate?: number | null
    fee_rate_currency?: string | null
    fee_exchange_rate?: number | null
  } | InvoicePayloadTextItem>
  /**
   * false = řádky recyklačních příspěvků spravuje klient (editor) a server je jen uloží.
   * Bez klíče je server doplní a srovná podle skladových karet.
   */
  recycling_fees_auto?: boolean
}

/** Textový řádek v payloadu dokladu: jen druh, text a pořadí (server ho vynuluje). */
export interface InvoicePayloadTextItem {
  item_kind: 'text'
  description: string
  order_index: number
}

/**
 * Rozsah filtru „nejisté místo plnění (OSS)". Sdílený s BE
 * (`VatLedgerService::MANUAL_REVIEW_SCOPES`).
 */
export type OssReviewScope = 'any' | 'oss' | 'domestic'

export interface ListFilters extends DocumentListFilterParams {
  tag_ids?: string
  include_tags?: boolean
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
  status?: string | string[]
  type?: string | string[]
  client_id?: number
  project_id?: number
  year?: number
  month?: number
  date_from?: string
  date_to?: string
  currency?: string
  unpaid_only?: boolean
  cashflow_draft_unscheduled?: boolean
  overdue?: boolean
  /** Pozastávka: `open` = neuhrazené pozastávky, `any` = doklady s pozastávkou. */
  retention?: 'open' | 'any'
  /**
   * Neuhrazené K DATU X (YYYY-MM-DD) — na rozdíl od `unpaid_only` (dnešní status) jde
   * o stav, jaký doklad měl k historickému dni: vystavený do X, u kterého k X nebyl
   * uhrazen celý `amount_to_pay`. Stejná definice jako v Saldokontu (BE zdroj pravdy
   * je společný), ať si sestavy neodporují.
   */
  unpaid_as_of?: string
  /** Zaúčtování (jen podvojné účetnictví): '1' = zaúčtováno, '0' = nezaúčtováno. */
  booked?: '1' | '0'
  /**
   * Jen doklady s řádkem k ručnímu posouzení místa plnění (OSS). Rozsah říká, kde
   * řádek leží — každý konec se řeší jinak:
   *  - `domestic` = mimo OSS; jde na ř. 1/2 tuzemského přiznání, ale nikdo nepotvrdil,
   *    že tam patří,
   *  - `oss` = v OSS podání, ale s otazníkem nad zemí nebo typem sazby,
   *  - `any` = obojí.
   */
  oss_review?: OssReviewScope
  /**
   * Kategorie tržby — ponechat JEN vybrané. Hodnoty jsou ID číselníku, sentinel
   * `none` znamená doklad bez kategorie (NULL se do IN/NOT IN nechytá). Cizí ID
   * backend zahodí; zbude-li po tom prázdno, vrátí prázdný seznam, ne „bez filtru".
   */
  revenue_category_id?: string[]
  /**
   * Kategorie tržby — vybrané SKRÝT (typicky drobné faktury za předplatné). Doklady
   * bez kategorie zůstávají, dokud se nevyloučí i sentinel `none`.
   */
  revenue_category_exclude?: string[]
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

export interface InvoiceListMeta {
  total: number
  page?: number
  per_page?: number
  pages?: number
}

// ── Hromadné nastavení OSS (OSS-7) ────────────────────────────────────────────

/** Které položky vybraných dokladů se berou. */
export type OssBulkScope = 'needs_review' | 'missing_rate_type' | 'oss' | 'all'

export interface OssBulkSet {
  oss_applicable?: boolean | null
  oss_consumer_country?: string | null
  oss_rate_type?: string | null
  oss_supply_type?: 'goods' | 'services' | null
  clear_needs_review?: boolean
}

export interface OssBulkItemChange {
  item_id: number
  description: string
  from: Record<string, unknown>
  to: Record<string, unknown>
}

export interface OssBulkDocument {
  invoice_id: number
  varsymbol: string | null
  status: string | null
  tax_date: string | null
  action: 'update' | 'skip'
  /** null u `action = 'update'`; jinak strojový důvod pro překlad hlášky. */
  skip_reason: string | null
  skip_detail: string | null
  items_matched: number
  changes: OssBulkItemChange[]
  /** Varování z číselníku sazeb členských států — nebrání zápisu. */
  warnings: string[]
  /**
   * Položky, kterým „k ručnímu posouzení" zůstane rozsvícené i přes `clear_needs_review`
   * — příznak tam drží ROZPOR celého dokladu, který hromadná akce nezhojí.
   */
  keep_review: string[]
}

export interface OssBulkResult {
  applied: boolean
  scope: OssBulkScope
  set: OssBulkSet
  documents: OssBulkDocument[]
  summary: {
    documents_total: number
    documents_to_change: number
    documents_skipped: number
    items_to_change: number
    warnings: number
    skipped_by_reason: Record<string, number>
  }
  /** Jen u provedení (`applied`), ne u náhledu. */
  completed_invoice_ids?: number[]
  /** Doklady, u kterých se nepovedlo zahodit cache PDF — data jsou zapsaná, PDF je stará. */
  pdf_not_invalidated?: number[]
}

/**
 * Tělo chyby `bulk_update_failed` (HTTP 500). Dávka se u první chyby zastaví, takže
 * uživatel potřebuje vědět, co je hotové a co se ani nezkusilo — bez toho je u 200
 * dokladů opakování akce sázka do loterie.
 */
export interface OssBulkFailure {
  completed_invoice_ids: number[]
  failed_invoice: { invoice_id: number; varsymbol: string | null }
  not_attempted_invoice_ids: number[]
  pdf_not_invalidated: number[]
}


export const invoicesApi = {
  listGrouped: (filters: ListFilters = {}) => {
    const params = invoiceListFilterParams(filters)
    if (filters.page)        params.page                   = filters.page
    if (filters.per_page)    params.per_page               = filters.per_page
    if (filters.sort_key)    params.sort_key               = filters.sort_key
    if (filters.sort_dir)    params.sort_dir               = filters.sort_dir
    if (filters.group_by_month === false) params['filter[group_by_month]'] = 0
    if (filters.include_kh) params['filter[include_kh]'] = 1
    if (filters.include_vat_classification) params['filter[include_vat_classification]'] = 1
    if (filters.include_journal_notes) params['filter[include_journal_notes]'] = 1
    if (filters.include_tags) params['filter[include_tags]'] = 1
    if (filters.include_document_tags) params['filter[include_document_tags]'] = 1
    if (filters.include_vat_breakdown) params['filter[include_vat_breakdown]'] = 1
    if (filters.include_posting_accounts) params['filter[include_posting_accounts]'] = 1
    if (filters.include_dimensions) params['filter[include_dimensions]'] = 1
    return api.get<{ data: MonthGroup[]; meta: InvoiceListMeta; insights?: DocumentListInsights }>('/invoices', { params }).then(r => r.data)
  },

  /**
   * Plochý seznam OTEVŘENÝCH (nezaplacených) vystavených faktur a proforem pro picker
   * (např. rozpad souhrnné úhrady v bance). Vrací max `limit` položek.
   * Hledá fulltextem (varsymbol + jméno klienta).
   */
  searchOpen: (q: string, limit = 20, currency?: string): Promise<InvoiceListItem[]> =>
    invoicesApi.listGrouped({
      q,
      status: ['issued', 'sent', 'reminded'],
      type: ['invoice', 'proforma'],
      currency,
      unpaid_only: true,
      per_page: limit,
    }).then(r => r.data.flatMap(g => g.invoices)),

  /**
   * Jako searchOpen, ale vč. ZAPLACENÝCH faktur — pro kotvu sloučené úhrady, kde
   * spárování zaplacené faktury znamená rekonciliaci existující platby (proto musí
   * jít vybrat i 'paid'). Bez unpaid_only, status zahrnuje 'paid'.
   */
  searchMatchable: (q: string, limit = 20): Promise<InvoiceListItem[]> =>
    invoicesApi.listGrouped({
      q,
      status: ['issued', 'sent', 'reminded', 'paid'],
      type: ['invoice', 'proforma'],
      per_page: limit,
    }).then(r => r.data.flatMap(g => g.invoices)),

  /** Kniha vystavených faktur nad filtrem seznamu (bez stránkování). */
  bookUrl: (filters: ListFilters, format: 'pdf' | 'xlsx') => {
    const query = new URLSearchParams({ format })
    for (const [key, value] of Object.entries(invoiceListFilterParams(filters))) query.set(key, String(value))
    return `/api/invoices/book?${query.toString()}`
  },

  exportSelectedPdf: (ids: number[], signPdf = false) =>
    api.get<Blob>('/invoices/export.pdf', {
      params: {
        ids: ids.join(','),
        ...(signPdf ? { sign_pdf: 1 } : {}),
      },
      responseType: 'blob',
    }),

  get:    (id: number) => api.get<Invoice>(`/invoices/${id}`).then(r => r.data),
  items: (id: number) => api.get<{ items: InvoiceItem[] }>(`/invoices/${id}/items`).then(r => r.data.items),
  /** Období časového rozlišení výnosu u řádků — smí i u vystavené a zaúčtované faktury. */
  setAccrual: (id: number, items: Array<{ id: number; accrual_from: string | null; accrual_to: string | null }>) =>
    api.put<Invoice>(`/invoices/${id}/accrual`, { items }).then(r => r.data),
  /** Interní štítky celou sadou — i u vystavené a zaúčtované faktury, nejsou účetním údajem. */
  setTags: (id: number, tags: string[]) =>
    api.post<Invoice>(`/invoices/${id}/tags`, { tags }).then(r => r.data),
  /** Popis faktury (#522) a interní poznámka (#389) — i u vystavené a zaúčtované faktury, nikam se netisknou. */
  setTexts: (id: number, texts: { invoice_description?: string | null; internal_note?: string | null }) =>
    api.post<Invoice>(`/invoices/${id}/texts`, texts).then(r => r.data),
  /** Dříve použité popisy položek firmy pro našeptávač v editoru (volba firmy, migrace 2480). */
  itemDescriptions: (q: string, limit = 8, signal?: AbortSignal) =>
    api.get<{ description: string }[]>('/invoices/item-descriptions', { params: { q, limit }, signal })
      .then(r => r.data.map(row => row.description)),
  /**
   * Vrátí náhled, jaké číslo faktura dostane při Vystavení (BEZ inkrementu counteru).
   * Používá se v editoru jako placeholder „automaticky: JD2026-01".
   */
  previewVarsymbol: (
    type: 'invoice' | 'proforma' | 'credit_note' | 'payment_calendar' | 'rent_calendar' | 'advance_calendar',
    issueDate: string,
    clientId?: number,
    revenueCategoryId?: number,
    /** Zjednodušený daňový doklad, může mít vlastní řadu firmy. */
    simplified?: boolean,
    /** Řada z číselníku vybraná v hlavičce (bez ní výchozí řada druhu). */
    numberSeriesId?: number | null,
  ) =>
    api.get<{ varsymbol: string; has_template: boolean }>(
      `/invoices/preview-varsymbol`,
      {
        params: {
          type,
          issue_date: issueDate,
          ...(clientId ? { client_id: clientId } : {}),
          ...(revenueCategoryId ? { revenue_category_id: revenueCategoryId } : {}),
          ...(simplified ? { simplified: 1 } : {}),
          ...(numberSeriesId ? { number_series_id: numberSeriesId } : {}),
        },
      },
    ).then(r => r.data),
  create: (payload: InvoicePayload) => api.post<Invoice>('/invoices', payload).then(r => r.data),
  recyclingFeeTemplates: (body: {
    stock_item_ids: number[]
    currency_id?: number | null
    exchange_rate?: number | null
    issue_date?: string | null
    tax_date?: string | null
    language?: string | null
  }) => api.post<RecyclingFeeTemplatesResponse>('/invoices/recycling-fee-templates', body).then(r => r.data),
  recyclingFeeSummary: (params: { date_from?: string; date_to?: string } = {}) =>
    api.get<RecyclingFeeSummary>('/invoices/recycling-fees', { params }).then(r => r.data),
  update: (id: number, payload: InvoicePayload, force = false) =>
    api.put<Invoice>(`/invoices/${id}${force ? '?force=1' : ''}`, payload).then(r => r.data),
  /**
   * Smazání faktury. Pro draft kdokoliv ≥ accountant, pro vystavené/zaplacené/stornované jen admin.
   * Vrací `cascade_deleted` = počet navazujících dokladů (storno, dobropis), které byly
   * smazány zároveň přes ON DELETE CASCADE (migrace 0015).
   */
  delete: (id: number, force = false, ackLocked = false) =>
    api.delete<{ ok: boolean; cascade_deleted: number; journal_entries_deleted?: number }>(`/invoices/${id}`, {
      params: force ? { force: 1, ...(ackLocked ? { ack_locked: 1 } : {}) } : undefined,
    }).then(r => r.data),

  // Akce nad fakturou
  issue:    (id: number, confirmation?: ZeroInvoiceConfirmation) => api.post<Invoice>(`/invoices/${id}/issue`, confirmation).then(r => r.data),
  markPaid: (id: number, paidAt?: string, opts?: {
    sendThanks?: boolean
    thanksTrigger?: 'manual' | 'bulk'
    /** Okolnosti úhrady nebo vrácení peněz k dobropisu pro EET (channel, contact_context, eet_device_id, eet_context). */
    eet?: Record<string, string | number>
  }) =>
    api.post<Invoice & { eet?: EetCreditNoteRefundResult }>(`/invoices/${id}/mark-paid`, {
      paid_at: paidAt || appIsoDate(),
      ...(opts?.sendThanks ? { send_payment_thanks: true, thanks_trigger: opts.thanksTrigger || 'manual' } : {}),
      ...(opts?.eet ?? {}),
    }).then(r => r.data),
  unmarkPaid: (id: number) =>
    api.post<Invoice>(`/invoices/${id}/unmark-paid`, {}).then(r => r.data),
  /** Splatnost a poznámka pozastávky i u vystavené faktury (právo invoices.mark_paid). */
  setRetention: (id: number, payload: { retention_due_date: string | null; retention_note?: string | null }) =>
    api.put<Invoice>(`/invoices/${id}/retention`, payload).then(r => r.data),
  /**
   * Obnoví snapshoty stran (dodavatel/odběratel/banka) ze živých dat i u uzamčeného
   * dokladu — částky, stav ani číslo se nemění. Jen admin. Na výkazy DPH to vliv
   * nemá (ty čtou živou tabulku klientů), projeví se v PDF a v exportech.
   */
  rebuildSnapshots: (id: number) =>
    api.post<Invoice>(`/invoices/${id}/rebuild-snapshots`, {}).then(r => r.data),
  // Evidence plateb / částečné úhrady (#89)
  listPayments: (id: number) =>
    api.get<InvoicePaymentsResponse>(`/invoices/${id}/payments`).then(r => r.data),
  createPayment: (id: number, payload: {
    amount: number
    paid_on?: string
    variable_symbol?: string | null
    bank_reference?: string | null
    note?: string | null
    send_payment_thanks?: boolean
  }) =>
    api.post<{
      invoice: Invoice
      payments: InvoicePayment[]
      payment: InvoicePayment
      became_paid: boolean
      remaining: number
      payment_thanks?: { status: 'sent' | 'skipped' | 'failed' | 'queued'; reason?: string } | null
    }>(`/invoices/${id}/payments`, payload).then(r => r.data),
  deletePayment: (id: number, paymentId: number) =>
    api.delete<{ invoice: Invoice; payments: InvoicePayment[]; became_unpaid: boolean; remaining: number }>(
      `/invoices/${id}/payments/${paymentId}`,
    ).then(r => r.data),
  // Daňový doklad k přijaté platbě (DUZP = datum platby) — DRAFT, idempotentní
  createPaymentTaxDocument: (id: number, paymentId: number, vatRateId?: number) =>
    api.post<{ tax_document_id: number; payments: InvoicePayment[] }>(
      `/invoices/${id}/payments/${paymentId}/tax-document`,
      vatRateId ? { vat_rate_id: vatRateId } : undefined,
    ).then(r => r.data),
  // Koncept vyúčtovací faktury k záloze → daňový doklad k přijaté platbě (koncept se odstraní)
  convertToTaxDocument: (id: number) =>
    api.post<{ proforma_id: number; tax_document_ids: number[] }>(
      `/invoices/${id}/convert-to-tax-document`,
    ).then(r => r.data),
  cancel: (id: number, mode: 'internal' | 'credit_note', reason: string = '') =>
    api.post<{ cancellation_id?: number; credit_note_id?: number; edit_url?: string; invoice?: Invoice }>(
      `/invoices/${id}/cancel`,
      { mode, reason },
    ).then(r => r.data),
  /** Zrušení interního storna — faktura se vrátí do stavu před stornem (issue #80). */
  uncancel: (id: number) =>
    api.post<{ invoice: Invoice; journal_entries_deleted: number }>(`/invoices/${id}/uncancel`).then(r => r.data),
  issueFinal: (proformaId: number, opts?: { tax_date?: string; due_date?: string; advance_paid_amount?: number | null }) =>
    api.post<{ final_invoice_id: number; edit_url: string; invoice: Invoice }>(
      `/invoices/${proformaId}/issue-final`,
      opts || {},
    ).then(r => r.data),
  // Zpětné propojení daňového dokladu se zálohovou fakturou (proforma)
  advanceCandidates: (id: number) =>
    api.get<{ candidates: AdvanceCandidate[] }>(`/invoices/${id}/advance-candidates`).then(r => r.data.candidates),
  // Opačný směr — z detailu zálohy nabídni nepropojené daňové doklady téhož odběratele
  finalCandidates: (id: number) =>
    api.get<{ candidates: AdvanceCandidate[] }>(`/invoices/${id}/final-candidates`).then(r => r.data.candidates),
  linkAdvance: (id: number, advanceId: number) =>
    api.post<Invoice>(`/invoices/${id}/link-advance`, { advance_id: advanceId }).then(r => r.data),
  unlinkAdvance: (id: number) =>
    api.delete<Invoice>(`/invoices/${id}/link-advance`).then(r => r.data),
  taxDocumentAdvanceCandidates: (id: number) =>
    api.get<{ candidates: AdvanceCandidate[] }>(`/invoices/${id}/tax-document-advance-candidates`).then(r => r.data.candidates),
  linkTaxDocumentAdvance: (id: number, advanceId: number) =>
    api.post<TaxDocumentAdvanceLink>(`/invoices/${id}/tax-document-advance`, { advance_id: advanceId }).then(r => r.data),
  unlinkTaxDocumentAdvance: (id: number) =>
    api.delete<{ advance_id: number }>(`/invoices/${id}/tax-document-advance`).then(r => r.data),
  // Faktura krytá ostatní pohledávkou (prodej zaúčtovaný už smlouvou)
  otherItemCandidates: (id: number, q = '') =>
    api.get<{ items: InvoiceOtherItemCandidate[] }>(`/invoices/${id}/other-item-candidates`, { params: q ? { q } : {} })
      .then(r => r.data.items),
  linkOtherItem: (id: number, otherItemId: number) =>
    api.post<Invoice>(`/invoices/${id}/other-item-link`, { other_item_id: otherItemId }).then(r => r.data),
  unlinkOtherItem: (id: number) =>
    api.delete<Invoice>(`/invoices/${id}/other-item-link`).then(r => r.data),
  openingBalance: (id: number) =>
    api.get<{ opening_balance: OpeningBalanceState }>(`/invoices/${id}/opening-balance`).then(r => r.data.opening_balance),
  markOpeningBalance: (id: number) =>
    api.put<{ opening_balance: OpeningBalanceState }>(`/invoices/${id}/opening-balance`).then(r => r.data.opening_balance),
  unmarkOpeningBalance: (id: number) =>
    api.delete<{ opening_balance: OpeningBalanceState }>(`/invoices/${id}/opening-balance`).then(r => r.data.opening_balance),
  // Postupné čerpání zálohy (koncept faktury odečte část daňového dokladu k záloze)
  advanceDrawdownCandidates: (id: number) =>
    api.get<AdvanceDrawdownCandidate[]>(`/invoices/${id}/advance-drawdown`).then(r => r.data),
  applyAdvanceDrawdown: (id: number, body: { proforma_id: number; amount?: number; percent?: number; basis?: AdvanceDrawdownBasis }) =>
    api.post<AdvanceDrawdownResult>(`/invoices/${id}/advance-drawdown`, body).then(r => r.data),
  /** Odečte vybrané zálohy celé (celý zbytek); vyúčtování smí skončit přeplatkem. */
  applyAdvanceDrawdownFull: (id: number, body: { proforma_ids: number[]; replace_header_advance?: boolean }) =>
    api.post<{ invoice: Invoice; drawdowns: unknown[] }>(`/invoices/${id}/advance-drawdown/full`, body).then(r => r.data),
  advanceDrawdownSuggestions: (id: number) =>
    api.get<AdvanceDrawdownSuggestions>(`/invoices/${id}/advance-drawdown/suggestions`).then(r => r.data),
  /** Hromadné odečtení záloh podle VS: náhled bez zápisu. */
  advanceDrawdownByVsPreview: (invoiceIds: number[]) =>
    api.post<AdvanceVsBulkResult>('/invoices/advance-drawdown/by-vs/preview', { invoice_ids: invoiceIds }).then(r => r.data),
  advanceDrawdownByVsApply: (invoiceIds: number[]) =>
    api.post<AdvanceVsBulkResult>('/invoices/advance-drawdown/by-vs/apply', { invoice_ids: invoiceIds, confirm: true }).then(r => r.data),
  /** Bez `proformaId` odebere čerpání všech záloh. */
  removeAdvanceDrawdown: (id: number, proformaId?: number) =>
    api.delete<Invoice>(`/invoices/${id}/advance-drawdown`, proformaId ? { params: { proforma_id: proformaId } } : undefined).then(r => r.data),
  clone: (id: number, opts?: { increment_month_in_descriptions?: boolean; issue_date?: string }) =>
    api.post<{ draft_id: number }>(`/invoices/${id}/clone`, opts || {}).then(r => r.data),
  bulkReissue: (invoiceIds: number[], opts?: { increment_month_in_descriptions?: boolean; issue_date?: string }) =>
    api.post<{ created: Array<{ source_id: number; draft_id: number }>; errors: Array<{ source_id: number; error: string }> }>(
      '/invoices/bulk-reissue',
      { invoice_ids: invoiceIds, ...opts },
    ).then(r => r.data),

  /**
   * Hromadné nastavení OSS (OSS-7). Náhled je povinný — provedení bez `confirm: true`
   * backend odmítne (428), takže UI nesmí volat `bulkOssApply` bez předchozího náhledu.
   */
  bulkOssPreview: (invoiceIds: number[], scope: OssBulkScope, set: OssBulkSet) =>
    api.post<OssBulkResult>('/invoices/bulk-oss/preview',
      { invoice_ids: invoiceIds, scope, set }).then(r => r.data),
  bulkOssApply: (invoiceIds: number[], scope: OssBulkScope, set: OssBulkSet) =>
    api.post<OssBulkResult>('/invoices/bulk-oss',
      { invoice_ids: invoiceIds, scope, set, confirm: true }).then(r => r.data),

  pdfUrl: (id: number, download: boolean = false) => {
    // Přímá navigace v prohlížeči neposílá X-Supplier-Id header (na rozdíl od axios) —
    // proto přidáváme supplier_id jako query param. Middleware ho přečte jako fallback.
    const sid = requestSupplierId()
    const params = new URLSearchParams()
    if (download) params.set('download', '1')
    if (sid && /^\d+$/.test(sid)) params.set('supplier_id', sid)
    const qs = params.toString()
    return `/api/invoices/${id}/pdf${qs ? '?' + qs : ''}`
  },

  /** Samostatný ISDOC; přímý odkaz potřebuje firmu okna místo axios hlavičky. */
  isdocUrl: (id: number) => {
    const sid = requestSupplierId()
    const params = new URLSearchParams()
    if (sid && /^\d+$/.test(sid)) params.set('supplier_id', sid)
    const qs = params.toString()
    return `/api/invoices/${id}/isdoc${qs ? '?' + qs : ''}`
  },

  importedPdfUrl: (id: number, inline: boolean = false) => {
    // Přímá navigace / iframe / <a href> neposílá X-Supplier-Id header (na rozdíl od
    // axios) — proto přidáváme supplier_id jako query param (middleware ho čte jako fallback).
    const sid = requestSupplierId()
    const params = new URLSearchParams()
    if (inline) params.set('inline', '1')
    if (sid && /^\d+$/.test(sid)) params.set('supplier_id', sid)
    const qs = params.toString()
    return `/api/invoices/${id}/imported-pdf${qs ? '?' + qs : ''}`
  },

  /** Nahraje nebo nahradí originál PDF vydané faktury. */
  uploadImportedPdf: (id: number, file: File) => {
    const fd = new FormData()
    fd.append('file', file, file.name)
    return api.post<InvoiceOriginalPdfMeta>(`/invoices/${id}/imported-pdf`, fd,
      { headers: { 'Content-Type': 'multipart/form-data' } }).then(r => r.data)
  },
  deleteImportedPdf: (id: number) =>
    api.delete<{ ok: boolean }>(`/invoices/${id}/imported-pdf`).then(r => r.data),
  /** Náhled hromadného nahrání: spáruje názvy souborů s fakturami firmy (nic neukládá). */
  matchImportedPdfs: (files: string[]) =>
    api.post<{ items: InvoiceOriginalPdfMatch[] }>('/invoices/imported-pdf/match', { files }).then(r => r.data.items),

  listPdfs: (id: number) =>
    api.get<{ items: Array<{
      id: number
      filename: string
      size_bytes: number
      sha256: string
      was_sent: boolean
      sent_to: string[] | null
      reason: string
      archived_at: string
    }> }>(`/invoices/${id}/pdfs`).then(r => r.data.items),

  archivedPdfUrl: (id: number, archiveId: number, download: boolean = false) => {
    const sid = requestSupplierId()
    const params = new URLSearchParams()
    if (download) params.set('download', '1')
    if (sid && /^\d+$/.test(sid)) params.set('supplier_id', sid)
    const qs = params.toString()
    return `/api/invoices/${id}/pdfs/${archiveId}${qs ? '?' + qs : ''}`
  },

  send: (id: number, payload?: { to?: string[]; cc?: string[]; bcc?: string[]; subject_override?: string | null; note?: string }) =>
    api.post<{ sent_to: string[]; cc: string[]; bcc: string[]; sent_at: string; is_test: false }>(
      `/invoices/${id}/send`,
      payload || {},
    ).then(r => r.data),

  /** Vyřešení příjemci dle kontaktů klienta / e-mailů zakázky (#86) — pro prefill modalu s provenancí. */
  recipients: (id: number, type: 'documents' | 'reminders' | 'approvals' = 'documents') =>
    api.get<{
      type: string
      to: string[]
      cc: string[]
      bcc: string[]
      resolved: Array<{ email: string; recipient: 'to' | 'cc' | 'bcc'; source: 'contact' | 'project' | 'main_email'; usage: string | null; label: string | null }>
    }>(`/invoices/${id}/recipients`, { params: { type } }).then(r => r.data),

  sendReminder: (id: number, payload?: { to?: string[]; cc?: string[]; bcc?: string[] }) =>
    api.post<{ invoice: Invoice; sent_to: string[]; cc: string[]; bcc: string[]; days_overdue: number; sent_at: string }>(
      `/invoices/${id}/reminder`,
      payload ?? {},
    ).then(r => r.data),

  bulkSendReminders: (invoiceIds: number[]) =>
    api.post<{
      sent: Array<{ invoice_id: number; sent_to: string[]; days_overdue: number }>;
      errors: Array<{ invoice_id: number; error: string }>;
    }>('/invoices/bulk-reminder', { invoice_ids: invoiceIds }).then(r => r.data),

  // Penalizace — úrok z prodlení (NV 351/2013)
  penaltyPreview: (id: number, params: { as_of?: string; principal?: number } = {}) =>
    api.get<PenaltyPreview>(`/invoices/${id}/penalty/preview`, { params }).then(r => r.data),

  createPenalty: (id: number, body: { as_of?: string; principal?: number } = {}) =>
    api.post<Invoice>(`/invoices/${id}/penalty`, body).then(r => r.data),

  activity: (id: number) =>
    api.get<Array<{
      id: number; user_id: number | null; user_name: string | null;
      action: string; payload: Record<string, unknown> | null; created_at: string;
    }>>(`/invoices/${id}/activity`).then(r => r.data),

  sendTest: (id: number) =>
    api.post<{ sent_to: string[]; sent_at: string; is_test: true }>(
      `/invoices/${id}/send-test`,
      {},
    ).then(r => r.data),

  sendTestReminder: (id: number) =>
    api.post<{ sent_to: string[]; sent_at: string; days_overdue: number; is_test: true }>(
      `/invoices/${id}/reminder-test`,
      {},
    ).then(r => r.data),

  // Schvalování výkazu zákazníkem
  requestApproval: (id: number, confirmation?: ZeroInvoiceConfirmation) =>
    api.post<{ sent_to: string[]; sent_at: string; invoice: Invoice }>(
      `/invoices/${id}/request-approval`,
      confirmation ?? {},
    ).then(r => r.data),

  requestApprovalTest: (id: number) =>
    api.post<{ sent_to: string[]; sent_at: string; is_test: true }>(
      `/invoices/${id}/request-approval-test`,
      {},
    ).then(r => r.data),

  // Web faktura — trvalý veřejný odkaz (ensure = idempotentní vytvoření + URL)
  publicLink: (id: number) =>
    api.post<InvoicePublicLink>(`/invoices/${id}/public-link`, {}).then(r => r.data),

  publishPublicLink: (id: number) =>
    api.post<InvoicePublicLink>(`/invoices/${id}/public-link/publish`, {}).then(r => r.data),

  regeneratePublicLink: (id: number) =>
    api.post<InvoicePublicLink>(
      `/invoices/${id}/public-link/regenerate`,
      {},
    ).then(r => r.data),

  updateApprovalStatus: (id: number, status: ApprovalStatus, rejectionReason?: string, confirmation?: ZeroInvoiceConfirmation) =>
    api.put<{
      invoice: Invoice
      auto_send?: { issued: boolean; sent_to: string[]; varsymbol: string | null }
      auto_send_error?: string
    }>(
      `/invoices/${id}/approval-status`,
      { status, rejection_reason: rejectionReason || null, ...confirmation },
    ).then(r => r.data),

  // Volitelné přílohy k dokladu (přibalí se při odeslání faktury / proformy / dobropisu)
  listAttachments: (invoiceId: number) =>
    api.get<{ items: InvoiceAttachment[] }>(`/invoices/${invoiceId}/attachments`).then(r => r.data.items),
  uploadAttachments: (invoiceId: number, files: File[]) => {
    const fd = new FormData()
    for (const f of files) fd.append('file[]', f, f.name)
    return api.post<{ created: number[]; items: InvoiceAttachment[]; total_size: number }>(
      `/invoices/${invoiceId}/attachments`,
      fd,
      { headers: { 'Content-Type': 'multipart/form-data' } },
    ).then(r => r.data)
  },
  deleteAttachment: (invoiceId: number, attachmentId: number) =>
    api.delete<{ deleted: number }>(`/invoices/${invoiceId}/attachments/${attachmentId}`).then(r => r.data),
  attachmentUrl: (invoiceId: number, attachmentId: number, download: boolean = false) => {
    const sid = requestSupplierId()
    const params = new URLSearchParams()
    if (download) params.set('download', '1')
    if (sid && /^\d+$/.test(sid)) params.set('supplier_id', sid)
    const qs = params.toString()
    return `/api/invoices/${invoiceId}/attachments/${attachmentId}${qs ? '?' + qs : ''}`
  },

  // Work report (výkaz víceprací)
  getWorkReport: (invoiceId: number) =>
    api.get<WorkReport | null>(`/invoices/${invoiceId}/work-report`).then(r => r.data),
  saveWorkReport: (invoiceId: number, payload: WorkReportPayload, force = false) =>
    api.put<WorkReport>(`/invoices/${invoiceId}/work-report`, payload, {
      params: force ? { force: 1 } : undefined,
    }).then(r => r.data),
  saveWorkReportMaterials: (invoiceId: number, payload: WorkReportMaterialsPayload, force = false) =>
    api.put<WorkReport>(`/invoices/${invoiceId}/work-report/materials`, payload, {
      params: force ? { force: 1 } : undefined,
    }).then(r => r.data),
  deleteWorkReport: (invoiceId: number, force = false) =>
    api.delete<{ deleted: true }>(`/invoices/${invoiceId}/work-report`, {
      params: force ? { force: 1 } : undefined,
    }).then(r => r.data),
}

export interface InvoiceAttachment {
  id: number
  invoice_id: number
  filename: string
  original_name: string
  size_bytes: number
  sha256: string
  mime_type: string
  uploaded_by: number | null
  uploaded_at: string
}

export interface WorkReportItem {
  id?: number
  description: string
  work_date?: string | null
  duration_minutes?: number | null
  hours: number
  rate: number
  total_amount?: number
  order_index: number
}

export interface WorkReportMaterial {
  id?: number
  description: string
  quantity: number
  unit: string
  /** Cena/MJ v cenové konvenci dokladu (prices_include_vat). */
  unit_price: number
  total_amount?: number
  order_index: number
}

export interface WorkReportDisplayOptions {
  compact: boolean
  date: boolean
  hours: boolean
  rate: boolean
  amount: boolean
}

export interface WorkReport {
  billing_preview?: WorkReportBillingPreview | null
  billing_template_id?: number | null
  billing_snapshot?: WorkReportBillingSnapshot | null
  billing_period?: string | null
  billing_stale?: boolean
  /** Důvod, proč uložené ujednání nejde vyhodnotit; rekapitulace pak chybí. */
  billing_error?: string | null
  display_options?: Partial<WorkReportDisplayOptions> | null
  effective_display_options?: WorkReportDisplayOptions
  id: number
  invoice_id: number
  project_id: number | null
  title: string
  total_hours: number
  total_amount: number
  /** Sazba DPH práce (12/21); null = fallback default faktury. */
  vat_rate_id: number | null
  material_title: string | null
  material_total: number
  material_vat_rate_id: number | null
  items: WorkReportItem[]
  materials: WorkReportMaterial[]
}

export interface WorkReportPayload {
  billing_template_id?: number | null
  billing_snapshot?: WorkReportBillingSnapshot | null
  billing_period?: string | null
  billing_stale?: boolean
  display_options?: Partial<WorkReportDisplayOptions> | null
  project_id: number | null
  title: string
  vat_rate_id?: number | null
  items: Array<{
    description: string
    work_date?: string | null
    duration_minutes?: number | null
    hours: number
    rate: number
    order_index: number
  }>
}

export interface WorkReportMaterialsPayload {
  project_id: number | null
  material_title: string
  material_vat_rate_id: number | null
  materials: Array<{
    description: string
    quantity: number
    unit: string
    unit_price: number
    order_index: number
  }>
}
