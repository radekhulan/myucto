# 15. Faktura - editor a výkaz víceprací

> Návod, jak vytvořit a upravit fakturu v editoru: vyplnit hlavičku a položky, zvolit
> způsob úhrady, přidat výkaz víceprací, nechat ho schválit zákazníkem, vystavit zálohovou
> fakturu a opravit chybný doklad. Pro každého, kdo fakturuje.

## 15.1 Kdy to potřebujete

Kapitolu otevřete, když:

- vystavujete novou fakturu, zálohovou fakturu nebo dobropis,
- fakturujete za hodiny a zákazník chce vidět rozpis práce nebo materiálu,
- zákazník musí výkaz víceprací před vystavením schválit,
- chcete fakturu zaplacenou hotově rovnou vyrovnat v pokladně,
- fakturujete v cizí měně nebo s cenami včetně DPH,
- prodáváte majetek nebo fakturujete plnění na delší období (předplatné, nájem),
- potřebujete opravit už vystavenou fakturu.

Editor otevřete přes **Nová faktura** (na dashboardu, v seznamu `Prodej → Vydané faktury`
nebo z detailu klienta či zakázky).

## 15.2 Než začnete

- **Klient.** Fakturu vystavujete na klienta, který musí být založený (`Prodej → Klienti`,
  viz [18. Klienti](18_Klienti.md)). Klienta lze vybrat i při psaní přímo v editoru.
- **Zakázka** (volitelná). Předvyplní hodinovou sazbu a splatnost, viz [19. Zakázky](19_Zakazky.md).
- **Číslování faktur.** Šablonu čísla nastavíte v `Nastavení`, záložce
  **Číslování faktur** (viz [§ 95.5.3](95_Multi_supplier.md#956-krok-za-krokem-cislovani-faktur)).
- **Výchozí režim cen.** Chcete-li, aby nové faktury měly ceny včetně DPH, zapněte v
  `Nastavení`, záložce **Fakturace**, volbu **Nové faktury s cenami včetně DPH**
  (viz [§ 95.3](95_Multi_supplier.md#95131-co-je-per-dodavatel-izolovane)).
- **Pokladna.** Pro hotovostní úhradu musíte mít založenou aspoň jednu korunovou pokladnu
  ([§ 32.1](32_Pokladna.md#32111-ciselnik-pokladen)).

## 15.3 Krok za krokem: vystavit fakturu

![Editor faktury](img/09_editor.webp)

1. Klikněte na **Nová faktura**.
2. V poli **Typ dokladu** zvolte typ (**Faktura - daňový doklad**, **Zálohová faktura
   (proforma)**, **Opravný daňový doklad (dobropis)**, **Splátkový kalendář** nebo **Platební kalendář**).
3. Vyberte **Klienta**. Případně vyberte **Zakázku** klienta.
4. Zkontrolujte data **Vystaveno**, **DUZP** a **Splatnost** a **Měnu**.
5. V části **Položky** klikněte na **+ Přidat položku** a vyplňte popis, množství, jednotku,
   cenu a sazbu DPH. Položku lze také vložit tlačítkem **Vložit z ceníku**.
6. Zvolte **Způsob úhrady**.
7. Zkontrolujte sumář vpravo (mezisoučet, sleva, DPH, **K úhradě**).
8. Klikněte na **Vytvořit** (u úpravy konceptu na **Uložit**). Faktura se uloží jako koncept.
   Uložit lze kdykoli i zkratkou Ctrl+S (macOS Cmd+S).
9. V detailu faktury klikněte na **Vystavit**. Faktura dostane číslo a vygeneruje se PDF.
   K dokladu se zapíše, kdo ho vystavil. Detail faktury ukazuje jméno v řádku **Vystavil**;
   u dokladů vystavených automaticky (pravidelná fakturace) řádek chybí.
   Na PDF se tiskne jen se zapnutou volbou **Tisknout na faktuře, kdo ji vystavil**
   (`Nastavení`, záložka **Fakturace**, viz [§ 16.10.4](16_Faktura_PDF.md#16104-pdf-struktura)).
10. Klikněte na **Odeslat klientovi**. Odeslání e-mailem je samostatný krok po vystavení.

Koncept lze uložit i bez položek; fakturu bez alespoň jedné položky nelze **vystavit**.

**Jak poznáte, že je hotovo:** v seznamu `Prodej → Vydané faktury` má faktura stav
**Vystaveno**, po odeslání **Odesláno**.

> [!WARNING]
> Vystavení nelze vrátit zpět. Opravit lze jen stornem nebo dobropisem (viz
> [§ 15.7](#157-krok-za-krokem-opravit-chybnou-fakturu-storno-nebo-dobropis)). Upravujte proto
> jen koncepty.

> [!TIP]
> PDF konceptu (**Zobrazit PDF** v nabídce dalších akcí) má přes celou stranu vodoznak
> „NÁHLED“, takže si ho klient nespletete s vystavenou fakturou.

### 15.3.1 Fakturovat s cenami včetně DPH

1. V hlavičce zapněte volbu **Ceny zadávám včetně DPH**.
2. U položek zadávejte cenu do sloupce **Cena/j s DPH**.

**Jak poznáte, že je hotovo:** celková částka sedí na haléř. Výklad výpočtu je v
[§ 15.9.2](#1592-hlavicka).

### 15.3.2 Zaplacená hotově: vyrovnat v pokladně

1. V poli **Způsob úhrady** zvolte **Hotově**.
2. V poli **Pokladna** vyberte korunovou pokladnu (výchozí **Nepoužít pokladnu** nechá
   fakturu jen vytisknout s poznámkou).
3. Fakturu vystavte.

**Jak poznáte, že je hotovo:** aplikace ohlásí „Pokladní doklad {číslo} byl vystaven a
zaúčtován.“ a faktura je uhrazená. Pravidla jsou v [§ 15.9.2](#1592-hlavicka).

### 15.3.3 Účtenka z telefonu

1. Na telefonu klepněte ve spodní liště na **Prodej** a zvolte dlaždici **Účtenka**.
   Na počítači otevřete adresu `/invoices/new?simplified=1`.
2. Editor předvyplní úhradu **Hotově** a výchozí korunovou pokladnu. U plátce DPH
   předvyplní také **Zjednodušený daňový doklad** a ceny včetně DPH. Při běžném
   tuzemském prodeji koncovému zákazníkovi můžete nechat odběratele prázdného.
3. Doplňte položky a doklad vystavte.

Nad formulářem je řádek **Účtenka**. U plátce DPH zobrazuje limit 10 000 Kč včetně DPH.
Tlačítkem **Vystavit jako fakturu** volbu zrušíte a pokračujete běžnou fakturou.
Pravidla zjednodušeného daňového dokladu jsou v [§ 15.9.2](#1592-hlavicka).

**Jak poznáte, že je hotovo:** PDF má u plátce titulek **Zjednodušený daňový doklad**
a u neplátce **Faktura**. Při zvolené pokladně je doklad rovnou uhrazený.

## 15.4 Krok za krokem: zálohová faktura a daňový doklad k ní

1. Vytvořte fakturu s typem **Zálohová faktura (proforma)** a vystavte ji. Dostane číslo s
   předponou `9` a nemá DUZP.
2. Až klient zaplatí (banka spáruje platbu, nebo fakturu ručně označíte jako zaplacenou),
   otevřete detail zálohové faktury.
3. Klikněte na **Vystavit fakturu k záloze** a potvrďte.
4. Vznikne daňový doklad typu faktura s automatickým odečtem zaplacené zálohy (záporná
   položka „Odpočet zálohy“ s číslem zálohové faktury).

**Jak poznáte, že je hotovo:** na obou dokladech je křížový odkaz, na daňovém dokladu je
odečet zálohy v sumáři.

**Zálohy placené na číslo zákazníka** (platba přijde bez zálohové faktury, variabilní symbol je
číslo zákazníka) vystavíte hromadně z bankovního výpisu akcí **Vystavit zálohy z plateb**: ke
každé platbě vznikne zálohová faktura odběratele, platba se s ní spáruje a plátci DPH se vystaví
daňový doklad k přijaté platbě. Postup je v [§ 29.4.1](29_Banka.md#2941-zalohy-z-plateb-s-cislem-zakaznika).

### 15.4.1 Spárovat už existující zálohu a konečnou fakturu (záloha bez DDKP)

Ruční spárování je jen pro zálohu, ke které **není** vystavený daňový doklad k přijaté platbě
(DDKP), typicky u neplátce DPH, v přenesené daňové povinnosti nebo když záloha a plnění
proběhly týž den. Spárování odečte úhradu zálohy jen v hlavičce faktury (**Uhrazeno zálohou**),
základ ani DPH faktury nemění. Má-li záloha DDKP, postupujte podle
[§ 15.4.3](#1543-konecna-faktura-k-zaloze-s-danovym-dokladem-jak-nezdvojit-dph).

Pokud už máte v systému oba doklady samostatně (typicky po importu), spárujete je z
kterékoli strany:

1. V detailu konečné faktury bez vazby klikněte na **Spárovat se zálohou** a vyberte zálohovou
   fakturu téhož odběratele. V detailu zálohové faktury klikněte na **Spárovat s daňovým
   dokladem** a vyberte konečnou fakturu.
2. Propojení zrušíte tlačítkem **Zrušit propojení**. Úhradu zálohy odečtenou v hlavičce faktury
   zrušení propojení nevrací: faktura dál ukazuje **K úhradě** 0 Kč. Pokud propojení vzniklo
   omylem, opravte fakturu podle
   [§ 15.4.3](#1543-konecna-faktura-k-zaloze-s-danovym-dokladem-jak-nezdvojit-dph).

**Jak poznáte, že je hotovo:** zobrazí se zpráva „Záloha propojena.“ Tlačítko se nabídne jen
tehdy, když u daného odběratele existuje vhodný nespárovaný protějšek. Záloha s navázaným DDKP
se mezi kandidáty nenabízí a spárování odmítne, protože by se DPH ze zálohy přiznala dvakrát.

### 15.4.2 Čerpat zálohy na faktuře (víc záloh i postupně po milnících)

Konečná faktura může odečíst libovolný počet zaplacených záloh téhož odběratele a měny,
každou zvlášť zadanou částkou. Jednu zálohu zase může čerpat víc faktur postupně, typicky
smlouva o dílo: klient zaplatí při podpisu zálohu 30 % z ceny díla a každá faktura za milník
odečte 30 % své ceny, dokud se záloha nevyčerpá. Čerpat lze jen zálohu, která je zaplacená
a má vystavený daňový doklad k přijaté platbě.

1. Založte běžnou fakturu s položkami plnění v plné ceně a uložte ji jako koncept.
2. V detailu konceptu klikněte na **Odečíst zálohu**. Okno ukazuje **Plnění faktury** a jakou
   část ještě nekryjí odečtené zálohy. Má dvě záložky: **Celé zálohy** odečte vybrané zálohy
   celé (viz [Vyúčtování s přeplatkem](#vyuctovani-s-preplatkem-rocni-vyuctovani-zaloh)),
   **Část zálohy** odečte z jedné zálohy zadanou částku. Najde-li MyÚčto zálohy podle
   variabilního symbolu ([§ 15.4.3](#1543-konecna-faktura-k-zaloze-s-danovym-dokladem-jak-nezdvojit-dph)),
   otevře se záložka **Celé zálohy** s nimi předvybranými, jinak záložka **Část zálohy**.
3. Na záložce **Část zálohy** vyberte zálohovou fakturu. U každé zálohy vidíte čísla jejích daňových dokladů, kolik
   z ní ještě zbývá a kolik z ní faktura už čerpá. Zálohu, kterou už čerpá jiná konečná faktura
   v saldokontu (převod z účetního programu nebo **Vyrovnat**), okno ukáže s upozorněním a odečíst
   ji nejde, odpočet by ji čerpal podruhé. Zbytek takové zálohy vyrovnejte v saldokontu.
4. Zadejte částku a zvolte, jak ji zadáváte: **s DPH**, **bez DPH**, nebo **% z plnění
   faktury** (u procenta okno ukáže odpovídající částku s DPH). Výchozí částka je zbytek
   zálohy, nejvýš ta část plnění, kterou ještě nekryjí jiné zálohy.
5. Klikněte na **Odečíst**. Na faktuře přibudou záporné položky „Odpočet zálohy“ s číslem
   zálohové faktury a jejího daňového dokladu, po sazbách DPH v poměru daňového dokladu.
6. Okno zůstane otevřené: další zálohu přidáte stejně. Seznam **Čerpání na faktuře** ukazuje
   odečtené zálohy, u každé je tlačítko **Odebrat**. Vybráním zálohy, kterou faktura už čerpá,
   čerpání upravíte (**Upravit čerpání**).
7. Okno zavřete, fakturu zkontrolujte a vystavte.

Faktura, která zálohu vyčerpá, odečte přesný zbytek základu i daně, takže součet odpočtů
všech faktur sedí na daňový doklad k platbě. Víc, než ze zálohy zbývá, odečíst nejde. Odpočty
záloh smí převýšit plnění faktury, jen když faktura čerpá **každou zálohu celou** (celý její
zbytek). Vyúčtování pak skončí přeplatkem, viz níže. Kdyby odpočty převýšily plnění a některá
záloha byla čerpaná jen zčásti, nebylo by jasné, ze které zálohy přeplatek pochází, a MyÚčto
čerpání odmítne s hláškou „Odpočty záloh … by převýšily plnění faktury“. Odečtěte zálohy celé
(okno nabídne tlačítko **Odečíst zálohy celé**), nebo jen do výše plnění. Odpočty všech záloh
odeberete tlačítkem **Odebrat čerpání záloh** v nabídce akcí.

#### Vyúčtování s přeplatkem (roční vyúčtování záloh)

Typický případ je roční vyúčtování dodávky plynu nebo tepla: odběratel platí měsíční zálohy,
ke každé platbě vznikne daňový doklad a na konci roku vyúčtovací faktura odečte všech dvanáct
záloh. Spotřeboval-li odběratel méně, než zaplatil, končí faktura **přeplatkem**, který mu
vrátíte.

Vyúčtování s přeplatkem musí mít firma povolené volbou **Povolit vyúčtování s částkou
k vyplacení** (`Nastavení`, záložka **Fakturace**, viz
[Vyúčtování s částkou k vyplacení](#vyuctovani-s-castkou-k-vyplaceni)). Bez ní okno přeplatek
ukáže předem, odečtení nepustí a nabídne odkaz do nastavení (uživateli bez práva měnit nastavení
firmy poradí obrátit se na správce). Do výše plnění odečíst zálohy jde i bez volby.

1. Založte koncept vyúčtovací faktury s položkami skutečné dodávky za celé období.
2. Klikněte na **Odečíst zálohu**, na záložce **Celé zálohy** zkontrolujte předvybrané zálohy,
   případně klikněte na **Odečíst všechny zbývající zálohy**.
3. Souhrn pod seznamem ukazuje plnění, odpočty záloh a výsledek. Převýší-li odpočty plnění,
   ukáže **Vyúčtování skončí přeplatkem X Kč**.
4. Klikněte na **Odečíst vybrané zálohy** a fakturu vystavte. Totéž jde i na vystavené faktuře,
   která se pak přeúčtuje.

**Příklad (smyšlená čísla):** dvanáct měsíčních záloh po 1 000 Kč, každý daňový doklad k platbě
má základ 826,45 Kč a DPH 21 % 173,55 Kč. Skutečná dodávka za rok je 8 509,50 Kč bez DPH,
DPH 1 787,00 Kč, celkem 10 296,50 Kč.

<!-- cols: 46 18 18 18 -->
| | Základ | DPH | Celkem |
|---|---:|---:|---:|
| Plnění (dodávka za rok) | 8 509,50 | 1 787,00 | 10 296,50 |
| Odpočet 12 záloh podle daňových dokladů | -9 917,40 | -2 082,60 | -12 000,00 |
| **Vyúčtovací faktura** | **-1 407,90** | **-295,60** | **-1 703,50** |

- Faktura je **dokladem k vrácení**: PDF místo „K úhradě“ tiskne **K vrácení 1 703,50 Kč**
  a při vystavení se neoznačí jako uhrazená.
- Zaúčtování: výnos (602) 8 509,50 Kč, MD 324 / D 311 9 917,40 Kč (zúčtování přijatých záloh),
  DPH 343 za měsíc faktury -295,60 Kč (DPH dodávky minus DPH z daňových dokladů k platbám).
  Účet 324 je po vyúčtování nulový a na 311 zůstane přeplatek -1 703,50 Kč, dokud ho nevrátíte.
- Přiznání k DPH a kontrolní hlášení vykážou za měsíc vyúčtování záporný rozdíl základu
  a daně po sazbách (v KH oddíl A.4 nebo A.5 podle odběratele a částky).
- Vrácení: odchozí platba s VS faktury se z bankovního výpisu spáruje s fakturou a zaúčtuje
  MD 311 / D 221, tím je přeplatek vyrovnaný. Vrácení můžete zadat i akcí **Vrátit peníze**
  nebo platebním příkazem.
- Platila-li faktura už dřív i skutečnou platbou, vrací se přeplatek záloh i tato platba:
  faktura zůstane otevřená, dokud odchozí platby nevyrovnají celou částku.

> [!NOTE]
> Zálohu bez daňového dokladu k přijaté platbě takto čerpat nejde: daň z ní nebyla přiznaná,
> takže by ji odpočet snížil, aniž by ji kdo přiznal. Takovou zálohu vyúčtujte tlačítkem
> **Vystavit fakturu k záloze** v detailu zálohové faktury (úhrada zálohy se odečte mimo daň),
> nebo v saldokontu. Fakturu s odečtenou úhradou zálohy bez daňového dokladu nejde kombinovat
> s čerpáním dalších záloh.

> [!IMPORTANT]
> Ve firmě s podvojným účetnictvím musí mít čerpaná záloha úhradu zaúčtovanou bankou nebo
> pokladnou, nebo musí být převzatá z počátečních stavů (viz
> [Záloha přijatá před otevřením knih](#zaloha-prijata-pred-otevrenim-knih)). Záloha jen s ruční
> úhradou se čerpat nedá: okno **Odečíst zálohu** ji ukáže zašedlou s důvodem a vybrat ji nejde. Konečnou fakturu by jinak nešlo zaúčtovat. Totéž platí pro **Vystavit fakturu
> k záloze** u zálohy s daňovým dokladem k platbě: zaúčtovaná nebo převzatá úhrada musí
> pokrýt vše, co faktura odečte.

**Jak poznáte, že je hotovo:** faktura čerpající jednu zálohu má odkaz na zálohovou fakturu,
faktura čerpající víc záloh má pruh **Faktura čerpá zálohy** s odkazy na všechny. V položkách
je odpočet každé zálohy. Při zaúčtování faktura zúčtuje z každé zálohy (MD 324 / D 311) jen
základ, který z ní sama odečetla, a zbytek zálohy zůstává na 324 pro další faktury. Kontrolní
hlášení i přiznání k DPH vykáží rozdíl plnění a odpočtů po sazbách.

### 15.4.3 Konečná faktura k záloze s daňovým dokladem: jak nezdvojit DPH

Plátce DPH přizná daň ze zálohy už v daňovém dokladu k přijaté platbě (DDKP, § 28 odst. 2
ZDPH) v měsíci platby. Konečná faktura pak musí tutéž úplatu odečíst **odpočtovým řádkem
se základem a DPH z DDKP** (§ 37a). V přiznání za měsíc konečné faktury tak zůstane jen rozdíl
mezi DPH plnění a DPH z DDKP. Konečná faktura, která zálohu odečte jen v hlavičce
(**Uhrazeno zálohou**, K úhradě 0 Kč) a v položkách nese plnou DPH, přizná daň ze zálohy podruhé.

#### Podle čeho MyÚčto páruje

MyÚčto nezakládá vazbu zálohy, DDKP a konečné faktury samo podle variabilního symbolu, čísla
dokladu ani částky. Variabilní symbol slouží jen k návrhu záloh v okně **Odečíst zálohu** (viz
[Návrh záloh podle variabilního symbolu](#navrh-zaloh-podle-variabilniho-symbolu)). Rozhoduje
**vazba mezi doklady**, kterou založí akce v aplikaci nebo převod dat:

| Krok | Jak vznikne vazba | Co se při tom kontroluje |
|---|---|---|
| Platba zálohové faktury | Banka nebo pokladna spáruje platbu se zálohou podle variabilního symbolu a částky (stejně jako u každé faktury) | odběratel se nekontroluje, jen platba |
| DDKP k platbě | Podle volby firmy **Po úhradě zálohové faktury vystavit** vznikne koncept DDKP, nebo ho vystavíte v boxu **Platby** zálohy. DDKP nese vazbu na zálohu i na platbu | plátcovství DPH k datu platby, ne přenesená daňová povinnost |
| Konečná faktura z detailu zálohy | **Vystavit fakturu k záloze** zkopíruje položky zálohy a za každý DDKP a sazbu přidá odpočtový řádek. Úhradu zálohy bez DDKP odečte v hlavičce | DDKP se hledá jen přes vazbu na zálohu nebo na její platbu |
| Konečná faktura založená jinak | **Odečíst zálohu** na konceptu i na vystavené faktuře přidá odpočtové řádky podle DDKP vybrané zálohy. Zálohy se shodným variabilním symbolem nabídne předvybrané ([Návrh záloh podle variabilního symbolu](#navrh-zaloh-podle-variabilniho-symbolu)). Vystavená faktura se přeúčtuje | stejný odběratel a měna, záloha vystavená a zaplacená, s DDKP navázaným na zálohu; u vystavené faktury nepodané období a právo upravit vystavenou fakturu i zaúčtovat |
| Ruční spárování | **Spárovat se zálohou** jen uloží vazbu a odečte úhradu v hlavičce ([§ 15.4.1](#1541-sparovat-uz-existujici-zalohu-a-konecnou-fakturu-zaloha-bez-ddkp)). **Zrušit propojení** odečtenou úhradu zase vrátí a faktura přestane být uhrazená zálohou | stejný odběratel a měna; zálohu s navázaným DDKP odmítne |
| AI import vydané faktury z PDF | Žádná. Vznikne koncept s položkami z dokladu v plné výši, odpočet zálohy z PDF se nepřebírá | koncept z ISDOC, který zálohu odečítá, dostane upozornění **Koncept zkontrolujte před vystavením** |
| Převod z POHODY | Konečná faktura převezme odpočet zálohy z POHODY a vazbu na zálohu. DDKP (interní doklad) dostane vazbu na zálohu podle vazby v exportu, nebo podle čísla zálohy v textu dokladu, sedí-li odběratel i částka | DDKP bez vazby na zálohu nevidí **Odečíst zálohu** ani kontrola ručního spárování |

Stejný variabilní symbol zálohy a konečné faktury vazbu sám nezaloží. Rozhoduje, zda je
DDKP navázaný na zálohu: v detailu DDKP je odkaz na zálohovou fakturu, v detailu zálohy
odkaz na její DDKP.

#### Návrh záloh podle variabilního symbolu

Variabilní symbol slouží v okně **Odečíst zálohu** jen jako **návrh**, odečtení vždy potvrzujete:

| Co MyÚčto porovná | Kdy zálohu navrhne |
|---|---|
| VS platby zálohy (jinak číslo zálohy) a VS platby konečné faktury (jinak její číslo) | shodují se (porovnávají se jen číslice bez úvodních nul) |
| Odběratel a měna | stejné jako na konečné faktuře; zálohy jiného odběratele se nenabízejí |
| Datum vystavení zálohy | nejpozději DUZP konečné faktury (záloha vystavená později patří do dalšího období) |
| Úhrada zálohy | v podvojném účetnictví zaúčtovaná bankou nebo pokladnou, nebo převzatá z počátečních stavů |
| Zbytek zálohy | záloha ještě není vyčerpaná |

Zálohy se shodným VS mají v okně štítek **shoda VS** a řadí se nahoru. Má-li faktura už
v hlavičce **Zaplaceno zálohou** přesně součet navržených záloh, okno nabídne hlavičkovou
zálohu nahradit odpočty. Jsou-li zálohy se stejným VS na kartě **jiného odběratele** (typicky
zdvojená karta zákazníka), okno na ně upozorní s odkazem na kartu odběratele. Z této faktury je
odečíst nejde: opravte odběratele na záloze, nebo je odečtěte na faktuře správného odběratele.

**Hromadně pro víc faktur:** v `Prodej → Faktury` označte faktury a v liště hromadných akcí
(pod **Další**) zvolte **Odečíst zálohy podle VS**. Okno nejdřív ukáže náhled po fakturách:
které zálohy se odečtou celé, kolik bude k úhradě, nebo kolik k vrácení, a u přeskočených
faktur důvod (bez VS, bez shodné zálohy, nezaúčtovaná úhrada zálohy, zálohy už odečtené,
nesouhlasící hlavičková záloha, přeplatek bez povoleného vyúčtování k vyplacení, uzavřené
období) s odkazem na fakturu. Velký výběr se zpracuje postupně po 50 fakturách, okno ukazuje průběh. Po potvrzení se každá
faktura změní samostatně: chyba u jedné nezastaví ostatní a výsledek ukáže stav u každé faktury.
Vystavené faktury se přeúčtují, platí pro ně stejné podmínky jako pro **Odečíst zálohu**.

#### Doporučený postup

**A. Konečnou fakturu vystavujete v MyÚčtu (doporučeno).**

1. Vystavte zálohovou fakturu. Po zaplacení vznikne DDKP (nebo ho vystavte v boxu **Platby**)
   a vystavte ho nejpozději do 15 dnů od platby.
2. Po dodání otevřete detail zálohy a klikněte na **Vystavit fakturu k záloze**. Doplňte
   případné další položky, zkontrolujte DUZP a fakturu vystavte.
3. Fakturuje-li jedna konečná faktura víc záloh nebo jen část zálohy, založte fakturu jako
   koncept a použijte **Odečíst zálohu** ([§ 15.4.2](#1542-cerpat-zalohy-na-fakture-vic-zaloh-i-postupne-po-milnicich)).

**B. Záloha a DDKP převzaté z POHODY nebo z jiného programu.**

**Navázání převzatého daňového dokladu na zálohu**

1. Otevřete vystavený DDKP. Pokud chybí odkaz na zálohovou fakturu, klikněte na **Navázat na
   zálohu** a vyberte příslušnou zálohu. Z detailu zálohy můžete stejnou vazbu založit tlačítkem
   **Navázat daňový doklad**.
2. Vyberte doklad téhož odběratele ve stejné měně. Součet navázaných dokladů se musí vejít do
   částky zálohy s tolerancí na zaokrouhlení do 1 Kč, v cizí měně do 0,01. Pokud má záloha
   jedinou volnou platbu se shodnou částkou, MyÚčto naváže doklad i na ni.
3. V detailu zálohy zkontrolujte seznam navázaných DDKP. Konečnou fakturu vystavte podle
   postupu A. Tlačítko **Zrušit vazbu** v detailu DDKP můžete použít, dokud zálohu nečerpá konečná faktura.

**C. Konečnou fakturu vystavujete jinde a do MyÚčta ji jen nahráváte (PDF, ISDOC).**

1. Nahrajte doklad v `Prodej → AI import` ([§ 25.6](25_AI_extrakce.md#256-krok-za-krokem-importovat-vydane-faktury-z-pdf)).
   Vznikne **koncept** s položkami v plné výši.
2. Otevřete koncept a klikněte na **Odečíst zálohu**. Vyberte zálohu, ponechte výchozí částku
   (zbytek zálohy) a klikněte na **Odečíst**.
3. Zkontrolujte, že odpočet odpovídá odpočtu zálohy na původním dokladu, a fakturu vystavte.
   Číslo dokladu ponechte z původního dokladu.
4. **Spárovat se zálohou** u konečné faktury k záloze s DDKP nepoužívejte.

#### Jak poznáte, že odpočet proběhl správně

- **Detail konečné faktury:** v položkách je záporný řádek „Odpočet zálohy …, daňový doklad …“
  se základem a DPH z DDKP. Sumář ukazuje DPH jen z rozdílu (u plně zálohované faktury
  0 Kč, případně haléře ze zaokrouhlení) a **K úhradě** 0 Kč. Faktura odkazuje na zálohovou
  fakturu.
- **Přiznání k DPH a Kniha DPH:** daň ze zálohy je v měsíci platby (DDKP), v měsíci konečné
  faktury jen rozdíl. V Knize DPH má konečná faktura základ a daň po odečtení DDKP.
- **Kontrolní hlášení:** DDKP je v oddílu A.4 (nad 10 000 Kč) nebo A.5 v měsíci platby.
  Konečná faktura plně krytá zálohou se v A.4 neobjeví, protože její základ i daň jsou nulové.
  Když je v A.4 nebo A.5 DDKP i konečná faktura se stejným základem a daní, DPH je zdvojená.
- **Účetní deník:** konečná faktura účtuje výnos a zúčtování zálohy MD 324 / D 311 jen
  ve výši základu, DPH na 343 neúčtuje.

#### Oprava konečné faktury, která DPH ze zálohy zdvojila

Konečná faktura spárovaná se zálohou jen v hlavičce, nebo bez vazby s plnou DPH, se opravuje
v období, které ještě není podané:

1. Ověřte, že DDKP je navázaný na zálohu. Chybějící vazbu doplňte podle postupu B.
2. V detailu vystavené konečné faktury klikněte na **Odečíst zálohu**, vyberte zálohu,
   ponechte výchozí částku a klikněte na **Odečíst**. Odpočet zálohy v hlavičce téže zálohy
   se nahradí odpočtovými řádky, stav úhrady se srovná a zápis v deníku se přeúčtuje.
   Číslo faktury i DUZP zůstávají.
3. Zkontrolujte fakturu podle předchozího odstavce.

Je-li období podané, chybnou konečnou fakturu neměňte. Rozdíl opravte dodatečným přiznáním
a následným KH podle pokynů účetní.

## 15.5 Krok za krokem: výkaz víceprací a materiálu

Fakturujete-li za hodiny, můžete ke každé hodinové položce přidat výkaz, který se vytiskne
na 2. stranu PDF.

![Výkaz víceprací](img/09_vykaz_vicepraci.webp)

1. V editoru klikněte u položky na ikonu **Přidat výkaz práce**.
2. Pojmenujte výkaz a klikněte na **Přidat řádek**. Vyplňte **Datum**, **Popis**, **Hodiny**
   (zápis `1:20` nebo `1,5`) a **Sazbu**.
3. Zvolte sazbu DPH výkazu.
4. Klikněte na **Přenést do faktury**. Součet práce se přenese jako jedna položka
   `1 ks × celková cena práce`.
5. Potřebujete-li i materiál, rozbalte sekci **Výkaz materiálu** tlačítkem **Přidat výkaz
   materiálu**, klikněte na **Přidat materiál** a vyplňte popis, množství, jednotku (MJ) a cenu.
6. Fakturu uložte.

**Jak poznáte, že je hotovo:** faktura má položku „Práce“ (případně i „Materiál“) a na 2.
straně PDF je rozpis. Zapomenete-li výkaz přenést, aplikace vás před uložením upozorní.

Výkaz smažete ikonou odpojení u položky nebo tlačítkem **Smazat výkaz**. Položka faktury
zůstane, ale ztratí detailní rozpis. Podrobnosti a pravidla zadávání viz
[§ 15.9.6](#1596-vykaz-vicepraci) a [§ 15.9.10](#15910-vykaz-materialu).

## 15.6 Krok za krokem: nechat výkaz schválit zákazníkem

Funguje, má-li zakázka zapnutou volbu **Vyžaduje schválení výkazu práce zákazníkem**
(viz [§ 19.5](19_Zakazky.md#195-krok-za-krokem-schvalovani-vykazu-zakaznikem)).

1. Vytvořte koncept faktury s výkazem víceprací na takové zakázce.
2. V detailu faktury klikněte na **Odeslat ke schválení** a potvrďte. Zákazníkovi přijde
   e-mail s tlačítkem **Schválit vícepráce** a PDF výkazu.
3. Počkejte na rozhodnutí. Do té doby je tlačítko **Vystavit** zablokované s nápovědou
   „Faktura nepůjde vystavit, dokud zákazník neschválí výkaz.“
4. Po schválení se faktura **automaticky vystaví a odešle**.
5. Po zamítnutí zůstane koncept. Výkaz upravte a pošlete ke schválení znovu.

**Jak poznáte, že je hotovo:** v detailu faktury je u stavu schválení hodnota **Schválen**
a faktura je vystavená a odeslaná.

> [!TIP]
> Vzhled e-mailu si vyzkoušíte tlačítkem **Test schválení** (v nabídce dalších akcí). E-mail
> přijde na adresu aktuálního dodavatele, odkaz v něm nic nedělá.

Schválení mimo systém (telefonem) zapíše správce, viz [§ 15.9.7](#1597-schvalovani-vykazu-zakaznikem).

## 15.7 Krok za krokem: opravit chybnou fakturu (storno nebo dobropis)

1. Je-li to **koncept**, otevřete ho a upravte, nebo ho smažte tlačítkem **Smazat**.
2. Je-li fakturu potřeba stornovat, otevřete její detail a klikněte na **Storno / dobropis**.
3. Zvolte, zda jde o interní storno (klientovi se nic neposílá), nebo o dobropis (opravný
   daňový doklad, který klientovi pošlete). Dobropis k zjednodušenému dokladu drobného
   zákazníka vznikne rovnou jako zjednodušený opravný daňový doklad (§ 45 odst. 2 ZDPH, viz
   [§ 18.3.1](18_Klienti.md#1831-drobny-zakaznik-bez-adresy)).
4. Zrušit omylem provedené storno lze tlačítkem **Zrušit storno**.

**Jak poznáte, že je hotovo:** původní faktura má stav **Storno**, případně vznikl dobropis
se zápornými položkami.

Rozdíl mezi stornem a dobropisem a zaúčtování dobropisu viz [§ 15.9.9](#1599-storno-vs-dobropis).

## 15.8 Když něco nejde

<!-- cols: 32 34 34 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| „Faktura musí mít aspoň jednu položku.“ | Vystavit nelze doklad bez položek; textové řádky se mezi položky nepočítají. Koncept bez položek uložit lze | Před vystavením přidejte položku tlačítkem **+ Přidat položku** |
| „Pro tento doklad musí být částka k úhradě kladná.“ | Zkontrolujte slevy a zálohy. Zálohová faktura musí mít kladnou částku. U běžné faktury lze [potvrdit nulovou částku](#nulova-faktura). |
| „Pozastávka musí být menší než částka k úhradě dokladu.“ | Po změně položek nebo odečtu zálohy je pozastávka stejně velká nebo větší než K úhradě | Snižte pozastávku nebo ji odeberte v **Dalším nastavení dokladu** ([§ 15.9.4](#1594-sumar-vpravo)) |
| Upomínka: „Zbývá uhradit jen pozastávka, která ještě není splatná.“ | Část k úhradě nyní je uhrazená a pozastávka ještě není splatná nebo nemá datum | Po předání díla nastavte v detailu faktury splatnost pozastávky; upomínat jde až po ní |
| Chyba „Číslo už existuje…“ | Ručně zadané číslo už je u jiné faktury téhož dodavatele | Číslo změňte, nebo pole nechte prázdné |
| Tlačítko **Vystavit** je zablokované | Zakázka vyžaduje schválení výkazu zákazníkem | Pošlete výkaz ke schválení ([§ 15.6](#156-krok-za-krokem-nechat-vykaz-schvalit-zakaznikem)) |
| „Nemáte založenou žádnou korunovou pokladnu - doklad zůstane neuhrazený.“ | Pod volbou **Hotově** není žádná korunová pokladna | Založte korunovou pokladnu, nebo úhradu vyřešte jinde |
| „Pokladní doklad se nepodařilo vystavit - doklad je uložený, ale zůstává neuhrazený.“ | Pokladní doklad nemohl vzniknout (zavřené období, smazaná pokladna) | Úhradu dořešte ručně v Pokladně |
| „Fakturu nelze stornovat - nejdřív vyřešte pokladní doklad, kterým byla hotově inkasována (…)“ | Pokladní doklad nejde zrušit (třeba kvůli uzavřenému období) | Vyřešte pokladní doklad v Pokladně a storno zopakujte |
| „Tento odkaz byl již použit nebo není platný“ | Schvalovací odkaz je jednorázový | Pošlete výkaz ke schválení znovu |
| DPH ze zálohy je v přiznání a KH dvakrát (DDKP i konečná faktura se stejným základem a daní) | Konečná faktura odečetla zálohu jen v hlavičce (**Spárovat se zálohou**, AI import) a nese plnou DPH | Opravte fakturu podle [§ 15.4.3](#1543-konecna-faktura-k-zaloze-s-danovym-dokladem-jak-nezdvojit-dph) |
| **Spárovat se zálohou** hlásí, že k záloze existují daňové doklady k přijaté platbě | Ruční spárování by DPH ze zálohy zdvojilo | Na konceptu i vystavené faktuře použijte **Odečíst zálohu**, nebo vystavte fakturu z detailu zálohy |
| „Vyúčtování by skončilo přeplatkem … firma ale nemá zapnuté Povolit vyúčtování s částkou k vyplacení“ | Odečtené zálohy převyšují plnění a firma nepovoluje doklady k vyplacení | Zapněte volbu v `Nastavení`, záložce **Fakturace**, nebo odečtěte zálohy nejvýš do výše plnění, viz [Vyúčtování s přeplatkem](#vyuctovani-s-preplatkem-rocni-vyuctovani-zaloh) |
| „Odpočty záloh (… s DPH) by převýšily plnění faktury“ | Faktura odečítá víc, než je plnění, a aspoň jednu zálohu čerpá jen zčásti | V okně **Odečíst zálohu** použijte záložku **Celé zálohy** (nebo tlačítko **Odečíst zálohy celé** u chyby), nebo snižte čerpání do výše plnění, viz [Vyúčtování s přeplatkem](#vyuctovani-s-preplatkem-rocni-vyuctovani-zaloh) |
| **Odečíst zálohu** zálohu nenabízí | Záloha nemá vystavený DDKP navázaný na zálohu, není zaplacená nebo má jiného odběratele či měnu | V detailu zálohy zkontrolujte platbu a DDKP, postup B v [§ 15.4.3](#1543-konecna-faktura-k-zaloze-s-danovym-dokladem-jak-nezdvojit-dph) |
| Uložení faktury s prodejem majetku skončí chybou | Karta majetku už byla prodána jiným dokladem, nebo je vyřazená | Vyberte jinou kartu, viz [§ 15.9.3](#1593-polozky) |
| Doklad zálohy nelze automaticky zaúčtovat | Vyúčtovací faktura neodečítá zálohu podle daňového dokladu k platbě, faktury dohromady odečítají víc, než ze zálohy bylo, chybí zaúčtovaná úhrada zálohy, nebo je k proformě bez daňového dokladu víc vyúčtovacích faktur | Opravte odpočet ([§ 15.4.2](#1542-cerpat-zalohy-na-fakture-vic-zaloh-i-postupne-po-milnicich)), zaúčtujte úhradu zálohy, nebo dořešte ručním zápisem, viz [§ 15.9.8](#1598-zalohova-faktura-a-danovy-doklad) |
| Pole data se neuloží | Neplatné datum (např. `31. 2.`) | Opravte datum |
| „Odběratel … je veden jako drobný zákazník bez adresy. Lze mu vystavit jen zjednodušený daňový doklad…“ | Klient je drobný zákazník a doklad není zjednodušená faktura | Zaškrtněte **Zjednodušený daňový doklad**, nebo doplňte na kartě klienta adresu a volbu **Drobný zákazník** vypněte |
| „…zjednodušený daňový doklad lze vystavit jen do 10 000 Kč včetně daně…“ u drobného zákazníka | Doklad přesahuje limit § 30 ZDPH | Doplňte na kartě klienta adresu a vystavte běžnou fakturu, nebo prodej snižte |
| „…Dobropis mu lze vystavit jen jako zjednodušený opravný daňový doklad k vystavenému zjednodušenému daňovému dokladu téhož odběratele…“ | Dobropis drobnému zákazníkovi nemá vazbu na jeho vystavený zjednodušený doklad (§ 45 odst. 2 ZDPH) | Založte dobropis tlačítkem **Storno / dobropis** v detailu původního dokladu, nebo doplňte na kartě klienta adresu a volbu **Drobný zákazník** vypněte |
| „Dobropis na … by překročil částku faktury …“ | Dobropisy k jedné faktuře by dohromady přesáhly její částku. Zpráva vypíše dříve vystavené dobropisy a kolik jde ještě dobropisovat | Snižte částku dobropisu. Je-li dřívější dobropis vystavený omylem, stornujte ho a dobropis vystavte znovu |
| „Dobropis vrací položku … , která není na faktuře …“ | Řádek dobropisu má skladovou kartu, kterou původní faktura neobsahovala | Odeberte řádek, nebo kartu na řádku nahraďte položkou z původní faktury. Sleva a jiné řádky bez karty jsou v pořádku |
| „Dobropis vrací … položky …, ale na faktuře je …“ | Dobropisy by dohromady vrátily víc kusů karty, než faktura obsahuje. Zpráva uvádí množství na faktuře, už vrácené a kolik jde ještě vrátit | Snižte množství na řádku. Je-li dřívější dobropis vystavený omylem, stornujte ho a dobropis vystavte znovu |

## 15.9 Podrobnosti a pravidla

### 15.9.1 Editor - celkový přehled

Editor je rozdělený na tři bloky:

1. **Hlavička** (vlevo nahoře) - typ, klient, zakázka, data.
2. **Položky** (střed) - řádky faktury.
3. **Sumář a akce** (vpravo nahoře a dole) - částky, sleva, tlačítka.

### 15.9.2 Hlavička

#### Typ dokladu

<!-- cols: 30 46 24 -->
| Typ | Popis | Variabilní symbol |
|---|---|---|
| **Faktura** | Standardní daňový doklad | YYMMNNN - `2605001` |
| **Zálohová (proforma)** | Před DUZP, není daňový doklad. Po zaplacení z ní můžete vytvořit daňový doklad se započtením zálohy | `9` + YYMMNNN - `92605001` |
| **Dobropis (opravný daňový doklad)** | Záporné částky, opravuje původní fakturu | `7` + YYMMNNN - `72605001` |
| **Storno (interní)** | Pouze interní označení, nevystavuje se klientovi | bez předpony |

U konceptu vyberte typ před vystavením. Pokud jste číslo nezadali ručně,
přidělí se při vystavení. Při povolené změně typu už vystaveného dokladu
se při uložení přidělí číslo z cílové řady. Původní číslo lze uvolnit,
jen když je v řadě poslední.

Při přepnutí mezi fakturou a zjednodušeným dokladem v obou směrech se číslo
změní jen tehdy, když má firma pro zjednodušené doklady samostatnou řadu.
Při společné řadě i při opakovaném uložení beze změny zůstává stejné.
Dříve uložené doklady se zpětně nepřečíslují.

Dobropis vztahující se k jiné faktuře nezakládejte ručně přes **Typ dokladu**, ale akcí
**Storno / dobropis** v detailu té faktury.

#### Splátkový a platební kalendář

Kalendář je daňovým dokladem jen s rozpisem plateb na předem stanovené období. Vyberte typ
podle toho, co kalendář rozepisuje:

| Typ | Kdy | DUZP |
|---|---|---|
| **Splátkový kalendář** (§ 31 ZDPH) | Jen nájem. Vyplňte **Nájemní smlouva**, bez ní kalendář nepůjde vystavit | Každá splátka je samostatné dílčí plnění a má vlastní DUZP v rozpisu plateb. Prázdné DUZP znamená den splatnosti splátky |
| **Platební kalendář** (§ 31a ZDPH) | Zálohy placené před plněním, typicky energie | Žádné. Daň vzniká dnem přijetí platby |

Pole DUZP v hlavičce dokladu se u obou typů nezobrazuje. Splátky zadáte v části **Rozpis
plateb** tlačítkem **Přidat splátku** nebo **Rozpustit na 12 měsíců**. Součet základu, DPH
i celkové částky rozpisu musí sedět na doklad, jinak editor zobrazí upozornění a kalendář
nepůjde vystavit. Vystavit nejde ani kalendář v cizí měně, protože kurz se váže ke dni každé
splátky, a splátkový kalendář, jehož DUZP splátky spadá do období s podaným přiznáním
k DPH nebo jehož sazba DPH v den DUZP splátky neplatí.

Starší koncept typu **Platební / splátkový kalendář** vystavit nejde. Otevřete ho a vyberte
jeden z obou typů. Už vystavené doklady tohoto typu zůstávají beze změny.

**Po vystavení** vznikne ke každému řádku rozpisu interní doklad splátky s číslem
`<číslo kalendáře>/01`, `/02` a dál: u nájmu faktura, u záloh zálohová faktura. V seznamu
faktur je poznáte podle štítku **Splátka**, v detailu kalendáře je tabulka **Splátky
kalendáře** s odkazy na ně.

- **Odběrateli se posílá jen kalendář.** Doklad splátky poslat nejde a jeho PDF je PDF kalendáře.
- **Úhrady, párování s bankou a upomínky** běží na dokladech splátek. Kalendář sám úhrady
  nepřijímá. Zaplacený je, až když jsou zaplacené všechny splátky, a jeho uhrazená částka je
  součtem splátek.
- **Úhrada splátky platebního kalendáře** sama založí zaplacený daňový doklad k přijaté platbě
  s číslem `KP-<číslo platby>` a datem povinnosti přiznat daň v den přijetí platby. Odběrateli
  se neposílá, daňovým dokladem je pro něj kalendář.
- **Oprava splátky** se dělá dobropisem přes **Storno / dobropis** v detailu splátky. Doklad
  splátky nejde upravit ani interně stornovat.
- **Storno kalendáře** je jen interní a zruší i všechny neuhrazené splátky. Má-li kalendář
  uhrazenou nebo dobropisovanou splátku, stornovat nejde: nejdřív odeberte úhrady a stornujte
  dobropisy. Zrušit storno kalendáře nejde, vystavte nový.

**Konečné vyúčtování záloh.** Skutečnou dodávku vyúčtujete běžnou fakturou. Zaplacená splátka
platebního kalendáře je záloha s daňovým dokladem k platbě, takže ji odečtete stejně jako
jinou zálohu: akcí **Vystavit fakturu k záloze** v detailu splátky, nebo **Odečíst zálohu**
v detailu konceptu faktury ([§ 15.4.2](#1542-cerpat-zalohy-na-fakture-vic-zaloh-i-postupne-po-milnicich)).
Jedna faktura odečítá vždy jen jednu zálohu.

#### Klient a zakázka

- **Klient** (povinný) se vybírá z nabídky, vyhledávat lze podle jména nebo IČO. Při psaní
  se nabízí také firmy vedené pouze jako dodavatelé. Po vystavení faktury se jim doplní role
  odběratele. Prázdný seznam zůstává jen pro odběratele.
- **ARES / VIES** vedle vybraného klienta porovná jeho kartu s registrem: český klient s IČO
  se hledá v ARES, ostatní podle DIČ ve VIES. Dialog ukáže uložené a registrové hodnoty názvu,
  adresy, země, IČO, DIČ a plátcovství DPH (u českého plátce i spolehlivost), rozdíly zvýrazní.
  Zaškrtnuté rozdíly uloží **Aktualizovat údaje** do karty klienta a editor s nimi dál pracuje.
  Tlačítko vidí jen uživatel s právem upravovat klienty. Bez IČO i DIČ je neaktivní.
  Stejné tlačítko mají přijatá faktura u dodavatele a šablona opakované faktury.
- Pod klientem je řádek **IČO · DIČ · plátce DPH** podle karty. U vystaveného dokladu, který nese jiné IČO nebo DIČ
  než karta, je pod ním upozornění „Na dokladu je DIČ X, karta má Y" (do Knihy DPH a kontrolního hlášení jde údaj
  z dokladu) a tlačítko **Převzít údaje z karty**. Koncept vlastní údaje odběratele nemá, upozornění se u něj
  neukazuje. Viz [§ 41.13.24](41_Vykazy_DPH.md#411324-dic-protistrany-v-kh-doklad-proti-karte).
- **Zakázka** (volitelná): má-li klient zakázky, nabídne se jen jeho vlastní. Po výběru
  zakázky se předvyplní hodinová sazba a splatnost.
- **Popis faktury** (volitelný, nejvýše 255 znaků): krátký popis, za co faktura je, například
  „Dofakturace hodin nad paušál" nebo „Příslušenství k serveru". Hodí se tam, kde se nevyplatí
  zakládat zakázku. V seznamu faktur se zobrazí pod odběratelem místo zakázky a hledá se podle
  něj ([§ 14.11.9](14_Faktury.md#14119-vyhledavani)). Na PDF, do e-mailu ani do ISDOC nejde.
  Kopie faktury, konečná faktura ze zálohy, daňový doklad k platbě i dobropis popis přebírají.
  U vystavené nebo zaúčtované faktury ho změníte v detailu odkazem **Upravit popis** pod
  odběratelem, bez úpravy dokladu.
- **Cenová hladina dokladu** (jen se zapnutým skladem): nahradí pro tento doklad hladinu
  klienta. U uloženého dokladu se editor po změně hladiny nebo výběru klienta s jinou
  hladinou zeptá, jestli přecenit skladové řádky, viz
  [§ 38.11.18.3](38_Eshop.md#3811183-cenova-hladina-na-dokladu).
- **Zjednodušený daňový doklad** (§ 30 ZDPH, jen plátce): klient je u něj nepovinný. S vybraným
  klientem se pod zaškrtávátkem objeví **Netisknout odběratele na dokladu**; klient na dokladu
  zůstane, jen se nevytiskne na PDF ani webové faktuře (ISDOC, i ten vložený do PDF, odběratele
  nese dál). Výchozí hodnotu nastavíte ve
  `Firma → Nastavení` na záložce **Fakturace** (viz [§ 40.9.10](40_Fakturujeme.md#40910-zjednoduseny-danovy-doklad-30-zdph)).
  Tamtéž můžete zapnout **Zjednodušený daňový doklad bez bankovního převodu**. Pokud už máte
  převod vybraný, editor vás na něj upozorní. Koncept můžete uložit. Před vystavením zvolte skutečný
  způsob úhrady, případně vystavte běžnou fakturu s odběratelem.
- **Drobný zákazník bez adresy** (viz [§ 18.3.1](18_Klienti.md#1831-drobny-zakaznik-bez-adresy)): po výběru
  takového klienta editor u plátce rovnou zaškrtne **Zjednodušený daňový doklad** a pod ním
  připomene limit 10 000 Kč včetně DPH. Zrušíte-li zaškrtnutí, změníte typ na zálohovou fakturu
  nebo přesáhne-li doklad limit, editor zobrazí varování a vystavení se odmítne.
  Řešením je doplnit na kartě klienta adresu (pak lze vystavit běžnou fakturu), nebo prodej snížit.
  Dobropis takovému klientovi jde jen jako zjednodušený opravný daňový doklad k jeho vystavenému
  zjednodušenému dokladu (§ 45 odst. 2 ZDPH) a nejvýše do částky, která z původního dokladu
  zbývá. Na PDF má titulek **Zjednodušený opravný daňový doklad**. Dobropis z detailu původního
  dokladu (**Storno / dobropis**) tyto podmínky splní sám.
  Doklad pošlete zákazníkovi e-mailem stejně jako jakoukoli jinou fakturu. Stejné pravidlo platí
  i pro pravidelnou fakturaci, automatické vystavení, rychlou účtenku a API.

> [!WARNING]
> Pokud změníte klienta uprostřed editace, zakázka se vyresetuje (původní patřila jinému
> klientovi).

#### Data

<!-- cols: 30 70 -->
| Pole | Význam |
|---|---|
| Vystaveno | Datum vystavení (výchozí dnes) |
| DUZP | Datum uskutečnění zdanitelného plnění (výchozí shodné s vystavením) |
| Splatnost | Datum splatnosti, automaticky vypočítané z data vystavení a splatnosti zakázky (nebo klienta, nebo systému) |
| Číslo objednávky dodavatele | Volitelná obchodní reference, například `MYU000023`. Je uložená přímo na faktuře i bez zakázky, tiskne se v hlavičce PDF jako „Objednávka“ a lze podle ní párovat platby |
| Datum úhrady | Vyplní se automaticky při zaplacení (přes banku nebo ručně) |

Datumová pole se zadávají ve formátu jazyka aplikace: v češtině `d. m. rrrr` (např. `1. 9. 2026`
nebo zkráceně `1.9.26`), v angličtině `mm/dd/yyyy`. Formát se neřídí jazykem prohlížeče ani
systému. Ikona vpravo v poli otevře kalendář. Neplatné datum (např. `31. 2.`) pole označí
a faktura se neuloží, dokud ho neopravíte. Platí to stejně ve všech agendách, viz [§ 1.1](01_Uvod.md).

Zálohová faktura nemá DUZP, daňový doklad k záloze se vystaví po platbě.

#### Měna a DPH

- **Měna** se předvyplní z klienta (nebo zakázky), lze ji přepsat.
- **Reverse charge**: je-li zatržené, faktura bude bez DPH s textem „Daň přiznává odběratel“.
  Předvyplní se z klienta.

#### Zaokrouhlení úhrady

U faktury a dobropisu lze v poli **Zaokrouhlení** zvolit **Automaticky pro hotovost v Kč**,
**Nezaokrouhlovat**, **Na celé Kč** nebo **Na celé Kč včetně karty**. Režim **Automaticky pro
hotovost v Kč** zaokrouhluje jen hotovost. Volba **Nezaokrouhlovat** ponechá haléře.
**Na celé Kč** zahrnuje i převod a dobírku. U dobírky si ověřte, jak zákazník zaplatí. Platbu
kartou zaokrouhlí jen **Na celé Kč včetně karty**, například když prodejna zadává částku do
platebního terminálu ručně. Do terminálu pak zadávejte zaokrouhlenou částku k úhradě.

Nová faktura dostane režim podle nastavení firmy: `Nastavení`, záložka **Fakturace**, volba
**Zaokrouhlení nových faktur** (výchozí **Automaticky pro hotovost v Kč**). Stejný režim dostanou
faktury založené přes API nebo MCP bez pole `rounding_mode`, faktury z pravidelné fakturace
a faktury z objednávky. Změna volby firmy se netýká už založených dokladů.

Zálohové faktury se zaokrouhlují jen tehdy, když má firma v nastavení zvolený režim
**Na celé Kč včetně karty a záloh**. Zálohová faktura pole **Zaokrouhlení** nemá. Řídí se režimem,
který dostala při založení z nastavení firmy, a v sumáři ukáže řádek zaokrouhlení, jen když nějaké
nastane. Faktura nebo dobropis s tímto režimem z nastavení firmy ho v poli **Zaokrouhlení** ukážou
jako **Na celé Kč včetně karty a záloh (nastavení firmy)**. U faktury a dobropisu funguje stejně jako
**Na celé Kč včetně karty**.

Zaokrouhlení platí pro korunové faktury včetně zjednodušených dokladů, dobropisy a podle
nastavení firmy i zálohové faktury. Daňové doklady k přijaté platbě přebírají skutečnou platbu.
U cizích měn zůstává přesnost měny. Při uložení se částka po odečtení zálohy matematicky zaokrouhlí
na nejbližší korunu, například 916,44 Kč na 916 Kč nebo 9,70 Kč na 10 Kč. Rozdíl je uveden
samostatně v sumáři i PDF a je zahrnut v celkové částce. Základy položek, DPH a výkazy DPH
se nemění.

Režim je uložený na dokladu a přenáší se při kopírování, tvorbě dobropisu i při vystavení faktury
ze zálohové faktury. Výpočet se řídí jen uloženým režimem, ne aktuálním nastavením firmy.
Existující doklady mají zaokrouhlení vypnuté, dokud ho výslovně nezměníte.

#### Číslo dokladu - ruční zadání (volitelné)

V hlavičce konceptu je pole **Číslo faktury** (podle typu **Číslo zálohové faktury** nebo
**Číslo dobropisu**). Pole je volitelné:

- **Prázdné** - při vystavení systém automaticky vygeneruje číslo podle šablony (per
  dodavatel v Nastavení nebo globální konfigurace). V poli vidíte živý náhled, např. `2605002`,
  což je číslo, které faktura dostane, pokud ho nepřepíšete. Zjednodušený daňový doklad
  dostane číslo z řady zjednodušených dokladů, má-li ji firma nastavenou.
- **Vyplněné** - použije se přesně vaše hodnota, počítadlo se neposune. Při vystavení se
  ověří, že číslo není už použité u jiné faktury **stejného dodavatele** (jinak vrátí chybu
  „Číslo už existuje…“). Maximálně 20 znaků.

> [!TIP]
> Standardně pole nechte prázdné. Ruční číslo použijte jen výjimečně, např. když migrujete
> historickou fakturu z jiného systému a potřebujete zachovat originální číslo. Ruční číslo
> obchází automatickou řadu, za jeho jedinečnost a návaznost ručíte sám.

> [!WARNING]
> Po vystavení je číslo neměnné, ani úprava správcem ho neodemkne. Chcete-li číslo změnit,
> musíte vystavit storno nebo dobropis a fakturu vystavit znovu pod jiným číslem.

Šablonu pro automatické generování nastavíte v `Nastavení`, záložce
**Číslování faktur** (viz [§ 95.5.3](95_Multi_supplier.md#956-krok-za-krokem-cislovani-faktur)).

#### Platební variabilní symbol

Číslo faktury a variabilní symbol, pod kterým klient platí, můžou být dvě různé hodnoty. Pole
**Platební variabilní symbol** v hlavičce je volitelné:

- **Prázdné** - platební VS se odvodí z čísla faktury (jen číslice, nejvýše 10 znaků, pomlčky
  a písmena se vynechají). Pole ukazuje, jaký VS z čísla vznikne.
- **Vyplněné** - na PDF, v QR platbě, v e-mailu, v upomínce, na webové faktuře i v exportech
  (ISDOC, Pohoda, Money S3, Stereo) se použije tato hodnota. Číslo faktury se nemění.
  Povolené jsou jen číslice, nejvýše 10.

Platební VS **nemusí být unikátní**. Hodí se třeba u pravidelné fakturace, kdy zákazník platí
trvalým příkazem pod stále stejným VS:

<!-- cols: 50 50 -->
| Číslo faktury | Platební VS |
|---|---|
| `20260001` | `12345` |
| `20260002` | `12345` |

Platební VS lze změnit i u vystavené faktury přes úpravu správcem. Na účetnictví ani DPH nemá
vliv. Při kopii faktury a při vystavení daňového dokladu ze zálohy se převezme. Jak se podle
něj párují platby, popisuje [§ 29](29_Banka.md).

#### Ceny s DPH a bez DPH (brutto a netto)

Volba **Ceny zadávám včetně DPH** (v hlavičce u DPH) určuje, jak se na faktuře počítá daň:

<!-- cols: 20 24 30 26 -->
| Režim | Co je vstupem | Jak se počítá DPH | Typické použití |
|---|---|---|---|
| **bez DPH (netto)** (výchozí) | cena bez DPH | „zdola“: `DPH = základ × sazba` | běžné B2B faktury |
| **s DPH (brutto)** | cena včetně DPH | „shora“ koeficientem (§ 37 ZDPH): `DPH = round(brutto × sazba/(100+sazba))`, `základ = brutto − DPH` | účtenky, paragony, B2C, kde má sedět **celková částka** |

V režimu **s DPH** se zadává cena do sloupce **Cena/j s DPH** (u řádku také **Celkem s DPH**)
a celková částka faktury **sedí na haléř**. Například 33 Kč s DPH při 21 % dá základ **27,27**,
DPH **5,73** a celkem **33,00** (ne 32,9967, které by vyšlo přepočtem zdola). U více řádků
stejné sazby se haléřové reziduum dorovná na nejsilnějším řádku, takže součet daně přesně
odpovídá dani z celkového brutto. Detail faktury, PDF i DPH výkazy (přiznání, kontrolní
hlášení, kniha DPH) ukazují stejné číslo.

- **Zadání celkem s DPH:** editor **respektuje aktuální režim** dokladu (nepřepíná ho za vás).
  V běžném režimu bez DPH se z brutto dopočítá jednotková cena bez DPH (odečtením DPH shora),
  v režimu s DPH se uloží brutto. Režim přepínáte jen ručně.
- **Skladové karty:** karta a nacenění podle odběratele nesou cenu bez DPH. V režimu s DPH
  editor při výběru karty i při přecenění (změna odběratele, měny nebo hladiny) přičte DPH
  podle sazby řádku, karta za 1 000 Kč při 21 % se tak vloží jako 1 210,00. Stejně se převede
  i ceníková cena řádku. U přenesené daňové povinnosti zůstává cena bez DPH.
- **Smazání položky:** tlačítko s košem zůstává u pravého okraje tabulky i při vodorovném
  posunu. Na telefonu vyberte v nabídce řádku **Smazat**.
- **Sklad v cizí měně:** přednost má cena v měně dokladu. Když chybí, přepočte se korunová
  cena i ceníková cena kurzem dokladu (ručně zadaným, pevným nebo z ČNB). Například při kurzu
  25 Kč za euro se 1 000 Kč bez daně vloží jako 40 EUR bez daně. Dokud cenu nelze získat,
  editor vyžádá ruční zadání nebo nový výběr karty. Když se nepodaří jen aktualizovat cenu,
  kterou už řádek v měně dokladu má (například po změně kurzu), zůstane dosavadní cena
  s upozorněním ke kontrole. Automatika nepřepisuje ruční změny. Ručně zadanou nulu bere
  jako záměrně bezplatnou položku a doklad jde uložit.
- **Zobrazení jednotkové ceny:** v detailu, PDF i exportech (ISDOC, Pohoda) se „Cena/MJ“ vždy
  ukazuje jako **netto** (bez DPH), i v režimu s DPH, kde se netto dopočítá z řádkového základu.
- **Předvyplnění per dodavatel:** výchozí režim nové faktury nastavíte v `Nastavení`, záložce
  **Fakturace**, volbou **Nové faktury s cenami včetně DPH** (viz
  [§ 95.3](95_Multi_supplier.md#95131-co-je-per-dodavatel-izolovane)). Pokud u dodavatele
  neurčíte jinak, nová faktura se otevře v režimu bez DPH. Přepnutí je vždy vědomá volba v editoru.

> [!TIP]
> Režim s DPH funguje stejně i u **přijatých faktur** (viz
> [§ 23.2.3](23_Prijate_faktury.md#23116-polozky-a-druh-vydaje)) a u **šablon pravidelné fakturace** (viz
> [§ 17.8.2](17_Pravidelne_fakturace.md#1782-sekce-faktura)).

#### Způsob úhrady a platba hotově

Pole **Způsob úhrady** (**Bankovní převod**, **Inkaso**, **Platební karta**, **Platební brána**,
**Hotově**, **Dobírka**, **Zápočet**, **Jiný způsob**) se tiskne na fakturu. **Platební karta** je
platba na terminálu, která se objeví na karetním výpisu banky. Volbu **Platební brána** použijte
pro úhradu přes bránu, například GoPay na e-shopu. Platba se objeví na výpisu brány.
Obě volby mají stejné zaokrouhlení.

V `Firma → Nastavení` na záložce **Fakturace** můžete vyplnit **Název platební brány**
(až 80 znaků), například GoPay, Comgate nebo Stripe. Na dokladu se pak zobrazí například
**Platební brána (GoPay)**. Prázdné pole použije obecné označení **Platební brána**.
Název se uloží při vystavení dokladu. Pozdější změna názvu se projeví při vystavení
dalších dokladů.

QR platba se tiskne jen u **Bankovního převodu**. U platby kartou, přes platební bránu,
v hotovosti, inkasem, na dobírku nebo zápočtem PDF ani online faktura nenabízí úhradu převodem. Bankovní spojení lze na PDF zobrazit informativně
v nastavení vzhledu, viz [§ 16.10.4](16_Faktura_PDF.md#16104-pdf-struktura). Volba **Hotově** navíc
otevře **hotovostní vyrovnání**, třetí způsob, jak se faktura stane uhrazenou, vedle bankovního
výpisu a ručního označení.

Po zvolení **Hotově** se pod polem objeví výběr **Pokladna**:

- Výchozí volba je **Nepoužít pokladnu**: faktura se jen vytiskne s poznámkou „hotově“ a o
  úhradu se postaráte jinde. Vyrovnání se nespustí.
- Nabízejí se **jen korunové pokladny** ([§ 32.1](32_Pokladna.md#32111-ciselnik-pokladen)).
  Valutová pokladna v seznamu není vůbec.
- Nemá-li firma žádnou korunovou pokladnu, pod polem se zobrazí hláška „Nemáte založenou
  žádnou korunovou pokladnu - doklad zůstane neuhrazený.“
- Uživatelé **klientského portálu** výběr nevidí.

**Co se stane při vystavení.** V okamžiku vystavení faktury (u konceptu se volba jen uloží a
čeká) systém automaticky:

1. vystaví ve zvolené pokladně **příjmový pokladní doklad (PPD)** s účelem „Úhrada faktury“,
   datem rovným **datu vystavení faktury**, částkou **zbývá k úhradě** a popisem „Úhrada
   vydané faktury {VS} hotově“,
2. doklad **rovnou zaúčtuje** (MD analytika pokladny / D 311), nevzniká žádný koncept ke
   schválení,
3. zaeviduje **úhradu** k faktuře, takže se faktura překlopí do stavu **Zaplaceno**.

Zpráva potvrdí „Pokladní doklad {číslo} byl vystaven a zaúčtován.“ Doklad najdete normálně
v [Pokladně](32_Pokladna.md) i v pokladní knize.

**Doklad k vyplacení.** Faktura se zápornou výslednou částkou nebo dobropis (se zapnutou
volbou z [§ 15.9.4](#1594-sumar-vpravo)) dostane místo PPD **výdajový pokladní doklad (VPD)**
na částku k vrácení, zaúčtovaný MD 311 / D analytika pokladny. Doklad se označí jako vyplacený.
Zrušení volby, storno i smazání VPD ho vrátí mezi otevřené. Bez volby se u záporné částky
nic nevystaví.

**Je to plně vratné.** Když volbu zrušíte (přepnete způsob úhrady jinam, nebo vyberete
**Nepoužít pokladnu**), systém při uložení **smaže pokladní doklad i jeho zápis v deníku**,
zruší evidovanou úhradu a faktura se vrátí do původního stavu. Změníte-li pokladnu, doklad se
**přesune** (starý se zruší, v nové pokladně vznikne nový s novým číslem), nezdvojí se.
Opakované uložení beze změny neudělá nic. **Ručně pořízeného pokladního dokladu se vyrovnání
nikdy nedotkne**, ani když je navázaný na tutéž fakturu.

> [!TIP]
> Analytika účtu 211 se bere z **karty zvolené pokladny**, ne natvrdo z 211. Máte-li dvě
> pokladny na `211.100` a `211.200`, zápis padne na tu správnou.

> [!WARNING]
> **Selhání vyrovnání nikdy neshodí vystavení faktury.** Když pokladní doklad z jakéhokoli
> důvodu vzniknout nemůže (zavřené období, mezitím smazaná pokladna), faktura se normálně
> vystaví a jen se zobrazí varování „Pokladní doklad se nepodařilo vystavit - doklad je
> uložený, ale zůstává neuhrazený.“ Úhradu pak dořešíte ručně v Pokladně.
>
> Naopak **storno faktury, která byla hotově inkasovaná, se neprovede**, dokud jde pokladní
> doklad zrušit. Když to nejde (třeba kvůli uzavřenému období), vrátí systém chybu „Fakturu
> nelze stornovat - nejdřív vyřešte pokladní doklad, kterým byla hotově inkasována (…)“.

Kde hotovostní vyrovnání nefunguje:

<!-- cols: 30 70 -->
| Případ | Chování |
|---|---|
| **Zálohová (proforma) faktura**, storno faktura, splátkový a platební kalendář | Výběr pokladny se vůbec nezobrazí. Úhrada zálohy totiž zakládá navazující finální doklad nebo daňový doklad k platbě, a ten by pozdější zrušení volby neumělo vzít zpět. Zálohu inkasujte hotově přímo v [Pokladně](32_Pokladna.md#32113-hlavicka-dokladu-a-ucel) |
| **Pravidelné (opakované) fakturace** | Šablona pole „Pokladna“ nemá. Vygenerovaná faktura sice zdědí způsob úhrady „Hotově“, ale pokladnu ne, takže **žádný doklad nevznikne a faktura zůstane neuhrazená**. Totéž platí pro finální fakturu vystavenou ze zálohy |
| **Cizoměnová faktura** | Korunová pokladna ji uhradí v korunách: zbytek přepočtený kurzem faktury, ke dni faktury, bez kurzového rozdílu. Faktura bez kurzu se přeskočí. Platil-li odběratel jinou korunovou částkou, pořiďte úhradu ručně v [Pokladně](32_Pokladna.md#326-krok-za-krokem-uhrada-faktury-z-pokladny) |
| **Valutová pokladna** | Nenabízí se |
| **Faktura už uhrazená jinou cestou** | Vyrovnání se přeskočí, aby úhradu nezdvojilo |

Přeskočení není chyba, systém ho oznámí informativní hláškou a fakturu uloží.

### 15.9.3 Položky

Tabulka řádků faktury. Tlačítko **+ Přidat položku** přidá nový řádek.

Vedle něj je volba **Vložit z ceníku**. Po výběru položky systém použije cenu pro aktuálního
zákazníka a měnu dokladu. Přednost má individuální cena zákazníka, potom pevná cena ceníku
v měně dokladu a nakonec povolený kurzový přepočet ze základní měny. Ceníková položka musí
používat stejný režim cen s DPH nebo bez DPH jako doklad. Před vložením z ceníku je potřeba
vybrat zákazníka a měnu dokladu.

Volba se zobrazuje jen firmám bez aktivního modulu **Sklad**. Při zapnutém skladu nebo e-shopu
se položky vybírají ze skladových karet, aby v aplikaci nevznikaly dva souběžné zdroje cen
a produktových údajů.
U karty se sledováním sériových čísel nebo šarží vyberete pod řádkem konkrétní kusy
(například VIN motocyklu), viz [§ 37.5.1](37_Sklad.md#3751-vydej-fakturou).

**Stav skladu v nabídce karet.** Při zapnutém skladu ukazuje nabídka u každé skladové
karty stav v základní jednotce (například „skladem 12 ks“) pro sklad řádku, a dokud
sklad nevyberete, pro výchozí sklad. Karta s nulovým nebo záporným stavem má štítek
zvýrazněný jako varování. Neskladová karta stav nemá.

**Rychlé zadávání z klávesnice.** Do popisu napište kód nebo název, šipkami vyberte kartu
a potvrďte Enterem. Kurzor skočí do **Množství** s označenou hodnotou, takže číslo rovnou
přepíšete. Enter v množství, ceně, slevě i částce celkem přejde na popis dalšího řádku,
za posledním řádkem přidá nový. Enter v položce fakturu neuloží, uložení zůstává na Ctrl+S
(macOS Cmd+S) a tlačítku.
Enter v popisu bez otevřené nabídky zalomí řádek textu, Shift+Enter ho zalomí vždy,
i když je nabídka karet otevřená. Prázdný řádek navíc se při uložení sám vynechá.

**Dříve použité popisy.** Se zapnutou volbou **Našeptávat dříve použité popisy položek**
(`Firma → Nastavení`, záložka **Doklady**, sekce **Fakturace a e-maily**, výchozí vypnuto)
nabídne pole popisu po napsání aspoň dvou znaků popisy, které obsahují zadaný text, z řádků
posledních 500 dokladů firmy. Nejnovější použití je první a každý popis se nabídne jednou.
Při zapnutém skladu jsou popisy v nabídce pod skladovými kartami v části **Dříve použité
popisy**. Popis vyberete myší, nebo šipkou a Enterem. Enter bez výběru šipkou dál zalomí
řádek textu. Výběr vyplní jen popis řádku: množství, jednotku, cenu ani sazbu DPH nemění
a řádek neváže na skladovou kartu. Výběr z ceníku i ze skladových karet funguje beze změny.

Ve výběru lze hledat podle kódu a názvu. U každé nabídky je uvedena výsledná cena a její zdroj,
u kurzového přepočtu také datum použitého kurzovního lístku. Vložený řádek je samostatný
snapshot. Lze jej dále upravit a pozdější změna ceníku, zákazníka nebo kurzu jej automaticky
nepřecení. Správa ceníku je popsána v [§ 96.1.5](96_Nastaveni.md#96161-ciselniky-podrobnosti).

<!-- cols: 24 76 -->
| Sloupec | Význam |
|---|---|
| Popis | Co fakturujete. Lze víceřádkově. Je-li v popisu měsíc (`Konzultace 3/2026`), klonování faktury ho automaticky posune |
| Množ. | Počet jednotek (kusy, hodiny, ...). Má-li jednotka v číselníku nastavená **desetinná místa množství**, přesnější zadání editor zvýrazní a fakturu neuloží, nic se nezaokrouhluje. Viz [§ 96.16.1](96_Nastaveni.md#96161-ciselniky-podrobnosti) |
| Jed. | Jednotka z číselníku (výchozí `h` / hodina). Číselník spravuje správce v `Systém → Sazby a číselníky`, záložce **Jednotky**, viz [§ 96.1.4](96_Nastaveni.md#96161-ciselniky-podrobnosti) |
| Cena/j | Jednotková cena (v režimu bez DPH netto, v režimu s DPH brutto, viz [§ 15.9.2](#1592-hlavicka)) |
| DPH | Sazba: `21 %`, `12 %`, `0 %` (osvobozeno), `RC` (reverse charge) |
| Celkem | Automaticky: množství × cena/j |
| Celkem s DPH | Cena řádku včetně DPH. Zadání respektuje aktuální režim: v režimu bez DPH se z brutto zpětně dopočte cena bez DPH, v režimu s DPH se uloží brutto |

**Ceníková cena a sleva.** Nacení-li se řádek ze skladové karty, uloží se k němu i ceníková
cena karty (standardní cena před individuální cenou, cenovou hladinou i akcí). Liší-li se od
ceny řádku, ukáže se pod cenou „Ceník 1 000,00 · sleva 10 %“, u vyšší ceny „přirážka“. Ruční
změna ceny ceníkovou cenu zachová a procento se přepočítá, jiná karta ji nahradí. Změna měny
dokladu ceníkovou cenu zruší, protože platila v původní měně. Automaticky naceněný řádek ji
dostane znovu v nové měně, u ručně zadané ceny slevu případně zadejte znovu. Pokud se po změně
měny nepodaří získat novou automatickou cenu, editor vás vyzve k jejímu doplnění před uložením.
Údaj o slevě je jen informace: částky faktury počítá dál cena řádku. Na PDF ji rozepíše volba z
[§ 16.10.4](16_Faktura_PDF.md#16104-pdf-struktura). Se [slevou z celé faktury](#sleva-z-cele-faktury)
se nesčítá.

**Sleva v % u řádku.** Se zapnutou volbou **Na PDF faktury rozepsat slevu z ceníkové ceny**
(`Nastavení → Doklady`) má tabulka položek za cenou sloupec **Sleva %**, a to u skladového
i ručně zadaného řádku. Zadejte slevu 0 až 100 % (nejvýš dvě desetinná místa, víc se
zaokrouhlí, znak % můžete připsat). Cena za jednotku se přepočte z ceníkové ceny
a zaokrouhlí půl nahoru na dvě desetinná místa, i u časové položky. Ceníková cena pod haléř
(například 0,004 za kus) se zaokrouhlí na šest míst, aby se nevynulovala. U nízkých cen se proto
procento spočtené ze zaokrouhlené ceny může od zadaného lišit o setiny. Řádek bez ceníkové
ceny ji převezme z aktuální ceny, takže „1 000,00 a sleva 10 %“ dá cenu 900,00. Ruční změna
ceny slevu v poli přepočte. Opravíte-li u řádku bez skladové karty cenu nad ceníkovou (pole
slevy je pak prázdné), další zadaná sleva se počítá z nové ceny.
U záporné jednotkové ceny je pole slevy neaktivní, aby vratka nebo odpočet nezměnily
znaménko. Dobropis se záporným množstvím a kladnou jednotkovou cenou slevu umožňuje.

U skladového řádku se sleva počítá vždy z ceníkové ceny karty a **nahrazuje slevu
i přirážku cenové hladiny**: karta za 1 000,00 v hladině s přirážkou 10 % (cena 1 100,00)
a sleva 5 % dá 950,00, sleva 0 vrátí cenu karty 1 000,00. Pod cenou řádku je pak
„Ceník karty 1 000,00 · sleva 5 %“. Sleva nad 100 % nebo text se nepřijme a pole se vrátí.
Bez volby se editor nemění. Sleva z celé faktury funguje dál stejně a počítá se z cen
řádků po slevě.

**Pořadí.** Levým úchytem (☰) přetáhněte položky pro změnu pořadí. Pořadí se zachová v PDF.

#### Textový řádek mezi položkami

Tlačítko **+ Textový řádek** vloží mezi položky řádek jen s textem, například nadpis oddílu
(„Materiál“, „Práce“), místo montáže nebo číslo zakázky. Řádek posunete šipkami na místo,
kam patří, a v PDF, na web faktuře i v detailu se vytiskne přes celou šířku tabulky
položek, bez množství a cen.

U běžné položky s vyplněným popisem a nulovým množstvím aplikace zobrazí hlášku
„Řádek bez množství použijte jako textový řádek.“ Tlačítko **Převést na textový
řádek** zachová popis a odstraní účetní údaje položky.

Textový řádek je jen text na dokladu:

- nemá množství, cenu ani sazbu DPH a do součtů, rekapitulace DPH, přiznání k DPH,
  kontrolního hlášení, OSS ani zaúčtování nevstupuje,
- nevydává nic ze skladu a neprodává majetek,
- prázdný textový řádek se při uložení zahodí,
- doklad jen z textových řádků vystavit nejde, potřebuje aspoň jednu položku; koncept pouze s textovými řádky uložit lze.

Kopie dokladu i dobropis textový řádek převezmou na stejné místo. U kopie s posunem
měsíce se posune i měsíc v jeho textu. Jak se textový řádek přenáší do exportů,
viz [§ 20.7](20_Exporty.md#207-podrobnosti-a-pravidla).

**Smazání položky.** Křížkem vpravo. Pokud je položka propojená s výkazem víceprací (viz
[§ 15.9.6](#1596-vykaz-vicepraci)), smazání se zeptá, zda smazat i výkaz.

#### Recyklační příspěvek

Má-li skladová karta poplatek označený jako recyklační příspěvek (nastavení v
[§ 38.11.6.1](38_Eshop.md#381161-recyklacni-prispevek-na-fakture)), editor po výběru
karty v položce vloží pod zboží samostatný řádek se štítkem **Recyklační příspěvek**:

- **Množství** odpovídá množství zboží, **cena** sazbě z karty. U sazby za kg je cena
  za jednotku hmotnost karty × sazba za kg.
- **Sazba DPH** je stejná jako u zboží. Příspěvek je součástí základu daně zboží.
- Při zadávání cen včetně DPH editor sazbu z karty přepočte na cenu s DPH.
- Změna množství nebo sazby DPH zboží se do řádku příspěvku propíše. Upravíte-li v řádku
  příspěvku množství, cenu nebo sazbu ručně, editor vaši hodnotu dál nepřepisuje.
- Smazáním zboží zmizí i jeho řádek příspěvku. Řádek příspěvku můžete smazat i samostatně.
- Výměna karty v položce nahradí řádek příspěvku podle nové karty.
- Na faktuře v cizí měně editor sazbu v Kč přepočte kurzem dokladu. Bez kurzu řádek
  nedoplní a upozorní na to.
- Chybí-li u zboží řádek příspěvku (například po jeho smazání nebo u konceptu
  z dřívějška), nad položkami se objeví upozornění s tlačítkem
  **Doplnit recyklační příspěvky**.

Dobropis převezme řádky příspěvku i s vazbou na zboží, takže vrácené zboží sníží i
přehled příspěvků za období. Tisk příspěvku v PDF popisuje
[§ 16.10.4](16_Faktura_PDF.md#16104-pdf-struktura).

Při zakládání faktury přes REST API server řádky příspěvku doplní a jejich množství
srovná se zbožím sám. Vypnete to polem `recycling_fees_auto: false`, pak řádky
posíláte sami (s `fee_type_id` a odkazem na zboží `parent_index` nebo `parent_item_id`).

#### Prodej majetku

Zaškrtávátko **Prodej majetku** v hlavičce sekce položek (jen v podvojném účetnictví) přidá
ke každému řádku našeptávač **Karta majetku**. Hledá v kartách v užívání, drobný i dlouhodobý
majetek pohromadě. Samotné zaškrtávátko je jen pomůcka pro zobrazení našeptávače, nikam se
neukládá a po znovuotevření faktury se zapne samo, když už některý řádek kartu nese.
Odškrtnutí naopak vazby ze všech řádků zruší.

Vybraná karta předvyplní popis řádku (cenu ne: pořizovací cena z karty není prodejní cena,
v nabídce ji vidíte jen jako informaci) a určí dvě věci:

<!-- cols: 22 22 56 -->
| Druh karty | Výnos řádku | Co se stane po vystavení faktury |
|---|---|---|
| Drobný majetek | **642** (tržby z prodeje materiálu) | karta přejde na *prodáno* a naváže se na doklad, nic dalšího se neúčtuje, zůstatková cena je nula |
| Dlouhodobý majetek | **641** | karta se vyřadí typem *Prodej*: účetní odpis do měsíce prodeje, daňový půlodpis § 26/7, zůstatková cena 541/08x a vyřazení 08x/02x |

Rozpad je **po řádcích**, takže jedna faktura může vedle sebe prodat majetek i fakturovat
službu a každý řádek sedne na svůj účet. Nenavázané řádky zůstávají na 602. Řádek s
dlouhodobým majetkem navíc dostane klasifikaci DPH **1m/2m**, prodej dlouhodobého majetku se
podle § 76 odst. 4 ZDPH nezapočítává do koeficientu. Ruční volba klasifikace má přednost.

#### Zaúčtování už při zadání faktury

V podvojném účetnictví vidí účetní pod šipkou na konci řádku vedle účtu položky ještě dvě pole.
Řádek tak nese celou dvojici účtů, kterou vytvoří zaúčtování:

- **Předkontace** vybere předkontaci řádku. Doplní výnosový účet položky (strana Dal) a pohledávku
  (strana MD), pokud je řádek ještě nemá. Vyplněný účet má vždy přednost.
- **Účet MD** je protiúčet řádku (pohledávka). Prázdné pole použije pohledávku z předkontace
  dokladu (obvykle 311). Zadat lze 311 nebo její analytiku, protože úhrada vydané faktury v bance,
  pokladně i zápočtem odúčtovává pohledávku 311. Všechny řádky dokladu musí mít stejný protiúčet.

Středisko, zakázku a další dimenze řádku zadáte ikonou dimenzí u popisu položky (viz
[Dimenze](114_Dimenze.md)), do deníku se propíšou na řádky zápisu.

Pod položkami je box **Náhled zápisu**. Ukazuje účty MD a Dal s částkami přesně tak, jak se
doklad zaúčtuje, včetně DPH a pohledávky, a přepočítá se chvíli po každé změně dokladu. Náhled
počítá server stejným výpočtem jako tlačítko **Zaúčtovat**, doklad přitom neuloží. Chybu, kvůli
které by se doklad neuložil nebo nezaúčtoval (zamčené období, podané DPH, neplatný účet), ukáže
rovnou v boxu. Náhled je jen u druhů dokladu, které se účtují do deníku (faktura, dobropis, daňový
doklad k platbě, penále), a jen pro účetní.

Protiúčet z řádku nelze použít u vyúčtování zálohy, daňového dokladu k platbě a penále: tyto
doklady účtují pohledávku podle vlastní předkontace a zaúčtování to ohlásí chybou.

Bez protiúčtu na řádku a bez ručně zvolené předkontace jde pohledávka na **Účet pohledávky**
z karty odběratele (např. 311.200 pachtovné, viz [Klienti](18_Klienti.md)), jinak na pohledávku
z předkontace dokladu. Platí to i pro penále. Prázdné pole protiúčtu ukazuje účet, který se
použije („z karty partnera“ nebo „z předkontace“), a po změně odběratele se přepočítá. Celý
doklad má pohledávku na jednom účtu včetně DPH, takže ji úhrada uzavře. Dobropis k zaúčtované
faktuře jde na účet, na kterém faktura leží. Vyúčtování zálohy vedené přímo na pohledávce
(předkontace zúčtování zálohy se stejnými účty) zůstává na pohledávce z předkontace. Při
přeúčtování přejde na nový účet z karty jen faktura bez úhrady, uhrazená celá nebo zčásti
zůstane na účtu, na kterém je zaúčtovaná.

**Členění DPH položky** zvolíte pod šipkou na konci řádku, kde je i účet položky. Výchozí
**Automaticky podle sazby** kód odvodí ze sazby, jednotky a odběratele. Zvolený kód se při dalším
uložení zachová, dokud nezměníte sazbu, jednotku, kartu majetku, odběratele, přenesenou daňovou
povinnost nebo datum plnění. Po takové změně se kód odvodí znovu. V podaném období DPH je změna
členění změnou položky a platí pro ni stejný zámek jako pro změnu částky.

Pokud se kartu uzavřít nepodaří (zavřené účetní období, nebo u dlouhodobého majetku rok, který
nemá potvrzený ani přerušený daňový odpis), **faktura se přesto vystaví a zaúčtuje** a systém
hned po vystavení upozorní, která karta zůstala v užívání a proč (např. „rok 2025 nemá
potvrzený ani přerušený daňový odpis“). Doděláte odpisy (viz
[§ 28.6](28_Majetek.md#286-krok-za-krokem-zauctovat-odpisy-roku)) a kartu vyřadíte z její vlastní
stránky.

Jednu kartu lze prodat jen jednou: pokud už ji prodal jiný doklad nebo je vyřazená, uložení
faktury skončí chybou. Storno faktury karty vrátí do užívání (u dlouhodobého majetku jen
dokud je období vyřazení otevřené, jinak zůstane záznam v auditu a kartu vrátí účetní ručně).

#### Časové rozlišení výnosu

Faktura za plnění na delší období (roční předplatné, nájem, servisní smlouva) se zaúčtuje
celá do výnosu ke dni zdanitelného plnění. Část, která patří do dalšího účetního období,
odloží až uzávěrka na účet **384 Výnosy příštích období** (viz
[§ 72.2.4](72_Uzaverka.md#7244-kroky-4-a-5-dohadne-polozky-a-casove-rozliseni)). K tomu stačí u
položky vyplnit období, do kterého výnos patří:

1. Nad tabulkou položek klikněte na odkaz **Časové rozlišení**.
2. U položky zvolte **+ období rozlišení** a vyplňte data **Od** a **Do**. Rozlišení zrušíte
   volbou **× zrušit rozlišení**.

Obsahuje-li text položky období (například `období 28. 9. 2026 – 28. 9. 2027`,
`10/2026 – 09/2027` nebo `předplatné na rok 2027`), aplikace ho pod položkou nabídne k použití
(**Použít jako časové rozlišení** / **Nepoužívat**). Návrh se nikdy nepoužije sám.

U vystavené a zaúčtované faktury se období nastaví v jejím **detailu**: stejný odkaz **Časové
rozlišení** nad položkami otevře pole **Od** a **Do** u všech řádků a tlačítko **Uložit časové
rozlišení** je uloží. Zápis faktury v deníku se tím nemění. Fakturu z uzavřeného, revidovaného či
schváleného účetního období takto upravit nelze. Během uzávěrky jde období změnit jen do
zaúčtování kroku **Časové rozlišení**; potom aplikace změnu odmítne, dokud krok nevrátíte.

Období se přenáší ze zálohové faktury na vyúčtovací fakturu. Přes API se nastaví poli
`accrual_from` a `accrual_to` u položky, u vystavené faktury endpointem
`PUT /api/v1/invoices/{id}/accrual`.

### 15.9.4 Sumář (vpravo)

Automaticky se přepočítává:

- **Mezisoučet** - součet množství × cena/j všech položek,
- **Sleva** - pokud je vyplněná (procenta),
- **Základ DPH** - po slevě,
- **DPH 21 % / 12 % / 0 % (osvob.) / 0 % (RC)** - rozdělené podle sazeb v položkách,
- **K úhradě** - výsledná částka v měně faktury.

> [!TIP]
> Sazby DPH ve výběru: `0 % (osvob.)` znamená osvobozeno od DPH, `0 % (RC)` znamená reverse
> charge (přenesená daňová povinnost). Sazby mají stejné procento, ale jiný legislativní
> význam, vybírejte podle situace.

#### Sleva z celé faktury

Pole **Sleva z celé faktury** (v sumáři vpravo) je **procentuální sleva (0-100 %)** na úrovni
celého dokladu, typicky „sleva 10 % z celé faktury“.

- Při uložení se sleva **materializuje jako záporná položka „Sleva X %“** přímo mezi položkami
  faktury (vidíte ji v náhledu, detailu i v PDF).
- Pokud má faktura **víc sazeb DPH** (např. 21 % + 12 %), rozpadne se na zápornou položku **na
  každou sazbu zvlášť**, tím zůstává DPH po slevě účetně správně. U běžné faktury s jednou
  sazbou je to jedna položka „Sleva X %“.
- Díky tomu, že je sleva reálná položka, se promítne do souhrnu, rozpisu DPH i do všech DPH
  výkazů (Kniha DPH, přiznání DPH, Kontrolní hlášení).
- Slevovou položku needitujete ručně, generuje se z pole sleva. Mění se jen změnou procenta.
  Při klonování faktury a při vystavení daňového dokladu k proformě se sleva přenáší.
- Sleva v procentech se počítá z mezisoučtu **před** DPH.

> [!TIP]
> Pevnou slevu (např. -1 500 Kč) zadáte jako běžnou položku se zápornou cenou. Procentuální
> pole je pro slevu z celé faktury.

#### Faktura v cizí měně (EUR, USD, ...) a přepočet do CZK

Pokud je faktura v jiné měně než CZK, MyÚčto po **uložení** automaticky stáhne denní devizový
kurz **z ČNB** a uloží ho na fakturu. Kurz se použije pro přepočet **základů DPH** a **DPH** do
CZK (kvůli českému účetnictví). Kurz můžete ručně upravit, uložená hodnota se použije v PDF i
exportech. Liší-li se kurz na dokladu od denního kurzu ČNB, aplikace na to upozorní.

**Kdy se kurz načítá:**

- Po každém uložení faktury v cizí měně server požádá `cnb.cz` o kurzovní lístek pro datum
  vystavení.
- Pokud kurz pro daný den ještě není (víkend, svátek, pozdě večer), systém zkusí **až 7 dní
  zpět** a najde nejbližší dříve dostupný kurz.
- Kurz se cachuje v lokální databázi, opakované otevření faktury už neposílá nový požadavek.
- Pokud je ČNB nedostupná a žádný kurz není v cache, použije se **poslední známý kurz** (z
  dřívější faktury) a po uložení se zobrazí varování.
- **Dobropis** k faktuře nebo k daňovému dokladu k přijaté platbě ve stejné měně převezme kurz
  opravovaného dokladu (§ 42 odst. 7 ZDPH), kurz ČNB ke dni dobropisu se nehledá. Dobropis bez
  vazby na původní doklad dostane kurz ke svému dni. Kurz lze ručně změnit, například na kurz
  prvního pracovního dne roku, ve kterém nastal důvod opravy, u souhrnného opravného dokladu
  podle § 45 odst. 4.

**Co se přepočítává:**

- základy DPH per sazba (21 %, 12 %, 0 %) do CZK,
- DPH per sazba do CZK,
- celkem bez DPH, DPH celkem a celkem do CZK,
- jednotlivé řádky položek se nepřepočítávají (zůstávají v cizí měně).

Zaokrouhlování CZK přepočtu: **HALF_UP, 2 desetinná místa, zvlášť per sazba DPH**.

**Kde je přepočet vidět:**

- **Detail faktury** - sekce „Přepočet do CZK“ pod hlavními součty.
- **PDF pro českého odběratele** - samostatná tabulka „Přepočet do CZK“ pod sumářem a drobná
  řádka s kurzem ČNB.
- **PDF pro zahraničního odběratele** - informativní přepočet ani kurz netiskne. Pokud doklad
  obsahuje českou DPH, uvede pouze zákonem požadovanou výši DPH v CZK.
- **Editor (opětovná úprava)** - informativní řádka pod součty s použitým kurzem.

#### Poznámky nad a pod položkami

Pod sumářem jsou dvě volná textová pole, která se tisknou na PDF:

<!-- cols: 36 64 -->
| Pole | Kde se vytiskne |
|---|---|
| **Poznámka nad položkami** | Mezi hlavičkou dokladu a tabulkou položek |
| **Poznámka pod položkami** | Pod sumářem, typicky obchodní podmínky, výhrada vlastnictví, penále z prodlení |

**Výchozí text poznámky pod položkami.** Text, který patří na **každou** fakturu, nemusíte psát
ručně pokaždé znovu. V `Nastavení`, záložce **Fakturace**, části **Výchozí poznámka pod
položkami** zapněte **Předvyplňovat poznámku pod položkami** a vyplňte text.

- Text se drží **podle jazyka dokladu**, ne podle měny. Jsou tam dvě pole, **Text pro doklady
  v češtině** a **Text pro doklady v angličtině**. Česká firma běžně fakturuje v eurech česky,
  proto rozhoduje jazyk.
- Předvyplní se jen na **nově zakládaném** dokladu. V dokladu ho můžete libovolně přepsat i
  smazat, je to výchozí hodnota, ne zámek.
- **Už vystavené a rozpracované doklady se nemění.** Uložení ani přepočet staré faktury text
  nedoplní ani nepřepíše.
- Když v rozpracovaném dokladu **přepnete jazyk** (ručně nebo výběrem klienta s nastavenou
  angličtinou), text se přepne na variantu nového jazyka, ale **jen pokud jste do pole
  nesáhli**. Ručně upravený text zůstane. Pokud pro nový jazyk text vyplněný není, pole se
  vyprázdní, ať v anglickém dokladu nezůstane česká věta.
- Dokud je volba **vypnutá**, nepředvyplňuje se nic. Výchozí nastavení je prázdné.

> [!TIP]
> Typický obsah: výhrada vlastnictví a sazba úroku z prodlení, třeba „Zboží zůstává až do
> úplného uhrazení majetkem dodavatele. Při zpožděné úhradě Vám budeme účtovat penále ve výši
> 0,05 % za každý započatý den prodlení.“

#### Interní poznámka

Firma, která si v `Firma → Nastavení` na záložce **Fakturace** zapne volbu **Interní
poznámka u vydaných faktur** (výchozí vypnuto), má pod poznámkami pole **Interní poznámka**
(na telefonu v části **Další části dokladu**). Slouží jen pro vnitřní potřebu firmy, třeba
„platí přes leasing, kontakt pan Novák" nebo vlastní označení pro pozdější dohledání. Může mít
nejvýše 5 000 znaků a více řádků.

- Netiskne se na PDF a nejde do e-mailu, na webovou fakturu, do účtenky ani do ISDOC.
- Detail faktury ji ukáže pod odběratelem. U vystavené, zaúčtované i stornované faktury ji
  upravíte odkazem **Přidat interní poznámku** nebo **Upravit**, bez úpravy dokladu. Do historie
  dokladu se zapíše jen to, že se poznámka změnila, ne její text.
- V seznamu faktur jde zapnout sloupec **Interní poznámka** a pole **Hledat** ji prohledává
  ([§ 14.11.9](14_Faktury.md#14119-vyhledavani)).
- Kopie faktury ji nepřebírá, patří ke konkrétnímu dokladu. Vyplnit jde i importem vydaných
  faktur, přes REST API (`internal_note`) a MCP.
- Po vypnutí volby aplikace poznámku skryje, uložený text zůstává a po zapnutí se znovu ukáže.

#### Vyúčtování s částkou k vyplacení

Někdy odpočty na faktuře převáží plnění: zákazníkovi dodáte zboží za 892 Kč, ale zároveň od
něj převezmete vrácený sud za 1 500 Kč. Výsledek je, že zákazníkovi **dlužíte 608 Kč**. Takový
doklad vystavíte jako jednu běžnou fakturu se zápornou výslednou částkou, bez dobropisu a
zápočtu.

Funkci zapnete v `Nastavení`, záložce **Fakturace**, volbou **Povolit vyúčtování s částkou k
vyplacení** (viz [§ 95.5.6](95_Multi_supplier.md#958-krok-za-krokem-kopie-e-mailu-podekovani-za-uhradu-a-vyuctovani-k-vyplaceni)). Bez
ní může částka k úhradě klesnout na nulu. Zápornou částku editor nepovolí.

Se zapnutou volbou:

- Faktura (ne zálohová, ne finální doklad ze zálohy) smí skončit zápornou částkou, pokud má
  **aspoň jeden kladný řádek**. Místo chyby se v sumáři ukáže informační box „Zákazníkovi
  vrátíte 608 Kč“ a řádek **K vrácení**.
- Doklad **jen se zápornými řádky** není vyúčtování. Editor ho dál odmítne a odkáže na dobropis.
- DPH se nemění: výkazy sčítají řádky, znaménko součtu je nezajímá.
- Zaokrouhlení na celé koruny (viz Zaokrouhlení úhrady v [§ 15.9.2](#1592-hlavicka)) platí i
  pro vyplácenou částku: -607,60 Kč hotově je -608 Kč.

**PDF a e-mail.** Místo „K úhradě“ se tiskne **K vrácení** s kladnou částkou a bez QR platby.
Bankovní spojení může být na PDF uvedené informativně podle nastavení vzhledu. U převodu věta „Částku vám vrátíme převodem pod variabilním
symbolem {VS}.“, u hotovosti „Částku vám vyplatíme v hotovosti.“, po vyplacení „Vyplaceno v
hotovosti.“. Dobropisy si ponechávají své texty.

**Jak peníze vrátit.** Podle způsobu úhrady na faktuře:

<!-- cols: 26 74 -->
| Způsob úhrady | Co se stane |
|---|---|
| **Hotově** se zvolenou pokladnou | Při vystavení vznikne **výdajový pokladní doklad (VPD)** na částku k vrácení, zaúčtuje se MD 311 / D analytika pokladny a faktura je rovnou **vyplacená** (viz [§ 15.9.2](#1592-hlavicka)) |
| **Převodem** | Faktura zůstane otevřená jako závazek vůči zákazníkovi. Vrácení zadáte z detailu faktury akcí **Vrátit peníze** nebo v [Platebních příkazech](26_Platebni_prikazy.md). Odchozí platba s VS faktury se z výpisu spáruje sama |

Stejně se se zapnutou volbou vyplácí i **dobropis** placený hotově. Peníze vrácené mimo
aplikaci označíte akcí **Označit jako vyplaceno**.

#### Nulová faktura

Běžnou fakturu na **0 Kč** můžete vystavit v každé firmě. Hodí se třeba pro vzorek zdarma,
slevu 100 % nebo položky, které se vzájemně vyrovnají. Můžete začít i nabídkou nebo prodejní objednávkou.

1. Zadejte položky, množství a ceny. Alespoň jeden řádek musí mít nezápornou hodnotu.
   U položky čekající na ruční doplnění ceny nejprve vyřešte cenu.
2. Zkontrolujte sazby DPH, sklad a slevy. Koncept můžete uložit i na nulu.
3. Klikněte na **Vystavit** a potvrďte, že nulová částka je záměrná. Tato kontrola platí
   i při vypnutém běžném potvrzení vystavení, při schvalování výkazu a při opravě vydané
   faktury z nenulové částky na nulu. Zapnutá automatická výdejka může snížit zásoby.

Stav **Bez úhrady** znamená, že zákazník nic neplatí. PDF, e-mail i webová faktura to sdělí
zákazníkovi. Nevznikne platba, pokladní doklad ani účtenka EET. Pokud částku později zvýšíte,
faktura bez plateb se vrátí mezi neuhrazené. Skutečné platby zůstanou při změně zachované.

Nulový doplatek po odečtení zálohy je stále vyúčtování zálohy. Zálohová faktura vyžaduje
kladnou částku a pravidelná fakturace nulový doklad automaticky nevystaví.
Pro doklad se samými zápornými položkami použijte dobropis.

Nulový součet může mít účetní dopad. Zkontrolujte rozpis DPH při různých sazbách a předkontace
při různých účtech výnosů. Například +1 000 Kč na účtu 604 a −1 000 Kč na účtu 602 se stejnou
sazbou se v deníku projeví na obou účtech. Pokud není co účtovat, faktura v přehledu
k zaúčtování nezůstane. Samostatnou skladovou výdejku kontrolujte zvlášť.

> [!WARNING]
> U bezúplatného předání zboží ověřte s účetní účel výdeje, původní odpočet DPH a případnou
> povinnost přiznat daň. Nulová cena sama neurčuje, zda jde o slevu, obchodní vzorek nebo dar.
> Aplikace z ní daň za bezúplatné předání automaticky nedopočítá.

#### Pozastávka

Pozastávka je smluvně zadržená část ceny (typicky 5 až 10 % u stavebních a montážních
zakázek), kterou odběratel zaplatí později: po dokončení a předání díla nebo po uplynutí
záruky. Na faktuře se nemění **Celkem** ani DPH, mění se jen to, kolik je k úhradě hned.

Pozastávka se používá výjimečně, proto ji editor normálně neukazuje. V části **Další nastavení
dokladu** klikněte na nenápadné tlačítko **…** (Další volby dokladu) a zaškrtněte volbu **Pozastávka** (na telefonu
sbalená pod stejnojmenným řádkem, který pak zapnutou pozastávku ukáže jako štítek). Doklad,
který pozastávku už má, ukáže sekci rovnou; odškrtnutím volby ji odeberete. Pozastávku má jen typ **Faktura**; zálohová faktura,
dobropis, storno, penalizační faktura ani platební či splátkový kalendář ji mít nemohou.

Sekce **Pozastávka** pod sumářem:

- záložky **%** a **Kč**: procento se počítá z **Celkem** (s DPH, po zaokrouhlení) a přepočítá
  se s každou změnou položek, pevná částka zůstává, jak je zadaná; výsledek je na 2 desetinná místa,
- **Splatnost pozastávky**: nejdříve den splatnosti faktury; prázdné pole znamená **do dokončení
  díla / dle smlouvy**,
- **Poznámka k pozastávce** (nejvýš 255 znaků), tiskne se na PDF,
- náhled **K úhradě nyní** = K úhradě minus pozastávka.

Pozastávka musí být kladná a menší než částka k úhradě, jinak editor doklad neuloží a
vystavení skončí chybou. Proto nejde kombinovat s vyúčtováním s částkou k vyplacení.

**Co pozastávka nemění.** Základ, DPH, Celkem, Knihu DPH, kontrolní hlášení ani zaúčtování:
pohledávka na 311 vzniká v plné výši a pozastávka je jen podmínka splatnosti její části.
Přeúčtování pozastávky na samostatnou analytiku pohledávek aplikace nedělá.

**Po vystavení.** Výši pozastávky už měnit nejde (jen stornem nebo dobropisem). Detail
faktury má blok **Pozastávka** s výší, splatností a stavem (Neuhrazena, Splatná, Po
splatnosti, Uhrazena). Akcí **Nastavit splatnost pozastávky** doplníte nebo změníte
splatnost a poznámku, typicky po předání díla. Akce vyžaduje právo evidovat úhrady
faktur, zápis ani DPH dokladu se nemění a PDF se přegeneruje.

**Úhrady.** Platby kryjí nejdřív část k úhradě nyní, potom pozastávku. Faktura zůstává
otevřenou pohledávkou (stav Vystaveno, Částečně uhrazeno), dokud není uhrazena i
pozastávka. V detailu zaeviduje akce **Uhrazeno bez pozastávky** úhradu části k úhradě
nyní, **Označit zaplaceno** uhradí celý zbytek včetně pozastávky. Bankovní párování nabídne
fakturu i pro platbu ve výši části k úhradě nyní (signál **Platba části k úhradě nyní
(bez pozastávky)**).

**Splatnost, upomínky a přehledy.** Po splatnosti je jen ta část faktury, jejíž splatnost
uplynula: část k úhradě nyní po splatnosti faktury, pozastávka až po své splatnosti.
Pozastávka bez data splatnosti po splatnosti není nikdy. Stejně počítají filtr **Po
splatnosti** v seznamu, upomínky (ruční i automatické), dlaždice a seznam po splatnosti na
přehledu, souhrny klienta a zakázky, stáří pohledávek a výhled cash flow; pozastávka v nich
vystupuje jako samostatná splátka se svou splatností (bez data mezi nesplatnými). Upomínka
se nepošle, když zbývá jen pozastávka, která ještě není splatná, a dny prodlení s
pozastávkou se počítají od její splatnosti. Penále z prodlení se počítá jen z části k
úhradě nyní.

**Seznam faktur.** Faktura s neuhrazenou pozastávkou má v seznamu štítek a filtr
**Otevřené pozastávky** je vybere ze všech let, stejně jako filtr Po splatnosti.

**Web faktura.** Pod částkou k úhradě ukáže pozastávku, **K úhradě nyní** a po částečné
úhradě **Zbývá uhradit nyní**; částka v platebních údajích zní stejně jako QR platba.

**Kopie a navazující doklady.**

<!-- cols: 34 66 -->
| Cesta | Pozastávka |
|---|---|
| **Klonovat**, hromadné vystavení znovu | Převezme se (procento se přepočte z nových položek). Splatnost jen tehdy, když není dřív než splatnost kopie, jinak zůstane prázdná |
| Dobropis, storno | Nepřebírá se, opravný doklad pozastávku nemá |
| Pravidelná fakturace | Šablona pozastávku nemá, vygenerovaná faktura ji dostane jen ručně v editoru |
| Konečná faktura ze zálohy | Zálohová faktura pozastávku mít nemůže; na konečnou fakturu ji doplníte v editoru |

**ISDOC.** Částka k úhradě (`PayableAmount`) zůstává celá. Platby (`PaymentMeans`) jsou dvě:
část k úhradě nyní se splatností faktury a pozastávka se svou splatností. Pozastávka bez
data splatnosti platbou není a podmínku nese poznámka dokladu (`Note`).

**API.** Pole `retention_mode` (`percent`, `amount`, `null` odebere), `retention_percent`,
`retention_amount`, `retention_due_date`, `retention_note`; odvozený stav `retention_state`.
Splatnost po vystavení mění `PUT /api/v1/invoices/{id}/retention`, seznam filtruje
`filter[retention]=open|any`.

### 15.9.5 Tlačítka

Editor má dole tlačítko **Vytvořit** u nové faktury, **Uložit** u úpravy konceptu.
Faktura se uloží jako koncept, zůstane neviditelná pro klienta.

Je-li na instalaci zapnutá volba `accounting.save_and_post` v `cfg.php` (proměnná prostředí
`MYINVOICE_ACCOUNTING_SAVE_AND_POST=1`, ve výchozím stavu je vypnutá), vidí v podvojném účetnictví uživatel
s právem zaúčtovat vedle něj i **Uložit a zaúčtovat**. Bez volby tlačítko v editoru není a doklad zaúčtujete
z jeho detailu. Náhled zápisu pod položkami a pole Předkontace a Protiúčet na řádku vidí každý uživatel s právem zaúčtovat. Tlačítko uloží
doklad stejně jako Uložit, koncept rovnou vystaví (stejně jako **Vystavit** v detailu) a zaúčtuje
ho podle náhledu zápisu. Když zaúčtování selže, doklad zůstane uložený a aplikace ukáže důvod.
Tlačítko je jen u druhů dokladu, které se účtují do deníku, a u konceptu jen s právem vystavit.

Další akce najdete v **detailu faktury**:

<!-- cols: 30 70 -->
| Tlačítko (detail) | Funkce |
|---|---|
| **Vystavit** | Přidělí variabilní symbol, vygeneruje PDF a nastaví stav **Vystaveno**. **Nelze vrátit zpět** (jen storno nebo dobropis) |
| **Odeslat klientovi** | Pošle vystavenou fakturu e-mailem klientovi (samostatný krok po vystavení) |
| **Zobrazit PDF** / **Stáhnout PDF** | Otevře, resp. stáhne PDF (nabídka dalších akcí). U konceptu jsou dostupné, jakmile má faktura aspoň jednu položku |
| **Smazat** | Jen pro koncept, vystavenou fakturu smazat nelze. Nezaúčtovaný koncept bez platebních a dalších finančních vazeb lze smazat i s datem v uzavřeném období |
| **Klonovat** | Vytvoří nový koncept jako kopii faktury (po potvrzení lze posunout měsíce v popiscích o +1). Klonování zachová položky, výkaz víceprací i pozastávku |

### 15.9.6 Výkaz víceprací

Pokud fakturujete za **hodiny**, můžete ke každé hodinové položce přidat detailní výkaz, který
se vytiskne na **2. stranu PDF**.

V editoru klikněte na ikonu **Přidat výkaz práce** v řádku položky. Zobrazí se tabulka:

<!-- cols: 20 80 -->
| Pole | Význam |
|---|---|
| Datum | Den práce |
| Popis | Co bylo děláno |
| Hodiny | Hodiny a minuty (`1:20`) nebo desetinné hodiny (`1,5`) |
| Sazba | Hodinová sazba až na 6 desetinných míst, předvyplní se ze zakázky, lze přepsat |
| Celkem | Z přesných minut: `minuty × hodinová sazba / 60`, částka zaokrouhlená na haléře |

Přidejte řádky a výkaz uložte. Součet práce se přenáší jako jedna položka `1 ks × celková
cena práce`. Podrobný čas a sazby zůstávají ve výkazu.

Výkaz může používat **šablonu účtování výkazů** s paušálem a pásmy hodin. Šablony
spravujete na stránce `Prodej → Šablony výkazů`: bez skladu ji otevřete z **Ceníku**, se zapnutým
skladem je přímo v menu **Prodej**. Zobrazení
vyžaduje právo **Ceník** ke čtení; úprava a archivace vyžadují právo zápisu. Po výběru šablony se
v rekapitulaci zobrazí paušál a účtované hodiny podle pásem; období vyplňte jako měsíc
`RRRR-MM`. Tlačítkem **Připravit přenos** zařadíte účtovací položky k uložení;
po akci se zobrazí **Připraveno k uložení**, počet čekajících položek a jejich náhled
u položek faktury. Samotný přenos se provede až po uložení faktury. Při nahrazení
starší souhrnné položky ji vyberte v nabídce, jinak
by se mohla částka účtovat dvakrát. Propojené položky mají stabilní vazbu na výkaz a
na PDF odkazují na jeho podrobný rozpis. Při ukládání nepřeneseného nebo změněného
účtování se aplikace zeptá, zda chcete pokračovat bez aktualizace položek faktury.
Pokud už jste přenos připravili tlačítkem, další potvrzení se nezobrazuje. Nesoulad
výkazu a položek blokuje vystavení faktury; nejprve zkontrolujte výkaz a přeneste jej znovu.
Bez šablony zadejte sazbu pro každý řádek výkazu zvlášť.

Jednotlivý výkaz si uchovává vlastní kopii šablony. Změna firemní šablony tedy nemění
již uložený výkaz. Paušál se účtuje i při nulovém počtu hodin, nevyčerpané hodiny se
nepřevádějí do dalšího období a limit hodin platí samostatně pro každý výkaz/fakturu.
Popis položky může obsahovat `{nazev}` (název výkazu), `{zakazka}`, `{obdobi}`, `{limit}`,
`{od}`, `{do}` a `{hodiny}`.

Kopie faktury i hromadné vystavení převezmou cenové ujednání výkazu bez odpracovaného času
a období účtování posunou o tolik měsíců, o kolik se posunulo DUZP kopie. Účtování za
předchozí měsíc tak zůstane za předchozí měsíc.

Pokud uložené ujednání nejde vyhodnotit (například měna ujednání neodpovídá faktuře nebo
hodiny přesahují zahrnutý limit a chybí neomezené pásmo), detail faktury zobrazí varování
s důvodem a PDF vynechá cenovou rekapitulaci. Fakturu nelze vystavit ani odeslat ke schválení,
dokud výkaz neopravíte a rekapitulaci znovu nepřenesete.

Volby zobrazení výkazu určují také, zda zákazník v PDF, e-mailu ke schválení a na veřejném
odkazu uvidí hodiny, sazby a částky. Úprava šablony nebo její archivace neovlivní již
uložené výkazy; archivace zároveň zruší její předvolbu na zakázkách.

Čas lze zadat také přímo do množství fakturační položky s hodinovou jednotkou (`h`, `hod`,
`hod.`). Například `0:01` při sazbě 1 000 Kč/h znamená 16,67 Kč. Sazba `333,33333 Kč/h` při
60 hodinách dává 20 000 Kč. Stejný způsob zadávání podporují přijaté faktury a šablony
pravidelné fakturace.

Cenu za jednotku lze u každé položky zadat až na šest desetinných míst, ve výkazu práce
také sazbu. Ceník i skladová karta vedou ceny také na šest desetinných míst a do řádku
předvyplní cenu se všemi místy, která má. Cena v haléřích se všude ukazuje na dvě místa.

Uložené desetinné hodiny se při otevření ani uložení bez změny času nepřevádějí na celé
minuty. Například `0,33 h` zůstává `0,33 h`, nikoli 20 minut. Desetinné zadání, které
neodpovídá celým minutám, zachovává původní přesnost: dvě desetinná místa ve výkazu a tři u
množství fakturační položky. Pro přesné minutové účtování použijte zápis `H:MM`.

**Druhá strana PDF** má formát:

```
+--------------------------------------------------+
| Výkaz víceprací - faktura 2605001                |
|                                                  |
| Datum     Popis                Hod.  Sazba   Kč  |
| 03.05.    Konzultace strategie  2.0  1500   3000 |
| 04.05.    Code review           1.5  1500   2250 |
| ...                                              |
|                                                  |
| Celkem hodin: 12.5                               |
| Celkem k úhradě: 18 750 Kč                       |
+--------------------------------------------------+
```

**Zobrazení výkazu práce.** Ve výkazu v editoru faktury i v samostatném okně
**Výkaz** najdete volbu **Zobrazení výkazu práce**. Standardně přebírá nastavení firmy.
Po vypnutí **Použít výchozí nastavení firmy** nastavíte výjimku jen pro tuto fakturu:

- **Kompaktní řádky výkazu** zmenší písmo a odsazení tabulky stejně jako kompaktní položky faktury.
- Sloupce **Datum**, **Hodiny**, **Hodinová sazba** a **Částka** můžete zapínat samostatně.
  Popis činnosti zůstává vždy viditelný. Datum se tiskne jen tehdy, když je alespoň u jedné práce vyplněné.
- Vypnutí **Částky** skryje také peněžní součet práce; vypnutí **Hodin** skryje součet času.
  Pro výkaz pouze s popisem, datem a časem vypněte sazbu a částku.

Nastavení platí pro zobrazení práce v detailu faktury, přílohu faktury v PDF, samostatný schvalovací výkaz,
veřejný sledovací náhled i schvalovací stránku a rekapitulaci práce ve schvalovacím e-mailu.
Pokud některý otevřený výkaz skrývá hodiny nebo částku, veřejný náhled nezobrazuje
odpovídající společný součet napříč výkazy. Výkaz materiálu si ponechává vlastní tabulku.
Editor nadále ukazuje uložené údaje; skrytí výstupních sloupců nemění sazby, cenu práce
ani částku faktury a nenahrazuje oprávnění k finančním datům.

Pokud skrytí částky schová součet ve schvalovacím e-mailu, řádek materiálu v něm zůstává;
u výkazu jen s materiálem zůstává i součet k vyúčtování. Schvalovací stránka ukáže částku
u jednotlivých řádků práce jen u výkazu, u kterého je podoba změněná proti standardní.

Výchozí podobu nastavuje správce v **Firma → Nastavení** u voleb vzhledu PDF.
Změna výchozího nastavení se projeví u konceptů faktur bez vlastní výjimky. Výkazy už
vystavených faktur si ponechají dosavadní podobu i po přegenerování PDF; chcete-li ji
změnit, nastavte výjimku přímo ve výkazu. Zaškrtnutí dědění ve výkazu jeho výjimku zruší.

**Smazání výkazu.** V editoru klikněte na ikonu odpojit (řetěz). Položka faktury zůstane, ale
ztratí detailní rozpis.

### 15.9.7 Schvalování výkazu zákazníkem

Pokud má zakázka zapnuté **Vyžaduje schválení výkazu práce zákazníkem** (viz
[§ 19.5](19_Zakazky.md#195-krok-za-krokem-schvalovani-vykazu-zakaznikem)) a faktura obsahuje výkaz víceprací, faktura **nepůjde vystavit**,
dokud zákazník výkaz neschválí přes e-mailový odkaz. Po schválení se faktura **automaticky
vystaví a odešle**.

V detailu faktury se objeví:

- **Štítek stavu schválení** v hlavičce vedle stavu (Neurčeno / Vyžádán / Schválen / Zamítnut /
  Vypršel),
- tlačítko **Odeslat ke schválení** (vedle **Vystavit**, jen u konceptu),
- tlačítko **Test schválení** (v nabídce dalších akcí) - pošle zkušební e-mail na adresu
  dodavatele bez vygenerování reálného tokenu,
- sekce **Schválení výkazu zákazníkem** s detaily (datum žádosti, datum rozhodnutí, kdo
  rozhodl, případný důvod zamítnutí),
- tlačítko **Změnit stav** (jen správce) - ruční zásah pro případy schválení mimo systém
  (telefonem, e-mailem mimo aplikaci).

#### Průběh schválení

1. Vytvoříte **koncept faktury** s výkazem víceprací na zakázce, která vyžaduje schválení.
2. Kliknete na **Odeslat ke schválení**. Systém vygeneruje jednorázový bezpečný odkaz,
   vyrenderuje samostatné PDF jen výkazu a pošle e-mail s velkým červeným tlačítkem
   **Schválit vícepráce** na fakturační e-maily zakázky (jinak hlavní e-mail klienta).
3. Tlačítko **Vystavit** je nyní zablokované s nápovědou „Faktura nepůjde vystavit, dokud
   zákazník neschválí výkaz.“
4. Zákazník v e-mailu klikne na tlačítko a otevře se **veřejná schvalovací stránka** (bez
   přihlášení), kde vidí výpis víceprací.

   ![Schvalovací stránka pro zákazníka](img/09_schvalit_vykaz_prace.webp)

5. Vybere **Schválit** nebo **Zamítnout** (s povinným důvodem). Chrání ji CAPTCHA proti botům a
   e-mail rozhodujícího se uloží do auditu.
6. Po schválení se stav faktury přepne na **Schválen**, faktura se **automaticky vystaví**
   (přidělí se variabilní symbol, snapshoty) a **automaticky odešle** standardním procesem (na
   hlavní e-mail klienta a všechny fakturační e-maily zakázky).
7. Po zamítnutí se stav přepne na **Zamítnut**, důvod se uloží a faktura zůstává konceptem.
   Výkaz můžete upravit a poslat znovu ke schválení (vygeneruje se nový odkaz, předchozí
   ztrácí platnost).

#### Test schválení

Pro náhled e-mailu před ostrým odesláním klikněte na **Test schválení** v nabídce dalších
akcí. E-mail půjde **na adresu aktuálního dodavatele**, odkaz v něm vede na zástupnou stránku,
která nic neudělá. Slouží jen ke kontrole vzhledu.

#### Ruční změna stavu (správce)

Pokud zákazník schválil mimo systém (telefonem, e-mailem), správce může v sekci **Schválení
výkazu zákazníkem** kliknout na **Změnit stav** a vybrat:

<!-- cols: 24 76 -->
| Stav | Akce |
|---|---|
| **Neurčeno** | Reset: odkaz zruší, vymaže časové údaje. Vrátíte fakturu před žádost |
| **Schválen** | Faktura se okamžitě vystaví a odešle (jako kdyby zákazník schválil přes web) |
| **Zamítnut** | Uloží zápis o zamítnutí s povinným důvodem. Faktura zůstává konceptem |

> [!WARNING]
> Stav **Vyžádán** v nabídce chybí. Vede k němu jen tlačítko **Odeslat ke schválení**, které
> generuje odkaz a posílá e-mail. Ručně se nastavit nedá.

#### Bezpečnost

- **Odkaz je jednorázový** - po schválení nebo zamítnutí přestane platit. Druhé kliknutí na
  e-mailový odkaz vrátí „Tento odkaz byl již použit nebo není platný“.
- **Veřejná stránka je chráněná CAPTCHA** (Cloudflare Turnstile) proti botům a anonymnímu spamu.
- **Kontrola původu požadavku (Origin/CSRF) je pro veřejné koncové body vypnutá** - zákazník
  přijde z e-mailového klienta s prázdnou nebo cizí hlavičkou Origin. Proti botům chrání odkaz
  a CAPTCHA.
- **Auditní log** - každá akce (žádost, schválení, zamítnutí, reset) se zapíše do aktivity
  faktury včetně IP adresy a user-agenta.

### 15.9.8 Zálohová faktura a daňový doklad

Postup je v [§ 15.4](#154-krok-za-krokem-zalohova-faktura-a-danovy-doklad-k-ni). Po propojení
se na obou dokladech zobrazí křížový odkaz a tlačítko **Zrušit propojení**. Na daňový doklad se
doplní **odečet zálohy**, pokud byl nulový, nejvýše však do výše částky dokladu (aby „K úhradě“
nešlo do mínusu). Zaplacení se nemění. Propojená záloha (proforma) zároveň vypadne z
pohledávek a z faktur po splatnosti.

#### Zaúčtování zálohového cyklu (proforma, DDKP, vyúčtování)

Z pohledu [Účetního deníku](52_Ucetni_denik.md) fungují tři doklady zálohového cyklu takto:

- **Zaplacení zálohové (proforma) faktury** se zaúčtuje jako přijetí zálohy (MD 221 banka nebo
  211 pokladna / D 324 Přijaté zálohy), ne jako běžná pohledávka 311, protože proforma není
  daňový doklad. Viz [Banka](29_Banka.md) a [Pokladna](32_Pokladna.md).
- **Daňový doklad k přijaté platbě** (typ „Daňový doklad k platbě“, viz
  [§ 14.11.1](14_Faktury.md#14111-sloupce-seznamu)) se zaúčtuje **jen za DPH** (MD 324 / D 343),
  bez fiktivní pohledávky 311 a bez duplicitního výnosu 6xx (ten patří až finální faktuře).
- **Vyúčtovací (finální) faktura** navázaná na proformu (viz [§ 15.4.1](#1541-sparovat-uz-existujici-zalohu-a-konecnou-fakturu-zaloha-bez-ddkp))
  při zaúčtování automaticky doplní **zúčtovací řádek zálohy** (MD 324 / D 311) ve výši
  skutečně **přijaté** zálohy, ne nominální částky proformy, takže i částečně zaplacená nebo
  jinak vyrovnaná proforma se zúčtuje správně.

- **Zálohu s daňovým dokladem k platbě čerpanou postupně víc fakturami** a **víc záloh čerpaných
  jednou fakturou** (viz [§ 15.4.2](#1542-cerpat-zalohy-na-fakture-vic-zaloh-i-postupne-po-milnicich))
  zúčtuje faktura z každé zálohy jen ve výši základu, který z ní odečetla. Součet odpočtů všech
  faktur jedné zálohy nesmí přesáhnout její daňový doklad k platbě a úhrada zálohy musí být
  zaúčtovaná.

> [!WARNING]
> Mimo automatiku zůstává proforma **bez** daňového dokladu k platbě navázaná na **víc než
> jednu** vyúčtovací fakturu, vyúčtovací faktura s daňovým dokladem, která zálohu neodečítá
> nebo odečítá víc, než daňové doklady přiznaly, a postupné čerpání, ke kterému chybí
> zaúčtovaná úhrada zálohy. Částka zúčtování zálohy by nebyla jednoznačná, systém takový
> doklad automaticky nezaúčtuje a je potřeba dořešit ho ručním zápisem.

#### Záloha přijatá před otevřením knih

Při přechodu z jiného systému v průběhu roku mohou existovat zálohy, které odběratel zaplatil
a ke kterým jste vystavili daňový doklad k přijaté platbě ještě v předchozím systému. Daň
z nich je přiznaná a otevírací zápis nese na účtu 324 zbytek zálohy po dani. Bankovní pohyb
v MyÚčtu nemají a mít nemají. Taková záloha se eviduje jako **převzatá z počátečních stavů**:

1. Zálohovou fakturu založte s datem před otevřením knih a evidujte její úhradu (ruční úhrada
   s datem přijetí platby, také před otevřením knih).
2. Daňový doklad k platbě založte s jeho vlastním číslem a datem přijetí úplaty a vystavte ho.
   **Nezaúčtovávejte ho**, jeho daň už nese otevírací zápis.
3. Zálohovou fakturu i daňový doklad označte jako převzaté z počátečních stavů: v detailu
   dokladu **Další akce → Pokročilé → Převzato z počátečních stavů** a potvrďte. Doklad se tím
   naváže na nejbližší zaúčtovaný otevírací zápis po svém datu a v hlavičce dostane štítek
   **Převzato z počátečních stavů**. Akci vidí uživatel s právem zaúčtovat doklady ve firmě
   s podvojným účetnictvím. Zrušit ji jde na stejném místě (**Zrušit převzetí z počátečních
   stavů**). Integrace mohou použít REST API (`PUT /api/v1/invoices/{id}/opening-balance`,
   zrušení `DELETE`), přijaté doklady stejně (`/api/v1/purchase-invoices/{id}/opening-balance`).
4. Konečnou fakturu vystavte a zálohu na ní odečtěte jako obvykle (**Odečíst zálohu**).

Konečná faktura pak převzatý daňový doklad bere jako uplatněný a při zaúčtování doplní
MD 324 / D 311 do výše převzaté zálohy po dani daňového dokladu. V [Saldokontu](60_Saldokonto.md)
na účtu 324 je převzatá záloha otevřenou položkou proti počátečnímu stavu, dokud ji konečná
faktura nevyčerpá.

Za převzatou zálohu se počítá jen úhrada s datem před otevíracím zápisem, která neprošla bankou
ani pokladnou. Pozdější úhrady musí zaúčtovat banka nebo pokladna. Označit jde jen vystavený doklad
bez vlastního zápisu v deníku, datovaný před otevíracím zápisem, v otevřeném účetním období.
Převzatý daňový doklad zaúčtovat nejde. Označení nejde zrušit, když zálohu už čerpá konečná
faktura nebo je proti dokladu zaúčtovaná úhrada.

### 15.9.9 Storno vs. dobropis

Pokud zjistíte, že vystavená faktura je špatně:

- **Storno (interní)** - pouze interní označení, faktura zmizí ze statistik jako „neexistuje“.
  **Klientovi se nic neposílá.** Použijte, když jste fakturu ještě neposlali a nechcete ji v
  evidenci.
- **Dobropis (opravný daňový doklad)** - vystavíte nový doklad se zápornými položkami, který
  klientovi pošlete jako oficiální opravu. Účetně správné, ale vyžaduje, abyste s klientem
  komunikovali o tom, co a proč. Dobropis vztahující se k jiné faktuře vystavte přes **Storno /
  dobropis** v detailu té faktury, ne ručně. Dobropisy k jedné faktuře nesmí dohromady
  přesáhnout její částku. Počítají se vystavené dobropisy kromě stornovaných a porovnává se
  v měně faktury bez zaokrouhlení na celé koruny. Převzatý dobropis z jiného systému se
  nekontroluje, do součtu se ale počítá.
  Řádky se skladovou kartou se hlídají i podle množství: karta musí být na původní faktuře
  a dobropisy ji dohromady nesmí vrátit víc kusů, než faktura prodala (vratka z dobropisu
  by jinak naskladnila zboží, které se neprodalo). Balení se převádí na základní jednotku
  karty stejně jako na skladě. Řádky bez karty, například sleva, se řídí jen částkou.
- **Zjednodušený opravný daňový doklad** (§ 45 odst. 2 ZDPH) - dobropis k zjednodušenému
  dokladu odběratele, který vám není dostatečně znám (drobný zákazník bez adresy, viz
  [§ 18.3.1](18_Klienti.md#1831-drobny-zakaznik-bez-adresy)). Nemusí nést označení a DIČ
  odběratele ani rozdíl základu a daně; číslo původního dokladu, důvod opravy, rozdíl celkové
  částky a den doručení nese vždy.

> [!TIP]
> **Zaúčtování dobropisu.** Dobropis se do [Účetního deníku](52_Ucetni_denik.md) zaúčtuje
> automaticky stejně jako běžná faktura. Systém pozná opravný doklad (typ Dobropis, nebo
> záporná celková částka) a zápis automaticky **otočí strany MD/Dal** a použije absolutní
> částku, takže výsledný zápis je čitelný (kladné částky na správné straně), ne matoucí záporná
> čísla. Funguje stejně v CZK i v cizí měně.

**Zápočet dobropisu s fakturou.** V daňové evidenci se vystavený dobropis k faktuře, která ještě
není zaplacená, s ní automaticky započte: faktuře klesne **Zbývá uhradit** o částku dobropisu a
dobropis je vyrovnaný. Odběratel pak platí jen rozdíl a jeho platbu aplikace spáruje s bankou
podle zbytku. V platbách faktury se zápočet ukáže se zdrojem **Zápočet dobropisu**. V podvojném
účetnictví se vydaný dobropis automaticky nezapočítává, dobropis i faktura zůstávají na saldokontu
každý sám za sebe. Započíst je jde tlačítkem **Započíst s fakturou**, nebo zapnutím volby
`Nastavení`, záložka **Fakturace**, **Dobropis k nezaplacené faktuře hned započíst** (výchozí
vypnuto). S ní se vydaný dobropis započte při vystavení stejně jako tlačítkem, a stejná pravidla
níž platí. Volba se netýká přijatých dobropisů. Když zápočet nejde, dobropis se normálně vystaví
a zůstane k započtení nebo k vrácení peněz.

- Zápočet vzniká jen v plné výši dobropisu a jen tehdy, když ho zbytek faktury pokryje. Dobropis k
  už zaplacené faktuře zůstává k vrácení peněz jako dosud.
- V peněžním deníku daňové evidence je příjmem jen zaplacený zbytek. U plátce DPH se dělí na
  příjem a DPH podle faktury po odečtení dobropisu, ne poměrem celé faktury. Stornuje-li dobropis
  z faktury se sazbami 21 % a 0 % jen položku s 21 %, zbytek DPH nenese.
- Úhrada zaplacená ještě před zápočtem se dělí podle celé faktury a zápočet ji zpětně nemění, ani
  v uzavřeném roce. Rozdíl ukáže peněžní deník ke dni zápočtu řádkem **Oprava rozdělení dřívějších
  úhrad po zápočtu dobropisu** s nulovou částkou, který o rozdíl upraví daňový příjem a opačně DPH.
- V detailu dobropisu je odkaz na fakturu a tlačítko **Zrušit zápočet**. Když odběratel přesto
  zaplatí celou původní částku, spárování té platby zápočet zruší samo a dobropis se vrací k
  vrácení peněz. Dobropis vystavený dřív se dá započíst tlačítkem **Započíst s fakturou**.
- V podvojném účetnictví nejde započíst cizoměnový dobropis s jiným kurzem, než má faktura. Po
  zápočtu by na saldokontu zůstal kurzový rozdíl, který zápočet nezaúčtuje. Takový dobropis
  vraťte penězi, nebo ho započtěte s fakturou se stejným kurzem (viz níže).
- Zápočet proti účtu se u dobropisu nenabízí ani nepovolí. Dobropis je částka, kterou dlužíte
  vy, a vyrovnává se jen zápočtem s fakturou téhož partnera nebo vrácením peněz.
- Zápočet ani zápočet proti účtu se při párování banky nenabízí k navázání na pohyb. Pohyb se
  páruje se zbytkem, který odběratel skutečně platí.
- Zápočet není platba: v [peněžním deníku](74_Danova_evidence.md) se neobjeví, příjmem je až
  skutečně přijatý zbytek. DPH se nemění, dobropis je v evidenci DPH sám za sebe.

**Zápočet s jinou fakturou podle dohody o zápočtu.** Dobropis k už zaplacené faktuře jde v
podvojném účetnictví započíst i s jinou otevřenou fakturou téhož odběratele, typicky podle
písemné dohody o vzájemném zápočtu. V detailu dobropisu vyberte v poli **Faktura k zápočtu**
cílovou fakturu (nabídnou se jen otevřené faktury téhož partnera ve stejné měně a se zbytkem
alespoň ve výši dobropisu, opravovaná faktura je označená), zadejte **Datum dohody** a
potvrďte tlačítkem **Započíst**. Výchozí datum je datum vystavení dobropisu.

- Nic se neúčtuje. Dobropis i cílová faktura jsou na saldokontním účtu téhož partnera, zápočet
  je jen vyrovná. Od data dohody jsou v saldokontu oba doklady vyrovnané a uzávěrková kontrola
  K3 je posuzuje jako jednu skupinu s cílovou fakturou. Před datem dohody zůstávají otevřené.
- Vazba dobropisu na opravovanou fakturu zůstává beze změny, kontrolní hlášení i DPH se nemění.
- Zápočet se odmítne, když cílová faktura patří jinému partnerovi, má jinou měnu nebo kurz, je
  zaúčtovaná na jiném saldokontním účtu, nemá dost velký zbytek, když je datum dohody dřív než
  dobropis nebo faktura, nebo když padne do uzavřeného či zamčeného období. Ze stejného důvodu
  nejde v uzavřeném období zápočet ani zrušit.
- V daňové evidenci se dobropis započítává jen s opravovanou fakturou k datu vystavení.
- Totéž umí veřejné API (`POST /api/v1/invoices/{id}/credit-note-offset` s `target_invoice_id`
  a `offset_on`) a MCP nástroj `set_invoice_credit_note_offset`, který zápočet s jinou fakturou
  nebo k jinému datu provede až po potvrzení uživatele.

### 15.9.10 Výkaz materiálu

Vedle výkazu víceprací lze ke stejné faktuře vést i **výkaz materiálu**, samostatný rozpis
spotřebovaného materiálu, který se do faktury přenese jako **druhá souhrnná položka**
„Materiál“ (vedle položky „Práce“). Oba výkazy sdílí jeden výkaz faktury, tisknou se na **2.
stranu PDF** a schvalují se zákazníkem **zároveň** (viz [§ 15.9.7](#1597-schvalovani-vykazu-zakaznikem)).

Zatímco výkaz práce počítá *hodiny × sazba*, výkaz materiálu má místo hodin **množství a měrnou
jednotku** (výchozí „ks“) a **cenu za jednotku**, zadává se tedy ve stylu položek faktury.

Editor materiálu je na dvou místech (stejně jako výkaz práce):

- v **editoru faktury** v sekci **Výkaz materiálu** tlačítkem **Přidat výkaz materiálu**,
- v **detailu a seznamu faktur** tlačítkem **Výkaz**, v okně sekce Výkaz materiálu.

Dokud výkaz nemá žádný řádek, je sekce **zabalená** a rozbalíte ji tlačítkem **Přidat výkaz
materiálu**.

<!-- cols: 20 80 -->
| Pole | Význam |
|---|---|
| Popis | Co bylo dodáno (např. „Kabel UTP cat6“) |
| Množství | Desetinné číslo (počet kusů, metrů, kg, ...) |
| MJ | Měrná jednotka z číselníku (výchozí „ks“) |
| Cena/MJ | Jednotková cena až na šest desetinných míst - **bez DPH, nebo s DPH podle režimu faktury** (viz níže). PDF ukazuje víc než dvě místa jen u ceny, která je skutečně má |
| Celkem | Automaticky: množství × cena/MJ |

**Sazba DPH výkazu.** Každý výkaz nese **jednu sazbu DPH**. U účtování podle šablony
účtování výkazů ji přebírají všechny položky paušálu a pásem; bez šablony se přenese
jedna souhrnná položka. U výkazu práce je sazba volitelná, výchozí **21 %**. U výkazu materiálu je volitelná,
výchozí **12 %**. Sazbu vyberete v záhlaví příslušné sekce. Materiál a práce tak mohou mít
**různou sazbu DPH** na jednom dokladu, DPH se na faktuře rekapituluje správně po sazbách.

**Ceny s DPH a bez DPH.** Cena za jednotku se zadává v **cenové konvenci dokladu** (volba **Ceny
zadávám včetně DPH**, viz [§ 15.9.2](#1592-hlavicka)):

- režim **bez DPH** - zadáváte cenu/MJ bez DPH,
- režim **s DPH** - zadáváte cenu/MJ včetně DPH, DPH se dopočte koeficientem shora (§ 37 ZDPH).

Sazba DPH (12 %) a konvence ceny (s/bez) jsou **dvě nezávislé věci**: materiál má 12 % bez
ohledu na to, jestli cenu píšete s DPH nebo bez.

**PDF a schválení.** Pokud má výkaz materiálu aspoň jeden řádek, na **2. straně PDF faktury**
se pod tabulkou práce vytiskne i tabulka **Materiál** (popis, množství, MJ, cena/MJ, celkem).
Položka „Materiál“ ve faktuře je **proklik** na tuto tabulku (stejně jako položka práce). Ve
schvalovacím e-mailu i na schvalovací stránce zákazník vidí obě části a schvaluje je **najednou**.

### 15.9.11 Tipy

- Ctrl+S (macOS Cmd+S) kdykoli uloží rozpracovanou fakturu jako koncept.
- Enter v množství, ceně, slevě i částce celkem přejde na další řádek položek (za posledním přidá nový), viz
  [§ 15.9.3](#1593-polozky).
- Klonování zachová položky i výkaz víceprací, datum se aktualizuje na dnešní, popis položky
  posune měsíc.
- **Reverse charge** automaticky nastaví všechny položky na sazbu „RC“ (0 %) a v PDF přidá text
  „Daň přiznává odběratel“.

## 15.10 Související kapitoly

- [14. Faktury](14_Faktury.md) - seznam faktur a hromadné akce.
- [16. Faktura PDF](16_Faktura_PDF.md) - detail, PDF, odeslání a úhrady.
- [17. Pravidelná fakturace](17_Pravidelne_fakturace.md) - šablony opakovaných faktur.
- [19. Zakázky](19_Zakazky.md) - zakázky a schvalování výkazu.
- [32. Pokladna](32_Pokladna.md) - pokladní doklady k hotovostním fakturám.
- [52. Účetní deník](52_Ucetni_denik.md) - zaúčtování faktur.
