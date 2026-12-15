import type { GastroPickupBoard } from '@/api/posGastro'

export const posPickupDisplayPath = '/pos/pickup'

export interface PosPickupSnapshot extends GastroPickupBoard {
  available: boolean
}

function numbers(value: unknown): number[] | null {
  if (!Array.isArray(value) || value.length > 100) return null
  return value.every(id => Number.isSafeInteger(id) && id > 0) ? [...new Set(value)] : null
}

export function readPosPickupSnapshot(value: unknown): PosPickupSnapshot | null {
  if (!value || typeof value !== 'object') return null
  const snapshot = value as Partial<PosPickupSnapshot>
  if (typeof snapshot.available !== 'boolean') return null
  const waiting = numbers(snapshot.waiting)
  const ready = numbers(snapshot.ready)
  if (waiting === null || ready === null) return null
  if (!snapshot.available) return { available: false, waiting: [], ready: [] }
  const picked = new Set(ready)
  return { available: true, waiting: waiting.filter(id => !picked.has(id)), ready }
}
