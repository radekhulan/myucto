import { ref } from 'vue'
import { describe, expect, it, vi, beforeEach } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import type { TakenOverDraftCard } from '@/api/assets'

const m = vi.hoisted(() => ({
  preview: vi.fn(),
  activate: vi.fn(),
  toast: { success: vi.fn(), warning: vi.fn(), error: vi.fn() },
}))

vi.mock('vue-i18n', async (importOriginal) => ({
  ...(await importOriginal<typeof import('vue-i18n')>()),
  useI18n: () => ({ locale: ref('cs-CZ'), t: (key: string) => key }),
}))
vi.mock('@/api/assets', () => ({ assetsApi: { takenOverDrafts: m.preview, activateTakenOverDrafts: m.activate } }))
vi.mock('@/composables/useToast', () => ({ useToast: () => m.toast }))

import TakenOverDraftsDialog from '@/components/accounting/TakenOverDraftsDialog.vue'

function card(id: number, state: TakenOverDraftCard['state'], extra: Partial<TakenOverDraftCard> = {}): TakenOverDraftCard {
  return {
    id, inventory_number: `INV-${id}`, name: 'Karta', input_price: 1000, increased_price: 1000, put_into_use_date: '2024-01-10',
    tax_method: 'straight', tax_group: 2, opening_acc_months: 35, opening_acc_amount: 500, opening_tax_years: 2, opening_tax_amount: 400,
    covered_to: '2026-12', booked_551: 120, taken_over_551: 120, last_booked_month: '2026-12', tax_in_year: 200, accounting_in_year: null,
    disposal: null, review_notes: [], issues: [], state, ...extra,
  }
}

function mountDialog() {
  return mount(TakenOverDraftsDialog, {
    props: { fiscalYear: 2026 },
    global: { stubs: { RouterLink: { props: ['to'], template: '<a><slot /></a>' }, Modal: { template: '<div><slot /></div>' }, EmptyState: true } },
  })
}

describe('TakenOverDraftsDialog', () => {
  beforeEach(() => {
    m.preview.mockReset()
    m.activate.mockReset()
    m.preview.mockResolvedValue({
      fiscal_year: 2026, starts_on: '2026-01-01', ends_on: '2026-12-31',
      cards: [
        card(1, 'ready'),
        card(2, 'review', { review_notes: ['Převod z POHODY - ke kontrole: ověřte účet.'] }),
        card(3, 'blocked', { issues: [{ code: 'journal_beyond_opening', severity: 'blocked', message: 'Deník končí později.' }] }),
      ],
      summary: { ready: 1, review: 1, blocked: 1, booked_551: 360, taken_over_551: 360 },
    })
  })

  it('předvybere připravené karty, kartu ke kontrole jen po zaškrtnutí a blokovanou nenabízí', async () => {
    m.activate.mockResolvedValue({ activated: [1, 2], disposed: [], failed: [] })
    const w = mountDialog()
    await flushPromises()
    expect(m.preview).toHaveBeenCalledWith(2026)

    const boxes = w.findAll('input[type="checkbox"]')
    expect(boxes).toHaveLength(2)
    expect((boxes[0].element as HTMLInputElement).checked).toBe(true)
    expect((boxes[1].element as HTMLInputElement).checked).toBe(false)
    expect(w.text()).toContain('Deník končí později.')
    expect(w.text()).toContain('accounting.assets.taken_over.open_card')

    await boxes[1].setValue(true)
    const run = w.findAll('button').find(b => b.text().includes('accounting.assets.taken_over.run'))!
    await run.trigger('click')
    await flushPromises()
    expect(m.activate).toHaveBeenCalledWith(2026, [1, 2])
    expect(w.emitted('done')).toHaveLength(1)
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('karty, které se zařadit nepodařilo, ukáže s důvodem a náhled obnoví', async () => {
    m.activate.mockResolvedValue({ activated: [], disposed: [], failed: [{ id: 1, inventory_number: 'INV-1', code: 'journal_beyond_opening', message: 'Mezitím přibyl odpis.' }] })
    const w = mountDialog()
    await flushPromises()
    const run = w.findAll('button').find(b => b.text().includes('accounting.assets.taken_over.run'))!
    await run.trigger('click')
    await flushPromises()
    expect(w.text()).toContain('INV-1: Mezitím přibyl odpis.')
    expect(m.preview).toHaveBeenCalledTimes(2)
    expect(w.emitted('close')).toBeUndefined()
  })
})
