export const posScanMaxGap = 85
const maxLength = 120

export function createPosScanBuffer(minLength = 4) {
  let value = ''
  let last = 0

  function clear() {
    value = ''
    last = 0
  }

  return {
    clear,
    accept(key: string, timestamp: number) {
      if (timestamp - last > posScanMaxGap) clear()
      if (key === 'Enter') {
        const code = value.length >= minLength ? value : undefined
        clear()
        return code
      }
      if (!/^[\p{L}\p{N}._:/-]$/u.test(key)) {
        clear()
        return undefined
      }
      value += key
      last = timestamp
      if (value.length > maxLength) clear()
      return undefined
    },
  }
}
