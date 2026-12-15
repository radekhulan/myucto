import { flushPromises, mount } from '@vue/test-utils'
import { KeepAlive, defineComponent, h, ref } from 'vue'
import { createI18n } from 'vue-i18n'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import Detail from '../MembershipMemberDetail.vue'
import { formatDateRange } from '../membershipFormat'
import { formatDate, formatMoneyMinor } from '@/composables/useFormat'
import { appIsoDate } from '@/utils/date'
import { i18n } from '@/i18n'
import type { ClaimRow, MemberDetail, MemberRevision } from '@/api/nonprofitMembership'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'

const api = vi.hoisted(() => ({ member: vi.fn(), claim: vi.fn() }))
vi.mock('@/api/nonprofitMembership', () => ({ membershipApi: api }))
vi.mock('@/api/accounting', () => ({ accountingApi: { listAccounts: vi.fn() } }))
vi.mock('@/api/nonprofitDppo', () => ({ nonprofitDppoApi: { profile: vi.fn() } }))
// Potvrzení akcí jde jako v celé aplikaci do toastu.
const toast = vi.hoisted(() => ({ success: vi.fn(), warning: vi.fn(), error: vi.fn(), info: vi.fn() }))
vi.mock('@/composables/useToast', () => ({ useToast: () => toast }))

const ActionBar = defineComponent({
  props: ['actions'],
  setup: p => () => h('div', (p.actions as Array<{ key: string; label: string; disabled?: boolean; disabledReason?: string; tier?: string; show?: unknown; run: () => void }>)
    .filter(a => a.show !== false).map(a => h('button', { 'data-action': a.key, 'data-tier': a.tier, disabled: a.disabled, 'data-reason': a.disabled ? a.disabledReason : undefined, onClick: a.run }, a.label))),
})
// Formuláře detailu jsou v okně; v testu se vykreslí na místě i s nadpisem.
const Modal = defineComponent({ name: 'Modal', props: ['title', 'widthClass'], emits: ['close'], setup: (p, { slots }) => () => h('div', { 'data-stub': 'modal', 'data-title': p.title }, [slots.default?.(), slots.footer?.()]) })
// Akce řádku předpisu jako tlačítka s klíčem, stavem a důvodem zašednutí.
const RowActionsMenu = defineComponent({
  props: ['actions', 'inlineCount', 'iconOnly'],
  setup: p => () => h('div', (p.actions as Array<{ key: string; label: string; disabled?: boolean; disabledReason?: string; show?: unknown; run: () => void }>)
    .filter(a => a.show !== false).map(a => h('button', { 'data-action': a.key, disabled: a.disabled, title: a.disabled ? a.disabledReason : undefined, onClick: a.run }, a.label))),
})
const RevisionForm = defineComponent({ name: 'MembershipRevisionForm', props: ['supplier', 'canManage', 'member', 'history'], emits: ['done', 'close', 'lock', 'dirty'], setup: () => () => h('div', { 'data-stub': 'revision' }) })
const IssueFlow = defineComponent({ name: 'MembershipIssueFlow', props: ['supplier', 'canManage', 'member', 'history', 'periods'], emits: ['done', 'close', 'lock'], setup: () => () => h('div', { 'data-stub': 'issue' }) })
const ReverseFlow = defineComponent({ name: 'MembershipReverseFlow', props: ['supplier', 'canManage', 'member', 'claim', 'periods'], emits: ['done', 'close', 'lock'], setup: () => () => h('div', { 'data-stub': 'reverse' }) })

const revision = (no: number, from: string, status: MemberRevision['status'] = 'active'): MemberRevision => ({
  id: no, supplier_id: 5, member_id: 9, revision_no: no, previous_id: no > 1 ? no - 1 : null, effective_from: from, status,
  legal_basis: { organisation_form: 'association', relationship: 'nonreciprocal_membership', reference: `ref ${no}`, evidence: `evidence ${no}` },
  idempotency_key: `k${no}`, request_hash: 'a', parent_hash: 'b', record_hash: 'c', created_by: 1,
})
const claim = (id: number, cents: number, settlement: ClaimRow['settlement'], overrides: Partial<ClaimRow> = {}): ClaimRow => ({
  claim_id: id, case_id: 40 + id, operation_id: id, member_id: 9, client_id: 3, amount_cents: cents, reversal_claim_id: null,
  accounting_date: '2026-03-01', due_date: '2026-03-31', journal_entry_id: 100 + id, receivable_line_id: 200 + id, line_no: 1, account_id: 7,
  posted_at: '2026-03-01 10:00:00', reversed_by: null, title_key: `DUES-${id}`, period_from: '2026-01-01', period_to: '2026-12-31', settlement, ...overrides,
})
const unreconciled = { status: 'unreconciled', paid_cents: 0, open_cents: 100000, pairing_id: null, evidence: 'no_native_pairing' } as const
const ambiguous = { status: 'ambiguous', paid_cents: null, open_cents: null, pairing_id: 4, evidence: 'pairing_not_exact_native_payment' } as const
const partial = { status: 'partially_settled', paid_cents: 50000, open_cents: 30000, pairing_id: 5, evidence: 'journal_line_pairing_bank_or_cash' } as const
const reversed = { status: 'reversed', paid_cents: null, open_cents: 0, pairing_id: null, evidence: 'membership_reversal_claim' } as const
const period = { id: 11, supplier_id: 5, fiscal_year: 2026, starts_on: '2000-01-01', ends_on: '2099-12-31', status: 'open' as const, closed_at: null, created_at: '' }

function detail(history: MemberRevision[], items: ClaimRow[], next: number | null = null): MemberDetail {
  return {
    member: { id: 9, supplier_id: 5, client_id: 3, member_number: 'M-1', created_by: 1 }, history,
    balance: { member_id: 9, page_active_claim_cents: 0, page_open_cents: 0, page_needs_review_count: 0, items, next_after_claim_id: next },
  }
}
function mounted(props: Record<string, unknown> = {}, locale = 'cs') {
  return mount(Detail, {
    props: { supplier: 5, canManage: true, memberId: 9, label: 'Synthetic member', periods: [period], ...props },
    global: {
      plugins: [createI18n({ legacy: false, locale, messages: { cs, en } })],
      stubs: { ActionBar, Modal, RowActionsMenu, MembershipRevisionForm: RevisionForm, MembershipIssueFlow: IssueFlow, MembershipReverseFlow: ReverseFlow },
    },
  })
}
const mixed = [claim(31, 100000, unreconciled), claim(32, 80000, ambiguous), claim(33, 120050, partial), claim(34, 70000, reversed, { reversal_claim_id: 99 })]

beforeEach(() => {
  toast.success.mockClear()
  vi.clearAllMocks()
  api.member.mockResolvedValue(detail([revision(1, '2020-01-01')], mixed))
})

describe('Membership member detail', () => {
  it('names the member from the contact the server returns, so the page works without the list', async () => {
    const named = detail([revision(1, '2020-01-01')], [])
    api.member.mockResolvedValue({ ...named, member: { ...named.member, company_name: '', first_name: 'Syntetická', last_name: 'Osoba' } })
    const w = mounted({ label: undefined }); await flushPromises()
    // Hlavička jako detail kontaktu: jméno v nadpisu, členské číslo pod ním.
    expect(w.get('[data-focus="member-heading"]').text()).toBe('Syntetická Osoba')
    expect(w.get('[data-focus="member-heading"]').element.tagName).toBe('H1')
    expect(w.get('[data-field="member-identity"]').text()).toContain('M-1')
    expect(w.get('[data-field="status-badge"]').text()).toBe(cs.nonprofitMembership.status_active)
    w.unmount()
    // Bez jména kontaktu i bez popisku ze seznamu: náhradní označení podle kontaktu.
    api.member.mockResolvedValue(detail([revision(1, '2020-01-01')], []))
    const fallback = mounted({ label: undefined }); await flushPromises()
    expect(fallback.get('[data-focus="member-heading"]').text()).toBe(cs.nonprofitMembership.clientFallback.replace('{id}', '3'))
    fallback.unmount()
  })

  it('defers an external refresh while a single-charge confirmation is locked', async () => {
    const w=mounted({refreshVersion:0});await flushPromises()
    await w.get('[data-action="new-charge"]').trigger('click');await flushPromises()
    w.findComponent(IssueFlow).vm.$emit('lock',true);await flushPromises()
    await w.setProps({refreshVersion:1});await flushPromises()
    expect(api.member).toHaveBeenCalledTimes(1)
    expect(w.findComponent(IssueFlow).exists()).toBe(true)
    w.findComponent(IssueFlow).vm.$emit('lock',false);await flushPromises()
    expect(api.member).toHaveBeenCalledTimes(2)
    w.unmount()
  })
  it('refreshes externally changed claims without closing the detail', async () => {
    const w=mounted({refreshVersion:0});await flushPromises()
    expect(api.member).toHaveBeenCalledTimes(1)
    await w.setProps({refreshVersion:1});await flushPromises()
    expect(api.member).toHaveBeenCalledTimes(2)
    w.unmount()
  })
  it.each(['cs', 'en'])('renders translated %s texts', async locale => {
    const w = mounted({}, locale)
    await flushPromises()
    expect(w.text()).toContain((locale === 'cs' ? cs : en).nonprofitMembership.claims)
    expect(w.text()).not.toContain('nonprofitMembership.')
    w.unmount()
  })

  it('does not let a future revision replace today\'s status and marks it as not yet valid', async () => {
    api.member.mockResolvedValue(detail([revision(1, '2020-01-01', 'active'), revision(2, '2999-01-01', 'ended')], []))
    const w = mounted()
    await flushPromises()
    expect(w.get('[data-field="status-today"]').text()).toContain(cs.nonprofitMembership.status_active)
    expect(w.get('[data-section="member-status"]').text()).toContain(formatDate(appIsoDate()))
    expect(w.get('[data-field="status-today"]').text()).not.toContain(cs.nonprofitMembership.status_ended)
    expect(w.get('[data-field="status-upcoming"]').text()).toContain(formatDate('2999-01-01'))
    expect(w.get('[data-field="status-upcoming"]').text()).toContain(cs.nonprofitMembership.status_ended)
    const rows = w.findAll('[data-section="history-row"]')
    expect(rows).toHaveLength(2)
    expect(rows[0]!.text()).toContain(cs.nonprofitMembership.validToday)
    expect(rows[1]!.text()).toContain(cs.nonprofitMembership.notYetValid)
    expect(rows[1]!.text()).toContain(formatDate('2999-01-01'))
    w.unmount()
  })

  it('says that no revision is in effect yet when all revisions start in the future', async () => {
    api.member.mockResolvedValue(detail([revision(1, '2999-01-01')], []))
    const w = mounted()
    await flushPromises()
    expect(w.get('[data-field="status-today"]').classes()).toContain('text-warning-700')
    expect(w.get('[data-field="status-today"]').text()).not.toContain(cs.nonprofitMembership.status_active)
    w.unmount()
  })

  it('sums the balance due of unpaired and partial charges when nothing needs review', async () => {
    api.member.mockResolvedValue(detail([revision(1, '2020-01-01')], mixed.filter(c => c.settlement.status !== 'ambiguous')))
    const w = mounted()
    await flushPromises()
    expect(w.get('[data-field="sum-open"]').text()).toBe(formatMoneyMinor(130000))
    expect(w.get('[data-field="sum-needs-review"]').text()).toBe('0')
    w.unmount()
  })

  it('shows only ambiguous payments as needing review and unmatched charges as unpaid and never mixes the issued total with a debt', async () => {
    const w = mounted()
    await flushPromises()
    const rows = w.findAll('[data-section="claim-row"]')
    expect(rows).toHaveLength(4)
    expect(rows[0]!.get('[data-field="settlement-status"]').text()).toBe(cs.nonprofitMembership.settlement_unreconciled)
    expect(rows[0]!.get('[data-field="settlement-amounts"]').text()).toContain(formatMoneyMinor(100000))
    expect(rows[0]!.find('[data-field="settlement-unknown"]').exists()).toBe(false)
    expect(rows[1]!.get('[data-field="settlement-status"]').text()).toBe(cs.nonprofitMembership.settlement_ambiguous)
    expect(rows[1]!.find('[data-field="settlement-amounts"]').exists()).toBe(false)
    expect(rows[2]!.get('[data-field="settlement-amounts"]').text()).toContain(formatMoneyMinor(50000))
    expect(rows[2]!.get('[data-field="settlement-amounts"]').text()).toContain(formatMoneyMinor(30000))
    expect(rows[3]!.get('[data-field="settlement-status"]').text()).toBe(cs.nonprofitMembership.settlement_reversed)
    expect(w.get('[data-field="sum-issued"]').text()).toBe(formatMoneyMinor(100000 + 80000 + 120050))
    // Stejně jako řádek seznamu: s předpisem k prověření je zůstatek neurčený, ne součet známých částí.
    expect(w.get('[data-field="sum-open"]').text()).toBe(formatMoneyMinor(null))
    expect(w.get('[data-field="sum-needs-review"]').text()).toBe('1')
    expect(w.get('[data-section="unproven-note"]').text()).toContain(cs.nonprofitMembership.unprovenNote)
    expect(w.get('[data-section="claims-summary"]').text()).not.toMatch(/neuhrazen|dluh:/i)
    w.unmount()
  })

  it('pages claims by cursor and appends them', async () => {
    api.member.mockResolvedValueOnce(detail([revision(1, '2020-01-01')], [claim(31, 100000, unreconciled)], 31))
    api.member.mockResolvedValueOnce(detail([revision(1, '2020-01-01')], [claim(32, 80000, ambiguous)], null))
    const w = mounted()
    await flushPromises()
    expect(w.find('[data-section="partial-note"]').exists()).toBe(true)
    expect(api.member.mock.calls[0]).toEqual([5, 9, 0, 50])
    await w.get('[data-action="more-claims"]').trigger('click')
    await flushPromises()
    expect(api.member.mock.calls[1]).toEqual([5, 9, 31, 50])
    expect(w.findAll('[data-section="claim-row"]')).toHaveLength(2)
    expect(w.find('[data-action="more-claims"]').exists()).toBe(false)
    expect(w.find('[data-section="partial-note"]').exists()).toBe(false)
    w.unmount()
  })

  it('hides every mutation without write rights', async () => {
    const w = mounted({ canManage: false })
    await flushPromises()
    expect(w.find('[data-action="new-charge"]').exists()).toBe(false)
    expect(w.find('[data-action="reverse-claim"]').exists()).toBe(false)
    expect(w.find('[data-stub="revision"]').exists()).toBe(false)
    expect(w.find('[data-stub="issue"]').exists()).toBe(false)
    expect(w.find('[data-stub="reverse"]').exists()).toBe(false)
    expect(w.findAll('[data-section="claim-row"]')).toHaveLength(4)
    w.unmount()
  })

  it('shows an erased member read-only with a notice even with write rights', async () => {
    // Bez platné revize by se formulář revize jinak zobrazil hned; u vymazaného člena se nezobrazí.
    api.member.mockResolvedValue({ ...detail([], mixed), erased: true })
    const w = mounted({ canManage: true })
    await flushPromises()
    expect(w.get('[data-section="detail-erased"]').text()).toBe(cs.nonprofitMembership.erasure.detailErased)
    for (const action of ['new-charge', 'reverse-claim']) expect(w.find(`[data-action="${action}"]`).exists()).toBe(false)
    expect(w.find('[data-stub="revision"]').exists()).toBe(false)
    expect(w.findAll('[data-section="claim-row"]')).toHaveLength(4)
    w.unmount()
  })

  it('reverses the chosen existing claim and offers no reversal for a reversed one', async () => {
    const w = mounted()
    await flushPromises()
    expect(w.find('[data-claim="34"] [data-action="reverse-claim"]').exists()).toBe(false)
    await w.get('[data-claim="31"] [data-action="reverse-claim"]').trigger('click')
    const flow = w.findComponent(ReverseFlow)
    expect(flow.exists()).toBe(true)
    expect(flow.props('claim')).toMatchObject({ claim_id: 31, case_id: 71 })
    expect(flow.props('member')).toEqual({ id: 9, member_number: 'M-1', label: 'Synthetic member' })
    w.unmount()
  })

  it('disables reversal of a claim matched in the ledger and explains why, like other receivables', async () => {
    const w = mounted()
    await flushPromises()
    for (const id of ['32', '33']) {
      const button = w.get(`[data-claim="${id}"] [data-action="reverse-claim"]`)
      expect(button.attributes('disabled')).toBeDefined()
      expect(button.attributes('title')).toBe('Předpis je spárovaný v saldokontu. Nejprve zrušte jeho párování.')
      await button.trigger('click')
    }
    expect(w.findComponent(ReverseFlow).exists()).toBe(false)
    expect(w.get('[data-claim="31"] [data-action="reverse-claim"]').attributes('disabled')).toBeUndefined()
    w.unmount()
  })

  it('locks the other actions while a flow reports an uncertain or pending write', async () => {
    const w = mounted()
    await flushPromises()
    await w.get('[data-action="new-charge"]').trigger('click')
    const issue = w.findComponent(IssueFlow)
    expect(issue.props('history')).toHaveLength(1)
    expect(issue.props('periods')).toHaveLength(1)
    issue.vm.$emit('lock', true)
    await flushPromises()
    expect(w.get('[data-claim="31"] [data-action="reverse-claim"]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-action="new-charge"]').attributes('disabled')).toBeDefined()
    issue.vm.$emit('lock', false)
    await flushPromises()
    expect(w.get('[data-claim="31"] [data-action="reverse-claim"]').attributes('disabled')).toBeUndefined()
    w.unmount()
  })

  it('reloads and tells the parent after a finished operation', async () => {
    const w = mounted()
    await flushPromises()
    await w.get('[data-action="new-charge"]').trigger('click')
    w.findComponent(IssueFlow).vm.$emit('done')
    await flushPromises()
    expect(api.member).toHaveBeenCalledTimes(2)
    expect(w.emitted('changed')).toHaveLength(1)
    expect(w.find('[data-stub="issue"]').exists()).toBe(false)
    expect(toast.success).toHaveBeenCalledWith(cs.nonprofitMembership.issueDone)
    w.unmount()
  })

  it('refreshes a single claim settlement from the claim endpoint', async () => {
    api.claim.mockResolvedValue(claim(31, 100000, { status: 'settled', paid_cents: 100000, open_cents: 0, pairing_id: 8, evidence: 'journal_line_pairing_bank_or_cash' }))
    const w = mounted()
    await flushPromises()
    await w.get('[data-claim="31"] [data-action="refresh-claim"]').trigger('click')
    await flushPromises()
    expect(api.claim).toHaveBeenCalledWith(5, 31)
    expect(w.get('[data-claim="31"] [data-field="settlement-status"]').text()).toBe(cs.nonprofitMembership.settlement_settled)
    w.unmount()
  })

  it('discards a detail response that arrives after the supplier changed', async () => {
    let resolve!: (value: MemberDetail) => void
    api.member.mockImplementationOnce(() => new Promise<MemberDetail>(r => { resolve = r }))
    const w = mounted()
    await w.setProps({ supplier: 6 })
    resolve(detail([revision(1, '2020-01-01')], mixed))
    await flushPromises()
    expect(w.findAll('[data-section="claim-row"]')).toHaveLength(0)
    expect(w.find('[data-section="member-status"]').exists()).toBe(false)
    w.unmount()
  })

  it('shows the load error without any claims', async () => {
    api.member.mockRejectedValue({ response: { status: 404, data: { error: { code: 'nonprofit_membership_member_not_found', message: 'Synthetic missing member' } } } })
    const w = mounted()
    await flushPromises()
    expect(w.get('[data-section="detail-error"]').text()).toContain(cs.nonprofitMembership.serverErrors.nonprofit_membership_member_not_found)
    expect(w.findAll('[data-section="claim-row"]')).toHaveLength(0)
    w.unmount()
  })

  it('formats claim dates and amounts like the rest of the app and separates the open amount', async () => {
    const w = mounted()
    await flushPromises()
    const row = w.findAll('[data-section="claim-row"]')[2]!
    expect(row.get('[data-field="claim-period"]').text()).toBe(formatDateRange('2026-01-01', '2026-12-31'))
    expect(row.get('[data-field="claim-amounts"]').text()).toContain(formatDate('2026-03-31'))
    expect(row.text()).not.toMatch(/\d{4}-\d{2}-\d{2}/)
    expect(row.get('[data-field="settlement-amounts"]').text()).toContain(`${cs.nonprofitMembership.openAmount}: ${formatMoneyMinor(30000)}`)
    expect(row.get('[data-field="settlement-status"]').classes()).toContain('rounded-full')
    w.unmount()
  })

  it('shows a loading state and no orphan separator in the heading before the member arrives', async () => {
    api.member.mockReturnValue(new Promise(() => {}))
    const w = mounted()
    await flushPromises()
    expect(w.find('[data-section="detail-loading"]').exists()).toBe(true)
    expect(w.get('[data-focus="member-heading"]').text()).toBe('Synthetic member')
    w.unmount()
  })

  it('formats amounts with the app currency suffix in English too', async () => {
    const previous = i18n.global.locale.value
    i18n.global.locale.value = 'en'
    try {
      const w = mounted({}, 'en')
      await flushPromises()
      const issued = w.get('[data-field="sum-issued"]').text()
      expect(issued).toBe('3,000.50 Kč')
      expect(w.get('[data-section="claims"]').text()).not.toMatch(/CZK\s*\d/)
      w.unmount()
    } finally {
      i18n.global.locale.value = previous
    }
  })

  it('keeps the revision form behind the change status action once the member has a history', async () => {
    const w = mounted()
    await flushPromises()
    expect(w.find('[data-stub="revision"]').exists()).toBe(false)
    await w.get('[data-action="change-status"]').trigger('click')
    expect(w.find('[data-stub="revision"]').exists()).toBe(true)
    expect(w.find('[data-action="change-status"]').exists()).toBe(false)
    w.findComponent(RevisionForm).vm.$emit('close')
    await flushPromises()
    expect(w.find('[data-stub="revision"]').exists()).toBe(false)
    w.unmount()
  })

  it('offers the first revision as the main action instead of a full-width form', async () => {
    api.member.mockResolvedValue(detail([], []))
    const w = mounted()
    await flushPromises()
    // Formulář nezabírá stránku; hlavní akcí je zápis první revize, předpis je zašedlý s důvodem.
    expect(w.find('[data-stub="revision"]').exists()).toBe(false)
    const first = w.get('[data-action="change-status"]')
    expect(first.text()).toBe(cs.nonprofitMembership.firstRevision)
    expect(first.attributes('data-tier')).toBe('primary')
    expect(w.get('[data-action="new-charge"]').attributes('data-tier')).toBe('secondary')
    expect(w.get('[data-action="new-charge"]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-field="first-revision-hint"]').text()).toBe(cs.nonprofitMembership.firstRevisionHint)
    await first.trigger('click')
    expect(w.get('[data-stub="modal"]').attributes('data-title')).toContain(cs.nonprofitMembership.revisionTitle)
    expect(w.find('[data-stub="revision"]').exists()).toBe(true)
    w.unmount()
  })

  it('names the contact without its internal id', async () => {
    const w = mounted()
    await flushPromises()
    expect(w.get('[data-section="member-status"]').text()).toContain(cs.nonprofitMembership.clientRef.replace('{client}', 'Synthetic member'))
    expect(w.get('[data-section="member-status"]').text()).not.toContain('č. 3')
    w.unmount()
  })

  it('tells the user the revision was recorded although the form folds away', async () => {
    const w = mounted()
    await flushPromises()
    await w.get('[data-action="change-status"]').trigger('click')
    w.findComponent(RevisionForm).vm.$emit('done')
    await flushPromises()
    expect(w.find('[data-stub="revision"]').exists()).toBe(false)
    expect(toast.success).toHaveBeenCalledWith(cs.nonprofitMembership.revisionDone)
    expect(w.emitted('changed')).toHaveLength(1)
    w.unmount()
  })

  it('keeps the revision form open while its write is pending or uncertain', async () => {
    const w = mounted()
    await flushPromises()
    await w.get('[data-action="change-status"]').trigger('click')
    w.findComponent(RevisionForm).vm.$emit('lock', true)
    w.findComponent(RevisionForm).vm.$emit('close')
    await flushPromises()
    expect(w.find('[data-stub="revision"]').exists()).toBe(true)
    w.unmount()
  })

  it('offers only the corrections the server allows and opens one at a time', async () => {
    const corrections = { can_edit_identity: true, edit_identity_block: null, can_delete: false, delete_block: 'nonprofit_membership_member_has_revisions',
      voidable_revision_id: 1, void_block: null, head_revision_no: 1 }
    api.member.mockResolvedValue({ ...detail([revision(1, '2020-01-01')], []), corrections })
    const w = mountedWithCorrection(); await flushPromises()
    // Opravy mají stálé místo v „…“ bez ohledu na to, zda jsou právě povolené.
    expect(w.get('[data-action="fix-identity"]').attributes('data-tier')).toBe('overflow')
    expect(w.find('[data-action="void-revision"]').exists()).toBe(true)
    expect(w.get('[data-action="delete-member"]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-action="delete-member"]').attributes('data-reason')).toBe(cs.nonprofitMembership.serverErrors.nonprofit_membership_member_has_revisions)
    await w.get('[data-action="void-revision"]').trigger('click'); await flushPromises()
    // Oprava se otevře v okně s nadpisem režimu a člena.
    expect(w.get('[data-stub="modal"]').attributes('data-title')).toBe(`${cs.nonprofitMembership.correction.title_void} · M-1 · Synthetic member`)
    const flow = w.findComponent(CorrectionFlow)
    expect(flow.props('mode')).toBe('void')
    expect(flow.props('revision')).toMatchObject({ id: 1 })
    expect(w.find('[data-action="fix-identity"]').exists()).toBe(false)
    w.unmount()
  })

  it('nezavře tiše rozepsaný formulář revize ani předpisu: opravy jsou zašedlé s důvodem', async () => {
    const corrections = { can_edit_identity: true, edit_identity_block: null, can_delete: true, delete_block: null,
      voidable_revision_id: 1, void_block: null, head_revision_no: 1 }
    api.member.mockResolvedValue({ ...detail([revision(1, '2020-01-01')], []), corrections })
    const w = mountedWithCorrection(); await flushPromises()
    for (const opener of ['change-status', 'new-charge']) {
      await w.get(`[data-action="${opener}"]`).trigger('click'); await flushPromises()
      for (const key of ['fix-identity', 'void-revision', 'delete-member']) {
        expect(w.get(`[data-action="${key}"]`).attributes('disabled'), `${opener} → ${key}`).toBeDefined()
        expect(w.get(`[data-action="${key}"]`).attributes('data-reason')).toBe(cs.nonprofitMembership.correction.closeFormFirst)
      }
      await w.get('[data-action="fix-identity"]').trigger('click'); await flushPromises()
      expect(w.findComponent(CorrectionFlow).exists()).toBe(false)
      if (opener === 'change-status') { w.findComponent(RevisionForm).vm.$emit('close'); await flushPromises() }
    }
    w.unmount()
  })

  it('nezavře tiše rozepsanou první revizi samootevřenou u člena bez platné revize', async () => {
    const corrections = { can_edit_identity: true, edit_identity_block: null, can_delete: true, delete_block: null,
      voidable_revision_id: null, void_block: null, head_revision_no: 0 }
    api.member.mockResolvedValue({ ...detail([], []), corrections })
    const w = mountedWithCorrection(); await flushPromises()
    expect(w.get('[data-action="fix-identity"]').attributes('disabled'), 'prázdný formulář opravy neblokuje').toBeUndefined()
    await w.get('[data-action="change-status"]').trigger('click'); await flushPromises()
    w.findComponent(RevisionForm).vm.$emit('dirty', true); await flushPromises()
    for (const key of ['fix-identity', 'delete-member']) {
      expect(w.get(`[data-action="${key}"]`).attributes('disabled'), key).toBeDefined()
      expect(w.get(`[data-action="${key}"]`).attributes('data-reason')).toBe(cs.nonprofitMembership.correction.closeFormFirst)
    }
    await w.get('[data-action="fix-identity"]').trigger('click'); await flushPromises()
    expect(w.findComponent(CorrectionFlow).exists()).toBe(false)
    expect(w.find('[data-stub="revision"]').exists()).toBe(true)
    w.unmount()
  })

  it('rozepsanou opravu nezavře „Změnit stav“', async () => {
    const corrections = { can_edit_identity: true, edit_identity_block: null, can_delete: true, delete_block: null,
      voidable_revision_id: 1, void_block: null, head_revision_no: 1 }
    api.member.mockResolvedValue({ ...detail([revision(1, '2020-01-01')], []), corrections })
    const w = mountedWithCorrection(); await flushPromises()
    await w.get('[data-action="void-revision"]').trigger('click'); await flushPromises()
    expect(w.findComponent(CorrectionFlow).exists()).toBe(true)
    expect(w.get('[data-action="change-status"]').attributes('disabled')).toBeDefined()
    expect(w.get('[data-action="change-status"]').attributes('data-reason')).toBe(cs.nonprofitMembership.correction.closeCorrectionFirst)
    await w.get('[data-action="change-status"]').trigger('click'); await flushPromises()
    expect(w.findComponent(CorrectionFlow).exists()).toBe(true)
    w.unmount()
  })

  it('explains blocked corrections after a charge and hides them without the write permission', async () => {
    api.member.mockResolvedValue({ ...detail([revision(1, '2020-01-01')], []), corrections: { can_edit_identity: false, edit_identity_block: 'nonprofit_membership_member_has_charges',
      can_delete: false, delete_block: 'nonprofit_membership_member_has_charges', voidable_revision_id: null, void_block: 'nonprofit_membership_revision_has_charges', head_revision_no: 1 } })
    const w = mountedWithCorrection(); await flushPromises()
    expect(w.get('[data-action="fix-identity"]').attributes('data-reason')).toBe(cs.nonprofitMembership.serverErrors.nonprofit_membership_member_has_charges)
    expect(w.get('[data-action="fix-identity"]').attributes('data-tier')).toBe('overflow')
    expect(w.get('[data-action="void-revision"]').attributes('data-reason')).toBe(cs.nonprofitMembership.serverErrors.nonprofit_membership_revision_has_charges)
    expect(w.get('[data-action="delete-member"]').attributes('data-reason')).toBe(cs.nonprofitMembership.serverErrors.nonprofit_membership_member_has_charges)
    for (const key of ['fix-identity', 'void-revision', 'delete-member']) expect(w.get(`[data-action="${key}"]`).attributes('disabled')).toBeDefined()
    w.unmount()
    api.member.mockResolvedValue({ ...detail([revision(1, '2020-01-01')], []), corrections: { can_edit_identity: true, edit_identity_block: null, can_delete: true, delete_block: null, voidable_revision_id: 1, void_block: null, head_revision_no: 1 } })
    const readOnly = mountedWithCorrection({ canManage: false }); await flushPromises()
    for (const key of ['fix-identity', 'void-revision', 'delete-member']) expect(readOnly.find(`[data-action="${key}"]`).exists()).toBe(false)
    readOnly.unmount()
  })

  it('shows a voided revision struck through with the voiding reason and keeps today status from the valid revision', async () => {
    const voiding = { ...revision(3, '2021-01-01', 'ended'), voids_revision_id: 2, request: { reason: 'Synthetic wrong date' } }
    api.member.mockResolvedValue(detail([revision(1, '2020-01-01'), revision(2, '2021-01-01', 'ended'), voiding], []))
    const w = mountedWithCorrection(); await flushPromises()
    expect(w.get('[data-section="history-row"][data-voided="true"]').text()).toContain('#2')
    expect(w.get('[data-section="history-void-row"]').text()).toContain('Synthetic wrong date')
    expect(w.get('[data-field="status-today"]').text()).toContain(cs.nonprofitMembership.status_active)
    w.unmount()
  })

  it('emits deleted after a confirmed deletion without reloading the removed member', async () => {
    api.member.mockResolvedValue({ ...detail([], []), corrections: { can_edit_identity: true, edit_identity_block: null, can_delete: true, delete_block: null, voidable_revision_id: null, void_block: null, head_revision_no: 0 } })
    const w = mountedWithCorrection(); await flushPromises()
    await w.get('[data-action="delete-member"]').trigger('click')
    w.findComponent(CorrectionFlow).vm.$emit('done', 'delete', '')
    await flushPromises()
    expect(w.emitted('deleted')).toHaveLength(1)
    expect(api.member).toHaveBeenCalledTimes(1)
    w.unmount()
  })
})

describe('Membership member detail after a correction', () => {
  const allowed = { can_edit_identity: true, edit_identity_block: null, can_delete: true, delete_block: null, voidable_revision_id: 1, void_block: null, head_revision_no: 1 }

  it('releases the correction lock and focuses the heading when the flow finishes while locked', async () => {
    api.member.mockResolvedValue({ ...detail([revision(1, '2020-01-01')], []), corrections: allowed })
    const w = mountedWithCorrection(); await flushPromises()
    await w.get('[data-action="void-revision"]').trigger('click')
    const flow = w.findComponent(CorrectionFlow)
    flow.vm.$emit('lock', true)
    flow.vm.$emit('done', 'void', '')
    await flushPromises()
    expect(w.get('[data-action="change-status"]').attributes('disabled')).toBeUndefined()
    expect(w.get('[data-action="fix-identity"]').attributes('disabled')).toBeUndefined()
    expect(document.activeElement?.getAttribute('data-focus')).toBe('member-heading')
    w.unmount()
  })

  it('reports the deletion before the list refresh so the deleted member leaves the selection first', async () => {
    api.member.mockResolvedValue({ ...detail([], []), corrections: allowed })
    const w = mountedWithCorrection(); await flushPromises()
    await w.get('[data-action="delete-member"]').trigger('click')
    w.findComponent(CorrectionFlow).vm.$emit('done', 'delete', '')
    await flushPromises()
    const order = Object.entries(w.emitted()).filter(([name]) => name === 'deleted' || name === 'changed')
    expect(order.map(([name]) => name)).toEqual(['deleted', 'changed'])
    w.unmount()
  })

  it('odloží obnovu z jiné záložky, dokud je rozepsaná první revize, a načte po uvolnění', async () => {
    api.member.mockResolvedValue({ ...detail([], []), corrections: allowed })
    const w = mountedWithCorrection({ refreshVersion: 0 }); await flushPromises()
    await w.get('[data-action="change-status"]').trigger('click'); await flushPromises()
    w.findComponent(RevisionForm).vm.$emit('dirty', true); await flushPromises()
    await w.setProps({ refreshVersion: 1 }); await flushPromises()
    expect(api.member).toHaveBeenCalledTimes(1)
    w.findComponent(RevisionForm).vm.$emit('dirty', false); await flushPromises()
    expect(api.member).toHaveBeenCalledTimes(2)
    w.unmount()
  })

  it('po odmítnutí zastaralé opravy ji zavře, načte detail i seznam a vyzve k novému otevření', async () => {
    api.member.mockResolvedValue({ ...detail([revision(1, '2020-01-01')], []), corrections: allowed })
    const w = mountedWithCorrection(); await flushPromises()
    await w.get('[data-action="fix-identity"]').trigger('click'); await flushPromises()
    w.findComponent(CorrectionFlow).vm.$emit('lock', true)
    w.findComponent(CorrectionFlow).vm.$emit('stale'); await flushPromises()
    expect(api.member).toHaveBeenCalledTimes(2)
    expect(w.findComponent(CorrectionFlow).exists()).toBe(false)
    expect(w.get('[data-section="detail-stale"]').text()).toBe(cs.nonprofitMembership.correction.staleClosed)
    expect(w.get('[data-section="detail-stale"]').classes()).toContain('text-warning-800')
    expect(w.find('[data-section="detail-notice"]').exists()).toBe(false)
    expect(w.emitted('changed')).toHaveLength(1)
    expect(w.get('[data-action="fix-identity"]').attributes('disabled')).toBeUndefined()
    await w.get('[data-action="fix-identity"]').trigger('click'); await flushPromises()
    expect(w.find('[data-section="detail-stale"]').exists(), 'nové otevření hlášku smaže').toBe(false)
    w.unmount()
  })

  it('hlášku o zavřené opravě nezapne načtení přeběhnuté novějším, které selhalo, a odložená obnova se neopakuje', async () => {
    let release: (v: unknown) => void = () => {}
    let fail: (e: unknown) => void = () => {}
    api.member.mockResolvedValueOnce({ ...detail([revision(1, '2020-01-01')], []), corrections: allowed })
      .mockReturnValueOnce(new Promise(resolve => { release = resolve }))
      .mockReturnValueOnce(new Promise((_resolve, reject) => { fail = reject }))
    const w = mountedWithCorrection({ refreshVersion: 0 }); await flushPromises()
    await w.get('[data-action="fix-identity"]').trigger('click'); await flushPromises()
    w.findComponent(CorrectionFlow).vm.$emit('stale'); await flushPromises()
    await w.setProps({ refreshVersion: 1 }); await flushPromises()
    // Přerušené načtení doběhne dřív, než novější selže.
    release({ ...detail([revision(1, '2020-01-01')], []), corrections: allowed }); await flushPromises()
    fail({ response: { status: 500, data: { error: { code: 'server_error', message: 'Chyba.' } } } }); await flushPromises()
    expect(w.find('[data-section="detail-error"]').exists()).toBe(true)
    expect(w.find('[data-section="detail-stale"]').exists()).toBe(false)
    expect(api.member).toHaveBeenCalledTimes(3)
    w.unmount()
  })

  it('varování o zavřené opravě je vidět už během načítání a nepřenese se na jiného člena', async () => {
    let release: (v: unknown) => void = () => {}
    const ok = { ...detail([revision(1, '2020-01-01')], []), corrections: allowed }
    api.member.mockResolvedValueOnce(ok).mockReturnValueOnce(new Promise(resolve => { release = resolve })).mockResolvedValue(ok)
    const w = mountedWithCorrection(); await flushPromises()
    await w.get('[data-action="fix-identity"]').trigger('click'); await flushPromises()
    w.findComponent(CorrectionFlow).vm.$emit('stale'); await flushPromises()
    expect(w.find('[data-section="detail-stale"]').exists(), 'během načítání').toBe(true)
    await w.setProps({ memberId: 10 }); await flushPromises()
    release(ok); await flushPromises()
    expect(w.find('[data-section="detail-stale"]').exists(), 'jiný člen').toBe(false)
    w.unmount()
  })

  it('novější úspěšné načtení varování o zavřené opravě ponechá a další hláška detailu ho smaže', async () => {
    let release: (v: unknown) => void = () => {}
    const ok = { ...detail([revision(1, '2020-01-01')], []), corrections: allowed }
    api.member.mockResolvedValueOnce(ok).mockReturnValueOnce(new Promise(resolve => { release = resolve })).mockResolvedValue(ok)
    const w = mountedWithCorrection({ refreshVersion: 0 }); await flushPromises()
    await w.get('[data-action="fix-identity"]').trigger('click'); await flushPromises()
    w.findComponent(CorrectionFlow).vm.$emit('stale'); await flushPromises()
    await w.setProps({ refreshVersion: 1 }); await flushPromises()
    release(ok); await flushPromises()
    expect(w.find('[data-section="detail-stale"]').exists()).toBe(true)
    await w.get('[data-action="change-status"]').trigger('click'); await flushPromises()
    w.findComponent(RevisionForm).vm.$emit('done'); await flushPromises()
    expect(toast.success).toHaveBeenCalledWith(cs.nonprofitMembership.revisionDone)
    expect(w.find('[data-section="detail-stale"]').exists()).toBe(false)
    w.unmount()
  })

  it('zavření zastaralé opravy nespustí odloženou obnovu podruhé a Obnovit varování smaže', async () => {
    api.member.mockResolvedValue({ ...detail([revision(1, '2020-01-01')], []), corrections: allowed })
    const w = mountedWithCorrection({ refreshVersion: 0 }); await flushPromises()
    await w.get('[data-action="fix-identity"]').trigger('click'); await flushPromises()
    w.findComponent(CorrectionFlow).vm.$emit('lock', true); await flushPromises()
    await w.setProps({ refreshVersion: 1 }); await flushPromises()
    expect(api.member).toHaveBeenCalledTimes(1)
    w.findComponent(CorrectionFlow).vm.$emit('stale'); await flushPromises()
    expect(api.member).toHaveBeenCalledTimes(2)
    expect(w.find('[data-section="detail-stale"]').exists()).toBe(true)
    await w.get('[data-action="reload"]').trigger('click'); await flushPromises()
    expect(w.find('[data-section="detail-stale"]').exists()).toBe(false)
    w.unmount()
  })

  it('po zastaralé opravě s nezdařeným načtením hlášku o načtení neukáže', async () => {
    api.member.mockResolvedValueOnce({ ...detail([revision(1, '2020-01-01')], []), corrections: allowed })
      .mockRejectedValueOnce({ response: { status: 500, data: { error: { code: 'server_error', message: 'Chyba.' } } } })
    const w = mountedWithCorrection(); await flushPromises()
    await w.get('[data-action="fix-identity"]').trigger('click'); await flushPromises()
    w.findComponent(CorrectionFlow).vm.$emit('stale'); await flushPromises()
    expect(w.find('[data-section="detail-stale"]').exists()).toBe(false)
    w.unmount()
  })

  it('ruční Obnovit i návrat do záložky počkají na rozepsanou první revizi', async () => {
    api.member.mockResolvedValue({ ...detail([], []), corrections: allowed })
    const shown = ref(true)
    const Host = defineComponent({ setup: () => () => h(KeepAlive, null, [shown.value ? h(Detail, { supplier: 5, canManage: true, memberId: 9, label: 'Synthetic member', periods: [period] }) : h('div')]) })
    const w = mount(Host, { attachTo: document.body, global: { plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })],
      stubs: { ActionBar, Modal, RowActionsMenu, MembershipRevisionForm: RevisionForm, MembershipIssueFlow: IssueFlow, MembershipReverseFlow: ReverseFlow, MembershipCorrectionFlow: CorrectionFlow } } })
    await flushPromises()
    await w.get('[data-action="change-status"]').trigger('click'); await flushPromises()
    w.findComponent(RevisionForm).vm.$emit('dirty', true); await flushPromises()
    expect(w.get('[data-action="reload"]').attributes('disabled')).toBeDefined()
    shown.value = false; await flushPromises()
    shown.value = true; await flushPromises()
    expect(api.member).toHaveBeenCalledTimes(1)
    w.findComponent(RevisionForm).vm.$emit('dirty', false); await flushPromises()
    expect(api.member).toHaveBeenCalledTimes(2)
    w.unmount()
  })

  it('closes like a deletion when the member was deleted in another tab', async () => {
    api.member.mockResolvedValueOnce({ ...detail([revision(1, '2020-01-01')], []), corrections: allowed })
      .mockRejectedValue({ response: { status: 404, data: { error: { code: 'nonprofit_membership_member_not_found' } } } })
    const w = mountedWithCorrection({ refreshVersion: 0 }); await flushPromises()
    expect(w.emitted('deleted')).toBeUndefined()
    await w.setProps({ refreshVersion: 1 }); await flushPromises()
    expect(w.emitted('deleted')).toHaveLength(1)
    expect(w.find('[data-section="detail-error"]').exists()).toBe(false)
    w.unmount()
  })
})

const CorrectionFlow = defineComponent({ name: 'MembershipCorrectionFlow', props: ['supplier', 'canManage', 'mode', 'member', 'label', 'revision', 'headRevisionNo'], emits: ['done', 'close', 'lock', 'stale'], setup: () => () => h('div', { 'data-stub': 'correction' }) })
function mountedWithCorrection(props: Record<string, unknown> = {}) {
  return mount(Detail, {
    attachTo: document.body,
    props: { supplier: 5, canManage: true, memberId: 9, label: 'Synthetic member', periods: [period], ...props },
    global: {
      plugins: [createI18n({ legacy: false, locale: 'cs', messages: { cs, en } })],
      stubs: { ActionBar, Modal, RowActionsMenu, MembershipRevisionForm: RevisionForm, MembershipIssueFlow: IssueFlow, MembershipReverseFlow: ReverseFlow, MembershipCorrectionFlow: CorrectionFlow },
    },
  })
}

describe('Membership member detail – zámky oken, vymazaný člen a načítání', () => {
  it('uvolní zámek formuláře zavřeného po zápisu, aby akce detailu nezůstaly zašedlé', async () => {
    api.member.mockResolvedValue(detail([revision(1, '2020-01-01')], [claim(31, 100000, unreconciled)]))
    const w = mounted(); await flushPromises()
    // Okno se zavře dřív, než formulář stihne ohlásit uvolnění zámku (done přijde před lock(false)).
    await w.get('[data-action="change-status"]').trigger('click')
    w.findComponent(RevisionForm).vm.$emit('lock', true)
    w.findComponent(RevisionForm).vm.$emit('done'); await flushPromises()
    expect(w.find('[data-section="first-revision"]').exists()).toBe(false)
    expect(w.get('[data-action="new-charge"]').attributes('disabled')).toBeUndefined()
    await w.get('[data-action="new-charge"]').trigger('click')
    w.findComponent(IssueFlow).vm.$emit('lock', true)
    w.findComponent(IssueFlow).vm.$emit('done'); await flushPromises()
    expect(w.get('[data-action="new-charge"]').attributes('disabled')).toBeUndefined()
    await w.get('[data-claim="31"] [data-action="reverse-claim"]').trigger('click')
    w.findComponent(ReverseFlow).vm.$emit('lock', true)
    w.findComponent(ReverseFlow).vm.$emit('done'); await flushPromises()
    expect(w.get('[data-action="new-charge"]').attributes('disabled')).toBeUndefined()
    w.unmount()
  })

  it('nechá okno otevřené, dokud ho drží rozběhnutý zápis', async () => {
    api.member.mockResolvedValue(detail([revision(1, '2020-01-01')], []))
    const w = mounted(); await flushPromises()
    await w.get('[data-action="new-charge"]').trigger('click')
    w.findComponent(IssueFlow).vm.$emit('lock', true); await flushPromises()
    w.findComponent(Modal).vm.$emit('close'); await flushPromises()
    expect(w.findComponent(IssueFlow).exists()).toBe(true)
    w.findComponent(IssueFlow).vm.$emit('lock', false); await flushPromises()
    w.findComponent(Modal).vm.$emit('close'); await flushPromises()
    expect(w.findComponent(IssueFlow).exists()).toBe(false)
    w.unmount()
  })

  it('vymazaného člena neoznačí jménem kontaktu ani v nadpisu', async () => {
    const named = detail([revision(1, '2020-01-01', 'ended')], [])
    api.member.mockResolvedValue({ ...named, erased: true, member: { ...named.member, company_name: 'Synthetic leaked name' } })
    const w = mounted(); await flushPromises()
    expect(w.get('[data-focus="member-heading"]').text()).toBe(cs.nonprofitMembership.erasure.erasedMemberLabel.replace('{id}', '9'))
    expect(w.text()).not.toContain('Synthetic leaked name')
    expect(w.find('[data-section="detail-erased"]').exists()).toBe(true)
    w.unmount()
  })

  it('nemá prázdný nadpis, dokud se člen načítá', async () => {
    api.member.mockReturnValue(new Promise(() => {}))
    const w = mounted({ label: undefined }); await flushPromises()
    expect(w.get('[data-focus="member-heading"]').text()).toBe(cs.common.loading)
    w.unmount()
  })
})

describe('Membership member detail – rozepsaný formulář v okně', () => {
  it('se před zavřením zeptá, po zápisu a bez psaní ne', async () => {
    const confirm = vi.spyOn(window, 'confirm')
    api.member.mockResolvedValue(detail([revision(1, '2020-01-01')], [claim(31, 100000, unreconciled)]))
    const w = mounted(); await flushPromises()
    // Bez psaní se okno zavře hned.
    await w.get('[data-action="new-charge"]').trigger('click')
    w.findComponent(Modal).vm.$emit('close'); await flushPromises()
    expect(w.findComponent(IssueFlow).exists()).toBe(false)
    expect(confirm).not.toHaveBeenCalled()
    // Rozepsaný předpis: Zrušit nechá okno, vlastní Zavřít toku jde přes stejný dotaz.
    await w.get('[data-action="new-charge"]').trigger('click')
    await w.findComponent(IssueFlow).trigger('input')
    confirm.mockReturnValueOnce(false)
    w.findComponent(Modal).vm.$emit('close'); await flushPromises()
    expect(confirm).toHaveBeenCalledWith(cs.nonprofitMembership.closeUnsavedConfirm)
    expect(w.findComponent(IssueFlow).exists()).toBe(true)
    confirm.mockReturnValueOnce(true)
    w.findComponent(IssueFlow).vm.$emit('close'); await flushPromises()
    expect(w.findComponent(IssueFlow).exists()).toBe(false)
    // Po zápisu se další zavření neptá.
    confirm.mockClear()
    await w.get('[data-claim="31"] [data-action="reverse-claim"]').trigger('click')
    await w.findComponent(ReverseFlow).trigger('input')
    w.findComponent(ReverseFlow).vm.$emit('done'); await flushPromises()
    await w.get('[data-action="new-charge"]').trigger('click')
    w.findComponent(Modal).vm.$emit('close'); await flushPromises()
    expect(confirm).not.toHaveBeenCalled()
    // Revize hlásí rozepsanost sama (změna stavu ve výběru); dřív okno nešlo zavřít vůbec, teď se zeptá.
    await w.get('[data-action="change-status"]').trigger('click')
    w.findComponent(RevisionForm).vm.$emit('dirty', true)
    confirm.mockReturnValueOnce(true)
    w.findComponent(Modal).vm.$emit('close'); await flushPromises()
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(w.findComponent(RevisionForm).exists()).toBe(false)
    w.unmount()
  })
})

describe('Membership member detail – kontakt a upomínka', () => {
  it('ukáže e-mail, telefon a poslední upomínku a nabídne upomínku jen s neuhrazeným předpisem po splatnosti', async () => {
    const withContact = detail([revision(1, '2020-01-01')], [claim(31, 100000, unreconciled, { due_date: '2020-03-31' })])
    withContact.member = { ...withContact.member, main_email: 'syn@example.test', phone: '+420 600 000 000', last_reminder_at: null }
    api.member.mockResolvedValueOnce(withContact)
    const w = mounted()
    await flushPromises()
    expect(w.get('[data-field="member-email"]').text()).toContain('syn@example.test')
    expect(w.get('[data-field="member-phone"]').text()).toBe('+420 600 000 000')
    expect(w.get('[data-field="member-last-reminder"]').text()).toBe(cs.nonprofitMembership.reminders.never)
    expect(w.find('[data-action="send-reminder"]').exists()).toBe(true)
    expect(w.find('[data-action="edit-contact"]').exists()).toBe(true)

    const paid = detail([revision(1, '2020-01-01')], [claim(31, 100000, { status: 'settled', paid_cents: 100000, open_cents: 0, pairing_id: 3, evidence: 'journal_line_pairing_bank_or_cash' }, { due_date: '2020-03-31' })])
    api.member.mockResolvedValueOnce(paid)
    const settled = mounted()
    await flushPromises()
    expect(settled.find('[data-action="send-reminder"]').exists()).toBe(false)
    expect(settled.get('[data-field="member-email"]').text()).toContain(cs.nonprofitMembership.contact.noEmail)
  })
})
