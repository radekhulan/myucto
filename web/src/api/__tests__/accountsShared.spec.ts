import { describe, it, expect, beforeEach, vi } from 'vitest'

const m = vi.hoisted(() => ({ listAccounts: vi.fn(), supplier: '1' as string | null }))

vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: m.listAccounts } }))
vi.mock('@/workspace/supplierContext', () => ({ requestSupplierId: () => m.supplier }))

import { invalidateSharedAccounts, listAccountsShared } from '@/api/accountsShared'

function deferred<T>() {
  let resolve: (v: T) => void = () => {}
  const promise = new Promise<T>(r => { resolve = r })
  return { promise, resolve }
}

const account = (code: string) => ({ id: Number(code), account_code: code, name: `Účet ${code}` })

describe('listAccountsShared', () => {
  beforeEach(() => {
    invalidateSharedAccounts()
    m.listAccounts.mockReset()
    m.supplier = '1'
  })

  it('souběžná volání pro stejnou firmu sdílí jeden požadavek a každé dostane vlastní pole', async () => {
    const d = deferred<unknown[]>()
    m.listAccounts.mockReturnValue(d.promise)
    const a = listAccountsShared()
    const b = listAccountsShared()
    await Promise.resolve()
    d.resolve([account('501')])
    const [la, lb] = await Promise.all([a, b])
    expect(m.listAccounts).toHaveBeenCalledOnce()
    expect(la).toEqual([account('501')])
    expect(la).not.toBe(lb)
  })

  it('jiná firma nebo jiné parametry jdou samostatným požadavkem', async () => {
    m.listAccounts.mockImplementation(() => new Promise(() => {}))
    void listAccountsShared()
    m.supplier = '2'
    void listAccountsShared()
    void listAccountsShared({ includeInactive: true })
    void listAccountsShared({ supplierId: 3 })
    await Promise.resolve()
    expect(m.listAccounts).toHaveBeenCalledTimes(4)
  })

  it('po doběhnutí se nic nepamatuje, další otevření načte osnovu znovu', async () => {
    m.listAccounts.mockResolvedValueOnce([account('501')]).mockResolvedValueOnce([account('501'), account('501100')])
    expect(await listAccountsShared()).toHaveLength(1)
    expect(await listAccountsShared()).toHaveLength(2)
    expect(m.listAccounts).toHaveBeenCalledTimes(2)
  })

  it('chyba se předá všem čekajícím a další volání to zkusí znovu', async () => {
    m.listAccounts.mockRejectedValueOnce(new Error('down')).mockResolvedValueOnce([])
    const a = listAccountsShared()
    const b = listAccountsShared()
    await expect(a).rejects.toThrow('down')
    await expect(b).rejects.toThrow('down')
    await expect(listAccountsShared()).resolves.toEqual([])
  })

  it('po změně osnovy se běžící požadavek už nepřebírá', async () => {
    m.listAccounts.mockImplementationOnce(() => new Promise(() => {})).mockResolvedValueOnce([account('501100')])
    void listAccountsShared()
    invalidateSharedAccounts()
    await expect(listAccountsShared()).resolves.toEqual([account('501100')])
    expect(m.listAccounts).toHaveBeenCalledTimes(2)
  })
})
