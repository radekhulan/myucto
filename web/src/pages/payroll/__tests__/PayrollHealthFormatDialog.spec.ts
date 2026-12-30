import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ capability: vi.fn(), saveIsdsFormat: vi.fn(), canWrite: true }))

vi.mock('@/api/payrollHealthNotifications', () => ({ payrollHealthNotificationApi: m }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => m.canWrite }) }))
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({
    t: (key: string, parameters?: Record<string, string>) =>
      parameters ? `${key} ${Object.values(parameters).join(' ')}` : key,
    locale: { value: 'cs' },
  }),
}))

import PayrollHealthFormatDialog from '@/pages/payroll/PayrollHealthFormatDialog.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'

const prefix = 'payroll.health_notifications.isds_format'
const channel = (code: string, format: string, choice: unknown) => ({
  insurer_code: code,
  insurer_name: `Pojišťovna ${code}`,
  isds_attachment_format: format,
  isds_attachment_choice: choice,
  isds_attachment_rules: [],
  undocumented_reason_code: 'x',
  note: `Důvod ${code}`,
})
const future = {
  from: '2027-01-01',
  format: 'text_pdf_and_xml',
  default: 'text_pdf_and_xml',
  options: ['text_pdf_and_xml', 'text_pdf', 'xml'],
}

async function open() {
  const wrapper = mount(PayrollHealthFormatDialog, {
    global: { stubs: { WorkspaceTeleport: { template: '<div><slot /></div>' } } },
  })
  await flushPromises()
  const select = (code: string) => wrapper.findAllComponents(SearchableSelect)
    .find(item => item.attributes('data-test') === `health-isds-format-${code}`) as unknown as
      { props: (name: string) => unknown; vm: { $emit: (event: string, value: unknown) => void } } | undefined
  return { wrapper, select }
}

describe('PayrollHealthFormatDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.canWrite = true
    m.capability.mockResolvedValue({
      channels: {
        205: channel('205', 'xml', null),
        209: channel('209', 'text_pdf', future),
        213: channel('213', 'xml', { from: null, format: 'xml', default: 'xml', options: ['xml', 'text_pdf'] }),
      },
    })
  })

  it('ukáže volbu s účinností, platnou volbu i důvod, proč volba chybí', async () => {
    const { wrapper, select } = await open()

    expect(select('209')?.props('modelValue')).toBe('text_pdf_and_xml')
    expect(wrapper.get('[data-test="health-format-row-209"]').text()).toMatch(new RegExp(`${prefix}\\.from .*2027`))
    expect(select('213')?.props('modelValue')).toBe('xml')
    expect(wrapper.get('[data-test="health-format-row-213"]').text()).not.toContain(`${prefix}.from`)
    expect(select('205')).toBeUndefined()
    const fixed = wrapper.get('[data-test="health-format-row-205"]').text()
    expect(fixed).toContain(`${prefix}.fixed`)
    expect(fixed).toContain('Důvod 205')
  })

  it('uloží jen změnu a po chybě nechá původní volbu', async () => {
    const { wrapper, select } = await open()
    m.saveIsdsFormat.mockResolvedValueOnce(channel('209', 'text_pdf', { ...future, format: 'xml' }))

    select('209')?.vm.$emit('update:modelValue', 'text_pdf_and_xml')
    expect(m.saveIsdsFormat).not.toHaveBeenCalled()
    select('209')?.vm.$emit('update:modelValue', 'xml')
    await flushPromises()
    expect(m.saveIsdsFormat).toHaveBeenCalledExactlyOnceWith('209', 'xml')
    expect(select('209')?.props('modelValue')).toBe('xml')
    expect(wrapper.text()).toContain(`${prefix}.saved_from`)
    expect(wrapper.emitted('saved')).toHaveLength(1)

    m.saveIsdsFormat.mockRejectedValueOnce(new Error('Formát se nepodařilo uložit.'))
    select('209')?.vm.$emit('update:modelValue', 'text_pdf')
    await flushPromises()
    expect(select('209')?.props('modelValue')).toBe('xml')
    expect(wrapper.text()).toContain('Formát se nepodařilo uložit.')
    expect(wrapper.text()).not.toContain(`${prefix}.saved_from`)
  })

  it('bez práva zápisu formát jen ukáže', async () => {
    m.canWrite = false
    const { wrapper, select } = await open()
    expect(select('209')).toBeUndefined()
    expect(wrapper.get('[data-test="health-format-row-209"]').text()).toContain(`${prefix}.text_pdf_and_xml`)
  })
})
