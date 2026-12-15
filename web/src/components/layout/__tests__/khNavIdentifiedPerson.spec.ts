import { describe, it, expect } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

/**
 * Identifikovaná osoba kontrolní hlášení nepodává (§ 101c ZDPH jen plátci), menu jí
 * položku Kontrolní hlášení nenabízí. Čte se zdroj jako u cashNavGating.spec.ts.
 */

const appLayout = readFileSync(resolve(process.cwd(), 'src/components/layout/AppLayout.vue'), 'utf8')

describe('položka Kontrolní hlášení v menu', () => {
  it('je skrytá identifikované osobě', () => {
    const index = appLayout.indexOf("to: '/reports/kh'")
    expect(index).toBeGreaterThan(-1)
    const before = appLayout.slice(Math.max(0, index - 120), index)
    expect(before).toContain('is_identified === true ? [] :')
  })
})
