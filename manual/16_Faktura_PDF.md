# 16. Faktura - PDF, QR platba, odeslání e-mailem

> Návod, jak vystavenou fakturu zobrazit, stáhnout, odeslat klientovi, nasdílet
> odkazem, zaevidovat její úhradu a zaúčtovat. Vystavená faktura má neměnné
> PDF, které vzniká v okamžiku vystavení a dál se nemění.

## 16.1 Kdy to potřebujete

- Právě jste fakturu vystavili a potřebujete ji poslat klientovi.
- Klient chce PDF znovu nebo chce fakturu vidět online bez přihlášení.
- Přišla platba (celá nebo jen část) a chcete ji u faktury zaevidovat.
- Jste v podvojném účetnictví a vystavenou fakturu je potřeba zaúčtovat do deníku.
- Vystavená faktura obsahuje chybu a hledáte, jak ji opravit, stornovat nebo
  zrušit storno.
- Chcete zjistit, co přesně klient e-mailem dostal.

## 16.2 Než začnete

1. **Faktura musí být vystavená.** Koncept PDF s číslem nemá, vystavení je
   popsáno v [kapitole 15](15_Faktura_editor.md).
2. **Funkční odesílání e-mailů.** Zkontrolujte ho tlačítkem **Test odeslání**
   (detail faktury, nabídka **Další akce**, skupina **Komunikace**), které pošle
   testovací e-mail na adresu aktuální firmy. Chybí-li platná adresa firmy,
   použije se výchozí odesílací adresa instalace (`smtp.from_email`).
3. **Platný bankovní účet v měně faktury**, jinak se v PDF nezobrazí QR platba
   (viz [§ 16.10.7](#16107-qr-platba)). Účty spravujete v `Peníze → Bankovní účty`, záložce **Měny a účty**.
4. **E-mail klienta.** Vyplňte ho na kartě klienta nebo v kontaktech klienta,
   viz [kapitola 18](18_Klienti.md).
5. **Pro zaúčtování** firmu v režimu podvojného účetnictví a roli admin nebo
   účetní.
6. **Pro admin akce** (úprava vystavené faktury, smazání, vrácení z Zaplaceno)
   roli admin.

## 16.3 Krok za krokem: Odeslat fakturu klientovi e-mailem

1. Otevřete `Prodej → Vydané faktury` a klikněte na číslo faktury. Otevře se detail.

   ![Detail faktury](img/10_detail.webp)

2. Volitelně si PDF prohlédněte v náhledu na detailu nebo tlačítkem **Zobrazit PDF**.
3. Klikněte na **Odeslat klientovi**. Stejným tlačítkem odešlete i už odeslanou fakturu znovu.
4. V okně zkontrolujte příjemce. Přednost mají aktivní kontakty klienta pro účel
   **Doklady**. Hlavní e-mail je náhradní příjemce; nastavení zakázky může
   adresy doplnit nebo nahradit. Duplicity jsou sloučené.
   Seznam můžete upravit, přidat kopii (CC), skrytou kopii (BCC) a poznámku do e-mailu.
5. Potvrďte odeslání.

Má-li klient předepsaný předmět nebo název přílohy, použijí se (viz
[§ 18.4.1](18_Klienti.md#1841-predmet-e-mailu-a-nazev-prilozeneho-pdf)).

Chcete-li odeslat víc faktur najednou, označte je v seznamu faktur a klikněte na
**Odeslat klientovi (N)**. Každá faktura jde v samostatném e-mailu.

**Jak poznáte, že je hotovo:** faktura má stav Odesláno a v activity logu je
záznam s adresami příjemců. V sekci **Historie PDF** je u odeslané verze zelený
štítek **Odesláno** a seznam příjemců.

> [!TIP]
> Před prvním ostrým odesláním použijte **Test odeslání**. Předem zkontrolujte
> e-mail aktuální firmy, kam test dorazí. Ověříte šablonu, SMTP i vzhled PDF.

Příloha navíc k PDF (smlouva, předávací protokol) se přidává v sekci **Přílohy
e-mailu** na detailu, viz [§ 16.10.9](#16109-prilohy-e-mailu).

## 16.4 Krok za krokem: Zobrazit, vytisknout nebo stáhnout PDF

1. Otevřete detail faktury (`Prodej → Vydané faktury`, klik na číslo).
2. Klikněte na **Zobrazit PDF** (otevře fakturu v nové záložce bez dialogu pro uložení),
   na **Tisk** nebo na **Stáhnout PDF**.
   **Tisk** otevře rovnou tiskový dialog prohlížeče s PDF faktury, bez odbočky do nové
   záložky. Prohlížeč bez vestavěného prohlížeče PDF (typicky v mobilu) otevře PDF
   v nové záložce a vytisknete ho odtud. Když se tisk nepodaří připravit, aplikace
   to oznámí a v hlášce nabídne **Zobrazit PDF**.
3. V Chrome a Edge se u **Stáhnout PDF** otevře dialog Uložit jako. Poprvé zvolte
   složku, kam PDF dané firmy ukládáte. Prohlížeč si složku pamatuje zvlášť pro
   každou firmu a příště dialog otevře rovnou v ní.

**Jak poznáte, že je hotovo:** PDF je otevřené v záložce, odeslané na tiskárnu, případně
uložené ve vámi zvolené složce.

> [!TIP]
> Firefox a Safari dialog Uložit jako nepodporují, PDF se tam stáhne do výchozí
> složky prohlížeče. Totéž platí u přijaté faktury.

Samostatný soubor **ISDOC** stáhnete na detailu vydané faktury přes
**Další akce → Doklady a export → Stáhnout ISDOC**. Není potřeba posílat fakturu e-mailem.
Akce je dostupná i uživateli s právem čtení faktur a nezávisí na nastavení ISDOC
příloh e-mailů ani veřejné web faktury. Koncepty a stornované faktury ji nenabízejí;
u nájemních a zálohových kalendářů ji najdete na jednotlivých vydaných dokladech splátek.
Soubor má název `Faktura-<číslo faktury>.isdoc`; pokud je zapnutý podpis výstupu
**Vydaná faktura**, export použije stejný podpisový profil.

Anonymní spotřebitelský prodej se v PDF, na termotisku i na odkazu pro zákazníka
zobrazuje jako **Doklad o zakoupení**. Uvádí prodávajícího, datum nákupu, položky,
celkovou částku a u plátce rekapitulaci DPH. Údaje o kupujícím a příloha ISDOC
se do zákaznického PDF nevkládají. Související vratka má označení
**Vratka k dokladu o zakoupení**.

## 16.5 Krok za krokem: Zaevidovat platbu nebo částečnou úhradu

1. Otevřete detail faktury.
2. Přišla celá platba: klikněte na **Označit zaplaceno** (platba na celý zbytek).
3. Přišla jen část: klikněte na **Částečná úhrada**. V okně zkontrolujte částku
   (předvyplněn je zbytek), vyplňte datum platby a podle potřeby variabilní symbol,
   referenci a poznámku. Potvrďte.
4. Pokud chcete platbu zrušit, smažte ji křížkem (✕) v boxu **Platby**.

Platby se zaevidují i samy, když spárujete bankovní výpis nebo e-mailové
avízo, viz [kapitola 29. Banka](29_Banka.md).

**Jak poznáte, že je hotovo:** v boxu **Platby** je nový řádek s datem, částkou
a zdrojem. Stav úhrady ukazuje štítek **Částečně uhrazeno**, **Přeplaceno**
nebo Zaplaceno a v sumaci jsou řádky **Uhrazeno** a **Zbývá uhradit**.

> [!WARNING]
> Platbu navázanou na bankovní transakci nesmažete křížkem. Použijte **Zrušit
> spárování** v detailu výpisu. Platbu s vystaveným daňovým dokladem smažete až po
> smazání nebo stornu tohoto dokladu. Platba ze zaúčtovaného pokladního dokladu (zdroj
> **Pokladna**) má místo křížku zámek a zrušíte ji stornem dokladu v **Pokladně**,
> storno smaže i platbu. Úhrada se zdrojem **Převzato**, která nese
> uhrazenou část z doby před převodem z POHODY (úhrada v minulém roce, dorovnání
> úhrady), má místo křížku zámek a nesmaže ji ani **Zrušit úhradu**. Opravuje ji
> opakovaný převod.

U zálohové faktury a plátce DPH vzniká při částečné úhradě i daňový doklad
k přijaté platbě, viz [§ 16.10.2](#16102-platby-a-castecne-uhrady).

### 16.5.1 Rozpis částečných úhrad na PDF

V **Firma → Nastavení → Fakturace → Vzhled PDF dokladů** zapněte
**Tisknout rozpis částečných úhrad na faktuře** a uložte nastavení firmy.
Ve výchozím nastavení je volba pro každou firmu vypnutá.

Od první částečné úhrady obsahuje PDF vydané nebo zálohové faktury přehled
úhrad podle data. U každé uvidíte částku v měně faktury a variabilní symbol,
pokud je u úhrady evidován. Zápočet a dobropis mají vlastní označení.
Účet plátce, interní poznámky a bankovní reference se netisknou.

Například u faktury na 12 100 Kč po úhradách 5 000 Kč a 3 000 Kč uvidí
odběratel obě platby, celkem uhrazených 8 000 Kč a zbývajících 4 100 Kč.
Na tuto částku zní i QR platba. U pozastávky QR kód dál respektuje částku
splatnou nyní. Po doplacení ve více platbách rozpis zůstane. Při jediné
úhradě celé faktury se nezobrazí.

Volba platí i při novém stažení PDF dříve vystavené faktury, včetně stažení
z odkazu pro odběratele. Už odeslané přílohy se nemění.

## 16.6 Krok za krokem: Zaúčtovat fakturu do deníku

Vystavení a zaúčtování jsou dva oddělené kroky. Tlačítko **Zaúčtovat** vidí jen
firma v podvojném účetnictví, dokud faktura není zaúčtovaná, ani v konceptu či stornu.

1. Otevřete detail vystavené faktury.
2. Klikněte na **Zaúčtovat** a potvrďte dotaz „Zaúčtovat doklad do účetního deníku?“.
3. Chcete-li zaúčtovat víc faktur, označte je v [seznamu faktur](14_Faktury.md#14117-hromadne-akce-prehled)
   a klikněte na **Zaúčtovat (N)**. Nabídne se jen z vybraných ty vystavené a dosud nezaúčtované.

**Jak poznáte, že je hotovo:** detail se obnoví, objeví se štítek **Zaúčtováno**
(datum je v bublině) a v menu s dalšími akcemi je **Zobrazit v deníku**. Pod
položkami je rozbalená sekce **Zaúčtování** s kontací.

> [!TIP]
> Zaúčtování při vystavení můžete zapnout automaticky, viz
> [§ 96.11](96_Nastaveni.md#969-krok-za-krokem-automaticke-uctovani).
> Pak tento krok odpadá.

Pravidla a hlášky najdete v [§ 16.9](#169-kdyz-neco-nejde) a [§ 16.10.3](#16103-zauctovani-do-deniku).

## 16.7 Krok za krokem: Sdílet fakturu odkazem (web faktura)

1. Otevřete detail vystavené faktury (koncept odkaz nemá).
2. Klikněte na **Web faktura**. První použití odkaz vytvoří.
3. V okně odkaz zkopírujte do schránky nebo ho otevřete v novém panelu.
4. Odkaz se automaticky přidává i do e-mailu při odeslání faktury jako tlačítko
   **Zobrazit fakturu online**.
5. Pokud odkaz unikl nesprávnému příjemci, v okně zvolte **Vygenerovat nový odkaz**.
   Starý odkaz okamžitě přestane platit.
6. Pokud napojený systém čeká na událost publikace, v okně zvolte **Publikovat**.
   Dialog pak zobrazí čas publikování.

**Jak poznáte, že je hotovo:** po prvním otevření klientem se na detailu
objeví štítek **Zobrazeno klientem**.

> [!WARNING]
> Kdo odkaz má, fakturu vidí. Odkaz proto posílejte jen klientovi. Pokud web
> faktura není vidět, provozovatel ji mohl vypnout, viz
> [§ 16.10.12](#161012-vypnuti-web-faktury-na-instalaci).

## 16.8 Krok za krokem: Opravit nebo zrušit vystavenou fakturu

Preferované řešení chyby je vždy **dobropis** nebo **storno + nová faktura**.
Úpravy a smazání jsou výjimečné. Upravit vystavenou fakturu smí admin a role
s právem **Upravit vystavenou fakturu**, smazat jen admin.

1. Otevřete detail faktury a v nabídce **Další akce** klikněte na **Storno / dobropis**.
2. V okně **Storno / Dobropis** zvolte jednu z možností:
   - **Vystavit dobropis (opravný daňový doklad)** (doporučeno) - vznikne koncept
     dobropisu se zápornými položkami, klient dostane oficiální opravu.
   - **Pouze interní storno** - jen interní označení, klient nedostane nic.
   - **Smazat fakturu (admin, force-delete)** - nevratné smazání, jen výjimečně.
3. Překlep v ještě neodeslané faktuře opraví admin (nebo role s právem **Upravit
   vystavenou fakturu**) tlačítkem **Upravit vystavenou**.
4. Fakturu označenou omylem jako zaplacenou vrátíte tlačítkem **Nezaplacené**.
5. Fakturu stornovanou omylem obnovíte tlačítkem **Zrušit storno** v menu **Další akce**.

**Jak poznáte, že je hotovo:** faktura má nový stav a akce je v activity logu.

Dobropisy k faktuře ukazuje její detail v sekci **Dobropisy**: číslo dobropisu (odkaz na jeho
detail), datum vystavení, stav a částku, včetně konceptů a stornovaných dobropisů. Řádek
**Dobropisováno celkem** sčítá jen vystavené dobropisy, koncepty a storna do něj nepočítá.
Bez dobropisů se sekce nezobrazí.

Podmínky, vedlejší účinky a omezení každé akce jsou v
[§ 16.10.14](#161014-admin-akce-nad-vystavenou-fakturou).

## 16.9 Když něco nejde

### 16.9.1 Zaúčtování selže

| Co vidíte | Proč | Co udělat |
|---|---|---|
| Doklad nemá řádky k zaúčtování | Faktura je proforma, záloha nebo storno. Ty se neúčtují (proforma až po vyúčtování). | Zaúčtujte až finální doklad. |
| Doklad v cizí měně nemá vyplněný směnný kurz | Chybí kurz k datu účetního případu. | Doplňte kurz na faktuře. |
| Pro datum dokladu neexistuje účetní období | Období není založené. | Založte ho v `Nástroje → Uzávěrka`. |
| Účetní období je uzavřené | Do uzavřeného období nelze účtovat. | Viz [Uzávěrka](72_Uzaverka.md). |
| Účetní zápis není vyvážený (MD ≠ Dal) | Špatná předkontace nebo částky. | Zkontrolujte předkontaci a částky dokladu. |
| V účtové osnově chybí potřebný účet | Účet v předkontaci chybí nebo je deaktivovaný. | Doplňte nebo aktivujte ho v [Účtovém rozvrhu](66_Ucetni_osnova.md). |
| Zápis dokladu je stornovaný | Stornovaný zápis nelze přepsat. | Opravu zaúčtujte novým zápisem. |
| Doklad nebyl nalezen | Faktura mezitím byla smazána nebo změnila stav. | Obnovte stránku. |

### 16.9.2 Ostatní situace

| Co vidíte | Proč | Co udělat |
|---|---|---|
| V PDF chybí QR platba | Bankovní účet neprošel kontrolou (mod-11 u CZ účtů, kontrolní součet IBAN u EUR). U konceptu CZK chybí variabilní symbol. | Opravte účet v `Peníze → Bankovní účty`, záložce **Měny a účty**. Koncept CZK dostane QR až s VS. |
| Tlačítko **Web faktura** chybí a odkazy hlásí neplatný odkaz | Web faktura je vypnutá pro celou instalaci. | Viz [§ 16.10.12](#161012-vypnuti-web-faktury-na-instalaci). |
| **Nezaplacené** skončí chybou | Faktura má spárovanou bankovní transakci. | V detailu výpisu klikněte na **Zrušit spárování**, faktura se vrátí do Vystaveno. |
| Platbu nejde smazat | Je navázaná na bankovní transakci nebo na daňový doklad k platbě. | Zrušte spárování, resp. nejdřív smažte nebo stornujte daňový doklad. |
| **Zrušit storno** nejde | Faktura je v uzavřeném období nebo uzamčené části účetnictví, storno je zaúčtované a zápisy nejde smazat, nebo je faktura zrušená dobropisem. | Vystavte novou fakturu. |
| Dávka **Zaúčtovat (N)** nejde | Výběr překročil 500 dokladů. | Rozdělte výběr. |
| Náhled PDF na detailu je starý po editaci | Náhled se neobnovuje sám. | Obnovte stránku (F5). |
| Přílohu nejde přidat | Překročen limit 10 MiB na soubor nebo 20 MiB celkem, nebo nepovolený formát. | Viz [§ 16.10.9](#16109-prilohy-e-mailu). |

## 16.10 Podrobnosti a pravidla

### 16.10.1 Detail faktury

Detail ukazuje:

- **Hlavičku** - variabilní symbol, typ, klient, data, částka, stav.
- **Položky** - řádky jen pro čtení.
- **Daňové zařazení** - karta se vším, co jde nastavit v editoru: reverse charge,
  klasifikace DPH (kód i popis), zjednodušený daňový doklad § 30, ceny zadané
  včetně DPH, osvobození od daně z příjmů i s důvodem a kategorie tržby.
- **Náhled PDF** - vložený náhled, který lze otevřít na celou obrazovku.
- **Originál PDF** - původní PDF dokladu, oddělené od vygenerovaného PDF (náhled
  a stažení). Import z iDokladu nebo Fakturoidu ho uloží sám (viz
  [21. Importy](21_Importy.md)), k ostatním fakturám ho lze nahrát ručně, viz níže.
- **Activity log** - kdo a kdy fakturu vytvořil, vystavil, odeslal a označil jako zaplacenou.

Otevřete-li detail ze seznamu faktur, vlevo od odkazu **Zpět na seznam** jsou šipky
předchozí a další faktury (zkratky `[` a `]`), které listují v pořadí a s filtry
seznamu, ze kterého jste přišli; detail otevřený přímým odkazem šipky nemá.

Akční tlačítka vpravo nahoře závisí na stavu faktury:

| Stav | Dostupné akce |
|---|---|
| Vystaveno | Zobrazit PDF, Stáhnout PDF, Odeslat klientovi, Web faktura, Označit zaplaceno, Částečná úhrada, Storno / dobropis, Test odeslání, Test upomínky, **Upravit vystavenou**, Zaúčtovat\* |
| Odesláno | Zobrazit PDF, Stáhnout PDF, Odeslat klientovi (znovu), Web faktura, Označit zaplaceno, Částečná úhrada, Odeslat upomínku (po splatnosti), Storno / dobropis, Zaúčtovat\* |
| Upomínka | Zobrazit PDF, Stáhnout PDF, Odeslat upomínku (další, s odstupem 14 dní), Web faktura, Označit zaplaceno, Částečná úhrada, Zaúčtovat\* |
| Zaplaceno | Zobrazit PDF, Stáhnout PDF, Web faktura, Storno / dobropis (dobropis pro vrácení peněz), Zaúčtovat\* |

\* Jen v podvojném účetnictví a dokud faktura nemá štítek **Zaúčtováno**, viz
[§ 16.10.3](#16103-zauctovani-do-deniku).

V liště stojí hlavní krok podle stavu (např. **Označit zaplaceno**), hned za ním **Upravit**
(u konceptu) nebo **Upravit vystavenou** (u vystavené faktury, má-li na ni uživatel právo)
a další časté akce, v liště jsou nejvýš tři tlačítka. Odkaz do deníku vyžaduje právo číst
účetnictví. Co se do lišty nevejde, je v nabídce **Další akce (…)** rozdělené do skupin
**Platby a párování**, **Komunikace**, **Účetnictví**, **Doklady a export** a **Vytvořit**.
Vzácné správcovské zásahy jsou ve sbalené části **Pokročilé** a **Storno / dobropis** se
smazáním stojí vždy úplně dole červeně.

**Test odeslání** a **Test upomínky** posílají na e-mail aktuální firmy,
případně na výchozí odesílací adresu instalace. Stav faktury ani počítadlo
upomínek testem nemění.

#### Originál PDF dokladu

Faktura převzatá z jiného systému (například z POHODY) nebo vystavená mimo aplikaci
může nést svůj původní PDF doklad. Box **Originál PDF** v detailu faktury nabízí:

- **Nahrát originál PDF** - když faktura originál nemá; soubor lze vybrat tlačítkem
  nebo přetáhnout na box.
- **Nahradit** - nahraje jiný soubor místo stávajícího originálu.
- **Odebrat** - originál z faktury odstraní.

Nahrát lze jen PDF do 20 MiB; kontroluje se obsah souboru, ne přípona. Originál je
jen archivovaná kopie: nemění stav, částky ani zaúčtování faktury, a proto jde nahrát
i u zaúčtované faktury nebo v uzamčeném období. Ovládání vidí uživatel s právem
upravovat vydané faktury. Nahrání, náhrada i odebrání se zapíší do aktivity faktury.

**Hromadné nahrání.** V seznamu vydaných faktur v nabídce **…** je akce **Nahrát
originály PDF**. Vyberte nebo přetáhněte víc PDF souborů najednou (nejvýše 500).
Ke každému souboru se podle názvu najde faktura firmy: číslo faktury nebo variabilní
symbol musí být v názvu jako samostatná část, nezáleží na diakritice, velikosti písmen
ani oddělovačích. `FV-2026-001.pdf` i `Faktura fv 2026 001.pdf` patří k faktuře
FV-2026-001, `FV-2026-0012.pdf` k ní nepatří. Náhled ukáže soubory:

| Stav | Význam |
|---|---|
| Spárováno | Soubor patří jedné faktuře. Má-li faktura už originál, náhled upozorní, že ho soubor nahradí. |
| Nespárováno | Název neobsahuje číslo žádné faktury firmy, nebo soubor není PDF. |
| Nejednoznačné | Název sedí na víc faktur, nebo na tutéž fakturu míří víc souborů. |

Tlačítko **Nahrát spárované** nahraje jen spárované soubory; nespárované
a nejednoznačné nahrajte ručně v detailu faktury.

### 16.10.2 Platby a částečné úhrady

Každá faktura i zálohová faktura může mít víc evidovaných plateb (splátky, více
převodů, e-mailová avíza). Platby vznikají:

- **automaticky** při párování bankovního výpisu nebo e-mailového avíza (viz
  [Banka](29_Banka.md)); i částečná platba se shodným variabilním symbolem se zaeviduje,
- tlačítkem **Částečná úhrada** (okno s částkou, datem platby, volitelným VS,
  referencí a poznámkou),
- tlačítkem **Označit zaplaceno** (zkratka pro platbu na celý zbytek).

Box **Platby** zobrazuje datum, částku, zdroj (ručně, banka, označeno zaplaceno),
referenci a u záloh odkaz na daňový doklad k platbě. Po smazání platby, která
přestala doklad pokrývat, se faktura vrátí ze stavu Zaplaceno mezi pohledávky.
Platba navázaná na bankovní transakci se maže přes **Zrušit spárování** v detailu
výpisu, platba s vystaveným daňovým dokladem až po jeho smazání nebo stornu
a platba z pokladního dokladu stornem dokladu v Pokladně.

Pokud iDoklad importoval související bankovní pohyb, ale nevytvořil z něj
samostatnou platbu, zobrazí se pod platbami jako **Související bankovní pohyb**
s odkazem na výpis. Faktura tak neztratí vazbu na zdrojový pohyb ani když ji
iDoklad už označil jako uhrazenou.

Stav úhrady ukazuje štítek **Částečně uhrazeno** (přijata část peněz, zbytek se
dál upomíná a počítá do pohledávek) a **Přeplaceno** (přišlo víc než částka
k úhradě). V sumaci detailu jsou řádky **Uhrazeno** a **Zbývá uhradit**; stejný
rozpis má PDF. QR platba v PDF, e-mailu i upomínce zní vždy jen na zbývající částku.

#### Zálohová faktura: daňový doklad k přijaté platbě

Plátce DPH musí ke každé úplatě přijaté před uskutečněním plnění vystavit
**daňový doklad k přijaté platbě** (§ 28 odst. 2 ZDPH) s DUZP = den přijetí
platby. Datum vystavení je také den přijetí platby, i když doklad vznikne později,
takže splní lhůtu 15 dnů od přijetí úplaty. U částečné úhrady zálohové faktury ho MyÚčto vystaví jako koncept
automaticky (bankovní párování) nebo na klik (zaškrtávátko v okně Částečná úhrada
či tlačítko v boxu Platby):

- DPH se počítá **shora koeficientem** (§ 37) a platba se rozdělí mezi sazby DPH
  zálohy poměrně podle jejich vah,
- doklad se čísluje ve vlastní řadě daňových dokladů k přijaté platbě, má-li ji firma
  v číselníku řad ([§ 95.6.1](95_Multi_supplier.md#9561-ciselnik-rad-vic-rad-pro-jeden-druh-dokladu)),
  jinak v řadě faktur; do výkazů DPH, KH a Knihy DPH vstupuje v měsíci platby
  a vystavením je rovnou zaplacený,
- u **neplátce DPH** a u plnění v **přenesené daňové povinnosti** se nevystavuje
  (u reverse charge se záloha nedaní, daň vzniká až k DUZP plnění).

Finální doklad (vyúčtování) pak ke zdaněným platbám přidá **záporné odpočtové
řádky** (§ 37a), takže se zdaní jen zbytek, nic dvakrát. Vyúčtovat lze i jen
částečně uhrazenou zálohu: odpočet pokryje přijaté platby a zbytek zůstane na
finálním dokladu k úhradě. Jakmile finál existuje, další daňový doklad k platbě
už vystavit nejde (a obráceně ruční párování zálohy s daňovými doklady k platbě
je blokované) - ochrana proti dvojímu zdanění. Daňový doklad k platbě ani vazbu
finálu s odpočtovými řádky § 37a nelze samostatně stornovat nebo rozpojit;
chybný cyklus se opravuje nejdřív stornem finální faktury. U cizoměnové platby
se pro DPH použije kurz k datu přijetí platby, ne kurz původní proformy.

Má-li firma v nastavení po úhradě zálohy vystavovat **vyúčtovací fakturu**,
vznikne po doplacení zálohy koncept faktury. Pokud plnění ještě nenastalo
(záloha na zakázku), otevřete koncept a v menu **…** zvolte **Změnit na daňový
doklad k platbě**. Koncept faktury se odstraní a místo něj vznikne koncept
daňového dokladu ke každé platbě zálohy, která ho ještě nemá. Vystavenou fakturu
takto změnit nejde, tu je potřeba stornovat.

### 16.10.3 Zaúčtování do deníku

Vystavená faktura sama o sobě do [Účetního deníku](52_Ucetni_denik.md) nic
nezapíše. Tlačítko **Zaúčtovat** (sekundární, vedle hlavní platební nebo
upomínkové akce) se zobrazí jen firmám v podvojném účetnictví, dokud faktura nemá
štítek **Zaúčtováno** a není v konceptu ani stornu. Klik vytvoří zápis podle
[předkontace](73_Ucetni_nastroje.md#735-krok-za-krokem-predkontace).

Zaúčtovat smí jen **admin nebo účetní**. Role klient tlačítko sice uvidí, ale klik
skončí chybou oprávnění. Při selhání aplikace zobrazí konkrétní důvod, viz
tabulku v [§ 16.9.1](#1691-zauctovani-selze).

**Hromadné zaúčtování.** Aplikace účtuje doklady jeden po druhém (chyba jednoho
neblokuje ostatní) a na konci zobrazí souhrn „Zaúčtováno {ok}, chyby: {err}“
s konkrétní hláškou u každého selhaného čísla dokladu. Dávka je omezená na
**500 dokladů**.

**Automatické zaúčtování při vystavení** nastavuje admin, viz
[§ 96.11](96_Nastaveni.md#969-krok-za-krokem-automaticke-uctovani).

**Sekce Zaúčtování na detailu.** U zaúčtované faktury je pod položkami sekce
**Zaúčtování** s kontací tak, jak je v deníku. Sekce je sbalená, rozbalenou ji
můžete mít v [Předvolbách zobrazení](08_Prihlaseni.md#861-predvolby-zobrazeni).
V úzkém sloupci (například vedle náhledu PDF) se rozpad na účty ukáže po řádcích:
účty MD a Dal pod sebou se štítky dimenzí a částka celá vpravo. Kromě odkazu
**Otevřít v deníku** má:

- **Podle čeho se účtovalo** - [předkontaci](73_Ucetni_nastroje.md#735-krok-za-krokem-predkontace),
  ze které kontace vznikla (u vydané faktury podle klíče výnosu na hlavičce),
  její účty MD/Dal a informaci, jestli platí firemní, nebo systémové výchozí
  nastavení. Tlačítko **Upravit předkontaci** otevře rovnou ten jeden klíč
  v Nástrojích. Podrobně [§ 52.8.3](52_Ucetni_denik.md#521493-podle-ceho-se-uctovalo).
- **Přeúčtovat** (admin nebo účetní) - opraví kontaci, která už v deníku je.
  V otevřeném období se zápis přepíše, v zamčeném nebo uzavřeném vznikne storno
  a nový zápis; viz [§ 52.8.2](52_Ucetni_denik.md#521492-preuctovani-z-dokladu-sekce-zauctovani).
- **Souvisí** - protějšky zápisu (úhrady, bankovní pohyby, ručně navázané doklady)
  s odkazem do deníku i na zdrojový doklad, jejich kontací a poznámkami (např.
  poznámka zapsaná u bankovního pohybu úhrady).
- **Poznámky** - poznámky zápisu, tytéž jako v deníku a u bankovního pohybu
  ([§ 52.6.3](52_Ucetni_denik.md#521473-poznamky-k-zapisu)).

### 16.10.4 PDF struktura

Vygenerované PDF obsahuje:

1. **Hlavičku** - logo dodavatele, jméno, adresa, IČO, DIČ, kontakt.
2. **Adresáta** - klient (firma, adresa, IČO, DIČ). U zemí s národním daňovým
   číslem se tiskne navíc s nativním názvem: slovenský klient má `IČO → DIČ → IČ DPH`
   (u neplátce jen IČO a DIČ), německý nebo rakouský Steuernummer, polský NIP,
   maďarský Adószám (viz [§ 18.7.3](18_Klienti.md#1873-slovensky-klient-a-narodni-danova-cisla)).
3. **Číslo faktury** a **typ** (Faktura, Proforma, Dobropis, Storno).
4. **Data** - vystaveno, DUZP, splatnost. Se zapnutou volbou **Tisknout na faktuře,
   kdo ji vystavil** (interně `Firma → Nastavení`, klientsky `Firma → Nastavení firmy → Branding`) přibude řádek **Vystavil** se jménem
   uživatele, který doklad vystavil. Jméno se uloží při vystavení, takže pozdější
   přejmenování uživatele už vystavený doklad nezmění. Doklad vystavený před zapnutím
   této evidence, převzatý importem nebo zobrazený jako koncept ukáže autora dokladu.
   Doklad vystavený bez přihlášeného uživatele (schválení výkazu klientem přes odkaz
   nebo pravidelná fakturace spuštěná automaticky) ukáže také autora. Stejné jméno vidíte
   v detailu faktury. U už vystavených dokladů se řádek objeví až po přegenerování
   jejich PDF (například po úpravě dokladu), dříve uložené PDF se samo nemění.
   Hlavička s body 1 až 4 zabírá zhruba polovinu první strany. Volba **Kompaktní hlavička
   PDF faktury (nestandardní vzhled)** (interně `Firma → Nastavení`, klientsky `Firma → Nastavení firmy → Branding`,
   výchozí vypnuto) ji zhustí asi na čtvrtinu strany: označení dokladu (například „Zálohová
   faktura“ nebo „Opravný daňový doklad“) je vlevo a číslo dokladu vpravo na jednom
   řádku, název firmy se bez loga netiskne nahoře, ale jen v bloku Dodavatel (logo
   zůstává vlevo na stejném řádku, s volbou názvu vedle loga i název). Dodavatel
   a odběratel mají menší písmo a mezery, země pokračuje na řádku s PSČ a městem, IČO
   a DIČ jsou na jednom řádku. Údaje dokladu (data, symboly, úhrada, Vystavil) mají menší
   řádky. Odkaz na původní fakturu a štítek ISDOC jsou na řádku s označením dokladu.
   Nic z hlavičky nezmizí, černobílá faktura i anglická verze fungují stejně. Volba mění
   jen vzhled, projeví se na konceptech a na PDF vytvořených po zapnutí.
5. **Bankovní spojení** - číslo účtu nebo IBAN, BIC, banka, variabilní symbol.
   Se zapnutou volbou **Bankovní spojení jen v patičce PDF faktury (nestandardní umístění)** (interně `Firma → Nastavení`, klientsky `Firma → Nastavení firmy → Branding`,
   výchozí vypnuto) se číslo účtu, IBAN, BIC a banka tisknou v patičce každé strany
   a platební panel u součtu ukáže jen QR platbu v rámečku s popiskem. Variabilní symbol
   zůstává v údajích dokladu nad položkami. Uhrazená faktura, platba hotově nebo kartou
   a vyúčtování k vrácení vypadají stejně jako bez volby. Projeví se na konceptech a na PDF
   vytvořených po zapnutí. Již uložená PDF vystavených dokladů zůstávají zachována.
   Bez další volby se bankovní spojení tiskne jen u převodu k úhradě. Kdo ho chce mít na
   každém dokladu jako údaj firmy, zapne volbu **Bankovní spojení na každém PDF faktury**
   (na stejném místě, výchozí vypnuto). Číslo účtu, IBAN, BIC a banka se pak vytisknou
   na každém dokladu vždy na stejném místě, v údajích dokladu pod řádkem **Úhrada**: u převodu,
   u uhrazené faktury, u platby hotově, kartou, inkasem, na dobírku nebo zápočtem
   i u vyúčtování k vrácení. U převodu k úhradě se účet v rámečku u součtu neopakuje, rámeček
   ukáže **Způsob úhrady: Bankovní převod**, variabilní symbol a QR platbu. Se zapnutým
   bankovním spojením v patičce se tisknou v patičce každé strany, tentokrát u všech
   dokladů, a převod k úhradě vypadá stejně jako bez volby. QR platba se tiskne jen u převodu.
   U uhrazených faktur, vratek a plateb bez převodu jsou bankovní údaje označené jako
   informativní. Platební panel zachová stav **UHRAZENO** i pokyn k platbě kartou.
   Volba se projeví na konceptech a na PDF vytvořených po zapnutí.
6. **Položky** - tabulka (Popis, Množství, Cena, DPH, Celkem). U položky s vybranými
   kusy skladové karty se pod popisem vypíšou sériová čísla („Výr. č.: …“, například VIN)
   nebo šarže s expirací a množstvím („Šarže: …“), viz [§ 37.5.1](37_Sklad.md#3751-vydej-fakturou).
   Textový řádek ([§ 15.9.3](15_Faktura_editor.md#1593-polozky)) se tiskne přes celou
   šířku tabulky, bez množství a cen.
   Se zapnutou volbou **Na PDF faktury rozepsat slevu z ceníkové ceny** (interně `Firma → Nastavení`, klientsky `Firma → Nastavení firmy → Branding`,
   výchozí vypnuto) má tabulka místo sloupce Cena/j sloupce **Cena/j před slevou**, **Sleva**
   a **Cena/j po slevě**, pokud má faktura aspoň jednu položku se slevou z ceníkové ceny.
   Položka bez ceníkové ceny nebo s přirážkou ukáže jen výslednou cenu. U faktury s cenami
   včetně DPH jsou obě ceny bez DPH. Ceníková cena nemění částky dokladu ani export ISDOC
   a POHODA. Slevu lze zadat i přímo u řádku v editoru, viz
   [§ 15.9.3](15_Faktura_editor.md#1593-polozky).
   Faktury s mnoha položkami zhustí volba **Kompaktní řádky položek na PDF faktury (nestandardní vzhled)**
   (interně `Firma → Nastavení`, klientsky `Firma → Nastavení firmy → Branding`, výchozí vypnuto): tabulka položek má menší odsazení a písmo,
   sloupec popisu je širší na úkor rezervy číselných sloupců (milionové částky se do nich
   pořád vejdou) a rozpis balení („celkem 80 ks“) i sériová čísla a šarže se tisknou drobným
   písmem za popisem položky na stejném řádku. Faktura s 50 položkami a dvouřádkovými názvy
   dílů má místo čtyř stran dvě, se sloupci rozpisu slevy u řádku místo pěti tři.
   Volba mění jen vzhled tabulky, částky ani ostatní části dokladu ne. Projeví se na
   konceptech a na PDF vytvořených po zapnutí. Již uložená PDF vystavených dokladů
   zůstávají zachována. PDF může také zobrazit rozpis základního množství a počtu balení.
   Volba **Kód položky na PDF faktury** v sekci **Specifické vzhledy PDF dokladů**
   (interně `Firma → Nastavení → Doklady`, klientsky `Firma → Nastavení firmy → Branding`,
   výchozí vypnuto) přidá tabulce první sloupec **Kód**. U převzatých faktur (import ISDOC
   a POHODA XML) je to kód položky z importu. U položky se skladovou kartou je to kód karty,
   který se uloží s řádkem při prvním uložení s kartou a drží se, dokud se karta na řádku
   nezmění: pozdější přejmenování karty doklad nezmění, po výměně karty platí kód nové
   karty. Dobropis, kopie faktury a konečná faktura ze zálohy přebírají kód z původního
   dokladu. Řádek s kartou, u kterého kód uložený není, dostane dnešní kód karty. Položka bez
   karty a bez kódu má sloupec prázdný. Dlouhý kód se v buňce zalomí na další řádek.
   I v kompaktních řádcích se název položky tiskne celý, včetně ručních zalomení.
   Volba **EAN položky na PDF faktury** ve stejné sekci (výchozí vypnuto) přidá první sloupec
   **EAN**. Se zapnutým kódem položky má tabulka místo dvou sloupců jeden sloupec **Kód / EAN**
   s EAN pod kódem. Je to EAN prodejního balení v jednotce řádku
   (například karton), jinak EAN skladové karty. EAN se uloží s řádkem při uložení s kartou
   a drží se, dokud se na řádku nezmění karta ani jednotka: pozdější změna EAN na kartě
   vystavený doklad nezmění. Dobropis, kopie faktury a konečná faktura ze zálohy přebírají
   EAN z původního dokladu. Řádek s kartou bez uloženého EAN dostane dnešní EAN karty,
   položka bez skladové karty má sloupec prázdný.
   Volba **Cena za jednotku s DPH na PDF faktury** (výchozí vypnuto) u plátce DPH přidá za
   cenu za jednotku (u rozpisu slevy za cenu po slevě) sloupec **Cena/j s DPH**. U faktury
   s cenami včetně DPH je to zadaná cena řádku, jinak cena bez DPH navýšená sazbou řádku.
   Doklad s přenesenou daňovou povinností má ve sloupci cenu bez DPH. U neplátce se nic
   nemění. Nové sloupce berou šířku nejdřív popisu, pak poměrně ostatním sloupcům, a tabulka
   s nimi má užší odsazení a o stupínek menší písmo částek, takže se vejde na šířku stránky
   i se všemi volbami a s kompaktními řádky. Částky
   dokladu, součty a rekapitulace DPH se nemění. Obě volby se projeví na konceptech a na PDF
   vytvořených po zapnutí, platí pro faktury, zálohové faktury, dobropisy i daňové doklady.
   Volba **Bez ceny s DPH u položek PDF faktury (nestandardní vzhled)** (výchozí vypnuto) u plátce DPH
   netiskne u jednotlivých položek sloupec **S DPH**, jeho šířku dostane popis. Součty
   a rekapitulace DPH zůstávají. U neplátce se nic nemění.
7. **Sumář** - mezisoučet, sleva, rozpis DPH, **CELKEM**. Nenulová DPH se zobrazuje
   se znaménkem i u dobropisu, včetně přepočtu do CZK.
   Faktura s pozastávkou ([§ 15.9.4](15_Faktura_editor.md#1594-sumar-vpravo)) má pod
   **CELKEM** řádek **Pozastávka 10 %** se zápornou částkou a pod popiskem menším písmem
   „splatná 30. 6. 2027“, u pozastávky bez data „do dokončení díla“; pod ním **K úhradě nyní**. Po částečné úhradě
   následují **Uhrazeno**, **Zbývá uhradit nyní** a **Pozastávka k úhradě později**, pod
   nimi případná poznámka k pozastávce. CELKEM a rozpis DPH zůstávají beze změny. Anglická
   faktura tiskne Retention, Amount due now a until completion of the work.
   Má-li faktura řádky recyklačního příspěvku ([§ 15.9.3](15_Faktura_editor.md#1593-polozky)),
   nad sumářem je tabulka **Recyklační příspěvky celkem** s množstvím a částkou bez DPH
   po typech příspěvku. U řádku příspěvku se pod popisem tiskne sazba (například
   „Sazba: 2,5 kg × 8,00 CZK/kg“). Na faktuře v cizí měně je u sazby i kurz a tabulka
   má navíc sloupec s původní částkou v CZK. Faktura bez příspěvku tabulku nemá.
8. **Přepočet do CZK** (EUR a cizí měna) - u českého odběratele kurz ČNB a tabulka
   základů a DPH v CZK; u zahraničního odběratele pouze česká DPH v CZK, pokud na
   dokladu vzniká.
9. **QR platbu** vpravo dole (CZK SPAYD nebo EUR SEPA EPC).
10. **Patičku** - text z Nastavení dodavatele (volitelný). Nad patičkou se tiskne
    **Zápis v obchodním rejstříku** z `Firma → Nastavení`. Doklad v angličtině tiskne
    místo něj **Zápis v obchodním rejstříku anglicky**, pokud je vyplněný (například
    „File No. C 12345 maintained by the Regional Court in Pilsen“). Bez anglického znění
    tiskne i anglický doklad české znění. Totéž platí pro web fakturu a účtenku. Export
    ISDOC nese vždy české znění.
11. **Druhou stranu s výkazem víceprací** (volitelně). Má-li faktura výkaz, je
    položka „Výkaz víceprací“ v tabulce položek podtržený odkaz, který přeskočí
    přímo na stránku s výkazem. Při ceníku práce se na této straně zobrazí detailní
    časový rozpis a cenová rekapitulace; viditelnost hodin, sazby a částek respektuje
    nastavení zobrazení výkazu.

   Výchozí sloupce a kompaktní rozvržení výkazu práce nastavíte interně v `Firma → Nastavení`,
   klientsky v `Firma → Nastavení firmy → Branding`. Výkaz vystavené faktury si zachová
   původní podobu i po přegenerování PDF. Nové nastavení se použije u konceptů bez vlastní
   výjimky; podrobnosti uvádí [§ 15.9.6](15_Faktura_editor.md#1596-vykaz-vicepraci).

> [!TIP]
> **Branding hlavičky.** Má-li dodavatel v Nastavení zapnutý branding, PDF přebere jeho
> logo a akcentovou barvu (čára pod hlavičkou, nadpisy, hlavička tabulky položek,
> světlá podbarvení). Když je logo malé nebo neobsahuje název firmy, zapněte
> **Zobrazit i název firmy vedle loga**. Sémantické barvy zůstávají vždy stejné
> (dobropis červená, storno šedá).

**Úsporná černobílá faktura.** Pro tisk na černobílé tiskárně zapněte v `Firma → Branding`
volbu **Úsporná černobílá faktura (nestandardní vzhled)**. PDF faktury i výkazu víceprací pak nemá žádné
barevné ani tmavé plochy (hlavička tabulky položek, řádky **Celkem** a **K úhradě**, bloky
dodavatele a odběratele, platební panel, poznámky, přepočet do CZK ani podbarvené sudé
řádky). Text je černý, oddělení dělají tenké čáry, odběratele a platební panel ohraničuje
rámeček a důležité údaje zvýrazňuje tučné písmo a velikost. Dobropis a storno poznáte podle
názvu dokladu v hlavičce („Opravný daňový doklad“, „Storno (interní)“), ne podle barvy.
Volba nahrazuje akcentovou barvu brandingu a platí i při vypnutém brandingu. Vlastní logo
se tiskne tak, jak je nahrané (barevné logo zůstane barevné).

- Ve výchozím stavu je volba vypnutá a PDF vypadá jako dosud.
- Projeví se na konceptech a na PDF vytvořených po zapnutí. Už vygenerovaná PDF vystavených
  dokladů (a jejich historie, [§ 16.10.13](#161013-historie-pdf)) se nemění.

### 16.10.5 Přepočet do CZK (faktury v cizí měně)

Pokud je faktura v jiné měně než CZK a odběratel je z ČR, PDF obsahuje navíc:

- drobný řádek v hlavním sumáři: „Kurz ČNB: 24,360 CZK / 1 EUR (2026-05-03)“,
- samostatnou tabulku **Přepočet do CZK** pod sumářem se světle šedým podbarvením,
  kde je rozpis základů a DPH po sazbách v CZK a celkové součty.

U odběratele mimo ČR se informativní kurz ani celkový přepočet do CZK netiskne.
Pokud takový doklad obsahuje českou DPH, PDF zachová pouze částku české DPH v CZK.
U reverse charge, osvobozeného plnění, vývozu a OSS se netiskne ani tato částka.
Interní kurz a kompletní korunová rekapitulace zůstávají uložené pro účetnictví,
DPH a exporty.

Kurz se ukládá na fakturu při prvním uložení a nemění se ani po vystavení, ani po
editaci položek (pokud se nezmění datum vystavení nebo měna). Nemá-li faktura
zafixovaný kurz, MyÚčto ho doplní automaticky při příštím otevření detailu nebo PDF
(uložený kurz, ČNB, poslední známý). Detail viz
[§ 15.9.4](15_Faktura_editor.md#1594-sumar-vpravo).

### 16.10.6 PDF/A-3b (archivní formát)

Všechna generovaná PDF (faktury, přijaté faktury, výkazy práce, Kniha DPH, Kniha
jízd) jsou ve formátu **PDF/A-3b** (ISO 19005-3), standardu pro dlouhodobou
archivaci. Dokument je soběstačný a vykreslí se stejně na každém zařízení i
tiskárně, dnes i za 20 let.

- **Vložené fonty** - písmo je součástí souboru, takže text jde vyhledávat a
  kopírovat a nikde nedojde k záměně fontu.
- **Barevný profil** - dokument nese profil **sRGB**. Logo nebo obrázek v jiném
  barevném prostoru (CMYK) se automaticky převede na sRGB, aby archiv zůstal
  konzistentní (PDF/A nepovoluje míchání barevných prostorů).
- **ISDOC příloha** - strukturovaná data faktury jsou vložená přímo v PDF jako
  příloha, viz [§ 20.7.2](20_Exporty.md#20725-isdoc-v-priloze-pdf).
- **Elektronický podpis** - podpis PAdES archivní konformitu zachová.

Výstup je validován referenčním ISO validátorem **veraPDF** (ISO 19005-3, varianta
3b). Procházejí všechny varianty: faktury i přijaté faktury, s logem (RGB i CMYK)
i bez, podepsané i nepodepsané.

### 16.10.7 QR platba

![QR platba na PDF](img/10_qr_platba.webp)

Pro **CZK** se generuje **SPAYD** (Short Payment Descriptor, český národní
standard). Přečte ho aplikace banky (KB, FIO, Air Bank, Raiffeisen, Revolut, Wise…).
Pro **EUR** a další měny než CZK se generuje **SEPA EPC** QR (European Payments
Council), který funguje pro všechny EUR účty v EU.

QR obsahuje:

- číslo účtu nebo IBAN,
- částku v měně faktury,
- variabilní symbol (jen CZK SPAYD; SEPA EPC ho používá jen v poznámce),
- měnu,
- zprávu pro příjemce „Faktura <číslo dokladu>“, u dokladu v angličtině „Invoice <číslo dokladu>“,
- datum splatnosti (volitelné pole `DT`, jen CZK SPAYD).

Volba **Vystavené doklady: zahrnout datum splatnosti** (`Firma → Nastavení`, záložka
**Fakturace**, část **Datum splatnosti v QR platbě**) určuje, zda se do nově generovaného SPAYD kódu vloží skutečné datum
splatnosti dokladu. Ve výchozím stavu je vypnutá. Nastavení platí stejně pro QR
v PDF, e-mailu, upomínce a veřejném náhledu. Formát SEPA EPC datum splatnosti
nepodporuje, takže u jiných měn nemá přepínač vliv.

Změna volby zneplatní uložené PDF nezaplacených CZK dokladů s QR, aby se při
příštím otevření vygenerovalo podle nové volby. Předchozí vystavená verze zůstává
dohledatelná v **Historii PDF**.

> [!WARNING]
> QR se vygeneruje jen tehdy, když bankovní účet projde **kontrolou mod-11**
> (CZ účty) nebo **kontrolním součtem IBAN** (EUR). U neplatného účtu se QR
> v PDF nezobrazí, zbytek faktury je v pořádku.

**CZK a SEPA QR u konceptů.** CZK SPAYD vyžaduje variabilní symbol jako povinné
pole, takže koncepty bez VS nemají QR. SEPA EPC VS jako identifikátor nepoužívá
(jen volitelný text v poznámce), takže EUR a SEPA koncepty mají QR i bez VS. To je
užitečné pro náhled klientovi před vystavením.

**Faktura s pozastávkou.** QR platba (PDF, e-mail, upomínka i web faktura) zní jen na
částku splatnou teď: na neuhrazenou část **K úhradě nyní** se splatností faktury. Pozastávka
se k ní přidá až ode dne své splatnosti. Když je část nyní uhrazená a pozastávka ještě není
splatná nebo nemá datum (do dokončení díla), QR se netiskne. Po uhrazení části nyní a
nastání splatnosti zní QR na pozastávku s jejím datem splatnosti.

**Kdy QR chybí záměrně.** QR platba se tiskne jen u způsobu úhrady **Bankovní
převod** a jen na nezaplacenou zbývající částku. Zaplacená faktura ani platební
(splátkový) kalendář QR nedostanou: kalendář rozpisuje víc plateb a QR na celou
částku by vyzýval k úhradě všech splátek najednou.

### 16.10.8 Odesílání e-mailem

**Příjemci.** Přednost mají aktivní kontakty klienta pro účel **Doklady**
s rozlišením Komu, Kopie a Skrytá kopie. Hlavní e-mail klienta se použije,
pokud pro daný účel nejsou kontakty. Při chybějícím příjemci Komu jej aplikace
doplní jen tehdy, když tato adresa už není mezi Kopie nebo Skrytá kopie. Fakturační
e-maily zakázky se použijí podle jejího režimu: automaticky, přidáním nebo
nahrazením příjemců. V okně odeslání můžete výsledný seznam upravit. Předmět
a tělo se berou ze šablony nového dokladu podle **jazyka uloženého na faktuře**, viz [96. Nastavení](96_Nastaveni.md). Předmět
i název přiloženého PDF lze předepsat pro konkrétního klienta, viz
[§ 18.4.1](18_Klienti.md#1841-predmet-e-mailu-a-nazev-prilozeneho-pdf). Po odeslání
se stav faktury změní na Odesláno a v activity logu je záznam s adresami příjemců.

**Hromadné odeslání.** Ze [Seznamu faktur](14_Faktury.md) vyberete víc faktur a
kliknete na **Odeslat klientovi (N)**. Vzniká N samostatných e-mailů, jeden e-mail
s víc fakturami poslat nelze.

**Odesílatel a Reply-To.** Pro každého dodavatele lze nastavit:

- **From: jméno** - co se zobrazí jako odesílatel (např. „Vzorová firma s.r.o.“),
- **Reply-To** - kam má klient odpovědět (např. `fakturace@vzorova-firma.cz`, což
  nemusí být technická adresa, ze které jde SMTP).

Nastavuje se v `Systém → Firmy → [vaše firma] → Editovat`.

### 16.10.9 Přílohy e-mailu

V detailu faktury (i u konceptu) je sekce **Přílohy e-mailu**, kam lze nahrát další
soubory, které se přibalí k PDF faktury při odeslání klientovi. Typicky smlouva,
cenová nabídka, fotodokumentace, předávací protokol.

- **Přidání** - přetažením myší nebo tlačítkem **Přidat přílohu** (lze vybrat víc souborů).
- **Limity** - 10 MiB na soubor, 20 MiB celkem na fakturu.
- **Povolené formáty** - PDF, MS Office (DOC/DOCX, XLS/XLSX, PPT/PPTX),
  OpenDocument (ODT/ODS/ODP), TXT/CSV, obrázky (JPG/PNG/GIF/WEBP/HEIC/HEIF), ZIP.
  Kontroluje se skutečný obsah souboru, ne jen přípona.
- **Odeslání** - přílohy se přibalí při akci **Odeslat klientovi** i u **Test odeslání**.
- **Smazání** - křížek u řádku odstraní soubor i z disku.

> [!WARNING]
> Přílohy se **nepřibalují k upomínkám** ani k e-mailu schválení výkazu. Jdou jen
> s běžným odesláním faktury, proformy nebo dobropisu. K internímu stornu nelze
> přílohy přidat (interní typ se klientovi neposílá).

Přílohy přežijí editaci faktury i přečíslování. Smazání faktury (jen u konceptů)
přílohy odstraní spolu s ní. Klient si přílohy stáhne i z web faktury.

### 16.10.10 Elektronický podpis e-mailu (S/MIME)

Odchozí e-maily lze volitelně podepisovat certifikátem S/MIME. Nastavuje se v
`Systém → Certifikáty a elektronické podpisy` pro každého dodavatele a každý typ e-mailového
výstupu. Podpis se aplikuje až na sestavený e-mail včetně příloh a příjemce ho
ověří v běžném e-mailovém klientovi. Detail nastavení je v
[kapitole 99. Elektronické podpisy](99_Elektronicke_podpisy.md).

### 16.10.11 Web faktura (trvalý veřejný odkaz)

Každá vystavená faktura (i proforma či dobropis) může mít trvalý veřejný odkaz ve
tvaru `https://vase-domena/invoice/{token}`. Klient si na něm fakturu bez
přihlášení prohlédne a stáhne PDF. Obdoba „web faktury“ z Fakturoidu.

- **Vytvoření** - první kliknutí na **Web faktura** odkaz vytvoří, další otevření
  vrací tentýž odkaz.
- **Publikovat** zaznamená výslovnou publikaci jednou za fakturu a vyvolá
  událost `invoice.published` pro nastavené [webhooky](96_Nastaveni.md#961614-odchozi-webhooky).
  Otevření dialogu, odeslání e-mailu a výměna odkazu tento záznam nevytvářejí.
- **E-mail klientovi** - odkaz se vkládá do e-mailu při akci **Odeslat klientovi**
  (tlačítko „Zobrazit fakturu online“ a textový odkaz).
- **Zobrazeno klientem** - první anonymní návštěva se zapíše a v detailu faktury
  se ukáže štítek **Zobrazeno klientem**. Datum posledního zobrazení je v okně Web
  faktura a v historii akcí, včetně stažení PDF. Náhled přihlášeného uživatele
  indikaci neovlivní.
- **Vygenerovat nový odkaz** - revokace: stávající adresa okamžitě přestane platit
  a nový odkaz se posílá i v dalších e-mailech.

Veřejná stránka zobrazuje jen to, co je na PDF faktury: dodavatele, odběratele,
položky, součty s rozpadem DPH, platební údaje s QR kódem a poznámky z dokladu.
Klient si stáhne i přílohy e-mailu nahrané k faktuře. Stav úhrady se ukazuje živě
(Uhrazeno, Částečně uhrazeno, Po splatnosti). Koncepty veřejný odkaz nemají.

Je-li u dodavatele zapnuté **Umožnit stažení ISDOC na web faktuře**, nabídne stránka také
samostatné stažení souboru ISDOC. Volba je nezávislá na vložení ISDOC přílohy do
PDF: změna nastavení vložení do PDF nemění dostupnost samostatného souboru a
naopak. Veřejné stažení je dostupné jen pro vystavený, nestornovaný doklad;
koncepty a stornované faktury ho nenabízejí. U faktury v cizí měně je ISDOC
dostupný, pokud má faktura platný směnný kurz.

Odkaz obsahuje 48znakový náhodný token, nelze ho uhodnout ani odvodit.

### 16.10.12 Vypnutí web faktury na instalaci

Odkaz vede na adresu `app.url`. Běží-li server jen v domácí nebo firemní síti či
za VPN, klient ho z e-mailu neotevře. Provozovatel proto může web fakturu pro
celou instalaci vypnout v `cfg.local.php` (nebo `cfg.php`):

```php
return [
    'invoices' => [
        'public_links' => false,
    ],
];
```

Pokud už soubor obsahuje jiné volby, doplňte klíč do existujícího pole `invoices`.
Alternativou je proměnná prostředí `MYINVOICE_INVOICE_PUBLIC_LINKS=0`. Chybějící
volba znamená zapnuto. Po změně znovu načtěte aplikaci (v Dockeru kontejner znovu
vytvořte, aby se nová konfigurace načetla).

S vypnutou web fakturou:

- e-mail s fakturou neobsahuje tlačítko **Zobrazit fakturu online** ani textový
  odkaz, PDF zůstává v příloze,
- v detailu faktury se nenabízí tlačítko **Web faktura**,
- dřív rozeslané odkazy přestanou fungovat (stránka hlásí neplatný odkaz) a znovu
  fungují po opětovném zapnutí; tokeny se vypnutím nemažou.

Nastavení platí pro všechny firmy v instalaci.

### 16.10.13 Historie PDF

V detailu faktury je sekce **Historie PDF**, seznam všech archivovaných verzí PDF,
které faktura kdy měla:

| Stav v seznamu | Co znamená |
|---|---|
| **Odesláno** (zelený štítek) | PDF v této verzi bylo skutečně odesláno klientovi e-mailem. Nikdy se nemaže, je to důkaz, co klient dostal. |
| **Vystavení** | PDF z okamžiku, kdy se koncept povýšil na vystavenou fakturu (změna variabilního symbolu nebo snapshotů). |
| **Úprava faktury** | PDF z doby před tím, než někdo fakturu editoval (typicky admin úprava). |
| **Změna výkazu** | Výkaz víceprací se změnil, původní PDF s druhou stranou výkazu se odložilo. |
| **Změna bank. údajů** | V bankovních účtech firmy se změnil bankovní účet, PDF konceptů (bez snapshotu) se zneplatnila. |

Každý řádek má tlačítka **Zobrazit** (otevře novou záložku) a **Stáhnout**. U
odeslaných verzí vidíte navíc, kam to šlo (seznam příjemců).

Vystavená faktura má snapshot dodavatele, klienta i banky, takže PDF nemůže být
změněno tichou cestou. Když se faktura opraví admin úpravou, původní verze by se
ztratila; historie PDF zachová obě a u odeslané varianty eviduje, komu konkrétně šla.

Historie PDF se nemaže automaticky. Cron `cron-cleanup.sh` odeslané verze nemaže.
Případnou individuální retenční politiku řešte až po ověřené záloze a nikdy
neodstraňujte doklad o tom, co klient skutečně obdržel.

### 16.10.14 Admin akce nad vystavenou fakturou

Část **Pokročilé** v nabídce **Další akce** skrývá nástroje přístupné jen adminovi,
používané v krajních případech. Výjimkou je editace vystavené faktury: tlačítko
**Upravit vystavenou** stojí přímo v liště akcí a admin ho může svěřit i jiné
interní roli (viz níže).

#### Editace vystavené faktury (force=1)

V krajní nouzi (ve vystavené faktuře je překlep a klient ji ještě nedostal):

1. Na detailu faktury klikněte v liště akcí na **Upravit vystavenou** (hned vedle hlavní akce).
2. Otevře se editor s adresou `?force=1`.
3. Změny se uloží, původní PDF se zneplatní a v activity logu vznikne záznam o
   vynucené úpravě.

> [!WARNING]
> Editace vystavené faktury obecně není doporučená. Změny snapshotů mohou být
> v rozporu s tím, co klient dostal e-mailem. Preferujte **storno + novou fakturu**
> nebo **dobropis**.

Akci má admin a interní role s právem **Upravit vystavenou fakturu** (úroveň
**Zápis**, viz [§ 96.16.4](96_Nastaveni.md#96164-role-a-opravneni)). Výchozí role
účetní ho nemá. Stejné právo platí pro úpravu a smazání výkazu práce vystavené
faktury. Doklad v uzavřeném účetním období upraví i s tímto právem jen admin a
skladová omezení níže platí pro všechny. U zaúčtované faktury přeúčtuje změna částek,
DPH nebo položek zápis v deníku, proto k ní role kromě tohoto práva potřebuje i
**Zaúčtovat doklad**. Bez něj úpravu odmítne a dovolí změnit jen neúčetní údaje
(texty, poznámky, splatnost). Přes API lze úpravu vynutit tokenem s výslovně
přidělenou schopností **Úprava vystavených faktur přes API (force)**
([§ 103.9.7.2](103_API.md#103972-uprava-vystavene-faktury-pres-api-token)),
případně tokenem s **Plným zápisem**
([§ 103.9.7.3](103_API.md#103973-plny-zapis-tokenem-systemwrite)). Token
nepřekoná ochranu podaných a uzavřených období; schopnost upravit fakturu
sama neuděluje práva k dalším agendám.

Variabilní symbol je neměnný, úprava ho nezmění. Chcete-li číslo změnit, vystavte
storno nebo dobropis a fakturu znovu pod novým číslem.

Pokud už faktura vydala zboží ze skladu (vznikla k ní výdejka), úprava nesmí změnit
skladové položky: kartu, množství, jednotku ani sklad, a nesmí skladovou položku
přidat ani odebrat. Výdej proběhl při vystavení a úprava ho znovu neprovede, takže
by se sklad rozešel s fakturou. Popis, cenu, DPH a neskladové řádky upravíte i tak.
Změnu zboží opravte dobropisem, případně novou fakturou.

#### Nezaplacené (vrátit ze stavu paid)

Tlačítko **Nezaplacené** je viditelné jen u faktur ve stavu Zaplaceno (jen admin).
Vrátí fakturu zpět do stavu Odesláno (pokud byla odeslaná) nebo Vystaveno, vyčistí
datum úhrady a přepočítá statistiky tržeb. Použití:

- někdo omylem označil fakturu jako zaplacenou,
- přišla vratka a peníze odešly zpět klientovi, takže faktura už není reálně zaplacená.

Pokud má faktura spárovanou bankovní transakci, akce skončí chybou s návodem.
Nejdřív v detailu výpisu klikněte na **Zrušit spárování**, které samo vrátí
transakci i fakturu (faktura do Vystaveno, transakce mezi nespárované). V activity
logu zůstane záznam s původním datem úhrady pro zpětné dohledání.

#### Smazání vystavené faktury (force-delete, admin)

Smazání je třetí možnost v okně **Storno / Dobropis** (otevřete ho akcí
**Storno / dobropis** na detailu vystavené faktury). Volby jsou:

1. **Vystavit dobropis (opravný daňový doklad)** (preferované) - vznikne koncept
   dobropisu se zápornými položkami, klient dostane oficiální opravu.
2. **Pouze interní storno** - interní označení, klient nedostane nic.
3. **Smazat fakturu (admin, force-delete)** (jen admin).

Třetí možnost **nenávratně odstraní účetní doklad** z databáze:

- cachované PDF se z disku smaže,
- archiv odeslaných verzí (historie PDF) se vymaže, soubory i záznamy,
- uživatelské přílohy se vymažou,
- má-li faktura navazující storno nebo dobropis, smažou se zároveň s ní,
- byla-li spárovaná s bankovní transakcí, transakce zůstane, jen ztratí párování
  (najdete ji znovu mezi nespárovanými),
- variabilní symbol se uvolní pro znovupoužití,
- tržby a KPI dashboardu i u klienta a zakázky se přepočítají,
- do activity logu se zapíše stav, částka, měna, smazané navázané doklady a počet
  smazaných souborů.

Pokud faktura ani žádný navázaný doklad nebyly zaúčtovány, admin smazání provede
přímo. Je-li faktura zaúčtovaná a její zápisy by šlo smazat i ručně v
`Účetnictví → Účetní deník` (otevřené období), smazání v jednom kroku smaže tyto zápisy,
u stornované faktury celou storno dvojici, a pak fakturu. V deníku předem nic mazat
nemusíte. V deníku tak po faktuře nic nezůstane a retenční lhůta se na ni
nevztahuje. Smazání zápisů se zapíše do activity logu s důvodem smazání faktury.

Leží-li zápis v **části účetnictví uzamčené k datu** (typicky po podání přiznání
k DPH), zobrazí se před smazáním velké varování: zásah změní DPH a kontrolní
hlášení za už vykázané období a je na odpovědnost účetního. Po zaškrtnutí potvrzení
se zápis i faktura smažou; přehlasovaný zámek je v activity logu.

Když zápis smazat nejde (uzavřené období, řádek pohledávky spárovaný s jiným zápisem
v okruhu otevřených položek nebo rozepsaný na doklady saldokonta), zůstává aktivní
retenční ochrana účetních a daňových záznamů. V běžící retenční lhůtě proto použijte
storno nebo dobropis. Brání-li smazání zápisu okruh párování nebo rozpad saldokonta,
hláška to řekne: okruh zrušte v opisu účtu na záložce **Otevřené položky - párování**
([kap. 55.8.5.1](55_Hlavni_kniha.md)), resp. přiřazení v saldokontu, a fakturu pak
smažte i se zápisem.

Před skutečným smazáním systém ukáže podrobné varování podle stavu (jiné pro
vystavenou, odeslanou, zaplacenou a stornovanou) s doporučenou alternativou
(storno, dobropis, Nezaplacené).

> [!WARNING]
> Smazání vystavené faktury používejte výjimečně. Doklad může být v evidenci u vaší
> účetní a klient ho má v e-mailu; smazání u vás nevymaže to, co mají oni. Výchozí
> řešení je vystavit dobropis, které je účetně správné a nechá auditní stopu.
> Legitimní případ: fakturu jste vystavili omylem (jiný klient, špatná částka) a
> klient ji ještě nedostal. Pokud ji dostal, vystavte dobropis.

#### Zrušit storno

Tlačítko **Zrušit storno** v sekci **Další akce** vrátí interně stornovanou fakturu
nebo zálohu do stavu, ve kterém byla před stornem. Hodí se, když byla faktura
stornovaná omylem a má dál platit se stejným číslem.

- Stornovací doklad se smaže a faktura dostane zpět stav Vystaveno, Odesláno,
  Upomínka nebo Zaplaceno podle evidovaných plateb.
- Zaúčtované storno se z deníku smaže celé (zápis faktury i protizápis). Má-li
  firma zapnuté automatické zaúčtování, faktura se zaúčtuje znovu, jinak ji najdete
  mezi nezaúčtovanými doklady.
- Skladová výdejka, hotovostní úhrada do pokladny a prodej majetku se obnoví stejně
  jako při vystavení faktury.

Storno nejde zrušit, když:

- faktura spadá do uzavřeného účetního období nebo uzamčené části účetnictví
  (například po podaném přiznání k DPH), protože by se vrátila do už uzavřené
  evidence DPH,
- storno je zaúčtované v deníku a zápisy nejde smazat (například je řádek faktury
  nebo storna spárovaný s jiným zápisem v okruhu otevřených položek; okruh mezi
  fakturou a jejím stornem smazání nebrání),
- faktura je zrušená vystaveným dobropisem. Dobropis dostal zákazník, ruší se jeho
  vlastním stornem.

V těchto případech vystavte novou fakturu. Akce se zapíše do activity logu.

### 16.10.15 Změna bankovního účtu po vystavení

Změníte-li bankovní účet v `Peníze → Bankovní účty` (záložka **Měny a účty**), automaticky se zneplatní
PDF všech faktur, které bankovní údaje vykreslují živě (koncepty a faktury bez
snapshotu). Faktury ve stavu Vystaveno a vyšším mají neměnný snapshot banky, jejich
PDF zůstává s původními údaji (správně, klient ji už dostal). V activity logu
uvidíte záznam o změně měny s počtem zneplatněných PDF.

### 16.10.16 Tipy

- Náhled PDF na detailu se po editaci neobnoví automaticky, obnovte stránku (F5).
- **Test odeslání** je nejlepší způsob, jak ověřit SMTP, DKIM a e-mailovou šablonu
  bez rizika, že e-mail půjde klientovi.
- Jeden e-mail s víc fakturami nelze poslat, každá faktura jde v samostatném e-mailu.
- Po odeslání e-mailu nejde PDF stáhnout zpět. Pokud se klient zeptá, je v jeho schránce.

## 16.11 Související kapitoly

- [14. Faktury](14_Faktury.md) - seznam, filtry a hromadné akce
- [15. Editor faktury](15_Faktura_editor.md) - vystavení, položky, cizí měna
- [18. Klienti](18_Klienti.md) - e-maily a kontakty klienta
- [22. Upomínky](22_Upominky.md) - upomínání po splatnosti
- [29. Banka](29_Banka.md) - párování plateb
- [52. Účetní deník](52_Ucetni_denik.md) - zaúčtované doklady
