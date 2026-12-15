import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import cs from '../cs.json'
import en from '../en.json'

/**
 * Placeholder nesmí vypadat jako vyplněný údaj (IČ, DIČ, číslo účtu, IBAN): uživatel by
 * pole považoval za vyplněné nebo by vzor opsal jako skutečná data. Ukázka je v pořádku,
 * když začíná „např." / „e.g.". Výjimky (formátové masky) patří do ALLOWLIST s důvodem.
 */
const ALLOWLIST: Record<string, string> = {
  'pages/admin/Integrations.vue:01234567-89ab-cdef-0123-456789abcdef': 'formátová maska UUID',
  'pages/reports/KontrolniHlaseniReport.vue:99999999/99/9999-99999-999999': 'formátová maska evidenčního čísla',
}

const DATA_LIKE: Array<[string, RegExp]> = [
  ['IBAN', /\b[A-Z]{2}\d{2}(?: ?[A-Z0-9]{4}){3,}/],
  ['DIČ', /\b[A-Z]{2}\d{8,10}\b/],
  ['číslo účtu', /\d+\/\d{4}\b/],
  ['IČ', /(?<![\d/])\d{8}(?!\d)/],
]
const EXAMPLE_PREFIX = /^\s*(např\.|e\.g\.)/i

function dataLike(value: string): string | null {
  if (EXAMPLE_PREFIX.test(value)) return null
  return DATA_LIKE.find(([, re]) => re.test(value))?.[0] ?? null
}

function placeholderMessages(node: unknown, path: string, out: Array<[string, string]>): Array<[string, string]> {
  if (typeof node === 'string') {
    if (/placeholder/i.test(path.split('.').pop() ?? '')) out.push([path, node])
  } else if (node && typeof node === 'object') {
    for (const [k, v] of Object.entries(node)) placeholderMessages(v, path ? `${path}.${k}` : k, out)
  }
  return out
}

function vueFiles(dir: string, out: string[] = []): string[] {
  for (const name of readdirSync(dir)) {
    const path = join(dir, name)
    if (statSync(path).isDirectory()) {
      if (name !== '__tests__' && name !== 'node_modules') vueFiles(path, out)
    } else if (name.endsWith('.vue')) out.push(path)
  }
  return out
}

describe('placeholdery nevypadají jako data', () => {
  it.each([['cs', cs], ['en', en]] as const)('%s: i18n klíče *placeholder*', (_locale, messages) => {
    const failures = placeholderMessages(messages, '', [])
      .map(([key, value]) => [key, value, dataLike(value)] as const)
      .filter(([, , kind]) => kind !== null)
      .map(([key, value, kind]) => `${key} = "${value}" (${kind})`)
    expect(failures).toEqual([])
  })

  it('atributy placeholder ve web/src', () => {
    const src = resolve(__dirname, '../..')
    const failures: string[] = []
    for (const file of vueFiles(src)) {
      const rel = file.slice(src.length + 1).split('\\').join('/')
      for (const m of readFileSync(file, 'utf8').matchAll(/(?<![:\w-])placeholder="([^"]*)"/g)) {
        const kind = dataLike(m[1])
        if (kind && !(`${rel}:${m[1]}` in ALLOWLIST)) failures.push(`${rel}: "${m[1]}" (${kind})`)
      }
    }
    expect(failures).toEqual([])
  })

  it('pozná údaje a pustí ukázku s „např."', () => {
    expect(dataLike('12345678')).toBe('IČ')
    expect(dataLike('CZ12345678')).toBe('DIČ')
    expect(dataLike('1000000005/0100')).toBe('číslo účtu')
    expect(dataLike('CZ65 0800 0000 1920 0014 5399')).toBe('IBAN')
    expect(dataLike('např. 12345678')).toBeNull()
    expect(dataLike('Název firmy')).toBeNull()
  })
})
