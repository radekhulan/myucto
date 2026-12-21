import type {
  J6DecisionFactField, J6DecisionKind, J6DecisionRequires, J6DecisionSchema, J6DecisionTitleFields, J6DecisionTopField,
  J6DecisionTopKey, J6SourceRow, J6TaxDecision,
} from '@/api/nonprofitTaxJ6Types'
import type { J6SourceView } from './j6SourceView'

/** Hodnota pole ve formuláři: boolean jako 'true' | 'false', částka jako text v Kč, prázdné = nevyplněno. */
export type J6FormValues = Record<string, string>

/**
 * Větev schématu pro řádek podkladu. Určuje ji server (`decision_kinds`, stejná funkce jako pravidla);
 * null = řádek, který pravidla neznají, editor pak nic nenabídne.
 */
export function decisionKindOf(view: J6SourceView | null | undefined): J6DecisionKind | null {
  return view?.decisionKind?.decision_kind ?? null
}

/** Přípustné tituly řádku; SVJ platba podle svého právního podkladu jediný (nebo žádný, když podklad titul nemá). */
export function titlesFor(schema: J6DecisionSchema | null | undefined, kind: J6DecisionKind | null, view?: J6SourceView | null): string[] {
  if (!schema || !kind) return []
  if (kind === 'svj_owner') {
    // Fixní titul platí, jen když ho postavení konceptu připouští (spolek s platbou z modulu nemovitostí ho nemá).
    const fixed = view?.decisionKind?.decision_title_fixed
    return fixed && (schema.svj_owner?.titles ?? []).includes(fixed) ? [fixed] : []
  }
  return schema[kind]?.titles ?? []
}

export function fieldsFor(schema: J6DecisionSchema | null | undefined, kind: J6DecisionKind | null, title: string): J6DecisionTitleFields | null {
  if (!schema || !kind || !title) return null
  return schema[kind]?.title_fields?.[title] ?? null
}

/** Hodnota podmínky `requires` ve formuláři (fakt, pole rozhodnutí) nebo na řádku podkladu (`source.a.b`). */
function conditionValue(key: string, values: J6FormValues, row: J6SourceRow | null | undefined): unknown {
  if (key.startsWith('source.')) {
    let value: unknown = row
    for (const part of key.slice('source.'.length).split('.')) {
      value = value !== null && typeof value === 'object' ? (value as Record<string, unknown>)[part] : undefined
    }
    return value
  }
  const raw = values[key]
  return raw === 'true' ? true : raw === 'false' ? false : raw
}

export function conditionsHold(requires: J6DecisionRequires | undefined, values: J6FormValues, row: J6SourceRow | null | undefined): boolean {
  return Object.entries(requires ?? {}).every(([key, expected]) => {
    const actual = conditionValue(key, values, row)
    return expected === null ? actual === undefined || actual === null || actual === '' : actual === expected
  })
}

/** Pole s vlastním ovládáním v editoru: odkaz na přijetí, skupina a vnořené pole (`receipt.regime`). */
export function ownControl(field: J6DecisionFactField): boolean {
  return !!field.control || field.key.includes('.')
}

/**
 * Aktivní fakta titulu. Pole s alternativami `when` je aktivní, když platí aspoň jedna z nich, a povinné, když je povinná
 * některá splněná; jinak se nenabízí ani neposílá.
 */
export function activeFacts(fields: J6DecisionTitleFields | null, values: J6FormValues, row: J6SourceRow | null | undefined): J6DecisionFactField[] {
  const active: J6DecisionFactField[] = []
  for (const field of fields?.facts ?? []) {
    if (!conditionsHold(field.requires, values, row)) continue
    if (!field.when) {
      active.push(field)
      continue
    }
    const held = field.when.filter(option => conditionsHold(option.requires, values, row))
    if (held.length) active.push({ ...field, required: held.some(option => option.required) })
  }
  return active
}

export function topField(fields: J6DecisionTitleFields | null, key: J6DecisionTopKey, values: J6FormValues, row: J6SourceRow | null | undefined): J6DecisionTopField | null {
  const field = fields?.top?.[key]
  return field && field.allowed && conditionsHold(field.requires, values, row) ? field : null
}

type J6ValuesField = { type: string; values?: (string | number | boolean)[]; values_by?: J6DecisionTopField['values_by'] }

/**
 * Hodnoty pole, které připouští schéma (u ano/ne jako 'true' | 'false'). S formulářem i podle `values_by` (způsob zdanění
 * podle konečného režimu): bez vyplněného pole, na kterém hodnoty závisí, se nenabízí nic, jinak jen hodnoty z mapy.
 */
export function allowedValues(field: J6ValuesField, all: string[] = [], values?: J6FormValues): string[] {
  let list = field.values?.length ? field.values.map(value => String(value)) : field.type === 'boolean' ? ['true', 'false'] : all
  for (const [key, map] of Object.entries((values && field.values_by) ?? {})) {
    const allowed = (map[values![key] ?? ''] ?? []).map(value => String(value))
    list = list.filter(value => allowed.includes(value))
  }
  return list
}

/** Uložená fakta rozhodnutí jako hodnoty formuláře (bez odkazu na přijetí, ten má vlastní ovládání). */
export function factValues(facts: J6TaxDecision['facts'], centsText: (cents: number) => string, schemaFacts: J6DecisionFactField[] = []): J6FormValues {
  const values: J6FormValues = {}
  for (const [key, value] of Object.entries(facts ?? {})) {
    if (key === 'receipt' || value === null || typeof value === 'object') continue
    const cents = schemaFacts.find(field => field.key === key)?.type === 'cents' || key.endsWith('_cents')
    values[key] = typeof value === 'number' && cents ? centsText(value) : String(value)
  }
  return values
}

/**
 * Fakta k uložení podle schématu: jen aktivní pole s vyplněnou hodnotou, typově převedená. Uložená fakta mimo
 * schéma titulu (změna titulu, starší rozhodnutí) se neposílají: pravidla je nečtou a jen by mátla obnovu konceptu.
 */
export function factsPayload(active: J6DecisionFactField[], values: J6FormValues, parseCents: (text: string) => number): Record<string, string | number | boolean> {
  const facts: Record<string, string | number | boolean> = {}
  for (const field of active) {
    if (ownControl(field)) continue
    const raw = (values[field.key] ?? '').trim()
    if (raw === '') continue
    facts[field.key] = field.type === 'boolean' ? raw === 'true' : field.type === 'cents' ? parseCents(raw) : raw
  }
  return facts
}

/** Povinná aktivní pole bez hodnoty (fakta i pole rozhodnutí); pole s vlastním ovládáním (`ownControl`) hlídá editor zvlášť. */
export function missingRequired(fields: J6DecisionTitleFields | null, values: J6FormValues, row: J6SourceRow | null | undefined): string[] {
  const missing: string[] = []
  for (const field of activeFacts(fields, values, row)) {
    if (field.required && !ownControl(field) && (values[field.key] ?? '').trim() === '') missing.push(field.key)
  }
  for (const key of ['evidence', 'legal_basis', 'deductible_cents', 'final_regime', 'final_method'] as const) {
    const field = topField(fields, key, values, row)
    if (field?.required && !(allowedValues(field, [], values).length === 1) && (values[key] ?? '').trim() === '') missing.push(key)
  }
  return missing
}
