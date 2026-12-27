import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { computed, defineComponent, h, ref, type ComputedRef } from 'vue'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import ts from 'typescript'
import { canUsePurchaseAiExtraction } from '@/security/purchaseAiExtraction'
import { canImportCashReceipts } from '@/composables/useCashIntake'
import { OPERATIONAL_SETTINGS_KEYS } from '@/security/permissions'
import { hasFrameworkScope } from '@/security/frameworkScope'

type NavSection = { key: string; items: { to: string; label: string; dividerBefore?: boolean; tabTargets?: { to: string }[] }[] }
type Role = 'superadmin' | 'admin' | 'accountant' | 'client'

const profiles = {
  superadmin: { isSuperadmin: true, isClientRole: false, isCompanyAdminRole: true, isAccountantRole: false },
  admin: { isSuperadmin: false, isClientRole: false, isCompanyAdminRole: true, isAccountantRole: false },
  accountant: { isSuperadmin: false, isClientRole: false, isCompanyAdminRole: false, isAccountantRole: true },
  client: { isSuperadmin: false, isClientRole: true, isCompanyAdminRole: false, isAccountantRole: false },
}

// Výchozí systémové interní role rozsah klienta nemají, dostane ho jen role, které ho správce přidělí.
const CLIENT_SCOPE_DEFAULTS = ['documents.submit', 'reports.submissions', 'settings.signing_profiles']

const layout = readFileSync(resolve(__dirname, '../AppLayout.vue'), 'utf8')
const source = ts.createSourceFile('AppLayout.ts', layout.slice(layout.indexOf('>') + 1, layout.indexOf('</script>')), ts.ScriptTarget.Latest, true)
const required = new Set(['navSections', 'accountantFirst', 'navPermission', 'filterNavigation', 'canExtractPurchase'])
const declarations = source.statements.filter(statement => {
  if (ts.isFunctionDeclaration(statement)) return required.has(statement.name?.text ?? '')
  return ts.isVariableStatement(statement) && statement.declarationList.declarations.some(declaration =>
    ts.isIdentifier(declaration.name) && required.has(declaration.name.text))
})
if (declarations.length !== required.size) throw new Error('AppLayout navigation declarations missing')
const navigationCode = ts.transpileModule(declarations.map(declaration => declaration.getText(source)).join('\n'), {
  compilerOptions: { target: ts.ScriptTarget.ESNext, module: ts.ModuleKind.None },
}).outputText

function renderNavigation(role: Role, permissionOverrides: Record<string, boolean> = {}, options: { stockEnabled?: boolean; writeOverrides?: Record<string, boolean>; demo?: boolean } = {}) {
  const profile = profiles[role]
  const can = (permission: string, access = 'read') => profile.isSuperadmin
    || (access === 'write' && options.writeOverrides?.[permission] !== undefined ? options.writeOverrides[permission]! : permissionOverrides[permission] ?? (CLIENT_SCOPE_DEFAULTS.includes(permission) ? profile.isClientRole : true))
  const auth = {
    ...profile,
    isAdminPlusRole: false, hasCommercialFeatures: true, hasPayrollFeatures: true,
    isManagedInstallation: false, isDemo: options.demo === true, can, canRead: can, canWrite: (permission: string) => can(permission, 'write'),
  }
  const evaluate = new Function('computed', 'auth', 'supplierStore', 'clientExperience', 't', 'ICONS',
    'approvalCount', 'accountantSigningProfilesEnabled', 'hostingAttention', 'automationStore', 'canUsePurchaseAiExtraction', 'canImportCashReceipts', 'OPERATIONAL_SETTINGS_KEYS', 'hasFrameworkScope', `${navigationCode}\nreturn navSections;`)
  const sections = evaluate(computed, auth, { currentSupplier: { accounting_mode: 'double_entry', accounting_enabled: true, stock_enabled: options.stockEnabled } },
    ref(auth.isClientRole), (key: string) => key, new Proxy({}, { get: (_, key) => String(key) }),
    { pending: ref(0), procurementEnabled: ref(false), workflowEnabled: ref(false) }, ref(false), ref(null), { actionable: 0 }, canUsePurchaseAiExtraction, canImportCashReceipts, OPERATIONAL_SETTINGS_KEYS, hasFrameworkScope) as ComputedRef<NavSection[]>
  return mount(defineComponent({
    setup: () => () => h('nav', sections.value.map(section => h('section', { 'data-section': section.key },
      section.items.map(item => h('a', { href: item.to, 'data-divider': item.dividerBefore, 'data-tabs': item.tabTargets?.map(tab => tab.to).join(',') }, item.label))))),
  }))
}

describe('AppLayout invoice exchange and menu groups', () => {
  it.each([['sales', '/invoices', 'invoices'], ['purchase', '/purchase-invoices', 'purchase_invoices']])('one entry in %s, search and shortcuts retain both targets', (section, path, permission) => {
    const selector = `[data-section="${section}"] a[href="${path}/import"], [data-section="${section}"] a[href="${path}/export"]`
    const full = renderNavigation('accountant').findAll(selector)
    expect(full).toHaveLength(1)
    expect(full[0].text()).toBe('nav.data_exchange')
    expect(full[0].attributes('href')).toBe(path + '/import')
    expect(full[0].attributes('data-tabs')).toBe(`${path}/import,${path}/export`)
    const restricted = renderNavigation('accountant', {}, { writeOverrides: { 'utilities.import': false } }).findAll(selector)
    expect(restricted).toHaveLength(1)
    expect(restricted[0].text()).toBe('nav.export')
    expect(restricted[0].attributes('href')).toBe(path + '/export')
    expect(restricted[0].attributes('data-tabs')).toBeUndefined()
    expect(renderNavigation('accountant', { [permission]: false }).findAll(selector)).toHaveLength(0)
    expect(renderNavigation('client').findAll(selector)).toHaveLength(0)
  })

  it('keeps orders near quotes, POS in Money, and submission above collection', () => {
    const wrapper = renderNavigation('superadmin', {}, { stockEnabled: true })
    const paths = (section: string) => wrapper.findAll(`[data-section="${section}"] a`).map(a => a.attributes('href'))
    expect(paths('sales')).not.toContain('/pos')
    expect(paths('sales')[paths('sales').indexOf('/sales-quotes') + 1]).toBe('/stock/sales-orders')
    expect(paths('bank_cash').slice(-2)).toEqual(['/pos', '/gopay'])
    expect(wrapper.get('a[href="/gopay"]').attributes('data-divider')).toBe('true')
    expect(paths('documents').slice(0, 2)).toEqual(['/documents', '/portal/purchase-invoice-submissions'])
    expect(paths('documents').indexOf('/documents/collection')).toBeGreaterThan(1)
    expect(renderNavigation('accountant').find('a[href="/stock/sales-orders"]').exists()).toBe(false)
  })

  it('keeps the kitchen-only entry and POS permission checks after the move', () => {
    const permissions = { 'invoices.create': false, 'pos.gastro': false }
    expect(renderNavigation('accountant', permissions).find('[data-section="bank_cash"] a[href="/pos?gastro=kitchen"]').exists()).toBe(true)
    expect(renderNavigation('accountant', { ...permissions, 'pos.kitchen': false }).find('a[href^="/pos"]').exists()).toBe(false)
  })
})

describe('AppLayout document submission navigation', () => {
  it('offers receipt import only with permission to attach the original', () => {
    const receipt = 'a[href="/purchase-invoices/ai-import?cash=1"]'
    expect(renderNavigation('accountant').findAll(receipt)).toHaveLength(1)
    expect(renderNavigation('accountant', {}, { writeOverrides: { 'documents.move': false } }).find(receipt).exists()).toBe(false)
    expect(renderNavigation('client').find(receipt).exists()).toBe(false)
  })

  it.each<Role>(['superadmin', 'client'])('%s sees one document submission link', role => {
    const wrapper = renderNavigation(role)
    expect(wrapper.findAll('a[href="/portal/purchase-invoice-submissions"]')).toHaveLength(1)
    expect(wrapper.get('[data-section="documents"] a[href="/portal/purchase-invoice-submissions"]').text()).toBe('nav.submit_documents')
  })

  it.each<Role>(['client', 'accountant'])('%s s oprávněním pouze ke čtení nevidí odkaz na předání dokladů', role => {
    const wrapper = renderNavigation(role, { 'documents.submit': true }, { writeOverrides: { 'documents.submit': false } })
    expect(wrapper.find('a[href="/portal/purchase-invoice-submissions"]').exists()).toBe(false)
  })

  it.each<Role>(['admin', 'accountant'])('%s keeps the staff navigation without client document submission', role => {
    const wrapper = renderNavigation(role)
    expect(wrapper.findAll('a[href="/portal/purchase-invoice-submissions"]')).toHaveLength(0)
    expect(wrapper.find('a[href="/purchase-invoices/incoming"]').exists()).toBe(true)
  })

  it('interní role s právem předávat doklady má odkaz v Dokumentech stejně jako superadmin', () => {
    const wrapper = renderNavigation('accountant', { 'documents.submit': true, 'documents.requests': false })
    expect(wrapper.findAll('a[href="/portal/purchase-invoice-submissions"]')).toHaveLength(1)
    expect(wrapper.get('[data-section="documents"] a[href="/portal/purchase-invoice-submissions"]').text()).toBe('nav.submit_documents')
    // Bez interních Požadavků klientovi vidí požadavky účetní na své straně.
    expect(wrapper.findAll('[data-section="documents"] a[href="/portal/document-requests"]')).toHaveLength(1)
    expect(wrapper.find('a[href="/document-requests"]').exists()).toBe(false)
  })

  it('interní roli s interními požadavky nezdvojuje položku Požadavky', () => {
    const wrapper = renderNavigation('accountant', { 'documents.submit': true })
    expect(wrapper.findAll('a[href="/portal/purchase-invoice-submissions"]')).toHaveLength(1)
    expect(wrapper.find('a[href="/portal/document-requests"]').exists()).toBe(false)
    expect(wrapper.find('a[href="/document-requests"]').exists()).toBe(true)
    expect(renderNavigation('superadmin').find('a[href="/portal/document-requests"]').exists()).toBe(false)
  })
})

describe('AppLayout company settings navigation', () => {
  const portal = 'a[href="/portal/settings"]'

  it('neukazuje superadminovi druhé Nastavení firmy vedle plného nastavení', () => {
    const wrapper = renderNavigation('superadmin')
    expect(wrapper.find('a[href="/admin/settings"]').exists()).toBe(true)
    expect(wrapper.find(portal).exists()).toBe(false)
  })

  it('ukazuje internímu správci firmy delegované nastavení jen kvůli odesílacím profilům', () => {
    expect(renderNavigation('admin').find(portal).exists()).toBe(true)
    const withoutProfiles = renderNavigation('admin', { 'settings.email_profiles': false })
    expect(withoutProfiles.find('a[href="/admin/settings"]').exists()).toBe(true)
    expect(withoutProfiles.find('a[href="/admin/branding"]').exists()).toBe(true)
    expect(withoutProfiles.find(portal).exists()).toBe(false)
  })

  it('ukazuje interní roli bez zápisu do Nastavení provozní oblasti, které jinde nenajde', () => {
    const none = Object.fromEntries(OPERATIONAL_SETTINGS_KEYS.map(key => [key, false]))
    const base = { ...none, 'settings.company.write': false }
    expect(renderNavigation('accountant', base).find(portal).exists()).toBe(false)
    expect(renderNavigation('accountant', { ...base, 'settings.branding': true }).find(portal).exists()).toBe(false)
    expect(renderNavigation('accountant', { ...base, 'settings.payment_qr': true }).find(portal).exists()).toBe(true)
    expect(renderNavigation('accountant', { ...base, 'settings.invoice_defaults': true }).find(portal).exists()).toBe(true)
    expect(renderNavigation('accountant', { ...base, 'settings.company.write': true, 'settings.invoice_defaults': true }).find(portal).exists()).toBe(false)
    expect(renderNavigation('accountant', { ...base, 'settings.email_templates': true }).find(portal).exists()).toBe(true)
  })

  it('klientovi nechává Nastavení firmy s kteroukoli delegovanou oblastí', () => {
    const none = Object.fromEntries(OPERATIONAL_SETTINGS_KEYS.map(key => [key, false]))
    expect(renderNavigation('client', none).find(portal).exists()).toBe(false)
    expect(renderNavigation('client', { ...none, 'settings.branding': true }).find(portal).exists()).toBe(true)
    expect(renderNavigation('client', { ...none, 'settings.invoice_defaults': true }).find(portal).exists()).toBe(true)
  })
})

describe('AppLayout price list navigation', () => {
  it.each<Role>(['admin', 'accountant', 'client'])('%s sees the price list only with its own permission', role => {
    for (const allowed of [false, true]) {
      const wrapper = renderNavigation(role, { price_list: allowed })
      expect(wrapper.find('a[href="/admin/price-list"]').exists()).toBe(allowed)
      wrapper.unmount()
    }
  })
})

describe('AppLayout client tax submissions', () => {
  it('shows prepared submissions only with the dedicated permission and keeps internal reports hidden', () => {
    const allowed = renderNavigation('client', { 'reports.submissions': true, reports: false })
    expect(allowed.find('a[href="/reports/submissions"]').exists()).toBe(true)
    expect(allowed.find('a[href="/reports/vat-return"]').exists()).toBe(false)
    expect(allowed.find('a[href="/admin/databox"]').exists()).toBe(false)
    expect(allowed.find('a[href="/admin/electronic-signatures"]').exists()).toBe(false)
    expect(renderNavigation('client', { 'reports.submissions': false, reports: true })
      .find('a[href="/reports/submissions"]').exists()).toBe(false)
  })

  it('interní role bez agendy výkazů vidí archiv připravených podání jen s vlastním právem', () => {
    const scoped = renderNavigation('accountant', { 'reports.submissions': true, reports: false })
    expect(scoped.findAll('a[href="/reports/submissions"]')).toHaveLength(1)
    expect(scoped.find('a[href="/reports/dph"]').exists()).toBe(false)
    expect(renderNavigation('accountant', { 'reports.submissions': false, reports: false })
      .find('a[href="/reports/submissions"]').exists()).toBe(false)
    expect(renderNavigation('accountant').findAll('a[href="/reports/submissions"]')).toHaveLength(1)
  })
})

describe('AppLayout firemní podpisové profily', () => {
  it('interní role s firemními podpisy dostane Nastavení firmy, jinak ne', () => {
    const none = Object.fromEntries(OPERATIONAL_SETTINGS_KEYS.map(key => [key, false]))
    const base = { ...none, 'settings.company.write': true }
    expect(renderNavigation('accountant', base).find('a[href="/portal/settings"]').exists()).toBe(false)
    expect(renderNavigation('accountant', { ...base, 'settings.signing_profiles': true }).find('a[href="/portal/settings"]').exists()).toBe(true)
    expect(renderNavigation('client', { ...none, 'settings.signing_profiles': true }).find('a[href="/portal/settings"]').exists()).toBe(true)
  })
})


describe('AppLayout a položka menu pro účtování výkazů', () => {
  it.each<Role>(['superadmin', 'admin', 'accountant', 'client'])('%s bez skladu nemá šablony v menu (otevírají se z Ceníku)', role => {
    const wrapper = renderNavigation(role, { price_list: true })
    expect(wrapper.find('a[href="/admin/work-report-billing-templates"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it.each<Role>(['superadmin', 'admin', 'accountant', 'client'])('%s se skladem má šablony v menu místo Ceníku', role => {
    const wrapper = renderNavigation(role, { price_list: true }, { stockEnabled: true })
    expect(wrapper.find('a[href="/admin/work-report-billing-templates"]').exists()).toBe(true)
    expect(wrapper.find('a[href="/admin/price-list"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('bez práva na Ceník šablony v menu nejsou ani se skladem', () => {
    const wrapper = renderNavigation('accountant', { price_list: false }, { stockEnabled: true })
    expect(wrapper.find('a[href="/admin/work-report-billing-templates"]').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('AppLayout na ukázkové instanci', () => {
  it('superadmin v demu nemá v menu Uživatele (ani Aktivní relace), mimo demo ano', () => {
    const demo = renderNavigation('superadmin', {}, { demo: true })
    expect(demo.find('a[href="/admin/users"]').exists()).toBe(false)
    demo.unmount()
    const regular = renderNavigation('superadmin')
    expect(regular.find('a[href="/admin/users"]').exists()).toBe(true)
    regular.unmount()
  })
})

describe('AppLayout Přehled firmy', () => {
  it('interní role vidí Přehled firmy jen s právem Přehled, i když má profile', () => {
    const withoutDashboard = renderNavigation('accountant', { dashboard: false, profile: true })
    expect(withoutDashboard.find('a[href="/portal"]').exists()).toBe(false)
    expect(withoutDashboard.find('a[href="/stats"]').exists()).toBe(false)
    withoutDashboard.unmount()
    const withDashboard = renderNavigation('accountant', { dashboard: true })
    expect(withDashboard.findAll('[data-section="charts"] a[href="/portal"]')).toHaveLength(1)
    withDashboard.unmount()
  })

  it('klient má Přehled firmy dál přes profile, bez práva Přehled', () => {
    const wrapper = renderNavigation('client', { dashboard: false, profile: true })
    expect(wrapper.findAll('[data-section="dashboard"] a[href="/portal"]')).toHaveLength(1)
    wrapper.unmount()
  })
})
