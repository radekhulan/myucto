<?php

declare(strict_types=1);

return [
    'automation.bank_evaluation' => [
        'title' => 'Vyhodnocení nevyhodnocených bankovních pohybů',
        'aliases' => ['vyhodnotit', 'vytvořit návrhy', 'nevyhodnocené bankovní pohyby'],
        'requirements' => [
            'Pohyb patří aktuální firmě, je v otevřeném nezamčeném období a dosud nemá účetní zápis ani návrh.',
            'Přímé zaúčtování vyžaduje potvrzení akce, odpovídající oprávnění a splnění pravidel automatiky.',
        ],
        'reason' => 'Vytvořit návrhy uloží návrhy ke schválení. Vyhodnotit a zaúčtovat po potvrzení vytvoří zápisy u pohybů, u nichž to automatika dovolí. U ostatních vhodných pohybů vznikne návrh.',
        'remedy' => 'Pro přípravu bez zápisů zvolte Vytvořit návrhy a otevřete Ke schválení. Po vyhodnocení zkontrolujte počty a položky ve Vyžaduje zásah.',
        'manual_section_id' => '53_Automat#531142-ke-schvaleni',
        'route' => '/automation',
        'sources' => [
            'api/src/Service/Automation/UnevaluatedBankMovements.php' => ['public function evaluate', '!$autoPost'],
            'api/src/Service/Bank/BankTransactionPostingScope.php' => ['function unevaluatedSql'],
            'api/src/Action/Automation/AutomationRecommendationJobAction.php' => ['bank.rules', 'function handle'],
            'api/src/Service/Automation/AutomationRecommendationJobService.php' => ['function latest', 'function start'],
            'web/src/components/automation/UnevaluatedPanel.vue' => ['auto_post_bank', 'bank.rules'],
            'api/tests/Integration/Automation/AutomationRecommendationJobTest.php' => ['testBankEvaluationCannotUpgradeAnActiveProposalJobToAutomaticPosting'],
        ],
    ],
    'bank.cross_currency_payment' => [
        'title' => 'Cizoměnové úhrady a důvod cross_currency',
        'aliases' => ['cross_currency', 'křížová měna', 'cizoměnová úhrada', 'faktura CZK EUR', 'faktura v Kč v eurech'],
        'requirements' => [
            'U devizové odchozí úhrady korunového přijatého dokladu je celý pohyb spárován s jedním dokladem.',
            'Původní korunová částka je doložená, vejde se do zbývající částky dokladu a vyhoví kurzové kontrole.',
        ],
        'reason' => 'Kód cross_currency může označit nepodporované rozdělení pohybu, chybějící či nepřiměřenou původní částku nebo typ dokladu k ruční kontrole. Samotný kód nerozlišuje všechny příčiny.',
        'remedy' => 'Otevřete původní bankovní pohyb, ověřte jeho spárování a původní částku podle výpisu. Zkontrolujte existující zaúčtování. Před potvrzením porovnejte náhled na 321 nebo 314, 221 a kurzový rozdíl.',
        'manual_section_id' => '29_Banka#2913132-cizomenove-sparovane-platby-kurzovy-rozdil',
        'route' => '/bank',
        'sources' => [
            'api/src/Service/Accounting/Bank/BankPostingService.php' => ['function buildOutgoingForeignCzk', 'Alokace musí pokrývat celý pohyb.'],
            'api/tests/Integration/Accounting/Bank/FxPaymentTest.php' => ['testCrossCurrencyGrossRateMismatchRoutesToReview', 'testManualLinesPostForeignPaymentOfCzkInvoiceStillWorks'],
        ],
    ],
    'bank.cross_currency_own_transfer' => [
        'title' => 'Vlastní převod mezi účty s odlišnou měnou',
        'aliases' => ['cross_currency_manual_only', 'převod mezi měnami', 'cizoměnový vlastní převod', 'převod vlastní účty'],
        'requirements' => ['Pohyb je rozpoznán jako převod mezi vlastními bankovními účty s odlišnou měnou.'],
        'reason' => 'U tohoto převodu aplikace vytvoří blokovaný návrh. Automatické spárování a schválení návrhu takového převodu je nepodporované.',
        'remedy' => 'Otevřete oba pohyby, ověřte výpisy, částky a měny a použijte ruční zaúčtování pohybu v bance.',
        'manual_section_id' => '29_Banka#291315-vlastni-prevody-mezi-bankovnimi-ucty',
        'route' => '/bank',
        'sources' => [
            'api/src/Service/Accounting/Bank/TransferPairService.php' => ['cross_currency_manual_only'],
            'api/tests/Integration/Accounting/Bank/CrossCurrencyOwnTransferTest.php' => ['cross_currency_manual_only', 'cross_currency'],
        ],
    ],
    'accounting.advance_saldo' => [
        'title' => 'Srovnání salda přijatých a poskytnutých záloh',
        'aliases' => ['saldo 324', 'saldokonto 324', 'saldo 314', 'saldokonto 314', 'rozdíl zálohy 324', 'rozdíl zálohy 314'],
        'requirements' => ['Srovnávané sestavy používají stejnou firmu, rozhodný den, rozsah účtů a měnu.'],
        'reason' => 'Výkaz záloh porovnává účet 324 nebo 314 s evidencí záloh k datu. U záloh s daňovým dokladem k platbě vstupuje do srovnání zbývající část bez DPH z tohoto dokladu. U deviz je přepočet kurzem dokladu orientační.',
        'remedy' => 'Ověřte v saldokontu vazby úhrady, daňového dokladu k platbě a konečné faktury. U ručního zápisu zkontrolujte, zda má vazbu na zálohu. Srovnání samo opravu neprovede.',
        'manual_section_id' => '60_Saldokonto#6074-srovnani-s-uctem-324-a-314',
        'route' => '/accounting/saldo',
        'sources' => [
            'api/src/Service/Accounting/Reports/SaldoService.php' => ['function build', 'advance_deduction_issues'],
            'api/src/Service/Accounting/Reports/UnsettledAdvancesService.php' => ['function reconciliation', 'function rowsSql'],
            'api/tests/Integration/Accounting/SaldoReportTest.php' => ['testAdvanceOn324WithTaxDocumentKeepsReceivableClean', 'testAdvanceVatDocumentCreditCountsAgainstAdvanceOn314'],
        ],
    ],
    'cash.ai_receipts' => [
        'title' => 'Dostupnost AI účtenek a samostatný výdajový pokladní doklad',
        'aliases' => ['ai účtenky', 'receipt_locked', 'receipt_payment_link', 'receipt_vat_difference', 'receipt_dimensions', 'účtenka VPD', 'účtenka pokladní doklad'],
        'requirements' => [
            'Vstup z menu vyžaduje dostupnou pokladnu, oprávnění k vytěžení a k příjmu účtenek.',
            'Převod na samostatný VPD vyžaduje nezamčený koncept, dostupný originál a účtenku bez vazby na jinou úhradu.',
        ],
        'reason' => 'Účtenka s již zadanou úhradou, uzamčením, rozdílem v DPH nebo s rozpisem dimenzí po položkách vyžaduje postup přes přijaté doklady.',
        'remedy' => 'Nový sken otevřete v Peníze → AI účtenky. Existující doklad vyberte v přijatých fakturách a ověřte skutečnou platbu. Při chybějící volbě požádejte správce o kontrolu oprávnění a dostupnosti pokladny.',
        'manual_section_id' => '32_Pokladna#3291-ai-uctenky-a-hromadna-uhrada-z-pokladny',
        'route' => '/purchase-invoices/ai-import?cash=1',
        'sources' => [
            'api/src/Service/Accounting/Cash/CashReceiptConversionService.php' => ['receipt_locked', 'receipt_payment_link', 'receipt_vat_difference', 'receipt_dimensions'],
            'web/src/components/layout/AppLayout.vue' => ['cashAvailable && canExtractPurchase.value && canImportCashReceipts(auth)'],
            'web/src/composables/useCashIntake.ts' => ['canImportCashReceipts'],
            'api/tests/Integration/Accounting/Cash/CashReceiptConversionTest.php' => ['testReceiptHasOneExpenseAndOneOriginal'],
        ],
    ],
];
