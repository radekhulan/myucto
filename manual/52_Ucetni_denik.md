# 52. Účetní deník

> Chronologický seznam všech účetních zápisů firmy v podvojném účetnictví. Kapitola je návod, jak v deníku zápis najít, založit ruční zápis, opravit nebo stornovat chybný zápis, hromadně přeúčtovat doklady, doúčtovat doklady z jiného systému, vést ostatní pohledávky a závazky a interní doklady.

## 52.1 Kdy to potřebujete

Kapitolu otevřete, když:

- hledáte zápis ke konkrétní faktuře, platbě nebo dokladu,
- potřebujete zaúčtovat něco, co nevzniklo z faktury, banky ani pokladny (ruční zápis),
- jste zjistili chybný zápis a potřebujete ho opravit nebo stornovat,
- stejný účet je chybně na mnoha dokladech a chcete ho změnit najednou,
- potřebujete na mnoha dokladech nebo zápisech najednou nastavit dimenze (středisko, zakázku, činnost), změnit předkontaci nebo je smazat,
- do MyÚčta přišly doklady z jiného systému a nejsou v deníku,
- máte mnoho nespárovaných bankovních pohybů stejného druhu (výplaty mezd, platby z terminálu),
- potřebujete deník vytisknout nebo předat auditorovi (PDF, XLSX),
- potřebujete soupisku dokladů k vyúčtování dotace nebo projektu (XLSX) nebo balíček s originály dokladů (ZIP),
- potřebujete zamknout účtování po podání DPH,
- evidujete nájemné, kauci, půjčku, pojistné nebo jinou pohledávku či závazek bez faktury.

Deník je dostupný jen firmám v podvojném účetnictví. Firmy na [daňové evidenci](74_Danova_evidence.md) vedou místo něj jednodušší peněžní deník.

### 52.1.1 Kdy co udělat

<!-- cols: 24 46 30 -->
| Kdy | Co udělat | Kde v aplikaci |
|---|---|---|
| denně | Najít zápis ke konkrétnímu dokladu | `Účetnictví → Účetní deník`, [§ 52.3](#523-krok-za-krokem-najdete-zapis-a-jeho-zdroj) |
| když účetní případ nemá doklad | Založit ruční zápis | tlačítko **Ruční zápis**, [§ 52.4](#524-krok-za-krokem-rucni-zapis) |
| při přesunu peněz mezi účty | Převod přes 261 | **Převod banka ↔ pokladna**, [§ 52.5](#525-krok-za-krokem-prevod-mezi-ucty-pres-261) |
| u opakovaných zápisů | Použít šablonu, importovat CSV | **Nový ze šablony**, [§ 52.6](#526-krok-za-krokem-rucni-zapis-ze-sablony-a-import-z-csv) |
| když je zápis špatně | Opravit, stornovat, přeúčtovat | [§ 52.7](#527-krok-za-krokem-oprava-nebo-storno-zapisu) a [§ 52.8](#528-krok-za-krokem-preuctovani-z-dokladu) |
| když se mění mnoho dokladů najednou | Přeúčtovat, nastavit dimenze, změnit předkontaci nebo poznámku, smazat vybrané záznamy, opravit VS bankovních pohybů | **…** → **Hromadné akce** v seznamu, [§ 52.8.2](#5282-krok-za-krokem-hromadne-akce-v-seznamech) |
| když je stejný účet špatně na mnoha dokladech | Hromadně přeúčtovat podle filtru | `Účetnictví → Přeúčtovat doklady`, [§ 52.8.1](#5281-krok-za-krokem-hromadne-preuctovani-dokladu) |
| po importu z jiného systému | Doúčtovat doklady | `Účetnictví → Doúčtovat doklady`, [§ 52.9](#529-krok-za-krokem-douctovani-dokladu-z-jineho-systemu) |
| u mnoha nespárovaných bankovních pohybů | Zaúčtovat na protiúčet nebo spárovat s jedním dokladem | box **Bankovní pohyby podle filtru**, [§ 52.9.1](#5291-krok-za-krokem-bankovni-pohyby-podle-filtru) |
| po podání DPH | Zamknout účtování k datu | [§ 52.11](#5211-krok-za-krokem-zamek-uctovani-k-datu) |
| u nájemného, kauce, půjčky | Vést ostatní pohledávky a závazky | `Účetnictví → Ostatní pohledávky a závazky`, [§ 52.12](#5212-krok-za-krokem-ostatni-pohledavky-a-zavazky) |

## 52.2 Než začnete

1. **Podvojné účetnictví.** Deník je jen pro podvojné účetnictví. Firmy na daňové evidenci modul v menu nevidí.
2. **Právo zápisu.** Ruční zápis, storno, úprava popisu a přílohy vyžadují právo zápisu (role účetní nebo administrátor). Role jen pro čtení vidí vše, ale nic nemění. Znovuotevření období vyžaduje právo **Spravovat období** a přihlášení v aplikaci; změna zámku toto právo nebo interní **Posunout zámek účtování k datu** ([§ 52.14.12.1](#5214121-kdo-smi-co)).
3. **Otevřené účetní období.** Zaúčtovat, stornovat ani přepsat zápis lze jen do otevřeného období. Existenci a stav období ověříte v [Uzávěrce](72_Uzaverka.md).
4. **Předkontace.** Deník nepředkontovává. Které účty se doklad zaúčtuje, určují předkontace ([Účtový rozvrh](66_Ucetni_osnova.md), [Předkontace](73_Ucetni_nastroje.md#735-krok-za-krokem-predkontace)).

> [!TIP]
> Zápisy se většinou zakládají samy z dokladů. Deník je tedy hlavně místo, kde výsledek kontrolujete. Rychlá cesta z dokladu do deníku: na detailu zaúčtované faktury klikněte na **Zobrazit v deníku**. Deník se otevře s filtrem na doklad a zápis bude rozbalený.

Z bankovního výpisu použijte u pohybu **Otevřít v účetním deníku**. Otevře se konkrétní účetní zápis s rozbaleným detailem, zvýrazněním a odskrolováním na jeho řádek. Při více panelech dostane přednost panel vpravo od výpisu, pokud je dostupný.

## 52.3 Krok za krokem: najděte zápis a jeho zdroj

1. Otevřete `Účetnictví → Účetní deník`. Zápisy jsou seřazené od nejnovějších a načítají se po 50 (další při posunu dolů, nebo tlačítkem **Načíst další**).
2. Nad tabulkou zúžte výběr filtry: **Číslo dokladu**, **Hledat** (hledá v čísle dokladu, popisu a údajích zdroje, kód účtu jako `221.400` omezí výsledky na pohyby účtu), **Období**, **Datum od / Datum do**, **Zdroj**, **Původ**, **Účet od / Účet do**, **Částka od / Částka do**, **Stav**, **Storno** a **Nesrovnalosti doklad ↔ deník**. Filtry zrušíte odkazem **Zrušit filtry**.
3. Řadit lze kliknutím na záhlaví sloupce. První kliknutí řadí sestupně, druhé vzestupně a třetí vrátí výchozí pořadí.
4. Kliknutím na řádek zápis rozbalte. Po řádcích se pohybujete i klávesnicí: šipkou dolů a nahoru (nebo **J** a **K**) přejdete na další a předchozí zápis, **Enter** ho rozbalí nebo sbalí, **X** ho při zapnutých hromadných akcích zaškrtne a **Esc** zruší výběr. Uvidíte řádky MD a Dal, součet **Celkem**, popis, přílohy, poznámky, historii a u automatických zápisů panel **Proč se to stalo**.
5. Kliknutím na **Zdroj** otevřete postranní souhrn zdrojového dokladu. Z něj přejdete do plného detailu faktury, bankovního výpisu, pokladny, karty majetku nebo vypořádání.
6. V panelu **Souvisí** vidíte protějšek (faktura a její úhrada) a můžete přejít na **Náhled**, **Zápis #…** nebo **Otevřít doklad**.
7. Kliknutím na kód nebo název účtu v rozbaleném zápisu otevřete opis pohybů účtu.
8. Chcete-li deník předat, klikněte na **Export PDF** nebo **Export XLSX**. Export respektuje aktuální filtry a je omezený na 5 000 zápisů.
9. Potřebujete-li seznam dokladů k vyúčtování (například dotace podle dimenze), nastavte filtr, v nabídce **…** vyberte **Soupiska dokladů**, zkontrolujte rozsah účtů soupisky (bez rozsahu ve filtru se nabídne 5 až 5, tedy nákladové účty) a klikněte na **Stáhnout XLSX** nebo stiskněte Enter. Co soupiska obsahuje, popisuje [§ 52.14.3.4](#521434-export-pdf-xlsx). Chcete-li k soupisce rovnou i originály dokladů, klikněte ve stejném dialogu na **Připravit balíček** a po dokončení na **Stáhnout ZIP**.

**Jak poznáte, že je hotovo:** Vidíte hledaný zápis se stavem **Zaúčtováno** a jeho zdroj. Koncept se označí badge **Koncept**.

Nabídka **Zobrazení** vedle filtrů přepíná mezi pohledy **Tabulka**, **Tabulka s formulářem** a **Formulář**. V děleném pohledu vybíráte zápis ze seznamu, ve formuláři přecházíte mezi zápisy šipkami. Filtry platí ve všech pohledech a aplikace si zvolený pohled zapamatuje.

V rozbaleném zápisu přepnete tlačítkem **Změnit vzhled** mezi klasickým a kompaktním detailem. Tuto volbu si aplikace pamatuje zvlášť od hustoty seznamu a od vzhledu ručního zápisu.

> [!TIP]
> Sloupce, jejich pořadí, barvy a hustotu upravíte v nabídkách **Sloupce**, **Barvy položek** a **Hustota**. Kombinace filtrů uložíte přes **Uložené filtry**. Podrobnosti jsou v [§ 52.14.3](#52143-seznam-zapisu).

## 52.4 Krok za krokem: ruční zápis

1. Na hlavní stránce deníku klikněte na **Ruční zápis**. Otevře se formulář **Ruční účetní zápis**.
2. Vyplňte **Datum zápisu**. Musí spadat do otevřeného účetního období. Chybějící období může aplikace založit automaticky podle pravidel [§ 72.12.2](72_Uzaverka.md#72122-automaticky-doplnena-obdobi); uzavřené období tím neotevře.
3. Volitelně vyplňte **Číslo dokladu** (prázdné pole se doplní z číselné řady, je-li zapnutá volba **Automatická čísla dokladů ručních zápisů (řada ID)** na stránce `Nástroje → Uzávěrka`) a **Popis** (nejvýš 255 znaků).
4. V tabulce řádků vyplňte **Kód účtu** (našeptávač nabízí aktivní účty firemní osnovy), stranu **MD** nebo **Dal** a kladnou **Částku** v Kč. Volitelně zvolte **Středisko**.
5. Další řádek přidáte tlačítkem **+ Přidat řádek**, řádek odeberete křížkem.
6. Podívejte se pod tabulku. Badge **Vyrovnáno** znamená, že Σ MD = Σ Dal. Badge **Rozdíl X** znamená, že zápis není vyrovnaný.
7. Volitelně připojte sekci **Vazba na doklad**, pokud zápis souvisí s konkrétním dokladem ([§ 52.14.7.4](#521474-vazba-na-doklad)).
8. Volitelně v sekci **Poznámky a doklady** přidejte soubory (tlačítkem **Přidat přílohu** nebo přetažením) a napište poznámku. Po zaúčtování se soubory nahrají jako přílohy zápisu ([§ 52.14.7.2](#521472-prilohy-zapisu)) a poznámka se uloží k zápisu ([§ 52.14.7.3](#521473-poznamky-k-zapisu)).
9. Klikněte na **Zaúčtovat**. Zápis se rovnou zaúčtuje a vrátíte se do seznamu.
10. Zapisujete-li víc podobných zápisů za sebou, klikněte místo toho na **Uložit a nový**. Řádky se vyčistí, datum a popis zůstanou.

V hlavičce formuláře najdete **Změnit vzhled**. Můžete přepínat i během práce, rozepsané hodnoty zůstanou ve formuláři. Kompaktní vzhled funguje pro složený zápis po řádcích i jednoduchý zápis po dvojicích.

**Jak poznáte, že je hotovo:** Zápis je v seznamu deníku se stavem **Zaúčtováno**. Tlačítko **Zaúčtovat** je aktivní, až když je zápis vyrovnaný a žádný řádek nemá prázdný účet nebo nekladnou částku.

> [!NOTE]
> Má-li firma k datu zápisu zapnutý jednoduchý zápis, místo tabulky řádků zadáváte dvojice Účet MD, Účet Dal a Částka
> ([§ 52.14.16.2](#5214162-krok-za-krokem-rucni-zapis-po-dvojicich)). Firma se složeným zápisem vidí formulář beze změny.

> [!TIP]
> Opakuje-li se zápis, klikněte v rozbaleném zápisu na **Kopírovat jako nový**. Otevře se formulář s týmiž řádky a dnešním datem. Příklad ručního zápisu je v [§ 52.14.5.5](#521455-priklad-rucni-zapis-se-dvema-radky).

> [!TIP]
> Zápočet, přeúčtování, odpis pohledávky nebo kurzový rozdíl s vlastním číslem, partnerem a přílohami založte jako interní doklad ([§ 52.14.15](#521415-interni-doklady)). Zaúčtuje se týmž ručním zápisem.

## 52.5 Krok za krokem: převod mezi účty přes 261

Použijte pro přesun peněz mezi dvěma účty firemní osnovy (bankovní účty, banka a pokladna), kdy odeslání a přijetí spadá do různých dat.

1. V ručním zápisu klikněte na **Převod banka ↔ pokladna**. Otevře se dialog **Převod mezi účty (261)**.
2. Vyplňte **Z účtu** a **Na účet** (kódy účtů z osnovy, musí být různé).
3. Vyplňte kladnou **Částku**, **Datum odeslání** a **Datum přijetí**. Volitelně **Popis**.
4. Potvrďte.

**Jak poznáte, že je hotovo:** Obě nohy se zaúčtují najednou přes účet 261 Peníze na cestě, sdílejí číslo dokladu z řady PP a dialog se zavře s potvrzením čísel dokladů.

## 52.6 Krok za krokem: ruční zápis ze šablony a import z CSV

1. Pokud ještě šablonu nemáte, zadejte opakující se zápis ve formuláři **Ruční účetní zápis** a klikněte na **Uložit jako šablonu**. Vyplňte **Název šablony**, volitelně **Popis** a **Pojmenování řádků**. Zaškrtněte **Uložit i aktuální částky jako výchozí** jen u zápisů s pevnou částkou.
2. Při dalším zápisu klikněte v hlavičce formuláře na **Nový ze šablony**, vyberte šablonu a klikněte na **Použít šablonu**. Řádky se předvyplní. Vše lze přepsat.
3. Importujete-li rekapitulaci z externí mzdovky, nahrajte v dialogu **Nový ze šablony** v sekci **Import rekapitulace z CSV** soubor se dvěma sloupci (název položky nebo kód účtu, částka) a klikněte na **Nahrát a napárovat**. Řádky se předvyplní do formuláře, nic se neukládá.
4. Zkontrolujte nenapárované položky, o kterých vás upozorní zpráva, a doplňte je ručně.
5. Zápis zaúčtujte jako běžný ruční zápis ([§ 52.4](#524-krok-za-krokem-rucni-zapis)).

**Jak poznáte, že je hotovo:** Zápis je v deníku zaúčtovaný a šablona je dostupná také v `Nástroje → Šablony účtování`, záložka **Šablony zápisů**.

> [!WARNING]
> Tentýž měsíc mezd nezaúčtovávejte dvakrát: jednou importem šablony a podruhé přes [Mzdovou rekapitulaci](64_Mzdy.md). Formát CSV a doporučená šablona **Mzdy** jsou v [§ 52.14.5.8](#521458-sablony-rucnich-zapisu-a-mzdovy-mustek).

## 52.7 Krok za krokem: oprava nebo storno zápisu

Postup závisí na tom, odkud zápis vznikl a v jakém je období.

1. Určete příčinu. Je-li špatně zdrojový doklad (faktura, platba), opravte doklad. U ještě nezastornovaného zápisu v otevřeném období se zápis při novém zaúčtování přepíše na místě a historii drží auditní stopa.
2. Je-li špatně jen kontace, použijte **Přeúčtovat** přímo na dokladu, nebo v rozbaleném zápisu v deníku ([§ 52.8](#528-krok-za-krokem-preuctovani-z-dokladu)).
3. Má-li vzniknout protizápis, rozbalte zápis v deníku a klikněte na **Stornovat**. Vznikne zrcadlový zápis s prohozenými stranami MD a Dal k aktuálnímu datu v otevřeném období.
4. Opravte chybný údaj a doklad zaúčtujte znovu. U vydané nebo přijaté faktury storno odemkne zdrojový doklad.
5. Zápis, který v účetnictví nikdy neměl vzniknout, a jeho storno lze v otevřeném období smazat najednou tlačítkem **Smazat zápis i storno** ([§ 52.14.9.4](#521494-smazani-cele-storno-dvojice)).
6. Chcete-li opravit jen popis ručního zápisu, klikněte u popisu na ikonu tužky.

U aktivního zápisu ostatní pohledávky nebo závazku lze v otevřeném období použít **Smazat**.
Zdrojová položka se vrátí do konceptu, její dokumenty a splátkový kalendář zůstanou připojené.
Případné opakování se pozastaví. Spárované úhrady je nutné před smazáním odpojit.
Akce vyžaduje oprávnění k zápisu do deníku, ostatním položkám a jejich účtování.
Chybnou ostatní položku nebo interní doklad i se zápisem smažete za stejných pravidel přímo
v detailu dokladu akcí **Smazat i se zápisem** ([§ 52.14.14.6](#5214146-storno-a-preuctovani),
[§ 52.14.15.7](#5214157-smazani-zauctovaneho-dokladu-a-uprava-poznamky)).

**Jak poznáte, že je hotovo:** Původní zápis má badge **Stornováno** a odkaz na stornující zápis, nebo je nahrazený opraveným zápisem. Doklad lze opět zaúčtovat.

> [!WARNING]
> Do uzavřeného účetního období nelze stornovat ani přepsat zápis. Opravu řeší znovuotevření knih v [Uzávěrce](72_Uzaverka.md) (do schválení závěrky), ne přímé storno. Zápis lze stornovat jen jednou.
>
> Zápisy uzávěrky a otevření účtů, které založila aplikace (krok Otevření nového roku, počáteční stavy), deník stornovat nenabízí a ruční storno přes API se odmítne. Vrací je průvodce v [Uzávěrce](72_Uzaverka.md) tlačítkem **Vzít krok zpět** (u otevření roku **Vzít zpět otevření roku**). Otevírací zápis převzatý z jiného programu stornovat jde, chybně převzatý počáteční stav tak opravíte stornem a novým zápisem.

## 52.8 Krok za krokem: přeúčtování z dokladu

Přeúčtování změní jen kontaci. DPH se jím nemění, daňový režim se opravuje editací dokladu.

1. Otevřete detail [vydané faktury](14_Faktury.md), [přijaté faktury](23_Prijate_faktury.md) nebo zaúčtovaného [bankovního pohybu](30_Bankovni_ucty.md).
2. V sekci **Zaúčtování** klikněte u živého zápisu na **Přeúčtovat**. Stejné tlačítko má i rozbalený zápis faktury, přijaté faktury nebo bankovního pohybu v účetním deníku.
3. V dialogu upravte, smažte nebo doplňte řádky. Zápis musí zůstat vyrovnaný.
4. Přečtěte si, co se po potvrzení stane (závisí na stavu období, viz tabulka v [§ 52.14.9.2](#521492-preuctovani-z-dokladu-sekce-zauctovani)). Vyžádá-li si dialog potvrzení posunu data, zkontrolujte ho.
5. Potvrďte. Chcete-li změnit jen poznámku, klikněte na **Uložit poznámku**.

**Jak poznáte, že je hotovo:** Zápis má novou kontaci. V otevřeném období se přepsal na místě, v uzavřeném nebo zamčeném vznikl storno a nový zápis. Oba zůstanou v deníku kvůli auditu.

U faktury se změněný účet výnosu nebo nákladu zapíše i na položky dokladu, které na původní účet vedly, takže ho další úprava faktury nevrátí. Změněný závazek nebo pohledávku neuhrazeného dokladu (například 321 na 321.200) zapíše do protiúčtu položek. Platí to pro výměnu jednoho účtu za jiný se stejnou částkou. Uhrazený doklad si při dalším zaúčtování ponechá závazek nebo pohledávku svého zápisu, na kterém leží úhrada. DPH a zaokrouhlení se na položky nepřenášejí. Stejný účet na mnoha dokladech najednou změníte hromadně, viz [§ 52.14.17](#521417-hromadne-preuctovani-dokladu).

Doklad převzatý z jiného programu má skupinu jednoho nebo více vlastních účetních zápisů, například zvlášť základ a DPH. Tato skupina je oddělená od informativních vazeb **Souvisí**. Opakované automatické zaúčtování převzatou skupinu nepřepisuje. Při **Přeúčtování** dialog vypíše všechny její členy a předvyplní řádky, které jsou právě v deníku. Po potvrzení vzniknou protizápisy ke všem původním členům a jeden nový předpis. Úhrady a pouze související zápisy zůstanou zachované. Změní-li se některý člen během otevřeného dialogu, obnovte náhled. Storno nebo smazání zdrojového dokladu rovněž zruší celou skupinu zaúčtování.

Po ručním stornu jednoho člena zůstává doklad zaúčtovaný, dokud má skupina alespoň jeden aktivní zaúčtovaný zápis. Kontroly integrity a doúčtování proto neoznačují takový doklad za nezaúčtovaný. Automatická reklasifikace nebo dorovnání zúčtování zálohy rozdělenou skupinu nepřepíše po jednom členu; opravu proveďte přes **Přeúčtovat** na detailu celého dokladu.

### 52.8.1 Krok za krokem: hromadné přeúčtování dokladů

Použijte, když je stejný účet chybně na desítkách až stovkách dokladů. Například přijaté faktury jednoho dodavatele se celý rok účtovaly na 518100 a patří na 518300, nebo platby zaúčtované z banky na 315001 patří na 315002. Stránka dělá totéž co **Přeúčtovat** na jednom dokladu, jen pro všechny doklady podle filtru najednou. DPH se nemění.

1. Otevřete `Účetnictví → Přeúčtovat doklady`. Z účetního deníku vyfiltrovaného na jeden účet se sem dostanete tlačítkem **Přeúčtovat podle filtru…**, které předvyplní účet a období.
2. V části **Co přeúčtovat** vyplňte **Účet z** a **Účet na** (musí se lišit), **Strana** (**Obě strany**, **Má dáti** nebo **Dal**) a **Období**.
3. V poli **Zdroj** nechte zaškrtnuté agendy, kterých se oprava týká: **Vydané faktury**, **Přijaté faktury**, **Bankovní pohyby**, **Ruční a interní zápisy**, **Pokladna**. Výběr můžete zúžit polem **Text** (hledá v čísle dokladu a popisu), rozsahem **Částka řádku**, polem **Odběratel nebo dodavatel** (jen faktury a přijaté faktury), **Předkontace na dokladu** (doklad má položku s touto předkontací), rozsahem **Číslo dokladu** od-do a hodnotou dimenze (zápis má řádek s touto hodnotou nebo s hodnotou pod ní).
4. Zvolte **Způsob**:
   - **Opravit zápis (jen kde to jde)** přepíše zápis na místě se stejným číslem. Doklady, u kterých to období nedovolí, se vynechají s důvodem.
   - **Opravit, jinak storno a nový zápis** takové doklady stornuje a zaúčtuje znovu.
5. Pod formulářem se průběžně ukazuje **Odpovídá N zápisům** s rozpisem podle zdroje. Nad limit 500 dokladů stránka hlásí **Nad limit 500, zužte výběr.** a běh nanečisto nejde spustit. Zápisy na účtu z jiných agend (mzdy, majetek, uzávěrka, zápočty) se jen spočítají, přeúčtování je nemění.
6. Klikněte na **Zkusit nanečisto**. Úloha běží na pozadí a nic nezapíše. **Výsledek nanečisto** má záložky **Změní se**, **Vynechané** a **Beze změny**. U každého dokladu vidíte ve sloupci **Změna** původní a nový účet, ve sloupci **Způsob** opravu, nebo storno a nový zápis i s datem, a u vynechaných **Důvod**.
7. Doklady, které přeúčtovat nechcete, odškrtněte v záložce **Změní se**. Políčko v záhlaví tabulky zahrne nebo vyřadí celou stránku. Souhrn ukazuje **vyřazeno ručně: N**.
8. Klikněte na **Přeúčtovat** a potvrďte dialog **Přeúčtovat zápisy**, který vypíše počet, oba účty a způsob. Přeúčtuje se přesně výsledek běhu nanečisto bez odškrtnutých dokladů. Úloha běží na pozadí a stránku můžete zavřít. Tlačítkem **Zastavit** běh ukončíte, doklady přeúčtované do té chvíle zůstanou.
9. Projděte **Výsledek přeúčtování** v záložkách **Provedené**, **Chyby**, **Vynechané**, **Vyřazené** (ručně odškrtnuté) a **Beze změny**. Výsledek kteréhokoli běhu stáhnete tlačítkem **Export CSV**. Soubor má sloupce doklad, datum, popis, částka, stav, původní a nový účet, způsob a důvod.
10. Přeúčtovali jste omylem? V **Posledních bězích** klikněte u přeúčtování na **Vrátit**. Ostrý běh jde vrátit jednou. Doklady, které od přeúčtování někdo změnil, se nevrátí a vypíšou se s důvodem.

**Co se s dokladem stane:**

<!-- cols: 34 33 33 -->
| Doklad a stav | Opravit zápis (jen kde to jde) | Opravit, jinak storno a nový zápis |
|---|---|---|
| Vydaná nebo přijatá faktura, bankovní pohyb v otevřeném období a nezamčeném datu | Oprava na místě. Zápis má stejné číslo, původní podoba zůstane v historii zápisu. | Stejně, oprava na místě. |
| Totéž v zamčeném datu, přesun mezi účty bez daňového dopadu | Oprava na místě. | Stejně, oprava na místě. |
| Uzavřené období, zamčené datum se změnou s daňovým dopadem, nebo už stornovaný zápis | Vynechá se s důvodem. | Storno a nový zápis. K původnímu datu, kde to jde, jinak k dnešnímu dni, datum je vidět ve sloupci **Způsob**. |
| Jako výše, ale do dnešního data účtovat nejde (zamčené datum nebo uzavřené období) | Vynechá se. | Vynechá se s důvodem **Zamčené datum** nebo **Uzavřené účetní období**. |
| Doklad převzatý z jiného programu s více zápisy | Vynechá se s důvodem **Doklad má více zápisů, jde jen stornem**. | Storno všech zápisů skupiny a jeden nový zápis. |
| Ruční zápis, interní doklad, pokladní doklad | Oprava na místě, jen v otevřeném období. | Stejně, oprava na místě. Storno se u nich nepoužije. |

Spolu se zápisem se změní i zdrojový doklad, aby změnu nevrátila jeho další úprava:

- U vydané a přijaté faktury se nový účet zapíše na položky dokladu, které vedly na původní účet.
- Přeúčtujete-li závazek přijaté faktury nebo účtenky (například 321 na 321.200) nebo pohledávku vydané faktury (311 na 311.200), zapíše se nový účet do protiúčtu položek dokladu. Ostatní řádky zápisu zůstanou beze změny a úhrada pak odúčtuje nový účet. Přeúčtovat jde jen neuhrazený doklad: uhrazený i částečně uhrazený doklad zůstává na účtu, na kterém leží jeho úhrada, a vynechá se s důvodem. Nový účet musí být závazek, resp. pohledávka, na kterou jde účtovat, stejně jako účet na kartě partnera.
- U interního dokladu se nový účet zapíše do jeho řádků na téže straně.
- U pokladního dokladu se změní jeho protiúčet.
- U bankovního pohybu zůstává bankovní účet pohybu (221) beze změny.

**Proč se doklad vynechá** (sloupec **Důvod**):

<!-- cols: 38 62 -->
| Důvod | Co to znamená |
|---|---|
| **Uzavřené účetní období** | Zápis leží v uzavřeném období. Zvolte **Opravit, jinak storno a nový zápis**, nebo období znovu otevřete v [Uzávěrce](72_Uzaverka.md). U ručních, interních a pokladních zápisů storno nepomůže. |
| **Zamčené datum** | Datum je za zámkem účtování a změna by měla daňový dopad ([§ 52.11](#5211-krok-za-krokem-zamek-uctovani-k-datu)). |
| **Zápis už je stornovaný** | Zápis někdo stornoval, nebo interní doklad už není zaúčtovaný. |
| **Doklad má více zápisů, jde jen stornem** | Doklad převzatý z jiného programu má skupinu zápisů (například zvlášť základ a DPH). Zvolte storno a nový zápis. Ruční zápis, který do takové skupiny patří, se hromadně nepřeúčtuje. |
| **Opravit na místě nejde, zvolte storno** | Zápis nejde přepsat na místě a vybrali jste jen opravu. |
| **Účet není na položkách ani v protiúčtu dokladu, změna by vydržela jen do další úpravy dokladu** | U faktury jde měnit účet z položek (výnos, náklad, majetek) a závazek nebo pohledávku dokladu, ne DPH ani zaokrouhlení. U pokladního dokladu jen jeho protiúčet, a to jen u dokladu, který neuhrazuje fakturu. |
| **Doklad je uhrazený, úhrada leží na původním účtu** | Závazek nebo pohledávku uhrazeného (i částečně) dokladu nejde přeúčtovat, saldo by se rozdělilo na dva účty. Zrušte nejdřív úhradu, nebo přeúčtujte i úhradu ručně. |
| Zpráva o neplatném účtu nebo o záloze | Nový účet není závazek, resp. pohledávka, na kterou jde účtovat (například syntetika s analytikami), nebo doklad nemá saldokonto (daňový doklad k platbě, penále) či zúčtovává zálohu. |
| **Bankovní účet pohybu se měnit nedá** | Účet z nebo na je 221, nebo jde o avízo či ignorovaný pohyb. |
| **Pokladní účet 211 se nemění** | Pokladní účet se hromadně nepřeúčtovává. |
| **Zápis se po běhu nanečisto změnil** | Mezi během nanečisto a ostrým během doklad někdo upravil. Spusťte nový běh nanečisto. |
| **Zápis už není zaúčtovaný** | Zápis mezitím někdo smazal nebo vrátil do konceptu. |

**Jak poznáte, že je hotovo:** Ostré přeúčtování má v **Posledních bězích** stav **Hotovo** a záložka **Chyby** je prázdná. Skončil-li některý doklad chybou, má běh stav **Hotovo s upozorněními**. V deníku mají zápisy nový účet a každý přeúčtovaný doklad má v historii záznam s číslem běhu.

Spustit přeúčtování smí jen správce firmy (a superadmin). Žádná jiná role ho nedostane, ani v editoru rolí. Ostatní uživatelé stránku vidí s neaktivním formulářem a bez tlačítek **Zkusit nanečisto** a **Přeúčtovat**. Pravidla jsou v [§ 52.14.17](#521417-hromadne-preuctovani-dokladu).

Doklady nebo zápisy, které máte vybrané v seznamu, přeúčtujete stejně z nabídky **Hromadné akce** přímo v seznamu ([§ 52.8.2](#5282-krok-za-krokem-hromadne-akce-v-seznamech)).

### 52.8.2 Krok za krokem: hromadné akce v seznamech

Použijte, když chcete změnit mnoho záznamů, které máte před sebou v seznamu: například všem fakturám jednoho dodavatele nastavit středisko, stovkám zápisů v deníku doplnit zakázku, změnit předkontaci přijatých faktur, doplnit poznámku na faktury, opravit variabilní symbol nespárovaných bankovních pohybů, nebo smazat doklady po zkušebním importu. Akce je v seznamech **Účetní deník**, **Vydané faktury**, **Přijaté faktury** a v bance na záložkách **Všechny pohyby** a **K zaúčtování**.

1. V seznamu nastavte filtr tak, aby ukazoval jen záznamy, které chcete změnit. Případně je zaškrtněte. V účetním deníku zaškrtávací políčka zapnete v nabídce **…** volbou **Zapnout hromadné akce**. Pak má každý řádek zaškrtávací políčko a v záhlaví tabulky se zaškrtnou všechny načtené řádky. Volba **Vypnout hromadné akce** políčka skryje a výběr zruší.
2. Otevřete nabídku **…** v záhlaví seznamu a zvolte **Hromadné akce**. Máte-li zaškrtnuté řádky, stejné tlačítko **Hromadné akce s vybranými (N)** je i v liště výběru dole.
3. V části **Na co akci použít** zvolte **Vybrané (N)**, nebo **Všech N podle filtru**. Volba podle filtru vezme přesně to, co seznam s aktuálním filtrem ukazuje. Nad 500 záznamů akce nejde spustit, zužte filtr.
4. Zvolte **Operaci**. Nedostupná operace ukáže důvod (například chybí právo nebo firma nemá zapnuté dimenze).
   - **Přeúčtovat účet**: **Z účtu**, **Na účet**, **Strana** a **Způsob změny** jako na stránce Přeúčtovat doklady ([§ 52.8.1](#5281-krok-za-krokem-hromadne-preuctovani-dokladu)), jen nad vybranými záznamy.
   - **Nastavit dimenze**: u každého typu dimenze (Středisko, Zakázka, Činnost a další typy firmy) zvolte **Beze změny**, **Přepsat**, **Jen kde je prázdné** nebo **Vymazat** a u prvních dvou hodnotu. Najednou jde změnit víc typů. U faktur zvolte, **Kam dimenze zapsat**: **Hlavička dokladu** (platí pro všechny řádky zápisu), nebo **Jen položky** (v deníku jen nákladové a výnosové řádky). V deníku můžete změnu omezit polem **Jen řádky na účtech začínajících**, například `5, 6`.
   - **Změnit předkontaci**: zvolte **Novou předkontaci** a **Způsob změny**. Jen u vydaných a přijatých faktur. Předkontace určí účty položek: vlastní účet nákladu nebo výnosu a protiúčet položky se nahradí účty předkontace, pokud je předkontace uvádí (například položka s vlastním účtem 582.000 nebo 511.200 dostane účet nákladu předkontace 518.000). Uhrazený doklad zůstává na závazku nebo pohledávce svého zápisu, kde leží úhrada.
   - **Smazat**: v deníku zvolte, co se stane se zápisem, který smazat nejde: **Přeskočit**, nebo **Stornovat**.
   - **Změnit poznámku**: zvolte **Poznámka nad položkami** nebo **Poznámka pod položkami**, způsob **Přepsat**, **Připojit na konec** nebo **Vymazat** a text. Doklady, které už nejsou koncept, změní jen zaškrtnutá volba **Upravit i vystavené doklady**. Jen u vydaných a přijatých faktur.
   - **Opravit variabilní symbol**: zadejte **Stálou hodnotu**, nebo zvolte **Podle vzoru** a zadejte **Vzor** se značkami, které se doplní z pohybu ([§ 52.14.18](#521418-hromadne-akce-v-seznamech)). Jen u bankovních pohybů.
5. Klikněte na **Spustit nanečisto**. Úloha běží na pozadí a nic nezmění. Výsledek má záložky **Změní se**, **Vynechané** a **Beze změny**. Sloupec **Před a po** ukazuje původní a nový stav (účty, hodnoty dimenzí na hlavičce, položkách a řádcích zápisu, předkontaci), u vynechaných je **Důvod**.
6. Záznamy, které měnit nechcete, odškrtněte v záložce **Změní se**.
7. Klikněte na **Provést** a potvrďte. U operace **Smazat** napište do pole počet záznamů, které se smažou; tlačítko **Smazat N záznamů** se odemkne, až počet sedí. Provede se přesně výsledek běhu nanečisto bez odškrtnutých záznamů a jen u záznamů, které se od té doby nezměnily.
8. Projděte výsledek v záložkách **Provedené**, **Chyby**, **Vynechané**, **Vyřazené** a **Beze změny**. Tlačítkem **Stáhnout CSV** si výsledek kteréhokoli běhu uložíte.
9. Omyl? V části **Poslední běhy** klikněte u provedení na **Vrátit**. Vrátit jde přeúčtování, dimenze, předkontaci, poznámku i variabilní symbol, smazání ne. Záznamy, které od provedení někdo změnil, se nevrátí a vypíšou se s důvodem.

**Jak poznáte, že je hotovo:** Provedení má v **Posledních bězích** stav **Hotovo** a záložka **Chyby** je prázdná. Každý změněný záznam má v auditní stopě záznam s číslem úlohy a stavem před a po. Pravidla jednotlivých operací jsou v [§ 52.14.18](#521418-hromadne-akce-v-seznamech).

Nespárované bankovní pohyby se hromadně zaúčtují v boxu **Bankovní pohyby podle filtru** ([§ 52.9.1](#5291-krok-za-krokem-bankovni-pohyby-podle-filtru)), odkaz na něj je v seznamu nezaúčtovaných pohybů banky. **Hromadné akce** v seznamu bankovních pohybů nabízejí opravu variabilního symbolu ([Banka](29_Banka.md)).

### 52.8.3 Krok za krokem: členění DPH a položky dokladů

Použijte, když import (iDoklad, ISDOC, e-shop) přinesl stovky faktur se špatným zařazením do přiznání k DPH a kontrolního hlášení, typicky položku **Místní poplatek z pobytu**, která předmětem DPH není, nebo e-shopové doklady s chybným kódem. Změní se jen položky, které vyberete; ostatní položky týchž faktur (ubytování, parkování) zůstanou, jak jsou.

1. Otevřete **Vydané faktury**, nebo **Přijaté faktury**, v nabídce **…** zvolte **Hromadné akce** a nahoře přepněte z **Doklady** na **Položky dokladů**.
2. Vyplňte filtr položek: **Text** (část popisu, například `místní poplatek`; velikost písmen ani diakritika nehrají roli), **Odběratel** nebo **Dodavatel**, **Období** podle DUZP nebo data vystavení, současné **Členění DPH**, **Sazbu DPH**, **Účet**, **Kód zboží** a **Číslo dokladu**. Seznam ukáže číslo dokladu, partnera, datum, text, částku a současné členění.
3. Zaškrtněte položky, které chcete změnit, nebo zvolte **Všech N podle filtru**. Najednou jde zpracovat nejvýš 500 položek, víc filtr zúžte (například po měsících).
4. Zvolte operaci:
   - **Změnit členění DPH**: vyberte kód členění. Tlačítko **Mimo předmět DPH** nastaví kód `mimo` a sazbu 0 %, položka pak nejde do přiznání ani do kontrolního hlášení. Sazbu DPH můžete u položek změnit i samostatně.
   - **Přeúčtovat účet**: položky dostanou zvolený účet výnosu, resp. nákladu.
   - **Nastavit dimenze**: dimenze dostanou jen vybrané položky.
5. Klikněte na **Spustit nanečisto**. Výsledek je po dokladech: u každého vidíte měněné položky před a po (kód, sazba, částka s DPH) a součet dokladu. Doklad v podaném období DPH, uzavřeném období nebo zamčeném datu je v záložce **Vynechané** s důvodem.
6. Klikněte na **Provést** a potvrďte. Provedení i vrácení probíhá stejně jako u ostatních hromadných akcí ([§ 52.8.2](#5282-krok-za-krokem-hromadne-akce-v-seznamech)).

Členění DPH všech položek vybraných dokladů změníte i v režimu **Doklady** operací **Změnit členění DPH**, sazbu tam měnit nejde.

**Jak poznáte, že je hotovo:** Provedení má v **Posledních bězích** stav **Hotovo**. Položky mají nové členění v detailu faktury, přiznání k DPH a kontrolní hlášení za otevřené období je vykazují podle nového kódu a zaúčtované doklady mají přepočtený zápis. Pravidla jsou v [§ 52.14.19](#521419-cleneni-dph-a-polozky-dokladu).

## 52.9 Krok za krokem: doúčtování dokladů z jiného systému

Automatika účtování se spouští při vzniku dokladu. Doklad, který už v systému leží (například naimportovaný z jiného systému), jí neprojde nikdy. Takové doklady zaúčtujete takto:

1. Otevřete `Účetnictví → Doúčtovat doklady`. Obrazovka ukáže, kolik dokladů čeká (vydané a přijaté faktury, pokladní doklady, bankovní pohyby, zápočty).
2. Klikněte na **Zkusit nanečisto**. Aplikace řekne, co by se stalo, a nic nezapíše.
3. Klikněte na **Doúčtovat**. Úloha běží na pozadí a stránku můžete zavřít.
4. Chcete-li běh zastavit, klikněte na **Zastavit**. Doběhne rozepsaný doklad. Doklady zaúčtované do té chvíle zůstanou v deníku.
5. Projděte protokol. Přeskočené a chybné doklady mají u sebe důvod.

**Jak poznáte, že je hotovo:** Počty čekajících dokladů klesly a na konci běhu se nehlásí nevyrovnaný stav deníku.

Podrobnosti jsou v [§ 52.14.13](#521413-douctovani-nezauctovanych-dokladu).

Doúčtování účtuje jen vydané a přijaté faktury. Nespárované bankovní pohyby zpracujete v boxu **Bankovní pohyby podle filtru** na téže stránce ([§ 52.9.1](#5291-krok-za-krokem-bankovni-pohyby-podle-filtru)).

### 52.9.1 Krok za krokem: bankovní pohyby podle filtru

Box **Bankovní pohyby podle filtru** pod doúčtováním pracuje s pohyby z výpisů, které jsou nespárované a nezaúčtované. Odkaz **Zpracovat hromadně podle filtru** u počtu čekajících bankovních pohybů na box odskroluje.

1. V poli **Akce** zvolte:
   - **Zaúčtovat na protiúčet** pro pohyby, které nemají s čím se spárovat, typicky výplaty mezd zaúčtovaných interním dokladem 521/331,
   - **Spárovat s dokladem** pro pohyby patřící k jednomu dokladu, typicky platby z karetního terminálu k měsíční tržbě.
2. Vyplňte **Období** a výběr zužte polem **Účet výpisu**, **Směr** (**Výdej**, **Příjem**, **Obojí**), **Text**, **Účet protistrany**, **VS** a **Částka (absolutní hodnota)**.
3. U zaúčtování zadejte **Protiúčet** a volitelně **Popis zápisu**, jinak se do zápisu převezme text pohybu. Výdej se zaúčtuje MD protiúčet / Dal banka, příjem obráceně.
4. U párování zvolte **Druh dokladu** (**Vydaná faktura** nebo **Přijatá faktura**) a vyhledejte **Doklad**. Směr se pak řídí dokladem a u dokladu vidíte, kolik zbývá uhradit.
5. Zkontrolujte souhrn **Odpovídá N pohybům** s celkovou částkou, příjmy a výdaji. Najednou jde zaúčtovat nejvýš 500 pohybů a spárovat nejvýš 100.
6. Klikněte na **Zkusit nanečisto**. U každého pohybu uvidíte zaúčtování nebo doklad a u vynechaných důvod. Pohyby, které zpracovat nechcete, odškrtněte v záložce **Změní se**.
7. Klikněte na **Zaúčtovat** nebo **Spárovat** a potvrďte počet. Zpracují se přesně pohyby z běhu nanečisto, které mezitím nikdo jiný nespároval ani nezaúčtoval. Výsledek stáhnete tlačítkem **Export CSV**.
8. Ostrý běh jde jednou vrátit tlačítkem **Vrátit** v **Posledních bězích**. Zaúčtování se stornuje, párování se zruší.

**Jak poznáte, že je hotovo:** Běh má v **Posledních bězích** stav **Hotovo** a pohyby jsou v záložce **Provedené**. Počet čekajících bankovních pohybů v přehledu doúčtování klesl. Spárovaný doklad je uhrazený, nebo zůstal částečně uhrazený o poplatky terminálu, které vyřešíte zápočtem.

Co obě akce dělají a kdo je smí spustit, je v [§ 52.14.13.2](#5214132-bankovni-pohyby-podle-filtru).

## 52.10 Krok za krokem: přílohy, poznámky a vazba na doklad

1. Rozbalte zápis. V sekci **Přílohy** klikněte na **Přidat přílohu**, nebo soubory přetáhněte do vyznačené zóny. Jeden soubor smí mít nejvýš 20 MiB, všechny přílohy zápisu dohromady 100 MiB.
2. Popisek přílohy upravíte ikonou tužky, soubor stáhnete ikonou stažení, smažete košem.
3. V sekci s poznámkami napište pracovní vysvětlení. Důležitou poznámku připněte.
4. Souvisí-li zápis s konkrétním dokladem, klikněte v sekci **Vazba na doklad** na **Navázat doklad**, vyhledejte doklad a volitelně připište poznámku. Vazbu zrušíte tlačítkem **Zrušit vazbu**.

**Jak poznáte, že je hotovo:** Příloha, poznámka nebo vazba je v rozbaleném zápisu vidět. Navázaný doklad se objeví v panelu **Souvisí** i naopak.

### 52.10.1 Krok za krokem: účetní doklad k dokladu (PDF)

Účetní doklad je strana, kterou vytvoří MyÚčto a přikládá se ke skenu dokladu, například při vyúčtování dotace nebo pro archiv. Obsahuje typ dokladu, naše číslo, číslo dokladu protistrany a variabilní symbol, protistranu, data, částky, předkontaci, časové rozlišení a souhrn úhrad. Předkontace se tiskne po zápisech v deníku: strana MD/D, účet, text řádku a částka. Dimenze řádku jsou pod položkou na samostatném řádku jako dvojice typ a hodnota. Typ s rozpadem (např. středisko rozdělené mezi víc hodnot) uvádí každou hodnotu s procentem a jejím dílem částky řádku; díly se zaokrouhlují stejně jako v sestavách po dimenzích, takže jejich součet dává částku řádku.

1. Otevřete doklad:
   - přijatou fakturu (`Nákup → Přijaté faktury`),
   - interní doklad,
   - ostatní pohledávku nebo závazek.
2. V liště akcí otevřete nabídku **…** a zvolte **Účetní doklad (PDF)**.
3. U pokladního dokladu klikněte v seznamu `Peníze → Pokladna` na ikonu **Účetní doklad (PDF)** vedle ikony **Tisk PDF**.
4. Bez otevírání detailu: v **Účetním deníku** otevřete u zápisu přijaté faktury, pokladního dokladu nebo ostatní pohledávky či závazku náhled dokladu a klikněte na **Účetní doklad (PDF)** vedle **Otevřít detail**.

**Jak poznáte, že je hotovo:** V nové záložce se otevře PDF s předkontací dokladu.

Pravidla:

- Funkce patří k modulu Účetnictví (licence) a je jen v podvojném účetnictví. Vyžaduje právo číst účetnictví a zároveň právo číst daný doklad (přijaté faktury, pokladnu nebo ostatní pohledávky a závazky).
- Nezaúčtovaný doklad má místo předkontace poznámku „Doklad není zaúčtován v deníku“. Koncept zápisu se jako předkontace netiskne. Převzatý doklad zaúčtovaný víc zápisy vytiskne všechny své zápisy. Stornovaný doklad bez platného zápisu má poznámku „Doklad je stornovaný a v deníku nemá platný zápis“.
- Doklad zastoupený v počátečních stavech (převzatý z předchozího programu nebo ručně označený) vlastní zápis nemá. Místo předkontace má poznámku s číslem a datem otevíracího zápisu, ve kterém je jeho částka.
- Tiskne se jen platné zaúčtování. Stornovaný zápis ani jeho storno na účetním dokladu nejsou; obojí dál ukazuje sekce **Zaúčtování** na detailu dokladu. Doklad přeúčtovaný stornem ukáže jen nový zápis, zápis obnovený stornem storna se tiskne znovu. Stornovaný doklad má stav „Stornováno“ a poznámku, že v deníku nemá platný zápis.
- Opravená dvojice (storno nebo přeúčtování jedné dvojice opravným zápisem) se nevytiskne. Z opravného zápisu se tiskne jen nová dvojice s označením **Přeúčtování dvojice zápisu** a číslem původního zápisu.
- Zálohová přijatá faktura bez vlastního zápisu ukáže jen zápis úhrady zálohy. Náklad zaúčtovaný konečnou fakturou se netiskne, je na účetním dokladu konečné faktury; strana uvede jen číslo jejího zápisu. Převzatá záloha s vlastními platnými zápisy ukáže tyto zápisy a k nim zápis úhrady, číslo zápisu konečné faktury neuvádí. Hradí-li jedna bankovní platba víc dokladů, je zápis úhrady uvedený celý a poznámka nad ním vyjmenuje ostatní doklady; řádky a součty patří celé platbě.
- Ostatní pohledávka nebo závazek převzatý ze zůstatku vlastní zápis nemá. Vytiskne se jen řádek předpisu ze zápisu původu s částkou položky, bez součtu MD/D. Když předpis už nesouhlasí s řádkem zápisu (řádek byl přeúčtovaný), strana na to upozorní poznámkou.
- Úhrady přijaté faktury jsou po řádcích: banka s číslem výpisu, pokladna s číslem dokladu, zápočtová dohoda, zápočet proti účtu, zápočet dobropisu a úhrada mimo evidenci. Částky jsou v měně faktury a součet je stejný jako **Uhrazeno** v detailu faktury. Příjmový pokladní doklad k dobropisu je záporně. Dobropis započtený proti faktuře má řádek **Započteno na fakturu**. U faktury v cizí měně strana ukáže i kurz a celkovou částku v Kč; předkontace je vždy v Kč. Daňový doklad k platbě má řádek **Uhrazeno zálohou**, faktura ručně označená jako uhrazená bez evidované úhrady řádek **Označeno jako uhrazené bez úhrady**. Řádek **Nevysvětlený rozdíl proti stavu úhrad** znamená, že rozpis nepokrývá celou částku **Uhrazeno**; nahlaste ho jako chybu.
- U ostatní pohledávky a závazku jsou úhrady nestornované platby: banka s číslem výpisu, pokladna s číslem dokladu a zápočet s číslem zápisu zápočtu. Částka je jistina, úrok a poplatky jsou připsané u dokladu platby. Položka v cizí měně bez kurzu nebo částky v Kč tyto údaje nemá.
- Interní a pokladní doklad souhrn úhrad nemají.
- Přijatá faktura s obdobím časového rozlišení na řádku a ostatní položka s obdobím mají pod předkontací blok **Časové rozlišení**. U každého řádku je období, základ v Kč a rozpad po účetních obdobích poměrem dnů, stejně jako v kroku uzávěrky **Časové rozlišení**. První částka patří do období dokladu, další do následujících období. U řádků, které odkládá uzávěrka, je u každého období stav: zbytek odložený na 381 (u výnosů 384) se zápisem uzávěrky, nebo „odloží uzávěrka“, a rozpuštění se zápisem otevření období, nebo „rozpustí otevření období“. Které řádky uzávěrka odložila, z jakého základu a za jaké období, bere blok ze záznamu kroku uzávěrky; „odloží uzávěrka“ se uvádí jen u dokladu, který uzávěrka zpracuje (ne koncept ani storno), v období, které není uzavřené a jehož krok odkladu ještě neproběhl. Ostatní položka má řádek za každý zdrojový zápis v deníku (původní zápis, oprava nebo storno v jiném období) s jeho obratem na výsledkových účtech. Položka bez takového zápisu ukáže rozpad jen jako výpočet a položka v cizí měně bez částky v Kč rozpad nemá. Řádek spravovaný agendou **Časové rozlišení** ukáže číslo položky agendy a její plán; odklad zaúčtovaný uzávěrkou zůstane uvedený, pokud ho dokládá záznam kroku uzávěrky. Rozpuštění otevřením období ani slib uzávěrky se u řádku, ke kterému kdy existovala položka agendy (i zrušená), neuvádí, protože uzávěrka takový řádek z rozpouštění vyřazuje; dřívější průběh ukáže položka agendy. Doklad nebo zdrojový zápis zaúčtovaný rovnou na účet časového rozlišení má poznámku, že ho uzávěrka neodkládá. Stornovaný doklad ukáže jen zápisy, které v deníku jsou.
- Patička každé strany nese číslo dokladu, číslo strany a datum a čas tisku.

## 52.11 Krok za krokem: zámek účtování k datu

Po podání přiznání k DPH zamkněte minulost, aby se omylem nezaúčtoval doklad zpátky do podaného období.

1. S právem **Spravovat období** nebo interním **Posunout zámek účtování k datu** otevřete `Účetnictví → Měsíční kontrola`.
2. Klikněte na **Uzamknout k datu**, zadejte datum a zdůvodnění a klikněte na **Uložit zámek**. Postup je v [§ 62.4](62_Mesicni_kontrola.md#624-krok-za-krokem-zamek-uctovani-k-datu).
3. Po skutečném podání můžete zámek posunout také v Archivu podání tlačítkem **Označit jako podané**.

**Jak poznáte, že je hotovo:** Pokus o zaúčtování, přeúčtování nebo storno dokladu s datem v zamčeném rozsahu skončí hláškou, že datum je zamčené.

> [!TIP]
> Vygenerování ani stažení přiznání k DPH zámek samo neposouvá. Pravidla zámku jsou v [§ 52.14.10](#521410-zamek-uctovani-k-datu).

## 52.12 Krok za krokem: ostatní pohledávky a závazky

Agenda slouží pro nároky a dluhy, které nepatří do faktur, mezd ani daní: nájemné, vratnou kauci, půjčku a její splátky, pojistné, poplatek nebo náhradu škody.

1. V podvojném účetnictví otevřete `Účetnictví → Ostatní pohledávky a závazky`. V daňové evidenci `Daňová evidence → Ostatní pohledávky a závazky`.
2. Klikněte na **Nová ostatní položka**. Vyplňte směr, druh, položku, protistranu, datum vzniku, splatnost a částku v Kč. Pokud kontakt v adresáři chybí, klikněte vedle výběru protistrany na **Nový kontakt**. U závazku se předvolí dodavatel, u pohledávky odběratel. Po uložení se kontakt vybere v rozepsané položce. Tlačítko uvidíte s oprávněním zakládat kontakty.
3. V podvojném účetnictví zvolte v části **Účtování** účet pohledávky nebo závazku a protiúčet. Chybí-li volba, použije se 315 nebo 325. Pohledávka jde na účet aktiv a závazek na účet pasiv. Zúčtovací účty 336, 342, 345, 346, 348 a 373 lze použít pro pohledávku i závazek, pokud v účtové osnově nemají určenou stranu zůstatku (tak je má osnova pro neziskové organizace): ve výkazech se podle zůstatku ukazují v aktivech nebo v pasivech. Hodí se například 346 a 348 pro nárok na dotaci nebo její vratku. Saldokonto takového účtu ukazuje zůstatky ze strany pasiv, pohledávka v něm proto má záporné znaménko. Na 341 a 343 vede předpisy daně z příjmů a DPH daňový modul.
4. Klikněte na **Zaúčtovat** (v daňové evidenci **Potvrdit**) a akci potvrďte; v podvojném účetnictví dialog ukáže, na které účty se položka zaúčtuje. Položka dostane číslo z řady OP (pohledávky) nebo OZ (závazky), u druhu s vlastní řadou z řady druhu, a vznikne zápis. V daňové evidenci se položka potvrdí a žádný zápis nevzniká.
5. Po uhrazení klikněte na **Hledat volnou platbu**, vyberte bankovní pohyb nebo pokladní doklad a přiřaďte úhradu.
6. Opakuje-li se položka, zvolte v nabídce **…** detailu pod nadpisem **Plány** **Nastavit opakování** a četnost. Rozkládá-li se úhrada, zvolte tamtéž **Rozložit na splátky**.

**Jak poznáte, že je hotovo:** Položka je ve stavu uhrazená, nebo jí zbývá uhradit nula, a z filtru **Otevřené** zmizí.

**Úhrada zápočtem.** Nevyrovnaly-li dluh peníze, ale zápočet (například pojistné plnění na 315 započtené proti přijaté faktuře), použijte v podvojném účetnictví akci **Vyrovnat zápočtem** v detailu položky. Zaúčtuje interní doklad proti zvolenému protiúčtu a položku vyrovná, i částečně. Je-li zápočet v deníku už zaúčtovaný, vyberte v témže dialogu jeho zápis na záložce **Přiřadit zápis z deníku** ([§ 52.14.14.5](#5214145-uhrady)).

Přehled vybraných položek k tisku nebo do tabulky (Kniha ostatních pohledávek a závazků) stáhnete tlačítkem **Kniha položek** nad seznamem ([§ 52.14.14.1](#5214141-prehled)).

> [!WARNING]
> Zdanitelné plnění se sem nezadává. Patří do faktur, aby jeho řádky vstoupily do knihy DPH a výkazů.

**Faktura k už zaúčtované pohledávce.** Prodej se někdy zaúčtuje ostatní pohledávkou už při podpisu smlouvy (například prodej pozemku, 311 / 641) a úhrada se spáruje na ni. Fakturu bez DPH, kterou vystavíte později na stejnou částku, v detailu faktury navažte akcí **Navázat na ostatní pohledávku**. Odpovídá-li faktuře jediná pohledávka se stejným VS i částkou, nabídne ji detail faktury sám. Navázaná faktura nemá vlastní zápis, výnos se podruhé neúčtuje a v sekci Zaúčtování je vidět zápis pohledávky. Úhrady pohledávky se na fakturu převezmou, takže je uhrazená, jakmile je uhrazená pohledávka. Banka ani pokladna navázanou fakturu k párování nenabízí, platba patří pohledávce. Měla-li faktura vlastní zaúčtování, navázání ho stornuje. Po odpojení zůstane faktura nezaúčtovaná a bez úhrad pohledávky a zaúčtujete ji běžně. Storno faktury vazbu zruší. Kniha DPH a výkazy berou fakturu stejně jako dřív.

Podrobnosti jsou v [§ 52.14.14](#521414-ostatni-pohledavky-a-zavazky).

## 52.13 Když něco nejde

<!-- cols: 30 34 36 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| Tlačítko **Zaúčtovat** je neaktivní | Zápis není vyrovnaný, nebo řádek nemá účet či kladnou částku | Doplňte řádek. Server nevyrovnaný zápis vždy odmítne. |
| **Účet není v osnově** | Kód účtu neexistuje v osnově firmy | Zkontrolujte kód, nebo účet založte v [Účtovém rozvrhu](66_Ucetni_osnova.md). |
| **Pro zadané datum neexistuje účetní období** | Není založené období | Založte je v `Nástroje → Uzávěrka`. |
| **Do uzavřeného období nelze účtovat** | Období je uzavřené nebo se uzavírá | Znovu otevřete období v [Uzávěrce](72_Uzaverka.md), nebo zvolte datum v otevřeném období. |
| Hláška, že datum je zamčené | Zámek účtování k datu | Požádejte administrátora o posun zámku ([§ 52.11](#5211-krok-za-krokem-zamek-uctovani-k-datu)). |
| **Zápis už byl stornován** | Zápis lze stornovat jen jednou | Opravte doklad a zaúčtujte ho jako nový zápis. |
| Faktura nejde smazat, protože má zaúčtovaný zápis, který nelze stornovat | Původní období zápisu je uzavřené | Znovu otevřete období, nebo opravte doklad přeúčtováním ([§ 52.8](#528-krok-za-krokem-preuctovani-z-dokladu)). |
| **Zápis mezitím změnil jiný uživatel - načetl jsem aktuální stav, zkuste to prosím znovu.** | Při úpravě popisu se zápis mezitím změnil | Porovnejte předvyplněný text s tím, co uložil kolega, a uložení zopakujte. |
| Popis nejde upravit, vidíte text **Popis se edituje na zdrojovém dokladu** | Popis patří k dokladu (faktura, banka, pokladna, majetek) | Upravte popis na zdrojovém dokladu. Inline upravit lze jen ruční zápisy a zápisy uzavření a otevření knih. |
| Příloha se nenahraje, **Tato příloha už je u zápisu evidována** | Stejný obsah nejde k témuž zápisu nahrát dvakrát | Příloha už u zápisu je. |
| Export hlásí překročení limitu | Export je omezený na 5 000 zápisů | Zúžte filtr (typicky **Datum od / Datum do**) a export zopakujte po částech. |
| Soupiska dokladů hlásí **Zadejte rozsah účtů** | Soupiska počítá částky jen z účtů v rozsahu | V dialogu vyplňte **Účet od** a **Účet do** (například 5 až 5 pro náklady). |
| Balíček podkladů hlásí překročení limitu | Balíček je omezený na 1 000 dokladů a 500 MB souborů včetně účetních dokladů a dokladů o úhradě; sloučené PDF, které se nevejde, se jen vynechá | Zúžte filtr (typicky **Datum od / Datum do** nebo dimenzi) a připravte víc menších balíčků. |
| Stažení balíčku hlásí změnu oprávnění | Od spuštění balíčku se změnila vaše práva k fakturám, dokumentům, bance, pokladně nebo účetním dokladům | Připravte balíček znovu, aby odpovídal vašim současným přístupům. |
| Nový balíček nejde připravit, **Uchovávat můžete nejvýš 10 balíčků** | Máte uložených 10 balíčků (včetně neúspěšných a zrušených) | Smažte v seznamu balíček, který už nepotřebujete, a spusťte přípravu znovu. |
| V seznamu balíčků je balíček s názvem zdroje | Seznam je společný s balíčky připravenými v [Grantech](117_Granty_a_ucelove_dary.md), společný je i limit 10 balíčků | Jde o záměr. Balíček můžete stáhnout nebo smazat i odsud. |
| Balíček nejde smazat, **Soubor balíčku se teď nedá smazat** | Soubor se právě stahuje | Počkejte, až stahování skončí, a smazání zopakujte. |
| V balíčku chybí originál, který v aplikaci vidí kolega | Balíček obsahuje jen soubory, ke kterým máte přístup vy. Bez práva k agendě nebo k Dokumentům má řádek stav **Originál nepřístupný** (u faktury vystavené v aplikaci zůstává stav **Vystavená v aplikaci** s poznámkou, že část podkladů je nepřístupná); soukromý dokument kolegy nebo dokument mzdové evidence, který v Dokumentech nevidíte, se v balíčku neprozradí a řádek má stav **Bez originálu v evidenci** | Požádejte správce o přístup, nebo nechte balíček připravit kolegu s přístupem. |
| V soupisce chybí doklad, který v deníku vidíte | Doklad nemá řádek v rozsahu účtů soupisky s dimenzí filtru (typicky úhrada na 321 nebo 221 při rozsahu 5 až 5), je celý stornovaný, nebo jde o uzavření či otevření knih | Jde o záměr: soupiska dokládá částky na zvolených účtech a doklad s nulovou částkou vynechává. Potřebujete-li jiné účty, změňte rozsah v dialogu. |
| Zaúčtování faktury se odmítne s rozpisem částek | Celková částka dokladu se liší od základu a DPH z položek o víc než 2 Kč | Opravte doklad (klasifikaci DPH, základ nebo DPH v rekapitulaci). Rozdíl do 2 Kč se doúčtuje na 648 nebo 548. |
| Pro cizoměnový doklad vidíte kurzový rozdíl na 663 nebo 563 | Přecenění k rozvahovému dni | Nejde o chybu ([§ 52.14.6.1](#521461-kurzove-preceneni-a-kurzove-rozdily)). |
| Karta **Zkontroluj integritu deníku** na přehledu | Noční kontrola našla nesrovnalost | Klikněte na kartu, nebo v deníku nastavte filtr **Nesrovnalosti doklad ↔ deník** na **Částka zápisu nesedí na doklad** ([§ 52.14.11](#521411-kontrola-integrity-deniku-nocni-job)). |
| Doklad po importu není v deníku | Automatika účtování neprojde doklady, které už v systému leží | Viz [§ 52.9](#529-krok-za-krokem-douctovani-dokladu-z-jineho-systemu). |
| Na stránce **Přeúčtovat doklady** je formulář neaktivní a chybí tlačítko **Zkusit nanečisto** | Nejste správce firmy, přeúčtování smí jen on | Požádejte správce firmy, ať přeúčtování spustí ([§ 52.14.17](#521417-hromadne-preuctovani-dokladu)). API token hromadné přeúčtování nespustí. |
| **Nad limit 500, zužte výběr.** | Filtru odpovídá víc než 500 dokladů | Rozdělte výběr podle období, zdroje nebo částky a přeúčtujte po částech. |
| **Filtru neodpovídá žádný zaúčtovaný doklad.** | Na účtu v období nejsou žádné zaúčtované doklady vybraných zdrojů | Zkontrolujte účet, stranu, období a zaškrtnuté zdroje. Zápisy mezd, majetku, uzávěrky a zápočtů se hromadně nepřeúčtovávají. |
| **Přeúčtovat jde jen podle dokončeného běhu nanečisto, který se ještě neprovedl.** | Vybraný běh nanečisto ještě běží, už se provedl, nebo jste vybrali jiný druh běhu | Spusťte nový běh nanečisto a v **Posledních bězích** otevřete jeho **Výsledek**. |
| **Přeúčtování už běží** | Ve firmě právě běží jiný běh přeúčtování | Počkejte na jeho dokončení, nebo ho zastavte tlačítkem **Zastavit**. |
| Doklad je v záložce **Vynechané** s důvodem **Uzavřené účetní období**, **Zamčené datum** nebo **Opravit na místě nejde, zvolte storno** | Zápis nejde přepsat na místě | Spusťte nový běh nanečisto se způsobem **Opravit, jinak storno a nový zápis**. Ostatní důvody jsou v [§ 52.8.1](#5281-krok-za-krokem-hromadne-preuctovani-dokladu). |
| Doklad z běhu nanečisto se při přeúčtování vynechal s důvodem **Zápis se po běhu nanečisto změnil** | Doklad mezitím někdo upravil nebo přeúčtoval | Spusťte nový běh nanečisto. |
| Tlačítko **Vrátit** u přeúčtování chybí | Běh se už vracel, ještě běží, nebo nic nezměnil | Vrátit jde jen jednou. Další opravu udělejte novým přeúčtováním opačným směrem. |
| V boxu **Bankovní pohyby podle filtru** se pohyb vynechá s důvodem **Nevejde se do zbytku k úhradě dokladu** | Součet pohybů je vyšší než zbývá uhradit | Doklad zůstane částečně uhrazený. Zbylé pohyby a poplatky terminálu vyřešte zápočtem nebo ručně ([§ 52.9.1](#5291-krok-za-krokem-bankovni-pohyby-podle-filtru)). |
| V boxu **Bankovní pohyby podle filtru** se pohyb vynechá s důvodem **Pohyb je v jiné měně** nebo **Avízo nebo ignorovaný pohyb** | Pohyb je v jiné měně než doklad nebo cizoměnový a hromadně se zpracovat nedá, případně jde o avízo nebo pohyb označený jako ignorovaný | Zpracujte pohyb jednotlivě v [Bance](29_Banka.md). |
| Hláška o dvojici (chybí účet, stejné účty, nekladná částka) nebo že zápis nejde rozdělit na dvojice | Firma účtuje jednoduchým zápisem a dvojice neprošla kontrolou | Opravte uvedenou dvojici, zápis s více účty na obou stranách zadejte po dvojicích ([§ 52.14.16.2](#5214162-krok-za-krokem-rucni-zapis-po-dvojicich)). |
| U zápisu je odznak **M : N** | Zápis má víc účtů na obou stranách a nejde jednoznačně rozdělit na dvojice | Přeúčtujte jeho dvojice po jedné ([§ 52.14.16.5](#5214165-storno-a-preuctovani-dvojice)). |

## 52.14 Podrobnosti a pravidla

### 52.14.1 Co je účetní deník

**Účetní deník** je jádrem podvojného účetnictví v MyÚčto - chronologický seznam všech
účetních zápisů firmy, tedy dvojic (nebo vícenásobných skupin) řádků **MD** (má dáti) a
**Dal**, u kterých musí vždy platit **Σ MD = Σ Dal**. Najdete ho v menu **Účetnictví →
Účetní deník**. Modul je dostupný jen pro firmy vedené v režimu **podvojné účetnictví**
- firmy na [daňové evidenci](74_Danova_evidence.md) vedou místo něj jednodušší
[Peněžní deník](74_Danova_evidence.md) bez podvojných zápisů.

V seznamu lze kliknutím na záhlaví sloupce řadit zápisy podle data, dokladu,
zdroje, stavu, částky a dalších zobrazených údajů. Řazení platí pro celý
filtrovaný výsledek před stránkováním. První kliknutí řadí sestupně, druhé
vzestupně a třetí vrátí výchozí pořadí.
Křížek na pravém okraji záhlaví tabulky vrátí výchozí pořadí.
Ve víceřádkovém zobrazení má Popis dvojnásobnou šířku oproti běžnému poli
na stejném řádku. Text zůstává na jednom řádku; celý popis ukáže najetí myší
nebo rozbalení zápisu.
Bez popisků hodnot má záhlaví stejné řádky a šířky jako obsah. Se zapnutými
popisky zůstává záhlaví kompaktní.

> [!TIP]
> Deník je jen **evidence toho, co se stalo** - nepředkontovává sám o sobě. Kterým
> účtům (MD/Dal) se má konkrétní doklad zaúčtovat, řeší **předkontace** - viz
> [Účtový rozvrh](66_Ucetni_osnova.md) a
> [Předkontace](73_Ucetni_nastroje.md#735-krok-za-krokem-predkontace). Tato kapitola popisuje
> jen samotný deník: jak se v něm zápisy zobrazují, jak založit ruční zápis a jak
> zápis opravit nebo stornovat.

Zaúčtování jakéhokoli dokladu - ať už automatické (faktura, banka, pokladna, majetek),
nebo ruční - vždy prochází stejnou vnitřní službou, která hlídá podvojnost, otevřenost
účetního období a idempotenci. Díky tomu se v deníku nikdy neobjeví nevyrovnaný zápis
ani duplicitní zaúčtování téhož dokladu, ani kdyby doklad někdo omylem zaúčtoval
dvakrát rychle po sobě (dvojklik, výpadek sítě a opakování požadavku apod.).

> [!WARNING]
> **Automatika účtování je háček na VZNIK dokladu**, ne zametač existujících. Spustí se
> při vystavení faktury, přijetí přijaté faktury nebo opakované fakturaci. Doklad, který
> už v systému leží - typicky **naimportovaný z jiného systému** - jí neprojde nikdy, ať
> je nastavená jakkoli. Takové doklady zaúčtuje **Účetnictví → Doúčtovat doklady**
> ([§ 52.14.13](#521413-douctovani-nezauctovanych-dokladu)).

### 52.14.2 Odkud se zápisy berou

Naprostou většinu zápisů do deníku **nezakládáte ručně** - vznikají automaticky jako
vedlejší produkt běžné práce s doklady. Systém k dokladu sestaví vyrovnané řádky MD/Dal
podle nastavených předkontací a zapíše je do deníku; v deníku už jen vidíte výsledek
a můžete se z něj prokliknout zpět na zdrojový doklad. Podle sloupce **Zdroj** rozeznáte:

| Zdroj v deníku | Kdy vzniká |
|---|---|
| **Vydaná faktura** | zaúčtování vydané faktury (311/6xx + DPH na výstupu **343.200** podle [Knihy DPH](42_Kniha_DPH.md)) |
| **Přijatá faktura** | zaúčtování přijaté faktury (321/5xx nebo 04x/02x u majetku + DPH na vstupu **343.100**) |
| **Ostatní pohledávka nebo závazek** | zaúčtování potvrzené položky z agendy Účetnictví → Ostatní pohledávky a závazky; při stornu vzniká opravný zápis |
| **Banka** | spárování položky bankovního výpisu s dokladem - viz [Banka](29_Banka.md) |
| **Pokladna** | zaúčtování pokladního dokladu - viz [Pokladna](32_Pokladna.md) |
| **Zápočet / vypořádání** | vzájemný zápočet nebo jiné vypořádání otevřených položek |
| **Sklad** | zaúčtování příjmu, výdeje nebo inventurního rozdílu zásob |
| **Odpis majetku** | měsíční/roční odpisový běh karty majetku |
| **Zařazení majetku** / **Vyřazení majetku** | uvedení majetku do užívání / jeho vyřazení |
| **Uzavření knih** / **Otevření knih** | roční uzávěrka a otevření nového účetního období |
| **Zúčtování DPH** | měsíční (u čtvrtletního plátce čtvrtletní) interní doklad, který převede vstupní a výstupní daň na **343.900** - viz [Měsíční zúčtování DPH](66_Ucetni_osnova.md#6686-mesicni-zuctovani-dph) |
| **Kurzové přecenění** | přecenění cizoměnových zůstatků k rozvahovému dni (viz [§ 52.14.6](#52146-multi-menove-radky-zapisu)) |
| **Ruční** | zápis, který jste založili přímo v deníku (viz [§ 52.14.5](#52145-rucni-zapis)) |

Každý takto vzniklý zápis nese v poli **Zdroj** vazbu na konkrétní doklad
(typ a identifikátor zdroje). Kliknutí otevře postranní souhrn zdroje; z něj lze
přejít do plného detailu podporovaného dokladu. Zdrojový panel funguje pro vydané
a přijaté faktury, banku, pokladnu, majetek, odpisy i vypořádání.

> [!TIP]
> Rychlá cesta z dokladu do deníku a zpět: v detailu vydané/přijaté faktury najdete
> u zaúčtovaného dokladu odkaz **„Zobrazit v deníku"** a badge **Zaúčtováno/Koncept**.
> V deníku pak filtr **Zdroj** + drill-down podle `source_id` zobrazí přesně zápis
> k danému dokladu.

#### 52.14.2.1 Idempotence - proč doklad nejde zaúčtovat dvakrát

Dvojice `(typ zdroje, ID zdrojového dokladu)` smí mít nejvýš **jeden aktivní
(nestornovaný) zápis** - v databázi to hlídá unikátní klíč přímo nad tabulkou zápisů.
Stornované zápisy se do něj nepočítají, aby po stornu bylo kam zapsat opravu; ochrana
proti dvojímu zaúčtování tím ale nijak neslábne. Opětovné zaúčtování téhož dokladu
(např. po opravě údajů na faktuře, nebo když stejný požadavek odejde omylem dvakrát)
proto **nikdy nevytvoří druhý zápis**:

- systém k dokladu nejdřív zkusí najít existující zápis; pokud ho najde, **smaže jeho
  původní řádky MD/Dal a nahradí je nově spočítanými** - zápis si zachová stejné ID,
  jen se mu zvýší interní číslo verze (číslo verze) a přepíšou se částky, popis
  i datum dokladu podle aktuálního stavu zdrojového dokladu,
- pokud dva požadavky na zaúčtování téhož dokladu odejdou **současně** (typicky
  dvojklik na tlačítko), databáze druhý souběžný pokus o vložení odmítne jako
  duplicitu - aplikace to detekuje a automaticky ho převede na stejný přepis popsaný
  výše, takže výsledek je stejný, ať se doklad zaúčtuje jednou, nebo omylem vícekrát
  „najednou",
- přepis se **neprovede** u zápisu, který je mezitím **stornovaný** (viz
  [§ 52.14.9](#52149-storno-a-oprava-zauctovaneho-zapisu)) - takový zápis se z principu už
  nesmí měnit, doklad je nutné zaúčtovat jako zcela nový zápis,
- přepis se **neprovede** ani tehdy, když se aktuální zápis nachází v mezitím
  **uzavřeném** účetním období - do uzavřeného období nejde zasáhnout, i kdyby šlo jen
  o přepočet stejného dokladu (§35 zákona o účetnictví).

Ruční zápisy (zdroj Ruční) žádné `source_id` nemají, takže se na ně
idempotence nevztahuje - každé uložení ručního zápisu je vždy nový samostatný zápis.

#### 52.14.2.2 Jak vzniká popis zápisu

Popis je to jediné, podle čeho účetní v seznamu pozná, o jaký účetní případ jde, proto
ho systém skládá **z údajů dokladu**, ne jen z jeho textu. Segmenty jsou oddělené
pomlčkou a jdou vždy v pořadí **doklad - protistrana - věcný obsah**:

| Zdroj | Tvar popisu | Příklad |
|---|---|---|
| Vydaná faktura | zkratka a číslo dokladu, odběratel, obsah prvního řádku | `FV 2099001234 - Odběratel s.r.o. - pronájem místa` |
| Přijatá faktura | zkratka a číslo řady, dodavatelské číslo, dodavatel, obsah | `PF 2099-0007 / dod. VF-2099-88 - Dodavatel a.s. - leasing vozidla` |
| Banka | číslo výpisu, směr platby, protistrana a variabilní symbol, zpráva pro příjemce | `Banka 2099/004 - příchozí platba - Odběratel s.r.o. (VS 2099001234) - Platba faktury` |
| Pokladna | číslo dokladu, pokladna, účastník (§ 11/1/b), obsah | `PPD-2099-0042 - Pokladna Hlavní - Jan Novák - nákup kancelářských potřeb` |
| Majetek a odpisy | druh operace, rok, karta majetku | `Účetní odpis 2099 - Užitkový vůz` |
| Uzávěrka, mzdy, zápočty | druh operace a období | `Uzavření účetních knih 2099` |

Pravidla, která přitom platí:

- **Chybí-li některý údaj** (nespárovaná platba bez názvu protistrany), segment se
  vynechá - místo názvu se použije alespoň protiúčet nebo zpráva pro příjemce.
- **Text zadaný ručně** (popis v dialogu zaúčtování, popis pravidla automatiky) se
  nezahazuje - zůstane jako poslední segment za identifikací dokladu.
- **Popis je deterministický**: opakované zaúčtování téhož dokladu vyrobí týž text,
  takže se v historii zápisu neobjeví změna, ke které věcně nedošlo.
- **Délka** je omezená na 255 znaků a zkracuje se na hranici slova (na konci je `…`).

> [!TIP]
> Máte-li deník **převzatý z jiného systému** (POHODA, Money S3), nesou starší zápisy
> popis z jediného pole původní agendy a bývají navlas stejné. Popisy jde kdykoli
> dogenerovat - viz [§ 52.14.13.1](#5214131-dogenerovani-popisu-u-prevzatych-zapisu).

### 52.14.3 Seznam zápisů

Stránka **Účetní deník** zobrazuje postupně načítaný seznam zápisů (50 na dávku,
další se načte při posunu dolů nebo tlačítkem **Načíst další**; zápisy jsou seřazené od nejnovějších - nejdřív podle data
zápisu, při shodném datu podle pořadí vzniku) se sloupci:

- **Datum** - datum účetního případu (datum účetního případu),
- **Doklad** - číslo dokladu/zápisu; které číslo nese přijatá faktura, popisuje [§ 23.11.5](23_Prijate_faktury.md#23115-povinna-pole),
- **Datum dokladu** *(skryto ve výchozím zobrazení)* - datum vyhotovení, pokud se liší od data zápisu,
- **Popis**,
- **Zdroj** - typ a číslo zdrojového dokladu; odznak **Automaticky** se u
  automatického zápisu zobrazuje přímo v tomto sloupci, stejně jako ikona
  řetězu u zápisů, které mají protějšek (doklad ↔ jeho úhrada - viz
  [Souvisí: doklad a jeho úhrada](#521432-souvisi-doklad-a-jeho-uhrada)),
- **Částka** - bez filtru **Účet od / Účet do** celková částka zápisu (Σ MD, u
  vyváženého zápisu shodná se Σ Dal); s aktivním filtrem na účet naopak částka
  PŘIPADAJÍCÍ na filtrovaný rozsah účtů v daném zápisu, se značkou **MD**/**Dal**
  za částkou - u zápisu s víc nohama na různých účtech (např. náklad + zúčtování
  zálohy) by jinak sloupec ukazoval součet celého zápisu, ne částku vybraného účtu,
- **Stav** - badge **Zaúčtováno** (zeleně) nebo **Koncept** (šedě),
- **Zaúčtováno dne**, **Zaúčtoval**, **ID zápisu**, **Vytvořeno** a **Změněno**
  *(skryto ve výchozím zobrazení)*.

Mezi volitelnými sloupci jsou také **Rozpad DPH** podle sazeb u faktur,
**Účty MD/Dal** a při zapnutých dimenzích firmy také **Dimenze** z řádků zápisu.
Tyto podrobnosti se načítají až po zapnutí
příslušného sloupce. Když se údaje nevejdou na jeden řádek podle šířky okna
nebo pracovního panelu, má každý zápis vlastní popisky hodnot. Hlavní údaje jsou
nahoře a doplňující údaje na jemném podkladu pod nimi. Sloupce v každém řádku
jsou stejně široké a využijí celou šířku. Záhlaví slouží k řazení a přetahování
  sloupců. Přepínač **Zobrazovat popisky: Ano / Ne** v nabídce **Sloupce**
  ukládá vlastní volbu pro přihlášeného uživatele a tento seznam ve všech jeho
  firmách. Bez vlastní volby jsou popisky vypnuté na jednom řádku a zapnuté
  při rozložení na více řádků. Při posunu seznamu zůstává záhlaví viditelné a tabulka má
posuvník u spodního okraje. Na mobilu se zvolené údaje zobrazují v kartách.

V nabídce **Sloupce** je sestava **Výchozí** se stručným seznamem a sestava
**Kompletní** se všemi dostupnými údaji. Potom lze sloupce jednotlivě upravit.
Přepínačem **Hustota** zvolíte kompaktnější nebo prostornější tabulku. Mění výšku
řádků i rozestupy víceřádkových bloků; kompaktní režim zobrazí více zápisů.
Volba se ukládá pro uživatele a tento seznam. Nastavené
kombinace filtrů lze uložit a znovu použít přes **Uložené filtry**.

Sloupce lze přetahovat myší za záhlaví s tečkovanou ikonou. Barevná čára ukáže,
kam se sloupec přesune. Pořadí záhlaví i buněk se změní společně, také ve
víceřádkovém zobrazení. Pořadí se automaticky ukládá do profilu přihlášeného
uživatele pro tento seznam a platí ve všech jeho firmách. V nabídce **Sloupce**
je tlačítko **Obnovit pořadí sloupců**, které jedním kliknutím vrátí původní
pořadí a zachová vybrané sloupce, barvy i filtry.

Nabídka **Barvy položek** s ikonou palety umožňuje nastavit vlastní podklad buněk
jednotlivých sloupců. Písmo se automaticky přepne na černé nebo bílé podle kontrastu,
takže zůstává čitelné ve světlém i tmavém režimu. Volby se ukládají automaticky
pro přihlášeného uživatele, zvlášť pro každý seznam, a platí ve všech jeho firmách.
Tlačítko **Obnovit výchozí barvy** vrátí všechny barvy jedním kliknutím; šipka
u sloupce obnoví jen jeho barvu. Výběr sloupců, filtry a hustota se přitom nemění.

#### 52.14.3.1 Drill-down na zdrojový doklad

Kliknutí na **Zdroj** otevře read-only postranní panel se souhrnem zdroje, aniž by
uživatel ztratil rozevřený deník a filtry. Podle typu nabízí odkaz do plného detailu:

- **vydaná/přijatá faktura** - detail faktury,
- **banka** - detail bankovního výpisu, ke kterému spárovaná transakce patří (viz
  [Banka](29_Banka.md)); zápis totiž vzniká z jednotlivé transakce, proklik vás ale vezme
  rovnou na výpis, který ji obsahuje,
- **pokladna** - seznam **Pokladna** předfiltrovaný na konkrétní pokladnu a číslo
  dokladu (samostatnou stránku detailu pokladní doklad nemá, filtr ale dokladu obratem
  najde - viz [Pokladna](32_Pokladna.md)).

- **majetek a odpis** - karta majetku nebo příslušný odpis,
- **vypořádání** - detail vazeb vypořádaných položek.

U technických zdrojů bez samostatného detailu, například u uzavření knih nebo
kurzového přecenění, zůstane zdroj textový.

#### 52.14.3.2 Souvisí: doklad a jeho úhrada

Deník vede fakturu a její úhradu jako **dva samostatné zápisy** - předpis (311/6xx,
resp. 5xx/321) a úhradu (221/311, resp. 321/221). Účetní je ale řeší jako jeden
případ, proto má každý takový zápis panel **Souvisí**: v rozbaleném řádku deníku
i v postranním náhledu zdrojového dokladu.

Stejně funguje i ostatní pohledávka nebo závazek a jeho úhrady
([52.14.14](#521414-ostatni-pohledavky-a-zavazky)).

Panel u každého protějšku ukazuje typ (banka, pokladna, zápočet, faktura, ostatní
pohledávka či závazek), číslo, datum, částku a nabízí tři cesty:

- **Náhled** - přepne postranní panel na *zaúčtování protějšku*, aniž byste opustili
  deník; zpět se vrátíte šipkou v hlavičce panelu,
- **Zápis #…** - odskok na protějšek přímo v deníku (deep-link `?entry_id=`),
- **Otevřít doklad** - detail faktury nebo ostatní položky, bankovní výpis s danou
  transakcí nebo předfiltrovaná pokladna.

Vazby se hledají přes evidenci plateb, párování bankovních transakcí (včetně
souhrnných plateb pokrývajících víc dokladů), pokladní doklady navázané na fakturu,
zápočty a úhrady přiřazené ostatním položkám. Když transakce pokryla jen část
dokladu nebo naopak víc dokladů najednou, panel vedle celkové částky pohybu uvádí
i **částku připadající na tento doklad** (u zápisu s více ostatními položkami jejich
součet).

Protějšek, který ještě **není zaúčtovaný**, je označený štítkem *Nezaúčtováno* -
je to typický důvod, proč saldo nesedí s deníkem, takže se záměrně nezamlčuje.

Ikona řetězu ve sloupci **Zdroj** ukazuje, které zápisy protějšek mají, ještě než
řádek rozbalíte.

Kromě takto **odvozených** vazeb panel ukazuje i **ruční vazby na doklad** (viz
[Vazba na doklad](#521474-vazba-na-doklad)) - mají vlastní barvu štítku, protože nevznikly
z evidence plateb, ale zadal je uživatel. Vidíte je z obou stran: u ručního zápisu
jako *Navázaný doklad*, u zaúčtování dokladu jako *Navázaný zápis*.

#### 52.14.3.3 Filtry

Nad tabulkou je filtrační lišta:

- **Číslo dokladu** - hledá částečnou shodu v celém deníku, ne jen na aktuální stránce,
- **Hledat** - hledá v čísle dokladu, popisu a dostupných údajích zdroje; pokud
  zadáte existující kód účtu, například `221.400` nebo `221400`, omezí výsledky na
  pohyby tohoto účtu,
- **Období** - výběr účetního období (fiskální rok) ze seznamu založených období;
  změna období zároveň nastaví **Datum od / Datum do** na jeho hranice,
- **Datum od / Datum do** - rozsah data účetního případu,
- **Zdroj** - omezení na jeden typ zdroje, včetně **Banka** a **Pokladna** (drill-down
  z [Banky](29_Banka.md)/[Pokladny](32_Pokladna.md) i tento filtr vedou ke stejnému
  výsledku, jen jinou cestou - buď z konkrétního dokladu do deníku, nebo z deníku podle
  typu zdroje),
- **Původ** - jen zápisy vytvořené **automaticky**, po **ručním potvrzení**, nebo
  **ručně** bez automatického návrhu,
- **Účet od / Účet do** - omezí deník na zápisy s pohybem na účtech v rozsahu včetně krajů.
  Zadat jde i začátek kódu: **5 až 5** vybere všechny nákladové účty, **501 až 518** rozsah
  včetně analytik (i **518.100**) a **501.100 až 501.100** jednu analytiku. Mez je začátek
  kódu, takže **311.1 až 311.1** zahrne i analytiky **311.10** až **311.19**, pokud je osnova má.
  Neplatný rozsah (např. **6 až 5**) deník odmítne s hláškou,
- **Částka od / Částka do** - omezí celkovou částku zápisu,
- **Stav** - jen zaúčtované, jen koncepty, nebo vše,
- **Storno** - stav stornování: **Stornované zápisy** (zápis, ke kterému existuje
  protizápis), **Storna (protizápisy)** (samotný stornující zápis), **Stornované i storna**
  (obě strany dvojice pohromadě), nebo **Bez storna**. Bez tohohle filtru se stornované
  dvojice hledají očima - v deníku stojí u sebe jen tehdy, když se nefiltruje podle data,
- **Nesrovnalosti doklad ↔ deník** - volba **Částka zápisu nesedí na doklad** ukáže
  zápisy, u kterých se celková částka dokladu v zaúčtování vůbec neobjeví (typicky doklad
  změněný po zaúčtování). Seznam se počítá živě z aktuálních dat.

Odkaz **„Zrušit filtry"** vrátí výchozí (prázdný) stav. Když do stránky přijdete
prokliknutím z jiného místa aplikace (detail dokladu, uzávěrka, sestavy), filtry se
předvyplní automaticky podle parametrů v URL - typicky se rovnou rozbalí konkrétní zápis
a rozsah data se zúží přesně na den daného zápisu, abyste se v dlouhém deníku neztratili.

V rozbaleném zápisu lze kliknout na kód nebo název účtu. Otevře se jeho opis pohybů
v aktuálně zvoleném rozsahu; bez datového filtru se použije účetní období zápisu.

#### 52.14.3.4 Export PDF / XLSX

Tlačítka **Export PDF** a **Export XLSX** nad tabulkou stáhnou deník **přesně s aktuálně
nastavenými filtry** (fulltext, číslo dokladu, období, rozsah dat, zdroj, původ,
stav, rozsah účtů a částek) - deník je totiž jako jediná
zákonná kniha (§13 zákona o účetnictví), kterou je potřeba mít i mimo aplikaci (archivace,
předložení auditorovi nebo finančnímu úřadu). Export obsahuje zápisy **chronologicky**
(od nejstaršího), u každého hlavičkový řádek se sloupcem **Původ** a řádky **MD/Dal**
s kódem a názvem účtu za VŠECHNY účty zápisu. Částka v hlavičkovém řádku se řídí stejným
pravidlem jako sloupec Částka v seznamu: bez filtru na účet je to celková částka zápisu
(Σ MD, u vyváženého zápisu shodná se Σ Dal, proto je v obou sloupcích), s aktivním filtrem
na účet naopak jen částka připadající na filtrovaný rozsah účtů, ve sloupci MD nebo Dal
podle strany. PDF má **číslované strany**. Export je omezený na max. **5 000 zápisů** najednou
- při větším rozsahu zužte filtr (typicky Datum od/do) a export zopakujte po částech.

Volba **Soupiska dokladů** v nabídce **…** otevře dialog pro stažení XLSX se seznamem prvotních dokladů, typicky jako podklad
k vyúčtování dotace nebo projektu podle dimenze. Soupiska vezme zápisy **přesně podle aktuálního
filtru** Deníku (včetně hledání podle kódu účtu a filtru účtů) a z nich jen **zaúčtované řádky
v rozsahu účtů soupisky**; koncepty nepočítá, stejně jako výsledovka po dimenzi, a jejich počet uvede v hlavičce. Ten zadáte v dialogu a je povinný: předvyplní se z filtru **Účet od / Účet do**, pokud
jsou vyplněné obě meze, jinak 5 až 5 (nákladové účty). Při filtru dimenze se berou jen řádky
s hodnotou filtru, včetně podřízených hodnot, pokud je nevypnete; u rozpadu řádku mezi více hodnot
se započte jen díl filtrované hodnoty, stejně jako ve výsledovce po dimenzi. V nákladovém rozsahu
se úhrada nesoucí stejnou dimenzi nezapočte, protože je na účtech 321 a 221.

Řádky se sečtou po **prvotním dokladu**: přijatá a vydaná faktura, pokladní doklad, interní doklad,
ostatní pohledávka nebo závazek, bankovní pohyb. Doklad se tak objeví jednou, i když má víc zápisů,
včetně převzatého dokladu zaúčtovaného několika zápisy. Zápočet proti účtu patří vyrovnané faktuře;
úhrada bankou i pokladnou je vlastní doklad. Částka **K doložení** je u výnosových účtů Dal minus MD
vybraných řádků, u ostatních MD minus Dal (stejně jako ve výsledovce po dimenzi), takže
vratka a storno ji u nákladů i výnosů snižují. Vyberte proto rozsah jednoho druhu (například
5 až 5, nebo 6 až 6); doklad, který má v rozsahu účty různých druhů (náklady, výnosy, rozvaha),
je označený k ověření a zůstane v soupisce i tehdy, když se jeho řádky vyrovnají na nulu. Storno, storno storna i opravný zápis dvojice patří dokladu, který
opravují, a doklad, který po stornu vyjde na nulu, soupiska vynechá. Leží-li storno nebo oprava
mimo filtr (typicky v dalším období nebo jako koncept), doklad zůstane v plné výši a sloupec
**K ověření** na to upozorní. Vynechává uzavření a otevření knih, protože jen převádějí zůstatky; zápisy zásob
z uzávěrky (způsob B) náklady mění, proto v soupisce jsou jako **Uzávěrka zásob**. Ruční zápis bez
interního dokladu je samostatný řádek; mzdy, odpisy a časové rozlišení tvoří řádek bez celkové
částky dokladu.

Náklad rozdělený [společnou alokací](114_Dimenze.md) patří dokladu, ze kterého alokace vychází, s částkou podle uloženého
plánu; faktura a její alokace ve stejném výběru jsou jeden řádek a částka se počítá jednou. Zápis alokace více faktur je
uvedený u každé z nich. Když původní doklad z plánu určit nejde, zůstane alokace účetním zápisem s důvodem ve sloupci
**K ověření**. Důvod dostane i doklad, jehož alokace byla zrušena zápisem mimo filtr nebo jehož původní zápis už v Deníku není.
Balíček podkladů přidá i přílohy původního zápisu, který je mimo filtr. Soubor připojený k samotnému zápisu alokace
(například výpočet klíče) je v něm jednou u prvního dokladu, ostatní na něj ve sloupci stavu odkazují; originál faktury nenahrazuje. Chybí-li soubor v úložišti,
uvede to každý z těchto dokladů a odkaz se vynechá. Je-li tentýž soubor zároveň vlastním podkladem dokladu
(například potvrzení o platbě připojené i k bankovnímu pohybu), zůstává i u něj.

Každý řádek nese pořadí, druh dokladu, **naše číslo**, **číslo dokladu protistrany**, datum (DUZP,
u zápisu bez dokladu datum zápisu), protistranu a IČO, popis, účty, čísla zápisů, měnu,
**celkovou částku dokladu** a **částku k doložení**. U bankovního pohybu je datem datum zápisu,
celková částka pokladního dokladu je v Kč. Sloupec **K ověření** upozorní na zápis bez dokladu,
chybějící celkovou částku, storno nebo opravu mimo filtr, doklad v cizí měně,
zápornou částku a částku k doložení vyšší než celý doklad. U přijaté faktury v režimu přenesené
daňové povinnosti (reverse charge), kde náklad obsahuje DPH přiznanou odběratelem (neplátce,
identifikovaná osoba nebo neodpočtená část), uvádí sloupec **DPH reverse charge** díl částky
k doložení připadající na tuto DPH v Kč podle zaúčtování, i když byl doklad vystaven v cizí měně.
Pokud zápis nedokládá přesný podíl daně pro vybrané účty či dimenzi nebo kombinuje daň
dodavatele a samovyměření, zůstane buňka prázdná a důvod najdete ve sloupci **K ověření**.
Celková částka faktury samovyměřenou daň neobsahuje. Faktura ji proto
nedokládá a sloupec **K ověření** připomene: doložte ji výpočtem DPH k faktuře
(například interním dokladem) a rekapitulací přiznání a úhrady daně za období, protože přiznání
i platba finančnímu úřadu jsou součtem více položek. Vyšší částka k doložení o přiznanou DPH se
jako převýšení dokladu neoznačuje. Hlavička uvádí firmu, období, rozsah účtů soupisky,
dimenzi, všechny další použité filtry Deníku, datum a čas vytvoření a autora. Soupiska je pracovní
podklad ke dni vytvoření: pozdější přeúčtování nebo změna dimenzí ji změní. Když filtru nic
neodpovídá, soubor to uvede. Soupiska je omezená na **5 000 dokladů** a stáhne ji každý, kdo
smí číst účetnictví.

**Balíček podkladů (ZIP).** Ve stejném dialogu připraví **Připravit balíček** archiv se stejným
výběrem jako soupiska. Obsahuje `soupiska.xlsx` a ke každému řádku soupisky složku
pojmenovanou pořadím a naším číslem dokladu (například `0001-PF-1`) s originály: PDF přijaté
faktury, PDF převzaté vydané faktury, soubory ze sekce **Dokumenty** propojené s dokladem
nebo se zápisem (včetně oddělených podpisů) a přílohy zápisu. Stejný soubor připojený víckrát
je ve složce jen jednou. Soubory bankovního pohybu, vypořádání nebo uzavření platby kartou, výplaty mezd
z banky, pohybu GoPay a pokladního dokladu, které jsou samy řádkem soupisky, vyžadují i oprávnění k bance nebo k pokladně. Totéž platí pro bankovní
nebo pokladní zápis bez vazby na pohyb či doklad, například po převodu z jiného programu.
K vypořádání a uzavření platby kartou, výplatě mezd a výplatě z GoPay se přiloží i soubory připojené
k jejich bankovnímu pohybu. K platbě, vratce a poplatku GoPay ne: pohyb výplaty je souhrn celého
vyúčtování. Má-li jeden pohyb v soupisce víc řádků (hromadná výplata mezd, platba kartou
a její vypořádání), je soubor v balíčku jednou, u prvního z nich. Ostatní mají stav **Doloženo společným souborem**
s odkazem na jeho složku. Potvrzení hromadné výplaty může obsahovat údaje jiných lidí, proto ho před předáním
balíčku zkontrolujte. **Kontrolní seznam** uvádí řádky hromadné výplaty a každý bankovní pohyb, vypořádání platby
kartou a pokladní doklad s přiloženým souborem, který hradí víc dokladů. S volbou **Přidat doklady o úhradě** v něm najdete i faktury a ostatní
položky, ke kterým se přiložil soubor platby společné pro víc dokladů. Zvlášť, pokud už nejsou mezi společnými, uvádí soubory k platbám, které nejsou
spárované celé: součet evidovaných úhrad je menší než částka bankovního pohybu nebo pokladního dokladu, takže potvrzení
může nést i jiné platby. Typicky jde o hromadnou výplatu mezd, ze které je zatím spárovaná jen část, s volbou i o faktury a ostatní položky. Je-li některá úhrada
v jiné měně než platba nebo bez částky, platba se neposuzuje, stejně jako platba bez evidované úhrady. Soubor připojený
jen k zápisu výplaty se bere jako její vlastní příloha, seznam na něj neupozorní. Potvrzení platby proto připojte k bankovnímu pohybu.

PDF výpisu z banky ani vyúčtování GoPay se k řádkům, které jsou samy platbou,
nepřikládá ani tehdy, když je k pohybu připojené, a s ním ani jeho podpis a další soubory téhož dokumentu;
pohyb doložte potvrzením o platbě nahraným jako samostatný dokument.

Volba **Přidat k řádkům účetní doklad (PDF)** je ve výchozím stavu vypnutá a přidá do složky `ucetni-doklad.pdf` u přijatých faktur, pokladních a interních
dokladů a ostatních položek.

Volba **Přidat jedno sloučené PDF všech podkladů** je také ve výchozím stavu vypnutá. Přidá do balíčku `podklady.pdf` s kopiemi
souborů pro prohlížení a tisk; složky s originály zůstávají beze změny. PDF začíná titulní stranou s kontrolním
seznamem. Každý doklad má oddělovací stranu s údaji ze soupisky, za ní účetní doklad, originály a doklady
o úhradě, pokud jsou v balíčku. U velkého balíčku se rozdělí na díly `podklady-1.pdf`, `podklady-2.pdf`…; ve kterém dílu doklad je,
uvádí titulní strana prvního z nich.

- Vkládají se PDF a obrázky (JPEG, PNG, GIF, WebP, BMP, TIFF, HEIC). Vyplněná pole, razítka a poznámky se na kopii vykreslí;
  co vykreslit nejde, vypíše oddělovací strana dokladu. Upozorní i na obrázek nebo sken, který není celý, a na animaci, ze které je vložený jen první snímek. Poškození uvnitř dat skenu TIFF poznat nejde, důležité skeny proto v kopii zkontrolujte.
- Velké fotky a barevné skeny v obrázkových formátech se v kopii obvykle zmenší asi na 9 milionů pixelů, což odpovídá straně A4 v 300 bodech na palec. Strany PDF se nezmenšují. Originál v balíčku zůstává v plné velikosti.
- Elektronický podpis platí jen v původním souboru. Kopie podepsaného PDF to má uvedené na každé straně.
- Soubor, který vložit nejde (například tabulka, PDF chráněné heslem nebo na serveru bez rozšíření Imagick sken TIFF a fotka HEIC;
  fotka HEIC také na serveru, kde Imagick nemá dekodér HEVC, na Ubuntu například bez balíčku `libheif-plugin-libde265`),
  má v PDF zástupnou stranu s důvodem a cestou k originálu v balíčku. Seznam je i v **Kontrolním seznamu**.
- Stejný soubor u víc dokladů (například potvrzení společné platby) je v PDF jednou, u dalších dokladů je odkaz.
- U faktury vystavené v MyÚčtu bez přiloženého originálu je jen oddělovací strana, případně účetní doklad.

Limit velikosti platí pro balíček i s PDF. Když se PDF nevejde nebo se ho nepodaří vytvořit, balíček vznikne bez něj
a důvod uvidíte v seznamu balíčků i v **Kontrolním seznamu**.

Soupiska v balíčku má navíc sloupec **Podklady v balíčku** s odkazem na složku a sloupec
**Stav podkladu**: originál přiložen, bez originálu v evidenci, originál nepřístupný (chybí
oprávnění), vystavená v aplikaci (originál nepřiložen), doloženo společným souborem nebo soubor chybí v úložišti. List
**Kontrolní seznam** shrnuje, které řádky je potřeba doložit jinak: doklady bez originálu,
nepřístupné podklady, bankovní pohyby a pohyby GoPay (výpis z banky ani vyúčtování se nepřikládá, protože obsahuje i jiné
pohyby), soubory k platbám společným pro víc dokladů nebo výplat a k platbám nespárovaným celým, přijaté doklady a ostatní položky s úhradou bez podkladu, řádky ze sloupce **K ověření** a počet
nezaúčtovaných konceptů.

U přijatých faktur, účtenek, záloh, daňových dokladů k platbě, dobropisů a ostatních pohledávek
a závazků má soupiska v balíčku i sloupce **Úhrada** a **Doložení úhrady**. **Úhrada** říká, v jakém rozsahu je doklad podle
evidence uhrazený: například *Uhrazeno*, *Uhrazeno částečně (500,00 z 1 000,00 CZK)*, *Uhrazeno
zálohou*, *Záloha neuhrazena*, *Přeplaceno*, *Započteno na fakturu* nebo *Neuhrazeno*; dobropis má
*Vráceno* a *Nevráceno*. **Doložení úhrady** má tyto hodnoty:

- **Přiložený doklad** - ke každé úhradě dokladu je v balíčku soubor. Objeví se jen s volbou
  **Přidat doklady o úhradě** (níže).
- **Souhrn z evidované úhrady** - úhradu dokládají údaje na listu **Úhrady**. Je-li soubor jen k části
  úhrad nebo k němu nemáte oprávnění, hodnota to uvede.
- **Chybí podklad** - doklad není uhrazený, je uhrazený jen zčásti nebo s rozdílem, případně je
  označený jako uhrazený, ale žádnou úhradu v evidenci nemá. Platí to i pro fakturu, jejíž záloha
  není v evidenci uhrazená vůbec nebo celá, přestože na faktuře samotné už nic k úhradě nezbývá, a pro zálohu
  zadanou jen částkou (*Záloha bez vazby na zálohovou fakturu*). S volbou **Přidat doklady
  o úhradě** také tehdy, když soubor dokladu o úhradě chybí v úložišti. U ručně zadané zálohy propojte
  zálohovou fakturu v detailu konečné faktury před jejím zaúčtováním.
  Dobropis započtený na fakturu v jiné měně sem patří, když zápočet v přepočtu na koruny nekryje celý jeho
  nevrácený zbytek, nebo u jedné z měn chybí kurz.

**Ostatní pohledávky a závazky.** Položka je *Uhrazeno* tehdy, když ji za uhrazenou má i její agenda. Je-li
úvěr rozložený na jistinu, úrok a poplatek a nezaplacený zůstal jen úrok nebo poplatek, uvidíte *Uhrazeno
částečně (jistina uhrazená celá, nezaplacený úrok nebo poplatek 70,00 CZK)*. Účetní doklad PDF ukazuje jen
jistinu, zbytek k úhradě na něm proto být nemusí. Stornovaná úhrada se nepočítá a na listu **Úhrady** není.
Úhrady položek vidíte s právem číst ostatní pohledávky a závazky.

Položka založená ze zůstatku ručního zápisu nebo interního dokladu vlastní zápis nemá. Její úhradu, dokumenty
i doklady o úhradě proto najdete u řádku toho zápisu. Text ve sloupci **Úhrada** jmenuje položku a platí pro ni,
ne pro celý zápis: například *Uhrazeno (položka OZ-1 na 40,00 CZK, ne celý zápis)*. Je-li ze zápisu položek víc,
sloupec uvede jejich počet a nejhorší stav v pořadí *Neuhrazeno*, *Uhrazeno částečně*, *Přeplaceno*, *Uhrazeno*;
úhrady všech jsou na listu **Úhrady**. Dokument připojený k položce dokládá zápis, jen když položka kryje celou
jeho částku; jinak se přiloží a řádek zůstane mezi doklady bez originálu. Je-li zápis sám platbou (například přijatá
půjčka zapsaná z výpisu), úhradu položky řádek neuvádí; najdete ji v detailu položky.

**Doklady o úhradě v balíčku.** Volba **Přidat doklady o úhradě** je ve výchozím stavu
vypnutá. Přidá do složky dokladu podsložku `uhrady` se soubory připojenými:

- k bankovnímu pohybu, kterým je doklad uhrazený,
- k zápisu platby v deníku (z banky, pokladny i zápočtu), a to jako dokument i jako příloha zápisu,
- k internímu dokladu, kterým je ostatní pohledávka nebo závazek započtený,
- k pokladnímu dokladu. Nemá-li pokladní doklad vystavený v MyÚčtu žádný soubor, přiloží se jeho PDF.

Za **Přiložený doklad** se považuje každý soubor, který jste k platbě nahráli, u banky i pokladny stejně.
MyÚčto neposuzuje, co je v něm: zda úhradu opravdu dokládá, zkontrolujte sami. PDF pokladního dokladu
vytvořené v MyÚčtu je jen výpis z evidence, a proto u něj zůstává **Souhrn z evidované úhrady**.

U faktury a daňového dokladu hrazených zálohou se přiloží i doklady o úhradě zálohové faktury. Hradí-li
jeden pohyb víc dokladů, je soubor jen ve složce prvního z nich a u ostatních je uvedená jeho cesta. List **Úhrady** má navíc sloupec **Doklad
o úhradě** s názvy souborů a odkazem na podsložku. Soubory se počítají do limitu velikosti balíčku.

Úhradu nedokládá originál přijaté faktury, i když je připojený i k platbě. Nemá-li faktura nahrané PDF, je
originálem každý dokument připojený k ní v sekci **Dokumenty**; potvrzení o platbě proto připojte jen k platbě.
U ostatní pohledávky a závazku nedokládá úhradu dokument připojený k položce samotné; ostatní soubory
u téže platby ji dokládají dál. Dokumenty připojené k položce vyžadují i právo číst ostatní pohledávky a závazky.
Na vynechaný soubor upozorní poznámka na listu **Úhrady**. PDF výpisu z banky ani vyúčtování
GoPay se nepřikládá nikdy, protože obsahuje i jiné pohyby. Soubory k bankovnímu pohybu vyžadují oprávnění k bance, k pokladnímu
dokladu k pokladně a soubory ze sekce **Dokumenty** také oprávnění k dokumentům.

Úhrada zápočtem dobropisu a úhrada mimo evidenci vlastní soubor nemají. Doklad s takovou úhradou proto
zůstává se **Souhrnem z evidované úhrady**, i když k jeho ostatním úhradám soubory jsou.

> [!TIP]
> Potvrzení o platbě připojte k bankovnímu pohybu. Zůstane u něj, i když se zaúčtování pohybu zruší
> a provede znovu. Příloha zápisu zůstává u zrušeného zápisu.

**Záloha odečtená v zaúčtování.** Odečítá-li zápis faktury zálohu na účtu poskytnutých záloh (314,
u majetku a zásob 051, 052, 053, 151, 152 a 153), musí k ní MyÚčto znát zálohovou fakturu a její úhradu. Platí to
hlavně pro faktury převzaté z jiného účetního programu: hodnotí se podle úhrad zálohové faktury, kterou
k nim převod přiřadil. Stačí, že úhrady zálohy kryjí odečtenou částku. Zaplacená
celá musí být záloha tehdy, když MyÚčto odečtenou částku nezná: hlavně u plátce DPH a faktury s daní,
ke které chybí daňový doklad k platbě, protože na účtu záloh je pak jen základ, a u zálohy v cizí měně,
když je odečtená částka známá jen v korunách. Čerpá-li zálohu víc faktur,
posuzuje se jejich odpočet dohromady a výsledek mají stejný. Co z odpočtu opravný doklad ve svém zápisu
na účet záloh vrátil, se od součtu odečte. Žádný jednotlivý odpočet přitom nesmí být vyšší
než součet plateb odeslaných na zálohu (vratky od dodavatele ho nesnižují). Přiřadil-li převod nebo saldokonto
jako zálohu dobropis, sám zaplacení zálohy nedokládá. U dobropisu k jiné faktuře se hodnotí zálohy, které ta faktura
odečetla. MyÚčto je musí znát všechny, a vrátil-li dobropis jen část odpočtu, smí být záloha jediná. Dobropis k téže faktuře, která jinou zálohu nemá, stačí celý vrácený nebo započtený. Odpočet do výše úhrad přiřazené zálohy se bere jako doložený,
i když faktura uvádí nižší částku, protože záloha mohla být doplacená až po přiřazení. U faktury v cizí měně, která
částku zálohy nese, se zápis porovnává jen přibližně, protože banka platí vlastním kurzem.

- *Záloha bez vazby na zálohovou fakturu* nebo *Část zálohy bez vazby…* - faktura odečítá víc, než
  kolik je z přiřazených záloh známo. Korunovou zálohu z účtu 314, která v evidenci je, přiřaďte
  v saldokontu přes **Vyrovnat**. U zálohy, která v evidenci není (například je z roku před převodem),
  je v cizí měně nebo je vedená na jiném účtu, zůstane *Chybí podklad* a její úhradu doložte mimo balíček.
- *Úhrada zálohy není v MyÚčtu evidovaná* - zálohová faktura je označená jako uhrazená, ale žádnou
  úhradu nemá.
- *Záloha uhrazena; na faktuře uhrazeno x z y* - chybí doplatit jen zbytek na faktuře.
- *Odpočet zálohy zápis nedokládá* - převzatá faktura odečítá v hlavičce víc zálohy, než dokládá její
  převzatý zápis, nebo z něj výše odpočtu nejde poznat. Částku k úhradě ověřte v detailu faktury podle dokladů.
  Stejně vyjde i vlastní doklad, na kterém v deníku zbývá větší závazek než částka k úhradě: záloha přiřazená nebo
  zaplacená až po zaúčtování, kterou se do zápisu nepodařilo doplnit, a účtenka se zálohou ze starších dat. Zaúčtování faktury stornujte a zaúčtujte ji
  znovu, u účtenky, u zálohy uhrazené zápočtem nebo v uzavřeném období vyrovnejte zálohu ručním zápisem přiřazeným dokladu v saldokontu.
  Není-li zaúčtovaná sama úhrada zálohy, zaúčtujte nejdřív ji.
  Ručně zadanou zálohu balíček uzná, jen když s ní částka k úhradě odpovídá závazku v převzatém zápisu.

U stornovaného dokladu, dokladu bez částky k úhradě a řádku, který je sám platbou (bankovní pohyb,
pokladní doklad, platba kartou, výplata mezd, pohyb GoPay), zůstává **Doložení úhrady** prázdné.

List **Úhrady** má řádek na každou úhradu: způsob, datum, částku započtenou na doklad v měně dokladu,
u banky a pokladny i částku pohybu, díl pro doklad a měnu pohybu, plátce, příjemce, účet protistrany,
variabilní symbol, zprávu, číslo výpisu, pokladního dokladu nebo dohody a poznámku (například
*nezaúčtováno*, nebo *pohyb nedostupný*, když výpis s pohybem není
přiřazený této firmě). Částky se nepřepočítávají, vratky jsou záporně; u ostatní pohledávky
je kladná přijatá platba. U ostatní položky je započtená částka jistina, úrok a poplatky uvede poznámka a díl
pohybu je obsahuje. Hradí-li korunový pohyb víc položek v cizí měně, zůstane díl prázdný, protože ho evidence
nenese. Plátce a příjemce se berou z pohybu,
ne z faktury; co banka neuvedla, zůstane prázdné. Jméno na pokladním dokladu se při úhradě
předvyplňuje dodavatelem, jeho shoda s fakturou proto sama nic nedokládá. Platí-li jeden pohyb víc
dokladů, uvidíte u každého jen jeho díl a zpráva pohybu se vynechá. Úhrady zálohové faktury jsou
u konečné faktury a u daňového dokladu k platbě ve sloupci **Úhrada zálohy** v plné výši, i když
zálohu čerpá víc faktur. Doklad vybraný jen zčásti (rozpad na dimenze) má úhrady také v plné výši.

Účtenka placená kartou je do spárování s výpisem označená jako uhrazená bez úhrady, a má proto
*Chybí podklad*; po spárování se to v dalším balíčku samo změní. Totéž platí pro doklad vyrovnaný jen
interním zápisem v deníku: takové vyrovnání list Úhrady neuvádí.

Úhrady přijatých dokladů vidíte s právem číst přijaté faktury. Plátce, příjemce, účet, variabilní
symbol, zprávu a částku pohybu navíc jen s právem k bance, protistranu a částku pokladního dokladu
s právem k pokladně; jinak je v buňce text *bez oprávnění*.

Do balíčku jdou jen soubory, ke kterým máte přístup v okamžiku spuštění: originály přijatých
a vydaných faktur a přílohy vydaných faktur podle práv k fakturám a dokumenty podle jejich viditelnosti (soukromý
dokument jiného uživatele, který v Dokumentech nevidíte, v balíčku není a soupiska jeho existenci
neprozradí; správce s přístupem ke všem dokumentům firmy ho v balíčku má). Stejně se chovají
dokumenty mzdové evidence (například protokoly ČSSZ nebo písemnosti k exekucím): v balíčku jsou
jen tehdy, když je díky mzdovým oprávněním vidíte v Dokumentech. Řádek bez přístupu
v soupisce zůstane, jen bez souborů. Ke každému dokumentu jdou do složky všechny jeho soubory
(hlavní soubor, přílohy i odpojený podpis) beze změny. Balíček se skládá na pozadí; dialog můžete zavřít a po opětovném otevření ho najdete
v seznamu s obdobím, rozsahem účtů a poznámkou, zda použil další filtry nebo účetní doklady.
Doklady se vybírají podle filtru až při skládání, takže doklad zaúčtovaný nebo změněný mezi
spuštěním a složením se do balíčku promítne a počet řádků se může od počtu při spuštění lišit.
Najednou můžete mít rozpracovaný jeden balíček (ve všech firmách dohromady), který lze zrušit,
a v každé firmě uchovávat nejvýš 10 balíčků; další připravíte po smazání staršího. Balíček vidí a stáhne jen ten,
kdo ho spustil, a při stažení se přístupy ověří znovu: pokud se od přípravy změnila vaše oprávnění,
aplikace stažení odmítne a balíček je potřeba připravit znovu. Hotový balíček zachycuje soubory
v okamžiku přípravy: dokument smazaný nebo skrytý později v něm zůstává, dokud balíček nesmažete.
Hotový balíček je ke stažení 7 dní,
pak ho noční úklid smaže; smazat ho můžete i sami ikonou koše (po potvrzení). Balíček je omezený
na **1 000 dokladů** a **500 MB** včetně vygenerovaných účetních dokladů. Sloučené PDF, které se do limitu nevejde, se vynechá a balíček vznikne bez něj.

#### 52.14.3.5 Rozklik na detail zápisu

Klikem na řádek se zápis rozbalí a zobrazí:

- tabulku **řádků zápisu** - účet (kód + název z osnovy), středisko, částka na straně
  **MD** nebo **Dal**; u cizoměnových řádků i částka v původní měně pod částkou v CZK
  (viz [§ 52.14.6](#52146-multi-menove-radky-zapisu)),
- součtový řádek **Celkem**,
- **popis zápisu** s možností úpravy a **přílohy** dokladu (viz
  [§ 52.14.7](#52147-popis-prilohy-a-poznamky)),
- samostatné **poznámky**, které lze připnout, upravit a zachovat s autorem,
- panel **Související dokumenty** pro vazby na dokumentový archiv,
- datum **vytvoření** zápisu,
- panel **Proč se to stalo** u automatizovaných zápisů - ukáže zdroj rozhodnutí (například
  shodu platby nebo pravidlo), režim automatického zpracování a dostupné auditní údaje,
- tlačítko **Kopírovat jako nový** - otevře formulář **Ruční účetní zápis** s předvyplněnými
  stejnými řádky (účet, strana, částka) a **dnešním datem**; hodí se pro doklady, které se
  opakují bez šablony (jednorázová varianta oproti šablonám, viz [§ 52.14.5](#52145-rucni-zapis)),
- tlačítko **Stornovat** (u aktivního zaúčtovaného zápisu), nebo odkaz na **stornující
  zápis** (u již stornovaného),
- tlačítko **Smazat zápis i storno** (u stornovaného zápisu v otevřeném období) - viz
  [§ 52.14.9.4](#521494-smazani-cele-storno-dvojice).

Zápisy, které už byly stornovány, mají v seznamu badge **Stornováno** a jsou vizuálně
ztlumené (nižší kontrast řádku).

### 52.14.4 Koncept vs. zaúčtovaný zápis

Zápis může být ve dvou stavech:

- **Koncept** (datum zaúčtování prázdné) - zápis existuje, ale nebyl finálně zaúčtován,
- **Zaúčtováno** (datum zaúčtování vyplněné) - zápis je platný a započítává se do hlavní
  knihy, obratové předvahy i výkazů (tam na koncepty upozorňuje hláška „V rozsahu je
  N nezaúčtovaných konceptů - nejsou zahrnuty").

Rozlišení najdete v badge sloupce **Stav** i ve filtru **Stav**. Koncept se u
přepisovatelných dokladů (viz idempotence v [§ 52.14.2.1](#521421-idempotence-proc-doklad-nejde-zauctovat-dvakrat))
při opravě zdrojového dokladu jednoduše přepíše - storno dává smysl **jen u zaúčtovaného**
zápisu (koncept se opraví/nahradí přímo, ne protizápisem).

### 52.14.5 Ruční zápis

Tlačítkem **„Ruční zápis"** na hlavní stránce deníku (jen role s právem zápisu - účetní/
administrátor) otevřete formulář **Ruční účetní zápis** (`/accounting/journal/new`).

#### 52.14.5.1 Hlavička

- **Datum zápisu** - povinné, datum účetního případu v **otevřeném** účetním období.
  Chybějící období se při účtování může automaticky založit, pokud datum odpovídá
  hranicím vedení podvojného účetnictví a nevznikne překryv; jinak je nutná oprava
  období nebo data. Uzavřené období zaúčtování vždy blokuje,
- **Číslo dokladu** - volitelné; necháte-li prázdné a firma má na stránce
  [Účetní období](72_Uzaverka.md) zapnutou volbu **„Automatická čísla dokladů ručních
  zápisů (řada ID)"**, systém číslo přidělí automaticky z číselné řady vedené pro ruční
  zápisy (spravuje se v `Nástroje → Účetní nastavení`, záložka **Číselné řady**),
- **Popis** - volitelný text zápisu (max. 255 znaků).

#### 52.14.5.2 Řádky zápisu

Tabulka řádků, kde ke každému přidáte:

- **Kód účtu** - textové pole s **našeptávačem** (datalist) nad aktivními účty firemní
  osnovy; při rozpoznaném kódu se pod polem zobrazí název účtu, při nerozpoznaném
  hláška „Účet není v osnově",
- **Stranu** - **MD** nebo **Dal**,
- **Částku** - kladné číslo, na 2 desetinná místa (vždy v účetní měně CZK - ruční zápis
  přes formulář **nepodporuje** zadání cizí měny/kurzu na řádku, na rozdíl od
  automatických zápisů z cizoměnových faktur, viz [§ 52.14.6](#52146-multi-menove-radky-zapisu)),
- **Červené storno** - částka zůstává v poli kladná, ale zápis ji odečte na
  zvolené původní straně MD nebo Dal. V deníku a výkazech se zobrazuje záporně.
  Běžné storno na opačnou stranu funguje samostatně; stejný zůstatek neznamená
  stejný obrat. Kopírování i přeúčtování zápisu zachová příznak červeného storna.
  Při rozúčtování čistě červeného zápisu nový řádek převezme stejné znaménko.
  Opis účtu, otevřené položky a jejich exporty zobrazují záporný účetní účinek
  na původní straně. Takový zápis zatím nelze uložit jako šablonu.
- **Středisko** - volitelné analytické členění. Pole našeptává aktivní položky z firemního
  číselníku **Nástroje → Účetní nastavení**, záložka **Střediska**, ale kvůli kompatibilitě historických zápisů lze
  ponechat i vlastní volný text.

Tlačítkem **„+ Přidat řádek"** přidáte další řádek, křížkem u řádku ho odeberete (musí
zůstat aspoň jeden). Do nabídky účtů se dostanou jen **aktivní** účty (syntetika i
analytika), neaktivní se v novém zápisu nenabízí.

#### 52.14.5.3 Kontrola vyrovnanosti

Pod tabulkou řádků systém průběžně počítá součty **MD** a **Dal** a zobrazuje badge:

- **„Vyrovnáno"** (zeleně) - Σ MD = Σ Dal a součet je kladný,
- **„Rozdíl X"** (žlutě) - zápis není vyrovnaný, X je rozdíl MD − Dal.

Tlačítko **„Zaúčtovat"** je aktivní až když je zápis vyrovnaný **a** žádný řádek nemá
prázdný účet nebo nekladnou částku. Stejnou podmínku (**Σ MD = Σ Dal**, kontrolovanou
na zaokrouhlených částkách **v haléřích**, tedy přesně na tom, co se skutečně uloží,
nikoli přes nepřesné porovnání desetinných čísel) vynucuje i backend - ruční obejití
kontroly na frontendu tedy nic nezmůže, server nevyrovnaný zápis vždy odmítne.

Po úspěšném uložení se zápis rovnou zaúčtuje (doplní se datum zaúčtování) a přesměruje vás zpět
do seznamu deníku.

#### 52.14.5.4 Nejčastější chybové hlášky při ukládání

Kromě nevyrovnanosti může uložení ručního zápisu odmítnout i z dalších důvodů -
všechny hlídá server bez ohledu na to, co propustí formulář:

| Situace | Co uvidíte |
|---|---|
| Chybí datum zápisu | „Vyplňte datum" (frontend) / `entry_date musí být datum` (backend) |
| Žádný řádek nemá vyplněný účet nebo částku | „Vyplňte všechny řádky" |
| Součet MD ≠ součet Dal | „Zápis není vyrovnaný" + konkrétní rozdíl |
| Zadaný kód účtu není v účtové osnově firmy | Účet ✱ není v účtové osnově - zkontrolujte kód |
| Období pro datum zápisu nelze automaticky založit | Zkontrolujte datum zahájení účetnictví, účetní kalendář a překryvy období ([§ 72.12.2](72_Uzaverka.md#72122-automaticky-doplnena-obdobi)) |
| Účetní období pro dané datum je uzavřené / uzavírá se | Do uzavřeného období nelze účtovat (§35 ZoÚ) |

#### 52.14.5.5 Příklad: ruční zápis se dvěma řádky

Účetní potřebuje zaúčtovat zálohu na pracovní cestu vyplacenou zaměstnanci z hotovosti
mimo běžný pokladní doklad. Založí ruční zápis takto:

| Datum zápisu | Číslo dokladu | Popis |
|---|---|---|
| 15. 3. 2026 | (necháno prázdné → přidělí se automaticky) | Záloha na pracovní cestu - Novák |

| Účet | Název | Středisko | MD | Dal |
|---|---|---|---:|---:|
| 335 | Pohledávky za zaměstnanci | - | 5 000,00 | |
| 211 | Pokladna | - | | 5 000,00 |
| | **Celkem** | | **5 000,00** | **5 000,00** |

Badge pod tabulkou ukáže **„Vyrovnáno"** (Σ MD = Σ Dal = 5 000 Kč), tlačítko
**„Zaúčtovat"** se odemkne a po odeslání zápis rovnou vznikne jako **Zaúčtováno**.

#### 52.14.5.6 Převod mezi účty (261 - Peníze na cestě)

Vedle tlačítka Zaúčtovat je i tlačítko **„Převod banka ↔ pokladna"**, které otevře
samostatný dialog **Převod mezi účty (261)**. Použijete ho pro přesun peněz mezi dvěma
účty firemní osnovy (typicky mezi bankovními účty, nebo banka/pokladna), kdy odeslání
a přijetí spadá do různých dat - systém vytvoří **dvě nohy** přes účet **261 - Peníze
na cestě** (MD 261 / D zdrojový účet při odeslání, MD cílový účet / D 261 při přijetí),
sdílející číslo dokladu z vlastní číselné řady **PP** (přebírá se ze stejné správy
číselných řad jako řada pro ruční zápisy - viz [Účetní období](72_Uzaverka.md)). Zadáte:

- **Z účtu** / **Na účet** - kódy účtů (musí existovat v osnově a být různé),
- **Částka** - kladná,
- **Datum odeslání** / **Datum přijetí**,
- **Popis** *(volitelné)*.

Po odeslání se obě nohy zaúčtují najednou a dialog se zavře s potvrzením čísel dokladů.

#### 52.14.5.7 Uložit a nový

Tlačítko **„Uložit a nový"** vedle **„Zaúčtovat"** uloží rozepsaný zápis stejně jako
běžné odeslání, ale místo přesměrování do deníku **vyčistí řádky** pro další zápis
(datum a popis zůstávají). Hodí se, když účetní zapisuje víc podobných interních
dokladů za sebou (např. zálohy víc zaměstnancům ve stejný den).

#### 52.14.5.8 Šablony ručních zápisů a mzdový můstek

Ruční zápisy, které se opakují (mzdy z externí mzdovky, splátky leasingu), nemusíte
každý měsíc vyklikávat znovu - uložte si je jako **šablonu**.

**Uložit jako šablonu** - tlačítko vedle **„Zaúčtovat"** (aktivní, jakmile má každý
rozepsaný řádek vyplněný kód účtu). V dialogu zadáte:

- **Název šablony** - povinný,
- **Popis** - volitelný,
- **Pojmenování řádků** - ke každému řádku (účet + strana pro orientaci) volitelný
  název pro čitelnost, např. „Hrubé mzdy", „Sociální pojištění zaměstnavatele" -
  usnadní pozdější napárování CSV importu (viz níže),
- **„Uložit i aktuální částky jako výchozí"** - nezaškrtnuto (výchozí): šablona si
  pamatuje jen kostru (účty, strany, pojmenování) a částky zůstanou při použití
  **prázdné k doplnění** - typické pro mzdy, kde se částka mění každý měsíc. Zaškrtnete
  ji u zápisů s pevnou částkou (např. fixní splátka leasingu).

**Nový ze šablony** - tlačítko v hlavičce formuláře ručního zápisu. Vyberete uloženou
šablonu ze seznamu (nebo ji smažete křížkem, pokud už není potřeba) a tlačítkem
**„Použít šablonu"** se řádky předvyplní do gridu. **Nic není uzamčené** - účet, strana
i částka na každém řádku se dají v gridu běžně přepsat, šablona je jen výchozí bod.
Prázdné částky (typicky mzdy) doplníte ručně, nebo je napárujete z CSV (viz dále).
Datum zápisu se nemění (zůstává dnešek, případně datum, které jste už vyplnili).

Všechny uložené šablony najdete také v **Nástroje → Šablony účtování**, záložka **Šablony zápisů**. Na této záložce
lze šablonu vytvořit, upravit její název, popis i jednotlivé řádky (účet, stranu,
výchozí částku, pojmenování a středisko), smazat ji nebo z ní rovnou založit nový
ruční zápis.

Záložka **Nástroje → Šablony účtování → Šablony pravidel** spravuje firemní katalog pravidel
nabízených přes **Nástroje → Šablony účtování → Pravidla účtování → Ze šablony**.
U šablony lze nastavit český a anglický název, směr, kritéria shody, typ operace,
kontaci, prioritu, pořadí a aktivní stav. Úprava se projeví jen při
budoucím vytvoření pravidla; již existující firemní pravidla zůstávají beze změny.
Použitou šablonu lze deaktivovat, nikoli smazat.

Firemní číselník středisek se spravuje v **Nástroje → Účetní nastavení**, záložka **Střediska**. Při založení se kód
automaticky vytvoří z názvu a před uložením jej lze ručně upravit. Uložený kód je pak
neměnný; upravovat lze název a stav aktivní/neaktivní. Aktivní střediska se nabízejí našeptávačem
v ručním zápisu i v editoru šablon. Středisko, které už je použité, se při odstranění
jen deaktivuje, aby zůstaly historické účetní zápisy čitelné.

Firma vedená v podvojném účetnictví má automaticky k dispozici doporučenou šablonu
**„Mzdy"** (badge „doporučená"), naseedovanou při prvním otevření dialogu **Nový ze
šablony**, s řádky:

| Účet | Strana | Pojmenování |
|---|---|---|
| 521 | MD | Hrubé mzdy |
| 524 | MD | Sociální a zdravotní pojištění za zaměstnavatele |
| 331 | Dal | Závazek vůči zaměstnancům (čistá mzda k výplatě) |
| 336 | Dal | Zúčtování se OSSZ a zdravotními pojišťovnami |
| 342 | Dal | Záloha na daň ze závislé činnosti |

Jde o **mzdový můstek pro externí mzdovku** - šablona drží typický předpis pro
rychlé zaúčtování importované rekapitulace. Vedle něj je k dispozici také obrazovka
**Účetnictví → Mzdová rekapitulace**, která umí z měsíčních vstupů vypočítat náhled
a zaúčtovat předpis. Obě cesty jsou alternativní: tentýž měsíc nezaúčtovávejte jednou
importem a podruhé mzdovou rekapitulací. Mzdový list a jeho podklady popisuje
[Mzdách](64_Mzdy.md).

##### Import rekapitulace z CSV

Po výběru šablony se v dialogu **Nový ze šablony** zobrazí sekce **„Import rekapitulace
z CSV"**. Nahrajete CSV soubor se **dvěma sloupci** (oddělovač `;` nebo `,`, volitelná
hlavička se přeskočí automaticky):

1. **název položky** (musí odpovídat pojmenování řádku šablony, diakritika a velikost
   písmen se ignorují) **nebo kód účtu** (např. `521`),
2. **částka** (podporuje český i anglický formát desetinné čárky/tečky).

Příklad CSV z externí mzdovky:

```csv
Položka;Částka
Hrubé mzdy;185000
524;62790
Závazek vůči zaměstnancům (čistá mzda k výplatě);134800
336;42200
342;27790
```

Tlačítkem **„Nahrát a napárovat"** systém napáruje řádky CSV na řádky šablony a rovnou
je předvyplní do gridu ručního zápisu (žádný zápis se přitom nezapisuje do databáze -
jde jen o náhled/předvyplnění). Položky, které se nepodařilo napárovat (překlep v názvu,
neznámý účet), se ohlásí toastem s počtem - zkontrolujte názvy nebo kódy účtů a doplňte je
ručně. Import je jednorázový - soubor se nikam neukládá, slouží jen k rychlému vyplnění
aktuálního zápisu.

### 52.14.6 Multi-měnové řádky zápisu

Zákon o účetnictví (§4 odst. 12) vyžaduje, aby se pohledávky, závazky, valuty, ceniny
a devizové účty vedly **současně v cizí měně i v korunách**. MyÚčto proto u řádků
deníku (kromě běžné částky v CZK) volitelně ukládá:

- **měnu** řádku (např. EUR, USD) - `NULL`, pokud je řádek v účetní měně (CZK),
- **kurz** k účetní měně, kterým byla částka přepočtena,
- **částku v cizí měně** - tj. původní částku dokladu v jeho měně.

Tyto tři údaje se vyplní **automaticky** jen na saldokontních řádcích (311 - odběratelé,
321 - dodavatelé) vznikajících ze zaúčtování **cizoměnové** vydané nebo přijaté faktury.
Faktura vystavená/přijatá v CZK má vždy kurz 1,0 a tyto sloupce zůstávají prázdné (není
co přeceňovat). **Ruční zápis** cizí měnu na řádku zadat neumožňuje - všechny jeho
částky jsou vždy v CZK.

V rozbaleném detailu zápisu se cizoměnová částka zobrazí jako malý řádek pod částkou
v CZK (viz [§ 52.14.3.5](#521435-rozklik-na-detail-zapisu)), takže u faktury v eurech vidíte
zaokrouhlenou korunovou částku i skutečnou částku v EUR, ze které vznikla.

#### 52.14.6.1 Kurzové přecenění a kurzové rozdíly

K rozvahovému dni (v rámci [uzávěrky](72_Uzaverka.md)) systém přecení otevřené
cizoměnové zůstatky aktuálním kurzem a rozdíl proti účetně vedené hodnotě zaúčtuje jako
samostatný zápis se zdrojem **Kurzové přecenění** - kurzový **zisk** na účet **663**,
kurzová **ztráta** na účet **563** (přesný účet určuje předkontace `fx.gain`/`fx.loss`,
s výchozí hodnotou 663/563, pokud si ji ve firemní osnově nepřenastavíte). Totéž pravidlo
(663 zisk / 563 ztráta) platí i pro přecenění cizoměnových zůstatků na bankovních účtech.

> [!TIP]
> Drobný haléřový rozdíl, který u automaticky zaúčtovaných faktur vznikne jen
> zaokrouhlením (ne kurzem), se nepočítá jako kurzový rozdíl - doúčtuje se na účet
> **648** (ostatní provozní výnos) nebo **548** (ostatní provozní náklad), aby seděla
> podvojnost do posledního haléře.
>
> Toto dorovnání má ale **strop 2 Kč** - když se celková částka dokladu neshoduje se
> základem a DPH spočtenými z položek/DPH evidence o víc než 2 Kč, zaúčtování se
> **odmítne** (s rozpisem obou částek a rozdílu) místo tichého zápisu na 648/548. Nad
> touto hranicí už nejde o zaokrouhlení, ale o skutečný nesoulad dokladu (špatná DPH
> klasifikace položky, ručně přepsaný základ/DPH v rekapitulaci DPH apod.) - je potřeba
> doklad opravit, ne rozdíl zamaskovat jako výnos/náklad. Jde o jinou toleranci než
> 1 Kč dorovnání u spárovaných bankovních plateb (viz [Banka: spárované platby faktur](29_Banka.md#2913131-sparovane-platby-faktur-primy-zapis)) -
> to řeší jen zaokrouhlení mezi součtem alokací a částkou platby, ne shodu hlavičky
> dokladu s DPH evidencí.

> [!TIP]
> Účty **701, 702** a **710**, na které se během roční uzávěrky účtují zápisy se
> zdrojem Uzavření/Otevření knih, mají v účtové osnově vlastní typ **„Závěrkový"**
> (odlišný od Kapitálu) - viz [Účtový rozvrh](66_Ucetni_osnova.md) a
> [Předkontace](73_Ucetni_nastroje.md#735-krok-za-krokem-predkontace).
> Díky tomu je výkazy (rozvaha/VZZ) do vlastního kapitálu firmy nezapočítávají.

### 52.14.7 Popis, přílohy a poznámky

Po rozbalení detailu zápisu jsou pod řádky MD/Dal dvě další sekce.

#### 52.14.7.1 Inline editace popisu

U zápisů se zdrojem **Ruční**, **Uzavření knih** nebo **Otevření knih** (jediné typy,
u kterých popis nespravuje jiný doklad) se u popisu zobrazí ikona **tužky** - kliknutím
otevřete textové pole (max. 255 znaků, Enter uloží, Esc zruší). U ostatních zdrojů
(faktura, banka, pokladna, majetek…) je popis **uzamčen** - text „Popis se edituje na
zdrojovém dokladu" vysvětluje, že popis patří k dokladu samotnému (pokus o editaci na
serveru vždy skončí stejnou chybou, i kdyby se ji frontend nepokusil zabránit). Popis
takového zápisu se skládá z údajů dokladu, viz [§ 52.14.2.2](#521422-jak-vznika-popis-zapisu).

Úprava popisu funguje i na **už zaúčtovaném** zápisu - nejde o obcházení neměnnosti
účetnictví, protože je **auditovaná**: u zaúčtovaného zápisu se navíc zobrazí varování
„Změna zaúčtovaného zápisu je auditována (§35)" a systém uloží before/after hodnotu do
activity logu v téže databázové transakci jako samotnou změnu - nemůže tedy nastat stav,
kdy by se popis změnil, ale záznam o tom v auditní stopě chyběl. Úprava respektuje
otevřenost období (do uzavřeného období nejde zasáhnout) a je zamítnutá i u zápisu,
který je mezitím **stornovaný**.

**Optimistická konkurence.** Formulář si drží interní číslo verze zápisu (číslo verze),
které pošle spolu s uloženým textem. Pokud zápis mezitím upravil (nebo zaúčtoval znovu)
jiný uživatel, server uložení odmítne a v aplikaci se ukáže hláška **„Zápis mezitím
změnil jiný uživatel - načetl jsem aktuální stav, zkuste to prosím znovu."** Aplikace
si zároveň sama načte aktuální stav zápisu (aktuální popis i nové číslo verze) a
předvyplní jím editační pole, takže rozepsaný text se **neztratí** - porovnáte si ho
s tím, co mezitím uložil kolega, a uložení jednoduše zopakujete.

#### 52.14.7.2 Přílohy zápisu

Sekce **Přílohy** umožňuje k ruční nebo jinak vzniklé položce deníku připojit skutečný
doklad (sken, PDF, fotku) - nezávisle na tom, jestli má zdrojový doklad (faktura) své
vlastní přílohy v [Dokumentech](34_Dokumenty.md). Přílohy zápisu se ukládají do
vlastního úložiště, odděleného od dokumentového systému faktur. Rozpoznávají se
formáty **PDF, obrázek (JPG/PNG…), XML, ISDOC, ZFO** - ostatní podporované, ale jinak
nekategorizované typy padnou pod obecné „ostatní". Ovládání:

- tlačítko **„Přidat přílohu"** nebo přetažení souborů do vyznačené zóny (drag & drop,
  **více souborů najednou**; při vícesouborovém nahrání se každý soubor vyhodnotí
  samostatně - jedna vadná příloha v dávce nezastaví nahrání ostatních, u chybné se jen
  zobrazí důvod),
- u každé přílohy vidíte **název souboru**, **popisek** (upravitelný inline ikonou tužky,
  max. 255 znaků, „bez popisku" když není vyplněný), **velikost** a **datum nahrání**,
- ikona **stažení** a (s právem zápisu) **koš** pro smazání.

Nahrávání hlídá dva limity: jeden soubor smí mít max. **20 MiB**, součet velikostí všech
příloh jednoho zápisu smí dosáhnout max. **100 MiB** - po jeho překročení další nahrání
odmítne s hláškou o překročení celkového limitu. Typ souboru se nepozná podle přípony
ani podle toho, co pošle prohlížeč, ale **z obsahu souboru** (magic-byte/finfo detekce);
nebezpečné typy (spustitelné soubory a další zakázané přípony/MIME typy) jsou
blokované bez ohledu na to, jak se soubor jmenuje. Stejný soubor (podle otisku obsahu
- sha256, ne podle názvu) nejde k témuž zápisu nahrát dvakrát - druhý pokus skončí
hláškou o duplicitě („Tato příloha už je u zápisu evidována"), ale bajty na disku se
při první shodě jen sdílí, žádná duplicita dat nevzniká. Smazáním přílohy zmizí záznam
v deníku; samotná data na disku se smažou, jen pokud už je nesdílí jiná (stejný obsah
nahraný vícekrát se ukládá jednou, dokud ho drží alespoň jeden záznam).

Stažení přílohy vždy vynutí uložení souboru na disk (nikdy se neotevře přímo v
prohlížeči) - bezpečnostní opatření proti spuštění škodlivého obsahu z prohlížeče.

> [!TIP]
> Role **jen pro čtení** vidí přílohy i popis zápisu, ale nemůže nic nahrávat, mazat
> ani editovat - tlačítka pro zápis se jí nezobrazí.

#### 52.14.7.3 Poznámky k zápisu

Poznámky jsou oddělené od účetního popisu. Jeden zápis jich může mít více a
každá nese autora a čas vytvoření či poslední úpravy. Text může mít až 5 000
znaků; v detailu se načítá nejvýše 200 živých poznámek. Důležitou poznámku lze
**připnout**, takže zůstane před ostatními. Uživatel s právem zápisu může
poznámku upravit nebo ji odstranit; odstranění je auditovatelné měkké smazání,
nikoli přepis historie účetního zápisu.

Tytéž poznámky jsou vidět a jdou psát i mimo deník: v řádku zaúčtovaného
[bankovního pohybu](29_Banka.md#291313-automaticke-zauctovani-sparovanych-plateb-jen-podvojne-ucetnictvi)
(volba **Poznámka**) a v sekci **Zaúčtování** na detailu vydané i přijaté faktury.
Poznámka má jediné úložiště, u zápisu v deníku.

> [!TIP]
> Poznámka slouží pro pracovní vysvětlení a předání případu kolegovi. Nenahrazuje
> účetní doklad ani přílohu, která tvrzení prokazuje. Role jen pro čtení poznámky
> vidí, ale nemůže je měnit.

#### 52.14.7.4 Vazba na doklad

Interní zápis často *souvisí* s konkrétním dokladem, aniž by byl jeho zaúčtováním -
dohadná položka k faktuře, kurzový rozdíl, přeúčtování, oprava. V rozbaleném detailu
zápisu je proto sekce **Vazba na doklad**: tlačítkem **Navázat doklad** otevřete
našeptávač, který hledá napříč vydanými i přijatými fakturami, pokladními doklady
a bankovními pohyby (podle čísla dokladu, variabilního symbolu nebo názvu partnera).
K vazbě lze připsat **poznámku**, proč spolu doklady souvisejí.

Vazbu jde založit i rovnou při zakládání [ručního zápisu](#52145-rucni-zapis) - sekce
Vazba na doklad je i ve formuláři nového zápisu a uloží se jedním krokem se zápisem.
Při akci **Kopírovat jako nový** se vazby zkopírují spolu s řádky.

Co vazba **není**: doklad se jí nezaúčtuje. Zápis zůstává ručním zápisem, doklad si
dál vede vlastní zaúčtování a nemění se ani to, které doklady systém považuje za
nezaúčtované. Vazba je obousměrná: navázaný doklad se objeví v panelu **Souvisí**
u zápisu i naopak, včetně prokliku na doklad a na jeho zaúčtování.

**Vazba ale mění saldo dokladu.** Pokud ruční zápis pohne saldokontním účtem dokladu
(311, 321 a jejich analytiky) na straně, která saldo snižuje, saldokonto i uzávěrková
kontrola K3 ho počítají jako vyrovnání dokladu: typicky kurzový rozdíl 563/311, odpis
321/648 nebo přeúčtování zbytku. Doklad se tím může stát vyrovnaným a zmizí z otevřených
položek. Vyrovnáním naopak není zápis navázaný na víc dokladů téhož druhu (vazba nenese
rozpad částky, doklady zůstanou k ručnímu posouzení), zápis s rozpadem na doklady (částky
nese rozpad) a zápis, který k dokladu eviduje zápočet (částku nese zápočet). Vazbu na
doklad, jehož saldo zápis měnit nemá, proto zakládejte jen u zápisů mimo jeho
saldokontní účet.

Jeden zápis může být navázaný na víc dokladů a jeden doklad na víc zápisů. Vazbu
zrušíte tlačítkem **Zrušit vazbu**; zápisu ani dokladu se tím nic nestane. Pokud byl
doklad mezitím smazaný, vazba zůstane vypsaná se štítkem *Doklad neexistuje*, ať ji
máte jak uklidit.

### 52.14.8 Historie zápisu

Každý přepis existujícího zápisu (idempotentní re-post popsaný v
[§ 52.14.2.1](#521421-idempotence-proc-doklad-nejde-zauctovat-dvakrat)) i editace popisu
zanechává v databázi **neměnnou historickou verzi** předchozího stavu hlavičky i řádků
zápisu - jde o auditní mechanismus na úrovni databázového serveru (tzv. systémové
verzování), který běží automaticky na pozadí ke každé změně a nejde ho vypnout ani
obejít z aplikace. Slouží jako důkazní materiál pro §35 zákona o účetnictví (dohledatelnost
oprav).

V rozbaleném detailu zápisu, pod přílohami, je sekce **Historie** - kliknutím na ni se
načte a zobrazí **časová osa všech verzí** zápisu, od nejnovější:

- u každé verze vidíte **číslo verze**, badge **„aktuální"** u té poslední, **datum a čas**
  vzniku verze a (pokud se ho podařilo dohledat v auditním logu) i **kdo** ji vytvořil,
- u verze vzniklé přepisem/editací popisu je pod ní čitelný **rozdíl proti předchozí
  verzi**: která hlavičková pole se změnila (např. popis, datum dokladu) formou
  „původní hodnota → nová hodnota", a jednotlivé řádky MD/Dal označené jako **přidané**
  (zeleně), **odebrané** (červeně) nebo **změněné** (s původní i novou částkou/stranou),
- **nejstarší verze** (vznik zápisu) žádný rozdíl nemá - je to výchozí stav.

Zápis, který od svého vzniku nebyl nikdy přepsán ani nezměnil popis, má v historii jen
jednu verzi a sekce zobrazí „Zápis nebyl od vzniku upraven."

> [!TIP]
> Spárování verze s konkrétním uživatelem/akcí v auditním logu je **orientační**
> (odvozené z časové blízkosti obou záznamů v téže databázové transakci), ne přesná
> vazba cizím klíčem - u historických verzí vzniklých mimo standardní zaúčtování/editaci
> popisu (např. na starším datovém stavu) se „kdo" nemusí dohledat.

### 52.14.9 Storno a oprava zaúčtovaného zápisu

Zákon o účetnictví (§35) vyžaduje, aby se do **uzavřeného** účetního období nezasahovalo
a aby oprava zaúčtovaného dokladu byla vždy dohledatelná. MyÚčto to řeší dvěma
mechanismy podle toho, zda je období, kam zápis patří, ještě **otevřené**:

- **Otevřené období - oprava přepisem.** Když opravíte údaje na zdrojovém dokladu
  (u již zaúčtované vydané faktury i administrátorským force-editem), systém **existující zápis
  k dokladu přepíše na místě** (stejné ID zápisu, nové řádky) - historii této změny
  drží auditní stopa na úrovni databáze (viz [§ 52.14.8](#52148-historie-zapisu)),
  takže i po přepisu je dohledatelné, jak zápis vypadal předtím. Přepis odmítne
  zápis, který je **už stornovaný** - ten se opravuje jen novým zápisem.
- **Otevřené období - přímé smazání chybného zápisu.** V detailu podporovaného
  zápisu je vedle storna dostupné tlačítko **„Smazat“**. Bez protizápisu lze odstranit
  ruční zápis, zápis vydané či přijaté faktury, bankovního pohybu, poslední odpis a
  **Zúčtování DPH** (to se nestornuje, jen maže; při dalším podání přiznání nebo ručním
  spuštění v agendě DPH se založí znovu).
  Faktura se atomicky odúčtuje (u přijaté faktury ve stavu **Zaúčtovaná** se pracovní
  stav vrátí na **Přijatá**, platební stav zůstane zachovaný); bankovní pohyb se vrátí
  mezi nezaúčtované položky, takže jej lze zkontovat znovu. Tato možnost není dostupná
  v období, které se uzavírá, je uzavřené či schválené, ani u již stornovaného zápisu
  nebo jeho protizápisu. Smazání se odmítne také, když je řádek zápisu spárovaný
  s jiným zápisem v okruhu otevřených položek (nejdřív ho z okruhu odeberte nebo okruh
  zrušte v opisu účtu na záložce **Otevřené položky - párování**, viz
  [kap. 55.8.5.1](55_Hlavni_kniha.md)) nebo rozepsaný na doklady v saldokontu
  (přiřazení nejdřív zrušte v saldokontu). Zápis v **části účetnictví uzamčené k datu** (typicky po podání
  přiznání k DPH) smazat jde, ale až po potvrzení velkého varování: smazání změní údaje,
  které už mohly být vykázané finančnímu úřadu, a zásah je na odpovědnost účetního
  (zaškrtávací potvrzení). Přehlasovaný zámek se zapíše do auditního logu. Smazání se zaznamená
  do auditního logu a databázová systémová historie uchová předchozí podobu zápisu.
- **Zaúčtovaný zápis, který přepisem opravovat nechcete (nebo nejde) - storno.**
  Tlačítko **„Stornovat"** v detailu zápisu vytvoří **zrcadlový protizápis** - stejné
  účty a částky (včetně cizoměnové stopy, pokud na originále byla), ale s
  **prohozenými stranami MD/Dal** - zaúčtovaný k aktuálnímu datu (do otevřeného
  období). Originál dostane odkaz na stornující zápis (badge **„Stornováno"** a proklik
  na stornující zápis), stornující zápis referuje originál. Zápis lze stornovat jen
  **jednou** - opakované storno hlásí „Zápis už byl stornován" (i kdyby dva požadavky
  na storno odešly současně, druhý vždy prohraje a nevznikne druhý protizápis).
  Storno je možné **jen u zaúčtovaného** zápisu (koncept se řeší jinak, viz
  [§ 52.14.4](#52144-koncept-vs-zauctovany-zapis)) a jen do otevřeného období.
- U zápisu se zdrojem vydaná/přijatá faktura storno navíc **odemyká zdrojový doklad**
  (zruší příznak „Zaúčtováno" na faktuře), pokud k dokladu neexistuje jiný aktivní
  zaúčtovaný zápis - doklad tak můžete opravit a zaúčtovat znovu.
- **Otevřené období - smazání celé storno dvojice.** Když zápis v účetnictví nikdy
  neměl vzniknout, je i po stornu v deníku dvojice, která se jen vzájemně ruší. V otevřeném
  období ji jde odstranit celou - viz [§ 52.14.9.4](#521494-smazani-cele-storno-dvojice).
- **Přeúčtování z dokladu.** Všechny tři cesty výš (přepis, storno, odmítnutí) má pod
  jedním tlačítkem i doklad sám - viz [§ 52.14.9.2](#521492-preuctovani-z-dokladu-sekce-zauctovani).

#### 52.14.9.1 Automatické storno při smazání nebo interním stornu dokladu

Storno popsané výše spouštíte ručně tlačítkem v deníku. Když ale **smažete** nebo
**interně stornujete** zaúčtovanou vydanou či přijatou fakturu přímo v [Fakturách](14_Faktury.md)
/ [Přijatých fakturách](23_Prijate_faktury.md), stejný mechanismus (protizápis s
prohozenými stranami) se spustí **automaticky**, ve stejné transakci jako
smazání/storno dokladu - deník tak nikdy nezůstane se zápisem k dokladu, který
už neexistuje nebo je zrušený.

Při smazání rodičovské faktury se nejdřív stornují a odpojí také aktivní zápisy
všech navázaných dokladů, které databáze smaže společně s ní (dobropisy a daňové
doklady k přijaté platbě). Selhání storna jediného potomka zastaví celé smazání.

- Protizápis dostane popis **„Storno zápisu při smazání dokladu"** (u smazání)
  nebo **„Storno zápisu při stornu dokladu"** (u interního storna), číslo
  dokladu **„STORNO {původní číslo}"**, a zaúčtuje se **do stejného období jako
  originál** - na rozdíl od ručního storna v deníku (to jde vždy do aktuálního
  otevřeného data).
- Právě proto, že se protizápis snaží zaúčtovat do období originálu: pokud je
  to období **uzavřené**, celá operace (smazání i storno dokladu) skončí chybou
  a **nic se neuloží** - ani doklad, ani zápis se nezmění. Aplikace to nahlásí
  srozumitelně, např. *„Fakturu nelze smazat - má zaúčtovaný zápis, který nelze
  stornovat (Období storna je „closed" - storno nelze zaúčtovat.). Nejdřív
  vyřešte zaúčtování v deníku."* (analogicky pro storno a pro přijaté faktury).
  Řešení je stejné jako jinde v této kapitole - období napřed znovu otevřít
  přes [Uzávěrku](72_Uzaverka.md), nebo doklad neuzavíráte, ale opravíte
  přeúčtováním.
- Při **smazání** se navíc na zdrojovém dokladu zruší vazba na zápis
  (`source_id`), protože samotný doklad za okamžik zmizí - v deníku po něm
  zůstane jen dvojice originál + stornující zápis jako auditní stopa.

> [!WARNING]
> Storno do **uzavřeného** účetního období nejde provést - systém vrátí chybu, že
> období je uzavřené. Opravu položek z minulého (uzavřeného) roku řeší jiný postup přes
> [Uzávěrku](72_Uzaverka.md) (znovuotevření knih do schválení závěrky), ne přímé storno
> v deníku.

> [!TIP]
> **Force-edit zaúčtovaného dokladu v uzavřeném období (admin).** Administrátor smí
> výjimečně upravit i fakturu nebo přijatou fakturu, která je zaúčtovaná a spadá do už
> uzavřeného období (parametr `?force=1` v detailu dokladu - viz
> [Faktury](14_Faktury.md) / [Přijaté faktury](23_Prijate_faktury.md)). Taková úprava
> vždy vyžaduje **explicitní volbu**, co se má stát se zápisem v deníku - bez
> zvolení jedné z nich se úprava vůbec neuloží:
>
> - **Přeúčtovat** - původní zápis se stornuje (protizápis k dnešnímu, otevřenému datu)
>   a doklad se rovnou zaúčtuje znovu podle opravených údajů, takže deník zůstane
>   konzistentní s dokladem.
> - **Jen poznámky** - povolí uložit jen neúčetní pole (interní poznámku apod.).
>   Jakoukoli změnu částky, DPH nebo kurzu (u cizoměnového dokladu i směnného kurzu)
>   doklad v tomto režimu odmítne - rozhodila by už zaúčtovaný zápis, aniž by se
>   promítla do deníku.
>
> V otevřeném období force-edit účetních polí automaticky přepíše existující zápis
> podle opraveného dokladu; samostatná volba režimu se nevyžaduje.

#### 52.14.9.2 Přeúčtování z dokladu (sekce Zaúčtování)

Storno a přepis z předchozích odstavců se dají spustit i z dokladu samotného, aniž
byste se museli přepínat do deníku. Sekce **Zaúčtování** má u každého živého zápisu
vedle odkazu **Otevřít v deníku** tlačítko **Přeúčtovat** (admin/účetní). Najdete ji na:

- detailu [vydané faktury](14_Faktury.md),
- detailu [přijaté faktury](23_Prijate_faktury.md),
- u zaúčtovaného [bankovního pohybu](30_Bankovni_ucty.md) (tam je tlačítko v řádku
  pohybu vedle **Zrušit zaúčtování**),
- v účetním deníku v rozbaleném zápisu kteréhokoli z těchto dokladů, vedle **Stornovat**.

Dialog ukáže **řádky zápisu, který v deníku opravdu je**, a nechá je změnit, smazat
i doplnit. U převzaté skupiny zobrazí všechny její členy a předvyplní jejich
stávající řádky; potvrzení stornuje celou původní skupinu a zapíše nový předpis,
i když skupina obsahuje jen jediný zápis. Zápis musí zůstat vyrovnaný (Σ MD = Σ Dal).
U běžného zápisu rozhoduje o způsobu přeúčtování stav účetního období. Pro interní
a pokladní doklady platí podmínky v [§ 52.14.15.4](#5214154-preuctovani-storno-smazani-a-vazba-na-denik)
a [§ 32.11.6](32_Pokladna.md#32116-preuctovani-a-storno-dokladu).

| Stav období | Co se stane |
|---|---|
| otevřené a nezamčené | původní zápis se **přepíše** - staré řádky se smažou a zapíšou se nové; číslo i datum zápisu zůstávají |
| otevřený rok, datum pod [zámkem k datu](#521410-zamek-uctovani-k-datu), oprava jen přesouvá částky mezi účty téže třídy | původní zápis se **přepíše na místě** k původnímu datu, bez storna (podmínky viz níž) |
| uzavřené, nebo datum spadá pod zámek a oprava mění víc než účty | původní zápis se **nemaže**: vznikne **storno** (protizápis) a oprava se zapíše jako nový zápis. Obojí zůstane v deníku kvůli auditu (§ 35 ZoÚ) |
| zápis už někdo stornoval | protizápis se nedělá znovu, jen se zapíše opravený zápis k témuž datu |
| do žádného otevřeného data se zapsat nedá | operace se **odmítne** s vysvětlením (zámek zasahuje i dnešek, nebo pro dnešek není otevřené období) |

Když do původního data zapsat nejde, storno i oprava padnou na nejbližší otevřené
datum - dialog to napíše a **vyžádá si potvrzení**. Datum se nikdy neposune samo.

Dole v dialogu jsou **Poznámky** zápisu, tytéž jako v deníku a u bankovního pohybu.
Přidání i úprava poznámky se ukládá nezávisle na přeúčtování, takže jde vždy, i v
uzavřeném roce, kde je přeúčtování zablokované. Když změníte jen poznámku (kontace
a popis zůstanou), hlavní tlačítko se přepne na **Uložit poznámku** a zápis
nepřeúčtuje. Když přeúčtování vytvoří storno a nový zápis, živé poznámky se
zkopírují na nový zápis; stornovaný si je nechá.

**Přeúčtování v zamčeném datu bez storna.** Zámek k datu se posouvá s podaným
přiznáním k DPH, chrání tedy DPH, ne kontaci nákladu. Dokud rok není v uzávěrce, zápis
v zamčeném datu se přepíše na místě, pokud oprava splní všechny podmínky:

- nemění se žádný účet daní (34x, tedy ani DPH),
- nemění se částka peněz, pohledávek a závazků (účty třídy 2 a skupin 31–33, 35–37);
  přesun mezi nimi, třeba 321 → 325, projde,
- je-li za rok už podané přiznání k dani z příjmů, navíc: všechny měněné účty patří
  do stejné účtové třídy (typicky náklad 511 → 518.100), takže se nemění výsledek,
  a nemění se daňová uznatelnost (přesun na nedaňovou analytiku .990 jde stornem).

Porovnává se čistý pohyb (MD − Dal) na každém účtu, ne součty stran. Když se tedy
sleva zaúčtovaná zvlášť na straně Dal 518 rozpustí do ceny zboží na 501, součet stran
zápisu se zmenší, ale DPH, závazek ani výsledek se nemění a zápis se přepíše na místě.

Dokud přiznání k dani z příjmů podané není, projde tedy i přesun mezi třídami, například
dodatečně doplněné časové rozlišení 518 → 381 při opravě přijaté faktury.

Dialog to rozhodne už při úpravě řádků (ptá se serveru stejnou kontrolou, jakou pak
projde uložení). Buď napíše, že se zápis přepíše na místě k původnímu datu, nebo řekne,
proč to nejde (mění se DPH, saldokontní účet, po podání DPPO výsledek nebo uznatelnost),
a teprve pak si vyžádá potvrzení posunu data.
Kontrolu dělá server ještě jednou těsně před zápisem. Když oprava podmínky nesplní,
postupuje se stornem a novým zápisem jako v tabulce výše. U vydané i přijaté faktury
se nový účet výnosu nebo nákladu zapíše i na položky dokladu, které na původní účet
vedly (i když ho měly z druhu výdaje, produktu nebo předkontace), pokud se celá částka
přesunula z jednoho účtu na jiný. Jinak by ho další úprava dokladu vrátila zpět.

Přeúčtování se týká jen **kontace**. DPH se jím nemění: evidence DPH se počítá z řádků
dokladu, takže daňový režim se opravuje editací dokladu, ne kontace.

U **bankovního pohybu** platí navíc totéž, co u ručního zaúčtování z fronty: pohyb na
účtu 221 musí sedět na částku z výpisu a bankovní noha se sama doplní na analytiku
vlastního účtu výpisu. Přeúčtování se tím liší od **Zrušit zaúčtování** - to pohyb
vrátí nezaúčtovaný do fronty a v zamčeném ani uzavřeném období ho provést nelze,
kdežto přeúčtovat pohyb jde i tam (storno + nový zápis).

#### 52.14.9.3 Podle čeho se účtovalo

Sekce **Zaúčtování** kromě samotné kontace říká i to, **z jaké šablony vznikla** - a
dovolí ji rovnou opravit. Vrstvy popisuje
[§ 50.10.2.1](50_Pruvodce_ucetniho.md#501021-ctyri-vrstvy-ktere-urcuji-kontaci); tady je,
co se u kterého dokladu ukáže:

| Doklad | Co určilo kontaci | Kam vede tlačítko |
|---|---|---|
| vydaná faktura | **předkontace** podle klíče výnosu na hlavičce (výchozí `invoice.services.issued`) | Nástroje → Účetní nastavení → Předkontace, rovnou na ten jeden klíč |
| přijatá faktura | **nákladové pravidlo** vybralo druh nákladu, **předkontace** k tomu druhu určila účty | pravidlo: Šablony účtování → Pravidla nákladů (dialog přímo na detailu); předkontace: Nástroje → Účetní nastavení → Předkontace |
| bankovní pohyb | **pravidlo účtování**, vestavěné rozpoznání, naučená kontace, nebo u spárované platby předkontace `payment.*` | pravidlo: Nástroje → Šablony účtování → Pravidla účtování; předkontace: Účetní nastavení → Předkontace |

U předkontace je vidět i to, jestli platí **firemní nastavení**, nebo systémový
výchozí stav, a jaké účty MD/Dal drží.

Systém si nikde nepamatuje „tenhle zápis vyrobila předkontace X" - odvozuje ji z
**dnešního** nastavení dokladu. Proto k ní přidává i kontrolu, jestli se její účty
v zápisu opravdu objevily:

- **„v zápisu se nepoužila"** - kontace vznikla jinak (ruční zápis, jiné nastavení
  v době účtování). Oprava předkontace se pak projeví až u příštího zaúčtování.
- **„Ručně přeúčtováno {datum} ({uživatel})"** - za účty stojí účetní, ne šablona.
- **„Zdroj kontace nelze určit"** - ruční zápis nebo doklad z doby před evidencí
  původu. Nepředstírá se šablona, která se nepoužila.

#### 52.14.9.4 Smazání celé storno dvojice

Storno je správná cesta, jak zrušit účinek zápisu - v deníku po něm ale navždy zůstane
dvojice, která se vzájemně ruší. Když šlo o zápis, který v účetnictví **nikdy neměl
vzniknout** (duplicitní bankovní pohyb po přepojení konektoru, omylem zaúčtovaný doklad),
je ta dvojice jen šum: nic nedokládá a v deníku i v opisu účtu jen překáží.

V rozbaleném detailu stornovaného zápisu je proto v otevřeném období tlačítko
**Smazat zápis i storno**. Odstraní obě strany najednou - původní zápis i jeho protizápis.

**Na číslech se tím nic nemění.** Obě strany dvojice se ruší, takže žádný zůstatek,
obratová předvaha ani výkaz nevypadají po smazání jinak. Mizí jen dva řádky deníku, které
se vzájemně vynulovaly.

Smazání se odmítne, když:

- je některá strana dvojice v období, které **není otevřené** (uzavírá se, je uzavřené
  nebo schválené),
- na dvojici **navazuje další storno** (storno storna) - řetěz se rozplétá odzadu, od
  posledního protizápisu,
- se zdroj zápisu ruší **vlastním workflow** (mzdy, odpisy, reklasifikace),
- je řádek některé strany **spárovaný s jiným zápisem** v okruhu otevřených položek
  nebo **rozepsaný na doklady v saldokontu**. Okruh, ve kterém je jen původní zápis se
  svým stornem, smazání nebrání a zmizí s dvojicí.

Spadá-li datum některé strany do **uzamčené části účetnictví**
(viz [§ 52.14.10](#521410-zamek-uctovani-k-datu)), smazání se provede až po potvrzení varování
o zásahu do uzamčeného období, stejně jako u jednoho zápisu. Stejně jde smazat i dvojici
stornovaného **Zúčtování DPH**.

Bankovní pohyb, ze kterého zápis vznikl, se smazáním vrátí mezi nezaúčtované položky,
takže jej lze zkontovat znovu; u faktury se zruší příznak „Zaúčtováno". Smazání se
zaznamená do auditního logu včetně zrušených řádků obou zápisů.

> [!TIP]
> Tohle není cesta, jak z účetnictví odklidit nepohodlný doklad. Je to úklid po chybě,
> která se stala a hned se napravila stornem, a jde jen tam, kde se ještě nic nevykázalo.
> Jakmile je období uzavřené nebo datum uzamčené, dvojice v deníku zůstává.

### 52.14.10 Zámek účtování k datu

Kromě uzavření **celého** účetního období (viz [Uzávěrka](72_Uzaverka.md)) existuje i
jemnější, měkký **zámek účtování k datu** platný napříč všemi obdobími firmy -
zámek. Řídí, do kterého data (včetně) už nejde nově zaúčtovat, přeúčtovat ani
stornovat žádný doklad, i když samotné účetní období je pořád formálně **otevřené**.

**K čemu slouží.** Jakmile jednou podáte přiznání k DPH za leden, nechcete, aby šlo o pár
měsíců později omylem zaúčtovat další doklad zpátky do ledna a rozhodit tak už podané
přiznání. Zámek k datu je jemnější než uzavření celého roku - běžný provoz v aktuálních
měsících funguje beze změny, chráněná je jen minulost před zamčeným datem.

**Posun po podání.** Vygenerování ani stažení přiznání k DPH nebo kontrolního hlášení
(viz [Výkazy DPH](41_Vykazy_DPH.md)) samo zámek neposouvá. Backend jej posune až při
explicitním označení validního snapshotu za skončené období jako **odeslaného**, a to
jen **dopředu** (nikdy ho automaticky nezmenší). V Archivu podání tuto akci
spustíte tlačítkem **Označit jako podané**; zámek lze alternativně nastavit ručně
(viz níže).

**Co uvidíte.** Pokus o zaúčtování, přeúčtování nebo storno dokladu s datem v zamčeném
rozsahu skončí chybou, že datum je zamčené. Storno zaúčtovaného zápisu, jehož datum už
je zamčené, samo o sobě projde, ale protizápis se automaticky zaúčtuje k dnešnímu
(otevřenému) datu, ne k datu originálu.

**Zápis bez vlivu na DPH projde i do zamčeného data.** Zamklo-li datum podané DPH, ruční zápis
i interní doklad se do něj zaúčtuje, pokud nemá žádný účet daní (34x). Patří sem například převod
odměny společníka 331 → 365 nebo odpis drobného přeplatku. Stejně projde oprava data úroku podle
bankovního výpisu. Zámek přitom zůstane, kde je. Neplatí to, když:

- účetní období je v uzávěrce nebo uzavřené,
- zámek jste nastavili ručně k datu, které s podaným DPH nesouvisí,
- za rok je podané přiznání k dani z příjmů a zápis mění náklady nebo výnosy.

**Ruční nastavení a posun.** Zámek nastavuje, posouvá dopředu i vrací zpátky
uživatel s právem **„Spravovat období"** nebo interní role s právem **„Posunout zámek účtování
k datu"**, které správce přidělí v editoru rolí třeba roli hlavní účetní. Slouží k tomu
stránka [**Účetnictví → Měsíční kontrola**](62_Mesicni_kontrola.md), tlačítko
„Uzamknout k datu", vždy s povinným písemným zdůvodněním; změna se
zaznamená do auditní stopy (hodnota před/po + důvod). Stejná akce je dostupná i přes API
(`PUT /api/accounting/period-lock`).

Role, která má jen právo posunout zámek, ho nevrátí zpátky přes **podané období DPH**
(přiznání, kontrolní hlášení nebo OSS ve stavu podáno) ani přes **uzavřené účetní
období**; to vyžaduje správu období nebo oprávnění správce firmy a relaci
přihlášenou v aplikaci. Ani token s plným zápisem tuto ochranu nepřebije.
Podané se opravuje opravným zápisem do otevřeného
data. Zámek platí stejně pro složený i jednoduchý zápis (dvojice).

### 52.14.11 Kontrola integrity deníku (noční job)

Kromě zámků a auditní stopy má aplikace i **pasivní diagnostiku** - jednou denně
(**02:30**) proběhne CLI cron `cron-journal-integrity-check`, který u každé
firmy v režimu **podvojné účetnictví** (daňová evidence se přeskakuje - deník
tam neexistuje) porovná doklady s deníkem a hledá pět typů nesrovnalostí:

| Nález | Co znamená |
|---|---|
| **Sirotčí zápisy** | Aktivní zaúčtovaný zápis, jehož zdrojový doklad (faktura/přijatá faktura) už v systému neexistuje. |
| **Nevyvážené (MD≠D)** | Součet MD a součet D na řádcích zápisu se neshodují (nad toleranci půl haléře). |
| **Zaúčtováno bez zápisu** | Doklad má nastavený příznak „Zaúčtováno", ale žádný aktivní zápis k němu v deníku neexistuje. |
| **Zápis bez zaúčtování** | Opačně - aktivní zápis existuje, ale doklad příznak „Zaúčtováno" nemá. |
| **Doklad ≠ zápis částkou** | Celková částka běžného dokladu (přepočtená na CZK) nesedí na žádný řádek zápisu v rámci tolerance. Daňový doklad k přijaté platbě se tímto pravidlem nekontroluje, protože účtuje jen DPH 324/343. |

Job je **čistě diagnostický - nic sám neopravuje**, jen zapíše počty a ukázku
nálezů (přepis při každém běhu). Výsledek vidíte
na dashboardu ([Zkontroluj integritu deníku](10_Prehled.md#101062-zkontroluj-integritu-deniku)) -
karta **„Zkontroluj integritu deníku"** se zobrazí jen když job něco našel, se
závažností vždy **vysoká**. Aplikace nemá samostatnou stránku s výpisem
jednotlivých nálezů. Karta i každý štítek rozpadu vedou zpátky na tento
seznam zápisů. U jediného nálezu otevře karta přímo dotčený zápis, u více nálezů
nesoulad částky doklad ↔ zápis vyfiltruje filtr **Nesrovnalosti doklad ↔ deník**;
ostatní typy dohledáte ručně podle typu.

Ruční spuštění (např. hned po podezřelé opravě, bez čekání na noční běh):

```
php api/bin/cron-journal-integrity-check.php                  # spustí a uloží výsledek
php api/bin/cron-journal-integrity-check.php --dry-run         # jen vypíše, nic neuloží
php api/bin/cron-journal-integrity-check.php --supplier=12     # jen jedna firma
```

Při ručním zaúčtování přes API lze zadat jiné `entry_date` než DUZP. Pokud datum
leží v jiném kalendářním roce, zápis se vytvoří, ale odpověď vrátí varování
`entry_date_outside_document_year`; takový přesun je potřeba účetně ověřit.

### 52.14.12 Omezení a tipy

#### 52.14.12.1 Kdo smí co

| Akce | Jen pro čtení | Účetní / administrátor |
|---|:---:|:---:|
| Prohlížet seznam, filtrovat, rozbalovat detail | ✓ | ✓ |
| Stahovat přílohy zápisu | ✓ | ✓ |
| Založit ruční zápis, převod 261 | - | ✓ |
| Upravit popis zápisu | - | ✓ |
| Nahrát / smazat / popsat přílohu | - | ✓ |
| Stornovat zaúčtovaný zápis | - | ✓ |
| Znovuotevřít uzavřené období (pro opravu) | - | právo Spravovat období, přihlášení v aplikaci a splněné ochrany uzávěrky |
| Nastavit/posunout zámek účtování k datu | - | právo Spravovat období nebo interní Posunout zámek účtování k datu; ochrana podaných a uzavřených období platí dál |
| Hromadné akce v seznamech (dimenze, předkontace, poznámka, smazání, VS pohybů) | - | správce firmy nebo právo Hromadné změny dokladů a zápisů, k tomu právo dané akce na jednom záznamu |

- Deník je **jen pro podvojné účetnictví** - firmy na daňové evidenci modul v menu
  vůbec nevidí.
- Ruční zápis (i storno, i editace popisu, i přílohy) vyžaduje **právo zápisu** (role
  účetní/administrátor); role jen pro čtení vidí vše, ale nic needituje.
- **Σ MD = Σ Dal** je tvrdá podmínka na backendu (počítaná v haléřích, ne přes
  desetinná čísla) - frontendová kontrola je jen pomůcka, server nevyrovnaný zápis
  vždy odmítne.
- Zaúčtovat (i stornovat, i přepsat idempotentním re-postem) lze jen do **otevřeného**
  účetního období - nejdřív si ověřte v [Uzávěrce](72_Uzaverka.md), že období pro dané
  datum existuje a je otevřené.
- Popis zápisu lze inline upravit jen u **ručních** zápisů a zápisů uzavření/otevření
  knih - u ostatních (faktura, banka, pokladna, majetek) se popis mění na zdrojovém
  dokladu.
- Přílohy zápisu mají per-soubor limit **20 MiB** a per-zápis limit **100 MiB**;
  duplicitní obsah se k témuž zápisu nedá nahrát dvakrát.
- Ruční zápis přes formulář vždy počítá jen v **CZK** - cizí měnu/kurz na řádku má
  jen automaticky vzniklý zápis z cizoměnové faktury.
- Filtr **Zdroj** i postranní detail ze zápisu pokrývají banku, pokladnu, faktury,
  majetek, odpisy a vypořádání. Plný detail se otevírá až odkazem ze zdrojového panelu.
- Export deníku (PDF/XLSX) respektuje aktuálně nastavené filtry a je omezený na
  max. **5 000 zápisů** v jednom exportu.
- Sekce **Historie** v detailu zápisu ukazuje časovou osu verzí s rozdílem oproti
  předchozí verzi - spárování s konkrétním uživatelem je orientační (časová blízkost
  v auditním logu), ne přesná vazba.
- Kromě otevřenosti období hlídá zaúčtování/přeúčtování/storno i **zámek k datu**
  ([§ 52.14.10](#521410-zamek-uctovani-k-datu)). Ručně jej nastaví administrátor nebo role s právem posunout zámek; po
  doloženém podání jej posune i označení snapshotu DPH nebo KH tlačítkem **Označit jako
  podané** v `Daně → EPO podání a archív`.

> [!TIP]
> Hledáte zápis ke konkrétní faktuře? Otevřete fakturu, klikněte na **„Zobrazit v deníku"**
> - deník se rovnou otevře s filtrem na daný doklad a zápis bude předrozbalený.

### 52.14.13 Doúčtování nezaúčtovaných dokladů

**Účetnictví → Doúčtovat doklady.**

Kdy to potřebujete: po [importu historie](21_Importy.md) z jiného systému, po přechodu
z daňové evidence na podvojné účetnictví, nebo kdykoli, kdy v seznamech leží doklady bez
zaúčtování. Automatika účtování je háček na vznik dokladu a takové doklady jí neprojdou
(viz poznámka na začátku kapitoly).

Obrazovka ukazuje, **kolik dokladů čeká** - zvlášť vydané a přijaté faktury, pokladní
doklady, bankovní pohyby a zápočty. Účtuje vydané a přijaté faktury; pokladna, banka
a zápočty mají vlastní cesty.

| Akce | Co udělá |
|---|---|
| **Doúčtovat** | Projde všechny nezaúčtované faktury a zaúčtuje je. Běží na pozadí, stránku můžete zavřít. |
| **Zkusit nanečisto** | Projde totéž a řekne, co by se stalo, ale **nic nezapíše**. |
| **Zastavit** | Doběhne rozepsaný doklad a skončí. Doklady zaúčtované do té chvíle v deníku zůstávají. |

Každý doklad se účtuje **samostatně**, takže jeden vadný dávku nezastaví - skončí
v protokolu jako přeskočený nebo chybný s důvodem. Typický důvod přeskočení je uzavřené
období nebo doklad, který se zaúčtovat nedá (nulová částka, zálohová faktura). Na konci
běhu se kontroluje **podvojnost celého deníku** a nevyrovnaný stav se hlásí zvlášť.

Účtuje se týmž kódem jako v průvodci aktivací účetnictví, takže výsledek je stejný,
jako by doklady prošly aktivací. Oproti hromadnému zaúčtování z výběru v seznamu faktur
tu není strop 500 dokladů na dávku.

#### 52.14.13.1 Dogenerování popisů u převzatých zápisů

Deník převzatý z POHODY nebo Money S3 nese v popisu jen jedno pole původní agendy, takže
desítky zápisů za sebou mívají navlas stejný text (typicky „Fakturujeme Vám za …"). Převod
popisy dopočítá sám hned po navázání dokladů na zápisy - v protokolu převodu to uvidíte jako
**„U N převedených zápisů se popis doplnil o číslo dokladu a protistranu."**

Doplnit je jde i kdykoli později, příkazem na serveru:

```bash
php api/bin/rebuild-journal-descriptions.php                    # nanečisto, jen vypíše
php api/bin/rebuild-journal-descriptions.php --apply            # skutečně přepíše
php api/bin/rebuild-journal-descriptions.php --supplier=2 --apply
php api/bin/rebuild-journal-descriptions.php --source-type=bank --limit=200
```

Bez `--apply` skript **nic nezapisuje** - vypíše, kolika zápisů se změna týká, po typech
zdroje, a ukázku „před → po". Přepínač `--samples=N` řídí počet ukázek.

Co se nikdy nepřepíše:

- **ruční zápisy** a zápisy uzavření/otevření knih - jejich popis psala účetní,
- zápisy **bez vazby na doklad** (storna, zápisy bez `source_id`) - není z čeho skládat,
- zápisy **uzávěrky, mezd, majetku a zápočtů** - jejich popis vychází z údajů, které
  v deníku nejsou, a už číslo i obsah nese,
- popis, který **uživatel sám změnil** (auditovaná inline editace, § 35).

Mění se **jen text popisu**. Částky, účty, data, období ani čísla dokladů zůstávají, takže
se sestavy ani výkazy nezmění. Opakované spuštění už nic nepřepíše.

#### 52.14.13.2 Bankovní pohyby podle filtru

Box **Bankovní pohyby podle filtru** na téže stránce pracuje s pohyby z výpisů, které
jsou **nespárované a nezaúčtované**. Má dvě akce:

- **Zaúčtovat na protiúčet** - pro pohyby, které nemají s čím se spárovat a pravidlo
  účtování se na ně nehodí, typicky výplaty mezd zaúčtovaných interním dokladem 521/331.
  Výdej se zaúčtuje MD protiúčet / Dal banka, příjem obráceně. Bankovní noha jde na
  analytiku účtu výpisu stejně jako při ručním zaúčtování z fronty.
- **Spárovat s dokladem** - pro pohyby patřící k jednomu dokladu, typicky platby
  z karetního terminálu k měsíční tržbě. Každý pohyb se spáruje stejně jako výběr úhrady
  na detailu dokladu a zaúčtuje se podle pravidel párování. Pohyb, který se nevejde do
  zbytku k úhradě, se vynechá, doklad zůstane částečně uhrazený a rozdíl (poplatky
  terminálu) vyřešíte zápočtem.

Postup krok za krokem je v [§ 52.9.1](#5291-krok-za-krokem-bankovni-pohyby-podle-filtru). Zpracují se
jen pohyby z běhu nanečisto, které mezitím nikdo jiný nespároval ani nezaúčtoval. Při
vrácení se pohyb, který se od ostrého běhu změnil, nevrátí a vypíše se s důvodem.

Najednou jde zaúčtovat nejvýš 500 pohybů a spárovat nejvýš 100. Spustit to smí správce
firmy a role s právem **Hromadně doúčtovat bankovní pohyby** spolu s právem zaúčtovat doklad
(účetní a vlastní role ho dostanou v editoru rolí), párování navíc vyžaduje právo párovat banku.

### 52.14.14 Ostatní pohledávky a závazky

Agenda **Ostatní pohledávky a závazky** slouží pro peněžní nároky a dluhy, které
nepatří do vydaných ani přijatých faktur ani do mzdového a daňového modulu:
nájemné podle smlouvy, vratná kauce, půjčka a její splátky, pojistné, poplatek
nebo nárok na náhradu škody. V podvojném účetnictví ji najdete v menu
**Účetnictví → Ostatní pohledávky a závazky**, v daňové evidenci v menu
**Daňová evidence → Ostatní pohledávky a závazky**. Zdanitelné plnění se sem
nezadává; patří do faktur, aby jeho řádky vstoupily do knihy DPH a výkazů.

#### 52.14.14.1 Přehled

Seznam ukazuje ruční položky a pod nimi položky z jiných modulů. U ruční položky
vidíte číslo dokladu (koncept ho ještě nemá), název, druh, protistranu,
splatnost, částku, **zbývá uhradit**, stav a ve sloupci **Zápis** u zaúčtované
položky ikonu **Zaúčtováno**, která otevře její zápis v deníku. Stav uhrazené, částečně
uhrazené nebo přeplacené položky (štítek **Přeplaceno** jako u faktur) má přednost před stavem
Zaúčtováno. Stav se řídí tím, kolik zbývá zaplatit, u úvěru s rozdělenými splátkami tedy i úrokem
a poplatkem, takže seznam i detail ukazují u položky stejný stav. Otevřená položka po splatnosti
má zvýrazněný řádek i datum splatnosti. Pod nadpisem je počet ručně zadaných
položek ve výběru (při filtru zdroje mzdy nebo daně se neukazuje).

Sloupce se nastavují stejně jako u faktur: tlačítko **Sloupce** je zapíná a vypíná
(navíc směr, datum vzniku a zaúčtování, uhrazeno, variabilní symbol, s právem číst
dokumenty počet dokumentů a poznámka), přetažením záhlaví změníte jejich pořadí
a přepínač hustoty zmenší řádky. Sloupec **Zápis** je jen v podvojném účetnictví
pro role, které smí číst účetnictví. Účty zaúčtování ukazuje detail položky.
Na telefonu je seznam v kartách s pevným obsahem (název, částka, číslo dokladu, u konceptu
místo něj **Rozpracováno**, druh, odznak **Zaúčtováno**, stav, protistrana a splatnost;
u částečně uhrazené položky navíc uhrazeno a zbývá), proto se tam sloupce ani hustota
nenastavují. Sloupec i řádek **zbývá** ukazují totéž, podle čeho se řídí stav: zbývající
platbu včetně úroku a poplatku splátek. Podle čísla, položky, protistrany, splatnosti, částky a zbývající částky
jde seznam řadit; řazení si seznam pamatuje a tlačítko **×** v záhlaví vrátí výchozí
řazení podle splatnosti.

Kliknutím na řádek otevřete detail, s Ctrl (nebo prostředním tlačítkem myši)
v novém panelu; řádek jde do panelu také přetáhnout za úchyt na jeho začátku.
Klávesami `j` a `k` se pohybujete po řádcích a `Enter` otevře detail. Rozpracovaný
koncept upravíte nebo smažete z nabídky **…** na konci řádku. Odkaz **Zpět na seznam**
v detailu vrátí seznam se stejnými filtry a šipkami (nebo klávesami `[` a `]`)
přejdete na předchozí či další položku téhož výběru.

Detail položky je uspořádaný jako detail přijaté faktury. V záhlaví je číslo dokladu
se stavem, štítkem **Po splatnosti**, směrem s druhem a u zaúčtované položky odznakem
**Zaúčtováno** s odkazem na její zápis (jen pro role, které smí číst účetnictví); akce jsou
vpravo. **Upravit** otevře editor konceptu; u potvrzené, zaúčtované, stornované či zrušené
položky je zamčené v nabídce **…** a řekne proč, stejně jako zamčené **Stornovat**. Plány položky jsou v nabídce **…**
pod nadpisem **Plány** ([§ 52.14.14.7](#5214147-opakovani-a-splatkovy-kalendar)). Pod
záhlavím je název položky a protistrana (s odkazy na kartu klienta, je-li vybraná
z adresáře). Tři karty ukazují data (vznik, v podvojném účetnictví i datum zaúčtování,
splatnost), **Stav úhrady** a údaje položky (variabilní symbol, účet protistrany, u cizí
měny kurz, navázaná faktura). Pak následuje **Zaúčtování** (jen v podvojném účetnictví
a pro role, které smí číst účetnictví), dimenze, jsou-li zapnuté (v podvojném účetnictví
i v daňové evidenci), **Účtování** (jen v podvojném účetnictví), **Přiřazené úhrady**,
karty opakování a splátek, poznámka a nakonec připojené dokumenty. Na telefonu je nahoře souhrn (zbývá uhradit, stav úhrady, splatnost a datum
vzniku); karty, zaúčtování, dimenze a účtování rozbalí tlačítko **Podrobnosti**.

Nad seznamem je součet **zbývá uhradit** za celý výběr (všechny stránky, ne jen
zobrazené řádky), zvlášť pro pohledávky a závazky a zvlášť pro každou měnu. Počítá
jen ručně zadané potvrzené a zaúčtované položky ve zvoleném rozmezí splatnosti;
koncepty (stav **Rozpracováno**), storna ani položky z mezd a daní ne; že rozpracované položky
v součtu nejsou, říká popisek **(bez rozpracovaných)** přímo u něj. Přeplatek jedné položky
nesnižuje dluh ostatních. Součet je saldo, tedy zbývající jistina: úrok a poplatek splátek
úvěru do něj nepatří, i když se podle nich řídí stav a výběr **Otevřené**.

Filtry rozbalíte tlačítkem **Filtry** vedle hledání (stejně jako u přijatých faktur)
a zvolené se ukazují jako štítky, které jde jednotlivě zrušit i se sbalenou lištou.
Věta o výchozím okně splatnosti zůstává pod lištou vidět vždy. Filtry se ukládají
do adresy stránky, takže je zachová obnovení stránky, odkaz i návrat z detailu;
kliknutí na položku v menu na otevřeném seznamu je vrátí na základní nastavení (stav
**Otevřené**, bez dalších filtrů). Často používaný výběr uložíte v nabídce **Uložené filtry**
jako pohled; uložené pohledy jsou nad seznamem jako záložky. Pohled označený jako výchozí
se použije, když seznam otevřete bez filtrů odjinud (z menu na jiné stránce, z detailu
přes menu), stejně jako u faktur. Řazení se do pohledu ani do adresy neukládá, pamatují si ho
předvolby tabulky stejně jako u přijatých faktur. **Zrušit vše** vrátí základní nastavení
jedním načtením i s vyplněným hledáním. Neplatné datum nebo obrácené rozmezí splatnosti
v ručně upravené adrese se vynechá. Když se
seznam nepodaří obnovit, zůstanou zobrazená poslední načtená data s upozorněním
a tlačítkem **Zkusit znovu**.

Filtry:

- **Směr**: vše, pohledávky, nebo závazky.
- **Druh**: vestavěné i vlastní druhy, rozdělené na závazky a pohledávky; se zvoleným
  směrem jen jeho druhy. Výběr druhu filtruje i jeho stranu. Nabízejí se i skryté druhy,
  aby šly dohledat jejich starší doklady.
- **Stav**: výchozí **Otevřené** ukazuje koncepty, potvrzené a zaúčtované
  položky, u kterých ještě zbývá něco uhradit (u úvěru s rozdělenými splátkami i úrok
  nebo poplatek splátky); **Vše** ukáže i uhrazené,
  stornované a zrušené.
- **Zdroj**: ručně zadané, mzdy, nebo daně.
- **Hledat**: název, protistrana, číslo dokladu a variabilní symbol.
- **Splatnost od / do**: bez zadaného rozmezí se ukáží ručně zadané položky
  i předpisy ze mezd a daní se splatností rok zpět až rok dopředu; ve stejném
  okně se počítají i součty. Výjimkou je stav **Otevřené**: ruční položky v něm
  dolní mez nemají, takže neuhrazený dluh zůstane vidět i víc než rok po splatnosti
  (horní mez rok dopředu platí). Vyplněné **Hledat** bez data okno u ručních položek
  nepoužije, takže najde i starý doklad. Předpisy z mezd a daní mají okno vždy. Výchozí
  okno připomíná věta pod filtry. Starší nebo vzdálenější
  položky najdete zadáním data; vyplněné jen **od** nebo jen **do** okno na druhé straně
  neomezí.

**Kniha ostatních pohledávek a závazků.** Tlačítko **Kniha položek** vpravo nahoře v seznamu (vlevo od
tlačítek **Druhy** a **Složka dokumentů**, na telefonu **Kniha**) stáhne sestavu ručně zadaných položek odpovídajících aktuálnímu filtru jako PDF na šířku
nebo tabulku XLSX, bez stránkování. Seřazená je stejně jako seznam, když v něm řazení zvolíte
kliknutím na záhlaví sloupce; jinak podle čísla dokladu (koncepty bez čísla první). Čísla se řadí
podle hodnoty, ne jako text: OP-2026-9 je před OP-2026-10, stejně jako v seznamu. Výběr je stejný jako v seznamu
včetně výchozího okna splatnosti a jeho výjimek pro stav **Otevřené** a hledání; hlavička uvádí
firmu, použitou splatnost, nastavení výběru a řazení. Předpisy z mezd a daní kniha neobsahuje (říká to
její hlavička), proto při filtru zdroje mzdy nebo daně tlačítko není. Sloupce: číslo dokladu,
směr, druh, položka, protistrana, datum vzniku, splatnost, částka, uhrazeno, zbývá uhradit, měna,
stav jako v seznamu a v podvojném účetnictví pro role, které smí číst účetnictví, datum zaúčtování.
Koncepty, storna a zrušené položky jsou šedě. Tabulka XLSX má za nimi navíc sloupce s uloženými
kódy směru, druhu a stavu (`side`, `kind`, `kind_id`, `status`), podle kterých jde dál filtrovat
i párovat. Součty jsou po straně a měně jako součet nad seznamem: jen potvrzené a zaúčtované
položky, zbývá uhradit jako saldo jistiny a přeplatek jedné položky nesnižuje jinou; navíc
počet položek v součtu, částka a uhrazeno. Pohledávky a závazky se nesčítají dohromady. U úvěru
s rozdělenými splátkami ukazuje řádek ve sloupci zbývá uhradit i nezaplacený úrok a poplatek (jako
seznam), součet ale jen zbývající jistinu, takže se součet sloupce může od řádku Součty lišit.

Tlačítko **Nová ostatní položka** založí koncept se směrem podle aktuálního filtru.
Tlačítko **Druhy** otevře nastavení druhů: skrytí a vlastní číselné řady ([§ 52.14.14.11](#52141411-druhy-a-ciselne-rady)).

#### 52.14.14.2 Založení položky

V konceptu vyplníte:

| Pole | Význam |
|---|---|
| Směr | pohledávka (vám někdo dluží) nebo závazek (dlužíte vy) |
| Druh | nájemné, kauce, půjčka nebo splátka, pojistné, poplatek, náhrada, jiné, nebo vlastní druh firmy |
| Položka | stručný název, například „Nájemné kancelář říjen" |
| Protistrana | výběr z adresáře (u závazku dodavatelé, u pohledávky odběratelé), nebo ruční text |
| Datum vzniku | den, kdy nárok nebo dluh vznikl; výchozí dnešek |
| Datum zaúčtování | jen v podvojném účetnictví; výchozí datum vzniku |
| Splatnost | kdy se má platit; řídí přehled, filtr a výhled cash-flow |
| Měna a částka | kladná částka v CZK nebo EUR |
| Kurz | u EUR volitelný kurz v Kč za 1 EUR. Přepočet je uveden zvlášť a v konceptu je orientační. |
| Variabilní symbol | jen číslice; usnadní dohledání platby |
| Poznámka | volný text k položce |

Názvy druhů se mění podle směru, aby například kauce k vrácení nezněla jako
přijatá kauce. Vlastní druhy se nabízejí jen u směru, ke kterému patří, skryté druhy
se nenabízejí vůbec. Druh neurčuje účty ani daňovou povahu; může určit číselnou řadu. Změnou směru
se druh a zadané účty vymažou; když už jsou vyplněné, aplikace se nejdřív zeptá.
Dokumenty můžete připojit hned v novém konceptu, uloží se spolu s položkou; v rozepsaném konceptu se nahrají rovnou.
Upravovat lze jen koncept.

Povinná pole mají hvězdičku. Chybějící nebo neplatný údaj se ukáže přímo u pole
a nad formulářem zůstane hláška, dokud chybná pole neopravíte; stejně zůstane vidět
i důvod, proč uložení odmítl server. Formulář uložíte také klávesou **Ctrl+S**.

V nabídce **Další akce** můžete zvolit **Importovat EUR splátkový plán**.
Stejný import otevřete také tlačítkem v **Účetnictví → AI asistent**.
Vyberte firemní CSV z Dokumentů a zkontrolujte náhled. Soubor se odděluje
středníkem a obsahuje identifikátor ve sloupci **Úvěr** nebo **Smlouva**,
**Splatnost**, **Měna**, **Jistina** a podle zdroje **Úrok** a **Poplatek**.
CSV můžete uložit v UTF-8, Windows-1250 nebo UTF-16 s označením pořadí bajtů (BOM).
Pokud se české znaky v náhledu nezobrazí správně, otevřete původní tabulku
a exportujte ji znovu jako CSV v UTF-8 se středníkem.
Měna musí být EUR. Splatnost zadejte jako RRRR-MM-DD. Částku uveďte na centy.
Prázdná buňka zůstane nevyčíslená. Sloupec s označením ODHAD v názvu
zachová toto označení u příslušné složky.

Import seskupí složky do nezaúčtovaných plánů podle identifikátoru úvěru.
Shodné složky stejného úvěru a termínu přeskočí. Pokud se částka nebo stav liší,
dávku odmítne. Ve splátkovém plánu je u každé složky odkaz na zdroj. Výhled
cash flow počítá jen vyčíslené částky. Importovaný plán slouží pouze k plánování.

Jestliže je eurový úvěr již zaúčtovaný, otevřete zápis v **Účetním deníku**
a u doloženého řádku na účtu 461 zvolte převzetí zůstatku do ostatních položek.
Převezme se celý doložený řádek v EUR s jeho účetní hodnotou v Kč. Převzetí
nezapisuje další čerpání úvěru.

Běžný EUR doklad zaúčtujete v podvojném účetnictví s vyplněným kurzem a peněžním
účtem pohledávky nebo závazku včetně analytik: 315, 325, 351, 355, 361, 364–366,
461, 471–474, 478 nebo 479. Úroky z eurové zápůjčky od společníka nebo ovládající
osoby tak zaúčtujete například MD 562 / D 471. Zálohové účty (314, 324, 475)
a účty 378/379 pro EUR položky nepoužijete. Úhradu přiřadíte z detailu položky nebo
z nezaúčtovaného pohybu výpisu vlastního EUR účtu nebo korunového účtu, nebo ji vyrovnáte zápočtem
(viz **Zápočet eurové položky** níže). U úvěru bez doloženého
kalendáře při potvrzení zadejte jistinu, úrok a poplatek podle podkladu.
Párování vyrovná jistinu v účetní hodnotě a zaznamená vzniklý kurzový rozdíl.
Storno zaúčtuje celý protizápis, ponechá doklad úhrady v historii a obnoví zůstatek.
Otevřený EUR zůstatek vstupuje do kurzového přecenění při uzávěrce.

**Úhrada EUR položky z korunového účtu.** Když eurovou položku zaplatíte z účtu v Kč a měnu
převede banka, nabídne se korunový pohyb mezi kandidáty úhrady EUR položky (v detailu
položky i v dialogu **Spárovat** u pohybu). Zadáte, kolik EUR pohyb uhradil; předvyplní se
zbývající částka položky v EUR. Formulář ukáže kurz banky (Kč za 1 EUR). Na bankovní účet se
zaúčtuje skutečná částka v Kč, z účtu položky se odúčtuje poměrná část účetní hodnoty
s částkou v EUR a rozdíl jde na kurzovou ztrátu (563) nebo zisk (663). Úrok a poplatek
úvěru bez kalendáře se přepočtou kurzem banky. Kurz vzdálený od kurzu ČNB o víc než 20 %
se odmítne jako pravděpodobný překlep. Příklad: závazek 100 EUR zaúčtovaný kurzem 25
(2 500 Kč), z korunového účtu odejde 1 310 Kč za 50 EUR (kurz banky 26,20):

| Řádek | MD | D | Kč | EUR |
|---|---|---|---|---|
| Bankovní účet |  | 221 | 1 310,00 |  |
| Úhrada závazku | 325 |  | 1 250,00 | 50,00 |
| Kurzová ztráta | 563 |  | 60,00 |  |

Na položce zůstane 50 EUR v hodnotě 1 250 Kč. Poslední úhrada uvolní celý zbytek účetní
hodnoty, takže s nulovým zůstatkem v EUR je nulový i zůstatek v Kč.

**Jeden pohyb pro více EUR položek.** Ve formuláři úhrady zvolte **Přidat další položku**
a vyhledejte další otevřenou EUR položku. U každé zadáte částku v EUR (nebo jistinu, úrok
a poplatek). U eurového pohybu musí součet odpovídat celému pohybu, formulář ukazuje, kolik
zbývá rozdělit. Část pohybu nelze nechat volnou. Pohyb se zaúčtuje jedním zápisem, ve kterém
má každá položka vlastní řádek s textem „Úhrada ostatní položky #číslo". Podle těchto řádků
se dokládá zůstatek každé položky i její přecenění při uzávěrce. Příklad: eurový pohyb
130 EUR kurzem ČNB 26 hradí závazek 100 EUR (kurz 25) a závazek 30 EUR (kurz 27):

| Řádek | MD | D | Kč | EUR |
|---|---|---|---|---|
| Bankovní účet |  | 221 | 3 380,00 | 130,00 |
| Úhrada první položky | 325 |  | 2 500,00 | 100,00 |
| Úhrada druhé položky | 325 |  | 810,00 | 30,00 |
| Kurzová ztráta | 563 |  | 70,00 |  |

Storno úhrady kterékoli z těchto položek stornuje celý zápis pohybu a obnoví zůstatky všech
položek, které pohyb hradil; detail položky na to před stornem upozorní.

Špatný účet nebo protiúčet zaúčtovaného EUR předpisu opravíte tlačítkem **Přeúčtovat**,
pokud předpis ještě nemá úhradu ani kurzové přecenění. Datum přeúčtování musí ležet ve stejném
účetním období jako původní zápis; mezi obdobími předpis opravte stornem a novým dokladem.
Pro kontrolu úvěru vyberte v **Saldokontu** účet **461 - Dlouhodobé úvěry**.

#### 52.14.14.3 Účtování v podvojném účetnictví

V části **Účtování** zvolíte:

- **Účet pohledávky nebo závazku**: u pohledávky se nabízejí aktivní účty,
  u závazku pasivní. Nevyberete-li žádný, při zaúčtování se použije účet
  z účetního profilu druhu ([52.14.14.12](#52141412-ucetni-profily-druhu-a-vlastni-kontace)),
  bez profilu 315 (pohledávka) nebo 325 (závazek).
- **Protiúčet**: skutečný účetní případ. Účet 5xx znamená náklad, 6xx výnos;
  rozvahový protiúčet (například kauce nebo jistina půjčky) zisk nemění.
  Prázdný protiúčet doplní profil druhu; bez profilu ho před zaúčtováním vyberte.

Když druh profil má, pole ukazují zděděný účet šedě („Z druhu: 378“) a pod nimi
je poznámka, že je zaúčtování doplní. Vyplněný účet má vždy přednost.

Tlačítkem **Rozdělit kontaci** rozdělíte protiúčet až na 50 řádků, například
nájemné na nájem a zálohy na služby. Součet řádků musí přesně odpovídat částce
položky. Účet pohledávky nebo závazku zůstává jeden v celé částce kvůli saldu
a párování úhrad; protiúčet nesmí být shodný s ním ani začínat 315 nebo 325.

Při volbě protiúčtu **343 nebo 349** včetně analytik vás editor upozorní,
že ostatní položky nevstupují do přiznání k DPH. Upozornění platí i při rozdělení
kontace a nebrání uložení. Zdanitelné plnění zadejte jako fakturu. Zaúčtované
položky s těmito protiúčty najdete v měsíční kontrole s odkazem na konkrétní doklad.

**Zaúčtovat** nejdřív ukáže dialog s řádky budoucího zápisu (MD a D s účty
a částkami po doplnění z profilu druhu); chybí-li protiúčet, dialog na to upozorní.
Po potvrzení přidělí položce číslo z řady OP (pohledávky) nebo OZ (závazky),
u druhu s vlastní řadou z řady druhu, podle roku data vzniku a vytvoří zápis
k datu zaúčtování:

| Směr | Zápis |
|---|---|
| Pohledávka | MD účet pohledávky (315) / D protiúčet |
| Závazek | MD protiúčet / D účet závazku (325) |

Zaúčtování vyžaduje oprávnění zaúčtovat v deníku. Zápis nejde stornovat přímo
v deníku; storno i opravy dělejte v detailu položky.

Účtuje-li položka na 381 nebo 384 (předplacený náklad či výnos příštích období), ukáže detail panel
**Časové rozlišení**. Z něj založíte položku agendy, která zůstatek rozpouští podle plánu, viz
[Časové rozlišení](125_Casove_rozliseni.md#12542-z-dokladu). Období na položce
([§ 50.10.4](50_Pruvodce_ucetniho.md#50104-ostatni-pohledavky-a-zavazky)) je druhá cesta, kterou spravuje uzávěrka.

#### 52.14.14.4 Daňová evidence

V daňové evidenci se položka **potvrdí** (dostane číslo, stav Potvrzeno) a žádný
účetní zápis nevzniká. Potvrzení samo nezakládá daňový příjem ani výdaj. Daňovou
povahu skutečné bankovní nebo pokladní platby zařadíte v peněžním deníku; detail
na to upozorní a odkáže do něj. Potvrzené položky se ukážou v přehledu pohledávek
a závazků daňové evidence rozdělené podle stáří.

#### 52.14.14.5 Úhrady

K potvrzené nebo zaúčtované položce přiřadíte existující platbu tlačítkem
**Hledat volnou platbu** (hledá podle variabilního symbolu, protistrany a popisu):

- **bankovní pohyb** ve správném směru (příchozí u pohledávky, odchozí u závazku),
  v Kč, zatím nespárovaný s fakturou, mzdou ani daňovou zálohou,
- **pokladní doklad** zaúčtovaný s účelem Ostatní, ve správném směru.

V podvojném účetnictví musí být platba nejdřív zaúčtovaná proti stejnému účtu
pohledávky nebo závazku (u pohledávky na straně D, u závazku MD); jinak ji
aplikace odmítne s výzvou platbu nejdřív takto zaúčtovat. Přiřazení samo nic
znovu nezaúčtuje.

Nezaúčtovaný bankovní pohyb, který položce přiřadíte z dialogu **Spárovat** u pohybu,
aplikace zaúčtuje sama: banka (221 s analytikou podle účtu výpisu) proti účtu položky.
Peněžní účet a popis zápisu může určit kontace úhrady z banky v profilu druhu nebo
vlastní kontace položky ([52.14.14.12](#52141412-ucetni-profily-druhu-a-vlastni-kontace)),
strana položky je vždy účet položky.

Nabídnutá částka je menší z volné části platby a zbývajícího dluhu. Jedna
položka může mít více dílčích úhrad a jedna platba se může rozdělit mezi více
položek. Jakmile zbývá uhradit nula, položka z filtru Otevřené zmizí. Když
hledání žádnou volnou platbu nenajde, detail to napíše.

V seznamu **Přiřazené úhrady** vede bankovní pohyb na svůj výpis a pokladní doklad
(s číslem dokladu) do pokladny. Je-li platba zaúčtovaná a smíte číst účetnictví,
odkaz **Otevřít účetní zápis** přejde na její zápis v deníku. Bankovní a pokladní
úhrady vidí jen ten, kdo smí číst banku, resp. pokladnu. Karta **Stav úhrady** ukazuje
u potvrzené či zaúčtované položky, zda je otevřená, částečně uhrazená, uhrazená, nebo
po splatnosti.
Přiřazení zrušíte tlačítkem **Odpojit úhradu**. Stornovaný bankovní zápis
přiřazení označí jako stornované; pokladní doklad přiřazený k položce stornovat
nejde, nejdřív ho odpojte.

**Vyrovnání zápočtem.** V podvojném účetnictví vyrovná položku i zápočet, tedy zápis
v deníku místo banky a pokladny. Akce **Vyrovnat zápočtem** v detailu potvrzené nebo
zaúčtované položky v Kč nebo v EUR otevře dialog se dvěma záložkami:

- **Zaúčtovat zápočet**: vyberte protiúčet (dialog nabídne obvyklé 395, 379, 321 a 311;
  jen rozvahový účet, ne DPH 343, náklady, výnosy, podrozvahu ani účet položky), datum
  (ne dřívější než vznik položky), částku (výchozí je zbývající dluh, zadat jde i menší)
  a poznámku. Vznikne interní
  doklad druhu Zápočet: u pohledávky protiúčet MD / účet pohledávky D, u závazku účet
  závazku MD / protiúčet D, s partnerem a dimenzemi položky. Dialog ukáže kontaci předem.
- **Přiřadit zápis z deníku**: zápočet už je zaúčtovaný (ruční zápis, interní doklad).
  Dialog nabídne volné řádky ručních zápisů na účtu položky na straně, která saldo snižuje
  (u pohledávky D, u závazku MD); vyberte řádek a částku. Nový zápis nevznikne.

Zápočet se v seznamu **Přiřazené úhrady** ukáže s číslem zápisu a sníží zbývající dluh,
stav položky, splátky, předpověď, měsíční kontrolu i saldokonto k datu zápisu. Zrušíte ho
v témže seznamu: zápočet zaúčtovaný z položky tlačítkem **Stornovat zápočet** (stornuje
interní doklad protizápisem k zadanému datu, úhrada zůstane v seznamu jako stornovaná),
přiřazený cizí zápis tlačítkem **Odebrat** (zápis v deníku zůstane). Zápis s přiřazeným
zápočtem nejde v deníku přeúčtovat ani smazat a jeho dvojici se zápočtem nejde stornovat
ani přeúčtovat opravným zápisem; storno celého zápisu v deníku úhradu položky stornuje samo.
Úhrada zápočtem platí k datu svého zápisu, změní-li se datum zápisu, posune se s ním.
Úhradu zápočtem vidí jen uživatel s právem číst účetnictví. Zápis v uzavřeném období přiřadit ani odebrat nejde, zaúčtování a storno
hlídají otevřené období a uzamčené datum jako každý jiný zápis. Zápočet snižuje jen
jistinu: úrok a poplatek rozdělené splátky se účtují s úhradou.

**Zápočet eurové položky.** U položky v EUR zadáte v dialogu částku v EUR. Před potvrzením
dialog ukáže kurz dne zápočtu (pevný kurz firmy, jinak kurz ČNB), uvolněnou účetní hodnotu,
hodnotu zápočtu kurzem dne, kurzový rozdíl s účtem 563 nebo 663 a řádky dokladu. Uvolněná
účetní hodnota je poměrná část zůstatku v Kč podle částky v EUR, poslední zápočet uvolní
celý zbytek. Řádky účtu položky nesou částku v EUR, a proto je po zápočtu správně i přecenění
při uzávěrce. Příklad: závazek 100 EUR zaúčtovaný kurzem 25 (2 500 Kč), zápočet 40 EUR proti
395 kurzem 24:

| Řádek | MD | D | Kč | EUR |
|---|---|---|---:|---:|
| Zápočet kurzem dne | 325 | 395 | 960,00 | 40,00 na 325 |
| Kurzový rozdíl | 325 | 663 | 40,00 | 0,00 na 325 |

Z účtu 325 se odúčtuje 1 000 Kč (40 % účetní hodnoty), na položce zůstane 60 EUR v hodnotě
1 500 Kč. U pohledávky jsou strany obrácené a ztráta jde na MD 563. Protiúčet dostane částku
v EUR, jen když EUR umí (peněžní účty pohledávek a závazků, 378, 379). Eurovou položku penězi
nezapočtete: protiúčet 21x, 22x ani 26x dialog odmítne, platbu spárujte s pohybem banky nebo
pokladním dokladem.

Na záložce **Přiřadit zápis z deníku** se u eurové položky nabízejí jen celé volné řádky
s částkou v EUR. Zápis musí z účtu položky odúčtovat přesně uvolněnou účetní hodnotu (včetně
řádku kurzového rozdílu). Řádek bez částky v EUR nebo s jinou hodnotou dialog odmítne
a nabídne **Zaúčtovat zápočet z položky**, kde se kurzový rozdíl dopočítá sám. Zápočet nejde
datovat před vznik položky ani před pozdější úhradu nebo zaúčtované přecenění; storno
zápočtu obnoví zůstatek v EUR i v Kč. Chybí-li kurz k datu, dialog odkáže na kurzy.
Dvě eurové položky (pohledávku a závazek téhož partnera) započtete tak, že každou vyrovnáte
zvlášť proti společnému účtu 395 ve stejný den.

Přiřazené úhrady vidíte i v deníku v panelu **Souvisí**
([52.14.3.2](#521432-souvisi-doklad-a-jeho-uhrada)): u zápisu položky jako bankovní
pohyby a pokladní doklady, u zápisu banky nebo pokladny jako položky, které platba
hradí, u zápisu zápočtu jako položky, které zápočet vyrovnává. Rozdělená platba ukáže všechny své položky, každou s částkou, která na ni připadá
(u splátky úvěru včetně úroku a poplatku). Stornované přiřazení se neukazuje.

- **Položka převzatá ze zůstatku** nemá vlastní zápis. Jako její zaúčtování panel ukáže
  zápis, ve kterém leží její předpis. V tom zápisu naopak ukáže položku se štítkem
  *Zaúčtováno tímto zápisem* a její úhrady s odkazem na jejich vlastní zápisy. Platí-li
  jedna platba víc položek téhož zápisu, panel u ní uvede jejich součet.
- **Faktura krytá pohledávkou** se v panelu ukáže u zápisu položky (se štítkem
  *Zaúčtováno tímto zápisem*) i u platby, která položku hradí. Ze stornovaného zápisu
  faktury vede panel na položku, která fakturu účtuje; úhrady ukazuje zápis položky.
  Bez práva k ostatním pohledávkám a závazkům tuto vazbu neuvidíte.

Položky v panelu vidí jen uživatel s právem k ostatním pohledávkám a závazkům, jejich
bankovní úhrady jen s právem k bance a pokladní úhrady jen s právem k pokladně.

#### 52.14.14.6 Storno a přeúčtování

**Stornovat** (v daňové evidenci **Zrušit**) jde u zaúčtované nebo potvrzené
položky bez přiřazených úhrad; úhrady nejdřív odpojte. Zadáte důvod a v podvojném
účetnictví datum storna. Vznikne protizápis „Storno číslo: důvod" a položka
přejde do stavu Stornováno. Storno zároveň pozastaví opakování položky.

**Přeúčtovat** (jen podvojné účetnictví, zaúčtovaná položka bez úhrad; tlačítko je
u živého zápisu v sekci **Zaúčtování**, pro role bez práva číst účetnictví v části
**Účtování**) opraví chybné účty. U položky s úhradou je
tlačítko neaktivní a po najetí myší řekne proč. Dialog ukáže dosavadní kontaci; zadáte nový účet pohledávky nebo
závazku, protiúčet nebo rozdělenou kontaci, datum a důvod. Aspoň jeden účet se
musí změnit. Původní zápis se stornuje a vznikne nový se **stejným číslem
dokladu** k datu přeúčtování.

Koncept se maže tlačítkem **Smazat**. Koncept vytvořený opakováním se místo
smazání zruší, aby v rozvrhu zůstalo vidět, že termín byl vyřešen. Zdrojový
koncept opakování smazat nejde.

**Smazat i se zápisem** (v nabídce **…** detailu zaúčtované položky) odstraní chybnou
položku i její zápis v deníku bez storna, jako by nikdy nebyla zaúčtovaná. Platí stejná
pravidla jako pro **Smazat** v deníku:

- zápis leží v **otevřeném** účetním období; po uzávěrce položku stornujte,
- spadá-li zápis do **uzamčeného** data (typicky po podání přiznání k DPH), aplikace
  před smazáním ukáže varování a smazání proběhne až po vědomém potvrzení účetního,
- položka nemá spárované úhrady, není v platebním příkazu, neúčtuje navázanou fakturu,
  není zdrojem opakování a nebyla přeúčtovaná,
- řádky zápisu nejsou rozepsané na doklady v saldokontu ani spárované v okruhu párování.

Když některé pravidlo smazání nedovolí, je akce neaktivní a po najetí myší ukáže důvod.
Pak zbývá **Stornovat**, nebo nejdřív zrušit to, co na položce stojí (například odpojit
úhradu). Výskyt opakování se po smazání zápisu zruší místo smazání, aby ho opakování
nevytvořilo znovu. Číslo položky se do řady nevrací. Smazání se zapíše do historie
položky i do auditu deníku.

**Poznámku** vystavené položky (potvrzené, zaúčtované i stornované) doplníte v detailu
odkazem **Upravit poznámku** u pole Poznámka. Poznámka se nepromítá do zaúčtování ani
saldokonta, proto ji jde změnit i po uzávěrce. Změna se zapíše do historie položky
s hodnotou před a po. Ostatní údaje zůstávají zamčené, proto je **Upravit** u vystavené
položky neaktivní: název tvoří popis zápisu v deníku, účty mění **Přeúčtovat**, částky
a data storno. Účet protistrany má vlastní
úpravu u svého pole.

#### 52.14.14.7 Opakování a splátkový kalendář

Plány položky jsou v nabídce **…** detailu pod nadpisem **Plány**: **Nastavit opakování**
a **Rozložit na splátky**. Obě akce stojí vždy pohromadě, bez ohledu na šířku okna; každá
se nabízí jen tehdy, když jde plán založit. Oba plány se zakládají i upravují ve stejném
dialogu, detail ukazuje jen jejich přehled v kartě. Existující plán upravíte tlačítkem
**Upravit** v záhlaví jeho karty. Když se opakování a splátky nepodaří načíst, detail to
napíše a nabídne **Zkusit znovu**.

**Nastavit opakování** otevře dialog, ve kterém nastavíte měsíční, čtvrtletní nebo roční
opakování, případně datum konce a automatické účtování vzniklých položek. Akce se nabízí
jen uživateli s právem zápisu u konceptu, potvrzené nebo zaúčtované položky, která ještě
nemá rozvrh a sama nevznikla opakováním. Každá kopie dostane datum vzniku posunuté
o dané období (u kratšího měsíce na jeho poslední den) a stejný odstup splatnosti
jako zdrojová položka. Přebírá směr, druh, název, protistranu, částku,
variabilní symbol, účty včetně rozdělené kontace, poznámku i připojené dokumenty.

Kopie položky v EUR dostane kurz ČNB dne svého vzniku, a pokud firma používá pevný kurz,
pevný kurz období. Při automatickém účtování se zaúčtuje nejdříve den po vzniku, kdy je
kurz vyhlášený; dokud kurz chybí, zůstane konceptem. Rozdělená kontace se u EUR kopií
nepřebírá, protože částky v Kč závisí na kurzu; protiúčet zůstává.

Název kopií může obsahovat měsíc, čtvrtletí nebo rok podle výskytu. Do pole **Šablona názvu
položek** napište název se zástupnými znaky, například `Nájem {MM}/{YYYY}` nebo
`Pojistné Q{Q}/{YYYY}`. Platí stejné znaky jako u pravidelné fakturace: `{YYYY}`, `{YY}`,
`{M}`, `{MM}`, `{MMMM}` (český název měsíce), `{Q}`, `{D}`, `{DD}`, `{DATE}`, `{BOM}`
a `{EOM}`, včetně posunu, například `{MM+1}/{YYYY+1M}` pro nájem placený na příští
měsíc. Seznam s příklady ukáže odkaz **Zástupné znaky** v dialogu. Hodnoty se dosazují
podle data vzniku každé kopie, které je zároveň jejím datem zaúčtování. Volba **Srovnat období
v názvu s datem položky** navíc přepíše měsíc a rok zapsaný v názvu (například `03/2027`
nebo `2027-03`) na měsíc kopie. Pod poli je náhled názvu další vytvořené položky. Neznámý
zástupný znak nebo název delší než 255 znaků (u kterékoli z dvanácti příštích kopií do konce
opakování) dialog odmítne a chybu ukáže u pole.
Prázdná šablona znamená, že kopie dostanou název zdrojové položky. Doslovné složené
závorky šablona nepřijme, protože je bere jako zástupný znak. Zdrojová položka
si svůj název nechává a zástupné znaky se ukládají jen v nastavení opakování.
Šablonu změníte v dialogu **Upravit opakování**; u stornované zdrojové
položky a po konci opakování se nenabízí. Změna platí pro kopie vytvořené po uložení;
už vytvořené položky se nepřejmenují. Denní úloha chystá koncepty až 90 dní dopředu, proto
dialog upozorní, do kterého data položky už vznikly. Koncepty můžete přejmenovat ručně
v detailu položky, potvrzené a zaúčtované položky zůstanou beze změny. Smazaná položka
se znovu nevytvoří.
U opakování s automatickým účtováním jde název
změnit jen ve webovém rozhraní, ne přes API token. Dosazený název se použije
i jako popis účetního zápisu automaticky zaúčtované položky.

Denní úloha připravuje koncepty až 90 dní dopředu, aby se ukázaly v predikci.
Ručně je vytvoříte v kartě polem **Vytvořit do** a tlačítkem **Vytvořit položky** (nejvýš
120 najednou). Bez volby **Automaticky účtovat vzniklé položky**, kterou přepnete také
přímo v kartě, se vzniklé koncepty nezaúčtují samy.

Detail zdrojové položky ukazuje kartu **Opakování položky**: četnost, stav (aktivní nebo
pozastavené), datum a název další vytvořené položky, konec opakování, automatické účtování, kdo a kdy rozvrh
založil a seznam vytvořených položek s číslem, datem a stavem. **Upravit** v záhlaví karty
otevře dialog **Upravit opakování**, ve kterém změníte název budoucích položek, opakování
**Pozastavíte**, **Obnovíte** nebo **Zrušíte opakování**. Četnost ani konec existujícího opakování změnit nejde; pro jiné
nastavení opakování zrušte a založte nové. Po stornu zdrojové položky se opakování pozastaví
natrvalo a už vytvořené koncepty zůstávají samostatnými položkami k posouzení.

**Zrušit opakování** odstraní rozvrh, nové položky už nevznikají. Už vytvořené položky
zůstávají samostatnými doklady a svůj původ si drží: dál mají štítek **Vytvořeno
opakováním** s odkazem na zdrojovou položku a poznámkou, že opakování bylo zrušeno,
a nové opakování se u nich nenabízí. Zdrojová položka se uvolní, jde ji znovu naplánovat
a koncept i smazat; vytvořená položka pak štítek zachová, jen bez odkazu na zdroj.
Nové opakování téže zdrojové položky naváže na položky zrušeného opakování: první termín
je až po poslední z nich, už vytvořené termíny nevzniknou podruhé.

Položka, kterou vytvořilo opakování, má pod záhlavím štítek **Vytvořeno opakováním**
s pořadím výskytu, odkazem na zdrojovou položku a s tím, kdo a kdy rozvrh založil.
Nové opakování se u ní nenabízí.

**Rozložit na splátky** otevře dialog **Rozložit na splátky** (u uloženého kalendáře **Upravit
splátky**), který rozloží jednu pohledávku
nebo závazek na 2 až 120 splátek s rostoucími daty (ne dřívějšími než datum vzniku). Součet
splátek musí odpovídat částce položky. Kalendář nevytváří žádné účetní zápisy, jen rozloží
očekávané platby v cash-flow; úhrady se započítávají od nejstarší splátky. Splátky úvěru
nebo leasingu lze rozdělit na jistinu, úrok a poplatek a nechat si je spočítat
(viz [§ 52.14.14.13](#52141413-uvery-a-leasing-jistina-urok-a-poplatek)). Po uložení se
dialog zavře a karta **Splátkový kalendář** ukáže tabulku splátek se stavem každé z nich
a součtem; bez uložených splátek se karta neukazuje. Uložený kalendář změníte tlačítkem
**Upravit** v záhlaví karty, v dialogu ho také zrušíte tlačítkem **Zrušit kalendář**.
Neuložené úpravy zahodí tlačítko **Zrušit**; karta se změní až uložením. Po přiřazení
první úhrady už kalendář měnit nejde, ani když úhrada pokryla jen úrok: **Upravit** je pak
zamčené a karta řekne proč. U stornované či zrušené položky se kalendář už jen zobrazuje. Koncept se splátkovým kalendářem lze dál upravovat, dokud částka
odpovídá součtu splátek a datum vzniku není pozdější než první splátka; před změnou částky
kalendář zrušte. Úvěr s rozdělenými splátkami, jehož jistinu převod z jiného programu
označil za uhrazenou mimo aplikaci, ukazuje dál zbývající plánovaný úrok a poplatek splátek:
zůstává ve stavu **Částečně uhrazeno** a ve výběru **Otevřené**, dokud se úrok neuhradí.

#### 52.14.14.8 Dokumenty a vazba na deník

Panel **Dokumenty** v detailu připojí smlouvy, skeny a další podklady ze skladu
dokumentů. Nově nahraný sken se uloží do složky **Ostatní pohledávky a závazky /
rok / měsíc** podle data vzniku. Originál zůstává ve skladu a stejná smlouva
může být podkladem více položek či období.

U zaúčtované položky ukazuje sbalená sekce **Zaúčtování** zápis v deníku stejně jako
detail faktury: řádky s účty a jejich názvy, po stornu nebo přeúčtování i protizápis,
poznámky zápisu a jeho přílohy. Úhrady položky jsou v seznamu **Přiřazené úhrady**
([§ 52.14.14.5](#5214145-uhrady)). Tlačítko **Otevřít v deníku** přejde na zápis
a **Přeúčtovat** u živého zápisu otevře dialog přeúčtování položky. Sekce Zaúčtování
čte deník, proto ji vidí jen role s právem číst účetnictví; role bez něj vidí vznik
zaúčtované položky a tlačítko **Přeúčtovat** v části **Účtování**.
Část **Účtování** ukazuje, jak se budou účtovat úhrady. Obráceně v deníku otevřete náhled položky (směr,
druh, protistrana, data, částka, uhrazeno, zbývá, variabilní symbol, účty
a poznámka) i s jejími dokumenty a přejdete na detail.

#### 52.14.14.9 Mzdy, daně a predikce

Pod ručními položkami se ukazují **položky z jiných modulů**, jen ke čtení
a s odkazem do jejich agendy:

- **Daňové zálohy**: zálohy na daň z příjmů a na sociální a zdravotní pojištění,
- **Mzdy**: mzdové závazky a vratky za období (bez údajů o zaměstnancích),
- **Odhady** označené štítkem Odhad: odhad mzdové platby podle posledních mezd,
  odhad DPH k odvodu nebo vratky a odhad doplatku DPPO. Ukazují se na 90 dní
  dopředu a zmizí, jakmile existuje skutečný doklad (mzdy za období, zaúčtované
  zúčtování DPH).

Tyto řádky vidí jen uživatelé s přístupem k přehledům daní, respektive k mzdovým
platbám. Upravují se ve svém zdrojovém modulu.

Otevřené ostatní položky vstupují do **výhledu cash-flow** podle splatnosti,
u splátkového kalendáře podle termínů splátek. Karta **Ostatní položky ve
výsledku hospodaření** na přehledech ukazuje výnosy, náklady a dopad na zisk
podle protiúčtů třídy 5 a 6, zvlášť zaúčtované a koncepty; rozvahové protiúčty
se do výsledku nepočítají. Odhad není potvrzený dluh. Zaúčtované položky na
účtu pohledávky nebo závazku zkontrolujete v [Saldokontu](60_Saldokonto.md)
i zpětně k rozvahovému dni.

#### 52.14.14.10 Oprávnění

Agendu vidí uživatelé s oprávněním **Ostatní pohledávky a závazky** (čtení);
zakládání, úpravy, poznámka vystavené položky a úhrady vyžadují zápis. Zaúčtování
a storno v podvojném účetnictví a každé přeúčtování potřebují navíc oprávnění zaúčtovat
v deníku. **Smazat i se zápisem** potřebuje stejná oprávnění jako smazání zápisu
v deníku: zápis do agendy, do účetnictví, do deníku a zaúčtování v deníku.
Přiřazení bankovní platby vyžaduje přístup k bance a párování, přiřazení
pokladního dokladu přístup k pokladně. Vyrovnání zápočtem novým interním dokladem
a jeho storno potřebují navíc oprávnění zaúčtovat v deníku, přiřazení a odebrání
existujícího zápisu oprávnění zápisu do deníku a čtení účetnictví. Připojené dokumenty vidí uživatel
s přístupem k dokumentům. Druhy zakládá, skrývá a přejmenovává uživatel se zápisem
do agendy; zapnutí a vypnutí vlastní řady navíc potřebuje oprávnění upravovat
účetnictví, stejně jako úprava číselných řad v Nástrojích. Účetní profil druhu
a vlastní kontaci úhrad položky mění uživatel se zápisem do agendy; profily vidí
každý, kdo agendu čte.

#### 52.14.14.11 Druhy a číselné řady

Všechny položky jedné strany mají jinak čísla ze společné řady OP (pohledávky) nebo
OZ (závazky). Chcete-li agendy rozlišit podle čísla, například nájemné, nároky na
dotace a registrace, dejte druhu vlastní řadu. Platí to pro vestavěné druhy (nájemné,
kauce, půjčka…) i pro vlastní druhy, které si firma založí.

V přehledu klikněte na **Druhy**. Okno ukazuje druhy závazků a pohledávek zvlášť,
protože každá strana čísluje svou řadou.

| Akce | Co dělá |
|---|---|
| **Vlastní řada** | zapne druhu vlastní řadu; poprvé se zeptá na prefix, například `NJ` pro nájemné |
| **Společná řada** | vrátí druh na OP nebo OZ; jeho řada zůstane a po opětovném zapnutí čísluje dál |
| **Skrýt** / **Zobrazit** | skrytý druh se nenabízí novým položkám; koncept, který ho už má, si ho ponechá a opakování z něj dál vydává doklady |
| Úprava (tužka) | přejmenuje vlastní druh; vestavěný druh se jmenuje podle překladu |
| Smazání (koš) | jen vlastní druh bez položek a bez opakování; s ním zmizí i jeho prázdná řada |

Vlastní druh založíte v dolní části okna: zvolte směr a název, případně zaškrtněte
**Číslovat doklady vlastní řadou** a zadejte prefix. Druh se nabídne v poli **Druh**
u položek stejného směru. Směr druhu se po založení nemění.

Vlastní druh je pro aplikaci „jiná pohledávka“ nebo „jiný závazek“. Daňová evidence
zařadí úhradu přijaté půjčky a kauce jako nedaňovou jen u vestavěného druhu
([§ 74](74_Danova_evidence.md)), proto půjčky a kauce veďte pod vestavěným druhem
a chcete-li je číslovat zvlášť, zapněte vlastní řadu jemu.

Prefix musí být jiný než OP, OZ a prefixy ostatních druhů a nesmí ho nést čísla už
existujících položek (například převzatých z jiného programu), jinak by dvě řady
vydaly stejné číslo.

Položka druhu s vlastní řadou dostane číslo `NJ-2026-0001`, `NJ-2026-0002`… Řada
pokračuje i v dalším roce se stejným prefixem a tvarem čísla. Prefix, tvar čísla
a další číslo upravíte v `Nástroje → Číselné řady`, kde je řada označená názvem druhu.

Zapnutí nebo vypnutí vlastní řady platí od dalšího potvrzeného dokladu, vydaná čísla
zůstávají. Aby agenda měla v roce souvislou řadu, přepněte ji nejlépe k začátku
účetního období.

Opakování položky si druh pamatuje, takže další doklady dostanou čísla ze stejné
řady. Pokud číslo z řady už nese jiný doklad (například po snížení čítače nebo
u tvaru čísla bez prefixu), potvrzení skončí hláškou a položka zůstane konceptem;
upravte čítač nebo prefix řady.

Druh **Jiná pohledávka** / **Jiný závazek** je výchozí: nabízí se vždy a čísluje
společnou řadou. Proto i položka založená ze zůstatku zápisu v saldokontu
([§ 60](60_Saldokonto.md)) má číslo vždy z řady OP nebo OZ.

Běžným API tokenem a přes MCP server se druhy jen čtou (`kind`, `kind_id`, `kind_name`, seznam
druhů); nastavují se ve webovém rozhraní nebo tokenem s
[Plným zápisem](103_API.md#103973-plny-zapis-tokenem-systemwrite). Úprava konceptu, která pošle druh `other`
bez `kind_id`, vlastní druh ponechá; zruší ho jiný vestavěný druh nebo `kind_id: null`.

#### 52.14.14.12 Účetní profily druhů a vlastní kontace

Firma v podvojném účetnictví může každému druhu nastavit **účetní profil**, tedy
kontaci, kterou dostanou jeho položky, pokud nemají vlastní. Daňová evidence profily
nemá: položku jen potvrzuje a úhradu zařazuje v peněžním deníku.

V přehledu klikněte na **Druhy** a u druhu na **Účtování**. Profil má pět událostí:

| Událost | Co se nastavuje | Zápis |
|---|---|---|
| **Vznik** | účet položky a protiúčet, popis zápisu, výchozí dimenze nového dokladu | pohledávka MD účet položky / D protiúčet, závazek MD protiúčet / D účet položky |
| **Úhrada z banky** | peněžní účet (221 nebo jeho analytika) a popis zápisu | pohledávka MD banka / D účet položky, závazek MD účet položky / D banka |
| **Úhrada z pokladny** | peněžní účet (211 nebo jeho analytika) a popis zápisu | pohledávka MD pokladna / D účet položky, závazek obráceně |
| **Úrok splátky** | účet úroku (náklad u závazku, výnos u pohledávky) a popis | závazek MD úrok / D banka, pohledávka MD banka / D úrok; jen u rozdělené splátky |
| **Poplatek splátky** | účet poplatku (náklad u závazku, výnos u pohledávky) a popis | jako úrok |

Úrok a poplatek nemají peněžní stranu: peníze jdou podle kontace úhrady z banky.
Prázdný účet úroku a poplatku znamená výchozí účty 562 a 568 u závazku a 662 a 668
u pohledávky, v rámci pro nevýdělečné organizace 544 a 549, respektive 644 a 649.
Profil s účtem jiného typu (například výnos u závazku) aplikace odmítne. Podrobnosti
o rozdělených splátkách jsou v [§ 52.14.14.13](#52141413-uvery-a-leasing-jistina-urok-a-poplatek).

U úhrad je strana položky vždy účet položky, jinak by úhrada minula saldokonto;
aplikace jiný účet na této straně odmítne už při uložení profilu. Prázdný peněžní účet
znamená účet banky podle výpisu (221 s analytikou banky) nebo účet pokladny.

Účty musí být aktivní v účtové osnově a účtovatelné: syntetický účet s více
analytikami profil odmítne, vyberte analytiku. Účet položky u vzniku musí odpovídat
směru druhu (aktiva u pohledávky, pasiva u závazku) a protiúčet nesmí být saldokontní
účet 315 nebo 325.

Popis zápisu může obsahovat zástupné znaky `{title}` (popis položky), `{document_no}`
(číslo dokladu), `{partner}` (protistrana) a `{variable_symbol}`. Bez šablony má zápis
vzniku popis položky a zápis úhrady obvyklý popis bankovního pohybu.

Profil jde vypnout volbou **Profil platí**; vypnutý profil se neuplatní a položky
účtují jako bez profilu.

**Návrhy.** U vestavěných druhů okno nabízí nezávazný návrh kontace vzniku, například
nájemné závazek MD 518 / D 325, přijatá půjčka MD 261 / D 461, poskytnutá půjčka
MD 378 / D 261, kauce MD 378 / D 261 nebo MD 261 / D 379. Peníze půjčky a kauce jdou
přes 261 (peníze na cestě), bankovní pohyb pak zaúčtujete 261 proti 221. Návrh se
uloží, jen když kliknete na **Použít návrh** a profil uložíte; účty a analytiky se
mezi firmami liší, proto ho aplikace sama nikdy nepoužije. Chybí-li účty návrhu
v osnově nebo mají více analytik, okno na to upozorní.

**Odkud se kontace bere.** Pořadí je vlastní kontace položky, profil druhu, výchozí
kontace aplikace:

- **Vznik** se skládá po částech. Vyplněný účet položky a protiúčet na položce mají
  přednost, prázdné doplní profil druhu, bez profilu platí 315 nebo 325 a protiúčet
  je povinný. Položka bez profilu druhu proto účtuje stejně jako dřív.
- **Úhrady** se přebírají celé: vlastní kontace úhrady položky, jinak profil druhu,
  jinak 221 nebo 211.
- **Úrok a poplatek** stejně: vlastní účet položky, jinak profil druhu, jinak výchozí
  účet podle strany a účetního rámce.

Detail položky ukazuje v bloku **Účtování** pro každou událost, co se zaúčtuje,
s označením **Vlastní**, **Zděděno z druhu** (s odkazem na nastavení druhu) nebo
**Výchozí**. U konceptu je tam i náhled zápisu vzniku. Tlačítkem **Vlastní kontace**
nastavíte položce peněžní účet a popis úhrady z banky či z pokladny, u půjčky
a u položky s rozdělenými splátkami také účet úroku a poplatku. **Vrátit na
zděděnou** vlastní kontaci zruší. Vlastní kontaci úhrad jde nastavit konceptu
i potvrzené nebo zaúčtované položce, platí pro další úhrady. Kontaci vzniku nese
koncept v polích účtu a protiúčtu; zaúčtovanou položku mění **Přeúčtovat**, a to jen
dokud nemá úhradu.

Při zaúčtování z profilu si položka uloží účet a protiúčet, které se opravdu
zaúčtovaly, takže přeúčtování i saldokonto pracují se zaúčtovaným stavem. Změna
profilu nebo vlastní kontace platí jen pro další zaúčtování; existující zápisy se
nepřeúčtovávají. Do historie změn se zapisuje uložení profilu, změna vlastní kontace
a každé zaúčtování, které kontaci převzalo z profilu druhu nebo z vlastní kontace
úhrady (akce `other_item.posting_profile_applied` s událostí, druhem a zápisem).

Úhradu z pokladny zaúčtuje pokladní doklad s účelem Ostatní a protiúčtem na účet
položky; kontace úhrady z pokladny ukazuje účty, které má doklad použít.

Opakování přenáší vlastní kontaci úhrad zdrojové položky na každý vygenerovaný
koncept. Výchozí dimenze z profilu dostane jen nově pořízený doklad a jen u typů,
které ještě nemá vyplněné.

Běžným API tokenem a přes MCP server se profily druhů jen čtou (seznam druhů vrací `posting_profiles`,
`posting_suggestion` a `posting_component_defaults`, detail položky `posting_rules`
a `posting_overrides`). MCP server smí nastavit vlastní kontaci úhrad jen konceptu
(`posting_overrides` v založení nebo úpravě); profily druhů a kontace potvrzené
položky vyžadují webové rozhraní nebo API token s Plným zápisem a příslušnými právy.

#### 52.14.14.13 Úvěry a leasing: jistina, úrok a poplatek

Splátka úvěru, půjčky nebo leasingu obvykle obsahuje jistinu, úrok a případně poplatek.
Účetně jde o různé věci: jistina snižuje dluh, úrok a poplatek jsou náklad (u přijatého
úvěru) nebo výnos (u poskytnuté půjčky) období, kdy se platí.

**Částka položky je jistina.** Přijatý úvěr 100 000 Kč založte jako závazek druhu
Půjčka s částkou 100 000 Kč, například s účtem položky 461 (dlouhodobý úvěr) nebo 231
(krátkodobý) a protiúčtem 261 nebo 221. Vznik se zaúčtuje jen v jistině, úroky
a poplatky do předpisu nepatří. Poskytnutou půjčku vedete stejně jako pohledávku
(například MD 378 / D 261).

**Rozdělení splátek.** Akcí **Rozložit na splátky** (u uloženého kalendáře **Upravit** v jeho kartě) otevřete dialog splátek a zaškrtněte **Rozdělit splátky
na jistinu, úrok a poplatek**. Každá splátka pak má jistinu, úrok a poplatek a její
částka je jejich součet. Součet jistiny všech splátek musí odpovídat částce položky.
Rozdělit jde i jen některé splátky; nerozdělená splátka je celá jistinou.

**Výpočet splátek.** Zadejte roční úrokovou sazbu, počet splátek, četnost (měsíčně
nebo čtvrtletně), způsob splácení a první splatnost, případně poplatek ke každé
splátce, a klikněte na **Spočítat splátky**:

- **Anuitní** splácení má stejnou splátku jistiny a úroku, podíl úroku postupně klesá.
- **Lineární** splácení má stejnou jistinu, úrok klesá se zůstatkem.

Úrok období je zůstatek jistiny krát roční sazba děleno 12 (čtvrtletně 4), zaokrouhlený
na haléře. Součet jistiny vychází vždy přesně na částku položky; zaokrouhlení vyrovná
poslední splátka. Výpočet je jen návrh: řádky můžete upravit podle splátkového
kalendáře banky a kalendář pak uložte.

**Úhrada splátky.** Platba se rozdělí podle splátek: nejdřív úrok, potom poplatek
a nakonec jistina. Platba vyšší než splátka pokryje stejným pořadím další splátky,
platba nad zbytek všech splátek je přeplatek a aplikace ji odmítne. Párování z banky
zaúčtuje pohyb jedním zápisem se dvojicí řádků za každou složku. Pro přijatý úvěr
s výchozími účty:

| Složka | MD | D |
|---|---|---|
| Jistina | 461 (účet položky) | 221 |
| Úrok | 562 | 221 |
| Poplatek | 568 | 221 |

U poskytnuté půjčky je banka na straně MD a na straně D účet položky, 662 a 668.
Účty úroku a poplatku určuje vlastní kontace položky, účetní profil druhu nebo výchozí
účet ([§ 52.14.14.12](#52141412-ucetni-profily-druhu-a-vlastni-kontace)).

Pohyb, který už je zaúčtovaný, musí odpovídat rozdělení: jistina na účtu položky
a úrok a poplatek na jejich účtech aspoň ve výši úhrady. Jinak aplikace přiřazení
odmítne a ve zprávě uvede, kolik patří na který účet. Pokladní doklad nese jediný
protiúčet, proto úhradu rozdělené splátky přiřadíte z banky; hotovostní splátky veďte
jako nerozdělené.

**Saldo a stav splátek.** Saldo položky (Zbývá jistina) snižuje jen jistina, takže
odpovídá zůstatku účtu položky v deníku a v saldokontu. Detail ukazuje navíc **Zbývá
zaplatit vč. úroku a poplatku** a u každé úhrady její rozdělení. Stav splátky je
Uhrazeno, až když je zaplacený i úrok a poplatek. Výhled cash-flow počítá s celou
částkou splátky.

**Co aplikace neúčtuje.** Úrok se účtuje dnem úhrady. Úrok za období do rozvahového
dne, který se platí až po něm, zaúčtujte k uzávěrce ručně (například interním dokladem
jako dohadnou položku). Přeúčtování části dlouhodobého úvěru splatné do roka na
krátkodobý účet aplikace sama nedělá.

**Daňová evidence.** Rozdělení splátek slouží k přehledu splátek a výhledu cash-flow,
nic se neúčtuje. Úhrada přiřazená k položce snižuje zůstatek jen o jistinu; pohyb, který
nese i úrok, zůstává v peněžním deníku k zařazení
([§ 74](74_Danova_evidence.md)).

U přijatého úvěru v Kč má rozdělená splátka v daňové evidenci navíc sloupec **Daňově
uznatelný úrok**: část úroku splátky v Kč, která je daňovým výdajem (0 až úrok splátky).
Hodí se například u úvěru na automobil používaný i soukromě, kdy je daňovým výdajem jen
poměrná část úroku. Částka místo procenta zachytí přesně i zaokrouhlení, které má zůstat
nedaňové. Bankovní pohyb celý přiřazený k úvěru pak peněžní deník zařadí sám:

- jistinu jako nedaňový výdaj,
- zadanou uznatelnou část skutečně uhrazeného úroku jako daňový výdaj,
- zbytek úroku jako nedaňový výdaj.

Příklad: splátka 10 500,46 Kč (jistina 10 000 Kč, úrok 500,46 Kč) s uznatelným úrokem
400 Kč dá v peněžním deníku daňový výdaj 400 Kč a nedaňový výdaj 10 100,46 Kč. Částečná
úhrada splátky nese uznatelnou část poměrně k uhrazenému úroku a zaokrouhlení vyrovná
úhrada, která úrok splátky doplatí. Pohyb s nevyplněným údajem, s poplatkem (jeho daňovou
povahu aplikace nepředpokládá) nebo přiřazený k úvěru jen zčásti zůstává k ručnímu
zařazení. Prázdné pole a nula se liší: nula znamená, že celý úrok je nedaňový. Ruční
zařazení pohybu v peněžním deníku má přednost. Zrušení přiřazení úhrady zruší i odvozené
zařazení.

Kalendář se po první úhradě zamyká, uznatelný úrok ale jde doplnit nebo změnit tlačítkem
**Daňově uznatelný úrok** v kartě splátek i potom. Mění jen zařazení v peněžním deníku,
krytí splátek ani zůstatek úvěru ne. U úvěru s úhradou úroku v roce s dokončenou roční
uzávěrkou daňové evidence aplikace změnu odmítne, nejdřív vraťte uzávěrku do
rozpracovaného stavu. Podvojné účetnictví údaj nepoužívá.

**API a MCP.** Splátky v API nesou `principal_amount`, `interest_amount` a `fee_amount`
(v daňové evidenci i `deductible_interest_amount`, null = nevyplněno; samostatně ho mění
`PUT …/installments/deductible-interest`) a stav splátky zbytky po složkách. Úhrada nese jistinu v `amount`, úrok a poplatek
v `interest_amount` a `fee_amount` a celou platbu v `total_amount`, detail položky
`remaining_payment` a `has_split_installments`. MCP server zapíše rozdělený kalendář
nástrojem `set_other_item_installments`; úhrady a účtování se dělají ve webovém rozhraní.

### 52.14.15 Interní doklady

Agenda **Interní doklady** (menu **Účetnictví → Interní doklady**, hned pod
ostatními pohledávkami a závazky) je evidence interních dokladů s vlastní číselnou
řadou: zápočty pohledávek a závazků, přeúčtování, odpisy pohledávek, kurzové
rozdíly, opravy a dohadné položky. Interní doklad je hlavička nad ručním zápisem
deníku. Nese číslo, data, popis, partnera, přílohy a poznámku, zápis v deníku nese
kontaci.

Na záložce dokladů otevřete v liště **Zobrazení**. **Tabulka s formulářem** slouží ke kontrole rozpracovaných
dokladů vedle seznamu a **Formulář** zvětší prostor pro položky dokladu.
V obou pohledech lze **Uložit a nový** nebo přejít na sousední vyfiltrovaný doklad.

#### 52.14.15.1 Krok za krokem: rychlé zadání

1. Otevřete `Účetnictví → Interní doklady` a klikněte na **Nový interní doklad**.
   Stejný formulář otevře i položka **Interní doklad** v rychlém přidání (tlačítko **+**).
2. Vyberte šablonu: **Zápočet pohledávky a závazku** (MD 321 / D 311),
   **Přeúčtování**, **Odpis pohledávky** (MD 546 / D 311), **Kurzová ztráta**
   (MD 563 / D 311), **Kurzový zisk** (MD 311 / D 663) nebo **Dohadná položka**
   (MD 518 / D 389). Šablona předvyplní druh, popis a účty. Účty můžete přepsat,
   například na analytiku.
3. Vyplňte **Datum dokladu**, případně **Datum účetního případu** (výchozí je datum
   dokladu) a partnera.
4. Doplňte částku do prvního řádku. Řádek bez částky se dopočítá, takže u dvouřádkového
   případu píšete částku jen jednou. Tlačítko **Dorovnat** přidá řádek, který rozdíl
   stran vyrovná.
5. U zápočtu v části **Navázané doklady** vyhledejte vydanou a přijatou fakturu partnera.
6. Klikněte na **Uložit a zaúčtovat**. Nevyrovnaný nebo rozpracovaný doklad uložte
   tlačítkem **Uložit koncept**.

Formulář jde ovládat klávesnicí: Enter v částce posledního řádku přidá řádek,
Alt+N přidá řádek, Ctrl+S uloží koncept a Ctrl+Enter doklad zaúčtuje.

**Jak poznáte, že je hotovo:** Doklad je ve stavu **Zaúčtováno**, má číslo z řady ID
a v detailu odkaz na zápis deníku.

#### 52.14.15.2 Zaúčtování a číselná řada

Zaúčtování vytvoří ruční zápis deníku stejnou cestou jako formulář **Ruční zápis**:
platí kontrola MD = Dal, účty z účtové osnovy, otevřené účetní období a zámek
účtování k datu. Zápis je běžný ruční zápis, takže ho hlavní kniha, výkazy,
saldokonto i kontroly berou jako každý jiný. Číslo zápisu je číslo interního
dokladu, popis zápisu je popis dokladu.

Číslo se vydává až při zaúčtování z řady **Interní doklady a ruční zápisy (ID)**,
kterou sdílí i ruční zápisy s automatickým číslováním. Prefix, tvar čísla i další
číslo nastavíte v `Nástroje → Uzávěrka` v části **Číselné řady**. Koncept číslo nemá.

Navázané doklady se při zaúčtování přenesou do vazeb zápisu
([§ 52.14.7.4](#521474-vazba-na-doklad)). U zápočtu tak saldokonto obě faktury vyrovná
podle zápisu.

DPH řádky interní doklad nemá, stejně jako ruční zápis. Zdanitelné plnění patří do faktur.

Účtuje-li zaúčtovaný interní doklad na účty 381 až 385, ukáže detail panel **Časové rozlišení**. Z něj
založíte položku agendy [Časové rozlišení](125_Casove_rozliseni.md), která zápis naváže jako vznik a rozpouští
ho podle plánu.

#### 52.14.15.3 Seznam, filtry a export

Seznam ukazuje číslo, datum dokladu, popis s druhem, partnera, částku (součet strany MD)
a stav. Filtrovat jde podle stavu, druhu, partnera, období (datum dokladu od a do)
a textu (číslo, popis, partner, poznámka). Sloupce se řadí kliknutím na záhlaví.
Tlačítko **Export CSV** stáhne doklady podle aktuálních filtrů.

#### 52.14.15.4 Přeúčtování, storno, smazání a vazba na deník

- **Koncept** jde upravit i smazat.
- **Zaúčtovaný doklad** opravíte přes **Přeúčtovat** v jeho detailu. Upravte řádky
  kontace a ověřte, že součet MD odpovídá součtu Dal. Číslo dokladu, číslo zápisu
  a datum se zachovají. Původní kontaci najdete v detailu v části **Historie zápisu**.
- Přeúčtování vyžaduje otevřené a nezamčené účetní období. U zápisu z uzávěrky
  nebo dokladu v zápočtu detail vysvětlí důvod blokace. Pro opravu stornem otevřete
  **Stornovat**. Je-li doklad součástí zápočtu, opravte jej v agendě zápočtů.
- **Zaúčtovaný doklad** stornujete v jeho detailu tlačítkem **Stornovat**. Vznikne
  protizápis k zápisu dokladu a doklad přejde do stavu **Stornováno**. Do zamčeného nebo
  uzavřeného období storno nepůjde, zvolte datum v otevřeném období.
- **Chybný zaúčtovaný doklad** jde v otevřeném období smazat i se zápisem bez storna
  (viz [§ 52.14.15.7](#5214157-smazani-zauctovaneho-dokladu-a-uprava-poznamky)).
- Zápis interního dokladu nejde stornovat přímo v deníku, deník odkáže na detail dokladu.
  Smažete-li zápis v deníku, doklad se vrátí do konceptu a při novém zaúčtování dostane
  své původní číslo.
- V deníku má zápis interního dokladu u čísla odkaz **Interní doklad**, rozbalený zápis
  ukazuje odkaz na doklad.

Interní doklad jde vytvořit i nad existujícím ručním zápisem: v rozbaleném zápisu
deníku klikněte na **Vytvořit interní doklad**. Zápis se nezmění, jen dostane číslo
z řady ID, pokud žádné nemá (to jde jen u zápisu v otevřeném období). Zápis patřící
k zaúčtování faktury (převzatý předpis) interní doklad dostat nemůže. Zápis takového
dokladu nejde v deníku smazat, opravuje se stornem dokladu.

#### 52.14.15.5 Přílohy a oprávnění

Přílohy (dohodu o zápočtu, podklad k odpisu) připojíte v detailu dokladu v části
**Přílohy**. Ukládají se do Dokumentů ve složce *Interní doklady/rok/měsíc*.

Seznam a detail vidí uživatel s přístupem k účetnictví. Koncept zakládá a upravuje,
kdo smí zapisovat ruční zápisy; stejné oprávnění stačí na poznámku vystaveného dokladu,
změna popisu potřebuje navíc zápis do účetnictví. Zaúčtování, storno a vytvoření dokladu
nad ručním zápisem vyžadují oprávnění zaúčtovat v deníku. Pro přeúčtování je třeba
také oprávnění zapisovat do účetnictví. **Smazat i se zápisem** potřebuje
stejná oprávnění jako smazání zápisu v deníku.

#### 52.14.15.6 Návrh od AI asistenta

Interní doklad vám může připravit `Účetnictví → AI asistent`. Popište operaci vlastními
slovy, například „přeúčtuj 5 000 z 518 na 501". Asistent vrátí náhled dokladu s řádky MD
a D a součty, server ho zkontroluje stejnými pravidly jako zaúčtování ručního dokladu.
Po potvrzení vznikne koncept, nebo rovnou zaúčtovaný doklad, stejnou cestou jako z formuláře
**Nový interní doklad**. Podrobnosti v
[AI extrakci, § 25.3](25_AI_extrakce.md#253-krok-za-krokem-nastavit-poskytovatele-ai).

#### 52.14.15.7 Smazání zaúčtovaného dokladu a úprava poznámky

**Smazat i se zápisem** (v nabídce **…** detailu zaúčtovaného dokladu) odstraní chybný
doklad i jeho zápis v deníku. Storno ani protizápis nevznikne, doklad z účetnictví zmizí,
jako by nikdy nebyl zaúčtovaný. Smazání proběhne celé, nebo vůbec. Platí stejná pravidla
jako pro **Smazat** v deníku:

- zápis leží v **otevřeném** účetním období; po uzávěrce doklad stornujte,
- spadá-li zápis do **uzamčeného** data (typicky po podání přiznání k DPH), aplikace
  před smazáním ukáže varování a smazání proběhne až po vědomém potvrzení účetního,
- doklad není stornovaný a nevznikl nad existujícím ručním zápisem,
- řádky zápisu nejsou rozepsané na doklady v saldokontu ani spárované v okruhu párování
  a na zápis nenavazuje jiná agenda (například předpis nebo platba SVJ, společná alokace).

Když některé pravidlo smazání nedovolí, je akce neaktivní a po najetí myší ukáže důvod.
Pak doklad stornujte, nebo nejdřív zrušte to, co na něm stojí. Navázané doklady zápočtu
po smazání v saldokontu znovu ukážou původní zůstatek. Číslo z řady číselníku se vrátí
do řady, je-li poslední vydané. Číslo z řady ID, kterou sdílí i ruční zápisy, se nevrací
a v řadě zůstane mezera, stejně jako po smazání číslovaného ručního zápisu v deníku.
Smazání se zapíše do historie dokladu i do auditu deníku.

**Upravit poznámku** v detailu vystaveného dokladu doplní nebo změní poznámku u
zaúčtovaného i stornovaného dokladu, také po uzávěrce: poznámka se do účetnictví nepromítá.
U zaúčtovaného dokladu jde ve stejném dialogu změnit i **popis**. Popis je zároveň popisem
zápisu v deníku a změní se i tam, proto to jde jen v otevřeném období (stejně jako úprava
popisu zápisu tužkou v deníku). Řádky kontace, částky a data zůstávají zamčené, jejich
opravu řeší storno nebo smazání. Každá změna se zapíše do historie dokladu s hodnotou
před a po.

#### Kopírování interního dokladu

V detailu interního dokladu nebo v nabídce **…** v jeho řádku seznamu zvolte **Kopírovat**. Otevře se formulář nového interního dokladu s dnešním datem, převzatým popisem, partnerem a kontací. Upravte potřebné údaje a uložte koncept. Číslo dokladu se přidělí při jeho zaúčtování. Přílohy, vazby na ostatní doklady a účetní zápis zůstávají u původního dokladu.

#### 52.14.15.8 Krok za krokem: opakovaný interní doklad

Nájem, úroky z úvěru, měsíční daň z elektřiny, splátka leasingu nebo dohadná položka se
účtují každý měsíc stejně. Místo ručního kopírování si takový doklad nechte vytvářet sám.

1. Otevřete hotový interní doklad s kontací, který se má opakovat, a klikněte na
   **Opakovat**.
2. Zvolte četnost **měsíčně**, **čtvrtletně** nebo **ročně** a **den v měsíci**.
   Den 31 znamená poslední den měsíce, v únoru tedy 28. nebo 29.
3. Vyplňte **Od** a případně **Do**. Bez data konce se doklady vytvářejí, dokud
   opakování nepozastavíte.
4. Vyberte, co se má s vytvořeným dokladem stát: **Uložit jako koncept ke kontrole**,
   nebo **Rovnou zaúčtovat** (jen s oprávněním účtovat do deníku).
5. Nechte zaškrtnuté **Měsíc a rok v popisu měnit podle data dokladu**. Z popisu
   „Nájem kanceláře 01/2026“ pak vznikne „Nájem kanceláře 02/2026“ a tak dál.
6. Zkontrolujte náhled **Nejbližší doklady** a opakování uložte.

**Jak poznáte, že je hotovo:** Opakování je v záložce **Opakované** seznamu interních
dokladů s datem a popisem dalšího dokladu.

Doklady vytváří denní úloha `cron-generate-internal-documents` (doporučeně v 6:40,
viz [Po instalaci](05_Po_instalaci.md)). Vytvoří všechny doklady, jejichž den už nastal,
každý výskyt právě jednou: druhý běh ani ruční **Vytvořit splatné doklady** nic
nezdvojí. Když zaúčtování selže (například období je uzavřené nebo datum zamčené),
doklad zůstane jako koncept a důvod se ukáže červeně u opakování. Po odstranění příčiny
koncept zaúčtujte ručně.

V záložce **Opakované** jde opakování **Upravit** (název, den, konec, režim),
**Pozastavit**, **Obnovit** a **Smazat**. Četnost a začátek změnit nejde, pro jiný
rytmus opakování smažte a založte znovu. Už vytvořené doklady smazáním opakování
nezmizí. Opakované doklady jsou běžné interní doklady s číslem z řady, přílohami
a historií, stornují se a mažou stejně jako ostatní.

#### 52.14.15.9 Návrhy opakování z deníku

Po převodu dat z jiného systému bývají opakované zápisy jen v deníku jako ruční zápisy.
Záložka **Návrhy z deníku** v seznamu interních dokladů je najde sama: ruční zápis se
stejnými účty MD a D a podobným popisem, který se objevil aspoň **3 měsíce po sobě**
během posledních 13 měsíců. Mzdy, DPH, zápočty, časové rozlišení a odpisy mají vlastní
agendy a mezi návrhy nejsou.

Každý návrh ukazuje účty, počet měsíců, poslední částku (s upozorněním **částka se
mění**, když se lišila) a odkaz na poslední zápis v deníku.

1. Otevřete `Účetnictví → Interní doklady`, záložku **Návrhy z deníku**.
2. U návrhu klikněte na **Udělat z toho opakovaný doklad**. Formulář má předvyplněný
   den v měsíci podle posledních zápisů a začátek od dalšího měsíce.
3. Zkontrolujte částku a režim a uložte. Návrh zmizí a opakování je v záložce
   **Opakované**.

Návrh, který opakovat nechcete (jednorázová série, končící smlouva), skryjte tlačítkem
**Nenabízet**. Stejné návrhy ukazuje i [měsíční kontrola](62_Mesicni_kontrola.md#6269-kontroly-po-prevodu-dat)
jako informaci **Opakované ruční zápisy**.

### 52.14.16 Jednoduchý zápis po dvojicích

Firma si může zvolit **jednoduchý (párový) zápis**. Deník pak neukládá jeden zápis se všemi účty, ale zápis složený
z **dvojic**: každá dvojice je jeden účet MD proti jednomu účtu Dal se stejnou částkou. Faktura se sazbami 21 % a 12 %
se tak zapíše jako čtyři dvojice (311/602, 311/343.200, 311/604, 311/343.200) a hromadná platba jako dvojice
321/221 za každou uhrazenou fakturu. Obraty účtů, rozvaha, výsledovka, předvaha a přiznání k DPH vycházejí stejně jako
při složeném zápisu, mění se jen tvar zápisu a jeho zobrazení. Firma, která volbu nezapne, účtuje složeným zápisem
a nepozná žádnou změnu.

#### 52.14.16.1 Krok za krokem: zapnout jednoduchý zápis

Formu zápisu mění **správce firmy** na stránce `Nástroje → Uzávěrka` v bloku **Forma účetního zápisu**
([§ 72.8](72_Uzaverka.md#728-krok-za-krokem-ciselne-rady-a-nastaveni-uzaverky)).

1. Klikněte na **Změnit formu zápisu**.
2. Zvolte **Jednoduchý zápis (po dvojicích)** a datum **Platí od**. Datum musí ležet v otevřeném a nezamčeném účetním
   období, předvyplněný je první den období. Rozhoduje datum zápisu, ne datum jeho pořízení.
3. Použijte **Spustit náhled**, pokud je datum účinnosti dnes nebo dřív. Náhled převodu nanečisto spočítá, kolik zápisů od zvoleného data se rozdělí na dvojice
   automaticky, kolik se zobrazí po dvojicích beze změny dat, kolik zůstane složených (M : N) a kolik se nezmění vůbec
   (uzavřené období, vazby na úhrady, mzdy). Do výsledku vstupují i už zaúčtované zápisy s pozdějším datem.
4. Klikněte na **Uložit změnu formy**. Změna je v auditním logu (`accounting.entry_form_changed`) a v historii formy.

Budoucí účinnost lze naplánovat bez náhledu. Uložením změny se na pozadí prověří už zaúčtované zápisy
od data účinnosti. Způsobilé zápisy se přepíšou na dvojice. Zápisy M : N zůstanou v seznamu k ručnímu řešení.

Zpět na složený zápis jde přejít stejným postupem. Zápisy, které už jsou po dvojicích, zůstanou po dvojicích.

Tlačítko **Uložit a zaúčtovat** v editorech vydané a přijaté faktury je volba instalace (konfigurace
`accounting.save_and_post`, proměnná prostředí `MYINVOICE_ACCOUNTING_SAVE_AND_POST=1`), ve výchozím stavu vypnutá.
Zaúčtování z detailu dokladu funguje vždy.

Instalace může mít jednoduchý zápis jako **výchozí formu nových firem** (konfigurace `accounting.default_entry_form`,
proměnná prostředí `MYINVOICE_ACCOUNTING_DEFAULT_ENTRY_FORM=single`). Firma, která pak vstoupí do podvojného
účetnictví (založení, převod z jiného programu, aktivace účetnictví), účtuje po dvojicích od začátku, pro všechna
data. Stávající firmy a firmy, které už mají zápisy v deníku, se nezmění.
Obnova firmy z Kompletního exportu dat MyÚčta se výchozí formou instalace neřídí: zachová formu zápisu zdroje
včetně historie formy, čísel dvojic, storen dvojic a posouzení zápisů bez dvojic. Export bez historie formy je
celý ve složeném zápisu. Má-li cílová firma vlastní, jinou volbu formy, obnova skončí chybou a nic nezapíše.
Jednoduchý zápis mají obchodní společnosti, podnikatelé a společenství vlastníků jednotek. Spolky a ostatní neziskové organizace ho zatím nemají.

#### 52.14.16.2 Krok za krokem: ruční zápis po dvojicích

Má-li firma k datu zápisu jednoduchý zápis, místo tabulky řádků vidíte **Dvojice**.

1. V ručním zápisu vyplňte **Účet MD**, **Účet Dal**, **Částku** a volitelně **Text** dvojice a středisko.
2. Další dvojici přidáte tlačítkem **Přidat dvojici**, dvojici odeberete křížkem.
3. Zápis je vyrovnaný vždy, takže se nezobrazuje rozdíl stran, jen součet dvojic.
4. Klikněte na **Zaúčtovat**.

Změníte-li datum na období s jinou formou zápisu, rozepsané řádky se převedou na dvojice a zpět, kde je převod
jednoznačný. Středisko a dimenze dvojice se zapíší na oba její řádky, i na saldokontní účet (311, 321, 331, 211…),
takže předvaha a rozvaha po středisku jsou po dvojicích vyrovnané. Totéž platí pro automatické zápisy z dokladů:
saldokontní strana dvojice nese středisko, zakázku a dimenze řádku dokladu, ke kterému patří. **Kopírovat jako nový**, **Uložit a nový** i nový
zápis ze šablony nesou dvojice.

V dialogu **Návrh zaúčtování** otevře **Upravit návrh** řádky s čísly dvojic,
střediskem každé strany a společným textem dvojice. Pokud dimenze dokladu
automaticky mění rozúčtování, upravíte podkladové řádky. Výsledné dvojice se
spočítají při zaúčtování.

Server odmítne dvojici, která nemá účet MD, nemá účet Dal, má oba účty stejné nebo má nulovou či zápornou částku.
Hláška ukazuje číslo dvojice:

<!-- cols: 34 66 -->
| Hláška | Význam |
|---|---|
| Dvojici chybí účet MD / Dal | Doplňte chybějící účet. |
| Účet MD a účet Dal dvojice musí být různé | Dvojice se stejnými účty nemá účetní smysl. |
| Částka dvojice musí být kladná | Zápornou částku vyjádřete červeným stornem, nikoli znaménkem. |
| Zápis nejde jednoznačně rozdělit na dvojice | Řádky s více účty na obou stranách zadejte po dvojicích. |
| Firma k datu zápisu účtuje složeným zápisem | Zápis nemůže mít dvojice, použijte řádky. |

Interní doklad ve firmě s jednoduchým zápisem posílá řádky jako dnes a server je při zaúčtování rozdělí na dvojice,
kde je rozdělení jednoznačné (jedna strana má jediný řádek, nebo si částky odpovídají). Zápis s více účty na obou
stranách odmítne a doklad je třeba rozdělit.

#### 52.14.16.3 Šablony po dvojicích

V `Účetnictví → Šablony` firma s jednoduchým zápisem edituje šablonu po dvojicích: **Účet MD**, **Účet Dal**,
výchozí částka, text a středisko. Starší řádkovou šablonu převede tlačítko **Převést na dvojice**, pokud je párování
jednoznačné. Šablona po dvojicích vloží do ručního zápisu rovnou dvojice. CSV import mzdové rekapitulace
vyplní řádky a v jednoduchém zápisu se převedou na dvojice podle stejného pravidla.

#### 52.14.16.4 Deník, opis účtu a export

- V rozbaleném zápisu je tabulka **Dvojice zápisu** s číslem, účty, částkou a textem. Stornovaná nebo přeúčtovaná
  dvojice odkazuje na opravný zápis.
- Automatický zápis dokladu, který nejde jednoznačně rozdělit na dvojice, se do deníku nezapíše: doklad zůstane
  nezaúčtovaný v [K doúčtování](54_Rucni_fronta_doctovani.md) s chybou, že zápis nejde rozložit na dvojice, a zaúčtujete
  ho ručně po dvojicích nebo upravíte předkontaci. Ostatní doklady téhož běhu automatiky se zaúčtují.
- Starší zápis, který nejde jednoznačně rozdělit (M : N), má v seznamu odznak **M : N**. Filtr **Dvojice** vybere jen
  tyto zápisy k ruční úpravě. Filtr se nabízí jen firmě, která jednoduchý zápis používá.
- **Opis účtu** ukazuje u řádku z dvojice jediný protiúčet. Starší složený zápis 1 : N se v opisu zobrazí rozložený na
  pohyby (odznak **rozloženo**) a data zůstanou beze změny; zápis M : N zůstane v původním tvaru s odznakem **M : N**.
  Podle protiúčtu jde opis filtrovat a sčítat ([§ 55.8.5](55_Hlavni_kniha.md#5585-opis-uctu)).
- **Export deníku** má ve firmě s jednoduchým zápisem jeden řádek na dvojici (číslo, účet MD, účet Dal, částka, text).
  Zápisy M : N zůstávají v původním tvaru s označením. Limit 5 000 zápisů se nemění.
- **Cash flow** počítá u zápisů po dvojicích tok podle protiúčtu dvojice ([§ 70.5.2](70_Vykazy_podle_paragrafu_18.md#7052-prehled-o-peneznich-tocich)).

#### 52.14.16.5 Storno a přeúčtování dvojice

V tabulce **Dvojice zápisu** zaškrtněte dvojice a použijte lištu akcí:

- **Přeúčtovat dvojici** (právě jedna vybraná dvojice) změní účty MD a Dal při zachované částce. V otevřeném
  nezamčeném období se dvojice přepíše na místě a původní obsah zůstane v historii zápisu. V zamčeném datu s daňově
  neutrální změnou se použije stejná cesta jako u přeúčtování dokladu. Jinak vznikne opravný zápis se stornem dvojice
  a novou dvojicí. Po uložení aplikace řekne, která cesta se použila.
- **Storno dvojice** (jedna nebo víc vybraných dvojic) vytvoří opravný zápis se zrcadlem dvojic. Původní zápis zůstane
  nestornovaný. Pozdější storno celého zápisu zrcadlí jen dvojice, které ještě stornované nejsou, a stornuje i nové
  dvojice z přeúčtování opravným zápisem, takže storno vždy zruší celý doklad.

U zápisů vzniklých zaúčtováním dokladu (faktura, banka, pokladna) jde dvojici **jen přeúčtovat**, protože čisté
storno dvojice by rozešlo zápis s dokladem. Čisté storno dvojice je jen u ručních a interních zápisů. U mzdových
zápisů, stornovaných zápisů a protizápisů se obě akce nenabízejí.

### 52.14.17 Hromadné přeúčtování dokladů

**Účetnictví → Přeúčtovat doklady.**

Kdy to potřebujete: stejný účet je chybně na desítkách až stovkách dokladů. Například
přijaté faktury jednoho dodavatele se celý rok účtovaly na 518100 a patří na 518300,
část tržeb má být místo na 602100 na 602200, nebo platby zaúčtované z banky přímo na
315001 patří na 315002. Hromadné přeúčtování dělá totéž co **Přeúčtovat** na jednom
dokladu ([§ 52.8](#528-krok-za-krokem-preuctovani-z-dokladu)), jen pro všechny doklady
podle filtru najednou.

Postup krok za krokem, co se stane s jednotlivými druhy dokladů a proč se doklad vynechá,
je v [§ 52.8.1](#5281-krok-za-krokem-hromadne-preuctovani-dokladu). Přeúčtovat jde jen
výsledek dokončeného běhu nanečisto, který se ještě neprovedl. Doklad, jehož zaúčtování
se od běhu nanečisto změnilo, se vynechá.

Pravidla:

- Najednou jde přeúčtovat nejvýš 500 dokladů. Větší výběr rozdělte podle období.
- U vydaných a přijatých faktur jde měnit účet, na který vedou položky dokladu
  (výnos, náklad, majetek), a závazek nebo pohledávku dokladu (321, 325, 311 a jejich
  analytiky). Nový účet se zapíše i na položky, resp. do protiúčtu položek, takže ho další
  úprava faktury nevrátí. Závazek nebo pohledávku jde přeúčtovat jen u neuhrazeného
  dokladu a jen na účet, který by šel nastavit na kartě partnera. Uhrazený doklad se
  vynechá, úhrada leží na původním účtu. DPH a zaokrouhlení se mění úpravou dokladu
  nebo předkontace.
- U bankovního pohybu se nemění bankovní účet pohybu (221).
- Ruční zápisy, interní doklady a pokladní doklady se přeúčtují **jen opravou zápisu**,
  i když zvolíte storno: mění se jen účet na řádcích, částky, dvojice, texty i dimenze
  řádků zůstávají. U interního dokladu se nový účet zapíše i do jeho řádků. U pokladního
  dokladu jde měnit jen jeho protiúčet (ne pokladní účet 211 ani účty z předkontace)
  a jen u dokladu, který neuhrazuje fakturu. Zápis v uzavřeném období, zápis patřící ke
  skupině zaúčtování dokladu a v zamčeném datu změna s daňovým dopadem se vynechají.
- DPH se přeúčtováním nemění, stejně jako u jednotlivého **Přeúčtovat**.
- Spustit přeúčtování smí jen správce firmy (a superadmin), na stránce **Přeúčtovat doklady**
  i operací **Přeúčtovat účet** v hromadných akcích, nad doklady i nad položkami. Přepisuje
  už zaúčtované zápisy, proto ho žádná jiná role nedostane, ani v editoru rolí. API token
  hromadné přeúčtování nespustí.
- Každý přeúčtovaný doklad má v historii záznam s číslem běhu.

### 52.14.18 Hromadné akce v seznamech

**Účetní deník, Vydané faktury, Přijaté faktury, Banka → Všechny pohyby nebo K zaúčtování → … → Hromadné akce.**

Postup je v [§ 52.8.2](#5282-krok-za-krokem-hromadne-akce-v-seznamech). Všechny operace běží stejně: běh nanečisto, provedení přesně jeho výsledku bez ručně vyřazených záznamů a vrácení. Každý záznam se mění touž cestou jako úprava jednoho záznamu v aplikaci, se stejnými kontrolami.

Pravidla společná všem operacím:

- Najednou jde zpracovat nejvýš 500 záznamů, ručně vybraných nebo všech podle filtru seznamu. Větší výběr akce odmítne.
- Výběr platí jen pro aktuální firmu. Obsahuje-li záznam jiné firmy, akce se nespustí.
- Ve firmě běží najednou jen jedna hromadná akce nebo hromadné přeúčtování.
- Provedení zpracuje jen záznamy, které se od běhu nanečisto nezměnily. Vrácení vrátí jen záznamy, které od provedení nikdo nezměnil.
- Úloha běží za uživatele, který ji spustil, a s jeho právy. Ztratí-li mezitím právo nebo přístup k firmě, úloha se nespustí.
- Každá provedená změna i vrácení má v auditní stopě záznam s číslem úlohy, operací a stavem před a po.

**Přeúčtovat účet** se řídí pravidly hromadného přeúčtování ([§ 52.14.17](#521417-hromadne-preuctovani-dokladu)), jen zápisy vybírá z vybraných dokladů nebo zápisů.

**Nastavit dimenze:**

<!-- cols: 26 74 -->
| Režim | Co udělá |
|---|---|
| **Přepsat** | Nastaví zvolenou hodnotu. Na hlavičce dokladu zruší i vlastní hodnoty a rozpad téhož typu na položkách, takže celý doklad nese jednu hodnotu. |
| **Jen kde je prázdné** | Doplní hodnotu jen tam, kde typ nemá hodnotu ani rozpad. Vyplněnou hodnotu ponechá. |
| **Vymazat** | Hodnotu i rozpad typu odebere. |
| **Beze změny** | Typ se nemění. |

- **Hlavička dokladu** se do deníku promítne na všechny řádky zápisu dokladu i na zápisy jeho úhrad a zápočtů, stejně jako panel **Dimenze** na detailu dokladu. **Jen položky** se v deníku promítnou jen na nákladové a výnosové řádky. Rozvahové řádky (311, 321, 343) hodnotu položek nedostanou.
- U zápisů v deníku se dimenze mění přímo na řádcích, jako úprava dimenzí řádků v detailu zápisu. Pole **Jen řádky na účtech začínajících** omezí změnu na řádky s účtem začínajícím některým ze zadaných čísel.
- Vynechá se záznam, jehož zápis leží v uzavřeném účetním období nebo v období se zmrazenými dimenzemi (uzavřené knihy), a změna, po které by řádek porušil pravidlo povinné dimenze ([Dimenze](114_Dimenze.md)). Povinné dimenze se ověřují na řádcích zápisu dokladu i na zápisech jeho úhrad a zápočtů, které změna hlavičky přepíše. Běh nanečisto takové záznamy ukáže s důvodem, provedení je nezmění.
- Změna účtotvorné dimenze, která by přesunula řádek na jiný analytický účet, se vynechá. Doklad je potřeba přeúčtovat.
- Vrácení obnoví přesně předchozí hodnoty, i to, že typ hodnotu neměl, a rozpady. Obnoví i hodnoty, které jste před provedením zadali na řádcích v deníku a provedení je přepsalo. Je-li dimenze mezitím povinná a řádek živého zápisu ji předtím neměl, doplní se z vráceného dokladu; nemá-li ji ani doklad, záznam se nevrátí. Doklad, který se od provedení znovu zaúčtoval, se nevrátí taky.

**Změnit předkontaci:**

- Nastaví předkontaci všem běžným položkám vydaných a přijatých faktur. Účet položky a protiúčet, které předkontace určuje, se z položky odeberou, aby předkontace platila. Položka s vlastním účtem nákladu (například 582.000 nebo 511.200) tak dostane účet nákladu předkontace (například 518.000). Stranu, kterou předkontace neurčuje, položka ponechá.
- Uhrazený i částečně uhrazený doklad zůstává na závazku nebo pohledávce svého zápisu, i když nová předkontace uvádí jiný: úhrada leží na původním účtu a přesun by saldo rozdělil na dva účty. Totéž platí při každém dalším zaúčtování uhrazeného dokladu, například po změně karty partnera.
- Zaúčtovaný doklad se zaúčtuje znovu z dokladu, stejně jako **Přeúčtovat** na detailu ([§ 52.14.9.2](#521492-preuctovani-z-dokladu-sekce-zauctovani)): v otevřeném období oprava na místě, v uzavřeném nebo zamčeném podle **Způsobu změny** vynechání, nebo storno a nový zápis. Nezaúčtovaný doklad dostane jen novou předkontaci.
- Stornovaný doklad a nezaúčtovaný doklad v uzavřeném období se vynechají. Vystavenou fakturu mění jen role s právem upravit vystavenou fakturu, znovu zaúčtovat jen role s právem zaúčtovat.
- DPH se nemění. V období, za které je podané přiznání k DPH nebo kontrolní hlášení (u přijaté faktury období odpočtu), se zápis přepíše na místě jen jako přesun mezi účty bez daňového dopadu, stejně jako při přeúčtování v zamčeném datu. Jinak se doklad vynechá s důvodem **Podané období DPH**, i když zámek k datu někdo posunul zpět.

**Změnit poznámku:**

- Mění poznámku nad položkami nebo pod položkami vydaných a přijatých faktur. **Přepsat** nahradí celý text, **Připojit na konec** přidá text na nový řádek za stávající, **Vymazat** text odebere. Text má nejvýš 2 000 znaků.
- Každý doklad se uloží jako tlačítkem **Uložit** v editoru, se stejnými kontrolami a záznamem v historii dokladu. Částky, položky ani zaúčtování se nemění.
- Koncept změní každý, kdo smí doklad upravit. Doklad mimo koncept se změní jen se zaškrtnutou volbou **Upravit i vystavené doklady** a se stejnými právy jako **Upravit vystavený doklad**: vydanou fakturu správce firmy nebo role s právem upravit vystavenou fakturu, přijatou jen správce. Úprava vystavené faktury, stejně jako v editoru, obnoví údaje odběratele a dodavatele na dokladu a vytvoří nové PDF. Stornovaný doklad se nemění.
- Doklad v uzavřeném účetním období se vynechá. Přebití uzavřeného období hromadná akce nenabízí, takový doklad upravte jednotlivě.
- Vrácení obnoví původní text, jen když poznámku ani stav dokladu od provedení nikdo nezměnil.

**Opravit variabilní symbol:**

- Mění variabilní symbol bankovních pohybů, například když plátce symbol nezadal a číslo faktury napsal do zprávy pro příjemce. Nový symbol je **Stálá hodnota**, nebo **Podle vzoru** z číslic a značek:

<!-- cols: 22 78 -->
| Značka | Co se doplní |
|---|---|
| `{ss}` | specifický symbol pohybu |
| `{ks}` | konstantní symbol pohybu |
| `{vs}` | dosavadní variabilní symbol |
| `{zprava}` | číslo ze zprávy pro příjemce: první skupina 2 až 10 číslic, která není částí data, času ani částky |

- Data (03.11.2026, 3. 11., 2026-11-03), časy a částky s desetinnou částí se ve zprávě přeskakují. U zahraniční platby, jejíž zpráva začíná datem kurzu, se tak vezme až číslo faktury.
- **Maska čísla ve zprávě** (nepovinná, jen se značkou `{zprava}`) určí podobu hledaného čísla: `?` je jedna číslice, `*` libovolný počet číslic, ostatní číslice musí sedět. `2026?????` vezme první devítimístné číslo začínající 2026, `?????????` první devítimístné číslo, `2610*` první číslo začínající 2610.
- Výsledek musí být platný variabilní symbol: jen číslice, nejvýš 10. Jinak se pohyb vynechá s důvodem.
- Symbol se změní jen u pohybu, který ještě nic nevyřídil: nespárovaný, neignorovaný, bez úhrady faktury, přijaté faktury, ostatní položky nebo mzdy a bez zápisu v deníku. Spárovaný nebo zaúčtovaný pohyb se vynechá, nejdřív zrušte spárování nebo zaúčtování.
- Po změně symbolu se pohyb hned znovu automaticky páruje, stejně jako tlačítkem **Přepárovat** u výpisu, a podle nastavení firmy se po spárování zaúčtuje. Sloupec **Před a po** ukazuje nový symbol i stav spárování.
- Vrácení obnoví původní symbol, jen když pohyb zůstal nespárovaný. Spárovaný pohyb vrácení vynechá, nejdřív zrušte spárování.
- Výběr podle filtru i ručně vybrané pohyby platí jen pro výpisy aktuální firmy.
- Variabilní symbol faktur hromadné akce nemění: u vydané faktury je to číslo dokladu, u přijaté interní číslo z číselné řady.

**Smazat:**

<!-- cols: 30 70 -->
| Záznam | Co se stane |
|---|---|
| Koncept vydané nebo přijaté faktury | Smaže se jako tlačítkem **Smazat** na dokladu. |
| Vystavená vydaná faktura | Smaže ji jen správce firmy a jen mimo zákonnou lhůtu archivace; zaúčtovaný zápis se přitom stornuje. Jinak se vynechá s důvodem. |
| Přijatá faktura mimo koncept | Vynechá se. Přijatý nebo zaúčtovaný doklad se stornuje na detailu. |
| Zápis v deníku v otevřeném a nezamčeném období | Smaže se jako v detailu zápisu. Zápis faktury nebo přijaté faktury tím vrátí doklad mezi nezaúčtované. |
| Zápis v uzavřeném období, v zamčeném datu nebo stornovaný | Podle volby **Přeskočit** se vynechá, podle volby **Stornovat** se stornuje, když to období dovolí. |

- Hromadné smazání nikdy nepřebije ochranu, kterou u jednoho záznamu přebíjí jen vědomé potvrzení: vynucené smazání správcem, zásah do zamčeného období ani zákonnou lhůtu archivace. Takové záznamy smažte jednotlivě.
- Převzaté doklady (import z jiného programu) se mažou podle stejných pravidel jako ostatní.
- Smazání vrátit nejde. Provedení vyžaduje opsat počet záznamů, které se smažou.

**Oprávnění:** Hromadné akce spustí správce firmy a role s právem **Hromadné změny dokladů a zápisů** (skupina Účetnictví). Systémové role správců ho mají, účetní a vlastní role ho dostanou v editoru rolí. Právo jen otevírá hromadný mechanismus: k nastavení dimenzí je potřeba zápis do účetnictví, ke smazání právo smazat fakturu, přijatou fakturu nebo zápisy v deníku, ke změně předkontace a poznámky právo upravovat doklady, k opravě variabilního symbolu právo párovat bankovní pohyby. Operaci **Přeúčtovat účet** smí jen správce firmy ([§ 52.14.17](#521417-hromadne-preuctovani-dokladu)). Bez práv nabídka **Hromadné akce** v seznamu není. API token hromadné akce nespustí, přes API jde jen číst jejich stav a výsledek.

### 52.14.19 Členění DPH a položky dokladů

Postup je v [§ 52.8.3](#5283-krok-za-krokem-cleneni-dph-a-polozky-dokladu). Platí pravidla společná všem hromadným akcím ([§ 52.14.18](#521418-hromadne-akce-v-seznamech)) a k nim:

**Položky dokladů:**

- Seznam ukazuje položky vydaných, resp. přijatých faktur aktuální firmy napříč doklady, nejnovější doklady první. Stornované doklady, textové řádky a slevové řádky v něm nejsou.
- Text se hledá jako souvislá část popisu bez ohledu na velikost písmen a diakritiku. Ve velkém množství dokladů se slova hledaného textu dohledávají v rejstříku slov, proto text zadávejte od začátku slova (`poplatek`, ne `platek`). Slova kratší než tři znaky rejstřík nezná, ta se porovnají jen jako část popisu.
- Filtr **Členění DPH** porovnává vlastní kód položky. **Bez vlastního kódu** najde položky, které přebírají kód hlavičky dokladu.
- Výběr je ruční seznam položek, nebo všechny položky podle filtru, nejvýš 500. Položka jiné firmy výběr odmítne.
- Záznamem hromadné akce je doklad: změní se na něm všechny vybrané položky najednou a doklad se jednou uloží, přepočte a případně přeúčtuje. Ostatní položky dokladu se nemění. Vyřadit z provedení jde celý doklad.

**Změnit členění DPH:**

- Mění kód členění DPH položky. Podle něj evidence DPH zařadí položku na řádek přiznání a do oddílu kontrolního hlášení ([§ 41.13.11](41_Vykazy_DPH.md#411311-rucni-volba-klasifikace)). Kód hlavičky dokladu se dopočítá z položek stejně jako při uložení faktury.
- Kód `mimo` (mimo předmět DPH) nemá řádek přiznání ani oddíl KH. Platí pro vydané i přijaté doklady.
- Sazbu DPH jde měnit jen nad vybranými položkami. Částky se přepočtou jako při změně sazby v editoru faktury: u dokladu s cenami s DPH zůstane cena s DPH a dopočítá se základ, jinak zůstane základ a dopočítá se daň. Běh nanečisto ukáže částky položek i součet dokladu před a po.
- Doklad se uloží touž cestou jako tlačítko **Uložit** v editoru, s právy uživatele, který akci spustil: přepočtou se položky, součty a rekapitulace DPH, vystavené faktuře se znovu vytvoří PDF a zaúčtovaný doklad se přeúčtuje v otevřeném období. Vystavenou fakturu mění jen role s právem upravit vystavenou fakturu, přeúčtování vyžaduje právo zaúčtovat. U přijaté faktury se změna samotného kódu provede opravou DPH zařazení (právo **Změnit DPH zařazení přijaté faktury**), změna sazby nebo účtu vynucenou úpravou dokladu, kterou smí jen správce firmy.
- **Podané období DPH se nemění nikdy.** Doklad, jehož období (u vydaného dokladu DUZP, u přijatého období odpočtu) pokrývá podané přiznání k DPH nebo kontrolní hlášení, u dokladu s OSS položkou i podané OSS přiznání, se vynechá s důvodem **Období DPH je podané**, a to i pro správce firmy. Právo správce měnit jednotlivý doklad v podaném období pro hromadnou akci neplatí. Opravu podaného období řešte opravným nebo dodatečným tvrzením. Koncept do výkazů nevstupuje, proto se mění.
- Vynechá se také doklad v uzavřeném účetním období nebo v zamčeném datu ([§ 52.14.10](#521410-zamek-uctovani-k-datu)), přijatý doklad s rozpisem DPH (zařazení určují části rozpisu, změňte ho v detailu dokladu) a položka v režimu OSS (do tuzemského přiznání nevstupuje, zařazení se mění hromadnou změnou OSS).
- Vrácení obnoví u položek předchozí kód, sazbu i částky a doklad znovu uloží a přeúčtuje. Kdyby uložení předchozí stav přesně neobnovilo, doklad zůstane beze změny a vrácení ho vypíše jako chybu.

**Přeúčtovat účet nad položkami** nastaví vybraným položkám vlastní účet výnosu (vydaná faktura) nebo nákladu (přijatá faktura) a doklad uloží touž cestou jako editor, zaúčtovaný doklad se přeúčtuje. Volitelné pole **Z účtu** omezí změnu na položky, jejichž účet tímto číslem začíná. DPH se nemění.

**Nastavit dimenze nad položkami** změní dimenze jen vybraným položkám, stejně jako volba **Jen položky** nad doklady. Rozpad dimenze na vybrané položce volba **Vymazat** neodebere, upravte ho v detailu dokladu.

**Oprávnění:** stejná jako u ostatních hromadných akcí. Kromě práva **Hromadné změny dokladů a zápisů** je potřeba právo upravovat vydané, resp. přijaté faktury (u přijatých stačí právo opravit DPH zařazení). Seznam položek vidí, kdo smí číst vydané, resp. přijaté faktury.

## 52.15 Související kapitoly

- [Průvodce účetního](50_Pruvodce_ucetniho.md) - jak se zápisy tvoří a kdy co dělat
- [Automat](53_Automat.md) a [K doúčtování](54_Rucni_fronta_doctovani.md) - automatické zápisy a nezaúčtované případy
- [Hlavní kniha](55_Hlavni_kniha.md) a [Obratová předvaha](56_Obratova_predvaha.md) - sestavy ze zápisů deníku
- [Měsíční kontrola](62_Mesicni_kontrola.md) - zámek účtování k datu
- [Uzávěrka](72_Uzaverka.md) - období a znovuotevření knih
- [Účtový rozvrh](66_Ucetni_osnova.md) a [Předkontace](73_Ucetni_nastroje.md#735-krok-za-krokem-predkontace)
- [Banka](29_Banka.md), [Pokladna](32_Pokladna.md), [Faktury](14_Faktury.md), [Přijaté faktury](23_Prijate_faktury.md) - zdroje zápisů
- [Forma účetního zápisu](72_Uzaverka.md#728-krok-za-krokem-ciselne-rady-a-nastaveni-uzaverky) - zapnutí jednoduchého zápisu od data
