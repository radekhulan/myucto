import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

const m = vi.hoisted(() => ({ accounting: true }))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ canRead: (key: string) => key !== 'accounting' || m.accounting }),
}))
vi.mock('@/composables/useFormat', () => ({ formatDate: (value: string) => value }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

import PostingBadge from '../PostingBadge.vue'

function mountBadge(accounting: boolean) {
  m.accounting = accounting
  return mount(PostingBadge, { props: { bookedAt: null, journalEntryId: 7, withLabel: true } })
}

describe('PostingBadge', () => {
  it('s právem čtení účetnictví odkazuje na zápis v deníku', () => {
    const wrapper = mountBadge(true)
    const link = wrapper.get('a')
    expect(JSON.parse(link.attributes('data-to')!)).toEqual({ name: 'accounting-journal', query: { entry_id: '7' } })
    expect(link.text()).toBe('common.booked_badge')
  })

  it('bez práva čtení účetnictví zůstane štítek Zaúčtováno, jen bez odkazu', () => {
    const wrapper = mountBadge(false)
    expect(wrapper.find('a').exists()).toBe(false)
    expect(wrapper.text()).toBe('common.booked_badge')
    expect(wrapper.get('[aria-label="common.booked_badge"]').classes()).toContain('text-success-600')
  })
})
