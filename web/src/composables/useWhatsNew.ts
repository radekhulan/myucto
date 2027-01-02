import { ref } from 'vue'
import { whatsNewApi } from '@/api/whatsNew'
import type { ReleaseEntry } from '@/api/update'
import { useAuthStore } from '@/stores/auth'

/** Upozornění na novinky po aktualizaci: počet neviděných vydání a nejnovější z nich. */
export function useWhatsNew() {
  const auth = useAuthStore()
  /** null = historie vydání není k dispozici a odkaz se nenabízí. */
  const count = ref<number | null>(null)
  const latest = ref<ReleaseEntry | null>(null)

  async function load(): Promise<void> {
    try {
      const data = await whatsNewApi.get(1)
      if (data.total === 0) return
      latest.value = data.releases[0] ?? null
      count.value = data.unseen_count
    } catch { /* novinky jsou doplněk, bez nich aplikace běží dál */ }
  }

  /** Stránka s novinkami se otevřela a viděnou verzi si zapíše sama. */
  function opened(): void {
    if (count.value !== null) count.value = 0
  }

  async function dismiss(): Promise<void> {
    opened()
    if (auth.isDemo) return
    try { await whatsNewApi.markSeen() } catch { /* upozornění se ukáže znovu po dalším načtení */ }
  }

  return { count, latest, load, opened, dismiss }
}
