import { onScopeDispose, ref, shallowRef } from 'vue'
import type { StatementParams } from '@/api/accounting'

export interface TurnoverConflict {
  code: 'net_turnover_membership_conflict'
  mapping_fiscal_year?: number
  mapping_period_id?: number
  difference?: number
  accounts?: {
    account_code: string
    name: string
    issues: string[]
    nature_amount: number | null
    purpose_amount: number | null
  }[]
}

export function useStatementPreview() {
  const loading = ref(false)
  const turnoverConflict = shallowRef<TurnoverConflict | null>(null)
  let sequence = 0
  onScopeDispose(() => { sequence++ })

  function beginPreview() {
    const id = ++sequence
    const current = () => sequence === id
    loading.value = true
    turnoverConflict.value = null

    async function fetch<T>(request: (params: StatementParams) => Promise<T>, params: StatementParams): Promise<T> {
      try {
        return await request(params)
      } catch (e) {
        const response = (e as { response?: { status: number; data?: { error?: TurnoverConflict } } } | null)?.response
        const error = response?.data?.error
        if (!current() || params.scope !== 'auto' || response?.status !== 422 || error?.code !== 'net_turnover_membership_conflict') throw e
        const report = await request({ ...params, scope: 'full' })
        if (current()) turnoverConflict.value = error
        return report
      }
    }

    return { current, fetch, finish: () => { if (current()) loading.value = false } }
  }

  return { loading, turnoverConflict, beginPreview }
}
