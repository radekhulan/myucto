# 51. Přehled firem

> Rozcestník pro účetní kancelář nebo jiného uživatele s přístupem k více firmám. Na jedné stránce vidíte termíny a resty všech firem a jedním kliknutím se dostanete tam, kde je potřeba zasáhnout.

## 51.1 Kdy to potřebujete

Kapitolu otevřete, když:

- začínáte pracovní den a chcete vědět, která firma má nejbližší daňový termín,
- hledáte firmu, ve které zbývá nejvíc nezaúčtovaných dokladů nebo nespárovaných plateb,
- potřebujete rychle přepnout do jiné firmy rovnou do správné agendy,
- chcete před termínem DPH zkontrolovat, jestli některá firma nemá akutní problém.

Položka se v menu zobrazí jen tehdy, když máte k dispozici více firem. Stránka nic neúčtuje a nepřepočítává doklady. Skládá aktuální provozní ukazatele ze všech povolených firem.

## 51.2 Než začnete

1. **Přístup k více firmám.** Vidíte jen firmy, ke kterým máte přiřazení a účinné oprávnění. Přiřazení spravuje správce v `Systém → Firmy`.
2. **Podvojné účetnictví.** Pruh **Akutní kontroly** (viz [§ 51.4](#514-krok-za-krokem-kontrola-akutnich-nalezu)) se zobrazuje jen u firem s podvojným účetnictvím. Ostatní ukazatele ukazuje přehled i u firem v daňové evidenci.

## 51.3 Krok za krokem: denní průchod firmami

1. Otevřete `Systém → Přehled firem`.
2. Podívejte se na dlaždice nahoře. Ukazují, kolik firem má po termínu **DPH**, **Kontrolní hlášení**, **Souhrnné hlášení**, **JMHZ** nebo **Daň z příjmů**, kolik jich dluží daň a komu se blíží termín. Klikněte na dlaždici a v seznamu zůstanou jen tyto firmy, dalším kliknutím filtr zrušíte.
   Dlaždice **Chybí nastavení** ukazuje firmy, které zatím podávat nemohou: plátce DPH bez finančního úřadu nebo bez podepisující osoby a firmy, které účtují mzdy, ale nemají spuštěný mzdový modul. U firmy je ve sloupci **K vyřízení** štítek, který otevře příslušné nastavení.
3. Projděte seznam. Každá firma je na jednom řádku, nahoře jsou firmy s nepodaným přiznáním nebo nezaplacenou daní. Barvy vysvětluje [§ 51.7.6](#5176-podani-a-platby-dani).
4. Klikněte na políčko povinnosti. Otevře se detail období, kde podání označíte jako podané nebo přejdete přímo do agendy firmy. Částka pod políčkem DPH je nezaplacená daň a vede k její úhradě.
5. Sloupec **K vyřízení** ukazuje jen to, co ve firmě čeká: nálezy kontroly, doklady k zaúčtování, nespárovanou banku, koncepty a doklady k vytěžení. Kliknutím aplikace přepne firmu a otevře příslušný seznam.
6. Šipkou u názvu rozbalíte kartu se všemi údaji firmy. Kliknutím na název firmu otevřete.

**Jak poznáte, že je hotovo:** Čísla u vašich firem klesla na nulu nebo na hodnotu, kterou vědomě necháváte (například koncepty, které čekají na podklad). Čas **Vygenerováno** dole ukazuje okamžik posledního načtení, nejde o trvale uložený snímek.

> [!TIP]
> Na mobilu se povinnosti firmy zobrazí pod jejím názvem. Nic se neposouvá do strany.

## 51.4 Krok za krokem: kontrola akutních nálezů

1. Klikněte na **kontrola** ve sloupci **K vyřízení**, nebo rozbalte firmu a najděte pruh **Akutní kontroly**. Ukazuje počet chyb a varování, nebo text **Nic akutního**.
2. Klikněte na **Detail**. Otevře se okno s nálezy.
3. Chcete-li vidět celý seznam dokladů a opravy, klikněte na **Otevřít měsíční kontrolu**. Aplikace přepne firmu a otevře [Měsíční kontrolu](62_Mesicni_kontrola.md).

**Jak poznáte, že je hotovo:** Pruh je zelený a hlásí **Nic akutního**.

> [!WARNING]
> Zelený pruh znamená "nic akutního", ne "účetnictví je hotové". Práce vázaná na rozvahový den se v pruhu nezobrazuje (viz [§ 51.7.3](#5173-pruh-akutnich-kontrol)).

## 51.5 Když něco nejde

<!-- cols: 30 34 36 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| Přehled je prázdný (**Žádné firmy k zobrazení.**) | Nemáte přiřazenou žádnou firmu | Požádejte správce o přiřazení v `Systém → Firmy`. |
| Chybí firma, kterou čekáte | Nemáte k ní přiřazení nebo účinné oprávnění | Požádejte správce o přiřazení. Systémový superadmin vidí všechny firmy. |
| U pruhu je **kontrola…** nebo **kontrolu nelze načíst** | Kontrola se načítá zvlášť, nebo se nepodařila | Klikněte na **Obnovit**. Pokud se chyba opakuje, otevřete měsíční kontrolu firmy přímo. |
| U firmy je **Neplátce DPH** místo termínu | Firma nemá žádný termín DPH, KH ani SH | Nejde o chybu. Termíny jiných daní přehled nehlídá. |
| **Nezaúčtováno** ukazuje nulu, ale doklad chybí | Přehled počítá jen doklady, které v systému existují | Doklad nejdřív nahrajte nebo vyžádejte. U firmy v daňové evidenci je ukazatel vždy nula. |
| Číslo **Nezaúčtováno** nesedí s tím, co vidíte ve faktuře | Číslo skládá tři různé agendy | Rozpad vidíte pod číslem. Celý seznam otevřete přes [K doúčtování](54_Rucni_fronta_doctovani.md). |

## 51.6 Co znamenají ukazatele

<!-- cols: 24 46 30 -->
| Ukazatel | Co znamená | Kam vede |
|---|---|---|
| **Firma** | Zobrazovaný název firmy a IČ. | Tlačítko **Otevřít firmu** přepne firmu a otevře její Přehled. |
| **Nejbližší termín** | Nejbližší termín DPH, KH nebo SH. Ukazuje datum a počet dní, záporná hodnota znamená po termínu. | Přepne firmu a otevře přiznání k DPH. |
| **Nezaúčtováno** | Součet nezaúčtovaných vydaných dokladů podporovaných pro zaúčtování, nezaúčtovaných přijatých dokladů kromě zálohových výzev a skutečných bankovních pohybů bez aktivního zápisu. U firmy v daňové evidenci je vždy nula. | Přepne firmu a otevře vydané faktury s filtrem nezaúčtovaných. |
| **Nespárováno (banka)** | Nespárované příchozí pohyby za posledních 90 dní. Vlastnictví se ověřuje podle bankovního účtu firmy, nikoli jen podle hlavičky výpisu. | Přepne firmu a otevře Banku. |
| **Koncepty PF** | Přijaté faktury ve stavu koncept. | Přepne firmu a otevře filtrovaný seznam přijatých faktur. |
| **Čeká na vytěžení** | Doklady v příchozích dokladech, které čekají na vytěžení, včetně těch, jejichž vytěžení se nepovedlo. Nepočítají se doklady čekající na doplnění od klienta. | Přepne firmu a otevře příchozí doklady. |
| **Nepřečtená témata** | Počet témat s novou zprávou od druhé strany. Stav se počítá pro každého uživatele zvlášť. | Přepne firmu a otevře [Zprávy](34_Dokumenty.md#341010-zpravy-mezi-klientem-a-ucetni) s filtrem nepřečtených. |
| **Požadavky ve Zprávách** | Témata čekající na moji akci, reakci klienta nebo po termínu. Počítají se i přečtená témata. | Přepne firmu a otevře Zprávy s příslušným filtrem. |
| **Předávání podkladů** | Otevřená období, kdy se čeká na klienta nebo na potvrzení účetní. Ukazuje také prodlení a převzetí posledního období. | Otevře předávání podkladů vybrané firmy. |
| **Účetní období** | Nejnovější založené účetní období a jeho stav **otevřené**, **uzavírá se** nebo **uzavřené**. Firma bez období má pomlčku. | Jen informace. |
| **Poslední import banky** | Nejnovější čas importu výpisu, který podle bankovních účtů náleží dané firmě. | Jen informace. |
| **Objem dat** | Počty vydaných a přijatých faktur, bankovních výpisů a pohybů, pokladních dokladů a zápisů v deníku (jen u podvojného účetnictví). | Kliknutí otevře příslušnou agendu. |

> [!WARNING]
> **Nezaúčtováno je pracovní součet.** Číslo skládá tři různé agendy. Kliknutí vede na vydané faktury, ne na úplný rozpad. Celý seznam známých nedokončených případů otevřete přes [K doúčtování](54_Rucni_fronta_doctovani.md). Čekající návrhy bankovní kontace jsou v [Automatu](53_Automat.md).

## 51.7 Podrobnosti a pravidla

### 51.7.1 Které firmy uživatel vidí

Běžný uživatel vidí výhradně firmy, ke kterým má řádek přiřazení a účinné oprávnění. Uživatel bez přiřazené firmy neuvidí žádnou. Systémový superadmin vidí všechny firmy. Do přehledu patří i přiřazené firmy v režimu daňové evidence.

Omezení se provádí na serveru, nikoli pouze skrytím řádků v prohlížeči. Přehled proto není závislý na právě zvolené firmě v přepínači. Po kliknutí na ukazatel se aktivní firma nastaví a stránka se načte znovu s jejím kontextem.

Naléhavost nejbližšího daňového termínu ukazuje barevný pruh u karty: termín po splatnosti je výraznější než budoucí termín, firma bez vypočteného termínu nemá pruh upozornění.

### 51.7.2 Řazení, filtry a urgence

Nad kartami je hledání podle názvu nebo IČO, volba řazení s přepínačem směru a filtry **Plátci / Neplátci DPH**, **Podvojné účetnictví / Daňová evidence**, **Jen s urgencí / Jen bez urgence** a **Firmy s nepřečtenými zprávami**. Nastavení se ukládá do adresy stránky, takže odkaz na konkrétní pohled lze poslat kolegovi.

<!-- cols: 34 66 -->
| Řazení | Pořadí |
|---|---|
| **Nepodané a nezaplacené nahoře** (výchozí) | Nejdřív firmy s nepodaným přiznáním, potom s nezaplacenou daní a s nepotvrzeným podáním. Při shodě rozhoduje urgence. |
| **Podle urgence** | Nejvyšší urgence nahoře. Při shodě rozhoduje bližší daňový termín, potom název. |
| **Abecedně** | Podle názvu firmy. |
| **Nejbližší termín** | Termíny po splatnosti nahoře, firmy bez termínu na konci. |
| **Nejvíc k doúčtování** | Podle ukazatele **Nezaúčtováno**. |
| **Nejvíc nespárovaných plateb** | Podle ukazatele **Nespárováno (banka)**. |
| **Nejvíc dokladů k vytěžení** | Podle ukazatele **Čeká na vytěžení**. |
| **Nejvíc faktur po splatnosti** | Podle počtu vystavených faktur po splatnosti. |
| **Poslední vystavená faktura**, **Poslední aktivita** | Nejčerstvější nahoře, firmy bez faktury nebo aktivity na konci. |

Urgence je stejná jako ve [správě firem](95_Multi_supplier.md). Skládá se z vážených položek:

- přiznání DPH za poslední období po termínu bez doloženého podání (nejvyšší váha), nebo s termínem do 7 dní,
- přijaté faktury po splatnosti,
- vystavené faktury po splatnosti,
- nespárované příchozí platby za posledních 90 dní,
- koncepty přijatých faktur ke kontrole (bez konceptů čekajících na schválení).

Stav přiznání DPH se počítá jen u firem, které DPH podávají přes aplikaci, tedy mají aspoň jedno doložené podání. Počty dokladů se započítávají jen do stropu, aby firma se stovkou starých nespárovaných plateb nepřebila firmu s nepodaným přiznáním. Podle výsledku je urgence **Vysoká**, **Střední**, **Nízká**, nebo štítek hlásí **Nic nečeká**.

### 51.7.3 Pruh akutních kontrol

Firma s podvojným účetnictvím má nad ukazateli barevný pruh **Akutní kontroly**. Ukazuje vybrané nálezy z měsíční kontroly za aktuální účetní období do dnešního dne, jen jako názvy a počty. Kliknutím na nález se otevře měsíční kontrola té firmy, kde je celý seznam dokladů i opravy.

Pruh záměrně ukazuje **jen to, s čím lze hnout dnes**: chybějící účetní zápis dokladu, saldo na 311 nebo 321, které nesedí na zaplacený doklad, nevyrovnaný deník, koncept v období, nezaúčtovaný kurzový rozdíl nebo rozdíl mezi účtem 343 a podaným přiznáním k DPH.

Práce vázaná na rozvahový den se v pruhu **nezobrazuje**, protože u otevřeného roku chybí naprosto legitimně a svítila by měsíce:

- účetní odpisy roku (účtují se v uzávěrce),
- inventarizace rozvahových účtů podle § 29-30 zákona o účetnictví,
- nerozdělený výsledek hospodaření na účtu 431,
- neuzavřený minulý rok.

Tyto kontroly najdete v [Měsíční kontrole](62_Mesicni_kontrola.md) a hlídá je uzávěrková brána, která bez jejich vyřešení nedovolí rok uzavřít. Zelený pruh proto znamená "nic akutního", nikoli "účetnictví je hotové".

### 51.7.4 Co přehled nekontroluje

Přehled neověřuje věcnou správnost kontace, úplnost všech účetních podkladů, shodu saldokonta, DPH ani stav inventarizace. Například:

- nula u banky bez párování neznamená, že jsou všechny platby správně zaúčtované,
- nula u nezaúčtovaných dokladů nezahrnuje doklad, který v systému vůbec chybí,
- termín DPH neznamená, že je přiznání připravené nebo podané,
- stav **uzavřené** neprokazuje, že proběhly všechny odborné kontroly.

### 51.7.5 Agendy klientů

1. Přepněte z **Podání a resty** na **Agendy klientů**. Otevře se minulý měsíc, který se právě zpracovává. Firmy jsou na řádcích a agendy ve sloupcích se zkratkami, celý název a stav ukáže najetí myší. Matice se vejde na šířku obrazovky, na úzké obrazovce má každá firma vlastní kartu.
2. Agendy se navrhují podle profilu firmy, historie registrace a doložených období. Důvod návrhu najdete v detailu období. Pokud evidence nedokládá stav nebo termín, příslušný údaj zůstává prázdný.
3. Přes **Nastavit agendy** vyberte firmu, agendu, periodicitu a datum účinnosti. Uložením vytvoříte vlastní nastavení, které má od zvoleného data přednost i při vypnutí. Změnu periodicity založte na společném začátku původního i nového období. U agend bez termínu z evidence můžete nastavit vlastní počet dní po skončení období.
   Tlačítko **Nastavit automaticky** uloží návrhy pro zvolený rok najednou. Nejdřív ukáže seznam pravidel po firmách s důvodem každého návrhu a uloží je až po potvrzení. Návrh vychází z dat firmy: DPH a kontrolní hlášení z registrace a periodicity DPH, souhrnné hlášení z periodicity podání v předchozím roce, OSS z platnosti registrace, účetnictví a uzávěrka z podvojného účetnictví, DPPO nebo DPFO a přehledy OSVČ z typu poplatníka a paušální daně, mzdy a JMHZ z pracovněprávních vztahů, vyúčtování daně ze závislé činnosti a srážkové daně ze zpracovaných mezd a daňové zálohy z rozpisu splatností. Když registrace nebo pracovní poměr během roku skončí, agenda se od dalšího období vypne. Agendy, které už mají vlastní nastavení, ani ruční stavy období se nemění, takže opakované spuštění nic nového nevytvoří. Pokud je vše nastavené, dialog to oznámí.
4. Klikněte na stav v buňce. Zobrazí se automatický stav, ruční stav, termín, úhrada daně a odkazy na doložené podání i na stránku agendy. Ručně můžete například evidovat **Čeká na podklady** nebo **Připraveno**. Pro prodloužení či jinou výjimku zadejte konkrétní datum a důvod. Nastavený počet dní určuje, kdy se v přehledu zobrazí upozornění před termínem.
5. V pohledu **Rok** uvidíte počet hotových období a barevný pruh, ve kterém každý dílek znamená jedno období. Kliknutím na dílek otevřete jeho detail, kliknutím na počet rozpad celé agendy. Čtvrtletní a roční agenda se v ročním součtu za každé své období započte jednou, i když je vidět ve více měsících.

**Prokliky.** Název firmy vás přepne do firmy na její Přehled. Ikona odkazu v buňce otevře agendu rovnou ve firmě a ve zvoleném období, například přiznání k DPH, kontrolní hlášení, mzdové běhy nebo deník. Štítek úhrady vede tam, kde se platba řeší.

**Barvy buněk.** Rozhoduje naléhavější ze stavu a úhrady. Stav je vždy i slovy.

| Barva | Význam |
|---|---|
| červená | po termínu, nezaplacená daň, odmítnuté podání nebo XML, které neprošlo kontrolou |
| oranžová | blíží se termín, daň k úhradě nebo neověřená úhrada |
| fialová | rozpracováno, připraveno, vytvořené a nepodané podání nebo daň v platebním příkazu |
| světle modrá | čeká na podklady |
| zelená | hotovo |
| šedá | zatím bez stavu |

**Úhrada DPH a záloh na daň.** Štítek ukazuje částku a stav. DPH se bere z posledního řádného nebo opravného přiznání za období. Když ještě není podané, vychází z vytvořeného.

| Štítek | Co znamená | Kam vede |
|---|---|---|
| **K úhradě** | daň před splatností | platební příkazy, u nepodaného přiznání jeho detail |
| **V platebním příkazu** | daň je v příkazu, v bance úhrada zatím není | platební příkazy |
| **Nezaplaceno** | splatnost uplynula a v bance úhrada chybí nebo nestačí, částka je zbytek k doplacení | platební příkazy, u nepodaného přiznání jeho detail |
| **Úhrada neověřena** | splatnost uplynula, ale firma nemá nahrané pohyby po dni splatnosti | banka |
| **Zaplaceno** | úhradu pokrývají bankovní pohyby | detail podání |
| **Nadměrný odpočet** | daň vrací finanční úřad, její připsání přehled nesleduje | detail podání |

Platby se párují podle účtu finančního úřadu pro DPH a variabilního symbolu. Platba ve výši daně patří svému období, zbytek se započte na nejstarší nezaplacené. Pokud klient zaplatil jinak než z nahraného účtu, označte období ručně **Hotovo ručně**.

**Hlídání termínů.** U agendy, která je jen automatickým návrhem, se termín nehlídá a po termínu se neoznačí. Kolik takových období je, ukazuje proužek nad záložkami. Hlídání zapnete tlačítkem **Nastavit automaticky**.

**Filtry.** Záložky nad tabulkou ukazují počet období v každém stavu: **Vyžaduje pozornost**, **Po termínu**, **Nezaplaceno**, **Čeká na úhradu**, **Čeká na podklady**, **Nedokončené** a **Hotovo**. U nezaplacených a čekajících plateb je nad tabulkou i celková částka. Ostatní agendy nalezených firem zůstanou zesvětlené. Řazení **Podle naléhavosti** dá nahoru firmy s nejvíce problémy.

Filtr agendy zobrazí jen firmy, které mají v daném měsíci nebo roce odpovídající období. Po výběru **DPFO** tak běžná s.r.o. z výsledků zmizí. Při hledání podle názvu nebo IČO se nabídka agend zúží na agendy nalezených firem. Zvolená agenda, stav a řazení se ukládají do adresy. Pokud po změně období nebo hledání výběru nic neodpovídá, aplikace zobrazí prázdný výsledek a umožní filtr zrušit.

Archiv rozlišuje prokazatelně odevzdané podání od staženého souboru. Ruční označení **Podáno ručně** zůstává viditelné jako stav práce účetní. U účetnictví přítomnost zápisů ukazuje aktivitu. Dokončení práce potvrdí účetní. U uzávěrky se stav přebírá z účetního období nebo roční uzávěrky daňové evidence. U mzdového běhu se kontroluje zaúčtování a u JMHZ splnění povinností v produkční evidenci. V přehledu jsou pouze firmy a zdroje, k nimž máte přístup.

## 51.8 Související kapitoly

- [Průvodce účetního](50_Pruvodce_ucetniho.md) - denní, měsíční a roční postup
- [Automat](53_Automat.md) a [K doúčtování](54_Rucni_fronta_doctovani.md) - denní práce s nezaúčtovanými případy
- [Úplnost dokladů](61_Uplnost_dokladu.md) a [Měsíční kontrola](62_Mesicni_kontrola.md) - periodické kontroly

### 51.7.6 Podání a platby daní

Políčko povinnosti ukazuje nejdůležitější období: nejdřív to po termínu, jinak nejbližší termín.

<!-- cols: 26 74 -->
| Stav | Význam |
|---|---|
| **Nepodáno** (červená) | Termín uplynul a v evidenci není žádné podání, nebo bylo odmítnuté. **+2** znamená další dvě období po termínu. |
| **Nepotvrzeno** (oranžová) | XML je vytvořené, podání ale nikdo nedoložil. Je-li podané mimo aplikaci, otevřete období a nastavte ruční stav **Podáno**. |
| **do 25. 1.** | Nejbližší termín, oranžově do 10 dnů. |
| **Podáno** (zelená) | Poslední období je hotové. |
| **Nehlídá se** (šedá) | Firma z aplikace zatím nic nepodala a nemá datum, od kterého se termíny hlídají. |

Nezaplacená daň je částka po splatnosti, kterou nepokrývají bankovní pohyby firmy. Chybí-li výpis za den splatnosti, políčko se ptá **úhrada?**, protože zaplacení nejde ověřit.

**Od kdy termíny hlídat.** Pokud jste starší přiznání podávali v jiném programu, klikněte na **Hlídat od…**, zvolte datum a firmy. Přehled i agendy pak hlásí jen podání a platby s termínem od tohoto dne. Rozhoduje termín, ne období: s datem 1. 1. 2027 se hlídá i přiznání k DPH za prosinec, protože má termín v lednu. Datum může nastavit uživatel s právem nastavovat agendy.
