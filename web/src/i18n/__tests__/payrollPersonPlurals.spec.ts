import { describe, expect, it } from 'vitest'
import cs from '@/i18n/cs.json'
import en from '@/i18n/en.json'

const ALWAYS_MANY = ['payout_defaults_bulk.truncated']

function countedPeople(node: unknown, path: string[] = []): Array<[string, string]> {
  if (typeof node === 'string') return /\{count\} (osob|people)\b/.test(node) ? [[path.join('.'), node]] : []
  if (node === null || typeof node !== 'object') return []
  return Object.entries(node).flatMap(([key, value]) => countedPeople(value, [...path, key]))
}

describe('mzdové texty s počtem osob', () => {
  it.each([['cs', cs.payroll], ['en', en.payroll]] as const)(
    '%s: každý text s počtem osob má tvary množného čísla',
    (_locale, messages) => {
      const texts = countedPeople(messages)
      expect(texts.length).toBeGreaterThan(5)
      expect(texts.filter(([path, text]) => !text.includes(' | ') && !ALWAYS_MANY.includes(path))).toEqual([])
    },
  )
})
