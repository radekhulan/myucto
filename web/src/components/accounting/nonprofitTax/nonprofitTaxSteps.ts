/**
 * Kroky boxu „Postup“ daňového posouzení a DPPO 504 (#402 bod 7). Čistá funkce: stránky dodají stav, který už mají načtený,
 * a dostanou kódy stavů, poznámek a akcí (texty skládá NonprofitTaxProgress). Co stránka neví, je `unknown`, nikdy `done`.
 */
export type NonprofitTaxStepKey = 'profile' | 'dimensions' | 'draft' | 'activities' | 'decisions' | 'preview' | 'assessment' | 'acceptance' | 'return'
/** `todo` = udělat teď (nejvýš jeden krok), `ready` = připraveno k dokončení (jen přiznání), `waiting` = čeká na dřívější krok. */
export type NonprofitTaxStepStatus = 'done' | 'todo' | 'ready' | 'waiting' | 'unknown' | 'unavailable'
/** Místo, kde krok leží, když na něj uživatel klikne; `draft` až `history` jsou na daňovém posouzení, `profile` a `filing` na DPPO. */
export type NonprofitTaxStepPlace = 'profile' | 'sources' | 'draft' | 'activities' | 'decisions' | 'preview' | 'history' | 'assessment' | 'filing'
export type NonprofitTaxStepAction = 'profile' | 'findings' | 'openDraft' | 'restore' | 'proposals' | 'activities' | 'decisions' | 'count' | 'preview'
  | 'confirm' | 'convert' | 'verify' | 'continueAssessment' | 'acceptance' | 'readiness' | 'readinessIssues' | 'filing'
/** Kód poznámky (`nonprofitTaxProgress.notes.<code>`), nebo hotový text ze serveru či z číselníku nálezů. */
export type NonprofitTaxStepNote = { code: string; params?: Record<string, string | number>; count?: number } | { text: string }
/** Kdo krok dělá, když ho přihlášený uživatel dělat nesmí (`nonprofitTaxProgress.who.<code>`). */
export type NonprofitTaxStepRight = 'close' | 'classify' | 'admin' | 'reports' | 'finalize'
export interface NonprofitTaxStep {
  key: NonprofitTaxStepKey
  status: NonprofitTaxStepStatus
  note: NonprofitTaxStepNote | null
  action: NonprofitTaxStepAction | null
  who: NonprofitTaxStepRight | null
}

/** `outdated` = potvrdil se jinde a stránka o něm ještě neví. */
export type NonprofitTaxProfileState = 'confirmed' | 'missing' | 'unavailable' | 'outdated'
export type NonprofitTaxDraftIssue = 'sourceStale' | 'rulesChanged' | 'notCaptured' | 'proposals' | 'profileConflict'
export interface NonprofitTaxDraftState {
  issue: NonprofitTaxDraftIssue | null
  /** Koncept se od potvrzení revize nezměnil: kroky dokládá revize, i když ji potvrdil někdo jiný. */
  unchangedSinceRevision: boolean
}
export type NonprofitTaxGroupsState =
  | { state: 'none' | 'loading' | 'partial' | 'failed' }
  | { state: 'complete'; rows: number; decided: number; missingKinds: number }
export interface NonprofitTaxAssessmentState {
  revision: number
  status: 'confirmed' | 'withdrawn' | null
  /** Starší formát revize; stránka DPPO ho z historie nepozná (false). */
  conversionRequired: boolean
  /** Otisk dnešních podkladů proti otisku revize; null = stránka ho nezná. */
  sameSources: boolean | null
}
/** Výsledek kontroly „Ověřit aktuálnost“ (`checks/nonprofit_tax_assessment`), už rozdělený podle kroků. */
export interface NonprofitTaxVerification {
  /** Čas ověření k zobrazení. */
  at: string
  dimensions: string[]
  profile: string[]
  assessment: string[]
  warnings: string[]
}
export interface NonprofitTaxProgressState {
  page: 'assessment' | 'dppo'
  /** Právo zápisu `accounting.periods.close`, `accounting` `reports` ke čtení a `reports.finalize`. */
  canManage: boolean
  canClassify: boolean
  canReadReports: boolean
  canFinalizeReturn: boolean
  /** Uzavřené období: koncept ani potvrzení už server nepustí. */
  locked: boolean
  profile: NonprofitTaxProfileState | null
  /** Číslo revize potvrzeného profilu; s ním box předá druhé stránce, že ho server odmítl použít. */
  profileRevision: number | null
  findings: number | null
  /** null = nezjištěno, 'none' = uživatel koncept nemá. */
  draft: NonprofitTaxDraftState | 'none' | null
  groups: NonprofitTaxGroupsState
  preview: boolean
  assessment: NonprofitTaxAssessmentState | null
  acceptance: { accepted: boolean; stale: boolean; canChange: boolean } | null
  /** Období bez akceptace a přiznání podle serveru; `message` = nejde ani spočítat. */
  returnBlock: { message: string | null } | null
  /** Jen stránka DPPO: `problem` = krok, u kterého ověření připravenosti selhalo, s hláškou serveru. */
  filing: { checked: boolean; calculationReady: boolean; ready: boolean; /** Přiznání je dokončené; bez načteného přiznání false. */ finalized: boolean; /** Přiznání neblokuje jiný důvod než chybějící akceptace. */ acceptanceHelps: boolean; problem: { step: 'profile' | 'dimensions' | 'assessment'; text: string } | null } | null
  verification: NonprofitTaxVerification | null
}

type Raw = Omit<NonprofitTaxStep, 'status' | 'action'> & { state: 'done' | 'ready' | 'open' | 'unknown' | 'unavailable'; action: NonprofitTaxStepAction | null; allowed: boolean }

const DRAFT_ACTIONS: Record<NonprofitTaxDraftIssue, NonprofitTaxStepAction> = {
  sourceStale: 'restore', rulesChanged: 'restore', notCaptured: 'restore', profileConflict: 'restore', proposals: 'proposals',
}
const DRAFT_STEPS: ReadonlySet<NonprofitTaxStepKey> = new Set(['draft', 'activities', 'decisions', 'preview', 'assessment'])

function note(code: string, params?: Record<string, string | number>, count?: number): NonprofitTaxStepNote {
  return { code, ...(params ? { params } : {}), ...(count !== undefined ? { count } : {}) }
}
function texts(values: string[]): NonprofitTaxStepNote | null {
  return values.length ? { text: [...new Set(values)].join(', ') } : null
}

export function nonprofitTaxSteps(s: NonprofitTaxProgressState): NonprofitTaxStep[] {
  const check = s.verification
  const confirmed = s.assessment?.status === 'confirmed'
  const problem = s.filing?.problem ?? null
  const refused = (check?.assessment.length ?? 0) > 0
  // V uzavřeném období se vlastní změny už potvrdit nedají, platí revize.
  const ownChanges = confirmed && !s.locked && s.draft !== null && s.draft !== 'none' && !s.draft.unchangedSinceRevision
  // Kroky 2–6 potvrzené revize platí i pro kolegu bez konceptu a čtenáře; vlastní změny a odmítnutá revize jdou podle konceptu.
  const covered = confirmed && !ownChanges && !refused && !problem
  const part = note('partOfRevision', { revision: s.assessment?.revision ?? 0 })
  const raw = (key: NonprofitTaxStepKey, state: Raw['state'], extra: { note?: NonprofitTaxStepNote | null; action?: NonprofitTaxStepAction | null; allowed?: boolean; who?: NonprofitTaxStepRight } = {}): Raw =>
    ({ key, state, note: extra.note ?? null, action: extra.action ?? null, allowed: extra.allowed ?? s.canManage, who: extra.who ?? 'close' })

  function profile(): Raw {
    if (problem?.step === 'profile') return raw('profile', 'open', { note: { text: problem.text }, action: 'profile' })
    if (check?.profile.length) return raw('profile', 'open', { note: texts(check.profile), action: 'profile' })
    if (s.profile === null) return raw('profile', 'unknown', { action: 'profile', allowed: true })
    if (s.profile === 'outdated') return raw('profile', 'unknown', { allowed: true, note: note('profile.outdated') })
    if (s.profile === 'confirmed') return raw('profile', 'done')
    return raw('profile', 'open', { note: note('profile.' + s.profile), action: 'profile' })
  }
  function dimensions(): Raw {
    const extra = { action: 'findings', allowed: s.canClassify, who: 'classify' } as const
    if (problem?.step === 'dimensions') return raw('dimensions', 'open', { ...extra, note: { text: problem.text } })
    if (check?.dimensions.length) return raw('dimensions', 'open', { ...extra, note: texts(check.dimensions) })
    // V uzavřeném období platí potvrzená revize; dnešní počet jde podle nejnovějších pravidel a nic na něm nezmění.
    if (s.findings === null || (s.locked && covered)) return covered ? raw('dimensions', 'done', { note: part }) : raw('dimensions', 'unknown', { ...extra, allowed: true })
    if (s.findings > 0) return raw('dimensions', 'open', { ...extra, note: note('findings', { count: s.findings }, s.findings) })
    return raw('dimensions', 'done', { note: covered ? part : null })
  }
  const issue = s.draft !== null && s.draft !== 'none' ? s.draft.issue : null
  const draftReady = s.draft !== null && s.draft !== 'none' && issue === null
  function draft(): Raw {
    if (covered) return raw('draft', 'done', { note: part })
    if (s.draft === null) return raw('draft', 'unknown')
    if (s.draft === 'none') return raw('draft', 'open', { action: 'openDraft' })
    return issue === null ? raw('draft', 'done') : raw('draft', 'open', { note: note('draft.' + issue), action: DRAFT_ACTIONS[issue] })
  }
  /** Druhy činnosti a rozhodnutí ze souhrnu skupin: jen úplný souhrn smí říct „hotovo“ nebo X z N. */
  function counted(key: 'activities' | 'decisions'): Raw {
    if (covered) return raw(key, 'done', { note: part })
    if (!draftReady) return raw(key, s.draft === null ? 'unknown' : 'open')
    if (s.groups.state !== 'complete') {
      return raw(key, 'unknown', { note: s.groups.state === 'none' ? null : note('groups.' + s.groups.state),
        action: s.groups.state === 'loading' || key === 'activities' ? null : 'count' })
    }
    if (key === 'activities') {
      const missing = s.groups.missingKinds
      return missing > 0 ? raw(key, 'open', { note: note('missingKinds', { count: missing }, missing), action: 'activities' }) : raw(key, 'done')
    }
    const progress = note('decided', { decided: s.groups.decided, rows: s.groups.rows })
    return s.groups.decided >= s.groups.rows ? raw(key, 'done', { note: progress }) : raw(key, 'open', { note: progress, action: 'decisions' })
  }
  function preview(): Raw {
    if (covered) return raw('preview', 'done', { note: part })
    if (s.preview && draftReady) return raw('preview', 'done')
    return raw('preview', s.draft === null ? 'unknown' : 'open', { action: 'preview' })
  }
  function assessment(): Raw {
    const a = s.assessment
    const onDppo = s.page === 'dppo'
    const next = onDppo ? 'continueAssessment' : 'confirm'
    if (a === null) return raw('assessment', 'unknown', { action: onDppo ? next : null, allowed: true })
    if (a.status === null) return raw('assessment', 'open', { action: next })
    if (a.status === 'withdrawn') return raw('assessment', 'open', { note: note('assessment.withdrawn'), action: next })
    if (onDppo) {
      if (problem?.step === 'assessment') return raw('assessment', 'open', { note: { text: problem.text }, action: next })
      return problem ? raw('assessment', 'unknown', { note: note('assessment.checkFindings') })
        : raw('assessment', 'done', { note: note('assessment.confirmed', { revision: a.revision }) })
    }
    if (a.conversionRequired) return raw('assessment', 'open', { note: note('assessment.conversion'), action: 'convert' })
    // Ověření spustí i čtenář: kontrola jen čte.
    const verify = { action: 'verify', allowed: true } as const
    // V uzavřeném období potvrdit nejde, ale důvod i nové ověření zůstanou.
    if (refused) return raw('assessment', 'open', { note: texts(check!.assessment), ...(s.locked ? verify : { action: 'confirm' as const }) })
    if (ownChanges && s.preview && draftReady) return raw('assessment', 'open', { note: note('assessment.ownChanges'), action: 'confirm' })
    if (check) {
      // Nález u podkladů nebo profilu není potvrzení aktuálnosti revize.
      const clean = !check.dimensions.length && !check.profile.length
      return clean ? raw('assessment', 'done', { ...verify, note: note(ownChanges ? 'assessment.verifiedOwnChanges' : 'assessment.verified', { time: check.at }) })
        : raw('assessment', 'unknown', { ...verify, note: note('assessment.checkFindings') })
    }
    if (a.sameSources === false && !s.locked) return raw('assessment', 'unknown', { ...verify, note: note('assessment.sourcesChanged') })
    return raw('assessment', 'done', { ...verify,
      note: note(ownChanges ? 'assessment.ownChanges' : a.sameSources ? 'assessment.sourcesSame' : 'assessment.unverified') })
  }
  function blockNote(block: { message: string | null }): NonprofitTaxStepNote {
    return block.message ? { text: block.message } : note('return.unsupported')
  }
  function readinessNote(checked: boolean): NonprofitTaxStepNote {
    return note(checked ? 'acceptance.readinessFailed' : 'acceptance.afterReadiness')
  }
  function acceptance(): Raw {
    // Akceptace se vede k formuláři; bez něj by se ukázala ta, která patří staršímu.
    if (s.returnBlock) return raw('acceptance', 'unavailable', { note: blockNote(s.returnBlock) })
    const a = s.acceptance
    if (a === null) return raw('acceptance', 'unknown', { action: 'acceptance', allowed: true })
    if (a.accepted && !a.stale) return raw('acceptance', 'done')
    // Karta akceptaci pustí až s ověřeným výpočtem.
    if (s.filing && !s.filing.calculationReady) return raw('acceptance', 'open', { note: readinessNote(s.filing.checked), action: s.filing.checked ? 'readinessIssues' : 'readiness', allowed: true })
    // Přiznání stojí na něčem jiném: akceptace by nic neodemkla, na řadě je důvod u kroku přiznání.
    if (s.filing && !s.filing.acceptanceHelps) return raw('acceptance', 'unavailable', { note: note('acceptance.blockedElsewhere') })
    return raw('acceptance', 'open', { note: a.stale ? note('acceptance.stale') : s.filing ? null : note('acceptance.afterReadiness'), action: 'acceptance', allowed: a.canChange, who: 'admin' })
  }
  function filing(): Raw {
    const f = s.filing
    const reader = { allowed: s.canReadReports, who: 'reports' } as const
    if (s.returnBlock) return raw('return', 'unavailable', { note: blockNote(s.returnBlock) })
    if (f === null) return raw('return', 'unknown', { ...reader, action: s.page === 'dppo' ? null : 'filing' })
    if (!f.checked) return raw('return', 'unknown', { action: 'readiness', allowed: true })
    // Důvod neúspěšného ověření ukazuje karta připravenosti, ne karta přiznání.
    if (!f.calculationReady) return raw('return', 'open', { allowed: true, note: readinessNote(true), action: 'readinessIssues' })
    // Dokončení pozná stránka jen z načteného přiznání, operace serveru ho nerozlišují.
    if (f.finalized) return raw('return', 'done', { note: note('return.final') })
    // Jiný důvod než chybějící akceptace stojí na kartě Přiznání a vidí ho i role bez výkazů.
    if (!f.ready && !f.acceptanceHelps) return raw('return', 'open', { action: 'filing', allowed: true })
    // Bez práva číst výkazy se přiznání nenačte: s platnou akceptací může být i dokončené.
    if (!s.canReadReports && s.acceptance?.accepted && !s.acceptance.stale) return raw('return', 'unknown', { ...reader, action: 'filing' })
    // Připravené přiznání ještě hotové není: zbývá ho dokončit a podat.
    // Dokončení přiznání má vlastní právo, zápis výkazů nestačí.
    if (f.ready && s.canReadReports && !s.canFinalizeReturn) return raw('return', 'ready', { allowed: false, who: 'finalize', note: note('return.ready') })
    return raw('return', f.ready ? 'ready' : 'open', { ...reader, action: 'filing', note: f.ready ? note('return.ready') : null })
  }

  // DPPO bez potvrzeného posouzení neví nic o konceptu: kroky 2–6 jsou sbalené v posouzení.
  const collapsed = s.page === 'dppo' && !confirmed
  const steps = collapsed ? [profile(), assessment(), acceptance(), filing()]
    : [profile(), dimensions(), draft(), counted('activities'), counted('decisions'), preview(), assessment(), acceptance(), filing()]

  let blocked = false
  // Uzavřené období nepustí ani profil a podklady; co na takovém kroku stojí, už také udělat nejde.
  let closed = false
  const offeredActions = new Set<NonprofitTaxStepAction>()
  return steps.map(step => {
    const convert = step.action === 'convert'
    // Převod staršího formátu server v uzavřeném období pustí. Neznámý koncept čtenáře v něm už také nic nezmění.
    const locked = s.locked && !convert && (step.state === 'open' ? closed || (step.key !== 'acceptance' && step.key !== 'return')
      : step.state === 'unknown' && DRAFT_STEPS.has(step.key) && s.assessment !== null && !confirmed)
    if (locked && step.state === 'open') closed = true
    const reason = step.note !== null && 'text' in step.note
    let status: NonprofitTaxStepStatus
    if (locked) status = 'unavailable'
    // Připravené přiznání nepředběhne dřívější krok, který se mezitím znovu otevřel.
    else if (step.state === 'ready') status = blocked ? 'waiting' : 'ready'
    else if (step.state !== 'open') status = step.state
    else status = blocked ? 'waiting' : 'todo'
    if (step.state === 'open' && !locked) blocked = true
    const offered = status === 'todo' || status === 'unknown' || status === 'ready' || step.action === 'verify'
    // Stejnou akci nabídne jen první krok, který ji potřebuje.
    const action = offered && step.allowed && step.action && !offeredActions.has(step.action) ? step.action : null
    if (action) offeredActions.add(action)
    return { key: step.key, status, note: locked && !reason ? note(step.key === 'assessment' && s.assessment?.status === 'withdrawn' ? 'lockedWithdrawn' : 'locked') : step.state === 'ready' && status === 'waiting' ? null : step.note,
      action,
      who: (status === 'todo' || status === 'ready' || status === 'waiting' || (status === 'unknown' && step.key === 'return')) && !step.allowed ? step.who : null }
  })
}

/** Kam vede klik na krok; null = pro krok teď na žádné stránce místo není a řádek nejde otevřít. */
export function nonprofitTaxStepPlace(key: NonprofitTaxStepKey, s: Pick<NonprofitTaxProgressState, 'page' | 'draft' | 'assessment'>): NonprofitTaxStepPlace | null {
  if (key === 'profile') return 'profile'
  if (key === 'acceptance' || key === 'return') return 'filing'
  if (s.page === 'dppo') return 'assessment'
  if (key === 'dimensions') return 'sources'
  const drafted = s.draft !== null && s.draft !== 'none'
  // První potvrzení je pod náhledem, historie bez revize nic neukáže.
  if (key === 'assessment') return s.assessment?.status ? 'history' : drafted ? 'preview' : null
  return drafted ? key : null
}

/** Krok pro sbalený box na telefonu: první k udělání, jinak první neověřený nebo nedostupný, jinak poslední. */
export function currentStepIndex(steps: readonly Pick<NonprofitTaxStep, 'status'>[]): number {
  const todo = steps.findIndex(step => step.status === 'todo' || step.status === 'ready')
  if (todo >= 0) return todo
  const pending = steps.findIndex(step => step.status !== 'done')
  return pending >= 0 ? pending : steps.length - 1
}

/** Kódy kontroly podle kroku; vše ostatní (i kódy řádků podkladu a neznámé kódy) patří k podkladům. */
export function verificationStep(code: string): 'dimensions' | 'profile' | 'assessment' | 'mixed' {
  if (code === 'mixed_framework') return 'mixed'
  if (code === 'legal_profile_unavailable') return 'profile'
  return code.startsWith('assessment_') || code === 'svj_income_unclassified' ? 'assessment' : 'dimensions'
}
