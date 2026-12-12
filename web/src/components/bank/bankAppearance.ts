import type { InjectionKey } from 'vue'
import type { TablePrefsCtrl } from '@/composables/useTablePrefs'

export const bankAppearanceKey: InjectionKey<TablePrefsCtrl> = Symbol('bank-appearance')
