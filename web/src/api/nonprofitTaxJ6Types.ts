import type { JournalSourceRef } from '@/utils/journalSourceLink'
import type { PeriodFundingMissing } from './nonprofitTaxPeriodFunding'
export type J6ProfileKind = 'narrow_vpp' | 'broad_vpp' | 'non_vpp' | 'svj' | 'documented'
export type J6PoolKind = 'revenue' | 'expense'
export type J6PreviewKind = 'decision' | 'result' | 'coverage' | 'usage' | 'funding_reference' | 'funding_history' | 'activity'
export type J6FrozenKind = 'decision' | 'result' | 'coverage' | 'usage'

export interface J6Profile { kind: J6ProfileKind; evidence: string; entity_kind?: string }
export interface J6Method { mode: 'documented_manual'; valid_from: string; valid_to: string; legal_basis: string; evidence: string }
/** Připnutá revize právního profilu DPPO, ze které koncept převzal postavení. */
export interface J6LegalProfilePin { id: number; revision_no: number; record_hash: string }
export interface J6DraftHeader { profile: J6Profile; method?: J6Method; legal_profile?: J6LegalProfilePin }
export type J6LegalProfileState = 'none' | 'manual' | 'pinned_current' | 'pinned_same_kind_outdated' | 'conflict' | 'unavailable'
/** Shoda konceptu s potvrzeným právním profilem DPPO období; bez konceptu je state null. */
export interface J6LegalProfileStatus {
  state: J6LegalProfileState | null
  current: { id: number; revision_no: number; kind: Exclude<J6ProfileKind, 'documented'>; entity_type: string | null } | null
  pinned: { id: number; revision_no: number } | null
  /** Koncept tvrdí postavení profilu a lze připnout jeho aktuální revizi. */
  pinnable: boolean
  /** Jen bez konceptu: zapnutý modul SVJ; bez potvrzeného profilu založení pustí jen postavení SVJ. */
  svj_module?: boolean
  /** Jen u stavu unavailable (a bez konceptu): právní profil období nejde načíst. */
  error?: { code: string; message: string }
}
export interface J6Draft {
  id: number
  supplier_id: number
  period_id: number
  revision_no: number
  source_manifest_id: number
  source_input_hash: string
  header: J6DraftHeader
  created_by: number
  created_at: string
  updated_at: string
}
export type J6DraftAction = 'open' | 'restore' | 'reset' | 'pin' | 'preview' | 'confirm' | 'resolve' | 'group'
/** Dostupnost akce podle serveru (J6DraftAvailability); stejný důvod server vrátí při odmítnutí. */
export interface J6ActionCapability { allowed: boolean; code: string | null; message: string | null }
export interface J6Capabilities {
  can_edit: boolean
  can_preview: boolean
  can_confirm: boolean
  source_complete: boolean
  /** Podklady se od snímku konceptu změnily; null = nezjišťováno (po úpravě konceptu). */
  source_stale?: boolean | null
  /** false = sonda změny pravidel vynechána (odpověď úprav); klient ponechá poslední známý stav akcí. */
  rules_checked?: boolean
  pending_proposals?: number
  actions?: Record<J6DraftAction, J6ActionCapability>
  reason_code: string | null
}
export interface J6DraftEnvelope {
  draft: J6Draft; capabilities: J6Capabilities; legal_profile: J6LegalProfileStatus
  /** Povolené tituly a pole rozhodnutí podle postavení konceptu (NonprofitTaxDecisionSchema); null bez zvoleného postavení. */
  decision_schema?: J6DecisionSchema | null
}
/** Větev schématu rozhodnutí, kterou pro řádek podkladu určí server (mapa `decision_kinds` vedle řádků stránky). */
export type J6DecisionKind = 'revenue' | 'fund_release' | 'expense' | 'receipt' | 'fund_decrease' | 'svj_owner'
/**
 * Větev rozhodnutí řádku podle `NonprofitTaxRules::decisionBranch`; null = neznámý druh, pravidla ho odmítnou.
 * `deductible_fixed_zero` (jen náklad): uznatelná část musí být 0 bez ohledu na rozhodnutí (neuznatelný zdrojový náklad,
 * náklad SVJ s nativním podkladem).
 */
export interface J6DecisionKindRef { decision_kind: J6DecisionKind | null; decision_title_fixed?: string | null; deductible_fixed_zero?: boolean }
export type J6DecisionFieldType = 'boolean' | 'cents' | 'text' | 'enum' | 'receipt'
/** Podmínka pole: všechny klíče musí platit; `source.*` = vlastnost řádku podkladu, jinak fakt nebo pole rozhodnutí; null = pole není uvedené. */
export type J6DecisionRequires = Record<string, string | number | boolean | null>
/** Alternativa nabídky pole (`when`): pole se nabízí, když platí její `requires`; povinné, když má `required: true`. */
export interface J6DecisionFieldWhen { requires?: J6DecisionRequires; required: boolean }
/**
 * Fakt rozhodnutí. Klíč s tečkou je vnořené pole (`receipt.regime` → `facts.receipt.regime`), ovládá ho editor zvlášť.
 * `when`: pole se nabízí, jen když platí aspoň jedna alternativa (vedle `requires`); povinnost určí splněná alternativa.
 */
export interface J6DecisionFactField {
  key: string; type: J6DecisionFieldType; required: boolean
  requires?: J6DecisionRequires; values?: (string | number | boolean)[]; control?: 'receipt' | 'cohort'
  when?: J6DecisionFieldWhen[]
}
export interface J6DecisionTopField {
  required: boolean; allowed: boolean; type: J6DecisionFieldType
  requires?: J6DecisionRequires; values?: (string | number | boolean)[]; control?: 'receipt' | 'cohort'
  /** Kohorta: povinná, právě když druh činnosti řádku má doložené cenové skupiny; bez nich se neuvádí. */
  required_when_declared?: boolean
  /** Uznatelná část: musí být 0, když pole rozhodnutí (klíč) má jednu z hodnot; víc klíčů = stačí kterýkoli. */
  zero_when?: Record<string, (string | number | boolean)[]>
  /**
   * Přípustné hodnoty podle jiného pole nebo faktu rozhodnutí (`final_method` podle `final_regime`, `final_regime` ručně
   * doloženého daru podle `claim_exemption`): {pole: {hodnota pole jako v JSON: [hodnoty]}}. Dokud pole není vyplněné,
   * editor nenabízí nic; jinou dvojici pravidla odmítnou.
   */
  values_by?: Record<string, Record<string, (string | number | boolean)[]>>
}
export type J6DecisionTopKey = 'evidence' | 'legal_basis' | 'cohort' | 'deductible_cents' | 'final_regime' | 'final_method'
export interface J6DecisionTitleFields { facts: J6DecisionFactField[]; top: Record<J6DecisionTopKey, J6DecisionTopField> }
export interface J6DecisionKindSchema { titles: string[]; title_fields: Record<string, J6DecisionTitleFields> }
export type J6DecisionSchema = Record<Exclude<J6DecisionKind, 'svj_owner'>, J6DecisionKindSchema>
  & { svj_owner: J6DecisionKindSchema & { by_legal_basis: Record<string, string> } }
export interface J6Period { id: number; fiscal_year: number; starts_on: string; ends_on: string }
export interface J6SnapshotHeader {
  schema: 'nonprofit-j6-source.v2'
  scope: 'current-period-source'
  supplier_id: number
  period_id: number
  period: J6Period
  frameworks: unknown[]
  ruleset: string
  funding_history_mode: 'paged_assessment_graph_v1'
  source_fact_schemas: Record<string, string>
}
export interface J6CurrentSourceHeader { header: J6SnapshotHeader; input_hash: string; root_hash: string; row_count: number; finding_count: number; chunk_count: number }

export interface J6SourceRow {
  id: string
  line_id: number
  entry_id: number
  line_no: number
  account_id: number
  account_code: string
  date: string
  /** `receipt` = přijetí na fond (kredit 911), posuzuje se v roce přijetí mimo výsledek hospodaření. */
  kind: 'revenue' | 'expense' | 'receipt' | 'fund_decrease'
  amount_cents: number
  activity: string | null
  activity_kind_id: number | null
  tax_regime: string | null
  mandatory_non_deductible: boolean
  neutral: boolean
  axes: Record<string, { name?: string; code?: string; value_id?: number }> | []
  provenance: Record<string, unknown>
  origin: { line_id: number; type: string; id: number | null }
  source_type: string
  source_id: number | null
  allocation: Record<string, unknown> | null
  module_facts: Record<string, unknown> | unknown[]
  fund_release?: J6FundRelease
  /** Storno přijetí na fond z dřívějšího období: do ř. 30 se nepromítá, opravuje se rok přijetí. */
  prior_period_reversal?: true
}
export type J6FindingCode = 'missing_activity' | 'missing_activity_kind' | 'missing_tax_regime' | 'invalid_activity' | 'invalid_tax_regime' | 'unknown_activity_origin' | 'unknown_activity_kind_origin' | 'unknown_tax_regime_origin' | 'joint_allocation_required' | 'joint_dimensions_changed'
  | 'fund_debit_requires_paged' | 'fund_entry_ambiguous' | 'fund_receipt_requires_paged' | 'fund_release_requires_paged'
export interface J6SourceFinding { line_id: number; code: J6FindingCode }
/**
 * Kontext zápisu k řádku stránky podkladů podle současného deníku (ne podle snímku): doklad, popis,
 * protistrana a zdroj pro proklik. Zápis smazaný od snímku v mapě chybí, podklad i tak platí.
 */
export interface J6SourceEntryContext extends Partial<JournalSourceRef> {
  document_no: string | null
  description: string | null
  partner: string | null
}
/** Hodnota dimenze druhu činnosti (id → kód a název z číselníku firmy). */
export interface J6ActivityKindRef { code: string | null; name: string | null }
/** Kontext stránky podkladů; prázdná mapa přijde z PHP jako prázdné pole. */
export interface J6SourcePageContext {
  entries: Record<string, J6SourceEntryContext> | []
  activity_kinds: Record<string, J6ActivityKindRef> | []
  /** Větev rozhodnutí řádků stránky podle `id` řádku (draft source, podklad potvrzeného posouzení). */
  decision_kinds?: Record<string, J6DecisionKindRef> | []
}
export interface J6DraftSourcePage extends J6SourcePageContext {
  draft: J6Draft
  rows: J6SourceRow[]
  findings: J6SourceFinding[]
  after: string | null
  /** Rozhodnutí konceptu k řádkům stránky podle `id` řádku (`line:<id>`). */
  decisions: Record<string, J6TaxDecision> | []
  /** Návrh právního titulu podle účtu, jen řádky s návrhem (NonprofitTaxTitleSuggestion); platí až po uložení. */
  title_suggestions?: Record<string, string> | []
}
/** Filtr podkladů přes celý snímek; `decided` jen u konceptu. Stránka může být prázdná a přesto mít `after`. */
export interface J6SourceFilter {
  account_id?: number
  kind?: J6SourceRow['kind']
  activity_kind_id?: number
  decided?: 'yes' | 'no'
  /** Jeden řádek podkladu podle `id` (`line:<id>`); hledá se průchodem celého snímku jako ostatní filtry. */
  source_id?: string
  /** Skupina řádků podle klíče skupiny (výběr řádků skupinového zápisu); server ji vyhodnotí stejným klíčem jako souhrn skupin. */
  group?: string
}
/** Řádek deníku, na který se smí odkazovat `facts.receipt.line_id`; nabízí ho server stejným pravidlem, jakým ho potvrzení ověří. */
/** Údaje řádku a zápisu mohou chybět (řádek bez kontextu); token je nedostane nikdy. */
export interface J6ReceiptCandidate {
  id: string
  line_id: number
  date: string | null
  entry_id: number | null
  document_no: string | null
  description: string | null
  partner: string | null
  account_id: number | null
  account_code: string | null
  account_name: string | null
  amount_cents: number | null
  period_id: number | null
  fiscal_year: number | null
  /** Přijetí posoudila potvrzená revize. */
  confirmed: boolean
  /** Přijetí rozhoduje tento koncept. */
  decided_in_draft: boolean
  /** Rozhodnutí potřebuje doložení zacházení v roce přijetí (`facts.receipt.treatment_evidence`). */
  needs_treatment_evidence: boolean
  /** Titul a volba osvobození, se kterými bylo přijetí posouzené (potvrzením nebo konceptem). */
  receipt_title: string | null
  receipt_claim_exemption: boolean | null
  /** Řádek vznikl přídělem ze zisku (u daru a úbytku fondu se nenabízí). */
  from_profit: boolean
  /** Částka přijetí bez čerpání a úbytků platných revizí ostatních období. */
  remaining_cents: number
}
/** Stránka může mít méně řádků než limit a přesto neprázdné `after`. */
/** `source_check` = token ověření podkladů; klient ho pošle s dalším načtením nabídky téhož řádku (jiný titul či fakta). */
export interface J6ReceiptCandidatePage { rows: J6ReceiptCandidate[]; after: string | null; source_check?: string | null }
/** Stav vybraného řádku přijetí v nabídce (J6ReceiptPicker); `stale` = koncept je vůči deníku zastaralý. */
export type J6ReceiptListing = 'listed' | 'pending' | 'unlisted' | 'stale'
/**
 * Ověření podkladů nabídky přijetí pro jedno otevření rozhodnutí řádku (drží editor, sdílí ho výběr přijetí i po skrytí):
 * `token` = `source_check` serveru (propadlý token server jen ověří znovu), `pending` = běžící načtení bez tokenu, na jehož ověření další načtení počká,
 * `refused` = odmítnutí kvůli obnově konceptu (zastaralé podklady, dřívější pravidla): platí do nové revize či otevření.
 */
export interface J6ReceiptSourceCheck { token: string | null; pending: Promise<unknown> | null; refused: unknown }
/** Fakta rozhodnutí, která nabídka zohlední; chybějící převezme z rozhodnutí přijetí. */
export interface J6ReceiptCandidateFacts { claim_exemption?: boolean; asset_purpose?: boolean; receipt_regime?: 'subject' | 'out_of_scope' }
/** Zjištění podkladů období po účtu a kódu (jeden průchod podkladů na vyžádání). */
export interface J6SourceFindingGroup { account_id: number; account_code: string; account_name: string | null; code: J6FindingCode; line_count: number }
export interface J6SourceFindingSummary { source: J6CurrentSourceHeader; line_count: number; groups: J6SourceFindingGroup[] }
/** Řádek se zjištěním; zdroj zápisu nese stejná pole jako deník (journalSourceLink). */
export interface J6SourceFindingLine extends JournalSourceRef {
  line_id: number
  entry_id: number
  line_no: number
  date: string
  account_code: string
  /** `fund` = řádek nejednoznačného složeného zápisu fondu, který mezi výnosy ani náklady nepatří. */
  kind: 'revenue' | 'expense' | 'fund'
  amount_cents: number
  codes: J6FindingCode[]
  source_type: string
  source_id: number | null
  /** Další pole zdroje, která deník vrací ke štítku (číslo dokladu zdroje, reference banky, název majetku). */
  source_ref?: string | null
  source_bank_ref?: string | null
  source_asset_name?: string | null
  document_no: string | null
  description: string | null
}
export interface J6SourceFindingFilter { code?: J6FindingCode; account?: string }
export interface J6SourceFindingPage { rows: J6SourceFindingLine[]; after: string | null }

/** Osy členění, které hromadné rozhodnutí doplňuje. */
export type J6ClassificationAxis = 'activity' | 'activity_kind' | 'tax_regime'
export interface J6ClassificationFilter { accounts?: string[]; source_types?: string[]; partner_id?: number | null; date_from?: string | null; date_to?: string | null }
/** `values` = zvolené hodnoty os, `derive` = Činnost odvozená z implikací hodnot jiné dimenze (Středisko). */
export type J6ClassificationMode = 'values' | 'derive'
export interface J6ClassificationRequest { filter: J6ClassificationFilter; values: Partial<Record<J6ClassificationAxis, number | null>>; apply_rules: boolean; mode?: J6ClassificationMode
  /** Druh činnosti podle vlastní dimenze řádku: hodnota dimenze → druh. */
  kind_from?: Record<number, number>
  /** Předběžné zařazení navržené podle činnosti a účtu. */
  suggest_regime?: boolean
  /** Hodnoty bez doloženého původu doložit beze změny. */
  keep_existing?: boolean }
export interface J6ClassificationAxisCounts { set: number; replace: number; document: number; from_rule: number; derived: number; kept: number }
export interface J6ClassificationPreview {
  line_count: number
  assignment_count: number
  untouched_lines: number
  by_axis: Record<J6ClassificationAxis, J6ClassificationAxisCounts>
  accounts: { account_code: string; line_count: number; amount_cents: number }[]
  plan_hash: string
  blocked: { code: string; message: string } | null
  rules_available: boolean
}
export interface J6ClassificationSkip { entry_id: number; lines: number; code: string; message: string }
export interface J6ClassificationResult {
  batch_id: number
  line_count: number
  changed_lines: number
  documented_assignments: number
  skipped_entries: number
  skipped_lines: number
  skipped: J6ClassificationSkip[]
}
export interface J6ClassificationBatch {
  id: number
  filter: J6ClassificationFilter
  assignments: { values: Partial<Record<J6ClassificationAxis, { type_id: number; value_id: number }>>; apply_rules: boolean; mode?: J6ClassificationMode }
  reason: string
  result: J6ClassificationResult | null
  created_at: string
  created_by_name: string | null
}

export interface J6TaxDecision {
  final_regime?: 'subject' | 'exempt' | 'out_of_scope' | ''
  final_method?: 'return' | 'none' | 'final_withholding' | 'unbooked_addition' | 'deferred' | ''
  title: string
  evidence: string
  legal_basis?: string
  deductible_cents?: number
  cohort?: string
  facts?: Record<string, string | number | boolean | J6GiftReceiptReference>
}
/** Odkaz zúčtování daru z fondu na jeho přijetí (řádek kreditu fondu), případně doložení roku přijetí bez posouzení. */
export interface J6GiftReceiptReference { line_id?: number; treatment_evidence?: string; regime?: 'subject' | 'out_of_scope' }
/** Vazba výnosu na čerpání fondu: modul fondů (s řádkem přijetí a nákladem) nebo ruční zápis 911/648. */
export type J6FundRelease =
  | { mode: 'capital'; capital_source_id: number; event_id: number; operation: 'release' | 'reverse'; receipt_line_id: number; cost_line_id: number | null; capital_endowment?: true; receipt_carried?: true }
  | { mode: 'manual'; fund_line_id: number; prior_period_reversal?: true; reversed_line_id?: number }
export interface J6TaxActivity { evidence: string; cohorts?: Record<string, string> }
export interface J6TaxPool { evidence: string; prior_period_review?: { evidence: string; legal_basis: string; adjustment_cents: number } }
export interface J6TaxFundingLink { amount_cents: number; evidence: string; deductible_funded_cents?: number | null }
export interface J6DecisionRow { source_id: string; payload: J6TaxDecision; record_hash: string }
export interface J6ActivityRow { activity_kind_id: string; payload: J6TaxActivity; record_hash: string }
export interface J6PoolRow { pool_kind: J6PoolKind; anchor: string; payload: J6TaxPool; record_hash: string }
export interface J6LinkRow { source_id: string; cost_id: string; payload: J6TaxFundingLink; record_hash: string }
export interface J6MemberRow { member_id: string }
/** Kontext řádku deníku zmíněného v kolekci konceptu (kotva, člen, vazba, rozhodnutí) podle současného deníku. */
export interface J6LineContext { entry_id: number; date: string | null; document_no: string | null; description: string | null; partner: string | null;
  /** Jen řádky z odpovědi s chybou; účet, strana a částka i u náhledu obnovy a návrhů přenosu. */
  line_text?: string | null; account_code?: string; side?: 'debit' | 'credit'; amount_cents?: number
  /** Náhled obnovy a návrhy přenosu: k zápisu (`row_*` k dvojici řádku) existuje v deníku storno, nebo je sám stornem. */
  reversal?: 'has_reversal' | 'reversal' | 'row_has_reversal' | 'row_reversal' | null }
/** Fond nebo vazba konceptu proti období: jen v konceptu, převzatý (platný, zastaralý), nebo ruční (stejný, odlišný, uložený zrušen). */
export type J6PeriodState = 'none' | 'same' | 'outdated' | 'equal' | 'differs' | 'cancelled'
/** Stránka kolekce konceptu; `lines` popisuje řádky deníku zmíněné na stránce (PHP prázdnou mapu posílá jako []). */
export interface J6DraftCollectionPage<T> { draft: J6Draft; rows: T[]; after: string | null; period_states?: Record<string, J6PeriodState> | []; lines?: Record<string, J6LineContext> | []; assessments?: Record<string, J6AssessmentRef> | [] }

export interface J6PatchRequest<TUpsert, TDelete> { expected_revision: number; upserts: TUpsert[]; deletes: TDelete[] }
/**
 * Větev skupiny podkladu (J6SourceGroupKey::BRANCHES): větev pravidel řádku, `expense:zero` = náklad s pevně nulovou
 * uznatelnou částí, `unknown` = řádek, který pravidla neznají.
 */
export type J6SourceGroupBranch = 'revenue' | 'expense' | 'expense:zero' | 'fund_release' | 'svj_owner' | 'receipt' | 'fund_decrease' | 'unknown'
/** Důvod, proč řádek skupiny zůstává na rozhodnutí po řádku: zjištění podkladu nebo větev rozhodovaná jen po řádku. */
export type J6SourceGroupException = 'finding' | 'fund_release' | 'svj_owner' | 'receipt' | 'fund_decrease' | 'unknown'
/**
 * Skupina řádků podkladu z jedné části souhrnu (J6SourceGroupScan::summary). Počty a mapy se mezi částmi sčítají podle `key`.
 * PHP vrací prázdnou mapu jako prázdné pole.
 */
export interface J6SourceGroup {
  key: string
  branch: J6SourceGroupBranch
  account_id: number
  activity: string | null
  activity_kind_id: number | null
  tax_regime: string | null
  account_code: string | null
  rows: number
  amount_cents: number
  decided: number
  /** Nerozhodnuté řádky bez výjimky: co skupinový zápis zapíše. */
  writable: number
  exceptions: Partial<Record<J6SourceGroupException, number>> | []
  titles: Record<string, number> | []
  cohorts: Record<string, number> | []
  /** Návrh právního titulu podle účtu skupiny; null = bez návrhu. */
  title_suggested?: string | null
}
export interface J6SourceGroupPage {
  revision: number
  groups: J6SourceGroup[]
  /** Doložené kohorty druhů činnosti skupin této části (druh činnosti => kohorty). */
  declared_cohorts: Record<string, string[]> | []
  after: string | null
}
export interface J6SourceGroupRow { source_id: string; decision_hash: string | null; exception: J6SourceGroupException | null }
export interface J6SourceGroupRowPage { revision: number; rows: J6SourceGroupRow[]; after: string | null }
/** Ověření šablony nad jednou dávkou řádků skupiny; `deductible` jen u nákladu (`full` = celá částka řádku, `none` = 0). */
export interface J6SourceGroupCheckRequest {
  revision: number
  group: string
  template: J6TaxDecision
  deductible: 'full' | 'none' | null
  /** Co řádky jsou, chce-li titul hrubý úrok a sraženou daň: `gross` = hrubý úrok, `withheld` = sražená daň. */
  interest?: 'gross' | 'withheld'
  source_ids: string[]
}
export interface J6SourceGroupCheckError { source_id: string; code: string; field: string | null; message: string }
export interface J6SourceGroupCheck {
  revision: number
  checked: number
  refused: number
  /** Prvních 20 chyb pravidel dávky. */
  errors: J6SourceGroupCheckError[]
  /** Rozhodnutí přijatých řádků přesně tak, jak se zapíší přes PATCH rozhodnutí. */
  decisions: { source_id: string; payload: J6TaxDecision }[]
  /** Přijaté řádky se znaménkem opačným k volbě `interest` (záporný úrok, kladná daň). */
  opposite_sign?: string[]
  /** Součet přijatých řádků dávky v haléřích se znaménkem a u nákladu jejich uznatelná část (null u výnosu). */
  totals: { amount_cents: number; deductible_cents: number | null }
  /** Doklad, datum a protistrana odmítnutých řádků (`errors[].source_id`) a řádků `opposite_sign`; prázdná mapa přichází jako pole. */
  lines?: Record<string, J6LineContext> | []
}
/** Upozornění náhledu: úrok a sražená daň na jednom účtu posouzené rozdílně (J6InterestMismatch), dobropis nebo storno financovaného nákladu z pozdějšího období (`funding_later_correction`), nulová uznatelná část čerpání u částečně uznatelného nákladu (`funding_zero_overlap`: náklad, zdroj a nejvyšší přípustná část `max_cents`), záporné řádky nákladů mimo fondy vedle nákladu, na který čerpá modul fondů (`funding_correction_beside_capital`), a ve fondech, na které se nečerpá (`funding_unfunded_correction`), čerpání nad náklad po opravách (`funding_corrected_overdrawn`) a opravený doklad s hrazenými i nehrazenými řádky (`funding_corrected_rows`), obojí s částkou překročení. Neblokuje; `rows` je nejvýš 20 řádků z `count`, u upozornění na opravy všechny. */
export interface J6PreviewWarning {
  code: 'interest_tax_in_base' | 'interest_gross_in_base' | 'funding_later_correction' | 'funding_zero_overlap' | 'funding_correction_beside_capital' | 'funding_corrected_overdrawn' | 'funding_corrected_rows' | 'funding_unfunded_correction'
  account_code: string
  count: number
  amount_cents: number
  rows: { source_id: string; amount_cents: number; funding_source_id?: string; max_cents?: number }[]
}
export interface J6PreviewReceipt {
  header: Record<string, unknown>
  root_hashes: Record<J6FrozenKind, string>
  counts: Record<J6FrozenKind, number>
  evidence_root_hashes: Record<'funding_reference' | 'funding_history', string>
  evidence_counts: Record<'funding_reference' | 'funding_history', number>
  summary: Record<string, number | string | boolean | null>
  preview_token: string
  preview_hash: string
  expires_in: 900
  warnings?: J6PreviewWarning[]
  /** Fondy a vazby uložené k období, které koncept nepoužívá v platné podobě; potvrzení je nechá odsouhlasit. */
  missing_funding?: PeriodFundingMissing
  /** Doklady řádků vyjmenovaných v upozorněních. */
  lines?: Record<string, J6LineContext> | []
}
/** Posouzení jiného roku, na které odkazuje stránka financování (mapa `assessments` vedle řádků). */
export interface J6AssessmentRef { period_id: number; fiscal_year: number; revision_no: number; status: string }
export interface J6PreviewPage { kind: J6PreviewKind; rows: Record<string, unknown>[]; next_page: number | null; lines?: Record<string, J6LineContext> | []; assessments?: Record<string, J6AssessmentRef> | [] }
/** Řádek výsledku (J6AuthoritativeCalculator::finishRow): řádek podkladu s rozhodnutím a dopadem do základu daně. */
export interface J6ResultRow extends J6SourceRow {
  decision: J6TaxDecision
  group: string
  deductible_cents: number
  classification: { regime: string; method: string; legal_basis: string | null }
  adjustment_cents: number
  funded_excluded_cents: number
  fund_exempt_cents?: number
  result_row_hash: string
}
/** Řádek výsledku dřívějšího posouzení, na který se odkazuje financování. */
export interface J6FundingReferenceRow extends J6ResultRow { reference_assessment_id: number; reference_context_current: boolean; reference_current: boolean }
export interface J6CoverageRow { source_id: string; source_line_id: number | null; source_row_hash: string; decision_record_hash: string; result_row_hash: string; coverage_record_hash: string }
/** Záznam rozhodnutí v proudu náhledu podle druhu záznamu. */
export interface J6DecisionRecordRow {
  record_kind: 'activity' | 'source' | 'funding_pool' | 'funding_member' | 'funding_link'
  decision_record_hash: string
  source_id?: string
  activity_kind_id?: string
  pool_kind?: J6PoolKind
  anchor?: string
  member_id?: string
  cost_id?: string
  payload?: Record<string, unknown>
}
/** Čerpání zdroje financování (kotva) jeho členem. */
export interface J6UsageRow { anchor: string; member_id: string; net_source_cents: number; prior_drawdown_cents: number; drawdown_cents: number; remaining_cents: number; usage_record_hash: string }
export interface J6FundingHistoryRow extends J6UsageRow { assessment_id: number; period_id: number; status: string; current: boolean }
/** Skupina ročního testu činnosti (druh činnosti × kohorta); jen v náhledu, mimo otisky. */
export interface J6ActivityGroupRow {
  group: string
  activity_kind_id: string
  cohort: string
  revenue_cents: number
  cost_cents: number
  regime: 'subject' | 'out_of_scope'
  contribution_cents: number
}
export type J6AssessmentStatus = 'confirmed' | 'withdrawn'
export type J6StorageVersion = 'paged_v2' | 'legacy_json_v1' | 'legacy_json_v2'
export interface J6BridgeSummary {
  accounting_result_cents: number
  excluded_revenue_cents: number
  cost_addbacks_cents: number
  assessed_result_cents: number
  source_row_count: number
  [key: string]: number | string | boolean | null
}
export interface J6AssessmentSummary {
  id: number
  supplier_id: number
  period_id: number
  revision_no: number
  previous_id: number | null
  status: J6AssessmentStatus
  reason: string
  ruleset: string
  storage_version: J6StorageVersion
  created_by: number
  created_at: string
  summary: J6BridgeSummary | null
  source_input_hash: string | null
  snapshot_input_hash: string | null
  receipt_hash: string | null
  legal_profile?: J6LegalProfilePin | null
  conversion_required?: boolean
}
/** Dnešní profil období a shoda poslední potvrzené revize s ním; conflict null = server neví, manual = DPPO 504 posouzení nepřevezme. */
export interface J6LegalStatus { kind: string | null; unprovable: boolean; conflict: boolean | null; manual: boolean }
export interface J6HistoryHead { assessment_id: number | null; revision_no: number; status: J6AssessmentStatus | null; /** null = server ho nevydal (API token): shoda je neověřená. */ legal_status: J6LegalStatus | null }
export interface J6AssessmentHistoryPage { head: J6HistoryHead; rows: J6AssessmentSummary[]; after: string | null }
export interface J6PeriodSummary { source: J6CurrentSourceHeader; latest: J6AssessmentSummary | null }
export interface J6CurrentDraft {
  draft: J6Draft | null; capabilities: J6Capabilities | null; actions?: Record<J6DraftAction, J6ActionCapability>; legal_profile: J6LegalProfileStatus
  /** Schéma rozhodnutí postavení rozpracovaného konceptu (jako v obálce konceptu); bez konceptu null. */
  decision_schema?: J6DecisionSchema | null
}
export type J6RestoreKind = 'carried' | 'carried_result_changed' | 'review' | 'invalid' | 'changed' | 'vanished' | 'unverified' | 'new'
  | 'activity_carried' | 'activity_vanished' | 'pool_carried' | 'pool_review' | 'link_carried' | 'link_review' | 'blocking'
export interface J6RestorePreview {
  preview_token: string
  plan_hash: string
  /** `period_kept` = nepřevzaté záznamy bez návrhu, jejich obsah drží rozhodnutí uložená k období. */
  counts: Record<J6RestoreKind | 'proposals' | 'period_kept', number>
  posture_changed: boolean
  source_changed: boolean
  target: { profile: J6Profile; legal_profile: J6LegalProfilePin | null; method: boolean }
  expires_in: number
}
export interface J6RestoreRowSummary { line_id: number | null; account_code: string | null; date: string | null; kind: 'revenue' | 'expense' | null; amount_cents: number | null; activity_kind_id: number | null }
export interface J6RestoreResult { regime?: string; method?: string; deductible_cents?: number; error?: string }
export interface J6RestoreRow {
  source_id?: string
  row?: J6RestoreRowSummary | null
  title?: string | null
  review_fields?: string[]
  message?: string
  before?: J6RestoreResult
  after?: J6RestoreResult
  code?: string
  target_posture?: string
  activity_kind_id?: string
  pool_kind?: J6PoolKind
  anchor?: string
  cost_id?: string
  /** Kotva fondu nebo konec vazby, které nové podklady nemají: souhrn řádku z podkladů konceptu. */
  vanished?: Record<string, J6RestoreRowSummary>
}
/** Doklady řádků a názvy druhů činnosti ke stránce náhledu obnovy nebo návrhů (prázdná mapa přichází jako []). */
export interface J6RestoreContext { lines?: Record<string, J6LineContext> | []; activity_kinds?: Record<string, J6ActivityKindRef> | [] }
export interface J6RestorePage extends J6RestoreContext { kind: J6RestoreKind; rows: J6RestoreRow[]; next_page: number | null }
export interface J6RestorePreviewRequest { expected_revision: number; profile?: J6Profile; method?: J6Method }
export interface J6RestoreRequest extends J6RestorePreviewRequest { plan_hash: string }
export type J6ProposalKind = 'decision' | 'activity' | 'pool' | 'link'
export interface J6Proposal {
  record_kind: J6ProposalKind
  record_key: string
  candidate_key: string | null
  reason: string
  payload: Record<string, unknown>
  detail: { row?: J6RestoreRowSummary | null; title?: string | null; review_fields?: string[]; message?: string
    /** Verze uložená k období, ze které záznam konceptu vznikl: platná, nebo mezitím nahrazená či zrušená. */
    period_record?: 'current' | 'superseded' }
  /** Zaniklá kotva fondu nebo konec vazby: souhrn z návrhu zaniklého rozhodnutí téhož řádku. */
  vanished?: Record<string, J6RestoreRowSummary>
  created_revision: number
}
export interface J6ProposalIdentity { record_kind: J6ProposalKind; record_key: string }
export interface J6ResolveProposalsRequest { expected_revision: number; apply: J6ProposalIdentity[]; dismiss: J6ProposalIdentity[] }
export interface J6AssessmentCompletion { assessment_id: number; supplier_id: number; period_id: number; revision: number; status: J6AssessmentStatus; request_hash: string; receipt: Record<string, unknown> }
export interface J6WithdrawRequest { reason: string; idempotency_key: string }
export interface J6ConvertRequest { expected_storage_version: J6StorageVersion; expected_input_hash: string; reason: string }
export type J6DocumentFormat = 'pdf' | 'xlsx'
export interface J6FrozenSourcePage { rows: J6SourceRow[]; findings: J6SourceFinding[]; after: string | null }
/** Podklad potvrzeného posouzení pro pracovní plochu: tytéž řádky jako veřejná stránka a k nim kontext. */
export interface J6AssessmentSourcePage extends J6FrozenSourcePage, J6SourcePageContext {}
export interface J6FrozenCalculationPage { kind: J6FrozenKind; rows: Record<string, unknown>[]; after: string | null; lines?: Record<string, J6LineContext> | []; assessments?: Record<string, J6AssessmentRef> | [] }

/** Postavení vynechte, je-li potvrzený právní profil DPPO: server ho převezme a připne revizi. */
export interface J6DraftOpenRequest { profile?: J6Profile; method?: J6Method }
export interface J6PinLegalProfileRequest { expected_revision: number }
export interface J6DraftResetRequest extends J6DraftOpenRequest { expected_revision: number }
export interface J6ConfirmRequest { expected_revision: number; expected_assessment_id: number | null; expected_preview_hash: string; reason: string; idempotency_key: string; missing_funding_hash?: string }

/** Stav řádku společné alokace v alokaci a v deníku (`error.joint` u 409 nonprofit_tax_joint_changed). */
export interface J6JointLineState {
  account_code: string
  side: 'debit' | 'credit'
  /** Částka v Kč, červený řádek záporně. */
  amount: string
}
/** Řádek společné alokace, který v deníku nesouhlasí s alokací nebo chybí (`error.joint`, NonprofitTaxJointChange v OpenAPI). */
export interface J6JointChange {
  reason: 'account' | 'amount' | 'missing'
  remedy: 'rebook' | 'support'
  role: string
  batch_id: number
  allocation_date: string
  allocation_reason: string
  cancellation_date: string | null
  line_id: number
  line_ids: number[]
  entry_id: number | null
  entry_date: string | null
  document_label: string | null
  expected: J6JointLineState
  actual: J6JointLineState | null
}
