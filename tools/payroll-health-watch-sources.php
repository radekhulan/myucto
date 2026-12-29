<?php

declare(strict_types=1);

use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSchemaCatalog;

/** @var array<string,array<string,mixed>> $healthSources */
$healthSources = [];
$main = '~<main\b[^>]*>(.*?)</main>~is';
$attachments = '~(?:/documents/|/cdn/file/|\.(?:docx?|html|json|pdf|txt|xlsx?|xml|xsd|zip)(?:[?#]|$))~i';
$vzpMethodology = 'https://www.vzp.cz/platci/informace/povinnosti-platcu-metodika/3-8-predavani-dat-pres-portal-vzp';
$cpzpFormats = 'https://www.cpzp.cz/povinna-elektronicka-komunikace';
$ozpForms = 'https://www.ozp.cz/formulare/platci';
$portalZp = 'https://www.portalzp.cz/distribuce.ext/PZP-kom_brana_klient/prilohy/';

$pages = [
    'zp-111-metodika' => ['VZP 111 - metodika elektronických podání', $vzpMethodology],
    'zp-111-b2b' => ['VZP 111 - služby B2B', 'https://www.vzp.cz/e-vzp/informace-pro-sw-firmy/b2b-komunikace/popis-b2b-sluzeb'],
    'zp-201-formulare' => ['VoZP 201 - formuláře pro zaměstnavatele', 'https://www.vozp.cz/formulare-zamestnavatele'],
    'zp-portal-verejne-spravy-hoz' => ['Portál veřejné správy - oznámení nástupu a adresáti HOZ', 'https://portal.gov.cz/sluzby-vs/oznameni-zamestnavatele-o-nastupu-zamestnance-do-zamestnani-S686', '~(<h1\b[^>]*>.*?)<footer\b~is'],
    'zp-205-formaty' => ['ČPZP 205 - formáty elektronických podání', $cpzpFormats],
    'zp-205-hoz' => ['ČPZP 205 - otázky a odpovědi k HOZ', 'https://www.cpzp.cz/hoz-nejcastejsi-dotazy'],
    'zp-207-zamestnavatele' => ['OZP 207 - informace pro zaměstnavatele', 'https://www.ozp.cz/pro-platce/zamestnavatel/informace-pro-zamestnavatele'],
    'zp-207-formulare' => ['OZP 207 - formuláře pro plátce včetně balíčků HOZ a PPZ', $ozpForms],
    'zp-207-ppz' => ['OZP 207 - sazby a přehled OSVČ 2027', 'https://benefity.ozp.cz/aktuality/aktualita-platba-a-sazby-pojistneho-v-roce-2027'],
    'zp-209-zamestnavatele' => ['ZPŠ 209 - podání zaměstnavatelů', 'https://www.zpskoda.cz/zamestnavatele-zamestnanci'],
    'zp-209-elektronicka-podani' => ['ZPŠ 209 - pravidla elektronických podání', 'https://www.zpskoda.cz/povinna-elektronicka-podani-od-1-1-2026'],
    'zp-211-formaty' => ['ZP MV ČR 211 - formáty PPPZ, HOZ a POSVČ', 'https://www.zpmvcr.cz/o-nas/aktuality/aktualni-informace-pro-zamestnavatele-a-osvc-prechod-na-nove-elektronicke-formaty'],
    'zp-211-e-komunikace' => ['ZP MV ČR 211 - eKomunikace', 'https://www.zpmvcr.cz/pojistenci/moznosti-komunikace-se-zp-211/e-komunikace'],
    'zp-213-elektronicka-podani' => ['RBP 213 - elektronické podání HOZ a PPZ', 'https://www.rbp213.cz/elektronicke-podani-prehledu-o-platbach-a-hromadnych-oznameni/a-5530/'],
    'zp-213-legislativa' => ['RBP 213 - změny a přechodné období', 'https://www.rbp213.cz/zmeny-ve-zdravotnim-pojisteni-od-1-ledna-2026-prehledne-a-srozumitelne/a-5607/'],
    'zp-portal-datova-rozhrani' => ['Portál ZP - přílohy komunikační brány', $portalZp, '~<body\b[^>]*>(.*?)</body>~is'],
];
foreach ($pages as $id => $page) {
    [$label, $url] = $page;
    $healthSources[$id] = ['kind' => 'page', 'label' => $label, 'url' => $url, 'extract' => $page[2] ?? $main, 'link_pattern' => $attachments];
}

require_once dirname(__DIR__) . '/api/src/Service/Payroll/Submission/HealthInsurance/HealthInsuranceSchemaCatalog.php';
$schemas = new HealthInsuranceSchemaCatalog();
foreach ([
    'zp-111-hoz-xsd' => ['VZP 111 - XSD HOZ', HealthInsuranceSchemaCatalog::HOZ_VZP_4],
    'zp-111-ppz-xsd' => ['VZP 111 - XSD PPZ', HealthInsuranceSchemaCatalog::PPZ_VZP_11],
] as $id => [$label, $schema]) {
    $manifest = $schemas->manifestFor($schema);
    $healthSources[$id] = [
        'kind' => 'file',
        'label' => $label,
        'url' => $manifest['url'],
        'page_url' => $vzpMethodology,
        'pinned_sha256' => $manifest['sha256'],
    ];
}

foreach ([
    'zp-205-hoz-balicek' => ['ČPZP 205 - archiv XSD a vzoru HOZ', 'https://www.cpzp.cz/cdn/file/AT5h76gIrTehI8L0ou2p3oQvJTwdlQMQ.zip', $cpzpFormats],
    'zp-205-ppz-balicek' => ['ČPZP 205 - archiv XSD a vzoru PPZ', 'https://www.cpzp.cz/cdn/file/MXbpnsy7ySdD6zUbQb0YOSS7FI9nWRcV.zip', $cpzpFormats],
    'zp-207-hoz-balicek' => ['OZP 207 - archiv XSD a vzoru HOZ', 'https://www.ozp.cz/web/files/formulare/hromadneOznameniZamestnavatele_v4_0.zip', $ozpForms],
    'zp-207-ppz-balicek' => ['OZP 207 - archiv XSD a vzoru PPZ', 'https://www.ozp.cz/web/files/formulare/prehledPlatbyZamestnavatele_2025_v11_0.zip', $ozpForms],
    'zp-portal-hoz-xsd' => ['Portál ZP - publikované XSD HOZ', $portalZp . 'hoz.xsd', $portalZp],
    'zp-portal-ppz-xsd' => ['Portál ZP - publikované XSD PPZ', $portalZp . 'pppz.xsd', $portalZp],
] as $id => [$label, $url, $pageUrl]) {
    $healthSources[$id] = ['kind' => 'file', 'label' => $label, 'url' => $url, 'page_url' => $pageUrl];
}

foreach ([
    'zp-205-hoz-balicek' => HealthInsuranceSchemaCatalog::HOZ,
    'zp-205-ppz-balicek' => HealthInsuranceSchemaCatalog::PPZ,
    'zp-207-hoz-balicek' => HealthInsuranceSchemaCatalog::HOZ_VZP_4,
    'zp-207-ppz-balicek' => HealthInsuranceSchemaCatalog::PPZ_VZP_11,
] as $id => $schema) {
    $healthSources[$id]['pinned_xsd'] = $schemas->manifestFor($schema)['sha256'];
}

return $healthSources;
