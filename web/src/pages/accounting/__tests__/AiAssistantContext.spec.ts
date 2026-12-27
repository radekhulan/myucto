import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { computed, defineComponent, h } from 'vue'
import { buildAskForm, type AiAskResponse, type AiAssistantContext } from '@/api/aiAssistant'
import AiAssistant from '@/pages/accounting/AiAssistant.vue'
import { useAssistantEntry } from '@/composables/useAssistantEntry'
import { assistantPath, readAssistantEntry } from '@/utils/aiAssistantContext'
import { windowContextKey } from '@/workspace/windowContext'

const mocks = vi.hoisted(() => ({
  status: vi.fn(), ask: vi.fn(), progress: vi.fn(), manual: vi.fn(), conversations: vi.fn(),
  toast: vi.fn(), replace: vi.fn(), push: vi.fn(), query: {} as Record<string, string>,
  canWrite: vi.fn(),
}))

vi.mock('@/api/aiAssistant', async importOriginal => ({
  ...await importOriginal<typeof import('@/api/aiAssistant')>(),
  aiAssistantApi: mocks,
}))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ user: { id: 8 }, canRead: () => true, canWrite: mocks.canWrite }) }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplierId: 2, currentSupplier: { name: 'Test', company_name: 'Test', accounting_mode: 'double_entry' } }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: mocks.toast, warning: mocks.toast }) }))
vi.mock('vue-router', () => ({
  useRoute: () => ({ query: mocks.query, fullPath: '/accounting/saldo?account=324' }),
  useRouter: () => ({ replace: mocks.replace, push: mocks.push, resolve: (path: string) => ({ matched: [{ name: path }] }) }),
}))
vi.mock('vue-i18n', async importOriginal => ({ ...await importOriginal<typeof import('vue-i18n')>(), useI18n: () => ({
  t: (key: string) => key, tm: () => [], rt: (value: string) => value,
}) }))
vi.mock('@/pages/other-items/LoanPlanImport.vue', () => ({ default: { template: '<div data-test="loan-import-dialog" />' } }))
vi.mock('@/components/ai/AiJournalProposal.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/ai/AiOtherItemProposal.vue', () => ({ default: { template: '<div />' } }))
vi.mock('@/components/ai/AiInternalDocumentProposal.vue', () => ({ default: { template: '<div />' } }))

const context: AiAssistantContext = {
  kind: 'saldo', account: '324', account_match: 'prefix', period_id: 14, as_of: '2099-11-30',
  intent: 'explain_difference',
}
const origin = '/accounting/saldo?account=324&as_of=2099-11-30'
const entry = { context, origin }
const stubs = { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } }
const status = {
  available: true, reason: null, provider: 'Test', model: 'test-model', supports_files: true,
  supports_tools: true, models: ['other-model'], sources: { manual: true, data: true, attachments: true },
}

beforeEach(() => {
  vi.clearAllMocks()
  sessionStorage.clear()
  mocks.status.mockResolvedValue(status)
  mocks.canWrite.mockReturnValue(false)
  mocks.conversations.mockResolvedValue([])
  mocks.progress.mockResolvedValue({ stage: 'reading_data', step: 3 })
})

function mountEntry(openRight?: () => boolean) {
  const Launcher = defineComponent({
    setup() {
      const assistant = useAssistantEntry()
      return () => h('div', [h('button', { onClick: () => assistant.open(context, undefined, origin) }, 'Open'),
        assistant.entry.value ? h('p', assistant.entry.value.origin) : null])
    },
  })
  return mount(Launcher, {
    global: { provide: { [windowContextKey as symbol]: {
      paneId: computed(() => 'primary'), active: computed(() => true),
      root: document.body, portal: document.body, openRight,
    } } },
  })
}

describe('Vstup z agendy do asistenta', () => {
  it('pro široký panel ukládá výběr pod neprůhledným tokenem a jiná firma ho nepřečte', async () => {
    const openRight = vi.fn(() => true)
    const wrapper = mountEntry(openRight)
    await wrapper.get('button').trigger('click')
    const [[to]] = openRight.mock.calls as unknown as [[{ name: string; query: Record<string, string> }]]
    expect(to.name).toBe('accounting-ai-assistant')
    expect(Object.keys(to.query)).toEqual(['context'])
    expect(readAssistantEntry(to.query.context, '8:2')).toEqual(entry)
    expect(readAssistantEntry(to.query.context, '8:3')).toBeNull()
    expect(readAssistantEntry(to.query.context, '9:2')).toBeNull()
    expect(wrapper.find('p').exists()).toBe(false)
    wrapper.unmount()
  })

  it('v úzkém panelu předá výběr do dialogu bez navigace z dokladu', async () => {
    const wrapper = mountEntry(() => false)
    await wrapper.get('button').trigger('click')
    expect(wrapper.get('p').text()).toBe(origin)
    expect(mocks.push).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('oddělí návratovou adresu od multipart a odešle výslovné odebrání kontextu', () => {
    const input = { question: 'Vysvětli rozdíl', history: [], files: [], documentIds: [], includeChart: false }
    const form = buildAskForm({ ...input, context, requestId: 'aa', conversationId: 3 })
    expect(JSON.parse(String(form.get('context')))).toEqual(context)
    expect(form.get('request_id')).toBe('aa')
    expect(form.get('history')).toBeNull()
    expect(buildAskForm({ ...input, context: null }).get('context')).toBe('null')
    expect(assistantPath('//example.test/path')).toBeNull()
    expect(assistantPath('/\\example.test')).toBeNull()
    expect(assistantPath('/bank/12?tx=7&detail=1')).toBe('/bank/12?tx=7&detail=1')
  })
})

describe('Kontext v konverzaci', () => {
  it('zobrazuje skutečný krok serveru, ověřený desetinný řetězec a umožní odebrat kontext', async () => {
    let answer!: (result: AiAskResponse) => void
    mocks.ask.mockImplementationOnce(() => new Promise<AiAskResponse>(resolve => { answer = resolve }))
    const wrapper = mount(AiAssistant, { props: { entry }, global: { stubs } })
    await flushPromises()
    expect(wrapper.get('[data-test="ai-assistant-context"]').text()).toContain('CZK')
    await wrapper.get('textarea').setValue('Vysvětli rozdíl')
    await wrapper.get('[data-test="ai-assistant-send"]').trigger('click')
    await flushPromises()
    expect(mocks.ask.mock.calls[0]?.[0].context).toEqual(context)
    expect(mocks.progress).toHaveBeenCalledWith(mocks.ask.mock.calls[0]?.[0].requestId, expect.any(AbortSignal))
    expect(wrapper.text()).toContain('accounting.ai_assistant.stages.reading_data')
    const response: AiAskResponse = {
      answer: 'Výsledek', verified: [{ label: 'Rozdíl', value: '10000.0000 CZK', url: origin, source: 'Saldokonto' }],
      context, journal_entries: [], document_suggestions: [], warnings: [], provider: 'Test', model: 'test-model',
      usage: { input_tokens: 0, output_tokens: 0 }, conversation_id: 5,
    }
    answer(response)
    await flushPromises()
    expect(wrapper.get('[data-test="ai-verified-values"]').text()).toContain('10000.0000 CZK')
    await wrapper.get('[data-test="ai-context-remove"]').trigger('click')
    mocks.ask.mockResolvedValueOnce({ ...response, context: null })
    await wrapper.get('textarea').setValue('Jak funguje deník?')
    await wrapper.get('[data-test="ai-assistant-send"]').trigger('click')
    expect(mocks.ask.mock.calls[1]?.[0]).toMatchObject({ context: null, conversationId: 5 })
    await flushPromises()
    expect(mocks.replace).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('nabídne místní vyhledávání v manuálu při nedostupném poskytovateli', async () => {
    mocks.status.mockResolvedValueOnce({ ...status, available: false, sources: { manual: true, data: false, attachments: false } })
    mocks.manual.mockResolvedValueOnce([{ section_id: 'a', title: 'Ruční zápis', url: '/manual?ch=52', snippet: 'Postup', chapter: 'Deník' }])
    const wrapper = mount(AiAssistant, { global: { stubs } })
    await flushPromises()
    const search = wrapper.get('[data-test="ai-manual-search"]')
    await search.get('input').setValue('deník')
    await search.get('form').trigger('submit')
    await flushPromises()
    expect(search.findAll('a').map(link => link.attributes('href'))).toContain('/manual?ch=52')
    expect(wrapper.get('[data-test="ai-source-availability"]').text()).toContain('accounting.ai_assistant.availability.unavailable')
    expect(mocks.ask).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('zpřístupní import splátkového plánu jen v nabídce u příloh a s právem zápisu', async () => {
    const restricted = mount(AiAssistant, { global: { stubs } })
    await flushPromises()
    expect(restricted.find('[data-test="ai-attachment-options"]').exists()).toBe(false)
    restricted.unmount()

    mocks.canWrite.mockImplementation(key => key === 'other_items')
    const wrapper = mount(AiAssistant, { props: { entry }, global: { stubs } })
    await flushPromises()
    const options = wrapper.get('[data-test="ai-assistant-composer"]').get('[data-test="ai-attachment-options"]')
    expect(options.attributes('open')).toBeUndefined()
    expect(options.get('summary').text()).toContain('accounting.ai_assistant.more_attachments')
    options.element.setAttribute('open', '')
    await options.get('[data-test="ai-assistant-loan-import"]').trigger('click')
    expect(wrapper.find('[data-test="loan-import-dialog"]').exists()).toBe(true)
    wrapper.unmount()
  })
})
