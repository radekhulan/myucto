import { describe, expect, it } from 'vitest'
import { createPosScanBuffer } from './scanBuffer'

describe('rychlá dávka znaků ze čtečky', () => {
  it('vrátí každý celý kód včetně opakování a úvodních nul', () => {
    const buffer = createPosScanBuffer()
    for (const start of [100, 400]) {
      for (const [index, key] of [...'0012876'].entries()) {
        expect(buffer.accept(key, start + index * 6)).toBeUndefined()
      }
      expect(buffer.accept('Enter', start + 45)).toBe('0012876')
    }
  })

  it('ignoruje běžné psaní, izolovaný Enter a neúplné dávky po změně fokusu', () => {
    const buffer = createPosScanBuffer()
    for (const [index, key] of [...'456789'].entries()) buffer.accept(key, index * 130)
    expect(buffer.accept('Enter', 800)).toBeUndefined()
    for (const [index, key] of [...'A-01'].entries()) buffer.accept(key, 1000 + index * 8)
    buffer.clear()
    expect(buffer.accept('Enter', 1032)).toBeUndefined()
  })
})
