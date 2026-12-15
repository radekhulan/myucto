import { readdirSync, readFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

/**
 * Architektonická brána: každá stránka rout `…/new` a `…/edit` hlídá neuložené změny
 * (useUnsavedGuard přímo, nebo useDocumentWorkEditor, který ho pro samostatně otevřený
 * editor zapíná). Výjimka patří komponentě a musí mít důvod.
 */
const SRC = resolve(__dirname, '../..')

/** Routa jen obaluje editor, guard má vložená komponenta. */
const DELEGATES: Record<string, string> = {
  '@/pages/purchase-invoices/InvoiceEditorRoute.vue': '@/pages/purchase-invoices/InvoiceEditor.vue',
}

const ALLOWLIST: Record<string, string> = {
  '@/pages/company/PaymentCardDetail.vue': 'Detail karty s formulářem v jedné stránce; nová karta se po uložení přepne na detail, rozepsaný stav zatím nehlídá.',
  '@/pages/stock/PurchaseOrderDetail.vue': 'Detail objednávky s akcemi workflow; hlídání rozepsané hlavičky odděleně od akcí detailu zatím není navržené.',
  '@/pages/stock/SalesOrderDetail.vue': 'Detail prodejní objednávky s akcemi workflow; hlídání rozepsané hlavičky odděleně od akcí detailu zatím není navržené.',
}

function sourceOf(alias: string): string {
  return readFileSync(join(SRC, alias.replace(/^@\//, '')), 'utf8')
}

function guarded(alias: string): boolean {
  const source = sourceOf(alias)
  return /\buseUnsavedGuard\(/.test(source)
    || (/\buseDocumentWorkEditor\(/.test(source) && !/standaloneGuard:\s*false/.test(source))
}

function editorRoutes(): Array<{ path: string, component: string }> {
  const dir = join(SRC, 'router')
  const routes: Array<{ path: string, component: string }> = []
  for (const file of readdirSync(dir).filter(name => name.endsWith('.ts'))) {
    for (const line of readFileSync(join(dir, file), 'utf8').split('\n')) {
      const match = /path:\s*'([^']+)'.*?import\('(@\/[^']+\.vue)'\)/.exec(line)
      if (match && /(^|\/)(new|edit)($|\/)/.test(match[1]!)) routes.push({ path: match[1]!, component: match[2]! })
    }
  }
  return routes
}

describe('hlídání neuložených změn v editorech', () => {
  it('najde routy editorů (kontrola, že parser nečte prázdno)', () => {
    const components = new Set(editorRoutes().map(route => route.component))
    expect(components.has('@/pages/invoices/InvoiceEditor.vue')).toBe(true)
    expect(components.size).toBeGreaterThan(15)
  })

  it('každá komponenta rout */new a */edit používá useUnsavedGuard nebo má výjimku s důvodem', () => {
    const missing = editorRoutes()
      .filter(route => !ALLOWLIST[route.component])
      .filter(route => !guarded(DELEGATES[route.component] ?? route.component))
      .map(route => `${route.path} → ${route.component}`)
    expect(missing).toEqual([])
  })

  it('výjimky odpovídají skutečným routám a pořád nejsou hlídané', () => {
    const components = new Set(editorRoutes().map(route => route.component))
    for (const [component, reason] of Object.entries(ALLOWLIST)) {
      expect(components.has(component), component).toBe(true)
      expect(reason.length).toBeGreaterThan(20)
      expect(guarded(component), `${component} už guard má, odeberte výjimku`).toBe(false)
    }
  })
})
