# 21. Importy (Pohoda XML, ISDOC/ISDOCX, PDF/A-3, iDoklad API, Fakturoid API, Stereo NX)

> Návod, jak do MyÚčta přenést historické vystavené a přijaté faktury z jiného
> systému: ze souborů (Pohoda XML, ISDOC, ISDOCX, PDF/A-3), přímo z iDokladu
> a Fakturoidu, nebo celou agendu ze zálohy Stereo NX. Pro každého, kdo
> přechází na MyÚčto a nechce doklady opisovat.

## 21.1 Kdy to potřebujete

- Přecházíte z Pohody, iDokladu, Fakturoidu, Superfaktury nebo programu
  s podporou ISDOC a chcete převzít vystavené faktury.
- Máte přijaté faktury od dodavatelů jako ISDOC, ISDOCX nebo PDF s vloženým
  ISDOC a nechcete je zadávat ručně.
- Chcete jednorázově přenést kontakty, faktury a bankovní pohyby z iDokladu
  nebo Fakturoidu včetně skutečného platebního stavu.
- Máte zálohu Stereo NX a chcete z ní převést účetnictví.
- Import skončil chybou nebo hláškou v reportu a potřebujete vědět, co dál.

Existují tři cesty. Zvolte podle zdroje dat:

<!-- cols: 26 40 34 -->
| Zdroj | Kde v aplikaci | Postup |
|---|---|---|
| Soubory (Pohoda XML, ISDOC, ISDOCX, PDF/A-3, ZIP) | `Prodej → Import a export → Import faktur` (vydané), `Nákup → Import a export → Import faktur` (přijaté) | [§ 21.3](#213-krok-za-krokem-import-vydanych-faktur-ze-souboru), [§ 21.4](#214-krok-za-krokem-import-prijatych-faktur-ze-souboru) |
| iDoklad nebo Fakturoid přes API | `Firma → Externí integrace` | [§ 21.5](#215-krok-za-krokem-import-z-idokladu), [§ 21.6](#216-krok-za-krokem-import-z-fakturoidu) |
| Záloha Stereo NX | `Systém → Přechod z jiných účetních systémů` | [§ 21.7](#217-krok-za-krokem-prevod-ze-stereo-nx) |

## 21.2 Než začnete

1. **Správná firma.** Přepněte se v aplikaci na firmu, do které importujete.
   Směr určuje položka menu. **Prodej → Import a export** očekává aktuální firmu jako
   dodavatele, **Nákup → Import a export** jako odběratele. Kontrola IČO brání tomu,
   aby se do firmy omylem importoval cizí doklad.
2. **Oprávnění k importu.** Záložka **Import faktur** vyžaduje oprávnění k zápisu do importů a není dostupná klientské roli.
   Bez práva k importu uvidíte v interním menu u dostupných agend pouze položku **Export**.
3. **Databázové migrace (jen import zahraničních dokladů).** Správce musí mít
   spuštěné migrace (`php api/bin/migrate.php`), jinak se import zahraničních
   dokladů nerozběhne (viz [§ 21.9.7.1](#21971-nez-spustite-import)).
4. **Zdrojová data jsou strukturovaná.** Soubor musí být Pohoda XML, ISDOC,
   ISDOCX, PDF/A-3 s vloženým ISDOC, nebo ZIP s takovými doklady. Běžné PDF bez
   strukturovaných dat nejde importovat (viz [§ 21.9.9](#2199-pdfa-3-a-isdocx-import)).
5. **Přihlašovací údaje ke zdrojovému systému** (jen u iDokladu a Fakturoidu):
   Client ID a Client Secret, u Fakturoidu navíc slug účtu.
6. **Vyzkoušejte nanečisto.** U iDokladu a Fakturoidu pusťte první běh jako
   zkoušku (dry-run).

> [!TIP]
> Chcete-li klienty založit ručně se správnou výchozí měnou a paušálem,
> udělejte to před importem. Import pak použije existující karty a nebude
> volat ARES.

## 21.3 Krok za krokem: import vydaných faktur ze souboru

1. Přepněte se na firmu, která je na dokladech dodavatelem.
2. Otevřete `Prodej → Import a export → Import faktur`.
3. Přetáhněte soubory do rámečku, nebo na něj klikněte a vyberte je. Přijímá se
   `.xml` (Pohoda dataPack), `.isdoc`, `.isdocx`, `.pdf` (PDF/A-3 s vloženým
   ISDOC) a `.zip` s exportovanými doklady.
4. V rámečku **Režim převzetí dokladů** zvolte, jak se má import zachovat
   k dokladu, který si odporuje nebo nesedí na data v MyÚčtu. Výchozí je
   **Převzít přesně a upozornit na neshody** (viz níže).
5. Zkontrolujte seznam **Vybrané soubory** a klikněte na **Importovat**.
6. Počkejte, až se soubory nahrají. Import pak běží na pozadí a ukazuje
   průběh (zpracováno *n* z *N* dokladů a počty vytvořeno, přeskočeno, chyb).
7. Stránku můžete zavřít, import doběhne i bez ní. Chcete-li ho přerušit,
   klikněte na **Zastavit import**.
8. Po dokončení projděte **Souhrn importu** a tabulku výsledků. Přepínač
   **Jen problémové** ukáže jen doklady, které potřebují pozornost.
9. Doklady, které je potřeba dopracovat, otevřete přes odkaz v posledním sloupci
   tabulky.

**Jak poznáte, že je hotovo:** V reportu mají doklady stav **vytvořeno**
(nebo **už existoval**, pokud je import opakujete), v souhrnu nezbývá žádná
**chyba** a nad tabulkou není varování o zastaveném importu.

**Režim převzetí dokladů** rozhoduje, co import udělá s dokladem, který si
odporuje sám se sebou nebo s údaji v MyÚčtu:

<!-- cols: 26 37 37 -->
| Situace v souboru | Převzít přesně a upozornit na neshody | Automaticky opravovat |
|---|---|---|
| Položka má sazbu DPH (např. 21 %), ale daň je nulová | Položka se převezme bez daně, celkem sedí na původní doklad. Varování řekne, jak se plnění zařadilo do přiznání (např. dodání zboží do jiného členského státu), nebo že to z dokladu určit nejde. | Daň se dopočítá ze sazby, varování na rozpor upozorní. |
| Odběratel má IČO, pod kterým karta v MyÚčtu nebo ARES vede jinou firmu (jiné DIČ, zemi nebo název) | Doklad se s touto kartou nespáruje, odběratel se převezme podle dokladu. Varování ukáže obě sady údajů. | Doklad se spáruje podle IČO. |
| Doklad neuvádí zemi odběratele | Země se převezme z prefixu DIČ odběratele (např. SK). | Země zůstane Česká republika. |
| Odběratel má IČO vaší vlastní firmy, ale jiné DIČ nebo název | V obou režimech se IČO u odběratele vynechá a odběratel se převezme podle jména, adresy a DIČ z dokladu. Odběratelem nikdy nebude vaše firma jen kvůli IČO. Varování vás vyzve k opravě ve zdrojovém systému. | Stejně jako vlevo. |

Při převodu firmy z jiného systému nechte přísný režim: doklady pak odpovídají
původní evidenci a podaným přiznáním a neshody najdete jmenovitě ve varováních
u dokladů. Automatické opravy se hodí spíš pro jednorázový import vlastních
dokladů, u kterého víte, že zdrojový soubor je neúplný. V obou režimech projděte
po importu doklady s varováním a opravte je ve zdrojovém systému nebo na dokladu.

Netrefili jste se s exportem? Tlačítkem **Zahodit tuto dávku** smažete právě
naimportované doklady a můžete nahrát opravený soubor. Zaúčtované, zamčené nebo
uhrazené doklady se hromadně nemažou, otevřete je jednotlivě.

V podvojném účetnictví se vydané faktury s datem účetního případu v období firmy
při zapnutém automatickém zaúčtování ihned zapíšou do deníku. Pokud zaúčtování
selže, faktura zůstane uložená a důvod najdete ve varování u dokladu.

## 21.4 Krok za krokem: import přijatých faktur ze souboru

1. Přepněte se na firmu, která je na dokladech odběratelem.
2. Otevřete `Nákup → Import a export → Import faktur`.
3. Přetáhněte soubory (Pohoda XML, ISDOC, ISDOCX, PDF/A-3 s vloženým ISDOC,
   ZIP) nebo je vyberte kliknutím. Lze vybrat více souborů najednou.
4. Zaškrtněte **Založit jako koncept** jen u dávky, kterou chcete nejdřív
   projít. Bez zaškrtnutí vzniknou doklady rovnou jako přijaté a máte-li zapnuté
   automatické zaúčtování přijatých dokladů, rovnou se i zaúčtují. Před importem
   historických dokladů, které už v deníku jsou, automatiku vypněte nebo použijte
   koncepty, jinak by se zaúčtovaly podruhé.
5. Klikněte na **Importovat** a sledujte průběh stejně jako v
   [§ 21.3](#213-krok-za-krokem-import-vydanych-faktur-ze-souboru).
6. Projděte report (**Vytvořeno / Přeskočeno / Chyba**) a otevřete doklady, které
   zůstaly nezaúčtované. Zkontrolujte dodavatele, období, DUZP, částky, DPH
   klasifikaci a nárok na odpočet.

**Jak poznáte, že je hotovo:** Doklady jsou v `Nákup → Přijaté faktury`
(jako přijaté, nebo jako koncepty, pokud jste zaškrtli **Založit jako koncept**)
a v reportu nezbývá žádná chyba.

Jednu přijatou fakturu vložíte bez stránky Import: na
`Nákup → Přijaté faktury → Nová přijatá faktura` přetáhněte `.isdoc`, `.isdocx`
nebo PDF/A-3 s vloženým ISDOC. Vznikne předvyplněný koncept ke kontrole. Tuto
cestu smí použít každý uživatel s právem vytvářet přijaté faktury, včetně
klientské role.

PDF bez vloženého ISDOC patří do `Nákup → AI import`, případně do scan inboxu
(viz [§ 21.9.14](#21914-import-prijatych-faktur-pravidla-a-scan-inbox)).

### 21.4.1 Otevřené položky k datu zahájení z Excelu

Zaúčtujte [otevírací rozvahu](68_Aktivace_ucetnictvi.md#684-krok-za-krokem-oteviraci-rozvaha) v otevřeném období. Pak v `Prodej → Import a export` nebo `Nákup → Import a export` vyberte záložku **Otevřené položky** a stáhněte šablonu XLSX. Pro každou agendu použijte vlastní soubor.

- Do sloupce **Typ** zadejte `vydaná` v prodeji, `přijatá` v nákupu nebo `záloha` v odpovídající agendě. Použijte účty **311** pro pohledávku, **321** pro závazek, **324** pro přijatou zálohu od odběratele nebo **314** pro zálohu poskytnutou dodavateli. Můžete uvést přesnou analytiku, například `311.001`.
- Doplňte číslo dokladu, VS, údaje partnera, data, měnu, celkovou částku a zůstatek k zahájení. **Datum vystavení** i **DUZP** musí předcházet dni zahájení. Prázdné DUZP se převezme z data vystavení. Datum můžete zadat jako datum Excelu nebo ve formátu RRRR-MM-DD. Pro měnu CZK použijte prázdný kurz nebo 1. U cizí měny uveďte kurz v Kč za jednotku v ocenění počátečního stavu.
- Rozdíl **Částka celkem** a **Zbývá uhradit** se převezme jako historická úhrada. U běžné faktury musí být zůstatek k úhradě kladný. Na účtu záloh je otevřená dříve zaplacená, dosud nevyúčtovaná část. U plně zaplacené zálohy uveďte jako zůstatek k úhradě nulu. Import zachycuje souhrn, doklady k DPH a případné dřívější částečné vyúčtování je třeba doložit samostatně.
- Aplikace hledá partnera podle IČO. Nové karty ukáže v náhledu včetně údajů z ARES. U položek bez IČO nebo při nenalezení IČO v ARES použije název ze souboru po potvrzení. Více odpovídajících karet vyřešte nejdřív v adresáři.

Klikněte na **Zkontrolovat nanečisto**. Protokol zobrazí připravené doklady, dřívější úhrady, partnery a porovnání součtu s rozvahou v Kč. Rozdíl je varování. Před potvrzením prověřte účty, zůstatky a případné dříve načtené dávky. Chybný řádek opravte v souboru a kontrolu zopakujte.

**Potvrdit import** vytvoří faktury se souhrnným řádkem a označením převzetí z počátečních stavů. Jejich předpis už nese otevírací zápis. Historická úhrada se zaznamená jen evidenčně. Pozdější úhradu párujte běžným způsobem v bance. Aplikace použije účet položky z počátečních stavů. Protokol si můžete stáhnout a z výsledku otevřít jednotlivé doklady.

Načítá se první list s nejvýše 500 datovými řádky a soubor do 5 MB. Ukládejte hodnoty bez vzorců. Stejný potvrzený soubor nelze znovu importovat; aplikace kontroluje i shodná čísla dokladů.

## 21.5 Krok za krokem: import z iDokladu

### 21.5.1 Získání přístupových údajů

1. Přihlaste se do [iDokladu](https://app.idoklad.cz/).
2. Otevřete **Nastavení → API → Aplikace**.
3. Vytvořte novou aplikaci se scope `idoklad_api`.
4. Zkopírujte **Client ID** a **Client Secret**. Secret se zobrazí jen jednou,
   uschovejte si ho.

### 21.5.2 Spuštění importu

1. Otevřete `Firma → Externí integrace` a záložku **iDoklad**.
2. Vyplňte **Client ID** a **Client Secret** a klikněte na **Uložit a otestovat**.
   Aplikace ověří připojení. Při chybě 401 zkontrolujte, zda se při vkládání
   nepřidala mezera.
3. V části **Spustit import** zaškrtněte, co chcete přenést: **Bankovní účty**,
   **Bankovní pohyby**, **Kontakty (clients)**, **Vydané faktury**, **Přijaté
   faktury**. Import přenese doklady všech let, které v iDokladu jsou; rozsah
   let se nevolí.
4. Volitelně zaškrtněte **Pouze změny od posledního importu** a **Stáhnout PDF
   přílohy**.
5. Při prvním běhu zaškrtněte **Dry-run (jen ukázat, nepsat)**. Nic se nezapíše
   a výpis ukáže, co by import udělal.
6. Klikněte na **Spustit import**. Nevypadá-li výpis dry-run rozumně, opravte
   příčinu, jinak dry-run odškrtněte a import spusťte znovu naostro.
7. Průběh sledujte v kartě úlohy (stav, počty **Vytvořeno**, **Přeskočeno**,
   **Chyby** a **Log zpráv**). Běžící import zastavíte tlačítkem **Zrušit**.

**Jak poznáte, že je hotovo:** Úloha má stav **Dokončeno**. Stav **Dokončeno
s chybami** znamená, že část dokladů se nepřenesla. Důvody najdete v reportu
a v logu.

> [!WARNING]
> Vydané faktury a proformy, které iDoklad vede jako neuhrazené nebo částečně
> uhrazené, se importují jako **Vystavená** pod původním číslem z iDokladu a s **vypnutými
> automatickými upomínkami**, aby klientům nezačaly odcházet upomínky na reálně
> nezaplacené historické faktury. Úhradu zadáte sami nebo ji spáruje banka.

## 21.6 Krok za krokem: import z Fakturoidu

### 21.6.1 Získání přístupových údajů

**OAuth2 (doporučeno):**

1. Přihlaste se do [Fakturoidu](https://app.fakturoid.cz/).
2. Otevřete **Nastavení → Uživatelský profil → API v3 přístupové údaje**.
3. Přidejte aplikaci a zkopírujte **Client ID** a **Client Secret**.
4. Zjistěte **slug účtu** z adresy po přihlášení: v
   `https://app.fakturoid.cz/jannovak/invoices` je slug `jannovak`. Slug je
   vaše subdoména, ne název firmy.

**E-mail a osobní API token** (starší účty): v **Nastavení → Uživatelský profil
→ API** zkopírujte e-mail a osobní API token, slug zjistěte stejně.

### 21.6.2 Spuštění importu

1. Otevřete `Firma → Externí integrace` a záložku **Fakturoid**.
2. Zvolte typ ověření: **OAuth2 (nové účty)**, nebo **E-mail + API token
   (starší účty)**. Vyplňte **Account slug** a odpovídající údaje.
3. Klikněte na **Uložit a otestovat**.
4. V části **Spustit import** zaškrtněte **Subjekty (kontakty)**, **Vydané
   faktury** a **Přijaté (expenses)**, případně **Pouze změny od posledního importu**
   a **Stáhnout PDF přílohy**.
5. Při prvním běhu zaškrtněte **Dry-run (jen ukázat, nepsat)**. Zkouška projde
   stejné kontroly jako ostrý import (subjekty, sazby DPH, přepočet a shoda
   částek s Fakturoidem), nic nezapíše a vypíše, co by import udělal.
6. Klikněte na **Spustit import**. Poté, co zkouška vypadá rozumně, spusťte
   import znovu naostro.

**Jak poznáte, že je hotovo:** Úloha má stav **Dokončeno** a report ukazuje
počty **Přeneseno**, **Přeskočeno**, **Nepřeneseno** a **Ke kontrole** po
agendách. Doklady v seznamu **Nepřenesené doklady** nebo **Doklady ke kontrole**
mají důvod a návod, co opravit.

Doklady se sazbou DPH, která není v číselníku, se nepřenesou. Sazbu doplňte do
číselníku a import spusťte znovu, už přenesené doklady se přeskočí.

## 21.7 Krok za krokem: převod ze Stereo NX

Převod se hodí pro menší množství dat. Zdrojová i cílová firma musí mít stejné
IČO, být plátcem DPH a cílová firma musí používat **daňovou evidenci** nebo
**podvojné účetnictví**.

1. Ve Stereo NX spusťte program jako oprávněný uživatel. V nabídce **Ostatní →
   Zálohování dat** vyberte firmu a vytvořte zálohu. Vznikne soubor ZIP.
2. V MyÚčtu zvolte cílovou firmu a otevřete `Systém → Přechod z jiných účetních
   systémů`. U dlaždice **Stereo NX** klikněte na **Otevřít průvodce**.
3. Krok **Záloha:** nahrajte ZIP tlačítkem **Nahrát zálohu**. Výchozí heslo Stereo
   NX aplikace použije automaticky.
4. Krok **Firma:** ze seznamu firem v záloze vyberte správnou. Liší-li se firemní
   údaje, označte pole, která chcete převzít z `firma.bin`, a potvrďte jejich
   převzetí. Pokud prázdná země protistrany ve zdroji znamená ČR, zaškrtněte
   odpovídající volbu.
5. V podvojném účetnictví projděte krok **Mapování účtů**. Obsahuje jen účty
   skutečně použité v převáděném deníku. Cíl vyhledáte podle čísla nebo názvu;
   u každého vidíte, zda se použije existující účet, nebo se založí nový a s jakým
   názvem. Číselné analytiky se zapisují s tečkou za syntetikou.
   Zkontrolujte analytiky vlastních bankovních účtů a rozdělení DPH na vstup,
   výstup a zúčtování. Nerozpoznané kontace ukazují datum, doklad, popis, částku
   a účty MD/D. Počáteční stav sám o sobě neurčuje roli DPH: vyžaduje váš výběr.
6. Krok **Země protistran:** u nerozpoznané země můžete na kliknutí vyhledat návrh v ARESu
   podle českého IČO nebo ve VIES podle zahraničního DIČ. Porovnejte nalezený
   název a adresu s původními doklady a potvrďte navrženou zemi. Potvrzená karta
   se sbalí do řádku s názvem a zemí; detail můžete rozbalit a potvrzení zrušit.
   Pokud registr nepomůže, použijte **Vybrat zemi ručně** a po kontrole původního
   dokladu vyberte zemi a potvrďte ji samostatným tlačítkem.
   U karty bez převáděných dokladů je uvedeno, že jde pouze o záznam v adresáři.
   Načtení tohoto kroku data nepřevádí.
7. Krok **Zkouška nanečisto:** klikněte na **Zkouška nanečisto**. Projde stejnými
   databázovými operacemi jako skutečný převod, ale změny vrátí zpět.
   Zkontrolujte rozsah dat, počty dokladů, konceptů a důvody ruční kontroly.
8. Krok **Převod:** zaškrtněte potvrzení **Zkontroloval(a) jsem výsledek
   a chci data převést do vybrané firmy.** a klikněte na **Spustit převod**.
   Volitelně zaškrtněte **Smazat nahranou zálohu po úspěšném importu**.
9. Po dokončení projděte protokol převodu a odkazy na doklady a peněžní pohyby
   k ruční kontrole.

Protokol sdružuje zprávy podle závažnosti a důvodu a uvádí počet výskytů. U
kontrolovaných dokladů a pohybů najdete úplný text souvisejících zpráv včetně
čísla dokladu; důvody jsou uspořádané po skupinách, aby šlo rychle projít všechny
položky stejného typu.

**Jak poznáte, že je hotovo:** Průvodce ohlásí **Převod dokončen.** a protokol
ukazuje u kroků stav **V pořádku**. Položky označené **Ke kontrole** projděte
ručně.

> [!WARNING]
> Změna vybrané firmy, výkladu prázdné země, potvrzení země protistrany nebo mapování účtů vyžaduje novou zkoušku nanečisto.
> Zálohu si uchovejte. Při nepřevedených nebo kontrolovaných údajích se
> automatické smazání zálohy nenabídne.

Pokud deník v záloze ukazuje jiný účetní režim než má cílová firma, průvodce
převod zastaví a zobrazí oba režimy. Odkaz **Nastavení firmy** otevře správu
účetnictví s kontrolami změny režimu. Po změně načtěte zálohu znovu a zopakujte
zkoušku.

## 21.8 Když něco nejde

<!-- cols: 34 30 36 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| Soubor nejde vybrat, "Jeden soubor může mít nejvýše 40 MiB" | Překročen limit souboru | Rozdělte export do menších souborů (viz [§ 21.9.1](#2191-limity-nahravani-a-beh-na-pozadi)) |
| "Vyberte nejvýše N souborů" | Příliš mnoho souborů najednou | Rozdělte výběr do menších dávek |
| Celý soubor je přeskočený, v reportu je hláška o cizím dodavateli | IČO dodavatele v souboru není aktuální firma | Přepněte se na správnou firmu (viz [§ 21.9.5](#2195-co-se-preskoci)) |
| Doklad je **už existoval** nebo **přeskočeno** | Doklad stejného druhu se stejným variabilním symbolem už u firmy je | Nechte být, nebo existující doklad smažte a naimportujte znovu |
| Doklad je ve stavu **chyba**, protože nemá položky | Doklad bez jediné položky se nezakládá | Doplňte položky ve zdrojovém systému a importujte znovu |
| Dobropis má poznámku **VS nahrazen** | Dobropis měl stejný VS jako faktura, nelze mít dva pod jedním symbolem | Dobropis hledejte pod odvozeným symbolem (viz [§ 21.9.6](#2196-dobropis-se-stejnym-variabilnim-symbolem-jako-faktura)) |
| Import zahraničních dokladů se vůbec nerozběhne, hláška žádá spustit migrace | Chybí číselník sazeb států OSS | Správce spustí `php api/bin/migrate.php` a import zopakujete |
| Doklad se zahraniční sazbou se odmítl | Sazba v zemi dodavatele k datu plnění není v číselníku, nebo je u sazby špatná země | Opravte zemi v `Systém → Sazby a číselníky → Sazby DPH` a import zopakujte (viz [§ 21.9.7.2](#21972-jak-se-import-rozhoduje)) |
| "PDF neobsahuje ISDOC přílohu" | Běžné PDF nemá strukturovaná data | Stáhněte ISDOC samostatně ve zdrojovém systému, použijte `Nákup → AI import`, nebo doklad zadejte ručně |
| Šifrované PDF se nenačte | Extraktor šifrovaná PDF neumí | Otevřete PDF v Adobe Readeru, uložte bez šifrování a nahrajte znovu |
| iDoklad nebo Fakturoid vrací "Neplatné credentials" nebo 401 | Mezera při vkládání Client Secret nebo tokenu | Vložte údaje znovu bez okolních mezer a zkuste **Uložit a otestovat** |
| Nevíte, kde je slug Fakturoidu | Je v adrese po přihlášení | `app.fakturoid.cz/jannovak/invoices` má slug `jannovak`, ne název firmy |
| Import se zasekl nebo neodpovídá | Zasekl se proces na pozadí | Klikněte na **Zrušit** (u iDokladu a Fakturoidu), případně správce restartuje aplikační kontejner (`docker compose restart app`) a import spustíte znovu |
| Pokus o druhý import se stejnými parametry skončí odkazem na běžící úlohu | Stejný import nelze spustit dvakrát souběžně | Počkejte na dokončení nebo běžící úlohu zrušte |
| Faktury z iDokladu nebo Fakturoidu nemají DPH klasifikaci | Zdrojový systém ji u položek nevyplnil | Aplikace dosadí výchozí podle sazby, nulovou sazbu vystaveného řádku musíte zařadit sami (viz [§ 21.9.13](#21913-importy-z-api-prubeh-a-pravidla-klasifikace-dph)) |
| Kontakty nemají e-mail | Zdrojový systém je nemá vyplněné | Doplňte v `Prodej → Klienti`, jinak nepůjdou upomínky |
| Doklady se nezobrazují v účetním deníku | Vypnuté automatické zaúčtování, doklad před začátkem účetnictví nebo varování u dokladu | Zkontrolujte datum, nastavení a report importu (viz [§ 21.9.2](#2192-naimportovane-doklady-nejsou-zauctovane)) |
| Stereo NX: "Chybí databázová migrace Stereo NX" | Správce nespustil migrace | Správce spustí `php api/bin/migrate.php`, pak zkoušku zopakujte |
| Stereo NX: "IČO se neshoduje" nebo "Tento převod vyžaduje plátce DPH" | Zdrojová a cílová firma si neodpovídají | Zvolte správnou firmu v záloze i v MyÚčtu |
| Stereo NX: převod zastaven pro cizoměnové doklady, odpočty záloh nebo nepodporované druhy dokladů | Nepodporovaný rozsah převodu | Řiďte se vysvětlením v protokolu, majetek, mzdy a sklad vyžadují samostatný převod |

## 21.9 Podrobnosti a pravidla

### 21.9.1 Limity nahrávání a běh na pozadí

Najednou lze vybrat až 5000 souborů. Jeden soubor může mít nejvýše 40 MiB,
celá nahrávaná dávka 128 MiB. Větší export rozdělte do menších dávek. Soubory se
nahrávají po částech a tlačítko ukazuje průběh. Import se spustí až po úspěšném
nahrání celé dávky; neúplná nebo odmítnutá část import nespustí. ZIP může mít
nejvýše 20 000 položek a rozbalené doklady celé dávky nejvýše 128 MiB.
Jednotlivé XML nebo ISDOC v ZIP může mít nejvýše 10 MiB.

Import běží jako úloha na pozadí, ne v rámci odeslání formuláře. Export z jiného
systému běžně nese tisíce dokladů a takový běh by se do jednoho požadavku
nevešel. Během běhu vidíte:

- **ukazatel průběhu** - zpracováno *n* z *N* **dokladů** (ne souborů)
  a průběžné počty vytvořeno, přeskočeno, chyb,
- **Zastavit import** - doběhne rozepsaný doklad a skončí. Doklady založené do
  té chvíle v systému zůstávají a report řekne, kolik dokladů zůstalo
  nezpracovaných. Tutéž dávku můžete nahrát znovu, hotové doklady se přeskočí
  jako duplicitní.

Stránku můžete zavřít, import doběhne i bez ní. Report se zobrazí po dokončení.

> [!TIP]
> Zastavení ani zavření stránky nepřeruší závěrečné kroky importu: dorovnání
> číselných řad a přepočet statistik klientů proběhnou nad tím, co se stihlo.
> Bez toho by seznam klientů ukazoval stará čísla a další vystavená faktura by
> dostala číslo, které v importu už je.

### 21.9.2 Naimportované doklady nejsou zaúčtované

**Vydané faktury** se při zapnutém automatickém zaúčtování zaúčtují podle DUZP,
případně data vystavení, pokud DUZP chybí. Datum musí patřit do účetního období
firmy od začátku jejího podvojného účetnictví v MyÚčtu. Starší doklady zůstávají
mimo automatické zaúčtování kvůli počátečním stavům. Při chybě zaúčtování zůstane
doklad uložený a report ukáže důvod. Koncepty, zálohové výzvy a duplicity se při
importu neúčtují.

**Přijaté faktury založené jako přijaté** projdou stejnými kroky jako při ručním
přijetí, takže se při zapnuté automatice zaúčtují. Doklad, který zaúčtovat nejde
(například v uzavřeném období), zůstane přijatý a nezaúčtovaný. Koncepty a doklady,
které už existovaly, se neúčtují.

Nezaúčtované doklady dostanete do deníku v `Účetnictví → Doúčtovat doklady`. Úloha projde všechny
nezaúčtované faktury najednou, běží na pozadí a jde zastavit; každý doklad se
účtuje samostatně, takže jeden vadný dávku nezastaví. Hromadné zaúčtování
z výběru v seznamu faktur zůstává pro menší zásahy, má strop 500 dokladů na
dávku.

Správce může pro kontrolu nezaúčtovaných vydaných faktur z importu spustit
`php api/bin/repair-imported-issued-unposted.php --supplier=ID`. Výběr omezí
přepínačem `--batch=ID`. Výchozí běh vypíše stav nanečisto. Přepínač `--commit`
zaúčtuje doklady mimo zamčená nebo podaná období. Přepínač `--reset-paid`
spolu s `--commit` u zaúčtované faktury bez úhrady obnoví stav podle evidovaných
plateb.

### 21.9.3 Co se založí

Pro každou fakturu v souboru:

| Entita | Logika |
|---|---|
| **Klient** | Vyhledání podle IČO. Má-li stejné IČO víc karet (pobočky, provozovny), dostane doklad kartu se shodným názvem odběratele, jinak nejstarší z nich. Pokud klient neexistuje, načte se adresa z **ARES** (preferenčně), záložně z adresy v XML. Vznikne nový klient. |
| **Zakázka** | Má-li faktura číslo zakázky (ISDOC `OrderReference/ID`, Pohoda `numberOrder`), přiřadí se k zakázce s tím číslem (vytvoří se, pokud chybí). Nemá-li číslo zakázky, ale klient má v importovaném balíku **více různých e-mailů**, vytvoří se zakázka za každý e-mail s názvem `{Firma} - {e-mail}`. Jinak `bez zakázky`. |
| **Faktura** | Uloží se se zachovaným původním variabilním symbolem. Položky, sazby DPH, kurz a měna se převezmou. Snapshoty klienta, dodavatele a banky se zafixují z aktuálních dat. |

### 21.9.4 Stav vydaných faktur

- Běžná faktura se uloží jako **Odeslaná**, i když je po splatnosti, ve všech
  režimech firmy (podvojné účetnictví, daňová evidence, jen fakturace). Soubor
  úhradu nenese a stáří splatnosti o ní nic neříká. Úhradu spárujete
  z bankovního výpisu nebo pokladny, případně ji zadáte na dokladu
  (**Označit jako zaplacené** založí platbu; výchozí datum úhrady je u importovaného
  dokladu pozdější z data vystavení a splatnosti, ne dnešek). Zaplacený je doklad jen
  tehdy, když úhradu nese evidence. V daňové evidenci zadejte skutečné datum úhrady,
  rozhoduje o roce příjmu.
- **Faktura krytá odečtenou zálohou**, které k úhradě nic nezbývá, se uloží
  jako **Zaplacená**.
- **Daňový doklad k přijaté platbě** je vždy **Zaplacený** (ke dni přijetí
  platby) a nic se na něm nedoplácí. Dokumentuje platbu, která už přišla.
- **Vyúčtování zdaněných záloh**, jehož všechny odečtené zálohy se spárovaly
  se zálohami v MyÚčtu, se zálohy odečte a uloží jako **Odeslané** (s přeplatkem
  jako vyúčtování k vyplacení), viz [§ 21.9.18](#21918-vyuctovani-zaloh-z-pohoda-xml).
- **Faktura, která odečítá zálohy** a nespárovala se celá, nebo jejíž součet
  položek se od celkové částky či částky k úhradě ze souboru liší o víc než 1 Kč, se uloží jako
  **Koncept** s varováním v reportu. Odpočet zálohy je v souboru mimo položky,
  takže by vystavená faktura zaevidovala tržbu i DPH v plné výši a platba
  zdaněná dokladem k záloze by se zdanila podruhé. Koncept nejde do DPH ani do
  pohledávek: navažte ho na daňový doklad k záloze, zkontrolujte a vystavte.

### 21.9.5 Co se přeskočí

- **Cizí dodavatel** - celý soubor se přeskočí, pokud IČO dodavatele v souboru
  neodpovídá aktuální firmě. V reportu je hláška.
- **Duplicita** - pokud doklad **stejného druhu** s daným variabilním symbolem
  u této firmy už existuje, přeskočí se. V reportu se zobrazí důvod a odkaz na
  existující fakturu. Nese-li Pohoda XML odkaz na doklad ve zdrojovém systému
  (`inv:extId`), přeskočí se i doklad se stejným odkazem pod jiným číslem. Má-li
  doklad pod stejným číslem **jiný** odkaz, přeskočí se také, ale s varováním:
  může jít o opravu dokladu, kterou import uložený doklad nepřepíše.
- **Doklad bez položek** - doklad, který v souboru nemá jedinou položku, se
  **nezaloží** a v reportu skončí jako chyba. Vznikl by doklad na nulu, který
  v seznamu vypadá jako naimportovaný, ale do žádného výkazu nepřispěje.
  Doplňte položky ve zdrojovém systému a doklad naimportujte znovu.

### 21.9.6 Dobropis se stejným variabilním symbolem jako faktura

Většina systémů vystavuje opravný daňový doklad (dobropis) s **týmž variabilním
symbolem**, jaký má opravovaná faktura, aby vratka odešla na stejný symbol.
Dva doklady pod jedním symbolem ale u jedné firmy vést nejde, variabilní symbol
je jediné, podle čeho se páruje platba z banky.

Import to řeší takto:

- Dobropis se naimportuje pod **variabilním symbolem odvozeným z čísla dokladu**
  (např. `D262200015`). V reportu je o tom poznámka. Pod symbolem ze souboru
  doklad v aplikaci **nedohledáte** a platba se na něj sama nenapáruje.
- Vazba na opravovaný doklad se přesto zachová: dobropis se naváže na původní
  fakturu (v detailu dokladu je vidět odkaz), pokud je faktura u téhož
  odběratele v systému. Když tam není, řekne to poznámka v reportu a vazbu
  doplníte ručně.
- Když se symbol z čísla dokladu odvodit nedá (soubor číslo neuvádí) nebo je
  i ten obsazený, doklad se přeskočí s hláškou, ať mu zadáte jiný variabilní
  symbol a naimportujete ho znovu.

### 21.9.7 Zahraniční doklady a režim OSS

Import vydaných faktur umí sám poznat plnění v [režimu OSS](45_OSS.md) a vyplnit
na položce příznak OSS, zemi spotřeby, typ sazby i typ plnění. Nemusíte je
proklikávat ručně.

#### 21.9.7.1 Než spustíte import

1. **Spusťte databázové migrace** (`php api/bin/migrate.php`). Bez číselníku
   [sazeb států OSS](96_Nastaveni.md#96161-ciselniky-podrobnosti) se import
   zahraničních dokladů **vůbec nerozběhne**: raději neudělá nic, než aby
   doklady zařadil naslepo.
2. **Zkontrolujte zemi u zahraničních sazeb** v
   `Systém → Sazby a číselníky → Sazby DPH`. Formulář zemi předvyplňuje na `CZ`, takže
   sazba `PL-23` bývá založená se zemí `CZ`. Import ji v takovém stavu nepřijme.
3. **Zapněte OSS** na kartě `Nastavení → Daně a účetnictví → Režim OSS (One Stop
   Shop)` a vyplňte platnost registrace. Doklady s datem plnění před začátkem
   registrace zůstanou tuzemské, což je správně.

#### 21.9.7.2 Jak se import rozhoduje

Rozhodovací pravidlo je společné všem vstupním kanálům a popisuje ho
[§ 43.3](45_OSS.md#45108-jak-vznika-oss-radek). Ve zkratce: **autoritou pro místo
plnění je číselník sazeb států OSS, ne vaše tabulka DPH sazeb**, a do tuzemského
přiznání smí jen řádek, u kterého číselník potvrdí, že sazba v zemi dodavatele
k datu plnění opravdu platí. Každá jiná odpověď znamená buď zařazení do OSS,
nebo odmítnutí dokladu s hláškou, co doplnit.

Specifika importu ze souboru:

- **Procento sazby se nikdy nedosazuje odhadem.** Bere se v tomto pořadí:
  hodnota `percentVAT` z Pohoda XML nebo `Percent` z ISDOC, číselná hodnota
  v atributu sazby, dopočet z rekapitulace v témže souboru (daň ÷ základ),
  a teprve u tuzemského odběratele převod slovního označení sazby ("základní",
  "snížená") na sazbu platnou k datu plnění. Když ani to nevyjde, je sazba
  neznámá a rozhodne pravidlo výše.
- **Sazba se páruje na zemi a platnost k datu**, ne na nejbližší procento. Když
  se nenajde, odmítne se **celý doklad**, protože doklad s vynechaným řádkem má
  špatné součty. Hláška řekne, u které sazby a na jaký stát opravit zemi.
- **Země spotřeby se bere z odběratele na importovaném dokladu**, ne z uložené
  karty klienta a ne z měny. Doklad v eurech pro slovenského odběratele jde do SK.
- **Odmítnutý řádek znamená, že se doklad nevytvoří.** Zdroj pravdy je
  v souboru, takže po opravě stačí import zopakovat, už naimportované doklady se
  přeskočí jako duplicity.
- **Nejednoznačnou sazbu import zařadí do OSS** a označí k ručnímu posouzení, ne
  naopak. Proč právě tímto směrem, vysvětluje
  [§ 43.4.1](45_OSS.md#45109-plneni-k-rucnimu-posouzeni).
- **Doklad, který se rozpadne** mezi OSS podání a tuzemské přiznání, se
  neodmítá (smíšená faktura umí vzniknout legitimně), ale hlásí se zvlášť
  a jeho řádky se označí k posouzení.
- **Původní období u dobropisů import nedoplňuje** (v souboru není z čeho ho
  poznat) a na každý takový doklad upozorní. Dokud období nedoplníte (`RRRRQn`
  v editoru položky), vykáže se oprava do běžného čtvrtletí.

#### 21.9.7.3 Co po importu zkontrolovat

1. **Typ plnění zboží nebo služba** u položek, kde soubor jednotku neuvedl.
   Dosadí se výchozí "služba" a v podání to vyjde jako `S`, kdežto u zboží tam
   patří `G`.
2. **Řádky k ručnímu posouzení.**
3. **OSS řádky bez typu sazby**, protože bez typu sazby se řádek do podání
   nedostane.
4. **Náhled OSS podání** před stažením XML, poslední místo, kde se chyba dá
   chytit.

Kolik čeho vzniklo, říká souhrn importu ([§ 21.9.8](#2198-report)); souhrn ale
po zavření stránky zmizí, kdežto filtr **Místo plnění (OSS)** v seznamu faktur
ne. Všechny tři první body má [hromadná úprava OSS](45_OSS.md#456-krok-za-krokem-hromadna-uprava-oss)
jako samostatný výběr položek, nemusíte je hledat po jednom.

> [!TIP]
> Doklady s prázdným příznakem OSS vyžadují kontrolu, protože jejich zahraniční
> daň může být vykázaná v českém přiznání. Než podáte přiznání za období, do
> kterého import spadl, projděte zahraniční doklady v tom období a ověřte, že
> v přiznání k DPH nefigurují.

### 21.9.8 Report

Po importu vidíte tabulku:

| Sloupec | Význam |
|---|---|
| **Soubor** | Cesta v balíku (název ZIPu nebo interní cesta) |
| **Stav** | **vytvořeno** / **už existoval** / **přeskočeno** / **chyba** |
| **Var. symbol** | Z faktury |
| **Detail** | Odkaz na vytvořenou fakturu, štítek **uloženo jako zaplacené** nebo **uloženo jako vystavené**, štítky **+ klient** a **+ zakázka** (pokud něco vzniklo). U přeskočených a chybných důvod. |

Doklad může projít a přesto mít poznámku, typicky když se **nahradil variabilní
symbol** ([§ 21.9.6](#2196-dobropis-se-stejnym-variabilnim-symbolem-jako-faktura))
nebo když se **odvodilo něco, co v souboru nebylo**. Poznámka se u dokladu
objeví jen jednou, i když se týká víc položek, aby dvacetipoložková faktura
nevyrobila dvacet stejných vět. Zobrazí ji odkaz **Poznámky**.

Nad tabulkou je **Souhrn importu** za celý běh. U zahraničních dokladů v něm
najdete:

| Údaj | Význam |
|---|---|
| **položek v režimu OSS** | Kolik řádků se zařadilo do OSS |
| **položek bez typu sazby OSS** | Řádky, které se do podání nedostanou, dokud typ sazby nedoplníte |
| **položek k ručnímu posouzení** | Řádky s nejistým místem plnění (viz [§ 21.9.7.2](#21972-jak-se-import-rozhoduje)) |
| **dobropisů bez období opravy** | Opravné doklady, kterým chybí původní OSS čtvrtletí |
| **dokladů s nahrazeným variabilním symbolem** | Kolik dokladů dostalo symbol odvozený z čísla dokladu |
| **dokladů s varováním** | Kolik dokladů prošlo, ale nese poznámku ke kontrole |

Jednotlivé doklady mají v seznamu odpovídající štítky (**OSS: n**, **neurčený
typ sazby**, **k ručnímu posouzení**, **dobropis bez období opravy**, **VS
nahrazen**), takže se dá z tisícovky řádků rychle vyfiltrovat to, co potřebuje
pozornost (přepínač **Jen problémové**). Souhrn existuje právě proto, aby se při
tisícovce dokladů dalo přečíst jedno číslo místo tisícovky hlášek.

### 21.9.9 PDF/A-3 a ISDOCX import

Většina českých fakturačních systémů (**iDoklad**, **Fakturoid**,
**Superfaktura**, **Pohoda**, **MyÚčto**) dnes vkládá ISDOC XML přímo do PDF
dokumentu jako přílohu (standard **PDF/A-3** a ISDOC). Máte-li v ruce jen PDF
faktury, typicky to, co přišlo e-mailem od dodavatele, můžete ho importovat
přímo. MyÚčto z něj vytáhne vloženou přílohu `*.isdoc` a importuje stejně, jako
kdybyste nahráli samostatný `.isdoc` soubor.

**ISDOCX balíček (ISDOC Package).** Některé systémy fakturu nevkládají do PDF,
ale balí strukturovaný ISDOC i čitelné PDF do jednoho **ZIP archivu s příponou
`.isdocx`** (uvnitř `manifest.xml`, vlastní `*.isdoc` a `*.pdf`). MyÚčto takový
balíček **rozbalí**, vytáhne z něj ISDOC a naimportuje ho stejně jako samostatný
`.isdoc`, **deterministicky, zdarma a bez AI**, a čitelné PDF z balíčku navíc
archivuje pro náhled v detailu faktury. Funguje to jak při nahrání samotného
`.isdocx`, tak když je `.isdocx` přílohou uvnitř PDF/A-3. Hlavní ISDOC se
v balíčku určí podle `manifest.xml` (`<maindocument>`), s fallbackem na `.isdoc`
v kořeni archivu (balíčky bez manifestu).

**Jak poznáte, jestli PDF má vložený ISDOC:**

- Otevřete PDF v jakémkoli prohlížeči a klikněte na ikonu **přílohy** (sponka).
  Pokud uvidíte soubor typu `*.isdoc` (často `invoice.isdoc`, ale třeba iDoklad
  ho pojmenuje `Vydaná faktura - 20230005-invoice.isdoc`), je to ono.
- V Adobe Readeru najdete přílohu v levém panelu pod ikonou kancelářské sponky.
- Zjistíte to také příkazem `pdfdetach -list <soubor>.pdf` (z balíku
  `poppler-utils`).

**Co když PDF přílohu nemá?** Pak ho **nelze automaticky importovat**: běžné
PDF nemá strukturovaná data faktury, jen vizuální layout. Import vrátí čitelnou
chybu "PDF neobsahuje ISDOC přílohu". V tom případě buď ve zdrojovém systému
(iDoklad, Pohoda ...) **stáhněte XML nebo ISDOC samostatně** a importujte ten
soubor, nebo fakturu zadejte ručně.

**Co se podporuje:**

- PDF/A-3 s vloženým souborem, jehož název končí `.isdoc` (oficiální specifikace
  ISDOC PDF).
- PDF s vloženým ISDOC pod jiným jménem (rozpoznání podle jmenného prostoru
  ISDOC `http://isdoc.cz/namespace/2013`).
- **ISDOCX balíček** (`.isdocx` ZIP s `manifest.xml`, `.isdoc` a PDF) jako
  samostatný soubor i jako příloha PDF/A-3.
- PDF s *compressed object streams* (PDF 1.5+). Specifikace sice ObjStm zavedla,
  ale stream objekty (a tím i vložený soubor) v ObjStm být nesmí, vždy zůstávají
  na nejvyšší úrovni, takže je extraktor najde i v takových PDF.

**Limity:**

- **Šifrované PDF** (heslem nebo certifikátem). Stream byty jsou zašifrované,
  extraktor je neumí dekódovat. Otevřete PDF v Adobe Readeru, zadejte heslo,
  uložte znovu bez šifrování a nahrajte.
- **Jiný filtr streamu než FlateDecode** (LZW, RunLengthDecode, ASCII85 bez
  následného Flate). Extraktor zvládá jen FlateDecode, tedy drtivou většinu
  běžných PDF. U producentů používajících jiné filtry můžete narazit.
- **Vícestupňový řetěz filtrů** (`/Filter [/ASCII85Decode /FlateDecode]`).
  Vzácné, ale existuje. Řešení: stáhněte si ISDOC samostatně ve zdrojovém systému.

### 21.9.10 Doporučení k souborovému importu

- **Pohoda do MyÚčta:** exportujte v Pohodě datový balíček (XML) a nahrajte ho.
  Pohoda neukládá číslo zakázky na fakturu, takže se importují bez zakázky
  (pokud klient nemá více e-mailů, viz [§ 21.9.3](#2193-co-se-zalozi)).
- **Více firem:** přepněte se na cílovou firmu před spuštěním importu. IČO
  z XML se ověří proti této firmě.
- **Při chybě importu** zkontrolujte soubor v textovém editoru, zda je validní
  XML s očekávaným kořenovým elementem (`<dat:dataPack>` pro Pohodu, `<Invoice>`
  v jmenném prostoru ISDOC pro ISDOC). U PDF ověřte, zda má vloženou přílohu
  `.isdoc` (viz [§ 21.9.9](#2199-pdfa-3-a-isdocx-import)).

### 21.9.11 API import z iDokladu

Alternativa k nahrání souboru: přímé volání iDoklad API v3 (OAuth2 Client
Credentials). Vhodné pro většinu dat: táhne **kontakty, vystavené faktury,
dobropisy, přijaté faktury, přijaté účtenky a bankovní pohyby** najednou, po
sekcích a rocích, s náhledem (dry-run) a úlohou na pozadí.

Client Secret se ukládá šifrovaně (AES-256-GCM) pro každou firmu zvlášť.

#### 21.9.11.1 Co se importuje

<!-- cols: 26 74 -->
| Sekce | Co se vytvoří |
|---|---|
| **Kontakty** | Klienti (IČO, název, adresa, DIČ, e-mail, telefon). ARES se nevolá, důvěřuje se datům z iDokladu. |
| **Vydané faktury** | Faktury s položkami a klasifikací DPH. Stav viz [§ 21.9.11.3](#219113-platebni-stav). |
| **Dobropisy** | Dobropisy navázané na původní fakturu. |
| **Zálohové faktury (proformy)** | Proformy s položkami; stav se přebírá stejně jako u faktur. Číslo, které už má jiný doklad, dostane příponu `-ZAL` nebo `-PD` (platební VS zůstane). Před vystavením dokladu k úhradě ověřte původní vyúčtování v iDokladu. Vazba zálohy na konečnou fakturu se nepřenáší. Proformy i prodejky mají vlastní volbu importu a stahují se vždy celé, i při přírůstkovém importu. |
| **Prodejky** | Prodejky jako faktury zaplacené k datu vystavení, způsob úhrady (hotově, kartou, převodem) podle plateb v iDokladu. Prodejka bez zákazníka se navěsí na anonymní kartu **Prodej v hotovosti** (jedna na firmu). |
| **Cenové nabídky** | Nabídky z iDokladu (jen s komerčním modulem Nabídky, bez něj se krok přeskočí) s vlastní volbou importu, s původním číslem, datem vystavení a částkami včetně DPH, i když se plátcovství mezitím změnilo. Číslo se nebere z řady NAB-RRRR-NNNN a nové nabídky obsazená čísla přeskočí. Klient se páruje přes aktuální kontakt iDokladu. Objednaná nebo vyfakturovaná nabídka se převezme jako **Přijatá**, zamítnutá jako **Zamítnutá**, nabídnutá, odeslaná nebo prošlá jako **Odeslaná** (ověřte reakci odběratele, je v logu), ostatní jako **Koncept**. Už vyfakturovanou nabídku nelze znovu otevřít ani převést na fakturu, zálohu či objednávku. Nesouhlasí-li spočtené částky se zdrojem, nabídka se nepřevezme a důvod je v logu. |
| **Přijaté faktury** | Přijaté faktury s položkami, dodavatel se založí jako klient s rolí dodavatele. |
| **Přijaté účtenky a paragony** | Přijaté faktury druhu účtenka. Účtenka nemá splatnost ani DUZP, proto datum vystavení = DUZP = splatnost. Hrazená na místě se importuje rovnou jako **Zaplacená**. Hotovostní účtenka **bez dodavatele** viz [§ 21.9.11.3](#219113-platebni-stav). |
| **Bankovní účty** a **Bankovní pohyby** | Výpisy a transakce se zachováním firmy, mapováním účtů a deduplikací proti GPC, PDF a e-mailovým avízům. |

Volba **Bankovní účty** synchronizuje číselník účtů z iDokladu a mapuje jej jen
na aktivní účty stejné měny v MyÚčtu. Přesná a jednoznačná shoda se propojí;
neznámý nebo nejednoznačný účet zůstane ke kontrole. Synchronizace automaticky
nezakládá ani nepřepisuje místní bankovní účet.

Volitelná sekce **Bankovní pohyby** se načítá až po synchronizaci dokladů.
Importuje se pouze účet s jednoznačným mapováním. Stabilní ID pohybu z iDokladu
brání duplicitám a vazba na konkrétní doklad z iDokladu má přednost před obecným
párováním podle variabilního symbolu. Pokud konkrétní odkaz nelze jednoznačně
přiřadit, zkontrolujte pohyb ručně. Volba **Pouze změny od posledního importu**
používá ID posledního uloženého pohybu; dry-run ukáže také přímé shody, ale
platby nezapisuje.

GPC nebo PDF výpis z banky je autoritativnější zdroj. Když stejná platba přijde
i z iDokladu nebo e-mailového avíza, sekundární záznam se při jednoznačné shodě
označí jako ignorovaný, aby nevznikla dvojí úhrada.

U vydané faktury se bankovní účet přebírá z historických údajů `MyAddress`
konkrétního dokladu. Výchozí účet měny se použije jen tehdy, když doklad účet
neobsahuje nebo jej nelze jednoznačně spojit s aktivním účtem v MyÚčtu.

Číslo vydané faktury i dobropisu se bere z iDokladového čísla dokladu
(`DocumentNumber`). Liší-li se od něj platební variabilní symbol
(`VariableSymbol`), uloží se jako **platební variabilní symbol** faktury
([§ 15.2.5](15_Faktura_editor.md)). PDF, QR platba i párování plateb pak
používají VS, pod kterým klient skutečně platí. Stejně se převezme `symVar`
z Pohody při migraci vydaných dokladů.

#### 21.9.11.2 Idempotence

Každý přenesený záznam si pamatuje své ID ze zdrojového systému. Druhý import
téhož období záznamy **přeskočí** (žádné duplicity, žádná aktualizace
existujících). Výjimkou je dokončení nezměněného konceptu dobropisu po známé
chybě staršího importu. Pokud se údaje liší, koncept zůstane ke kontrole.

Společná hranice synchronizace se posune jen při úspěšném importu kontaktů,
vydaných a přijatých faktur i přijatých účtenek v jednom běhu. Náhled ani
dílčí výběr ji neposunou.

#### 21.9.11.3 Platební stav

API import přebírá **skutečný platební stav ze zdrojového systému**. Pro stav
při souborovém importu platí [§ 21.9.4](#2194-stav-vydanych-faktur).

- Doklad v iDokladu **Uhrazeno / Přeplaceno** se importuje jako **Zaplacená**
  (datum úhrady z iDokladu; nepošle se na ni upomínka).
- **Neuhrazené** faktury a proformy se importují jako **Vystavená** pod původním
  číslem z iDokladu, s **vypnutými automatickými upomínkami** (aby na reálně
  nezaplacené historické faktury nezačaly klientům odcházet upomínky).
  Neuhrazený dobropis zůstává Koncept.
- **Částečně uhrazený** doklad se vystaví a uhrazená částka z iDokladu se zapíše
  jako platba, k úhradě zbyde jen rozdíl. Bankovní pohyb přiřazený k dokladu,
  který proběhl nejpozději v den importu nebo poslední úhrady podle iDokladu,
  se na tuto platbu naváže, pokud ho převzatá částka pokryje. U pohybu bez
  přímé vazby na doklad z iDokladu samotný VS nestačí. Starší pohyb, který
  se může překrývat s převzatou částkou, zůstane ke kontrole. Pozdější
  doplatek se dál páruje automaticky. Nevrátí-li iDoklad uhrazenou částku, zůstane doklad Konceptem.
- Doklad, jehož datum spadá do **uzavřeného nebo uzamčeného období** nebo do
  období s podaným výkazem DPH, se (mimo již uhrazené faktury) převezme jen
  jako **Koncept** a důvod je v logu. Netýká se proforem.
- Kolik dokladů se vystaví, ukáže předem **testovací běh (dry-run)**.
- U **přijatých faktur** platí, že uhrazeno je Zaplacená, jinak Koncept.
  Úhradu ze zdroje nese u přijaté faktury **úhrada mimo evidenci** ve výši částky
  k úhradě, takže ji párování banky nenabídne k zaplacení znovu.
- **Přijaté účtenky a paragony** jsou hrazené na místě, importují se rovnou jako
  **Zaplacená** (datum úhrady = datum vystavení), pokud iDoklad nevrátí jiný stav.

**Hotovostní účtenka bez dodavatele.** Účtenka bez navázaného kontaktu (typicky
hotovostní nákup) se **nezahazuje**: náklad se navěsí na sběrného systémového
dodavatele **"Hotovostní nákup (účtenka)"** (jeden na firmu, založí se
automaticky jako neplátce). Protože dodavatele ani jeho plátcovství DPH nelze
u anonymní účtenky ověřit, importuje se **bez nároku na odpočet DPH** a doklad
dostane upozornění "Účtenka bez identifikace dodavatele...". Chcete-li si odpočet
uplatnit, otevřete doklad, **doplňte skutečného dodavatele a přepněte odpočet**
na plný. Pro neplátce DPH je tohle bez dopadu, účtenka je jen daňový náklad.

**Sleva.** Jednotkové ceny položek vrací iDoklad už po slevě (včetně slevy
na celý doklad, `DiscountType=OnDocument`), proto se importují tak, jak jsou,
a sleva na celý doklad se u vydaných faktur, dobropisů ani přijatých faktur
nepřidává podruhé. Doklad v MyÚčtu tak nemá samostatný řádek ani procento
slevy, ale částka a DPH odpovídají iDokladu.

**PDF přílohy** se stahují podle druhu dokladu (faktura, proforma, prodejka).
U dobropisu se PDF nepřikládá, protože jeho zdroj nelze jednoznačně určit.

Hranici přírůstkového importu posune jen ostrý běh bez chyb; po testovacím běhu
nebo nepřevzatém dokladu se doklady stáhnou znovu.

Pokud iDoklad u dokladu se slevou na celý doklad nevrátí cenu některého řádku
po slevě, doklad se nepřevezme a v logu úlohy je číslo a název řádku. Takový
doklad zadejte ručně.

**Dobropis z přerušeného importu.** Zůstal-li dobropis konceptem po chybě
`Too few arguments` v dřívější úloze, úplný (ne přírůstkový) import ho dokončí:
převezme úhradu a přepočítá částky. Obsah nepřepisuje a druhý doklad nezaloží.
Koncept, který se od iDokladu liší, nechá beze změny a zapíše to do logu.

### 21.9.12 API import z Fakturoidu

Stejný postup jako iDoklad, jiný zdroj. Podporují se dvě metody ověření: e-mail
s osobním API tokenem i OAuth2 Client Credentials.

#### 21.9.12.1 Ověření

Přepínač typu ověření:

| Typ | Pole |
|---|---|
| **OAuth2 (nové účty)** (doporučená metoda) | Slug + Client ID + Client Secret |
| **E-mail + API token (starší účty)** | Slug + E-mail + API token |

Oba způsoby mohou existovat vedle sebe pro každou firmu. Pokud má firma
vyplněné oba bloky, **OAuth2 má prioritu** (Bearer token).

OAuth2 token MyÚčto uchovává šifrovaně (AES-256-GCM) s platností asi 2 hodiny.
Při chybě 401 se token vyřadí a automaticky obnoví, nemusíte nic dělat.

#### 21.9.12.2 Co se importuje

| Sekce | Co se vytvoří |
|---|---|
| **Subjekty (kontakty)** | Klienti |
| **Vydané faktury** | Faktury s položkami a DPH klasifikací |
| **Zálohové faktury** | Zálohové faktury (proformy) |
| **Daňové doklady k přijaté platbě** | Daňové doklady k přijaté platbě, navázané na zálohovou fakturu |
| **Konečné faktury** | Faktury s odpočtem záloh, navázané na zálohové faktury |
| **Opravné doklady** | Dobropisy, navázané na opravovaný doklad |
| **Přijaté** (Fakturoid "expenses") | Přijaté faktury |

**Zálohy a vazby dokladů.** Import zachová zálohový cyklus tak, jak ho vede
Fakturoid. Daňový doklad k přijaté platbě dostane vazbu na zálohovou fakturu,
jejíž platbu dokumentuje, a je uhrazený. Konečná faktura převezme odpočty
zdaněných záloh jako záporné řádky v sazbě, v jaké byl daňový doklad vystavený
(i když je jiná než sazba plnění), takže se už zdaněná záloha nezdaní podruhé
a částky sedí na Fakturoid. Odečítá-li konečná faktura zálohy jediné zálohové
faktury, dostane na ni vazbu. Vyúčtuje-li zálohy více zálohových faktur, zapíše
se čerpání každé zálohy zvlášť (stejné jako akce **Vyrovnat** v saldokontu).
Úhrada zálohy, ke které daňový doklad vystavený není, sníží částku k úhradě
konečné faktury. Převyšuje-li uhrazená záloha konečnou fakturu, doklad se označí
ke kontrole s výší přeplatku. Dobropis dostane vazbu na opravovaný doklad. Vazby
se navazují až po převzetí všech dokladů, na pořadí dokladů ve Fakturoidu proto
nezáleží. Doklad, na který vazba ukazuje a který v importu není, se nahlásí ke
kontrole a vazbu doplníte ručně. Čísla dokladů, variabilní symboly a úhrady se
přebírají beze změny.

**Platební stav.** Stejně jako u iDokladu se přebírá skutečný stav z Fakturoidu:
doklad **Zaplaceno** se importuje jako Zaplacená (datum úhrady `paid_on`;
vydaná faktura dostane platbu, přijatá úhradu mimo evidenci),
**Stornováno** jako Stornovaná; vše ostatní (včetně částečných úhrad) zůstává
Koncept k ručnímu vystavení.

Fakturoid stránkuje po 40 záznamech. MyÚčto automaticky načte všechny stránky,
tedy doklady všech let; s volbou **Pouze změny od posledního importu** jen
záznamy změněné od posledního běhu. Idempotence funguje stejně jako u iDokladu (ID ze zdrojového
systému).

**Napojení na existující karty.** Import subjektů z Fakturoidu i z iDokladu
nejdřív hledá kartu, kterou už ve firmě máte: podle IČO, u subjektu bez IČO podle
DIČ. Najde-li ji, subjekt na ni jen napojí (karta dostane externí ID a případně
chybějící roli klient nebo dodavatel) a novou nezakládá. Stejná přijatá faktura,
která přišla jinou cestou (ruční zadání, AI vytěžení, převod z jiného programu),
se tak nezaeviduje podruhé. Existující karta se nepřepisuje. Má-li karta už jiné
externí ID téhož zdroje, založí se karta nová.

#### 21.9.12.3 Ceny, zaokrouhlení a výsledek importu z Fakturoidu

Import přebírá ceny tak, jak jsou ve Fakturoidu. U dokladů s cenami včetně DPH
se daň počítá shora, takže 1 210 Kč včetně 21 % dá základ 1 000 Kč a DPH 210 Kč.
U přijatých faktur se převezme zaokrouhlení a rekapitulace DPH dokladu; haléřový
rozdíl se srovná ruční rekapitulací DPH. Vydaný doklad s cenami bez DPH, jehož
řádek má cenu na víc než haléře (typicky řádek **Zaokrouhlení**), počítá Fakturoid
z ceny s DPH. Takový doklad se převezme v režimu cen včetně DPH, pokud tak základ
i DPH přesně odpovídají Fakturoidu. Liší-li se částky po přenosu od
Fakturoidu víc, než vysvětlí zaokrouhlení, doklad se označí ke kontrole. Doklady
bez DPH (neplátci, nulová sazba) se přenášejí beze změny.

Po doběhnutí ukáže úloha počty přenesených, přeskočených, nepřenesených
a ke kontrole označených dokladů po agendách a seznam dokladů s důvodem
a návodem. Úloha s chybou končí stavem **Dokončeno s chybami**. Doklad se sazbou
DPH, která není v číselníku, se nepřenese a jiná sazba se za ni nedosadí; po
doplnění sazby stačí import spustit znovu.

Zkouška nanečisto projde stejné kontroly jako ostrý import (subjekty, sazby DPH,
přepočet a shoda částek s Fakturoidem), nic nezapíše a vypíše, co by import
udělal.

Doklady převzaté dřívější verzí opraví příkaz
`php api/bin/fix-fakturoid-imported-amounts.php --supplier-id=N`. Bez `--apply`
jen vypíše stav před a po. Zaúčtované a zamčené doklady, doklady v období
s podaným přiznáním nebo hlášením k DPH a doklady s úhradou jen nahlásí ke
kontrole.

### 21.9.13 Importy z API: průběh a pravidla klasifikace DPH

**Dry-run (společný pro iDoklad i Fakturoid).** Po zaškrtnutí **Dry-run (jen
ukázat, nepsat)** import nezapisuje nic do databáze. Slouží k ověření přístupových
údajů a náhledu dat. Příklad výstupu:

```
[contacts]    Nalezeno 45 kontaktů - 40 by se vytvořilo, 5 přeskočeno (duplicita)
[invoices]    Nalezeno 120 faktur - 115 nových, 5 přeskočeno (varsymbol existuje)
[purchases]   Nalezeno 30 přijatých faktur - 30 nových
```

Vypadá-li výstup rozumně, odškrtněte dry-run a spusťte ostrý import.

**Úloha na pozadí (ostrý import).** Ostrý import běží jako proces na pozadí
(`api/bin/import-worker.php`). Aplikace okamžitě vrátí číslo úlohy a obrazovka
sleduje průběh:

1. ukazatel průběhu se obnovuje každé 2 sekundy,
2. podrobný log každého záznamu (sekce, akce, ID nebo důvod přeskočení),
3. **Zrušit** - proces bezpečně dokončí aktuální dávku a zastaví se. Stav se
   nastaví na **Zrušeno**.

**Prevence duplicitních úloh:** stejné parametry (zdroj a sekce) nelze
spustit znovu, dokud běží; aplikace odkáže na běžící úlohu.

**Chybějící DPH klasifikace.** Pokud zdrojový systém nemá u položek členění DPH,
MyÚčto použije výchozí podle sazby: 21 % je `1` (prodej) nebo `40` (nákup),
12 % je `2` nebo `41`. Vystavený řádek s 0 % vyžaduje výslovnou klasifikaci
(např. osvobození, vývoz nebo plnění mimo předmět daně); systém jej automaticky
nezařadí na ř. 50. U přijatého řádku bez nároku zůstává výchozí kód `42`.

**Restart po zaseknutí.** Procesy na pozadí nejsou hlídané. Po restartu
aplikačního kontejneru (`docker compose restart app`) tiše spadnou a import je
třeba spustit znovu.

### 21.9.14 Import přijatých faktur: pravidla a scan inbox

Import přijatých je oddělený od importu vydaných. Přijímá Pohoda XML, ISDOC,
ISDOCX, PDF/A-3 s vloženým ISDOC a ZIP balíky; lze vybrat více souborů najednou.
Server u této stránky vždy použije směr **přijatá faktura** a ověří, že IČO
odběratele ve vstupním dokladu odpovídá aktuálně zvolené firmě. Doklad s cizím
odběratelem odmítne, i kdyby byl jinak syntakticky platný.

Pro každý platný doklad systém:

1. vyhledá nebo založí dodavatele (podle ARES a IČO),
2. vytvoří **přijatou fakturu** a její položky,
3. u ISDOCX nebo PDF/A-3 uloží čitelný PDF originál k faktuře,
4. odděleně zaarchivuje původní strojový artefakt ISDOC, ISDOCX nebo Pohoda XML;
   u vícedokladového souboru (export z Pohody nese celou agendu najednou) se
   archivuje **úsek právě tohoto dokladu**, ne celý soubor,
5. vrátí report **Vytvořeno / Přeskočeno / Chyba** s odkazem na nový doklad.

**Stav zakládaných dokladů.** Doklad ze strukturovaného souboru je úplný, takže
vzniká rovnou jako **přijatý**. Koncept se nezapočítává do nákladů, závazků ani
do výkazů, takže po migraci z jiného systému by firma vypadala, že žádné náklady
nemá, a účetní by musela stovky dokladů otevřít jednu po druhé. Zaškrtávátko
**Založit jako koncept** je pro dávku, kterou chcete ještě projít, než ji
pustíte do výkazů.

**Datum přijetí** se přebírá z dokladu: **datum vystavení**, a když ho doklad
nenese, DUZP. Nikdy se nepoužije datum v budoucnosti. Stejné pravidlo platí pro
**všechny** formáty importu, tedy i pro AI import z PDF, iDoklad, Fakturoid a scan
inbox. Nemá-li doklad čitelné vůbec žádné datum, zbyde den importu a doklad
dostane žluté upozornění, ať si údaj zkontrolujete.

Chcete-li mít jako datum přijetí den importu, přepněte
v `Firma → Nastavení`, záložka **Fakturace**, volbu **Datum přijetí
u importovaných přijatých dokladů** na "Den importu". Volba je nastavením firmy,
takže se pamatuje a nemusíte ji klikat u každé dávky.

Na období nároku na odpočet to vliv nemá. To se u importovaného dokladu řídí
DUZP a datem vystavení (§ 73), protože datum přijetí není vědomé zadání účetní.

Strukturovaný import nepoužívá AI. PDF bez vloženého ISDOC proto patří do
`Nákup → AI import`, případně je lze zpracovat přes scan inbox. Importovaný
doklad před zaúčtováním vždy otevřete a zkontrolujte dodavatele, období, DUZP,
částky, DPH klasifikaci a nárok na odpočet.

**Scan inbox.** Na stránce `Nákup → Import a export → Import faktur` je také ruční spuštění **scan
inboxu**. Ten projde nakonfigurovaný adresář, použije ISDOC přednostně
a u nestrukturovaného PDF může přejít na nastavenou AI bránu. Spustíte ho
tlačítkem **Spustit scan**. Volba **Zkušební běh (bez zápisu)** vrátí report bez
vytvoření dokladů. Nezpracované a chybné soubory zůstávají v samostatném seznamu
s důvodem, aby se neztratily v souhrnných počtech. Adresář se nastavuje v
konfiguraci instalace; u spravované instalace ho nastavuje provozovatel a scan
nejde spustit z aplikace. Ruční sken i cron pro stejnou firmu používají společný
zámek. Pokud už sken běží, druhý se nespustí. Pro složku platí limit 500 souborů
na běh a 20 MiB na soubor. Volitelný přesun zpracovaných originálů popisuje § 23.11.20.

**Limity nahrávání přes formulář.** Platí stejné limity jako u ostatních importů: nejvýše 5000 souborů,
40 MiB na soubor a 128 MiB na dávku (viz [§ 21.9.1](#2191-limity-nahravani-a-beh-na-pozadi)); právě velké dávky jsou důvod, proč import běží na pozadí. Zápis
vyžaduje oprávnění k importu; všechny výsledky jsou omezené na aktuální firmu.
Souběžně běží nejvýše jeden import na firmu; pokus o druhý skončí odkazem na ten
běžící.

### 21.9.15 Převod ze Stereo NX: rozsah a pravidla

Průvodce používá nahrání zálohy, výběr firmy, zkoušku nanečisto a potvrzení
importu. V podvojném účetnictví je před zkouškou navíc mapování účtů. Rozsah převodu se
řídí účetním režimem cílové firmy. U prázdného či nejednoznačného deníku import
režim neodhaduje. Označení "EU" bez konkrétního státu volbou pro prázdnou zemi
protistrany určeno není. Vyplněné firemní údaje ze zálohy nejsou předem označené.
Převzetí údajů používá oprávnění ke správě firmy a při souběžné změně vyžádá nový
náhled. IČO, režim účetnictví a plátcovství se tím nemění. Převod nebyl ověřen
pro neziskové organizace a SVJ; průvodce je výrazně upozorní a účetní převod do
období vedeného podle vyhlášky 504 odmítne.

Pokud vlastnímu bankovnímu účtu chybí dokladová řada, průvodce na to upozorní
při výběru firmy. Obsahuje-li záloha jediný účet a jedinou řadu bankovních
výpisů, nabídne jejich přiřazení k výslovnému potvrzení. Potvrzení platí jen
pro převod; původní zálohu nemění a přiřazení zůstane uvedené v protokolu.
Změna této volby vyžaduje novou zkoušku nanečisto. Při více možných účtech,
řadách nebo rozporném nastavení se vazba neodhaduje: doplňte správné řady
účtů ve Stereo NX a nahrajte novou zálohu.
U podvojného účetnictví výpis bez odpovídajícího vlastního účtu, včetně
výpisu s prázdnou řadou, převod ostatních dat nezastaví. Výpis a jeho pohyby
se nepřevedou a protokol je uvede s upozorněním. Duplicitní řada vlastních
účtů převod blokuje; přiřazení řady jedinému účtu stále vyžaduje potvrzení.

Zkouška i převod běží na pozadí, průvodce průběžně ukazuje stav a druhý převod
téže firmy se nespustí, dokud první neskončí. Název ZIPu nemusí odpovídat všem
rokům obsaženým v záloze. Smaže se pouze nahraná kopie ZIPu po potvrzeném zápisu
dokladů; zkouška nanečisto ani neúspěšný převod ji nemažou. Pokud odstranění
selže, import zůstává dokončený a zálohu lze odstranit ze seznamu. Převod zálohu
pouze čte, původní data ani instalaci Stereo NX nemění.

Mapování zachovává syntetiku účtu. Neaktivní cílový účet nelze vybrat. Řady
stejného vlastního bankovního účtu sdílejí analytiku; různé bankovní účty mají
analytiky oddělené. Rozdělení DPH vychází z doložených kontací dokladů,
nikoliv jen ze strany MD/D. Nejednoznačné samovyměření nelze převést společným
náhradním účtem. Automatické rozdělení lze vypnout a mapovat zdrojové účty
ručně; nejednoznačné role potřebné pro další nativní účtování převod zastaví
s vysvětlením. Původní datum, částka a identita zápisu se mapováním nemění.

Účty nákladů a výnosů se přenášejí také na položky dokladů. Je-li účtů více,
import je přiřadí podle částek pouze tehdy, když existuje jediné úplné řešení.
Nejednoznačný nebo příliš rozsáhlý rozpis zůstane s upozorněním k ručnímu
doplnění před další úpravou či zaúčtováním. Totéž platí pro více možných
analytik pohledávek či závazků v nativních předkontacích.
Zaokrouhlení se nepřidává jako další zdanitelná položka. Pokud odpovídá
zaokrouhlení v hlavičce a po jeho oddělení deník jednoznačně souhlasí s položkami,
import přiřadí položkám skutečné nákladové či výnosové účty. Původní zaokrouhlení
i jeho zápis v deníku zachová. Protokol uvede částku a účet zaokrouhlení ke kontrole
před přeúčtováním: běžné účtování v aplikaci používá účty 548/648.
Pokud ve zdroji chybí původní položky a je k dispozici jediná ověřená sazební
rekapitulace, import může vytvořit samostatný náhradní řádek pro každý doložený
nákladový či výnosový účet. Součty i následný běžný přepočet musí přesně zachovat
základy podle účtů, DPH a cenu celkem. Jinak zůstane upozornění k ručnímu rozpisu.
Protokol vytvoření řádků výslovně uvádí; upozornění na chybějící původní položky
zůstává, protože texty a obsah původních položek nelze z deníku obnovit.
Starší doložené importní vazby se nepřejmenovávají. Existuje-li vedle dříve
převzatého účtu bez tečky také jeho nativní varianta s tečkou, mapování se
zastaví a vyžádá sjednocení vazeb. Tyto účty se neslučují automaticky.

Neznámé označení země, například `EMU`, samo neurčuje konkrétní stát.
V přehledu zemí protistran uvidíte původní hodnotu, IČO, DIČ a související doklady.
Vyhledání v registru pouze nabídne zemi; teprve jejím potvrzením ji zahrnete do
nové zkoušky nanečisto a následného převodu. Volba platí pro konkrétní zdrojovou
kartu protistrany, nikoli pro všechny karty se stejným IČO. Lze ji odebrat.
Již známá země na historickém dokladu se touto volbou nepřepisuje.

VIES ověřuje aktuální registraci DIČ, která sama nedokládá sídlo dodavatele ani
stav k datu starší faktury. Potvrďte proto, že navržená země odpovídá původnímu
dokladu. Nepotvrzené DIČ nebo nedostupný registr ponechá zemi k ruční kontrole.
Zemi můžete vybrat ručně podle původního dokladu i bez kladné odpovědi VIES.
Ruční výběr začíná prázdný a použije se až po výslovném potvrzení. Samotná volba
země nepotvrzuje platnost DIČ ani registraci k DPH a vyžaduje novou zkoušku nanečisto.
Vyhledání nemění označení plátce DPH, daňové zařazení ani existující kartu klienta.
Pokud údaje nejsou dostatečné, opravte je ve zdroji nebo zkontrolujte převzatý
koncept ručně. Změnou volby při opakovaném převodu se již importovaný doklad
automaticky neopravuje; změněný podklad vyžaduje kontrolu.

Souhrn zkoušky i importu zobrazuje počty v tabulkách. U podporovaných agend
porovnáte sloupce **Ve zdroji**, **K převodu**, **Nepřevedeno** a **Ke kontrole**;
pomlčka označuje údaj, který report neuvádí. Další počty jsou rozepsané podle
kroku převodu. Řádky, jejichž všechny uvedené počty jsou nulové, jsou skryté
a zobrazíte je volbou **Zobrazit vše**. Pomlčka skrytí řádku nebrání. Důvody
nepřevedení a upozornění zůstávají ve zprávách protokolu.
Období obsažené v záloze se zobrazuje ve formátu data podle jazyka aplikace.
Prázdná tabulka kontroly dokladů proti deníku se nezobrazuje; výsledky ostatních
kontrol rekonciliace zůstávají uvedené.

Tlačítkem **Stáhnout protokol PDF** uložíte výsledek dokončené zkoušky nebo
importu, včetně neúspěšného běhu. PDF obsahuje všechny uvedené počty včetně nul,
zprávy, důvody ruční kontroly a rekonciliaci; není omezené filtrem tabulky.
V aplikaci jsou skupiny upozornění a informací sbalené, chyby jsou rozbalené.
Dlouhé titulky se zobrazují na jednom řádku s výpustkou; celý titulek ukáže
najetí ukazatele a úplné zprávy najdete v rozbaleném detailu.
Zprávy lze filtrovat podle závažnosti nebo vyhledávat podle čísla dokladu,
textu zprávy či důvodu kontroly.
Podrobnosti se zobrazují po 50 záznamech; tlačítkem **Zobrazit dalších** zobrazíte
následující. PDF obsahuje úplný rozpis bez tohoto stránkování.
Protokol zůstává dostupný i po odstranění nahraného ZIPu. Zkouška nanečisto
v PDF zřetelně označuje plánovaný zápis, nikoli vytvořené záznamy.
Uložený protokol je součástí exportu instance a jeho obnovy. Smazáním úlohy
ze seznamu se odstraní také její uložený protokol.

#### 21.9.15.1 Daňová evidence

Převádí se adresář, vydané faktury s položkami, přijaté faktury, bankovní výpisy
a pohyby, pokladní pohyby, vazby úhrad a zařazení do peněžního deníku. Peněžní
deník ve zdroji slouží ke kontrole fyzických pohybů, nevytváří druhou sadu plateb.
Přijaté faktury bez položek dostanou položky podle uložené rekapitulace sazeb DPH
s původním popisem. Samovyměřená daň se nepřičítá k částce splatné dodavateli.

Prázdné nepoužité sazby v rekapitulaci nevytvářejí položky. Nevyplněné
zaokrouhlení lze převzít jako nulové jen při přesné shodě vypočteného součtu
s celkem dokladu. Chybějící částka použité sazby nebo povinný celkový součet
nadále vyžaduje opravu zdroje.

Doklady s neurčenými příznaky DPH nebo cen, neurčenou protistranou či zemí,
nesouladem kontrolní evidence nebo neověřeným datem se převezmou jako
**koncepty**. Také vydaný doklad bez položek vyžaduje ruční kontrolu. Společný
protokol převodu uvádí číslo každého dokladu k ruční kontrole a jeho konkrétní
důvody. Důvody zůstávají také v poznámce dokladu. Koncepty nevstupují do přiznání
DPH; jejich původní úhrady se uchovají. Před potvrzením konceptu ověřte částky,
režim cen, členění DPH, datum a údaje protistrany.

Převod kontroluje uzavřená a již naplněná cílová období. Již převedené záznamy
rozpozná podle zdrojových klíčů; opakování stejné zálohy je nezdvojí. Změněný
nebo chybějící dříve převedený záznam vyžaduje kontrolu, automaticky se
nepřepisuje. Chyba během převodu vrátí celý aktuální zápis zpět.

Podporovaný rozsah je domácí evidence v CZK. Cizoměnové doklady, odpočty záloh,
nepodporované druhy dokladů, přijaté faktury s vlastními položkami nebo naplněné
neověřené agendy převod zastaví s vysvětlením. Majetek, mzdy a sklad vyžadují
samostatný převod.

#### 21.9.15.2 Podvojné účetnictví

Převádí se účtový rozvrh a účetní deník včetně počátečních zápisů a červeného
storna. Záporné kontace zůstávají na původních stranách MD/Dal, takže snižují
obraty. Období určuje datum účetního případu; případný rozpor se samostatným
zdrojovým rokem se objeví v protokolu.

Čistě číselné analytiky se do účtového rozvrhu zapisují s tečkou za prvními
třemi číslicemi: například `022024` jako `022.024` a `548000` jako `548.000`.
Úvodní nuly analytiky zůstávají zachované. Syntetické účty (`343`), již
tečkované analytiky a označení s písmeny (`221kb`) se nepřejmenovávají.
Deník, účty na kartách majetku a návrh mzdových předkontací používají odpovídající
cílové kódy; importní vazby uchovávají původní označení ze Stereo.

Pokud by dva zdrojové účty po doplnění tečky dostaly stejný kód, převod se
zastaví a vyžádá vyřešení kolize. Stejně se postupuje, pokud v cíli existuje
odpovídající účet bez tečky a bez doložené importní vazby. Účty se automaticky
neslučují. Opakovaný import firmy převzaté se starším označením použije původní
importní vazby; již převzaté účty ani historické zápisy nepřejmenuje.

Vedle deníku se přebírají adresář, vydané a přijaté faktury, ověřené bankovní
výpisy a pohyby a pokladní doklady. Doklady se propojí s jejich převzatými
kontacemi, aby se nevytvořilo duplicitní zaúčtování. Úhrady se párují jen při
doložené vazbě a shodě částek a směru platby. Pohyby bez ověřené vazby zůstávají
ke kontrole. Bankovní pohyb bez doložené kontace zůstává ignorovaný, pokladní
doklad konceptem. Před obnovením automatického účtování ověřte vazbu na převzatý
deník, aby se zápis nevytvořil podruhé. Samostatné pokladní pohyby s výslovně
vypnutým DPH, nulovým daňovým rozpisem a bez odkazu na jiný doklad nevyžadují
kontrolu, pokud jejich částka, směr a datum souhlasí s převzatými pokladními
kontacemi. Vydané dobropisy a proformy se přebírají v odpovídajícím druhu
dokladu. Zdrojové zálohové faktury se převádějí jako vydané proformy nebo přijaté
zálohové doklady a samy nevstupují do evidence DPH. Chybějící datum DPH u takového
nedaňového dokladu samo o sobě nevyžaduje kontrolu. Původní položky přijatých
faktur se zachovají při úplné shodě s rekapitulací DPH. Neověřené typy, vazby
záloh a daňové členění zůstávají konceptem s konkrétním důvodem kontroly; nejde
automaticky o stornované doklady.

Doložený výpis obsahující pouze počáteční stav banky se převezme jako výchozí
zůstatek, nikoli jako příjmový bankovní pohyb. Hlavička má shodný počáteční
a konečný zůstatek, nulové příjmy a výdaje a žádné transakce. Datum je den před
datem počátečního stavu ve zdroji, aby se následné skutečné pohyby téhož dne
započítaly do zůstatku. Počáteční zápis v převzatém účetním deníku zůstává
zachovaný. Protokol uvádí tyto záznamy samostatně jako **Počáteční zůstatky
banky** a jejich převzetí označuje informací **Počáteční zůstatek banky převzatý
bez peněžního pohybu**. Nejde o upozornění na chybějící příjem.

Není-li počáteční stav doložený jednoznačně, protokol uvede **Neověřený
počáteční stav banky** a vyžádá kontrolu zdroje. Pokud byl stejný počáteční stav
dříve převzat jako bankovní pohyb, opakovaný import se zastaví s požadavkem
na opravu dřívějšího převodu. Původní pohyb ani účetní zápisy automaticky nemaže.

Doložený počáteční stav pokladny se převezme jako potvrzený evidenční pokladní
doklad s účelem **Ostatní**. Informativní vazba ho spojí s přesnou kontací
převzatého otevíracího zápisu. Vlastní účetní zápis nevzniká a původní otevírací
zápis se nemění. Protokol uvádí **Počáteční stavy pokladny** samostatně;
takový doklad není tržbou ani neověřeným běžným pokladním pohybem.

Stejné pravidlo lze při opakování převodu použít i na nezměněný koncept,
který předchozí import vytvořil z téhož doloženého počátečního stavu. Pokud
částka, datum, měna, pokladna, doklad nebo převzatá kontace nesouhlasí, převod
se zastaví k ruční kontrole. Nejasný zdrojový počáteční stav zůstává konceptem
s upozorněním **Neověřený počáteční stav pokladny**.

Záporné bankovní výdaje zachovávají svůj finanční dopad a vazbu na původní
kontace. U přijatých dokladů se rozlišuje úhrada záporného dokladu a snížení
dřívější úhrady běžné faktury; kontrola saldokonta používá čistý součet včetně
vratek. Záporné snížení úhrady vydané faktury nebo pokladní úhrady zůstává
spolu s ostatními úhradami téhož dokladu k ruční kontrole.

Automatické párování úhrad vyžaduje také jednoznačnou hlavičku příslušné
vydané nebo přijaté faktury ve stejném účetním roce a shodu součtu celé skupiny
plateb se zdrojovou uhrazenou částkou. Samotná shoda jedné platby nestačí.
Pokud se tyto podklady neshodují nebo část skupiny nelze převést, zůstane
celá skupina k ruční kontrole. Týká se to i úhrad zálohových dokladů;
neověřená část skupiny se automaticky nespáruje.

Ověřené úhrady určují uhrazenou částku, stav zaplacení a datum poslední
platby i při opakovaném importu již spárovaných plateb. To umožňuje dorovnat
stav faktury, která byla po prvním převodu potvrzena z konceptu. Doklad,
který stále vyžaduje kontrolu jako koncept, si tento stav zachová. Historické
úhrady se přebírají bez poděkování za úhradu a bez zakládání e-mailů do fronty.

Cizoměnové faktury s doloženou měnou a kurzem se převezmou; neověřené členění DPH
zůstává konceptem. Potřebné měny musí existovat v Nastavení měn cílové firmy.
Zdrojový účetní deník neobsahuje cizoměnové částky, proto se přebírá v CZK. Před
kurzovým přeceněním zkontrolujte a doplňte cizoměnové zůstatky. Bankovní pohyby
bez doloženého kódu měny se nepřevádějí. Cizoměnový doklad se převádí jen při
shodě položek v měně, zdrojového kurzu a korunových částek. Neověřené doklady se
vypíšou jako nepřevedené; jejich zdrojové kontace zůstávají v účetním deníku.
Neověřené měnové vazby úhrad se automaticky nepárují.

Převod zahrnuje také podporované karty dlouhodobého a drobného majetku,
historické odpisy, karty zaměstnanců a pracovní vztahy, sklady, skladové karty
a vozidla. Tyto evidence nevytvářejí další účetní zápisy vedle převzatého
deníku. Dostupnost některých evidencí závisí na zapnutých modulech cílové firmy.

U nehmotného majetku pořízeného od roku 2021 lze převzít také zdrojový způsob
daňového odpisování **M** a účetní způsob **R**, pokud úplný měsíční účetní plán
přesně odpovídá daňovým odpisům po zdaňovacích obdobích cílové firmy. Nestačí
samotné označení metody: převod ověřuje částky, návaznost měsíců, uplatněné
odpisy a jejich shodu s kartou. Technické zhodnocení se touto cestou nepřevádí.
Uplatněné odpisy zůstanou v počátečních oprávkách bez dalšího účtování historie.
Budoucí odpisy pokračují přesnými částkami zdrojového plánu, včetně odlišné
částky posledního měsíce. Neověřený nebo nepodporovaný plán se nepřevezme
a protokol vysvětlí důvod.

Ověřené historické mzdy standardního hlavního pracovního poměru se přebírají do
`Mzdy → Nastavení mezd → Přechod z jiného programu → Převzaté mzdy` se zdrojem Stereo NX. Přenáší se měsíční hrubá
a čistá mzda, základy a pojistné, zálohová daň, odpracovaná doba, sražené částky
a dobírka. Odvody zaměstnavatele se rekonstruují podle historických sazeb
přiložených v záloze a protokol na to upozorní. Převod nevytváří nový mzdový
výpočet ani další účetní zápisy.

Převod přes společné nastavení mezd doplní chybějící modul, účtárnu a začátek
vedení mezd na měsíc po posledních zdrojových mzdách, pokud to licence
a podporované období dovolují. Existující nastavení ani datum nepřepíše.
Historické mzdy patří před tento začátek; měsíce od něj zpracovává MyÚčto.
Chybějící sazby, neúplné údaje nebo nepodporované varianty mezd se označí
v protokolu a nepřevezmou jako úplné historické mzdy. Převzatá srážka je částka
již sražená v daném měsíci, nezakládá exekuci ani dohodu pro budoucí výpočty.
Počáteční roční kumulace se zatím nedoplňují. Z ověřených mzdových kontací
a parametrů zálohy vzniká návrh předkontací v `Mzdy → Nastavení mezd → Přechod z jiného programu`. Jednoznačné
kontace, u kterých je v nastavení mezd pořád výchozí účet, převod uplatní sám; ostatní se použijí teprve po
potvrzení účetní ([§ 108.9.11](108_Prechod_z_PAMICA.md#108911-kontace-mezd-z-puvodniho-programu)). Již
potvrzený návrh převod nepřepisuje.

Neúplné údaje dětí, mzdové daňové údaje, dovolené a průměry se bez ověřeného
významu a období nepřebírají. Nepřevádí se leasing, skladové doklady a stavy
zásob, objednávky ani opakované trasy jako skutečně uskutečněné jízdy. Neověřené
technické zhodnocení se nepřičítá k ceně majetku. Samostatná kontrolní evidence
DPH, interní doklady a počáteční saldo se nepřebírají jako samostatné doklady;
jejich kontace mohou být součástí zdrojového deníku. Konkrétní vynechané údaje
a jejich počty uvádí protokol.

Po úspěšném převodu nabízí protokol odkazy na převzaté doklady a peněžní pohyby
k ruční kontrole. Zkouška nanečisto odkazy na dočasné záznamy nenabízí, protože
se všechny její zápisy vracejí zpět. U podvojného účetnictví se po úspěšné
kontrole předvahy zároveň dokončí aktivace účetnictví od začátku prvního
převáděného roku. Zkouška nanečisto stav aktivace nemění.

#### 21.9.15.3 Správa záloh

Výchozí heslo je součástí serverového importéru; prohlížeč jej nevyžaduje ani
neobdrží. Záloha se nerozbaluje do souborů. Nahranou zálohu najdete v seznamu
**Dříve nahrané zálohy** i po obnovení stránky. Dokončenou zálohu lze znovu
otevřít (**Otevřít zálohu**) bez dalšího nahrávání; nepotřebnou nebo nedokončenou
zálohu lze odstranit (**Odstranit zálohu**) a uvolnit místo. Firma může mít
nejvýše tři nahrané zálohy. Odstranění zálohy nemaže již importované doklady.
Dočasné uploady podléhají úklidu po sedmi dnech. Čtení archivu má limit
20 000 položek, nejvýše 64 MiB na soubor a 1 GiB celkového rozbaleného obsahu.

#### 21.9.15.4 Technická kontrola zdroje

Bez připojení k aplikační databázi lze zálohu prověřit příkazem:

```text
php api/bin/stereo-nx-inspect.php --archive=backup.zip --company=0 --password-stdin --purchases
```

Bez volby `--password-stdin` se použije výchozí heslo Stereo NX. Jiné heslo lze
předat standardním vstupem, například přesměrováním ze souboru uloženého mimo
repozitář. Index firmy odpovídá seznamu `ObsahBck.txt`; index `0` označuje
adresář `Firma_0`.

Výstupem je JSON se schématem, počty řádků, kontrolou domácích úhrad a při volbě
`--purchases` také souhrnem přijatých rekapitulací. Neobsahuje hodnoty
jednotlivých firemních řádků. Tento příkaz **neimportuje data a není zkouškou
převodu nanečisto**; úplnou zkoušku provede průvodce v aplikaci.

Volba `--accounting` navíc kontroluje zdrojový účetní deník proti účtové osnově.
Vrací souhrn částek v haléřích, rozsah dat a počty nalezených problémů. Rozpor
mezi datem účetního případu a zdrojovým rokem ohlásí jako upozornění. Kontaci
časově řadí podle data účetního případu a původní rok uchová samostatně.
Součástí jsou také počty zaměstnanců a mzdových záznamů, kontrola jejich
vzájemných vazeb a období. Osobní údaje ani částky jednotlivých mezd diagnostika
nevypisuje; mzdové výpočty neověřuje.

### 21.9.16 Import firmy z Kompletního exportu dat MyÚčta

Pro převod databázových grafů firmy použijte stávající **Systém → Kompletní
export dat**, vyberte **Úplný obnovitelný archiv** a ponechte období bez omezení.
Export již obsahuje právě vybranou firmu, JSONL data, kontrolní součty a soubory.
Není potřeba zavádět nový formát zálohy. Běžný databázový ZIP ze sekce Zálohy
není vstupem tohoto příkazu.

V aplikaci otevřete `Systém → Přechod z jiných účetních systémů`, u dlaždice
**MyÚčto / MyInvoice** klikněte na **Otevřít průvodce**. Vyberte ZIP, vyplňte stabilní název
původní instance a případně heslo ZIPu. Klikněte na **Zkontrolovat nanečisto**.
Po úspěšné kontrole uvidíte přehled ověřených, nových a již přenesených řádků
včetně oblastí mimo rozsah. Potvrďte cílovou firmu a klikněte na
**Importovat do aktuální firmy**. Cílem je firma vybraná v přepínači aplikace;
změna firmy zruší výběr souboru i výsledek kontroly. Potřebujete právo zápisu
pro import, účetní deník a nastavení firmy.

Nese-li export účetnictví (účtovou osnovu, účetní období nebo deník), musí
cílová firma vést po celou dobu stejný účetní rámec jako zdrojová firma
(vyhláška 500, nebo 504 u neziskových organizací). Jinak kontrola nanečisto
převod odmítne s datem, od kterého se rámce liší. Export bez historie rámce
se posuzuje jako celý vedený podle vyhlášky 500. Evidence členů a příspěvků,
dotací, kapitálu a podklady daně z příjmů neziskové organizace se nepřenášejí.
Převod pro neziskové organizace nebyl ověřen a průvodce u nich ukáže výrazné
upozornění; před převodem kontaktujte podporu.

Některá nastavení převod nepřenáší: cenové hladiny skladu, šablony fakturace
výkazů práce a pravidla rozúčtování nákladů. Doklady
a odběratelé, kteří na ně odkazují, se převedou s čísly, cenami i účty beze
změny, jen bez vazby na tato nastavení. Protokol běhu vypíše, u kolika řádků
se vazba odpojila. Zápočty dobropisů se převádějí včetně vazby na fakturu.

Průvodce přijímá ZIP do **2 GiB**, nahrává jej po částech a používá stejný
importér jako CLI. Data firmy se čtou proudem po tabulkách, takže obnovu zvládne
i firma se statisíci řádky deníku a přiřazení dimenzí. Kontrola i obnova běží na pozadí ve společném workeru importů. Stránku
můžete zavřít: po návratu se připojí k rozpracovanému běhu. V **Historii běhů**
uvidíte průběh, protokol i výsledek dokončených kontrol a obnov. Nahrané ZIPy
se čistí po 24 hodinách bez práce s nimi; protokoly zůstávají v historii.

Prázdné heslo použije heslo záloh cílové instalace. Zadané heslo se pro předání
workeru dočasně uloží zašifrované, vázané na firmu a nahraný ZIP; worker je po
převzetí odstraní. Po návratu na stránku heslo zadejte znovu, pokud je potřeba.
Obnova probíhá v jedné transakci, během běhu ji nelze přerušit. Pokud se
odpověď ztratí, výsledek najdete v historii; opakovaná kontrola ověří dokončený
import bez duplicit.

Import spouští správce instalace z příkazové řádky. Cílovou firmu vyberte
pomocí jejího ID; musí již existovat a mít stejné IČO, zemi, výchozí měnu, účetní režim, typ poplatníka, období DPH,
plátcovství včetně historie a význam klasifikací DPH. Její nastavení, přístupy uživatelů
ani přihlašovací údaje se nepřepisují. Cíl nesmí obsahovat vlastní obchodní data;
přítomné výchozí číselníky se mohou použít při shodném významu.

Účtová osnova exportované firmy je pro její deník závazná. Účty, které prázdná
cílová firma už má (výchozí osnova nové firmy), se párují podle čísla účtu
a při první obnově převezmou význam a název zdroje: druh účtu, stranu,
syntetiku, daňovou uznatelnost, zúčtovací povahu a aktivitu. Protokol je vypíše
v `adopted_chart`. Prázdná je firma, která nemá žádný zápis deníku ani doklad;
firmu s vlastními daty obnova odmítne celou. Při opakované obnově do firmy, která
už převzatá data má, se osnova nemění: liší-li se význam některého účtu, obnova
skončí bez zápisu a vypíše účty s rozdíly.

Nejprve spusťte zkoušku nanečisto:

```bash
php api/bin/myucto-import.php --file=export.zip --supplier=2 --actor=1 --source=zdrojova-instance
```

`--supplier` je ID cílové firmy, `--actor` ID aktivního uživatele a `--source`
stabilní jedinečný název původní instance. Zkouška provede skutečné zápisy,
ověří přenesené hodnoty a vrátí transakci i nově vytvořené soubory. Protokol
obsahuje počty vytvořených, použitých a již převzatých řádků, rekonciliaci
po tabulkách a `outside_scope` — nepřenesené neprázdné tabulky.

Mzdové osobní údaje (rodná čísla, čísla účtů a další) jsou v exportu zašifrované
klíčem zdrojové instalace a vázané na zdrojovou firmu. Obnova je dešifruje
a zašifruje klíčem cílové instalace pro cílovou firmu; ověří přitom masku
i otisk každé hodnoty. Při obnově do jiné instalace předejte klíče zdroje
v souboru `--source-keys=SOUBOR` (JSON s hodnotami `secret_encryption_key`,
`secret_encryption_previous_keys`, `payroll_hash_key` a `pepper` zdrojové
instalace). Soubor musí mít práva jen pro vlastníka, mějte jej mimo archiv
exportu a po obnově jej smažte. Šifrovaný údaj, který nejde dešifrovat, obnovu
zastaví.

Obnova přenáší partnery a jejich účty, měny, kategorie, střediska,
účtovou osnovu, firemní předkontace, účetní období, zakázky a výkazy práce, faktury a jejich položky,
pravidelné šablony, jednoduchý ceník, pokladnu, bankovní výpisy a transakce,
úhrady, vypořádání a zápočty, majetek s odpisy a účetní deník. Přenáší také ruční
klasifikace bankovních a pokladních pohybů daňové evidence a jejich historii,
včetně zrušených klasifikací. Uložené částky,
řádkové součty, daňová data a režim cen včetně DPH se zachovávají. Původní PDF
přijatých faktur, jejich zdrojové soubory a importovaná PDF vydaných faktur se
kopírují do nových cest; binární výpisy se obnovují k přemapovaným řádkům.
PDF vydaných faktur vytvořená aplikací se mohou v cíli vygenerovat znovu.

Obnova dále přenáší:

- **Dokumenty**: strom složek, dokumenty včetně koše a příloh rozbalených
  z datových zpráv, jejich soubory, údaje datových zpráv, vytěžení a vazby
  na doklady, kontakty, zakázky a zápisy deníku. Soubory se uloží do úložiště
  dokumentů cílové firmy, náhledy se vygenerují znovu.
- **Archiv PDF vydaných faktur** (odeslané a archivované verze) včetně souborů.
- **Analytické dimenze**: typy a hodnoty dimenzí, jejich přiřazení dokladům
  a řádkům účetního deníku včetně rozpadu na podíly, povinnost dimenzí na účtech,
  mapa účtotvorné dimenze, výchozí dimenze klientů, zakázek a bankovních účtů
  a dimenze pravidel účtování banky. Sdílené dimenze skupiny firem obnova
  nezakládá znovu: dohledá je podle kódu typu a hodnoty ve skupině, do které
  cílová firma patří. Když cílová firma do skupiny nepatří nebo skupině některý
  typ či hodnota chybí, obnova skončí bez zápisu a vypíše, co chybí. Firmu pak
  zařaďte do skupiny se stejnými dimenzemi a obnovu opakujte.
- **Interní doklady** s řádky, **vazby účetních zápisů na doklady**, **šablony
  účetních zápisů** a **poznámky k zápisům**.
- **Daně**: přiznání k dani z příjmů a rozpis záloh na daň a pojistné.
- **Banku a automatiku**: pravidla účtování banky, naučené protistrany
  a obchodníky plateb kartou, pravidla zařazení nákladů, šablony bankovních
  pravidel, nastavení automatického účtování a podepisování PDF výstupů.
- **Ostatní pohledávky a závazky**: druhy včetně jejich číselných řad
  a profilů kontace, doklady v konceptu i zaúčtované, jejich splátky, úhrady
  z banky a pokladny, opakování, vlastní kontaci, dimenze, připojené dokumenty,
  vazby z faktur a pravidel banky a nastavení složky dokumentů. Zaúčtovaný doklad
  si ponechá svůj převzatý zápis deníku, obnova ho znovu neúčtuje.
- **Historii** oprav účtování a kroků uzávěrky.
- **Mzdy**: zaměstnance, pracovní poměry, nepřítomnosti, dovolenou, srážky
  a exekuce, převzatá hlášení JMHZ, počáteční stavy a referenční součty převzetí
  mezd. Osobní údaje zaměstnanců obnova přešifruje pro cílovou firmu (viz níže
  `--source-keys`).
- **Podání** DPH, kontrolních a souhrnných hlášení včetně odeslaných XML.
- **Čerpání záloh** vydaných i přijatých dokladů, rozpad řádků deníku na doklady
  saldokonta a párovací symboly řádků převzatých z jiného programu.
- **Výkazy**: kategorie účetní jednotky, výjimky mapování řádků a přílohy.
- **Nastavení účetnictví firmy** a **převodní mapu** z Heliosu.
- **Auditní stopu** firmy, kterou obnova v cíli zapečetí do řetězu cílové
  instalace. Na spravované instalaci se auditní stopa nepřenáší.
- **Číselné řady a počítadla**: číselník řad, počítadla vydaných a přijatých
  dokladů, řady účetních dokladů a číslovací nastavení firmy (šablony čísel
  dokladů, období řady faktur, číslování přijatých dokladů). Další doklad
  navazuje na převedené a převedené doklady zůstávají ve svých řadách.

Výchozí nastavení, které nová firma dostane při založení nebo při prvním
otevření (šablony bankovních pravidel, automatické účtování, podepisování PDF,
doporučené šablony zápisů), první obnova nahradí nastavením zdroje, pokud ho
export nese. Řady založené průvodcem se spárují s řadami zdroje a převezmou
jejich předponu, název a šablonu. Počítadlo, které cílová firma už má, se jen
zvýší na hodnotu zdroje. Podpisové profily, skupiny firem a vozidla
se nepřenášejí; vazby na ně se odpojí a protokol je vypíše.

Vazby na doklady, které export nenese (dokument nebo dimenze u smazaného
dokladu, výchozí dimenze skladové karty nebo kategorie, oprava účtování
u smazaného pohybu, řada smazaného druhu ostatní položky), obnova vynechá a protokol je
vypíše jako vynechané vazby. Soubory, které export nenese, protokol vypíše jako
chybějící. Nenese-li export počítadla řad vydaných nebo přijatých dokladů
(starší export, záloha MyInvoice, doklady číslované ručně), protokol upozorní,
abyste před vystavením dalšího dokladu zkontrolovali číselné řady v nastavení.
Export starší verze ani záloha MyInvoice tyto oblasti nenesou; obnova z nich
probíhá jako dosud a výchozí nastavení cílové firmy ponechá.

Firemní předkontace zachovají účty, priority a aktivitu; neúčtují doklady znovu.
Globální instalační předkontace se nepřenášejí, proto se jejich výchozí pravidla
mohou mezi instalacemi lišit. Nenulové kódy účtů předkontací musí být obsažené
v exportované účtové osnově. Existující firemní pravidlo se stejným klíčem
a prioritou se použije jen při shodném významu, jinak se obnova odmítne.
Historie klasifikací zachová původní časy a změny kategorií; odkazy na autory
se stejně jako ostatní uživatelské odkazy převedou na importujícího uživatele.
Zdrojové uživatelské účty se neobnovují.

Firmu obnovenou starším profilem z exportu, který nesl i oblasti, jež starší
profil nepřenášel (předkontace, klasifikace, dokumenty, dimenze, číselné řady
a další výše), nelze tímto importem dodatečně rozšířit. Pro úplný přenos použijte
prázdnou cílovou firmu; opakování obnovy provedené současným profilem zůstává
bez duplicit.

Skladové grafy, přihlašovací údaje a tokeny (bankovní spojení, e-mailové
profily), historii AI, importní úlohy a převodní mapy jiných programů než Helios, mzdové běhy
vypočtené v MyÚčtu, návrhy
a doporučení automatiky, mezipaměti, nálezy kontroly deníku, data bankovních
API ani další tabulky mimo tento seznam obnova nepřenáší. Doklad s živou vazbou na nepodporovaný
graf se odmítne, vazba se tiše nenuluje. Rovněž se odmítají nepodporovaná
syntetická ID závěrkových zápisů. Zkontrolujte proto před ostrým importem
`outside_scope` a celý výsledek zkoušky.

Export se čte proudem: tabulky řádek po řádku a přílohy přímo do dočasných
souborů, v paměti zůstávají jen indexy. Limity chrání před poškozeným nebo
podvrženým archivem:

| Limit | Hodnota |
|---|---|
| Celý ZIP (rozbalený obsah) | 20 GiB, nejvýše 250 000 položek |
| Manifest | 64 MiB |
| Data převáděných tabulek celkem | 8 GiB |
| Řádků v jedné tabulce | 20 000 000 |
| Jeden řádek dat | 16 MiB |
| Jedna příloha | 512 MiB |
| Kompresní poměr položky nad 1 MiB | nejvýše 300 : 1 |

Dočasné soubory obnovy vznikají v adresáři pro dočasné soubory PHP
(`sys_get_temp_dir()`) a po skončení běhu se smažou; počítejte tam s volným
místem zhruba ve velikosti rozbalených dat firmy.

Po kontrole protokolu přidejte `--apply`:

```bash
php api/bin/myucto-import.php --file=export.zip --supplier=2 --actor=1 --source=zdrojova-instance --apply
```

Šablony pravidelné fakturace se přenesou **pozastavené**, s vypnutým automatickým
vystavením a odesláním. Zkontrolujte jejich nastavení a termíny a poté je
aktivujte. Automatické upomínky převzatých faktur jsou vypnuté. Veřejné a
schvalovací tokeny vydaných faktur se nepřenášejí; rozpracované schvalovací
žádosti je potřeba v cíli zahájit znovu.

Opakování stejného importu nevytvoří duplicity a ověří existující hodnoty i
soubory. Změněná zdrojová data nebo změněné převzaté doklady se odmítnou;
příkaz neslouží k průběžné synchronizaci. Heslo ZIPu se čte z
`MYUCTO_IMPORT_PASSWORD`, případně z `cron.backup.password` cílové konfigurace.
Heslo nezadávejte jako argument příkazu.

### 21.9.17 Převod databázové zálohy původního MyInvoice

Databázový ZIP z funkce **Zálohy** původního MyInvoice lze převést na balíček
pro dlaždici **MyÚčto / MyInvoice** v `Systém → Přechod z jiných účetních
systémů`. V průvodci zvolte **MyInvoice – databázová
záloha**, nahrajte databázový ZIP a případné ZIPy s originály dokladů. Firma
se vybere podle IČO cílové firmy; záloha musí obsahovat právě jednu shodu.
Převod používá účetní režim a historii DPH cílové firmy. Nejprve je nastavte
v **Nastavení → Firmy** a potvrďte, že odpovídají všem převáděným dokladům.
Pak spusťte **Zkontrolovat nanečisto** a po úspěšné kontrole potvrďte import.
Převod i kontrola běží na pozadí, průběh a protokol jsou ve stejném průvodci.

Používá se stávající záloha; SQL ze zálohy se nikdy nespouští.
Převod lze provést také z příkazové řádky.
Výsledný ZIP slouží k importu firmy, nikoli k obnově celé instalace.

Přenášejí se kontakty a jejich bankovní účty, projekty a výkazy práce, měny,
bankovní účty firmy, střediska, kategorie příjmů a výdajů, ceníky, pravidelná
fakturace, vystavené a přijaté faktury s položkami, bankovní výpisy a pohyby,
úhrady a jejich párování. Pravidelná fakturace se přebírá pozastavená, bez
automatického vystavování a odesílání. Uživatelé, oprávnění, přístupové klíče,
DMS, mzdy, účetní deník a další oblasti mimo tento seznam se nepřenášejí.

MyInvoice nevede historii plátcovství používanou MyÚčtem. Pro převod z příkazové
řádky správce připraví ověřený JSON seznam změn: datum účinnosti, příznaky `is_vat_payer`
a `is_identified` jako čísla 0/1 a `annual_deduction_percent` jako číslo nebo
`null`. Například pro syntetickou firmu, která byla po celé převáděné období
plátcem bez zadaného krácení:

```json
[
  {
    "effective_from": "1900-01-01",
    "is_vat_payer": 1,
    "is_identified": 0,
    "annual_deduction_percent": null
  }
]
```

Použijte skutečná ověřená data firmy, ne tento příklad. Stejnou historii a
účetní režim nastavte v cílové firmě; import jejich shodu ověří. Cílová firma
musí splnit také ostatní podmínky [§ 21.9.16](#21916-import-firmy-z-kompletniho-exportu-dat-myucta).

```bash
php api/bin/myinvoice-backup-convert.php \
  --backup=/cesta/databazova-zaloha.zip \
  --company=1 \
  --accounting-mode=tax_evidence \
  --vat-history=/cesta/historie-dph.json \
  --files=/cesta/originaly.zip \
  --output=/cesta/myinvoice-import.zip
```

`--company` je ID firmy v **původní záloze**. Pro podvojné účetnictví použijte
`--accounting-mode=double_entry`. Výstupní soubor nesmí existovat. Parametr
`--files` lze vynechat, nejsou-li v dokladech odkazy na originály, nebo opakovat
pro více archivů (nejvýše 16).

Samotný databázový ZIP soubory neobsahuje. Běžný PDF archiv MyInvoice nemusí
obsahovat importované vystavené PDF ani původní ISDOC/XML přijatých dokladů.
Archivy originálů musí zachovat cesty `storage/purchase-invoices/...` a
`storage/invoices-imported/...` (případně bez prefixu `storage/`). Chybějící
odkazovaný originál nebo nesouhlasící kontrolní součet zastaví převod; tyto
soubory se nedoplňují nově vygenerovaným PDF.

Heslo vstupních ZIPů zadejte proměnnou prostředí `MYINVOICE_BACKUP_PASSWORD`,
nikoli argumentem příkazu. Výstup převezme stejné heslo; samostatné heslo lze
nastavit přes `MYINVOICE_BACKUP_OUTPUT_PASSWORD`. Výstup je citlivý jako běžná
záloha. Databázový ZIP musí obsahovat právě jeden SQL dump ve standardní podobě
`mariadb-dump` / `mysqldump` (`CREATE TABLE` a `INSERT INTO … VALUES` s literály).
Libovolné SQL skripty, výrazy a jiné způsoby zápisu nejsou podporované.

Limity převodu: každý vstupní ZIP do 2 GiB, rozbalený SQL dump do 512 MiB,
podporované databázové řádky **celé zdrojové instance** do 64 MiB / 100 000
řádků. Pro vybraná data firmy a její originály pak platí limity obnovy z exportu
MyÚčta (viz výše). Starší bankovní výpis bez firmy se přiřadí podle
účtu a banky; pokud nelze v záloze určit jedinou firmu, převod skončí chybou.

Výsledný ZIP nahrajte přes dlaždici **MyÚčto / MyInvoice** v `Systém → Přechod z jiných účetních
systémů`, použijte stabilní název původní
instance a nejprve spusťte kontrolu nanečisto. Obnova pak běží ve stávajícím
workeru s jeho průběhem a protokoly; opakované spuštění stejného balíčku a
názvu instance nevytváří duplicity.

### 21.9.18 Vyúčtování záloh z Pohoda XML

Dodavatelé energií a služeb (plyn, teplo, nájem) posílají vyúčtovací faktury jako Pohoda XML,
ve kterém konečná faktura odečítá měsíční zálohy řádky `inv:invoiceAdvancePaymentItem`.
Každý řádek je jedna přijatá platba: částka s DPH a den přijetí v poznámce (např. „platba
přijata 2026-05-15"). Variabilní symbol faktury je její číslo, zálohy ale zákazník platí pod
**číslem zákazníka**. Import ho najde a podle něj zálohy odečte sám.

**Párovací symbol záloh.** Číslo zákazníka hledá import v tomto pořadí: ID odběratele ve
zdrojovém systému (`partnerIdentity/extId`), párový symbol dokladu (`inv:symPar`), párový
symbol odpočtu zálohy, text dokladu („Vyúčtování klienta č. 900123") a poznámka odpočtu
zálohy („Platba zákazníka č. 900123"). Uloží se na faktuře jako **Párovací symbol záloh**
(v detailu faktury, jen ke čtení) a podle něj hledají zálohy i akce **Odečíst zálohu**
a **Odečíst zálohy podle VS** ([§ 15.4.2](15_Faktura_editor.md#1542-cerpat-zalohy-na-fakture-vic-zaloh-i-postupne-po-milnicich)).
Variabilní symbol faktury zůstává její číslo. Text dokladu se převezme jako text nad položkami.

**Odběratel bez IČO.** Fyzickou osobu najde import nejdřív podle zálohových faktur s párovacím
symbolem (karta, na kterou chodí zálohy), pak podle jména v libovolném pořadí slov („Novák Jan"
i „Jan Novák") se shodným PSČ nebo obcí. Jmenuje-li se karta stejně, ale adresa se liší,
založí import novou kartu a v reportu na to upozorní.

**Co musí být v MyÚčtu před importem.** Ke každé platbě ze souboru zálohová faktura odběratele
s platebním VS = číslo zákazníka, přijatá úhrada ve stejné výši (tolerance 0,01 Kč) a ze
stejného dne (jiný den do ±3 dnů jen tehdy, je-li taková úhrada jediná), daňový doklad
k přijaté platbě a v podvojném účetnictví zaúčtovaná úhrada. Zálohové faktury můžete vystavit
i zpětně k už přijatým platbám, jen kvůli daňovým dokladům.

**Když se spárují všechny platby,** import zálohy odečte celé podle daňových dokladů k platbě
(základ a DPH odpočtu jsou z nich, ne z nezaokrouhlených čísel v souboru) a fakturu uloží jako
**Odeslanou**. Částka k úhradě se porovná s částkou ze souboru (`inv:liquidation`), haléřový
rozdíl se převezme jako zaokrouhlení dokladu. Je-li záloh víc než plnění, vznikne vyúčtování
s přeplatkem k vrácení; to musí mít firma povolené volbou **Povolit vyúčtování s částkou
k vyplacení** (viz [Vyúčtování s přeplatkem](15_Faktura_editor.md#vyuctovani-s-preplatkem-rocni-vyuctovani-zaloh)).
Účet odběratele ze souboru (`inv:paymentAccount`) se uloží mezi jeho bankovní účty, příkaz
k vrácení přeplatku ho pak nabídne.

**Když některá platba chybí,** neodečte se nic a faktura zůstane **Konceptem**. Varování
v reportu vypíše každou nespárovanou platbu s důvodem, například „Platba z 15. 5. 2026 ve výši
1 000,00 Kč: chybí zálohová faktura nebo daňový doklad k přijaté platbě s VS 900123".
Postup:

1. Vystavte chybějící zálohové faktury a daňové doklady k platbám (a zaúčtujte úhrady).
2. Otevřete koncept faktury a klikněte na **Odečíst zálohu**; zálohy se stejným párovacím
   symbolem přijaté do DUZP faktury budou předvybrané. Víc faktur najednou zpracuje
   **Odečíst zálohy podle VS** v seznamu faktur.
3. Zkontrolujte, že částka k úhradě odpovídá vyúčtování, a fakturu vystavte.

**PDF k vyúčtování.** Nahrajete-li spolu s XML i PDF se stejným jménem (např.
`vyuctovani-2026-05.xml` a `vyuctovani-2026-05.pdf`), připojí se k faktuře jako její originál.
Platí jen pro XML s jediným dokladem.

## 21.10 Související kapitoly

- [Export vydaných faktur](20_Exporty.md)
- [Export přijatých faktur](24_Export_prijatych.md)
- [AI extrakce přijatých faktur](25_AI_extrakce.md)
- [OSS](45_OSS.md)
- [Faktura: editor](15_Faktura_editor.md)
- [Klienti](18_Klienti.md)
- [Zakázky](19_Zakazky.md)
