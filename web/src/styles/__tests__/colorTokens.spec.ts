import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

/**
 * Tailwind ke stupni barvy, který v main.css není definovaný, nevytvoří žádné
 * pravidlo: rámeček pak dostane barvu textu a vypadá černě.
 */
const SRC = resolve(__dirname, '../..')
const mainCss = readFileSync(join(SRC, 'styles/main.css'), 'utf8')
const dark = mainCss.slice(mainCss.indexOf('\n.dark {'), mainCss.indexOf('\n.nav-inverted {'))

function sources(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name)
    if (statSync(path).isDirectory()) return name === '__tests__' ? [] : sources(path)
    return /\.(vue|ts)$/.test(name) ? [path] : []
  })
}

describe('barevné tokeny modulu mezd', () => {
  it('každý použitý stupeň payroll-* je v paletě definovaný', () => {
    const missing = new Set<string>()
    for (const file of sources(SRC)) {
      for (const [, shade] of readFileSync(file, 'utf8').matchAll(/-payroll-(\d{2,3})\b/g)) {
        if (!mainCss.includes(`--color-payroll-${shade}:`)) missing.add(`${shade} (${relative(SRC, file)})`)
      }
    }
    expect([...missing]).toEqual([])
  })

  it('textové stupně mají v tmavém režimu vlastní světlou hodnotu', () => {
    for (const shade of ['700', '800', '900', '950']) expect(dark).toContain(`--color-payroll-${shade}:`)
  })

  it('mzdové obrazovky nemají natvrdo bílou plochu, na které v tmavém režimu zmizí text', () => {
    const offenders = [join(SRC, 'pages/payroll'), join(SRC, 'components/payroll')]
      .flatMap(sources)
      .filter(file => /\bbg-white\b(?!\/)/.test(readFileSync(file, 'utf8')))
      .map(file => relative(SRC, file))
    expect(offenders).toEqual([])
  })
})
