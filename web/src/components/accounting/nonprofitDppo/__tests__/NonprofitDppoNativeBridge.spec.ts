import { beforeEach, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
const m = vi.hoisted(() => ({ get: vi.fn(), saveInputs: vi.fn(), finalize: vi.fn(), previewXmlUrl: vi.fn(), download: vi.fn(), taxpayerType: 'fo' as 'po' | 'fo' }))
vi.mock('@/api/taxReturn', () => ({ taxReturnApi: { ...m, advanceOverrides: vi.fn().mockResolvedValue({ overrides: [], schedules: [] }), advances: vi.fn().mockResolvedValue({ schedules: [] }), insurance: vi.fn().mockResolvedValue(null), xmlUrl: () => 'synthetic-final.xml' } }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listPeriods: vi.fn().mockResolvedValue([]) } }))
vi.mock('@/api/tax', () => ({ taxApi: { saveProfile: vi.fn() } }))
vi.mock('@/api/taxEvidence', () => ({ taxEvidenceApi: { closing: vi.fn().mockResolvedValue(null) } }))
vi.mock('@/utils/downloadFile', () => ({ downloadApiFile: m.download }))
vi.mock('@/stores/supplier', () => ({ useSupplierStore: () => ({ currentSupplier: { taxpayer_type: m.taxpayerType } }) }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ canRead: () => true, canWrite: () => true }) }))
vi.mock('vue-router', () => ({ useRoute: () => ({ query: { type: 'po', year: '2026', tab: 'upravy' } }), useRouter: () => ({ replace: vi.fn() }), RouterLink: { template: '<a><slot /></a>' } }))
vi.mock('@/composables/useYearOptions', async () => { const { computed } = await import('vue'); return { useYearOptions: () => computed(() => [2026]) } })
vi.mock('@/composables/useFormat', () => ({ formatMoney: String, formatMoneyWhole: String, formatDate: String }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key, tm: () => [], rt: String, te: () => false, locale: { value: 'cs' } }) }))
vi.mock('@/components/ui/ActionBar.vue', () => ({ default: { props: ['actions'], template: '<div><button v-for="a in actions" :key="a.key" v-show="a.show !== false" :data-action="a.key" :disabled="a.disabled" @click="a.run">{{a.label}}</button></div>' } }))
vi.mock('@/components/ui/DateInput.vue', () => ({ default: { template: '<input />' } }))
import Report from '@/pages/reports/IncomeTaxReport.vue'
function state() { return { return: { year: 2026, type: 'po', variant: 'radne', variant_seq: 1, status: 'draft', row_version: 4, inputs: { nonprofit: { reduction_kc: 200000, reduction_evidence: 'Synthetic native title', documented_lines: { keep: 1 } }, puz_to_registry: true } }, form_code: 'dppdp9', variant: 'radne', variant_seq: 1, available_variants: [], last_known_tax_suggested: null, computed: { lines: [], tax: 0, balance_due: 0, summary: {}, next_advances: { regime: 'none', count: 0, amount: 0, total: 0, note: '' } }, podklady: { accounting_decree: '504', period: { id: 7, starts_on: '2026-01-01', ends_on: '2026-12-31' }, suggestions: { addbacks: [], deductions: [] }, bank_accounts: [], bank_account: null, profile: {} }, warnings: [], tax_losses: { losses: [], available_total: 0, suggested: 0, carry_years: 5 }, prefinalize_check: null, nonprofit_filing_proof_hash: 'native-proof' } }
beforeEach(() => { vi.clearAllMocks(); m.taxpayerType = 'fo'; m.get.mockResolvedValue(state()); m.saveInputs.mockResolvedValue({ ...state(), return: { ...state().return, row_version: 5 }, nonprofit_filing_proof_hash: 'native-proof-after-save' }); m.finalize.mockResolvedValue({ ...state(), return: { ...state().return, status: 'final', row_version: 6 } }); m.previewXmlUrl.mockReturnValue('synthetic-po504-preview.xml'); m.download.mockResolvedValue({}) })
it('honors the explicit native PO deep link and never offers ineligible registry transmission', async () => { const w = mount(Report); await flushPromises(); expect(m.get).toHaveBeenCalledWith('po', 2026, 'radne', undefined); expect(w.findAll('label').some(l => l.text().includes('taxReturn.puz_to_registry'))).toBe(false); w.unmount() })
it('preserves typed nonprofit inputs when saving and passes the freshly recomputed proof to finalization', async () => { const w = mount(Report); await flushPromises(); const advance = w.findAll('label').find(l => l.text().startsWith('taxReturn.tax_paid_advances'))!; await advance.get('input').setValue('100'); await w.get('[data-action=finalize]').trigger('click'); await flushPromises(); expect(m.saveInputs.mock.calls[0]?.[2]).toMatchObject({ nonprofit: state().return.inputs.nonprofit, puz_to_registry: false }); expect(m.finalize).toHaveBeenCalledWith('po', 2026, 5, 'radne', undefined, 'native-proof-after-save'); w.unmount() })
it('uses the verified PO504 native draft XML preview', async () => { const w = mount(Report); await flushPromises(); await w.get('[data-action=xml]').trigger('click'); await flushPromises(); expect(m.previewXmlUrl).toHaveBeenCalledWith(2026, 'radne', undefined, 'po'); expect(m.download).toHaveBeenCalledWith('synthetic-po504-preview.xml'); w.unmount() })

it('hides registry transmission independently of the PO deep-link fix', async () => { m.taxpayerType = 'po'; const w = mount(Report); await flushPromises(); expect(w.findAll('label').some(l => l.text().includes('taxReturn.puz_to_registry'))).toBe(false); w.unmount() })

it('odstranění neplatného vstupu uloží spolu s rozepsanými změnami stránky', async () => {
 m.get.mockResolvedValue({ ...state(), preliminary: true, invalid_inputs: [{ kind: 'reduction', id: '', code: 'nonprofit_dppo_reduction_exceeded', message: 'Synthetic', amount: 200000, limit: 80000, value: 200000, removal: { nonprofit: { reduction_kc: 0 } } }] })
 const w = mount(Report); await flushPromises()
 await w.findAll('label').find(l => l.text().startsWith('taxReturn.tax_paid_advances'))!.get('input').setValue('100')
 await w.get('[data-test=invalid-input-remove-reduction]').trigger('click')
 expect(m.saveInputs).not.toHaveBeenCalled()
 await w.get('[data-test=invalid-input-confirm-reduction]').trigger('click'); await flushPromises()
 const sent = m.saveInputs.mock.calls[0]!.find((a: unknown) => typeof a === 'object' && a !== null && 'nonprofit' in a) as Record<string, unknown>
 expect(sent.nonprofit).toEqual({ reduction_kc: 0, reduction_evidence: 'Synthetic native title', documented_lines: { keep: 1 } })
 expect(Number(sent.tax_paid_advances)).toBe(100)
 w.unmount()
})
