import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

const src = new URL('../src/', import.meta.url)
const manifest = JSON.parse(await readFile(new URL('../shared/client-route-policy.json', import.meta.url), 'utf8'))
const router = await readFile(new URL('router/index.ts', src), 'utf8')
const layout = await readFile(new URL('components/layout/AppLayout.vue', src), 'utf8')
const login = await readFile(new URL('pages/Login.vue', src), 'utf8')
const callback = await readFile(new URL('pages/DomainLoginCallback.vue', src), 'utf8')
const domainLogin = await readFile(new URL('security/domainLogin.ts', src), 'utf8')
const profile = await readFile(new URL('pages/PasswordChange.vue', src), 'utf8')
const lock = await readFile(new URL('components/SessionLockOverlay.vue', src), 'utf8')
const client = await readFile(new URL('api/client.ts', src), 'utf8')
const manualChapters = await readFile(new URL('config/manualChapters.ts', src), 'utf8')

test('shared manifest persists the audited client surface and legacy aliases', () => {
  // Přesný počet je brána proti nechtěnému rozšíření klientské plochy, ne
  // konstanta — s každou novou auditovanou routou se vědomě posouvá.
  //
  // 39 → 40: admin-approvals. Nejde o rozšíření práv, ale o srovnání manifestu
  // s backendem. `invoices.approval` má klientská role ve výchozí sadě dávno
  // (PermissionCatalog, 'client') a endpoint GET /api/admin/approvals jí byl
  // přístupný taky (RoutePermissionMap). Chybělo jen UI k funkci, kterou klient
  // přes API už měl — schvalování faktur je přitom právě to, co klient na
  // vlastní doméně dělá. Přístup dál drží permission na routě i na endpointu.
  //
  // 40 → 41: purchase-invoices-renumber. Klientskou plochu nerozšiřuje: je to
  // client_redirect — klienta na vlastní doméně přesměruje na seznam přijatých
  // faktur, přečíslování zůstává jen účetní (router guard i backend 403).
  // 41 → 42: purchase-invoice-ai-import. Klientské vytěžování vyžaduje
  // samostatné oprávnění; navigace navíc ověřuje dostupnost firemní AI.
  //
  // 42 → 44: bank-statements a bank-detail (#160). Čtení banky je pro klienta
  // volitelné; obě routy i jejich API vyžadují přidělené bankovní oprávnění.
  // Současně zahrnuje klientská podání i vlastní MCP připojení.
  // Šablony účtování výkazů sdílejí oprávnění Ceníku i na vlastní doméně.
  //
  // 61 → 62: profile-display (Předvolby zobrazení). Osobní předvolby vzhledu
  // přihlášeného uživatele pod oprávněním `profile`, které má i klient; data
  // firmy nezpřístupňuje.
  // 62 → 63: firemní komunikace klienta a účetní pod samostatným oprávněním.
  // 63 → 64: pravidelné předávání podkladů pod oprávněním documents.submit.
  assert.equal(manifest.routes.length, 64)
  assert.equal(new Set(manifest.routes.map(route => route.name)).size, 64)
  assert.deepEqual(
    manifest.routes.find(route => route.name === 'documents-messages'),
    {
      name: 'documents-messages',
      path_pattern: '^/documents/messages/?$',
      kind: 'permission',
      permission: 'documents.messages',
      access: 'read',
    },
  )
  assert.deepEqual(
    manifest.routes.find(route => route.name === 'documents-collection'),
    {
      name: 'documents-collection',
      path_pattern: '^/documents/collection/?$',
      kind: 'permission',
      permission: 'documents.submit',
      access: 'read',
    },
  )
  assert.deepEqual(
    manifest.routes.find(route => route.name === 'reports-submissions'),
    {
      name: 'reports-submissions',
      path_pattern: '^/reports/submissions/?$',
      kind: 'permission',
      permission: 'reports.submissions',
      access: 'read',
    },
  )
  assert.deepEqual(
    manifest.routes.find(route => route.name === 'purchase-invoice-ai-import'),
    {
      name: 'purchase-invoice-ai-import',
      path_pattern: '^/purchase-invoices/ai-import/?$',
      kind: 'permission',
      permission: 'purchase_invoices.extract',
      access: 'write',
    },
  )
  assert.deepEqual(
    manifest.routes.slice(-3).map(route => route.name),
    ['data-exchange', 'admin-export', 'admin-import'],
  )
})

test('navigation switches to the client experience for every locked custom domain', () => {
  assert.match(layout, /clientExperience = computed\(\(\) => usesClientNavigation\(auth\.isClientRole, auth\.domainContext\)\)/)
  assert.match(layout, /if \(clientExperience\.value\) \{\s*return filterNavigation/)
  assert.match(layout, /!clientExperience\.value && auth\.hasCommercialFeatures && auth\.canWrite\('accounting\.journal\.write'\)/)
  // Menu i rychlá akce sdílejí kontrolu práv a dostupnosti AI aktuální firmy.
  assert.match(layout, /canExtractPurchase = computed\(\(\) => canUsePurchaseAiExtraction\(auth, supplierStore\.currentSupplier\)\)/)
  assert.match(layout, /\.\.\.\(canExtractPurchase\.value \? \[\{ to: '\/purchase-invoices\/ai-import'/)
  assert.match(layout, /if \(canExtractPurchase\.value\) \{[\s\S]*?const aiImport = \{ to: '\/purchase-invoices\/ai-import'/)
  // Podpora je jen v desktopové patičce; na mobilu je v menu a v patičce je místo ní Přidat.
  assert.equal((layout.match(/v-if="!clientExperience" to="\/admin\/support"/g) || []).length, 1)
  // Odkaz na manuál skládá sdílený manualHelpHref; kanonickou adresu dostane
  // jen zamčená vlastní doména, jinak zůstane relativní cesta.
  assert.match(layout, /manualHelpHref\([\s\S]*?auth\.domainContext\?\.locked \? auth\.domainContext\.canonical_base_url : null/)
  assert.match(manualChapters, /if \(!canonicalBaseUrl\) return href/)
  assert.match(manualChapters, /new URL\(canonicalBaseUrl\)\.origin/)
})

test('router and every login return carrier use the shared route policy', () => {
  assert.match(router, /clientDomainRedirect\(to\.name\)/)
  assert.match(router, /isClientDomainAuthenticatedPath\(to\.fullPath\)/)
  assert.match(router, /isClientDomainRouteName\(to\.name\)/)

  assert.match(login, /beginDomainLogin\(requestedDomainReturnPath\(\), requestedDomainHandoffPath\(\) \?\? undefined\)/)
  assert.match(login, /isClientDomainAuthenticatedPath\(candidate\) \? candidate : '\/portal'/)
  assert.match(callback, /if \(!isClientDomainAuthenticatedPath\(result\.return_path\)\)/)
  assert.match(lock, /isClientDomainAuthenticatedPath\(route\.fullPath\) \? route\.fullPath : '\/portal'/)
  assert.match(client, /domainSupplierLock !== null && isClientDomainAuthenticatedPath\(returnPath\)/)
})

test('WebAuthn pages use a fixed canonical handoff and a separate custom-domain return', () => {
  const routes = new Map(manifest.routes.map(route => [route.name, route]))
  assert.equal(
    routes.get('profile-password')?.canonical_handoff?.to,
    '/profile/password?tab=passkeys',
  )
  assert.equal(
    routes.get('profile-password')?.canonical_handoff?.query_targets?.tab?.totp,
    '/profile/password?tab=totp',
  )
  assert.equal(routes.get('setup-mfa')?.canonical_handoff?.to, '/setup-mfa')

  assert.match(router, /clientDomainCanonicalHandoffPath\(to\.fullPath\)/)
  assert.match(router, /domain_handoff: to\.fullPath/)
  assert.match(login, /beginDomainLogin\(requestedDomainReturnPath\(\), requestedDomainHandoffPath\(\) \?\? undefined\)/)
  assert.match(login, /route\.query\.domain_login_handoff/)
  assert.match(domainLogin, /canonicalDomainLoginHandoffPath\(handoffPath\)/)
  assert.match(profile, /authorizePendingDomainLogin\(\)/)
  assert.match(profile, /domain_login\.canonical_webauthn_notice/)
  assert.doesNotMatch(profile, /function setTab\([^)]*\) \{\s*tab\.value =/)
})
