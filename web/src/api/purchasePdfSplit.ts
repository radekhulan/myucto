import type { AiExtractResult } from './integrations'

export interface PdfPagePlan {
  page_count: number
  ranges: string[]
  uncertain: boolean
  splittable: boolean
}

export interface PdfPart extends Partial<AiExtractResult> {
  range: string
}

export interface PdfSplitResult {
  pdf_parts: PdfPart[]
  purchase_invoice_id?: number | null
}

export function splitReviewIds(parts: PdfPart[]): number[] {
  return parts.flatMap(part => part.purchase_invoice_id && !part.duplicate && !part.target_supplier_id && !part.error
    ? [part.purchase_invoice_id]
    : [])
}
