import { flushPromises, mount } from '@vue/test-utils'
import { ref } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { btnOutlineSmWrap } from '@/components/ui/buttonStyles'
import NonprofitTaxProgress from '../NonprofitTaxProgress.vue'
import type { NonprofitTaxProgressState } from '../nonprofitTaxSteps'
import namespaces from '@/i18n/namespaces.generated.json'

const mocks = vi.hoisted(() => ({ checkFindings: vi.fn(), phone: { value: false } }))
vi.mock('@/api/closing', () => ({ closingApi: { checkFindings: mocks.checkFindings } }))
vi.mock('@/composables/useIsPhone', async () => {
  const phone = (await import('vue')).ref(false)
  mocks.phone = phone
  return { useIsPhone: () => phone }
})
vi.mock('@/api/errors', () => ({ apiErrorMessage: (error: Error) => error.message }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ locale: ref('cs'), t: (key: string, params?: object) => key + (params && Object.keys(params).length ? ' ' + JSON.stringify(params) : ''),
  te: (key: string) => /assessment_stale|assessment_prior_year_stale|legal_profile_unavailable|sources_incomplete|mixed_framework|fund_rules_outdated/.test(key) }) }))

const base: Omit<NonprofitTaxProgressState, 'verification'> = { page: 'assessment', canManage: true, canClassify: true, canReadReports: true, canFinalizeReturn: true, locked: false,
  profile: 'confirmed', profileRevision: 31, returnBlock: null, findings: 0, draft: 'none', groups: { state: 'none' }, preview: false,
  assessment: { revision: 2, status: 'confirmed', conversionRequired: false, sameSources: true, profileConflict: false }, acceptance: null, filing: null }
const filing = { reload: false, checked: false, calculationReady: false, ready: false, finalized: false, acceptanceHelps: true, reduction: '', savings: false, savingsUsed: null, problem: null }
function render(state: Partial<typeof base> = {}) {
  return mount(NonprofitTaxProgress, { props: { periodId: 7, state: { ...base, ...state }, signature: 'a' },
    global: { stubs: { RouterLink: { props: ['to'], template: '<a :data-to="JSON.stringify(to)"><slot /></a>' } } } })
}
const row = (w: ReturnType<typeof render>, key: string) => w.get(`[data-step="${key}"]`)
async function verify(w: ReturnType<typeof render>, value: unknown) {
  mocks.checkFindings.mockResolvedValueOnce({ key: 'nonprofit_tax_assessment', severity: 'error', ok: false, value })
  await w.get('[data-action="verify"]').trigger('click')
  await flushPromises()
}
beforeEach(() => { mocks.checkFindings.mockReset(); mocks.phone.value = false })

describe('NonprofitTaxProgress', () => {
  it('has the texts of the check loaded on the assessment page', () => {
    expect([...namespaces.core, ...namespaces.routes['accounting-nonprofit-tax']]).toEqual(expect.arrayContaining(['checks', 'nonprofitTax', 'nonprofitTaxProgress']))
  })

  it('checks nothing by itself and forgets the result when the state changes', async () => {
    const w = render()
    await flushPromises()
    expect(mocks.checkFindings).not.toHaveBeenCalled()
    await verify(w, { applicable: true, complete: true, findings: [], warnings: [{ code: 'fund_rules_outdated' }] })
    expect(mocks.checkFindings).toHaveBeenCalledWith(7, 'nonprofit_tax_assessment')
    expect(row(w, 'assessment').text()).toContain('nonprofitTaxProgress.notes.assessment.verified')
    expect(row(w, 'assessment').text()).toContain('checks.nonprofit_tax_warning.fund_rules_outdated')
    expect(w.emitted('verified')).toHaveLength(1)
    await w.setProps({ signature: 'b' })
    expect(row(w, 'assessment').text()).toContain('nonprofitTaxProgress.notes.assessment.sourcesSame')
  })

  it('keeps doubting the revision after a finding until a check passes', async () => {
    const w = render()
    const assessment = () => row(w, 'assessment').attributes('data-status')
    await verify(w, { applicable: true, complete: false, findings: [{ code: 'assessment_prior_year_stale' }] })
    // Změna podpisu (obnovený přehled, uložené rozhodnutí) výsledek zruší, pochybnost ne.
    await w.setProps({ signature: 'b' })
    expect(assessment()).not.toBe('done')
    let answer: (value: unknown) => void = () => {}
    mocks.checkFindings.mockReturnValueOnce(new Promise((_, reject) => { answer = reject }))
    await w.get('[data-action="verify"]').trigger('click')
    expect(assessment()).not.toBe('done')
    answer(new Error('offline'))
    await flushPromises()
    expect(assessment()).not.toBe('done')
    await verify(w, { applicable: true, complete: false, findings: [] })
    expect(assessment()).not.toBe('done')
    await verify(w, { applicable: true, complete: true, findings: [] })
    await w.setProps({ signature: 'c' })
    expect(assessment()).toBe('done')
    // Nová revize ani jiné období nález nedědí.
    await verify(w, { applicable: true, complete: false, findings: [{ code: 'assessment_stale' }] })
    await w.setProps({ signature: 'd', state: { ...base, assessment: { ...base.assessment!, revision: 3 } } })
    expect(assessment()).toBe('done')
    await verify(w, { applicable: true, complete: false, findings: [{ code: 'assessment_stale' }] })
    await w.setProps({ periodId: 8, signature: 'e' })
    expect(assessment()).toBe('done')
  })

  it('finishes a running check although the state is replaced meanwhile', async () => {
    const w = render()
    let answer: (value: unknown) => void = () => {}
    mocks.checkFindings.mockReturnValueOnce(new Promise(resolve => { answer = resolve }))
    await w.get('[data-action="verify"]').trigger('click')
    // Dopočtené skupiny nebo akceptace podpis nemění.
    await w.setProps({ state: { ...base, groups: { state: 'loading' } } })
    answer({ key: 'nonprofit_tax_assessment', severity: 'error', ok: true, value: { applicable: true, complete: true, findings: [] } })
    await flushPromises()
    expect(row(w, 'assessment').text()).toContain('nonprofitTaxProgress.notes.assessment.verified')
    await w.setProps({ state: { ...base } })
    expect(row(w, 'assessment').text()).toContain('nonprofitTaxProgress.notes.assessment.verified')
  })

  it('offers a new check after a return when the last one found a problem', async () => {
    const w = render()
    await verify(w, { applicable: true, complete: false, findings: [{ code: 'assessment_stale' }] })
    expect(w.find('[data-action="verify"]').exists()).toBe(false)
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    expect(row(w, 'assessment').attributes('data-status')).not.toBe('done')
    expect(row(w, 'assessment').text()).not.toContain('assessment_stale')
    await verify(w, { applicable: true, complete: true, findings: [] })
    expect(row(w, 'assessment').attributes('data-status')).toBe('done')
    // Výsledek bez nálezu návrat nezahodí.
    document.dispatchEvent(new Event('visibilitychange'))
    await flushPromises()
    expect(row(w, 'assessment').text()).toContain('nonprofitTaxProgress.notes.assessment.verified')
    w.unmount()
  })

  it('shows a finding at its step and an unknown code by itself', async () => {
    const w = render()
    await verify(w, { applicable: true, complete: false, findings: [{ code: 'assessment_stale' }] })
    expect(row(w, 'assessment').text()).toContain('checks.nonprofit_tax_findings.assessment_stale')
    expect(w.emitted('verified')).toBeUndefined()
    await w.setProps({ signature: 'b' })
    await verify(w, { applicable: true, complete: false, findings: [{ code: 'future_code' }, { code: 'future_code' }] })
    expect(row(w, 'dimensions').attributes('data-status')).toBe('todo')
    expect(row(w, 'dimensions').text().match(/future_code/g)).toHaveLength(1)
  })

  it('names the earlier years of a finding and leads to the history', async () => {
    const w = render()
    await verify(w, { applicable: true, complete: false, findings: [{ code: 'assessment_prior_year_stale', prior_years: [
      { period_id: 1, starts_on: '2024-01-01', ends_on: '2024-12-31', entry_ids: [11], source_count: 1 }] }] })
    expect(row(w, 'assessment').text()).toContain('2024 (#11)')
    await w.get('[data-action="history"]').trigger('click')
    expect(w.emitted('go')).toEqual([['history']])
  })

  it('remembers the earlier years after the withdrawal until a preview succeeds', async () => {
    const drafted = { ...base, draft: { issue: null, unchangedSinceRevision: true } } as const
    const w = render(drafted)
    await verify(w, { applicable: true, complete: false, findings: [{ code: 'assessment_prior_year_stale', prior_years: [
      { period_id: 6, starts_on: '2025-01-01', ends_on: '2025-12-31', entry_ids: [], source_count: 0 },
      { period_id: 5, starts_on: '2024-01-01', ends_on: '2024-12-31', entry_ids: [11], source_count: 1 }] }] })
    const withdrawn = { ...drafted, draft: { issue: null, unchangedSinceRevision: false }, assessment: { ...base.assessment!, status: 'withdrawn' as const } }
    await w.setProps({ signature: 'b', state: withdrawn })
    expect(row(w, 'preview').text()).toMatch(/2024 \(#11\); .*2025/)
    expect(JSON.parse(row(w, 'preview').get('[data-action="priorYear"]').attributes('data-to')!)).toEqual({ name: 'accounting-nonprofit-tax', params: { id: '6' }, query: { verify: '1' } })
    expect(w.emitted('previewBlocked')).toEqual([[true]])
    await w.setProps({ signature: 'c', state: { ...withdrawn, preview: true } })
    await w.setProps({ signature: 'd', state: withdrawn })
    expect(row(w, 'preview').find('[data-action="priorYear"]').exists()).toBe(false)
    expect(w.emitted('previewBlocked')).toEqual([[true], [false]])
  })

  it('never reports a mixed, exempt or failed check as current', async () => {
    const w = render()
    await verify(w, { applicable: true, complete: false, findings: [{ code: 'mixed_framework' }] })
    expect(w.get('[data-test="progress-banner"]').text()).toContain('mixed_framework')
    expect(row(w, 'assessment').text()).not.toContain('assessment.verified')
    await verify(w, { applicable: false, complete: true, findings: [] })
    expect(w.get('[data-test="progress-banner"]').text()).toBe('nonprofitTaxProgress.notRequired')
    mocks.checkFindings.mockRejectedValueOnce(new Error('offline'))
    await w.get('[data-action="verify"]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test="progress-error"]').text()).toBe('offline')
    expect(row(w, 'assessment').text()).not.toContain('assessment.verified')
    expect(w.get('[data-action="verify"]').text()).toBe('nonprofitTaxProgress.actions.retry')
  })

  it('treats an unfinished check as a failure and a missing one as not required', async () => {
    const w = render()
    await verify(w, { reason: 'check_failed' })
    expect(w.get('[data-test="progress-error"]').text()).toBe('nonprofitTaxProgress.checkFailed')
    expect(row(w, 'assessment').text()).not.toContain('assessment.verified')
    mocks.checkFindings.mockRejectedValueOnce({ response: { status: 404 } })
    await w.get('[data-action="verify"]').trigger('click')
    await flushPromises()
    expect(w.get('[data-test="progress-banner"]').text()).toBe('nonprofitTaxProgress.notRequired')
  })

  it('tells the DPPO page which profile the server refused', () => {
    const link = (state: Partial<typeof base>) => JSON.parse(row(render(state), 'profile').get('a').attributes('data-to')!).query
    expect(link({ profile: 'unavailable' })).toEqual({ period: '7', step: 'profile', rejected_profile: '31' })
    expect(link({ profile: 'missing', profileRevision: null })).toEqual({ period: '7', step: 'profile' })
  })

  it('passes the refusal on also when only the check has found it', async () => {
    const w = render()
    await verify(w, { applicable: true, complete: false, findings: [{ code: 'legal_profile_unavailable' }] })
    expect(JSON.parse(row(w, 'profile').get('a').attributes('data-to')!).query).toEqual({ period: '7', step: 'profile', rejected_profile: '31' })
  })

  it('ignores a check that ends after the state has changed', async () => {
    let release: (value: unknown) => void = () => undefined
    mocks.checkFindings.mockReturnValueOnce(new Promise(resolve => { release = resolve }))
    const w = render()
    await w.get('[data-action="verify"]').trigger('click')
    await w.setProps({ signature: 'b' })
    release({ value: { applicable: true, complete: true, findings: [] } })
    await flushPromises()
    expect(row(w, 'assessment').text()).not.toContain('assessment.verified')
    expect(w.get('[data-action="verify"]').attributes('disabled')).toBeUndefined()
  })

  it('asks the page for its own steps and links the steps of the DPPO page with the period', async () => {
    const w = render({ findings: 3, assessment: { revision: 0, status: null, conversionRequired: false, sameSources: null, profileConflict: false } })
    expect(row(w, 'dimensions').get('[data-row]').attributes('aria-current')).toBe('step')
    await row(w, 'dimensions').get('[data-action]').trigger('click')
    expect(w.emitted('go')).toEqual([['findings']])
    expect(JSON.parse(row(w, 'return').get('a').attributes('data-to')!)).toEqual({ name: 'accounting-nonprofit-dppo', query: { period: '7', step: 'return' } })
    expect(JSON.parse(row(w, 'acceptance').get('a').attributes('data-to')!).query.step).toBe('acceptance')
    // Akceptovat jde až po ověření připravenosti, odkaz proto vede na něj.
    await w.setProps({ state: { ...w.props('state'), findings: 0, assessment: { revision: 1, status: 'confirmed', conversionRequired: false, sameSources: true, profileConflict: false }, draft: 'none', acceptance: { accepted: false, stale: false, canChange: false } } })
    for (const link of row(w, 'acceptance').findAll('a')) expect(JSON.parse(link.attributes('data-to')!).query.step).toBe('readiness')
    expect(row(w, 'acceptance').find('[data-action=readiness]').exists()).toBe(true)
    await w.setProps({ state: { ...w.props('state'), findings: 3 } })
    await w.setProps({ loading: true })
    expect(row(w, 'dimensions').findAll('button').map(button => button.attributes('disabled'))).toEqual(['', ''])
  })

  it('leads nowhere while the page is working', async () => {
    const w = render({ profile: 'missing', assessment: { revision: 0, status: null, conversionRequired: false, sameSources: null, profileConflict: false } })
    expect(row(w, 'profile').findAll('a')).toHaveLength(2)
    await w.setProps({ loading: true })
    expect(w.findAll('a')).toEqual([])
    expect(row(w, 'profile').get('[data-action]').attributes('disabled')).toBeDefined()
    expect(row(w, 'profile').text()).toContain('nonprofitTaxProgress.steps.profile')
  })

  it('opens the place of a step by its row and keeps the rows without one plain', async () => {
    const w = render({ draft: 'none' })
    const kinds = (keys: string[]) => keys.map(key => row(w, key).find('[data-row]').exists() ? row(w, key).get('[data-row]').element.tagName : null)
    expect(kinds(['profile', 'dimensions', 'draft', 'activities', 'decisions', 'preview', 'assessment', 'acceptance', 'return'])).toEqual(['A', 'BUTTON', null, null, null, null, 'BUTTON', 'A', 'A'])
    await row(w, 'dimensions').get('[data-row]').trigger('click')
    await row(w, 'assessment').get('[data-row]').trigger('click')
    // Klik na řádek jen ukáže místo, nic nespustí.
    expect(w.emitted('open')).toEqual([['sources'], ['history']])
    expect(w.emitted('go')).toBeUndefined()
    expect(mocks.checkFindings).not.toHaveBeenCalled()
    for (const key of ['draft', 'dimensions']) expect(row(w, key).classes().includes('hover:bg-neutral-50'), key).toBe(key === 'dimensions')
  })

  it('has a button only under the step to do and where a check has to be started', () => {
    const buttons = (state: Partial<typeof base>) => render(state).findAll('[data-action]').map(item => item.attributes('data-action'))
    expect(buttons({})).toEqual(['verify'])
    expect(buttons({ findings: 2, assessment: { revision: 0, status: null, conversionRequired: false, sameSources: null, profileConflict: false } })).toEqual(['findings'])
  })

  it('only switches the panels on the DPPO page, where every step opens and none has a button', async () => {
    const w = render({ page: 'dppo', profile: 'missing', assessment: { revision: 0, status: null, conversionRequired: false, sameSources: null, profileConflict: false }, filing })
    expect(w.findAll('[data-action], a')).toHaveLength(0)
    const keys = ['profile', 'assessment', 'readiness', 'reduction', 'acceptance', 'return']
    for (const key of keys) await row(w, key).get('[data-row]').trigger('click')
    expect(w.emitted('select')).toEqual(keys.map(key => [key]))
    expect(w.emitted('open')).toBeUndefined()
  })

  it('marks the open step, not the next one, and the steps with unsaved work', async () => {
    const w = render({ page: 'dppo', profile: 'missing', filing })
    const marked = () => w.findAll('[data-step]').filter(item => item.find('[data-row][aria-current=step]').exists()).map(item => item.attributes('data-step'))
    await w.setProps({ selected: 'reduction', unsaved: ['reduction'] })
    expect(marked()).toEqual(['reduction'])
    expect(row(w, 'reduction').text()).toContain('nonprofitTaxProgress.notes.unsaved')
    expect(row(w, 'profile').text()).not.toContain('nonprofitTaxProgress.notes.unsaved')
  })

  it('says that a prepared return is ready and a finished one done', () => {
    const text = (finalized: boolean) => row(render({ page: 'dppo', acceptance: { accepted: true, stale: false, canChange: true },
      filing: { reload: false, checked: true, calculationReady: true, ready: true, finalized, acceptanceHelps: true, reduction: '', savings: false, savingsUsed: null, problem: null } }), 'return').text()
    expect(text(false)).toContain('nonprofitTaxProgress.status.ready')
    expect(text(false)).not.toContain('nonprofitTaxProgress.status.done')
    expect(text(true)).toContain('nonprofitTaxProgress.status.done')
  })

  it('offers the current step as a button also when it is done on the other page', () => {
    const link = row(render({ profile: 'missing', profileRevision: null }), 'profile').get('a[data-action]')
    expect(link.classes()).toEqual(expect.arrayContaining(btnOutlineSmWrap('primary').split(' ')))
    expect(link.find('svg').exists()).toBe(true)
  })

  it('numbers the steps that are neither done nor optional', () => {
    const marks = (page: 'assessment' | 'dppo') => render({ page, profile: 'missing', filing: page === 'dppo' ? filing : null }).findAll('li span[aria-hidden]').map(item => item.text())
    expect(marks('assessment')).toContain('1')
    expect(marks('dppo').filter(mark => /\d/.test(mark))).toEqual(expect.arrayContaining(['1', '3']))
  })

  it('shows the count of the current step in the collapsed heading', async () => {
    mocks.phone.value = true
    const w = render({ draft: { issue: null, unchangedSinceRevision: false }, groups: { state: 'complete', rows: 267, decided: 120, missingKinds: 0 }, assessment: { revision: 0, status: null, conversionRequired: false, sameSources: null, profileConflict: false } })
    expect(w.get('button').text()).toContain('nonprofitTaxProgress.notes.decided {"decided":120,"rows":267}')
  })

  it('keeps a long finding out of the collapsed title on a phone', async () => {
    mocks.phone.value = true
    const w = render({ page: 'assessment' })
    await w.get('button').trigger('click')
    await verify(w, { applicable: true, complete: false, findings: [{ code: 'x'.repeat(90) }] })
    expect(w.get('button').text()).toContain('nonprofitTaxProgress.status.todo')
    expect(w.get('button').text()).not.toContain('xxx')
    expect(row(w, 'dimensions').text()).toContain('xxx')
  })

  it('is open on a computer and collapsed to the current step on a phone', async () => {
    const w = render()
    expect(w.get('ol').isVisible()).toBe(true)
    mocks.phone.value = true
    await flushPromises()
    const toggle = w.get('button')
    expect(toggle.text()).toBe('nonprofitTaxProgress.stepOf {"step":8,"total":9} nonprofitTaxProgress.steps.acceptance')
    expect((w.get('ol').element.closest('[style]') as HTMLElement).style.display).toBe('none')
    await toggle.trigger('click')
    expect(w.get('ol').element.closest('[style*="none"]')).toBeNull()
    // Vybraný krok se ukáže pod seznamem, ten se proto zase sbalí.
    await w.setProps({ selected: 'return' })
    expect((w.get('ol').element.closest('[style]') as HTMLElement).style.display).toBe('none')
  })
})
