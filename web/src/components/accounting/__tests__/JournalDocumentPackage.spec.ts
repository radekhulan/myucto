import { reactive } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const m = vi.hoisted(() => ({
  start: vi.fn(),
  jobs: vi.fn(),
  job: vi.fn(),
  cancel: vi.fn(),
  remove: vi.fn(),
  toast: { success: vi.fn(), warning: vi.fn(), error: vi.fn() },
  security: null as unknown as { privacyCurtain: boolean },
}))

vi.mock('@/api/accounting', () => ({
  accountingApi: {
    journalDocumentPackageStart: m.start,
    journalDocumentPackageJobs: m.jobs,
    journalDocumentPackageJob: m.job,
    journalDocumentPackageCancel: m.cancel,
    journalDocumentPackageDelete: m.remove,
    journalDocumentPackageDownloadUrl: (id: number) => `/download/${id}`,
  },
}))
vi.mock('@/stores/sessionSecurity', () => ({ useSessionSecurityStore: () => m.security }))
vi.mock('@/composables/useToast', () => ({ useToast: () => m.toast }))
vi.mock('@/composables/useFormat', () => ({ formatDate: (v: string) => v, formatDateTime: (v: string) => v }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, p?: Record<string, unknown>) => (p ? `${key} ${JSON.stringify(p)}` : key) }) }))

import JournalDocumentPackage from '../JournalDocumentPackage.vue'
import type { JournalDocumentPackageJob } from '@/api/accounting'

function job(changes: Partial<JournalDocumentPackageJob> = {}): JournalDocumentPackageJob {
  return {
    id: 7, status: 'completed', total_items: 3, processed: 3, created_count: 4, failed_count: 0,
    current_step: null, last_error: null, cancel_requested: false, result_name: 'podklady.zip', result_size: 2048,
    created_at: '2099-01-10 10:00:00', finished_at: '2099-01-10 10:01:00', expires_at: '2099-01-17 10:01:00',
    date_from: '2099-01-01', date_to: '2099-12-31', include_accounting_document: false, include_payments: false,
    merged_pdf: false, merging_pdf: false, merged_pdf_error: null,
    line_account_from: '5', line_account_to: '5', other_filters: [], download_error: null, ...changes,
  }
}

const PARAMS = { date_from: '2099-01-01', line_account_from: '5', line_account_to: '5' }

function mountPackage(buildParams: () => Record<string, unknown> | null = () => PARAMS) {
  return mount(JournalDocumentPackage, { props: { buildParams, idPrefix: 'p' } })
}

describe('JournalDocumentPackage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.useFakeTimers()
    m.security = reactive({ privacyCurtain: false })
  })
  afterEach(() => vi.useRealTimers())

  it('bez balíčků ukáže prázdný stav', async () => {
    m.jobs.mockResolvedValue([])
    const wrapper = mountPackage()
    await flushPromises()
    expect(wrapper.find('[data-test="document-package-empty"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('spustí balíček se stejným výběrem jako soupiska a účetní doklad je ve výchozím stavu vypnutý', async () => {
    m.jobs.mockResolvedValueOnce([]).mockResolvedValue([job({ status: 'queued', processed: 0 })])
    m.start.mockResolvedValue({ job_id: 7, status: 'queued', documents: 3 })
    const wrapper = mountPackage()
    await flushPromises()
    expect((wrapper.find('[data-test="document-package-accounting-document"]').element as HTMLInputElement).checked).toBe(false)

    await wrapper.find('[data-test="document-package-start"]').trigger('click')
    await flushPromises()
    expect(m.start).toHaveBeenCalledWith(PARAMS, false, false, false)

    // Rozpracovaný balíček: průběh, zrušení a nový start je zablokovaný.
    expect(wrapper.find('[data-test="document-package-cancel"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="document-package-start"]').attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('#356: zdroj v Grantech použije vlastní spuštění a úlohy ze zdroje jsou v seznamu pojmenované', async () => {
    m.jobs.mockResolvedValue([
      job({ id: 1, funding: { basis: 'work', title: 'Synthetic grant', period_from: '2099-01-01', period_to: '2099-12-31' } }),
      job({ id: 2, funding: { basis: 'confirmed', title: 'Synthetic gift', period_from: null, period_to: null } }),
      job({ id: 3, funding: null }), job({ id: 4, download_error: 'framework_changed' }),
    ])
    const launch = vi.fn().mockResolvedValue({ documents: 2 })
    const wrapper = mount(JournalDocumentPackage, { props: { launch, idPrefix: 'p' } })
    await flushPromises()
    const text = wrapper.text()
    expect(text).toContain('accounting.journal.document_package.source_work {"title":"Synthetic grant"} · 2099-01-01 – 2099-12-31')
    expect(text).toContain('accounting.journal.document_package.source_confirmed {"title":"Synthetic gift"}')
    expect(text.split('document_package.source_')).toHaveLength(3)
    expect(text).toContain('accounting.journal.document_package.download_error.framework_changed')
    await wrapper.find('[data-test="document-package-payments"]').setValue(true)
    await wrapper.find('[data-test="document-package-start"]').trigger('click')
    await flushPromises()
    expect(launch).toHaveBeenCalledWith({ include_accounting_document: false, include_payments: true, merged_pdf: false })
    expect(m.start).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('volba dokladů o úhradě je vypnutá, pošle se serveru a úloha ji ukáže', async () => {
    m.jobs.mockResolvedValueOnce([]).mockResolvedValue([job({ include_payments: true })])
    m.start.mockResolvedValue({ job_id: 8, status: 'queued', documents: 1 })
    const wrapper = mountPackage()
    await flushPromises()
    const option = wrapper.find('[data-test="document-package-payments"]')
    expect((option.element as HTMLInputElement).checked).toBe(false)
    expect(wrapper.find('[data-test="document-package-with-payments"]').exists()).toBe(false)
    await option.setValue(true)
    await wrapper.find('[data-test="document-package-start"]').trigger('click')
    await flushPromises()
    expect(m.start).toHaveBeenCalledWith(PARAMS, false, true, false)
    expect(wrapper.find('[data-test="document-package-with-payments"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="document-package-with-ad"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('sloučené PDF je vypnuté, volba se pošle serveru a průběh i výsledek ji ukáže', async () => {
    m.jobs.mockResolvedValueOnce([]).mockResolvedValue([job({ status: 'running', merged_pdf: true, merging_pdf: true })])
    m.start.mockResolvedValue({ job_id: 7, status: 'queued', documents: 1 })
    const wrapper = mountPackage()
    await flushPromises()
    const option = wrapper.find('[data-test="document-package-merged-pdf"]')
    expect((option.element as HTMLInputElement).checked).toBe(false)
    await option.setValue(true)
    await wrapper.find('[data-test="document-package-start"]').trigger('click')
    await flushPromises()
    expect(m.start).toHaveBeenCalledWith(PARAMS, false, false, true)
    expect(wrapper.find('[data-test="document-package-merging-pdf"]').exists()).toBe(true)
    m.jobs.mockResolvedValue([job({ merged_pdf: true })])
    await vi.advanceTimersByTimeAsync(2000)
    await flushPromises()
    expect(wrapper.find('[data-test="document-package-merging-pdf"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="document-package-with-merged-pdf"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('balíček bez sloučeného PDF uvede důvod, ne upozornění na doklady', async () => {
    const failed = { status: 'completed_with_warnings', merged_pdf: true, merged_pdf_error: 'Synthetic reason' } as const
    m.jobs.mockResolvedValueOnce([job({ status: 'running', merged_pdf: true })])
      .mockResolvedValue([job(failed), job({ ...failed, id: 6, failed_count: 2 })])
    const wrapper = mountPackage()
    await flushPromises()
    await vi.advanceTimersByTimeAsync(2000)
    await flushPromises()
    expect(m.toast.warning).toHaveBeenCalledWith('accounting.journal.document_package.done_without_merged_pdf')
    expect(wrapper.findAll('[data-test="document-package-merged-pdf-error"]').map((e) => e.text())).toEqual(['Synthetic reason', 'Synthetic reason'])
    expect(wrapper.text().split('document_package.warnings_notice')).toHaveLength(2)
    expect(wrapper.find('[data-test="document-package-with-merged-pdf"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('volba účetního dokladu se pošle serveru a úloha ji ukáže', async () => {
    m.jobs.mockResolvedValueOnce([]).mockResolvedValue([job({ include_accounting_document: true })])
    m.start.mockResolvedValue({ job_id: 8, status: 'queued', documents: 1 })
    const wrapper = mountPackage()
    await flushPromises()
    await wrapper.find('[data-test="document-package-accounting-document"]').setValue(true)
    await wrapper.find('[data-test="document-package-start"]').trigger('click')
    await flushPromises()
    expect(m.start).toHaveBeenCalledWith(PARAMS, true, false, false)
    expect(wrapper.find('[data-test="document-package-with-ad"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('neplatný výběr (chybí rozsah účtů) úlohu nespustí', async () => {
    m.jobs.mockResolvedValue([])
    const wrapper = mountPackage(() => null)
    await flushPromises()
    await wrapper.find('[data-test="document-package-start"]').trigger('click')
    await flushPromises()
    expect(m.start).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('chybu serveru (limit, prázdný výběr) ukáže v dialogu', async () => {
    m.jobs.mockResolvedValue([])
    m.start.mockRejectedValue({ response: { data: { error: { code: 'too_large', message: 'Balíček je příliš velký.' } } } })
    const wrapper = mountPackage()
    await flushPromises()
    await wrapper.find('[data-test="document-package-start"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-test="document-package-error"]').text()).toContain('Balíček je příliš velký.')
    expect(m.jobs).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('úloha rozpracovaná jinde (409) se po chybě načte a sleduje', async () => {
    m.jobs.mockResolvedValueOnce([]).mockResolvedValue([job({ status: 'running', processed: 1 })])
    m.start.mockRejectedValue({ response: { status: 409, data: { error: { code: 'already_running', message: 'Už běží.' } } } })
    const wrapper = mountPackage()
    await flushPromises()
    await wrapper.find('[data-test="document-package-start"]').trigger('click')
    await flushPromises()
    expect(m.jobs.mock.calls.length).toBeGreaterThanOrEqual(2)
    expect(wrapper.find('[data-test="document-package-cancel"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('sleduje průběh, po dokončení nabídne stažení s expirací a přestane se dotazovat', async () => {
    // Sdílený polling se po zapnutí dotáže hned; hotovo vrátí až dotaz po 2 s.
    m.jobs.mockResolvedValueOnce([job({ status: 'running', processed: 1 })])
      .mockResolvedValueOnce([job({ status: 'running', processed: 2 })]).mockResolvedValue([job()])
    let resolveJob: (value: ReturnType<typeof job>) => void = () => {}
    m.job.mockImplementation(() => new Promise(resolve => { resolveJob = resolve }))
    const open = vi.spyOn(window, 'open')
    const clicked: string[] = []
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
      clicked.push(`${this.getAttribute('href')}|${this.hasAttribute('download')}`)
    })
    const wrapper = mountPackage()
    await flushPromises()
    expect(wrapper.find('[data-test="document-package-download"]').exists()).toBe(false)

    await vi.advanceTimersByTimeAsync(2000)
    await flushPromises()
    expect(m.toast.success).toHaveBeenCalledWith('accounting.journal.document_package.done')
    expect(wrapper.text()).toContain('accounting.journal.document_package.expires')
    await wrapper.find('[data-test="document-package-download"]').trigger('click')
    // Stahuje se až po kontrole stavu, odkazem ke stažení bez nového okna.
    expect(clicked).toEqual([])
    resolveJob(job())
    await flushPromises()
    expect(m.job).toHaveBeenCalledWith(7)
    expect(clicked).toEqual(['/download/7|true'])
    expect(open).not.toHaveBeenCalled()
    expect(document.querySelector('a[href="/download/7"]')).toBeNull()

    const calls = m.jobs.mock.calls.length
    await vi.advanceTimersByTimeAsync(6000)
    expect(m.jobs.mock.calls.length).toBe(calls)
    open.mockRestore()
    click.mockRestore()
    wrapper.unmount()
  })

  it('stažení po změně oprávnění ohlásí důvod v aplikaci a nic nestahuje', async () => {
    m.jobs.mockResolvedValue([job()])
    m.job.mockResolvedValue(job({ download_error: 'access_changed' }))
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    const wrapper = mountPackage()
    await flushPromises()
    await wrapper.find('[data-test="document-package-download"]').trigger('click')
    await flushPromises()
    expect(click).not.toHaveBeenCalled()
    expect(m.toast.error).toHaveBeenCalledWith('accounting.journal.document_package.download_error.access_changed')
    expect(wrapper.find('[data-test="document-package-download-error"]').exists()).toBe(true)
    click.mockRestore()
    wrapper.unmount()
  })

  it('hlásí dokončení s upozorněním i chybu úlohy', async () => {
    m.jobs.mockResolvedValueOnce([job({ id: 1, status: 'running' }), job({ id: 2, status: 'running' })])
      .mockResolvedValue([job({ id: 1, status: 'completed_with_warnings', failed_count: 2 }), job({ id: 2, status: 'failed', last_error: 'Balíček přesáhl limit.' })])
    const wrapper = mountPackage()
    await flushPromises()
    await vi.advanceTimersByTimeAsync(2000)
    await flushPromises()
    expect(m.toast.warning).toHaveBeenCalledWith('accounting.journal.document_package.done_with_warnings')
    expect(m.toast.error).toHaveBeenCalledWith('Balíček přesáhl limit.')
    wrapper.unmount()
  })

  it.each([[false, ''], [true, '_payments']])('upozornění odpovídá volbě dokladů o úhradě (%s)', async (include_payments, suffix) => {
    m.jobs.mockResolvedValueOnce([job({ status: 'running', include_payments })])
      .mockResolvedValue([job({ status: 'completed_with_warnings', failed_count: 2, include_payments })])
    const wrapper = mountPackage()
    await flushPromises()
    await vi.advanceTimersByTimeAsync(2000)
    await flushPromises()
    expect(m.toast.warning).toHaveBeenCalledWith(`accounting.journal.document_package.done_with_warnings${suffix}`)
    expect(wrapper.text()).toContain(`accounting.journal.document_package.warnings_notice${suffix} {"count":2}`)
    wrapper.unmount()
  })

  it('při zamčené relaci ani po zavření dialogu se nedotazuje', async () => {
    m.jobs.mockResolvedValue([job({ status: 'running', processed: 1 })])
    const wrapper = mountPackage()
    await flushPromises()
    m.security.privacyCurtain = true
    await flushPromises()
    const locked = m.jobs.mock.calls.length
    await vi.advanceTimersByTimeAsync(6000)
    expect(m.jobs.mock.calls.length).toBe(locked)

    m.security.privacyCurtain = false
    await flushPromises()
    wrapper.unmount()
    const closed = m.jobs.mock.calls.length
    await vi.advanceTimersByTimeAsync(6000)
    expect(m.jobs.mock.calls.length).toBe(closed)
  })

  it('pomalá odpověď nepustí druhý dotaz souběžně ani nezdvojí hlášku', async () => {
    let resolveSlow: (v: JournalDocumentPackageJob[]) => void = () => {}
    m.jobs.mockResolvedValueOnce([job({ status: 'running', processed: 1 })])
      .mockImplementationOnce(() => new Promise(r => { resolveSlow = r }))
      .mockResolvedValue([job()])
    const wrapper = mountPackage()
    await flushPromises()
    await vi.advanceTimersByTimeAsync(2000)
    const pending = m.jobs.mock.calls.length
    await vi.advanceTimersByTimeAsync(5000)
    expect(m.jobs.mock.calls.length).toBe(pending)
    resolveSlow([job()])
    await flushPromises()
    expect(m.toast.success).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('dlouhý popis výběru se zalamuje ve vlastním sloupci a akce zůstanou pohromadě vedle něj', async () => {
    m.jobs.mockResolvedValue([job({ include_accounting_document: true, other_filters: ['dimension_value_id', 'reversal'] })])
    const wrapper = mountPackage()
    await flushPromises()
    const info = wrapper.get('[data-test="document-package-job-info"]')
    const actions = wrapper.get('[data-test="document-package-job-actions"]')
    expect(info.find('[data-test="document-package-selection"]').exists()).toBe(true)
    expect(info.find('[data-test="document-package-with-ad"]').exists()).toBe(true)
    expect(info.find('[data-test="document-package-download"]').exists()).toBe(false)
    expect(actions.find('[data-test="document-package-download"]').exists()).toBe(true)
    expect(actions.find('[data-test="document-package-delete"]').exists()).toBe(true)
    // Levý sloupec má minimální šířku a řádek se láme podle své šířky (úzký panel), ne podle breakpointu okna.
    expect(info.classes()).toEqual(expect.arrayContaining(['min-w-0', 'grow', 'basis-64']))
    expect(info.element.parentElement?.className ?? '').not.toMatch(/(sm|md|lg):flex-nowrap/)
    expect(actions.classes()).toEqual(expect.arrayContaining(['shrink-0', 'flex-wrap']))
    wrapper.unmount()
  })

  it('popisek rozliší rozsah účtů a další filtry', async () => {
    m.jobs.mockResolvedValue([job({ date_from: null, date_to: null, other_filters: ['dimension_value_id'] })])
    const wrapper = mountPackage()
    await flushPromises()
    const text = wrapper.get('[data-test="document-package-selection"]').text()
    expect(text).toContain('accounting.journal.document_package.whole_journal')
    expect(text).toContain('accounting.journal.document_package.accounts')
    expect(text).toContain('accounting.journal.document_package.more_filters')
    wrapper.unmount()
  })

  it('rozpracovaný balíček jde zrušit, hotový smazat jen po potvrzení', async () => {
    m.jobs.mockResolvedValueOnce([job({ status: 'running', processed: 1 })])
      .mockResolvedValueOnce([job({ status: 'running', processed: 1 })]).mockResolvedValue([job({ id: 9 })])
    m.cancel.mockResolvedValue({ ok: true, cancel_requested: true })
    m.remove.mockResolvedValue({ ok: true, deleted: true })
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false)
    const wrapper = mountPackage()
    await flushPromises()
    await wrapper.find('[data-test="document-package-cancel"]').trigger('click')
    await flushPromises()
    expect(m.cancel).toHaveBeenCalledWith(7)

    await wrapper.find('[data-test="document-package-delete"]').trigger('click')
    await flushPromises()
    expect(m.remove).not.toHaveBeenCalled()
    confirm.mockReturnValue(true)
    await wrapper.find('[data-test="document-package-delete"]').trigger('click')
    await flushPromises()
    expect(m.remove).toHaveBeenCalledWith(9)
    confirm.mockRestore()
    wrapper.unmount()
  })
})
