<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Jmhz;

use MyInvoice\Service\Payroll\CzechBirthNumber;
use MyInvoice\Service\Payroll\Submission\Jmhz\Xml2027\Jmhz2027DocumentContract;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationIdentityService;

/**
 * Vykonávací implementace kontrol katalogu ČSSZ nad prvním profilem měsíčního
 * hlášení (`scenario_1`, `form:bezPriznaku`, řádné podání).
 *
 * Katalog 1.4.2.12 popisuje 206 kontrol textem, ne strojově. Tahle třída je
 * jediné místo, kde se text překládá do kódu, a drží tři pravidla:
 *
 * 1. **Sazby se nezadrátovávají.** Každý koeficient se bere z parametrických
 *    konstant katalogu, které jsou účinné k datu (0,288 v roce 2025 versus
 *    0,298 v roce 2026 u téže kontroly 10).
 * 2. **Chybějící atribut není nula.** Kontrola, jejíž vstupy v podání nejsou,
 *    vrací `NotApplicable`. Výjimkou jsou součtové vzorce, kde je nepřítomnost
 *    bloku doloženě rovna nule — a tam je to u každého sčítance napsané.
 * 3. **Co lokálně vyhodnotit nelze, se za splněné nevydává.** Kontroly proti
 *    registru ČSSZ končí `NotEvaluable` se zdůvodněním, ne `Passed`.
 *
 * Aritmetika je celočíselná. Pojistné se počítá v korunách, hodiny v tisícinách
 * a týdenní doba v setinách — porovnávat je přes float by pouštělo haléřové
 * rozdíly do kontroly, která má být přesná na korunu.
 */
final class JmhzScenario1ControlEvaluator
{
    /**
     * Hloubka jedné ELDP sekce: `pojisteni` → `eldpSeznam` → `eldp`. Kód
     * a počet dnů leží přímo v `eldp`, ale vyloučené a odečítané doby o úroveň
     * hlouběji, takže bez explicitní hloubky by se jedna sekce rozpadla na
     * několik skupin a kontroly, které tyhle hodnoty porovnávají, by nikdy
     * neměly obě pohromadě.
     */
    private const ELDP_SECTION_DEPTH = 3;

    private const MONTHLY_CHILD_DEPTH = 5;

    /**
     * Hloubka jednoho dítěte nebo jiné vyživující osoby ve výsledku ročního
     * zúčtování: `souhrnDataZec` → `rocniUhrny` → `vysledekRocnihoZuctovani`
     * → `zvyhodneniNaDeti` → `vyzivovaneDeti`/`jineOsoby` → dítě/osoba.
     */
    private const ANNUAL_RESULT_DEPTH = 6;

    /**
     * Kontroly, které ověřují stav v systémech ČSSZ nebo v naší evidenci
     * podání, a z vyrobeného XML je tedy vyhodnotit nelze. Nejsou to mezery
     * v pokrytí — rozhodne o nich až protokol o zpracování.
     */
    private const NOT_EVALUABLE = [
        // Storno součástí posílá opravné podání jen s hlavičkami stornovaných
        // formulářů, takže z jednoho XML nikdy nevyplývá, kolik součástí
        // v hlášení zůstane. Lokální vyhodnocení nad samotným podáním proto
        // odmítalo každé storno součásti. Pravidlo vynucuje
        // JmhzCorrectiveSubmissionService proti dosud platným součástem
        // původního hlášení (jmhz_cancellation_would_leave_no_valid_form).
        211 => 'Zda po stornu součástí zůstane v měsíčním hlášení platná součást,'
            . ' rozhoduje evidence původního hlášení a jeho přijatých oprav, ne'
            . ' obsah jednoho opravného podání.',
        // Nová DIS kontrola katalogu 1.4.2.10. Zda už idPodani ČSSZ zná s jiným
        // variabilním symbolem nebo obdobím, případně zda shodné R nebo S už
        // přijala, ví jen evidence ČSSZ. Lokálně za ni drží pořádek
        // JmhzSubmissionGuidPolicy a jedno řádné podání na povinnost; jako
        // nepokrytá by jinak zablokovala každé podání.
        22 => 'Jedinečnost GUID podání vůči variabilnímu symbolu, období a už'
            . ' přijatému řádnému či stornovacímu podání rozhoduje evidence'
            . ' ČSSZ, ne obsah jednoho XML.',
        // Okruh, ve kterém sleva podle § 7a náleží, se v hotovém XML nedá
        // přečíst: rozhoduje o něm druh činnosti (10239) a bližší určení
        // pracovněprávního vztahu (10502), a první profil ani jeden z nich
        // nevykazuje. Podmínku proto vynucuje resolver nad rozhodnutím
        // selektoru scénáře — viz `jmhz_employer_part_time_discount_activity_unsupported`.
        42 => 'Okruh slevy stojí na druhu činnosti (10239) a bližším určení'
            . ' pracovněprávního vztahu (10502), které první profil nevykazuje;'
            . ' podmínka se vynucuje před serializací, z podání ji ověřit nelze.',
        // 10243 „Zaměstnání malého rozsahu" nemá ve slovníku 1.4.1.6 mapování
        // na XSD, takže se z vyrobeného XML nedá přečíst vůbec. Vydávat
        // kontrolu za splněnou by znamenalo tvrdit, že prošla podmínka, na
        // kterou jsme se nikdy nemohli podívat. Podmínku proto vynucuje
        // sestavení ELDP řezu nad druhem vztahu ve zmrazeném zdroji: kód
        // s druhým znakem P u zaměstnání malého rozsahu ani u DPP nevznikne
        // (`jmhz_eldp_deferred_small_scale_unsupported`), třetí pozice B, F,
        // J, V, T a první pozice T–ZC s malým rozsahem se nesestavují vůbec.
        133 => 'Zaměstnání malého rozsahu (10243) nemá ve slovníku 1.4.1.6'
            . ' mapování na XSD, takže se z podání nedá přečíst; podmínka se'
            . ' vynucuje nad druhem vztahu před serializací.',
        143 => 'Katalog uvádí jen „standardní kontrola tvaru VS" bez algoritmu,'
            . ' takže by se musel uhodnout; shodu s registrem zaměstnavatelů'
            . ' ČSSZ navíc lokálně ověřit nelze.',
        164 => 'Lhůta splatnosti se odvozuje od data přijetí podání (10006),'
            . ' které přiděluje až ČSSZ; podle katalogu 1.4.2.12 kontrola platí'
            . ' jen od období 04/2026 (pojistné je splatné do 20. dne'
            . ' následujícího měsíce, o víkendu a svátku nejbližší pracovní den)'
            . ' a první přijatou pojistnou část zná evidence ČSSZ.',
        217 => 'Odkaz na GUID jiného podání ověří jen evidence ČSSZ.',
        218 => 'Existenci GUID stornovaného podání ověří jen evidence ČSSZ.',
        220 => 'Existenci GUID stornované součásti ověří jen evidence ČSSZ.',
        221 => 'O zamítnutí celého podání rozhoduje výsledek zpracování všech'
            . ' součástí na straně ČSSZ.',
        226 => 'Porovnání počtu součástí s registrem ČSSZ je možné až na straně'
            . ' ČSSZ (formuláře odloženého příjmu se do počtu nezapočítávají);'
            . ' nesoulad vede k částečnému přijetí a formální výzvě.',
        225 => 'Chybějící první dílčí podání se pozná až porovnáním došlých'
            . ' balíků na straně ČSSZ.',
        228 => 'Počet skutečně došlých dílčích podání zná jen ČSSZ.',
        // Katalog 1.4.2.11 sloučil v hlášce větve a1/a2 do jedné (nový řádný
        // formulář s novým GUID); pravidlo zůstává.
        238 => 'Shodu klíčů s předchozím řádným podáním drží evidence ČSSZ.',
        241 => 'Shodu metaatributů se stornovaným podáním drží evidence ČSSZ.',
        242 => 'Rozlišení rezidenta a nerezidenta stojí na atributu 10068,'
            . ' který první profil nevykazuje.',
        243 => 'Rozlišení rezidenta a nerezidenta stojí na atributu 10068,'
            . ' který první profil nevykazuje.',
        245 => 'Kontrola platí jen pro zaměstnavatele s jedinou mzdovou účtárnou'
            . ' a prahy se počítají podle druhu činnosti (10239); ani jedno'
            . ' z jednoho podání zjistit nelze.',
        261 => 'Shodu ID PPV a variabilního symbolu drží evidence ČSSZ.',
        262 => 'Existenci ID PPV ověřuje pouze registr ČSSZ.',
        263 => 'Existenci IK MPSV ověřuje pouze registr ČSSZ.',
        264 => 'Existenci dvojice IK MPSV a ID PPV ověřuje pouze registr ČSSZ.',
        // Katalog 1.4.2.11 změnil hlášku: slevu, kterou zaměstnavatel po lhůtě
        // opravným hlášením snížil, nelze v dalším opravném podání vykázat
        // vyšší než v posledním hlášení s akceptovanou pojistnou částí.
        // Pravidlo kontroly (L) zůstává nad záměrem OZUSPOJ.
        291 => 'Platnost oznámeného záměru uplatňovat slevu (OZUSPOJ) eviduje ČSSZ'
            . ' a slevu z posledního hlášení s akceptovanou pojistnou částí, se'
            . ' kterou ČSSZ porovná slevu sníženou po lhůtě, zná jen její evidence.',
        323 => 'Detekce duplicitního přijetí se opírá o identifikátor zprávy'
            . ' a čas přijetí, které přiděluje až ČSSZ.',
        348 => 'Nekritická kontrola integrity se opírá o dotazy do registru'
            . ' subjektů a pracovněprávních vztahů ČSSZ.',
        305 => 'Jedinečnost GUID podání vůči období a variabilnímu symbolu se'
            . ' rozhoduje nad evidencí podání, ne nad jedním XML.',
        311 => 'Jedinost ročního zúčtování v rámci roku se pozná až porovnáním'
            . ' více měsíčních hlášení.',
        321 => 'Pozitivní výčet povinných atributů souhrnné vrstvy je v katalogu'
            . ' popsaný odkazem na oblast, ne výčtem; bez doloženého seznamu by'
            . ' šlo o odhad.',
        // Z XML ne, nad zdrojem ano: resolver ji vynucuje blockerem
        // `jmhz_scenario1_withholding_above_thresholds`.
        325 => 'Prahy pro zálohovou daň se počítají podle druhu činnosti (10239),'
            . ' který první profil nevykazuje; podmínka se vynucuje před serializací.',
        326 => 'Jedinečnost řádného podání za období se rozhoduje nad evidencí'
            . ' podání, ne nad obsahem jednoho XML.',
        333 => 'O uplatnění slevy za leden až březen 2026 rozhoduje datum přijetí'
            . ' (10006) první přijaté pojistné části u ČSSZ.',
        334 => 'Ztotožnění osoby provádí kmenová evidence ČSSZ.',
        372 => 'Přebývající formuláře určí ČSSZ porovnáním identifikátorů,'
            . ' variabilního symbolu a trvání zaměstnání s registrem zaměstnanců.',
        375 => 'Zamítnutí souhrnné části a výsledek její opravy zná až ČSSZ.',
        376 => 'Zamítnutí pojistné části a výsledek její opravy zná až ČSSZ.',
        371 => 'Úplnost údajů o zaměstnávání cizinců (10414, 10105 až 10110)'
            . ' ověřuje cJMHZ nad registrem zaměstnanců, ne nad obsahem hlášení;'
            . ' jde o informativní výzvu k aktualizaci registrace (REGZEC A3).',
    ];

    /**
     * Kontroly, jejichž předpoklad v tomhle podání nenastal — pravidla pro
     * opravné a stornující hlášení, pro odložený příjem a pro roční atributy.
     *
     * Není to allowlist: u každé je uvedený atribut nebo typ podání, který ten
     * předpoklad zakládá. Jakmile se v podání objeví, kontrola přestane být
     * mimo profil a stane se z ní viditelná mezera v pokrytí. Kdyby se
     * vynechání zapsalo natvrdo, rozšíření serializéru by kontrolu tiše vypnulo.
     *
     * @var array<int, array{reason:string,absent:list<string>,not_type:list<string>}>
     */
    private const OUT_OF_PROFILE = [
        190 => [
            'reason' => 'Lhůta pro storno celého podání se týká jen podání typu S.',
            'absent' => [],
            'not_type' => ['S'],
        ],
        // Storno součásti se posílá v OPRAVNÉM podání s formulářem typu S,
        // ne v podání typu S. Kontrola tedy dopadá na typ O.
        204 => [
            'reason' => 'Lhůta pro storno součásti se týká jen opravného podání.',
            'absent' => [],
            'not_type' => ['O'],
        ],
        233 => [
            'reason' => 'Struktura opravného hlášení se týká jen podání typu O.',
            'absent' => [],
            'not_type' => ['O'],
        ],
        237 => [
            'reason' => 'Pravidlo pro stornující formuláře se týká jen podání typu O.',
            'absent' => [],
            'not_type' => ['O'],
        ],
        293 => [
            'reason' => 'Průběh studia se v podání nevykazuje.',
            'absent' => ['10263', '10264'],
            'not_type' => [],
        ],
        308 => [
            'reason' => 'Omezení částí se týká jen podání typu S.',
            'absent' => [],
            'not_type' => ['S'],
        ],
        123 => [
            'reason' => 'Specifická právní skutečnost (10408) se nevykazuje.',
            'absent' => ['10408', '10409'],
            'not_type' => [],
        ],
        130 => [
            'reason' => 'Průběh studia se v podání nevykazuje.',
            'absent' => ['10263', '10264'],
            'not_type' => [],
        ],
        148 => [
            'reason' => 'Specifická právní skutečnost (10408) se nevykazuje.',
            'absent' => ['10408'],
            'not_type' => [],
        ],
        259 => [
            'reason' => 'Směny v hlubinném hornictví se v podání nevykazují.',
            'absent' => ['10270', '10271', '10272'],
            'not_type' => [],
        ],
        336 => [
            'reason' => 'Podání neobsahuje formulář odloženého příjmu.',
            'absent' => ['10548'],
            'not_type' => [],
        ],
        337 => [
            'reason' => 'Podání neobsahuje formulář odloženého příjmu.',
            'absent' => ['10548'],
            'not_type' => [],
        ],
        338 => [
            'reason' => 'Podání neobsahuje formulář odloženého příjmu.',
            'absent' => ['10548'],
            'not_type' => [],
        ],
        339 => [
            'reason' => 'Podání neobsahuje formulář odloženého příjmu.',
            'absent' => ['10548'],
            'not_type' => [],
        ],
    ];

    /** Kód obce „Mimo ČR" v číselníku obcí od verze 2027 (ZP 070, kontrola 385). */
    private const MUNICIPALITY_ABROAD_2027 = '111111';

    /** Kontroly, které katalog 1.5.0.5 proti 1.4.2.12 zrušil. */
    private const REMOVED_IN_2027 = [57, 109, 267, 282];

    /**
     * Nové kontroly katalogu 1.5.0.5 s vykonávací implementací. Ostatní nové
     * kontroly jsou v {@see self::NOT_EVALUABLE_2027}.
     */
    private const IMPLEMENTED_2027 = [347, 350, 351, 362, 363, 366, 370, 378, 379, 383, 384, 385, 387, 388, 389, 390];

    /**
     * Lokálně neověřitelné kontroly ve verzi 2027. Doplňují a přepisují
     * {@see self::NOT_EVALUABLE}; ve verzi 2026 se nepoužijí.
     */
    private const NOT_EVALUABLE_2027 = [
        245 => 'Kontrola platí jen pro zaměstnavatele s jedinou mzdovou účtárnou'
            . ' (10221) a sčítá příjmy všech vztahů osoby; ani jedno z jednoho'
            . ' podání zjistit nelze.',
        325 => 'Kontrola platí jen pro zaměstnavatele s jedinou mzdovou účtárnou'
            . ' (10221) a sčítá příjmy všech vztahů osoby; ani jedno z jednoho'
            . ' podání zjistit nelze.',
        365 => 'Že byl pracovněprávní vztah ukončen nejpozději posledním dnem'
            . ' rozhodného období, ověří cJMHZ proti registru.',
        380 => 'Počet mzdových účtáren a úhrny příjmů ze všech dohod o provedení'
            . ' práce a ostatních vztahů ověří ČSSZ nad všemi formuláři osoby.',
        382 => 'Kontrola platí jen pro zaměstnavatele s jedinou mzdovou účtárnou'
            . ' (10221) a sčítá příjmy všech vztahů osoby; ani jedno z jednoho'
            . ' podání zjistit nelze.',
    ];

    public function __construct(
        private readonly JmhzControlParameterCatalog $parameters,
        private readonly JmhzDeadlinePolicy $deadlines,
        private readonly ?JmhzExternalCodebookCatalog $externalCodebooks = null,
        private readonly ?JmhzCodebookCatalog $codebooks = null,
        private readonly JmhzSpecVersion $version = JmhzSpecVersion::V2026,
    ) {}

    /** Ročník specifikace, jehož katalog kontrol evaluátor vykonává. */
    public function version(): JmhzSpecVersion
    {
        return $this->version;
    }

    /** @return list<int> */
    public function implementedControlIds(): array
    {
        $ids = $this->implemented2026ControlIds();
        if ($this->version !== JmhzSpecVersion::V2027) {
            return $ids;
        }
        $ids = array_values(array_diff(
            $ids,
            self::REMOVED_IN_2027,
            array_keys(self::NOT_EVALUABLE_2027),
        ));

        return [...$ids, ...self::IMPLEMENTED_2027];
    }

    /** @return list<int> */
    private function implemented2026ControlIds(): array
    {
        return [
            1, 3, 4, 7, 8, 9, 10, 11, 12, 13, 20, 23, 29, 31, 36, 37, 43, 44, 45, 50, 56, 57, 58,
            59, 60, 61, 62, 72, 74, 78, 79, 81, 82, 84, 87, 88, 90, 93, 94, 95, 96, 97, 98, 99, 100,
            103, 109, 110, 111, 112, 113, 114, 115, 118, 121, 124, 126, 127, 128, 129, 131, 132, 134, 135, 137, 138, 142, 144, 145, 152,
            150, 151, 153, 154, 155, 156, 157, 158, 159, 162, 165, 167, 168, 170, 188, 194,
            190, 204, 207, 208, 209, 213, 214, 215,
            191, 192, 193, 216, 227, 229, 230, 232, 233, 235,
            236, 237, 240, 244, 248, 251, 258,
            253, 255, 260, 265, 267, 269, 270, 271, 272, 273, 275, 276, 277, 278, 280, 282, 283, 284, 286, 290,
            292, 296, 297, 298, 299, 300, 301, 302, 303, 304, 306, 307, 308, 309, 310, 312, 315, 328, 329, 330, 331, 332,
            335, 336, 337, 338, 339, 341, 342, 343, 354, 355, 368, 369,
        ];
    }

    /**
     * Kontroly mimo vykazovaný profil: důvod, atributy, jejichž přítomnost
     * kontrolu vrací do hry, a typy podání, na které dopadá.
     *
     * @return array<int, array{reason:string,absent:list<string>,not_type:list<string>}>
     */
    public function outOfProfileControls(): array
    {
        return self::OUT_OF_PROFILE;
    }

    /** @return array<int, string> */
    public function notEvaluableControlIds(): array
    {
        if ($this->version !== JmhzSpecVersion::V2027) {
            return self::NOT_EVALUABLE;
        }

        return array_replace(self::NOT_EVALUABLE, self::NOT_EVALUABLE_2027);
    }

    /**
     * Místa, kde se doslovné znění katalogu vědomě neuplatňuje, protože by
     * neprošlo ani bezvadné podání. Patří do výstupu, ne jen do komentáře:
     * účetní má vidět, kde se od textu odchylujeme.
     *
     * Ověřeno proti skutečnému protokolu ČSSZ. Referenční hlášení za 07/2026
     * (VS 4442070407, podáno 4. 8. 2026) má základ 4 500 Kč a pojistné
     * zaměstnance 320 Kč, tedy 7,111 % — doslovnou dolní mez 7,171 %
     * (= 322,69 Kč) by neprošlo. Počet dnů 31 proti intervalu 1.–31. 7. by
     * neprošel ani doslovné znění kontroly 134 (31 <= 30). ČSSZ přesto vrátila
     * „Hlášení je zpracováno a je úplné" (stav 1). Doslovný text katalogu tedy
     * skutečně odmítá platná podání a vynucovat ho by bylo chybné.
     *
     * @return array<int, string>
     */
    public function documentedDeviations(): array
    {
        $deviations = [
            168 => 'Vedle tolerance žádá katalog i dolní mez 7,171 % z úhrnu'
                . ' vyměřovacích základů. Na minimálním případě (základ 1 000 Kč,'
                . ' pojistné 71 Kč) by ji neprošlo ani zcela správné podání,'
                . ' protože pojistné se zaokrouhluje u každého zaměstnance zvlášť.'
                . ' Vynucuje se jen tolerance; o skutečné mezi rozhodne protokol.',
            170 => 'Vedle tolerance žádá katalog i dolní mez 6,565 % z úhrnu'
                . ' vyměřovacích základů. Je to táž konstrukce jako u kontroly 168'
                . ' a se stejným důsledkem: sleva se zaokrouhluje u každého'
                . ' zaměstnance zvlášť, takže by mez neprošlo ani správné podání.'
                . ' Vynucuje se jen tolerance; o mezi rozhodne protokol.',
            270 => 'Táž konstrukce jako u kontroly 168 a 170 — vedle tolerance'
                . ' žádá katalog dolní mez 7,171 %, která by odmítla i správné'
                . ' podání. Vynucuje se jen tolerance.',
        ];
        return $deviations;
    }

    public function handles(int $controlId): bool
    {
        return isset($this->notEvaluableControlIds()[$controlId])
            || isset(self::OUT_OF_PROFILE[$controlId])
            || in_array($controlId, $this->implementedControlIds(), true);
    }

    /**
     * Parametrické konstanty, které implementace kontroly vědomě používá.
     * Guard v testech porovná seznam s vazbami z katalogu, aby se přesun sazby
     * mezi kontrolami nedal přehlédnout.
     *
     * @return array<int, list<string>>
     */
    public function declaredParameterKeys(): array
    {
        $keys = $this->declared2026ParameterKeys();
        if ($this->version !== JmhzSpecVersion::V2027) {
            return $keys;
        }

        return $keys + [
            370 => ['source_row_25'],
            379 => ['source_row_26', 'source_row_27', 'source_row_28', 'source_row_29', 'source_row_30'],
            383 => ['source_row_31'],
        ];
    }

    /** @return array<int, list<string>> */
    private function declared2026ParameterKeys(): array
    {
        return [
            3 => ['source_row_6'],
            45 => ['source_row_12'],
            8 => ['source_row_3'],
            10 => ['source_row_4'],
            118 => ['source_row_7'],
            74 => ['source_row_15'],
            167 => ['source_row_5'],
            // Tolerance 7,1 % je v textu kontroly 168, ale katalog ji vede pod
            // parametrem svázaným s kontrolami 118 a 270, proto se uvádí navíc.
            168 => ['source_row_7'],
            170 => ['source_row_9'],
            270 => ['source_row_7'],
            271 => ['source_row_16'],
            315 => ['source_row_3', 'source_row_4', 'source_row_5'],
        ];
    }

    /**
     * Parametry, které katalog kontrole přiřazuje, ale my je VĚDOMĚ neuplatňujeme.
     *
     * Bez tohohle seznamu by stačilo sazbu uvést mezi deklarovanými a guard by
     * byl spokojený, i kdyby ji kód nikdy nepřečetl — přesně tak se dolní mez
     * u kontroly 168 dokázala tvářit jako pokrytá.
     *
     * @return array<int, list<string>>
     */
    public function unenforcedParameterKeys(): array
    {
        return [
            // Dolní meze nad tolerancí. Na doložených případech by jimi
            // neprošlo ani zcela správné podání, viz `documentedDeviations()`.
            168 => ['source_row_8'],
            170 => ['source_row_10'],
            270 => ['source_row_8'],
        ];
    }

    /** @return list<JmhzControlVerdict> */
    public function evaluate(
        int $controlId,
        JmhzAttributeProjection $projection,
        JmhzControlContext $context,
    ): array {
        $reason = $this->notEvaluableControlIds()[$controlId] ?? null;
        if ($reason !== null) {
            return [JmhzControlVerdict::notEvaluable(
                JmhzAttributeProjection::PART_SUBMISSION,
                $reason,
            )];
        }
        $outOfProfile = $this->outOfProfile($controlId, $projection);
        if ($outOfProfile !== null) {
            return [$outOfProfile];
        }
        if ($this->version === JmhzSpecVersion::V2027) {
            if (in_array($controlId, self::REMOVED_IN_2027, true)) {
                throw new \OutOfBoundsException("Kontrola JMHZ {$controlId} ve verzi 2027 neexistuje.");
            }
            $verdicts = $this->evaluate2027($controlId, $projection, $context);
            if ($verdicts !== null) {
                return $verdicts;
            }
        }

        return match ($controlId) {
            1 => $this->employerDiscountHeadcount($projection),
            82 => $this->payoutDateForSpecificLegalFact($projection),
            3 => $this->employerDiscountAmount($projection),
            4 => $this->insurancePayable($projection),
            45 => $this->shorterWorkingTimeWithinLimit($projection),
            137 => $this->discountReasonRequired($projection),
            138 => $this->shorterWorkingTimeRequiredForReason($projection),
            156 => $this->riskCategorizationFromCodebook($projection),
            331 => $this->deferredIncomeTypeFromCodebook($projection),
            // Katalog 1.4.2.11 v 336 vyjmenovává jen příjem a roční zúčtování po
            // skončení a jejich součet; typy s „PPV dále neprobíhá" pokrývá 339.
            // Výsledek pro typy mimo výčet je tentýž (rozhoduje registr), proto
            // seznam zůstává; aplikace sama tvoří jen typ 1.
            336 => $this->deferredIncomeRegistryCheck(
                $projection,
                ['1', '2', '4', '5', '6'],
                'Že je pracovněprávní vztah uzavřený a datum skončení (10224) leží'
                    . ' před rozhodným obdobím, ověří cJMHZ proti registru; aplikace'
                    . ' odložený příjem připouští jen u vztahu skončeného před'
                    . ' vykazovaným měsícem.',
            ),
            337 => $this->deferredIncomeRegistryCheck(
                $projection,
                ['3'],
                'Že pracovněprávní vztah v období určeném měsícem a rokem hlášení'
                    . ' (10010, 10011) stále trvá, ověří cJMHZ proti registru.',
            ),
            338 => $this->deferredIncomeEldpCodeSecondPosition($projection),
            339 => $this->deferredIncomeRegistryCheck(
                $projection,
                ['2', '3', '6'],
                'Existenci pracovněprávního vztahu v měsíci odloženého příjmu'
                    . ' ověří cJMHZ proti registru.',
            ),
            158 => $this->discountReasonFromCodebook($projection),
            188 => $this->employerDiscountOnlyOnOneEmployment($projection),
            191 => $this->annualSettlementMonths($projection),
            192 => $this->annualRequestMonths($projection),
            193 => $this->januaryOnlyAnnualTotals($projection),
            78 => $this->annualSettlementSum($projection),
            79 => $this->annualSettlementResultRequired($projection),
            112 => $this->annualChildDetailsRequired($projection),
            124 => $this->annualSpouseDetailsRequired($projection),
            126 => $this->annualOtherCaregiverComplete($projection),
            214 => $this->annualChildUnderTwentySix($projection),
            111 => $this->annualSpouseZtpMonths($projection),
            115 => $this->annualSpouseIdentity($projection),
            276 => $this->annualSpouseMonthsRange($projection),
            277 => $this->annualSpouseChildIdentity($projection),
            278 => $this->annualSpouseChildUnderFive($projection),
            292 => $this->annualSpouseMonthsByChildAge($projection),
            230 => $this->annualChildOrdersDoNotCollide($projection),
            312 => $this->annualChildOrdersAreContinuous($projection),
            310 => $this->annualResultForbiddenWhenNotPerformed($projection),
            207 => $this->employerDiscountBaseMatchesForms($projection),
            7 => $this->employerBaseMatchesForms($projection),
            59 => $this->eldpAssessmentBaseConditions($projection),
            8 => $this->employerInsuranceRate($projection, '10024', '10023', 'source_row_3'),
            9 => $this->employerPartialBaseMatchesForms($projection, '10025', '10479'),
            142 => $this->employerPartialBaseMatchesForms($projection, '10483', '10480'),
            10 =>$this->employerInsuranceRate($projection, '10026', '10025', 'source_row_4'),
            11 => $this->employerInsuranceTotal($projection),
            12 => $this->employeeInsuranceMatchesForms($projection),
            13 => $this->insuranceTotal($projection),
            20 => $this->workedHoursCoverOvertime($projection),
            29 => $this->surchargeTotalCoversNamedSurcharges($projection),
            36 => $this->overtimeHoursRequireSurchargeAmount($projection),
            23 => $this->unworkedHoursCoverVacation($projection),
            43, 44 => $this->insuranceIntervalOrderedAndFilled($projection),
            56 => $this->dateNotAfterFilling($projection, '10272'),
            57 => $this->riskyHoursWithinWorkedHours($projection),
            58 => $this->insuranceDaysWithinMonth($projection),
            60 => $this->summaryDateBeforeFilling($projection),
            61, 62 => $this->schemaValidated($context),
            84 => $this->packageOrdinalWithinCount($projection),
            87 => $this->eldpCodeMatchesActivity($projection),
            88 => $this->filledAtNotInFuture($projection, $context),
            93 => $this->packageFormCountWithinTotal($projection),
            97 => $this->atMostIncome($projection, '10289'),
            103 => $this->temporaryAssignmentIdentified($projection),
            81 => $this->temporaryAssignmentUserBirthNumber($projection),
            98 => $this->dayCountsWithinMonth($projection),
            99 => $this->eldpValidityWithinPeriod($projection),
            109 => $this->atMostIncome($projection, '10416'),
            110 => $this->monthlyChildOrdersAreContinuous($projection),
            113 => $this->otherHouseholdCaregiverBirthIdentifier($projection),
            114 => $this->monthlyChildHasBirthIdentifier($projection),
            127 => $this->otherHouseholdCaregiverComplete($projection),
            128 => $this->monthlyChildCreditComplete($projection),
            118 => $this->employeeSocialInsuranceRate($projection),
            315 => $this->employerSocialInsuranceRate($projection),
            121 => $this->sumMatchesWhenPositive(
                $projection,
                '10357',
                ['10358', '10359', '10360', '10362', '10536'],
            ),
            165 => $this->sumMatchesWhenPositive(
                $projection,
                '10366',
                ['10473', '10474', '10475'],
                [self::PRISONER_FORM],
            ),
            170 => $this->employeeDiscountTolerance(
                $projection,
                '10487',
                '10486',
                'source_row_9',
            ),
            208 => $this->onlyWithFlag($projection, '10491', '10490'),
            209 => $this->employeeDiscountMatchesForms($projection),
            280 => $this->employeeDiscountMatchesForms($projection, '10545', '10547'),
            213 => $this->employeeDiscountBaseMatchesForms($projection),
            215 => $this->monthlyChildUnderTwentySix($projection),
            216 => $this->assessmentBaseSum($projection),
            270 => $this->employeeDiscountTolerance(
                $projection,
                '10545',
                '10544',
                'source_row_7',
            ),
            269 => $this->employeeDiscountBaseMatchesForms(
                $projection,
                '10544',
                '10546',
                'v ovocnářství a pěstování zeleniny',
            ),
            298 => $this->employeeDiscountHeadcountWithinForms(
                $projection,
                '10543',
                '10546',
                'v ovocnářství a pěstování zeleniny',
            ),
            271 => $this->orchardDiscountAgainstAverageWage($projection),
            272 => $this->onlyWithFlag($projection, '10547', '10546'),
            273 => $this->orchardDiscountMatchesInsurance($projection),
            275 => $this->discountsAreExclusive($projection),
            284 => $this->assessmentBaseComponentPresence($projection),
            296 => $this->orchardDiscountOnlyOnDpp($projection),
            297 => $this->employeeDiscountHeadcountWithinForms($projection),
            328 => $this->emptyWhenZero(
                $projection,
                '10375',
                ['10462', '10463', '10464', '10465', '10466', '10468', '10469'],
            ),
            329 => $this->emptyWhenZero(
                $projection,
                '10357',
                ['10358', '10359', '10360', '10362', '10536'],
            ),
            135 => $this->insuranceDaysAgainstEldpCode($projection),
            157 => $this->eldpCodeFromCodebook($projection),
            190 => $this->cancellationWindow($projection, $context),
            204 => $this->componentCancellationWindow($projection, $context),
            232 => $this->regularStructureComplete($projection),
            233 => $this->amendmentStructureNonEmpty($projection),
            308 => $this->cancellationWithoutParts($projection),
            235 => $this->declaredFormCountMatchesReality($projection),
            227 => $this->totalFormCountMatchesReality($projection),
            229 => $this->monthlyChildOrdersDoNotCollide($projection),
            236 => $this->regularSubmissionHasOnlyRegularForms($projection),
            237 => $this->cancelledFormsHaveHeaderOnly($projection),
            240 => $this->packageMetadataPresent($projection),
            // Povinnost položek podle matice datových scénářů a interakcí; katalog
            // ji vede jen pro ePortál, proto nález 341 podání neblokuje.
            341 => JmhzMatrixRequirementCheck::forVersion($this->version)->evaluate($projection),
            342 => $this->schemaValidated($context),
            343 => $this->formTypeMatchesActivity($projection),
            244 => $this->noCreditsWithoutDeclaration($projection),
            248 => $this->summaryDataOnlyOnPrimary($projection),
            258 => $this->employerDeductionAmountsWhenFlagged($projection),
            251 => $this->employmentIdentifierUniqueAcrossReport($projection),
            267 => $this->wageBreakdownEmptyWhenWageZero($projection),
            282 => $this->riskyHoursEmptyWhenNoWorkedHours($projection),
            283 => $this->incomeBreakdownEmptyWhenIncomeZero($projection),
            300, 301 => $this->packageFormLimit($projection),
            303 => $this->formHasExactlyOneBody($projection),
            306, 354 => $this->formGuidUniqueWithinSubmission($projection),
            307 => $this->eldpDetailEmptyWithoutCode($projection),
            309 => $this->insuranceDaysAgainstDeductedTime($projection),
            330 => $this->eldpCodeRequiredWithDays($projection),
            332 => $this->primaryFlagRequired($projection),
            368 => $this->eldpDaysWithinCodeValidity($projection),
            369 => $this->eldpCodeValidityRequired($projection),
            31, 131 => $this->periodNotBeforeStart($projection),
            37 => $this->personIdentifierChecksum($projection),
            50 => $this->assessmentBaseNotNegative($projection),
            72 => $this->incomeNotNegative($projection),
            74 => $this->taxBonusFloor($projection),
            90 => $this->periodAlreadyClosed($projection, $context),
            290 => $this->lateSubmissionDiscount($projection, $context),
            94 => $this->nonNegativeScaled($projection, '10259'),
            95 => $this->nonNegativeScaled($projection, '10260'),
            // Katalog 1.4.2.11 zmírnil 96 na „(10261) >= 0": nulová týdenní doba
            // projde, jak ji kontrola vyhodnocovala už dřív.
            96 => $this->nonNegativeScaled($projection, '10261'),
            100 => $this->eldpValidityOrdering($projection),
            129 => $this->monthInRange($projection),
            132 => $this->amendmentWindow($projection, $context),
            134 => $this->insuranceDaysWithinInterval($projection),
            144 => $this->obstacleWithinAgreedFund($projection, '10471'),
            145 => $this->obstacleWithinAgreedFund($projection, '10472'),
            150 => $this->collectiveAgreementTypes($projection),
            151 => $this->ownershipForm($projection),
            194 => $this->decemberOnlyEmployerAnnual($projection),
            152, 335 => $this->workplaceMunicipality($projection),
            153 => $this->workplaceCountry($projection),
            302 => $this->temporaryAssignmentUserCountry($projection),
            154 => $this->activePolicyInstrument($projection),
            155 => $this->activityFromCodebook($projection),
            159 => $this->activePolicyInstrumentRequired($projection),
            162 => $this->employerBasePresence($projection),
            167 => $this->employerInsuranceRate($projection, '10484', '10483', 'source_row_5'),
            168 => $this->employeeInsuranceTolerance($projection),
            253 => $this->employmentIdentifierUnique($projection),
            255 => $this->primaryEmploymentAtLeastOne($projection),
            260 => $this->primaryEmploymentAtMostOne($projection),
            265 => $this->monthlyChildOrderFromCodebook($projection),
            286 => $this->unworkedHoursBreakdownEmpty($projection),
            299 => $this->insuranceIntervalWithinPeriod($projection),
            304 => $this->taxBaseNotNegative($projection),
            355 => $this->govTalkVariableSymbol($projection, $context),
            // Kontrola mimo profil, jejíž rozhodný atribut se v podání objevil.
            // Výjimka by tady byla horší než přiznaná mezera — podání se má
            // zastavit na neúplném pokrytí, ne spadnout uprostřed nácviku.
            default => isset(self::OUT_OF_PROFILE[$controlId])
                ? [JmhzControlVerdict::unimplemented(
                    JmhzAttributeProjection::PART_SUBMISSION,
                    'Podání nově obsahuje údaje, kterých se kontrola týká,'
                        . ' ale vykonávací implementaci zatím nemá.',
                )]
                : throw new \OutOfBoundsException(
                    "Kontrola JMHZ {$controlId} nemá vykonávací implementaci.",
                ),
        };
    }

    // --- pojistná část ----------------------------------------------------

    /** @return list<JmhzControlVerdict> */
    private function employerInsuranceRate(
        JmhzAttributeProjection $projection,
        string $insuranceId,
        string $baseId,
        string $parameterKey,
    ): array {
        $pvpoj = $projection->pvpoj();
        $insurance = $pvpoj->integer($insuranceId);
        $base = $pvpoj->integer($baseId);
        if ($insurance === null && $base === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        // U nulového základu ČSSZ ve vlastních příkladech pojistné neuvádí —
        // sazba z nuly je nula, takže vynechání nic neztrácí. U nenulového
        // základu je chybějící pojistné vada; dopočítat ho nulou by zakrylo
        // neodvedené pojistné.
        if ($insurance === null && $base === 0) {
            return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
        }
        if ($insurance === null || $base === null) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Vykázán jen jeden z údajů {$baseId} a {$insuranceId}; sazbu nelze ověřit.",
            )];
        }
        $expected = $this->parameters->multiplyCeil(
            $base,
            $parameterKey,
            $this->periodStart($projection),
        );
        if ($insurance !== $expected) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Pojistné {$insuranceId} = {$insurance} Kč neodpovídá sazbě ze základu"
                    . " {$baseId} = {$base} Kč; očekáváno {$expected} Kč.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    /**
     * Kontrola 118: pojistné zaměstnance (10370) = sazba z jeho vyměřovacího
     * základu (10477), zaokrouhleno nahoru na celé koruny.
     *
     * Chybějící základ tu není „neaplikovatelné". ČSSZ ho bere jako nulu, takže
     * podání s vykázaným pojistným a bez základu odmítne — ověřeno odmítnutím
     * v testovacím prostředí. Kontrola proto musí padnout stejně jako tam,
     * jinak by lokální brána pustila dál něco, co ČSSZ vrátí.
     *
     * @return list<JmhzControlVerdict>
     */
    private function employeeSocialInsuranceRate(JmhzAttributeProjection $projection): array
    {
        return $this->socialInsuranceRate($projection, '10370', ['source_row_7']);
    }

    /**
     * Kontrola 315: pojistné zaměstnavatele (10481) = součet sazeb z dílčích
     * vyměřovacích základů podle § 5a odst. 1 ZPSZ (10478 písm. a, 10479
     * písm. b, 10480 písm. c). Nejsou-li dílčí základy vykázané, počítá se
     * jediná sazba ze základu zaměstnance (10477).
     *
     * Každý mezivýpočet se zaokrouhluje nahoru samostatně — zaokrouhlení až
     * ze součtu by u tří složek dalo jiný haléřový výsledek než ČSSZ.
     *
     * @return list<JmhzControlVerdict>
     */
    private function employerSocialInsuranceRate(JmhzAttributeProjection $projection): array
    {
        return $this->socialInsuranceRate(
            $projection,
            '10481',
            ['source_row_3', 'source_row_4', 'source_row_5'],
            ['10478', '10479', '10480'],
        );
    }

    /**
     * @param list<string> $rateKeys sazby v pořadí odpovídajícím `$partIds`;
     *     první z nich platí i pro výpočet ze základu 10477
     * @param list<string> $partIds dílčí základy podle § 5a; prázdné u sazby,
     *     která žádný rozpad nezná
     * @return list<JmhzControlVerdict>
     */
    private function socialInsuranceRate(
        JmhzAttributeProjection $projection,
        string $insuranceId,
        array $rateKeys,
        array $partIds = [],
    ): array {
        $onDate = $this->periodStart($projection);

        return $this->perForm(
            $projection,
            function (JmhzAttributeScope $form) use (
                $insuranceId,
                $rateKeys,
                $partIds,
                $onDate,
            ): ?string {
                $insurance = $form->integer($insuranceId);
                $parts = [];
                foreach ($partIds as $index => $partId) {
                    $value = $form->integer($partId);
                    if ($value !== null) {
                        $parts[$index] = $value;
                    }
                }
                $base = $form->integer('10477');
                if ($insurance === null && $parts === [] && $base === null) {
                    return null;
                }
                if ($parts !== []) {
                    $expected = 0;
                    foreach ($parts as $index => $value) {
                        $expected += $this->parameters->multiplyCeil(
                            $value,
                            $rateKeys[$index] ?? $rateKeys[0],
                            $onDate,
                        );
                    }
                } else {
                    // Vykázané pojistné bez základu je právě ten případ, na
                    // kterém ČSSZ podání zamítla: základ se dopočítat nedá
                    // a nula z něj dá nulové očekávané pojistné.
                    $expected = $this->parameters->multiplyCeil(
                        $base ?? 0,
                        $rateKeys[0],
                        $onDate,
                    );
                }
                $reported = $insurance ?? 0;
                if ($reported === $expected) {
                    return null;
                }
                $from = $parts === []
                    ? 'vyměřovacího základu 10477 = ' . ($base ?? 0) . ' Kč'
                    : 'dílčích vyměřovacích základů podle § 5a';

                return "Pojistné {$insuranceId} = {$reported} Kč neodpovídá sazbě z "
                    . "{$from}; očekáváno {$expected} Kč.";
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function employerInsuranceTotal(JmhzAttributeProjection $projection): array
    {
        $pvpoj = $projection->pvpoj();
        $total = $pvpoj->integer('10027');
        if ($total === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        // Nepřítomný sčítanec je doloženě nula: bez zaměstnanců v dané skupině
        // se odpovídající blok pojistné části neuvádí vůbec.
        $sum = ($pvpoj->integer('10024') ?? 0)
            + ($pvpoj->integer('10026') ?? 0)
            + ($pvpoj->integer('10484') ?? 0);
        if ($total !== $sum) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Pojistné za zaměstnavatele celkem {$total} Kč neodpovídá součtu"
                    . " dílčích sazeb {$sum} Kč.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    /** @return list<JmhzControlVerdict> */
    private function insuranceTotal(JmhzAttributeProjection $projection): array
    {
        $pvpoj = $projection->pvpoj();
        $total = $pvpoj->integer('10029');
        $employer = $pvpoj->integer('10027');
        $employee = $pvpoj->integer('10028');
        if ($total === null && $employer === null && $employee === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        if ($total === null || $employer === null || $employee === null) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                'Pojistná část vykazuje jen část trojice celkem/zaměstnavatel/zaměstnanec;'
                    . ' chybějící sčítanec není nula.',
            )];
        }
        if ($total !== $employer + $employee) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Pojistné celkem {$total} Kč neodpovídá součtu {$employer} + {$employee} Kč.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    /**
     * Pojistná část musí sedět na součet součástí. Je to jediná kontrola, která
     * spojí souhrn za zaměstnavatele s individualizovanými formuláři — bez ní
     * projde podání, kde se odvod a rozpad rozcházejí.
     *
     * @return list<JmhzControlVerdict>
     */
    private function employeeInsuranceMatchesForms(JmhzAttributeProjection $projection): array
    {
        $total = $projection->pvpoj()->integer('10028');
        if ($total === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        if ($this->hasPrisonerForm($projection)) {
            return [$this->prisonerContributionsUnitemized('10370')];
        }
        $sum = 0;
        $seen = false;
        foreach ($projection->forms() as $form) {
            $value = $form->integer('10370');
            if ($value === null) {
                continue;
            }
            $seen = true;
            $sum += $value;
        }
        if (!$seen && $total !== 0) {
            // Vykázaný odvod bez jediné součásti, která by ho doložila, je
            // právě ten rozpor, kvůli kterému kontrola existuje.
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Pojistné za zaměstnance {$total} Kč nedokládá žádná součást"
                    . ' individualizované části.',
            )];
        }
        if (!$seen) {
            return [JmhzControlVerdict::notApplicable(
                JmhzAttributeProjection::PART_PVPOJ,
                'Žádná součást nevykazuje sociální pojištění zaměstnance.',
            )];
        }
        if ($total !== $sum) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Pojistné za zaměstnance {$total} Kč neodpovídá součtu za jednotlivé"
                    . " součásti {$sum} Kč.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    private function hasPrisonerForm(JmhzAttributeProjection $projection): bool
    {
        foreach ($projection->forms() as $form) {
            if (in_array(self::PRISONER_FORM, $form->bodies(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kontroly 7 a 12 poměřují pojistnou část se součtem součástí, a formulář
     * vězně vyměřovací základ ani pojistné (10477 až 10480, 10370) nenese,
     * přestože se za odsouzeného zařazeného do práce pojistné platí (§ 11
     * ZPSZ). Kontrola 12 takové scénáře výslovně „nevyhodnocuje"; z jednoho
     * XML se proto nedá říct, jaký podíl pojistné části na vězně připadá.
     */
    private function prisonerContributionsUnitemized(string $attributeId): JmhzControlVerdict
    {
        return JmhzControlVerdict::notEvaluable(
            JmhzAttributeProjection::PART_PVPOJ,
            "Formulář vězně atribut {$attributeId} nenese, pojistná část ale pojistné"
                . ' za odsouzené zařazené do práce obsahuje; součet součástí s ní'
                . ' nelze porovnat.',
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function employerDiscountHeadcount(JmhzAttributeProjection $projection): array
    {
        $headcount = $projection->pvpoj()->integer('10030');
        if ($headcount === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        $claimed = 0;
        foreach ($projection->forms() as $form) {
            if ($form->boolean('10372') === true) {
                ++$claimed;
            }
        }
        if ($headcount !== $claimed) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Počet zaměstnanců se slevou na pojistném {$headcount} neodpovídá"
                    . " počtu součástí s uplatněnou slevou {$claimed}.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    /** @return list<JmhzControlVerdict> */
    private function employerDiscountAmount(JmhzAttributeProjection $projection): array
    {
        $pvpoj = $projection->pvpoj();
        $discount = $pvpoj->integer('10032');
        $base = $pvpoj->integer('10031');
        if ($discount === null && $base === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        if ($discount === null || $base === null) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                'Sleva na pojistném je vykázána bez úhrnu vyměřovacích základů, nebo naopak.',
            )];
        }
        $percent = $this->parameters->integerValue(
            'source_row_6',
            $this->periodStart($projection),
        );
        $expected = intdiv($base * $percent + 99, 100);
        if ($discount !== $expected) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Sleva na pojistném {$discount} Kč neodpovídá {$percent} % z úhrnu"
                    . " {$base} Kč; očekáváno {$expected} Kč.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    // --- sleva zaměstnavatele podle § 7a ----------------------------------

    /**
     * Kontrola 45 — rozsah kratší pracovní nebo služební doby (10373) nesmí
     * překročit mez katalogu, tedy 30 hodin týdně podle § 7a odst. 2.
     *
     * Mez je parametrická konstanta, ne literál: ČSSZ ji vede jako hodnotu
     * účinnou k datu a mění ji stejně jako sazby.
     *
     * @return list<JmhzControlVerdict>
     */
    private function shorterWorkingTimeWithinLimit(
        JmhzAttributeProjection $projection,
    ): array {
        $limit = $this->parameters->integerValue(
            'source_row_12',
            $this->periodStart($projection),
        );

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($limit): ?string {
                $hours = $form->scaled('10373');
                if ($hours === null) {
                    return null;
                }
                if (self::compareScaled($hours, [$limit, 0]) > 0) {
                    return "Rozsah kratší pracovní/služební doby překračuje mez"
                        . " {$limit} hodin.";
                }

                return null;
            },
        );
    }

    /**
     * Kontrola 137 — uplatněná sleva (10372) musí nést důvod (10374).
     *
     * @return list<JmhzControlVerdict>
     */
    private function discountReasonRequired(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            if ($form->boolean('10372') !== true) {
                return null;
            }
            if ($form->value('10374') === null) {
                return 'Uplatněná sleva na pojistném zaměstnavatele nemá vyplněný'
                    . ' důvod uplatnění.';
            }

            return null;
        });
    }

    /**
     * Kontrola 138 — u důvodů „A" až „F" musí být vyplněn rozsah kratší
     * pracovní nebo služební doby (10373), u ostatních vyplněn být nesmí.
     *
     * Rozdíl není kosmetický: podmínku kratší doby váže § 7a odst. 2 výslovně
     * jen na okruh podle odst. 1 písm. a) až f). Zaměstnanci mladšímu 21 let
     * podle písmene g) sleva náleží i při plném úvazku, a vykázaný rozsah by
     * u něj tvrdil podmínku, kterou zákon nestanoví.
     *
     * @return list<JmhzControlVerdict>
     */
    private function shorterWorkingTimeRequiredForReason(
        JmhzAttributeProjection $projection,
    ): array {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $reason = $form->value('10374');
            $hours = $form->value('10373');
            if ($reason === null) {
                // Vyplněný rozsah bez důvodu je vada, ale hlásí ji kontrola 137;
                // tady by šlo o druhé hlášení téhož nálezu.
                return null;
            }
            $requiresShorterTime = preg_match('/^[A-F]$/D', $reason) === 1;
            if ($requiresShorterTime && $hours === null) {
                return "Důvod uplatnění slevy {$reason} vyžaduje vyplněný rozsah"
                    . ' kratší pracovní/služební doby.';
            }
            if (!$requiresShorterTime && $hours !== null) {
                return "Důvod uplatnění slevy {$reason} nepřipouští rozsah kratší"
                    . ' pracovní/služební doby.';
            }

            return null;
        });
    }

    /**
     * Kontrola 156: kategorizace rizika (10274) musí být z číselníku
     * `kategorizace_rizika` (1 = kategorie 4, 6 = zdravotnický záchranář,
     * 7 = člen jednotky HZS podniku). Atribut se může opakovat, ověřuje se
     * každý výskyt.
     *
     * @return list<JmhzControlVerdict>
     */
    private function riskCategorizationFromCodebook(JmhzAttributeProjection $projection): array
    {
        return $this->againstCodebook(
            $projection,
            function (JmhzAttributeProjection $p): array {
                $catalog = $this->codebooks;
                if ($catalog === null) {
                    return [JmhzControlVerdict::unverifiable(
                        JmhzAttributeProjection::PART_FORM,
                        'Číselník kategorizace rizika není k dispozici.',
                    )];
                }

                return $this->perForm(
                    $p,
                    static function (JmhzAttributeScope $form) use ($catalog): ?string {
                        foreach ($form->all('10274') as $occurrence) {
                            try {
                                $catalog->requireValue('kategorizace_rizika', (string) $occurrence->value);
                            } catch (JmhzCodebookValueException | JmhzCodebookUnavailableException $exception) {
                                return $exception->getMessage();
                            }
                        }

                        return null;
                    },
                );
            },
        );
    }

    /**
     * Kontrola 331: typ odloženého příjmu (10548) z číselníku
     * `typ_odlozeneho_prijmu` (1 až 6).
     *
     * @return list<JmhzControlVerdict>
     */
    private function deferredIncomeTypeFromCodebook(JmhzAttributeProjection $projection): array
    {
        return $this->againstCodebook(
            $projection,
            function (JmhzAttributeProjection $p): array {
                $catalog = $this->codebooks;
                if ($catalog === null) {
                    return [JmhzControlVerdict::unverifiable(
                        JmhzAttributeProjection::PART_FORM,
                        'Číselník typů odloženého příjmu není k dispozici.',
                    )];
                }

                return $this->perForm(
                    $p,
                    static function (JmhzAttributeScope $form) use ($catalog): ?string {
                        $type = $form->value('10548');
                        if ($type === null) {
                            return null;
                        }
                        try {
                            $catalog->requireValue('typ_odlozeneho_prijmu', $type);
                        } catch (JmhzCodebookValueException | JmhzCodebookUnavailableException $exception) {
                            return $exception->getMessage();
                        }

                        return null;
                    },
                );
            },
        );
    }

    /**
     * Kontroly 336, 337 a 339: vazba odloženého příjmu na stav pracovněprávního
     * vztahu v registru ČSSZ (ukončený, trvající, existující v měsíci). Stav
     * registru v hlášení není, rozhodne cJMHZ. Kontrola se týká jen typů
     * 10548, které katalog vyjmenovává; u ostatních se neuplatní.
     *
     * @param list<string> $types
     * @return list<JmhzControlVerdict>
     */
    private function deferredIncomeRegistryCheck(
        JmhzAttributeProjection $projection,
        array $types,
        string $reason,
    ): array {
        foreach ($projection->forms() as $form) {
            if (in_array($form->value('10548'), $types, true)) {
                return [JmhzControlVerdict::notEvaluable(JmhzAttributeProjection::PART_FORM, $reason)];
            }
        }

        return [JmhzControlVerdict::notApplicable(
            JmhzAttributeProjection::PART_FORM,
            'Podání neobsahuje odložený příjem typu, kterého se kontrola týká.',
        )];
    }

    /**
     * Kontrola 338: u odloženého příjmu typu 1 má kód ELDP (10240) na druhé
     * pozici „P" (dodatečné zúčtování příjmů po skončení výdělečné činnosti),
     * nebo kód chybí. První pozice je druh činnosti o jednom nebo dvou znacích
     * („1P+", „ZAP+"), druhá je proto vždy předposlední znak.
     *
     * @return list<JmhzControlVerdict>
     */
    private function deferredIncomeEldpCodeSecondPosition(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            if ($form->value('10548') !== '1') {
                return null;
            }
            foreach ($form->all('10240') as $occurrence) {
                $code = (string) $occurrence->value;
                if (strlen($code) < 3 || $code[strlen($code) - 2] !== 'P') {
                    return "Kód ELDP {$code} odloženého příjmu typu 1 nemá na druhé pozici „P“.";
                }
            }

            return null;
        });
    }

    /**
     * Kontrola 158 — důvod uplatnění slevy (10374) musí být z číselníku
     * `duvod_uplatneni_slevy` (písmena A až G podle § 7a odst. 1).
     *
     * @return list<JmhzControlVerdict>
     */
    private function discountReasonFromCodebook(JmhzAttributeProjection $projection): array
    {
        return $this->againstCodebook(
            $projection,
            fn (JmhzAttributeProjection $p): array => $this->checkDiscountReasonFromCodebook($p),
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function checkDiscountReasonFromCodebook(
        JmhzAttributeProjection $projection,
    ): array {
        $catalog = $this->codebooks;
        if ($catalog === null) {
            return [JmhzControlVerdict::unverifiable(
                JmhzAttributeProjection::PART_FORM,
                'Číselník důvodů uplatnění slevy není k dispozici.',
            )];
        }

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($catalog): ?string {
                $reason = $form->value('10374');
                if ($reason === null) {
                    return null;
                }
                try {
                    $catalog->requireValue('duvod_uplatneni_slevy', $reason);
                } catch (JmhzCodebookValueException | JmhzCodebookUnavailableException $exception) {
                    return $exception->getMessage();
                }

                return null;
            },
        );
    }

    /**
     * Kontrola 188 — vykonává-li zaměstnanec u téhož zaměstnavatele více
     * zaměstnání v pracovním poměru, sleva náleží jen z jednoho z nich.
     *
     * @return list<JmhzControlVerdict>
     */
    private function employerDiscountOnlyOnOneEmployment(
        JmhzAttributeProjection $projection,
    ): array {
        $counts = [];
        foreach ($projection->forms() as $form) {
            $person = $form->value('10051');
            if ($person === null || !$form->has('10372')) {
                continue;
            }
            $counts[$person] ??= 0;
            if ($form->boolean('10372') === true) {
                ++$counts[$person];
            }
        }
        if ($counts === []) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_FORM)];
        }
        $verdicts = [];
        foreach ($counts as $person => $count) {
            if ($count > 1) {
                $verdicts[] = JmhzControlVerdict::failed(
                    JmhzAttributeProjection::PART_FORM,
                    null,
                    "Za IK MPSV {$person} je sleva na pojistném zaměstnavatele"
                        . " uplatněna u {$count} zaměstnání.",
                );
            }
        }

        return $verdicts === []
            ? [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_FORM)]
            : $verdicts;
    }

    /**
     * Kontrola 207 — úhrn vyměřovacích základů zaměstnanců se slevou (10031)
     * se musí rovnat součtu základů (10477) těch součástí, které slevu
     * vykazují.
     *
     * @return list<JmhzControlVerdict>
     */
    private function employerDiscountBaseMatchesForms(
        JmhzAttributeProjection $projection,
    ): array {
        $total = $projection->pvpoj()->integer('10031');
        $sum = 0;
        $claimed = 0;
        foreach ($projection->forms() as $form) {
            if ($form->boolean('10372') !== true) {
                continue;
            }
            ++$claimed;
            $sum += $form->integer('10477') ?? 0;
        }
        if ($total === null && $claimed === 0) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        if ($total === null) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Slevu vykazuje {$claimed} součástí, ale pojistná část úhrn"
                    . ' jejich vyměřovacích základů neuvádí.',
            )];
        }
        if ($total !== $sum) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Úhrn vyměřovacích základů se slevou {$total} Kč neodpovídá součtu"
                    . " za jednotlivé součásti {$sum} Kč.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    /** @return list<JmhzControlVerdict> */
    private function insurancePayable(JmhzAttributeProjection $projection): array
    {
        $pvpoj = $projection->pvpoj();
        $payable = $pvpoj->integer('10033');
        $total = $pvpoj->integer('10029');
        if ($payable === null && $total === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        if ($payable === null || $total === null) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                'Vykázáno jen jedno z pojistného celkem a pojistného k úhradě;'
                    . ' dopočítat druhé nelze.',
            )];
        }
        // Neuvedená sleva je doloženě nula — blok slevy se do pojistné části
        // dává jen tehdy, když ji zaměstnavatel uplatňuje.
        $expected = $total
            - ($pvpoj->integer('10032') ?? 0)
            - ($pvpoj->integer('10487') ?? 0)
            - ($pvpoj->integer('10545') ?? 0);
        if ($payable !== $expected) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Pojistné k úhradě {$payable} Kč neodpovídá pojistnému po slevách"
                    . " {$expected} Kč.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    /** @return list<JmhzControlVerdict> */
    private function employerBasePresence(JmhzAttributeProjection $projection): array
    {
        $pvpoj = $projection->pvpoj();
        $bases = [];
        foreach (['10023', '10025', '10483'] as $attributeId) {
            $value = $pvpoj->integer($attributeId);
            if ($value !== null) {
                $bases[$attributeId] = $value;
            }
        }
        if ($bases === []) {
            // Katalog žádá, aby atributy BYLY vyplněny. Pojistná část bez
            // jediného vyměřovacího základu tedy pravidlo porušuje; „nedopadá"
            // by z povinnosti udělalo možnost.
            if ($pvpoj->attributeIds() === []) {
                return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
            }

            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                'Pojistná část neuvádí ani jeden vyměřovací základ zaměstnavatele.',
            )];
        }
        $positive = array_filter($bases, static fn (int $value): bool => $value > 0);
        $allZero = array_filter($bases, static fn (int $value): bool => $value !== 0) === [];
        if ($positive === [] && !$allZero) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                'Vyměřovací základy zaměstnavatele musí být buď všechny nulové,'
                    . ' nebo alespoň jeden kladný.',
            )];
        }
        // Bez kladného základu ČSSZ žádá všechny tři atributy vyplněné nulou.
        // Jediný uvedený nulový základ ePortál odmítne (DIS 20162), přestože
        // chybějící základ jinde čte jako nulu.
        if ($positive === [] && count($bases) !== 3) {
            $missing = implode(', ', array_diff(['10023', '10025', '10483'], array_keys($bases)));

            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                'Bez kladného vyměřovacího základu zaměstnavatele musí být všechny'
                    . " tři základy vyplněné nulou; chybí {$missing}.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    /**
     * Kontrola 168 — pojistné za zaměstnance proti úhrnu vyměřovacích základů.
     *
     * Katalog dává dvě nezávislé tolerance a přijímá hodnotu, když projde
     * aspoň jedna: relativní odchylku do 1 % a absolutní do 100 Kč. Důvod je
     * v zaokrouhlování — pojistné se počítá a zaokrouhluje nahoru u každého
     * zaměstnance zvlášť, takže úhrn nikdy nesedí na procento z celkového
     * základu přesně.
     *
     * Text kontroly navíc žádá dolní mez 7,171 % z úhrnu základů. Ta se tady
     * NEVYNUCUJE: na doloženém minimálním případě (základ 1 000 Kč, pojistné
     * 71 Kč) by ji neprošlo ani zcela správné podání, protože 7,171 % z 1 000
     * je 71,71 Kč. Uplatnit ji by znamenalo lokálně blokovat platná podání.
     *
     * Potvrzeno protokolem ČSSZ: reálně přijaté hlášení za 07/2026 má poměr
     * 320 / 4 500 = 7,111 %, tedy pod doslovnou mezí, a přesto je „zpracováno
     * a úplné". Mez se proto nevynucuje ani do budoucna.
     *
     * @return list<JmhzControlVerdict>
     */
    private function employeeInsuranceTolerance(JmhzAttributeProjection $projection): array
    {
        $pvpoj = $projection->pvpoj();
        $employee = $pvpoj->integer('10028');
        if ($employee === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        $base = ($pvpoj->integer('10023') ?? 0)
            + ($pvpoj->integer('10025') ?? 0)
            + ($pvpoj->integer('10483') ?? 0);
        if ($base === 0) {
            return $employee === 0
                ? [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)]
                : [JmhzControlVerdict::failed(
                    JmhzAttributeProjection::PART_PVPOJ,
                    null,
                    "Pojistné za zaměstnance {$employee} Kč je vykázáno bez vyměřovacího základu.",
                )];
        }
        [$numerator, $denominator] = $this->parameters->multiplyExact(
            $base,
            'source_row_7',
            $this->periodStart($projection),
        );
        // |expected - employee| <= 100 Kč, počítáno bez dělení, ať se nekrátí
        // zbytek: |numerator - employee * denominator| <= 100 * denominator.
        $absoluteDeviation = abs($numerator - $employee * $denominator);
        if ($absoluteDeviation <= 100 * $denominator) {
            return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
        }
        // |1 - expected / employee| <= 0,01, opět bez dělení:
        // |employee * denominator - numerator| <= employee * denominator / 100.
        if ($employee !== 0
            && $absoluteDeviation * 100 <= abs($employee * $denominator)
        ) {
            return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
        }
        $expected = intdiv($numerator, $denominator);

        return [JmhzControlVerdict::failed(
            JmhzAttributeProjection::PART_PVPOJ,
            null,
            "Pojistné za zaměstnance {$employee} Kč je mimo toleranci vůči úhrnu"
                . " vyměřovacích základů {$base} Kč; orientačně {$expected} Kč.",
        )];
    }

    // --- metadatová hlavička ----------------------------------------------

    /**
     * Začátek účinnosti JMHZ se nebere z letopočtu v kódu, ale z politiky lhůt,
     * která je jediným zdrojem pravdy o tom, za která období se vůbec podává.
     * Druhá letopočtová brána by se rozešla s rulesetem hned, jak se hranice
     * pohne.
     *
     * @return list<JmhzControlVerdict>
     */
    private function periodNotBeforeStart(JmhzAttributeProjection $projection): array
    {
        $period = $this->period($projection);
        if ($period === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        [$year, $month] = $period;
        try {
            $this->deadlines->forPeriod($this->periodStart($projection));
        } catch (\InvalidArgumentException) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                "Za období {$month}/{$year} se měsíční hlášení nepodává;"
                    . ' je mimo účinnost jednotného měsíčního hlášení.',
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /** @return list<JmhzControlVerdict> */
    private function monthInRange(JmhzAttributeProjection $projection): array
    {
        $month = $projection->submission()->integer('10010');
        if ($month === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        if ($month < 1 || $month > 12) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                "Číslo měsíce {$month} je mimo rozsah 1 až 12.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /** @return list<JmhzControlVerdict> */
    private function periodAlreadyClosed(
        JmhzAttributeProjection $projection,
        JmhzControlContext $context,
    ): array {
        $period = $this->period($projection);
        if ($period === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        [$year, $month] = $period;
        $reported = sprintf('%04d-%02d', $year, $month);
        // Totéž pravidlo jako závora přípravy hlášení, aby se nerozešly.
        if (!JmhzPreparationGate::periodFinished($reported, $context->evaluatedOn)) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                "Hlášené období {$reported} ještě neskončilo; podává se až za"
                    . ' uplynulý kalendářní měsíc.',
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /** @return list<JmhzControlVerdict> */
    private function amendmentWindow(
        JmhzAttributeProjection $projection,
        JmhzControlContext $context,
    ): array {
        $type = $projection->submission()->value('10007');
        if ($type !== 'O') {
            return [JmhzControlVerdict::notApplicable(
                JmhzAttributeProjection::PART_SUBMISSION,
                'Lhůta pro opravné hlášení se na řádné podání nevztahuje.',
            )];
        }

        $lastAllowedOn = $this->deadlines->lastCorrectionOn(
            $this->periodStart($projection),
        );
        if (strcmp($context->evaluatedOn, $lastAllowedOn) > 0) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                "Desetiletá lhůta pro opravné hlášení skončila {$lastAllowedOn}.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /**
     * Kontrola 290 v katalogu 1.4.2.10: u podání po zákonné lhůtě nesmí sleva
     * na pojistném zaměstnavatele (10032) převýšit slevu z posledního hlášení
     * s akceptovanou pojistnou částí, podaného v lhůtě i po ní.
     *
     * Poslední akceptované hlášení zná jen ČSSZ, takže samotné porovnání
     * lokálně udělat nejde. Víme ale, KDY kontrola dopadá: hlášení odchází po
     * splatnosti pojistného a uplatňuje slevu. Kontrola je propustná, proto se
     * v té situaci hlásí jako varování, které účetní před zmrazením vědomě
     * potvrdí ({@see JmhzSubmissionBridgeService::LATE_DISCOUNT_CONFIRMATION_CODE}).
     *
     * @return list<JmhzControlVerdict>
     */
    private function lateSubmissionDiscount(
        JmhzAttributeProjection $projection,
        JmhzControlContext $context,
    ): array {
        $discount = $projection->pvpoj()->integer('10032');
        if ($discount === null || $discount <= 0 || $this->period($projection) === null) {
            return [JmhzControlVerdict::notApplicable(
                JmhzAttributeProjection::PART_PVPOJ,
                'Hlášení slevu na pojistném zaměstnavatele neuplatňuje.',
            )];
        }
        try {
            $dueOn = $this->deadlines->forPeriod($this->periodStart($projection))->dueOn;
        } catch (\InvalidArgumentException) {
            return [JmhzControlVerdict::notApplicable(
                JmhzAttributeProjection::PART_PVPOJ,
                'Období je mimo účinnost jednotného měsíčního hlášení.',
            )];
        }
        if (strcmp($context->evaluatedOn, $dueOn) <= 0) {
            return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
        }

        return [JmhzControlVerdict::failed(
            JmhzAttributeProjection::PART_PVPOJ,
            null,
            "Hlášení se podává po lhůtě ({$dueOn}) a uplatňuje slevu na pojistném"
                . " zaměstnavatele {$discount} Kč. ČSSZ ji porovná se slevou"
                . ' v posledním hlášení s akceptovanou pojistnou částí; vyšší'
                . ' slevu po splatnosti pojistného uplatnit nelze. Ověřte, že'
                . ' sleva poslední akceptovanou nepřevyšuje, a zmrazení potvrďte.',
        )];
    }

    /** @return list<JmhzControlVerdict> */
    private function govTalkVariableSymbol(
        JmhzAttributeProjection $projection,
        JmhzControlContext $context,
    ): array {
        $inSubmission = $projection->submission()->value('10221');
        if ($inSubmission === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        if ($context->govTalkVariableSymbol === null) {
            // Ne mezera v našich schopnostech: obálka v téhle fázi ještě
            // neexistuje, takže není co porovnávat. Kontrola se vyhodnotí až
            // v okamžiku odeslání, kdy obálka vznikne.
            return [JmhzControlVerdict::notEvaluable(
                JmhzAttributeProjection::PART_SUBMISSION,
                'Obálka GovTalk vzniká až při odeslání přes VREP; bez ní není'
                    . ' s čím variabilní symbol porovnat.',
            )];
        }
        if (!hash_equals($context->govTalkVariableSymbol, $inSubmission)) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                'Variabilní symbol v podání neodpovídá symbolu v obálce GovTalk.',
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    // --- součásti individualizované části ---------------------------------

    /** @return list<JmhzControlVerdict> */
    private function personIdentifierChecksum(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $value = $form->value('10051');
            if ($value === null) {
                return null;
            }
            if (preg_match('/^\d{10}$/D', $value) !== 1) {
                return "IK MPSV {$value} nemá deset číslic.";
            }
            if (!PayrollRegistrationIdentityService::oicChecksumValid($value)) {
                return "IK MPSV {$value} nesplňuje kontrolní číslici modulo 11.";
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function assessmentBaseNotNegative(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            foreach ($form->all('10245') as $occurrence) {
                if ((int) $occurrence->value < 0) {
                    return "Vyměřovací základ ELDP {$occurrence->value} je záporný.";
                }
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function incomeNotNegative(JmhzAttributeProjection $projection): array
    {
        return $this->nonNegativeInteger($projection, '10286', 'Zúčtovaný příjem celkem');
    }

    /** @return list<JmhzControlVerdict> */
    private function taxBaseNotNegative(JmhzAttributeProjection $projection): array
    {
        return $this->nonNegativeInteger($projection, '10535', 'Základ pro výpočet daně');
    }

    /** @return list<JmhzControlVerdict> */
    private function taxBonusFloor(JmhzAttributeProjection $projection): array
    {
        $floor = $this->parameters->integerValue(
            'source_row_15',
            $this->periodStart($projection),
        );

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($floor): ?string {
                $bonus = $form->integer('10306');
                if ($bonus === null) {
                    return null;
                }
                if ($bonus < 0) {
                    return "Měsíční daňový bonus {$bonus} Kč je záporný.";
                }
                if ($bonus > 0 && $bonus < $floor) {
                    return "Měsíční daňový bonus {$bonus} Kč je nižší než {$floor} Kč.";
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function unworkedHoursCoverVacation(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $withPay = $form->scaled('10276');
            $vacation = $form->scaled('10279');
            if ($withPay === null || $vacation === null) {
                return null;
            }
            if (self::compareScaled($withPay, $vacation) < 0) {
                return 'Neodpracované hodiny s náhradou jsou nižší než hodiny čerpané dovolené.';
            }

            return null;
        });
    }

    /**
     * Kontrola 82 — výplatní termín (10410) při specifické právní skutečnosti
     * (10408).
     *
     * Katalog 1.4.2.11: je-li uvedena jakákoli skutečnost 10408, musí mít
     * výplatní termín každá součást podání. Katalog 1.5.0.5 (od 1/2027): jen
     * při 10408 = 8 (úpadek), jinak 10410 nesmí nabývat hodnot. Aplikace
     * specifickou právní skutečnost (IN13) dnes nevykazuje, takže kontrola
     * vychází „nepoužitelná"; je to pojistka pro budoucí implementaci IN13.
     *
     * @return list<JmhzControlVerdict>
     */
    private function payoutDateForSpecificLegalFact(JmhzAttributeProjection $projection): array
    {
        $fact = $projection->summary()->value('10408');
        $required = $this->version === JmhzSpecVersion::V2027
            ? Jmhz2027DocumentContract::payoutDateRequired($fact)
            : $fact !== null;
        $forbidden = $this->version === JmhzSpecVersion::V2027 && !$required;
        $verdicts = [];
        $evaluated = $fact !== null;
        foreach ($projection->forms() as $form) {
            $has = $form->has('10410');
            $evaluated = $evaluated || $has;
            if ($required && !$has) {
                $verdicts[] = JmhzControlVerdict::failed(
                    JmhzAttributeProjection::PART_FORM,
                    $form->ordinal,
                    'Výplatní termín musí být uveden.',
                );
            } elseif ($forbidden && $has) {
                $verdicts[] = JmhzControlVerdict::failed(
                    JmhzAttributeProjection::PART_FORM,
                    $form->ordinal,
                    'Výplatní termín se uvádí jen při specifické právní skutečnosti'
                        . ' „účinnost rozhodnutí o úpadku" (10408 = 8).',
                );
            }
        }
        if (!$evaluated) {
            return [JmhzControlVerdict::notApplicable(
                JmhzAttributeProjection::PART_FORM,
                'Podání neuvádí specifickou právní skutečnost ani výplatní termín.',
            )];
        }

        return $verdicts === []
            ? [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_FORM)]
            : $verdicts;
    }

    /** @return list<JmhzControlVerdict> */
    private function obstacleWithinAgreedFund(
        JmhzAttributeProjection $projection,
        string $attributeId,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($attributeId): ?string {
                $obstacle = $form->scaled($attributeId);
                $fund = $form->scaled('10260');
                if ($obstacle === null || $fund === null) {
                    return null;
                }
                if (self::compareScaled($obstacle, $fund) > 0) {
                    return "Překážky v práci ({$attributeId}) překračují sjednaný"
                        . ' fond pracovní doby.';
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function unworkedHoursBreakdownEmpty(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $total = $form->scaled('10275');
            if ($total === null || $total[0] !== 0) {
                return null;
            }
            foreach (['10276', '10277', '10278', '10279', '10280', '10471', '10472'] as $id) {
                $value = $form->scaled($id);
                if ($value !== null && $value[0] !== 0) {
                    return "Celkový počet neodpracovaných hodin je nula, ale atribut"
                        . " {$id} je vyplněný.";
                }
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function nonNegativeScaled(
        JmhzAttributeProjection $projection,
        string $attributeId,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($attributeId): ?string {
                $value = $form->scaled($attributeId);
                if ($value === null || $value[0] >= 0) {
                    return null;
                }

                return "Atribut {$attributeId} je záporný.";
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function nonNegativeInteger(
        JmhzAttributeProjection $projection,
        string $attributeId,
        string $label,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($attributeId, $label): ?string {
                $value = $form->integer($attributeId);
                if ($value === null || $value >= 0) {
                    return null;
                }

                return "{$label} ({$attributeId}) je záporný: {$value}.";
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function eldpValidityOrdering(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            foreach ($form->groupedBy(['10241', '10242'], self::ELDP_SECTION_DEPTH) as $section) {
                $from = $section['10241'] ?? null;
                $to = $section['10242'] ?? null;
                if ($from === null || $to === null) {
                    continue;
                }
                if (strcmp($from, $to) > 0) {
                    return "Platnost kódu ELDP od {$from} je po platnosti do {$to}.";
                }
            }

            return null;
        });
    }

    /**
     * Kontrola 134 — počet dnů pojištění v ELDP sekci proti intervalu trvání.
     *
     * Katalog píše `10356 <= 10355 - 10354`. „Pojištění do" je podle Pokynů
     * k vyplnění MH 1.4.14 poslední den trvání (u celého měsíce jeho poslední
     * den), takže výraz je zkratka pro počet dnů intervalu včetně obou
     * krajních dnů: celý červenec má 31 dnů pojištění. Vzorová hlášení
     * v Příloze A Pokynů to tak počítají a referenční hlášení za 07/2026
     * prošlo protokolem ČSSZ; nejde o odchylku.
     *
     * @return list<JmhzControlVerdict>
     */
    private function insuranceDaysWithinInterval(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $from = $form->value('10354');
            $to = $form->value('10355');
            if ($from === null || $to === null) {
                return null;
            }
            $span = self::intervalDays($from, $to);
            if ($span === null) {
                return null;
            }
            foreach ($form->groupedBy(['10356'], self::ELDP_SECTION_DEPTH) as $section) {
                $days = $section['10356'] ?? null;
                if ($days === null) {
                    continue;
                }
                if ((int) $days > $span) {
                    return "Počet dnů pojištění {$days} překračuje délku intervalu"
                        . " {$from} až {$to} ({$span} dnů).";
                }
            }

            return null;
        });
    }

    /**
     * Kontrola 368 (katalog 1.4.2.11) — počet dnů pojištění v ELDP sekci
     * (10356) proti intervalu platnosti jejího kódu (10241 až 10242).
     *
     * Interval se počítá včetně obou krajních dnů. „Platnost do" je podle
     * Pokynů k vyplnění MH 1.4.14 den, do kterého kód platí, a vzorová hlášení
     * v Příloze A Pokynů uvádějí 10241 1. 2. až 10242 28. 2. s 10356 = 28
     * (a 15. 2. až 28. 2. s 10356 = 14). Výraz katalogu „10242 - 10241" je
     * zkratka pro počet dnů intervalu, kontrola vznikla jako analogie
     * kontroly 134; nejde o odchylku. Sekci bez úplné platnosti hlídá
     * kontrola 369.
     *
     * @return list<JmhzControlVerdict>
     */
    private function eldpDaysWithinCodeValidity(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            foreach ($form->groupedBy(['10241', '10242', '10356'], self::ELDP_SECTION_DEPTH) as $section) {
                $days = $section['10356'] ?? null;
                $from = $section['10241'] ?? null;
                $to = $section['10242'] ?? null;
                if ($days === null || $from === null || $to === null) {
                    continue;
                }
                $span = self::intervalDays($from, $to);
                if ($span === null) {
                    continue;
                }
                if ((int) $days > $span) {
                    return "Počet dnů pojištění {$days} překračuje platnost kódu ELDP"
                        . " {$from} až {$to} ({$span} dnů).";
                }
            }

            return null;
        });
    }

    /**
     * Kontrola 369 (katalog 1.4.2.11) — ELDP sekce s kódem (10240) musí mít
     * vyplněnou platnost od (10241) i do (10242).
     *
     * @return list<JmhzControlVerdict>
     */
    private function eldpCodeValidityRequired(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            foreach ($form->groupedBy(['10240', '10241', '10242'], self::ELDP_SECTION_DEPTH) as $section) {
                $code = $section['10240'] ?? null;
                if ($code === null) {
                    continue;
                }
                $missing = array_values(array_filter(
                    ['10241', '10242'],
                    static fn (string $id): bool => ($section[$id] ?? '') === '',
                ));
                if ($missing !== []) {
                    return "Kód ELDP {$code} nemá vyplněnou platnost "
                        . implode(' ani ', $missing) . '.';
                }
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function insuranceIntervalWithinPeriod(JmhzAttributeProjection $projection): array
    {
        $period = $this->period($projection);
        if ($period === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_FORM)];
        }
        $prefix = sprintf('%04d-%02d', $period[0], $period[1]);

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($prefix): ?string {
                foreach (['10354', '10355'] as $attributeId) {
                    $value = $form->value($attributeId);
                    if ($value !== null && !str_starts_with($value, $prefix . '-')) {
                        return "Datum {$attributeId} = {$value} leží mimo hlášený"
                            . " měsíc {$prefix}.";
                    }
                }

                return null;
            },
        );
    }

    /**
     * Číselníková kontrola. Nedostupný nebo nepokrytý číselník není vada dat,
     * ale mezera na naší straně: neznamená, že je hodnota špatně, jen že ji
     * nemáme proti čemu ověřit. Vydávat to za nález by uživatele poslalo
     * opravovat správně vyplněné podání.
     *
     * @param callable(JmhzAttributeProjection):list<JmhzControlVerdict> $check
     * @return list<JmhzControlVerdict>
     */
    private function againstCodebook(
        JmhzAttributeProjection $projection,
        callable $check,
    ): array {
        try {
            return $check($projection);
        } catch (JmhzCodebookUnavailableException $exception) {
            return [JmhzControlVerdict::unverifiable(
                JmhzAttributeProjection::PART_FORM,
                $exception->getMessage(),
            )];
        }
    }

    /** @return list<JmhzControlVerdict> */
    private function workplaceMunicipality(JmhzAttributeProjection $projection): array
    {
        return $this->againstCodebook(
            $projection,
            fn (JmhzAttributeProjection $p): array => $this->checkWorkplaceMunicipality($p),
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function workplaceCountry(JmhzAttributeProjection $projection): array
    {
        return $this->againstCodebook(
            $projection,
            fn (JmhzAttributeProjection $p): array => $this->checkWorkplaceCountry($p),
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function activePolicyInstrument(JmhzAttributeProjection $projection): array
    {
        return $this->againstCodebook(
            $projection,
            fn (JmhzAttributeProjection $p): array => $this->checkActivePolicyInstrument($p),
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function eldpCodeFromCodebook(JmhzAttributeProjection $projection): array
    {
        return $this->againstCodebook(
            $projection,
            fn (JmhzAttributeProjection $p): array => $this->checkEldpCodeFromCodebook($p),
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function checkWorkplaceMunicipality(JmhzAttributeProjection $projection): array
    {
        $catalog = $this->externalCodebooks;
        if ($catalog === null) {
            return [JmhzControlVerdict::unverifiable(
                JmhzAttributeProjection::PART_FORM,
                'Číselník obcí CISOB je externí reference; bez připnutého overlay'
                    . ' jej ověřit nelze.',
            )];
        }
        $validOn = $this->periodStart($projection);
        // Od verze 2027 (ZP 070) je v číselníku obcí hodnota 111111 „Mimo ČR";
        // CISOB ji nezná, adresu v zahraničí hlídá kontrola 385.
        $abroadCode = $this->version === JmhzSpecVersion::V2027 ? self::MUNICIPALITY_ABROAD_2027 : null;

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($catalog, $validOn, $abroadCode): ?string {
                $code = $form->value('10230');
                if ($code === null || $code === $abroadCode) {
                    return null;
                }
                // Porovnává se KÓD, ne název. Katalog žádá, aby hodnota byla
                // z číselníku CISOB, ne aby se název shodoval na bajt — a ČSSZ
                // ve vlastním příkladu píše u kódu 554782 „Praha", zatímco
                // číselník má „Hlavní město Praha". Trvat na doslovné shodě by
                // odmítalo správně vyplněná podání.
                $found = $catalog->searchMunicipalities($code, $validOn, 5);
                foreach ($found as $entry) {
                    if ($entry['code'] === $code) {
                        return null;
                    }
                }

                return "Kód obce {$code} není v připnutém číselníku CISOB platný.";
            },
        );
    }

    /**
     * Kontrola 302: stát zahraničního uživatele dočasného přidělení (10492)
     * z číselníku států; tentýž číselník jako u státu pracoviště (153).
     *
     * @return list<JmhzControlVerdict>
     */
    private function temporaryAssignmentUserCountry(JmhzAttributeProjection $projection): array
    {
        return $this->againstCodebook(
            $projection,
            fn (JmhzAttributeProjection $p): array => $this->checkWorkplaceCountry($p, '10492'),
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function checkWorkplaceCountry(
        JmhzAttributeProjection $projection,
        string $attributeId = '10231',
    ): array {
        $catalog = $this->externalCodebooks;
        if ($catalog === null) {
            return [JmhzControlVerdict::unverifiable(
                JmhzAttributeProjection::PART_FORM,
                'Číselník států CZEMALFA je externí reference; bez připnutého'
                    . ' overlay jej ověřit nelze.',
            )];
        }
        $validOn = $this->periodStart($projection);

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($catalog, $validOn, $attributeId): ?string {
                $code = $form->value($attributeId);
                if ($code === null) {
                    return null;
                }
                try {
                    $catalog->requireCountry($code, $validOn);
                } catch (JmhzCodebookValueException $exception) {
                    return $exception->getMessage();
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function checkActivePolicyInstrument(JmhzAttributeProjection $projection): array
    {
        $catalog = $this->codebooks;
        if ($catalog === null) {
            return [JmhzControlVerdict::unverifiable(
                JmhzAttributeProjection::PART_FORM,
                'Číselník nástrojů APZ není k dispozici.',
            )];
        }

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($catalog): ?string {
                $code = $form->value('10233');
                if ($code === null) {
                    return null;
                }
                try {
                    $catalog->requireValue('nastroj_opatreni', $code);
                } catch (JmhzCodebookValueException $exception) {
                    return $exception->getMessage();
                }

                return null;
            },
        );
    }

    /**
     * Evidované dočasné přidělení musí být identifikované právě jedním z tří
     * způsobů. Brána stojí na HODNOTĚ 10251, ne na nepřítomnosti identifikace —
     * ta nepřítomnost je totiž přesně to porušení, které má kontrola chytat.
     *
     * @return list<JmhzControlVerdict>
     */
    private function temporaryAssignmentIdentified(JmhzAttributeProjection $projection): array
    {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                if ($form->boolean('10251') !== true) {
                    return null;
                }
                $ways = 0;
                $ways += $form->value('10252') !== null ? 1 : 0;
                $ways += $form->value('10457') !== null ? 1 : 0;
                $ways += ($form->value('10492') !== null
                    && $form->value('10493') !== null
                    && $form->value('10494') !== null) ? 1 : 0;
                if ($ways === 1) {
                    return null;
                }

                return $ways === 0
                    ? 'Evidované dočasné přidělení nemá uvedenou identifikaci uživatele.'
                    : 'Dočasné přidělení má uvedeno více způsobů identifikace najednou.';
            },
        );
    }

    /**
     * Kontrola 81 — rodné číslo uživatele, ke kterému je zaměstnanec dočasně
     * přidělen (10457), musí splnit modulo pro rodné číslo. Hodnota se do
     * nálezu nevypisuje: jde o osobní údaj třetí osoby.
     *
     * @return list<JmhzControlVerdict>
     */
    private function temporaryAssignmentUserBirthNumber(JmhzAttributeProjection $projection): array
    {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                foreach ($form->all('10457') as $occurrence) {
                    try {
                        CzechBirthNumber::normalize($occurrence->value);
                    } catch (\InvalidArgumentException) {
                        return 'Rodné číslo uživatele dočasného přidělení (10457) nesplňuje'
                            . ' modulo pro rodné číslo.';
                    }
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function activePolicyInstrumentRequired(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            if ($form->boolean('10232') !== true) {
                return null;
            }
            if ($form->value('10233') === null) {
                return 'Uplatněný mzdový příspěvek APZ vyžaduje vyplněný nástroj opatření.';
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function employmentIdentifierUnique(JmhzAttributeProjection $projection): array
    {
        $seen = [];
        $duplicates = [];
        foreach ($projection->forms() as $form) {
            $identifier = $form->value('10228');
            // Formuláře odloženého příjmu se do jedinečnosti nezapočítávají —
            // k jednomu aktivnímu vztahu smí být v podání dvě řádné součásti.
            if ($identifier === null || in_array('odlozenyPrijem', $form->bodies(), true)) {
                continue;
            }
            if (isset($seen[$identifier])) {
                $duplicates[$identifier] = $form->ordinal;
            }
            $seen[$identifier] = true;
        }
        if ($seen === []) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_FORM)];
        }
        if ($duplicates === []) {
            return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_FORM)];
        }
        $verdicts = [];
        foreach ($duplicates as $identifier => $ordinal) {
            $verdicts[] = JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_FORM,
                $ordinal,
                "ID PPV {$identifier} je v dílčím podání uvedeno více než jednou.",
            );
        }

        return $verdicts;
    }

    /**
     * Kontrola 253 měří jedinečnost v dílčím podání, kontrola 251 v celém
     * měsíčním hlášení. Rozdíl je vidět až u děleného podání — nad více balíky
     * jedno XML na odpověď nestačí a rozhodne až ČSSZ.
     *
     * @return list<JmhzControlVerdict>
     */
    private function employmentIdentifierUniqueAcrossReport(
        JmhzAttributeProjection $projection,
    ): array {
        $packages = $projection->submission()->integer('10003');
        if ($packages !== null && $packages > 1) {
            return [JmhzControlVerdict::notEvaluable(
                JmhzAttributeProjection::PART_FORM,
                'Hlášení je dělené do více balíků; jedinečnost ID PPV napříč nimi'
                    . ' vidí až ČSSZ.',
            )];
        }

        return $this->employmentIdentifierUnique($projection);
    }

    /** @return list<JmhzControlVerdict> */
    private function primaryEmploymentAtLeastOne(JmhzAttributeProjection $projection): array
    {
        return $this->primaryEmploymentCounts(
            $projection,
            static fn (int $count): bool => $count < 1,
            'Za IK MPSV %s není v podání žádné primární PPV.',
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function primaryEmploymentAtMostOne(JmhzAttributeProjection $projection): array
    {
        return $this->primaryEmploymentCounts(
            $projection,
            static fn (int $count): bool => $count > 1,
            'Za IK MPSV %s je v podání více než jedno primární PPV.',
        );
    }

    /**
     * @param callable(int):bool $violates
     * @return list<JmhzControlVerdict>
     */
    private function primaryEmploymentCounts(
        JmhzAttributeProjection $projection,
        callable $violates,
        string $template,
    ): array {
        $counts = [];
        foreach ($projection->forms() as $form) {
            $person = $form->value('10051');
            if ($person === null) {
                continue;
            }
            $counts[$person] ??= 0;
            if ($form->boolean('10495') === true) {
                ++$counts[$person];
            }
        }
        if ($counts === []) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_FORM)];
        }
        $verdicts = [];
        foreach ($counts as $person => $count) {
            if ($violates($count)) {
                $verdicts[] = JmhzControlVerdict::failed(
                    JmhzAttributeProjection::PART_FORM,
                    null,
                    sprintf($template, $person),
                );
            }
        }

        return $verdicts === []
            ? [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_FORM)]
            : $verdicts;
    }

    // --- metadata balíku a struktura --------------------------------------

    /** @return list<JmhzControlVerdict> */
    private function schemaValidated(JmhzControlContext $context): array
    {
        if (!$context->schemaValidated) {
            return [JmhzControlVerdict::unverifiable(
                JmhzAttributeProjection::PART_SUBMISSION,
                'Volající neprovedl validaci proti připnutému XSD, takže ji'
                    . ' nelze vykázat jako splněnou.',
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /** @return list<JmhzControlVerdict> */
    private function packageOrdinalWithinCount(JmhzAttributeProjection $projection): array
    {
        $submission = $projection->submission();
        $ordinal = $submission->integer('10002');
        $count = $submission->integer('10003');
        if ($ordinal === null || $count === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        if ($ordinal > $count) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                "Pořadí balíku {$ordinal} je vyšší než počet balíků {$count}.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /** @return list<JmhzControlVerdict> */
    private function packageFormCountWithinTotal(JmhzAttributeProjection $projection): array
    {
        $submission = $projection->submission();
        $inPackage = $submission->integer('10015');
        $total = $submission->integer('10488');
        if ($inPackage === null || $total === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        if ($inPackage > $total) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                "Počet formulářů v balíku {$inPackage} je vyšší než počet celkem {$total}.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /**
     * První dílčí podání pojme navíc pojistnou a souhrnnou část, další už jen
     * součásti individualizované části.
     *
     * @return list<JmhzControlVerdict>
     */
    private function packageFormLimit(JmhzAttributeProjection $projection): array
    {
        $submission = $projection->submission();
        $inPackage = $submission->integer('10015');
        $ordinal = $submission->integer('10002');
        if ($inPackage === null || $ordinal === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        $limit = $ordinal === 1 ? 1502 : 1500;
        if ($inPackage > $limit) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                "Balík {$ordinal} obsahuje {$inPackage} formulářů, povoleno je {$limit}.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /** @return list<JmhzControlVerdict> */
    private function packageMetadataPresent(JmhzAttributeProjection $projection): array
    {
        $type = $projection->submission()->value('10007');
        if ($type !== 'R' && $type !== 'O') {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        $missing = [];
        foreach (['10002', '10003', '10015', '10488'] as $attributeId) {
            if ($projection->submission()->value($attributeId) === null) {
                $missing[] = $attributeId;
            }
        }
        if ($missing !== []) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                'Podání typu ' . $type . ' musí uvádět metaatributy balíku; chybí '
                    . implode(', ', $missing) . '.',
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /**
     * První dílčí podání řádného hlášení musí nést souhrnnou i pojistnou část
     * a alespoň jednu součást. Serializér zatím staví jediný balík, takže se
     * kontrola vyhodnocuje jen pro něj.
     *
     * @return list<JmhzControlVerdict>
     */
    private function regularStructureComplete(JmhzAttributeProjection $projection): array
    {
        $submission = $projection->submission();
        if ($submission->value('10007') !== 'R') {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        if (($submission->integer('10002') ?? 1) !== 1) {
            return [JmhzControlVerdict::notApplicable(
                JmhzAttributeProjection::PART_SUBMISSION,
                'Povinné vrstvy se vyžadují jen v prvním dílčím podání.',
            )];
        }
        $missing = [];
        if ($projection->summary()->attributeIds() === []) {
            $missing[] = 'souhrnná část';
        }
        if ($projection->pvpoj()->attributeIds() === []) {
            $missing[] = 'pojistná část';
        }
        if ($projection->forms() === []) {
            $missing[] = 'individualizovaná součást';
        }
        if ($missing !== []) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                'Prvnímu dílčímu podání řádného hlášení chybí: '
                    . implode(', ', $missing) . '.',
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /**
     * Deklarovaný počet formulářů v balíku musí sedět na skutečnost. V prvním
     * balíku se do počtu započítává i souhrnná a pojistná část.
     *
     * @return list<JmhzControlVerdict>
     */
    private function declaredFormCountMatchesReality(JmhzAttributeProjection $projection): array
    {
        $submission = $projection->submission();
        $declared = $submission->integer('10015');
        $type = $submission->value('10007');
        if ($declared === null || ($type !== 'R' && $type !== 'O')) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        $ordinal = $submission->integer('10002') ?? 1;
        $layers = 0;
        if ($ordinal === 1) {
            $layers += $projection->summary()->attributeIds() === [] ? 0 : 1;
            $layers += $projection->pvpoj()->attributeIds() === [] ? 0 : 1;
        }
        $expected = count($projection->forms()) + $layers;
        if ($declared !== $expected) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                "Uvedený počet formulářů v balíku {$declared} neodpovídá skutečnému"
                    . " počtu {$expected}.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /**
     * Celkový počet formulářů se skládá ze všech dílčích podání. Ověřit ho lze
     * jen tehdy, když je podání jediné — jinak o něm rozhoduje až ČSSZ, která
     * vidí všechny došlé balíky.
     *
     * @return list<JmhzControlVerdict>
     */
    private function totalFormCountMatchesReality(JmhzAttributeProjection $projection): array
    {
        $submission = $projection->submission();
        $total = $submission->integer('10488');
        $packages = $submission->integer('10003');
        $type = $submission->value('10007');
        if ($total === null || ($type !== 'R' && $type !== 'O')) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        if ($packages !== 1) {
            return [JmhzControlVerdict::notEvaluable(
                JmhzAttributeProjection::PART_SUBMISSION,
                'Celkový počet formulářů se skládá z více dílčích podání, která'
                    . ' vidí až ČSSZ.',
            )];
        }
        $layers = ($projection->summary()->attributeIds() === [] ? 0 : 1)
            + ($projection->pvpoj()->attributeIds() === [] ? 0 : 1);
        $expected = count($projection->forms()) + $layers;
        if ($total !== $expected) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                "Celkový počet formulářů {$total} neodpovídá skutečnému počtu {$expected}.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /** @return list<JmhzControlVerdict> */
    private function componentCancellationWindow(
        JmhzAttributeProjection $projection,
        JmhzControlContext $context,
    ): array {
        $hasCancellation = false;
        foreach ($projection->forms() as $form) {
            if ($form->value('10016') === 'S') {
                $hasCancellation = true;
                break;
            }
        }
        if (!$hasCancellation) {
            return [JmhzControlVerdict::notApplicable(
                JmhzAttributeProjection::PART_FORM,
                'Opravné podání neobsahuje stornující formulář.',
            )];
        }
        $periodStart = $this->periodStart($projection);
        if (!$this->deadlines->cancellationAllowed($periodStart)) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_FORM,
                null,
                'ČSSZ nepovoluje storno formuláře za leden až březen 2026.',
            )];
        }
        $window = $this->deadlines->forPeriod($periodStart);
        if (strcmp($context->evaluatedOn, $window->earliestSubmissionOn) < 0
            || strcmp($context->evaluatedOn, $window->dueOn) > 0
        ) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_FORM,
                null,
                "Storno formuláře lze podat jen od {$window->earliestSubmissionOn}"
                    . " do {$window->dueOn}.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_FORM)];
    }

    /**
     * Kontrola 190: storno celého řádného podání jen od 1. dne měsíce po
     * rozhodném období do konce lhůty pro řádné podání (20. den, posunutý
     * na pracovní den). Den přijetí (10006) zná až ČSSZ, lokálně se bere
     * den vyhodnocení.
     *
     * @return list<JmhzControlVerdict>
     */
    private function cancellationWindow(JmhzAttributeProjection $projection, JmhzControlContext $context): array
    {
        if ($projection->submission()->value('10007') !== 'S') {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        $periodStart = $this->periodStart($projection);
        if (!$this->deadlines->cancellationAllowed($periodStart)) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                'ČSSZ nepovoluje storno podání za leden až březen 2026.',
            )];
        }
        $window = $this->deadlines->forPeriod($periodStart);
        if (strcmp($context->evaluatedOn, $window->earliestSubmissionOn) < 0
            || strcmp($context->evaluatedOn, $window->dueOn) > 0
        ) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                "Storno celého podání lze podat jen od {$window->earliestSubmissionOn} do {$window->dueOn}.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /**
     * Kontrola 308: podání typu storno nese jen hlavičku, žádnou pojistnou,
     * souhrnnou ani individualizovanou část.
     *
     * @return list<JmhzControlVerdict>
     */
    private function cancellationWithoutParts(JmhzAttributeProjection $projection): array
    {
        if ($projection->submission()->value('10007') !== 'S') {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        $parts = array_keys(array_filter([
            'pvpoj' => $projection->pvpoj()->attributeIds() !== [],
            'souhrn' => $projection->summary()->attributeIds() !== [],
            'individualizovaná' => $projection->forms() !== [],
        ]));
        if ($parts !== []) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                'Podání typu storno nesmí obsahovat části: ' . implode(', ', $parts) . '.',
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /** @return list<JmhzControlVerdict> */
    private function amendmentStructureNonEmpty(JmhzAttributeProjection $projection): array
    {
        if ($projection->submission()->value('10007') !== 'O') {
            return [JmhzControlVerdict::notApplicable(
                JmhzAttributeProjection::PART_SUBMISSION,
            )];
        }
        if ($projection->summary()->attributeIds() === []
            && $projection->pvpoj()->attributeIds() === []
            && $projection->forms() === []
        ) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                'Opravné podání musí obsahovat souhrn, PVPOJ nebo alespoň jeden formulář.',
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /** @return list<JmhzControlVerdict> */
    private function cancelledFormsHaveHeaderOnly(JmhzAttributeProjection $projection): array
    {
        $evaluated = 0;
        $verdicts = [];
        foreach ($projection->forms() as $form) {
            if ($form->value('10016') !== 'S') {
                continue;
            }
            ++$evaluated;
            if ($form->bodies() !== []) {
                $verdicts[] = JmhzControlVerdict::failed(
                    JmhzAttributeProjection::PART_FORM,
                    $form->ordinal,
                    'Stornující formulář smí obsahovat pouze hlavičku.',
                );
            }
        }
        if ($evaluated === 0) {
            return [JmhzControlVerdict::notApplicable(
                JmhzAttributeProjection::PART_FORM,
                'Opravné podání neobsahuje stornující formulář.',
            )];
        }

        return $verdicts === []
            ? [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_FORM)]
            : $verdicts;
    }

    /** @return list<JmhzControlVerdict> */
    private function regularSubmissionHasOnlyRegularForms(
        JmhzAttributeProjection $projection,
    ): array {
        if ($projection->submission()->value('10007') !== 'R') {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }

        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $type = $form->value('10016');
            if ($type === null || $type === 'R') {
                return null;
            }

            return "Řádné hlášení nesmí obsahovat formulář typu {$type}.";
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function formHasExactlyOneBody(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            // Typ formuláře se čte nejen kvůli podmínce katalogu („pokud 10016
            // = R nebo O"), ale i proto, že typy formuláře nejsou atributy:
            // bez přečteného údaje by perForm() součást přeskočil a kontrola
            // by nikdy nic nezamítla. Stornující součást nese jen hlavičku.
            if ($form->value('10016') === 'S') {
                return null;
            }
            $bodies = $form->bodies();
            if (count($bodies) === 1) {
                return null;
            }
            if ($bodies === []) {
                return 'Součást individualizované části neobsahuje žádný typ formuláře.';
            }

            return 'Součást individualizované části obsahuje více typů formuláře: '
                . implode(', ', $bodies) . '.';
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function formGuidUniqueWithinSubmission(JmhzAttributeProjection $projection): array
    {
        $seen = [];
        $duplicates = [];
        foreach ($projection->forms() as $form) {
            $guid = $form->value('10012');
            if ($guid === null) {
                continue;
            }
            $key = strtoupper($guid);
            if (isset($seen[$key])) {
                $duplicates[$key] = $form->ordinal;
            }
            $seen[$key] = true;
        }
        if ($seen === []) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_FORM)];
        }
        $verdicts = [];
        foreach ($duplicates as $guid => $ordinal) {
            $verdicts[] = JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_FORM,
                $ordinal,
                "GUID formuláře {$guid} je v podání použit více než jednou.",
            );
        }

        return $verdicts === []
            ? [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_FORM)]
            : $verdicts;
    }

    /** @return list<JmhzControlVerdict> */
    private function primaryFlagRequired(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            if ($form->value('10495') !== null) {
                return null;
            }
            // Nepovinný je jen u scénáře pro druh činnosti 10 a u stornujícího
            // formuláře; jinde je příznak primárního vztahu povinný.
            if ($form->value('10016') === 'S' || in_array('ozpTpp', $form->bodies(), true)) {
                return null;
            }

            return 'Součást neuvádí příznak primárního pracovněprávního vztahu.';
        });
    }

    // --- data a lhůty -----------------------------------------------------

    /** @return list<JmhzControlVerdict> */
    private function filledAtNotInFuture(
        JmhzAttributeProjection $projection,
        JmhzControlContext $context,
    ): array {
        $filledAt = $this->filledOn($projection);
        if ($filledAt === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        if (strcmp($filledAt, $context->evaluatedOn) > 0) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUBMISSION,
                null,
                "Datum vyplnění podání {$filledAt} je v budoucnosti.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /** @return list<JmhzControlVerdict> */
    private function insuranceIntervalOrderedAndFilled(JmhzAttributeProjection $projection): array
    {
        $filledOn = $this->filledOn($projection);

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($filledOn): ?string {
                $from = $form->value('10354');
                $to = $form->value('10355');
                if ($from === null || $to === null) {
                    return null;
                }
                if (strcmp($from, $to) > 0) {
                    return "Pojištění od {$from} je po datu do {$to}.";
                }
                if ($filledOn !== null && strcmp($to, $filledOn) > 0) {
                    return "Pojištění do {$to} je po datu vyplnění podání {$filledOn}.";
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function dateNotAfterFilling(
        JmhzAttributeProjection $projection,
        string $attributeId,
    ): array {
        $filledOn = $this->filledOn($projection);
        if ($filledOn === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_FORM)];
        }

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($attributeId, $filledOn): ?string {
                $value = $form->value($attributeId);
                if ($value === null || strcmp($value, $filledOn) <= 0) {
                    return null;
                }

                return "Datum {$attributeId} = {$value} je po datu vyplnění podání {$filledOn}.";
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function summaryDateBeforeFilling(JmhzAttributeProjection $projection): array
    {
        $value = $projection->summary()->value('10409');
        $filledOn = $this->filledOn($projection);
        if ($value === null || $filledOn === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUMMARY)];
        }
        if (strcmp($value, $filledOn) >= 0) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUMMARY,
                null,
                "Datum specifické právní skutečnosti {$value} není před datem"
                    . " vyplnění podání {$filledOn}.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUMMARY)];
    }

    /** @return list<JmhzControlVerdict> */
    private function insuranceDaysWithinMonth(JmhzAttributeProjection $projection): array
    {
        $days = $this->daysInReportedMonth($projection);
        if ($days === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_FORM)];
        }

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($days): ?string {
                foreach ($form->all('10356') as $occurrence) {
                    if ((int) $occurrence->value > $days) {
                        return "Počet dnů pojištění {$occurrence->value} překračuje"
                            . " počet dnů v měsíci ({$days}).";
                    }
                }

                return null;
            },
        );
    }

    /**
     * Sada denních atributů ELDP nesmí přesáhnout počet dnů v hlášeném měsíci.
     * Kontroluje se jen to, co je v podání — nepřítomný atribut není nula.
     *
     * @return list<JmhzControlVerdict>
     */
    private function dayCountsWithinMonth(JmhzAttributeProjection $projection): array
    {
        $days = $this->daysInReportedMonth($projection);
        if ($days === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_FORM)];
        }
        $attributeIds = [
            '10357', '10358', '10359', '10360', '10362', '10536', '10366',
            '10473', '10474', '10475', '10375', '10462', '10463', '10464',
            '10465', '10466', '10468', '10469',
        ];

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($attributeIds, $days): ?string {
                foreach ($attributeIds as $attributeId) {
                    foreach ($form->all($attributeId) as $occurrence) {
                        if ((int) $occurrence->value > $days) {
                            return "Atribut {$attributeId} = {$occurrence->value}"
                                . " překračuje počet dnů v měsíci ({$days}).";
                        }
                    }
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function eldpValidityWithinPeriod(JmhzAttributeProjection $projection): array
    {
        $period = $this->period($projection);
        if ($period === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_FORM)];
        }
        $prefix = sprintf('%04d-%02d-', $period[0], $period[1]);

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($prefix): ?string {
                foreach (['10241', '10242'] as $attributeId) {
                    foreach ($form->all($attributeId) as $occurrence) {
                        if (!str_starts_with($occurrence->value, $prefix)) {
                            return "Platnost kódu ELDP ({$attributeId}) ="
                                . " {$occurrence->value} leží mimo hlášený měsíc.";
                        }
                    }
                }

                return null;
            },
        );
    }

    // --- hodiny a příjmy --------------------------------------------------

    /** @return list<JmhzControlVerdict> */
    private function workedHoursCoverOvertime(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $worked = $form->scaled('10268');
            $overtime = $form->scaled('10269');
            if ($worked === null || $overtime === null) {
                return null;
            }
            if (self::compareScaled($worked, $overtime) < 0) {
                return 'Počet odpracovaných hodin je nižší než počet přesčasových hodin.';
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function riskyHoursWithinWorkedHours(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $risky = $form->scaled('10273');
            $worked = $form->scaled('10268');
            if ($risky === null || $worked === null) {
                return null;
            }
            // Katalog kontrol 1.4.2.10, kontrola 57: desetinné 10268 se pro
            // účely kontroly zaokrouhluje nahoru (10273 je v celých hodinách).
            if (self::compareScaled($risky, JmhzWholeHours::ceilScaled($worked)) > 0) {
                return 'Hodiny v rizikové práci překračují počet odpracovaných hodin.';
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function surchargeTotalCoversNamedSurcharges(
        JmhzAttributeProjection $projection,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                $total = $form->integer('10332');
                $named = 0;
                foreach (['10334', '10335', '10336'] as $attributeId) {
                    $named += $form->integer($attributeId) ?? 0;
                }
                if ($total === null) {
                    return $named === 0
                        ? null
                        : 'Jsou vykázané jednotlivé příplatky, ale chybí jejich úhrn 10332.';
                }

                return $total >= $named
                    ? null
                    : "Příplatky celkem {$total} Kč jsou nižší než součet"
                        . " příplatků za noc, víkend a svátek {$named} Kč.";
            },
        );
    }

    /**
     * Kontrola 36: má-li měsíc přesčasové hodiny, musí být vykázaná i výše
     * příplatku za práci přesčas.
     *
     * Rozhoduje PŘÍTOMNOST atributu 10333, ne jeho velikost. Katalog to říká
     * výslovně: „pokud nebyly v daném měsíci příplatky proplaceny, je nutné
     * uvést 0". Odpracovaný přesčas bez jakéhokoli údaje o příplatku je pro
     * MPSV a ČSÚ díra ve statistice, ne nula.
     *
     * @return list<JmhzControlVerdict>
     */
    private function overtimeHoursRequireSurchargeAmount(
        JmhzAttributeProjection $projection,
    ): array {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            if (in_array(self::PRISONER_FORM, $form->bodies(), true)) {
                return null;
            }
            $overtime = $form->scaled('10269');
            if ($overtime === null || self::compareScaled($overtime, [0, 0]) <= 0) {
                return null;
            }
            if ($form->all('10333') === []) {
                return 'Jsou vykázané přesčasové hodiny, ale chybí výše'
                    . ' příplatku za práci přesčas.';
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function riskyHoursEmptyWhenNoWorkedHours(JmhzAttributeProjection $projection): array
    {
        return $this->emptyWhenZero(
            $projection,
            '10268',
            ['10269', '10270', '10271', '10272', '10273', '10274'],
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function wageBreakdownEmptyWhenWageZero(JmhzAttributeProjection $projection): array
    {
        return $this->emptyWhenZero(
            $projection,
            '10328',
            ['10329', '10330', '10331', '10332', '10333', '10334', '10335', '10336'],
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function incomeBreakdownEmptyWhenIncomeZero(JmhzAttributeProjection $projection): array
    {
        return $this->emptyWhenZero(
            $projection,
            '10286',
            [
                '10289', '10417', '10292', '10293', '10294', '10295', '10296',
                '10418', '10308', '10309', '10310', '10416',
            ],
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function atMostIncome(JmhzAttributeProjection $projection, string $attributeId): array
    {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($attributeId): ?string {
                $part = $form->integer($attributeId);
                $total = $form->integer('10286');
                if ($part === null || $total === null || $part <= $total) {
                    return null;
                }

                return "Atribut {$attributeId} = {$part} překračuje zúčtovaný"
                    . " příjem celkem {$total}.";
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function collectiveAgreementTypes(
        JmhzAttributeProjection $projection,
        bool $checkCombination = false,
    ): array {
        $occurrences = $projection->summary()->all('10214');
        if ($occurrences === []) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUMMARY)];
        }
        $values = array_map(
            static fn (JmhzAttributeOccurrence $occurrence): string => $occurrence->value,
            $occurrences,
        );
        foreach ($values as $value) {
            if (!in_array($value, ['0', '1', '2', '3', '4', '5'], true)) {
                return [JmhzControlVerdict::failed(
                    JmhzAttributeProjection::PART_SUMMARY,
                    null,
                    "Typ kolektivní smlouvy {$value} není v číselníku 0–5.",
                )];
            }
        }
        if ($checkCombination && count($values) !== count(array_unique($values))) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUMMARY,
                null,
                'Typy kolektivních smluv a dohod (10214) se nesmí opakovat.',
            )];
        }
        if (($checkCombination || $this->version === JmhzSpecVersion::V2026)
            && in_array('0', $values, true) && $values !== ['0']
        ) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUMMARY,
                null,
                'Kód 0 znamená neexistenci kolektivní smlouvy a nesmí se kombinovat s jiným typem.',
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUMMARY)];
    }

    /** @return list<JmhzControlVerdict> */
    private function ownershipForm(JmhzAttributeProjection $projection): array
    {
        $value = $projection->summary()->value('10220');
        if ($value === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUMMARY)];
        }

        return [in_array($value, ['1', '2', '3', '4'], true)
            ? JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUMMARY)
            : JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUMMARY,
                null,
                "Forma vlastnictví {$value} není v číselníku 1–4.",
            )];
    }

    /** @return list<JmhzControlVerdict> */
    private function decemberOnlyEmployerAnnual(JmhzAttributeProjection $projection): array
    {
        $present = false;
        foreach (['10452', '10038', '10039', '10220', '10214'] as $attributeId) {
            $present = $projection->summary()->has($attributeId) || $present;
        }
        if (!$present) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUMMARY)];
        }
        $month = $projection->submission()->integer('10010');

        return [$month === 12
            ? JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUMMARY)
            : JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_SUMMARY,
                null,
                'Roční údaje zaměstnavatele lze uvést jen v prosincovém hlášení.',
            )];
    }

    private function annualSettlementMonths(JmhzAttributeProjection $projection): array
    {
        $month = $projection->submission()->integer('10010');
        if ($month === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        $annualIds = [
            '10320', '10321', '10322', '10323', '10420', '10421', '10422',
            '10423', '10424', '10425', '10426', '10430', '10454', '10455',
            '10441', '10442', '10443', '10444', '10445', '10446', '10447',
            '10448', '10449', '10450', '10451',
        ];

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($month, $annualIds): ?string {
                // Katalog kontroly 191 roční atributy jen omezuje na leden až březen,
                // povinnost 10320 nezakládá: v těch měsících není co zamítnout.
                if ($month >= 1 && $month <= 3) {
                    return null;
                }
                // all() místo has(): přítomnost se musí započítat jako přečtený
                // údaj, jinak perForm() součást přeskočí a nález se ztratí.
                foreach ($annualIds as $attributeId) {
                    if ($form->all($attributeId) !== []) {
                        return "Atribut {$attributeId} smí být uveden jen v lednovém až březnovém podání.";
                    }
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function annualRequestMonths(JmhzAttributeProjection $projection): array
    {
        $month = $projection->submission()->integer('10010');
        if ($month === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($month): ?string {
                // Povinnost platí jen pro součást se souhrnnými daty zaměstnance
                // (primární PPV): vedlejší PPV je nést nesmí (kontrola 248). Příznak
                // se čte přes boolean(), takže se součást započítá i bez 10319.
                if ($month === 1 || $month === 2) {
                    if ($form->boolean('10495') !== true) {
                        return null;
                    }

                    return $form->all('10319') !== []
                        ? null
                        : 'Atribut 10319 musí být uveden v lednovém a únorovém podání.';
                }

                return $form->all('10319') !== []
                    ? 'Atribut 10319 smí být uveden jen v lednovém a únorovém podání.'
                    : null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function januaryOnlyAnnualTotals(JmhzAttributeProjection $projection): array
    {
        $month = $projection->submission()->integer('10010');
        if ($month === null || $month === 1) {
            return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        foreach (['10313', '10317', '10316', '10318', '10311', '10312'] as $attributeId) {
            if ($projection->has($attributeId)) {
                return [JmhzControlVerdict::failed(
                    JmhzAttributeProjection::PART_SUBMISSION,
                    null,
                    "Atribut {$attributeId} smí být uveden jen v lednovém podání.",
                )];
            }
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
    }

    /** @return list<JmhzControlVerdict> */
    private function annualSettlementSum(JmhzAttributeProjection $projection): array
    {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                if (in_array(self::INTERNATIONAL_HIRE_FORM, $form->bodies(), true)) {
                    return null;
                }
                $total = $form->integer('10321');
                $tax = $form->integer('10322');
                $bonus = $form->integer('10323');
                if ($total === null && $tax === null && $bonus === null) {
                    return null;
                }
                if ($total === null || $tax === null || $bonus === null) {
                    return 'Výsledek ročního zúčtování 10321–10323 není úplný.';
                }

                return $total === $tax + $bonus
                    ? null
                    : "Výsledek 10321 = {$total} není součtem 10322 + 10323 ({$tax} + {$bonus}).";
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function annualSettlementResultRequired(JmhzAttributeProjection $projection): array
    {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                if ($form->boolean('10320') !== true) {
                    return null;
                }
                $required = in_array(self::INTERNATIONAL_HIRE_FORM, $form->bodies(), true)
                    ? ['10321']
                    : ['10321', '10322', '10323', '10420', '10454'];
                foreach ($required as $attributeId) {
                    if (!$form->has($attributeId)) {
                        return "Pro provedené roční zúčtování chybí atribut {$attributeId}.";
                    }
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function annualChildDetailsRequired(JmhzAttributeProjection $projection): array
    {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                if ($form->boolean('10454') !== true) {
                    return null;
                }
                foreach (['10446', '10447', '10451'] as $attributeId) {
                    if (!$form->has($attributeId)) {
                        return "Pro roční zvýhodnění na dítě chybí atribut {$attributeId}.";
                    }
                }
                if (!$form->has('10448') && !$form->has('10449')) {
                    return 'Pro roční zvýhodnění na dítě chybí datum narození nebo rodné číslo.';
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function annualSpouseDetailsRequired(JmhzAttributeProjection $projection): array
    {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                if ($form->boolean('10420') !== true) {
                    return null;
                }
                $spouses = self::annualSpouses($form);
                if ($spouses === []) {
                    return 'Pro roční slevu na partnera chybí údaje partnera (10421 až 10426).';
                }
                foreach ($spouses as $spouse) {
                    foreach (['10421', '10422', '10425', '10426'] as $attributeId) {
                        if (!$spouse->has($attributeId)) {
                            return "Pro roční slevu na partnera chybí atribut {$attributeId}.";
                        }
                    }
                    if (!$spouse->has('10423') && !$spouse->has('10424')) {
                        return 'Pro roční slevu na partnera chybí datum narození nebo rodné číslo.';
                    }
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function annualResultForbiddenWhenNotPerformed(
        JmhzAttributeProjection $projection,
    ): array {
        $resultIds = [
            '10321', '10322', '10323', '10420', '10421', '10422', '10423',
            '10424', '10425', '10426', '10430', '10539', '10540', '10541',
            '10542', '10454', '10455', '10441', '10442', '10443', '10444',
            '10445', '10446', '10447', '10448', '10449', '10450', '10451',
        ];

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($resultIds): ?string {
                if ($form->boolean('10320') !== false) {
                    return null;
                }
                foreach ($resultIds as $attributeId) {
                    if ($form->has($attributeId)) {
                        return "Při neprovedeném zúčtování nesmí být uveden atribut {$attributeId}.";
                    }
                }

                return null;
            },
        );
    }

    // --- daňové slevy a souhrnná data -------------------------------------

    /**
     * Bez podepsaného prohlášení poplatníka nelze uplatnit žádnou slevu ani
     * daňové zvýhodnění. Je to nejčastější systémová chyba, protože rozpad
     * slev vzniká ve výpočtu nezávisle na tom, jestli prohlášení existuje.
     *
     * @return list<JmhzControlVerdict>
     */
    private function noCreditsWithoutDeclaration(JmhzAttributeProjection $projection): array
    {
        $forbidden = [
            '10299', '10300', '10301', '10302', '10303', '10453', '10431',
            '10432', '10433', '10434', '10435', '10436', '10437', '10438',
            '10439', '10440', '10304', '10306',
        ];

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($forbidden): ?string {
                if ($form->boolean('10419') !== false) {
                    return null;
                }
                foreach ($forbidden as $attributeId) {
                    // „Vyplněný" atribut je pro ČSSZ samotná přítomnost
                    // elementu, ne až nenulová částka. Ověřeno protokolem
                    // k hlášení za 08/2026 (VS 4442070407): formulář nesl
                    // `form:danBonus` = 0 u zaměstnance bez prohlášení a ČSSZ
                    // ho odmítla chybou 40244 s odkazem na atribut 10306.
                    if ($form->has($attributeId)) {
                        return 'Bez podepsaného prohlášení poplatníka nesmí být'
                            . " uplatněna sleva ani zvýhodnění ({$attributeId}).";
                    }
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function monthlyChildOrdersAreContinuous(
        JmhzAttributeProjection $projection,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                $orders = [];
                foreach ($form->all('10440') as $occurrence) {
                    $orders[] = $occurrence->value;
                }
                $order = self::orderOutOfSequence($orders);

                return $order === null
                    ? null
                    : "Pořadí dětí obsahuje {$order} bez dostatečného počtu"
                        . ' dětí s nižším pořadím nebo s hodnotou N.';
            },
        );
    }

    /**
     * Kontrola 312 — roční obdoba kontroly 110 nad maskou 10451. Řada se
     * posuzuje v každém měsíci roku zúčtování zvlášť, protože pořadí dítěte se
     * během roku mění (narození, dosažení 26 let, přechod na druhého z rodičů).
     *
     * @return list<JmhzControlVerdict>
     */
    private function annualChildOrdersAreContinuous(
        JmhzAttributeProjection $projection,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                $months = self::annualOrdersByMonth($form);
                if (is_string($months)) {
                    return $months;
                }
                foreach ($months as $month => $orders) {
                    $order = self::orderOutOfSequence($orders);
                    if ($order !== null) {
                        return "V {$month}. měsíci roku zúčtování je uplatněno dítě"
                            . " s pořadím {$order} bez dostatečného počtu dětí"
                            . ' s nižším pořadím nebo s hodnotou N.';
                    }
                }

                return null;
            },
        );
    }

    /**
     * Kontrola 230 — roční obdoba kontroly 229: pořadí 1 a 2 smí mít
     * v témže měsíci roku zúčtování jen jedno dítě.
     *
     * @return list<JmhzControlVerdict>
     */
    private function annualChildOrdersDoNotCollide(
        JmhzAttributeProjection $projection,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                $months = self::annualOrdersByMonth($form);
                if (is_string($months)) {
                    return $months;
                }
                foreach ($months as $month => $orders) {
                    $order = self::collidingOrder($orders);
                    if ($order !== null) {
                        return "Pořadí {$order} je v {$month}. měsíci roku zúčtování"
                            . ' uvedeno u více vyživovaných dětí.';
                    }
                }

                return null;
            },
        );
    }

    /**
     * Kontrola 214 — roční obdoba kontroly 215. Pro každý měsíc, ve kterém má
     * dítě v masce 10451 pořadí, se ověří, že 1. dne toho měsíce ještě
     * nedosáhlo 26 let. Rok zúčtování je rok před vykazovaným obdobím:
     * výsledek ročního zúčtování se smí vykázat jen v lednovém až březnovém
     * hlášení (kontrola 191).
     *
     * @return list<JmhzControlVerdict>
     */
    private function annualChildUnderTwentySix(
        JmhzAttributeProjection $projection,
    ): array {
        $period = $this->period($projection);
        if ($period === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        $taxYear = $period[0] - 1;

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($taxYear): ?string {
                foreach ($form->groupedBy(
                    ['10448', '10449', '10451'],
                    self::ANNUAL_RESULT_DEPTH,
                ) as $child) {
                    $mask = $child['10451'] ?? null;
                    if ($mask === null) {
                        continue;
                    }
                    $orders = self::monthlyMask($mask);
                    if ($orders === null) {
                        return "Pořadí dítěte 10451 {$mask} nemá 12 měsíčních údajů.";
                    }
                    $claimed = array_keys(array_filter(
                        $orders,
                        static fn (string $order): bool => in_array($order, ['1', '2', '3'], true),
                    ));
                    if ($claimed === []) {
                        continue;
                    }
                    try {
                        $birthDate = self::childBirthDay(
                            $child['10448'] ?? null,
                            $child['10449'] ?? null,
                        );
                    } catch (\InvalidArgumentException) {
                        return 'Z rodného čísla dítěte nelze určit platné datum narození.';
                    }
                    if ($birthDate === null) {
                        return 'Pro kontrolu věku dítěte chybí platné datum narození.';
                    }
                    foreach ($claimed as $month) {
                        $monthStart = self::calendarDay(sprintf('%04d-%02d-01', $taxYear, $month));
                        if ($monthStart !== null
                            && self::turnedTwentySixBy($birthDate, $monthStart)
                        ) {
                            return "Dítě dosáhlo 26 let nejpozději 1. dne {$month}. měsíce"
                                . ' roku zúčtování, na který je uplatněno.';
                        }
                    }
                }

                return null;
            },
        );
    }

    /**
     * Kontrola 111: je-li manžel(ka) držitelem ZTP/P (10425 = ANO), počet
     * měsíců slevy ve dvojnásobné výši (10430) je 1 až 12.
     *
     * @return list<JmhzControlVerdict>
     */
    private function annualSpouseZtpMonths(JmhzAttributeProjection $projection): array
    {
        return $this->perSpouse($projection, static function (JmhzAttributeScope $spouse): ?string {
            $months = $spouse->integer('10430');
            if ($spouse->boolean('10425') !== true) {
                return $months === null ? null : 'Atribut 10430 se uvádí jen při uplatnění slevy ZTP/P (10425).';
            }
            if ($months === null || $months < 1 || $months > 12) {
                return 'Počet měsíců slevy na manžela ve dvojnásobné výši (10430) musí být 1 až 12.';
            }
            $claimed = $spouse->integer('10426');
            if ($claimed !== null && $months > $claimed) {
                return 'Počet měsíců slevy na manžela ve dvojnásobné výši (10430) nesmí přesáhnout počet měsíců slevy (10426).';
            }

            return null;
        });
    }

    /**
     * Kontrola 115: u slevy na manžela musí být rodné číslo (10423) nebo
     * datum narození (10424). Údaje manžela se v podání objeví jen se slevou,
     * proto kontrola dopadá na každou součást, která je nese.
     *
     * @return list<JmhzControlVerdict>
     */
    private function annualSpouseIdentity(JmhzAttributeProjection $projection): array
    {
        return $this->perSpouse(
            $projection,
            static fn (JmhzAttributeScope $spouse): ?string => $spouse->has('10423') || $spouse->has('10424')
                ? null
                : 'Chybí rodné číslo nebo datum narození manžela/manželky (10423, 10424).',
        );
    }

    /**
     * Kontrola 276: počet měsíců slevy na manžela (10426) je 1 až 12.
     *
     * @return list<JmhzControlVerdict>
     */
    private function annualSpouseMonthsRange(JmhzAttributeProjection $projection): array
    {
        return $this->perSpouse($projection, static function (JmhzAttributeScope $spouse): ?string {
            $months = $spouse->integer('10426');

            return $months !== null && ($months < 1 || $months > 12)
                ? 'Počet měsíců slevy na manžela (10426) musí být 1 až 12.'
                : null;
        });
    }

    /**
     * Kontrola 277: každé dítě uvedené u slevy na manžela podle § 35bb ZDP
     * má rodné číslo (10542) nebo datum narození (10541). Dítě se pozná podle
     * jména a příjmení (10539, 10540) ve stejném elementu.
     *
     * @return list<JmhzControlVerdict>
     */
    private function annualSpouseChildIdentity(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            foreach (self::spouseChildren($form) as $child) {
                if (!isset($child['10541']) && !isset($child['10542'])) {
                    return 'Dítě u slevy na manžela nemá rodné číslo ani datum narození'
                        . ' (10541, 10542).';
                }
            }

            return null;
        });
    }

    /**
     * Kontrola 278: u slevy na manžela nelze uvést dítě narozené v roce
     * (10011) - 5 nebo dříve.
     *
     * @return list<JmhzControlVerdict>
     */
    private function annualSpouseChildUnderFive(JmhzAttributeProjection $projection): array
    {
        $period = $this->period($projection);
        if ($period === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        $limitYear = $period[0] - 5;

        return $this->perForm($projection, static function (JmhzAttributeScope $form) use ($limitYear): ?string {
            foreach (self::spouseChildren($form) as $child) {
                $birth = self::spouseChildBirthDay($child);
                if (is_string($birth)) {
                    return $birth;
                }
                if ($birth !== null && (int) $birth->format('Y') <= $limitYear) {
                    return 'U slevy na manžela nelze uvést dítě po dovršení tří let věku'
                        . " (narozené {$birth->format('Y-m-d')}).";
                }
            }

            return null;
        });
    }

    /**
     * Kontrola 292: počet měsíců slevy na manžela (10426) nesmí převýšit počet
     * měsíců roku zúčtování ((10011) - 1), k jejichž 1. dni žilo dítě mladší
     * tří let. Měsíc se počítá, když je dítě k 1. dni narozené (narození
     * právě 1. dne se počítá) a ještě nedosáhlo tří let (dosažení tří let
     * právě 1. dne se nepočítá). Dítě narozené v roce (10011) - 2 nebo - 3
     * tím pokryje všech 12 měsíců, takže zbývá jen rozsah 1 až 12.
     *
     * @return list<JmhzControlVerdict>
     */
    private function annualSpouseMonthsByChildAge(JmhzAttributeProjection $projection): array
    {
        $period = $this->period($projection);
        if ($period === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        $taxYear = $period[0] - 1;

        return $this->perSpouse($projection, static function (JmhzAttributeScope $spouse) use ($taxYear): ?string {
            $claimed = $spouse->integer('10426');
            if ($claimed === null) {
                return null;
            }
            $months = [];
            foreach (self::spouseChildren($spouse) as $child) {
                $birth = self::spouseChildBirthDay($child);
                if (is_string($birth)) {
                    return $birth;
                }
                if ($birth === null) {
                    continue;
                }
                $thirdBirthday = $birth->modify('+3 years');
                for ($month = 1; $month <= 12; ++$month) {
                    $monthStart = self::calendarDay(sprintf('%04d-%02d-01', $taxYear, $month));
                    if ($monthStart !== null && $birth <= $monthStart && $monthStart < $thirdBirthday) {
                        $months[$month] = true;
                    }
                }
            }
            $maximum = count($months);
            if ($claimed < 1 || $claimed > $maximum) {
                return "Počet měsíců slevy na manžela (10426) = {$claimed} neodpovídá"
                    . " nejvýše {$maximum} měsícům podle data narození dětí v roce {$taxYear}.";
            }

            return null;
        });
    }

    /**
     * @param callable(JmhzAttributeScope):?string $check
     * @return list<JmhzControlVerdict>
     */
    private function perSpouse(JmhzAttributeProjection $projection, callable $check): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form) use ($check): ?string {
            foreach (self::annualSpouses($form) as $spouse) {
                $message = $check($spouse);
                if ($message !== null) {
                    return $message;
                }
            }

            return null;
        });
    }

    /** @return list<JmhzAttributeScope> */
    private static function annualSpouses(JmhzAttributeScope $form): array
    {
        return $form->scopesByAncestor('partner', [
            '10421', '10422', '10423', '10424', '10425', '10426', '10430',
            '10539', '10540', '10541', '10542',
        ]);
    }

    /**
     * Děti uvedené u slevy na manžela (10539 až 10542), po elementech `dite`.
     *
     * @return list<array<string,string>>
     */
    private static function spouseChildren(JmhzAttributeScope $form): array
    {
        return $form->groupedBy(['10539', '10540', '10541', '10542']);
    }

    /**
     * Datum narození dítěte u slevy na manžela, nebo text nálezu u neplatného
     * rodného čísla.
     *
     * @param array<string,string> $child
     */
    private static function spouseChildBirthDay(array $child): \DateTimeImmutable|string|null
    {
        try {
            return self::childBirthDay($child['10541'] ?? null, $child['10542'] ?? null);
        } catch (\InvalidArgumentException) {
            return 'Z rodného čísla dítěte u slevy na manžela nelze určit datum narození.';
        }
    }

    /**
     * Kontrola 126 — roční obdoba kontroly 127: při 10455 = ANO musí mít každá
     * jiná vyživující osoba jméno, příjmení, datum narození nebo rodné číslo
     * a měsíce vyživování (10441–10445).
     *
     * @return list<JmhzControlVerdict>
     */
    private function annualOtherCaregiverComplete(
        JmhzAttributeProjection $projection,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                if ($form->boolean('10455') !== true) {
                    return null;
                }
                $caregivers = $form->groupedBy(
                    ['10441', '10442', '10443', '10444', '10445'],
                    self::ANNUAL_RESULT_DEPTH,
                );
                if ($caregivers === []) {
                    return 'Chybí údaje jiné osoby vyživující děti ve společné domácnosti'
                        . ' (roční zúčtování).';
                }
                foreach ($caregivers as $caregiver) {
                    if (!isset($caregiver['10441'], $caregiver['10442'], $caregiver['10445'])
                        || (!isset($caregiver['10443']) && !isset($caregiver['10444']))
                    ) {
                        return 'Jiná vyživující osoba v ročním zúčtování nemá úplné jméno,'
                            . ' datum narození nebo rodné číslo a měsíce vyživování.';
                    }
                }

                return null;
            },
        );
    }

    /**
     * Pořadí dětí z masek 10451 rozložená po měsících roku zúčtování
     * (klíč 1–12), nebo text nálezu, když maska nemá 12 údajů.
     *
     * @return array<int, list<string>>|string
     */
    private static function annualOrdersByMonth(JmhzAttributeScope $form): array|string
    {
        $months = [];
        foreach ($form->all('10451') as $occurrence) {
            $orders = self::monthlyMask($occurrence->value);
            if ($orders === null) {
                return "Pořadí dítěte 10451 {$occurrence->value} nemá 12 měsíčních údajů.";
            }
            foreach ($orders as $month => $order) {
                $months[$month][] = $order;
            }
        }
        ksort($months);

        return $months;
    }

    /**
     * Maska o 12 znacích (jeden za každý měsíc roku) jako mapa měsíc → znak.
     *
     * @return array<int, string>|null
     */
    private static function monthlyMask(string $mask): ?array
    {
        if (strlen($mask) !== 12) {
            return null;
        }
        $months = [];
        foreach (str_split($mask) as $index => $value) {
            $months[$index + 1] = $value;
        }

        return $months;
    }

    /**
     * Pořadí 2 nebo 3, které v jednom měsíci nemá dost dětí s nižším pořadím
     * nebo s „N" (kontroly 110 a 312), jinak `null`.
     *
     * @param list<string> $orders pořadí všech dětí v jednom měsíci
     */
    private static function orderOutOfSequence(array $orders): ?string
    {
        foreach ($orders as $order) {
            if (!in_array($order, ['2', '3'], true)) {
                continue;
            }
            $lowerOrUnclaimed = count(array_filter(
                $orders,
                static fn (string $candidate): bool => $candidate === 'N'
                    || (in_array($candidate, ['1', '2'], true)
                        && (int) $candidate < (int) $order),
            ));
            if ($lowerOrUnclaimed < (int) $order - 1) {
                return $order;
            }
        }

        return null;
    }

    /**
     * Pořadí 1 nebo 2 uvedené v jednom měsíci u více dětí (kontroly 229
     * a 230), jinak `null`. Pořadí 3 a „N" se opakovat smějí.
     *
     * @param list<string> $orders pořadí všech dětí v jednom měsíci
     */
    private static function collidingOrder(array $orders): ?string
    {
        $counts = ['1' => 0, '2' => 0];
        foreach ($orders as $order) {
            if (isset($counts[$order])) {
                ++$counts[$order];
            }
        }
        foreach ($counts as $order => $count) {
            if ($count > 1) {
                return (string) $order;
            }
        }

        return null;
    }

    /**
     * Datum narození dítěte z data, nebo z rodného čísla (kontroly 214
     * a 215). Neplatné rodné číslo hází `InvalidArgumentException`.
     */
    private static function childBirthDay(?string $birthDate, ?string $birthNumber): ?\DateTimeImmutable
    {
        $day = self::calendarDay($birthDate);
        if ($day === null && $birthNumber !== null) {
            $day = self::calendarDay(CzechBirthNumber::birthDate(
                CzechBirthNumber::normalize($birthNumber),
            ));
        }

        return $day;
    }

    /**
     * Dosáhlo dítě 26 let nejpozději prvním dnem měsíce? Slevu nelze uplatnit
     * ani tehdy, když 26. narozeniny připadnou přesně na 1. den měsíce.
     */
    private static function turnedTwentySixBy(
        \DateTimeImmutable $birthDate,
        \DateTimeImmutable $monthStart,
    ): bool {
        return $birthDate->modify('+26 years') <= $monthStart;
    }

    /** @return list<JmhzControlVerdict> */
    private function monthlyChildHasBirthIdentifier(
        JmhzAttributeProjection $projection,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                $children = $form->groupedBy(
                    ['10435', '10436', '10437', '10438', '10439', '10440'],
                    self::MONTHLY_CHILD_DEPTH,
                );
                foreach ($children as $child) {
                    if (isset($child['10440'])
                        && !isset($child['10437'])
                        && !isset($child['10438'])
                    ) {
                        return 'Vyživované dítě nemá datum narození ani rodné číslo.';
                    }
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function otherHouseholdCaregiverComplete(
        JmhzAttributeProjection $projection,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                if ($form->boolean('10453') !== true) {
                    return null;
                }
                $caregivers = $form->groupedBy(
                    ['10431', '10432', '10433', '10434'],
                    self::MONTHLY_CHILD_DEPTH,
                );
                if ($caregivers === []) {
                    return 'Chybí údaje jiné osoby vyživující děti ve společné domácnosti.';
                }
                foreach ($caregivers as $caregiver) {
                    if (!isset($caregiver['10431'], $caregiver['10432'])
                        || (!isset($caregiver['10433']) && !isset($caregiver['10434']))
                    ) {
                        return 'Jiná vyživující osoba nemá úplné jméno a datum narození nebo rodné číslo.';
                    }
                }

                return null;
            },
        );
    }

    /**
     * Kontrola 113: jiná vyživující osoba ve společné domácnosti musí mít
     * rodné číslo (10434) nebo datum narození (10433). Dřív neměla
     * implementaci, a protože je blokující, zastavila každé podání s dítětem
     * „N" nebo s vyplněnou jinou vyživující osobou.
     *
     * @return list<JmhzControlVerdict>
     */
    private function otherHouseholdCaregiverBirthIdentifier(
        JmhzAttributeProjection $projection,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                foreach ($form->groupedBy(
                    ['10431', '10432', '10433', '10434'],
                    self::MONTHLY_CHILD_DEPTH,
                ) as $caregiver) {
                    if (!isset($caregiver['10433']) && !isset($caregiver['10434'])) {
                        return 'Chybí rodné číslo nebo datum narození jiné vyživující osoby ve společně hospodařící domácnosti.';
                    }
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function monthlyChildCreditComplete(
        JmhzAttributeProjection $projection,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                $credit = $form->integer('10303');
                if ($credit === null || $credit <= 0) {
                    return null;
                }
                $children = $form->groupedBy(
                    ['10435', '10436', '10437', '10438', '10439', '10440'],
                    self::MONTHLY_CHILD_DEPTH,
                );
                if ($children === []) {
                    return 'Měsíční daňové zvýhodnění nemá uvedené žádné vyživované dítě.';
                }
                foreach ($children as $child) {
                    if (!isset($child['10435'], $child['10436'], $child['10439'], $child['10440'])
                        || (!isset($child['10437']) && !isset($child['10438']))
                    ) {
                        return 'Vyživované dítě nemá všechny povinné údaje měsíčního zvýhodnění.';
                    }
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function monthlyChildUnderTwentySix(
        JmhzAttributeProjection $projection,
    ): array {
        $periodStart = self::calendarDay($this->periodStart($projection));

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($periodStart): ?string {
                $children = $form->groupedBy(
                    ['10437', '10438', '10440'],
                    self::MONTHLY_CHILD_DEPTH,
                );
                foreach ($children as $child) {
                    $order = $child['10440'] ?? null;
                    if (!in_array($order, ['1', '2', '3'], true)) {
                        continue;
                    }
                    try {
                        $birthDate = self::childBirthDay(
                            $child['10437'] ?? null,
                            $child['10438'] ?? null,
                        );
                    } catch (\InvalidArgumentException) {
                        return 'Z rodného čísla dítěte nelze určit platné datum narození.';
                    }
                    if ($birthDate === null) {
                        return 'Pro kontrolu věku dítěte chybí platné datum narození.';
                    }
                    if ($periodStart !== null && self::turnedTwentySixBy($birthDate, $periodStart)) {
                        return 'Dítě dosáhlo 26 let nejpozději první den vykazovaného měsíce.';
                    }
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function monthlyChildOrdersDoNotCollide(
        JmhzAttributeProjection $projection,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                $orders = [];
                foreach ($form->all('10440') as $occurrence) {
                    $orders[] = $occurrence->value;
                }
                $order = self::collidingOrder($orders);

                return $order === null
                    ? null
                    : "Pořadí {$order} je uvedeno u více vyživovaných dětí.";
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function monthlyChildOrderFromCodebook(
        JmhzAttributeProjection $projection,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                foreach ($form->all('10440') as $occurrence) {
                    if (!in_array($occurrence->value, ['1', '2', '3', 'N'], true)) {
                        return "Pořadí dítěte {$occurrence->value} není v číselníku 1, 2, 3, N.";
                    }
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function summaryDataOnlyOnPrimary(JmhzAttributeProjection $projection): array
    {
        $summaryAttributes = [
            '10286', '10416', '10289', '10417', '10292', '10293', '10294',
            '10295', '10296', '10418', '10419', '10297', '10298', '10299',
            '10300', '10301', '10302', '10303', '10453', '10431', '10432',
            '10433', '10434', '10435', '10436', '10437', '10438', '10439',
            '10440', '10304', '10305', '10306', '10307', '10308', '10309',
            '10310', '10313', '10317', '10316', '10318', '10311', '10312',
            '10319', '10320', '10321', '10322', '10323', '10420', '10421',
            '10422', '10423', '10424', '10425', '10426', '10430', '10539',
            '10540', '10541', '10542', '10454', '10455', '10441', '10442',
            '10443', '10444', '10445', '10446', '10447', '10448', '10449',
            '10450', '10451', '10344', '10116', '10348', '10349', '10347',
            '10350', '10351', '10352', '10353', '10482', '10371',
        ];

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($summaryAttributes): ?string {
                if ($form->boolean('10495') !== false) {
                    return null;
                }
                foreach ($summaryAttributes as $attributeId) {
                    if ($form->has($attributeId)) {
                        return 'Souhrnná data zaměstnance patří jen k primárnímu'
                            . " pracovněprávnímu vztahu; vykázán atribut {$attributeId}.";
                    }
                }

                return null;
            },
        );
    }

    // --- součty a slevy nad rámec prvního profilu -------------------------

    /**
     * Součtové pravidlo, které platí až od nenulového úhrnu. Nulový úhrn se
     * nekontroluje — katalog ho podmiňuje výslovně a rozpad k nule se u ELDP
     * běžně neuvádí.
     *
     * @param list<string> $parts
     * @param list<string> $excludedBodies formuláře, pro které kontrola podle katalogu neplatí
     * @return list<JmhzControlVerdict>
     */
    private function sumMatchesWhenPositive(
        JmhzAttributeProjection $projection,
        string $totalId,
        array $parts,
        array $excludedBodies = [],
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($totalId, $parts, $excludedBodies): ?string {
                if (array_intersect($form->bodies(), $excludedBodies) !== []) {
                    return null;
                }
                $total = $form->integer($totalId);
                if ($total === null || $total <= 0) {
                    return null;
                }
                $sum = 0;
                foreach ($parts as $part) {
                    $sum += $form->integer($part) ?? 0;
                }
                if ($total !== $sum) {
                    return "Úhrn {$totalId} = {$total} neodpovídá součtu složek {$sum}.";
                }

                return null;
            },
        );
    }

    /**
     * Slevu lze vykázat jen tehdy, když je uplatněná. Vykázaná částka bez
     * příznaku je buď sleva, na kterou není nárok, nebo chybějící příznak —
     * obojí ČSSZ zamítne.
     *
     * @return list<JmhzControlVerdict>
     */
    private function onlyWithFlag(
        JmhzAttributeProjection $projection,
        string $amountId,
        string $flagId,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($amountId, $flagId): ?string {
                // all() místo has(): bez započteného čtení by součást s částkou
                // a chybějícím příznakem perForm() přeskočil.
                if ($form->all($amountId) === []) {
                    return null;
                }
                if ($form->boolean($flagId) === true) {
                    return null;
                }

                return "Atribut {$amountId} smí být vyplněn jen při uplatněné slevě ({$flagId}).";
            },
        );
    }

    /**
     * Kontrola 209 — úhrn slev pracujících důchodců v pojistné části (10487)
     * se musí rovnat součtu slev (10491) na formulářích. Sleva se podle
     * pokynů zaokrouhluje u každého vztahu zvlášť, takže úhrn je součet
     * zaokrouhlených částek, ne procento z úhrnu základů (to hlídá tolerance
     * kontroly 170).
     *
     * Neuvedený blok `slevyZamestnancu` je doloženě nula: pojistná část ho
     * nese jen tehdy, když se sleva uplatňuje (viz `insurancePayable()`).
     *
     * Kontrola 280 je totéž pro slevu v ovocnářství a pěstování zeleniny:
     * 10545 = Σ 10547.
     *
     * @return list<JmhzControlVerdict>
     */
    private function employeeDiscountMatchesForms(
        JmhzAttributeProjection $projection,
        string $totalId = '10487',
        string $partId = '10491',
    ): array {
        $total = $projection->pvpoj()->integer($totalId);
        $sum = 0;
        $seen = 0;
        foreach ($projection->forms() as $form) {
            $amount = $form->integer($partId);
            if ($amount === null) {
                continue;
            }
            ++$seen;
            $sum += $amount;
        }
        if ($total === null && $seen === 0) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        $reported = $total ?? 0;
        if ($reported !== $sum) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Úhrn slev na pojistném zaměstnanců {$reported} Kč neodpovídá součtu"
                    . " slev za jednotlivé součásti {$sum} Kč.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    /**
     * Kontrola 213 — úhrn vyměřovacích základů zaměstnanců se slevou
     * pracujícího důchodce (10486) se rovná součtu základů (10477) těch
     * součástí, které mají 10490 = ANO. Stejná konstrukce jako kontrola 207
     * u slevy zaměstnavatele.
     *
     * Kontrola 269 je totéž pro slevu v ovocnářství a pěstování zeleniny:
     * 10544 = Σ 10477 součástí s 10546 = ANO.
     *
     * @return list<JmhzControlVerdict>
     */
    private function employeeDiscountBaseMatchesForms(
        JmhzAttributeProjection $projection,
        string $totalId = '10486',
        string $flagId = '10490',
        string $discountLabel = 'pracujícího důchodce',
    ): array {
        $total = $projection->pvpoj()->integer($totalId);
        $sum = 0;
        $claimed = 0;
        foreach ($projection->forms() as $form) {
            if ($form->boolean($flagId) !== true) {
                continue;
            }
            ++$claimed;
            $sum += $form->integer('10477') ?? 0;
        }
        if ($total === null && $claimed === 0) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        if ($total === null) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Slevu {$discountLabel} vykazuje {$claimed} součástí, ale pojistná"
                    . ' část úhrn jejich vyměřovacích základů neuvádí.',
            )];
        }
        if ($total !== $sum) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Úhrn vyměřovacích základů zaměstnanců se slevou {$discountLabel}"
                    . " ({$totalId}) {$total} Kč neodpovídá součtu za součásti se slevou {$sum} Kč.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    /**
     * Kontrola 297 — počet zaměstnanců se slevou pracujícího důchodce (10485)
     * nesmí převýšit počet pojistných vztahů, u nichž je 10490 = ANO. Nerovnost,
     * ne rovnost: osoba se počítá jednou, i kdyby slevu uplatňovala z víc
     * zaměstnání.
     *
     * Kontrola 298 je totéž pro slevu v ovocnářství a pěstování zeleniny:
     * 10543 ≤ počet součástí s 10546 = ANO.
     *
     * @return list<JmhzControlVerdict>
     */
    private function employeeDiscountHeadcountWithinForms(
        JmhzAttributeProjection $projection,
        string $headcountId = '10485',
        string $flagId = '10490',
        string $discountLabel = 'pracujícího důchodce',
    ): array {
        $headcount = $projection->pvpoj()->integer($headcountId);
        if ($headcount === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        $claimed = 0;
        foreach ($projection->forms() as $form) {
            if ($form->boolean($flagId) === true) {
                ++$claimed;
            }
        }
        if ($headcount > $claimed) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Počet zaměstnanců se slevou {$discountLabel} {$headcount} je vyšší"
                    . " než počet součástí, které slevu uplatňují ({$claimed}).",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    /**
     * Kontroly 9 a 142 — úhrn dílčích vyměřovacích základů zaměstnavatele
     * v pojistné části se rovná součtu týchž dílčích základů zaměstnanců:
     * 10025 = Σ 10479 (§ 5a odst. 1 písm. b) ZPSZ, záchranáři a HZS podniku)
     * a 10483 = Σ 10480 (písm. c), rizikové zaměstnání).
     *
     * Stejná konstrukce jako kontrola 209: neuvedený úhrn i neuvedený dílčí
     * základ součásti jsou nula (XSD je vede `minOccurs="0"` a pojistná část je
     * nese jen tehdy, když takový základ vznikl). Kontrola se nevyhodnocuje,
     * když v podání není ani úhrn, ani jediný dílčí základ.
     *
     * @return list<JmhzControlVerdict>
     */
    private function employerPartialBaseMatchesForms(
        JmhzAttributeProjection $projection,
        string $totalId,
        string $partId,
    ): array {
        $total = $projection->pvpoj()->integer($totalId);
        $sum = 0;
        $seen = 0;
        foreach ($projection->forms() as $form) {
            $part = $form->integer($partId);
            if ($part === null) {
                continue;
            }
            ++$seen;
            $sum += $part;
        }
        if ($total === null && $seen === 0) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        $reported = $total ?? 0;
        if ($reported !== $sum) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Úhrn vyměřovacích základů {$totalId} = {$reported} Kč neodpovídá součtu"
                    . " základů {$partId} za součásti {$sum} Kč.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    /**
     * Kontrola 7 — úhrn vyměřovacích základů zaměstnanců mimo rizikové
     * zaměstnání, záchranáře a HZS podniku (10023) je součet základů dotčených
     * zaměstnanců. Katalog sčítá podle datového scénáře: činnosti K až S
     * (včetně „1 až 9" se specifickou skupinou, které mají týž formulář)
     * a pěstoun (M) přes 10477, ostatní scénáře přes 10478.
     *
     * Druh činnosti (10239) ani bližší určení vztahu (10502) se v prvním
     * profilu nevykazují, scénář ale v XML jednoznačně nese zvolený typ
     * formuláře součásti: `cinnostKS` a `pestoun` jsou právě scénáře, pro
     * které katalog předepisuje 10477. Neuvedený základ je nula ze stejného
     * důvodu jako u kontrol 9 a 142.
     *
     * @return list<JmhzControlVerdict>
     */
    private function employerBaseMatchesForms(JmhzAttributeProjection $projection): array
    {
        if ($this->hasPrisonerForm($projection)) {
            return [$this->prisonerContributionsUnitemized('10478')];
        }
        $total = $projection->pvpoj()->integer('10023');
        $sum = 0;
        $seen = 0;
        foreach ($projection->forms() as $form) {
            $partId = array_intersect($form->bodies(), ['cinnostKS', 'pestoun']) !== []
                ? '10477'
                : '10478';
            $part = $form->integer($partId);
            if ($part === null) {
                continue;
            }
            ++$seen;
            $sum += $part;
        }
        if ($total === null && $seen === 0) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        $reported = $total ?? 0;
        if ($reported !== $sum) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Úhrn vyměřovacích základů 10023 = {$reported} Kč neodpovídá součtu"
                    . " základů dotčených zaměstnanců (10478, u činností K až S a pěstounů"
                    . " 10477) {$sum} Kč.",
            )];
        }

        return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
    }

    /**
     * Tolerance úhrnu slev proti procentu z vyměřovacích základů. Stejná úvaha
     * jako u kontroly 168: sleva se počítá a zaokrouhluje u každého zaměstnance
     * zvlášť, takže úhrn nikdy nesedí na procento z celku přesně.
     *
     * @return list<JmhzControlVerdict>
     */
    private function employeeDiscountTolerance(
        JmhzAttributeProjection $projection,
        string $discountId,
        string $baseId,
        string $rateKey,
    ): array {
        $pvpoj = $projection->pvpoj();
        $discount = $pvpoj->integer($discountId);
        $base = $pvpoj->integer($baseId);
        if ($discount === null && $base === null) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_PVPOJ)];
        }
        if ($discount === null || $base === null) {
            return [JmhzControlVerdict::failed(
                JmhzAttributeProjection::PART_PVPOJ,
                null,
                "Vykázán jen jeden z údajů {$baseId} a {$discountId}; slevu nelze ověřit.",
            )];
        }
        if ($base === 0) {
            return $discount === 0
                ? [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)]
                : [JmhzControlVerdict::failed(
                    JmhzAttributeProjection::PART_PVPOJ,
                    null,
                    "Sleva {$discountId} = {$discount} Kč je vykázána bez vyměřovacího základu.",
                )];
        }
        [$numerator, $denominator] = $this->parameters->multiplyExact(
            $base,
            $rateKey,
            $this->periodStart($projection),
        );
        $deviation = abs($numerator - $discount * $denominator);
        if ($deviation <= 100 * $denominator
            || $deviation * 100 <= abs($discount * $denominator)
        ) {
            return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_PVPOJ)];
        }

        return [JmhzControlVerdict::failed(
            JmhzAttributeProjection::PART_PVPOJ,
            null,
            "Úhrn slev {$discountId} = {$discount} Kč je mimo toleranci vůči úhrnu"
                . " vyměřovacích základů {$base} Kč.",
        )];
    }

    /** @return list<JmhzControlVerdict> */
    private function orchardDiscountAgainstAverageWage(JmhzAttributeProjection $projection): array
    {
        $limit = $this->parameters->integerValue(
            'source_row_16',
            $this->periodStart($projection),
        );

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($limit): ?string {
                $base = $form->integer('10477');
                if ($base === null || $base <= $limit) {
                    return null;
                }
                if ($form->boolean('10546') !== true) {
                    return null;
                }

                return "Sleva pro ovocnářství se nesmí uplatnit, je-li vyměřovací základ"
                    . " {$base} Kč vyšší než {$limit} Kč.";
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function orchardDiscountMatchesInsurance(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            if ($form->boolean('10546') !== true) {
                return null;
            }
            $discount = $form->integer('10547');
            $insurance = $form->integer('10370');
            if ($discount === null || $insurance === null) {
                return 'Uplatněná sleva pro ovocnářství vyžaduje slevu i pojistné zaměstnance.';
            }
            if ($discount !== $insurance) {
                return "Sleva pro ovocnářství {$discount} Kč se musí rovnat pojistnému"
                    . " zaměstnance {$insurance} Kč.";
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function discountsAreExclusive(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            if ($form->boolean('10490') === true && $form->boolean('10546') === true) {
                return 'Obecnou slevu a slevu pro ovocnářství nelze uplatnit současně.';
            }

            return null;
        });
    }

    /**
     * Obě pravidla o vyměřovacím základu zaměstnance katalog podmiňuje tím, že
     * NEJDE o vyjmenované datové scénáře — činnosti K až S, pěstoun, a činnosti
     * 1 až 9 s příznakem specifické skupiny. Rozhodnout to jde jedině z druhu
     * činnosti (10239), případně z příznaku 10502.
     *
     * Doloženo skutečně přijatým podáním: ČSSZ přijala hlášení s nenulovým
     * 10477 bez jediné složky 10478–10480 a bez 10239. Vynucovat pravidlo bez
     * znalosti scénáře by tedy odmítalo podání, která projdou — a to je horší
     * chyba než kontrolu nevykonat.
     */
    /**
     * Větve formuláře, na které kontroly nad § 5a (216, 284) dopadají,
     * a větve, kde jsou mimo datový scénář.
     *
     * Rozhoduje VĚTEV, ne atribut 10239. Ten je podle pokynů (kap. 1.4.13,
     * s. 69) povinný jen tehdy, když zaměstnanec nemá přidělené OIČ ani ID PPV
     * — v běžném scénáři tedy chybí vždycky, a podmiňovat jím vyhodnocení
     * znamenalo, že se obě kontroly nespustily nikdy. Matice datových scénářů
     * (`datove_scenare_interakce_povinnosti_MH_1.4.0.2.xlsx`, list MASTER)
     * přitom vede dílčí základy jako CORE DATA právě u `bezPriznaku`
     * a odloženého příjmu, kdežto u činností K–S a u pěstouna vůbec.
     *
     * Ověřeno odesláním: podání ve větvi `bezPriznaku` s nenulovým 10477 a bez
     * § 5a vrátí blokující 20216 i 20284.
     *
     * @var array<string, bool> true = kontrola platí, false = mimo scénář
     */
    private const PARAGRAPH5_SCOPE = [
        'bezPriznaku' => true,
        'odlozenyPrijem' => true,
        'cinnostKS' => false,
        'pestoun' => false,
        // Kontroly 216 a 284 vyjímají jen činnosti K až S a pěstouna; vězeň,
        // jiný příjem a pronájem síly v nich zůstávají, jen 10477 nenesou.
        'vezen' => true,
        'jinyPrijem' => true,
        'mezinarodniPronajemSily' => true,
    ];

    /**
     * Formulář vězně (`formVezen.xsd`): kontrola 36 ho výslovně ignoruje
     * a kontrola 165 ho nevyjmenovává mezi scénáři, pro které platí.
     */
    private const PRISONER_FORM = 'vezen';

    /**
     * Mezinárodní pronájem pracovní síly (`formMezinarodniPronajemSily.xsd`,
     * druh činnosti 12): kontrola 78 ho nepostihuje a kontrola 79 u něj
     * vyžaduje jen 10321.
     */
    private const INTERNATIONAL_HIRE_FORM = 'mezinarodniPronajemSily';

    /**
     * Vrací true, když se u součásti nedá rozhodnout, jestli § 5a platí —
     * tedy u větví, které matice scénářů nepokrývá. Neznámá větev se nesmí
     * tvářit ani jako splněná kontrola, ani jako porušená.
     */
    private function requiresActivityScenario(JmhzAttributeScope $form): bool
    {
        foreach ($form->bodies() as $body) {
            if (array_key_exists($body, self::PARAGRAPH5_SCOPE)) {
                return false;
            }
        }

        return true;
    }

    /** Součást, na kterou § 5a podle matice datových scénářů nedopadá. */
    private function outsideParagraph5Scenario(JmhzAttributeScope $form): bool
    {
        foreach ($form->bodies() as $body) {
            if ((self::PARAGRAPH5_SCOPE[$body] ?? true) === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kontrola 216: 10477 = 10478 + 10479 + 10480.
     *
     * Rozhoduje se per součást, ne za celé podání: v jednom hlášení můžou být
     * vedle sebe součásti ve větvi, kde pravidlo platí, i ve větvi, kde je
     * mimo scénář. Jedna z nich nesmí umlčet druhou.
     *
     * @return list<JmhzControlVerdict>
     */
    private function assessmentBaseSum(JmhzAttributeProjection $projection): array
    {
        if ($this->lacksActivityScenario($projection)) {
            return [$this->activityScenarioUnknown()];
        }

        return $this->perForm($projection, function (JmhzAttributeScope $form): ?string {
            if ($this->outsideParagraph5Scenario($form)) {
                return null;
            }
            $total = $form->integer('10477');
            if ($total === null || $total <= 0) {
                return null;
            }
            $sum = 0;
            foreach (['10478', '10479', '10480'] as $part) {
                $sum += $form->integer($part) ?? 0;
            }
            if ($total !== $sum) {
                return "Vyměřovací základ 10477 = {$total} neodpovídá součtu dílčích"
                    . " základů podle § 5a ({$sum}).";
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function assessmentBaseComponentPresence(JmhzAttributeProjection $projection): array
    {
        if ($this->lacksActivityScenario($projection)) {
            return [$this->activityScenarioUnknown()];
        }

        return $this->assessmentBaseHasComponent($projection);
    }

    private function lacksActivityScenario(JmhzAttributeProjection $projection): bool
    {
        foreach ($projection->forms() as $form) {
            if ($this->requiresActivityScenario($form)) {
                return true;
            }
        }

        return false;
    }

    private function activityScenarioUnknown(): JmhzControlVerdict
    {
        return JmhzControlVerdict::notEvaluable(
            JmhzAttributeProjection::PART_FORM,
            'Větev formuláře součásti není v matici datových scénářů, takže'
                . ' nelze rozhodnout, jestli § 5a na tuhle součást dopadá.',
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function assessmentBaseHasComponent(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, function (JmhzAttributeScope $form): ?string {
            if ($this->outsideParagraph5Scenario($form)) {
                return null;
            }
            $base = $form->integer('10477');
            if ($base === null || $base === 0) {
                return null;
            }
            foreach (['10478', '10479', '10480'] as $part) {
                if ($form->has($part)) {
                    return null;
                }
            }

            return 'Nenulový vyměřovací základ zaměstnance neuvádí, ze které složky'
                . ' se pojistné odvádí.';
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function orchardDiscountOnlyOnDpp(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            if ($form->boolean('10546') !== true) {
                return null;
            }
            $activity = $form->value('10239');
            if ($activity === null) {
                return null;
            }
            // Dohody o provedení práce mají v číselníku druhů činnosti kódy
            // T až ZC; sleva pro ovocnářství se jinam nevztahuje.
            if (!in_array(
                $activity,
                ['T', 'U', 'V', 'W', 'X', 'Y', 'Z', 'ZA', 'ZB', 'ZC'],
                true,
            )) {
                return "Sleva pro ovocnářství se vztahuje jen na dohody o provedení"
                    . " práce; druh činnosti je {$activity}.";
            }

            return null;
        });
    }

    // --- druh činnosti ----------------------------------------------------

    /**
     * Typy formuláře součásti podle druhu činnosti (10239) tak, jak je
     * vyjmenovává kontrola 343 katalogu 1.4.2.10 (body 1, 2, 3, 5, 6 a 7).
     * Klíčem je lokální jméno elementu, který `xs:choice` součásti zvolil
     * (`formBezPriznaku.xsd` → `bezPriznaku`).
     *
     * Týž koncept drží resolver scénáře (`JmhzScenarioSelectorResolver`), který
     * podle 10239 a 10502 formulář vybírá PŘED serializací. Vědomě se nesdílí:
     * kontrola má volbu resolveru ověřit, ne ji zopakovat z téže tabulky, jinak
     * by společná chyba prošla oběma. Rozejít se ale nesmí — hlídá to
     * `JmhzScenario1ControlEvaluatorActivityTest`.
     */
    private const ACTIVITY_FORM_TYPES = [
        'bezPriznaku' => [
            '15', '16',
            'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J',
            'T', 'U', 'V', 'W', 'X', 'Y', 'Z', 'ZA', 'ZB', 'ZC',
        ],
        'pestoun' => ['M'],
        'cinnostKS' => ['K', 'N', 'O', 'P', 'Q', 'R', 'S'],
        'ozpTpp' => ['10'],
        'jinyPrijem' => ['11', '13', '14'],
        'mezinarodniPronajemSily' => ['12'],
    ];

    /**
     * Formuláře, mezi kterými u činností 1 až 9 volí bližší určení
     * pracovněprávního vztahu (10502): „žádné", „výkon trestu", „pracovní
     * vztah specifické skupiny" (body 1, 4 a 3 kontroly 343).
     */
    private const RELATIONSHIP_DETAIL_FORM_TYPES = ['bezPriznaku', 'vezen', 'cinnostKS'];

    private const DEFERRED_INCOME_FORM_TYPE = 'odlozenyPrijem';

    /**
     * Typy formuláře, které kontrola 343 druhu činnosti připouští. Odložený
     * příjem smějí podle bodu 8 podávat všechny skupiny kromě činnosti 10.
     * Kód mimo číselník nemá žádný.
     *
     * @return list<string>
     */
    public static function formTypesForActivity(string $activity): array
    {
        $types = preg_match('/^[1-9]$/D', $activity) === 1
            ? self::RELATIONSHIP_DETAIL_FORM_TYPES
            : [];
        foreach (self::ACTIVITY_FORM_TYPES as $type => $activities) {
            if (in_array($activity, $activities, true)) {
                $types[] = $type;
            }
        }
        if ($types !== [] && $activity !== '10') {
            $types[] = self::DEFERRED_INCOME_FORM_TYPE;
        }

        return $types;
    }

    /**
     * Kontrola 155 — druh činnosti (10239) musí být z číselníku `druh_cinnosti`.
     *
     * Podání ho nese jen v jmenné větvi `identifikaceType`, tedy u zaměstnance
     * bez OIČ a ID PPV. Ve větvi OIČ + ID PPV ho ČSSZ bere z registrace
     * a kontrola tu nemá co číst.
     *
     * @return list<JmhzControlVerdict>
     */
    private function activityFromCodebook(JmhzAttributeProjection $projection): array
    {
        if (!$projection->has('10239')) {
            return [JmhzControlVerdict::notApplicable(
                JmhzAttributeProjection::PART_FORM,
                'Žádná součást nevykazuje druh činnosti (10239).',
            )];
        }

        return $this->againstCodebook(
            $projection,
            fn (JmhzAttributeProjection $p): array => $this->checkActivityFromCodebook($p),
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function checkActivityFromCodebook(JmhzAttributeProjection $projection): array
    {
        $catalog = $this->codebooks;
        if ($catalog === null) {
            return [JmhzControlVerdict::unverifiable(
                JmhzAttributeProjection::PART_FORM,
                'Číselník druhů činnosti není k dispozici.',
            )];
        }

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($catalog): ?string {
                $activity = $form->value('10239');
                if ($activity === null) {
                    return null;
                }
                try {
                    $catalog->requireValue('druh_cinnosti', $activity);
                } catch (JmhzCodebookValueException | JmhzCodebookUnavailableException $exception) {
                    return $exception->getMessage();
                }

                return null;
            },
        );
    }

    /**
     * Kontrola 343 — typ formuláře součásti musí odpovídat druhu činnosti
     * (10239); formulář odloženého příjmu navíc musí mít vyplněný typ (10548).
     *
     * U činností 1 až 9 volí mezi `bezPriznaku`, `vezen` a `cinnostKS` bližší
     * určení pracovněprávního vztahu (10502). Slovník 1.4.1.6 ho mapuje jen do
     * registrace (REGZEC), do měsíčního hlášení ne, takže se z podání přečíst
     * nedá: formulář mimo tuhle trojici je vada, volba uvnitř ní je
     * `NotEvaluable`. Před serializací ji vynucuje resolver scénáře, proti
     * registraci ji ověří cJMHZ.
     *
     * @return list<JmhzControlVerdict>
     */
    private function formTypeMatchesActivity(JmhzAttributeProjection $projection): array
    {
        $verdicts = [];
        $undecided = 0;
        $evaluated = 0;
        foreach ($projection->forms() as $form) {
            $activity = $form->value('10239');
            $bodies = $form->bodies();
            // Součást bez formuláře nebo s více formuláři hlásí kontrola 303.
            if ($activity === null || count($bodies) !== 1) {
                continue;
            }
            ++$evaluated;
            $body = $bodies[0];
            if (!in_array($body, self::formTypesForActivity($activity), true)) {
                $verdicts[] = JmhzControlVerdict::failed(
                    JmhzAttributeProjection::PART_FORM,
                    $form->ordinal,
                    "Formulář {$body} neodpovídá druhu činnosti {$activity}.",
                );
                continue;
            }
            if ($body === self::DEFERRED_INCOME_FORM_TYPE) {
                if (($form->value('10548') ?? '') === '') {
                    $verdicts[] = JmhzControlVerdict::failed(
                        JmhzAttributeProjection::PART_FORM,
                        $form->ordinal,
                        'Formulář odloženého příjmu nemá vyplněný typ odloženého příjmu (10548).',
                    );
                }
                continue;
            }
            if (preg_match('/^[1-9]$/D', $activity) === 1) {
                ++$undecided;
            }
        }
        if ($undecided > 0) {
            $verdicts[] = JmhzControlVerdict::notEvaluable(
                JmhzAttributeProjection::PART_FORM,
                'U druhu činnosti 1 až 9 rozhoduje o typu formuláře bližší určení'
                    . ' pracovněprávního vztahu (10502), které měsíční hlášení nenese;'
                    . ' ověří ho cJMHZ proti registraci.',
            );
        }
        if ($verdicts !== []) {
            return $verdicts;
        }

        return $evaluated === 0
            ? [JmhzControlVerdict::notApplicable(
                JmhzAttributeProjection::PART_FORM,
                'Žádná součást nevykazuje druh činnosti (10239).',
            )]
            : [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_FORM)];
    }

    // --- kód ELDP ---------------------------------------------------------

    /** @return list<JmhzControlVerdict> */
    private function checkEldpCodeFromCodebook(JmhzAttributeProjection $projection): array
    {
        $catalog = $this->codebooks;
        if ($catalog === null) {
            return [JmhzControlVerdict::unverifiable(
                JmhzAttributeProjection::PART_FORM,
                'Číselník kódů ELDP není k dispozici.',
            )];
        }

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($catalog): ?string {
                foreach ($form->all('10240') as $occurrence) {
                    try {
                        $catalog->requireValue('kod_eldp', $occurrence->value);
                    } catch (JmhzCodebookValueException | JmhzCodebookUnavailableException $exception) {
                        return $exception->getMessage();
                    }
                }

                return null;
            },
        );
    }

    /** @return list<JmhzControlVerdict> */
    private function eldpCodeMatchesActivity(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $activity = $form->value('10239');
            if ($activity === null) {
                return null;
            }
            foreach ($form->all('10240') as $occurrence) {
                if (self::eldpPosition($occurrence->value, 1) !== $activity) {
                    return "První pozice kódu ELDP {$occurrence->value} neodpovídá"
                        . " druhu činnosti {$activity}.";
                }
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function eldpCodeRequiredWithDays(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            foreach ($form->groupedBy(['10356', '10240'], self::ELDP_SECTION_DEPTH) as $section) {
                $days = $section['10356'] ?? null;
                if ($days === null || (int) $days <= 0) {
                    continue;
                }
                if (($section['10240'] ?? null) === null) {
                    return 'Započtené dny důchodového pojištění vyžadují uvedený kód ELDP.';
                }
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function eldpDetailEmptyWithoutCode(JmhzAttributeProjection $projection): array
    {
        $detail = [
            '10241', '10242', '10245', '10357', '10358', '10359', '10360',
            '10362', '10536', '10375', '10462', '10463', '10464', '10465',
            '10466', '10468', '10469',
        ];

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($detail): ?string {
                foreach ($form->groupedBy([...$detail, '10240'], self::ELDP_SECTION_DEPTH) as $section) {
                    if (($section['10240'] ?? null) !== null) {
                        continue;
                    }
                    foreach ($detail as $attributeId) {
                        if (($section[$attributeId] ?? null) !== null) {
                            return "Bez kódu ELDP nesmí být vyplněn atribut {$attributeId}.";
                        }
                    }
                }

                return null;
            },
        );
    }

    /**
     * Započtené dny podle druhé pozice kódu ELDP. Interval se počítá včetně
     * krajních dnů — ze stejného důvodu jako u kontroly 134.
     *
     * @return list<JmhzControlVerdict>
     */
    private function insuranceDaysAgainstEldpCode(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $span = self::intervalDays($form->value('10354'), $form->value('10355'));
            foreach (
                $form->groupedBy(['10240', '10356', '10375'], self::ELDP_SECTION_DEPTH)
                as $section
            ) {
                $code = $section['10240'] ?? null;
                $days = $section['10356'] ?? null;
                if ($code === null || $days === null) {
                    continue;
                }
                $second = self::eldpPosition($code, 2);
                $third = self::eldpPosition($code, 3);
                if ($second === 'P' && (int) $days !== 0) {
                    return "Kód ELDP {$code} vyžaduje nulové započtené dny, uvedeno {$days}.";
                }
                if ($second === 'V' && $span !== null && (int) $days > $span) {
                    return "Kód ELDP {$code} připouští nejvýš {$span} započtených dnů,"
                        . " uvedeno {$days}.";
                }
                // Třetí pravidlo katalogu: mimo P a V, s třetí pozicí „T"
                // a uvedenými odečtenými dobami je počet dnů dán přesně.
                $deducted = $section['10375'] ?? null;
                if ($second !== 'P' && $second !== 'V' && $third === 'T'
                    && $deducted !== null && $span !== null
                ) {
                    $expected = $span - (int) $deducted;
                    if ((int) $days !== $expected) {
                        return "Kód ELDP {$code} vyžaduje započtené dny rovné intervalu"
                            . " zmenšenému o odečtené doby ({$expected}), uvedeno {$days}.";
                    }
                }
            }

            return null;
        });
    }

    /**
     * Kontrola 59 — vyměřovací základ ELDP sekce (10245) podle kódu a dob.
     *
     * 1. Druhá pozice kódu P: základ musí být uveden.
     * 2. Započtené dny rovné vyloučeným dobám (10356 = 10357) mimo D: základ 0.
     * 3. Dovršení důchodového věku uvnitř téhož druhu činnosti: sekce D se
     *    započtenými dny a sekce téže činnosti, která na ni bezprostředně
     *    navazuje (10242 + 1 den = 10241 sekce D), nese základ 0 — celý základ
     *    měsíce patří sekci D.
     * 4. D, nula započtených dnů a odečtené doby rovné vyloučeným: základ 0.
     * 5. Druhá pozice mimo D a P a nula započtených dnů: základ 0. Katalog
     *    píše „≠ D nebo ≠ P", což by doslova platilo vždy a u P by zakázalo
     *    základ, který pravidlo 1 vyžaduje; čte se proto jako „ani D, ani P".
     *
     * Pravidla 2 až 5 předepisují hodnotu uvedeného základu. Sekce bez kódu se
     * neposuzuje — základ v ní zakazuje kontrola 307 — a neuvedený základ hlídá
     * jen pravidlo 1, které jako jediné mluví o tom, že „musí být uveden".
     *
     * @return list<JmhzControlVerdict>
     */
    private function eldpAssessmentBaseConditions(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $sections = $form->groupedBy(
                ['10240', '10241', '10242', '10245', '10356', '10357', '10375'],
                self::ELDP_SECTION_DEPTH,
            );
            $number = static fn (array $section, string $attributeId): ?int
                => isset($section[$attributeId]) ? (int) $section[$attributeId] : null;
            foreach ($sections as $section) {
                $code = $section['10240'] ?? null;
                if ($code === null) {
                    continue;
                }
                $second = self::eldpPosition($code, 2);
                $base = $number($section, '10245');
                $days = $number($section, '10356');
                $excluded = $number($section, '10357');
                $deducted = $number($section, '10375');
                $nonZeroBase = $base !== null && $base !== 0;
                if ($second === 'P' && $base === null) {
                    return "Kód ELDP {$code} vyžaduje uvedený vyměřovací základ (1. část kontroly).";
                }
                if ($second !== 'D' && $nonZeroBase
                    && $days !== null && $excluded !== null && $days === $excluded
                ) {
                    return "Kód ELDP {$code} má započtené dny rovné vyloučeným dobám,"
                        . " vyměřovací základ proto musí být 0, uvedeno {$base} (2. část kontroly).";
                }
                if ($second === 'D' && $nonZeroBase && $days === 0
                    && $deducted !== null && $excluded !== null && $deducted === $excluded
                ) {
                    return "Kód ELDP {$code} bez započtených dnů s odečtenými dobami rovnými"
                        . " vyloučeným vyžaduje vyměřovací základ 0, uvedeno {$base} (4. část kontroly).";
                }
                if ($second !== 'D' && $second !== 'P' && $nonZeroBase && $days === 0) {
                    return "Kód ELDP {$code} bez započtených dnů vyžaduje vyměřovací základ 0,"
                        . " uvedeno {$base} (5. část kontroly).";
                }
                if ($second !== 'D' || $days === null || $days === 0) {
                    continue;
                }
                $pensionFrom = self::calendarDay($section['10241'] ?? null);
                foreach ($sections as $preceding) {
                    $precedingCode = $preceding['10240'] ?? null;
                    $precedingTo = self::calendarDay($preceding['10242'] ?? null);
                    $precedingBase = $number($preceding, '10245');
                    if ($precedingCode === null
                        || self::eldpPosition($precedingCode, 2) === 'D'
                        || self::eldpPosition($precedingCode, 1) !== self::eldpPosition($code, 1)
                        || $pensionFrom === null || $precedingTo === null
                        || $precedingTo->modify('+1 day') != $pensionFrom
                        || $precedingBase === null || $precedingBase === 0
                    ) {
                        continue;
                    }

                    return "Doba pojištění před dovršením důchodového věku (kód {$precedingCode})"
                        . " navazuje na sekci {$code}, její vyměřovací základ proto musí být 0,"
                        . " uvedeno {$precedingBase} (3. část kontroly).";
                }
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function insuranceDaysAgainstDeductedTime(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $span = self::intervalDays($form->value('10354'), $form->value('10355'));
            if ($span === null) {
                return null;
            }
            $smallScale = $form->value('10243') === 'A';
            foreach ($form->groupedBy(['10240', '10356', '10375'], self::ELDP_SECTION_DEPTH) as $section) {
                $code = $section['10240'] ?? null;
                $days = $section['10356'] ?? null;
                $deducted = $section['10375'] ?? null;
                if ($code === null || $days === null || $deducted === null) {
                    continue;
                }
                $second = self::eldpPosition($code, 2);
                $third = self::eldpPosition($code, 3);
                $first = self::eldpPosition($code, 1);
                if ($second === 'P' || $second === 'V' || $third === 'T') {
                    continue;
                }
                if (!$smallScale
                    && !in_array($first, ['T', 'U', 'V', 'W', 'X', 'Y', 'Z'], true)
                ) {
                    continue;
                }
                $expected = $span - (int) $deducted;
                if ((int) $days !== $expected) {
                    return "Započtené dny {$days} neodpovídají intervalu zmenšenému"
                        . " o odečtené doby ({$expected}).";
                }
            }

            return null;
        });
    }

    // --- pomocné ----------------------------------------------------------

    /**
     * Kontroly, jejichž předpoklad v podání nenastal. Fail-closed: jakmile se
     * rozhodný atribut nebo typ podání objeví, vrací se `null` a kontrola
     * propadne do neimplementovaných, tedy do viditelné mezery v pokrytí.
     */
    private function outOfProfile(
        int $controlId,
        JmhzAttributeProjection $projection,
    ): ?JmhzControlVerdict {
        $rule = self::OUT_OF_PROFILE[$controlId] ?? null;
        if ($rule === null) {
            return null;
        }
        foreach ($rule['absent'] as $attributeId) {
            if ($projection->has($attributeId)) {
                return null;
            }
        }
        if ($rule['not_type'] !== []) {
            $type = $projection->submission()->value('10007');
            if ($type === null || in_array($type, $rule['not_type'], true)) {
                return null;
            }
        }

        return JmhzControlVerdict::notApplicable(
            JmhzAttributeProjection::PART_SUBMISSION,
            $rule['reason'],
        );
    }

    /**
     * „Je-li X nula, nesmí být vyplněné Y."
     *
     * „Vyplněný" je pro ČSSZ samotná přítomnost elementu, ne až nenulová
     * hodnota — týž výklad, který u kontroly 244 potvrdil protokol k hlášení
     * za 08/2026 (nulový `form:danBonus` odmítnut chybou 40244). Dřívější
     * odchylka „vykázaná nula hodnotou není" tuhle třídu chyb propouštěla,
     * takže brána svítila zeleně a podání padalo až v DIS.
     *
     * @param list<string> $dependents
     * @return list<JmhzControlVerdict>
     */
    /**
     * Kontrola 258 (katalog MH 1.4.2.10, nepropustná): „Pokud jsou Provedeny
     * srážky ze mzdy nebo platu určené k uspokojení plnění zaměstnavatele
     * (10349) = ANO, pak musí být uvedena alespoň jedna hodnota z: 10350,
     * 10351, 10352, 10353."
     *
     * @return list<JmhzControlVerdict>
     */
    private function employerDeductionAmountsWhenFlagged(JmhzAttributeProjection $projection): array
    {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form): ?string {
                if ($form->boolean('10349') !== true) {
                    return null;
                }
                foreach (['10350', '10351', '10352', '10353'] as $attributeId) {
                    if ($form->has($attributeId)) {
                        return null;
                    }
                }

                return 'Atribut 10349 (srážky ve prospěch zaměstnavatele) je ANO, ale žádná'
                    . ' z částek 10350 až 10353 není uvedena.';
            },
        );
    }

    private function emptyWhenZero(
        JmhzAttributeProjection $projection,
        string $triggerId,
        array $dependents,
    ): array {
        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($triggerId, $dependents): ?string {
                $trigger = $form->scaled($triggerId);
                if ($trigger === null || $trigger[0] !== 0) {
                    return null;
                }
                foreach ($dependents as $attributeId) {
                    if ($form->has($attributeId)) {
                        return "Atribut {$triggerId} je nula, ale {$attributeId}"
                            . ' je vyplněný.';
                    }
                }

                return null;
            },
        );
    }

    /**
     * Pozice kódu ELDP. Kód je tří- až čtyřznakový: první pozice je druh
     * činnosti o jednom nebo dvou znacích (`1`, `ZC`), druhá a třetí jsou
     * vždy jednoznakové. Počítá se proto od konce.
     */
    private static function eldpPosition(string $code, int $position): string
    {
        $length = strlen($code);
        if ($length < 3) {
            return '';
        }

        return match ($position) {
            1 => substr($code, 0, $length - 2),
            2 => $code[$length - 2],
            3 => $code[$length - 1],
            default => '',
        };
    }

    /** Počet dnů intervalu včetně krajních dnů. */
    private static function intervalDays(?string $from, ?string $to): ?int
    {
        $start = self::calendarDay($from);
        $end = self::calendarDay($to);
        if ($start === null || $end === null) {
            return null;
        }

        return (int) $start->diff($end)->format('%r%a') + 1;
    }

    /**
     * Kalendářní den z textu. `createFromFormat` přetečené datum nezamítne —
     * `2026-02-30` tiše vrátí 2. březen, takže by kontrola počítala interval
     * z data, které v podání není. Výsledek se proto porovnává zpět se vstupem.
     */
    private static function calendarDay(?string $value): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        $parsed = \DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $value,
            new \DateTimeZone('UTC'),
        );

        return $parsed instanceof \DateTimeImmutable && $parsed->format('Y-m-d') === $value
            ? $parsed
            : null;
    }

    /** Datum vyplnění podání (10005) jako kalendářní den. */
    private function filledOn(JmhzAttributeProjection $projection): ?string
    {
        $value = $projection->submission()->value('10005');
        if ($value === null || strlen($value) < 10) {
            return null;
        }

        return substr($value, 0, 10);
    }

    private function daysInReportedMonth(JmhzAttributeProjection $projection): ?int
    {
        $period = $this->period($projection);
        if ($period === null) {
            return null;
        }
        [$year, $month] = $period;
        if ($month < 1 || $month > 12) {
            return null;
        }
        $first = \DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            sprintf('%04d-%02d-01', $year, $month),
            new \DateTimeZone('UTC'),
        );

        return $first instanceof \DateTimeImmutable ? (int) $first->format('t') : null;
    }


    /**
     * Projde všechny součásti podání. Nález se váže na konkrétní součást,
     * splnění se hlásí jednou souhrnně — u patnácti set formulářů by jinak
     * protokol utopil skutečné vady v tisících zelených řádků.
     *
     * Součást se počítá za vyhodnocenou jen tehdy, když kontrola opravdu
     * přečetla aspoň jeden vykázaný atribut. Bez toho by se za splněnou vydala
     * i kontrola, jejíž první podmínka se opírá o nevykázaný údaj a která proto
     * skončí dřív, než se k čemukoli dostane — „prošlo" a „nebylo co číst" jsou
     * dvě různé odpovědi a jen jedna z nich smí uklidnit uživatele.
     *
     * @param callable(JmhzAttributeScope):?string $check
     * @return list<JmhzControlVerdict>
     */
    private function perForm(JmhzAttributeProjection $projection, callable $check): array
    {
        $verdicts = [];
        $evaluated = 0;
        foreach ($projection->forms() as $form) {
            $form->resetReadCount();
            $message = $check($form);
            if ($form->readCount() === 0) {
                continue;
            }
            ++$evaluated;
            if ($message !== null) {
                $verdicts[] = JmhzControlVerdict::failed(
                    JmhzAttributeProjection::PART_FORM,
                    $form->ordinal,
                    $message,
                );
            }
        }
        if ($evaluated === 0) {
            return [JmhzControlVerdict::notApplicable(
                JmhzAttributeProjection::PART_FORM,
                'Žádná součást nevykazuje údaje, na kterých kontrola stojí.',
            )];
        }

        return $verdicts === []
            ? [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_FORM)]
            : $verdicts;
    }

    // --- verze 2027 (katalog 1.5.0.5) ------------------------------------

    /**
     * Kontroly, které katalog 1.5.0.5 přidal nebo věcně změnil. `null` znamená,
     * že kontrola ve verzi 2027 platí beze změny a vyhodnotí ji společná větev.
     * Věcné změny proti 1.4.2.12 jsou u každé metody; změny jen v textu,
     * názvu nebo legendě atributů se tu neopakují.
     *
     * @return list<JmhzControlVerdict>|null
     */
    private function evaluate2027(
        int $controlId,
        JmhzAttributeProjection $projection,
        JmhzControlContext $context,
    ): ?array
    {
        return match ($controlId) {
            78 => $this->annualSettlementSum2027($projection),
            79 => $this->annualSettlementResultRequired2027($projection),
            193 => $this->onlyInMonth2027(
                $projection,
                1,
                ['10313', '10317', '10316', '10318', '10311', '10312', '10577'],
                'lednovém',
            ),
            194 => $this->employerYearData2027($projection),
            244 => $this->noCreditsWithoutDeclaration2027($projection),
            248 => $this->summaryDataOnlyOnPrimary2027($projection),
            283 => $this->emptyWhenZero($projection, '10286', ['10289', '10417', '10308', '10309']),
            304 => $this->taxIncomeSplit2027($projection),
            369 => $this->eldpCodeDetailsRequired2027($projection),
            347 => $this->deferredIncomePeriodsUnique2027($projection),
            350 => $this->deferredIncomePeriodsFromJmhzStart2027($projection),
            351 => $this->deferredIncomePeriodsByType2027($projection),
            362 => $this->deferredIncomeSingleEldpPeriod2027($projection),
            363 => $this->deferredIncomeAfterTerminationHasNoDays2027($projection),
            366 => $this->studentCreditEligibility2027($projection),
            370 => $this->savingsContributionWithinLimit2027($projection, $context),
            378 => $this->bonusTopUpWithoutChildCredit2027($projection),
            379 => $this->monthlyCreditLimits2027($projection),
            383 => $this->annualSettlementTopUpMinimum2027($projection),
            384 => $this->withheldTaxTotal2027($projection),
            385 => $this->workplaceAddress2027($projection),
            387 => $this->riskCategoriesUnique2027($projection),
            388 => $this->stateAttorneyDetails2027($projection),
            389 => $this->collectiveAgreementTypes($projection, checkCombination: true),
            390 => $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
                if ($form->boolean('10419') === true && !$form->has('10575')) {
                    return 'U podepsaného prohlášení poplatníka chybí datum podpisu (10575).';
                }

                return null;
            }),
            default => null,
        };
    }

    /** Typy odloženého příjmu (10548) bez měsíce odloženého příjmu: po skončení, výsledek ročního zúčtování a jejich součet. */
    private const DEFERRED_WITHOUT_PERIOD_2027 = ['1', '4', '5'];

    /** Typy odloženého příjmu s měsícem odloženého příjmu (náhrady mzdy při neplatném skončení). */
    private const DEFERRED_WITH_PERIOD_2027 = ['2', '3', '6'];

    /** Typy „příjem po skončení" a „příjem po skončení + roční zúčtování" (kontrola 363). */
    private const DEFERRED_AFTER_TERMINATION_2027 = ['1', '5'];

    /**
     * Kontrola 78 ve verzi 2027: výjimka pro mezinárodní pronájem pracovní
     * síly (10239 = 12) z katalogu vypadla, součet platí pro každý formulář.
     *
     * @return list<JmhzControlVerdict>
     */
    private function annualSettlementSum2027(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $total = $form->integer('10321');
            $tax = $form->integer('10322');
            $bonus = $form->integer('10323');
            if ($total === null && $tax === null && $bonus === null) {
                return null;
            }
            if ($total === null || $tax === null || $bonus === null) {
                return 'Výsledek ročního zúčtování 10321–10323 není úplný.';
            }

            return $total === $tax + $bonus
                ? null
                : "Výsledek 10321 = {$total} není součtem 10322 + 10323 ({$tax} + {$bonus}).";
        });
    }

    /**
     * Kontrola 79 ve verzi 2027: provedené roční zúčtování vyžaduje 10321,
     * 10322, 10323, 10420 a 10454 u každého formuláře; zvláštní pravidlo pro
     * scénář 12 katalog 1.5.0.5 vypustil.
     *
     * @return list<JmhzControlVerdict>
     */
    private function annualSettlementResultRequired2027(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            if ($form->boolean('10320') !== true) {
                return null;
            }
            foreach (['10321', '10322', '10323', '10420', '10454'] as $attributeId) {
                if (!$form->has($attributeId)) {
                    return "Pro provedené roční zúčtování chybí atribut {$attributeId}.";
                }
            }

            return null;
        });
    }

    private function employerYearData2027(JmhzAttributeProjection $projection): array
    {
        $summary = $projection->summary();
        $ozp = ['10452', '10038', '10039'];
        if ($projection->submission()->integer('10010') === 12 && $summary->attributeIds() !== []) {
            $required = ['10220'];
            if (array_filter($ozp, $summary->has(...)) !== []) {
                $required = [...$required, ...$ozp];
            }
            foreach ($required as $id) {
                if (!$summary->has($id)) {
                    return [JmhzControlVerdict::failed(
                        JmhzAttributeProjection::PART_SUMMARY,
                        null,
                        "V prosincovém hlášení chybí roční údaj zaměstnavatele ({$id}).",
                    )];
                }
            }
        }

        return $this->onlyInMonth2027($projection, 12, [...$ozp, '10220'], 'prosincovém');
    }

    /**
     * Kontroly 193 a 194 ve verzi 2027: k lednovým atributům přibyl úhrn
     * vyplacených měsíčních bonusů (10577), z prosincových vypadl typ
     * kolektivní smlouvy (10214), který se nově vykazuje každý měsíc.
     *
     * @param list<string> $attributeIds
     * @return list<JmhzControlVerdict>
     */
    private function onlyInMonth2027(
        JmhzAttributeProjection $projection,
        int $allowedMonth,
        array $attributeIds,
        string $label,
    ): array {
        $month = $projection->submission()->integer('10010');
        $present = array_values(array_filter(
            $attributeIds,
            static fn (string $id): bool => $projection->has($id),
        ));
        if ($present === []) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUBMISSION)];
        }
        if ($month === null || $month === $allowedMonth) {
            return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUBMISSION)];
        }

        return [JmhzControlVerdict::failed(
            JmhzAttributeProjection::PART_SUBMISSION,
            null,
            "Atribut {$present[0]} smí být uveden jen v {$label} podání.",
        )];
    }

    /**
     * Kontrola 244 ve verzi 2027: bez podepsaného prohlášení nesmí být
     * vyplněn ani nový datum podpisu prohlášení (10575).
     *
     * @return list<JmhzControlVerdict>
     */
    private function noCreditsWithoutDeclaration2027(JmhzAttributeProjection $projection): array
    {
        $forbidden = [
            '10299', '10300', '10301', '10302', '10303', '10453', '10431',
            '10432', '10433', '10434', '10435', '10436', '10437', '10438',
            '10439', '10440', '10304', '10306', '10575', '10565', '10566',
        ];

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($forbidden): ?string {
                if ($form->boolean('10419') !== false) {
                    return null;
                }
                foreach ($forbidden as $attributeId) {
                    if ($form->has($attributeId)) {
                        return 'Bez podepsaného prohlášení poplatníka nesmí být'
                            . " uplatněna sleva ani zvýhodnění ({$attributeId}).";
                    }
                }

                return null;
            },
        );
    }

    /**
     * Kontrola 248 ve verzi 2027: souhrnná data zaměstnance podle katalogu
     * 1.5.0.5. Zrušené atributy (10292 až 10296, 10310, 10347, 10416, 10418)
     * vypadly, přibyly 10565, 10566, 10570, 10571, 10575, 10577, 10579 a 10589.
     *
     * @return list<JmhzControlVerdict>
     */
    private function summaryDataOnlyOnPrimary2027(JmhzAttributeProjection $projection): array
    {
        $summaryAttributes = [
            '10286', '10289', '10417', '10419', '10297', '10298', '10299',
            '10300', '10301', '10302', '10303', '10453', '10431', '10432',
            '10433', '10434', '10435', '10436', '10437', '10438', '10439',
            '10440', '10304', '10305', '10306', '10307', '10308', '10309',
            '10313', '10317', '10316', '10318', '10311', '10312',
            '10319', '10320', '10321', '10322', '10323', '10420', '10421',
            '10422', '10423', '10424', '10425', '10426', '10430', '10539',
            '10540', '10541', '10542', '10454', '10455', '10441', '10442',
            '10443', '10444', '10445', '10446', '10447', '10448', '10449',
            '10450', '10451', '10344', '10116', '10348', '10349',
            '10350', '10351', '10352', '10353', '10482', '10371',
            '10565', '10566', '10570', '10571', '10575', '10577', '10579', '10589',
        ];

        return $this->perForm(
            $projection,
            static function (JmhzAttributeScope $form) use ($summaryAttributes): ?string {
                if ($form->boolean('10495') !== false) {
                    return null;
                }
                foreach ($summaryAttributes as $attributeId) {
                    if ($form->has($attributeId)) {
                        return 'Souhrnná data zaměstnance patří jen k primárnímu'
                            . " pracovněprávnímu vztahu; vykázán atribut {$attributeId}.";
                    }
                }

                return null;
            },
        );
    }

    /**
     * Kontrola 304 ve verzi 2027: příjem pro zálohu (10535) a příjem podle
     * § 6 odst. 4 ZDP (10555) se uvádějí oba a kladný smí být nejvýš jeden.
     *
     * @return list<JmhzControlVerdict>
     */
    private function taxIncomeSplit2027(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $advance = $form->integer('10535');
            $separate = $form->integer('10555');
            if ($advance === null && $separate === null) {
                return null;
            }
            if ($advance === null || $separate === null) {
                return 'Příjem pro výpočet zálohy (10535) a příjem podle § 6 odst. 4'
                    . ' ZDP (10555) musí být uvedeny oba.';
            }
            if ($advance > 0 && $separate > 0) {
                return 'Příjem pro výpočet zálohy (10535) a příjem podle § 6 odst. 4'
                    . ' ZDP (10555) nesmí být kladné zároveň.';
            }

            return null;
        });
    }

    /**
     * Kontrola 369 ve verzi 2027: s kódem ELDP musí být uvedena platnost od
     * a do i vyměřovací základ (10245).
     *
     * @return list<JmhzControlVerdict>
     */
    private function eldpCodeDetailsRequired2027(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            foreach ($form->groupedBy(['10240', '10241', '10242', '10245'], self::ELDP_SECTION_DEPTH) as $section) {
                $code = $section['10240'] ?? null;
                if ($code === null) {
                    continue;
                }
                $missing = array_values(array_filter(
                    ['10241', '10242', '10245'],
                    static fn (string $id): bool => ($section[$id] ?? '') === '',
                ));
                if ($missing !== []) {
                    return "Kód ELDP {$code} nemá vyplněno " . implode(', ', $missing) . '.';
                }
            }

            return null;
        });
    }

    /**
     * Měsíce odloženého příjmu (10537, 10538) jedné součásti, po obdobích ELDP.
     *
     * @return list<array{month:?string,year:?string}>
     */
    private static function deferredIncomePeriods(JmhzAttributeScope $form, bool $includeUndated = false): array
    {
        $periods = [];
        $attributes = $includeUndated ? ['10537', '10538', '10356'] : ['10537', '10538'];
        foreach ($form->scopesByAncestor('obdobi', $attributes) as $scope) {
            $periods[] = ['month' => $scope->value('10537'), 'year' => $scope->value('10538')];
        }

        return $periods;
    }

    /** @return list<JmhzControlVerdict> */
    private function deferredIncomePeriodsUnique2027(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $seen = [];
            foreach (self::deferredIncomePeriods($form) as $period) {
                if ($period['month'] === null || $period['year'] === null) {
                    continue;
                }
                $key = sprintf('%04d-%02d', (int) $period['year'], (int) $period['month']);
                if (isset($seen[$key])) {
                    return "Měsíc odloženého příjmu {$key} je v sekci ELDP uveden víckrát.";
                }
                $seen[$key] = true;
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function deferredIncomePeriodsFromJmhzStart2027(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            foreach (self::deferredIncomePeriods($form) as $period) {
                if ($period['month'] === null || $period['year'] === null) {
                    continue;
                }
                if ((int) $period['year'] * 100 + (int) $period['month'] < 202601) {
                    return 'Odložený příjem lze uplatnit jen za období 01/2026 a pozdější,'
                        . " uvedeno {$period['month']}/{$period['year']}.";
                }
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function deferredIncomePeriodsByType2027(JmhzAttributeProjection $projection): array
    {
        $period = $this->period($projection);

        return $this->perForm($projection, static function (JmhzAttributeScope $form) use ($period): ?string {
            $type = $form->value('10548');
            if ($type === null) {
                return null;
            }
            if (in_array($type, self::DEFERRED_WITHOUT_PERIOD_2027, true)) {
                return $form->has('10537') || $form->has('10538')
                    ? "Odložený příjem typu {$type} nesmí uvádět měsíc a rok odloženého příjmu (10537, 10538)."
                    : null;
            }
            if (!in_array($type, self::DEFERRED_WITH_PERIOD_2027, true)) {
                return null;
            }
            $periods = self::deferredIncomePeriods($form, includeUndated: true);
            if ($periods === []) {
                return "Odložený příjem typu {$type} musí uvádět měsíc a rok odloženého příjmu (10537, 10538).";
            }
            foreach ($periods as $item) {
                if ($item['month'] === null || $item['year'] === null) {
                    return "Odložený příjem typu {$type} musí uvádět měsíc i rok odloženého příjmu.";
                }
                if ($period !== null
                    && (int) $item['year'] * 100 + (int) $item['month'] >= $period[0] * 100 + $period[1]
                ) {
                    return "Měsíc odloženého příjmu {$item['month']}/{$item['year']} musí předcházet"
                        . ' rozhodnému období.';
                }
            }

            return null;
        });
    }

    /**
     * Kontrola 362: u typů 1, 4 a 5 je ELDP blok právě jeden. Bloky se
     * rozlišují podle obdobi ELDP (`eldpObdobi.obdobi[n]`), ve kterém leží.
     *
     * @return list<JmhzControlVerdict>
     */
    private function deferredIncomeSingleEldpPeriod2027(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $type = $form->value('10548');
            if ($type === null || !in_array($type, self::DEFERRED_WITHOUT_PERIOD_2027, true)) {
                return null;
            }
            $blocks = [];
            foreach (['10240', '10241', '10242', '10245', '10356'] as $attributeId) {
                foreach ($form->all($attributeId) as $occurrence) {
                    $key = preg_match('/^(.*?obdobi\[\d+\])/', $occurrence->groupKey, $match) === 1
                        ? $match[1]
                        : (preg_match('/^(.*?eldpSeznam\[\d+\])/', $occurrence->groupKey, $match) === 1
                            ? $match[1]
                            : $occurrence->groupKey);
                    $blocks[$key] = true;
                }
            }

            return count($blocks) === 1
                ? null
                : "Odložený příjem typu {$type} musí mít právě jeden blok ELDP, uvedeno " . count($blocks) . '.';
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function deferredIncomeAfterTerminationHasNoDays2027(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $type = $form->value('10548');
            if ($type === null || !in_array($type, self::DEFERRED_AFTER_TERMINATION_2027, true)) {
                return null;
            }
            foreach ($form->all('10356') as $occurrence) {
                if ((int) $occurrence->value !== 0) {
                    return "Příjem po skončení zaměstnání musí mít nulový počet dnů pojištění, uvedeno {$occurrence->value}.";
                }
            }
            foreach ($form->all('10240') as $occurrence) {
                if (self::eldpPosition($occurrence->value, 2) !== 'P') {
                    return "Příjem po skončení zaměstnání musí mít na druhé pozici kódu ELDP „P\", uvedeno {$occurrence->value}.";
                }
            }

            return null;
        });
    }

    /**
     * Kontrola 366: slevu na studenta (10565) jen s podepsaným prohlášením
     * (10419) a jen do 26 let, v doktorském studiu (10566) do 28 let. Kdo
     * dosáhne věku prvním dnem měsíce, za ten měsíc slevu nemá.
     *
     * @return list<JmhzControlVerdict>
     */
    private function studentCreditEligibility2027(JmhzAttributeProjection $projection): array
    {
        $monthStart = self::calendarDay($this->periodStart($projection));

        return $this->perForm($projection, static function (JmhzAttributeScope $form) use ($monthStart): ?string {
            $credit = $form->integer('10565');
            if ($credit === null || $credit <= 0) {
                return null;
            }
            if ($form->boolean('10419') !== true) {
                return 'Slevu na studenta lze uplatnit jen s podepsaným prohlášením poplatníka (10419).';
            }
            $birthDate = self::calendarDay($form->value('10056'));
            if ($birthDate === null || $monthStart === null) {
                return 'Pro kontrolu věku studenta chybí platné datum narození (10056).';
            }
            $limit = $form->boolean('10566') === true ? 28 : 26;
            if ($birthDate->modify("+{$limit} years") <= $monthStart) {
                return "Student dosáhl {$limit} let nejpozději první den vykazovaného měsíce.";
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function savingsContributionWithinLimit2027(
        JmhzAttributeProjection $projection,
        JmhzControlContext $context,
    ): array {
        $period = $this->periodStart($projection);
        $limit = $this->parameters->integerValue('source_row_25', $period);
        $january = substr($period, 5, 2) === '01';
        $monthly = [];
        $part = JmhzAttributeProjection::PART_FORM;
        foreach ($projection->forms() as $form) {
            $amount = $form->integer('10417');
            if ($amount === null) {
                continue;
            }
            $person = $form->value('10051');
            $key = $person ?? 'form-' . $form->ordinal;
            $monthly[$key] = [
                'amount_czk' => ($monthly[$key]['amount_czk'] ?? 0) + $amount,
                'form_ordinal' => $form->ordinal,
            ];
        }

        if ($monthly === []) {
            return [JmhzControlVerdict::notApplicable($part, 'Žádná součást nevykazuje příspěvek na spoření.')];
        }

        $verdicts = [];
        foreach ($monthly as $key => ['amount_czk' => $amount, 'form_ordinal' => $ordinal]) {
            $prior = $january ? 0 : ($context->priorSavingsMinor[$key] ?? null);
            $exceeded = is_int($prior)
                ? $prior + $amount * 100 > $limit * 100
                : $amount > $limit;
            if ($exceeded) {
                $verdicts[] = JmhzControlVerdict::failed(
                    $part,
                    $ordinal,
                    "Součet osvobozených příspěvků zaměstnavatele na spoření od ledna překračuje roční mez {$limit} Kč.",
                );
            } elseif (!is_int($prior)) {
                $verdicts[] = new JmhzControlVerdict(
                    JmhzControlOutcome::Unverifiable,
                    $part,
                    $ordinal,
                    'Pro kontrolu ročního limitu spoření chybí čerpání za předchozí měsíce. Ověřte OIČ a převzaté stavy zaměstnance.',
                );
            }
        }

        return $verdicts === [] ? [JmhzControlVerdict::passed($part)] : $verdicts;
    }

    /** @return list<JmhzControlVerdict> */
    private function bonusTopUpWithoutChildCredit2027(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            if ($form->boolean('10454') !== false) {
                return null;
            }
            $topUp = $form->integer('10323');
            if ($topUp === null || $topUp === 0) {
                return null;
            }

            return "Bez uplatněného zvýhodnění na děti musí být doplatek daňového bonusu (10323) nulový, uvedeno {$topUp} Kč.";
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function monthlyCreditLimits2027(JmhzAttributeProjection $projection): array
    {
        $onDate = $this->periodStart($projection);
        $limits = [];
        foreach (['10299' => 'source_row_26', '10300' => 'source_row_27', '10301' => 'source_row_28',
            '10302' => 'source_row_29', '10565' => 'source_row_30'] as $attributeId => $parameter
        ) {
            $limits[$attributeId] = $this->parameters->integerValue($parameter, $onDate);
        }

        return $this->perForm($projection, static function (JmhzAttributeScope $form) use ($limits): ?string {
            if ($form->boolean('10579') !== false) {
                return null;
            }
            foreach ($limits as $attributeId => $limit) {
                $amount = $form->integer((string) $attributeId);
                if ($amount !== null && $amount > $limit) {
                    return "Sleva {$attributeId} = {$amount} Kč překračuje měsíční mez {$limit} Kč.";
                }
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function annualSettlementTopUpMinimum2027(JmhzAttributeProjection $projection): array
    {
        $minimum = $this->parameters->integerValue('source_row_31', $this->periodStart($projection));

        return $this->perForm($projection, static function (JmhzAttributeScope $form) use ($minimum): ?string {
            $amount = $form->integer('10321');
            if ($amount === null || $amount === 0 || $amount > $minimum) {
                return null;
            }

            return "Doplatek z ročního zúčtování {$amount} Kč musí být nulový nebo vyšší než {$minimum} Kč.";
        });
    }

    /**
     * Kontrola 384: úhrn sražených záloh v souhrnu (10034) se rovná součtu
     * sražených záloh po slevách (10305) a srážek ze samostatného základu
     * (10309) ze všech součástí podání.
     *
     * @return list<JmhzControlVerdict>
     */
    private function withheldTaxTotal2027(JmhzAttributeProjection $projection): array
    {
        $total = $projection->summary()->integer('10034');
        if ($total === null || $projection->forms() === []) {
            return [JmhzControlVerdict::notApplicable(JmhzAttributeProjection::PART_SUMMARY)];
        }
        $sum = 0;
        foreach ($projection->forms() as $form) {
            $sum += ($form->integer('10305') ?? 0) + ($form->integer('10309') ?? 0);
        }
        if ($total === $sum) {
            return [JmhzControlVerdict::passed(JmhzAttributeProjection::PART_SUMMARY)];
        }

        return [JmhzControlVerdict::failed(
            JmhzAttributeProjection::PART_SUMMARY,
            null,
            "Úhrn sražených záloh 10034 = {$total} Kč neodpovídá součtu 10305 a 10309 ze součástí ({$sum} Kč).",
        )];
    }

    /**
     * Kontrola 385: kód obce „Mimo ČR" (111111) vyžaduje stát a zakazuje
     * adresu v ČR (10550 až 10554); u ostatních kódů obce je povinné číslo
     * popisné (10552) a PSČ (10554).
     *
     * @return list<JmhzControlVerdict>
     */
    private function workplaceAddress2027(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $municipality = $form->value('10230');
            if ($municipality === null) {
                return null;
            }
            if ($municipality === self::MUNICIPALITY_ABROAD_2027) {
                if (!$form->has('10231') || $form->value('10231') === 'CZ') {
                    return 'U místa výkonu práce mimo ČR musí být uveden jiný stát než CZ (10231).';
                }
                foreach (['10550', '10551', '10552', '10553', '10554'] as $attributeId) {
                    if ($form->has($attributeId)) {
                        return "U místa výkonu práce mimo ČR nesmí být uvedena adresa v ČR ({$attributeId}).";
                    }
                }

                return null;
            }
            if ($form->has('10231')) {
                return 'U místa výkonu práce v ČR nesmí být uveden stát (10231).';
            }
            foreach (['10552', '10554'] as $attributeId) {
                if (!$form->has($attributeId)) {
                    return "U místa výkonu práce v ČR chybí atribut {$attributeId}.";
                }
            }

            return null;
        });
    }

    /** @return list<JmhzControlVerdict> */
    private function riskCategoriesUnique2027(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            $seen = [];
            foreach ($form->all('10274') as $occurrence) {
                if (isset($seen[$occurrence->value])) {
                    return "Kategorizace rizika {$occurrence->value} je ve formuláři uvedena víckrát.";
                }
                $seen[$occurrence->value] = true;
            }

            return null;
        });
    }

    /**
     * Kontrola 388 (katalog 1.5.0.5, pokrytí interakce IN43).
     *
     * Státní zástupce (10587 = ANO) musí mít 10265, 10268, 10329 a 10345.
     * Věta „v ostatních případech nesmí být tyto atributy vyplněny" platí jen
     * ve formuláři, který 10587 nese, tedy `cinnostKS` (XSD 1.5.0.4
     * formCinnostKS.xsd, scénář K-S).
     *
     * @return list<JmhzControlVerdict>
     */
    private function stateAttorneyDetails2027(JmhzAttributeProjection $projection): array
    {
        return $this->perForm($projection, static function (JmhzAttributeScope $form): ?string {
            if (!$form->has('10587')) {
                return null;
            }
            if ($form->boolean('10587') === true) {
                foreach (['10265', '10268', '10329', '10345'] as $attributeId) {
                    if (!$form->has($attributeId)) {
                        return "U státního zástupce chybí atribut {$attributeId}.";
                    }
                }

                return null;
            }
            foreach (['10265', '10268', '10329', '10345'] as $attributeId) {
                if ($form->has($attributeId)) {
                    return "U zaměstnance, který není státní zástupce, nesmí být vyplněn atribut {$attributeId}.";
                }
            }

            return null;
        });
    }

    /** @return array{0:int,1:int}|null */
    private static function scaledText(string $value): ?array
    {
        if (preg_match('/^(-?\d+)(?:\.(\d+))?$/D', $value, $match) !== 1) {
            return null;
        }
        $fraction = $match[2] ?? '';

        return [(int) ($match[1] . $fraction), strlen($fraction)];
    }

    /**
     * @param array{0:int,1:int} $left
     * @param array{0:int,1:int} $right
     * @return array{0:int,1:int}
     */
    private static function addScaled(array $left, array $right): array
    {
        $scale = max($left[1], $right[1]);

        return [
            $left[0] * 10 ** ($scale - $left[1]) + $right[0] * 10 ** ($scale - $right[1]),
            $scale,
        ];
    }

    /** @return array{0:int,1:int}|null */
    private function period(JmhzAttributeProjection $projection): ?array
    {
        $submission = $projection->submission();
        $month = $submission->integer('10010');
        $year = $submission->integer('10011');
        if ($month === null || $year === null) {
            return null;
        }

        return [$year, $month];
    }

    /**
     * První den vykazovaného období. Parametrické konstanty jsou účinné k datu
     * a rozhoduje období, za které se hlásí, ne den odeslání.
     */
    private function periodStart(JmhzAttributeProjection $projection): string
    {
        $period = $this->period($projection);
        if ($period === null) {
            throw new JmhzXmlException(
                'jmhz_control_period_missing',
                'Podání bez hlášeného období nelze proti katalogu kontrol vyhodnotit.',
            );
        }

        return sprintf('%04d-%02d-01', $period[0], $period[1]);
    }

    /**
     * @param array{0:int,1:int} $left
     * @param array{0:int,1:int} $right
     */
    private static function compareScaled(array $left, array $right): int
    {
        $scale = max($left[1], $right[1]);

        return ($left[0] * 10 ** ($scale - $left[1]))
            <=> ($right[0] * 10 ** ($scale - $right[1]));
    }
}
