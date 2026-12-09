import { defineComponent, h } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const mocks = vi.hoisted(() => ({
  download: vi.fn(),
  toastError: vi.fn(),
}))

vi.mock('@/utils/downloadFile', () => ({ downloadApiFile: mocks.download }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: mocks.toastError, success: vi.fn() }) }))

import { useBookDownloadActions } from '../useBookDownloadActions'

function setup(show = true) {
  let api!: ReturnType<typeof useBookDownloadActions>
  mount(defineComponent({
    setup() {
      api = useBookDownloadActions({
        labelKey: 'invoice.book_issued',
        urlFor: f => `/api/invoices/book?format=${f}`,
        fallbackFilename: 'kniha',
        show: () => show,
        keyPrefix: 'invoice-book',
      })
      return () => h('div')
    },
  }), {
    global: { plugins: [createI18n({ legacy: false, locale: 'cs', missingWarn: false, fallbackWarn: false, messages: { cs: { invoice: { book_issued: 'Kniha vystavených faktur' } } } })] },
  })
  return api
}

describe('Kniha dokladů v nabídce „…"', () => {
  beforeEach(() => {
    mocks.download.mockReset()
    mocks.toastError.mockReset()
  })

  it('nabízí PDF a XLSX jako položky nabídky pod nadpisem knihy', () => {
    const items = setup().actions()
    expect(items.map(a => a.key)).toEqual(['invoice-book-pdf', 'invoice-book-xlsx'])
    expect(items.every(a => a.tier === 'overflow' && a.group === 'Kniha vystavených faktur')).toBe(true)
  })

  it('bez oprávnění položky skryje', () => {
    expect(setup(false).actions().every(a => !a.show)).toBe(true)
  })

  it('stáhne knihu ve zvoleném formátu', async () => {
    mocks.download.mockResolvedValue(undefined)
    const api = setup()
    api.actions()[1].run!()
    await flushPromises()
    expect(mocks.download).toHaveBeenCalledWith('/api/invoices/book?format=xlsx', 'kniha.xlsx')
  })

  it('chybu stažení oznámí', async () => {
    mocks.download.mockRejectedValue({ response: { data: { error: { message: 'Chyba serveru' } } } })
    setup().actions()[0].run!()
    await flushPromises()
    expect(mocks.toastError).toHaveBeenCalledWith('Chyba serveru')
  })
})
