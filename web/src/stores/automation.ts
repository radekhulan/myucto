import { computed, ref, watch } from 'vue'
import { defineStore } from 'pinia'
import { windowActive } from '@/workspace/windowActivity'
import { automationApi, type AutomationCounts } from '@/api/automation'

export const useAutomationStore = defineStore('automation', () => {
  const counts = ref<AutomationCounts | null>(null)
  const scopeSupplierId = ref<number | 'all'>('all')
  const actionable = computed(() => (counts.value?.pending ?? 0) + (counts.value?.needs_input ?? 0))
  let timer: number | null = null

  async function refresh(): Promise<void> {
    try { counts.value = await automationApi.counts() } catch { counts.value = null }
  }
  let missed = false
  function startPolling(): void {
    if (timer !== null) return
    void refresh()
    // Skrytá stránka ani neaktivní okno pracovní plochy počítadla nenačítají;
    // zmeškanou obnovu doženou jednou po návratu.
    const polling = () => !document.hidden && windowActive.value
    timer = window.setInterval(() => {
      if (polling()) void refresh()
      else missed = true
    }, 300_000)
    const resume = () => {
      if (!missed || !polling()) return
      missed = false
      void refresh()
    }
    document.addEventListener('visibilitychange', resume)
    watch(windowActive, resume)
  }
  function setScopeSupplier(id: number | 'all'): void {
    scopeSupplierId.value = id
  }

  return { counts, scopeSupplierId, actionable, refresh, startPolling, setScopeSupplier }
})
