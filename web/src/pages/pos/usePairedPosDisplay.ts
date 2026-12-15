import { onMounted, onUnmounted, ref } from 'vue'
import {
  matchesPosDisplayHandshake, posDisplayHeartbeatMs, posDisplayMessages, posDisplayTimeoutMs, type PosDisplayKind,
} from './posCustomerDisplayProtocol'

export type PosDisplayStatus = 'closed' | 'blocked' | 'opening' | 'connected' | 'disconnected'
export function usePairedPosDisplay<Snapshot>(path: string, kind: PosDisplayKind, idle: Snapshot) {
  const status = ref<PosDisplayStatus>('closed')
  let popup: Window | null = null
  let nonce = ''
  let channel: MessagePort | null = null
  let latestActivity = 0
  let snapshot = idle
  let heartbeat: ReturnType<typeof setInterval> | null = null
  let updateQueued = false

  function send() {
    channel?.postMessage(snapshot)
  }

  function publish(next: Snapshot) {
    if (!popup || popup.closed) return
    snapshot = next
    if (updateQueued) return
    updateQueued = true
    queueMicrotask(() => {
      updateQueued = false
      send()
    })
  }

  function open() {
    if (popup && !popup.closed) {
      popup.focus()
      return
    }
    if (popup) close()
    try {
      nonce = crypto.randomUUID()
      popup = window.open(`${path}#${nonce}`, '_blank', 'popup=yes,width=1080,height=740')
    } catch {
      popup = null
    }
    if (!popup || popup.closed) {
      popup = null
      nonce = ''
      status.value = 'blocked'
      return
    }
    latestActivity = Date.now()
    status.value = 'opening'
    heartbeat = setInterval(ping, posDisplayHeartbeatMs)
  }

  function close() {
    channel?.close()
    channel = null
    popup?.close()
    popup = null
    nonce = ''
    snapshot = idle
    status.value = 'closed'
    if (heartbeat !== null) clearInterval(heartbeat)
    heartbeat = null
  }

  function connect(event: MessageEvent) {
    if (!popup || popup.closed || !matchesPosDisplayHandshake(
      event, popup, window.location.origin, posDisplayMessages.ready, nonce, kind,
    )) return
    channel?.close()
    const pair = new MessageChannel()
    channel = pair.port1
    latestActivity = Date.now()
    pair.port1.onmessage = (reply: MessageEvent) => {
      if (pair.port1 !== channel || reply.data !== posDisplayMessages.ack) return
      latestActivity = Date.now()
      status.value = 'connected'
    }
    popup.postMessage({ type: posDisplayMessages.connect, nonce, kind }, window.location.origin, [pair.port2])
    send()
  }

  function ping() {
    if (!popup) return
    if (popup.closed) {
      close()
      return
    }
    if (Date.now() - latestActivity > posDisplayTimeoutMs) {
      channel?.close()
      channel = null
      status.value = 'disconnected'
      return
    }
    send()
  }

  onMounted(() => {
    window.addEventListener('message', connect)
    window.addEventListener('pagehide', close)
  })
  onUnmounted(() => {
    window.removeEventListener('message', connect)
    window.removeEventListener('pagehide', close)
    close()
  })

  return { status, open, close, publish }
}
