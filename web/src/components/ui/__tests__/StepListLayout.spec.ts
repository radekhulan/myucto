import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import StepListLayout from '../StepListLayout.vue'

describe('StepListLayout', () => {
  it('keeps the width of the steps of the closing guide', () => {
    const columns = (source: string) => source.match(/lg:grid-cols-\[(\d+px)_/)?.[1]
    const guide = readFileSync(resolve(process.cwd(), 'src/pages/accounting/PeriodClosing.vue'), 'utf8')
    expect(columns(guide)).toBeTruthy()
    expect(columns(mount(StepListLayout).get('div').classes().join(' '))).toBe(columns(guide))
  })

  it('leaves the column of the steps empty when the page has none, so the content takes the whole width', () => {
    const w = mount({ components: { StepListLayout }, props: ['shown'], template: '<StepListLayout><template #steps><p v-if="shown">kroky</p></template>obsah</StepListLayout>' }, { props: { shown: false } })
    expect(w.get('[data-steps]').element.matches(':empty')).toBe(true)
    expect(w.text()).toBe('obsah')
    // Bez této třídy by obsah spadl do úzkého sloupce kroků.
    expect(w.get('div').classes()).toContain('lg:has-[>[data-steps]:empty]:grid-cols-1')
  })
})
