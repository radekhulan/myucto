import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import type { J6Capabilities, J6SourceGroup } from '@/api/nonprofitTaxJ6Types'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import RowActionsMenu from '@/components/ui/RowActionsMenu.vue'
import J6SourceGroups from '../J6SourceGroups.vue'
import { useJ6SourceGroups } from '../useJ6SourceGroups'

const mocks = vi.hoisted(() => ({ sourceGroups: vi.fn(), sourceGroupRows: vi.fn(), patchDecisions: vi.fn(), plan: vi.fn(), toast: vi.fn() }))
vi.mock('@/api/nonprofitTaxPeriodRecords', () => ({ nonprofitTaxPeriodRecordsApi: mocks }))
vi.mock('@/api/nonprofitTaxJ6', () => ({ nonprofitTaxJ6Api: mocks }))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ success: mocks.toast }) }))
vi.mock('../j6Labels', async original => ({ ...(await original<typeof import('../j6Labels')>()), loadActivityKinds: () => Promise.resolve([]) }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string, params?: Record<string, unknown>) => params ? `${key} ${JSON.stringify(params)}` : key, te: (key: string) => key.startsWith('dimensions.system_values.activity.') || /^nonprofitTaxJ6\.groups\.exceptions\.(finding|fund_release)$/.test(key), locale: ref('cs') }) }))
// Panel skupiny má vlastní spec; tady jen jeho události.
vi.mock('../J6GroupDecisionPanel.vue', async () => {
  const { defineComponent: define, h: render } = await import('vue')
  return { default: define({
    name: 'PanelStub',
    props: ['group', 'declaredCohorts', 'editable', 'busy'], emits: ['close', 'written', 'changed', 'failed', 'running', 'declare-activity'],
    setup: props => () => render('div', { 'data-test': 'panel-stub', 'data-group': (props.group as { key: string }).key, 'data-rows': (props.group as { rows: number }).rows,
      'data-cohorts': JSON.stringify(props.declaredCohorts) }),
  }) }
})

function group(extra: Partial<J6SourceGroup> = {}): J6SourceGroup {
  return { key: 'expense|41|main|77|subject', branch: 'expense', account_id: 41, activity: 'main', activity_kind_id: 77, tax_regime: 'subject',
    account_code: '501000', rows: 0, amount_cents: 0, decided: 0, writable: 0, exceptions: [], titles: [], cohorts: [], ...extra }
}
const capabilities = (extra: Partial<J6Capabilities> = {}): J6Capabilities => ({
  can_edit: true, can_preview: true, can_confirm: false, source_complete: true, source_stale: false, pending_proposals: 0, reason_code: null, ...extra })
function render(extra: Record<string, unknown> = {}) {
  const draft = { id: 11, revision_no: 4 }
  return mount(J6SourceGroups, { props: { supplierId: 22, periodId: 7, draft, source: useJ6SourceGroups(() => ({ supplierId: 22, periodId: 7, draft })), capabilities: capabilities(), schema: {},
    editable: true, busy: false, reloadToken: 0, ...extra } as never })
}
const all = (wrapper: ReturnType<typeof render>, name: string) => wrapper.findAll(`[data-test="${name}"]`)

beforeEach(() => {
  vi.resetAllMocks()
  mocks.sourceGroups
    .mockResolvedValueOnce({ revision: 4, groups: [group({ rows: 2, writable: 2, amount_cents: -200 }),
      group({ key: 'expense|42|main|77|subject', account_id: 42, account_code: '502000', rows: 1, exceptions: { finding: 1 } }), group({ key: 'fund_release|64|main|77|subject', branch: 'fund_release', account_id: 64, account_code: '648000', rows: 1, exceptions: { fund_release: 1 } })], declared_cohorts: [], after: 'part-1' })
    .mockResolvedValueOnce({ revision: 4, groups: [group({ rows: 3, decided: 1, writable: 1, amount_cents: -300, exceptions: { finding: 1 } })], declared_cohorts: { 77: ['members'] }, after: null })
})

describe('J6SourceGroups', () => {
  it('loads the summary part by part and adds the parts of a group together', async () => {
    const wrapper = render()
    await flushPromises()
    expect(mocks.sourceGroups.mock.calls.map(call => call[3])).toEqual([null, 'part-1'])
    const rows = all(wrapper, 'group-row')
    expect(rows).toHaveLength(3)
    expect(rows[0]!.text()).toContain('"decided":1,"rows":5')
    // Činnost skupiny se ukazuje popiskem, ne kódem dimenze.
    expect(rows[0]!.text()).toContain('dimensions.system_values.activity.main')
    expect(rows[0]!.find('[data-test="group-exceptions"]').text()).toContain('nonprofitTaxJ6.groups.exceptions.finding (1)')
  })

  it('keeps the suggested title only when every part of the summary was read and has it', async () => {
    const part = (title_suggested: string | null, after: string | null) => ({ revision: 4, declared_cohorts: {}, after,
      groups: [group({ key: 'revenue|60|main|77|subject', branch: 'revenue', rows: 2, writable: 2, title_suggested })] })
    const suggested = async (last: () => void, props = {}) => {
      mocks.sourceGroups.mockReset().mockResolvedValueOnce(part('gift', 'part-1'))
      last()
      const wrapper = render(props)
      await flushPromises()
      await all(wrapper, 'group-decide')[0]!.trigger('click')
      return (wrapper.getComponent({ name: 'PanelStub' }).props('group') as { title_suggested: string | null }).title_suggested
    }
    expect(await suggested(() => mocks.sourceGroups.mockResolvedValueOnce(part('gift', null)))).toBe('gift')
    expect(await suggested(() => mocks.sourceGroups.mockResolvedValueOnce(part(null, null)))).toBeNull()
    expect(await suggested(() => mocks.sourceGroups.mockRejectedValueOnce(new Error('Synthetic')))).toBeNull()
    // Rozhodnutí uložená k období se od načtení souhrnu mohla změnit.
    expect(await suggested(() => mocks.sourceGroups.mockResolvedValueOnce(part('gift', null)), { noSuggestions: true })).toBeNull()
  })

  it('offers a group decision only for groups decided as a whole and with rows to write', async () => {
    const wrapper = render()
    await flushPromises()
    const rows = all(wrapper, 'group-row')
    expect(rows[0]!.find('[data-test="group-decide"]').attributes('disabled')).toBeUndefined()
    // Skupina, jejíž nerozhodnuté řádky jsou jen výjimky, nemá co zapsat.
    expect(rows[1]!.find('[data-test="group-decide"]').attributes('disabled')).toBeDefined()
    // Zúčtování fondu se rozhoduje po řádku: skupina je jen přehled s odkazem na řádky.
    expect(rows[2]!.find('[data-test="group-decide"]').exists()).toBe(false)
    expect(rows[2]!.find('[data-test="group-show-rows"]').exists()).toBe(true)
    await rows[0]!.find('[data-test="group-decide"]').trigger('click')
    const panel = wrapper.find('[data-test="panel-stub"]')
    expect(panel.attributes('data-group')).toBe('expense|41|main|77|subject')
    expect(panel.attributes('data-cohorts')).toBe('["members"]')
  })

  it('explains why group decisions are off and disables them', async () => {
    const wrapper = render({ capabilities: capabilities({ pending_proposals: 3 }) })
    await flushPromises()
    expect(wrapper.find('[data-test="groups-blocked"]').text()).toBe('nonprofitTaxJ6.groups.blocked.proposals')
    expect(all(wrapper, 'group-row')[0]!.find('[data-test="group-decide"]').attributes('disabled')).toBeDefined()
  })

  it('shows the server reason when the group action is refused for another reason', async () => {
    const wrapper = render({ capabilities: capabilities({ actions: { group: { allowed: false, code: 'nonprofit_tax_period_locked', message: 'Syntetický důvod.' } } as never }) })
    await flushPromises()
    expect(wrapper.find('[data-test="groups-blocked"]').text()).toBe('nonprofitTaxJ6.groups.blocked.notAllowed {"reason":"Syntetický důvod."}')
    expect(all(wrapper, 'group-row')[0]!.find('[data-test="group-decide"]').attributes('disabled')).toBeDefined()
  })

  it('offers the fix for the block the workspace can resolve, never without the right to edit', async () => {
    const cases: [Partial<J6Capabilities>, string][] = [
      [{ source_stale: true }, 'sourceStale'], [{ reason_code: 'nonprofit_tax_draft_rules_changed' }, 'rulesChanged'],
      [{ source_complete: false }, 'sourceIncomplete'], [{ pending_proposals: 2 }, 'proposals'],
      [{ source_complete: false, reason_code: 'nonprofit_tax_draft_source_not_captured' }, 'sourceNotCaptured'],
      [{ actions: { group: { allowed: false, code: 'nonprofit_tax_legal_profile_conflict', message: 'Syntetický konflikt.' } } as never }, 'profileConflict'],
    ]
    const resolvable = ['sourceStale', 'rulesChanged', 'sourceNotCaptured', 'profileConflict', 'sourceIncomplete', 'proposals', 'noSchema', 'readOnly']
    for (const [extra, block] of cases) {
      const wrapper = render({ capabilities: capabilities(extra), resolvable })
      await flushPromises()
      const button = wrapper.get('[data-test="groups-blocked-resolve"]')
      expect(button.text()).toBe('nonprofitTaxJ6.groups.blockedAction.' + block)
      await button.trigger('click')
      expect(wrapper.emitted('resolve')).toEqual([[block]])
    }
    const noSchema = render({ schema: null, resolvable })
    await flushPromises()
    expect(noSchema.get('[data-test="groups-blocked-resolve"]').text()).toBe('nonprofitTaxJ6.groups.blockedAction.noSchema')
    const readOnly = render({ editable: false, resolvable })
    await flushPromises()
    expect(readOnly.find('[data-test="groups-blocked"]').exists()).toBe(true)
    expect(readOnly.find('[data-test="groups-blocked-resolve"]').exists()).toBe(false)
    // Cíl nápravy na ploše není (např. bez zjištění v živém podkladu): jen text.
    const hidden = render({ capabilities: capabilities({ source_complete: false }), resolvable: ['proposals'] })
    await flushPromises()
    expect(hidden.find('[data-test="groups-blocked-resolve"]').exists()).toBe(false)
  })

  it('disables the restore fix with the server reason when restore is not possible', async () => {
    const wrapper = render({ capabilities: capabilities({ source_stale: true }), resolvable: ['sourceStale'], restoreDisabled: true, restoreReason: 'Restore is off' })
    await flushPromises()
    expect(wrapper.get('[data-test="groups-blocked-resolve"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-test="groups-blocked-reason"]').text()).toBe('Restore is off')
    // Důvod obnovy nepatří k jiné nápravě.
    const proposals = render({ capabilities: capabilities({ pending_proposals: 1 }), resolvable: ['proposals'], restoreDisabled: true, restoreReason: 'Restore is off' })
    await flushPromises()
    expect(proposals.get('[data-test="groups-blocked-resolve"]').attributes('disabled')).toBeUndefined()
    expect(proposals.find('[data-test="groups-blocked-reason"]').exists()).toBe(false)
  })

  it('saves and applies the records of one group through the workspace panel', async () => {
    mocks.sourceGroups.mockReset()
    mocks.sourceGroups.mockResolvedValue({ revision: 4, groups: [group({ rows: 2, decided: 2 }), group({ key: 'fund_release|91|main||', branch: 'fund_release', account_id: 91, account_code: '911000', activity_kind_id: null, rows: 1 })], declared_cohorts: [], after: null })
    const wrapper = render()
    await flushPromises()
    const actions = all(wrapper, 'group-row').map(row => row.getComponent(RowActionsMenu).props('actions').filter(item => item.show !== false))
    expect(actions.map(items => items.map(item => item.key))).toEqual([['apply', 'save', 'redo'], ['apply']])
    actions[0]![1]!.run!()
    expect(wrapper.emitted('period-records')![0]!.slice(0, 2)).toEqual(['save', 'expense|41|main|77|subject'])
    // Přehled čeká na obnovení: panel plochy by akci odmítl beze slova, skupinu ale jde dál rozhodovat.
    const outdated = render({ outdated: true })
    await flushPromises()
    expect(all(outdated, 'group-row')[0]!.getComponent(RowActionsMenu).props('actions').map(item => [item.key, item.disabled, item.disabledReason])).toEqual([['apply', true, 'nonprofitTaxJ6.stale'], ['save', true, 'nonprofitTaxJ6.stale'], ['redo', false, undefined]])
    const stale = render({ capabilities: capabilities({ source_stale: true }) })
    await flushPromises()
    expect(all(stale, 'group-row')[0]!.getComponent(RowActionsMenu).props('actions').slice(0, 2).map(item => [item.disabled, item.disabledReason])).toEqual(Array(2).fill([true, 'nonprofitTaxJ6.groups.blocked.sourceStale']))
    const readOnly = render({ editable: false })
    await flushPromises()
    expect(readOnly.findComponent(RowActionsMenu).exists()).toBe(false)
  })

  it('deciding a group again deletes its decisions only after a confirmation with the counts', async () => {
    mocks.sourceGroups.mockReset()
    mocks.sourceGroups.mockResolvedValue({ revision: 4, groups: [group({ rows: 3, decided: 3 })], declared_cohorts: [], after: null })
    mocks.sourceGroupRows.mockResolvedValue({ revision: 4, after: null, rows: [{ source_id: 'line:1', decision_hash: 'a', exception: null },
      { source_id: 'line:2', decision_hash: 'b', exception: 'finding' }, { source_id: 'line:3', decision_hash: 'c', exception: null }] })
    // Druhý dotaz je na výjimku, která v konceptu zůstává.
    mocks.plan.mockResolvedValueOnce({ counts: { new: 1, same: 2 }, items: [], next: null, head: 9 }).mockResolvedValueOnce({ counts: { same: 1 }, items: [], next: null, head: 9 })
    mocks.patchDecisions.mockResolvedValue({ draft: { id: 11, revision_no: 5 } })
    const wrapper = render()
    await flushPromises()
    all(wrapper, 'group-row')[0]!.getComponent(RowActionsMenu).props('actions').find(item => item.key === 'redo')!.run!()
    await flushPromises()
    expect(mocks.patchDecisions).not.toHaveBeenCalled()
    const dialog = wrapper.getComponent(ConfirmDialog)
    expect(dialog.props('message')).toContain('"count":2')
    expect(dialog.props('message')).toContain('nonprofitTaxPeriodRecords.redo.unsaved {"count":1}')
    let finish!: (value: unknown) => void
    mocks.patchDecisions.mockReset().mockReturnValue(new Promise(resolve => { finish = resolve }))
    dialog.vm.$emit('confirm')
    await flushPromises()
    // Během mazání dialog zavřít nejde a stav říká, co se děje.
    dialog.vm.$emit('cancel')
    await flushPromises()
    expect(wrapper.findComponent(ConfirmDialog).exists()).toBe(true)
    expect(wrapper.get('[data-test="group-redo-running"]').text()).toBe('nonprofitTaxPeriodRecords.redo.deleting')
    expect(wrapper.emitted('started')).toHaveLength(2)
    finish({ draft: { id: 11, revision_no: 5 } })
    await flushPromises()
    expect(mocks.patchDecisions).toHaveBeenCalledWith(22, 7, 11, { expected_revision: 4, upserts: [], deletes: [{ source_id: 'line:1' }, { source_id: 'line:3' }] })
    expect(wrapper.emitted('changed')).toHaveLength(1)
    expect(wrapper.emitted('running')!.at(-1)).toEqual([false])
    expect(wrapper.find('[data-test="panel-stub"]').exists()).toBe(true)
  })

  it('does not offer a title suggested before the deletion when the group is decided again', async () => {
    mocks.sourceGroups.mockReset().mockResolvedValue({ revision: 4, groups: [group({ branch: 'revenue', rows: 1, decided: 1, title_suggested: 'gift' })], declared_cohorts: [], after: null })
    mocks.sourceGroupRows.mockResolvedValue({ revision: 4, after: null, rows: [{ source_id: 'line:1', decision_hash: 'a', exception: null }] })
    mocks.plan.mockResolvedValue({ counts: { same: 1 }, items: [], next: null, head: 9 })
    mocks.patchDecisions.mockResolvedValue({ draft: { id: 11, revision_no: 5 } })
    const wrapper = render()
    await flushPromises()
    all(wrapper, 'group-row')[0]!.getComponent(RowActionsMenu).props('actions').find(item => item.key === 'redo')!.run!()
    await flushPromises()
    wrapper.getComponent(ConfirmDialog).vm.$emit('confirm')
    await flushPromises()
    expect((wrapper.getComponent({ name: 'PanelStub' }).props('group') as { title_suggested: string | null }).title_suggested).toBeNull()
  })

  it('says how much was deleted and why it stopped when the user leaves', async () => {
    mocks.sourceGroups.mockReset()
    mocks.sourceGroups.mockResolvedValue({ revision: 4, groups: [group({ rows: 1, decided: 1 })], declared_cohorts: [], after: null })
    mocks.sourceGroupRows.mockResolvedValue({ revision: 4, after: null, rows: [{ source_id: 'line:1', decision_hash: 'a', exception: null }] })
    mocks.plan.mockResolvedValue({ counts: { same: 1 }, items: [], next: null, head: 9 })
    const left = vi.fn()
    const wrapper = render({ leaveReport: () => left })
    await flushPromises()
    all(wrapper, 'group-row')[0]!.getComponent(RowActionsMenu).props('actions').find(item => item.key === 'redo')!.run!()
    await flushPromises()
    let fail!: (value: unknown) => void
    mocks.patchDecisions.mockReturnValue(new Promise((_, reject) => { fail = reject }))
    wrapper.getComponent(ConfirmDialog).vm.$emit('confirm')
    wrapper.unmount()
    fail(new Error('Syntetická chyba'))
    await flushPromises()
    expect(left).toHaveBeenCalledWith('nonprofitTaxPeriodRecords.redo.left {"deleted":0,"total":1} Syntetická chyba')
  })

  it('filters groups to undecided ones and opens the rows of a group in the source table', async () => {
    mocks.sourceGroups.mockReset()
    mocks.sourceGroups.mockResolvedValueOnce({ revision: 4, groups: [group({ rows: 2, decided: 2 }), group({ key: 'revenue|60|main|77|subject', branch: 'revenue', account_id: 60, account_code: '602000', rows: 1 })], declared_cohorts: [], after: null })
    const wrapper = render()
    await flushPromises()
    await wrapper.find('[data-test="groups-filter-open"]').setValue(true)
    const rows = all(wrapper, 'group-row')
    expect(rows).toHaveLength(1)
    await rows[0]!.find('[data-test="group-show-rows"]').trigger('click')
    expect(wrapper.emitted('show-rows')).toEqual([[{ group: 'revenue|60|main|77|subject' }]])
  })

  it('shows an exception reason it does not know by its code', async () => {
    mocks.sourceGroups.mockReset().mockResolvedValue({ revision: 4, groups: [group({ rows: 1, exceptions: { brand_new: 1 } as never })], declared_cohorts: [], after: null })
    const wrapper = render()
    await flushPromises()
    expect(all(wrapper, 'group-row')[0]!.find('[data-test="group-exceptions"]').text()).toBe('brand_new (1)')
  })

  it('keeps the cohorts of the open group while the summary reloads and ignores an older summary answer', async () => {
    const wrapper = render()
    await flushPromises()
    await all(wrapper, 'group-row')[0]!.find('[data-test="group-decide"]').trigger('click')
    expect(wrapper.find('[data-test="panel-stub"]').attributes('data-cohorts')).toBe('["members"]')
    let releaseOld: (value: unknown) => void = () => undefined
    mocks.sourceGroups.mockReturnValueOnce(new Promise(resolve => { releaseOld = resolve }))
      .mockResolvedValueOnce({ revision: 6, groups: [group({ rows: 9, writable: 9 })], declared_cohorts: { 77: ['members', 'public'] }, after: null })
    await wrapper.setProps({ reloadToken: 1 } as never)
    await flushPromises()
    // Souhrn se načítá: kohorty panelu zůstanou do dočtení.
    expect(wrapper.find('[data-test="panel-stub"]').attributes('data-cohorts')).toBe('["members"]')
    await wrapper.setProps({ reloadToken: 2 } as never)
    await flushPromises()
    expect(wrapper.find('[data-test="panel-stub"]').attributes('data-rows')).toBe('9')
    expect(wrapper.find('[data-test="panel-stub"]').attributes('data-cohorts')).toBe('["members","public"]')
    // Starší odpověď doběhne až po novější a nic nepřepíše.
    releaseOld({ revision: 5, groups: [group({ rows: 4, writable: 4 })], declared_cohorts: [], after: null })
    await flushPromises()
    expect(wrapper.find('[data-test="panel-stub"]').attributes('data-rows')).toBe('9')
    expect(wrapper.find('[data-test="panel-stub"]').attributes('data-cohorts')).toBe('["members","public"]')
  })

  it('offers a group decision only after the whole summary is read', async () => {
    let release: (value: unknown) => void = () => undefined
    mocks.sourceGroups.mockReset()
      .mockResolvedValueOnce({ revision: 4, groups: [group({ rows: 2, writable: 2 })], declared_cohorts: [], after: 'part-1' })
      .mockReturnValueOnce(new Promise(resolve => { release = resolve }))
    const wrapper = render()
    await flushPromises()
    // První část je vidět, ale počty skupiny jsou jen dílčí.
    expect(all(wrapper, 'group-decide')[0]!.attributes('disabled')).toBeDefined()
    release({ revision: 4, groups: [group({ rows: 3, writable: 3 })], declared_cohorts: [], after: null })
    await flushPromises()
    expect(all(wrapper, 'group-decide')[0]!.attributes('disabled')).toBeUndefined()
  })

  it('reloads the summary when the draft changes, but only after a running group write ends', async () => {
    const wrapper = render()
    await flushPromises()
    await all(wrapper, 'group-row')[0]!.find('[data-test="group-decide"]').trigger('click')
    mocks.sourceGroups.mockResolvedValue({ revision: 5, groups: [group({ rows: 7, decided: 7 })], declared_cohorts: [], after: null })
    const panel = wrapper.findComponent({ name: 'PanelStub' })
    panel.vm.$emit('running', true)
    await wrapper.setProps({ reloadToken: 1 } as never)
    await flushPromises()
    expect(mocks.sourceGroups).toHaveBeenCalledTimes(2)
    expect(wrapper.emitted('running')).toEqual([[true]])

    // Konec běhu: odložené načtení proběhne a otevřený panel dostane skupinu z nového souhrnu.
    panel.vm.$emit('written', { draft: { id: 11, revision_no: 5 } }, false)
    panel.vm.$emit('running', false)
    await flushPromises()
    expect(mocks.sourceGroups).toHaveBeenCalledTimes(3)
    expect(wrapper.emitted('changed')).toEqual([[{ draft: { id: 11, revision_no: 5 } }]])
    expect(wrapper.find('[data-test="panel-stub"]').attributes('data-rows')).toBe('7')
    expect(mocks.toast).not.toHaveBeenCalled()

    panel.vm.$emit('written', { draft: { id: 11, revision_no: 6 } }, true, 0)
    await flushPromises()
    expect(mocks.toast).toHaveBeenCalledWith('nonprofitTaxJ6.groups.writtenAll')
    expect(wrapper.find('[data-test="panel-stub"]').exists()).toBe(false)
    expect(all(wrapper, 'group-row')[0]!.find('[data-test="group-state"]').text()).toBe('nonprofitTaxJ6.groups.states.decided')
  })

  it('releases the postponed summary when it goes away during a group write', async () => {
    const wrapper = render()
    await flushPromises()
    await all(wrapper, 'group-row')[0]!.find('[data-test="group-decide"]').trigger('click')
    wrapper.findComponent({ name: 'PanelStub' }).vm.$emit('running', true)
    await wrapper.setProps({ reloadToken: 1 } as never)
    const before = mocks.sourceGroups.mock.calls.length
    wrapper.unmount()
    expect(mocks.sourceGroups.mock.calls.length).toBe(before + 1)
  })

  it('says how many rows are left for a row-by-row decision after the template is written', async () => {
    const wrapper = render()
    await flushPromises()
    await all(wrapper, 'group-row')[0]!.find('[data-test="group-decide"]').trigger('click')
    wrapper.findComponent({ name: 'PanelStub' }).vm.$emit('written', { draft: { id: 11, revision_no: 5 } }, true, 3)
    await flushPromises()
    expect(mocks.toast).toHaveBeenCalledWith('nonprofitTaxJ6.groups.writtenLeft {"count":3}')
  })

  it('closes the group panel and passes on the request to document the activity type', async () => {
    const wrapper = render()
    await flushPromises()
    await all(wrapper, 'group-row')[0]!.find('[data-test="group-decide"]').trigger('click')
    wrapper.getComponent({ name: 'PanelStub' }).vm.$emit('declare-activity')
    await flushPromises()
    expect(wrapper.find('[data-test="panel-stub"]').exists()).toBe(false)
    expect(wrapper.emitted('declare-activity')).toHaveLength(1)
  })
})
