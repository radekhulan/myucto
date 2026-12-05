import { api } from '@/api/client'

export interface CompanyMessageWorkload {
  staff_action: number
  waiting_client: number
  mine: number
  unassigned: number
  overdue: number
}

export type CompanyMessageWorkloadFilter = 'action_required' | 'waiting_client' | 'mine' | 'unassigned' | 'overdue'

export function companyMessageWorkloadPath(filter: CompanyMessageWorkloadFilter): string {
  return '/documents/messages?workflow=' + filter
}

export async function fetchCompanyMessageWorkload() {
  return (await api.get<{ unread_topics: number; action_required: number; overdue: number }>('/document-messages/workload')).data
}
