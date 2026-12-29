import { beforeEach, describe, expect, it, vi } from 'vitest'

const mocks = vi.hoisted(() => ({
  supplier: { domainLocked: false, currentSupplierId: 1, availableSuppliers: [{ id: 1 }] as { id: number }[], setSupplier: vi.fn() },
  auth: { isDemo: false, refresh: vi.fn(), clearPermissions: vi.fn() },
  setDefaultSupplier: vi.fn(),
}))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => mocks.supplier }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => mocks.auth }))
vi.mock('@/api/auth', () => ({ authApi: { setDefaultSupplier: mocks.setDefaultSupplier } }))

import { changesCompanyList, switchWorkspaceCompany } from '../companySwitch'

describe('přepnutí firmy v hlavním okně', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    Object.assign(mocks.supplier, { domainLocked: false, currentSupplierId: 1, availableSuppliers: [{ id: 1 }] })
    mocks.supplier.setSupplier.mockImplementation((id: number) => { mocks.supplier.currentSupplierId = id })
    mocks.auth.refresh.mockResolvedValue(true)
    mocks.setDefaultSupplier.mockResolvedValue(undefined)
  })

  it('firmu založenou v záložce si před přepnutím načte ze serveru', async () => {
    mocks.auth.refresh.mockImplementation(async () => { mocks.supplier.availableSuppliers = [{ id: 1 }, { id: 2 }]; return true })
    expect(await switchWorkspaceCompany(2)).toBe(true)
    expect(mocks.supplier.currentSupplierId).toBe(2)
    expect(mocks.setDefaultSupplier).toHaveBeenCalledWith(2)
  })

  it('firmu, ke které přístup není, odmítne beze změny oprávnění a firmy', async () => {
    expect(await switchWorkspaceCompany(9)).toBe(false)
    expect(mocks.auth.refresh).toHaveBeenCalledTimes(1)
    expect(mocks.auth.clearPermissions).not.toHaveBeenCalled()
    expect(mocks.supplier.setSupplier).not.toHaveBeenCalled()
  })

  it('známou firmu přepne bez obnovy navíc', async () => {
    mocks.supplier.availableSuppliers = [{ id: 1 }, { id: 2 }]
    expect(await switchWorkspaceCompany(2)).toBe(true)
    expect(mocks.auth.refresh).toHaveBeenCalledTimes(1)
  })

  it('na uzamčené doméně nepřepíná', async () => {
    mocks.supplier.domainLocked = true
    expect(await switchWorkspaceCompany(2)).toBe(false)
    expect(mocks.auth.refresh).not.toHaveBeenCalled()
  })

  it.each([
    ['/suppliers', true], ['/suppliers/2', true], ['/suppliers/1', false],
    ['/suppliers/2/delete-preview', false], ['/clients', false],
  ])('zápis %s mění seznam firem: %s', (path, expected) => {
    expect(changesCompanyList(path, 1)).toBe(expected)
  })
})
