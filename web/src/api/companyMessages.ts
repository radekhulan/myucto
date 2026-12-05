import { api } from '@/api/client'
import type { CompanyMessageContextRef } from '@/api/companyMessageContext'

export const companyMessagesPath = '/documents/messages'
export const unreadCompanyMessagesPath = '/documents/messages?unread=1'

const endpoint = '/document-messages'

export type CompanyMessageList = 'active' | 'unread' | 'archived'

export const companyMessageStatuses = ['open', 'waiting_accountant', 'waiting_client', 'resolved'] as const
export type CompanyMessageStatus = typeof companyMessageStatuses[number]
export const companyMessageFilters = [...companyMessageStatuses, 'mine', 'unassigned', 'overdue', 'action_required'] as const
export type CompanyMessageFilter = typeof companyMessageFilters[number]

interface CompanyMessageWorkflow {
  workflow_status: CompanyMessageStatus
  workflow_version?: number
  assignee_user_id?: number | null
  assignee_name?: string | null
  due_on: string | null
  is_overdue: boolean
  notify_by_email?: boolean
}

export interface CompanyMessageAssignee {
  id: number
  name: string
}

export interface CompanyMessageDeadlineCalendar {
  month: string | null
  today: string
  previous_month: string | null
  next_month: string | null
  items: { id: number; title: string; due_on: string }[]
}

export interface CompanyMessageWorkflowUpdate {
  workflow_version: number
  workflow_status?: CompanyMessageStatus
  assignee_user_id?: number | null
  due_on?: string | null
  notify_by_email?: boolean
}

export interface CompanyMessageTopic extends CompanyMessageWorkflow {
  id: number
  title: string
  last_message_id: number
  last_activity_at: string
  unread: boolean
}

export interface CompanyMessage {
  id: number
  author_id: number | null
  author_name: string | null
  author_type: 'client' | 'staff'
  body: string
  created_at: string
  attachment_name: string | null
  is_internal: boolean
}

type Conversation = CompanyMessageWorkflow & Pick<CompanyMessageTopic, 'id' | 'title'> & {
  is_archived: boolean
  messages: CompanyMessage[]
  next_before: number | null
}

export const companyMessagesApi = {
  async unread() {
    return (await api.get<{ unread_topics: number }>(endpoint + '/unread')).data.unread_topics
  },
  async latestOpen() {
    return (await api.get<{ topic_id: number | null }>(endpoint + '/latest-open')).data.topic_id
  },
  async deadlines(month?: string) {
    return (await api.get<CompanyMessageDeadlineCalendar>(endpoint + '/deadlines', { params: { month } })).data
  },
  async list(view: CompanyMessageList, before?: number, workflow?: CompanyMessageFilter, search?: string) {
    return (await api.get<{ items: CompanyMessageTopic[]; next_before: number | null }>(endpoint, {
      params: { unread: view === 'unread' ? '1' : undefined, archived: view === 'archived' ? '1' : undefined, before, workflow, search },
    })).data
  },
  async get(id: number, before?: number) {
    return (await api.get<Conversation>(endpoint + '/' + id, { params: { before } })).data
  },
  async send(topic: number | null, title: string, body: string, file: File | null,
    options: { expectsReply?: boolean; internal?: boolean; context?: CompanyMessageContextRef | null; notifyByEmail?: boolean; dueOn?: string } = {}) {
    const url = topic === null ? endpoint : endpoint + '/' + topic + '/replies'
    const values: Record<string, string> = topic === null ? { title, body } : { body }
    if (options.expectsReply) values.expects_reply = '1'
    if (options.internal) values.internal = '1'
    if (topic === null && options.notifyByEmail !== undefined) values.notify_by_email = options.notifyByEmail ? '1' : '0'
    if (topic === null && options.dueOn) values.due_on = options.dueOn
    if (topic === null && options.context) {
      values.context_type = options.context.kind
      values.context_id = String(options.context.target_id)
    }
    if (!file) return (await api.post<{ topic_id: number }>(url, values)).data

    const form = new FormData()
    for (const [key, value] of Object.entries(values)) form.append(key, value)
    form.append('file', file)
    return (await api.post<{ topic_id: number }>(url, form, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })).data
  },
  async assignees() {
    return (await api.get<{ items: CompanyMessageAssignee[] }>(endpoint + '/assignees')).data.items
  },
  async updateWorkflow(topic: number, patch: CompanyMessageWorkflowUpdate) {
    await api.post(endpoint + '/' + topic + '/workflow', patch)
  },
  async markRead(topic: number, messageId: number) {
    await api.post(endpoint + '/' + topic + '/read', { message_id: messageId })
  },
  async setArchived(topic: number, archived: boolean) {
    await api.post(endpoint + '/' + topic + '/' + (archived ? 'archive' : 'restore'))
  },
  async remove(topic: number) {
    await api.delete(endpoint + '/' + topic)
  },
  attachmentPath(topic: number, messageId: number) {
    return endpoint + '/' + topic + '/attachments/' + messageId
  },
}
