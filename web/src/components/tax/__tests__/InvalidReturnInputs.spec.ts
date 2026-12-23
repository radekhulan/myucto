import { expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import type { InvalidReturnInput } from '@/api/taxReturn'
import InvalidReturnInputs from '../InvalidReturnInputs.vue'

const reduction: InvalidReturnInput = { kind: 'reduction', id: '', code: 'nonprofit_dppo_reduction_exceeded', message: 'Serverová hláška', amount: 100000, limit: 80000, value: 100000, removal: { nonprofit: { reduction_kc: 0 } } }
const line: InvalidReturnInput = { kind: 'documented_line', id: 'line:12', code: 'neznamy_kod', message: 'Serverová hláška', amount: null, limit: null, value: {}, removal: { nonprofit: { documented_lines: {} } }, source: { document: 'SYN-7', date: '2026-03-02', account: '602100', asset: null } }
function render(props: Partial<{ items: InvalidReturnInput[]; canEdit: boolean; busy: boolean; reductionRoute: { name: string }; savesPage: boolean }> = {}, locale = 'cs') {
  const i18n = createI18n({ legacy: false, locale, messages: { cs, en } as never })
  return mount(InvalidReturnInputs, { props: { items: [reduction, line], canEdit: true, busy: false, ...props }, global: { plugins: [i18n], stubs: { RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' } } } })
}

it('ukáže předběžnost, uloženou částku, limit i důvod v obou jazycích', () => {
  const text = render().text().replace(/\s/g, ' ')
  expect(text).toContain(cs.taxReturn.invalid_inputs.title)
  expect(text).toMatch(/100 000.*80 000/)
  expect(text).toContain(cs.taxReturn.invalid_inputs.reason.nonprofit_dppo_reduction_exceeded)
  expect(text).toContain('Serverová hláška')
  expect(render({}, 'en').text()).toContain(en.taxReturn.invalid_inputs.kind.reduction)
})

it('zápis pojmenuje dokladem a účtem, ne interním klíčem', () => {
  const text = render().text()
  expect(text).toContain('SYN-7')
  expect(text).toContain('602100')
  expect(text).not.toContain('line:')
})

it('bez dohledaného zápisu odliší položky řádkem přiznání a doložením', () => {
  const lost = { ...line, source: null, value: { line: 110, evidence: 'Syntetické doložení' } }
  const text = render({ items: [lost] }).text()
  expect(text).toContain('řádek 110 · Syntetické doložení')
  expect(text).not.toContain('line:')
})

it('u snížení nabídne přechod na jeho úpravu, u evidence ztrát žádné odstranění', () => {
  expect(render({ reductionRoute: { name: 'accounting-nonprofit-dppo' } }).get('[data-test=invalid-input-edit-reduction]').attributes('data-to')).toContain('accounting-nonprofit-dppo')
  expect(render().find('[data-test=invalid-input-edit-reduction]').exists()).toBe(false)
  expect(render({ items: [{ ...line, kind: 'loss_register', id: '', removal: null, source: null }] }).findAll('button')).toHaveLength(0)
})

it('odstraní jen potvrzenou položku a pošle její removal', async () => {
  const w = render()
  await w.get('[data-test=invalid-input-remove-reduction]').trigger('click')
  expect(w.emitted('remove')).toBeUndefined()
  await w.get('[data-test=invalid-input-confirm-reduction]').trigger('click')
  expect(w.emitted('remove')).toEqual([[reduction.removal]])
})

it('u vady přílohy ztrát netvrdí, že výpočet údaje vynechal', () => {
  const register: InvalidReturnInput = { ...line, kind: 'loss_register', id: '', code: 'loss_appendix_period_proof_required', removal: null, source: null }
  const text = render({ items: [register] }).text()
  expect(text).toContain(cs.taxReturn.invalid_inputs.intro_appendix)
  expect(text).not.toContain(cs.taxReturn.invalid_inputs.intro)
  const period = render({ items: [{ ...register, kind: 'loss_period', code: 'loss_allocation_period_unsupported' }] }).text()
  expect(period).toContain(cs.taxReturn.invalid_inputs.reason.loss_allocation_period_unsupported)
  expect(period).toContain(cs.taxReturn.invalid_inputs.intro_period)
  expect(period).not.toContain(cs.taxReturn.invalid_inputs.intro_appendix)
})

it('u stránky s rozepsanými změnami řekne, že se uloží také', async () => {
  const w = render({ savesPage: true })
  await w.get('[data-test=invalid-input-remove-reduction]').trigger('click')
  expect(w.text()).toContain(cs.taxReturn.invalid_inputs.confirm_page)
})

it('bez práva nebo bez neplatných vstupů nenabídne odstranění', () => {
  expect(render({ canEdit: false }).findAll('button')).toHaveLength(0)
  expect(render({ items: [] }).find('section').exists()).toBe(false)
})
