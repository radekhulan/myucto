import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import type { S74bPreview } from '@/api/reports'

// ── Mockovaný stav (hoisted, ať na něj mají mock-factory přístup) ─────────────
const m = vi.hoisted(() => ({
  s74bPreview: vi.fn(),
  s74bRecord: vi.fn(),
  s74bMarkExternal: vi.fn(),
  s74bUndoExternal: vi.fn(),
  canRead: true,
  canWrite: true,
}))

// API vrstva — jen §74b endpointy (preview = dry-run, record = evidence).
vi.mock('@/api/reports', () => ({
  reportsApi: {
    s74bPreview: m.s74bPreview,
    s74bRecord: m.s74bRecord,
    s74bMarkExternal: m.s74bMarkExternal,
    s74bUndoExternal: m.s74bUndoExternal,
  },
}))

// apiErrorMessage — jednoduchý průchod, ať se chybová větev nechytne na importu.
vi.mock('@/api/errors', () => ({
  apiErrorMessage: (e: unknown) => String((e as { message?: string })?.message ?? e),
}))

vi.mock('@/composables/useVatReportPeriod', async () => {
  const { ref } = await import('vue')
  return { useVatReportPeriod: () => {
    const ready = ref(false)
    return { year: ref(2026), month: ref(7), ready, settingsError: ref(null),
      initialize: async () => { ready.value = true; return true } }
  } }
})

// vue-router — RouterLink jako jednoduchý stub (proklik na detail dokladu).
vi.mock('vue-router', () => ({
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
}))

// useYearOptions dělá síťové volání codebooksApi.years() — nahradíme stabilním computed.
vi.mock('@/composables/useYearOptions', async () => {
  const { computed } = await import('vue')
  return { useYearOptions: () => computed(() => [2026, 2025]) }
})

// Modal jako prostý obal (bez teleportu), DialogActions se pak vykreslí na místě.
const mountOptions = { global: { stubs: { Modal: { template: '<section data-test="modal"><slot /></section>' } } } }

// i18n stub — `t` vrací klíč a za ním hodnoty parametrů (na překlady se nespoléháme), locale je čtené jen jako .value.
vi.mock('vue-i18n', () => ({
  useI18n: () => ({
    t: (key: string, params?: Record<string, unknown>) =>
      params ? `${key} ${Object.values(params).join(' ')}` : key,
    locale: { value: 'cs' },
  }),
}))

// Auth store — canRead/canWrite řízené z mock-stavu (m.canRead / m.canWrite).
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: () => m.canRead,
    canWrite: () => m.canWrite,
  }),
}))

// Import až PO mockách (Vitest hoistuje vi.mock, ale kvůli čitelnosti explicitně dole).
import Section74b from '@/pages/reports/Section74b.vue'

const baseRow = {
  vendor_dic: 'CZ11111111',
  total_with_vat: 12100,
  claimed_deduction_vat: 2100,
  unpaid_ratio: 1,
  aged: true,
  lapsed_in_period: true,
  catch_up: false,
  later_movement_period: null,
  selected_by_default: true,
  dphdp3_line_hint: null,
  kh_zdph_44: 'P',
  external_mark: null,
}

function makePreview(overrides: Partial<S74bPreview> = {}): S74bPreview {
  return {
    period: { year: 2026, month: 7, period_end: '2026-07-31' },
    rows: [
      {
        ...baseRow,
        purchase_invoice_id: 1,
        vendor_name: 'Dodavatel Alfa s.r.o.',
        vendor_invoice_number: 'FP-2026-001',
        tax_date: '2026-01-15',
        due_date: '2026-01-15',
        lapse_period: '2026-07',
        target_reduction: 2100,
        net_corrected: 0,
        delta: 2100,
        movement: 'reduction',
        state: 'corrected',
      },
      {
        ...baseRow,
        purchase_invoice_id: 2,
        vendor_name: 'Dodavatel Beta a.s.',
        vendor_dic: 'CZ22222222',
        vendor_invoice_number: 'FP-2026-002',
        tax_date: '2025-12-10',
        due_date: '2025-12-10',
        total_with_vat: 6050,
        claimed_deduction_vat: 1050,
        unpaid_ratio: 0,
        lapse_period: '2026-06',
        lapsed_in_period: false,
        target_reduction: 0,
        net_corrected: 1050,
        delta: -1050,
        movement: 'restoration',
        state: 'restored',
      },
      {
        ...baseRow,
        purchase_invoice_id: 3,
        vendor_name: 'Dodavatel Gama s.r.o.',
        vendor_dic: 'CZ33333333',
        vendor_invoice_number: 'FP-2026-003',
        tax_date: '2025-11-20',
        due_date: '2025-11-20',
        total_with_vat: 24200,
        claimed_deduction_vat: 4200,
        lapse_period: '2026-05',
        lapsed_in_period: false,
        catch_up: true,
        selected_by_default: false,
        target_reduction: 4200,
        net_corrected: 0,
        delta: 4200,
        movement: 'reduction',
        state: 'corrected',
      },
    ],
    totals: { reduction: 6300, restoration: 1050, net_delta: 5250 },
    ...overrides,
  }
}

// Normalizace whitespace — Intl (cs-CZ) používá NBSP/narrow-NBSP jako oddělovač tisíců,
// tak porovnáváme bez mezer, ať test nespadne na typu mezery.
const norm = (s: string) => s.replace(/\s+/g, '')
const fmtMoney = (v: number) =>
  new Intl.NumberFormat('cs-CZ', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(v)

function recordButtons(wrapper: ReturnType<typeof mount>) {
  return wrapper.findAll('button').filter((b) => b.text().includes('reports.s74b.action_record'))
}

describe('Section74b.vue', () => {
  beforeEach(() => {
    m.canRead = true
    m.canWrite = true
    m.s74bPreview.mockReset()
    m.s74bRecord.mockReset()
    m.s74bMarkExternal.mockReset()
    m.s74bUndoExternal.mockReset()
  })

  it('(a) po načtení vykreslí řádky z preview a souhrnné totals', async () => {
    m.s74bPreview.mockResolvedValue(makePreview())
    const wrapper = mount(Section74b)
    await flushPromises()

    // preview endpoint zavolán pro aktuální období
    expect(m.s74bPreview).toHaveBeenCalledTimes(1)

    // řádky odpovídají preview.rows
    const rows = wrapper.findAll('tbody tr')
    expect(rows).toHaveLength(3)
    expect(wrapper.text()).toContain('Dodavatel Alfa s.r.o.')
    expect(wrapper.text()).toContain('Dodavatel Beta a.s.')

    // souhrn (3 karty totals) je vykreslený a obsahuje částky
    const text = norm(wrapper.text())
    expect(text).toContain(norm('reports.s74b.totals.reduction'))
    expect(text).toContain(norm('reports.s74b.totals.restoration'))
    expect(text).toContain(norm('reports.s74b.totals.net_delta'))
    expect(text).toContain(norm(fmtMoney(2100)))
    expect(text).toContain(norm(fmtMoney(1050)))
  })

  it('(d) výchozí výběr: lhůta v období a obnovy zaškrtnuté, starší doklad ne a s vysvětlením', async () => {
    m.s74bPreview.mockResolvedValue(makePreview())
    const wrapper = mount(Section74b, mountOptions)
    await flushPromises()

    const checked = (id: number) =>
      (wrapper.find(`[data-test="s74b-row-${id}"] [data-test="s74b-row-check"]`).element as HTMLInputElement).checked
    expect(checked(1)).toBe(true)
    expect(checked(2)).toBe(true)
    expect(checked(3)).toBe(false)

    const notes = wrapper.findAll('[data-test="s74b-catch-up-note"]')
    expect(notes).toHaveLength(1)
    expect(wrapper.find('[data-test="s74b-row-3"]').text()).toContain('reports.s74b.catch_up_note')
    expect(wrapper.find('[data-test="s74b-row-3"]').text()).toContain('05/2026')
    expect(wrapper.find('[data-test="s74b-row-1"]').text()).toContain('07/2026')
  })

  it('doklad s korekcí v pozdějším období nejde vybrat a řekne proč', async () => {
    const preview = makePreview()
    preview.rows[0] = { ...preview.rows[0], movement: null, delta: 0, selected_by_default: false, later_movement_period: '2026-10' }
    m.s74bPreview.mockResolvedValue(preview)
    const wrapper = mount(Section74b, mountOptions)
    await flushPromises()

    const row = wrapper.find('[data-test="s74b-row-1"]')
    expect(row.find('[data-test="s74b-row-check"]').exists()).toBe(false)
    expect(row.find('[data-test="s74b-later-movement-note"]').text()).toBe('reports.s74b.later_movement_note 10/2026')
    expect(wrapper.findAll('[data-test="s74b-later-movement-note"]')).toHaveLength(1)
  })

  it('(e) souhrn ukazuje vybrané částky a mění se s výběrem', async () => {
    m.s74bPreview.mockResolvedValue(makePreview())
    const wrapper = mount(Section74b, mountOptions)
    await flushPromises()

    const reduction = () => norm(wrapper.find('[data-test="s74b-selected-reduction"]').text())
    const net = () => norm(wrapper.find('[data-test="s74b-selected-net"]').text())
    expect(reduction()).toBe(norm(fmtMoney(2100)))
    expect(net()).toBe(norm(fmtMoney(1050)))
    // celkem v náhledu se ukazuje vedle vybraného
    expect(norm(wrapper.find('[data-test="s74b-totals"]').text())).toContain(norm(fmtMoney(6300)))

    await wrapper.find('[data-test="s74b-row-3"] [data-test="s74b-row-check"]').trigger('change')
    expect(reduction()).toBe(norm(fmtMoney(6300)))
    expect(net()).toBe(norm(fmtMoney(5250)))

    await wrapper.find('[data-test="s74b-select-none"]').trigger('click')
    expect(reduction()).toBe(norm(fmtMoney(0)))
    expect(recordButtons(wrapper)[0].attributes('disabled')).toBeDefined()

    await wrapper.find('[data-test="s74b-select-all"]').trigger('click')
    expect(reduction()).toBe(norm(fmtMoney(6300)))
  })

  it('(f) zaevidování posílá jen vybrané doklady', async () => {
    m.s74bPreview.mockResolvedValue(makePreview())
    m.s74bRecord.mockResolvedValue({ ...makePreview(), recorded: 2, recorded_totals: { reduction: 2100, restoration: 1050, net_delta: 1050 } })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = mount(Section74b, mountOptions)
    await flushPromises()

    await recordButtons(wrapper)[0].trigger('click')
    await flushPromises()
    expect(m.s74bRecord).toHaveBeenCalledWith(2026, 7, [1, 2])
  })

  it('(g) Opraveno mimo MyÚčto: dialog s poznámkou, odešle jen vybraná snížení', async () => {
    m.s74bPreview.mockResolvedValue(makePreview())
    const after = makePreview()
    after.rows[2] = { ...after.rows[2], movement: null, delta: 0, net_corrected: 4200, catch_up: false, selected_by_default: false,
      external_mark: { id: 55, period: '2026-05', vat_amount: 4200, note: 'POHODA', created_at: '2026-12-11 10:00:00' } }
    m.s74bMarkExternal.mockResolvedValue({ ...after, marked: 1 })
    const wrapper = mount(Section74b, mountOptions)
    await flushPromises()

    // výchozí výběr + starší doklad; obnova (#2) se do označení neposílá
    await wrapper.find('[data-test="s74b-row-3"] [data-test="s74b-row-check"]').trigger('change')
    await wrapper.findAll('button').find((b) => b.text().includes('reports.s74b.external.action'))!.trigger('click')
    expect(wrapper.find('[data-test="s74b-external-dialog"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="s74b-external-dialog"]').text()).toContain('reports.s74b.external.skipped')

    await wrapper.find('[data-test="s74b-external-note"]').setValue('  POHODA  ')
    await wrapper.find('[data-action="confirm"]').trigger('click')
    await flushPromises()

    expect(m.s74bMarkExternal).toHaveBeenCalledWith(2026, 7, [1, 3], 'POHODA')
    expect(wrapper.find('[data-test="s74b-external-dialog"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="s74b-row-3"] [data-test="s74b-external-mark"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="s74b-row-3"] [data-test="s74b-row-check"]').exists()).toBe(false)
  })

  it('(h) vrácení označení mimo MyÚčto zavolá API a znovu načte náhled', async () => {
    const marked = makePreview()
    marked.rows[2] = { ...marked.rows[2], movement: null, delta: 0, net_corrected: 4200, catch_up: false, selected_by_default: false,
      external_mark: { id: 55, period: '2026-05', vat_amount: 4200, note: null, created_at: '2026-12-11 10:00:00' } }
    m.s74bPreview.mockResolvedValueOnce(marked).mockResolvedValueOnce(makePreview())
    m.s74bUndoExternal.mockResolvedValue({ deleted: 55, purchase_invoice_id: 3 })
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = mount(Section74b, mountOptions)
    await flushPromises()

    await wrapper.find('[data-test="s74b-external-undo"]').trigger('click')
    await flushPromises()
    expect(m.s74bUndoExternal).toHaveBeenCalledWith(55)
    expect(m.s74bPreview).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-test="s74b-external-mark"]').exists()).toBe(false)

    // bez práva zápisu se tlačítko Vrátit ani akce nezobrazí
    m.canWrite = false
    m.s74bPreview.mockResolvedValue(marked)
    const readOnly = mount(Section74b, mountOptions)
    await flushPromises()
    expect(readOnly.find('[data-test="s74b-external-undo"]').exists()).toBe(false)
    expect(readOnly.findAll('button').some((b) => b.text().includes('reports.s74b.external.action'))).toBe(false)
  })

  it('(a2) sloupec „Doklad" je RouterLink na detail přijaté faktury se správným id', async () => {
    m.s74bPreview.mockResolvedValue(makePreview())
    const wrapper = mount(Section74b)
    await flushPromises()

    const links = wrapper.findAllComponents({ name: 'RouterLink' })
    // Odkaz na první řádek (purchase_invoice_id = 1, vendor_invoice_number = 'FP-2026-001')
    const docLink = links.find((l) => l.text() === 'FP-2026-001')
    expect(docLink).toBeTruthy()
    expect(docLink!.props('to')).toEqual({
      name: 'purchase-invoice-detail',
      params: { id: 1 },
    })

    // Prázdné číslo dokladu → fallback na #{id}
    m.s74bPreview.mockResolvedValue(
      makePreview({
        rows: [{ ...makePreview().rows[0], purchase_invoice_id: 7, vendor_invoice_number: null }],
      }),
    )
    const wrapper2 = mount(Section74b)
    await flushPromises()
    const fallback = wrapper2
      .findAllComponents({ name: 'RouterLink' })
      .find((l) => l.text() === '#7')
    expect(fallback).toBeTruthy()
    expect(fallback!.props('to')).toEqual({
      name: 'purchase-invoice-detail',
      params: { id: 7 },
    })
  })

  it('(b) tlačítko „Zaevidovat vybrané" je vidět jen s canWrite(reports.finalize)', async () => {
    // s právem zápisu → tlačítko record viditelné
    m.canWrite = true
    m.s74bPreview.mockResolvedValue(makePreview())
    const withWrite = mount(Section74b)
    await flushPromises()
    expect(recordButtons(withWrite)).toHaveLength(1)

    // bez práva zápisu → tlačítko record skryté (zůstane jen preview)
    m.canWrite = false
    m.s74bPreview.mockResolvedValue(makePreview())
    const readOnly = mount(Section74b)
    await flushPromises()
    expect(recordButtons(readOnly)).toHaveLength(0)
  })

  it('(c) prázdný stav — žádné řádky → hláška no_data a nulová tabulka', async () => {
    m.s74bPreview.mockResolvedValue(
      makePreview({ rows: [], totals: { reduction: 0, restoration: 0, net_delta: 0 } }),
    )
    const wrapper = mount(Section74b)
    await flushPromises()

    expect(wrapper.findAll('tbody tr')).toHaveLength(0)
    expect(wrapper.text()).toContain('reports.s74b.no_data')
  })
})
