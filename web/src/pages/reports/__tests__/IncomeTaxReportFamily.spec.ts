import { describe, it, expect, beforeEach, afterEach, vi, afterAll } from 'vitest'
import { mount, flushPromises, type VueWrapper } from '@vue/test-utils'
import { reactive } from 'vue'

// H28 — rodná čísla dětí a manžela/manželky: formulář dostane jen masku, nové číslo
// jde zadat dál, prázdné pole uložené číslo ponechá, odebrání je výslovné a plnou
// hodnotu ukáže jen auditované odhalení pro uživatele s právem zápisu do daní.
const m = vi.hoisted(() => ({
  route: { query: {} as Record<string, unknown> },
  canWrite: true,
  get: vi.fn(),
  saveInputs: vi.fn(),
  closing: vi.fn(),
  saveClosing: vi.fn(),
  finalizeClosing: vi.fn(),
  reopenClosing: vi.fn(),
  finalize: vi.fn(),
  saveProfile: vi.fn(),
  revealFamily: vi.fn(),
  success: vi.fn(),
}))

vi.mock('@/api/taxReturn', () => ({
  taxReturnApi: {
    get: m.get,
    saveInputs: m.saveInputs,
    finalize: m.finalize,
    reportPdfUrl: () => '/api/tax-return/fo/2025/pdf',
    xmlUrl: () => '/api/tax-return/fo/2025/xml',
    previewXmlUrl: () => '/api/tax-return/fo/2025/xml/preview',
    advanceOverrides: vi.fn().mockResolvedValue({ overrides: [], schedules: [] }),
    advances: vi.fn().mockResolvedValue({ schedules: [] }),
    insurance: vi.fn().mockResolvedValue(null),
  },
}))
vi.mock('@/api/accounting', () => ({ accountingApi: { listPeriods: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/tax', () => ({ taxApi: { saveProfile: m.saveProfile, revealFamily: m.revealFamily } }))
vi.mock('@/api/taxEvidence', () => ({ taxEvidenceApi: { closing: m.closing, saveClosing: m.saveClosing, reopenClosing: m.reopenClosing, finalizeClosing: m.finalizeClosing } }))
vi.mock('@/api/errors', () => ({
  apiErrorMessage: (e: unknown) => String((e as { message?: string })?.message ?? e),
  apiErrorCode: (e: unknown) => String((e as { code?: string })?.code ?? ''),
  accountingPeriodRoute: (fiscalYear?: number) => ({ name: 'accounting-periods', query: { fiscal_year: String(fiscalYear) } }),
}))
vi.mock('@/utils/downloadFile', () => ({ downloadApiFile: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: m.success, error: vi.fn(), info: vi.fn() }) }))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { taxpayer_type: 'fo' } }),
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

const months = Array.from({ length: 12 }, (_, i) => ({ month: i + 1, order: 1, ztpp: false, claimed: true }))

function makeState() {
  return {
    return: {
      year: 2025, type: 'fo', variant: 'radne', variant_seq: 1, status: 'draft', row_version: 1, inputs: {},
      last_submission_id: null, final_snapshot_id: null, finalized_at: null, finalized_by: null, updated_at: null,
    },
    form_code: 'dpfdp7',
    variant: 'radne',
    variant_seq: 1,
    available_variants: [],
    last_known_tax_suggested: null,
    computed: { lines: [], tax: 0, advances_paid: 0, balance_due: 0, projection: null, summary: {}, warnings: [] },
    podklady: {
      accounting_mode: 'double_entry',
      profile: {
        activities: [],
        osvc_months: [],
        children: [
          { id: 11, first_name: 'Anna', last_name: 'Rodinná', birth_number: null, birth_number_masked: '••••••••03',
            has_birth_number: true, birth_date: null, shared_household_proved: true, other_parent_not_claimed_proved: true, months },
          { id: 12, first_name: 'Cyril', last_name: 'Rodinný', birth_number: null, birth_number_masked: null,
            has_birth_number: false, birth_date: '2019-05-01', shared_household_proved: true, other_parent_not_claimed_proved: true, months },
        ],
        spouse_claim: { id: 5, first_name: 'Eva', last_name: 'Rodinná', birth_number: null, birth_number_masked: '••••••••36',
          has_birth_number: true, birth_date: null, eligible_months: 12, ztpp: false, own_income: 0,
          income_proved: true, shared_household_proved: true, child_under_three_proved: true },
      },
    },
    warnings: [],
    tax_losses: { losses: [], available_total: 0, suggested: 0, carry_years: 5 },
    prefinalize_check: null,
    snapshot: null,
    constants_year: 2025,
  }
}

let wrapper: VueWrapper | null = null

async function mountPage() {
  m.get.mockResolvedValue(makeState())
  wrapper = mount(IncomeTaxReport, { attachTo: document.body })
  await flushPromises()
  return wrapper
}

beforeEach(() => { vi.setSystemTime(new Date('2026-10-15T12:00:00+02:00')) })
afterAll(() => { vi.useRealTimers() })

describe('IncomeTaxReport.vue: rodná čísla rodiny', () => {
  beforeEach(() => {
    m.route = reactive({ query: {} })
    m.canWrite = true
    m.get.mockReset()
    m.saveInputs.mockReset().mockImplementation(async () => makeState())
    m.saveProfile.mockReset().mockImplementation(async (payload: unknown) => payload)
    m.revealFamily.mockReset().mockResolvedValue({
      year: 2025, children: [{ id: 11, birth_number: '1504110003' }], spouse: { id: 5, birth_number: '8555101236' },
    })
  })
  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    document.body.innerHTML = ''
  })

  it('ukáže jen masku a pole pro nové číslo nechá prázdné', async () => {
    const page = await mountPage()
    const inputs = page.findAll('[data-test="tax-child-birth-number"]')
    expect(inputs).toHaveLength(2)
    expect((inputs[0].element as HTMLInputElement).value).toBe('')
    expect(inputs[0].attributes('placeholder')).toBe('••••••••03')
    expect(inputs[1].attributes('placeholder')).toBe('taxReturn.birth_number')
    expect(page.get('[data-test="tax-spouse-birth-number"]').attributes('placeholder')).toBe('••••••••36')
    expect(page.findAll('[data-test="tax-child-birth-number-status"]')).toHaveLength(1)
    expect(page.html()).not.toContain('1504110003')
  })

  it('uložení pošle id a prázdné číslo (ponechat), nové číslo i výslovné odebrání', async () => {
    const page = await mountPage()
    const inputs = page.findAll('[data-test="tax-child-birth-number"]')
    await inputs[1].setValue('190501/0001')
    await page.get('[data-test="tax-spouse-birth-number-clear"]').trigger('click')
    await (page.vm as unknown as { save: () => Promise<void> }).save()
    await flushPromises()

    expect(m.saveProfile).toHaveBeenCalledTimes(1)
    const payload = m.saveProfile.mock.calls[0][0]
    expect(payload.year).toBe(2025)
    expect(payload.children[0]).toMatchObject({ id: 11, birth_number: null })
    expect(payload.children[0].birth_number_clear).toBeFalsy()
    expect(payload.children[1]).toMatchObject({ id: 12, birth_number: '190501/0001' })
    expect(payload.spouse_claim).toMatchObject({ id: 5, birth_number_clear: true, birth_number: '' })
    expect(m.success).toHaveBeenCalledWith('tax.saved_for_year')
  })

  it('odmítnutou hodnotu profilu ukáže u pole, dokud ji uživatel neopraví', async () => {
    const page = await mountPage()
    const vm = page.vm as unknown as { save: () => Promise<boolean>; profile: Record<string, any>; activeTab: string }
    vm.profile.mortgage_months = 13
    await flushPromises()
    m.saveProfile.mockRejectedValueOnce({ message: 'Daňový profil se neuložil', response: { status: 422, data: { error: { code: 'validation_failed',
      fields: { mortgage_months: ['Měsíce 0 až 12'], 'children.1.birth_number': ['Chybí rodné číslo'] } } } } })
    expect(await vm.save()).toBe(false)
    await flushPromises()
    expect(m.saveInputs).not.toHaveBeenCalled()
    expect(page.findAll('[data-testid="amount-error"]').map(e => e.text())).toEqual(['Měsíce 0 až 12'])
    expect(page.findAll('[data-testid="profile-error"]').map(e => e.text())).toEqual(['Chybí rodné číslo'])
    vm.profile.mortgage_months = 12
    vm.profile.children[1].birth_number = '190501/0001'
    await flushPromises()
    expect(page.find('[data-testid="amount-error"]').exists()).toBe(false)
    expect(page.find('[data-testid="profile-error"]').exists()).toBe(false)
    expect(await vm.save()).toBe(true)
  })

  it('nečitelné číslo profilu se neuloží jako nula, odebraná činnost uložení neblokuje', async () => {
    const page = await mountPage()
    const vm = page.vm as unknown as { save: () => Promise<boolean>; profile: Record<string, any>; addActivity: () => void }
    vm.addActivity()
    await flushPromises()
    const input = page.findAll<HTMLInputElement>('input[type=number]').find(i => i.element.closest('label')?.textContent?.includes('taxReturn.activity_income'))!
    Object.defineProperty(input.element, 'validity', { configurable: true, value: { badInput: true } })
    await input.setValue('')
    expect(page.findAll('[data-testid="amount-error"]').map(e => e.text())).toEqual(['taxReturn.profile_not_number'])
    expect(await vm.save()).toBe(false)
    expect(m.saveProfile).not.toHaveBeenCalled()
    vm.profile.activities.splice(0, 1)
    await flushPromises()
    expect(await vm.save()).toBe(true)
  })

  it('nečitelné datum narození nejde uložit s předchozím datem, smazané dítě uložení neblokuje', async () => {
    const page = await mountPage()
    const save = (page.vm as unknown as { save: () => Promise<boolean> }).save
    const field = () => page.findAll('[data-testid="child-birth-date"]')
    await field()[1]!.setValue('31. 2. 2019')
    await field()[1]!.trigger('focusout')
    expect(page.findAll('[data-testid="date-error"]')).toHaveLength(1)
    expect(await save()).toBe(false)
    expect(m.saveProfile).not.toHaveBeenCalled()
    expect(m.saveInputs).not.toHaveBeenCalled()
    await field()[1]!.setValue('2. 5. 2019')
    await field()[0]!.setValue('31. 2. 2015')
    expect(await save()).toBe(false)
    await field()[0]!.element.closest('.grid')!.querySelector<HTMLButtonElement>('button.border-danger-500')!.click()
    await flushPromises()
    expect(await save()).toBe(true)
    expect(m.saveProfile.mock.calls[0]![0].children).toMatchObject([{ id: 12, birth_date: '2019-05-02' }])
  })

  it('smazání dítěte s nečitelným datem uvolní uložení, i když má další dítě stejné datum', async () => {
    const page = await mountPage()
    const field = () => page.findAll<HTMLInputElement>('[data-testid="child-birth-date"]')
    await field()[0]!.setValue('1. 5. 2019')
    const kept = field()[1]!.element.value
    await field()[0]!.setValue('31. 2. 2019')
    field()[0]!.element.closest('.grid')!.querySelector<HTMLButtonElement>('button.border-danger-500')!.click()
    await flushPromises()
    expect(field().map(f => f.element.value)).toEqual([kept])
    expect(await (page.vm as unknown as { save: () => Promise<boolean> }).save()).toBe(true)
  })

  it('nečitelné datum úpravy uzávěrky zastaví jen uzávěrku, smazaný řádek ji uvolní', async () => {
    const state = makeState()
    state.podklady.accounting_mode = 'tax_evidence'
    const row = () => ({ adjustment_on: '2025-12-31', kind: 'setoff', direction: 'neutral', amount: 0, description: '' })
    const closing = () => ({ year: 2025, status: 'draft', row_version: 1, source_hash: '', checklist: {}, opening_balances: {}, closing_balances: {}, unsupported_cases: [], adjustments: [row(), row()] })
    m.closing.mockReset().mockImplementation(async () => closing())
    m.saveClosing.mockReset().mockImplementation(async () => closing())
    m.finalizeClosing.mockReset().mockImplementation(async () => closing())
    m.get.mockResolvedValue(state)
    wrapper = mount(IncomeTaxReport, { attachTo: document.body })
    await flushPromises()
    const page = wrapper.vm as unknown as { save: () => Promise<boolean>; saveClosing: () => Promise<void>; finalizeClosing: () => Promise<void> }
    const dates = () => wrapper!.findAll<HTMLInputElement>('[data-testid="adjustment-date"]')
    const kept = dates()[1]!.element.value
    await dates()[0]!.setValue('31. 2. 2025')
    await page.saveClosing()
    await page.finalizeClosing()
    expect(m.saveClosing).not.toHaveBeenCalled()
    expect(m.finalizeClosing).not.toHaveBeenCalled()
    expect(wrapper.findAll('[data-testid="date-error"]')).toHaveLength(1)
    expect(wrapper.text()).toContain('taxReturn.closing_not_saved')
    expect(await page.save()).toBe(true)
    dates()[0]!.element.closest('.grid')!.querySelector<HTMLButtonElement>('button.border-danger-500')!.click()
    await flushPromises()
    expect(wrapper.find('[data-testid="date-error"]').exists()).toBe(false)
    expect(dates().map(d => d.element.value)).toEqual([kept])
    // Opačný směr: nečitelné datum narození nezastaví uzávěrku.
    await wrapper.findAll('[data-testid="child-birth-date"]')[1]!.setValue('31. 2. 2019')
    await page.saveClosing()
    expect(m.saveClosing).toHaveBeenCalledTimes(1)
    expect(m.saveClosing.mock.calls[0]![1].adjustments).toHaveLength(1)
  })

  describe('uzávěrka při rozepsaném přiznání', () => {
    type Page = { inputs: Record<string, unknown>; profile: { ztpp_months?: number }; error: string; state: ReturnType<typeof makeState>
      save: () => Promise<boolean>; finalize: () => Promise<void>; saveClosing: () => Promise<void>; finalizeClosing: () => Promise<void> }
    const server = (version: number, inputs: Record<string, unknown> = {}) => {
      const state = makeState()
      state.podklady.accounting_mode = 'tax_evidence'
      return { ...state, return: { ...state.return, row_version: version, inputs }, constants_year: 2020 + version }
    }
    const closing = (version: number) => ({ year: 2025, status: 'draft', row_version: version, source_hash: '', checklist: {}, opening_balances: {}, closing_balances: {}, unsupported_cases: [], adjustments: [] })
    async function open() {
      m.finalize.mockReset()
      m.closing.mockReset().mockImplementation(async () => closing(1))
      m.saveClosing.mockReset().mockImplementation(async () => closing(2))
      m.finalizeClosing.mockReset().mockImplementation(async () => closing(2))
      m.get.mockResolvedValue(server(1, { notes: 'původní', health_paid_advances: 10 }))
      wrapper = mount(IncomeTaxReport, { attachTo: document.body })
      await flushPromises()
      return wrapper.vm as unknown as Page
    }

    it.each(['saveClosing', 'finalizeClosing'] as const)('%s nechá rozepsané změny i nečitelné datum a převezme nové údaje ze serveru', async (action) => {
      const page = await open()
      const birth = wrapper!.findAll<HTMLInputElement>('[data-testid="child-birth-date"]')[1]!
      page.inputs.notes = 'rozepsané'
      page.profile.ztpp_months = 3
      await birth.setValue('31. 2. 2019')
      await birth.trigger('focusout')
      const fresh = server(2, { notes: 'původní', health_paid_advances: 700, health_paid_advances_auto: 700 })
      Object.assign(fresh.podklady.profile, { use_actual_expenses: true })
      m.get.mockResolvedValue(fresh)
      m.closing.mockImplementation(async () => closing(2))
      await page[action]()
      await flushPromises()

      expect(m[action]).toHaveBeenCalledTimes(1)
      expect(birth.element.isConnected).toBe(true)
      expect(birth.element.value).toBe('31. 2. 2019')
      expect(wrapper!.findAll('[data-testid="date-error"]')).toHaveLength(1)
      expect(await page.save()).toBe(false)
      await page.finalize()
      expect(m.saveProfile).not.toHaveBeenCalled()
      expect(m.finalize).not.toHaveBeenCalled()
      expect(page.state.constants_year).toBe(2022)

      await birth.setValue('2. 5. 2019')
      expect(await page.save()).toBe(true)
      expect(m.saveProfile.mock.calls[0]![0]).toMatchObject({ ztpp_months: 3, use_actual_expenses: true, children: [{ id: 11 }, { id: 12, birth_date: '2019-05-02' }] })
      expect(m.saveInputs.mock.calls[0]!.slice(2, 4)).toMatchObject([{ notes: 'rozepsané', health_paid_advances: 700, health_paid_advances_auto: 700 }, 2])
    })

    type ClosingPage = Page & { closing: { row_version: number; status: string; opening_balances: Record<string, number> } }
    it('dokončení uzávěrky rozepsané úpravy nejdřív uloží a dokončí uloženou verzi', async () => {
      const page = await open() as ClosingPage
      m.saveClosing.mockImplementation(async (_year, data) => ({ ...data, row_version: 2 }))
      page.closing.opening_balances.cash = 500
      await page.finalizeClosing()
      expect(m.saveClosing).toHaveBeenCalledTimes(1)
      expect(m.saveClosing.mock.calls[0]).toMatchObject([2025, { opening_balances: { cash: 500 } }, 1])
      expect(m.finalizeClosing.mock.calls).toEqual([[2025, 2]])
      expect(m.saveClosing.mock.invocationCallOrder[0]!).toBeLessThan(m.finalizeClosing.mock.invocationCallOrder[0]!)
    })

    it('přiznání se neuzamkne, dokud má uzávěrka neuložené změny, a obnovení stránky se zeptá', async () => {
      const page = await open() as ClosingPage
      const leave = () => { const event = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(event); return event.defaultPrevented }
      m.finalize.mockClear()
      expect(leave()).toBe(false)
      page.closing.opening_balances.cash = 500
      expect(leave()).toBe(true)
      await page.finalize()
      expect(m.finalize).not.toHaveBeenCalled()
      expect(page.error).toBe('taxReturn.closing_unsaved')
    })

    it('nečitelná částka uzávěrky se neuloží jako nula, ani po uložení přiznání', async () => {
      const page = await open() as ClosingPage
      const bank = wrapper!.get<HTMLInputElement>('[data-testid="closing-closing-bank"]')
      const bad = vi.spyOn(bank.element, 'validity', 'get').mockReturnValue({ badInput: true } as ValidityState)
      await bank.trigger('input')
      expect(wrapper!.text()).toContain('taxReturn.profile_not_number')
      expect(await page.save()).toBe(true)
      await page.saveClosing()
      await page.finalizeClosing()
      expect(m.saveClosing).not.toHaveBeenCalled()
      expect(m.finalizeClosing).not.toHaveBeenCalled()
      expect(page.error).toBe('taxReturn.closing_not_saved')

      bad.mockReturnValue({ badInput: false } as ValidityState)
      await bank.setValue('500')
      await page.saveClosing()
      expect(m.saveClosing.mock.calls[0]![1].closing_balances).toEqual({ bank: 500 })
    })

    it('text přiznání odmítnutý serverem označí u pole', async () => {
      const page = await open()
      m.saveInputs.mockRejectedValueOnce({ response: { data: { error: { message: 'neuložilo', fields: { notes: ['Text je delší.'] } } } } })
      page.inputs.notes = 'dlouhý'
      expect(await page.save()).toBe(false)
      expect(wrapper!.get('[data-testid="input-error"]').text()).toBe('Text je delší.')
      page.inputs.notes = 'kratší'
      await flushPromises()
      expect(wrapper!.find('[data-testid="input-error"]').exists()).toBe(false)
    })

    it('odmítnuté pole uzávěrky označí, dokud ho uživatel neopraví', async () => {
      const page = await open() as ClosingPage & { addClosingAdjustment: () => void }
      page.addClosingAdjustment()
      m.saveClosing.mockRejectedValue({ response: { data: { error: { message: 'neuložila', fields: {
        'opening_balances.cash': ['Zadejte kladně.'], 'adjustments.0.adjustment_on': ['Mimo rok.'] } } } } })
      page.closing.opening_balances.cash = -5
      await page.saveClosing()
      await flushPromises()
      expect(wrapper!.get('[data-testid="closing-opening-cash"]').element.parentElement!.textContent).toContain('Zadejte kladně.')
      expect(wrapper!.get('[data-testid="closing-error"]').text()).toBe('Mimo rok.')
      page.closing.opening_balances.cash = 5
      await flushPromises()
      expect(wrapper!.text()).not.toContain('Zadejte kladně.')
    })

    it('když se uzávěrka neuloží, nedokončí se a rozepsané úpravy zůstanou', async () => {
      const page = await open() as ClosingPage
      m.saveClosing.mockRejectedValue(new Error('změněna jinde'))
      page.closing.opening_balances.cash = 500
      await page.finalizeClosing()
      expect(m.finalizeClosing).not.toHaveBeenCalled()
      expect(page.error).toBe('změněna jinde')
      expect(page.closing.opening_balances.cash).toBe(500)
    })

    it('když se uložená uzávěrka nedokončí, důvod zůstane vidět a úpravy jsou uložené', async () => {
      const page = await open() as ClosingPage
      m.saveClosing.mockImplementation(async (_year, data) => ({ ...data, row_version: 2 }))
      m.finalizeClosing.mockRejectedValue(new Error('chybí kontroly'))
      m.closing.mockImplementation(async () => ({ ...closing(2), opening_balances: { cash: 500 } }))
      page.closing.opening_balances.cash = 500
      await page.finalizeClosing()
      expect(page.error).toBe('chybí kontroly')
      expect(page.closing).toMatchObject({ row_version: 2, opening_balances: { cash: 500 } })
    })

    it('stejné pole změněné jinde nepřepíše, server dostane původní verzi', async () => {
      const page = await open()
      page.inputs.notes = 'rozepsané'
      m.get.mockImplementation(async () => server(2, { notes: 'odjinud' }))
      await page.saveClosing()
      // Ani opakovaná akce nesmí střet zapomenout.
      await page.saveClosing()
      await page.save()
      expect(m.saveInputs.mock.calls[0]!.slice(2, 4)).toMatchObject([{ notes: 'rozepsané' }, 1])
    })

    it('uložení rozběhnuté během obnovy se nezahodí a obnova se zopakuje', async () => {
      const page = await open()
      page.inputs.notes = 'rozepsané'
      let release: (value: unknown) => void = () => {}
      m.get.mockReset().mockImplementationOnce(() => new Promise((resolve) => { release = resolve }))
        .mockResolvedValue(server(3, { notes: 'rozepsané', health_paid_advances: 700 }))
      m.saveInputs.mockImplementation(async () => server(2, { notes: 'rozepsané' }))
      const action = page.saveClosing()
      await flushPromises()
      expect(await page.save()).toBe(true)
      release(server(1, { notes: 'původní' }))
      await action
      expect(m.get).toHaveBeenCalledTimes(2)
      expect(page.state.return.row_version).toBe(3)
      expect(page.inputs).toMatchObject({ notes: 'rozepsané', health_paid_advances: 700 })
    })

    it('doplněné měsíce OSVČ jdou po tiché obnově dál uložit', async () => {
      const page = await open() as Page & { reloadAfterAction: (quiet: boolean) => Promise<void> }
      const count = m.get.mock.calls.length
      await page.reloadAfterAction(true)
      expect(m.get).toHaveBeenCalledTimes(count + 1)
      expect(await page.save()).toBe(true)
      expect(m.saveProfile.mock.calls[0]![0].osvc_months).toHaveLength(12)
    })

    it('profil uložený během obnovy starší odpověď nevrátí, ani když uložení vstupů selže', async () => {
      const page = await open() as Page & { reopenClosing: () => Promise<void> }
      m.reopenClosing.mockReset().mockImplementation(async () => closing(2))
      page.inputs.notes = 'rozepsané'
      page.profile.ztpp_months = 3
      page.error = 'zaneprázdněno'
      await flushPromises()
      const saved = server(1, { notes: 'původní' })
      Object.assign(saved.podklady.profile, { ztpp_months: 3 })
      let release: (value: unknown) => void = () => {}
      m.get.mockReset().mockImplementationOnce(() => new Promise((resolve) => { release = resolve })).mockResolvedValue(saved)
      m.saveProfile.mockResolvedValue(saved.podklady.profile)
      m.saveInputs.mockRejectedValue(new Error('zaneprázdněno'))
      const action = page.reopenClosing()
      await flushPromises()
      expect(await page.save()).toBe(false)
      release(server(1, { notes: 'původní' }))
      await action
      expect(m.get).toHaveBeenCalledTimes(2)
      expect(page.profile.ztpp_months).toBe(3)
      expect(page.inputs.notes).toBe('rozepsané')
      expect(page.error).toBe('zaneprázdněno')
    })

    it('obnova nesmaže hlášku uložení, které běželo už na jejím začátku', async () => {
      const page = await open() as Page & { reopenClosing: () => Promise<void> }
      m.reopenClosing.mockReset().mockImplementation(async () => closing(2))
      page.inputs.notes = 'rozepsané'
      let fail: (reason: unknown) => void = () => {}
      m.saveInputs.mockImplementation(() => new Promise((_, reject) => { fail = reject }))
      const saving = page.save()
      await flushPromises()
      const action = page.reopenClosing()
      await flushPromises()
      fail(new Error('zaneprázdněno'))
      expect(await saving).toBe(false)
      await action
      expect(page.error).toBe('zaneprázdněno')
      expect(page.inputs.notes).toBe('rozepsané')
    })

    it('otevření uzávěrky zruší hlášku předchozí akce a úpravu uzávěrky rozepsanou během obnovy nechá', async () => {
      const page = await open() as Page & { reopenClosing: () => Promise<void>; closing: { opening_balances: Record<string, number> } }
      m.reopenClosing.mockReset().mockImplementation(async () => closing(2))
      page.inputs.notes = 'rozepsané'
      page.error = 'předchozí chyba'
      let release: (value: unknown) => void = () => {}
      m.closing.mockImplementation(() => new Promise((resolve) => { release = resolve }))
      const action = page.reopenClosing()
      await flushPromises()
      page.closing.opening_balances.cash = 500
      release(closing(2))
      await action
      expect(page.error).toBe('')
      expect(page.closing.opening_balances.cash).toBe(500)
      expect(page.inputs.notes).toBe('rozepsané')
    })

    it('neúspěšná obnova rozepsané změny nechá a chybu ukáže', async () => {
      const page = await open()
      page.inputs.notes = 'rozepsané'
      m.get.mockRejectedValue(new Error('výpadek'))
      await page.saveClosing()
      expect(page.error).toBe('výpadek')
      expect(page.inputs.notes).toBe('rozepsané')
      expect(wrapper!.find('[data-testid="child-birth-date"]').exists()).toBe(true)
    })

    it('bez rozepsaných změn se přiznání načte celé', async () => {
      const page = await open()
      m.get.mockResolvedValue(server(2, { notes: 'odjinud' }))
      await page.saveClosing()
      await flushPromises()
      expect(page.inputs.notes).toBe('odjinud')
      expect(page.state.return.row_version).toBe(2)
    })
  })

  it('odhalení zavolá auditovaný endpoint a ukáže plná čísla jen u odpovídajících řádků', async () => {
    const page = await mountPage()
    await page.get('[data-test="tax-family-reveal"]').trigger('click')
    await flushPromises()

    expect(m.revealFamily).toHaveBeenCalledWith(2025)
    expect(page.get('[data-test="tax-child-birth-number-status"]').text()).toContain('1504110003')
    expect(page.get('[data-test="tax-spouse-birth-number-status"]').text()).toContain('8555101236')

    await page.get('[data-test="tax-family-reveal"]').trigger('click')
    await flushPromises()
    expect(page.html()).not.toContain('1504110003')
  })

  it('bez práva zápisu do daní se odhalit ani odebrat nedá', async () => {
    m.canWrite = false
    const page = await mountPage()
    expect(page.find('[data-test="tax-family-reveal"]').exists()).toBe(false)
    expect(page.find('[data-test="tax-child-birth-number-clear"]').exists()).toBe(false)
    expect(page.get('[data-test="tax-child-birth-number-status"]').text()).toContain('••••••••03')
  })
})
