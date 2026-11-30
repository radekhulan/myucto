export function normalizePdfPageRanges(value: string, pageCount: number): string[] | null {
  const ranges: string[] = []
  let nextPage = 1
  for (const token of value.trim().split(/[\n,]\s*/)) {
    const match = /^([1-9]\d*)(?:\s*[-–]\s*([1-9]\d*))?$/.exec(token.trim())
    if (!match) return null
    const first = Number(match[1])
    const last = Number(match[2] ?? match[1])
    if (first !== nextPage || last < first || last > pageCount) return null
    ranges.push(first === last ? String(first) : `${first}-${last}`)
    nextPage = last + 1
  }
  return nextPage === pageCount + 1 && ranges.length >= 2 ? ranges : null
}
