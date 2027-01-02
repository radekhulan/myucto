<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\I18n;

use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use PHPUnit\Framework\TestCase;

final class ErrorCatalogTest extends TestCase
{
    public function testCsLocaleReturnsInputUnchanged(): void
    {
        self::assertSame(
            'Vystavenou fakturu nelze editovat.',
            ErrorCatalog::lookup('Vystavenou fakturu nelze editovat.', 'cs'),
        );
    }

    public function testEnLocaleTranslatesKnownMessage(): void
    {
        self::assertSame(
            'An issued invoice cannot be edited.',
            ErrorCatalog::lookup('Vystavenou fakturu nelze editovat.', 'en'),
        );
    }

    public function testDppoAcceptanceErrorHasEnglishTranslation(): void
    {
        $service = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Service/Tax/Nonprofit/NonprofitDppoAcceptanceService.php');
        self::assertSame(1, preg_match("/'nonprofit_dppo_acceptance_confirmation_required',\\s*'([^']+)'/", $service, $match));
        self::assertNotSame($match[1], ErrorCatalog::lookup($match[1], 'en'));
    }

    public function testGenericPermissionErrorUsesFormalAddressAndHasEnglishTranslation(): void
    {
        self::assertSame('You do not have permission for this action.',
            ErrorCatalog::lookup('Pro tuto akci nemáte oprávnění.', 'en'));
        self::assertSame('You do not have price list permission for this action.',
            ErrorCatalog::lookup('Pro tuto akci nemáte oprávnění k ceníku.', 'en'));
        $informal = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src'));
        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php'
                && str_contains((string) file_get_contents($file->getPathname()), 'Pro tuto akci nemáš')) {
                $informal[] = $file->getPathname();
            }
        }
        self::assertSame([], $informal, 'Aplikace uživateli vyká, obecná chyba oprávnění také.');
    }

    public function testPasswordTokenErrorsHaveEnglishTranslations(): void
    {
        foreach ([
            'Příliš mnoho neúspěšných pokusů. Zkuste to znovu za několik minut.',
            'Instalace vyžaduje dvoufázové ověření. Nastavte si ho ve webu a pak se přihlaste znovu.',
            'Účet se ověřuje způsobem, který přihlášení heslem přes API nepodporuje. Vytvořte si API token ve webu.',
        ] as $message) {
            self::assertNotSame($message, ErrorCatalog::lookup($message, 'en'), $message);
        }
    }

    public function testMobileIdentityAndRetryErrorsHaveEnglishTranslations(): void
    {
        foreach ([
            'Tento účet ještě nebyl aktivován. Kontaktujte prosím podporu MyÚčto.',
            'Údaje o přihlášení vypršely. Přihlaste se znovu.',
            'Ověření vypršelo. Přihlaste se znovu.',
            'Příliš mnoho pokusů. Zkuste to později.',
        ] as $message) {
            self::assertNotSame($message, ErrorCatalog::lookup($message, 'en'), $message);
        }
    }

    public function testCanonicalHostnameConflictHasEnglishTranslation(): void
    {
        self::assertSame(
            'The hostname configured in app.url cannot be used as a company custom domain. Enter a different hostname.',
            ErrorCatalog::lookup(
                'Hostname nastavený v app.url nelze použít jako vlastní doménu firmy. Zadejte jiný hostname.',
                'en',
            ),
        );
    }

    public function testNewDomainBoundaryErrorsHaveEnglishTranslations(): void
    {
        $messages = [
            'Canonical hostname koliduje s vlastní doménou firmy.'
                => 'The canonical hostname conflicts with a company custom domain.',
            'Canonical přechod není pro tuto cestu povolený.'
                => 'Canonical handoff is not allowed for this path.',
            'DNS nebo HTTPS ověření domény selhalo.'
                => 'DNS or HTTPS domain verification failed.',
            'Doména musí mít čerstvě ověřené DNS a HTTPS.'
                => 'The domain must have freshly verified DNS and HTTPS.',
            'Doména se během ověření změnila; spusť kontrolu znovu.'
                => 'The domain changed during verification; run the check again.',
            'Doména se před ověřením změnila; spusť kontrolu znovu.'
                => 'The domain changed before verification; run the check again.',
        ];

        foreach ($messages as $cs => $en) {
            self::assertSame($en, ErrorCatalog::lookup($cs, 'en'), $cs);
        }
    }

    public function testSystemDimensionAndProvenanceErrorsHaveEnglishCatalogEntries(): void
    {
        $messages = [
            'Systémovou dimenzi ani význam použité hodnoty nelze změnit. Pro nový význam založte novou hodnotu.' => 'A system dimension or the meaning of a used value cannot be changed. Create a new value for a new meaning.',
            'Kód systémové dimenze již používá vlastní typ. Vlastní typ nelze automaticky převést.' => 'A custom type already uses the system dimension code. A custom type cannot be converted automatically.',
            'Kód systémové hodnoty již používá vlastní hodnota.' => 'A custom value already uses the system value code.',
            'Zápis nelze zaúčtovat bez povinných systémových dimenzí.' => 'An entry cannot be posted without the required system dimensions.',
            'Systémová dimenze nepatří firmě.' => 'The system dimension does not belong to this company.',
            'Rozdělení více systémových dimenzí musí mít společné alokační řádky.' => 'Splitting multiple system dimensions requires shared allocation rows.',
            'Hodnota systémové dimenze nepatří firmě nebo typu.' => 'The system dimension value does not belong to this company or type.',
            'Uzavřenou hodnotu systémové dimenze nelze nově přiřadit.' => 'A closed system dimension value cannot be assigned to a new row.',
            'Převod účetnictví je podporován pouze pro období vedená celé v rámci vyhlášky 500.' => 'Accounting migration is supported only for periods maintained entirely under Decree 500.',
            'Neplatný původ přiřazení dimenze.' => 'Invalid dimension assignment origin.',
            'Vlastní účet nemá ověřenou vazbu na účetní rámec.' => 'The custom account has no verified binding to the accounting framework.',
            'Protizápis neodpovídá živému zaúčtovanému zdroji.' => 'The reversal does not match a live posted source entry.',
            'Konec intervalu nesmí předcházet začátku.' => 'The interval end must not precede its start.',
        ];
        foreach ($messages as $cs => $en) {
            self::assertSame($en, ErrorCatalog::lookup($cs, 'en'), $cs);
            self::assertSame($cs, ErrorCatalog::lookup($cs, 'cs'));
        }
    }

    public function testIncompleteNonprofitSourcesMessageIsBilingual(): void
    {
        self::assertSame(
            'Some accounting lines cannot be used for the tax assessment: their classification is incomplete, invalid or undocumented, or the entry is ambiguous. Source findings in the tax assessment of the period show which lines and how to fix them.',
            ErrorCatalog::lookup('Některé účetní řádky nejdou použít pro daňové posouzení: jejich členění je neúplné, chybné nebo nedoložené, nebo je zápis nejednoznačný. Které to jsou a jak je opravit, ukáže Zjištění podkladů v daňovém posouzení období.', 'en'),
        );
        self::assertSame(
            'The sources captured in the draft contain lines that cannot be used for the tax assessment: their classification is incomplete, invalid or undocumented, or the entry is ambiguous. Fix them using Source findings and restore the draft. If the sources have no findings any more, just restore the draft.',
            ErrorCatalog::lookup('Podklady zachycené v konceptu obsahují řádky, které nejdou použít pro daňové posouzení: jejich členění je neúplné, chybné nebo nedoložené, nebo je zápis nejednoznačný. Opravte je podle části Zjištění podkladů a koncept obnovte. Pokud už podklady žádná zjištění nemají, stačí koncept obnovit.', 'en'),
        );
        self::assertSame(
            'The accounting sources contain fund lines (account 911) that this assessment does not support. Assess the period in the line-by-line tax assessment.',
            ErrorCatalog::lookup('Účetní podklady obsahují řádky fondu (účet 911), které toto posouzení nezná. Posuďte období v daňovém posouzení po řádcích.', 'en'),
        );
    }

    /** Hlášky připravenosti DPPO a náhledu daně v uzávěrce: jdou v odpovědi 200 a překládají se v akci. */
    public function testNonprofitReadinessMessagesHaveEnglishTranslations(): void
    {
        $messages = ['Potvrzené posouzení J6 neodpovídá aktuálním účetním podkladům nebo právnímu profilu období. Potvrďte posouzení znovu. V uzavřeném období to jde až po jeho otevření; když už otevřít nejde, opravu řeší dodatečné přiznání připravené mimo tento výpočet.',
            'Výpočet z účetnictví a uložených údajů přiznání se nezdařil.',
            'Posouzení J6 tohoto období bylo potvrzeno podle dřívějších pravidel a současným podkladům neodpovídá. Potvrďte posouzení J6 období znovu. V uzavřeném období to jde až po jeho otevření; když už otevřít nejde, opravu řeší dodatečné přiznání připravené mimo tento výpočet.',
            'Účetní podklady obsahují řádky fondu (účet 911), které posouzení J6 tohoto období nezná. Potvrďte posouzení J6 období znovu. V uzavřeném období to jde až po jeho otevření; když už otevřít nejde, opravu řeší dodatečné přiznání připravené mimo tento výpočet.',
            'Pro přesnou alokaci ztráty chybějí ověřené konstanty.',
            'Vypočtený odpočet ztráty nelze celý přiřadit k evidovaným ztrátám. Opravte výši odpočtu nebo doplňte evidenci.',
            'Přesná alokace ztráty vyžaduje souvislou řadu účetních období od vzniku ztráty po rok uplatnění. V řadě chybí období, nebo je uprostřed zkrácené či prodloužené. Zkontrolujte ji v Nástroje → Uzávěrka.',
            'Vlastník nebo stav uplatnění daňové ztráty není průkazný. Evidence se nezměnila.',
            'Předchozí období je posouzené ve stránkovaném formátu. Navazující posouzení potvrďte také stránkovanou cestou.',
            'Posouzení má příliš mnoho řádků pro jeden výpočet DPPO 504.',
            'DPPO 504 vyžaduje úplný aktuální a neměnný receipt potvrzeného posouzení J6.',
            'Náklad má dobropis nebo storno, které s ním není ve stejném fondu nákladů. Založte pro náklad fond nákladů a přidejte do něj všechny nákladové řádky dobropisu, storna i původní faktury.',
            'Náklad je na dobropisu bez vazby na fakturu. Stornujte jeho zaúčtování, doplňte původní fakturu a zaúčtujte ho znovu.',
            'Faktura nákladu má dobropis, který není zaúčtovaný na nákladový účet, takže ho nejde dát do fondu nákladů. Financovat ji nejde, dokud dobropis nebude zaúčtovaný do nákladů.',
            'Financovat jde jen náklad z přijaté faktury nebo účtenky. Tento náklad je zaúčtovaný z jiného druhu dokladu, nebo jeho doklad už neexistuje.',
            'Na fakturu nebo zápis tohoto nákladu je čerpáno víc, než z nich po dobropisech a stornech zbývá. Do čerpání se počítají všechny jejich nákladové řádky, všechny fondy nákladů i krytí z jiných modulů. Snižte čerpání, nebo krytí tam, kde vzniklo.',
            'Náklad je ke konci období stornovaný, takže na něj čerpat nejde. Financování přesuňte na nový zápis nákladu, nebo ho zrušte.',
            'Dobropis nebo storno nákladu má řádky ve více činnostech a jeden fond nákladů smí mít jen jednu. Takový náklad financovat nejde, financování na něj zrušte.',
            'Faktura nákladu je rozdělená společnou alokací do více činností, její dobropis ale ne stejně. Rozdělte dobropis společnou alokací podle stejného klíče jako fakturu a jeho cílové řádky přidejte do fondů nákladů ke stejným činnostem.',
            'Řádek jen přeřazuje společnou alokací náklad z jiného období, takže na něj v tomto období čerpat nejde. Financování na něj zrušte, náklad se financuje v období původního zápisu.',
            'Na tutéž fakturu nebo zápis čerpá i potvrzené posouzení pozdějšího období a dohromady je to víc, než z nich po opravách zbývá. Snižte čerpání, nebo nejdřív odvolejte pozdější posouzení.',
            'Náklad je na dobropisu k faktuře, která v tomto období nemá nákladový řádek, takže k němu do fondu nákladů není co přidat. Financování na něj zrušte.',
            'Řetěz storen nákladu je v deníku zacyklený. Opravte vazby storen v účetnictví.',
            'Součet potvrzeného financování převyšuje skutečný náklad po opravách a přímém krytí. Snižte čerpání, nebo krytí tam, kde vzniklo.',
            'Dříve potvrzené financování nákladu vyžaduje nové posouzení účetních podkladů.',
            'Nativní výsledovka 504 neobsahuje řádek 62 výsledku hospodaření před zdaněním.',
            'Posouzení J6 je ruční (doložená metoda mimo ověřenou metodiku); DPPO 504 ho nepřevezme, ani když postavení odpovídá právnímu profilu.'];
        $capabilities = new \MyInvoice\Service\Tax\Return\Dppo504CapabilityService();
        foreach ([['2025-01-01', '2025-12-31'], ['2026-01-01', '2026-12-31'], ['2020-01-01', '2020-12-31'], ['2025-12-31', '2025-01-01']] as [$from, $to]) {
            foreach (['compute', 'finalize'] as $operation) {
                $message = $capabilities->capabilities($from, $to)[$operation]['message'];
                if ($message !== null) $messages[] = $message;
            }
        }
        self::assertGreaterThan(7, count($messages));
        foreach ($messages as $message) self::assertNotSame($message, ErrorCatalog::lookup($message, 'en'), $message);
    }

    /** Hlášky neplatné ruční položky přiznání včetně textů, které jdou do `error.fields`. */
    public function testInvalidTaxReturnItemMessagesAreBilingual(): void
    {
        $constants = (new \ReflectionClass(\MyInvoice\Service\Tax\Return\TaxReturnService::class))->getConstants()
            + (new \ReflectionClass(\MyInvoice\Service\Tax\Return\StorableAmount::class))->getConstants()
            + (new \ReflectionClass(\MyInvoice\Service\Tax\Return\TaxAdvanceScheduleService::class))->getConstants();
        foreach (['INVALID_ITEMS', 'NEGATIVE_INCREASE_ITEM', 'NEGATIVE_DECREASE_ITEM', 'NEGATIVE_DONATION_ITEM',
            'ITEM_NOT_NUMBER', 'ITEM_TOO_LARGE', 'ITEMS_NOT_LIST', 'ITEM_NOT_OBJECT', 'TOO_MANY_ITEMS', 'TOO_MANY_DONATIONS', 'ITEM_TEXT_INVALID', 'ITEM_LINE_INVALID', 'ITEM_KIND_INVALID',
            'INVALID_AMOUNTS', 'INVALID_DATA', 'LOSS_NEGATIVE', 'WITHHOLDING_NEGATIVE', 'INCOME_NEGATIVE',
            'EXPENSE_NEGATIVE', 'EMPLOYEES_INVALID', 'SECTION_NOT_OBJECT', 'SECTION10_NOT_LIST', 'SECTION10_ITEM_NOT_OBJECT',
            'INVALID_OPENING_LOSS', 'LOSS_TOO_LARGE', 'INVALID_ADVANCE_DECISION', 'NOT_NUMBER', 'TOO_LARGE', 'NEGATIVE', 'ADVANCE_TOO_LARGE',
            'ADVANCE_REQUIRED', 'INVALID_ADVANCE_RANGE', 'INVALID_ADVANCE_AMOUNT', 'INVALID_ADVANCE_PAYMENT', 'ADVANCE_PAYMENT_ZERO', 'DATE_INVALID',
            'INVALID_CHOICES', 'UNKNOWN_PERIODICITY', 'UNKNOWN_SOURCE'] as $name) {
            self::assertNotSame($constants[$name], ErrorCatalog::lookup($constants[$name], 'en'), $name);
        }
        foreach (['Rozhodnutí FÚ nebylo nalezeno.',
            'Účinnost OD je povinná (YYYY-MM-DD).',
            'Konec účinnosti (DO) nesmí být před začátkem (OD).',
            'Výši lze upravit jen u dosud nezaplaceného předpisu.',
            'Potvrdit lze jen dosud nezaplacený předpis.'] as $message) {
            self::assertNotSame($message, ErrorCatalog::lookup($message, 'en'), $message);
        }
    }

    public function testStatement504MessagesAreBilingual(): void
    {
        $messages = [
            'Vyhláška 504 nestanoví účelovou výsledovku.' => '504 does not define an income statement by function.',
            'Výkazy podle vyhlášky 504 před rokem 2024 zatím nejsou podporované.' => '504 statements before 2024 are not supported.',
            'Vlastní mapování účtu nesmí změnit předepsaný řádek výkazu 504.' => 'A 504 account override cannot change the prescribed statement row.',
            'Účetní rámec se mění uvnitř vykazovaného období.' => 'Accounting framework changes inside the reporting period.',
            'Účetní období neexistuje.' => 'Accounting period does not exist.',
            'Účet nemá jednoznačné přiřazení k řádku výkazu 504.' => 'An account is not uniquely mapped to the 504 statement.',
            'Účet nemá jednoznačné přiřazení k řádku výkazu 504: 399' => 'An account is not uniquely mapped to the 504 statement: 399',
            'Mapování odporuje potvrzenému oddělenému vykázání vlastní metody odložené daně.' => 'The mapping conflicts with the confirmed separate reporting of the entity\'s own deferred tax method.',
            'Ve výkazu chybí položka pro oddělený rozpis odložené daně.' => 'The statement has no item for the separate deferred tax breakdown.',
            'Zůstatky a historie odložené daně neodpovídají doložené metodě. Obnovte podklady a zkontrolujte navazující zápisy.' => 'The deferred tax balances and history do not match the documented method. Refresh the source data and check the related entries.',
            'Neplatný rozsah účetního výkazu.' => 'Invalid statement scope.',
            'PDF a XLSX šablony výkazů 504 zatím nejsou k dispozici.' => 'PDF and XLSX templates for 504 statements are not available yet.',
            'Rozpad zaúčtované činnosti nesouhlasí s částkou řádku.' => 'Posted activity allocation does not reconcile.',
            'Rozpad zaúčtované činnosti je nejednoznačný nebo neúplný.' => 'Posted activity allocation is ambiguous or incomplete.',
            'Zařazení činnosti na zaúčtovaném řádku chybí nebo není platné.' => 'Posted activity classification is missing or invalid.',
            'Datum výkazu leží mimo účetní období.' => 'Statement date is outside the accounting period.',
            'Definice výkazu 504 není úplná.' => 'The 504 statement definition is incomplete.',
            'Definice výkazu 504 chybí nebo zatím není podporovaná.' => 'The 504 statement definition is missing or unsupported.',
            'Mapování účtu neodpovídá účtové skupině nebo řádku výkazu 504.' => 'The account mapping conflicts with the 504 account group or statement row.',
            'Účet výsledku běžného období nesouhlasí s výsledovkou.' => 'The current result account does not reconcile to profit and loss.',
            'Před sestavením oficiální rozvahy 504 je nutné vypořádat výsledek ve schvalovacím řízení.' => 'The pending result must be resolved before an official 504 balance sheet can be produced.',
            'Typ zaúčtovaného účtu neodpovídá účtové třídě vyhlášky 504.' => 'The posted account type conflicts with the 504 account class.',
            'Vybraná dimenze a činnost vyžadují společnou alokaci.' => 'The selected dimension and activity require a joint allocation.',
            'Editor mapování výkazů pro rámec 504 zatím není k dispozici.' => 'The statement mapping editor is not available for framework 504.',
        ];
        foreach ($messages as $cs => $en) {
            self::assertSame($cs, ErrorCatalog::lookup($cs, 'cs'));
            self::assertSame($en, ErrorCatalog::lookup($cs, 'en'));
        }
    }

    public function testStatement504WorkflowMessagesAreBilingual(): void
    {
        $messages = [
            'Přehled peněžních toků a změn vlastního kapitálu podle vyhlášky 500 není dostupný pro účetní rámec 504.' => 'Cash flow and equity statements under Decree 500 are not available for accounting framework 504.',
            'Podklady výkazu 504 pro export nejsou úplné nebo platné.' => 'The data for exporting the Decree 504 statement is incomplete or invalid.',
        ];
        foreach ($messages as $cs => $en) {
            self::assertSame($cs, ErrorCatalog::lookup($cs, 'cs'));
            self::assertSame($en, ErrorCatalog::lookup($cs, 'en'));
        }
    }

    public function testJ6RowActivityAndCohortMessagesAreBilingual(): void
    {
        foreach (['Řádek nemá druh činnosti.', 'Druh činnosti řádku nemá v konceptu doložení.',
            'Dar přijatý na fond v nepodnikatelské činnosti musí mít na řádku fondu druh činnosti.',
            'Zdroj nemá doloženou cenovou kohortu.', 'Cenová kohorta musí mít předem doložené podmínky.',
            'Druh činnosti řádku nemá v konceptu průkazné doložení.', 'Cenová kohorta řádku nemá v konceptu průkazné doložení.'] as $cs) {
            self::assertSame($cs, ErrorCatalog::lookup($cs, 'cs'));
            self::assertNotSame($cs, ErrorCatalog::lookup($cs, 'en'), $cs);
        }
    }

    public function testEnLocaleReturnsInputForUnknownMessage(): void
    {
        self::assertSame(
            'Tohle není v katalogu',
            ErrorCatalog::lookup('Tohle není v katalogu', 'en'),
        );
    }

    public function testEmptyStringReturnsEmpty(): void
    {
        self::assertSame('', ErrorCatalog::lookup('', 'en'));
    }

    public function testPrefixMatchForExceptionMessages(): void
    {
        // V katalogu: "Email se nepodařilo odeslat: " => "Failed to send email: "
        // Volání s konkatenovanou příčinou musí prefix přeložit.
        self::assertSame(
            'Failed to send email: connection timeout',
            ErrorCatalog::lookup('Email se nepodařilo odeslat: connection timeout', 'en'),
        );
    }

    public function testLocaleStateGlobal(): void
    {
        Locale::set('en');
        self::assertSame('en', Locale::current());
        Locale::set('cs');
        self::assertSame('cs', Locale::current());
        // Reset na default po testu, aby neovlivnil další testy
    }

    public function testLocaleSetUnknownFallsBackToCs(): void
    {
        Locale::set('xx');
        self::assertSame('cs', Locale::current());
    }

    public function testAppendedEntryNumbersKeepTranslation(): void
    {
        $cs = 'Pro tuto akci nemáte oprávnění.';
        $en = ErrorCatalog::lookup($cs, 'en');
        self::assertNotSame($cs, $en);
        self::assertSame($en . ' Entry: #10, #11', ErrorCatalog::lookup($cs . ' Zápis: #10, #11', 'en'));
        self::assertSame($cs . ' Zápis: #10', ErrorCatalog::lookup($cs . ' Zápis: #10', 'cs'));
        self::assertSame('Neznámá hláška. Zápis: #10', ErrorCatalog::lookup('Neznámá hláška. Zápis: #10', 'en'));
    }

    public function testReceiptLeftUnassignedIsTranslatedWhole(): void
    {
        $kept = ' Doručenka zůstala uložená v nezařazených.';
        self::assertSame(
            'The delivery receipt does not belong to the sent message with this tax return, whose number is: 9900002.'
                . ' The delivery receipt remains among the unassigned ones.',
            ErrorCatalog::lookup('Doručenka nepatří k odeslané zprávě s tímto přiznáním, která má číslo: 9900002.' . $kept, 'en'),
        );
        self::assertSame('Neznámá hláška.' . $kept, ErrorCatalog::lookup('Neznámá hláška.' . $kept, 'en'));
    }
}
