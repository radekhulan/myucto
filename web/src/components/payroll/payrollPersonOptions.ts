import type { PayrollPersonSearchOption } from './PayrollPersonSearchSelect.vue'

export function payrollPersonOptions(employments: readonly {
  employee_id: number
  full_name: string
  code: string
}[]): PayrollPersonSearchOption[] {
  const people = new Map<number, { name: string, codes: Set<string> }>()
  for (const item of employments) {
    const person = people.get(item.employee_id) ?? { name: item.full_name, codes: new Set<string>() }
    if (item.code) person.codes.add(item.code)
    people.set(item.employee_id, person)
  }
  return Array.from(people, ([value, person]) => ({
    value,
    label: person.name,
    secondary: Array.from(person.codes).join(' · '),
  }))
}
