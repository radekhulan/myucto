import { api } from './client'
import type { PayrollRelationType } from './payroll'

export type PayrollAgreementType = Extract<PayrollRelationType, 'dpp' | 'dpc'>

export interface PayrollAgreementTemplateInput {
  name: string
  active: boolean
  relation_type: PayrollAgreementType
  remuneration_type: 'hourly' | 'monthly'
  hourly_rate_minor: number | null
  monthly_gross_minor: number | null
  weekly_hours: string | null
  work_place: string | null
  regular_workplace: string | null
}

export interface PayrollAgreementTemplate extends PayrollAgreementTemplateInput {
  id: number
  row_version: number
}

export const payrollAgreementTemplatesApi = {
  list: () => api.get<{ templates: PayrollAgreementTemplate[] }>('/payroll/agreement-templates')
    .then(({ data }) => data.templates),
  create: (input: PayrollAgreementTemplateInput) =>
    api.post<{ template: PayrollAgreementTemplate }>('/payroll/agreement-templates', input)
      .then(({ data }) => data.template),
  update: (id: number, input: PayrollAgreementTemplateInput & { row_version: number }) =>
    api.put<{ template: PayrollAgreementTemplate }>(`/payroll/agreement-templates/${id}`, input)
      .then(({ data }) => data.template),
}
