import { api } from './client'

export type ImportKind = 'auto' | 'issued' | 'purchase'

/**
 * Stav, ve kterém mají vzniknout PŘIJATÉ doklady. Koncept se nezapočítává do nákladů,
 * závazků ani do výkazů, takže dávková migrace z jiného systému dává smysl jen jako
 * `received` — jinak by účetní musela stovky dokladů otevřít jeden po druhém.
 */
export type PurchaseImportStatus = 'received' | 'draft'

/**
 * Režim převzetí VYDANÝCH dokladů: `auto` doklad dorovná (dopočet daně, odběratel
 * podle IČO), `strict` ho převezme přesně podle souboru a neshody nahlásí ve varováních.
 * Server bez parametru použije `auto`; rozhraní importu posílá režim vždy.
 */
export type IssuedImportMode = 'auto' | 'strict'

export interface ImportResultRow {
  file: string
  status: 'created' | 'skipped' | 'failed'
  /** Doklad už v systému byl — status zůstává 'created' (v systému je), ale nevznikl teď. */
  duplicate?: boolean
  reason?: string
  /** Strojový důvod vyčlenění; `payroll_posting` = zaúčtování mezd z PAMICY, ne faktury. */
  code?: string
  kind?: 'issued' | 'purchase' | null   // backend dispatch route (auto → konkrétní)
  invoice_id?: number          // pro issued
  purchase_invoice_id?: number  // pro purchase
  client_id?: number
  client_created?: boolean
  vendor_id?: number
  project_id?: number | null
  varsymbol?: string
  imported_status?: 'paid' | 'issued'

  // ── Vysvětlivky k dokladu ────────────────────────────────────────────────
  // Doklad rozstřelený dřív, než se vůbec dostal k řádkům (nečitelný soubor,
  // cizí IČO, výjimka), nese jen `reason` — proto je všechno níž volitelné
  // a čte se přes `?? []` / `?? 0`.
  /** Co jsme dopočítali nebo přepočetli (kurz, ceny včetně DPH, zařazení do OSS). */
  notes?: string[]
  /** Co si uživatel musí ověřit ručně. Chodí i u úspěšně vytvořeného dokladu. */
  warnings?: string[]
  varsymbol_substituted?: boolean
  /** Číslo dokladu ze zdrojového systému — jediný údaj, pod kterým ho tam najde. */
  document_number?: string | null

  // Per-doklad čítače řádků posílá backend jen u status = 'created'.
  oss_items?: number
  oss_rate_type_unknown?: number
  oss_manual_review?: number
  oss_credit_note_pending_period?: number
}

/**
 * Souhrn počítá backend, ne frontend: kdyby si ho tabulka sečetla z `results`,
 * rozešel by se s tím, co se opravdu zapsalo.
 */
export interface ImportSummary {
  created: number
  /** Doklad v souboru už v systému byl — do `created` se nepočítá, jinak by opakovaná dávka hlásila stovky „vytvořených". */
  duplicates?: number
  skipped: number
  failed: number
  /** ŘÁDKŮ zařazených do OSS (jen z vytvořených dokladů). */
  oss_items?: number
  /** Z toho řádků bez typu sazby — bez ručního doplnění se do OSS podání nedostanou. */
  oss_rate_type_unknown?: number
  /**
   * ŘÁDKŮ, u nichž systém neurčil místo plnění (sazba platí v zemi dodavatele i ve státě
   * spotřeby, nebo se číselníku nedalo zeptat). Takové řádky JSOU OSS a jsou tedy
   * započítané i v `oss_items` — kategorie se PŘEKRÝVAJÍ, nejsou disjunktní.
   */
  oss_manual_review?: number
  /** DOKLADŮ typu dobropis s OSS řádkem bez původního období. */
  oss_credit_notes_pending_period?: number
  /** DOKLADŮ s dosazeným variabilním symbolem (i přeskočených a odmítnutých). */
  varsymbol_substituted?: number
  /** DOKLADŮ s aspoň jedním varováním. */
  with_warnings?: number
}

export interface ImportBatchDeleteResult {
  deleted: number
  deleted_invoices: number
  deleted_purchase_invoices: number
  skipped: Array<{ kind: string; id: number; varsymbol: string | null; reason: string }>
  retention_overridden: number
}

/**
 * Zahodí doklady jedné importní dávky. První dávka se při migraci téměř nikdy
 * nenahraje správně a mazat tisíce dokladů po jednom nejde. Zaúčtovaný, zamčený nebo
 * uhrazený doklad se přeskočí — ten patří na jednodokladovou cestu, kde je vidět
 * storno zápisu.
 */
export async function deleteImportBatch(batchId: string, ackRetention = false): Promise<ImportBatchDeleteResult> {
  const qs = ackRetention ? '?ack_retention=1' : ''
  const r = await api.post<ImportBatchDeleteResult>(`/admin/import/batches/${batchId}/delete${qs}`, {})
  return r.data
}

export interface ImportReport {
  summary: ImportSummary
  results: ImportResultRow[]
  /** Značka dávky — pod ní jdou právě naimportované doklady hromadně zahodit. */
  batch_id?: string
  /** Běh na pozadí zrušil uživatel — doklady založené do té chvíle v systému zůstávají. */
  cancelled?: boolean
  /** Kolik dokladů z dávky se po zrušení nezpracovalo. */
  not_processed?: number
}

/**
 * Stav importu běžícího na pozadí. Tvar sdílí s ostatními `import_jobs` (iDoklad,
 * Fakturoid, dokumenty) — jde o tutéž tabulku i tentýž worker.
 */
export interface FileImportJob {
  id: number
  status: 'queued' | 'running' | 'completed' | 'completed_with_warnings' | 'failed' | 'cancelled'
  total_items: number | null
  processed: number
  created_count: number
  skipped_count: number
  failed_count: number
  current_step: string | null
  log_text: string | null
  last_error: string | null
}

export interface StartedImportJob {
  job_id: number
  status: string
  files: number
  kind: ImportKind
}

/**
 * Spustí import na pozadí. Dávka z jiného systému má běžně tisíce dokladů —
 * synchronní {@link uploadImport} na ni nestačí a její utnutí uprostřed nechá doklady
 * založené, ale nedorovná číselné řady ani nepřepočte statistiky klientů.
 *
 * Soubory jdou po částech (PHP bere v jednom požadavku jen omezený počet souborů
 * a bajtů); server je skládá do jedné dávky a job založí až poslední požadavek.
 */
export const IMPORT_JOB_MAX_FILES = 5000
export const IMPORT_JOB_MAX_FILE_BYTES = 40 * 1024 * 1024
const CHUNK_FILES = 20
const CHUNK_BYTES = 40 * 1024 * 1024

export async function startImportJob(
  files: File[],
  kind: ImportKind = 'auto',
  purchaseStatus: PurchaseImportStatus = 'received',
  onUploaded?: (done: number, total: number) => void,
  issuedMode: IssuedImportMode = 'auto',
): Promise<StartedImportJob> {
  if (files.length > IMPORT_JOB_MAX_FILES) throw new RangeError('import_too_many_files')
  const chunks: File[][] = []
  let current: File[] = []
  let bytes = 0
  for (const f of files) {
    if (f.size > IMPORT_JOB_MAX_FILE_BYTES) throw new RangeError('import_file_too_large')
    if (current.length > 0 && (current.length >= CHUNK_FILES || bytes + f.size > CHUNK_BYTES)) {
      chunks.push(current)
      current = []
      bytes = 0
    }
    current.push(f)
    bytes += f.size
  }
  if (current.length > 0) chunks.push(current)

  let token = ''
  let done = 0
  for (const [i, chunk] of chunks.entries()) {
    const fd = new FormData()
    for (const f of chunk) fd.append('files[]', f, f.name)
    const params = new URLSearchParams({ kind, purchase_status: purchaseStatus, mode: issuedMode, file_count: String(chunk.length) })
    if (token) params.set('upload', token)
    const last = i === chunks.length - 1
    if (!last) params.set('stage', '1')
    const r = await api.post<StartedImportJob & { upload_token?: string }>(
      `/admin/import/start?${params.toString()}`, fd,
      { headers: { 'Content-Type': 'multipart/form-data' } },
    )
    done += chunk.length
    onUploaded?.(done, files.length)
    if (last) return r.data
    token = r.data.upload_token ?? ''
  }
  throw new Error('no_files')
}

export async function fetchImportJob(id: number): Promise<FileImportJob> {
  const r = await api.get<FileImportJob>(`/admin/imports/${id}`)
  return r.data
}

/** Report se stahuje jednou po doběhnutí — u tisíců dokladů má megabajty. */
export async function fetchImportJobReport(id: number): Promise<ImportReport> {
  const r = await api.get<ImportReport>(`/admin/imports/${id}/report`)
  return r.data
}

export async function cancelImportJob(id: number): Promise<void> {
  await api.post(`/admin/imports/${id}/cancel`, {})
}

/**
 * Upload import s explicit kind:
 *   - 'auto'     (default) — per-soubor detekce dle IČO buyer/supplier
 *   - 'issued'   — vynutí issued route (vydané faktury)
 *   - 'purchase' — vynutí purchase route (přijaté faktury)
 */
export async function uploadImport(files: File[], kind: ImportKind = 'auto'): Promise<ImportReport> {
  const fd = new FormData()
  for (const f of files) fd.append('files[]', f, f.name)
  const r = await api.post<ImportReport>(`/admin/import?kind=${kind}`, fd, {
    headers: { 'Content-Type': 'multipart/form-data' },
  })
  return r.data
}
