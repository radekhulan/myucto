import { existsSync, readFileSync, statSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it, vi } from 'vitest'
import type { RouteRecordRaw } from 'vue-router'
import { createWorkspaceRoutes } from '@/router/workspaceRoutes'
import { apiPathAreas, areaWithEffects, changedAreas, isWindowAffected, windowDataProfile, type DataArea } from '../dataDependencies'

vi.mock('@/stores/auth', () => ({ useAuthStore: vi.fn() }))

/**
 * Pojistka mapy obnovy oken: stránka musí číst (reads) všechny agendy, ze kterých načítá data.
 *
 * Test staticky projde komponentu routy a její importy do hloubky MAX_DEPTH, z modulů `@/api/*`
 * i z přímých volání `api.get(...)` vytáhne čtené cesty a přes pravidla API cest (`apiPathAreas`)
 * je převede na agendy. Agenda, kterou stránka čte, ale okno ji v `reads` nemá, znamená, že se
 * okno po změně té agendy jinde neobnoví.
 */

const SRC = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const MAX_DEPTH = 3

/**
 * Serverové výpočty, které skládají data z jiných agend, než napovídá jejich cesta.
 * Z kódu stránky se to vyčíst nedá, proto jsou vyjmenované tady.
 */
const COMPUTED_READS: readonly (readonly [RegExp, readonly DataArea[], string])[] = [
  [/^\/projects\/(?:profitability|\d+\/profit)$/, ['sales', 'purchases', 'ledger', 'cash'],
    'ProjectProfitService počítá z deníku, dokladů a pokladny'],
  [/^\/logbook\/fuelings\/(?:link-candidates|fuel-invoices|fuel-cash-documents)/, ['purchases', 'cash'],
    'tankování se páruje s přijatými doklady a pokladními doklady'],
  [/^\/purchase-invoices\/payment-orders\/candidates$/, ['purchases', 'other-items', 'tax', 'sales'],
    'PaymentOrderAction nabízí i ostatní závazky, DPH a zálohy na daň a vratky dobropisů'],
]

/**
 * Číselníky, výběry a stavové dotazy. Načtené číselníky obnoví až nová stránka (stejně jako
 * u formuláře nového záznamu v ROUTE_RULES) a hledání ve výběru se ptá serveru při psaní.
 */
const LOOKUP_READS: readonly (readonly [RegExp, string])[] = [
  [/^\/(?:codebooks|vat-classifications|revenue-categories|expense-categories)(?:\/|$)/, 'číselníky pro výběry'],
  [/^\/settings\/(?:currencies|bank-connections|accounting-activation\/status|supplier\/invoice-counter|(?:client\/|1)?signing\/profiles)$/,
    'měny, napojení bank, podpisové profily, náhled dalšího čísla a stav aktivace pro výběry a přepínače'],
  [/^\/accounting\/(?:accounts|dimensions|cash-registers|bank-accounts|other-items\/kinds)$/, 'osnova, dimenze, pokladny, účty a druhy pro výběry'],
  [/^\/eshop\/(?:price-levels|manufacturers|attributes|categories)$/, 'číselníky e-shopu pro výběry'],
  [/^\/stock\/(?:warehouses|items\/search)$/, 'sklady a hledání zboží pro výběr'],
  [/^\/work-report-billing-templates$/, 'šablony fakturace výkazu pro výběr'],
  [/^\/documents\/(?:search|link-search|tags)$/, 'hledání a štítky ve výběru dokumentu'],
  [/^\/clients(?:\/search)?$/, 'hledání protistrany ve výběru'],
  [/^\/admin\/users$/, 'uživatelé pro výběr'],
  [/^\/(?:eet\/capabilities|accounting\/ai-assistant\/status|admin\/smtp-log-analysis\/status)$/, 'stav dostupnosti funkce'],
  [/^\/document-messages\/context\//, 'vlákno zpráv k dokladu se hledá až po kliknutí na akci'],
  [/^\/purchase-invoices\/\d+\/preview$|\/export$/, 'náhled a stažení souboru na vyžádání'],
]

const DRAWER_ATTACHMENTS = 'přílohy (LinkedDocumentsPanel) jsou jen v rozbaleném detailu a načtou se při rozbalení'
const DATA_EXCHANGE = 'průvodce importu a exportu: stav úlohy si stránka dotazuje sama a harmonogram POHODA mění jen ona'

/**
 * Výjimky: agendy, které stránka načítá, ale okno je záměrně nesleduje.
 * Klíč je route z routeru (s parametry), důvod musí být konkrétní. Nepoužitá výjimka test shodí.
 */
const ALLOWED_GAPS: Record<string, { areas: readonly DataArea[]; reason: string }> = {
  '/accounting/journal': { areas: ['documents'], reason: DRAWER_ATTACHMENTS },
  '/accounting/accounts/:accountId(\\d+)': { areas: ['documents'], reason: DRAWER_ATTACHMENTS },
  '/accounting/account-statement/:accountId(\\d+)': { areas: ['documents'], reason: DRAWER_ATTACHMENTS },
  '/accounting/setup-assistant': { areas: ['documents'], reason: DRAWER_ATTACHMENTS },
  '/accounting/cash': { areas: ['documents'], reason: DRAWER_ATTACHMENTS },
  '/payroll/enforcement': { areas: ['documents'], reason: 'dokument čte jen hned po vlastním nahrání, seznam příloh nese případ' },
  '/bank': { areas: ['documents'], reason: DRAWER_ATTACHMENTS },
  '/bank/:id(\\d+)': { areas: ['documents'], reason: DRAWER_ATTACHMENTS },
  '/accounting/ai-assistant': { areas: ['documents'], reason: 'přílohu konverzace načte asistent při jejím otevření' },
  '/invoices/:id(\\d+)': {
    areas: ['settings'],
    reason: 'protokol doručení e-mailu mění jen odeslání faktury (/invoices, oblast sales), které okno obnoví',
  },
  '/purchase-invoices/export': { areas: ['tax', 'settings'], reason: DATA_EXCHANGE },
  '/purchase-invoices/import': { areas: ['tax', 'settings'], reason: DATA_EXCHANGE },
  '/stock/items': { areas: ['clients'], reason: 'jen název dodavatele ve filtru, změní ho až přejmenování karty' },
  '/sales-quotes': { areas: ['clients'], reason: 'jen název odběratele ve filtru, změní ho až přejmenování karty' },
  '/sales-quotes/:id(\\d+)': { areas: ['stock'], reason: 'ceník se prohledává až při psaní položky nabídky' },
  '/admin/settings': {
    areas: ['purchases'],
    reason: 'nastavení schvalování nese v pravidle API i purchases kvůli efektu zápisu, stránka sama čte jen nastavení',
  },
  '/recurring/:id(\\d+)/edit': {
    areas: ['ledger'],
    reason: 'dimenze šablony se upravují v tomtéž formuláři, zaúčtování jinde by rozepsaný formulář jen zbytečně označilo',
  },
  '/eshop': { areas: ['clients'], reason: 'jen název odběratele u cenového pravidla, změní ho až přejmenování karty' },
  '/admin/integrations': { areas: ['recurring'], reason: 'seznam opakovaných faktur slouží jen jako výběr ve webhooku' },
}

/**
 * Moduly, které čtou globální data celé aplikace (uživatel, firma, číselníky), ne data stránky,
 * výběry, které se ptají serveru až při hledání, a dialogy, které načítají až při otevření
 * a po zavření nic nedrží.
 */
const IGNORED_MODULES = [/^stores\//, /^api\/client\.ts$/, /^i18n\//, /^router\//, /^workspace\//, /(?:Modal|Dialog)\.vue$/,
  /^components\/purchase\/VendorPicker\.vue$/, /^components\/property\/PropertyPartyPicker\.vue$/,
  /^components\/clients\/ClientRegistryCheck\.vue$/]

function routeEntries(routes: RouteRecordRaw[], prefix = ''): { path: string; component: string }[] {
  return routes.flatMap((route) => {
    const path = route.path.startsWith('/') ? route.path : `${prefix}/${route.path}`.replace(/\/+$/, '')
    const loader = 'component' in route && typeof route.component === 'function' ? String(route.component) : ''
    const file = /['"]((?:@|\/src)\/[^'"]+\.vue)['"]/.exec(loader)?.[1]
    const own = file ? [{ path, component: file.replace(/^(?:@|\/src)\//, '') }] : []
    return [...own, ...routeEntries(route.children ?? [], path)]
  })
}

const sourceCache = new Map<string, string>()
function source(rel: string): string {
  let text = sourceCache.get(rel)
  if (text === undefined) {
    text = readFileSync(resolve(SRC, rel), 'utf8')
    sourceCache.set(rel, text)
  }
  return text
}

function resolveImport(spec: string, fromRel: string): string | null {
  let base: string
  if (spec.startsWith('@/')) base = resolve(SRC, spec.slice(2))
  else if (spec.startsWith('.')) base = resolve(SRC, dirname(fromRel), spec)
  else return null
  for (const candidate of [base, `${base}.ts`, `${base}.vue`, `${base}/index.ts`]) {
    if (existsSync(candidate) && statSync(candidate).isFile() && /\.(?:ts|vue)$/.test(candidate)) {
      return candidate.slice(SRC.length + 1).replace(/\\/g, '/')
    }
  }
  return null
}

const IMPORT_RE = /\bimport\s+(type\s+)?([\w*{}\s,$]*?)\s*from\s*['"]([^'"]+)['"]|\bexport\s+(type\s+)?[{*][^;]*?from\s*['"]([^'"]+)['"]/g
/** `const { a } = await import('x')`; `import('x').Typ` je jen typ. */
const DYNAMIC_IMPORT_RE = /(?:\bconst\s*\{([^}]*)\}\s*=\s*await\s+)?\bimport\(\s*['"]([^'"]+)['"]\s*\)(\.[A-Z])?/g
const IMPORT_LINE_RE = /\b(?:import|export)\s[^;]*?from\s*['"][^'"]+['"]/g

/** Co soubor z importovaného modulu používá: jména volaných metod a funkcí, nebo `*` = celý modul. */
type Usage = Set<string> | '*'

interface ImportEdge { target: string; usage: Usage }

/**
 * Jména, přes která soubor sahá na import: `invoicesApi.get(...)` → `get`, `fetchX()` → `fetchX`.
 * Holý odkaz na objekt (předání jinam) bere celý modul. Jména s velkým písmenem jsou typy,
 * třídy a konstanty, z těch se API nevolá.
 */
function usageOf(text: string, bindings: readonly (readonly [string, string])[], target: string): Usage {
  const body = text.replace(IMPORT_LINE_RE, '')
  const constants = new Set([...source(target).matchAll(/\bexport\s+const\s+(\w+)\s*=\s*['`]/g)].map(match => match[1]!))
  const used = new Set<string>()
  for (const [imported, local] of bindings) {
    if ((/^[A-Z]/.test(local) && imported !== '*') || constants.has(imported)) continue
    for (const match of body.matchAll(new RegExp(`(?<![\\w.$])${local.replace(/\$/g, '\\$')}((?:\\??\\.\\w+)*)(\\s*\\()?`, 'g'))) {
      const chain = match[1]!.split(/\??\./).filter(Boolean)
      if (chain.length) chain.forEach(name => used.add(name))
      else if (match[2]) used.add(imported)
      else if (imported !== '*') return '*'
    }
  }
  return used
}

function bindingsOf(clause: string): [string, string][] {
  const trimmed = clause.trim()
  const namespace = /^\*\s+as\s+(\w+)$/.exec(trimmed)
  if (namespace) return [['*', namespace[1]!]]
  const bindings: [string, string][] = []
  const named = /\{([^}]*)\}/.exec(trimmed)
  const defaultName = /^([\w$]+)\s*(?:,|$)/.exec(trimmed)
  if (defaultName) bindings.push(['default', defaultName[1]!])
  for (const part of named?.[1]?.split(',') ?? []) {
    const entry = part.trim()
    if (!entry || entry.startsWith('type ')) continue
    const [imported, local] = entry.split(/\s+as\s+/)
    bindings.push([imported!, local ?? imported!])
  }
  return bindings
}

function imports(rel: string): ImportEdge[] {
  const text = source(rel)
  const found: ImportEdge[] = []
  const add = (spec: string, clause: string | undefined) => {
    const target = resolveImport(spec, rel)
    if (!target || IGNORED_MODULES.some(pattern => pattern.test(target))) return
    if (!target.startsWith('api/') || clause === undefined) {
      found.push({ target, usage: '*' })
      return
    }
    const bindings = bindingsOf(clause)
    if (bindings.length) found.push({ target, usage: usageOf(text, bindings, target) })
  }
  for (const match of text.matchAll(IMPORT_RE)) {
    if (match[1] || match[4]) continue
    add(match[3] ?? match[5]!, match[2])
  }
  for (const match of text.matchAll(DYNAMIC_IMPORT_RE)) {
    if (match[3]) continue
    add(match[2]!, match[1] === undefined ? undefined : `{${match[1].replace(/:/g, ' as ')}}`)
  }
  return found
}

const CONST_RE = /\bconst\s+(\w+)\s*=\s*['`](\/[a-z][^'`$]*)['`]/g
const CALL_RE = /\b\w*[aA]pi\.(get|post|put|patch|delete)\s*(?:<(?:(?!\b\w*[aA]pi\.)[\s\S]){0,600}?>)?\s*\(\s*(?:([`'"])(\/[^`'"]*)\2?|([A-Za-z_]\w*)\s*[,)])/g
/** Začátek metody nebo funkce v API modulu: `list: (`, `async get(`, `export function x(`, `const x = (`. */
const OWNER_RE = /^[ \t]*(?:export\s+)?(?:async\s+)?(?:function\s+|const\s+|let\s+)?(\w+)\s*(?::\s*(?:async\s*)?(?:\(|\w+\s*=>)|\(|=\s*(?:async\s*)?\()/gm
const NOT_OWNER = new Set(['if', 'for', 'while', 'switch', 'return', 'catch', 'await', 'function'])

/** Cesty, které soubor čte metodou GET, s parametry nahrazenými `1`, a metoda, ve které volání leží. */
function readCalls(rel: string): { path: string; owner: string | null }[] {
  const original = source(rel)
  const consts = new Map([...original.matchAll(CONST_RE)].map(([, name, value]) => [name!, value!]))
  const text = original
    .replace(/\$\{(\w+)\}/g, (_whole, name: string) => consts.get(name) ?? '1')
    .replace(/\$\{[^{}`]*\}/g, '1')
  const owners = [...text.matchAll(OWNER_RE)].filter(match => !NOT_OWNER.has(match[1]!))
  const calls: { path: string; owner: string | null }[] = []
  for (const match of text.matchAll(CALL_RE)) {
    if (match[1] !== 'get') continue
    const raw = match[3] ?? (match[4] ? consts.get(match[4]) : undefined)
    if (!raw) continue
    const owner = owners.filter(candidate => candidate.index! < match.index!).at(-1)?.[1] ?? null
    calls.push({
      owner,
      path: raw.replace(/\$\{[^}]*\}?/g, '1').replace(/[?#].*$/, ''),
    })
  }
  return calls
}

function pageReads(component: string): Map<DataArea, string> {
  const seen = new Set<string>([component])
  const apiUsage = new Map<string, { usage: Usage; from: string }[]>()
  let frontier = [component]
  for (let depth = 0; depth <= MAX_DEPTH && frontier.length; depth++) {
    const next: string[] = []
    for (const file of frontier) {
      for (const { target, usage } of imports(file)) {
        if (target.startsWith('api/')) {
          apiUsage.set(target, [...(apiUsage.get(target) ?? []), { usage, from: file }])
          continue
        }
        if (seen.has(target)) continue
        seen.add(target)
        next.push(target)
      }
    }
    frontier = next
  }
  const areas = new Map<DataArea, string>()
  const record = (path: string, origin: string) => {
    if (LOOKUP_READS.some(([pattern]) => pattern.test(path))) return
    const ruleAreas = apiPathAreas(path)
    const computed = COMPUTED_READS.filter(([pattern]) => pattern.test(path)).flatMap(([, extra]) => extra)
    for (const area of [...(ruleAreas && ruleAreas !== 'all' ? ruleAreas : []), ...computed]) {
      if (!areas.has(area)) areas.set(area, `${path} (${origin})`)
    }
  }
  for (const file of seen) for (const { path } of readCalls(file)) record(path, file)
  for (const [file, users] of apiUsage) {
    for (const { path, owner } of readCalls(file)) {
      const user = users.find(({ usage }) => usage === '*' || (owner !== null && usage.has(owner)))
      if (user) record(path, `${file}#${owner} z ${user.from}`)
    }
  }
  return areas
}

function concrete(path: string): string {
  return path.replace(/:\w+(?:\([^)]*\))?\??/g, '1')
}

describe('pokrytí mapy obnovy oken podle čtených API', () => {
  const entries = routeEntries(createWorkspaceRoutes())

  it('najde komponenty rout a čtená API', () => {
    expect(entries.length).toBeGreaterThan(150)
    expect([...pageReads('pages/projects/ProjectDetail.vue').keys()]).toEqual(expect.arrayContaining(['projects', 'sales', 'ledger']))
  })

  it('formulář úprav se nikdy nenačte sám, rozepsané změny by obnova zahodila', () => {
    const auto = entries.map(({ path }) => path).filter(path => /\/edit$/.test(path))
      .filter(path => windowDataProfile(concrete(path)).mode !== 'manual')
    expect(auto).toEqual([])
  })

  it('každé okno čte agendy všech API, ze kterých stránka načítá', () => {
    const gaps: string[] = []
    const usedAllowances = new Set<string>()
    for (const { path, component } of entries) {
      const { reads } = windowDataProfile(concrete(path))
      if (reads === 'all') continue
      // Formulář nového záznamu záměrně nic neobnovuje (viz ROUTE_RULES).
      if (reads.length === 0) continue
      const allowed = ALLOWED_GAPS[path]
      for (const [area, origin] of pageReads(component)) {
        // Agenda musí být v `reads`, nebo musí její zápis podle EFFECTS měnit hlavní agendu okna
        // (první v `reads`). Shoda přes vedlejší agendu okna by byla náhoda, ne záměr mapy.
        if (reads.includes(area) || areaWithEffects(area).includes(reads[0]!)) continue
        if (allowed?.areas.includes(area)) {
          usedAllowances.add(path)
          continue
        }
        gaps.push(`${path} -> ${area}: ${origin}`)
      }
    }
    expect(gaps).toEqual([])
    expect(Object.keys(ALLOWED_GAPS).filter(path => !usedAllowances.has(path))).toEqual([])
  })
})

describe('obnova oken počítajících z více agend', () => {
  const affected = (route: string, api: string) => isWindowAffected(route, changedAreas(api))

  it('ekonomika zakázky se obnoví po zápisu do deníku i pokladny', () => {
    expect(affected('/projects/5', '/accounting/journal/9/reverse')).toBe(true)
    expect(affected('/projects/5', '/accounting/cash-documents/3')).toBe(true)
    expect(affected('/projects/5', '/documents/3/links')).toBe(true)
  })

  it('příkazy k úhradě se obnoví po změně ostatních závazků, daní i dobropisů', () => {
    for (const api of ['/accounting/other-items/3', '/tax/profile', '/reports/submissions/7/mark-sent', '/invoices/5']) {
      expect(affected('/purchase-invoices/payment-orders', api), api).toBe(true)
    }
  })

  it('kniha jízd se obnoví po pokladním a přijatém dokladu, dimenze po zakázce', () => {
    expect(affected('/logbook', '/accounting/cash-documents/3')).toBe(true)
    expect(affected('/logbook', '/purchase-invoices/3')).toBe(true)
    expect(affected('/company/dimensions', '/projects/3')).toBe(true)
  })

  it('ceník bez skladu se řídí vlastním pravidlem, ne obecným pravidlem administrace', () => {
    expect(windowDataProfile('/admin/price-list').reads).toContain('stock')
    expect(windowDataProfile('/admin/price-list/3/edit').reads).toContain('stock')
  })

  it('plátcovství DPH a údaje firmy obnoví stránky, které čtou daně', () => {
    expect(changedAreas('/settings/vat-status-history')).toContain('tax')
    expect(changedAreas('/settings/vat-status-history/4')).toContain('tax')
    expect(changedAreas('/settings/supplier')).toContain('tax')
    expect(changedAreas('/settings/currencies')).not.toContain('tax')
    expect(apiPathAreas('/settings/supplier')).toEqual(['settings'])
  })
})
