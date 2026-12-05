import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import PdfCanvasViewer from '@/components/documents/PdfCanvasViewer.vue'

const { openPdfDocument } = vi.hoisted(() => ({ openPdfDocument: vi.fn() }))

vi.mock('@/utils/pdfPreview', () => ({ openPdfDocument }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

it('otevře náhradní PDF až po ukončení načítání chybějícího originálu', async () => {
  vi.stubGlobal('ResizeObserver', class {
    observe() {}
    disconnect() {}
  })
  let finishClosing!: () => void
  const closing = new Promise<void>(resolve => { finishClosing = resolve })
  const destroyOriginal = vi.fn(() => closing)
  openPdfDocument.mockImplementationOnce(() => ({
    promise: Promise.reject(new Error('Originál chybí')),
    destroy: destroyOriginal,
  })).mockImplementationOnce(() => ({
    promise: new Promise(() => {}),
    destroy: () => Promise.resolve(),
  }))
  const wrapper = mount(PdfCanvasViewer, { props: { src: '/original.pdf' } })
  try {
    await flushPromises()
    expect(wrapper.emitted('error')).toHaveLength(1)
    await wrapper.setProps({ src: '/vygenerovane.pdf' })
    await flushPromises()
    expect(destroyOriginal).toHaveBeenCalledOnce()
    expect(openPdfDocument).toHaveBeenCalledTimes(1)
    finishClosing()
    await flushPromises()
    expect(openPdfDocument).toHaveBeenNthCalledWith(2, '/vygenerovane.pdf')
  } finally {
    wrapper.unmount()
    vi.unstubAllGlobals()
  }
})
