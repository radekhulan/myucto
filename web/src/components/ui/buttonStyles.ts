/**
 * Sdílené styly akčních tlačítek — jednotný koncept UI (viz AGENTS.md §Frontend).
 *
 * Každá akce má ikonu + sémantickou barvu dle smyslu:
 *   primary = hlavní krok stránky · success = potvrzení/úhrada/vystavení
 *   warning = upomínka/admin zásah · danger = destrukce · neutral = utility
 *   accent  = doplňkové zvýraznění
 *
 * ActionBar (detailové stránky) i samostatná tlačítka mimo něj čerpají odsud —
 * žádná ad-hoc tlačítka bez ikony a sémantické barvy. Plná (FILLED) je typicky
 * jen 1 primární akce stránky; ostatní OUTLINE; utility/destrukce v „…" menu.
 */
export type ActionVariant = 'primary' | 'success' | 'warning' | 'danger' | 'neutral' | 'accent'

/*
 * `transition-all` + `active:translate-y-px`: tlačítko musí na stisk reagovat,
 * jinak působí jako obrázek. Posun o pixel dolů je nejlevnější „tactile" signál
 * a nepotřebuje žádný stav v JS.
 */
export const BTN_BASE =
  'cursor-pointer px-3 h-9 text-sm font-medium rounded-md inline-flex items-center gap-1.5 whitespace-nowrap ' +
  'transition-all duration-150 active:translate-y-px disabled:opacity-50 disabled:cursor-not-allowed ' +
  'disabled:active:translate-y-0 disabled:shadow-none'

/*
 * Plná tlačítka nesou stín: bez něj splývají s plochou karty a hlavní akce
 * stránky nemá žádnou převahu nad ostatními. Stín je v brand indigu (viz
 * --shadow-* v main.css), takže sedí do palety a nešpiní barvu tlačítka.
 */
export const FILLED: Record<ActionVariant, string> = {
  primary: 'bg-primary-600 hover:bg-primary-700 text-white shadow-sm hover:shadow-md',
  success: 'bg-success-600 hover:bg-success-700 text-white shadow-sm hover:shadow-md',
  warning: 'bg-warning-500 hover:bg-warning-600 text-white shadow-sm hover:shadow-md',
  danger:  'bg-danger-600 hover:bg-danger-700 text-white shadow-sm hover:shadow-md',
  neutral: 'bg-neutral-700 hover:bg-neutral-800 text-white shadow-sm hover:shadow-md',
  accent:  'bg-accent-600 hover:bg-accent-700 text-white shadow-sm hover:shadow-md',
}

/*
 * Outline varianty dostávají na hover sytější okraj — samotná změna pozadí
 * na -50 tintu je v dark módu skoro neviditelná a tlačítko působilo mrtvě.
 */
export const OUTLINE: Record<ActionVariant, string> = {
  primary: 'border border-primary-500/40 text-primary-700 hover:bg-primary-50 hover:border-primary-500/70',
  success: 'border border-success-500/50 text-success-600 hover:bg-success-50 hover:border-success-500/80',
  warning: 'border border-warning-500/50 text-warning-600 hover:bg-warning-50 hover:border-warning-500/80',
  danger:  'border border-danger-500/50 text-danger-500 hover:bg-danger-50 hover:border-danger-500/80',
  neutral: 'border border-neutral-300 text-neutral-700 hover:bg-neutral-50 hover:border-neutral-400',
  accent:  'border border-accent-500/40 text-accent-700 hover:bg-accent-50 hover:border-accent-500/70',
}

/*
 * Plné tlačítko uvnitř INVERTED CHROME — patička, topbar a postranní menu, tedy
 * všechno, co nese `.nav-inverted` (viz main.css).
 *
 * Proč vlastní varianta a ne `FILLED.primary`: `.nav-inverted` nepřebarvuje prvky,
 * ale přepisuje HODNOTY tokenů. `bg-primary-600` tam proto není sytá indigová, ale
 * světlá levandule (#A493EA v light, #9585D8 v dark) — a `text-white` na ní vychází
 * 2,6:1, tedy hluboko pod WCAG AA. V tmavém režimu navíc plná plocha na skoro černé
 * liště září a přebije okolní decentní ikonky a šedý text.
 *
 * Řešení drží obojí:
 *   light — plocha zůstává plná (vzhled beze změny), jen inkoust je `text-surface`
 *           (deep indigo): 6,0:1 v klidu, 9,1:1 na hover.
 *   dark  — plocha se tlumí na tint `primary-600/25` s prstýnkem; inkoust
 *           `text-primary-900` dává 8,9:1. Tlačítko pořád jasně vede: jeho text má
 *           proti liště 13,1:1, sousední odkazy jen 6,1:1.
 *
 * Zatím jen `primary`: ostatní sémantiky nemají v `.nav-inverted` dodefinované celé
 * škály (`text-danger-900` by spadlo na root a na tmavé ploše zmizelo), takže by se
 * jim kontrast musel ověřit zvlášť.
 */
export const CHROME_FILLED_PRIMARY =
  'bg-primary-600 text-surface shadow-sm hover:bg-primary-700 hover:shadow-md ' +
  'dark:bg-primary-600/25 dark:text-primary-900 dark:ring-1 dark:ring-primary-600/40 ' +
  'dark:shadow-none dark:hover:bg-primary-600/40 dark:hover:shadow-none'

export const MENU_ICON: Record<ActionVariant, string> = {
  primary: 'text-primary-600',
  success: 'text-success-600',
  warning: 'text-warning-600',
  danger:  'text-danger-600',
  neutral: 'text-neutral-400',
  accent:  'text-accent-600',
}

/** Hotové kompletní class stringy pro samostatná tlačítka mimo ActionBar. */
export function btnFilled(variant: ActionVariant = 'primary'): string {
  return `${BTN_BASE} ${FILLED[variant]}`
}
export function btnOutline(variant: ActionVariant = 'neutral'): string {
  return `${BTN_BASE} ${OUTLINE[variant]}`
}

/*
 * ─── Zašedlé tlačítko musí říct PROČ ────────────────────────────────────────
 *
 * Konvence platná pro celou aplikaci: kde je `:disabled` navázané na podmínku,
 * patří k němu i věta, která tu podmínku vysvětlí. Zašedlé tlačítko bez důvodu
 * je slepá ulička — uživatel vidí, že akce existuje, ale nemá jak zjistit, co
 * pro ni musí udělat, a zkouší klikat.
 *
 * V `ActionBar` to obstarává `ActionItem.disabledReason`. Pro samostatná
 * tlačítka mimo lištu je tady stejný pár:
 *
 *   <button :class="btnFilled('primary')" :disabled="!canPost"
 *     :title="disabledTitle(!canPost, reason)">…</button>
 *   <p v-if="reason" :class="BTN_DISABLED_NOTE">{{ reason }}</p>
 *
 * Obojí, ne jen tooltip: `title` se na dotykovém displeji nedá vyvolat vůbec a
 * u `disabled` prvku ho přeskočí i čtečka obrazovky. Text formulovat jako větu,
 * podle které se dá jednat („Nejdřív zaúčtujte revizi za toto období."),
 * ne jako „Akce není dostupná".
 */
export function disabledTitle(
  disabled: boolean | undefined,
  reason: string | null | undefined,
): string | undefined {
  return disabled && reason ? reason : undefined
}

/** Třídy viditelné věty „proč to nejde", která patří hned pod zašedlé tlačítko. */
export const BTN_DISABLED_NOTE = 'max-w-prose text-xs leading-snug text-warning-700'

// Kompaktní varianta (h-7, text-xs) pro husté řádky tabulek — akce v řádku výpisu
// transakcí apod., kde plná výška h-9 zabere moc místa.
export const BTN_SM_BASE =
  'cursor-pointer px-2 h-7 text-xs font-medium rounded-md inline-flex items-center gap-1 whitespace-nowrap ' +
  'transition-all duration-150 active:translate-y-px disabled:opacity-50 disabled:cursor-not-allowed ' +
  'disabled:active:translate-y-0 disabled:shadow-none'

export function btnFilledSm(variant: ActionVariant = 'primary'): string {
  return `${BTN_SM_BASE} ${FILLED[variant]}`
}
export function btnOutlineSm(variant: ActionVariant = 'neutral'): string {
  return `${BTN_SM_BASE} ${OUTLINE[variant]}`
}

/*
 * Varianta pro dvouslovné popisky v úzkém sloupci sestavy. `BTN_SM_BASE` má
 * pevnou výšku a `whitespace-nowrap`, takže buď roztáhne sloupec, nebo (když
 * si ad-hoc tlačítko nowrap odpustí) text přeteče mimo tlačítko a vypadá
 * zmáčknutě. Tady se text zalomit SMÍ: výška je jen minimální, řádkování těsné
 * a odsazení nahoře a dole větší, aby dva řádky drtily pohromadě jako celek.
 */
export const BTN_SM_WRAP_BASE =
  'cursor-pointer px-2.5 py-1.5 min-h-7 text-xs font-medium leading-tight rounded-md ' +
  'inline-flex items-center justify-center gap-1 text-center ' +
  'transition-all duration-150 active:translate-y-px disabled:opacity-50 disabled:cursor-not-allowed ' +
  'disabled:active:translate-y-0 disabled:shadow-none'

export function btnFilledSmWrap(variant: ActionVariant = 'primary'): string {
  return `${BTN_SM_WRAP_BASE} ${FILLED[variant]}`
}

/**
 * Obrysová obdoba pro odkaz s proměnlivě dlouhým popiskem (jméno osoby, název
 * složky): na úzkém displeji se text zalomí uvnitř tlačítka a nepřeteče kartu.
 */
export function btnOutlineSmWrap(variant: ActionVariant = 'neutral'): string {
  return `${BTN_SM_WRAP_BASE} ${OUTLINE[variant]}`
}

// Čtvercová ikona bez popisku pro akce ve sloupci tabulky. Textová varianta
// (`btnOutlineSm`) je v úzkém sloupci širší než zbytek řádku a akce se zalomí
// pod sebe — řádek pak přeroste ostatní. Popisek nese `title`/`aria-label`,
// takže se význam neztratí. Používat JEN tam, kde akci jistí potvrzení nebo je
// vratná; nevratná akce bez popisku je past.
export const BTN_ICON_SM_BASE =
  'cursor-pointer w-7 h-7 rounded-md inline-flex items-center justify-center shrink-0 ' +
  'transition-all duration-150 active:translate-y-px disabled:opacity-50 disabled:cursor-not-allowed ' +
  'disabled:active:translate-y-0'

export function btnIconSm(variant: ActionVariant = 'neutral'): string {
  return `${BTN_ICON_SM_BASE} ${OUTLINE[variant]}`
}

// ─── ikony (stroke, viewBox 24) — sjednocené z původních toolbarů ───
export const ICONS = {
  edit:      'M11 5H6a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2v-5m-1.414-9.414a2 2 0 1 1 2.828 2.828L11.828 15H9v-2.828l8.586-8.586z',
  printer:   'M17 17h2a2 2 0 0 0 2-2v-4a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2h2m2 4h6a2 2 0 0 0 2-2v-4a2 2 0 0 0-2-2H9a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2zm8-12V5a2 2 0 0 0-2-2H9a2 2 0 0 0-2 2v4h10z',
  eye:       'M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0zM2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z',
  eyeOff:    'M13.875 18.825A10.05 10.05 0 0 1 12 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 0 1 1.563-3.029m5.858.908a3 3 0 1 1 4.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0 1 12 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 0 1-4.132 5.411m0 0L21 21',
  send:      'M3 8l7.89 5.26a2 2 0 0 0 2.22 0L21 8M5 19h14a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2z',
  check:     'M5 13l4 4L19 7',
  chart:     'M9 17v-6m3 6v-4m3 4v-2M5 21h14a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2z',
  trash:     'M19 7l-.867 12.142A2 2 0 0 1 16.138 21H7.862a2 2 0 0 1-1.995-1.858L5 7m5 4v6m4-6v6M1 7h22M9 7V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v3',
  doc:       'M9 12h6m-6 4h6m2 5H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5.586a1 1 0 0 1 .707.293l5.414 5.414a1 1 0 0 1 .293.707V19a2 2 0 0 1-2 2z',
  checkCircle: 'M9 14l2 2 4-4m6 2a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
  coin:      'M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
  bell:      'M12 9v2m0 4h.01M5.07 19h13.86c1.54 0 2.5-1.67 1.73-3L13.73 4a2 2 0 0 0-3.46 0L3.34 16c-.77 1.33.19 3 1.73 3z',
  copy:      'M8 16H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v2m-6 12h8a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-8a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2z',
  download:  'M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4',
  upload:    'M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-8l-4-4m0 0l-4 4m4-4v12',
  qr:        'M4 4h6v6H4V4zm0 10h6v6H4v-6zM14 4h6v6h-6V4zm2 10h2m2 0v2m-4 2v2m4 0h2m-2-6h.01M14 18h.01',
  inbox:     'M19 11H5m14 0a2 2 0 0 1 2 2v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-6a2 2 0 0 1 2-2',
  uturn:     'M3 10h10a8 8 0 0 1 8 8v2M3 10l6 6m-6-6l6-6',
  x:         'M6 18L18 6M6 6l12 12',
  chevron:   'M6 9l6 6 6-6',
  chevronLeft:  'M15 18l-6-6 6-6',
  chevronRight: 'M9 18l6-6-6-6',
  badgeCheck: 'M9 12l2 2 4-4m6 2a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
  link:      'M13.828 10.172a4 4 0 0 1 0 5.656l-3 3a4 4 0 0 1-5.656-5.656l1.5-1.5M10.172 13.828a4 4 0 0 1 0-5.656l3-3a4 4 0 0 1 5.656 5.656l-1.5 1.5',
  table:     'M4 6h16v12H4V6zm0 4h16M4 14h16M10 6v12M16 6v12',
  splitView: 'M3 5h18v14H3zM10 5v14M5.5 9h2m-2 3h2m-2 3h2m6-6h5m-5 3h5m-5 3h5',
  list:      'M4 6h16M4 12h16M4 18h16',
  columns:   'M4 6h16M4 12h16M4 18h16M9 4v16',
  archive:   'M5 8h14M5 8a2 2 0 1 1 0-4h14a2 2 0 1 1 0 4M5 8v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8m-9 4h4',
  user:      'M16 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0zM12 14a7 7 0 0 0-7 7h14a7 7 0 0 0-7-7z',
  play:      'M14.752 11.168l-3.197-2.132A1 1 0 0 0 10 9.87v4.263a1 1 0 0 0 1.555.832l3.197-2.132a1 1 0 0 0 0-1.664z M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
  pause:     'M10 9v6m4-6v6m7-3a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
  plus:      'M12 6v6m0 0v6m0-6h6m-6 0H6',
  cycle:     'M4 4v5h5M4 9a8 8 0 0 1 14.13-4.06M20 20v-5h-5M20 15a8 8 0 0 1-14.13 4.06',
  // Sklad (Epic SKLAD)
  box:       'M20 7.5l-8-4-8 4m16 0l-8 4m8-4v9l-8 4m0-9L4 7.5m8 4v9M4 7.5v9l8 4',
  warehouse: 'M3 21h18M4 21V8l8-5 8 5v13M9 21v-6h6v6M9 11h.01M15 11h.01M12 8h.01',
  swap:      'M7 8h13m0 0l-4-4m4 4l-4 4M17 16H4m0 0l4 4m-4-4l4-4',
  clipboardCheck: 'M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 5a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2m-7 9l2 2 4-4',
  // Čtečka čárových kódů, množství na řádku a skrytí klávesnice.
  barcode:   'M4 6v12M7 6v12M10 6v12M14 6v12M16 6v12M20 6v12',
  minus:     'M6 12h12',
  deduction: 'M13 21H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v5M8 8h6m-6 4h3m8 1v8m-3-3 3 3 3-3',
  keyboard:  'M4 7h16a1 1 0 0 1 1 1v8a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V8a1 1 0 0 1 1-1zm3 3h.01M10 10h.01M13 10h.01M16 10h.01M8 14h8',
  stock_items:      'M20 7.5l-8-4-8 4m16 0l-8 4m8-4v9l-8 4m0-9L4 7.5m8 4v9M4 7.5v9l8 4',
  stock_documents:  'M9 12h6m-6 4h6m2 5H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5.586a1 1 0 0 1 .707.293l5.414 5.414a1 1 0 0 1 .293.707V19a2 2 0 0 1-2 2z',
  stock_takes:      'M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 5a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2m-7 9l2 2 4-4',
  stock_warehouses: 'M3 21h18M4 21V8l8-5 8 5v13M9 21v-6h6v6M9 11h.01M15 11h.01M12 8h.01',
  factory:          'M3 21h18M3 10l5 3V10l5 3V10l5 3v8H3V10z',
  tag:              'M9.5 9.5h.01M21 11.5l-9-9H4a2 2 0 0 0-2 2v8l9 9a2 2 0 0 0 2.8 0l7.2-7.2a2 2 0 0 0 0-2.8z',
  folderOpen:       'M3 7v10a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-6l-2-2H5a2 2 0 0 0-2 2z M3 9h18',
  colorSwatch:      'M12 21a9 9 0 1 0-9-9c0 1.488 1.053 2.734 2.455 3.03l.22.047a2.122 2.122 0 0 1 1.705 1.705l.047.22A3.076 3.076 0 0 0 12 21zm-3.5-12a1.5 1.5 0 1 1 3 0 1.5 1.5 0 0 1-3 0zm5-2a1.5 1.5 0 1 1 3 0 1.5 1.5 0 0 1-3 0zm4 5a1.5 1.5 0 1 1 3 0 1.5 1.5 0 0 1-3 0z',
  lock:             'M12 15v2m-6 4h12a2 2 0 0 0 2-2v-6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2zM8 11V7a4 4 0 1 1 8 0v4',
  // Podpora / nápověda — přechod na portál podpory.
  help:             'M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
  // Prázdné stavy (EmptyState): `search` = filtr nic nenašel, `funnel` = filtr obecně.
  search:           'M21 21l-4.35-4.35M11 19a8 8 0 1 1 0-16 8 8 0 0 1 0 16z',
  funnel:           'M4 4h16l-6.4 7.5v5.9l-3.2 1.9v-7.8L4 4z',
  settings: 'M10.325 4.317a1 1 0 0 1 1.94 0l.31 1.241a7.5 7.5 0 0 1 2.106.873l1.097-.633a1 1 0 0 1 1.371.366l.97 1.683a1 1 0 0 1-.366 1.366l-1.094.632a7.5 7.5 0 0 1 0 2.428l1.094.632a1 1 0 0 1 .366 1.366l-.97 1.683a1 1 0 0 1-1.371.366l-1.097-.633a7.5 7.5 0 0 1-2.106.873l-.31 1.241a1 1 0 0 1-1.94 0l-.31-1.241a7.5 7.5 0 0 1-2.106-.873l-1.097.633a1 1 0 0 1-1.371-.366l-.97-1.683a1 1 0 0 1 .366-1.366l1.094-.632a7.5 7.5 0 0 1 0-2.428l-1.094-.632a1 1 0 0 1-.366-1.366l.97-1.683a1 1 0 0 1 1.371-.366l1.097.633a7.5 7.5 0 0 1 2.106-.873l.31-1.241zM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z',
  book: 'M12 6.042A8.967 8.967 0 0 0 6 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 0 1 6 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 0 1 6-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0 0 18 18a8.967 8.967 0 0 0-6 2.292m0-14.25v14.25',
  sparkle: 'M9.8 15.9 9 18.8l-.8-2.9a4.5 4.5 0 0 0-3.1-3.1L2.2 12l2.9-.8a4.5 4.5 0 0 0 3.1-3.1L9 5.2l.8 2.9a4.5 4.5 0 0 0 3.1 3.1l2.9.8-2.9.8a4.5 4.5 0 0 0-3.1 3.1zM18.3 8.7 18 9.8l-.3-1.1a3.4 3.4 0 0 0-2.4-2.4L14.3 6l1-.3a3.4 3.4 0 0 0 2.4-2.4L18 2.3l.3 1a3.4 3.4 0 0 0 2.4 2.4l1 .3-1 .3a3.4 3.4 0 0 0-2.4 2.4z',
  clock: 'M12 8v4l3 3m6-3a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
  key: 'M15 7a2 2 0 0 1 2 2m4 0a6 6 0 0 1-7.743 5.743L11 17H9v2H7v2H4a1 1 0 0 1-1-1v-2.586a1 1 0 0 1 .293-.707l5.964-5.964A6 6 0 1 1 21 9z',
  car: 'M5 13l1.4-4.2A2 2 0 0 1 8.3 7.5h7.4a2 2 0 0 1 1.9 1.3L19 13m-14 0h14m-14 0v4a1 1 0 0 0 1 1h1a1 1 0 0 0 1-1v-1h8v1a1 1 0 0 0 1 1h1a1 1 0 0 0 1-1v-4M7.5 16h.01M16.5 16h.01',
  paperPlane: 'M6 12L3.269 3.126A59.768 59.768 0 0 1 21.485 12 59.77 59.77 0 0 1 3.27 20.876L5.999 12Zm0 0h7.5',
  // Mzdy — dovolená / nepřítomnost se plánuje v kalendáři.
  calendar:         'M8 7V3m8 4V3M4 11h16M5 21h14a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2z',
  // Kniha jízd: stav tachometru.
  gauge:            'M5.64 18.36a9 9 0 1 1 12.72 0M12 14l4-4M12 14h.01',
  // Místo výkonu práce / lokalita.
  pin:              'M17.657 16.657L13.414 20.9a2 2 0 0 1-2.828 0l-4.243-4.243a8 8 0 1 1 11.314 0z M15 11a3 3 0 1 1-6 0 3 3 0 0 1 6 0z',
  building:         'M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21',
} as const

export type ActionIcon = keyof typeof ICONS
