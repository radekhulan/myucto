import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { ref } from 'vue'

/**
 * Záložky Nastavení firmy jsou adresovatelné přes `?tab=`.
 *
 * Why: na „Daně a účetnictví" (režim účetnictví, plátcovství DPH) se odkazuje
 * z průvodce prvním nastavením i z rad typu „zapněte účetnictví v Nastavení".
 * Dokud se query jen jednou přečetla při setupu, odkaz ze stránky NA STEJNOU
 * routu neudělal nic — komponenta se nepřemountuje, takže zůstala viset první
 * záložka. A přepnutí ručně adresu neměnilo, takže nešla ani poslat, ani uložit.
 */

const m = vi.hoisted(() => ({
  query: undefined as any,
  replace: vi.fn(),
  getSupplier: vi.fn(),
  updateSupplier: vi.fn(),
  getStockAccountingMethod: vi.fn(),
  brandingWrite: true,
  emailWrite: true,
  invoiceDefaultsWrite: true,
  payrollModuleDisabled: false,
  stockModuleDisabled: false,
}))

vi.mock('vue-router', () => ({
  useRouter: () => ({
    currentRoute: m.query,
    replace: m.replace,
  }),
}))

vi.mock('@/api/settings', () => ({
  settingsApi: {
    getSupplier: m.getSupplier,
    updateSupplier: m.updateSupplier,
    getStockAccountingMethod: m.getStockAccountingMethod,
    getModeSwitchPreview: vi.fn().mockResolvedValue({ total: 0 }),
    getVatRegistrationCheck: vi.fn().mockResolvedValue(null),
    searchNaceCodes: vi.fn().mockResolvedValue([]),
  },
}))
vi.mock('@/api/closing', () => ({ closingSettingsApi: { get: vi.fn().mockResolvedValue(null) } }))
vi.mock('@/api/admin', () => ({ adminApi: { sampleDataStatus: vi.fn().mockRejectedValue(new Error('403')) } }))
vi.mock('@/api/clients', () => ({ clientsApi: { lookupAres: vi.fn() } }))
vi.mock('@/api/errors', () => ({ apiErrorMessage: (_e: unknown, fallback: string) => fallback }))
vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() }),
}))
vi.mock('@/composables/useDemoMode', () => ({ useDemoMode: () => ({ blockDemoMutation: () => false }) }))
// `createI18n` musí v mocku být: Nastavení sahá přes `useFormat` na sdílenou
// instanci z `@/i18n`, která se zakládá už při importu modulu.
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ locale: { value: 'cs' }, t: (key: string) => key }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { accounting_mode: 'tax_evidence' }, refresh: vi.fn(), setCurrent: vi.fn(), patchSupplier: vi.fn() }),
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    isSuperadmin: true,
    isDemo: false,
    isManagedInstallation: false,
    domainsFeatureEnabled: false,
    hasCommercialFeatures: true,
    get payrollModuleDisabled() { return m.payrollModuleDisabled },
    get stockModuleDisabled() { return m.stockModuleDisabled },
    license: null,
    canRead: () => true,
    canWrite: (permission: string) => (permission !== 'settings.branding' || m.brandingWrite) && (permission !== 'settings.invoice_defaults' || m.invoiceDefaultsWrite)
      && (permission !== 'settings.email_templates' || m.emailWrite),
  }),
}))
vi.mock('@/components/settings/AutomationPolicyBox.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/settings/SupplierDomainsSettings.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/ui/SearchableSelect.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/ui/EmptyState.vue', () => ({ default: { template: '<div />' } }))

vi.mock('@/components/settings/CompanyEmailTemplates.vue', () => ({ default: { template: '<div data-test="company-email-templates" />' } }))
vi.mock('@/components/settings/PurchaseApprovalWorkflowSettings.vue', () => ({ default: { template: '<div data-test="purchase-approval-workflow-settings" />' } }))

import Settings from '../Settings.vue'

const SUPPLIER = {
  id: 1, company_name: 'Testovací s.r.o.', accounting_mode: 'tax_evidence',
  is_vat_payer: false, taxpayer_type: 'po', cz_nace_resolved: null,
}

function activeTabLabel(wrapper: ReturnType<typeof mount>): string {
  const active = wrapper.findAll('nav button').find(b => b.attributes('aria-current') === 'page')
  return active?.text() ?? ''
}

async function mountSettings(tab?: string) {
  m.query = ref({ query: tab === undefined ? {} : { tab }, path: '/admin/settings' })
  const wrapper = mount(Settings)
  await flushPromises()
  return wrapper
}

beforeEach(() => {
  vi.clearAllMocks()
  m.brandingWrite = true
  m.emailWrite = true
  m.invoiceDefaultsWrite = true
  m.payrollModuleDisabled = false
  m.stockModuleDisabled = false
  m.getSupplier.mockResolvedValue({ ...SUPPLIER })
  m.updateSupplier.mockImplementation(async payload => ({ ...SUPPLIER, ...payload }))
})

describe('Nastavení — adresovatelné záložky', () => {
  it('seskupí fakturaci a synchronizuje podzáložky s výběrem v úzkém panelu', async () => {
    const w = await mountSettings()
    const main = w.get('nav')
    expect(main.findAll('button')).toHaveLength(5)
    await main.findAll('button')[1]!.trigger('click')
    expect(w.findAll('nav')[1]!.findAll('button').map(b => b.text())).toEqual([
      'settings.billing_general', 'settings.tab_numbering', 'settings.tab_number-series', 'settings.tab_email-templates',
    ])
    await w.findAll('nav')[1]!.findAll('button')[1]!.trigger('click')
    const select = w.get('select[aria-label="settings.tabs_label"]')
    expect(select.element).toHaveProperty('value', 'numbering')
    await select.setValue('email-templates')
    expect(m.replace).toHaveBeenLastCalledWith({ query: { tab: 'email-templates' } })
    expect(activeTabLabel(w)).toBe('settings.tab_email-templates')
    expect(main.get('[aria-current]').text()).toBe('settings.tab_documents')
    w.unmount()
  })

  it('neukáže šablony bez oprávnění ani v úzkém panelu', async () => {
    m.emailWrite = false
    const w = await mountSettings('email-templates')
    expect(activeTabLabel(w)).toBe('settings.tab_company')
    await w.get('select[aria-label="settings.tabs_label"]').setValue('documents')
    expect(w.text()).not.toContain('settings.tab_email-templates')
    expect(w.find('[data-test="company-email-templates"]').exists()).toBe(false)
    w.unmount()
  })

  it('bez ?tab= otevře první záložku', async () => {
    expect(activeTabLabel(await mountSettings())).toBe('settings.tab_company')
  })

  it('?tab=accounting otevře Daně a účetnictví', async () => {
    const wrapper = await mountSettings('accounting')
    expect(activeTabLabel(wrapper)).toBe('settings.tab_accounting')
    expect(wrapper.text()).toContain('settings.payroll_enabled.label')
    expect(wrapper.find('[data-test="settings-stock"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('ukáže způsoby B a A hned po zapnutí skladu a načte období až po uložení firmy', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, stock_enabled: false, accounting_enabled: true, accounting_mode: 'double_entry' })
    m.getStockAccountingMethod.mockResolvedValue({
      supplier_id: 1, method: 'B', history: [], stock_accounting_enabled: true,
      open_periods: [{ fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31' }],
    })
    const wrapper = await mountSettings('accounting')
    try {
      const toggle = wrapper.get('[data-test="settings-stock"] input[type="checkbox"]')
      const panel = '[data-test="stock-accounting-method"]'
      expect(wrapper.find(panel).exists()).toBe(false)
      await toggle.setValue(true)
      expect(wrapper.get<HTMLInputElement>('[data-test="stock-method-B"]').element.checked).toBe(true)
      expect(wrapper.find('[data-test="stock-method-A"]').exists()).toBe(true)
      expect(wrapper.get(panel).text()).toContain('stock.settings.fifo.save_stock_first')
      expect(wrapper.get(panel).get('fieldset').attributes('disabled')).toBeDefined()
      await toggle.setValue(false)
      expect(wrapper.find(panel).exists()).toBe(false)
      await toggle.setValue(true)
      expect(m.getStockAccountingMethod).not.toHaveBeenCalled()
      await wrapper.findAll('button').find(button => button.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({ stock_enabled: true }))
      expect(m.getStockAccountingMethod).toHaveBeenCalledExactlyOnceWith(1)
      expect(wrapper.get(panel).get('fieldset').attributes('disabled')).toBeUndefined()
      await wrapper.get('[data-test="stock-method-A"]').setValue()
      expect(wrapper.find('[data-test="stock-method-preview"]').exists()).toBe(true)
    } finally { wrapper.unmount() }
  })

  it('skryje mzdy celé instance a uložení jiných nastavení nepošle starou hodnotu', async () => {
    m.payrollModuleDisabled = true
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, payroll_enabled: true })
    const wrapper = await mountSettings('accounting')
    try {
      expect(wrapper.text()).toContain('settings.accounting_enabled.label')
      expect(wrapper.text()).not.toContain('settings.payroll_enabled.label')
      expect(wrapper.text()).not.toContain('settings.payroll_enabled.buy')
      await wrapper.findAll('button').find(button => button.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenCalledOnce()
      expect(m.updateSupplier.mock.calls[0]?.[0]).not.toHaveProperty('payroll_enabled')
    } finally { wrapper.unmount() }
  })

  it('skryje sklad celé instance a při uložení vynechá skladová pole i ze staršího profilu', async () => {
    m.stockModuleDisabled = true
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, stock_enabled: true, stock_auto_issue: true })
    const wrapper = await mountSettings('accounting')
    try {
      expect(wrapper.find('[data-test="settings-stock"]').exists()).toBe(false)
      expect(wrapper.text()).toContain('settings.accounting_enabled.label')
      await wrapper.findAll('button').find(button => button.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenCalledOnce()
      for (const field of ['stock_enabled', 'stock_auto_issue', 'stock_in_transit_from']) {
        expect(m.updateSupplier.mock.calls[0]?.[0]).not.toHaveProperty(field)
      }
    } finally { wrapper.unmount() }
  })

  it('volbu dokladu po úhradě zálohy (daňový doklad k platbě) ukáže jen plátci DPH', async () => {
    let wrapper = await mountSettings('documents')
    expect(wrapper.find('[data-test="proforma-payment-document"]').exists()).toBe(false)
    wrapper.unmount()

    m.getSupplier.mockResolvedValue({ ...SUPPLIER, is_vat_payer: true, proforma_payment_document: 'always_tax_document' })
    wrapper = await mountSettings('documents')
    expect(wrapper.find('[data-test="proforma-payment-document"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('neznámá hodnota spadne zpět na první záložku', async () => {
    expect(activeTabLabel(await mountSettings('neexistuje'))).toBe('settings.tab_company')
  })

  it('přepnutí záložky zapíše ?tab= do adresy', async () => {
    const wrapper = await mountSettings()

    const accounting = wrapper.findAll('nav button').find(b => b.text() === 'settings.tab_accounting')!
    await accounting.trigger('click')

    expect(m.replace).toHaveBeenCalledWith({ query: { tab: 'accounting' } })
    expect(activeTabLabel(wrapper)).toBe('settings.tab_accounting')
  })

  it('změna ?tab= zvenčí přepne záložku i bez přemountování', async () => {
    const wrapper = await mountSettings()

    m.query.value = { ...m.query.value, query: { tab: 'accounting' } }
    await flushPromises()

    expect(activeTabLabel(wrapper)).toBe('settings.tab_accounting')
  })
  it('email template deep link opens the company editor without the company save button', async () => {
    const wrapper = await mountSettings('email-templates')
    expect(activeTabLabel(wrapper)).toBe('settings.tab_email-templates')
    expect(wrapper.find('[data-test="company-email-templates"]').exists()).toBe(true)
    expect(wrapper.findAll('button').some(button => button.text().includes('settings.save_supplier'))).toBe(false)
    wrapper.unmount()
  })

  it('otevře schvalovací cesty odkazem a zobrazí samostatný editor nastavení', async () => {
    const wrapper = await mountSettings('purchase-approval')
    expect(activeTabLabel(wrapper)).toBe('settings.tab_purchase-approval')
    expect(wrapper.find('[data-test="purchase-approval-workflow-settings"]').exists()).toBe(true)
    expect(wrapper.findAll('button').some(button => button.text() === 'settings.save_supplier')).toBe(false)
    wrapper.unmount()
  })

})


describe('Nastavení — samostatný ISDOC', () => {
  function checkbox(wrapper: ReturnType<typeof mount>, key: string) {
    const label = wrapper.findAll('label').find(l => l.text() === `settings.${key}`)!
    return label.find('input[type="checkbox"]')
  }

  it('nové přepínače jsou vypnuté a jejich hodnoty se uloží nezávisle na vložení do PDF', async () => {
    const wrapper = await mountSettings('documents')
    try {
      expect((checkbox(wrapper, 'public_isdoc_enabled').element as HTMLInputElement).checked).toBe(false)
      expect((checkbox(wrapper, 'email_attach_isdoc').element as HTMLInputElement).checked).toBe(false)
      await checkbox(wrapper, 'public_isdoc_enabled').setValue(true)
      await checkbox(wrapper, 'email_attach_isdoc').setValue(true)
      await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({
        public_isdoc_enabled: true, email_attach_isdoc: true,
      }))
    } finally {
      wrapper.unmount()
    }
  })

  it('načte zapnuté přepínače a uloží jejich vypnutí', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, embed_isdoc: true, public_isdoc_enabled: true, email_attach_isdoc: true })
    const wrapper = await mountSettings('documents')
    try {
      expect((checkbox(wrapper, 'public_isdoc_enabled').element as HTMLInputElement).checked).toBe(true)
      expect((checkbox(wrapper, 'email_attach_isdoc').element as HTMLInputElement).checked).toBe(true)
      await checkbox(wrapper, 'public_isdoc_enabled').setValue(false)
      await checkbox(wrapper, 'email_attach_isdoc').setValue(false)
      await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({
        embed_isdoc: true, public_isdoc_enabled: false, email_attach_isdoc: false,
      }))
    } finally {
      wrapper.unmount()
    }
  })
})


describe('Nastavení — drobné volby fakturace', () => {
  // BEZ OPRAVY PADÁ: přepínač výkazů práce na úvodní stránce se do uložení vůbec neposílal.
  it('uloží vypnutí výkazů práce na úvodní stránce i zapnutí štítků', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, dashboard_work_reports: true, tags_enabled: false })
    const wrapper = await mountSettings('documents')
    try {
      await wrapper.get('[data-test="dashboard-work-reports"]').setValue(false)
      await wrapper.get('[data-test="tags-enabled"]').setValue(true)
      await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({
        dashboard_work_reports: false, tags_enabled: true,
      }))
    } finally {
      wrapper.unmount()
    }
  })

  it('našeptávač popisů položek je výchozí vypnutý a zapnutí se uloží', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER })
    const wrapper = await mountSettings('documents')
    try {
      const suggest = wrapper.get<HTMLInputElement>('[data-test="invoice-item-description-suggest"]')
      expect(suggest.element.checked).toBe(false)
      await suggest.setValue(true)
      await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({ invoice_item_description_suggest: true }))
    } finally {
      wrapper.unmount()
    }
  })
})

describe('Nastavení — interní poznámka vydaných faktur (#389)', () => {
  it('volbu nabídne vypnutou a uloží její zapnutí', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, invoice_internal_note_enabled: false })
    const wrapper = await mountSettings('documents')
    try {
      const checkbox = wrapper.get('[data-test="invoice-internal-note-enabled"]')
      expect((checkbox.element as HTMLInputElement).checked).toBe(false)
      await checkbox.setValue(true)
      await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({ invoice_internal_note_enabled: true }))
    } finally {
      wrapper.unmount()
    }
  })
})

describe('Nastavení — zápis v rejstříku anglicky (#486)', () => {
  it('uloží anglické znění vedle českého', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, commercial_register: 'Spisová značka C 1', commercial_register_en: null })
    const wrapper = await mountSettings('company')
    try {
      await wrapper.get('[data-testid="settings-commercial-register-en"]').setValue('File No. C 1')
      await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({
        commercial_register: 'Spisová značka C 1', commercial_register_en: 'File No. C 1',
      }))
    } finally {
      wrapper.unmount()
    }
  })
})

describe('Nastavení — podoba výkazu práce', () => {
  const DEFAULTS = { compact: false, date: true, hours: true, rate: true, amount: true }

  // BEZ OPRAVY PADÁ: každé uložení poslalo výslednou podobu, takže z firmy bez nastavení
  // (NULL) se stala výslovná hodnota.
  it('neposílá podobu výkazu, když ji uživatel nezměnil', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, work_report_display_options: DEFAULTS })
    const wrapper = await mountSettings('documents')
    try {
      await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenCalledOnce()
      expect(m.updateSupplier.mock.calls[0]![0]).not.toHaveProperty('work_report_display_options')
    } finally {
      wrapper.unmount()
    }
  })

  it('pošle podobu výkazu po změně volby', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, work_report_display_options: DEFAULTS })
    const wrapper = await mountSettings('documents')
    try {
      await wrapper.get('[data-test="work-report-compact"]').setValue(true)
      await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({
        work_report_display_options: { ...DEFAULTS, compact: true },
      }))
    } finally {
      wrapper.unmount()
    }
  })
})


describe('Accounting decree settings', () => {
  it('shows the derived decree read-only and omits the preserved manual value from save', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, accounting_mode: 'double_entry', tax_accounting_decree: '504', tax_accounting_decree_effective: '500', tax_accounting_decree_is_derived: true })
    const wrapper = await mountSettings('accounting')
    expect(wrapper.get('[data-test="derived-accounting-decree"]').text()).toContain('500')
    expect(wrapper.findAll('select').some(s => s.find('option[value="501"]').exists())).toBe(false)
    await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
    await flushPromises()
    expect(m.updateSupplier).toHaveBeenCalledOnce()
    expect(m.updateSupplier.mock.calls[0]![0]).not.toHaveProperty('tax_accounting_decree')
    wrapper.unmount()
  })

  it('allows saving the manual decree in tax evidence', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, tax_accounting_decree: '504', tax_accounting_decree_effective: '504', tax_accounting_decree_is_derived: false })
    const wrapper = await mountSettings('accounting')
    expect(wrapper.find('[data-test="derived-accounting-decree"]').exists()).toBe(false)
    const select = wrapper.findAll('select').find(s => s.find('option[value="501"]').exists())!
    await select.setValue('501')
    await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
    await flushPromises()
    expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({ tax_accounting_decree: '501' }))
    wrapper.unmount()
  })

  it('merges framework decree fields without replacing unrelated unsaved form values', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, accounting_mode: 'double_entry', tax_accounting_decree: '504', tax_accounting_decree_effective: '500' })
    const wrapper = await mountSettings('accounting')
    const status = wrapper.findAll('select').find(s => s.find('option[value="liquidation"]').exists())!
    await status.setValue('liquidation')
    wrapper.findComponent({ name: 'AccountingFrameworkSettings' }).vm.$emit('updated', { id: 1, accounting_framework: 'cz_504', accounting_framework_history: [], tax_accounting_decree_effective: '504', tax_accounting_decree_is_derived: true })
    await flushPromises()
    expect(wrapper.get('[data-test="derived-accounting-decree"]').text()).toContain('504')
    expect((status.element as HTMLSelectElement).value).toBe('liquidation')
    wrapper.unmount()
  })
})


describe('Unsaved accounting mode and decree', () => {
  it('previews the framework decree on switching to double entry and omits the manual value', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, tax_accounting_decree: '501', tax_accounting_decree_effective: '501', tax_accounting_decree_is_derived: false, accounting_framework: 'cz_500' })
    const wrapper = await mountSettings('accounting')
    const mode = wrapper.findAll('select').find(s => s.find('option[value="double_entry"]').exists())!
    await mode.setValue('double_entry')
    expect(wrapper.get('[data-test="derived-accounting-decree"]').text()).toContain('500')
    expect(wrapper.get('[data-test="derived-accounting-decree"]').text()).not.toContain('501')
    await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
    await flushPromises()
    expect(m.updateSupplier).toHaveBeenCalledOnce()
    expect(m.updateSupplier.mock.calls[0]![0]).not.toHaveProperty('tax_accounting_decree')
    wrapper.unmount()
  })

  it('restores the manual choice when reversing an unsaved mode switch', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, tax_accounting_decree: '501', tax_accounting_decree_effective: '501', tax_accounting_decree_is_derived: false, accounting_framework: 'cz_504' })
    const wrapper = await mountSettings('accounting')
    const mode = wrapper.findAll('select').find(s => s.find('option[value="double_entry"]').exists())!
    await mode.setValue('double_entry')
    expect(wrapper.get('[data-test="derived-accounting-decree"]').text()).toContain('504')
    await mode.setValue('tax_evidence')
    const manual = wrapper.findAll('select').find(s => s.find('option[value="501"]').exists())!
    expect((manual.element as HTMLSelectElement).value).toBe('501')
    await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
    await flushPromises()
    expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({ tax_accounting_decree: '501' }))
    wrapper.unmount()
  })

  it('uses the framework fallback when an older response omits the effective fields', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, accounting_mode: 'double_entry', tax_accounting_decree: '501' })
    const wrapper = await mountSettings('accounting')
    expect(wrapper.get('[data-test="derived-accounting-decree"]').text()).toBe('500 - settings.income_tax_profile.accounting_decree_500')
    wrapper.unmount()
  })
})


describe('Effective accounting mode history and decree', () => {
  it('keeps the manual decree editable before a future switch to double entry', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, accounting_mode: 'double_entry', accounting_framework: 'cz_500', tax_accounting_decree: '501', tax_accounting_decree_effective: '501', tax_accounting_decree_is_derived: false })
    const wrapper = await mountSettings('accounting')
    expect(wrapper.find('[data-test="derived-accounting-decree"]').exists()).toBe(false)
    const manual = wrapper.findAll('select').find(s => s.find('option[value="501"]').exists())!
    expect((manual.element as HTMLSelectElement).value).toBe('501')
    expect(wrapper.text()).toContain('settings.income_tax_profile.accounting_decree_hint')
    await manual.setValue('502')
    await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
    await flushPromises()
    expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({ tax_accounting_decree: '502' }))
    wrapper.unmount()
  })

  it('keeps the decree derived before a future switch to tax evidence', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, accounting_mode: 'tax_evidence', accounting_framework: 'cz_500', tax_accounting_decree: '501', tax_accounting_decree_effective: '500', tax_accounting_decree_is_derived: true })
    const wrapper = await mountSettings('accounting')
    expect(wrapper.get('[data-test="derived-accounting-decree"]').text()).toContain('500')
    expect(wrapper.text()).toContain('settings.income_tax_profile.accounting_decree_derived_hint')
    expect((wrapper.get('[data-test="earlier-accounting-decree"] select').element as HTMLSelectElement).value).toBe('501')
    wrapper.unmount()
  })

  it.each(['501', '502', '503', '325', '410'])('lets the decree %s left from before double entry be corrected', async (decree) => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, accounting_mode: 'double_entry', accounting_framework: 'cz_500', tax_accounting_decree: decree, tax_accounting_decree_effective: '500', tax_accounting_decree_is_derived: true })
    const wrapper = await mountSettings('accounting')
    expect(wrapper.get('[data-test="derived-accounting-decree"]').text()).toContain('500')
    const select = wrapper.get('[data-test="earlier-accounting-decree"] select')
    await select.setValue('500')
    expect(wrapper.find('[data-test="earlier-accounting-decree"]').exists()).toBe(true)
    await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
    await flushPromises()
    expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({ tax_accounting_decree: '500' }))
    wrapper.unmount()
  })
})


describe('Nastavení — osobní údaje podnikatele', () => {
  it('OSVČ zobrazí titul, jméno a příjmení a uloží volitelný titul', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, taxpayer_type: 'fo', person_title: 'Ing.', opr_jmeno: 'Jan', opr_prijmeni: 'Novák' })
    const wrapper = await mountSettings('accounting')
    try {
      expect(wrapper.text()).toContain('settings.person_section')
      expect(wrapper.text()).toContain('settings.person_hint')
      const details = wrapper.get('[data-test="tax-person-details"]')
      expect(details.findAll('input')).toHaveLength(3)
      expect(details.text()).not.toContain('settings.opr_postaveni')
      const title = details.get('#person-title')
      expect((title.element as HTMLInputElement).value).toBe('Ing.')
      expect(title.attributes('maxlength')).toBe('10')
      await title.setValue('Mgr.')
      await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenLastCalledWith(expect.objectContaining({
        person_title: 'Mgr.', opr_jmeno: 'Jan', opr_prijmeni: 'Novák',
      }))
      await wrapper.get('#person-title').setValue('')
      await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenLastCalledWith(expect.objectContaining({ person_title: '' }))
    } finally {
      wrapper.unmount()
    }
  })

  it.each([null, ''])('OSVČ s neurčeným typem poplatníka (%j) také nabídne titul', async taxpayerType => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, taxpayer_type: taxpayerType })
    const wrapper = await mountSettings('accounting')
    try {
      expect(wrapper.text()).toContain('settings.person_section')
      expect(wrapper.get('[data-test="tax-person-details"]').find('#person-title').exists()).toBe(true)
    } finally {
      wrapper.unmount()
    }
  })

  it('OSVČ s dříve uloženým postavením ho vidí a může smazat, protože se posílá do XML', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, taxpayer_type: 'fo', opr_jmeno: 'Jan', opr_prijmeni: 'Novák', opr_postaveni: 'jednatel' })
    const wrapper = await mountSettings('accounting')
    try {
      const details = wrapper.get('[data-test="tax-person-details"]')
      expect(details.text()).toContain('settings.opr_postaveni')
      expect(details.findAll('input')).toHaveLength(4)
    } finally {
      wrapper.unmount()
    }
  })

  it('právnická osoba zachová podpisující osobu a její postavení bez pole titulu', async () => {
    const wrapper = await mountSettings('accounting')
    try {
      expect(wrapper.text()).toContain('settings.opr_section')
      expect(wrapper.text()).toContain('settings.opr_hint')
      const details = wrapper.get('[data-test="tax-person-details"]')
      expect(details.findAll('input')).toHaveLength(3)
      expect(details.text()).toContain('settings.opr_postaveni')
      expect(details.find('#person-title').exists()).toBe(false)
    } finally {
      wrapper.unmount()
    }
  })
})


describe('Nastavení — sdílená podoba PDF', () => {
  it('rozpis úhrad je výchozím stavem vypnutý a zapíná se pro firmu', async () => {
    const wrapper = await mountSettings('documents')
    const toggle = wrapper.get<HTMLInputElement>('[data-test="invoice-pdf-payment-breakdown"]')
    expect(toggle.element.checked).toBe(false)
    await toggle.setValue(true)
    await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
    await flushPromises()
    expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({ invoice_pdf_payment_breakdown: true }))
    wrapper.unmount()
  })

  it('uloží kompaktní položky společně s formulářem', async () => {
    const wrapper = await mountSettings('documents')
    await wrapper.get('[data-test="invoice-pdf-compact-items"]').setValue(true)
    await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
    await flushPromises()
    expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({ invoice_pdf_compact_items: true }))
    wrapper.unmount()
  })

  it('vypnuté volby kódu a ceny s DPH jsou ve specifických vzhledech a lze je uložit', async () => {
    const wrapper = await mountSettings('documents')
    const heading = wrapper.findAll('h3').find(h => h.text() === 'settings.pdf_specific_title')!
    const code = wrapper.get<HTMLInputElement>('[data-test="invoice-pdf-show-item-code"]')
    const hideVat = wrapper.get<HTMLInputElement>('[data-test="invoice-pdf-hide-item-with-vat"]')
    const ean = wrapper.get<HTMLInputElement>('[data-test="invoice-pdf-show-ean"]')
    const unitGross = wrapper.get<HTMLInputElement>('[data-test="invoice-pdf-show-unit-price-with-vat"]')
    for (const option of [code, hideVat, ean, unitGross]) {
      expect(heading.element.parentElement).toBe(option.element.parentElement?.parentElement?.parentElement)
      expect(heading.element.compareDocumentPosition(option.element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
      expect(option.element.checked).toBe(false)
      await option.setValue(true)
    }
    await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
    await flushPromises()
    expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({
      invoice_pdf_show_item_code: true, invoice_pdf_hide_item_with_vat: true,
      invoice_pdf_show_ean: true, invoice_pdf_show_unit_price_with_vat: true,
    }))
    wrapper.unmount()
  })

  it('po odebrání práva neodešle rozpracované volby PDF', async () => {
    const wrapper = await mountSettings('documents')
    await wrapper.get('[data-test="invoice-pdf-compact-items"]').setValue(true)
    m.brandingWrite = false
    await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
    await flushPromises()
    const payload = m.updateSupplier.mock.calls[0]![0]
    for (const key of ['invoice_pdf_compact_items', 'invoice_pdf_compact_header', 'invoice_pdf_monochrome', 'invoice_pdf_show_issued_by',
      'invoice_pdf_show_line_discount', 'invoice_pdf_show_base_qty', 'invoice_pdf_bank_in_footer', 'invoice_pdf_bank_always', 'invoice_pdf_payment_breakdown', 'invoice_pdf_show_item_code', 'invoice_pdf_hide_item_with_vat',
      'invoice_pdf_show_ean', 'invoice_pdf_show_unit_price_with_vat', 'work_report_display_options']) {
      expect(payload).not.toHaveProperty(key)
    }
    wrapper.unmount()
  })
})


describe('Nastavení — výchozí hodnoty dokladů', () => {
  it('uloží výchozí splatnost ze sdíleného formuláře', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, default_payment_due_days: 7, default_payment_due_unit: 'days' })
    const wrapper = await mountSettings('documents')
    await wrapper.get('[data-test="invoice-default-due-preset"]').setValue('month')
    await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
    await flushPromises()
    expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({ default_payment_due_days: 1, default_payment_due_unit: 'month' }))
    wrapper.unmount()
  })
  it('po odebrání práva neodešle žádnou z výchozích hodnot', async () => {
    const wrapper = await mountSettings('documents')
    await wrapper.get('[data-test="invoice-default-due-preset"]').setValue('14')
    m.invoiceDefaultsWrite = false
    await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
    await flushPromises()
    const payload = m.updateSupplier.mock.calls[0]![0]
    for (const key of ['default_payment_due_days', 'default_payment_due_unit', 'default_hourly_rate',
      'default_note_below_items_enabled', 'default_note_below_items_cs', 'default_note_below_items_en']) expect(payload).not.toHaveProperty(key)
    wrapper.unmount()
  })

  it('volba zápočtu dobropisu je jen v podvojném účetnictví a ukládá se', async () => {
    m.getSupplier.mockResolvedValue({ ...SUPPLIER, accounting_mode: 'tax_evidence', credit_note_auto_offset: false })
    const taxEvidence = await mountSettings('documents')
    try {
      expect(taxEvidence.find('[data-test="credit-note-auto-offset"]').exists()).toBe(false)
    } finally {
      taxEvidence.unmount()
    }

    m.getSupplier.mockResolvedValue({ ...SUPPLIER, accounting_mode: 'double_entry', credit_note_auto_offset: false })
    const wrapper = await mountSettings('documents')
    try {
      await wrapper.get('[data-test="credit-note-auto-offset"]').setValue(true)
      await wrapper.findAll('button').find(b => b.text() === 'settings.save_supplier')!.trigger('click')
      await flushPromises()
      expect(m.updateSupplier).toHaveBeenCalledWith(expect.objectContaining({ credit_note_auto_offset: true }))
    } finally {
      wrapper.unmount()
    }
  })
})
