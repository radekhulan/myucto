import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import type { VatClassification } from '@/api/vatClassifications'
import VatClassificationSelect from './VatClassificationSelect.vue'

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (_key: string, args: object) => JSON.stringify(args) }) }))

describe('VatClassificationSelect', () => {
  const label = 'Pořízení zboží z jiného členského státu se samovyměřením a nárokem na odpočet'
  const classifications = [
    { code: '23', label, dphdp3_line: '3', dphdp3_line_secondary: '43', kh_section: 'A.2' },
    { code: 'mimo', label: 'Mimo předmět' },
  ] as VatClassification[]

  it.each(['23', 'narokem na odpocet'])('vyhledá %s a zobrazí celý popis i obě vazby', async query => {
    const wrapper = mount(VatClassificationSelect, { props: { classifications, placeholder: 'Výběr' }, global: { stubs: { teleport: true } } })
    const input = wrapper.get('input')
    await input.trigger('focus')
    await input.setValue(query)
    expect(wrapper.findAll('[role=option]')).toHaveLength(1)
    const row = wrapper.get('[role=option]')
    expect(row.get('strong').text()).toBe('23')
    expect(row.text()).toContain(label)
    expect(row.attributes('title')).toContain('3, 43')
    expect(row.attributes('title')).toContain('A.2')
    await row.trigger('click')
    expect(wrapper.emitted('update:modelValue')).toEqual([['23']])
    await wrapper.setProps({ modelValue: '23' })
    expect(wrapper.attributes('title')).toContain(label)
    wrapper.unmount()
  })
})
