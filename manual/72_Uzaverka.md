# 72. Uzávěrka

> Návod, jak spravovat účetní období a provést roční uzávěrku: od předběžných kontrol přes uzavření knih
> a otevření nového roku až po schválení závěrky, rozdělení výsledku hospodaření a uzávěrkový balíček.
> Pro účetní a administrátory firem v podvojném účetnictví. Archiv účetnictví je popsán v kapitole
> [Nástroje](73_Ucetni_nastroje.md#73115-obsah-kompletniho-exportu).

## 72.1 Kdy to potřebujete

<!-- cols: 30 40 30 -->
| Kdy | Co udělat | Kde v aplikaci |
|---|---|---|
| Zakládáte nový účetní rok nebo hospodářský rok | Založit účetní období | `Nástroje → Uzávěrka`, **Nové období** ([§ 72.3](#723-krok-za-krokem-zalozit-ucetni-obdobi)) |
| Firma vznikla v průběhu roku a první období začíná 1. ledna | Posunout začátek prvního období na den vzniku | `Nástroje → Uzávěrka`, **… → Změnit začátek a konec** ([§ 72.3](#723-krok-za-krokem-zalozit-ucetni-obdobi)) |
| Firma vznikla v posledních třech měsících roku a první období má trvat do konce příštího roku | Prodloužit první období | `Nástroje → Uzávěrka`, **… → Změnit začátek a konec** ([§ 72.3](#723-krok-za-krokem-zalozit-ucetni-obdobi)) |
| Uzávěrku blokuje otevřené období z doby před začátkem účetnictví | Zrušit zaúčtování jeho dokladů a prázdné období smazat | `Nástroje → Uzávěrka`, **Smazat** u období ([§ 72.3.1](#7231-smazat-omylem-vznikle-obdobi)) |
| Rok skončil a chcete uzavřít účetnictví | Projít kroky uzávěrkového průvodce | `Nástroje → Uzávěrka`, odkaz **Uzávěrka** u období ([§ 72.4](#724-krok-za-krokem-uzaverka-roku-pruvodce)) |
| Kroky jsou hotové | Uzavřít knihy a otevřít nový rok | Průvodce, kroky **Uzavření knih** a **Otevření nového roku** ([§ 72.5](#725-krok-za-krokem-uzavreni-knih-a-otevreni-noveho-roku)) |
| Závěrku schvaluje statutár nebo valná hromada | Schválit závěrku | `Nástroje → Uzávěrka`, **Schválit závěrku** ([§ 72.6](#726-krok-za-krokem-schvaleni-zaverky-a-znovuotevreni-obdobi)) |
| Valná hromada rozhodla o zisku nebo ztrátě | Rozdělit výsledek hospodaření | Stránka uzávěrky schváleného období ([§ 72.7](#727-krok-za-krokem-rozdeleni-vysledku-hospodareni)) |
| Potřebujete přeplánovat číslování nebo nastavit výkazy | Upravit číselné řady a nastavení uzávěrky | [§ 72.8](#728-krok-za-krokem-ciselne-rady-a-nastaveni-uzaverky) |
| Předáváte závěrku auditorovi nebo do archivu | Připravit uzávěrkový balíček | [§ 72.9](#729-krok-za-krokem-uzaverkovy-balicek) |
| Každý měsíc | Provést měsíční kontrolu a zamknout měsíc | `Účetnictví → Měsíční kontrola` ([§ 72.10](#7210-krok-za-krokem-mesicni-kontrola)) |

## 72.2 Než začnete

1. **Podvojné účetnictví.** Celý modul (období, průvodce i uzávěrkový balíček) je dostupný jen firmám v podvojném účetnictví. U daňové evidence se místo něj zobrazuje daňový deník příjmů a výdajů.
2. **Oprávnění.** Uzávěrkový postup, včetně zahájení, přípravných kroků,
   uzavření knih, otevření dalšího roku a vrácení kroků, vyžaduje zápis
   do **Uzavřít období** (`accounting.periods.close`). Změny stavu období,
   interní kontrola, zákonné schválení a znovuotevření vyžadují
   **Spravovat období** (`accounting.periods.manage`). Práva může mít
   i delegovaná role; uzávěrkový balíček vyžaduje právo exportu sestav.
3. **Zaúčtované doklady.** Nezaúčtované koncepty a doklady bez účetního zápisu uzávěrku zablokují (kontroly v kroku 1).
4. **Odpisy majetku zaúčtujte předem.** Zaúčtovat odpisy lze na stránce Majetek jen v otevřeném období. Udělejte to před zahájením uzávěrky (viz [Majetek § 28.6](28_Majetek.md#286-krok-za-krokem-zauctovat-odpisy-roku)).
5. **Souběžné účtování.** Při zahájení uzávěrky organizačně zastavte souběžné běžné účtování (viz [§ 72.12.6](#72126-omezeni-a-tipy)).
6. **Souvislá řada období.** Období musí tvořit souvislou řadu let bez mezer i překryvů.

> [!TIP]
> Uzávěrku dělejte v pořadí shora dolů. Krok 1 (kontroly) vám dopředu ukáže, co je potřeba doladit ještě
> před tím, než oprávněný uživatel uzavře knihy. Dokud závěrku neschválíte, dokončené kroky lze v povoleném
> pořadí vzít zpět a opravit.

## 72.3 Krok za krokem: založit účetní období

1. Otevřete `Nástroje → Uzávěrka`. Stránka **Účetní období** ukazuje tabulku všech roků firmy: **Účetní rok**, **Začátek**, **Konec**, **Stav** a **Akce** (na mobilu karty).
2. Klikněte na **Nové období** (vyžaduje právo zápisu).
3. Vyplňte **Začátek** a **Konec** období a **Účetní rok** (celé číslo 2000 až 2200). Nemusí jít o kalendářní rok, podporovaný je i hospodářský rok podle nastavení firmy **Účetní rok začíná** ([§ 95.5](95_Multi_supplier.md#955-krok-za-krokem-zakladni-udaje-a-rezim-uctovani)). Účetní rok se dopočítá ze začátku: je to rok, do kterého začátek patří. U zkráceného prvního období hospodářského roku (firma vzniklá 1. 3. 2026 s rokem od srpna, období 1. 3. až 31. 7. 2026) je to 2025. Výjimkou je prodloužené první období delší než rok (viz níže), jeho účetním rokem je rok konce.
4. Uložte.

**Jak poznáte, že je hotovo:** Období je v tabulce se stavem **Otevřené**.

**Změna účetního roku.** Přechod z kalendářního roku na hospodářský, návrat zpět i změnu začátku hospodářského roku provede
správce u posledního otevřeného období v nabídce **… → Změnit účetní rok**.

1. V poli **Poslední den období před změnou** vyberte konec měsíce. Období může být zkrácené, nebo naopak delší než dvanáct měsíců (nejvýš 23), pak je jedním zdaňovacím obdobím (§ 21a písm. d) zákona o daních z příjmů).
2. Zkontrolujte náhled obou období a potvrďte. Zápisy po zvoleném dni přejdou do navazujícího účetního roku beze změny, čísla dokladů zůstanou.

Záměr oznamte správci daně aspoň 3 měsíce předem, nejpozději však 3 měsíce před koncem dosavadního účetního roku, podle toho, co nastane dřív. Bez
oznámení se účetní rok nezmění (§ 3 odst. 5 zákona o účetnictví). Za období před změnou se podává přiznání typu **L** do tří měsíců
od jeho konce a lhůtu prodloužit nejde (§ 38ma odst. 2 zákona o daních z příjmů). Zkrácené období není zdaňovacím obdobím: roční daňový
odpis majetku evidovaného na jeho začátku je poloviční (§ 26 odst. 7 zákona o daních z příjmů) a do lhůty pro odečet ztráty se nepočítá.
Zálohy na daň z předchozího přiznání zůstanou u období před změnou až do lhůty pro jeho přiznání, později splatné převezme navazující rok. Lhůta pro podání zadaná ručně v rozpracovaném přiznání
za období, jehož konec se změnou nebo vrácením změny posune, se zruší. Pokud platí jiná než zákonná lhůta, zadejte ji v přiznání znovu.
Převod z Premieru, Money S3, ABRA Flexi a Stereo NX umí jen jedno účetní období na rok a u firmy se dvěma obdobími v roce se zastaví:
změnu nejprve vraťte, spusťte převod a změnu proveďte znovu.
Fyzická osoba účetní rok změnit nemůže, jejím zdaňovacím obdobím je vždy kalendářní rok (§ 16b zákona o daních z příjmů).

**Vstup do likvidace.** U otevřeného období vyberte **… → Vstup do likvidace** a zadejte den vstupu. Období skončí dnem předtím, zbytek účetního
roku je samostatné období a firma dostane v nastavení stav **V likvidaci**. Ke dni před vstupem uzavřete knihy a sestavte účetní závěrku,
zahajovací rozvahu sestavte ke dni vstupu (§ 17 zákona o účetnictví). Za část roku před vstupem se podává přiznání typu **B** do 30 dnů
ode dne vstupu (§ 240c daňového řádu), za zbytek roku typ **C**. Přiznání o likvidačním zůstatku aplikace nesestavuje.

**Dvě období v jednom roce.** Začínají-li v témže kalendářním roce dvě období, druhé má označení s pořadím, například **2026/2**. Číselné řady
dokladů se řídí kalendářním rokem, takže číslování ve druhém období pokračuje.

**Vrácení změny.** Akce **Vrátit změnu účetního roku** nebo **Vrátit vstup do likvidace** je u období před změnou. Změna i vrácení jdou jen do doby, než je
za některé z obou období uzamčené přiznání, odpisy nebo uzávěrka. Hláška řekne, co nejprve zrušit
a ve kterém období. Vrácením se zruší rozpracované přiznání navazujícího období, úpravy základu daně u spojených osob přejdou do obnoveného období.

Aplikace kontroluje, že začátek je dřív než konec, že pro daný rok ještě jiné období není a že se období nepřekrývá s žádným existujícím obdobím firmy.

Při běžném zaúčtování může aplikace založit první období firmy nebo další období po konci účetní řady. Pokud datum účetního případu předchází prvnímu období nebo spadá do mezery mezi obdobími, zkontrolujte datum dokladu. Pro správně datovaný doklad založte chybějící období ručně podle postupu výše.
Pokud datum spadá do pozdějšího než příštího účetního roku firmy a období ještě neexistuje, zkontrolujte rok a po ověření založte období ručně.

**Hranice prvního období.** První účetní období začíná dnem vzniku firmy a končí koncem účetního roku,
do kterého den vzniku patří (§ 3 zákona o účetnictví). Když aplikace založila období od 1. ledna a firma
vznikla později, u prvního období vyberte **… → Změnit začátek a konec**, zadejte den vzniku a uložte.
Tlačítko je jen u nejstaršího období ve stavu **Otevřené**. Pole **Konec** nabízí jen konce, které zákon
pro daný začátek dovoluje.

Aplikace změnu odmítne, když je v období zápis v deníku s datem mimo nové hranice. Takový zápis nejprve
stornujte nebo přeúčtujte. Firma s hospodářským rokem musí mít v nastavení firmy vyplněné
**Účetní rok začíná**, jinak by zkrácené první období změnilo, jak aplikace zakládá další roky.

**Prodloužené první období.** Firma vzniklá v posledních třech měsících účetního roku (u kalendářního
roku od 1. října, u hospodářského roku v jeho posledních třech měsících) smí první účetní období ukončit
až koncem následujícího roku (§ 3 odst. 2 zákona o účetnictví). Například firma vzniklá 10. 11. 2026 může
mít první období 10. 11. 2026 až 31. 12. 2027.

1. U prvního období vyberte **… → Změnit začátek a konec**.
2. Do pole **Začátek** zadejte den vzniku. Leží-li v posledních třech měsících roku, nabídne pole **Konec**
   i možnost *prodloužené první období* s koncem následujícího roku.
3. Vyberte ji a uložte.

**Jak poznáte, že je hotovo:** Období má v tabulce skutečné hranice (10. 11. 2026 až 31. 12. 2027) a účetní
rok 2027, tedy rok svého konce. Novou firmu bez období můžete založit rovnou v prodlouženém tvaru přes
**Nové období** s účetním rokem konce.

Aplikace prodloužení odmítne, když už existuje období roku konce (2027). Prázdné období nejprve smažte
([§ 72.3.1](#7231-smazat-omylem-vznikle-obdobi)). Odmítne ho také, když k dosavadnímu roku období už
existují potvrzené odpisy, příloha v účetní závěrce, přiznání k dani z příjmů právnických osob nebo úpravy
základu daně. Všechny doklady s datem od vzniku do konce prodlouženého období patří do tohoto jednoho
období. Další období aplikace založí od 1. 1. 2028 do 31. 12. 2028 (při uzávěrce krokem **Otevření nového
roku** i při zaúčtování dokladu).

Daňové důsledky prodlouženého období:

- **Daň z příjmů právnických osob.** Zdaňovací období je totožné s prodlouženým účetním obdobím (§ 21a
  písm. d) zákona o daních z příjmů). Podává se jedno přiznání za celé období, v aplikaci za rok konce
  (2027), se skutečnými daty zdaňovacího období a typem zdaňovacího období **D**. Sazba daně a roční
  konstanty se berou z roku, ve kterém období začalo. Zálohy na další období se počítají z daně
  přepočtené na dvanáct měsíců (§ 38a odst. 6): daň se vydělí počtem měsíců období a vynásobí dvanácti.
  Stejně se přepočítává i zkrácené první období.
- **Daňové odpisy.** Za prodloužené období se uplatní jeden roční daňový odpis. Majetek zařazený
  20. 11. 2026 má první daňový odpis v roce 2027 ([Majetek](28_Majetek.md)).
- **Účetní odpisy** běží po měsících za všechny měsíce období (u stroje zařazeného v listopadu 2026
  od prosince 2026 do prosince 2027).
- **Daňová ztráta.** Evidence daňových ztrát přesně rozlišuje jen celoroční zdaňovací období, stejně jako
  u zkráceného prvního roku. Uplatnění ztráty z prodlouženého období v dalších letech aplikace zastaví
  s upozorněním; odpočet ztráty v přiznání posuďte a vyplňte ručně.

### 72.3.1 Smazat omylem vzniklé období

Když se zaúčtoval doklad s datem dávno před začátkem účetnictví (typicky starý doklad z převodu nebo
překlep v roce), aplikace pro něj dřív založila samostatné období, například rok 2016 u firmy, která
účtuje od roku 2026. Takové období zůstane **Otevřené** a uzávěrka prvního skutečného roku se zastaví
na kontrole **Předchozí období není uzavřené**. Kontrola v tom případě řekne, že předchozí období leží
před začátkem účetnictví, a v detailu nálezu vypíše jeho zápisy s odkazem na doklad i na zápis v deníku.

1. V průvodci uzávěrky spusťte **Předběžné kontroly** a otevřete detail kontroly **Předchozí období není uzavřené**.
2. U každého zápisu klikněte na **Zápis #…**. V Účetním deníku se otevře detail zápisu, kde akcí **Smazat**
   zrušíte zaúčtování. Doklad se tím odemkne a zůstane nezaúčtovaný. Stornovaný zápis se maže
   akcí **Smazat zápis i storno**.
3. Je-li datum dokladu překlep, otevřete doklad odkazem na jeho číslo, opravte datum a doklad zaúčtujte
   znovu. Zápis pak padne do správného roku. Doklad, který do knih nepatří (starý doklad z doby
   před začátkem účetnictví), nechte nezaúčtovaný.
4. Na stránce **Účetní období** (odkaz z nálezu rok zvýrazní) klikněte u prázdného období na **Smazat**
   a potvrďte. Smazání se zapíše do auditní stopy.
5. Spusťte kontroly znovu, kontrola **Předchozí období není uzavřené** už projde.

Akce **Smazat** je jen u období, které nic nenese: je **Otevřené** a nikdy nebylo schválené, nemá žádný
zápis v deníku (ani koncept), žádné kroky uzávěrky, inventarizaci ani jiné navázané záznamy, neobsahuje
den začátku účetnictví a leží celé před začátkem účetnictví, nebo je prvním či posledním obdobím firmy.
Období uprostřed řady smazat nejde, po smazání by vznikla mezera. Mazat smí uživatel s právem
**Spravovat období** a jen v aplikaci, přes API token ne.

> [!TIP]
> Chybějící období si aplikace většinou doplní sama (viz [§ 72.12.2](#72122-automaticky-doplnena-obdobi)).
> Automaticky se nezakládá první období firmy: jeho hranice a počáteční rozvahu určíte v průvodci aktivací
> účetnictví ([Aktivace účetnictví](68_Aktivace_ucetnictvi.md)). Na tento stav upozorní karta **Akce pro vás**
> na nástěnce.

## 72.4 Krok za krokem: uzávěrka roku (průvodce)

Odkaz **Uzávěrka** u období otevře stránku **Uzávěrka období**: vlevo kroky, vpravo detail vybraného kroku.
V záhlaví vidíte rok, rozsah dat, štítek stavu a po spočtení i výsledek hospodaření. Dokončený krok má
zelenou fajfku, přeskočený pomlčku a popisek „přeskočeno".

1. U období ve stavu **Otevřené** klikněte na **Zahájit uzávěrku**. Teprve pak se zpřístupní kroky, které vytvářejí nebo potvrzují uzávěrkové zápisy. Stav přejde na **Uzavírá se**.
2. Projděte kroky v pevném, závazném pořadí. Každý musí být před uzavřením knih buď dokončený, nebo vědomě přeskočený.
3. Chcete-li uzávěrku zrušit, klikněte (jen ve stavu Uzavírá se) na **Přerušit uzávěrku** a potvrďte. Období se vrátí do stavu Otevřené.

<!-- cols: 6 28 66 -->
| # | Krok | Podmíněnost |
|---|---|---|
| 1 | Předběžné kontroly | vždy |
| 2 | Odpisy majetku | potvrdit nebo přeskočit (firma bez majetku přeskočí) |
| 3 | Kurzové rozdíly | jen jsou-li cizoměnové položky |
| 4 | Dohadné položky | dle potřeby (potvrdit nebo přeskočit) |
| 5 | Časové rozlišení | dle potřeby (potvrdit nebo přeskočit) |
| 6 | Opravné položky | volitelný |
| 7 | Daň z příjmů | volitelný (u fyzické osoby se přeskočí) |
| 8 | Odložená daň | volitelný, uzavření knih neblokuje |
| 9 | Zásoby | u podvojného účetnictví se skladem, pro B zaúčtování, pro A kontrola |
| 9a | Převod podílu společníkům | jen veřejná obchodní a komanditní společnost, pro ně povinný |
| 10 | Uzavření knih | až po dokončení nebo přeskočení kroků 1 až 7, 9 a 9a |
| 11 | Otevření nového roku | až po Uzavření knih |

U neziskové organizace (vyhláška 504) jde krok Zásoby před Daň z příjmů a Odložená daň má vlastní doloženou metodu
(viz [§ 72.14](#7214-odlozena-dan-podle-vlastni-metody-v-ramci-504)).

Každý krok se dokončuje tlačítkem **Potvrdit krok** (volitelně s poznámkou), nebo **Přeskočit**. U dokončeného
kroku se zobrazí datum potvrzení. Administrátor může dokončený krok vrátit tlačítkem **Vzít krok zpět**
(zápisy kroku se smažou s auditní stopou).

### 72.4.1 Krok 1: Předběžné kontroly

1. Klikněte na **Spustit kontroly**.
2. Projděte tabulku se sloupci **Závažnost** (Chyba, Varování, Info), **Kontrola** a **Hodnota**. Řádky jsou proklikatelné (**Zobrazit v seznamu**).
3. Opravte chyby a kontroly spusťte znovu. Je-li výsledek zastaralý (změnila se data, typicky po uzavření předchozího období), aplikace to ohlásí a vyzve ke spuštění znovu.

Kontrolují se mimo jiné:

- **služby SVJ** v rámci 504: shoda záloh, dohadů, skutečných nákladů a vyúčtování s hlavní knihou; nedokončená návaznost nebo nedoložený zdroj blokují uzavření knih i při nulovém rozdílu (viz [Registr domů a jednotek](116_Registr_domu_a_jednotek.md#kontrola-shody-salda)),

- zda je **předchozí období uzavřené**,
- **nezaúčtované koncepty** v deníku období a nevyrovnaný deník (Σ MD ≠ Σ Dal),
- **vydané a přijaté faktury** období bez účetního zápisu,
- nenulové zůstatky technických účtů: **261** (Peníze na cestě), **395** (Vnitřní zúčtování), **041/042** (nedokončené pořízení majetku),
- **mezičlen plateb kartou** (378.x): zůstatek každé analytiky karty proti konkrétním nevypořádaným platbám kartou a zvlášť rozdíl, který platbami vysvětlit nejde (viz [Platební karty](31_Platebni_karty.md#31974-kontroly)); analytiky karet se proto nehlásí u 261/395 ani mezi průběžnými účty,
- **nerozdělený výsledek hospodaření na 431** z minulých let,
- **uzávěrkové zápisy mimo uzávěrkový typ**: ruční zápisy s řádky na 701, 702 nebo 710 (varování, viz [Převzatá uzávěrka roku](#prevzata-uzaverka-roku)),
- **majetek v užívání bez zaúčtovaných odpisů** roku,
- **karty majetku v konceptu s odpisy na 551** v deníku roku (varování; přiznání DPPO by takové karty zablokovaly). Tlačítko **Otevřít v seznamu** v detailu kontroly otevře převzaté karty v konceptu s hromadným zařazením (viz [Majetek § 28.4.1](28_Majetek.md#2841-hromadne-zaradit-prevzate-karty-v-konceptu)),
- **cizoměnové otevřené doklady** čekající na přecenění,
- zůstatky **dohadných účtů 388/389** a **časového rozlišení 381 až 385**,
- **rozdíl agendy časového rozlišení proti hlavní knize** po účtech 381 až 385 (varování, jen u firmy s položkami agendy, viz [Časové rozlišení](125_Casove_rozliseni.md#1257-krok-za-krokem-odsouhlasit-agendu-s-hlavni-knihou)),
- informativní upozornění na **splatnou daň z příjmů** (591/341), kterou je nutné zaúčtovat ručně,
- **vznik plátcovství DPH z obratu** (§ 6 ZDPH) u firmy, která plátcem není: vzniklo-li plátcovství uvnitř období (překročení horního limitu), je to chyba; překročení dolního limitu, kdy plátcovství vzniká až 1. ledna dalšího roku, je jen varování. Hodnotí se ke konci období, ne ke dni spuštění kontrol,
- **kategorie účetní jednotky** pro povinné přehledy podle § 18 odst. 2 ZoÚ: nejde-li kategorii určit (například nastavení čistého obratu zahrnuje výnosy jen v jednom členění výsledovky), kontroly doběhnou a ohlásí varování s důvodem,
- **zaúčtovaná daň z příjmů proti spočtené dani**: obrat účtu 591 roku (bez uzavření knih) se porovná s daní, kterou by dnes navrhl krok Daň z příjmů (finalizované přiznání, jinak dopočet z účetnictví). Rozdíl od jedné koruny výš je varování, uzavření knih neblokuje. Dokud krok daně není hotový a nic zaúčtováno není, kontrola jen informuje; ztrátová firma bez daně nevaruje. Nejde-li daň spočítat kvůli uloženým volbám přiznání, kontrola varuje a uvede důvod.

**Jak poznáte, že je hotovo:** Kontroly neobsahují žádnou chybu. Při alespoň jedné chybě se u tlačítka zobrazí
červený štítek **Chyby brání uzavření knih** a krok Uzavření knih zůstane zablokovaný.

### 72.4.2 Krok 2: Odpisy majetku

Během roku, ještě před zaúčtováním odpisů, ukáže výsledovka a rozvaha s volbou **Průběžné časové rozlišení a odpisy** odpis za uplynulé celé měsíce ([§ 58.7.7](58_Vysledovka_druhova.md#5877-prubezne-casove-rozliseni-a-odpisy)). Do deníku nic nezapisuje.

1. Klikněte na **Přejít na Majetek - Zaúčtovat odpisy** a odpisy roku zaúčtujte v modulu Majetek.
2. Vraťte se do průvodce, vyplňte případnou poznámku a klikněte na **Potvrdit krok** (nebo na **Přeskočit**, pokud firma odpisy neeviduje).

Nebyl-li v období žádný odpisovaný majetek, krok se přeskočí sám.

Zaúčtování odpisů roku nezdvojí odpis, který už v deníku je:

- Je-li u karty účetní odpis roku vedený jako zaúčtovaný, ale jeho zápis v deníku chybí (deník roku například
  nahradil převod z původního programu, který odpisy nese v měsíčních zápisech), odpis se znovu nezaúčtuje.
  Aplikace kartu ohlásí jako chybu „zápis v deníku chybí". Ověřte v deníku, zda odpis roku nese jiný zápis,
  a případně ho zaúčtujte ručně. Náhled odpisů pro daň z příjmů s tím počítá stejně (nic nečeká na zaúčtování).
- V roce uzavřeném původním programem (převzatá uzávěrka, viz [Převzatá uzávěrka roku](#prevzata-uzaverka-roku))
  se účetní odpisy neúčtují vůbec, deník roku je obsahuje. Potvrdí se jen daňové odpisy.
- Daňový odpis převzatý převodem z jiného programu (Money S3, PREMIER apod.) se nepřepočítává. Firma ho uplatnila
  v podaném přiznání a odhad daně z příjmů i potvrzení roku ho berou tak, jak ho převod zapsal.

> [!WARNING]
> Tlačítko **Zaúčtovat odpisy** na stránce Majetek funguje jen do stavu období Otevřené. Jakmile období přejde
> do Uzavírá se, stejné tlačítko odpisy dál nezaúčtuje (hlásí neotevřené období). V panelu kroku je ale
> tlačítko **Zaúčtovat odpisy roku**, které odpisy zaúčtuje přímo pro tento krok. V běžném provozu přesto
> odpisy zaúčtujte na Majetku ještě před zahájením uzávěrky.

### 72.4.3 Krok 3: Kurzové rozdíly

**Účetní rámec 504:** Náhled vychází z doložených účetních případů a jejich aktuálních zůstatků.
U nejednoznačných zápisů vyberte skutečný původ, doložte podklady a rozepište přesné částky v Kč i cizí měně.
Potom obnovte náhled. Potvrzená historická přiřazení jsou uzamčená a nelze je v dalším roce přepsat.
Chybějící výsledkové dimenze doplňte společnými buňkami s odůvodněním; částky musí přesně pokrýt kurzový rozdíl.
Systém automaticky nedoplňuje hlavní činnost ani daňový režim. Neúplný náhled sčítá pouze vyřešené položky.
Zaúčtování vyžaduje aktuální podklady, aktivní účet a úplné rozhodnutí. Přenesené historické dimenze mohou
zůstat uzavřené, nově doplněné hodnoty musí být aktivní. Kurzové zisky a ztráty se zachovávají po jednotlivých
případech i při uzavření a otevření knih. Cenné papíry vyžadují samostatné doložené ocenění.

V části **Cenné papíry** doložte profil a kategorii účetní jednotky, identitu a zařazení nástroje a přesný rozpis inventurních řádků v Kč i cizí měně. Editor nabízí pořizovací ocenění majetkových cenných papírů, tržní reálnou hodnotu a ekvivalenci u účastí; přípustnost ověřuje podle profilu, období a doloženého vlivu. Podle metody přiložte pořizovací cenu a posouzení návratnosti, aktuální tržní podklady nebo podíl a vlastní kapitál emitenta. Nenulová změna vyžaduje odpovídající existující účetní zápis se správnými účty a úplnými dimenzemi. Peněžní část na společném účtu doložte odděleně. Chybějící či změněné podklady brání dokončení.

Kupónové a diskontní dluhové cenné papíry spravujte v **Účetnictví > Dluhové cenné papíry**. Zvolte skutečný účetní řádek pořízení a doložte smluvní nominál, čistou pořizovací cenu, nakoupený naběhlý úrok, splatnost a účetní zařazení. U kupónů vyplňte navazující smluvní období, roční sazbu a způsob výpočtu dnů. Pro dluhopisy s pevným kupónem zvolte ACT/ACT (ICMA) a počet výplat za rok: kupón za období je vždy roční sazba krát nominál dělená počtem výplat, i když období obsahuje přestupný den, a naběhlý úrok se počítá poměrem uplynulých dní období. Konvence ACT/365F a ACT/360 zůstávají pro instrumenty, jejichž podmínky je výslovně uvádějí. U držby do splatnosti potvrďte metodu rovnoměrného časového rozlišení podle skutečných dnů (ČÚS 406 bod 3.4.2): rozdíl mezi pořizovací cenou bez kupónu a nominálem se rozpouští na 644 Úroky (diskont) nebo 544 Úroky (prémie) tak, aby účetní hodnota jistiny ke dni splatnosti přesně odpovídala nominálu. Rozpis v měně instrumentu i v Kč musí odpovídat celému vybranému řádku.

Příklad: dluhopis s nominálem 1 000 000 Kč koupený 1. 7. 2025 za 980 000 Kč, kupón 4 % ročně vyplácený vždy 1. 7., splatnost 1. 7. 2028. K 31. 12. 2025 se zaúčtuje naběhlý úrok 20 164,38 Kč (184 dní ze 365) a u držby do splatnosti rozpuštění diskontu 3 357,66 Kč (184 dní z 1 096), obojí na vrub analytického účtu cenného papíru a ve prospěch 644. Za celou dobu držby vynese úrok 120 000 Kč a rozpuštění diskontu 20 000 Kč.

Ke zvolenému účetnímu dni vytvořte náhled naběhlého úroku, diskontu nebo prémie HTM a po kontrole jej potvrďte. Při tržním přecenění obchodního instrumentu doložte přípustný profil účetní jednotky a čistou tržní kotaci bez naběhlého úroku. Potvrďte také doloženou kotaci, která účetní hodnotu nemění; uloží se její podklady bez nového účetního pohybu. Nakoupený a nově naběhlý úrok se vedou odděleně od jistiny a čisté tržní ceny.

Inkaso kupónu a splacení jistiny přiřazujte k již zaúčtovanému příjmu na bankovním výpisu nebo pokladním dokladu. Nový peněžní zápis tím nevzniká. Vyberte celý odpovídající účetní řádek ve stejném dni a při splacení zadejte vrácený smluvní nominál. Smluvní nominál se může lišit od účetní hodnoty řádku například po přecenění nebo při původní prémii. Konečné splacení vyžaduje vypořádané časové rozlišení a přesnou zbývající účetní hodnotu jistiny.

Prodej před splatností zaúčtujte nejprve jako příjem na bankovním výpisu nebo pokladním dokladu ve prospěch účtu 653 Tržby z prodeje cenných papírů a podílů, a to v plné přijaté částce včetně úroku, který zaplatil kupující. U cenného papíru v cizí měně veďte řádek tržby ve stejné měně. V evidenci pak ke dni prodeje doúčtujte naběhlý úrok a u držby do splatnosti i rozpuštění rozdílu, zvolte operaci prodeje, zadejte prodávaný smluvní nominál a vyberte řádek tržby. Prodej celého zbývajícího nominálu vyřadí celou účetní hodnotu cenného papíru včetně naběhlého úroku na vrub 553 Prodané cenné papíry a podíly. Při částečném prodeji se vyřadí poměrná část jistiny podle prodaného nominálu a alikvotní úrok běžného kupónového období připadající na prodaný nominál; splatné a dosud neuhrazené kupóny zůstávají u zbytku držby. Zbytek dál nabíhá úrok jen ze zbývajícího nominálu a u držby do splatnosti se zbývající rozdíl rozpouští rovnoměrně do splatnosti, takže prodaná část se znovu nerozpouští. Příklad: z dluhopisu s nominálem 1 000 000 Kč (viz výše) se k 31. 3. 2026 prodá nominál 400 000 Kč. Jistina 985 000 Kč se vyřadí ve výši 394 000 Kč, prodaný alikvotní úrok činí 12 010,96 Kč, na vrub 553 jde 406 010,96 Kč. Zbytek 600 000 Kč nese jistinu 591 000 Kč a úrok 18 016,44 Kč. U cizí měny se účetní hodnota (včetně kurzového rozdílu z poslední uzávěrky) ke dni prodeje nejprve přepočte kurzem ČNB, a to úrok vždy a jistina u držby do splatnosti; jistina obchodní pozice zůstává v reálné hodnotě z rozvahového dne. Kurzový rozdíl se zaúčtuje ve stejném zápisu na 645 nebo 545 a na 553 jde prodaná část v přepočtené hodnotě. Zbytek pokračuje s přepočtenou hodnotou a přecení ho další uzávěrka. Rozdíl mezi 653 a 553 je zisk nebo ztráta z prodeje. Po prodeji celé držby už pozice další úrok ani rozpuštění nenabíhá a uzávěrka ho po dni prodeje nevyžaduje.

Evidence navazuje přes uzavření a otevření období. U cizí měny přebírá ověřený kurzový rozdíl z uzávěrky včetně případného obrácení při otevření. Historické přecenění použité pozdější operací nelze znovu přepsat. Zdrojové účetní zápisy a přiřazené peněžní doklady jsou chráněny před změnou. Poslední operaci lze opravit řízeným stornem: vygenerovaný zápis (úrok, rozpuštění, přecenění, prodej) se stornuje protizápisem a prodej tím zároveň uvolní řádek tržby. Přiřazené inkaso kupónu nebo splacení jistiny se stornem jen odváže, a to ve stejném dni, kdy bylo přiřazeno; bankovní nebo pokladní doklad pak lze opravit a přiřadit znovu. Změna podkladů ruší platnost náhledu a vyžaduje nové ověření.

Evidence dluhových cenných papírů je určena účetním jednotkám, které účtují podle vyhlášky č. 504/2002 Sb. U firmy v rámci vyhlášky č. 500/2002 Sb. stránka zobrazí vysvětlení a zápis nenabídne.

U doložené korunové hotovostní úhrady cizoměnového dokladu systém načítá nominál z propojené evidence platby. Chybějící nebo nejednoznačná vazba se zobrazí jako nevyřešený podklad a zabrání zaúčtování. Ověřte zdrojový doklad, platbu a její účetní zápis a obnovte náhled.

Následující přehled polí Saldokonto a Devizové účty popisuje průvodce pro účetní rámec 500.

Krok se zpřístupní až po zahájení uzávěrky. Zobrazí přecenění cizoměnových položek kurzem ČNB k rozvahovému
dni (§ 24 odst. 6 a 7 zákona o účetnictví, ČÚS 006 pro rámec 500 a ČÚS 404 pro rámec 504).

1. V části **Saldokonto** zkontrolujte tabulku cizoměnových vydaných (FV) a přijatých (FP) faktur: zbývá v cizí měně, kurz dokladu a kurz ČNB. Změna ocenění od dokladu, přecenění přenesené z minulých let a skutečný zisk nebo ztráta tohoto roku mají samostatné sloupce. Zelená označuje zisk běžného roku, červená ztrátu; změna korunové hodnoty závazku sama o sobě není zisk. Nad tabulkou je pro každou měnu použitý kurz ČNB a datum. Připadne-li rozvahový den na víkend nebo svátek, platí kurz z posledního předchozího pracovního dne a varování se nezobrazí.
2. V části **Devizové účty a valutové pokladny** porovnejte návrhy z účetního deníku s konečnými zůstatky podle výpisů a pokladní knihy. Ověřte účet z osnovy, měnu a **Zůstatek v cizí měně**. Tlačítkem **Přidat řádek pokladny** přidáte řádek, křížkem ho odeberete. Řádek je určen pro účet vedený v jedné cizí měně. Chybějící návrh sám o sobě neznamená nulový zůstatek.
3. Cizoměnové zůstatky účtů **378** a **379** (například eurová záloha od faktora) aplikace přecení sama z účetního deníku. Zobrazí je v samostatné tabulce jen pro čtení. Bere jen řádky v dané měně, korunové pohyby na týchž účtech se nepřeceňují. Tyto účty do devizových účtů nezadávejte, aplikace je tam odmítne.
4. Klikněte na **Přepočítat návrh** (náhled bez zaúčtování).
5. Klikněte na **Zaúčtovat kurzové rozdíly** (jen ve stavu Uzavírá se). Účty se řídí rámcem platným na konci daného období: pro vyhlášku 500 jde o **563** (kurzová ztráta) a **663** (kurzový zisk), pro vyhlášku 504 o **545** a **645**. V rámci 500 se zachovávají vlastní nastavené kontace. Součty jsou pod tabulkami.
6. Potvrďte krok.

Administrátor může přecenění vzít zpět tlačítkem **Zrušit přecenění** (smaže zaúčtovaný zápis).

**Jeden IBAN pro několik měn v rámci 500**

Výpisy stejného účtu v CZK, EUR a USD mohou směřovat na stejnou analytiku 221. Každý výpis zkontrolujte ve vlastní měně. Navazujte na předchozí konečný zůstatek téže měny, přičtěte příjmy a odečtěte výdaje. Ověřte také nezaúčtované pohyby. Shoda součtu výpisu ještě nedokládá shodu s deníkem.

Pokud náhled na účtu zjistí více měn nebo neúplné údaje o měně bankovního zápisu, uvede jej ke kontrole. Uvede také účet, u něhož část zůstatku nemá v deníku částku v cizí měně, typicky počáteční stav zadaný jen v korunách. Takový účet přidejte do tabulky ručně a zůstatek v cizí měně opište z výpisu. Smíšený účet nezadávejte do přecenění jako jednu měnu ani opakovaně pro více měn. Pro každou cizí měnu doložte její zůstatek podle výpisu a jí odpovídající účetní hodnotu v Kč včetně počátečních stavů. Rozdíl mezi hodnotou přepočtenou k rozvahovému dni a účetní hodnotou dané měny zaúčtujte samostatně v deníku. Korunovou část nepřeceňujte. Pokud údaje v deníku chybějí, nejprve je odsouhlaste podle původních dokladů. Samotné vynechání účtu z návrhu rozdíl nezaúčtuje.

Pro samostatné analytiky musí jít účty jednoznačně rozlišit. Pouhé přidání stejného IBANu k další měně nevytvoří samostatnou analytiku. Číslo účtu neupravujte uměle. Před případnou změnou členění odsouhlaste převáděné zůstatky a návaznost na výpisy.

Saldokontní kurzové zisky a ztráty se počítají pro jednotlivé doložené účetní případy. Zisk jedné faktury se při účtování nezapočítává proti ztrátě jiné faktury. Dobropis se posuzuje spolu s původním dokladem, pokud je doložena jejich vazba a stejná protistrana. Přecenění zachovává středisko, projekt i úplné dimenze zdrojového zápisu. Při pokračování z minulého období se odečte pouze prokazatelně přenesené přecenění. Program kontroluje uložený rozpis, účetní zápis, případné storno a návaznost uzavření a otevření knih. Pokud podklady nesouhlasí nebo chybí, přecenění zastaví s konkrétním důvodem; uzavřené knihy automaticky nemění.

**Kurz ČNB k rozvahovému dni zatím není vyhlášený.** Uzavíráte-li rok před 31. 12. nebo dřív, než ČNB vyhlásí kurz k rozvahovému dni (v pracovní den po 14:30), náhled použije poslední známý kurz. U měny se zobrazí varovná ikona a nad tabulkou upozornění s datem použitého kurzu. Přecenění musí použít kurz platný k rozvahovému dni, proto krok s takovým kurzem nejde zaúčtovat:

- Po vyhlášení kurzu klikněte na **Načíst kurz ČNB k …**. Aplikace kurz stáhne a návrh přepočítá.
- Jen výjimečně (například mezitímní uzávěrka pro banku) zaškrtněte **Přesto použít poslední známý kurz** a napište odůvodnění alespoň o 10 znacích. Odůvodnění i použité kurzy se uloží do kroku a do auditní stopy. Po vyhlášení kurzu krok vraťte a spusťte znovu.

Pravidlo platí pro rámec 500 i 504.

**Jak poznáte, že je hotovo:** Aplikace ohlásí **Kurzové rozdíly byly zaúčtovány** a krok je potvrzený.

Pokud se v nastavení nevytváří storno přecenění na začátku nového roku, následující přecenění dopočítá jen
rozdíl proti již zaúčtované účetní hodnotě; předchozí kurzový rozdíl se proto neúčtuje podruhé.

U cizoměnových pohledávek a závazků se otevřená částka určuje v měně dokladu z doložených úhrad a zúčtovaných záloh. Bankovní párování a samostatná evidence téže platby se nezapočítávají dvakrát. Rozporné vazby, storno platby s ponechanou vazbou nebo nedoložitelné rozdělení zálohy vyžadují opravu evidence před přeceněním. Samotný historický údaj o zaplacení se použije jen bez konkrétní evidence úhrad; pokud evidence existuje, má přednost a rozdíl je uveden jako upozornění.

Přecenění ve vyhlášce 500 vynechá doklad s více cizoměnovými řádky na stejném saldokontním účtu, když lze k rozvahovému dni doložit jeho úplné vyrovnání spárovanými bankovními nebo pokladními zápisy.

#### Doklady, u kterých nejde určit zůstatek v cizí měně

Když evidence úhrad zůstatek dokladu nedoloží, krok přecenění nezaúčtuje a místo náhledu ukáže **seznam všech
takových dokladů** po stránkách. Záložky je třídí podle příčiny:

| Skupina | Typická příčina | Náprava |
|---|---|---|
| Měna dokladu a zápisu | Doklad v cizí měně převzatý z jiného systému v Kč: hlavička je v Kč, účetní zápis i bankovní úhrada nesou EUR. | **Doložit z deníku**, je-li zápis i úhrada v měně; korunový doklad **Vyřadit**. |
| Přeplatek | Úhrady převyšují částku dokladu (například dvakrát spárovaná platba). | **Opravit úhrady** na dokladu nebo ve výpisu. Uhrazený doklad lze vyřadit, skutečný přeplatek v měně doložit z deníku. |
| Nesoulad částek, Párování a evidence úhrady, Stornovaná úhrada | Úhrady nesedí s dokladem, párování a evidence úhrady uvádějí jinou částku, úhrada zůstala po stornu. | **Opravit úhrady**. |
| Zálohy, Ruční vypořádání | Nedoložená vazba zálohy nebo ručního zápisu. | Doplňte vazbu na dokladu. |
| Rozhodnutí neplatí | Rozhodnutí účetní deník k rozvahovému dni už nedoloží (například se úhrada rozdělila). | Opravte doklad, nebo rozhodnutí zrušte a rozhodněte znovu. |

U každého dokladu je důvod, částka dokladu, doložené úhrady a rozdíl, jednotlivé úhrady s odkazem do bankovního
výpisu a sloupec **Zůstatek z deníku**: zůstatek v měně, účetní stav v Kč a odhad dopadu přecenění.

Rozhodnutí účetní:

- **Doložit z deníku**: zůstatek v měně i v Kč se vezme ze zápisu dokladu a z úhrad, které patří jen tomuto
  dokladu a jsou zaúčtované na stejném účtu ve stejné měně. Nabízí se jen tam, kde to deník doloží (doklad má na
  účtu jediný řádek, nevypořádává ho zápočet, dobropis, záloha ani ruční zápis a uhrazený doklad v deníku nezůstává
  otevřený). Korunový zbytek vypořádaného dokladu je realizovaný kurzový rozdíl, který úhrada nezaúčtovala;
  krok ho zaúčtuje na 563 nebo 663 spolu s přeceněním. Aplikace důkaz z deníku ověří při každém výpočtu, a když
  přestane platit, přecenění znovu zastaví.
- **Vyřadit z přecenění**: jen doklad s hlavičkou v Kč nebo doklad k rozvahovému dni uhrazený. Neuhrazený doklad
  v cizí měně vyřadit nejde, jeho zůstatek se přecenit musí. Korunový zůstatek, který na vyřazeném dokladu
  případně zůstane, přecenění neřeší; vyrovná ho oprava úhrad.

Doklady vyberete zaškrtnutím, nebo tlačítky **Vybrat doložitelné z deníku** a **Vybrat vyřaditelné** v aktuální
záložce. Před uložením dialog ukáže čísla vybraných dokladů a odhad zisku a ztráty a vyžádá si **odůvodnění**.
Rozhodnutí smí uložit jen uživatel s právem uzávěrky, zapíše se do auditní stopy se jménem a čísly a platí od
začátku období, ve kterém vzniklo. Seznam **Rozhodnutí účetní o zůstatku dokladů** je v kroku nahoře; rozhodnutí
lze zrušit, dokud krok Kurzové rozdíly není zaúčtovaný. V tabulce přecenění je doklad s rozhodnutím označený.

### 72.4.4 Kroky 4 a 5: Dohadné položky a časové rozlišení

Oba kroky fungují stejně. Jde o asistenta pro ruční zaúčtování rozvahových položek k rozvahovému dni.

Položky agendy [Časové rozlišení](125_Casove_rozliseni.md) krok neodkládá ani nerozpouští a řádky dokladů,
ke kterým položka agendy existuje, vynechá. Blok agendy v kroku Časové rozlišení zaúčtuje roční rozpuštění
položek k rozvahovému dni a ukáže nezaúčtované měsíční řádky ke kontrole
([§ 125.10.8](125_Casove_rozliseni.md#125108-uzaverka-prubezny-vykaz-a-projekce-dppo)).

1. Ve formuláři zvolte **Kontaci**:
   - u dohadných položek **Dohadná položka aktivní (388)** nebo **Dohadná položka pasivní (389)**,
   - u časového rozlišení **Náklady příštích období (381)**, **Výdaje příštích období (383)**, **Výnosy příštích období (384)**, **Příjmy příštích období (385)** nebo **Časové rozlišení drobného majetku (381/501)**.
2. Vyplňte kladnou **Částku**, volitelně **Protiúčet** (z účtové osnovy) a povinný **Popis**.
3. Klikněte na **Zaúčtovat zápis**. Vytvořené zápisy se zobrazují v seznamu **Vytvořené zápisy** (číslo dokladu, popis, částka).
4. Dokud je uzávěrka ve stavu Uzavírá se, můžete každý zápis vzít zpět tlačítkem **Stornovat** (vytvoří se zrcadlový protizápis).
5. Krok potvrďte tlačítkem **Potvrdit krok**, nebo **Přeskočit**.

**Automatické návrhy** jsou oddělené od zaúčtování, zápis vždy vytváří účetní po kontrole:

- u **dohadných položek** tlačítko **Navrhnout dohady** načte opakující se měsíční náklady (energie, nájem, telco, cloud), pro které do rozvahového dne nedorazila obvyklá faktura. Aplikace předvyplní dodavatele, poslední doklad, odhad částky a případný protiúčet. Tlačítko **Předvyplnit** je převezme do formuláře,
- u **nákladů příštích období** se nabídnou řádky přijatých faktur s vyplněným obdobím plnění přesahujícím rozvahový den. Aplikace vypočte část připadající na další období a po potvrzení ji zaúčtuje na 381 proti nákladovému účtu, na kterém je doklad zaúčtovaný. Zálohové faktury a daňové doklady k záloze se nenabízejí, odkládá se jen konečná faktura. Vychází z účetního nákladu položky: základ a daň, na kterou nemá firma nárok na odpočet. Neplátce tak odkládá i budoucí část DPH, při poměrném odpočtu se počítá jen neodpočitatelná část. Stejně se nabídnou [ostatní závazky](50_Pruvodce_ucetniho.md#50104-ostatni-pohledavky-a-zavazky) s vyplněným obdobím nákladu: odkládá se z každého nákladového účtu jejich zápisu poměrnou částí jeho obratu (ostatní závazek DPH nemá). Storno či přeúčtování závazku z dřívějšího roku se započte jako dobropis (vrátí zbylou odloženou část do nákladů). Otevření dalšího roku odklad rozpustí ze stejné částky, ze které ho uzávěrka zaúčtovala,
- u **výnosů příštích období** se nabídnou řádky vydaných faktur s vyplněným obdobím výnosu přesahujícím rozvahový den, jejichž zápis leží v uzavíraném roce. Aplikace vypočte poměrně podle dnů část připadající na další období a po potvrzení ji zaúčtuje na vrub výnosového účtu, na který se faktura zaúčtovala, a ve prospěch 384. Daňové doklady k přijaté záloze se nenabízejí. Dobropis se stejným obdobím odklad sníží. Stejně se nabídnou [ostatní pohledávky](50_Pruvodce_ucetniho.md#50104-ostatni-pohledavky-a-zavazky) s vyplněným obdobím výnosu: odkládá se z každého výnosového účtu jejich zápisu poměrnou částí jeho obratu. Storno či přeúčtování pohledávky z dřívějšího roku se započte jako dobropis (vrátí zbylou odloženou část). Otevření dalšího roku odloženou část rozpustí zpět do výnosů (víceleté plnění po ročních tranších),
- odklad i rozpuštění nákladů a výnosů příštích období nese na řádcích 5xx a 6xx stejné dimenze jako řádek dokladu, ze kterého částku přesouvá (středisko, zakázka, u neziskové organizace podle vyhlášky 504/2002 Sb. také činnost, druh činnosti a daňový režim, včetně původu přiřazení). Položky dokladu s různou dimenzí se proto odkládají každá ze své dimenze a výsledek po dimenzi se přes oba roky vyrovná. Účtuje-li doklad převzatý z jiného programu víc vlastních zápisů (skupina zaúčtování, [§ 52.8](52_Ucetni_denik.md#528-krok-za-krokem-preuctovani-z-dokladu)), berou se dimenze a poměr ze všech jeho živých zápisů; zápis navázaný jen jako **Souvisí** ani stornovaný zápis se nepočítá. Nenesou-li položky převzatého dokladu vlastní dimenze, dělí se odklad položky poměrem všech řádků jejího účtu v těchto zápisech (u vyhlášky 504/2002 Sb. tedy i mezi činnosti). Doklad se do odkladu nabízí podle stejných zápisů: vydaná faktura převzatá jen se zápisy ve skupině zaúčtování (bez vlastního zápisu se zdrojem dokladu) se odloží i rozpustí stejně jako faktura s vlastním zápisem a stejně ji upraví i průběžné časové rozlišení ve výkazech. Nesou-li zápisy vydané faktury jediný výnosový účet, odkládá se z něj; jinak se účet, ze kterého se odkládá, bere z nastavení položky. Leží-li výnos či náklad v zápisech na jiném účtu, než dává nastavení, odklad jde z účtu podle nastavení bez dimenzí. Za vlastní odklad dokladu se považuje zápis dokladu na 381 či 384 a ručně navázaný zápis (**Souvisí**) na 381 či 384; zápis z uzávěrky nebo otevření roku navázaný jako **Souvisí** ne, takže odložený doklad s takovou vazbou se rozpustí. Krok si u řádků faktur a ostatních pohledávek a závazků uloží, z jaké částky, za jaké období a z jakých účtů odklad zaúčtoval, a otevření dalšího roku rozpouští právě tento odklad: změna období na řádku, přeúčtování faktury, pohledávky či závazku do dalšího roku ani její storno už rozpuštění od odkladu neodtrhne a 381 či 384 se rozpustí přesně. Dimenze rozpuštění se berou z živých zápisů dokladu, takže co se změní po zaúčtování odkladu (přeúčtování dokladu, výchozí dimenze nebo pravidla dimenzí, dimenze položky), se s odkladem po dimenzích shodovat nemusí; doklad s časovým rozlišením proto upravte před zaúčtováním odkladu. U ostatních pohledávek a závazků se dimenze rozpuštění berou ze zápisů, ze kterých krok odkládal (i ze zápisu později stornovaného), a s odkladem se proto shodují; pravidlo pro odklad zaúčtovaný bez dimenzí se na ně nevztahuje. Období na řádcích vydané faktury nejde změnit v uzavřeném, revidovaném či schváleném roce ani během uzávěrky po zaúčtování kroku. Uzavření knih porovná zaúčtovaný odklad s aktuálním náhledem kroku a při rozdílu (doklad přibyl nebo se změnil po spuštění kroku, krok potvrzený bez zápisu) vyzve krok spustit znovu; vědomě přeskočený krok bez zápisu nekontroluje. Při novém zahájení přerušené uzávěrky se krok Časové rozlišení vrací k potvrzení. Hodnotu dimenze uzavřenou až po zaúčtování dokladu zápis převezme dál. Odklad zaúčtovaný dříve bez dimenzí se rozpustí také bez dimenzí; u účetní jednotky podle vyhlášky 504/2002 Sb. si rozpuštění ponechá jen osy činnosti dokladu (činnost, druh činnosti, daňový režim), bez kterých by nešlo zaúčtovat. Pokud se po zaúčtování dokladu změní výchozí dimenze dodavatele, odběratele, zakázky nebo produktu, případně pravidlo dimenzí, a doklad má na stejném účtu víc položek s různou dimenzí, přeúčtujte ho před uzávěrkou; jinak se odklad může rozdělit podle poměru řádků dokladu. Účet odkladu se řídí zápisem dokladu: náklad či výnos, který zápis přesměroval ze syntetiky na její analytiku (účet položky, produktu či předkontace je syntetika), se odkládá i rozpouští z analytiky, na které zápis nese řádek s dimenzemi položky, i když syntetika mezitím dostala další analytiku. Nese-li zápis položce vyhovující řádky na víc analytikách nebo na žádné, odklad jde bez dimenzí na účet, na který doklad položku zaúčtoval podle nastavení (položka, produkt, předkontace), a zaúčtování ho přesměruje podle osnovy k datu odkladu (u účetní jednotky podle vyhlášky 504/2002 Sb. takový řádek bez os činnosti nejde zaúčtovat: doklad přeúčtujte tak, aby položka ležela na jedné analytice); stejně se mimo vyhlášku 504/2002 Sb. rozpouští odklad zaúčtovaný dříve bez dimenzí. Je-li analytika k datu odkladu či rozpuštění deaktivovaná (například po přestavbě osnovy k 1. lednu), zaúčtuje se odklad či rozpuštění s dimenzemi položky na účet, na který syntetiku k tomu dni přesměruje osnova. V jednoduchém zápisu po dvojicích dostane každý řádek 5xx či 6xx odkladu i rozpuštění vlastní protějšek na 381 nebo 384, který převezme dimenze svého páru, jež sám nemá (i hodnotu uzavřenou po zaúčtování dokladu),
- pro **drobný majetek** zvolíte politiku **Bez rozlišení**, **Poměrně dle data pořízení** (poměr podle budoucí, nespotřebované doby užitku), nebo **Paušální %** (pevné procento). Náhled porovná cenu karet s rozpisem nákladů 501 a po potvrzení vytvoří časové rozlišení na 381. Politika se ukládá per období (ne per firma). Řádek ve prospěch 501 nese dimenze nákladu, který se odkládá (středisko, zakázka, u vyhlášky 504/2002 Sb. osy činnosti, včetně původu přiřazení): při poměrném rozlišení podle dokladu každé karty (položka přijaté faktury, jinak náklad 501 faktury nebo pokladního dokladu), u paušálu poměrem obratu 501 drobného majetku po kombinacích dimenzí. Nese-li doklad bez vazby na položku na 501 i jiný náklad, odklad se rozdělí poměrem obou; přesné rozlišení dá vazba karty na položku faktury. U paušálu se dobropis na jiné kombinaci objeví na straně MD 501. Nejde-li u faktury dohledat účet položky (například chybí kurz), dělí se odklad poměrem nákladů 501 dokladu. Nenese-li zápis dokladu dimenze, které má položka dnes (změnily se po zaúčtování), dělí se odklad poměrem kombinací na účtu položky; leží-li položka na účtu z pravidla, který zápis přesměroval na jedinou analytiku, poměrem nákladů 501 dokladu. Změní-li se dimenze položky po zaúčtování na hodnotu, kterou na dokladu nese jiná položka, převezme odklad tuto hodnotu; doklad proto před uzávěrkou přeúčtujte stejně jako u nákladů příštích období. Řádek jde z analytiky účtu 501, na které náklad v zápisu dokladu leží (například 501.900 nebo analytika účtotvorného střediska), takže odklad sníží náklad tam, kde je; účtotvorná dimenze ho dodatečně nepřesměruje. U převzaté faktury, kterou účtují zápisy ve skupině zaúčtování, se dimenze i analytika berou z nich stejně jako u nákladů příštích období; zápis navázaný jen jako **Souvisí** se nepočítá. Převzatý pokladní doklad bere dimenze jen ze zápisu, který nese jeho zdroj; leží-li náklad 501 v dalším zápisu převodu, odklad dimenze nemá a u vyhlášky 504/2002 Sb. krok kartu odmítne (zvolte politiku **Bez rozlišení**). Leží-li náklad položky na jiném účtu (518) nebo je analytika k rozvahovému dni neaktivní, jde řádek na účet pravidla (501). Je-li analytika odkladu k datu rozpuštění deaktivovaná, rozpustí se odklad na její syntetiku, kterou zaúčtování vede podle osnovy k tomu dni. Rozpuštění v dalším roce zrcadlí řádky odkladu i s dimenzemi. U paušálu se báze i váhy kombinací berou v Kč podle kurzu dokladu, takže každá kombinace nese paušální procento ze své částky. U účetní jednotky podle vyhlášky 504/2002 Sb. musí náklad nést osu činnosti. Při poměrném rozlišení proto krok odmítne kartu bez vazby na přijatou fakturu nebo pokladní doklad i kartu, jejíž doklad není zaúčtovaný nebo osu činnosti nenese. U paušálu z rozpisu 501 rozhodují faktury rozpisu, krok odmítne fakturu, která osu činnosti nenese. Hláška je vždy vyjmenuje; doplňte vazbu u karty, případně doklad zaúčtujte s osami činnosti. Paušál bez faktur drobného majetku v rozpisu 501 (nebo se záporným či nulovým rozpisem, kdy dobropisy převáží faktury) bere bázi z karet, a proto u něj rozhodují doklady karet jako při poměrném rozlišení.

Během roku, ještě před uzávěrkou, ukáže stejný odklad nákladů a výnosů příštích období výsledovka a rozvaha s volbou **Průběžné časové rozlišení a odpisy** ([§ 58.7.7](58_Vysledovka_druhova.md#5877-prubezne-casove-rozliseni-a-odpisy)). Počítá se stejným pravidlem jako tento krok, ale jen ve výkazu, do deníku nic nezapisuje. Po zaúčtování kroku výkaz k rozvahovému dni doklady s už zaúčtovaným odkladem neupravuje.

**Jak poznáte, že je hotovo:** U kroku je datum potvrzení a zápisy jsou v seznamu vytvořených zápisů.

> [!WARNING]
> Režim **Poměrně dle data pořízení** odkládá na 381 **budoucí (dosud nespotřebovanou) část** ceny, tedy tu
> část doloženého intervalu užitku, která leží za rozvahovým dnem. Interval se zjednodušeně bere jako okno
> o délce účetního období počínající dnem pořízení; uplynulá část do rozvahového dne je náklad tohoto roku,
> zbytek se odloží. Pořízení na konci roku proto odloží téměř celou cenu, pořízení na začátku roku téměř nic
> (formule: cena × zbývající dny za rozvahovým dnem / počet dnů období). Jde o zjednodušený předpoklad
> rovnoměrného ročního užitku, ne o zákonný výpočet: na 381 patří jen prokazatelná budoucí část (§ 7 zákona
> o účetnictví, věrný a poctivý obraz). Použijte jej až po ověření podle doložené doby plnění. Rozpuštění se
> navíc provede celé v následujícím roce, takže víceleté plnění vyžaduje ruční harmonogram.

**Drobný majetek se neodpisuje.** V roce pořízení jde celý do nákladů (501, § 26 odst. 2 písm. a) zákona
o daních z příjmů). Jeho rozprostření na 381 je volitelná účetní politika (§ 7 zákona o účetnictví), ne zákonná
povinnost, proto nikdy natvrdo 50 %. Hranice 80 000 Kč je daňový limit hmotného majetku, ne účetní hranice
časového rozlišení. Pevné procento se počítá z čistého obratu účtu 501 „drobný majetek" v Kč (po odečtení dobropisů,
faktury v cizí měně kurzem dokladu), ne z evidence karet. Zálohové výzvy, daňové doklady k záloze a nezaúčtované
koncepty do obratu nepatří: náklad 501 nese až konečná faktura. Paušál vyžaduje zdokumentovaný **limit významnosti** (báze 501) a není nástrojem na volné
vyhlazení výsledku: musí odpovídat obhajitelné, konzistentně uplatňované vnitřní politice pro homogenní
nevýznamný soubor. Jinak odložte jen prokazatelnou budoucí část podle druhu výdaje a doložené doby.

Náhled i kontrola úplnosti evidence drobného majetku počítají stejné karty: pořízené v roce, bez karet vrácených
dodavateli dobropisem v témže roce (nákup i vratka se v obratu 501 vyruší). Karta vyřazená jinak (rozbitá,
prodaná, zlikvidovaná) svůj náklad v roce pořízení měla, proto se počítá.

Je-li odklad drobného majetku v roce už zaúčtovaný jiným zápisem (ruční interní doklad MD 381 / D 501, převod
z jiného programu), náhled ho ukáže i s čísly dokladů a krok nový odklad nezaúčtuje, protože by ho zdvojil.
Krok Časové rozlišení pak jen potvrďte, nebo jiný zápis nejdřív stornujte. Rozpuštění loňského odkladu (MD 501 / D 381)
se za odklad nepočítá. V roce s uzávěrkou převzatou z původního systému krok odklad drobného majetku neúčtuje vůbec,
stejně jako odpisy.

Opakované spuštění řízeného časového rozlišení aktualizuje příslušný uzávěrkový zápis místo založení
duplicity. Náhled však neumí poznat, zda smlouva skutečně pokračuje, zda je plnění dodáno ani zda se na
případ vztahuje zásada nevýznamnosti. Účetní musí ověřit období plnění, částku, zvolenou metodu a uložit
smlouvu, fakturu nebo výpočet jako průkazný podklad.

> [!TIP]
> Evidenční podklad pro přiznání daně z příjmů právnických osob (rozdíl daňových a účetních odpisů,
> zůstatkové ceny vyřazeného majetku s klasifikací daňové uznatelnosti, zůstatky 388/389 a 563/663) najdete
> v samostatné sestavě úprav základu daně.

### 72.4.5 Krok 6: Opravné položky k pohledávkám

Volitelný krok pro tvorbu opravných položek k pohledávkám po splatnosti (zásada opatrnosti, § 25 odst. 3
zákona o účetnictví).

1. Klikněte na **Načíst pohledávky**. Z aging saldokonta účtu 311 k rozvahovému dni se sestaví tabulka otevřených pohledávek s dny a měsíci po splatnosti (**Měs. po spl.**) a se sloupcem **Návrh**.
2. U každé pohledávky zadejte skutečnou částku **Zákonná OP (558)** (daňově uznatelná) a/nebo **Účetní OP (559)** (nad rámec zákona, daňově neúčinná). Zadáváte **požadovaný konečný stav**, nikoli částku nové tvorby. Nula nebo prázdné pole opravnou položku zruší. Zápornou nebo nečitelnou částku aplikace označí u pole a nic nezaúčtuje.
3. Ve sloupci **Paragraf ZoR** u každé zákonné OP vyberte ustanovení, podle kterého se uplatňuje: **§ 8** (pohledávky za dlužníky v insolvenčním řízení), **§ 8a** (nepromlčené pohledávky), **§ 8b** (ručení za celní dluh) nebo **§ 8c** (drobné pohledávky). Volba je předvyplněná návrhem aplikace, ale rozhoduje účetní.
4. Klikněte na **Zaúčtovat opravné položky**, u rozsáhlého seznamu na **Zaúčtovat položky stránky**.
5. Potvrďte krok, nebo ho přeskočte.

**Jak poznáte, že je hotovo:** Aplikace ohlásí **Opravné položky byly zaúčtovány**.

Návrh aplikace pouze **nabízí**:

- **§ 8c ZoR**: drobné pohledávky **do 50 000 Kč** (opravné položky tvořené do 31. 12. 2025 do 30 000 Kč) nad **12 měsíců** po splatnosti, 100 %. Limit se řídí rozvahovým dnem, ke kterému se opravná položka tvoří, takže hospodářský rok končící v roce 2026 už má limit 50 000 Kč,
- **§ 8a ZoR**: nad **18 měsíců** 50 %, nad **30 měsíců** 100 %.

Aplikace přenese dosavadní OP a zaúčtuje pouze změnu: navýšení **MD 558/559 / D 391**, snížení opačně. Při nezměněném
stavu nový účetní zápis nevzniká. Opakovaný běh upravuje pouze pohyb v právě uzavíraném roce; zápisy uzavřených
let zachovává.

Pohledávky se zobrazují po 100 položkách. Součty v tabulce patří k zobrazené stránce; limit § 8c se přesto
vyhodnocuje ze všech otevřených pohledávek za daným dlužníkem. **Zaúčtovat položky stránky** mění pouze
zobrazené položky, OP z jiných stránek zachovává. Nulová částka rozpustí přenesenou OP v aktuálním roce,
případně odstraní její tvorbu v témže roce. Historické zápisy nemaže. Před přechodem na jinou stránku změny
zaúčtujte, nebo je zahoďte opětovným načtením. Vrácení celého kroku ruší pohyby aktuálního roku ze všech stránek.

Paragraf ZoR je jediný podklad pro rozpad **tabulky C přílohy č. 1 II. oddílu** přiznání DPPO (§ 8 řádky 3/4,
§ 8a řádky 6/7, § 8b řádky 8/9, § 8c řádky 10/11). Z hlavní knihy paragraf odvodit nejde, kontace 558/391 je
pro všechny stejná. Bez vyplněného paragrafu přiznání rozpad nevygeneruje a upozorní na to varováním.

Účet **559** je v účtové osnově označen jako daňově neuznatelný, takže se účetní OP automaticky promítne do úprav
základu daně (DPPO); zákonná OP na **558** zůstává daňově uznatelná. Pohledávka, která může být promlčená, je
označena varováním (ověřte uznání dluhu nebo stavění lhůty).

### 72.4.6 Krok 7: Daň z příjmů

Volitelný krok pro zaúčtování **předpisu splatné daně z příjmů** k rozvahovému dni (**MD 591 / D 341**).

1. V panelu zkontrolujte přednabídnutou částku **Návrh z DPPO přiznání** (z finalizovaného přiznání DPPO téhož roku, pokud existuje a účetnictví se od jeho finalizace nezměnilo tak, aby to změnilo daň; drobný rozdíl výsledku hospodaření bez dopadu na daň panel jen ukáže) a zůstatky účtů 341 (zaplacené zálohy) a 591 před uzávěrkou roku. Odkaz **Report úprav základu daně (podklad)** vede na sestavu jako podklad.
2. Není-li finalizované přiznání nebo se účetnictví po jeho finalizaci změnilo, aplikace daň dopočte z účetnictví a upozorní, ať ji před zaúčtováním ověříte. Dopočet počítá stejně jako náhled přiznání DPPO: včetně uložených voleb přiznání (ztráta, odpočty, dary, slevy, u vyhlášky 504 také snížení základu daně podle § 20 odst. 7 ZDP) a včetně předpokládaného dopadu kroků uzávěrky, které ještě nejsou zaúčtované. Krok Zásoby jde v rámci 500 až po dani, návrh proto už počítá s konečným stavem zásob podle skladové evidence a po zaúčtování zásob se nezmění. U neziskové organizace (vyhláška 504) se dopočet bere z výpočtu DPPO nad potvrzeným daňovým posouzením; když posouzení chybí nebo zastaralo, panel napíše proč. Případně částku zadejte ručně.

   Panel pod částkou uvádí, ze kterého přiznání volby pocházejí:

   - Bere se poslední varianta řady řádné, opravné, dodatečné, která má uložené volby. Pouhé otevření nové varianty bez uložení nic nemění.
   - Změnily-li se knihy po finalizaci, použijí se volby finalizovaného přiznání nad aktuálními knihami.
   - Bez uloženého přiznání se daň počítá bez ztráty, darů a slev. Chcete-li je zahrnout, vyplňte je v přiznání DPPO na záložce **Úpravy a odpočty** a uložte.
   - Neplatné nebo neúplné volby uzávěrku nezastaví. Panel uvede důvod a tlačítko **Otevřít přiznání DPPO** vede k opravě. Totéž platí pro odečet ztráty, která není v evidenci ztrát.
3. Zadejte kladnou **Splatnou daň**. U neziskové organizace zvolte, do které **činnosti** daň patří (hlavní nebo hospodářská), protože každý nákladový řádek výkazu 504 nese činnost. Klikněte na **Zaúčtovat daň**. Zápis dostane číslo z řady UZ.
4. Potvrďte krok.

**Jak poznáte, že je hotovo:** Aplikace ohlásí **Splatná daň byla zaúčtována**.

Je-li daň v roce už zaúčtovaná jiným zápisem (například ručním interním dokladem), panel ukáže zaúčtovanou částku
a místo zaúčtování nabídne tlačítko **Potvrdit zaúčtovanou daň**. Krok se potvrdí bez nového zápisu, protože nový
předpis by daň zdvojil; zaúčtování server v takovém roce odmítne vždy, nejen při shodné částce, protože výsledkem by
byl součet obou zápisů. Chcete-li daň zaúčtovat průvodcem, jiný zápis nejdřív stornujte.

Částku vždy potvrdí účetní. Zaúčtování je idempotentní (opakování přepíše týž zápis, nevznikají duplicity), krok lze
přeskočit a uživatel s právem uzávěrky ho může vzít zpět. U fyzické osoby se daň z příjmů na 591/341 neúčtuje; průvodce krok
označí jako nepoužitelný a vyžaduje jeho vědomé přeskočení. Stejně u veřejné obchodní společnosti: daň ze zisku jí nevzniká,
základ daně se celý daní u společníků (§ 18b odst. 1 a § 7 odst. 4 ZDP), krok Daň z příjmů i Odložená daň proto přeskočte.
Komanditní společnost daň účtuje jen z části základu, která nepřipadá komplementářům (viz kapitola Daň z příjmů).
Výsledek hospodaření obě společnosti převedou na společníky v kroku
[Převod podílu společníkům](#7249-krok-9a-prevod-podilu-spolecnikum).

> [!TIP]
> Kroky Opravné položky a Daň z příjmů musí být před uzavřením knih dokončené nebo vědomě přeskočené, protože
> ovlivňují výsledek hospodaření.

Vezmete-li po zaúčtování nebo potvrzení daně zpět krok, který mění výsledek hospodaření (Odpisy majetku, Kurzové
rozdíly, Dohadné položky, Časové rozlišení, Opravné položky, Zásoby), případně stornujete jeho asistovaný zápis,
krok Daň z příjmů zůstane hotový, ale panel ohlásí, že daň je potřeba přepočítat, a uvede, který krok to způsobil.
Knihy do té doby uzavřít nejde. Daň zaúčtujte znovu, nebo ji tlačítkem **Potvrdit daň beze změny** potvrďte, pokud
částka platí dál.

U neziskové organizace (vyhláška 504) je krok Zásoby před daní: zápis zásob mění náklady, ze kterých vychází daňové
posouzení a výpočet daně. Daň proto nejde zaúčtovat, dokud krok Zásoby (je-li sklad zapnutý) není hotový.

### 72.4.7 Krok 8: Odložená daň

Volitelný krok pro zaúčtování **odložené daně** z přechodných rozdílů mezi účetní a daňovou hodnotou (ČÚS 003).
Podle § 59 vyhlášky 500/2002 Sb. o ní povinně účtují účetní jednotky s povinným auditem a konsolidační celky,
ostatní firmy dobrovolně. Krok proto uzavření knih neblokuje; nepotřebujete-li ho, klikněte na **Přeskočit**.

1. Panel ukáže přechodné rozdíly k rozvahovému dni (typicky rozdíl účetní a daňové zůstatkové ceny majetku), sazbu daně platnou pro rok, ve kterém se rozdíly vyrovnají, **Vypočtenou odloženou daň**, zůstatky účtů 481 a 592 a **Návrh zápisu**. Odložená daň se po letech nekumuluje, zápis dorovnává zůstatek 481 na vypočtenou hodnotu.
   Mezi rozdíly patří i daňová ztráta, kterou ještě půjde odečíst: bez částí uplatněných do konce období a bez ztrát, kterým období pro odečet skončilo. Odečet a nová ztráta uzavíraného roku se do výpočtu dostanou uzamčením přiznání, do té doby na to krok upozorní.
2. Zkontrolujte nebo upravte **Odloženou daň k zaúčtování**. Kladná částka je závazek (592/481), záporná pohledávka (481/592). Odchylku od výpočtu můžete zdůvodnit.
3. U pohledávky potvrďte posouzení, že bude dosaženo základu daně, o který ji lze uplatnit (§ 59 odst. 4 vyhlášky). Bez potvrzení se pohledávka nezaúčtuje.
4. Klikněte na **Zaúčtovat odloženou daň**. Zápis dostane číslo z řady UZ, opakované zaúčtování přepíše týž zápis.

**Jak poznáte, že je hotovo:** Aplikace ohlásí **Odložená daň byla zaúčtována** a krok má zelenou fajfku.

### 72.4.8 Krok 9: Zásoby

Krok je aktivní u firmy se zapnutým skladem v podvojném účetnictví. Ostatním
firmám se přeskočí sám. Rozhoduje způsob účinný v uzavíraném období.

**Způsob A v rámci vyhlášky 500/2002 Sb.**

Ještě v otevřeném období projděte panel **Zásoby před uzávěrkou**.
Po opravě se vraťte do průvodce a zvolte **Načíst znovu**.

- **Brání zahájení uzávěrky**. Dokončete import a vyrovnejte účty pořízení.
  Odkazy **Otevřená pořízení** a **Případy vypořádání** se zobrazí podle
  oprávnění a zapnutých voleb firmy.
- **Opravit před dokončením kroku Zásoby**. Otevřete uvedený skladový doklad
  nebo příslušnou kontrolu. Zkontrolujte syntetiky i analytiky a zápisy
  opravných položek. Potřebná zaúčtování proveďte v otevřeném období.
- **K doložení v kroku Zásoby**. Ověřte vzájemně vyrovnané položky
  a zůstatky mimo evidenci. Vysvětlení uložte v kroku Zásoby. Po změně
  podkladů zopakujte kontrolu i v případě, že už jste poznámku uložili.
- **DPH k ověření bez blokace uzávěrky**. Při zapnutém daňovém posouzení
  otevřete z přehledu protokol úbytku nebo přímo podání v archivu.
  Podklady ověřte podle [postupu k DPH](41_Vykazy_DPH.md).
  Pokud archiv nevidíte, předejte ověření kolegovi s přístupem k výkazům.

Pokud se změnila cena reklamního předmětu přes hranici 500 Kč, otevřete
z přehledu přeceněné předměty. U schváleného návrhu přeúčtování úbytku
bez zápisu otevřete uvedený protokol a ověřte deník. Po připojení zápisu
obnovte přehled pro další doklad. Tyto kontroly uzávěrku samy neblokují.
Podrobnosti najdete v [manuálu skladu](37_Sklad.md).

Než uzávěrku zahájíte, vyřešte také případná neposouzená manka. Odkaz na
daňové posouzení otevře období uzávěrky včetně hospodářského roku. Ověřte
částku přičtenou na řádku 40 DPPO a po zaúčtování daně aktualizujte inventuru
účtů o nové zůstatky. Při neúplném načtení kontrol nejdřív obnovte přehled.

Nenulové účty pořízení vyřešte před zahájením uzávěrky. Pokud probíhá
uzávěrka zahájená dříve, zkontrolujte už vytvořené účetní zápisy. Je-li
přerušení zablokované, nejprve vraťte související kroky. Po přerušení
zůstanou skladové koncepty i měsíční zámky zachované. V otevřeném období
dokončete vypořádání a kontrolu zopakujte.

1. V sestavách skladu otevřete **Kontrolu způsobu A** ke konci období.
   Porovnejte ocenění podle druhu s hlavní knihou včetně analytik (standardně
   materiál 112, zboží 132 a výrobky 123). Vyřešte rozdíly i chybějící zápisy
   u pohybů a oprav ocenění. Při převodu z jiného programu ověřte zvlášť
   převzaté počáteční stavy skladu a hlavní knihy.
2. Vyrovnejte účty pořízení 111 a 131 včetně analytik. Dohledejte fakturu
   a příjemku. Prověřte odlišné ceny, dopravu a okamžik převzetí. Při zapnuté
   volbě **Nevyfakturované dodávky a zásoby na cestě** otevřete **Otevřená
   pořízení**. Z doložených řádků připravte návrhy. V **Případech vypořádání**
   potvrďte převedení na 119 či 139 nebo dohad na 389. Shodný zápis z deníku
   připojte jen jednou. Uložte přehled a termíny další kontroly. Bez této volby
   doložte ruční zápisy a jejich následné vypořádání.
   Příklad pro fakturu na deset kusů po 100 Kč a příjem čtyř kusů do konce
   roku. Před spuštěním uzávěrky otevřete z kontroly účtu 131 příslušné
   pořízení. Ověřte přechod vlastnictví. Pokud vám zbývajících šest kusů
   patří a jsou na cestě, doložte je a potvrďte 600 Kč MD 139 / D 131
   (u materiálu MD 119 / D 111). Načtěte kontrolu znovu. Po otevření knih
   ověřte 400 Kč na skladě a 600 Kč na cestě. Po příjmu zbývajících kusů
   otevřete původní případ a uvolněte přijaté množství. Ověřte 1 000 Kč
   na skladě a nulu na pořízení i na cestě. Pouhé chybění příjemky ještě
   nedokládá, že zásoby byly ke konci roku vaše.
   U zamčené příjemky zkontrolujte datum a rozdělení pozdní úpravy mezi
   sklad a náklady. U dodavatelské vratky otevřete přijatý dobropis a ověřte
   vypořádání ceny i analytik podle [postupu ve skladu](37_Sklad.md).
   Zápis po rozvahovém dni ponechá starší sestavu beze změny. K rozvahovému
   dni proto ověřte také odpovídající dohad a jeho následné zúčtování.
3. Při nulovém zůstatku ověřte také položky bez přímé vazby. Samotné
   vyrovnání částek nemusí znamenat, že jde o stejnou dodávku. Pokud zůstanou
   takové položky po věcném vypořádání, do kroku zásob napište vysvětlení
   o délce 10 až 1 000 znaků, například čísla dokladů a ručního zápisu.
   U řádků označených MJ porovnejte starý doklad s převodem balení a doložte
   skutečné převzetí. Poznámka nedovoluje obejít rozdíl ani nenulový zůstatek.
4. Spusťte kontrolu a potvrďte krok. Další zápis zásob nevznikne. Při uzavírání
   knih se stav znovu ověří. Pokud se podklady mezitím změnily, vraťte kontrolu,
   ověřte změny a krok opakujte.

**Kontrola podkladů k závěrce**

- Odsouhlaste hodnotu brutto s hlavní knihou, zůstatky opravných položek
  na účtech skupiny 19 s evidencí a hodnotu netto po odečtení opravných
  položek. U vyprodané karty se zbylou opravnou položkou 700 Kč ověřte
  a doložte rozpuštění 700 Kč. U částečného výdeje ověřte nový odhad prodejní
  ceny po odečtení nákladů na prodej. Po vratce nebo stornu posouzení
  zopakujte. Kontrola sama nevytváří zápis o rozpuštění.
- Zůstatek 19x, který vznikl mimo evidenci opravných položek (převod z jiného
  systému nebo ruční zápis), uzávěrku neblokuje. V kontrole je označený jako
  vedený mimo evidenci. V kroku **Zásoby** popište jeho původ a posouzení.
  Blokuje jen opačný rozdíl, kdy evidence obsahuje opravnou položku bez
  zápisu v hlavní knize.
- Když se po kontrole zásob změní podklady, **Uzavřít knihy** vás vrátí
  do kroku **Zásoby**. Poslední poznámka zůstane předvyplněná, ověřte ji
  a kontrolu zopakujte.
- Porovnejte seznam přímé spotřeby se skutečnými zbytky materiálu. U rozdílů
  dohadů založte v detailu případu posouzení včetně dne zjištění a dopadu
  do obou roků. Prověřte také záložku **Přelom období** a stáhněte úplný
  kontrolní přehled v CSV.
- Ověřte samostatně každou analytiku. Prověřte také čekání na předání,
  neuzavřené reklamace a zboží v karanténě. U dodávek na přelomu roku porovnejte
  data převodu vlastnictví s účetními doklady i se skutečným vydáním.
- U manka, škody nebo likvidace založte důkazy a posuďte daň z příjmů a DPH.
  Prověřte výši nerozpuštěných opravných položek proti zbývajícím zásobám.
  Případnou odloženou daň posuďte samostatně. Shoda skladových účtů tyto
  úkoly nepotvrzuje.
- Při souběžné práci v dalším roce uložte v **Počátečních stavech** pracovní
  verzi ke dni začátku nového období A. Po otevření znovu načtěte porovnání.
  Změny na kartách vysvětlete a porovnejte otevírací zápis. Podrobné postupy
  a příklady dílčích uvolnění najdete v [kapitole Sklad](37_Sklad.md).

**Přechod do dalšího období.** O tom, zda se po otevření rozvahy zásoby rozpustí
do nákladů, rozhoduje způsob pro nové období. Při B → A i A → A zůstávají na
zásobách. Při B → B i A → B se rozpustí. Nastavte způsob před otevřením knih.

**Způsob B**

1. Krok je dostupný až po zahájení uzávěrky. Zobrazí konečný stav zásob k rozvahovému dni po druzích (**Materiál (112 / 501)**, **Zboží (132 / 504)**, **Výrobky (123 / 583)**), inventurní manka (549) a přebytky (648), již zaúčtované zápisy a **Podklady k ověření**.
2. Klikněte na **Zaúčtovat / přepočítat zásoby**. Zápisy se vytvoří nebo přepočtou.
3. Potvrďte krok.
4. Potřebujete-li krok vrátit, klikněte na **Zrušit uzávěrku zásob** (s oprávněním k uzavírání období).

**Jak poznáte, že je hotovo:** Aplikace ohlásí **Uzávěrka zásob byla zaúčtována**, nebo u firmy bez skladu
**Krok zásob byl přeskočen**.

Má-li firma zapnuté [účetní FIFO](37_Sklad.md#371233-ucetni-oceneni-metodou-fifo) účinné k rozvahovému dni,
ukazuje tabulka konečného stavu štítek **Účetní FIFO od {datum}** a konečný stav zásob (**112 / 501**,
**132 / 504**, **123 / 583**) vychází z hodnoty zbylých vrstev FIFO. Jinak se štítek nezobrazí a stav je
oceněn váženým průměrem.

Backend podle skladové evidence k rozvahovému dni připraví samostatné idempotentní zápisy pro konečný stav
materiálu **112/501**, zboží **132/504** a výrobků **123/583**, reklasifikaci inventurních mank na **549** a inventurní
přebytky na **648**. Při otevření dalšího roku se konečný stav zrcadlově rozpustí. Výpočet vychází ze skladových
dokladů a inventur, ale účetní musí před spuštěním doložit fyzickou inventuru, ocenění, neidentifikované doklady
a posouzení mank a přebytků.

Během roku, ještě před uzávěrkou, ukáže stejný konečný stav zásob výsledovka a rozvaha s volbou
**Průběžné ocenění zásob** ([§ 58.7.8](58_Vysledovka_druhova.md#5878-prubezne-oceneni-zasob)). Počítá se ze stejných podkladů
a kontací jako tento krok, ale jen ve výkazu, do deníku nic nezapisuje. Po provedení kroku výkaz
zásoby za toto období neupravuje.

### 72.4.9 Krok 9a: Převod podílu společníkům

Krok mají jen **veřejná obchodní společnost** a **komanditní společnost** (právní forma v nastavení firmy). Při
uzavírání knih zaúčtují nárok společníků na podíl na výsledku hospodaření (ČÚS 002 body 2.2.4 a 2.2.5, ČÚS 017).
Ve výkazu zisku a ztráty jde převod na řádek **M. Převod podílu na výsledku hospodaření společníkům** (v účelovém
členění **K.**), v rozvaze na **Závazky ke společníkům** (C.II.8.1), u ztráty na **Pohledávky za společníky** (C.II.2.4.1).
Ostatním firmám se krok v průvodci nezobrazí.

| Společnost | Co se převádí | Zápis |
|---|---|---|
| Veřejná obchodní | celý výsledek hospodaření po zdanění, zisk i ztráta (§ 112 ZOK) | zisk MD 596 / D 364, ztráta MD 355 / D 596 |
| Komanditní | podíl komplementářů na výsledku před zdaněním, zisk i ztráta (§ 126 odst. 1 ZOK) | stejně, jen podíl komplementářů |

Krok převádí konečný výsledek hospodaření, proto jde až po všech krocích, které ho mění (Daň z příjmů, Odložená daň,
Zásoby). Dokud nejsou hotové nebo přeskočené, panel je vyjmenuje a tlačítkem otevře.

1. Otevřete krok **Převod podílu společníkům**. Panel ukáže výsledek hospodaření před zdaněním a po zdanění, u komanditní společnosti podíl komplementářů a částku převodu.
2. V části **Společníci** zadejte jména a podíly v procentech podle společenské smlouvy. Podíl zadejte všem, nebo nikomu, pak se převod dělí rovným dílem. U komanditní společnosti uvádějte jen komplementáře. Seznam se pamatuje pro další roky.
3. Klikněte na **Přepočítat náhled** a zkontrolujte rozpis po společnících a **Předpis**. Každý společník dostane vlastní analytiku (například 364.001), krok ji při zaúčtování založí v účtové osnově. Existující analytiku se stejným názvem použije znovu.
4. Klikněte na **Zaúčtovat převod**. Zápis dostane číslo z řady UZ.

**Jak poznáte, že je hotovo:** Aplikace ohlásí **Převod podílu společníkům zaúčtován** a krok má zelenou fajfku.
U veřejné obchodní společnosti pak uzavření knih vykáže nulový výsledek hospodaření za účetní období.

Upozornění v panelu:

- **Podíl komplementářů není zadaný**: počítá se zákonná polovina (§ 126 odst. 1 ZOK). Jiný podíl ze společenské smlouvy zadejte v přiznání k dani z příjmů právnických osob (odkaz **Otevřít přiznání k dani z příjmů**). Krok i přiznání (ř. 201) pak počítají se stejným procentem.
- **Podíly společníků nejsou zadané**: převod se dělí rovným dílem (§ 112 odst. 1 ZOK). Zákonné rozdělení zisku přiznává každému společníkovi nejdřív 25 % ze splacených vkladů (§ 112 odst. 2 ZOK). Vklady aplikace neeviduje, proto při rozdílných vkladech zadejte podíly v procentech.
- **Ztráta komanditní společnosti**: na komplementáře se převede jen jejich část. Zbytek ztráty zůstává ve společnosti, komanditisté ztrátu nenesou (§ 126 odst. 3 ZOK).
- **Převod zaúčtovaný mimo průvodce**: je-li na účtu 596 jiný zápis, krok zaúčtuje jen rozdíl do celkového převodu. Zápisy jsou v panelu s odkazem do deníku.

Opakované zaúčtování přepíše týž zápis. Uživatel s právem uzávěrky může krok vzít zpět, zápis se smaže s auditní
stopou, založené analytiky v osnově zůstanou. Změní-li se výsledek hospodaření po zaúčtování převodu (vrácený krok,
nový zápis), uzavření knih se zablokuje a panel ukáže rozdíl. Převod zaúčtujte znovu. Rozdělení zisku komanditistům
po schválení závěrky do kroku nepatří, účtuje se v rozdělení výsledku hospodaření
([§ 72.7](#727-krok-za-krokem-rozdeleni-vysledku-hospodareni)).

Výsledek hospodaření v přiznání k dani z příjmů (ř. 10) se bere před převodem podílu, účtová skupina 59 se do něj
nepočítá.

## 72.5 Krok za krokem: uzavření knih a otevření nového roku

### 72.5.1 Krok 10: Uzavření knih

1. Ověřte, že je období ve stavu Uzavírá se, kontroly v kroku 1 nemají chybu a všechny předchozí kroky jsou potvrzené nebo přeskočené.
2. S právem uzávěrky klikněte na **Uzavřít knihy** a potvrďte dialog **Uzavření účetních knih**.
3. Změní-li závěrkové zápisy zůstatky po uložení inventarizace, aplikace uzavření zablokuje. Otevřete **Inventarizaci rozvahových účtů**, potvrďte skutečné stavy a vraťte se k uzavření knih.
4. Jsou-li v období nezaúčtované aktivní doklady, aplikace uzavření zablokuje. Uzavřít přes ně lze jen s doloženým důvodem (**Důvod override**, tlačítko **Uzavřít přes nezaúčtované**). Výjimka se zapíše do auditní stopy.

Účty uzávěrky se volí podle účetního rámce účinného pro období:

| Úloha účtu | Rámec 500 | Rámec 504 |
|---|---|---|
| Počáteční účet rozvažný | 701 | 961 |
| Konečný účet rozvažný | 702 | 962 |
| Výsledek běžného období | 710 | 933 |
| Výsledek ve schvalovacím řízení | 431 | 931 |

Zaúčtuje se uzávěrkový zápis:

- **výsledkové účty (5xx/6xx)** se uzavřou přes účet **710** v rámci 500,
  nebo **933** v rámci 504,
- **rozvahové účty** se uzavřou přes **702** v rámci 500, nebo **962** v rámci 504,
- vypočte se **výsledek hospodaření** a období přejde do stavu **Uzavřené**.

Doklad dostane číslo z řady UZ (viz [§ 72.8](#728-krok-za-krokem-ciselne-rady-a-nastaveni-uzaverky)).

**Jak poznáte, že je hotovo:** Aplikace ohlásí **Účetní knihy byly uzavřeny**. Panel zobrazí **Výsledek
hospodaření**, **Doklad** a odkaz **Zobrazit uzávěrkové zápisy v deníku**.

Uzavření knih zároveň zmrazí kategorii účetní jednotky a automaticky předvyplněné sekce přílohy k závěrce
(identifikace, kategorie, období). Selže-li zmražení, knihy se uzavřou, ale panel kroku ukáže varování.
Schválení závěrky zmražení zopakuje a dokud se nepodaří, období neschválí. Když kategorii nejde vyhodnotit,
příloha v náhledu ukáže nejužší rozsah (mikro), sekce s kategorií se ale nezmrazí.

Dokud závěrka není schválená, uživatel s právem uzávěrky může krok zrušit tlačítkem **Vzít zpět uzavření knih** (uzávěrkové zápisy
se smažou, opět s auditní stopou).

### 72.5.2 Krok 11: Otevření nového roku

1. S právem uzávěrky klikněte na **Otevřít nový rok** (aktivní až po dokončení kroku Uzavření knih) a potvrďte dialog **Otevření účetních knih**.
2. Zaúčtuje se otevírací zápis k 1. dni následujícího období (to se založí automaticky, pokud ještě neexistuje) přes počáteční účet rozvažný **701** v rámci 500, nebo **961** v rámci 504. Výsledek hospodaření se převede na **431** v rámci 500, nebo **931** v rámci 504. Doklad dostane číslo z řady OT.
3. Je-li v nastavení uzávěrky zapnutá volba **Storno přecenění saldokonta k 1. dni nového období** (viz [§ 72.8](#728-krok-za-krokem-ciselne-rady-a-nastaveni-uzaverky)), zaúčtuje se zároveň zrcadlové storno kurzových rozdílů z kroku 3 (řada KR). Panel pak hlásí, že bylo zaúčtováno storno přecenění saldokonta k 1. dni období.

**Jak poznáte, že je hotovo:** Aplikace ohlásí **Nový rok byl otevřen**.

Zůstatky rozvahových účtů se přenášejí včetně dimenzí, středisek a projektů. Zachovají se kombinace více
dimenzí i částky procentních rozpadů po haléřích. Přenáší se také nenulová salda jednotlivých hodnot,
i když je celý účet v součtu nulový. Následující uzávěrka vychází z počátečních stavů tohoto roku,
stejně jako účetní sestavy.

Zůstatky v cizí měně (devizový účet 221, valutová pokladna, pohledávky a závazky v cizí měně) se v obou
rámcích přenášejí i s měnou a částkou v cizí měně, takže přecenění v dalším roce vychází z počátečního stavu.
Má-li účet (se stejnými dimenzemi) řádky ve více měnách, uzavření i otevření ho rozdělí: korunové řádky tvoří
korunový zůstatek bez měny a každá cizí měna vlastní zůstatek. Bez měny, jen v korunách, se přenese:

- zůstatek, jehož řádky v cizí měně nemají vyplněnou částku v cizí měně,
- zůstatek, jehož částka v cizí měně má opačné znaménko než korunová (jedním řádkem ho zapsat nejde),
- převodové účty skupiny 26 (261 Peníze na cestě a jeho analytiky): peníze tam přijdou v jedné měně
  a odejdou v jiné, cizí zůstatek by se jen hromadil,
- účet, jehož počáteční stav vznikl ještě bez měny (rok otevřený dřívější verzí). Cizí zůstatek takového účtu
  by od počátečního stavu zachytil jen pohyby roku, proto se přenáší jako dřív a návrh devizových zůstatků
  v kroku Kurzové rozdíly ho dál počítá z celého deníku.

Návrh devizových zůstatků (kurzové rozdíly) i přecenění účtů 378/379 počítají cizí zůstatek od počátečního
stavu, stejně jako rozvaha. Po uzávěrce převzaté z původního programu, která měnu nenesla, se tak cizí zůstatek
nezapočítá dvakrát.

Administrátor může krok vrátit tlačítkem **Vzít zpět otevření roku**.

> [!NOTE]
> Vrácení kroku, opakovaný běh kroku, který svůj starý zápis smaže (otevírací zápis, kurzové rozdíly, opravné
> položky, časové rozlišení, zásoby, daň), i **Nahradit převzaté stavy vypočtenými** zápisy jen nahrazují.
> Párování řádků mazaného zápisu v okruzích otevřených položek proto nebrání: okruhy se uvolní stejně jako
> při stornu, dotčené řádky protějšků jsou znovu otevřené a aplikace po akci ohlásí počet uvolněných párování.
> Co se uvolnilo (okruhy, zápisy, účty), je v auditním logu. Spárujte je znovu v opisu účtu na záložce
> **Otevřené položky - párování** ([kap. 55.8.5.1](55_Hlavni_kniha.md)). Řádek rozepsaný na doklady v saldokontu
> akci dál zastaví; přiřazení nejdřív zrušte v saldokontu.

#### Převzaté počáteční stavy

Následující rok může mít otevírací zápis už dřív, než rok otevřete v průvodci, typicky po převodu dat z jiného
účetního systému nebo po ručním zadání otevírací rozvahy při zahájení účetnictví. Krok proto nejdřív zjistí,
jestli v následujícím období nějaký zaúčtovaný otevírací zápis leží, a panel **Počáteční stavy dalšího roku**
ukáže jeden ze stavů:

<!-- cols: 22 38 40 -->
| Stav | Význam | Co krok udělá |
|---|---|---|
| **K založení** | další rok otevírací zápis nemá | zaúčtuje vypočtený otevírací zápis |
| **Převzato** | převzatý zápis souhlasí s konečnými stavy | tlačítko **Převzít počáteční stavy** označí krok jako hotový a nic nezaúčtuje |
| **Rozdíl** | převzatý zápis nesouhlasí | otevření roku je zablokované, panel zobrazí tabulku rozdílů (**Vypočteno**, **Převzato**, **Rozdíl**) |
| **Nelze porovnat** | konečné stavy nejdou spočítat | spusťte kontroly v kroku 1 |

Porovnává se účet po účtu: konečné stavy rozvahových účtů a výsledek hospodaření na účtu 431 (tak, jak by je krok
zaúčtoval) proti součtu převzatých otevíracích zápisů. Rozvažné účty 70x se vynechávají a účet 431 se srovnává
za syntetiku, takže nevadí, když převzaté stavy vedou výsledek hospodaření na analytice. Kontroluje se také
členění po dimenzích, střediscích a projektech. Nese-li převzatý zápis členění, shodná celková částka účtu bez
odpovídajícího členění nestačí k automatickému převzetí. Nenese-li převzatá rozvaha žádnou dimenzi (převod
z Money S3 a jiných systémů, které počáteční stavy převádějí bez středisek a zakázek), porovnává se jen po účtech
a panel to uvede. U neziskové organizace (vyhláška 504) se členění porovnává vždy. Dokud nejsou uzavřené knihy,
je porovnání jen předběžné.

Při rozdílu máte dvě cesty. Buď rozdíl dohledáte a opravíte (v uzavíraném roce nebo v převzatém zápisu), nebo
použijete **Nahradit převzaté stavy vypočtenými**. Náhrada vyžaduje **povinný důvod** (**Důvod náhrady**), převzaté
otevírací zápisy smaže (jejich obsah se uloží do auditní události spolu s důvodem a tabulkou rozdílů) a zaúčtuje
vypočtený otevírací zápis z řady OT. Potvrdíte ji tlačítkem **Nahradit a otevřít rok**.

#### Převzatá uzávěrka roku

Převedete-li data z jiného účetního programu (například z POHODY) i s uzávěrkou roku, leží v roce uzávěrkové
zápisy původního systému, které už vynulovaly výsledkové i rozvahové účty. Průvodce takový rok pozná a nad kroky
zobrazí upozornění **Uzávěrka převzatá z původního systému**:

- kroky potvrďte nebo přeskočte bez nových zápisů (kurzové rozdíly, zásoby i daň už zaúčtoval původní systém). Kroky Kurzové rozdíly a Zásoby mají v takovém roce tlačítko **Přeskočit (provedeno v původním systému)**. Krok Daň z příjmů ukáže daň zaúčtovanou v roce (zůstatky 341 a 591 před převzatou uzávěrkou) a nabídne **Potvrdit, zaúčtováno v původním systému**; nový předpis daně odmítne,
- **Uzavřít knihy** nic znovu nezaúčtuje, období jen uzavře a uloží skutečný výsledek hospodaření spočtený bez převzatých uzávěrkových zápisů,
- **Otevřít nový rok** porovná převedené počáteční stavy dalšího roku s konečnými stavy spočtenými bez převzaté uzávěrky a při shodě je převezme. Porovnává se jen po účtech, bez dimenzí, protože původní systém otevírací rozvahu převádí bez nich. Haléřový zbytek na účtu 701, který původní systém přenáší z roku do roku, se nese dál stejně,
- dimenze dokladů tohoto roku jsou kvůli převzaté uzávěrce zmrazené a nejdou měnit.

Zaúčtujete-li do takového roku něco až po převodu, zůstanou po převzaté uzávěrce nenulové zůstatky a uzavření knih
se odmítne. Průvodce to ukáže už u kroku Uzavření knih i s účty, na kterých zůstatek zůstal, a tlačítko uzavření
nenabídne. Zápis přesuňte do dalšího roku, nebo zůstatek vyrovnejte v původní uzávěrce. U neziskové organizace
(vyhláška 504) průvodce převzatou uzávěrku zatím nenavazuje a zahájení uzávěrky odmítne.

Uzávěrka původního systému převedená jako **ruční zápis** (převod nákladů a výnosů na 710 a výsledku na 702,
například interním dokladem) se jako převzatá uzávěrka nepozná: vynuluje výsledovku a výsledek hospodaření
pro daňové přiznání vyjde 0. Kontrola **Uzávěrkové zápisy mimo uzávěrkový typ** (předkontrola uzávěrky
i předfinalizační kontrola DPPO) takové zápisy vypíše s odkazem do deníku. Tlačítko **Přeznačit na
převzatou uzávěrku** jim po zadání důvodu změní typ na převzatou uzávěrku; zaúčtování se nemění a změna
se zapíše do auditu. Akce vyžaduje právo uzavírat období a v uzavřeném období ji nelze použít, období nejdřív
znovu otevřete. V rozpracované uzávěrce nejdřív vraťte kroky Daň z příjmů, Odložená daň a Převod podílu
společníkům. Rok s přeznačenými zápisy má v průvodci upozornění **Uzávěrka převzatá z původního systému**
s tlačítkem **Vrátit na ruční zápisy** (také s důvodem); vrátit jde jen zápisy přeznačené touto akcí, uzávěrku
převzatou převodem dat ne. Ruční zápis jen s počátečním účtem 701 výsledek nemění, kontrola ho jen vypíše.

> [!WARNING]
> **Vzít zpět otevření roku** převzatý zápis nesmaže, protože patří k dalšímu roku, ne k uzávěrce. Smažou se jen
> zápisy, které krok sám zaúčtoval (storno přecenění, rozpuštění časového rozlišení, počáteční stav zásob).
> Převzatý zápis pak nebrání ani vzetí zpět uzavření knih, ani znovuotevření období.

## 72.6 Krok za krokem: schválení závěrky a znovuotevření období

Jakmile je krok Uzavření knih hotový, období je ve stavu **Uzavřené** a je možné kroky ještě revidovat (revert)
nebo období znovuotevřít.

**Schválení závěrky** (právo Spravovat období):

1. Otevřete `Nástroje → Uzávěrka` a u období ve stavu Uzavřené klikněte na **Schválit závěrku**.
2. V dialogu **Schválení účetní závěrky** potvrďte zaškrtnutím, že rozumíte nevratnosti. Volitelně doložte schvalující orgán nebo osobu, odkaz na rozhodnutí o schválení závěrky a hash dokumentu závěrky (údaje se uchovávají a už se nikdy nemažou).
3. Potvrďte.

**Jak poznáte, že je hotovo:** Období má štítek **Schválené** a ikonu zámku. U období ve stavu Schválené je odkaz na
stránku uzávěrky pojmenován **Uzávěrka / rozdělení**.

**Znovuotevření uzavřeného období** (právo Spravovat období, přihlášení v aplikaci):

1. U období ve stavu Uzavřené klikněte na **Znovuotevřít**.
2. Vyplňte **Důvod** a potvrďte.
3. Pokud období má zaúčtované uzávěrkové nebo otevírací zápisy, aplikace znovuotevření odmítne. Nejdřív v průvodci vezměte zpět kroky **Otevření nového roku** a **Uzavření knih**.

**Jak poznáte, že je hotovo:** Období je ve stavu **Otevřené**.

> [!WARNING]
> Zákonné schválení je podle § 17 odst. 7 zákona o účetnictví nevratné. Schválenou závěrku nelze znovuotevřít a
> schválení nelze zrušit přechodem stavu. Pokus o to aplikace odmítne. Zjistíte-li po schválení chybu, opravte ji
> v období, kdy jste ji zjistili (§ 35 zákona o účetnictví), nikoli zrušením schválení. Znovuotevření uzavřeného
> období je zásah do uzavřeného účetnictví a vždy se zaznamená do auditní stopy spolu s uvedeným důvodem.

## 72.7 Krok za krokem: rozdělení výsledku hospodaření

V období vedeném podle vyhlášky 504 otevřete **Rozhodnutí o výsledku hospodaření**. Zvolte datum uvnitř cílového období, načtěte podklady a vyplňte označení rozhodnutí a oprávněný orgán. Každou zobrazenou kombinaci dimenzí vypořádejte do nevypořádaného výsledku 932, fondů 911 nebo vlastního jmění 901. Zisky a ztráty se posuzují odděleně; krytí ztráty fondem nebo vlastním jměním vyžaduje dostatečný zůstatek stejné kombinace. Pro krytí ztráty použijte skutečný účet fondu nebo vlastního jmění. Je-li ve stejné kombinaci více analytických účtů, vyberte konkrétní zdroj; zůstatky jiných účtů se na jeho krytí nepoužijí. Příděly musí souhlasit na haléř. Při změně podkladů načtěte nový náhled. Zrušení je dostupné v otevřeném nebo uzavíraném cílovém období bez navazujících pohybů.

**První rok po převodu z jiného systému (504).** Nemá-li rok v MyÚčtu žádné předchozí období a výsledek minulého roku
přišel na 931 převzatou otevírací rozvahou, otevřete rozhodnutí přímo na stránce uzávěrky tohoto roku (stav Otevřené).
Podklady tvoří zůstatek 931 z počátečních stavů po kombinacích dimenzí a karta to uvede. Postup je jinak stejný. Bez
rozhodnutí by uzávěrku roku nešlo zahájit, protože nevypořádaný výsledek na 931 zahájení odmítne. Pokud uzávěrku zahájíte
dřív, aplikace zahájení odmítne a kartu rozhodnutí sama otevře.

Následující kroky popisují rozdělení podle rámce 500.

Po schválení závěrky (a po převodu výsledku hospodaření na účet 431 otevíracím zápisem) je na stránce uzávěrky
dostupná karta **Rozdělení výsledku hospodaření**. Zápis se účtuje do otevřeného období (nikdy do uzavřeného,
431 se řeší až v novém roce), proto je karta dostupná nad schváleným obdobím. Při otevření z následujícího období
aplikace stejně ověří, že bezprostředně předchozí závěrka je schválená.

**První rok po převodu z jiného systému.** Nemá-li rok v MyÚčtu žádné předchozí období a výsledek minulého roku
přišel na 431 převzatou otevírací rozvahou, otevřete kartu přímo na stránce uzávěrky tohoto roku (stav Otevřené).
Rozděluje se zůstatek 431 z počátečních stavů a karta to uvede. Postup je jinak stejný. Bez rozdělení by uzávěrku
roku nešlo zahájit, protože nerozdělený výsledek na 431 zahájení odmítne. Rok bez předchozího období a bez
otevíracího zápisu rozdělení nenabízí.

1. Otevřete stránku uzávěrky schváleného období a klikněte na **Rozdělit výsledek hospodaření**. Zobrazí se disponibilní zůstatek účtu 431 (**K rozdělení**, případně **Ztráta k úhradě**) a **Cílové období**.
2. Pro každý příděl klikněte na **Přidat příděl** a zadejte **Účet**, **Druh** a **Částku**. Druhy jsou **Nerozdělený zisk (428)**, **Příděl do fondu** (například 421/427), **Podíly společníků (364)** a **Úhrada ztráty (429/428)**. Každý řádek druhu Podíly společníků představuje jednoho společníka; **srážková daň** podle § 36 zákona o daních z příjmů (**Sazba srážkové daně (§36)**, výchozí 15 %) se počítá a zaokrouhluje dolů samostatně za každého a účtuje se **MD 364 / D 342**. Příděl zisku na účet 364 nebo jeho analytiku proto jde zaúčtovat jen s druhem Podíly společníků. Sazbu vyplňte vždy, u podílu osvobozeného od daně zadejte 0.
3. Zadejte **Datum rozhodnutí valné hromady** (musí ležet v otevřeném období).
4. Sledujte **Součet přídělů** a **Zbývá k rozdělení**. Musí vyjít na nulu.
5. Klikněte na **Zaúčtovat rozdělení VH**.

**Jak poznáte, že je hotovo:** Aplikace ohlásí **Rozdělení výsledku hospodaření bylo zaúčtováno** a stránka uvede,
že je rozdělení pro období již zaúčtované.

Zisk se účtuje **MD 431 / D {428, fond, 364}**, úhrada ztráty **MD {429, 428} / D 431**. Součet přídělů musí přesně
odpovídat zůstatku 431 (jinak zápis skončí chybou o nesouladu rozdělení). Podíly na zisku navíc nesmí překročit
**Limit rozdělitelných zdrojů** z účtů 431 a 428 po odečtení neuhrazené ztráty na 429. Doklad dostane číslo z řady
ID. Rozdělení je idempotentní a administrátor ho může vzít zpět.

## 72.8 Krok za krokem: číselné řady a nastavení uzávěrky

**Číselné řady:**

1. Otevřete `Nástroje → Účetní nastavení` a záložku **Číselné řady** (jen podvojné účetnictví; v daňové evidenci je tato záložka také, pro pokladní doklady).
2. V tabulce řad per účetní rok upravte **Prefix** (1 až 10 znaků A až Z a 0 až 9, uloží se velkými písmeny), **Tvar čísla** a **Další číslo**. Sloupec **Náhled** rovnou ukazuje, jak bude příští číslo vypadat.
3. Uložte.

Tyto řady jsou zároveň v číselníku řad firmy (`Firma → Nastavení → Fakturace → Číselník řad`, [§ 95.6.1](95_Multi_supplier.md#9561-ciselnik-rad-vic-rad-pro-jeden-druh-dokladu)), kde jde pro pokladní a interní doklady založit další řady, nastavit výchozí řadu pokladny nebo uživatele a zkontrolovat úplnost po řadách.

Tabulka drží řady dokladů per účetní rok:

<!-- cols: 56 20 24 -->
| Řada | Kód | Výchozí prefix |
|---|---|---|
| Uzávěrkové zápisy | `closing` | UZ |
| Otevírací zápisy | `opening` | OT |
| Kurzové rozdíly | `fx` | KR |
| Převody mezi účty | `transfer` | PP |
| Ruční zápisy | `manual` | ID |
| Příjmové / výdajové pokladní doklady | `cash_in` / `cash_out` | PPD / VPD |
| Skladové příjemky / výdejky / převodky | `stock_in` / `stock_out` / `stock_transfer` | PRI / VYD / PRE |
| Zápočty | `offset` | ZAP |
| Objednávky dodavatelům | `purchase_order` | OBJ |
| Ostatní pohledávky / závazky | `other_receivable` / `other_payable` | OP / OZ |

Příjmové a výdajové pokladní doklady vydávají čísla do jedné evidence, stejně jako ostatní pohledávky
a závazky (řady `other_receivable` / `other_payable`, prefixy OP / OZ). Řady téže skupiny proto nesmí mít
stejný prefix (v kterémkoli roce) ani výchozí prefix druhé řady, dokud ta pro daný rok nevydala číslo
a nebyla upravena, jinak by vydaly totéž číslo.

Pokladna a druh ostatní položky mohou mít vlastní řadu vedle společné řady firmy; v tabulce je označená
názvem pokladny nebo druhu ([§ 32.11.1](32_Pokladna.md#32111-ciselnik-pokladen),
[§ 52.14.14.11](52_Ucetni_denik.md#52141411-druhy-a-ciselne-rady)).

Řádek řady pro daný rok vzniká automaticky při prvním vydání čísla (dokud rok nemá žádný doklad dané řady,
v tabulce se nezobrazuje; zobrazí se **zatím nevydáno**). Čísla se vydávají vzestupně a mezery po smazaných nebo
stornovaných zápisech se nikdy nedorovnávají (§ 11 zákona o účetnictví, jedinečné označení dokladu).

Nový rok převezme **Prefix** i **Tvar čísla** z předchozího roku řady a čísluje znovu od jedné. Řada, jejíž tvar
rok neobsahuje (například `{PREFIX}{CCCC}`), pokračuje v číslech dál, aby se neopakovala. Máte-li rok zapsaný
přímo v prefixu (například `26HP`), změňte ho v novém roce ručně.

**Tvar čísla** je nepovinná šablona; prázdné pole znamená vestavěné `PREFIX-YYYY-CCCC` (například `UZ-2026-0001`).
Placeholdery se píší do složených závorek: `PREFIX` prefix řady, `YYYY` rok čtyřmístně, `YY` rok dvoumístně a `C+`
čítač, kde počet písmen C určuje odsazení nulami.

**Další číslo** je číslo, které dostane příští vydaný doklad té řady. Slouží hlavně při přechodu z jiného systému:
firma, které v roce 2026 skončila vlastní pokladní řada na `26HP00010`, nastaví u řady `cash_in` prefix `26HP`,
tvar čísla `PREFIX` a `CCCCC` ve složených závorkách a další číslo `11`. První doklad vystavený v MyÚčtu pak bude
`26HP00011` a řada zůstane spojitá. Čítač lze i snížit; jedinečnost čísla ale hlídá databáze, takže kolize
s už existujícím dokladem skončí chybou uložení, ne tichým duplikátem.

**Nastavení uzávěrky a výkazů:**

Příloha k závěrce a uzávěrkový balíček respektují účetní rámec zvoleného období. Příloha podle vyhlášky 504/2002 Sb. obsahuje sekce podle § 29 a § 30, včetně dotací, fondů, darů, veřejných sbírek a použití daňových úlev. Zkrácený rozsah vynechává pouze údaje uvedené v § 30 odst. 7. Údaje, které se jednotky netýkají, označte výslovně v textu. Vyplnění sekce potvrzuje přítomnost textu, nikoli jeho věcnou správnost. Převzaté loňské texty před uložením zkontrolujte; vlastní text se nepřepisuje. Balíček 504 sestavuje výkazy k poslednímu dni účetního období, PDF v celých tisících Kč a pracovní XLSX v Kč. Nedostupné přehledy podle vyhlášky 500 nejsou v nabídce aktivní.

1. Na stránce Účetní období klikněte na **Nastavení uzávěrky** (okno **Nastavení uzávěrky a výkazů**).
2. Upravte firemní výchozí hodnoty a uložte.

- **Podléhá povinnému auditu (§ 20 zákona o účetnictví)**: auditovaná jednotka pak sestavuje výkazy vždy v plném rozsahu (§ 3a vyhlášky 500/2002 Sb.).
- **Automatická čísla dokladů ručních zápisů (řada ID)**: když ruční zápis v deníku nemá vyplněné číslo dokladu, přidělí se mu automaticky číslo z řady ID.
- **Storno přecenění saldokonta k 1. dni nového období**: řídí, zda krok Otevření nového roku zaúčtuje i zrcadlové storno kurzových rozdílů (viz [§ 72.5.2](#7252-krok-11-otevreni-noveho-roku)).
- **Časové rozlišení drobného majetku**: výchozí politika žádné, poměrně nebo paušál; nové účetní období ji při založení převezme. Konkrétní uzávěrka pak ukládá a používá snapshot politiky svého období, takže změna firemního defaultu nepřepíše starší roky.
- **Daně vůči finančnímu úřadu vykazovat v rozvaze souhrnně**: přeplatek jedné daně se v rozvaze započte s nedoplatkem jiné (§ 58 odst. 2 vyhlášky 500/2002 Sb.), volitelně **od účetního období**; viz [§ 57.7.2.1](57_Rozvaha.md#57721-souhrnne-vykazani-dani-vuci-financnimu-uradu).
- **Minulé období výkazů převzít z uzavřeného výkazu minulého roku**: sloupec minulého období se sestaví s výjimkami mapování a volbami platnými v minulém roce; bez volby podle pravidel běžného roku. Viz [§ 57.7.1](57_Rozvaha.md#5771-obdobi-den-a-verze).
- **Průměrný přepočtený počet zaměstnanců za období**: údaj pro kategorii účetní jednotky, přílohu závěrky (§ 39 odst. 1 písm. i) vyhlášky 500/2002 Sb.) a tabulku K přiznání k DPPO (ř. 2, `poc_zam`). Vyberte účetní období, zadejte údaj s jedním desetinným místem a klikněte na **Uložit údaj**. Prázdné pole údaj období smaže.
- **Výchozí průměrný přepočtený počet zaměstnanců**: použije se pro období, které vlastní údaj nemá.

Vede-li firma mzdy v MyÚčtu, ukáže okno u vybraného období **návrh ze mzdové evidence** a tlačítko
**Použít návrh**, které návrh jedním kliknutím uloží jako údaj období. **Rozpis návrhu** ukáže průměr
po měsících (s podkladem každého měsíce) a po pracovněprávních vztazích s poznámkami. Návrh počítá podle
metodiky ČSÚ (§ 1d odst. 6 zákona o účetnictví):

- započítávají se jen pracovní poměry (včetně zaměstnání malého rozsahu), dohody o provedení práce
  a o pracovní činnosti, smlouvy o výkonu funkce a společníci ne,
- každý den se vztah počítá svým úvazkem (sjednaná týdenní doba / stanovená), nejvýš 1,
- dny mateřské a rodičovské dovolené a neplacené volno delší než 4 týdny se nepočítají,
- měsíční průměr je součet denních stavů dělený kalendářními dny měsíce, průměr za období je průměr
  měsíčních průměrů všech měsíců účetního období.

U měsíců převzatých z jiného mzdového programu rozhoduje měsíční hlášení vztahu: vztah, který v hlášení
měsíce chybí, se v tom měsíci nepočítá, a vztah bez dnů pojištění s vyloučenými dny je na rodičovské
dovolené. Měsíce po posledním převzatém měsíci, za které v MyÚčtu mzdy ještě neproběhly, přebírají stav
z posledního převzatého hlášení. Celý měsíc vyloučených dnů bez příjmu rozpis označí k ověření: mateřskou
dovolenou zapište ve mzdách jako nepřítomnost, jinak se počítá jako nemoc.

Kategorie, příloha i přiznání berou údaj období, jinak výchozí údaj firmy. Když není uložený žádný a firma
vede mzdy, použijí nepotvrzený návrh a upozorní na to (příloha závěrky nepotvrzený návrh nepřebírá,
sekce zůstane nevyplněná). Liší-li se uložený údaj od návrhu, upozorní na rozdíl rozvaha, výsledovka
i přiznání k DPPO. Odkaz **Zkontrolovat počet zaměstnanců** u výkazů otevře toto okno s daným obdobím.
Do přiznání se údaj zaokrouhluje na celé číslo.

**Forma účetního zápisu:**

Blok **Forma účetního zápisu** na stránce Účetní období (vidí ho uživatel se správou období) ukazuje dnešní formu firmy
a historii změn: **Složený zápis** (dosavadní, výchozí) nebo **Jednoduchý zápis (po dvojicích)**, kde každý zápis tvoří
dvojice Účet MD / Účet Dal ([§ 52.14.16](52_Ucetni_denik.md#521416-jednoduchy-zapis-po-dvojicich)).

1. Jako správce firmy klikněte na **Změnit formu zápisu**.
2. Zvolte formu a datum **Platí od**. Datum musí ležet v otevřeném a nezamčeném období, doporučený je první den období.
3. Při přechodu na jednoduchý zápis spusťte **náhled převodu**. Ukáže, kolik zápisů od data se rozdělí automaticky, kolik se
   zobrazí po dvojicích beze změny dat, kolik zůstane složených (M : N) a kolik se nezmění (uzavřené období, vazby na
   úhrady, mzdy). Náhled nic nezapisuje.
4. Uložte změnu. Zapíše se do auditního logu.

Server změnu odmítne, když datum leží v uzavřeném nebo uzamčeném období, existuje novější změna formy, firma k datu
nevede podvojné účetnictví, nebo jde o společenství vlastníků jednotek či neziskovou organizaci. Rozvaha, výsledovka,
předvaha a přiznání k DPH vycházejí po přepnutí stejně jako před ním.

> [!TIP]
> Řada PP (Převody mezi účty) se využívá i mimo uzávěrkový průvodce. Na obrazovce ručního zápisu
> (`Účetnictví → Účetní deník → Ruční zápis`) je tlačítko **Převod mezi účty (261)**, které jedním formulářem
> (částka, účet odeslání a přijetí, datum odeslání a přijetí) zaúčtuje dvě nohy převodu přes účet 261 (Peníze
> na cestě). Obě sdílejí společné číslo dokladu z řady PP.

## 72.9 Krok za krokem: uzávěrkový balíček

Uzávěrkový balíček je výběrový ZIP sestav za jedno období.

1. Otevřete `Nástroje → Uzávěrka` a u období klikněte na **Uzávěrkový balíček** (vyžaduje oprávnění k exportu sestav).
2. V části **Co zahrnout do balíčku** vyberte sestavy (**Vybrat vše**, **Zrušit výběr**). K dispozici jsou rozvaha, výsledovka, hlavní kniha, obratová předvaha, deník, vyplněný protokol inventarizace rozvahových účtů, soupis otevřených položek, kniha DPH, přiznání k dani z příjmů (XML), PDF sestava přiznání, přehled záloh na daň z příjmů právnických osob, inventura dlouhodobého majetku, saldo starší než jeden rok a soupis dohadných položek a časového rozlišení. Náhled nejprve ukáže, které části mají data.
3. Volitelně zaškrtněte **Přiložit i XLSX** (kromě Knihy DPH, přiznání k dani a záloh, ty jsou jen PDF/XML). Výstup je standardně PDF.
4. Případně doplňte přílohu k závěrce tlačítkem **Vyplnit přílohu** (vyplněné sekce se do balíčku promítnou při dalším vygenerování).
5. Klikněte na **Připravit balíček**.
6. Sledujte frontu, aktuální krok a počet hotových a neúspěšných částí. Běžící úlohu můžete zrušit (**Zrušit**). Po dokončení ZIP stáhněte.

**Jak poznáte, že je hotovo:** Stránka hlásí **Balíček je připravený ke stažení** a v části **Poslední balíčky**
je ZIP ke stažení. Hotovou či selhanou úlohu lze z historie smazat, čímž se odstraní i výsledný ZIP.

Aktivní může být jen jedna úloha firmy. Worker požadavek na zrušení kontroluje mezi sestavami. Náhled i worker
vždy znovu načítají období aktuální firmy; stažení kontroluje firmu a stav úlohy, znalost cizího ID úlohy nestačí.

**PDF sestava přiznání** je pracovní přehled přiznání k DPPO (u fyzické osoby k DPFO) za rok období pro kontrolu
s účetní a do archivu. Není podáním; částky čte ze stejného XML, jaké se stahuje pro EPO. Když v balíčku není
zvolené samotné přiznání (XML), přibalí se XML vedle sestavy. Pokud přiznání za rok sestavit nejde, balíček
sestavu vynechá, uvede důvod mezi upozorněními v README a ostatní sestavy vytvoří.

> [!WARNING]
> Balíček pouze zabalí sestavy, které aplikace umí z aktuálních dat vytvořit. Neříká, že byly schváleny, podány
> nebo doloženy, a neobsahuje automaticky externí smlouvy, inventurní zápisy, bankovní potvrzení ani jiné
> podklady. Přiznání k dani je jen vygenerovaná sestava (XML nese vlastní varování); skutečné podání dokládá
> až importovaný podaný soubor, ne balíček (viz kontrola K9 v [§ 72.12.5](#72125-kontrolni-mapa-k1-az-k10-a-jeji-interpretace)).
> Případné chybějící nebo přeskočené sestavy jsou vypsané jako upozornění v README balíčku a v logu úlohy.
> Na rozdíl od archivu účetnictví nejde o úplnou technickou zálohu ani prostředek obnovy firmy.

## 72.10 Krok za krokem: měsíční kontrola

Praktické pořadí kontrol, inventarizaci rozvahových účtů a společnou interpretaci K1 až K10 shrnuje kapitola
[Účetní kontroly a inventarizace](46_Ucetni_kontroly_a_inventarizace.md). Uzávěrkové kontroly z [kroku 1](#7241-krok-1-predbezne-kontroly)
nemusíte čekat až na konec roku. Stránka **Měsíční kontrola** je spustí kdykoli během roku, nad libovolným
rozsahem uvnitř otevřeného účetního období, a bez zahájení uzávěrky (stav období se nemění).

1. Otevřete `Účetnictví → Měsíční kontrola`.
2. Nahoře vyberte **účetní období** (jen otevřené nebo probíhající uzávěrka) a **rozsah**: konkrétní měsíc, kvartál nebo vlastní od-do. Rozsah musí ležet celý uvnitř vybraného období.
3. Klikněte na **Spustit kontrolu**. Po prvním načtení stránky se kontrola automaticky spustí za poslední dostupný měsíc.
4. Projděte řádky: **zelená fajfka** (v pořádku) nebo **červený křížek** s počtem nálezů. Řádek je proklikatelný: nezaúčtované doklady vedou do seznamu faktur, zůstatkové kontroly na výpis účtu za zvolený rozsah, majetek bez oprávek na jednotlivé karty a saldo 343 na konkrétní doklady s nesouladem.
5. S právem Spravovat období nebo interním Posunout zámek účtování k datu můžete měsíc zamknout tlačítkem **Uzamknout k datu**. Dialog nabídne datum (výchozí je konec právě kontrolovaného rozsahu) a vyžaduje povinné zdůvodnění.

**Jak poznáte, že je hotovo:** Všechny řádky jsou zelené (nebo nálezy máte vysvětlené) a měsíc je zamknutý k datu.

Typický postup: zkontrolovat měsíc, podat přiznání DPH a hned nato měsíc zamknout, aby se do něj náhodou
nezaúčtoval další doklad. Aktuální stav zámku vidíte nahoře na stránce (viz [zámek účtování k datu](52_Ucetni_denik.md#521410-zamek-uctovani-k-datu)).

Kromě sady z kroku 1 (nezaúčtované doklady, koncepty, zůstatky 261/395/041/042/431, chybějící odpisy…) přibývají
kontroly zaměřené na **inventarizaci zůstatků**:

- **111/131**: nedočerpané zálohy na pořízení materiálu nebo zboží,
- **Platby kartou bez dokladu**: při zapnutém účtování karet přes mezičlen platby kartou bez dokladu starší než lhůta z nastavení; řádek vede do přehledu plateb bez dokladu na stránce Platební karty,
- **Účty na neobvyklé straně**: porovná zůstatek každého účtu s jeho obvyklou stranou dle typu (aktivum = MD, pasivum = D) a upozorní na výjimky, typicky přeplatek (311 v kreditu) nebo záporný závazek (321 v debetu),
- **Majetek bez oprávek**: karty majetku v užívání, jejichž majetkový účet (0xx) má nenulový zůstatek, ale odpovídající účet oprávek (07x/08x) je stále nulový,
- **Zúčtování DPH**: období, kde zúčtovací doklad DPH chybí nebo neodpovídá obratu. Období s deníkem převzatým z jiného programu se hlásí jen s podaným přiznáním, a to když na účtech daně zůstala daň a vyrovnání se v deníku nenašlo, nebo se našlo jen zčásti. Tlačítko **Vyrovnat** u nálezu otevře náhled vyrovnání po obdobích stejný jako při zápisu podání mimo MyÚčto ([§ 49.6.2](49_Archiv_podani_a_rekonciliace.md#4962-zapiste-podani-mimo-myucto)); zaúčtují se jen vybraná období s doporučením zaúčtovat,
- **Saldo 343 vs. přiznání DPH**: porovná zaúčtovaný obrat účtu 343 s daní vypočtenou z přiznání za shodné zdaňovací období (viz [Křížová kontrola § 41.13.5](41_Vykazy_DPH.md#41135-krizova-kontrola-s-kh-sh-a-uctem-343)); dává smysl jen když je zvolený rozsah přesně jeden kalendářní měsíc nebo kvartál, jinak se zobrazí jen informativní poznámka,
- **DUZP proti příloze** (varování): doklady, u kterých AI vyčetla z přílohy DUZP v jiném měsíci, než je DUZP dokladu, a doklad vstupuje do DPH. Doklad se ukáže v kontrole obou dotčených měsíců. **Rozdíly proti příloze** (informativně) hlásí rozdílnou částku, IČO, VS nebo den DUZP. Potvrzené rozdíly se nehlásí; podrobnosti v kapitole [Připojení skenů k dokladům](35_Pripojeni_skenu.md#355-krok-za-krokem-vyresit-rozpory-dokladu-s-prilohami).

> [!TIP]
> Měsíční kontrola je čistě informativní. Nic nezaúčtovává, nemění stav období ani neukládá žádný krok
> průvodce. Kontrola v kroku 1 uzávěrky zůstává samostatná a nezávislá (obsahuje navíc i kontroly vázané na celé
> účetní období: kontinuitu výsledku hospodaření, vyrovnanost deníku).

## 72.11 Když něco nejde

<!-- cols: 34 32 34 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| Zaúčtování dokladu se odmítne | Datum dokladu spadá do období Uzavíraného, Uzavřeného nebo Schváleného (§ 35 zákona o účetnictví) | Zaúčtujte do otevřeného období, nebo období řízeně znovuotevřete ([§ 72.6](#726-krok-za-krokem-schvaleni-zaverky-a-znovuotevreni-obdobi)). |
| **Použijte průvodce uzávěrkou** | Stav Uzavírá se a Uzavřené se nemění přímo | Použijte tlačítka **Zahájit uzávěrku**, **Přerušit uzávěrku** a krok Uzavření knih. |
| **Chyby brání uzavření knih** | Kontroly v kroku 1 mají chybu | Opravte chybu a kontroly spusťte znovu. |
| Výsledky kontrol jsou zastaralé | Od uložení se změnila data (typicky uzavření předchozího období) | Spusťte kontroly znovu. |
| Uzavřít knihy nejde | Některý krok není potvrzený ani přeskočený, kontroly hlásí chybu, nebo období není ve stavu Uzavírá se | Dokončete nebo přeskočte předchozí kroky, nebo zahajte uzávěrku. |
| Nezaúčtované doklady blokují uzavření | V období jsou nezaúčtované aktivní doklady | Zaúčtujte je, nebo uzavřete přes ně s doloženým důvodem. |
| Uzavřít knihy nejde, převod podílu neodpovídá výsledku | U veřejné obchodní nebo komanditní společnosti se výsledek hospodaření změnil po zaúčtování převodu podílu | Otevřete krok **Převod podílu společníkům** a převod zaúčtujte znovu. |
| Krok je dostupný až po zahájení uzávěrky | Období je ještě Otevřené | Klikněte na **Zahájit uzávěrku**. |
| Znovuotevření odmítnuto, existují uzávěrkové zápisy | Zaúčtovaná uzavření a otevírací zápisy | Nejdřív vezměte zpět kroky **Otevření nového roku** a **Uzavření knih**. |
| Schválení odmítnuto: *„… automatické sekce přílohy k závěrce nejsou zmražené …“* | Při uzavření knih ani při schválení se nepodařilo zmrazit přílohu, typicky nejde vyhodnotit kategorii účetní jednotky | Doplňte podklady kategorizace (mapování rozvahy, počet zaměstnanců) a schválení zopakujte. |
| Kontrola *Kategorii účetní jednotky nelze určit* | Druhová a účelová výsledovka zahrnují do čistého obratu jiné výnosy, případně není úplné mapování účtů do výkazů. | Otevřete podrobnosti nálezu a zkontrolujte uvedené účty. Odkazy **Druhové mapování** a **Účelové mapování** otevřou dotčené období. Po opravě kontroly spusťte znovu. |
| Schválenou závěrku nelze zrušit ani změnit přechodem stavu | Zákonné schválení je nevratné (§ 17 odst. 7) | Opravte chybu v období zjištění (§ 35). |
| Otevření roku odmítnuto: *„Následující období … má rozdělanou uzávěrku (stav Uzavírá se)“* | Uzávěrka dalšího roku byla zahájena dřív, než se otevřel nový rok | V uzávěrce dalšího roku klikněte na **Přerušit uzávěrku** (má-li už uzávěrkové zápisy, nejdřív vezměte zpět její kroky) a otevření roku zopakujte. |
| Otevření roku zablokované, panel ukazuje **Rozdíl** | Převzatý otevírací zápis nesouhlasí s konečnými stavy | Rozdíl dohledejte a opravte, nebo použijte **Nahradit převzaté stavy vypočtenými**. |
| Odpisy nejde zaúčtovat z Majetku, hlásí neotevřené období | Období je ve stavu Uzavírá se | Použijte **Zaúčtovat odpisy roku** v panelu kroku. |
| Změna nebyla provedena, aplikace načetla aktuální stav | Mezitím záznam upravil jiný uživatel | Zkontrolujte aktuální stav a akci zopakujte. |
| Zápis uzávěrkového kroku chybí v auditu | Auditní událost vzniká až po potvrzení transakce | Ověřte stav kroku a deník, změnu neopakujte naslepo. |

## 72.12 Podrobnosti a pravidla

### 72.12.1 Stavy období

Uzávěrka je vícekrokový proces s auditní stopou navázaný na § 17 odst. 7, § 35 a § 31 a 32 zákona o účetnictví
(neměnnost uzavřených knih, průkaznost, archivace). Každé období prochází stavovým automatem, zobrazeným jako
barevný štítek:

<!-- cols: 24 76 -->
| Stav | Význam |
|---|---|
| **Otevřené** | Běžný provoz, do období lze účtovat, uzávěrka ještě nezačala. |
| **Uzavírá se** | Probíhá uzávěrkový průvodce ([§ 72.4](#724-krok-za-krokem-uzaverka-roku-pruvodce)). |
| **Uzavřené** | Knihy jsou uzavřené (krok Uzavření knih proběhl), ale závěrka ještě není schválená, kroky lze vzít zpět. |
| **Zkontrolované** | Vratná interní kontrola závěrky před zákonným schválením, běžný pracovní stav (například odsouhlasení hlavní účetní). Lze ji s uvedením důvodu kdykoli zrušit a vrátit období na Uzavřené. Nejde o zákonné schválení. |
| **Schválené** | Nevratné zákonné schválení účetní závěrky (§ 17 odst. 7 zákona o účetnictví); řádek má ikonu zámku. Uchovává datum schválení, schvalující orgán nebo osobu, odkaz na rozhodnutí o schválení a hash dokumentu. Schválení už nelze zrušit ani přepsat přechodem stavu; případné opravy se řeší v období zjištění (§ 35). |

Přechody otevřené, uzavírá se a uzavřené provádí výhradně uzávěrkový průvodce (tlačítka Zahájit a Přerušit
uzávěrku a krok Uzavření knih). Přímá změna stavu na ně skončí chybou „Použijte průvodce uzávěrkou". Ve sloupci
**Akce** se proto u období, které ještě není schválené, zobrazuje odkaz **Uzávěrka** vedoucí do průvodce.

Interně zkontrolované období má uzavřené knihy. Umožňuje otevření dalšího roku a zahájení jeho uzávěrky; zámky
dokladů i daňové kontroly jej považují za uzavřené.

Stavový automat podporuje tyto samostatné přechody s právem Spravovat období:

- **Zahájit interní kontrolu** (Uzavřené na Zkontrolované): označí závěrku jako procházející interní kontrolou. Jde o vratný pracovní stav, žádná zákonná data nevznikají.
- **Zrušit interní kontrolu** (Zkontrolované na Uzavřené): vyžaduje **důvod**. Ruší pouze interní kontrolu, žádná data zákonného schválení se přitom nemažou (protože ve stavu Zkontrolované ještě žádná neexistují).
- **Schválit závěrku** (Uzavřené nebo Zkontrolované na Schválené): potvrzovací dialog upozorní, že schválení je nevratné a po něm už knihy nepůjde znovu otevřít; vyžaduje potvrzení zaškrtnutím.
- **Znovuotevřít** (Uzavřené na Otevřené): vyžaduje důvod. Při věcném nesouladu lze knihy znovu otevřít do schválení závěrky, nejdéle do konce následujícího účetního období (§ 17 odst. 7 ZoÚ). Má-li období zaúčtované závěrkové nebo otevírací zápisy, vezměte zpět příslušné kroky průvodce v téže lhůtě (viz [§ 72.5.2](#7252-krok-11-otevreni-noveho-roku)).

Stránka Účetní období nabízí u uzavřeného období **Schválit závěrku**. Volba **Znovuotevřít** po uplynutí lhůty zmizí a stránka uvede důvod. Přechody
interní kontroly (Zahájit a Zrušit interní kontrolu) a schválení ze stavu Zkontrolované podporuje stavový automat
na serveru, samostatná tlačítka pro ně ale stránka nemá.

Všechny tyto přechody nesou interní verzi záznamu (kontrola souběžné editace). Pokud období mezitím upravil jiný
uživatel, aplikace to ohlásí a znovu načte aktuální stav místo provedení akce.

> [!WARNING]
> Ze stavu Schválené nevede žádný přechod stavu zpět. Zákonné schválení je podle § 17 odst. 7 definitivní;
> chyby zjištěné po schválení se opravují v období zjištění (§ 35), ne zrušením schválení. Potřebujete-li jen
> vratné interní odsouhlasení, použijte stav Zkontrolované. V uživatelském rozhraní stránky Účetní období se
> přesto u schváleného období zobrazuje tlačítko **Zrušit schválení**; aplikace jeho provedení odmítne.

### 72.12.2 Automaticky doplněná období

Chybějící období si aplikace doplní sama, takže na ně nenarazíte uprostřed práce:

- při **zaúčtování dokladu**, jehož datum do žádného období nespadá (typicky zapomenutý přelom roku, nebo naimportovaná historie z jiného účetního programu),
- při **importu dokladů**, jednou za dávku pro celý rozsah jejích dat,
- při **založení firmy** v průvodci prvním spuštěním.

Takové období vzniká jako **Otevřené** a v tabulce má u účetního roku štítek **automaticky**; najetím myší uvidíte,
která cesta ho založila. Období, která založíte ručně, štítek nemají.

Hranice se dědí z existující řady, a když řada chybí, z nastavení firmy **Účetní rok začíná**, takže firmě s hospodářským rokem nevznikne kalendářní období. Aplikace nikdy
nemění existující období: spadá-li datum dokladu do období Uzavíraného, Uzavřeného nebo Schváleného,
zaúčtování se odmítne (§ 35 zákona o účetnictví). Automaticky se nezakládá první období firmy, která zatím žádné
nemá; jeho hranice a počáteční rozvahu je potřeba rozhodnout v průvodci aktivací účetnictví.

### 72.12.3 Zámek účtování k datu

Kromě uzavření celého účetního období existuje i jemnější **zámek účtování k datu**, nezávislý na stránce Účetní
období a platný napříč všemi otevřenými obdobími firmy. Posune se po označení validního DPH/KH snapshotu jako
odeslaného v EPO podání a archívu, které uživatel provede po kontrole nahrané doručenky. Zámek brání zaúčtování,
přeúčtování i stornu dokladů starších než zamčené datum, i když je období samo pořád Otevřené. Podrobně viz
[Účetní deník, zámek účtování k datu](52_Ucetni_denik.md).

Zápisy kroků uzávěrky zámek nezastaví. Přiznání DPH za prosinec, případně i za leden nového roku, bývá podané dřív,
než se starý rok uzavře. Uzavření knih k poslednímu dni roku i otevření dalšího roku proto projde, i když je zamčený
už 1. den nového roku: otevírací zápis, storno kurzových rozdílů, převod počátečního stavu zásob do spotřeby
i rozpuštění časového rozlišení (drobný majetek, náklady a výnosy příštích období). DPH se počítá z dokladů, ne
z deníku, takže ho tyto zápisy nemění.

Zámek nezastaví ani zúčtovací doklad DPH ke konci období, za které je přiznání k DPH podané (i mimo MyÚčto), pokud
ho spustí podání nebo účetní ručně a účetní období je otevřené. Výjimka se zapíše do auditní stopy. Jiné zápisy do
zamčeného data nepovolí.

### 72.12.4 Pořadí kroků uzávěrky

Uzávěrkový průvodce má v rámci 500 jedenáct kroků v pevném, závazném pořadí (viz tabulka v [§ 72.4](#724-krok-za-krokem-uzaverka-roku-pruvodce)). Odložená daň jde hned po splatné dani z příjmů a je volitelná: § 59 vyhlášky 500/2002 Sb. ji ukládá jen účetním jednotkám s povinným auditem a konsolidačním celkům, proto uzavření knih neblokuje. V rámci 504 jde krok Zásoby před daň z příjmů a Odložená daň se řídí výslovně zvolenou vlastní metodou.
Každý jiný krok musí být před uzavřením knih buď dokončený, nebo vědomě přeskočený. Krok Zásoby se týká firem
se skladem v podvojném účetnictví. V B účtuje zásoby, v A ověřuje shodu skladu s deníkem. Kroky Opravné položky a Daň z příjmů musí být před
uzavřením knih dokončené nebo vědomě přeskočené, protože ovlivňují výsledek hospodaření. Veřejná obchodní a komanditní
společnost mají navíc krok Převod podílu společníkům těsně před uzavřením knih. Převádí konečný výsledek, jde proto až po
dani z příjmů (komanditní společnost ji platí ze své části), odložené dani a zásobách.

### 72.12.5 Kontrolní mapa K1 až K10 a její interpretace

K1 až K10 je společná mapa kontrol rozprostřených mezi import dokladu, bankovní párování, účetní sestavy,
měsíční kontrolu a uzávěrku. Ne každé K se proto na stránce Měsíční kontrola zobrazuje jako jediný řádek.
Výsledek **Chyba** může blokovat zaúčtování nebo uzavření knih; **Varování** a **Info** vyžadují vysvětlení, ale
samy o sobě nemusí znamenat nesprávné účetnictví.

<!-- cols: 24 34 42 -->
| Kontrola | Co aplikace porovnává | Jak nález interpretovat a řešit |
|---|---|---|
| **K1 - technické a clearingové účty** | Nenulové zůstatky 041/042, 111/131, 261, 314/324, 395 a souvisejících účtů. | Otevřete opis účtu a na záložce [Otevřené položky - párování](55_Hlavni_kniha.md#55851-otevrene-polozky-a-parovani) přiřaďte zůstatek ke konkrétnímu případu. Nenulový zůstatek může být oprávněný; účetní jej musí doložit nebo doúčtovat, ne mechanicky vynulovat. Analytika prodaných poukazů a kreditu (výchozí 324.900, viz [Účtování a DPH poukazů](121_EET.md)) se do zůstatku 324 nepočítá, kontrola ji jen ukáže; záporný zůstatek analytiky je chyba kontroly **Záporný zůstatek prodaných poukazů a kreditu**. |
| **K2 - neobvyklá strana** | Zůstatek účtu proti jeho běžné straně, včetně záporné pokladny. | Může jít o přeplatek, dobropis či jiné legitimní saldo, ale také o obrácenou kontaci. Rozhoduje věcný podklad a opis účtu. |
| **K3 - úhrady a saldokonto** | Stav „uhrazeno" proti otevřenému saldu, spárované zálohy a finální doklady s nulou k úhradě. | Ověřte vazbu plateb, zálohových a finálních dokladů. Vydané i přijaté doklady uhrazené celé, které stav **Zaplaceno** nemají, kontrola vypíše zvlášť: otevřete doklad a označte ho jako uhrazený. Částečně uhrazené doklady mezi ně nepatří. Neměňte stav jen proto, aby kontrola zezelenala; opravte zdroj párování nebo chybějící účetní zápis. |
| **K4 - kurz ČNB** | Kurz dokladu proti referenčnímu kurzu ČNB a povolené odchylce. | Pevný kurz či smluvně doložený postup může odchylku vysvětlit. Bez podkladu opravte kurz na zdrojovém dokladu a poté řízeně přeúčtujte. |
| **K5 - položky proti hlavičce** | Součet řádků, DPH a částku hlavičky při zaúčtování. | Drobné zaokrouhlení aplikace vyrovná; rozdíl nad ochrannou toleranci **2 Kč** zaúčtování zablokuje. Opravte import nebo položky dokladu, nevytvářejte ruční dorovnání bez vysvětlení. |
| **K6 - měnová stopa** | U cizoměnových řádků přítomnost měny i původní cizoměnové částky. | Chybějící stopa znemožňuje průkazné přecenění. Opravte zdrojový doklad nebo doložte ruční postup; samotná CZK částka nestačí. |
| **K7 - bilanční rovnost** | Vyrovnanost deníku a rovnost aktiv a pasiv v rozvaze. | Jde o blokující strukturální chybu. Dohledává se nevyrovnaný zápis, chybné mapování účtu nebo nekonzistentní počáteční stav; účetní závěrku nelze schválit s nevysvětleným rozdílem. |
| **K8 - kolize variabilních symbolů** | Více možných dokladů se stejným VS napříč řadami nebo partnery. | Automatické párování není bezpečné. Vyberte správný doklad podle partnera, částky, měny a data a upravte číselnou řadu či pravidlo, pokud se kolize opakuje. |
| **K9 - rekonciliace přiznání** | Aplikací vypočtené hodnoty proti importovanému skutečně podanému XML. | Vygenerované přiznání není důkaz podání. Rok a typ musí souhlasit; každý rozdíl vysvětlete opravou dat, identifikací ruční úpravy nebo doložením podaného souboru. |
| **K10 - uzávěrková úplnost** | Nezaúčtované doklady a koncepty, opakující se náklady bez faktury, chybějící odpisy, rozlišení, opravné položky a další předuzávěrkové signály. | Jde převážně o návrhy a checklist. Aplikace může spočítat částku nebo předvyplnit zápis, ale účetní posuzuje existenci závazku, významnost, období, daňový režim a průkazný podklad. |

Kontroly vždy spouštějte znovu po opravě. Uložení komentáře nebo přeskočení kroku je záznam rozhodnutí, nikoli
potvrzení správnosti; k významným varováním uchovejte podklad a zdůvodnění podle vnitřní směrnice.

### 72.12.6 Omezení a tipy

- Celý modul (období, průvodce i uzávěrkový balíček) je dostupný jen firmám vedeným v **podvojném účetnictví**, u daňové evidence se nezobrazuje.
- **Oprávnění jsou oddělená.** Uzávěrkový postup řídí `accounting.periods.close`,
  změny stavu a schválení období `accounting.periods.manage`. Znovuotevření
  navíc vyžaduje přihlášení v aplikaci; token s Plným zápisem tuto ochranu
  nepřebije. Zrušit zákonné schválení nelze (§ 17 odst. 7). Balíček vyžaduje
  oprávnění k exportu sestav.
- Všechny změny období a kroků nesou interní verzi záznamu. Pokud mezi načtením a uložením zasáhne jiný uživatel, aplikace to ohlásí a znovu načte aktuální data místo provedení zastaralé akce.
- Přechod do stavu **Uzavírá se** i běžné zaúčtování ověřují stav období pod databázovým zámkem. Po zahájení uzávěrky se běžné zápisy do tohoto období odmítnou; uzávěrkové kroky používají vlastní řízený postup. Před uzavřením knih znovu spusťte předkontroly.
- Uzávěrkový krok a jeho auditní událost se ukládají ve stejné účetní transakci. Pokud se přeruší spojení, nejprve obnovte stránku a ověřte stav kroku i deník; podle výsledku pak pokračujte.
- Každý bankovní analytický účet zadejte do devizových zůstatků přecenění jen jednou. Duplicitu aplikace odmítne chybou `fx_duplicate_bank_account` před vytvořením zápisu.
- Znovuotevření uzavřeného období je zablokované, dokud existují zaúčtované uzávěrkové nebo otevírací zápisy. Nejprve je nutné vzít zpět kroky Otevření nového roku a Uzavření knih v průvodci.
- Číselné řady se nikdy nedorovnávají po smazaných dokladech. Jedinečnost a souvislost číslování je vyžadována zákonem, ne estetika bez mezer.

### 72.12.7 Přechod mezi účetními rámci

Při přechodu z vyhlášky 500 na 504 použijte samostatný řízený převod v Účetnictví. Běžné otevření
účetních knih nemění účetní rámec. Řízený převod vychází z ověřené nativní uzávěrky 500 a uchovává
původní výkazy.

Výsledek převzatý na 931 se vypořádává akcí Rozhodnutí o výsledku v detailu převodu. Zdrojové výkazy
musí být schválené. Vyberte datum, uveďte příslušný orgán a referenci rozhodnutí a výslovně potvrďte
částky jednotlivých buněk. Nabízený postup převádí výsledek na nerozdělený výsledek minulých let
932. Účelové převody vyžadují příslušný samostatný podklad evidence. Nevypořádané buňky 931 brání
zahájení další uzávěrky, i pokud se jejich zisky a ztráty v součtu rovnají nule. Cizoměnové bankovní
zůstatky si zachovávají doložený původ pro následné kurzové přecenění.

## 72.13 Daňové posouzení činností v rámci 504

Seznam **Postup** vlevo vedle obsahu, stejný jako v průvodci uzávěrkou, ukazuje, které kroky jsou hotové a který udělat teď: právní profil, podklady bez zjištění, koncept, doložené druhy činnosti, rozhodnuté řádky, náhled, potvrzené posouzení, akceptace výpočtu a přiznání DPPO. Klik na krok ukáže jeho místo na stránce nebo na obrazovce DPPO; krok, který teď místo nemá, otevřít nejde. Tlačítko pod krokem na řadě vede rovnou k jeho akci; krok, který patří jinému oprávnění, uvádí, kdo ho dělá. **Neověřeno** znamená, že stav stránka nezná. Potvrzené posouzení, které nesouhlasí s dnešním právním profilem, hotové není; v otevřeném období ho potvrďte znovu podle platného profilu. Doložené ruční posouzení pro uzávěrku platí, přiznání DPPO z něj ale aplikace nesestaví a seznam to u dalších kroků uvede. U velmi rozsáhlých podkladů se počet rozhodnutých řádků spočítá až tlačítkem **Spočítat**. **Ověřit aktuálnost** u potvrzeného posouzení spustí stejnou kontrolu jako průvodce uzávěrkou; výsledek platí pro stav v uvedeném čase. Po změně účetnictví nebo dřívějšího roku na jiné stránce ho spusťte znovu. Změní-li se na jiné stránce právní profil, posouzení nebo stav období a máte otevřený koncept, stránka na to upozorní, rozepsané údaje nechá a do **Obnovit přehled** ukáže všechny kroky jako neověřené. Změnil-li se dřívější rok, na který posouzení navazuje, seznam vypíše dotčené roky a vede na odvolání; po něm odkáže na nejnovější z nich. Navazuje-li i ten na dřívější rok, vede stejně dál, takže se odvolává od nejnovějšího roku a potvrzuje od nejstaršího. V užším okně je seznam nad obsahem, na telefonu sbalený na aktuální krok. Z kontroly v průvodci uzávěrkou a z měsíční kontroly vede k nedokončenému posouzení odkaz **Otevřít daňové posouzení**.

V průvodci uzávěrkou otevřete **Daňové posouzení činností**. Podklady vycházejí ze zaúčtovaných výsledkových řádků, jejich doloženého členění a společných alokací. Zápis stornovaný celým zápisem ve stejném roce do podkladů nevstupuje (originál ani storno), když se storno s originálem vyruší na každém účtu i ve stejném členění (činnost, druh činnosti, režim); storno s jinou částkou, s členěním přepsaným po stornu, storno v dalším roce, storno storna, zápisy s účtem fondu nebo 648, zápisy společné alokace a jejích zdrojových řádků a zápisy na účtu, jehož první definice platí až ode dne mezi originálem a stornem, se posuzují dál podle svých řádků. Stejně se vyřadí dvojice jednoduchého zápisu stornovaná nebo přeúčtovaná opravným zápisem ve stejném roce i se svým zrcadlem; ostatní dvojice a nová dvojice přeúčtování v podkladech zůstávají. Vyřazením dvojice se nemění výsledek hospodaření; daňový základ se může změnit, když se mezi originálem a stornem změnila daňová uznatelnost účtu. Chybějící členění nebo neprůkaznou alokaci nejprve opravte v účetnictví. Když náhled nebo potvrzení odmítne řádek, jehož rozhodnutí je neúplné (například chybí průkazný podklad nebo doložení druhu činnosti či cenové kohorty), hláška uvede i označení řádku podkladu.

Krok **Daň z příjmů** bez úplných podkladů daň nenavrhne. Vysvětlí postup a nabídne tlačítko **Otevřít zjištění
podkladů**, které otevře daňové posouzení se souhrnem zjištění a řádky k doplnění, **Hromadně doplnit členění**, které
navíc rovnou otevře hromadné doplnění, a **Nastavení dimenzí**, kde se zakládají hodnoty druhu činnosti a pravidla
dimenzí. Opakující se účty nejrychleji vyřeší pravidla dimenzí.

Hlavička aktuálních podkladů ukazuje počet řádků období. Bez zjištění uvede **Podklady jsou úplné**, jinak kolik zjištění podklady mají (jeden řádek jich může mít víc) a tlačítko **Zobrazit řádky**. To spočítá souhrn po účtu a druhu zjištění a vypíše řádky k doplnění po stránkách, každý jednou, s datem, dokladem, částkou a všemi jeho zjištěními. Hlavička pak uvádí, kolik řádků z celkového počtu potřebuje doplnit. Do obou počtů patří i řádky složeného zápisu fondu, který nejde jednoznačně rozdělit; před výpočtem je počet řádků období neobsahuje. U velkého deníku výpočet chvíli trvá, proto se neprovádí při každém otevření stránky. **Zobrazit řádky** u skupiny souhrnu seznam zúží na její účet a druh zjištění, **Všechny řádky** ho vrátí. Odkaz vede na prvotní doklad (fakturu, výpis banky, pokladní doklad, kartu majetku, položku časového rozlišení) a vždy také na zápis v deníku; členění opravte tam, kde ho daný doklad nebo zápis upravuje. Řádky, které vyžadují společnou alokaci nebo s ní nesouhlasí, mají navíc odkaz **Otevřít společné alokace**, kde se opravují. Složený zápis fondu, který nejde jednoznačně rozdělit, stornujte a jednotlivé pohyby zaúčtujte zvlášť nebo s očíslovanými dvojicemi. V uzavřeném období jde podklady opravit až po jeho otevření, po zaúčtovaném uzavření knih až po vrácení tohoto kroku uzávěrky; když už otevřít nejde, opravu řeší dodatečné přiznání připravené mimo tento výpočet. Po opravě souhrn spočítejte znovu; pokud se podklady mezitím změnily, souhrn upozorní na obnovu přehledu. Tlačítko **Obnovit přehled** je dostupné, až když neběží jiná akce a není otevřený panel skupiny. Vrátíte-li se do záložky během zápisu, který se pak nepodaří dokončit, zůstane rozepsaný formulář otevřený a stránka upozorní, že je potřeba přehled obnovit tlačítkem. Náhled i potvrzení posouzení dál vyžadují podklady bez zjištění.

**Hromadné doplnění členění** (tlačítko v části Zjištění podkladů, u skupin, které jde doplněním opravit, tlačítko **Hromadně** s předvyplněným účtem) doplní činnost, druh činnosti a předběžné daňové zařazení najednou všem řádkům se zjištěním, které odpovídají filtru:

1. Vyberte řádky: účty (předpony oddělené čárkou, např. `602, 518`), druh dokladu (vydaná a přijatá faktura, ostatní pohledávka nebo závazek, ruční zápis, banka, pokladna, interní doklad, mzdy), partnera dokladu a rozsah dat v období. Interní doklad vybere zaúčtování interních dokladů, jejich storna i opravy jednotlivých dvojic; faktura a ostatní pohledávka nebo závazek i zápisy převzaté jako ruční, které dokladu patří; ruční zápis zahrnuje všechny ruční zápisy včetně interních dokladů. Partner se dohledá u faktur, ostatních pohledávek a závazků i interních dokladů; jejich storno a oprava dvojice patří témuž partnerovi, i když spadají do pozdějšího období. Ostatní pohledávce nebo závazku založenému z řádku existujícího zápisu zápis patří, jen když platné položky tvoří celou jeho stranu Má dáti nebo Dal; partner se určí, když jsou všechny téhož partnera. Souhrnný zápis (mzdy, počáteční stavy), ze kterého položka převzala jen část, se jí nepřiřadí. Prázdný filtr bere všechny řádky se zjištěním.
2. Zvolte hodnoty os. U osy, kterou necháte na **Neměnit**, rozhodnutí nic nemění. Nemá-li firma žádný druh činnosti, založte ho přímo zde (kód a název) nebo v Nastavení dimenzí. Druh činnosti je činnost (Tábor, Kroužek, Provoz), ne druh příjmu ani zdroj krytí; náklad hrazený z darů zařaďte pod činnost, na kterou byl vynaložen. Volba **Použít výchozí hodnoty pravidel dimenzí** doplní hodnotu z pravidla podle účtu tam, kde pravidlo existuje; má přednost před zvolenou hodnotou.
   - **Druh činnosti podle dimenze** určí druh každému řádku podle jeho hodnoty, typicky střediska. Ke každé hodnotě vyberte druh, chybějící druhy se stejným názvem založíte jedním tlačítkem. Řádkům bez přiřazené hodnoty se doplní druh zvolený výše. Řádek rozdělený mezi víc druhů zůstane k rozhodnutí, patří do [společné alokace](114_Dimenze.md).
   - **Navrhnout předběžné zařazení podle účtu** doplní hospodářské činnosti a úrokům (644) předmět daně, darům (682) a členským příspěvkům (684) osvobozeno a provozním dotacím (691) mimo předmět daně. Ostatní řádky dostanou zařazení zvolené výše. Jde o pracovní údaj, daňový výpočet ho nečte a o dani rozhodne až posouzení.
   - **Ponechat dosavadní hodnoty a doložit je** zachová hodnoty, které řádek má bez doloženého původu, typicky po převodu z jiného programu.
   - Přednost má pravidlo dimenze, pak druh podle dimenze a návrh podle účtu, nakonec zvolená hodnota. *Příklad: spolek vede střediska Tábor a Klub. Zvolí druh podle střediska, pro řádky bez střediska druh Provoz a pro ostatní řádky předmět daně. Jedním náhledem doplní celý rok.*
3. **Zobrazit náhled** spočítá, kolik řádků se změní, po osách (doplní, nahradí hodnotu bez doloženého původu, doloží původ stejné hodnoty, z pravidla, ponechá) a po účtech. Náhled nic nezapisuje. V uzavřeném období nebo po zaúčtovaném uzavření knih náhled vysvětlí, proč rozhodnutí nejde provést, a odkáže na uzávěrku, kde lze knihy znovu otevřít.
4. Napište odůvodnění, zaškrtněte potvrzení a **Provést rozhodnutí**. Změní-li se mezitím podklady, aplikace rozhodnutí odmítne a požádá o nový náhled.

Záložka **Odvodit ze střediska** místo zvolených hodnot doplní jen Činnost, a to řádkům, které ji nemají, podle pole **Činnost (Rámec 504)** u hodnot střediska nebo jiné vlastní dimenze ([§ 114](114_Dimenze.md#zalozeni-systemovych-dimenzi-a-cinnost-odvozena-ze-strediska)). Rozpad střediska se přenese ve stejném poměru, náhled ukáže počet ve sloupci **Odvodí** a přiřazení nese původ odvozeno s odkazem na rozhodnutí. Řádky, jejichž hodnota Činnost nemá, zůstanou se zjištěním. Nemá-li firma systémové dimenze vůbec, upozornění odkáže na tlačítko **Založit systémové dimenze** ve `Firma → Dimenze`.

Hodnota, kterou řádek už nese s doloženým původem, se nemění. Řádky společné alokace se nemění, opravují se ve společných alokacích. Každé přiřazení nese odkaz na rozhodnutí (původ ruční volba, u hodnoty z pravidla původ pravidlo) a rozhodnutí s odůvodněním, filtrem a výsledkem se zapíše do auditní stopy. Zápis, který změnu odmítne (například chybí povinná dimenze jiného pravidla, změna by přesunula řádek na jinou analytiku nebo řádek patří modulu, který ho spravuje), se přeskočí; výsledek ho vypíše s důvodem a odkazem na zápis. Po opravě rozhodnutí zopakujte, souhrn zjištění se po provedení spočítá znovu, hlavička podkladů se obnoví sama a koncept se podle ní ověří. Když se ověření nepovede, stránka to ukáže s tlačítkem **Ověřit znovu**. Výsledek rozhodnutí zůstane na obrazovce, dokud ho nezavřete, i když už žádné zjištění nezbývá.

Hromadné doplnění mění členění zápisů v deníku. Doklad, který později znovu zaúčtujete, převezme členění z dokladu; pokud ho doklad nemá, zjištění se u jeho řádků znovu objeví a rozhodnutí je potřeba zopakovat. Hromadné doplnění vyžaduje právo zápisu do účetnictví.

Postavení poplatníka přebírá koncept z potvrzeného **právního profilu DPPO** období ([§ 43.11.20](43_Dan_z_prijmu.md#431120-pravni-profil-organizace-v-rezimu-504)). Výběr postavení je pak zamčený, doložení postavení se převezme z profilu a koncept si připne revizi profilu, ze které vychází. Připnutá revize je uvedena i u potvrzeného posouzení, v jeho PDF a XLSX. Změnit postavení lze jen potvrzením nové revize profilu. U doloženého ručního posouzení se převezme postavení profilu jako doložená identita. Výpočet DPPO 504 ruční posouzení nepřijímá, v připravenosti DPPO skončí krok Shoda profilu s posouzením chybou.

- **Nová revize profilu se stejným postavením:** koncept i potvrzené posouzení zůstávají platné. Obrazovka ukáže připnutou a aktuální revizi a nabídne tlačítko **Připnout aktuální revizi**. Připnutí změní jen hlavičku konceptu, rozhodnutí, činnosti ani financování nemaže. Stejnou volbu nabídne i koncept, který vznikl před potvrzením profilu a postavení souhlasí. Je-li potřeba koncept obnovit (například se změnily podklady), připnutí se nenabízí: aktuální revizi převezme obnova. Ruční koncept bez doloženého druhu organizace, který vznikl před potvrzením profilu, postavení profilu nedokládá: je s profilem v rozporu. Obnova mu doplní doložený druh organizace z profilu a rozhodnutí včetně konečného režimu, fondy i vazby ponechá, protože se posuzované postavení nemění.
- **Jiné postavení v profilu:** obrazovka ukáže varování, náhled ani potvrzení posouzení nejsou možné a výpočet DPPO hlásí nesoulad. Použijte **Obnovit koncept** (viz níže), který převezme aktuální profil a zachová použitelná rozpracovaná data.
- **Bez potvrzeného profilu** postavení vyberte a doložte ručně, nebo nejdřív potvrďte právní profil (odkaz **Potvrdit právní profil**). Zapnutý modul SVJ vyžaduje postavení SVJ i bez profilu: koncept s jiným postavením nejde založit ani obnovit a dříve založený koncept náhled ani potvrzení nepustí. Zvolte postavení SVJ a použijte **Obnovit koncept**. Ruční posouzení musí při zapnutém modulu SVJ uvést SVJ jako doložený druh organizace; dřívější ruční koncept bez něj je v rozporu: uveďte druh organizace SVJ a použijte **Obnovit koncept**, rozhodnutí zůstanou.
- Pokud právní profil období nejde ověřit (například modul SVJ zapnutý až po potvrzení profilu jiného postavení), obrazovka ukáže důvod. Dokud profil neopravíte novým potvrzením, nejde založit, obnovit ani začít znovu koncept a nejsou možné ani náhled a potvrzení posouzení.
- **Postavení změněné po potvrzení posouzení:** potvrzená revize zůstává beze změny v historii, ale kontrola před uzávěrkou hlásí, že její postavení nesouhlasí s aktuálním profilem nebo modulem SVJ, a uzavření knih blokuje. Platí i pro ruční revizi bez doloženého druhu organizace, když období později dostane potvrzený profil. Obnovte koncept a potvrďte posouzení znovu; koncept patří uživateli, který ho založil, kdo vlastní koncept nemá, založí nový. Nová revize profilu se stejným postavením uzávěrku neblokuje.

**Obnova konceptu.** Když se od založení konceptu změnily účetní podklady (obrazovka to při načtení konceptu ukáže a potvrzení posouzení nepustí), koncept vznikl podle dřívějších pravidel a rok dnes obsahuje dary přes fond, společnou alokaci zrušenou v témže roce nebo zápis či dvojici stornovanou v témže roce, nebo je postavení konceptu v rozporu s profilem či modulem SVJ, použijte **Obnovit koncept** v liště akcí. V těchto případech je to hlavní tlačítko stránky, pokud období nemá potvrzené posouzení, které dál platí; jinak je mezi vedlejšími akcemi nebo v nabídce **…**. Při změněných podkladech a u konceptu podle dřívějších pravidel výběr řádku přijetí (u zúčtování a úbytku fondu i výběr řádku fondu) v rozhodnutí řádku řádky nenabídne a místo opakování načtení nabídne obnovu konceptu. Podklady výběr ověří, když se v otevřeném rozhodnutí řádku poprvé zobrazí; změnu deníku v následujících dvou minutách nemusí zachytit, ohlásí ji ale náhled a potvrzení posouzení. Zjistí-li výběr, že koncept potřebuje obnovu, platí to pro otevřené rozhodnutí řádku až do obnovy konceptu. Obnova použije postavení a metodu (pravidla, nebo doložené ruční posouzení) zadané ve formuláři. Nejdřív **Zobrazit náhled obnovy**: náhled do konceptu nic nezapisuje a po skupinách ukáže, co se převezme a co ne. Řádek podkladů se s konceptem páruje podle řádku deníku; rozhodnutí se převezme, když se řádek věcně nezměnil (částka, účet, datum, členění, původ). Přejmenování hodnoty dimenze rozhodnutí neruší. Řádek zaúčtovaný znovu (například po přeúčtování dokladu) je pro obnovu nový řádek a rozhodnutí původního řádku čeká jako návrh. Bylo-li rozhodnutí změněného nebo zaniklého řádku uložené k období nebo z něj převzaté, postavení se nemění a uložená verze pořád platí, návrh nevznikne: rozhodnutí zůstává u období. Náhled uvede počet takových záznamů. Změněné řádky vám po obnově k potvrzení vypíše **Použít uložená**, zaniklé najdete v **Zobrazit uložená**. Totéž platí pro doložení činnosti, jejíž druh v podkladech už není, a pro fondy a vazby, které obnova nepřevezme.

Při změně postavení se převezmou jen fakta o transakci (právní titul, doklad, veřejný zdroj, údaje o úroku). Volby a kvalifikace závislé na postavení (volba osvobození daru, zákonný účel, osvobození členského příspěvku, příslušnost příjmu k činnosti, uznatelná část a právní podklad nákladu) a závěry ručního posouzení se nepřevezmou samy. Rozhodnutí, které obsahuje jen fakta, náhled porovná podle pravidel starého a nového postavení a ukáže, u kterých řádků se mění výsledek; rozhodnutí, které nové postavení nepřipouští (například titul SVJ), se nepřevezme. Činnost se převezme, pokud se její druh v podkladech vyskytuje. Fondy a vazby financování se převezmou jen celé: když se nezměnily podklady jejich řádků a rozhodnutí všech členů i obou stran vazby se převzala se stejným výsledkem (i při změně postavení); jinak se nabídnou jako návrh přenosu. Volbu osvobození daru, kterou potvrzení s novým postavením musí dodržet a nové postavení ji nepřipouští, náhled ukáže jako blokující překážku (stejné pravidlo jako zámek volby daru při potvrzení, včetně daru, jehož volbu už převzalo potvrzené zúčtování z fondu v jiném roce). Opravu postavení v témže období doloženou potvrzeným právním profilem zámek nezavazuje: dar posuďte podle nového postavení a koncept potvrďte.

**Převzít a obnovit** pod náhledem zapíše obnovu jen tehdy, když se od náhledu nezměnily podklady, profil ani koncept; jinak vyzve k novému náhledu. Nic se neztratí: co převzít nešlo, ukáže koncept jako **Návrhy přenosu z obnovy**, nebo to zůstává uložené u období. Má-li období mezitím novější verzi uloženého rozhodnutí, nebo ji někdo zrušil, návrh to řekne. U každého zvolte **Použít** (původní obsah se zapíše do konceptu a jeho platnost ověří náhled výpočtu), nebo **Zahodit** (původní obsah se nepoužije; u rozhodnutí, ze kterého obnova po změně postavení převzala jen fakta, zůstanou fakta předvyplněná a volby doplňte v rozhodnutí řádku, jinak náhled výpočtu řádek ohlásí jako neúplný). Návrh řádku, který už v podkladech není, jde jen zahodit. Dokud návrhy nevyřídíte, náhled ani potvrzení posouzení nejsou možné. Obnova jde jen v otevřeném nebo uzavíraném období a jen bez nevyřízených návrhů; uzavřené období je potřeba nejdřív znovu otevřít.

**Začít znovu** (v nabídce **…**) koncept vyprázdní: zahodí rozhodnutí, činnosti, financování i návrhy přenosu a zachytí aktuální podklady. Rozhodnutí, fondy a vazby uložené k období zůstanou a u nezměněných řádků je půjde znovu použít. Potvrzené revize posouzení obnova ani nový začátek nemění.

**Práce na ploše.** Řádek posoudíte tlačítkem **Posoudit** v záložce **Podklady** (u řádku, který už rozhodnutí má, se otevře k úpravě); filtrem **Posouzení → Neposouzené** najdete řádky, které ještě rozhodnutí nemají. Rozhodnutí otevřené ze seznamu rozhodnutí si svůj řádek podkladů načte samo, i když není na načtené stránce podkladů. U zúčtování fondu a úbytku fondu vyberete v poli **Řádek přijetí daru na fond** (u jiného titulu než dar **Řádek fondu, ze kterého se čerpá**) řádek deníku z nabídky. Aplikace nabízí jen řádky, které potvrzení přijme: stejná analytika fondu, přijetí nejpozději v den zúčtování, dostatečná zbývající částka a u daru a úbytku fondu bez přídělu ze zisku. U každého ukáže doklad, datum, účet a zbývající částku. Uložený řádek, který pravidlům už nevyhovuje, výběr označí. U přijetí daru bez potvrzeného posouzení upozorní, že je třeba doložit, jak se s darem v roce přijetí naložilo. V záložce **Činnosti** vyberte druh činnosti z hodnot dimenze druhu činnosti (zakládají se v Nastavení dimenzí) a doložte ho. Druh činnosti je činnost, kterou organizace dělá, například Tábor, Kroužek nebo Provoz, ne druh příjmu ani zdroj krytí. Náklad hrazený z darů proto patří pod svou činnost, ne pod „Dary“, u úzkého základu daně by jinak vypadl z jejího ročního testu. Část nákladu krytou osvobozeným darem nebo jiným zdrojem mimo zdanění aplikace v tomto testu nezapočítá. Druh příjmu určuje účet a právní titul, zdroj krytí vazba v záložce **Použití prostředků**. V záložce **Činnosti** pak tlačítkem **Přidat skupinu činnosti** doplníte jednu nebo víc cenových skupin (kohort) s jejich doložením. Každá skupina musí mít vlastní klíč a doložení. Uložení zapíše druh činnosti se všemi skupinami najednou; výběr už doloženého druhu proto nejdřív načte jeho uložené skupiny. V záložce **Fondy a skupiny** zvolte druh fondu a kotvu fondu tlačítkem **Vybrat v podkladech**: otevře se tabulka podkladů s filtry a řádek vyberete tlačítkem **Vybrat**. Tabulka nabízí rovnou řádky druhu, který cíl přijme. Stejně u fondu přidáte členy (**Členové → Přidat člena**) a v záložce **Použití prostředků** vyberete příjem a financovaný náklad vazby. Příjem z minulých let (například dotaci čerpanou i letos) vyberete u fondu výnosů, jeho členů a příjmu vazby v poli **Vybrat z období**: zvolte dřívější rok a tabulka ukáže podklad jeho potvrzeného posouzení (bez předvybraného druhu řádku, příjem mohl jít i přes fond). U roku bez potvrzeného posouzení se místo tabulky zobrazí upozornění. Financovaný náklad a fondy nákladů berou jen řádky tohoto období. Uložené fondy, členové, vazby a rozhodnutí se zobrazují dokladem a popisem podle současného deníku. Úpravu z předchozího období a čerpané částky zadáváte v Kč. Náhled ukáže souhrn v dlaždicích (výsledek hospodaření, vyloučené výnosy, přičtené náklady, výsledek posouzení) a jednotlivé části jako tabulky; část **Roční test činností** ukazuje pro každý druh činnosti a skupinu výnosy, uznatelné náklady, příspěvek do základu a výsledný režim. Náhled se po obnovení stránky nezachová, připravte ho znovu tlačítkem **Připravit náhled**. Odmítne-li náhled řádek, jehož druh činnosti není doložený, odkaz **Doložit druh činnosti** otevře záložku **Činnosti**. Roční test se ukazuje jen v náhledu, potvrzená revize ho v historii nemá.

U jednotlivých příjmů určete právní titul a rozhodné skutečnosti, u nákladů uznatelnou část a právní podklad. Samostatně vymezte druhy činností a případné cenové kohorty. U darů a dotací doložte financované náklady; dřívější čerpání se zohledňuje podle potvrzených historických podkladů. U částečně uznatelných nákladů doložte souhrnný překryv financování s uznatelnou částí. Stejnou neuznatelnou část nelze přidělit více zdrojům; kontrola zohledňuje také opravy nákladu.

V záložce **Použití prostředků** zvolte u uložené vazby **Upravit**. Můžete opravit částky a doložení. Zdroj a náklad během úpravy zůstávají stejné. Pokud jste propojili nesprávné řádky, ukončete úpravu tlačítkem **Zrušit**, chybnou vazbu odeberte a vytvořte novou.

**Převzetí průběžného čerpání.** Vedete-li dotace a dary v [Grantech](117_Granty_a_ucelove_dary.md), nemusíte fondy a použití prostředků zadávat ručně. V záložce **Fondy a skupiny** nebo **Použití prostředků** zvolte **Převzít z průběžného čerpání**:

1. Vyberte zdroje, najednou nejvýše 50, a zvolte **Zobrazit náhled**. U každého zdroje uvidíte částku, náklady a případně důvod, proč převzít nejde.
2. Vyřešte, co náhled žádá. Zdroj s náklady z dimenzí nebo s položkami rozpočtu se převezme celý, nebo vůbec. U zdroje s ručně přiřazenými náklady se vynechají jen vazby, které nejsou v pořádku; je-li jich dohromady víc, než kolik jste přijali, rozdělí se přijatá částka poměrně.
3. Zvolte **Převzít do konceptu**. Všechny převzatelné zdroje se zapíšou najednou. U zdrojů označených **Nelze převzít** zůstane původní stav. Pokud se po uložení nepodaří otevřít aktualizovaný koncept, zvolte **Načíst koncept**. Tím se zápis neopakuje.

Titul výnosu, uznatelnost nákladů ani uznatelnou část čerpání převzetí nerozhodne, ty zadáváte vy. Je-li náklad uznatelný jen zčásti, náhled řekne, v jakém rozmezí má uznatelná část čerpání být.

Nestačí-li uznatelná dotace na všechny hrazené náklady, program ji na ně rozdělí poměrně. **Je to návrh programu, zákon takové rozdělení nepředepisuje. Přednost má vyúčtování, které jste předali poskytovateli.** Liší-li se, upravte po převzetí částky v záložce **Použití prostředků**. Mění-li rozdělení základ daně, náhled to u zdroje napíše.

*Příklad: zdroj hradí materiál 21 000 Kč s limitem 18 000 Kč a služby 29 000 Kč, uznatelná dotace je 47 000 Kč. Služby se převezmou celé. Na dva nákupy materiálu za 12 000 Kč a 9 000 Kč připadne 10 285,71 Kč a 7 714,29 Kč.* U vazby, kterou rozdělení změnilo, náhled ukáže i původní částku z Grantů, zde 12 000 Kč a 9 000 Kč.

Převzetí můžete zopakovat, například po další faktuře. Co už v konceptu je, se samo nepřepíše:

- Chybějící vazby se doplní a shodné zůstanou.
- Je-li v konceptu méně než v čerpání, částka zůstane, dokud nezvolíte **Použít čerpání**.
- Je-li v konceptu více nebo vazba v čerpání už není, musíte zvolit **Ponechat koncept**, nebo **Použít čerpání** (u chybějící vazby **Odebrat vazbu**).
- Změní-li převzetí částku vazby, smaže její uznatelnou část. Zadejte ji znovu.

Dobropis bez vazby na původní fakturu sníží všechny náklady zdroje. Má-li zdroj položky rozpočtu, sníží jen náklady své položky, stejně jako v Grantech. Nejlepší je vazbu doplnit. Když to nejde, zaškrtněte v náhledu, že se má zařadit do společného fondu s převzatými náklady zdroje. Při dalším převzetí se do fondu s takovým dobropisem další náklady zdroje doplní samy, jen když jeho částka na čerpání nestačí. Drží-li fond všechny náklady zdroje, přidá se do něj i další dobropis bez vazby. V ostatních případech zaškrtněte společný fond znovu. Dobropis bez vazby k části akce, kterou zdroj nehradí, sníží jen náklady akce: má-li zdroj nejvyšší podíl na nich, klesne i částka, kterou jde převzít, jinak se nezmění. Společný fond se pro něj nenabízí. J6 ho ale ve fondu potřebuje, založte proto v konceptu fond nákladů s nákladem, ke kterému patří, nebo fond jen z oprav. Dobropis rozdělený mezi hrazenou a nehrazenou část potřebuje ve fondu náklady obou částí.

Dobropis bez vazby, který jste dali do **fondu jen z oprav**, převzetí nechá být a společný fond pro něj nenabídne. Přijatou částku ale na náklady rozdělí stejně jako v Grantech, tedy snížené o tento dobropis. Je-li v takovém fondu dobropis s vazbou na hrazený náklad, převzetí ho odmítne: odeberte ho z fondu a převzetí zopakujte. Kotvu z fondu odebrat nejde, v tom případě odeberte celý fond a zbylé opravy dejte do nového.

Náhled také vypíše opravy a vratky, které nejsou v žádném fondu. Dokud je nezařadíte do fondu s původním řádkem, nebo opravy nákladů, na které nečerpáte, do fondu jen z oprav, náhled J6 odmítne každé použití prostředků.

**Uznatelná část čerpání.** Pole **Daňově uznatelná část čerpání** v záložce **Použití prostředků** vyplňte u nákladu, který je uznatelný jen zčásti. Říká, kolik z čerpané částky připadá na uznatelnou část nákladu. Příklad: náklad 10 000 Kč je uznatelný do výše 6 000 Kč a dotace, která náklady krátí, z něj hradí 3 000 Kč.

- Hradí-li dotace jen neuznatelnou část, zadejte **0**. Uznatelných zůstane 6 000 Kč.
- Hradí-li jen uznatelnou část, zadejte **3000**. Uznatelných zůstane 3 000 Kč.
- Necháte-li pole prázdné, náhled posouzení odmítne a uvede náklad a zdroj, u kterých údaj chybí. Totéž nastane, když plně uznatelný náklad později rozhodnete jako uznatelný jen zčásti.
- Čerpá-li dotace víc, než kolik je neuznatelná část, nula nestačí. Při čerpání 5 000 Kč připadá na uznatelnou část nejméně 1 000 Kč. Částku mimo přípustný rozsah náhled odmítne a rozsah uvede. Rozsah platí pro samotnou vazbu. Výpočet posuzuje i ostatní zdroje a opravy nákladu.

U plně uznatelného a u neuznatelného nákladu nechte pole prázdné, výpočet ho nepotřebuje. Je-li v poli přesto částka, výpočet ji nepoužije: u plně uznatelného nákladu počítá s celým čerpáním, u neuznatelného s nulou. Náklad může být uznatelný jen zčásti i proto, že jeho část kryje dar nebo dotace z fondu. Zda je údaj potřeba, ukáže náhled: chybí-li, uvede náklad a zdroj. Seznam použití prostředků u každé vazby ukazuje zadanou částku, nebo **nezadáno**. Tlačítko **Upravit** vrátí vazbu do formuláře; vymažete-li v něm částku, uloží se vazba bez ní. Úprava vazby převzaté z období platí jen v konceptu, dokud ji k období neuložíte znovu.

**Více zdrojů na jeden náklad.** Uznatelné části čerpání všech zdrojů dohromady nesmějí převýšit uznatelnou část nákladu. Čerpá-li na náklad i modul fondů, nesmějí převýšit ani to, co z nákladu po jeho čerpání zbývá. Počítají se zdroje, které náklady krátí, i dary, o kterých rozhodne až roční test činnosti. Vyšší součet náhled odmítne a uvede náklad, součet a nejvyšší možnou částku. Snižte nejdřív část u daru z ročního testu: vyjde-li dar zdanitelný, náklad nekrátí a výsledek se nezmění. Snížení u dotace výsledek změní, protože dotace náklad krátí vždy. Nejde-li část u zdroje dál snížit, nebo je-li náklad uznatelný celý, snižte čerpanou částku.

**Modul fondů a další zdroj na jeden náklad.** Uznatelné nesmí zůstat víc, než kolik z nákladu nezaplatily zdroje osvobozené nebo mimo předmět daně. Příklad: z nákladu 10 000 Kč je uznatelných 2 000 Kč, osvobozený dar z modulu fondů hradí 7 000 Kč a dotace 3 000 Kč. Náklad je zaplacený celý, proto na uznatelnou část z dotace připadají 2 000 Kč a 0 nestačí. Je-li náklad jinak uznatelný celý, zadejte u dotace celou čerpanou částku. Nižší částku náhled odmítne a uvede nejnižší možnou. Dar, který podle ročního testu vyjde zdanitelný, se nepočítá. Změna částky může výsledek testu ovlivnit, proto po ní náhled zkontrolujte celý.

Je-li u částečně uznatelného nákladu zadaná 0, zdroj náklady krátí a mohla by být i vyšší částka, náhled na to upozorní a uvede přípustný rozsah. I tento rozsah platí pro samotnou vazbu. Odpovídá-li nula skutečnosti, nic neměňte. Potvrzení posouzení upozornění nebrání.

**Společný náklad více cenových skupin.** Řádek podkladů může mít jen jednu cenovou skupinu (kohortu). Náklad společný více skupinám (například dopravu na tábor pro členy i veřejnost) proto před zahájením uzávěrky rozdělte v deníku na samostatné řádky podle doloženého poměru, například podle počtu účastníků. U nové faktury použijte dvě položky s různým střediskem nebo analytickým účtem; položky se stejným účtem i členěním se zaúčtují do jednoho řádku. Zaúčtovanou fakturu přeúčtujte a nákladový řádek rozdělte na dva. Je-li uzávěrka už zahájená, nejdřív zvolte **Přerušit uzávěrku** a po úpravě deníku koncept posouzení obnovte. V posouzení pak každému řádku vyberte v poli **Skupina činnosti** jeho skupinu a jako **Právní titul** zvolte **Náklad nepodnikatelské činnosti pro roční test**; s jiným titulem náklad do testu nevstoupí. Výpočet poměru uschovejte jako podklad. Kvůli rozdělení nezakládejte druhý druh činnosti ani neměňte hlavní činnost na hospodářskou. Po dalším přeúčtování dokladu nebo zrušení společné alokace určete skupiny novým řádkům znovu.

**Vratka dotace nebo daru.** Když vracíte část přijatého výnosu, vyberte **Fond výnosů**. Jako kotvu vyberte původní kladný příjem, doložte ho a uložte fond. V části **Členové** přidejte záporný řádek vratky, i když letos z tohoto zdroje nic nečerpáte. Původní příjem z minulého roku najdete přes **Vybrat z období** v potvrzeném posouzení. Při dalším čerpání ze stejného zdroje zahrňte i dřívější vratku. Například z dotace 100 Kč po vratce 10 Kč zbývá před dalším čerpáním 90 Kč. Při čerpání z jiné dotace tuto vratku znovu nezadávejte. Řízené storno čerpání z modulu fondů vratkou není a fond pro ně nezakládejte; posuďte ho stejně jako čerpání, které ruší.

**Kotva fondu** je jeho členem od uložení. Do členů ji nepřidávejte; odebrat ji nejde, zrušit jde jen celý fond.

**Dobropis a storno financovaného nákladu.** Náklad, který má v období dobropis nebo storno, jde financovat jen společně s opravou: založte fond nákladů s původním nákladem jako kotvou a přidejte do něj všechny nákladové řádky dobropisu nebo storna. Když některý chybí, potvrzení posouzení financování odmítne a v hlášce uvede doklad nákladu i chybějící řádky opravy. Fond nákladů má jeden druh činnosti; dobropis k faktuře s více činnostmi, který se do jednoho fondu celý nevejde, proto financovat nejde. Je-li dobropis rozdělený společnou alokací, přidávají se do fondu jeho cílové řádky. Je-li rozdělená i faktura, patří ke každému jejímu cílovému řádku cílový řádek dobropisu se stejným členěním; fakturu, která je celá rozdělená do více druhů činnosti, proto jde financovat, když její dobropis rozdělíte stejným klíčem. Strop platí na celou fakturu. Na řádky, kterými společná alokace jen přeřazuje náklad z jiného období, čerpat nejde; náklad se financuje v období původního zápisu. Do fondu nákladů patří všechny řádky takové alokace společně, dohromady dávají nulu. Storno, které se s původním zápisem v tomtéž roce i členění vyruší, v podkladech není (viz začátek kapitoly) a do fondu se nepřidává; nový zápis financujte přímo. Na stornovaný zápis čerpat nejde.

- Čerpat jde nejvýš to, co z faktury nebo zápisu po opravách zbývá. Z faktury 100 Kč s navázaným dobropisem 30 Kč je to 70 Kč, i když je ve fondu ještě jiný náklad. Do čerpání se počítají všechny řádky faktury, všechny fondy nákladů i krytí z jiných modulů. U faktury zaúčtované znovu v dalším roce se počítají i dobropisy a platné čerpání z dřívějších let. Čerpání na zápis, který byl mezitím stornovaný, se nepočítá, vypořádá ho přiznání roku storna. Dobropis bez vazby na původní fakturu aplikace k faktuře nepřiřadí, vazbu proto doplňte na dobropisu ještě před jeho zaúčtováním.
- Rozhoduje období, ve kterém je oprava zaúčtovaná. Dobropis stornovaný až v dalším období v tomto období platí a částku k čerpání snižuje; dobropis stornovaný ještě v tomtéž období ji nesnižuje.
- Dobropis nebo storno zaúčtované až po konci období posouzení nemění. Náhled na ně jen upozorní, oprava patří do posouzení a přiznání období, ve kterém je zaúčtovaná.

**Opravy nákladů, na které letos nečerpáte.** Jakmile posouzení čerpá z dotace nebo daru, musí být ve fondu nákladů každý záporný řádek nákladu, i když s čerpáním nesouvisí: dobropis k loňskému nákladu, ruční oprava, aktivace, rozpuštění rezervy nebo odklad. Náklad letošního roku můžete dát do fondu společně s jeho opravou. Ostatní opravy dejte do **fondu jen z oprav**:

1. Vyberte **Fond nákladů** a jako kotvu jeden ze záporných řádků.
2. Do doložení uveďte původní náklady a z čeho byly zaplacené. Fond tvrdí, že na ně letos nečerpáte.
3. Uložte fond a v části **Členové** přidejte další záporné řádky téže činnosti. Pro každou činnost založte vlastní fond, kladný náklad do něj nepatří.

Oprava, kterou vazba v účetnictví přiřazuje jen k nákladu z jiného období, musí být ve fondu jen z oprav nebo ve fondu, na který se nečerpá. Ve fondu hrazeného nákladu ji náhled odmítne, protože by snížila náklad, ke kterému nepatří.

Na fond jen z oprav čerpat nejde. Do základu daně vstupují opravy svou uznatelnou částí, nastavte ji podle původního nákladu. Příklad: dotace hradí letošní náklad 100 Kč a dorazil dobropis 30 Kč k loňskému nákladu, který byl celý uznaný a z dotace se neplatil. Dobropis ve fondu jen z oprav s uznatelnou částí −30 Kč zvýší základ daně o 30 Kč. Zaplatila-li loňský náklad celý dotace, je uznatelná část dobropisu 0 Kč a základ se nezmění.

Navázaný dobropis nebo storno letošního nákladu, na který čerpáte nebo který je krytý v modulu fondů či přímo v zápisu, potvrzení ve fondu bez tohoto nákladu odmítne. U opravy bez vazby (ruční zápis, dobropis bez původní faktury) program nepozná, ke kterému nákladu patří. Patří-li ve skutečnosti k nákladu hrazenému letos z dotace nebo daru, vyjde základ daně nesprávně, nižší i vyšší. Náhled proto vypíše všechny řádky fondů jen z oprav a také opravy bez vazby ve fondech s nákladem, na který se nečerpá. Stejný seznam je v PDF a XLSX posouzení v části **Opravy bez čerpání**. Před potvrzením ho projděte.

**Oprava ve fondu hrazeného nákladu.** Krátí-li dotace nebo dar náklad, náhled u každého hrazeného dokladu kontroluje, že po čerpání a opravách nezůstává uznatelná vyšší část, než kolik z něj nezaplatily zdroje osvobozené nebo mimo předmět daně. Cizí náklady ve fondu, na které se nečerpá, se nezapočítávají. Oprava s vazbou se počítá jen u svého dokladu. U opravy bez vazby program neví, ke kterému dokladu patří, proto musí každý hrazený doklad vyhovět při jakémkoli rozdělení opravy mezi doklady, celé i částečné. Příklad: náklad 1 000 Kč je uznatelný z 600 Kč, dotace hradí 400 Kč a dobropis je 500 Kč s uznatelnou částí 300 Kč. Po dotaci a dobropisu zbývá zaplatit 100 Kč, uznatelná část čerpání proto musí být aspoň 200 Kč.

Týká-li se oprava bez vazby více zčásti uznatelných dokladů, společný fond by vynutil krácení u každého z nich. Doplňte vazbu opravy na původní doklad, nebo ji v účetnictví rozdělte na řádky podle dokladů a každý doklad dejte s jeho částí opravy do vlastního fondu. U plně uznatelných dokladů (například vyúčtování energií k zálohám za celý rok) může společný fond zůstat.

Čerpá-li se na hrazené náklady víc, než z nich po opravách zbývá, náhled na to upozorní, protože základ daně vyjde vyšší. U činnosti v ročním testu takové čerpání odmítne. Má-li opravený doklad hrazené i nehrazené řádky, náhled upozorní, pokud by základ vyšel nižší v případě, že oprava patří k hrazeným řádkům.

**Opravy vedle čerpání modulu fondů.** Čerpá-li na náklad jen modul fondů osvobozený dar nebo jiný zdroj mimo zdanění a posouzení nemá žádné financování, kontroluje program také záporné řádky nákladů téže činnosti. Je-li hrazený náklad uznatelný jen zčásti nebo je činnost v ročním testu, náhled opravu bez vazby i opravu téhož nákladu odmítne: dejte ji do fondu nákladů s hrazeným nákladem, nebo do fondu jen z oprav. U plně uznatelného nákladu náhled jen upozorní. Oprava, která podle vazby patří jinému nákladu nebo jinému období, nic nevyžaduje. Má-li dobropis hrazeného nákladu jiný druh činnosti než náklad a faktura v té činnosti nemá dost vlastního nákladu, sjednoťte druh činnosti v účetnictví, do jednoho fondu dvě činnosti nejdou.

Roční test zohledňuje také financování z daru, který se podle výsledku činnosti stane příjmem mimo předmět daně. Navazující činnosti se vyhodnocují podle vazeb financování a podle čerpání fondu na náklad. Kruhová závislost je přípustná jen při prokázání jediného konzistentního výsledku pro všechny činnosti kruhu; činnosti závislé na kruhu se vyhodnotí po něm. Více možných výsledků, chybějící podklady nebo více než deset podmíněných zdrojových kohort v jednom kruhu vyžaduje samostatné posouzení.

Automatická metodika pokrývá účetní období zcela uvnitř let 2024 až 2026. Pro jiné období použijte **Doložené ruční posouzení**. Uveďte právní podklad a jeho účinnost pro celé období, doložte postavení poplatníka a konečný režim každého řádku. U příjmů určete také způsob zdanění. U nákladů zadejte uznatelnou část před zvláštním vyloučením financovaných nákladů; aplikace průkazný překryv odečte právě jednou. Roční test činností se v této variantě neprovádí. Jde o uživatelem doložený podklad bez automatického ověření daňového režimu, což výslovně uvádějí i exporty. Kontroly účetních zdrojů, financování, volby osvobození darů a aktuálnosti potvrzení zůstávají povinné.

Spusťte náhled, zkontrolujte návaznost na účetní výsledek a potvrďte posouzení s důvodem. Potvrzení znovu projde podklady a může trvat desítky sekund, stránka jeho průběh oznámí. Pokud někdo od vytvoření náhledu změnil posouzení použité dotace či daru z dřívějšího roku nebo mezitím čerpal ze stejného zdroje, aplikace potvrzení zastaví a koncept zachová. Na záložce **Náhled** vytvořte nový náhled, ověřte zůstatek zdroje i dopad na základ daně a znovu potvrďte kontrolu výsledku.

Potvrzení ukládá neměnnou revizi s uživatelem a otiskem podkladů. Změna podkladů vyžaduje nové posouzení. Platí to i pro podklady a právní profil dřívějšího roku, ze kterého posouzení čerpá dotaci nebo dar: kontrola před uzavřením knih i výpočet DPPO dotčený rok a zápisy zdroje vypíšou. Uzavření knih vyžaduje aktuální potvrzenou revizi; staré nebo odvolané potvrzení nestačí.

Historii a podklady konkrétní revize lze stáhnout jako PDF, XLSX nebo strukturovaná data. Export označuje, zda revize stále odpovídá aktuálním podkladům. Přehled tvoří klasifikační most před obecnými úpravami základu daně. Nepočítá konečné DPPO, odpočty ani daň k podání; doložené úpravy mimo tento most zůstávají samostatným podkladem pro daňové přiznání.

Potvrzenou volbu osvobození daru veřejně prospěšného poplatníka nelze zpětně změnit ani rozdělením daru do nových alokačních řádků. Části stejného původního daru musejí mít jednotný právní titul a volbu osvobození. Doložené ruční posouzení volbu drží vždy.

Pokud v tomtéž období opravíte potvrzený právní profil na poplatníka, který osvobození uplatnit nemůže (není veřejně prospěšný nebo je SVJ), potvrdíte posouzení s neosvobozeným darem. Postavení posouzení musí odpovídat právnímu profilu platnému v době potvrzení. Postavení jen uvedené v posouzení volbu neuvolní a pozdější oprava profilu ho zpětně nedoloží. Původní volba opravou nezaniká: po návratu k veřejně prospěšnému postavení platí znovu.

Posouzení potvrzené na pracovní ploše, která načítá podklady po stránkách, u sebe právní profil neuchovává. Jeho volbu daru proto aplikace drží jako volbu veřejně prospěšného poplatníka i při postavení, které osvobození nepřipouští, pokud stejný dar nezavazuje jiné posouzení. Po návratu k veřejně prospěšnému postavení tak volbu z takového posouzení nezměníte, ledaže dar přijatý na fond doložilo dřívější zúčtování (viz níže). Období, jehož poslední potvrzené posouzení vzniklo na této ploše, se také nepomíjí: dar přenesený do jiného období dál váží jeho dřívější volby veřejně prospěšného poplatníka.

Dar přenesený společnou alokací do jiného období (dřívějšího i pozdějšího) zůstává vázaný volbami veřejně prospěšného poplatníka v tom období. Neváže jen tehdy, když poslední potvrzené posouzení toho období volbu nenese a jeho postavení prokazatelně odpovídalo právnímu profilu platnému v době jeho potvrzení. Samotná pozdější změna profilu toho období na tom nic nemění, rozhoduje až jeho nové posouzení. Odmítne-li aplikace potvrzení kvůli volbě daru z jiného období, nejdřív posuďte znovu to období, nebo upravte společnou alokaci daru. Pokud se volby dvou období liší (jedno dar osvobodilo a druhé ne), návrat k veřejně prospěšnému postavení nesplní žádná volba. Období pak ponechte s postavením, které osvobození nepřipouští, nebo upravte společnou alokaci daru.

U daru přijatého na fond rozhoduje postavení roku přijetí; zúčtování v dalších letech jeho volbu jen přebírají. Opravíte-li postavení roku přijetí, aplikace vypíše období, jejichž potvrzená zúčtování převzala původní volbu. Jejich posouzení nejdřív odvolejte, potom potvrďte rok přijetí a zúčtování posuďte znovu s novou volbou. Zúčtování daru, jehož přijetí nemá potvrzené posouzení, drží doloženou volbu roku přijetí bez ohledu na postavení roku čerpání, a to i po odvolání. Další doložená zúčtování téhož přijetí (ne počátečního stavu fondu, který nese více dřívějších darů) musí uvést stejnou volbu a stejnou volbu pak musí mít i pozdější posouzení roku přijetí. Výjimkou je posouzení roku přijetí s postavením, které osvobození nepřipouští, doloženým platným právním profilem: rozhodne o daru samo, zúčtování nejdřív odvolejte a po potvrzení roku přijetí je posuďte znovu podle jeho rozhodnutí. Po návratu roku přijetí k veřejně prospěšnému postavení platí doložená volba zúčtování znovu, i když mezitím rok přijetí rozhodl jinak.

Pokud z dřívějšího zdroje čerpá další potvrzené období, nejprve doloženě přehodnoťte navazující posouzení: od nejnovějšího roku odvolejte všechna posouzení, která na dotčený rok navazují čerpáním nebo vratkou, přímo nebo přes jiný rok, a potom je znovu potvrďte od nejstaršího roku. Ochranu zachovává i nahrazení starého posouzení, při němž zdroj dostane jiný právní titul.

### 72.13.1 Zákonné opravné položky a rezervy

V kroku **Opravné položky** uzávěrky rámce 504 jsou samostatné formuláře pro zákonnou opravnou položku, tvorbu rezervy na opravu majetku a její čerpání. Rozhodnutí potvrzuje uživatel s právem provádět uzávěrku. Uživatel s právem číst účetnictví může prohlížet podklady a ověřovat náhledy. Zápis vyžaduje probíhající uzávěrku. Práce s konkrétním zdrojem majetku navíc vyžaduje oprávnění číst majetek; běžné podklady zákonných opravných položek toto právo nepotřebují.

U pohledávky zadejte **konečný stav zákonné opravné položky** po společných buňkách. Každá buňka zachovává současně činnost, druh činnosti, daňový režim i další členění zdroje. Můžete potvrdit doložené řádky pohledávky s poměrným vypořádáním úhrad nebo výslovně zdůvodnit nové rozdělení. Doplňte označení rozhodnutí, právní základ a doklad splnění podmínek včetně vazby na zdanitelnou činnost. Účtuje se pouze změna proti dosavadnímu stavu na 559/391. Nulový konečný stav opravnou položku rozpouští. Účetní opravná položka se v tomto rámci nenabízí.

Pro **tvorbu rezervy na opravu** vyhledejte kartu majetku, doložte jeho trvající užívání a vyberte podklad pořízení. U zařazení z karty se dohledá původní zápis. U doloženého přiřazení vyberte konkrétní účetní řádky a částku přiřazenou z každého z nich; jejich součet musí odpovídat pořizovací hodnotě včetně doložených technických zhodnocení. Rozpočet opravy je samostatná částka a může být vyšší než pořizovací hodnota. Režim zařazení z karty pokrývá původní pořizovací zápis bez technických zhodnocení. Při evidovaném a zaúčtovaném technickém zhodnocení použijte doložené přiřazení obou druhů řádků. Například zařazení 100 000 Kč a technické zhodnocení 90 000 Kč vyžadují přiřazení 190 000 Kč; rozpočet rezervy může být samostatně 150 000 Kč. Neúplné přiřazení aplikace odmítne.

Doplňte rozhodnutí, právní titul, popis a důkazy splnění zákonných podmínek. Po volbě **Ověřit a zobrazit náhled** zkontrolujte celé společné rozdělení. **Potvrdit zápis** vytvoří 556/941. Změna údajů zruší předchozí náhled; podklady se při potvrzení znovu ověřují.

Pro čerpání nebo rozpuštění vyberte původní doloženou rezervu a částky v jejích společných buňkách. Zápis 941/556 nesmí překročit dostupný zůstatek žádné buňky. Seznam zápisů aktuálního období umožňuje doložené storno; při navazujícím čerpání je nutné nejprve stornovat čerpání a až poté tvorbu.

### 72.13.2 Oprava zdroje rezervy majetku

Opravu zahajte u stejné karty majetku v uzávěrce a uveďte důvod i správné pořizovací podklady. Formulář rozlišuje dvě situace:

- **Oprava zdroje ve stejném období:** nejprve stornujte navazující čerpání a tvorbu úplnými protizápisy ve stejném období. Samotný opačný součet na účtu nestačí. Náhled musí potvrdit celý původní společný zápis a průkaznost nového zdroje. Po potvrzení opravy lze rezervu znovu vytvořit ze správného zdroje.
- **Oprava zdroje při uzavřené historii:** původní tvorba ani čerpání se nestornují. Doložte původní dokument s datem, označením a důkazem, že šlo od začátku o stejný majetek i účel opravy. V aktuálním období se převede pouze zbývající rezerva mezi společnými buňkami zápisem 941/941. Historie a její původní zdroje zůstávají chráněné.

Například při tvorbě **150 000 Kč** a čerpání **30 000 Kč** se při opravě uzavřené historie převádí **120 000 Kč**. Náhled ukáže převáděný zůstatek a obě strany společného rozdělení. Změněný zdroj, nesouhlasný účel, překročený zůstatek nebo zastaralý stav období potvrzení zablokují.

Majetek navázaný na doloženou rezervu nelze zpětně vyřadit způsobem, který by popřel jeho užívání v doloženém období. Obdobně nelze zrušením již neplatného zpětného vyřazení obcházet ochranu zdroje. Pozdější vyřazení a jeho zrušení jsou možné, pokud zachovají průkazný historický stav.

## 72.14 Odložená daň podle vlastní metody v rámci 504

Krok **Odložená daň** je ve výchozím stavu vypnutý. Jeho výslovná volba vyžaduje odkaz na schválené rozhodnutí, důvod věrného a poctivého obrazu, rozsah odchylky a důvod odděleného vykázání. Jde o vlastní účetní metodu podle § 7 odst. 2 a § 36 zákona o účetnictví, nikoli automatické posouzení splatné daně. Daňové posouzení činností zůstává samostatným podkladem.

Zadejte doložené tituly a celý požadovaný konečný přechodný rozdíl, sazbu a její právní podklad. U pohledávky určete prokazatelně využitelnou část a doložte pravděpodobnost uplatnění. Každý titul zachovává společné přiřazení dimenzí. Odebrání titulu rozpouští jeho dosavadní zůstatek; nový přírůstek potřebuje aktivní přiřazení. Samostatná volba prvního zavedení minulých rozdílů vyžaduje další důvod a používá účet 932.

Spusťte **Ověřit rozhodnutí a zobrazit zápisy**, zkontrolujte hrubý závazek, uznanou pohledávku, neuznanou část a navržené zápisy. Potvrzení účtuje přesně ověřené rozhodnutí nad stejnými podklady. Úprava rozhodnutí, změna verze období nebo podkladů vyžaduje nový náhled. Každé další období vyžaduje nové posouzení i při nulové změně částky. Příprava chybějících účtů 349, 592 a 959.100 vyžaduje zvláštní souhlas; existující nekompatibilní účty se nepřepisují.

Vrácením kroku nelze vymazat historii již potvrzeného posouzení ani zaúčtované zápisy. Změnu konečných rozdílů proveďte novým doloženým posouzením; historie předchozích rozhodnutí zůstává zachovaná i při nulovém zůstatku.

Závazek a pohledávka se vzájemně nezapočítávají. Rozvaha, výsledovka, PDF i XLSX zachovávají zákonné řádky a uvnitř nich oddělují běžnou a odloženou část. Příloha automaticky uvádí doloženou metodu, hrubé počáteční a konečné zůstatky, výsledkový dopad, neuznanou část a důkazy využitelnosti. Tato automatická sekce je pouze ke čtení. Při zobrazení v tisících se podpoložky dorovnají na zaokrouhlený rodičovský řádek.

## 72.15 Související kapitoly

- [Účetní kontroly a inventarizace](46_Ucetni_kontroly_a_inventarizace.md)
- [Inventarizace účtů](69_Inventarizace_rozvahovych_uctu.md)
- [Časové rozlišení](125_Casove_rozliseni.md)
- [Aktivace účetnictví](68_Aktivace_ucetnictvi.md)
- [Nástroje: číselné řady, kurzy a kompletní export](73_Ucetni_nastroje.md)
- [Rozvaha](57_Rozvaha.md)
- [Účetní deník](52_Ucetni_denik.md)
