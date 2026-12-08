import { afterEach, describe, expect, it, vi } from 'vitest'
import { installRateLimitNotice, uninstallRateLimitNotice } from '../rateLimitNotice'
import { useToast } from '@/composables/useToast'
import cs from '@/i18n/cs.json'

vi.mock('@/i18n', async () => {
  const { createI18n } = await import('vue-i18n')
  const messages = (await import('@/i18n/cs.json')).default
  return { i18n: createI18n({ legacy: false, locale: 'cs', messages: { cs: { common: { rate_limited: messages.common.rate_limited } } } }) }
})

describe('toast při 429', () => {
  afterEach(() => {
    uninstallRateLimitNotice()
    useToast().toasts.value.splice(0)
  })

  it('ukáže jedno srozumitelné varování i pro víc odmítnutých požadavků', () => {
    installRateLimitNotice()
    window.dispatchEvent(new CustomEvent('myucto:rate-limited'))
    window.dispatchEvent(new CustomEvent('myucto:rate-limited'))
    const toasts = useToast().toasts.value
    expect(toasts).toHaveLength(1)
    expect(toasts[0]).toMatchObject({ type: 'warning' })
    expect(toasts[0]!.text).toBe(cs.common.rate_limited)
    expect(toasts[0]!.text).toBe('Příliš mnoho požadavků, zkuste to za chvíli.')
  })
})
