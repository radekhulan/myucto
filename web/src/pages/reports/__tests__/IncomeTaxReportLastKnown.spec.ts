import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount, flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { h, KeepAlive, reactive, ref } from 'vue'

// Předvyplněná poslední známá daň a ztráta se ukládá, jen když ji uživatel změnil.
const m = vi.hoisted(() => ({
  route: { query: {} as Record<string, unknown> },
  canWrite: true,
  taxpayer: 'po',
  get: vi.fn(),
  finalize: vi.fn(),
  reopen: vi.fn(),
  prefinalizeCheck: vi.fn(),
  saveInputs: vi.fn(),
  saveProfile: vi.fn(),
  revealFamily: vi.fn(),
  createAdvanceOverride: vi.fn(),
  confirmAllAdvances: vi.fn(),
  confirmAdvance: vi.fn(),
  matchAdvances: vi.fn(),
  generateAdvancesForPeriod: vi.fn(),
  deleteAdvanceOverrideEntry: vi.fn(),
  updateAdvanceAmount: vi.fn(),
  advances: vi.fn(),
  success: vi.fn(),
  warning: vi.fn(),
}))

vi.mock('@/api/taxReturn', () => ({
  taxReturnApi: {
    get: m.get,
    finalize: m.finalize,
    reopen: m.reopen,
    prefinalizeCheck: m.prefinalizeCheck,
    saveInputs: m.saveInputs,
    createAdvanceOverride: m.createAdvanceOverride,
    confirmAllAdvances: m.confirmAllAdvances,
    confirmAdvance: m.confirmAdvance,
    matchAdvances: m.matchAdvances,
    generateAdvancesForPeriod: m.generateAdvancesForPeriod,
    deleteAdvanceOverrideEntry: m.deleteAdvanceOverrideEntry,
    updateAdvanceAmount: m.updateAdvanceAmount,
    reportPdfUrl: () => '/api/tax-return/fo/2025/pdf',
    xmlUrl: () => '/api/tax-return/fo/2025/xml',
    previewXmlUrl: () => '/api/tax-return/fo/2025/xml/preview',
    advanceOverrides: vi.fn().mockResolvedValue({ overrides: [], schedules: [] }),
    advances: m.advances,
    insurance: vi.fn().mockResolvedValue(null),
  },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listPeriods: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/tax', () => ({ taxApi: { saveProfile: m.saveProfile, revealFamily: m.revealFamily } }))
vi.mock('@/api/taxEvidence', () => ({ taxEvidenceApi: { closing: vi.fn().mockResolvedValue(null) } }))
vi.mock('@/api/errors', () => ({
  apiErrorMessage: (e: unknown) => String((e as { message?: string })?.message ?? e),
  apiErrorCode: (e: unknown) => String((e as { code?: string })?.code ?? ''),
  accountingPeriodRoute: (fiscalYear?: number) => ({ name: 'accounting-periods', query: { fiscal_year: String(fiscalYear) } }),
}))
vi.mock('@/utils/downloadFile', () => ({ downloadApiFile: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: vi.fn(), info: vi.fn(), warning: m.warning }) }))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { taxpayer_type: m.taxpayer } }),
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canRead: () => true, canWrite: () => m.canWrite }),
}))
vi.mock('vue-router', () => ({
  useRoute: () => m.route,
  useRouter: () => ({ replace: vi.fn(), push: vi.fn() }),
  RouterLink: { name: 'RouterLink', props: ['to'], template: '<a><slot /></a>' },
}))
vi.mock('@/composables/useYearOptions', async () => {
  const { computed } = await import('vue')
  return { useYearOptions: (_source: string, year: { value: number }) => computed(() => [year.value]) }
})
vi.mock('vue-i18n', async (importOriginal) => {
  const actual = await importOriginal<typeof import('vue-i18n')>()
  return {
    ...actual,
    useI18n: () => ({
      t: (key: string) => key,
      tm: () => [],
      rt: (v: unknown) => String(v),
      te: () => false,
      locale: { value: 'cs' },
    }),
  }
})

import IncomeTaxReport from '@/pages/reports/IncomeTaxReport.vue'

function makeState(inputs: Record<string, unknown> = {}, tax = 10000, loss = 0) {
  return {
    return: {
      year: 2025, type: 'po', variant: 'dodatecne', variant_seq: 1, status: 'draft', row_version: 1, inputs,
      last_submission_id: null, final_snapshot_id: null, finalized_at: null, finalized_by: null, updated_at: null,
    },
    form_code: 'dppdp9', variant: 'dodatecne', variant_seq: 1, available_variants: [],
    last_known_tax_suggested: tax, last_known_loss_suggested: loss,
    computed: { lines: [], tax: 0, advances_paid: 0, balance_due: 0, projection: null, summary: {}, warnings: [] },
    podklady: { accounting_mode: 'double_entry' },
    warnings: [], tax_losses: { losses: [], available_total: 0, suggested: 0, carry_years: 5 },
    prefinalize_check: null, snapshot: null, constants_year: 2025,
  }
}

let wrapper: VueWrapper | null = null
beforeEach(() => { m.advances.mockReset().mockResolvedValue({ schedules: [] }) })
type Page = { inputs: Record<string, unknown>; save: () => Promise<boolean>; finalize: () => Promise<void>; reopen: () => Promise<void>; refreshPrefinalize: () => Promise<void>; error: string; dirty: boolean; activeTab: string; selectVariant: (v: string) => void }

async function mountPage(state: ReturnType<typeof makeState>) {
  m.get.mockResolvedValue(state)
  wrapper = mount(IncomeTaxReport, { attachTo: document.body })
  await flushPromises()
  const page = wrapper.vm as unknown as Page
  page.selectVariant('dodatecne')
  await flushPromises()
  return page
}

// Změna částky je upozornění, ne chyba: uložení proběhlo.
async function expectNotice(shown = true) {
  await flushPromises()
  const notice = wrapper!.find('[data-test="last-known-changed"]')
  expect(notice.exists()).toBe(shown)
  // Box leží pod předfinalizační kontrolou, bez plovoucí hlášky by zastavené uzamčení vypadalo jako nefunkční tlačítko.
  expect(m.warning.mock.calls).toEqual(shown ? [['taxReturn.last_known_changed']] : [])
  m.warning.mockClear()
  if (!shown) return
  expect(notice.text()).toBe('taxReturn.last_known_changed')
  expect(notice.classes()).toContain('bg-warning-50')
  expect((wrapper!.vm as unknown as Page).error).toBe('')
  expect(wrapper!.findAll('.bg-danger-50').some(box => box.text().includes('taxReturn.last_known_changed'))).toBe(false)
}

describe('IncomeTaxReport.vue: poslední známá daň a ztráta', () => {
  beforeEach(() => {
    m.route = reactive({ query: {} })
    m.taxpayer = 'po'
    m.get.mockReset()
    m.warning.mockReset()
    m.finalize.mockReset().mockImplementation(async () => makeState({}, 10000, 0))
    m.prefinalizeCheck.mockReset().mockResolvedValue(null)
    m.saveInputs.mockReset().mockResolvedValue(makeState({}, 12000, 500))
  })
  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    document.body.innerHTML = ''
  })

  it('nezměněné předvyplnění neuloží a po uložení ukáže nový návrh', async () => {
    const page = await mountPage(makeState())
    expect(page.inputs).toMatchObject({ last_known_tax: 10000, last_known_loss: 0 })
    await page.save()
    await flushPromises()
    expect(m.saveInputs.mock.calls[0][2]).toMatchObject({ last_known_tax: null, last_known_loss: null })
    expect(page.inputs).toMatchObject({ last_known_tax: 12000, last_known_loss: 500 })
    await expectNotice()
  })

  it('u dodatečného DPFO předvyplní i ztrátu a neuloží ji, dokud ji uživatel nezmění', async () => {
    const fo = makeState({}, -5000, 700)
    fo.return.type = 'fo'
    m.route = reactive({ query: {} })
    m.taxpayer = 'fo'
    m.saveInputs.mockResolvedValue(fo)
    m.saveProfile.mockResolvedValue({})
    const page = await mountPage(fo)
    expect(page.inputs).toMatchObject({ last_known_tax: -5000, last_known_loss: 700 })
    const loss = wrapper!.get('[data-testid="last-known-loss"]')
    await page.save()
    expect(m.saveInputs.mock.calls[0]![2]).toMatchObject({ last_known_tax: null, last_known_loss: null })
    await loss.setValue('-1')
    m.saveInputs.mockClear()
    expect(await page.save()).toBe(false)
    expect(wrapper!.get('[data-testid="amount-error"]').text()).toBe('taxReturn.amount_error.negative_loss')
    await loss.setValue('900')
    await page.save()
    expect(m.saveInputs.mock.calls[0]![2]).toMatchObject({ last_known_tax: null, last_known_loss: 900 })
  })

  it('částku potvrzenou zápisem do pole uloží, i když se shoduje s návrhem', async () => {
    const page = await mountPage(makeState())
    page.activeTab = 'upravy'
    await flushPromises()
    await wrapper!.get('[data-testid="last-known-tax"]').setValue('10000')
    await page.save()
    expect(m.saveInputs.mock.calls[0][2]).toMatchObject({ last_known_tax: 10000, last_known_loss: null })
    page.inputs.last_known_tax = null
    await wrapper!.get('[data-testid="last-known-loss"]').setValue('500')
    await page.save()
    expect(m.saveInputs.mock.calls[1][2]).toMatchObject({ last_known_loss: 500 })
  })

  it('částku, která se mezitím změnila, nejdřív ukáže a uzamkne až na další pokus', async () => {
    const page = await mountPage(makeState())
    page.dirty = false // Uložit se musí i bez rozepsaných změn, jinak by se nová částka nenačetla.
    await page.finalize()
    expect(m.finalize).not.toHaveBeenCalled()
    await expectNotice()
    expect(page.inputs).toMatchObject({ last_known_tax: 12000, last_known_loss: 500 })
    await page.finalize()
    expect(m.finalize).toHaveBeenCalledTimes(1)
    await expectNotice(false)
  })

  it('novou částku ukáže před uzamčením i po uložení rozepsaných změn', async () => {
    const page = await mountPage(makeState())
    page.inputs.amend_reason = 'Oprava'
    await page.finalize()
    expect(m.saveInputs).toHaveBeenCalledTimes(1)
    expect(m.finalize).not.toHaveBeenCalled()
    expect(page.inputs.last_known_tax).toBe(12000)
  })

  it('po návratu na stránku načte nový návrh, rozepsané změny ale nechá', async () => {
    const page = await mountPage(makeState())
    m.get.mockResolvedValue(makeState({}, 12000, 500))
    await page.refreshPrefinalize()
    expect(page.inputs.last_known_tax).toBe(12000)
    await expectNotice()
    await page.save()
    await expectNotice(false)

    // Při jiné hlášce zůstane i původní částka, změnu ohlásí až uložení před finalizací.
    page.error = 'jiná chyba'
    m.get.mockResolvedValue(makeState({}, 13000, 500))
    await page.refreshPrefinalize()
    expect(page.inputs.last_known_tax).toBe(12000)
    expect(page.error).toBe('jiná chyba')
    m.saveInputs.mockResolvedValue(makeState({}, 13000, 500))
    await page.finalize()
    expect(m.finalize).not.toHaveBeenCalled()
    await expectNotice()
    expect(page.inputs.last_known_tax).toBe(13000)
    page.error = ''

    // Výpadek načtení nic nezmění.
    m.get.mockRejectedValueOnce(new Error('výpadek'))
    await page.refreshPrefinalize()
    expect(page.inputs.last_known_tax).toBe(13000)
    expect(page.error).toBe('')

    page.inputs.last_known_tax = 7000
    m.get.mockResolvedValue(makeState({}, 15000, 500))
    await page.refreshPrefinalize()
    expect(page.inputs.last_known_tax).toBe(7000)
  })

  it('po vrácení přiznání upozorní na jiný základ a přepnutí na řádné upozornění zruší', async () => {
    const page = await mountPage(makeState())
    m.reopen.mockResolvedValue(makeState({}, 12000, 500))
    await page.reopen()
    await expectNotice()
    expect(page.inputs.last_known_tax).toBe(12000)

    page.selectVariant('radne')
    await expectNotice(false)
  })

  it('vrácení přiznání bez známého základu změnu nehlásí', async () => {
    const page = await mountPage(makeState({}, 0, 0))
    m.reopen.mockResolvedValue({ ...makeState(), last_known_tax_suggested: null, last_known_loss_suggested: null })
    await page.reopen()
    expect(page.inputs.last_known_tax).toBeNull()
    await expectNotice(false)
  })

  it('odložená stránka změnu ohlásí až po návratu', async () => {
    m.get.mockResolvedValue(makeState())
    const visible = ref(true)
    wrapper = mount({ render: () => h(KeepAlive, null, () => visible.value ? h(IncomeTaxReport) : null) }, { attachTo: document.body })
    await flushPromises()
    ;(wrapper.findComponent(IncomeTaxReport).vm as unknown as Page).selectVariant('dodatecne')
    await flushPromises()
    visible.value = false
    await flushPromises()

    m.get.mockResolvedValue(makeState({}, 12000, 500))
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    expect(m.warning).not.toHaveBeenCalled()

    visible.value = true
    await flushPromises()
    expect(m.warning.mock.calls).toEqual([['taxReturn.last_known_changed']])
  })

  it('změněnou i dřív uloženou částku pošle beze změny', async () => {
    const page = await mountPage(makeState({ last_known_tax: 10000 }))
    page.inputs.last_known_loss = 300
    await page.save()
    expect(m.saveInputs.mock.calls[0][2]).toMatchObject({ last_known_tax: 10000, last_known_loss: 300 })
  })
})

describe('IncomeTaxReport.vue: částka rozhodnutí FÚ o zálohách', () => {
  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
  })

  it('zápornou, příliš vysokou a nečitelnou částku označí a rozhodnutí neodešle, nulu ano', async () => {
    m.createAdvanceOverride.mockReset().mockResolvedValue({ overrides: [], schedules: [] })
    const page = await mountPage(makeState()) as unknown as { openNewOverride: () => void; saveOverrideEntry: () => Promise<void> }
    page.openNewOverride()
    await flushPromises()
    const input = wrapper!.get('[data-testid=override-amount]')
    for (const [value, badInput, error] of [['-1', false, 'taxReturn.amount_error.negative_amount'],
      ['1000000000000', false, 'taxReturn.amount_error.too_large_advance'], ['', false, 'taxReturn.amount_error.required_advance'], ['', true, 'taxReturn.item_error.not_number']] as const) {
      Object.defineProperty(input.element, 'validity', { configurable: true, value: { badInput } })
      await input.setValue(value)
      expect(wrapper!.findAll('[data-testid=amount-error]').map(e => e.text())).toEqual([error])
      await page.saveOverrideEntry()
      expect(m.createAdvanceOverride).not.toHaveBeenCalled()
    }
    Object.defineProperty(input.element, 'validity', { configurable: true, value: { badInput: false } })
    await input.setValue('0')
    expect(wrapper!.find('[data-testid=amount-error]').exists()).toBe(false)
    await page.saveOverrideEntry()
    expect(m.createAdvanceOverride.mock.calls[0]![2]).toMatchObject({ amount: 0 })
  })

  it('nové rozhodnutí nabídne účinnost od začátku účetního období, ne od 1. ledna', async () => {
    const state = makeState() as { podklady?: Record<string, unknown> }
    const page = await mountPage({ ...state, podklady: { ...state.podklady, period: { starts_on: '2026-07-01', ends_on: '2027-06-30' } } } as unknown as ReturnType<typeof makeState>) as unknown as { openNewOverride: () => void; overrideForm: { effective_from: string } }
    page.openNewOverride()
    expect(page.overrideForm.effective_from).toBe('2026-07-01')
  })

  it('nečitelné datum zabrání uložení i finalizaci a důvod je u pole', async () => {
    m.saveInputs.mockReset().mockResolvedValue(makeState())
    m.finalize.mockReset()
    const period = () => ({ starts_on: '2025-01-01', ends_on: '2025-12-31', entitlement: 5, used_before: 0, applied: 5 })
    const page = await mountPage(makeState({ filing_deadline: '2026-07-01', d_zjist: '2026-05-01', rnd_periods: [period(), period()] }))
    const errors = () => wrapper!.findAll('[data-testid=date-error]').map(e => e.text())
    const dates = () => wrapper!.findAll<HTMLInputElement>('[data-testid=dppo-deductions] input[type=text]')
    const refused = async (field: Pick<DOMWrapper<HTMLInputElement>, 'element' | 'setValue'>) => {
      // Uložení s kurzorem v poli: rozepsaný text ještě chybu nehlásí, odmítnuté uložení ano.
      field.element.focus()
      await field.setValue('31. 2. 2026')
      expect(errors()).toEqual([])
      expect(await page.save()).toBe(false)
      await page.finalize()
      expect(m.saveInputs).not.toHaveBeenCalled()
      expect(m.finalize).not.toHaveBeenCalled()
      expect(errors()).toEqual(['common.date_input.invalid'])
    }
    for (const id of ['filing-deadline', 'd-zjist']) {
      const field = wrapper!.get<HTMLInputElement>(`[data-testid=${id}]`)
      const original = field.element.value
      await refused(field)
      await field.setValue(original)
      expect(errors()).toEqual([])
    }
    const deductions = wrapper!.get<HTMLDetailsElement>('[data-testid=dppo-deductions]')
    const kept = dates()[2]!.element.value
    deductions.element.open = true
    await refused(dates()[0]!)
    deductions.element.open = false
    expect(await page.save()).toBe(false)
    expect(deductions.element.open).toBe(true)
    // Smazaný řádek uložení dál neblokuje a jeho text nepřejde na sousední řádek se stejným datem.
    await deductions.findAll('button').find(b => b.text() === 'taxReturn.tableF.remove')!.trigger('click')
    expect(errors()).toEqual([])
    expect(dates()[0]!.element.value).toBe(kept)
    expect(await page.save()).toBe(true)
    expect(m.saveInputs.mock.calls[0]![2]).toMatchObject({ filing_deadline: '2026-07-01', d_zjist: '2026-05-01' })
    expect(m.saveInputs.mock.calls[0]![2].rnd_periods).toHaveLength(1)
  })

  it('obnova dodatečného přiznání po přepnutí záložky nečitelné datum nezahodí', async () => {
    const state = () => makeState({ rnd_periods: [{ starts_on: '2025-01-01', ends_on: '2025-12-31', entitlement: 5, used_before: 0, applied: 5 }] })
    m.route = reactive({ query: { tab: 'upravy' } })
    m.prefinalizeCheck.mockReset().mockResolvedValue({ checks: [], blockers: 0, warnings: 0 })
    m.saveInputs.mockReset()
    const page = await mountPage(state())
    m.get.mockImplementation(async () => state())
    const field = () => wrapper!.get<HTMLInputElement>('[data-testid=dppo-deductions] input[type=text]')
    await field().setValue('31. 2. 2025')
    m.prefinalizeCheck.mockClear()
    m.route.query = { tab: 'nahled' }
    await flushPromises()
    expect(m.prefinalizeCheck).toHaveBeenCalled()
    expect(field().element.value).toBe('31. 2. 2025')
    expect(await page.save()).toBe(false)
    expect(m.saveInputs).not.toHaveBeenCalled()
  })

  it('potvrzení záloh nezahodí rozepsané změny a předvyplněnou částku převezme, zadanou ručně ne', async () => {
    m.confirmAllAdvances.mockReset().mockResolvedValue({ schedules: [], confirmed: 1, return_prefilled: true })
    for (const [typed, expected] of [[undefined, 900], [123, 123]] as const) {
      m.saveInputs.mockReset().mockResolvedValue(makeState())
      const page = await mountPage(makeState({ filing_deadline: '2026-07-01', donation_items: [{ text: 'Dar', amount: 5 }] })) as Page & { confirmAllAdvances: () => Promise<void> }
      const deadline = wrapper!.get<HTMLInputElement>('[data-testid=filing-deadline]')
      await deadline.setValue('31. 2. 2026')
      ;(page.inputs.donation_items as { amount: number }[])[0]!.amount = 70
      if (typed !== undefined) page.inputs.tax_paid_advances = typed
      const fresh = makeState({ filing_deadline: '2026-07-01', donation_items: [{ text: 'Dar', amount: 5 }], tax_paid_advances: 900, tax_paid_advances_auto: 900 })
      fresh.return.row_version = 2
      m.get.mockResolvedValue(fresh)
      await page.confirmAllAdvances()
      await flushPromises()
      expect(deadline.element.isConnected).toBe(true)
      expect(deadline.element.value).toBe('31. 2. 2026')
      expect(await page.save()).toBe(false)
      expect(m.saveInputs).not.toHaveBeenCalled()
      await deadline.setValue('2. 7. 2026')
      await page.save()
      expect(m.saveInputs.mock.calls[0]!.slice(2, 4)).toMatchObject([
        { filing_deadline: '2026-07-02', tax_paid_advances: expected, last_known_tax: null, donation_items: [{ text: 'Dar', amount: 70 }] }, 2])
      wrapper!.unmount()
    }
  })

  it.each(['confirmAllAdvances', 'confirmAdvance', 'matchAdvances', 'reloadAdvances', 'generateAdvancesForPeriod', 'saveOverrideEntry', 'deleteOverrideEntry'] as const)('%s bez předvyplnění převezme novou verzi a rozepsané změny nechá', async (action) => {
    const call = ({ saveOverrideEntry: 'createAdvanceOverride', deleteOverrideEntry: 'deleteAdvanceOverrideEntry', reloadAdvances: 'advances' } as Record<string, string>)[action] ?? action
    ;(m as unknown as Record<string, ReturnType<typeof vi.fn>>)[call]!.mockReset().mockResolvedValue({ overrides: [], schedules: [], tax: 1, social: 0, health: 0, confirmed: 1, matched: 0, suggested: 0, totals: {}, details: [], applied: [], skipped_existing: [], conflict: false, return_prefilled: false })
    m.saveInputs.mockReset().mockResolvedValue(makeState())
    const page = await mountPage(makeState({ notes: 'původní', tax_paid_advances: 900 })) as Page & Record<typeof action, (a: { id: number }) => Promise<void>>
    const fresh = makeState({ notes: 'původní', tax_paid_advances: 900, tax_paid_advances_auto: 900 })
    fresh.return.row_version = 2
    m.get.mockResolvedValue(fresh)
    page.inputs.notes = 'rozepsané'
    page.error = 'platná chyba'
    await page[action]({ id: 1 })
    expect(page.error).toBe('platná chyba')
    await page.save()
    expect(m.saveInputs.mock.calls[0]!.slice(2, 4)).toMatchObject([{ notes: 'rozepsané', tax_paid_advances: 900, tax_paid_advances_auto: 900 }, 2])
  })

  it('ruční zálohy uložené mezitím jinde se nepřepíší', async () => {
    m.confirmAllAdvances.mockReset().mockResolvedValue({ schedules: [], confirmed: 1, return_prefilled: true })
    m.saveInputs.mockReset().mockResolvedValue(makeState())
    const page = await mountPage(makeState()) as Page & { confirmAllAdvances: () => Promise<void> }
    page.inputs.tax_paid_advances = 123
    const fresh = makeState({ tax_paid_advances: 500 })
    fresh.return.row_version = 2
    m.get.mockResolvedValue(fresh)
    await page.confirmAllAdvances()
    await page.save()
    expect(m.saveInputs.mock.calls[0]!.slice(2, 4)).toMatchObject([{ tax_paid_advances: 123 }, 1])
  })

  it('obnova během načítání jiného přiznání do něj rozepsané změny nepřenese', async () => {
    let finish: (value: unknown) => void = () => {}
    m.confirmAllAdvances.mockReset().mockImplementation(() => new Promise((resolve) => { finish = resolve }))
    const page = await mountPage(makeState({ notes: 'původní' })) as Page & { confirmAllAdvances: () => Promise<void>; selectDodatecne: (seq: number) => Promise<void> }
    page.inputs.notes = 'rozepsané'
    const action = page.confirmAllAdvances()
    let release: (value: unknown) => void = () => {}
    const other = makeState({ notes: 'jiné' }, 20000)
    m.get.mockReset().mockImplementationOnce(() => new Promise((resolve) => { release = resolve })).mockResolvedValue(other)
    m.warning.mockClear()
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    const switched = page.selectDodatecne(2)
    await vi.waitFor(() => expect(m.get).toHaveBeenCalled())
    finish({ schedules: [], confirmed: 1, return_prefilled: true })
    await action
    release(other)
    await switched
    expect(page.inputs.notes).toBe('jiné')
    expect(m.warning).not.toHaveBeenCalled()
  })

  it('odebraný řádek s nečitelnou částkou nenechá přiznání rozepsané', async () => {
    const page = await mountPage(makeState({ donation_items: [] })) as Page & { addItem: (l: string) => void; removeItem: (l: string, i: number) => void; hasUnsavedEdits: () => boolean; trackReadable: (item: object, e: unknown) => void }
    page.addItem('donation_items')
    await flushPromises()
    page.trackReadable((page.inputs.donation_items as object[])[0]!, { target: { validity: { badInput: true } } })
    expect(page.hasUnsavedEdits()).toBe(true)
    page.removeItem('donation_items', 0)
    await flushPromises()
    expect(page.hasUnsavedEdits()).toBe(false)
  })

  it('nečitelná výše předpisu se po obnovení tabulky neuloží jako nula', async () => {
    m.updateAdvanceAmount.mockReset().mockResolvedValue({ schedules: [] })
    m.advances.mockImplementation(async () => ({ schedules: [{ id: 7, advance_kind: 'tax', amount: 100, due_date: '2026-06-15', status: 'planned', paid_amount: 0 }] }))
    const page = await mountPage(makeState()) as unknown as Record<'reloadAdvances', () => Promise<void>> & { startEditAmount: (a: object) => void; saveEditAmount: (a: object) => Promise<void> }
    await page.reloadAdvances()
    page.startEditAmount({ id: 7, amount: 100 })
    await flushPromises()
    const input = wrapper!.get('[data-testid=edit-amount]')
    Object.defineProperty(input.element, 'validity', { configurable: true, value: { badInput: true } })
    await input.setValue('')
    await page.reloadAdvances()
    await flushPromises()
    await page.saveEditAmount({ id: 7 })
    expect(m.updateAdvanceAmount).not.toHaveBeenCalled()
  })

  it('rozhodnutí s nečitelným koncem přežije potvrzení záloh a při přepnutí přiznání se zavře', async () => {
    m.createAdvanceOverride.mockReset().mockResolvedValue({ overrides: [], schedules: [] })
    m.confirmAllAdvances.mockReset().mockResolvedValue({ schedules: [], confirmed: 1, return_prefilled: true })
    const page = await mountPage(makeState()) as unknown as Page & { openNewOverride: () => void; saveOverrideEntry: () => Promise<void>; confirmAllAdvances: () => Promise<void>; selectDodatecne: (seq: number) => Promise<void> }
    page.openNewOverride()
    await flushPromises()
    const to = wrapper!.get<HTMLInputElement>('[data-testid=override-to]')
    await to.setValue('31. 2. 2026')
    await page.confirmAllAdvances()
    await flushPromises()
    expect(to.element.isConnected).toBe(true)
    expect(to.element.value).toBe('31. 2. 2026')
    await page.saveOverrideEntry()
    expect(m.createAdvanceOverride).not.toHaveBeenCalled()
    m.warning.mockClear()
    await page.selectDodatecne(2)
    await flushPromises()
    expect(m.warning).toHaveBeenCalledWith('taxReturn.override_closed')
    expect(wrapper!.find('[data-testid=override-form]').exists()).toBe(false)
  })

  it('nečitelný konec účinnosti rozhodnutí se neuloží jako otevřený a nová úprava ho nepřevezme', async () => {
    m.createAdvanceOverride.mockReset().mockResolvedValue({ overrides: [], schedules: [] })
    const page = await mountPage(makeState()) as unknown as { openNewOverride: () => void; saveOverrideEntry: () => Promise<void> }
    page.openNewOverride()
    await flushPromises()
    const to = () => wrapper!.get<HTMLInputElement>('[data-testid=override-to]')
    await to().setValue('31. 2. 2026')
    await to().trigger('focusout')
    expect(wrapper!.get('[data-testid=override-form]').findAll('[data-testid=date-error]')).toHaveLength(1)
    await page.saveOverrideEntry()
    expect(m.createAdvanceOverride).not.toHaveBeenCalled()
    page.openNewOverride()
    await flushPromises()
    expect(to().element.value).toBe('')
    await page.saveOverrideEntry()
    expect(m.createAdvanceOverride.mock.calls[0]![2]).toMatchObject({ effective_to: null })
  })

  it.each(['filing-deadline', 'override-to'])('nečitelné datum v záložce, která byla skrytá, zůstane i s důvodem: %s', async (testId) => {
    m.createAdvanceOverride.mockReset().mockResolvedValue({ overrides: [], schedules: [] })
    const callbacks: { callback: ResizeObserverCallback; element: Element }[] = []
    vi.stubGlobal('ResizeObserver', class {
      constructor(private callback: ResizeObserverCallback) {}
      observe(element: Element) { callbacks.push({ callback: this.callback, element }) }
      unobserve() {}
      disconnect() {}
    })
    try {
      const page = await mountPage(makeState({ filing_deadline: '2026-07-01' })) as Page & { openNewOverride: () => void; saveOverrideEntry: () => Promise<void> }
      page.openNewOverride()
      await flushPromises()
      const refused = async () => {
        if (testId === 'filing-deadline') return !await page.save()
        await page.saveOverrideEntry()
        return !m.createAdvanceOverride.mock.calls.length
      }
      const field = wrapper!.get<HTMLInputElement>(`[data-testid=${testId}]`)
      const resize = async (width: number) => {
        for (const { callback, element } of callbacks.filter(c => c.element.contains(field.element))) {
          callback([{ target: element, contentRect: { width, height: width } } as unknown as ResizeObserverEntry], {} as ResizeObserver)
        }
        await flushPromises()
      }
      await field.setValue('31. 2. 2026')
      await resize(0)
      expect(field.element.value).not.toBe('31. 2. 2026')
      // Prohlížeč může opuštění pole ohlásit až po skrytí.
      await field.trigger('focusout')
      expect(await refused()).toBe(true)
      await resize(100)
      expect(field.element.value).toBe('31. 2. 2026')
      expect(wrapper!.findAll('[data-testid=date-error]')).toHaveLength(1)
      expect(await refused()).toBe(true)
    } finally { vi.unstubAllGlobals() }
  })

  it('nečitelné datum účinnosti drží formulář rozhodnutí neplatný, prázdný konec ne', async () => {
    const page = await mountPage(makeState()) as unknown as { openNewOverride: () => void }
    page.openNewOverride()
    await flushPromises()
    const form = wrapper!.get('[data-testid=override-form]')
    const valid = () => (form.element as HTMLFormElement).checkValidity()
    const [from, to] = form.findAll('input[type=text]')
    expect(valid()).toBe(true)
    await to!.setValue('31. 2. 2026')
    expect(valid()).toBe(false)
    await to!.setValue('')
    expect(valid()).toBe(true)
    await from!.setValue('')
    expect(valid()).toBe(false)
  })

  it('zápornou a nečitelnou výši předpisu označí a neodešle, prázdná je nula', async () => {
    m.updateAdvanceAmount.mockReset().mockResolvedValue({ schedules: [] })
    m.advances.mockResolvedValue({ schedules: [{ id: 7, advance_kind: 'tax', amount: 100, due_date: '2026-06-15', status: 'planned', paid_amount: 0 }] })
    const page = await mountPage(makeState()) as unknown as { loadAdvances: () => Promise<void>; startEditAmount: (a: object) => void; saveEditAmount: (a: object) => Promise<void> }
    await page.loadAdvances()
    page.startEditAmount({ id: 7, amount: 100 })
    await flushPromises()
    const input = wrapper!.get('[data-testid=edit-amount]')
    for (const [value, badInput, error] of [['-1', false, 'taxReturn.amount_error.negative_amount'], ['', true, 'taxReturn.item_error.not_number']] as const) {
      Object.defineProperty(input.element, 'validity', { configurable: true, value: { badInput } })
      await input.setValue(value)
      expect(wrapper!.findAll('[data-testid=amount-error]').map(e => e.text())).toEqual([error])
      await page.saveEditAmount({ id: 7 })
      expect(m.updateAdvanceAmount).not.toHaveBeenCalled()
    }
    Object.defineProperty(input.element, 'validity', { configurable: true, value: { badInput: false } })
    await input.setValue('5')
    await input.setValue('')
    await page.saveEditAmount({ id: 7 })
    expect(m.updateAdvanceAmount.mock.calls[0]![3]).toBe(0)
  })
})
