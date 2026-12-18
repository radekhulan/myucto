import type { RouteLocationRaw } from 'vue-router'

const cloneEditors = {
  internal: 'accounting-internal-document-new',
  purchase: 'purchase-invoice-new',
  cash: 'accounting-cash-new',
} as const

export type CloneDocumentKind = keyof typeof cloneEditors

export function documentCloneRoute(kind: CloneDocumentKind, id: number): RouteLocationRaw {
  return { name: cloneEditors[kind], query: { copy_from: String(id) } }
}

export function documentCloneSource(value: unknown): number | undefined {
  if (typeof value !== 'string' || !/^\d+$/.test(value)) return undefined
  const id = Number(value)
  return Number.isSafeInteger(id) && id > 0 ? id : undefined
}
