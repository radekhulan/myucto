# 80. Mzdové běhy

> Návod, jak za měsíc spočítat, zkontrolovat a schválit mzdy a jak schválený
> měsíc opravit. Pro mzdové účetní a každého, kdo ve firmě zpracovává výplaty.

## 80.1 Kdy to potřebujete

Kapitolu otevřete, když:

- máte za měsíc schválenou docházku a vstupy a chcete spočítat mzdy,
- běh hlásí blokaci nebo varování a nevíte, co s tím,
- po spočítání jste schválili další vstup nebo nepřítomnost a běh ho nevidí,
- ve schváleném měsíci je chyba a musíte ho opravit,
- jste mzdy převzali z jiného programu a doplňujete zákonné údaje, zdravotní
  pojišťovny nebo pracoviště pro JMHZ,
- zaměstnanci trvá vztah, ale v měsíci nedostal žádný příjem,
- jste v roce přechodu z jiného mzdového programu a pracujete s převzatými
  měsíci.

<!-- cols: 26 40 34 -->
| Kdy | Co udělat | Kde v aplikaci |
|---|---|---|
| na začátku měsíční uzávěrky | Zjistit, co je hotové a co zbývá | `Mzdy → Průvodce měsícem`, postup v [§ 80.2a](#802a-pruvodce-mesicem-mezd) |
| po schválení docházky a vstupů | Založit běh, spočítat a schválit mzdy | `Mzdy → Mzdové běhy`, postup v [§ 80.3](#803-krok-za-krokem-spocitat-a-schvalit-mzdy) |
| hned po schválení | Zaúčtovat, připravit platby, vydat dokumenty a podat hlášení | karta běhu, postup v [§ 80.4](#804-krok-za-krokem-dokonceni-mesice-po-schvaleni) |
| po spárování plateb a odeslání podání | Uzavřít měsíc | karta běhu, tlačítko **Uzavřít** |
| když se ve schváleném měsíci najde chyba | Opravná revize | karta běhu, postup v [§ 80.5](#805-krok-za-krokem-oprava-schvaleneho-mesice) |

V rozbaleném detailu vypočteného běhu najdete **Hodinové nároky na
výplatní pásce**. Vyberte osobu a rozbalte nárok. Uvidíte uložené
množství, sazby po účinných úsecích, analytické částky a zaokrouhlení.
Příplatky ukazují doložené procento či základ; smluvní základní sazba
se za sazbu příplatku nevydává. U doplatku minima úseky dokládají
hranici, nikoli jednotlivé vyplacené doplatky.

Opravená revize je celkový přepočet včetně dříve zúčtovaných složek;
její součet není dodatečná výplata. Při opravě páska odlišuje celý
nárok, již zúčtovanou částku a nynější rozdíl. Detail samostatně ukáže
také změnu skutečně odpracované doby, včetně záporné opravy nebo nuly. Množství původního nároku nepovažujte za nové odpracované
hodiny. Jako dříve zúčtovaná se počítá jen částka ze schválené revize;
obnova podkladů před prvním schválením nahradí dosavadní rozdíl, takže
první páska ukáže celý nárok jedním řádkem. Výplatní páska i detail přebírají stejnou zmrazenou revizi;
pozdější změna sazeb je nepřepočítá. Starší revize bez tohoto rozpisu
jej zpětně nedopočítávají.

## 80.2 Než začnete

Hodinový výpočet připravuje nároky z přesných schválených hodin, účinných
sazeb a samostatně doložených příplatků. Při přípravě běhu je převádí
do vstupů před jejich uzamčením; opakování nevytváří druhou platbu
za tentýž nárok. Náhled a konkrétní chybějící podklady zkontrolujte
v [rychlém měsíčním vstupu](79_Rychly_mesicni_vstup.md#79812-vypocet-hodinove-mzdy-a-dolozeni-naroku).

Výpočet obsahuje posouzení minimální mzdy a případný doplatek.
Neurčené započtení vlastní složky, chybějící rozhodnutí pro měsíční
posouzení nebo rozporná stanovená doba mají konkrétní blokaci v
[náhledu minima](79_Rychly_mesicni_vstup.md#79813-minimalni-mzda-a-doplatek).
Schválení vyžaduje úplné podklady a vyřešené konkrétní kontroly běhu.
Samotným zadáním hotové částky chybějící podklady nenahradíte. Snímek uchovává sazby, vybranou revizi hodin
a další podklady nároků; pozdější změnu ohlásí jako změnu podkladů
a již uzavřenou revizi nepřepíše.

1. **Nastavení mezd.** Zaměstnavatel, zaměstnanci, pracovní vztahy, kalendář,
   absence a mzdové vstupy musí být hotové (průvodce je v
   [Úplné mzdy](75_Uplne_mzdy.md)).
2. **Schválená pracovní doba.** Měsíc denní docházky schvalte v
   `Mzdy → Docházka a směny` před spočítáním mezd. Doložený ruční souhrn
   můžete schválit i v rychlém měsíčním vstupu. U hodinového výpočtu
   samostatně doplňte příplatkové vrstvy a nároky na volno; schválení
   celkových hodin samo jejich úplnost nepotvrzuje. Příslušné vstupy
   musejí vzniknout před uzamčením podkladů běhu.
3. **Schválené vstupy.** Mzdové vstupy a nepřítomnosti měsíce musí být
   schválené. Koncepty můžete schválit hromadně i přímo z běhu.
4. **Oprávnění.** Potřebujete mzdové oprávnění. Celý běh může dokončit jedna
   účetní s příslušným oprávněním; kontrola další osobou je dobrovolné pravidlo
   firmy.
5. **Aktivní legislativní pravidla.** Pro období musí být odborně schválená
   a aktivní legislativní pravidla mezd (`Mzdy → Nastavení mezd → Legislativní pravidla mezd`).

## 80.2a Průvodce měsícem mezd

Průvodce otevřete z `Mzdy → Průvodce měsícem`, z hlavičky Přehledu mezd nebo z hlavičky
Mzdových běhů. Zvolte období. V části **Teď na řadě** přejdete tlačítkem ke kroku,
který od vás potřebuje akci. Pod tlačítkem jsou podrobnosti a odkazy k nápravě.
Samostatně vidíte kroky, u nichž se čeká na výsledek.
Hotové a zatím nedostupné kroky si můžete rozbalit podle potřeby. Průvodce sám nic
nepočítá, neukládá ani neodesílá.

Zvolíte-li měsíc **před začátkem vedení mezd**, průvodce místo kroků
vysvětlí hranici a nabídne **Otevřít MM/RRRR** pro první vedené období.
Starší měsíce patří do [převzatých mezd](113_Prechod_mezd_v_prubehu_roku.md);
hranici vedení měňte v aktivaci mzdové agendy.

<!-- cols: 26 40 34 -->
| Krok | Co ukazuje | Kam vede |
|---|---|---|
| 1. Podklady měsíce | Neschválenou nebo chybějící docházku, koncepty a haléřové částky vstupů, lidi bez mzdy, nerozhodnuté nepřítomnosti a počet importů docházky za měsíc | Docházka, `Mzdy → Docházka a směny → Import docházky z Excelu`, rychlý měsíční vstup |
| 2. Noví lidé a dohody | Chybějící údaje lidí: pojišťovna, prohlášení, způsob výplaty, příslušnost k pojištění, dohody po sjednaném konci | Zaměstnanci zúžení na blokující údaje, založení lidí z importu docházky |
| 3. Registrace ČSSZ a oznámení ZP | Přihlášky A1 za měsíc (kolik jde připravit, kolik je neúplných a po termínu) a otevřená oznámení zdravotním pojišťovnám | Hromadná příprava přihlášek, fronta K odeslání, hromadné označení „podáno mimo aplikaci“ v Zákonných termínech |
| 4. Kontrola před během | Nálezy podle dopadu: co zastaví, co stojí opravnou revizi, co se doplní kdykoli; hromadné opravy | Kontrola v Mzdových bězích, hromadné dialogy v seznamu zaměstnanců |
| 5. Výpočet a schválení | Stav běhu a počet kontrol, které brání schválení | Mzdové běhy |
| 6. JMHZ a další měsíční podání | Splněné a zbývající povinnosti měsíčního přehledu podání, z toho JMHZ | Měsíční přehled podání, záložka JMHZ (test XML, odložení) |
| 7. Platby a výplatní pásky | Doložené úhrady a počet dokumentů za měsíc | Platby mezd, Dokumenty a výstupy |
| 8. Uzavření mzdových běhů | Jestli jsou běhy uzavřené | Mzdové běhy |

U haléřových částek vede akce **Zaokrouhlit vstupy na celé koruny**
na `Mzdy → Mzdové složky a vstupy`, záložku **Měsíční vstupy** ve stejném měsíci.
Částky zkontrolujte a upravte tam; průvodce je sám nemění.

Stavy kroků:

- **Hotovo**: v kroku nic nezbývá.
- **Chybí N**: krok čeká na práci, N je počet věcí ze zdroje kroku.
  Krok, na který je řada, je zvýrazněný jako **Teď na řadě**.
- **Zatím nelze**: krok navazuje na dřívější. Podání, platby a pásky
  vznikají ze schváleného běhu, běh nejde založit při blokujícím nálezu.
- **Čeká na výsledek nebo doručenku**: odeslané podání se ještě zpracovává
  nebo zatím chybí doklad o doručení. Přehled se během čekání obnovuje sám.
- **Bez oprávnění**: k údajům kroku nemáte přístup (například k podáním).

Pokud na doručenku čeká například přehled pro zdravotní pojišťovnu, v
Průvodci i u schváleného běhu použijte **Načíst doručenky**. U JMHZ
použijte **Sledovat výsledek JMHZ** v přehledu podání. Pokud jste odeslali
hlášení jinde, použijte **Podáno mimo MyÚčto** a vyberte příslušnou agendu.
Jednotlivé druhy dokladů a potvrzení popisuje
[§ 85.12](85_Podani_a_hlaseni.md#8512-krok-za-krokem-podano-mimo-aplikaci).

Uzavření běhu je samostatný krok. Podání a doklady o úhradách můžete
sledovat i po uzavření; nesplněné položky zůstanou v přehledu otevřené.

Po uzavření všech běhů za měsíc použijte **Otevřít měsíc MM/RRRR** nebo
**Měsíční vstupy MM/RRRR**. Přejdete přímo do následujícího období, kde
platí účinné smlouvy, dohody, sazby, výplatní pravidla a přiřazené
pravidelné složky. Pravidelné složky založíte hromadně v rychlém měsíčním
vstupu. Kumulace a zůstatky se opírají o dosavadní schválenou evidenci.
Hodiny, nepřítomnosti, příplatky a jednorázové odměny patří vždy do svého
měsíce. Platby i podání se připraví ze schváleného běhu za nové období.

Počty jsou tytéž, jaké ukazují cílové obrazovky. Kroky 1, 2 a 4 čtou
kontrolu před během z [§ 80.3](#803-krok-za-krokem-spocitat-a-schvalit-mzdy);
po zamknutí vstupů místo ní kontroly běhu, které brání schválení. Krok 1
a 2 jsou výřez téže kontroly, krok 4 ji shrnuje celou. Krok 6 přebírá
souhrn měsíčního přehledu podání ([kapitola 85](85_Podani_a_hlaseni.md)).
Krok 3 počítá přihlášky A1 za zvolený měsíc. Odkaz otevře hromadnou
přípravu se stejným měsícem v adrese; rozsah **Období od** a **Období do**
v ní si ověřte.

Celý měsíc pro stovky lidí, včetně hromadných akcí v každém kroku,
orientačních časů a kontrolního seznamu, popisuje kapitola
[Mzdy pro stovky zaměstnanců a brigádníků](122_Mzdy_pro_stovky_zamestnancu.md).

Na stránce **Mzdové běhy** uvidíte u měsíce, který ještě nemá běh, nahoře i panel **Předchozí měsíc**.
Zobrazí se, jakmile jsou všechny mzdové běhy předchozího měsíce uzavřené: v lednu tak máte na očích
prosinec. Panel ukazuje počet lidí, částku k výplatě, datum výplaty a stav jednotlivých kroků z průvodce.
Zelený panel potvrzuje, že je hotové všechno včetně podání a plateb. Oranžový říká, který krok ještě
zbývá nebo čeká na výsledek.

## 80.3 Krok za krokem: spočítat a schválit mzdy

1. Otevřete `Mzdy → Mzdové běhy`. Stránka se otevře na rozpracovaném měsíci,
   tedy na prvním měsíci, který ještě nemá schválenou mzdu. Jakmile období
   změníte, drží se zvolený měsíc i na ostatních stránkách mezd (měsíční
   vstupy, docházka, dokumenty, platby, podání), dokud se neodhlásíte.
2. Vyplňte **Mzdové období** a **Datum výplaty** a klikněte na **Nový mzdový
   běh**. Datum výplaty nesmí být později než poslední den následujícího
   měsíce.
3. Klikněte na **Spočítat mzdy**. Jedno tlačítko uzamkne vstupy a spustí
   výpočet.
4. Pokud kontrola vyžaduje pozornost, otevře se **Kontrola před zahájením**.
   Odkazy u nálezů vedou přímo k opravě. Po opravě klikněte na **Zkontrolovat
   znovu**. Upozornění bez kroku k opravě najdete pod **Informace k běhu**.
   Pokud chcete počítat i s nálezy, použijte **Přesto zahájit**.
   Kontrola hlásí i pracovní vztahy, které mají za
   období nezrušené mzdové vstupy, ale do běhu nevstoupí (nepotvrzený
   nástup, podmínky účinné až po období). Takové vstupy by se nevyplatily;
   na kartě vztahu potvrďte nástup (**Potvrdit nástup**), případně opravte
   účinnost podmínek. Má-li osoba v období jiný platný vztah (typicky
   únorová dohoda a vstup zadaný na březnovou), hláška ho jmenuje a odkaz
   vede na vstupy vztahu, kde vstup přesunete (**Upravit**, pracovní vztah)
   nebo zrušíte. Chybí-li hodinově odměňovaným vztahům průměrný
   výdělek, doplníte ho tlačítkem **Doplnit pravděpodobný výdělek ze
   sazby**. Nezmrazený hodinový výpočet se tu nehlásí, zmrazí se sám
   uzamčením vstupů. Kontrola také řekne, když období ještě neskončilo nebo
   ani nezačalo (mzdy spočítat jde, podklady se ale ještě mohou změnit
   a měsíční hlášení půjde připravit až po skončení měsíce), a které hodnoty
   nového roku ještě nejsou vyhlášené. Týká-li se nález víc osob, než se do
   přehledu vejde, odkaz **Zobrazit všech N osob v seznamu zaměstnanců**
   otevře seznam zúžený právě na ně. Nález má v kontrole před zahájením
   stejnou závažnost jako po výpočtu: chybějící přihláška ČSSZ u vztahu
   s účastí na pojištění nebo oznámení zdravotní pojišťovně je mezi nálezy,
   kvůli kterým běh nepůjde schválit, dokud se nepodá nebo neschválí výjimka
   (podáno mimo aplikaci). U DPP a DPČ bez účasti na pojištění je chybějící
   registrace jen připomínkou.
   Chybějící docházka schválení nezastaví, doplnění po zamknutí vstupů ale
   stojí opravnou revizi.
   U osob s částkou k výplatě kontrola hlásí také chybějící výplatní
   pravidlo a odkáže na výplatní údaje v kartě zaměstnance. Je to údaj
   osoby, ne nastavení firmy, a potřebujete ho jen tehdy, když platby mezd
   připravujete v aplikaci. Výpočet ani schválení tím nejsou omezené.
   Tlačítko **Doplnit výplatní pravidla z karet osob (N)** otevře náhled:
   osobám s výplatou v hotovosti nebo s jediným ověřeným účtem na kartě
   pravidlo doplní, u ostatních řekne proč ne (rozdělená výplata, chybí
   ověřený účet). Osobám, které už pravidlo mají, nic nemění.
   Doplnění po schválení vyžaduje opravnou revizi a nový výpočet běhu.
   Nulová nebo záporná výplata pravidlo nepotřebuje; existující pravidlo
   pro hotovost nebo jiný způsob výplaty se jako chybějící nehlásí.
5. Zůstal-li některý vstup v konceptu, běh to ohlásí jako blokaci. Klikněte
   přímo u ní na **Schválit vše**. Na jinou obrazovku nemusíte. Tentýž
   problém se neopakuje jako vztah bez mzdových vstupů ani jako chybějící
   schválená mzdová složka v zákonném posouzení.
6. Projděte blokace, varování a výsledky jednotlivých zaměstnanců. U každého
   důvodu je odkaz na místo opravy. U skupiny osob použijte odkaz u konkrétního
   člověka. Karta vztahu se otevře přímo na příslušné sekci nebo poli,
   měsíční agenda ve správném období.
7. Porovnejte souhrny s docházkou, vstupy, srážkami a očekávanými odvody.
   Zkontrolujte hrubou i čistou mzdu, daň, pojistné, náhrady, srážky, náklad
   zaměstnavatele, počet osob a souběhy vztahů.
   U daně pomůže **Rozpad daně ze závislé činnosti**.
8. Po opravě zdroje klikněte na **Přepočítat**. Vypočtený výsledek nikdy
   neupravujte bez podkladu.
9. Klikněte na **Schválit** a potvrďte dialog. Schválení je závazné: uloží
   výsledek, založí výplatní pásky a uzavře historii zákonné evidence osob do
   konce období. Zpět vede jen oprava běhu
   ([§ 80.5](#805-krok-za-krokem-oprava-schvaleneho-mesice)).

**Jak poznáte, že je hotovo:** Běh má stav **Schváleno**, hlavní tlačítko
nabízí **Zaúčtovat** a pod souhrnem jsou odkazy na výplatní pásky a dokumenty,
výplaty a měsíční přehled podání za období běhu. Výplatní pásky zaměstnanců se generují na pozadí
(viz [§ 83.3](83_Dokumenty_a_vystupy.md#833-krok-za-krokem-mesicni-dokumenty))
a v podvojném
účetnictví vznikl mzdový deník.

> [!TIP]
> Zaměstnanec, kterému vztah trvá, ale v měsíci nedostal žádný příjem (typicky
> dohoda, na které se nepracovalo), potřebuje u základní složky výslovně
> zadaný vstup **0 Kč**. Za vztah se pak podá nulový formulář JMHZ. Bez
> vstupu běh ohlásí chybějící mzdovou složku, aby zapomenutá mzda neprošla.

## 80.4 Krok za krokem: dokončení měsíce po schválení

Doporučený postup na kartě běhu navazuje na schválenou revizi.

1. Na kartě běhu klikněte na **Zaúčtovat** a ověřte
   [shodu účtování](81_Shoda_uctovani_mezd.md). U daňové evidence účetní zápis
   nevznikne a běh jen postoupí dál.
2. Klikněte na **Připravit platby** a vypořádejte
   [mzdové příkazy a úhrady](82_Platby_a_uhrady.md).
3. Vydejte [dokumenty](83_Dokumenty_a_vystupy.md).
4. Odešlete [podání a hlášení](85_Podani_a_hlaseni.md), hlavně JMHZ
   ([§ 85.3](85_Podani_a_hlaseni.md#853-krok-za-krokem-mesicni-hlaseni-jmhz)).
5. Klikněte na **Uzavřít**.

**Uzavřít** lze už ve stavu **Platby připraveny**. Uzavření samo
nepotvrzuje zaplacení závazků ani přijetí podání. Nedoložené úhrady dál
sledujte v platbách a výsledek odeslání v přehledu podání.

**Jak poznáte, že je hotovo:** Běh má stav **Uzavřeno** a zvlášť jste
ověřili úhrady a podání. Před uzavřením se běh ze stavu **Platby připraveny**
přepne automaticky na **Uhrazeno** po doložení všech úhrad. Již uzavřený běh
svůj stav nemění a platební evidence se doplňuje dál. Tlačítko pro ruční
potvrzení úhrady neexistuje. Celý klikací postup měsíce je v
[§ 75.4](75_Uplne_mzdy.md#754-krok-za-krokem-zpracovani-mzdoveho-mesice).

V nové účetní osnově 504 je výchozí účet zákonného pojištění odpovědnosti
zaměstnavatele 525 a příjem z paušální náhrady plátce mzdy se účtuje na 649.
Sociální a zdravotní pojištění i zálohová a srážková daň mají oddělené
analytiky 336 a 342. Ve firmě s dříve uloženými předkontacemi zkontrolujte
`Mzdy → Nastavení mezd → Automatické účtování` a nové účty nastavte
pro další revize podle své osnovy.

## 80.5 Krok za krokem: oprava schváleného měsíce

1. Na kartě schváleného běhu klikněte na **Vyžádat opravu**. Běh přejde do
   stavu **Čeká na opravu**.
2. Opravte zdroj: mzdový vstup, nepřítomnost, kartu osoby nebo vztahu.
3. Klikněte na **Otevřít opravu**. Vznikne nová revize se stavem **Oprava
   otevřena**.
4. Klikněte na **Přepočítat**, zkontrolujte výsledek a klikněte na
   **Schválit**.
5. Opravnou revizi zaúčtujte a připravte platby stejně jako v
   [§ 80.4](#804-krok-za-krokem-dokonceni-mesice-po-schvaleni). Bylo-li
   odeslané JMHZ, podejte opravné hlášení
   ([§ 85.9](85_Podani_a_hlaseni.md#859-krok-za-krokem-oprava-nebo-storno-odeslaneho-hlaseni-jmhz)).

**Jak poznáte, že je hotovo:** Nová revize je **Schváleno** a předchozí
schválená revize je **Nahrazeno**. Za běh je vždy jen jedna platná schválená
revize.

Zrušený běh znovu otevřete tlačítkem **Začít z opravených vstupů**.

Opravu jste vyžádali omylem? Ve stavu **Čeká na opravu** klikněte na **Vzít
žádost o opravu zpět**. Běh se vrátí do stavu před vyžádáním (schváleno,
zaúčtováno, uhrazeno nebo uzavřeno) a schválená revize, zaúčtování, platby ani
podání se nemění. Změny podkladů zadané mezitím do běhu nejdou; potřebujete-li
je, pokračujte **Otevřít opravu**. Krok smí uživatel s právem „Zkontrolovat
mzdový běh“.

Když **Otevřít opravu** odmítne dohoda o srážce ze mzdy, jejíž sražená částka
se od schválení změnila, karta běhu jmenuje osobu a dohodu a nabídne odkaz do
`Mzdy → Zaměstnanci → Srážky → Dohody o srážkách`. Vraťte u dohody stav sražené částky, nebo žádost
o opravu vezměte zpět.

> [!IMPORTANT]
> Zaměstnanec založený až po schválení měsíce, nebo vztah, kterému jste
> posunuli nástup do už schváleného měsíce, se do schváleného běhu sám
> nedostane. Karta běhu takové vztahy jmenuje („V běhu chybí pracovní vztah,
> který do období patří") a karta vztahu na to upozorní s odkazem na běh.
> Vyžádejte opravu běhu: nová revize vztah převezme a mzdy přepočítá.

> [!IMPORTANT]
> Když se po schválení běhu změní schválený průměrný nebo pravděpodobný
> výdělek čtvrtletí (nová revize průměru na kartě vztahu, hromadné nastavení
> pravděpodobného výdělku), karta běhu ukáže **Průměr pro náhrady se změnil po
> schválení**: u každé osoby původní a nový průměr a náhrady spočítané ze
> starého průměru s částkou z nového průměru. Tlačítko **Otevřít opravu
> a obnovit podklady** vyžádá opravu (důvod je předvyplněný), otevře ji
> a běh přepočítá. Schválení zůstává na vás. Náhrady mají pevnou částku, proto
> je v otevřené opravě přepočítejte tlačítkem **Přepočítat náhrady z nového
> průměru**: náhled ukáže osobu, náhradu, starou a novou částku, po potvrzení se
> dovolená zadaná s daty a náhrady z importu hodin přepočítají, překážky
> s dorovnáním a další náhrady se vypíšou k ruční úpravě
> ([§ 76.4](76_Absence_a_dovolena.md#764-krok-za-krokem-prumerny-vydelek-pro-nahrady)).
> Podklady běhu se pak obnoví a běh spočítejte znovu; upozornění zmizí, až žádná
> náhrada nepochází ze starého průměru. Ve schváleném běhu ani ve vyžádané opravě
> přepočet nic nezmění, jen navede na **Vyžádat opravu** / **Otevřít opravu**.
> U spočítaného neschváleného běhu se ukáže **Průměr pro náhrady se změnil po
> výpočtu** s tlačítky **Obnovit podklady a přepočítat** a **Přepočítat náhrady
> z nového průměru**.

## 80.6 Krok za krokem: obnovení podkladů rozpracovaného běhu

Použijte, když jste po spočítání schválili další vstup, nepřítomnost nebo
změnu zákonné evidence (typicky doplatek, opravu nebo zapomenutý příplatek).

1. Otevřete kartu rozpracovaného běhu. Varování ukáže datum snímku a počet
   změn podle druhu.
2. Klikněte na **Obnovit podklady a přepočítat**. U běhu bez upozornění na změnu
   může být tlačítko v nabídce **…** pod názvem **Obnovit podklady**.
3. Zkontrolujte výsledek a podle potřeby znovu potvrďte výjimky u varování.
4. Klikněte na **Schválit**.

**Jak poznáte, že je hotovo:** Varování o změněných podkladech zmizí a
v historii běhu přibude událost **Podklady obnoveny**.

Nechcete-li nový vstup do měsíce zahrnout, zrušte ho nebo ho přesuňte do jiného
období. U schváleného běhu vede cesta přes **Vyžádat opravu**
([§ 80.5](#805-krok-za-krokem-oprava-schvaleneho-mesice)).

## 80.6a Krok za krokem: vyřazení osoby, kterou nejde spočítat

Jedna osoba v ruční kontrole (chybí zdravotní pojišťovna, podmínky vztahu nebo
hodnoty pro srážky) zastaví schválení celého běhu. Nechcete-li kvůli ní
odkládat výplatu ostatním, nebo chcete osobu vyřadit z jiného důvodu (sporné
hodiny, chybějící podklad):

1. U blokace osoby v kontrolách běhu klikněte na **Vyřadit osobu z běhu**,
   nebo v tabulce **Zaměstnanci v běhu** (tlačítko **Zobrazit rozpad podle
   zaměstnanců** na kartě spočítaného běhu) klikněte u osoby na **Vyřadit
   z běhu**. Tabulka tlačítko nabízí jen v běžné revizi, která ještě není
   schválená.
2. Napište důvod (aspoň 10 znaků: co chybí a kdy se doplní) a potvrďte. Běh
   dostane novou revizi bez této osoby a hned se přepočítá; potvrzení uvede
   číslo nové revize.
3. Schvalte běh obvyklým postupem.
4. Až údaje doplníte, klikněte na **Vyžádat opravu** a **Otevřít opravu**.
   Opravná revize osobu zase obsahuje; po schválení dostane mzdu za stejné
   období.
5. Měsíční hlášení JMHZ za ni podejte opravným hlášením
   ([§ 85.9](85_Podani_a_hlaseni.md#859-krok-za-krokem-oprava-nebo-storno-odeslaneho-hlaseni-jmhz)).

**Jak poznáte, že je hotovo:** Na kartě běhu je rámeček **Z běhu vyřazeno**
(dokud je revize otevřená) nebo **Bez mzdy v tomto běhu** (po schválení)
s důvodem a autorem; v historii běhu je událost **Osoba vyřazena z běhu**.

Osobu, kterou jste vyřadili omylem, vrátíte tlačítkem **Vrátit do běhu**,
dokud revize není schválená. Vyřazená osoba nemá v běhu výplatní pásku, mzdu
ani zamčené vstupy. Osobu, která je už ve schválené revizi, z opravy vyřadit
nejde: mzdu už dostala. Vyřazení smí uživatel s právy „Schválit mzdový běh“
a „Spravovat mzdové vstupy“. Zrušení běhu vyřazení zruší.

## 80.6b Krok za krokem: změna data výplaty

Datum výplaty jde změnit až do schválení běhu, i u zrušeného běhu.

1. Na kartě běhu klikněte na **Změnit datum výplaty**.
2. Zadejte nové datum a potvrďte.

U konceptu a zrušeného běhu se změní jen datum. Běh se snímkem vstupů dostane
novou revizi s novým datem a hned se přepočítá, protože na datu výplaty závisí
zákonný výpočet i lhůty odvodů a hlášení. Datum schváleného běhu změnit nejde.
Krok smí uživatel s právy „Vypočítat mzdy“ a „Spravovat mzdové vstupy“.

## 80.6c Krok za krokem: oprava částky v jednom vztahu

1. U spočítaného běhu otevřete **Přehled osob** a v řádku osoby klikněte na
   **Opravit vstupy**. Zadejte důvod a zvolte **Otevřít opravu vstupů**.
2. Upravte částku příslušného ručního nebo importovaného vstupu a klikněte
   na **Uložit a přepočítat vztah**. Běh vytvoří novou revizi. Podklady
   ostatních osob převezme z původní revize a ověří, že se jejich mzdy,
   daně a srážky nezměnily. Na páskách se může změnit rozdělení nákladu
   zaměstnavatele na sociální pojištění. Ten se zaokrouhluje za firmu.
3. Během opravy nelze běh schválit. **Pokračovat v opravě** znovu otevře
   formulář. Pomocí **Zahodit opravu** se vrátíte ke spočítanému běhu s
   původními částkami.

Tento postup slouží ke změně nezáporných částek běžných uzamčených vstupů
v dosud neschváleném běhu, pokud má osoba v období jediný pracovní vztah.
Příspěvky s čerpáním osvobození a vstupy odvozené z docházky, cest nebo jiného
podkladu se upravují ve své agendě. Při souběhu více vztahů, změně dalších
podkladů nebo dopadu do výpočtu jiné osoby aplikace uložení zastaví a důvod
vypíše. U již schváleného běhu postupujte podle
[Opravy schváleného měsíce](#805-krok-za-krokem-oprava-schvaleneho-mesice).

## 80.7 Krok za krokem: doplnění zákonných údajů po importu

Po převzetí zaměstnanců z importu běh často hlásí nedokončený zákonný výpočet
u většiny lidí, chybějící zdravotní pojišťovnu nebo chybějící pracoviště
pro JMHZ. Aplikace nabízí tři hromadné akce.

**Výchozí zákonná evidence** (daňová rezidence, příslušnost k pojištění):

1. U blokace na kartě běhu klikněte na **Doplnit výchozí údaje (N osob)**.
   Tlačítko v kontrole před během nabídne všechny osoby běhu, kterým se
   výchozí údaj doplní: ty, kterým chybějící údaj zastaví výpočet, i ty, kterým
   chybí jen údaj pro měsíční hlášení JMHZ (například příslušnost k pojištění
   u dohody bez účasti). Platnost je předvyplněná od měsíce běhu.
   Totéž je v `Mzdy → Zaměstnanci → Další funkce` pod **Doplnit výchozí zákonné údaje**;
   tam zvolíte měsíc, od kterého údaje platí. Předvyplněný je měsíc nejstaršího
   mzdového běhu, který ještě není schválený (z kontroly běhu měsíc běhu).
2. Projděte náhled: komu se údaje doplní, kdo je vyřazený a proč, kdo nemá
   zdravotní pojišťovnu a kdo nemá prohlášení poplatníka. Náhled nic
   nezapisuje.
3. Chcete-li chybějící prohlášení zapsat jako nepodepsané, zaškrtněte
   **Zapsat chybějící prohlášení jako nepodepsané (N osob)**. Nejdřív si
   přečtěte, komu by to přepnulo zdanění na srážkovou daň. Podepsaná
   prohlášení zapíšete odkazem **Podepsaná prohlášení hromadně**
   ([§ 86.4.1](86_Zamestnanci.md#8641-podepsana-prohlaseni-hromadne)).
4. Údaje uložte a pokračujte krokem, který nabídne dialog (**Spočítat mzdy**,
   **Obnovit podklady**, nová revize nebo **Vyžádat opravu**).

Doplněné údaje platí bez konce, takže pokryjí i další dohodu téže osoby.
Existující údaj se nemění. Skončil-li dřív (například rezidence zapsaná jen do
konce první dohody), doplní se za něj navazující údaj od měsíce doplnění.

**Zdravotní pojišťovny:**

1. V `Mzdy → Zaměstnanci → Další funkce` klikněte na **Zdravotní pojišťovny hromadně**
   (výsledek importu hlášení na akci odkáže sám).
2. U každé osoby vyberte pojišťovnu a měsíc, od kterého platí. **Doplnit
   prázdné** vyplní stejnou pojišťovnu všem, kdo ji zatím nemají. Má-li osoba
   pojišťovnu zapsanou až od pozdějšího měsíce (například s pozdějším vztahem),
   dialog ji předvyplní a pod jménem napíše, od kdy je zapsaná; kontrola běhu
   to u nálezu řekne také.
3. Uložte. Osoby bez vybrané pojišťovny se přeskočí.

**Místo výkonu práce pro JMHZ:**

1. V `Mzdy → Zaměstnanci`, nebo přímo u nálezu **Chybí ověřené číselníkové
   údaje pracoviště.** v testu JMHZ, klikněte na **Doplnit pracoviště**.
2. Zvolte pracoviště z nabídky (ve firmě už ověřená, nejčastější první), nebo
   jinou obec vyhledejte v číselníku.
3. Klikněte na **Doplnit pracoviště N vztahům**. Vztah, který už pracoviště
   vyplněné má, ale číselník ho neověřil (například jen „Praha"), se
   nepřepíše. Dialog ho před uložením i ve výsledku uvede v seznamu
   **Pracoviště vyplněné, ale neověřené** s odkazem na kartu vztahu, kde
   obec vyberete z číselníku.
4. Doplněné údaje dostanete do běhu novou revizí: schválený běh vraťte
   k opravě, otevřete novou revizi, spočítejte, schvalte a hlášení připravte
   znovu.

**Jak poznáte, že je hotovo:** Výsledek každé akce ukáže doplněné,
přeskočené a neúspěšné osoby s důvodem. Po obnovení podkladů a novém výpočtu
blokace zmizí.

## 80.8 Krok za krokem: skrytí opakujícího se varování

Použijte u varování, které popisuje stav ve firmě v pořádku a opakoval by se
každý měsíc (osoba bez podepsaného prohlášení poplatníka, vztah bez založené
pracovní doby nebo bez mzdových vstupů).

1. Na kartě běhu nebo v kontrole před zahájením klikněte u varování na
   **Skrýt pro všech N osob** (u jedné osoby **Skrýt u této osoby**), nebo
   na **Skrýt tento typ ve firmě**.
2. V dialogu nechte vybrané osoby (výchozí jsou všechny), případně některé
   odškrtněte. Důvod je nepovinný.
3. Potvrďte.

**Jak poznáte, že je hotovo:** Varování se už nepočítá do kontrol a u běhu
se místo něj ukáže odkaz **Skrytá varování (N)**. Obnovit ho můžete v
`Mzdy → Nastavení mezd`, záložce **Skrytá varování**.

## 80.9 Krok za krokem: převzaté měsíce roku přechodu

Platí pro firmu, která v průběhu roku přešla z jiného mzdového programu.

1. Otevřete `Mzdy → Mzdové běhy` a zvolte období v roce přechodu.
2. V panelu **Převzaté měsíce roku přechodu** klikněte na **Zobrazit**.
3. U měsíce, který ještě převzatý není, klikněte na **Převzít měsíc**.
4. U převzatého měsíce si pod **Zobrazit doložení plateb** ověřte, co se za
   měsíc platilo.
5. Je-li převzetí chybné, klikněte na **Zrušit převzetí**, uveďte důvod
   a měsíc převezměte znovu z aktuálních podkladů.

**Jak poznáte, že je hotovo:** Měsíc má v seznamu běhů štítek **Převzato**
a panel se už sám nerozbaluje. Kontrolu převzatých dat proti přijatým
hlášením najdete v [Přechodu mezd v průběhu roku](113_Prechod_mezd_v_prubehu_roku.md).

## 80.10 Když něco nejde

<!-- cols: 30 34 36 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| „…: pracovní vztah nemá v období žádnou schválenou mzdovou složku.“ | Vztah je v běhu, ale nemá schválený vstup | Doplňte a schvalte složku v měsíčních vstupech. Trvá-li vztah a příjem v měsíci opravdu nevznikl, zadejte u základní složky 0 Kč; za vztah se podá nulové hlášení JMHZ. Potom **Obnovit podklady**. |
| Blokace kvůli vstupu v konceptu | Vstup zůstal neschválený | U blokace klikněte na **Schválit vše**, nebo v `Mzdy → Mzdové složky a vstupy` na **Schválit N odpovídajících filtru**. |
| Hodinový nárok koliduje s ruční částkou, ručním příplatkem nebo jiným během | Pro tutéž mzdu existuje druhý podklad; blokován je jen tento vztah, ostatní se spočítají | Odkazem z blokace odeberte ruční vstup (příplatek) v rychlém měsíčním vstupu, případně dokončete nebo zrušte druhý běh, potom **Obnovit podklady**. |
| „…: v období je nerozhodnutá nepřítomnost“ | Nepřítomnost v měsíci čeká na schválení nebo u ní běží oprava; platí pro měsíční i hodinovou mzdu | Nepřítomnost schvalte nebo zamítněte (opravu dokončete) v `Mzdy → Absence a dovolená`, potom **Obnovit podklady**. |
| **Základní mzda neodpovídá nepřítomnostem** | Měsíční mzda se schválila dřív než nepřítomnost a zůstala nezkrácená; zaměstnanec by dostal mzdu i náhradu | U nálezu klikněte na **Opravit vstupy**, v rychlém vstupu převezměte zkrácenou částku a potom **Obnovit podklady**. |
| Schválení odmítnuto s výzvou k obnovení | Od zmrazení snímku přibyly nebo se změnily schválené podklady | Klikněte na **Obnovit podklady** a přepočítejte ([§ 80.6](#806-krok-za-krokem-obnoveni-podkladu-rozpracovaneho-behu)). |
| Při kontrole před během chybí povinná dimenze **Činnost** | U účetního rámce 504 nemá některý náklad nebo výnos mzdového předpisu činnost | Otevřete uvedený vztah a doplňte mzdovou dimenzi navázanou na firemní hodnotu s přiřazenou Činností. Můžete také nastavit výchozí Činnost ve `Firma → Dimenze → Pravidla`. Po schválení se změna na vztahu projeví až v opravné revizi. |
| Přepočet nevzal opravený údaj | **Přepočítat** počítá ze zmrazeného snímku | **Obnovit podklady**, u schváleného běhu **Vyžádat opravu**. |
| Datum výplaty se neuloží | Je později než poslední den následujícího měsíce (§ 141 odst. 1 zákoníku práce) | Zadejte skutečné datum výplaty v zákonné lhůtě. |
| „Mzdový běh č. N za toto období už existuje s datem výplaty…“ | Za období už je běh (i zrušený) s jiným datem | V běhu č. N klikněte na **Změnit datum výplaty** ([§ 80.6b](#806b-krok-za-krokem-zmena-data-vyplaty)). |
| Jedna osoba v ruční kontrole drží schválení celého běhu | Zákonný výpočet ukládá výsledky jen za všechny osoby běhu | **Vyřadit osobu z běhu** a doplatek opravou ([§ 80.6a](#806a-krok-za-krokem-vyrazeni-osoby-kterou-nejde-spocitat)). |
| Na kartě běhu chybí **Zrušit běh**, **Začít z opravených vstupů** nebo **Uzavřít** | Nemáte právo, které krok vyžaduje | Věta pod tlačítky jmenuje chybějící právo; požádejte správce firmy o jeho přidělení. |
| „Nad tímto mzdovým během právě probíhá jiný požadavek“ | Souběžně běží výpočet, výjimka nebo obnova podkladů | Počkejte, až doběhne, a akci zopakujte; obrazovka data načte znovu. |
| Vztah vypadl z běhu, ale jeho vstupy jsou zamčené | Vstupy zamkla předchozí revize | **Obnovit podklady**: vstupy vztahů, které nová revize nezná, se odemknou a jdou zrušit nebo přesunout. |
| Rozpad daně ukazuje **Vyžaduje ruční kontrolu** | Prohlášení je vedené jako neověřené, u podepsaného chybí rezidence, nebo chybí nárok na dítě | Opravte podklad na kartě osoby a vytvořte novou revizi výpočtu. Chybějící záznam o prohlášení výpočet nezastaví ([§ 80.11.13](#801113-zakonne-vychozi-stavy-ve-vypoctu)). |
| Nedokončený zákonný výpočet u většiny lidí po importu | Osoby nemají rezidenci ani příslušnost k pojištění | **Doplnit výchozí údaje (N osob)** ([§ 80.7](#807-krok-za-krokem-doplneni-zakonnych-udaju-po-importu)). |
| Výpočet zdravotního pojištění skončí chybou | Osoba nemá zdravotní pojišťovnu (hlášení JMHZ ji nenese) a v měsíci jí vzniká účast na pojištění | U nálezu klikněte na **Zdravotní pojišťovny hromadně**. Dohodu bez účasti výpočet bez pojišťovny spočítá. |
| Varování o chybějících počátečních ročních úhrnech | Mzdy roku jste převzali v jeho průběhu | Naimportujte počáteční stavy v `Mzdy → Podání a hlášení → Import podání ČSSZ`. Od února při kladném základu sociálního pojištění výpočet osoby počká na doložený úhrn ([§ 80.11.13](#801113-zakonne-vychozi-stavy-ve-vypoctu)). |
| Varování, že příspěvek na stravování je celý zdaněný | Stravné MPSV na nový rok ještě nevyšlo | Po vyhlášení vyhlášky dorovnejte osvobozenou část opravou vstupu. |
| Test JMHZ hlásí **Chybí ověřené číselníkové údaje pracoviště.** | Vztah nemá místo výkonu práce z číselníku ČSSZ | **Doplnit pracoviště**, pak nová revize běhu. |
| Schválení zablokováno kvůli pravidlům | Legislativní pravidla pro období nejsou aktivní nebo úplná | Nechte aktivovat pravidla v `Mzdy → Nastavení mezd → Legislativní pravidla mezd`. |
| Čistá mzda jedné osoby vyšla záporně | Typicky doplatek zdravotního pojištění v měsíci bez peněžního příjmu | Nejde o chybu, vznikla pohledávka za zaměstnancem ([§ 80.11.4](#80114-zaporna-cista-mzda)). |
| Varování nejde skrýt | Jde o blokující chybu, varování s výjimkou nebo překročení zákonného limitu | Vyřešte příčinu, nebo schvalte výjimku. |

Podrobný přehled řešení je v
[kontrolách mzdové agendy](999_Reseni_problemu.md#99962-kontroly-mzdove-agendy).

Časté chyby: uzavření měsíce před dodáním absence nebo srážky, oprava vstupu
bez přepočtu, záměna výpočtu za automatické zaúčtování nebo odeslání plateb,
přehlédnuté varování u souběhu nebo chybějícího identifikátoru.

## 80.11 Podrobnosti a pravidla

Mzdový běh shromáždí data jednoho období, provede výpočet a uchová
kontrolovatelný výsledek. Schválení odděluje návrh od podkladu pro platby,
účetnictví, dokumenty a podání. Výpočet v aplikaci nenahrazuje odborné
posouzení nepodporovaného případu.

### 80.11.1 Stavy běhu

<!-- cols: 30 70 -->
| Stav | Co znamená |
|---|---|
| **Koncept** | Běh je založený, vstupy nejsou uzamčené. |
| **Vstupy uzamčeny** | Snímek podkladů je zmrazený, čeká se na výpočet. |
| **Spočítáno** | Výsledek čeká na kontrolu a schválení. |
| **Zkontrolováno** | Technická kontrola proběhla. Schválení ji provádí samo, jako tlačítko se nenabízí. |
| **Schváleno** | Platný výsledek měsíce. |
| **Zaúčtováno** | Vznikl mzdový deník. |
| **Platby připraveny** | Vznikly platební závazky. |
| **Uhrazeno** | Všechny závazky běhu jsou pokryté platbami; nastaví server sám. |
| **Uzavřeno** | Měsíc je stabilní podklad. |
| **Čeká na opravu** / **Oprava otevřena** | Schválený měsíc se opravuje novou revizí. |
| **Zrušeno** | Běh je zrušený; znovu ho otevře **Začít z opravených vstupů**. |

Chyba blokuje pokračování, varování vyžaduje rozhodnutí uživatele. Storno ani
oprava nesmí přepsat historii.

### 80.11.2 Datum výplaty, snímek a revize

K období se zadává skutečné datum výplaty. Podle něj se vybírají účinná
pravidla srážek. Datum nesmí být později než poslední den měsíce následujícího
po měsíci, za který mzda přísluší (§ 141 odst. 1 zákoníku práce). Pozdější
datum aplikace odmítne jako chybu, protože se z něj odvozují všechny
navazující termíny odvodů.

Běžný běh má dva kroky: **Spočítat mzdy → Schválit**. Uzamčení vstupů
a výpočet jsou sloučené, protože jde o tutéž práci. Samostatné **Uzamknout
vstupy** se nabízí jen tam, kde sloučený krok nejde použít (opravné revize).
Krok **Zkontrolovat** existuje pro firmu, která chce mít kontrolu jako
samostatnou událost, ale povinný není a jako tlačítko se nenabízí. Schválení
ho provede samo a do historie běhu se zapíše jako kontrola provedená spolu se
schválením. Pravidlo čtyř očí modul nezavádí; změny a potvrzení zůstávají
v auditní stopě, takže firma může dobrovolně zapojit další kontrolu.

Uzamknutí vytvoří neměnný snímek zaměstnanců, vztahů, složek, data výplaty
a měsíčních podkladů srážek. Pozdější změna živé karty rozpracovanou revizi
nepřepíše. Oprava schváleného měsíce vytváří novou revizi a původní zůstává
dohledatelná. Schválením opravné revize se předchozí označí jako
**Nahrazeno**, takže výsledek měsíce tvrdí vždy jen jedna revize. Dokumenty
vydané z původní revize zůstávají platné a čitelné, každý se váže na svou
revizi. Archivní export nese celý řetěz revizí.

Prázdný technický běh smažete tlačítkem **Smazat prázdný běh**, i po jeho
zrušení. Tlačítko se ukáže, jen když běh nemá revizi, uzamčené vstupy,
výpočet, dokument, podání, platbu ani účetní stopu. Běh s věcnou evidencí
zůstává kvůli auditu dohledatelný a jde jen zrušit. Zrušený běh za období
zůstává a pokračuje se v něm přes **Začít z opravených vstupů**. Špatné datum výplaty
opravíte tlačítkem **Změnit datum výplaty**. Zrušený převzatý běh založení
nového běhu za stejné období nebrání.

### 80.11.3 Schvalování vstupů

Vstupy se nemusí schvalovat po jednom. **Rychlý měsíční vstup** uloží řádky
rovnou jako schválené, má-li uživatel právo mzdové vstupy schvalovat; bez
něj vzniknou koncepty a schválí je někdo jiný. Vstupy zadané v
`Mzdy → Mzdové složky a vstupy` vznikají vždy jako koncept, aby šly upravit
i zrušit.

Koncepty, které v běhu zbyly, schválíte hromadně u blokace v kartě běhu,
nebo ve mzdových vstupech tlačítkem **Schválit N odpovídajících filtru**.
Odkaz u blokace otevře seznam konceptů měsíce. Schvalují se všechny koncepty
bez ohledu na počet; schválený se přeskočí, takže je bezpečné tlačítko použít
znovu. Dvoustupňový režim tak zůstává možný, ale není povinný.

### 80.11.4 Záporná čistá mzda

Čistá mzda jedné osoby může vyjít záporně, typicky když se v měsíci bez
peněžního příjmu doplácí zdravotní pojištění. Výpočet ji nezaokrouhlí na nulu
ani nezastaví. Vznikne **pohledávka za zaměstnancem**, která se vykazuje
samostatně, nesčítá se do čistých mezd a nevytvoří platební závazek. Do
bankovní dávky se proto nikdy nedostane s obráceným znaménkem. Zápočet
pohledávky v dalším měsíci je ruční úkon účetní; § 147 zákoníku práce omezuje,
co lze srazit bez souhlasu zaměstnance.

### 80.11.5 Trvající vztah bez příjmu

Vztah, za který se v měsíci nic nezúčtovalo, se v JMHZ hlásí nulovým
formulářem osoby. Nulový formulář vznikne jen z výslovně zadané nuly: zadejte
u základní složky 0 Kč. Běh bez jakéhokoli vstupu dál zastaví zapomenutou mzdu.
V měsíci bez příjmu se pro hlášení nevyžaduje průměrný výdělek; existující
průměr se vykazuje dál.

Hlášení bez jediného formuláře osoby se nepřipraví: řádné JMHZ jen se
souhrnnou a pojistnou částí ČSSZ odmítne (kontrola 232). Za měsíc, ve kterém
netrvalo žádné zaměstnání, se JMHZ nepodává (§ 7 odst. 2 zákona č. 323/2025
Sb.). Pokud už firma nikoho nezaměstnává, podejte odhlášku z evidence
zaměstnavatelů.

### 80.11.6 Rozpad daně a rozklad čisté mzdy

Po výpočtu je u běhu **Rozpad daně ze závislé činnosti**. Pro každého
zaměstnance ukazuje zdanitelný a zákonně zaokrouhlený základ, základ a sazbu
pásem, daň před slevami, uplatněné a skutečně použité slevy, zvýhodnění na
děti, daňový bonus a případnou srážkovou daň. U souběhu vztahů je vidět, který
příjem spadl do zálohového nebo srážkového režimu.

Stav **Vyžaduje ruční kontrolu** není vypočtená nula. Rozpad vypíše konkrétní
důvody, například neověřené prohlášení k dani, rezidenci nebo nárok na dítě.
Nejdřív opravte podklad na kartě osoby, potom vytvořte novou revizi výpočtu.
Historický snímek se zpětně nemění.

U schválené revize nabídne karta běhu **Rozklad čisté mzdy**. Pro vybranou
osobu ukáže hrubý příjem, odvody zaměstnance, daň a bonus, čistou mzdu před
srážkami, jednotlivé srážky s titulem a pořadím, exekuční srážku a částku
k výplatě včetně rozdělení mezi platební cíle. Údaje se čtou ze zmrazené
revize, takže je pozdější změna dohody ani výplatního pravidla nezmění.
Zobrazí se vždy jen vybraná osoba a bankovní cíl jen maskou účtu.

### 80.11.7 Co se děje při schválení

Výpočet odděluje hotovost zahrnutou do exekučního základu od částek, které se
nesrážejí (například správně klasifikované cestovní náhrady). Vypočtená
srážka sníží částku k výplatě, ale neměnný výsledek a evidence **sraženo /
deponováno** vzniknou až se schválením. Neúplné důkazy, více plátců bez
ověřeného rozdělení nebo jiný stav vyžadující posouzení schválení zablokují.

Schválení promítne vypočtené srážky do evidence, která se jen doplňuje.
Oprava nepřepíše původní pohyb: zvýšení přidá jen rozdíl a snížení vytvoří
reverzi navázanou na původní sražení. Opakované schválení částku nezapíše
podruhé.

Schválení zároveň zařadí generování výplatní pásky každé zpracované osoby
(vzniknou na pozadí) a v podvojném
účetnictví rozdílový mzdový deník. Použijí se předkontace zmrazené při
uzamknutí vstupů, takže pozdější změna nastavení nezmění zkontrolovanou
revizi. Je-li účetní období uzamčené, datum deníku se posune na první otevřený
den. Schválení, zákonné kumulace, účetní zápis i pásky tvoří jeden celek:
selže-li některý krok, běh zůstane **Zkontrolováno** a nevznikne částečně
schválená mzda.

> [!WARNING]
> Produkční schválení vyžaduje odborně schválená a aktivní legislativní
> pravidla pro příslušné období. Neaktivní nebo neúplná pravidla výpočet
> označí pro ruční kontrolu a schválení zablokují. Chybějící zákonné údaje
> aplikace neodhaduje.

V podvojném účetnictví pak pro schválenou revizi porovnáte mzdy, deník
a platební závazky na stránce `Mzdy → Mzdové běhy → Shoda účtování mezd` (viz
[Shoda účtování mezd](81_Shoda_uctovani_mezd.md)). Stránka je jen informační
a nic nezapisuje.

### 80.11.8 Obnovení podkladů

Zamknutí vstupů i otevření opravy zmrazí snímek podkladů a **Přepočítat**
počítá vždy z něj. Karta rozpracovaného běhu (vstupy uzamčeny, spočítáno nebo
otevřená oprava) hlídá, jestli od zmrazení přibyly nebo se změnily schválené
mzdové vstupy, nepřítomnosti, pracovní vztahy v období nebo zákonná evidence
osob.

**Obnovit podklady** založí novou revizi téhož druhu (opravná zůstává
opravnou) ze stejných podkladů, jaké by vzalo zamknutí vstupů, nově schválené
vstupy zamkne a běh vrátí k přepočtu. Rozpracovaná revize zůstane v historii
jako zahozená. Schválenou revizi obnova nikdy nemění. Výjimku schválenou
u varování předchozí revize nová revize převezme, pokud má varování stejný
kód, týká se stejné osoby nebo vztahu a má doslova stejný text; zůstane
původní důvod i autor a historie běhu zapíše „Výjimky převzaté z předchozí
revize“. Změněné varování vyžaduje výjimku znovu. Totéž platí pro opravu
schváleného běhu a pro nový start zrušeného běhu. Vstupy vztahů, které nová
revize už nezná (nenastoupil, ukončený vztah), obnova odemkne, takže je jde
zrušit nebo přesunout.
Pokud se podklady od zmrazení nezměnily (stejné vstupy i stejné nálezy
kontrol), nová revize nevznikne: běh zůstane ve stejném stavu i se spočítaným
výsledkem a aplikace ohlásí, že se nic nezměnilo. Opakované kliknutí tak
historii běhu nezaplní prázdnými revizemi.
Obnovit podklady smí uživatel s právem počítat mzdy a zapisovat mzdové vstupy.

Zadali jste v otevřené opravě něco špatně, třeba zápornou nebo chybnou
částku? Vstup opravte nebo smažte a klikněte na **Obnovit podklady**.

Opravu nakonec nechcete vůbec? **Zahodit opravu** zahodí rozpracovanou
opravnou revizi a vrátí běh na schválenou revizi a do stavu, ve kterém byl
před žádostí o opravu (Schváleno, Zaúčtováno, Platby připraveny, Uhrazeno
nebo Uzavřeno). Schválená revize, zaúčtování, platby i podání platí dál
a měsíční hlášení se připravuje zase z ní. Vstupy, se kterými schválená
revize počítala, se znovu zamknou. Vstup zadaný nebo upravený během opravy
zůstane, jak je; aplikace po zahození řekne, kolik takových změn podkladů je,
a do mzdy se dostanou až další opravou. Akci smí uživatel s právem kontrolovat
mzdy, stejně jako vyžádání opravy.

**Zrušit běh** je skutečné zrušení: běh zůstane ve stavu **Zrušeno** a měsíc
dokončíte až další opravou. Opravu vyžádanou omylem, kterou jste ještě
neotevřeli, vezměte zpět tlačítkem **Vzít žádost o opravu zpět**.

Schválení revize, ke které existují novější podklady, aplikace odmítne. Nejde
o varování s výjimkou: schválený vstup, který by revize vynechala, by zůstal
navždy nezaúčtovaný a nevyplacený.

### 80.11.9 Hromadné doplnění výchozí zákonné evidence

Po převzetí zaměstnanců z importu nemají osoby daňovou rezidenci ani
příslušnost k pojištění. Chybějící záznam o slevě pracujícího důchodce výpočet
nezastaví: slevu uplatňuje zaměstnanec sám, takže bez záznamu se neuplatňuje.

Náhled bere všechny osoby, které by vzal mzdový běh za daný měsíc, a ukáže:

- kolika osobám se doplní česká daňová rezidence, česká příslušnost
  k pojištění bez formuláře A1 a neuplatňování slevy pracujícího důchodce
  (sleva jen u osob mladších 60 let se známým datem narození),
- vyřazené osoby s důvodem: cizí prvek (adresa v cizině, cizí občanství,
  povolení k pobytu nebo práci, cizí legislativa, formulář A1, zahraniční
  pojištění nebo daňový režim, zahraniční údaj v evidenci), chybějící
  pracovní vztah v měsíci nebo vztah ukončený ve schváleném období,
- cizince, kterým brání jen občanství nebo povolení k pobytu. Žijí-li
  a pracují v Česku bez formuláře A1 (typicky agentura s občany Ukrajiny
  a Slovenska), zaškrtněte **Potvrzuji, že … cizinců … tu žije a pracuje bez
  formuláře A1**. Doplní se jim česká daňová rezidence (§ 2 odst. 2 ZDP)
  a česká příslušnost k pojištění (čl. 11 nařízení 883/2004) s poznámkou
  o potvrzení. Adresa v cizině, A1 nebo cizí režim zůstávají vyloučením,
- osoby bez zdravotní pojišťovny s odkazem na **Zdravotní pojišťovny
  hromadně**; výchozí stav pojišťovnu nezná, takže ji tato akce nedoplní,
- osoby bez prohlášení poplatníka.

Existující záznam se nikdy nepřepíše ani neukončí. Údaje platí od prvního dne
měsíce, u pozdějšího nástupu od měsíce nástupu. Do období se schválenou mzdou
se nezapisují a platí až od dalšího měsíce. Volba **Zapsat chybějící
prohlášení jako nepodepsané** je ve výchozím stavu vypnutá. Náhled u ní
jmenovitě vypíše osoby, kterým by nepodepsané prohlášení mohlo přepnout
zdanění na srážkovou daň. Týká se to každého druhu vztahu, i pracovního
poměru: bez prohlášení se sráží v každém měsíci, kdy příjem od vás nedosáhne
rozhodné částky (§ 6 odst. 4 ZDP). Zápis jde osobu po osobě stejnou cestou
jako karta osoby.

Spočítaný běh počítá ze zmrazeného snímku, samotný přepočet proto doplněné
údaje nevezme. Po uložení dialog nabídne další krok: u konceptu **Spočítat
mzdy**, u rozpracovaného běhu **Obnovit podklady** (potom spočítejte mzdy),
u zrušeného nebo opravného běhu otevření nové revize a u schváleného běhu
**Vyžádat opravu**.

Měsíční hlášení JMHZ ani export zaměstnanců ČSSZ kód zdravotní pojišťovny
nenesou. Po převzetí z hlášení ji proto v evidenci nemá nikdo a výpočet
zdravotního pojištění skončí chybou. **Zdravotní pojišťovny hromadně**
vypíše osoby, kterým ve zvoleném měsíci trvá vztah a pojišťovnu nemají.
Výchozí měsíc platnosti je měsíc nástupu. Zápis jde osobu po osobě do zákonné
evidence stejně jako na kartě osoby a výsledek ukáže, u koho se uložit
nepodařilo a proč.

Výjimky z minima zdravotního pojištění (například péče o dítě do 7 let
potvrzená pojišťovnou) a člena družstva nebo SVJ hromadné akce nedoplňují;
evidují se na kartě osoby a vztahu, viz [Zaměstnanci](86_Zamestnanci.md).

### 80.11.10 Místo výkonu práce pro JMHZ

Měsíční hlášení ČSSZ vyžaduje u každého vztahu místo výkonu práce jako kód
obce a státu z číselníku ČSSZ. Místo výkonu práce je sjednané v pracovní
smlouvě, aplikace ho proto neodhaduje. Náhled za zvolený měsíc ukáže, kolik
vztahů pracoviště nemá, kolik ho má ověřené a kolik vyplněné, ale
neověřitelné. Neověřitelné se nepřepisuje; opravte ho na kartě vztahu.

Obec a stát se ověří proti číselníku ČSSZ platnému po celý vykazovaný měsíc
a zapíší se jako oprava platné verze podmínek vztahu, stejně jako na kartě
vztahu, včetně záznamu v historii změn. Vyplněné pracoviště se nikdy
nepřepíše. Vztahy hlášené formulářem vězně, jiného příjmu nebo
mezinárodního pronájmu pracovní síly pracoviště nevyžadují.

### 80.11.11 Varování a jejich skrytí

Kontroly běhu se dělí na **blokující chyby** (zastaví výpočet nebo
schválení), **varování s výjimkou** (schválení čeká, dokud k nim neschválíte
výjimku) a **varování** (informace, schválení nezastaví). Varování vidíte
v kontrole před zahájením a na kartě běhu do jeho schválení. Schválením je
odsouhlasíte, takže u schváleného, zaúčtovaného, placeného i uzavřeného běhu
karta ukazuje jen blokující chyby a odkaz **Varování při výpočtu (N)**, který
je na požádání rozbalí.

Skrytí platí pro všechny další i už existující běhy, dokud ho neobnovíte.
**Skrýt tento typ ve firmě** platí i pro nové osoby. Skrytá varování se
nepočítají do kontrol. Souhrnná varování o počtu osob (nepodepsané
prohlášení, rezidence u nepodepsaných, chybějící zdravotní pojišťovna nebo
příslušnost k sociálnímu pojištění) se po skrytí části osob ukážou se sníženým
počtem a zmizí, až jsou skryté všechny dotčené osoby.

Varování o chybějící registraci u ČSSZ u dohody bez účasti na pojištění jde
skrýt po vztazích: použijte ho, když jste registraci podali mimo aplikaci
(například **Skrýt u vybraných** pro všech 300 dohod najednou). U vztahu
s účastí na pojištění je to varování s výjimkou a skrýt nejde.

Přehled skrytí v `Mzdy → Nastavení mezd`, záložce **Skrytá varování**, je
seskupený podle typu, s tím, kdo a kdy varování skryl a proč. Obnovit jde
jednotlivě i celou skupinu. Skrytí i obnovení se zapisují do auditního logu.
Skrývat a obnovovat smí uživatel s právem schvalovat mzdové běhy.

Skrýt nejde blokující chyby, varování s výjimkou ani překročení zákonných
limitů (dohoda o provedení práce nad 300 hodin, průměr dohody o pracovní
činnosti, přesčasy, exekuce, sleva na pojistném). Upozornění, že se dohoda
o provedení práce blíží limitu (od 240 hodin), skrýt jde po vztazích. Až
hodiny limit překročí, objeví se samostatné varování, které skrýt nejde.

### 80.11.12 Převzaté měsíce roku přechodu

Firma, která přešla z jiného mzdového programu uprostřed roku, má v roce
přechodu měsíce vedené původním programem a měsíce, které počítá MyÚčto.
Hranicí je první mzdový měsíc nastavený u mzdového modulu. Za měsíc pod
hranicí mzdový běh založit nejde, MyÚčto ten měsíc nepočítalo.

Panel **Převzaté měsíce roku přechodu** zabírá ve výchozím stavu jeden řádek
s rozsahem převzatých měsíců a hranicí. Tlačítkem **Zobrazit** se rozbalí
seznam historických měsíců s převzatými mzdami (z převodu z PAMICA, POHODY,
PREMIER, z importu CSV/XLSX nebo ze sestavy Money S3). Dokud nějaký měsíc čeká na převzetí, panel
se rozbalí sám. Rozbalení si aplikace pamatuje pro každého uživatele v jeho
prohlížeči. Panel se ukazuje jen při výběru období v roce přechodu (jiný rok
jen tehdy, když v něm měsíc čeká na převzetí) a u firmy bez převzatých měsíců
se nezobrazí. Převod z Money S3 převzaté mzdy jednotlivých zaměstnanců nemá
(Money je vede v šifrované databázi agendy); protokol převodu ukáže jen
kontrolní úhrny celé firmy po měsících, viz
[§ 106.10.2.2](106_Prechod_z_Money_S3.md#1061022-mzdy). Mzdy po zaměstnancích
nahrajete ze sestavy Money **Vyúčtování mezd**, viz
[§ 113.4.1](113_Prechod_mezd_v_prubehu_roku.md#11341-sestava-money-s3-vyuctovani-mezd).

**Převzatý běh** je zrcadlo cizího výpočtu, ne pracovní dokument:

- Nic se nepočítá. Výsledek vzniká součtem převzatých řádků za měsíc;
  chybějící veličina zůstane nulová a nedopočítává se.
- Neprochází workflow. Nemá revizi, nejde uzamknout, přepočítat,
  zkontrolovat ani schválit. V seznamu běhů má štítek **Převzato**.
- Nezaúčtovává se. Doklady za historická období jsou v účetnictví už
  z převodu, druhý zápis vzniknout nesmí ani nemůže.
- Neopravuje se. Cestou zpět je **Zrušit převzetí** s důvodem.
- Nevstupuje do zákonných výstupů. Evidenční list, roční zúčtování,
  potvrzení o zdanitelných příjmech, vyúčtování daně ani hlášení pro ČSSZ
  a zdravotní pojišťovny z převzatého běhu nečerpají. Převzatá čísla pro ně
  mají vlastní cestu a nikdy se nesmí dostat do tiskopisu jako údaj
  spočítaný aplikací.

#### Doložení plateb za historický měsíc

Pod **Zobrazit doložení plateb** rozlišuje aplikace dvě jistoty:

- **Čistá mzda** je po osobách. Nese-li převzatý záznam datum výplaty,
  zobrazí se u částky; jinak zůstane sloupec **Zaplaceno** prázdný
  s poznámkou *datum neznámé*.
- **Odvody a srážky** (sociální a zdravotní pojištění, záloha na daň,
  srážková daň, daňový bonus, srážky ze mzdy) jsou součtem složek převzaté
  mzdy za celou firmu. Datum u nich není a nedoplňuje se, převzatá data
  nenesou doklad o odeslané platbě. Záloha na daň a daňový bonus zůstávají
  zvlášť, protože jejich rozdíl by byl dopočet aplikace, ne doložení.

Doložení plateb **není platba**. Nevzniká z něj platební závazek, dávka ani
úhrada, takže se neobjeví v saldu mzdových příkazů, v hlídači termínů ani
v účetním deníku. Za historický měsíc MyÚčto nikdy nic nedlužilo: závazek
vznikl i zanikl v původním programu a jeho účetní obraz je v knihách
z převodu. Otevřený závazek by trvale znečistil saldo dávno zaplacenými
částkami. Pro měsíce, které počítá MyÚčto, fungují mzdové příkazy, úhrady
i saldo dál přes [mzdové příkazy a úhrady](82_Platby_a_uhrady.md).

### 80.11.13 Zákonné výchozí stavy ve výpočtu

Výpočet nechce víc údajů, než vyžaduje zákon. Kde zákon určuje výchozí stav,
počítá s ním a běh na chybějící údaj jen upozorní souhrnným varováním
s odkazem na hromadnou opravu:

- **Bez záznamu o prohlášení poplatníka** se osoba počítá jako nepodepsaná
  (§ 38k ZDP): bez slev a u dohody nebo zaměstnání malého rozsahu pod
  rozhodnou částkou se daní zvlášť sazbou 15 % (§ 6 odst. 4 ZDP). Zastaví jen
  prohlášení vedené jako neověřené.
- **Daňová rezidence** u nepodepsaného prohlášení výpočet nezastaví: bez
  podpisu se slevy neuplatní a daň je stejná u rezidenta i nerezidenta.
  Doplňte ji před potvrzením o příjmech nebo podpisem prohlášení.
- **Zdravotní pojišťovna a příslušnost k sociálnímu pojištění** u dohody:
  dohoda bez práce v měsíci nebo s příjmem pod rozhodnou částkou účast
  nezakládá, pojistné nevzniká a výpočet doběhne. Vznikne-li účast, výpočet
  osobu zastaví. U pracovního poměru se chybějící údaj hlásí jako dřív.
  Kód pojišťovny vyžaduje registrace u ČSSZ (kód 999, není-li znám)
  a příslušnost měsíční hlášení JMHZ; to hlídají jejich kontroly.
- **Počáteční roční úhrny** při převzetí mezd v průběhu roku: měsíční výpočet
  daně může pokračovat. V lednu ještě není co sčítat. Od února při kladném
  základu sociálního pojištění doložte
  dřívější základy u téhož zaměstnavatele kvůli ročnímu stropu. Údaje zapište
  na kartě pracovního vztahu v části **Počáteční stavy** nebo je načtěte přes
  **Mzdy → Importy → JMHZ**. Nulový stav uložte, pokud jste ověřili, že
  zaměstnanec u vás dříve v tomto roce pojistný příjem neměl. Při nulovém
  základu za aktuální měsíc úhrn výši pojistného neovlivní. Úhrny potřebuje
  také roční zúčtování a potvrzení o příjmech.
- **Roční strop sociálního pojištění** u souběžných vztahů: je-li strop už vyčerpán,
  pojistné je nulové. Pokud zbývající část nestačí na všechny kladné základy,
  v kontrolách vypočteného běhu klikněte na **Doložit pořadí vztahů**.
  Tlačítko **Předvyplnit podle pořadí v seznamu** nabídne číslování shora dolů.
  Návrh můžete změnit. Podle podkladu vyberte pořadí od 1 pro vztah, kterému se zbývající základ přiřadí
  jako první. Uveďte odkaz na doklad a použijte **Uložit pořadí a přepočítat**.
  Pořadí se uloží do revize spolu s odkazem a autorem. Před schválením
  je můžete ze stejného místa upravit. Při změně podkladů zaměstnance
  jej posuďte znovu podle aktuálního výpočtu.
- **Příspěvek na stravování** před vyhláškou o stravném na nový rok se
  schválí jako celý zdanitelný a pojistný příjem s poznámkou; osvobozenou
  část dorovnejte opravou po vyhlášení.

## 80.12 Související kapitoly

- [Úplné mzdy](75_Uplne_mzdy.md): průvodce celým mzdovým měsícem.
- [Absence a dovolená](76_Absence_a_dovolena.md) a
  [Docházka a směny](77_Dochazka_a_smeny.md): podklady běhu.
- [Rychlý měsíční vstup](79_Rychly_mesicni_vstup.md) a
  [Mzdové složky a vstupy](91_Mzdove_slozky_a_vstupy.md).
- [Shoda účtování mezd](81_Shoda_uctovani_mezd.md),
  [Mzdové příkazy a úhrady](82_Platby_a_uhrady.md),
  [Dokumenty a výstupy](83_Dokumenty_a_vystupy.md),
  [Podání a hlášení](85_Podani_a_hlaseni.md).
- [Přechod mezd v průběhu roku](113_Prechod_mezd_v_prubehu_roku.md).
- [Mzdy pro stovky zaměstnanců a brigádníků](122_Mzdy_pro_stovky_zamestnancu.md):
  měsíc agentury s DPP a větší firmy krok za krokem.
