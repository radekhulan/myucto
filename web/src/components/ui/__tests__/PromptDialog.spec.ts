import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import ConfirmDialogHost from '@/components/ui/ConfirmDialogHost.vue'
import { confirmDialog, promptDialog } from '@/composables/useConfirmDialog'

vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))

const request = { title: 'Zrušit přípravu', message: 'Uveďte důvod.', inputLabel: 'Důvod', confirmLabel: 'Zrušit' }
const query = <T extends HTMLElement>(selector: string) => document.body.querySelector<T>(selector)

describe('promptDialog', () => {
  let host: ReturnType<typeof mount> | null = null
  afterEach(() => { host?.unmount(); host = null; vi.restoreAllMocks() })

  it('bez textu nepotvrdí a vrátí oříznutý důvod', async () => {
    const native = vi.spyOn(window, 'prompt')
    host = mount(ConfirmDialogHost, { attachTo: document.body })
    const answer = promptDialog({ ...request, inputValue: 'Odpověď úřadu' })
    await flushPromises()

    const input = query<HTMLTextAreaElement>('[data-test="confirm-input"]')!
    const submit = query<HTMLButtonElement>('[data-test="confirm-ok"]')!
    expect(input.value).toBe('Odpověď úřadu')
    input.value = '   '
    input.dispatchEvent(new Event('input'))
    await flushPromises()
    expect(submit.disabled).toBe(true)
    input.value = '  Oprava mzdy  '
    input.dispatchEvent(new Event('input'))
    await flushPromises()
    submit.click()

    expect(await answer).toBe('Oprava mzdy')
    expect(native).not.toHaveBeenCalled()
  })

  it('po zrušení vrátí null a další dotaz začíná prázdný', async () => {
    host = mount(ConfirmDialogHost, { attachTo: document.body })
    const first = promptDialog({ ...request, inputValue: 'Něco' })
    const second = promptDialog(request)
    const plain = confirmDialog(request)
    await flushPromises()
    query('[data-test="confirm-cancel"]')!.click()
    expect(await first).toBeNull()
    await flushPromises()
    expect(query<HTMLTextAreaElement>('[data-test="confirm-input"]')!.value).toBe('')
    query('[data-test="confirm-cancel"]')!.click()
    expect(await second).toBeNull()
    await flushPromises()
    expect(query('[data-test="confirm-input"]')).toBeNull()
    query('[data-test="confirm-ok"]')!.click()
    expect(await plain).toBe(true)
  })
})
