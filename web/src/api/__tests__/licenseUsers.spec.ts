import { describe, expect, it } from 'vitest'
import type { LicenseStatus } from '@/api/license'
import { mergeLicenseStatus, nextUserCount } from '@/api/licenseUsers'

describe('výchozí počet uživatelů k dokoupení', () => {
  it.each([
    [1, 1, 2],
    [2, 5, 6],
    [4, 3, 4],
    [0, 0, 1],
  ])('aktivních %i, v licenci %i → %i', (active, licensed, expected) => {
    expect(nextUserCount({ users_active: active, users_licensed: licensed })).toBe(expected)
  })
})

describe('stav licence po nákupu', () => {
  const full = { instance_id: 'a', users_licensed: 1, instance: { managed: true }, company: { name: 'Firma' }, development: false } as unknown as LicenseStatus
  const partial = { instance_id: 'a', users_licensed: 2 } as unknown as LicenseStatus

  it('zachová údaje o provozu, které odpověď na nákup nenese', () => {
    expect(mergeLicenseStatus(full, partial)).toEqual({ ...full, users_licensed: 2 })
  })

  it('novější údaje a jinou instalaci nepřepíše starými', () => {
    const newer = { ...partial, instance: { managed: false } } as unknown as LicenseStatus
    expect(mergeLicenseStatus(full, newer).instance).toEqual({ managed: false })
    const other = { ...partial, instance_id: 'b' } as unknown as LicenseStatus
    expect(mergeLicenseStatus(full, other)).toBe(other)
    expect(mergeLicenseStatus(null, partial)).toBe(partial)
  })
})
