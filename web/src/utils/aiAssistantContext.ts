import { AI_CONTEXT_KINDS, type AiAssistantContext } from '@/api/aiAssistant'

export interface AiAssistantEntry {
  context: AiAssistantContext
  origin: string
  label?: string
}

interface EntryRecord extends AiAssistantEntry {
  scope: string
}

const STORAGE_KEY = 'myucto.aiAssistant.entries'
const ENTRY_LIMIT = 12
const TOKEN_PATTERN = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i

function entries(): Record<string, EntryRecord> {
  try {
    const stored = JSON.parse(sessionStorage.getItem(STORAGE_KEY) ?? '{}')
    return stored && typeof stored === 'object' && !Array.isArray(stored) ? stored : {}
  } catch {
    return {}
  }
}

export function assistantPath(value: string | null | undefined): string | null {
  if (!value || !/^\/(?!\/)/.test(value) || /[\\\u0000-\u0020]|%(?:2f|5c)/i.test(value.split(/[?#]/, 1)[0] ?? '')) return null
  const url = new URL(value, 'https://assistant.invalid')
  return url.origin === 'https://assistant.invalid' ? `${url.pathname}${url.search}${url.hash}` : null
}

export function assistantOrigin(path: string, query: Record<string, string | number | null | undefined | (string | null)[]>): string {
  const search = new URLSearchParams()
  for (const [key, value] of Object.entries(query)) {
    for (const item of Array.isArray(value) ? value : [value]) {
      if (item != null) search.append(key, String(item))
    }
  }
  return search.size ? `${path}?${search}` : path
}

export function rememberAssistantEntry(entry: AiAssistantEntry, scope: string): string | null {
  try {
    const token = crypto.randomUUID()
    const saved = Object.entries(entries()).slice(1 - ENTRY_LIMIT)
    saved.push([token, { ...entry, scope }])
    sessionStorage.setItem(STORAGE_KEY, JSON.stringify(Object.fromEntries(saved)))
    return token
  } catch {
    return null
  }
}

export function readAssistantEntry(token: unknown, scope: string): AiAssistantEntry | null {
  if (typeof token !== 'string' || !TOKEN_PATTERN.test(token)) return null
  const entry = entries()[token]
  if (!entry || entry.scope !== scope || !AI_CONTEXT_KINDS.includes(entry.context?.kind) || !assistantPath(entry.origin)) return null
  return { context: entry.context, origin: entry.origin, label: entry.label }
}

export function sourceBlocksPosting(context: AiAssistantContext | null | undefined): boolean {
  if (!context) return false
  return Boolean(context.id || context.ids?.length) || [
    'invoice', 'purchase_invoice', 'bank_transaction', 'journal_entry', 'stock', 'cash',
    'vat', 'vat_control', 'income_tax', 'monthly_check', 'closing', 'saldo',
  ].includes(context.kind)
}
