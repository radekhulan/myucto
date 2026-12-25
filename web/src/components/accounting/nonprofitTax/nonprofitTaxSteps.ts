import type { J6HistoryHead } from '@/api/nonprofitTaxJ6Types'

/**
 * Kroky boxu „Postup“ daňového posouzení a DPPO 504 (#402 bod 7). Čistá funkce: stránky dodají stav, který už mají načtený,
 * a dostanou kódy stavů, poznámek a akcí (texty skládá NonprofitTaxProgress). Co stránka neví, je `unknown`, nikdy `done`.
 */
export type NonprofitTaxStepKey = 'profile' | 'dimensions' | 'draft' | 'activities' | 'decisions' | 'preview' | 'assessment' | 'readiness' | 'reduction' | 'savings' | 'acceptance' | 'return'
/** `todo` = udělat teď (nejvýš jeden krok), `ready` = připraveno k dokončení (jen přiznání), `waiting` = čeká na dřívější krok, `optional` = nic neblokuje. */
export type NonprofitTaxStepStatus = 'done' | 'todo' | 'ready' | 'waiting' | 'optional' | 'unknown' | 'unavailable'
/** Místo kroku na stránce daňového posouzení. */
export type NonprofitTaxStepPlace = 'sources' | 'draft' | 'activities' | 'decisions' | 'preview' | 'history'
/** Kroky stránky DPPO; každý tam má svůj panel. */
export const NONPROFIT_DPPO_STEPS = ['profile', 'assessment', 'readiness', 'reduction', 'savings', 'acceptance', 'return'] as const satisfies readonly NonprofitTaxStepKey[]
export type NonprofitDppoStepKey = typeof NONPROFIT_DPPO_STEPS[number]
export type NonprofitTaxStepAction = 'profile' | 'findings' | 'openDraft' | 'restore' | 'proposals' | 'activities' | 'decisions' | 'count' | 'preview'
  | 'confirm' | 'history' | 'priorYear' | 'verify' | 'readiness' | 'acceptance' | 'filing'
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
  /** Odkaz odjinud nebo změna profilu od načtení říká, že revize nemusí platit: do ověření není hotová, i když podklady období sedí. */
  rejected?: boolean
  /** Podle serveru postavení revize nesouhlasí s dnešním právním profilem; nesoulad vlastního konceptu to neznamená. null = server neví, tedy neověřeno. */
  profileConflict: boolean | null
  /** Ruční posouzení: pro uzávěrku platí, DPPO 504 ho nepřevezme. */
  manual?: boolean
}
/** Výsledek kontroly „Ověřit aktuálnost“ (`checks/nonprofit_tax_assessment`), už rozdělený podle kroků. */
export interface NonprofitTaxVerification {
  /** Čas ověření k zobrazení. */
  at: string
  dimensions: string[]
  profile: string[]
  assessment: string[]
  warnings: string[]
  /** Změnil se dřívější rok, na který posouzení navazuje: nejdřív se odvolává, znovu se potvrdí až po opravených letech. */
  withdrawFirst?: boolean
}
export interface NonprofitTaxProgressState {
  page: 'assessment' | 'dppo'
  /** Podklady se změnily jinde a stránka je ještě neobnovila: stav žádného kroku teď neplatí. */
  outdated?: boolean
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
  /** Jen stránka DPPO: `problem` = krok, u kterého ověření připravenosti selhalo; hlášku serveru nese tabulka připravenosti, seznam kroků jen krátkou poznámku. `savings` = krok použití úspory se ukazuje. */
  filing: { checked: boolean; /** Výpočet přiznání se po ověření nenačetl, ověřuje se znovu. */ reload: boolean; calculationReady: boolean; ready: boolean; /** Přiznání je dokončené; bez načteného přiznání false. */ finalized: boolean; /** Přiznání neblokuje jiný důvod než chybějící akceptace. */ acceptanceHelps: boolean; /** Uložené snížení základu daně k zobrazení; prázdné = žádné, null = přiznání se zatím nenačetlo. */ reduction: string | null; savings: boolean; /** Úspory se nenačetly. */ savingsFailed?: boolean; /** Použitá úspora a prázdný nebo zbývající zůstatek k zobrazení; null = nic se nepoužilo. */ savingsUsed: { used: string; remaining: string } | null; problem: 'profile' | 'dimensions' | 'assessment' | 'readiness' | null } | null
  verification: NonprofitTaxVerification | null
  /** Dřívější roky, kvůli kterým se posouzení odvolalo: dokud se nevyřeší, server náhled ani potvrzení nepustí. */
  priorYears?: string | null
}

/** Stav posouzení z hlavy historie; jediný převod pro stránku posouzení i DPPO, stránky k němu jen přidávají, co vědí navíc. */
export function nonprofitTaxAssessmentState(head: J6HistoryHead): NonprofitTaxAssessmentState {
  return { revision: head.revision_no, status: head.status, conversionRequired: false, sameSources: null,
    profileConflict: head.legal_status.conflict, manual: head.legal_status.manual }
}
/**
 * Dá se potvrzené revizi věřit? Společné pravidlo obou stránek: `valid` jen při shodě, kterou doložil server
 * (`proven` = novější ověření, které ji posoudilo), všechno ostatní znamená, že krok není hotový.
 */
export function revisionStanding(a: NonprofitTaxAssessmentState, proven: boolean): 'valid' | 'conflict' | 'doubted' | 'unknown' {
  if (proven) return 'valid'
  if (a.profileConflict === true) return 'conflict'
  if (a.rejected) return 'doubted'
  return a.profileConflict === false ? 'valid' : 'unknown'
}
const STANDING_NOTES = { conflict: 'assessment.profileConflict', doubted: 'assessment.rejected', unknown: 'assessment.unverified' } as const
/** V uzavřeném období posouzení znovu potvrdit nejde, poznámka k tomu proto nevyzývá. */
const CONFLICT_LOCKED = 'assessment.profileConflictLocked'

type Raw = Omit<NonprofitTaxStep, 'status' | 'action'> & { state: 'done' | 'ready' | 'open' | 'optional' | 'unknown' | 'unavailable'; action: NonprofitTaxStepAction | null; allowed: boolean }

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
  // Změna dřívějšího roku podklady tohoto období nemění: koncept ani rozhodnutí se kvůli ní nedělají znovu.
  const withdrawFirst = confirmed && !s.locked && check?.withdrawFirst === true
  // Přednost má ověření, které shodu posoudilo (s nálezem u profilu ji server neposuzuje).
  const proven = check ? !check.profile.length : s.filing?.calculationReady === true
  const standing = confirmed ? revisionStanding(s.assessment!, proven) : 'valid'
  const covered = confirmed && (withdrawFirst || !ownChanges && !refused && (s.locked || standing !== 'conflict'))
  // Ověření připravenosti by ruční posouzení vždy odmítlo a poslalo zpátky na posouzení, které je v pořádku.
  const manual = confirmed && s.assessment?.manual === true
  const part = note('partOfRevision', { revision: s.assessment?.revision ?? 0 })
  const raw = (key: NonprofitTaxStepKey, state: Raw['state'], extra: { note?: NonprofitTaxStepNote | null; action?: NonprofitTaxStepAction | null; allowed?: boolean; who?: NonprofitTaxStepRight } = {}): Raw =>
    ({ key, state, note: extra.note ?? null, action: extra.action ?? null, allowed: extra.allowed ?? s.canManage, who: extra.who ?? 'close' })

  function profile(): Raw {
    if (problem === 'profile') return raw('profile', 'open', { note: note(s.profile === 'missing' || s.profile === 'unavailable' ? 'profile.' + s.profile : 'problem'), action: 'profile' })
    if (check?.profile.length) return raw('profile', 'open', { note: texts(check.profile), action: 'profile' })
    if (s.profile === null) return raw('profile', 'unknown', { action: 'profile', allowed: true })
    if (s.profile === 'outdated') return raw('profile', 'unknown', { allowed: true, note: note('profile.outdated') })
    if (s.profile === 'confirmed') return raw('profile', 'done')
    return raw('profile', 'open', { note: note('profile.' + s.profile), action: 'profile' })
  }
  function dimensions(): Raw {
    const extra = { action: 'findings', allowed: s.canClassify, who: 'classify' } as const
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
    if (s.priorYears && s.assessment?.status === 'withdrawn' && !s.locked) return raw('preview', 'open', { note: note('priorYears', { years: s.priorYears }), action: 'priorYear', allowed: true })
    return raw('preview', s.draft === null ? 'unknown' : 'open', { action: 'preview' })
  }
  function assessment(): Raw {
    const a = s.assessment
    if (a?.status === null) return raw('assessment', 'open', { action: 'confirm' })
    if (a?.status === 'withdrawn') return raw('assessment', 'open', { note: note('assessment.withdrawn'), action: 'confirm' })
    // Členění řádků se na DPPO řeší v kroku posouzení, ale stačí na něj právo zápisu v účetnictví.
    if (problem === 'dimensions') return raw('assessment', 'open', { note: note('problem'), allowed: s.canClassify, who: 'classify' })
    if (problem === 'assessment') return raw('assessment', 'open', { note: note('problem') })
    if (a === null) return raw('assessment', 'unknown', { allowed: true })
    if (s.page === 'dppo') {
      if (problem === 'profile') return raw('assessment', 'unknown', { note: note('assessment.checkFindings') })
      if (standing !== 'valid') return raw('assessment', standing === 'unknown' ? 'unknown' : 'open', { note: note(standing === 'conflict' && s.locked ? CONFLICT_LOCKED : STANDING_NOTES[standing]) })
      return raw('assessment', 'done', { note: note('assessment.confirmed', { revision: a.revision }) })
    }
    if (a.conversionRequired) return raw('assessment', 'open', { note: note('assessment.conversion'), action: 'history' })
    // Ověření spustí i čtenář: kontrola jen čte.
    const verify = { action: 'verify', allowed: true } as const
    // V uzavřeném období potvrdit nejde, ale důvod i nové ověření zůstanou.
    if (refused) return raw('assessment', 'open', { note: texts(check!.assessment), ...(s.locked ? verify : { action: withdrawFirst ? 'history' as const : 'confirm' as const }) })
    if (ownChanges && s.preview && draftReady) return raw('assessment', 'open', { note: note('assessment.ownChanges'), action: 'confirm' })
    // Připravený náhled výše má přednost: server ho nad neplatnými podklady nevydá. Uzavřené období další kroky neblokuje.
    if (!check && standing !== 'valid') return raw('assessment', standing === 'unknown' || (s.locked && standing !== 'conflict') ? 'unknown' : 'open', { ...verify, note: note(standing === 'conflict' && s.locked ? CONFLICT_LOCKED : STANDING_NOTES[standing]) })
    if (check) {
      // Nález u podkladů nebo profilu není potvrzení aktuálnosti revize.
      const clean = !check.dimensions.length && !check.profile.length
      return clean ? raw('assessment', 'done', { ...verify, note: note(ownChanges ? 'assessment.verifiedOwnChanges' : 'assessment.verified', { time: check.at }) })
        : raw('assessment', 'unknown', { ...verify, note: note('assessment.checkFindings') })
    }
    // V uzavřeném období platí i revize podle starších pravidel, jejíž otisk s dnešním nesedí nikdy.
    if (a.sameSources === false && !s.locked) return raw('assessment', 'unknown', { ...verify, note: note('assessment.sourcesChanged') })
    return raw('assessment', 'done', { ...verify,
      note: note(ownChanges ? 'assessment.ownChanges' : a.sameSources ? 'assessment.sourcesSame' : 'assessment.unverified') })
  }
  function blockNote(block: { message: string | null }): NonprofitTaxStepNote {
    // Na DPPO celou hlášku ukazují panely; v seznamu by se opakovala u čtyř kroků.
    return !block.message ? note('return.unsupported') : s.page === 'dppo' ? note('return.unavailable') : { text: block.message }
  }
  /** Ověření jen čte, spustí ho každá role. */
  function readiness(): Raw {
    const f = s.filing
    if (s.returnBlock?.message) return raw('readiness', 'unavailable', { note: blockNote(s.returnBlock) })
    if (manual) return raw('readiness', 'unavailable', { note: note('assessment.manual') })
    if (f?.calculationReady) return raw('readiness', 'done')
    // Co se v uzavřeném období nedá opravit, na tom neprojde ani ověření.
    if (s.locked && (s.profile === 'missing' || (problem && problem !== 'readiness'))) return raw('readiness', 'unavailable', { note: note('locked') })
    return raw('readiness', 'open', { allowed: true, note: f?.reload ? note('readinessReload') : f?.checked ? note('readinessFailed') : null })
  }
  function reduction(): Raw {
    if (s.returnBlock?.message) return raw('reduction', 'unavailable', { note: blockNote(s.returnBlock) })
    // Uložené snížení nese přiznání a to se načte až s ověřením připravenosti.
    if (s.filing?.reduction === null) return raw('reduction', 'unknown', { allowed: true })
    return s.filing?.reduction ? raw('reduction', 'done', { note: { text: s.filing.reduction } }) : raw('reduction', 'optional')
  }
  function savings(): Raw {
    if (s.filing?.savingsFailed) return raw('savings', 'unknown', { allowed: true })
    const used = s.filing?.savingsUsed
    if (!used) return raw('savings', 'optional')
    return used.remaining ? raw('savings', 'optional', { note: note('savings.partly', used) }) : raw('savings', 'done', { note: note('savings.used', { used: used.used }) })
  }
  function acceptance(): Raw {
    // Akceptace se vede k formuláři; bez něj by se ukázala ta, která patří staršímu.
    if (s.returnBlock) return raw('acceptance', 'unavailable', { note: blockNote(s.returnBlock) })
    if (manual) return raw('acceptance', 'unavailable', { note: note('assessment.manual') })
    const a = s.acceptance
    // Výpočet na akceptaci čeká, ale její stav se nenačetl: náprava je v tomto kroku.
    if (a === null && s.filing?.calculationReady && s.filing.acceptanceHelps && !s.filing.ready) return raw('acceptance', 'open', { note: note('acceptance.loadFailed'), action: 'acceptance', allowed: true })
    if (a === null) return raw('acceptance', 'unknown', { action: 'acceptance', allowed: true })
    if (a.accepted && !a.stale) return raw('acceptance', 'done')
    // Akceptovat jde až ověřený výpočet; proč ověření neprošlo, říká jeho krok.
    if (s.filing && !s.filing.calculationReady) return raw('acceptance', 'open', { allowed: true })
    // Přiznání stojí na něčem jiném: akceptace by nic neodemkla, na řadě je důvod u kroku přiznání.
    if (s.filing && !s.filing.acceptanceHelps) return raw('acceptance', 'unavailable', { note: note('acceptance.blockedElsewhere') })
    // Posouzení o ověření neví: akceptovat jde až po něm a ověřit smí každá role.
    if (!s.filing) return raw('acceptance', 'open', { note: note(a.stale ? 'acceptance.staleAfterReadiness' : 'acceptance.afterReadiness'), action: 'readiness', allowed: true })
    return raw('acceptance', 'open', { note: a.stale ? note('acceptance.stale') : null, action: 'acceptance', allowed: a.canChange, who: 'admin' })
  }
  function filing(): Raw {
    const f = s.filing
    const reader = { allowed: s.canReadReports, who: 'reports' } as const
    if (s.returnBlock) return raw('return', 'unavailable', { note: blockNote(s.returnBlock) })
    if (manual) return raw('return', 'unavailable', { note: note('assessment.manual') })
    if (f === null) return raw('return', 'unknown', { ...reader, action: 'filing' })
    if (!f.checked) return raw('return', 'unknown', { allowed: true })
    if (!f.calculationReady) return raw('return', 'open', { allowed: true })
    // Dokončení pozná stránka jen z načteného přiznání, operace serveru ho nerozlišují.
    if (f.finalized) return raw('return', 'done', { note: note('return.final') })
    // Jiný důvod než chybějící akceptace stojí v panelu Přiznání a vidí ho i role bez výkazů.
    if (!f.ready && !f.acceptanceHelps) return raw('return', 'open', { action: 'filing', allowed: true })
    // Bez práva číst výkazy se přiznání nenačte: s platnou akceptací může být i dokončené.
    if (!s.canReadReports && s.acceptance?.accepted && !s.acceptance.stale) return raw('return', 'unknown', { ...reader, action: 'filing' })
    // Připravené přiznání ještě hotové není: zbývá ho dokončit a podat.
    // Dokončení přiznání má vlastní právo, zápis výkazů nestačí.
    if (f.ready && s.canReadReports && !s.canFinalizeReturn) return raw('return', 'ready', { allowed: false, who: 'finalize', note: note('return.ready') })
    return raw('return', f.ready ? 'ready' : 'open', { ...reader, action: 'filing', note: f.ready ? note('return.ready') : null })
  }

  // Kroky konceptu má daňové posouzení na své stránce, DPPO ho ukazuje jako jeden krok.
  const steps = s.page === 'dppo'
    ? [profile(), assessment(), readiness(), reduction(), ...(s.filing?.savings ? [savings()] : []), acceptance(), filing()]
    : [profile(), dimensions(), draft(), counted('activities'), counted('decisions'), preview(), assessment(), acceptance(), filing()]

  let blocked = false
  // Uzavřené období nepustí ani profil a podklady; co na takovém kroku stojí, už také udělat nejde.
  let closed = false
  const offeredActions = new Set<NonprofitTaxStepAction>()
  if (s.outdated) return steps.map(({ key }) => ({ key, status: 'unknown', note: null, action: null, who: null }))
  // Období, které nejde spočítat: žádný krok DPPO na tom nic nezmění.
  const pointless = s.page === 'dppo' && s.returnBlock?.message ? blockNote(s.returnBlock) : null
  return steps.map(step => {
    if (pointless && step.state === 'open') return { key: step.key, status: 'unavailable', note: pointless, action: null, who: null }
    const convert = step.note !== null && 'code' in step.note && step.note.code === 'assessment.conversion'
    // Převod staršího formátu server v uzavřeném období pustí. Neznámý koncept čtenáře v něm už také nic nezmění.
    const locked = s.locked && !convert && (step.state === 'open' ? closed || (!['readiness', 'acceptance', 'return'].includes(step.key))
      : step.state === 'unknown' && DRAFT_STEPS.has(step.key) && s.assessment !== null && !confirmed)
    if (locked && step.state === 'open') closed = true
    const reason = step.note !== null && ('text' in step.note || step.note.code === 'problem' || step.note.code === CONFLICT_LOCKED)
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

/** Kam vede klik na krok na stránce daňového posouzení; null = teď tam místo nemá a řádek nejde otevřít. */
export function nonprofitTaxStepPlace(key: NonprofitTaxStepKey, s: Pick<NonprofitTaxProgressState, 'draft' | 'assessment'>): NonprofitTaxStepPlace | null {
  if (key === 'dimensions') return 'sources'
  const drafted = s.draft !== null && s.draft !== 'none'
  // První potvrzení je pod náhledem, historie bez revize nic neukáže.
  if (key === 'assessment') return s.assessment?.status ? 'history' : drafted ? 'preview' : null
  return drafted && (key === 'draft' || key === 'activities' || key === 'decisions' || key === 'preview') ? key : null
}

/** Krok na řadě (vybraný po otevření, na telefonu v nadpisu sbaleného boxu): první k udělání, jinak první neověřený nebo nedostupný, jinak poslední. */
export function currentStepIndex(steps: readonly (Pick<NonprofitTaxStep, 'status'> & { key?: NonprofitTaxStepKey })[]): number {
  const todo = steps.findIndex(step => step.status === 'todo' || step.status === 'ready')
  if (todo >= 0) return todo
  // Snížení je nepovinné, i když se ještě neví, jestli je nějaké uložené.
  const pending = steps.findIndex(step => step.status !== 'done' && step.status !== 'optional' && step.key !== 'reduction')
  return pending >= 0 ? pending : steps.length - 1
}

/** Kódy kontroly podle kroku; vše ostatní (i kódy řádků podkladu a neznámé kódy) patří k podkladům. */
export function verificationStep(code: string): 'dimensions' | 'profile' | 'assessment' | 'mixed' {
  if (code === 'mixed_framework') return 'mixed'
  if (code === 'legal_profile_unavailable') return 'profile'
  return code.startsWith('assessment_') || code === 'svj_income_unclassified' ? 'assessment' : 'dimensions'
}

/** Kontrola `nonprofit_tax_assessment` odmítla samotné posouzení. Jeho stránka to sama nepozná, odkaz na ni proto nese `verify=1`. */
export function assessmentCheckRefused(value: unknown): boolean {
  const v = value as { applicable?: boolean; complete?: boolean; findings?: { code?: unknown }[] } | null
  return !!v && v.applicable !== false && !v.complete && Array.isArray(v.findings) && v.findings.some(f => verificationStep(String(f?.code)) === 'assessment')
}
