import { describe, expect, it } from 'vitest'
import type { EetCapabilityDevice } from '@/api/eet'
import { choosePosDevice, posDeviceAvailable, posDeviceId } from './posEetDevice'

const primary: EetCapabilityDevice = {
  id: 1, code: 'WEB-01', name: 'Prodejna', unit_id: 3, unit_number: 31, unit_name: 'Centrum',
  unit_valid_from: '2026-01-01', unit_valid_to: '2026-12-31', cash_register_id: 8, delegation: 'none',
}
const secondary = { ...primary, id: 2 }
const delegated = { ...primary, id: 3, delegation: 'multiple' as const }

describe('výběr zařízení EET v prodejní pokladně', () => {
  it('použije zařízení z odkazu před uloženou a výchozí volbou', () => {
    expect(choosePosDevice([primary, secondary], '2', 1, 1)).toBe(secondary)
    expect(choosePosDevice([primary, secondary], '4', 1, 1)).toBeUndefined()
    expect(choosePosDevice([primary, secondary], undefined, 4, 1)).toBeUndefined()
  })

  it('použije výchozí zařízení nebo jediné běžné a vyžádá rozhodnutí při více možnostech', () => {
    expect(choosePosDevice([primary, secondary], undefined, undefined, null)).toBeUndefined()
    expect(choosePosDevice([primary, secondary], undefined, undefined, 2)).toBe(secondary)
    expect(choosePosDevice([primary, delegated], undefined, undefined, null)).toBe(primary)
    expect(choosePosDevice([delegated], undefined, undefined, 3)).toBeUndefined()
    expect(choosePosDevice([delegated], undefined, 3, 3)).toBeUndefined()
    expect(choosePosDevice([delegated], '3', undefined, null)).toBe(delegated)
  })

  it('otevře kuchyň z odkazu nebo uložené volby a nepoužije ji jako výchozí pro prodej', () => {
    const kitchen = { ...secondary, pos_profile: 'kitchen' as const }
    expect(choosePosDevice([primary, kitchen], undefined, undefined, kitchen.id)).toBe(primary)
    expect(choosePosDevice([kitchen], undefined, undefined, null)).toBeUndefined()
    expect(choosePosDevice([kitchen], undefined, undefined, null, true)).toBe(kitchen)
    expect(choosePosDevice([primary, kitchen], undefined, kitchen.id, primary.id)).toBe(kitchen)
    expect(choosePosDevice([primary, kitchen], String(kitchen.id), primary.id, primary.id)).toBe(kitchen)
  })

  it('ověřuje číslování a obě hranice platnosti evidenční jednotky', () => {
    expect(posDeviceAvailable(primary, '2026-01-01')).toBe(true)
    expect(posDeviceAvailable(primary, '2026-12-31')).toBe(true)
    expect(posDeviceAvailable(primary, '2025-12-31')).toBe(false)
    expect(posDeviceAvailable(primary, '2027-01-01')).toBe(false)
    expect(posDeviceAvailable({ ...primary, unit_number: 0 }, '2026-02-01')).toBe(false)
  })

  it('odmítne opakované, chybějící a nečíselné parametry odkazu', () => {
    expect(posDeviceId(['1', '2'])).toBeUndefined()
    expect(posDeviceId(null)).toBeUndefined()
    expect(posDeviceId('1e3')).toBeUndefined()
    expect(posDeviceId('0')).toBeUndefined()
    expect(posDeviceId('9007199254740993')).toBeUndefined()
    expect(posDeviceId('51')).toBe(51)
  })
})
