import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import ts from 'typescript'
import { describe, expect, it } from 'vitest'

// Skutečný isActive z AppLayoutu; pomocníky, které s posouzením nesouvisí, nahrazuje porovnání cesty.
const layout = readFileSync(resolve(__dirname, '../AppLayout.vue'), 'utf8')
const source = ts.createSourceFile('AppLayout.ts', layout.slice(layout.indexOf('>') + 1, layout.indexOf('</script>')), ts.ScriptTarget.Latest, true)
const required = new Set(['isActive', 'NONPROFIT_DPPO', 'NONPROFIT_TAX_PATH'])
const code = ts.transpileModule(source.statements.filter(statement => ts.isFunctionDeclaration(statement) ? required.has(statement.name?.text ?? '')
  : ts.isVariableStatement(statement) && statement.declarationList.declarations.some(item => ts.isIdentifier(item.name) && required.has(item.name.text)))
  .map(statement => statement.getText(source)).join('\n'), { compilerOptions: { target: ts.ScriptTarget.ESNext, module: ts.ModuleKind.None } }).outputText

const items = ['/accounting/periods', '/accounting/nonprofit-dppo', '/accounting/journal'].map(to => ({ to }))
function active(path: string, shown = items): string[] {
  const isActive = new Function('activeRoute', 'navSections', 'itemUrls', 'urlCoversRoute', 'payrollMenuGroupForRoute', code + '; return isActive')(
    { value: null }, { value: [{ items: shown }] }, (item: { to: string }) => [item.to],
    (url: string, route: { path: string }) => ({ covers: route.path === url || route.path.startsWith(url + '/'), queried: false }), () => null,
  ) as (item: { to: string }, route: { path: string; name: string; query: object }) => boolean
  return shown.filter(item => isActive(item, { path, name: '', query: {} })).map(item => item.to)
}

describe('zvýraznění menu u daňového posouzení', () => {
  it('posouzení patří k DPPO neziskové organizace, ostatní stránky období k Obdobím', () => {
    expect(active('/accounting/periods/7/nonprofit-tax')).toEqual(['/accounting/nonprofit-dppo'])
    // Firma bez položky DPPO: zvýrazněné zůstává období, pod kterým stránka leží.
    expect(active('/accounting/periods/7/nonprofit-tax', items.filter(item => item.to !== '/accounting/nonprofit-dppo'))).toEqual(['/accounting/periods'])
    expect(active('/accounting/nonprofit-dppo')).toEqual(['/accounting/nonprofit-dppo'])
    expect(active('/accounting/periods/7/closing')).toEqual(['/accounting/periods'])
    expect(active('/accounting/periods')).toEqual(['/accounting/periods'])
  })
})
