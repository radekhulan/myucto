import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const api = vi.hoisted(() => ({
  getAiExtractionStatus: vi.fn(),
  extractPdfAiIssued: vi.fn(),
}))
vi.mock('@/api/integrations', () => ({ integrationsApi: api }))
vi.mock('vue-i18n', async importOriginal => ({ ...await importOriginal<typeof import('vue-i18n')>(), useI18n: () => ({ t: (key: string) => key, te: () => false, locale: { value: 'cs' } }) }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }), RouterLink: { template: '<a><slot /></a>' } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), info: vi.fn() }) }))

import SalesAiImport from '../SalesAiImport.vue'

describe('AI import vydaných faktur: dávka', () => {
  it('u selhaného souboru ukáže důvod z odpovědi serveru', async () => {
    api.getAiExtractionStatus.mockResolvedValue({ ai_provider: 'openai', providers: { openai: { configured: true, default_model: 'm', models: ['m'] } } })
    api.extractPdfAiIssued
      .mockRejectedValueOnce({ response: { data: { error: { message: 'AI extrakce neprošla validací: položka 1 nemá cenu' } } } })
      .mockResolvedValueOnce({ ok: true, invoice_id: 7 })
    const wrapper = mount(SalesAiImport, { global: { stubs: { AiNotConfiguredNotice: true, MergeDocumentsPanel: true, CapturePhotoButton: true, RouterLink: true } } })
    await flushPromises()

    const input = wrapper.get('input[type=file]')
    const files = [new File(['%PDF'], 'fa 26379.pdf', { type: 'application/pdf' }), new File(['%PDF'], 'fa 26381.pdf', { type: 'application/pdf' })]
    Object.defineProperty(input.element, 'files', { value: files, configurable: true })
    await input.trigger('change')
    await wrapper.findAll('button').find(b => b.text() === 'integrations.ai.batch_run')!.trigger('click')
    await flushPromises()

    const errors = wrapper.findAll('[data-test=ai-batch-error]')
    expect(errors).toHaveLength(1)
    expect(errors[0]!.text()).toContain('fa 26379.pdf')
    expect(errors[0]!.text()).toContain('položka 1 nemá cenu')
  })
})
