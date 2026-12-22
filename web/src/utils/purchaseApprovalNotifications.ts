const tag = 'myucto-purchase-approvals'

export function purchaseApprovalNotificationPermission(): NotificationPermission | 'unavailable' {
  return typeof window !== 'undefined' && window.isSecureContext && typeof window.Notification === 'function'
    ? window.Notification.permission : 'unavailable'
}

export async function requestPurchaseApprovalNotificationPermission(): Promise<void> {
  if (purchaseApprovalNotificationPermission() === 'default') await window.Notification.requestPermission()
}

export function createPurchaseApprovalNotificationSurface() {
  let desktop: Notification | null = null
  let notificationQueue = Promise.resolve()
  let badgeQueue = Promise.resolve()

  function setBadge(count: number, current: () => boolean) {
    badgeQueue = badgeQueue.then(async () => {
      if (!current()) return
      if (count > 0) await navigator.setAppBadge?.(count)
      else await navigator.clearAppBadge?.()
    }).catch(() => undefined)
  }

  function show(title: string, current: () => boolean, fallback: () => void) {
    notificationQueue = notificationQueue.then(async () => {
      if (!current()) return
      if (purchaseApprovalNotificationPermission() === 'granted') {
        try {
          const registration = await navigator.serviceWorker?.getRegistration()
          if (!current()) return
          if (registration?.active && typeof registration.showNotification === 'function') {
            await registration.showNotification(title, { tag })
          } else {
            desktop?.close()
            desktop = new window.Notification(title, { tag })
          }
          return
        } catch { /* Při nedostupnosti systémového oznámení zůstane oznámení v aplikaci. */ }
      }
      if (current()) fallback()
    }).catch(() => undefined)
  }

  function clear() {
    desktop?.close()
    desktop = null
    setBadge(0, () => true)
    notificationQueue = notificationQueue.then(async () => {
      const registration = await navigator.serviceWorker?.getRegistration()
      const notifications = await registration?.getNotifications?.({ tag })
      notifications?.forEach(item => item.close())
    }).catch(() => undefined)
  }

  return { setBadge, show, clear }
}
