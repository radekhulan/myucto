<?php

declare(strict_types=1);

namespace MyInvoice\Service\Cron;

use MyInvoice\Service\Backup\BackupSchedule;
use MyInvoice\Service\Backup\BackupScheduleLimit;
use PDO;

/**
 * Katalog plánovaných úloh — jeden zdroj pravdy pro:
 *   - api/bin/cron-*.php (jméno běhu)
 *   - cmd/cron-*.{cmd,sh} (wrappery)
 *   - UI Systém → Plánované úlohy (doporučená frekvence, max stáří)
 *
 * Pokud poslední úspěšný běh (`last_ok_at`) je starší než `max_age_hours`,
 * UI hlásí varování ("cron nejede" nebo "selhává"). Hodnoty mají bezpečnou
 * rezervu (víkend, výpadek hostingu, holiday).
 */
final class CronCatalog
{
    /**
     * @return array<int,array{
     *   script:string,
     *   recommended:string,
     *   linux_cron:string,
     *   windows_schtasks:string,
     *   max_age_hours:int,
     *   weekdays_only:bool,
     *   critical:bool,
     *   requires_config?:string,
     *   requires_config_flag?:string,
     *   managed_implies_flag?:bool,
     *   requires_managed?:bool,
     *   requires_ai_opt_in?:bool,
     *   requires_feature?:string,
     *   requires_usage?:string,
     *   dispatcher_only?:bool
     * }>
     *
     * `requires_usage` (volitelné) = co musí na instalaci existovat, aby
     * volitelná úloha měla co obsluhovat (bankovní napojení, IMAP schránka,
     * podání čekající na stav…). Sondu k němu drží {@see CronJobGate}. Povinné
     * úlohy (zálohy, kurzy ČNB, upomínky…) tenhle klíč nemají nikdy.
     *
     * `requires_managed` (volitelné) = úloha dává smysl jen ve spravovaném
     * provozu (`app.managed`). Na self-hostu se nenaplánuje ani nezobrazí —
     * není to volba výkonu, ale relevance: bez kvóty nemá její výsledek
     * jediného konzumenta.
     *
     * `requires_config` (volitelné) = cfg klíč adresáře, bez kterého úloha nemá
     * co dělat (scan vypnutý). UI ji pak skryje, dokud není nastaven (CronJobsAction).
     *
     * `requires_config_flag` (volitelné) = cfg klíč, kterým si instalace úlohu vědomě
     * ZAPÍNÁ; výchozí odpověď je NE. Na rozdíl od `requires_config` nejde o chybějící
     * cestu, ale o relevanci: hlídač cizích zdrojů umí nález zpracovat jen ten, kdo
     * vydává aktualizace aplikace.
     *
     * `managed_implies_flag` (volitelné, jen s `requires_config_flag`) = ve
     * spravovaném provozu je úloha povinná a flag se nečte; na self-hostu
     * zůstává opt-in.
     *
     * `requires_feature` (volitelné) = název funkce, kterou úloha obsluhuje;
     * podmínku k němu drží {@see CronJobGate}. Bez zapnuté funkce úloha nemá co
     * dělat a hlásit ji jako zaseklou je falešný poplach.
     *
     * `dispatcher_only` (volitelné) = položka existuje jen v režimu
     * {@see CronScheduleMode::DISPATCHER}. V režimu INDIVIDUAL se neplánuje
     * (jinak by běžela souběžně s jednotlivými úlohami a spouštěla je dvakrát).
     */
    /**
     * Katalog upravený pro konkrétní instalaci.
     *
     * Liší se jediná úloha: obnova licence. Ve spravovaném provozu běží hodinově,
     * aby se změna stavu předplatného nebo rozsahu licence projevila v řádu hodin.
     *
     * Self-hosted instalace zůstává na denním plánu. Nejde o vlastnost licence,
     * ale o zpětnou kompatibilitu: hodinový plán by u ní znamenal, že `max_age_hours`
     * najednou hlásí úlohu jako opožděnou, přestože běží přesně tak, jak si ji admin
     * kdysi nastavil. Z varování by se stal šum — přesně to, čemu se {@see CronHealth}
     * v docblocku brání.
     *
     * @return list<array<string,mixed>>
     */
    public static function forInstallation(bool $managed): array
    {
        $jobs = self::all();
        if (!$managed) {
            return $jobs;
        }

        foreach ($jobs as $i => $job) {
            if (($job['script'] ?? null) !== 'cron-license-renew') {
                continue;
            }
            $jobs[$i]['recommended'] = 'hourly_15';
            $jobs[$i]['linux_cron'] = '15 * * * *';
            $jobs[$i]['windows_schtasks'] = '/sc hourly /mo 1 /st 00:15';
            $jobs[$i]['max_age_hours'] = 4;
        }

        return $jobs;
    }

    public static function all(): array
    {
        return [
            [
                'script' => 'cron-cleanup',
                'recommended' => 'daily_0300',
                'linux_cron' => '0 3 * * *',
                'windows_schtasks' => '/sc daily /st 03:00',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // Úklid záloh, logů a dočasných souborů. Ve spravovaném provozu
                // povinný: zálohuje hosting a naše kopie jen ujídají kvótu disku.
                // Na self-hostu jsou naše zálohy často jediné, co zákazník má,
                // proto tam o zkrácení retence rozhoduje provozovatel sám.
                // 03:15 = po nočních zálohách (02:00–02:40) a po cron-cleanup.
                'script' => 'cron-retention',
                'requires_config_flag' => 'cron.retention.enabled',
                'managed_implies_flag' => true,
                'recommended' => 'daily_0315',
                'linux_cron' => '15 3 * * *',
                'windows_schtasks' => '/sc daily /st 03:15',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                'script' => 'cron-backup',
                // 4× denně (02/08/14/20) — RPO logického dumpu 6 h místo 24 h.
                // Tohle je DEFAULT; skutečný rozvrh instalace je v tabulce
                // `backup_schedule_contract` a přebíjí se přes
                // {@see self::withContractedSchedules()}.
                'recommended' => 'four_times_daily',
                'linux_cron' => BackupScheduleLimit::RECOMMENDED_EXPRESSION,
                'windows_schtasks' => '/sc daily /st 02:00 /ri 360 /du 24:00',
                // Nejdelší mezera mezi běhy je 6 h; 12 h dává rezervu na jeden
                // vynechaný běh (restart, údržba), aniž by se problém schoval.
                'max_age_hours' => 12,
                'weekdays_only' => false,
                'critical' => true,
            ],
            [
                'script' => 'cron-backup-pdf',
                'recommended' => 'daily_0230',
                'linux_cron' => '30 2 * * *',
                'windows_schtasks' => '/sc daily /st 02:30',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                'script' => 'cron-backup-documents',
                'recommended' => 'daily_0235',
                'linux_cron' => '35 2 * * *',
                'windows_schtasks' => '/sc daily /st 02:35',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // Mzdové úložiště se zálohuje zvlášť: pásky a archivy nespadají
                // ani pod Dokumenty, ani pod faktury, a bez téhle zálohy by po
                // obnově zbyla metadata bez obsahu.
                'script' => 'cron-backup-payroll',
                'recommended' => 'daily_0240',
                'linux_cron' => '40 2 * * *',
                'windows_schtasks' => '/sc daily /st 02:40',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // Personální spisy (pracovní smlouvy) jsou soukromá data
                // zaměstnanců, a proto mají vlastní zálohu mimo mzdové úložiště.
                'script' => 'cron-backup-personnel',
                'recommended' => 'daily_0245',
                'linux_cron' => '45 2 * * *',
                'windows_schtasks' => '/sc daily /st 02:45',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                'script' => 'cron-bank-scan',
                'recommended' => 'every_30_min',
                'linux_cron' => '*/30 * * * *',
                'windows_schtasks' => '/sc minute /mo 30',
                'max_age_hours' => 4,
                'weekdays_only' => false,
                'critical' => false,
                'requires_config' => 'bank_import.scan_root',
            ],
            [
                'script' => 'cron-bank-email-notices',
                'requires_usage' => CronJobGate::USAGE_BANK_EMAIL_NOTICES,
                'recommended' => 'every_30_min',
                'linux_cron' => '*/30 * * * *',
                'windows_schtasks' => '/sc minute /mo 30',
                'max_age_hours' => 4,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // Po 15 minutách: banky bez omezení se aktualizují častěji a KB+,
                // která stažení nezměněných dat pouští jen jednou za 61 minut,
                // si odstup drží sama (BankConnectorSyncPacing).
                'script' => 'cron-bank-connections',
                'requires_usage' => CronJobGate::USAGE_BANK_CONNECTIONS,
                'recommended' => 'every_15_min',
                'linux_cron' => '*/15 * * * *',
                'windows_schtasks' => '/sc minute /mo 15',
                'max_age_hours' => 4,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // Denně ve 3:30 — po půlnočním (UTC) obnovení denních limitů volání služeb.
                // Denní běh zároveň udržuje přihlášení, které by u služeb s rotujícím tokenem propadlo.
                'script' => 'cron-logbook-odometer-source',
                'requires_usage' => CronJobGate::USAGE_ODOMETER_SOURCE,
                'recommended' => 'daily_0330',
                'linux_cron' => '30 3 * * *',
                'windows_schtasks' => '/sc daily /st 03:30',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                'script' => 'cron-scan-purchase-inbox',
                'recommended' => 'every_10_min',
                'linux_cron' => '*/10 * * * *',
                'windows_schtasks' => '/sc minute /mo 10',
                'max_age_hours' => 2,
                'weekdays_only' => false,
                'critical' => false,
                'requires_config' => 'purchase_invoice.inbox_dir',
            ],
            [
                'script' => 'cron-purchase-cloud-inbox',
                'recommended' => 'every_10_min',
                'linux_cron' => '*/10 * * * *',
                'windows_schtasks' => '/sc minute /mo 10',
                'max_age_hours' => 2,
                'weekdays_only' => false,
                'critical' => false,
                'requires_usage' => CronJobGate::USAGE_CLOUD_PURCHASE_INBOX,
            ],
            [
                'script' => 'cron-payment-thanks',
                'recommended' => 'every_1_min',
                'linux_cron' => '* * * * *',
                'windows_schtasks' => '/sc minute /mo 1',
                'max_age_hours' => 1,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                'script' => 'cron-webhooks',
                'recommended' => 'every_1_min',
                'linux_cron' => '* * * * *',
                'windows_schtasks' => '/sc minute /mo 1',
                'max_age_hours' => 1,
                'weekdays_only' => false,
                'critical' => false,
                'requires_usage' => CronJobGate::USAGE_WEBHOOK_ENDPOINTS,
            ],
            [
                'script' => 'cron-send-reminders',
                'recommended' => 'weekdays_0900',
                'linux_cron' => '0 9 * * 1-5',
                'windows_schtasks' => '/sc weekly /d MON,TUE,WED,THU,FRI /st 09:00',
                'max_age_hours' => 96,
                'weekdays_only' => true,
                'critical' => false,
            ],
            [
                // Plánovaný export dokladů do Pohody e-mailem účetní. Volba instalace,
                // výchozí vypnuto (ScheduledPohodaExportFeature); bez zapnutého
                // nastavení u firmy skončí hned.
                'script' => 'cron-scheduled-pohoda-export',
                'requires_config_flag' => \MyInvoice\Service\Export\ScheduledPohodaExportFeature::CONFIG_KEY,
                'recommended' => 'daily_0630',
                'linux_cron' => '30 6 * * *',
                'windows_schtasks' => '/sc daily /st 06:30',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => true,
            ],
            [
                'script' => 'cron-send-approval-reminders',
                'recommended' => 'weekdays_0915',
                'linux_cron' => '15 9 * * 1-5',
                'windows_schtasks' => '/sc weekly /d MON,TUE,WED,THU,FRI /st 09:15',
                'max_age_hours' => 96,
                'weekdays_only' => true,
                'critical' => false,
            ],
            [
                // Schvalování přijatých dokladů manažerem střediska (F6). Bez typu
                // dimenze se schvalováním nenajde nic a skončí hned.
                'script' => 'cron-purchase-approval-reminders',
                'recommended' => 'weekdays_0920',
                'linux_cron' => '20 9 * * 1-5',
                'windows_schtasks' => '/sc weekly /d MON,TUE,WED,THU,FRI /st 09:20',
                'max_age_hours' => 96,
                'weekdays_only' => true,
                'critical' => false,
            ],
            [
                'script' => 'cron-document-request-reminders',
                'recommended' => 'weekdays_0930',
                'linux_cron' => '30 9 * * 1-5',
                'windows_schtasks' => '/sc weekly /d MON,TUE,WED,THU,FRI /st 09:30',
                'max_age_hours' => 96,
                'weekdays_only' => true,
                'critical' => false,
            ],
            [
                // Záložní odesílání EET: první pokus dělá příkaz hned po commitu,
                // worker doručí tržby po výpadku FS, pádu procesu nebo doplnění
                // certifikátu. Zákonná lhůta je 48 h, proto kritická a každou minutu.
                // Bez EET záznamů skončí preflightem bez stavby kontejneru.
                'script' => 'cron-eet-dispatch',
                'requires_usage' => CronJobGate::USAGE_EET_PENDING,
                'recommended' => 'every_1_min',
                'linux_cron' => '* * * * *',
                'windows_schtasks' => '/sc minute /mo 1',
                'max_age_hours' => 1,
                'weekdays_only' => false,
                'critical' => true,
            ],
            [
                'script' => 'cron-epo-status',
                'requires_usage' => CronJobGate::USAGE_EPO_PENDING,
                'recommended' => 'every_1_min',
                'linux_cron' => '* * * * *',
                'windows_schtasks' => '/sc minute /mo 1',
                'max_age_hours' => 1,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // Dotažení protokolu ČSSZ a uzavření transakce u VREP. Deset
                // minut je kompromis: protokol nevzniká v řádu sekund (rozvrh
                // dotazů drží JmhzPollSchedule a začíná na minutě, ustálí se na
                // hodině), ale lhůta pro měsíční hlášení je do 20. dne, takže
                // hodinový tick by u čerstvého podání zbytečně čekal. Vlastní
                // odstup si hlídá ledger, tick ho jen obsluhuje.
                'script' => 'cron-jmhz-poll',
                'requires_feature' => CronJobGate::FEATURE_PAYROLL,
                'requires_usage' => CronJobGate::USAGE_JMHZ_TRANSPORT,
                'recommended' => 'every_10_min',
                'linux_cron' => '*/10 * * * *',
                'windows_schtasks' => '/sc minute /mo 10',
                'max_age_hours' => 4,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // MZ-28-W08: pouze čte veřejné indexy MPSV/ČSSZ a porovnává
                // jejich normalizovaný inventář dokumentů s předchozím během.
                // Změna se ukáže v provozním přehledu jako konkrétní dokument,
                // verze a URL; nikdy sama neinstaluje číselník ani nemění mzdy.
                'script' => 'cron-jmhz-source-monitor',
                // Hlídá dokumentaci mzdového hlášení; bez mezd nemá čtenáře.
                'requires_feature' => CronJobGate::FEATURE_PAYROLL,
                // ⚠️ Výchozí stav je VYPNUTO a je to záměr. Hlídá CIZÍ zdroje (MPSV, ČSSZ,
                // finanční správa) a jeho nález — nová verze číselníku, nové XSD, provozní
                // oznámení — umí zpracovat jen ten, kdo vydává aktualizace aplikace.
                // Zákaznická instalace s ním nemůže udělat nic: nové podklady k ní přijdou
                // v další verzi. Zapnutý všude navíc znamená, že každá instalace denně
                // ťuká na developers.mpsv.cz, a když tam změní tvar odpovědi (9. 9. 2026
                // přejmenovali dvě pole v katalogu), svítí červená úloha u všech zákazníků.
                'requires_config_flag' => 'payroll.jmhz_source_monitor',
                'recommended' => 'daily_0700',
                'linux_cron' => '0 7 * * *',
                'windows_schtasks' => '/sc daily /st 07:00',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                'script' => 'cron-generate-recurring-invoices',
                'recommended' => 'daily_0630',
                'linux_cron' => '30 6 * * *',
                'windows_schtasks' => '/sc daily /st 06:30',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => true,
            ],
            [
                'script' => 'cron-generate-other-items',
                'recommended' => 'daily_0630',
                'linux_cron' => '35 6 * * *',
                'windows_schtasks' => '/sc daily /st 06:35',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                'script' => 'cron-generate-internal-documents',
                'recommended' => 'daily_0630',
                'linux_cron' => '40 6 * * *',
                'windows_schtasks' => '/sc daily /st 06:40',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // Frontový worker, ne kalendářová úloha: minuta tu není perioda
                // práce, ale STROP LATENCE. Uživatel klikne „vygenerovat pásky",
                // dávka spadne do fronty a nikdo jiný ji nespustí — tenhle tick
                // je jediná cesta ven. Delší perioda by se rovnou promítla do
                // čekání účetní u obrazovky.
                //
                // Cenu za tu frekvenci platí `hasPayrollDocumentWork()`
                // ({@see CronDispatcher::WORK_GATES}): prázdná fronta stojí jeden
                // indexovaný dotaz v dispatcheru, ne stavbu DI kontejneru.
                'script' => 'cron-payroll-document-worker',
                'recommended' => 'every_1_min',
                'linux_cron' => '* * * * *',
                'windows_schtasks' => '/sc minute /mo 1',
                'max_age_hours' => 1,
                'weekdays_only' => false,
                'requires_feature' => CronJobGate::FEATURE_PAYROLL,
                'critical' => false,
            ],
            [
                // Tady je minuta pojistka, ne hlavní cesta: běžně worker spouští
                // rovnou aplikace ({@see \MyInvoice\Action\Payroll\PayrollPeriodExportAction})
                // hned po zařazení jobu. Cron dobírá jen to, co spawn nestihl
                // nebo co zůstalo po spadlém workerovi — a i pojistka má smysl
                // jen tehdy, když se o ni uživatel neopře na hodiny.
                'script' => 'cron-payroll-period-export-worker',
                'recommended' => 'every_1_min',
                'linux_cron' => '* * * * *',
                'windows_schtasks' => '/sc minute /mo 1',
                'max_age_hours' => 1,
                'weekdays_only' => false,
                'requires_feature' => CronJobGate::FEATURE_PAYROLL,
                'critical' => false,
            ],
            [
                // Detekce hlásitelných změn v registru pojištěnců. DENNĚ stačí:
                // lhůta je osm dnů (§ 19 odst. 5 zákona č. 323/2025 Sb.), takže
                // i změna zachycená až následující ráno nechává sedm dnů na
                // vyřízení. Častější běh by nic nepřidal — návrh stejně čeká na
                // člověka, který ho ve frontě odešle. 05:00 je po nočních
                // zálohách a před ranním provozem, aby dešifrování stovek vztahů
                // nešlo proti uživatelům.
                //
                // `critical` = true: úloha, která nejede, znamená TIŠE utíkající
                // zákonné lhůty — a to je přesně ten typ výpadku, který se jinak
                // pozná až po pokutě.
                'script' => 'cron-payroll-registration-changes',
                'recommended' => 'daily_0500',
                'linux_cron' => '0 5 * * *',
                'windows_schtasks' => '/sc daily /st 05:00',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => true,
                'requires_feature' => CronJobGate::FEATURE_PAYROLL,
            ],
            [
                // Ukončení DPP a DPČ, kterým uplynul sjednaný konec. Běží krátce
                // po půlnoci, aby ranní kontroly a mzdový běh už viděly dohodu
                // ukončenou. Výpadek nic nepokazí natrvalo: další běh dožene
                // všechny uplynulé dohody naráz.
                'script' => 'cron-payroll-end-agreements',
                'recommended' => 'daily_0030',
                'linux_cron' => '30 0 * * *',
                'windows_schtasks' => '/sc daily /st 00:30',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
                'requires_feature' => CronJobGate::FEATURE_PAYROLL,
            ],
            [
                // Jediná měsíční úloha v katalogu. Účtuje předchozí měsíc, takže musí běžet
                // až po jeho konci; 04:00 prvního dne je po nočních zálohách a před ranním
                // provozem. `max_age_hours` = 33 dní: měsíční úloha nesmí hlásit „nejede"
                // v běžné mezeře mezi dvěma běhy (nejdelší je 31 dní + rezerva na výpadek).
                'script' => 'cron-payroll-post',
                'recommended' => 'monthly_day1_0400',
                'linux_cron' => '0 4 1 * *',
                'windows_schtasks' => '/sc monthly /d 1 /st 04:00',
                'max_age_hours' => 792,
                'weekdays_only' => false,
                'critical' => false,
                'requires_feature' => CronJobGate::FEATURE_DOUBLE_ENTRY,
            ],
            [
                // Interní doklad zúčtování DPH — převod daně období z 343.100/343.200
                // na zúčtovací 343.900. Měsíční úloha ze stejného důvodu jako mzdy:
                // účtuje uzavřené období, takže musí běžet až po jeho konci. 04:30 je
                // půl hodiny po mzdách, ať se doklad počítá nad kompletním deníkem.
                // `max_age_hours` = 33 dní (nejdelší mezera mezi běhy + rezerva).
                'script' => 'cron-vat-clearing',
                'recommended' => 'monthly_day1_0430',
                'linux_cron' => '30 4 1 * *',
                'windows_schtasks' => '/sc monthly /d 1 /st 04:30',
                'max_age_hours' => 792,
                'weekdays_only' => false,
                'critical' => false,
                'requires_feature' => CronJobGate::FEATURE_VAT_DOUBLE_ENTRY,
            ],
            [
                // VH-01: propíše plánované změny plátcovství DPH (budoucí účinnost)
                // do živé cache supplier.is_vat_payer/is_identified. Běží krátce po
                // půlnoci, aby nový stav platil od začátku dne účinnosti.
                'script' => 'cron-vat-status-apply',
                'recommended' => 'daily_0030',
                'linux_cron' => '30 0 * * *',
                'windows_schtasks' => '/sc daily /st 00:30',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                'script' => 'cron-journal-integrity-check',
                'recommended' => 'daily_0230',
                'linux_cron' => '30 2 * * *',
                'windows_schtasks' => '/sc daily /st 02:30',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => true,
            ],
            [
                'script' => 'cron-automation-digest',
                'recommended' => 'hourly_0600_0800',
                'linux_cron' => '0 6-8 * * *',
                'windows_schtasks' => '/sc hourly /mo 1 /st 06:00 /et 08:59',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                'script' => 'cron-catalog-worker',
                'requires_usage' => CronJobGate::USAGE_CATALOG,
                'recommended' => 'every_minute',
                'linux_cron' => '* * * * *',
                'windows_schtasks' => '/sc minute /mo 1',
                'max_age_hours' => 1,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // Stažení exportu objednávek ze Shoptetu; interval si určuje každá firma
                // v nastavení, úloha jen běží dost často, aby ho mohla dodržet.
                'script' => 'cron-shoptet-orders',
                'requires_usage' => CronJobGate::USAGE_SHOPTET_ORDERS,
                'recommended' => 'every_15_min',
                'linux_cron' => '*/15 * * * *',
                'windows_schtasks' => '/sc minute /mo 15',
                'max_age_hours' => 26,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                'script' => 'cron-ai-worker',
                'recommended' => 'every_10_min',
                'linux_cron' => '*/10 * * * *',
                'windows_schtasks' => '/sc minute /mo 10',
                'max_age_hours' => 2,
                'weekdays_only' => false,
                'critical' => false,
                'requires_ai_opt_in' => true,
            ],
            [
                'script' => 'cron-ai-rule-miner',
                'recommended' => 'daily_0400',
                'linux_cron' => '0 4 * * *',
                'windows_schtasks' => '/sc daily /st 04:00',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // Noční příprava návrhů asistenta nastavení účetnictví: jen u podvojných
                // firem s historií, nejvýš jednou za 30 dní a jen když přibyly doklady.
                // Nic neschvaluje, návrhy čekají na účetní a ukáže je dashboard.
                'script' => 'cron-setup-assistant',
                'recommended' => 'daily_0420',
                'linux_cron' => '20 4 * * *',
                'windows_schtasks' => '/sc daily /st 04:20',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // #28: bez tohohle se `exchange_rates` plnila jen jako ad-hoc cache
                // prvního dotazu, takže u čerstvé instalace v ní seděl jediný kurzový
                // den — a cizoměnová úhrada ke dni bez kurzu shodila celý peněžní
                // deník. 15:00, protože ČNB vyhlašuje kurz kolem 14:30; mezery si
                // úloha dohání sama, takže pozdější běh o nic nepřijde.
                'script' => 'cron-cnb-rates',
                'recommended' => 'daily_1500',
                'linux_cron' => '0 15 * * *',
                'windows_schtasks' => '/sc daily /st 15:00',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // Ohlášení plánované údržby od provozovatele. Ve spravovaném
                // provozu povinné, self-hosted instalace si úlohu zapíná sama.
                // 15 minut: hláška má dorazit dřív, než si ji uživatel přečte
                // až na stránce 503.
                'script' => 'cron-maintenance-notice',
                'requires_config_flag' => 'maintenance_notice.enabled',
                'managed_implies_flag' => true,
                'recommended' => 'every_15_min',
                'linux_cron' => '*/15 * * * *',
                'windows_schtasks' => '/sc minute /mo 15',
                'max_age_hours' => 4,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                'script' => 'cron-version-check',
                'recommended' => 'daily_0600',
                'linux_cron' => '0 6 * * *',
                'windows_schtasks' => '/sc daily /st 06:00',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // Historie a upozornění na aktualizace, automatická aktualizace v nastavenou hodinu.
                'script' => 'cron-update-tasks',
                'requires_usage' => CronJobGate::USAGE_UPDATE_TASKS,
                'recommended' => 'every_5_min',
                'linux_cron' => '*/5 * * * *',
                'windows_schtasks' => '/sc minute /mo 5',
                'max_age_hours' => 2,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // Základ je denní obnova — tak to má naplánované každá dosavadní
                // instalace a self-hosted zákazník si plán sám nepřenastaví.
                // Hodinový režim si vyžádá jen spravovaný provoz, viz
                // self::forInstallation(): tam je kolem platby potřeba zachytit
                // změnu předplatného v řádu hodin, ne dne.
                'script' => 'cron-license-renew',
                'recommended' => 'daily_0500',
                'linux_cron' => '0 5 * * *',
                'windows_schtasks' => '/sc daily /st 05:00',
                'max_age_hours' => 36,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // H-10 — měření spotřeby místa (databáze + data BEZ záloh).
                // Jediné místo, kde se prochází strom souborů; web i telemetrie
                // pak čtou hotové číslo z `instance_storage_usage`.
                //
                // Hodinově: spotřeba neroste skokem, takže častěji nemá smysl,
                // ale při denní frekvenci by se blížící se kvóta ohlásila pozdě
                // — a upozornění na 90 % má smysl jen tehdy, když dorazí dřív,
                // než instalace přestane zapisovat.
                //
                // `critical` = false: když měření vypadne, spotřeba zůstane
                // NEZMĚŘENÁ (null), což NIC nezamyká. Zastavené měření je tedy
                // ztráta přehledu, ne výpadek provozu.
                // ⚠️ Jen pro spravovaný provoz. Je to JEDINÁ úloha, která
                // prochází celý datový strom, a na self-hostu by to dělala
                // každou hodinu pro nikoho: kvóta tam není nastavená, takže
                // naměřené číslo nic nevynucuje ({@see StorageQuotaPolicy::isEnforceable()}).
                // Ručnímu spuštění to nebrání — admin si spotřebu změřit může.
                'requires_managed' => true,
                'script' => 'cron-storage-usage',
                'recommended' => 'hourly_15',
                'linux_cron' => '15 * * * *',
                'windows_schtasks' => '/sc hourly /mo 1',
                'max_age_hours' => 6,
                'weekdays_only' => false,
                'critical' => false,
            ],
            [
                // Plánovač v režimu CronScheduleMode::DISPATCHER — jediná položka,
                // která si každou minutu spočítá, které úlohy z tohohle katalogu
                // jsou na řadě, a spustí jen je. V režimu INDIVIDUAL se NEplánuje
                // (viz `dispatcher_only`), jinak by úlohy běžely dvakrát.
                //
                // `critical` = true: když přestane běžet tenhle, přestane běžet
                // úplně všechno, a to je jediná úloha v katalogu, o které to platí.
                'script' => self::DISPATCHER_SCRIPT,
                'recommended' => 'every_1_min',
                'linux_cron' => '* * * * *',
                'windows_schtasks' => '/sc minute /mo 1',
                'max_age_hours' => 1,
                'weekdays_only' => false,
                'critical' => true,
                'dispatcher_only' => true,
            ],
        ];
    }

    /** Skript plánovače — vyčleněný, ať se název nemusí opisovat. */
    public const DISPATCHER_SCRIPT = 'cron-dispatch';

    /**
     * Úlohy, které dispatcher spouští (tj. celý katalog kromě sebe sama).
     *
     * @return list<array<string,mixed>>
     */
    public static function dispatchable(bool $managed = false): array
    {
        return array_values(array_filter(
            self::forInstallation($managed),
            static fn (array $job): bool => ($job['dispatcher_only'] ?? false) !== true,
        ));
    }

    /**
     * @return list<string>
     */
    public static function scripts(): array
    {
        return array_map(static fn ($e) => (string) $e['script'], self::all());
    }

    /**
     * Katalog s rozvrhy PODLE INSTALACE — u smluvně řízených úloh (dnes jediná:
     * `cron-backup`) nahradí katalogový default hodnotou z `backup_schedule_contract`.
     *
     * Proč to takhle: rozvrh záloh je provozní údaj konkrétní instalace (self-host
     * si nechá jeden dump denně, spravovaná jede 4×), takže patří do databáze, ne do
     * kódu. Jenže do H-25 tabulka existovala a nikdo z ní neplánoval — plánovač i
     * generátor crontabu četly výhradně katalog, takže uložený rozvrh byl mrtvý
     * zápis a instalace zálohovala 1× denně, ať v tabulce stálo cokoli. Tohle je ta
     * chybějící vazba.
     *
     * Bez PDO (build-time generování crontabu do image) se vrátí čistý katalog.
     *
     * @return list<array<string,mixed>>
     */
    public static function withContractedSchedules(array $jobs, ?PDO $pdo): array
    {
        if ($pdo === null) {
            return array_values($jobs);
        }
        $contract = BackupSchedule::current($pdo);
        $script = (string) $contract['script'];
        $expr = (string) $contract['cron_expr'];

        return array_values(array_map(static function (array $job) use ($script, $expr): array {
            if ((string) $job['script'] === $script && $expr !== '') {
                $job['linux_cron'] = $expr;
            }
            return $job;
        }, $jobs));
    }

    /**
     * Limit stáří posledního úspěšného běhu pro daný skript.
     *
     * Fallback 24 h je pro jistotu — skript mimo katalog by neměl existovat,
     * ale výjimka kvůli přehledu stavu je horší než konzervativní odhad.
     */
    public static function maxAgeHours(string $script): int
    {
        foreach (self::all() as $job) {
            if ($job['script'] === $script) {
                return (int) $job['max_age_hours'];
            }
        }
        return 24;
    }
}
