import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import type { DeclarationPerson, DeclarationPreview, DeclarationRequest } from '@/api/payrollTaxpayerDeclarations'
import { useSupplierStore } from '@/stores/supplier'
import cs from '@/i18n/cs.json'
import PayrollTaxpayerDeclarationDialog from '@/components/payroll/PayrollTaxpayerDeclarationDialog.vue'

const m = vi.hoisted(() => ({
  preview: vi.fn(),
  download: vi.fn(),
  peoplePage: vi.fn(),
}))

vi.mock('@/api/payrollTaxpayerDeclarations', async importOriginal => ({
  ...(await importOriginal<typeof import('@/api/payrollTaxpayerDeclarations')>()),
  payrollTaxpayerDeclarationsApi: { preview: m.preview, download: m.download },
}))
vi.mock('@/api/payroll', () => ({ payrollApi: { peoplePage: m.peoplePage } }))

const testId = (name: string) => `[data-test="taxpayer-declaration-${name}"]`

function render(props: { employeeId?: number; initialYear?: number } = {}) {
  const pinia = createPinia()
  const i18n = createI18n({ legacy: false, locale: 'cs', messages: { cs } })
  const wrapper = mount(PayrollTaxpayerDeclarationDialog, {
    props: { initialYear: 2027, ...props },
    global: { plugins: [pinia, i18n], stubs: { teleport: true } },
  })
  return { wrapper, supplier: useSupplierStore(pinia) }
}

function person(id: number, overrides: Partial<DeclarationPerson> = {}): DeclarationPerson {
  return {
    employee_id: id,
    effective_on: '2027-01-01',
    first_name: 'Žofie',
    last_name: `Zkušební ${id}`,
    previous_name: '',
    birth_number: 'SYNTETIC-ID',
    birth_date: '',
    citizenship_country_code: 'CZ',
    address: 'Zkušební třída 12, Zkušební město',
    postal_code: '',
    employer_name: 'Zkušební plátce s.r.o.',
    employer_address: 'Zkušební 1, Zkušební město',
    nonresident: false,
    tax_country: '',
    tax_id: '',
    document_number: '',
    document_type: '',
    document_country: '',
    foreign_address: '',
    warnings: ['missing_postal_code'],
    children: [
      { id: 8, first_name: 'Žák', last_name: 'Testovací', birth_number: '', birth_date: '', ztp_p: false, adult_eligible: false },
      { id: 9, first_name: 'Žákyně', last_name: 'Testovací', birth_number: '', birth_date: '', ztp_p: false, adult_eligible: false },
    ],
    claims: { basic: false, disability: 'none', ztp_p: false, children: [] },
    ...overrides,
  }
}

function preview(payload: DeclarationRequest): DeclarationPreview {
  return {
    year: payload.year,
    month_from: payload.month_from,
    month_to: payload.month_to,
    pattern: payload.year === 2027 ? 28 : 27,
    items: payload.employee_ids.map(id => person(id)),
  }
}

describe('PayrollTaxpayerDeclarationDialog', () => {
  beforeEach(() => {
    localStorage.clear()
    m.preview.mockReset().mockImplementation(async (payload: DeclarationRequest) => preview(payload))
    m.download.mockReset().mockResolvedValue(undefined)
    m.peoplePage.mockReset().mockImplementation(async ({ offset }: { offset: number }) => ({
      items: [{ id: offset ? 52 : 17, full_name: 'Žofie Zkušební', employment_refs: [] }],
      total: 26,
    }))
  })

  it('nabídne PDF s identifikací a upozorněním bez výchozího uplatnění nároků', async () => {
    const { wrapper } = render({ employeeId: 17 })
    await flushPromises()

    expect(wrapper.get(testId('pattern')).text()).toContain('vzor 28')
    expect(wrapper.get(testId('warnings-17')).text()).toContain('Chybí PSČ zaměstnance.')
    expect(wrapper.get(testId('preview-people')).text()).toContain('Zkušební třída')
    expect((wrapper.get<HTMLInputElement>(testId('basic')).element).checked).toBe(false)
    expect(wrapper.get<HTMLSelectElement>(testId('child-order-8')).element.value).toBe('')
    expect(wrapper.get<HTMLSelectElement>(testId('child-order-9')).element.value).toBe('')

    await wrapper.get(testId('download')).trigger('click')
    expect(m.download).toHaveBeenCalledWith('pdf', {
      employee_ids: [17], year: 2027, month_from: 1, month_to: 12,
    }, expect.any(AbortSignal))
    wrapper.unmount()
  })

  it('dodatečné prohlášení se posílá v náhledu i ve stažení, po odškrtnutí ne', async () => {
    const { wrapper } = render({ employeeId: 17 })
    await flushPromises()
    const base = { employee_ids: [17], year: 2027, month_from: 1, month_to: 12 }
    for (const [checked, expected] of [[true, { ...base, late_declaration: true }], [false, base]] as const) {
      await wrapper.get(testId('late')).setValue(checked)
      await wrapper.get(testId('preview')).trigger('click')
      await flushPromises()
      expect(m.preview).toHaveBeenLastCalledWith(expected, expect.any(AbortSignal))
      await wrapper.get(testId('download')).trigger('click')
      await flushPromises()
      expect(m.download).toHaveBeenLastCalledWith('pdf', expected, expect.any(AbortSignal))
    }
    wrapper.unmount()
  })

  it('přenese jen výslovně zvolené slevy a pořadí dětí po potvrzení pro rok', async () => {
    const { wrapper } = render({ employeeId: 17 })
    await flushPromises()
    await wrapper.get(testId('child-order-8')).setValue('0')
    expect(wrapper.get(testId('confirm-claims')).attributes('disabled')).toBeDefined()
    expect(wrapper.find(testId('download')).exists()).toBe(false)
    await wrapper.get(testId('child-order-9')).setValue('1')
    expect(wrapper.get(testId('child-order-8')).find('option[value="1"]').attributes('disabled')).toBeDefined()
    await wrapper.get(testId('basic')).setValue(true)
    await wrapper.get(testId('student')).setValue(true)

    const expected = {
      employee_ids: [17], year: 2027, month_from: 1, month_to: 12,
      claims: [{ employee_id: 17, basic: true, student: true, disability: 'none', ztp_p: false, children: [{ id: 8, order: 0 }, { id: 9, order: 1 }] }],
    }
    const confirmed = person(17, { warnings: ['missing_postal_code', 'missing_child_identifier'] })
    confirmed.children[1]!.ztp_p = true
    confirmed.children[1]!.adult_eligible = true
    m.preview.mockResolvedValueOnce({ ...preview(expected as DeclarationRequest), items: [confirmed] })
    await wrapper.get(testId('confirm-claims')).trigger('click')
    await flushPromises()
    expect(m.preview).toHaveBeenLastCalledWith(expected, expect.any(AbortSignal))
    expect(wrapper.get(testId('claims-confirmed')).text()).toContain('2027')
    expect(wrapper.text()).toContain('ZTP/P · Zletilé dítě')
    expect(wrapper.get(testId('claim-warnings')).text()).toContain('U některého z vybraných dětí')
    await wrapper.get(testId('download')).trigger('click')
    expect(m.download).toHaveBeenLastCalledWith('pdf', expected, expect.any(AbortSignal))

    await wrapper.get(testId('basic')).setValue(false)
    expect(wrapper.text()).not.toContain('ZTP/P · Zletilé dítě')
    expect(wrapper.find(testId('download')).exists()).toBe(false)
    await wrapper.get(testId('year')).setValue('2026')
    await wrapper.get(testId('month-from')).setValue('4')
    await wrapper.get(testId('preview')).trigger('click')
    await flushPromises()
    expect(m.preview).toHaveBeenLastCalledWith({ employee_ids: [17], year: 2026, month_from: 4, month_to: 12 }, expect.any(AbortSignal))
    expect(wrapper.get(testId('pattern')).text()).toContain('vzor 27')
    expect(wrapper.find(testId('student')).exists()).toBe(false)
    expect(wrapper.get<HTMLSelectElement>(testId('child-order-9')).element.value).toBe('')
    expect(wrapper.find(testId('claims-confirmed')).exists()).toBe(false)
    wrapper.unmount()
  })

  it('nabídne ZIP pro výběr z více stran, bez citlivých identifikátorů v hromadném náhledu', async () => {
    const { wrapper } = render()
    await flushPromises()
    expect(wrapper.get(testId('preview')).attributes('disabled')).toBeDefined()
    await wrapper.get(testId('pick-17')).setValue(true)
    await wrapper.findAll('button').find(button => button.text() === 'Další')!.trigger('click')
    await flushPromises()
    await wrapper.get(testId('pick-52')).setValue(true)
    await wrapper.get(testId('preview')).trigger('click')
    await flushPromises()

    const expected = { employee_ids: [17, 52], year: 2027, month_from: 1, month_to: 12 }
    expect(m.preview).toHaveBeenLastCalledWith(expected, expect.any(AbortSignal))
    expect(wrapper.find(testId('basic')).exists()).toBe(false)
    expect(wrapper.get(testId('preview-people')).text()).not.toContain('SYNTETIC-ID')
    expect(wrapper.get(testId('preview-people')).text()).toContain('Žofie Zkušební 17')
    expect(wrapper.get(testId('preview-people')).text()).toContain('Žofie Zkušební 52')
    await wrapper.get(testId('download')).trigger('click')
    expect(m.download).toHaveBeenLastCalledWith('zip', expected, expect.any(AbortSignal))
    wrapper.unmount()
  })

  it('zruší rozpracovaný náhled po změně zaměstnance a po zavření', async () => {
    let finish!: (data: DeclarationPreview) => void
    m.preview.mockImplementationOnce(() => new Promise<DeclarationPreview>(resolve => { finish = resolve }))
    const { wrapper } = render({ employeeId: 17 })
    const [request, signal] = m.preview.mock.calls[0]!
    await wrapper.setProps({ employeeId: 52 })
    expect(signal.aborted).toBe(true)
    finish(preview(request))
    await flushPromises()
    expect(wrapper.find(testId('preview-people')).exists()).toBe(false)

    m.preview.mockImplementationOnce(() => new Promise<DeclarationPreview>(() => {}))
    await wrapper.get(testId('preview')).trigger('click')
    const [, newSignal] = m.preview.mock.calls[1]!
    wrapper.unmount()
    expect(newSignal.aborted).toBe(true)
  })

  it('zruší probíhající stažení při změně firmy', async () => {
    m.download.mockImplementationOnce(() => new Promise<void>(() => {}))
    const { wrapper, supplier } = render({ employeeId: 17 })
    await flushPromises()
    await wrapper.get(testId('download')).trigger('click')
    const [, , signal] = m.download.mock.calls[0]!
    supplier.setSupplier(23)
    expect(signal.aborted).toBe(true)
    expect(wrapper.emitted('close')).toHaveLength(1)
    wrapper.unmount()
  })
})
