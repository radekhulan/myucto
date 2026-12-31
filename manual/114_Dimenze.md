# 114. Dimenze

> Návod, jak výnosy a náklady členit podle střediska, projektu, vozidla,
> lokality nebo vlastního typu a jak z toho dostat sestavy. Pro účetní
> a manažery firem, které chtějí vědět, kolik který projekt nebo středisko vydělává.

Dimenze jsou analytické členění dokladů a účetních zápisů: středisko, projekt,
vozidlo, lokalita, obchodní případ nebo vlastní typ. Každý doklad i každý řádek
deníku může nést hodnotu každého typu (nejvýš jednu za typ) a sestavy pak ukážou
výnosy a náklady po hodnotách.

Číslo dokladu se přiděluje z číselné řady podle druhu dokladu a nastavení firmy.
Možnosti samostatných řad popisuje [návod k číselným řadám](95_Multi_supplier.md#956-krok-za-krokem-cislovani-faktur).

Dimenze lze doplnit nebo změnit i u zaúčtovaného dokladu, dokud nejsou uzavřené
účetní knihy. V uzavřeném, zkontrolovaném nebo schváleném období se nemění ani
hodnoty dimenzí, jejich rozpady a podíly, ani zakázka či středisko na řádcích.
Stejné hodnoty lze uložit znovu beze změny. Pro opravu nejprve znovu otevřete knihy
v průvodci uzávěrkou. Samotný zámek data v otevřeném období změnu analytiky dovoluje.

Při uzavření knih a otevření nového roku se členění rozvahových zůstatků přenáší včetně kombinací dimenzí
a procentních rozpadů. Počáteční stavy tak zachovávají zůstatky jednotlivých středisek a projektů,
i když je celý účet v součtu nulový. Má-li nový rok už převzatou rozvahu bez dimenzí (převod z jiného systému),
krok ji převezme po účtech a členění zůstatků do nového roku nepřenese. Podrobnosti jsou
v [Uzávěrce](72_Uzaverka.md#7252-krok-11-otevreni-noveho-roku).

## 114.1 Kdy to potřebujete

Kapitolu otevřete, když:

- chcete vědět, kolik vydělal nebo prodělal jednotlivý projekt či středisko,
- potřebujete u dokladů zadat, ke kterému středisku patří,
- sdílíte projekt nebo lokalitu mezi víc firmami skupiny,
- chcete, aby se středisko předvyplnilo samo podle klienta, zakázky nebo dodavatele,
- náklad patří dvěma střediskům a potřebujete ho rozdělit,
- manažer střediska má schvalovat přijaté faktury a účtenky před přijetím,
- chcete vynutit, aby každý náklad a výnos měl středisko,
- chcete, aby středisko určovalo analytický účet (518.100, 518.200).

<!-- cols: 28 42 30 -->
| Kdy | Co udělat | Kde v aplikaci |
|---|---|---|
| jednou při zavedení | Zapnout dimenze a založit typy a hodnoty | `Firma → Nastavení`, box **Dimenze**; `Firma → Dimenze` |
| při práci s doklady | Vybrat dimenze na faktuře, pokladním dokladu, bankovním pohybu | detail a editor dokladu, panel **Dimenze** |
| při nové firmě nebo zakázce | Nastavit výchozí dimenze klienta a zakázky | formulář klienta a zakázky, sekce **Výchozí dimenze** |
| při zavedení bankovního účtu | Nastavit výchozí dimenze účtu pro úroky a poplatky | `Peníze → Bankovní účty`, záložka **Kontace účtů**, sloupec **Výchozí dimenze** |
| při schvalování nákupu | Rozhodnout o dokladu čekajícím na schválení | `Nákup → Ke schválení` |
| po skončení období | Zkontrolovat, kterým řádkům dimenze chybí | `Firma → Dimenze`, záložka **Pravidla**, **Zkontrolovat deník** |
| měsíčně nebo ročně | Zobrazit výsledky po dimenzi | `Grafy → Dimenze`, `Účetnictví → Výkazy po dimenzi` |

## 114.2 Než začnete

1. **Licence.** Dimenze jsou součástí licencovaného účetnictví. Lze je zapnout
   a používat během zkušební doby nebo s platnou licencí, která odemyká účetní
   modul. Po jejím skončení zůstane nastavení firmy uložené, ale dimenze se
   nezobrazí a nelze s nimi pracovat, dokud nebude licence znovu platná.
2. **Oprávnění.** Číselník dimenzí a výběry na dokladech vidí uživatel s právem
   číst účetnictví, měnit je smí uživatel s právem zápisu do účetnictví. Zapnutí
   dimenzí patří k nastavení firmy, skupinu firem spravuje správce firmy.
   Výchozí dimenze klienta a zakázky smí měnit ten, kdo smí upravovat klienta,
   resp. zakázku. Výchozí dimenze bankovního účtu smí měnit uživatel s právem
   zápisu do účetnictví. Schvalování řídí oprávnění **Schvalovat přijaté doklady**.
3. **Režim evidence.** Sestavy v **Grafy → Dimenze** fungují v podvojném účetnictví
   i daňové evidenci; v daňové evidenci vycházejí z peněžního deníku. Podvojné
   účetnictví vyžadují účtotvorné dimenze a účty produktů. Pravidla dimenzí
   lze použít i v daňové evidenci s maskami tříd 5 a 6.

## 114.3 Krok za krokem: zapnout dimenze a založit typy

1. Otevřete `Firma → Nastavení` a v boxu **Dimenze** dimenze zapněte
   (nebo na stránce Dimenze klikněte na **Zapnout dimenze**).
2. V menu přibude položka `Firma → Dimenze` a v Účetnictví sestava **Výkazy po dimenzi**.
3. Otevřete `Firma → Dimenze`. Výchozí typy (Středisko, Projekt, Vozidlo, Lokalita
   a Obchodní případ) založíte tlačítkem **Založit výchozí typy**. Zapnete-li dimenze
   tlačítkem **Zapnout dimenze** na této stránce, výchozí typy se založí rovnou.
4. U každého typu přidejte hodnoty. Hodnotu můžete zařadit pod nadřízenou, tím
   vznikne strom.
5. Potřebujete-li vlastní typ, klikněte na **Nový typ** a zadejte název, kód, druh
   a zda se nabízí na dokladech (**Nabízet na dokladech a v deníku**).

**Jak poznáte, že je hotovo:** v číselníku vidíte typy s hodnotami a výběr dimenzí
se objeví na dokladech.

> [!TIP]
> Dokud jsou dimenze vypnuté, nikde se nic nezobrazí a doklady ani deník se nemění.

## 114.4 Krok za krokem: zadat dimenze na dokladu

1. Otevřete doklad. Výběr dimenzí mají přijaté a vydané faktury (v hlavičce
   i u každé položky), pokladní doklady, bankovní pohyby, ruční zápisy (u každého
   řádku), šablony ručních zápisů, ostatní pohledávky a závazky a karty dlouhodobého majetku.
2. U zaúčtovaného dokladu (faktura, pokladní doklad, ostatní pohledávka nebo závazek, karta majetku) otevřete panel **Dimenze** na detailu.
3. Vyberte hodnotu u typu. Hledání funguje v kódu, názvu i v nadřízených
   hodnotách: hledání „Morava“ najde i hodnotu Brno, která pod Moravou leží.
4. Uložte. Změna se promítne i do již zaúčtovaných řádků deníku.

U přijaté faktury s více nákladovými účty se dimenze položek promítají na
řádky jejich účtů. Změnou hlavičky se aktualizují řádky, které hodnotu dědí.
Při přeúčtování se stejnými řádky se zachová jejich rozdělení mezi dimenze.

**Bankovní pohyb:**

1. V detailu bankovního výpisu otevřete u pohybu nabídku **…** a zvolte **Dimenze** (nebo klikněte na štítky dimenzí pod protistranou).
2. Pod pohybem se otevře výběr dimenzí. Vyberte hodnoty.
3. Klikněte na **Uložit dimenze**.

**Řádek zápisu v deníku:**

1. Rozbalte zápis v účetním deníku.
2. Klikněte na **Upravit dimenze** a uložte hodnoty.

**Více vydaných faktur najednou:**

1. Otevřete `Prodej → Vydané faktury` a zaškrtněte doklady. Mohou to být koncepty
   i vystavené a zaúčtované faktury.
2. V liště hromadných akcí klikněte na **Nastavit dimenze (N)**.
3. U každého typu zvolte **Ponechat**, **Nastavit** (a vyberte hodnotu) nebo **Odebrat**.
4. Klikněte na **Uložit dimenze**.

Změna se týká dimenzí celého dokladu, dimenze položek zůstávají. Položka s vlastní
hodnotou stejného typu si ji ponechá. Každý doklad se uloží stejně jako z panelu
**Dimenze** na detailu, takže se změna promítne i do zaúčtovaných řádků deníku.
Doklad, u kterého změna neprojde (uzavřené účetní období, rozdělení řádku nebo jiný
analytický účet v zamčeném období), se přeskočí. Souhrn ukáže počet upravených,
nezměněných a přeskočených dokladů a u každého přeskočeného důvod. Přeskočené doklady
zůstanou vybrané. Najednou lze upravit nejvýše 500 dokladů. Akci vidí uživatel s právem
zápisu do účetnictví.

**Jak poznáte, že je hotovo:** doklad nebo pohyb ukazuje dimenze jako štítky a sestavy po dimenzi je zahrnují.

> [!WARNING]
> U zápisu z dokladu platí doklad. Další změna dimenzí dokladu ruční úpravu řádků přepíše.

**Faktura převzatá z jiného účetního programu:** původní program ji mohl zaúčtovat
i několika zápisy (například každou položku zvlášť). Dimenze dokladu se promítnou
do všech. Řádky mohou nést i dimenze, které na dokladu nevidíte (třeba činnost
nebo jiné středisko než v hlavičce). Změna dokladu přepíše na řádcích jen ty typy,
které na něm právě změníte nebo odeberete; ostatní převzaté hodnoty zůstanou. Typ, který
na řádku chybí, se při změně doplní z dokladu nebo z pravidla podle účtu. Nedoplní se jen
tam, kde jeden řádek patří více položkám s různými hodnotami; ty rozdělí až přeúčtování.
S vyměněným střediskem odejde i činnost, která z něj byla odvozená, a s vyměněnou činností
druh činnosti a daňový režim, které k ní patřily, pokud je s novou hodnotou nenese položka dokladu.
Hromadná změna **Doplnit jen prázdné údaje** převzatou hodnotu řádku nepřepíše. Leží-li
některý ze zápisů, kterých se změna týká, v uzavřeném období, dimenze dokladu
uložit nejde.

Když aplikace vyzve k přeúčtování, sestaví zápis znovu z dokladu a převzaté dimenze
přenese na odpovídající řádky. Dimenze zadané na dokladu mají přitom přednost, takže
nahradí i odlišnou hodnotu řádku. Sloučí-li se přitom řádky s různými hodnotami, sloučený
řádek hodnotu nedostane, protože ji nelze jednoznačně určit; doplňte ji v deníku přes
**Upravit dimenze**. Stejně postupujte u dimenze, která určuje analytický účet, pokud
není zadaná na dokladu. Tamtéž sjednotíte řádky, které mají jinou hodnotu než hlavička.

## 114.5 Krok za krokem: nastavit výchozí dimenze klienta a zakázky

1. Otevřete formulář klienta nebo zakázky.
2. V sekci **Výchozí dimenze** zvolte pro každý typ nejvýše jednu hodnotu (firemní i globální).
3. Uložte. Detail klienta a zakázky ukazuje výchozí dimenze jako štítky.

Výchozí dimenze se pak předvyplní na novém dokladu. Pravidla jsou v
[§ 114.11.5](#114115-vychozi-dimenze).

**Jak poznáte, že je hotovo:** nová faktura klienta nebo zakázky má dimenze předvyplněné.

## 114.6 Krok za krokem: rozdělit náklad mezi více hodnot

1. Otevřete detail dokladu a v panelu **Dimenze** klikněte na **Rozpad**
   (u ostatní pohledávky nebo závazku a karty majetku také tam). Rozpad jednoho
   řádku děláte v účetním deníku v úpravě dimenzí řádků.
2. Vyberte typ dimenze a hodnoty s procentem (u řádku deníku také s částkou).
3. Zkontrolujte, že součet dává 100 %, resp. částku řádku.
4. Uložte.

**Jak poznáte, že je hotovo:** typ s rozpadem ukazuje víc hodnot a sestavy rozdělují částku poměrem.

## 114.7 Krok za krokem: nastavit schvalování přijatých dokladů

Tento postup popisuje samostatné schvalování podle dimenzí. Pro kombinaci vlastníků, dalších schvalovatelů a dokladů bez dimenzí použijte [Flow dokladů](127_Flow_dokladu.md).

1. Otevřete `Firma → Dimenze` a vyberte typ (typicky Středisko).
2. V hlavičce typu zapněte přepínač **Schvalování dokladů**.
3. U každé hodnoty vyberte **Schvalovatele**. Schvaluje se jen u hodnot, které schvalovatele mají.
4. Volitelně v **Upravit typ** vyplňte limit **Schvalovat od částky (Kč bez DPH)**. Doklady pod limitem se neschvalují. Prázdné pole nebo 0 znamená, že se schvaluje vždy.
5. Přijatý doklad pak v seznamu přijatých faktur nejde přijmout rovnou. Označíte-li
   jej jako přijatý, odešle se ke schválení.
6. Schvalovatel dostane e-mail s odkazem, nebo otevře `Nákup → Ke schválení`.
   Doklad **schválí**, nebo **zamítne** s povinným důvodem.

**Jak poznáte, že je hotovo:** po schválení všemi se doklad přijme sám a dostane interní číslo.
Zamítnutý doklad zůstává konceptem a účetní ho najde v akčních položkách.

## 114.8 Krok za krokem: vynutit dimenzi pravidlem

1. Otevřete `Firma → Dimenze` a záložku **Pravidla**.
2. Klikněte na **Nové pravidlo** a zadejte **Účty** (například `5, 6, !59, !69`), **Typ dimenze** a **Vynucení** (**Povinné**, **Varovat**, **Jen doplnit**).
3. Volitelně doplňte **Výchozí hodnotu** a **Platí od / do**.
4. Pravidlo uložte.
5. Zpětně zkontrolujte historii tlačítkem **Zkontrolovat deník** pod seznamem pravidel.

**Jak poznáte, že je hotovo:** zaúčtování dokladu bez povinné dimenze skončí chybou
(u **Varovat** upozorněním) a kontrola deníku nenajde chybějící hodnoty.

Podrobnosti v [§ 114.11.10](#1141110-pravidla-dimenzi-podle-uctu).

## 114.9 Krok za krokem: zobrazit výsledky po dimenzi

**Přehled s grafy:**

1. Otevřete `Grafy → Dimenze` (firmy se zapnutými dimenzemi v podvojném účetnictví i v daňové evidenci).
2. Zvolte rok, typ dimenze a případně firmu.
3. Kliknutím na hodnotu vyfiltrujete karty, měsíční vývoj a spodní tabulku.

**Účetní výkaz:**

1. Otevřete `Účetnictví → Výkazy po dimenzi`.
2. Vyberte typ dimenze a období, přepněte záložku (**Výsledovka**, **Peněžní tok**).
3. Ve výsledovce od prvního dne otevřeného účetního období můžete zaškrtnout **Zahrnout odhad do konce roku**, viz [Odhad do konce roku po dimenzi](#odhad-do-konce-roku-po-dimenzi).
4. Tlačítkem **Export XLSX** stáhnete aktivní záložku, výsledovku také jako PDF.

**Filtr ve výkazech:** **Výsledovka**, **Rozvaha**, **Obratová předvaha** a **Hlavní kniha** mají filtr na dimenzi (typ, hodnota, volitelně včetně podřízených). Tlačítkem **Přidat dimenzi** zkombinujete víc dimenzí, například projekt a středisko.

**DPH po dimenzích:**

1. Otevřete `Daně → DPH podle dimenze`, zvolte období (měsíc nebo čtvrtletí) a typ dimenze.
2. Řádky ukazují DPH na výstupu, nárok na odpočet a výsledek po hodnotách a řádek **Bez dimenze**; kontrolní řádek **Rozdíl** proti evidenci DPH musí být nulový.
3. Kliknutím na hodnotu otevřete Knihu DPH filtrovanou na tuto hodnotu. Postup a pravidla jsou v [kapitole Kniha DPH](42_Kniha_DPH.md#427-krok-za-krokem-sestava-dph-podle-dimenze).

**Filtr v seznamech dokladů:** seznamy vydaných a přijatých faktur mají filtr **Dimenze**. Doklad vyhovuje, když hodnotu nese na hlavičce, na položce nebo v rozpadu, viz [§ 114.11.14](#1141114-sestavy).

**Jak poznáte, že je hotovo:** vidíte výnosy, náklady a zisk po hodnotách a řádek **Celkem**.

## 114.10 Když něco nejde

<!-- cols: 34 33 33 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| V menu není Dimenze | Dimenze nejsou zapnuté, nebo chybí licence účetnictví | Zapněte je v `Firma → Nastavení`, v boxu **Dimenze**, a ověřte licenci |
| **Zatím nemáte zadané žádné dimenze** na stránce Grafy | Neexistuje žádná hodnota dimenze | Přidejte hodnotu v `Firma → Dimenze` a přiřaďte ji dokladům |
| Globální typ nejde založit | Firma nepatří do skupiny firem | Na záložce **Globální (skupina firem)** založte skupinu nebo firmu připojte |
| Zaúčtování skončilo chybou s účtem, stranou, částkou a chybějící dimenzí | Pravidlo s vynucením **Povinné** | Doplňte dimenzi na dokladu nebo řádku |
| Aplikace upozorní, že doklad je potřeba **přeúčtovat** | Změna dimenzí by vyžadovala rozdělení řádku nebo přesun na jinou analytiku | Doklad přeúčtujte |
| Doklad v cizí měně se vždy schvaluje | Doklad nemá kurz, nejde ocenit a limit se neuplatní | Doplňte kurz |
| Odkaz ke schválení nefunguje | Platí 14 dní a jen pro jedno rozhodnutí, nová připomínka vydá nový odkaz | Použijte nejnovější e-mail nebo `Nákup → Ke schválení` |
| Zaúčtování skončilo chybou s názvem účtu produktu | Účet produktu zmizel z rozvrhu nebo se deaktivoval | Opravte účet na kartě produktu nebo ho znovu aktivujte |
| Změna dimenzí stornovaného dokladu je odmítnutá | Zápis nebo protizápis leží v uzavřeném období, protizápis neodpovídá zápisu, nebo by změna vyžadovala přeúčtování | Hláška uvádí čísla zápisů. U neshody protizápisu a u rozdělení řádků upravte dimenze na řádcích obou zápisů v účetním deníku, uzavřené období nejdřív znovu otevřete. Účtotvorná dimenze, která by změnila účet, u stornovaného dokladu změnit nejde |
| Změna dimenze v uzavřeném období je odmítnutá | Dimenzované závěrkové a počáteční zůstatky musí navazovat | Nejprve znovu otevřete účetní knihy v průvodci uzávěrkou; ochrana platí i pro řádky deníku a podíly rozpadů |
| Rozvaha po dimenzi nesedí | Hodnotu nenesou obě strany zápisů, například úhrada v bance bez projektu | Doplňte dimenzi na bankovní pohyb |
| Výkaz 504 nebo zaúčtování hlásí chybějící Činnost | Firma nemá systémové dimenze nebo řádek Činnost nemá | Založte systémové dimenze a u středisek nastavte **Činnost (Rámec 504)**, viz [Založení systémových dimenzí](#zalozeni-systemovych-dimenzi-a-cinnost-odvozena-ze-strediska) |

## 114.11 Podrobnosti a pravidla

### 114.11.1 Firemní a globální dimenze

- **Firemní** typ patří jedné firmě. Jeho hodnoty vidí jen ona.
- **Globální** typ patří **skupině firem** a jeho hodnoty sdílí všechny firmy
  skupiny. Typicky projekt nebo lokalita, které vede mateřská firma i její SPV:
  stejný projekt se pak dá sečíst přes všechny firmy.

Skupinu firem spravuje správce firmy na záložce **Globální (skupina firem)**: založí
novou skupinu, nebo firmu připojí ke skupině, do které patří jiná firma, kterou
spravuje. Firma, která skupinu opustí, přestane globální dimenze skupiny vidět.

Výchozí typy Projekt a Lokalita vzniknou jako globální, pokud firma do skupiny
patří. Jinak jsou firemní. Středisko, Vozidlo a Obchodní případ jsou vždy firemní.

### 114.11.2 Typy a hodnoty

Typ má název, kód, druh a nastavení, zda se nabízí na dokladech. Typ, který se
nenabízí na dokladech, se zadává jen v deníku.

Hodnoty tvoří **strom**: každá hodnota může mít nadřízenou. Sestava za nadřízenou
hodnotu sečte celou její větev. Hodnotu lze:

- přidat jako podřízenou jiné hodnoty,
- přejmenovat nebo přesunout pod jinou nadřízenou (ne pod sebe ani pod svou podřízenou),
- **uzavřít**, když už se nepoužívá. Uzavřená hodnota se na dokladech nenabízí,
  na dokladech a zápisech, kde už je, zůstává,
- smazat. Hodnota, která je použitá nebo má podřízené, se místo smazání uzavře.

Kód hodnoty se po založení nemění.

Větev použitou v uzavřeném, zkontrolovaném nebo schváleném účetním období nelze
přesunout pod jinou nadřízenou hodnotu. Platí to i tehdy, když jsou použité jen
její podřízené hodnoty nebo podíly v rozpadu. U globálního typu se kontroluje
použití ve všech firmách. Názvy, poznámky a odpovědnou osobu lze dál upravovat;
nevyužité větve a vlastní dimenze použité pouze v otevřených obdobích lze přesouvat.

K hodnotě lze uvést **odpovědnou osobu** (uživatele firmy nebo text). Je to údaj
o hodnotě: do účetního deníku se nekopíruje, zápisy nesou jen odkaz na hodnotu.

#### Vazby na evidence firmy

<!-- cols: 30 70 -->
| Druh typu | Vazba hodnoty |
|---|---|
| Středisko | středisko v číselníku středisek (`Nástroje → Střediska`) |
| Vozidlo | vůz z knihy jízd |
| Projekt | zakázka pro fakturaci (`Zakázky`) |

Nová hodnota typu Středisko si středisko se stejným kódem v číselníku najde, nebo
ho založí. Uzavření hodnoty středisko deaktivuje. Řádky deníku, které nesou jen
kód střediska (mzdy, starší ruční zápisy), se v sestavách po středisku započítají
k hodnotě navázané na to středisko.

U existující hodnoty nelze změnit vazbu na středisko, pokud by se tím změnilo
členění uzavřené historie. Kontroluje se dosavadní i nové středisko včetně starších
řádků, které nesou jen jeho textový kód. Takovou historickou hodnotu, její typ ani navázané středisko
nelze odstranit; běžné uzavření hodnoty ji v sestavách zachová. Stejnou vazbu lze
uložit znovu. Ochrana platí také při nahrání profilu firmy. Pro strukturální opravu
nejprve znovu otevřete dotčené účetní knihy.

Hodnota projektu navázaná na zakázku doplní zakázku i na řádky deníku, takže se
promítne do ziskovosti zakázky.

Globální hodnota na záznamy jedné firmy odkazovat nemůže.

### 114.11.3 Dimenze na dokladech

Při zapnutých dimenzích mají výběr dimenzí:

- přijaté a vydané faktury, v hlavičce i u každé položky,
- pokladní doklady,
- bankovní pohyby (v detailu výpisu i v seznamu všech pohybů, viz níže),
- ruční zápisy (interní doklady), u každého řádku,
- šablony ručních zápisů (dimenze se předvyplní do zápisu),
- ostatní pohledávky a závazky, v editoru i na detailu,
- karty dlouhodobého majetku, v editoru i na detailu (viz [Majetek](#114118-majetek)).

Výběr hledá v kódu, názvu i v nadřízených hodnotách: hledání „Morava“ najde
i hodnotu Brno, která pod Moravou leží.

Na detailu faktury, pokladního dokladu, ostatní pohledávky nebo závazku a karty
majetku lze dimenze změnit i u zaúčtovaného dokladu.

#### Ostatní pohledávky a závazky

Dimenze hlavičky ostatní pohledávky nebo závazku se při zaúčtování zapíšou na
všechny řádky zápisu, tedy na saldokontní účet i na protiúčty. Typ, který doklad
nemá, doplní výchozí dimenze protistrany z adresáře. Na detailu dokladu lze
v panelu **Dimenze** zadat i rozpad mezi více hodnot. Rozvrh opakování přenese
dimenze zdrojového dokladu na každý vygenerovaný výskyt. Bankovní pohyb nebo
pokladní doklad, který položku hradí, dostane její dimenze ve chvíli spárování
úhrady; odpojení úhrady je zase odebere. Hradí-li pohyb nebo pokladní doklad víc
položek s různými hodnotami, rozdělí se jejich dimenze po řádcích stejně jako
u úhrady více faktur. Změna dimenzí zdrojového dokladu rozvrhu se promítne i do
výskytů, které jsou zatím koncepty.

#### Zápočty

- **Vzájemný zápočet** vlastní dimenze nemá. Řádek pohledávky dostane dimenze
  započtených vydaných faktur, řádek závazku dimenze započtených přijatých faktur.
  Liší-li se faktury jedné strany v hodnotě typu, nese řádek rozpad v poměru
  započtených částek. Typ, který některé faktuře chybí, doplní výchozí dimenze
  partnera zápočtu.
- **Zápočet proti účtu** (úhrada faktury zápočtem proti zvolenému účtu) přebírá
  dimenze vyrovnávané faktury, stejně jako její bankovní úhrada.

Zápočty přebírají z faktury i rozpad hlavičky (například 60/40 mezi dvě
střediska), takže saldo pohledávek a závazků po dimenzi sedí.

Změna dimenzí faktury se promítne i do zápisů jejích zápočtů. Náhled uložení
dimenzí na detailu faktury ukáže i dotčené řádky úhrad a zápočtů.

#### Bankovní pohyby

V detailu bankovního výpisu ukazuje každý pohyb své dimenze jako štítky pod
protistranou. Dimenze se nastavují v nabídce **…** u pohybu položkou **Dimenze**
(nebo kliknutím na štítky), která pod pohybem otevře výběr dimenzí; tlačítko
**Uložit dimenze** je uloží. Zaúčtování pohybu je zapíše na všechny řádky jeho
zápisu v deníku. Změna dimenzí už zaúčtovaného pohybu se do řádků deníku promítne
hned, pokud neleží v uzavřeném období. V uzavřeném období se změna odmítne celá.

#### Jak se dimenze dostanou do deníku

- Dimenze hlavičky dokladu se při zaúčtování zapíšou na všechny řádky zápisu.
- Dimenze položky má přednost před hlavičkou (typ po typu) na výsledkových řádcích,
  tedy na nákladu a výnosu. Položka, která hodnotu typu nemá, dostane výchozí
  dimenzi svého produktu, jinak jeho kategorie (viz [Produkt a kategorie](#114119-produkt-a-kategorie)).
  Mají-li položky jednoho nákladového řádku různé dimenze, rozdělí se řádek při
  zaúčtování v poměru základu položek. Účet, strana a součet se nemění a zápis
  zůstává vyvážený na haléř.
- Storno přebírá dimenze stornovaného řádku.
- Kopie faktury, dobropis a vyúčtovací faktura ze zálohové faktury přebírají
  dimenze hlavičky i položek původního dokladu.
- Šablona pravidelné fakturace má vlastní dimenze hlavičky i položek (v editoru
  šablony nad položkami a ikonou u položky). Každá vygenerovaná faktura je dostane.
- Sleva v procentech z hlavičky faktury nese dimenze položek, které zlevňuje
  (položky téže sazby DPH, v poměru jejich základu).
- Změna dimenzí už zaúčtovaného dokladu se promítne do jeho řádků deníku. Řádky
  se přitom nedělí: když by rozdělení bylo potřeba (položky nově nesou různé
  hodnoty), aplikace upozorní, že doklad je potřeba **přeúčtovat**.
- Dvojici zápisu, kterou přeúčtoval opravný zápis (přeúčtování dvojice v uzavřeném
  nebo podaném období), změna dimenzí dokladu promítne i do opravného zápisu:
  do zrcadla dvojice i do nové dvojice, takže se původní dvojice po dimenzi
  vynuluje a nová nese dimenze dokladu. Stejně se promítne do dalších oprav
  a do storna opravného zápisu i protizápisu. Leží-li opravný zápis v uzavřeném
  období, neodpovídá-li dvojici (ručně upravený), nebo by účtotvorná dimenze na
  řádku nové dvojice změnila analytický účet, uložení se odmítne celé a hláška
  uvede čísla zápisů.
- Opravný zápis, který nese starší hodnotu dokladu, dorovná i uložení dokladu beze
  změny. Uložení to nikdy nezablokuje: zápis v uzavřeném období, ručně upravený
  zápis a hodnota, kterou jste upravili v deníku nebo o které rozhodl jiný modul,
  zůstanou, jak jsou.
- Změna zakázky zaúčtovaného dokladu se do protizápisu a opravných zápisů promítne
  taky; řádek, kterému jste v deníku dali jinou zakázku, si ji nechá.
- Stornovaný doklad (vydaná a přijatá faktura, pokladní doklad, ostatní pohledávka
  či závazek) nemá živý zápis. Změna jeho dimenzí se promítne do stornovaného
  zápisu i do jeho protizápisu stejnými pravidly jako u živého zápisu, takže se
  pár po dimenzi dál vynuluje. Platí to i pro převzatý doklad účtovaný po řádcích,
  který má zápisů víc. Typ, který doklad neurčuje (například převzatý
  z jiného programu), na řádcích páru zůstane. Řádek, který nejde přiřadit jedné
  položce, dostane jen hodnoty společné všem položkám svého účtu; ve kterých se
  položky liší, ty mu zůstanou, jak byly. I prázdné: nedoplní je hlavička dokladu,
  výchozí hodnota pravidla ani činnost odvozená ze střediska. Povinná dimenze, která
  na řádku chyběla už před uložením (například činnost podle vyhlášky 504), změně
  jiného typu nebrání a vrácení hromadné akce ji nechá prázdnou. Odebrat z řádku
  povinnou systémovou dimenzi, kterou má, nejde; dimenzi povinnou podle pravidla firmy
  neodebere hromadná akce ani úprava v deníku. Řádky položek, které měly dosud stejné dimenze, se rozliší
  podle částky. Nemá-li změněná položka na zápisu svůj
  řádek (například jste ho v deníku přesunuli na jinou zakázku), uložení se
  odmítne: srovnejte nejdřív řádky obou zápisů v deníku. Leží-li kterýkoli zápis páru
  v uzavřeném období, neodpovídá-li protizápis zápisu (ručně upravené storno),
  nebo by změna vyžadovala přeúčtování, uložení se odmítne celé a doklad se
  nezmění; dimenze pak upravte přímo na řádcích obou zápisů v účetním deníku
  (kromě účtotvorné dimenze, která by na řádku změnila účet, tu odmítne i deník).
  U přeúčtovaného dokladu se mění jen jeho živý zápis, starší stornovaný pár
  zůstává beze změny. Doklad, jehož zápis se jen stornoval a čeká na nové
  zaúčtování (například bankovní pohyb nebo karta majetku po stornu zápisu
  v deníku), dostane nové dimenze až novým zápisem. Dvojici, kterou před stornem
  dokladu přeúčtoval opravný zápis, protizápis nenese: její řádky se na zápisu
  mění jako u živého dokladu. Dimenzi, kterou
  jste v deníku ručně upravili na jednom nebo obou zápisech páru, změní uložení
  dokladu jen tehdy, když mění stejný typ na stejném řádku zápisu.

U řádků zápisu lze dimenze upravit i ručně v rozbaleném zápisu deníku tlačítkem
**Upravit dimenze**. U živého zápisu z dokladu platí doklad: další změna dimenzí dokladu
ruční úpravu řádků přepíše. Na zápisech stornovaného dokladu a na opravných zápisech
ji přepíše jen změna stejného typu.

### 114.11.4 Účetní deník

Účetní deník má ve filtrech výběr dimenze: typ, hodnotu a volbu **včetně
podřízených**. Deník pak ukáže celé zápisy, u kterých aspoň jeden řádek nese
vybranou hodnotu (nebo hodnotu pod ní). Při výběru víc dimenzí (tlačítko
**Přidat dimenzi**) musí všechny vybrané dimenze nést tentýž řádek zápisu. U Střediska se počítají i řádky, které
nesou jen kód navázaného střediska, stejně jako v sestavách. Filtr se ukládá do
adresy stránky i do uložených pohledů a platí i pro export deníku do PDF a XLSX.

### 114.11.5 Výchozí dimenze

Klient a zakázka mohou mít **výchozí dimenze**: pro každý typ nejvýš jednu hodnotu,
firemní i globální. Nastavují se ve formuláři klienta a zakázky v sekci **Výchozí
dimenze**, detail klienta a zakázky je ukazuje jako štítky. Karta klienta slouží
pro obě role, výchozí dimenze tedy platí pro vystavené faktury odběratele
i přijaté faktury dodavatele.

Kde se použijí:

- **Vystavená faktura** a **přijatá faktura**: po výběru klienta (dodavatele) nebo
  zakázky se předvyplní prázdné dimenze hlavičky. Stejně u nové faktury otevřené
  z karty klienta nebo zakázky a u přijaté faktury vytěžené z PDF nebo ISDOC.
- **Pokladní doklad**: u úhrady faktury se převezmou dimenze placené faktury,
  jinak výchozí dimenze partnera, jehož název přesně odpovídá klientovi
  v adresáři.
- **Bankovní pohyb**: u spárovaného pohybu nabídne panel dimenzí hodnoty
  spárované faktury (její dimenze, případně výchozí dimenze její zakázky
  a klienta). Uloží se tlačítkem **Uložit dimenze**.
- **Ostatní pohledávka a závazek**: po výběru protistrany z adresáře se
  předvyplní prázdné dimenze hlavičky.
- **Karta majetku**: předvyplní se dimenze přijaté faktury, ze které karta vznikla.

Pravidla přednosti:

- Výchozí dimenze zakázky mají přednost před výchozími dimenzemi klienta, typ
  po typu. Typ, který zakázka nenastavuje, doplní klient.
- Předvyplnění nikdy nepřepíše hodnotu, kterou už doklad má nebo kterou jste
  vybrali ručně. Když změníte klienta nebo zakázku, změní se jen hodnoty, které
  se předvyplnily automaticky a které jste neupravili.
- Uzavřená hodnota a neaktivní typ se nepředvyplňují.

Při zaúčtování platí totéž i pro doklady, které editorem neprošly (import,
vytěžení, opakované faktury, automatizace): typ, pro který doklad hodnotu nemá,
dostane výchozí hodnotu zakázky, jinak klienta. Dimenze uvedená na dokladu
vždy vyhrává. U pokladního dokladu platí výchozí dimenze jeho zakázky a pak
dimenze placené faktury, u bankovního pohybu dimenze spárované faktury.

**Výchozí dimenze bankovního účtu.** Vlastní bankovní účet může mít výchozí
dimenze (jen podvojné účetnictví). Nastavují se v `Peníze → Bankovní účty`
na záložce **Kontace účtů**, ve sloupci **Výchozí dimenze** tlačítkem **Upravit**,
a ukládají se spolu s ostatními změnami tlačítkem **Uložit**. Hodí se pro pohyby,
které nehradí žádný doklad, například úroky, srážkovou daň a poplatky: bez nich
by pohyb neměl odkud hodnotu vzít a povinná dimenze z pravidla by zaúčtování
zastavila.

Výchozí dimenze účtu se doplní jen na tyto řádky zápisu pohybu:

- **řádek banky**, tedy analytiku 221 účtu, na kterém pohyb je (u kreditní
  karty její úvěrový účet 231),
- **protiúčet pohybu, který nehradí žádný doklad**, například úrok, poplatek
  nebo srážkovou daň.

Řádky saldokonta hrazených dokladů (311, 321, 314, 324 a další u úhrady faktury,
zálohy nebo ostatní pohledávky a závazku) dimenzi účtu nedostanou, nesou jen
dimenze dokladu. Stejně tak peněžní účty a peníze na cestě (211, 221, 261 a účet
z kontace převodu mezi vlastními účty): u převodu mezi dvěma vlastními účty
s různými výchozími dimenzemi dostane dimenzi každého účtu jen jeho řádek banky
a 261 zůstane bez ní. Saldokonto i 261 se tak po dimenzi vyrovnají.

Na každém řádku se typ po typu bere první hodnota z tohoto pořadí:

1. dimenze zadaná u pohybu (panel **Dimenze**),
2. dimenze hrazených dokladů (faktury, ostatní pohledávky a závazky) včetně
   jejich výchozích hodnot,
3. dimenze pravidla účtování bankovních pohybů, podle kterého se pohyb zaúčtoval
   (viz níže),
4. výchozí hodnota z pravidla dimenzí podle účtu řádku (pravidlo pro 568
   je na řádku 568 konkrétnější než bankovní účet),
5. výchozí dimenze bankovního účtu, na kterém pohyb je.

Typ, který mají všechny hrazené doklady, ale s různými hodnotami, rozdělí
zaúčtování po řádcích a na řádku banky jako rozpad. Dimenze pravidla ani výchozí
dimenze účtu ho nepřepíšou.

**Dimenze v pravidle účtování bankovních pohybů.** Pravidlo účtování
([§ 29.13.14](29_Banka.md#291314-pravidla-uctovani-opakovanych-plateb)) může nést
hodnoty dimenzí, například zakázku pro platby jedné protistrany. Nastavují se
v editoru pravidla v části **Dimenze pravidla**. K pohybu se zapíšou až při
schválení návrhu nebo při automatickém zaúčtování podle pravidla, a to jen typům,
které pohyb nemá zadané ručně. Návrh sám k pohybu nic nezapíše, takže zamítnutý
návrh na pohybu žádnou dimenzi z pravidla nenechá. Zapsané hodnoty vidíte v panelu
**Dimenze** u pohybu. Jsou záznamem stavu v okamžiku zaúčtování: pozdější změna
pravidla je nezmění, odúčtování pohybu je odebere. Když hodnotu v panelu změníte,
platí jako ruční dimenze pohybu.

Dimenze pravidla se doplní na stejné řádky jako výchozí dimenze bankovního účtu:
na řádek banky a u pohybu, který nehradí žádný doklad, na protiúčet. Saldokonto
hrazených dokladů ani peníze na cestě je nedostanou. Zapíšou se i tehdy, když
při schválení návrhu změníte účty. Uzavřenou hodnotu dimenze pravidlo k pohybu
nezapíše.

Pravidlo lze omezit na **vlastní bankovní účet**. Hodí se, když se stejný druh
pohybu (úrok, poplatek) objevuje na více účtech a každý účet patří jinému
středisku. Stačí-li jedna hodnota pro všechny pohyby účtu bez ohledu na druh,
použijte raději výchozí dimenze bankovního účtu. Pravidlo omezené na účet, který
vypnete v poli **Aktivní**, přestane platit; výjimkou je úvěrový účet kreditní karty,
jehož pohyby se účtují i po archivaci.

Pravidlo v režimu **Automaticky**, kterému chybí povinná dimenze a nedoplní ji
ani jedna vrstva, pohyb nezaúčtuje a vytvoří návrh v **Automatice** se stavem
**Vyžaduje zásah**. Doplňte dimenzi u pohybu nebo v pravidle a návrh schvalte.

Účet vypnutý v poli **Aktivní** své výchozí dimenze u nově účtovaných pohybů
nepoužije, stejně jako se na jeho analytiku pohyby nepřesměrují. Pohyby, které
na něm už jsou zaúčtované, si dimenzi účtu ponechají i po deaktivaci. Nastavit
je lze i úvěrovému účtu kreditní karty; ten je používá i po archivaci na stránce
Kreditní karty, stejně jako se jeho pohyby dál účtují na 231.

Změna výchozích dimenzí účtu se do už zaúčtovaného pohybu promítne, až když se
jeho dimenze znovu orazítkují. To se stane při uložení dimenzí pohybu nebo
hrazeného dokladu, při novém spárování nebo opakovaném importu výpisu, při
převodu pohybů na kreditní kartu a při přiřazení nebo odpojení úhrady ostatní
pohledávky či závazku. Přerazítkují se jen pohyby v otevřených obdobích.

Změna výchozích dimenzí už zaúčtované doklady nemění. Projeví se u dokladů
zaúčtovaných později a u dokladu, jehož dimenze na detailu znovu uložíte.
Smazáním klienta, zakázky nebo hodnoty dimenze se výchozí nastavení odstraní.

### 114.11.6 Dimenze při vytěžení a nahrání dokladu

Přijatý doklad může dostat dimenze hned při vstupu, ne až při zaúčtování.

**Kontrola vytěžených dokladů.** Okno po vytěžení
([§ 25.5](25_AI_extrakce.md#255-krok-za-krokem-zkontrolovat-vytezene-doklady)) má sekci
**Dimenze dokladu**. Prázdné typy hlavičky předvyplní:

1. výchozí dimenze zakázky, pak dodavatele (viz výše),
2. co zbude, **návrh z historie**: hodnoty z hlavičky posledního nestornovaného
   přijatého dokladu téhož dodavatele. Bere se jen dimenze uložená na dokladu,
   uzavřená hodnota se nenavrhuje. Návrh nic nestojí, AI se při něm nevolá.

Ruční volba má vždy přednost. Předvyplněná hodnota je v okně označená jako
**Návrh** se zdrojem (výchozí dodavatele, výchozí zakázky, z posledního dokladu
dodavatele). **Uložit a další** ji uloží přímo do dokladu jako jeho dimenzi.

Okno se otevře i u dokladu bez hlášení vytěžení, pokud mu chybí dimenze, kterou
[pravidlo](#1141110-pravidla-dimenzi-podle-uctu) s vynucením **Povinné** vyžaduje na účtu
některé položky. Počítá se přitom se vším, co by doklad dostal při zaúčtování
(položka, produkt, hlavička, zakázka, dodavatel, výchozí hodnota pravidla).
Detail takového dokladu ukáže červené upozornění s tlačítkem **Zkontrolovat**.

**Příchozí doklady.** Při nahrání do **Nákup → Příchozí doklady** jde zvolit
dimenze dokladu, typicky středisko, pro které účtenka je. Podání je ukazuje jako
štítky. Při zpracování (vytěžení i ruční přepis) se volba propíše do hlavičky
vzniklé přijaté faktury. Před výchozími dimenzemi dodavatele má přednost, dimenzi,
kterou už faktura má, nepřepíše.

**Portál.** Klient v **Portál → Doklady pro účetní** vybírá jen **středisko**,
a to z aktivních hodnot firmy, které se ukazují na dokladech. Ostatní typy
a interní údaje číselníku (odpovědná osoba, poznámky, vazby) portál nevidí.
Náhrada originálu převezme středisko nahrazovaného podání.

### 114.11.7 Schvalování přijatých dokladů

Přijaté doklady (faktury i účtenky) může před přijetím schválit manažer střediska.
Schvalovatelem je **odpovědná osoba** hodnoty dimenze.

**Nastavení.** Ve **Firma → Dimenze** vyberte typ (typicky Středisko) a v jeho
hlavičce zapněte přepínač **Schvalování dokladů**. U každé hodnoty pak v řádku
vyberte **Schvalovatele**. Schvaluje se jen u hodnot, které schvalovatele mají;
doklad s hodnotou bez schvalovatele se přijme rovnou. V **Upravit typ** lze
volitelně zadat **limit** v Kč bez DPH (pole **Schvalovat od částky**), doklad
s částkou pod limitem se neschvaluje. Schvalovatelem může být uživatel přiřazený
k firmě nebo superadmin. Potřebuje oprávnění **Schvalovat přijaté doklady**, které
lze přidělit i roli jen pro čtení. Deaktivovaný uživatel schvalovat nemůže
a hodnota se pak chová jako bez schvalovatele.

**Které středisko schvaluje.** Středisko se bere z položek i z hlavičky dokladu
stejně jako při zaúčtování: dimenze položky, pak produkt, hlavička dokladu,
zakázka a dodavatel. Částka střediska je součet základů položek s jeho hodnotou
(u rozpadu podíl), u dokladu v cizí měně přepočtená kurzem dokladu. Doklad v cizí
měně bez kurzu nejde ocenit, proto se u něj limit neuplatní a schvaluje se vždy.
Má-li doklad víc středisek, schvaluje každé středisko jeho odpovědná osoba a doklad
je schválený, až schválí všichni. Daňový doklad k přijaté platbě a dobropis se
neschvalují.

**Odeslání ke schválení.** Přijetí konceptu (tlačítko **Označit jako přijaté**,
potvrzení v okně kontroly vytěžení, API i MCP) u dokladu, který schválení vyžaduje,
doklad nepřijme, ale odešle ho ke schválení. Doklad zůstává **konceptem**, takže
není v platebních příkazech, v nákladech, v evidenci DPH ani v účetnictví. Seznam
přijatých faktur jde filtrovat podle stavu schválení.

**Rozhodnutí.** Schvalovatel dostane e-mail s odkazem, na kterém vidí doklad
i jeho PDF a může ho **schválit**, nebo **zamítnout** s povinným důvodem. Odkaz
platí 14 dní a jde použít pro jedno rozhodnutí. Totéž najde v aplikaci na stránce
**Ke schválení**, kde vidí jen doklady, které schvaluje on. Nevyřízená schválení
připomíná denně e-mail (cron `cron-purchase-approval-reminders`), každá
připomínka nese nový odkaz a ten předchozí přestává platit.

**Po schválení všemi** se doklad přijme sám, stejně jako kdyby ho přijala účetní:
přidělí se interní číslo a proběhne i automatické zaúčtování, je-li zapnuté.
**Zamítnutý** doklad zůstává konceptem a účetní ho najde v akčních položkách.
Může ho upravit a poslat znovu (nové kolo schvalování), nebo stornovat.

**Změna po schválení.** Schválení platí pro středisko a částku. Změní-li se po
schválení středisko nebo částka, další pokus o přijetí pošle doklad znovu ke
schválení jen dotčenému středisku. Ostatní schválení zůstávají v platnosti.

Bez typu dimenze se zapnutým schvalováním se doklady přijímají jako dřív. Dávkový
import ISDOC a Pohoda XML, který doklady rovnou přijímá, schvalování neuplatňuje.
Kdo chce importované doklady schvalovat, importuje je jako koncepty.

### 114.11.8 Majetek

Karta dlouhodobého majetku (hmotného i nehmotného) nese vlastní dimenze. Zadávají
se v editoru karty v sekci **Dimenze** a na detailu karty v panelu **Dimenze**,
kde lze nastavit i rozpad mezi více hodnot (například stroj sdílený dvěma
středisky v poměru 60/40).

Dimenze karty dostanou všechny zápisy majetku:

- zařazení do užívání,
- účetní odpisy, včetně odpisu roku vyřazení,
- vyřazení (doodepsání zůstatkové ceny a vyřazení z evidence).

Technické zhodnocení se do zápisů promítá přes odpisy a vyřazení, takže nese
dimenze karty také. Karta bez vlastních dimenzí přebírá dimenze přijaté faktury,
ze které vznikla: dimenze nebo rozpad její položky, jinak výchozí dimenze produktu
položky, jinak hlavičku faktury. Změna dimenzí faktury se pak promítne i do zápisů
takové karty. Karta s vlastními dimenzemi se fakturou nemění.

Změna dimenzí karty se promítne do jejích už zaúčtovaných zápisů majetku. Pokud by
změnila zápis uzavřeného období, odmítne se celé uložení karty. Přepíší se jen typy, které
karta určuje: dimenze jiného typu zadaná ručně na řádku zápisu (například projekt
u odpisu) zůstane. Totéž platí pro ostatní pohledávky a závazky a pro zápočty.
Drobný majetek dimenze nese z přijaté faktury nákupu. Časové rozlišení drobného majetku
v uzávěrce dělí řádek 501 podle dimenzí zápisu dokladu, ze kterého náklad pochází
([§ 72](72_Uzaverka.md)); karta bez vazby na doklad zůstává mimo vyhlášku 504/2002 Sb.
na řádku bez dimenzí, u vyhlášky 504/2002 Sb. ji krok odmítne (při poměrném rozlišení a u paušálu, který se dělí podle karet; u paušálu z faktur rozpisu 501
rozhodují faktury rozpisu). Řádek jde z analytiky účtu 501, na které náklad
v zápisu dokladu leží; účtotvorná dimenze ho dodatečně nepřesměruje.

### 114.11.9 Produkt a kategorie

Skladová karta (produkt) a kategorie produktů mohou nést výchozí **účet výnosů**,
**účet nákladů** a **výchozí dimenze**. Položka dokladu s kartou se pak zaúčtuje
na účet produktu a dostane jeho dimenze, aniž by je kdokoli vyplňoval ručně.
Účty se používají jen v podvojném účetnictví.

Kde se nastavují:

- **Karta produktu**: tab **Účtování**. Prázdný účet zdědí účet kategorie, pole
  to ukazuje nápovědou („Prázdné = zdědí 601 z kategorie“).
- **Kategorie produktů** (E-shop → Kategorie): v úpravě kategorie odkaz
  **Účtování produktů kategorie**. Platí pro produkty, které mají kategorii jako
  primární. Nemá-li účet nebo dimenzi kategorie, použije se nadřízená kategorie.

Účet produktu a kategorie musí být v účtovém rozvrhu firmy, aktivní a výsledkový:
účet výnosů ze třídy 6, účet nákladů ze třídy 5. Jiný účet aplikace při uložení
odmítne.

#### Účet položky vydané faktury

Vydaná faktura i šablona pravidelné fakturace mají u položek volitelný
**účet položky**. Pole otevře malá šipka na konci řádku položky (sama se otevře,
když už položka účet má). Prázdné pole znamená účet produktu, jeho kategorie,
pravidlo výnosů, jinak předkontaci dokladu.

Na rozdíl od produktu a kategorie (jen třída 6) smí položka nést i rozvahový nebo
nákladový účet, například přefakturaci na 315 nebo 378. Nepovolené jsou jen
saldokontní, daňové a peněžní účty (311, 314, 321, 324, 325, skupiny 33 a 34, 211
a 221), stejně jako u položky přijaté faktury. Přefakturace v základu DPH zůstává
v přiznání k DPH i v kontrolním hlášení podle sazby a členění řádku, účet položky
na evidenci DPH nemá vliv. Položka s jiným než výnosovým účtem se v uzávěrce
časově nerozlišuje (384). Výběr skladové karty
v položce předvyplní prázdný účet i prázdné dimenze položky z produktu.
Předvyplněné hodnoty jde přepsat. Když na řádku vyberete jinou kartu, nahradí se
jen hodnoty předvyplněné z předchozí karty, ruční volba zůstává.

Kopie faktury, vyúčtovací faktura ze zálohové faktury i pravidelná fakturace
účet položky přenášejí. Dobropis zapíše na své položky účet, na který šla
původní položka, i když ho určil produkt nebo kategorie, takže pozdější změna
karty vratku jinam nepřesměruje.

Sleva v procentech z hlavičky faktury se při zaúčtování rozdělí mezi položky téže
sazby DPH v poměru jejich základu a sníží výnos na jejich účtech (zboží na 604,
služba na předkontaci).

V sekci **Zaúčtování** u faktury ukazuje řádek **Podle čeho se účtovalo** i účet
položky, produktu nebo kategorie, s odkazem na kartu produktu.

#### Pořadí při zaúčtování

<!-- cols: 24 76 -->
| Co | Pořadí přednosti |
|---|---|
| Účet výnosů vydané faktury | prodej majetku > účet položky > produkt > kategorie > pravidlo výnosů ([§ 65.10.9](65_Sablony.md#65109-pravidla-vynosu)) > předkontace dokladu |
| Účet nákladů přijaté faktury | účet položky > druh výdaje > produkt > kategorie > předkontace dokladu; u pořízení dlouhodobého majetku se účet produktu ani kategorie nepoužije |
| Dimenze | položka > produkt > kategorie > hlavička > zakázka > klient > pravidlo dimenzí |

Dimenze produktu a kategorie mají přednost před hlavičkou jen na výsledkových
řádcích (náklad, výnos), stejně jako dimenze položky. Řádky pohledávky,
závazku a DPH nesou dimenze hlavičky.

Položky s různými účty se na faktuře zaúčtují na samostatné výnosové
(nákladové) řádky, které dohromady dají přesně základ dokladu. DPH ani
pohledávka se tím nemění. Bez nastavení produktu, kategorie a položky se
účtuje stejně jako dosud.

Zmizí-li účet produktu z rozvrhu nebo se deaktivuje, zaúčtování dokladu skončí
chybou s názvem účtu. Účet je potřeba na kartě opravit nebo znovu aktivovat.
Změna účtu nebo dimenzí produktu už zaúčtované doklady nemění.

### 114.11.10 Pravidla dimenzí podle účtu

Na záložce **Pravidla** v sekci Firma → Dimenze se nastavuje, které účty musí
nést hodnotu kterého typu dimenze, například „náklady a výnosy musí mít
středisko“. Pravidlo má:

- **Účty** - předpony účtů oddělené čárkou, vyloučení vykřičníkem. `5, 6, !59, !69`
  znamená třídy 5 a 6 kromě daně z příjmů. Maska `518` platí pro 518 i všechny
  jeho analytiky.
- **Typ dimenze**, kterou řádek musí nést.
- **Vynucení**:
  - **Povinné** - doklad ani ruční zápis bez hodnoty nejde zaúčtovat. Chyba
    jmenuje účet, stranu, částku a chybějící dimenzi.
  - **Varovat** - zápis se zaúčtuje a aplikace zobrazí upozornění.
  - **Jen doplnit** - pravidlo nic nevynucuje, jen doplňuje výchozí hodnotu.
- **Výchozí hodnota** - doplní se řádku na účtu z masky, který hodnotu typu
  nemá. Hodí se jako výchozí hodnota firmy, třeba projekt, ke kterému firma patří.
- **Doplnit vozidlo podle platební karty** (jen u typu Vozidlo) - u platby kartou
  z bankovního výpisu a u přijatého dokladu zaplaceného kartou se podle koncovky
  karty najde karta, její držitel a jeho jediné aktivní vozidlo. Hodnota typu
  Vozidlo navázaná na tento vůz se doplní na řádky z masky. Když se vozidlo
  určit nedá, použije se výchozí hodnota pravidla.
- **Platí od / do** - rozhoduje datum účetního případu. Pravidlo zavedené od
  určitého data nezablokuje přeúčtování starších dokladů.

Pořadí přednosti hodnoty na řádku: ruční volba na řádku, dimenze položky
a hlavičky dokladu, výchozí dimenze zakázky a klienta, teprve potom výchozí
hodnota pravidla. Když na jeden účet míří víc pravidel téhož typu, výchozí
hodnotu určí pravidlo s delší předponou a vynucení to nejpřísnější.

Pravidla platí pro zaúčtování vystavených a přijatých faktur, pokladních dokladů,
bankovních pohybů a ručních zápisů. Automatické zápisy (uzávěrka, otevření účtů,
odpisy, mzdy, přeúčtování DPH, kurzové rozdíly) pravidla neblokují. Výchozí hodnotu
pravidla dostanou navíc poplatky a dobropisy poplatků GoPay, uzavření platby kartou
bez dokladu, nezdaněná část cestovní náhrady vypořádané pokladnou, mzdový předpis
a zákonné pojištění odpovědnosti zaměstnavatele. U mezd má přednost dimenze z mzdové
karty a z ní odvozená činnost, pravidlo doplní jen typ, který řádek nemá. Tyto zápisy
před pravidly přebírají i dimenze svého kontextu: GoPay výchozí dimenze bankovního
účtu, na který chodí výplaty (jen náklady a výnosy), uzavření platby kartou dimenze
pohybu a výchozí dimenze účtu výpisu, cestovní náhrada mzdové dimenze pracovního
vztahu navázané na dimenze firmy. Při ruční
úpravě dimenzí řádků v deníku nejde povinnou dimenzi z řádku odebrat.

Firma bez pravidel účtuje stejně jako dřív.

#### Kontrola deníku

Pod seznamem pravidel se za zvolené období spouští **Zkontrolovat deník**.
Výsledek ukáže zaúčtované řádky, kterým podle pravidel chybí hodnota. Souhrn je
po účtech, zdrojích zápisu a vynucení, seznam řádků vede do deníku. Typicky jde
o převzatou historii, automatické zápisy nebo zápisy z doby před zavedením
pravidla. Uzávěrka, otevření účtů a stornované zápisy se nepočítají.

**Pokrytí účtů** ukáže, jaká část řádků na každém syntetickém účtu nese hodnotu
typu dimenze. Účet, který historie členila téměř vždy (aspoň 90 % z deseti
a více řádků), nabídne tlačítko **Vytvořit pravidlo**. Hodí se po převodu
z jiného systému.

#### Pravidla v daňové evidenci

Firma v daňové evidenci účty nemá. Pravidlo se uplatní na pohyby peněžního deníku
a maska se porovná s třídou: výdaj jako **5**, příjem jako **6**. Výchozí hodnota
pravidla doplní pohyb, který hodnotu nemá ani z dokladu, a kontrola pravidel ukáže
pohyby s daňovým příjmem nebo výdajem, kterým povinná dimenze chybí. Podrobnosti
jsou v [kapitole Daňová evidence](74_Danova_evidence.md#74919-dimenze-v-danove-evidenci).

### 114.11.11 Rozpad mezi více hodnot

Náklad, který patří víc střediskům nebo projektům, se dá rozdělit tlačítkem
**Rozpad**:

- na detailu dokladu v panelu Dimenze (rozpad celého dokladu, také u ostatní
  pohledávky nebo závazku a u karty majetku),
- v účetním deníku v úpravě dimenzí řádků (rozpad jednoho řádku).

V rozpadu se vybere typ dimenze a hodnoty s procentem, u řádku deníku také
s částkou. Součet musí dát 100 %, resp. částku řádku. Typ s rozpadem pak nemá
jedinou hodnotu. Když typu později vyberete jedinou hodnotu, rozpad se zruší.

Řádek zápisu se rozpadem nedělí, zůstává jeden se svou částkou. Rozpad se ukládá
jako podíly a všechny sestavy ho počítají poměrem po haléřích: každý díl se
zaokrouhlí na haléře. Kladný zbytek dostane největší podíl (při shodě hodnota
založená dřív). Záporný zbytek se odečítá od největších podílů postupně, nejvýše
do výše jejich dílu. Kladná částka tak nikdy nevytvoří záporný díl.
Výkazy po dimenzi i výkazy s filtrem na dimenzi tak dávají pro hodnotu
stejné číslo a součet po hodnotách sedí na výsledek firmy. Rozpad dokladu se při
zaúčtování přenese na řádky zápisu. Storno zápisu přenese stejný rozpad, takže
odečte přesně to, co původní zápis přičetl. Rozpad splní i povinnou dimenzi
pravidla.

### 114.11.12 Účtotvorná dimenze

Dimenze může kromě analytického členění určovat i analytický účet. Firma, která
vede náklady střediska na vlastních analytikách (518.100 FVE, 518.200 Kancelář),
tak nemusí volit účet na každém dokladu: stačí vybrat středisko.

Nastavení:

1. V editaci typu zaškrtněte **Účtotvorná dimenze**. Účtotvorná může být jen
   jedna dimenze firmy (ani firemní typ vedle skupinového). Pole **Účty, na které
   se mapa uplatní** omezuje výsledkové účty, výchozí je `5, 6`.
2. V editaci hodnoty vyplňte tabulku **Analytické účty**: syntetika (např. 518)
   a cílová analytika (518.100), volitelně platnost od-do. Analytiku lze založit
   přímo z tabulky. Ukládá se společně s hodnotou.

Cílová analytika musí ležet pod zvolenou syntetikou, být aktivní a mít stejnou
daňovou uznatelnost jako syntetika. Dimenze tak nikdy nepřesune náklad mezi
daňový a nedaňový. U skupiny firem jsou hodnoty společné, ale mapa platí pro
firmu, ve které ji nastavíte (každá firma má svůj účtový rozvrh).

Při zaúčtování:

- Řádek na výsledkové syntetice z mapy, jehož hodnota účtotvorné dimenze má
  mapování, se zaúčtuje na analytiku. Rozhoduje výsledná dimenze řádku, ať ji
  dal doklad, položka, produkt, zakázka, klient, pravidlo, mzdy nebo ruční zápis.
- Řádek s rozpadem účtotvorné dimenze (60 % FVE, 40 % Kancelář) se rozdělí na
  řádky po analytikách, na haléř přesně. Každý díl nese jen svou hodnotu, ostatní
  dimenze zůstávají.
- Účet, který zvolil doklad nebo uživatel jako analytiku, se nemění. Mapa
  přepisuje jen syntetiku. Hodnota bez mapování zůstane na syntetice.
- Mapa platí podle data účetního případu. Rozvahové účty se nemapují nikdy, DPH
  ani kontrolní hlášení se nemění.
- Náhled kontace před zaúčtováním ukáže, kam se syntetika přesune.
- Časové rozlišení (381, 384) odkládá a rozpouští náklad i výnos z týchž analytik
  a se stejnými dimenzemi, které nese řádek dokladu (viz [§ 72.4.4](72_Uzaverka.md#7244-kroky-4-a-5-dohadne-polozky-a-casove-rozliseni)).

Změna dimenze u zaúčtovaného dokladu, která by přesunula řádek na jinou
analytiku, se do deníku tiše nepromítne: řádek si ponechá dosavadní dimenzi
a aplikace vyzve k přeúčtování. U dokladu v uzavřeném nebo zamčeném období se
taková změna odmítne. Úprava dimenze přímo na řádku deníku, která by měnila
účet, se také odmítne.

Kontrola uzávěrky (i měsíční kontrola) upozorní na výsledkové zápisy, které
zůstaly na syntetice s mapou, typicky doklad bez střediska.

### 114.11.13 Mzdy

Mzdy mají vlastní číselník středisek, zakázek a činností (Mzdy → Nastavení
mezd → Dimenze). Mzdovou dimenzi lze navázat na hodnotu firemní dimenze, takže
jedno středisko platí pro faktury i mzdy. Vazba smí mířit jen na hodnotu firmy
nebo její skupiny firem a jen na odpovídající druh firemní dimenze:

<!-- cols: 30 70 -->
| Mzdová dimenze | Smí se navázat na |
|---|---|
| Středisko | hodnotu firemní dimenze druhu Středisko |
| Zakázka | hodnotu firemní dimenze druhu Projekt |
| Činnost | hodnotu jiného druhu než Středisko a Projekt (např. systémová Činnost) |

Vazbu jiného druhu editor ani API neuloží. Starší vazbu jiného druhu úprava
názvu nebo platnosti nezmění; kontrola před mzdovým během ji ukáže jako
varování.

#### Mzdy na zakázky krok za krokem

Zakázka se do mzdového zápisu dostane jen přes řetěz mzdová dimenze → firemní
dimenze → zakázka. Mzdová dimenze Zakázka bez vazby nese jen svůj kód
v mzdových sestavách; v deníku po ní nezůstane nic a Ekonomika zakázky mzdy
neuvidí.

1. V `Zakázky` založte zakázku (nebo použijte existující).
2. V `Firma → Dimenze` u typu druhu **Projekt** založte hodnotu a ve vazbě
   hodnoty vyberte tuto zakázku ([§ 114.11.2](#114112-typy-a-hodnoty)).
3. V `Mzdy → Nastavení mezd → Dimenze` klikněte na **Přidat dimenzi** a v poli
   **Firemní dimenze** vyberte hodnotu z kroku 2. Typ se předvyplní na Zakázka,
   název a kód podle hodnoty. U existující mzdové zakázky vazbu doplňte úpravou.
4. Na kartě pracovního vztahu v `Mzdy → Zaměstnanci` přiřaďte vztahu mzdovou
   zakázku, případně rozpad mezi více zakázek (např. 50 / 50).
5. Zahajte mzdový běh. Kontrola před během hlásí mzdové dimenze vztahů běhu,
   které vazbu na firemní dimenzi nemají nebo ji mají na jiný druh, s odkazem
   na `Mzdy → Nastavení mezd → Dimenze`. Varování běh nezastaví; vazba se
   zmrazí do vstupů běhu, takže doplněná až po schválení se do zápisu dostane
   jen opravnou revizí.
6. Po zaúčtování nesou nákladové řádky 521 a 524 vztahu firemní dimenzi
   i zakázku. V podvojném účetnictví počítá Ekonomika zakázky z deníku, takže
   v ní mzdový náklad uvidíte; v daňové evidenci sčítá jen doklady a mzdy
   v ní nejsou.

**Jak poznáte, že je hotovo:** v účetním deníku mají řádky 521 mzdového
předpisu vyplněnou zakázku a v detailu zakázky je v Ekonomice zakázky mzdový
náklad. Editor mzdové dimenze typu Zakázka bez vazby pod polem **Firemní
dimenze** upozorní, že se zakázka do mzdového zápisu nepropíše.

Firma bez zapnutých firemních dimenzí žádné takové varování nedostane; mzdy
účtuje s textovým střediskem jako dosud.

#### Zaúčtování

Při zaúčtování schváleného mzdového běhu:

- Náklady pracovního vztahu (hrubá mzda, pojistné zaměstnavatele na 524,
  příspěvek na spoření u rizikové práce) nesou firemní dimenzi navázané mzdové
  dimenze. Řádky se seskupí podle účtu, strany a dimenzí, takže v deníku je
  například jeden řádek 521 za každé středisko.
- Vztah rozdělený podílem (např. 70 / 30) rozdělí každý svůj náklad podle podílů.
  Haléř, který po dělení zbude, dostane podíl s největším zbytkem, součet tedy
  vždy sedí na haléř.
- Závazky (331, 336, 342 a další) se na střediska nedělí. Dluží se jako celek.
- Mzdový předpis zůstává jeden za firmu. Řádky jsou souhrnné za účet, stranu
  a dimenze, pokud firma v `Mzdy → Nastavení mezd → Automatické účtování`
  nezvolí u **Mzdový předpis** možnost **Po zaměstnancích**. Pak má každý
  zaměstnanec vlastní řádky s osobním číslem a pojistné zaměstnavatele se
  rozdělí na jeho pracovní vztahy.
- Textový kód střediska se na řádky zapisuje dál, sestavy po středisku proto
  fungují i bez vazby.

Opravná revize, která změní jen středisko nebo podíly, odúčtuje původní části
a zaúčtuje nové, celkový náklad se nemění. Bez vazby a bez rozpadu se mzdy
účtují přesně jako dřív.

#### Náklady na zaměstnance po dimenzi

Na přehledu mezd je sestava **Náklady na zaměstnance po dimenzi**. Za zvolený
rok ukáže mzdové náklady každého zaměstnance rozdělené po střediscích nebo
firemních dimenzích (mzdy, pojistné zaměstnavatele, ostatní) a souhrn po
hodnotách. Sestava čte účetní můstek mezd, ne deník, a započítává jen zaúčtované
běhy (u opravených běhů poslední zaúčtovanou revizi). Součet sedí na nákladové
řádky mzdového předpisu v deníku. Sestava se zobrazí jen firmě, která má zapnuté
firemní dimenze nebo eviduje aspoň jednu mzdovou dimenzi.

Pojistné zaměstnavatele se počítá ze součtu vyměřovacích základů celé firmy, a
pokud vztahy nenesou dimenzi, zaúčtuje se jednou částkou. Sestava ho přesto
rozdělí na zaměstnance poměrem jejich vyměřovacích základů, stejně jako podíl
osoby v rozkladu pojištění mzdového běhu, a podíl vztahu promítne do jeho
dimenzí. Součet podílů sedí na firemní částku na haléř. V řádku **Nerozděleno na
zaměstnance** zůstane jen pojistné revize, která si základy jednotlivých vztahů
neuložila; vysvětlení ukáže tooltip u řádku.

### 114.11.14 Sestavy

#### Filtr na dimenzi ve výkazech

**Výsledovka**, **Rozvaha**, **Obratová předvaha** a **Hlavní kniha** mají filtr
na dimenzi: vybere se typ a hodnota, volitelně včetně podřízených hodnot. Sestava
pak obsahuje jen řádky deníku s touto hodnotou, ne protistranu zápisu. Řádek
s rozpadem mezi víc hodnot se započte jen dílem vybrané hodnoty (náklad 60 %
středisko A a 40 % B se do výsledovky střediska A započte šedesáti procenty).
Kontrolní vazby předvahy na celý deník proto s filtrem nemusí sedět. Export do
PDF i XLSX nese v hlavičce řádek **Dimenze** s vybranou hodnotou.

Tlačítkem **Přidat dimenzi** přidáte do filtru další řádek s typem a hodnotou,
nejvýše deset hodnot z nejvýše čtyř různých typů dimenzí. Hodnoty různých typů musí platit zároveň na témže řádku deníku:
filtr Projekt = akce a Středisko = dotace ukáže jen náklady akce hrazené
z dotace, ne ostatní náklady akce ani jiné náklady dotace. U dvou hodnot
stejného typu stačí kterákoli z nich (projekt A nebo B). Volba **včetně
podřízených** platí pro všechny vybrané hodnoty. Řádek s rozpadem se započte
součinem dílů: náklad rozdělený 60 % na akci a celý z dotace dá 60 %, rozpad
50 % na akci a 50 % z dotace dá čtvrtinu, zaokrouhlenou na haléře. Proto
u řádků s rozpadem v obou dimenzích nemusí součet přes všechny kombinace
hodnot sedět na haléř. Výkazy po dimenzi a peněžní tok po dimenzi pracují dál
s jedním typem a jednou hodnotou.

Rozvaha po dimenzi dává smysl u projektu nebo zakázky, jejíž doklady nesou
hodnotu na všech řádcích (dimenze z hlavičky dokladu). Vyrovnaná je jen tehdy,
když hodnotu nesou obě strany zápisů. Úhrada faktury projektu v bance bez
projektu nechá pohledávku projektu v rozvaze otevřenou.

#### Filtr na dimenzi v seznamech faktur a v evidenci DPH

Seznamy **vydaných** a **přijatých faktur** mají filtr **Dimenze** se stejným
výběrem hodnot (tlačítko **Přidat dimenzi**, volba **včetně podřízených**).
Doklad vyhovuje, když hodnotu nese na hlavičce, na některé položce nebo
v rozpadu hlavičky či položky. Doklad rozdělený mezi víc hodnot se proto
ukáže u každé z nich celý. Filtr je součástí uložených filtrů, knihy faktur
(export seznamu) i hromadných akcí nad filtrem.

**Kniha DPH**, soupisy oddílů kontrolního hlášení a sestava **DPH podle
dimenze** (`Daně`) dělí DPH dokladu po položkách: položka s vlastní hodnotou
patří své hodnotě, ostatní položky hodnotě hlavičky, rozpad se dělí podle
podílů na haléře. Výchozí dimenze klienta, zakázky a produktu ani pravidla
dimenzí se tu nepoužijí, rozhoduje jen to, co je zadané na dokladu. Evidenci
DPH lze filtrovat podle hodnot jednoho typu. Podrobnosti a kontrola na
přiznání a na obrat účtu 343 jsou v [kapitole Kniha DPH](42_Kniha_DPH.md#4295-dimenze-v-evidenci-dph).

#### Výkazy po dimenzi

V daňové evidenci se statistika i výsledovka po dimenzi počítají z peněžního
deníku: výnosy jsou daňové příjmy a náklady daňové výdaje, hodnotu nese doklad
pohybu. Postup je v [kapitole Daňová evidence](74_Danova_evidence.md#74919-dimenze-v-danove-evidenci).

V menu **Grafy → Dimenze** je roční statistika za zvolený typ dimenze. Ukazuje
zaúčtované výnosy, náklady, zisk nebo ztrátu, ziskovou marži, podíl částek
přiřazených k hodnotě a částky bez hodnoty. Graf sleduje měsíční vývoj a
srovnává celý typ s minulým rokem; další graf porovnává kumulovaný zisk.
Tabulka porovnává hodnoty dimenze mezi sebou. Kliknutím na hodnotu vyfiltrujete
karty, měsíční vývoj a spodní tabulku. Nulové hodnoty se v tabulkách nevypisují.
Každá tabulka končí řádkem **Celkem** a má vlastní export do XLSX a PDF.
Export porovnání hodnot zahrnuje všechny nenulové hodnoty, export po firmách a
měsících respektuje právě zvolenou hodnotu dimenze.
U globální dimenze se jako výchozí zobrazí součet všech firem, ke kterým má
uživatel účetní přístup; lze vybrat i konkrétní firmu skupiny. Součet za skupinu
obsahuje také tabulku po firmách, která se řídí zvolenou hodnotou dimenze.
Čísla vycházejí ze zaúčtovaného deníku a používají stejná pravidla jako
výsledovka po dimenzi, včetně poměrného rozdělení řádků. Pokud jsou evidované
nedaňové náklady, sestava je oddělí od daňově uznatelných podle pravidla
podkladů DPPO/DPFO: nedaňový účet nebo nedaňová přijatá faktura. Daň z příjmů
na účtech 59x se vykazuje zvlášť, aby se nemíchala s oběma skupinami nákladů.

Menu **Účetnictví → Výkazy po dimenzi** má dvě záložky. Tlačítko **Export XLSX**
stáhne aktivní záložku. Výsledovku lze stáhnout také jako PDF.
Změna dimenze, větve, období nebo dalších filtrů sestavu rovnou znovu načte.
Nulové hodnoty dimenzí, účty a sloupce bez pohybu se v zobrazení skrývají.
Zisk se zobrazuje zeleně a ztráta červeně.

**Výsledovka** ukáže pro hodnoty jednoho typu výnosy, náklady a výsledek.
Nadřízená hodnota sčítá celou větev, řádek **Bez hodnoty** doplní součet do
výsledku firmy za období. Nad tabulkou jsou souhrnné částky a porovnání
největších zisků a ztrát podle hodnoty. Sestavu lze omezit:

- **Větev**: jen vybraná hodnota a její podřízené (účelová výsledovka projektu
  a jeho etap),
- **Odpovědná osoba**: jen hodnoty, u kterých je osoba uvedená jako odpovědná,
  včetně jejich větví.

S omezením se řádek Bez hodnoty nevykazuje a součet není výsledek celé firmy.
Volba **Rozpad po účtech** přepne tabulku na syntetické účty: řádky jsou účty
výnosů a nákladů, sloupce hodnoty nejvyšší úrovně (nebo vybraná větev či hodnoty
odpovědné osoby) a Bez hodnoty, poslední řádek je výsledek sloupce. XLSX obsahuje
strom hodnot i list s rozpadem po účtech.

Pod sestavou jsou odkazy na **Rozvahu**, **Obratovou předvahu** a **Hlavní knihu**.
Stejné odkazy jsou u každé hodnoty v tabulce a předají její dimenzi i aktuální
období. Z těchto sestav se lze prokliknout zpět do výsledovky po dimenzi i mezi
ostatními sestavami. Volby se uchovávají v URL. Navazující sestavy se vztahují
k aktuální firmě, nikoli k součtu skupiny firem.
Pokud zvolené datumy zasahují do více účetních období, hlavní kniha otevře
režim všech období. Rozvaha a obratová předvaha pracují s jedním obdobím:
vyberou období koncového data, předvaha rozsah omezí a obě stránky na úpravu
upozorní.

Záložka **Výsledovka** má navíc odkaz **Doklady**, u každé hodnoty i pod sestavou.
Otevře **Účetní deník** se stejným obdobím a hodnotou včetně podřízených, bez
zvolené větve za celé období. Náklady řádku tam doložíte volbou **Soupiska
dokladů** v nabídce **…**, viz [§ 52.14.3.4](52_Ucetni_denik.md#521434-export-pdf-xlsx).
Deník ukazuje celé zápisy, tedy i úhrady se stejnou dimenzí; soupiska z nich
počítá jen účty ve zvoleném rozsahu. Je-li v Deníku zapnutý **Filtr firmy**,
výběr dál zúží. Počáteční stavy zadané nebo převzaté přímo na nákladové účty
(převod uprostřed roku) výsledovka započte, soupiska ne, protože k nim v aplikaci
není doklad. Odkaz chybí u součtu za více firem a u období, které začíná v roce
vedeném v daňové evidenci. Při výběru podle odpovědné osoby je jen u jednotlivých
hodnot v tabulce, kterou volba **Rozpad po účtech** nahrazuje; pro odkaz ji
vypněte. Sloupce odhadu do konce roku odkaz nezahrnuje.

U globálního typu lze zapnout **Sečíst všechny firmy skupiny** a potom volitelný
**Rozpad po firmách**. Tabulka ukáže výnosy, náklady a výsledek každé přístupné
firmy pro stejný výběr hodnot a období, nulové firmy vynechá a skončí součtem.
Při zapnutí rozpadu se tabulka přidá také do PDF a jako samostatný list do XLSX.

#### Odhad do konce roku po dimenzi

Volba **Zahrnout odhad do konce roku** přidá k výsledovce za hodnotami stejný
odhad, jaký je pod [výsledovkou po účtech](58_Vysledovka_druhova.md#58761-odhad-do-konce-roku-nezauctovano),
rozdělený po hodnotách dimenze. Sloupce jsou podbarvené a nad tabulkou je
štítek **Odhad, nezaúčtováno**: nic z nich není v účetnictví.

<!-- cols: 30 70 -->
| Sloupec | Obsah |
|---|---|
| Zaúčtováno s pozdějším datem | zaúčtované zápisy datované po dni **Do** až do konce období, se stejným výběrem zápisů a hodnot jako výsledek sestavy; jen když **Do** leží před koncem období |
| Odhad časového rozlišení | nezaúčtované časové rozlišení z náhledu uzávěrky ([kap. 72](72_Uzaverka.md)); náklady a výnosy příštích období leží na hodnotách řádků dokladů, ze kterých se odkládají, stejně jako je zaúčtuje krok uzávěrky (rozpad mezi víc hodnot po haléřích); rozlišení drobného majetku, rozpuštění z minulého roku a agenda Časové rozlišení jsou v řádku **Bez hodnoty** |
| Odhad odpisů | nezaúčtované účetní odpisy roku podle plánu na hodnotách karty majetku ([§ 114.11.8](#114118-majetek)), stejně jako je dostane zaúčtovaný odpis |
| Odhad ostatní uzávěrky | jen když je nenulový: kurzové rozdíly a konečný stav zásob, vždy v řádku **Bez hodnoty** |
| Odhad VH | výsledek sestavy plus předchozí sloupce |

Nadřízená hodnota sčítá celou větev jako ostatní sloupce. Řádek **Celkem**
sloupce Odhad VH je odhad výsledku hospodaření před zdaněním firmy z bloku
odhadu; pod tabulkou je tato kontrola uvedená. Kdyby součet po hodnotách
nesouhlasil (účetnictví se mezi výpočty změnilo), sloupce se nezobrazí
a sestava vyzve k novému načtení. Daň z příjmů se po hodnotách nerozpočítává.
Návrhy k potvrzení (opravné a dohadné položky) se nezapočítávají, stejně
jako v bloku odhadu.

Volba je k dispozici jen pro jednu firmu v podvojném účetnictví, u sestavy
od prvního dne otevřeného účetního období do dne uvnitř něj, bez rozpadu po
účtech a uživateli s právem na přiznání k dani z příjmů. Odhad má jen
právnická osoba v rámci 500 bez zaúčtované daně z příjmů za rok; jinak
sestava uvede důvod. XLSX má sloupce odhadu za sloupcem Výsledek, PDF je
přidá jako samostatnou tabulku s označením **Odhad, nezaúčtováno**.

**Peněžní tok** počítá tok nepřímou metodou za celou firmu nebo za vybranou
hodnotu:

<!-- cols: 34 66 -->
| Řádek | Obsah |
|---|---|
| Výsledek hospodaření | výnosy mínus náklady |
| Úpravy o nepeněžní operace | změna oprávek a opravných položek (07x až 09x, 19x, 29x, 39x) a rezerv (45x) |
| Změna pracovního kapitálu | změna pohledávek, závazků, zásob a ostatních účtů tříd 1 až 3 |
| B. Investiční činnost | dlouhodobý majetek (0xx) a krátkodobý finanční majetek (25x) |
| C. Finanční činnost | třída 4 kromě rezerv, úvěry 231 a 232, vlastní podíly 252 |

Každá změna rozvahového účtu se počítá z řádků, které hodnotu nesou (u rozpadu
jejich díl). Pod výkazem je pohyb na peněžních účtech (211, 213, 221, 261)
ve stejném výběru řádků. Za celou firmu musí vyjít stejně jako čistý tok.
U hodnoty dimenze **Rozdíl** ukazuje peníze, které hodnotu nenesou, typicky
úhradu faktury projektu v bance bez projektu. Oficiální přehled o peněžních
tocích do závěrky je v sekci **Peněžní toky a kapitál**.

#### Součet za skupinu firem

U globálního typu (projekt sdílený skupinou firem, viz [Firemní a globální
dimenze](#114111-firemni-a-globalni-dimenze)) lze v obou záložkách zaškrtnout
**Sečíst všechny firmy skupiny**. Sečtou se firmy skupiny, ke kterým máte účetní
přístup. Firmy, ke kterým přístup nemáte, se nesečtou a sestava uvede jen jejich počet.

### 114.11.15 Oprávnění a licence

Dimenze jsou součástí licencovaného účetnictví. Lze je zapnout a používat během
zkušební doby nebo s platnou licencí, která odemyká účetní modul. Po jejím
skončení zůstane nastavení firmy uložené, ale dimenze se nezobrazí a nelze s nimi
pracovat, dokud nebude licence znovu platná.

Číselník dimenzí a výběry na dokladech vidí uživatel s právem číst účetnictví,
měnit je smí uživatel s právem zápisu do účetnictví. Zapnutí dimenzí patří
k nastavení firmy, skupinu firem spravuje správce firmy. Výchozí dimenze klienta
a zakázky smí měnit ten, kdo smí upravovat klienta, resp. zakázku. Výchozí
dimenze bankovního účtu smí měnit uživatel s právem zápisu do účetnictví, stejně
jako hromadně nastavit dimenze vybraným vydaným fakturám. Přes API token hromadná
úprava dimenzí nejde. Schvalování přijatých dokladů řídí oprávnění **Schvalovat přijaté doklady**;
odeslání ke schválení a jeho zrušení patří ke změně stavu přijaté faktury.

### 114.11.16 Převod z Money S3

Převod z Money S3 dimenze zapne a středisko i zakázku z deníku Money převede na
dimenze. Podrobnosti v kapitole [Přechod z Money S3](106_Prechod_z_Money_S3.md).

### 114.11.17 Systémové dimenze a původ přiřazení

Systémový typ má vlastní identitu nezávislou na názvu a kódu vlastního typu.
Vlastní typ se stejným kódem se automaticky nepřevádí. Rámec 504
rozlišuje činnost (hlavní nebo hospodářskou), druh činnosti a předběžné daňové
zařazení. Rámec 504 se zapíná v nastavení firmy. Předběžné daňové
zařazení samo nepotvrzuje daňové posouzení ani nárok na osvobození a systém
automaticky nevybírá hlavní činnost ani předmět daně.

Označení **Systémová dimenze** znamená, že typ nelze odstranit ani vypnout.
Označení **Vestavěná hodnota** označuje pevný význam, který nelze přejmenovat,
přesunout, vyřadit ani smazat. Odpovědnou osobu a poznámky lze upravit.
Kód vestavěné hodnoty je interní označení jejího významu, proto se ve výběrech,
štítcích seznamů, sestavách a jejich exportech ukazuje jen její název. Kód
zůstává v API a v profilu firmy. Hlavní a hospodářská činnost a hodnoty
předběžného daňového zařazení mají ve výběrech a sestavách název v jazyce
aplikace; štítky seznamů a exporty je uvádějí česky. Název systémového typu je
údaj firmy a zobrazuje se tak, jak je uložený.
Název a význam použité systémové
hodnoty, její kód a zařazení do stromu zůstávají zachované i v otevřeném období.
Pro nový význam je nutná nová hodnota. Provozní poznámky a odpovědnou osobu lze
měnit. Vlastní druh činnosti lze ukončit a později znovu zpřístupnit, jeho
historické částky a název zůstávají v sestavách. Na nový účetní řádek ukončenou
hodnotu nelze přiřadit. Dosavadní přiřazení lze ponechat beze změny a storno je
převezme z původního zápisu. Pevné systémové hodnoty nelze
přejmenovat ani ukončit. Tato přísnější pravidla nemění správu vlastních dimenzí.

Přiřazení uchovává známý původ hodnoty, například přímý výběr, výchozí hodnotu
klienta, zakázky, produktu nebo bankovního účtu, konkrétní účetní pravidlo,
pravidlo účtování bankovních pohybů či účetní modul. Kopie a
storno zachovají původ převzatého přiřazení. U starších přiřazení bez doloženého
původu zůstává původ neznámý; opětovné uložení stejné hodnoty jej nedoplňuje
odhadem.

Povinné systémové dimenze rámce 504 platí také pro systémové účetní zdroje.
U závěrky a otevření se kontrolují rozvahové řádky. Když zápis činnost nebo jinou
povinnou systémovou dimenzi nemá ani po výchozích hodnotách, odmítne se hláškou
s účtem a chybějící dimenzí. Doplňte ji na doklad nebo zápis, případně nastavte
pravidlo dimenze s výchozí hodnotou (**Firma → Dimenze → Pravidla**). Nezávislé procentní rozpady
více systémových os na jednom řádku se odmítnou, protože neurčují jejich
společné kombinace.

#### Založení systémových dimenzí a Činnost odvozená ze střediska

Firma, která v nastavení přejde na rámec 504, dostane systémové dimenze hned.
Firmě účtující podle vyhlášky 504, které chybí (například spolek založený před
touto úpravou), nabídne stránka `Firma → Dimenze` upozornění a tlačítko
**Založit systémové dimenze**. Tlačítko smí použít správce firmy. Založení je
bezpečné opakovat.

Po založení vyžaduje deník Činnost na každém řádku tříd 5 a 6 ze všech zdrojů,
tedy i u mezd. Aby se nemusela zadávat ručně, nastavte ji u hodnot vlastní
dimenze, typicky Střediska:

1. Otevřete `Firma → Dimenze`, typ **Středisko** a u hodnoty klikněte na úpravu.
2. V poli **Činnost (Rámec 504)** zvolte hlavní nebo hospodářskou činnost a uložte.
3. Řádek hodnoty ukáže štítek **Činnost: …**.

Řádek nákladů nebo výnosů s touto hodnotou pak Činnost dostane sám při zaúčtování
dokladu, banky, pokladny, ruční úpravě dimenzí i u mezd (také podle textového
střediska mzdového řádku). Rozpad střediska 50 : 50 na hlavní a hospodářskou
činnost se přenese ve stejném poměru. Výslovně zadaná Činnost má přednost. Když
dvě dimenze řádku ukazují na různou Činnost nebo některá hodnota rozpadu Činnost
nemá, nedoplní se nic a rozhodne účetní. Přiřazení nese původ **odvozeno**
s odkazem na hodnotu, ze které vzniklo.

Už zaúčtované řádky doplníte v `Uzávěrka → Daňové posouzení činností` tlačítkem
**Hromadně doplnit členění** na záložce **Odvodit ze střediska**
([§ 72](72_Uzaverka.md)). Celou firmu najednou nastaví také příkaz serveru
`api/bin/setup-nonprofit-activity.php` (bez `--apply` jen ukáže, co udělá).

### 114.11.18 Společné alokace

Stránka **Účetní nástroje → Společné alokace** zachovává doložené společné
kombinace činnosti, druhu činnosti, předběžného daňového zařazení a případných
dalších dimenzí. Přeúčtování patří do otevřeného a nezamčeného období rámce 504.
Zdroj může pocházet i z uzavřeného období stejného rámce; jeho účetní zápis se
nepřepisuje.

1. Založte klíč s kódem, názvem, vysvětlením a účinností. Datum **Do** je první
   den, kdy verze již neplatí. Verze jsou neměnné a jejich intervaly se nesmějí
   překrývat. Pro opravu ve stejném intervalu založte nový klíč.
2. Zadejte celé společné kombinace dimenzí. U váženého rozdělení doložte hodiny,
   plochu, výnosy nebo pevný poměr. Pokud více nezávislých procentních rozpadů
   nedokládá jejich vzájemnou souvislost, použijte režim přesných částek a
   doložte částku každé kombinace u každého zdrojového řádku. U cizí měny se
   zadávají také částky v měně dokladu. Samotné souhlasící procentní součty
   neurčují společné kombinace.
3. Vyberte datum přeúčtování, vyhledejte zdrojové řádky a připravte náhled.
   Prohlédněte kompenzaci původního zařazení i cílové řádky. Částky se rozdělí
   přesně na haléře; nevzniká výchozí hlavní činnost ani automaticky zvolený
   předmět daně.
4. Vyplňte důvod a potvrďte zaúčtování. Aplikace znovu ověří aktuální zdroje,
   klíč, otevřené období a shodu náhledu. Změněný podklad vyžaduje nový náhled.

Zúčtování fondu, tedy výnos na účtu 648 proti řádku fondu 911 ve stejné dvojici
(u zápisu bez dvojic kdekoli v zápisu), ani jeho storno společně alokovat nelze.
Takový řádek se mezi zdroji nenabízí a náhled ho odmítne. Přeúčtování by cílovým
řádkům vzalo vazbu na fond a daňové posouzení by výnos z daru přes fond nemohlo
spárovat s jeho přijetím. Činnost a předběžné daňové zařazení zúčtování určete
přímo na jeho zápisu. Byla-li alokace výnosu na účtu 648 už dříve zrušena
v jiném účetním období, nejde zápis výnosu změnit tak, aby v něm nově
vzniklo zúčtování fondu, protože daňové posouzení by výnos nemohlo vyrovnat se zrušením
alokace.
Alokace zúčtování fondu, která už v datech je, do daňového posouzení (podle
pravidel s dary přes fond) nevstupuje: zdrojový řádek 648 zůstává zúčtováním fondu
s vazbou na přijetí daru a kompenzace, cíle ani jejich zrušení se neposuzují.
Výsledek je stejný jako u zúčtování bez alokace. Má-li zdrojový řádek činnost
a předběžné daňové zařazení, alokaci rušit nemusíte. Chybí-li, posouzení je hlásí
u zdrojového řádku; zdroj alokace měnit nejde, členění na něm proto doplníte až po
zrušení alokace ke dni v jejím období.

Při tvorbě váženého klíče lze načíst **Návrh vah podle výnosů**. Zdrojové
období je samostatné a oba jeho krajní dny jsou zahrnuté. Návrh sčítá
zaúčtované výnosové řádky po celých trojicích systémových dimenzí, včetně
účetního účinku storen. Technický uzávěrkový převod ani jeho storno do
výnosů nevstupují. Chybějící členění, nezávislé procentní rozpady, záporné
váhy nebo více než 200 kombinací převzetí návrhu zablokují.

Načtení návrhu formulář nemění. Tlačítko **Převzít návrh do formuláře**
nahradí kombinace a nastaví podklad Výnosy; platnost klíče a vysvětlení
ponechá. Převzetí vyžaduje vážený režim bez dalších dimenzí. Zkontrolujte
vhodnost poměru a doplňte vysvětlení, potom verzi samostatně uložte.
Návrh nepotvrzuje daňovou ani právní správnost zvoleného rozdělení.

Historie obsahuje neměnné podklady, odkaz do deníku, audit a případné storno.
Použitý zdroj ani vytvořený alokační zápis nelze ručně změnit či smazat.
Zrušení alokace vyžaduje důvod a datum v účetním období alokace, které je
otevřené. Pole data zrušení v detailu alokace nabídne jen dny od data alokace
do konce jejího účetního období. Uzavřené období nejdřív znovu otevřete (vezměte zpět kroky Uzavření
knih a Otevření nového roku). Schválené nebo uzamčené období ani období po lhůtě
pro znovuotevření už otevřít nejde a alokace pak zůstává konečná. Náhled i detail
alokace na to upozorní. Zrušení vytvoří přesný protizápis a uvolní zdrojové řádky
pro nové doložené rozdělení. Opakování stejné operace nevytváří další zápis.
Předběžné daňové zařazení nenahrazuje potvrzené daňové posouzení.

Zrušená alokace se v podkladech daňového posouzení činností vyrovná: alokační
zápis ani protizápis do podkladů nevstupují a zdrojový řádek se posuzuje jako
běžný řádek se svým členěním. Zdrojový doklad pak jde opravit i odúčtovat.
Posouzení potvrzené dřív platí dál, dokud zdroj neopravíte. Opravíte-li zdroj
zrušené alokace v roce, který je ještě otevřený, posouzení zastará a potvrďte ho
znovu. Rozepsaný koncept z dřívějška obnovte. Byla-li alokace dříve zrušena
v jiném účetním období, než je období alokace, v období alokace platí a její
zdrojový řádek zůstává zamčený: zdrojový zápis nejde smazat, znovu zaúčtovat ani
změnit účet, stranu nebo částku zdrojového řádku. Storno zápisu, členění
a přeúčtování ostatních řádků zápisu projdou; opravu zdroje zaúčtujte stornem
a novým zápisem.
Změnil-li se zdrojový řádek dřív, podklady daňového posouzení obou období původ
cílů alokace nedoloží a skončí chybou. Hláška uvede alokaci (datum, důvod,
zrušení) a zdrojový zápis s účtem, stranou a částkou v alokaci a v deníku
a nabídne odkazy na zápis a na alokaci. Zdrojový řádek přeúčtovaný na jiný účet
vrátíte přeúčtováním zpět na účet z alokace (Účetnictví → Přeúčtovat doklady),
odkaz z hlášky formulář předvyplní. Změněnou stranu nebo částku ani smazaný či
přepsaný řádek vrátit nejde; podklady pak opraví jen zásah do dat, obraťte se
na podporu MyÚčto.

Náhled a historii může číst uživatel s právem číst účetnictví. Klíče,
zaúčtování a storno vyžadují právo zápisu a přihlášení přes web nebo API
token s [Plným zápisem](103_API.md#103973-plny-zapis-tokenem-systemwrite).
Běžné API tokeny a MCP poskytují čtení klíčů, zdrojů a historie v rozsahu dostupné firmy.

## 114.12 Související kapitoly

- [Zisk](11_Zisk.md) - souhrnný přehled firmy
- [Přijaté faktury](23_Prijate_faktury.md) - schvalování a dimenze na přijatých dokladech
- [AI extrakce](25_AI_extrakce.md) - dimenze při vytěžení dokladů
- [Majetek](28_Majetek.md) - dimenze karet majetku
- [Přechod z Money S3](106_Prechod_z_Money_S3.md) - převod středisek a zakázek
