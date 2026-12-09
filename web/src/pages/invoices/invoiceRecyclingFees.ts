import { computed, ref, shallowReactive, toRaw, watch } from 'vue'
import { invoicesApi, type InvoiceItem, type RecyclingFeeTemplate, type RecyclingFeeTemplatesResponse } from '@/api/invoices'

/**
 * Řádky recyklačního příspěvku v editoru faktury (zákon č. 542/2020 Sb., § 73).
 *
 * Výběr skladové karty, která nese poplatek typu „recyklační příspěvek", vloží pod řádek
 * zboží řádek příspěvku: množství = množství zboží v základní jednotce karty, cena = sazba
 * karty v měně dokladu (přepočet dělá server, viz RecyclingFeeLines::templates). Změna
 * množství, jednotky nebo sazby DPH zboží se do řádku příspěvku propíše, dokud ho uživatel
 * sám nezměnil; smazání zboží smaže i jeho příspěvek. Ruční úprava i smazání řádku
 * příspěvku zůstávají. Editor posílá `recycling_fees_auto: false`, server řádky jen uloží.
 *
 * Firma bez typu poplatku označeného jako recyklační příspěvek nic nepozná: první odpověď
 * serveru vrátí `enabled: false` a další dotazy se už neposílají.
 */

export interface RecyclingFeeDocContext {
  currency_id: number | null
  exchange_rate: number | null
  issue_date: string | null
  tax_date: string | null
  language: string | null
  prices_include_vat: boolean
  reverse_charge: boolean
  vat_payer: boolean
}

export interface RecyclingFeeRowsOptions {
  items: () => InvoiceItem[]
  context: () => RecyclingFeeDocContext
  vatPercent: (vatRateId: number | null | undefined) => number
  /** Množství řádku zboží v základní jednotce karty (se znaménkem). */
  baseQuantity: (item: InvoiceItem) => number
  /** Smí editor řádky měnit (koncept)? Načtený vystavený doklad se nepřepočítává. */
  editable?: () => boolean
  fetchTemplates?: (body: Parameters<typeof invoicesApi.recyclingFeeTemplates>[0]) => Promise<RecyclingFeeTemplatesResponse>
  onWarnings?: (warnings: RecyclingFeeTemplatesResponse['warnings']) => void
}

interface AutoValues {
  quantity: number
  price: number
  vatRateId: number
  description: string
}

const round = (value: number, decimals: number): number => {
  const factor = 10 ** decimals
  return Math.round((value + Number.EPSILON * Math.sign(value)) * factor) / factor
}

export function isFeeRow(item: Pick<InvoiceItem, 'fee_type_id'> | null | undefined): boolean {
  return (item?.fee_type_id ?? 0) > 0
}

/** Zrcadlí RecyclingFeeLines::rowUnitPrice (ceny s DPH nesou brutto, RC bez DPH). */
export function feeUnitPrice(
  template: Pick<RecyclingFeeTemplate, 'unit_amount' | 'amount_includes_vat'>,
  vatPercent: number,
  ctx: Pick<RecyclingFeeDocContext, 'prices_include_vat' | 'reverse_charge' | 'vat_payer'>,
): number {
  const amount = Number(template.unit_amount) || 0
  const gross = ctx.prices_include_vat && ctx.vat_payer && !ctx.reverse_charge
  if (gross) return round(template.amount_includes_vat ? amount : amount * (100 + vatPercent) / 100, 4)
  return round(template.amount_includes_vat ? amount * 100 / (100 + vatPercent) : amount, 4)
}

export function useRecyclingFeeRows(opts: RecyclingFeeRowsOptions) {
  const fetchTemplates = opts.fetchTemplates ?? invoicesApi.recyclingFeeTemplates
  /** null = zatím nezjištěno, false = firma recyklační příspěvky nemá. */
  const enabled = ref<boolean | null>(null)
  // Klíče i hodnoty bez reaktivního obalu: pole položek vrací proxy, vložený řádek je surový.
  const parentMap = new WeakMap<InvoiceItem, InvoiceItem>()
  const parents = {
    get: (row: InvoiceItem): InvoiceItem | undefined => parentMap.get(toRaw(row)),
    set: (row: InvoiceItem, parent: InvoiceItem) => parentMap.set(toRaw(row), toRaw(parent)),
    has: (row: InvoiceItem): boolean => parentMap.has(toRaw(row)),
  }
  const autoMap = new WeakMap<InvoiceItem, AutoValues>()
  const auto = {
    get: (row: InvoiceItem): AutoValues | undefined => autoMap.get(toRaw(row)),
    set: (row: InvoiceItem, values: AutoValues) => autoMap.set(toRaw(row), values),
  }
  /** Zboží, jehož příspěvek uživatel smazal: nabídka doplnění ho vynechá. */
  const dismissedSet = new WeakSet<InvoiceItem>()
  const dismissed = {
    add: (row: InvoiceItem) => dismissedSet.add(toRaw(row)),
    delete: (row: InvoiceItem) => dismissedSet.delete(toRaw(row)),
    has: (row: InvoiceItem): boolean => dismissedSet.has(toRaw(row)),
  }
  const same = (a: InvoiceItem | undefined, b: InvoiceItem | undefined): boolean => a != null && b != null && toRaw(a) === toRaw(b)
  const indexIn = (items: InvoiceItem[], row: InvoiceItem): number => items.findIndex(it => same(it, row))
  /** Šablony podle karty pro aktuální kontext dokladu (měna, kurz, jazyk, datum). */
  const templates = shallowReactive(new Map<number, RecyclingFeeTemplate[]>())
  let templatesKey = ''
  let generation = 0

  const editable = () => opts.editable?.() ?? true

  function contextKey(): string {
    const c = opts.context()
    return [c.currency_id, c.exchange_rate, c.tax_date || c.issue_date, c.language].join('|')
  }

  function isGoodsRow(item: InvoiceItem): boolean {
    return item.stock_item_id != null && !isFeeRow(item) && item.item_kind !== 'text' && item.item_kind !== 'discount'
  }

  function parentOf(row: InvoiceItem): InvoiceItem | undefined {
    return parents.get(row)
  }

  function feeRowsOf(parent: InvoiceItem): InvoiceItem[] {
    return opts.items().filter(row => same(parents.get(row), parent))
  }

  /** Načte šablony pro karty, které v mezipaměti chybí (nebo všechny po změně kontextu). */
  async function ensureTemplates(stockItemIds: number[], force = false): Promise<boolean> {
    if (enabled.value === false) return false
    const key = contextKey()
    if (key !== templatesKey) {
      templates.clear()
      templatesKey = key
    }
    const ids = [...new Set(stockItemIds.filter(id => id > 0 && (force || !templates.has(id))))]
    if (ids.length === 0) return enabled.value === true
    const c = opts.context()
    const gen = ++generation
    let res: RecyclingFeeTemplatesResponse
    try {
      res = await fetchTemplates({
        stock_item_ids: ids,
        currency_id: c.currency_id,
        exchange_rate: c.exchange_rate,
        issue_date: c.issue_date,
        tax_date: c.tax_date,
        language: c.language,
      })
    } catch {
      return false
    }
    enabled.value = res.enabled
    if (!res.enabled) return false
    // Mezitím se změnil kontext dokladu: odpověď patří starému kurzu/jazyku.
    if (key !== contextKey() || (force && gen !== generation)) return false
    for (const id of ids) templates.set(id, res.templates[String(id)] ?? [])
    if (res.warnings.length > 0) opts.onWarnings?.(res.warnings)
    return true
  }

  function newRow(parent: InvoiceItem, template: RecyclingFeeTemplate): InvoiceItem {
    const c = opts.context()
    const vatRateId = parent.vat_rate_id || template.fee_vat_rate_id || parent.vat_rate_id
    const row: InvoiceItem = {
      description: template.description,
      quantity: round(opts.baseQuantity(parent), 3),
      unit: template.unit || parent.unit,
      unit_price_without_vat: feeUnitPrice(template, opts.vatPercent(vatRateId), c),
      vat_rate_id: vatRateId,
      order_index: 0,
      item_kind: 'standard',
      stock_item_id: null,
      warehouse_id: null,
      vat_classification_code: parent.vat_classification_code ?? null,
      accrual_from: parent.accrual_from ?? null,
      accrual_to: parent.accrual_to ?? null,
      oss_applicable: parent.oss_applicable ?? false,
      oss_consumer_country: parent.oss_consumer_country ?? null,
      oss_rate_type: parent.oss_rate_type ?? null,
      oss_supply_type: parent.oss_supply_type ?? null,
      oss_exchange_rate: parent.oss_exchange_rate ?? null,
      oss_exchange_rate_date: parent.oss_exchange_rate_date ?? null,
      fee_type_id: template.fee_type_id,
      fee_type_name: template.fee_type_name,
      fee_type_code: template.fee_type_code,
      fee_collective_category: template.collective_category,
      parent_item_id: parent.id ?? null,
    }
    applySnapshot(row, template)
    return row
  }

  function applySnapshot(row: InvoiceItem, template: RecyclingFeeTemplate) {
    row.fee_rate_basis = template.fee_rate_basis
    row.fee_weight_kg = template.fee_weight_kg
    row.fee_rate = template.fee_rate
    row.fee_rate_currency = template.fee_rate_currency
    row.fee_exchange_rate = template.fee_exchange_rate
  }

  function remember(row: InvoiceItem) {
    auto.set(row, {
      quantity: Number(row.quantity) || 0,
      price: Number(row.unit_price_without_vat) || 0,
      vatRateId: row.vat_rate_id,
      description: row.description,
    })
  }

  function renumber() {
    opts.items().forEach((it, i) => (it.order_index = i))
  }

  function insertAfter(parent: InvoiceItem, rows: InvoiceItem[]) {
    if (rows.length === 0) return
    const items = opts.items()
    let at = indexIn(items, parent)
    if (at < 0) return
    while (at + 1 < items.length && same(parents.get(items[at + 1]), parent)) at++
    for (const row of rows) {
      parents.set(row, parent)
      remember(row)
    }
    items.splice(at + 1, 0, ...rows)
    renumber()
  }

  function removeRows(rows: InvoiceItem[]) {
    if (rows.length === 0) return
    const items = opts.items()
    for (const row of rows) {
      const index = indexIn(items, row)
      if (index >= 0) items.splice(index, 1)
    }
    renumber()
  }

  /** Po výběru (nebo zrušení) karty na řádku: příspěvky staré karty pryč, nové pod zboží. */
  async function onGoodsSelected(parent: InvoiceItem): Promise<void> {
    if (!editable() || enabled.value === false) return
    removeRows(feeRowsOf(parent))
    dismissed.delete(parent)
    const stockItemId = parent.stock_item_id
    if (stockItemId == null) return
    if (!(await ensureTemplates([stockItemId]))) return
    // Karta se mezitím změnila nebo řádek zmizel.
    if (parent.stock_item_id !== stockItemId || indexIn(opts.items(), parent) < 0 || feeRowsOf(parent).length > 0) return
    insertAfter(parent, (templates.get(stockItemId) ?? []).map(t => newRow(parent, t)))
  }

  /** Uživatel maže řádek: zboží bere s sebou své příspěvky, smazaný příspěvek se už nenabízí. */
  function removeItemAt(index: number) {
    const items = opts.items()
    const row = items[index]
    if (!row) return
    const parent = parents.get(row)
    if (parent) dismissed.add(parent)
    const children = isFeeRow(row) ? [] : feeRowsOf(row)
    items.splice(index, 1)
    removeRows(children)
    renumber()
  }

  /** Propsání množství, jednotky a sazby DPH zboží do nezměněných řádků příspěvku. */
  function sync() {
    if (!editable()) return
    const items = opts.items()
    const orphans: InvoiceItem[] = []
    for (const row of items) {
      const parent = parents.get(row)
      if (!parent) continue
      if (indexIn(items, parent) < 0 || parent.stock_item_id == null) {
        orphans.push(row)
        continue
      }
      const last = auto.get(row)
      if (!last) continue
      const c = opts.context()
      // Každé pole se srovná jen, dokud má hodnotu, kterou mu editor dal naposledy sám.
      if ((Number(row.quantity) || 0) === last.quantity) {
        row.quantity = round(opts.baseQuantity(parent), 3)
        last.quantity = Number(row.quantity) || 0
      }
      if (row.vat_rate_id === last.vatRateId && parent.vat_rate_id && parent.vat_rate_id !== row.vat_rate_id) {
        row.vat_rate_id = parent.vat_rate_id
        last.vatRateId = row.vat_rate_id
        const template = templates.get(parent.stock_item_id)?.find(t => t.fee_type_id === row.fee_type_id)
        if (template && (Number(row.unit_price_without_vat) || 0) === last.price) {
          row.unit_price_without_vat = feeUnitPrice(template, opts.vatPercent(row.vat_rate_id), c)
          last.price = Number(row.unit_price_without_vat) || 0
        }
      }
    }
    removeRows(orphans)
  }

  /**
   * Nový kurz, měna, jazyk nebo režim cen: šablony znovu ze serveru, nezměněné řádky
   * dostanou novou cenu, snímek sazby a popis.
   */
  async function refresh(): Promise<void> {
    if (!editable() || enabled.value !== true) return
    const rows = opts.items().filter(row => parents.has(row))
    const ids = rows.map(row => parents.get(row)!.stock_item_id).filter((id): id is number => id != null)
    if (ids.length === 0) return
    if (!(await ensureTemplates(ids, true))) return
    const c = opts.context()
    for (const row of rows) {
      const parent = parents.get(row)
      const template = parent?.stock_item_id != null
        ? templates.get(parent.stock_item_id)?.find(t => t.fee_type_id === row.fee_type_id)
        : undefined
      const last = auto.get(row)
      if (!template || !last) continue
      if ((Number(row.unit_price_without_vat) || 0) === last.price) {
        row.unit_price_without_vat = feeUnitPrice(template, opts.vatPercent(row.vat_rate_id), c)
        last.price = Number(row.unit_price_without_vat) || 0
        applySnapshot(row, template)
      }
      if (row.description === last.description) {
        row.description = template.description
        last.description = row.description
      }
    }
  }

  /** Po načtení dokladu: vazby podle parent_item_id, u konceptu šablony pro nabídku doplnění. */
  async function hydrate(): Promise<void> {
    const items = opts.items()
    const byId = new Map(items.filter(it => it.id != null).map(it => [it.id!, it]))
    for (const row of items) {
      if (!isFeeRow(row)) continue
      const parent = row.parent_item_id != null ? byId.get(row.parent_item_id) : undefined
      if (parent && parent !== row && !isFeeRow(parent)) {
        parents.set(row, parent)
        remember(row)
      }
    }
    if (!editable()) return
    const ids = items.filter(isGoodsRow).map(it => it.stock_item_id!)
    if (ids.length > 0) await ensureTemplates(ids)
  }

  /** Zboží s recyklační kartou, kterému řádek příspěvku chybí (koncept ze šablony, importu…). */
  const missing = computed<Array<{ parent: InvoiceItem; templates: RecyclingFeeTemplate[] }>>(() => {
    if (enabled.value !== true || !editable()) return []
    const out: Array<{ parent: InvoiceItem; templates: RecyclingFeeTemplate[] }> = []
    const items = opts.items()
    for (const parent of items) {
      if (!isGoodsRow(parent) || dismissed.has(parent)) continue
      const present = new Set(items.filter(row => same(parents.get(row), parent)).map(row => row.fee_type_id))
      const lacking = (templates.get(parent.stock_item_id!) ?? []).filter(t => !present.has(t.fee_type_id))
      if (lacking.length > 0) out.push({ parent, templates: lacking })
    }
    return out
  })

  function addMissing() {
    for (const { parent, templates: lacking } of missing.value) {
      insertAfter(parent, lacking.map(t => newRow(parent, t)))
    }
  }

  /** Pole řádku pro uložení; vazbu nese index zboží v odesílaném poli položek. */
  function payloadFields(row: InvoiceItem, items: InvoiceItem[]): Partial<InvoiceItem> & { parent_index?: number | null } {
    if (!isFeeRow(row)) return {}
    const parent = parents.get(row)
    const index = parent ? indexIn(items, parent) : -1
    return {
      fee_type_id: row.fee_type_id,
      parent_index: index >= 0 ? index : null,
      fee_rate_basis: row.fee_rate_basis ?? null,
      fee_weight_kg: row.fee_weight_kg ?? null,
      fee_rate: row.fee_rate ?? null,
      fee_rate_currency: row.fee_rate_currency ?? null,
      fee_exchange_rate: row.fee_exchange_rate ?? null,
    }
  }

  watch(
    () => opts.items().map(it => `${it.stock_item_id ?? ''}:${it.quantity}:${it.unit}:${it.vat_rate_id}`).join('|'),
    () => { if (enabled.value === true) sync() },
  )

  return { enabled, parentOf, feeRowsOf, onGoodsSelected, removeItemAt, sync, refresh, hydrate, missing, addMissing, payloadFields }
}
