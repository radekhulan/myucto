import { computed, onActivated, onMounted, ref, watch } from 'vue'
import { eetApi, type EetCapabilities, type EetCapabilityDevice } from '@/api/eet'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'

/**
 * Možnosti EET aktuální firmy (zapnuto, prostředí, výchozí zařízení). Bez práva
 * `eet` se nic nevolá a EET se tváří jako vypnuté, takže stávající toky faktury
 * zůstávají beze změny.
 */
export function useEetCapabilities() {
  const auth = useAuthStore()
  const supplierStore = useSupplierStore()
  const capabilities = ref<EetCapabilities | null>(null)
  const loaded = ref(false)
  const loadFailed = ref(false)
  let request = 0

  async function load(): Promise<void> {
    const current = ++request
    loadFailed.value = false
    loaded.value = false
    if (!auth.canRead('eet')) {
      capabilities.value = null
      loaded.value = true
      return
    }
    try {
      const response = await eetApi.capabilities()
      if (current !== request) return
      capabilities.value = response
      loadFailed.value = !response
    } catch {
      if (current !== request) return
      capabilities.value = null
      loadFailed.value = true
    } finally {
      if (current === request) loaded.value = true
    }
  }

  onMounted(() => { void load() })
  onActivated(() => { if (loaded.value) void load() })
  watch(() => supplierStore.currentSupplier?.id, () => {
    capabilities.value = null
    void load()
  })

  const enabled = computed(() => capabilities.value?.enabled === true)
  const canAccept = computed(() => enabled.value && auth.canWrite('eet.accept_payment'))

  return { capabilities, loaded, loadFailed, enabled, canAccept, reload: load }
}

export function eetPaymentDevices(devices: readonly EetCapabilityDevice[] | undefined): EetCapabilityDevice[] {
  return devices?.filter(device => device.pos_profile !== 'kitchen') ?? []
}

export async function loadEetPaymentDevices(): Promise<EetCapabilityDevice[]> {
  try {
    return eetPaymentDevices((await eetApi.capabilities()).devices)
  } catch {
    return []
  }
}

export function selectEetPaymentDeviceId(devices: readonly EetCapabilityDevice[], defaultId?: number | null,
  rememberedId?: number | null): number | null {
  return devices.find(device => device.id === rememberedId)?.id
    ?? devices.find(device => device.id === defaultId)?.id
    ?? devices[0]?.id
    ?? null
}

const DEVICE_KEY = 'eet.device'

/** Naposledy zvolené zařízení si prohlížeč pamatuje zvlášť pro každou firmu. */
export function rememberedEetDevice(supplierId: number | null | undefined): number | null {
  if (!supplierId) return null
  try {
    const raw = window.localStorage.getItem(`${DEVICE_KEY}.${supplierId}`)
    const n = raw === null ? NaN : Number(raw)
    return Number.isInteger(n) && n > 0 ? n : null
  } catch {
    return null
  }
}

export function rememberEetDevice(supplierId: number | null | undefined, deviceId: number | null): void {
  if (!supplierId) return
  try {
    const key = `${DEVICE_KEY}.${supplierId}`
    if (deviceId) window.localStorage.setItem(key, String(deviceId))
    else window.localStorage.removeItem(key)
  } catch {
    // paměť prohlížeče je jen pohodlí
  }
}

/** Nový klíč idempotence; jeden na otevření dialogu, opakování po chybě sítě ho znovu použije. */
export function newIdempotencyKey(): string {
  return typeof crypto !== 'undefined' && 'randomUUID' in crypto
    ? crypto.randomUUID()
    : `k-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`
}
