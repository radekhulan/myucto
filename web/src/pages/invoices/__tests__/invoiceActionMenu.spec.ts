import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { ActionItem } from '@/components/ui/ActionBar.vue'

// Nabídka „…“ detailu vydané faktury: Upravit (i Upravit vystavenou) stojí v liště hned za
// hlavním krokem, ostatní akce jsou v pojmenovaných skupinách a storno je vždy úplně dole.
// V hlavičce jsou nejvýš tři tlačítka (včetně hlavní akce), zbytek je v „…“.

const m = vi.hoisted(() => ({
  isCompanyAdmin: false,
  phone: false,
  accounting: false,
  doubleEntry: false,
  isClientRole: false,
  writable: new Set<string>(),
  listPayments: vi.fn(),
  invoice: {
    id: 9, supplier_id: 1, status: 'sent', invoice_type: 'invoice',
    varsymbol: '2610001', currency: 'CZK', total: 1210, amount_to_pay: 1210,
    issue_date: '2026-10-01', tax_date: '2026-10-01', due_date: '2026-10-15',
    items: [], public_token: null, public_viewed_at: null,
  } as Record<string, unknown>,
}))

// Načtení detailu volá desítky endpointů; pro viditelnost akce stačí, že všechny
// odpoví prázdně a jen `get` vrátí fakturu.
function emptyApi(overrides: Record<string, unknown> = {}) {
  return new Proxy(overrides, {
    get: (target, key: string) => (key in target ? target[key] : vi.fn().mockResolvedValue([])),
  })
}

vi.mock('@/composables/useIsPhone', () => ({ useIsPhone: () => ({ get value() { return m.phone } }) }))
vi.mock('@/api/invoices', () => ({ invoicesApi: emptyApi({
  get: vi.fn(async () => m.invoice), listPayments: m.listPayments,
  issue: vi.fn(async () => ({ ...m.invoice, status: 'issued', sent_at: null })),
}) }))
vi.mock('@/api/settings', () => ({ settingsApi: emptyApi() }))
vi.mock('@/api/admin', () => ({ adminApi: emptyApi() }))
vi.mock('@/api/stock', () => ({ stockApi: emptyApi() }))
vi.mock('@/api/eshop', () => ({ eshopApi: emptyApi() }))
vi.mock('@/api/accounting', () => ({ accountingApi: emptyApi(), postingErrorI18nKey: () => 'error' }))
vi.mock('@/api/vatClassifications', () => ({ vatClassificationsApi: emptyApi() }))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canRead: (key: string) => key !== 'accounting' || m.accounting,
    canWrite: (key: string) => m.writable.has(key),
    get isClientRole() { return m.isClientRole },
    isSuperadmin: false,
    get isCompanyAdminRole() { return m.isCompanyAdmin },
    hasCommercialFeatures: true,
    invoicePublicLinksEnabled: true,
  }),
}))
vi.mock('@/stores/supplier', () => ({
  useSupplierStore: () => ({ currentSupplier: { accounting_mode: m.doubleEntry ? 'double_entry' : 'tax_records', stock_enabled: false } }),
}))
vi.mock('@/composables/useUserPrefs', () => ({
  ensurePrefsLoaded: vi.fn().mockResolvedValue(undefined),
  getPagePrefs: () => ({ value: {} }),
  patchPagePrefs: vi.fn(),
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }) }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key, te: () => false, locale: { value: 'cs' } }),
}))

import { nextTick } from 'vue'
import ActionBar from '@/components/ui/ActionBar.vue'
import InvoiceDetail from '../InvoiceDetail.vue'

function makeRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:path(.*)*', name: 'any', component: { render: () => null } },
      { path: '/accounting/journal', name: 'accounting-journal', component: { render: () => null } },
      { path: '/recurring/new', name: 'recurring-new', component: { render: () => null } },
      { path: '/invoices/:id', component: { render: () => null } }],
  })
}

async function invoiceActions(): Promise<ActionItem[]> {
  const router = makeRouter()
  await router.push('/invoices/9')
  const wrapper = mount({ ...InvoiceDetail, render: () => null }, { global: { plugins: [router] } })
  await flushPromises()
  const items = (wrapper.vm as unknown as { invoiceActions: ActionItem[] }).invoiceActions
  wrapper.unmount()
  return items
}

const visible = (items: ActionItem[]) => items.filter(a => a.show === undefined || !!a.show)
const keysOf = (items: ActionItem[], tier: string) => visible(items).filter(a => (a.tier ?? 'secondary') === tier).map(a => a.key)
const groupOf = (items: ActionItem[], key: string) => items.find(a => a.key === key)?.group

/** Otevře skutečnou nabídku „…“ nad akcemi detailu a vrátí nadpisy skupin a položky v pořadí. */
async function renderedMenu(items: ActionItem[]) {
  const router = makeRouter()
  await router.push('/invoices/9')
  const wrapper = mount(ActionBar, { props: { actions: items, desktopInline: 3 }, attachTo: document.body, global: { plugins: [router] } })
  await wrapper.get('button[aria-expanded]').trigger('click')
  await nextTick()
  const menu = document.querySelector('[data-test="action-bar-menu"]')!
  const groups = Array.from(menu.querySelectorAll('[data-test="action-bar-group"]')).map(g => g.textContent?.trim())
  const entries = Array.from(menu.querySelectorAll('button, a'))
  const buttons = entries.map(b => b.textContent?.trim())
  // Položky, které jsou na širší ploše inline v hlavičce a v nabídce jen na úzkém displeji.
  const mobileOnly = entries.filter(b => b.closest('.sm\\:hidden')).map(b => b.textContent?.trim())
  const inline = wrapper.findAll(':scope > div > button, :scope > div > a')
    .filter(b => !m.phone || !b.classes().includes('hidden')).map(b => b.text())
  wrapper.unmount()
  return { groups, buttons, mobileOnly, inline }
}

describe('nabídka akcí detailu vydané faktury', () => {
  beforeEach(() => {
    m.isCompanyAdmin = true
    m.phone = false
    m.isClientRole = false
    m.writable = new Set(['invoices', 'invoices.send', 'invoices.cancel', 'invoices.clone', 'invoices.delete', 'invoices.mark_paid'])
    m.accounting = false
    m.doubleEntry = false
    m.invoice.status = 'sent'
    m.invoice.invoice_type = 'invoice'
    m.invoice.due_date = '2099-12-31'
    delete m.invoice.sent_at
    delete m.invoice.locked
    m.listPayments.mockReset().mockResolvedValue({ payments: [], bank_transactions: [] })
    document.body.innerHTML = ''
  })

  it('Upravit vystavenou je první sekundární akce, hned za hlavním krokem', async () => {
    const items = await invoiceActions()
    expect(keysOf(items, 'secondary')[0]).toBe('edit-admin')
    const edit = items.find(a => a.key === 'edit-admin')!
    expect(edit).toMatchObject({ label: 'invoice.edit_admin', variant: 'warning', icon: 'edit' })
    // Potvrzení úpravy vystavené faktury zůstává: bez souhlasu se nic neotevře.
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    edit.run!()
    expect(confirm).toHaveBeenCalledOnce()
    confirm.mockRestore()

    const { inline } = await renderedMenu(items)
    expect(inline).toEqual(['invoice.mark_paid', 'invoice.edit_admin', 'invoice.send_to_client', ''])
  })

  // Stránka předává ActionBaru :desktop-inline="3": hlavní krok + nejvýš dvě sekundární akce.
  it.each([
    ['draft', ['invoice.issue', 'common.edit', 'invoice.advance_drawdown.action', '']],
    ['sent', ['invoice.mark_paid', 'invoice.edit_admin', 'invoice.send_to_client', '']],
    ['paid', ['invoice.edit_admin', 'invoice.send_to_client', 'invoice.advance_drawdown.action', '']],
  ])('v hlavičce jsou nejvýš tři tlačítka, zbytek v „…“ (%s)', async (status, expected) => {
    m.invoice.status = status
    if (status === 'draft') { m.invoice.items = [{ id: 1 }]; m.writable.add('invoices.issue') }
    const items = await invoiceActions()
    m.invoice.items = []
    const { inline } = await renderedMenu(items)
    expect(inline).toEqual(expected)
  })

  it.each([
    ['2099-12-31', ['invoice.mark_paid', 'invoice.send_to_client', 'invoice.edit_admin', '']],
    ['2020-01-01', ['invoice.send_reminder', 'invoice.mark_paid', 'invoice.send_to_client', '']],
  ])('před prvním odesláním má klient přednost před bankou (splatnost %s)', async (due, expected) => {
    m.invoice.status = 'issued'
    m.invoice.sent_at = null
    m.invoice.due_date = due
    m.writable.add('bank.match')
    m.writable.add('invoices.reminder')
    const { inline, buttons } = await renderedMenu(await invoiceActions())
    expect(inline).toEqual(expected)
    expect(buttons).toContain('bank.invoice_match.action')
  })

  it.each([
    ['invoice', false], ['invoice', true], ['proforma', false], ['proforma', true],
  ] as const)('hned po vystavení konceptu lze odeslat bez otevření nabídky (%s, telefon %s)', async (type, phone) => {
    m.invoice.invoice_type = type
    m.phone = phone
    m.invoice.status = 'draft'
    m.invoice.items = [{ id: 1 }]
    m.writable.add('invoices.issue')
    m.writable.add('bank.match')
    const router = makeRouter()
    await router.push('/invoices/9')
    const wrapper = mount({ ...InvoiceDetail, render: () => null }, { global: { plugins: [router] } })
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    try {
      await flushPromises()
      const vm = wrapper.vm as unknown as { invoiceActions: ActionItem[] }
      await vm.invoiceActions.find(a => a.key === 'issue')!.run!()
      await flushPromises()
      const { inline, buttons } = await renderedMenu(vm.invoiceActions)
      expect(inline).toEqual(phone ? ['invoice.send_to_client', '']
        : ['invoice.mark_paid', 'invoice.send_to_client', 'invoice.edit_admin', ''])
      expect(buttons).toContain('bank.invoice_match.action')
      expect(buttons).not.toContain('invoice.send_to_client')
      if (phone) expect(buttons).toContain('invoice.mark_paid')
    } finally {
      confirm.mockRestore()
      wrapper.unmount()
      m.invoice.items = []
    }
  })

  it.each([
    ['issued', true, true, 'invoice.mark_paid'],
    ['issued', false, false, 'invoice.mark_paid'],
    ['paid', false, true, 'invoice.send_to_client'],
    ['paid', true, true, 'invoice.edit_admin'],
  ] as const)('telefon respektuje stav %s, odeslání %s a oprávnění %s', async (status, sent, allowed, expected) => {
    m.phone = true
    m.invoice.status = status
    if (sent) m.invoice.sent_at = '2026-10-01 09:00:00'
    if (!allowed) m.writable.delete('invoices.send')
    const { inline, buttons } = await renderedMenu(await invoiceActions())
    expect(inline).toEqual([expected, ''])
    if (!allowed) expect(buttons).not.toContain('invoice.send_to_client')
  })

  it.each([
    ['invoice', 'sent_at'], ['invoice', 'permission'], ['proforma', 'sent_at'], ['proforma', 'permission'],
  ])('při zaznamenaném odeslání nebo bez oprávnění zůstává párování v liště (%s, %s)', async (type, mode) => {
    m.invoice.invoice_type = type
    m.invoice.status = 'issued'
    if (mode === 'sent_at') m.invoice.sent_at = '2026-10-01 09:00:00'
    else m.writable.delete('invoices.send')
    m.writable.add('bank.match')
    const { inline } = await renderedMenu(await invoiceActions())
    expect(inline).toEqual(['invoice.mark_paid', 'bank.invoice_match.action', 'invoice.edit_admin', ''])
  })

  it.each([
    ['sent', '2099-12-31', ['invoice.mark_paid', 'bank.invoice_match.action', 'invoice.edit_admin', '']],
    ['sent', '2020-01-01', ['invoice.send_reminder', 'invoice.mark_paid', 'bank.invoice_match.action', '']],
    ['paid', '2099-12-31', ['invoice.edit_admin', 'invoice.send_to_client', 'bank.invoice_match.action', '']],
  ])('Spárovat s bankou stojí hned za úhradou (%s, splatnost %s)', async (status, due, expected) => {
    m.writable.add('bank.match')
    m.writable.add('invoices.reminder')
    m.invoice.status = status
    m.invoice.due_date = due
    const { inline } = await renderedMenu(await invoiceActions())
    expect(inline).toEqual(expected)
  })

  it.each([true, false])('deník je vidět jen s právem čtení účetnictví %s', async allowed => {
    m.invoice.locked = { journal_entry_id: 3 }
    m.doubleEntry = true
    m.accounting = allowed
    const items = await invoiceActions()
    expect(items.find(a => a.key === 'journal')?.show).toBe(allowed)
  })

  it('u konceptu je první sekundární akcí běžné Upravit a Smazat je úplně dole', async () => {
    m.invoice.status = 'draft'
    const items = await invoiceActions()
    expect(keysOf(items, 'secondary')[0]).toBe('edit')
    expect(items.find(a => a.key === 'edit-admin')?.show).toBe(false)
    expect(keysOf(items, 'destructive')).toEqual(['delete'])
  })

  it('akce v „…“ jsou v pojmenovaných skupinách, storno vždy dole a červeně', async () => {
    const items = await invoiceActions()
    for (const a of visible(items).filter(i => i.tier === 'overflow')) expect(a.group, a.key).toBeTruthy()
    expect(groupOf(items, 'bank-match')).toBe('common.action_groups.payments')
    expect(groupOf(items, 'send')).toBe('common.action_groups.communication')
    expect(groupOf(items, 'send-test')).toBe('common.action_groups.communication')
    expect(groupOf(items, 'client')).toBe('common.action_groups.communication')
    expect(groupOf(items, 'context-conversation')).toBe('common.action_groups.communication')
    expect(groupOf(items, 'view-pdf')).toBe('common.action_groups.documents')
    expect(groupOf(items, 'isdoc')).toBe('common.action_groups.documents')
    expect(groupOf(items, 'public-link')).toBe('common.action_groups.documents')
    expect(groupOf(items, 'clone')).toBe('common.action_groups.create')
    expect(groupOf(items, 'penalty')).toBe('common.action_groups.create')
    expect(groupOf(items, 'posting-rule')).toBe('common.action_groups.accounting')
    expect(keysOf(items, 'destructive')).toEqual(['cancel'])
    expect(items.find(a => a.key === 'cancel')?.variant).toBe('danger')
    expect(keysOf(items, 'advanced')).toEqual(['rebuild-snapshots'])

    const { groups, buttons, mobileOnly } = await renderedMenu(items)
    expect(groups).toEqual([
      'common.action_groups.payments',
      'common.action_groups.communication',
      'common.action_groups.documents',
      'common.action_groups.create',
    ])
    expect(buttons).toEqual([
      'invoice.partial_payment', 'invoice.advance_drawdown.action',
      'invoice.send_to_client', 'invoice.client_detail', 'invoice.send_test', 'invoice.send_test_reminder',
      'company_message_context.open_topic',
      'invoice.view_pdf', 'invoice.print', 'invoice.download_pdf', 'invoice.download_isdoc', 'invoice.public_link.btn',
      'invoice.clone', 'recurring.create_from_invoice',
      // Jediná pokročilá akce stojí rovnou, bez rozbalovacího „Pokročilé“.
      'invoice.rebuild_snapshots',
      'invoice.cancel_or_credit',
    ])
    // Odeslat klientovi je na desktopu v hlavičce; v nabídce (ve skupině Komunikace) jen na úzkém displeji.
    expect(mobileOnly).toEqual(['invoice.send_to_client'])
  })

  it('žádná akce nezmizela: každý klíč je v liště právě jednou', async () => {
    const keys = (await invoiceActions()).map(a => a.key)
    expect(new Set(keys).size).toBe(keys.length)
    for (const key of ['penalty', 'send', 'bank-match', 'mutual-offset', 'advance-drawdown', 'journal', 'posting-rule',
      'public-link', 'clone', 'view-pdf', 'print', 'pdf', 'client', 'send-test', 'send-test-reminder', 'recurring-from',
      'edit-admin', 'isdoc', 'rebuild-snapshots', 'cancel', 'unmark-paid', 'uncancel', 'delete-cancelled']) {
      expect(keys, key).toContain(key)
    }
  })
})
