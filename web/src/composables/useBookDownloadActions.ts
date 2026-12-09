import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ActionItem } from '@/components/ui/ActionBar.vue'
import { useToast } from '@/composables/useToast'
import { downloadApiFile } from '@/utils/downloadFile'

export type BookFormat = 'pdf' | 'xlsx'

export interface BookDownloadOptions {
  /** Klíč překladu nadpisu skupiny v nabídce „…", např. `invoice.book_issued`. */
  labelKey: string
  /** URL knihy pro aktuální filtr seznamu. */
  urlFor: (format: BookFormat) => string
  fallbackFilename: string
  /** Podmínka zobrazení (oprávnění ke čtení agendy). */
  show?: () => unknown
  keyPrefix?: string
}

/**
 * Kniha dokladů jako dvě položky nabídky „…" (PDF a XLSX) pod nadpisem knihy.
 * Kniha se stahuje zřídka, proto nezabírá místo v hlavičce seznamu.
 */
export function useBookDownloadActions(options: BookDownloadOptions) {
  const { t } = useI18n()
  const toast = useToast()
  const busy = ref<BookFormat | null>(null)
  const prefix = options.keyPrefix ?? 'book'

  async function download(format: BookFormat) {
    if (busy.value !== null) return
    busy.value = format
    try {
      await downloadApiFile(options.urlFor(format), `${options.fallbackFilename}.${format}`)
    } catch (e: any) {
      toast.error(e?.response?.data?.error?.message || t('invoice.book_failed'))
    } finally {
      busy.value = null
    }
  }

  function actions(): ActionItem[] {
    const show = options.show ? options.show() : true
    return [
      {
        key: `${prefix}-pdf`,
        label: t('invoice.book_pdf'),
        icon: 'download',
        tier: 'overflow',
        group: t(options.labelKey),
        title: t('invoice.book_scope'),
        show,
        loading: busy.value === 'pdf',
        disabled: busy.value !== null,
        run: () => { void download('pdf') },
      },
      {
        key: `${prefix}-xlsx`,
        label: t('invoice.book_xlsx'),
        icon: 'table',
        tier: 'overflow',
        group: t(options.labelKey),
        title: t('invoice.book_scope'),
        show,
        loading: busy.value === 'xlsx',
        disabled: busy.value !== null,
        run: () => { void download('xlsx') },
      },
    ]
  }

  return { actions, download, busy }
}
