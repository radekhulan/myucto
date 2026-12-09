import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

const get = vi.fn()
vi.mock('@/api/client', () => ({ api: { get: (...args: unknown[]) => get(...args) } }))
const switchTo = vi.fn().mockResolvedValue(undefined)
vi.mock('@/composables/useSupplierSwitch', () => ({ useSupplierSwitch: () => ({ switchTo }) }))

import { resetLocateCache, switchSupplierForDeepLink } from '../supplierDeepLink'
import { useSupplierStore } from '@/stores/supplier'

function route(name: string, params: Record<string, string> = {}, query: Record<string, string> = {}) {
  const path = `/${name}`
  const search = new URLSearchParams(query).toString()
  return { name, params, query, fullPath: path + (search ? `?${search}` : '') } as never
}

describe('odkaz na doklad jiné firmy', () => {
  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    get.mockReset()
    resetLocateCache()
    switchTo.mockClear()
    useSupplierStore().setAvailable([{ id: 1 }, { id: 2 }] as never, 1)
  })

  it('přepne na firmu, které doklad patří, a otevře tentýž doklad', async () => {
    get.mockResolvedValue({ data: { supplier_id: 2 } })

    await expect(switchSupplierForDeepLink(route('invoice-detail', { id: '2694' }))).resolves.toBe(true)

    expect(get).toHaveBeenCalledWith('/locate/invoice/2694')
    expect(switchTo).toHaveBeenCalledWith(2, '/invoice-detail')
  })

  it('u deníku bere id zápisu z query', async () => {
    get.mockResolvedValue({ data: { supplier_id: 2 } })

    await switchSupplierForDeepLink(route('accounting-journal', {}, { entry_id: '35' }))

    expect(get).toHaveBeenCalledWith('/locate/journal_entry/35')
  })

  it('otevře pokladní doklad v jeho firmě a zachová celý odkaz', async () => {
    get.mockResolvedValue({ data: { supplier_id: 2 } })

    await expect(switchSupplierForDeepLink(route('accounting-cash', {}, { document_id: '91', register_id: '8' }))).resolves.toBe(true)

    expect(get).toHaveBeenCalledWith('/locate/cash_document/91')
    expect(switchTo).toHaveBeenCalledWith(2, '/accounting-cash?document_id=91&register_id=8')
  })

  it('na seznamu pokladních dokladů bez odkazu na doklad firmu nehledá', async () => {
    await expect(switchSupplierForDeepLink(route('accounting-cash', {}, { register_id: '8' }))).resolves.toBe(false)
    expect(get).not.toHaveBeenCalled()
  })

  it('odkaz z e-mailu otevře téma v jeho firmě', async () => {
    get.mockResolvedValue({ data: { supplier_id: 2 } })

    await expect(switchSupplierForDeepLink(route('documents-messages', {}, { topic: '91' }))).resolves.toBe(true)

    expect(get).toHaveBeenCalledWith('/locate/company_message_topic/91')
    expect(switchTo).toHaveBeenCalledWith(2, '/documents-messages?topic=91')
  })

  it('nepřepíná, když doklad patří aktuální firmě', async () => {
    get.mockResolvedValue({ data: { supplier_id: 1 } })

    await expect(switchSupplierForDeepLink(route('invoice-detail', { id: '5' }))).resolves.toBe(false)
    expect(switchTo).not.toHaveBeenCalled()
  })

  it('nepřepíná, když doklad nenajde (cizí firma bez práv, neexistuje)', async () => {
    get.mockRejectedValue({ response: { status: 404 } })

    await expect(switchSupplierForDeepLink(route('invoice-detail', { id: '5' }))).resolves.toBe(false)
    expect(switchTo).not.toHaveBeenCalled()
  })

  it('s jedinou firmou se na vlastníka vůbec neptá', async () => {
    useSupplierStore().setAvailable([{ id: 1 }] as never, 1)

    await expect(switchSupplierForDeepLink(route('invoice-detail', { id: '5' }))).resolves.toBe(false)
    expect(get).not.toHaveBeenCalled()
  })

  it('routy bez dokladu ignoruje', async () => {
    await expect(switchSupplierForDeepLink(route('invoices'))).resolves.toBe(false)
    expect(get).not.toHaveBeenCalled()
  })

  it('dva průchody guardu na tentýž doklad se ptají na vlastníka jen jednou', async () => {
    let resolve!: (value: unknown) => void
    get.mockReturnValue(new Promise(r => { resolve = r }))

    const first = switchSupplierForDeepLink(route('invoice-detail', { id: '77' }))
    const second = switchSupplierForDeepLink(route('invoice-detail', { id: '77' }))
    resolve({ data: { supplier_id: 1 } })

    await expect(first).resolves.toBe(false)
    await expect(second).resolves.toBe(false)
    await expect(switchSupplierForDeepLink(route('invoice-edit', { id: '77' }))).resolves.toBe(false)
    expect(get).toHaveBeenCalledTimes(1)
  })

  it('jiný doklad se ptá znovu', async () => {
    get.mockResolvedValue({ data: { supplier_id: 1 } })

    await switchSupplierForDeepLink(route('invoice-detail', { id: '77' }))
    await switchSupplierForDeepLink(route('invoice-detail', { id: '78' }))

    expect(get).toHaveBeenCalledTimes(2)
  })
})
