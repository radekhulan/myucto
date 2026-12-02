import { api } from './client'

export type LoanPlanComponent = 'principal' | 'interest' | 'fee'
export type LoanPlanQuality = 'documented' | 'estimate' | 'unknown'

export interface LoanPlanRow {
  loan_reference: string
  due_on: string
  component: LoanPlanComponent
  amount: number | null
  quality: LoanPlanQuality
}

export interface LoanPlanDetail {
  item_id: number
  loan_reference: string
  rows: (Omit<LoanPlanRow, 'loan_reference'> & { source_document_id: number | null; source_title: string | null })[]
}

export interface LoanPlanImportResult {
  preview: boolean
  created_plans: number
  inserted_rows: number
  duplicate_rows: number
  unknown_rows: number
  estimate_rows: number
  conflicts: { loan_reference: string; due_on: string | null; component: LoanPlanComponent | null; reason: string }[]
  plans: { id: number | null; loan_reference: string; known_amount: number | null; row_count: number }[]
}

export const otherItemLoanPlansApi = {
  import: (sourceDocumentId: number, preview: boolean) =>
    api.post<LoanPlanImportResult>('/accounting/other-items/loan-plan-import', {
      source_document_id: sourceDocumentId, preview,
    }).then(response => response.data),
  get: (itemId: number) =>
    api.get<LoanPlanDetail>(`/accounting/other-items/${itemId}/loan-plan`).then(response => response.data),
}
