import { computed, provide, type ComputedRef, type InjectionKey } from 'vue'
import { useTablePrefs } from './useTablePrefs'
import '@/styles/document-density.css'

export const documentCompactKey: InjectionKey<ComputedRef<boolean>> = Symbol('document-compact')

export function useDocumentDensity(page: string) {
  const control = useTablePrefs(`document-density.${page}`, [])
  const compact = computed(() => control.density.value === 'compact')
  provide(documentCompactKey, compact)
  return { control, compact, density: control.density }
}
