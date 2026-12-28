import { expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { createI18n } from 'vue-i18n'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import type { AdvanceSchedule } from '@/api/taxReturn'
import AdvancePaymentForm from '../AdvancePaymentForm.vue'

const schedule: AdvanceSchedule = {
  id: 1, taxpayer_type: 'po', advance_kind: 'tax', period_year: 2025, seq_no: 1, amount: 150000, due_date: '2025-06-16', variable_symbol: null,
  status: 'planned', paid_amount: 0, paid_on: null, matched_transaction_id: null, paid_source: 'bank', match_confidence: 'exact', is_overdue: false,
}
function render(locale = 'cs') {
  const i18n = createI18n({ legacy: false, locale, messages: { cs, en } as never })
  return mount(AdvancePaymentForm, { props: { schedule, busy: false }, global: { plugins: [i18n] }, attachTo: document.body })
}
const submit = async (w: ReturnType<typeof render>) => {
  await w.get('form').trigger('submit')
  await nextTick()
  await nextTick()
}
const date = (w: ReturnType<typeof render>) => w.get('input[type=text]')

it('předvyplní předpis a splatnost a odešle upravenou částku i datum', async () => {
  const w = render()
  await submit(w)
  expect(w.emitted('confirm')?.[0]).toEqual([{ amount: 150000, paidOn: '2025-06-16' }])
  await w.get('[data-testid=advance-payment-amount]').setValue('60000.5')
  await date(w).setValue('20.06.2025')
  await date(w).trigger('blur')
  await submit(w)
  expect(w.emitted('confirm')?.[1]).toEqual([{ amount: 60000.5, paidOn: '2025-06-20' }])
  w.unmount()
})

it.each([
  ['', 'required_payment'], ['0', 'required_payment'], ['0.004', 'required_payment'], ['-5', 'negative_amount'], ['1000000000000', 'too_large_advance'],
] as const)('částku „%s“ odmítne u pole', async (value, key) => {
  for (const [locale, texts] of [['cs', cs], ['en', en]] as const) {
    const w = render(locale)
    await w.get('[data-testid=advance-payment-amount]').setValue(value)
    await submit(w)
    expect(w.get('[data-testid=amount-error]').text()).toBe(texts.taxReturn.amount_error[key])
    expect(w.emitted('confirm')).toBeUndefined()
    w.unmount()
  }
})

it('nečitelné ani prázdné datum neodešle a řekne to u pole', async () => {
  const w = render()
  await date(w).trigger('focusin')
  await date(w).setValue('31.02.2025')
  await submit(w)
  await date(w).trigger('focusout')
  expect(w.get('[data-testid=date-error]').text()).toBe(cs.common.date_input.invalid)
  expect(w.emitted('confirm')).toBeUndefined()
  await date(w).setValue('')
  await date(w).trigger('blur')
  await submit(w)
  expect(w.get('[data-testid=advance-payment-date-error]').text()).toBe(cs.taxReturn.advance_paid_on_required)
  expect(w.emitted('confirm')).toBeUndefined()
  w.unmount()
})

it('chyba serveru zmizí po opravě pole', async () => {
  const w = render()
  await w.setProps({ errors: { amount: 'Chyba částky', paid_on: 'Chyba data' } })
  expect(w.get('[data-testid=amount-error]').text()).toBe('Chyba částky')
  expect(w.get('[data-testid=advance-payment-date-error]').text()).toBe('Chyba data')
  await w.get('[data-testid=advance-payment-amount]').setValue('10')
  expect(w.find('[data-testid=amount-error]').exists()).toBe(false)
  w.unmount()
})
