import { existsSync, readFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { manualChapter, manualHelpHref } from '@/config/manualChapters'

function menuPaths(): string[] {
  const source = readFileSync(
    resolve(process.cwd(), 'src', 'components', 'layout', 'AppLayout.vue'),
    'utf8',
  )
  const paths = [...source.matchAll(/\b(?:to|newTo):\s*['"](\/[^'"]*)['"]/g)]
    .map(match => match[1]!.split(/[?#]/, 1)[0]!)
    .filter(path => path !== '/manual')

  return [...new Set(paths)].sort()
}

describe('contextual manual for application menu', () => {
  it('opens the concrete webhook section only on the webhook tab', () => {
    const target = '/manual?ch=103_API#103927-odchozi-webhooky'
    expect(manualHelpHref('/admin/integrations', 'webhooks')).toBe(target)
    expect(manualHelpHref('/admin/integrations/', 'webhooks', 'https://accounting.example.test')).toBe(`https://accounting.example.test${target}`)
    expect(manualHelpHref('/admin/integrations', 'ai')).toBe('/manual?ch=96_Nastaveni')
  })

  it('opens the OSS threshold section from its report', () => {
    expect(manualHelpHref('/reports/oss-threshold', undefined)).toBe('/manual?ch=45_OSS#45103-sledovani-prahu-v-aplikaci')
    expect(manualHelpHref('/reports/oss', undefined)).toBe('/manual?ch=45_OSS')
  })

  it('maps every literal menu and create-action path to an existing chapter', () => {
    const manualDir = resolve(process.cwd(), '..', 'manual')
    const missing = menuPaths().filter(path => manualChapter(path) === undefined)
    expect(missing).toEqual([])

    for (const path of menuPaths()) {
      const chapter = manualChapter(path)!
      expect(existsSync(join(manualDir, `${chapter}.md`)), `${path} -> ${chapter}`).toBe(true)
    }
  })

  it.each([
    ['/imports', '21_Importy'],
    ['/imports/stereo-nx', '21_Importy'],
    ['/imports/checks', '126_Kontrola_dat_po_prevodu'],
    ['/imports/checks/tax_document_advance_link', '126_Kontrola_dat_po_prevodu'],
    ['/other-items', '52_Ucetni_denik'],
    ['/other-items/new', '52_Ucetni_denik'],
    ['/accounting/internal-documents', '52_Ucetni_denik'],
    ['/accounting/ai-assistant', '123_AI_asistent'],
    ['/accounting/accruals', '125_Casove_rozliseni'],
    ['/accounting/accruals/new', '125_Casove_rozliseni'],
    ['/accounting/accruals/12', '125_Casove_rozliseni'],
    ['/accounting/accruals/12/edit', '125_Casove_rozliseni'],
    ['/accounting/accruals/takeover', '125_Casove_rozliseni'],
    ['/accounting/accrualsx', '73_Ucetni_nastroje'],
    ['/accounting/internal-documents/12/edit', '52_Ucetni_denik'],
    ['/accounting/journal-rebook', '52_Ucetni_denik'],
    ['/accounting/posting-backfill', '52_Ucetni_denik'],
    ['/accounting/journal', '52_Ucetni_denik'],
    ['/accounting/journal-rebookx', '73_Ucetni_nastroje'],
    ['/accounting/nonprofit-membership', '120_Clenove_a_clenske_prispevky'],
    ['/accounting/nonprofit-membership/', '120_Clenove_a_clenske_prispevky'],
    ['/reports/cnb-rate-audit', '46_Ucetni_kontroly_a_inventarizace'],
    ['/reports/invoice-series-completeness', '46_Ucetni_kontroly_a_inventarizace'],
    ['/reports/vat-coefficient', '41_Vykazy_DPH'],
    ['/reports/s46', '41_Vykazy_DPH'],
    ['/hosting', '104_Licence_a_aktivace'],
    ['/admin/databox', '97_Datova_schranka'],
    ['/admin/isds-gateway', '98_Odesilaci_brana_ISDS'],
    ['/isds-gateway/callback', '98_Odesilaci_brana_ISDS'],
    ['/admin/diagnostics', '999_Reseni_problemu'],
    ['/admin/support', '999_Reseni_problemu'],
    ['/admin/bank-rule-templates', '65_Sablony'],
    ['/admin/instance', '96_Nastaveni'],
    ['/instance-admin', '96_Nastaveni'],
    ['/instance-admin/smtp', '96_Nastaveni'],
    ['/instance-admin/profile', '08_Prihlaseni'],
    ['/instance-admin/profile/totp', '08_Prihlaseni'],
  ])('uses the subject-specific chapter for %s', (path, chapter) => {
    expect(manualChapter(path)).toBe(chapter)
  })
})
