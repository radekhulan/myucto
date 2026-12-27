import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import type { SupplierBrief, User } from '@/api/auth'
import type { AiExtractionStatus } from '@/api/integrations'
import AiImport from '../AiImport.vue'
import { windowContextKey } from '@/workspace/windowContext'

const m = vi.hoisted(() => ({ settings: vi.fn(), status: vi.fn(), extract: vi.fn(), plan: vi.fn(), extractParts: vi.fn(), batches: vi.fn(), push: vi.fn() }))
vi.mock('@/api/cashIntake', () => ({ cashIntakeApi: { settings: m.settings } }))
vi.mock('@/api/integrations', () => ({ integrationsApi: { getAiExtractionStatus: m.status, extractPdfAi: m.extract, planPdfAi: m.plan, extractPdfAiParts: m.extractParts } }))
vi.mock('@/api/purchaseInvoices', () => ({ purchaseInvoicesApi: { listImportBatches: m.batches } }))
const currentRoute = ref<{ query: { cash?: string } }>({ query: {} })
vi.mock('vue-router', () => ({ useRouter: () => ({ push: m.push, currentRoute }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn(), success: vi.fn() }) }))
vi.mock('vue-i18n', async (importOriginal) => ({ ...(await importOriginal<typeof import('vue-i18n')>()), useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? key + JSON.stringify(params) : key }) }))

const status = (enabled = true, configured = true): AiExtractionStatus => ({
  ai_provider: 'anthropic', client_ai_extraction_enabled: enabled,
  client_ai_extraction_usage: { period: '2026-10', limit: 100, used: 0, remaining: 100 },
  providers: { anthropic: { configured, models: ['synthetic-model'], default_model: 'synthetic-model' } },
})
function setupRole(client = true) {
  const auth = useAuthStore()
  auth.user = { role: { type: client ? 'client' : 'staff' }, is_superadmin: false } as User
  auth.permissions = { purchase_invoices: 2, 'purchase_invoices.create': 2, 'purchase_invoices.extract': 2 }
  useSupplierStore().setAvailable([{ id: 1 }, { id: 2 }] as SupplierBrief[], 1)
  return auth
}
function setupCash() {
  const auth = setupRole(false)
  Object.assign(auth.permissions, {
    cash: 2, 'cash.document.write': 2, 'purchase_invoices.transition': 2,
    documents: 2, 'documents.upload': 2, 'documents.move': 2,
  })
}
async function mountPage() {
  const w = mount(AiImport, { global: { stubs: { RouterLink: true, ExtractionReviewModal: true,
    CashIntakeModal: { name: 'CashIntakeModal', props: ['invoiceIds', 'automatic', 'source'], template: '<div />' },
    Modal: { template: '<div><slot /><slot name="footer" /></div>' } } } })
  await flushPromises()
  return w
}
async function pickFiles(w: Awaited<ReturnType<typeof mountPage>>, names: string[]) {
  const input = w.get('input[type="file"]')
  Object.defineProperty(input.element, 'files', { value: names.map(name => new File(['synthetic'], name, { type: 'application/pdf' })), configurable: true })
  await input.trigger('change')
}

describe('klientský AI import přijatých faktur', () => {
  beforeEach(() => {
    localStorage.clear()
    currentRoute.value = { query: {} }
    m.settings.mockReset().mockResolvedValue({ mode: 'invoice', settle_invoices: false })
    setActivePinia(createPinia())
    m.status.mockReset().mockResolvedValue(status())
    m.extract.mockReset()
    m.plan.mockReset()
    m.extractParts.mockReset()
    m.batches.mockReset().mockResolvedValue([])
  })

  it.each([
    ['povolený', true, true, true],
    ['zakázaný', false, true, false],
    ['bez klíče', true, false, false],
  ])('%s import zobrazí odpovídající dostupnost bez odkazu do administrace', async (_label, enabled, configured, visible) => {
    setupRole()
    m.status.mockResolvedValue(status(enabled, configured))
    const w = await mountPage()
    expect(w.find('[data-test="ai-extraction-upload"]').exists()).toBe(visible)
    expect(w.find('[data-test="client-ai-unavailable"]').exists()).toBe(!visible)
    expect(w.find('[to="/admin/integrations?tab=ai"]').exists()).toBe(false)
    w.unmount()
  })

  it.each(['purchase_invoices', 'purchase_invoices.create', 'purchase_invoices.extract'] as const)('bez práva %s nenabídne upload', async permission => {
    setupRole().permissions[permission] = 1
    const w = await mountPage()
    expect(w.find('input[type="file"]').exists()).toBe(false)
    w.unmount()
  })

  it('účetní používá import i bez klientského přepínače', async () => {
    setupRole(false)
    m.status.mockResolvedValue(status(false))
    const w = await mountPage()
    expect(w.find('[data-test="ai-extraction-upload"]').exists()).toBe(true)
    w.unmount()
  })

  it('po vytěžení otevře kontrolu i u konceptu bez varování', async () => {
    setupRole()
    m.extract.mockResolvedValue({ ok: true, purchase_invoice_id: 17, source: 'ai', document_kind: 'invoice' })
    const w = await mountPage()
    await pickFiles(w, ['synthetic.pdf'])
    await w.findAll('button').find(b => b.text().includes('integrations.ai.run_extract'))!.trigger('click')
    await flushPromises()
    const review = w.getComponent({ name: 'ExtractionReviewModal' })
    expect(review.props('invoiceIds')).toEqual([17])
    expect(review.props('onlyFlagged')).toBe(false)
    w.unmount()
  })

  it('tabulku dodávky nepošle do AI a odkáže na příjem dodávky ze souboru', async () => {
    const auth = setupRole(false)
    auth.permissions = { ...auth.permissions, stock: 2, 'stock.documents.write': 2 }
    const w = await mountPage()
    expect(w.find('[data-test="ai-spreadsheet-hint"]').exists()).toBe(false)
    await pickFiles(w, ['dodavka.xlsx'])
    await flushPromises()
    const hint = w.get('[data-test="ai-spreadsheet-hint"]')
    expect(hint.find('[to="/stock/documents?receipt_import=1"]').exists()).toBe(true)
    expect(w.text()).not.toContain('dodavka.xlsx')
    await pickFiles(w, ['synthetic.pdf'])
    await flushPromises()
    expect(w.find('[data-test="ai-spreadsheet-hint"]').exists()).toBe(false)
    expect(w.text()).toContain('synthetic.pdf')
    w.unmount()
  })

  it('odděluje vícedokladový PDF import a kontroluje rozsahy před vytěžením', async () => {
    setupRole(false)
    const w = await mountPage()
    await pickFiles(w, ['synthetic-single.pdf'])
    expect(w.get('[data-testid="ai-split-pdf"]').attributes('disabled')).toBeDefined()
    const input = w.get('[data-testid="ai-split-file"]')
    const file = new File(['synthetic'], 'synthetic-bundle.pdf', { type: 'application/pdf' })
    Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
    await input.trigger('change')
    await w.get('[data-test="ai-split-without-items"] input').setValue(true)
    expect(m.plan).not.toHaveBeenCalled()
    expect(m.extract).not.toHaveBeenCalled()
    m.plan.mockResolvedValueOnce({ page_count: 4, ranges: ['1-4'], uncertain: true, splittable: true })
    m.plan.mockResolvedValueOnce({ page_count: 4, ranges: ['1', '2-4'], uncertain: false, splittable: true })
    await w.get('[data-testid="ai-split-pdf"]').trigger('click')
    await flushPromises()
    expect(m.plan).toHaveBeenCalledExactlyOnceWith(file, false, undefined)
    expect(w.get('[data-testid="pdf-split-confirm"]').attributes('disabled')).toBeDefined()
    await w.get('[data-testid="pdf-split-suggest"]').trigger('click')
    await flushPromises()
    expect(m.plan).toHaveBeenLastCalledWith(file, true, undefined)
    const ranges = w.get<HTMLTextAreaElement>('[data-testid="pdf-split-ranges"]')
    expect(ranges.element.value).toBe('1, 2-4')
    await ranges.setValue('1-2, 4')
    expect(w.get('[data-testid="pdf-split-confirm"]').attributes('disabled')).toBeDefined()
    await ranges.setValue('1–2, 3-4')
    m.extractParts.mockResolvedValue({ pdf_parts: [
      { range: '1-2', purchase_invoice_id: 18 },
      { range: '3-4', error: 'synthetic failure' },
    ] })
    await w.get('[data-testid="pdf-split-confirm"]').trigger('click')
    await flushPromises()
    expect(m.extractParts).toHaveBeenCalledExactlyOnceWith(file, undefined, expect.any(String), true, ['1-2', '3-4'], false)
    expect(m.extract).not.toHaveBeenCalled()
    expect(w.get('[data-test="ai-extraction-upload"]').text()).toContain('synthetic-single.pdf')
    expect(w.get('[data-testid="pdf-split-results"]').text()).toContain('synthetic failure')
    expect(w.getComponent({ name: 'ExtractionReviewModal' }).props('invoiceIds')).toEqual([18])
    w.unmount()
  })

  it('po AI návrhu obnoví klientský limit a při jeho vyčerpání nepovolí vytěžení', async () => {
    setupRole()
    m.status.mockResolvedValueOnce(status())
    m.status.mockResolvedValue({ ...status(), client_ai_extraction_usage: { period: '2026-10', limit: 100, used: 100, remaining: 0 } })
    m.plan.mockResolvedValueOnce({ page_count: 2, ranges: ['1-2'], uncertain: true, splittable: true })
    m.plan.mockResolvedValueOnce({ page_count: 2, ranges: ['1', '2'], uncertain: false, splittable: true })
    const w = await mountPage()
    const input = w.get('[data-testid="ai-split-file"]')
    Object.defineProperty(input.element, 'files', {
      value: [new File(['synthetic'], 'synthetic-bundle.pdf', { type: 'application/pdf' })],
      configurable: true,
    })
    await input.trigger('change')
    await w.get('[data-testid="ai-split-pdf"]').trigger('click')
    await flushPromises()
    expect(m.status).toHaveBeenCalledTimes(1)
    await w.get('[data-testid="pdf-split-suggest"]').trigger('click')
    await flushPromises()
    expect(m.status).toHaveBeenCalledTimes(2)
    const confirm = w.get('[data-testid="pdf-split-confirm"]')
    expect(confirm.attributes('disabled')).toBeDefined()
    await confirm.trigger('click')
    expect(m.extractParts).not.toHaveBeenCalled()
    w.unmount()
  })

  it('klient vidí čerpání a používá model firmy bez možnosti override', async () => {
    setupRole()
    m.extract.mockResolvedValue({ ok: true, purchase_invoice_id: 17, source: 'ai' })
    const w = await mountPage()
    expect(w.get('[data-test="client-ai-usage"]').text()).toContain('\"remaining\":100')
    expect(w.find('[data-test="ai-model-override"]').exists()).toBe(false)
    await pickFiles(w, ['synthetic.pdf'])
    await w.findAll('button').find(b => b.text().includes('integrations.ai.run_extract'))!.trigger('click')
    await flushPromises()
    expect(m.extract).toHaveBeenCalledWith(expect.any(File), undefined, expect.any(String), false, false)
    expect(m.status).toHaveBeenCalledTimes(2)
    w.unmount()
  })

  it('výchozí import je bez pokladny a přechod na účtenky nepřenese vybrané faktury', async () => {
    setupCash()
    const w = await mountPage()
    expect(w.get('h1').text()).toBe('integrations.ai.import_title')
    expect(w.find('[data-test="cash-review"]').exists()).toBe(false)
    await pickFiles(w, ['synthetic-batch-42.pdf'])
    expect(w.text()).toContain('synthetic-batch-42.pdf')
    currentRoute.value = { query: { cash: '1' } }
    await flushPromises()
    expect(w.get('h1').text()).toBe('cash_intake.import_title')
    expect(w.text()).not.toContain('synthetic-batch-42.pdf')
    expect(w.find('[data-test="cash-review"]').exists()).toBe(false)
    w.unmount()
  })

  it('přímý vstup z pokladny vyžaduje kontrolu i při firemní automatice', async () => {
    setupCash()
    currentRoute.value = { query: { cash: '1' } }
    m.settings.mockResolvedValue({ mode: 'auto', auto_issue: true, cash_register_id: 8 })
    m.extract.mockResolvedValue({ ok: true, purchase_invoice_id: 12, source: 'ai' })
    const w = await mountPage()
    expect(w.find('[data-test="cash-auto"]').exists()).toBe(false)
    await pickFiles(w, ['receipt.pdf'])
    await w.findAll('button').find(b => b.text() === 'cash_intake.extract')!.trigger('click')
    await flushPromises()
    expect(w.getComponent({ name: 'CashIntakeModal' }).props()).toMatchObject({ automatic: false, invoiceIds: [12], source: 'cash' })
    w.unmount()
  })

  it('ve smíšeném režimu lze omezit dávku jen na faktury', async () => {
    setupCash()
    m.settings.mockResolvedValue({ mode: 'auto', auto_issue: true, cash_register_id: 8 })
    m.extract.mockResolvedValue({ ok: true, purchase_invoice_id: 12, source: 'ai' })
    const w = await mountPage()
    expect(w.get('h1').text()).toBe('integrations.ai.import_title')
    await w.get('[data-test="cash-review"]').setValue('false')
    expect(w.find('[data-test="cash-auto"]').exists()).toBe(false)
    await pickFiles(w, ['invoice.pdf'])
    await w.findAll('button').find(b => b.text().includes('integrations.ai.run_extract'))!.trigger('click')
    await flushPromises()
    expect(m.extract).toHaveBeenCalledWith(expect.any(File), undefined, expect.any(String), false, false)
    expect(w.findComponent({ name: 'CashIntakeModal' }).exists()).toBe(false)
    w.unmount()
  })

  it('dávka pro pokladnu ponechá koncepty a automatiku povolí jen novým dokladům v aktuální firmě', async () => {
    setupCash()
    m.settings.mockResolvedValue({ mode: 'auto', auto_issue: true, cash_register_id: 8 })
    m.extract.mockResolvedValueOnce({ ok: true, purchase_invoice_id: 11, source: 'ai' })
      .mockResolvedValueOnce({ ok: true, purchase_invoice_id: 12, source: 'ai', duplicate: true, cash_document_id: 92 })
      .mockResolvedValueOnce({ ok: true, purchase_invoice_id: 13, source: 'ai', target_supplier_id: 2 })
    const w = await mountPage()
    expect(w.get('[data-test="cash-auto"]').element).toHaveProperty('checked', true)
    await pickFiles(w, ['cash1.pdf', 'cash2.pdf', 'cash3.pdf'])
    await w.findAll('button').find(b => b.text().includes('integrations.ai.batch_run'))!.trigger('click')
    await flushPromises()
    expect(m.extract).toHaveBeenCalledTimes(3)
    expect(m.extract).toHaveBeenCalledWith(expect.any(File), undefined, expect.any(String), false, true)
    const modal = w.getComponent({ name: 'CashIntakeModal' })
    expect(modal.props()).toMatchObject({ automatic: true, invoiceIds: [11], source: 'import' })
    expect(w.text()).toContain('cash_intake.batch_summary{"ok":2,"duplicates":1,"failed":0}')
    expect(w.html()).not.toContain('/purchase-invoices/12')
    modal.vm.$emit('close')
    await flushPromises()
    await w.findAll('button').find(b => b.text().includes('purchase_invoice.extraction_review.open_count'))!.trigger('click')
    await flushPromises()
    expect(w.getComponent({ name: 'CashIntakeModal' }).props('automatic')).toBe(false)
    w.unmount()
  })

  it('volba Načíst bez položek se předá do vytěžení', async () => {
    setupRole(false)
    m.extract.mockResolvedValue({ ok: true })
    const w = await mountPage()
    await w.get('[data-test="ai-without-items"] input').setValue(true)
    await pickFiles(w, ['synthetic.pdf'])
    await w.findAll('button').find(b => b.text().includes('integrations.ai.run_extract'))!.trigger('click')
    await flushPromises()
    expect(m.extract).toHaveBeenCalledWith(expect.any(File), undefined, expect.any(String), true, false)
    w.unmount()
  })

  it('účetní může pro import změnit model a klientský limit ho neblokuje', async () => {
    setupRole(false)
    m.status.mockResolvedValue({ ...status(), client_ai_extraction_usage: { period: '2026-10', limit: 0, used: 0, remaining: 0 } })
    m.extract.mockResolvedValue({ ok: true })
    const w = await mountPage()
    await w.get('[data-test="ai-model-override"] select').setValue('synthetic-model')
    await pickFiles(w, ['synthetic.pdf'])
    await w.findAll('button').find(b => b.text().includes('integrations.ai.run_extract'))!.trigger('click')
    await flushPromises()
    expect(m.extract).toHaveBeenCalledWith(expect.any(File), 'synthetic-model', expect.any(String), false, false)
    expect(w.find('[data-test="client-ai-limit-reached"]').exists()).toBe(false)
    w.unmount()
  })

  it.each([0, 100])('vyčerpaný limit %s blokuje spuštění před uploadem', async limit => {
    setupRole()
    m.status.mockResolvedValue({ ...status(), client_ai_extraction_usage: { period: '2026-10', limit, used: limit, remaining: 0 } })
    const w = await mountPage()
    expect(w.get('[data-test="client-ai-limit-reached"]').text()).toContain('aiGateway.client_extraction_limit_reached')
    expect(w.get('input[type="file"]').attributes('disabled')).toBeDefined()
    await pickFiles(w, ['synthetic.pdf'])
    const run = w.findAll('button').find(b => b.text().includes('integrations.ai.run_extract'))!
    expect(run.attributes('disabled')).toBeDefined()
    await run.trigger('click')
    expect(m.extract).not.toHaveBeenCalled()
    w.unmount()
  })

  it.each(['success', 'error', 'duplicate'])('po pokusu (%s) aktualizuje čerpání a zastaví dávku na limitu', async outcome => {
    setupRole()
    m.status.mockResolvedValueOnce({ ...status(), client_ai_extraction_usage: { period: '2026-10', limit: 1, used: 0, remaining: 1 } })
    m.status.mockResolvedValue({ ...status(), client_ai_extraction_usage: { period: '2026-10', limit: 1, used: 1, remaining: 0 } })
    if (outcome === 'error') m.extract.mockRejectedValue({ response: { data: { error: { code: 'extraction_failed', message: 'synthetic' } } } })
    else m.extract.mockResolvedValue({ ok: true, purchase_invoice_id: 17, duplicate: outcome === 'duplicate', source: 'ai' })
    const w = await mountPage()
    await pickFiles(w, ['synthetic-a.pdf', 'synthetic-b.pdf'])
    await w.findAll('button').find(b => b.text().includes('integrations.ai.batch_run'))!.trigger('click')
    await flushPromises()
    expect(m.extract).toHaveBeenCalledTimes(1)
    expect(m.status.mock.calls.length).toBeGreaterThan(1)
    expect(w.find('[data-test="client-ai-limit-reached"]').exists()).toBe(true)
    w.unmount()
  })

  it('serverové vyčerpání limitu zastaví dávku i při zastaralém lokálním čerpání', async () => {
    setupRole()
    m.extract.mockRejectedValue({ response: { status: 429, data: { error: { code: 'client_ai_extraction_limit_reached', message: 'synthetic' } } } })
    const w = await mountPage()
    await pickFiles(w, ['synthetic-a.pdf', 'synthetic-b.pdf'])
    await w.findAll('button').find(b => b.text().includes('integrations.ai.batch_run'))!.trigger('click')
    await flushPromises()
    expect(m.extract).toHaveBeenCalledTimes(1)
    expect(w.find('[data-test="client-ai-limit-reached"]').exists()).toBe(true)
    useSupplierStore().setSupplier(2)
    await flushPromises()
    expect(w.find('[data-test="client-ai-limit-reached"]').exists()).toBe(false)
    w.unmount()
  })

  it.each(['error', 'duplicate', 'limit'])('po jednotlivém uploadu (%s) aktualizuje měsíční čerpání', async outcome => {
    setupRole()
    m.status.mockResolvedValueOnce(status())
    m.status.mockResolvedValue({ ...status(), client_ai_extraction_usage: { period: '2026-10', limit: 100, used: 1, remaining: 99 } })
    if (outcome === 'duplicate') m.extract.mockResolvedValue({ ok: true, duplicate: true, purchase_invoice_id: 17 })
    else m.extract.mockRejectedValue({ response: { data: { error: { code: outcome === 'limit' ? 'client_ai_extraction_limit_reached' : 'extraction_failed', message: 'synthetic' } } } })
    const w = await mountPage()
    await pickFiles(w, ['synthetic.pdf'])
    await w.findAll('button').find(b => b.text().includes('integrations.ai.run_extract'))!.trigger('click')
    await flushPromises()
    expect(m.status).toHaveBeenCalledTimes(2)
    expect(w.get('[data-test="client-ai-usage"]').text()).toContain('"remaining":99')
    expect(w.find('[data-test="client-ai-limit-reached"]').exists()).toBe(outcome === 'limit')
    w.unmount()
  })

  it('opožděná aktualizace čerpání po uploadu neovlivní novou firmu', async () => {
    setupRole()
    let finish!: (value: AiExtractionStatus) => void
    m.status.mockResolvedValueOnce(status())
    m.status.mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
    m.status.mockResolvedValue(status())
    m.extract.mockResolvedValue({ ok: true })
    const w = await mountPage()
    await pickFiles(w, ['synthetic.pdf'])
    await w.findAll('button').find(b => b.text().includes('integrations.ai.run_extract'))!.trigger('click')
    await flushPromises()
    useSupplierStore().setSupplier(2)
    await flushPromises()
    finish({ ...status(), client_ai_extraction_usage: { period: '2026-10', limit: 1, used: 1, remaining: 0 } })
    await flushPromises()
    expect(w.find('[data-test="client-ai-limit-reached"]').exists()).toBe(false)
    expect(w.get('[data-test="client-ai-usage"]').text()).toContain('"remaining":100')
    w.unmount()
  })

  it('opožděná konfigurace původní firmy nezpřístupní upload v nové firmě', async () => {
    setupRole()
    let finish!: (value: AiExtractionStatus) => void
    m.status.mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
    m.status.mockResolvedValue(status(false))
    const w = await mountPage()
    useSupplierStore().setSupplier(2)
    await flushPromises()
    finish(status())
    await flushPromises()
    expect(w.find('[data-test="ai-extraction-upload"]').exists()).toBe(false)
    expect(w.find('[data-test="client-ai-unavailable"]').exists()).toBe(true)
    w.unmount()
  })

  it('při přepnutí firmy zahodí opožděný výsledek a nepokračuje v původní dávce', async () => {
    setupRole()
    let finish!: (value: unknown) => void
    m.extract.mockImplementation(() => new Promise(resolve => { finish = resolve }))
    const w = await mountPage()
    await pickFiles(w, ['synthetic-a.pdf', 'synthetic-b.pdf'])
    await w.findAll('button').find(b => b.text().includes('integrations.ai.batch_run'))!.trigger('click')
    expect(m.extract).toHaveBeenCalledTimes(1)
    useSupplierStore().setSupplier(2)
    await flushPromises()
    finish({ ok: true, purchase_invoice_id: 17, source: 'ai' })
    await flushPromises()
    expect(m.extract).toHaveBeenCalledTimes(1)
    expect(w.findComponent({ name: 'ExtractionReviewModal' }).exists()).toBe(false)
    expect(w.text()).not.toContain('synthetic-a.pdf')
    w.unmount()
  })

  it('fotku z mobilní nabídky Nákup převezme, nechá oříznout a rovnou vytěží', async () => {
    setupRole(false)
    m.extract.mockResolvedValue({ ok: true, purchase_invoice_id: 21, source: 'ai', document_kind: 'invoice' })
    const photo = new File(['synthetic'], 'snapshot.jpg', { type: 'image/jpeg' })
    const takePurchaseCapture = vi.fn().mockReturnValueOnce(photo)
    const w = mount(AiImport, { global: {
      provide: { [windowContextKey as symbol]: { takePurchaseCapture } },
      stubs: { RouterLink: true, ExtractionReviewModal: true, PhotoCropDialog: true },
    } })
    await flushPromises()
    expect(takePurchaseCapture).toHaveBeenCalledTimes(1)
    const crop = w.getComponent({ name: 'PhotoCropDialog' })
    expect((crop.props('file') as File).name).toBe('snapshot.jpg')
    const cropped = new File(['synthetic-cropped'], 'snapshot-cropped.jpg', { type: 'image/jpeg' })
    crop.vm.$emit('done', cropped)
    await flushPromises()
    expect(m.extract).toHaveBeenCalledTimes(1)
    expect((m.extract.mock.calls[0][0] as File).name).toBe('snapshot-cropped.jpg')
    w.unmount()
  })

  it.each([
    [true, status(false), 'aiGateway.client_extraction_unavailable'],
    [false, status(true, false), 'aiGateway.not_configured_body'],
  ])('bez dostupného vytěžení zobrazí fotku a důvod (klient: %s)', async (client, config, reason) => {
    setupRole(client)
    m.status.mockResolvedValue(config)
    const original = new File(['synthetic'], 'snapshot.jpg', { type: 'image/jpeg' })
    const takePurchaseCapture = vi.fn().mockReturnValueOnce(original)
    const w = mount(AiImport, { global: {
      provide: { [windowContextKey as symbol]: { takePurchaseCapture } },
      stubs: { RouterLink: true, ExtractionReviewModal: true, PhotoCropDialog: true },
    } })
    await flushPromises()
    expect(takePurchaseCapture).toHaveBeenCalledTimes(1)
    const crop = w.getComponent({ name: 'PhotoCropDialog' })
    expect(crop.props('file')).toBe(original)
    expect(crop.props('previewOnlyReason')).toBe(reason)
    crop.vm.$emit('done', original)
    await flushPromises()
    expect(m.extract).not.toHaveBeenCalled()
    w.unmount()
  })
})
