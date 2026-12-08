import { beforeEach, describe, expect, it, vi } from 'vitest'
import { numberingSettingsTarget } from '@/api/errors'

const push = vi.fn()
const toastError = vi.fn()

vi.mock('vue-router', () => ({ useRouter: () => ({ push }) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: toastError }) }))

import { useNumberingTemplateToast } from '../useNumberingTemplateToast'

function apiError(code: string, message = 'Serverová hláška') {
  return { response: { status: 422, data: { error: { code, message } } } }
}

describe('numberingSettingsTarget', () => {
  it('pozná chybějící šablonu číselné řady a vede do Číslování faktur', () => {
    expect(numberingSettingsTarget(apiError('numbering_template_missing')))
      .toEqual({ name: 'admin-settings', query: { tab: 'numbering' } })
  })

  it('jiné chyby ani chyba bez odpovědi cíl nemají', () => {
    expect(numberingSettingsTarget(apiError('varsymbol_failed'))).toBeNull()
    expect(numberingSettingsTarget(new Error('síť'))).toBeNull()
  })
})

describe('useNumberingTemplateToast', () => {
  beforeEach(() => {
    push.mockReset()
    toastError.mockReset()
  })

  it('u chybějící šablony ukáže přeloženou hlášku s tlačítkem do nastavení číslování', () => {
    useNumberingTemplateToast()(apiError('numbering_template_missing'), 'fallback')

    expect(toastError).toHaveBeenCalledTimes(1)
    const [message, action] = toastError.mock.calls[0]!
    expect(message).toBe('invoice.numbering_template_missing')
    expect(action.label).toBe('invoice.numbering_template_missing_action')
    action.handler()
    expect(push).toHaveBeenCalledWith({ name: 'admin-settings', query: { tab: 'numbering' } })
  })

  it('jinou chybu ukáže beze změny a bez tlačítka', () => {
    useNumberingTemplateToast()(apiError('stock.error.insufficient_stock', 'Nedostatek zásob'), 'fallback')

    expect(toastError).toHaveBeenCalledWith('Nedostatek zásob')
  })
})
