# 32. Pokladna

> Návod, jak vést hotovost v MyÚčtu: založit pokladnu, vystavit příjmový (PPD)
> a výdajový (VPD) pokladní doklad, uhradit z pokladny fakturu, opravit chybu
> stornem a vytisknout pokladní knihu. Pro účetní a každého, kdo za firmu
> pracuje s hotovostí. Pokladna je dostupná v podvojném účetnictví i v daňové evidenci.

Pokladnu najdete v menu `Peníze → Pokladna` (hned za položkou Bankovní účty). V podvojném účetnictví se každý doklad promítá do [Účetního deníku](52_Ucetni_denik.md) na účet 211. V daňové evidenci běží pokladna bez účetního deníku (kasová báze).

> [!TIP]
> V podvojném účetnictví může být pokladna vedena v **CZK, EUR, USD nebo GBP**. Valutová pokladna eviduje cizí částku i její korunový ekvivalent a nese cizoměnovou stopu pro závěrkové přecenění. V režimu daňové evidence zůstává pokladna korunová, protože tento režim nemá účetní deník ani analytiky 211.

## Rychlý prodej na telefonu nebo tabletu

V menu **Peníze → Prodejní pokladna** otevřete dotykové rozhraní na adrese `/pos` své instance. Pokladna použije aktuální firmu a účet MyÚčta. Potřebujete práva k vytvoření, vystavení a úhradě faktury. Pokud firma eviduje tržby, potřebujete také právo **Přijmout tržbu**.

Pokladna otevřená bez přihlášení nabídne přihlášení účtem MyÚčta a pak se vrátí rovnou do prodeje. Pokud instalace umožňuje přihlašování přístupovým klíčem, můžete použít otisk, obličej nebo ověření zařízení. **Zamknout** se nabízí pro relaci s přístupovým klíčem. **Vyměnit obsluhu** ukončí aktuální relaci a otevře přihlášení další osoby. Rozpracované košíky zůstávají pod původní obsluhou.

V **Nastavení EET → Pokladní zařízení** použijte u svého zařízení **Otevřít prodejní pokladnu**. Odkaz obsahuje firmu a zařízení. Uložte si ho jako záložku na konkrétním tabletu nebo telefonu. Použité zařízení vidíte v záhlaví. Při otevření obecné adresy `/pos` se použije volba uložená pro firmu v tomto prohlížeči nebo výchozí zařízení EET. Jediné dostupné zařízení může pokladna zvolit automaticky. Zařízení, spojenou účetní pokladnu a výměnu obsluhy najdete pod ozubeným kolem **Nastavení pokladny**. Tam lze zapnout i režim celé obrazovky, pokud ho prohlížeč podporuje.

V úpravě zařízení zvolte **Předvolbu pokladny**. **Rychlý prodej** otevře kalkulačku, **Maloobchod** katalog a čtečku, **Gastro** přehled stolů a **Kuchyně** čekající bony s tiskem a označením k výdeji. **Běžné nastavení** otevře naposledy použitý pohled v prohlížeči. Předvolbu uložte samostatně pro každý tablet nebo stanici. Prodejní sklad se přiřazuje zvlášť, takže ho lze použít i v gastru. Oprávnění obsluhy se řídí jejím účtem. Kuchyňská stanice používá oprávnění **Kuchyňské objednávky** a otevírá se tlačítkem **Otevřít kuchyň**. Jako výchozí pro EET zvolte prodejní zařízení. Chcete-li výchozí zařízení změnit na kuchyň, nejdřív nastavte jiné zařízení jako výchozí. Před přepnutím do kuchyně uzavřete pokladní směnu a dokončete rozpracované platby a storna na terminálu.

1. Pro běžný prodej načtěte kód čtečkou nastavenou jako klávesnice s potvrzením klávesou Enter. Kód můžete také zapsat do pole **Načtěte nebo zadejte kód** nebo položku vyhledat v **Katalogu**. Opakované načtení stejného produktu zvýší množství. Podle nastavení firmy katalog nabídne kategorie skladových karet nebo kategorie vyplněné na ceníkových položkách v poli **Kategorie v pokladně**. Hvězdičkou u položky ji zařadíte mezi oblíbené pro svůj účet a tuto firmu. Hvězdička ve vyhledávací liště ukáže jen oblíbené.
2. Pro prodej bez katalogové položky zvolte **Částka**, zadejte cenu včetně DPH nebo ji sečtěte na kalkulačce a u plátce zkontrolujte sazbu DPH. Popis přidáte ikonou tužky. Stiskněte **Přidat do účtu**. V účtu upravíte množství nebo prodej odložíte. U plátce nad 10 000 Kč vyberte odběratele pro fakturu nebo potvrďte tuzemský prodej spotřebiteli.
3. Zvolte **Hotovost**, **Karta** nebo **Další způsoby platby**. Při hotovosti lze vybrat **Přesně**, nabízenou bankovku nebo zadat přijatou částku a zkontrolovat částku k vrácení. Korunovou účetní pokladnu převezme prodej z přiřazeného zařízení. U zařízení bez přiřazení lze pokladnu nastavit pod ozubeným kolem. Kartu potvrďte až po schválení na externím terminálu. U QR platby můžete obnovit stav a zkontrolovat, jestli se pohyb z banky už spároval. Potvrzením spárované platby použije pokladna existující bankovní úhradu. Při ručním potvrzení pokladna dál čeká na bankovní párování.
4. Výsledek otevřete jako PDF pro tisk nebo použijte odkaz pro zákazníka, pokud je ve firmě povolený. Stav evidence tržby se řídí [nastavením EET](121_EET.md).
5. Pokud se výsledek platby nepodaří ověřit, použijte **Zkusit znovu** u rozpracovaného prodeje. Je-li platba uložená a doklad čeká na dořešení, nejprve odstraňte uvedenou příčinu a zvolte **Dokončit doklad**.

### Prodej spotřebiteli nad 10 000 Kč bez osobních údajů

Zákazník si na prodejně kupuje stůl za 30 000 Kč pro soukromou potřebu. Pokud prodáváte jako český plátce DPH, postupujte v **Prodejní pokladně** takto.

1. Vyberte zboží z katalogu nebo pojmenujte ručně zadanou položku, například **Dubový stůl**. Zkontrolujte cenu a sazbu DPH.
2. Bez výběru odběratele zaškrtněte **Tuzemský prodej spotřebiteli bez údajů odběratele**. Po změně košíku prodej znovu potvrďte. Při nákupu pro podnikání vyberte odběratele a vystavte fakturu.
3. Přijměte celou úhradu hotově nebo kartou na terminálu. Doklad o zakoupení vytiskněte nebo zákazníkovi nabídněte odkaz na účtenku. Při vrácení zboží otevřete původní prodej v **Účtenkách** a zadejte vratku.

Na dokladu jsou údaje prodávajícího, datum nákupu, položky, ceny a rekapitulace DPH. Při sazbě 21 % činí základ 24 793,39 Kč a daň 5 206,61 Kč. Prodej se vykáže souhrnně v A.5 kontrolního hlášení. EET se řídí nastavením firmy. V seznamu vydaných faktur najdete prodej pod označením **Doklad o zakoupení**. ISDOC se k němu nevytváří.

Volba je dostupná při připojení k internetu pro běžný tuzemský prodej v Kč se základní nebo sníženou sazbou DPH. Platbu nelze rozdělit ani použít QR, poukaz nebo účet stolu v režimu Gastro. Prodeje do 10 000 Kč včetně dál vyřídíte bez této volby.

### Hotovostní prodej při výpadku připojení

V **Nastavení pokladny** zapněte volbu **Umožnit hotovost při výpadku na tomto zařízení**. Volba je dostupná u zařízení s přiřazenou aktivní korunovou pokladnou. V již otevřené pokladně s platným přihlášením lze při výpadku vyplnit částku, přijmout hotovost a zvolit **Uložit přijatou hotovost**. Pokladna si oprávnění k offline hotovosti průběžně obnovuje při připojení. Bez spojení platí až 24 hodin od posledního ověření. Pokladna uloží čas prodeje, zařízení, přijatou částku a položky do prohlížeče. V otevřeném okně můžete při výpadku znovu načíst kód, který pokladna úspěšně ověřila v posledních 30 minutách na stejném zařízení. U ostatních kódů použijte ruční částku.

Odeslání začne po obnovení připojení. Stav a případnou chybu najdete pod **K odeslání**. Po chybě použijte **Odeslat prodeje**, přijatou hotovost znovu nevybírejte. Prodeje se odešlou ve stejném pořadí, pokaždé pod původním identifikátorem. Účtenka vznikne po odeslání a bude dostupná v historii. Při odeslání prodeje po půlnoci se na dokladu zachová datum plnění podle původního času přijetí hotovosti. Výměnu obsluhy a uzávěrku směny proveďte po vyprázdnění místní fronty.

### Pokladní směna

V **Nastavení pokladny → Pokladní směna** spočítejte počáteční hotovost a zvolte **Otevřít směnu**. Do průběžného souhrnu vstupují hotovostní příjmy, výdaje a vratky zaúčtované do stejné pokladny během směny. Převody mezi bankou a pokladnou zadáte jako **Převod z banky** nebo **Odvod do banky**.

Při uzávěrce zadejte skutečně spočítanou hotovost a u rozdílu doplňte důvod. Uzávěrka uloží původní očekávaný a spočítaný stav. Pokud je po uzavření zaúčtována platba přijatá ještě za této směny, objeví se v přehledu pozdě zaznamenaných pohybů.

### Platba kartou a dělená úhrada

U pokladen s připojením Comgate zobrazí **Karta** možnost **Odeslat částku na terminál Comgate**. Po zahájení platby ověřte její stav v pokladně. Pokud terminál výsledek nevrátí, ověřte původní transakci na terminálu a použijte její kód. Pokladna druhou platbu při ověřování nezahájí. Při ověření v jiný den opište datum a čas z potvrzení terminálu. Pokladna použije původní den prodeje. Správce instance nastaví přístup v soukromém `cfg.local.php` pod `pos.terminals`. Klíčem je ID firmy a pod ním ID příslušného pokladního zařízení EET. U zařízení se uloží hodnoty `login` a `secret` vydané poskytovatelem.

U platby **Hotovost** můžete zvolit **Rozdělit**, vyplnit karetní část a po jejím přijetí na externím terminálu přijmout zbývající hotovost. Účtenka ukáže obě části a do účetní pokladny vstoupí hotovostní část. Pokud potřebujete vrátit dělenou platbu, vyřešte vratku v účetnictví podle obou původních úhrad.

### Prodej zboží podle hmotnosti

V **Nastavení pokladny → Vážené čárové kódy** přiřaďte dvoumístnou předponu a čtyřmístné PLU z váhy ke kódu skladové karty. Karta musí být aktivní, skladovaná v **kg** nebo **g** a bez sledování šarží nebo sériových čísel. Nastavení je společné pro prodejní zařízení dané firmy. U nových interních etiket používejte předponu **28**. Předponu **29** lze nastavit pro existující národní etikety. [GS1 Czech Republic k interním a národním etiketám](https://www.gs1cz.org/media/info-859/clanek/budoucnost-znaceni-zbozi-s-promennou-hmotnosti/)

Pokladna čte třináctimístnou etiketu v pořadí **předpona, PLU, vnitřní kontrolní číslice, pět číslic hmotnosti v gramech, kontrolní číslice EAN-13**. Pokud má vaše váha vnitřní číslici vypnutou a tiskne na její pozici nulu, vypněte **Ověřovat číslici hmotnosti** u daného přiřazení. Pokladna i potom ověřuje kontrolní číslici EAN-13 a kladnou hmotnost. [Formát etiket GS1 Czech Republic](https://www.gs1cz.org/wp-content/uploads/2024/02/publikace_Identifikace_cerstvych_potravin.pdf#page=3) · [Výpočet kontrolní číslice hmotnosti](https://www.gs1sk.org/algoritmusPH)

Běžná přesná shoda se zadaným kódem má přednost. Po načtení vážené etikety použije pokladna platnou cenu skladové karty a přidá načtené množství v její jednotce. Dvě etikety o hmotnosti 375 g a 125 g přidají na stejnou kilogramovou kartu 0,500 kg. Cenové etikety s předem zakódovanou částkou toto přiřazení nepoužívají.

### Prodej z vlastního skladu pobočky

V **Nastavení EET → Pokladní zařízení** otevřete zařízení pobočky a vyberte **Prodejní sklad**. Do nabídky patří aktivní sklady aktuální firmy povolené pro prodej. Pokud sklad přiřazený není, použije se dosavadní výchozí sklad firmy. Zvolený sklad vidíte také pod ozubeným kolem v prodejní pokladně.

MyÚčto ověří zásobu a vystaví výdejku z tohoto skladu. Firma používá svůj stávající postup ocenění včetně FIFO, pokud ho má zapnuté. Vratka se vrací do skladu původního výdeje i po přenastavení zařízení. Když uložený sklad přestane být dostupný po přijetí platby, pokladna ponechá platbu k dořešení s původním skladem.

Pro offline prodej skladového zboží pokladna potřebuje aktuální ověření skladu zařízení vydané při připojení. Při chybějícím ověření připojte pokladnu před inkasem.

### Prodej se slevou podle cenové hladiny

Cenu pro prodej v pokladně můžete upravit existující firemní cenovou hladinou. Správce přidělí vedoucímu nebo pověřené obsluze oprávnění **Používat cenové hladiny v prodejní pokladně**. Hladinu vytvořte u nastavení cen ve skladu. Může obsahovat například zaměstnaneckou slevu nebo pevnou cenu vybraných výrobků.

1. Přidejte skladové položky do účtu a otevřete **Cenová hladina**. Vyberte hladinu a zvolte **Přepočítat košík**. Pokladna ukáže cenu řádku, původní ceníkovou cenu a nový součet.
2. Vyberte hotovost nebo externí terminál a stiskněte **Schválit cenu**. Prodej smí obsluha inkasovat, až když pokladna ukáže schválenou částku a pokyny k platbě. Při změně košíku před schválením vypočtěte nové ceny.
3. Po inkasu zvolte **Potvrdit přijatou platbu**. Pokud vyprší platnost už schválené ceny a zákazník už zaplatil, použijte **Dokončit už přijatou platbu** a uveďte původní čas platby. Při přerušení spojení po potvrzení použijte **Zkusit znovu** u stejného prodeje.
4. Vratka se počítá podle skutečně účtované ceny původního řádku. Změna cenové hladiny po prodeji cenu vratky nemění.

V nastavení cenové hladiny můžete v části **Akce v pokladně** doplnit název akce a dny platnosti. První i poslední den platí celý podle pražského času. Prázdné datum danou hranici neomezuje. Obsluha v pokladně vybírá z právě dostupných hladin. Akce nikdy sama nemění cenu rozepsaného prodeje. Cenová nabídka ani schválení nové platby nepřesáhnou konec akce. Platbu přijatou ještě během schválené platnosti můžete dokončit později. Nastavení nemění nabídku cenových hladin v e-shopu ani na fakturách.

Cenová hladina je určená pro online prodej skladových karet bez sériových čísel a šarží. Kartovou platbu obsluha potvrzuje ručně po schválení na externím terminálu. Další způsoby platby a offline košík jsou pro tento prodej nedostupné.

### Obsluha stolu a kuchyň

Pod ikonou **Stoly** v prodejní pokladně otevřete přehled zón. Obsluha s oprávněním **Přidávat stoly prodejní pokladny** přidává stoly do zón podle provozovny, například Salonek nebo Terasa.

1. Načtěte nebo namarkujte položky do běžného košíku. Otevřete stůl a zvolte **Přenést z košíku na stůl**. Tento účet vidí ostatní obsluha v téže firmě. Pokud druhá osoba účet mezitím změnila, pokladna načte novou verzi a položky zůstanou v košíku k potvrzení přenosu.
2. Vyberte konzumaci **Zde** nebo **S sebou**. Před odesláním můžete u položky doplnit poznámku pro kuchyni. **Odeslat do kuchyně** předá nové položky a přidané množství již odeslaných položek.
3. Kuchyně používá záložku **Kuchyně** nebo adresu `/pos?gastro=kitchen`. Obsluha kuchyně s oprávněním **Kuchyňské objednávky** vidí čekající objednávky a tlačítkem **Připraveno k výdeji** je uzavírá. Pomocí **Vytisknout bon** otevřete systémový tisk se stávajícím číslem bonu. Opakování tisku nemění stav objednávky.
   Při úpravě položky můžete kromě volné poznámky zvolit **Chod** a zaškrtnout rychlé pokyny pro kuchyň. Má-li účet více neodeslaných chodů, u **Odeslat do kuchyně** vyberte konkrétní chod, nebo ponechte **Všechny chody**. Zbývající položky lze odeslat později. Chod, pokyny i volná poznámka se zobrazí v kuchyni a při tisku bonu. U už odeslaných položek jsou tyto údaje uzamčené.
4. V **Přesuny účtu** lze přesunout celý účet na volný stůl, připojit dosud neodeslané položky k jinému účtu nebo část neodeslaných položek přesunout na jiný volný stůl. **Připravit k placení** účet uzamkne proti dalším úpravám. Samotné uzamčení platbu nepřijímá ani nevystavuje doklad.
5. Zvolte **Zaplatit účet**. Pokladna rezervuje účet této obsluze a zobrazí původní položky a běžný platební postup pro hotovost nebo externí terminál. Po úspěšném vystavení účtenky se stůl uvolní. Pokud zaplacený doklad čeká na dořešení, pokračujte přes **Dokončit doklad**. Při výpadku ověřte stav stejné platby na tomto zařízení a úhradu neopakujte.
6. Pokud hosté chtějí samostatné účtenky, použijte **Vybrat položky k úhradě**, označte celé řádky pro jednu účtenku a stiskněte **Zaplatit vybrané**. Po vystavení účtenky otevřete **Zobrazit zůstatek stolu** a zaplaťte zbývající položky nebo z nich vyberte další část. Kuchyň dostane každý bon pouze při odeslání z účtu. Volbou **Zpět ke stolu bez platby** před potvrzením úhrady uvolníte výběr a celý zůstatek bude opět dostupný.

> [!NOTE]
> Sazbu DPH nese položka katalogu, pokladna ji sama nemění. Od 1. 1. 2027 se nealkoholické nápoje podávané v rámci stravovací služby daní sníženou sazbou 12 % (příloha č. 2 zákona o DPH, položka 56), 21 % zůstává u alkoholických nápojů. Obsahuje-li účet s konzumací **Zde** položku se sazbou 21 %, pokladna na to upozorní. Sazbu nealkoholických nápojů zkontrolujte na skladových kartách. Konzumace **S sebou** je prodej zboží a upozornění se u ní nezobrazuje.

### Přehled tržeb a zákaznický displej

V **Nastavení pokladny → Tržby a vratky** lze porovnat zaplacené účtenky a vyplacené vratky za období podle zařízení a provozovny. Vratky přehled přiřadí k původní prodejní pokladně a datu vyplacení. S právem číst sklad lze výsledky omezit na doklady s výdejem nebo příjmem ve vybraném skladu. Filtr se řídí skutečným skladovým pohybem, takže přenastavení pokladny historii nezmění. Pokud jsou k dispozici úplné podklady FIFO, lze zobrazit marži pokrytých skladových položek.

V záložce **Výplaty Comgate** může osoba s právem číst účetnictví a doklady porovnat denní CSV s platbami terminálů ve firmě. V portálu Comgate otevřete **Vyúčtování → Výplaty** a stáhněte CSV jedné výplaty v CZK nebo EUR. Zvolené zařízení omezuje hledání shod podle identifikátoru Comgate. Hrubá částka, poplatky a čistá výplata zahrnují celý výpis, včetně vratek a dalších položek. Proklik otevře odpovídající doklad v MyÚčtu. Náhled výpis neukládá, nepáruje bankovní pohyb a nevytváří účetní zápisy.

Pro druhý monitor vyberte v **Nastavení pokladny** volbu **Otevřít zákaznický displej**. Přesuňte otevřené okno na monitor a v něm zapněte **Celá obrazovka**. Zákazník vidí položky a celkovou částku aktuálního účtu a po zaplacení potvrzení. Volně zadané položky se na displeji zobrazí bez vlastního popisu. Okno se odpojí po uzamčení pokladny, změně firmy nebo výměně obsluhy. V nastavení ho můžete odpojit i ručně.

V pohledu **Kuchyně** použijte **Otevřít výdejní obrazovku**. Okno přesuňte na zákaznický monitor a případně zapněte **Celá obrazovka**. V kuchyni uvidíte číslo bonu, které můžete říct zákazníkovi. Na monitoru se zobrazují čísla čekajících bonů a po stisku **Připraveno k výdeji** se číslo přesune do části **K vyzvednutí** až na 15 minut. Obrazovka ukazuje nejvýše 100 čekajících a 100 připravených bonů a zůstane otevřená při návratu k prodeji. Odpojíte ji v kuchyni, při uzamčení pokladny nebo změně obsluhy či firmy.

Pro prodej podle receptury použijte skladovaný výrobek s vlastním kódem pro každou prodejní variantu. Suroviny se vydají při [kompletaci výrobku](37_Sklad.md#371227-kompletace-vyrobku). Pokladna pak vydává hotový výrobek. Částečná vratka vrátí odpovídající množství výrobku, tedy například jednu vrácenou porci.

V gastro přehledu otevřete **Rezervace**, vyberte den a použijte **Nová rezervace**. Vyplňte jméno pro rezervaci, stůl, počet hostů a čas. Telefon je volitelný. Při překryvu se stejným stolem pokladna termín odmítne. V den návštěvy použijte **Hosté dorazili**, poté rezervaci ukončete nebo zrušte. Kliknutím na stůl zobrazíte jeho stav a případný otevřený účet.

U stolu lze zaplatit i kombinací hotovosti a karty na externím terminálu. V hotovostní platbě zvolte **Rozdělit** a zadejte karetní částku. Pokladna spočítá hotovost k doplacení.

### Objednávka hosta přes QR

1. Otevřete stůl v **Pokladna → Stoly** a zvolte **Objednávky přes QR → Vytvořit QR**. Vyberte, které položky ze skladu nebo ceníku se mají hostům nabízet.
2. Ukažte hostům QR kód nebo jim předejte odkaz. Odkaz platí pro tento stůl dvě hodiny. Nový QR kód předchozí odkaz zneplatní.
3. Host vybere položky, zkontroluje cenu a odešle objednávku. Obsluze se u stolu zobrazí počet čekajících objednávek. Po kontrole zvolte **Přijmout na účet** a podle potřeby samostatně **Odeslat do kuchyně**. Host platí běžným způsobem u obsluhy.

### Historie prodejních účtenek a vratky

V dotykové pokladně zvolte nahoře **Vratka** vedle **Účtenky**. Tlačítko je dostupné i na obrazovce **Platba** před potvrzením úhrady. Volbou **Zpět k prodeji** se vrátíte k rozpracovanému nákupu. Údaj **Vrátit** u přijaté hotovosti označuje jen drobné pro zákazníka.

Vratka vyžaduje připojení a oprávnění k prodeji a stornování faktur. Pro výplatu v hotovosti potřebujete také zápis pokladních dokladů. Pro opravu evidované tržby na místě potřebujete oprávnění k opravám EET a platné pokladní zařízení.

V režimu **Vratka** otevřete s právem číst faktury záložku **Rozpracované**. Po výpadku vyhledejte vratku podle původní účtenky a ověřte, zda již zákazník peníze dostal. Výplatu neopakujte bez kontroly pokladny nebo terminálu. V záložce **Vyplacené vratky** ověřte doklad a u evidovaných tržeb také stav navázané opravy EET. Pokud vazba chybí, prověřte původní tržbu i dosavadní opravy. Samotné upozornění nic neodesílá.

Účtenku vyhledejte podle čísla nebo použijte filtr aktuálního pokladního zařízení. Historie se načítá z firmy, takže ji může obsluha s oprávněním otevřít i na jiném zařízení.

V **Nastavení pokladny → Šířka termopapíru** zvolte 58 nebo 80 mm podle tiskárny. Výchozí šířka je 80 mm a volba se pamatuje v tomto prohlížeči. Po úhradě nebo z historie otevřete **Tisk 58 mm** či **Tisk 80 mm** a v prohlížeči zvolte tisk ve skutečné velikosti na odpovídající papír. Vedle zůstává standardní **PDF A4**. Stejně vytisknete i dokončenou vratku. Opakovaný tisk použije stejný doklad a zobrazí aktuálně dostupné potvrzení EET.

1. Otevřete uhrazenou účtenku. Zadejte množství jednotlivých položek nebo klikněte na **Vybrat vše dostupné**. U každého řádku vidíte množství, které je ještě možné vrátit.
2. Vyberte původní způsob úhrady (hotově nebo kartou na terminálu), případně výslovně zvolte převod na účet na dálku. Použijte ho jen při skutečném vrácení peněz na dálku. U platby QR se vratka dokládá převodem. Hotovost vyžaduje aktivní korunovou pokladnu a volbu **Firma → Nastavení → Fakturace → Povolit vyúčtování s částkou k vyplacení**.
3. Klikněte na **Připravit vratku** a ověřte částku. MyÚčto už v tomto kroku ověří pokladní zařízení, oprávnění k opravě EET a otevřené účetní období. Pokud něco brání dokončení, dozvíte se to ještě před vyplacením peněz. U hotovosti zkontrolujte účetní pokladnu. U karty nebo převodu proveďte vrácení na terminálu nebo v bankovnictví, poté potvrďte provedenou platbu v MyÚčtu.
4. Po **Potvrdit vyplacení** MyÚčto vystaví opravný doklad, vrátí skladové množství podle původního výdeje a u hotovosti zapíše výdajový pokladní doklad. Je-li vratka předmětem EET, vytvoří záporný záznam na zvoleném pokladním zařízení. U karty a převodu MyÚčto zaznamenává potvrzení obsluhy.
5. Stav **Vráceno** potvrzuje výplatu. Máte-li právo číst faktury i EET, u vratky s opravou uvidíte také stav EET a zápornou částku. Pokud oprava čeká na potvrzení nebo vyžaduje zásah, zkontrolujte ji v evidenci tržeb. Nevytvářejte další vratku.
6. Pokud se po vyplacení přeruší spojení, použijte **Ověřit stav** u téže vratky a peníze znovu neposílejte. Rozpracovaný nebo vystavený dobropis uvidíte v části **Vratky k účtence**.

Vratku po změně dokladu v účetnictví, na účtence s jiným dobropisem nebo částečnou vratku položek s účetními dimenzemi či sériovým číslem dokončete v účetnictví. Pokud zbylá částka po dřívějších vratkách není v celých korunách, lze ji vrátit převodem.

U úplné vratky zaplacené jedinou původní platbou přes terminál Comgate můžete zvolit **Stornovat původní platbu** před uzávěrkou terminálu. Doklad pokladna dokončí po ověření storna původní transakce. Po výpadku otevřete stejnou vratku a stiskněte **Ověřit storno**. Při nejasném výsledku peníze zákazníkovi znovu nevyplácejte. Po odmítnutí storna s ověřenou původní úhradou můžete vratku provést běžným ručním postupem.

### Spropitné zaplacené přímo obsluze

Při hotovostní úhradě otevřete **Přidat spropitné obsluze**. Zadejte dobrovolnou částku, kterou zákazník předal přímo zaměstnanci a která zůstává mimo firemní pokladnu. Pole **Přijato v hotovosti** vyplňte jen částkou předanou do pokladny. Zadané spropitné uvidíte odděleně ve výsledku účtenky. Výše prodeje, DPH, pokladní doklad ani odeslaná tržba EET toto spropitné nezahrnují. Podmínky pro vykázání ve mzdách jsou v kapitole [Koše benefitů](89_Kose_benefitu.md). [Finanční správa k evidenci a daňovému posouzení spropitného](https://app.fs.gov.cz/dotazy-verejnosti/dotaz/jaka-pravidla-plati-pro-spropitne-z-hlediska-evidence-trzeb-a-jeho-danoveho-posouzeni-5435)

## 32.1 Kdy to potřebujete

- Firma začíná vést hotovost a potřebuje založit první pokladnu.
- Přijali jste hotovost od zákazníka nebo jste něco koupili za hotové.
- Zákazník zaplatil fakturu hotově, nebo hotově platíte přijatou fakturu.
- Dodavatel vám vrací hotovost za vrácené zboží nebo přeplatek.
- Omylem jste vystavili doklad a potřebujete ho opravit.
- Potřebujete tisk dokladu nebo pokladní knihu pro účetní uzávěrku.
- K dokladu chcete připojit sken účtenky.

<!-- cols: 24 40 36 -->
| Kdy | Co udělat | Kde v aplikaci |
|---|---|---|
| jednou při zavádění | Založit pokladnu | `Peníze → Pokladna`, **…** → **Správa pokladen** |
| při každém pohybu hotovosti | Vystavit PPD nebo VPD | tlačítka **Příjem** a **Výdej** |
| podle potřeby | Uhradit fakturu z pokladny | doklad s účelem **Úhrada vydané faktury** nebo **Úhrada přijaté faktury** |
| při chybě | Stornovat doklad | ikona **Storno dokladu** u řádku |
| měsíčně a ročně | Zkontrolovat zůstatek a vytisknout knihu | **Pokladní kniha**, **PDF knihy** |

## 32.2 Než začnete

1. **Účtová osnova (podvojné účetnictví).** Každá pokladna potřebuje vlastní analytiku účtu 211 (například `211.100`). Chybí-li, založíte ji v osnově, odkaz je přímo u pole účtu (viz [Účtová osnova](66_Ucetni_osnova.md#6684-teckovany-zapis-analytik)).
2. **Číselné řady.** Prefix a tvar čísla `PPD-RRRR-####` a `VPD-RRRR-####` nastavíte v `Nástroje → Číselné řady`, a to v obou účetních režimech.
3. **Oprávnění.** Vystavení dokladů vyžaduje právo zápisu pokladních dokladů. Správu pokladen smí provádět jen ten, kdo má právo je spravovat. Trvalé smazání zaúčtovaného dokladu vyžaduje samostatné právo **Uzavřít pokladnu a trvale mazat doklady** (viz [§ 32.11.11](#321111-omezeni-a-tipy)).
4. **Fakturu k úhradě** vystavte nebo přijměte dřív, než ji budete z pokladny hradit.

## 32.3 Krok za krokem: založení pokladny

Firma může mít libovolný počet pokladen, typicky jednu hlavní, případně další pro pobočku nebo provozovnu.

1. Otevřete `Peníze → Pokladna`, v nabídce **…** klikněte na **Správa pokladen**.
2. V části **Přidat pokladnu** vyplňte **Název** (například „Hlavní pokladna").
3. V podvojném účetnictví zvolte **Měnu pokladny** (CZK, EUR, USD nebo GBP) a **Analytický účet** (analytika účtu 211). U valutové pokladny je účet volitelný: nevyplníte-li ho, aplikace přidělí volný kód 211 a účet v osnově založí.
4. Chcete-li, zaškrtněte **Výchozí** (pokladna se předvybere u nových dokladů) a **Vlastní číselná řada**.
5. Klikněte na **Uložit**.

**Jak poznáte, že je hotovo:** Pokladna je v seznamu s aktuálním zůstatkem a na stránce `Peníze → Pokladna` se zobrazí její zůstatek.

> [!WARNING]
> Každá pokladna musí mít jinou analytiku 211. Dvě pokladny na stejný účet založit nelze, ani když je jedna neaktivní. Měnu zvolte při založení, po vzniku pohybů ji změnit nejde.

Pokladnu s doklady nelze smazat. Dočasně ji vyřadíte odškrtnutím **Aktivní** a uložením. Neaktivní pokladna se v nabídkách pro nové doklady nenabízí, existující doklady zůstanou.

Pokud po smazání pokladny zůstala v číselníku její nepoužitá převedená příjmová nebo výdajová řada, správce s právem zápisu do nastavení firmy ji může odstranit. Otevřete `Firma → Nastavení → Fakturace → Číselník řad` a v nabídce řádku zvolte **Smazat**. Podmínky smazání jsou v [§ 95.13.3](95_Multi_supplier.md#95133-ciselne-rady-faktur) v části *Číselník řad*.

## 32.4 Krok za krokem: příjem nebo výdej hotovosti

Takto vystavíte prodej za hotové (PPD) nebo nákup za hotové (VPD).

1. Otevřete `Peníze → Pokladna`. Při více pokladnách vyberte pokladnu v hlavičce.
2. Klikněte na **Příjem** (zelené) nebo **Výdej** (oranžové).
3. Zkontrolujte **Datum** a vyberte účel **Prodej** (u příjmu) nebo **Nákup** (u výdeje).
4. Vyplňte partnera (IČO a DIČ se doplní z evidence), celkovou částku včetně DPH a **Popis**. V podvojném účetnictví vpravo vidíte živý náhled zaúčtování.
5. Potřebujete-li DPH, přepněte na **S DPH** (viz [§ 32.5](#325-krok-za-krokem-doklad-s-dph)).
6. Klikněte na **Vystavit**. Chcete-li doklad jen rozepsat, klikněte na **Uložit jako koncept**.

U samostatného **Nákupu** v podvojném účetnictví můžete v poli **Nákladový účet** zvolit aktivní účet třídy 5 nebo jeho analytiku, například `518.200`. Náhled zaúčtování se hned změní. Prázdná volba použije výchozí účet z kontace nákupu (obvykle `501`). Při úhradě už zaevidované přijaté faktury použijte **Úhrada přijaté faktury**; náklad se účtuje na faktuře a pokladní úhrada vyrovná závazek `321/211`.

**Jak poznáte, že je hotovo:** Zobrazí se číslo přiděleného dokladu a doklad je v seznamu se stavem **Vystaven**. Číslo se přiděluje až při vystavení. Případná varování (například záporný zůstatek pokladny) se zobrazí hned.

Rozepsaný doklad (**Rozpracován**) nemá číslo ani zaúčtování. Vystavíte ho ikonou **Vystavit** u řádku, upravíte ikonou **Upravit**, případně smažete ikonou **Trvale smazat doklad** (po rozpracovaném dokladu nezůstane stopa a v číselné řadě nevznikne díra).

> [!WARNING]
> U dokladu nad **270 000 Kč** se zobrazí upozornění na zákon č. 254/2004 Sb., o omezení plateb v hotovosti. Platbu nad limit mezi týmiž osobami v jeden den je nutné uhradit bezhotovostně. Doklad se přesto uloží.

### Hotovostní výplata mzdy v daňové evidenci

1. V korunové pokladně otevřete **Výdej** a vyberte účel **Výplata mzdy a vratka**.
2. Zadejte datum skutečné výplaty, skutečně vydanou částku a popis, poté doklad vystavte. Kontace, protiúčet a DPH se u výplaty mzdy nevyplňují.
3. V detailu dokladu zvolte **Otevřít mzdové platby**. V **Mzdy → Platby** vyberte příslušnou mzdovou hotovostní platbu a spárujte s ní doklad. Podle čísla dokladu ověřte v peněžním deníku jeho částku a daňové zařazení.

Pokud zaměstnanec vrátí celou výplatu nebo její část, vystavte v pokladně **Příjem** s účelem **Výplata mzdy a vratka**, skutečným datem vratky a vrácenou částkou. V agendě [Mzdové příkazy a úhrady](82_Platby_a_uhrady.md#8287-sparovani-a-vratky) vyberte původní úhradu a přiřaďte jí příjmový doklad jako vratku. Peněžní deník sníží daňové výdaje v období vratky. Přímé storno dokladu se mzdovou vazbou je zablokováno.

### Kopírování pokladního dokladu

V detailu dokladu nebo v nabídce **…** v řádku pokladny zvolte **Kopírovat**. Otevře se nový formulář s dnešním datem a převzatými údaji o pohybu. Pokud zdroj hradil fakturu nebo mzdu, kopie se otevře jako **Ostatní**. Zkontrolujte účel a doplňte předkontaci, pokud ji tento účel vyžaduje. Tlačítko **Uložit koncept** uloží rozpracovaný doklad. Číslo z řady a případný záznam EET vzniknou při vystavení nového dokladu. Přílohy, evidenční kódy EET a párování úhrady patří k původnímu dokladu.

## 32.5 Krok za krokem: doklad s DPH

DPH lze zapnout jen u účelů **Prodej** a **Nákup**. U úhrad faktur, převodů a ostatního je DPH vypnuté (u úhrady faktury nese daň sama faktura). Přepínač **S DPH** se nabízí jen firmě, která je k DUZP dokladu (bez DUZP k datu vystavení) plátcem DPH. Neplátce a identifikovaná osoba ho nevidí a aplikace doklad s DPH k takovému datu odmítne.

1. V dokladu přepněte na **S DPH**.
2. Zkontrolujte **DUZP** (výchozí shodné s datem vystavení).
3. V rozpadu DPH klikněte na **Přidat sazbu** a zadejte **Sazbu**, **Základ** a **DPH** pro každou sazbu. Součet rozpadu se musí přesně rovnat celkové částce dokladu.
4. U nákupu nastavte na každém řádku rozpadu **Nárok na odpočet DPH** a **Daň z příjmů**. Nakupujete-li dlouhodobý majetek, zaškrtněte **Pořízení dlouhodobého majetku**.
5. Klikněte na **Vystavit**.

**Jak poznáte, že je hotovo:** Doklad se vystaví a v rozbaleném detailu vidíte tabulku rozpadu základ/sazba/daň.

> [!WARNING]
> U korunového nákupu (VPD) s DPH formulář blokuje částku **10 000 Kč včetně DPH a vyšší** (hranice zjednodušeného daňového dokladu). Vyšší částky vedete jako přijatou fakturu a uhradíte ji účelem **Úhrada přijaté faktury**. U prodeje nad 10 000 Kč bez DIČ partnera se zobrazí jen upozornění (nejde o blokaci).

## 32.6 Krok za krokem: úhrada faktury z pokladny

**Vydaná faktura (příjem):**

1. Klikněte na **Příjem** a zvolte účel **Úhrada vydané faktury**.
2. Do pole **Vyberte fakturu** napište číslo nebo partnera a vyberte nezaplacenou fakturu. Partner (název, IČ a DIČ odběratele), popis a částka se předvyplní. Platí-li za odběratele někdo jiný, partnera přepište.
3. Částku můžete snížit na částečnou úhradu (do výše zbývající k úhradě).
4. Klikněte na **Vystavit**.

**Přijatá faktura (výdej):**

1. Klikněte na **Výdej** a zvolte účel **Úhrada přijaté faktury**.
2. Vyberte fakturu. Partner (dodavatel s IČ a DIČ) se předvyplní. Částka je uzamčená: přijatou fakturu hradíte vždy v **plné zbývající výši**.
3. Klikněte na **Vystavit**.

**Faktura nebo účtenka v cizí měně (z korunové pokladny):**

1. Zvolte účel **Úhrada vydané faktury** (příjem) nebo **Úhrada přijaté faktury** (výdej) a vyberte cizoměnový doklad. V našeptávači je zbytek uvedený v měně dokladu.
2. Částka se předvyplní v korunách podle kurzu dokladu. Přepište ji na koruny, které jste skutečně přijali nebo vyplatili.
3. Pod částkou se ukáže kurz dokladu, zbytek v měně dokladu i v korunách a odhad kurzového rozdílu (zisk nebo ztráta).
4. Klikněte na **Vystavit**.

Přijatý cizoměnový doklad (faktura i účtenka) se hradí vždy celý a jen tehdy, když na něm ještě žádná úhrada není. Koruny se od zbytku přepočteného kurzem dokladu smí lišit nejvýš o kurzovou toleranci (4 %, nejméně 1 Kč), stejně jako u bankovní korunové platby; jinak uložení odmítne s uvedením, kolik korun doklad podle kurzu dělá. U vydané faktury částka v toleranci uhradí celý zbytek, menší částka se přepočte kurzem dokladu a uhradí jen odpovídající část. Jak se úhrada zaúčtuje, popisuje [§ 32.11.10](#321110-zauctovani-a-vazba-na-denik).

**Vratka od dodavatele (příjem):** Klikněte na **Příjem**, zvolte účel **Úhrada přijaté faktury**, vyberte fakturu, na které už úhrada visí, zadejte vrácenou částku (libovolnou, nejvýše uhrazenou) a doklad vystavte. Když vratku později stornujete nebo smažete a zbývající úhrady kryjí celou fakturu, faktura je znovu uhrazená s datem poslední zbývající úhrady, stejně jako po zrušení spárování bankovní vratky ([§ 29](29_Banka.md)).

**Jak poznáte, že je hotovo:** Faktura je označená jako uhrazená a doklad je v seznamu se stavem **Vystaven**. U zálohové faktury se plátci DPH navíc připraví koncept daňového dokladu k přijaté platbě.

> [!TIP]
> Hotově můžete platit i přímo z editoru faktury volbou způsobu úhrady **Hotově** (viz [§ 32.11.7](#32117-doklad-vznikly-z-faktury-hotovostni-vyrovnani)).

## 32.7 Krok za krokem: storno dokladu

Zaúčtovaný doklad nelze opravit ani smazat. Opravuje se stornem.

1. Na stránce `Peníze → Pokladna` najděte doklad a klikněte na ikonu **Storno dokladu**.
2. Vyplňte **Důvod storna**. Pole **Datum** můžete nechat prázdné.
3. Klikněte na **Stornovat**.

**Jak poznáte, že je hotovo:** Doklad je v seznamu přeškrtnutý, má stav **Stornován** a číslo zůstává v řadě obsazené. Zůstatek pokladny se vrátil. Šlo-li o úhradu faktury, faktura se vrátila do předchozího stavu.

> [!WARNING]
> Storno dokladu, který už byl zahrnut do podaného přiznání k DPH nebo kontrolního hlášení, se v podaném přiznání zpětně neopraví. Případný rozdíl řešíte dodatečným přiznáním nebo následným kontrolním hlášením mimo tento systém.

## 32.8 Krok za krokem: pokladní kniha a tisk

1. Pro tisk dokladu klikněte u zaúčtovaného nebo stornovaného dokladu na ikonu **Tisk PDF**. V podvojném účetnictví je vedle ikona **Účetní doklad (PDF)**: strana s předkontací a dimenzemi, viz [Účetní doklad k dokladu](52_Ucetni_denik.md#52101-krok-za-krokem-ucetni-doklad-k-dokladu-pdf).
2. Pro knihu klikněte na `Peníze → Pokladna` na **Pokladní kniha**.
3. Zvolte pokladnu a rozsah **Datum od** a **Datum do** (výchozí je od začátku účetního roku do dneška).
4. Kliknutím na **PDF knihy** vygenerujete tiskovou sestavu.

**Jak poznáte, že je hotovo:** PDF obsahuje hlavičku pokladny, počáteční a konečný zůstatek a přehled příjmů a výdajů. Sestava respektuje zvolené filtry. Hodí se jako podklad k roční uzávěrce.

## 32.9 Krok za krokem: sken účtenky k dokladu

1. Na stránce `Peníze → Pokladna` rozbalte doklad kliknutím na řádek.
2. V sekci **Přílohy** klikněte na **Nahrát sken** (PDF nebo obrázek), nebo na **Připojit dokument** a vyhledejte soubor, který už v Dokumentech je.
3. U přílohy můžete otevřít náhled, stáhnout ji nebo ji odpojit.

**Jak poznáte, že je hotovo:** Příloha je v sekci vidět. Odpojení soubor nemaže, jen zruší vazbu.

### 32.9.1 AI účtenky a hromadná úhrada z pokladny

**Máte skeny a ještě jste je nezadali?** Otevřete `Peníze → AI účtenky`. Pokud chcete předvyplnit konkrétní pokladnu, vyberte ji v `Peníze → Pokladna` a klikněte na **AI účtenky**. Obě cesty otevřou po vytěžení ruční kontrolu i při zapnutém automatickém vystavení. Máte-li doklady už v přijatých fakturách, znovu je nenahrávejte. V `Nákup → Přijaté faktury` zaškrtněte řádky a použijte **Uhradit z pokladny**. U vyfiltrované dávky lze otevřít také **Pokladna pro načtené doklady**.

1. Pro nové účtenky použijte [AI import](25_AI_extrakce.md). Nahrajte PDF nebo fotografie. Obsahuje-li PDF několik samostatných účtenek, před vytěžením ověřte rozdělení stran. Dvě strany jednoho dokladu ponechte spolu.
2. V okně **Kontrola dokladů pro pokladnu** ověřte pokladnu a datum. Samostatný VPD přebírá datum účtenky. U úhrad faktur lze zadat jedno společné datum skutečné hotovostní platby. Prázdné pole použije datum vystavení každého dokladu. Při různých dnech plateb rozdělte výběr na více dávek.
3. Projděte záložky **Pokladna**, **Faktury**, **Kartou**, **Ke kontrole** a **Duplicity**. Porovnejte částku, dodavatele a číslo se skenem přes **Originál a oprava**. Samotné uvedení hotovosti jako způsobu platby ještě nedokládá, že k úhradě došlo.
4. U každého dokladu zvolte postup podle tabulky. U samostatného nákupu můžete upravit **Kontaci a dimenze**. Po změně voleb použijte **Přepočítat náhled**. Pokud chcete doklady ještě projít v pokladně, zvolte pro samostatné VPD **Uložit jako koncepty**.
5. Zkontrolujte počet a celkovou částku. **Zpracovat vybrané** zahrne označené řádky ze všech záložek. Zaškrtnutí v záhlaví mění výběr pouze na aktuální záložce. Volba konceptů se týká jen samostatných VPD. Potvrzená úhrada faktury vystaví doklad rovnou.
6. V **Hotovo** otevřete výsledek. Sken z hlavního PDF přijatého dokladu se připojí k VPD. Najdete ho i po rozbalení řádku v pokladně v **Přílohách**. Další přílohy přijaté faktury zůstávají u ní.

| Volba | Kdy ji použít | Co vznikne |
|---|---|---|
| Samostatný VPD | Jednoduchá tuzemská hotovostní účtenka v Kč, zatím v konceptu | Nákup v pokladně. Původní koncept v přijatých dokladech se stornuje a zůstane dohledatelný. Při uložení konceptu VPD se stav hotovosti změní až jeho vystavením. |
| Uhradit z pokladny | Faktura nebo účtenka, kterou chcete vést v přijatých dokladech | Jeden VPD na zbývající částku každého dokladu. Nákup a DPH zůstávají na přijatém dokladu. VPD zaznamená úhradu. |
| Ponechat fakturu | Doklad vyžaduje doplnění nebo jiný způsob úhrady | V pokladně nevznikne žádný pohyb. Doklad dořešíte v přijatých fakturách. |

**Příklad.** Z pěti nahraných dokladů jsou dva paragony placené firemní hotovostí, jedna hotově zaplacená faktura, jeden nákup kartou a jedna účtenka pracovníka, kterou platil ze svého. Po potvrzení prvních tří vzniknou dva nákupy a jedna úhrada faktury. Platbu kartou ověřte proti karetní nebo bankovní transakci. U pracovníka nejdřív ověřte, kdy a jak mu firma výdaj proplatila.

**Kdy zvolit přijatý doklad.** Přes přijaté doklady zpracujte zejména více nákladových účtů či rozpis dimenzí po položkách, sklad, objednávku, majetek, odpočet záloh, zaokrouhlení nebo zvláštní režim DPH. Pokud pokladna odmítne samostatný nákup s DPH, ponechte daňové údaje na přijatém dokladu a zvolte jeho úhradu. Cizoměnové faktury kontrolujte jednotlivě. U podporované úhrady v Kč náhled používá kurz faktury. Pokud korunová částka nesouhlasí s vyplacenou hotovostí, řádek vynechte.

**Schvalování a bezpečnost.** Ve firmě se schvalováním zpracujte doklad přes přijaté faktury. Vyžaduje-li doklad schválení, po potvrzení se předá ke schválení bez VPD. Po schválení zkontrolujte jeho stav a případnou úhradu zadejte znovu jen u neuhrazených dokladů. Platby zadržené ve Flow a aktivní bankovní příkazy nejdříve prověřte. Platby kartou, převodem, vratky a výběry z bankomatu nejsou hotovostní nákupy.

**Jak pokračovat po chybě.** Úspěšné řádky zůstanou zpracované. U chybných opravte údaje a obnovte náhled. Při výpadku spojení před dalším pokusem ověřte **Hotovo**, příslušnou fakturu a pokladnu. Stejný požadavek na již vytvořený doklad další VPD nevystaví. Pokud se doklad od náhledu změnil, vyžaduje novou kontrolu. U duplicity porovnejte původní PDF a číslo dokladu. Chybný vystavený VPD opravte v pokladně stornem. Dokud je účtenka převedená na VPD, nelze ji současně obnovit jako přijatou fakturu.

**Oprávnění.** Účetní potřebuje přístup k pokladně, zápis pokladních dokladů a přijatých faktur včetně změny stavu. Pro připojení originálu je třeba čtení dokumentů, nahrávání a propojování. Pro vytěžení potřebuje také příslušné oprávnění k importu a nastaveného poskytovatele AI. [Firemní nastavení](96_Nastaveni.md) určuje, kdy se nabídne kontrola a kdy lze účtenky vystavovat automaticky.

## 32.10 Když něco nejde

<!-- cols: 30 34 36 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| Nelze založit pokladnu, „Analytiku už používá jiná pokladna" | Účet 211 patří jiné pokladně (i neaktivní) | Zvolte jinou analytiku, případně ji založte v osnově. |
| „Pokladnu s doklady nelze smazat – deaktivujte ji." | Pokladna už má doklady | V okně **Správa pokladen** odškrtněte **Aktivní** a uložte. |
| Chybí nabídka Pokladna v menu | Firma nemá podvojné účetnictví ani daňovou evidenci | Pokladna se zobrazuje jen v těchto režimech. |
| Doklad nejde vystavit, červená hláška o součtu | Rozpad DPH se liší od celkové částky | Opravte základ, sazbu nebo částku, aby se součet přesně shodoval. |
| Přepínač **S DPH** chybí nebo doklad hlásí, že firma není k rozhodnému datu plátcem | Firma není k DUZP dokladu plátcem DPH | Přepněte doklad na režim bez DPH, nebo opravte DUZP. |
| Daňový nákup nad 10 000 Kč se nevystaví | Hranice zjednodušeného dokladu | Zaevidujte ho jako přijatou fakturu a uhraďte účelem **Úhrada přijaté faktury**. |
| Částku přijaté faktury nejde upravit | Přijatá faktura se hradí v plné zbývající výši | Pro částečnou úhradu použijte banku. |
| Přijatá faktura se v nabídce neobjeví | Po záloze a dřívějších úhradách nezbývá nic, nebo jsou shody nad 20 | Upřesněte hledání celým číslem dokladu. |
| „Kurz ČNB pro měnu pokladny k datu dokladu není k dispozici" | Pro daný den není kurz ani v povoleném náhradním okně | Doplňte pole **Kurz** ručně. |
| „Zůstatek pokladny je záporný" | Výdaje převýšily příjmy | Jen varování: zkontrolujte doklady, případně doplňte chybějící příjem. |
| Storno se nepovede, období je uzamčené | Zámek zasahuje i aktuální datum | Posuňte zámek v nastavení účetnictví. Jinak se protizápis datuje do prvního otevřeného data. |
| Storno úhrady zálohy se odmítne | Ze zálohy už vznikl finální doklad nebo daňový doklad k platbě | Nejdřív zrušte navazující doklad (hláška uvádí jeho číslo). |
| Rušení hotovostního vyrovnání faktury se zastaví chybou o období | Zápis je v uzavřeném období nebo za zámkem | Vyřešte pokladní doklad v otevřeném období, pak teprve fakturu (viz [§ 32.11.7](#32117-doklad-vznikly-z-faktury-hotovostni-vyrovnani)). |
| Úhradu cizoměnové faktury z pokladny aplikace odmítne | Měna, kurz nebo dřívější úhrada neodpovídají podporované kombinaci | Zkontrolujte měnu pokladny, skutečně vyplacenou částku a zůstatek faktury. Bankovní platbu evidujte přes banku. |
| Doklad nejde smazat | Zaúčtovaný doklad se maže jen s právem trvalého mazání | Použijte storno. |

## 32.11 Podrobnosti a pravidla

### 32.11.1 Číselník pokladen

Okno **Správa pokladen** se otevírá z nabídky **…** na stránce pokladny. Tabulka ukazuje u každé pokladny **Název**, **Analytický účet** (s názvem z osnovy), **Zůstatek**, přepínač **Výchozí**, **Vlastní číselná řada** a **Aktivní**. Všechny změny (úprava, nová pokladna, smazání) uložíte jedním tlačítkem **Uložit** ve spodní liště.

- **Výchozí.** Zaškrtnutím se pokladna nastaví jako výchozí pro nové doklady. Při uložení se příznak odebere ostatním pokladnám.
- **Vlastní číselná řada.** Pokladna čísluje PPD/VPD vlastní řadou s vlastním prefixem místo společné řady firmy. Přepnout jde jen v roce, ve kterém pokladna ještě nevydala žádné číslo.
- **Aktivní.** Neaktivní pokladna se v nabídkách pro nové doklady nenabízí, existující doklady zůstávají.
- **Smazání** je možné jen u pokladny **bez jediného dokladu**. Pokud už doklady má, použijte deaktivaci. Ikonou koše se pokladna označí ke smazání, smaže se až uložením.
- **Měna** se volí při založení a po vzniku pohybů ji nelze změnit.
- **Účet.** Nabízejí se jen aktivní účty s prefixem 211. V daňové evidenci se pole s účtem a měnou nezobrazuje (evidence nemá účtovou osnovu ani deník). U valutové pokladny je analytika volitelná; už používanou analytiku aplikace nepřevezme.

Každá pokladna musí mít **jinou analytiku 211** (ani neaktivní pokladna účet neuvolní).

> [!TIP]
> Pokud plánujete pokladnu jen dočasně vyřadit z provozu (například na konci roku), použijte deaktivaci. Smazání je vyhrazené pro omylem založené prázdné pokladny.

### 32.11.2 Hlavní stránka pokladny

Stránka `Peníze → Pokladna` zobrazuje:

- **Zůstatek vybrané pokladny** k aktuálnímu dni, název pokladny a analytický účet. U valutové pokladny je hlavní částka v její měně. Pod ní je korunová **Účetní hodnota** z deníku. Při záporné korunové hodnotě systém zobrazí červené upozornění „Zůstatek pokladny je záporný“. Jde o varování, které další práci neblokuje.
- **Výběr pokladny** (pokud jich firma má víc) v rozbalovací nabídce v hlavičce.
- Tlačítka **Příjem** a **Výdej** (zelené pro příjem, oranžové pro výdej), **Pokladní kniha** a v nabídce **…** položku **Správa pokladen**.

#### 32.11.2.1 Filtry a sloupce seznamu

V liště filtrů otevřete **Zobrazení**. V režimu **Tabulka s formulářem** uvidíte vedle seznamu formulář rozpracovaného
dokladu nebo detail již vystaveného dokladu. **Formulář** zobrazí vybraný doklad
přes celou šířku. **Uložit a nový** ukládá koncept a otevře další prázdný doklad.

Nad tabulkou dokladů jsou filtry: rozsah data (**Datum od**, **Datum do**, výchozí je běžící účetní rok, tedy kalendářní nebo hospodářský podle firmy), typ dokladu (příjem/výdej), stav (**Rozpracován**, **Vystaven**, **Stornován**) a fulltextové hledání v popisu. Filtry lze uložit jako uložený pohled; zobrazené sloupce a hustotu řádků lze upravit tlačítky Sloupce a Hustota (stejný mechanismus jako v ostatních tabulkových přehledech).

Dostupné sloupce: číslo dokladu, datum, typ (P/V), partner, popis, částka, vazba (odkaz na navázanou fakturu nebo účel dokladu), stav, DUZP, vytvořeno a kdo doklad vytvořil (poslední tři jsou ve výchozím zobrazení skryté).

Kliknutím na řádek se rozbalí detail dokladu: účel platby, IČ/DIČ partnera (jsou-li vyplněné), DUZP, název pokladny a u dokladu s DPH tabulka rozpadu základ/sazba/daň po jednotlivých sazbách. V detailu je také prokliknutí **Zobrazit v deníku** na konkrétní zápis (jen v podvojném účetnictví, daňová evidence deník nemá).

Přímý odkaz na pokladní doklad otevře doklad v jeho firmě. Pokud máte k firmě přístup, MyÚčto na ni přepne automaticky.

U každého řádku jsou ikony: **Upravit** a **Vystavit** (u rozpracovaného dokladu), **Tisk PDF** (u vystaveného nebo stornovaného), **Storno dokladu** (u zaúčtovaného) a **Trvale smazat doklad**. Stránka podporuje serverové stránkování (50 dokladů na stránku).

#### 32.11.2.2 Přílohy pokladního dokladu

V rozbaleném detailu je sekce **Přílohy** pro sken účtenky, paragonu nebo podepsaného pokladního dokladu. Příloha patří přímo k pokladnímu dokladu, takže ji lze připojit i ke konceptu a funguje stejně v podvojném účetnictví i v daňové evidenci.

- **Nahrát sken**: vybrané soubory (PDF nebo obrázek) se uloží do modulu Dokumenty a rovnou se k dokladu připojí.
- **Připojit dokument**: připojí soubor, který už v Dokumentech je (vyhledání podle názvu nebo obsahu).
- U každé přílohy je **náhled** (otevře soubor v nové záložce), stažení a **odpojení**. Odpojení soubor nemaže, jen zruší vazbu; soubor zůstává v Dokumentech.
- **Zobrazit originál**: ukáže první přílohu ve formátu PDF nebo obrázek přímo vedle detailu dokladu. Stejné tlačítko a sekci **Přílohy** má i formulář úprav rozpracovaného dokladu. U nového dokladu vyberete sken tlačítkem **Přiložit originál** v hlavičce formuláře: náhled se hned otevře vedle formuláře, soubor ale zůstává jen v prohlížeči a do Dokumentů se nahraje a k dokladu připojí až při uložení. Když formulář opustíte bez uložení, nic se nenahraje. Pokud se po uložení originál připojit nepodaří, doklad zůstane uložený a aplikace vás upozorní, ať originál nahrajete v úpravě nebo detailu dokladu. Umístění vpravo nebo pod formulářem přepnete v hlavičce náhledu, šířku změníte tažením rozhraní nebo šipkami na klávesnici a aplikace si volbu pamatuje (podrobně viz [§ 23.11.4](23_Prijate_faktury.md#23114-nahrani-dokladu-drag-and-drop-isdoc-a-limity)).

Obráceně lze pokladní doklad připojit i z detailu dokumentu v sekci **Souvisí s** (hledá se podle čísla dokladu, partnera nebo popisu). Připojit jde jen doklad téže firmy. Při smazání pokladního dokladu se jeho vazby na přílohy zruší, soubory samotné zůstanou v Dokumentech. Sekce se zobrazuje uživatelům s přístupem k modulu Dokumenty; nahrávat a připojovat mohou ti, kdo mají práva nahrát a přesunout dokument.

### 32.11.3 Hlavička dokladu a účel

Formulář nového dokladu se otevírá tlačítkem **Příjem** nebo **Výdej** z hlavní stránky pokladny, případně z rychlé akce v menu (ikona plus u položky Pokladna). Předvyplní se typ dokladu podle zvoleného tlačítka a aktuální nebo výchozí pokladna. Pokladní doklad ale může vzniknout i bez toho, že byste sem vůbec šli: přímo z editoru faktury volbou způsobu úhrady **Hotově** (viz [§ 32.11.7](#32117-doklad-vznikly-z-faktury-hotovostni-vyrovnani)).

Hlavička obsahuje typ dokladu (příjem **P**, výdej **V**), **Pokladnu** (z aktivních) a **Datum** (datum vystavení = datum pokladního pohybu). Číslo dokladu (řada `PPD-RRRR-####` / `VPD-RRRR-####`) se přiděluje **až při vystavení**, ne při rozepsání formuláře. Prefix a tvar čísla se nastavují v **Nástrojích → Číselné řady**, a to v obou účetních režimech (daňové evidenci se řady účetního deníku nenabízejí). Pokladna může mít i víc řad, například `HP` pro hotovostní účtenky vedle PPD pro úhrady faktur: další řadu založíte v číselníku řad ([§ 95.6.1](95_Multi_supplier.md#9561-ciselnik-rad-vic-rad-pro-jeden-druh-dokladu)) a v hlavičce dokladu ji pak vyberete v poli **Číselná řada**. Doklady všech řad jedné pokladny jsou v jedné pokladní knize a tvoří jeden zůstatek.

<!-- cols: 24 76 -->
| Typ | Dostupné účely |
|---|---|
| Příjem (PPD) | Prodej (tržba), Úhrada faktury, Úhrada přijaté faktury (= **vratka**), Převod, Ostatní |
| Výdej (VPD) | Nákup, Úhrada faktury (= **výplata dokladu k vyplacení**, jen se zapnutou volbou), Úhrada přijaté faktury, Převod, Ostatní, Výplata mzdy (pouze v korunové pokladně v daňové evidenci) |

**Výplata dokladu k vyplacení.** Se zapnutou volbou **Povolit vyúčtování s částkou k vyplacení** ([§ 95.5.6](95_Multi_supplier.md#958-krok-za-krokem-kopie-e-mailu-podekovani-za-uhradu-a-vyuctovani-k-vyplaceni)) nabídne VPD s účelem *Úhrada faktury* otevřené dobropisy a faktury se zápornou částkou k úhradě. Vyplácí se vždy celá částka k vrácení, zaúčtuje se MD 311 / D analytika pokladny a doklad se označí jako vyplacený. Storno nebo smazání VPD ho vrátí mezi otevřené. V daňové evidenci jde výplata do peněžního deníku jako záporný příjem.

U **valutové pokladny** jsou záměrně dostupné jen účely, které lze bezpečně zaúčtovat bez saldokontního nebo převodového protějšku: PPD **Prodej/Ostatní** a VPD **Nákup/Ostatní**. Úhrady faktur a převody přes 261 formulář nenabídne.

Podle zvoleného účelu se formulář mění:

- **Prodej / Nákup**: zobrazí se pole partner (s našeptávačem z evidence klientů), IČ a DIČ partnera. Volitelně lze doklad vystavit s DPH. U prodeje formulář připomíná, že existuje-li k prodeji faktura, má se použít úhrada faktury, jinak by DPH vzniklo dvakrát.
- **Úhrada faktury / Úhrada přijaté faktury**: zobrazí se našeptávač nezaplacených dokladů (vyhledávání podle čísla nebo partnera); po výběru dokladu se automaticky předvyplní partner (název, IČ a DIČ odběratele, u přijaté faktury dodavatele), popis a částka. Partnera jde přepsat, například když platí jiná osoba než odběratel. Uložíte-li doklad s prázdným partnerem, doplní se odběratel nebo dodavatel faktury. Při změně účelu se partner vymaže. U úhrady vydané faktury lze uhradit i částečnou částku (do výše zbývající k úhradě). U úhrady přijaté faktury (VPD) je nutné uhradit **celou zbývající částku najednou**, částka je po výběru dokladu uzamčená. Zbývající částkou se rozumí brutto snížené o **už uhrazenou zálohu** a o dřívější úhrady (bankovní i hotovostní); doklad, na kterém po záloze nic nezbývá, se v našeptávači vůbec nenabídne. Po zaúčtování se faktura označí jako uhrazená. U přijaté hotovostní úhrady zálohové faktury se stejně jako u bankovní platby automaticky připraví koncept daňového dokladu k částečné platbě, nebo koncept finální faktury při úplném uhrazení zálohy; v našeptávači jsou proto i **zálohové (proforma) faktury**, označené jako záloha. Našeptávač zobrazuje nejvýše 20 shod. Pokud jich odpovídá víc, dá to na konci seznamu vědět poznámkou, upřesněte hledání (například celým číslem dokladu). Korunová pokladna nabízí i **cizoměnové doklady**: vydanou fakturu (ne zálohovou) a dosud neuhrazenou přijatou fakturu nebo účtenku. Částka se u nich zadává v korunách a uzamčená není, viz [§ 32.6](#326-krok-za-krokem-uhrada-faktury-z-pokladny).
- **Převod** (v nabídce **Převod banka ↔ pokladna**): pokladní strana převodu hotovosti mezi bankou a pokladnou. Druhá strana (bankovní strana přes účet 261) vznikne z bankovního výpisu nebo ručním zápisem.
- **Ostatní**: pro případy, které nespadají pod žádný z předchozích účelů (například manko nebo přebytek pokladny). Pole **Co to je** nabízí předvolby, které protiúčet doplní podle kontace. Nesedí-li žádná, zvolte **Jiné - vyberu protiúčet ručně** a vyberte volný protiúčet z účtové osnovy (musí být jiný než účet vybrané pokladny). Protiúčet se vybírá polem s hledáním podle čísla účtu nebo části názvu. DPH u tohoto účelu není podporována.

### 32.11.4 DPH na pokladním dokladu

DPH lze zapnout pouze u účelů **Prodej** a **Nákup** (u úhrad faktur, převodů a ostatního je DPH vynuceně vypnuté, u úhrady faktury DPH nese už samotná faktura). Po přepnutí na **S DPH** se zpřístupní:

- **DUZP**, výchozí shodné s datem vystavení.
- **Rozpad DPH podle sazeb**: řádky se sazbou (nabízí se aktuální sazby větší než 0 z číselníku sazeb pro daný rok), základem a daní; celková částka rozpadu se musí **přesně** rovnat celkové částce dokladu.
- **Nárok na odpočet DPH a daň z příjmů**: jen u účelu **Nákup**, zadávají se na každý řádek rozpadu zvlášť. „Krácený nárok (poměrný §75)“ zpřístupní procento, kterým se odpočet zkrátí; „Krácený koeficientem (§76)“ bere roční koeficient nastavený za celou firmu. Volba daně z příjmů (**Daňově uznatelný náklad** / **Daňově neuznatelný náklad** / **Není náklad**) ovlivňuje jen DPFO/DPPO, na DPH nemá vliv. Výchozí stav je plný nárok a daňově uznatelný náklad.

  Volba se promítá do **výkazů DPH** stejně jako u přijaté faktury: výdajový doklad označený „bez nároku na odpočet" (reprezentace, osobní spotřeba) do Knihy DPH, přiznání ani kontrolního hlášení nevstoupí, krácený nárok § 75 se uplatní zadaným procentem a § 76 se vykáže ve sloupci „Krácený odpočet“. U **příjmového** dokladu je to tržba, na kterou se nárok na odpočet nevztahuje, tam se nastavení neuplatní.
- **Pořízení dlouhodobého majetku**: zaškrtávátko na řádku rozpadu, opět jen u účelu **Nákup**. Označí tu část základu, která připadá na majetek vymezený v § 4 odst. 4 (vozidlo, stroj); hodnota se v přiznání uvede navíc na **ř. 47** jako doplňující údaj, odpočet zůstává na ř. 40/41. Příznak je na řádku, ne na dokladu, protože jeden výdajový doklad běžně kombinuje pořízení majetku s drobným nákupem v jiné sazbě. U příjmového dokladu se nenabízí.

**Rozpad DPH ve valutové pokladně se zadává v měně pokladny.** Uloží se v korunách přepočtený kurzem dokladu, ale formulář ho při otevření rozpracovaného dokladu převede zpět, takže součet vždy sedí na částku v cizí měně.

> [!WARNING]
> U korunového nákupu (VPD) s DPH formulář z bezpečnostních důvodů blokuje částku **10 000 Kč včetně DPH a vyšší** (hranice zjednodušeného daňového dokladu). Od této částky zobrazí upozornění a doklad nelze zaúčtovat; vyšší částky je nutné vést jako přijatou fakturu a uhradit ji účelem „Úhrada přijaté faktury“. U valutového nákupu se tento korunový limit ve formuláři automaticky neposuzuje; použitelnost zjednodušeného dokladu je proto nutné zkontrolovat ručně podle CZK protihodnoty. U prodeje nad 10 000 Kč bez vyplněného DIČ partnera se zobrazí jen informativní upozornění (nejde o blokaci) kvůli evidenci pro kontrolní hlášení.

**DIČ protistrany patří do kontrolního hlášení jen v českém tvaru.** Pokladní prodej se zadanou českou sazbou DPH je tuzemské zdanitelné plnění (místo plnění je pult), a to platí i ve valutové pokladně, protože cizí měna sama o sobě daňový režim nemění. Nad prahem 10 000 Kč proto míří do oddílu A.4, kam patří výhradně české DIČ. Zadáte-li cizí VAT ID (například `DE123456789`), systém na to upozorní; buď je opravte, nebo pole nechte prázdné, doklad pak spadne do sumačního oddílu A.5. Nejde o blokaci.

### 32.11.5 Částka, popis a náhled zaúčtování

Povinná pole jsou **celková částka včetně DPH** (u úhrady přijaté faktury uzamčená) a **popis** (obsah účetního případu). V podvojném účetnictví se vpravo zobrazuje **živý náhled zaúčtování**: tabulka MD/D podle zvoleného účelu a částky, s účty a jejich názvy z osnovy. V daňové evidenci se náhled nezobrazuje (evidence žádný deníkový zápis nevytváří).

Ve valutové pokladně zadáváte částku v měně pokladny. Systém použije kurz ČNB k datu dokladu; není-li pro daný den dostupný, použije dostupný kurz v povoleném náhradním okně, jinak uložení odmítne. Pole **Kurz** lze vyplnit ručně (prázdné = kurz ČNB k datu vystavení); liší-li se od denního kurzu ČNB, zobrazí se upozornění. Do deníku se uloží korunový ekvivalent, zatímco na řádku 211 zůstane částka v cizí měně a použitý kurz. U rozpisu DPH zadáváte základ a daň v měně pokladny; jednotlivé řádky se převedou do CZK a jejich korunový součet musí přesně odpovídat zaúčtované částce.

Doklad uložíte dvojím způsobem. **Vystavit** doklad rovnou zaúčtuje a přidělí mu číslo. **Uložit jako koncept** doklad jen uloží jako **Rozpracován**, bez čísla a bez zaúčtování. U nového dokladu je navíc **Vystavit a další**: doklad vystaví a hned otevře nový prázdný doklad ve stejné pokladně, se stejným typem (příjem nebo výdej) a datem, takže více dokladů za sebou zapíšete bez návratu na seznam. Po vystavení se zobrazí číslo přiděleného dokladu a případná varování (například záporný zůstatek pokladny po zaúčtování).

> [!WARNING]
> **Limit plateb v hotovosti.** U dokladu nad **270 000 Kč** se zobrazí upozornění na zákon č. 254/2004 Sb., o omezení plateb v hotovosti. Platbu nad tento limit provedenou mezi týmiž osobami v jeden den je nutné uhradit bezhotovostně. Nejde o blokaci: doklad se uloží i zaúčtuje, upozornění jen připomíná povinnost plátce.

### 32.11.6 Přeúčtování a storno dokladu

V podvojném účetnictví rozbalte zaúčtovaný pokladní doklad v seznamu a zvolte
**Přeúčtovat**. Upravíte protiúčty a dimenze. Přeúčtování zachová číslo dokladu
i zápisu, datum, částky, účet pokladny, účty DPH a údaje EET. Původní kontace je
v detailu v části **Historie zápisu**.

Přeúčtovat lze v otevřeném a nezamčeném účetním období. U dokladu s DPH musí být
období plnění dosud nepodané. Akce vyžaduje právo upravovat pokladní doklady,
zapisovat do účetnictví a účtovat v deníku. Když je přeúčtování blokované, detail
ukáže důvod a nabídne **Otevřít storno**.

Při opravě částky, data nebo údajů EET použijte **Storno dokladu** (ikona zpětné
šipky u řádku v seznamu). Storno vyžaduje:

- **Důvod storna**: povinné textové pole, vloží se do popisu protizápisu.
- **Datum**: volitelné. Necháte-li je prázdné, protizápis se zaúčtuje **k datu původního zápisu**, takže oprava zůstane ve stejném období jako doklad. Na dnešní datum se posune jen tehdy, když je původní období uzamčené.

Po potvrzení systém vytvoří zrcadlový protizápis, doklad se označí jako stornovaný (v seznamu přeškrtnutý a ztlumený) a číslo dokladu zůstává v řadě obsazené (nedorovnává se). Pokud šlo o úhradu faktury, storno zruší i příslušný záznam úhrady a stav faktury/přijaté faktury se vrátí do předchozího stavu.

Doklad v **uzamčeném období** stornovat lze: protizápis se automaticky posune do prvního otevřeného data. Odmítne se jen tehdy, když zámek zasahuje i aktuální datum; pak je nutné nejdřív posunout zámek v nastavení účetnictví. O posunu data protizápisu systém informuje upozorněním hned po stornu, aby se rozdíl nezjistil až z deníku.

Druhé upozornění přijde, pokud je pokladna **po stornu v mínusu**, typicky když se stornuje příjmový doklad, ze kterého už byly vydané další výdajové doklady. Storno se tím nezastaví, ale je to signál, že navazující doklady je potřeba projít.

Storno **úhrady zálohové faktury**, ze které už vznikla finální faktura nebo daňový doklad k přijaté platbě, systém odmítne, takový doklad by po sobě zůstal vystavený. Zrušte proto nejdřív navazující doklad, teprve pak pokladní doklad; hláška uvede jeho číslo.

**Trvalé smazání** zaúčtovaného dokladu (na rozdíl od storna po sobě nenechá žádnou stopu a v číselné řadě zůstane díra, číslo se znovu nepoužije) vyžaduje samostatné právo **Uzavřít pokladnu a trvale mazat doklady**. Smazat lze jen doklad v otevřeném a neuzamčeném období. Smazání se odmítne také, když je řádek zápisu dokladu spárovaný s jiným zápisem v okruhu otevřených položek (okruh nejdřív zrušte v opisu účtu na záložce **Otevřené položky - párování**) nebo rozepsaný na doklady v saldokontu. Pro doklady, které už prošly přiznáním, použijte raději storno.

### 32.11.7 Doklad vzniklý z faktury (hotovostní vyrovnání)

Při hotovostní úhradě z detailu zálohy je v popisu pokladního dokladu **Úhrada zálohové
faktury** s číslem zálohy, takže je dohledatelná v deníku i v pokladní knize. Na daňovém
dokladu je v součtu uvedeno **Uhrazeno přijatou platbou** (v detailu i v PDF), odečet patří
až ke konečnému vyúčtování.

Pokladní doklad nemusí vzniknout jen tady. Zvolíte-li v editoru [vydané](15_Faktura_editor.md#1592-hlavicka) nebo [přijaté faktury](23_Prijate_faktury.md#231113-zpusob-uhrady-a-platba-hotove-z-pokladny) způsob úhrady **Hotově** a k tomu **pokladnu**, systém při vystavení (resp. uložení či přijetí) sám vystaví a zaúčtuje PPD nebo VPD s účelem *Úhrada faktury*, přesně takový, jaký byste tady vyplnili ručně. Faktura se tím stane uhrazenou.

Takový doklad se od ručního liší v jediné věci: **řídí ho faktura**.

- Zrušíte-li volbu v editoru faktury, doklad se **stornuje protizápisem** a evidovaná úhrada zmizí. Doklad i protizápis zůstávají v evidenci a v pokladní knize, aby číselná řada zůstala souvislá.
- Změníte-li na faktuře pokladnu, původní doklad se stornuje a v nové pokladně vznikne nový s **novým číslem** z její řady.
- Změna částky nebo data vystavení faktury se propíše stejně: starý doklad se stornuje a vznikne nový.
- U přijaté faktury se vyrovnává **zbytek k úhradě**, tedy brutto snížené o už uhrazenou zálohu a o dřívější úhrady. Doklad, na kterém po záloze nic nezbývá, se hotovostně nevyrovnává.
- U **cizoměnové faktury** (vydané i přijaté, včetně účtenky) vystaví vyrovnání korunový doklad na zbytek přepočtený kurzem dokladu. Platí se ke dni dokladu, takže kurzový rozdíl nevzniká. Platili-li jste jinou korunovou částkou, vyrovnání v editoru nepoužijte a doklad pořiďte ručně tady, se skutečnými korunami.
- **Ručně pořízeného dokladu se tenhle mechanismus nikdy nedotkne**, ani když je navázaný na tutéž fakturu. Rozlišují se v datech.

> [!WARNING]
> Rušit vyrovnání jde jen v **otevřeném účetním období** a mimo zámek účtování k datu. Jinak se pokus zastaví chybou „Účetní zápis dokladu je v období „…" - smazat lze jen doklad v otevřeném období.“, resp. „Daňové období je uzamčené; pokladní doklad v něm nelze zaúčtovat ani stornovat.“ Kvůli tomu pak nejde stornovat ani samotná faktura, nejdřív je potřeba vyřešit pokladní doklad.

Doklad vzniklý z faktury **nemá vlastní rozpad DPH**, daň nese sama faktura a úhrada ji neduplikuje. Zaúčtuje se tedy jen dvouřádkově, saldokonto proti pokladně (viz [§ 32.11.10](#321110-zauctovani-a-vazba-na-denik)). Analytika 211 se i tady bere z karty zvolené pokladny.

Hotovostní vyrovnání **nefunguje** u zálohových (proforma) faktur, u pravidelně a hromadně vystavovaných faktur, u cizoměnových záloh a daňových dokladů k platbě, u cizoměnových dokladů bez kurzu a u valutových pokladen; seznam s vysvětlením je v [§ 15.2.7](15_Faktura_editor.md#1592-hlavicka). Zálohu inkasovanou v hotovosti tedy pořiďte rovnou tady, účelem *Úhrada faktury*; pokladna umí i navazující daňový doklad k platbě.

### 32.11.8 Tisk pokladního dokladu

Ikona **Tisk PDF** u řádku v seznamu otevře PDF verzi dokladu (příjmový/výdajový pokladní doklad s označením PPD/VPD, číslem, údaji firmy, partnerem, datem vystavení a DUZP, částkou, účelem platby, rozpadem DPH u daňových dokladů a podpisovými bloky Vystavil/Schválil/Pokladník/Příjemce). Tisk je dostupný jen u dokladů, které už byly zaúčtovány (případně stornovány); u rozpracovaného dokladu nedává tisk smysl. Tisk je dostupný v obou účetních režimech.

Zaúčtovaný doklad k vydané faktuře vytisknete i přímo z jejího detailu tlačítkem **Tisk PDF** v rámečku **Uhrazeno pokladním dokladem** (u dobropisu **Vyplaceno pokladním dokladem**); tlačítko vidí jen uživatel s právem k pokladně.

U úhrady faktury uloženého bez partnera uvede PDF jako partnera odběratele, resp. dodavatele placené faktury. Uložený doklad se tím nemění.

U valutového dokladu PDF uvádí původní částku a měnu, korunový ekvivalent i použitý kurz. Tyto údaje před archivací zkontrolujte.

### 32.11.9 Pokladní kniha

Stránka **Pokladní kniha** (tlačítko na hlavní stránce pokladny) zobrazuje chronologický přehled všech pohybů na vybrané pokladně za zvolené období, obdobu výpisu z bankovního účtu, jen pro hotovost.

Nahoře lze zvolit pokladnu (pokud jich firma má víc), rozsah data (výchozí je od začátku kalendářního roku do dneška), typ dokladu (příjem/výdej), účel a fulltextové hledání přes popis, partnera a číslo dokladu. Tlačítkem **Zrušit filtry** se vrátí výchozí nastavení.

> [!TIP]
> Filtry zužují jen **vypsané řádky**. Počáteční a konečný zůstatek i obraty se počítají vždy za celé zvolené období, ne za výběr, jinak by kniha ukazovala zůstatek, který ve skutečnosti nikdy neplatil. Když je nějaký filtr aktivní, připomene to informační pruh nad tabulkou.

Čtyři souhrnné karty ukazují:

- **Počáteční zůstatek** k začátku období,
- **Příjmy celkem** za období,
- **Výdaje celkem** za období,
- **Konečný zůstatek** ke konci období (červeně, pokud je záporný).

U valutové pokladny jsou souhrnné karty a deníkové pohyby v korunové účetní hodnotě. Množstevní zůstatek v měně pokladny je vidět v přehledu pokladen; PPD/VPD a jejich PDF nesou obě hodnoty. Pokud je zůstatek kdekoli v zobrazeném období záporný, nad tabulkou se zobrazí výstražný pruh.

Řádky obsahují datum, číslo dokladu (proklik zpět na doklad v seznamu), typ (P/V), partnera, popis, účel (skrytý ve výchozím zobrazení), DUZP (skrytý), odkaz na zápis v deníku (skrytý, jen podvojné účetnictví), příjem, výdej a průběžný zůstatek po každém řádku. První řádek tabulky zobrazuje počáteční zůstatek období. Tlačítkem **Nejnovější nahoře** se pořadí otočí: nejnovější pohyb je nahoře, počáteční zůstatek se přesune na konec tabulky a zůstatek u řádku zůstává zůstatkem po tomto pohybu; aplikace si volbu pamatuje a PDF knihy zůstává chronologické. Sloupce a hustotu řádků lze upravit stejně jako u ostatních tabulek v aplikaci.

Zdrojem pravdy pro zůstatek je vždy **účetní kniha** (zaúčtované obraty na analytice pokladny), nikoli součet pokladních dokladů. Pokud by na účet pokladny vznikl i ruční zápis mimo pokladní doklady, projeví se v knize s prázdným popisem vazby, ale zůstatek zůstává konzistentní.

Tlačítko **PDF knihy** vygeneruje tiskovou sestavu za celý zvolený rozsah data (bez stránkování, ale s uplatněnými filtry, aby odpovídala obrazovce) s hlavičkou pokladny, počátečním a konečným zůstatkem a přehledem příjmů a výdajů. Je vhodné jako podklad k roční uzávěrce nebo pro kontrolu a funguje v podvojném účetnictví i v daňové evidenci.

> [!TIP]
> Přehled hotovostních pohybů za delší období (například pro účetní uzávěrku) získáte exportem PDF z pokladní knihy: obsahuje kompletní chronologický přehled včetně počátečního a konečného zůstatku bez stránkování.

### 32.11.10 Zaúčtování a vazba na deník

V podvojném účetnictví se každý zaúčtovaný pokladní doklad promítá standardním způsobem do [Účetního deníku](52_Ucetni_denik.md). Konkrétní účtovací předpis (MD/D) se liší podle účelu dokladu:

| Účel | Zaúčtování (zjednodušeně) |
|---|---|
| Prodej (PPD) | MD Pokladna (211) / D Tržby (602) + DPH na **343.200** (výstup) |
| Nákup (VPD) | MD Náklad (501) + DPH na **343.100** (vstup) / D Pokladna (211) |
| Úhrada vydané faktury | MD Pokladna (211) / D Pohledávky (311) |
| Úhrada vydané zálohové faktury | MD Pokladna (211) / D Přijaté zálohy (324) |
| Úhrada přijaté faktury (VPD) | MD Závazky (321) / D Pokladna (211) |
| Vratka úhrady přijaté faktury (PPD) | MD Pokladna (211) / D Závazky (321) |
| Převod - příjem z banky | MD Pokladna (211) / D Převody mezi účty (261) |
| Převod - odvod do banky | MD Převody mezi účty (261) / D Pokladna (211) |
| Ostatní | volný protiúčet podle zvoleného účtu |

Firmy s analytikami DPH ([§ 66.8.5](66_Ucetni_osnova.md#6685-analytiky-dph-343100-343200-a-343900)) účtují daň z pokladních dokladů na **343.100** (vstup) a **343.200** (výstup), takže hotovostní doklady vstupují i do měsíčního zúčtování DPH ([§ 66.8.6](66_Ucetni_osnova.md#6686-mesicni-zuctovani-dph)). Firma, která analytiky nemá, účtuje na syntetický účet **343**.

Strana účtu 211 v zápisu vždy odpovídá konkrétní analytice zvolené pokladny. Z detailu dokladu i z řádku pokladní knihy lze prokliknout přímo na odpovídající zápis v deníku. V daňové evidenci žádný deníkový zápis nevzniká, pokladní pohyb se eviduje jen v rámci pokladny samotné (kasová báze).

**Úhrada nebo vratka faktury v Kč.** Pokladní doklad vyrovná saldokontní účet z předpisu faktury. Má-li vydaná faktura předpis například na 311.300, použije se tato analytika i při úhradě. U dokladu bez předpisu se použije účet z předkontace úhrady. Proforma se účtuje jako přijatá záloha.

**Úhrada cizoměnového dokladu z korunové pokladny.** Saldokonto se odúčtuje v účetní hodnotě dokladu, tedy uhrazenou částkou v měně dokladu krát kurz, kterým byl doklad zaúčtovaný. Pokladna 211 nese skutečně přijaté nebo vydané koruny a rozdíl je realizovaný kurzový rozdíl: **563 Kurzové ztráty** nebo **663 Kurzové zisky** (účty z kontací kurzových rozdílů). Je to stejné zaúčtování jako u korunové bankovní platby cizoměnové faktury. Saldokontní řádek nese měnu, kurz a částku v cizí měně, takže závěrkové přecenění s uhrazenou částkou počítá správně. Příklad: přijatá faktura 1 000 EUR zaúčtovaná kurzem 24 (závazek 24 000 Kč) uhrazená 24 500 Kč:

| MD | D | Částka |
|---|---|---|
| 321 Dodavatelé | 211 Pokladna | 24 000 Kč (1 000 EUR × 24) |
| 563 Kurzové ztráty | 211 Pokladna | 500 Kč |

U účtenky se závazek odúčtuje z účtu, na kterém vznikl (například 325). Vydaná faktura 1 000 EUR (kurz 24) uhrazená 24 500 Kč se zaúčtuje MD 211 24 500 Kč / D 311 24 000 Kč a D 663 500 Kč. Úhrada nemění daňovou evidenci DPH, daň nese faktura. Storno dokladu zruší protizápisem i kurzový rozdíl. V daňové evidenci se do peněžního deníku zapíše skutečná korunová částka.

U valutové pokladny jsou všechny deníkové řádky vedené v CZK a řádek analytiky 211 navíc obsahuje měnu, kurz a cizí částku. Díky tomu ji závěrková kontrola kurzových pozic zahrne mezi účty k přecenění. Samotné PPD/VPD typu Prodej, Nákup a Ostatní se zaúčtují automaticky stejně jako korunové doklady, včetně rozpadu DPH; nejde o pouhý evidenční záznam čekající na ruční deník.

**Vratka úhrady.** Účel **Úhrada přijaté faktury** na *příjmovém* dokladu (PPD) znamená, že dodavatel vrací hotovost, za vrácené zboží nebo přeplatek. Účtuje se opačným směrem (MD 211 / D 321, u zálohové faktury MD 211 / D 314), vrací se **libovolná část** (na rozdíl od úhrady, která musí být v plné výši) a nesmí přesáhnout to, co je na faktuře zaplaceno, jinak by na účtu 321 vznikl debetní zůstatek. Našeptávač v tomhle režimu nabízí faktury, na kterých už úhrada visí, ne ty nezaplacené. Pokud vratka odkryje neuhrazenou část, faktura se vrátí ze stavu *uhrazena*; v peněžním deníku vratka **snižuje daňový výdaj**.

**Vratka zálohy po zaúčtování konečné faktury.** Vratka ve stejném účetním období sníží zúčtování 321/314 v zápisu konečné faktury sama. Patří-li faktura do dřívějšího nebo uzamčeného období, její zápis se nemění a pokladna po zaúčtování vratky zobrazí upozornění. Zaúčtujte pak ve výši vratky interní doklad **314 MD / 321 D** k datu vratky ([§ 60](60_Saldokonto.md)): záloha se tím vyrovná a závazek z faktury zůstane otevřený v částce, kterou dodavatel vrátil.

**Zálohová přijatá faktura.** Pokud u účelu **Úhrada přijaté faktury** vyberete zálohovou (proforma) přijatou fakturu, zaúčtuje se místo saldokonta 321 jako **poskytnutá záloha: MD 314 Poskytnuté zálohy / D 211 Pokladna**. Když později zaúčtujete vyúčtovací fakturu vázanou na tuto zálohu, zápis automaticky doplní i zúčtovací řádek (321/314) ve výši skutečně zaplacené zálohy, viz [Přijaté faktury § 23.11.16](23_Prijate_faktury.md#231116-propojeni-zalohy-s-vyuctovaci-fakturou-proti-dvojimu-zapocteni).

### 32.11.11 Omezení a tipy

- Valutová pokladna je dostupná jen v podvojném účetnictví. Podporuje samostatný hotovostní Prodej, Nákup a Ostatní, nikoli úhradu faktury. Cizoměnovou fakturu nebo účtenku uhraďte z **korunové pokladny** korunami, s kurzovým rozdílem (viz [§ 32.6](#326-krok-za-krokem-uhrada-faktury-z-pokladny)).
- Z korunové pokladny nejde korunami uhradit cizoměnovou zálohovou fakturu, daňový doklad k platbě, částečně uhrazený přijatý doklad, vratku ani výplatu dokladu k vyplacení v cizí měně. Zaúčtujte je přes banku.
- Převod mezi valutovou pokladnou a bankou nebo jinou pokladnou přes účet 261 není podporovaný. Různé měny vyžadují doložený kurz a kurzový rozdíl; zaúčtujte je ručně v deníku.
- Úhradu přijaté faktury z pokladny lze provést jen v plné zbývající výši; částečné úhrady přijatých faktur hotově systém nepodporuje. Zbývající výše je brutto snížené o uhrazenou zálohu a o dřívější úhrady.
- Trvalé smazání zaúčtovaného dokladu vyžaduje samostatné právo **Uzavřít pokladnu a trvale mazat doklady**. Běžné právo na pokladní doklady na to nestačí; standardní cestou k opravě je storno.
- Z korunové pokladny lze uhradit jen korunovou fakturu; z valutové pokladny není účel úhrady faktury dostupný ani pro fakturu ve stejné měně.
- Korunový daňový doklad při nákupu (VPD) formulář blokuje od 10 000 Kč včetně DPH. U valutového VPD kontrolujte limit ručně podle korunové protihodnoty.
- Vystavený doklad se needituje ani nemaže, jedinou opravou je storno s uvedením důvodu a případné vystavení nového dokladu. Výjimkou je rozpracovaný doklad (lze ho upravit i smazat) a doklad vzniklý z faktury ([§ 32.11.7](#32117-doklad-vznikly-z-faktury-hotovostni-vyrovnani)), který faktura umí zase zrušit.
- Hotovostní vyrovnání z editoru faktury neumí zálohové faktury, pravidelné a hromadně vystavované faktury ani valutové pokladny; ty se hradí ručním dokladem tady.
- Smazat lze jen pokladnu bez jediného dokladu; jinak nabídne systém deaktivaci.
- Výdajové doklady bez DPH očíslované v jiném pořadí, než jsou data úhrady, srovnáte v nabídce „…" volbou **Přečíslovat podle data**. Příjmové doklady, doklady s DPH a doklady evidované v EET si číslo nechávají, viz [Přijaté faktury, přečíslování](23_Prijate_faktury.md).

## 32.12 Související kapitoly

- [Účetní deník](52_Ucetni_denik.md) - zápisy pokladních dokladů.
- [Vydané faktury, editor](15_Faktura_editor.md) - způsob úhrady Hotově.
- [Přijaté faktury](23_Prijate_faktury.md) - hotovostní úhrada přijatých faktur.
- [Účtová osnova](66_Ucetni_osnova.md) - analytiky 211 a analytiky DPH.
- [Banka](29_Banka.md) - převody mezi bankou a pokladnou.
