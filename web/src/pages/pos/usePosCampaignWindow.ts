import { useI18n } from 'vue-i18n'
import { formatDate } from '@/composables/useFormat'

export function usePosCampaignWindow() {
  const { t } = useI18n()
  return (from?: string | null, to?: string | null) => {
    if (from && to) return t('pos.pricing.campaign_range', { from: formatDate(from), to: formatDate(to) })
    if (from) return t('pos.pricing.campaign_since', { date: formatDate(from) })
    return to ? t('pos.pricing.campaign_until', { date: formatDate(to) }) : ''
  }
}
