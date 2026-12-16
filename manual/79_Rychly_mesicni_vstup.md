# 79. Rychlý měsíční vstup

> Jak na jedné stránce zadat měsíční mzdy, přesčasy, odměny a příplatky všem
> zaměstnancům najednou, bez otevírání každého vztahu zvlášť. Pro mzdové
> účetní před spuštěním mzdového běhu.

## 79.1 Kdy to potřebujete

- Začíná zpracování mezd za měsíc a potřebujete zadat základní mzdy, odměny
  a bonusy.
- Zaměstnanec pracoval přesčas a chcete ho zadat hodinami nebo částkou.
- Firma nevede docházku a příplatky za noc, víkend, svátek nebo ztížené
  prostředí zadáváte ručně.
- Import z docházkového systému přinesl hodnotu, kterou potřebujete ručně
  přepsat.
- Mzdový běh hlásí, že pravidelná složka nemá za měsíc vstup.

Do měsíčního postupu patří po absencích, docházce a cestovních náhradách
a před mzdovým během (viz [§ 75.4](75_Uplne_mzdy.md#754-krok-za-krokem-zpracovani-mzdoveho-mesice)).

## 79.2 Než začnete

1. **Pracovní vztahy** účinné ve zpracovávaném měsíci (`Mzdy → Zaměstnanci`).
   Stránka ukazuje tytéž vztahy, které zahrne mzdový běh za měsíc, včetně
   plánovaného vztahu s nástupem v tomto měsíci nebo dřív, ještě než se nástup
   potvrdí. Bez nich stránka ukáže **V tomto měsíci nejsou účinné pracovní vztahy**.
2. **Mzdové složky** firmy (`Mzdy → Mzdové složky a vstupy`).
3. **Absence a docházka** za měsíc zapsané a rozhodnuté. Nabídnutá mzda se
   o ně krátí.
4. **Pracovní kalendář** přiřazený vztahu, chcete-li zadávat přesčas hodinami,
   a **schválený průměrný hodinový výdělek** za čtvrtletí.
5. **Oprávnění** zapisovat mzdové vstupy. S právem mzdové vstupy schvalovat
   se řádky ukládají rovnou jako schválené.
6. Podklad pro každý zadaný údaj.

## 79.3 Krok za krokem: měsíční mzdy a odměny

U vztahu s výslovně zvoleným hodinovým odměňováním se nenabízí měsíční
základ z dřívější sjednané mzdy ani výpočet dosažené mzdy za přesčas
z tohoto základu. Samostatný **Náhled hodinové mzdy / odměny** používá
schválené skutečné hodiny, účinné sazby a doložené příplatkové vrstvy
([§ 79.8.1.2](#79812-vypocet-hodinove-mzdy-a-dolozeni-naroku)). Původní
vztahy bez přepnutí na hodinový režim a jejich hotové částkové vstupy
se zpracovávají jako dosud.

1. Otevřete `Mzdy → Rychlý měsíční vstup` (nadpis stránky **Rychlý měsíční
   vstup mezd**). Ověřte firmu a nahoře v poli **Mzdové období** měsíc.
2. Zkontrolujte pruhy nad tabulkou. Pruh **Navrženo, neuloženo** upozorňuje,
   že základní mzda v přerušovaně orámovaných polích je jen návrh ze
   sjednaných podmínek; mzdový běh ji nevidí, dokud ji neuložíte.
3. Hledáte-li konkrétního člověka, napište jméno nebo osobní číslo do pole
   hledání nad tabulkou.
4. U každého zaměstnance, u kterého se něco mění, zkontrolujte nebo přepište
   **Základní mzda** (u dohody **Základní odměna z dohody**, u společníka
   **Závislý příjem společníka**, u statutára **Odměna za výkon funkce**)
   a doplňte **Bonus / odměna**.
5. Pokud složka v měsíci není, zadejte **0**. Prázdné pole neznamená nulu.
   Trvající vztah bez příjmu zadejte s 0 Kč u základní mzdy; podá se za něj
   nulové hlášení JMHZ. U agentury s mnoha dohodami použijte **Dohody bez
   příjmu v měsíci**. Aplikace vypíše možné dohody ze všech stránek.
   Zaškrtněte ty, u kterých jste ověřili, že v měsíci skutečně nebyla práce
   ani nárok na odměnu. **Uložit a schválit 0 Kč (N)** uloží nulu vybraným.
6. Porovnejte **Součet za období** pod tabulkou se zdrojovým podkladem.
7. Klikněte na **Uložit měsíční podklady** (nebo v pruhu nahoře na **Uložit
   a schválit vše (N)**, bez práva schvalovat **Uložit vše (N)**). Uloží se
   celá rozepsaná sada ze všech stránek.
8. Klikněte na **Přejít na mzdový běh** (otevře běh za zvolené období)
   a mzdy spočítejte nebo přepočítejte (viz [Mzdové běhy](80_Mzdove_behy.md)).

**Jak poznáte, že je hotovo:** Objeví se hláška **Měsíční podklady byly
bezpečně uloženy.**, pruh **Navrženo, neuloženo** zmizí a pole mají ikonu
stavu **Schváleno** (bez práva schvalovat **Koncept**, který musí ještě někdo
schválit).

> [!TIP]
> Má-li vztah pravidelnou složku (typicky převzatou měsíční mzdu) bez vstupu
> za tento měsíc, ukáže se pruh **Pravidelná mzdová složka bez vstupu za
> tento měsíc**. Klikněte na **Vytvořit a schválit vstupy z pravidelných
> složek (N)** (bez práva schvalovat **Vytvořit vstupy z pravidelných
> složek (N)**). Mzda se při tom krátí o schválené nepřítomnosti.
> Pokud jsou v celofiremním přehledu zároveň navržené mzdy z karet vztahů,
> **Připravit a schválit podklady za měsíc** zpracuje obojí jednou akcí.

U hodinové DPP nebo DPČ s jednou účinnou sazbou zadejte **Odpracováno** a
případně počet odpracovaných dnů. Pokud jste ověřili, že v měsíci nevznikly
příplatky, nepřítomnosti ani překážky v práci, klikněte na **Uložit a schválit
hodiny**. Akce současně schválí souhrn pro JMHZ. Pro další kontrolu použijte
**Uložit bez schválení** a rozbalte podklady příplatků nebo souhrn pro JMHZ.
Při zjištěné výjimce se příslušné podklady otevřou. Pokud se hodiny uložily
a schválení selhalo, panel ukáže oba stavy a dovolí zkusit schválení znovu.

Pokud se mzda počítá z denních záznamů, zadejte v **Jednoduchém vstupu**
přímo u zaměstnance datum, začátek, konec a případnou přestávku. Uložený
záznam najdete pod **Zadanými záznamy** a můžete ho tam upravit. U už
schválené docházky nejprve klikněte na **Opravit docházku**. Zadejte důvod,
znovu otevřete docházku zaměstnance a záznam
doplňte ve stejném formuláři.
Pokud jsou údaje úplné a v měsíci nebyly nepřítomnosti ani překážky v práci,
můžete tam rovnou použít **Schválit hodiny**. Pokud potřebujete plnou
mřížku docházky, **Otevřít docházku** vás přenese ke stejnému člověku a
období a **Zpět k zadání hodin** obnoví váš výběr.

Máte-li hodiny v Excelu, použijte **Importovat docházku z Excelu**. Otevře se
import za stejné mzdové období, v němž lze stáhnout šablonu XLSX. Pro
evidovanou hodinovou dohodu vyplňte jméno, druh vztahu, odpracované hodiny
a případně dny. V **Souhrnu a použití** zvolte **Převzít hodiny DPP a DPČ pro
výpočet ze sjednané sazby**. Schválené hodiny pak mzdový běh ocení sazbou
z karty vztahu. Výsledek importu nabídne návrat ke kontrole hodin.

### 79.3.1 Přepočet importované odměny ze sjednané sazby

Pokud už máte v otevřeném měsíci z importu docházky souhrn hodin a odměnu
za DPP nebo DPČ, můžete přejít na výpočet ze sjednané hodinové sazby přímo
v měsíčním vstupu.

1. Vyberte mzdové období. V **Jednoduchém vstupu** zvolte ve filtru
   **Dohody z importu docházky**. Tlačítko **Přepočítat z hodin** najdete
   u dohody také v tabulce.
2. Zkontrolujte hodiny, dny, sazbu a označení dohody podle podkladů.
   Porovnejte **Odměnu z importu** s **Odhadem základní odměny**.
   Pokud sazbu zadáváte, dialog ukáže, od kdy bude platit.
3. Pokud v měsíci nebyly přesčasy, příplatky, nepřítomnosti ani překážky
   v práci, klikněte na **Nahradit import a schválit**. Aplikace nahradí
   původní částku z importu a schválí hodiny pro výpočet. Při zpracování
   více dohod použijte **Schválit a další dohoda**.
4. Pokud dialog najde rozpor nebo výjimku, otevřete z něj příslušné
   podklady a dořešte je. Výslednou odměnu zkontrolujte v **Mzdových bězích**
   po výpočtu za zvolené období.

## 79.4 Krok za krokem: přesčas

1. V řádku zaměstnance přepněte malým přepínačem **h / Kč** způsob zadání.
   Volba platí jen pro ten řádek.
2. V režimu **h** zadejte počet přesčasových hodin. Aplikace pod polem ukáže
   rozdělení: „Z toho dosažená mzda … a příplatek za přesčas …“.
3. V režimu **Kč** zadejte celkovou částku přesčasu.
4. Uložte jako v [§ 79.3](#793-krok-za-krokem-mesicni-mzdy-a-odmeny).

**Jak poznáte, že je hotovo:** Pole přesčasu má ikonu stavu **Schváleno**
nebo **Koncept** a v náhledu hrubého příjmu je přesčas započtený.

> [!WARNING]
> Přesčas zadejte buď tady, nebo v docházce, nikdy obojím. Jeden přesčas
> nelze vykázat dvakrát; schválení docházky ani uložení vstupu ho podruhé
> nepřijme.

Hodiny přesčasu v měsíčním hlášení (odpracované hodiny a z toho přesčas)
i odpracovaná doba pro průměrný výdělek se berou ze schválené docházky.
Přesčas zadaný jen tady v docházce chybí, proto mzdový běh před schválením
zobrazí varování se jménem osoby, hodinami z rychlého vstupu a z docházky
a odkazem na docházku měsíce. Správný postup: hodiny přesčasu tady vymažte
a přesčas zapište do docházky; její schválení dosaženou mzdu i příplatek
založí samo. Varování potvrďte jen tehdy, když platíte přesčas odpracovaný
v jiném měsíci.

## 79.5 Krok za krokem: zákonné příplatky a další složky

1. Klikněte na **Zadat i příplatky**. Odkryjí se sloupce pro noční práci
   (§ 116), sobotu a neděli (§ 118), práci ve svátek (§ 115) a ztížené
   prostředí (§ 117) a otevře se nabídka sloupců.
2. Zadejte počet hodin za měsíc, u ztíženého prostředí i počet ztěžujících
   vlivů. Částku aplikace dopočte a ukáže u pole.
3. Chcete-li zadávat i další mzdové složky, zaškrtněte je v nabídce
   **Složky**. Předvolba **Kompaktní** vrátí výchozí stav, **Kompletní
   přehled** přidá každou složku, která má v měsíci hodnotu.
4. Uložte jako v [§ 79.3](#793-krok-za-krokem-mesicni-mzdy-a-odmeny).

**Jak poznáte, že je hotovo:** U pole příplatku je dopočtená částka a po
uložení ikona stavu. Pole, do kterého zadat nejde, ukazuje **Nedostupné**
a důvod najdete v popisku po najetí myší nebo v pruhu **Proč některé
příplatky nejde zadat**.

U hodinově odměňovaného vztahu se příplatky počítají z docházky, nové ruční
příplatky zde nezadáváte. Dříve zadaný ruční příplatek odeberte vymazáním
hodin a uložením změny. Kolizi ohlásí kontrola před zahájením běhu se jménem
a odkazem na vstup. Pokud už vstup zamkl neschválený běh, nejdřív běh zrušte,
vstup opravte a začněte z opravených vstupů.

## 79.6 Krok za krokem: úprava hodnoty z importu

1. Najděte buňku se šipkou dolů (hodnota z importu, například z docházky).
2. Přepište částku. Buňka dostane ikonu tužky a popisek „Z importu X,
   přepsáno na Y“.
3. Chcete-li přepis zrušit, klikněte na **Vrátit na hodnotu z importu**.
   Rozmyslíte-li si to, klikněte na **Ponechat ruční přepis**.
4. Uložte.

**Jak poznáte, že je hotovo:** Po uložení platí v buňce ruční hodnota
s ikonou tužky, nebo po vrácení znovu hodnota z importu se šipkou dolů.

## 79.7 Když něco nejde

<!-- cols: 32 34 34 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| Řádek je jen ke čtení a u jména je štítek **Mzda uzavřena** | Mzdový běh za měsíc je schválený, zaúčtovaný, připravený k úhradě, vyplacený nebo uzavřený | U běhu klikněte na **Vyžádat opravu**; běh čekající na opravu podklady přijímá (odkaz **Otevřít mzdové běhy**) |
| Nad tabulkou je **Mzdy za měsíc jsou uzavřené** | Celý měsíc je ke čtení | Přes **Otevřít mzdové běhy** přejděte k případné opravě |
| Základní mzda není nabídnutá, pole čeká na ruční zadání | Chybí pracovní kalendář, o absenci se ještě nerozhodlo, nemoc nemá zmrazený výpočet náhrady, nebo si evidence odporuje | Doplňte kalendář a rozhodněte o absenci, nebo zadejte mzdu ručně |
| „Pracovní vztah trvá jen část měsíce. Zadejte potvrzenou základní mzdu ručně.“ | Nástup, ukončení nebo přerušení v průběhu měsíce | Zadejte skutečnou částku za zpracovávané období |
| „Hodiny lze použít až po schválení průměrného hodinového výdělku.“ | Chybí schválený průměr | Zadejte přesčas celkovou částkou, nebo nechte průměr schválit |
| Hodinový přesčas se nenabízí | Dohoda, společník, statutár, mzda sjednaná s přihlédnutím k přesčasu, nebo chybí kalendář | Zadejte celkovou částku |
| Pole s ikonou řetězu je jen ke čtení | Hodnotu spravuje jiný vstup (pravidelná složka, docházka) | Změňte ji v `Mzdy → Mzdové složky a vstupy` (odkaz **Otevřít mzdové vstupy**) |
| Příplatek je **Nedostupné** s důvodem „už vznikl ze schválené docházky“ | Vyplatil by se dvakrát | Upravte docházku, ne rychlý vstup |
| Příplatek za svátek je **Nedostupné** | U vztahu není sjednaná zásada pro svátek | Doplňte ji na kartě pracovního vztahu v části **Zásady zákonných příplatků (§ 114–118)** |
| Pole je červeně označené | Chybí hodnota, špatný formát, záporné číslo nebo překročený limit | Opravte pole podle zprávy u něj; ostatní řádky se uloží |
| Uložení selhalo, protože vstup mezitím změnil jiný uživatel | Souběžná změna | Klikněte na **Obnovit** (nebo **Obnovit aktuální podklady**), změny zkontrolujte a uložte znovu |
| „Mzdové vstupy za toto období se nenačetly.“ | Načtení selhalo | Nezadávejte vstupy znovu, nejdřív zopakujte načtení, ať nevzniknou duplicity |

## 79.8 Podrobnosti a pravidla

### 79.8.1 Co stránka ukazuje

U každého zaměstnance se zobrazí jméno, maskované rodné číslo, typ vztahu,
základní mzda nebo odměna ze vztahu, přesčas a bonus či další odměna.
Pracovní poměr, DPP, DPČ, závislý příjem společníka a odměna za výkon funkce
zůstávají v samostatných řádcích a nesloučí se. Štítek druhu vztahu a vlastní
popisek pole základu mají jen vztahy, které nejsou běžným pracovním poměrem
(DPP, DPČ, zaměstnání malého rozsahu, odměna za výkon funkce, příjem
společníka).

Hledání podle jména nebo osobního čísla prohledá celý měsíc, ne jen
zobrazenou stránku, a nezáleží na velikosti písmen ani na diakritice.
Stránkování i počet řádků se pak týkají jen výsledku. Hledaný text zůstává
v adrese stránky, takže ho lze sdílet odkazem. Rozepsané změny hledání
nezruší a uloží se i tehdy, když řádek aktuální hledání nevrací.

**Náhled hrubého příjmu** se přepočítává okamžitě. Další existující mzdové
vstupy jsou v něm zobrazené samostatně. Do náhledu vstupují všechny složky
zařazené jako zdanitelný příjem včetně nepeněžních. Osvobozené náhrady
a jiné složky mimo hrubý příjem se zobrazí zvlášť a do součtu se nepřičtou.
Složka s neuzavřeným daňovým zařazením vytvoří ruční kontrolu. Jde jen
o náhled hrubých složek; pojištění, daň, srážky a čistou mzdu spočítá až
mzdový běh. U hodinově odměňovaného vztahu s úplným náhledem hodinové mzdy
připočte náhled i hodinovou mzdu, dokud z ní nevznikl mzdový vstup (vzniká
uzamčením podkladů běhu); popisek pod částkou uvede, kolik z ní je náhled
hodinové mzdy. Neúplný hodinový náhled se nepřičítá.

**Součet za období** pod tabulkou sčítá všechny vztahy měsíce (při hledání
všechny nalezené), ne jen zobrazenou stránku, a započítá i rozepsané změny.
Hlavička, sloupec se jménem a součtový řádek zůstávají při posouvání na očích.

Upozornění, která by se opakovala u mnoha řádků, stojí jednou v pruhu nad
tabulkou: kolik řádků má hodnotu spravovanou jiným vstupem (s odkazem
**Otevřít mzdové vstupy**), u kterých lidí chybí rodné číslo (jméno otevře
kartu osoby) a u kolika vztahů nejde přesčas zadat v hodinách. Na počítači
stojí poslední věta v hlavičce sloupce **Přesčas**, v buňce je přepínač hodin
jen neaktivní. V řádku zůstává jen ikona stavu u pole (**Koncept**,
**Schváleno**, **Uzamčeno**, **Jiný vstup**) s vysvětlením v popisku.

Docházka není povinná. Formulář ukládá měsíční podklady samostatně pro každý
pracovní vztah a schválené ani uzamčené vstupy nikdy nepřepisuje.

### 79.8.1.1 Doložené odpracované hodiny

U vztahu s hodinovým odměňováním v daném měsíci otevřete podklad odpracované
doby přímo z jeho řádku. Panel ukazuje stav měsíce a vybraný zdroj. Hodinová
odměna se počítá z denních záznamů docházky nebo z doloženého ručního souhrnu.
V měsíci s jednou účinnou verzí podmínek můžete do ručního souhrnu **Převzít
hodiny z importu**. Zkontrolujte je podle podkladu a potvrďte změnu zdroje.
Prázdné dny a přesčasy zůstanou prázdné. Z importu se nepřebírá hodinová sazba.
Pro celý pracovní vztah a měsíc se používá jediný zdroj. Měsíčně odměňovaný
vztah panel nemá.

1. Zadejte dobu jako **H:MM** nebo desetinné hodiny, například `7:30`,
   `7,5` či `7.5`. Desetinný zápis má nejvýše tři místa a pod polem se
   ukáže převod na hodiny a minuty (`7.30` je 7,3 h, tedy 7:18, ne 7:30).
   Prázdné pole není nula; neodpracovaný měsíc potvrďte výslovným `0`.
2. Do pole **Hodiny včetně přesčasu** zadejte celkový počet skutečně odpracovaných hodin.
   Údaj **Z toho přesčas** přesčas pouze rozlišuje a k celku se znovu nepřičítá.
   Neznámý přesčas ani počet odpracovaných dnů nevyplňujte nulou.
3. Při změně podmínek v měsíci vyplňte hodiny zvlášť pro jednotlivé úseky.
   Úsek musí ležet v trvání vztahu a jedné účinné verzi podmínek; úseky se
   nesmějí překrývat a musí bez mezer pokrýt celé trvání vztahu v měsíci;
   při mezeře aplikace vypíše chybějící dny. Dny bez práce zahrňte do úseku
   s `0`. Rozvržený fond se za skutečně odpracované hodiny nedoplňuje.
4. Při prvním zadání souhrnu,
   kdy měsíc nemá předchozí ruční revizi ani jiný zdroj, je důvod
   nepovinný; v historii se zápis ukáže jako **Prvotní zadání souhrnu**.
   Povinný je při opravě uloženého souhrnu a při náhradě zdroje. Jestliže
   už měsíc obsahuje docházku nebo souhrn importu, výslovně potvrďte
   nahrazení zdroje. Chybu v hodinách úseku panel ukáže přímo u úseku
   a vadné pole orámuje.
   Původní evidence zůstane zachovaná, ale její hodiny se k ručnímu
   souhrnu nepřičtou.
5. Souhrn uložte a doplňte podklady příplatků ve stejném panelu. U DPP
   a DPČ v běžném měsíci zkontrolujte souhrn JMHZ a klikněte na **Potvrdit
   JMHZ a schválit docházku**. Jestliže byla nepřítomnost nebo překážka
   v práci, otevřete **celé schválení v docházce** a doplňte údaje tam.
   U pracovního poměru použijte **Schválit v docházce**. Zápis vyžaduje
   právo zapisovat docházku, schválení právo schvalovat docházku.
   Schválený měsíc před opravou znovu otevřete s důvodem. Každá změna uchová
   původní revizi. Schválení docházky připravuje podklady k výpočtu mezd
   a hlášení JMHZ; samotné hlášení odesíláte až z podání.

Schválení samotných hodin nevytváří příplatky. Pokud existují vypočtené
příplatky nebo pohotovost z původního zdroje, změnu zdroje nejprve vyřešte
opravou těchto vstupů. Má-li měsíc ze souhrnu importu nestornované mzdové
vstupy z téhož importu docházky (náhrady nebo částky), zdroj hodin nelze
změnit, dokud je v Mzdových vstupech nestornujete; jinak by se vyplatily
vedle hodin z nového zdroje. Souhrn importu nelze obnovit, pokud měsíc mezitím
dostal denní záznamy docházky.

Měsíční souhrn nedokládá rozložení práce do konkrétních směn a týdnů.
Kontroly, kterým takový rozpad chybí, si vyžádají ruční posouzení;
původní nahrazené zápisy nepoužijí. Roční limit DPP a průměrný rozsah
DPČ ověří z přesného celku aktuálního schváleného ručního souhrnu,
i když tento souhrn nemá potvrzené JMHZ. Neznámý či neschválený podklad
se nepočítá jako nula. Automatický nárok na dovolenou a počet směn pro
stravenkový příspěvek nadále potřebují vlastní důkazy o směnách či dnech.
Před schválením navazujícího nároku doplňte požadovanou evidenci nebo
doložené ruční posouzení.

### 79.8.1.2 Výpočet hodinové mzdy a doložení nároků

Ve sloupci **Hodiny** nebo v kartě osoby na mobilu klikněte na tlačítko
**Zadat hodiny**, případně **Upravit hodiny**, **Ověřit hodiny** nebo **Zobrazit hodiny** podle jejich stavu.
Boční panel se otevře u vybraného zaměstnance a po zavření zůstanete na
stejném místě v tabulce. Ve filtru **Stav podkladů hodin** přepnete na chybějící
hodiny, podklady ke kontrole, schválené nebo uzavřené. Počty zahrnují všechny
stránky aktuálního výběru.
Tabulka je seřazená podle příjmení. V záhlaví sloupce se zaměstnanci můžete
přepnout na řazení podle **Osobního čísla** nebo **Nástupu** (skutečného,
jinak dne vzniku vztahu); druhým kliknutím obrátíte směr. Zvolené řazení
platí pro všechny stránky seznamu a aplikace si ho zapamatuje.

Pro postupné zadávání zvolte **Jednoduchý vstup**. Nabídne stejný formulář,
výběr osoby a přechod na dalšího zaměstnance ve filtru. U hodinového HPP
se otevře zadání směny: datum, začátek, konec a přestávka. Směnu uložíte
a běžnou docházku schválíte v témže panelu. Pro ručně zpracovanou docházku
můžete přepnout na měsíční souhrn, u hodinové dohody se souhrn nabízí rovnou.
Pokud byly příplatky, zvolte **Zadat příplatky nebo náhrady**. Zadané hodiny
se uloží a otevřou se pole pro příplatky. Pokud hodiny ještě nemáte vyplněné,
formulář vás přesune přímo na jejich zadání.
Po opravě hodin dohody, ke které byly dříve potvrzené nulové příplatky,
vás aplikace před schválením vyzve k novému potvrzení. Pokud ho odmítnete,
hodiny zůstanou uložené a můžete doplnit příplatky. Příplatky zadané k původním
hodinám schválení měsíce nepustí, dokud je v **Zadat příplatky a náhrady**
nepotvrdíte k aktuálním hodinám. Jsou-li hodiny schválené, ale náhled mzdy
není úplný, panel to výslovně uvede a nabídne stejné tlačítko.

Tlačítko **Zadat nepřítomnost** otevře formulář pro vybraného zaměstnance
a měsíc přímo nad zadáním hodin. Nepřítomnost můžete uložit a schválit
ve stejném okně. Po kliknutí na **Zpět k hodinám** zůstanou rozepsané
hodiny, příplatky i odměna ve formuláři.
Pokud zatím chybí průměrný výdělek, nepřítomnost si můžete uložit předem.
Po doplnění a schválení průměru pro správné čtvrtletí schvalte původní záznam.
V sekci **Odměna a pravidelné složky** můžete uložit jednorázovou odměnu.
Část **Minulý měsíc** zobrazuje uložené údaje pro porovnání. Pro částky,
které se mají opakovat, použijte **Pravidelné složky**. Tlačítko otevře
předpisy vybraného pracovního vztahu v okně nad hodinami. Předpis můžete přidat
nebo upravit a vrátit se k rozepsaným údajům tlačítkem **Zpět k hodinám**. Odpracované hodiny,
příplatky, nepřítomnosti a jednorázové odměny zadejte podle skutečnosti v daném
měsíci.

U HPP s měsíční mzdou zůstaňte v **Tabulce**. Zkontrolujte převzaté
měsíční základy, zadejte odměny a další změny a uložte je hromadně.

U hodinové dohody
s jednou sazbou vidíte při psaní orientační odměnu ze sazby. Přesný náhled
po uložení zohlední příplatky, náhrady a případný doplatek do minima.

V části **Náhled hodinové mzdy / odměny** uvidíte rozpad běžné práce,
dosažené mzdy za přesčas, příplatků a náhrad. Pokud se sazba v měsíci měnila,
vidíte hodiny a sazby po účinných úsecích. Nároky se zaokrouhlují za měsíc
a složku.

Firemní volba zaokrouhlení na celé koruny (nahoru nebo matematicky) platí
i pro hodinovou odměnu z DPP a DPČ. Použitá volba se uchovává v podkladu
výpočtu společně s přesnými částkami před zaokrouhlením.

Součet peněžních vstupů v hlavní tabulce není totéž co náhled nových
hodinových nároků. Náhled k němu ručně nepřičítejte: při přípravě běhu
se ověřené hodinové nároky vytvářejí do vstupů automaticky před jejich
uzamčením. Tentýž doložený nárok se při opakování nepřidá podruhé.
Přímým přepsáním měsíčního základu hodinový výpočet nenahradíte.

**Příplatkové vrstvy** dokládáte nezávisle na celkových odpracovaných
hodinách. Pro ruční souhrn vyplňte v panelu **Podklady příplatků hodinové
mzdy / odměny** skutečnou dobu noci, víkendu, práce ve svátek a expozice
ztíženému prostředí včetně počtu vlivů. Prázdné pole znamená neznámé,
`0` potvrzenou nulovou dobu. Tlačítko **V měsíci žádné příplatky** vyplní
u všech úseků nulu u noci, víkendu a práce ve svátku a potvrdí práci bez
ztíženého prostředí; podklad pak uložte. Při prvním zadání u DPP nebo DPČ
můžete stejné údaje rovnou potvrdit tlačítkem **Uložit bez příplatků**.
Doložené nulové nároky náhled
schová pod odkaz **Zobrazit i nulové nároky**. U kladné práce ve svátek uveďte skutečné
sváteční dny a jejich hodiny. U přesčasu nahrazeného volnem obdobně
doložte skutečné dny přesčasové práce; systém je nerozdělí podle
kalendáře ani fondu. Je-li zdrojem denní docházka, její příplatkové
vrstvy se odvozují z této evidence a ručně se k nim nepřičítají.

Sjednání příplatku, náhradního volna nebo zahrnutí práce do mzdy patří
do stávajících **Zásad příplatků** na kartě vztahu. Zahrnutý přesčas
pracovního poměru potřebuje smlouvu, roční rozsah a počáteční čerpání
s dokladem, u vedoucího zaměstnance také doklad jeho postavení.
Zahrnuté příplatky dohody potřebují druh, období, rozsah hodin,
zahrnutou částku a doložené počáteční čerpání. Následné čerpání
počítá evidence nároků; nezadávejte je podruhé jako další příplatek.

**Neodpracované svátky a čerpání volna** vyberte z doložených možností
v témže panelu. Zadejte přesný rozsah; dostupná doba vychází z rozvrhu,
skutečné práce a schválených nepřítomností. Pro placené volno za svátek
vyberte historický nárok a schválenou nepřítomnost **Placené náhradní
volno za práci ve svátek**. Volno za přesčas používá samostatnou
neplacenou nepřítomnost a původní den přesčasové práce. Chybějící
rozvrh nebo nepřítomnost doplňte v jejich agendách, nikoli odhadem
dostupných hodin. Skupinu můžete výslovně potvrdit; potvrzený prázdný
seznam znamená žádný nárok nebo nulové čerpání. Potvrzení k uložení
nutné není: nepotvrzenou skupinu posoudí aplikace automaticky při každém
výpočtu, a vznikne-li v ní nárok, který bez dokladu ocenit nejde, výpočet
ho uvede jako konkrétní blokaci.

Kde nárok v měsíci objektivně vzniknout nemůže, posoudí nulu aplikace
sama a panel u skupiny zobrazí **Posouzeno automaticky** s důvodem:
v měsíci není svátek s hodinovou mzdou nebo žádný svátek nepadá na
rozvrženou směnu ani na pracovní den pravidelného týdenního rozvrhu
v pracovním kalendáři vztahu, případně vztah nemá nevyčerpaný nárok ani
schválenou nepřítomnost náhradního volna. Bez rozpisu směn, bez
pravidelného týdenního rozvrhu nebo při vadném záznamu směny posuďte
neodpracovaný svátek výslovně. Dohodám o provedení práce a o pracovní
činnosti náhrada mzdy za neodpracovaný svátek nepřísluší, takže ji
aplikace nenabízí ani nepožaduje. Běžný měsíc s denní docházkou bez
svátku a bez starších nároků proto nepotřebuje žádné ruční potvrzení.
Ruční souhrn hodin dál vyžaduje doložení příplatkových vrstev; u úseku
s nulovou odpracovanou dobou je aplikace doplní nulou sama. Automatické
posouzení se neukládá jako pevná nula: vyhodnotí se znovu při každém
výpočtu, takže pozdější nárok (například dodatečně schválené náhradní
volno) vyžádá výslovné posouzení. Posouzení se zapíše do podkladu výpočtu
včetně použitého pravidla.

Historický hodinový nárok lze doložit a vypořádat i v pozdějším měsíci,
kdy už vztah přešel na měsíční mzdu. Panel pak nese nadpis **Náhled
historických hodinových nároků**; běžný měsíční základ zůstává samostatně
upravitelný. Pro samotné peněžní vypořádání dřívějšího nároku není
potřeba vymýšlet novou docházku nebo ruční nulový měsíc. Skutečné
čerpání volna ale nadále potřebuje doložený aktuální rozvrh, neodpracovanou
dobu a schválenou nepřítomnost. Volby, jejichž podklad už není platný, se neztratí:
ukážou důvod, proč je nyní nelze použít.

Nevyčerpaný přesčas se po uplynutí lhůty vypořádá příplatkem jen jednou.
Aplikace jej oceňuje schváleným průměrem platným v době přesčasové práce,
nejméně však příslušnou aktuální minimální sazbou. Tento způsob ocenění
je dohledatelný v podkladu výpočtu. U volna za svátek samotné uplynutí
lhůty nevytváří příplatek bez doloženého sjednání jeho peněžní náhrady.

Uložení podkladů příplatků vyžaduje právo zapisovat docházku a aktuální
verzi podkladu; důvod je povinný až při opravě dříve uložené revize.
Jde o vlastní revizi, takže schválené celkové hodiny nemusíte kvůli
doplnění vrstvy znovu otevírat. Podklad se váže na obsah docházky, ne
na její schválení: schválení měsíce ani zápisů uložené podklady
nezneplatní, změna odpracované doby ano. Změněné hranice
sazeb či zásad vyžadují nové doložené rozdělení; původní podklad
zůstává viditelný. Historie ukazuje autora, čas a důvod změny.

Je-li některý nárok neúplný, náhled ho označí a jeho částku neodhadne.
Již doložený základ může zůstat zobrazený, celková částka ale zůstane
neznámá. Výpočet obsahuje také posouzení minima a případný doplatek
podle následující části. Schválení vyžaduje vyřešení konkrétních chyb
podkladů; úplné nároky se uloží do revize běhu a návazných výstupů.

### 79.8.1.3 Minimální mzda a doplatek

V rozbaleném náhledu sledujte **Posouzení minimální mzdy**. Ukazuje
požadovaný příjem podle minima, započitatelnou mzdu či odměnu a
**Doplatek do minimální mzdy**. Rozpis vyloučených položek vysvětluje,
proč se určitý příjem do minima nepočítá. Podklady po účinných úsecích
ukazují skutečně odpracovanou běžnou dobu, stanovenou týdenní dobu
a účinné minimum. Částky určuje server, náhled není další ruční vstup.

Složky `MZDA_HODINOVA_ZAKLAD`, `MZDA_DOSAZENA_PRESCAS`,
`NAHRADA_MZDY_VOLNO_ZA_SVATEK` a `DOPLATEK_MINIMALNI_MZDA` vznikají u vztahu
s hodinovými podmínkami v daném měsíci jen tímto výpočtem, ručně ani importem
je zadat nejde. U ostatních vztahů jsou to běžné složky jako dřív. Vede-li
firma pod stejným kódem vlastní složku s jiným zacházením, hodinový výpočet
se zastaví s chybou a vlastní složku je potřeba v číselníku upravit nebo
ukončit.

**Hodinové posouzení je výchozí.** Používá přesnou dobu běžné práce
bez přesčasu. Kratší sjednaný úvazek nesnižuje hodinové minimum.
Je-li doložená kratší zákonná stanovená týdenní doba, může být
hodinové minimum vyšší; nezaměňujte ji se sjednaným částečným úvazkem.
V **Zásadách příplatků** na kartě vztahu lze stanovenou týdenní dobu
doložit v části minima. Zadejte ji v hodinách s přesností na celé
minuty a uveďte podklad; prázdné pole použije zákonný výchozí režim
serveru. Pole se samo nepředvyplňuje sjednaným kratším úvazkem.
Bez doložení se jako stanovená bere doba ze sjednání a úvazku jen v rozsahu
37,5 až 40 hodin; kratší sjednaná doba (například 20 hodin při úvazku
100 %) je kratší úvazek a minimum se počítá ze 40 hodin.

**Měsíční posouzení** lze zvolit jen u pracovního poměru, také u
zaměstnání malého rozsahu. Potřebuje označení sjednání a doklad
předchozího rozhodnutí: datum rozhodnutí a dobu platnosti. Rozhodnutí
musí být předem doložené a platné pro posuzované úseky. Režim se
nevybírá zpětně podle toho, který dá nižší doplatek. U DPP a DPČ tato
volba není dostupná. Chybějící fond, rozvrh či rozporná týdenní doba
se neřeší odhadem; náhled uvede, co doplnit.

**Započitatelnost není daňové zařazení.** Do minima se nepočítají
například dosažená mzda za přesčas a zákonné příplatky, náhrady mzdy,
pohotovost, odstupné, benefity a nepeněžní plnění. Doložené příplatky
zahrnuté v odměně dohody se odečtou ze započitatelné části; nepřičítají
se podruhé. Vyloučená opravná položka může být záporná. Je to stopa
opravovaného příjmu, nikoli nový započitatelný základ.

U nejednoznačné vlastní prémie, příplatku nebo doplatku otevřete
[editor mzdové složky](91_Mzdove_slozky_a_vstupy.md#9131-zapocteni-vlastni-slozky-do-minimalni-mzdy)
a zkontrolujte **Započtení do minimální mzdy**. Zahrnutí nebo vyloučení
vyžaduje konkrétní odůvodnění. Výchozí či ruční neurčené posouzení
neznamená zahrnutí a může bránit dokončení kontroly. Jednoznačné
zákonné zařazení určuje server a formulář je nedovolí přepsat.

**Potvrzená nula není neznámá hodnota.** Doložený měsíc bez běžné práce
může mít požadované minimum i doplatek nulový; chybějící hodiny se
nulou nenahrazují. U neúplného posouzení náhled neukáže vypočtený
doplatek jako ověřený. Částky vyloučených položek jsou jednotlivé
serverové podklady, jejich prázdný neověřený seznam není potvrzená nula.

Doplatek se počítá z přesného rozdílu a zaokrouhluje nahoru na celé
koruny, aby příjem neklesl pod minimum ani při firemním matematickém
zaokrouhlování ostatních nároků. Při přípravě běhu vzniká spravovaný
vstup doplatku; nepřepisujte jej další ruční částkou. U vypořádání
pouze historických hodinových nároků se minimum aktuální práce
neposuzuje a nevytváří se fiktivní nulová docházka.

Před schválením zkontrolujte také pracovní souhrn JMHZ a ostatní
kontroly běhu. Samotné dokončené minimum nenahrazuje kontrolu podkladů
příplatků, náhrad ani výkazů.

### 79.8.2 Krácení měsíční mzdy o absence

Nabídnutá měsíční mzda je už zkrácená o evidované absence. Mzda přísluší za
vykonanou práci (§ 109 odst. 1 zákoníku práce), takže neodpracovaná doba do
ní nepatří. Poměr se počítá z naplánovaných hodin individuálního rozvrhu, ne
z počtu pracovních dnů: při nerovnoměrném rozvržení by deset zameškaných dnů
vyšlo stejně jako deset jiných dnů téhož měsíce, i když je za nimi jiný počet
hodin. Pod polem je vidět, kolik hodin bylo odečteno a z jakého měsíčního
fondu. Zkrácený úvazek se počítá ze svého vlastního fondu, ne z obecného
čtyřicetihodinového týdne.

Odečtené hodiny nezůstanou nezaplacené. Nahradí je vlastní složka podle
titulu: [náhrada za dovolenou](76_Absence_a_dovolena.md) podle § 222, náhrada
při dočasné pracovní neschopnosti podle § 192, nebo náhrada za jinou placenou
překážku. Dobu krytou dávkou nemocenského pojištění a neplacené volno
zaměstnavatel neplatí. Každá naplánovaná hodina je tak vyplacena právě jednou.

Svátek, který připadl na obvyklý pracovní den, měsíční mzdu nekrátí (§ 115
odst. 3 zákoníku práce): měsíční mzda ho pokrývá, a proto je součástí fondu,
ze kterého se krátí. Například v červenci 2026 (svátek 6. 7.) se odpracovává
176 hodin, ale mzda se krátí poměrem k fondu 184 hodin. Stejný fond platí pro
dosaženou mzdu za přesčas a hlásí se v měsíčním hlášení. Výjimkou je svátek
v době nemoci: za ten náleží náhrada podle § 192 odst. 1, takže se ze
základní mzdy odečte, aby nebyl zaplacen dvakrát. Svátek uvnitř celodenní
nepřítomnosti, za kterou mzda ani náhrada od zaměstnavatele nepřísluší
(mateřská, rodičovská, otcovská, ošetřovné, nemoc od 15. dne, neplacené
volno, neomluvená absence), se ze základní mzdy odečte také: zaměstnanec ten
den nepracoval kvůli nepřítomnosti, ne kvůli svátku. Ve svátek v době dovolené
nebo placené překážky se mzda nekrátí.

Když si aplikace jistá není, žádnou částku nenabídne a vyžádá ruční zadání:
chybí pracovní kalendář, o absenci v měsíci se ještě nerozhodlo, nemoc nemá
zmrazený výpočet náhrady, nebo si evidence odporuje. Nabídnout v takové
chvíli celou sjednanou mzdu by vypadalo hotově a nikdo by to už
nezkontroloval.

Při nástupu, ukončení nebo pozastavení v průběhu měsíce formulář
nepředvyplní plnou měsíční mzdu a vyžádá skutečnou částku za zpracovávané
období. Plný měsíční pravidelný předpis v takovém měsíci nepřevezme
automaticky; zůstane v ruční kontrole, dokud není doložené správné časové
rozpočítání. Historický měsíc zachová vztah, který byl tehdy účinný a později
archivován.

### 79.8.3 Přesčas: dosažená mzda a příplatek

Přesčas jde zadat celkovou částkou. Zadání v hodinách je dostupné jen tehdy,
když má vztah pro dané čtvrtletí schválený průměrný hodinový výdělek a pro
měsíc přiřazený pracovní kalendář. Bez nich aplikace hodinovou sazbu
neodhaduje a vyžádá celkovou částku. U závislého příjmu společníka, odměny za
výkon funkce, DPP a DPČ se hodinový přesčas nenabízí; použije se doložená
celková částka nebo odměna.

Přesčas zadaný hodinami se rozdělí na dva různé nároky:

- **dosažená mzda** za odpracované přesčasové hodiny (složka
  `MZDA_HODINOVA`). Počítá se z měsíčního základu děleného fondem hodin daného měsíce, ne
  paušální sazbou;
- **příplatek za práci přesčas** podle § 114 (složka `PRIPLATEK_PRESCAS`).
  Počítá se z doloženého
  průměrného výdělku sazbou z legislativní sady, takže se propíše i sazba
  sjednaná výš než zákonné minimum.

Rozdělení není kosmetika: z mzdového listu musí být vidět, čím byl nárok na
příplatek uspokojen (§ 142 odst. 5 zákoníku práce).

Je-li mzda sjednána s přihlédnutím k práci přesčas (§ 114 odst. 3), přesčas
hodinami zadat nelze, protože příplatek ani náhradní volno nepřísluší. Je-li
u vztahu sjednáno náhradní volno místo příplatku, uloží se jen dosažená mzda
a příplatková část je nulová.

Máte-li přesčas v rychlém vstupu, schválení měsíce docházky s přesčasovými
hodinami se zastaví, a naopak.

### 79.8.4 Zákonné příplatky a další složky

Částku příplatku za noční práci (§ 116), sobotu a neděli (§ 118), práci ve
svátek (§ 115) a ztížené prostředí (§ 117) dopočte aplikace ze schváleného
průměrného výdělku (u § 117 ze základní sazby minimální mzdy) a ze sjednané
sazby. Příplatek, který za měsíc už vznikl ze schválené
[docházky](77_Dochazka_a_smeny.md#7795-zakonne-priplatky-ke-mzde-114-az-118),
tady ručně zadat nejde, protože by se vyplatil dvakrát. Za práci ve svátek
náleží podle § 115 odst. 1 náhradní volno; příplatek jen tehdy, byl-li
sjednán. Stav přepínače **Zadat i příplatky** si aplikace pamatuje; drží-li
některý řádek v měsíci příplatek, sloupce se ukážou samy. Počty vztahů, u kterých
některý příplatek nelze zadat, najdete v sekci **Stav podkladů na této stránce**.
Po rozbalení uvidíte důvod, dotčené zaměstnance a odkaz na doplnění podkladů.

**Další mzdové složky.** Ve výchozím stavu jsou v nabídce **Složky**
zaškrtnuté jen zákonné příplatky. Zaškrtnutím přidáte sloupec pro kteroukoli
další mzdovou složku firmy, třeba `PRIPLATEK_BOZP` z importu docházky. Složky jsou
v nabídce seskupené podle druhu (příplatky a prémie, odměny, hodinová mzda…)
a u každé je vidět, u kolika lidí má v měsíci hodnotu. Volba se pamatuje pro
přihlášeného uživatele.

Zadat lze jednorázové peněžní složky s uzavřeným zdaněním: příplatky, prémie,
odměny, provize, hodinovou a úkolovou mzdu a ostatní. Pravidelné složky,
benefity, náhrady a cestovné nabídka označí **jen přehled**; sloupec je ukáže,
ale mění se v Mzdových vstupech. Základ, přesčas, bonus a zákonné příplatky
mají svá pevná pole, vlastní sloupec nemají.

Buňka ukazuje částku a ikonu zdroje:

- **šipka dolů**: hodnota z importu, například z docházky;
- **tužka**: ruční přepis importované hodnoty;
- **řetěz**: hodnotu spravuje jiný vstup (pravidelná složka, docházka nebo
  více vstupů) a buňka je jen ke čtení. Ikona vede do mzdových složek
  daného vztahu.

### 79.8.5 Importované hodnoty a ruční přepis

Úprava importované hodnoty je ruční přepis. Importní vstup se nemaže ani
nemění. Zůstane jako doklad dávky ve stavu zrušeno a vedle něj vznikne ruční
vstup téže složky a téhož období. Do mzdového běhu i do náhledu jde vždy jen
jeden z nich, takže se částka nikdy nezapočte dvakrát. **Vrátit na hodnotu
z importu** přepis při uložení zruší a platnou se znovu stane hodnota
z importu. Přepsat na nulu jde (zadejte 0); prázdné pole importovanou hodnotu
nesmaže. Uzamčenou hodnotu, kterou už zpracoval mzdový běh, lze změnit jen
opravnou revizí. Schválenou hodnotu může přepsat nebo vrátit jen uživatel
s právem schvalovat mzdové vstupy.

Opakovaný import hodnoty nepřepisuje naslepo. Stejná hodnota je duplicita.
Změněná hodnota rozpracovaného vstupu se aktualizuje na místě a druhý vstup
nevznikne. Schválený vstup import nezmění a rozdíl ohlásí. Ručně přepsanou
hodnotu import ponechá a ve výsledku napíše, kolik hodnot je ručně
přepsaných. Novou hodnotu z importu si přitom zapamatuje, takže **Vrátit na
hodnotu z importu** vrátí tu z poslední dávky.

### 79.8.6 Ukládání, schvalování a stavy

Hromadné uložení vytváří běžné vstupy složek `MZDA_MESICNI`,
`PREMIE_PRIPLATKY`, `ODMENA` a zvolených dalších složek, takže nevzniká souběžná
evidence mezd. Opakované uložení stejného měsíce nevytvoří duplicity.

Uložení a schválení je jeden krok. Má-li přihlášený uživatel právo mzdové
vstupy schvalovat, uloží se rozepsané řádky rovnou jako schválené a mzdový
běh je bez dalšího zásahu přebere. Uživatel bez tohoto práva ukládá koncepty,
které někdo se schvalovacím oprávněním potvrdí později, buď po jednom, nebo
hromadně v mzdových vstupech tlačítkem **Schválit N odpovídajících filtru**.
Ani u pěti set zaměstnanců tedy nemusíte schvalovat řádek po řádku.

Ukládá se celá rozepsaná sada, ne jen zobrazená stránka. Rozepsané změny
přežijí přechod na další stránku a uložení se posílá po dávkách, takže
funguje i pro stovky zaměstnanců. Selhání jednoho řádku neshodí uložení
ostatních. Chybný řádek se vrátí s červeným označením konkrétního pole
a důvodem u něj; ostatní řádky se uloží.

Rozpracované vstupy se mění s kontrolou jejich verze; už zpracovaný nebo
uzamčený vstup formulář nikdy nepřepíše. Kontroluje se i verze pracovního
vztahu, takže po souběžné změně smlouvy formulář vyžádá obnovení.

V otevřeném běhu se uložený vstup projeví po přepočtu. Po uzavření nelze
změnou vstupu přepsat archivovaný výsledek; je nutný opravný postup.

### 79.8.7 Uzavřená mzda

Je-li vztah v mzdovém běhu za měsíc, který je schválený, zaúčtovaný,
připravený k úhradě, vyplacený nebo uzavřený, je jeho řádek jen ke čtení.
V seznamu s otevřenými i uzavřenými řádky poznáte uzavřené podle štítku
**Mzda uzavřena**. U zcela uzavřeného měsíce je informace jednou nad tabulkou
spolu s odkazem **Otevřít mzdové běhy**. Změnu zadáte po kliknutí na
**Vyžádat opravu** u mzdového běhu. Totéž
platí pro ruční zadání v Mzdových vstupech, vytvoření vstupů z pravidelných
složek a první promítnutí vyúčtování pracovní cesty.

### 79.8.8 Formát a kontroly

Částky zadávejte v Kč s nejvýše dvěma desetinnými místy, hodiny s nejvýše
třemi. Prázdná hodnota neznamená nulu; pokud složka v měsíci není, zadejte
**0**. Formulář označí konkrétní chybné pole a rozliší chybějící hodnotu,
neplatný formát, záporné číslo a překročení podporovaného rozsahu (částka do
10 miliard Kč, přesčas do 1 000 hodin, příplatek do 744 hodin, ztěžujících
vlivů 1 až 255). Pokud se uložení nepodaří například proto, že stejný vstup
mezitím změnil jiný uživatel, přesný důvod zůstane viditelný nad formulářem.

Před uložením kontrolujte období, souběžný vztah, znaménko, jednotku
a duplicity. Hromadné zadání zvyšuje riziko záměny osoby, proto porovnejte
součet se zdrojovým podkladem. Časté chyby: vstup v jiném měsíci nebo
u jiného vztahu, duplicitní ruční zadání už importované částky, jednorázová
částka vložená do pravidelné složky a oprava vstupu bez nového výpočtu.
Zdrojovou přílohu nesdílejte mimo oprávněný okruh.

## 79.9 Související kapitoly

- [Úplné mzdy](75_Uplne_mzdy.md): pořadí kroků mzdového měsíce
- [Mzdové složky a vstupy](91_Mzdove_slozky_a_vstupy.md): význam složek, pravidelné vstupy, hromadné schválení
- [Docházka a směny](77_Dochazka_a_smeny.md): příplatky ze schválené docházky
- [Absence a dovolená](76_Absence_a_dovolena.md): absence, které krátí mzdu
- [Mzdové běhy](80_Mzdove_behy.md): výpočet ze zadaných vstupů
- [Mzdové příkazy a úhrady](82_Platby_a_uhrady.md): výplata
