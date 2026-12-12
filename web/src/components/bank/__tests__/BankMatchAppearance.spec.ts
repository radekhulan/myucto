import { mount } from '@vue/test-utils'
import { ref } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import type { BankTransactionActions } from '@/composables/useBankTransactionActions'
import type { TablePrefsCtrl } from '@/composables/useTablePrefs'
import BankMatchModal from '../BankMatchModal.vue'
import { bankAppearanceKey } from '../bankAppearance'

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canWrite: () => true }) }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string) => key }),
}))

function open({ inline = false, bank = true } = {}) {
  const density = ref<'comfortable' | 'compact'>(bank ? 'comfortable' : 'compact')
  const appearance = { density, setDensity: (mode: typeof density.value) => { density.value = mode } } as TablePrefsCtrl
  const actions = {
    matchingTx: ref(13),
    matchCtx: ref({ amount: -345, currency: 'CZK', posted_at: '2026-03-01' }),
    matchSearch: ref(''),
    matchVarsymbol: ref(''),
    matchCandidates: ref([]),
    splitSuggestions: ref([]),
    splitWindow: ref(14),
    matchError: ref('Platbu zatím nelze spárovat.'),
    matchBusy: ref(false),
    canMatchAnyDocument: () => true,
    confirmMatch: vi.fn(),
  }
  const wrapper = mount(BankMatchModal, {
    props: { inline, actions: actions as unknown as BankTransactionActions },
    global: {
      provide: {
        [bankAppearanceKey as symbol]: bank ? appearance : null,
      },
      stubs: { SearchableSelect: true, MatchSuggestionPanel: true, PaymentMethodModal: true },
    },
  })
  return { wrapper, density, actions }
}

describe('BankMatchModal – zobrazení pohybu', () => {
  it('uchová hledání, variabilní symbol a chybu při přepnutí vzhledu před potvrzením', async () => {
    const { wrapper, density, actions } = open()
    const modal = wrapper.get('[data-test="bank-match-modal"]')
    const search = modal.get('input[type="search"]')
    const variableSymbol = modal.get('input[inputmode="numeric"]')
    await search.setValue('Dlouhý název účetního partnera')
    await variableSymbol.setValue('0123456789')
    const toggle = modal.get('[data-test="document-density-toggle"] button')
    await toggle.trigger('click')
    expect(density.value).toBe('compact')
    expect(modal.attributes('data-document-density')).toBe('compact')
    expect(modal.get('input[type="search"]').element).toBe(search.element)
    expect(modal.get('input[inputmode="numeric"]').element).toBe(variableSymbol.element)
    expect(actions.matchSearch.value).toBe('Dlouhý název účetního partnera')
    expect(actions.matchVarsymbol.value).toBe('0123456789')
    expect(modal.get('[role="alert"]').text()).toBe('Platbu zatím nelze spárovat.')
    expect(actions.confirmMatch).not.toHaveBeenCalled()

    const confirm = modal.findAll('button').find(button => button.text() === 'bank.match')!
    await confirm.trigger('click')
    expect(actions.confirmMatch).toHaveBeenCalledOnce()
    wrapper.unmount()
  })

  it('použije předvolbu v řádku bez druhého přepínače a zachová vzhled mimo bankovní agendu', async () => {
    const inline = open({ inline: true })
    inline.density.value = 'compact'
    await inline.wrapper.vm.$nextTick()
    expect(inline.wrapper.get('[data-test="bank-match-modal"]').attributes('data-document-density')).toBe('compact')
    expect(inline.wrapper.find('[data-test="document-density-toggle"]').exists()).toBe(false)
    inline.wrapper.unmount()

    const invoice = open({ bank: false })
    expect(invoice.wrapper.find('[data-test="document-density-toggle"]').exists()).toBe(false)
    expect(invoice.wrapper.get('[data-test="bank-match-modal"]').attributes('data-document-density')).toBeUndefined()
    expect(invoice.wrapper.text()).toContain('bank.vs_hint')
    invoice.wrapper.unmount()
  })
})
