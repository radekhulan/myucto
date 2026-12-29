import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { reactive } from 'vue'
import { i18nMessages } from '../../../../tests/locales'
import DppoDeductions from '../DppoDeductions.vue'

function render(year: number) {
  const i18n = createI18n({ legacy: false, locale: 'cs', messages: { cs: i18nMessages.cs } })
  return mount(DppoDeductions, {
    props: { start: year + '-01-01', end: year + '-12-31', rndAmount: 800, educationAmount: 0, unreadableDates: new Set<string>(),
      rnd: reactive([{ starts_on: year + '-01-01', ends_on: year + '-12-31', entitlement: 800, used_before: 0, applied: 800, remaining: 0 }]),
      group: [], education: [] },
    global: { plugins: [i18n] },
  })
}

describe('DPPO table F', () => {
  it.each([[2025, 4], [2026, 6]])('selects the form for %i and caps its row count', async (year, max) => {
    const view = render(year)
    expect(view.text().includes('Přidat osobu')).toBe(year === 2026)
    const add = view.findAll('button').find(b => b.text() === 'Přidat období')!
    for (let n = 1; n < max; n++) await add.trigger('click')
    expect(view.findAll('[data-field=applied]')).toHaveLength(max)
    expect(add.attributes('disabled')).toBeDefined()
  })

  it('recomputes a saved balance, supports expiry and applies the sum', async () => {
    const view = render(2026)
    await view.get('[data-field=applied]').setValue('500')
    expect(view.props('rnd')[0]?.remaining).toBeUndefined()
    await view.get('input[type=checkbox]').setValue(true)
    expect(view.props('rnd')[0]?.remaining).toBe(0)
    await view.findAll('button').find(b => b.text() === 'Přenést součet do přiznání')!.trigger('click')
    expect(view.emitted('apply')).toEqual([['rnd', 500]])
  })

  it('warns when the calculated line is lower than the claimed total', async () => {
    const view = render(2026)
    await view.setProps({ lines: [{ line: 242, value: 800 }] })
    expect(view.find('[data-testid=table-f-line-rnd]').exists()).toBe(false)
    await view.setProps({ lines: [{ line: '242', value: 300 }] })
    expect(view.get('[data-testid=table-f-line-rnd]').text()).toContain('Vypočtený ř. 242 je 300')
  })
})
