import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import cs from '@/i18n/cs.json'
import type { ChartAccount } from '@/api/accounting'

const m = vi.hoisted(() => ({ list: vi.fn(), create: vi.fn(), canWrite: vi.fn() }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: m.list, createAccount: m.create } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: m.canWrite }) }))

import ChartAccountSelect from '../ChartAccountSelect.vue'
import { prefillAnalytic, suggestAnalyticSuffix } from '@/utils/analyticAccountCreate'

function account(id: number, code: string, name: string, extra: Partial<ChartAccount> = {}): ChartAccount {
  const synthetic = !code.includes('.')
  return { id, supplier_id: 1, account_code: code, name, account_type: 'expense', normal_side: 'debit', is_synthetic: synthetic, parent_id: synthetic ? null : 518, is_active: true, created_at: '2026-01-01', ...extra }
}
const accounts = [
  account(501, '501', 'Spotřeba materiálu'),
  account(518, '518', 'Ostatní služby'),
  account(5181, '518.010', 'Telefony'),
  account(5182, '518.020', 'Software'),
]

function render(props: Record<string, unknown> = {}) {
  return mount(ChartAccountSelect, {
    props: { modelValue: '', accounts, allowCreate: true, ...props },
    attachTo: document.body,
    global: {
      plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs } })],
      stubs: { RouterLink: { props: ['to'], template: '<a data-test="router-link"><slot /></a>' } },
    },
  })
}
const body = () => document.body
const q = (sel: string) => body().querySelector<HTMLElement>(sel)
async function setInput(sel: string, value: string) {
  const el = q(sel) as HTMLInputElement | HTMLSelectElement
  el.value = value
  el.dispatchEvent(new Event(el instanceof HTMLSelectElement ? 'change' : 'input'))
  await flushPromises()
}
function createButton(): HTMLButtonElement {
  return [...body().querySelectorAll<HTMLButtonElement>('[data-section="dialog-actions"] button')].find(b => b.dataset.action === 'create')!
}

beforeEach(() => {
  vi.clearAllMocks()
  document.body.innerHTML = ''
  m.canWrite.mockImplementation((permission: string) => permission === 'accounting')
  m.list.mockResolvedValue([...accounts, account(5183, '518.030', 'Archiv', { is_active: false })])
})

describe('ChartAccountSelect: založení analytiky', () => {
  it('nabídne akci jen s právem zapisovat do účetnictví a jen na vyžádání pole', async () => {
    const allowed = render()
    expect(allowed.find('[data-test="create-analytic"]').exists()).toBe(true)
    allowed.unmount()

    m.canWrite.mockReturnValue(false)
    const forbidden = render()
    expect(forbidden.find('[data-test="create-analytic"]').exists()).toBe(false)
    await forbidden.setProps({ modelValue: '518.999' })
    expect(forbidden.find('[data-test="create-analytic-missing"]').exists()).toBe(false)
    forbidden.unmount()

    m.canWrite.mockReturnValue(true)
    const off = render({ allowCreate: false })
    expect(off.find('[data-test="create-analytic"]').exists()).toBe(false)
    off.unmount()
    // Pole bez povolené syntetiky (např. jen saldokontní účty odfiltrované) akci nenabízí.
    const noParent = render({ accounts: accounts.filter(a => !a.is_synthetic) })
    expect(noParent.find('[data-test="create-analytic"]').exists()).toBe(false)
    noParent.unmount()
  })

  it('u nenalezeného účtu nabídne založení a předvyplní syntetiku, další volné číslo a název', async () => {
    const wrapper = render({ modelValue: 'Hosting', createParent: '501' })
    expect(wrapper.find('.text-danger-500').text()).toContain(cs.accounting.manual.unknown_code)
    await wrapper.get('[data-test="create-analytic-missing"]').trigger('click')
    await flushPromises()
    expect(q('[data-test="create-analytic-dialog"]')).not.toBeNull()
    // Text bez čísla je název, syntetika podle pole (druh nákladu → 501).
    expect((q('[data-test="create-analytic-parent"]') as HTMLSelectElement).value).toBe('501')
    expect((q('[data-test="create-analytic-name"]') as HTMLInputElement).value).toBe('Hosting')
    // Nabízí jen povolené syntetiky z pole, ne analytiky.
    expect([...body().querySelectorAll('[data-test="create-analytic-parent"] option')].map(o => (o as HTMLOptionElement).value)).toEqual(['501', '518'])
    await setInput('[data-test="create-analytic-parent"]', '518')
    // 518.030 je neaktivní, ale obsazená: návrh ji přeskočí.
    expect(q('[data-test="create-analytic-prefix"]')!.textContent).toBe('518.')
    expect((q('[data-test="create-analytic-code"]') as HTMLInputElement).value).toBe('040')
    wrapper.unmount()
  })

  it('číslo v hledání určí syntetiku a název vezme z kontextu pole', async () => {
    const wrapper = render({ modelValue: '518.015', createName: 'Hosting serveru' })
    await wrapper.get('[data-test="create-analytic"]').trigger('click')
    await flushPromises()
    expect((q('[data-test="create-analytic-parent"]') as HTMLSelectElement).value).toBe('518')
    expect((q('[data-test="create-analytic-code"]') as HTMLInputElement).value).toBe('015')
    expect((q('[data-test="create-analytic-name"]') as HTMLInputElement).value).toBe('Hosting serveru')
    wrapper.unmount()
  })

  it('po uložení účet založí a hned vybere v poli', async () => {
    m.create.mockResolvedValue(account(5184, '518.040', 'Hosting'))
    const wrapper = render({ modelValue: 'Hosting', createParent: '518' })
    await wrapper.get('[data-test="create-analytic"]').trigger('click')
    await flushPromises()
    createButton().click()
    await flushPromises()
    expect(m.create).toHaveBeenCalledWith({ parent_id: 518, account_code: '518.040', name: 'Hosting' })
    expect(wrapper.emitted('update:modelValue')).toEqual([['518.040']])
    expect(wrapper.emitted('created')?.[0]?.[0]).toMatchObject({ account_code: '518.040' })
    expect(q('[data-test="create-analytic-dialog"]')).toBeNull()
    // Nový účet pole zná, i když ho rodič do seznamu ještě nepřidal.
    await wrapper.setProps({ modelValue: '518.040' })
    expect(wrapper.find('p').text()).toBe('Hosting')
    expect(wrapper.findAll('datalist option').map(o => o.attributes('value'))).toContain('518.040')
    wrapper.unmount()
  })

  it('duplicitu ohlásí srozumitelně s odkazem do účtové osnovy', async () => {
    const wrapper = render({ modelValue: '518.020' })
    // 518.020 existuje: pole ho vybere, akce na konci pole ale zůstává.
    await wrapper.get('[data-test="create-analytic"]').trigger('click')
    await flushPromises()
    await setInput('[data-test="create-analytic-code"]', '020')
    expect(q('[data-test="create-analytic-duplicate"]')!.textContent).toContain('518.020')
    expect(q('[data-test="create-analytic-chart-link"]')).not.toBeNull()
    expect(createButton().disabled).toBe(true)

    // Server hlídá duplicitu proti celé osnově (souběh, jiná záložka): 409 → stejná hláška.
    m.create.mockRejectedValue({ response: { status: 409, data: { error: { code: 'duplicate_account', message: 'Účet s tímto kódem už v osnově existuje.' } } } })
    await setInput('[data-test="create-analytic-code"]', '090')
    await setInput('[data-test="create-analytic-name"]', 'Hosting')
    createButton().click()
    await flushPromises()
    expect(q('[data-test="create-analytic-error"]')!.textContent).toBe(cs.accounting.create_analytic.err_duplicate.replace('{code}', '518.090'))
    expect(q('[data-test="create-analytic-chart-link"]')).not.toBeNull()
    expect(wrapper.emitted('update:modelValue')).toBeUndefined()

    m.create.mockRejectedValue({ response: { status: 403, data: { error: { code: 'forbidden', message: 'x' } } } })
    createButton().click()
    await flushPromises()
    expect(q('[data-test="create-analytic-error"]')!.textContent).toBe(cs.accounting.create_analytic.err_forbidden)
    wrapper.unmount()
  })
})

describe('návrh čísla a předvyplnění', () => {
  it('pokračuje v řadě analytik a bez analytik začne na 010', () => {
    expect(suggestAnalyticSuffix('518', accounts)).toBe('030')
    expect(suggestAnalyticSuffix('501', accounts)).toBe('010')
    expect(suggestAnalyticSuffix('321', [account(1, '321.001', 'A'), account(2, '321.002', 'B')])).toBe('003')
    // Nedaňová 518.990 řadu nepřetáhne na čtyřmístné číslo: další volné za 518.100.
    expect(suggestAnalyticSuffix('518', [account(1, '518.100', 'A'), account(2, '518.900', 'B'), account(3, '518.990', 'C')])).toBe('110')
  })

  it('rozepsané číslo je hledání, celé číslo analytiky návrh', () => {
    const parents = accounts.filter(a => a.is_synthetic)
    expect(prefillAnalytic('518.0', parents)).toEqual({ parentCode: '518', suffix: '', name: '' })
    expect(prefillAnalytic('518100', parents)).toEqual({ parentCode: '518', suffix: '100', name: '' })
    expect(prefillAnalytic('', parents, '999', 'Text položky')).toEqual({ parentCode: '501', suffix: '', name: 'Text položky' })
  })
})
