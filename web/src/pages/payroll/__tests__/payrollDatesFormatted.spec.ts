import { readFileSync, readdirSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const ROOTS = ['src/pages/payroll', 'src/components/payroll'].map(path => resolve(process.cwd(), path))
const ISO_FIELD = String.raw`[\w.?!\[\]]*(?:_on|_from|_to|_date|_until|_through)\b(?:\s*\?\?\s*'[^']*')?`
const INTERPOLATION = new RegExp(String.raw`\{\{[^}]*?(?:^|[\s:?(+])(?<!formatDate\()(${ISO_FIELD})\s*\}\}`, 'g')
const MESSAGE_PARAMETER = new RegExp(String.raw`\bt\([^)]*?\b(?:date|from|to|on|since|until|start|end|day)\s*:\s*(${ISO_FIELD})\s*[,}]`, 'g')

function vueFiles(root: string): string[] {
  return readdirSync(root, { withFileTypes: true }).flatMap((entry) => {
    const path = join(root, entry.name)
    if (entry.isDirectory()) return entry.name === '__tests__' ? [] : vueFiles(path)
    return entry.name.endsWith('.vue') ? [path] : []
  })
}

function rawDates(source: string): string[] {
  return [INTERPOLATION, MESSAGE_PARAMETER]
    .flatMap(pattern => [...source.matchAll(pattern)].map(match => match[1]))
}

describe('datum ve mzdách', () => {
  it('kontrola pozná neformátované datum a formátované nechá být', () => {
    expect(rawDates('{{ row.valid_from }} – {{ t("open") }}')).toEqual(['row.valid_from'])
    expect(rawDates("{{ t('common.save', { date: item.checked_on ?? '—' }) }}")).toHaveLength(1)
    expect(rawDates("{{ formatDate(row.valid_from) }} {{ t('common.save', { date: formatDate(item.checked_on) }) }}"))
      .toEqual([])
  })

  it('žádná obrazovka neukazuje datum ve tvaru z databáze', () => {
    const files = ROOTS.flatMap(vueFiles)
    expect(files.length).toBeGreaterThan(50)
    const offenders = files.flatMap(file => rawDates(readFileSync(file, 'utf8'))
      .map(expression => `${file.split('/src/')[1]}: ${expression}`))
    expect(offenders).toEqual([])
  })
})
