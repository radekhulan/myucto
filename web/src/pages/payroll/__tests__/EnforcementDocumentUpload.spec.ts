import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import EnforcementDocumentUpload from '../EnforcementDocumentUpload.vue'

const m = vi.hoisted(() => ({ upload: vi.fn(), get: vi.fn(), error: vi.fn() }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/api/documents', () => ({ documentsApi: { upload: m.upload, get: m.get } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: m.error, success: vi.fn() }) }))

async function choose() {
  const wrapper = mount(EnforcementDocumentUpload)
  const input = wrapper.get('[data-test="enforcement-document-file"]')
  const file = new File(['x'], 'rozhodnuti.pdf', { type: 'application/pdf' })
  Object.defineProperty(input.element, 'files', { value: [file] })
  await input.trigger('change')
  await flushPromises()
  return { wrapper, file }
}

describe('EnforcementDocumentUpload', () => {
  beforeEach(() => vi.clearAllMocks())

  it('nahraný dokument rovnou předá k výběru', async () => {
    m.upload.mockResolvedValue({ created: 1, root_ids: [83], skipped: [], errors: [] })
    m.get.mockResolvedValue({ id: 83, title: 'Rozhodnutí' })
    const { wrapper, file } = await choose()
    expect(m.upload).toHaveBeenCalledWith([file], { zipMode: 'keep' })
    expect(wrapper.emitted('uploaded')).toEqual([[{ id: 83, title: 'Rozhodnutí' }]])
  })

  it('odmítnutý soubor nic nevybere a řekne to', async () => {
    m.upload.mockResolvedValue({ created: 0, root_ids: [], skipped: [], errors: [{ name: 'x', reason: 'type' }] })
    const { wrapper } = await choose()
    expect(wrapper.emitted('uploaded')).toBeUndefined()
    expect(m.error).toHaveBeenCalledWith('payroll.enforcement.document_upload_failed')
  })
})
