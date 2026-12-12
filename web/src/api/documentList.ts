export interface DocumentListFilterParams {
  advanced_filter?: string
  global_dimension_value_id?: string
  global_dimension_descendants?: '0'
  summary_field?: string
  summary_selection?: string
  filter_options?: string
  filter_option_search?: string
}
export interface DocumentListAmountSummary {
  currency: string
  count: number
  sum: string | null
  avg: string | null
  min: string | null
  max: string | null
}
export interface DocumentListInsights {
  filtered?: DocumentListAmountSummary[]
  selected?: DocumentListAmountSummary[]
  options?: string[]
  more_options?: boolean
}
