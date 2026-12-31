# Číselníky a datový slovník JMHZ

Tento adresář obsahuje připnuté kopie oficiálních podkladů ČSSZ/MPSV, ze kterých
se staví datový slovník, katalog kontrol, scénářová matice a číselníky JMHZ.
Každý balíček je ve vlastním verzovaném adresáři a vedle zdrojů leží
deterministický `manifest.json`, který je jediným čtecím vstupem aplikace.

Připnutý stav pro rok 2026: datový slovník 1.4.1.6, katalog kontrol 1.4.2.12,
datové scénáře 1.4.0.2 a časový registr overlay externích číselníků. Balík pro
rok 2027 je popsán v samostatné kapitole níže. Slovník připíná
**46 číselníků** — 40 vložených se 783 položkami a 6 externích referencí, které
zůstávají prázdné. Overlay k nim doplňuje **6 254 obcí (CISOB)** a
**250 zemí (CZEMALFA)**.

Registry automaticky vybírá neměnný právní balíček podle celého mzdového
období. Vyhláška č. 511/2025 Sb. pokrývá období do 31. 8. 2026, vyhláška
č. 145/2026 Sb. od 1. 9. 2026. Za ověřené se považuje jen období, jehož první
i poslední den pokrývá stejný balíček; samotná kontrola konce nebo začátku by
u nestandardního období překračujícího právní hranici nebyla dostatečná.
Původní overlay ze 13. 8. 2026 se nedistribuuje: jeho zdroje jsou bajtově
shodné s balíčkem do 31. 8. Jeho klíč a SHA-256 zůstávají v registru, takže
uložené provenience s touto identitou se dál ověřují proti období.

| Zdroj | Soubor | Původ | SHA-256 |
|---|---|---|---|
| Datový slovník 1.4.1.6 | `dictionary-1.4.1.6/datovy_slovnik_1.4.1.6.xlsx` | [developers.mpsv.cz](https://developers.mpsv.cz/assets/documents/f389e547-8bc0-4470-9531-f8319ff4d11e/datovy_slovnik_1.4.1.6.xlsx) | `e794a56d3baa48dd876ad45a0deb5b1bb77c17a0cb44a3511e8ef4028be69743` |
| Katalog kontrol 1.4.2.12, revize 17. 12. 2026 | `dictionary-1.4.1.6/Katalog kontrol MH(public)_1.4.2.12.xlsx` | [ČSSZ pro vývojáře JMHZ](https://www.cssz.gov.cz/web/cz/pro-vyvojare-jmhz) | `9f6f9533f00d754a684c7d8c19d73570a05b2a2c9cf4fa53c6842e5bdf09debd` |
| Datové scénáře 1.4.0.2 | `dictionary-1.4.1.6/datove_scenare_interakce_povinnosti_MH_1.4.0.2.xlsx` | [developers.mpsv.cz](https://developers.mpsv.cz/assets/documents/9fad6021-73d0-4914-80c8-609716b5697d/datove_scenare_interakce_povinnosti_MH_1.4.0.2.xlsx) | `cc282115d58a3744348b500a2dcc6eec4a5899b12753ec756f01fe261fd7ff37` |
| CISOB, právní pokrytí do 31. 8. | `external-codebooks-2026-08-31/sb-2025-511-priloha-2-fragment-1093782.ttl` | stejné autoritativní bajty 511/2025 Sb.; samostatný neměnný manifest právního období | `b4f130984c94904d083306b19e47f146e6e703847d315219daf97589a7526d44` |
| CISOB od 1. 9. 2026 | `external-codebooks-2026-09-01/sb-2026-145-priloha-2-fragment-1836642.ttl` | [e-Sbírka, vyhláška č. 145/2026 Sb., příloha č. 2](https://e-sbirka.gov.cz/sb/2026/145/2026-09-01), [OpenData fragment 1836642](https://opendata.eselpoint.gov.cz/esel-esb/právní-akt-fragment/1836642) — **ruční zdroj** | `2263cd58c4dc589e42bc48f13f30db464ffce16e611762364c73f6a1c5bbc003` |
| CZEMALFA (státy) | `external-codebooks-2026-09-01/CIS1186_CS_2026-08-26.csv` | [ČSÚ, číselník 1186](https://apl2.czso.cz/iSMS/cisdet.jsp?kodcis=1186) — **ruční zdroj**; bajtově shodný s otiskem ze 13. 8. | `940d3ebef6d42294da79c7611654a59aef5beead3a48ffbdffdac9d0f1c58886` |

Revize 1.4.2.12 z 17. 12. 2026 upřesňuje kontroly ČSSZ 226 a 372 pro chybějící
a přebytečné součásti, kontrolu záměru slevy 291 řadí k jednotlivému formuláři
zaměstnance a rozšiřuje diagnostiku integrity 348. Zůstává 206 kontrol a 22
parametrů. Hlavičky, slovník a požadavky scénářů pro období roku 2026 se řídí
stejnými verzemi podkladů. Balík má novou identitu, uložená potvrzení běžné
evidence z dřívějšího vydání 1.4.2.12 zůstávají použitelná.

[Devět oficiálních XML příkladů JMHZ27](https://developers.mpsv.cz/api-list/jednotne-mesicni-hlaseni-zamestnavatelu/documentation/ce48e329-1260-4fe6-9fbb-2f39ec5cd36f?version=31f3dce2-a6c8-4ee2-86d5-2ce88133b0b8)
z 27. 12. 2026 prošlo kontrolou proti připnutému XSD 1.5.0.4. Zdrojové příklady
slouží k porovnání struktury při ověřování.

## Externí číselníky pro leden 2027

Dne 16. 12. 2026 jsme porovnali dostupné exporty [ČSÚ 43](https://apl2.czso.cz/iSMS/cisinfo.jsp?kodcis=43)
a [ČSÚ 1186](https://apl2.czso.cz/iSMS/cisinfo.jsp?kodcis=1186) pro 1. a 31. ledna 2027
s přílohou č. 2 vyhlášky č. 145/2026 Sb. a s přibalenými státy. Oba dny jsou shodné.
Všech 6 254 obcí z přílohy má odpovídající kód, u 554782 uznáváme také název Praha
z ČSÚ. Čtyři vojenské újezdy mimo přílohu nepřidáváme. Shoduje se všech 250 států.
Lednový manifest používá stejné zdrojové soubory jako září 2026 a slovník 2027.
Před prvním podáním znovu prověřte případné změny vyhlášené po datu stažení.

Dne 31. 12. 2026 jsme totéž porovnání zopakovali pro 28. února a 31. srpna 2027.
Exporty ČSÚ 43 i 1186 jsou shodné s lednovými a e-Sbírka neeviduje novelu ani zrušení
vyhlášky č. 145/2026 Sb. Podle § 24 zákona o obcích se obce slučují a oddělují jen
k 1. lednu. Balík `external-codebooks-2027-02-01` proto platí do 31. 8. 2027,
od 1. září obvykle nastupuje nová vyhláška. Na blížící se konec pokrytí upozorní
`tools/check-payroll-codebook-horizon.php`.

```sh
php tools/JmhzExternalCodebookPackageBuilder.php api/resources/payroll/jmhz/external-codebooks-2026-09-01 api/resources/payroll/jmhz/external-codebooks-2027-01-01/manifest.json january-2027
php tools/JmhzExternalCodebookPackageBuilder.php api/resources/payroll/jmhz/external-codebooks-2026-09-01 api/resources/payroll/jmhz/external-codebooks-2027-02-01/manifest.json february-2027
```

## Balík specifikace pro rok 2027

Vedle balíku 2026 leží balík `dictionary-1.5.0.4` pro vykazovaná období od
1. 1. 2027. Právním podkladem je vyhlášené [nařízení vlády č. 235/2026 Sb.](https://e-sbirka.gov.cz/sb/2026/235),
které mění nařízení vlády č. 417/2025 Sb. Technické přílohy v tabulce jsou
verze zveřejněné MPSV k 11. 12. 2026. Klíč balíku je
`jmhz-xsd-1.5.0.4_dictionary-1.5.0.4_controls-source-1.5.0.5_manifest-v1`,
otisk manifestu slovníku
`a14b6e05f548baf92c2e08bbd785f860340c7cb0c1a733c5da26b921fccd1d36`.

Pro REGZEC27 lze v údaji o občanství (10067) uvést `XX` u osoby bez státní
příslušnosti. Toto rozšíření se řídí [odpovědí MPSV č. 27 k NV2027](https://developers.mpsv.cz/api-list/jednotne-mesicni-hlaseni-zamestnavatelu/documentation/c44a3b8d-fb04-4c28-acf6-01bd06a7a88a?version=31f3dce2-a6c8-4ee2-86d5-2ce88133b0b8).
Číselník států pro jiné atributy a hodnoty pro REGZEC25 se řídí svými původními pravidly.

| Zdroj | Soubor | Původ | SHA-256 |
|---|---|---|---|
| Datový slovník 1.5.0.4 | `dictionary-1.5.0.4/datovy_slovnik_1.5.0.4.xlsx` | [developers.mpsv.cz](https://developers.mpsv.cz/assets/documents/41328cb2-5eda-40f3-8c5e-140db4b33710/datovy_slovnik_1.5.0.4.xlsx) | `ac278ac5c4c950d871beedb5d69ca52530e0b6363252a9070f0b226876ee456d` |
| Katalog kontrol 1.5.0.5 | `dictionary-1.5.0.4/Katalog kontrol MH(public)_1.5.0.5.xlsx` | [developers.mpsv.cz](https://developers.mpsv.cz/assets/documents/2ad8ffe5-95cb-44d6-9852-70395a5c0244/Katalog%20kontrol%20MH%28public%29_1.5.0.5.xlsx) | `6acb2b081dfb02c7ab74ea4be08b673b725bb32d0c6f83550a221472cab1a1f3` |
| Datové scénáře 1.5.0.4 | `dictionary-1.5.0.4/datove_scenare_interakce_povinnosti_MH_1.5.0.4.xlsx` | [developers.mpsv.cz](https://developers.mpsv.cz/assets/documents/abd6b3a0-4937-4328-9814-7c7fc8582f59/datove_scenare_interakce_povinnosti_MH_1.5.0.4.xlsx) | `ec68ad8660073da8955d9b003d6d188e47515991c49851c5eebb9ec89a35c043` |
| Definice externí datové věty REGZEC 1.5.0.4 (dokumentace) | `edv-1.5.0.4/Definice externí datové věty_1.5.0.4.xlsx` | [developers.mpsv.cz](https://developers.mpsv.cz/assets/documents/ce2a42f1-26e0-426c-8584-f9e5bc687c56/Definice%20extern%C3%AD%20datov%C3%A9%20v%C4%9Bty_1.5.0.4.xlsx) | `c637cd81f31eff4101f63e10bcd860fd45b2918330d8ca160b9f190e253b906f` |

Slovník 2027 má 454 atributů (27 nových, 15 zrušených proti 2026, mezi nimi
10267, 10292 až 10296, 10310, 10347, 10411, 10412, 10416, 10418 a 10531 až
10533), 45 číselníků (krajské GFŘ pracoviště přestaly být číselníkem; 7
externích referencí zůstává prázdných) a 597 položek. Katalog kontrol má 221
kontrol, proti roku 2026 přidává 19 a ruší 57, 109, 267 a 282. Scénáře 2027
přidávají interakce IN38 až IN43 (celkem 43). V sešitu scénářů zůstávají tři
atributy (10255, 10407, 10258) bez povinnosti ve dvou scénářích a v IN06;
builder je vede jako `unspecified` a jako anomálii `blank_requirement_cells`,
nikdy jako nepovinné.

Kontroly verze 2027 načítá `JmhzControlSourceCatalog::loadFor(JmhzSpecVersion::V2027)`
a vykonává tentýž evaluator s ročníkem 2027 (`JmhzScenario1ControlValidator::create(…,
JmhzSpecVersion::V2027)`). Projekce atributů čte XML ve jmenných prostorech `/2027`
přes slovník 1.5.0.4 a XML jiného ročníku odmítne kódem
`jmhz_projection_version_mismatch`. Kontrola 389 hlídá kombinace kolektivních smluv,
390 povinné datum podpisu. Kontrola 385 zakazuje stát u domácí adresy.
Matice z 10. 12. 2026 ruší IN32 a IN33. U běžného zaměstnání je rozpad
mzdy včetně úhrnu příplatků povinný i při nulové mzdě. Počet směn 10580
je v IN42 nepovinný. Slovník a XSD dovolují záporné 10268 a 10328.

Balík staví tytéž buildery jako balík 2026, jen s volbou `--profile=2027`
(profily a připnuté hashe jsou v `tools/jmhz-spec-package-profiles.php`):

```
php tools/JmhzDictionaryPackageBuilder.php <slovník.xlsx> <katalog.xlsx> <výstup> --profile=2027
php tools/JmhzControlCatalogPackageBuilder.php <katalog.xlsx> <výstup>/control-manifest.json --profile=2027
php tools/JmhzScenarioRequirementPackageBuilder.php <scénáře.xlsx> <výstup> --profile=2027
php tools/JmhzEdvSourcePackageBuilder.php <edv.xlsx> <výstup>
```

Zdroje musí mít v adresáři plné oficiální názvy bez předpony GUID. Bez volby
`--profile` stavějí buildery balík 2026 bajtově stejně jako dřív. EDV balíček
je jen dokumentace, aplikace z něj za běhu nic nečte; jeho manifest souhrnně
připíná list Changelog (78 záznamů verzí 1.5 až 1.5.0.4).
Postup obnovy při nové verzi podkladu je stejný jako níže: nové soubory se
nejdřív připnou v profilu (hash, verze, počty) a teprve pak se balík postaví.

## Obnova

```
pwsh -File cmd\download-jmhz-codebooks.ps1            # Windows
cmd\download-jmhz-codebooks.cmd
bash cmd/download-jmhz-codebooks.sh                   # Linux
```

Volby (platí pro všechny tři obálky):

| Volba | Význam |
|---|---|
| *(bez voleb)* | Stáhne, ověří a atomicky nainstaluje připnuté zdroje. |
| `--verify` | Jen ověří strom na disku; nic nestahuje ani nezapisuje. |
| `--candidate=ADRESÁŘ` | Stáhne kandidáta mimo připnutý strom a nic nenainstaluje. |
| `--diff=SOUBOR --report=SOUBOR` | Porovná připnutý a kandidátský `manifest.json` a zapíše strojový report změn. |

Návratový kód `0` znamená beze změny, `3` nalezenou změnu (kandidát nebo diff)
a `1` jakoukoli chybu ověření. Při chybě se na disku nemění nic.

## Co downloader vynucuje

Manifest `tools/jmhz-codebook-sources.php` připíná u každého zdroje verzi,
oficiální URL, SHA-256, přesný počet bajtů, povolený typ obsahu a očekávaný
podpis souboru. U výsledných katalogů připíná navíc verzi schématu, identitu
balíku, `manifest_sha256`, očekávané počty položek a seznam číselníků, které
musí zůstat prázdnou externí referencí.

Downloader fail-closed odmítne:

- jiný host, schéma, port nebo cestu než připnutou cestu k archivu MPSV,
  a to i po přesměrování (protokolově relativní i mimo-hostový cíl);
- obsah přes velikostní limit, s jiným `Content-Type` nebo bez očekávaného
  podpisu (`PK\x03\x04` u XLSX, čistý UTF-8 bez BOM u textových zdrojů);
- jiný SHA-256 nebo jiný počet bajtů, než je připnuto;
- katalog, jehož `manifest_sha256` nesedí na kanonický otisk vlastního
  `payload`, který má jinou identitu balíku, jinou verzi schématu, jiné počty
  položek nebo neodkazuje na připnutý základní balík;
- jakýkoli ze šesti externích číselníků, pokud přestane být prázdnou externí
  referencí — hodnoty se pro ně nikdy nedoplňují;
- soubor, který v manifestu chybí, na disku chybí nebo nesedí na hash zapsaný
  přímo v `payload.sources`.

Instalace proběhne až po ověření všech zdrojů i katalogů, a to atomickým
přejmenováním připraveného stromu; při jakékoli chybě zůstane připnutý strom
beze změny. Soubor `SHA256SUMS` je deterministický katalog obsahu celého
adresáře (bez sebe sama a bez `.md`); neobsahuje čas stažení ani lokální cesty.
Aby ho Git předával bajt po bajtu, drží kořenový `.gitattributes` konce řádků
i binární režim pro `*.xlsx`, `*.csv`, `*.ttl`, `*.json` i pro `SHA256SUMS`.

## Past: NFC vs. NFD v názvech na blob storage MPSV

Blob storage MPSV míchá klíče v obou normalizacích Unicode. Soubor
`Seznam zaměstnanců.csv` je například dostupný **jen** pod klíčem v NFD —
požadavek na `…Seznam%20zam%C4%9Bstnanc%C5%AF.csv` (NFC) vrací
`404 The specified blob does not exist`, zatímco
`…Seznam%20zame%CC%8Cstnancu%CC%8A.csv` (NFD) vrací `200`. Downloader proto
každou URL nejdřív ověří v připnuté podobě a při 404/410 zkusí druhou
normalizaci; když neexistuje ani jedna, běh fail-closed skončí. Převod nepoužívá
`ext-intl` (na cílových strojích chybí), ale uzavřenou tabulku českých znaků —
název se znakem mimo tabulku se odmítne, místo aby se tiše přeložil špatně.
Chování je zafixované fixturou `api/tests/Fixtures/Payroll/jmhz-mpsv-blob-normalization.json`,
která nese skutečně naměřené stavové kódy; testy nechodí na síť.

## Detekce změn (report)

`JmhzCodebookManifestDiff` porovná připnutý a čerstvě postavený `manifest.json`
a vypíše strojově čitelný report `jmhz-codebook-change-report.v1`: přidané,
odebrané a změněné kódy položek po číselnících (u změněných včetně `row_hash` a
obou popisků), přírůstek a úbytek celých číselníků a identitu obou stran včetně
`versions`, `snapshot_date` a `counts`. Report se **nikdy neaplikuje
automaticky** — je to podklad pro člověka. Neukládá se do databáze a za běhu
aplikace se z něj nečte.

Kandidátský `manifest.json` vzniká spuštěním
`tools/JmhzDictionaryPackageBuilder.php` (resp.
`JmhzExternalCodebookPackageBuilder.php`) nad staženými zdroji. Buildery mají
vlastní připnuté SHA-256, takže nad novou verzí podkladu vědomě selžou —
to je ta lidská brána. Při shodné verzi vyrobí bajtově identický manifest, což
je zároveň kontrola, že se generování nerozešlo se zdrojem.

## Postup při nové verzi podkladu ČSSZ/MPSV

1. `--candidate=ADRESÁŘ` stáhne nové soubory mimo připnutý strom (kód `3`).
2. Aktualizovat SHA-256 a počty bajtů v builderech a nechat je postavit
   kandidátský `manifest.json`.
3. `--diff` proti připnutému manifestu a projít report změn.
4. Teprve po odsouhlasení přepnout `tools/jmhz-codebook-sources.php` (URL,
   verze, hash, počet bajtů, `manifest_sha256`, počty položek), aktualizovat
   tuto tabulku i testy a spustit obnovu bez voleb.

Změna URL, verze, kontrolního součtu, počtu položek nebo seznamu externích
referencí musí být vědomá. Manifest ověřuje původ a integritu; nenahrazuje
verzovaná aplikační business pravidla ani odborné legislativní ověření.

## Změny kontrol ve verzi 1.4.2.12

Katalog z 11. 12. 2026 obsahuje 206 kontrol. Kontrola 333 se opět týká
data přijetí první pojistné části se slevou za leden až březen 2026.
Příznak primárního vztahu nadále ověřuje kontrola 332.
Nové kontroly 372, 375 a 376 porovnávají podání s registrem zaměstnanců
a ověřují přijetí souhrnné a pojistné části. Rozhoduje evidence ČSSZ.

## Změny kontrol ve verzi 1.4.2.10

- **Kontrola 22** (DIS, nepropustná, kód chyby 20022) hlídá duplicitu GUID
  podání: idPodani použité s jiným variabilním symbolem nebo za jiné období
  a shodné řádné (R) nebo stornovací (S) podání, které už ČSSZ má. Rozhoduje
  o tom evidence ČSSZ, proto je vedena jako `not_evaluable`. Kdyby zůstala bez
  vykonávací implementace, zablokovala by jako nepokrytá každé podání.
  Protokol, jehož jedinou chybou je varianta 3 nebo 4 (shodné R nebo S už
  existuje), aplikace nebere jako zamítnutí, ale jako doklad, že originál
  podání u ČSSZ je.
- **Kontrola 290** (cJMHZ, propustná) platí nově pro jakékoli podání po
  zákonné lhůtě a porovnává slevu s posledním akceptovaným hlášením podaným
  v lhůtě i po ní. Lokálně se vyhodnotí, zda dopadá (po splatnosti pojistného
  a se slevou 10032 nad nulou); v tom případě je to varování, které je nutné
  při zmrazení výslovně potvrdit.
