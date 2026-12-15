import type { EetCapabilityDevice } from '@/api/eet'
import { appIsoDate } from '@/utils/date'

export function posDeviceId(value: unknown): number | undefined {
  if (typeof value !== 'string' || !/^[1-9]\d*$/.test(value)) return undefined
  const id = Number(value)
  return Number.isSafeInteger(id) ? id : undefined
}

export function posDeviceUrl(supplierId: number, deviceId: number): string {
  return `/pos?supplier_id=${supplierId}&device_id=${deviceId}`
}

export function posDeviceAvailable(device: Pick<EetCapabilityDevice, 'unit_number' | 'unit_valid_from' | 'unit_valid_to'>, date = appIsoDate()): boolean {
  return device.unit_number > 0
    && (!device.unit_valid_from || device.unit_valid_from <= date)
    && (!device.unit_valid_to || device.unit_valid_to >= date)
}

export function choosePosDevice(devices: EetCapabilityDevice[], linkedId: unknown,
  rememberedId: number | undefined, defaultId: number | null, kitchenFallback = false): EetCapabilityDevice | undefined {
  if (linkedId !== undefined) return devices.find(device => device.id === posDeviceId(linkedId))
  const ordinary = devices.filter(device => !device.delegation || device.delegation === 'none')
  if (rememberedId !== undefined) return ordinary.find(device => device.id === rememberedId)
  const sales = ordinary.filter(device => device.pos_profile !== 'kitchen')
  const candidates = kitchenFallback && sales.length === 0 ? ordinary : sales
  return candidates.find(device => device.id === defaultId) ?? (candidates.length === 1 ? candidates[0] : undefined)
}
