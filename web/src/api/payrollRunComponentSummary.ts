import { api } from './client'
import { downloadApiFile } from '@/utils/downloadFile'

export interface PayrollRunComponentSummary {
  run_id: number
  period_start: string
  revision_id: number | null
  revision_no: number | null
  revision_status: string | null
  has_result: boolean
  items: {
    code: string
    name: string
    employee_count: number
    input_count: number
    amount_minor: number
  }[]
  total_minor: number
}

export const payrollRunComponentSummaryApi = {
  load: (runId: number) => api.get<PayrollRunComponentSummary>(`/payroll/runs/${runId}/component-summary`)
    .then(response => response.data),
  download: (runId: number, revisionNo: number | null) => downloadApiFile(
    `/payroll/runs/${runId}/component-summary?format=xlsx`,
    `mzdove-slozky-${runId}-revize-${revisionNo ?? 0}.xlsx`,
  ),
}
