<?php

declare(strict_types=1);

namespace MyInvoice\Security;

final class PermissionCatalog
{
    public const VERSION = '2026-11-staff-client-scope-v2';

    /** @var list<string> */
    private const GROUPS = [
        'dashboard', 'clients', 'projects', 'invoices', 'purchase_invoices', 'recurring', 'price_list',
        'bank', 'documents', 'accounting', 'property', 'other_items', 'tax_evidence', 'reports', 'payroll', 'cash', 'eet', 'assets',
        'stock', 'eshop', 'logbook', 'settings', 'utilities', 'profile',
    ];

    /**
     * @return array<string, array{key:string,group:string,label:string,description:string,role_types:list<string>,kind:string}>
     */
    public function all(): array
    {
        static $definitions;
        if ($definitions !== null) return $definitions;

        $staffOnly = ['staff'];
        $both = ['staff', 'client'];
        $rows = [
            ['dashboard', 'dashboard', 'Dashboard', $staffOnly],
            ['dashboard.portfolio', 'dashboard', 'Přehled firem', $staffOnly],
            ['dashboard.portfolio.agendas', 'dashboard', 'Spravovat agendy klientů', $staffOnly],
            ['clients', 'clients', 'Klienti a dodavatelé', $both],
            ['clients.create', 'clients', 'Vytvořit klienta', $both],
            ['clients.archive', 'clients', 'Archivovat klienta', $both],
            ['clients.public_links', 'clients', 'Veřejné odkazy', $staffOnly],
            ['projects', 'projects', 'Zakázky', $both],
            ['projects.create', 'projects', 'Vytvořit zakázku', $both],
            ['projects.archive', 'projects', 'Archivovat zakázku', $both],
            ['invoices', 'invoices', 'Vydané faktury', $both],
            ['invoices.create', 'invoices', 'Vytvořit fakturu', $both],
            ['invoices.issue', 'invoices', 'Vydat fakturu', $both],
            ['invoices.send', 'invoices', 'Odeslat fakturu', $both],
            ['invoices.reminder', 'invoices', 'Odeslat upomínku', $both],
            ['invoices.mark_paid', 'invoices', 'Změnit úhradu', $both],
            ['invoices.cancel', 'invoices', 'Stornovat fakturu', $both],
            ['invoices.clone', 'invoices', 'Klonovat fakturu', $both],
            ['invoices.delete', 'invoices', 'Smazat fakturu', $both],
            ['invoices.approval', 'invoices', 'Schvalování faktur', $both],
            ['invoices.edit_issued', 'invoices', 'Upravit vystavenou fakturu', $staffOnly],
            ['sales_quotes', 'invoices', 'Nabídky', $staffOnly],
            ['sales_quotes.write', 'invoices', 'Upravovat nabídky', $staffOnly],
            ['sales_quotes.send', 'invoices', 'Odesílat nabídky', $staffOnly],
            ['purchase_invoices', 'purchase_invoices', 'Přijaté faktury', $both],
            ['purchase_invoices.create', 'purchase_invoices', 'Vytvořit přijatou fakturu', $both],
            ['purchase_invoices.transition', 'purchase_invoices', 'Změnit stav přijaté faktury', $both],
            ['purchase_invoices.scan', 'purchase_invoices', 'Skenovat schránku', $staffOnly],
            ['purchase_invoices.extract', 'purchase_invoices', 'AI vytěžení dokladů', $both],
            ['purchase_invoices.payment_orders', 'purchase_invoices', 'Platební příkazy', $staffOnly],
            ['purchase_invoices.delete', 'purchase_invoices', 'Smazat přijatou fakturu', $both],
            ['purchase_invoices.recurring_contracts', 'purchase_invoices', 'Spravovat kontroly opakovaných výdajů', $staffOnly],
            ['purchase_invoices.approve', 'purchase_invoices', 'Schvalovat přijaté doklady', $staffOnly],
            ['purchase_invoices.vat_treatment', 'purchase_invoices', 'Změnit DPH zařazení přijaté faktury', $staffOnly],
            ['price_list', 'price_list', 'Ceník', $both],
            ['recurring', 'recurring', 'Pravidelná fakturace', $both],
            ['recurring.create', 'recurring', 'Vytvořit šablonu', $both],
            ['recurring.run', 'recurring', 'Spustit fakturaci', $both],
            ['recurring.pause', 'recurring', 'Pozastavit fakturaci', $both],
            ['recurring.delete', 'recurring', 'Smazat šablonu', $both],
            ['bank', 'bank', 'Banka', $both],
            ['bank.import', 'bank', 'Importovat výpis', $both],
            ['bank.match', 'bank', 'Párovat platby', $both],
            ['bank.ignore', 'bank', 'Ignorovat platby', $both],
            ['bank.post', 'bank', 'Zaúčtovat banku', $staffOnly],
            ['bank.unpost', 'bank', 'Odúčtovat banku', $staffOnly],
            ['bank.rules', 'bank', 'Pravidla účtování', $staffOnly],
            ['documents', 'documents', 'Dokumenty', $staffOnly],
            ['documents.upload', 'documents', 'Nahrát dokument', $staffOnly],
            ['documents.move', 'documents', 'Přesunout dokument', $staffOnly],
            ['documents.delete', 'documents', 'Smazat dokument', $staffOnly],
            ['documents.restore', 'documents', 'Obnovit dokument', $staffOnly],
            ['documents.messages', 'documents', 'Zprávy klienta a účetní', $both],
            ['documents.messages.delete', 'documents', 'Trvale smazat téma zpráv', $staffOnly],
            ['documents.requests', 'documents', 'Požadavky klientovi', $staffOnly],
            ['documents.inbox', 'documents', 'Příchozí doklady', $staffOnly],
            ['documents.inbox.delete', 'documents', 'Trvale vyřadit z příchozí fronty', $staffOnly],
            ['documents.submit', 'documents', 'Předávat doklady účetní', $both],
            ['documents.cloud_settings', 'documents', 'Spravovat sdílený disk v klientském portálu', ['client']],
            ['accounting', 'accounting', 'Účetnictví', $staffOnly],
            ['accounting.journal.write', 'accounting', 'Zápisy v deníku', $staffOnly],
            ['accounting.journal.post', 'accounting', 'Zaúčtovat doklad', $staffOnly],
            ['accounting.journal.bulk_repost', 'accounting', 'Hromadně doúčtovat bankovní pohyby', $staffOnly],
            ['accounting.accruals', 'accounting', 'Časové rozlišení', $staffOnly],
            ['accounting.accruals.write', 'accounting', 'Spravovat položky časového rozlišení', $staffOnly],
            ['accounting.bulk_changes', 'accounting', 'Hromadné změny dokladů a zápisů', $staffOnly],
            ['accounting.periods.manage', 'accounting', 'Spravovat období', $staffOnly],
            ['accounting.periods.close', 'accounting', 'Uzavřít období', $staffOnly],
            ['accounting.periods.close_override', 'accounting', 'Uzavřít období přes nezaúčtované doklady', $staffOnly],
            ['accounting.period_lock', 'accounting', 'Posunout zámek účtování k datu', $staffOnly],
            ['accounting.offsets', 'accounting', 'Vzájemné zápočty', $staffOnly],
            ['accounting.templates', 'accounting', 'Účetní šablony', $staffOnly],
            ['accounting.membership_erasure', 'accounting', 'Schválit a provést výmaz osobních údajů bývalých členů', $staffOnly],
            ['property', 'property', 'Registr SVJ', $staffOnly],
            ['property.registry.manage', 'property', 'Spravovat podklady registru SVJ', $staffOnly],
            ['property.registry.confirm', 'property', 'Potvrzovat právní podklady SVJ', $staffOnly],
            ['property.export', 'property', 'Exportovat registr SVJ', $staffOnly],
            ['property.charges.manage', 'property', 'Spravovat složky a sazby SVJ', $staffOnly],
            ['property.charges.confirm', 'property', 'Potvrzovat verze předpisů SVJ', $staffOnly],
            ['property.charges.issue', 'property', 'Vydávat předpisy SVJ', $staffOnly],
            ['property.charges.post', 'property', 'Účtovat předpisy SVJ', $staffOnly],
            ['property.charges.reverse', 'property', 'Stornovat předpisy SVJ', $staffOnly],
            ['property.receivables.manage', 'property', 'Připravovat přechody dluhů SVJ', $staffOnly],
            ['property.receivables.confirm', 'property', 'Potvrzovat právní přechody dluhů SVJ', $staffOnly],
            ['property.receivables.certificates', 'property', 'Vydávat potvrzení o dluzích SVJ', $staffOnly],
            ['property.settlements.manage', 'property', 'Připravovat vyúčtování služeb SVJ', $staffOnly],
            ['property.settlements.post', 'property', 'Účtovat vyúčtování služeb SVJ', $staffOnly],
            ['property.settlements.reverse', 'property', 'Stornovat vyúčtování služeb SVJ', $staffOnly],
            ['property.settlements.unwind', 'property', 'Rozpouštět dohady služeb SVJ', $staffOnly],
            ['property.funds.post', 'property', 'Účtovat čerpání záloh a příjmy vlastníků SVJ', $staffOnly],
            ['property.funds.reverse', 'property', 'Stornovat čerpání záloh a příjmy vlastníků SVJ', $staffOnly],
            ['property.opening.manage', 'property', 'Připravovat počáteční stavy SVJ', $staffOnly],
            ['property.opening.post', 'property', 'Potvrzovat počáteční stavy SVJ', $staffOnly],
            ['property.opening.revise', 'property', 'Revidovat a stornovat počáteční stavy SVJ', $staffOnly],
            ['property.payments.manage', 'property', 'Spravovat úhrady SVJ', $staffOnly],
            ['property.payments.post', 'property', 'Účtovat úhrady SVJ', $staffOnly],
            ['property.payments.reverse', 'property', 'Stornovat úhrady SVJ', $staffOnly],
            ['other_items', 'other_items', 'Ostatní pohledávky a závazky', $staffOnly],
            ['tax_evidence', 'tax_evidence', 'Daňová evidence', $staffOnly],
            ['tax_evidence.classification.write', 'tax_evidence', 'Klasifikovat pohyby', $staffOnly],
            ['tax_evidence.export', 'tax_evidence', 'Exportovat daňovou evidenci', $staffOnly],
            ['reports', 'reports', 'Daně a výkazy', $staffOnly],
            ['reports.finalize', 'reports', 'Finalizovat výkaz', $staffOnly],
            ['reports.submissions', 'reports', 'Připravená podání DPH, KH a SH', $both],
            ['reports.submit', 'reports', 'Elektronicky podat', $both],
            ['reports.submissions.manage', 'reports', 'Spravovat nastavení daňových podání', $staffOnly],
            ['reports.reopen', 'reports', 'Znovu otevřít výkaz', $staffOnly],
            ['reports.export', 'reports', 'Exportovat výkaz', $staffOnly],
            ['payroll', 'payroll', 'Mzdy', $staffOnly],
            ['payroll.settings', 'payroll', 'Nastavení mezd', $staffOnly],
            ['payroll.person.read_sensitive', 'payroll', 'Odhalit citlivé osobní údaje', $staffOnly],
            ['payroll.person.write', 'payroll', 'Spravovat zaměstnance', $staffOnly],
            ['payroll.personnel', 'payroll', 'Personální spis', $staffOnly],
            ['payroll.employment.write', 'payroll', 'Spravovat pracovní vztahy', $staffOnly],
            ['payroll.time.write', 'payroll', 'Spravovat docházku a absence', $staffOnly],
            ['payroll.inputs.write', 'payroll', 'Spravovat mzdové vstupy', $staffOnly],
            ['payroll.calculate', 'payroll', 'Vypočítat mzdy', $staffOnly],
            ['payroll.review', 'payroll', 'Zkontrolovat mzdový běh', $staffOnly],
            ['payroll.approve', 'payroll', 'Schválit mzdový běh', $staffOnly],
            ['payroll.reopen', 'payroll', 'Odemknout schválený mzdový běh', $staffOnly],
            ['payroll.post', 'payroll', 'Zaúčtovat mzdy', $staffOnly],
            ['payroll.payments', 'payroll', 'Spravovat výplaty a odvody', $staffOnly],
            ['payroll.submissions', 'payroll', 'Spravovat mzdová podání', $staffOnly],
            ['payroll.health_evidence', 'payroll', 'Spravovat důkazy zdravotního pojištění', $staffOnly],
            ['payroll.enforcement', 'payroll', 'Spravovat exekuční srážky', $staffOnly],
            ['payroll.enforcement.cooperation', 'payroll', 'Vyřizovat součinnost exekutorům', $staffOnly],
            ['payroll.insolvency', 'payroll', 'Spravovat insolvence zaměstnanců', $staffOnly],
            ['payroll.reports', 'payroll', 'Mzdové sestavy a exporty', $staffOnly],
            ['payroll.rulesets', 'payroll', 'Spravovat legislativní pravidla mezd', $staffOnly],
            ['payroll.documents', 'payroll', 'Mzdové dokumenty', $staffOnly],
            ['payroll.retention', 'payroll', 'Retenční lhůty a zadržení výmazu', $staffOnly],
            ['payroll.erasure', 'payroll', 'Schválit a provést výmaz osobních údajů', $staffOnly],
            ['cash', 'cash', 'Pokladna', $staffOnly],
            ['cash.document.write', 'cash', 'Pokladní doklady', $staffOnly],
            ['cash.close', 'cash', 'Uzavřít pokladnu a trvale mazat doklady', $staffOnly],
            ['pos.price_levels', 'cash', 'Používat cenové hladiny v prodejní pokladně', $staffOnly],
            ['pos.gastro', 'cash', 'Stoly a účty prodejní pokladny', $staffOnly],
            ['pos.gastro.manage', 'cash', 'Přidávat stoly prodejní pokladny', $staffOnly],
            ['pos.kitchen', 'cash', 'Kuchyňské objednávky', $staffOnly],
            ['eet', 'eet', 'EET – evidence tržeb', $staffOnly],
            ['eet.accept_payment', 'eet', 'Přijímat platby s evidencí EET', $staffOnly],
            ['eet.correct', 'eet', 'Opravy a vratky EET, ruční opakování', $staffOnly],
            ['eet.settings', 'eet', 'Nastavení EET, jednotky a zařízení', $staffOnly],
            ['eet.certificates', 'eet', 'Správa pokladních certifikátů EET', $staffOnly],
            ['eet.export', 'eet', 'Export evidence EET', $staffOnly],
            ['assets', 'assets', 'Majetek', $staffOnly],
            ['assets.write', 'assets', 'Spravovat majetek', $staffOnly],
            ['assets.depreciation', 'assets', 'Odpisy', $staffOnly],
            ['assets.dispose', 'assets', 'Vyřadit majetek', $staffOnly],
            ['stock', 'stock', 'Sklad', $both],
            ['stock.items.write', 'stock', 'Skladové karty', $both],
            ['stock.documents.write', 'stock', 'Skladové doklady', $staffOnly],
            ['stock.fulfillment.write', 'stock', 'Vychystání a expedice', $both],
            ['stock.fulfillment.override', 'stock', 'Odchylky při vychystání', $staffOnly],
            ['stock.orders.write', 'stock', 'Objednávky dodavatelům', $staffOnly],
            ['stock.orders.approve', 'stock', 'Schvalování objednávek dodavatelům', $staffOnly],
            ['stock.vendors.write', 'stock', 'Nabídky dodavatelů', $staffOnly],
            ['stock.take', 'stock', 'Inventura', $staffOnly],
            ['stock.close', 'stock', 'Skladová uzávěrka', $staffOnly],
            ['eshop', 'eshop', 'E-shop číselníky', $staffOnly],
            ['eshop.write', 'eshop', 'Spravovat e-shop číselníky', $staffOnly],
            ['eshop.integrations', 'eshop', 'Spravovat integrace e-shopu', $staffOnly],
            ['logbook', 'logbook', 'Kniha jízd', $both],
            ['logbook.write', 'logbook', 'Spravovat knihu jízd', $both],
            ['logbook.import', 'logbook', 'Importovat jízdy', $both],
            ['logbook.delete', 'logbook', 'Mazat jízdy', $both],
            ['settings.company', 'settings', 'Nastavení firmy', $both],
            ['settings.company.write', 'settings', 'Měnit nastavení firmy', $staffOnly],
            ['settings.domains', 'settings', 'Spravovat klientské domény', $staffOnly],
            ['settings.bank_accounts', 'settings', 'Bankovní účty firmy', $staffOnly],
            ['settings.email_profiles', 'settings', 'Odesílací profily firmy', $both],
            ['settings.email_templates', 'settings', 'E-mailové šablony firmy', $both],
            ['settings.payment_qr', 'settings', 'Platební QR firmy', $both],
            ['settings.signing_profiles', 'settings', 'Firemní podpisové profily a PDF podpisy', $both],
            ['settings.branding', 'settings', 'Branding firmy', $both],
            ['settings.invoice_defaults', 'settings', 'Výchozí hodnoty dokladů', $both],
            ['settings.ai_provider', 'settings', 'AI poskytovatel', $staffOnly],
            ['settings.signing', 'utilities', 'Elektronické podepisování', $staffOnly],
            ['utilities', 'utilities', 'Nástroje', $staffOnly],
            ['utilities.export', 'utilities', 'Export dat', $staffOnly],
            ['utilities.import', 'utilities', 'Import dat', $staffOnly],
            ['utilities.archives', 'utilities', 'ZIP archivy', $staffOnly],
            ['profile', 'profile', 'Osobní profil', $both],
            ['profile.tokens', 'profile', 'API tokeny', $staffOnly],
            ['profile.mcp', 'profile', 'Připojit AI asistenta (MCP)', $both],
        ];

        $definitions = [];
        foreach ($rows as [$key, $group, $label, $types]) {
            $definitions[$key] = [
                'key' => $key,
                'group' => $group,
                'label' => $label,
                'description' => $key === 'settings.company'
                    ? 'Zpřístupňuje firemní kontext a číselníky. Provozní nastavení má samostatná oprávnění; právní, daňové a účetní údaje mění pouze interní oprávnění Měnit nastavení firmy.'
                    : (str_contains($key, '.')
                        ? 'Povoluje akci „' . $label . '“.'
                        : 'Zpřístupňuje modul „' . $label . '“.'),
                'role_types' => $types,
                'kind' => str_contains($key, '.') ? 'action' : 'module',
            ];
        }
        return $definitions;
    }

    public function has(string $key): bool
    {
        return isset($this->all()[$key]);
    }

    public function allowsRoleType(string $key, string $roleType): bool
    {
        $definition = $this->all()[$key] ?? null;
        return $definition !== null && in_array($roleType, $definition['role_types'], true);
    }

    /**
     * Kompatibilní matice původních rolí pro přímé volání Actions v testech a
     * dalších middleware-less adaptérech. Produkční request používá vždy roli z DB.
     *
     * @return array<string, int>
     */
    public function legacyPreset(string $systemKey): array
    {
        if ($systemKey === 'accountant') {
            $none = [
                // MCP zápis je opt-in; účetní zachová dosavadní čtecí přístup přes profile.tokens.
                'profile.mcp',
                // Neměnný originál je auditní stopa; trvalé vyřazení je zásah pro správce,
                // který si ho může kterékoli roli přidělit v editoru rolí.
                'documents.inbox.delete', 'documents.messages.delete',
                // Úprava vystavené faktury mění doklad, který už odběratel dostal; roli ji
                // přidělí správce v editoru rolí, výchozí účetní ji nemá.
                'invoices.edit_issued',
                'accounting.periods.close', 'accounting.periods.manage', 'accounting.period_lock', 'accounting.journal.bulk_repost',
                // Hromadné změny mění stovky dokladů jedním krokem; stejně jako hromadné
                // přeúčtování je roli přidělí správce v editoru rolí.
                'accounting.bulk_changes',
                'property.registry.confirm', 'property.receivables.confirm', 'property.charges.confirm', 'property.charges.reverse', 'property.payments.reverse', 'property.opening.revise', 'property.settlements.reverse', 'property.funds.reverse',
                'settings.ai_provider', 'settings.bank_accounts', 'settings.branding', 'settings.invoice_defaults',
                'settings.company.write', 'settings.domains', 'settings.email_profiles', 'settings.email_templates', 'settings.payment_qr', 'utilities.import',
                'payroll.settings', 'payroll.person.read_sensitive', 'payroll.approve',
                'payroll.reopen', 'payroll.health_evidence', 'payroll.enforcement', 'payroll.enforcement.cooperation', 'payroll.insolvency', 'payroll.rulesets',
                // Výmaz osobních údajů je nevratný a právně významný — patří ke
                // schválení běhu, ne k běžné mzdové práci. Retenční lhůty naopak
                // ve výchozím stavu zůstávají: prodloužit lhůtu nebo zadržet výmaz
                // je konzervativní směr, kterým se nic neztratí.
                'payroll.erasure',
                // Výmaz osobních údajů bývalých členů spolku je stejně nevratný jako výmaz mezd.
                'accounting.membership_erasure',
                // Pokladní certifikát s privátním klíčem podepisuje evidenci tržeb jménem firmy.
                'eet.certificates',
                'pos.gastro.manage', 'pos.kitchen', 'pos.price_levels',
                // Rozsah klienta (předání dokladů, připravená podání, firemní podpisy)
                // dostane interní role jen výslovně v editoru rolí.
                'documents.submit', 'reports.submissions', 'settings.signing_profiles',
            ];
            $read = [
                'dashboard', 'dashboard.portfolio', 'tax_evidence', 'tax_evidence.export',
                'reports.export', 'settings.company', 'price_list', 'utilities',
                'property.export', 'eet.settings',
                'utilities.export', 'utilities.archives', 'profile.tokens',
            ];
            $permissions = [];
            foreach ($this->all() as $key => $definition) {
                if (!in_array('staff', $definition['role_types'], true) || in_array($key, $none, true)) continue;
                $permissions[$key] = in_array($key, $read, true) ? AccessLevel::READ->value : AccessLevel::WRITE->value;
            }
            return $permissions;
        }

        $keys = match ($systemKey) {
            'readonly' => [
                'dashboard', 'dashboard.portfolio', 'clients', 'projects', 'invoices', 'sales_quotes',
                'purchase_invoices', 'purchase_invoices.approve', 'recurring', 'price_list', 'bank', 'documents', 'documents.requests', 'documents.messages', 'documents.inbox',
                'accounting', 'accounting.accruals', 'property', 'other_items', 'tax_evidence', 'tax_evidence.export', 'reports', 'reports.export',
                'cash', 'eet', 'assets', 'stock', 'eshop', 'logbook', 'settings.company', 'utilities',
                'utilities.export', 'utilities.archives', 'profile', 'profile.tokens',
            ],
            'client' => [
                'clients', 'clients.create', 'clients.archive', 'invoices', 'invoices.create',
                'invoices.issue', 'invoices.send', 'invoices.reminder', 'invoices.mark_paid',
                'invoices.cancel', 'invoices.clone', 'invoices.delete', 'invoices.approval',
                'purchase_invoices', 'purchase_invoices.create', 'purchase_invoices.extract', 'purchase_invoices.transition',
                'purchase_invoices.delete', 'documents.submit', 'documents.messages', 'recurring', 'recurring.create', 'recurring.run',
                'recurring.pause', 'recurring.delete', 'settings.company', 'profile',
            ],
            default => [],
        };

        $permissions = [];
        foreach ($keys as $key) {
            $permissions[$key] = $key === 'profile' && $systemKey !== 'readonly'
                || $systemKey === 'client' && $key !== 'settings.company'
                ? AccessLevel::WRITE->value
                : AccessLevel::READ->value;
        }
        return $permissions;
    }

    /** @return list<string> */
    public function groups(): array
    {
        return self::GROUPS;
    }
}
