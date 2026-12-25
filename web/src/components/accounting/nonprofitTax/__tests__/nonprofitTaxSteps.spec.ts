import { describe, expect, it } from 'vitest'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'
import {
  currentStepIndex, nonprofitTaxAssessmentState, nonprofitTaxSteps, nonprofitTaxStepPlace, verificationStep,
  type NonprofitTaxDraftIssue, type NonprofitTaxProgressState, type NonprofitTaxStep, type NonprofitTaxStepKey, type NonprofitTaxVerification,
} from '../nonprofitTaxSteps'

const none = { revision: 0, status: null, conversionRequired: false, sameSources: null, profileConflict: null }
const confirmedRevision = { revision: 3, status: 'confirmed' as const, conversionRequired: false, sameSources: true, profileConflict: false }
/** Nový uživatel s právem uzávěrky na začátku období. */
function state(extra: Partial<NonprofitTaxProgressState> = {}): NonprofitTaxProgressState {
  return { page: 'assessment', canManage: true, canClassify: true, canReadReports: true, canFinalizeReturn: true, locked: false, profile: 'confirmed', profileRevision: 31, returnBlock: null, findings: 0,
    draft: { issue: null, unchangedSinceRevision: false }, groups: { state: 'complete', rows: 10, decided: 10, missingKinds: 0 }, preview: false,
    assessment: none, acceptance: { accepted: false, stale: false, canChange: true }, filing: null, verification: null, ...extra }
}
const verified = (extra: Partial<NonprofitTaxVerification> = {}): NonprofitTaxVerification => ({ at: '14:32', dimensions: [], profile: [], assessment: [], warnings: [], ...extra })
const statuses = (s: NonprofitTaxProgressState) => Object.fromEntries(nonprofitTaxSteps(s).map(step => [step.key, step.status]))
function step(s: NonprofitTaxProgressState, key: NonprofitTaxStepKey): NonprofitTaxStep {
  return nonprofitTaxSteps(s).find(item => item.key === key)!
}

describe('nonprofitTaxSteps', () => {
  it('walks a new period from the profile to the return with a single step to do', () => {
    expect(nonprofitTaxSteps(state()).map(item => item.key)).toEqual(['profile', 'dimensions', 'draft', 'activities', 'decisions', 'preview', 'assessment', 'acceptance', 'return'])
    const path: [Partial<NonprofitTaxProgressState>, NonprofitTaxStepKey][] = [
      [{ profile: 'missing', findings: 8, draft: 'none' }, 'profile'],
      [{ findings: 8, draft: 'none' }, 'dimensions'],
      [{ draft: 'none' }, 'draft'],
      [{ groups: { state: 'complete', rows: 10, decided: 4, missingKinds: 2 } }, 'activities'],
      [{ groups: { state: 'complete', rows: 10, decided: 4, missingKinds: 0 } }, 'decisions'],
      [{}, 'preview'],
      [{ preview: true }, 'assessment'],
      [{ assessment: confirmedRevision, draft: { issue: null, unchangedSinceRevision: true } }, 'acceptance'],
    ]
    for (const [extra, todo] of path) {
      const steps = nonprofitTaxSteps(state(extra))
      expect(steps.filter(item => item.status === 'todo').map(item => item.key), todo).toEqual([todo])
      const index = steps.findIndex(item => item.key === todo)
      expect(steps.slice(0, index).every(item => item.status === 'done'), todo).toBe(true)
      expect(steps.slice(index + 1).every(item => item.status === 'waiting' || item.status === 'unknown'), todo).toBe(true)
      expect(currentStepIndex(steps)).toBe(index)
    }
  })

  it('never marks a step done when the page does not know its state', () => {
    const steps = nonprofitTaxSteps(state({ profile: null, findings: null, draft: null, groups: { state: 'none' }, assessment: null, acceptance: null }))
    expect(steps.map(item => item.status)).toEqual(Array(9).fill('unknown'))
    for (const groups of ['none', 'loading', 'partial', 'failed'] as const) {
      const s = state({ groups: { state: groups } })
      expect([step(s, 'activities').status, step(s, 'decisions').status], groups).toEqual(['unknown', 'unknown'])
      // Neznámý počet náhled neblokuje.
      expect(step(s, 'preview').status, groups).toBe('todo')
    }
    expect(step(state({ groups: { state: 'partial' } }), 'decisions').action).toBe('count')
    expect(step(state({ groups: { state: 'loading' } }), 'decisions').action).toBeNull()
  })

  it('sends an assessment built on a changed earlier year to be withdrawn, not confirmed again', () => {
    const verification = verified({ assessment: ['prior year'], withdrawFirst: true })
    for (const draft of ['none', { issue: null, unchangedSinceRevision: true }, { issue: null, unchangedSinceRevision: false }] as const) {
      const s = state({ assessment: confirmedRevision, draft, verification })
      expect(nonprofitTaxSteps(s).filter(item => item.status === 'todo').map(item => item.key)).toEqual(['assessment'])
      expect(step(s, 'assessment')).toMatchObject({ action: 'history', note: { text: 'prior year' } })
    }
    // V uzavřeném období odvolat nejde.
    expect(step(state({ locked: true, assessment: confirmedRevision, draft: 'none', verification }), 'assessment')).toMatchObject({ status: 'unavailable', action: 'verify' })
  })

  it('keeps the period behind the earlier years after the withdrawal', () => {
    const withdrawn = { ...confirmedRevision, status: 'withdrawn' as const }
    const s = state({ assessment: withdrawn, priorYears: '2024' })
    expect(step(s, 'preview')).toMatchObject({ status: 'todo', action: 'priorYear', note: { code: 'priorYears', params: { years: '2024' } } })
    expect(step(s, 'assessment').status).toBe('waiting')
    // Připravený náhled znamená, že server dřívější roky už přijal.
    expect(step({ ...s, preview: true }, 'assessment')).toMatchObject({ status: 'todo', action: 'confirm' })
    expect(step({ ...s, priorYears: null }, 'preview').action).toBe('preview')
  })

  it('does not call a revision refused elsewhere done until it is checked', () => {
    const s = state({ draft: 'none', assessment: { ...confirmedRevision, rejected: true } })
    expect(step(s, 'assessment')).toMatchObject({ status: 'todo', action: 'verify', note: { code: 'assessment.rejected' } })
    expect(step(s, 'acceptance').status).toBe('waiting')
    expect(step({ ...s, verification: verified() }, 'assessment').status).toBe('done')
    // Připravený náhled vlastních změn vede rovnou na potvrzení.
    expect(step({ ...s, draft: { issue: null, unchangedSinceRevision: false }, preview: true }, 'assessment')).toMatchObject({ status: 'todo', action: 'confirm' })
    // Uzavřené období důvod řekne a akceptaci nezdrží.
    const closed = { ...s, locked: true }
    expect(step(closed, 'assessment')).toMatchObject({ status: 'unknown', action: 'verify', note: { code: 'assessment.rejected' } })
    expect(step(closed, 'acceptance').status).toBe('todo')
  })

  it.each([['sourceStale', 'restore'], ['rulesChanged', 'restore'], ['notCaptured', 'restore'], ['profileConflict', 'restore'], ['proposals', 'proposals']] as [NonprofitTaxDraftIssue, string][])(
    'stops at the draft with %s and holds the counted steps', (issue, action) => {
      const s = state({ draft: { issue, unchangedSinceRevision: false }, preview: true })
      expect(step(s, 'draft')).toMatchObject({ status: 'todo', action, note: { code: 'draft.' + issue } })
      expect(statuses(s)).toMatchObject({ activities: 'waiting', decisions: 'waiting', preview: 'waiting' })
    })

  it('does not call a confirmed revision done that contradicts the legal profile', () => {
    const s = state({ assessment: { ...confirmedRevision, profileConflict: true }, draft: { issue: 'profileConflict', unchangedSinceRevision: true } })
    expect(step(s, 'draft')).toMatchObject({ status: 'todo', action: 'restore', note: { code: 'draft.profileConflict' } })
    expect(step(s, 'assessment')).toMatchObject({ status: 'waiting', note: { code: 'assessment.profileConflict' } })
    expect(statuses(s)).toMatchObject({ decisions: 'waiting', preview: 'waiting', acceptance: 'waiting' })
    // Čisté ověření serveru je novější než načtený koncept; v uzavřeném období platí revize.
    expect(statuses({ ...s, verification: verified() })).toMatchObject({ draft: 'done', assessment: 'done', acceptance: 'todo' })
    // V uzavřeném období se posouzení nepředělává a DPPO ho s rozporem nepřevezme: důvod a ověření zůstanou, nic není na řadě.
    expect(statuses({ ...s, locked: true })).toMatchObject({ draft: 'done', assessment: 'unavailable', acceptance: 'unavailable' })
    expect(step({ ...s, locked: true }, 'assessment').action).toBe('verify')
    // Server shodu nezjistil: neověřeno, nikdy hotovo.
    for (const locked of [false, true]) {
      expect(step({ ...s, locked, assessment: { ...confirmedRevision, profileConflict: null } }, 'assessment')).toMatchObject({ status: 'unknown', action: 'verify' })
    }
    // Nález u profilu shodu neposoudil, konflikt trvá.
    expect(step({ ...s, verification: verified({ profile: ['unprovable'] }) }, 'draft').status).toBe('waiting')
    // Bez vlastního konceptu se zakládá nový; čtenáři zbývá ověření. Obnovený koncept revizi neopraví.
    expect(step({ ...s, draft: 'none' }, 'draft')).toMatchObject({ status: 'todo', action: 'openDraft' })
    expect(step({ ...s, canManage: false, draft: null }, 'assessment')).toMatchObject({ status: 'todo', action: 'verify' })
    expect(step({ ...s, draft: { issue: null, unchangedSinceRevision: false } }, 'assessment').status).not.toBe('done')
    // Nesoulad jen vlastního konceptu revizi kolegy nezpochybní.
    expect(statuses({ ...s, assessment: confirmedRevision })).toMatchObject({ draft: 'done', assessment: 'done', acceptance: 'todo' })
  })

  it('tells on the DPPO page whether the revision can be used before the readiness is checked', () => {
    const filing = { checked: false, reload: false, calculationReady: false, ready: false, finalized: false, acceptanceHelps: true, reduction: null, savings: false, savingsUsed: null, problem: null }
    const dppo = (assessment: object, extra: object = {}) => state({ page: 'dppo', findings: null, draft: null, groups: { state: 'none' }, assessment: { ...confirmedRevision, sameSources: null, ...assessment }, filing: { ...filing, ...extra } as never })
    expect(step(dppo({ profileConflict: false }), 'assessment').status).toBe('done')
    expect(step(dppo({ profileConflict: true }), 'assessment')).toMatchObject({ status: 'todo', note: { code: 'assessment.profileConflict' } })
    expect(step(dppo({ profileConflict: true }), 'readiness').status).toBe('waiting')
    // Neznámá shoda ověření nebrání, to ji zjistí.
    expect(step(dppo({ profileConflict: null }), 'assessment').status).toBe('unknown')
    expect(step(dppo({ profileConflict: null }), 'readiness').status).toBe('todo')
    expect(step(dppo({ profileConflict: null }, { checked: true, calculationReady: true }), 'assessment').status).toBe('done')
    expect(statuses(dppo({ profileConflict: false, manual: true }))).toMatchObject({ assessment: 'done', readiness: 'unavailable', acceptance: 'unavailable', return: 'unavailable' })
  })

  it('treats a match the server did not disclose as unverified', () => {
    const assessment = nonprofitTaxAssessmentState({ assessment_id: 4, revision_no: 3, status: 'confirmed', legal_status: null })
    expect(assessment).toMatchObject({ profileConflict: null, manual: false })
    expect(step(state({ assessment: { ...assessment, sameSources: true } }), 'assessment').status).toBe('unknown')
  })

  it('shows the assessment the same on both pages and done only when the server proves the match', () => {
    const filing = { checked: false, reload: false, calculationReady: false, ready: false, finalized: false, acceptanceHelps: true, reduction: null, savings: false, savingsUsed: null, problem: null }
    const roles: [string, Partial<NonprofitTaxProgressState>][] = [
      ['accountant with a draft', { draft: { issue: null, unchangedSinceRevision: true } }],
      ['accountant with an older draft', { draft: { issue: 'profileConflict', unchangedSinceRevision: true } }],
      ['colleague without a draft', { draft: 'none' }],
      ['reader', { draft: null, canManage: false, canClassify: false, canFinalizeReturn: false, groups: { state: 'none' } }],
    ]
    let done = 0
    for (const kind of ['narrow_vpp', null]) for (const unprovable of [false, true]) for (const conflict of [false, true, null]) for (const manual of [false, true])
      for (const rejected of [false, true]) for (const locked of [false, true]) for (const [role, rights] of roles) {
        // Nedoložitelný profil shodu nikdy nedokládá.
        if (unprovable && conflict !== null) continue
        const name = JSON.stringify({ kind, unprovable, conflict, manual, rejected, locked, role })
        const assessment = { ...nonprofitTaxAssessmentState({ assessment_id: 4, revision_no: 3, status: 'confirmed', legal_status: { kind, unprovable, conflict, manual } }), rejected }
        const profile = unprovable ? 'unavailable' as const : 'confirmed' as const
        const here = nonprofitTaxSteps(state({ ...rights, locked, profile, assessment: { ...assessment, sameSources: true } }))
        const there = nonprofitTaxSteps(state({ ...rights, page: 'dppo', locked, profile, findings: null, draft: null, groups: { state: 'none' }, assessment, filing: filing as never }))
        const [own, dppo] = [here, there].map(steps => steps.find(item => item.key === 'assessment')!) as [NonprofitTaxStep, NonprofitTaxStep]
        const proven = conflict === false && !rejected
        expect([own.status === 'done', dppo.status === 'done'], name).toEqual([proven, proven])
        if (!proven && !locked) expect(own.note, name).toEqual(dppo.note)
        // Jiný otisk podkladů znamená v uzavřeném období jen starší pravidla.
        if (locked) expect(nonprofitTaxSteps(state({ ...rights, locked, profile, assessment: { ...assessment, sameSources: false } })).find(item => item.key === 'assessment')!.status === 'done', name).toBe(proven)
        for (const steps of [here, there]) expect(steps.filter(item => item.status === 'todo').length, name).toBeLessThanOrEqual(1)
        if (proven) done++
      }
    expect(done).toBe(2 * 2 * 2 * roles.length)
  })

  it('does not send a manual assessment back to the readiness that always refuses it', () => {
    const s = state({ assessment: { ...confirmedRevision, profileConflict: false, manual: true, rejected: true }, draft: 'none', verification: verified() })
    expect(statuses(s)).toMatchObject({ assessment: 'done', acceptance: 'unavailable', return: 'unavailable' })
    expect(step(s, 'acceptance').note).toEqual({ code: 'assessment.manual' })
    // Období, které metodika nepokrývá, má skutečný důvod ze serveru, ne radu k posouzení, které v něm nejde.
    const blocked = { ...s, returnBlock: { message: 'Období metodika nepokrývá.' } }
    for (const key of ['acceptance', 'return'] as const) expect(step(blocked, key).note, key).toEqual({ text: 'Období metodika nepokrývá.' })
    for (const key of ['readiness', 'acceptance', 'return'] as const) expect(step({ ...blocked, page: 'dppo' }, key).note, key).toEqual({ code: 'return.unavailable' })
  })

  it('does not ask to confirm a conflicting assessment again in a closed period', () => {
    const s = state({ locked: true, draft: 'none', assessment: { ...confirmedRevision, profileConflict: true } })
    for (const page of ['assessment', 'dppo'] as const) {
      expect(step({ ...s, page }, 'assessment').note, page).toEqual({ code: 'assessment.profileConflictLocked' })
      expect(Object.values(statuses({ ...s, page })), page).not.toContain('todo')
    }
  })

  it('counts the steps of a confirmed revision as done for a colleague and a reader', () => {
    for (const extra of [{ draft: 'none' }, { canManage: false, canClassify: false, draft: 'none', groups: { state: 'none' } }] as Partial<NonprofitTaxProgressState>[]) {
      const s = state({ assessment: confirmedRevision, ...extra })
      for (const key of ['dimensions', 'draft', 'activities', 'decisions', 'preview'] as const) {
        expect(step(s, key), key).toMatchObject({ status: 'done', note: { code: 'partOfRevision', params: { revision: 3 } } })
      }
    }
    // Dnešní počet nálezů má přednost před revizí.
    expect(step(state({ assessment: confirmedRevision, draft: 'none', findings: 2 }), 'dimensions').status).toBe('todo')
  })

  it('follows the draft when it differs from the confirmed revision', () => {
    const s = state({ assessment: confirmedRevision, groups: { state: 'complete', rows: 10, decided: 7, missingKinds: 0 } })
    expect(step(s, 'decisions')).toMatchObject({ status: 'todo', action: 'decisions', note: { code: 'decided', params: { decided: 7, rows: 10 } } })
    expect(step(s, 'assessment')).toMatchObject({ status: 'done', note: { code: 'assessment.ownChanges' } })
    expect(step({ ...s, draft: { issue: null, unchangedSinceRevision: true } }, 'decisions').status).toBe('done')
  })

  it('offers the confirmation of finished own changes and ignores them once the period is closed', () => {
    const s = state({ assessment: confirmedRevision, preview: true })
    expect(step(s, 'assessment')).toMatchObject({ status: 'todo', action: 'confirm', note: { code: 'assessment.ownChanges' } })
    const closed = state({ locked: true, assessment: confirmedRevision, draft: { issue: 'sourceStale', unchangedSinceRevision: false } })
    expect(statuses(closed)).toMatchObject({ draft: 'done', activities: 'done', decisions: 'done', preview: 'done', assessment: 'done', acceptance: 'todo' })
  })

  it('keeps the reason and the check of a revision refused in a closed period', () => {
    const s = state({ locked: true, draft: 'none', assessment: confirmedRevision, verification: verified({ assessment: ['stale'] }) })
    expect(step(s, 'assessment')).toMatchObject({ status: 'unavailable', action: 'verify', note: { text: 'stale' } })
  })

  it('does not claim a draft the reader cannot see is missing', () => {
    const reader = state({ canManage: false, draft: null, groups: { state: 'none' } })
    expect(step(reader, 'draft')).toMatchObject({ status: 'unknown', action: null })
    expect(step({ ...reader, locked: true }, 'draft')).toMatchObject({ status: 'unavailable', note: { code: 'locked' } })
  })

  it('asks for a new confirmation of a withdrawn revision and for the conversion of an older format', () => {
    const withdrawn = state({ preview: true, assessment: { ...confirmedRevision, status: 'withdrawn' } })
    expect(step(withdrawn, 'assessment')).toMatchObject({ status: 'todo', action: 'confirm', note: { code: 'assessment.withdrawn' } })
    const legacy = state({ draft: 'none', assessment: { ...confirmedRevision, conversionRequired: true } })
    expect(step(legacy, 'assessment')).toMatchObject({ status: 'todo', action: 'history', note: { code: 'assessment.conversion' } })
    // Převod uzavřené období neblokuje kvůli konceptu; rozhodne o něm server v Historii.
    expect(step({ ...legacy, locked: true }, 'assessment').status).toBe('todo')
  })

  it('closes the assessment steps of a locked period without a confirmed revision', () => {
    const s = state({ locked: true, draft: 'none' })
    expect(statuses(s)).toMatchObject({ profile: 'done', dimensions: 'done', draft: 'unavailable', activities: 'unavailable', decisions: 'unavailable', preview: 'unavailable',
      assessment: 'unavailable', acceptance: 'unavailable', return: 'unknown' })
    expect(nonprofitTaxSteps(s).filter(item => item.status === 'unavailable').every(item => item.action === null)).toBe(true)
    expect(step({ ...s, assessment: { ...confirmedRevision, status: 'withdrawn' } }, 'assessment').note).toEqual({ code: 'lockedWithdrawn' })
  })

  it('offers nothing in a closed period the server would refuse', () => {
    for (const extra of [{ profile: 'missing', draft: 'none' }, { findings: 2, draft: 'none' }] as Partial<NonprofitTaxProgressState>[]) {
      const steps = nonprofitTaxSteps(state({ locked: true, ...extra }))
      expect(steps.filter(item => item.status === 'todo' || item.status === 'waiting').map(item => item.key)).toEqual([])
      const key = extra.findings ? 'dimensions' : 'profile'
      expect(steps.find(item => item.key === key)).toMatchObject({ status: 'unavailable', action: null, who: null, note: { code: 'locked' } })
    }
  })

  it('lets the confirmed revision of a closed period stand against the findings of newer rules', () => {
    const s = state({ locked: true, findings: 2, draft: 'none', assessment: confirmedRevision })
    expect(statuses(s)).toMatchObject({ dimensions: 'done', assessment: 'done', acceptance: 'todo' })
    // Když nedostatek potvrdí sama kontrola, uzavřené období už dál nepustí.
    expect(statuses({ ...s, verification: verified({ dimensions: ['X'] }) })).toMatchObject({ dimensions: 'unavailable', acceptance: 'unavailable' })
  })

  it('says on the assessment page what the acceptance needs first', () => {
    const open = state({ draft: 'none', assessment: confirmedRevision, acceptance: { accepted: false, stale: false, canChange: true } })
    expect(step(open, 'acceptance')).toMatchObject({ status: 'todo', action: 'readiness', note: { code: 'acceptance.afterReadiness' } })
    // Ověřit připravenost smí každá role.
    expect(step({ ...open, acceptance: { accepted: false, stale: false, canChange: false } }, 'acceptance')).toMatchObject({ status: 'todo', action: 'readiness', who: null })
  })

  it('says why a period that cannot be calculated has no return', () => {
    const s = state({ returnBlock: { message: 'Pravidla pro rok chybí.' }, acceptance: { accepted: true, stale: false, canChange: true } })
    for (const key of ['acceptance', 'return'] as const) expect(step(s, key)).toMatchObject({ status: 'unavailable', action: null, note: { text: 'Pravidla pro rok chybí.' } })
  })

  it('compares the sources of the revision for free and warns only where something can be done', () => {
    expect(step(state({ assessment: confirmedRevision, draft: 'none' }), 'assessment')).toMatchObject({ status: 'done', action: 'verify', note: { code: 'assessment.sourcesSame' } })
    const changed = state({ draft: 'none', assessment: { ...confirmedRevision, sameSources: false } })
    expect(step(changed, 'assessment')).toMatchObject({ status: 'unknown', action: 'verify', note: { code: 'assessment.sourcesChanged' } })
    expect(step({ ...changed, locked: true }, 'assessment')).toMatchObject({ status: 'done', note: { code: 'assessment.unverified' } })
  })

  it('maps the currency check to the steps', () => {
    const base = state({ draft: 'none', assessment: { ...confirmedRevision, sameSources: false } })
    expect(step({ ...base, verification: verified() }, 'assessment')).toMatchObject({ status: 'done', note: { code: 'assessment.verified', params: { time: '14:32' } } })
    // Zastaralá revize už kroky konceptu nedokládá.
    const stale = { ...base, verification: verified({ assessment: ['stale'] }) }
    expect(statuses(stale)).toMatchObject({ draft: 'todo', assessment: 'waiting' })
    expect(step(stale, 'assessment').note).toEqual({ text: 'stale' })
    // Nález v podkladech nebo profilu není potvrzení aktuálnosti.
    const sources = { ...base, verification: verified({ dimensions: ['sources'] }) }
    expect(statuses(sources)).toMatchObject({ dimensions: 'todo', assessment: 'unknown' })
    expect(statuses({ ...base, verification: verified({ profile: ['profile'] }) })).toMatchObject({ profile: 'todo', assessment: 'unknown' })
  })

  it('sorts every known check code and sends the unknown ones to the sources', () => {
    expect(['mixed_framework', 'legal_profile_unavailable', 'assessment_missing', 'assessment_withdrawn', 'assessment_stale', 'assessment_legal_profile_conflict',
      'svj_income_unclassified', 'sources_incomplete', 'missing_activity', 'brand_new'].map(verificationStep))
      .toEqual(['mixed', 'profile', 'assessment', 'assessment', 'assessment', 'assessment', 'assessment', 'dimensions', 'dimensions', 'dimensions'])
  })

  it('names who does the step instead of offering an action without the right', () => {
    const reader = { canManage: false, canClassify: false, canReadReports: false, draft: 'none' as const }
    expect(step(state({ ...reader, profile: 'missing' }), 'profile')).toMatchObject({ status: 'todo', action: null, who: 'close' })
    expect(step(state({ ...reader, findings: 2 }), 'dimensions')).toMatchObject({ status: 'todo', action: null, who: 'classify' })
    expect(step(state({ ...reader }), 'draft')).toMatchObject({ status: 'todo', action: null, who: 'close' })
    expect(step(state({ assessment: confirmedRevision, draft: 'none', acceptance: { accepted: true, stale: true, canChange: false } }), 'acceptance'))
      .toMatchObject({ status: 'todo', action: 'readiness', who: null, note: { code: 'acceptance.staleAfterReadiness' } })
  })

  it('has steps of its own on the DPPO page, with the draft steps collapsed into the assessment', () => {
    const filing = { reload: false, checked: false, calculationReady: false, ready: false, finalized: false, acceptanceHelps: true, reduction: '', savings: false, savingsUsed: null, problem: null }
    const dppo = state({ page: 'dppo', findings: null, draft: null, groups: { state: 'none' }, filing })
    const shown = (s: NonprofitTaxProgressState) => nonprofitTaxSteps(s).map(item => [item.key, item.status])
    expect(shown(dppo)).toEqual([['profile', 'done'], ['assessment', 'todo'], ['readiness', 'waiting'], ['reduction', 'optional'], ['acceptance', 'waiting'], ['return', 'unknown']])
    const confirmed = { ...dppo, assessment: { ...confirmedRevision, sameSources: null }, acceptance: { accepted: true, stale: false, canChange: false } }
    expect(shown(confirmed).map(item => item[1])).toEqual(['done', 'done', 'todo', 'optional', 'done', 'unknown'])
    // Připravené přiznání ještě není hotové, hotové je až dokončené.
    const ready = { ...confirmed, filing: { ...filing, checked: true, calculationReady: true, ready: true } }
    expect(step(ready, 'return')).toMatchObject({ status: 'ready', note: { code: 'return.ready' } })
    expect(currentStepIndex(nonprofitTaxSteps(ready))).toBe(5)
    expect(step({ ...ready, canFinalizeReturn: false }, 'return')).toMatchObject({ status: 'ready', who: 'finalize' })
    // Bez práva na výkazy se dokončení nepozná, s neakceptovaným výpočtem ale jisté je.
    const noReports = { ...ready, canReadReports: false, filing: { ...ready.filing, ready: false } }
    expect(step(noReports, 'return')).toMatchObject({ status: 'unknown', who: 'reports' })
    expect(step({ ...noReports, acceptance: { accepted: false, stale: false, canChange: false } }, 'return').status).toBe('waiting')
    // Odvolané posouzení vrátí postup zpátky, na řadě je vždy jen jeden krok.
    const withdrawn = nonprofitTaxSteps({ ...ready, assessment: { ...confirmedRevision, status: 'withdrawn' } })
    expect(withdrawn.filter(item => item.status === 'todo' || item.status === 'ready').map(item => item.key)).toEqual(['assessment'])
    expect(withdrawn.at(-1)).toMatchObject({ status: 'waiting', note: null })
    expect(step({ ...ready, filing: { ...ready.filing, finalized: true } }, 'return')).toMatchObject({ status: 'done', note: { code: 'return.final' } })
    // Ověřit připravenost smí i role bez výkazů.
    expect(step({ ...confirmed, canReadReports: false, filing }, 'readiness')).toMatchObject({ status: 'todo', who: null })
    // Neúspěšné ověření vrátí na řadu krok, u kterého selhalo.
    const failed = (problem: 'profile' | 'dimensions' | 'assessment' | 'readiness') => ({ ...confirmed, filing: { ...filing, checked: true, problem } })
    for (const [problem, key] of [['profile', 'profile'], ['dimensions', 'assessment'], ['assessment', 'assessment'], ['readiness', 'readiness']] as const) {
      const steps = nonprofitTaxSteps(failed(problem))
      expect(steps.filter(item => item.status === 'todo').map(item => item.key), problem).toEqual([key])
      expect(steps.find(item => item.key === key)!.note, problem).toEqual({ code: problem === 'readiness' ? 'readinessFailed' : 'problem' })
    }
    // Ověření bez určeného kroku řekne aspoň, že neprošlo.
    expect(step({ ...confirmed, filing: { ...filing, checked: true } }, 'readiness')).toMatchObject({ status: 'todo', note: { code: 'readinessFailed' } })
    // Nenačtený výpočet: na řadě je nové ověření, kde stojí i hlavní tlačítko.
    expect(step({ ...confirmed, filing: { ...filing, checked: true, reload: true } }, 'readiness')).toMatchObject({ status: 'todo', note: { code: 'readinessReload' } })
    // Akceptace je na řadě až po ověření a jen s formulářem pro období.
    const open = { ...confirmed, acceptance: { accepted: false, stale: false, canChange: true } }
    const calculated = { ...filing, checked: true, calculationReady: true }
    expect(step(open, 'acceptance').status).toBe('waiting')
    expect(step({ ...open, filing: calculated }, 'acceptance').status).toBe('todo')
    // Přiznání drží jiný důvod: k akceptaci box nevyzývá a vede na krok s důvodem.
    const blocked = nonprofitTaxSteps({ ...open, filing: { ...calculated, acceptanceHelps: false } })
    expect(blocked.find(item => item.key === 'acceptance')).toMatchObject({ status: 'unavailable', note: { code: 'acceptance.blockedElsewhere' } })
    expect(blocked.find(item => item.key === 'return')).toMatchObject({ status: 'todo' })
    expect(step({ ...open, canReadReports: false, filing: { ...calculated, acceptanceHelps: false } }, 'return')).toMatchObject({ status: 'todo', who: null })
    // Období bez formuláře podání nikdy není „udělat teď“.
    expect(step({ ...open, returnBlock: { message: null } }, 'acceptance').status).toBe('unavailable')
    expect(step({ ...confirmed, returnBlock: { message: null } }, 'return')).toMatchObject({ status: 'unavailable', note: { code: 'return.unsupported' } })
    // Dlouhou hlášku serveru ukazují panely DPPO; daňové posouzení je nemá, tam zůstane v seznamu.
    expect(step({ ...confirmed, returnBlock: { message: 'Dlouhá hláška' } }, 'return').note).toEqual({ code: 'return.unavailable' })
    expect(step({ ...confirmed, page: 'assessment', returnBlock: { message: 'Dlouhá hláška' } }, 'return').note).toEqual({ text: 'Dlouhá hláška' })
  })

  it('never puts an optional step in the way and shows the entered reduction', () => {
    const filing = { reload: false, checked: true, calculationReady: true, ready: false, finalized: false, acceptanceHelps: true, reduction: '', savings: true, savingsUsed: null, problem: null }
    const s = state({ page: 'dppo', assessment: confirmedRevision, filing })
    const steps = nonprofitTaxSteps(s)
    expect(steps.map(item => item.key)).toEqual(['profile', 'assessment', 'readiness', 'reduction', 'savings', 'acceptance', 'return'])
    expect(steps[currentStepIndex(steps)]!.key).toBe('acceptance')
    expect(step({ ...s, filing: { ...filing, reduction: '200 000 Kč' } }, 'reduction')).toMatchObject({ status: 'done', note: { text: '200 000 Kč' } })
    // Neznámé snížení krok na řadě nepředběhne.
    const unread = nonprofitTaxSteps({ ...s, canReadReports: false, acceptance: { accepted: true, stale: false, canChange: false }, filing: { ...filing, reduction: null } })
    expect(unread[currentStepIndex(unread)]!.key).toBe('return')
  })

  it('verifies nothing in a closed period the user could not repair, but still opens a finished one', () => {
    const filing = { reload: false, checked: false, calculationReady: false, ready: false, finalized: false, acceptanceHelps: true, reduction: '', savings: false, savingsUsed: null, problem: null }
    const closed = state({ page: 'dppo', locked: true, draft: null, assessment: confirmedRevision, filing })
    expect(step(closed, 'readiness').status).toBe('todo')
    expect(step({ ...closed, profile: 'missing' }, 'readiness')).toMatchObject({ status: 'unavailable', note: { code: 'locked' } })
    expect(step({ ...closed, filing: { ...filing, checked: true, problem: 'assessment' as const } }, 'readiness').status).toBe('unavailable')
  })

  it('leaves every step of an outdated page unverified without a button', () => {
    const steps = nonprofitTaxSteps(state({ outdated: true, assessment: confirmedRevision }))
    expect(new Set(steps.map(item => item.status))).toEqual(new Set(['unknown']))
    expect(steps.every(item => item.action === null && item.note === null)).toBe(true)
  })

  it('opens only a step that has its place on the assessment page', () => {
    const places = (extra: Partial<NonprofitTaxProgressState>) => nonprofitTaxSteps(state(extra)).map(item => nonprofitTaxStepPlace(item.key, state(extra)))
    // Bez konceptu nemají jeho kroky na stránce žádnou kartu a bez revize není co ukázat v historii.
    expect(places({ draft: 'none' })).toEqual([null, 'sources', null, null, null, null, null, null, null])
    expect(places({ draft: null, assessment: confirmedRevision })).toEqual([null, 'sources', null, null, null, null, 'history', null, null])
    expect(places({})).toEqual([null, 'sources', 'draft', 'activities', 'decisions', 'preview', 'preview', null, null])
    // Profil, akceptace a přiznání jsou na stránce DPPO, vede na ně odkaz.
  })

  it('has a translation for every code in both languages', () => {
    const lookup = (messages: unknown, path: string) => path.split('.').reduce<unknown>((value, key) => (value as Record<string, unknown> | undefined)?.[key], messages)
    const states = [state({ profile: 'missing', findings: 1, draft: 'none' }), state({ profile: 'unavailable' }), state({ locked: true, draft: 'none' }),
      ...(['sourceStale', 'rulesChanged', 'notCaptured', 'proposals', 'profileConflict'] as const).map(issue => state({ draft: { issue, unchangedSinceRevision: false } })),
      ...(['loading', 'partial', 'failed'] as const).map(groups => state({ groups: { state: groups } })), state({ groups: { state: 'complete', rows: 2, decided: 1, missingKinds: 1 } }),
      state({ assessment: confirmedRevision }), state({ assessment: confirmedRevision, verification: verified() }), state({ assessment: { ...confirmedRevision, conversionRequired: true }, draft: 'none' }),
      ...[false, true].map(finalized => state({ page: 'dppo', assessment: confirmedRevision, acceptance: { accepted: true, stale: false, canChange: true },
        filing: { reload: false, checked: true, calculationReady: true, ready: true, finalized, acceptanceHelps: true, reduction: '', savings: true, savingsUsed: null, problem: null } })), state({ page: 'dppo', assessment: confirmedRevision, filing: { reload: false, checked: true, calculationReady: false, ready: false, finalized: false, acceptanceHelps: true, reduction: '', savings: false, savingsUsed: null, problem: null } })]
    for (const item of states.flatMap(nonprofitTaxSteps)) {
      const paths = ['steps.' + item.key, 'status.' + item.status, ...(item.note && 'code' in item.note ? ['notes.' + item.note.code] : []),
        ...(item.action ? ['actions.' + item.action] : []), ...(item.who ? ['who.' + item.who] : [])]
      for (const path of paths) for (const messages of [cs, en]) expect(lookup(messages.nonprofitTaxProgress, path), path).toBeTypeOf('string')
    }
  })
})
