import { computed, onMounted, onUnmounted, ref, shallowRef } from 'vue'
import {
  matchesPosDisplayHandshake, posDisplayHeartbeatMs, posDisplayMessages, posDisplayNonce, posDisplayTimeoutMs, type PosDisplayKind,
} from './posCustomerDisplayProtocol'

export function usePosDisplayReceiver<Snapshot>(kind: PosDisplayKind, read: (value: unknown) => Snapshot | null) {
  const snapshot = shallowRef<Snapshot | null>(null)
  const nonce = ref(posDisplayNonce(window.location.hash))
  const opener = window.top === window ? window.opener as Window | null : null
  const hasBinding = computed(() => Boolean(nonce.value && opener))
  const disconnected = ref(false)
  let channel: MessagePort | null = null
  let lastUpdate = Date.now()
  let heartbeat: ReturnType<typeof setInterval> | null = null

  function requestConnection() {
    if (!nonce.value || !opener || opener.closed) return
    opener.postMessage({ type: posDisplayMessages.ready, nonce: nonce.value, kind }, window.location.origin)
  }

  function acceptConnection(event: MessageEvent) {
    if (!nonce.value || !matchesPosDisplayHandshake(event, opener, window.location.origin, posDisplayMessages.connect, nonce.value, kind)
      || event.ports.length !== 1) return
    channel?.close()
    const next = event.ports[0]!
    channel = next
    lastUpdate = Date.now()
    next.onmessage = (message: MessageEvent) => {
      if (channel !== next) return
      const update = read(message.data)
      if (!update) return
      snapshot.value = update
      lastUpdate = Date.now()
      disconnected.value = false
      next.postMessage(posDisplayMessages.ack)
    }
  }

  function tick() {
    if (!hasBinding.value) return
    const timedOut = Date.now() - lastUpdate > posDisplayTimeoutMs
    if (opener?.closed || timedOut) {
      channel?.close()
      channel = null
      snapshot.value = null
      disconnected.value = true
    }
    if (!channel) requestConnection()
  }

  function refreshBinding() {
    const next = posDisplayNonce(window.location.hash)
    if (next === nonce.value) return
    channel?.close()
    channel = null
    nonce.value = next
    snapshot.value = null
    disconnected.value = false
    lastUpdate = Date.now()
    requestConnection()
  }

  onMounted(() => {
    window.addEventListener('message', acceptConnection)
    window.addEventListener('hashchange', refreshBinding)
    if (opener) {
      requestConnection()
      heartbeat = setInterval(tick, posDisplayHeartbeatMs)
    }
  })
  onUnmounted(() => {
    window.removeEventListener('message', acceptConnection)
    window.removeEventListener('hashchange', refreshBinding)
    if (heartbeat !== null) clearInterval(heartbeat)
    channel?.close()
  })

  return { snapshot, hasBinding, disconnected }
}
