import { lineCents, maxLines, type PosLine } from './posModel'

export const posCustomerDisplayPath = '/pos/display'
export type PosDisplayKind = 'customer' | 'pickup'
export const posDisplayHeartbeatMs = 3_000
export const posDisplayTimeoutMs = 18_000
export const posDisplayMessages = {
  ready: 'myucto.pos.display.ready',
  connect: 'myucto.pos.display.connect',
  ack: 'myucto.pos.display.ack',
} as const

interface PosDisplayLine {
  label: string
  quantity: number
  totalCents: number
}

export type PosDisplayPhase = 'idle' | 'sale' | 'payment' | 'complete'
export interface PosDisplaySnapshot {
  phase: PosDisplayPhase
  totalCents: number
  lines: PosDisplayLine[]
}

export function posDisplayNonce(hash: string): string | null {
  return /^#[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(hash) ? hash.slice(1) : null
}

export function matchesPosDisplayHandshake(
  event: MessageEvent, source: Window | null, origin: string, type: string, nonce: string, kind: PosDisplayKind,
): boolean {
  return source !== null && event.source === source && event.origin === origin
    && event.data?.type === type && event.data?.nonce === nonce && event.data?.kind === kind
}

export function displayLines(lines: readonly PosLine[], manualLabel: string): PosDisplayLine[] {
  return lines.map(line => ({
    label: /^(?:stock|price):[1-9][0-9]*$/.test(line.sourceKey) ? line.description.slice(0, 150) : manualLabel,
    quantity: line.quantity,
    totalCents: lineCents(line),
  }))
}

function isCents(value: unknown): value is number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0
}

export function readPosDisplaySnapshot(value: unknown): PosDisplaySnapshot | null {
  if (typeof value !== 'object' || value === null) return null
  const snapshot = value as Partial<PosDisplaySnapshot>
  if (snapshot.phase !== 'idle' && snapshot.phase !== 'sale' && snapshot.phase !== 'payment' && snapshot.phase !== 'complete') return null
  if (!isCents(snapshot.totalCents) || !Array.isArray(snapshot.lines) || snapshot.lines.length > maxLines) return null
  if (snapshot.lines.some(line => !line || typeof line.label !== 'string' || line.label.length > 150
    || !Number.isFinite(line.quantity) || line.quantity <= 0 || !isCents(line.totalCents))) return null
  return { phase: snapshot.phase, totalCents: snapshot.totalCents, lines: snapshot.lines }
}
