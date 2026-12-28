import { ref } from 'vue'

/**
 * Hlášky serveru u polí (`error.fields`: cesta => [hláška]). Hláška platí, jen dokud pole drží odmítnutou hodnotu,
 * po opravě i po odebrání řádku tak zmizí sama.
 */
export function useRejectedFields(source: () => unknown) {
  const rejected = ref<Record<string, { message: string; value: string }>>({})
  const valueAt = (path: string) =>
    JSON.stringify(path.split('.').reduce<any>((value, key) => value?.[key], source())) ?? ''
  function clearRejected() {
    rejected.value = {}
  }
  /** Vrací true, když chyba patří k polím. */
  function rejectFields(error: unknown): boolean {
    const fields = (error as { response?: { data?: { error?: { fields?: Record<string, string[]> } } } })?.response?.data?.error?.fields ?? {}
    rejected.value = Object.fromEntries(Object.entries(fields).map(([path, messages]) =>
      [path, { message: String(messages[0] ?? ''), value: valueAt(path) }]))
    return Object.keys(fields).length > 0
  }
  function rejectedError(path: string): string {
    const hit = rejected.value[path]
    return hit && hit.value === valueAt(path) ? hit.message : ''
  }
  return { rejectFields, rejectedError, clearRejected }
}
