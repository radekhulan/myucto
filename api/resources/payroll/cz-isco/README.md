# Klasifikace zaměstnání CZ-ISCO

Připnutá kopie oficiální **systematické části klasifikace zaměstnání CZ-ISCO**
Českého statistického úřadu. Slouží ke dvěma věcem: našeptávači kódu CZ-ISCO
v kartě pracovního vztahu a k validaci uloženého kódu dřív, než ho ČSSZ odmítne
v podání JMHZ.

## Připnutý stav

| Údaj | Hodnota |
|---|---|
| Verze klasifikace | **2026-02-01** (účinnost od 1. 2. 2026) |
| Právní základ | Sdělení ČSÚ č. 5/2026 Sb. ze dne 16. ledna 2026 |
| Vydavatel | Český statistický úřad |
| Licence | **CC BY 4.0** — [podmínky užívání dat ČSÚ](https://csu.gov.cz/podminky_pro_vyuzivani_a_dalsi_zverejnovani_statistickych_udaju_csu) |
| Staženo | 2026-08-15 |
| Balíček | `cz-isco-2026-02-01-v1` |
| Položek platné verze | **1 992** (10 hlavních tříd, 43 tříd, 130 skupin, 434 podskupin, 1 375 kategorií) |
| Vyřazených kódů | 7 (platily v některém starším vydání) |

| Zdroj | Soubor | Původ | SHA-256 |
|---|---|---|---|
| Systematická část CZ-ISCO 2026-02-01 | `classification-2026-02-01/klasifikace_zamestnani_systematicka_cast_2026_02_01.xlsx` | [csu.gov.cz](https://csu.gov.cz/docs/107516/ae2997c3-bf4b-b7c4-0626-82fb1078e81e/klasifikace_zamestnani_systematicka_cast_2026_02_01.xlsx) | `2f9327f942fc54f3b302003380429501bda94b6d9728502c6a4352bd9d126ad5` |

Kompletní otisky stromu jsou v `SHA256SUMS`.

### Vydání od 1. 1. 2027

Podle [sdělení ČSÚ č. 230/2026 Sb.](https://e-sbirka.gov.cz/sb/2026/230)
platí revize 1.10. Zdrojem nového balíčku `cz-isco-2027-01-01-v1` je
[export ČSÚ iSMS 80156 k 1. 1. 2027](https://apl2.czso.cz/iSMS/do_cis_export?kodcis=80156&typdat=0&datpohl=01.01.2027&cisjaz=203&format=2),
stažený 6. 12. 2026. Obsahuje 1 993 kódů, včetně nové kategorie **21527**,
a název **Sociální pedagogové** pro 23596. Manifest doplňuje sedm historicky
vyřazených kódů z původního XLSX.

Našeptávač, validace smlouvy a kontrola podání vybírají balíček podle data
účinnosti. Před 1. 1. 2027 se nadále používá vydání 2026. Vedle účinnosti
klasifikace dál platí samostatná pravidla číselníků datové věty REGZEC.

**Odvozený obsah:** `classification-2026-02-01/manifest.json` je strojově
vygenerovaný výtah z XLSX, ne originální publikace ČSÚ. Ve smyslu licence
CC BY 4.0 jde o **upravená / odvozená data** a takto je také označeno
(`usage_policy`, `parser_version` v manifestu).

## Proč soubor, a ne databáze

- Klasifikace se mění **sdělením ČSÚ zhruba jednou za rok až dva** (2011, 2018,
  2020, 2022, 2025, 2026) — je to vydání, ne provozní data. Změna má být vidět
  v diffu jako změna otisku, ne jako migrace, kterou je nutné dohnat v každé
  instalaci zvlášť.
- **Žádný SQL dotaz číselník nepotřebuje.** Kód CZ-ISCO se ukládá jako řetězec
  do `payroll_employment_terms.cz_isco_code`; nikde se na číselník nejoinuje ani
  se podle něj neagreguje. Obě čtecí cesty (validace zápisu, našeptávač) běží
  v PHP nad jedním polem v paměti.
- Data jsou **stejná pro všechny nájemce**. V databázi by to byla 1 992 řádků
  duplikovaných do každé instalace a jeden další zdroj pravdy, který se může
  rozejít s repozitářem.
- Stejný postup už projekt používá u externích číselníků JMHZ
  (`api/resources/payroll/jmhz/`) i u číselníku ČINNOSTI pro EPO
  (`api/resources/ciselniky/okec.txt`).

Kdyby přibyl reporting „kolik zaměstnanců v které profesní kategorii" napříč
firmami, kritérium se otočí a číselník se do databáze přesune migrací.

## Obnova po vydání nové verze ČSÚ

1. Stáhni novou systematickou část z
   [klasifikace ČSÚ](https://csu.gov.cz/klasifikace_zamestnani_-cz_isco-)
   nebo z odpovídající verze iSMS do nového adresáře `classification-<účinnost>/`.
2. Přidej zdroj a datum účinnosti do builderu. Staré vydání slouží
   k ověření dřívějších období.
3. `php tools/CzIscoClassificationPackageBuilder.php` postaví oba balíčky. Builder odmítne zdroj
   s jiným otiskem, list s jiným názvem, kód mimo tvar, kategorii bez
   nadřazeného kódu i list, který vrátil podezřele málo řádků.
4. Doplň `SHA256SUMS`, seznam verzí v `CzIscoCodebook` a očekávané počty v
   `api/tests/Unit/Payroll/CzIscoCodebookIntegrityTest.php`.

Builder i runtime jsou **fail-closed**: prázdný nebo osekaný soubor neprojde
kontrolou počtu položek, obsahového hashe ani otisku manifestu.
