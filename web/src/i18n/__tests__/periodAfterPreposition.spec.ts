import { describe, expect, it } from 'vitest'
import cs from '@/i18n/cs.json'

/*
 * `formatPeriod` vrací název měsíce v 1. pádě. Za předložkou s 2. pádem z něj
 * vznikne „od únor 2027", tam patří `formatPeriodNumeric` („od 02/2027").
 */
const sources = import.meta.glob('../../{pages,components}/**/*.vue', {
  query: '?raw', import: 'default', eager: true,
}) as Record<string, string>

// Hromadné prohlášení se opravuje samostatně, po opravě výjimku smazat.
const PENDING = ['PayrollDeclarationSignBulkDialog.vue']

function text(key: string): string {
  const value = key.split('.').reduce<unknown>((node, part) => (node as Record<string, unknown> | undefined)?.[part], cs)
  return typeof value === 'string' ? value : ''
}

function wrongCase(source: string): string[] {
  const found: string[] = []
  for (const call of source.matchAll(/\bt\('([\w.]+)',\s*\{([^{}]*)\}/g)) {
    for (const param of call[2].matchAll(/(\w+):\s*formatPeriod\(/g)) {
      if (new RegExp(`(?:^|[\\s(])(?:od|do|z|ze|u|před)\\s+\\{${param[1]}\\}`, 'i').test(text(call[1]))) {
        found.push(`${call[1]} {${param[1]}}`)
      }
    }
  }
  return found
}

describe('měsíc za předložkou', () => {
  it('kontrola pozná chybný i správný zápis', () => {
    expect(wrongCase("t('payroll.historical.inputs', { period: formatPeriod(x) })")).toEqual(['payroll.historical.inputs {period}'])
    expect(wrongCase("t('payroll.historical.inputs', { period: formatPeriodNumeric(x) })")).toEqual([])
    expect(wrongCase("t('payroll.runs.run_label', { period: formatPeriod(x) })")).toEqual([])
  })

  it('žádná obrazovka nedává název měsíce za předložku s 2. pádem', () => {
    expect(Object.keys(sources).length).toBeGreaterThan(100)
    const wrong = Object.entries(sources)
      .filter(([file]) => !PENDING.some(name => file.endsWith(`/${name}`)))
      .flatMap(([file, source]) => wrongCase(source).map(hit => `${file}: ${hit}`))
    expect(wrong).toEqual([])
  })
})
