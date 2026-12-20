import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { AgendaAutoSetupResult } from '@/api/portfolioAgendas'
import PortfolioAgendaAutoSetup from '../PortfolioAgendaAutoSetup.vue'

const autoSetup = vi.hoisted(() => vi.fn())
vi.mock('@/api/portfolioAgendas', () => ({ portfolioAgendasApi: { autoSetup } }))
vi.mock('vue-i18n', async importOriginal => ({
  ...await importOriginal<typeof import('vue-i18n')>(),
  useI18n: () => ({ t: (key: string, values?: Record<string, unknown>) => values ? `${key} ${JSON.stringify(values)}` : key, locale: { value: 'cs' } }),
}))

function result(dryRun: boolean, proposals: AgendaAutoSetupResult['proposals'] = []): AgendaAutoSetupResult {
  return {
    year: 2026, dry_run: dryRun, proposals, skipped: [],
    companies: new Set(proposals.map(p => p.company_id)).size, rules: proposals.length,
  }
}

const proposals: AgendaAutoSetupResult['proposals'] = [
  { company_id: 1, company_name: 'Příklad s.r.o.', agenda: 'vat', effective_from: '2026-01-01', enabled: true, cadence: 'monthly', reason: 'vat' },
  { company_id: 1, company_name: 'Příklad s.r.o.', agenda: 'payroll', effective_from: '2026-03-01', enabled: true, cadence: 'monthly', reason: 'employment' },
  { company_id: 2, company_name: 'Fyzická osoba', agenda: 'oss', effective_from: '2026-10-01', enabled: false, cadence: 'quarterly', reason: 'validity_ended' },
]

function open() {
  return mount(PortfolioAgendaAutoSetup, { props: { year: 2026 }, attachTo: document.body })
}

const $ = (selector: string) => document.body.querySelector<HTMLElement>(selector)
const $$ = (selector: string) => [...document.body.querySelectorAll<HTMLElement>(selector)]

describe('PortfolioAgendaAutoSetup', () => {
  beforeEach(() => {
    autoSetup.mockReset()
    document.body.innerHTML = ''
  })

  it('načte náhled bez ukládání a seskupí návrhy podle firmy s důvodem', async () => {
    autoSetup.mockResolvedValueOnce(result(true, proposals))
    const dialog = open()
    await flushPromises()

    expect(autoSetup).toHaveBeenCalledExactlyOnceWith(2026, true)
    expect($$('[data-auto-company]').map(group => group.dataset.autoCompany)).toEqual(['1', '2'])
    expect($$('[data-auto-company="1"] [data-auto-agenda]')).toHaveLength(2)
    expect($('[data-auto-company="1"] [data-auto-agenda="payroll"]')?.textContent).toContain('portfolio.agendas.default_reasons.employment')
    expect($('[data-auto-company="2"] [data-auto-agenda="oss"]')?.textContent).toContain('portfolio.agendas.auto.disabled_from')
    expect($('[data-test="agenda-auto-summary"]')?.textContent).toContain('"rules":3')
    dialog.unmount()
  })

  it('po potvrzení uloží návrhy a předá výsledek', async () => {
    autoSetup.mockResolvedValueOnce(result(true, proposals)).mockResolvedValueOnce(result(false, proposals))
    const dialog = open()
    await flushPromises()

    $('[data-action="apply-auto-setup"]')?.click()
    await flushPromises()

    expect(autoSetup).toHaveBeenLastCalledWith(2026, false)
    expect(dialog.emitted('saved')?.[0]?.[0]).toMatchObject({ dry_run: false, rules: 3 })
    dialog.unmount()
  })

  it('bez návrhů ukáže, že je vše nastavené, a nenabídne uložení', async () => {
    autoSetup.mockResolvedValueOnce(result(true))
    const dialog = open()
    await flushPromises()

    expect($('[data-test="agenda-auto-empty"]')).not.toBeNull()
    expect(document.body.textContent).toContain('portfolio.agendas.auto.empty')
    expect($('[data-action="apply-auto-setup"]')).toBeNull()
    expect(autoSetup).toHaveBeenCalledTimes(1)
    dialog.unmount()
  })
})
