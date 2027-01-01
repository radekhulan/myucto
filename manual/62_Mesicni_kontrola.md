# 62. Měsíční kontrola

> Kontrolní brána nad živými účetními daty: spustí stejnou sadu kontrol jako předběžný krok roční uzávěrky, kdykoli během roku. Nic sama neopravuje a nevytváří ani neukládá uzávěrkový krok, takže ji můžete opakovat po každé opravě. Pro účetní, která chce před DPH a uzávěrkou vědět, co je v účetnictví potřeba dořešit.

## 62.1 Kdy to potřebujete

Kapitolu otevřete, když:

- skončil měsíc nebo čtvrtletí a chcete ověřit, že je účetnictví úplné,
- se chystáte podat přiznání k DPH a chcete mít jistotu, že souhlasí účet 343,
- potřebujete zjistit, proč kontrolní firemní pruh v [Přehledu firem](51_Prehled_firem.md) svítí,
- chcete po podání daní zamknout účtování k datu,
- připravujete [Měsíční přehled](63_Mesicni_report.md) pro klienta.

### 62.1.1 Kdy co udělat

<!-- cols: 26 44 30 -->
| Kdy | Co udělat | Kde v aplikaci |
|---|---|---|
| po skončení měsíce, před DPH | Spustit kontrolu za měsíc a vyřešit nálezy | `Účetnictví → Měsíční kontrola`, [§ 62.3](#623-krok-za-krokem-spusteni-kontroly-a-vyreseni-nalezu) |
| po skončení čtvrtletí | Spustit kontrolu za kvartál | stejná stránka, volba **Kvartál** |
| po doloženém podání daní | Zamknout účtování k datu | tlačítko **Uzamknout k datu**, [§ 62.4](#624-krok-za-krokem-zamek-uctovani-k-datu) |
| před uzávěrkou | Spustit kontrolu za celé období | volba **Vlastní od-do** |

## 62.2 Než začnete

1. **Podvojné účetnictví a právo číst účetnictví.** Stránka je dostupná firmám s podvojným účetnictvím a uživatelům s právem číst účetnictví.
2. **Založené účetní období.** Bez něj stránka vyzve: **Nejprve založte účetní období.** Nabízí období ve stavu otevřené nebo uzavírá se.
3. **Doúčtované doklady.** Nálezy o nezaúčtovaných dokladech se řeší v [K doúčtování](54_Rucni_fronta_doctovani.md).
4. **Právo změnit zámek.** Potřebujete zápis do **Spravovat období**, nebo jako interní uživatel do **Posunout zámek účtování k datu**. Samotné čtení účetnictví nestačí.

## 62.3 Krok za krokem: spuštění kontroly a vyřešení nálezů

1. Otevřete `Účetnictví → Měsíční kontrola`.
2. V poli **Účetní období** zvolte období.
3. V poli **Rozsah** zvolte **Měsíc**, **Kvartál** nebo **Vlastní od-do**. Rozsah musí ležet uvnitř vybraného období a datum **Od** nesmí být po datu **Do**.
4. Klikněte na **Spustit kontrolu**.
5. Projděte tabulku. Každý řádek ukazuje stav (**V pořádku** nebo **K řešení**), název kontroly a nález.
6. Kliknutím na počet nálezů otevřete živý detail (náhled je omezený na 50 nálezů). Úplný seznam stáhnete jako CSV. U účtů a dokladů jsou odkazy na opis účtu, deník, fakturu nebo kartu majetku.
7. Porovnejte nález s nezávislým podkladem, nejen s jinou obrazovkou aplikace.
8. Opravte zdrojový doklad, platební vazbu, účetní zápis nebo nastavení podle skutečné příčiny. U kontroly spárovaných plateb může nabídka **Doúčtovat** vytvořit návrh vyrovnaného zápisu. Nevyplývá-li z dat řešení, otevře se prázdný ruční zápis.
9. Kontrolu spusťte znovu.
10. Po vyřešení měsíce připravte [Měsíční přehled](63_Mesicni_report.md).

**Jak poznáte, že je hotovo:** Všechny řádky mají stav **V pořádku**, nebo u zbývajících nálezů víte, proč zůstávají. Zelený stav má být důsledkem opravy zdroje, ne ručního dorovnání bez podkladu.

> [!WARNING]
> Zelená kontrola neprokáže existenci případu, který v systému nemá žádná data. Nenahrazuje inventurní soupis, potvrzení banky, partnerské odsouhlasení ani odborný úsudek účetní.

## 62.4 Krok za krokem: zámek účtování k datu

Zámek použijte po doloženém podání daní.

1. V horní části stránky vidíte aktuální stav (**Období není uzamčeno.** nebo **Uzamčeno k datu**).
2. Klikněte na **Uzamknout k datu**.
3. V okně **Uzamknout účtování k datu** vyplňte **Uzamčeno k** (prázdné datum zámek zruší).
4. Vyplňte **Zdůvodnění**, například: podáno přiznání DPH za červen.
5. Klikněte na **Uložit zámek** a potvrďte dotaz. Aplikace upozorní, že doklady s datem do zámku už nepůjde zaúčtovat.

**Jak poznáte, že je hotovo:** Stránka hlásí **Zámek k datu byl uložen.** a doklady s datem do zámku už nejde zaúčtovat ani přeúčtovat.

> [!TIP]
> Oprávněný uživatel může zámek nastavit, posunout nebo zrušit. Samostatné právo posunout zámek nedovoluje návrat přes podané DPH nebo uzavřené účetní období; k tomu je nutná správa období nebo oprávnění správce firmy a přihlášení v aplikaci. Každá změna ukládá do auditní stopy původní hodnotu, novou hodnotu a zdůvodnění. Podrobnosti jsou v [Účetním deníku](52_Ucetni_denik.md#521410-zamek-uctovani-k-datu).

## 62.5 Když něco nejde

<!-- cols: 30 34 36 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| **Nejprve založte účetní období.** | Není založené žádné účetní období | Založte ho v `Nástroje → Uzávěrka` ([Uzávěrka](72_Uzaverka.md)). |
| Starší uzavřené období není ve výběru | Stránka uzavřená období nenabízí | Použijte otevřené období; uzavřená období kontroluje [Uzávěrka](72_Uzaverka.md). |
| Měsíční běh upozorní na problém mimo vybraný měsíc | Celoroční invarianty (návaznost předchozího období, deník celého období, inventarizace, roční odpisy) jsou svázané s celým obdobím | Nález řešte, i když netýká zobrazeného měsíce. |
| Předchozí období není uzavřené | Bezprostředně předchozí období musí být uzavřené nebo schválené | Dokončete nebo vědomě znovu otevřete předchozí období. Leží-li předchozí období celé před začátkem účetnictví, kontrola vypíše jeho zápisy a postup: zaúčtování zrušit a prázdné období smazat ([Uzávěrka § 72.3.1](72_Uzaverka.md#7231-smazat-omylem-vznikle-obdobi)). |
| Otevřená období bez zápisů před začátkem účetnictví | Období předchází datu aktivace nebo prvnímu období vytvořenému při založení firmy a v deníku k němu není žádný zápis | Odkaz z nálezu otevře stránku **Účetní období** se zvýrazněným rokem. Období, které nic nenese, smažte akcí **Smazat**. |
| Období založená zaúčtováním s příliš vzdáleným začátkem | Období začíná nejdříve 1. ledna roku, který je o dva roky pozdější než aktuální kalendářní rok | Podle počtu zápisů v nálezu ověřte v deníku, proč období vzniklo. |
| Deník není vyrovnaný | Součet MD a Dal celého období se neshoduje | Dohledejte zápis a neopravujte ho nepodloženým dorovnáním. |
| Odchylka kurzu proti ČNB | Upozornění, ne automatická oprava | Pevný, celní nebo jiný doložený kurz může odchylku vysvětlit. Kurz nepřepisujte jen kvůli zelené kontrole. |
| Zámek nejde uložit | Chybí právo ke změně zámku, zdůvodnění má méně než 5 znaků nebo návrat zasahuje do chráněného období | Ověřte konkrétní oprávnění a ochranu období, doplňte zdůvodnění. |
| Nenulový zůstatek je zelený | U informačních kontrol může být výsledek v pořádku, i když seznam nebo zůstatek vyžaduje kontrolu | Otevřete opis účtu a doložte, proč účet k rozhodnému dni zůstává otevřený. |

## 62.6 Podrobnosti a pravidla

### 62.6.1 Výběr období a rozsahu

Nejdříve vyberte účetní období. Stránka nabízí období ve stavu
**Otevřené** nebo **Uzavírá se**. Následně zvolte:

- **Měsíc** - kalendářní měsíc oříznutý na hranice fiskálního období,
- **Kvartál** - čtyři po sobě jdoucí tříměsíční bloky od začátku fiskálního
  období,
- **Vlastní od-do** - datum od a do.

Rozsah musí ležet uvnitř vybraného účetního období a datum od nesmí být po
datu do. Stejnou čtecí kontrolu lze provést i nad uzavřeným obdobím,
ale stránka uzavřená období ve výběru nenabízí.

Kontroly mají dva časové režimy:

- položkové kontroly používají vybraný interval nebo stav **k datu do**,
- celoroční invarianty, například návaznost předchozího období, deník celého
  období, inventarizace a roční odpisy, zůstávají svázané s celým fiskálním
  obdobím i při výběru jednoho měsíce.

Proto může měsíční běh upozornit i na problém, který není omezen jen na
zobrazený měsíc.

### 62.6.2 Jak číst výsledek

Každý řádek ukazuje stav, název kontroly a buď hodnotu, nebo počet nálezů.
Kontroly mají závažnost:

- **chyba** - celoroční strukturální problém, který může blokovat uzavření
  knih,
- **varování** - stav vyžadující doložení nebo opravu, ale nemusí být sám o
  sobě účetní chybou,
- **informace** - podklad k odbornému posouzení.

Tabulka používá pro každý řádek stav **V pořádku** nebo **K řešení**; samostatný barevný rozdíl závažnosti v ní není. U informačních
kontrol může být stav v pořádku, i když seznam nebo nenulový zůstatek vyžaduje
kontrolu účetní.

Kliknutím na počet se otevře živý detail. Náhled je omezený na 50 nálezů.
Popup si data při prvním otevření znovu načte, aby neukazoval starý stav po
opravě. Úplný seznam lze stáhnout jako **CSV** bez tohoto stropu. U účtů a
dokladů jsou dostupné prokliky na opis účtu, deník, fakturu nebo kartu majetku.

U kontroly spárovaných plateb může nabídka **Doúčtovat** vytvořit návrh
vyrovnaného zápisu. Pokud z dat neplyne jednoznačné řešení, otevře se prázdný
ruční zápis; nesoulad názvu protistrany se účetním zápisem neopravuje.

### 62.6.3 Kontroly období a deníku

| Kontrola | Co server ověřuje | Doporučený postup |
|---|---|---|
| Předchozí období není uzavřené | Bezprostředně předchozí období musí být uzavřené nebo schválené. | Dokončit nebo vědomě znovu otevřít předchozí období. |
| Nenulové výsledkové zůstatky před začátkem období | Náklady a výnosy před počátkem období nemají zůstat otevřené. | Prověřit uzavření a otevření knih. |
| Koncepty v deníku | V celém období existují zápisy, které nejsou zaúčtované. | Dokončit nebo odstranit koncepty. |
| Deník není vyrovnaný | Součet řádků MD a Dal celého období se neshoduje. | Jde o strukturální problém; dohledat zápis a neopravovat jej nepodloženým dorovnáním. |
| Nezaúčtované vydané/přijaté doklady | V zadaném rozsahu existují zaúčtovatelné doklady bez účetního zápisu; zálohové přijaté výzvy se vylučují. | Otevřít filtrovaný seznam, ověřit doklady a zaúčtovat je. |
| Zápisy bez popisu | Zaúčtovaný zápis v rozsahu nemá obsah účetního případu. | Doplnit popis na zdroji nebo u povoleného ručního zápisu. |
| Stornovaný doklad s aktivním zápisem | Evidence dokladu tvrdí storno, deník stále obsahuje živý předpis. | Opravit vazbu řízeným stornem nebo synchronizací zdroje. |

### 62.6.4 Zůstatkové a inventarizační kontroly

| Oblast | Kontrolované účty nebo stav |
|---|---|
| Peníze na cestě | 261 k datu konce rozsahu; řádně doložený převod přes hranici období může být v pořádku. |
| Vnitřní zúčtování | 395. |
| Pořízení majetku | 041 a 042. |
| Pořízení zásob | 111 a 131. |
| Zálohy | 314 a 324; otevřený zůstatek může být legitimní nevypořádaná záloha. |
| Vlastní průběžné účty | Všechny aktivní účty označené v osnově jako zúčtovací. |
| Neobvyklá strana | Zůstatky účtů na jiné než očekávané straně podle typu účtu. |
| Výsledek hospodaření | Nerozdělený zůstatek účtu 431 k poslednímu dni období. |
| Inventarizace rozvahy | Nezaložená inventarizace je varování; rozpracovaná nebo dokončená s nevyřešenými rozdíly je chyba blokující uzavření knih. |
| Dohady a časové rozlišení | Informativní stavy 388/389 a 381–385; navíc varování na nerozpuštěné dohady přenesené z minulého období. |

Nenulový zůstatek není automaticky chyba. Účetní musí otevřít opis účtu,
identifikovat jednotlivé případy a doložit, proč k rozhodnému dni zůstávají
otevřené.

### 62.6.5 Doklady, platby, zálohy a měny

Kontrola porovnává evidenční stav dokladu, platební vazby a deník:

- zaplacené vydané faktury s otevřeným saldem na 311,
- zaplacené přijaté faktury s otevřeným saldem na 321,
- vydané a přijaté faktury uhrazené vícekrát: úhrady převyšují částku faktury, platba zřejmě patří k jiné faktuře,
- zaplacené proformy, které nemají inkaso na účtu přijatých záloh ani na 311,
- zaplacené zálohové přijaté faktury bez úhrady na 314,
- konečné přijaté faktury k záloze s daňovým dokladem k platbě, které zálohu neodečítají
  (DPH zálohy by se uplatnila podruhé; kontrola bere i starší období, postup opravy
  v [§ 23.8.1](23_Prijate_faktury.md#2381-vyuctovani-zalohy-ke-ktere-dodavatel-vystavil-danovy-doklad-k-platbe)),
- doklady stále ve stavu odeslané/přijaté, přestože účetní saldo už je
  vyrovnané,
- nesoulady spárované platby v částce, měně, protistraně nebo použití kurzu;
  u plateb kartou se protistrana neporovnává, banka v ní neuvádí obchodníka,
- realizované kurzové rozdíly, které nebyly zaúčtované na 563/663,
- otevřené cizoměnové položky určené k přecenění,
- řádky devizových účtů s neúplnou stopou měny a
  částky v cizí měně,
- odchylku uloženého kurzu dokladu od denního kurzu ČNB.

Kontrola ČNB je upozornění, ne automatická oprava. Pevný kurz, celní kurz nebo
jiný doložený zákonný postup může odchylku vysvětlit. Historický kurz
nepřepisujte jen proto, aby kontrola zezelenala; kurz faktury, kurz úhrady a
závěrkový kurz mají rozdílnou funkci.

Dvě varování hlídají agendu [Ostatní pohledávky a závazky](52_Ucetni_denik.md#521414-ostatni-pohledavky-a-zavazky):

- **Splátky ostatních položek po splatnosti bez úhrady** - potvrzená nebo zaúčtovaná položka má splátku s termínem do konce zvoleného rozsahu a zbývá z ní něco k úhradě. Nález je jedna položka, ukazuje součet zbytků splátek po splatnosti a nejstarší termín a odkazuje na detail položky. Zbytek počítá stejné pravidlo jako tabulka splátek (úhrada se váže na splátku, přebytek kryje další splátky). Řešení: přiřadit úhradu v detailu položky nebo v bance, případně opravit splátkový kalendář.
- **Zůstatek účtů ostatních pohledávek a závazků nesedí na otevřené položky** - jen podvojné účetnictví. Pro každý účet, na kterém leží zaúčtované ostatní položky (výchozí 315 a 325, jinak zvolený účet včetně analytiky), porovná zůstatek hlavní knihy k datu **Do** se součtem otevřených zbytků položek (zaúčtované položky bez úhrad, v Kč). Rozdíl nad 1 Kč je varování, ne chyba: účet mohou legitimně používat i jiné zápisy (ruční zápis, převzatý zůstatek, kurzové přecenění cizoměnové položky). Prověřte opis účtu a doložte rozdíl. Firmy v daňové evidenci tuto kontrolu nedostanou.

### 62.6.6 Majetek, daně a další zákonné oblasti

Součástí běhu jsou také:

- karta majetku v užívání bez účetního odpisu za fiskální rok,
- majetkové účty bez odpovídajících oprávek,
- prodej dlouhodobého majetku (641) bez odúčtování zůstatkové ceny (popis níže),
- nesoulad evidence drobného majetku proti obratu účtu 501.200,
- zůstatek účtu 343 proti přiznání k DPH za zvolený interval,
- oprávněnost čtvrtletního zdaňovacího období podle obratu minulého roku,
- vznik povinné registrace k DPH po překročení zákonného limitu,
- transakce se spojenými osobami a měřitelné odchylky jejich cen od
  srovnatelných cen nespojeným osobám,
- povinnost a vnitřní návaznost přehledu o peněžních tocích a změnách vlastního
  kapitálu u příslušné kategorie účetní jednotky,
- informační připomínka k zaúčtování splatné daně z příjmů přes krok uzávěrky.

**Prodej dlouhodobého majetku bez odúčtování zůstatkové ceny** (varování) hlídá
zapomenuté odúčtování prodaného majetku, typicky pozemku. Tržba z prodeje (účet 641)
se zaúčtuje s fakturou, ostatní položkou nebo pokladním dokladem, odúčtování
zůstatkové ceny (MD 541 / D 031, u odpisovaného majetku D 02x) je ale samostatný
interní doklad. Pozemky často nejsou v evidenci majetku, takže je nepohlídá ani
vyřazení karty. Kontrola čte deník:

- prodej je zaúčtovaný zápis s tržbou na 641 od začátku účetního období do data
  **Do**, ať pochází z faktury, ostatní položky, pokladny nebo ručního zápisu.
  Faktura vystavená jen kvůli DPH, jejíž tržbu nese jiný doklad, se tak nepočítá
  dvakrát,
- odúčtování je zápis s řádkem MD 541 nebo s řádkem Dal na majetkovém účtu 01x až
  03x (prodej plně odepsaného majetku 541 nemá). Zápis MD 541 / D 031 pokryje jeden
  prodej, interní doklad s více řádky pozemků pokryje tolik prodejů, kolik má řádků,
- odúčtování se přiřazují k prodejům postupně podle data. Nepokryté zůstanou
  nejnovější prodeje a ty kontrola vypíše s odkazem na doklad a na zápis tržby
  v deníku,
- prodej fakturou navázanou na vyřazenou kartu majetku se nehlásí, vyřazení karty
  odúčtování zaúčtovalo,
- u neziskových účetních jednotek (rámec 504) jde o účty 652 a 552.

Nález vyřešíte interním dokladem (tlačítko **Otevřít seznam** vede na
`Účetnictví → Interní doklady`) s datem prodeje: MD 541 / D 031 v ocenění pozemku.
Kontrola páruje počty, ne částky ani čísla dokladů, takže zelený stav neověřuje
správnost zůstatkové ceny. Pokud jeden řádek interního dokladu odúčtovává více
pozemků najednou, rozepište ho po pozemcích.

Kontrola ceny mezi spojenými osobami tvrdí odchylku jen tam, kde má srovnání
stejné položky vůči nespojeným osobám. Samostatný seznam transakcí se
spojenými osobami je informační podklad a vyžaduje dokumentaci ceny obvyklé.

### 62.6.7 Zámek účtování k datu

Nahoře je zobrazen aktuální stav zámku. Uživatel s právem číst účetnictví
stav vidí. Tlačítko **Uzamknout k datu** vyžaduje zápis do **Spravovat období**
nebo interní právo **Posunout zámek účtování k datu**. Stejnou podmínku
ověřuje server. Oprávněný uživatel může zámek:

- nastavit nebo posunout dopředu,
- posunout zpět v otevřeném a nepodaném rozsahu; přes podané DPH nebo uzavřené
  období jen se správou období nebo oprávněním správce firmy z přihlášené aplikace,
- zrušit prázdným datem.

Každá změna vyžaduje důvod o nejméně pěti znacích a ukládá do auditní stopy
původní hodnotu, novou hodnotu a zdůvodnění. Doklady s datem menším nebo
rovným zámku nelze nově zaúčtovat ani přeúčtovat. Podrobnosti jsou v
[Účetním deníku](52_Ucetni_denik.md#521410-zamek-uctovani-k-datu).

### 62.6.8 Co udělat s nálezem

1. Otevřete detail a zjistěte konkrétní doklady nebo účty.
2. Porovnejte nález s nezávislým podkladem, nikoli jen s jinou obrazovkou
   aplikace.
3. Opravte zdrojový doklad, platební vazbu, účetní zápis nebo nastavení podle
   skutečné příčiny.
4. Kontrolu spusťte znovu. Zelený stav má být důsledkem opravy zdroje, ne
   ručního dorovnání bez podkladu.
5. Po vyřešení měsíce připravte
   [Měsíční přehled](63_Mesicni_report.md) a po doloženém podání daní vědomě
   nastavte zámek.

Měsíční kontrola je široká technická brána, ale neprokáže existenci případu,
který v systému nemá žádná data. Nenahrazuje inventurní soupis, potvrzení
banky, partnerské odsouhlasení ani odborný úsudek účetní.

### 62.6.9 Kontroly po převodu dat

Několik kontrol hlídá stavy, které typicky zůstanou po převodu účetnictví z jiného
systému (POHODA, Money, ABRA). Každý nález má proklik na doklad, zápis, opis účtu nebo
agendu, kde se řeší.

| Kontrola | Co hlásí | Co udělat |
|---|---|---|
| Zůstatky na 261, 395 a 349 po zápisech | Zůstatek zúčtovacích účtů rozložený na pohyby: dvojice se stejnou opačnou částkou se vzájemně vyruší, zbytek je **nespárovaný pohyb**. Dvojice s rozdílem do 5 % a do 31 dnů se ukáže jako **rozdíl v páru** (typicky kurzový rozdíl u převodu v cizí měně). Zůstatek z doby před obdobím je samostatný řádek s odkazem na opis účtu. | Doúčtovat chybějící druhou stranu převodu nebo kurzový rozdíl, případně doložit převod přes hranici období. |
| Přijaté faktury v přenesené daňové povinnosti bez samovyměření | Zaúčtovaná přijatá faktura v režimu přenesení daňové povinnosti (jen plátce DPH), u které není účet 343 na straně D: ani v jejím zápisu, ani v navázaném zápisu, ani v ručním zápisu do dvou měsíců, který ji uvádí variabilním symbolem nebo číslem dokladu. | Otevřít fakturu a doplnit samovyměření (u převzatých dat obvykle ruční zápis 343/343). |
| Převzaté odpisy končí | Odpisy převzaté z deníku starého systému (zápisy na 551) končí v roce převodu. Dva měsíce před koncem převzatých dat ukáže karty v konceptu a karty v užívání, které musí odpisování převzít. Když převzatý deník končí uprostřed roku, ukáže karty, u kterých by zbytek roku nikdo neodepsal. | Karty v konceptu zařadit, u karet v užívání zkontrolovat odpisový plán. |
| Odpisy hrozí zaúčtovat dvakrát | V roce, kdy je v deníku převzatý odpis na 551, by modul majetku zaúčtoval odpis karty zařazené ještě v době převzatých dat, nebo už ho zaúčtoval. | Odpis karty v tom roce neúčtovat (nebo stornovat), převzatý deník už ho obsahuje. |
| Zůstatky na 381, 383, 384 a 385 bez evidence časového rozlišení | Agenda časového rozlišení je prázdná, ale na účtech je zůstatek (typicky převzatý počáteční stav). | Převzít zůstatky do agendy tlačítkem v [Časovém rozlišení](125_Casove_rozliseni.md), aby se rozpouštěly samy. |
| Možné duplicitní přijaté faktury | Stejný dodavatel, číslo faktury, částka a druh dokladu s datem vystavení do 15 dnů od sebe. Měsíční faktury s opakovaným číslem smlouvy (leasing) se tak nehlásí. | Ověřit, že jde o dva různé doklady, jinak duplicitu smazat nebo stornovat. |
| Faktury na 518 od dodavatele, který se obvykle účtuje jinam | Informace: faktura zaúčtovaná na výchozí 518, přestože dodavatel měl aspoň 3 faktury a z 80 % jde na jiný účet. | Přeúčtovat fakturu na obvyklý účet, nebo nechat, je-li 518 správně. |
| Opakované ruční zápisy | Informace: ruční zápisy se stejnými účty a podobným popisem aspoň 3 měsíce po sobě. | Udělat z nich [opakovaný interní doklad](52_Ucetni_denik.md#5214159-navrhy-opakovani-z-deniku). |

Kontroly převzatých odpisů běží jen u firem, které mají v deníku převzaté odpisy
a karty majetku. Kontrola přenesené daňové povinnosti se u neplátce nespouští.

## 62.7 Související kapitoly

- [Měsíční přehled](63_Mesicni_report.md) - klientský report po vyřešení měsíce
- [Úplnost dokladů](61_Uplnost_dokladu.md) a [K doúčtování](54_Rucni_fronta_doctovani.md)
- [Účetní deník](52_Ucetni_denik.md#521410-zamek-uctovani-k-datu) - zámek účtování k datu
- [Uzávěrka](72_Uzaverka.md) - roční postup
- [Účetní kontroly a inventarizace](46_Ucetni_kontroly_a_inventarizace.md)
