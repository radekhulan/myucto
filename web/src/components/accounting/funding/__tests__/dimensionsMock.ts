import { computed, ref } from 'vue'

const values = new Map([[31, { id: 31, type_id: 3, name: 'Synthetic camp' }], [41, { id: 41, type_id: 4, name: 'Synthetic centre' }]])
/** Dimenze firmy bez serveru: akce 31 (typ 3) a středisko 41 (typ 4). */
export function dimensionsMock() {
 return { enabled: ref(true), load: () => Promise.resolve(), valueById: computed(() => values), labelOf: (v: { name: string }) => v.name }
}
