import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({
  routeQuery: {} as Record<string, string | string[]>,
  routerReplace: vi.fn(),
  routerPush: vi.fn(),
  canWritePayrollSettings: false,
  listDocuments: vi.fn(),
  listAnnualDocuments: vi.fn(),
  peoplePage: vi.fn(),
  peopleOptions: vi.fn(),
  person: vi.fn(),
  downloadDocumentById: vi.fn(),
  generatePayrollSheet: vi.fn(),
  generateTaxCertificate: vi.fn(),
  generateMonthlyBundle: vi.fn(),
  generateDocumentBatch: vi.fn(),
  documentBatch: vi.fn(),
  documentBatchItems: vi.fn(),
  runDocumentBatch: vi.fn(),
  retryDocumentBatchItem: vi.fn(),
  enqueueAnnualDocumentBatch: vi.fn(),
  annualDocumentBatch: vi.fn(),
  unresolvedAnnualDocumentBatches: vi.fn(),
  annualDocumentBatchItems: vi.fn(),
  retryAnnualDocumentBatchItem: vi.fn(),
  startPeriodExport: vi.fn(),
  periodExportJob: vi.fn(),
  runPeriodExportJob: vi.fn(),
  downloadPeriodExportFile: vi.fn(),
  downloadDocument: vi.fn(),
  documentSecureLinks: vi.fn(),
  sendDocumentSecureLink: vi.fn(),
  revokeDocumentSecureLink: vi.fn(),
  sendRevisionPayslips: vi.fn(),
  toastSuccess: vi.fn(),
  toastError: vi.fn(),
  toastWarning: vi.fn(),
}))

// Stránka čte předvýběr z adresy (odkaz z karty zaměstnance), takže potřebuje
// router. Originál se rozprostře, ať zůstanou i ostatní exporty (RouterLink).
vi.mock('vue-router', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-router')>()),
  useRoute: () => ({ query: m.routeQuery }),
  useRouter: () => ({ replace: m.routerReplace, push: m.routerPush }),
  // Stránka odkazuje na mzdové běhy. Bez routeru by `RouterLink` sáhl na
  // neexistující `router.resolve`, takže se nahrazuje kotvou s cílem v atributu.
  RouterLink: {
    props: ['to'],
    template: '<a :data-to="JSON.stringify(to)"><slot /></a>',
  },
}))

vi.mock('@/api/payroll', () => ({
  payrollApi: {
    listDocuments: m.listDocuments,
    listAnnualDocuments: m.listAnnualDocuments,
    peoplePage: m.peoplePage,
    peopleOptions: m.peopleOptions,
    person: m.person,
    downloadDocumentById: m.downloadDocumentById,
    generatePayrollSheet: m.generatePayrollSheet,
    generateTaxCertificate: m.generateTaxCertificate,
    generateMonthlyBundle: m.generateMonthlyBundle,
    generateDocumentBatch: m.generateDocumentBatch,
    documentBatch: m.documentBatch,
    documentBatchItems: m.documentBatchItems,
    runDocumentBatch: m.runDocumentBatch,
    retryDocumentBatchItem: m.retryDocumentBatchItem,
    enqueueAnnualDocumentBatch: m.enqueueAnnualDocumentBatch,
    annualDocumentBatch: m.annualDocumentBatch,
    unresolvedAnnualDocumentBatches: m.unresolvedAnnualDocumentBatches,
    annualDocumentBatchItems: m.annualDocumentBatchItems,
    retryAnnualDocumentBatchItem: m.retryAnnualDocumentBatchItem,
    startPeriodExport: m.startPeriodExport,
    periodExportJob: m.periodExportJob,
    runPeriodExportJob: m.runPeriodExportJob,
    downloadPeriodExportFile: m.downloadPeriodExportFile,
    downloadDocument: m.downloadDocument,
    documentSecureLinks: m.documentSecureLinks,
    sendDocumentSecureLink: m.sendDocumentSecureLink,
    revokeDocumentSecureLink: m.revokeDocumentSecureLink,
    sendRevisionPayslips: m.sendRevisionPayslips,
  },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    canWrite: (permission: string) => permission === 'payroll.documents'
      || (permission === 'payroll.settings' && m.canWritePayrollSettings),
  }),
}))

vi.mock('@/composables/useToast', () => ({
  useToast: () => ({ success: m.toastSuccess, error: m.toastError, warning: m.toastWarning }),
}))

// `useTablePrefs` táhne @/i18n, které volá skutečné `createI18n` — továrna
// proto musí původní modul rozprostřít, ne nahradit.
vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ locale: { value: 'cs' },
    t: (key: string, params?: Record<string, unknown>) =>
      key === 'payroll.people.exit_documents.blockers.weekly_hours_evidence_missing'
        ? 'Chybí doložená týdenní pracovní doba.'
        : params ? `${key}:${JSON.stringify(params)}` : key,
    te: (key: string) => key
      === 'payroll.people.exit_documents.blockers.weekly_hours_evidence_missing',
  }),
}))

// Preference tabulek jdou přes Pinii a API; v testu stačí prázdné výchozí.
vi.mock('@/composables/useUserPrefs', async () => {
  const { computed } = await import('vue')
  return {
    ensurePrefsLoaded: () => Promise.resolve(),
    getPagePrefs: () => computed(() => ({})),
    patchPagePrefs: () => {},
  }
})

import PayrollDocuments from '@/pages/payroll/PayrollDocuments.vue'

function deferred<T>(): {
  promise: Promise<T>
  resolve: (value: T) => void
} {
  let resolve!: (value: T) => void
  const promise = new Promise<T>((resolver) => {
    resolve = resolver
  })
  return { promise, resolve }
}

/** Job měsíčního archivu tak, jak ho vrací `/payroll/exports/...`. */
function exportJobFixture(
  status: string,
  progress?: Record<string, unknown>,
): Record<string, unknown> {
  return {
    id: 81,
    scope: 'monthly',
    period_start: '2026-07-01',
    period_end: '2026-07-31',
    status,
    attempt_count: 1,
    available_at: '2026-08-03 12:00:00',
    export_id: status === 'completed' ? 91 : null,
    last_error_code: null,
    last_error_message: null,
    created_at: '2026-08-03 12:00:00',
    started_at: '2026-08-03 12:00:00',
    completed_at: status === 'completed' ? '2026-08-03 12:00:01' : null,
    progress: progress ?? {
      planned: false,
      total: null,
      completed: 0,
      failed: 0,
      pending: 0,
      current_part_kind: null,
    },
  }
}

describe('PayrollDocuments', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    m.routeQuery = {}
    m.canWritePayrollSettings = false
    m.listDocuments.mockResolvedValue({
      period: '2026-07',
      revisions: [{
        run_id: 11,
        revision_id: 12,
        revision_no: 2,
        status: 'approved',
        office_id: null,
        office_name: 'Praha',
      }],
      items: [
        {
          id: 21,
          run_id: 11,
          revision_id: 12,
          revision_no: 2,
          employee_id: 31,
          employee_name: 'Testovací Zaměstnanec',
          office_name: 'Praha',
          document_kind: 'payslip',
          document_revision_no: 1,
          mime_type: 'application/pdf',
          suggested_filename: 'vyplatni-paska-2026-07-abcdef123456.pdf',
          file_sha256: 'a'.repeat(64),
          size_bytes: 4567,
          created_at: '2026-08-01 08:00:00',
        },
        {
          id: 22,
          run_id: 11,
          revision_id: 12,
          revision_no: 2,
          employee_id: null,
          employee_name: null,
          office_name: 'Praha',
          document_kind: 'monthly_bundle',
          document_revision_no: 2,
          mime_type: 'application/zip',
          suggested_filename: 'mzdovy-balicek-2026-07-bcdef1234567.zip',
          file_sha256: 'b'.repeat(64),
          size_bytes: 9876,
          created_at: '2026-08-01 08:05:00',
        },
      ],
      total: 2,
    })
    m.generateMonthlyBundle.mockResolvedValue({
      id: 22,
      document_kind: 'monthly_bundle',
      revision_id: 12,
      file_sha256: 'b'.repeat(64),
      size_bytes: 9876,
    })
    m.generateDocumentBatch.mockResolvedValue({
      id: 81,
      run_id: 11,
      revision_id: 12,
      period_start: '2026-07-01',
      status: 'queued',
      item_count: 2,
      succeeded_count: 0,
      failed_count: 0,
      bundle_document_id: null,
      bundle_filename: null,
      created_at: '2026-08-01 08:00:00',
      started_at: null,
      completed_at: null,
      updated_at: '2026-08-01 08:00:00',
    })
    m.documentBatch.mockResolvedValue({
      id: 81,
      run_id: 11,
      revision_id: 12,
      period_start: '2026-07-01',
      status: 'failed',
      item_count: 2,
      succeeded_count: 1,
      failed_count: 1,
      bundle_document_id: null,
      bundle_filename: null,
      created_at: '2026-08-01 08:00:00',
      started_at: '2026-08-01 08:00:01',
      completed_at: null,
      updated_at: '2026-08-01 08:00:04',
    })
    m.documentBatchItems.mockResolvedValue({
      items: [{
        id: 91,
        batch_id: 81,
        employee_id: 31,
        employee_name: 'Testovací Zaměstnanec',
        status: 'failed',
        attempt_count: 3,
        available_at: '2026-08-01 08:00:04',
        document_id: null,
        last_error_code: 'render_domain_exception',
        last_error_message: 'Chybí povinný podklad výplatní pásky.',
        completed_at: null,
        updated_at: '2026-08-01 08:00:04',
      }],
      total: 1,
    })
    m.retryDocumentBatchItem.mockResolvedValue({ status: 'queued' })
    m.enqueueAnnualDocumentBatch.mockResolvedValue({
      id: 501,
      tax_year: 2026,
      document_kind: 'payroll_sheet',
      scope: 'all',
      status: 'queued',
      item_count: 3,
      succeeded_count: 0,
      failed_count: 0,
      skipped_count: 0,
      created_at: '2026-08-01 08:00:00',
      started_at: null,
      completed_at: null,
      updated_at: '2026-08-01 08:00:00',
    })
    m.unresolvedAnnualDocumentBatches.mockResolvedValue([])
    localStorage.clear()
    m.annualDocumentBatch.mockResolvedValue({
      id: 501,
      tax_year: 2026,
      document_kind: 'payroll_sheet',
      scope: 'all',
      status: 'completed',
      item_count: 3,
      succeeded_count: 1,
      failed_count: 1,
      skipped_count: 1,
      created_at: '2026-08-01 08:00:00',
      started_at: '2026-08-01 08:00:01',
      completed_at: '2026-08-01 08:00:09',
      updated_at: '2026-08-01 08:00:09',
    })
    m.annualDocumentBatchItems.mockResolvedValue({
      items: [
        {
          id: 601,
          batch_id: 501,
          employee_id: 31,
          employee_name: 'Testovací Zaměstnanec',
          status: 'skipped',
          attempt_count: 1,
          available_at: '2026-08-01 08:00:05',
          document_id: null,
          last_error_code: 'annual_document_exists',
          last_error_message: 'Osoba už potvrzení za rok má.',
          completed_at: '2026-08-01 08:00:05',
          updated_at: '2026-08-01 08:00:05',
        },
        {
          id: 602,
          batch_id: 501,
          employee_id: 32,
          employee_name: 'Druhá Osoba',
          status: 'failed',
          attempt_count: 3,
          available_at: '2026-08-01 08:00:07',
          document_id: null,
          last_error_code: 'render_domain_exception',
          last_error_message: 'Chybí schválená revize.',
          completed_at: null,
          updated_at: '2026-08-01 08:00:07',
        },
        {
          id: 603,
          batch_id: 501,
          employee_id: 33,
          employee_name: 'Třetí Osoba',
          status: 'succeeded',
          attempt_count: 1,
          available_at: '2026-08-01 08:00:09',
          document_id: 71,
          last_error_code: null,
          last_error_message: null,
          completed_at: '2026-08-01 08:00:09',
          updated_at: '2026-08-01 08:00:09',
        },
      ],
      total: 3,
    })
    m.retryAnnualDocumentBatchItem.mockResolvedValue({ id: 602, status: 'queued' })
    m.listAnnualDocuments.mockResolvedValue({
      year: 2026,
      items: [],
      total: 0,
    })
    m.peoplePage.mockResolvedValue({
      items: [{
        id: 31,
        full_name: 'Testovací Zaměstnanec',
        is_active: true,
        needs_setup: false,
      }],
      total: 1,
      limit: 25,
      offset: 0,
    })
    m.person.mockResolvedValue({
      id: 31,
      full_name: 'Testovací Zaměstnanec',
      is_active: true,
      needs_setup: false,
    })
    m.peopleOptions.mockResolvedValue([
      { id: 31, full_name: 'Testovací Zaměstnanec', is_active: true, needs_setup: false },
      { id: 32, full_name: 'Druhá Osoba', is_active: true, needs_setup: false },
      // Neaktivní člověk se do dávky nebere.
      { id: 33, full_name: 'Bývalý Zaměstnanec', is_active: false, needs_setup: false },
    ])
    m.downloadDocumentById.mockResolvedValue(undefined)
    m.generatePayrollSheet.mockResolvedValue({
      id: 41,
      document_kind: 'payroll_sheet',
    })
    m.generateTaxCertificate.mockResolvedValue({
      id: 42,
      document_kind: 'taxable_income_advance_certificate',
    })
    m.downloadDocument.mockResolvedValue(undefined)
    m.documentSecureLinks.mockResolvedValue([])
    m.sendDocumentSecureLink.mockResolvedValue({
      link_id: 1,
      created: true,
      recipient_masked: 'te***@example.com',
      expires_at: '2026-08-08 00:00:00',
    })
    m.revokeDocumentSecureLink.mockResolvedValue({ revoked: true })
    m.startPeriodExport.mockResolvedValue(exportJobFixture('completed'))
    m.periodExportJob.mockResolvedValue(exportJobFixture('completed'))
    m.runPeriodExportJob.mockResolvedValue(exportJobFixture('processing'))
    m.downloadPeriodExportFile.mockResolvedValue({
      id: 91,
      scope: 'monthly',
      period_start: '2026-07-01',
      period_end: '2026-07-31',
      file_sha256: 'e'.repeat(64),
      size_bytes: 12345,
      suggested_filename: 'mzdy-2026-07-abcdef123456.zip',
    })
  })

  it('renders responsive document cards and a desktop table without exposing hashes as names', async () => {
    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    expect(m.listDocuments).toHaveBeenCalledTimes(1)
    expect(wrapper.get('[data-test="documents-table"]').classes()).toContain('md:block')
    expect(wrapper.get('[data-test="documents-cards"]').classes()).toContain('md:hidden')
    expect(wrapper.text()).toContain('Testovací Zaměstnanec')
    expect(wrapper.text()).toContain('Praha')
    expect(wrapper.text()).toContain('payroll.documents.document_revision')
    expect(wrapper.text()).toContain('payroll.documents.company')
    expect(wrapper.text()).toContain('payroll.documents.kind.payslip')
    expect(wrapper.text()).not.toContain('a'.repeat(64))
  })

  it('downloads individual artifacts without offering a premature ZIP action', async () => {
    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    expect(wrapper.find('[data-test="generate-bundle"]').exists()).toBe(false)

    const buttons = wrapper.findAll('[data-test="download-document"]')
    await buttons[0].trigger('click')
    expect(m.downloadDocument).toHaveBeenCalledWith(
      expect.objectContaining({ id: 21, mime_type: 'application/pdf' }),
    )
  })

  it('shows the batch queued by run approval instead of an empty list, with a way to start a stalled queue', async () => {
    const list = await m.listDocuments()
    m.listDocuments.mockResolvedValue({
      ...list,
      items: [],
      total: 0,
      revisions: list.revisions.map((revision: Record<string, unknown>) => ({ ...revision, open_batch_id: 81 })),
    })
    m.documentBatch.mockResolvedValue({
      ...(await m.documentBatch()),
      status: 'queued',
      succeeded_count: 0,
      failed_count: 0,
      worker_stalled: true,
    })
    m.documentBatch.mockClear()

    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    expect(m.documentBatch).toHaveBeenCalledWith(81)
    expect(wrapper.find('[data-test="document-batch-report"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="document-batch-start-worker"]').exists()).toBe(true)
    wrapper.unmount()
  })

  // Průběh dávky nesou stav a počty. Seznam položek se dřív stahoval celý při
  // každém přírůstku hotových pásek (u 150 osob všechny položky každých 2,5 s).
  it('follows progress by counts and does not refetch every batch item on each tick', async () => {
    vi.useFakeTimers()
    try {
      const list = await m.listDocuments()
      m.listDocuments.mockResolvedValue({
        ...list,
        items: [],
        total: 0,
        revisions: list.revisions.map((revision: Record<string, unknown>) => ({ ...revision, open_batch_id: 81 })),
      })
      const base = await m.documentBatch()
      let done = 0
      m.documentBatch.mockImplementation(async () => ({
        ...base,
        status: 'running',
        item_count: 150,
        succeeded_count: done,
        failed_count: 0,
        worker_stalled: false,
      }))
      m.documentBatchItems.mockClear()

      const wrapper = mount(PayrollDocuments)
      await flushPromises()
      expect(m.documentBatchItems).not.toHaveBeenCalled()
      const details = wrapper.get('[data-test="document-batch-details"]')
      ;(details.element as HTMLDetailsElement).open = true
      await details.trigger('toggle')
      await flushPromises()
      expect(m.documentBatchItems).toHaveBeenCalledTimes(1)

      // Tři dotazy na stav po 2,5 s, pokaždé o deset hotových pásek víc.
      for (let tick = 0; tick < 3; tick++) {
        done += 10
        await vi.advanceTimersByTimeAsync(2500)
        await flushPromises()
      }
      expect(wrapper.get('[data-test="document-batch-report"]').find('[role="progressbar"]').attributes('aria-valuenow')).toBe('30')
      expect(m.documentBatchItems).toHaveBeenCalledTimes(1)

      // Po deseti sekundách se řádky obnoví, aby za průběhem nezůstaly stát.
      done += 10
      await vi.advanceTimersByTimeAsync(2500)
      await flushPromises()
      expect(m.documentBatchItems).toHaveBeenCalledTimes(2)

      // Chyba položky se ukáže hned: jde zopakovat.
      m.documentBatch.mockImplementation(async () => ({
        ...base, status: 'running', item_count: 150, succeeded_count: done, failed_count: 1, worker_stalled: false,
      }))
      await vi.advanceTimersByTimeAsync(2500)
      await flushPromises()
      expect(m.documentBatchItems).toHaveBeenCalledTimes(3)
      wrapper.unmount()
    } finally {
      vi.useRealTimers()
    }
  })

  // Server hlásí frontu jako stojící ještě chvíli po ručním spuštění, takže
  // tlačítko zůstávalo aktivní a šlo zmáčknout podruhé.
  it('locks the start button after the queue was started by hand', async () => {
    const list = await m.listDocuments()
    m.listDocuments.mockResolvedValue({
      ...list,
      items: [],
      total: 0,
      revisions: list.revisions.map((revision: Record<string, unknown>) => ({ ...revision, open_batch_id: 81 })),
    })
    m.documentBatch.mockResolvedValue({
      ...(await m.documentBatch()),
      status: 'queued',
      succeeded_count: 0,
      failed_count: 0,
      worker_stalled: true,
    })
    m.runDocumentBatch.mockResolvedValue({})

    const wrapper = mount(PayrollDocuments)
    await flushPromises()
    const button = wrapper.get('[data-test="document-batch-start-worker"]')
    expect(button.attributes('disabled')).toBeUndefined()

    await button.trigger('click')
    await flushPromises()

    expect(m.runDocumentBatch).toHaveBeenCalledTimes(1)
    const locked = wrapper.get('[data-test="document-batch-start-worker"]')
    expect(locked.attributes('disabled')).toBeDefined()
    expect(locked.text()).toBe('payroll.documents.batch_worker_running')
    await locked.trigger('click')
    await flushPromises()
    expect(m.runDocumentBatch).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('polls asynchronous progress and retries one failed person', async () => {
    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    await wrapper.get('[data-test="generate-document-batch"]').trigger('click')
    await flushPromises()

    const report = wrapper.get('[data-test="document-batch-report"]')
    expect(m.documentBatch).toHaveBeenCalledWith(81)
    expect(m.documentBatchItems).not.toHaveBeenCalled()
    const details = wrapper.get('[data-test="document-batch-details"]')
    ;(details.element as HTMLDetailsElement).open = true
    await details.trigger('toggle')
    await flushPromises()
    expect(m.documentBatchItems).toHaveBeenCalledWith(81, { limit: 25, offset: 0 })
    expect(report.text()).toContain('Testovací Zaměstnanec')
    expect(report.text()).toContain('Chybí povinný podklad výplatní pásky.')
    expect(report.text()).toContain('payroll.documents.batch_progress')
    expect(report.get('[data-test="document-worker-failure-message"]').text()).toBe('Chybí povinný podklad výplatní pásky.')
    expect(report.get('[data-test="document-worker-failure-technical"]').attributes('open')).toBeUndefined()
    expect(report.get('[data-test="document-worker-support"]').attributes('data-to')).toBe(JSON.stringify('/payroll/people/31'))

    await wrapper.get('[data-test="retry-document-batch-item"]').trigger('click')
    await flushPromises()
    expect(m.retryDocumentBatchItem).toHaveBeenCalledWith(81, 91)
    wrapper.unmount()
  })

  it('uses one pair of payslip actions and the selected payroll office revision', async () => {
    const list = await m.listDocuments()
    const [first] = list.revisions
    m.listDocuments.mockResolvedValue({ ...list, revisions: [
      first, { ...first, run_id: 38, revision_id: 48, revision_no: 3, office_name: 'Druhá účtárna' },
    ] })
    const wrapper = mount(PayrollDocuments)
    await flushPromises()
    expect(wrapper.find('[data-test="generate-document-batch"]').exists()).toBe(false)
    await wrapper.get('[data-test="document-batch-revision"]').setValue('48')
    expect(wrapper.findAll('[data-test="generate-document-batch"]')).toHaveLength(1)
    expect(wrapper.findAll('[data-test="send-revision-payslips"]')).toHaveLength(1)
    await wrapper.get('[data-test="generate-document-batch"]').trigger('click')
    await flushPromises()
    expect(m.generateDocumentBatch).toHaveBeenCalledWith(38, 48)
    wrapper.unmount()
  })

  it('exports monthly and annual archives without loading the employee list', async () => {
    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    const archiveTab = wrapper.findAll('nav button')
      .find(button => button.text() === 'payroll.documents.tabs.archive')
    expect(archiveTab).toBeDefined()
    await archiveTab!.trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="period-export-panel"]').exists()).toBe(true)
    expect(m.peoplePage).not.toHaveBeenCalled()
    expect(m.listAnnualDocuments).not.toHaveBeenCalled()

    await wrapper.get<HTMLInputElement>('[data-test="period-export-month"]')
      .setValue('2026-08')
    await wrapper.get('[data-test="download-monthly-period-export"]')
      .trigger('click')
    await flushPromises()
    expect(m.startPeriodExport).toHaveBeenCalledWith('monthly', '2026-08')

    await wrapper.get<HTMLInputElement>('[data-test="period-export-year"]')
      .setValue('2025')
    await wrapper.get('[data-test="download-annual-period-export"]')
      .trigger('click')
    await flushPromises()
    expect(m.startPeriodExport).toHaveBeenCalledWith('annual', 2025)
    expect(m.toastSuccess).toHaveBeenCalledWith(expect.stringContaining(
      'mzdy-2026-07-abcdef123456.zip',
    ))
    wrapper.unmount()
  })

  it('shows archive progress and lets a stuck job be pushed on without the cron', async () => {
    m.startPeriodExport.mockResolvedValue(exportJobFixture('queued', {
      planned: true,
      total: 4,
      completed: 1,
      failed: 0,
      pending: 3,
      current_part_kind: 'document',
    }))
    m.periodExportJob.mockResolvedValue(exportJobFixture('queued', {
      planned: true,
      total: 4,
      completed: 1,
      failed: 0,
      pending: 3,
      current_part_kind: 'document',
    }))
    const wrapper = mount(PayrollDocuments)
    await flushPromises()
    const archiveTab = wrapper.findAll('nav button')
      .find(button => button.text() === 'payroll.documents.tabs.archive')
    await archiveTab!.trigger('click')
    await flushPromises()

    await wrapper.get('[data-test="download-monthly-period-export"]')
      .trigger('click')
    await flushPromises()

    const progress = wrapper.get('[data-test="period-export-progress"]')
    expect(progress.text()).toContain('payroll.documents.period_export.progress')
    expect(m.downloadPeriodExportFile).not.toHaveBeenCalled()

    await wrapper.get('[data-test="run-period-export-job"]').trigger('click')
    await flushPromises()
    expect(m.runPeriodExportJob).toHaveBeenCalledWith(81)
    wrapper.unmount()
  })

  it('reports a failed archive with the message from the job', async () => {
    m.startPeriodExport.mockResolvedValue({
      ...exportJobFixture('failed'),
      last_error_message: 'Podklad archivu už není k dispozici.',
    })
    const wrapper = mount(PayrollDocuments)
    await flushPromises()
    const archiveTab = wrapper.findAll('nav button')
      .find(button => button.text() === 'payroll.documents.tabs.archive')
    await archiveTab!.trigger('click')
    await flushPromises()

    await wrapper.get('[data-test="download-monthly-period-export"]')
      .trigger('click')
    await flushPromises()

    expect(m.toastError).toHaveBeenCalledWith('payroll.documents.worker_failure')
    expect(wrapper.get('[data-test="period-export-failure-technical"]').text()).toContain('Podklad archivu už není k dispozici.')
    expect(wrapper.get('[data-test="period-export-failure-technical"]').attributes('open')).toBeUndefined()
    expect(wrapper.get('[data-test="period-export-support"]').attributes('data-to')).toBe(JSON.stringify('/admin/support'))
    expect(m.downloadPeriodExportFile).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('opens the archive directly without loading document or employee lists', async () => {
    m.routeQuery = { tab: 'archive' }

    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    expect(wrapper.find('[data-test="period-export-panel"]').exists()).toBe(true)
    expect(m.listDocuments).not.toHaveBeenCalled()
    expect(m.listAnnualDocuments).not.toHaveBeenCalled()
    expect(m.peoplePage).not.toHaveBeenCalled()
  })

  it('ke generování ročních dokumentů načítá jen omezenou stránku hledaných zaměstnanců', async () => {
    m.peoplePage.mockResolvedValue({
      items: Array.from({ length: 25 }, (_, index) => ({
        id: index + 1,
        full_name: `Syntetický zaměstnanec ${String(index + 1).padStart(3, '0')}`,
        is_active: true,
        needs_setup: false,
      })),
      total: 500,
      limit: 25,
      offset: 0,
    })

    const wrapper = mount(PayrollDocuments)
    await flushPromises()
    const annualTab = wrapper.findAll('nav button')
      .find(button => button.text() === 'payroll.documents.tabs.annual')
    await annualTab!.trigger('click')
    await flushPromises()

    const personSelect = wrapper.get('[data-test="payroll-documents-person"]')
    await personSelect.get('input[role="combobox"]').trigger('focus')
    await flushPromises()

    expect(m.peoplePage).toHaveBeenCalledWith({ limit: 25, offset: 0, q: '' })
    expect(personSelect.findAll('[role="option"]')).toHaveLength(25)
    expect(personSelect.get('[data-test="searchable-select-truncated"]').text())
      .toBe('payroll.person_search.truncated')
  })

  it('ignores an older period response that arrives after a newer request', async () => {
    const first = deferred<Awaited<ReturnType<typeof m.listDocuments>>>()
    const second = deferred<Awaited<ReturnType<typeof m.listDocuments>>>()
    m.listDocuments
      .mockReturnValueOnce(first.promise)
      .mockReturnValueOnce(second.promise)

    const wrapper = mount(PayrollDocuments)
    const periodInput = wrapper.get('input[type="month"]')
    expect(m.listDocuments).toHaveBeenCalledTimes(1)
    await periodInput.setValue('2026-08')
    expect(m.listDocuments).toHaveBeenCalledTimes(2)

    second.resolve({
      period: '2026-08',
      revisions: [],
      items: [{
        id: 81,
        employee_name: 'Novější období',
        document_kind: 'payslip',
        size_bytes: 1,
        created_at: '2026-08-01 08:00:00',
      }],
    })
    await flushPromises()
    first.resolve({
      period: '2026-07',
      revisions: [],
      items: [{
        id: 71,
        employee_name: 'Starší období',
        document_kind: 'payslip',
        size_bytes: 1,
        created_at: '2026-07-01 08:00:00',
      }],
    })
    await flushPromises()

    expect(wrapper.text()).toContain('Novější období')
    expect(wrapper.text()).not.toContain('Starší období')
  })

  it('creates both annual tax certificate variants from the annual tab', async () => {
    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    const annualTab = wrapper.findAll('nav button')
      .find(button => button.text() === 'payroll.documents.tabs.annual')
    expect(annualTab).toBeDefined()
    await annualTab!.trigger('click')
    await flushPromises()

    const personSelect = wrapper.get('[data-test="payroll-documents-person"]')
    await personSelect.get('input[role="combobox"]').trigger('focus')
    await flushPromises()
    expect(m.peoplePage).toHaveBeenCalledWith({ limit: 25, offset: 0, q: '' })
    await personSelect.get('[role="option"]').trigger('click')

    const advanceButton = wrapper.findAll('button').find(button =>
      button.text() === 'payroll.documents.generate_tax_certificate_advance')
    expect(advanceButton).toBeDefined()
    await advanceButton!.trigger('click')
    await flushPromises()
    expect(m.generateTaxCertificate).toHaveBeenCalledWith(
      31,
      expect.any(Number),
      'taxable_income_advance_certificate',
      {
        supersedes_document_id: null,
        correction_reason: null,
      },
    )

    const withholdingButton = wrapper.findAll('button').find(button =>
      button.text() === 'payroll.documents.generate_tax_certificate_withholding')
    expect(withholdingButton).toBeDefined()
    await withholdingButton!.trigger('click')
    await flushPromises()
    expect(m.generateTaxCertificate).toHaveBeenCalledWith(
      31,
      expect.any(Number),
      'taxable_income_withholding_certificate',
      {
        supersedes_document_id: null,
        correction_reason: null,
      },
    )
    expect(m.toastSuccess).toHaveBeenCalledWith(
      'payroll.documents.tax_certificate_created',
    )
  })

  it('requires a concrete reason and references the latest certificate when correcting it', async () => {
    m.listAnnualDocuments.mockResolvedValue({
      year: 2026,
      items: [{
        id: 77,
        run_id: null,
        revision_id: null,
        annual_revision_id: 8,
        annual_revision_no: 2,
        tax_year: 2026,
        employee_id: 31,
        employee_name: 'Testovací Zaměstnanec',
        document_kind: 'taxable_income_advance_certificate',
        document_revision_no: 2,
        supersedes_document_id: 70,
        mime_type: 'application/pdf',
        suggested_filename: 'potvrzeni.pdf',
        file_sha256: 'c'.repeat(64),
        size_bytes: 4567,
        created_at: '2026-08-04 12:00:00',
      }],
    })
    const wrapper = mount(PayrollDocuments)
    await flushPromises()
    const annualTab = wrapper.findAll('nav button')
      .find(button => button.text() === 'payroll.documents.tabs.annual')
    await annualTab!.trigger('click')
    await flushPromises()

    const personSelect = wrapper.get('[data-test="payroll-documents-person"]')
    await personSelect.get('input[role="combobox"]').trigger('focus')
    await flushPromises()
    await personSelect.get('[role="option"]').trigger('click')

    const advanceButton = wrapper.findAll('button').find(button =>
      button.text() === 'payroll.documents.generate_tax_certificate_advance')
    await advanceButton!.trigger('click')
    expect(m.generateTaxCertificate).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="tax-certificate-correction"]').exists()).toBe(true)

    // Ve větě musí stát číslo revize dokumentu (2), ne primární klíč z databáze
    // (77). Účetní podle id nic nedohledá — v tabulce ani v PDF nestojí.
    const hint = wrapper.get('[data-test="tax-certificate-correction"]').text()
    expect(hint).toContain('"document":2')
    expect(hint).not.toContain('"document":77')

    await wrapper.get('[data-test="submit-tax-certificate-correction"]').trigger('submit')
    expect(m.toastError).toHaveBeenCalledWith(
      'payroll.documents.correction_reason_required',
    )
    await wrapper.get<HTMLTextAreaElement>('[data-test="correction-reason"]')
      .setValue('Oprava nesprávně uvedeného identifikátoru poplatníka.')
    await wrapper.get('[data-test="tax-certificate-correction"]').trigger('submit')
    await flushPromises()

    expect(m.generateTaxCertificate).toHaveBeenCalledWith(
      31,
      expect.any(Number),
      'taxable_income_advance_certificate',
      {
        supersedes_document_id: 77,
        correction_reason: 'Oprava nesprávně uvedeného identifikátoru poplatníka.',
      },
    )
  })

  /**
   * Roční dokumenty za celou firmu jdou do SERVEROVÉ fronty, ne do smyčky
   * v prohlížeči. Odejde jeden požadavek, ne jeden na zaměstnance — u 500 lidí
   * to byl rozdíl mezi „hotovo" a timeoutem na zavřené záložce.
   */
  it('roční dokumenty za všechny zařadí do serverové fronty jedním požadavkem', async () => {
    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    const annualTab = wrapper.findAll('nav button')
      .find(button => button.text() === 'payroll.documents.tabs.annual')
    await annualTab!.trigger('click')
    await flushPromises()

    // Bez vybrané osoby tlačítka drží a věta říká proč.
    expect(wrapper.text()).toContain('payroll.documents.batch_annual.blocked_no_person')

    await wrapper.get('[data-test="annual-scope-all"]').trigger('click')
    await flushPromises()

    const sheetButton = wrapper.findAll('button').find(button =>
      button.text() === 'payroll.documents.generate_payroll_sheet')
    await sheetButton!.trigger('click')
    await flushPromises()

    expect(m.enqueueAnnualDocumentBatch).toHaveBeenCalledTimes(1)
    expect(m.enqueueAnnualDocumentBatch)
      .toHaveBeenCalledWith('payroll_sheet', expect.any(Number), 'all', null)
    // Nikdo se negeneruje po jednom a seznam osob se kvůli dávce netahá.
    expect(m.generatePayrollSheet).not.toHaveBeenCalled()
    expect(m.peopleOptions).not.toHaveBeenCalled()
    expect(wrapper.get('[data-test="annual-batch-report"]').text())
      .toContain('payroll.documents.batch_annual.progress')
  })

  /** Zařazení je idempotentní: druhý klik do běžící dávky nic nepošle. */
  it('druhý klik do rozdělané dávky nezaloží další', async () => {
    m.annualDocumentBatch.mockResolvedValue({
      id: 501,
      tax_year: 2026,
      document_kind: 'payroll_sheet',
      scope: 'all',
      status: 'running',
      item_count: 3,
      succeeded_count: 1,
      failed_count: 0,
      skipped_count: 0,
      created_at: '2026-08-01 08:00:00',
      started_at: '2026-08-01 08:00:01',
      completed_at: null,
      updated_at: '2026-08-01 08:00:03',
    })
    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    await wrapper.findAll('nav button')
      .find(button => button.text() === 'payroll.documents.tabs.annual')!
      .trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="annual-scope-all"]').trigger('click')
    const sheetButton = wrapper.findAll('button')
      .find(button => button.text() === 'payroll.documents.generate_payroll_sheet')!
    await sheetButton.trigger('click')
    await flushPromises()
    await sheetButton.trigger('click')
    await flushPromises()

    expect(m.enqueueAnnualDocumentBatch).toHaveBeenCalledTimes(1)
    // Rozdělaná dávka se doptává v intervalu; bez odmontování by časovač
    // přežil test.
    wrapper.unmount()
  })

  it('po návratu na stránku ukáže, komu dávka doklad nevystavila, a zavřenou zprávu už nevrací', async () => {
    m.unresolvedAnnualDocumentBatches.mockResolvedValue([{ ...(await m.annualDocumentBatch()), id: 501 }])
    const source = await m.annualDocumentBatchItems()
    m.annualDocumentBatchItems.mockResolvedValue({
      ...source,
      items: source.items.map((item: { status: string }) => item.status === 'failed'
        ? { ...item, last_error_code: 'render_domain_exception', last_error_message: 'Na kartě chybí rodné číslo.' }
        : item),
    })
    const openAnnual = async () => {
      const wrapper = mount(PayrollDocuments)
      await flushPromises()
      await wrapper.findAll('nav button')
        .find(button => button.text() === 'payroll.documents.tabs.annual')!
        .trigger('click')
      await flushPromises()
      return wrapper
    }
    const wrapper = await openAnnual()
    const failures = wrapper.get('[data-test="annual-batch-failures"]')
    expect(failures.text()).toContain('Druhá Osoba')
    expect(failures.text()).toContain('payroll.documents.open_person')
    expect(m.enqueueAnnualDocumentBatch).not.toHaveBeenCalled()

    await wrapper.get('[data-test="annual-batch-dismiss"]').trigger('click')
    wrapper.unmount()
    const again = await openAnnual()
    expect(again.find('[data-test="annual-batch-report"]').exists()).toBe(false)
    again.unmount()
  })

  /**
   * Neúspěšný řádek se nesmí ztratit v počtu — dávka ho vypíše jménem
   * i důvodem, jinak zbývá otevřít 500 lidí a hádat, kdo chybí. Chyba u jednoho
   * člověka přitom dávku nezhodí: ostatní doběhnou.
   */
  it('neúspěšné řádky dávky vypíše jménem a nabídne opakování', async () => {
    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    await wrapper.findAll('nav button')
      .find(button => button.text() === 'payroll.documents.tabs.annual')!
      .trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="annual-scope-all"]').trigger('click')
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.documents.generate_payroll_sheet')!
      .trigger('click')
    await flushPromises()

    const failures = wrapper.get('[data-test="annual-batch-failures"]')
    expect(failures.text()).toContain('Druhá Osoba')
    expect(failures.get('[data-test="annual-worker-failure-message"]').text()).toBe('Chybí schválená revize.')
    expect(failures.get('[data-test="annual-worker-failure-technical"]').text()).toContain('Chybí schválená revize.')
    expect(failures.get('[data-test="annual-worker-failure-technical"]').attributes('open')).toBeUndefined()
    expect(failures.get('[data-test="annual-worker-support"]').attributes('data-to')).toBe(JSON.stringify('/payroll/people/32'))
    expect(failures.text()).not.toContain('Třetí Osoba')

    await wrapper.get('[data-test="retry-annual-batch-item"]').trigger('click')
    await flushPromises()
    expect(m.retryAnnualDocumentBatchItem).toHaveBeenCalledWith(501, 602)
  })

  it.each([
    ['render_payroll_document_employer_data_missing_exception', 'Pro mzdový dokument chybí DIČ firmy.', 'Pro mzdový dokument chybí DIČ firmy.', '/admin/settings'],
    ['render_payroll_document_payment_missing_exception', 'Mzda za 02/2026: není připravená výplata.', 'Mzda za 02/2026: není připravená výplata.', '/payroll/payments'],
    ['render_unexpected_value_exception', 'Databázový řádek není objekt.', 'payroll.documents.worker_failure', '/admin/support'],
  ])('dávka u chyby %s ukáže známý důvod a místo opravy', async (code, message, shown, to) => {
    const source = await m.annualDocumentBatchItems()
    m.annualDocumentBatchItems.mockResolvedValue({
      ...source,
      items: source.items.map((item: { id: number }) => item.id === 602
        ? { ...item, last_error_code: code, last_error_message: message }
        : item),
    })
    const wrapper = mount(PayrollDocuments)
    await flushPromises()
    await wrapper.findAll('nav button')
      .find(button => button.text() === 'payroll.documents.tabs.annual')!
      .trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="annual-scope-all"]').trigger('click')
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.documents.generate_payroll_sheet')!
      .trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="annual-worker-failure-message"]').text()).toBe(shown)
    expect(wrapper.get('[data-test="annual-worker-support"]').attributes('data-to')).toBe(JSON.stringify(to))
  })

  /**
   * Osoba, která dokument za rok už má, se PŘESKOČÍ — nahrazení je oprava
   * s povinným důvodem. O tom rozhoduje server, prohlížeč jen vypíše jméno.
   */
  it('přeskočenou osobu vypíše jménem', async () => {
    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    await wrapper.findAll('nav button')
      .find(button => button.text() === 'payroll.documents.tabs.annual')!
      .trigger('click')
    await flushPromises()
    await wrapper.get('[data-test="annual-scope-all"]').trigger('click')
    await wrapper.findAll('button')
      .find(button => button.text() === 'payroll.documents.generate_payroll_sheet')!
      .trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="annual-batch-skipped"]').text())
      .toContain('Testovací Zaměstnanec')
  })

  /**
   * X-16: hotový měsíční ZIP se dřív jen OZNÁMIL větou, ze které nevedl odkaz.
   * Teď je z něj tlačítko, které soubor stáhne.
   */
  it('hotový měsíční balík nabídne ke stažení, ne jen oznámí', async () => {
    m.documentBatch.mockResolvedValue({
      id: 81,
      run_id: 11,
      revision_id: 12,
      period_start: '2026-07-01',
      status: 'completed',
      item_count: 1,
      succeeded_count: 1,
      failed_count: 0,
      bundle_document_id: 22,
      bundle_filename: 'mzdovy-balicek-2026-07.zip',
      created_at: '2026-08-01 08:00:00',
      started_at: '2026-08-01 08:00:01',
      completed_at: '2026-08-01 08:00:09',
      updated_at: '2026-08-01 08:00:09',
    })
    m.documentBatchItems.mockResolvedValue({ items: [], total: 0 })
    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    await wrapper.get('[data-test="generate-document-batch"]').trigger('click')
    await flushPromises()

    const download = wrapper.get('[data-test="download-batch-bundle"]')
    expect(wrapper.text()).toContain('mzdovy-balicek-2026-07.zip')
    await download.trigger('click')
    await flushPromises()

    expect(m.downloadDocumentById).toHaveBeenCalledWith(22, 'mzdovy-balicek-2026-07.zip')
  })

  /**
   * Osobní dokument (`employee_id` vyplněné) nabídne odeslání zabezpečeného
   * odkazu; po odeslání a dotažení stavu se objeví i jeho zneplatnění. Odkaz
   * ani token se nikde v UI neobjeví — API je záměrně nevrací.
   */
  it('nabídne odeslání zabezpečeného odkazu a po odeslání jeho zneplatnění', async () => {
    // Mock dat 21 nemá `delivery.secure_link_sent_at`, takže se odkazy PŘED
    // odesláním vůbec nedotahují — jediné volání přijde až po kliknutí na
    // odeslání a vrátí právě založený živý odkaz.
    m.documentSecureLinks
      .mockResolvedValueOnce([{
        id: 5,
        document_id: 21,
        employee_id: 31,
        recipient_masked: 'te***@example.com',
        dispatch_state: 'sent',
        attempt_count: 1,
        last_error_code: null,
        expires_at: '2026-08-08 00:00:00',
        sent_at: '2026-08-01 08:00:00',
        revoked_at: null,
        first_downloaded_at: null,
        last_downloaded_at: null,
        download_count: 0,
        is_live: true,
      }])

    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    // Dokument bez employee_id (monthly_bundle) žádnou akci nenabízí. Dva
    // zbylé tlačítka jsou desktopová tabulka + mobilní karta téhož řádku.
    const sendButtons = wrapper.findAll('[data-test="send-secure-link"]')
    expect(sendButtons).toHaveLength(2)
    expect(wrapper.find('[data-test="revoke-secure-link"]').exists()).toBe(false)

    await sendButtons[0].trigger('click')
    await flushPromises()

    expect(m.sendDocumentSecureLink).toHaveBeenCalledWith(21)
    expect(m.toastSuccess).toHaveBeenCalledWith(
      expect.stringContaining('te***@example.com'),
    )

    const revokeButton = wrapper.get('[data-test="revoke-secure-link"]')
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    await revokeButton.trigger('click')
    await flushPromises()

    expect(m.revokeDocumentSecureLink).toHaveBeenCalledWith(21, 5)
    expect(m.toastSuccess).toHaveBeenCalledWith(
      'payroll.documents.secure_delivery.link_revoked',
    )
  })

  it.each([
    [{ dispatch_state: 'pending' }, 'queued'],
    [{ dispatch_state: 'pending', last_error_code: 'dispatch_transport_exception', attempt_count: 1 }, 'retrying'],
    [{ dispatch_state: 'failed', last_error_code: 'dispatch_transport_exception' }, 'failed'],
    [{ dispatch_state: 'sent', sent_at: '2026-08-01 08:00:00', is_live: false }, 'expired'],
    [{ dispatch_state: 'cancelled', revoked_at: '2026-08-01 08:00:00', is_live: false }, 'revoked'],
    [{ dispatch_state: 'sent', sent_at: '2026-08-01 08:00:00' }, 'sent'],
  ])('po odeslání ukáže skutečný stav odkazu %o', async (overrides, expected) => {
    m.documentSecureLinks.mockResolvedValueOnce([{
      id: 5, document_id: 21, employee_id: 31, recipient_masked: 'te***@example.com',
      dispatch_state: 'pending', attempt_count: 0, last_error_code: null,
      expires_at: '2026-08-08 00:00:00', sent_at: null, revoked_at: null,
      first_downloaded_at: null, last_downloaded_at: null, download_count: 0, is_live: true,
      ...overrides,
    }])
    const wrapper = mount(PayrollDocuments)
    await flushPromises()
    await wrapper.get('[data-test="send-secure-link"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="secure-delivery-status"]').text())
      .toContain(`payroll.documents.secure_delivery.status.${expected}`)
  })

  it('u platného odkazu netvrdí, že se poslal znovu', async () => {
    m.sendDocumentSecureLink.mockResolvedValueOnce({
      link_id: 5, created: false, recipient_masked: 'te***@example.com', expires_at: '2026-08-08 00:00:00',
    })
    const wrapper = mount(PayrollDocuments)
    await flushPromises()
    m.toastSuccess.mockClear()
    await wrapper.get('[data-test="send-secure-link"]').trigger('click')
    await flushPromises()

    expect(m.toastSuccess).not.toHaveBeenCalled()
    expect(m.toastWarning).toHaveBeenCalledWith(expect.stringContaining('link_already_exists'))
  })

  /** 409 `secure_delivery_blocked` se přeloží na srozumitelnou větu podle `reason`. */
  it('zamítnuté odeslání ukáže důvod podle kódu z backendu', async () => {
    m.sendDocumentSecureLink.mockRejectedValueOnce({
      response: { data: { error: { code: 'secure_delivery_blocked', reason: 'recipient_email_missing', message: 'blocked' } } },
    })

    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    await wrapper.get('[data-test="send-secure-link"]').trigger('click')
    await flushPromises()

    expect(m.toastError).toHaveBeenCalledWith(
      'payroll.documents.secure_delivery.reason.recipient_email_missing',
    )
  })

  it('při vypnutém doručování instalace nabídne návod i uživateli s právem měnit mzdovou politiku', async () => {
    m.canWritePayrollSettings = true
    m.sendDocumentSecureLink.mockRejectedValueOnce({
      response: { data: { error: { reason: 'secure_delivery_disabled' } } },
    })
    const open = vi.spyOn(window, 'open').mockReturnValue(null)
    const wrapper = mount(PayrollDocuments)
    await flushPromises()
    await wrapper.get('[data-test="send-secure-link"]').trigger('click')
    await flushPromises()

    const [message, action] = m.toastError.mock.lastCall!
    expect(message).toBe('payroll.documents.secure_delivery.reason.secure_delivery_disabled')
    expect(action.label).toBe('payroll.documents.secure_delivery.open_guide')
    action.handler()
    expect(open).toHaveBeenCalledWith(
      '/manual?ch=83_Dokumenty_a_vystupy#834-krok-za-krokem-rozeslat-vyplatni-pasky', '_blank', 'noopener',
    )
    expect(m.routerPush).not.toHaveBeenCalled()
    open.mockRestore()
    wrapper.unmount()
  })

  it('při hromadném rozeslání odkáže na politiku zvoleného období', async () => {
    m.routeQuery = { period: '2026-07' }
    m.canWritePayrollSettings = true
    m.sendRevisionPayslips.mockRejectedValueOnce({
      response: { data: { error: { reason: 'employer_channel_unverified' } } },
    })
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    const wrapper = mount(PayrollDocuments)
    await flushPromises()
    await wrapper.get('[data-test="send-revision-payslips"]').trigger('click')
    await flushPromises()

    const [message, action] = m.toastError.mock.lastCall!
    expect(message).toBe('payroll.documents.secure_delivery.reason.employer_channel_unverified')
    expect(action.label).toBe('payroll.documents.secure_delivery.open_policy')
    await action.handler()
    expect(m.routerPush).toHaveBeenCalledWith({
      name: 'payroll-settings', query: { tab: 'policies', period: '2026-07' },
    })
    confirm.mockRestore()
    wrapper.unmount()
  })

  it('bez oprávnění k úpravě politiky poradí, na koho se obrátit', async () => {
    m.sendDocumentSecureLink.mockRejectedValueOnce({
      response: { data: { error: { reason: 'employer_policy_missing' } } },
    })
    const wrapper = mount(PayrollDocuments)
    await flushPromises()
    await wrapper.get('[data-test="send-secure-link"]').trigger('click')
    await flushPromises()

    expect(m.toastError).toHaveBeenCalledWith(
      'payroll.documents.secure_delivery.reason.employer_policy_missing payroll.documents.secure_delivery.ask_payroll_admin',
    )
    wrapper.unmount()
  })

  /*
   * ─── Nahrazená verze dokumentu ────────────────────────────────────────────
   *
   * Po opravě běhu leží ve výpisu obě pásky vedle sebe. Nahrazená musí být na
   * první pohled poznat a nesmí jít poslat zaměstnanci; stáhnout jde dál, je
   * součástí auditní stopy.
   */
  function supersededListing(): void {
    m.listDocuments.mockResolvedValue({
      period: '2026-07',
      revisions: [],
      items: [
        {
          id: 21,
          run_id: 11,
          revision_id: 12,
          revision_no: 3,
          employee_id: 31,
          employee_name: 'Testovací Zaměstnanec',
          office_name: 'Praha',
          document_kind: 'payslip',
          document_revision_no: 3,
          supersedes_document_id: null,
          mime_type: 'application/pdf',
          suggested_filename: 'vyplatni-paska-2026-07-abcdef123456.pdf',
          file_sha256: 'a'.repeat(64),
          size_bytes: 4567,
          created_at: '2026-08-01 08:00:00',
        },
        {
          id: 23,
          run_id: 11,
          revision_id: 15,
          revision_no: 6,
          employee_id: 31,
          employee_name: 'Testovací Zaměstnanec',
          office_name: 'Praha',
          document_kind: 'payslip',
          document_revision_no: 6,
          supersedes_document_id: 21,
          mime_type: 'application/pdf',
          suggested_filename: 'vyplatni-paska-2026-07-cdef12345678.pdf',
          file_sha256: 'c'.repeat(64),
          size_bytes: 4599,
          created_at: '2026-08-02 09:00:00',
        },
      ],
      total: 2,
    })
  }

  it('nahrazenou verzi odliší odznakem a aktuální nechá bez něj', async () => {
    supersededListing()

    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    const supersededRows = wrapper.findAll('[data-test="superseded-document-row"]')
    expect(supersededRows).toHaveLength(1)
    expect(supersededRows[0].text()).toContain('payroll.documents.superseded.badge')

    const currentRows = wrapper.findAll('[data-test="document-row"]')
    expect(currentRows).toHaveLength(1)
    expect(currentRows[0].text()).not.toContain('payroll.documents.superseded.badge')
  })

  it('u nahrazeného dokumentu zakáže odeslání a řekne proč, stažení nechá', async () => {
    supersededListing()

    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    const supersededRow = wrapper.get('[data-test="superseded-document-row"]')
    const blockedSend = supersededRow.get('[data-test="send-secure-link"]')
    expect(blockedSend.attributes('disabled')).toBeDefined()
    expect(blockedSend.attributes('title')).toBe('payroll.documents.superseded.send_blocked')
    expect(supersededRow.get('[data-test="superseded-send-note"]').text())
      .toBe('payroll.documents.superseded.send_blocked')
    // Auditní stopa: nahrazený dokument musí zůstat ke stažení.
    expect(supersededRow.get('[data-test="download-document"]').attributes('disabled'))
      .toBeUndefined()

    const currentRow = wrapper.get('[data-test="document-row"]')
    const allowedSend = currentRow.get('[data-test="send-secure-link"]')
    expect(allowedSend.attributes('disabled')).toBeUndefined()
    expect(allowedSend.attributes('title')).toBeUndefined()
    expect(currentRow.find('[data-test="superseded-send-note"]').exists()).toBe(false)

    // Klik na zakázané tlačítko (mobilní karta bez `disabled` v jsdom apod.)
    // nesmí odeslání spustit ani obejít.
    await blockedSend.trigger('click')
    await flushPromises()
    expect(m.sendDocumentSecureLink).not.toHaveBeenCalled()
  })

  /*
   * Prázdná agenda a nenačtená agenda vedou uživatele k opačnému jednání
   * (vystav dokumenty vs. zkus to znovu), takže je nesmí kreslit stejně.
   */
  it('offers a retry instead of an empty state when the documents fail to load', async () => {
    m.listDocuments.mockRejectedValue(new Error('network'))

    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    expect(wrapper.find('[data-test="load-failed"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('payroll.documents.load_failed_hint')
    expect(wrapper.text()).not.toContain('payroll.documents.empty_description')

    m.listDocuments.mockResolvedValue({
      period: '2026-07',
      revisions: [],
      items: [],
      total: 0,
    })
    await wrapper.get('[data-test="load-failed"] [data-test="empty-state-cta"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="load-failed"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('payroll.documents.empty_description')
  })

  it('shows the empty state when the period genuinely has no document', async () => {
    m.listDocuments.mockResolvedValue({
      period: '2026-07',
      revisions: [],
      items: [],
      total: 0,
    })

    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    expect(wrapper.find('[data-test="load-failed"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('payroll.documents.empty_description')
  })

  /*
   * „Za období zatím není schválená revize." říkalo, co chybí, ne kde to
   * vzniká. Revize se schvaluje jedině v mzdových bězích, takže tam musí vést
   * odkaz — jinak se účetní proklikává menu a trefí jiné období.
   */
  it('u chybějící revize nabídne cestu do mzdových běhů, ne jen konstatování', async () => {
    m.listDocuments.mockResolvedValue({
      period: '2026-07',
      revisions: [],
      items: [],
      total: 0,
    })

    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    const link = wrapper.get('[data-test="revision-unavailable-link"]')
    expect(JSON.parse(link.attributes('data-to') ?? '{}')).toMatchObject({
      name: 'payroll-runs',
    })
  })

  /*
   * Zúžení přichází z odkazu na kartě zaměstnance, takže id zná jen adresní
   * řádek — uživatel ne. Lišta ho proto musí pojmenovat jménem, ne číslem.
   */
  it('names the person in the notice about a narrowing that returned nothing', async () => {
    m.routeQuery = { person: '31' }
    m.person.mockResolvedValue({ id: 31, full_name: 'Testovací Zaměstnanec' })
    m.listDocuments.mockResolvedValue({
      period: '2026-07',
      revisions: [],
      items: [],
      total: 0,
    })

    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    expect(wrapper.get('[data-test="payroll-focus-notice"]').text()).toContain(
      'payroll.agendas.focus.empty_named:{"name":"Testovací Zaměstnanec"}',
    )
  })

  it('falls back to a generic wording instead of the raw id when the name is unreachable', async () => {
    m.routeQuery = { person: '31' }
    m.person.mockRejectedValue(new Error('forbidden'))
    m.listDocuments.mockResolvedValue({
      period: '2026-07',
      revisions: [],
      items: [],
      total: 0,
    })

    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    const notice = wrapper.get('[data-test="payroll-focus-notice"]').text()
    expect(notice).toContain(
      'payroll.agendas.focus.missing_named:{"name":"payroll.agendas.focus.unknown_person"}',
    )
    expect(notice).not.toContain('"name":"31"')
  })

  it('hides the narrowing notice while the load has failed', async () => {
    m.routeQuery = { person: '31' }
    m.listDocuments.mockRejectedValue(new Error('network'))

    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    // Po výpadku nevíme, jestli zúžení něco vrátilo — tvrdit „nic tu není"
    // by byl stejný omyl jako prázdný stav.
    expect(wrapper.find('[data-test="payroll-focus-notice"]').text())
      .not.toContain('payroll.agendas.focus.missing')
    expect(wrapper.find('[data-test="load-failed"]').exists()).toBe(true)
  })

  /*
   * Hromadné rozeslání pásek: stovky lidí nejde obejít po jednom. Kdo se
   * nerozeslal, musí zůstat na stránce i s důvodem — jinak účetní neví, komu
   * pásku předat jinak.
   */
  it('rozešle pásky revize a vypíše, komu se neposlaly', async () => {
    const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(true)
    m.sendRevisionPayslips.mockResolvedValue({
      total: 3,
      queued: 1,
      already_queued: 1,
      skipped: [{
        document_id: 23,
        employee_id: 33,
        employee_name: 'Syntetická Papírová',
        reason: 'employee_prefers_paper',
        message: 'Zaměstnanec má v kartě zvolené předání na papíře.',
      }],
    })
    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    const loadsBefore = m.listDocuments.mock.calls.length
    await wrapper.get('[data-test="send-revision-payslips"]').trigger('click')
    await flushPromises()
    expect(m.listDocuments.mock.calls.length).toBe(loadsBefore + 1)

    expect(confirmSpy).toHaveBeenCalledOnce()
    expect(m.sendRevisionPayslips).toHaveBeenCalledWith(11, 12)
    const report = wrapper.get('[data-test="payslip-delivery-report"]')
    expect(report.text()).toContain('payroll.documents.payslip_delivery.summary')
    const skipped = wrapper.findAll('[data-test="payslip-delivery-skipped"]')
    expect(skipped).toHaveLength(1)
    expect(skipped[0].text()).toContain('Syntetická Papírová')
    expect(skipped[0].text()).toContain('payroll.documents.secure_delivery.reason.employee_prefers_paper')
    confirmSpy.mockRestore()
    wrapper.unmount()
  })

  it('bez potvrzení pásky nerozešle', async () => {
    const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(false)
    const wrapper = mount(PayrollDocuments)
    await flushPromises()

    await wrapper.get('[data-test="send-revision-payslips"]').trigger('click')
    await flushPromises()

    expect(m.sendRevisionPayslips).not.toHaveBeenCalled()
    confirmSpy.mockRestore()
    wrapper.unmount()
  })
})
