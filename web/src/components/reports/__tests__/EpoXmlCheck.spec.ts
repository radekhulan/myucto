import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import EpoXmlCheck from '../EpoXmlCheck.vue'

const m = vi.hoisted(() => ({ checkXml: vi.fn() }))
vi.mock('vue-i18n', async (original) => ({ ...await original<typeof import('vue-i18n')>(), useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/api/epoSubmissions', () => ({ epoSubmissionsApi: { checkXml: m.checkXml } }))

describe('EpoXmlCheck', () => {
  beforeEach(() => m.checkXml.mockReset())

  it('clears the file input so that a corrected file of the same name can be checked again', async () => {
    m.checkXml.mockResolvedValue({ status: 'failed', errors: ['Řádek 3: chybí VetaD'], code: 'dppd10', title: '', version: '', date: '' })
    const view = mount(EpoXmlCheck)
    const input = view.get('input[type=file]')
    const file = new File(['<a/>'], 'priznani.xml')
    const cleared = vi.fn()
    Object.defineProperty(input.element, 'files', { configurable: true, get: () => [file] })
    Object.defineProperty(input.element, 'value', { configurable: true, get: () => 'C:\\fakepath\\priznani.xml', set: cleared })

    await input.trigger('change')
    await flushPromises()

    expect(m.checkXml).toHaveBeenCalledWith(file)
    expect(cleared).toHaveBeenCalledWith('')
    expect(view.text()).toContain('Řádek 3: chybí VetaD')
  })
})
