import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { reactive, toRaw } from 'vue'
import { i18nMessages } from '../../../../tests/locales'

vi.mock('@/api/codebooks', () => ({ codebooksApi: { countries: async () => [{ iso2: 'SK', iso3: 'SVK', name_cs: 'Slovensko', name_en: 'Slovakia', is_eu: true }] } }))
const { default: DppoForeignIncome } = await import('../DppoForeignIncome.vue')

function render(line130 = 0) {
  const i18n = createI18n({ legacy: false, locale: 'cs', messages: { cs: i18nMessages.cs } })
  const keys = new WeakMap<object, number>()
  let last = 0
  const itemKey = (row: object) => keys.get(toRaw(row)) ?? keys.set(toRaw(row), ++last).get(toRaw(row))!
  return mount(DppoForeignIncome, { props: { exempt: reactive([]), states: reactive([]), separate: reactive([]), full: 0, line130, itemKey, rowError: () => '' }, global: { plugins: [i18n] } })
}
type View = ReturnType<typeof render>
const click = (view: View, text: string) => view.findAll('button').find(b => b.text() === text)!.trigger('click')

describe('DPPO foreign income', () => {
  it('stays collapsed until something is filled in', async () => {
    const view = render()
    expect(view.get('details').attributes('open')).toBeUndefined()
    await view.setProps({ full: 5 })
    expect(view.get('details').attributes('open')).toBeDefined()
  })

  it('offers the total for line 130 until it matches', async () => {
    const view = render()
    await click(view, 'Přidat příjem')
    await view.get('[data-testid=foreign-separate] [data-field=amount]').setValue('100000')
    await view.setProps({ separate: [...view.props('separate')] })
    await view.get('[data-testid=foreign-line130]').trigger('click')
    expect(view.emitted('line130')).toEqual([[100000]])
    await view.setProps({ line130: 100000 })
    expect(view.find('[data-testid=foreign-line130]').exists()).toBe(false)
  })

  it('adds and removes exempt income and credit rows', async () => {
    const view = render()
    await click(view, 'Přidat vyňatý příjem')
    await click(view, 'Přidat stát')
    expect(view.props('exempt')).toEqual([{ country: '', text: '', amount: 0 }])
    expect(view.props('states')).toEqual([{ country: '', tax: 0, income: 0, expenses: 0 }])
    await view.setProps({ states: [...view.props('states')] })
    await view.get('[data-testid=foreign-credit] button.text-danger-600').trigger('click')
    expect(view.props('states')).toEqual([])
  })
})
