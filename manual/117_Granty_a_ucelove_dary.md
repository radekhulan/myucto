# 117. Granty a účelové dary

V podvojném účetnictví podle vyhlášky 504 otevřete **Účetnictví → Granty a účelové dary**. Přehled spojuje poskytovatele, smluvní účel a schválený rozpočet s účetně doloženým zdrojem a skutečným použitím v potvrzeném daňovém posouzení.

Stránka má dvě záložky. **Průběžné čerpání** je pracovní evidence, do které během roku přiřazujete přijaté výnosy a nákladové řádky k jednotlivým zdrojům ([117.6](#1176-prubezne-cerpani)). **Potvrzené zdroje (J6)** obsahují potvrzené účelové zdroje a jejich použití v daňovém posouzení, popsané v oddílech 117.1 až 117.5.

## 117.1 Příprava účetního zdroje

Nejprve zaúčtujte příjem nebo nárok na dotaci či dar běžným účetním postupem. Výsledkové řádky musí mít druh činnosti, činnost a předběžný daňový režim. V daňovém posouzení období doložte právní titul příjmu. U daru potvrďte volbu osvobození a odpovídající účel. Potvrzená volba osvobození zůstává součástí historie a pravidla její změny popisuje [72.13](72_Uzaverka.md#7213-danove-posouzeni-cinnosti-v-ramci-504).

Ve výběru nového zdroje jsou aktuálně potvrzené provozní dotace a dary. Zdrojem financování může být výnos zaúčtovaný ručně, z banky, pokladny, vydané nebo přijaté faktury či ostatní položky, včetně ručního zúčtování daru z fondu (911/648). Výnos, který zaúčtoval jiný modul (například rozpuštění časového rozlišení, uzávěrka nebo zúčtování z modulu fondů), zdrojem není: zúčtování z modulu fondů krátí náklad, na který čerpá, samo. Doložené opravy příjmu patří do téhož zdrojového celku. Přehled jejich hodnoty sčítá v čisté účetní částce.

## 117.2 Potvrzení účelu a rozpočtu

Vyberte otevřené účetní období a zvolte **Nový účelový zdroj**. Vyberte konkrétní účetní zdroj a poskytovatele nebo dárce. Poskytovatele můžete vyhledat podle názvu či jména.

Vedete-li zdroj už v záložce **Průběžné čerpání**, vyberte ho v poli **Předvyplnit z průběžného čerpání**. Aplikace vyplní název, druh, poskytovatele, rozpočet, období a smlouvu, podle výnosů zdroje najde potvrzený účetní zdroj a činnosti i účty převezme z přiřazených nákladů. Zdroj bez nákladů použije své podmínky. Účel a důvod revize doplňte sami a předvyplněné údaje zkontrolujte. Nabízejí se aktivní zdroje období, které ještě nejsou přiřazené k potvrzenému zdroji. Účetní zdroj se vybere automaticky jen při úplné shodě výnosových řádků s jediným zdrojem v posouzení. Při částečné shodě nebo rozdělení mezi více zdrojů zkontrolujte výnosy a vyberte zdroj ručně. Druh zdroje platí podle posouzení; je-li v Grantech jiný, formulář to napíše. Změníte-li potom období, předvyplněné údaje, které jste neupravili, se vymažou.

Vyplňte název, účel, odkaz na smlouvu nebo rozhodnutí, schválený rozpočet, časové rozmezí způsobilých nákladů, druhy činností a nákladové účty. Podmínky musí odpovídat doloženému titulu. Uveďte důvod revize a otevřete náhled.

Náhled ukazuje účetně doloženou částku, rozpočet, potvrzené použití a nevyčerpaný rozpočet. Rozpočet může zahrnovat i dosud nečerpanou část schváleného titulu. Ověřte podklady a výslovně potvrďte revizi. Potvrzování podmínek vyžaduje oprávnění k účetní uzávěrce a přihlášenou
relaci, případně API token s [Plným zápisem](103_API.md#103973-plny-zapis-tokenem-systemwrite).

## 117.3 Skutečné použití

Přes **Posoudit daň a použití zdroje** otevřete daňové posouzení vybraného období. Vazbou financování spojte zdroj s konkrétním kladným nákladem a doložte použitou částku. Posouzení kontroluje čistý zdroj po opravách, předchozí použití i čistou nákladovou částku. Náklad s dobropisem nebo stornem spojte s jeho opravou ve fondu nákladů. Opravy nákladů, na které letos nečerpáte, patří do samostatného fondu nákladů jen z oprav. Obojí popisuje [§ 72.13](72_Uzaverka.md#7213-danove-posouzeni-cinnosti-v-ramci-504).

U evidovaného účelového zdroje se navíc kontroluje jeho rozpočet, datum nákladu, druh činnosti a účet. Rozpočet je společný pro všechna účetní období. Způsob vyloučení financované daňově uznatelné části nákladu vychází ze stejného potvrzeného posouzení.

Přehled zdroje čte toto potvrzené použití přímo, ať bylo posouzení potvrzené klasicky, nebo stránkovanou cestou J6. Stránkované posouzení se ověřuje proti otisku dnešních účetních podkladů a čte se po ověřených stránkách. Je-li některé předchozí období posouzené stránkovaně, starší klasické posouzení navazujícího období se v přehledu ukáže jako neaktuální; potvrďte je znovu stránkovanou cestou. Samotné potvrzení účelu ani prohlížení přehledu nevytváří účetní zápis.

## 117.4 Opravy a nové revize

Při změně smluvních podmínek zvolte u zdroje **Nová revize podmínek**. Původní poskytovatel a původ zdroje zůstávají zachované. Nové podmínky musí dál připouštět již potvrzené použití. Rozpočet nelze snížit pod čerpanou částku.

Po doloženém záporném opravném řádku zdroje nejprve potvrďte jeho návaznost v daňovém posouzení. Účelové podmínky a rozpočtový limit dál platí. Nová revize evidence následně převezme také opravu zdroje. Náhled ukáže novou čistou účetní částku.

Změna účetnictví nebo odvolání posouzení se v přehledu projeví upozorněním. Dřívější potvrzené částky zůstávají dohledatelné; neaktuální podklady vyžadují kontrolu. Při neověřeném výsledku odeslání obnovte přehled, nebo výslovně opakujte stejné potvrzení. Stejný požadavek nevytvoří další revizi.

## 117.5 Kontrolní podklady a dary

Přehled uvádí název a účel zdroje, historické údaje poskytovatele, rozpočet, účetně doloženou hodnotu a čerpání. Detail použití ukazuje konkrétní datum, nákladový účet, částku, podklad a aktuálnost potvrzení.

U daru jsou dostupné také původní účetní řádky s datem a částkou včetně oprav a potvrzená volba osvobození. Tyto podklady slouží ke kontrole evidence a k přípravě potvrzení externím nástrojem. Použitý kontakt poskytovatele archivujte; jeho historická vazba brání smazání.

Pro potvrzení o daru nabízí REST API a MCP server čtení ověřitelných podkladů zdroje z potvrzeného stránkovaného posouzení J6: datum a částku přijetí daru, právní titul, rozhodnutí o osvobození se zákonným kódem, souhrn čerpání a jednotlivé čerpané náklady. Dárce je uveden jen identifikátorem kontaktu; volné texty a důkazy se nevracejí. Text potvrzení ani dopis aplikace netvoří, připraví je externí nástroj nad těmito podklady. Podrobnosti jsou v kapitolách [REST API](103_API.md) a [MCP server](105_MCP_server.md).

## 117.6 Průběžné čerpání

Záložka **Průběžné čerpání** slouží k evidenci čerpání v průběhu roku, ještě před daňovým posouzením. Daňový výpočet J6 z ní sám nečte a potvrzené zdroje nemění; do konceptu posouzení ji převezmete na vyžádání (viz [Převzetí do daňového posouzení](#prevzeti-do-danoveho-posouzeni)). Nevytváří ani účetní zápis.

Vyberte účetní období a zvolte **Nový zdroj**. Vyplňte poskytovatele, druh zdroje, název, číslo smlouvy nebo rozhodnutí, schválený rozpočet a období způsobilosti. Druhy činnosti a nákladové účty jsou nepovinné; pokud je vyplníte, nabídka nákladů je respektuje. Odpovídá-li zdroj už potvrzenému zdroji J6, můžete ho k němu přiřadit.

Tlačítkem **Přidat výnos** v detailu zdroje vyberte zaúčtovaný řádek přijaté dotace nebo daru na účtu třídy 6. Zdroj může mít více výnosových řádků (splátek), jeden výnosový řádek ale patří jen jednomu zdroji. Tlačítkem **Přidat náklady** vyberte zaúčtované nákladové řádky téhož období a u každého částku, kterou zdroj nese. Jeden náklad mohou nést i dva zdroje, dohromady nejvýše do výše řádku. Součet přiřazených nákladů nesmí překročit rozpočet; aplikace v takovém případě uloží všechny vybrané řádky, nebo žádný, a ukáže zbývající částku.

Souhrn zdroje ukazuje rozpočet, zaúčtovaný výnos, přiřazené a doložené náklady, zůstatek rozpočtu a vazby, které vyžadují kontrolu. U nákladu z přijaté faktury je pro informaci uveden stav její úhrady.

Evidence nebrání opravám v účetnictví. Když se nákladový nebo výnosový řádek po přiřazení přeúčtuje, stornuje nebo změní, vazba zůstane a ukáže se ke kontrole i s důvodem. Ke kontrole se ukáže také náklad z přijaté faktury, ke které je zaúčtovaný dobropis (i když vznikl už před přiřazením; nabídka nákladů na něj upozorní), a náklad, jehož podmínky zdroj po úpravě už nesplňuje. Po přeúčtování zvolte **Navázat znovu** a vyberte aktuální řádek téhož zápisu nebo téhož dokladu se stejným účtem; nabídka pracuje i po odúčtování a novém zaúčtování dokladu. U dobropisu upravte částku a vazbu potvrďte stejným tlačítkem. Po stornu se nabídne řádek nového zápisu téhož dokladu, pokud doklad znovu zaúčtujete (například oprava převzatého dokladu); jinak vazbu odeberte.

Pracovní evidence potvrzené zdroje J6 neodečítá. Výnos, který je i v potvrzeném zdroji, a náklad, který potvrzený zdroj J6 už čerpá, jsou jen označené upozorněním. Odebrání vazby i zrušení zdroje vyžaduje důvod. Zdroj s přiřazenými náklady zrušit nelze.

Každá změna se zapisuje do **Historie změn** zdroje i do auditní stopy. Upravit evidenci může uživatel s právem zápisu do účetnictví z přihlášené relace; v uzavřeném účetním období je evidence jen ke čtení.

### Náklady z dimenzí

Označujete-li náklady [dimenzemi](114_Dimenze.md), může si je zdroj brát sám a ručně je nepřiřazujete. Ve formuláři zdroje rozbalte **Náklady z dimenzí** a zadejte:

- **Náklady akce**: hodnota, kterou nesou všechny náklady podporované akce nebo projektu. Platí i pro podřízené hodnoty. Víc hodnot téže dimenze znamená kteroukoli z nich, hodnoty různých dimenzí musí platit zároveň.
- **Hrazeno ze zdroje**: nepovinné zúžení na část nákladů akce, kterou platí tento zdroj, například středisko dotace.
- **Účty nákladů akce**: nepovinné, prázdné znamená všechny nákladové účty.
- **Nejvyšší podíl dotace**: procento z nákladů akce, nebo podíl podle rozpočtu akce (schválený rozpočet dotace ÷ rozpočet akce).

Po uložení podmínek se náklady řídí dimenzemi na dokladech. Opravíte-li dimenzi na faktuře, opraví se zdroj i Výsledovka. Do nákladu se započtou dobropisy, storna a další opravy navázané na původní doklad. Rozhoduje datum původního dokladu: dobropis přijatý po konci platnosti zdroje, ale ve stejném účetním období, částku původní faktury sníží. Opravu v pozdějším účetním období aplikace jen oznámí a výsledek nezmění.

**Uznatelná dotace** je nejnižší ze schváleného rozpočtu, podílu na nákladech akce a částky hrazené ze zdroje. Souhrn ukáže všechny a označí tu, která určuje výši. **K vrácení** nebo **K doplacení** je rozdíl mezi zaúčtovaným výnosem zdroje a uznatelnou dotací; výnos je částka z výnosového účtu, ne z banky.

*Příklad: schválený rozpočet i zaúčtovaná dotace 60 000 Kč, nejvýše 60 % nákladů akce. Náklady akce jsou 80 000 Kč, ze zdroje je hrazeno 50 000 Kč. Podíl je 48 000 Kč, uznatelná dotace 48 000 Kč a k vrácení je 12 000 Kč.*

Dokud některý doklad čeká na rozhodnutí, je uznatelná dotace označená **zatím** a částka k vrácení se neukáže. Souhrn vyjmenuje, co zbývá vyřešit, a tlačítko **Ukázat** vede na první takový doklad.

- **K dořešení**: oprava dokladu nemá dimenze, ze kterých by plynulo, zda patří zdroji. Otevřete doklad a dimenzi doplňte. Když doklad upravit nejde, zadejte ruční částku. Má-li zdroj podíl, vyplňte i náklady akce.
- **Zdroje dohromady čerpají víc, než náklad unese**: aplikace jmenuje ostatní zdroje a název vede na jejich detail. Upravte částku nebo podmínku jednoho z nich.
- Šedé poznámky jen vysvětlují výsledek a nic po vás nechtějí, například sleva na účtu, který zdroj nehradí.

#### Ruční částka dokladu

Kde zdroj hradí jinou částku, než plyne z dimenzí, zvolte u dokladu **Upravit částku**. Tlačítkem **Přidat náklady** zadáte ruční částku i u dokladu, který podmínkám neodpovídá. Ruční částka platí pro jeden doklad a účet a nahradí výpočet z dimenzí. Zadejte proto, kolik má zdroj z dokladu a účtu hradit celkem. Nula s důvodem doklad vyřadí. Pole **Náklady akce** nechte prázdné, mají-li se dál počítat z dimenzí. **Zrušit ruční částku** vrátí výpočet z dimenzí. Změní-li se doklad, než ruční částku uložíte, uložení se zastaví. Zadané hodnoty zůstanou a u změněných údajů uvidíte i původní částku. Jen u dokladu vybraného přes **Přidat náklady** se částka vymaže a zadáte ji znovu.

*Mzda opravená po konci platnosti: dotace platí do 30. 6. a hradí červnovou mzdu 30 000 Kč. V červenci se mzda opraví o −2 000 Kč. Oprava mzdy je samostatný zápis s vlastním datem, které je mimo platnost zdroje, proto zdroj ukazuje dál 30 000 Kč. U červnové mzdy zadejte ruční částku 28 000 Kč a důvod.*

#### Přesun nákladu na jinou akci

Patří-li náklad jiné akci, změňte dimenzi na původním dokladu nebo doklad přeúčtujte. Nepřesouvejte ho samostatným interním dokladem: aplikace neví, že oba doklady patří k sobě, a u zdrojů, které se překrývají, hlásí čerpání nad náklad. Interní doklad v takovém případě zrušte a původní doklad přeúčtujte.

*Příklad: faktura 1 000 Kč má akci Tábor a interní doklad ji přesune na akci Výprava. Jeden zdroj hradí jen Tábor, druhý Tábor i Výpravu. Prvnímu vyjde 1 000 − 1 000 = 0 Kč a druhému 1 000 Kč, na faktuře ale čerpají oba, a proto je ke kontrole. Když na faktuře prvnímu zdroji zadáte ruční nulu, interní doklad mu dál ubírá a vyjde −1 000 Kč. Správný postup je interní doklad zrušit a na faktuře změnit akci.*

#### Náhled změny

Zdroj s náklady z dimenzí se ukládá přes náhled. Ukáže hrazenou částku, náklady akce a uznatelnou dotaci dnes a po změně. Uloží se až tlačítkem **Potvrdit změnu**; u velkých období výpočet trvá několik sekund.

- Zapnete-li podmínky u zdroje s přiřazenými náklady, přiřazení nahradí dimenze. Kde se částka liší, zůstane jako ruční. O vazbách ke kontrole rozhodnete sami.
- Když změna některé ruční částce ubere, zvolte u ní **ponechat**, nebo **zrušit**; jde to i pro všechny najednou.
- Když podmínky vypnete, ponechaná ruční částka se převede na běžné přiřazení. Jde to jen u dokladu, který má na účtu jediný řádek nákladu s dost velkou volnou částí, jinak ji zbývá zrušit.

Pokud dimenze přestanou být dostupné, zdroj si uchová původní podmínky. Chcete-li náklady přiřazovat ručně, v úpravě zdroje zvolte **Přejít na ruční přiřazování**. V náhledu zkontrolujte dopad na úhrady a uznatelnou dotaci. Potvrzením odstraníte podmínky akce i omezení podílu zdroje.

Částky náhledu platí k okamžiku výpočtu, po uložení detail ukáže aktuální. Změní-li se mezitím ruční částky nebo přiřazení, o kterých rozhodujete, náhled se spočítá znovu a rozhodnutí u nezměněných řádků zůstanou. Zdroj s ručními částkami jde zrušit až po jejich zrušení.

V přehledu se náklady zdrojů z dimenzí dopočítávají postupně. Má-li firma takový zdroj, hledá se i v nabídce nákladů po částech: řádky přibývají, hledání můžete zastavit a později v něm pokračovat.

### Položky rozpočtu

Omezuje-li poskytovatel, kolik z dotace smí jít na některé náklady, rozbalte ve formuláři zdroje **Položky rozpočtu** a přidejte je. Jde to u zdroje s náklady z dimenzí i u zdroje, kterému náklady přiřazujete ručně. Položka má název, jeden nebo víc účtů a limit:

- **Limit v Kč**, nebo **Limit v % ze schváleného rozpočtu**. Vyplníte-li oba, platí nižší. Procento se zaokrouhluje na haléře dolů.
- Účet zahrnuje i své analytické účty. Má-li analytický účet vlastní položku, patří do ní. Stejný účet ve dvou položkách zadat nejde, stejně jako položku, do které nepatří žádný způsobilý účet zdroje.

Souhrn zdroje ukáže u každé položky, kolik je z ní hrazeno, její limit a kolik zbývá, nebo kolik je **přes limit**. Náklady mimo položky jsou na zvláštním řádku a limit nemají. Řádek **Hrazeno po limitech položek** nahradí při určení uznatelné dotace částku hrazenou ze zdroje.

*Příklad: k předchozímu příkladu přidáte položku Materiál s účtem 501 a limitem 30 % z 60 000 Kč, tedy 18 000 Kč. Z 50 000 Kč hrazených ze zdroje je materiál 21 000 Kč, přes limit jsou 3 000 Kč. Hrazeno po limitech je 47 000 Kč, uznatelná dotace 47 000 Kč a k vrácení je 13 000 Kč.*

Limity mění jen uznatelnou dotaci a částku k vrácení. Hrazeno, **Doloženo**, zbývající rozpočet i soupiska dokladů obsahují celé částky. Dobropis sníží náklad položky dřív, než se limit použije. Vyžaduje-li některý náklad nebo výnos kontrolu, je uznatelná dotace označená **zatím**.

Zdroj s položkami se ukládá přes stejný náhled jako zdroj s náklady z dimenzí.

### Převzetí do daňového posouzení

Čerpání nemusíte do daňového posouzení opisovat. V uzávěrce otevřete koncept posouzení, záložku **Fondy a skupiny** nebo **Použití prostředků**, a zvolte **Převzít z průběžného čerpání**. Postup popisuje kapitola [72. Uzávěrka](72_Uzaverka.md).

Převezme se uznatelná dotace, nejvýše však přijatá částka. U zdroje s ručně přiřazenými náklady bez položek rozpočtu se převezmou přiřazené částky, které jsou v pořádku.

Jakmile je posouzení období potvrzené, souhrn zdroje ukáže řádek **Převzato do J6** s částkou. Upozorní také, že posouzení má jinou částku než dnešní čerpání, nebo že už není aktuální, protože se od něj změnilo účetnictví. Spojíte-li v posouzení výnosy dvou zdrojů do jednoho fondu, bude v částce u obou čerpání celého fondu s poznámkou, že ho na jednotlivé zdroje rozdělit nejde; s čerpáním zdroje se pak neporovnává. Samotné čerpání se tím nemění.

Liší-li se součet nebo náklady, ze kterých je složený, uvidíte rozdíl i u jednotlivých nákladů: pod nákladem je částka z potvrzeného posouzení, nebo poznámka, že v něm není. Náklady, které má posouzení navíc a zdroj je v Grantech už nenese, jsou vypsané pod souhrnem. Je-li uznatelná dotace nižší než přiřazené náklady, má posouzení u nákladu méně i jen proto, že se dotace na náklady rozdělila. U takového zdroje, a také u zdroje s dobropisem bez vazby na fakturu, se částky jednotlivých nákladů porovnat nedají. Aplikace pak napíše jen to, že odpovídá **součet**, a upozorní na náklad, který v posouzení chybí nebo přebývá.

## 117.7 Soupiska dokladů zdroje

Tlačítko **Soupiska dokladů** stáhne XLSX se seznamem dokladů, jejichž náklady zdroj nese. V záložce **Průběžné čerpání** je v detailu zdroje, v záložce **Potvrzené zdroje (J6)** u každého zdroje. Doklady jsou seskupené stejně jako v [soupisce z Účetního deníku](52_Ucetni_denik.md): faktura s více řádky nebo zápisy je jeden doklad a sloupce mají stejný význam. Stáhnout ji může každý, kdo smí číst účetnictví.

Částka **K doložení** je díl nákladu přiřazený tomuto zdroji. Nese-li náklad více zdrojů, má doklad v každé soupisce jen částku daného zdroje, **Celkem dokladu** zůstává celé. Hlavička uvádí zdroj, poskytovatele, smlouvu nebo podklad, období, rozpočet, čerpání, zbývající rozpočet, datum vytvoření a druh podkladu.

- **Průběžné čerpání** dává pracovní evidenci. Vazby, které vyžadují kontrolu (storno, přeúčtovaný, smazaný nebo změněný řádek, nový dobropis, přečerpaný řádek), mají částku ve sloupci **Ke kontrole** a důvod ve sloupci **K ověření**. Do částky K doložení se nepočítají. Oba součty odpovídají souhrnu zdroje, položkám **Doloženo** a **Vyžaduje kontrolu**. U zdroje s náklady z dimenzí odpovídá součet **K doložení** sloupci **Doloženo** v přehledu a oba součty dohromady částce **Hrazeno ze zdroje**; **Vyžaduje kontrolu** tam uvádí jen počet. V soupisce je i doklad, který čeká na rozhodnutí, a sloupec **K ověření** vysvětluje opravy, překryv zdrojů i šedé poznámky z detailu.
- **Potvrzený zdroj** dává použití z potvrzených daňových posouzení. Součet odpovídá položce **Potvrzené použití**. Obsahuje i použití z posouzení, které už není aktuální; takový doklad má důvod ve sloupci **K ověření** a hlavička uvádí, jaká část čerpání na neaktuální posouzení připadá.

Doklad, jehož zápis byl po přiřazení odúčtován, v soupisce průběžného čerpání zůstává i se svým číslem. V soupisce potvrzeného zdroje zůstává faktura a pokladní doklad; u interního dokladu se ukáže číslo zápisu a upozornění, že doklad je potřeba dohledat. Náklad rozdělený [společnou alokací](114_Dimenze.md) je v soupisce u původní faktury nebo jiného dokladu, s částkou přiřazenou zdroji. Když původní doklad určit nejde, zůstane účetním zápisem s důvodem ke kontrole. Soupiska platí ke dni vytvoření, pozdější přeúčtování nebo úprava vazeb ji změní. Obsahuje nejvýše 5 000 dokladů a 20 000 přiřazených řádků.

## 117.8 Podklady k vyúčtování (ZIP)

Tlačítko **Podklady k vyúčtování** vedle soupisky připraví balíček ZIP se soupiskou zdroje, originály dokladů a kontrolním seznamem. Obsah složek, volby **Přidat k řádkům účetní doklad (PDF)**, **Přidat doklady o úhradě** a **Přidat jedno sloučené PDF všech podkladů**, limity i doba uchování jsou stejné jako u [balíčku z Účetního deníku](52_Ucetni_denik.md). Připravit ho může každý, kdo smí číst účetnictví; soubory v něm jsou jen ty, ke kterým máte přístup.

- Balíček se skládá na pozadí a doklady vybírá až ve chvíli sestavení. Změny vazeb provedené těsně po spuštění v něm proto už jsou. Datum vytvoření a stav vazeb uvádí hlavička soupisky.
- Nese-li fakturu více zdrojů, má každý balíček částku svého zdroje a celý originál.
- Vazby průběžného čerpání, které vyžadují kontrolu, a neaktuální použití potvrzeného zdroje shrnuje **Kontrolní seznam**. Uvádí i doklady, jejichž účetní zápis už v Deníku není: řádek v soupisce zůstává a přiloží se doklad, pokud je v evidenci. Stejně uvádí i náklad ze zrušené společné alokace, jejíž původní zápis byl smazán.
- Seznam připravených balíčků je společný s Účetním deníkem, u balíčku ze zdroje je název zdroje. Společný je i limit deseti uložených balíčků a jedné běžící přípravy.
- Prázdný nebo zrušený zdroj balíček nemá. Když se zdroj vyprázdní nebo zruší během přípravy anebo se změní vaše oprávnění či přístup firmy ke Grantům, příprava skončí s vysvětlením v seznamu.
- Balíček pojme nejvýše 1 000 dokladů a 500 MB souborů. Při překročení velikosti vynechte volitelné doklady. Jinak stáhněte jen soupisku, která má limit 5 000 dokladů a 20 000 přiřazených řádků, a originály přiložte zvlášť.
