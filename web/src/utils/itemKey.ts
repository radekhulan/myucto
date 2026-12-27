import { toRaw } from 'vue'

const keys = new WeakMap<object, number>()
let last = 0

/** Klíč řádku podle položky, ne pořadí: po odebrání řádku by jinak v sousedním poli zůstal cizí nečitelný text. */
export function itemKey(item: object): number {
  const raw = toRaw(item)
  if (!keys.has(raw)) keys.set(raw, ++last)
  return keys.get(raw)!
}
