export function fundingCents(value: string): number | null {
 const text = value.trim().replace(',', '.')
 const match = /^(\d{1,13})(?:\.(\d{1,2}))?$/.exec(text)
 if (!match) return null
 const amount = BigInt(match[1]!) * 100n + BigInt((match[2] || '').padEnd(2, '0'))
 return amount > 0n && amount <= 999999999999999n ? Number(amount) : null
}

/** Jako {@link fundingCents}, navíc přijme nulu (vyřazení nákladu ruční částkou). */
export function fundingCentsOrZero(value: string): number | null {
 return /^0+(?:[.,]0{1,2})?$/.test(value.trim()) ? 0 : fundingCents(value)
}
