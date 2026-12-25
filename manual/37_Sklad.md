# 37. Sklad

> Návod, jak vést skladovou evidenci: zapnout sklad, založit karty, naskladnit
> a vydat zboží, objednat u dodavatele, udělat inventuru a připravit Intrastat.
> Pro firmy, které nakupují a prodávají zboží či materiál nebo vyrábějí výrobky.

Modul **Sklad** vede skladové karty, příjemky, výdejky a převodky mezi sklady,
víc skladů, inventury a skladové sestavy. Napojuje se na
[Vydané faktury](14_Faktury.md) a [Přijaté faktury](23_Prijate_faktury.md): umí
automaticky vydat zboží při vystavení faktury a naskladnit zboží z přijaté
faktury. Vedle fyzického stavu vede **rezervace, zboží na cestě a skladovost
u dodavatele**, **objednávky vydané dodavatelům** a návrh **doplnění zásob**.
Prodejní objednávky v sekci **Prodej** rezervují skutečně dostupné zboží před
fakturací a předávají rezervaci do vychystání.

Ve [Flow dokladů](127_Flow_dokladu.md#12710-objednavka-prijemka-a-faktura) můžete zapnout schválení objednávek před odesláním, kontrolu rozpočtu a porovnání fakturovaných položek s příjmem.

Sklad funguje **nezávisle na účetním režimu**, stejně dobře pro podvojné
účetnictví i pro daňovou evidenci. Skladové karty sdílí s
[e-shopovým modulem](38_Eshop.md) (ceny, kategorie, parametry, dodavatelé,
přílohy k produktu).

## 37.1 Kdy to potřebujete

- Začínáte vést sklad a potřebujete založit sklady, karty a počáteční stav.
- Přišlo zboží od dodavatele a musíte ho naskladnit.
- Prodáváte zboží a chcete, aby se při vystavení faktury samo vydalo ze skladu.
- Zjišťujete, co doobjednat, nebo chcete odeslat objednávku dodavateli.
- Je čas inventury nebo uzávěrky a potřebujete ocenění zásob.
- Vykazujete obchod se zbožím do EU a potřebujete podklad pro Intrastat.

<!-- cols: 24 44 32 -->
| Kdy | Co udělat | Kde v aplikaci |
|---|---|---|
| jednou při zavádění | Zapnout skladovou evidenci a založit sklady | `Firma → Nastavení`, záložka **Daně a účetnictví**; `Sklad → E-shop`, záložka **Sklady**; postup v [§ 37.3](#373-krok-za-krokem-zapnout-sklad-a-zalozit-karty) |
| jednou při zavádění | Založit karty a naskladnit počáteční stav | `Sklad → Skladové karty`; `Sklad → Příjemky a výdejky`, **Import počátečních zásob**; [§ 37.4.3](#3743-pocatecni-stav-zasob) |
| jednou při přechodu z jiného programu | Převzít historii skladových dokladů | `Sklad → Příjemky a výdejky`, **Import historie skladu**; [§ 37.4.4](#3744-prevzeti-historie-skladu-z-jineho-programu) |
| při každém dodání zboží | Naskladnit příjemkou nebo z přijaté faktury | `Sklad → Příjemky a výdejky`, nebo detail přijaté faktury; [§ 37.4](#374-krok-za-krokem-naskladnit-zbozi) |
| při dodávce s tabulkou od dodavatele | Načíst příjemku ze souboru CSV nebo XLSX a založit nové karty | `Sklad → Příjemky a výdejky`, **Příjemka ze souboru**; [§ 37.4.5](#3745-prijem-dodavky-ze-souboru) |
| při každém prodeji | Vydat zboží fakturou nebo ruční výdejkou | editor faktury, nebo `Sklad → Příjemky a výdejky`; [§ 37.5](#375-krok-za-krokem-vydat-zbozi) |
| průběžně | Zkontrolovat, co doobjednat, a objednat | `Sklad → Objednávky`, tlačítko **Doplnění zásob**; [§ 37.7](#377-krok-za-krokem-objednat-u-dodavatele) |
| při expedici | Vychystat a odeslat zásilku | `Sklad → Vychystání a expedice`; [§ 37.8](#378-krok-za-krokem-vychystat-a-expedovat) |
| k rozhodnému dni, nejméně při uzávěrce | Provést inventuru | `Sklad → Inventury`; [§ 37.6](#376-krok-za-krokem-inventura) |
| podle potřeby | Zjistit ocenění zásob nebo prodeje karet | `Sklad → Sestavy`; [§ 37.9](#379-krok-za-krokem-sestavy-a-oceneni) |
| za každé referenční období | Připravit CSV pro Intrastat | `Sklad → Intrastat export`; [§ 37.10](#3710-krok-za-krokem-intrastat) |

## 37.2 Než začnete

1. **Licence.** Přepínač skladu je dostupný jen s komerční licencí (viz
   [Licence a aktivace](104_Licence_a_aktivace.md)). Bez ní zůstane zamčený.
2. **Zapnutý modul.** Dokud sklad v nastavení firmy nezapnete, sekce **Sklad**
   se v menu nezobrazí a skladové funkce odmítají i čtení (hláška „Skladový
   modul není pro tuto firmu zapnutý“). Zapnutí je v
   [§ 37.3](#373-krok-za-krokem-zapnout-sklad-a-zalozit-karty).
3. **Oprávnění.** Skladové stránky vyžadují skladové oprávnění. Zápis
   objednávek dodavatelům vyžaduje samostatné oprávnění k zápisu objednávek
   ([§ 37.12.11.6](#3712116-opravneni)). Vychystání, expedice a odchylky při
   vychystání mají vlastní oprávnění.
4. **Dodavatelé v adresáři.** Pro objednávky potřebujete klienty s rolí
   dodavatele (viz [Klienti](18_Klienti.md)).

Klientské roli lze v editoru rolí zapnout **Sklad – čtení** a samostatně
**Skladové karty – zápis** nebo **Vychystání a expedice – zápis**. Akce vyžadují
čtení skladu. Výchozí klientská role tato práva nemá. Klient s právem ke kartám
spravuje jejich základní údaje, prodejní cenu, minimální zásobu a aktivitu v
jednoduchém editoru. Účetní nastavení karty ani obsah e-shopu se tím nemění.
Individuální ceny zákazníků na kartě patří k ceníku: klient je vidí jen s právem
**Ceník – čtení** a mění jen s právem **Ceník – zápis**.
Při souběžné změně se uložení zastaví a kartu je potřeba znovu načíst.

Vychystání a expedice dovolují převzít připravený výdejní koncept nebo prodejní
objednávku, vychystat kusy, zabalit a expedovat zásilku a přijmout vratku.
Klient vidí údaje potřebné k expedici; nákupní ocenění, skladové pohyby,
inventury, uzávěrky, účetní výchozí hodnoty a správu skladových dokladů tato
oprávnění neotevírají. Odchylky při vychystání jsou vyhrazené interním rolím.

## 37.3 Krok za krokem: zapnout sklad a založit karty

### 37.3.1 Zapnutí skladu

1. Otevřete `Firma → Nastavení` a záložku **Daně a účetnictví**.
2. V oddílu **Vést skladovou evidenci** zaškrtněte **Vést skladovou evidenci**.
3. Podle potřeby nastavte dvě navazující volby. Rozpis balení na PDF faktury je mezi volbami **Vzhled PDF dokladů** (viz níže).
   - **Automatická výdejka při vystavení faktury** (výchozí zapnuto). Má-li faktura
     řádky napojené na skladovou kartu, při vystavení se sama založí a zaúčtuje
     výdejka. Vypněte ji, chcete-li výdejky zakládat ručně.
   - **Zboží se počítá „na cestě“ od stavu**: **Odeslaná objednávka** (výchozí),
     nebo **Až potvrzená dodavatelem**.
4. Uložte nastavení tlačítkem v záhlaví stránky.

**Jak poznáte, že je hotovo:** v menu se objeví sekce **Sklad**.

### 37.3.2 Založení skladů

1. Otevřete `Sklad → E-shop` a záložku **Sklady**.
2. Přidejte sklad: vyplňte **kód** (nejvýš 20 znaků, v rámci firmy jedinečný)
   a **název** (nejvýš 100 znaků). Jeden sklad označte jako **Výchozí sklad**.
3. Uložte.

**Jak poznáte, že je hotovo:** sklad je v tabulce a u něj se ukazuje **celková
hodnota** zásob. Výchozí sklad se předvyplňuje do nových skladových dokladů.

### 37.3.3 Založení skladové karty

1. Otevřete `Sklad → Skladové karty` a klikněte na **Nová skladová karta**.
2. Vyplňte **Název** (povinný). **SKU** můžete nechat prázdné, doplní se z názvu.
3. Zvolte **Typ karty**: **Materiál**, **Zboží**, **Výrobek** nebo **Služba**. Typ
   určuje, na které účty se v uzávěrce zaúčtuje stav zásob. **Služba** zásobu nevede.
4. Vyplňte měrnou jednotku, EAN, sazbu DPH, prodejní cenu (bez DPH, nebo u plátce
   DPH s DPH) a **minimální zásobu** (pod ní se karta zvýrazní a navrhuje se
   k doobjednání).
5. Chcete-li kartu prodávat v e-shopu, zapněte **Exportovat do e-shopu**.
6. Uložte.

V detailu i editoru skladové karty přepnete tlačítkem **Změnit vzhled** mezi klasickým a kompaktním zobrazením. Volba se přenáší mezi detailem a editací.

**Jak poznáte, že je hotovo:** karta je v seznamu a jde otevřít její detail.
Po prvním uložení se v editoru zpřístupní další záložky (překlady, kategorie,
parametry, ceny, dodavatelé, přílohy), které popisuje kapitola [E-shop](38_Eshop.md).

> [!TIP]
> Kartu můžete založit dlouho před prvním nákupem, bez zásoby a bez pohybu, jen
> s nabídkami dodavatelů. Teprve podle nich se rozhodnete, jestli a od koho
> koupíte. Karta bez pohybu ukazuje ve všech množstvích nuly.

### 37.3.4 Hromadné založení z existujících dat

Katalog zboží lze nahrát importem (viz [Import zboží](38_Eshop.md#38117-import-zbozi)).
Počáteční zásoby naskladníte podle [§ 37.4.3](#3743-pocatecni-stav-zasob).

## 37.4 Krok za krokem: naskladnit zboží

### 37.4.1 Naskladnění příjemkou

1. Otevřete `Sklad → Příjemky a výdejky` a klikněte na **Nová příjemka**.
2. Zvolte **sklad**, **datum dokladu** a vyplňte **popis** (povinný, je to obsah
   účetního případu). Pole **Dodavatel** napovídá firmy z adresáře, můžete do něj ale
   napsat libovolný název.
3. Přidejte řádky: skladovou kartu, **množství** a **jednotkovou cenu**, tedy nákupní cenu
   bez DPH. Cenu vždy zadáváte sami, pole zůstává po výběru karty prázdné. Na řádky bez ceny
   se myúčto před zaúčtováním zeptá, protože se naskladní v nulové hodnotě. Se čtečkou
   čárových kódů stačí načítat EAN do pole nad hlavičkou, viz
   [§ 37.12.4.3](#371243-editor-dokladu).
4. Je-li k příjmu vedlejší náklad (doprava, clo, provize), přidejte ho jako
   **vedlejší pořizovací náklad** a zvolte, zda se rozpustí **podle hodnoty**,
   nebo **podle množství** (jen u rozpracované příjemky).
5. Pod řádky zkontrolujte **Celkem bez DPH**: hodnota příjemky se přepočítává při každé úpravě
   množství, ceny i vedlejších nákladů. S vedlejšími náklady je vidět zvlášť součet položek
   a vedlejších nákladů. Stejný součet je na řádku Celkem v PDF příjemky. U výdejky a převodky
   se hodnota ukáže až po zaúčtování, protože se oceňuje v okamžiku výdeje.
6. Klikněte na **Zaúčtovat**. Chcete-li doklad dokončit později, klikněte na
   **Uložit koncept**.

**Jak poznáte, že je hotovo:** doklad má číslo tvaru `PRI-RRRR-NNNN`, stav
**Zaúčtováno** a zásoba na kartě vzrostla (detail karty, záložka **Pohyby**).
Kliknutím na kód a název v řádku zaúčtovaného nebo stornovaného dokladu otevřete příslušnou
skladovou kartu. To platí i u příjemky otevřené z dobropisu. V konceptu lze kartu dál vybírat.

### 37.4.2 Naskladnění z přijaté faktury

1. Otevřete detail [přijaté faktury](23_Prijate_faktury.md). Řádek se naskladní na
   kartu, na kterou je napojený. Řádek s kódem zboží se s kartou spáruje sám
   ([§ 37.12.5.2](#371252-naskladneni-z-prijate-faktury)).
2. Klikněte na **Přijmout na sklad**. Tlačítko je u faktury, která má aspoň jeden
   dosud nenaskladněný řádek s kartou, s kódem zboží, nebo bez kódu za materiál či drobný majetek. Řádek bez druhu nákladu (třeba doprava) příjem sám nenabídne. Zboží bez kódu, které chcete naskladnit, označte na řádku druhem nákladu materiál nebo drobný majetek. Služby a dlouhodobý majetek nikdy.
3. V průvodci zkontrolujte **zbývající množství k naskladnění**. Můžete ho
   přepsat na menší (částečné naskladnění), zvolit jinou kartu, nebo rovnou
   z popisu řádku založit novou skladovou kartu. Když řádku s kódem vyberete kartu
   ručně, nechte zaškrtnuté **Zapamatovat kód**. Po zaúčtování příjemky se kód uloží ke kartě
   a příště se řádek spáruje sám.
4. Podle potřeby zahrňte vedlejší pořizovací náklady. Nabídnou se řádky téže
   faktury, které nemají skladovou kartu (typicky doprava).
5. Potvrďte. Vznikne **rozpracovaná příjemka**. Otevřete ji v
   `Sklad → Příjemky a výdejky` a zaúčtujte.

**Jak poznáte, že je hotovo:** příjemka s původem **Přijatá faktura** je
zaúčtovaná a zásoba vzrostla.

Při úpravě popisu nebo ceny položky faktury zůstane příjemka u položky a přijaté
množství se dál započítává. Chcete-li přijatou položku z faktury odstranit,
nejdřív stornujte příjemku. U rozpracované příjemky stačí řádek z příjemky odebrat.

### 37.4.3 Počáteční stav zásob

1. Otevřete `Sklad → Příjemky a výdejky` a klikněte na **Import počátečních zásob**.
2. Vyberte sklad, datum, vlastní stálý identifikátor importu a soubor CSV nebo XLSX.
   U CSV nastavte kódování a oddělovač, u XLSX list. Po změně voleb se znovu
   načte ukázka s mapováním sloupců.
3. Zkontrolujte mapování. Povinné sloupce jsou stálé ID řádku, SKU, množství
   a pořizovací cena za jednotku. SKU i ID mohou začínat nulou, import je
   zachová jako text.
4. Spusťte kontrolu celého souboru. Teprve dokončený náhled bez chyb jde zaúčtovat.
5. Zaúčtujte. Vznikají běžné příjemky po dávkách.

**Jak poznáte, že je hotovo:** všechny dávky doběhly a zásoba je na kartách.
Průběh můžete bezpečně zavřít a znovu otevřít, dokončené dávky se neopakují.

> [!WARNING]
> Karty se sledováním šarží nebo sériových čísel naskladněte ruční příjemkou,
> kde lze vyplnit úplné alokace. Prodat je pak jde přímo fakturou s výběrem kusů
> ([§ 37.5.1](#3751-vydej-fakturou)).
> Pokud jste už převzali zásobu sériové karty bez čísel, doplníte je
> [v detailu karty](#prirazeni-seriovych-cisel-k-prevzate-zasobe).

### 37.4.4 Převzetí historie skladu z jiného programu

Když přecházíte z jiného skladového programu, můžete převzít i jeho skladové
doklady. Kniha karty pak ukáže pohyby od začátku, ne jen počáteční stav.
Převzaté doklady se neúčtují do deníku, nečerpají číselnou řadu MyÚčta a nemění
faktury, jen se na ně odkazují. Převzatá historie včetně vyrovnání musí
skončit před prvním obdobím způsobu A. Počáteční stavy se přebírají samostatně.

**Soubor:** CSV nebo XLSX, jeden řádek souboru je jeden řádek dokladu. Údaje
hlavičky (typ, datum, sklad, partner, popis, faktura) se opakují na každém řádku
dokladu a doklad drží pohromadě jeho číslo. Velký export ukládejte raději jako CSV,
čte se rychleji. Soubor smí mít nejvýš 300 000 řádků.

<!-- cols: 26 14 60 -->
| Sloupec | Povinný | Poznámka |
|---|---|---|
| Číslo dokladu | ano | původní číslo ze starého programu, i s předponou nejvýš 30 znaků |
| Typ dokladu | ano | příjemka, výdejka, převodka, přebytek, manko (i receipt, issue, transfer, surplus, shortage) |
| Datum | ano | RRRR-MM-DD nebo D.M.RRRR, nejpozději včerejší den |
| Sklad | ano | kód skladu v MyÚčtu |
| SKU | ano | skladová karta musí existovat a být skladová, bez šarží a sériových čísel |
| Množství | ano | kladné číslo v základní jednotce karty |
| Cílový sklad | u převodky | kód skladu, kam převodka zboží přesouvá |
| Nákupní cena za jednotku | u příjemky a přebytku | bez DPH v Kč; výdeje a převodky ocení MyÚčto samo |
| Partner, popis, poznámka řádku | ne | volný text |
| Vydaná faktura (VS) | ne | variabilní symbol vydané faktury v MyÚčtu |
| Přijatá faktura | ne | číslo dokladu dodavatele, jinak variabilní symbol |

Přebytek se převezme jako příjemka a manko jako výdejka, obojí s původem
**Inventura**. Výdej ocení klouzavý průměr skladu, ze kterého zboží odchází (u účetního FIFO
nejstarší vrstvy tohoto skladu), a převodka
přenese hodnotu výdeje na cílový sklad ([§ 37.12.3](#37123-ocenovani-zasob)). Hodnoty se
proto mohou lišit od starého programu, který oceňoval jinak.

**Dva způsoby navázání:**

- **Historie před datem přechodu.** Firma už sklad v MyÚčtu vede, typicky od
  příjemky počátečních zásob ([§ 37.4.3](#3743-pocatecni-stav-zasob)). Datum přechodu
  je nejpozději den prvního skladového dokladu v MyÚčtu (a nejpozději dnes) a všechny
  převzaté doklady musí být starší. Den před datem přechodu historii uzavře
  **vyrovnávací výdejka** každého skladu (číslo `UH-<id skladu>-<datum>`), která vydá
  celý zůstatek. Stav skladu a ocenění
  dokladů od data přechodu se tak nezmění.
- **Historie je současný stav.** Jen pro firmu, která zatím žádný skladový doklad
  nemá. Stav skladu po importu odpovídá konci historie a na historii navážete
  běžnými doklady. Historie musí skončit nejpozději včera, dnešní den už patří
  vlastním dokladům.

**Postup:**

1. Otevřete `Sklad → Příjemky a výdejky` a klikněte na **Import historie skladu**.
2. Zvolte způsob navázání a u historie před přechodem zkontrolujte datum přechodu.
   MyÚčto ho předvyplní datem prvního skladového dokladu.
3. Vyplňte identifikátor importu (například `stary-sklad`) a nahrajte soubor.
   U CSV nastavte kódování a oddělovač, u XLSX list.
4. Zkontrolujte mapování sloupců. Hvězdička označuje povinná pole. Když starý
   program používá stejná čísla pro různé typy dokladů, nastavte v části
   **Předpony čísel dokladů** předponu pro každý typ.
5. Klikněte na **Zkontrolovat celý soubor**. Kontrola běží na pozadí a ukáže počty
   dokladů podle typu, období a chybné řádky. Chyba v jednom řádku vyřadí celý
   doklad. Číslo, které už ve firmě existuje nebo má tvar číselné řady MyÚčta
   (například `PRI-2026-0001`), kontrola odmítne. Stejně tak číslo, které si vezme
   vyrovnávací výdejka nebo technická příjemka. Zvlášť vypíše doklady, které se
   nenavážou na fakturu (viz **Vazba na fakturu** níže).
6. Projděte **Koncový stav historie po kartách**: kolik zůstane z historie na každém
   skladu a kartě. U historie před přechodem ho kontrola porovná s počátečním stavem
   v MyÚčtu k datu přechodu a vypíše karty s rozdílem. Počátečním stavem skladu je
   import počátečních zásob do tohoto skladu s tímto datem, když jste ho použili,
   jinak všechny příjemky do skladu s tímto datem. Prodeje a jiné pohyby toho dne se nepočítají. Tlačítko **Stáhnout XLSX** dá celý
   přehled k porovnání se stavem ve starém programu.
7. Klikněte na **Převzít historii**. Pokud bylo účetní období uzavřeno až po
   kontrole souboru, aplikace před převzetím vyžádá jeho výslovné potvrzení.
   Období ověřuje také během úlohy na pozadí. Pokud bylo mezitím uzavřeno a
   převzetí nemělo potvrzení, správce firmy import vrátí a spustí nové převzetí
   s potvrzením. Při přerušeném vrácení ze stejného důvodu zvolí znovu
   **Vrátit import** a potvrdí mazání dokladů v uzavřeném období.

Během rozpracované inventury (i cyklické) kontrolu, převzetí ani vrácení
nespustíte. Inventuru nejdřív uzavřete.

**FIFO a import historie se vzájemně vylučují.** Jakmile má firma naplánované nebo
zapnuté FIFO (analýzu marže i účetní ocenění, [§ 37.12.3.2](#371232-analyza-marze-metodou-fifo)
a [§ 37.12.3.3](#371233-ucetni-oceneni-metodou-fifo)), převzetí ani vrácení historie
nespustíte a aplikace ohlásí „Převzetí a vrácení skladové historie je potřeba dokončit
před naplánováním FIFO.“ Naopak když převzetí nebo vrácení historie právě běží,
FIFO zapnout nejde: analýza hlásí „Nejdřív dokončete probíhající převzetí historie
skladu.“ a u účetního FIFO se přechod zablokuje s upozorněním na zámek skladové
historie. Import tedy dokončete dřív, než FIFO naplánujete.

**Záporný stav:** když by podle historie šel stav karty na některém skladu do
minusu, kontrola vypíše místa (řádek, doklad, karta, kolik chybí) a převzetí
nepustí. Chybějící příjem doplňte do souboru, nebo spusťte kontrolu znovu se
zaškrtnutou volbou **Doplnit technické příjemky při záporném stavu**. Potom těsně
před dokladem vznikne příjemka `<číslo>-TP<řádek souboru>` chybějícího množství za poslední známou
nákupní cenu karty (bez ceny za 0 Kč) s popisem „Technická příjemka: doplnění
záporného stavu…“. Počet technických příjemek uvidíte v souhrnu.

**Uzavřené účetní období:** doklady v uzavřeném období převezmete jen po
zaškrtnutí potvrzení v náhledu. Převzaté doklady se neúčtují a ocenění
existujících dokladů se nezmění. Stejné potvrzení chce i jejich vrácení.

**Jak poznáte, že je hotovo:** úloha doběhla, převzaté doklady mají u čísla štítek
**Převzato** v seznamu dokladů, na detailu i ve skladové knize karty.

Převzatá historie je uzamčená: převzatý doklad nejde stornovat a do období
historie nejde zaúčtovat nový doklad. Převzaté doklady se nepromítají do Intrastatu
a do přehledu nevyfakturovaných příjemek v uzávěrce. Firma má najednou jen jeden
import historie. U způsobu „historie je současný stav“ je během převzetí
i vrácení zamčený celý sklad: do jejich dokončení nezaúčtujete žádný skladový
doklad a nespustíte ani nepřipravíte inventuru.

**Vazba na fakturu:** převzatý doklad se naváže na vydanou fakturu podle
variabilního symbolu jen tehdy, když je faktura vystavená (ne koncept), jde
o fakturu nebo dobropis a nemá vlastní výdejku či vratku z MyÚčta. Jinak se doklad
převezme bez vazby na fakturu a kontrola ho vypíše i s důvodem. Převzetí podmínku
ověří znovu, protože se faktura mezi kontrolou a převzetím mohla změnit. Doklady,
u kterých převzetí vazbu vynechalo, vypíše výsledek převzetí stejně jako kontrola.

Navázaná převzatá výdejka platí jako výdej celé faktury, stejně jako výdejka, kterou
k faktuře vytvořilo MyÚčto. Faktura proto nic nerezervuje. Když výdejka pokrývá jen
část položek faktury, zbytek MyÚčto samo nevydá, ani po obnovení stornované faktury.
Dorovnejte ho ruční výdejkou.

Faktura založená v MyÚčtu se skladovými řádky s datem před koncem historie, kterou
žádný převzatý doklad nekryje, drží rezervaci trvale. Vydat ji nejde, protože datum
leží v zamčené historii. Takovou fakturu proto navažte v importu sloupcem
**Vydaná faktura (VS)**.

Storno vydané nebo přijaté faktury či dobropisu převzatou výdejku nebo příjemku
nestornuje, historie zůstane, jak byla. Obnovení stornované faktury nový skladový
doklad nevytvoří, protože k ní už převzatá výdejka existuje. U dobropisu storno
převzatou příjemku nestornuje a opakované vystavení dobropisu zboží podruhé nepřijme.

**Vrácení importu:** chybný import vrátí správce firmy tlačítkem **Vrátit import**
na stránce importu. Smažou se všechny převzaté doklady včetně vyrovnávací výdejky
a technických příjemek a historie se odemkne; vrácení se zapíše do auditního logu.
U způsobu „historie je současný stav“ se navíc vynuluje stav skladu, proto ho
vrátíte jen do prvního vlastního skladového dokladu firmy. Pak můžete import
spustit znovu s opraveným souborem.

Zastavené nebo chybou přerušené převzetí dokončíte tlačítkem **Zkusit znovu**, když
jde o poslední import firmy; starší úlohu znovu spustit nejde. Zastavit převzetí smí
jen správce firmy, protože u způsobu „historie je současný stav“ zůstane do jeho
dokončení nebo vrácení zamčený celý sklad. Nedoběhlé vrácení spustíte znovu
tlačítkem **Vrátit import**.

Když se firma obnoví z archivu, který úlohy importu nepřenáší, zůstanou převzaté
doklady bez záznamu o importu. Stránka importu to ukáže a správce firmy je vrátí stejně
tlačítkem **Vrátit import**; do té doby nový import nespustíte.

> [!NOTE]
> Sestava **Prodeje** vychází z řádků faktur, ne ze skladových dokladů. Převzatá
> historie se v ní proto neobjeví.

### 37.4.5 Příjem dodávky ze souboru

Dodavatel často posílá k dodávce tabulku (CSV nebo XLSX), kde je na každém řádku
jedna varianta zboží: EAN, množství, měrná jednotka, nákupní cena, prodejní cena
bez DPH, sazba DPH, kód a název výrobce, název, velikost, barva nebo materiál.
Z takové tabulky vznikne jedním importem **jeden koncept příjemky**: řádky se
známým EAN se napárují na existující karty, pro nové EAN se karty založí.

1. Otevřete `Sklad → Příjemky a výdejky` a klikněte na **Příjemka ze souboru**.
   Řádky můžete načíst i do už rozpracované ručně založené příjemky: v editoru
   konceptu příjemky klikněte na **Načíst ze souboru**, řádky se přidají na konec.
   Neuložené úpravy konceptu se předtím uloží. Do příjemky z přijaté faktury nebo
   z objednávky řádky ze souboru připojit nejdou.
2. V kroku **Soubor** zvolte sklad, datum příjemky a volitelně dodavatele
   a nahrajte soubor.
3. V kroku **Mapování** přiřaďte sloupcům souboru pole příjemky. Povinné jsou
   **EAN**, **Množství** a **Nákupní cena za jednotku** (v Kč bez DPH). Aplikace
   sama navrhne mapování podle názvů sloupců v češtině i angličtině. Velikost,
   barvu a další vlastnosti varianty přiřaďte **parametrům karty**. Mapování si
   můžete uložit jako **profil** a u dodavatele ho označit jako výchozí. Příště
   se po výběru dodavatele použije samo.
4. Zvolte, co se má při potvrzení stát navíc: zakládat chybějící výrobce
   a hodnoty parametrů, doplnit prázdné údaje na existujících kartách,
   zapamatovat kód dodavatele nebo uložit nákupní cenu do nabídky dodavatele.
5. Klikněte na **Zobrazit náhled**. V záložkách **Vše**, **Spárované**,
   **Nové karty** a **Chyby** uvidíte, co se stane s každým řádkem. U chyby je
   napsáno, jak ji opravit (opravit soubor, změnit mapování, založit hodnotu
   v číselníku). Po opravě vytvořte náhled znovu.
6. Klikněte na **Vytvořit koncept příjemky** (u rozpracované příjemky
   **Připojit do konceptu**). Otevře se koncept příjemky.
7. Příjemku zkontrolujte a **zaúčtujte**. Do té doby se stav zásob nemění.

**Jak poznáte, že je hotovo:** koncept příjemky má všechny řádky ze souboru,
nové karty najdete v seznamu skladových karet a po zaúčtování zásoba vzrostla.

**Co import vytvoří a co ne**

- **Nová karta** dostane kód (SKU) z namapovaného sloupce, jinak EAN. Název je
  u nového EAN povinný. Převezme měrnou jednotku (výchozí `ks`), prodejní cenu
  bez DPH, sazbu DPH, výrobce a hodnoty parametrů. Sazba DPH musí k datu
  příjemky platit a výrobce nesmí být v číselníku archivovaný, jinak náhled
  řádek označí jako chybu.
- **Seskupení podle modelu.** Když namapujete sloupec **Kód výrobce (model)**,
  nové karty se stejným kódem modelu se založí jako varianty jednoho
  **hlavního produktu**. Pokud hlavní produkt s tímto kódem ještě neexistuje,
  import ho založí (název převezme z první karty modelu). Varianty se rozliší
  výběrovými parametry s jednou hodnotou, které máte v mapování (např.
  velikost nebo barva). Každá varianta proto musí mít jejich hodnotu vyplněnou.
  Náhled ukáže, které hlavní produkty se založí, a u nové karty označí model.
  Archivovaný hlavní produkt import nepoužije, náhled řádek označí jako chybu.
- **Existující karta** se nemění. Volba **Doplnit prázdné údaje** doplní jen EAN,
  sazbu DPH, výrobce, poznámku a prodejní cenu, které na kartě chybějí. Parametry
  existující karty import nemění.
- **Opakovaný EAN** v souboru se sloučí do jednoho řádku. Množství se sečte
  a cena se spočítá jako vážený průměr zaokrouhlený na 6 desetinných míst, hodnota
  řádku se proto může od součtu řádků souboru lišit o haléře. Náhled to označí
  upozorněním. Stejný EAN v různých jednotkách se nesčítá, náhled ho označí jako
  chybu a jednotku je potřeba v souboru sjednotit.
- **Ocenění** řádku příjemky je nákupní cena ze souboru. Jiná měrná jednotka než
  na kartě se přepočte podle převodu jednotek karty. Množství musí odpovídat počtu
  desetinných míst jednotky (např. celé kusy). Nulovou nákupní cenu náhled ukáže
  jako upozornění.
- U karet se **šaržemi nebo sériovými čísly** náhled upozorní, že je před
  zaúčtováním musíte doplnit v konceptu.
- Řádky se párují podle kódu dodavatele a EAN. EAN, který má víc karet, je chyba;
  vyberte správnou kartu a duplicitní EAN na druhé kartě opravte. Když kód
  dodavatele vede na kartu s jiným EAN, je to také chyba: opravte EAN v souboru,
  nebo kód dodavatele na kartě. Prázdný EAN se na kartu doplní, jen když ho nemá
  jiná karta.
- Potvrzení je bezpečné zopakovat: stejný náhled vytvoří příjemku jen jednou.
  Pokud se mezitím změnily karty nebo číselníky, aplikace požádá o nový náhled.
  Když stejná data zrovna upravuje někdo jiný, akci za chvíli zopakujte.

> [!TIP]
> V XLSX mějte sloupec EAN naformátovaný jako text. Číselný formát ho u dlouhých
> kódů zkrátí na vědecký zápis (`8,59E+12`) a import takový řádek odmítne.

> [!NOTE]
> Příjem ze souboru vyžaduje oprávnění k zápisu skladových dokladů. Zakládání
> karet potřebuje navíc zápis skladových karet a zakládání výrobců a hodnot
> parametrů zápis e-shopu. Bez nich náhled označí dotčené řádky jako chyby.
> Stejný import umí přes MCP server nástroje `preview_stock_receipt_import`
> a `confirm_stock_receipt_import` ([§ 105.8.9](105_MCP_server.md#10589-e-shop-a-sklad)).

## 37.5 Krok za krokem: vydat zboží

### 37.5.1 Výdej fakturou

1. V editoru [vydané faktury](15_Faktura_editor.md) vyberte u řádku **skladovou
   kartu** a **sklad**, ze kterého se zboží vydá. Zobrazí se náhled dostupného
   množství.
2. Fakturu vystavte.

**Jak poznáte, že je hotovo:** při zapnuté automatické výdejce vznikne výdejka
s původem **Vydaná faktura**. Přehled navázaných výdejek je na detailu faktury.

Výběrem karty se řádek nacení a uloží si i ceníkovou cenu karty. Je-li cena řádku nižší
(individuální cena, cenová hladina, akce nebo ruční sleva), editor pod cenou ukáže slevu
a PDF ji může rozepsat, viz [§ 15.9.3](15_Faktura_editor.md#1593-polozky).

Chybí-li zboží, vystavení skončí chybou „Nedostatek zásob pro výdej“ a faktura
zůstane konceptem. Opravte množství či sklad, nebo napřed naskladněte.

U karty se sledováním **sériových čísel** nebo **šarží** se pod řádkem zobrazí
výběr kusů, které jsou ve zvoleném skladu skladem:

- **Sériová čísla** zaškrtněte, každé číslo je jeden kus. Když kartu najdete
  vyhledáním podle sériového čísla (například VIN), číslo se vybere samo.
- **Šarže** dostanou množství, jeden řádek faktury může čerpat z více šarží.
- Kus vybraný na jiném řádku téže karty a skladu se nabídne jen ve zbývajícím
  množství.
- Štítek „vybráno 1 z 2 ks“ ukazuje, kolik zbývá. Koncept jde uložit i s neúplným
  výběrem, vystavit ale jen s výběrem v plném množství řádku (v základní jednotce
  karty). Jinak vystavení skončí chybou se jménem karty a faktura dostane číslo až
  po doplnění.
- Umístění ve skladu se nevybírá, výdejka vydá kus z místa, kde podle zásoby leží.
  Šarže uložená na více místech se vydá z nich postupně.
- Dobropis z faktury převezme vybrané kusy a vratka je vrátí na sklad. U dobropisu
  editor nabízí jen kusy, které původní faktura vydala a jiný dobropis ještě nevrátil
  (částečný dobropis tak vrací jen část). Ruční dobropis bez původní faktury nebo
  záporný řádek faktury nemá z čeho nabízet, vrácený kus zadáte ručně.
- Interní storno vydané kusy vrátí, obnovení po stornu je vydá znovu. Kopie faktury
  výběr nepřebírá, konkrétní kus se znovu neprodává.
- Po vystavení se výběr nedá změnit ani administrátorskou úpravou, editor ho jen
  ukáže. Opravu udělejte dobropisem a novou fakturou.

### 37.5.2 Ruční výdejka

1. Otevřete `Sklad → Příjemky a výdejky` a klikněte na **Nová výdejka**. Můžete
   také otevřít detail karty a použít **Nová výdejka**, která kartu předvyplní.
2. Zvolte sklad, datum, popis a řádky s množstvím. Cenu nezadáváte, spočítá se
   z klouzavého průměru při zaúčtování (u účetního FIFO z nejstarších vrstev).
3. Klikněte na **Zaúčtovat**.

**Jak poznáte, že je hotovo:** doklad `VYD-RRRR-NNNN` je zaúčtovaný a zásoba klesla.

### 37.5.3 Převod mezi sklady

V editoru dokladu přepněte typ na **Převodka**, zvolte zdrojový a cílový sklad,
přidejte řádky a zaúčtujte. Číslo má tvar `PRE-RRRR-NNNN`. Při přesunu nesledované
karty uvnitř skladu zvolte stejný sklad na obou stranách a na každém řádku dvě různá
umístění. Jedno z nich může být **Bez lokace**. Množství a ocenění celého skladu
zůstává při tomto přesunu stejné.

### 37.5.4 Faktura z příjemky

Když nakupujete zboží na zakázku, připravíte fakturu odběrateli rovnou z příjemky.

1. Otevřete zaúčtovanou příjemku a klikněte na **Vytvořit fakturu**.
2. Vyberte **odběratele**, případně **cenovou hladinu dokladu**, a označte řádky.
3. Klikněte na **Vytvořit koncept faktury**. Otevře se editor faktury.

Ceny plynou z běžného nacenění odběratele. Sériová čísla a šarže z příjemky se přenesou
na řádky faktury, výdejka při vystavení vydá právě tyto kusy. Karta bez ceny v měně dokladu
dostane cenu 0 a v editoru upozornění **Zadejte cenu**.

Příjemka ukazuje faktury, které z ní vznikly, a faktura v kartě **Sklad** svou příjemku.
Když z řádku už faktura vznikla, okno na to upozorní a řádek nabídne nezaškrtnutý. Vytvořit
druhou fakturu jde dál, stornovaná faktura se nepočítá. Dobropis k faktuře řádky
neuvolní: když zboží fakturujete znovu, zaškrtněte řádek vědomě. Taková faktura se zapíše
do historie činností.

Fakturu s řádkem bez ceny nejde vystavit, dokud cenu nedoplníte.

Sériové číslo nebo šarži, které už na skladě příjemky nejsou (prodané, převedené nebo vybrané
na jiném konceptu z této příjemky), koncept nepřevezme. Okno je vypíše dřív, než otevře editor,
a kusy doplníte v editoru. Firma, která není plátcem DPH, dostane řádky s nulovou sazbou. Identifikovaná osoba má u firmy s DIČ z jiného státu EU navíc zapnuté přenesení daně, stejně jako v editoru faktury.
U odběratele z ciziny bez přenesení daňové povinnosti zůstane tuzemská sazba a okno na to
upozorní: sazbu nebo přenesení zkontrolujte v editoru.

### 37.5.5 Oprava chybného dokladu

Zaúčtovaný doklad nejde upravit. V editoru klikněte na **Stornovat**, vyplňte
**Důvod storna** a potvrďte. Vznikne protidoklad se stejnými hodnotami.

### Etikety skladové karty

Na aktivní kartě otevřete nabídku **… → Tisk etiket**. Zvolte arch A4 nebo roli 58 × 42 mm, počet etiket a otevřete PDF. Nastavte v tiskovém dialogu měřítko 100 %. Použije se platný EAN, jinak kód skladové karty. Delší kódy skladových karet jsou na etiketě jako QR a vyžadují čtečku 2D kódů.

## 37.6 Krok za krokem: inventura

1. Otevřete `Sklad → Inventury` a klikněte na **Nová inventura**.
2. Zvolte **sklad**, **datum**, způsob zjištění skutečného stavu a odpovědné
   osoby. Pro inventuru nesledovaných karet na jedné pozici zvolte také **Lokaci**.
   Poznámka je nepovinná.
3. Počkejte, až skončí příprava očekávaných stavů (průběh je vidět v detailu
   inventury), a klikněte na **Zahájit sčítání**.
4. U každé položky zadejte **skutečně napočítané množství**. Sedí-li stav, pomůže
   **Převzít očekávané u všech**. Se čtečkou čárových kódů každý sken přičte počet
   ke kartě (podrobně v [§ 37.12.7](#37127-inventury)). Rozepsané počty průběžně
   ukládejte tlačítkem **Uložit rozpracované**, po skenech se ukládají samy.
5. U kladného rozdílu zadejte reprodukční pořizovací cenu za jednotku. Kartu,
   kterou jste našli na skladu navíc, přidejte polem **Přidat kartu nalezenou
   na skladu**.
6. Zkontrolujte rekapitulaci a klikněte na **Uzavřít**. Uzavření nejde vzít zpět.

**Jak poznáte, že je hotovo:** inventura je ve stavu **Uzavřena**, z rekapitulace
se dá proklikat na rozdílovou příjemku (přebytky) a rozdílovou výdejku (manka).
Uzavřenou inventuru vytisknete jako **inventurní soupis PDF**.

> [!WARNING]
> Dokud je inventura ve stavu **Probíhá sčítání**, nejde na daném skladu
> zaúčtovat žádný jiný pohyb. Rozdělanou inventuru proto dokončete a uzavřete.

Pro průběžné kontroly slouží na stejné stránce **cyklické inventury** (viz
[§ 37.12.7](#37127-inventury)). Cyklickou inventuru založíte výběrem **skladu**,
případně **lokace** a **kategorie (vč. podkategorií)**, a tlačítkem **Nová cyklická
inventura**. Výběr kategorie omezí sčítání na karty dané kategorie a všech jejích
podkategorií. Ostatní karty skladu uzavření cyklické inventury nezmění.

## 37.7 Krok za krokem: objednat u dodavatele

### 37.7.1 Zadání nabídky dodavatele

1. Otevřete `Sklad → U dodavatele` a přidejte nabídku: vyberte **Zboží**
   a **Dodavatele** (povinné), vyplňte **Kód u dodavatele**, **Nákupní cenu**,
   **Měnu**, **Lhůtu**, **Min. objednávku** a **Balení**.
2. Jednoho dodavatele na kartu označte jako **Hlavního dodavatele**.
3. Uložte.

Ceník dodavatele můžete nahrát najednou tlačítkem **Import ceníku** (postup v
[§ 37.12.10.2](#3712102-import-ceniku-dodavatele)).

### 37.7.2 Zjištění, co doobjednat

1. Otevřete `Sklad → Objednávky` a klikněte na **Doplnění zásob**.
2. Nastavte filtr (sklad, **Jen pod minimem**, **Koeficient**).
3. Zaškrtněte řádky a klikněte na **Vytvořit objednávky**. Vznikne jedna
   objednávka na dodavatele, vždy jako koncept. Karty bez dodavatele nebo
   množství se vypíšou jako přeskočené.

### 37.7.3 Odeslání a potvrzení objednávky

1. V `Sklad → Objednávky` otevřete koncept (nebo klikněte na **Nová objednávka**)
   a zkontrolujte hlavičku a řádky.
2. Klikněte na **PDF** a pošlete dokument dodavateli. Tlačítko **Odeslat** jen
   označí objednávku za odeslanou, e-mail nerozesílá.
3. Klikněte na **Odeslat**. Objednávka dostane číslo `OBJ-RRRR-NNNN` a zboží se
   začne počítat jako **na cestě**.
4. Potvrdí-li dodavatel jiný termín nebo množství, klikněte na **Potvrdit** a zapište
   potvrzené hodnoty.

**Jak poznáte, že je hotovo:** objednávka je ve stavu **Odesláno**, případně
**Potvrzeno**, a zboží je v dlaždici **Na cestě** na detailu karty.

### 37.7.4 Příjem zboží z objednávky

1. Na detailu objednávky ve stavu **Potvrzeno** nebo **Částečně přijato** klikněte
   na **Příjem na sklad**.
2. V dialogu zkontrolujte řádky se zbývajícím množstvím a ceny. Řádek s příznakem
   **Odhad** má cenu z objednávky.
3. Potvrďte. Vznikne rozpracovaná příjemka, skladem to zatím nehne.
4. Příjemku zaúčtujte v `Sklad → Příjemky a výdejky`.

**Jak poznáte, že je hotovo:** stav objednávky se sám přepne na **Částečně
přijato** nebo **Přijato** a pod řádky je sekce **Vzniklé příjemky**.

**Příjem čtečkou čárových kódů.** Dialog předvyplní celé zbývající množství.
Chcete-li zboží při vybalování načítat, klikněte na **Přijímat skenováním**.
Přijímaná množství se vynulují a nahoře se objeví pole čtečky. Každý sken
přičte kartu k jejímu řádku objednávky, EAN balení se přepočte na základní
jednotku karty a násobek zadáte jako `5*kód`. Je-li karta v objednávce na více
řádcích, plní se první, který ještě není kompletní. Kód, který v objednávce
není, čtečka odmítne s chybovým tónem a vibrací.

U každého řádku vidíte **přijato / objednáno** a stav **Chybí**, **Kompletní**
nebo **Přebytek**, nad řádky souhrn **Kompletní N z M řádků**. Naposledy
načtený řádek je zvýrazněný. Tlačítkem **Vyplnit vše zbývající** se vrátíte
k předvyplněným množstvím. Přebytek odešlete jen se zaškrtnutým **Povolit
nadměrné dodání**.

> [!WARNING]
> Odhadnutá cena vstupuje rovnou do klouzavého průměru karty (u účetního FIFO tvoří
> cenu vrstvy příjemky). Po doručení faktury
> proto cenu na příjemce opravte dřív, než ji zaúčtujete (viz
> [§ 37.12.11.4](#3712114-prijem-zbozi-z-objednavky)).

### 37.7.5 Když dodavatel zbytek nedodá

Na detailu klikněte na **Zavřít zbytek**. Nedodané množství zmizí z „na cestě"
a doplnění zásob ho začne navrhovat znovu. Zavřenou objednávku vrátíte tlačítkem
**Znovu otevřít**.

## 37.8 Krok za krokem: vychystat a expedovat

1. Otevřete `Sklad → Vychystání a expedice`. Úlohu založíte z konceptu výdejky,
   nebo ji otevřete z detailu prodejní objednávky.
2. Na mobilu skladník skenuje **SKU nebo EAN** jednotlivých kusů. U sledovaných
   karet vybere sériová čísla nebo šarže a lokace.
3. Z vychystaného množství vytvořte zásilku (dopravce, tracking, položky)
   a zásilku expedujte. Expedice zaúčtuje právě jednu výdejku.
4. Vrací-li zákazník zboží, založte vratku u konkrétní zásilky a zvolte výsledek:
   **Vrátit do prodeje**, **Karanténa**, nebo **Vyřadit**.

**Jak poznáte, že je hotovo:** zásilka je expedovaná, vznikla výdejka a zbytek
úlohy zůstal otevřený jen u částečné expedice.

### 37.8.1 Prodejní objednávka s rezervací

1. Otevřete `Prodej → Prodejní objednávky` a objednávku zadejte.
   Nabídka zboží u řádku ukazuje stav skladu vybraného skladu řádku a po výběru
   zboží se doplní cena podle odběratele (cenová hladina, individuální cena), kterou
   můžete přepsat.
2. **Potvrzením** objednávky se zásoba rezervuje na konkrétním skladu. Nestačí-li
   zásoba, platí zvolená politika: **Vše, nebo nic** potvrzení odmítne,
   **Povolit částečnou rezervaci** rezervuje dostupné a objednávku zařadí do fronty nedostatků.
3. Po doplnění skladu klikněte na detailu na **Rezervovat zbývající množství**.
4. Fakturu založíte akcí **Vytvořit fakturu**. Vznikne koncept vydané faktury,
   automaticky se nevystaví.
5. Objednávku pro odběratele stáhnete tlačítkem **PDF**.

## 37.9 Krok za krokem: sestavy a ocenění

1. Otevřete `Sklad → Sestavy`.
2. Záložka **Stav zásob k datu** ukazuje množství, průměrnou cenu a hodnotu po
   kartách a skladech. Sestavu zúžíte na **kategorii** (včetně podkategorií),
   tlačítkem sloupců přidáte prodejní cenu nebo poznámku karty a v poli
   **Parametr** vyberete parametr karty, který se zobrazí jako další sloupec.
3. Záložka **Ocenění k datu** spočítá stav k historickému datu. Výpočet běží na
   pozadí, průběh je vidět na stránce. Pole **Kategorie** omezí výpis na karty
   v kategorii (včetně podkategorií), takže vznikne položkový soupis kategorie
   k datu. V poli **Seskupit podle kategorií** zvolte kategorii a nad tabulkou se
   objeví hodnota zásob po jejích podkategoriích.
4. Záložka **Vývoj hodnoty** ukáže hodnotu zásob po kategoriích ke koncům měsíců
   vedle sebe. Zadejte **Od** (první sloupec je první konec měsíce od tohoto data)
   a **Do** (poslední sloupec je přesně toto datum, třeba dnešek), případně sklad
   a kategorii, jejíž podkategorie tvoří řádky, a stiskněte **Spočítat**. Výpočet
   běží na pozadí, průběh je vidět na stránce a jde ho zrušit.
5. Záložka **Prodeje** ukáže, kolik kusů, komu a za kolik jste prodali (filtry
   období, sklad, odběratel, kategorie; **Po odběratelích** a po kartách sečte).
   Při zapnutém FIFO přidá volba **Zobrazit marži FIFO** náklad a hrubou marži
   ([§ 37.12.8.1](#371281-prodeje-skladovych-karet)).
6. Pro export použijte **Export PDF** nebo **Export XLSX**.

**Jak poznáte, že je hotovo:** sestava má součtový řádek (počet položek a celková
hodnota) a export se stáhl.

## 37.10 Krok za krokem: Intrastat

Pro podání od 1. 1. 2026 se používá aplikace Celní správy InstatEvo. MyÚčto hlášení
nepodává, jen připraví CSV a zkontroluje podklady.

1. Otevřete `Sklad → Intrastat export`. V části **Práh pro vykazování** zkontrolujte,
   zda vám v daném směru povinnost vykazovat vůbec vznikla a od kterého měsíce
   ([§ 37.12.15.1](#3712151-prah-pro-vykazovani-a-zjednodusene-hlaseni)).
2. Vyberte **referenční období** (nejstarší je leden 2026) a **směr pohybu**:
   odeslání pracuje s výdejkami navázanými na vydané faktury, přijetí s příjemkami
   navázanými na přijaté faktury.
3. Nastavte **výchozí kód transakce**, **druh dopravy**, **dodací podmínky**,
   **typ věty** a případný **statistický znak** podle platných číselníků a povahy
   obchodů.
4. Klikněte na **Zkontrolovat náhled**. Opravte všechny chyby na skladových
   kartách, fakturách nebo firemních údajích a náhled vytvořte znovu.
5. U náhledu bez chyb klikněte na **Stáhnout CSV pro InstatEvo**.
6. Klikněte na **Otevřít InstatEvo**, v aplikaci zvolte import z CSV, vyberte stažený
   soubor, projděte kontroly a hlášení odešlete.

**Jak poznáte, že je hotovo:** tlačítko stažení se zpřístupnilo, náhled je bez chyb
a InstatEvo soubor přijalo.

> [!WARNING]
> Změna období, směru nebo kódu zruší předchozí náhled. Před každým stažením
> vytvořte nový.

Údaje na skladové kartě (KN8, země původu, hmotnost) viz
[§ 37.12.2.2](#371222-udaje-skladove-karty-pro-intrastat).

## 37.11 Když něco nejde

<!-- cols: 36 30 34 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| Skladový modul není pro tuto firmu zapnutý | Sklad není zapnutý v nastavení | `Firma → Nastavení`, záložka **Daně a účetnictví**, **Vést skladovou evidenci** |
| Skladová karta s tímto SKU už existuje | SKU musí být v rámci firmy jedinečné | Zvolte jiné SKU, nebo použijte existující kartu |
| Skladovou kartu nelze smazat - má skladové pohyby. Deaktivujte ji místo mazání. | Karta s pohybem se nemaže | Na detailu klikněte na **Deaktivovat** |
| Okno **Nedostatek zásob** (vystavení faktury, zaúčtování nebo storno skladového dokladu) | Doklad by způsobil záporný stav | Okno vypíše každou chybějící kartu: kód, název, sklad, požadované množství, stav skladem, kolik chybí a jednotku. Odkazem **Karta** otevřete kartu (s právem číst sklad), odkazem **Nová příjemka** založíte příjemku na tu kartu do téhož skladu (s právem zapisovat skladové doklady). Jinak snižte množství nebo změňte sklad. Záporný stav nejde povolit. Nesedí-li sklad se skutečností, srovnejte ho inventurou |
| Na skladu probíhá inventura - dokončete ji před zaúčtováním pohybu. | Na skladu je otevřená inventura | Dokončete a uzavřete inventuru (`Sklad → Inventury`) |
| Na skladu už je rozpracovaná inventura. | Na sklad smí běžet jedna otevřená inventura | Dokončete rozpracovanou |
| Upravovat lze jen rozpracovaný (draft) doklad. / Smazat lze jen rozpracovaný (draft) doklad. | Zaúčtovaný doklad se neupravuje | Použijte **Stornovat** |
| Stornovat lze jen zaúčtovaný doklad. / Doklad už byl stornován. | Storno jde jen u zaúčtovaného dokladu a jen jednou | Nic, doklad už je stornovaný |
| Stornovaný doklad nelze zaúčtovat. | Stav je jednosměrný | Založte nový doklad |
| Množství přesahuje zbývající k příjmu z faktury | Chcete naskladnit víc, než je na faktuře | Snižte množství |
| Množství přesahuje zbývající k příjmu z objednávky. Potvrď nadměrnou dodávku, nebo množství uprav. | Dodavatel dodal víc, než zbývá | Zaškrtněte **Povolit nadměrné dodání**, nebo množství snižte |
| Sklad nelze smazat - má nenulový stav nebo skladové pohyby. Deaktivujte jej místo mazání. | Sklad s pohyby nejde smazat | Sklad deaktivujte |
| Sklad s tímto kódem už existuje | Kód skladu je v rámci firmy jedinečný | Zvolte jiný kód |
| Tento dodavatel už u karty nabídku má - upravte ji. | Dvojice zboží a dodavatel může být jen jednou | Upravte existující nabídku |
| Import obsahuje chyby - nic nebylo zapsáno. | Import ceníku je vše, nebo nic | Opravte chybné řádky a nahrajte soubor znovu |
| K objednávce už existuje příjem - místo storna uzavři nedodaný zbytek („Zavřít zbytek“) | Storno je nepřípustné po prvním příjmu | Použijte **Zavřít zbytek** |
| Upravovat lze jen rozpracovanou (draft) objednávku. Odeslanou objednávku uprav přes potvrzení nebo uzavření zbytku. | Odeslaná objednávka je uzamčená | Použijte **Potvrdit** nebo **Zavřít zbytek** |
| Cena je odhad z objednávky - po doručení faktury přeceňte. | Příjemka má cenu z objednávky | Cenu před zaúčtováním přepište, nebo zaúčtovanou příjemku stornujte a přijměte znovu |
| Náhled Intrastatu hlásí chybu a CSV nejde stáhnout | Chybí KN8, země původu, hmotnost, kurz, DIČ, nebo faktura obsahuje nenavázanou položku | Doplňte údaje podle [§ 37.12.15](#371215-intrastat-export-pro-instatevo) a vytvořte nový náhled |
| Kód KN8 … není v kombinované nomenklatuře platné pro rok … | Kód na skladové kartě v nomenklatuře daného roku neexistuje, typicky po roční změně KN | Na skladové kartě v záložce **Intrastat** zadejte kód platný pro rok referenčního období a vytvořte nový náhled |
| Doklad spadá do převzaté historie skladu, kterou nejde měnit. | Datum dokladu je v období převzaté historie, nebo jde o převzatý doklad | Doklad dejte až za konec historie. Chybu v převzaté historii opravte vrácením importu a novým importem ([§ 37.4.4](#3744-prevzeti-historie-skladu-z-jineho-programu)) |
| Probíhá převzetí nebo vrácení historie skladu. | Import historie bez data přechodu právě převádí nebo vrací doklady a zamyká celý sklad | Počkejte na dokončení úlohy na stránce importu, pak doklad zaúčtujte ([§ 37.4.4](#3744-prevzeti-historie-skladu-z-jineho-programu)) |
| Ve firmě běží inventura. Import historie spusťte až po jejím uzavření. | Rozpracovaná inventura nebo cyklická inventura | Inventuru uzavřete, pak import spusťte znovu |
| Historie vede k zápornému stavu zásob. | Ve starém programu chybí příjem | Doplňte příjem do souboru, nebo zapněte doplnění technických příjemek ([§ 37.4.4](#3744-prevzeti-historie-skladu-z-jineho-programu)) |
| Pro tento den nebo později už existují zaúčtované skladové pohyby. Zvolte den po posledním takovém pohybu. | Analýzu FIFO nejde spustit k datu, kdy už skladové pohyby existují | Zvolte pozdější datum ([§ 37.12.3.2](#371232-analyza-marze-metodou-fifo)) |
| Firma už má datum spuštění nastavené. Obnovte stránku. | Analýza FIFO už je zapnutá a její datum ani způsob nejdou měnit | Obnovte stránku, nastavení je platné |
| Firma oceňuje sklad účetním FIFO, marže prodejů se počítá z něj. | Analýzu marže nejde zapnout u firmy s účetním FIFO | Nic nenastavujte, marži ukazují sestavy z účetního FIFO ([§ 37.12.3.3](#371233-ucetni-oceneni-metodou-fifo)) |
| Část zásoby z dokladu už byla vydána v režimu FIFO. Nejdřív opravte navazující pohyby. | Storno příjemky, z jejíž vrstvy už se vydávalo | Opravte nebo stornujte navazující výdeje a pak zopakujte storno |
| Skladový stav nelze spárovat s nákladovými vrstvami FIFO. / Skladový pohyb by vytvořil záporný stav FIFO. | Výdej by převýšil zásobu ve vrstvách FIFO | Zkontrolujte datum a množství dokladu a navazující pohyby. Nesedí-li sklad se skutečností, srovnejte ho inventurou nebo opravnou příjemkou |
| Doklad před začátkem účetního FIFO by změnil již převzatý počáteční stav. | Od přechodu na účetní FIFO už existují pohyby | Dejte dokladu datum od přechodu ([§ 37.12.3.3](#371233-ucetni-oceneni-metodou-fifo)) |
| Datum spadá do uzavřeného účetního období. | Pohyb oceněný účetním FIFO potřebuje otevřené neschválené období | Zvolte datum v otevřeném období |
| Náklady této příjemky nelze upravit. Ověřte typ dokladu, období a dosavadní rozpis. | Příjemka nesplňuje podmínky dodatečné úpravy nákladů | Podmínky jsou v [§ 37.12.4.4](#371244-vedlejsi-porizovaci-naklady) |
| Převzetí a vrácení skladové historie je potřeba dokončit před naplánováním FIFO. / Nejdřív dokončete probíhající převzetí historie skladu. | FIFO a import historie se vzájemně vylučují | Viz [§ 37.4.4](#3744-prevzeti-historie-skladu-z-jineho-programu) |

## 37.12 Podrobnosti a pravidla

### 37.12.1 Zapnutí modulu

Skladovou evidenci zapnete v `Firma → Nastavení` na záložce **Daně a účetnictví**
v oddílu **Vést skladovou evidenci**. Dokud ji nezapnete, sekce Sklad se v menu
vůbec nezobrazí a skladové funkce odmítnou i čtecí požadavky, aby se ven nedostala
žádná data nezapnutého modulu:

- **Vést skladovou evidenci** je hlavní přepínač. Zpřístupní skladové karty, doklady,
  inventury i sestavy a přidá do menu sekci Sklad.
- **Automatická výdejka při vystavení faktury** se zobrazí jen po zapnutí evidence
  (výchozí zapnuto). Má-li faktura řádky napojené na skladovou kartu, při vystavení
  se automaticky založí a zaúčtuje výdejka. Vypnutím přejdete na ruční vydávání zboží.
  Použijte to, chcete-li mít nad výdejem plnou kontrolu nebo výdejky slučujete
  jinak, než fakturujete.
- **Na PDF faktury rozepsat balení na základní jednotky** (výchozí zapnuto) je mezi
  volbami **Vzhled PDF dokladů** (interně `Firma → Nastavení`, klientsky
  `Firma → Nastavení firmy → Branding`). Účinek má jen se zapnutou evidencí skladu:
  u řádku fakturovaného v balení doplní PDF množství v základní jednotce
  ([§ 37.12.5.1](#371251-automaticky-vydej-pri-vystaveni-faktury)).
- **Zboží se počítá „na cestě“ od stavu** určuje, kdy se objednávka počítá jako
  zboží na cestě ([§ 37.12.9.3](#371293-na-ceste)).
- **FIFO pro analýzu marže** umožňuje sledovat náklad podle nejstarších dostupných
  příjmů ([§ 37.12.3.2](#371232-analyza-marze-metodou-fifo)).
- **FIFO pro ocenění zásob** nastavuje účetní ocenění výdejů, inventurních rozdílů
  a konečného stavu ([§ 37.12.3.3](#371233-ucetni-oceneni-metodou-fifo)).

**Způsob B je výchozí a doporučený.** V průběhu roku evidujete příjmy a výdeje
ve skladu. Nákup se projeví v nákladech a při uzávěrce aplikace zaúčtuje konečný
stav a inventurní rozdíly. Ve výsledovce a rozvaze lze zapnout **Průběžné ocenění
zásob** bez zápisu do deníku ([§ 58.7.8](58_Vysledovka_druhova.md#5878-prubezne-oceneni-zasob)).

**Způsob A** zvolte, pokud potřebujete mít v hlavní knize hodnotu zásob po každém
příjmu a výdeji. Je dostupný firmám s podvojným účetnictvím podle vyhlášky
500/2002 Sb. Volba platí pro celou firmu. U obou způsobů lze vést ocenění
váženým průměrem nebo zapnout účetní FIFO. Samotné FIFO pro analýzu marže
ocenění v deníku nezmění.

**Jak začít se způsobem A**

1. Ve **Firma → Nastavení → Daně a účetnictví** uložte zapnutou skladovou evidenci
   a podvojné účetnictví. Připravte otevřené účetní období.
2. V oddílu **Způsob účtování zásob** vyberte začátek období a způsob A.
   Zvolte **Prověřit změnu**. Ověřte rozhodný den, způsob ocenění, počty skladů
   a karet a rozdíl proti jednotlivým účtům. Doplňte důvod a odkaz na směrnici.
   Změnu potvrďte až po kontrole. Budoucí volbu uvidíte vedle současné.
   Pokud mezitím někdo opravil pohyb nebo nastavení, obnovte náhled.
   Zápis vyžaduje oprávnění k nastavení firmy, skladu a účetnictví.
3. Přechod naplánujte před prvními skladovými operacemi a před otevřením knih
   z předchozího roku. Zámky, rozpracovaná uzávěrka, inventura nebo zaúčtované
   pohyby a související zápisy v dotčené době mohou změnu zablokovat.
   Zvolte další volné období. U chybně otevřeného roku se nejprve vraťte
   v průvodci uzávěrkou ke kroku otevření roku.
4. Porovnejte počáteční hodnotu po druzích s hlavní knihou. Při převzetí skladu
   použijte import počátečního stavu. Běžná příjemka by vytvořila další zápis.
   Způsob A se z importu účetního deníku automaticky nenastaví.

**Práce během roku**

- Na přijaté faktuře přiřaďte řádky ke kartám zboží a materiálu. V A se pořízení
  účtuje na 131 a 111. Řádky služeb bez vazby na sklad posuzujte zvlášť. Příjem
  vlastního výrobku má jiný účel než nákup zboží. Na skladovou část nákupu
  nepoužívejte kartu vlastního výrobku.
- Pokud příjemka dosud neexistuje, přijměte položky z faktury. Pokud už jste
  dodávku přijali, otevřete detail přijaté faktury, vyhledejte číslo příjemky,
  vyberte řádky stejné karty a zadejte množství. Lze rozdělit jednu fakturu
  mezi více příjemek i obráceně. Párování nemění počet kusů. Při rozdílné ceně
  před potvrzením výslovně zvolte, zda opravit ocenění. K uvolnění vazby použijte
  zrušení přiřazení v detailu faktury.
- U dopravy nebo jiného vedlejšího nákladu vyberte přijatou fakturu a její
  konkrétní zaúčtovanou položku. Částka se rozpočítá podle zvolené základny.
  Dodatečná změna může upravit cenu již vydaných kusů. V deníku se zachová
  původní zápis a přibude rozdíl. Zkontrolujte i navazující převody a vratky.
- U ruční výdejky zvolte účel. Prodej, spotřeba, vrácení dodavateli, manko, škoda,
  úbytek do normy, dar a likvidace mají rozdílné předkontace. Při kombinaci
  běžných účelů použijte **Zadat na řádcích**. Ke každému řádku přiřaďte účel,
  případně středisko a zakázku. Rozdělení do více středisek vyžaduje samostatné řádky.
  Manko, škoda, dar, úbytek do normy a likvidace vyžadují každý vlastní doklad,
  protože daňové posouzení platí pro celou výdejku.
  U výdeje z faktury nevytvářejte ruční výdejku
  na stejné kusy. Převod mezi sklady firmy zachovává celkovou hodnotu.
- Storno provádějte od zdrojového dokladu. Pokud příjemku už čerpají další výdeje,
  nejprve vypořádejte navazující pohyby. Storno protidokladu je u A blokované.

| Pohyb | Výchozí MD / D |
|---|---|
| Příjem zboží, prodej zboží | 132 / 131, 504 / 132 |
| Příjem materiálu, vlastní spotřeba, prodej materiálu | 112 / 111, 501 / 112, 542 / 112 |
| Příjem vlastního výrobku, jeho prodej | 123 / 583, 583 / 123 |
| Manko zboží, přebytek zboží | 549 / 132, 132 / 648 |

**Příklad.** Zaúčtujete příjem deseti kusů zboží po 1 100 Kč. Hodnota na účtu
132 se zvýší o 11 000 Kč. Při výdeji šesti kusů na prodej přejde 6 600 Kč na účet
504 a na účtu 132 zůstane 4 400 Kč. Dokud chybí protistrana pořízení, kontrola
ukáže i zůstatek −11 000 Kč na účtu 131. Výnos a DPH řeší prodejní doklad.
Skladové zaúčtování samo neurčuje daňovou uznatelnost škody ani případné
vypořádání DPH u manka nebo daru.

V **Sklad → Sestavy** vyberte záložku **Kontrola způsobu A**, nastavte datum a zvolte
**Zkontrolovat zůstatky**. Jak vyřešit rozdíly vysvětluje
[uzávěrka](72_Uzaverka.md#7248-krok-9-zasoby).

#### Volitelné postupy způsobu A

U způsobu A zapněte v nastavení firmy jen postupy, které používáte. Datum u
způsobu určuje, jak se budou účtovat pohyby. Přepínače platí pro celou firmu
ihned po uložení. Uživatel současně potřebuje příslušná přístupová práva.
Při výchozím B bez historie A se další záložky nezobrazují. Po návratu z A na B
můžete v sestavách zkontrolovat staré doklady k datu, kdy ještě platil způsob A.

| Volba | Kde pokračovat |
|---|---|
| Analytické účty zásob podle skladu | Po uložení ve stejném oddílu nastavení firmy |
| Přímá spotřeba vybraného materiálu | Nastavení firmy → Přímá spotřeba vybraného materiálu a příslušný řádek přijaté faktury |
| Nevyfakturované dodávky a zásoby na cestě | Sklad → Sestavy → Kontrola způsobu A → Otevřená pořízení, Případy vypořádání a Počáteční stavy |
| Manka, škody, daňové posouzení a opravné položky | Sklad → Sestavy → Daně a opravné položky |
| Reklamace, nedodané zboží a karanténa | Sklad → Sestavy → Dodání a reklamace |
| Účetní údaje skladu v integracích | Přístupy k API, čtecí nástroje MCP a odběr účetní události skladu |

Ve způsobu A zapisuje zaúčtování i storno skladového dokladu do deníku. Přes API
token je proto e-shop nebo jiná integrace provede jen se zapnutou volbou
**Účetní údaje skladu v integracích**. Bez ní odpoví chybou `token_write_forbidden`.
V aplikaci se nic nemění.

**Oprava ceny příjemky po zamčení a pozdní doprava**

V nastavení firmy zapněte **Nevyfakturované dodávky a zásoby na cestě**.
K potvrzení potřebujete právo zapisovat do skladu i účtovat do deníku a přístup
k přijatým fakturám. Vypořádání nemění množství ani datum původního příjmu.

1. Na přijaté faktuře v části **Párování se zaúčtovanými příjemkami** vyberte
   položku, zadejte číslo příjemky a zvolte **Vyhledat**. Zkontrolujte řádek
   a zadejte jen množství, k němuž se faktura vztahuje.
2. Pokud chcete samostatný zápis, vyplňte **Datum spárování nebo dodatečného
   vypořádání**. Musí být v otevřeném, nezamčeném období A a nesmí předcházet
   příjmu ani zaúčtování faktury. Prázdné pole dovolí při otevřené historii
   opravit přímo původní ocenění. Při zámku nebo následném schváleném
   posouzení výdeje aplikace nabídne samostatnou úpravu, pokud má vhodné datum.
3. Zvolte **Spárovat**. Při rozdílu cen nejprve ověřte datum a rozdělení částky
   na sklad a náklady. Zaškrtněte souhlas a potvrďte spárování. Při změně
   podkladů ověřte nový návrh. Doklad v deníku otevřete z uložené vazby.
4. Dopravu nebo clo doplňte v oddílu vedlejších nákladů původní příjemky.
   Vyberte zaúčtovanou fakturu, řádek a základnu rozvržení. Při úpravě
   zkontrolujte celý rozpis včetně dřívějších nákladů. Zvolte den vypořádání,
   prohlédněte náhled dopadu včetně účtů a až potom změnu uložte.

Při příjmu deseti kusů po 100 Kč, výdeji čtyř kusů a faktuře na 1 200 Kč
je rozdíl 200 Kč. Zbývá-li právě šest kusů této dodávky, připadne na zboží
120 Kč (MD 132 / D 131) a na vydanou část 80 Kč (MD 504 / D 131).
U spotřeby materiálu odpovídají výchozí účty 112, 111 a 501. Při prodeji
materiálu ověřte náklad na 542, u manka typicky 549. Při kompletaci
čtyř kusů bez dalších nákladů připadne po zdražení 720 Kč na zbývající
materiál a 480 Kč na dosud neprodané výrobky. Při vrácení dvou ze čtyř
prodaných kusů zboží zákazníkem bude hodnota zboží 960 Kč a náklad
240 Kč. Ověřte vlastní analytiky a návazné doklady. Při poklesu ceny se
strany otočí. Při úplném prodeji bez vratek připadne celý rozdíl na náklady. Podíl se
určuje podle používaného FIFO nebo váženého průměru včetně převodů mezi sklady.
Ověřte soulad rozvržení s vnitřní směrnicí a u posouzeného manka také daňový
dopad. Původní daňový protokol se sám nezmění.

Pro opravu párování zadejte datum zrušení a zvolte **Zrušit spárování**.
Při pozdějším zrušení se zohlední i mezitím vydané kusy. Zápis nerušte
samostatně v deníku. Dodatečný pohyb před již zaúčtovanou úpravu může být
odmítnut, protože by zpětně změnil její rozdělení. Převzatou uzamčenou
historii nelze tímto postupem přepisovat.

**Vratka dodavateli a přijatý dobropis**

1. Zapněte tutéž volbu pro vypořádání pořízení. Vystavte výdejku s účelem
   vrácení dodavateli a zaúčtujte přijatý dobropis se stejnou skladovou kartou.
   Pořadí dokladů je libovolné. Pouhou cenovou slevu bez fyzického vrácení
   kusů tímto postupem nepárujte.
2. V detailu dobropisu otevřete **Vypořádání dobropisu dodavatele → Spárovat
   vratku**. Zvolte položku, vyhledejte číslo výdejky a vyberte řádek.
   U ruční výdejky bez vazby na nákup ověřte dodavatele podle předávacího
   dokladu. Zkontrolujte množství a otevřený den nejdříve k pozdějšímu
   z obou zápisů. Lze vypořádat jen část.
3. Prohlédněte náhled a potvrďte vypořádání. U zboží vráceného ve skladové
   ceně 200 Kč a dobropisu na 160 Kč bez odpočitatelné DPH se doúčtuje
   40 Kč MD 504 / D 131. U vyššího dobropisu je směr opačný. Při odlišných
   analytikách ověřte i jejich převod. Při stejné částce a účtu stačí vazba.
4. Na záložce **Historie vypořádání** zkontrolujte číslo výdejky a případný
   zápis. Před opravou podkladu zrušte vazbu ke zvolenému otevřenému dni.
   Storno zachová oba původní doklady. Je-li doklad převzatý bez průkazného
   rozpisu účtu pořízení po řádcích, aplikace párování nenabídne.

**Měrné jednotky, dodavatel a den spárování**

Před zaúčtováním nastavte na kartě převod každého balení použitého na faktuře.
U kusové karty lze použít ks, ks., kus, kusy nebo kusů. Výslovně nastavené
balení má přednost. U jiné neznámé jednotky opravte doklad nebo doplňte převod.
Zaúčtováním se uloží
obě jednotky, převodní poměr, základní množství a hodnota. Pozdější změna
balení nezvýší zbývající množství u už přijaté dodávky. Nová faktura na
1 karton po 8 kusech dovolí přijmout 3 kusy a poté zbývajících 5.

U ruční příjemky i vratky ověřte dodavatele a dodací list. Na některých
řádcích může zbývat volné množství po předchozím spárování. Pokud jde
o jiného dodavatele, rozdělte dodávku na řádky. Skutečné společné převzetí
doložte číslem dodacího listu a zdůvodněním výjimky. Nesmí tím vzniknout
rozpor s přiřazenou objednávkou. Po stornu původní vazby k 5. únoru je možné
uvolněné množství znovu použít nejdříve 5. února. Lednové čerpání zůstane
doložené původní vazbou.

**Cenová sleva bez fyzické vratky**

1. U přijatého dobropisu rozlište slevu z ceny a vrácené kusy. Při kombinaci
   oddělte obě části do samostatných položek. Pro slevu nevystavujte výdejku.
2. U zaúčtovaného dobropisu otevřete **Vypořádání dobropisu dodavatele →
   Cenová sleva bez vratky**. Ověřte původní fakturu. U samostatného dobropisu
   vyhledejte jednu nebo více faktur. Označte řádky příjemek na odpovídající
   kartě od stejného dodavatele se shodným účtem pořízení a sazbou DPH.
3. Automatické rozdělení používá zbývající pořizovací cenu po předchozích
   slevách a po odečtení kusů vrácených dodavateli. Při volbě **Rozdělit
   částku ručně v Kč** vyplňte kladné částky.
   Musí pokrýt celou položku. Při základech 300 a 700 Kč se sleva 100 Kč
   automaticky rozdělí na 30 a 70 Kč.
4. Uveďte den zjištění slevy, datum vypořádání a podklad. Ověřte období
   opravy odpočtu podle [§ 74 ZDPH](https://www.zakonyprolidi.cz/cs/2004-235#p74).
   Při odlišném měsíci zkontrolujte Knihu DPH a případnou potřebu opravy
   podání. Datum účetního vypořádání tuto kontrolu nenahrazuje. Nevkládejte
   DPH podruhé. Vypořádání ceny nemění daňové datum dobropisu.
5. Otevřete **Náhled dopadu**. Příklad pro deset kusů po 100 Kč a čtyři
   prodané kusy po slevě 100 Kč ukáže snížení hodnoty zásob o 60 Kč
   na 540 Kč a snížení nákladu o 40 Kč na 360 Kč. Zbývá šest kusů.
   Potvrďte po ověření rozpisu. Změní-li se mezitím podklady, načtěte
   nový náhled. Před opravou zrušte vypořádání celé položky včetně všech
   napojených příjemek. V historii zůstane původní zápis i storno.

**Sleva po vratce dodavateli.** Z deseti kusů po 100 Kč jste dva vrátili
dodavateli a tři prodali. Nejprve vypořádejte dobropis za vrácené kusy.
U další slevy 80 Kč zkontrolujte základ 800 Kč. Na pět zbývajících kusů
připadá sleva 50 Kč, na prodané kusy 30 Kč. Hodnota skladu je 450 Kč,
náklad na prodej 270 Kč. Ověřte nulový zůstatek pořízení za tuto dodávku.

**Kontrola starších dokladů**

V **Sklad → Sestavy → Kontrola starších dokladů** zadejte datum. Výběr
začíná vždy 1. ledna zvoleného roku. U hospodářského roku prověřte samostatně
obě kalendářní části. Pro tuto kontrolu zapněte vypořádání pořízení.
Pro daňovou záložku zapněte také daňové posouzení zásob.

- **Cenové opravy** ukážou uložený rozpis. U staršího zápisu bez rozpisu
  zvolte **Porovnat pohyby**. Porovnejte evidovaný a dopočtený podíl
  na skladě a účel dotčených výdejů. I při nule může být nesprávný nákladový
  účet. Po ověření podkladů uveďte důvod a schvalte vytvoření návrhu v CSV.
  Pokud nejde staré vazby jednoznačně obnovit, porovnejte příjemky, výdejky,
  převody, kompletace a storna ručně.
- **Měrné jednotky** porovnávají původní množství s přepočtem podle dnešního
  číselníku a čerpáním faktury. Ověřte dodací list. U dokladu bez původního
  poměru se rozdíl zobrazí také při uzávěrce jako MJ s číslem řádku.
- **Daňové posouzení** slouží ke kontrole původního protokolu, nedaňové části
  a DPH. Prověřte zvlášť pozdější změny ceny a náhrady. Uživatel s přístupem
  k podáním může otevřít přiznání za období dokladu. Jde o výběr podle období,
  přítomnost konkrétního dokladu v podání je potřeba ověřit.

Kontrola ani export nic nepřeúčtují. Zvlášť posuďte změnu odhadu a významnou
chybu minulých let. U původního dohadu uložte výsledek do jeho posouzení
a připojte odpovídající doklady. Uzavřenou historii nepřepisujte.

**Analytika podle skladu a druhu zásoby**

1. Připravte aktivní analytiky v účtové osnově. V nastavení vyberte účinnost,
   sklad a druh zásoby. Například pro zboží v prodejně použijte 132001 a pro
   centrální sklad 132002, pokud tak máte označené účty pod 132. Pro ostatní
   kombinace ponechte **Účet z předkontace**.
2. U skladu se zůstatkem nastavte změnu k prvnímu dni období před pohyby.
   S právem účtovat vyberte **Náhled převodu zůstatků**. Zkontrolujte
   převáděné částky i účty a zvolte **Uložit a zaúčtovat převod**. V deníku
   dohledáte zápis podle označení `SKL-AN-`. Pokud rozdělení už souhlasí,
   použijte **Uložit bez převodu**. Při nesouladu s knihou, nejednoznačných
   dimenzích nebo cizí měně nejprve zkontrolujte otevření knih a případně
   rozdělte zápis ručně. Zachovejte starší použitou analytiku.
3. Přesuňte například zboží za 800 Kč z centrálního skladu do prodejny.
   U těchto účtů očekávejte MD 132001 a D 132002 po 800 Kč. Hodnota firmy
   se nezmění. V **Odsouhlasení analytik** musí souhlasit oba účty jednotlivě.
   Rozdíly +800 Kč a −800 Kč se v součtu skryjí.

**Výjimka pro přímou spotřebu materiálu**

Pokud ve vnitřní směrnici vymezíte konkrétní materiál, který se při nákupu
ihned spotřebuje, povolte příslušnou volbu firmy. Na záložce přímé spotřeby
vyhledejte kartu materiálu. Vyberte dobu platnosti, uveďte odkaz na směrnici
a důvod, zvolte **Schválit pravidlo**. Ověřte obě data před schválením.
Období pro stejnou kartu se nesmějí překrývat. Volte konec s ohledem na
případný přechod na B. Schválené pravidlo s platností přes tuto hranici
přechod zablokuje.

Na běžné přijaté faktuře vyberte kartu a pouze pro skutečně spotřebovanou část
označte **Přímo do spotřeby na 501, bez příjemky**. Nespotřebovaný zbytek
zadejte na jiný řádek bez výjimky. Například při okamžité spotřebě materiálu
za 100 Kč a nákupu zboží za 200 Kč má předpis obsahovat 501 za 100 Kč a 131
za 200 Kč před případnou DPH. K příjmu se nabídne jen zboží. Při uzávěrce
ověřte, že z přímo spotřebovaného materiálu nic nezbylo. Výjimka vyžaduje
platnost k datu dokladu i účtování. Nelze ji použít na zboží, dlouhodobý
majetek, řádek ze skladové objednávky ani odpočet zálohy.

**Vedlejší náklady a změna ceny**

Na příjemce vyberte zaúčtovanou položku služby, částku a způsob rozvržení.
U cla doplňte číslo celního dokladu k položce přijaté faktury. Číslo samo
nezaúčtuje clo ani dovozní DPH. Pro rozvržení podle hmotnosti vyplňte
hmotnost u všech dotčených karet. Dvě položky o celkové hmotnosti 2 a 3 kg
si z dopravy 500 Kč rozdělí 200 Kč a 300 Kč. Podle množství by při stejném
počtu kusů připadlo na každou 250 Kč.

Před změnou vedlejšího nákladu na zaúčtované příjemce použijte **Náhled dopadu**.
Zkontrolujte nejen zůstatek na skladě, ale také již vydané kusy, převody, účty,
střediska a zakázky. Dlouhý rozpis ukazuje nejvýše 250 účetních řádků.
Při změně podkladů zopakujte výpočet. Zasahuje-li oprava do uzavřeného období,
předejte rozdíl účetnímu k rozhodnutí o období a druhu opravy. Druhou příjemkou
byste zvýšili i počet kusů.

**Faktura před dodávkou nebo dodávka před fakturou**

1. V **Kontrole způsobu A** zvolte rozhodné datum. V **Otevřených pořízeních**
   porovnejte zbývající množství a částku se smlouvou, přepravním dokladem,
   fakturou a skladovým dokladem. Prověřte stáří položek. Přehled můžete
   stáhnout jako CSV. Je-li doklad jen nespárovaný, nejprve přiřaďte jeho řádky.
2. Pokud zásoba firmě k tomuto dni patří a chybí druhá strana, zvolte
   **Připravit návrh**. Zadejte pouze dotčenou část, podklad rozhodnutí, termín
   a odpovědnou osobu. Ověřte částku a uložte návrh. Návrh ještě nemění deník.
3. V **Případech vypořádání** otevřete detail a ověřte strany účtů. Při shodném
   dřívějším zápisu zvolte **Připojit existující zápis**. Ověřte i původ a číslo
   dokladu. Pokud zápis chybí, zvolte **Potvrdit případ**. Při konfliktu částek
   nejprve vyjasněte původ rozdílu.
4. Po doručení zboží přijměte skutečný počet z navázané faktury. U došlé faktury
   ji přiřaďte k původní příjemce. Posuňte datum kontroly na den vypořádání,
   v detailu vyberte odpovídající podklad a zvolte **Uvolnit**. Ověřte zbytek
   a zápis v deníku. Každý další podklad použijte zvlášť.
5. Chybný návrh zrušte. U potvrzeného případu stornujte nejprve související
   uvolnění a potom původní zápis z detailu případu. U převzatého zápisu
   před stornem prověřte dopad také v původním účetnictví.

| Příklad u zboží | K rozvahovému dni | Po doplnění podkladů |
|---|---|---|
| Ze 100 vyfakturovaných kusů po 100 Kč přišlo 60, dalších 40 již patří firmě | 139 / 131 za 4 000 Kč | Přijměte 25 ks a uvolněte 131 / 139 za 2 500 Kč. Na cestě je 1 500 Kč. Po dalších 15 ks a uvolnění je zůstatek nulový. |
| Přijato 10 ks po 100 Kč bez faktury, 6 už prodáno | 131 / 389 za 1 000 Kč. Důležitá je celá nevyfakturovaná dodávka. | Po přiřazení faktury uvolněte 389 / 131. Rozdíl skutečné ceny posuďte zvlášť. |

Pro materiál se místo 131 a 139 používají 111 a 119. Samotné časové
pořadí dokladů nerozhoduje o vlastnictví. Chybí-li podklad k uvolnění,
zkontrolujte datum, kartu, vazbu na položku, již využité množství a zaúčtování.
Nepřidávejte druhý ruční zápis ke stejnému případu.

**Rozdíl mezi dohadem a skutečnou cenou**

V detailu potvrzené nevyfakturované dodávky vyberte **Posoudit rozdíl**.
Zadejte den zjištění, datum navazujícího postupu a rozdíl v Kč se znaménkem.
Uveďte, zda okolnost existovala již k rozvahovému dni, zda jde o opravu chyby
nebo změnu odhadu a zda je rozdíl významný. Doplňte důkaz, dopad na každý rok
a odůvodnění. Uložení uchová záznam rozhodnutí. Samotné částky v deníku
a ocenění na kartě zůstanou beze změny.

- Při původním ocenění 10 000 Kč, nové ceně 10 500 Kč a již vydaných 60 %
  z jedné dodávky připadá při rovnoměrném rozdělení rozdílu 300 Kč na úbytek
  a 200 Kč na zbývající stav. Pokud lze opravit původní období, pokračujte
  přes párování přijaté faktury a před potvrzením částky ověřte.
- Je-li historie zamčená nebo schválená, zvažte s účetní samostatné vypořádání
  v otevřeném období podle postupu výše. U již vypořádaného rozdílu nevytvářejte
  další ruční zápis. Kladný rozdíl vyžaduje na účtu pořízení stranu D, záporný
  stranu MD. Samotný zápis na 389 nestačí. Lze také uložit stav **Čeká na rozhodnutí**.
  Při samostatném zápisu dohledávejte přesný účet, částku a den. Po stornu
  připojeného zápisu zkontrolujte upozornění a zapište nové posouzení.
  Aplikace sama neúčtuje na 426 a nepřepisuje minulý rok.

**Přelom období a podklady ke kontrole**

U volby pro nevyfakturované dodávky se s oprávněním číst vydané faktury
zobrazí záložka **Přelom období**. Nastavte poslední den období. Rozlište
dodávku bez výnosu, vyúčtování bez odpovídajícího výdeje a chybějící spojení
dokladů. Například při prosincovém výdeji a lednové fakturaci doložte den
předání a zkontrolujte výnos i náklad. Porovnejte účetní řádky včetně vratek,
oprav a středisek. Rozdíl mezi marží faktury a účetním výsledkem může
způsobit datum výdeje. Sestava je stránkovaná. Úplný export zahrnuje
také řádky ze zbývajících stran. Uložte jeho otisk. Při změně podkladů
nejprve načtěte aktuální sestavu a znovu ji ověřte.

Při dodání deseti kusů a fakturaci čtyř zbývá prověřit šest kusů. Při ceně
150 Kč za kus je to 900 Kč. Ověřte předání, jednotky a vratky. Podle dokladů
připojte konkrétní řádek vydané faktury nebo doložený zápis časového rozlišení
či dohadu (385 nebo 388), množství, částku u zápisu a podklad. Zrušení vazby
vrátí nevyřešený rozdíl do kontroly. Výnos a datum plnění pro DPH ověřte
samostatně. U prosincového prodeje s lednovým doúčtováním nákladu 80 Kč
hledejte rozdíl v lednu s odkazem na původní výdej. Při stornu zkontrolujte
oba pohyby i jejich čistý součet.

Převod vlastnictví, cizí zboží, sady a nejednoznačné vazby prověřte jednotlivě.
Kontrola neposouvá DUZP a nevystavuje fakturu. U položek označených jako
orientační se vychází z aktuální podoby faktury. Také čísla a vazby dokladů
se mohou později změnit. K uzávěrce si uložte CSV z načtené sestavy a původní
doklady. Nové načtení po opravě faktury může vrátit odlišné údaje.

Na záložce **Kontrola zásob** stáhněte s právem číst přijaté faktury
**Stáhnout úplnou kontrolu v CSV**. Soubor zahrnuje i řádky pořízení a chybějící
zápisy nad limitem náhledu, součty, analytiky, datum, verzi formátu a otisk
otevřených položek. Uložte jej spolu s přehledem otevřených případů.
Po změně dokladů vytvořte export znovu.

**Manka, škody, úbytky, likvidace a dary**

V nastavení firmy zapněte **Manka, škody, daňové posouzení a opravné položky**.
U volby rozhoduje začátek vybraného účetního období. Změna v dalším roce
zachová posouzení starších výdejů. Při první změně se jako výchozí stav
starších období uloží dosavadní nastavení. Při nesouladu s dřívějším podáním
porovnejte podklady s archivem.

V **Sklad → Sestavy → Daně a opravné položky → Posouzení výdejů** vyhledejte
výdejku. Při různých důvodech vyřazení rozdělte výdej na samostatné doklady.
Připravte podklady k dani z příjmů a samostatně rozhodněte o DPH.

1. Uveďte skutečný důvod, průkazné podklady a rozhodná data. Pro normovaný
   úbytek ověřte v **Normách úbytků** platnost normy, sklad, kartu, zbývající
   limit a množství. Je-li v normě jen část, posuďte i zbytek. U náhrady
   ověřte vazbu na zaúčtovanou částku. U pozdější náhrady doložte, jaká
   část byla v minulém období skutečně vyloučena.
2. U likvidace zapište příčinu, způsob, místo, den a čas, naložení se
   zlikvidovanými zásobami, odpovědnou osobu a odkaz na protokol. U zboží
   s omezením oběhu doložte splnění podmínek. Samotné prošlé datum na obalu
   nepovažujte za úplný podklad. Ověřte [§ 24 odst. 2 písm. zg) ZDP](https://www.zakonyprolidi.cz/cs/1992-586#p24).
3. U daru ověřte počet předávaných celků a hodnotu jednoho předmětu či celé
   sady. U předmětu za 1 000 Kč nelze bez podkladu použít 500 Kč. Na hranici
   500 Kč zkontrolujte i haléře a podmínky označení a spotřební daně podle
   [§ 25 ZDP](https://www.zakonyprolidi.cz/cs/1992-586#p25). Pro DPH samostatně
   rozlište obchodní vzorek, dárek v rámci ekonomické činnosti a pořízení
   bez nároku na odpočet. U přiznané daně na výstupu ověřte doklad, částku
   a datum podle [§ 13 ZDPH](https://www.zakonyprolidi.cz/cs/2004-235#p13).
4. Před dokončením přiznání projděte i nevyřízená posouzení. Nepodložené
   náklady na dotčené úbytky aplikace předběžně vyloučí. U doloženého manka
   400 Kč s náhradou 350 Kč ve stejném období zkontrolujte nedaňových 50 Kč.
   Posouzení dokončete ještě před zahájením uzávěrky, v uzavíraném období už
   je změnit nejde. Uzávěrka na neposouzené úbytky upozorní a odkáže sem.
   Bez zapnutého daňového posouzení zásob se úbytky v přiznání řídí jen
   daňovou uznatelností účtu.
5. U vyrovnání odpočtu podle § 77 ZDPH posuďte zvlášť i náklad z DPH. Náhrada
   400 Kč pokryje manko 400 Kč, ale ne vyrovnání DPH 84 Kč. Aplikace pak
   rozhodnutí o uznatelnosti DPH nepředvyplní a vyžádá si ho. Za uznatelný ho
   předvyplní jen tehdy, když náhrada pokryje zásobu i DPH.
   Zdražení o 80 Kč znamená přezkum 130 Kč. Ověřte rozdíl v podkladech
   DPPO nebo DPFO, původní protokol a návaznou opravu. Nepřičítejte částku
   podruhé jen proto, že nákladový účet je už označený jako nedaňový.
   U DPPO porovnejte výsledek hospodaření na řádku 10, přičtení na řádku 40
   a součet v tabulce A přílohy č. 1. Například při výnosu 100 010 Kč, plně
   nedaňovém manku 400 Kč a souvisejícím nedaňovém nákladu DPH 84 Kč je
   výsledek 99 526 Kč a přičtení 484 Kč. Bez jiných úprav je na řádku 200
   opět 100 010 Kč. V návrzích k ručnímu přičtení zkontrolujte zbylé zápisy,
   zejména pokud používáte vlastní nastavení daňovosti účtu 549.

**Jedna inventura s více kartami**

1. V **Normách úbytků** ověřte pro každou kartu sklad, období platnosti
   a zbývající množství. Ekonomické zdůvodnění normy uschovejte spolu
   s podklady k inventuře podle [§ 25 odst. 2 ZDP](https://www.zakonyprolidi.cz/cs/1992-586#p25-2).
2. V posouzení inventurního manka zadejte u příslušných karet skutečný
   přirozený úbytek. Nevyčerpaný limit jedné karty nelze použít na jinou.
   Zbytek manka a případné vyrovnání DPH ověřte samostatně.
3. Například u pěti chybějících kusů po 100 Kč doložíte tři kusy v normě.
   U druhé karty chybí dva kusy po 60 Kč, v normě je jeden kus.
   Do normy se zahrne 360 Kč. Bez náhrady a dalších úprav zbývá
   260 Kč k přičtení. Po změně ocenění zkontrolujte jednotlivé karty znovu.
4. Je-li třeba změnit kontaci, zkontrolujte **Návrh přeúčtování přirozeného
   úbytku** včetně analytik. Schválením uložíte návrh a podklad. Zápis
   vytvořte zvlášť v deníku k datu výdejky a po zaúčtování použijte
   **Připojit zápis**. Ověřte obě strany i částku. U stejného nákladu
   znovu nezadávejte ruční úpravu řádku 40 DPPO. Před odpojením ověřte,
   jak se změní daňové posouzení podle použitých účtů.

**Reklamní předmět po změně ceny**

V daňovém posouzení zásob zvolte období změny ceny a zaškrtněte
**Reklamní předměty přeceněné v období**. V původním protokolu otevřete
**Posoudit nové ocenění**. Ověřte počet předmětů či sad a doložte hodnotu
jednoho celku bez DPH. Při změně ze 490 na 510 Kč znovu posuďte původně
uznaný náklad. Při poklesu na 500 Kč ověřte i označení předmětu a ostatní
podmínky. Pokud jste původně dokládali předmět nad limitem, uložte tento
údaj už při prvním posouzení.

DPH ověřte samostatně k okamžiku poskytnutí. U přecenění v dalším období
doložte také závěr pro původní rok. Ověřte s účetní dopad na původní přiznání
i na nákladový rozdíl v roce přecenění. Uložením posouzení se dříve podané
přiznání nezmění.

**Vyrovnání odpočtu u ztráty zásob**

- Nejprve posuďte průkaznost zničení, ztráty nebo odcizení. Při použití
  [§ 77 ZDPH](https://www.zakonyprolidi.cz/cs/2004-235#p77) ověřte den
  zjištění, podklad rozhodnutí a příslušné období. Liší-li se datum od protokolu,
  zdůvodněte rozdíl. Berte v úvahu i den, kdy jste se o ztrátě měli a mohli dozvědět. U jednotlivých faktur
  ověřte množství v původní i základní jednotce a již použitý podíl.
  Při nejednoznačném původu zvolte **Náhradní metoda** jen s průkaznou
  kalkulací a odůvodněním. Uložte její podklady spolu s protokolem.
- Při souběhu poměru a krácení vyberte v přijaté faktuře **Poměrný odpočet**,
  zadejte procento podle § 75 a výslovně zaškrtněte také koeficient podle § 76.
  Volba se zobrazí u položky napojené na skladovou kartu při aktivním
  daňovém posouzení zásob A. Platí pro celý doklad bez rozpisu alokací.
  Zálohový koeficient nastavte pro daný rok před uložením. Samotná volba
  kráceného odpočtu nepoužívá procento ze staršího poměrného nastavení.
- Zkontrolujte původní daň, skutečně uplatněný odpočet, poměr podle § 75,
  krácení podle § 76, dobropisy, případné opravy neuhrazených závazků
  a obnovení odpočtu po úhradě podle [§ 74b](https://www.zakonyprolidi.cz/cs/2004-235#p74b).
  Příklad pro 4 z 10 stejných kusů při původní dani 210 Kč a bez dalších oprav
  dává při plném nároku 84 Kč, při poměru 60 % částku 50,40 Kč a při dalším
  krácení 50 % částku 25,20 Kč. Při nulovém nároku není co vyrovnávat.
- Před potvrzením porovnejte náhled s účtem 343 a Knihou DPH. Samotné
  snížení odpočtu podle § 77 zkontrolujte se záporným znaménkem na řádku 45
  přiznání, mimo kontrolní hlášení. Rozlišujte haléře v účetnictví a celé
  koruny ve výsledném XML. Při krácení prověřte původní rok, koeficient
  a roční vypořádání na řádcích 52 a 53. Již vypořádanou část nekráťte
  znovu. Viz [metodika GFŘ k § 77](https://financnisprava.gov.cz/assets/cs/prilohy/d-seznam-dani/Informace-par77_ZDPH.pdf#page=11).
- Příklad krácení ve stejném roce bez dalších oprav. Za leden je na kráceném
  ř. 46 daň 210 Kč a při 60 % na ř. 52 odpočet 126 Kč. V únoru chybí čtyři
  z deseti kusů. Účetní zápis činí 50,40 Kč, krácený sloupec ř. 45 a 46
  obsahuje −84 Kč a ř. 52 obsahuje −50 Kč. Při konečném koeficientu 100 %
  vyjde ř. 53 jako (210 − 84) − (126 − 50) = 50 Kč. U samotného poměru
  podle § 75 patří poměrná část do plného sloupce.
- U plně nedaňového manka za 400 Kč s nedaňovým nákladem z vyrovnání
  odpočtu 84 Kč ověřte celkem 484 Kč. U části s náhradou doložte samostatné
  posouzení daňové uznatelnosti. Viz [stanovisko GFŘ ke KV 510](https://financnisprava.gov.cz/assets/cs/prilohy/d-prispevky-kv-kdp/zapis_KV_KDP_2018-01.pdf#page=5).
- Získáte-li později důkaz o ztrátě po podání přiznání, použijte
  **Přezkoumat vyrovnání po podání**. Zaznamenejte den, důvod a podklad.
  Ověřte správný opravný postup, případné roční vypořádání a nezávisle
  připravený účetní zápis. Potvrďte, že doklady prokazují důvod obnovy
  u všech dotčených zásob. Při částečném nálezu tuto volbu nepoužívejte.
  Zvolte **Připojit opravný zápis** a ověřte
  rozdíl v dodatečném přiznání za původní období. Původní podání se zachová.
  Dodatečné přiznání zkontrolujte a podejte samostatně. Pozdější dobropis,
  změnu původního poměru, přechod mezi roky nebo starý zápis bez průkazného
  rozpisu vždy samostatně prověřte s účetní.

**Pracovní počátek a návrat k B**

V **Počátečních stavech** nastavte den nového období A. Dokud je minulý rok
otevřený, uložte pracovní verzi s důvodem a odkazem na sestavu. Po doúčtování
prosincové dopravy obnovte porovnání a uložte další verzi. Po otevření knih
vyberte původní verzi, ověřte změnu ocenění a rozdíl proti otevírací rozvaze.
Běžné lednové pohyby se do porovnání počátku nepřičítají. Ani opakované uložení
verze nezakládá příjemku ani zápis do deníku.

Před přechodem na B vypořádejte otevřené dohady, zásoby na cestě a opravné
položky. Je-li návrat k B již naplánovaný a potřebujete otevřít nový případ,
změňte plán pro dané období zpět na A a po vypořádání znovu prověřte přechod.
Zkontrolujte také všechny karantény. Vypnutí volby se staršími analytikami,
aktivním posouzením nebo rozpracovanými případy může být zablokované.
Platné daňové posouzení nerušte jen kvůli skrytí záložky.

**Dodání a reklamace**

Vyhledejte zaúčtovaný skladový doklad podle čísla. Vyberte řádek a rozlište
reklamaci, chybějící část, čekání na dobropis, čekání na předání nebo karanténu.
Uveďte množství, odpovědnou osobu, datum zjištění, termín a odkaz na podklad.
Případ chybějící části vyžaduje existující řádek dodávky. U zcela nedodané
faktury začněte v otevřených pořízeních.

Do karantény lze dát příjem nebo převod na cílovém skladu. Z 10 ks při blokaci
4,5 ks zbývá pro výdej nejvýše 5,5 ks. Rezervace omezují množství, které lze
nově blokovat. Při vychystávání se kusy v karanténě nenabízejí k výdeji.
Blokace platí za kartu a sklad,
bez výběru konkrétní šarže. Po kontrole zvolte **Vyřešit**, doplňte výsledek,
datum a číslo navazujícího dokladu a zvolte **Uzavřít případ**. Tím uvolníte
blokované množství. Skutečné vrácení dodavateli, dobropis, výměnu a úbytek
zpracujte příslušnými doklady. Čekání na předání samo nemění výnos ani deník.

**Manka, škody, normy a snížení hodnoty**

1. Na záložce **Daně a opravné položky** načtěte období výdeje. U úbytku
   do normy nejprve založte schválenou normu pro konkrétní sklad, kartu
   a období. Uveďte množstevní limit v základní jednotce a podklad výpočtu.
   Čerpání patří k samostatné výdejce s účelem úbytku do normy na jednu kartu.
   U inventurního manka se norma automaticky neuplatní. Stejný úbytek nevydávejte
   podruhé. Překročení řešte odděleně. Zrušení posouzení vrací jeho čerpání.
2. Zvolte **Posoudit**. Srovnejte účel, cenu a množství. Založte protokol,
   připojte odkazy na podklady a zdůvodněte zvlášť daň z příjmů a DPH.
   U škody doložte náhradu nebo podklad pro zákonnou výjimku. U likvidace
   doložte průběh a odpovědné osoby. Po schválení stáhněte protokol.
3. Zkontrolujte [daň z příjmů](43_Dan_z_prijmu.md) a případné
   [vyrovnání odpočtu](41_Vykazy_DPH.md). Před opravou výdejky zrušte
   navázanou pozdější náhradu a posouzení s uvedením důvodu. Ověřte zámky
   a případná již podaná přiznání.
4. Pokud zásoby stále máte, ale jejich hodnota dočasně klesla, vyberte sklad,
   kartu a den. Zadejte odhad hodnoty **celé zbývající zásoby** a důkaz.
   Při ceně 10 000 Kč a odhadu 7 500 Kč bez dřívější opravy činí tvorba
   2 500 Kč. Aplikace zohlední i nerozpuštěné částky. Ověřte nedaňový účet
   559Z a protistranu 191 pro materiál, 194 pro výrobky nebo 196 pro zboží.
5. Po výdeji nebo pominutí důvodu vyberte původní tvorbu, částku a datum
   rozpuštění. U výdeje doložte příslušný doklad. Zkontrolujte zbývající
   částku. Rozpuštění je samostatný krok. Počet kusů a původní pořizovací
   cena se tvorbou ani rozpuštěním nemění.

### 37.12.2 Skladové karty

`Sklad → Skladové karty` je stránkovaný seznam karet materiálu, zboží a výrobků
(výchozí stránkování 50 karet).

Vedle hledání podle SKU, názvu nebo EAN jsou rovnou **výrobce, dodavatel, kategorie
a dostupnost**. V poli **Dodavatel** můžete hledat podle názvu nebo IČO.
Kategorie zahrnuje i své podkategorie. Rozbalené **Filtry** přidávají
typ karty, sklad, štítky, chybějící obrázek, kategorii, cenu, výrobce či EAN,
rozsah množství a filtrovatelný atribut. Sklad omezí stav a hodnotu na vybraný sklad.
Podmínky platí pro celý katalog, ne jen pro zobrazenou stránku.

Hledání od tří znaků prochází i **sériová čísla a šarže** kusů na kartě a **textové
parametry** karty (například VIN nebo výrobní číslo uložené v parametru). Stačí část
čísla. Když karta vyhoví jen takto, zobrazí se pod jejím názvem, co hledání našlo,
například „Sériové číslo: …“ nebo „VIN: …“. Stejně hledá i výběr karty na řádku
faktury a skladového dokladu. Číselné parametry a parametry s výběrem hodnot se
prohledávají jen filtrem parametru.

Filtry si můžete uložit jako výchozí přes uložené filtry, sloupce zapnete či vypnete
výběrem sloupců a hustotu řádků přepínačem hustoty (viz
[Uložené filtry a předvolby](96_Nastaveni.md#96167-ulozene-filtry-a-predvolby-podrobnosti)).

Ikona **Otevřít rychlý detail** vedle SKU zobrazí kartu v postranním panelu.
Tlačítka **Předchozí** a **Další** procházejí celý filtrovaný seznam, případně
aktuální výběr včetně odškrtnutých výjimek. Panel ukazuje pořadí a nabízí otevření
plného detailu nebo editoru. **Import zboží** v liště vede na import katalogu.

Sloupce: **SKU**, **Název**, **Typ**, **MJ** (měrná jednotka), **Stav** (aktuální
množství, červeně a tučně, pokud je pod nastaveným minimem), **Hodnota** (ocenění
stavu v Kč), **Prům. cena** (dopočtená průměrná pořizovací cena za jednotku),
volitelně i **Prodejní cena**, **Min. zásoba**, **Parametr** a **Aktivní**. Stav
a hodnota se počítají ze skutečných skladových pohybů v okamžiku zobrazení stránky,
ne z uložených souhrnných čísel karty.

Sloupec **Parametr** ukáže hodnotu jednoho parametru karty (například výkon nebo
barvu), který vyberete přímo v jeho záhlaví. Nabízí všechny nearchivované parametry,
nejen ty filtrovatelné. Výběr se pamatuje v předvolbách tabulky stejně jako zapnuté
sloupce. Karta s více hodnotami parametru je ukáže oddělené čárkou, karta bez hodnoty
má prázdné pole. Sloupec nefiltruje, k tomu slouží filtr parametru.

Pole editoru nové karty:

- **Název** (povinný, nejvýš 255 znaků) a **SKU** (nejvýš 50 znaků). Necháte-li SKU
  prázdné, dopočítá se z názvu (bez diakritiky, velkými písmeny, zkráceno na 50 znaků).
  Nezbyde-li z názvu nic použitelného, dosadí se náhodný kód tvaru `SKU-XXXXXXXX`.
  Po prvním ručním zásahu do pole SKU se automatický přepočet vypne. SKU musí být
  v rámci firmy jedinečné, jinak se uložení odmítne („Skladová karta s tímto SKU
  už existuje“). Totéž hlídá i databáze, takže ke kolizi nedojde ani při souběžném
  zakládání.
- **Služba** je karta bez zásoby, vhodná pro práci, dopravu a poplatky: vyberete ji na faktuře, má ceny, jednotky a výnosový
  účet a vidíte ji v přehledu prodejů. Faktura z ní nic nevydá, příjemka ani inventura
  ji neberou a na objednávce zůstane řádkem bez karty. Kartu se skladovými pohyby na
  službu změnit nejde.
- **Typ karty**: **Materiál** (spotřebovává se do nákladu 501), **Zboží** (do nákladu
  504) nebo **Výrobek** (uzávěrková kontace 123/583). Typ určuje, na jaké účty se
  v uzávěrce zaúčtuje konečný a počáteční stav a inventurní rozdíly. Řídí to
  posuzovací pravidla `stock.closing.material` (112/501), `stock.closing.goods`
  (132/504), `stock.opening.material` (501/112), `stock.opening.goods` (504/132),
  `stock.shortage.reclass.*` (549/501 nebo 549/504 pro inventurní manko)
  a `stock.surplus.*` (501/648 nebo 504/648 pro inventurní přebytek). Jsou
  k dispozici jako globální šablona, kterou lze firemně přenastavit stejně jako
  ostatní kontace.
- **Měrná jednotka** (výchozí „ks“), **EAN**, **sazba DPH** (výchozí do řádku
  faktury), **prodejní cena bez DPH** (výchozí do řádku faktury) a **minimální
  zásoba**. Klesne-li stav pod ni, karta se v seznamu i sestavách zvýrazní.
- **Prodejní cena s DPH** (jen u plátce DPH). Vyplňte jednu z obou cen, druhá se
  dopočte podle sazby DPH karty. Změna sazby přepočte druhou cenu z té, kterou jste
  zadali naposledy. Má-li firma v nastavení zapnuté **Nové faktury s cenami včetně
  DPH**, je cena s DPH v editoru první.
  Zadaná cena s DPH se uloží přesně a cena bez DPH se z ní dopočte na šest desetinných
  míst (149,90 Kč při sazbě 21 % je 123,884298 Kč bez DPH). Faktura, nabídka
  a pokladna s cenami včetně DPH pak převezmou přesně 149,90 Kč. Platí to pro
  standardní cenu karty v korunách se sazbou karty. Akční cena, sleva cenové hladiny
  nebo zákaznická cena, cena balení a cena v cizí měně se dál počítají z ceny bez DPH.
  Když cenu bez DPH později přepíše jiná cesta (cenotvorba e-shopu, import, převod
  dat) nebo se změní sazba bez nové ceny s DPH, karta se vrátí k ceně zadané bez DPH.
  Prodejní cenu, stejně jako zákaznické, akční a nákupní ceny a ceny cenových hladin,
  lze zadat až na šest desetinných míst (například 0,004 Kč za kus). Cena v haléřích
  se ukazuje na dvě místa, přesnější na tolik míst, kolik jich má.
  Má-li jednotka v číselníku nastavená **desetinná místa množství** (například `0`
  u kusů), ruční skladový doklad s touto kartou přesnější množství nepřijme, viz
  [§ 96.16.1](96_Nastaveni.md#96161-ciselniky-podrobnosti).
- **Poznámka** a příznak **Aktivní**. Neaktivní kartu jde jen deaktivovat, ne
  smazat, aby zůstala historie pohybů.

Po založení karty (jen v režimu úpravy) se zpřístupní i **e-shopové záložky**:
jazykové mutace popisu, kategorie a štítky, parametry, ceny v jednotlivých měnách,
dodavatelé a přílohy či obrázky. Skladová karta je totiž zároveň produktovou kartou
pro e-shop. Záložky popisuje kapitola [E-shop](38_Eshop.md).

#### 37.12.2.1 Hromadná úprava filtrovaných karet

Zaškrtávátkem u řádku vyberete jednu kartu nebo aktuální stránku. Je-li výsledků
víc, nabídka **Vybrat všech N výsledků** přepne výběr na celý aktuálně filtrovaný
katalog. Změna filtru výběr zruší, aby se hromadná akce nikdy neaplikovala na
neviditelně rozšířený jiný výsledek. Po výběru všech výsledků lze jednotlivé karty
opět odškrtnout.

**Hromadná úprava** nejprve vytvoří náhled změn po jednotlivých kartách. V náhledu
vidíte původní a zamýšlené hodnoty výrobce, kategorií, štítků, dodavatelů, aktivity,
exportu do e-shopu a minimální zásoby. Náhled se zpracuje jako úloha na pozadí, ale
až tlačítko **Použít změny na N kartách** založí úlohu, která změny zapíše. Její
průběh, případné konflikty verzí a chybové řádky jsou v dialogu i v historii úloh.
Dokončenou hromadnou úpravu lze jednou vrátit akcí **Obnovit**. Obnova sama vytváří
novou úlohu a nejde znovu obnovovat.

#### 37.12.2.2 Údaje skladové karty pro Intrastat

V úpravě uložené skladové karty je záložka **Intrastat**. Údaje z ní se použijí
pro každý vykazovaný pohyb dané položky:

- **Kód kombinované nomenklatury (KN8)** je osmimístný číselný sazebníkový kód
  zboží. Zapisuje se včetně případných nul na začátku.
- **Země původu** je dvoupísmenný kód země, například `CZ` nebo `DE`. Jde o zemi,
  ve které zboží vzniklo nebo bylo podstatně zpracováno, nikoli automaticky o zemi
  dodavatele či odběratele. Číselník obsahuje také `QU` pro neznámý původ a `QV`,
  pokud je znám pouze původ v EU.
- **Čistá hmotnost (kg)** je kladná hmotnost jedné základní měrné jednotky karty.
  Lze ji zadat s přesností na tři desetinná místa. Při exportu se vynásobí
  množstvím skladového pohybu. Pro elektrickou energii s KN8 `27160000` export
  automaticky použije povinnou konstantu `0,001`.
- **Doplňková měrná jednotka** je kód jednotky vyžadovaný u příslušného KN8,
  například `PCE`. Nevyžaduje-li KN8 doplňkovou jednotku, nechte pole prázdné. Kód
  vyberte podle aktuální kombinované nomenklatury. `ZZZ` se ukládá bez koeficientu
  a do CSV se pro něj uvede nula.
- **Množstevní koeficient** určuje počet doplňkových jednotek na jednu základní
  měrnou jednotku karty. Lze jej zadat s přesností na šest desetinných míst.
  Doplňková jednotka a koeficient se kromě kódu `ZZZ` vyplňují nebo mažou vždy
  společně.

KN8, země původu a čistá hmotnost mohou na kartě zůstat prázdné, dokud se položka
nemá vykazovat. Jakmile její pohyb vstoupí do Intrastatu, náhled chybějící povinný
údaj označí jako chybu a nedovolí stáhnout CSV.

Editor při odchodu ze stránky upozorní na neuložené změny. Prázdná připravená
čeština ani prázdné řádky aktivních prodejních měn se za změnu nepovažují. Lišta
**Uložit / Zrušit** zůstává při posouvání stránky dostupná. Záložky editoru lze
ovládat klávesami šipka vlevo a šipka vpravo, aktivní záložka se na úzké obrazovce
posune do viditelné části lišty.

#### 37.12.2.3 Detail karty a skladová kniha

Kliknutím na řádek v seznamu otevřete **detail karty**: dlaždice s počátečním
stavem, prodejní cenou, minimální zásobou a EAN. U plátce DPH má dlaždice prodejní
ceny druhý řádek s **cenou s DPH** podle sazby karty, zaokrouhlenou stejně jako řádek
faktury (DPH na haléře, pak součet). Cena pod haléř se s DPH počítá na šest desetinných
míst, aby se nevynulovala. Karta se zadanou cenou s DPH ukazuje přesně ji. Bez sazby
na kartě nebo u neplátce se cena s DPH neukazuje. Má-li firma zapnuté **Nové faktury
s cenami včetně DPH**, je velkým písmem cena s DPH a menším cena bez DPH. Stejně se
pak ukazuje i volitelný sloupec **Prodejní cena** v seznamu karet.

Pod dlaždicemi je tabulka **Stav po skladech**: pro každý sklad s nenulovým stavem
množství, průměrná nákupní (skladová) cena a hodnota zásoby, při více skladech
i řádek **Celkem** s průměrnou cenou za všechny sklady. Jsou to stejná čísla jako ve
sloupcích seznamu karet, jen rozepsaná po skladech (výpočet viz
[§ 37.12.3](#37123-ocenovani-zasob)). Následuje panel **Parametry** s hodnotami
parametrů karty (jen s právem k e-shopu, kde se parametry spravují) a panel
**Poznámka**, pokud je na kartě vyplněná.

Na detail karty se dostanete i z dokladů. V detailu vydané i přijaté faktury (včetně zálohy,
dobropisu a zjednodušeného dokladu), prodejní objednávky, objednávky dodavateli a cenové
nabídky klikněte u řádku na název zboží. V rozepsaném dokladu se karta otevírá v nové záložce,
takže o neuložené řádky nepřijdete: na faktuře a nabídce klikněte na kód ve štítku
karty, na objednávce, příjemce a výdejce na **Otevřít kartu**. Po návratu do rozepsané
vydané faktury se načtou změny karty a cena, kterou jste ručně nepřepsali. Ceny
dokladu, který už byl uložený, se samy nemění, pro novou cenu vyberte kartu znovu.
Odkaz vidí jen uživatel s právem číst sklad.

Úplně dole je záložka **Pohyby**, tedy
kompletní **skladová kniha** karty (datum, doklad s prokliknutím, sklad, množství
se znaménkem, jednotková cena, hodnota a **běžná bilance** po každém řádku).
Začíná nejnovějším pohybem. Tlačítkem **Nejnovější nahoře** pořadí změníte.
Aplikace si vaši volbu pamatuje a přidává po 50 pohybech. Bilance u každého řádku
vždy ukazuje stav po daném pohybu bez ohledu na pořadí zobrazení. Stornované doklady se v knize zobrazí ztlumeně, ale zůstávají viditelné.

Sloupec **Faktura / partner** ukazuje, co pohyb vyvolalo: u výdeje k faktuře
a vratky k dobropisu číslo dokladu s proklikem a odběratele, u příjmu z přijaté
faktury číslo faktury dodavatele a dodavatele, u ručního dokladu volně zapsaného
partnera. Sloupec **Prodejní cena** má cenu bez DPH z řádku faktury, u ostatních
pohybů je prázdný. Jméno odběratele je z dokladu, tedy takové, jaké bylo při
vystavení. Uživatel bez práva číst vydané, resp. přijaté faktury vidí jen skladový
doklad, bez faktury, partnera a ceny. Oba sloupce jsou i v exportu skladové karty.

U karty bez skladové evidence (například služby) s prázdnou historií najdete v části
**Pohyby** odkaz na **Prodeje karty**, pokud máte právo číst vydané faktury.
V sestavě můžete změnit období, které ve výchozím nastavení začíná 1. ledna aktuálního roku.
Pokud jste skladovou evidenci u karty vypnuli dodatečně, dřívější pohyby zůstanou viditelné.

Akce v hlavičce detailu: **Nová výdejka**, **Nová příjemka** a **Nová převodka**
(každá otevře nový skladový doklad daného typu s touto kartou na prvním řádku),
**Upravit**, **Prodeje karty** (otevře sestavu prodejů filtrovanou na tuto kartu,
viz [§ 37.12.8](#37128-skladove-sestavy)), **export do PDF** a **export do XLSX**
(kompletní skladová kniha karty, natažená dávkově po 500 řádcích bez ohledu na
počet pohybů) a **Deaktivovat** (jen je-li karta aktivní).

> [!WARNING]
> Skladovou kartu, která má jakýkoli skladový pohyb, nejde smazat. Pokus o smazání
> skončí hláškou „Skladovou kartu nelze smazat - má skladové pohyby. Deaktivujte ji
> místo mazání.“ a nabídne deaktivaci. Smazat lze jen čerstvě založenou kartu bez
> pohybů.

#### 37.12.2.4 Životní cyklus, duplikace a šablony

Karta může být **Rozpracovaná**, **Připravená** nebo **Vyřazená**. Nová karta
z duplikace nebo šablony vzniká vždy jako neaktivní a nepublikovaný koncept.
Akce **Připravit** ji aktivuje. Akce **Vyřadit** ji deaktivuje a vypne export do
e-shopu. Běžná editace ani import ji potom nemohou znovu publikovat. Historie
skladových pohybů zůstává čitelná a beze změny.

Akce **Duplikovat** otevře dialog, ve kterém zadáte nové SKU a název a výslovně
vyberete přenášené sekce: základní nebo e-shopové údaje, překlady, kategorie,
štítky, parametry, poplatky, ceny a dodavatele. SKU, EAN, skladové pohyby
a zásoby, média, přílohy ani externí identity se nikdy nekopírují. Cenová sekce
přenese nastavení cen, ale cenu znovu vypočítá pro novou kartu. Pokud pro výpočet
chybí náklad nebo odpovídající cenové pravidlo, karta se nevytvoří a aplikace
zobrazí chybu k doplnění cenových podkladů.

V sekci **Šablony skladových karet** na detailu lze stejným výběrem sekcí uložit
pojmenovaný snapshot. Pozdější změna zdrojové karty uloženou šablonu nezmění.
Tlačítko **Použít** vyžádá nové SKU a název a založí samostatný koncept, který lze
před přípravou běžně upravit. Šablony jsou oddělené pro každou firmu a lze je ze
stejné sekce smazat.

#### 37.12.2.5 Vazba na e-shopovou kartu

Skladová a e-shopová karta je v datech **jeden a týž záznam**, ale zobrazení
v e-shopu se neřídí typem karty (Materiál, Zboží, Výrobek). O exportu na e-shop
rozhoduje samostatný příznak **Exportovat do e-shopu** (v editoru na e-shopové
záložce), nezávislý na typu. I materiál nebo výrobek tedy jde nastavit jako
zobrazovaný v e-shopu a naopak běžnou kartu typu Zboží lze mít vedenou jen skladově.
Druhý příznak, **Skladem**, určuje, jestli e-shop pro danou kartu hlídá dostupnost
skladem. Podrobnosti k oběma příznakům a dalším e-shopovým polím (kategorie,
parametry, ceny, dodavatelé) najdete v kapitole [E-shop](38_Eshop.md).

#### 37.12.2.6 Virtuální sety

Karta bez zapnuté volby **Skladem** může být virtuálním setem. Z detailu takové
karty nebo z její úpravy otevřete **Konfigurovat set**. Samotná karta nenese zásobu:
rezervace, výdej a cena pracují se skutečnými komponentami setu.

Konfigurátor obsahuje pevné komponenty a skupiny voleb. Pevná komponenta se přidá
vždy. U skupiny zadáte minimum a maximum vybraných alternativ, například právě jednu
barvu nebo volitelný doplněk. Každá alternativa může mít vlastní množství a příplatek
v každé aktivní prodejní měně. Set může obsahovat jiný set, ale systém odmítne cyklus.

Pro každou aktivní prodejní měnu vyberte režim ceny: součet komponent, součet se
slevou nebo pevnou cenu. Nezávazná kalkulace v pravém panelu vyžaduje měnu, množství
a všechny povinné volby. Vypočte aktuální cenu a rozpad na komponenty. Údaj „od“
ani napsaná pevná cena sama o sobě nenahrazuje tuto kalkulaci: cenu objednávky vždy
určuje její zachycená kalkulace.

Sady lze číst, zakládat a upravovat i přes veřejné API, včetně hromadného
zakládání z PIM nebo e-shopu ([Sady přes API](103_API.md#103919-sady-virtualni-sety)).

#### 37.12.2.7 Kompletace výrobku

Stránka **Kompletace výrobků** převádí komponenty virtuálního setu na vlastní
skladovaný výrobek. Vyberete cílový aktivní výrobek vedený skladem, virtuální set
jako recept, sklad, datum a množství. Před potvrzením stránka ukáže aktuální
dostupnost všech komponent v daném skladu. Jednotkovou cenu výrobku nezadáváte:
hodnota vznikne ze skutečně vydaných komponent.

Kompletace v jediném kroku založí a zaúčtuje výdejku komponent i příjemku výrobku.
Historie vždy odkazuje na oba doklady. Je-li potřeba operaci vrátit, použijte
**Stornovat kompletaci**: stornují se společně oba doklady. Samostatné storno jedné
strany není povolené, aby se nezdvojila nebo neztratila hodnota zásob.

#### 37.12.2.8 Balení

Zboží, které prodáváte nebo nakupujete po kartonech, paletách či balících, dostane
na kartě **balení**, tedy nadřazené jednotky k základní jednotce karty. V editoru
karty na záložce **Obecné** u základní jednotky přidáte řádek balení: kód
z číselníku balení ([Balení](38_Eshop.md#381117-baleni)), poměr „1 KT = 8 ks"
a volitelně **EAN balení**. Jedno z balení můžete zvolit jako **výchozí prodejní
jednotku**, editor faktury ji po výběru karty předvyplní. Karta bez balení se chová
přesně jako dosud.

- Poměr se zadává číslem s nejvýše třemi desetinnými místy a ukládá se jako přesný
  zlomek.
- EAN balení je v rámci firmy jedinečný, nesmí ho nést jiná karta ani jiné balení.
  Našeptávač karet v editoru faktury najde kartu i podle EAN balení a rovnou vybere
  příslušné balení.
- Balení, které už nese jakýkoli řádek vydané nebo přijaté faktury (i koncept),
  nejde odebrat ani mu změnit poměr. Uložení skončí hláškou, že je balení použité.
- Převodní jednotky šarží ([§ 37.12.6](#37126-sklady-vice-skladu)) jsou samostatná
  sada: na faktury se nepromítají a jejich kód nejde použít jako balení.

Detail karty ukazuje balení jen jako přehled s odkazem do editoru.

### 37.12.3 Oceňování zásob

Sklad ve výchozím nastavení oceňuje zásoby **váženým aritmetickým klouzavým průměrem** (§ 49 odst. 3
vyhlášky 500/2002 Sb., ČÚS 015 bod 3.6). Při každém příjmu se dopočítá nová průměrná
cena z dosavadní hodnoty skladu a hodnoty přijaté dávky. Při váženém průměru se
výdej oceňuje aktuální průměrnou cenou v okamžiku zaúčtování dokladu, ne cenou
z minulého příjmu. Při účetním FIFO se výdej oceňuje cenami nejstarších vrstev
([§ 37.12.3.3](#371233-ucetni-oceneni-metodou-fifo)).
Pro sledování hrubé marže lze samostatně zapnout [analýzu FIFO](#371232-analyza-marze-metodou-fifo).
V podvojném účetnictví je možné zvolit také [účetní ocenění FIFO](#371233-ucetni-oceneni-metodou-fifo).
Průměrná cena se vede zvlášť pro každý sklad. Aktuální průměrnou cenu karty na
jednotlivých skladech ukazuje tabulka **Stav po skladech** v detailu karty
([§ 37.12.2.3](#371223-detail-karty-a-skladova-kniha)).

Uvnitř se nepočítá s desetinnými čísly, ale s celočíselnou aritmetikou: množství se
drží v **tisícinách kusu** a hodnota v **haléřích**. Haléřová hodnota skladu je vždy
zdrojem pravdy, průměrná jednotková cena (na 6 desetinných míst) je z ní jen
dopočítaná pro zobrazení. Zaokrouhluje se matematicky (na obě strany, ne jen dolů)
vždy jen na hranici haléře při každém jednotlivém pohybu, takže se zaokrouhlovací
chyba v čase nekumuluje. Speciální případ je výdej **celého** zbylého množství karty:
oceňuje se přesně zbývající hodnotou skladu, takže po něm nezůstane žádný haléřový
zbytek a stav klesne přesně na 0 Kč a 0 ks.

Systém **tvrdě zakazuje záporný stav zásob**. Pokus o výdej, převod nebo storno,
který by u jakékoli karty způsobil zápor, skončí chybou „Nedostatek zásob pro výdej“
a doklad se nezaúčtuje. Kontrola proběhne souhrnně za všechny řádky dokladu najednou
(ne na první nedostatkové položce) a vrátí seznam všech karet, kterým množství nesedí,
s požadovaným i dostupným množstvím. Proběhne dřív, než se dokladu přidělí číslo
řady, takže se při chybě žádné číslo „nespálí". Žádnou výjimku ani volbu „povolit
záporný stav" modul nemá. Pokud sklad neodpovídá skutečnosti, srovnejte ho nejdřív
inventurou ([§ 37.12.7](#37127-inventury)) nebo opravnou příjemkou.

> [!TIP]
> Kvůli celočíselné aritmetice v haléřích má oceňování technickou horní mez: jeden
> výdej unese hodnotu skladu zhruba do 10 milionů Kč a zhruba 5 milionů kusů
> současně, hodnota jedné karty smí dosáhnout zhruba 4,6 miliardy Kč. Pro běžný
> provoz malé a střední firmy jsou to meze bez praktického významu.

#### 37.12.3.1 Příklad výpočtu klouzavého průměru

Příklad platí pro výchozí metodu, vážený klouzavý průměr. Karta nemá zatím žádný
pohyb (stav 0 ks, 0 Kč). Následují dva příjmy a jeden výdej:

| Datum | Doklad | Pohyb | Množství | Jedn. cena | Hodnota pohybu | Stav (ks) | Hodnota skladu | Prům. cena |
|---|---|---|--:|--:|--:|--:|--:|--:|
| 1.3. | PRI-2026-0001 | Příjem | +100 | 50,00 Kč | +5 000,00 Kč | 100 | 5 000,00 Kč | 50,0000 Kč |
| 5.3. | PRI-2026-0002 | Příjem (vč. dopravy 200 Kč) | +50 | 60,00 Kč | +3 200,00 Kč | 150 | 8 200,00 Kč | 54,6667 Kč |
| 12.3. | VYD-2026-0001 | Výdej | −80 | 54,6667 Kč (dopočteno) | −4 373,33 Kč | 70 | 3 826,67 Kč | 54,6667 Kč |

- U prvního příjmu je průměrná cena rovnou zadaná jednotková cena (50,00 Kč), protože
  na skladě předtím nic nebylo.
- U druhého příjmu je na řádku zadaná jednotková cena 60,00 Kč (50 ks × 60,00 Kč =
  3 000,00 Kč). K tomu se rozpustí vedlejší pořizovací náklad 200,00 Kč (doprava,
  viz [§ 37.12.4.4](#371244-vedlejsi-porizovaci-naklady)), takže do skladu vstoupí
  celkem 3 200,00 Kč. Nová průměrná cena se počítá z **celkové** hodnoty skladu po
  příjmu (5 000 + 3 200 = 8 200 Kč) děleno celkovým množstvím (100 + 50 = 150 ks)
  = 54,6667 Kč/ks, ne jen z ceny posledního příjmu.
- Výdej 80 ks se ocení aktuální průměrnou cenou 54,6667 Kč/ks, tj. hodnotou
  80 × 54,6667 = 4 373,33 Kč (zaokrouhleno na haléře). Po odečtení zbývá na skladě
  70 ks za 3 826,67 Kč, pořád v průměrné ceně 54,6667 Kč/ks. Výdej nemění jednotkovou
  cenu zbytku, jen úměrně sníží celkovou hodnotu.
- Kdyby se místo 80 ks vydalo **všech** zbývajících 70 ks (po předchozím výdeji),
  poslední výdej by se ocenil přesně zbývající hodnotou skladu bez zaokrouhlovacího
  zbytku a stav by klesl přesně na 0 ks a 0,00 Kč.

#### 37.12.3.2 Analýza marže metodou FIFO

FIFO přiřazuje k výdejům náklady nejstarších dosud dostupných příjmů na daném
skladu. Hodí se pro srovnání hrubé marže, když se dodávky stejného zboží pořizují
za různé ceny. Výsledek analýzy je v přehledu prodejů
([§ 37.12.8.1](#371281-prodeje-skladovych-karet)). Účetní ocenění má vlastní
[nastavení](#371233-ucetni-oceneni-metodou-fifo).

1. V nabídce **Firma → Nastavení** otevřete záložku **Daně a účetnictví** a blok **Vést skladovou evidenci**.
   Pokud evidenci zapínáte poprvé, nejprve ji uložte, jinak se místo nastavení zobrazí
   výzva „Nejdřív uložte zapnutí skladové evidence.“
2. V části **FIFO pro analýzu marže** do pole **Počítat od** zadejte dnešní nebo
   budoucí datum, od kterého chcete náklad touto metodou sledovat.
3. U **Počátečních zásob** vyberte způsob převzetí.
   - **Stav v průměrné ceně** vytvoří na každé kartě a skladu jednu
     vrstvu v účetní hodnotě dosavadních zásob.
   - **Vrstvy z historie** rozliší dosavadní příjmy, kde se vrstvy
     dají spolehlivě doložit. Pro kartu a sklad se místo toho použije jedna vrstva
     v účetní hodnotě, když historie před zahájením obsahuje převodku, storno nebo
     stornovaný doklad, vratku (příjem z faktury nebo dobropisu), příjem z inventury
     nebo z kompletace, příjem jiného původu než ruční, z přijaté faktury nebo
     z objednávky, doklad z převzaté historie ([§ 37.4.4](#3744-prevzeti-historie-skladu-z-jineho-programu)),
     výdej většího množství, než jaké vrstvy pokryjí, nebo víc než 5 000 pohybů karty
     na daném skladu. Totéž platí, když zbytek vrstev nesouhlasí s aktuálním stavem.
4. Klikněte na **Zapnout analýzu FIFO** a v potvrzovacím dialogu potvrdíte datum i způsob
   převzetí. Nastavení se uloží hned tímto potvrzením, tlačítko **Uložit** na stránce
   k tomu není potřeba. Platí pro právě otevřenou firmu. Potřebujete právo měnit nastavení
   firmy i zapisovat do skladu.

**Jak poznáte, že je hotovo:** u bloku se místo formuláře zobrazí **Aktivní od {datum}**
a zvolený způsob převzetí počátečních zásob. U budoucího data stojí
**Naplánováno od {datum}**.

Pravidla analýzy:

- Analýzu nelze vypnout a datum ani způsob převzetí po potvrzení změnit. Druhý pokus
  skončí hláškou „Firma už má datum spuštění nastavené. Obnovte stránku.“
- Pokud už k vybranému datu nebo později existují zaúčtované skladové pohyby
  (převodky v rámci jednoho skladu se nepočítají), zvolte den po posledním takovém
  pohybu.
- Jednotlivé nové příjmy se sledují od zvoleného data.
- Doklad s datem před posledním sledovaným pohybem karty (i před zahájením analýzy,
  když už karta vrstvy má) aplikace přijme, stejně jako fakturu se zpětným DUZP, storno
  starší faktury nebo dobropis. V analýze ho zařadí podle pořadí zaúčtování: zpětný
  příjem tvoří vrstvu se svým datem, zpětný výdej čerpá nejstarší vrstvy dostupné
  v okamžiku zaúčtování. Marže dříve zaúčtovaných prodejů se nepřepočítají. Účetní
  ocenění se tím nemění, vrstvy dál souhlasí se stavem skladu.
- Storno příjemky, ze které už bylo něco vydáno, aplikace odmítne: „Část zásoby z dokladu
  už byla vydána v režimu FIFO. Nejdřív opravte navazující pohyby.“ Stejně nejde
  stornovat výdej, k němuž už existuje vratka.
- Analýza ani účetní FIFO nejdou zapnout během probíhajícího převzetí historie skladu
  ([§ 37.4.4](#3744-prevzeti-historie-skladu-z-jineho-programu)).

#### 37.12.3.3 Účetní ocenění metodou FIFO

V podvojném účetnictví lze pro způsob B i A zvolit FIFO
jako účetní metodu ocenění. Při výdeji se postupně spotřebují nejstarší
dostupné vrstvy na daném skladu. Hodnota zbylých vrstev určuje účetní stav zásob
k rozhodnému dni. Metoda se promítá i do inventurních rozdílů a uzávěrky.

Blok **FIFO pro ocenění zásob** se v nastavení objeví až po **uložení** podvojného
účetnictví u firmy se zapnutým skladem. Je-li sklad jen zaškrtnutý a neuložený, nabídne
blok místo formuláře výzvu „Nejdřív uložte zapnutí skladové evidence.“

1. V nabídce **Firma → Nastavení** otevřete záložku **Daně a účetnictví** a u skladu
   najděte **FIFO pro ocenění zásob**.
2. Do pole **Začátek účetního období** zadejte první den existujícího otevřeného
   účetního období (aplikace předvyplní začátek účetního roku) a klikněte na **Ověřit přechod**.
   Náhled zobrazí **Účetní hodnotu počátečních zásob**, počet **Karet s počátečním
   stavem** a případné překážky. Pokud přepočet projde, uvidíte také **Dopad na aktuální
   ocenění zásob**: hodnotu před přechodem a po něm, rozdíl a počet řádků se změnou
   ocenění. Ověření samo údaje nemění.
3. Pokud ověření uspěje, zvolte **Zapnout účetní FIFO** a potvrďte datum v dialogu.
   Metoda se uloží hned tímto potvrzením, tlačítko **Uložit** není potřeba. Nastaví se
   pro právě otevřenou firmu. Potřebujete právo zápisu do skladu, účetnictví
   i nastavení firmy.

**Jak poznáte, že je hotovo:** u bloku se zobrazí **Účetní FIFO od {datum}**. U data
v budoucnosti stojí **Naplánováno od {datum}**. V sestavách je pak štítek
metody ([§ 37.12.8](#37128-skladove-sestavy)).

Počáteční stav se pro každou kartu a sklad převezme v dosavadní účetní hodnotě
jako jedna vrstva. Další příjmy tvoří samostatné vrstvy. Již existující pohyby
od zvoleného data se přepočítají. Uzavřená období mají hodnoty podle původní
metody. Zpětná oprava v otevřeném období přepočítá dotčené pohyby a jejich
navazující ocenění.

Účetní FIFO poskytuje náklady pro vyhodnocení prodejů od data přechodu.
Analýza marže spuštěná dřív zůstane pro období před přechodem. U firmy, která už
účetní FIFO má, analýzu marže zapnout nejde.

Vratka k dobropisu vrací na sklad nejstarší části původního výdeje (první vrstvy,
ze kterých se k faktuře vydávalo), ne jeho průměrnou cenu. Stejně postupuje analýza
marže. Náklad prodeje po dobropisu tak odpovídá novějším vrstvám, které zákazníkovi
zůstaly. Vratka bez dohledatelného výdeje se ocení odhadem a v rozpisu FIFO je
označená jako **Odhadovaný náklad**.

U karty s velmi dlouhou historií (desítky tisíc pohybů od data přechodu) trvá
zaúčtování zpětného dokladu déle, protože aplikace přepočítá celou frontu vrstev
karty od přechodu.
Firma s nastaveným účetním FIFO vede skladovou evidenci i podvojné účetnictví.

**Co přechod blokuje.** Ověření vypíše všechny překážky najednou:

<!-- cols: 38 62 -->
| Hláška | Co s tím |
|---|---|
| Zadejte první den existujícího otevřeného účetního období. | Datum musí být prvním dnem otevřeného období, které není schválené. Upravte datum, případně založte období |
| Přechod by zasáhl uzavřené nebo právě uzavírané účetní období. | Od zvoleného data nesmí být žádné uzavřené ani schválené období |
| Přechod blokuje zámek skladové historie nebo probíhající převzetí historie. | Počkejte na dokončení importu historie, nebo zvolte datum po konci převzaté historie ([§ 37.4.4](#3744-prevzeti-historie-skladu-z-jineho-programu)) |
| Počáteční stav skladu má nesoulad v množství nebo hodnotě. Ověřte skladovou evidenci. | Opravte záporný stav nebo hodnotu bez množství, třeba inventurou |
| Skladové pohyby od navrženého data nelze spolehlivě přepočítat. Ověřte navazující pohyby. | Zkontrolujte navazující skladové pohyby od tohoto data |
| Firma potřebuje zapnutou skladovou evidenci a podvojné účetnictví. | Zapněte a uložte sklad a podvojné účetnictví |
| Firma už má účetní FIFO nastavené. Obnovte stránku. | Nic, metoda už je zapnutá |

Pravidla účetního FIFO:

- Účetní FIFO nelze vypnout ani změnit jeho datum. Po zapnutí se zamkne vypnutí
  skladu, vypnutí účetnictví i přepnutí do daňové evidence. Nastavení zobrazí hlášku
  „Firma s účetním FIFO musí mít zapnutý sklad a podvojné účetnictví.“
- Doklad s datem před přechodem aplikace přijme (a ocení původní metodou), jen když od
  data přechodu ještě nejsou žádné pohyby. Jinak ho odmítne hláškou „Doklad před začátkem
  účetního FIFO by změnil již převzatý počáteční stav.“
- Doklad s datem od přechodu musí patřit do otevřeného neschváleného období.
  U uzavřeného období aplikace hlásí „Datum spadá do uzavřeného účetního období.“
- Dodatečně změnit vedlejší pořizovací náklady zaúčtované příjemky lze za podmínek
  v [§ 37.12.4.4](#371244-vedlejsi-porizovaci-naklady).

### 37.12.4 Skladové doklady

`Sklad → Příjemky a výdejky` je seznam všech skladových dokladů se záložkami
**Vše**, **Příjemky**, **Výdejky** a **Převodky** (stránkovaný, nejvýše 500 řádků
na stránku). Filtry: sklad, stav, původ a fulltext. Volba původu **Automaticky (mimo ruční)**
ukáže vše, co vzniklo z faktur, dobropisů, objednávek a inventur, **Ručně** naopak jen doklady
založené v editoru. Po návratu z detailu se podle adresy obnoví filtry a stránka seznamu.
Totéž platí pro `Objednávky dodavatelům`. U `Skladových karet` se obnoví filtry a seznam
se načte od začátku. Sloupce zahrnují číslo dokladu, datum,
typ, sklad (u převodky „odkud → kam"), partnera, popis, **původ** a **stav**.

Doklad má tři podoby:

- **Příjemka** navýší stav na skladu (nákup, počáteční naskladnění, přebytek
  z inventury).
- **Výdejka** sníží stav na skladu (prodej, spotřeba, manko z inventury).
- **Převodka** přesune zásobu mezi dvěma sklady jedné firmy (zdrojový a cílový
  sklad musí být různé).

#### 37.12.4.1 Životní cyklus dokladu

Doklad prochází stavy **Rozpracován → Zaúčtováno → Stornováno** a přechody jsou
striktně jednosměrné. Ze stavu Zaúčtováno ani Stornováno se doklad nikdy nevrátí
zpátky do rozpracovaného.

- Nově založený doklad je **Rozpracován**. Dá se libovolně upravovat i smazat, ještě
  nehýbe skladem ani nemá přidělené číslo. Pokus upravit nebo smazat doklad, který
  už není rozpracovaný, skončí hláškou „Upravovat lze jen rozpracovaný (draft) doklad.“
  resp. „Smazat lze jen rozpracovaný (draft) doklad.“
- **Zaúčtování** doklad zamkne, přidělí mu **číslo řady** a teprve teď se promítne
  do stavu zásob a skladové knihy karty (viz [§ 37.12.4.2](#371242-cislovani-dokladu)).
  Opakované kliknutí na **Zaúčtovat** u už zaúčtovaného dokladu není chyba, systém
  ho vrátí beze změny (bezpečné proti dvojkliku). Zaúčtovat stornovaný doklad nejde
  („Stornovaný doklad nelze zaúčtovat."). Po zaúčtování už doklad ani jeho řádky
  nejde editovat.
- **Storno** je možné jen u zaúčtovaného dokladu. Storno draftu nebo už jednou
  stornovaného dokladu systém odmítne hláškou „Stornovat lze jen zaúčtovaný doklad.“
  resp. „Doklad už byl stornován.“ Storno založí **protidoklad**, který pohyb otočí
  zpět **beze změny hodnot**: množství, jednotková cena i hodnota řádků se zkopírují
  přesně tak, jak byly na originálu. Otáčí se jen typ dokladu (příjemka ↔ výdejka,
  u převodky se prohodí zdrojový a cílový sklad) a datum protidokladu zůstává shodné
  s originálem. Popisu protidokladu se automaticky předsadí „Storno {číslo originálu}“.
  Volitelný **důvod storna** se připojí za pomlčku. Technicky ho vyplnit nemusíte,
  pro obsah účetního případu ale doporučujeme. Doklad samotný zůstává ve stavu
  Stornováno, historie se nemaže. Storno odmítne i situaci, kdy by protidoklad sám
  způsobil zápor na skladě (typicky storno starší příjemky poté, co mezitím proběhl
  další výdej), a to chybou „Nedostatek zásob“. Odmítne ho také, pokud na cílovém
  skladu právě probíhá inventura: „Na skladu probíhá inventura - dokončete ji před
  zaúčtováním pohybu."

Doklad má i **Původ**, tedy informaci, odkud vznikl: **Ručně**, **Vydaná faktura**,
**Dobropis**, **Přijatá faktura** nebo **Inventura**. Doklady s jiným původem než
„Ručně“ typicky vznikají automaticky (viz [§ 37.12.5](#37125-vazba-na-faktury)
a [§ 37.12.7](#37127-inventury)) a v editoru se u nich zobrazí odkaz na zdrojový doklad.

#### 37.12.4.2 Číslování dokladů

Číslo dokladu má formát **`PRI-RRRR-NNNN`** (příjemka), **`VYD-RRRR-NNNN`** (výdejka)
nebo **`PRE-RRRR-NNNN`** (převodka): prefix, rok dokladu a čtyřmístné pořadové číslo.
Číslování běží **odděleně pro každou firmu, každý typ dokladu a každý rok** (rok se
bere z data dokladu, ne z data zaúčtování), takže si každá řada nezávisle začíná
od 0001. Číslo se přidělí teprve při zaúčtování, v téže databázové transakci jako
zápis pohybu. Přidělení je chráněné zamykacím dotazem, aby ani souběžné zaúčtování
dvou dokladů ve stejné vteřině nemohlo vygenerovat duplicitní číslo. Rozdílové
doklady z uzavřené inventury ([§ 37.12.7](#37127-inventury)) čerpají čísla ze
**stejné** běžné řady jako ruční doklady, nemají žádný zvláštní prefix.

#### 37.12.4.3 Editor dokladu

Nový doklad založíte tlačítkem **Nová příjemka** nebo **Nová výdejka** v seznamu.
U nového dokladu bez vazby si typ (Příjemka, Výdejka, Převodka) přepnete přímo
v editoru. Hlavička: **sklad** (u převodky zvlášť „odkud“ a „kam“), **datum dokladu**,
**popis** (povinný, jde o obsah účetního případu podle § 11 odst. 1 písm. c) zákona
o účetnictví) a nepovinný **partner** (volný text, dodavatel nebo odběratel).

**Řádky dokladu**: skladová karta (našeptávač podle SKU a názvu), **množství**,
u příjemky i **jednotková cena** (u výdejky a převodky se cena nezadává, dopočítá
se z klouzavého průměru při zaúčtování, u účetního FIFO z nejstarších vrstev) a poznámka. U výdejky a převodky se u každého
řádku zobrazuje náhled **dostupného množství** na zvoleném skladu. Je jen
informativní, závaznou kontrolu dělá až zaúčtování. Nesedí-li množství, zobrazí se
u řádku hláška ve tvaru „{SKU} - {název}: požadováno {X}, skladem {Y}“.
Množství je v jednotce karty. Má-li ta jednotka nastavená desetinná místa množství,
editor přesnější zadání zvýrazní a doklad neuloží (nic se nezaokrouhluje), viz
[§ 37.12.2](#37122-skladove-karty).

U karty bez sledování lze na příjemce a výdejce zadat **Lokaci** a na převodce
**Zdrojovou lokaci** a **Cílovou lokaci**. Příjem bez vybrané lokace se eviduje
bez umístění. Při výdeji nebo převodu do jiného skladu s automatickým výběrem se
nejdřív čerpá zásoba bez umístění a potom zásoba z pojmenovaných lokací v pořadí
jejich založení. U ručně zvolené zdrojové lokace musí být dané množství právě tam.
Storno vrátí množství do stejných umístění, která použil původní doklad.

Akce v hlavičce editoru: **Zaúčtovat** (uloží a rovnou zaúčtuje), **Uložit koncept**,
tisk do PDF a u zaúčtovaného dokladu **Stornovat** (přes dialog s polem **Důvod storna**).
Na mobilu a na čtečce jsou **Uložit** a **Zaúčtovat** navíc v liště u spodního okraje
spolu s počtem řádků. Množství řádku tam upravíte i tlačítky **−** a **+**.

**Čtečka čárových kódů.** Nad hlavičkou rozpracovaného dokladu je pole **EAN nebo
kód karty**. Čtečka v klávesnicovém režimu (například Zebra TC22 nebo TC7x
s DataWedge, který za kód pošle Enter) do něj načte kód a karta se přidá do dokladu:

- hledá se jen **přesná shoda** kódu karty (SKU), EAN karty nebo EAN balení
  (u balení se přidá jeho obsah v jednotce karty, například 12 ks za karton),
- opakovaný sken téže karty zvýší množství na jejím řádku. Karta se sledováním
  šarží nebo sériových čísel dostane pokaždé nový řádek,
- před kód můžete napsat násobek, například `5*8590000000048` přidá pět kusů,
- má-li kód víc karet, editor nabídne výběr. Neznámý kód ohlásí pod polem,
- výsledek ohlásí i zvukem a vibrací a kurzor zůstává v poli, takže lze skenovat
  dál bez dotyku displeje. Na mobilu zůstává pole nahoře i při rolování řádků,
- tlačítko s klávesnicí vedle pole skryje dotykovou klávesnici, aby při skenování
  nezakrývala displej. Volba se pamatuje v zařízení.
- **štítek lokace** (kód lokace skladu dokladu) nastaví lokaci pro další skeny, pod
  polem ji ukazuje odznak s křížkem na zrušení. U převodky do jiného skladu načtená
  lokace cílového skladu nastaví cílovou lokaci. U převodu v rámci skladu je první
  načtená lokace zdrojová a další cílová. Stejná karta se sčítá jen na řádku se
  stejnými lokacemi,
- **sériové číslo nebo šarže**, které už sklad eviduje, rovnou najdou kartu a přidají
  přiřazení do jejího řádku (sériové číslo jako jeden kus, na dokladu jen jednou;
  stejná šarže množství sčítá),
- na **příjemce** po kódu karty se sledováním načtete nová sériová čísla kusů nebo
  kód šarže. Neznámý kód se pak zapíše k tomuto řádku. Na výdejce a převodce lze
  načíst jen evidovaná sériová čísla a šarže.

#### 37.12.4.4 Vedlejší pořizovací náklady

U příjemky ve stavu rozpracováno můžete přidat položky **vedlejších pořizovacích nákladů**
(doprava, clo, provize apod. podle § 49 odst. 1 vyhlášky 500/2002 Sb.): popis, částka
a způsob rozpuštění, buď **podle hodnoty** (výchozí), nebo **podle množství**
přijímaných řádků.

U konceptu z faktury nebo objednávky se načtou i uložené vedlejší náklady.
Při uložení a zaúčtování musí mít každá položka částku aspoň 0,01 Kč a popis
nejvýše 255 znaků. Položku odstraníte tlačítkem s košem v jejím řádku.

U zaúčtované příjemky s účetním FIFO nebo se způsobem A můžete rozpis dodatečně
změnit v sekci **Vedlejší pořizovací náklady** přes **Upravit náklady**.
Potřebujete právo zápisu ke skladovým dokladům i do účetnictví. **Uložit náklady**
přepočítá ocenění navazujících pohybů. U způsobu B zůstanou původní ruční náklady
zadané přímo do řádků příjemky zachované.

Tlačítko se nabídne jen u příjemky, která splňuje všechny podmínky:

- je zaúčtovaná a vznikla ručně, z přijaté faktury nebo z objednávky,
- spadá do platnosti účetního FIFO nebo způsobu A a leží v otevřeném neschváleném účetním období
  (stejně tak dotčené navazující pohyby),
- nejde o storno ani stornovanou příjemku, vratku, kompletaci ani doklad z převzaté
  historie skladu a datum není v zamčeném období převzaté historie.

Když podmínky nejsou splněné, tlačítko se nezobrazí, a při pokusu o uložení aplikace
hlásí „Náklady této příjemky nelze upravit. Ověřte typ dokladu, období a dosavadní rozpis.“

Algoritmus rozpouštění je čistě celočíselný (v haléřích), aby součet rozpuštěných
částí vždy přesně souhlasil se zadanou částkou nákladu:

- Podíl každého řádku se počítá jako částka × (podíl řádku na základně). Základnou
  je buď součet hodnot řádků (u „podle hodnoty“), nebo součet množství (u „podle
  množství“). Výsledek se **zaokrouhlí vždy dolů** na celé haléře.
- Rozdíl mezi zadanou částkou a součtem takto zaokrouhlených podílů (vždy nezáporný,
  typicky pár haléřů) se celý přičte k **jednomu jedinému** řádku, tomu s nejvyšší
  hodnotou. Při shodě hodnot víc řádků vyhrává řádek s nižším pořadím.
- Ve výjimečném případě, kdy je základna nulová (například všechny řádky mají nulovou
  hodnotu i množství), se náklad rozdělí rovnoměrně a případný zbytek po haléřích jde
  postupně na první řádky (ne na řádek s nejvyšší hodnotou).
Rozpuštěná částka se u řádku uloží zvlášť jako informativní **vedlejší náklad**, ale
zvyšuje i celkovou hodnotu, ze které se počítá klouzavý průměr (u účetního FIFO
zvyšuje cenu vrstev příjemky). Viz příklad
v [§ 37.12.3.1](#371231-priklad-vypoctu-klouzaveho-prumeru), kde druhý příjem obsahuje
dopravu 200 Kč.

### 37.12.5 Vazba na faktury

#### 37.12.5.1 Automatický výdej při vystavení faktury

Na řádku [vydané faktury](15_Faktura_editor.md) můžete vybrat **skladovou kartu**
a **sklad**, ze kterého se má zboží vydat. Zobrazí se náhled dostupného množství
stejně jako v editoru skladového dokladu. Stav vidíte už v nabídce karet při psaní
popisu, pro sklad řádku (viz [§ 15.9.3](15_Faktura_editor.md#1593-polozky)).

Je-li zapnutá **automatická výdejka** ([§ 37.12.1](#37121-zapnuti-modulu)), při
vystavení běžné nebo finální faktury s takto napojenými řádky systém automaticky
založí a rovnou zaúčtuje výdejku (původ „Vydaná faktura“), v jedné transakci se
samotným vystavením faktury. Popis výdejky uvádí číslo dokladu a rozlišuje fakturu
a zjednodušený daňový doklad. Má-li faktura řádky z víc skladů, založí se samostatná
výdejka pro každý sklad. Proforma a daňový doklad k platbě skladem nehýbou, čerpá se
až finální faktura. Storno faktury (interní zrušení) automaticky stornuje i navázanou
výdejku a **dobropis** zboží vrátí zpátky na sklad **v původní pořizovací ceně**
výdeje k faktuře, ke které se dobropis vztahuje (u váženého průměru jeho cena, u FIFO
nejstarší části výdeje, viz [§ 37.12.3.3](#371233-ucetni-oceneni-metodou-fifo)).

Datum automatické výdejky nebo vratky odpovídá **DUZP faktury**. Datum vystavení se
použije jen tehdy, když doklad DUZP nemá. Záporný skladový řádek na běžné faktuře se
zpracuje jako vratka na sklad, nikoli jako další výdej. Administrátorské smazání
vystavené faktury před smazáním atomicky stornuje i všechny její automatické
skladové doklady.

Pokud na skladě není dost zboží, vystavení faktury **skončí oknem „Nedostatek zásob“**
ještě předtím, než se spotřebuje číslo řady faktury. Okno vypíše chybějící karty se
skladem, požadovaným a dostupným množstvím a jednotkou a z každého řádku nabídne odkaz
na kartu a na novou příjemku do téhož skladu ([§ 37.11](#3711-kdyz-neco-nejde)).
Faktura zůstane ve stavu koncept a dá se opravit (jiné množství, jiný sklad, nebo
napřed naskladnit).
Na detailu faktury najdete i přehled výdejek a vratek navázaných na daný doklad.

Řádek fakturovaný v **balení** ([§ 37.12.2.8](#371228-baleni)) se vyskladní
v základní jednotce karty: 10 KT při poměru 1 KT = 8 ks vydá 80 ks. Stejně se
přepočítá kontrola dostupnosti před vystavením, vratka z dobropisu, rezervace
i čerpání množstevního stropu akční ceny. Řádek v základní jednotce, v neznámé
jednotce nebo v převodní jednotce šarží se vydá tak, jak je na faktuře (1:1).

Na PDF faktury se u řádku v balení pod jednotkou doplní „(celkem 80 ks)“. Rozpis
vypnete přepínačem **Na PDF faktury rozepsat balení na základní jednotky**
([§ 37.12.1](#37121-zapnuti-modulu)). Bez zapnuté skladové evidence se na PDF
nezobrazuje nikdy.

#### 37.12.5.2 Naskladnění z přijaté faktury

Na detailu [přijaté faktury](23_Prijate_faktury.md) je tlačítko **Přijmout na sklad**,
pokud má alespoň jeden dosud nenaskladněný řádek s kartou, s kódem zboží, nebo bez kódu za materiál či drobný majetek. Řádek bez druhu nákladu (třeba doprava) příjem sám nenabídne. Zboží bez kódu, které chcete naskladnit, označte na řádku druhem nákladu materiál nebo drobný majetek. Služby a dlouhodobý majetek nikdy. Faktura
bez takového řádku tlačítko nenabízí. Akce otevře průvodce naskladněním. Ten
nabídne řádky faktury s kartou i bez ní. Řádek bez kódu se s kartou sám nespáruje:
kartu mu vyberete nebo založíte v průvodci, a když ji nevyberete, do příjemky se
nedostane. Takový řádek má v průvodci popisek **Řádek bez kódu**. U řádku uvidíte **zbývající množství k naskladnění**: fakturované množství mínus součet množství, které už bylo
naskladněno dřívějšími zaúčtovanými příjemkami napojenými na tentýž řádek faktury.
Pokus naskladnit víc systém odmítne hláškou „Množství přesahuje zbývající k příjmu
z faktury“ (s tolerancí na zaokrouhlení asi 0,0005 jednotky). Kontroluje se hned při
zakládání konceptu příjemky, ne až při zaúčtování. Pole lze ručně přepsat na menší
množství (částečné naskladnění). K jednotlivým řádkům lze zvolit existující kartu,
napojit jinou nebo rovnou z popisu řádku faktury **založit novou skladovou kartu**.
Po změně karty průvodce přepočte zbývající množství a cenu podle balení nové karty,
cenu pak můžete ručně upravit. Zbytek částečně naskladněného řádku jde přijmout jen na
stejnou kartu jako dřívější příjemka.

**Párování podle kódu.** Vytěžení z PDF, ISDOC i Pohoda XML přebírá z řádku kód zboží
dodavatele a EAN. Řádek bez napojené karty průvodce spáruje v tomto pořadí: kód uložený
u karty pro tohoto dodavatele (nabídky dodavatelů), platný EAN z řádku, kód karty, kód
řádku jako EAN karty. První dvě shody průvodce použije sám. Shodu podle kódu karty a kódu
jako EAN jen navrhne se štítkem **Navrženo…, zkontrolujte**, protože vlastní kód karty se
s kódem dodavatele může shodovat náhodou. Kartu potvrdíte založením příjemky, nebo vyberete
jinou. Bere jen aktivní karty, které nejsou služba. Když kódu odpovídá víc karet, řádek
zůstane bez karty a vyberete ji ručně. Řádek vedený jako služba se nenabízí. Párování nezapisuje
kartu na řádek faktury, takže nemění její zaúčtování. Vyberete-li kartu ručně nebo potvrdíte návrh, průvodce
nabídne **Zapamatovat kód**. U karty vybrané ručně je volba zaškrtnutá, u návrhu ji musíte zaškrtnout sami.
Kód se uloží ke kartě pro tohoto dodavatele až při zaúčtování příjemky; smazání konceptu kartu nezmění. Má-li kód
u tohoto dodavatele jiná karta, průvodce u volby napíše, ze které karty se odebere. Volbu v konceptu zrušíte
v editoru příjemky odkazem **Neukládat**. Volba je jen pro uživatele, který smí upravovat skladové karty, ostatním
se nenabídne a při přímém volání rozhraní se požadavek odmítne. Zaúčtuje-li koncept s touto volbou někdo bez tohoto
práva, příjemka se zaúčtuje, karta se nezmění a aplikace to oznámí. Zápis je v logu aktivit u cílové karty i u karet,
kterým se kód odebral. Storno příjemky uložený kód nevrací, opravíte ho ručně na kartě v nabídkách dodavatelů.

**Intrastat z faktury.** Kód zboží a zemi původu umí přečíst vytěžení z PDF. Formáty ISDOC a Pohoda XML
tyto údaje u řádku faktury nenesou. Uvádí-li řádek kód zboží a zemi původu, průvodce je ukáže s volbou
**Po zaúčtování doplnit na kartu**. Volba je nezaškrtnutá. Se zaškrtnutím se hodnoty doplní
až po zaúčtování příjemky a jen tam, kde na kartě chybí; vyplněné hodnoty se nepřepisují.
Volbu vidí a smí nastavit jen uživatel, který smí upravovat skladové karty, a v editoru
příjemky ji lze před zaúčtováním zrušit. Zaúčtuje-li koncept s touto volbou někdo bez tohoto
práva, příjemka se zaúčtuje, karta se nezmění a aplikace to oznámí. Zápis je v logu aktivit.
Hodnotu lze vzít jen z řádku faktury, ze které příjemka vznikla. Storno příjemky doplněné
údaje z karty neodebere: hodnota zůstane a opravíte ji ručně na kartě, záznam o doplnění
najdete v logu aktivit.

Volitelně lze zahrnout i **vedlejší pořizovací náklady**. Kandidáti se nabídnou
automaticky: jsou to řádky **téže** přijaté faktury, které nemají napojenou žádnou
skladovou kartu (typicky položka za dopravu vedle položek zboží na jedné faktuře).
Modul nehledá náklady na jiných fakturách stejného dodavatele ani podle textu popisu.
Náklady se rozpustí do ceny přijímaného zboží stejným algoritmem jako v editoru
skladového dokladu ([§ 37.12.4.4](#371244-vedlejsi-porizovaci-naklady)). Po potvrzení
vznikne **rozpracovaná příjemka** (původ „Přijatá faktura“) ve zvoleném skladu a datu.
Tu podle potřeby doplníte a zaúčtujete v `Sklad → Příjemky a výdejky`.

Řádek přijaté faktury v **balení** ([§ 37.12.2.8](#371228-baleni)) průvodce nabídne
v základní jednotce karty: 10 KT po 8 ks znamená 80 ks k naskladnění a pořizovací
cena za kus je hodnota řádku dělená 80. Hodnota řádku se tím nemění.

Pokud se obsah přijaté faktury po dřívějším naskladnění změní (typicky přepsáním
řádků faktury, které vazbu na starou příjemku „osiří“), průvodce na to upozorní,
abyste ověřili, jestli naskladněné množství pořád odpovídá aktuálnímu obsahu faktury.

### 37.12.6 Sklady (více skladů)

Firma může mít libovolný počet **skladů** (žádný horní limit není). Najdete je na
stránce `Sklad → E-shop`, záložka **Sklady**. Ke každému skladu zadáváte **kód**
(povinný, nejvýše 20 znaků, v rámci firmy jedinečný, jinak „Sklad s tímto kódem už
existuje“), **název** (povinný, nejvýše 100 znaků), poznámku a příznaky **Výchozí
sklad** a **Aktivní**. Tabulka u každého skladu ukazuje aktuální **celkovou hodnotu**
zásob.

Výchozí sklad se automaticky předvyplní při zakládání nového skladového dokladu.
Výchozí smí být vždy jen **jeden** sklad: nastavením nového výchozího se příznak
u předchozího sám shodí. Sklad, který má nenulový stav zásob nebo jakékoli skladové
pohyby (na kterémkoli z obou směrů převodky), **nejde smazat**. Pokus o smazání skončí
hláškou „Sklad nelze smazat - má nenulový stav nebo skladové pohyby. Deaktivujte jej
místo mazání." a nabídne deaktivaci.

Tlačítko **Skladové pozice** u vybraného skladu rozbalí jeho seznam pozic. Hledat lze
podle kódu nebo názvu. Sklad lze rozdělit na volitelné **lokace**. Lokace vždy
patří právě jednomu skladu a nelze ji při editaci přesunout jinam. Tlačítko
**Obsah pozice** ukazuje karty a aktuální množství na vybrané pozici. U karet se
sledováním zadáváte lokaci u šarže nebo sériového čísla. U ostatních karet je
volba lokace přímo na řádku skladového dokladu. Dřívější zásoby bez přiřazené
lokace můžete do konkrétních pozic rozdělit převodkami v rámci jednoho skladu.

Pro skladové čtečky vrací `GET /api/v1/stock/locations/{id}/contents` obsah pozice
a `GET /api/v1/stock/items/{id}/locations` množství karty na jednotlivých pozicích.
Přehled inventur lze filtrovat podle `location_id` na `GET /api/v1/stock/takes`.

Na kartě lze zapnout sledování **šarží a expirace** nebo **sériových čísel**.
Zaúčtování sledované karty vyžaduje rozdělit celé množství řádku do alokací.
Sériové číslo představuje vždy jeden nedělitelný kus a je jedinečné v rámci firmy
a karty. Šarže dovoluje množství a volitelné datum expirace. Na detailu karty
v přehledu aktuální zásoby lze hledat sériové číslo, šarži, kód skladu nebo pozice.
Pohyby ukazují historii od příjmu přes převody a výdeje po vratku. Storno použije
přesně stejné identity a množství jako původní doklad.

#### Přiřazení sériových čísel k převzaté zásobě

V **Sklad → Skladové karty** otevřete detail sériové karty a v **Přehledu**
v části **Sériová čísla** vyberte **Přiřadit sériová čísla**. Tlačítko je
dostupné s právem zapisovat skladové doklady, když na aktivním skladu zbývají
celé kusy bez sériového čísla a lokace.

Vyberte sklad a případně aktivní cílovou lokaci. Zadejte nebo načtěte čtečkou
jedno sériové číslo na řádek. Dávka pojme nejvýš 1 000 čísel a patří jedné lokaci.
Přiřazené kusy jsou dostupné pro výdej a převod ode dne přiřazení. V historii
je vidět doklad **Přiřazení sériových čísel**. Množství a ocenění skladu
zůstávají stejné. Chybné přiřazení můžete stornovat, dokud žádný kus z dávky
nebyl vydán ani převeden.

Čtečka nebo integrace může přiřazení poslat také přes
`POST /api/v1/stock/items/{id}/serial-assignments` s `warehouse_id`,
`serial_numbers` a volitelným `location_id`.

Překlep v kódu šarže nebo v datu spotřeby opravíte na úpravě skladové karty
(`Sklad → Skladové karty`, tlačítko **Upravit**, právo **Spravovat skladové karty**).
V rámečku **Šarže karty** pod polem **Sledování zásoby** přepíšete kód nebo datum
spotřeby přímo v poli, jako ostatní údaje karty, a uložíte běžným **Uložit**.
Rámeček ukazuje i šarže s nulovým stavem. Šarže se načítají po padesáti: má-li karta
víc než deset šarží, objeví se nad seznamem hledání v kódu a pod ním tlačítko
**Načíst další šarže**. Rozepsané změny zůstanou i po novém hledání a uloží se
společně. Nepodaří-li se šarže načíst, rámeček ukáže chybu a tlačítko
**Zkusit znovu**. Karta se uloží první a pak změněné šarže.
Šarže, kterou systém odmítne, zůstane v poli označená hláškou (u kódu i u data)
a po opravě ji uložíte znovu. Stejnou opravu umí REST API
(`PUT /api/v1/stock/items/{id}/tracking-units/{unitId}`, seznam šarží po stránkách
vrací `GET /api/v1/stock/items/{id}/tracking-units`). Opravit jde jen šarži,
ne sériové číslo, a šarže se nesloučí: šarže, která by měla stejný kód a datum
spotřeby jako jiná šarže téže karty, se odmítne (porovnání nerozlišuje velikost
písmen ani diakritiku).

Kódy dvou šarží nejde prohodit jedním uložením (A na B a B na A): první uložená by
dostala kód, který ještě drží druhá, a systém ji odmítne jako duplicitu (409).
Prohoďte je přes pomocný kód: A přejmenujte na dočasný kód, B na A a dočasný kód
na B. Kdyby se oprava potkala s vystavením faktury nebo zaúčtováním dokladu téže
karty, systém ji odmítne hláškou **Zkuste to prosím znovu** a nic se nezmění.

Pohyby šarže zůstávají a nový kód a datum se propíšou do rozpracovaných dokladů
této karty:

- konceptů faktur,
- nezaúčtovaných i zaúčtovaných skladových dokladů (příjemka, výdejka, převodka,
  protidoklad storna),
- rozpracované expedice.

Dobropis k vystavené faktuře a obnovení stornované faktury vezmou opravenou
šarži samy: vrací nebo znovu vydávají kusy, které výdejky faktury skutečně
vydaly. U dobropisu se sečtou všechny výdejky faktury (i když byla vydaná po částech,
každou zásilkou zvlášť); obnovení stornované faktury bere jen automatickou výdejku
vystavení. Oprava se zapisuje do historie změn.

Beze změny zůstávají vystavené a stornované faktury, vystavené zálohové faktury,
expedované zásilky a jejich vratky. U vystavené faktury a zálohové faktury zůstává
i uložené PDF s původním kódem, protože odešlo zákazníkovi. Finální faktura
vytvořená ze zálohové faktury po opravě šarže proto nese původní kód. Nejde ji
vystavit se starým kódem: otevřete koncept finální faktury a šarži na řádku
vyberte znovu z nabídky, kde je už opravený kód.

Převodní jednotky šarží se definují přesným zlomkem vůči základní jednotce karty,
například 12 kusů jako 12/1, a slouží jen k zadání množství v alokacích šarží
a sériových čísel. Systém přijme jen převod, který lze beze zbytku vyjádřit
v tisícinách základní jednotky, nepoužívá plovoucí desetinné zaokrouhlení. Na faktury
se tyto jednotky nepromítají, k tomu slouží balení karty
([§ 37.12.2.8](#371228-baleni)).

### 37.12.7 Inventury

`Sklad → Inventury` slouží k fyzické kontrole skutečného stavu zásob podle
§ 29 a 30 zákona o účetnictví. Založíte ji tlačítkem **Nová inventura**: zvolíte
**sklad**, **datum**, způsob zjištění skutečného stavu a osoby odpovědné za zjištění
stavu a za provedení inventury. Volitelná **Lokace** omezí inventuru na karty bez
sledování se stavem na této pozici. Případné rozdíly se zaúčtují na stejnou pozici.
Poznámka je nepovinná.

Na daném skladu smí běžet vždy jen **jedna otevřená** inventura (ve stavu Založena
nebo Probíhá sčítání). Dokud ji neuzavřete, další na tentýž sklad založit nejde, a to
bez ohledu na zvolené datum („Na skladu už je rozpracovaná inventura."). Nezávisle na
tom platí, že na jeden den lze založit jednu inventuru celého skladu a jednu
inventuru každé jeho pozice. Seznam inventur lze podle lokace filtrovat.

Průvodce inventurou má tři kroky. Mezi založením a sčítáním probíhá příprava
očekávaných stavů na pozadí (Založena, Příprava, Probíhá sčítání, Uzavřena). Dokud
příprava neskončí, nelze zadávat skutečné počty. Její průběh je vidět v detailu
inventury, po chybě lze přípravu opakovat a běžící přípravu zrušit.

1. **Založení.** Inventura je ve stavu **Založena**. Tlačítkem **Zahájit sčítání**
   se pořídí snapshot očekávaných stavů (množství i hodnota) **k rozhodnému datu
   inventury** přehráním skladové knihy. Zahrne karty, které na daném skladu k datu
   inventury někdy byly (měly na něm příjem, výdej nebo převod), včetně vyprodaných
   s očekávaným stavem 0, a také neaktivní karty s nenulovou zásobou k danému dni.
   Karty, které na skladu nikdy nebyly, v inventuře nejsou. Inventura přejde do
   stavu **Probíhá sčítání**. Po dobu sčítání nelze na daném skladu zaúčtovat žádný
   jiný skladový pohyb (příjemku, výdejku ani převodku z něj či do něj). Pokus
   o to skončí hláškou „Na skladu probíhá inventura - dokončete ji před zaúčtováním
   pohybu.“ Totéž platí i pro storno staršího dokladu na tomto skladu.
2. **Sčítání.** U každé položky zadáte **skutečně napočítané množství**. Systém
   průběžně dopočítává **rozdíl** oproti očekávanému stavu (zvýrazněný, pokud není
   nulový). Tlačítko **Převzít očekávané u všech** předvyplní všechny řádky
   očekávanou hodnotou (pro položky, které sedí). Rozepsané počty jde průběžně
   ukládat tlačítkem **Uložit rozpracované**, aniž by se inventura uzavřela. U kladného
   rozdílu se zadává reprodukční pořizovací cena za jednotku. Systém nabídne cenu
   očekávaného stavu nebo poslední známou cenu. Přebytek bez kladné ceny nelze
   uzavřít. Kartu, kterou na skladu najdete navíc a v inventuře není, přidáte polem
   **Přidat kartu nalezenou na skladu** pod řádky. Dostane očekávaný stav 0 a zapíšete
   k ní přebytek.

   Se čtečkou čárových kódů sčítáte do pole nad řádky (na mobilu zůstává přilepené
   nahoře). Každý načtený EAN nebo kód karty **přičte** jeden kus k napočítanému
   množství karty, EAN balení přičte celé balení v základní jednotce a násobek se
   zadá jako `5*kód`. Prázdný počet se bere jako nula. Karta, která v inventuře není,
   se přidá stejně jako polem **Přidat kartu nalezenou na skladu**. Naposledy načtený
   řádek se zvýrazní a posune do zorného pole. Když kód odpovídá více kartám, vyberete
   správnou pod polem čtečky. Napočítané stavy se po skenech průběžně ukládají
   (zhruba 1,5 s po posledním skenu), tlačítko **Uložit rozpracované** zůstává.
   Na mobilu mají řádky velké pole počtu a tlačítka −/+.
3. **Rekapitulace.** Po uzavření (tlačítko **Uzavřít**, s potvrzovacím dialogem,
   akci nejde vzít zpět) se zobrazí jen řádky s nenulovým rozdílem. Uzavření
   v jedné databázové transakci vytvoří (podle znaménka rozdílu) jednu souhrnnou
   **rozdílovou příjemku** pro všechny přebytky a/nebo jednu souhrnnou **rozdílovou
   výdejku** pro všechna manka. Obě jsou rovnou zaúčtované, s původem „Inventura“
   a popisem „Inventurní přebytek - inventura #…“ resp. „Inventurní manko -
   inventura #…“. Přebytek se ocení uloženou reprodukční pořizovací cenou, manko se
   ocení standardně jako běžný výdej (klouzavým průměrem v okamžiku zaúčtování,
   u účetního FIFO z nejstarších vrstev).
   Číslo dokladu čerpají ze **stejné** řady jako ruční doklady
   ([§ 37.12.4.2](#371242-cislovani-dokladu)), žádný zvláštní prefix pro inventuru
   neexistuje. Inventura přejde do stavu **Uzavřena** a už se nedá znovu otevřít.
   Z rekapitulace se dá proklikat na vzniklé rozdílové doklady. Uzavřenou inventuru
   lze vytisknout jako **inventurní soupis PDF**. Obsahuje rozhodný den, okamžik
   zahájení a ukončení, způsob zjištění, odpovědné osoby, všechny řádky a podpisové
   záznamy.

> [!TIP]
> Pokud v kroku sčítání jen uložíte rozpracovaný stav a odejdete, inventura zůstává
> ve stavu „Probíhá sčítání“. Nezapomeňte se k ní vrátit a **uzavřít** ji, jinak bude
> blokovat zaúčtování ostatních dokladů na daném skladu.

Pro průběžné kontroly slouží na stejné stránce **cyklické inventury**. Příprava
běží jako trvalá úloha a uloží přesný seznam dokladů zaúčtovaných v okamžiku založení.
Koncept zaúčtovaný až později se do tohoto snapshotu nedostane. Běžný provoz skladu
může pokračovat. Fyzický stav proto zadávejte podle skutečnosti **v okamžiku uložení
počtu**. Uložení pod zámkem zachytí i aktuální evidenční stav každého řádku
a uzavření zaúčtuje rozdíl mezi těmito dvěma uloženými hodnotami. Pohyby provedené
po uložení počtu tak zůstanou zachované. Opakované uložení stejného počtu zachová
původní referenci i čas sčítání, změna počtu zaznamená nové sčítání. Lze inventarizovat
celý sklad nebo konkrétní lokaci. U sledovaných karet vznikají řádky po šaržích
a sériových číslech a manko za celý sklad se odečte ze skutečných lokací, na kterých
je šarže vedena. Cyklická inventura celého skladu zahrne jen karty, které na něm
někdy byly. Nalezenou kartu mimo ně zapíšete běžnou inventurou (pole **Přidat kartu
nalezenou na skladu**).

Ve sčítání cyklické inventury je stejné pole čtečky jako v běžné inventuře: sken
přičte počet ke kartě a počty se průběžně ukládají. Kód karty mimo cyklus skončí
hláškou, že kód v tomto cyklu není. U karty s více řádky (šarže, sériová čísla)
zadejte počet do správného řádku ručně.

Rozsah cyklické inventury lze omezit na **kategorii včetně podkategorií** (výběr
**Kategorie (vč. podkategorií)** vedle skladu a lokace). Výběr se zobrazí jen
uživateli s právem číst e-shop číselníky, protože strom kategorií patří k nim.
Seznam karet se určí jednou
při založení: karty, které jsou v okamžiku založení zařazené ve zvolené kategorii nebo
kterékoli její podkategorii a na skladu někdy byly. Karta zařazená ve více kategoriích
se započítá, pokud do rozsahu spadá aspoň jedna z nich. Pozdější přeřazení karty do
jiné kategorie už rozsah založené inventury nemění. Uzavření zaúčtuje rozdíly jen
u řádků inventury, karty mimo rozsah se nezmění. Seznam cyklických inventur i jejich
detail zobrazuje zvolenou kategorii. Smazáním kategorie se inventura nesmaže, jen
přestane kategorii zobrazovat. Na jednom skladu a lokaci smí současně běžet jen jedna
cyklická inventura, i když se kategorie liší. Běžná (roční) inventura se na kategorii
omezit nedá. Při založení lze vybrat celý sklad nebo jednu lokaci pro nesledované karty.

### 37.12.8 Skladové sestavy

`Sklad → Sestavy` si zvolenou záložku a filtry drží v adrese stránky. Když ze sestavy otevřete
doklad nebo kartu a vrátíte se zpět, najdete ji tak, jak jste ji opustili. Adresu můžete poslat
i kolegovi. Základní záložky:

- **Stav zásob k datu** ukazuje aktuální množství, průměrnou cenu a hodnotu po
  jednotlivých kartách a skladech k okamžiku zobrazení. Řádky pod nastaveným minimem
  se zvýrazní. Kliknutím na SKU otevřete kartu.
  - **Zobrazit i karty s nulovým stavem:** karty, které se vyprodaly a nemají ani zbylou
    hodnotu, se neukazují, dokud volbu nezapnete. Vyprodaná karta s nastaveným minimem
    zůstává vidět vždy, protože patří doobjednat. Export obsahuje stejné řádky jako obrazovka.
  - **Filtry:** sklad a kategorie. Kategorie zahrnuje i všechny své podkategorie,
    karta zařazená do více kategorií se v sestavě objeví jen jednou.
  - **Sloupce:** průměrnou cenu a hodnotu můžete skrýt, prodejní cenu bez DPH
    a poznámku karty přidat. Volba se pamatuje pro vašeho uživatele.
  - **Parametr:** vybraný parametr karty (například VIN nebo umístění) přidá sloupec
    s jeho hodnotou. Má-li karta hodnot víc, jsou oddělené čárkou, u výběrového
    parametru se ukáže popisek volby, u parametru ano/ne slovo „ano“ nebo „ne“.
  - Filtr kategorie a výběr parametru (stejně jako seskupení ocenění) vidí uživatel
    s právem číst katalog, protože čtou kategorie a parametry karet.
  - Export PDF i XLSX má stejné sloupce jako obrazovka (navíc sklad, typ a MJ).
    PDF je vždy na šířku. Skrytá hodnota z exportu zmizí i se součtem, počet
    položek zůstane.
- **Ocenění k datu** poskytne přehled **k historickému datu**. Výpočet běží jako úloha
  na pozadí a zobrazuje průběh. Hotové výsledky lze stránkovat. Opakovaný výpočet
  využívá uložené snapshoty, změna skladových pohybů dotčené snapshoty zneplatní.
  - **Seskupit podle kategorií** přidá nad tabulku souhrn: počet položek a hodnotu
    za každou přímou podkategorii zvolené kategorie (volba **Kategorie nejvyšší
    úrovně** sečte hlavní kategorie). Zvlášť se ukážou karty zařazené **přímo
    ve zvolené kategorii** a karty **mimo ni** (bez kategorie nebo jen v jiných
    kategoriích). Prázdná podkategorie zůstane v přehledu s nulou.
  - Karta ve více kategoriích se počítá **jen jednou**: podle primární kategorie,
    jinak podle první kategorie v pořadí na kartě, vždy jen z kategorií zvoleného
    stromu. Součet skupin se proto vždy rovná celkovému ocenění.
  - Zařazení vychází z **dnešních** kategorií karet, ne z kategorií k datu ocenění.
    Kdo kartu mezitím přeřadil, uvidí ji v nové kategorii i ve starším ocenění.
  - Změna seskupení výpočet neopakuje, jen znovu načte hotové ocenění. Export XLSX
    přidá list **Podle kategorií**, export PDF souhrnnou tabulku nad seznam.
  - **Kategorie** omezí ocenění na karty v kategorii včetně podkategorií. Platí
    pro řádky, součet, seskupení i export do PDF a XLSX. Oba exporty uvádějí
    kategorii v záhlaví. V REST API a nástroji MCP `stock_valuation` se filtr
    zadává parametrem `category_id`. Karty se vybírají podle zařazení v době výpočtu.
    Karta přeřazená po rozhodném dni se proto započítá do nové kategorie. Změna
    kategorie nebo zařazení karet spustí nový výpočet.
- **Vývoj hodnoty** ukáže hodnotu zásob po kategoriích **k více datům vedle sebe**:
  ke koncům měsíců od data **Od** a k datu **Do** (nejvýše 36 sloupců, jinak
  aplikace vyzve zkrátit období). Řádky jsou přímé podkategorie zvolené kategorie
  (výchozí je kategorie nejvyšší úrovně), pod nimi je řádek **Celkem**.
  - Hodnota za každé datum je stejná, jako vyjde v sestavě **Ocenění k datu** pro
    tentýž den. Výpočet se spouští tlačítkem **Spočítat** a běží jako úloha na pozadí
    s průběhem a možností zrušení. Čte sklad po malých dávkách, takže běžné zaúčtování
    a výdeje neblokuje. Hotová tabulka je **snímek** s uvedeným časem výpočtu: zůstane
    čitelná i exportovatelná, i když se sklad dál mění. Přibude-li během výpočtu nebo
    se změní doklad s datem do posledního sloupce (u zvoleného skladu jen v něm),
    aplikace výpočet sama dvakrát zopakuje od začátku, teprve potom ho ukončí s výzvou
    ke spuštění znovu. Pohyby s pozdějším datem výpočet neovlivní. Totéž zadání nad
    stejným stavem skladu se nepočítá znovu; rozpracovaný výpočet se zruší, když ho
    spustíte znovu s jiným zadáním nebo stránku opustíte, ale jen ten, který jste
    sami založili (cizí výpočet jen přestanete sledovat). Zrušit smí výpočet jeho
    zakladatel, jiné uživatele zrušit smí jen správce skladu.
  - Karty se zařazují podle **dnešních** kategorií, ne podle kategorií k danému
    datu, a karta ve více kategoriích se počítá jen jednou (stejně jako u ocenění
    k datu). Součet řádků se rovná řádku Celkem.
  - Bez práva číst katalog se zobrazí jen řádek Celkem.
  - Export XLSX má přesné částky s haléři. Export PDF je na šířku, částky jsou
    v celých korunách (řádek Celkem je součet zaokrouhlených řádků) a víc než 12 dat
    se rozdělí do více tabulek, každá na vlastní stránce. Exportuje se hotový výpočet.
- **Prodeje** viz [§ 37.12.8.1](#371281-prodeje-skladovych-karet).

Stav zásob a ocenění mají **součtový řádek** (počet položek a celková hodnota) a jdou
exportovat do **PDF** i **XLSX**. Každý export se zaznamenává do žurnálu aktivit
firmy (typ, formát, čas, uživatel).

**Štítek metody ocenění.** Je-li zapnuté účetní FIFO ([§ 37.12.3.3](#371233-ucetni-oceneni-metodou-fifo)),
ukazují záložky **Stav zásob k datu**, **Ocenění k datu** a **Vývoj hodnoty** v hlavičce
štítek **Účetní FIFO od {datum}**. U **Vývoje hodnoty**, který začíná před přechodem
a končí po něm, je tam **Vážený průměr, od {datum} účetní FIFO**. U **Ocenění k datu**
před přechodem se štítek nezobrazí, sestava vychází z váženého průměru. Stejný údaj uvádí export PDF a XLSX textem
„Účetní ocenění: FIFO od {datum}“, případně „Účetní ocenění: vážený průměr,
od {datum} FIFO“.

#### 37.12.8.1 Prodeje skladových karet

Záložka **Prodeje** odpovídá na otázky typu „kolik kusů z této kategorie odebral
odběratel za rok, za kolik a které to byly“. Každý řádek je jeden řádek vydané faktury
nebo dobropisu se skladovou kartou: DUZP, doklad s proklikem, odběratel, karta, prodaná
sériová čísla nebo šarže, množství, cena za jednotku a celkem bez DPH.

- **Filtry:** období podle DUZP (výchozí od 1. ledna do dneška), sklad, odběratel,
  kategorie (včetně podkategorií) a hledání v kódu, názvu, textu řádku, prodaném
  sériovém čísle nebo šarži a textovém parametru karty.
- **Co se počítá:** vystavené faktury a dobropisy. Dobropis vždy snižuje tržbu.
  Prodané množství snižuje jen o zboží vrácené na sklad (vratka k dobropisu).
  Dobropis bez vratky, například dodatečná sleva, množství nemění. Koncept,
  stornovaný doklad, zálohová faktura a daňový doklad k platbě se nepočítají.
  Stornovaná výdejka se neukáže, v řádku jsou jen kusy, které opravdu odešly.
- **Sklad:** řádek faktury bez vybraného skladu patří k výchozímu skladu firmy,
  ze kterého ho vydala automatická výdejka.
- **Včetně převzatých faktur** přidá do sestavy položky, u kterých se kód řádku
  shoduje s kódem skladové karty. Jedná se o párování pro sestavu podle kódu,
  bez skladového pohybu. Řádky bez známého skladu se zobrazí při výběru všech
  skladů. Převzatý dobropis odečte množství ze svého řádku. Pokud se kód
  karty uvolnil změnou kódu nebo smazáním karty,
  sestava ho už znovu nepoužije. U starších změn se vychází z dochovaných
  záznamů v žurnálu aktivit.
- **Souhrn** nad tabulkou platí pro celý filtr, ne jen pro zobrazenou stránku: počet
  řádků, prodané množství (když mají všechny řádky stejnou jednotku) a tržbu bez DPH
  po měnách. Je-li ve výběru cizí měna, přibude **Tržba v Kč**: jeden součet, ve kterém je
  každý doklad přepočtený svým kurzem. Stejný sloupec mají i řádky a seskupení. Když některému
  dokladu kurz chybí, součet v Kč se neukáže, aby nebyl neúplný.
- **Po odběratelích** a po kartách sečte počet dokladů, řádků, množství a tržbu za
  každého odběratele nebo kartu. Kliknutím na řádek souhrnu se zobrazí jeho
  jednotlivé řádky.
- **Export XLSX** obsahuje všechny řádky filtru (nejvýše 20 000) a při seskupení
  i list se souhrnem. Na listu **Řádky** zůstávají ceny a součty v měně dokladu.
  Pokud výběr obsahuje i cizí měnu, přibude jednotková cena a celkem bez DPH v Kč
  podle kurzu každého dokladu, včetně součtu a sloupce na listu se souhrnem. U převzatých řádků s korunovým základem z původního
  systému se použije tento základ, stejně jako u marže FIFO. Bez platného kurzu
  zůstanou přepočtené částky prázdné.
  U karet s jedinou hodnotou textového parametru s kódem `vin` se zobrazí samostatný
  sloupec **VIN (parametr karty)**. Jde o aktuální údaj karty. Sériová čísla
  a šarže v původním sloupci pocházejí z pohybu konkrétních kusů.
- Se čtením účetnictví dostanete u výdeje také skladovou jednotku, cenu z příjemky
  a skladovou cenu při výdeji v Kč za tuto jednotku. První cena je zadaná nákupní
  cena bez rozpočítaných vedlejších nákladů. Export ji uvádí jen při shodě cen
  na platných příjemkách dané karty do dne výdeje. Započítávají se ruční příjemky,
  příjemky z přijaté faktury a příjemky z objednávky u dodavatele. Příjemky
  z inventury, vratky z dobropisu ani příjemky z přiřazení sériových čísel se
  nezapočítávají, stejně jako stornované příjemky. Při různých cenách zůstane
  prázdná. Druhá cena vychází z hodnoty
  skutečného výdeje, může tedy zahrnovat i vedlejší náklady. Bez platného výdeje
  se obě pole ponechají prázdná.

**Marže FIFO.** Je-li zapnutá analýza FIFO nebo účetní FIFO
([§ 37.12.3.2](#371232-analyza-marze-metodou-fifo), [§ 37.12.3.3](#371233-ucetni-oceneni-metodou-fifo))
a máte kromě skladu a vydaných faktur právo číst účetnictví, nabídne záložka volbu
**Zobrazit marži FIFO** (výchozí je zapnutá). Bez FIFO nebo bez práva číst účetnictví
se volba ani marže nezobrazí. Zapnutá volba přidá:

- **Souhrn Marže FIFO** nad tabulkou: **Tržba s doloženým nákladem**, **Náklad FIFO**,
  **Hrubý zisk**, **Marže** a údaj **Doloženo X z Y řádků**. Nemá-li žádný řádek
  doložený náklad, souhrn hlásí „Pro vybrané prodeje není k dispozici úplný podklad
  pro marži.“
- U každého řádku **Náklad FIFO**, **Hrubý zisk** a **Marži**, při seskupení
  (**Po odběratelích**, po kartách) hrubý zisk, marži a doložení za skupinu.
- Odkaz **Rozpis FIFO** u řádku: z kterých příjmů se náklad vzal, v jakém množství
  a za kolik. Příjem je odkaz na skladovou příjemku. Kde doklad není, uvede rozpis
  zdroj: **Skladová příjemka**, **Převzatý počáteční stav** (vrstva z počátečních
  zásob) nebo **Odhadovaný náklad** (vratka, u níž aplikace nenašla původní výdej).
- Štítek **Neúplné údaje pro marži** u řádku, jehož náklad je doložený jen z části
  (ukáže se doložené množství), a **Náklad nedostupný** u řádku bez podkladu.

Součty počítají **jen řádky s úplně doloženým nákladem**. Řádek s neúplnými údaji
nebo s nedostupným nákladem se do součtu nezapočítá a nejde o nulový náklad, proto
sledujte údaj **Doloženo X z Y řádků**.

Stejný souhrn a řádky s marží jsou na detailu vydané faktury nebo dobropisu nad
položkami (u firmy s FIFO, ne u konceptu nebo stornované faktury, jen s položkami
napojenými na skladové karty).

**Export XLSX** při zapnuté marži přidá sloupce **Čistá tržba v Kč**, **Náklad FIFO
v Kč**, **Hrubý zisk FIFO v Kč**, **Hrubá marže FIFO v %** a **Pokrytí FIFO**
(**Úplné**, **Částečné**, **Nedostupné**), součtový řádek „FIFO · pouze úplné řádky“
a stejné sloupce na listu se souhrnem při seskupení (tam je pokrytí ve tvaru
„X / Y úplných“).

Záložku vidí jen uživatel, který má kromě skladu i právo číst vydané faktury.

### 37.12.9 Skladem, rezervováno, na cestě, u dodavatele

Samotné číslo „skladem“ na otázku „můžu to prodat?“ neodpovídá. Část zásoby už je
slíbená zákazníkovi na prodejní objednávce nebo faktuře a dosud nevydaná, další kusy jsou objednané u dodavatele
a ještě nedorazily, a dodavatel má ve svém skladu ještě další. Modul proto vede
**čtyři množstevní veličiny** a dvě dopočtené hodnoty.

<!-- cols: 24 40 36 -->
| Veličina | Co znamená | Odkud se bere |
|---|---|---|
| **Skladem** | fyzický stav na skladě | zaúčtované skladové doklady ([§ 37.12.4](#37124-skladove-doklady)) |
| **Rezervováno** | slíbeno zákazníkovi a dosud nevydáno | aktivní tvrdé rezervace prodejních objednávek a řádky vystavených faktur bez zaúčtované výdejky ([§ 37.12.9.2](#371292-rezervace)) |
| **Na cestě** | objednáno u dodavatele a ještě nedodáno | objednávky u dodavatele ([§ 37.12.11](#371211-objednavky-u-dodavatele)) |
| **U dodavatele** | kolik toho podle svého ceníku drží dodavatel | nabídky dodavatelů ([§ 37.12.10](#371210-nabidky-dodavatelu-u-dodavatele)) |

Z nich se počítají dvě odvozené hodnoty:

```text
    prodejné            = skladem − rezervováno
    volně k dispozici   = skladem − rezervováno + na cestě
```

> [!WARNING]
> **Zboží na cestě záměrně nezvyšuje to, co se smí nabízet k prodeji.** Do veličiny
> *prodejné*, tedy do čísla určeného e-shopu, se **na cestě nepočítá**. Prodávat něco,
> co ještě nedorazilo, je obchodní riziko (dodavatel nedodá, dodá později, dodá míň)
> a to má firma rozhodnout vědomě, ne aplikace za ni. *Volně k dispozici* je naproti
> tomu **plánovací** číslo pro nákup a rozhodování uvnitř firmy. Tam „na cestě“ smysl
> dává, protože jde o to, kdy zboží bude, ne co se dá slíbit dnes.

**Souhrnná dostupnost se počítá v okamžiku dotazu** z uložených skladových
stavů, dokladů, objednávek, rezervací a nabídek dodavatelů. Samotná objednávka
ani rezervace skladovou knihou nehýbe a nevytváří další oceněnou zásobu.
Rezervované kusy, které fyzicky leží na skladě, však dál patří do účetní
hodnoty zásob, [ocenění](#37123-ocenovani-zasob)
i [inventury](#37127-inventury). Rezervace omezuje prodejnost, nikoli
hodnotu skutečně naskladněného zboží.
Veličiny se počítají v tisícinách jednotky, stejně jako zbytek skladu, takže na nich
nevzniká zaokrouhlovací chyba.

#### 37.12.9.1 Kde je uvidíte

Na **detailu skladové karty** jsou nahoře čtyři dlaždice: **Skladem** (pod ní menším
písmem *Volně k dispozici*), **Rezervováno**, **Na cestě** (dlaždice je proklik na
objednávky dané karty, pod číslem je *Očekáváno {datum}*, tedy nejbližší termín
dodání ze všech otevřených objednávek) a **U dodavatele**.

Karta, která nemá jediný pohyb ani objednávku, ukazuje ve všech čtyřech dlaždicích
**nuly**, ne prázdno. Je to záměr: „nula“ je odpověď, „-“ by byla chyba.

Hodnota **prodejné** vlastní dlaždici nemá. Je to číslo pro strojové odběratele
([REST API](103_API.md) a [MCP server](105_MCP_server.md)), odkud si ho bere e-shop.
Může vyjít i **záporně**: znamená to, že je rezervováno víc, než je fyzicky skladem,
a záměrně se to neschovává nulou.

> [!TIP]
> Náhled dostupnosti u řádku faktury a skladového dokladu pracuje pořád s **prostým
> fyzickým stavem**, ne s prodejným množstvím. Rezervace se od něj neodečítají. Je to
> jen informativní nápověda, závaznou kontrolu na zápornou zásobu dělá až zaúčtování.

#### 37.12.9.2 Rezervace

**Rezervace mají dva zdroje:** aktivní tvrdé rezervace
[prodejních objednávek](#371214-prodejni-objednavky-a-tvrde-rezervace) a dosud nevydané řádky
vystavených faktur napojené na skladovou kartu. U objednávky se započítá
rezervované množství po odečtení spotřebované a uvolněné části. Faktura
navázaná na objednávku se nezapočítá podruhé.

Fakturační rezervaci **netvoří** koncept faktury, proforma (zálohová faktura) ani stornovaná
faktura. Storno faktury rezervaci uvolní. Naopak **storno výdejky rezervaci vrátí**:
protidoklad se do součtu započítá se záporným znaménkem, takže se řádek faktury zase
tváří jako nevydaný.

> [!WARNING]
> **Automatická výdejka odstraňuje čekání mezi vystavením samostatné faktury
> a výdejem** ([§ 37.12.1](#37121-zapnuti-modulu)). Pokud se výdejka rovnou
> zaúčtuje, tato faktura už nic nerezervuje. Tvrdé rezervace prodejních
> objednávek však mohou existovat i při zapnuté automatické výdejce, například
> před fakturací. Nenulová rezervace proto sama o sobě neznamená chybu.

Rezervace se sčítají **za celou kartu**. Filtr na sklad je jen omezením, ne rozpadem.
Má-li karta rezervaci, její detail pod dlaždicemi vypíše v části **Rezervaci drží**
konkrétní faktury a prodejní objednávky s odkazem a zbývajícím množstvím.
Karta typu **Služba** nerezervuje nikdy, ze skladu se nevydává.

#### 37.12.9.3 Na cestě

„Na cestě“ je součet toho, co je na **otevřených objednávkách** u dodavatelů a ještě
nedorazilo. Za každý řádek objednávky:

```text
    na cestě = max(0, potvrzeno (jinak objednáno) − uzavřený zbytek − přijato)
```

- **Potvrzené množství přebíjí objednané.** Objednáte 10 ks, dodavatel potvrdí 7,
  na cestě je 7, ne 10.
- **Přijaté množství se odečítá.** Z 10 objednaných přijmete 4, na cestě zůstane 6
  a objednávka přejde do stavu *Částečně přijato*.
- **Storno příjemky vrátí zboží zpátky „na cestu".** Protidoklad nese stejnou vazbu
  na řádek objednávky, takže se odečet zruší.
- **Nadměrná dodávka nikdy nedá zápor.** Výsledek je useknutý na nule.
- Řádek objednávky **bez skladové karty** (doprava, služba) do „na cestě“ nevstupuje.

Do „na cestě“ se počítají objednávky ve stavech **Odesláno**, **Potvrzeno**
a **Částečně přijato**. Koncept se nepočítá (ještě to není závazek), stejně jako
Přijato, Uzavřeno a Stornováno.

Firma si může přepnout, že se má počítat **až od potvrzení** dodavatelem (pak se
započítávají jen stavy Potvrzeno a Částečně přijato). Přepínač je v nastavení firmy
jako **Zboží se počítá „na cestě“ od stavu** s volbami **Odeslaná objednávka**
(výchozí) a **Až potvrzená dodavatelem** ([§ 37.12.1](#37121-zapnuti-modulu)).
Je-li pro vás odeslaná, ale nepotvrzená objednávka příliš měkký příslib, přepněte na
potvrzení.

Rozpad „na cestě“ ukáže, ze kterých konkrétních objednávek se číslo skládá (číslo
objednávky, stav, dodavatel, sklad, očekávaný termín, množství), seřazený podle
očekávaného termínu.

#### 37.12.9.4 U dodavatele

Poslední veličina je součet **skladovosti hlášené dodavateli**: sečtou se hodnoty
*Skladem u dodavatele* ze všech **aktivních** nabídek dané karty
([§ 37.12.10](#371210-nabidky-dodavatelu-u-dodavatele)). Nabídka bez vyplněného
množství přispěje nulou.

Je to **cizí, orientační údaj**: nikdo ho neověřuje a aplikace podle něj nic
neblokuje. Slouží k rozhodnutí „má to vůbec smysl objednávat?“ ještě předtím, než
dodavateli zavoláte.

### 37.12.10 Nabídky dodavatelů („u dodavatele“)

`Sklad → U dodavatele` je katalog dvojic **zboží × dodavatel**: kdo dané zboží
nabízí, za kolik, v jaké lhůtě a kolik ho má. Je to podklad pro objednávání
([§ 37.12.11](#371211-objednavky-u-dodavatele)), pro návrh doplnění zásob
([§ 37.12.12](#371212-doplneni-zasob-co-objednat)) i pro cenotvorbu e-shopu, která si
z preferovaného dodavatele bere nákupní cenu (viz
[Nákupní cena](38_Eshop.md#381182-nakupni-cena-cenova-baze)).

Tatáž data se dají editovat i z karty zboží, záložka **Dodavatelé**
([Dodavatelé zboží](38_Eshop.md#38119-dodavatele-zbozi)). Je to jeden a týž záznam, jen
jednou po kartách a jednou přes celý katalog.

#### 37.12.10.1 Pole nabídky

<!-- cols: 28 72 -->
| Pole | Význam |
|---|---|
| **Zboží** (povinné) | skladová karta (SKU + název) |
| **Dodavatel** (povinný) | klient s **rolí dodavatele** v adresáři ([Klienti](18_Klienti.md)) |
| **Kód u dodavatele** | katalogové číslo, pod kterým položku vede dodavatel (nejvýše 80 znaků). Tiskne se na objednávku a páruje se podle něj ceník |
| **Nákupní cena** | cena bez DPH, za kterou od něj nakupujete |
| **Měna** | ISO kód, výchozí `CZK` |
| **Lhůta (dní)** | dodací lhůta |
| **Skladem u dodavatele** | množství, které dodavatel hlásí. Sčítá se do veličiny *U dodavatele* |
| **Dostupnost** | Skladem / Na objednávku / Nedostupné / **Neznámá** (výchozí) |
| **Min. objednávka** | minimální odběr. Doplnění zásob pod něj nikdy nenavrhne méně |
| **Balení** | velikost balení. Objednávané množství se zaokrouhluje **nahoru** na celá balení |
| **Cena platí do** | do kdy ceníková cena platí. Prázdné znamená bez omezení |
| **Hlavní dodavatel** | nejvýš **jeden na kartu**, nastavením se příznak ostatním sám shodí |
| **Aktivní** | vyřazená nabídka zůstane v evidenci kvůli historii, ale nikam se nenabízí |
| **Poznámka** | volný text (nejvýše 255 znaků) |

Ke každé nabídce se navíc eviduje **kdy naposled se změnilo hlášené množství**
a **odkud data pocházejí** (ručně, import ceníku, automatický kanál). Údaj o stáří je
čistě informativní: nabídka nikdy „nevyprší“ sama od sebe a nic se podle stáří
neblokuje.

**Jedna dvojice zboží × dodavatel smí existovat jen jednou.** Pokus přidat druhou
nabídku téhož dodavatele k téže kartě skončí hláškou „Tento dodavatel už u karty
nabídku má - upravte ji.“

Každý zápis nabídky (založení, úprava i smazání) **spustí přepočet prodejních cen**
té karty. U karet s cenovou bází „Ruční“ se totiž prodejní cena odvíjí od nákupní
ceny hlavního dodavatele.

Seznam ukazuje u každé nabídky i **Naši zásobu** (kolik toho máte vy), takže lze
porovnat vlastní stav proti tomu, co drží dodavatel. Filtrovat jde fulltextem (SKU,
název, kód u dodavatele, dodavatel), podle dostupnosti, jen aktivní a jen hlavní
dodavatele.

#### 37.12.10.2 Import ceníku dodavatele

Tlačítko **Import ceníku** nahraje ceník v **XLSX nebo CSV do 2 MB**. U CSV se
oddělovač (`;` nebo `,`) rozpozná z prvního řádku sám a soubor se čeká v UTF-8.
U XLSX se čte **jen první list**, hodnoty se berou tak, jak jsou zapsané (buňka
začínající `=` zůstane textem, vzorec se nevyhodnocuje).

**Sloupce se poznají podle záhlaví**, žádné ruční mapování se nedělá. Názvy se
porovnávají bez ohledu na velikost písmen, diakritiku a oddělovače, takže
`Nákupní cena` i `nakupni_cena` sedí stejně:

| Sloupec | Povinný | Alternativní názvy | Poznámka |
|---|---|---|---|
| `sku` | **ano** | kod, code, katalog | SKU **existující** karty |
| `dodavatel` | ano (nebo `ico`) | vendor, supplier, firma | název dodavatele |
| `ico` | ne | ič, ičo, company_id | má **přednost** před názvem |
| `kod_dodavatele` | ne | vendor_sku | |
| `nakupni_cena` | ne | purchase_price, cena, price | `1 234,50` i `1234.50` |
| `mena` | ne | currency | výchozí `CZK` |
| `dodaci_lhuta_dny` | ne | delivery_days, delivery | |
| `skladem_u_dodavatele` | ne | stock_qty, skladem, mnozstvi | |
| `dostupnost` | ne | availability | skladem / na objednávku / nedostupné / neznámé |
| `min_objednavka` | ne | min_order_qty, moq | |
| `baleni` | ne | package_qty, package | |
| `cena_plati_do` | ne | price_valid_to, valid_to | `31.12.2026` i `2026-12-31` |
| `hlavni_dodavatel` | ne | is_preferred | 1/0, ano/ne |
| `aktivni` | ne | is_active | výchozí 1 |
| `poznamka` | ne | note | |

Chybí-li ve souboru sloupec `sku`, nebo současně `dodavatel` i `ico`, import se
odmítne celý. **Sloupec, který v souboru není, se nemění.** Sloupec, který tam je
a je prázdný, hodnotu **vymaže** (výjimkou jsou měna, hlavní dodavatel a aktivní,
u nich se prázdná hodnota ignoruje).

Chování importu:

- **Identita řádku je dvojice SKU karty × dodavatel**, přesně tak, jak je omezená
  i v datech. Páruje se **jen podle SKU**, nikdy podle EAN.
- **Import nikdy nic nemaže a nikdy nezakládá karty ani dodavatele.** Neznámé SKU je
  chyba řádku („Karta zboží se SKU „X“ neexistuje (založte ji nejdřív).“), stejně tak
  neznámý dodavatel. Má-li víc dodavatelů stejný název, řádek skončí chybou s výzvou
  doplnit sloupec `ico`.
- Stejná dvojice zboží a dodavatel dvakrát v jednom souboru je chyba řádku.
- Existující nabídka se aktualizuje jen v těch polích, která se skutečně liší.
  Beze změny se řádek započítá jako **Beze změny**.
- Po ostrém importu se přepočtou prodejní ceny všech dotčených karet.

**Import je dvoufázový a platí vše, nebo nic.** Nejdřív běží **náhled** (výchozí
zaškrtnuté **Jen náhled (nic nezapisovat)**), který vypíše po řádcích stav **Nová**,
**Změna**, **Beze změny** nebo **Chyba** a u změn i konkrétní `z → na` u každého pole.
Souhrn nahoře ukazuje počty. Ostré tlačítko **Provést import** se objeví, teprve když
je náhled bez jediné chyby. Ostrý běh s chybou nezapíše **nic** a vrátí hlášku „Import
obsahuje chyby - nic nebylo zapsáno."

### 37.12.11 Objednávky u dodavatele

`Sklad → Objednávky` (stránka **Objednávky dodavatelům**) je evidence toho, co jste
u dodavatele objednali a co z toho ještě nedorazilo. Objednávka je jediným zdrojem
veličiny **na cestě** ([§ 37.12.9](#37129-skladem-rezervovano-na-ceste-u-dodavatele))
a zároveň podkladem pro příjemku. Zboží z ní naskladníte i dřív, než přijde faktura.

> [!WARNING]
> **Objednávka není účetní případ.** Dokud nepřejde vlastnictví zboží, nevzniká
> závazek ani zásoba. Objednávka proto **nezakládá žádný zápis v účetním deníku**
> a nemá žádnou kontaci. Do účetnictví (a do ocenění zásob) vstoupí až zaúčtovaná
> příjemka. Sazba DPH na řádku je čistě orientační, aby seděl součet objednávky.
> Objednávka není daňový doklad a nárok na odpočet z ní nevzniká.

#### 37.12.11.1 Životní cyklus objednávky

Objednávka prochází sedmi stavy. Ručně se přepínají jen přechody **Odeslat**,
**Potvrdit**, **Zavřít zbytek**, **Storno** a **Znovu otevřít**. Stavy *Částečně
přijato* a *Přijato* si systém nastavuje sám podle toho, kolik zboží se z objednávky
skutečně naskladnilo.

```text
   ┌─────────┐   Odeslat    ┌──────────┐   Potvrdit   ┌───────────┐
   │ Koncept │─────────────►│ Odesláno │─────────────►│ Potvrzeno │
   └────┬────┘ přidělí číslo└────┬─────┘              └─────┬─────┘
        │ Smazat        „na cestě"│                          │
        ▼                        └───────────┬──────────────┘
     (zmizí)                                 │ zaúčtování příjemky
                                             ▼
                              ┌──────────────────────────┐
                              │    Částečně přijato      │
                              └─────────────┬────────────┘
                                            │ dorazilo všechno
                                            ▼
                                      ┌───────────┐
                                      │  Přijato  │
                                      └───────────┘

   Storno - z konceptu, Odesláno, Potvrzeno     Zavřít zbytek - z Odesláno, Potvrzeno,
   a jen dokud nic nedorazilo:                  Částečně přijato, Přijato:
        ──► Stornováno                               ──► Uzavřeno
            konečný stav, zpět už ne                     ──► Znovu otevřít
```

<!-- cols: 16 22 62 -->
| Přechod | Z jakého stavu | Co se stane |
|---|---|---|
| **Odeslat** | Koncept | Přidělí **číslo řady OBJ** ([§ 37.12.11.3](#3712113-cislovani-a-pdf)), zapíše okamžik odeslání a od té chvíle se zboží počítá jako **na cestě**. Objednávka bez jediného řádku se odeslat nedá. Opakované kliknutí nic nezkazí: vrátí objednávku beze změny a **další číslo nepropálí**. |
| **Potvrdit** | Odesláno (i opakovaně u Potvrzeno) | Zapíše, co dodavatel potvrdil: volitelně jiný **termín** na hlavičce a **potvrzené množství** i termín u jednotlivých řádků. Od té chvíle se „na cestě“ počítá z potvrzeného množství, ne z objednaného. Prázdný termín stávající nepřepíše. |
| *(automaticky)* | Odesláno, Potvrzeno | **Zaúčtování příjemky** navázané na objednávku ji samo přepne na *Částečně přijato* nebo *Přijato*. **Storno příjemky posun vrátí zpět** (Přijato → Částečně přijato → Odesláno či Potvrzeno) a množství se vrátí „na cestu". |
| **Zavřít zbytek** | Odesláno, Potvrzeno, Částečně přijato, Přijato | „Zbytek už nedorazí." Nedodané množství se na každém řádku odepíše jako stornované, takže zmizí z „na cestě“ a doplnění zásob ho zase začne navrhovat k objednání. Koncept se zavírat nedá, ten se maže nebo stornuje. |
| **Storno** | Koncept, Odesláno, Potvrzeno | Zruší celou objednávku. **Odmítne se, jakmile z objednávky existuje jakýkoli příjem**, hláškou „K objednávce už existuje příjem - místo storna uzavři nedodaný zbytek („Zavřít zbytek“)“. Storno je **konečné**. |
| **Znovu otevřít** | Uzavřeno | Vrátí uzavřenou objednávku mezi živé: zruší odepsaný zbytek a stav dopočítá podle toho, kolik se reálně přijalo. **Stornovanou objednávku znovu otevřít nelze.** |
| **Smazat** | Koncept | Smaže objednávku i s řádky. Odeslanou objednávku smazat nejde, ta se stornuje nebo uzavře. |

Upravovat se dá **jen koncept**. Pokus o úpravu odeslané objednávky skončí hláškou
„Upravovat lze jen rozpracovanou (draft) objednávku. Odeslanou objednávku uprav přes
potvrzení nebo uzavření zbytku.“ a v editoru je celý formulář uzamčený.

> [!TIP]
> Do plnění objednávky se počítají **jen řádky napojené na skladovou kartu**. Řádek za
> dopravu nebo službu (bez karty) vstupuje do ceny objednávky, ale ne do „objednáno,
> přijato, zbývá“ a ani do veličiny na cestě.

#### 37.12.11.2 Hlavička a řádky

**Hlavička**: **dodavatel** (povinný, z adresáře klientů, typicky s rolí dodavatele),
**datum objednávky** (povinné), **sklad**, na který se má dodat (povinný, musí být
aktivní), **měna** (povinná), volitelně **očekávané dodání**, **kurz** (zobrazí se
jen u cizí měny a je čistě orientační, ocenění určí až příjemka nebo faktura),
**reference dodavatele** (číslo, pod kterým objednávku vede dodavatel), **poznámka**
(tiskne se do PDF) a **interní poznámka** (do PDF se netiskne).

**Řádek**: skladová karta (nepovinná, bez ní jde o dopravu či službu), vlastní
**sklad** (přebije sklad z hlavičky), **kód u dodavatele**, **popis** (povinný,
prázdný se doplní z názvu karty), **měrná jednotka** (výchozí „ks“), **objednané
množství** (povinné, větší než 0), **cena za jednotku** (nesmí být záporná),
**sazba DPH** (orientační), **očekávané dodání řádku** a poznámka.

Součty **Celkem bez DPH** a **Celkem včetně DPH** v hlavičce se počítají
z **objednaného** množství. Po potvrzení jiného množství dodavatelem se
nepřepočítávají. Řádky v tabulce i v PDF už ale ukazují potvrzené množství, takže se
hlavičkový součet a součet řádků mohou rozejít. Berte ho jako orientační hodnotu
objednávky, ne jako fakturační podklad.

#### 37.12.11.3 Číslování a PDF

Číslo objednávky má formát **`OBJ-RRRR-NNNN`**: prefix, rok z **data objednávky**
a čtyřmístné pořadové číslo. Prefix `OBJ` je výchozí a dá se firmě přenastavit stejně
jako u ostatních řad dokladů.

**Číslo se přiděluje až při odeslání**, ne při založení. Koncepty žádné číslo nemají
(v seznamu i v detailu je u nich text **Koncept**), takže si můžete připravit libovolné
množství rozpracovaných objednávek, aniž byste spálili čísla v řadě. Přidělení je
chráněné zamykacím dotazem. Souběžné odeslání dvou objednávek nemůže vygenerovat
duplicitu a při chybě se číslo nespotřebuje.

Tlačítko **PDF** vytiskne objednávku pro dodavatele (funguje i u konceptu, kde místo
čísla stojí „koncept #…“). PDF obsahuje objednatele a dodavatele s IČ a DIČ, sklad
dodání, datum objednávky, požadovaný termín, referenci dodavatele, měnu, tabulku řádků
(kód u dodavatele, položka, množství, MJ, cena/MJ, celkem, termín), oba součty,
veřejnou poznámku a podpisové řádky **Vystavil / Schválil**. Interní poznámka se do PDF
nedostane.

#### 37.12.11.4 Příjem zboží z objednávky

Tlačítko **Příjem na sklad** (na detailu objednávky ve stavu Potvrzeno nebo Částečně
přijato) otevře dialog, který nabídne řádky se zbývajícím množstvím. Po potvrzení
vznikne **rozpracovaná příjemka** s původem „Objednávka“, navázaná na objednávku
i na jednotlivé její řádky. Skladem to zatím **nehne**. Příjemku zaúčtujete standardně
ve skladových dokladech ([§ 37.12.4.1](#371241-zivotni-cyklus-dokladu)) a teprve tím se
zásoba zvýší a stav objednávky přepočítá.

**Částečné dodávky** jsou normální stav: příjemek z jedné objednávky můžete udělat
kolik chcete, každá odečte svůj díl ze zbývajícího množství.

**Nadměrná dodávka se ve výchozím stavu odmítne.** Pokus přijmout víc, než zbývá,
skončí hláškou „Množství přesahuje zbývající k příjmu z objednávky. Potvrď nadměrnou
dodávku, nebo množství uprav.“ s výpisem dotčených řádků (požadováno, zbývá). Teprve
když v dialogu zaškrtnete **Povolit nadměrné dodání** (zaškrtávátko se objeví, až když
nějaký řádek limit překročí), příjem projde a dotčené řádky objednávky dostanou
natrvalo odznak **Nadměrné dodání**. Objednané množství se přitom nikdy samo nezvyšuje,
v objednávce zůstává to, co jste objednali.

##### Cena je zatím jen odhad

Pořizovací cenu na příjemce systém určuje v tomto pořadí:

1. **Z řádku přijaté faktury** navázaného na řádek objednávky (jednotková cena =
   částka řádku bez DPH ÷ množství). Cena je pak skutečná. Neodpočitatelná DPH
   (neplátce k DUZP faktury, faktura bez nároku, poměrný nárok, samovyměřená daň
   identifikované osoby) je součástí pořizovací ceny stejně jako v zaúčtování faktury.
2. **Odhad z objednávky**: cena za jednotku z objednávky přepočtená kurzem
   z hlavičky. Řádek dostane v dialogu i na dokladu příznak **Odhad** a nahoře svítí
   varování „Cena je odhad z objednávky - po doručení faktury přeceňte.“
3. **Ručně přepsaná cena** v dialogu má přednost před obojím.

> [!WARNING]
> Odhadnutá cena **vstupuje rovnou do váženého klouzavého průměru** karty
> ([§ 37.12.3](#37123-ocenovani-zasob)) a tím i do ocenění všech následujících výdejů.
> U účetního FIFO tvoří cenu vrstvy příjemky a tím nákladů výdejů, které z ní
> vydáte.
> Není to jen kosmetický údaj, dokud ji neopravíte, má karta špatnou průměrnou cenu.
>
> **Po doručení faktury cenu ověřte.** V konceptu příjemky můžete cenu před
> zaúčtováním přepsat. U způsobu A se zapnutou volbou **Nevyfakturované dodávky
> a zásoby na cestě** otevřete na faktuře **Párování se zaúčtovanými příjemkami**.
> U příjemky dostupné k párování zkontrolujte rozpis rozdílu mezi zásoby
> a náklady. I při zamčeném příjmu můžete rozdíl vypořádat v otevřeném období
> podle postupu **Oprava ceny příjemky po zamčení a pozdní doprava**.
>
> Pokud je potřeba opravit samotný příjem a doklad lze **stornovat**,
> přijměte po stornu zboží znovu se správnou cenou. Storno je hodnotově neutrální
> a množství se navíc vrátí „na cestu“, takže se objednávka rozpadne zpátky do
> částečně přijatého stavu a příjem jde zopakovat.
>
> U účetního FIFO storno příjemky nejde, jakmile byla část zásoby z její vrstvy
> vydána. Nejdřív opravte navazující výdeje.

#### 37.12.11.5 Seznam objednávek

Sloupce: **Číslo**, **Datum**, **Dodavatel**, **Sklad**, **Očekáváno**, **Objednáno**,
**Přijato**, **Zbývá**, **Celkem bez DPH** a **Stav**. Filtry: fulltext, **stav**
(volba *Otevřené* zahrne koncepty, odeslané, potvrzené i částečně přijaté), sklad,
rozsah data objednávky a „očekáváno do“. Sloupce i hustotu řádků nastavíte stejně
jako u ostatních přehledů.

Na detailu objednávky je pod řádky sekce **Vzniklé příjemky** s prokliky na
jednotlivé skladové doklady.

#### 37.12.11.6 Oprávnění

Čtení seznamu, detailu i PDF stačí běžné skladové oprávnění. Všechny zápisové akce
(založit, upravit, odeslat, potvrdit, zavřít, stornovat, znovu otevřít, smazat,
vytvořit příjemku i hromadné objednání) vyžadují samostatné oprávnění k zápisu
objednávek (kód `stock.orders.write`). Role „skladník“ s právem na skladové doklady
tedy objednávat nemůže, dokud jí právo nepřidáte. **Uživatelé klientského portálu se
k objednávkám nedostanou vůbec**, ani ke čtení, ani když mají skladové právo.

### 37.12.12 Doplnění zásob: co objednat

Doplnění zásob odpovídá na otázku „co a kolik mám doobjednat?". Nejde jen o seznam
karet pod minimem. Z návrhu se odečítá i to, co už je **na cestě**, a přičítá to, co
je **rezervované**.

#### 37.12.12.1 Jak se navržené množství počítá

Postupně, pro každou **aktivní** kartu, která má vyplněnou **minimální zásobu**:

```text
  1) cílová hladina  = minimální zásoba × koeficient      (výchozí koeficient 1,0)
  2) schodek         = cílová hladina − skladem + rezervováno − na cestě
  3) je-li schodek ≤ 0 → kartu nenavrhovat vůbec
  4) zaokrouhlit schodek NAHORU na celá balení hlavního dodavatele
  5) výsledek zvednout aspoň na minimální odběr hlavního dodavatele
```

- **Rezervované se přičítá.** Ty kusy sice fyzicky máte, ale už jsou slíbené někomu
  jinému, takže na doplnění minima nestačí.
- **Na cestě se odečítá.** Bez toho odečtu byste objednali podruhé to, co už je
  objednané.
- **Balení a minimální odběr** se berou z nabídky **hlavního dodavatele**
  ([§ 37.12.10](#371210-nabidky-dodavatelu-u-dodavatele)). Nemá-li karta nabídku, návrh
  zůstane v holém schodku, bez zaokrouhlení.
- Hlavního dodavatele vybírá pořadí **označený jako hlavní → nejnižší nákupní cena →
  nejstarší nabídka**. Ručně označený hlavní dodavatel tedy porazí i levnějšího.

Vedle navrženého množství se u karty ukáže i **schodek** (surové číslo před
zaokrouhlením), aby bylo vidět, kolik z návrhu přidalo balení a minimální odběr.

**Karta bez vyplněné minimální zásoby se nikdy nenavrhne**, stejně jako neaktivní
karta. Zboží, které nakupujete až na zakázku, tímto modulem neobjednáváte. Nastavte
mu minimum, nebo objednávejte ručně ([§ 37.12.11](#371211-objednavky-u-dodavatele)).

#### 37.12.12.2 Příklad

Karta *KAB-230* má minimální zásobu **50 ks**, skladem je **12 ks**, z toho **5 ks**
drží nevydaná faktura, a **20 ks** je na cestě z otevřené objednávky. Hlavní dodavatel
prodává po **balení 24 ks** a jeho minimální odběr je **10 ks**:

| Krok | Výpočet | Výsledek |
|---|---|--:|
| Cílová hladina | 50 × 1,0 | 50 ks |
| Schodek | 50 − 12 + 5 − 20 | **23 ks** |
| Zaokrouhlení na balení | strop(23 ÷ 24) × 24 | 24 ks |
| Minimální odběr | max(24; 10) | **24 ks** |

Návrh tedy zní **objednat 24 ks**, přestože „chybí do minima“ je na první pohled
38 ks (50 − 12). Kdyby se „na cestě“ neodečítalo, návrh by zněl 48 ks a po dodání
obou objednávek by na skladě leželo o 24 ks víc, než je potřeba.

#### 37.12.12.3 Kde návrh najdete

Tlačítko **Doplnění zásob** je v hlavičce seznamu objednávek
([§ 37.12.11.5](#3712115-seznam-objednavek)). Obrazovka **Doplnění zásob** počítá návrh
podle [§ 37.12.12.1](#3712121-jak-se-navrzene-mnozstvi-pocita) a ukazuje u každé karty
sklad, rezervace, zboží na cestě, minimum, navržené množství, hlavního dodavatele
a odhad ceny. Filtrovat jde podle skladu, **Jen pod minimem** a **Koeficientu**
(násobek minimální zásoby, na který se doobjednává). Zaškrtnuté řádky pak tlačítkem
**Vytvořit objednávky** hromadně založíte: vznikne jedna objednávka na dodavatele,
vždy jako koncept, a karty bez dodavatele nebo množství se vypíšou jako přeskočené.
Objednáváte-li v systému dodavatele, stáhněte návrh tlačítkem **Export XLSX**: obsahuje
všechny karty podle zvolených filtrů i s kódem dodavatele, také karty bez dodavatele.
Množství přepsaná na obrazovce se do souboru nepřenášejí. Odeslat objednávku (a tím pustit zboží „na cestu“) můžete až na jejím detailu.
Stejný výpočet je dostupný i přes [REST API](103_API.md) a
[MCP server](105_MCP_server.md).

### 37.12.13 Vychystání, expedice a vratky

Stránka `Sklad → Vychystání a expedice` vede fyzický tok zboží odděleně od fakturace.
Vychystávací úlohu lze založit z konceptu výdejky. Převzetím se koncept atomicky
uzamkne pro tuto úlohu, takže jej už nelze samostatně upravit, smazat ani zaúčtovat
a zásoba se nevydá dvakrát. Pro prodejní objednávku zvolte příslušný zdroj
a identifikátor (UUID) objednávky, nebo otevřete vychystání přímo z jejího detailu.

Na mobilní obrazovce skladník skenuje **SKU nebo EAN** u úloh založených z výdejky
i z prodejní objednávky. Každý sken nese vlastní
identifikátor operace, takže opakování stejného požadavku po výpadku nepřidá další
kus. Cizí kód a množství nad požadovaný počet systém odmítne. Oprávněná odchylka
vyžaduje samostatné právo a uvedený důvod.

Z vychystaného množství vzniká jedna nebo více zásilek. Každá má vlastního
dopravce, tracking a vlastní položky. Expedice zásilky vytvoří a zaúčtuje právě
jednu výdejku přes běžnou skladovou knihu. Částečná expedice ponechá zbytek úlohy
otevřený a neodeslané množství dál alokované.

U sledovaných karet před zabalením vyberte konkrétní sériová čísla nebo množství
ze šarží a jejich skutečné lokace. Vratka nabídne jen jednotky z dané zásilky po
odečtení předchozích vratek. Při změně cílového skladu vyberte jeho lokaci znovu.

Vratka se vždy váže na konkrétní expedovanou zásilku a nesmí překročit její
historicky odeslané množství. U každé vratky se zvolí jeden výsledek:

- **Vrátit do prodeje** vytvoří příjemku do aktivního prodejného skladu.
- **Karanténa** vytvoří příjemku do aktivního skladu označeného jako neprodejný.
- **Vyřadit** uloží historickou dispozici bez příjmu zásoby.

Příjem vratky nepřipisuje peníze, nevytváří dobropis a nemění úhradu faktury.
Pokud fyzický tok faktury spravuje objednávka nebo vychystání, její vystavení ani
následný dobropis nevytvoří další automatický skladový pohyb. Fyzickou vratku
zaznamenejte u zásilky. Běžné faktury mimo tento tok používají dosavadní nastavení
automatického výdeje a vratky. Snapshot komponent, sledovaných jednotek, šarží
a sériových čísel zůstává u expedované zásilky a vratky, takže pozdější změna karty
nebo složení setu historii nepřepíše. Oprava kódu nebo data spotřeby šarže
([§ 37.12.6](#37126-sklady-vice-skladu)) přepíše jen rozpracovanou zásilku a otevřenou
úlohu vychystání; vratka k expedované zásilce vybírá šarži podle původního snapshotu
zásilky.

Právo **Vychystání a expedice** dovoluje skenovat, balit, expedovat a přijímat
vratky. Právo **Odchylky při vychystání** navíc dovoluje potvrdit výslovně zdůvodněnou
odchylku. Běžné čtení stránky vyžaduje skladové oprávnění.

### 37.12.14 Prodejní objednávky a tvrdé rezervace

Stránka `Prodej → Prodejní objednávky` odděluje obchodní stav, platební stav a stav
expedice. Koncept lze měnit, částky řádků a součet se přepočítávají hned při úpravě.
Potvrzení uloží neměnný snapshot odběratele, cen, slev, měny, kurzu, režimu cen s DPH
a skladových komponent a potom atomicky rezervuje dostupné množství na konkrétním skladu. Politika **Vše, nebo nic** potvrzení při
nedostatku odmítne. Politika **Povolit částečnou rezervaci** rezervuje dostupnou část
a objednávku zařadí do fronty nedostatků. Neuložené změny konceptu se při potvrzení
nejdřív uloží.

Po doplnění skladu použijte na detailu objednávky **Rezervovat zbývající množství**.
Akce přidá pouze dosud chybějící rezervaci. Existující vychystání rozšíří o nové
množství a zachová již odeslané zásilky, zbývající kusy lze odeslat další zásilkou.

Rezervace je tvrdá: další objednávka ani samostatná vychystávací úloha nemůže stejné
množství použít. Sklad musí být aktivní a prodejný. Částečná expedice spotřebuje jen
odeslané množství a zbytek zůstane rezervovaný pro další zásilku. Zrušení nebo
vypršení platnosti uvolní pouze dosud nespotřebovaný zbytek. Hromadné uvolnění
prošlých rezervací běží jako trvalá úloha a obrazovka ukazuje skutečný počet
zpracovaných objednávek.

Když odběratel část objednávky odřekne dřív, než se vychystá, použijte pod tabulkou
řádků u potvrzené objednávky akci **Uvolnit z rezervace**. Zadáte množství nejvýše do
výše rezervovaného a dosud nevydaného zbytku řádku. Řádek ani snapshot objednávky se
nemění, uvolněné množství se jen vede zvlášť. Částka řádku a součet na detailu objednávky
uvolněné kusy nepočítají, původní částka řádku zůstává přeškrtnutá. Uvolněné množství
přestane být rezervované (zvýší volnou zásobu i množství k prodeji v e-shopu),
**Rezervovat zbývající množství** ho znovu
nerezervuje a faktura z objednávky ho nezahrne: řádek bez zbývajícího množství na
faktuře chybí a když jsou uvolněné všechny řádky, faktura nevznikne. Když jsou uvolněná
celá objednaná množství všech řádků, stav expedice se vrátí na **Bez rezervace**. Zbývá-li
na některém řádku dosud nerezervovaný nedostatek, objednávka zůstane ve frontě nedostatků
a zbytek jde dorezervovat akcí **Rezervovat zbývající množství**. Uvolnit lze jen řádek
s jednou skladovou položkou (ne sadu), a to dokud k objednávce neexistuje faktura a dokud
nezačalo vychystání. Po zahájení vychystání už rezervaci uvolnit nelze. Opakované
odeslání se stejným klíčem nic neuvolní dvakrát.

Akce **Vytvořit fakturu** založí jeden koncept vydané faktury a zachová režim
**Ceny obsahují DPH**. Opakování akce vrátí stejný doklad. Faktura se automaticky
nevystaví a běžná fakturace nezískává žádný nový povinný krok. Platební stav lze
měnit nezávisle a sám o sobě nemění sklad.

Vratka rozlišuje peněžní řešení, například dobropis nebo refundaci, od fyzického
návratu zboží. Naskladnění vráceného zboží se provádí přes zásilku a skladový
protidoklad. Peněžní vypořádání tento pohyb samo nespouští.

Tlačítko **PDF** na detailu objednávky stáhne objednávku k tisku nebo k odeslání
odběrateli: dodavatel, odběratel, řádky s množstvím, cenami a sazbou DPH a součty.
Množství uvolněné z rezervace se v PDF nepočítá. Stav objednávky je v záhlaví.
Objednávka není daňový doklad.

### 37.12.15 Intrastat export pro InstatEvo

Pro podání od **1. 1. 2026** se používá aplikace Celní správy **InstatEvo**, která
nahradila InstatDesk a InstatOnline. MyÚčto hlášení samo nepodává. Připraví CSV
v oficiální dvacetisloupcové struktuře pro import do InstatEvo a před stažením
zkontroluje zdrojové doklady i povinné údaje. Postup je v
[§ 37.10](#3710-krok-za-krokem-intrastat).

Kódy vybírejte podle platných číselníků a skutečné povahy vykazovaných obchodů.
Výchozí hodnoty jsou pomůcka, nikoli náhrada za toto posouzení. Systém odmítne kódy,
které nejsou v aktuálním číselníku podporovaném exportem. Statistický znak je číselný
a jeho vazbu na KN8 následně ověří InstatEvo.

Export podporuje standardní věty `ST` a běžný prodej nebo nákup s kódem transakce
`11`, případně přímý obchod se soukromým spotřebitelem s kódem `12`. Vratky,
zpracování, finanční leasing, malé zásilky a další zvláštní pohyby vyžadují odlišná
pravidla pro hodnotu či obsah věty a do tohoto exportu zatím nevstupují. U odeslání
s kódem transakce `12` systém při chybějícím DIČ spotřebitele použije oficiální
zástupný identifikátor `QV123`.

Náhled zobrazí počet řádků, chyby, upozornění, celkovou čistou hmotnost a pro každý
řádek zdrojový doklad, partnera, KN8, zemi původu, hmotnost, doplňkové množství
a fakturovanou hodnotu. Upozornění, například zkrácení dlouhého popisu, stažení
neblokují. Tlačítko **Stáhnout CSV pro InstatEvo** se zpřístupní jen u náhledu bez
chyb.

Export zahrnuje jen **zaúčtované přeshraniční pohyby zboží uvnitř EU**, které jsou
navázané na řádek faktury. Tuzemské pohyby, pohyby vůči zemím mimo EU, rozpracované
doklady a stornované pohyby včetně jejich protidokladů se nevykazují. Převod mezi
vlastními sklady do exportu nevstupuje.

Stát fyzického odeslání nebo určení se přebírá ze země partnera uložené na faktuře.
Náhled na tento předpoklad upozorní. U trojstranného obchodu, kdy se stát partnera
liší od skutečného státu pohybu zboží, je potřeba řádek zkontrolovat v InstatEvo.
Samostatný stát fyzického pohybu se na skladovém dokladu zatím neeviduje.

Fakturovaná hodnota se vykazuje v **CZK**. U faktury v cizí měně proto musí být uložen
kurz do CZK. Hodnota řádku se poměrně přepočítá podle množství konkrétního skladového
pohybu. Fakturační řádky nemají samostatné označení, které by spolehlivě odlišilo
dopravu a jiné vedlejší výdaje od samostatně prodané služby. Export proto automaticky
započítá jen rozpoznané skladové zboží. Pokud faktura obsahuje jakýkoli nenulový řádek
nenavázané služby, dopravy, slevy nebo jiné položky, náhled zobrazí blokující chybu,
i když se víc takových řádků hodnotově navzájem vyruší. Jejich hodnotu do CSV nepřičte.
Takový doklad nelze automaticky exportovat, dokud není fakturovaná hodnota zboží
jednoznačně určitelná. Výkaz je potřeba připravit nebo opravit ručně v InstatEvo.

Pro vytvoření úplného řádku musí být k dispozici zejména:

- platné DIČ vykazující firmy a země jejího sídla,
- země partnera a u odeslání také jeho platné DIČ, případně u transakce `12`
  zástupný identifikátor `QV123` doplněný systémem,
- vazba skladového pohybu na příslušný řádek faktury, jeho množství a hodnotu,
- na skladové kartě platný KN8, země původu a kladná čistá hmotnost,
- u KN8 s doplňkovou jednotkou také její kód a kladný množstevní koeficient,
- měna faktury a u cizí měny kurz do CZK.

Kód KN8 náhled ověří proti **kombinované nomenklatuře roku referenčního období**.
Aplikace obsahuje platné osmimístné kódy pro roky 2026 a 2027 převzaté z prováděcích
nařízení Komise, kterými se mění příloha I nařízení Rady (EHS) č. 2658/87. Kód, který
v nomenklatuře daného roku není, je blokující chyba. Na kartě ho opravte podle nového
sazebníku, například když roční změna KN původní podpoložku rozdělila. Najetím na kód
v tabulce náhledu se zobrazí jeho popis z nomenklatury. Pro rok, jehož nomenklaturu
aplikace zatím nemá, náhled jen upozorní, že kódy ověřil formálně.

#### 37.12.15.1 Práh pro vykazování a zjednodušené hlášení

Část **Práh pro vykazování** na stránce `Sklad → Intrastat export` ukazuje pro rok
zvoleného období zvlášť odeslání a přijetí:

- hodnotu zboží od začátku roku a za předchozí rok,
- práh pro vykazování (15 000 000 Kč za směr a kalendářní rok),
- stav povinnosti: pod prahem, povinnost od měsíce, ve kterém kumulovaná hodnota prahu
  dosáhla, nebo povinnost po celý rok, protože práh byl dosažen už v předchozím roce,
- zda lze podat zjednodušené hlášení.

Součet vychází ze stejných pohybů a stejné fakturované hodnoty jako výkaz, tedy jen ze
zaúčtovaných skladových pohybů navázaných na fakturu s partnerem v jiném státě EU.
Zboží, které neprochází skladem, do součtu nevstupuje. Pokud ho s partnery v EU také
obchodujete, posuďte práh včetně něj. Řádky bez státu partnera, kurzu nebo hodnoty
se nezapočítají a stránka na ně upozorní.

Pravidla podle nařízení vlády č. 333/2021 Sb.:

- Povinnost vzniká od referenčního období, ve kterém hodnota zboží v daném směru od
  začátku roku dosáhla prahu. Pohyby z dřívějších měsíců se nevykazují. Náhled za
  takové dřívější období na to upozorní.
- Povinnost trvá nejméně celý následující kalendářní rok.
- Zjednodušené hlášení lze podat, pokud hodnota zboží v daném směru nepřesáhla
  30 000 000 Kč a firma nevyvezla ani nedovezla zboží ze seznamu ČSÚ ZJEDVYK. Seznam se
  mění k 1. 1., aplikace obsahuje jeho stav pro roky 2022 až 2027. U povinnosti po
  celý rok se posuzuje předchozí rok, u povinnosti vzniklé v průběhu roku běžný rok.
- Zjednodušené hlášení se podává jednou ročně do termínu výkazu za leden, nebo za
  měsíc, ve kterém byl práh dosažen. Přestanou-li podmínky platit, vykazují se úplné
  údaje od toho měsíce. Stránka tento měsíc ukáže.

Zjednodušené hlášení s typem věty `ZH` se podává přímo v InstatEvo. CSV export ho
neobsahuje, protože struktura CSV Celní správy je určená pro řádky se zbožím. Dokud
zjednodušené hlášení platí, náhled za dotčené období upozorní, že výkaz neposíláte.

Změna období, směru nebo některého kódu zruší předchozí náhled. Před každým stažením
proto vytvořte nový náhled a zkontrolujte, že odpovídá aktuálním parametrům.

### 37.12.16 Omezení a tipy

- U způsobu B můžete ve výkazu zapnout **Průběžné ocenění zásob**. U způsobu A
  vychází výkazy přímo z průběžných zápisů v deníku.
- Záporný stav zásob **nejde nijak povolit**. Nedostatek se musí vždy vyřešit
  příjmem nebo inventurou dřív, než doklad, který ho způsobuje, půjde zaúčtovat.
- Dlouhá historie pohybů se zpracovává po dávkách. Příprava inventur a ocenění
  vyžadují běžící plánovač s úlohou `cron-catalog-worker` (viz
  [Po instalaci](05_Po_instalaci.md)).
- Příjem výrobku se účtuje na **MD 123 / D 583** v A průběžně, v B jako
  součást konečného stavu. Rozpuštění na začátku roku závisí na způsobu nového období.
- K opravě zaúčtovaného pohybu použijte **storno** (protidoklad). Pro opravy
  ocenění slouží zvlášť oprava ceny nebo vedlejších nákladů. Opakované kliknutí na **Zaúčtovat** u už zaúčtovaného
  dokladu ale chybu nehlásí (je to bezpečné proti dvojkliku).
- Zobrazení karty v e-shopu je nezávislé na jejím skladovém typu, řídí ho samostatný
  příznak **Exportovat do e-shopu** ([§ 37.12.2.5](#371225-vazba-na-e-shopovou-kartu)).

#### 37.12.16.1 Co objednávky ještě neumí

Přes [Flow dokladů](127_Flow_dokladu.md) lze v řízeném oběhu propojit koncept přijaté faktury s řádky objednávky a zkontrolovat množství, příjem i cenu. Pro víceúrovňové schválení zvolte v uloženém konceptu **Uložit a předat do řízeného nákupu**. Předpokladem je zapnutý řízený nákup a práva k zápisu objednávek a přijatých faktur. Podrobný postup najdete v § 127.14.

<!-- cols: 34 66 -->
| Chybí | Náhradní řešení |
|---|---|
| **Účetní zápis z objednávky** | Do deníku vstoupí až příslušné účetní doklady. Schválení objednávky slouží k rezervaci rozpočtu a plánování výdajů. |
| **Odeslání objednávky e-mailem** | Tlačítko **Odeslat** znamená „označ za odeslanou“, ne „odešli“. PDF stáhněte a pošlete dodavateli sami. |
| **Automatické přecenění příjemky po doručení faktury** | Cenu v konceptu opravte před zaúčtováním. U způsobu A ověřte možnost vypořádat rozdíl při párování příjemky s fakturou ([§ 37.12.11.4](#3712114-prijem-zbozi-z-objednavky)). |
| **Dropshipping**, objednávání zboží až na zakázku | Doplnění zásob pracuje jen s kartami, které mají **minimální zásobu**. Zboží na objednávku objednávejte ručně. Cenotvorbu pro dropshipping popisuje [kapitola E-shop](38_Eshop.md#381192-dropshipping-zbozi-bez-skladu). |
| **Schvalovací workflow objednávky** | PDF má podpisové pole „Schválil“, ale žádný schvalovací krok v aplikaci není. |
| **Hromadné akce nad existujícími objednávkami** | Hromadně jde jen zakládat (z návrhu doplnění zásob). Odeslat, uzavřít nebo stornovat se musí po jedné. |

> [!TIP]
> Skladovou kartu nemusíte mít vždy založenou dopředu. V průvodci **naskladněním
> z přijaté faktury** ([§ 37.4.2](#374-krok-za-krokem-naskladnit-zbozi)) ji jde
> založit rovnou z popisu řádku faktury, bez nutnosti přecházet napřed na skladové
> karty. A naopak, kartu si můžete založit dlouho předtím, než cokoli koupíte, jen
> s nabídkami dodavatelů, a teprve podle nich se rozhodnout, jestli a od koho
> objednáte.

## 37.13 Související kapitoly

- [E-shop](38_Eshop.md): číselníky, cenotvorba, dodavatelé zboží, balení a integrace.
- [Shoptet](39_Shoptet.md): objednávky a feed zásob pro Shoptet.
- [Vydané faktury](14_Faktury.md) a [Editor faktury](15_Faktura_editor.md): řádky
  napojené na skladovou kartu.
- [Přijaté faktury](23_Prijate_faktury.md): naskladnění z přijaté faktury.
- [Uzávěrka](72_Uzaverka.md): konečný a počáteční stav zásob.
- [Nastavení](96_Nastaveni.md): uložené filtry a předvolby zobrazení.
- [REST API](103_API.md) a [MCP server](105_MCP_server.md): množstevní veličiny
  a doplnění zásob.
- [Po instalaci](05_Po_instalaci.md): plánovač a úlohy na pozadí.
