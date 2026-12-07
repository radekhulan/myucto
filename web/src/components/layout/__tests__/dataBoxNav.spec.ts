import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const workspaceRoutes = readFileSync(
  resolve(process.cwd(), 'src/router/workspaceRoutes.ts'),
  'utf8',
)

const appLayout = readFileSync(
  resolve(process.cwd(), 'src/components/layout/AppLayout.vue'),
  'utf8',
)

describe('navigace datové schránky', () => {
  const ITEM = "{ to: '/admin/databox', label: t('nav.databox'), icon: ICONS.documents, permission: 'settings.signing' as PermissionKey }"

  it('skrývá položku bez práva k zápisu stejně jako samotná routa', () => {
    expect(appLayout).toContain("if (path === '/admin/databox') return 'settings.signing'")
    expect(appLayout).toContain("if (item.to.startsWith('/admin/databox')) return auth.canWrite('settings.signing')")
  })

  it('v Daních stojí hned za EPO podáním a archívem, i pro firmu bez mezd', () => {
    const payrollStart = appLayout.indexOf('const items = payrollMenuItems(')
    const taxDatabox = appLayout.indexOf(ITEM)
    const taxSubmissions = appLayout.lastIndexOf("{ to: '/reports/submissions'", taxDatabox)
    expect(taxSubmissions).toBeGreaterThan(-1)
    expect(taxDatabox).toBeGreaterThan(taxSubmissions)
    // Daňová položka leží mimo blok mezd, takže ji firma bez mezd uvidí.
    expect(taxDatabox).toBeLessThan(payrollStart)
    expect(appLayout.slice(taxSubmissions, taxDatabox).match(/\{ to: '/g)).toHaveLength(1)
    expect(appLayout.split(ITEM)).toHaveLength(2)
  })

  it('routa nevyžaduje mzdy, právo settings.signing zůstává', () => {
    const route = workspaceRoutes.split(/\r?\n/).find(line => line.includes("name: 'admin-databox'")) ?? ''
    expect(route).not.toBe('')
    expect(route).not.toContain('requiresPayroll')
    const policy = readFileSync(resolve(process.cwd(), 'src/router/index.ts'), 'utf8')
    expect(policy).toContain("'admin-databox': ['settings.signing', 'write']")
  })
})
