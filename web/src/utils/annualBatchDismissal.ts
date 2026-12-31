const KEY = 'payroll.annualBatches.dismissed'
const LIMIT = 50

function dismissed(): number[] {
  try {
    const stored: unknown = JSON.parse(localStorage.getItem(KEY) ?? '[]')
    return Array.isArray(stored) ? stored.filter((id): id is number => typeof id === 'number') : []
  } catch {
    return []
  }
}

export function isAnnualBatchDismissed(batchId: number): boolean {
  return dismissed().includes(batchId)
}

export function rememberAnnualBatchDismissed(batchId: number): void {
  try {
    localStorage.setItem(KEY, JSON.stringify([...dismissed().filter(id => id !== batchId), batchId].slice(-LIMIT)))
  } catch {
    // Bez úložiště se zpráva jen ukáže znovu.
  }
}
