import { describe, expect, it, vi, beforeEach } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ReceivablesPayables from '@/pages/tax-evidence/ReceivablesPayables.vue'

const permissions = { read: true, write: true }

vi.mock('@/api/taxEvidence', () => ({
  taxEvidenceApi: {
    receivablesPayables: vi.fn().mockResolvedValue({ receivables: [], payables: [], currencies: [], kpis: null }),
    exportReport: vi.fn(),
  },
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: (key: string) => key === 'other_items' && permissions.read,
    canWrite: (key: string) => key === 'other_items' && permissions.write,
  }),
}))
vi.mock('@/composables/useFormat', () => ({ formatMoney: (v: number) => String(v) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn() }) }))
vi.mock('@/composables/useTablePrefs', async () => {
  const { ref } = await import('vue')
  return {
    useTablePrefs: () => ({
      sort: ref(null), isVisible: () => true, densityClass: ref(''), toggleSort: vi.fn(),
    }),
  }
})

const RouterLinkStub = { name: 'RouterLink', props: ['to'], template: '<a :data-to="to"><slot /></a>' }

function mountPage() {
  return mount(ReceivablesPayables, {
    global: {
      stubs: { RouterLink: RouterLinkStub, ColumnPicker: true, DensityToggle: true, SortableTh: true, EmptyState: true },
      directives: { columnLabels: {} },
    },
  })
}

describe('ReceivablesPayables (daňová evidence)', () => {
  beforeEach(() => { permissions.read = true; permissions.write = true })

  it('offers a new other receivable or payable and explains what the overview contains', async () => {
    const w = mountPage()
    await flushPromises()
    expect(w.find('[data-test="new-other-item"]').attributes('data-to')).toBe('/other-items/new')
    const hint = w.find('[data-test="other-items-hint"]')
    expect(hint.text()).toContain('tax_evidence.receivables_payables.other_items_hint')
    expect(hint.find('a').attributes('data-to')).toBe('/other-items')
  })

  it('hides the create action without write permission for other items', async () => {
    permissions.write = false
    const w = mountPage()
    await flushPromises()
    expect(w.find('[data-test="new-other-item"]').exists()).toBe(false)
    expect(w.find('[data-test="other-items-hint"]').exists()).toBe(true)
    permissions.read = false
    const hidden = mountPage()
    await flushPromises()
    expect(hidden.find('[data-test="other-items-hint"]').exists()).toBe(false)
  })
})
