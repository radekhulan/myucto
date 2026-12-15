import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import cs from '../cs.json'
import phpBaseline from './menuPathHints.php-baseline.json'

/**
 * Hlášky typu „Otevřete Systém → Plánované úlohy" musí vést po skutečných položkách
 * menu a záložkách. Test vezme každou cestu „A → B → C" v cs.json a v PHP hláškách
 * api/src, a začíná-li popiskem sekce menu nebo stránky, ověří každý článek:
 * po sekci musí následovat položka té sekce (z AppLayout.vue), další články musí být
 * popisky položek menu nebo záložek (nav.*, *.tabs.*, *.tab_*).
 * Výjimky (cesty v cizích programech, popis toku dat apod.) patří do ALLOWLIST s důvodem.
 */
const ALLOWLIST: Record<string, string> = {
  'accounting.transition.direction.tax_to_accounting': 'směr přechodu mezi režimy, ne cesta v menu',
  'accounting.transition.direction.accounting_to_tax': 'směr přechodu mezi režimy, ne cesta v menu',
  'integrations.idoklad.credentials_hint': 'cesta v aplikaci iDoklad',
  'integrations.idoklad.step2': 'cesta v aplikaci iDoklad',
  'integrations.fakturoid.credentials_hint': 'cesta v aplikaci Fakturoid',
  'integrations.fakturoid.mode_basic_hint': 'cesta v aplikaci Fakturoid',
  'databox.gateway.registrations.returnUrlHint': 'cesta v Portálu datových schránek',
  'databox.gateway.registrations.atsIdHint': 'cesta v Portálu datových schránek',
  'mcp_server_page.connection.chatgpt_1': 'cesta v aplikaci ChatGPT',
  'shoptet.orders.steps.3': 'cesta v administraci Shoptetu',
  'stereo_nx.upload_help_items.1': 'cesta v programu STEREO',
  'pohoda.stock.module_will_enable': 'Vést skladovou evidenci je přepínač v Nastavení firmy, ne záložka',
  'payroll.people.override_unsupported_warning': 'Další funkce je nabídka akcí na kartě zaměstnance',
  'payroll.employer.policies.checks.jmhz_certificate.pending': 'Další je nabídka akcí na stránce Podání a hlášení',
  'databox.inbox.reprocessJmhzUnmatched': 'Stav odeslání je akce u podání, ne záložka',
  'mfa_recovery.banner_no_codes': 'úprava uživatele popisuje akci v seznamu uživatelů',
}

const ARROW = ' → '
const webSrc = resolve(__dirname, '../..')
const apiSrc = resolve(webSrc, '../../api/src')

function flatten(node: unknown, prefix: string, out: Map<string, string>): Map<string, string> {
  if (typeof node === 'string') out.set(prefix, node)
  else if (node && typeof node === 'object') {
    for (const [k, v] of Object.entries(node)) flatten(v, prefix ? `${prefix}.${k}` : k, out)
  }
  return out
}
const messages = flatten(cs, '', new Map())
const msg = (key: string) => messages.get(key)

// Sekce menu a jejich položky podle AppLayout.vue (title: t('…') a pod ním label: t('…')).
const layout = readFileSync(join(webSrc, 'components/layout/AppLayout.vue'), 'utf8')
const sections = new Map<string, Set<string>>()
const itemLabels = new Set<string>()
let current: Set<string> | null = null
for (const m of layout.matchAll(/\b(title|label): t\('([\w.]+)'\)/g)) {
  const text = msg(m[2])
  if (!text) continue
  if (m[1] === 'title') {
    current = sections.get(text) ?? new Set()
    sections.set(text, current)
  } else {
    itemLabels.add(text)
    current?.add(text)
  }
}

const pageLabels = new Set<string>(itemLabels)
for (const [key, text] of messages) {
  if (/^nav\./.test(key) || /(^|\.)tabs?\.[^.]+$/.test(key) || /\.tab_[^.]+$/.test(key)) pageLabels.add(text.trim())
}
// Hlubší články (blok nebo sekce uvnitř záložky) smí být i nadpis (*.title, *_title).
const blockLabels = new Set<string>(pageLabels)
for (const [key, text] of messages) {
  if (/(^|\.)title$|_title$/.test(key)) blockLabels.add(text.trim())
}
const anyLabel = (s: string) => sections.has(s) || pageLabels.has(s)

/** Přesná shoda, nebo zkrácený popisek o aspoň dvou slovech („Mzdové složky" pro „Mzdové složky a vstupy"). */
function matchesLabel(segment: string, pool: Set<string>): boolean {
  if (pool.has(segment)) return true
  if (segment.split(' ').length < 2) return false
  for (const label of pool) if (label.startsWith(`${segment} `)) return true
  return false
}

const CHAIN = /[^.;:!?()„“"\n]*?(?: → [^→.;:!?()„“"\n]*[^→\s.;:!?()„“"\n])+/g

/** Vrátí popis chyby, nebo null, když cesta sedí nebo nejde o cestu v menu. */
function checkChain(chain: string): string | null {
  const segs = chain.split(ARROW).map(s => s.trim())
  if (segs.length < 2) return null
  const trim = (s: string) => s.replace(/^[ ,]+|[ ,]+$/g, '')
  // Nejdelší koncová část textu, která je popiskem (začátek cesty ve větě).
  const labelSuffix = (text: string): string | null => {
    const words = text.split(' ')
    for (let i = 0; i < words.length; i++) {
      const cand = trim(words.slice(i).join(' '))
      if (anyLabel(cand)) return cand
    }
    return null
  }
  // Nejdelší počáteční část textu, kterou pool přijme (konec cesty ve větě).
  const labelPrefix = (text: string, accept: (s: string) => boolean): string | null => {
    const words = text.split(' ')
    for (let i = words.length; i > 0; i--) {
      const cand = trim(words.slice(0, i).join(' '))
      if (accept(cand)) return cand
    }
    return null
  }

  let parent = labelSuffix(segs[0])
  if (!parent) return null
  for (let i = 1; i < segs.length; i++) {
    const isLast = i === segs.length - 1
    const sectionItems = sections.get(parent)
    const pool = sectionItems && !pageLabels.has(parent) ? sectionItems : blockLabels
    const accept = (s: string) => matchesLabel(s, pool)
    if (!isLast && accept(segs[i])) {
      parent = segs[i]
      continue
    }
    const seg = labelPrefix(segs[i], accept)
    if (!seg) return `článek „${segs[i]}" za „${parent}" není položka menu ani záložka`
    if (isLast) break
    // Dvě cesty v jedné větě („… v A → B a pak v C → D"): pokračuj od začátku druhé.
    const next = labelSuffix(segs[i].slice(seg.length))
    if (!next) return null
    parent = next
  }
  return null
}

function phpFiles(dir: string, out: string[] = []): string[] {
  for (const name of readdirSync(dir)) {
    const path = join(dir, name)
    if (statSync(path).isDirectory()) phpFiles(path, out)
    else if (name.endsWith('.php')) out.push(path)
  }
  return out
}

describe('cesty v menu v hláškách', () => {
  it('cs.json odkazuje jen na existující položky menu a záložky', () => {
    const failures: string[] = []
    for (const [key, text] of messages) {
      if (!text.includes(ARROW) || key in ALLOWLIST) continue
      for (const m of text.matchAll(CHAIN)) {
        const problem = checkChain(m[0])
        if (problem) failures.push(`${key}: ${problem}`)
      }
    }
    expect(failures).toEqual([])
  })

  /**
   * PHP hlášky: dřívější nálezy jsou v menuPathHints.php-baseline.json (soubor a článek, bez
   * čísla řádku). Nový nález test shodí; opravený nález je potřeba z baseline odebrat.
   */
  it('PHP hlášky odkazují jen na existující položky menu a záložky', () => {
    const failures = new Set<string>()
    for (const file of phpFiles(apiSrc)) {
      const rel = file.slice(apiSrc.length + 1).split('\\').join('/')
      for (const line of readFileSync(file, 'utf8').split('\n')) {
        if (!line.includes(ARROW) || /^\s*(\*|\/\/|\/\*)/.test(line)) continue
        for (const lit of line.matchAll(/'((?:[^'\\]|\\.)*)'/g)) {
          for (const m of lit[1].matchAll(CHAIN)) {
            const problem = checkChain(m[0])
            if (problem) failures.add(`${rel}: ${problem}`)
          }
        }
      }
    }
    const baseline = new Set<string>(phpBaseline)
    expect([...failures].filter(f => !baseline.has(f)), 'nové nálezy').toEqual([])
    expect([...baseline].filter(f => !failures.has(f)), 'opravené nálezy odeberte z baseline').toEqual([])
  })

  it('kontrola zachytí neexistující článek', () => {
    expect(checkChain('Otevřete Systém → Plánované úlohy')).toBeNull()
    expect(checkChain('v Mzdy → Kontrola převodu → Ruční zadání')).not.toBeNull()
    expect(checkChain('v Systém → Firmy')).toBeNull()
    expect(checkChain('v Systém → Naplánované úlohy')).not.toBeNull()
    expect(checkChain('Otevřete Mzdy → Mzdové složky a doplňte zařazení')).toBeNull()
  })
})
