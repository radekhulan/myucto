# 23. Přijaté faktury (nákupy)

> Návod, jak do MyÚčta zadat doklady od dodavatelů, zkontrolovat jejich daňové
> zařazení, zaplatit je a zaúčtovat. Pro každého, kdo eviduje nákupy firmy: podnikatele,
> účetní i klienta, který předává doklady účetní.

## 23.1 Kdy to potřebujete

- Přišla vám faktura od dodavatele (e-mailem, poštou, v ISDOC) a chcete ji evidovat.
- Dodavatel poslal zálohovou fakturu a později vyúčtovací fakturu a nechcete počítat náklad dvakrát.
- Chcete zaplatit fakturu přes QR kód v mobilní bance, nebo označit, že je uhrazená.
- Potřebujete doklad zaúčtovat do účetního deníku.
- Účetní zpracovává doklady, které klienti nahráli do fronty příchozích dokladů.
- Faktura nemá správné daňové zařazení (odpočet DPH, daňová uznatelnost) a potřebujete ho opravit.

Přijaté faktury jsou doklady, které **dostáváte od dodavatelů**. Peníze z firmy odcházejí.
Oproti vystaveným fakturám se liší takto:

| | Vystavené faktury | Přijaté faktury |
|---|---|---|
| Směr peněz | klient platí vám (příjem) | vy platíte dodavateli (výdaj) |
| Protistrana | zákazník | dodavatel (stejný adresář firem, jiná role) |
| DPH | vybíráte výstupní DPH | odečítáte vstupní DPH |
| Číslování | vaše řada, například `2605001` | číslo dodavatele z originálu a navíc vaše interní číslo, například `PF2605001` (viz [§ 23.11.5](#23115-povinna-pole)) |
| Průběh | koncept → vystavená → odeslaná → zaplacená | koncept → přijatá → zaúčtovaná → uhrazená |
| Schvalování a odesílání | ano, klient potvrdí | ne, doklad jen evidujete |

### 23.1.1 Opakující se agenda

<!-- cols: 26 44 30 -->
| Kdy | Co udělat | Kde v aplikaci |
|---|---|---|
| průběžně | Zadat nově došlé faktury | `Nákup → Přijaté faktury`, postup v [§ 23.3](#233-krok-za-krokem-zadat-prijatou-fakturu) |
| průběžně | Zpracovat doklady z fronty (portál, e-mail) | `Nákup → Příchozí doklady`, postup v [§ 23.5](#235-krok-za-krokem-zpracovat-prichozi-doklady) |
| jednou | Nastavit načítání faktur z e-mailové schránky | `Nákup → Doklady z e-mailu`, postup v [§ 23.11.26](#231126-doklady-z-e-mailu) |
| před splatností | Zaplatit faktury, hromadně nebo přes QR | [§ 23.6](#236-krok-za-krokem-zaplatit-fakturu), hromadně [Platební příkazy](26_Platebni_prikazy.md) |
| po přijetí a uhrazení | Zaúčtovat doklady do deníku | detail faktury nebo seznam, postup v [§ 23.7](#237-krok-za-krokem-zauctovat-fakturu) |
| po uzávěrce měsíce | Předat doklady účetní | [Export přijatých](24_Export_prijatych.md) |

### Filtry podkladů

V **Filtrech** seznamu přijatých faktur jsou dva nezávislé výběry:

| Filtr | Co kontroluje |
|---|---|
| **PDF / sken** | Uložené PDF či nahranou fotku, včetně dostupných PDF a obrázků v připojených Dokumentech. |
| **ISDOC / XML** | Archivovaný zdroj importu: ISDOC, ISDOCX, Pohoda XML nebo iDoklad/Fakturoid JSON. |

Oba nabízejí vše, přiložen a chybí. Lze je kombinovat s rokem,
dodavatelem a dalšími filtry a uložit do pohledu. Například **PDF / sken: chybí**
a **ISDOC / XML: přiložen** vyhledá importované faktury bez vizuálního podkladu.

Filtry kontrolují přítomnost podkladu v aplikaci, nikoli jeho obsah nebo pravost;
připojeným PDF může být i smlouva či dodací list. Neověřují fyzickou dostupnost
souboru na disku. Dokumenty v koši nebo bez oprávnění k zobrazení se nezapočítávají.
Bez práva číst Dokumenty se vizuální podklad počítá jen z vlastního archivu faktury.
Vlastní tiskové PDF vytvořené myÚčtem ani soubory v externím archivu se nepočítají.
PDF ve zdrojovém archivu patří pouze mezi vizuální podklady; libovolné XML
připojené v Dokumentech nenahrazuje strukturovaný zdroj importu.
Přílohy jsou volitelné a **Chybí** neznamená chybu účetního dokladu.

## 23.2 Než začnete

- **Dodavatel v adresáři.** Můžete ho vybrat ze seznamu, nebo založit přímo ve formuláři
  z ARES podle IČO (viz [Klienti](18_Klienti.md)).
- **Oprávnění.** Nabídka `Nákup → Příchozí doklady` vyžaduje oprávnění k příchozím dokladům,
  **AI import** oprávnění k AI vytěžování přijatých faktur. Klientovi jej musí správce povolit také v AI nastavení firmy;
  firma musí mít nastaveného aktivního poskytovatele AI a zbývající měsíční limit klientských pokusů o vytěžení přijatých dokladů. Čerpání vidíte před
  nahráním; počítá se i chyba, duplicita a strukturovaný doklad, pokusy se nevracejí. Model volí účetní. Podrobný postup je v [AI extrakci](25_AI_extrakce.md).
  Zaúčtovat smí jen administrátor nebo účetní.
- **Podvojné účetnictví.** Tlačítko **Zaúčtovat** a filtr **Zaúčtování** vidí jen firmy v režimu podvojného účetnictví.
- **Pokladna.** Platbu hotově z editoru nabídne aplikace jen tehdy, když máte založenou korunovou pokladnu
  (viz [Pokladna](32_Pokladna.md)).
- **Kurz.** U faktury v cizí měně potřebujete kurz k rozhodnému dni. Aplikace ho umí načíst z ČNB.

> [!TIP]
> Samostatné kapitoly k nákupní agendě: [Export přijatých faktur](24_Export_prijatych.md)
> (naše PDF, ISDOC, Pohoda) a [AI extrakce](25_AI_extrakce.md) (import z PDF přes nastaveného poskytovatele AI).

## 23.3 Krok za krokem: zadat přijatou fakturu

### 23.3.1 Z ISDOC, ISDOCX nebo PDF s vloženým ISDOC

1. Otevřete `Nákup → Přijaté faktury` a klikněte na **+ Nová přijatá faktura**.
2. Přetáhněte soubor ISDOC, ISDOCX nebo PDF/A-3 s vloženým ISDOC do **drag and drop zóny** nad formulářem.
3. Aplikace soubor zpracuje bez AI, ověří IČO odběratele, najde nebo založí dodavatele a otevře
   předvyplněný koncept včetně položek, DPH a platebních údajů.
4. Zkontrolujte údaje a uložte.

**Jak poznáte, že je hotovo:** faktura je v seznamu ve stavu **Koncept** a v hlavičce detailu je
štítek **ISDOC** (strojově čitelný originál se uchová jako důkazní stopa).

### Kopírování přijaté faktury

V detailu faktury nebo v nabídce **…** v řádku seznamu zvolte **Kopírovat**. Formulář přenese dodavatele, položky a způsob zadání jejich cen. Datum vystavení se nastaví na dnešek. Před uložením doplňte číslo dokladu dodavatele a zkontrolujte variabilní symbol, DUZP, datum přijetí a platební údaje. Uložený koncept přijměte a zaúčtujte jako nový doklad. Originální soubor, přílohy, úhrady, párování a vazby na zálohy nebo opravovaný doklad patří k původní faktuře.

### 23.3.2 Z běžného PDF nebo fotky

1. Otevřete `Nákup → Přijaté faktury` a klikněte na **+ Nová přijatá faktura**.
2. Přetáhněte PDF nebo fotku (JPG, PNG, WEBP, HEIC) do zóny nad formulářem. Soubor se připraví jako příloha.
3. Vyplňte povinná pole (viz [§ 23.11.5](#23115-povinna-pole)): **Dodavatel**, **Číslo dokladu dodavatele**, **Typ dokladu**,
   **Datum vystavení**, **DUZP**, **Splatnost**, **Měna faktury**.
4. Přidejte položky tlačítkem **+ Přidat položku**. Souhrn dole se přepočítá sám. Koncept
   lze uložit i bez položek a doplnit později.
5. Uložte. Originál se po prvním uložení automaticky archivuje mimo webroot.

Pro nestrukturované PDF můžete podle oprávnění použít také [AI extrakci](25_AI_extrakce.md).
Klient s právem předávat doklady může místo opisování kliknout na **Uložit a předat účetní**:
originál se jedním krokem uloží do podatelny a objeví se účetní v Příchozích dokladech.

**Jak poznáte, že je hotovo:** faktura je v seznamu ve stavu **Koncept** a PDF je dostupné v detailu
v sekci **Originální PDF od dodavatele**.

> [!TIP]
> ISDOC a ISDOCX se importuje jen při zakládání nové faktury. Dropzone na detailu nebo v editoru existující
> faktury slouží jen k doplnění PDF nebo fotografie, jinak by strukturovaný doklad založil druhou fakturu.

### 23.3.3 Faktura v cizí měně

1. V editoru vyberte **Měnu faktury**.
2. Klikněte na **Načíst z ČNB**. Načte se denní kurz k rozhodnému dni dokladu.
3. Pokud platíte z účtu v jiné měně než je faktura, klikněte na **Platba v jiné měně než měna faktury**
   a vyplňte měnu účtu, kurz a skutečně odeslanou částku (viz [§ 23.11.8](#23118-platba-v-jine-mene-multi-currency)).

**Jak poznáte, že je hotovo:** u faktury je vyplněný kurz k DUZP.

## 23.4 Krok za krokem: zkontrolovat daňové zařazení a přijmout doklad

1. Otevřete koncept a v boxu **Klasifikace** zkontrolujte **Nárok na odpočet DPH**
   (**Plný nárok**, **Bez nároku na odpočet**, **Krácený nárok (poměrný §75)**, **Krácený koeficientem (§76)**)
   a **Daňově uznatelný náklad**.
2. Pokud je dodavatel neplátce, nastavte přepínač **Dodavatel je plátce DPH** podle skutečnosti.
   Aplikace ho vyplní podle ARES a VIES, u neplátce nastaví **Bez nároku na odpočet**.
   Tlačítko **ARES** (u zahraničního dodavatele bez IČO **VIES**) vedle výběru dodavatele porovná
   jeho kartu s registrem a zaškrtnuté rozdíly (název, adresa, IČO, DIČ, plátcovství DPH) uloží
   do karty. Změněné plátcovství se promítne i do rozpracovaného dokladu.
3. Je-li doklad v režimu přenesené daňové povinnosti, zaškrtněte **Reverse charge** a postupujte podle
   [§ 23.11.10](#231110-reverse-charge-z-eu-porizeni-zbozi-vs-sluzba).
4. U položek vyberte **Druh nákladu** (**Služba**, **Materiál**, **Drobný majetek**, **Drobný nehmotný majetek**,
   **Dlouhodobý majetek**). Šipka za druhem nákladu rozbalí podrobnosti položky: **Účet položky**, **Členění DPH**, **Kód zboží dodavatele** a **EAN**. Podle kódu a EAN se řádek páruje se skladovou kartou, špatně přečtený údaj tu opravíte. EAN s chybnou kontrolní číslicí se neuloží.
   Do výkazů DPH jde členění položky. Liší-li se od hlavičky, je to u položky vidět a u hlavičky se nabídne
   **Použít na všechny položky**; změna hlavičky sama položky nepřepíše. Je-li doklad **Bez nároku na odpočet**,
   ukazuje položka u kódu „bez nároku podle hlavičky" a do DPH nejde; kód s nárokem (40, 41) u ní editor označí jako
   rozpor. Má-li hlavička kód bez nároku (42, Mimo předmět), převezme ho každá položka bez vlastního kódu.
5. V boxu **Rekapitulace DPH** zkontrolujte základ a daň za každou sazbu. Pokud doklad dodavatele
   uvádí kvůli zaokrouhlení jiné částky, přepište je podle dokladu.
6. V detailu klikněte na **Označit jako přijaté**.

**Jak poznáte, že je hotovo:** faktura má stav **Přijatá**, dostala vaše interní číslo a nelze ji už
upravit bez administrátorského zásahu.

> [!WARNING]
> Přechod **Přijatá → Zaúčtovaná** je zablokovaný, dokud doklad nemá vyplněné DUZP. Bez DUZP by se doklad
> dostal do podkladů DPH s nejistým obdobím.

## 23.5 Krok za krokem: zpracovat příchozí doklady

1. Otevřete `Nákup → Příchozí doklady`. Stránka je pracovní fronta účetní. Klient sem nechodí, doklady předává v `Dokumenty → Předat doklady účetní` a odtud se objeví tady.
2. Doklady do fronty dostanete z klientského portálu, e-mailem nebo je nahrajete sami tlačítkem **Nahrát do fronty**. Vedle něj je tlačítko **Vyfotit**: na telefonu a tabletu vyfotí doklad fotoaparátem, na počítači s připojenou kamerou otevře živý náhled z webkamery (bez kamery se tlačítko na počítači neukáže). Na fotce doklad najde a navrhne ořez (rohy jdou v náhledu posunout, ořez jde vypnout a nahrát celou fotku), doklad narovná a zmenší (zhruba do 150 kB) a po potvrzení ho nahraje stejně jako ostatní soubory. Ořez i zmenšení proběhnou v prohlížeči, fotka nikam jinam neodchází. Nejlépe se doklad najde na tmavém podkladu. Stejné tlačítko je u nahrání přílohy v editoru nové přijaté faktury. Stejná obrazovka s návrhem ořezu se otevře i na fotku, kterou vyberete ze souborů nebo přetáhnete do nahrávacího pole — ořez v ní jde vypnout a nahrát celou fotku. U více fotek najednou nabídne **Přeskočit ořez u ostatních**, které zbývající fotky nahraje beze změny. Na počítači se při výběru více než tří fotek ořez nenabízí.
3. U dokladu zvolte, jak ho zpracovat: vytěžit přes ISDOC nebo AI, přepsat ručně, odmítnout, nebo klienta požádat o náhradu.
   Zaškrtnutím **Načíst bez položek** před vytěžením dostane AI vytěžený doklad jen jeden řádek na sazbu DPH
   (viz [§ 25.4](25_AI_extrakce.md#254-krok-za-krokem-importovat-prijate-faktury-z-pdf)).
4. Patří-li doklad jiné vaší firmě, klikněte na **Přesunout do …** u navržené firmy, nebo na **Přesunout do jiné firmy** a firmu vyberte.
5. Pro více dokladů najednou je zaškrtněte a použijte hromadnou akci, například **Vytěžit označené**.
   Hromadné vytěžení přeskočí doklady, u kterých předchozí pokus nenašel použitelné údaje, narazil na jinou firmu,
   nejasné strany nebo změněné částky existující faktury. Otevřete je jednotlivě a zkontrolujte důvod. Vytěžení můžete
   ručně zopakovat. Při dočasném výpadku poskytovatele lze použít i další hromadný pokus.

Originál vybraného dokladu je vedle údajů o dokladu. Tlačítkem **Skrýt originál** ho schováte; umístění a šířku nastavíte stejně jako v editoru faktury (viz [§ 23.11.4](#23114-nahrani-dokladu-drag-and-drop-isdoc-a-limity)).

**Jak poznáte, že je hotovo:** z dokladu vznikl koncept přijaté faktury a originál se přesunul do archivu
(složka **Příchozí doklady / Archiv / rok / měsíc**).

Doklad zůstane konceptem, dokud ho nepřijmete. Nese-li vytěžení varování (například přenesená daňová
povinnost, doklad podle textu už uhrazený nebo dodavatel neplátce DPH), otevře se nejdřív kontrola
vytěžení a teprve po ní editor.

Pokud se vytěžení nedokončí (například se přeruší spojení), vrátí se doklad po 10 minutách mezi čekající
s upozorněním, že zpracování bylo přerušeno. Pak ho vytěžte znovu, nebo smažte z fronty.

Podrobnosti o frontě, hromadných akcích a odmítnutí jsou v [§ 23.11.3](#23113-prichozi-doklady).

## 23.6 Krok za krokem: zaplatit fakturu

### 23.6.1 Přes QR kód v mobilní bance

1. Otevřete detail nezaplacené faktury s kladnou částkou k úhradě.
2. Klikněte na **Zaplatit pomocí QR**.
3. Naskenujte kód v mobilní bankovní aplikaci a platbu potvrďte.
4. Pokud aplikace nezná účet dodavatele, klikněte na **Rozpoznat účet z faktury**, nebo **Zadat účet ručně**.

**Jak poznáte, že je hotovo:** QR platba je zobrazená se správným účtem, částkou a variabilním symbolem.
Fakturu pak označíte jako uhrazenou až po provedení platby.

### 23.6.2 Označit fakturu jako uhrazenou

1. V detailu klikněte na **Označit jako uhrazené**.
2. V okně zvolte **datum úhrady** (předvyplněno dnešním dnem) a **Způsob úhrady**: **Evidenčně**,
   **Pokladnou**, nebo **Zápočtem** proti zvolenému účtu (viz [§ 23.11.15](#231115-zpusoby-uhrady-prijate-faktury)).
3. Potvrďte.

**Jak poznáte, že je hotovo:** faktura má stav **Uhrazená**, nebo (u částečného zápočtu) vidíte
v detailu pod **K úhradě** částky **Uhrazeno** a **Zbývá uhradit**.

### 23.6.3 Hromadná platba

Více faktur zaplatíte najednou. V seznamu je zaškrtněte a klikněte na **Do příkazu k úhradě**. Postup je
v kapitole [Platební příkazy](26_Platebni_prikazy.md).

### 23.6.4 Platba hotově z pokladny z editoru

1. V editoru faktury nastavte pole **Způsob úhrady** na **Hotově**.
2. Vyberte **Pokladnu**.
3. Uložte fakturu, nebo ji převeďte do stavu **Přijatá**.

**Jak poznáte, že je hotovo:** faktura je ve stavu **Uhrazená** a v pokladně vznikl výdajový doklad
(viz [§ 23.11.13](#231113-zpusob-uhrady-a-platba-hotove-z-pokladny)).

### 23.6.5 Hromadná úhrada z pokladny

V seznamu přijatých faktur označte hotově zaplacené doklady a klikněte na **Uhradit z pokladny**. Vyberte korunovou pokladnu, ověřte datum a zůstatky. Potvrďte jen skutečně zaplacené částky. Pro každou fakturu se vystaví vlastní VPD s vazbou na fakturu a dostupným skenem. Přijetí konceptu může nejdříve vyžádat schválení. Doklad předaný ke schválení zůstane bez úhrady.

U načtené dávky otevřete **Pokladna pro načtené doklady**. Pro dosud nepřijatý paragon můžete místo úhrady zvolit samostatný nákup. Přečtěte si [postup a rozdíly obou voleb](32_Pokladna.md#3291-ai-uctenky-a-hromadna-uhrada-z-pokladny).

## 23.7 Krok za krokem: zaúčtovat fakturu

1. Otevřete detail faktury ve stavu přijatá, zaúčtovaná nebo uhrazená.
2. Klikněte na **Zaúčtovat** a zkontrolujte návrh kontace a **Datum zápisu**. Výchozí je DUZP, případně datum vystavení.
   Pokud účetní případ patří k jinému datu, zadejte je a klikněte na **Přepočítat náhled**. Datum se použije pro zápis do deníku.
   Po kontrole návrhu klikněte na **Zaúčtovat**. Pro zvolené datum platí zámek účetního období.
3. Pro více dokladů označte faktury v seznamu a klikněte na **Zaúčtovat (N)**.

**Jak poznáte, že je hotovo:** u faktury je účetní ikona **Zaúčtováno** (datum je v tooltipu)
a funguje proklik **Zobrazit v deníku**.

Box **Náhled zápisu** pod položkami a pole Předkontace a Protiúčet na řádku vidí uživatel s právem zaúčtovat. Je-li na instalaci zapnutá volba
**Uložit a zaúčtovat** (viz [§ 23.11.18](#231118-zauctovani-do-deniku-a-tlacitko-zauctovat)), zaúčtujete rovnou z editoru
tlačítkem **Uložit a zaúčtovat**; koncept se při tom zároveň přijme. Jinak doklad uložte a zaúčtujte z detailu.

Tlačítko se u dokladu typu **Záloha** nezobrazuje: zálohová výzva není účetní předpis, účtuje se
až její skutečná úhrada. Kromě ručního zaúčtování lze zapnout automatické zaúčtování při přijetí
(viz [§ 96.11](96_Nastaveni.md#969-krok-za-krokem-automaticke-uctovani)).

Pokud zaúčtování selže, ukáže aplikace hlášku (chybějící kurz, uzavřené období, nevyvážený zápis,
chybějící účet v osnově). Tabulka hlášek je v [§ 16.1.3](16_Faktura_PDF.md#16103-zauctovani-do-deniku).

### 23.7.1 Hromadné akce

Lišta výběru u spodního okraje obrazovky ukazuje za počtem zaškrtnutých faktur jejich součet
**bez DPH** a **s DPH**, za každou měnu zvlášť. Dobropisy se záporným znaménkem se odečítají,
stornované doklady se nesčítají. Na telefonu je součet v nabídce tlačítka **Akce**.

Mnoho přijatých faktur najednou změníte z nabídky **…** v záhlaví seznamu, položka
**Hromadné akce** (se zaškrtnutými fakturami i v liště výběru dole). Akce pracuje s vybranými
fakturami, nebo se všemi podle filtru seznamu, nejvýš s 500 doklady. Umí nastavit dimenze
(například středisko všem fakturám jednoho dodavatele, s volbou přepsat, jen kde je prázdné,
nebo vymazat), změnit předkontaci položek a doklady znovu zaúčtovat, přeúčtovat účet v jejich
zápisech a smazat koncepty. Vždy nejdřív proběhne běh nanečisto, provedení jde (kromě smazání)
vrátit. Postup je v [§ 52.8.2](52_Ucetni_denik.md#5282-krok-za-krokem-hromadne-akce-v-seznamech),
pravidla a oprávnění v [§ 52.14.18](52_Ucetni_denik.md#521418-hromadne-akce-v-seznamech).

Členění DPH položek (například správní poplatek na kód `mimo` nebo `42`) změníte operací
**Změnit členění DPH**, u vybraných položek napříč doklady v režimu **Položky dokladů**. Samotný
kód se mění opravou DPH zařazení bez storna ([§ 23.11.24](#231124-oprava-dph-zarazeni-bez-storna)),
doklady v podaném období DPH a doklady s rozpisem DPH se vynechají. Postup je
v [§ 52.8.3](52_Ucetni_denik.md#5283-krok-za-krokem-cleneni-dph-a-polozky-dokladu).

## 23.8 Krok za krokem: spárovat zálohu s vyúčtovací fakturou

Dělejte to, když vám dodavatel poslal nejdřív zálohovou fakturu a po zaplacení vyúčtovací (finální) fakturu.
Bez propojení by se náklad počítal dvakrát.

1. Otevřete detail **finální** faktury.
2. V boxu **Zálohová faktura** klikněte na **Spárovat se zálohou** a vyberte zálohu od stejného dodavatele.
3. Nevyúčtovanou zálohu můžete spárovat i z jejího detailu tlačítkem **Spárovat s fakturou**.

**Jak poznáte, že je hotovo:** v boxu je seznam navázaných záloh, u každé odkaz a tlačítko **Odpojit**. V detailu
zálohy vidíte, kterou fakturou je vyúčtována.

Vyúčtovává-li finální faktura víc záloh téhož dodavatele (třeba roční vyúčtování energií s měsíčními zálohami),
klikněte v boxu na **Přidat zálohu** a vyberte další. Navázané zálohy zůstávají, **Odpojit** zruší vazbu jen
u jedné z nich.

Čerpá-li **jednu zálohu víc faktur** (předplacený kredit čerpaný měsíčními fakturami, měsíční vyúčtování z jedné
zálohy), navažte na zálohu každou fakturu stejně: v detailu faktury **Spárovat se zálohou**, nebo v detailu zálohy
**Čerpat další fakturou**. Další faktura čerpá jen zbytek zálohy a zbytek vidíte v detailu zálohy i v nabídce záloh.
Záloha bez daňového dokladu k platbě se čerpá nejvýš do částky faktury, zálohu s DDKP odečítá každá faktura
odpočtovými řádky za svou část ([§ 23.8.1](#2381-vyuctovani-zalohy-ke-ktere-dodavatel-vystavil-danovy-doklad-k-platbe)).

Pokud se doplatí záloha se stávající vazbou, MyÚčto přepočte automaticky určenou uhrazenou zálohu
a částku k úhradě finální faktury. Ručně zadaná částka a starší nenulový odpočet bez informace
o původu zůstávají. U zaúčtované faktury se tento dopočet provede po úspěšném dorovnání deníku.
Jestliže se úhrada týká pozdějšího účetního období nebo uzamčený zápis nejde upravit, zkontrolujte
upozornění u zúčtování a dořešte účetní zápis před další úhradou. Při obnově stornované faktury
se znovu uplatní nejvýš část zálohy, kterou mezitím nevyčerpala jiná faktura.

Zálohu můžete navázat i na fakturu, která už je zaúčtovaná. MyÚčto do jejího zápisu doplní zúčtování uhrazené zálohy
(MD 321 / D 314) a podle zbývající částky srovná stav uhrazení. Pokud to nejde, například proto, že úhrada zálohy
spadá do pozdějšího účetního období, vazba zůstane a aplikace na chybějící zúčtování upozorní. Zápis faktury pak
zkontrolujte a zálohu zúčtujte interním dokladem. Odpojíte-li zálohu, faktura, kterou už nic jiného nekryje, se vrátí
mezi neuhrazené.

Zálohu vyúčtovává jen doklad druhu **Faktura**. K účtence ani dobropisu ji navázat nejde a fakturu s navázanou zálohou
na ně nezměníte, dokud vazbu nezrušíte.

U propojení převzatého z jiného programu může detail zálohy započíst doložený odpočet z původního
živého předpisu, ať zálohu vede na účtu 314, nebo na účtech záloh na majetek a zásoby (051, 052, 053,
151, 152, 153). Deník ani původní propojení se tím nemění a stejná část zálohy se nenabídne
další faktuře. U cizí měny doloží čerpání pouze částky v měně zálohy zachované v deníku.

Faktura převzatá už po odpočtu zálohy zůstane k úhradě v celé výši doplatku, i když úhradu zálohy
spárujete nebo zálohu navážete až v MyÚčtu. U faktury převzaté v plné ceně se po úhradě zálohy odečte
částka, kterou nese převzatý zápis; stav faktury převzaté jako uhrazené úhrada zálohy nemění.

Zápis někdy nedokládá, kolik ze zálohy faktura odečetla: cizí měna bez částek v měně zálohy, jeden zápis
odečítající víc záloh nebo účtovaný na víc účtů závazku, záloha s daňovým dokladem k platbě. Detail zálohy
na to upozorní a částka se sama nedopočítá. Zbytek zálohy ověřte podle dokladů:

- Zálohu s daňovým dokladem k platbě a zálohu z počátečních stavů k další faktuře propojte a v odpočtovém
  řádku zadejte jen částku, která opravdu zbývá. DPH zálohy se tak neuplatní dvakrát.
- Ostatní zálohy k další faktuře propojit nejde. Fakturu zaúčtujte v plné výši a zbytek zálohy u ní
  odečtěte úhradou způsobem **Zápočet proti účtu**. Zvolte účet, na kterém zálohu vedete (zpravidla 314).
  Sníží se tím částka k úhradě i závazek v deníku. U faktury v cizí měně se závazek odúčtuje jejím kurzem;
  liší-li se od kurzu zálohy, zůstane na účtu zálohy kurzový rozdíl k doúčtování.

Neodpovídá-li částka k úhradě převzaté faktury závazku v jejím zápisu, nebo to zápis nedokládá, upozorní na to
detail faktury. Částku, kterou prokazatelně doplnilo propojení, srovná aktualizace sama. Ostatní faktury vypíše správci
serveru příkaz `php api/bin/backfill-linked-advance-amount.php --taken-over`. Podle dokladů ověřte, kolik uhrazené
zálohy má faktura odečítat (u faktury převzaté už po odpočtu nic), a částku zadejte přes
`--final=ID --advance=ČÁSTKA --apply`. Upozornění tím u faktury zmizí, zadaná částka se už sama nezmění a převzatý účetní
zápis zůstane, jak je. U zálohy upozornění zůstane, je-li ověřená částka nula: kolik z ní faktura odečetla, tím doložené není.

Zálohy můžete navázat i přímo v editoru finální faktury: v boxu pod druhem dokladu klikněte na **Spárovat se zálohou**,
další přidáte tlačítkem **Přidat zálohu**. U nové faktury se vazby uloží spolu s dokladem.

Nabídka záloh u každé ukazuje druh dokladu (**Záloha**, nebo **Daňový doklad k platbě**), u zálohy čísla jejích DDKP,
způsob odpočtu a zbytek k čerpání. Samostatný daňový doklad k platbě (nákup kartou bez zálohové faktury) se nabízí,
jen když ho ještě nic nevyúčtovalo a dodavatel nemá zálohovou fakturu bez DDKP na stejnou částku: takový DDKP k ní
patří a faktura odečte zálohu. Opravný (záporný) DDKP se k odečtení nenabízí.

Pravidla propojení a jejich dopad na náklady, daň a DPH jsou v [§ 23.11.16](#231116-propojeni-zalohy-s-vyuctovaci-fakturou-proti-dvojimu-zapocteni).

### 23.8.1 Vyúčtování zálohy, ke které dodavatel vystavil daňový doklad k platbě

Dělejte to, když jste zálohu zaplatili, dodavatel k ní vystavil daňový doklad k přijaté platbě (DDKP) a pak poslal
konečnou fakturu, která zálohu odečítá. DPH ze zálohy jste uplatnili už z DDKP, konečná faktura proto smí do přiznání
přinést jen rozdíl.

1. Zadejte zálohovou fakturu, zaplaťte ji z banky nebo pokladny (zaúčtuje se na 314) a zadejte k ní DDKP s vazbou
   na zálohu (typ dokladu *Daňový doklad k platbě*). DDKP zaúčtujte. DDKP bez vazby navážete na zálohu podle
   [§ 23.8.2](#2382-navazani-danoveho-dokladu-k-platbe-na-zalohu).
2. Zadejte konečnou fakturu tak, jak ji poslal dodavatel, tedy položky plnění v plné výši.
3. Navažte ji na zálohu (**Spárovat se zálohou** v editoru nebo v detailu).
4. U zálohy zkontrolujte částku **Odečíst s DPH**. Předvyplněný je zbytek zálohy, nejvýš částka faktury (u vyúčtování
   s přeplatkem celý zbytek). Zadejte částku, kterou zálohu odečítá doklad dodavatele: odečítá-li celou zálohu
   i s přeplatkem, zadejte celý zbytek.
5. Klikněte na **Doplnit odpočet zálohy z DDKP**. Aplikace přidá záporné řádky se základem a daní, označené jako
   **Odpočet zálohy**: při odečtu celé zálohy za každý DDKP a sazbu DPH, při odečtu části za každou sazbu DPH
   v poměru DDKP. Částky porovnejte s odpočtem zálohy na dokladu dodavatele.
6. Doklad uložte a zaúčtujte.

Když faktura vyúčtovává víc záloh, nabídka **Doplnit odpočet zálohy z DDKP** je u každé zálohy s DDKP zvlášť
a tlačítko **Vložit odpočty všech záloh** je doplní najednou, každou s předvyplněnou částkou. Každý odpočtový řádek
nese číslo své zálohy.
Záloha bez DDKP odpočtový řádek nemá: faktura ji odečte v hlavičce jako **Uhrazenou zálohu**.
Výjimkou je záloha z počátečních stavů, jejíž DDKP i úhrada proběhly v předchozím programu a DPH z ní je uplatněná:
odečte se odpočtovým řádkem s DPH dopočtenou ze sazby na záloze (nebo ze základní sazby), stejně jako ji uvádí doklad
dodavatele, a to celá i jen zčásti (tlačítko **Doplnit odpočet zálohy s DPH**). Za zálohu z počátečních stavů se
považuje záloha navázaná na otevírací zápis a také uhrazená záloha s datem před začátkem účetnictví v MyÚčtu, kterou
MyÚčto nemá spárovanou s bankou ani pokladnou a nemá k ní DDKP, pokud firma i dodavatel byli k jejímu datu plátci
DPH (typicky zálohy převzaté převodem z POHODY, Money S3 a dalších programů). Editor ji u zálohy označí. Pokud jste
DPH z takové zálohy výjimečně neuplatnili, odpočet nevkládejte a vyúčtování zálohy zaúčtujte ručně.

**Jak poznáte, že je hotovo:** faktura má celkovou částku po odečtu zálohy (při přeplatku zápornou), **Uhrazená záloha**
v hlavičce je nulová a zápis v deníku obsahuje náklad za plnění, DPH faktury (MD 343), vrácení DPH z DDKP (D 343)
a zúčtování zbytku zálohy (MD 321 / D 314). Účet 314 zálohy skončí na nule. V přiznání k DPH a v kontrolním hlášení
je za období konečné faktury jen rozdíl mezi daní faktury a DDKP.

Příklad: záloha 890 Kč (735,54 + 154,46 DPH), DDKP v září. Konečná faktura v říjnu: plnění 665,66 + 139,79 DPH,
odpočet zálohy −735,54 a −154,46 DPH, celkem −84,55 Kč. Za říjen jde do DPH základ −69,88 a daň −14,67.
V deníku je náklad 665,66, MD 343 139,79, D 343 154,46, D 321 650,99 a zúčtování MD 321 / D 314 735,54.
Na 321 zůstane přeplatek 84,55 Kč, který vám dodavatel vrátí (po zaokrouhlení dokladu 84,38 Kč).

**Jedna záloha, víc konečných faktur.** Dodavatel (typicky distributor energií) vystaví jednu zálohu s DDKP
a z ní odečítá měsíční konečné faktury, každá jen část. Každou fakturu navažte na zálohu (druhou a další i tlačítkem
**Čerpat další fakturou** v detailu zálohy) a doplňte odpočet s částkou z dokladu dodavatele. U zálohy editor
ukazuje, kolik z DDKP odečítají jiné faktury a kolik zbývá. Do čerpání se počítají i konečné faktury převzaté
převodem z jiného programu a čerpání zadané v saldokontu (**Vyrovnat**), takže převzatá záloha čerpaná jen zčásti se
nabízí se skutečným zbytkem. Víc než zbytek odečíst nejde, uložení i doplnění odpočtu
skončí hláškou se zbývající částkou. Část zálohy jde odečíst nejvýš do částky faktury s DPH, víc jen tehdy, když
faktura odečítá celý zbytek zálohy, nebo je označená jako vyúčtování s přeplatkem (viz níž); jinak doplnění odpočtu,
uložení i zaúčtování skončí hláškou. Odpočet se rozdělí na základ a DPH v poměru DDKP. Faktura, která zálohu
vyčerpá, dostane přesný zbytek základu i daně každé sazby, takže odpočty všech faktur dají dohromady přesně DDKP.
Každá faktura zaúčtuje jen svou část: vrácení DPH z DDKP (D 343) ve výši své daně odpočtu a zúčtování MD 321 / D 314
ve výši svého základu. Faktura, která zálohu vyčerpá, zúčtuje přesný zbytek zálohy na 314. Do přiznání k DPH
a kontrolního hlášení jde v období každé faktury jen její plnění a její část odpočtu. Stornovaná nebo smazaná
faktura svou část uvolní a záloha se znovu nabízí. Detail zálohy ukazuje *Uhrazeno, čerpáno fakturami, zbývá*,
čerpání je částka odpočtů s DPH. Koncept faktury s odpočtem se do čerpání počítá také.

Příklad: záloha 990,01 Kč, DDKP 818,19 + 171,82 DPH. Říjnová faktura odečte 250,00 (206,61 + 43,39), listopadová
500,00 (413,22 + 86,78), prosincová zbytek 240,01 (198,36 + 41,65). Říjnový zápis má D 343 43,39 a MD 321 / D 314
206,61, prosincový MD 321 / D 314 198,36. Po prosinci je účet 314 zálohy na nule.

Mezi víc konečných faktur se nedělí samostatný DDKP (nákup kartou bez zálohové faktury), vyúčtuje ho jediná faktura.
Záloha z počátečních stavů se dělí stejně jako záloha s DDKP, jen z celé částky zálohy.

**Vyúčtování s přeplatkem.** Dodavatel energií často vyúčtuje odběrné místo jednou fakturou, která odečítá části
víc záloh, a odpočty převýší plnění: faktura vyjde záporná a dodavatel přeplatek vrátí. Postup:

1. Navažte na fakturu všechny zálohy, které odečítá (**Přidat zálohu**).
2. Zapněte v boxu záloh **Vyúčtování s přeplatkem**. Odpočty pak smí dohromady převýšit částku faktury a předvyplněná
   částka **Odečíst s DPH** je celý zbytek zálohy.
3. U každé zálohy zadejte částku odpočtu z dokladu dodavatele a klikněte na **Doplnit odpočet zálohy z DDKP**.
4. Doklad uložte a zaúčtujte.

**Jak poznáte, že je hotovo:** **K úhradě** je záporná částka (přeplatek), editor ji u volby ukazuje. V deníku je
náklad a DPH plnění, vrácení DPH každé zálohy ve výši její daně odpočtu (D 343), zúčtování základu každé zálohy
(MD 321 / D 314) a na 321 zůstane přeplatek na straně MD jako pohledávka za dodavatelem. V přiznání k DPH
a kontrolním hlášení jde za období faktury rozdíl daně plnění a vrácené daně záloh, klidně záporný. Vrácený přeplatek
(příchozí platba od dodavatele) spárujte v bance s fakturou, párování podle variabilního symbolu ho najde samo stejně
jako vratku dobropisu. Zaúčtuje se MD 221 / D 321 a pohledávka zmizí. V daňové evidenci je vratka záporným výdajem
ve složení faktury (základ a DPH), stejně jako vratka dobropisu.

**Neplátce DPH.** Firma, která k DUZP konečné faktury není plátcem DPH, daň z DDKP neuplatňuje. DDKP se jí neúčtuje
(zaúčtování skončí hláškou, že firma není k jeho DUZP plátcem) a upozornění na chybějící odpočet zálohy se jí
nezobrazuje. Konečnou fakturu zadejte buď s odpočtovým řádkem, nebo se zálohou v hlavičce jako **Uhrazenou zálohu**.
S odpočtovým řádkem jde do nákladu celé plnění s DPH a zúčtuje se celá zaplacená záloha (MD 321 / D 314), bez účtu 343.
V příkladu výše: náklad 805,45, D 321 805,45 a zúčtování MD 321 / D 314 890,00. DDKP zaúčtovaný z doby, kdy firma
plátcem byla, se posuzuje jako u plátce.

### 23.8.2 Navázání daňového dokladu k platbě na zálohu

Dělejte to, když detail DDKP hlásí **Daňový doklad k platbě zatím není propojen se zálohou**: DDKP jste zadali bez
vazby, nebo ho převod z jiného programu k záloze nepřiřadil. Bez vazby se DDKP v odpočtu záloh nabízí samostatně,
záloha nevypadá vyúčtovaná a konečnou fakturu zálohy nejde zaúčtovat.

1. Otevřete detail DDKP a v upozornění klikněte na **Navázat na zálohu**.
2. Aplikace nabídne zálohy téhož dodavatele ve stejné měně. Navrženou zálohu označí a uvede, podle čeho ji vybrala:
   číslo zálohy v textu dokladu, stejné číslo dokladu dodavatele, nebo částka a datum úhrady zálohy.
   U každé zálohy je zbytek, do kterého se DDKP vejde. Zálohu, kterou by DDKP přečerpal, vybrat nejde.
3. Vyberte zálohu. Vazba se uloží hned.

Vazba nemění zápis DDKP ani DPH, přiznání a kontrolní hlášení, proto ji jde doplnit i u zaúčtovaného DDKP a v podaném
nebo uzavřeném období. Záloha placená po částech může mít víc DDKP, každý k jedné úhradě. Opravný (záporný) DDKP
navážete stejně, pokud DDKP zálohy dohromady nepůjdou pod nulu. Koncept DDKP navážete v úpravě dokladu (pole
**Uhrazená záloha**).

**Jak poznáte, že je hotovo:** detail DDKP ukazuje **Daňový doklad k záloze** s odkazem na zálohu. Pak doplňte
odpočet zálohy na konečné faktuře podle [§ 23.8.1](#2381-vyuctovani-zalohy-ke-ktere-dodavatel-vystavil-danovy-doklad-k-platbe).

Vazbu zrušíte tlačítkem **Zrušit vazbu** v detailu DDKP, dokud zálohu nevyúčtovává konečná faktura.

## 23.9 Krok za krokem: automatický import ze složky (scan inbox)

Tento postup je pro správce. Dodavatelé vám posílají PDF e-mailem nebo máte sdílenou složku dokladů.

1. V konfiguračním souboru `cfg.php` nastavte inbox adresář (viz [§ 23.11.20](#231120-scan-inbox-automaticky-import-z-adresare)).
2. V `Nákup → Import a export → Import faktur` ověřte vybranou firmu a klikněte na **Spustit scan**.
3. Po skončení si přečtěte přehled: vytvořeno, přeskočeno, chyby a detail po souborech.

**Jak poznáte, že je hotovo:** z nových souborů vznikly koncepty přijatých faktur.

## 23.10 Když něco nejde

<!-- cols: 32 34 34 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| Doklad nejde zaúčtovat, přechod na **Zaúčtovaná** je zablokovaný | Chybí DUZP | Doplňte DUZP v editoru a zkuste to znovu |
| Doklad s volbou **Krácený koeficientem (§76)** nejde zaúčtovat ani zahrnout do přiznání | Není nastavený zálohový koeficient pro daný rok | Požádejte administrátora nebo účetní o nastavení koeficientu, viz [Výkazy DPH](41_Vykazy_DPH.md#41138-kraceny-odpocet-76-koeficient) |
| Při vytěžení se objeví hláška s číslem existující faktury, nová faktura nevznikla | Faktura od stejného dodavatele se stejným číslem a datem už existuje a není stornovaná | Ověřte existující fakturu, nebo doklad ve frontě odmítněte. Stornovaný doklad vytěžení ani skenování neblokuje |
| Při uložení se aplikace ptá, zda doklad uložit i se stejným číslem | Od dodavatele už máte doklad se stejným číslem a datem vystavení | Jde-li o další platbu téhož dokladu, například platebního kalendáře energií, potvrďte uložení. Jinak číslo opravte, ochrana proti omylu tím zůstává |
| Hláška, že faktura se stejným číslem už existuje, ale je stornovaná | Doklad jste dříve stornovali | Původní doklad obnovte v jeho detailu akcí **Vrátit ze storna** (odkaz je v hlášce), nebo uložte nový doklad přesto, viz [§ 23.11.25](#231125-vratit-ze-storna-a-stejne-cislo-dokladu) |
| Detail ukazuje jiný nárok na odpočet, než je v hlavičce | Doklad má rozpis DPH a do přiznání jde nárok z rozpisu | Sjednoťte hlavičku s rozpisem, nebo opravte rozpis akcí **Změnit DPH zařazení**, viz [§ 23.11.24](#231124-oprava-dph-zarazeni-bez-storna) |
| Uložení odmítne změnu nároku s hláškou o rozpisu DPH | Rozpis má části s různým nárokem a změnu hlavičky nejde jednoznačně promítnout | Upravte nárok přímo v rozpisu DPH |
| Hláška „Období odpočtu dokladu už bylo podáno" | Doklad patří do období, za které je podané přiznání k DPH nebo kontrolní hlášení | Změnu provede jen správce firmy s výslovným potvrzením; opravu vykažte opravným nebo dodatečným tvrzením |
| **Upravit (force)** nabídne volbu režimu | Doklad je zaúčtovaný v uzavřeném účetním období | Zvolte **Opravit a přeúčtovat do běžného období**, nebo **Jen poznámky** |
| Upozornění **Doklad nese DPH, ale nemá klasifikaci** | Sazba, kterou český číselník nezná (například německých 19 %), nebo dodavatel s neurčenou zemí | Zkontrolujte sazby na řádcích a vyberte klasifikaci DPH ručně |
| Po uložení varování, že se kurz nepřenačetl | Kurz zadal člověk, přišel z importu, nebo je ČNB nedostupná | Zkontrolujte kurz a případně ho znovu načtěte tlačítkem **Načíst z ČNB** |
| Tlačítko **Upravit** nebo **Smazat** chybí | Jde o doklad mimo stav Koncept | Smazat lze jen koncept, ostatní doklady stornujte |
| Chybí tlačítko **Zaplatit pomocí QR** | Faktura je zaplacená, nebo je částka k úhradě nulová | QR je jen pro nezaplacené faktury s kladnou částkou |
| Zaplacená faktura má štítek **uhrazeno s rozdílem** | Evidované úhrady nepokrývají celou částku o víc než 1 Kč | V detailu použijte **Vyrovnat zbytek** |
| Při nahrání hláška, že soubor už byl zpracován | Soubor se stejným otiskem v systému už je | Otevřete existující doklad podle čísla faktury v hlášce |
| Při skenu inbox hláška „Koncept z tohoto souboru byl smazán“ | Smazaný koncept si aplikace pamatuje | Chcete-li soubor přesto zpracovat, nahrajte ho ručně |
| Hláška „Nemáte založenou žádnou korunovou pokladnu - doklad zůstane neuhrazený“ | Pro platbu hotově není korunová pokladna | Založte pokladnu v [Pokladně](32_Pokladna.md) |
| Detail DDKP hlásí, že doklad není propojen se zálohou | DDKP nemá vazbu na zálohu | Klikněte na **Navázat na zálohu**, viz [§ 23.8.2](#2382-navazani-danoveho-dokladu-k-platbe-na-zalohu) |
| **Navázat na zálohu** zálohu nenabízí nebo ji nejde vybrat | Záloha je od jiného dodavatele, v jiné měně, stornovaná, nebo by ji DDKP přečerpal | Zkontrolujte dodavatele a měnu DDKP a DDKP už navázané na zálohu |
| Konečnou fakturu k záloze s DDKP nejde zaúčtovat, detail hlásí chybějící odpočet zálohy | Faktura zálohu neodečítá, DPH z DDKP by se uplatnila podruhé | Klikněte na **Doplnit odpočet zálohy z DDKP**, viz [§ 23.8.1](#2381-vyuctovani-zalohy-ke-ktere-dodavatel-vystavil-danovy-doklad-k-platbe) |
| Zaúčtování konečné faktury hlásí, že odpočet zálohy nesedí s DDKP nebo s úhradou zálohy | Odpočty zálohy na všech konečných fakturách dohromady převyšují základ nebo daň DDKP, nebo úhrada zálohy není celá zaúčtovaná | Opravte odpočtové řádky podle DDKP, zaúčtujte úhradu zálohy, případně zapište zúčtování ručním zápisem |
| Uložení nebo **Doplnit odpočet zálohy z DDKP** hlásí, že odpočet převyšuje zbytek zálohy | Část DDKP už odečítají jiné konečné faktury (i koncepty) | Zadejte nejvýš zbývající částku z hlášky, nebo opravte odpočet na jiné faktuře |
| Uložení, **Doplnit odpočet zálohy z DDKP** nebo zaúčtování hlásí, že odpočet zálohy převyšuje částku faktury | Část zálohy je vyšší než faktura a zálohu nevyčerpá | Odečtěte nejvýš částku faktury podle dokladu dodavatele. Vyúčtovává-li dodavatel zálohy s přeplatkem, zapněte v boxu záloh **Vyúčtování s přeplatkem** |
| Konečnou fakturu se zálohou z doby před začátkem účetnictví nejde zaúčtovat, hláška říká, že záloha je převzatá v počátečních stavech | DPH ze zálohy se uplatnila v předchozím programu, bez odpočtu s DPH by se uplatnila podruhé | U zálohy klikněte na **Doplnit odpočet zálohy s DPH** a zadejte částku z dokladu dodavatele |
| Zaúčtování zálohy neproběhlo automaticky | Odpočet zálohy s DDKP u faktury bez plného nároku na odpočet, s přenesenou daňovou povinností nebo s rozpisem DPH | Postupujte podle hlášky, zúčtování zapište ručním zápisem |

## 23.11 Podrobnosti a pravidla

### 23.11.1 Seznam přijatých faktur

Šipka vlevo rozbalí položky faktury přímo v seznamu. Před popiskem **Popis** je tlačítko **Náhled** i u nezaúčtovaného
dokladu. Otevře stejný boční panel se shrnutím dokladu jako v účetním deníku a načítá se až po kliknutí. U zaúčtovaného
dokladu zobrazí i související účetní zápisy, pokud má uživatel oprávnění ke čtení účetnictví.

Sloupce lze přetahovat myší za záhlaví s tečkovanou ikonou. Barevná čára ukáže, kam se sloupec přesune. Pořadí záhlaví
i buněk se změní společně, také ve víceřádkovém zobrazení. Pořadí se automaticky ukládá do profilu přihlášeného uživatele
pro tento seznam a platí ve všech jeho firmách. V nabídce **Sloupce** je tlačítko **Obnovit pořadí sloupců**, které jedním
kliknutím vrátí původní pořadí a zachová vybrané sloupce, barvy i filtry.

Nabídka **Barvy položek** s ikonou palety umožňuje nastavit vlastní podklad buněk jednotlivých sloupců. Písmo se
automaticky přepne na černé nebo bílé podle kontrastu. Volby se ukládají automaticky pro přihlášeného uživatele, zvlášť
pro každý seznam, a platí ve všech jeho firmách. Tlačítko **Obnovit výchozí barvy** vrátí všechny barvy jedním kliknutím,
šipka u sloupce obnoví jen jeho barvu. Výběr sloupců, filtry a hustota se přitom nemění.

Seznam lze kliknutím na záhlaví sloupce řadit podle údajů dokladu, dodavatele, data či částky. Řazení se uplatní na celý
filtrovaný výsledek před stránkováním. První kliknutí řadí sestupně, druhé vzestupně a třetí vrátí výchozí pořadí.
Křížek v záhlaví tabulky vrátí výchozí řazení. Při vzestupném řazení podle DUZP se v měsíčním pohledu zobrazí nejstarší
měsíce první. Seznam načítá 50 faktur v jedné dávce. Při posunu dolů se u konce seznamu automaticky načte další stránka,
tlačítko **Načíst další** slouží k ručnímu načtení.

Přepínač nad tabulkou volí měsíční skupiny nebo souvislý seznam a nastavení se ukládá pro přihlášeného uživatele.
V měsíčním pohledu zaškrtávací políčko v záhlaví označí pouze zobrazené doklady daného měsíce. V souvislém seznamu zůstává
záhlaví při posunu na očích a tabulka má posuvník na spodním okraji. Měsíční přehled používá běžně posuvné záhlaví.
Na mobilu jsou vybrané údaje v kartách faktur.

#### Sloupce o úhradách

Sloupce **Uhrazeno celkem** a **Zbývá uhradit** ukazují, kolik je z faktury zaplaceno a kolik zbývá, vždy v měně faktury.
Počítají se ze všech úhrad dohromady: banka, pokladna, vzájemný zápočet i zápočet proti účtu. Korunová platba cizoměnové
faktury se přepočte do měny faktury. Faktura označená jako uhrazená bez jakékoli evidované úhrady se bere jako uhrazená
celá, daňový doklad k platbě (DDKP) nic nedluží. Uhrazená faktura, kterou evidované úhrady nepokrývají o víc než 1 Kč
(u cizí měny přepočteno kurzem faktury), má u stavu štítek **uhrazeno s rozdílem** a zbytek zvýrazněný. Všechny takové
faktury najdete filtrem **Uhrazeno s rozdílem**. Haléřový zbytek do 1 Kč dorovnává banka, štítek nedostane. Na mobilu se
u částečně uhrazené faktury zobrazí obě částky přímo v kartě.

Štítek **Přeplaceno** má korunová faktura, jejíž evidované úhrady převyšují částku k úhradě o víc než 1 Kč. Obvykle jsou na ní
spárované dvě platby, z nichž jedna patří k jiné faktuře téhož dodavatele. V detailu faktury zrušte spárování platby, která k ní nepatří,
a spárujte ji správně. Totéž ukáže [Saldokonto](60_Saldokonto.md) a [Měsíční kontrola](62_Mesicni_kontrola.md).

#### Volitelné sloupce a sestavy

Nabídka **Sloupce** umožňuje doplnit základ daně, DPH, zůstatek k úhradě, zakázku, datum přijetí, datum předání k úhradě
a oddíl kontrolního hlášení (načítá se z Knihy DPH po zapnutí sloupce a nemá řazení). Lze zapnout také **Rozpad DPH** podle
sazeb a **Účty MD/Dal** ze zaúčtování. Účty zachovávají všechny strany zaúčtování: nejprve nákladové a výnosové, potom
ostatní rozvahové a nakonec účty DPH 343. Volitelné jsou také **Platební var. symbol**, **Forma úhrady**, **Stát protistrany**
z adresy dodavatele a **Poznámka dokladu** z textu nad a pod položkami. **Uhrazeno dne** ukazuje datum úhrady. **Členění DPH**
a **Řádky přiznání DPH** se načítají z Knihy DPH po zapnutí a stejně jako oddíl KH se v seznamu neřadí. **Štítky příloh**
obsahují štítky navázaných dokumentů dostupných uživateli. Uživatel s oprávněním k účetnictví může zobrazit **Poznámky deníku**
a účty MD/Dal. Firma se zapnutými dimenzemi může přidat také sloupec **Dimenze** s hodnotami z hlavičky a položek dokladu.
Podrobnosti se načtou jen při zobrazení příslušného sloupce.

V nabídce **Sloupce** jsou sestavy **Výchozí klient** (dosavadní stručný seznam), **Výchozí účetní** (DPH, předkontace
a oddíl KH) a **Výchozí komplet** (všechny údaje včetně oddílu KH). Po volbě sestavy lze jednotlivé sloupce dále měnit.
Sestava **Výchozí klient** zachovává na desktopu jeden řádek dokladu. Z úhrad zobrazuje **Zbývá uhradit**,
**Uhrazeno celkem** lze zapnout mezi volitelnými sloupci.

#### Zobrazení

V nabídce **Zobrazení** za tlačítkem **Hustota** vyberte **Tabulka s formulářem**. Koncept se otevře vedle seznamu s číslem, dodavatelem, datem a částkou, další sloupce přidáte v **Zobrazení → Sloupce**.
**Formulář** využije celou šířku a **Tabulka** vrátí plný seznam. Filtry a řazení
zůstávají při přepnutí zachované. Klávesové ovládání a volbu **Uložit a nový**
popisuje [přizpůsobení seznamu](14_Faktury.md#149-krok-za-krokem-prizpusobit-seznam).

Šířka sloupců se přizpůsobuje obsahu a dostupné šířce okna nebo pracovního panelu. Pokud se údaje nevejdou na jeden řádek,
zobrazí se každý doklad jako přehledný blok s vlastními popisky hodnot. Hlavní údaje jsou nahoře a doplňující údaje
na jemném podkladu pod nimi. Sloupce v každém řádku jsou stejně široké a využijí celou šířku. Záhlaví slouží k řazení
a přetahování sloupců. V nabídce **Sloupce** lze přepínačem **Zobrazovat popisky: Ano / Ne** popisky zapnout nebo vypnout.
Bez vlastní volby jsou vypnuté na jednom řádku a zapnuté při rozložení na více řádků. Vlastní volba se ukládá pro přihlášeného
uživatele a tento seznam ve všech jeho firmách. Při vypnutých popiscích se záhlaví rozloží do stejných řádků a šířek jako
hodnoty pod ním, se zapnutými popisky zůstává kompaktní. Přepínač **Hustota** mění výšku řádků i rozestupy víceřádkových
bloků. Kompaktní režim zobrazí více dokladů, prostornější nechává více místa kolem hodnot. Volba se ukládá pro uživatele
a tento seznam.

#### Filtry

Filtr **Neuhrazené k datu** na rozdíl od volby **Pouze neuhrazené** (dnešní stav) ukáže doklady vystavené do zvoleného dne,
u kterých k tomu dni nebyl uhrazen celý závazek. Doklad zaplacený až po tomto dni se proto ve výpisu objeví, i když má dnes
stav **Uhrazená**. Stejná funkce a definice úhrady je i u [vystavených faktur](14_Faktury.md#14114-filtry)
a sedí na [Saldokonto](60_Saldokonto.md). Další filtry: **Zaúčtování** (Vše, Zaúčtováno, Nezaúčtováno, jen podvojné
účetnictví), **Předání k úhradě** (viz [Platební příkazy](26_Platebni_prikazy.md)) a se zapnutými dimenzemi
**Dimenze**: doklad vyhovuje, když hodnotu (výchozí včetně podřízených) nese na hlavičce, na některé položce nebo
v rozpadu, a doklad rozdělený mezi víc hodnot se ukáže u každé z nich celý. Pravidla jsou stejná jako u vydaných faktur
([§ 14.11.4](14_Faktury.md#14114-filtry)), podíl hodnoty na DPH ukáže Kniha DPH s filtrem dimenze
([§ 42.6](42_Kniha_DPH.md#426-krok-za-krokem-kniha-dph-a-soupis-kh-podle-dimenze)). Filtry jdou do adresy stránky,
do uložených filtrů, do knihy přijatých faktur a do hromadných akcí stejně jako u vydaných faktur. Na rozdíl od vydaných faktur seznam přijatých **nemá žádný CSV export**
v seznamu. Doklady předáte přes [Export přijatých](24_Export_prijatych.md) (ZIP, ISDOC, Pohoda, CSV tabulka).

Zapnuté filtry i hledaný text se pod lištou zobrazují jako štítky. Štítek **Hledat: …** zruší jeho křížek
i **Zrušit vše**, pole **Hledat** má navíc vlastní křížek a vymaže se i klávesou **Esc**, stejně jako
u vydaných faktur ([§ 14.11.9](14_Faktury.md#14119-vyhledavani)).

#### Nákladová šablona a pravidlo účtování z detailu

V detailu faktury otevřete rozbalovací menu akcí a zvolte **Vytvořit nákladovou šablonu**. Otevře se stejný plný editor
jako v seznamu šablon. Dodavatel se předvyplní a můžete ho změnit. Přepínačem **Vázat pravidlo na dodavatele** vazbu vypnete,
aby pravidlo platilo obecně podle textu pro všechny dodavatele této firmy. Text položky je vždy povinný, i při zapnuté vazbě.
Můžete upravit i rozsah částky, prioritu a režim použití. Cílový účet nabízí hledání podle čísla i názvu. Uložení šablony
samo nezmění fakturu ani její zaúčtování.

Položka **Vytvořit pravidlo účtování** otevře původní formulář bankovního pravidla s názvem dodavatele, směrem, měnou
a variabilním symbolem. Obsahuje rozsah částky od/do, prioritu, strop automatiky, účty MD/Dal a test na historii.
Neobsahuje pevnou výchozí částku. Pravidlo samo nemění fakturu. Úhrady faktur se nadále párují, nikoli účtují tímto pravidlem.

Otevřete-li detail ze seznamu přijatých faktur (kliknutím na řádek, na číslo dokladu, klávesou Enter i do nového
panelu pracovní plochy), vlevo od odkazu **Zpět na seznam** jsou šipky předchozí a další faktury (zkratky `[` a `]`).
Listují v pořadí a s filtry seznamu, ze kterého jste přišli. Nic se nezapíná, šipky se ukážou samy. Detail otevřený
přímým odkazem odjinud šipky nemá.

Kontext seznamu vydrží i úpravu dokladu. Z detailu otevřete **Upravit**, po **Uložit** se vrátíte na detail téhož
dokladu a šipky i klávesy `[` a `]` dál fungují. V editoru samotném šipky ani klávesy nejsou, aby odchod nezahodil
neuložené změny.

**Po uložení otevřít další doklad.** Když jste editor otevřeli z detailu, na který jste přišli ze seznamu, a seznam
pokračuje dalším dokladem, je vedle tlačítek pro uložení zaškrtávací pole **Po uložení otevřít další doklad**.
Se zaškrtnutím **Uložit** i **Uložit a zaúčtovat** po uložení rovnou otevřou další doklad podle filtru a řazení
seznamu: koncept v editoru, ostatní doklady v detailu. U posledního dokladu seznamu zůstanete na detailu uloženého
dokladu a aplikace oznámí, že byl poslední. Když se zaúčtování nepodaří, zůstanete na uloženém dokladu, abyste chybu
mohli vyřešit. Volba se pamatuje pro vašeho uživatele v tomto prohlížeči. Při likvidaci konceptů tak stačí vyfiltrovat
seznam (např. stav Koncept), otevřít první doklad, jednou zaškrtnout volbu a dál už jen ukládat.

**Zpět na seznam** v detailu i v editoru (i po uložení a po listování šipkami) vrátí seznam se stejnými filtry,
hledaným textem a řazením, dočte tolik stránek, kolik jste měli načteno, a doklad, na kterém jste skončili, v seznamu
označí a posune do zorného pole. Pokud doklad mezitím z filtru vypadl (například koncept po přijetí), označí se
doklad na stejném místě seznamu.

**Kniha přijatých faktur.** Nabídka **…** vpravo nahoře v seznamu (část **Kniha přijatých faktur**) stáhne sestavu všech dokladů odpovídajících
aktuálnímu filtru jako PDF na šířku nebo tabulku XLSX, seřazenou podle čísla dokladu. Sloupce, pravidla pro
koncepty a storna i součty po měnách jsou stejné jako u knihy vystavených faktur
([§ 14.7.1](14_Faktury.md#1471-kniha-vystavenych-faktur)); místo odběratele uvádí dodavatele a variabilní symbol
bere z platebního VS, jinak z čísla dokladu dodavatele.

### 23.11.2 Stavy přijaté faktury

<!-- cols: 22 44 34 -->
| Stav | Význam | Co lze |
|---|---|---|
| **Koncept** | Rozpracovaný doklad, ještě nepotvrzený jako platná faktura | Upravit, smazat, přejít na Přijatá |
| **Přijatá** | Doklad potvrzený jako platný, visí na nezaplacených | Označit jako zaúčtovanou, uhrazenou, stornovat |
| **Zaúčtovaná** | Předaná účetní nebo do účetnictví | Označit jako uhrazenou, stornovat |
| **Uhrazená** | Zaplaceno ručně, automaticky z bankovního výpisu nebo vyrovnáno zápočtem | Konečný stav |
| **Stornovaná** | Stornovaný doklad, ponechaný pro audit | Vrátit ze storna |

Má-li koncept už evidované úhrady, při potvrzení přijetí (včetně dokončení schválení)
se znovu posoudí zbývající doplatek. Plně uhrazený doklad přejde rovnou do stavu
**Uhrazená** s datem poslední úhrady. Do potvrzení zůstává konceptem.

V podvojném účetnictví detail uhrazené faktury upozorní, když k ní není evidovaná žádná úhrada.
Typicky jde o fakturu označenou jako uhrazenou ručně. Upozornění se neukáže, když fakturu kryje
zaplacená záloha nebo když celý její závazek vyrovnala dohoda o zápočtu se zápisem v deníku nebo
zápočet zaúčtovaného dobropisu. Zápočet musí být v deníku na stejném účtu jako závazek faktury,
například oba na 325. Na analytice nezáleží: 325.1 a 325.2 jsou týž účet. Má-li ale zápis mimo účet
321 na jedné analytice závazek a na druhé pohledávku, upozornění zůstane. Leží-li část závazku na
jiném závazkovém účtu skupin 32 nebo 37, například po přeúčtování z 321 na 325, upozornění zůstane. Totéž platí
pro dobropis. Má-li zápis faktury kromě záloh a DPH víc různých syntetických účtů třídy 3, například
325 a 381, posuzuje se jen účet 321, takže u závazku na 325 upozornění zůstane i po zápočtu.

Po zrušení zápočtu je faktura znovu neuhrazená. Označíte-li ji jako uhrazenou ručně, nebo tak
označíte fakturu započtenou jen zčásti, upozornění se ukáže. Ukáže se také:

- po vyrovnání ručním zápisem v deníku nebo po přeúčtování zápisu dohody, faktury
  či dobropisu opravným zápisem, i když se mění jen účet nákladu; po stornu opravného zápisu zmizí,
- u faktury převzaté z jiného programu, která tam byla zčásti uhrazená, když zápis v deníku nese celý
  závazek nebo když je faktura jen v počátečních stavech bez uložené neuhrazené části,
- u faktury, která není zaúčtovaná ani v počátečních stavech,
- u započtené faktury nebo dobropisu, když je na některý z nich navázaný nebo v saldokontu rozepsaný ruční
  zápis na účtu závazku.
  U dokladu v cizí měně nevadí zápis čistého kurzového rozdílu proti 563 nebo 663, případně proti 545
  nebo 645, když firma v den zápisu účtovala podle vyhlášky 504,
- po zápočtu dobropisu, když faktura nebo dobropis má na účtu závazku méně, než kolik se započetlo
  a zaplatilo. Část leží jinde, například na 378, nebo přišla platba navíc. U platby v jiné měně, než je
  doklad, se jako platba navíc nebere rozdíl do 4 % zaplacené částky, u karty do 6 %.
  Uvádí-li banka u platby původní částku v měně dokladu, počítá se přesně tato částka. Odešla-li platba z účtu vedeného v cizí měně,
  může upozornění zůstat, dokud platbu nezaúčtujete,
- po zápočtu dobropisu s jiným kurzem, než má faktura, když se zápočet od závazku liší o víc než 1 Kč,
  i po zaúčtování kurzového rozdílu,
- u faktury se zálohou, kterou zápis faktury nezúčtoval, například když se zálohy účtují přímo
  na 321, a u dobropisu započteného s takovou nebo takto převzatou fakturou,
- u všech uhrazených faktur jedné dohody o zápočtu se závazkem na stejném účtu, které nemají vlastní
  platbu, když ho zápis dohody nekryje za všechny. Stává se to, když fakturu zaúčtujete až po potvrzení
  dohody na jiný účet. Pomůže dohodu zrušit a po zaúčtování všech faktur založit novou,
- po dohodě o zápočtu u faktury, jejíž závazek je rozdělený na víc analytik jiného účtu než 321.
  Dohoda se zaúčtuje na 321 a závazek na původním účtu zůstane otevřený, stejně jako u dalších
  faktur dohody na témže účtu. V otevřeném období pomůže dohodu zrušit, závazek
  přeúčtovat na jednu analytiku a založit dohodu znovu.

Smazat jde **jen koncept**. Nezaúčtovaný koncept bez platebních a dalších finančních vazeb lze smazat i s datem v uzavřeném období.
Koncept předaný do správy účetní maže účetní. Pro pozdější stavy použijte **Stornovat**, zachová auditní stopu. Omylem stornovaný doklad
obnovíte v detailu akcí **Vrátit ze storna**, doklad se vrátí do stavu **Přijatá** (viz
[§ 23.11.25](#231125-vratit-ze-storna-a-stejne-cislo-dokladu)).

Z konceptu je k dispozici **Označit jako přijaté** a **Stornovat**, z přijaté **Označit jako zaúčtované**, **Označit jako uhrazené**
a **Stornovat**, ze zaúčtované **Označit jako uhrazené** a **Stornovat**. Tlačítko **Upravit** je dostupné jen u konceptu.
Po označení jako přijatá je doklad neměnný, kromě dvou zásahů:

- **Upravit (force)** v liště akcí detailu hned vedle hlavní akce, jen pro správce firmy, upraví celý doklad. Je-li doklad zaúčtovaný
  v uzavřeném účetním období, nabídne volbu režimu: **Opravit a přeúčtovat do běžného období** (původní zápis se stornuje
  a opravený doklad se zaúčtuje do aktuálního otevřeného období, čísla uzavřeného roku zůstanou) nebo **Jen poznámky**
  (smí se změnit jen poznámky a jazyk). Zvolený režim editor připomíná nad formulářem.
- **Změnit DPH zařazení** opraví jen nárok na odpočet a členění DPH, i u zaúčtovaného dokladu a bez storna. Má ho
  i účetní, viz [§ 23.11.24](#231124-oprava-dph-zarazeni-bez-storna).

Stav **Zaúčtovaná** a zaúčtování do deníku jsou dvě různé věci. Přechod na stav **Zaúčtovaná** je jen pracovní značka
(doklad je hotový, předán dál). Skutečné zaúčtování do podvojného účetnictví, tedy vznik zápisu v
[Účetním deníku](52_Ucetni_denik.md), je samostatný krok (viz [§ 23.7](#237-krok-za-krokem-zauctovat-fakturu)) a řídí se
vlastním příznakem zaúčtování, ne stavem dokladu. Fakturu můžete mít ve stavu **Přijatá**, ale už zaúčtovanou, nebo
naopak ve stavu **Zaúčtovaná** a v deníku zatím nic.

Přechod **Přijatá → Zaúčtovaná** je zablokovaný, dokud doklad nemá vyplněné DUZP (datum uskutečnění zdanitelného plnění).
Blok platí jen pro nový přechod. Doklady zaúčtované před touto kontrolou (typicky z migrace historie) zůstávají beze změny
a jdou dál normálně uhradit nebo stornovat.

### 23.11.3 Příchozí doklady

Originály čekají na zpracování v `Nákup → Příchozí doklady`. Nejsou to koncepty přijatých faktur: do okamžiku kontroly
nevstupují do nákladů, závazků, cashflow ani evidence DPH. Účetní má u originálu náhled a může jej zpracovat přes
ISDOC nebo AI, přepsat ručně, odmítnout nebo klienta požádat o náhradu.

Do fronty vede několik cest:

<!-- cols: 70 30 -->
| Cesta | Kdo ji použije |
|---|---|
| **Portál → Doklady pro účetní**, dávka až 20 souborů | klient, spontánně |
| Nahrání dokladu k **vyžádanému požadavku** | klient, jako odpověď účetní |
| **Uložit a předat účetní** v editoru přijaté faktury | klient, když se doklad nevytěžil sám |
| **Nahrát do fronty** přímo na stránce Příchozí doklady, až 5000 souborů najednou, nahrávají se postupně a tlačítko ukazuje průběh | účetní u dokladů, které přišly mimo portál (e-mailem, papírově) |
| **Nahrát účtenku** u platby kartou bez dokladu, když není AI nebo vytěžení selže | účetní, doklad je rovnou navázaný na platbu kartou |
| Příloha e-mailu z IMAP schránky, i ze schránky jiné firmy, která rozděluje doklady mezi firmy ([§ 30.11.19](30_Bankovni_ucty.md#301119-jedna-schranka-pro-vice-firem)) | automaticky při skenu schránky |

Filtrem **Zdroj** nad seznamem zobrazíte jen doklady z jedné cesty: **Od klienta (portál)**, **Na vyžádání**,
**Nahráno ručně** nebo **E-mail**. Odkaz ze stránky `Nákup → Doklady z e-mailu` otevře frontu rovnou se zdrojem E-mail.

Stránka je určená účetní. Nahoře to připomíná informační rámeček s odkazem na předání dokladů klientem
(`Dokumenty → Předat doklady účetní`, vyžaduje **Zápis** u oprávnění **Předávat doklady účetní**) a na stránku
[Doklady z e-mailu](#231126-doklady-z-e-mailu).

Účetní tak nemusí čekat na klienta: co dostane e-mailem nebo naskenuje, vloží do fronty sama a zpracuje to stejným
postupem. Při zapnutých dimenzích jde při nahrání zvolit i středisko (a další dimenze), propíše se do hlavičky
vytěženého dokladu ([§ 114](114_Dimenze.md#114116-dimenze-pri-vytezeni-a-nahrani-dokladu)). Podrobný průchod klientskou stranou
je v [§ 9.8 Klientský portál](09_Klientsky_portal.md#94-krok-za-krokem-predani-dokladu-ucetni).

Originály všech příchozích dokladů (z portálu, e-mailu i nahrané ručně) se ukládají v Dokumentech do složky
**Příchozí doklady / rok / měsíc** podle data převzetí, ne do kořene. Fronta ukazuje všechna podání bez ohledu na to,
ve které podsložce originál je.

**Odmítnutí originál nemaže.** Přepne podání do stavu Odmítnuto a napíše klientovi důvod. Samotný soubor zůstává
v Dokumentech i v auditní stopě. Uklidit frontu i s originálem (omylem nahraná fotka, spam) jde tlačítkem
**Smazat z fronty**. Má vlastní oprávnění *Trvale vyřadit z příchozí fronty* a originál posílá do koše Dokumentů, odkud ho
z disku odstraní až vysypání koše. U dokladu, který si účetní nahrála sama, se zpráva klientovi nevyžaduje.

**Hromadné akce.** Každý doklad v seznamu má vlevo zaškrtávátko a nad seznamem je **Označit vše** / **Odebrat vše**.
U označených dokladů jsou k dispozici akce:

<!-- cols: 30 70 -->
| Akce | Na které doklady se použije |
|---|---|
| **Vytěžit označené** | jen čekající doklady, po dokončení se otevře kontrola vytěžení všech vzniklých faktur |
| **Odmítnout označené** | jen čekající doklady, důvod je povinný, pokud mezi nimi je doklad od klienta |
| **Smazat označené z fronty** | všechny kromě zpracovaných a právě zpracovávaných, vyžaduje stejné oprávnění jako jednotlivé smazání |
| **Přidat dimenze** | čekající doklady a doklady čekající na doplnění, jen při zapnutých dimenzích |

Doklady, které pro akci nemají vhodný stav, se přeskočí a výsledek je uvede. Přidání dimenzí přepíše u dokladů jen zvolené
typy, ostatní dimenze zůstanou. Zvolené hodnoty se při vytěžení propíšou do hlavičky dokladu stejně jako dimenze zadané
při nahrání.

**Nahrání za víc firem najednou.** S přístupem k víc firmám je u nahrávání volba **Rozdělit do firem podle
odběratele**. Každý soubor se pak uloží do příchozích dokladů firmy, které patří IČO nebo DIČ odběratele (ze strojového
ISDOC, jinak z textu PDF). Doklad bez rozpoznaného odběratele, třeba účtenka, zůstane v aktivní firmě. Cílem je jen firma,
kde smíte zapisovat příchozí doklady. Dimenze zvolené při nahrání dostanou jen doklady aktivní firmy. Aplikace po nahrání
ohlásí, kolik dokladů odešlo do jiných firem.

**Import ISDOC a AI import za jinou firmu.** ISDOC nahraný do editoru nové přijaté faktury, jehož odběratelem je jiná vaše
firma, se naimportuje do ní a aplikace se do ní přepne. AI import určí firmu ještě před voláním AI (ze strojového ISDOC nebo
z IČO a DIČ v textu PDF) a vytěží doklad rovnou v ní, s jejím nastavením AI. Když odběratele jiné firmy pozná až AI, druhé
volání se nedělá: doklad se uloží do příchozích dokladů té firmy i s odběratelem a vytěžíte ho tam. V obou případech se
počítají jen firmy, kde máte oprávnění doklad založit.

**Přesun do jiné firmy.** Kdo vede víc firem, přesune doklad do příchozích dokladů jiné firmy přímo z fronty. Nabízí se
jen uživateli s přístupem k víc firmám a jen do firem, kde smí zapisovat příchozí doklady. Aplikace firmu sama navrhne,
když pozná odběratele: z ISDOC, z IČO nebo DIČ v textu PDF, nebo z vytěžení, které skončilo hláškou, že faktura patří
jinému odběrateli. Takový doklad má v seznamu štítek **Patří firmě …** a v detailu tlačítko **Přesunout do …**. Účtenku
bez odběratele přesunete přes **Přesunout do jiné firmy** a výběr firmy. Přesouvat jde doklady nahrané účetní, přijaté
e-mailem i doklady ze sdíleného disku.

V cílové firmě vznikne nové podání s vlastním originálem a ve zdrojové firmě jde originál do koše Dokumentů. Dimenze se
nepřenášejí, každá firma má vlastní. Přesunout nejde zpracovaný ani právě zpracovávaný doklad, doklad od klienta z portálu
nebo z vyžádaného požadavku, účtenku navázanou na platbu kartou, doklad, který nahrazuje jiné podání, ani originál připojený
k jinému záznamu firmy. Důvod aplikace uvede.

**Doklad, který už v systému je.** Nahrajete-li nebo vytěžíte doklad, ke kterému už existuje přijatá faktura (stejný
dodavatel, číslo a datum vystavení), nová faktura nevznikne. Fronta to ohlásí hláškou s číslem existující přijaté faktury
a doklad ve frontě zůstane vybraný, takže ho můžete ověřit nebo odmítnout. Hromadné vytěžení na konci uvede, kolik takových
dokladů bylo. Nahrání souboru, který už byl zpracován, ukáže číslo faktury, ze které vznikl. Stejná faktura v jiném PDF
existující faktuře nepřepíše PDF a znovu na ni nespustí automatiku.

Po zpracování se originál přesune do složky **Příchozí doklady / Archiv / rok / měsíc**, takže v příchozích zůstává
jen to, co na zpracování čeká. Originál se nemaže, je auditní stopou toho, co klient předal. Je-li to tentýž soubor jako PDF
výsledné faktury, k faktuře se znovu nepřipojuje, doklad ho už má jako své PDF. Jiný soubor (fotka převedená na PDF,
balíček ISDOCX) se k faktuře připojí v panelu **Dokumenty**. Faktura zůstává pro klienta needitovatelná i ve stavu Koncept,
účetní ji může dál opravit a dokončit běžným stavovým postupem. Pokud účetní výsledný koncept smaže, původní podání
se bezpečně vrátí do příchozí fronty k novému zpracování a originál z archivu zpět mezi čekající.

### 23.11.4 Nahrání dokladu: drag and drop, ISDOC a limity

Nad formulářem je zóna pro PDF, fotku, ISDOC nebo ISDOCX:

- Samostatný **ISDOC**, **ISDOCX** nebo PDF/A-3 s **vloženým ISDOC** se zpracuje deterministicky bez AI. Aplikace ověří IČO
  odběratele, vyhledá nebo založí dodavatele, vytvoří předvyplněný koncept včetně položek, DPH a platebních údajů a rovnou
  ho otevře v editoru ke kontrole. Tato cesta je dostupná i klientské roli s oprávněním vytvářet přijaté faktury. Vložený
  ISDOC se načte i z PDF, které vystavitel zamkl proti úpravám (otevře se bez hesla, heslo chrání jen oprávnění), jak to
  dělají například faktury z iÚčta.
- Běžné PDF bez vloženého ISDOC nebo fotka se pouze připraví jako příloha. Pole vyplníte ručně a originál se po prvním
  uložení automaticky **archivuje** mimo webroot. Pro nestrukturované PDF lze podle oprávnění použít
  [AI extrakci](25_AI_extrakce.md).
- **Strojově čitelný originál (ISDOC nebo ISDOCX) se uchová jako důkazní stopa.** U faktur importovaných ze strukturovaného
  zdroje (`.isdoc`, `.isdocx`, nebo ISDOC vložený v PDF/A-3) se vedle vizuálního PDF trvale archivuje i **původní strojový
  doklad**. Pro audit a kontrolu z finančního úřadu má při 10leté archivační lhůtě vyšší hodnotu než PDF render a umožňuje
  zpětnou rekonstrukci dat. V detailu faktury ho stáhnete přes štítek **ISDOC** v hlavičce nebo akci **Zdrojový doklad**
  v menu. Bajty se ukládají tak, jak přišly: `.isdocx` se nerozbaluje (zachová podpis obálky), vložený ISDOC se uloží jako
  vytažené XML a originál se nikdy nepřepíše.

ISDOC a ISDOCX se importuje při **zakládání nové faktury**. Dropzone na detailu nebo při editaci existující faktury slouží
jen k doplnění PDF či fotografie, nový strukturovaný doklad by tam nečekaně založil druhou fakturu. Fotku (JPG, PNG, WEBP,
HEIC) aplikace před archivací převede na PDF. Z `.isdocx` se vedle strojového originálu archivuje i zabalené PDF pro náhled.

**Náhled originálu** je u konceptu s daty vytěženými AI otevřený automaticky. U konceptu založeného ze strukturovaného
zdroje (ISDOC, ISDOCX) zůstává náhled sbalený, data jsou tam přesná. U konceptu vytěženého AI z prostého PDF (nebo fotky)
editor náhled otevře rovnou, ať máte originál na očích při kontrole vytěžených hodnot (sazba DPH, plátcovství dodavatele
apod.). Jakmile doklad jednou potvrdíte (přejde z konceptu dál), náhled se při dalším otevření editoru nevnucuje. Panel
můžete kdykoli sbalit nebo otevřít tlačítkem nad ním.

Náhled je v detailu i editoru vpravo vedle dokladu a při posouvání formuláře zůstává viditelný. Vejde se i na 16" notebook;
když je místa málo (úzké okno, rozdělená pracovní plocha), přesune se sám pod formulář.

- **Vpravo / pod formulářem:** umístění přepnete ikonami v hlavičce náhledu.
- **Šířka:** táhněte myší svislé rozhraní mezi formulářem a náhledem. Na klávesnici se na rozhraní dostanete tabulátorem a
  měníte ho šipkami vlevo a vpravo, se Shiftem po větších krocích. **Home** a **End** ho posunou na krajní polohu, **Enter**
  nebo dvojklik vrátí výchozí šířku. Formulář i náhled si drží minimální šířku, aby zůstaly použitelné.

Otevření, umístění i šířku si aplikace pamatuje u vašeho uživatele, a to zvlášť pro přijaté doklady, vydané doklady, pokladnu,
frontu příchozích dokladů a okno kontroly vytěžení.

Limity:

- maximálně 20 MiB na soubor,
- přijímáme PDF, fotku (JPG, PNG, WEBP, HEIC) a ISDOC či ISDOCX (typ souboru se ověřuje na serveru),
- aplikace počítá otisk SHA-256 a deduplikuje doklady, při opakovaném importu se otevře existující doklad.

**Zaokrouhlení „k úhradě".** U dokladů se zaokrouhlením na celé koruny (typicky e-faktury z e-shopů) aplikace převezme
zaokrouhlení přímo z dokladu. Částka **K úhradě** pak sedí na haléř se skutečnou částkou na faktuře (a přesně se spáruje
s platbou v bance). Základ a DPH zůstávají nezměněné (správně pro přiznání DPH a kontrolní hlášení). Zaokrouhlení se vede
jako samostatná položka a promítne se do částky k úhradě, QR platby, platebního příkazu i vygenerovaného PDF (rekonstrukce
**Naše PDF** zobrazí řádek *Zaokrouhlení*).

### 23.11.5 Povinná pole

<!-- cols: 24 76 -->
| Pole | Význam |
|---|---|
| **Dodavatel** | Vyberte ze seznamu nebo začněte psát. Vyhledávání nabídne i firmu vedenou pouze jako odběratel, po úspěšném uložení faktury se jí doplní role dodavatele. Bez hledaného textu se nabízejí jen dodavatelé. Pokud firma v adresáři chybí, klikněte na **+ Vytvořit nového dodavatele** a využijte ARES podle IČO. |
| **Číslo dokladu dodavatele** | Tak, jak je vytištěno na originálu (například `FA-2026-001`). Maximálně 50 znaků. Jedinečné pro dvojici dodavatel a datum vystavení, stejnou fakturu nelze importovat dvakrát. |
| **Naše číslo** | Volitelné. Pokud ho necháte prázdné, vygeneruje se automaticky podle **šablony** při přechodu na stav Přijatá. Výchozí šablona je `{PP}{YY}{MM}{CCC}` (například `PF2602001`), prefix `{PP}` odpovídá daňovému typu (viz [§ 23.11.7](#23117-danova-uznatelnost-a-narok-na-odpocet)): **PF/PN** plný nárok (uznatelný/ne), **KU/KN** krácený §75, **KR/RN** krácený §76, **NU/NN** bez nároku. Počítadlo je za měsíc (přeteče na 4 a více míst nad 999 dokladů). Měsíc a rok čísla se berou z data podle nastavení **Číslovat přijaté doklady podle data** (výchozí je datum vystavení, viz „Číslování podle data“ v [§ 23.11.7](#23117-danova-uznatelnost-a-narok-na-odpocet)). Šablonu změníte v `Nastavení → Fakturace → Číslování faktur`, v části **Přijaté doklady** (například `PF-{YYYY}{MM}-{CCCC}` dá `PF-202605-0001`). Při ručním zadání čísla aplikace hlídá kolize a automatický generátor obsazená čísla přeskakuje. |
| **Typ dokladu** | Faktura, Účtenka / paragon, Dobropis, Záloha, Daňový doklad k platbě (pro filtrování v seznamu). |
| **Datum vystavení** | Z faktury. |
| **DUZP** (datum uskutečnění zdanitelného plnění) | Klíčové pro období DPH. Výchozí je datum vystavení. U **reverse charge** se doklad zařazuje do období DPH právě podle DUZP (povinnost přiznat daň vzniká bez ohledu na doručení dokladu). U **pořízení zboží z EU** je DUZP dle § 25 ZDPH **15. den měsíce následujícího po dodání**, pokud doklad nebyl vystaven dříve, editor to připomene nápovědou. |
| **Splatnost** | Z platebních podmínek dodavatele. |
| **Datum přijetí** | Kdy jste doklad fyzicky nebo e-mailem dostali. U ručně zakládaného dokladu je výchozí dnešek. U **importovaného** dokladu se přebírá z dokladu (datum vystavení, jinak DUZP), viz [§ 21.9.14](21_Importy.md#21914-import-prijatych-faktur-pravidla-a-scan-inbox). Firma si může nastavit, že se má místo toho použít den importu. |
| **Datum dodání** | Datum dodání či převzetí uvedené na dokladu (na zahraničním „Leistungsdatum" nebo „date of supply"). Evidenční údaj, DUZP zůstává ve svém poli. U **pořízení zboží z jiného členského státu** je vstupem výpočtu podle § 25 ZDPH: aplikace z něj ověří, že DUZP odpovídá 15. dni měsíce následujícího po dodání (nebo dřívějšímu datu vystavení). Necháte-li pole prázdné, aplikace datum **nedomýšlí**, doklad jen dostane upozornění, že § 25 nelze ověřit. |
| **Měna faktury** | Měna, ve které je doklad vystaven (USD, EUR, CZK a další). |
| **Kurz k DUZP** | Pokud je měna jiná než CZK, **musíte zafixovat kurz**. Tlačítko **Načíst z ČNB** stáhne denní kurz k rozhodnému dni dokladu. Korunový doklad kurz nemá, když měnu přepnete na CZK, kurz i jeho datum se vyprázdní. Viz [§ 23.11.12](#231112-kurz-cizi-meny-a-jeho-prenacitani). |
| **Reverse charge** | Zaškrtněte, pokud je doklad B2B s přenesenou daňovou povinností (pořízení zboží z EU, služby z EU nebo 3. země, tuzemský § 92a). Položkám nastavte **tuzemskou sazbu** (typicky 21 %) a odpovídající klasifikační kód. Daň na dokladu zůstane 0 (dodavatel ji neúčtuje), samovyměření i zrcadlový odpočet dopočítají výkazy DPH. Viz [§ 23.11.10](#231110-reverse-charge-z-eu-porizeni-zbozi-vs-sluzba). |

Datumová pole (vystaveno, DUZP, splatnost, datum přijetí i časové rozlišení u položek) se zadávají ve formátu jazyka
aplikace: česky `d. m. rrrr`, anglicky `mm/dd/yyyy`, stejně jako všude jinde v aplikaci (viz [§ 1.1](01_Uvod.md)).
Ikona v poli otevře kalendář.

**Časové rozlišení položky** (období od-do, ze kterého uzávěrka odloží náklad příštích období na účet 381) zapnete
přepínačem **Časové rozlišení** u rekapitulace DPH a u položky volbou **Časově rozlišit**. Když text položky uvádí období
plnění („pojištění 28. 9. 2026 - 27. 9. 2027", „předplatné 10/2026 - 09/2027", „za rok 2027", „nájem za září 2026"),
editor ho pod položkou rovnou nabídne: **Použít jako časové rozlišení** období doplní a otevře řádek s daty,
**Nepoužívat** návrh u daného textu skryje. Samotné datum v textu (například DUZP) období není a návrh nevyvolá. Při vytěžení
dokladu přes AI i při importu ISDOC se období položky doplní samo, pokud ho doklad u položky uvádí. Zkontrolujte ho
v editoru před přijetím dokladu.

**Datum přijetí a období odpočtu DPH.** U tuzemské přijaté faktury se ručně zadané datum
přijetí počítá i do určení **období, ve kterém uplatníte nárok na odpočet DPH** (§ 73 odst. 1 písm. a ZDPH, nárok nelze
uplatnit dřív, než doklad fyzicky držíte). Období odpočtu je pozdější z trojice **DUZP, datum vystavení, datum přijetí**.
Typický případ: dodavatel pošle doklad s prosincovým DUZP až v lednu. Pokud datum přijetí ručně nastavíte na leden,
faktura spadne do lednové [Knihy DPH](42_Kniha_DPH.md) i přiznání, ne do prosincové. U faktur **importovaných**
(AI extrakce, ISDOC, iDoklad, Fakturoid, bankovní avízo, scan inboxu) se datum přijetí do tohoto výpočtu nepočítá,
import ho přebírá z dokladu (datum vystavení, jinak DUZP), což není totéž co vědomé posouzení účetní, kdy jste doklad
opravdu drželi. Pokud zadáte jiné platné datum, jde o vědomé zadání a do výpočtu období odpočtu vstoupí.
Při založení s prázdným polem se jako evidenční datum použije datum vystavení. Při úpravě s prázdným polem se zachová
uložené datum přijetí i jeho zdroj.

**Číslo v účetním deníku.** Nový nebo přeúčtovaný zápis přijaté faktury nese **Naše číslo**, a když chybí, **Číslo dokladu
dodavatele**. Starší zápisy si nechávají své číslo. Kontrolní hlášení dál uvádí číslo dodavatele a Kniha DPH obě čísla.

### 23.11.6 Položky a druh výdaje

Cenu za jednotku lze zadat až na šest desetinných míst u každé položky, i u skladové. Levný materiál
kupovaný po statisících kusů tak drží přesnou cenu: 250 000 ks × 0,0108 EUR dá řádek 2 700,00 EUR. Celkem
za řádek, rekapitulace DPH i součet dokladu zůstávají na haléře. Detail, PDF a exporty ukazují víc než dvě
místa jen u ceny, která je má.

U hodinových služeb lze zadat dobu jako `H:MM`, stejně jako u
[vystavené faktury](15_Faktura_editor.md#1596-vykaz-vicepraci). Čas a sazbu přepište podle dokladu dodavatele.

Tlačítkem **+ Přidat položku** přidáte řádek. U každého řádku se zadává:

- popis,
- množství (například 1),
- měrná jednotka (ks, hod),
- cena za měrnou jednotku bez DPH,
- sazba DPH (z číselníku, 21 %, 12 %, 0 %),
- volitelně klasifikační kód DPH pro výkazy DPH (sekce Daně, výchozí podle sazby).

Souhrn dole se přepočítá automaticky po každé změně.

Tlačítkem **+ Textový řádek** přidáte popisnou poznámku z dokladu, například číslo
zakázky nebo nadpis skupiny položek. U běžné položky s vyplněným popisem a nulovým
množstvím zvolte **Převést na textový řádek**. Popis se zachová. Text uvidíte v detailu
a v PDF vystaveném z evidence. Na součty, DPH, kontrolní hlášení, účetní zápis, návrhy
kontace ani příjem na sklad textové řádky nemají vliv. Při zápisu přes API u řádku
s typem `text` vynechte množství, cenu a dobu trvání nebo zadejte nulu.
Nenulové hodnoty aplikace odmítne, aby se z faktury omylem neztratila částka.

#### Druh výdaje po jednotlivých řádcích

U každé položky lze samostatně určit druh výdaje (pole **Druh nákladu**). Tato volba popisuje, co bylo pořízeno, a proto se nevyplňuje jen
jednou za celou fakturu:

<!-- cols: 22 40 38 -->
| Druh | Typické použití | Výchozí účetní směr |
|---|---|---|
| **Služba** | nájem, telefon, poradenství, pojištění | obvykle 518, konkrétní pravidlo může určit jiný účet |
| **Materiál** | spotřební materiál a zboží do spotřeby | obvykle 501 |
| **Drobný majetek** | samostatně evidovaný drobný majetek | obvykle 501 a evidence karty |
| **Drobný nehmotný majetek** | software a jiná nehmotná práva pod hranicí dlouhodobého majetku | obvykle 518 a evidence karty |
| **Dlouhodobý majetek** | pořízení určené k zařazení a odpisování | obvykle 042 |

Doklad tak může mít například jeden řádek jako službu a druhý jako dlouhodobý majetek. Druh výdaje je osa **co položka
je**, výsledný nákladový nebo majetkový účet je osa **kam se účtuje**. Proto například pojistné zůstává druhem Služba,
ale pravidlo může navrhnout účet 548 místo obecného 518. Výslednou kontaci vždy zkontrolujte při zaúčtování dokladu nebo
v Automatu.

V editoru (v podrobnostech položky za šipkou u druhu nákladu) i v okně kontroly vytěžení lze u každé položky vybrat **Účet položky**,
například 518.100 pro grafické služby a 518.200 pro hosting. Nabízí se stejný rozsah účtů jako u položky vydané faktury
a pravidel výnosů: kromě nákladových účtů i rozvahové, třeba pořízení zboží na sklad 131 nebo nenákladová část dokladu
na 395. Nepovolené jsou jen saldokontní, daňové a peněžní účty, ty nese protistrana zápisu. MD jde na zvolený účet,
DPH a závazek se nemění. Řádek s rozvahovým účtem se do rozpisu 501 drobného majetku nezapočítá a pravidlo ročního
předplatného u něj nenavrhne časové rozlišení 381. U dlouhodobého majetku se nabízejí účty třídy 0.
Dříve uložený účet zůstává zachovaný. Bez vlastního účtu se účet odvodí z druhu nákladu.
Má-li syntetický účet více způsobilých analytik, aplikace z nich sama první nevybere. Konkrétní analytiku určí účet
položky nebo pravidlo; jediná způsobilá analytika se může doplnit automaticky. Již uložený konkrétní účet se zachová.
Pravidlo v režimu **Jen navrhovat** nabídne také analytický účet, i když se druh nákladu nemění.

#### Předkontace a účet Dal na řádku

V podvojném účetnictví jsou v podrobnostech položky vedle nákladového účtu (strana MD) ještě dvě
pole, takže řádek nese celou dvojici účtů:

- **Předkontace** vybere předkontaci řádku. Doplní nákladový účet (MD) a závazek (Dal), pokud je
  řádek ještě nemá. Vyplněný účet má vždy přednost.
- **Účet Dal** je protiúčet řádku (závazek), například 325 u účtenky. Prázdné pole použije účet
  závazku z karty dodavatele, u zahraničního dodavatele účet firmy pro zahraniční dodavatele,
  jinak závazek z předkontace dokladu (obvykle 321). Účet, který se použije, ukazuje prázdné pole
  jako nápovědu („z karty partnera“ nebo „z předkontace“) a po změně dodavatele se přepočítá. Zadat lze aktivní závazkový účet třídy 3 mimo DPH a zálohy.
  Všechny řádky dokladu musí mít stejný protiúčet, protože úhrada z banky nebo pokladny uzavírá
  jeden závazek dokladu. U finální faktury navázané na zálohu a u daňového dokladu k platbě se
  protiúčet z řádku použít nedá.

Závazek dokladu bez protiúčtu na řádku určuje aplikace v tomto pořadí:

1. **Účet Dal na řádku** (nebo závazek z předkontace řádku).
2. **Ručně zvolená předkontace** dokladu při zaúčtování.
3. **Účet závazku na kartě dodavatele** (např. 321.200 pro tuzemské faktury), viz
   [Klienti](18_Klienti.md).
4. **Účet závazku pro zahraniční dodavatele** z nastavení firmy (např. 321.300), pokud je země
   dodavatele jiná než země firmy, viz [Nastavení](96_Nastaveni.md).
5. Závazek z předkontace dokladu, u účtenky případně účet závazku pro účtenky z nastavení firmy.

Úhrady bankou, pokladnou, kartou i zápočtem vyrovnají účet, na kterém závazek dokladu vznikl.
Zúčtování zaplacené zálohy konečnou fakturou jde proti stejnému závazku jako faktura. Dobropis
k zaúčtované faktuře jde na účet, na kterém leží faktura, i když se mezitím změnila karta
dodavatele. Výjimkou je doklad, který zúčtovává zálohu vedenou přímo na závazku (předkontace
zúčtování zálohy se stejnými účty): ten zůstává na závazku z předkontace, protože tam leží úhrada
zálohy. Změna karty nebo nastavení platí pro nově zaúčtované doklady, už zaúčtované se samy
nepřeúčtují. Při přeúčtování (oprava dokladu, hromadné přeúčtování) přejde na nový účet jen doklad,
který ještě nemá žádnou úhradu. Doklad uhrazený celý nebo zčásti (banka, karta, pokladna,
zápočet) zůstane na účtu, na kterém je zaúčtovaný a který úhrada vyrovnala. Stejně se chová
účet závazku pro účtenky z nastavení firmy.

Středisko, zakázku a další dimenze řádku zadáte ikonou dimenzí u popisu položky (viz
[Dimenze](114_Dimenze.md)), do deníku se propíšou na řádky zápisu.

U uložených řádků může aplikace zobrazit návrh se zdrojem, jistotou a stručným důvodem. Druh i účet se do řádku zapíšou až
po kliknutí na **Použít**, nejasný nebo rozporný návrh se sám neaplikuje. Ruční volba má přednost a u dobropisu se zachová
věcný druh původního výdaje, při zaúčtování se pouze obrátí strany.

**Účet jako minule.** Koncept ukáže nad položkami štítek **Jako minule: 518.003 · 7× z 8** (účet a počet dokladů),
když účet plyne z dosavadního účtování firmy:

1. Stejná hlavní položka od téhož dodavatele se aspoň dvakrát zaúčtovala vždy na stejný účet. Dodavatel, který
   fakturuje zboží i služby, se tak rozliší podle položky. Čísla v textu (období, množství) se neporovnávají.
2. Z posledních deseti dokladů dodavatele (přednostně za poslední dva roky) šlo aspoň 80 %, nejméně však tři, na stejný
   účet, nebo se na něm shodly čtyři poslední doklady. U dodavatele se dvěma doklady stačí, když se shodují oba.
3. Dodavatel je nový a stejná položka od jiných dodavatelů se aspoň třikrát zaúčtovala na jeden účet.

Tlačítko **Použít** doplní účet do položek, které
nemají vlastní účet ani návrh z pravidla. Pokud by položky bez účtu jinak spadly na výchozí účet (typicky 518) a
dodavatel se dosud účtoval jinam, zobrazí se upozornění s tlačítkem **Opravit na …**, které chybu opraví jedním
kliknutím. Výpočet je deterministický z vašeho deníku, AI se při něm nevolá. Stejnou historii dodavatele používá
i Automat pro doporučení pravidel účtování přijatých faktur
([§ 53](53_Automat.md)); katalog klíčových slov slouží jen pro dodavatele bez historie.

Když účet neurčí položky, pravidlo ani historie dodavatele a firma má zapnutou AI asistenci pro přijaté faktury,
spočítá se při otevření konceptu AI návrh (viz [§ 53.11.9](53_Automat.md#53119-ai-navrhy-uctovani)).

**Ceny s DPH (brutto režim).** Přepínačem **Ceny položek včetně DPH** (u DPH v hlavičce) lze zadat položky **včetně DPH**
(typicky účtenka nebo paragon), takže celková částka sedí na haléř. DPH se pak počítá „shora" koeficientovou metodou
(§ 37 ZDP). Zadání ceny do sloupce „Celkem s DPH" respektuje aktuální režim (nepřepíná ho), jednotková cena se v detailu
i PDF zobrazuje jako netto. Funguje stejně jako u vystavených faktur, viz
[§ 15.2.6](15_Faktura_editor.md#1592-hlavicka). AI import účtenek režim nastaví sám.

### 23.11.7 Daňová uznatelnost a nárok na odpočet

V boxu **Klasifikace** jsou dva nezávislé příznaky, které řídí, jak faktura vstupuje do daňových výkazů:

<!-- cols: 30 34 36 -->
| Příznak | Možnosti | Co ovlivňuje |
|---|---|---|
| **Nárok na odpočet DPH** | Plný nárok, Bez nároku na odpočet, Krácený nárok (poměrný §75), Krácený koeficientem (§76) | evidenci DPH |
| **Daňově uznatelný náklad** | ano, ne | daň z příjmů (DPFO, DPPO) |

**Nárok na odpočet DPH:**

- **Plný** (výchozí) - standardní odpočet, faktura jde do Knihy DPH, DPHDP3 (ř. 40 až 45) i Kontrolního hlášení.
- **Bez nároku** - faktura **vůbec nevstupuje** do evidence DPH (Kniha DPH, DPHDP3, KH), je to jen účetní náklad.
  Typicky reprezentace, osobní spotřeba.
- **Krácený (poměrný §75)** - odpočet jen v poměrné výši (například auto 70 % pro ekonomickou činnost). Po výběru zadáte
  **Odpočet %** a o toto procento se zkrátí základ i daň odpočtu v Knize DPH a DPHDP3 (ř. 40 až 45), zbytek je nedaňová část.
- **Krácený (koeficientem §76)** - pro **společné vstupy** používané zároveň pro plnění s nárokem na odpočet i pro plnění
  osvobozená bez nároku (§ 51), typicky nájem, energie, účetní služby u firem, které mají i osvobozené příjmy (pronájem,
  finanční nebo zdravotní služby). Na rozdíl od §75 se procento **nezadává na dokladu**: je to jeden **koeficient za celou
  firmu a rok**, spočtený z poměru zdanitelných a osvobozených plnění (podrobně
  [Výkazy DPH, Krácený odpočet § 76](41_Vykazy_DPH.md#41138-kraceny-odpocet-76-koeficient)). Než administrátor nebo účetní pro daný
  rok nastaví **zálohový koeficient**, doklad s touto volbou nejde **ani zaúčtovat, ani zahrnout do přiznání**, aplikace
  to odmítne srozumitelnou chybou.

**Daňově uznatelný náklad** řídí pouze daň z příjmů. V podvojném účetnictví se náklad vždy normálně projeví ve výsledku
hospodaření, když je příznak vypnutý, DPFO a DPPO jej přičtou zpět jako nedaňový. Při automatickém zaúčtování aplikace
zachová věcný druh nákladu a použije jeho nedaňovou analytiku: `501.990`, `511.990`, `518.990` nebo `548.990`. Konkrétní
pravidlo či ruční účet má přednost, takže reprezentace zůstane na `513`, sociální náklad na `528` a dar na `543`.
S DPH to nesouvisí (faktura může mít odpočitatelné DPH a být daňově neuznatelná, i naopak).

Oba příznaky jsou vidět i v **detailu** přijaté faktury (box Měna/DPH).

**Zaúčtování i u „Bez nároku", „Krácený (§75)" a „Krácený (§76)".** Zaúčtování přijaté faktury do
[Účetního deníku](52_Ucetni_denik.md) umí zpracovat i doklady s nárokem **Bez nároku** (celá částka včetně DPH jde na
nákladový účet, žádné 343) a **Krácený (§75)** (na účet 343 jde jen poměrná uplatněná část DPH, zbytek DPH jde spolu se
základem do nákladu). U **Krácený (§76)** se do deníku zaúčtuje **celá** DPH na účet 343, stejně jako u plného nároku,
protože krácení koeficientem se jednotlivého zápisu netýká, řeší se souhrnně až v přiznání DPH (ř. 52 a 53, viz
[Výkazy DPH](41_Vykazy_DPH.md#41138-kraceny-odpocet-76-koeficient)).

**Reverse charge s omezeným nárokem.** Povinnost přiznat daň při samovyměření na nároku nezávisí, takže samovyměřená
daň jde na výstup (účet 343.200, v přiznání například ř. 12) vždy v plné výši. Odpočet se řídí nárokem: u **Bez nároku**
žádný (ř. 43 zůstane prázdný) a celá samovyměřená daň je nákladem spolu se základem, u **Krácený (§75)** jde na 343.100
jen poměrná část a zbytek do nákladu, u **Krácený (§76)** jde na 343.100 celá daň a krácí se až v přiznání. Typicky jde
o službu ze třetí země přijatou identifikovanou osobou, která daň přiznává, ale nárok na odpočet nemá.

**Firma neplátce nebo identifikovaná osoba.** Není-li firma k DUZP dokladu plátcem DPH, tuzemský nákup dostane kód
`mimo` (do přiznání ani kontrolního hlášení nejde) a DPH je součástí nákladu bez ohledu na zvolený nárok. Nabídka
**Členění DPH** pak kódy odpočtu (40, 41 …) neukazuje. Samovyměření identifikované osoby (služba nebo zboží z EU,
kódy 24e, 23, 24) zůstává: položka ukáže stav **samovyměření bez odpočtu**, daň se přizná na ř. 3, 5 nebo 12 a zaúčtuje
na 343.200 a do nákladu, odpočet ř. 43 ani účet 343.100 nevzniká.

**Interní číslo se řídí daňovým typem.** Prefix automaticky generovaného interního čísla (viz
[§ 23.11.5](#23115-povinna-pole)) odpovídá těmto dvěma příznakům: **PF/PN** plný nárok (uznatelný/ne), **KU/KN** krácený
§75, **KR/RN** krácený §76, **NU/NN** bez nároku. Když u už očíslované faktury daňové uplatnění **změníte**, přepíše se jen
**prefix** (`PF2602001` dá `NN2602001`), číselná řada `{YYMM}{CCC}` i ručně zadaná čísla zůstanou. Počítadlo je **sdílené
za vaši firmu a měsíc napříč všemi prefixy**, takže čísla jsou v rámci měsíce souvislá bez ohledu na daňový typ. Případné
mezery po smazaných konceptech jsou u interního označení neškodné (na rozdíl od vystavených faktur se u přijatých dokladů
souvislá řada nevyžaduje).

**Samostatné řady podle typu dokladu.** Ve výchozím nastavení se všechny přijaté doklady (faktury, účtenky, dobropisy,
zálohy i daňové doklady k platbě) číslují jednou společnou řadou. V `Nastavení → Fakturace → Číslování faktur`, v části
**Přijaté doklady** můžete přepnout **Číselné řady** na **Samostatná řada pro každý typ dokladu**. Faktury pak dál
jedou podle šablony pro faktury a ostatní typy dostanou vlastní šablonu i vlastní počítadlo. Výchozí šablony jsou
`UC{YY}{MM}{CCC}` pro účtenky, `DD{YY}{MM}{CCC}` pro dobropisy, `ZD{YY}{MM}{CCC}` pro zálohy a `DZ{YY}{MM}{CCC}`
pro daňové doklady k platbě. Šablony se musí lišit předponou, aby šlo číslo vždy přiřadit k jeho řadě, jinak
aplikace nastavení neuloží. Přepnutí se týká jen nově přijatých dokladů. Už očíslované doklady srovnáte
přečíslováním (viz níže). Změníte-li u očíslovaného dokladu typ, číslo zůstane ze staré řady, dokud měsíc
nepřečíslujete.

**Číslování podle data.** Ve stejné části nastavení zvolíte v poli **Číslovat přijaté
doklady podle data**, z kterého data dostane interní číslo měsíc a rok: **Datum vystavení** (výchozí), **Datum přijetí**
nebo **DUZP**. Faktura vystavená 28. 10. a přijatá 3. 11. dostane podle data přijetí číslo listopadu (`PF2611001`),
podle data vystavení číslo října (`PF2610001`). Doklad, který zvolené datum nemá (například bez DUZP), se čísluje podle
data vystavení. Nastavení platí pro každé přidělení čísla, tedy pro ruční přijetí, hromadné přijetí, schválení
i doklady z AI vytěžení, ISDOC, e-mailové schránky a importů, a také pro řady z číselníku řad. Už očíslované doklady se
změnou nastavení nemění, do měsíců podle nového data je srovná přečíslování.

**Přečíslování podle data.** Interní číslo dostane doklad při přijetí, takže pořadí čísel v měsíci odpovídá pořadí,
v jakém jste doklady přijímali, ne datu vystavení. Hromadné **Označit jako přijaté** v seznamu přijímá vybrané
doklady v pořadí podle data vystavení. Doklady očíslované v jiném pořadí srovnáte v menu `Nákup → Přečíslování`:

1. V poli **Číslovat podle data** zvolte datum vystavení, datum přijetí nebo DUZP. Předvyplněné je nastavení firmy
   **Číslovat přijaté doklady podle data**.
2. Zvolte měsíc. Pro rozsah vyplňte i **Do měsíce** a v poli **Číselná řada** případně vyberte řadu. Zobrazí se náhled se sloupci **Vystaveno** a **Přijato** (při řazení podle DUZP i **DUZP**) a se
   současným a novým číslem každého dokladu.
3. Klikněte na **Přečíslovat** a potvrďte. Ve výchozím měsíčním režimu se zvolené datum uloží do nastavení firmy, takže podle něj dostávají číslo i nově přijaté doklady.

Stránka má dva režimy a úvodní text nad náhledem vždy popisuje ten, který je zvolený:

- **Výchozí režim** (pole **Číselná řada** na výchozí volbě a bez **Do měsíce**) čísluje automaticky očíslované
  doklady měsíce v převzatých měsíčních řadách znovu od 1 a zvolené datum uloží do nastavení firmy. Doklady
  s číslem z vlastní číselné řady (založené v `Nastavení → Číselné řady`) nemění. Náhled je uvede mezi ponechanými
  čísly s důvodem „číslo z vlastní číselné řady“ a nabídne tlačítko **Přepnout na číselné řady**.
- **Režim podle číselných řad** (vybraná řada, volba všech řad nebo rozsah měsíců) přerozdělí mezi doklady jejich
  stávající čísla uvnitř období, ve kterém má řada vlastní počítadlo. Mezery v řadě zůstanou a počítadlo řady se
  nemění. Doklady se stejným datem drží své dosavadní pořadí podle čísla. Zvolené datum se do nastavení firmy neukládá.

Pokud se doklady od načtení náhledu změnily, přečíslování neproběhne. Aplikace to oznámí nad náhledem
a tlačítkem **Načíst nový náhled** načte aktuální stav ke kontrole a novému potvrzení.

Ve sloupci **Poznámka** uvidíte také shodu čísla dodavatele, DIČ a DUZP s archivovaným podaným kontrolním hlášením. U souhrnného oddílu aplikace upozorní na podané hlášení za dané období. Přepisuje se interní číslo, číslo dodavatele v podání zůstává stejné.

Zvolené datum určuje, které doklady do měsíce patří, i jejich pořadí. Doklad, který zvolené datum nemá, se řadí podle
data vystavení a náhled u něj uvede „bez data přijetí, řazeno podle data vystavení“ (u DUZP obdobně). Přečíslují se jen
automaticky očíslované doklady zvoleného měsíce. Každá řada začne znovu od 1 a doklady jdou podle zvoleného data.

Doklad, který podle zvoleného data patří do měsíce, ale má automatické číslo jiného měsíce, dostane číslo tohoto
měsíce. Například faktura vystavená 30. 7. a přijatá 2. 8., očíslovaná podle data vystavení červencovým číslem, dostane
při přečíslování srpna podle data přijetí srpnové číslo. Náhled u ní ve sloupci **Poznámka** uvede například „číslo z 07/2026,
přesune se do tohoto měsíce“. Číslo v původním měsíci se tím uvolní, řada původního měsíce se
jinak nemění a uvolněné číslo se znovu nevydá. Doklad zůstane beze změny a náhled uvede důvod mezi ponechanými čísly,
když je sám po uzávěrce nebo uzamčený k datu, když jeho číslo patří do měsíce po uzávěrce nebo uzamčeného, nebo když je
po uzávěrce či uzamčený přečíslovaný měsíc. Doklad s číslem zvoleného měsíce, jehož zvolené datum leží v jiném měsíci,
si číslo nechá („číslo tohoto měsíce, zvolené datum leží v jiném měsíci“), nová čísla ho přeskočí a do jeho měsíce ho
přesune přečíslování toho měsíce.

Ručně zadaná a cizí čísla zůstanou beze změny a nová čísla je přeskočí. Interní číslo se přepíše i
v účetním deníku (číslo dokladu a popis zápisu, včetně storna, a text řádku bankovní úhrady, například „Úhrada FP …“)
a v popisu příjemky. Do kontrolního hlášení jde číslo
dodavatele, takže přečíslování na daně vliv nemá. Po uzávěrce se čísla nemění: měsíc v uzavřeném nebo právě
uzavíraném účetním období, v roce s dokončenou roční uzávěrkou daňové evidence nebo v období uzamčeném k datu
přečíslovat nejde. Přečíslování je vyhrazené účetní, klient ho nevidí.

**Přečíslování dalších agend.** Stránka má záložky **Přijaté doklady**, **Pokladna**, **Ostatní pohledávky**,
**Ostatní závazky** a **Interní doklady**. Záložka se ukáže jen tomu, kdo má právo zápisu do dané agendy; na stránku
vede i položka **Přečíslovat podle data** v nabídce „…" seznamu pokladny, ostatních pohledávek a závazků a interních
dokladů. Řady těchto agend běží po letech, proto se nečíslují od 1: přečíslování vezme čísla, která automaticky
očíslované doklady měsíce v řadě už mají, a rozdá je dokladům znovu podle data. Ostatní měsíce ani počítadlo řady se
nezmění a v řadě nevznikne díra. Rozhoduje datum úhrady u pokladny, datum vzniku u ostatních pohledávek a závazků
a datum účetního případu u interních dokladů.

- **Pokladna** se přečísluje po jednotlivých pokladnách. Ve výchozím režimu vstupují do náhledu výdajové doklady bez DPH. U vybrané příjmové řady lze potvrdit, že doklady byly pouze interní a nikdo je nedostal. Doklady s DPH i doklady evidované v EET si číslo nechávají.
- **Ostatní pohledávky a závazky** se přečíslují zvlášť. Pohledávka navázaná na vydanou fakturu si číslo nechává.
- **Interní doklady** se přečíslují všechny automaticky očíslované. Ruční zápisy deníku bez interního dokladu se
  nemění, i když čerpají z téže řady.

Ve všech agendách se přepíše i číslo dokladu a popis zápisu v účetním deníku včetně storna a přeúčtování. Pravidla
pro uzávěrky a zamčené období platí stejně jako u přijatých dokladů. Vydané faktury a bankovní výpisy se
nepřečíslovávají: číslo vydané faktury už má odběratel a číslo bankovního dokladu určuje výpis banky.

#### Rekapitulace DPH dle dokladu (§ 73 ZDPH)

Pod položkami je box **Rekapitulace DPH** se základem a daní **za každou sazbu**. Hodnoty se dopočítají ze řádků, ale pokud
doklad dodavatele uvádí kvůli zaokrouhlení jiný **základ** nebo **DPH**, můžete je **přepsat** přesně podle dokladu. Důvod
je daňový: nárok na odpočet je svázaný s **částkou daně uvedenou na dokladu** (§ 73 odst. 6 ZDPH), proto je primární shoda
s dokladem, ne náš přepočet.

- Přepsat lze základ i DPH, samostatně pro každou sazbu. Ručně upravené pole je zvýrazněné, odkaz **Spočítat automaticky**
  vrátí vypočtenou hodnotu.
- Přepsání se uloží do faktury a promítne se konzistentně do **přiznání DPH, kontrolního hlášení, Knihy DPH** i do **daně
  z příjmů** a daňového optimalizátoru.
- Při **AI importu** se rekapitulace předvyplní automaticky dle dokladu (pro jednu i více sazeb), pokud sedí v toleranci.
- Box se nezobrazuje u **reverse charge** (na dokladu zahraničního dodavatele není česká DPH).

#### Účetní alokace části dokladu

Pokud jedna faktura obsahuje podnikatelskou i přesně oddělitelnou osobní nebo nedaňovou část, klikněte v rekapitulaci
na **Rozdělit odpočet a zaúčtování**. Importované položky ani částky dodavatele se tím nemění. Pro každou sazbu vznikne
podnikatelský řádek a lze přidat další alokaci, například:

- podnikatelská část - plný odpočet, účet 518,
- osobní spotřeba společníka - bez nároku na odpočet, účet 355,
- osobní spotřeba zaměstnance - bez nároku na odpočet, účet 335,
- firemní nedaňový náklad - bez nároku, příslušný nákladový účet.

U osobní části zadejte známou částku **Celkem s DPH**. Základ a DPH se rozdělí podle rekapitulace sazby a podnikatelský
řádek se dopočítá jako zbytek. Součet alokací musí přesně odpovídat rekapitulaci každé sazby, jinak doklad nelze uložit.
Samostatně oddělená osobní položka není poměrný odpočet podle § 75: do evidence DPH vstoupí jen podnikatelská alokace
a příznak „Použit poměr" zůstane **NE**.

Při zaúčtování aplikace vytvoří jeden závazek 321 za celý doklad, ale jednotlivé alokace rozdělí na zvolené účty. Například
kombinace podnikatelské služby a osobní spotřeby společníka se zaúčtuje jako `518 + 343 + 355 / 321`. Účetní alokace nejsou
dostupné u dokladů s reverse charge.

V daňové evidenci se účet u alokace nezadává. Do daňových výdajů v peněžním deníku jde jen podnikatelská část, osobní
a nedaňová část je v deníku nedaňovým výdajem. Platí to pro úhradu z banky i z pokladny a také pro pohyb, který jste
v peněžním deníku ručně nebo bankovním pravidlem zařadili jako daňový výdaj. Částečná úhrada se rozdělí ve stejném
poměru. Úhrada z banky zůstane spárovaná na celou částku dokladu.

**Rozpis má přednost před hlavičkou.** Do přiznání a kontrolního hlášení jde nárok na odpočet z jednotlivých částí
rozpisu, hlavička ani položky o něm nerozhodují. Detail proto v kartě **Daňové zařazení** ukazuje nárok **podle rozpisu
DPH**, u rozpisu s různým nárokem **Smíšený** se základem a daní každé části, a upozorní, když se nárok v hlavičce
od rozpisu liší. Změníte-li v editoru nárok v hlavičce, promítne se do rozpisu jen tehdy, když měl celý rozpis stejný
nárok jako hlavička. Rozpis s různým nárokem upravte přímo v rozpisu (nebo akcí **Změnit DPH zařazení**), uložení
samotné hlavičky aplikace odmítne. Doklad se sám nemění, dokud ho neupravíte.

> [!WARNING]
> **Druh výdaje a alokace DPH jsou dvě různé věci.** Druh se volí na položce podle toho, co bylo nakoupeno. Alokace
> rozděluje částku jedné sazby mezi podnikatelské, osobní a nedaňové použití a současně určuje nárok na odpočet. U více
> sazeb musí sedět každá sazba samostatně, aplikace nedovolí uložit rozpad, jehož součet se liší od rekapitulace dodavatele.

#### Dodavatel neplátce DPH znamená bez nároku na odpočet

Pokud je dodavatel **neplátce DPH**, aplikace nastaví **Bez nároku na odpočet**. Uplatnit odpočet by byla
daňová chyba (neoprávněný odpočet v ř. 40 přiznání nebo v sekci B kontrolního hlášení). MyÚčto proto plátcovství dodavatele
**sleduje a vynucuje**:

- **Zjištění plátcovství** - autoritativně z **ARES** podle IČO (CZ), u zahraničních EU subjektů z **VIES** podle DIČ.
  Ověří se online při výběru nebo editaci dodavatele ve formuláři (výsledek se cachuje 24 hodin).
- **Volba v editoru** - pod zaškrtávátkem **Reverse charge** je přepínač **Dodavatel je plátce DPH**. Nastaví se
  automaticky podle ARES a VIES, ale můžete ho vědomě přepsat.
- **Vynucení u neplátce** - když je dodavatel neplátce, faktura se automaticky nastaví na **Nárok na odpočet = Bez nároku**,
  sazby a částky již uvedené na dokladu zůstávají ke kontrole. Vyčíslená daň bez odpočtu je součástí nákladu,
  celkový závazek se nezmění. Samotné zjištění neplátcovství nepřepisuje částky dodavatelského dokladu.
- **AI import** - extraktor plátcovství ověří a u neplátce (signál „DIČ: Neplátce DPH", nebo žádné DIČ a žádná DPH na
  řádcích, případně ARES) odpočet automaticky zakáže a doplní varování (viz [AI extrakce](25_AI_extrakce.md)).
- **Import ISDOC, PDF s ISDOC a Pohoda XML** - doklad od neplátce vznikne rovnou s **Bez nároku na odpočet**.
  Výjimkou je **reverse charge**, kde si daň samovyměříte a odpočet uplatníte.

Plátcovství dodavatele je vidět i ve **výpisu klientů a dodavatelů** jako štítek *Plátce DPH* (viz
[§ 18.1](18_Klienti.md#1871-seznam-klientu)).

**Zpětná oprava existujících dodavatelů.** Jednorázově spusťte `php api/bin/backfill-vendor-vat-payer.php`. Skript podle
ARES a VIES doplní příznak plátcovství a u neplátců opraví už zaevidované přijaté faktury (zakáže odpočet, sazby na 0 %,
**celková částka beze změny**). Výchozí běh je **dry-run** (jen náhled), zápis až s `--apply`.

### 23.11.8 Platba v jiné měně (multi-currency)

Klikněte na **Platba v jiné měně než měna faktury**, pokud máte tento scénář: faktura je v USD (1000 USD), ale platíte ji
z účtu v CZK (banka konvertuje na přibližně 24 500 Kč s 1 až 2% spreadem či poplatkem). V tomto bloku zadáte:

- měnu platebního účtu (například CZK),
- kurz platba na měnu faktury (například 0,0408 USD za CZK, nebo opačně podle rozhraní),
- kolik reálně odešlo z účtu (24 500 CZK).

Aplikace automaticky vypočte:

- **ekvivalent v měně faktury**, pro spárování proti částce k úhradě,
- **kurzový rozdíl** v základní měně (CZK). Záporný je kurzová ztráta, kladný zisk. Zaznamenává se pro reporting a účetně se
  automaticky promítne do správných řádků výkazů DPH.

### 23.11.9 Klasifikace DPH: co doplní aplikace a kdy ji nechá prázdnou

Pole **Klasifikace DPH** v sekci *Klasifikace* můžete nechat prázdné. Kód doplní aplikace při uložení podle sazby, **země
dodavatele**, reverse charge a plátcovství vaší firmy k datu dokladu. Hlavička dokladu kód jen přebírá z řádků, ručně
vybraný kód nikdy nepřepíše. Kompletní tabulka kódů i pravidel je ve [Výkazech DPH](41_Vykazy_DPH.md#411310-automaticke-prirazeni-klasifikace).

Tři situace, kdy zůstane klasifikace **prázdná záměrně**, a aplikace vás na to upozorní nad dokladem:

- **Poplatek orgánu veřejné moci** (soudní, správní, kolek, evropský platební rozkaz, `Gerichtskosten`, `court fee`). Orgán
  při výkonu veřejné správy není osobou povinnou k dani (§ 5 odst. 4 ZDPH), takže plnění není předmětem daně **ani
  u zahraničního soudu či úřadu**: nesamovyměřuje se podle § 9 odst. 1 a doklad nepatří do přiznání ani do kontrolního
  hlášení. Účetně je to běžný náklad, typicky 538 (Ostatní daně a poplatky). Jde-li přesto o běžnou přijatou službu,
  vyberte klasifikaci ručně.
- **Nulová sazba od tuzemského dodavatele** (osvobozené plnění, nákup od neplátce). Nula sama nerozliší osvobození bez nároku
  od plnění mimo předmět daně, takže kód vybírá účetní.
- **Sazba, kterou český číselník nezná** (například německých 19 %). Cizí daň nelze uplatnit jako odpočet, takže se nepřiřadí
  ani `40`, ani `41`. Upozornění `Doklad nese DPH, ale nemá klasifikaci` říká, že bez zásahu doklad do přiznání ani do KH
  nevstoupí. Zkontrolujte sazby.

**Automatika je pomůcka, ne rozhodnutí.** Daňové zařazení dokladu zůstává na uživateli a jeho účetní, návrh je vždy přepsatelný.

### 23.11.10 Reverse charge z EU: pořízení zboží vs. služba

Typický případ: nákup **zboží od EU dodavatele** (například auto z Německa). Doklad je vystaven **bez DPH** (osvobozené
intrakomunitární dodání) a daň si samovyměříte v ČR. Správné zaevidování:

<!-- cols: 22 39 39 -->
| Co | Zboží z EU (pořízení z JČS) | Služba z EU nebo 3. země |
|---|---|---|
| **Sazba na řádcích** | tuzemská **21 %** (případně 12 %) | tuzemská **21 %** |
| **Klasifikační kód** | **23** „Pořízení zboží z JČS" | **24** „Přijetí služby" |
| **Přiznání DPH** | ř. 3 (samovyměření) a ř. 43 (odpočet), u majetku navíc ř. 47 | ř. 5 nebo 12 a ř. 43 |
| **Kontrolní hlášení** | sekce **A.2** | - |
| **DUZP** | **§ 25**: 15. den měsíce po dodání, pokud doklad nebyl vystaven dříve | den uskutečnění služby |

Klíčové principy:

- **Sazba 0 % na řádku je chyba**, samovyměření by vyšlo nulové. Sazba na řádku je *nominální* (daň na dokladu zůstává 0,
  částka k úhradě se nemění), výkazy z ní dopočítají samovyměřenou daň i zrcadlový odpočet. Pojistka: pokud řádek
  s klasifikací reverse charge přesto sazbu nemá, výkazy použijí sazbu klasifikačního kódu (21 %).
- **Doklad se do období DPH zařadí podle DUZP.** Povinnost přiznat daň vzniká k DUZP bez ohledu na to, kdy faktura fyzicky
  dorazila (§ 25 odst. 1), a pozdní doklad neblokuje ani odpočet (§ 73 odst. 1 písm. b, nárok lze prokázat jiným způsobem,
  například protokolem o převzetí, smlouvou a platbou). Pozdě vystavená faktura za zboží převzaté v dubnu tak patří do
  **května** (DUZP 15. 5.), ne do měsíce vystavení.
- **Kurz ČNB se váže k DUZP** (§ 4 odst. 8, den vzniku povinnosti přiznat daň).
- **Datum dodání vyplňte.** Je to jediný vstup, ze kterého jde § 25 spočítat. Aplikace z něj DUZP **nepřepíše**, porovná ho
  s tím, co máte zadané, a když se rozejdou, upozorní. Prázdné datum dodání znamená, že § 25 nelze ověřit, a doklad to řekne
  nahlas místo toho, aby si datum domyslel.
- **AI import tohle vše nastaví sám**, viz [AI extrakce](25_AI_extrakce.md).
- **Ruční zadání a strukturované importy** odvodí kód položky z jejího druhu nákladu: skladová karta, materiál a drobný
  hmotný majetek jsou zboží (z EU 23, ze 3. země 25), ostatní položky služba (z EU 24e, ze 3. země 24). Kód položky jde
  vždy změnit v jejích podrobnostech v editoru.

> [!WARNING]
> U **vybraných osobních automobilů** pohlídejte limit odpočtu dle § 72 (strop základu 2 000 000 Kč a DPH 420 000 Kč).
> Aplikace ho nehlídá.

### 23.11.11 Zaúčtování dobropisu

Přijatý dobropis (typ dokladu **Dobropis**, viz [§ 23.11.5](#23115-povinna-pole)) se umí zaúčtovat do
[Účetního deníku](52_Ucetni_denik.md) automaticky stejně jako běžná faktura. Aplikace pozná opravný doklad (typ Dobropis,
nebo záporná celková částka) a zápis automaticky **otočí strany MD/Dal** a použije absolutní částku, takže výsledný zápis
v deníku je čitelný (kladné částky na správné straně), ne matoucí záporná čísla. Funguje stejně v CZK i v cizí měně.

V editoru dobropisu vyberte v poli **Opravovaná faktura** také opravovanou přijatou fakturu od stejného dodavatele. Vazba je nepovinná, ale zajišťuje
dohledatelnou návaznost v obou detailech a správné promítnutí vráceného drobného majetku a kontrolního hlášení. Jednu
původní fakturu může opravovat více částečných dobropisů. Pokud vazbu nevyplníte, automatika ji nesmí odhadnout podle samotné
podobné částky.

**Zápočet dobropisu s fakturou.** V daňové evidenci se přijatý dobropis s vyplněnou opravovanou fakturou při přijetí
s fakturou automaticky započte, pokud faktura ještě není celá zaplacená: faktuře klesne **Zbývá uhradit** o částku
dobropisu, dobropis je vyrovnaný a dodavateli platíte jen rozdíl, který se spáruje s bankou. Pokryje-li dobropis celou
fakturu, je zaplacená i faktura. V podvojném účetnictví se dobropis automaticky nezapočítává, jen tlačítkem, a cizoměnový
dobropis s jiným kurzem, než má faktura, tam započíst nejde (kurzový rozdíl by zůstal na saldokontu).
Zápočet se dělá jen v plné výši dobropisu. V detailu dobropisu ho zrušíte tlačítkem **Zrušit zápočet**, starší dobropis
započtete tlačítkem **Započíst s fakturou**. Do [peněžního deníku](74_Danova_evidence.md) zápočet nevstupuje, výdajem je
až skutečně zaplacený zbytek. DPH se nemění. U plátce DPH se zaplacený zbytek dělí na daňový výdaj a DPH podle faktury
po odečtení dobropisu, ne poměrem celé faktury: stornuje-li dobropis jen položku s jednou sazbou, má zbytek jiný podíl
DPH než celá faktura. Úhrada zaplacená ještě před zápočtem se dělí podle celé faktury a zápočet ji zpětně nemění, ani
v uzavřeném roce. Rozdíl ukáže peněžní deník ke dni zápočtu řádkem **Oprava rozdělení dřívějších úhrad po zápočtu
dobropisu** s nulovou částkou, který o rozdíl upraví daňový výdaj a opačně DPH.

**Zápočet s jinou fakturou podle dohody o zápočtu.** Opravuje-li dobropis fakturu, kterou už
jste zaplatili, a dodavatel s vámi uzavřel dohodu o zápočtu, započtete ho v podvojném
účetnictví s jinou otevřenou fakturou téhož dodavatele. V detailu dobropisu vyberte **Fakturu
k zápočtu** (nabízí se jen otevřené faktury téhož dodavatele ve stejné měně se zbytkem alespoň
ve výši dobropisu), zadejte **Datum dohody** a potvrďte **Započíst**. Nic se neúčtuje: dobropis
i faktura jsou na účtu 321 téhož dodavatele a od data dohody jsou v saldokontu oba vyrovnané.
Uzávěrková kontrola K3 je od toho dne vede jako jednu skupinu s cílovou fakturou. Vazba na
opravovanou fakturu zůstává. Zápočet se odmítne pro cizího dodavatele, jinou měnu nebo kurz,
jiný saldokontní účet, nízký zbytek, datum dřív než doklady a pro uzavřené nebo zamčené období
(v něm nejde ani zrušit). Daňová evidence zápočet s jinou fakturou nepodporuje. Totéž umí API
(`POST /api/v1/purchase-invoices/{id}/credit-note-offset` s `target_invoice_id` a `offset_on`)
a MCP nástroj `set_purchase_credit_note_offset` s potvrzením uživatele.

**Kladný dobropis.** Dobropis musí mít zápornou částku. Když ho zadáte kladně, editor ukáže
varování a u konceptu tlačítko **Otočit znaménko**, které otočí znaménko ceny u kladných řádků.
Změna se projeví až uložením konceptu. Přijatý nebo zaúčtovaný dobropis tlačítko nemá, opravte
ho stornem a novým dokladem. Kladný dobropis nejde započíst a mezi závazky k úhradě se
nezobrazuje.

**Zápočet proti účtu** se u dobropisu nenabízí ani nepovolí, dobropis se vyrovná zápočtem
s fakturou nebo vrácením peněz.

### 23.11.12 Kurz cizí měny a jeho přenačítání

Kurz na dokladu se váže k **rozhodnému dni**, tím je DUZP, a když na dokladu není, datum vystavení. Tentýž den používá
i evidence DPH a přepočet do účetního deníku.

**Když rozhodný den nebo měnu změníte, aplikace kurz sama přenačte**, ale jen tehdy, když ho původně sama odvodila z data.
U dokladu s vyplněným DUZP se změnou data vystavení rozhodný den nemění, takže se v takovém případě nic nepřepočítává.

Podle původu kurzu se rozhoduje takto:

<!-- cols: 55 45 -->
| Původ kurzu na dokladu | Přenačte se? |
|---|---|
| Denní kurz ČNB (tlačítko **Načíst z ČNB**) | **Ano**, k novému datu se načte znovu |
| Pevný kurz období (§ 24 odst. 7 ZoÚ) | **Ano**, použije se pevný kurz nového období |
| Ručně zadaný kurz (vepsaný do pole) | Ne |
| Kurz z dokladu dodavatele nebo z importu (ISDOC, AI extrakce z PDF, iDoklad, Fakturoid) | Ne |
| Doklady z doby před zavedením evidence původu kurzu | Ne (původ není známý) |

Když se kurz nepřenačte, aplikace to po uložení **oznámí varováním** a napíše důvod. Kurz si pak zkontrolujte (a případně
přepište ručně nebo znovu načtěte z ČNB). Stejné varování dostanete, když je ČNB nedostupná: doklad se uloží, kurz zůstane
původní.

Kurz **úhrady v jiné měně** ([§ 23.11.8](#23118-platba-v-jine-mene-multi-currency)) se přenačítáním nikdy nemění. Rozdíl
mezi kurzem předpisu a kurzem úhrady je legitimní kurzový rozdíl, ne chyba.

U zaúčtovaného dokladu, který administrátor opravuje vynuceně, se s novým kurzem **přepočte i zápis v účetním deníku**,
aby korunové částky odpovídaly dokladu.

### 23.11.13 Způsob úhrady a platba hotově z pokladny

Pole **Způsob úhrady** s volbou **Hotově** otevře výběr **Pokladna**. Přijatou fakturu tak zaplatíte z pokladny přímo
z editoru, aniž byste přecházeli do modulu Pokladna a doklad tam vypisovali ručně.

- Výchozí volba je **Nepoužít pokladnu**. Nabízejí se **jen korunové** pokladny
  ([§ 32.1](32_Pokladna.md#32111-ciselnik-pokladen)). Bez korunové pokladny se zobrazí hláška „Nemáte založenou žádnou
  korunovou pokladnu - doklad zůstane neuhrazený."
- Vyrovnání se spustí **při uložení faktury** a při přechodu do stavu **Přijatá** nebo **Zaúčtovaná**
  ([§ 23.11.2](#23112-stavy-prijate-faktury)). U konceptu se volba jen uloží a čeká.

Vznikne **výdajový pokladní doklad (VPD)** s účelem „Úhrada přijaté faktury", datem rovným datu vystavení faktury, popisem
„Úhrada přijaté faktury {číslo} hotově" a **celou částkou včetně DPH**. Částečná hotovostní úhrada přijaté faktury
podporovaná není. Doklad se rovnou zaúčtuje (**MD 321 / D analytika pokladny**, u zálohové přijaté faktury
**MD 314 / D pokladna**) a faktura se překlopí na **Uhrazená**. Doklad **nemá vlastní rozpad DPH**, daň už nese sama faktura
a úhrada ji neduplikuje. Pokud má korunová faktura nebo účtenka zaokrouhlení, z pokladny se vydá zaokrouhlený zbytek.
Případný rozdíl proti zaúčtovanému závazku se vypořádá v účetním zápisu úhrady. Totéž platí pro ruční úhradu z detailu.

Zrušení volby smaže pokladní doklad i jeho zápis a vrátí fakturu do předchozího stavu. Změna pokladny doklad přesune.
Ručně vystaveného pokladního dokladu se vyrovnání nikdy nedotkne. Podrobnosti, včetně chování při selhání a při stornu,
jsou u vydané faktury v [§ 15.2.7](15_Faktura_editor.md#1592-hlavicka), u přijaté faktury platí zrcadlově.

Cizoměnovou fakturu nebo účtenku korunová pokladna uhradí v korunách: zbytek přepočtený kurzem dokladu, ke dni dokladu,
bez kurzového rozdílu. Platili-li jste jinou korunovou částkou, pořiďte úhradu ručně v
[Pokladně](32_Pokladna.md#326-krok-za-krokem-uhrada-faktury-z-pokladny), rozdíl se zaúčtuje jako kurzový.

Nepodporuje se **valutová pokladna**, **cizoměnová záloha**, cizoměnový doklad bez kurzu a **daňový doklad k poskytnuté
záloze (DDKP)**, ten se samostatně nehradí. V těchto případech se vyrovnání jen přeskočí (s informativní hláškou)
a faktura se normálně uloží.

### 23.11.14 Detail přijaté faktury

Po uložení nebo přechodu na detail vidíte:

- dodavatele a pod ním řádek **IČO · DIČ · plátce DPH** podle karty dodavatele. Nese-li doklad jiné IČO nebo DIČ než
  karta, pod řádkem je upozornění „Na dokladu je DIČ X, karta má Y" s vysvětlením, že do Knihy DPH a kontrolního hlášení
  jde údaj z dokladu, a s tlačítkem **Převzít údaje z karty** (viz
  [§ 41.13.24](41_Vykazy_DPH.md#411324-dic-protistrany-v-kh-doklad-proti-karte)). Stejné upozornění ukazuje editor
  pod výběrem dodavatele,
- datumy, položky, rozpis DPH, součty, **K úhradě** a pod ní **Uhrazeno** a **Zbývá uhradit**
  (v měně faktury, ze všech úhrad dohromady),
- u uhrazené faktury, kterou evidované úhrady nepokrývají (typicky platba nižší o pár korun nebo eur), upozornění a akci
  **Vyrovnat zbytek**. Ta zbytek zaúčtuje jako zápočet proti zvolenému účtu (321 MD / zvolený účet D), předvolený je účet
  648, u cizí měny 663. Stav ani datum úhrady faktury se nemění, zbytek na 321 se tím vyrovná. Stejnou akci nabízí
  i částečně uhrazená faktura,
- kartu **Daňové zařazení** s přehledem údajů přímo rozhodujících o DPH: reverse charge, plátcovství dodavatele a nárok
  na odpočet včetně procenta u kráceného. Nárok je ten, se kterým doklad opravdu jde do přiznání: u dokladu s rozpisem DPH
  podle rozpisu (u smíšeného rozpisu i po částech). Rozpor mezi hlavičkou, rozpisem a položkami karta vypíše jako
  upozornění. U položek je u kódu vidět, když je přebíjí hlavička bez nároku nebo rozpis DPH. Typ dokladu, klasifikaci DPH (kód i popis), daňovou uznatelnost, dlouhodobý
  majetek, kategorii nákladu a zakázku najdete ve sbalené sekci **Zaúčtování** spolu s kontací dokladu. Tato klasifikace je
  dostupná i před vznikem účetního zápisu. Sekce navíc ukazuje **nákladové pravidlo**, podle kterého se druh nákladu a účet
  určily (viz [§ 23.11.19](#231119-nakladove-pravidlo-a-preuctovani)). Ceny včetně DPH najdete v kartě Měna, u data přijetí
  je označené, jestli pochází z importu, nebo ho zadala účetní (viz [§ 23.11.7](#23117-danova-uznatelnost-a-narok-na-odpocet)),
- u položek **druh nákladu** (služba, materiál, drobný nebo dlouhodobý majetek), jejich vlastní klasifikaci DPH a období
  časového rozlišení,
- sekci **Originální PDF od dodavatele**, pokud jste ho nahráli, můžete ho stáhnout zpět,
- štítek **ISDOC** v hlavičce (a akci **Zdrojový doklad** v menu), který u faktur importovaných ze strukturovaného zdroje
  stáhne původní strojově čitelný originál (viz [§ 23.11.4](#23114-nahrani-dokladu-drag-and-drop-isdoc-a-limity)),
- tlačítka pro **přechod stavu** podle stavu faktury (viz [§ 23.11.2](#23112-stavy-prijate-faktury)),
- **Označit jako uhrazené**, které otevře okno s výběrem **data úhrady** (předvyplněno dneškem) a **způsobu úhrady**
  (viz [§ 23.11.15](#231115-zpusoby-uhrady-prijate-faktury)),
- tlačítko **Smazat**, dostupné jen u konceptu. Pro pozdější stavy použijte **Stornovat**,
- tlačítko **Zaplatit pomocí QR** u nezaplacených faktur s kladnou částkou k úhradě
  (viz [§ 23.11.17](#231117-zaplatit-pomoci-qr)).

V liště akcí stojí hlavní krok podle stavu a hned za ním **Upravit** (u konceptu) nebo **Upravit (force)**
(u přijaté, zaúčtované a uhrazené faktury, jen pro správce firmy). Ostatní akce jsou v nabídce **Další akce (…)**
ve skupinách **Platby a párování**, **Komunikace**, **Účetnictví** a **Doklady a export** (originál PDF, naše PDF,
účetní doklad, ISDOC a Pohoda XML). Ve skupině **Účetnictví** je vedle **Změnit DPH zařazení** akce **Převzít údaje
dodavatele z karty**: po potvrzení srovnání (název, IČO, DIČ, adresa na dokladu a na kartě) přepíše údaje dodavatele na
dokladu. Odpovídají-li údaje kartě, jen to oznámí. V podaném období DPH a v uzavřeném účetním období je zašedlá
s vysvětlením. Koncept si údaje dodavatele z karty obnoví při každém uložení. **Stornovat**, **Smazat** a **Smazat (force)** stojí vždy úplně dole červeně.

### 23.11.15 Způsoby úhrady přijaté faktury

Okno **Označit jako uhrazené** nabízí tři způsoby a liší se tím, co po nich zůstane v deníku:

<!-- cols: 24 52 24 -->
| Způsob | Co vznikne | Částka |
|---|---|---|
| **Evidenčně** | nic, doklad je uhrazený jen v evidenci, závazek na 321 zůstává otevřený | plná výše |
| **Pokladnou** | výdajový pokladní doklad a zápis 321 MD / 211 D | plná výše |
| **Zápočtem** | zápis **321 MD / zvolený účet D** | i **částečná** |

**Evidenčně** je nouzová volba pro doklad, jehož úhradu do MyÚčta nedostanete. Uzávěrková kontrola takový doklad hlásí
jako *zaplacená faktura s otevřeným saldem na 321* a hlásí ho právem, protože deník o úhradě neví a závazek by se do závěrky
přenesl jako neuhrazený.

**Zápočtem** (proti zvolenému účtu) je způsob, jak vyrovnat závazek bez peněz: proti pohledávce za společníkem (355, 365), proti
mzdovému závazku (331), proti přijaté záloze u téhož dodavatele (314) nebo proti čemukoli jinému, co v osnově dává smysl.
Protiúčet se předvyplní z kontačního pravidla pro vyrovnání závazků, ale rozhoduje ten, který vyberete. Protiúčtem nesmí být
týž účet, na kterém doklad visí, vznikl by zápis „321 MD / 321 D", který nic nevyrovná.

Zápočet **může být částečný**: zbytek zůstane na dokladu otevřený, doklad zůstává ve stavu Přijatá nebo Zaúčtovaná a do
příkazu k úhradě i k dalšímu zápočtu vstupuje už jen svým zbytkem. Na *Uhrazená* se překlopí teprve zápočet, který zbytek
vynuluje. Zbytek se počítá ze všech kanálů úhrady dohromady (banka, vzájemný zápočet [§ 63](67_Zapocty.md) i zápočty proti
účtu), takže tutéž korunu nejde započíst dvakrát.

Zápočet jde **stornovat** (v přehledu úhrad v detailu dokladu). Storno vytvoří protizápis a když po vrácení jeho částky
zbytek zase vznikne, vrátí doklad ze stavu *Uhrazená* zpět. Doklad doplacený jiným kanálem zůstane uhrazený.

U cizoměnové faktury se částka zápočtu zadává v měně faktury a do deníku se převede kurzem, kterým je faktura předepsaná
na 321, takže na saldokontu nezůstane kurzový zbytek. V daňové evidenci se zápočet neúčtuje (deník tam není), ale doklad
vyrovná stejně.

### 23.11.16 Propojení zálohy s vyúčtovací fakturou (proti dvojímu započtení)

Když vám dodavatel pošle nejdřív **zálohovou fakturu** (typ dokladu *Záloha*, proforma) a po zaplacení samostatnou
**vyúčtovací (finální) fakturu**, máte v systému dva doklady na tentýž náklad. Bez propojení by se náklad počítal
**dvakrát** (Náklady, Zisk, daň z příjmů). Proto je lze spárovat.

V detailu **finální** faktury je box **Zálohová faktura**:

- Pokud vazba není, klikněte na **Spárovat se zálohou** a vyberte zálohu od stejného dodavatele. Propojit lze jen
  nestornovanou zálohu ve **stejné měně**. Nabídka řadí zálohy s **nejbližší částkou** (porovnává hrubou částku faktury
  *před* odečtem zálohy, takže i faktura uhrazená zálohou „na 0 Kč" se napáruje správně).
- Po spárování se zobrazí odkaz na zálohu a tlačítko **Odpojit**. Na finální fakturu se zároveň doplní odečet
  skutečně uhrazené části zálohy, nejvýše do částky finální faktury, pokud byl nulový.
- Finální faktura může vyúčtovat **víc záloh** téhož dodavatele: další přidáte tlačítkem **Přidat zálohu**. Záloha
  s daňovým dokladem k platbě se odečte odpočtovými řádky podle DDKP ([§ 23.8.1](#2381-vyuctovani-zalohy-ke-ktere-dodavatel-vystavil-danovy-doklad-k-platbe)),
  záloha bez DDKP v hlavičce jako uhrazená záloha. Zálohu lze přidat jen k nezaúčtované faktuře, musí být od
  stejného dodavatele, ve stejné měně a přijatá (ne koncept ani storno). Převyšují-li zálohy vyúčtované plnění,
  má faktura zápornou částku k úhradě a přeplatek zůstane v účetnictví jako pohledávka za dodavatelem (MD 321).
- V detailu **zálohy** vidíte reverzně, kterou fakturou je vyúčtována. Nevyúčtovanou zálohu lze spárovat i **odtud**,
  tlačítkem **Spárovat s fakturou** (nabídne nepropojené vyúčtovací faktury téhož dodavatele). Tlačítka se zobrazí jen,
  když existuje vhodný protějšek.

**Jednu zálohu může čerpat víc finálních faktur** (předplacený kredit čerpaný měsíčními fakturami). Navážete-li fakturu
na zálohu, kterou už vyúčtovává jiná, faktura čerpá jen **zbytek zálohy** po ostatních fakturách, nejvýš do své
částky; o tolik sníží částku k úhradě. Detail zálohy ukazuje všechny faktury, které ji čerpají, a řádek
*Uhrazeno, čerpáno fakturami, zbývá* v měně zálohy. Dokud ze zálohy něco zbývá, nabídka záloh ji uvádí se zbytkem
a v detailu zálohy je tlačítko **Čerpat další fakturou**. Vyčerpanou zálohu další faktura navázat nemůže, aplikace to
odmítne hláškou s čerpanou částkou. Zálohovou fakturu s daňovým dokladem k platbě odečítá každá faktura odpočtovými
řádky za svou část DDKP, čerpání a zbytek se počítají z DDKP s DPH ([§ 23.8.1](#2381-vyuctovani-zalohy-ke-ktere-dodavatel-vystavil-danovy-doklad-k-platbe)).
Zálohu z počátečních stavů odečítají faktury stejně po částech z celé zálohy s DPH. Do čerpání se počítají i převzaté
konečné faktury z převodu a čerpání zadané v saldokontu (**Vyrovnat**); další faktura se k takové záloze připojí
řádkem čerpání a čerpá jen zbytek. Mezi víc faktur se nedělí jen samostatný DDKP.

**Nákup zaplacený kartou (bez zálohové faktury).** Když dodavatel žádnou zálohovou fakturu nevystaví a místo ní pošle
rovnou **daňový doklad k platbě** (typ dokladu *Daňový doklad k platbě*, § 28 odst. 8 ZDPH), typicky u platby kartou,
chová se tento samostatný DDKP jako záloha: box **Zálohová faktura** ho na finální faktuře nabídne mezi kandidáty stejně
jako zálohovou fakturu, spáruje se stejným tlačítkem a propojení funguje symetricky (z detailu DDKP i z detailu finální
faktury). DDKP, který už patří k jiné zálohové faktuře, se mezi kandidáty nenabízí, vyúčtovává se přes tu zálohu, ne přímo.
Stejně se nenabízí samostatný DDKP, ke kterému má dodavatel zálohovou fakturu bez DDKP na stejnou částku (patří k ní,
jen nemá vazbu), a opravný DDKP se zápornou částkou.

**Špatně určený typ dokladu.** Běžná faktura mívá v hlavičce nadpis „Daňový doklad", to ještě není daňový doklad
k platbě. Pokud takový doklad přesto skončí jako *Daňový doklad k platbě*, přepněte typ v editoru zpět na *Faktura* a uložte.
U zaúčtovaného dokladu se zároveň přeúčtuje účetní zápis. Změna projde jen u DDKP, na kterém nevisí vazba. Je-li navázaný
na zálohovou fakturu nebo je jím už vyúčtovaná konečná faktura, uložení skončí hláškou a nejdřív je potřeba zrušit tu vazbu.

Dokud propojení nevznikne, zůstává na DDKP viditelné **upozornění**, pokud je z něj na účtu 314 otevřený zůstatek
a od stejného dodavatele existuje nespárovaná faktura, která k němu pravděpodobně patří. Upozornění obsahuje odkaz
na tu fakturu a rovnou spočítanou částku DPH (viz níže), aby nezůstal viset beze stopy.

**Zaúčtování zálohového cyklu.** Zaplacení zálohové přijaté faktury se do [Účetního deníku](52_Ucetni_denik.md) zaúčtuje
jako **poskytnutá záloha** (MD 314 Poskytnuté zálohy / D 221 banka nebo 211 pokladna), ne jako běžný závazek 321, protože
záloha není daňový doklad. Když pak zaúčtujete finální (vyúčtovací) fakturu navázanou na tuto zálohu, zápis automaticky
doplní i **zúčtovací řádek zálohy** (MD 321 / D 314) ve výši skutečně **zaplacené** zálohy, ne nominální částky zálohové
faktury, takže i částečně zaplacená záloha se zúčtuje správně. Čerpá-li zálohu víc faktur, každá zúčtuje svou část
(MD 321 / D 314) a všechna čerpání dohromady odúčtují přesně částku, kterou za zálohu zaplatila banka.

**Záloha v cizí měně.** Zaplacená eurová záloha leží na 314 v korunách, které za ni skutečně odešly, i když jste ji
platili z korunového účtu ([Banka](29_Banka.md)). Konečná faktura v téže měně ji při zaúčtování odúčtuje z 314 v korunách
úhrady (u části zálohy poměrem), závazek 321 v kurzu konečné faktury a rozdíl jde na kurzovou ztrátu 563 nebo zisk 663.
Příklad: záloha 300 EUR zaplacená 7 350 Kč (24,50 Kč/EUR), první faktura 100 EUR v kurzu 25,50: MD 321 2 550,
D 314 2 450, D 663 100. Druhá faktura 100 EUR v kurzu 26,00: MD 321 2 600, D 314 2 450, D 663 150. Na záloze zbývá
100 EUR (2 450 Kč).

**Platba zálohy patří na zálohu, i když je konečná faktura už zaúčtovaná.** Spárujete-li platbu zálohy (i platbu kartou)
se zálohovou fakturou až po zaúčtování konečné faktury, nebo ji odpárujete a spárujete znovu, zúčtovací řádek 321/314
v zápisu konečné faktury se sám doplní, opraví nebo odebere. Ostatní řádky zápisu (i ručně přeúčtovaný nákladový účet)
zůstávají. V uzavřeném nebo zamčeném období se zápis nepřepíše a v historii faktury zůstane záznam, že zúčtování zálohy
nesedí. Totéž platí, když je úhrada zálohy z jiného roku než konečná faktura, zúčtování k datu úhrady pak zapište ručně.
Platbu neuhrazené zálohy nejde spárovat s konečnou fakturou, která ji vyúčtovává, aplikace odkáže na zálohu a automatické
párování ji faktuře nenabídne. Doplatek faktury nad zálohu se páruje normálně. Když je částka dvojznačná, párování
s fakturou projde až po potvrzení. Sekce **Zaúčtování** na detailu zálohy ukazuje zápis úhrady (314) a zápis konečné
faktury se zúčtováním, dokud záloha uhrazená není, říká, že se zaúčtuje při úhradě. Zálohová faktura se jako předpis
neúčtuje záměrně, automatické účtování ji proto ani nezkouší a nehlásí chybu.

**Záloha (nebo samostatný DDKP) s vlastním daňovým dokladem k platbě.** Má-li navázaná záloha svůj DDKP, nebo je-li
zálohou přímo samostatný DDKP, část účtu 314 už vyčerpala DPH (343/314), kterou DDKP uplatnil při platbě. Finální faktura
pak musí zálohu odečíst **odpočtovým řádkem** se základem a daní DDKP (postup v [§ 23.8.1](#2381-vyuctovani-zalohy-ke-ktere-dodavatel-vystavil-danovy-doklad-k-platbe)).
Řádek se pozná jen podle označení **Odpočet zálohy**, samotná záporná částka nestačí. Při zaúčtování se základ odpočtu
nevede na náklad, daň odpočtu vrací DPH uplatněnou z DDKP a zbytek zálohy (zaplaceno minus DPH DDKP) se zúčtuje
MD 321 / D 314. Odpočet musí s DDKP sedět s tolerancí 1 Kč a zbytek zálohy se základem odpočtu, jinak zaúčtování skončí
hláškou s čísly. Odečítá-li zálohu víc konečných faktur, nebo faktura jen její část, každá zaúčtuje vrácení DPH
ve výši své daně odpočtu a zúčtování MD 321 / D 314 ve výši svého základu. Odpočty všech faktur dohromady nesmí
převýšit základ ani daň DDKP o víc než 1 Kč, zaúčtovaná úhrada zálohy musí základ pokrýt a odpočet, který zálohu
nevyčerpá, nesmí převýšit částku faktury. Faktura, jejíž odpočet
zálohu vyčerpá, zúčtuje přesný zbytek zálohy na 314. Daň DDKP vedenou na účtu DPH ze zálohy převede každá faktura
jen ve výši svého podílu. Uhrazenou zálohu v hlavičce faktura s odpočtovým řádkem neodečítá, aby se záloha
neodečetla dvakrát.

**Účty záloh podle dodavatele.** V podvojném účetnictví může mít karta dodavatele vlastní účty záloh (sekce **Účty
poskytnutých záloh** v [úpravě klienta](18_Klienti.md#1872-pole-formulare)): **Účet zálohy** (například 314.610) a **Účet
DPH ze zálohy** (například 314.611). Oba musí být účtovatelné analytiky účtu 314 v osnově firmy a měnit je smí jen role
s právem zápisu do účetnictví. Úhrada zálohy bankou, pokladnou i zápočtem pak jde na účet zálohy (MD 314.610 / D 221),
DDKP čerpá daň z účtu DPH ze zálohy (MD 343 / D 314.611) a konečná faktura zúčtuje zálohu z účtu, na který úhrada
skutečně šla (MD 321 / D 314.610), a daň DDKP převede zpět (MD 314.611 / D 314.610). Po vyúčtování jsou oba účty na nule.
Vyplnit lze i jen jeden z nich, prázdné pole znamená předkontaci firmy (**Poskytnutá záloha, úhrada** a **Daňový doklad
k poskytnuté záloze**). Účet se z karty neodvozuje, analytiku DPH ze zálohy je potřeba vyplnit výslovně. Ručně zvolená předkontace
dokladu s jiným účtem a firma, která zálohy účtuje rovnou na saldokonto 321, zůstávají beze změny. Změna účtů na kartě
nepřeúčtuje už zaúčtované úhrady, zúčtování konečnou fakturou se vždy řídí účtem, na kterém úhrada leží.

Finální faktura navázaná na zálohu s DDKP **bez** odpočtového řádku se nezaúčtuje: hláška spočítá, kolik DPH z faktury
zbývá doúčtovat nad rámec toho, co DDKP uplatnil, a detail faktury nabídne **Doplnit odpočet zálohy z DDKP**. Takové
doklady (i ze starších období) najdete v [Měsíční kontrole](62_Mesicni_kontrola.md) jako konečné přijaté faktury bez odpočtu
zálohy, protože v evidenci DPH by se daň zálohy uplatnila podruhé.

Automaticky se neúčtuje odpočet zálohy s DDKP u faktury bez plného nároku na odpočet, s přenesenou daňovou povinností
nebo s rozpisem DPH podle druhu plnění. Zúčtování zálohy pak zapište ručním zápisem.

**Co propojení (a zaplacení) ovlivní:**

<!-- cols: 30 70 -->
| Oblast | Chování zálohy |
|---|---|
| **Náklady, Zisk (statistiky)** | Spárovaná **nebo zaplacená** záloha se nepočítá (náklad nese vyúčtovací faktura). Nezaplacená a nespárovaná záloha se počítá jako očekávaný náklad. |
| **Daň z příjmů** | V **daňové evidenci DPFO** je zaplacená provozní záloha peněžním výdajem, při následném vyúčtování se už jednou zaplacená část nezapočte podruhé. V **podvojném účetnictví a DPPO** samotná záloha není nákladem, náklad nese až vyúčtování. |
| **Výkazy DPH** (Kniha DPH, DPHDP3, KH, souhrnné hlášení) | Záloha do nich **nevstupuje vůbec** (není daňový doklad, tím je až vyúčtovací faktura). |
| **Závazky a cashflow** | Nezaplacená záloha zůstává jako reálný závazek k úhradě. |

**AI návrh propojení.** Když naimportujete vyúčtovací fakturu přes AI extrakci z PDF (viz [AI extrakce](25_AI_extrakce.md))
a ta odkazuje na zálohu (text typu *„zaplaceno zálohou č. X"*), aplikace zkusí najít odpovídající zálohu a v detailu nabídne
**návrh propojení**. Stačí ho **Potvrdit** (nebo **Zamítnout**), nic se nepáruje automaticky.

### 23.11.17 Zaplatit pomocí QR

U **nezaplacené** přijaté faktury (stav koncept, přijatá, zaúčtovaná) s kladnou částkou k úhradě je v hlavičce detailu
tlačítko **Zaplatit pomocí QR**. Otevře okno s **QR platbou**, kterou naskenujete v mobilní bankovní aplikaci. Pro CZK
doklady je ve formátu **QR Platba (SPAYD)**, pro doklady v cizí měně jako **SEPA (EPC)**.

QR aplikace sestavuje z **platebního účtu dodavatele**, částky k úhradě a variabilního symbolu. U CZK může obsahovat také
skutečné datum splatnosti. Řídí ho samostatná volba `Firma → Nastavení → Fakturace → Datum splatnosti v QR platbě →
Přijaté doklady`, která je ve výchozím stavu vypnutá. Po zapnutí se datum splatnosti doplní do nově generovaného kódu SPAYD.
SEPA EPC datum splatnosti nepodporuje. Účet se získává v tomto pořadí:

1. **Z ISDOC.** Pokud má PDF vloženou přílohu ISDOC, vezme se z ní účet či IBAN i variabilní symbol (zdroj „z ISDOC").
2. **AI rozpoznání.** Když uložený účet není a doklad má PDF, lze ho jednorázově **rozpoznat z faktury** (krátký dotaz
   aktivnímu poskytovateli AI jen na platební údaje). Spustí se automaticky při otevření okna (vyžaduje nastavený API klíč,
   viz [AI extrakce](25_AI_extrakce.md)). Proběhne **jen jednou**, pokud účet na dokladu není, příště se už neptáme.
3. **Ručně.** Účet vyplníte nebo upravíte přímo v okně (tlačítko **Upravit účet**) nebo v editoru faktury v boxu
   **Platební účet dodavatele**. Stačí buď **číslo účtu a kód banky**, nebo **IBAN** (u zahraničních dodavatelů).
4. **Obrázek QR z PDF.** Když účet nelze získat, ale v PDF je obrázek, který vypadá jako QR kód (čtvercový, černobílý),
   zobrazí se jako **náhradní řešení** rovnou (kód nerozpoznáváme, jen ho ukážeme k naskenování). Nastavení data splatnosti
   takový převzatý obrázek změnit nemůže.

Známý účet se zobrazí i v **detailu** faktury (box *Platební účet dodavatele* vedle měny) a předvyplní se v editoru
i v okně QR. QR platbu uvidí i uživatel s rolí **jen pro čtení** (pokud je účet uložený), rozpoznání z faktury a ruční úpravu
účtu může provést jen uživatel s právem zápisu.

### 23.11.18 Zaúčtování do deníku a tlačítko Zaúčtovat

Tlačítko **Zaúčtovat** se zobrazí v hlavičce detailu jen firmám v režimu **podvojné účetnictví**, u faktur ve stavu
přijatá, zaúčtovaná nebo uhrazená, dokud doklad nemá účetní ikonu **Zaúčtováno** ani aktivní zápis v deníku. U dokladu
typu **Záloha** se tlačítko nezobrazuje: zálohová výzva není účetní předpis závazku, účtuje se až její skutečná úhrada
z banky nebo pokladny na účet 314. Funguje stejně jako u [vydaných faktur](16_Faktura_PDF.md#16103-zauctovani-do-deniku):
potvrzovací dialog, zápis podle [předkontace](73_Ucetni_nastroje.md#735-krok-za-krokem-predkontace), po úspěchu účetní ikona **Zaúčtováno**
(s datem v tooltipu) a proklik **Zobrazit v deníku**. Stejná tabulka chybových hlášek (chybějící kurz, uzavřené období,
nevyvážený zápis, chybějící účet v osnově) platí i tady, viz [§ 16.1.3](16_Faktura_PDF.md#16103-zauctovani-do-deniku).
Zaúčtovat smí jen administrátor nebo účetní.

**Náhled zápisu v editoru.** Pod položkami editoru je box **Náhled zápisu**. Ukazuje účty MD a Dal
s částkami přesně tak, jak se doklad zaúčtuje, včetně DPH a závazku, a přepočítá se chvíli po každé
změně dokladu. Server ho počítá stejným výpočtem jako **Zaúčtovat**, doklad přitom neuloží. Chybu,
kvůli které by se doklad neuložil nebo nezaúčtoval (zamčené období, podané DPH, neplatný účet), ukáže
rovnou v boxu. U zaúčtovaného dokladu náhled jen odkáže na zápis v deníku, změnu kontace pak udělejte
přes **Přeúčtovat** (viz [§ 23.11.19](#231119-nakladove-pravidlo-a-preuctovani)).

Náhled zápisu i potvrzovací dialog **Zaúčtovat** ukazují účty už po přesměrování syntetiky
s jedinou analytikou (například **325** na **325.000**) v jednoduché i složené formě zápisu.
Míří-li řádek na syntetický účet, pod kterým má účtová osnova víc analytik, náhled zobrazí
varování s odkazem **Otevřít Předkontace**. Zápis by jinak zůstal na syntetice a v přehledech
po analytikách by chyběl. Upravte kontaci v dialogu, nebo předkontaci, ať míří na analytiku.

**Uložit a zaúčtovat.** Tlačítko je ve výchozím stavu vypnuté. Zapíná ho volba instalace
`accounting.save_and_post` v `cfg.php` (proměnná prostředí `MYINVOICE_ACCOUNTING_SAVE_AND_POST=1`).
Při zapnuté volbě je vedle tlačítka Uložit v editoru, jen v podvojném účetnictví a jen s právem zaúčtovat. Uloží doklad,
koncept přijme (stejně jako **Označit jako přijaté**) a zaúčtuje ho podle náhledu. Když zaúčtování
selže, doklad zůstane uložený a aplikace ukáže důvod.

**Hromadné zaúčtování.** Označte více faktur a klikněte na **Zaúčtovat (N)**. Nabídne se jen z vybraných ty přijaté,
zaúčtované nebo uhrazené, dosud nezaúčtované a jiné než zálohové. Doklady se účtují jeden po druhém (chyba jednoho neblokuje
ostatní), na konci je souhrn *„Zaúčtováno {ok}, chyby: {err}"*. Maximálně 500 dokladů na dávku.

**Automatické zaúčtování při přijetí** (volitelné, nastavuje administrátor, spustí se při přechodu na stav Přijatá), viz
[§ 96.11](96_Nastaveni.md#969-krok-za-krokem-automaticke-uctovani).

**Převzato z počátečních stavů.** Neuhrazená faktura nebo záloha z doby před otevřením knih, jejíž částku už nese
otevírací zápis, se nezaúčtovává. V detailu ji označte přes **Další akce → Pokročilé → Převzato z počátečních stavů**
a potvrďte. Doklad se naváže na nejbližší zaúčtovaný otevírací zápis po svém datu, v hlavičce dostane štítek
**Převzato z počátečních stavů** a tlačítko **Zaúčtovat** zmizí. Úhrada nebo vyúčtování zálohy se pak zúčtuje proti
počátečnímu stavu. Akci vidí uživatel s právem zaúčtovat doklady ve firmě s podvojným účetnictvím, jen u přijatého
dokladu bez vlastního zápisu v deníku, datovaného před otevíracím zápisem v otevřeném účetním období. Zrušit označení
jde na stejném místě (**Zrušit převzetí z počátečních stavů**), dokud zálohu nečerpá konečná faktura a proti dokladu
není zaúčtovaná úhrada. Postup u vydaných záloh popisuje
[Záloha přijatá před otevřením knih](15_Faktura_editor.md#zaloha-prijata-pred-otevrenim-knih).

### 23.11.19 Nákladové pravidlo a přeúčtování

Sekce **Zaúčtování** na detailu ukazuje kromě kontace i řádek **Nákladové pravidlo**, tedy podle čeho se určil druh nákladu
a účet:

<!-- cols: 38 62 -->
| Co je vidět | Znamená |
|---|---|
| název pravidla | rozhodlo vaše [pravidlo nákladů](65_Sablony.md), tlačítko **Upravit pravidlo** otevře rovnou jeho formulář |
| „Bez pravidla (podle katalogu frází / klíčových slov / limitu §26/2 ZDP / návrhu AI)" | žádné firemní pravidlo za tím nestojí, chcete-li, aby se příště účtovalo podle vašeho, založte ho v Šablonách |
| „Bez pravidla (řádky se liší)" | řádky dokladu se rozhodly různě, jedno pravidlo za dokladem není |
| „Ručně (bez automatické klasifikace)" | druh a účet zvolila účetní ručně |
| „Pravidlo #N už neexistuje" | pravidlo se od zaúčtování smazalo, stopa po něm zůstává schválně |

Nákladové pravidlo vybírá jen **druh** nákladu, účty MD/Dal k tomu druhu určuje až **předkontace**. Tu sekce ukazuje hned
pod pravidlem, i s tlačítkem na její opravu, viz [§ 52.8.3](52_Ucetni_denik.md#521493-podle-ceho-se-uctovalo).

Sekce má u každého živého zápisu i tlačítko **Přeúčtovat** (jen administrátor a účetní), které otevře řádky existujícího
zápisu k opravě. Podle stavu období se zápis buď přepíše, nebo stornuje a zapíše znovu. Přesun nákladu mezi účty téže třídy
(například 511 na 518.100) se přepíše na místě i v měsíci zamčeném podaným DPH, dokud rok není v uzávěrce. Celý postup
i chování v zamčeném období popisuje [§ 52.8.2](52_Ucetni_denik.md#521492-preuctovani-z-dokladu-sekce-zauctovani).

Pod kontací každého zápisu je panel **Souvisí** (úhrady, bankovní pohyby a ručně navázané doklady s odkazem do deníku,
jejich kontací a poznámkami) a **Poznámky** zápisu, tytéž jako v deníku a u bankovního pohybu
([§ 52.6.3](52_Ucetni_denik.md#521473-poznamky-k-zapisu)).

### 23.11.20 Scan inbox: automatický import z adresáře

Pokud vám dodavatelé posílají PDF e-mailem nebo máte složku sdílených dokladů, nakonfigurujte **inbox adresář**
v `cfg.php`:

```php
'purchase_invoice' => [
    'inbox_dir'         => 'C:/inetpub/wwwroot/myucto.cz/inbox',
    'inbox_recursive'   => true,
    'move_processed_to' => '',
    'allowed_exts'      => ['pdf', 'isdoc', 'isdocx', 'xml', 'jpg', 'jpeg', 'png', 'webp', 'heic', 'heif'],
    'archive_storage'   => __DIR__ . '/storage/purchase-invoices',
],
```

V `Nákup → Import a export → Import faktur` zkontrolujte vybranou firmu a klikněte na **Spustit scan**.

- Aplikace rekurzivně projde nakonfigurovaný adresář.
- **Soubory se shodným základem jména bere jako jednu zásilku.** Dorazí-li faktura obvyklou dvojicí `faktura.pdf` +
  `faktura.isdoc` (nebo `.xml` či `.isdocx`), data se vezmou z ISDOC (jsou přesná a zadarmo) a PDF se k témuž dokladu jen
  archivuje jako čitelná podoba. **AI se v takovém případě nevolá vůbec** a nevzniká druhý koncept. Páruje se jen v rámci
  téhož adresáře a bez ohledu na velikost písmen.
- Pro každý soubor spočte SHA-256. Pokud už některý soubor zásilky v systému je (archivované PDF nebo strojový originál),
  přeskočí se celá zásilka.
- Ve výchozím nastavení soubory v adresáři po importu zůstávají. **Smažete-li koncept** (třeba soukromou fakturu, která do účetnictví nepatří),
  aplikace si soubor zapamatuje a další sken ho přeskočí s důvodem „Koncept z tohoto souboru byl smazán". Totéž platí
  po odebrání PDF z dokladu. Chcete-li takový soubor přesto zpracovat, nahrajte ho ručně přes import.
- Z PDF s vloženým ISDOC rozpozná data dodavatele a obsah.
- Samostatné `.isdoc` i `.isdocx` balíčky v inboxu rozbalí a naimportuje přímo (z `.isdocx` archivuje zabalené PDF
  pro náhled, pokud ale vedle leží PDF od dodavatele, použije se to).
- Prosté PDF (bez ISDOC a bez datového sourozence) jde na AI extrakci, je-li nakonfigurovaná. Jinak se přeskočí
  a doklad nahrajte přes formulář.
- Selhání AI extrakce se započítá do chyb skenu. Pokud výsledek neprojde validací, doklad patří jiné firmě,
  nelze určit dodavatele kvůli záměně stran nebo se změnily částky existující faktury, sken nezměněný soubor
  příště přeskočí i po přejmenování. Opravené PDF
  nebo doplněný ISDOC může sken zpracovat. Doklad lze také nahrát ručně.
- Po dočasné chybě poskytovatele se pokus odloží o 30 minut, 2 hodiny, 8 hodin
  a následně o 24 hodin po každém dalším selhání. Po úspěšném importu přes AI se evidence pokusů vymaže.
- **Fotka dokladu** (`.jpg`, `.png`, `.webp`, `.heic`…) se chová jako čitelný obraz, ne jako data: aplikace ji na
  vstupu převede na PDF (narovná podle EXIF, zmenší na delší hranu 1600 px) a dál běží stejná cesta jako u PDF,
  tedy AI extrakce, nebo archivace k dokladu, leží-li vedle datový sourozenec. `HEIC`/`HEIF` z iPhonu potřebuje na
  serveru Imagick; bez něj se fotka v reportu ohlásí jako chyba s návodem převést ji do JPEG.

**Přesun zpracovaných originálů.** Prázdné `move_processed_to` ponechá soubory na místě.
Pokud správce nastaví například `'move_processed_to' => 'zpracovano'`, sken přesune
`inbox/dodavatel/faktura.pdf` do `inbox/zpracovano/dodavatel/faktura.pdf`. Cílovou složku
při příštím procházení vynechá včetně jejích podsložek. Použijte relativní cestu pod inboxem
bez `..` a symbolických odkazů. Neplatná cesta zastaví sken před importem. Ověřte oprávnění
k vytváření podsložek, zápisu do cíle a odstranění zpracovaných souborů ze zdroje.

- Při prvním běhu po zapnutí se přesunou i **dříve importované** soubory, pokud sken ověří jejich
  kopie u aktivních faktur vybrané firmy. U dvojice ISDOC a PDF ověřuje obě přílohy.
  Přesun nemění přílohy uložené na faktuře v `archive_storage`.
- **Zkušební běh (bez zápisu)** nic nepřesouvá. Neúspěšné importy, odmítnuté doklady,
  smazané koncepty a položky čekající ve frontě zůstávají na místě.
- Jiný soubor stejného jména v cíli sken nepřepíše. Při kolizi nebo chybě kopírování
  zkontrolujte upozornění v detailu. Po opravě spusťte sken znovu. Pokud v cíli už leží
  identická kopie, sken ji ověří a dokončí přesun. Přehled počítá přesunuté soubory
  samostatně, takže dvojice PDF a ISDOC znamená jeden doklad a dva soubory.

**Souběh a dlouhé dávky.** Ruční i plánovaný sken sdílejí zámek pro každou firmu.
Pokud už sken běží, další pokus to ihned oznámí a nezpracuje žádný soubor.
Při vypršení času v prohlížeči (HTTP 504) může server dál pracovat. Nejdříve ověřte
výsledek v přijatých fakturách. Na velké dávky, zvláště při vytěžování pomocí AI,
používejte plánovaný sken na serveru.

**Automatický sken cronem** (`api/bin/cron-scan-purchase-inbox.php`) potřebuje jednoznačnou vlastní firmu inboxu.
V instalaci s více firmami nastavte v sekci `purchase_invoice` klíč `cron_supplier_id` na kladné ID existující
firmy. Toto nastavení platí pouze pro automatický sken. Ruční sken importuje do firmy vybrané v aplikaci.
`inbox_dir` je společný pro celou instalaci a podadresáře nerozdělují doklady mezi firmy.

Pokud `cron_supplier_id` chybí nebo je `null`, použije cron výslovně nastavené `app.default_supplier_id`,
ale jen pokud je `app.scan_all_suppliers` vypnuté. Jinak automaticky vybere jedinou firmu v databázi
(bez ohledu na její ID). Bez firem sken přeskočí. U více firem bez nastaveného vlastníka importuje dál do firmy 1
(případně do firmy s nejnižším ID) a v přehledu cron úlohy ukáže varování, že vlastníka je potřeba nastavit.
`app.scan_all_suppliers` nezpůsobí sken společného inboxu za všechny firmy: s `cron_supplier_id` se skenuje
jen určená firma. Neplatné nebo neexistující explicitní ID se hlásí jako chyba a nepřepne sken na jinou firmu.
Selhání celého skenu se v přehledu cron úlohy zaznamenává jako neúspěšný běh. Soubor, který se nepodařilo
naimportovat, se ukáže v seznamu nenaimportovaných položek, ale běh kvůli němu chybou nekončí.

Pokud se u spárované dvojice nepodaří v textu PDF najít variabilní symbol z ISDOC **a** zároveň nesedí ani celková částka,
doklad i příloha přesto vzniknou, ale report u nich ukáže **varování**, že PDF možná patří k jiné faktuře. Skenovaný obraz
bez textové vrstvy se neověřuje (nemá čím), takže u něj varování nikdy nevyskočí.

**Bezpečnost:** soubory mimo nakonfigurovaný `inbox_dir` jsou odmítnuty (ochrana proti path traversal přes `realpath()`).
Maximum je 500 souborů na běh (ochrana proti zahlcení velkými adresáři).

#### Příjem z cloudové složky

MyÚčto může převzít soubory z Google Disku (včetně Sdílených disků), SharePointu, firemního či osobního OneDrivu.
Každý zdroj patří konkrétní firmě. Plánovač ho kontroluje každých 10 minut a načítá soubory přímo ze vstupní složky.
PDF, ISDOC, ISDOCX, XML s ISDOC a snímky JPG/PNG do 25 MiB se objeví v **Příchozích dokladech** pod zdrojem
**Cloudová složka**. Vytěžení nebo ruční zpracování spustíte z této fronty.

V **Nákup → Příchozí doklady → Sdílený disk** nastavuje připojení správce firmy s právem měnit její nastavení.
Stejné připojení lze spravovat v klientském portálu přes **Dokumenty → Předat doklady účetní → Sdílený disk**.
Klientská role potřebuje úroveň **Zápis** u oprávnění **Předávat doklady účetní** i **Spravovat sdílený disk v klientském portálu**.
V jedné firmě lze současně zapnout Google Drive, SharePoint / firemní OneDrive a osobní OneDrive.
V poli **Poskytovatel** vyberte službu, jejíž nastavení chcete zobrazit nebo změnit. Záložka
**Doklady z e-mailu** ukazuje příjem z připojených schránek.

| Kde jsou doklady | Co si připravit |
|---|---|
| Osobní nebo firemní OneDrive či SharePoint přes **Microsoft přes MyÚčto** | Účet Microsoft s přístupem ke složce. Složku vyberete po přihlášení. |
| Google Drive nebo Sdílený disk Google Workspace | Adresu složky, servisní účet a jeho soubor s klíčem JSON. |
| SharePoint nebo firemní OneDrive přes vlastní aplikační registraci | Aplikaci v Microsoft Entra, dvojici certifikát a soukromý klíč, ID knihovny a oprávnění k vybraným složkám. |
| Osobní OneDrive přes vlastní registraci | ID aplikace Entra pro osobní účty, složku a přihlášení jednorázovým kódem. |

##### Společná pole a zapnutí importu

1. **Vstupní složka** je místo, kam ukládáte skeny. Otevřete ji v prohlížeči a zkopírujte její adresu,
   případně zadejte ID složky podle postupu pro daného poskytovatele. Import se dívá přímo do této složky.
2. **Archivní složka** je volitelná. Vyberte jinou složku na stejném disku. U Microsoftu musí být na stejném
   disku nebo ve stejné knihovně dokumentů. Bez archivu bude MyÚčto originály v cloudu ponechávat ve vstupu.
3. **Převzít soubory vytvořené od** omezuje příjem podle data vytvoření souboru u poskytovatele. Se starší fakturou
   může být soubor vytvořený dnes, například při novém skenování. Pokud přesunete starý soubor do vstupu až dnes,
   jeho původní datum vytvoření může zůstat stejné. Prázdné datum zahrne i stávající soubory.
4. Klikněte na **Uložit**. U Google a firemního Microsoftu s vlastní aplikační registrací pokračujte tlačítkem **Ověřit připojení**.
   U volby **Microsoft přes MyÚčto** a u osobního OneDrivu s vlastní registrací se přihlaste podle jejich samostatných postupů. Úspěšné ověření potvrdí dostupnost složky,
   u volitelného archivu je třeba v pilotu vyzkoušet skutečný přesun.
5. Klikněte na **Spustit**. Vložte jeden zkušební PDF sken a po nejbližším běhu plánovače jej vyhledejte
   v **Příchozích dokladech** pod filtrem **Cloudová složka**.

U uloženého připojení uvidíte stav, názvy složek a poslední ověření. Pokud se u staršího nastavení zobrazuje jen
**Nastavená složka**, načtěte její název tlačítkem **Ověřit připojení**. Chcete-li změnit složku nebo přihlašovací údaje,
klikněte na **Upravit připojení**. U již připojeného osobního OneDrivu pak použijte **Znovu přihlásit osobní OneDrive**.

**Spustit**, **Pozastavit** a **Obnovit** ovládají právě vybranou službu. Pauza vypne její plánované načítání
i přesouvání souborů. Po obnovení plánovač při dalším běhu znovu zkontroluje vstupní složku.

**Doklady jiných firem posílat rovnou do nich.** Vede-li jeden sdílený disk doklady víc vašich firem, zaškrtněte
tuto volbu u uloženého připojení. Doklad pak při stažení půjde rovnou do příchozích dokladů firmy, které patří IČO
nebo DIČ odběratele v ISDOC nebo v textu PDF. Cílem jsou jen firmy, do kterých smí zapisovat příchozí doklady
uživatel, který volbu zapnul; jeho oprávnění se ověřují při každém stažení. Doklad bez odběratele (účtenka, sken
bez textu) a doklad, který zmiňuje víc vašich firem, zůstane ve firmě disku a přesunete ho ručně. Volba je jen
v aplikaci účetní, v klientském portálu ji klient nevidí. Doklad ze sdíleného disku jde přesunout do jiné firmy
i ručně z fronty. Soubor v cloudu se do archivu přesune, až doklad zpracuje firma, ve které skončil.

**Smazat** po potvrzení odstraní nastavení a uložené přihlašovací údaje vybrané služby z MyÚčta. Importované doklady i soubory
v cloudu zůstanou. Pokud stejnou složku připojíte znovu, MyÚčto přeskočí už převzaté verze souborů.

Záložka **Sdílený disk** i plánované načítání vyžadují platnou licenci s účetní nadstavbou a firmu se zapnutým podvojným účetnictvím.
Po skončení licence nebo vypnutí podvojného účetnictví se načítání pozastaví. Připojení a historie převzatých souborů se zachovají.

##### Microsoft přes MyÚčto

V nabídce **Poskytovatel** zvolte **Microsoft přes MyÚčto** a vyberte typ účtu Microsoft.
Při přihlášení osobním nebo pracovním účtem používá každá instalace MyÚčta společnou aplikaci Microsoft Entra.
Po potvrzení přístupu si bezpečně uloží obnovovací token pro plánované načítání. Tento postup funguje bez certifikátu,
soukromého klíče i centrální služby MyÚčta.

- **Osobní účet.** Před přihlášením zvolte, zda se mají originály po zpracování přesouvat do archivu. Klikněte na
  **Připojit osobní OneDrive**, otevřete Microsoft, zadejte zobrazený kód a potvrďte přístup. V MyÚčtu klikněte na
  **Dokončit přihlášení**. V dialogu otevřete vstupní složku a potvrďte ji tlačítkem **Vybrat tuto složku**.
  Při výběru archivu se dialog otevře ve vstupní složce, kde lze rovnou otevřít podsložku, například **Importováno**.
  Pro archiv mimo vstup použijte tlačítko **O úroveň výš** a vyberte jinou složku na stejném disku.
  MyÚčto ukáže cesty k vybraným složkám. Klikněte na **Uložit → Spustit**. Při zapnutém přesunu Microsoft požádá o právo zápisu. Při změně režimu se připojte znovu.
- **Firemní nebo školní účet.** Vyberte **Firemní OneDrive** nebo **SharePoint** a klikněte na **Přihlásit se pracovním účtem Microsoft**.
  Otevřete Microsoft pomocí tlačítka v průvodci a zadejte zobrazený kód. Po dokončení přihlášení v MyÚčtu vyberte pro SharePoint
  web a knihovnu podle názvu. Vyberte vstupní a případně archivní složku a klikněte na **Uložit → Spustit**.
  Přesun do archivu nastavte před přihlášením. Microsoft vyžádá právo zápisu a podle nastavení organizace může vyžadovat souhlas správce.
- **Správa aplikačního přístupu.** Pokud firma používá přístup bez účtu konkrétního uživatele, rozbalte v nastavení firemního účtu tuto možnost.
  Klikněte na **Otevřít souhlas správce v Microsoftu** a potvrďte souhlas na otevřené stránce.
  Správce připraví vstupní a případně archivní složku pro vaši firmu. Správce Microsoft 365 povolí
  aplikaci přístup ke složkám podle postupu v části **SharePoint a firemní OneDrive** níže. Pro samotný příjem
  stačí role `read`. Pro přesun je potřeba `write` na vstupu i archivu. Pokud formulář nabídne pole pro ID knihovny
  a složek, vyplňte je podle níže uvedeného postupu v Graph Exploreru. U ostatních instalací přiřadí složky provozovatel.
  Klikněte na **Ověřit a uložit → Spustit**. MyÚčto zobrazí názvy složek po úspěšném ověření.

Spravované připojení nahradí nastavení příslušného typu účtu v této firmě a ovládá se pod volbou **Microsoft přes MyÚčto**.
Chcete-li později použít vlastní registraci, vyberte příslušného poskytovatele a klikněte na **Nastavit vlastní připojení**. Při připojení stejného disku a stejné
vstupní složky MyÚčto využije historii převzatých verzí. Oba typy účtů lze spravovat samostatně.

**Nastavení pro provozovatele.** Veřejné ID společné registrace je součástí distribuce MyÚčta a použije se i při prázdném nastavení.
Vlastní veřejné ID lze nastavit přes `MYINVOICE_PURCHASE_CLOUD_MICROSOFT_CLIENT_ID` nebo v
`purchase_invoice.cloud_inbox.microsoft.client_id`. Vlastní registrace musí mít povolené **Allow public client flows**
a podporovat typy účtů, které chcete připojit.
Přihlášení pomocí kódu funguje bez nastavení návratové adresy na každé instalaci.

**Volitelný aplikační přístup bez uživatelského účtu.** Tento režim obsluhuje centrální instalace MyÚčta. Její veřejný endpoint je
`/api/public/purchase-cloud/microsoft`. V Entra v **App registrations → Authentication → Add a platform → Web**
přidejte adresu `https://myucto.cz/oauth/microsoft/callback`. Na centrální instalaci nastavte stejnou hodnotu
v `MYINVOICE_PURCHASE_CLOUD_MICROSOFT_CONSENT_REDIRECT_URI` nebo `purchase_invoice.cloud_inbox.microsoft.consent_redirect_uri`.
V konfiguraci veřejného webu nastavte `MICROSOFT_OAUTH_RELAY_HOSTS` na seznam hostů centrálních instalací bez protokolu a cesty.
U samostatné testovací registrace lze tuto volbu v centrální instalaci vynechat. V Entra se pak registruje její přímá HTTPS
adresa zakončená `/api/public/purchase-cloud/microsoft/consent`.
V **Certificates & secrets → Certificates** nahrajte veřejný certifikát a centrální instalaci nastavte absolutní cesty
`certificate_file` a `private_key_file`. Instalace zákazníka stahuje originály přímo od Microsoftu.

Pro každou firmu vytvořte odlišný 64znakový hexadecimální token. Na centrální instalaci v `broker_connections`
uložte pod klíčem SHA-256 tohoto tokenu `tenant_id`. V zákaznické instalaci nastavte `broker_url` na plnou HTTPS
adresu endpointu a ve `companies` pod ID firmy stejný `tenant_id` a samotný `token`. S tímto nastavením lze
požádat o souhlas správce. Pro ověření a spuštění importu doplňte na obou stranách `drive_id`, `folder` a případné
`archive` pro konkrétní firemní složky. Token a soukromý klíč uložte do soukromé konfigurace serveru.
Pokud firma běží přímo na centrální instalaci, lze v její položce `broker_connections` místo ID složek nastavit
číselné `local_supplier_id` této firmy. Správce instance pak zadá ID knihovny a složek přímo v MyÚčtu. Server
uloží přiřazení ke konkrétní firmě po ověření přístupu v Microsoft Graphu.
[Souhlas správce v Entra](https://learn.microsoft.com/en-us/entra/identity-platform/v2-admin-consent) ·
[Ověření vydavatele aplikace](https://learn.microsoft.com/en-us/entra/identity-platform/mark-app-as-publisher-verified)

##### Google Drive a sdílené disky

**1. Aktivujte Drive API.** Otevřete [Google Drive API v konzoli](https://console.cloud.google.com/apis/library/drive.googleapis.com)
a nahoře zkontrolujte vybraný Google Cloud projekt. Pokud vidíte **Povolit / Enable**, klikněte na něj.
Tlačítko **Spravovat / Manage** znamená, že je API už aktivní. Adresa pro konkrétní projekt má tvar
`https://console.cloud.google.com/apis/library/drive.googleapis.com?project=ID_PROJEKTU`.

**2. Vytvořte servisní účet.** Otevřete [Servisní účty v konzoli](https://console.cloud.google.com/iam-admin/serviceaccounts)
ve stejném projektu. Klikněte na **Vytvořit servisní účet / Create service account**, zadejte například
`myucto-import` a dokončete průvodce. Kroky pro přidělení projektových rolí IAM jsou pro import z Drive
volitelné. Opište si celou e-mailovou adresu účtu končící `.iam.gserviceaccount.com`. Přístup k dokumentům
přidělíte přímo u složky na Disku Google. Adresa seznamu účtů pro konkrétní projekt má tvar
`https://console.cloud.google.com/iam-admin/serviceaccounts?project=ID_PROJEKTU`.
[Zapnutí API](https://developers.google.com/workspace/guides/enable-apis) · [Vytvoření servisního účtu](https://docs.cloud.google.com/iam/docs/service-accounts-create)

**3. Stáhněte soubor JSON.** V seznamu servisních účtů otevřete právě vytvořený účet. Na kartě **Keys / Klíče**
zvolte **Add key → Create new key → JSON** a potvrďte vytvoření. Prohlížeč stáhne soubor s přihlašovacími údaji.
Otevřete ho v textovém editoru a vložte celý obsah včetně složených závorek do pole **Přihlašovací údaje Google
ve formátu JSON**. E-mail účtu je v poli `client_email`, soubor také obsahuje soukromý klíč. Stáhnutý klíč
uchovávejte jako heslo a vložte ho přímo do MyÚčta. Pokud ověření selže hned po vytvoření klíče,
počkejte asi minutu a zkuste to znovu. Google může potřebovat čas na zpřístupnění nového klíče.
[Vytvoření klíče JSON](https://docs.cloud.google.com/iam/docs/keys-create-delete)

**4. Nasdílejte složku.** V [Disku Google](https://drive.google.com/) otevřete nabídku sdílení vstupní složky, zadejte e-mail servisního účtu
a při čtení mu přidělte roli **Čtenář / Viewer**. Jeho přístup musí umožnit výpis složky i stažení souborů.
Otevřete složku a zkopírujte adresu jako `https://drive.google.com/drive/folders/ID_SLOZKY`. Část za `/folders/`
můžete použít také jako samotné ID. Adresu nebo ID vložte do **Vstupní složky**. Přístup udělujte přímo vyhrazenému
účtu přes nastavení sdílení.
[Sdílení souborů a složek](https://developers.google.com/workspace/drive/api/guides/manage-sharing)

**5. Při archivaci ověřte oprávnění k přesunu.** V režimu archivace potřebuje účet odebrat soubor ze vstupu
a přidat jej do cíle. Na Sdíleném disku Google vyžaduje přesouvání v rámci disku roli **Správce obsahu /
Content Manager** nebo odpovídající vyšší roli na rodičovské složce. Nastavte ji pouze tam, kde je potřeba.
Přístup pro čtení můžete ověřit a import spustit také s prázdným polem archivu.
[Role a operace na Sdíleném disku](https://developers.google.com/workspace/drive/api/guides/ref-roles#operations_specific_to_shared_drives)

Pokud v Google Cloud chybí možnost vytvořit klíč nebo v Disku nelze přidat servisní účet, požádejte správce
Google Cloud nebo Workspace o kontrolu zásad organizace. Servisní účet nemusí být považovaný za uživatele domény.
Pokud organizace vyžaduje interní identitu, MyÚčto umí také přijmout JSON typu `authorized_user` s údaji schválené
OAuth aplikace a obnovovacím tokenem vyhrazeného interního účtu. Tuto variantu připravuje správce podle pravidel
organizace. V panelu MyÚčta se vkládá výsledný soubor JSON.
[Zásady klíčů servisních účtů](https://docs.cloud.google.com/iam/docs/keys-create-delete) · [Přístup ke Sdíleným diskům](https://developers.google.com/workspace/drive/api/guides/manage-shareddrives)

##### SharePoint a firemní OneDrive

Tento postup je pro správce Microsoft 365. Stejný konektor funguje pro SharePoint
(`https://contoso.sharepoint.com/sites/Finance`) i firemní OneDrive (`https://contoso-my.sharepoint.com/my`).
MyÚčto se po nastavení přihlašuje certifikátem a přístupový token získává samo.

**1. Zaregistrujte aplikaci v Entra.** V [Microsoft Entra admin center](https://entra.microsoft.com/) vyberte správnou
organizaci a otevřete **App registrations → New registration**. Pro jednu organizaci vyberte
**Accounts in this organizational directory only**, ponechte **Redirect URI** prázdné a klikněte na **Register**.
Z přehledu aplikace (**Overview**) si uložte **Application (client) ID** a **Directory (tenant) ID**.
ID organizace najdete také přes **Entra ID → Overview → Properties → Tenant ID**.
[Registrace aplikace](https://learn.microsoft.com/en-us/graph/auth-register-app-v2) ·
[Kde najít ID organizace](https://learn.microsoft.com/en-us/entra/fundamentals/how-to-find-tenant)

V registraci otevřete **API permissions → Add a permission → Microsoft Graph → Application permissions**,
přidejte `Files.SelectedOperations.Selected` a potvrďte **Grant admin consent for …**. V seznamu musí být
**Type: Application** a **Status: Granted for …**. Přístup ke konkrétním složkám přidělíte v kroku 4.
[Vybraná oprávnění Microsoft Graph](https://learn.microsoft.com/en-us/graph/permissions-selected-overview)

**2. Nahrajte certifikát do registrace.** Připravte RSA certifikát a odpovídající soukromý klíč ve formátu PEM.
Dvojici můžete vytvořit lokálně pomocí OpenSSL 3 v Linuxu, WSL nebo Git Bash.

```bash
MSYS_NO_PATHCONV=1 openssl req -x509 -newkey rsa:3072 -sha256 -days 365 -noenc \
  -subj "/CN=MyUcto Cloud Inbox" -keyout myucto-key.pem -out myucto-cert.pem
```

V registraci aplikace otevřete **Certificates & secrets → Certificates → Upload certificate**. Vyberte veřejný
soubor `myucto-cert.pem` a klikněte na **Add**. Soukromý `myucto-key.pem` uložte bezpečně. Jeho obsah budete
vkládat do MyÚčta v kroku 5. Certifikát před vypršením vyměňte, v MyÚčtu aktualizujte oba PEM soubory a připojení
znovu ověřte. [Nahrání certifikátu](https://learn.microsoft.com/en-us/entra/identity-platform/how-to-add-credentials)

**3. Zjistěte ID disku a složek.** Připravte vyhrazenou složku `Import`. Pro přesun originálů připravte
`Importováno` na stejném disku. Může být podsložkou složky `Import` a dědit její oprávnění.

Přihlaste se do [Graph Exploreru](https://developer.microsoft.com/graph/graph-explorer) pracovním účtem,
který může spravovat přístup ke složkám. V **Modify permissions** nebo přes **avatar → Consent to permissions**
případně udělte `Files.ReadWrite`. Tento souhlas platí pro Graph Explorer při práci pod vaším účtem.
Pokud už je udělený, pokračujte rovnou k dotazu. [Souhlas v Graph Exploreru](https://learn.microsoft.com/en-us/graph/graph-explorer/graph-explorer-features#consent-to-permissions)

Spusťte tento řádek v PowerShellu. **Až PowerShell zobrazí výzvu**, ve složce `Import` otevřete **Sdílet**
a zkopírujte odkaz pro **Lidi se stávajícím přístupem**. Vložte ho do výzvy a stiskněte Enter. PowerShell uloží
do schránky hotovou adresu dotazu pro Graph Explorer.

```powershell
$odkaz = (Read-Host 'Vloz odkaz na slozku z OneDrivu').Trim(); $kod = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($odkaz)).TrimEnd('=').Replace('/','_').Replace('+','-'); Set-Clipboard "https://graph.microsoft.com/v1.0/shares/u!$kod/driveItem"
```

V Graph Exploreru vyberte **GET** a **v1.0**, vložte adresu ze schránky a klikněte na **Run query**.
Při **200 OK** zkontrolujte `name` a přítomnost objektu `folder`. Zkopírujte `id` složky a
`parentReference.driveId` disku. Pro archiv postup zopakujte. Hodnota `parentReference.driveId` musí být
u obou složek stejná. [Načtení složky z odkazu](https://learn.microsoft.com/en-us/graph/api/shares-get?view=graph-rest-1.0)

**4. Přidělte aplikaci přístup ke složkám.** V Graph Exploreru otevřete následující adresu metodou **GET**
a dosaďte ID disku a vstupní složky z kroku 3. V seznamu `value` vyhledejte záznam podle
`grantedToV2.application.id` z kroku 1.

```http
GET https://graph.microsoft.com/v1.0/drives/{drive-id}/items/{folder-id}/permissions
```

**Aplikace zatím nemá oprávnění.** Přepněte na **POST** a ponechte stejnou adresu. Vložte do **Request Body**
následující JSON a nahraďte ukázkové ID hodnotou **Application (client) ID**. Pro import bez přesunu použijte
`"roles": ["read"]`. Pro přesun použijte `"roles": ["write"]`, která zahrnuje také čtení.
Klikněte na **Run query**. Při **201 Created** si uložte vrácené `id` oprávnění.

```json
{
  "grantedToV2": {
    "application": {
      "id": "00000000-0000-4000-8000-000000000001"
    }
  },
  "roles": ["write"]
}
```

**Aplikace už má `read` a chcete povolit přesun.** Přepněte na **PATCH**. Na konec adresy za
`/permissions/` vložte celé `id` záznamu oprávnění získané přes **GET** nebo z odpovědi původního **POST**.
Do **Request Body** vložte pouze `{"roles":["write"]}`. Po kliknutí na **Run query** očekávejte **200 OK**.

```http
PATCH https://graph.microsoft.com/v1.0/drives/{drive-id}/items/{folder-id}/permissions/{permission-id}
Content-Type: application/json
```

**Znovu spusťte GET na adrese končící `/permissions` a ověřte uloženou roli.** Po opakovaném **POST** může Graph
vrátit `201 Created` s rolí `write`, i když **GET** nadále vrací uložené `read`. Existující oprávnění proto změňte
přes **PATCH**. Při přesunu musí být `write` na vstupu i v archivu. Pokud archiv v odpovědi
ukazuje `inheritedFrom` a dědí `write` ze vstupu, stačí přidělení na vstupu. Má-li archiv vlastní oprávnění,
stejný postup proveďte s ID archivu.
[Přidělení přístupu](https://learn.microsoft.com/en-us/graph/api/driveitem-post-permissions?view=graph-rest-1.0) ·
[Změna existující role](https://learn.microsoft.com/en-us/graph/api/permission-update?view=graph-rest-1.0) ·
[Oprávnění pro správu přístupu](https://learn.microsoft.com/en-us/graph/permissions-selected-overview#what-permissions-do-i-need-to-manage-permissions)

**5. Vyplňte připojení v MyÚčtu.** Otevřete **Nákup → Příchozí doklady → Sdílený disk**, vyberte firmu
a v poli **Poskytovatel** zvolte **SharePoint / firemní OneDrive**.

| Pole v MyÚčtu | Co zadat |
|---|---|
| **ID aplikace Microsoft** | `Application (client) ID` z přehledu registrace. |
| **ID organizace v Microsoft Entra** | `Directory (tenant) ID` ze stejného přehledu. |
| **ID knihovny nebo firemního disku** | `parentReference.driveId` z Graph Exploreru. |
| **URL nebo ID vstupní složky** | `id` složky `Import`. |
| **URL nebo ID archivní složky (volitelné)** | `id` složky `Importováno`. Pro import bez přesunu ponechte prázdné. |
| **URL knihovny pro převod odkazu na složku** | Při zadávání ID složek můžete pole nechat prázdné. |
| **Certifikát aplikace PEM** | Celý obsah souboru `myucto-cert.pem`. |
| **Soukromý klíč aplikace PEM** | Celý obsah souboru `myucto-key.pem`. |

**6. Otestujte import a přesun.** Klikněte na **Uložit → Ověřit připojení → Spustit**. Vložte jeden zkušební PDF
soubor do vstupu. Po nejbližším běhu plánovače jej najděte v **Příchozích dokladech** pod filtrem
**Cloudová složka**. Pokud je nastaven archiv, zpracujte PDF do přijatého dokladu a po dalším běhu ověřte,
že originál je ve složce `Importováno`. Tlačítko **Ověřit připojení** prověřuje přístup ke složkám.
Přesun potvrdíte kontrolou originálu v archivu.
[Přesun položky v Microsoft Graphu](https://learn.microsoft.com/en-us/graph/api/driveitem-move?view=graph-rest-1.0)

**Adresy složek místo ID.** Ve firemním OneDrivu můžete do polí **URL nebo ID vstupní složky** a **URL nebo ID
archivní složky (volitelné)** vložit adresy z prohlížeče ve tvaru `https://contoso-my.sharepoint.com/my?id=…`.
MyÚčto z nich zjistí cestu i kořen knihovny `Documents`. Stejnou adresu přijme v poli **URL knihovny pro převod
odkazu na složku** a uloží kořen knihovny. Parametry `share` a `viewid` se neukládají.

U SharePointu můžete použít kořen knihovny, například
`https://contoso.sharepoint.com/sites/Finance/Shared%20Documents`, a přímou adresu podsložky s koncovkou
`/Import`. Je-li třeba dohledat knihovnu a složku podle cesty, první dotaz vrátí `id` webu, druhý seznam
knihoven s jejich `id` a `webUrl` a třetí `id` složky ve vybrané knihovně.

```http
GET https://graph.microsoft.com/v1.0/sites/contoso.sharepoint.com:/sites/Finance
GET https://graph.microsoft.com/v1.0/sites/{site-id}/drives?$select=id,name,webUrl
GET https://graph.microsoft.com/v1.0/drives/{drive-id}/root:/Import?$select=id,name,folder,webUrl
```

ID disku vyplňte i při použití adres složek. Pro přidělení oprávnění v Graph Exploreru použijte ID složky.
[Vyhledání webu podle cesty](https://learn.microsoft.com/en-us/graph/api/site-getbypath?view=graph-rest-1.0) ·
[Seznam knihoven](https://learn.microsoft.com/en-us/graph/api/drive-list?view=graph-rest-1.0)

**Když se nastavení nedaří**

| Co vidíte | Co zkontrolovat |
|---|---|
| Graph Explorer vrací `400 invalidRequest` a hlásí neplatné ID sdílení. | Znovu spusťte PowerShell a teprve potom zkopírujte odkaz na složku. Do Graph Exploreru vložte adresu, kterou uložil PowerShell. |
| Graph Explorer vrací `401` nebo má prázdnou záložku **Access token**. | Odhlaste se a znovu se přihlaste pracovním účtem ve správné organizaci. |
| Graph Explorer vrací `403 accessDenied`. | Ověřte přístup pracovního účtu, udělené `Files.ReadWrite` v Graph Exploreru a při změně role i právo účtu spravovat přístup ke složce. |
| Dotaz `/me/drive` vrací `404`. | Použijte odkaz na konkrétní složku podle kroku 3. |
| MyÚčto nedokáže ověřit připojení. | Zkontrolujte souhlas správce v Entra, dvojici certifikát a klíč, správná ID a přidělení aplikace ke složkám. Po čerstvém souhlasu chvíli počkejte a ověřte znovu. |
| MyÚčto soubor načte, ale přesun selže s `403`. | V kroku 4 znovu ověřte v odpovědi **GET** roli `write` pro obě složky. Pokud vidíte `read`, změňte roli existujícího oprávnění pomocí **PATCH**. |

##### Osobní OneDrive

1. V [Microsoft Entra admin center](https://entra.microsoft.com/) vytvořte registraci, která podporuje
   **osobní účty Microsoft**. Na stránce **Authentication** povolte **Allow public client flows**. Pro tento
   typ přihlášení se používá jednorázový kód. V MyÚčtu budete potřebovat **Application (client) ID**,
   které je v přehledu registrace.
2. Pro aplikaci použijte delegované oprávnění Microsoft Graph `Files.Read`. Pro přesun originálů do archivu
   je potřeba delegované `Files.ReadWrite`. MyÚčto žádá také o `offline_access`, aby plánovač mohl obnovovat
   přístup mezi jednotlivými běhy. Souhlas udělí majitel účtu při přihlášení.
3. Přihlaste se do [osobního OneDrivu](https://onedrive.live.com/) a otevřete vybranou složku. Zkopírujte adresu
   z prohlížeče, například `https://onedrive.live.com/my?id=…` nebo `https://onedrive.live.com/?id=ID_SLOZKY`.
   Stejně zadejte případnou archivní složku. Pokud máte zkrácený odkaz `1drv.ms`, otevřete složku přímo v OneDrivu.
   MyÚčto přijímá i adresy s `resid` a samotné ID složky. ID zjistíte jako přihlášený vlastník také přes Microsoft Graph
   dotazem `GET https://graph.microsoft.com/v1.0/me/drive/root:/Import?$select=id,name,folder`.
   Formát `/my?id=…` ověřuje MyÚčto vůči disku přihlášeného účtu.
   Pole **ID disku** pro vlastní účet ponechte prázdné. Vyplňuje se, pokud výslovně připojujete složku na jiném disku,
   ke kterému má přihlášený účet přístup.
4. V MyÚčtu vyberte **Osobní OneDrive**, vyplňte **ID aplikace Microsoft** a **Vstupní složku** a uložte nastavení.
   Klikněte na **Připojit osobní OneDrive**. Přes **Otevřít Microsoft** přejděte na přihlašovací stránku
   (obvykle [Microsoft Device Login](https://www.microsoft.com/devicelogin)), zadejte
   zobrazený kód, přihlaste se osobním účtem se složkou a potvrďte vyžádaný souhlas.
5. Vraťte se do stejné firmy v MyÚčtu a klikněte na **Dokončit přihlášení**. Po ověření složky zapněte import.
   Pokud kód vyprší, začněte položkou **Připojit osobní OneDrive** znovu. Přidání archivu vyžaduje nový souhlas
   s právem zápisu.

[Podporované účty](https://learn.microsoft.com/en-us/entra/identity-platform/howto-modify-supported-accounts) · [Veřejný klient](https://learn.microsoft.com/en-us/entra/identity-platform/scenario-desktop-app-configuration#enable-public-client-flow) · [Přihlášení kódem](https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-device-code) · [Oprávnění Microsoft Graph](https://learn.microsoft.com/en-us/graph/permissions-reference#filesread)

##### Zkušební běh a řešení potíží

| Co vidíte | Co zkontrolovat |
|---|---|
| Připojení zamítnuto nebo složka nenalezena | Přihlášení, přímé sdílení složky na správnou identitu, ID správné knihovny a dostupnost stahování. U Microsoftu zkontrolujte oba kroky, správní souhlas i přidělení přístupu k vybrané složce. |
| Připojení prošlo, ale doklad se zatím neobjevil | Zda je import zapnutý, proběhl plánovač `cron-purchase-cloud-inbox` a soubor je přímo ve vstupu, má podporovaný formát, je v limitu 25 MiB a splňuje datum vytvoření. Stav běhu najdete v **Systém → Plánované úlohy**. |
| Doklad už je v MyÚčtu, ale originál je ještě ve vstupu | Ověřte, že je podání zpracované a je k němu uložená příloha. Pokud bylo PDF rozděleno na více dokladů, čeká se na všechny části. Při chybě přesunu MyÚčto zaznamená stav a příště opakuje jen archivaci stejné verze. Zkontrolujte práva k přesunu a to, že je archiv na stejném disku. |
| Potřebujete zdroj odpojit nebo vyměnit klíč | Pozastavte import. Po změně ověřte připojení a znovu jej zapněte. Pro trvalé zrušení zneplatněte klíč nebo odeberte přístup také u poskytovatele. |

Přihlašovací údaje uložené přes formulář MyÚčto šifruje. Trvale převzaté originály jsou součástí běžného
úložiště a zálohy dokumentů MyÚčta. Cloudový archiv slouží k přesunu původního souboru po zpracování.
Poškozené a nepodporované soubory zůstanou ve vstupu.

##### Volitelná serverová konfigurace

Při serverové správě zdrojů lze konfiguraci dál zadat v `cfg.local.php` pod `purchase_invoice.cloud_inbox`. Například:

```php
'purchase_invoice' => [
    'cloud_inbox' => [
        'enabled' => true,
        'sources' => [
            'google-prijem' => [
                'supplier_id' => 101,
                'provider' => 'google',
                'folder' => 'https://drive.google.com/drive/folders/ID_VSTUPU',
                'archive' => 'ID_ARCHIVU',
                'credential_file' => '/run/secrets/google-document-inbox.json',
                'import_since' => '2026-11-29T00:00:00+01:00',
            ],
            'sharepoint-prijem' => [
                'supplier_id' => 102,
                'provider' => 'sharepoint',
                'tenant_id' => '00000000-0000-0000-0000-000000000000',
                'client_id' => '00000000-0000-0000-0000-000000000000',
                'drive_id' => 'ID_KNIHOVNY',
                'library_url' => 'https://example.sharepoint.com/sites/finance/Shared%20Documents',
                'folder' => 'https://example.sharepoint.com/sites/finance/Shared%20Documents/Import',
                'credential_file' => '/run/secrets/sharepoint-key.pem',
                'certificate_file' => '/run/secrets/sharepoint-cert.pem',
                'enabled' => false,
            ],
            'osobni-onedrive' => [
                'supplier_id' => 103,
                'provider' => 'onedrive',
                'client_id' => '00000000-0000-0000-0000-000000000000',
                'folder' => 'ID_SLOZKY',
                'enabled' => false,
            ],
        ],
    ],
],
```

Soubory s přihlašovacími údaji nebo klíči uložte mimo webroot a omezte jejich čtení na účet plánovače.
Volba `import_since` v serverové konfiguraci přijímá také datum a čas včetně časového posunu jako v ukázce.

- Osobní OneDrive přihlásíte příkazem `php api/bin/cron-purchase-cloud-inbox.php --authorize-onedrive=osobni-onedrive`.
  Podle výpisu použijte jednorázový kód na webu Microsoftu. Obnovovací token se uloží šifrovaně k tomuto zdroji.
- Přístup k vybranému zdroji ověříte příkazem `php api/bin/cron-purchase-cloud-inbox.php --verify=google-prijem`.
  V parametru použijte jméno zdroje ze sekce `sources`. Příkaz vypíše ověřená ID disku, vstupu a archivu.

### 23.11.21 Klienti vs. dodavatelé

V adresáři protistran se používají dvě role: klient, kterému fakturujete, a dodavatel, od kterého přijímáte faktury.
Některé firmy jsou **současně zákazník i dodavatel** (například partnerská IT firma, kterou fakturujete za development
a od níž kupujete hosting). Taková firma je jedna entita s oběma rolemi. Synchronizace z ARES, kontakty a historie jsou
sdílené.

V hlavním menu jsou samostatné položky **Klienti** a **Dodavatelé**. V adresáři můžete přepínat karty
**Klienti / Dodavatelé / Vše**, při založení z dodavatelské karty se role dodavatele předvyplní. Detail jedné protistrany
sdílí kontakty, údaje z ARES i historii, ale přehledy vydaných a přijatých dokladů zůstávají oddělené podle role.

### 23.11.22 Audit log

Akce s přijatými fakturami jsou logované v aktivním logu (`Systém → Log`):

- `purchase_invoice.created`
- `purchase_invoice.updated` / `force_updated`
- `purchase_invoice.items_updated`
- `purchase_invoice.exchange_rate_set`
- `purchase_invoice.transitioned` (s údaji o původním a novém stavu)
- `purchase_invoice.extraction_warning_dismissed`
- `purchase_invoice.advance_linked` / `advance_unlinked` (propojení se zálohou)
- `purchase_invoice.paid_decision` (převzatá faktura zůstává uhrazená bez ohledu na úhradu zálohy, nebo to přestalo platit)
- `purchase_invoice.advance_amount_repaired` (oprava zálohy odečtené podruhé u převzaté faktury)
- `purchase_invoice.advance_suggestion_dismissed` (zamítnutý AI návrh propojení)
- `purchase_invoice.deleted`
- `purchase_invoice.pdf_uploaded` / `pdf_downloaded`
- `purchase_invoice.our_pdf_downloaded`
- `purchase_invoice.isdoc_exported` / `pohoda_exported`
- `purchase_invoice.inbox_scanned`
- `purchase_invoice.vat_treatment_changed` (oprava DPH zařazení se stavem před a po)

### 23.11.23 REST API

Všechny operace jsou dostupné i přes REST API (`/api/v1/purchase-invoices/*`), viz [Swagger UI](/api/docs) nebo
[Redoc](/api/reference). Token musí mít pro změny rozsah `read_write`.

### 23.11.24 Oprava DPH zařazení bez storna

Akce **Změnit DPH zařazení** v detailu opraví u přijatého, zaplaceného i zaúčtovaného dokladu jen to, co rozhoduje o DPH:

- **Nárok na odpočet** v hlavičce (a procento u poměrného),
- **klasifikaci DPH** hlavičky a jednotlivých položek,
- **nárok na odpočet částí rozpisu DPH**, má-li ho doklad.

Částky, data ani dodavatel se nemění a doklad se nestornuje. Akci vidí správce firmy a role s oprávněním **Změnit DPH
zařazení přijaté faktury** (výchozí účetní ho má). Stornovaný doklad opravit nejde, nejdřív ho vraťte ze storna.

Co se stane po uložení:

- **Zaúčtovaný doklad v otevřeném období** se přeúčtuje na místě, zápis v deníku zůstane týž (například DPH z účtu 343
  přejde do nákladu, když nárok změníte na **Bez nároku**).
- **Zaúčtovaný doklad v uzavřeném období** nebo k datu, ke kterému je účetnictví uzamčené, opraví jen správce a jen
  s volbou storna a přeúčtování: původní zápis se stornuje a opravený doklad se zaúčtuje do aktuálního otevřeného období.
- **Doklad v podaném období DPH** (období odpočtu, za které je podané přiznání k DPH nebo kontrolní hlášení): změnu, která
  se promítne do evidence DPH, provede jen správce a musí ji výslovně potvrdit. Opravu pak vykažte opravným nebo
  dodatečným tvrzením (viz [Výkazy DPH](41_Vykazy_DPH.md#415-krok-za-krokem-oprava-uz-podaneho-priznani-nebo-hlaseni)).
  Stejná ochrana platí pro vynucenou úpravu a pro členění DPH položek v kontrolním okně.

Každá provedená oprava se zapíše do historie dokladu se stavem před a po (`purchase_invoice.vat_treatment_changed`).

### 23.11.25 Vrátit ze storna a stejné číslo dokladu

Stornovaný doklad zůstává v evidenci kvůli auditní stopě. Pokud jste ho stornovali omylem, otevřete jeho detail a použijte
akci **Vrátit ze storna**: doklad se vrátí do stavu **Přijatá** a dál s ním pracujete jako dřív.

Číslo dokladu dodavatele s datem vystavení drží i stornovaný doklad. Když zadáte ručně fakturu se stejným číslem a datem,
aplikace řekne, že shodný doklad existuje a je stornovaný, a nabídne:

- **Uložit přesto** - vznikne nový doklad se stejným číslem,
- odkaz na stornovaný doklad, kde ho můžete **Vrátit ze storna** místo zakládání nového.

Při vytěžení (AI import), skenování složky a zpracování příchozích dokladů se stornovaný doklad za duplikát nepovažuje: ze
stejného souboru nebo se stejným číslem vznikne nový doklad. Nestornovaný doklad se stejným souborem nebo číslem a datem
import dál zastaví a ukáže jeho číslo.

**Možná duplicita s jiným datem vystavení.** Tentýž doklad může přijít dvakrát s různě přečteným datem, například jednou
převzatý z jiného účetního programu a podruhé vytěžený z PDF. Aplikace proto hledá i nestornovaný doklad téhož dodavatele
se stejným číslem dokladu a jiným datem vystavení, nejvýš rok před nebo po. Čísla se porovnávají bez mezer a oddělovačů,
takže `FV 2025/0042` a `FV-2025-0042` jsou shoda, `ZF-2025-0042` už ne. Uložení to neblokuje:

- při ručním uložení v editoru se ukáže varování s číslem, datem a částkou existujícího dokladu a tlačítkem
  **Otevřít doklad**,
- vytěžení PDF, import ISDOC a Pohoda XML, skenování složky a příchozí doklady založí doklad jako **koncept** (i když
  dávka zakládá doklady rovnou jako přijaté) a do žlutého hlášení ke kontrole připíší větu „Možná duplicita: doklad č. …
  od tohoto dodavatele už existuje" s datem vystavení a částkou,
- převody z Fakturoidu a iDokladu stav dokladu přebírají ze zdrojového systému, hlášení ale připíší také.

Pokud jde opravdu o tentýž doklad, koncept smažte nebo stornujte. Pokud jde o jiný doklad (například další splátka
s opakovaným číslem), hlášení potvrďte tlačítkem **Beru na vědomí**.

**Opravená verze se stejným číslem i datem.** Dodavatel někdy pošle opravenou fakturu pod původním číslem a datem
(například recepce naskenuje opravu do sdíleného disku). Vytěžení v příchozích dokladech porovná částky s dokladem, který
už je v evidenci. Shodné částky jsou běžná duplicita. Liší-li se celková částka nebo základ o víc než 1 jednotku měny,
podání zůstane ve frontě se žlutým hlášením **Opravená verze faktury, která už je v evidenci** a odkazem na původní
doklad:

- je-li původní doklad **koncept**, tlačítko **Nahradit koncept** ho smaže a podání vytěží znovu jako nový koncept
  (potřebujete právo mazat přijaté faktury),
- je-li původní doklad už **přijatý**, rozdíl zaúčtujte opravným dokladem,
- platí-li původní doklad, podání smažte.

Hromadné vytěžení takové podání znovu neposílá.

### 23.11.26 Doklady z e-mailu

Stránka `Nákup → Doklady z e-mailu` vysvětluje, jak si aplikace sama vyzvedává faktury z e-mailové schránky,
a ukazuje, jak načítání právě funguje. Vidí ji každý, kdo má oprávnění k příchozím dokladům.

**K čemu to je.** Dodavatelé posílají faktury jako přílohy e-mailů. Když firma nastaví IMAP schránku a zapne u ní
**Načítat PDF faktury z příloh**, aplikace schránku zhruba každých 30 minut projde, posoudí PDF přílohy
a doklady pro vaši firmu založí v `Nákup → Příchozí doklady` se zdrojem **E-mail**. Tam je účetní zpracuje stejně
jako doklady z portálu. Z e-mailu se nic samo nezaúčtuje. Stejná schránka může načítat i bankovní avíza a PDF
výpisy, ty se ale ukládají do banky, ne do příchozích dokladů.

**Postup nastavení:**

1. Připravte e-mailovou adresu jen na doklady (například `faktury@vasefirma.cz`), nebo si do ní nastavte přeposílání
   faktur z jiné schránky. Adresu dejte dodavatelům.
2. Zjistěte přístup ke schránce přes IMAP: server, port, uživatelské jméno a heslo. U Microsoft 365 se přihlašuje přes
   účet Microsoft ([§ 96.7.1](96_Nastaveni.md#9671-pripojeni-schranky-microsoft-365-pres-imap)).
3. Na stránce klikněte na **Nastavit e-mailovou schránku**. Otevře se `Peníze → Bankovní účty`, záložka
   **Bankovní avíza a PDF z e-mailu**. Založte **Nový IMAP účet**, vyplňte údaje, vyberte složku a spojení ověřte
   tlačítkem **Test** ([§ 30.7](30_Bankovni_ucty.md#307-krok-za-krokem-nacitani-bankovnich-aviz-z-e-mailu)).
4. Zapněte **Načítat PDF faktury z příloh** a účet aktivujte. Nechodí-li do schránky bankovní avíza, vypněte
   **Načítat bankovní avíza**.
5. Volitelně nastavte, co se má s e-mailem po zpracování stát (označit, přesunout do složky, nechat beze změny).
   Aplikace e-maily nemaže.

Tlačítko **Nastavit e-mailovou schránku** vidí jen správce firmy s právem zápisu k importu banky. Ostatní uživatelé
na stránce najdou jen vysvětlení a přehled, nastavení jim zařídí správce.

**Přehled na stránce:**

| Údaj | Význam |
|---|---|
| **Stav** | **Doklady se načítají** (schránka je aktivní a má zapnuté načítání faktur), **Faktury se nenačítají** (aktivní schránka bez načítání faktur), **Schránka je vypnutá** |
| **Poslední načtení** | Kdy se schránka naposledy prošla. Skončilo-li načtení chybou, stránka ji vypíše. |
| **Načteno za 30 dní** | Počet dokladů, které z e-mailu dorazily do příchozích dokladů této firmy za posledních 30 dní |
| **Čeká na zpracování** | Doklady z e-mailu, které ve frontě ještě nikdo nezpracoval |

Tlačítko **Zobrazit doklady z e-mailu** otevře příchozí doklady filtrované na zdroj E-mail. Má-li firma víc schránek,
stránka u každé ukáže čas posledního načtení a stav. Bez nastavené schránky ukáže jen vysvětlení a postup.

**Příliš velké zprávy.** Zprávu větší než 32 MB aplikace ze schránky nestahuje. Zapamatuje si ji (schránka, UID,
Message-ID, odesílatel, předmět, datum a velikost, bez obsahu) a načítání ji dál přeskakuje. Není to chyba načtení,
schránka zůstává v pořádku. Přehled ukáže upozornění s počtem takových zpráv a odkazem **Zobrazit seznam** na seznam
**Příliš velké zprávy** s odesílatelem, předmětem, datem, velikostí a schránkou. Zpracujte ji ručně: přílohu stáhněte z pošty a tlačítkem **Nahrát doklad**
ji nahrajte do příchozích dokladů. Pak zprávu tlačítkem **Skrýt** označte jako vyřízenou. Skrytá zpráva se už
nezobrazí a načítání ji dál přeskakuje. Chybou načtení zůstane jen zpráva, kterou nejde bezpečně poznat, protože
server nevrátil UIDVALIDITY složky a zpráva nemá Message-ID. Skrýt zprávu smí uživatel s právem zápisu k příchozím dokladům. Tentýž
seznam je i v `Peníze → Bankovní účty`, záložka **Bankovní avíza a PDF z e-mailu**, pod tabulkou IMAP účtů.

**Co aplikace převezme:** PDF faktury, zálohové faktury, dobropisy, účtenky a další doklady, v jejichž textu je
IČO, DIČ nebo název vaší firmy, a vždy PDF s vloženým ISDOC. Přílohy do 20 MB, nejvýše 20 z jedné zprávy.

**Co nepřevezme:** samostatné soubory ISDOC a XML, obrázky (JPG, PNG), skenované PDF bez textu, doklady pro jinou
firmu a e-maily, které neprojdou ověřením odesílatele (DKIM/DMARC). Takové doklady nahrajte do příchozích dokladů ručně.
Pravidla rozpoznání jsou v [§ 30.11.10](30_Bankovni_ucty.md#301110-nacitani-pdf-faktur-z-priloh).

**Typické potíže:**

<!-- cols: 34 66 -->
| Co vidíte | Co udělat |
|---|---|
| Poslední načtení skončilo chybou | V nastavení schránky zkontrolujte přihlašovací údaje a spojení ověřte tlačítkem **Test**. |
| Stav **Faktury se nenačítají** | U IMAP účtu zapněte **Načítat PDF faktury z příloh**. |
| Faktura nepřišla | V textu PDF chybí IČO, DIČ nebo název vaší firmy, nebo jde o sken bez textu. Výsledek každé přílohy vidí správce v tabulce **PDF doklady z příloh**. Doklad nahrajte ručně. |
| Nenačítají se žádné nebo jen staré zprávy | Zkontrolujte vybranou složku a **Zpracovat od data**. |
| Zpráva je v seznamu **Příliš velké zprávy** | Přílohu stáhněte z pošty, nahrajte ji tlačítkem **Nahrát doklad** a zprávu skryjte. |

### 23.11.27 Schvalovací cesty

Pro celý postup od podatelny po uvolnění úhrady včetně nastavení bez dimenzí viz [Flow dokladů](127_Flow_dokladu.md). Níže je postup pro samostatné schvalovací cesty.

V **Nastavení firmy → Schvalování dokladů** zapněte schvalovací cesty pro
vybranou firmu. Schvalování podle odpovědných osob dimenzí lze používat i
samostatně. Pokud cesta vyhoví dokladu jen pro některé dimenze, pro ostatní
se vyhodnotí také stávající nastavení odpovědných osob a limitů.

1. Přidejte pravidla podle hodnoty dimenze, druhu dokladu a částky bez DPH v Kč.
   Pravidla se vyhodnocují v nastaveném pořadí. Pro každou hodnotu dimenze a
   pro celý doklad se použije první odpovídající pravidlo v daném rozsahu.
2. Do kroku vyberte uživatele, předem připravenou skupinu nebo odpovědnou osobu
   dané hodnoty dimenze. Zvolte, jestli stačí souhlas jednoho člověka, nebo
   musí souhlasit všichni. V **Zástupech** můžete na určené období předat rozhodování
   jinému oprávněnému uživateli.
3. Na konceptu přijaté faktury otevřete náhled schválení. Uvidíte použitá pravidla,
   schvalovatele a kroky. Stejné pořadí kroku pro několik dimenzí běží souběžně.
   Kroky pro celý doklad následují po dokončení jeho dimenzí.
4. Použijte **Odeslat ke schválení** nebo požádejte o přijetí konceptu.
   Aktivní schvalovatelé najdou doklad v **Nákup → Ke schválení** a dostanou
   e-mail s odkazem.

Schvalovatel může schválit, zamítnout nebo vrátit doklad k doplnění.
Vrácení i zamítnutí vyžaduje důvod. V historii dokladu jsou jednotlivá kola,
použité cesty a rozhodnutí. Doklad převzatý k doplnění odešle účetní po opravě znovu.
Po posledním potřebném souhlasu aplikace přijme doklad běžným postupem.

Po změně účtu, dodavatele, částky, originálu nebo rozdělení mezi dimenze se
rozpracované kolo znovu vyhodnotí. Platné souhlasy k nedotčeným krokům se převezmou.
Pokud chybí oprávněný schvalovatel nebo kurz potřebný pro limit, doklad zůstane
konceptem a náhled ukáže příčinu. Po opravě nastavení lze schválení odeslat znovu.

## 23.12 Související kapitoly

- [Export přijatých faktur](24_Export_prijatych.md) - naše PDF, ISDOC, Pohoda a CSV pro účetní.
- [AI extrakce](25_AI_extrakce.md) - import z PDF přes nastaveného poskytovatele AI.
- [Platební příkazy](26_Platebni_prikazy.md) - hromadná úhrada přijatých faktur.
- [Účetní deník](52_Ucetni_denik.md) - kam se faktury zaúčtují.
- [Výkazy DPH](41_Vykazy_DPH.md) - jak faktury vstupují do přiznání a kontrolního hlášení.
