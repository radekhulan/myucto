import type { GastroTicket } from '@/api/posGastro'

export function printKitchenTicket(
  ticket: GastroTicket,
  title: string,
  mode: string,
  printLabel: string,
  quantity: Intl.NumberFormat,
  instructions?: (item: GastroTicket['items'][number]) => string[],
): boolean {
  const popup = window.open('', '_blank')
  if (!popup) return false
  popup.opener = null

  const doc = popup.document
  doc.documentElement.lang = document.documentElement.lang
  doc.title = title
  const style = doc.createElement('style')
  style.textContent = `
    @page { margin: 3mm; }
    body { font: 14px/1.35 system-ui, sans-serif; margin: 0 auto; max-width: 72mm; overflow-wrap: anywhere; }
    h1 { font-size: 16px; }
    ul { list-style: none; padding: 0; }
    li { border-top: 1px dashed; padding: 5px 0; break-inside: avoid; }
    li p { margin: 0; }
    button { font: inherit; margin: 12px 0; min-height: 44px; }
    @media print { button { display: none; } }
  `
  doc.head.append(style)

  const print = doc.createElement('button')
  print.textContent = printLabel
  print.addEventListener('click', () => popup.print())

  const heading = doc.createElement('h1')
  heading.textContent = title
  const table = doc.createElement('p')
  table.textContent = `${ticket.zone} · ${ticket.label}`
  const orderInfo = doc.createElement('p')
  orderInfo.textContent = `${ticket.sent_at.slice(11, 16)} · ${mode}`
  const items = doc.createElement('ul')
  for (const item of ticket.items) {
    const row = doc.createElement('li')
    const name = doc.createElement('strong')
    name.textContent = `${quantity.format(Number(item.quantity))} ${item.unit} ${item.description}`
    row.append(name)
    for (const instruction of instructions?.(item) ?? []) {
      const detail = doc.createElement('p')
      const emphasis = doc.createElement('strong')
      emphasis.textContent = instruction
      detail.append(emphasis)
      row.append(detail)
    }
    if (item.note) {
      const note = doc.createElement('p')
      note.textContent = item.note
      row.append(note)
    }
    items.append(row)
  }
  doc.body.append(heading, table, orderInfo, items, print)
  popup.focus()
  popup.print()
  return true
}
