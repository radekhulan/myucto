import { api } from '@/api/client'
import { downloadApiFilePost } from '@/utils/downloadFile'

export const MAX_DECLARATION_PEOPLE = 100

export type DeclarationDisability = 'none' | 'first_second' | 'third'
export type DeclarationChildOrder = 0 | 1 | 2 | 3

export interface DeclarationClaims {
  basic: boolean
  student?: boolean
  disability: DeclarationDisability
  ztp_p: boolean
  children: { id: number; order: DeclarationChildOrder }[]
}

export interface DeclarationRequest {
  employee_ids: number[]
  year: number
  month_from: number
  month_to: number
  late_declaration?: true
  claims?: (DeclarationClaims & { employee_id: number })[]
}

export interface DeclarationPerson {
  employee_id: number
  effective_on: string
  first_name: string
  last_name: string
  previous_name: string
  birth_number: string
  birth_date: string
  citizenship_country_code: string
  address: string
  postal_code: string
  employer_name: string
  employer_address: string
  nonresident: boolean
  tax_country: string
  tax_id: string
  document_number: string
  document_type: string
  document_country: string
  foreign_address: string
  warnings: string[]
  children: {
    id: number
    first_name: string
    last_name: string
    birth_number: string
    birth_date: string
    ztp_p: boolean
    adult_eligible: boolean
  }[]
  claims: DeclarationClaims
}

export interface DeclarationPreview {
  year: number
  month_from: number
  month_to: number
  pattern: number
  late_declaration?: boolean
  items: DeclarationPerson[]
}

const base = '/payroll/taxpayer-declarations'

export const payrollTaxpayerDeclarationsApi = {
  preview: (payload: DeclarationRequest, signal: AbortSignal) =>
    api.post<DeclarationPreview>(`${base}/preview`, payload, { signal }).then(response => response.data),
  download: (format: 'pdf' | 'zip', payload: DeclarationRequest, signal: AbortSignal) =>
    downloadApiFilePost(`${base}/${format}`, payload, `prohlaseni-poplatnika-${payload.year}.${format}`, signal),
}
