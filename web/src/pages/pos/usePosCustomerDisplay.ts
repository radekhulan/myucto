import { onUnmounted } from 'vue'
import { posCustomerDisplayPath, type PosDisplaySnapshot } from './posCustomerDisplayProtocol'
import { usePairedPosDisplay } from './usePairedPosDisplay'

const idle: PosDisplaySnapshot = { phase: 'idle', totalCents: 0, lines: [] }

export function usePosCustomerDisplay() {
  const display = usePairedPosDisplay(posCustomerDisplayPath, 'customer', idle)
  let confirmation: ReturnType<typeof setTimeout> | null = null

  function stopConfirmation() {
    if (confirmation !== null) clearTimeout(confirmation)
    confirmation = null
  }

  function publish(next: PosDisplaySnapshot) {
    stopConfirmation()
    display.publish(next)
  }

  function confirm(totalCents: number) {
    if (display.status.value === 'closed' || display.status.value === 'blocked') return
    publish({ phase: 'complete', totalCents, lines: [] })
    confirmation = setTimeout(() => publish(idle), 6_000)
  }

  function close() {
    stopConfirmation()
    display.close()
  }

  onUnmounted(stopConfirmation)
  return { ...display, close, publish, confirm }
}
