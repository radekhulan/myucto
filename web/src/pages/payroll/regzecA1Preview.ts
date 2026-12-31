import type { PayrollEmploymentJmhzEvidenceOptions } from '@/api/payroll'
import { formatDate } from '@/composables/useFormat'
import { healthInsurerName } from '@/utils/healthInsurers'
import { registrationA1FieldLabel } from './registrationA1FieldLabels'

type Options = PayrollEmploymentJmhzEvidenceOptions
type Translator = (key: string, values?: Record<string, unknown>) => string
const prefix = 'payroll.submissions.queue.regzec_preview'
const address = { str: 'street', num: 'house_number', onum: 'orientation_number', pnu: 'postal_code', cit: 'city', ruianpoint: 'ruian_point', cnt: 'country_code' }
const sections: Record<string, string> = {
  adr: 'permanent_address', fdr: 'czech_residence_address', cdr: 'contact_address',
  rdr: 'tax_residency.residence_address', taxidrezid: 'tax_residency', proofid: 'proof_identity',
  job: 'employment', prof: 'employment', position: 'employment', forin: 'foreign_insurance',
  pens: 'pension', fact: 'facts', nocitizen: 'foreign_worker', forinreg: 'foreign_legislation',
}
const attributes: Record<string, Record<string, string>> = {
  name: { sur: 'identity.last_name', fir: 'identity.first_name', tit: 'title', ona: 'previous_surnames' },
  birth: { dat: 'identity.birth_date', nam: 'identity.birth_surname', cit: 'identity.birth_place', stat: 'identity.birth_country_code' },
  stat: { mal: 'identity.sex', cnt: 'identity.citizenship_country_code' },
  client: { bno: 'birth_no', vcp: 'vcp' },
  employee: { dep: 'office', act: 'action' },
  comp: { nam: 'employer_name', vs: 'employer_symbol' },
  adr: address, fdr: address, cdr: address, rdr: address,
  taxidrezid: { type: 'identifier_type', num: 'identifier', stat: 'country_code' },
  proofid: { type: 'type_code', num: 'number', foreigninst: 'foreign_issuer', stat: 'country_code' },
  job: {
    fro: 'actual_start_on', rel: 'activity_code', relDetail: 'relationship_detail_code', sme: 'small_scale',
    contractfro: 'contract_start_on', relat: 'employment_status_code', workmode: 'work_mode_code',
    cont: 'continuous_operation', place: 'prevailing_workplace_code', preplace: 'expected_workplaces',
    contractplace: 'contract_workplace', cit: 'workplace_city', municode: 'workplace_municipality_code',
  },
  prof: { clas: 'profession_code', edu: 'required_education_code' },
  position: { name: 'position_name', lead: 'leadership' },
  forin: { cur: 'current', nam: 'name', str: 'street', num: 'house_number', onum: 'orientation_number', pnu: 'postal_code', cit: 'city', cnt: 'country_code', id: 'identifier', sec: 'sector' },
  pens: { typ: 'type_code', tak: 'received_from', early: 'early_retirement', reducedAge: 'reduced_retirement_age' },
  insh: { cnr: 'health_insurance_code' },
  fact: { ztp: 'disability_card', highedu: 'highest_education_code' },
  healtrest: { type: 'restriction_type', fro: 'restriction_from', to: 'restriction_to' },
  nocitizen: {
    freeacc: 'free_access', perm: 'free_access_reason_code', permtype: 'permit_type_code',
    issue: 'issuing_labour_office_code', permid: 'permit_identifier', permfro: 'permit_from',
    permto: 'permit_to', stayvalidfro: 'stay_valid_from', stayvalidto: 'stay_valid_to',
  },
  forinreg: { juris: 'applies', state: 'country_code' },
  attach: { name: 'attachment_name', desc: 'attachment_description', data: 'attachment_data' },
}

export interface RegzecA1Field {
  id: string
  key: string
  value: string
  occurrence: number | null
}

export interface RegzecA1Preview {
  form: 'REGZEC25' | 'REGZEC27'
  version: string
  assembledOn: string | null
  startOn: string | null
  fields: RegzecA1Field[]
}

export function parseRegzecA1Preview(xml: string): RegzecA1Preview {
  if (/<!DOCTYPE/i.test(xml)) throw new Error('Invalid REGZEC XML')
  const parsed = new DOMParser().parseFromString(xml, 'application/xml')
  const root = parsed.documentElement
  const ns = root.namespaceURI
  const form = ns === 'http://schemas.cssz.cz/REGZEC/2027' ? 'REGZEC27' : 'REGZEC25'
  const employees = Array.from(root.getElementsByTagNameNS(ns, 'employee'))
  const employee = employees[0]
  if (root.localName !== 'REGZEC'
    || (ns !== 'http://schemas.cssz.cz/REGZEC/2025' && ns !== 'http://schemas.cssz.cz/REGZEC/2027')
    || employees.length !== 1 || employee?.getAttribute('act') !== '1') {
    throw new Error('Invalid REGZEC A1 XML')
  }

  const fields: RegzecA1Field[] = []
  function collect(element: Element, path: string, occurrence: number | null): void {
    const tag = element.localName
    for (const attr of Array.from(element.attributes)) {
      if (attr.namespaceURI !== null || (tag === 'employee' && ['sqnr', 'dat'].includes(attr.name))) continue
      const leaf = attributes[tag]?.[attr.localName]
      const section = sections[tag]
      const key = leaf === undefined
        ? path + '/@' + attr.name
        : section === undefined ? leaf : section + '.' + leaf
      fields.push({ id: path + '/@' + attr.name, key, value: attr.value, occurrence })
    }
    const children = Array.from(element.children)
    if (children.length === 0 && element.textContent?.trim()) {
      fields.push({ id: path, key: path, value: element.textContent.trim(), occurrence })
    }
    const seen = new Map<string, number>()
    for (const child of children) {
      const name = child.localName
      const index = (seen.get(name) ?? 0) + 1
      seen.set(name, index)
      const repeated = ['attach', 'healtrest'].includes(name)
      collect(child, path + '/' + name + (repeated || index > 1 ? '[' + index + ']' : ''), repeated ? index : occurrence)
    }
  }
  collect(employee, 'employee', null)

  return {
    form, version: root.getAttribute('version') ?? '',
    assembledOn: employee.getAttribute('dat'),
    startOn: employee.getElementsByTagNameNS(ns, 'job')[0]?.getAttribute('fro') ?? null,
    fields,
  }
}

export function regzecA1Label(field: RegzecA1Field, t: Translator): string {
  let label = field.key
  if (!label.includes('/')) {
    const formLabel = registrationA1FieldLabel(label, t)
    label = formLabel !== label ? formLabel : t(prefix + '.fields.' + label)
  }
  return field.occurrence === null ? label : label + ' (' + field.occurrence + ')'
}

const codebooks: Record<string, keyof Options> = {
  'employment.activity_code': 'activity_codes',
  'employment.relationship_detail_code': 'relationship_detail_codes',
  'employment.required_education_code': 'education_levels',
  'employment.work_mode_code': 'work_mode_codes',
  'employment.prevailing_workplace_code': 'workplace_progress_codes',
  'facts.highest_education_code': 'education_levels',
  'pension.type_code': 'pension_type_codes',
  'proof_identity.type_code': 'proof_identity_type_codes',
  'tax_residency.identifier_type': 'tax_identifier_types',
  'foreign_worker.free_access_reason_code': 'foreign_worker_free_access_reason_codes',
  'foreign_worker.permit_type_code': 'foreign_worker_permit_type_codes',
  'foreign_worker.issuing_labour_office_code': 'labour_office_codes',
  restriction_type: 'health_restriction_type_codes',
}
const flagKeys = new Set([
  'employment.small_scale', 'employment.continuous_operation', 'employment.leadership',
  'facts.disability_card', 'pension.early_retirement', 'pension.reduced_retirement_age',
  'foreign_worker.free_access', 'foreign_legislation.applies',
])

export function regzecA1DisplayValue(
  field: RegzecA1Field,
  document: RegzecA1Preview,
  t: Translator,
  options: Options | null,
  professionNames: Readonly<Record<string, string>>,
): string {
  const { key, value } = field
  if (key === 'attachment_data') {
    const padding = value.endsWith('==') ? 2 : value.endsWith('=') ? 1 : 0
    return t(prefix + '.attachment_bytes', { size: Math.max(0, Math.floor(value.length * 3 / 4) - padding) })
  }

  if (/^\d{4}-\d{2}-\d{2}$/u.test(value)) return formatDate(value)

  let label: string | null | undefined
  if (key === 'action') label = t(prefix + '.action_a1')
  else if (key === 'health_insurance_code') label = healthInsurerName(value)
  else if (key === 'identity.sex' && (value === 'M' || value === 'Ž')) label = t(prefix + (value === 'M' ? '.male' : '.female'))
  else if (flagKeys.has(key) && (value === 'A' || value === 'N')) label = t(value === 'A' ? 'common.yes' : 'common.no')
  else if (key === 'foreign_insurance.current' && (value === 'P' || value === 'S')) {
    label = t(value === 'P' ? 'payroll.people.registration.a1.foreign_insurance.current_last'
      : 'payroll.people.registration.a1.foreign_insurance.current_present')
  } else if (key === 'foreign_insurance.sector' && /^0[1-8]$/u.test(value)) {
    label = t('payroll.people.registration.a1.foreign_insurance.sector_option.' + value)
  }
  else if (key === 'employment.profession_code') label = professionNames[document.form + ':' + value]
  else if (options) {
    const optionsKey = key.endsWith('country_code') ? 'countries' : codebooks[key]
    let codes = optionsKey ? options[optionsKey] : undefined
    if (key === 'employment.employment_status_code') {
      const revision = options.employment_status_revision
      codes = document.form === 'REGZEC27' ? options.from_2027?.employment_status_codes
        : revision && document.startOn && document.startOn >= revision.effective_from
          ? revision.options : options.employment_status_codes
    }
    if (key === 'foreign_worker.free_access_reason_code' && document.form === 'REGZEC27') {
      codes = [...options.foreign_worker_free_access_reason_codes, ...(options.from_2027?.free_access_reason_codes ?? [])]
    }
    if (Array.isArray(codes)) label = (codes as Array<{ code: string; label: string }>).find(code => code.code === value)?.label
  }
  return label ? value + ' · ' + label : value
}

export function regzecA1Comparison(frozen: RegzecA1Preview, current: RegzecA1Preview | null) {
  const previous = new Map(frozen.fields.map(field => [field.id, field]))
  const latest = new Map(current?.fields.map(field => [field.id, field]) ?? [])
  return Array.from(new Set([...previous.keys(), ...latest.keys()]), id => {
    const before = previous.get(id) ?? null
    const after = latest.get(id) ?? null
    return { id, before, after, changed: current !== null && before?.value !== after?.value }
  })
}
