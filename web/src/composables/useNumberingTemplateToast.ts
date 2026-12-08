import { useI18n } from 'vue-i18n'
import * as vueRouter from 'vue-router'
import { apiErrorMessage, numberingSettingsTarget } from '@/api/errors'
import { useToast } from '@/composables/useToast'

/**
 * Chyba „chybí šablona číselné řady" s proklikem do Nastavení → Číslování faktur.
 *
 * Vystavení dokladu bez šablony čísla dřív skončilo obecnou chybou serveru a uživatel
 * nevěděl, že má nastavit číslování. Composable vrací jednu funkci: zavolá se místo
 * `toast.error(...)` a sama pozná, jestli o tuhle chybu jde. Když ano, přeloží hlášku
 * a přidá tlačítko, které otevře číslování faktur. Když ne, je to obyčejný chybový toast.
 * Stejný vzor jako {@see useAccountingPeriodToast}.
 */
export function useNumberingTemplateToast() {
  const toast = useToast()
  let router: ReturnType<typeof vueRouter.useRouter> | undefined
  try {
    router = typeof vueRouter.useRouter === 'function'
      ? vueRouter.useRouter()
      : undefined
  } catch {
    router = undefined
  }
  const { t } = useI18n()

  return function showIssueError(error: unknown, fallback: string): void {
    const target = numberingSettingsTarget(error)
    if (target === null) {
      toast.error(apiErrorMessage(error, fallback))
      return
    }
    const message = t('invoice.numbering_template_missing')
    if (router === undefined) {
      toast.error(message)
      return
    }
    toast.error(message, {
      label: t('invoice.numbering_template_missing_action'),
      handler: () => void router.push(target),
    })
  }
}
