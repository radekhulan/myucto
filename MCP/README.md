# MyÚčto MCP server

MCP server (Model Context Protocol) nad veřejným REST API MyÚčta. Zpřístupní
AI klientovi — Claude Code, Claude Desktop, IDE rozšíření — **fakturaci,
mzdové údaje a vstupy, zakázky, dokumenty, knihu jízd, e-shop se skladem a statistiku**.

Uživatelský návod včetně příkladů dotazů je přímo v aplikaci:
**Nastavení firmy → MCP server**. Tenhle soubor je technická poznámka k repozitáři.

## Co server umí a co záměrně ne

| Oblast | Rozsah |
|---|---|
| Fakturace | čtení, koncepty vydaných a přijatých faktur včetně účtů, předkontací, členění DPH a dimenzí položek, vystavování, odesílání, evidence úhrad, upomínky, zápočet dobropisu, vratka, oprava nároku na odpočet přijaté faktury, náhled zaúčtování; archiv PDF, položky, aktivita, štítky, vazby na sklad a hromadné kopie do konceptů; čtení odpočtových řádků záloh, zdrojů přijatých faktur a souvisejících dokumentů; návrh a vytvoření konceptu skladové příjemky z přijaté faktury; storno jen nezaúčtovaného dokladu |
| Číselníky dokladů | **jen čtení** (`src/codebook-tools.mjs`): kategorie tržeb, členění DPH, předkontace, číselné řady, brandingové profily, pravidla klasifikace nákladů, měrné jednotky, státní svátky, platné sazby DPH k datu, sazby OSS a činnosti NACE |
| Výkazy práce a materiálu | přidání a odebrání řádků u konceptu faktury, automatická hodinová sazba |
| Zakázky | čtení i zápis — založení, úprava, archivace a rozpočty; čtení ziskovosti a výchozích dimenzí |
| Dokumenty | metadata, fulltext a omezené čtení vytěženého textu; úprava názvu, popisu, tagů, vazeb a složky; složky (seznam, založení, přejmenování a přesun), tagy, soubory dokumentu, našeptávač vazeb; nahrání a stažení originálu. Přesun do koše a obnova dokumentů i složek, stažení konkrétního souboru, změna primárního souboru |
| Požadavky na doklady | čtení; založení (i k bankovnímu pohybu), uzavření, znovuotevření a potvrzené zrušení požadavku |
| Banka | výpisy a jejich transakce, zůstatky účtů, přehled a detail pohybů napříč účty, kandidáti párování (i sloučená úhrada), volné platby k dokladu, náhled zaúčtování. Zápis zahrnuje spárování s jedním i více doklady, zrušení párování nezaúčtovaného pohybu, ignorování, přijetí a zamítnutí návrhu, koncept přijaté faktury z odchozí platby a skupinu volných pohybů k jedné faktuře s verzovaným náhledem. Čtení zahrnuje vlastní účty, pravidla banky, vyúčtování GoPay a dostupná PDF výpisů (`src/bank-tools.mjs`). Lokální plný zápis umožňuje po potvrzení zaúčtovat volný pohyb a uložit původní částku v jiné měně |
| Partneři | čtení i zápis karty; bankovní účty partnera, ověření DIČ ve VIES a účtů zveřejněných v registru plátců DPH, zakázky klienta, duplicitní karty, archivace, čtení výchozích dimenzí (`src/client-tools.mjs`); smazání karty ne |
| Kniha jízd | čtení i zápis — vozidla, jízdy, tankování, šablony cest a stavy tachometru. Čtení zahrnuje kontrolu návaznosti kilometrů, kandidáty na podklady tankování a daňový souhrn. Jednotlivá tankování lze přiřadit k existujícím dokladům |
| Pohledávky a závazky | zaplacené / nezaplacené / po splatnosti, stáří pohledávek |
| Daně | **jen čtení** — odhad DPH (měsíc i kvartál), KH, SH, daň z příjmů, kalendář, kontroly před podáním DPH (změny po podání, § 46, § 74b, koeficient, spojené osoby), detail podání s platebními údaji, odhad daně OSVČ, rozhodnutí FÚ o zálohách, roční daňové konstanty, evidence a archiv OSS s rekonciliací, doklady podaného KH a náhled obnovení daně podle § 46 |
| Účetnictví | obratovka, rozvaha, výsledovka, hlavní kniha, saldo, deník a kontext zápisu, zápisy faktury, otevřené položky, fronty zaúčtování (ruční i banka), nálezy kontrol období, karty účtů, interní doklady, účetní šablony, související přílohy, plány časového rozlišení, náhledy uzávěrky a rozdělení výsledku, vypořádání DPH a měsíční přehled pro klienta (`src/accounting-read-tools.mjs`). Lokální plný zápis umožňuje po potvrzení vytvořit také ruční zápis deníku |
| Pokladna a majetek | **jen čtení** — pokladny, pokladní doklady, pokladní kniha s průběžným zůstatkem; majetkové karty včetně inventární karty PDF a plánů odpisů, souhrny neodpisovaného majetku a drobný majetek (karty, soupis, pohyby, náklad 501), přijaté faktury na majetek bez karty |
| Ostatní pohledávky a závazky | čtení včetně kandidátů banky, kontačních profilů a historie úhrad. Založení a úprava konceptů v CZK a EUR, splátkový kalendář, opakování a import EUR plánu z Dokumentů. Párování a storno EUR bankovní úhrady vyžadují výslovné potvrzení a token s plným zápisem `system_write` (`src/other-item-tools.mjs`) |
| SVJ | **jen čtení**: registr a předpisy, karta jednotky s hrubými pohledávkami a oddělenými kredity, doložené role dlužníků a ručitelů, historie úhrad, osobní saldo a rekonciliace |
| Neziskové organizace | **jen čtení**: souhrny podkladů daňového posouzení, potvrzené posouzení, evidence zdrojů a čerpání a členské sestavy |
| Dimenze | **jen čtení**: typy a hodnoty, zisk a roční statistika, nepřímé cash flow, filtry výkazů a deníku, přiřazení dokladů, výchozí dimenze a kontrola pravidel; zápis dimenzí je dostupný jen u konceptů vydaných a přijatých faktur a ostatních pohledávek a závazků |
| Statistika | tržby, zisk, trendy, top odběratelé i dodavatelé, cash flow, platební morálka |
| Všechny firmy | **jen čtení**: manažerské součty za přesné období, vývoj, roční predikce, prognóza toků, zůstatky a rizika přístupných firem přes `group_dashboard`; původní měny i samostatný přepočet CZK |
| E-shop a sklad | **čtení i zápis** — zboží a obsah karet, ceny, dodavatelé, média, kategorie, číselníky, sklady, příjemky/výdejky/převodky, inventury, balení, individuální ceny a cenové hladiny, sady, master produkty a varianty, údaje šarží, lokace, prodejní objednávky, vychystání a cyklické inventury. Nacenění pro odběratele je čtecí |
| Ceník služeb | **jen čtení** — položky, ceny po měnách, individuální ceny zákazníků a výsledná cena (jen firmy bez skladového modulu) |
| Mzdy | čtení osob, běhů a výsledků po zaměstnancích; změna sjednané mzdy od data se zachováním historie, mzdové vstupy, přesčasy a nové absence; schvalování absencí a řízení mzdového běhu, platby, podání a dokumenty jsou zakázané |
| Hledání | globální vyhledávání napříč odběrateli a doklady |

Vytvoření náhledu cenové matice zakládá úlohu na pozadí a vyžaduje oprávnění
k zápisu. Změnu cen spustí až potvrzené použití hotového náhledu.

Dotazy do VIES a registru zveřejněných účtů plátce DPH vyžadují přístup
v rozsahu **Čtení a zápis**. Vrací údaje z registru.

Mzdové nástroje zachovávají rozlišení sjednání: `remuneration_type: null`
znamená dosavadní režim, `monthly` výslovné měsíční a `hourly` hodinové
odměňování. `create_payroll_person` zakládá osobu bez změny tohoto režimu;
volitelná `monthly_gross` je měsíční částka v korunách. Hodinové podmínky se
nastavují na kartě vztahu ve webu. `get_payroll_person` vrací sazbu v haléřích
(`hourly_rate_minor`), její druh podkladu a označení dokumentu v historii
podmínek. Sazba není průměrný ani pravděpodobný výdělek. `change_payroll_salary`
mění jen měsíční částku; u hodinového vztahu skončí s vysvětlením a žádný
zápis neprovede. Režim `null` při změně měsíční mzdy zůstává zachován.

E-shopová a skladová vrstva je naopak **obousměrná** — pohyb je dohledatelný ve
skladové knize a zaúčtovaný doklad jde stornovat protidokladem, takže je chyba
napravitelná v aplikaci. Mazání, storno dokladu a uzavření inventury přesto
vyžadují `confirm: true`: první volání nic neprovede a jen vrátí, čeho by se
změna týkala (`destructive: true` u nástroje, `destructiveHint` v anotaci).
Import zboží z XLSX/CSV v katalogu není, má v aplikaci průvodce s náhledem.

Soubory (`src/file-tools.mjs`): stažení PDF a ISDOC vydané faktury, příloh, PDF
přijaté faktury a originálu dokumentu; nahrání přílohy faktury, PDF přijaté
faktury, dokumentu a obrázku ke zboží a založení přijaté faktury z ISDOC. Nahrání
bere obsah v `content_base64`, nebo veřejnou adresu v `content_url`, ze které si
server soubor stáhne sám (`src/url-file.mjs`: jen http(s), odmítnutí neveřejných
adres i po překladu DNS a u každého přesměrování, nejvýš 5 přesměrování, 30 s).
Klient skládá multipart v paměti a stažený soubor vrací jako obrázek, vložený
prostředek nebo base64. Strop je `MYUCTO_MAX_FILE_MB` (výchozí 10 MB), serverový
MCP 5 MB (`McpFileLimits` v PHP).

Přímé účetní a daňové mutace běžným tokenem omezuje server
(`ApiScopeMiddleware::BEARER_READ_ONLY` → `403 token_write_forbidden`).
Mezi povolené změny patří koncepty ostatních pohledávek a závazků (včetně jejich dimenzí a připojené
smlouvy), dimenze konceptu vydané a přijaté faktury a analytické účty účtové osnovy
(`create_analytic_account`, `update_analytic_account`), které server povoluje
výčtem metoda a cesta (`BEARER_WRITE_EXCEPTIONS`); do deníku nic nezapisují.
Syntetické účty a mazání účtů zůstávají ve webovém rozhraní. Storno a zrušení
storna zaúčtované faktury odmítnou nástroje i server (`SessionOnlyAccountingAct`),
protože by stornovaly nebo mazaly zápis v deníku.

Lokální `.mjs` nabízí jednotlivé účetní zápisy z `src/local-accounting-tools.mjs`
po zapnutí `MYUCTO_ENABLE_ACCOUNTING_WRITES=1` a se stávajícím tokenem s již
povoleným plným zápisem (`system_write`). Firma je vázaná na token nebo zvolená
pomocí `MYUCTO_SUPPLIER_ID`. Ruční zaúčtování bankovního pohybu, uložení původní
částky v jiné měně a ruční zápis deníku vyžadují souhlas s konkrétním náhledem.
Nástroj opakuje čtení podkladů při potvrzení a jednorázový náhled před zápisem
spotřebuje. Podrobnosti jsou v [kapitole 105](../manual/105_MCP_server.md).

Úprava konceptu faktury posílá položky zpět celé, server je nahrazuje (DELETE +
INSERT). Seznamy polí položek (`INVOICE_ITEM_FIELDS`, `PURCHASE_ITEM_FIELDS`) proto musí znát každý sloupec, který server ukládá; hlídá
to `test/item-field-coverage.test.mjs` proti `db/schema.snapshot.json`. Nový sloupec
tabulky položek přidej do seznamu, nebo do výjimek testu se zdůvodněním. Položky
nesou i své `id`, podle kterého server drží vazbu na výkaz práce a dimenze položek
po vložení nebo odebrání řádku. Úpravy poznámek, splatnosti, šablony pravidelné
fakturace a samotného rozpisu plateb používají částečný PUT bez položek.

V aplikaci a u tokenu s plným zápisem může na párování banky navázat
zaúčtování úhrady podle politiky firmy. Pro API token bez plného zápisu
(`RequestAuthorization::isRestrictedBearer`) vrátí `posting: {action: "deferred",
reason: "api_token"}`, čekající návrhy kontace pohybu odloží a spárovaný pohyb
zaúčtuje uživatel v aplikaci nebo ranní přepočet fronty (`cron-automation-digest`,
`StaleSuggestionSweep`) podle politiky automatického účtování firmy. Pohyb, který
už má zápis v deníku, token nepřepáruje ani neodpáruje (`403 token_write_forbidden`)
a zrušení párování úhrady zálohy také ne. Zrušení zaúčtování, přepárování výpisu,
nahrání a smazání výpisu nebo hromadné vyhodnocení patří do aplikace.

Karta SVJ (`property_receivable_card`) vyžaduje `unit_id`, `as_of` a `known_at` včetně
času a offsetu. Vrací doložený historický stav podle tehdejší znalosti. Zachovejte
`null`, `precision`, `review_required` a `coverage`: neúplný podklad neznamená nulový
dluh. Popisky osob a jednotek se načítají z aktuálních číselníků. Pohledávky a kredity nesčítejte do jediného čistého salda. `source_snapshot_hash`
je otisk původní doménové projekce před kurátorováním, nikoli odpovědi MCP.

Operace (`list_property_payment_operations`) jsou vzestupné a `next_cursor` patří do
`after_id`; potvrzená workflow (`property_payment_history`) jsou sestupná a kurzor
patří do `before_id`. Obě stránky mají `limit` 1 až 100, výchozí 25. Částky workflow
odpovídají okamžiku potvrzení, nikoli dnešní dostupnosti kreditu. Rekonciliace
(`property_receivable_reconciliation`) používá účetní datum a současnou znalost
účetnictví (`current_ledger`), nepřebírá historickou znalost z karty. Karta a
rekonciliace interně načítají historii celé firmy i při omezení na jednu jednotku.
Karta není stránkovaná a limit operací neomezuje počet jejich alokací. Tyto výstupy
nejsou potvrzením dluhu ani oprávněním k zápisu; ABO soubory a platební dispozice
přes tyto nástroje nejsou dostupné.

## Instalace

Dvě varianty; obě vyžadují **Node ≥ 20** (server běží na globálním `fetch`).
Pokud Node není nainstalovaný: Windows —
`winget install --id OpenJS.NodeJS.LTS --exact`; macOS — `brew install node`.

### A) Hotový build z distribuce — doporučeno pro uživatele

Ve vydané distribuci už je `MCP/dist/myucto-mcp.mjs` přiložený. Nic se
nesestavuje ani neinstaluje; server se spustí přes
`node MCP/dist/myucto-mcp.mjs`. Soubor lze také zkopírovat kamkoliv.

Buildovací příkazy jsou potřeba jen při práci přímo se zdrojovým repozitářem
nebo po úpravě MCP serveru:

```bash
pwsh -File cmd/build-mcp.ps1      # Windows
./cmd/build-mcp.sh                # Linux / macOS
```

Výsledkem je stejný jednosouborový server bez externích závislostí. Odpadá
`npm install` i `node_modules`, a s nimi typická chyba „nainstaloval jsem to
jinam, než ukazuje konfigurace asistenta".

> **Build NEODSTRAŇUJE potřebu Node.** Je to pořád JavaScript, jen bez externích
> závislostí. Samostatný spustitelný soubor bez Node by znamenal přibalit celý
> runtime (desítky MB), což pro tenhle nástroj nedává smysl.

Ve vydaných balíčcích je build přiložený (`MCP/dist/`) a k release je navíc
připnutý jako samostatný asset `myucto-mcp-<verze>.mjs` — viz
`.github/workflows/docker-publish.yml`.

### B) Přímo ze zdrojáků — pro vývoj

```bash
cd MCP
npm install
node src/index.mjs
```

## Registrace v Claude Code

```bash
claude mcp add myucto \
  --env MYUCTO_API_URL=https://ucto.firma.cz/api/v1 \
  --env MYUCTO_API_TOKEN=mi_pat_vas_token \
  -- node /cesta/k/myucto.cz/MCP/dist/myucto-mcp.mjs
```

Token se generuje v aplikaci: **Nastavení firmy → API tokeny → Nový token**.

## Proměnné prostředí

| Proměnná | Povinná | Výchozí | Význam |
|---|---|---|---|
| `MYUCTO_API_URL` | ano | — | Základ API, musí končit `/api/v1` |
| `MYUCTO_API_TOKEN` | ano | — | Token `mi_pat_…` |
| `MYUCTO_SUPPLIER_ID` | ne | — | Firma pro token nevázaný na jednu firmu |
| `MYUCTO_READ_ONLY` | ne | `0` | `1` = zápisové nástroje se vůbec nenabídnou |
| `MYUCTO_ENABLE_ACCOUNTING_WRITES` | ne | `0` | `1` = nabídne potvrzované účetní operace s již povoleným plným zápisem a určenou firmou |
| `MYUCTO_MAX_RPS` | ne | `8` | Strop požadavků za sekundu |
| `MYUCTO_MAX_CONCURRENT` | ne | `3` | Souběžná volání |
| `MYUCTO_TIMEOUT_MS` | ne | `30000` | Timeout jednoho požadavku |
| `MYUCTO_MAX_FILE_MB` | ne | `10` | Strop staženého i nahraného souboru v MB (nejvýš 50) |
| `MYUCTO_SYSTEM_CA` | ne | `1` | Načíst certifikační autority z OS; `0` = nenačítat |
| `MYUCTO_INSECURE_TLS` | ne | `0` | `1` = neověřovat HTTPS certifikát (JEN vývoj) |

Stropy `MAX_RPS` / `MAX_CONCURRENT` nejsou kosmetika: API sdílí PHP procesy
s běžícím webem, takže agent bez omezení zpomalí i normální uživatele.
Nezávisle na nich platí serverový rate limit tokenu.

## Vlastní / firemní HTTPS certifikát

Node má vlastní seznam kořenových autorit a systémové úložiště ve výchozím stavu
**nečte** — instance s firemním certifikátem tedy v prohlížeči funguje, ale
`fetch` na ni spadne na `unable to verify the first certificate` a chyba přijde
jako obyčejné selhání spojení („server neodpovídá"). Server proto při startu
systémové autority načte sám (`tls.setDefaultCACertificates`, Node 22.15+)
a výsledek vypíše na stderr:

```
MyÚčto MCP v1.0.0 připojen — 195 nástrojů, API https://…/api/v1; TLS: +134 systémových certifikátů
```

Zbylé příčiny selhání: neúplný řetěz (chybí mezilehlý certifikát — oprava patří
na webserver), starší Node (`NODE_OPTIONS=--use-system-ca` / `NODE_EXTRA_CA_CERTS`),
nebo certifikát vydaný jinou než nainstalovanou autoritou. `MYUCTO_INSECURE_TLS=1`
je až poslední možnost a jen pro vývoj.

## Výkazy práce — poznámka k návrhu

`PUT /invoices/{id}/work-report` **nahrazuje celý výkaz**, ne jen přidává řádek.
Nástroje `add_work_report_entry` / `add_work_report_material` proto výkaz nejdřív
načtou, přidají řádek a pošlou zpět kompletní seznam — jinak by přidání jedné
hodiny smazalo všechno ostatní.

Hodinová sazba se odvozuje v pořadí *poslední řádek výkazu → zakázka → odběratel
→ výchozí sazba firmy* (`resolveHourlyRate`). Nulová hodnota se bere jako
nevyplněno a jde se o úroveň výš. Sazbu DPH materiálu naopak **neodvozujeme** —
buď je ve výkazu, nebo si ji nástroj vyžádá; špatná sazba se propíše do přiznání.

`resolveDraftInvoice` dohledá doklad podle názvu zakázky nebo odběratele.
Při víc než jednom kandidátovi **záměrně selže s výpisem možností** místo výběru
prvního — zápis hodin na cizí doklad je horší než doptání se.

## Struktura

```
src/index.mjs   vstupní bod — konfigurace, MCP handshake
src/local-call.mjs  volání nástroje v lokálním serveru, mapování chyb
src/tool-args.mjs   ověření argumentů proti inputSchema (obě cesty, i serverový MCP)
src/client.mjs  HTTP klient — throttling, retry, hlavičky, serializace query
src/tools.mjs   katalog nástrojů (jediné místo, kam se registruje nový nástroj nebo modul);
                moduly agend: bank-tools, client-tools, accounting-read-tools,
                invoice-tools, purchase-tools, codebook-tools, document-dimension-tools …
src/tool-schema.mjs  stavební kameny schémat a čtecích nástrojů pro moduly agend
test/           automatické testy katalogu a bezpečných zápisových vzorů
```

Argumenty se před `run()` ověří proti `inputSchema` (`additionalProperties: false`
je povinné), takže `run()` dostane jen deklarované parametry. Hodnotu z argumentů
skládanou do cesty API vždy obal `seg()` z `tool-shared.mjs`.

Každý nástroj je jeden záznam v `TOOLS`. Příznak `write: true` vyžaduje rozsah
Čtení a zápis a skryje nástroj v režimu jen pro čtení. Dotaz, který tento rozsah
vyžaduje a data nemění, může mít zároveň `mutatesData: false`.
`destructive: true` navíc u mazání a nevratných kroků; k tomu patří `confirm: CONFIRM`
ve schématu a `confirmed()` / `requireConfirm()` v `run()`, které bez potvrzení
místo zápisu vrátí náhled dotčeného záznamu.

Každý nástroj má přímo u definice deklaraci `api`, například
`api: [['GET', '/api/invoices/{id}'], ['PUT', '/api/invoices/{id}/work-report']]`.
Uvádějte všechny operace včetně podmíněného dohledávání v pomocných funkcích;
každá operace mimo GET vyžaduje `write: true`. Nástroje, které nejsou převedené
do klientského katalogu nebo API této instalace nevolají, mají výslovné
`api: false` a `apiReason`. Na klientské doméně se nikdy nenabídnou.

`npm run generate:api` v `MCP/` vytvoří `src/tool-api.generated.json`; tento
manifest se commituje a neupravuje ručně. PHP jej načítá bez Node a podle
stávající mapy API oprávnění, pravidel klientské domény a role uživatele posoudí
každou operaci. Chybějící nebo poškozený manifest znamená prázdný katalog.
Rozsah tokenu dále omezí nabídku v serverovém MCP. Při běhu se všechna práva
a vazba na firmu ověřují znovu v API.

Týž příkaz vytvoří i `src/tool-routes.generated.json` s routami **všech**
nástrojů. Nástroje s deklarací `api` ji přebírají, u nástrojů s `api: false`
se operace zaznamenají ze syntetických scénářů v `tool-recording.mjs`. Podle
něj serverový MCP nabídne interní roli (mimo správce firmy a superadmina) jen
nástroje, jejichž každou routu role smí aspoň v jedné z jejích firem. Nástroj
mimo klientský katalog, jehož scénář k API nedojde, generátor odmítne; doplňte
pro něj vzorové argumenty v `tool-recording.mjs`.
Scénář nástroje s `api: false` projde automaticky každou hodnotu parametru
s výčtem a obě hodnoty přepínače a u nepovinného `id` i variantu bez něj, protože
právě ty často mění cestu (`type: fo|po`, `entity_type`, `mode`, `decision`).
Větev, kterou tím nepokryjete (např. jiný povinný parametr), doplňte ručně.

`npm test` kontroluje shodu manifestu s deklaracemi i skutečná volání nástrojů
nad zaznamenávajícím klientem. Pro každou novou větev doplňte syntetický scénář
v `tool-recording.mjs`. Scénáře musí dojít i k podmíněným operacím a
zápisům za potvrzovacími guardy. V klientském katalogu jsou deklarované dosavadní
klientské nástroje, výkazy práce, sazby DPH, měny, nacenění ceníku, úpravy
přijatých konceptů a nahrávání příloh faktur, PDF přijatých faktur a jejich
strukturovaný import. Ke čtení jsou také zůstatky bankovních účtů, návrhy
párování výpisů, historie faktur ze šablony, hledání zboží, jeho dostupnost
a seznam/detail skladů. Čtení skladu zpřístupňuje i `stock_quantities`, lokace,
balení a sledování šarží/sériových čísel. Server klientovi nevrací zdrojové
objednávky, nabídky dodavatelů ani historii pohybů šarží/sériových čísel.
Platební údaje přijaté faktury vyžadují její čtení; obrázek QR se do MCP
nepředává. Kategorie nákladů vyžadují čtení nastavení firmy.
Čtení vydaných faktur zpřístupňuje i přehledy kandidátů k propojení záloh,
konečných faktur, záloh k postupnému čerpání a náhled úroku z prodlení. Čtení
přijatých faktur zpřístupňuje jejich kandidáty záloh a vyúčtování. Jde pouze
o GET. Zápisový token navíc umožňuje propojování a odpojování vydaných i přijatých
záloh, postupné čerpání a jeho odebrání, vytvoření finální faktury ze zálohy
a ručního daňového dokladu k platbě. Vazby a čerpání vyžadují zápis příslušné
agendy; `create_final_invoice_from_proforma` právo `invoices.issue`
a `create_payment_tax_document` právo `invoices.mark_paid`. Obecný zápis
vydaných faktur tato dvě samostatná práva nenahrazuje.

V ručním režimu dokladu k platbě vyber platbu přes `list_invoice_payments`,
založ její koncept přes `create_payment_tax_document` a po kontrole jej vystav
přes `issue_invoice`. Poté lze zálohu čerpat na konceptu běžné faktury přes
`apply_invoice_advance_drawdown`, nebo založit finální koncept přes
`create_final_invoice_from_proforma`. Vystavení finálu je samostatný krok.
Opakované vytvoření dokladu k téže platbě nebo finálu vrací existující doklad;
opakované čerpání na témže konceptu nahrazuje dosavadní odpočet. Čerpání
vyžaduje vystavený doklad k platbě, stejnou protistranu a měnu, dostupný zůstatek
a nepodporuje OSS. Nadále platí serverové zámky období a dokladů.

Zálohy se stejným variabilním symbolem (typicky roční vyúčtování) navrhne
`get_invoice_advance_drawdown_suggestions` a celé zbytky vybraných záloh odečte
`apply_invoice_advance_drawdown_full`, i na vystavené faktuře. Pro víc faktur
naráz slouží `preview_invoice_advance_drawdown_by_vs` (jen náhled)
a `apply_invoice_advance_drawdown_by_vs`. Odečtou-li se zálohy celé, smí
faktura skončit přeplatkem k vrácení odběrateli; částečné čerpání nad plnění
faktury server odmítne. Obě odečtení vyžadují `confirm: true`.

Obě odpojení vazby a odebrání čerpání vyžadují `confirm: true`; bez něj
zobrazí pouze náhled. Samotné odpojení vazby ponechá `advance_paid_amount`
na dokladu. Odebrání čerpání naopak odstraní i odpočtové řádky konceptu.
Vytvoření penalizační faktury zůstává mimo klientský katalog.
Ostatní nástroje zůstávají výslovně vyloučené, dokud
nebudou převedené se stejným ověřením závislostí.

Ploché číselníky (výrobci, štítky, poplatky, parametry) generuje `codebookTools()` —
pětice seznam/detail/založit/upravit/smazat z jedné konfigurace. Další číselník
stejného tvaru je tedy jeden objekt, ne pět nástrojů psaných ručně.

Pro čtení většího výběru katalogu slouží `get_products_batch` (nejvýš 500
karet) a `get_product_prices_batch` (nejvýš 500 kombinací karty a množství).
Oba používají čtecí POST, aby se vešel strukturovaný vstup, ale klient je při
přechodném výpadku opakuje stejně bezpečně jako GET. Stejně jede
`quote_product_prices` (`POST /stock/items/quote`) — cena řádků pro odběratele,
měnu, datum a balení tak, jak ji nacení faktura. Čtecí POST je povolený jen pro
cesty v `READ_POST_PATHS` v `src/client.mjs`; server je pouští i tokenu jen pro
čtení. Běžné POST zápisy se neopakují.

Balení, individuální ceny zákazníků, cenové hladiny, prodejní objednávky,
cyklické inventury a ceník služeb jsou v katalogu jen ke čtení. Jejich zápis
nahrazuje celé sady (ceny karty, pravidla hladiny) nebo hýbe rezervacemi
a doklady; zůstává proto v aplikaci.

`list_products` podporuje výrobce, dodavatele, kategorii, štítky a chybějící
údaje. `get_catalog_facets` vrací počty hodnot filtrů nad celou množinou;
`get_catalog_job` načte průběh a souhrnný výsledek dostupné katalogové úlohy.

## Serverový MCP a Node v kontejneru

Serverový MCP (`/mcp`, OAuth) pouští Node z PHP. Existují dvě cesty:

```
src/hosted-core.mjs    společná logika (katalog, vazba na firmu, volání nástroje)
src/hosted-bridge.mjs  vlastní instalace: Node si interní API volá sám přes PHP CLI
src/hosted-relay.mjs   spravovaná instalace: volání API odbavuje PHP, které Node spustilo
```

Reléová cesta se použije jen při `app.managed = true` a nastaveném
`MYINVOICE_MCP_NODE_BINARY`. Je určená pro hosting, kde Node nesmí běžet vedle PHP
a provozovatel ho zavírá do kontejneru. Proměnná pak ukazuje na spouštěč, který:

- dostane jediný argument, absolutní cestu k `MCP/src/hosted-relay.mjs` dané
  instalace, a v kontejneru spustí `node` s tímto skriptem,
- beze změny propustí standardní vstup, výstup, chybový výstup a návratový kód,
- vidí složku `MCP` instalace pro čtení; nic dalšího z instalace, síť ani PHP
  nepotřebuje (verzi posílá PHP v zadání),
- jde spustit pod uživatelem webu.

PHP navíc potřebuje povolené `proc_open` a PHP CLI; když ho `PhpCliLocator`
nenajde sám, nastaví se `MYINVOICE_MCP_PHP_BINARY`.

Node je v této cestě nedůvěryhodná strana. Token ani hlavičku firmy nedostane,
doplňuje je `ManagedNodeRelay` až k požadavku na interní API podle schváleného
připojení. Protokol je po řádcích JSON a je popsaný v hlavičce `hosted-relay.mjs`.

Lokální zkouška s Dockerem, spouštěč pro Linux:

```sh
#!/bin/sh
exec docker run --rm -i --network none --read-only \
  -v "$(dirname "$(dirname "$1")")":/mcp:ro node:24-slim node /mcp/src/hosted-relay.mjs
```

## Logování

Každý požadavek nese `X-MyUcto-Client: mcp`, `X-MyUcto-Client-Version` a
`X-MyUcto-Tool` s názvem volaného nástroje. Server je zapisuje do
`api_request_log` a aplikace je zobrazuje v **Nastavení firmy → MCP server →
Log volání** — je tedy vidět, který nástroj co volal, včetně zamítnutých pokusů.

## Verze a aktualizace

Verze MCP serveru odpovídá verzi instalace v kořenovém souboru `VERSION` a
zobrazí se při jeho spuštění. Jednosouborový build ji má vloženou přímo v sobě,
takže po zkopírování mimo instalaci žádný další soubor nepotřebuje.

Nástroj `check_update` porovná běžící verzi s posledním stabilním vydáním na
GitHubu. Pokud je při startu dostupná novější verze, server vypíše na stderr
odkaz na asset `myucto-mcp-<verze>.mjs`; síťová chyba spuštění neblokuje. Ruční
volání nástroje případnou nedostupnost GitHubu oznámí jako chybu.

## Bezpečnost

- Token se ukládá jen jako SHA-256 hash; plaintext se zobrazí jednou při vydání.
- Token lze omezit na IP adresy a rozsahy (IPv4 i IPv6) — v aplikaci u tokenu.
- Rozsah `čtení` odmítne jakýkoli zápis už na serveru; `MYUCTO_READ_ONLY`
  je druhá pojistka na straně klienta.
- Bearer token má přístup jen k veřejnému subsetu API — interní správa,
  uživatelé a nastavení jsou pro něj nedostupné bez ohledu na roli.
