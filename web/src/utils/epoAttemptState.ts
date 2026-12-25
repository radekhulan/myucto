import type { EpoAttempt } from '@/api/epoSubmissions'

export const INCOME_TAX_FORMS = ['dppdp9', 'dppd10', 'dpfdp5', 'dpfdp7']
export const EPO_XML_UPLOAD_URL = 'https://adisspr.mfcr.cz/dpr/adis/idpr_epo/epo2/uvod/nacteni_souboru.faces'

type AttemptState = Pick<EpoAttempt, 'channel' | 'epo_environment' | 'status'>

export function hasUnresolvedProductionDirectAttempt(attempts: AttemptState[]): boolean {
  return attempts.some(attempt =>
    attempt.channel === 'epo_direct'
    && attempt.epo_environment === 'production'
    && ['submitting', 'processing', 'uncertain', 'confirmed'].includes(attempt.status),
  )
}
