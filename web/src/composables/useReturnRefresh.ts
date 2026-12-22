import { onActivated, onBeforeUnmount, onDeactivated, onMounted } from 'vue'

/**
 * Zavolá `refresh`, když se uživatel vrátí do záložky prohlížeče, nebo na stránku drženou v `<KeepAlive>`
 * (jinde se stránka při návratu vytvoří a načte znovu sama).
 *
 * Pro hlášky, jejichž důvod se opravuje na jiné stránce. Jestli je co obnovit, rozhoduje `refresh` sám
 * (bez zobrazené hlášky nic nenačítá) a nesmí přepsat rozepsané vstupy.
 */
export function useReturnRefresh(refresh: () => void) {
  let active = true
  function onVisible() {
    if (active && document.visibilityState === 'visible') refresh()
  }
  onMounted(() => document.addEventListener('visibilitychange', onVisible))
  onActivated(() => {
    // První aktivace je samotné otevření stránky, `active` se vypíná až odchodem.
    if (!active) refresh()
    active = true
  })
  onDeactivated(() => { active = false })
  onBeforeUnmount(() => document.removeEventListener('visibilitychange', onVisible))
}
