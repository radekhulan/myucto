import { computed, onUnmounted, watch, type Ref } from 'vue'
import { posGastroApi } from '@/api/posGastro'
import { posPickupDisplayPath, readPosPickupSnapshot, type PosPickupSnapshot } from './posPickupDisplayProtocol'
import { usePairedPosDisplay } from './usePairedPosDisplay'

const idle: PosPickupSnapshot = { available: false, waiting: [], ready: [] }

export function usePosPickupDisplay(supplier: Readonly<Ref<number>>, allowed: Readonly<Ref<boolean>>) {
  const display = usePairedPosDisplay(posPickupDisplayPath, 'pickup', idle)
  const active = computed(() => display.status.value !== 'closed' && display.status.value !== 'blocked')
  let pending: AbortController | null = null
  let poll: ReturnType<typeof setInterval> | null = null

  async function refresh(force = false) {
    if (!active.value || !allowed.value || !supplier.value || (pending && !force)) return
    pending?.abort()
    const request = new AbortController()
    pending = request
    try {
      const current = await posGastroApi.pickup(supplier.value, request.signal)
      if (!request.signal.aborted) {
        display.publish(readPosPickupSnapshot({ available: true, waiting: current.waiting, ready: current.ready }) ?? idle)
      }
    } catch {
      if (!request.signal.aborted) display.publish(idle)
    } finally {
      if (pending === request) pending = null
    }
  }

  function stop() {
    pending?.abort()
    pending = null
    if (poll !== null) clearInterval(poll)
    poll = null
  }

  function close() {
    stop()
    display.close()
  }

  function open() {
    if (!allowed.value || !supplier.value) return
    if (display.status.value === 'disconnected') close()
    display.open()
  }

  watch(active, value => {
    stop()
    if (value) {
      void refresh()
      poll = setInterval(() => { void refresh() }, 4_000)
    }
  }, { flush: 'sync' })
  watch([supplier, allowed], close, { flush: 'sync' })
  onUnmounted(stop)

  return { status: display.status, open, close, refresh }
}
