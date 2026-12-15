import { createApp, type Component } from 'vue'
import { useTheme } from '@/composables/useTheme'
import { ensureInitialLocaleReady, ensureNamespaces, i18n } from '@/i18n'

export async function startPosPairedDisplay(display: Component) {
  useTheme()
  await ensureInitialLocaleReady()
  await ensureNamespaces(['pos'])
  createApp(display).use(i18n).mount('#app')
}
