# 58. Výkaz zisku a ztráty - druhové členění

> Sestavení druhové výsledovky podle účetního rámce platného v daném období: vyhlášky č. 500/2002 Sb. pro podnikatele nebo č. 504/2002 Sb. pro účetní jednotky, jejichž hlavním předmětem činnosti není podnikání. Kapitola je pro účetní v podvojném účetnictví.

## 58.1 Kdy to potřebujete

Pro období vedené podle vyhlášky 504/2002 Sb. má výkaz sloupce **Hlavní činnost**, **Hospodářská činnost** a **Celkem**. Členění vychází z činnosti na zaúčtovaných řádcích. Chybějící klasifikaci je nutné doplnit; aplikace ji sama nepovažuje za hlavní činnost. Stejnou strukturu zachovávají PDF a XLSX. Malá a mikro jednotka bez povinného auditu používají stejnou zkrácenou sadu položek. Účelová výsledovka pro tento rámec není dostupná.

Kapitolu otevřete, když:

- potřebujete výsledovku za období nebo k určitému dni,
- chcete během roku sledovat průběžný výsledek hospodaření,
- potřebujete seznam nákladových a výnosových účtů se zůstatky a skupinami (provozní, finanční, daň),
- se blíží konec roku a chcete odhad výsledku a daně z příjmů právnických osob,
- musíte rozhodnout, které další výnosy se počítají do čistého obratu,
- se výsledek v rozvaze liší od výsledku ve výsledovce.

Cesta: `Účetnictví → Výkaz zisku a ztráty`. Výkaz je dostupný jen pro podvojné účetnictví.

## 58.2 Než začnete

1. **Zaúčtované doklady.** Výkaz čte jen zaúčtované řádky deníku. Před sestavením projděte [Obratovou předvahu](56_Obratova_predvaha.md).
2. **Mapování účtů.** Každý nákladový a výnosový účet s obratem musí být zařazen do řádku výkazu. Nezařazený účet řeší výjimka mapování ([Rozvaha](57_Rozvaha.md#574-krok-za-krokem-zarazeni-uctu-do-jineho-radku)).
3. **Výběr řádků čistého obratu.** Řádky, které se počítají do čistého obratu, se volí v `Firma → Nastavení`, záložka **Daně a účetnictví**, blok **Čistý obrat: výnosy obchodního modelu** (viz [§ 58.5](#585-krok-za-krokem-vyber-radku-pro-cisty-obrat)).

## 58.3 Krok za krokem: sestavení výsledovky

1. Otevřete `Účetnictví → Výkaz zisku a ztráty`.
2. V poli **Období** zvolte fiskální rok.
3. V poli **Sestaveno k** zvolte datum. Prázdná hodnota znamená u uzavřeného období jeho poslední den, u otevřeného dřívější z posledního dne období a dneška. Pole po načtení ukáže den, ke kterému je výkaz sestavený.
4. V poli **Rozsah** ponechte **Automaticky (dle kategorie ÚJ)**, nebo zvolte plný či zkrácený rozsah.
5. Podle potřeby přepněte **Kč / tis. Kč**. PDF a XLSX zůstávají v korunách.
6. Posíláte-li průběžnou výsledovku klientovi, zaškrtněte **Průběžné časové rozlišení a odpisy**. Náklady a výnosy dokladů s obdobím od–do se pak započtou jen poměrnou částí do data **Sestaveno k** a v nákladech budou účetní odpisy majetku za uplynulé měsíce (viz [§ 58.7.7](#5877-prubezne-casove-rozliseni-a-odpisy)).
7. Má-li firma sklad účtovaný způsobem B, zaškrtněte pro průběžný výsledek **Průběžné ocenění zásob**. Zboží a materiál na skladě k datu **Sestaveno k** pak nejsou v nákladech, ale v zásobách, jako by proběhl krok uzávěrky Zásoby (viz [§ 58.7.8](#5878-prubezne-oceneni-zasob)).
8. Pod výkazem zkontrolujte **Výsledek hospodaření za účetní období** a **Čistý obrat za účetní období**.
9. Řádek rozbalte kliknutím. Uvidíte přímo namapované účty a jejich příspěvky. Kód účtu otevře opis od začátku období do data sestavení.
10. Klikněte na **Export PDF** nebo **Export XLSX**.

**Jak poznáte, že je hotovo:** Výkaz má vyplněné řádky, výsledek hospodaření odpovídá výsledku z výsledkových účtů a nad tabulkou není upozornění na nezařazený účet.

## 58.4 Krok za krokem: výsledovka po účtech

Následující skupiny a název **Účet 710 (po účtech)** platí pro rámec 500.
V rámci 504 zvolte **Průběžný účetní přehled**; jeho členění odpovídá
nevýdělečné organizaci, včetně hlavní a hospodářské činnosti.

1. Otevřete `Účetnictví → Výkaz zisku a ztráty` a zvolte záložku **Účet 710 (po účtech)**. Aby se otevřela rovnou, nastavte v **Předvolbách zobrazení** volbu **Výchozí záložka výkazů** na **Po účtech**.
2. V otevřeném roce si nahoře přečtěte souhrn: **Výsledek hospodaření k** datu výkazu, zvýrazněný **Zaúčtovaný VH do** konce období a odhad před zdaněním a po zdanění. Klientce posílejte zaúčtovaný výsledek do konce období nebo výsledek s volbou **Průběžné časové rozlišení a odpisy**, ne holý výsledek k datu ([§ 58.7.6](#5876-vysledovka-po-uctech)).
3. Pro stav jako po uzávěrce k datu výkazu zaškrtněte **Průběžné časové rozlišení a odpisy**, u firmy se skladem účtovaným způsobem B také **Průběžné ocenění zásob**. Upravené účty jsou označené a vysvětlené pod tabulkou ([§ 58.7.7](#5877-prubezne-casove-rozliseni-a-odpisy), [§ 58.7.8](#5878-prubezne-oceneni-zasob)).
4. Projděte skupiny **Provozní činnost**, **Finanční činnost**, **Daň z příjmů** a **Převod podílu na výsledku hospodaření společníkům**. Přepínačem **Rozložení** zvolte náklady a výnosy **Vedle sebe** nebo **Pod sebou**.
5. Zkontrolujte součty stran, potom v bloku **Výsledek hospodaření** mezisoučty **Provozní výsledek hospodaření**, **Finanční výsledek hospodaření**, **Výsledek hospodaření před zdaněním** a **po zdanění**.
6. Klikněte na účet. Otevře se inventura účtu, odtud vede jeho opis.
7. Je-li ve skupině **Účty nezařazené ve výkazu** nějaký účet, zařaďte ho výjimkou mapování ([Rozvaha](57_Rozvaha.md#574-krok-za-krokem-zarazeni-uctu-do-jineho-radku)).
8. V otevřeném roce si pod tabulkou přečtěte **Odhad do konce roku (nezaúčtováno)**. Nahoře je odhad výsledku před zdaněním a po zdanění, tlačítko **Zobrazit rozpad odhadu** ukáže, jak se k němu od výsledku v tabulce došlo.
9. Klikněte na **Export PDF** nebo **Export XLSX**. PDF se vytiskne ve zvoleném rozložení: vedle sebe na šířku, pod sebou na výšku.

**Jak poznáte, že je hotovo:** Zvýrazněný řádek **Výsledek hospodaření k** datu výkazu se shoduje s výkazem (se stejnou volbou průběžného rozlišení) a s výsledkem v rozvaze po účtech.

## 58.5 Krok za krokem: výběr řádků pro čistý obrat

Čistý obrat jsou od roku 2024 výnosy z prodeje výrobků, zboží a služeb (§ 1a odst. 2 zákona o účetnictví, § 35 vyhlášky č. 500/2002 Sb.). Které další výnosy patří k obchodnímu modelu firmy, je vaše rozhodnutí.

1. Otevřete `Firma → Nastavení` a zvolte záložku **Daně a účetnictví**.
2. Sjeďte do sekce **Účetní závěrka**, blok **Čistý obrat: výnosy obchodního modelu**. Mapování výkazů na tento blok odkazuje také odkazem **Čistý obrat: nastavení výnosů obchodního modelu**.
3. U druhové výsledovky (**Výsledovka v druhovém členění**) zkontrolujte návrh **Podle zapsané činnosti CZ-NACE** a případně klikněte na **Předvyplnit návrh (N)**. Aplikace zaškrtne řádky, které k takové činnosti typicky patří, i s odůvodněním.
4. Řádky, na kterých firma za období nemá žádný obrat, jsou skryté. Přepínač **Zobrazit i řádky bez obratu** je vrátí.
5. Zkontrolujte i účelové členění. Čísla řádků a jejich obsah se mohou lišit. Obě členění mají do obratu zahrnout stejné účty.
6. Jestliže v jednom členění nelze výnos vybrat samostatně, rozbalte **Další výnosové účty společné pro obě členění**. Vyhledejte účet číslem nebo názvem. Syntetický účet zahrnuje i jeho analytiky. Pokud chcete zahrnout jedinou analytiku, zaškrtněte jen ji. Účet vybraný i přes řádek se započte jednou.
7. Klikněte na **Ověřit shodu obratu**. Kontrola nic neukládá. Ukáže výsledek za uvedený rok, u rozdílů vypíše dotčené účty. U účtu bez přiřazení nejprve opravte mapování výkazů. Shoda součtů sama o sobě nestačí.
8. Uložte nastavení firmy. Výběr je společný pro firmu, proto zvažte i dopad na jiná období od roku 2024. Při změně výběru se shoda v kontrolovaném období znovu ověří. Rozhodnutí uveďte v příloze v účetní závěrce.

Například při prodeji pronajímaného majetku můžete po posouzení obchodního modelu zahrnout společný účet 641. Pokud ostatní provozní výnosy do obratu nepatří, ponechte jejich souhrnný řádek v účelovém členění nezaškrtnutý. Výběr účtů výnosy přidává. Neodebírá účty zahrnuté přes vybrané řádky.

**Jak poznáte, že je hotovo:** Pod výkazem se zobrazuje **Čistý obrat za účetní období** podle vašeho výběru.

> [!TIP]
> Návrh je podklad, ne rozhodnutí: aplikace nic nezaškrtne sama a výběr ukládáte vy. Zvolený řádek se neskryje nikdy, ani když je na něm nula.

## 58.6 Když něco nejde

<!-- cols: 30 34 36 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| **Výkaz nemá pro zvolené parametry žádná data.** | Ve zvoleném období a dni nejsou zaúčtované řádky | Zkontrolujte **Období** a **Sestaveno k**. |
| **Výkaz nezahrnuje pozdější zápisy.** | Datum **Sestaveno k** je před koncem období a deník obsahuje zaúčtované zápisy s pozdějším datem (například úroky nebo dohady ke 31. 12.); hláška uvádí jejich počet, poslední datum a vliv na výsledek | Klikněte na **Zobrazit k** a konci období. Výsledek pak souhlasí s [Obratovou předvahou](56_Obratova_predvaha.md) za celé období. |
| **Účty mimo výkaz** nebo **Výsledek hospodaření nesouhlasí** | Účet se zůstatkem mapa nezařadila do žádného řádku, nebo součet řádků nesouhlasí se zůstatky výsledkových účtů | Klikněte na **Zařazení účtů do výkazů** a účet zařaďte výjimkou mapování. |
| Skupina **Účty nezařazené ve výkazu** a upozornění nad tabulkou | Výsledkový účet nezná mapa výkazu; výsledek hospodaření ho zahrnuje, výkaz ne | Zařaďte účet výjimkou mapování. |
| Výsledek v rozvaze po účtech se liší od výsledovky | Chyba v počátečních stavech nebo v uzávěrce minulého roku. Při filtru dimenze to může být jen upozornění. | Prověřte [Obratovou předvahu](56_Obratova_predvaha.md) a uzávěrku minulého roku. |
| Čistý obrat minulého období je nulový | Ve výkazu za první rok nového pojetí se čistý obrat minulého období spočtený po staru neuvádí | Nejde o chybu. |
| Blok **Odhad do konce roku (nezaúčtováno)** chybí | Zobrazuje se jen u právnické osoby v neuzavřeném roce bez zaúčtované daně z příjmů (účet 591), bez filtru dimenze a s právem na přiznání k dani z příjmů | Nejde o chybu. |
| Na malé nebo mikro jednotce vidíte jen nejvyšší úroveň | U druhové výsledovky se malý i mikro rozsah omezí na řádky nejvyšší úrovně | Zvolte **Plný rozsah**. |

## 58.7 Podrobnosti a pravidla

### 58.7.1 Zdroj a období

Výkaz čte syntetické zůstatky zaúčtovaných nákladových a výnosových účtů od
začátku zvoleného fiskálního období do data **Sestaveno k** včetně. Prázdné
datum znamená u uzavřeného období jeho poslední den, u otevřeného dřívější
z posledního dne období a dneška. Vlastní závěrkový převod účtů se vylučuje.
Zaúčtované zápisy s datem po dni výkazu výkaz nezahrnuje a ohlásí je nad tabulkou
s jejich vlivem na výsledek.

Sloupec **Minulé období** vznikne stejným výpočtem za předchozí fiskální
období k jeho konci a používá stejnou verzi mapy jako běžné období. Přepínač
**Kč / tis. Kč** mění jen obrazovku; PDF/XLSX zůstává v korunách.

### 58.7.2 Jak se účty mapují

Každý účet se přiřadí podle nejdelšího shodného prefixu ve verzované mapě.
Výnosový příspěvek se počítá jako `Dal - MD`, nákladový jako `MD - Dal`.
Proto běžné výnosy i náklady vstupují do svých řádků kladně; opravný pohyb na
opačné straně je snižuje. Analytické mapy, například 559M/559Z/559P a
561P/561C, mají přednost před obecnou syntetikou.

Základní skupiny mapování jsou:

| Řádky výkazu | Typické účty |
|---|---|
| I., II. tržby | 601, 602, 604 |
| A. výkonová spotřeba | 501–504, 511–513, 518 |
| B., C. změna zásob a aktivace | 581–588 |
| D. osobní náklady | 521–528 |
| E. úpravy hodnot | 551, 557–559 a jejich analytiky |
| III. ostatní provozní výnosy | 641–644, 646–648 |
| F. ostatní provozní náklady | 531, 532, 538, 541–549, 552, 554, 555 |
| finanční výnosy | 661–666, 668 |
| finanční náklady | 561–569, 574, 579 |
| daň a převod výsledku | 591, 592, 595, 596, 599 |

Úplný aktuální rozpad je dán verzí mapování zobrazenou v záhlaví. Kliknutí na
řádek zobrazí přímo namapované účty a jejich příspěvky; kód vede do opisu od
začátku období do data sestavení. Souhrnný blok pod výkazem zobrazuje jen výsledek hospodaření a čistý obrat;
nenamapované nenulové výsledkové účty ukazuje záložka **Účet 710 (po účtech)**.

### 58.7.3 Přesné vzorce výsledku

Mezisoučty A., D., E., III., F. a L. jsou součtem svých podřádků a případných
přímých příspěvků. Z nich se na haléře počítá:

```text
Provozní VH =
    I. + II.
  − A. − B. − C. − D. − E.
  + III.
  − F.

Finanční VH =
    IV. − G.
  + V.  − H.
  + VI. − I. (úpravy hodnot a rezervy ve finanční oblasti)
  − J.
  + VII.
  − K.

VH před zdaněním = Provozní VH + Finanční VH
VH po zdanění    = VH před zdaněním − L.
VH za období     = VH po zdanění − M.

Čistý obrat (období od 1. 1. 2024)       = I. + II. + řádky zvolené firmou
Čistý obrat (období započatá před 2024) = I. + II. + III. + IV. + V. + VI. + VII.
```

Čistý obrat jsou od roku 2024 výnosy z prodeje výrobků, zboží a služeb (§ 1a
odst. 2 zákona o účetnictví, § 35 vyhlášky č. 500/2002 Sb.). Které další výnosy
patří k obchodnímu modelu firmy, je její úsudek: pronajímatel k nim může
počítat tržby z prodeje majetku (III.1.), holding výnosy z podílů (IV.). Řádky se
volí v `Firma → Nastavení`, záložka **Daně a účetnictví**, blok **Čistý obrat: výnosy obchodního
modelu**, zvlášť pro druhovou a účelovou výsledovku, a rozhodnutí se uvádí
v příloze v účetní závěrce.

Výběr řádků má dvě pomůcky. Podle zapsané činnosti **CZ-NACE** aplikace navrhne
řádky, které k takové činnosti typicky patří, i s odůvodněním; tlačítkem se
návrh zaškrtne najednou. Řádky, na kterých firma za období nemá žádný obrat, se
skryjí - přepínačem **Zobrazit i řádky bez obratu** se vrátí. Zvolený řádek se
neskryje nikdy, ani když je na něm nula. Návrh je podklad, ne rozhodnutí:
aplikace nic nezaškrtne sama a výběr uložíte vy. Ve výkazu za první rok nového pojetí se čistý obrat
minulého období spočtený po staru neuvádí, sloupec zůstane nulový.

Obě položky označené `I.` mají interně jedinečné kódy, na výstupu se však
zobrazují podle vyhlášky. Výsledek za období se zároveň nezávisle spočítá ze
všech výsledkových účtů jako `Σ(Dal - MD)`. Oba výsledky se porovnávají na haléře.

### 58.7.4 Rozsah a kategorie

Filtr **Rozsah** nabízí automatický, plný, malý a mikro rozsah. U druhové
výsledovky se malý i mikro rozsah omezí na řádky nejvyšší úrovně. Automatická
volba používá kategorii účetní jednotky, ruční přepis rozsahu a povinný audit
stejně jako [Rozvaha](57_Rozvaha.md).

### 58.7.5 Kontroly a export

Pod výkazem se zobrazí **Výsledek hospodaření za účetní období** a **Čistý obrat
za účetní období**. Aplikace
navíc kontroluje shodu výsledku s výsledkovými účty a úplnost mapování; tyto
vazby používají také automatické testy a navazující procesy. PDF a XLSX
používají stejné období, datum, rozsah, mapu i minulé období jako obrazovka.

Účetní jednotka používající členění nákladů podle funkce sestaví samostatnou
[účelovou výsledovku](59_Vysledovka_ucelova.md); obě varianty mají shodný
celkový výsledek, ale jinou strukturu provozních nákladů.

### 58.7.6 Výsledovka po účtech

Záložka **Účet 710 (po účtech)** ukáže nákladové a výnosové účty se zůstatkem od začátku
období do data sestavení, rozdělené do skupin **Provozní činnost**,
**Finanční činnost**, **Daň z příjmů** a **Převod podílu na výsledku
hospodaření společníkům**. Skupinu určuje stejná mapa jako výkaz (včetně
výjimek firmy), takže účet je vždy ve skupině, do které ho výkaz započte.
Účty jsou na dvou stranách, **Náklady** a **Výnosy**; hlavička strany ukazuje počet účtů
a konečný stav celkem. Přepínač **Rozložení** (**Vedle sebe** / **Pod sebou**), sbalování
šipkou i zobrazení na úzké ploše fungují stejně jako
u [rozvahy po účtech](57_Rozvaha.md#5778-rozvaha-po-uctech) a volba rozložení je společná.
Každá strana má sloupce
**Počáteční stav**, **Obrat** měsíce, **Obrat od** začátku období a **Konečný stav**,
se znaménkem podle typu účtu: náklady `MD − Dal`, výnosy `Dal − MD`. Výnos s převahou
MD a náklad s převahou Dal jsou proto záporné a červené. Každá skupina končí součtem
nákladů nebo výnosů. Když pod činnostmi následuje daň z příjmů nebo převod podílu, je před
nimi ještě řádek **Náklady celkem za všechny činnosti**, případně **Výnosy celkem za všechny
činnosti**, který je neobsahuje. Přepínač **Skrýt nulové účty** funguje jako
u [rozvahy po účtech](57_Rozvaha.md#5778-rozvaha-po-uctech).

V bloku **Výsledek hospodaření** pod výnosy jsou mezisoučty **Provozní výsledek hospodaření**,
**Finanční výsledek hospodaření**, **Výsledek hospodaření před zdaněním** a
**po zdanění** a zvýrazněný řádek **Výsledek hospodaření k** datu výkazu.
Hodnoty se shodují s řádky výkazu a s výsledkem v rozvaze po účtech
([Rozvaha po účtech](57_Rozvaha.md#5778-rozvaha-po-uctech)). Uzávěrkový zápis se nezapočítává, po uzavření roku
tak pohled ukazuje obsah konečného účtu 710.

Výsledek k datu výkazu obsahuje jen zápisy s datem do tohoto dne. Nese-li deník
zápisy s pozdějším datem (převzatý deník s rozpuštěním časového rozlišení k 31. 12.,
odpisy k posledním dnům měsíců), může být výsledek k datu hluboká ztráta, ačkoli
zaúčtovaný výsledek celého období je zisk. V otevřeném roce rámce 500 bez filtru
dimenze proto stránka ukazuje:

- **nad tabulkou souhrn**: **Výsledek hospodaření k** datu výkazu (se štítkem
  průběžného rozlišení, je-li volba zapnutá), zvýrazněný **Zaúčtovaný VH do** konce
  období, **Odhad před zdaněním** a **Odhad po zdanění** a pod nimi větu, čím je rozdíl
  tvořený: zápisy s datem po dni výkazu, průběžnými úpravami, které v deníku nejsou, nebo obojím. Odhad zná jen
  zaúčtované doklady, celoroční odpisy a návrhy uzávěrky, včetně odkladů z ještě neuzavřeného minulého roku.
  Budoucí tržby a náklady nepředpovídá. Čísla jsou z bloku odhadu
  ([§ 58.7.6.1](#58761-odhad-do-konce-roku-nezauctovano)), nic se nepočítá znovu;
- **v bloku Výsledek hospodaření** pod řádkem **Výsledek hospodaření k** datu výkazu ještě řádky
  **Zaúčtováno s datem po** dni výkazu (nebo **Průběžné úpravy mimo deník**) a **Výsledek hospodaření do** konce období,
  když se liší.

Souhrn je i nahoře v PDF. Uzavřené období a rámec 504 souhrn ani tyto řádky nemají.

Výsledkový účet, který mapa výkazu nezná, je ve skupině **Účty nezařazené ve
výkazu**. Výsledek hospodaření ho zahrnuje, výkaz ne, proto stránka nad
tabulkou upozorní a účet je třeba zařadit výjimkou mapování
([Mapování účtů](57_Rozvaha.md#5777-mapovani-uctu-pro-konkretni-firmu)).

Kliknutím na účet se otevře záložka **Inventura účtu**. Výsledkové účty se
neinventarizují, stránka to řekne a vede do opisu. Export XLSX i PDF z této záložky má
stejný tvar jako obrazovka v jednotce zvolené přepínačem **Kč / tis. Kč** i s volbou
**Průběžné časové rozlišení a odpisy**. PDF se podle volby **Rozložení** tiskne na šířku
(**Vedle sebe**) nebo na výšku (**Pod sebou**), s celými názvy účtů a hlavičkou tabulky na
každé stránce.

#### 58.7.6.1 Odhad do konce roku (nezaúčtováno)

U právnické osoby v roce, který ještě není uzavřený a nemá zaúčtovanou daň
z příjmů (účet 591), je pod tabulkou blok **Odhad do konce roku
(nezaúčtováno)** se štítkem **Odhad, nezaúčtováno**. Nic z něj není v účetnictví a po zaúčtování daně z příjmů
zmizí. Načítá se samostatně až po tabulce, protože přepočítává náhled
přiznání k DPPO. Aplikace v něm nic nového nepočítá, jen skládá čísla, která
už ukazují jiné stránky.

Nahoře je zvýrazněný **Odhad výsledku hospodaření před zdaněním** a, když je
daň známá, **Odhad výsledku hospodaření po zdanění**. Rozpad pod nimi je
sbalený, otevře ho **Zobrazit rozpad odhadu**. Řádky jdou v tomto pořadí
a každá částka se přičte právě jednou:

| Řádek | Odkud je |
|---|---|
| Zaúčtovaný výsledek k datu výkazu | výsledek hospodaření před zdaněním ze zaúčtovaných zápisů do data **Sestaveno k** včetně; shoduje se s řádkem Výsledek hospodaření před zdaněním v tabulce. S volbou **Průběžné časové rozlišení a odpisy** je to výsledek k datu s průběžným rozlišením, stejně jako v tabulce |
| Zápisy zaúčtované po datu výkazu: rozpuštění výnosů příštích období (384), rozpuštění nákladů příštích období (381), výdaje a příjmy příštích období a dohadné položky (383, 385, 388, 389), odpisy (551), ostatní | zaúčtované zápisy deníku s datem po dni výkazu do konce období, seskupené podle účtů zápisu; ukazují se jen nenulové skupiny a odkaz vede do deníku na tyto dny. S volbou průběžného rozlišení je skupina snížená o část, kterou už průběžné rozlišení započetlo do výsledku k datu (úprava se přiřadí skupině podle rozvahového účtu, 384, 381, oprávky); odklad dokladu, který zaúčtuje až uzávěrka, tak skupinu sníží i pod nulu |
| Zaúčtovaný výsledek do konce období | ř. 10 náhledu DPPO, tedy všechny zaúčtované zápisy období; součet předchozích řádků na haléř |
| Nezaúčtované operace uzávěrky (časové rozlišení drobného majetku a nákladů příštích období, kurzové rozdíly, rozpuštění rozlišení z minulého roku, konečný stav zásob způsobem B) | projekce uzávěrky v náhledu DPPO, odkaz vede na uzávěrku období ([kap. 72](72_Uzaverka.md)) |
| Odpisy roku podle odpisového plánu (nezaúčtované) | tatáž projekce z karet majetku ([kap. 28](28_Majetek.md)); účetní odpis sníží výsledek, rozdíl proti daňovému odpisu jde do ř. 50 nebo ř. 150 |
| Opravné položky a dohadné položky | tatáž projekce; jde o návrhy, které účetní teprve potvrdí, proto jsou šedě a do odhadu se nesčítají |
| Odhad výsledku hospodaření před zdaněním, připočitatelné a odčitatelné položky (ř. 70 a ř. 170 včetně rozdílu nezaúčtovaných odpisů), základ daně, odhad daně | projekce v náhledu DPPO ([§ 43.3](43_Dan_z_prijmu.md)) včetně ručních úprav základu, ztráty, darů a slev |
| Zaplacené zálohy na daň a odhad doplatku nebo přeplatku | zálohy zadané v přiznání, jinak jistě spárované zálohy z evidence ([§ 43.4](43_Dan_z_prijmu.md)) |
| Odhad výsledku hospodaření po zdanění | odhad výsledku před zdaněním minus odhad daně |

Blok i náhled DPPO ukazují tatáž čísla. Jakmile se krok uzávěrky nebo odpisy
roku zaúčtují, položka z projekce zmizí a částka je v průběžném výsledku,
takže se nic nezapočte dvakrát. Selže-li náhled některého kroku uzávěrky, blok
ukáže varování o neúplné projekci s krokem a důvodem; odhad je pak bez něj. Mzdy ani jiné budoucí provozní náklady do
zbytku roku odhad neobsahuje, jde o uzávěrku k dnešnímu stavu účetnictví.

Rozpad k datu výkazu (první dva typy řádků) se ukáže, jen když je **Sestaveno k**
dřív než poslední den období. K poslednímu dni začíná rozpad rovnou zaúčtovaným
výsledkem do konce období. Výsledek hospodaření před zdaněním v tabulce i
zaúčtovaný výsledek v bloku se počítají stejně: bez zápisu uzavření knih, se
skladovými zápisy uzávěrky, storno se přičte ke skupině rušeného zápisu a daň
z příjmů (59x) se nezapočítává.

U každého řádku je odkaz na stránku, ze které číslo pochází. Blok se
nezobrazí u fyzické osoby, v uzavřeném roce, při filtru dimenze ani
uživateli bez práva na přiznání k dani z příjmů. V rámci 504 (**Průběžný
účetní přehled**) blok není.

**Export PDF** z této záložky přidá v otevřeném roce stejný blok pod tabulku,
s označením **Odhad, nezaúčtováno**, ve stejném pořadí řádků včetně upozornění.
Uzavřený rok, filtr dimenze nebo chybějící právo na přiznání ho z PDF vynechá stejně
jako z obrazovky; XLSX blok nemá. Stejný blok je i pod
[rozvahou po účtech](57_Rozvaha.md#5778-rozvaha-po-uctech).

### 58.7.7 Průběžné časové rozlišení a odpisy

Přijatá faktura s obdobím od–do (pojistné, předplatné, nájem) jde při
zaúčtování celá do nákladu dne dokladu, vydaná faktura s obdobím celá do výnosu.
Část, která patří do dalších měsíců, odloží na účty 381 a 384 až krok uzávěrky
**Časové rozlišení** ([kap. 72](72_Uzaverka.md)). Průběžná výsledovka je proto
v měsíci dokladu zatížená celým nákladem či výnosem.

Volba **Průběžné časové rozlišení a odpisy** výkaz k datu **Sestaveno k** sestaví tak,
jako by uzávěrka proběhla k tomu dni:

- do nákladů a výnosů se započte jen poměrná část období do data **Sestaveno k**
  včetně, podle počtu dnů, stejně jako v kroku uzávěrky,
- zbytek je v rozvaze jako **náklady příštích období** (381) a **výnosy příštích
  období** (384); období celé po datu jde na 381/384 celé,
- výsledek hospodaření běžného období v rozvaze se upraví o totéž, takže rozvaha
  dál bilancuje.

Upravují se jen doklady zaúčtované od začátku období do data **Sestaveno k**.
Doklad, jehož odklad už je v deníku (zaúčtovaný krok uzávěrky k tomuto dni,
rozpuštění z minulého roku, faktura rozúčtovaná rovnou na 381/384 nebo ruční
interní doklad k faktuře), se znovu neupravuje.

Hotové je ale jen to, co deník nese s datem nejpozději k **Sestaveno k**. Zápis
zaúčtovaný s pozdějším datem v deníku k tomuto dni není, a výkaz s volbou ho proto
bere jako nezaúčtovaný a započte z něj uplynulou část. Typicky jde o deník převzatý
z jiného programu (POHODA), který rozpuštění časového rozlišení za celý rok nese
k 31. 12. a odpisy k posledním dnům měsíců i po dni výkazu:

- **zápis rozpuštění 381 nebo 384** (MD 5xx / D 381, MD 384 / D 6xx) kryje dobu od dne
  po předchozím zápisu téže řady (stejné číslo dokladu) do svého data. Bez předchozího
  zápisu kryje zápis k poslednímu dni období celé období, jiný zápis měsíc svého data.
  Do výkazu jde poměrná část podle dnů do **Sestaveno k** včetně, stejně jako v kroku
  uzávěrky. Zápis za jediný měsíc se započte až po uplynutí měsíce, stejně jako měsíční
  položka agendy Časové rozlišení. Příklad: rozpuštění 36 500 Kč k 31. 12. se k 27. 11.
  započte z 331/365, tedy 33 100 Kč,
- **zápis odpisu** (MD 551 / D oprávky) se započte za uplynulé celé měsíce kryté doby,
  stejně jako průběžný odpis karty: roční odpis k 31. 12. k 27. 11. za deset měsíců,
  měsíční odpis za listopad k 27. 11. ještě ne,
- **položka agendy Časové rozlišení** a **karta majetku**, jejichž rozpuštění nebo
  odpis roku je zaúčtovaný zápisem s pozdějším datem, se počítají jako nezaúčtované
  podle svého plánu. Platí to i pro položku, kterou tento zápis dokončil, a pro položku
  ukončenou zápisem s pozdějším datem (do výkazu jde rozpuštění do **Sestaveno k**).
  Položka s ruční metodou (typicky převzatá z jiného programu) plán nemá: z jejího
  zápisu s pozdějším datem se započte poměrná část doby, kterou kryje, stejně jako
  u zápisu mimo agendu. Položka ukončená do data výkazu se neupravuje,
- zápis s jinými účty (DPH, závazek, smíšený zápis) se neupravuje.

Úpravy se přičtou k týmž účtům jako zápis (včetně analytik), protiúčet 381, 384 či
oprávky se upraví o totéž a rozvaha dál bilancuje. Výkaz k poslednímu dni období
a výkaz bez volby jsou beze změny. Účet nákladu či výnosu je ten,
na který doklad zaúčtoval řádek, včetně analytik účtotvorné dimenze. Stejné
pravidlo platí pro sloupec **Minulé období** k jeho konci.

Stejná volba započte i účetní odpisy majetku. Odpis celého roku zaúčtuje krok
uzávěrky **Odpisy majetku** (nebo tlačítko na stránce Majetek) k poslednímu dni období, průběžná výsledovka by tak během roku
odpisy neobsahovala. S volbou se k datu **Sestaveno k** ukáže odpis za uplynulé
celé měsíce (k 15. 10. za období do září, k 31. 10. i za říjen):

- počítá se z ročního účetního odpisu karty, stejně jako v kroku uzávěrky; u
  rovnoměrných účetních odpisů po měsících od měsíce po zařazení do užívání,
  u účetních odpisů podle daňových rovným dílem na měsíce, ve kterých karta v roce
  odpisuje,
- v nákladech je na účtu odpisů (551, případně podle nastavení předkontace odpisů),
  v rozvaze sníží majetek přes oprávky karty a výsledek běžného období se upraví
  o totéž,
- karta, jejíž odpis roku už v evidenci je (zaúčtovaný krok, odpis při vyřazení,
  odpis převzatý z jiného programu), se znovu neupravuje, pokud ho deník nese
  s datem nejpozději k **Sestaveno k**; s pozdějším datem viz výše. Rok uzavřený
  původním programem se neupravuje vůbec.

U neziskové organizace se při průběžném odpisu nepromítá rozpuštění investičního
zdroje (901), které zaúčtování odpisu v uzávěrce doprovází.

Do deníku se nic nezapisuje a uzávěrka zůstává stejná. Nad výkazem je poznámka
s částkami na 381 a 384, počtem upravených dokladů, průběžnými odpisy, uplynulou
částí zápisů s pozdějším datem a změnou výsledku hospodaření, totéž je v záhlaví PDF
a XLSX.

Volba je i na záložkách **Účet 710 (po účtech)** a **Účet 702 (po účtech)**. Tabulka
po účtech pak vypadá, jako by úpravy byly zaúčtované k datu výkazu: jsou přímo
v obratu měsíce, obratu od začátku období a konečném stavu dotčených účtů (náklady
a výnosy, 551, 381, 384, oprávky) včetně analytik a součty, mezisoučty i výsledek
hospodaření je obsahují. Upravený účet je označený barvou a značkou, poznámka pod
tabulkou vysvětluje, že úprava v deníku není. Výsledek je stejný jako ve výkazu
s volbou, rozvaha po účtech bilancuje. Stejně vypadá export PDF a XLSX po účtech.

Volba je ve výchozím stavu zapnutá; výchozí stav lze změnit v Předvolbách zobrazení
(`Profil → Předvolby zobrazení`). Aplikace si ji pak pamatuje pro každého uživatele a platí
společně pro výsledovku v obou členěních, rozvahu i pohledy po účtech. Výkaz za hodnotu dimenze
a výkazy podle vyhlášky 504 ji neuplatní. Podání účetní závěrky, přiznání
k dani z příjmů, uzávěrka ani kontroly ji nepoužívají nikdy.

### 58.7.8 Průběžné ocenění zásob

Firma se skladem účtuje zásoby **způsobem B** ([§ 37.12.1](37_Sklad.md#37121-zapnuti-modulu)):
nákup zboží a materiálu jde rovnou do nákladů (501, 504) a účty zásob 112, 132 a 123
zaúčtuje až krok uzávěrky **Zásoby** k rozvahovému dni ([kap. 72](72_Uzaverka.md#7248-krok-9-zasoby)).
Průběžná výsledovka proto ukazuje v nákladech i zboží a materiál, které ještě leží na skladě,
a výsledek hospodaření je během roku nižší, než bude po uzávěrce. Zásoby do výkazu ručně
připočítávat nemusíte.

Volba **Průběžné ocenění zásob** výkaz k datu **Sestaveno k** sestaví tak, jako by k tomu dni
proběhl krok **Zásoby**:

- stav zásob po druzích se vezme ze skladové evidence k datu **Sestaveno k** stejně jako v kroku
  uzávěrky a v sestavě **Ocenění k datu** (vážený průměr, při zapnutém účetním FIFO zbylé vrstvy
  FIFO): materiál na 112 proti 501, zboží na 132 proti 504, výrobky na 123 proti 583,
- inventurní manka od začátku období do data výkazu se přeúčtují na 549, přebytky na 648,
  stejně jako v kroku uzávěrky,
- výsledek hospodaření běžného období v rozvaze se upraví o totéž, takže rozvaha dál bilancuje.

Úprava doplní účet zásob na stav ze skladové evidence: o kolik se stav zásob k datu výkazu
liší od zůstatku účtu zásob v deníku k tomu dni, o tolik se změní účet zásob a opačně náklad
(501, 504, 583). Při otevření roku se počáteční stav zásob rozpouští do nákladů, účet zásob je
pak nulový a úprava je celý stav zásob, přesně jako zápis kroku. Nese-li účet zásob ještě
počáteční stav (například počáteční stavy převzaté bez rozpuštění), výkaz ho rozpustí zároveň,
takže v nákladech je počáteční stav, nákupy a odečtený stav ke dni výkazu.

Příklad: počáteční stav zboží 500 Kč rozpuštěný do 504, nákup 1 000 Kč, na skladě k 30. 6. zboží
za 900 Kč. Výsledovka bez volby má v 504 náklad 1 500 Kč, s volbou 600 Kč a výsledek je
o 900 Kč vyšší.

Výkaz se neupravuje, když je období uzavřené nebo krok **Zásoby** za toto období už proběhl;
zásoby pak nese deník. Běží-li převzetí skladové historie nebo import počátečních stavů, je
skladová evidence k datu výkazu neúplná a výkaz místo stavu zásob ukáže upozornění, že ocenění
není k dispozici. Stejně upozorní na zápornou hodnotu zásob nebo chybějící kontaci kroku.

Volba se nabízí jen firmě se zapnutou skladovou evidencí v podvojném účetnictví, která účtuje
zásoby způsobem B; jinde se přepínač nezobrazí. Je nezávislá na volbě **Průběžné časové
rozlišení a odpisy**, obě mohou být zapnuté zároveň. Do deníku se nic nezapisuje. Nad výkazem
je poznámka se stavem zásob po druzích, inventurními rozdíly a změnou výsledku hospodaření,
totéž je v záhlaví PDF a XLSX. Sloupec **Minulé období** se upraví stejným pravidlem k jeho
konci (rok s provedeným krokem Zásoby beze změny).

Volba je na výsledovce v obou členěních, v rozvaze, na záložkách **Účet 710 (po účtech)**
a **Účet 702 (po účtech)** a v [Měsíčním přehledu](63_Mesicni_report.md). V pohledu po účtech je
úprava přímo v obratech a konečném stavu dotčených účtů a upravené účty jsou označené stejně
jako u průběžného časového rozlišení. **Odhad do konce roku** začíná výsledkem k datu včetně
ocenění zásob.

Volba je ve výchozím stavu zapnutá; výchozí stav lze změnit v Předvolbách zobrazení
(`Profil → Předvolby zobrazení`). Aplikace si ji pak pamatuje pro každého uživatele. Výkaz za
hodnotu dimenze a výkazy podle vyhlášky 504 ji neuplatní. Podání účetní závěrky, přiznání
k dani z příjmů, uzávěrka ani kontroly ji nepoužívají nikdy.

## 58.8 Související kapitoly

- [Výsledovka - účelová](59_Vysledovka_ucelova.md) - stejný celkový výsledek, jiná struktura provozních nákladů
- [Rozvaha](57_Rozvaha.md) - mapování účtů a rozvaha po účtech
- [Obratová předvaha](56_Obratova_predvaha.md)
- [Daň z příjmů](43_Dan_z_prijmu.md) - náhled přiznání, ze kterého vychází odhad do konce roku
- [Uzávěrka](72_Uzaverka.md) a [Majetek](28_Majetek.md)
