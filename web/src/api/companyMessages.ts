import { api } from '@/api/client'

export const companyMessagesPath = '/documents/messages'
export const unreadCompanyMessagesPath = '/documents/messages?unread=1'

const endpoint = '/document-messages'

export type CompanyMessageList = 'active' | 'unread' | 'archived'

export interface CompanyMessageTopic {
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
}

type Conversation = Pick<CompanyMessageTopic, 'id' | 'title'> & {
  is_archived: boolean
  messages: CompanyMessage[]
  next_before: number | null
}

export const companyMessagesApi = {
  async unread() {
    return (await api.get<{ unread_topics: number }>(endpoint + '/unread')).data.unread_topics
  },
  async list(view: CompanyMessageList, before?: number) {
    return (await api.get<{ items: CompanyMessageTopic[]; next_before: number | null }>(endpoint, {
      params: { unread: view === 'unread' ? '1' : undefined, archived: view === 'archived' ? '1' : undefined, before },
    })).data
  },
  async get(id: number, before?: number) {
    return (await api.get<Conversation>(endpoint + '/' + id, { params: { before } })).data
  },
  async send(topic: number | null, title: string, body: string, file: File | null) {
    const url = topic === null ? endpoint : endpoint + '/' + topic + '/replies'
    const values = topic === null ? { title, body } : { body }
    if (!file) return (await api.post<{ topic_id: number }>(url, values)).data

    const form = new FormData()
    for (const [key, value] of Object.entries(values)) form.append(key, value)
    form.append('file', file)
    return (await api.post<{ topic_id: number }>(url, form, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })).data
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
