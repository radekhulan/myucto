# 18. Klienti

> Návod, jak v MyÚčtu založit klienta (odběratele i dodavatele), nastavit mu
> e-mailové kontakty a splatnost a jak ho upravit nebo archivovat. Pro každého,
> kdo vystavuje faktury.

## 18.1 Kdy to potřebujete

- Chcete vystavit fakturu firmě nebo osobě, kterou ještě nemáte v seznamu.
- Potřebujete, aby faktury chodily na účtárnu a upomínky na jinou osobu.
- Klient změnil adresu nebo e-mail.
- Klient už s vámi nespolupracuje a chcete ho schovat ze seznamu.
- Potřebujete ověřit, zda je dodavatel plátce DPH.

Klient je firma nebo osoba, které vystavujete faktury. Pod klientem můžete
mít jednu nebo více **zakázek** (viz [19. Zakázky](19_Zakazky.md)), typicky
1 zakázka = 1 projekt nebo dlouhodobá spolupráce.

Jedna protistrana může být odběratelem i dodavatelem. Není potřeba zakládat
druhý záznam stejné firmy (viz [§ 18.7.7](#1877-role-odberatel-a-dodavatel)).

## 18.2 Než začnete

- Pro načtení údajů z ARES potřebujete IČO (8 číslic).
- Pro odeslání faktury nebo upomínky musí mít klient hlavní e-mail nebo
  e-mailový kontakt s odpovídajícím účelem. Hlavní e-mail je jinak volitelný.
- Pro nastavení cenové hladiny musíte mít zapnutý sklad.

## 18.3 Krok za krokem: založení klienta

1. Otevřete `Prodej → Klienti` a klikněte na **Nový klient**.
2. Do pole **IČO** zadejte 8 číslic a klikněte na **Najít v ARES (IČO)**.
   Aplikace předvyplní název, DIČ, adresu a stát. U aktivní skupinové registrace
   označí subjekt jako plátce a předvyplní skupinové DIČ, pokud ho ARES vrátí.
   IČO identifikuje konkrétního člena; stejné skupinové DIČ může mít více klientů.
3. Doplňte **Hlavní e-mail**.
4. Podle potřeby změňte **Výchozí měnu** a **Jazyk** (`cs` nebo `en`).
   Jazyk určuje jazyk PDF a e-mailových šablon.
5. U klienta z EU s DIČ klikněte na **Ověřit DIČ ve VIES**. Je-li DIČ platné,
   u klienta se zobrazí odznak ověření.
6. U klienta z EU s DIČ, kterému fakturujete bez DPH, zaškrtněte
   **Reverse charge**. Faktura bude bez DPH s textem „Daň přiznává odběratel“.
7. Klikněte na **Vytvořit**.

**Jak poznáte, že je hotovo:** klient je v seznamu `Prodej → Klienti` a nabízí
se v editoru faktury.

Bez IČO (fyzická osoba) zadejte alespoň jméno a adresu ručně.

### 18.3.1 Drobný zákazník bez adresy

Stálého zákazníka, který u vás nakupuje drobně (např. jednou měsíčně ve skladu za
1 000 Kč) a doklad chce poslat e-mailem, můžete vést jen se jménem a kontaktem.

1. V novém klientovi zaškrtněte **Drobný zákazník (jen pro zjednodušené doklady)**.
2. Vyplňte **Firma / jméno** a **Hlavní e-mail** nebo **Telefon**. Adresa ani IČO
   nejsou povinné.
3. Klikněte na **Vytvořit**.

**Jak poznáte, že je hotovo:** klient má v seznamu odznak **Drobný zákazník**.

Plátce DPH může takovému zákazníkovi vystavit jen zjednodušený daňový doklad
(§ 30 ZDPH) do 10 000 Kč včetně DPH, viz [§ 15.9.2](15_Faktura_editor.md#1592-hlavicka).
Běžný daňový doklad musí nést jméno a adresu odběratele (§ 29 ZDPH), proto ho
aplikace na takovou kartu nevystaví. Potřebujete-li vyšší prodej, běžnou fakturu
nebo zálohovou fakturu, doplňte na kartě adresu a volbu vypněte. Volba nejde
kombinovat s přenesenou daňovou povinností.

**Dobropis drobnému zákazníkovi.** Vrátí-li zákazník zboží, vystavte dobropis z původního
zjednodušeného dokladu tlačítkem **Storno / dobropis** v jeho detailu (viz
[§ 15.7](15_Faktura_editor.md#157-krok-za-krokem-opravit-chybnou-fakturu-storno-nebo-dobropis)).
Dobropis vznikne rovnou jako **zjednodušený opravný daňový doklad**. Zákon to dovoluje,
když byl původní doklad zjednodušený a odběratel vám není dostatečně znám: opravný doklad
pak nemusí nést označení a DIČ odběratele ani rozdíl základu a daně (§ 45 odst. 2 ZDPH).
Číslo původního dokladu, důvod opravy, rozdíl celkové částky a den doručení na něm zůstávají.

- Dobropis musí opravovat vystavený zjednodušený doklad téhož zákazníka. Dobropis bez vazby
  na původní doklad, nebo k běžné faktuře, aplikace nevystaví.
- Dobropisy k jednomu dokladu nesmí dohromady přesáhnout jeho částku. Zjednodušený opravný
  doklad jen snižuje původní plnění, které bylo samo do 10 000 Kč včetně DPH.
- Potřebujete-li jinou opravu, doplňte na kartě adresu, volbu **Drobný zákazník** vypněte
  a vystavte běžný dobropis.

Neplátce DPH zjednodušené doklady nevystavuje. Jeho faktura není daňový doklad
a jako označení odběratele jí stačí jméno, takže ji drobnému zákazníkovi vystaví
bez omezení.

> [!TIP]
> Slovenského klienta zakládáte stejně, jen se po výběru státu mění popisky
> polí (viz [§ 18.7.3](#1873-slovensky-klient-a-narodni-danova-cisla)).

## 18.4 Krok za krokem: e-mailové kontakty podle účelu

Použijte, když mají různé zprávy chodit na různé adresy: faktury na účtárnu,
upomínky na odpovědnou osobu, schvalování výkazů na projektového manažera.

1. Otevřete klienta a klikněte na **Upravit**.
2. V sekci **E-mailové kontakty podle účelu** klikněte na **Přidat kontakt**.
3. Vyplňte e-mail, volitelně jméno osoby a popisek (například „účtárna“).
4. Zaškrtněte **Účely**: **Doklady**, **Upomínky**, **Schvalování**, případně
   **Komunikace**.
5. Zvolte **Role:** **Příjemce (to)**, **Kopie (cc)** nebo **Skrytá kopie (bcc)**.
6. Chcete-li zachovat i hlavní e-mail mezi příjemci, klikněte na
   **Převzít hlavní e-mail**.
7. Uložte klienta.

**Jak poznáte, že je hotovo:** v okně odeslání faktury vidíte u každého
příjemce, odkud byl doplněn (kontakt: doklady / zakázka / hlavní e-mail).
Seznam můžete pro konkrétní odeslání ručně upravit.

> [!WARNING]
> Jakmile má účel přiřazený aktivní kontakt, hlavní e-mail se pro daný typ
> zprávy už automaticky nepřidává. Chcete-li ho zachovat, přidejte ho jako kontakt.

### 18.4.1 Předmět e-mailu a název přiloženého PDF

Použijte, když klient zpracovává přijaté faktury automaticky a předepisuje,
jak se má jmenovat předmět e-mailu a přiložený soubor.

1. Otevřete klienta a klikněte na **Upravit**.
2. Rozbalte sekci **E-mail s fakturou (volitelné)** (je nad vlastní číselnou řadou).
3. Do pole **Předmět e-mailu** zadejte formát, například
   `Klient_{DUZP_MM}_{DUZP_YYYY}_Dodavatel`.
4. Do pole **Název přiloženého PDF** zadejte formát, například
   `Dodavatel_{DUZP_MM}_{DUZP_YYYY}`. Příponu `.pdf` doplní aplikace sama.
5. U **Samostatné přílohy ISDOC** vyberte **Podle nastavení dodavatele**,
   **Přikládat ISDOC** nebo **Nepřikládat ISDOC**. Výchozí **Podle nastavení
   dodavatele** přebírá aktuální volbu dodavatele; další dvě možnosti ji pro
   tohoto klienta přepíší.
6. Pod poli zkontrolujte živou **Ukázku** předmětu a názvu PDF a klienta uložte.

**Jak poznáte, že je hotovo:** ukázka pod poli odpovídá tomu, co klient
požaduje, a e-mail s fakturou odeslaný tomuto klientovi (nejlépe přes
**Test odeslání**) má váš předmět, název PDF a nastavení ISDOC.

Volba ISDOC platí pro ruční i automatické odeslání faktury, ruční i automatické
upomínky a test odeslání i test upomínky. U poděkování za úhradu se ISDOC přiloží
jen tehdy, pokud je u dodavatele zapnuté přiložení uhrazeného PDF. Nastavení
klienta se týká jen samostatného souboru `.isdoc`; nemění ISDOC vložený do PDF
ani stažení ISDOC na veřejné web faktuře. Soubor se přiloží, pokud jej lze pro
daný doklad vytvořit. Pokud se ISDOC nepodaří vytvořit nebo elektronicky
podepsat, chyba se zaznamená do aplikačního logu a e-mail se odešle bez přílohy
ISDOC.

> [!TIP]
> Neznámý zástupný znak formulář při uložení odmítne. Seznam znaků je
> v [§ 18.7.9](#1879-predmet-e-mailu-a-nazev-prilozeneho-pdf-pravidla).

## 18.5 Krok za krokem: úprava a archivace klienta

Úprava:

1. Otevřete detail klienta (klikněte na jeho název v seznamu).
2. Klikněte na **Upravit**, změňte údaje a uložte.

Změna se projeví na nových fakturách. Vystavené faktury mají vlastní kopii
údajů klienta, ta se nemění.

Změníte-li DIČ, formulář po uložení vyjmenuje doklady, které ještě nesou staré
DIČ (přijaté i vydané, Kniha DPH a kontrolní hlášení berou DIČ z dokladu).
Tlačítko **Aktualizovat DIČ i na N dokladech v nepodaných obdobích** přepíše DIČ
na dokladech jedním krokem a zapíše změnu do jejich historie. Doklady v období
s podaným přiznáním nebo kontrolním hlášením a v uzavřeném účetním období
zůstávají beze změny. **Ponechat** nezmění nic.

Archivace:

1. V detailu klienta otevřete nabídku dalších akcí a zvolte **Archivovat**.
2. Potvrďte dotaz „Archivovat klienta?“.

**Jak poznáte, že je hotovo:** klient zmizí ze seznamu. Najdete ho po zaškrtnutí
**Zobrazit archivované** a můžete ho vrátit tlačítkem **Obnovit**. Faktury a
statistiky zůstávají zachovány.

Smazat lze jen klienta bez faktur a zakázek, jinak použijte archivaci.

### 18.5.1 Duplicitní karty a jejich sloučení

Vznikne-li pro jednoho partnera víc karet (typicky IČO jednou s úvodní nulou
a jednou bez ní, nebo DIČ s mezerou), ukáže seznam klientů žlutý pruh
**Nalezené duplicity dodavatelů** s odkazem **Zobrazit**. Okno **Duplicitní
karty dodavatele** seskupí karty se shodným IČO nebo DIČ. Přepínač **Včetně
archivovaných** zahrne i archivované karty, aby šla sloučit i duplicita, kterou
jste dřív jen archivovali. Se zaškrtnutým **Zobrazit archivované** v seznamu
počítá archivované karty i žlutý pruh.

Při uložení nové nebo upravené karty formulář upozorní, existuje-li už karta se
stejným IČO nebo DIČ. Upozorní i na archivovanou kartu a výslovně ji jako
archivovanou označí. Uložení to neblokuje, místo nové karty ale můžete obnovit
archivovanou.

Sloučení skupiny:

1. V okně **Duplicitní karty dodavatele** klikněte u skupiny na **Sloučit**.
2. Ve sloupci **Zůstane** vyberte kartu, která má zůstat. Ve sloupci **Sloučit**
   jsou zaškrtnuté ostatní karty skupiny, kartu můžete ze sloučení vynechat.
3. Zkontrolujte náhled: pro každou slučovanou kartu vidíte, kolik dokladů
   a dalších vazeb přejde, které prázdné údaje se na zůstávající kartu doplní
   a případné překážky.
4. Potvrďte tlačítkem **Sloučit (N)**.

Sloučení z detailu klienta: v nabídce dalších akcí zvolte **Sloučit s jinou
kartou…**, vyhledejte druhou kartu téhož partnera a vyberte, která z obou
zůstane. Dál se postupuje stejně.

Co sloučení udělá:

- Vystavené i přijaté doklady, objednávky, nabídky, zápočty, ostatní pohledávky
  a závazky, interní doklady, zakázky, opakované faktury, ceny pro zákazníka,
  výchozí dimenze, připojené dokumenty a párování banky přejdou na kartu, která
  zůstane. Saldo partnera se tím sečte na jedné kartě.
- Doklady si ponechají údaje partnera, se kterými byly vystaveny. Kniha DPH,
  kontrolní hlášení i tisk se nemění, mění se jen vazba na kartu. Účetní deník
  zůstává beze změny.
- Bankovní účty a e-mailové kontakty se sjednotí: účet nebo adresa, kterou
  zůstávající karta už má, se nezdvojí.
- Na zůstávající kartu se doplní údaje, které jí chybějí (IČO, DIČ, adresa,
  e-mail, telefon, splatnost a další). Vyplněné údaje se nepřepisují.
- Ceny, výchozí dimenze a další nastavení, které má zůstávající karta vlastní,
  platí dál. Náhled ukáže, kolik nastavení slučované karty se nepřevezme.
- Slučovaná karta se archivuje a v jejím detailu je odkaz **Otevřít kartu,
  která zůstala**. Sloučení se zapíše do historie obou karet.

Sloučit nelze karty s rozdílným IČO nebo DIČ, karty, na kterých je přijatý
doklad se stejným číslem dodavatele a datem (nejdříve duplicitní doklad zrušte),
ani kartu vedenou v evidenci SVJ nebo v neměnné evidenci spolku (předpisy
příspěvků, kapitálové zdroje). Vlastní číslování dokladů slučované karty zůstává
u archivované karty, vydaná čísla se nemění.

Ke sloučení potřebujete právo upravovat klienty i archivovat klienta.

## 18.6 Když něco nejde

<!-- cols: 34 30 36 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| Fakturu ani upomínku nejde odeslat, chybí příjemce | Klient nemá hlavní e-mail ani kontakt s příslušným účelem | V **Upravit** doplňte hlavní e-mail nebo kontakt s účelem **Doklady** či **Upomínky** |
| Upomínka nebo faktura jde jen na kontakty, ne na hlavní e-mail | Účel má přiřazený aktivní kontakt, hlavní e-mail se nepřidává | Přidejte hlavní e-mail jako kontakt (**Převzít hlavní e-mail**) |
| Smazání klienta se nepodaří | Klient má faktury nebo zakázky | Použijte **Archivovat** |
| Sloučení karet hlásí rozdílné IČO nebo DIČ | Karty patří různým subjektům, nebo je na jedné z nich překlep | Opravte údaj na chybné kartě v **Upravit** a sloučení zopakujte |
| Sloučení zastaví duplicitní přijatý doklad | Obě karty mají doklad se stejným číslem dodavatele a datem | Duplicitní doklad zrušte nebo opravte, pak karty slučte |
| Archivovaná duplicita v okně duplicit chybí | Okno ukazuje jen aktivní karty | Zapněte **Včetně archivovaných** |
| ARES klienta nenašel | ARES funguje jen pro česká IČO | Zadejte údaje ručně |
| Ověření ve VIES chvíli trvá nebo selže | VIES je pomalý a občas nedostupný | Zkuste to za chvíli |
| Změna klienta se neprojevila na vystavené faktuře | Vystavené doklady mají vlastní kopii údajů | Je to záměr. Opravené IČO nebo DIČ převezměte na dokladu akcí **Převzít údaje z karty** (jen v nepodaném a neuzavřeném období) |
| Uložení drobného zákazníka hlásí chybějící e-mail | Kartě bez adresy chybí kontakt, kam poslat doklad | Vyplňte hlavní e-mail nebo telefon |
| Po vypnutí volby **Drobný zákazník** nejde karta uložit | Běžná karta vyžaduje adresu | Doplňte ulici, město a PSČ |
| Dobropis drobnému zákazníkovi nejde vystavit | Dobropis nemá vazbu na vystavený zjednodušený doklad téhož zákazníka, není zaškrtnutý jako zjednodušený, nebo přesahuje částku, která z původního dokladu zbývá | Založte dobropis z detailu původního dokladu a částku držte v jeho mezích, nebo doplňte adresu na kartě a volbu **Drobný zákazník** vypněte |

## 18.7 Podrobnosti a pravidla

### 18.7.1 Seznam klientů

Otevřete `Prodej → Klienti`.

![Seznam klientů](img/06_klienti_list.webp)

Nahoře přepínáte mezi **Klienti**, **Dodavatelé** a **Vše**. Seznam lze
vyhledávat, třídit a zobrazit v něm archivované (**Zobrazit archivované**).
Sloupce jsou:

| Sloupec | Význam |
|---|---|
| Firma | Název firmy nebo osoby, klik otevře detail |
| IČO | České IČO, pokud je vyplněné |
| E-mail | Hlavní e-mail |
| Počet faktur | Počet faktur klienta |
| Obrat (u dodavatelů Náklady) | Souhrn faktur klienta |
| Poslední aktivita | Kdy se s klientem naposledy pracovalo |
| Plátce DPH | Jen v pohledu **Dodavatelé**: ano / ne. U neplátce nemá přijatá faktura nárok na odpočet (viz [§ 23.2.4](23_Prijate_faktury.md#23117-danova-uznatelnost-a-narok-na-odpocet)). Příznak se plní z ARES (CZ) / VIES (EU). |
| Měna | Výchozí měna pro nové faktury |
| DIČ | Daňové identifikační číslo |
| Splatnost | Výchozí splatnost klienta |
| Hladina | Cenová hladina, jen se zapnutým skladem |

Se zapnutým skladem přibude filtr **Cenová hladina**: **Default** vybere
odběratele bez hladiny, jinak odběratele s konkrétní aktivní hladinou.

Tlačítko **Smazat** je dostupné jen u klienta, který nemá žádné faktury ani
zakázky. Jinak by smazání skončilo chybou.

### 18.7.2 Pole formuláře

![Nový klient s načtením z ARES](img/06_klient_novy.webp)

| Pole | Význam |
|---|---|
| Firma / jméno | Název na faktuře |
| Křestní jméno + Příjmení | Jen pro fyzické osoby (volitelné) |
| IČO | U partnera se zemí Česko (nebo bez země) IČO o 8 číslicích, slovenské funguje s ARES SK. U zahraničního partnera identifikační číslo jeho země (například polský REGON nebo NIP) až do 20 znaků: písmena, číslice, mezery, tečky, lomítka a pomlčky. Kontrolní součet se ověřuje jen u českého IČO. |
| DIČ | Daňové ID s prefixem země: ČR „CZ12345678“, SK „SK1234567890“, EU různě. U slovenského klienta se pole jmenuje **IČ DPH** (viz [§ 18.7.3](#1873-slovensky-klient-a-narodni-danova-cisla)) |
| Národní daňové číslo | Zobrazí se jen u zemí, kde existuje vedle VAT ID: SK **DIČ**, DE/AT **Steuernummer**, PL **NIP**, HU **Adószám**. Tiskne se na fakturu mezi IČO a DIČ/IČ DPH |
| Drobný zákazník (jen pro zjednodušené doklady) | Karta bez adresy jen se jménem a e-mailem nebo telefonem. Plátce jí vystaví jen zjednodušený daňový doklad do 10 000 Kč včetně DPH a k němu zjednodušený dobropis (§ 45 odst. 2 ZDPH), viz [§ 18.3.1](#1831-drobny-zakaznik-bez-adresy) |
| Ulice / Město / PSČ / Země | Adresa pro fakturu, u drobného zákazníka nepovinná |
| Hlavní e-mail | Volitelný, výchozí adresa pro odesílání faktur a upomínek |
| Telefon | Volitelný |
| Jazyk | `cs` nebo `en`, určuje jazyk PDF, e-mailových šablon a formát měny |
| Výchozí měna | Pro nové faktury (lze přepsat na faktuře) |
| Výchozí DPH | Volitelné přebití systémové výchozí sazby |
| Reverse charge | Pro EU B2B klienty s DIČ: DPH 0 % a text „Daň přiznává odběratel“. Nastavuje se u klienta, na faktuře ji lze přepsat |
| Splatnost | Předvolba **7 dnů / 14 dnů / Měsíc / Vlastní**, nebo **Použít výchozí** (dědí se z dodavatele). „Měsíc“ je kalendářní měsíc (1. 2. → 1. 3., 31. 1. → 28. 2.), ne pevných 30 dní |
| Cenová hladina | Jen se zapnutým skladem. **Default** = bez hladiny, skladové zboží se naceňuje standardní cenou. Jinak aktivní hladina firmy, podle které se naceňují skladové položky faktury (viz [§ 36.18](38_Eshop.md#381118-cenove-hladiny)) |
| Hodinová sazba | Použije se v editoru faktury, pokud není vybraná zakázka. 0 = nepoužívat |
| Posílat automatické upomínky | Vypnutím zastavíte automatické upomínky tomuto klientovi. Ruční odeslání (jednotlivé i hromadné) funguje vždy, viz [22. Upomínky](22_Upominky.md) |
| Výchozí kategorie tržby | Předvyplní se na nových vydaných fakturách klienta a po uložení se doplní i do jeho stávajících faktur bez kategorie. Kategorie zakázky má přednost |
| Účty poskytnutých záloh | Jen u dodavatele v podvojném účetnictví a pro roli s právem zápisu do účetnictví. **Účet zálohy** (např. 314.610) a **Účet DPH ze zálohy** (např. 314.611), analytiky účtu 314, na které se účtují úhrady záloh a daň z DDKP tohoto dodavatele. Prázdné = předkontace firmy, viz [§ 23.11.16](23_Prijate_faktury.md#231116-propojeni-zalohy-s-vyuctovaci-fakturou-proti-dvojimu-zapocteni) |
| Účet závazku a pohledávky | Jen v podvojném účetnictví a pro roli s právem zápisu do účetnictví. **Účet závazku** (u dodavatele, např. 321.200) je závazkový účet třídy 3, na který se zaúčtují přijaté faktury a účtenky dodavatele. **Účet pohledávky** (u odběratele, např. 311.200) je analytika pohledávky 311, na kterou se zaúčtuje celá pohledávka vydaných faktur včetně DPH. Úhrady bankou, pokladnou i zápočtem vyrovnají tentýž účet a dobropis jde na účet faktury, ke které patří. Protiúčet na řádku dokladu a ručně zvolená předkontace mají přednost. Syntetický účet s více analytikami zadat nejde, vyberte analytiku. Prázdné = předkontace dokladu, viz [§ 23.11.6](23_Prijate_faktury.md#23116-polozky-a-druh-vydaje) a [Faktura editor](15_Faktura_editor.md) |
| Poznámka | Interní text, na faktuře se nezobrazí |
| E-mail s fakturou | Volitelný předmět e-mailu, název přiloženého PDF a volba samostatného ISDOC pro klienta, viz [§ 18.4.1](#1841-predmet-e-mailu-a-nazev-prilozeneho-pdf) |

Formulář obsahuje také blok **Vlastní číselná řada (volitelné)**: vyplníte-li
formát příslušného typu dokladu, dostane klient pro tento typ vlastní počítadlo.
V dosavadním číslování se použije před kategorií tržby a řadou firmy. Nastavení
a pořadí výběru najdete v [návodu k číselným řadám](95_Multi_supplier.md#956-krok-za-krokem-cislovani-faktur).

### 18.7.3 Slovenský klient a národní daňová čísla

Slovenské subjekty mají **tři** identifikační čísla: IČO, **DIČ** (bez
prefixu, přiděluje ho finanční úřad každému podnikateli včetně neplátců)
a **IČ DPH** (`SK` + číslo, vzniká až registrací k DPH). Slovenská praxe
vyžaduje na faktuře všechna tři. Po výběru státu **Slovensko**:

- pole DIČ se přejmenuje na **IČ DPH** (patří sem hodnota s prefixem, například
  `SK2022638992`) a po úspěšném ověření ve VIES se DIČ předvyplní automaticky
  (totéž číslo bez prefixu),
- přibude samostatné pole **DIČ** (bez prefixu, vyplňte ho i u neplátce).

Na faktuře se pak tiskne `IČO → DIČ → IČ DPH`, u neplátce (bez IČ DPH) jen
`IČO → DIČ`. Stejné pole funguje i pro Německo a Rakousko (**Steuernummer**),
Polsko (**NIP**) a Maďarsko (**Adószám**) s odpovídajícím popiskem. Pro fakturu
do jiné země EU je legislativně povinné jen VAT ID (čl. 226 směrnice
2006/112/ES), národní čísla jsou lokální konvence.

Tlačítko **Detaily plátce DPH** u zahraničního DIČ (s jiným prefixem než CZ)
ověřuje přes evropský **VIES**: zobrazí stav registrace k DPH, název a adresu
subjektu. Český registr plátců DPH (zveřejněné účty, nespolehlivý plátce) se
používá dál jen pro česká DIČ.

### 18.7.4 Výběr příjemců e-mailů

U každého kontaktu vyplňujete:

| Pole | Význam |
|---|---|
| E-mail | Adresa kontaktu |
| Jméno osoby | Volitelné |
| Popisek | Volitelný (například „účtárna“, „PM“) |
| Účely | **Doklady** (faktury, dobropisy, poděkování za platbu) · **Upomínky** · **Schvalování** (výkazy víceprací) · **Komunikace** (jen evidence, nic se na ni automaticky neposílá) |
| Role | **Příjemce (to)** / **Kopie (cc)** / **Skrytá kopie (bcc)** |
| Aktivní | Neaktivní kontakt se při odesílání ignoruje |

Jak se příjemci vybírají:

- **Bez kontaktů** vše chodí na hlavní e-mail klienta (plus fakturační e-maily
  zakázky, viz [§ 19.9.3](19_Zakazky.md#1993-fakturacni-e-maily)). Není-li
  vyplněný ani hlavní e-mail, odeslání skončí srozumitelnou chybou.
- **Jakmile má účel přiřazený aktivní kontakt**, použijí se kontakty s tímto
  účelem a hlavní e-mail se už automaticky nepřidává (zůstává jen záchranný
  fallback).
- **Upomínky bez vlastního kontaktu** jdou na kontakty s účelem **Doklady**,
  teprve bez nich na hlavní e-mail.
- Duplicitní adresy se odstraní (priorita to > cc > bcc), neplatné se ignorují.

Limit je 10 kontaktů na klienta. Kontakty jsou dostupné i přes API v detailu
klienta. Při vytvoření a úpravě klienta přes API se celý seznam kontaktů nahrazuje.

### 18.7.5 Detail klienta

Klik na název klienta v seznamu otevře detail.

![Detail klienta](img/06_klient_detail.webp)

Detail není členěn do záložek, ale do sekcí pod sebou: kontakt a adresa
s výchozím nastavením, obrat (po měsících, po letech a podle zakázek),
seznam **Zakázek** s tlačítkem **+ Nová zakázka** (viz
[19. Zakázky](19_Zakazky.md)), **Vystavené faktury**, **Přijaté faktury**
a **Bankovní účty protistrany**. U dodavatelů se místo obratu ukazují náklady.
Nabídka akcí obsahuje **Upravit**, **Detaily plátce DPH** a v rozbalovací
části **Archivovat** nebo **Obnovit**.

### 18.7.6 Bankovní účty protistrany

Na detailu odběratele nebo dodavatele je sekce **Bankovní účty protistrany**.
Účet můžete přidat ručně jako české číslo účtu nebo IBAN. U českého dodavatele
s DIČ lze tlačítkem **Načíst z registru DPH** převzít všechny zveřejněné účty.
U skupinového DIČ se účty hromadně nepřebírají, protože mohou patřit jiným členům
skupiny. Účet konkrétního člena zadejte ručně podle jeho dokladu.

MyÚčto účet doplní také z bankovního výpisu, ale až po potvrzeném spárování
transakce s vydanou nebo přijatou fakturou. Samotná podobnost názvu či částky
nestačí. U každého účtu štítky ukazují, zda pochází z registru DPH,
z bankovního výpisu, nebo byl zadaný ručně. Jeden účet může mít více zdrojů
současně.

### 18.7.7 Role odběratel a dodavatel

Při psaní do vyhledávače odběratele na vydané faktuře se nabízejí také
dodavatelé, při hledání dodavatele na přijaté faktuře také odběratelé. Bez
hledaného textu seznam nabízí pouze protistrany s odpovídající rolí.

Vystavením vydané faktury se zapne role odběratele, úspěšným uložením přijaté
faktury role dodavatele. Dosavadní role zůstane zachovaná. Samotné hledání
ani výběr protistrany její roli nemění. V seznamu se firma s oběma rolemi
označí odznakem a role lze upravit ve formuláři klienta, dokud klient nemá
doklady příslušného druhu.

### 18.7.8 Tipy

- **ARES** funguje jen pro česká IČO. Slovenská IČO aplikace dohledává ve
  slovenském registru (ARES SK).
- **VIES** je pomalý (zhruba 1 až 2 sekundy) a občas nedostupný. Výsledek si
  aplikace pamatuje 24 hodin.
- Reverse charge se nastavuje u klienta, ale lze ho přepsat na faktuře
  v editoru.

### 18.7.9 Předmět e-mailu a název přiloženého PDF: pravidla

| Pole | Kde platí | Prázdné pole |
|---|---|---|
| Předmět e-mailu | E-mail s fakturou, zálohou i dobropisem: ruční i hromadné odeslání, automatické odeslání pravidelné fakturace a test odeslání (s prefixem `[TEST]`) | Předmět podle e-mailové šablony, standardně „Faktura 2610001 - Dodavatel“ |
| Název přiloženého PDF | Každý e-mail s PDF faktury: odeslání, upomínky i poděkování za úhradu | Podle druhu dokladu: `Faktura-2610001.pdf`, `Proforma-…`, `Dobropis-…` |

**Samostatný ISDOC v e-mailu** se řídí klientskou volbou **Podle nastavení
dodavatele / Přikládat ISDOC / Nepřikládat ISDOC**. Výchozí dědění použije
aktuální nastavení dodavatele; klientský přepis platí pro odeslání faktury,
upomínky i jejich testy.
U poděkování za úhradu se ISDOC připojí jen spolu s uhrazeným PDF. Tato volba
nemění vložení ISDOC do PDF ani stažení na veřejné web faktuře.

Upomínky a poděkování za úhradu si předmět ponechávají vlastní, jde o jinou
zprávu než samotnou fakturu. Předmět klienta má přednost i před předmětem
upraveným v administraci e-mailových šablon.

Formát je text se zástupnými znaky ve složených závorkách:

| Zástupný znak | Hodnota |
|---|---|
| `{VS}` | Variabilní symbol (číslo dokladu) |
| `{TYP}` | Druh dokladu v jazyce klienta: Faktura, Zálohová faktura, Opravný daňový doklad, Daňový doklad k přijaté platbě, Splátkový kalendář, Platební kalendář |
| `{KLIENT}` | Název klienta |
| `{DODAVATEL}` | Název dodavatele |
| `{MM}`, `{YYYY}`, `{YY}` | Měsíc a rok vystavení |
| `{DUZP_MM}`, `{DUZP_YYYY}`, `{DUZP_YY}` | Měsíc a rok zdanitelného plnění; u zálohy bez DUZP datum vystavení |

Příklad pro fakturu vystavenou 6. 10. 2026 za září (DUZP 30. 9. 2026):

| Formát | Výsledek |
|---|---|
| `Klient_{DUZP_MM}_{DUZP_YYYY}_Dodavatel` | `Klient_09_2026_Dodavatel` |
| `Dodavatel_{DUZP_MM}_{DUZP_YYYY}` (název PDF) | `Dodavatel_09_2026.pdf` |

Název souboru nesmí obsahovat znaky `\ / : * ? " < > |`. Pokud je obsahují
dosazené hodnoty (třeba lomítko v názvu firmy), nahradí se podtržítkem.

## 18.8 Související kapitoly

- [19. Zakázky](19_Zakazky.md)
- [14. Faktury](14_Faktury.md)
- [15. Faktura - editor](15_Faktura_editor.md)
- [22. Upomínky po splatnosti](22_Upominky.md)
