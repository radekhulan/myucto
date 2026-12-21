import type { StatementColumnAmounts, StatementColumnCell, StatementColumnPart } from '@/api/accounting'

/**
 * Rozloží řádky výkazu po účtech na dvě samostatné strany (aktiva a pasiva, náklady a výnosy).
 * Nic nepočítá, jen přeskupí hodnoty ze serveru. Obdoba tiskové třídy `StatementAccountSides`.
 */
export type StatementSide = 'left' | 'right'
export const STATEMENT_SIDES = ['left', 'right'] as const
export const AMOUNT_KEYS = ['ps', 'month', 'ytd', 'ks'] as const

export interface StatementGroup {
  /** `null` = rozvaha, jinak činnost výsledovky nebo `activities` (mezisoučet všech činností). */
  key: string | null
  left: StatementColumnCell[]
  right: StatementColumnCell[]
  left_total: StatementColumnAmounts | null
  right_total: StatementColumnAmounts | null
}

export interface StatementSides {
  groups: StatementGroup[]
  result: StatementColumnAmounts | null
  withResult: StatementColumnAmounts | null
  results: { key: string; amounts: StatementColumnAmounts }[]
  /** Skupiny daně a převodu podílu, ve kterých má strana účty. */
  extra: Record<StatementSide, string[]>
}

const EXTRA_GROUPS = ['tax', 'transfer']

function emptyGroup(key: string | null): StatementGroup {
  return { key, left: [], right: [], left_total: null, right_total: null }
}

export function splitStatementSides(part: StatementColumnPart): StatementSides {
  const out: StatementSides = { groups: [], result: null, withResult: null, results: [], extra: { left: [], right: [] } }
  for (const line of part.lines) {
    if (line.kind === 'section') {
      out.groups.push(emptyGroup(line.key))
    } else if (line.kind === 'cells') {
      if (!out.groups.length) out.groups.push(emptyGroup(null))
      const group = out.groups[out.groups.length - 1]!
      for (const side of STATEMENT_SIDES) if (line[side]) group[side].push(line[side])
    } else if (line.kind === 'result') {
      if (line.key === 'profit_row') out.result = line.amounts
      out.results.push({ key: line.key, amounts: line.amounts })
    } else if (line.key === 'section' && out.groups.length) {
      Object.assign(out.groups[out.groups.length - 1]!, { left_total: line.left, right_total: line.right })
    } else if (line.key === 'activities') {
      out.groups.push({ ...emptyGroup('activities'), left_total: line.left, right_total: line.right })
    } else if (line.key === 'balance_with_result') {
      out.withResult = line.right
    }
  }
  for (const side of STATEMENT_SIDES) {
    out.extra[side] = out.groups.filter(g => EXTRA_GROUPS.includes(g.key ?? '') && g[side].length).map(g => g.key!)
  }
  return out
}

/**
 * Mezisoučet činností a skupiny pod ním má smysl ukazovat jen straně, která pod ním má účty daně
 * nebo převodu podílu; jinak by mezisoučet opakoval konečný součet.
 */
export function sideShowsGroup(sides: StatementSides, key: string | null, side: StatementSide): boolean {
  if (key === 'activities') return sides.extra[side].length > 0
  return key === null || !EXTRA_GROUPS.includes(key) || sides.extra[side].includes(key)
}

/** Řádky strany po sbalení tříd a syntetik; klíč třídy je `class:<třída>`, syntetiky `account:<id>`. */
export function visibleCells(cells: StatementColumnCell[], collapsed: ReadonlySet<string>): StatementColumnCell[] {
  let classHidden = false
  let accountHidden = false
  return cells.filter(cell => {
    if (cell.kind === 'class') {
      classHidden = collapsed.has(cellKey(cell))
      return true
    }
    if (cell.kind === 'synthetic') {
      accountHidden = collapsed.has(cellKey(cell))
      return !classHidden
    }
    return !classHidden && !accountHidden
  })
}

export function cellKey(cell: StatementColumnCell): string {
  return cell.kind === 'class' ? `class:${cell.class}` : `account:${cell.account_id}`
}

export type StatementDensity = 'regular' | 'dense'

export interface StatementColumnsLayout {
  /** Hodnota `grid-template-columns` společná všem řádkům výkazu. */
  template: string
  /** Šířka, pod kterou by se strana musela posouvat nebo lámat částky. */
  minWidth: number
}

const DENSITY = {
  regular: { digit: 7.9, other: 3.3, pad: 18, minAmount: 82, minAccount: 66, name: 190 },
  dense: { digit: 7.3, other: 3, pad: 14, minAmount: 72, minAccount: 60, name: 112 },
} as const

function textWidth(text: string, density: StatementDensity): number {
  // Znaménko je v písmu částek skoro stejně široké jako číslice, mezery a čárky jsou úzké.
  const digits = text.replace(/[^\d-]/g, '').length
  return digits * DENSITY[density].digit + (text.length - digits) * DENSITY[density].other
}

/** Sloupce částek podle nejdelší hodnoty obou stran, zbytek dostane název účtu. */
export function statementColumns(part: StatementColumnPart, format: (value: number) => string, density: StatementDensity): StatementColumnsLayout {
  const d = DENSITY[density]
  const rows: StatementColumnAmounts[] = [part.left_total, part.right_total]
  let codeWidth = 0
  let marked = false
  for (const line of part.lines) {
    if (line.kind === 'result') rows.push(line.amounts)
    else if (line.kind === 'total') rows.push(line.left, line.right)
    else if (line.kind === 'cells') {
      for (const side of STATEMENT_SIDES) {
        const cell = line[side]
        if (!cell) continue
        rows.push(cell)
        if (cell.kind === 'class') continue
        codeWidth = Math.max(codeWidth, textWidth(cell.account_code, density))
        marked ||= !!cell.spread
      }
    }
  }
  const amounts = AMOUNT_KEYS.map(key => Math.ceil(Math.max(d.minAmount, ...rows.map(r => textWidth(format(r[key]), density) + d.pad))))
  // Šipka sbalení (16 px), kód účtu, odsazení buňky a tečka u účtu s úpravou mimo deník.
  const account = Math.ceil(Math.max(d.minAccount, codeWidth + 16 + d.pad + (marked ? 10 : 0)))
  return {
    template: `${account}px minmax(0, 1fr) ${amounts.map(w => `${w}px`).join(' ')}`,
    minWidth: account + d.name + amounts.reduce((sum, w) => sum + w, 0),
  }
}

/** Mezera mezi kartami stran v px. */
export const SIDES_GAP = 20

export interface StatementArrangement {
  /** Strany stojí vedle sebe. */
  side: boolean
  density: StatementDensity
  /** Úzké zobrazení: účet a konečný stav na prvním řádku, ostatní částky pod nimi. */
  compact: boolean
  /** Uživatel chce strany vedle sebe, ale do šířky se nevejdou. */
  forced: boolean
}

/** Rozložení podle skutečné šířky výkazu (panel pracovní plochy bývá užší než okno). Šířka 0 = ještě nezměřeno. */
export function arrangeStatement(width: number, layout: 'side' | 'stack', regular: number, dense: number): StatementArrangement {
  if (layout === 'side') {
    if (width === 0 || width >= 2 * regular + SIDES_GAP) return { side: true, density: 'regular', compact: false, forced: false }
    if (width >= 2 * dense + SIDES_GAP) return { side: true, density: 'dense', compact: false, forced: false }
  }
  const forced = layout === 'side'
  if (width === 0 || width >= regular) return { side: false, density: 'regular', compact: false, forced }
  if (width >= dense) return { side: false, density: 'dense', compact: false, forced }
  return { side: false, density: 'regular', compact: true, forced }
}
