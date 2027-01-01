# 96. Nastavení

> Návod k nastavení aplikace a firmy: číselníky, uživatelé a role, vlastní profil, e-mailové šablony a odesílací
> profily, uložené filtry, automatické účtování, kategorie, branding, vlastní domény a profil firmy. Pro
> administrátory a každého, kdo si chce přizpůsobit práci v aplikaci.

## 96.1 Kdy to potřebujete

V části **Fakturace** najdete obecná nastavení, **Číslování faktur**, **Číselník řad** a podle oprávnění i **E-mailové šablony**. V úzkém okně vyberte požadovanou část přímo ze seznamu pod nadpisem.

Na záložce **Schvalování dokladů** lze připravit a vyzkoušet [Flow dokladů](127_Flow_dokladu.md) včetně pravidel, zástupů, kontroly nákupu a úhrad.

<!-- cols: 36 38 26 -->
| Kdy | Co udělat | Postup |
|---|---|---|
| Potřebujete zahraniční sazbu DPH, jednotku nebo upravit klasifikaci DPH | Upravit číselník | [§ 96.3](#963-krok-za-krokem-ciselniky) |
| Přichází nový kolega nebo externí účetní | Založit uživatele a přidělit roli a firmy | [§ 96.4](#964-krok-za-krokem-uzivatele-role-a-pristup-k-firmam) |
| Technickou správu zajišťuje někdo, kdo nesmí vidět klientská data | Založit Správce instance a vymezit technický rozsah | [§ 96.4.1](#9641-spravce-instance) |
| Chcete si změnit heslo, zapnout 2FA nebo passkey | Upravit Můj profil | [§ 96.5](#965-krok-za-krokem-muj-profil) |
| Chcete změnit text e-mailů pro aktuální firmu | Upravit její e-mailovou šablonu | [§ 96.6](#966-krok-za-krokem-e-mailove-sablony) |
| Posíláte e-maily z jiné adresy nebo přes jiný server | Nastavit odesílací profil | [§ 96.7](#967-krok-za-krokem-odesilaci-e-mailove-profily) |
| Klientský správce chce nastavit firemní podpis PDF nebo e-mailů | Přidělit zápis do nastavení firmy a založit firemní podpisový profil | [§ 96.16.4](#96164-role-a-opravneni), [99. Elektronické podpisy](99_Elektronicke_podpisy.md) |
| E-mail nedorazil klientovi | Zkontrolovat Odeslané e-maily a SMTP log | [§ 96.14](#9614-krok-za-krokem-diagnostika-odeslanych-e-mailu-a-activity-log) |
| Často používáte stejný filtr seznamu | Uložit filtr a nastavit sloupce | [§ 96.8](#968-krok-za-krokem-ulozene-filtry-a-zobrazeni-tabulek) |
| Chcete, aby se faktury účtovaly samy | Zapnout automatické účtování | [§ 96.9](#969-krok-za-krokem-automaticke-uctovani) |
| Chcete upozornit externí systém na změnu faktury | Nastavit odchozí webhook | [§ 96.16.14](#961614-odchozi-webhooky) |
| Potřebujete členit náklady a tržby | Spravovat kategorie | [§ 96.10](#9610-krok-za-krokem-kategorie-nakladu-a-trzeb) |
| Vystavujete pod více značkami | Zapnout brandingové profily | [§ 96.11](#9611-krok-za-krokem-brandingove-profily) |
| Klienti mají chodit na vlastní doménu | Zapnout vlastní doménu | [§ 96.12](#9612-krok-za-krokem-vlastni-domeny-klientskeho-rozhrani) |
| Převádíte firmu z jiného programu | Stáhnout a nahrát profil firmy | [§ 96.13](#9613-krok-za-krokem-profil-firmy) |

## 96.2 Než začnete

Podmenu **Systém** v hlavním menu obsahuje sekce pro konfiguraci aplikace. Co v něm vidíte, závisí na roli:

- **Přehled firem** (jen s přístupem k více firmám), **Sazby a číselníky**, **Daňové konstanty**,
- **Firmy**, viz [95. Více dodavatelů](95_Multi_supplier.md),
- **Uživatelé**, **Role a oprávnění**, **E-maily a certifikáty**, **Log**, **Plánované úlohy**, **Aktualizace** (administrátor),
- **Kompletní export dat**, **Stažení záloh**, **Diagnostika**, **Podpora** a další.

V nabídce **Prodej** i **Nákup** najdete pod **Import a export** záložky **Import faktur**, **Otevřené položky** a **Export faktur** podle svých oprávnění. Bez práva k importu vede položka **Export** přímo na [export faktur](20_Exporty.md).

Nastavení konkrétní firmy je v sekci **Firma**: **Nastavení**, **Externí integrace**, **AI nastavení**, **Branding**,
**Kategorie**, **Dimenze**, **API tokeny**, **MCP server** a **Chybějící doklady**.

Správa opakovaně používaných fakturačních položek je kvůli návaznosti na vystavování dokladů v menu `Prodej → Ceník`.

Globální administraci spravuje superadministrátor. Provozní nastavení firmy lze delegovat jednotlivými oprávněními; viz [§ 96.4](#964-krok-za-krokem-uzivatele-role-a-pristup-k-firmam).

V **Nastavení / Účetní rámec** lze zvolit **Nevýdělečné organizace (vyhláška 504)**. Zadejte první den existujícího účetního období a použijte **Uložit účetní rámec samostatně**. Změna vyžaduje příslušné oprávnění a v dotčeném intervalu nesmějí být zaúčtované zápisy. Přímo zde lze rámec 504 zapnout jen firmě bez účetní historie, tedy bez jediného zápisu v deníku a s prázdnou nebo nedotčenou výchozí osnovou. Nedotčená osnova podle vyhlášky 500 (žádný vlastní ani upravený účet a žádné použití v dokladech, předkontacích ani nastavení) se při uložení nahradí osnovou podle vyhlášky 504. Za použití se počítají i účty zadané u zdroje nebo jeho položek rozpočtu v [průběžném čerpání](117_Granty_a_ucelove_dary.md#1176-prubezne-cerpani) včetně zrušeného zdroje a jeho přiřazené výnosy, náklady a ruční částky, i odebrané. Firmě, která už účtuje, aplikace změnu odmítne a nabídne odkaz na **Převod účetního rámce**. Platnost změn je vidět v historii rámce.

U rozpoznané právní formy spolku, nadace, ústavu nebo SVJ se zobrazí doporučení rámce 504. Tlačítko **Zvolit doporučený rámec** pouze připraví výběr. Nic neukládá a nenahrazuje datum účinnosti ani samostatné potvrzení změny. Právní forma sama nepotvrzuje veřejnou prospěšnost ani osvobození příjmů. Existující účetnictví se převádí řízeně na hranici období přes **Převod účetního rámce**. Pro SVJ tato stránka místo formuláře vysvětlí, že se převádějí doložené počáteční stavy jednotek, a nabídne odkaz na Počáteční stavy SVJ. Nová firma, u které rejstřík uvede právní formu spolku, nadace, ústavu nebo SVJ, dostane rámec 504 i osnovu podle vyhlášky 504 rovnou při založení.

> [!NOTE]
> Účetní rámec 504 je určen pro produkční účetnictví nevýdělečných organizací. Dostupnost výpočtu, finalizace a podání DPPO závisí na období, doložených podkladech a podporované verzi formuláře; podrobnosti jsou v [Daň z příjmů](43_Dan_z_prijmu.md).


Přepnutí rámce nepřevádí upravený ani používaný účtový rozvrh podle vyhlášky 500. Rozvrh podle vyhlášky 504 vznikne, když je rozvrh prázdný nebo je to nedotčená výchozí šablona.

## 96.3 Krok za krokem: číselníky

Otevřete `Systém → Sazby a číselníky`. Stránka sdružuje systémové číselníky v záložkách **Sazby DPH**, **Klasifikace DPH**,
**Sazby států OSS**, **Státní svátky**, **Země** a **Jednotky**. Sazby DPH, země a měrné jednotky jsou společné pro celou
instalaci; přidávat, měnit a mazat je může pouze superadministrátor. Firemní kategorie nákladů a tržeb se spravují
samostatně podle oprávnění k nastavení firmy (viz [§ 96.10](#9610-krok-za-krokem-kategorie-nakladu-a-trzeb)).
**Daňové konstanty** jsou samostatný bod menu hned pod Sazbami a číselníky ([Daňové konstanty](100_Danove_konstanty.md)).

![Číselníky - Měny](img/15_ciselniky_meny.webp)

**Přidat sazbu DPH (například zahraniční pro OSS):**

1. Na záložce **Sazby DPH** přidejte novou sazbu.
2. Vyplňte **Kód** (například `SK-23`), **Sazbu**, **Stát**, popisky CS / EN a případně **Default**, **Reverse charge**, **Platnost od**.
3. U zahraniční sazby přepište pole **Stát**, které formulář předvyplňuje na `CZ`.
4. Uložte.

**Jak poznáte, že je hotovo:** V editoru faktury se zahraniční sazba nabídne na řádku označeném jako OSS; běžný tuzemský
řádek dál používá domácí sazby.

> [!WARNING]
> Pole Stát formulář předvyplňuje na `CZ`. U zahraniční sazby ho musíte přepsat. Sazba pojmenovaná `PL-23`, která
> má ve sloupci Stát `CZ`, je pro aplikaci česká sazba 23 %, a takovou ČR nezná. Import zahraničních dokladů se v takovém
> případě zastaví a v reportu řekne, u které sazby a na jaký stát zemi opravit. Je to záměrná pojistka: kdyby se
> sazba se špatnou zemí použila, skončila by cizí daň v českém přiznání k DPH. Zemi zkontrolujte dřív, než spustíte
> import nebo hromadnou úpravu OSS.

**Přidat jednotku:** na záložce **Jednotky** zadejte **Kód** (`h`, `ks`, `den`, `měs.`), popisky CS / EN, **Default** a **Pořadí**.
U zboží, které se prodává jen po celých kusech, nastavte **Desetinná místa množství** na `0`. Faktura ani ruční skladový
doklad pak 1,5 ks nepřijmou (podrobnosti viz [§ 96.16.1](#96161-ciselniky-podrobnosti)).

**Upravit klasifikaci DPH nebo státní svátky:** viz [§ 96.16.2](#96162-klasifikace-dph) a [§ 96.16.3](#96163-statni-svatky).

**Sazby států OSS:** kontrolní číselník pro ověřování OSS dokladů. Změní-li členský stát sazbu, kterou systémový
číselník ještě nemá, zkraťte platnost systémové sazby ke dni před účinností (**Zkrátit**) a založte vedle ní vlastní
s novým procentem. Dokud to neuděláte, bude aplikace u dokladů s novou sazbou hlásit, že sazba v číselníku k datu
plnění není (podrobnosti viz [§ 96.16.1](#96161-ciselniky-podrobnosti)).

## 96.4 Krok za krokem: uživatelé, role a přístup k firmám

Stránka `Systém → Uživatelé` je jen pro superadmina.

![Uživatelé](img/15_users.webp)

**Založit uživatele:**

1. Klikněte na **Nový uživatel**.
2. Vyplňte **Jméno**, **E-mail** (slouží jako login), **Roli** a **Jazyk** (`cs` / `en`).
3. **Heslo** (nejméně 12 znaků) můžete u nového uživatele nechat prázdné: uživateli pak přijde e-mailem jednorázový odkaz a heslo si nastaví sám. U existujícího uživatele ponechte prázdné, pokud heslo neměníte, nebo klikněte na **Poslat odkaz na nastavení hesla**.
4. Ponechte zapnuté **Aktivní** (vypnutý uživatel se nemůže přihlásit).
5. Uložte.

**Resetovat MFA:** když uživatel ztratí telefon nebo přístupový klíč, otevřete jeho úpravu a v části **Dvoufázové ověření** klikněte na **Resetovat MFA**. Uvedete důvod a reset potvrdíte vlastním dvoufázovým ověřením. Podrobnosti v [§ 101.11.2.4](101_Bezpecnost.md#1011124-obnova-pristupu).

**Přiřadit firmy:** v editaci uživatele vyhledejte firmu podle názvu, IČO nebo ID a přidejte ji. Každý uživatel kromě
superadmina má přístup pouze k firmám, které mu superadmin výslovně přidá. U přiřazené firmy ponechte **Výchozí roli**,
nebo vyberte jinou aktivní roli stejného typu.
Správce instance používá oddělené technické přiřazení popsané níže; běžné firemní oprávnění tím nezískává.

**Odebrat uživatele:** aktivního uživatele nejdřív **deaktivujte**. U neaktivního se pak zobrazí **Smazat**. Smazání je
trvalé a aplikace ho odmítne, pokud jsou na uživatele navázaná firemní, účetní nebo auditní data. V takovém případě účet
ponechte deaktivovaný.

**Aktivní relace:** superadmin otevře přehled všech přihlášení přes `Systém → Uživatelé → Aktivní relace`.
Podrobnosti a odvolání relace popisuje [§ 101.9.1](101_Bezpecnost.md#10191-aktivni-relace).

**Licence:** záložka `Systém → Uživatelé → Licence` ukazuje, jak aplikace počítá uživatele do licence. Uvidíte počet
uživatelů, kteří zabírají licenční místo, počet uživatelů jen pro čtení (místo nezabírají), počet mzdových uživatelů
a aktivních zaměstnanců. Přehled jen zobrazuje stav a nic nemění. Pravidla počítání popisuje
[§ 104.10.3](104_Licence_a_aktivace.md#104103-zkusebni-obdobi-a-stavy-licence). Hostovaná účetní kancelář má
v konfiguraci nastaveno `'accounting_office' => true` (nebo `MYINVOICE_ACCOUNTING_OFFICE=true`). Záložka pak uživatele
s licenčním místem rozdělí na **uživatele jedné firmy** (přiřazené právě k jedné firmě) a **pracovníky kanceláře**
(přiřazené k více firmám nebo bez přiřazené firmy) a u obou skupin vypíše jméno, e-mail, roli a počet firem. Stejný
přehled vrací veřejné API `GET /api/v1/license-usage` a nástroj MCP `license_usage`, obojí jen pro superadmina.

**Místa za API tokeny** ukazují, kolik míst se skutečně přičítá k uživatelským účtům.
Podrobný seznam uvádí i počet jednotlivých tokenů. V účetní kanceláři patří tokeny
s omezením na konkrétní firmu k uživatelům jedné firmy a tokeny bez omezení na firmu
k pracovníkům kanceláře. Připojení MCP další místo nezabírá.

**Role a oprávnění:** `Systém → Role a oprávnění`. Superadmin může vytvořit interní roli typu **staff** nebo externí
roli typu **client** a pro každou nastavit oprávnění po modulech a významných akcích (viz [§ 96.16.4](#96164-role-a-opravneni)).

**Jak poznáte, že je hotovo:** Uživatel se přihlásí a vidí jen firmy a agendy, které mu role dovoluje. Změna role,
její deaktivace nebo odebrání firmy se projeví bez nového přihlášení a také u existujících API tokenů.

> [!WARNING]
> Aplikace brání odebrání nebo deaktivaci posledního aktivního superadmina.

### 96.4.1 Správce instance

**Správce instance** zajišťuje technický provoz bez přístupu k firemním agendám. Aktivní účet zabírá uživatelské
licenční místo, mzdové místo nečerpá. Přihlašuje se běžným účtem, může používat vlastní MFA a po přihlášení otevře samostatnou
**Správu instance** mimo běžné pracovní panely a firemní menu aplikace. Horní lišta vypadá stejně jako v aplikaci, menu
ale obsahuje jen **Přehled** a **Profil** a chybí v ní přepínač firem. Téma, jazyk a odhlášení jsou v uživatelském menu
vpravo nahoře, na mobilu ve vysouvacím menu.

Superadmin otevírá stejnou správu tlačítkem **Správa instance** na stránce **Systém → Diagnostika** jako běžnou stránku
v pracovním panelu. Přímý odkaz na technickou plochu ho přesměruje do této integrované správy. Na spravované instalaci se
o provoz stará provozovatel: Správa instance tam není dostupná a tlačítko se nezobrazí.

**Založení a rozsah:**

1. Superadmin otevře `Systém → Uživatelé`, založí účet a vybere roli **Správce instance**.
2. Běžné firemní role se tomuto účtu nepřiřazují. Technický rozsah může zůstat prázdný, obsahovat vybrané firmy
   nebo výslovně všechny firmy včetně budoucích.
3. U přidělených firem správce vidí jen technické ID, název a omezený technický stav. Přidělení neotevře účetnictví,
   doklady, kontakty, banku, mzdy ani přílohy.

| Oblast | Dostupný rozsah |
|---|---|
| Stav instance | Verze aplikace, PHP a databáze, dostupnost potřebných rozšíření a technický stav úložiště |
| SMTP | Výběr cíle schváleného superadminem a zadání nového hesla |
| Test pošty | Neutrální zpráva na adresu předem schválenou superadminem |
| Přidělené firmy | Název, technické ID a informace o použití společného nebo vlastního poštovního transportu |
| Technický audit | Vlastní technické operace v aktuálně povoleném rozsahu, bez tajemství a obsahu dokladů |
| Vlastní účet | Profil, heslo, MFA a vlastní relace |

**Nastavení SMTP:** Superadmin ve Správě instance nejprve přidá schválený cíl: název, server, port, TLS režim,
uživatelské jméno, odesílatele a testovacího příjemce. Cíl se neupravuje; pro jinou adresu nebo identitu vzniká nový.
Používaný cíl nelze smazat. Správce instance pak zvolí povolený cíl a zadá heslo. Při přechodu na jiný cíl musí zadat
nové heslo; aplikace na jiný server nepřenese dříve uložené tajemství. U stejného cíle může ponechat heslo beze změny.
Uložené heslo se nikdy nezobrazuje.
Superadmin může akcí **Použít konfiguraci instance** odstranit aktivní přepis i jeho uložené heslo a vrátit
společné odesílání k původní konfiguraci. Schválené cíle přitom zůstanou uložené. Správce instance tuto akci nemá.

Test má pevný neutrální obsah, neposílá doklad, firemní šablonu, podpis ani kopii do IMAP archivu. Příjemce se při
testu nezadává. Opakování testu omezuje časový limit. Test společného transportu u přidělené firmy neověřuje její
vlastní SMTP profil; firma s vlastním profilem takový test nenabízí. Nastavení vybraného společného transportu
platí také pro běžné odesílání, které používá globální transport. Vlastní firemní transporty se spravují odděleně.
Je-li transport řízen prostředím nebo spravovaným hostingem, technický správce jej nemůže přepsat.

Správce instance nemůže spravovat uživatele, rozšiřovat svůj rozsah, obnovovat cizí hesla nebo MFA, vytvářet API
tokeny, připojovat MCP, stahovat či obnovovat zálohy ani číst původní provozní logy. Stejná omezení platí pro přímé
odkazy a API. Změny a testy zůstávají v auditu bez hodnot hesel. Odebrání technického přiřazení platí i pro otevřenou
relaci. Převod běžného uživatele na tuto roli odebere jeho dřívější firemní přístupy a zneplatní přístupové relace
a tokeny; osobní MFA faktory zůstávají zachované.

## 96.5 Krok za krokem: Můj profil

Otevřete pravý horní roh, klikněte na jméno a zvolte **Můj profil**. Je to stejná obrazovka jako
[§ 8.6 Změna profilu a hesla](08_Prihlaseni.md#86-krok-za-krokem-zmena-profilu-a-hesla).

Můžete si změnit:

- **Jméno a jazyk**,
- **Heslo** (vyžaduje původní heslo),
- **TOTP**: zobrazit stav a aktivovat pomocí QR kódu a ověřovacího kódu,
- **Passkeys**: přidat, pojmenovat, přejmenovat a odvolat vlastní přístupové klíče,
- **Zámek aplikace**: převzít interval správce (**Použít nastavení správce**), nebo nastavit vlastní přísnější interval nečinnosti (1 až 1440 minut).

V uživatelském menu je také akce **Zamknout** (ruční zamknutí je dostupné vždy).

**Jak poznáte, že je hotovo:** Změna se uloží a při dalším přihlášení platí nové údaje.

> [!WARNING]
> Přidání nebo odvolání passkey vyžaduje čerstvý passkey nebo TOTP step-up; první passkey účtu bez silného faktoru
> vyžádá aktuální heslo. Odvolání passkey zneplatní ostatní session účtu. Při povinném MFA nelze odebrat poslední
> povolený silný faktor.

Správce nastavuje výchozí serverový zámek a současně horní limit osobní volby v `cfg.php`:

```php
'session' => [
    'lock_after_minutes' => 15, // kladná hodnota zámek zapne; výchozí je 0
],
```

Stejné nastavení lze předat přes `MYINVOICE_SESSION_LOCK_AFTER_MINUTES`. Automatický zámek je ve výchozím stavu vypnutý
(`0`). Při této hodnotě jej může uživatel dobrovolně zapnout v profilu v rozsahu 1 až 1440 minut. Kladná hodnota správce
platí pro uživatele, kteří zvolili **Použít nastavení správce**, a je nepřekročitelným maximem; vlastní interval proto
může být jen stejný nebo kratší. Podrobnosti jsou v [101. Bezpečnost](101_Bezpecnost.md).

## 96.6 Krok za krokem: e-mailové šablony

Firemní šablonu může upravit správce s právem zápisu do nastavení firmy. V klientském portálu ji může upravit klient-admin s úrovní **Zápis** u **Nastavení firmy**.

1. Otevřete `Firma → Nastavení → Fakturace → E-mailové šablony`. V klientském portálu otevřete `Nastavení firmy → E-mailové šablony`.
2. Zkontrolujte název firmy v horní části stránky. Seznam ukazuje každou podporovanou šablonu v češtině i angličtině a zdroj právě používaného obsahu.
3. U vybraného typu zprávy a jazyka klikněte na **Upravit**. Editor předvyplní obsah, který firma skutečně dědí. Rozbalte **Proměnné** pro seznam dostupných proměnných a jejich popis; **Náhled** zobrazí výsledek na syntetických datech.
4. Upravte předmět, HTML tělo a textové tělo a klikněte na **Uložit**. Uloží se samostatná firemní kopie všech tří částí. Tlačítkem **Používat společnou šablonu** se firemní úprava odstraní a znovu se použije zděděný obsah.

Při odesílání se nejprve hledá firemní, potom společná a nakonec výchozí šablona v požadovaném jazyce. Teprve pokud v tomto jazyce není dostupná žádná z nich, stejné pořadí se použije pro češtinu. Firemní úprava jednoho jazyka se tak nepoužije místo dostupné šablony v jiném požadovaném jazyce.

**Jak poznáte, že je hotovo:** U řádku je jako zdroj uvedena firemní šablona a další zpráva daného typu pro tuto firmu použije uložený obsah.

> [!TIP]
> Firemní úprava se týká jen zvolené firmy, typu zprávy a jazyka. Návrat ke společné šabloně nemaže úpravy jiných firem.

Společné šablony spravuje superadmin v `Systém → E-maily a certifikáty` na záložce **E-mail šablony**. Změna společné šablony se projeví u firem, které ji dědí. Přehled typů a dostupných proměnných je v [§ 96.16.5](#96165-e-mailove-sablony-seznam-a-placeholdery); vzhled e-mailů řídí branding ([§ 96.11](#9611-krok-za-krokem-brandingove-profily)).

## 96.7 Krok za krokem: odesílací e-mailové profily

Profil definuje identitu, pod kterou aplikace posílá odchozí e-maily aktuálního dodavatele.

1. Otevřete `Systém → E-maily a certifikáty` a záložku **Odesílací profily**.
2. Přidejte profil a vyplňte povinná pole (označená hvězdičkou): **From e-mail** a **From jméno**.
3. Podle potřeby zapněte **Konfigurovat Reply-To**, **Konfigurovat DKIM** (doména i selector), vyberte **S/MIME profil**, **Transport** a **Ukládat kopii do IMAP složky odeslané pošty**.
4. Klikněte na **Test**. Test pošle krátký e-mail na e-mail přihlášeného uživatele, případně na e-mail dodavatele nebo globální adresu odesílatele z konfigurace. Ve formuláři použije aktuálně vyplněné hodnoty bez uložení do databáze.
5. Uložte profil a zapněte přepínače **Výchozí profil** a **Aktivní**.

**Jak poznáte, že je hotovo:** Test hlásí, že transport e-mail přijal (včetně poslední odpovědi serveru), a případně i to, že se
kopie uložila do zadané IMAP složky.

Povinná pole jsou ve formuláři označená hvězdičkou. Před uložením i před odesláním testu aplikace zkontroluje aktuálně
zobrazené povinné položky (Reply-To, DKIM, SMTP autentizace a IMAP podle zapnutých voleb) a bez jejich vyplnění akci
nespustí. Podrobnosti viz [§ 96.16.6](#96166-odesilaci-profily-podrobnosti).

### 96.7.1 Připojení schránky Microsoft 365 přes IMAP

Postup platí pro příjem bankovních avíz, PDF faktur a výpisů i pro ukládání kopií odeslaných e-mailů. MyÚčto se k Exchange Online přihlašuje jako aplikace pomocí OAuth 2.0 (`client_credentials`). Příjem může běžet z cronu bez přihlášeného uživatele. Odesílací transport se nastavuje samostatně.

Potřebujete existující běžnou nebo sdílenou schránku Exchange Online, správce s právem udělit souhlas v Microsoft Entra a správce s příslušnými právy v Exchange Online PowerShellu. Ze serveru MyÚčta musí být dostupné `login.microsoftonline.com:443` přes HTTPS a `outlook.office365.com:993` přes IMAP s TLS. Adresu IMAP serveru, port a ověření certifikátu nastaví MyÚčto automaticky. [Vytvoření sdílené schránky v Microsoft 365](https://learn.microsoft.com/en-us/microsoft-365/admin/email/create-a-shared-mailbox)

#### 96.7.1.1 Registrace aplikace v Microsoft Entra

1. V [Centru pro správu Microsoft Entra](https://entra.microsoft.com/) přepněte do adresáře, ve kterém je cílová schránka. Otevřete **Entra ID → App registrations → New registration**.
2. Zadejte název, například `myÚčto IMAP`. V **Supported account types** zvolte **Accounts in this organizational directory only (Single tenant)**. **Redirect URI** ponechte prázdné a klikněte na **Register**.
3. V **Overview** nové registrace si zkopírujte **Directory (tenant) ID** a **Application (client) ID**.
4. V registraci otevřete **API permissions → Add a permission → APIs my organization uses → Office 365 Exchange Online**. Na obrazovce **Request API permissions** klikněte na **Application permissions**, zaškrtněte **IMAP.AccessAsApp** a potvrďte **Add permissions**.
5. Správce tenantu klikne na **Grant admin consent for …** a potvrdí souhlas. U řádku **Office 365 Exchange Online / IMAP.AccessAsApp** zkontrolujte typ **Application** a stav **Granted for …** pro správný tenant.
6. Otevřete **Certificates & secrets → Client secrets → New client secret**. Zvolte popis a platnost, klikněte na **Add** a hned si bezpečně uložte obsah sloupce **Value**. Entra jej po opuštění stránky už nezobrazí. Do MyÚčta se zadává **Value**. **Secret ID** je identifikátor položky v Entra.
7. V **Entra ID → Enterprise applications → All applications** vyhledejte aplikaci podle stejného **Application ID**. Otevřete ji a z jejího **Overview** zkopírujte **Object ID**. Tuto hodnotu použijete v PowerShellu. Stránka **App registrations → Overview** má vlastní **Object ID**, které patří objektu registrace.

| Hodnota | Kde ji vzít | Kam ji zadat |
|---|---|---|
| **Directory (tenant) ID** | **App registrations → Overview** | **Tenant ID** v MyÚčtu |
| **Application (client) ID** | **App registrations → Overview** | **Client ID** v MyÚčtu a `-AppId` v Exchange |
| **Client Secret** | **App registrations → Certificates & secrets → Client secrets**, sloupec **Value** | **Client Secret** v MyÚčtu |
| **Object ID podnikové aplikace** | **Enterprise applications → Overview** | `-ObjectId` v `New-ServicePrincipal` |
| **Primární SMTP adresa schránky** | `PrimarySmtpAddress` v Exchange Online | **Adresa schránky** v MyÚčtu a `$mailbox` v příkazech níže |

[Registrace aplikace v Entra](https://learn.microsoft.com/en-us/entra/identity-platform/quickstart-register-app) · [Vytvoření Client Secret](https://learn.microsoft.com/en-us/entra/identity-platform/how-to-add-credentials#add-a-client-secret) · [Aplikační oprávnění pro IMAP](https://learn.microsoft.com/en-us/exchange/client-developer/legacy-protocols/how-to-authenticate-an-imap-pop-smtp-application-by-using-oauth#add-the-pop-imap-or-smtp-permissions-to-your-microsoft-entra-application)

#### 96.7.1.2 Registrace v Exchange Online a přístup ke schránce

Microsoft pro registraci podnikové aplikace v Exchange a přidělení přístupu této identitě používá **Exchange Online PowerShell**. Na počítači správce otevřete nové okno PowerShellu. Pokud modul chybí, nainstalujte ho příkazem `Install-Module ExchangeOnlineManagement -Scope CurrentUser`. V následujících blocích nahraďte příklady vlastními hodnotami a pokračujte ve stejném okně.

```powershell
$admin = 'spravce@example.com'
$mailbox = 'doklady@example.com'
$appId = '<Application (client) ID>'
$enterpriseObjectId = '<Object ID z Enterprise applications>'

Import-Module ExchangeOnlineManagement
Connect-ExchangeOnline -UserPrincipalName $admin
Get-ConnectionInformation | Format-Table UserPrincipalName, TenantID, State
Get-EXOMailbox -Identity $mailbox -ErrorAction Stop |
    Format-List PrimarySmtpAddress, RecipientTypeDetails
Get-CASMailbox -Identity $mailbox -ErrorAction Stop |
    Format-List ImapEnabled
```

Přihlaste se účtem správce. `TenantID` musí odpovídat **Directory (tenant) ID** z Entra. Hledejte `RecipientTypeDetails` **UserMailbox** nebo **SharedMailbox** a ve zbytku návodu používejte vrácenou `PrimarySmtpAddress`. Jestliže Exchange schránku nenajde, ověřte tenant, adresu a dokončení vytvoření schránky. U běžné schránky ověřte přiřazení licence zahrnující Exchange Online. Sdílená schránka má vlastní licenční podmínky podle velikosti a použitých funkcí. [Podmínky sdílených schránek](https://learn.microsoft.com/en-us/microsoft-365/admin/email/about-shared-mailboxes?view=o365-worldwide)

Pokud `ImapEnabled` vrátí `False` a pravidla organizace použití IMAP dovolují, povolte ho pro tuto schránku a hodnotu znovu ověřte. [Povolení protokolů u schránky](https://learn.microsoft.com/en-us/troubleshoot/exchange/user-and-shared-mailboxes/pop3-imap-owa-activesync-office-365)

```powershell
Set-CASMailbox -Identity $mailbox -ImapEnabled $true -ErrorAction Stop
Get-CASMailbox -Identity $mailbox -ErrorAction Stop | Format-List ImapEnabled
```

Vyhledejte registraci podle `AppId`. Pro stejnou podnikovou aplikaci ji v Exchange zakládejte pouze jednou.

```powershell
$sp = @(Get-ServicePrincipal -ErrorAction Stop | Where-Object AppId -eq $appId)
if ($sp.Count -eq 0) {
    New-ServicePrincipal -AppId $appId -ObjectId $enterpriseObjectId -DisplayName 'myÚčto IMAP' -ErrorAction Stop
    $sp = @(Get-ServicePrincipal -ErrorAction Stop | Where-Object AppId -eq $appId)
}
$sp | Format-List DisplayName, AppId, ObjectId, Identity
```

Pokračujte, až příkaz vrátí právě jeden záznam a jeho `AppId` i `ObjectId` souhlasí s hodnotami z Entra. Při nesouladu správce nejdřív prověří existující registraci a její použití. [Registrace aplikační identity v Exchange](https://learn.microsoft.com/en-us/exchange/client-developer/legacy-protocols/how-to-authenticate-an-imap-pop-smtp-application-by-using-oauth#register-service-principals-in-exchange)

Přístup přidělte jen schránce, kterou má MyÚčto používat. Pro parametr `-User` použijte `Identity` z právě ověřeného záznamu Exchange. Nejprve zkontrolujte existující oprávnění.

```powershell
if ($sp.Count -ne 1 -or $sp[0].ObjectId -ne $enterpriseObjectId -or -not $sp[0].Identity) {
    throw 'Ověřte registraci podnikové aplikace v Exchange.'
}
$exoIdentity = $sp[0].Identity
Get-MailboxPermission -Identity $mailbox -User $exoIdentity -ErrorAction Stop |
    Format-Table User, AccessRights, Deny, IsInherited
```

Pokud pro tuto identitu chybí přímé povolení **FullAccess**, přidejte ho a znovu spusťte kontrolu výše. Očekávaný řádek obsahuje `FullAccess`, `Deny = False` a `IsInherited = False`. Pokud vidíte pro tuto identitu zákaz přístupu, správce musí nejprve prověřit jeho původ.

```powershell
Add-MailboxPermission -Identity $mailbox -User $exoIdentity -AccessRights FullAccess -ErrorAction Stop
```

Pro další schválenou schránku zopakujte kontrolu schránky, IMAP a přidělení přístupu s její adresou v `$mailbox`. Při dokončení se odhlaste příkazem `Disconnect-ExchangeOnline -Confirm:$false`. [Připojení k Exchange Online PowerShellu](https://learn.microsoft.com/en-us/powershell/exchange/connect-to-exchange-online-powershell?view=exchange-ps) · [Kontrola oprávnění schránky](https://learn.microsoft.com/en-us/powershell/module/exchange/get-mailboxpermission)

#### 96.7.1.3 Příchozí pošta v MyÚčtu

1. Přepněte do správné firmy. Otevřete **Peníze → Bankovní účty → Bankovní avíza a PDF z e-mailu**. Rozbalte nastavení a v části **Vaše nastavení pro načítání bankovních avíz a PDF z e-mailů** klikněte na **Nový IMAP účet** nebo upravte stávající účet.
2. Zadejte **Název** a v poli **Přihlášení k IMAP** vyberte **Microsoft 365 (OAuth 2.0)**. Vyplňte **Tenant ID**, **Client ID**, **Client Secret** a **Adresu schránky** podle tabulky výše. U sdílené schránky použijte přímo její adresu.
3. Klikněte na **Procházet** a vyberte složku, kam zprávy chodí, například `INBOX`. Podle potřeby nastavte **Načítat bankovní avíza**, **Načítat PDF faktury z příloh** a **Načítat PDF výpisy z příloh**. Pro [ověření autenticity e-mailů](30_Bankovni_ucty.md#30119-overeni-autenticity-e-mailu-dkimdmarc) vyplňte skutečné **Důvěryhodný authserv-id** ze zprávy přijaté do schránky. Pro první test bez automatického importu vypněte **Povolit zpracování bankovních avíz z tohoto účtu**.
4. Klikněte na **Uložit IMAP účet** a v seznamu u uloženého účtu klikněte na **Test**. Hláška „IMAP připojení je funkční“ potvrzuje přihlášení a načtení seznamu složek. **Test** ani **Procházet** neimportují zprávy ani nemění jejich stav.
5. Až chcete začít zpracovávat zprávy, zapněte **Povolit zpracování bankovních avíz z tohoto účtu**, nastavte **Zpracovat od data** a případné akce po zpracování. U avíz nastavte mapování na bankovní účet. Pro ověření importu použijte zprávu s vhodným testovacím obsahem a klikněte na **Spustit scan**. Scan a cron podle nastavení zakládají záznamy v MyÚčtu a mohou měnit stav zpráv ve schránce. Pro pravidelné načítání ověřte, že je naplánovaný cron.

[Mapování a první scan](30_Bankovni_ucty.md#307-krok-za-krokem-nacitani-bankovnich-aviz-z-e-mailu) · [Nastavení cronu](30_Bankovni_ucty.md#301117-cron-pro-e-mailova-aviza)

#### 96.7.1.4 Kopie odeslané pošty v MyÚčtu

1. Jako superadmin otevřete **Systém → E-maily a certifikáty → Odesílací profily**. Uživatel s právem **Odesílací profily firmy** se zápisem najde firemní profily v **Firma → Nastavení firmy**. Zkontrolujte vybranou firmu a otevřete správný profil.
2. Zapněte **Ukládat kopii do IMAP složky odeslané pošty**. V poli **Přihlášení k IMAP** vyberte **Microsoft 365 (OAuth 2.0)** a vyplňte **Tenant ID**, **Client ID**, **Client Secret** a **Adresu schránky**.
3. Klikněte na **Procházet** a z nabídky serveru vyberte **Složku odeslané pošty**. Použijte skutečný název složky v této schránce. **Procházet** pouze načítá seznam složek.
4. Klikněte na **Otestovat zápis**. Test uloží do vybrané složky zprávu s předmětem `MyInvoice IMAP append test` přímo přes IMAP. Po kontrole ji můžete smazat. Tlačítko **Test** celého profilu naopak odešle testovací e-mail zvoleným transportem.
5. Uložte profil a ověřte, že jej firma používá pro zprávy, které chcete archivovat. Pro živé ověření celého profilu zkontrolujte doručení testovacího e-mailu i uložení kopie v cílové složce.

#### 96.7.1.5 Diagnostika připojení

Začněte tlačítkem **Procházet** nebo **Test** u příchozího účtu. Pro ověření archivace použijte **Otestovat zápis**. Při chybě opište kód z hranatých závorek.

Při ověřování rozsahu oprávnění můžete v novém testovacím formuláři zkusit **Procházet** také proti druhé schránce ve stejném tenantu, u níž je IMAP povolený a aplikace nemá **FullAccess**. Exchange má přihlášení odmítnout. Testovací konfiguraci poté zavřete.

| Chyba nebo kód | Co zkontrolovat |
|---|---|
| `ManagementObjectNotFoundException` v PowerShellu | Zkontrolujte `TenantID`, primární SMTP adresu a dostupnost schránky přes `Get-EXOMailbox`. Pokud byla právě vytvořena nebo licencována, počkejte, až ji Exchange vrátí v obou kontrolních příkazech. |
| `imap_configuration_invalid`, případně chyba povinného pole | Zkontrolujte režim, obě ID, hodnotu Client Secret a primární adresu schránky. Po změně ID nebo adresy zadejte secret znovu. |
| `oauth_credentials_rejected` | Entra odmítla přihlašovací údaje aplikace. Porovnejte Tenant ID a Client ID s registrací. Zkontrolujte platnost a použijte **Value** z **Client secrets**. |
| `oauth_secret_unreadable` | MyÚčto nedokázalo načíst uložený secret. Správce instalace ověří šifrovací klíč, zejména po obnově instance. Podle potřeby zadejte secret znovu. |
| `oauth_token_failed`, `oauth_endpoint_unreachable`, `oauth_rate_limited` | Podle kódu ověřte registraci a souhlas správce, dostupnost `login.microsoftonline.com:443` ze serveru MyÚčta nebo test zopakujte s odstupem po omezení četnosti. |
| `imap_connection_failed`, `imap_tls_failed`, `imap_timeout` | Ze serveru MyÚčta ověřte DNS, odchozí spojení na `outlook.office365.com:993`, firewall a důvěryhodnost certifikátu. |
| `imap_auth_rejected` | MyÚčto získalo token a Exchange odmítl přihlášení ke schránce. Zkontrolujte souhlas pro **IMAP.AccessAsApp**, správné **Object ID** z **Enterprise applications**, `ImapEnabled = True`, primární adresu schránky a přímé **FullAccess** s `Deny = False` pro registrovanou aplikační identitu. Po čerstvé změně oprávnění zopakujte test s odstupem. Samotný kód přesnou příčinu odmítnutí neurčuje. |
| `imap_list_failed`, `imap_folder_failed` | Přihlášení proběhlo. Ověřte, že složka existuje v cílové schránce a že používáte cestu vrácenou serverem. |
| `imap_read_failed`, `imap_write_failed`, `imap_update_failed` | Přihlášení proběhlo. Podle operace zkontrolujte zdrojovou či cílovou složku, možnost zápisu, volnou kapacitu schránky nebo cílovou složku pro přesun. |

U odmítnutí Exchange může správce při vlastní diagnostice narazit i na odpověď `User is authenticated but not connected`. V MyÚčtu spadá pod `imap_auth_rejected` a platí stejné kontroly. Po chybě `imap_list_failed` při testu zápisu nejdřív zkontrolujte cílovou složku. Test ukládá zprávu před načtením seznamu složek.

Správce instalace najde v provozním logu aplikace událost `imap_oauth_failure`. Výchozí jméno denního souboru je `log/app-RRRR-MM-DD.log` v datovém adresáři instance. Při vlastní konfiguraci se řiďte hodnotou `logging.path`. Pro dohledání použijte čas, `supplier_id` (firma), `connection_id` (IMAP účet nebo odesílací profil, u nového formuláře může chybět), `purpose` (`incoming` pro příjem, `sent` pro archivaci), `operation`, `stage`, `code` a případný `oauth_http_status`. Úspěšný ruční test nebo načtení složek zaznamenává `imap_oauth_probe_succeeded` s `folder_count` na úrovni `info`. Stav automatického příjmu najdete v **Systém → Plánované úlohy** u `cron-bank-email-notices`. Při předání diagnostiky stačí tyto údaje a text chyby z MyÚčta. Client Secret, token ani obsah příkazu `AUTHENTICATE XOAUTH2` nesdílejte.

#### 96.7.1.6 Výměna Client Secret

Před vypršením vytvořte nový secret ve stejné registraci v **Certificates & secrets → Client secrets → New client secret**. Zadejte jeho **Value** do každého příchozího účtu a odesílacího profilu, který používá tuto aplikaci. Nastavení uložte a ověřte **Test** u příchozích účtů a **Otestovat zápis** u odesílacích profilů. Starý secret odstraňte v Entra, až projdou všechny dotčené konfigurace. V MyÚčtu se uložený secret zobrazuje jen jako informace o uložení. Při běžné úpravě formuláře jej zachováte prázdným polem. Při změně tenantu, aplikace nebo schránky jej zadejte znovu.

## 96.8 Krok za krokem: uložené filtry a zobrazení tabulek

Na seznamech dokladů (Vydané i Přijaté faktury, Klienti, Sklad - položky i doklady, Pokladna, Deník, Hlavní kniha,
Majetek) si každý uživatel může uložit vlastní kombinace filtrů a nastavit si, jak má tabulka vypadat. Obojí se ukládá
na uživatele, nezávisle na kolezích.

V horní liště nad tabulkou (vedle vyhledávání a filtrů stránky) jsou tři ovládací prvky: **Uložené filtry**
(rozbalovací nabídka s ikonou záložky), **Sloupce** (rozbalovací nabídka se seznamem sloupců) a **Hustota**
(přepínač komfortního a kompaktního zobrazení řádků).

**Uložit filtr:**

1. Nastavte na stránce filtry (fulltext, hodnoty filtrů, případně řazení).
2. Klikněte na **Uložené filtry**.
3. Zadejte **Název filtru**, případně zaškrtněte **Výchozí** a klikněte na **Uložit**. Tlačítko je neaktivní, pokud stránka nemá nastavený žádný filtr nebo pokud není vyplněný název.

**Použít filtr:** v nabídce **Uložené filtry** klikněte na název filtru. Přepíše aktuální filtry a řazení stránky. U aktivního
filtru (jeho uložené hodnoty přesně odpovídají tomu, co má stránka nastavené) se název zobrazí i jako štítek na
tlačítku. Když si oblíbenou kombinaci jen mírně doladíte, uložte změnu volbou **Aktualizovat tímto nastavením**
(zobrazí se jen u právě aktivního filtru).

U každého uloženého filtru jsou tři ikony: hvězdička (nastaví nebo zruší filtr jako **výchozí** pro danou stránku),
tužka (přejmenuje filtr) a koš (smaže filtr s potvrzením).

**Sloupce a hustota:**

1. Klikněte na **Sloupce** a zaškrtněte sloupce, které chcete vidět. Povinné sloupce (typicky číslo dokladu, částka, akce) jsou zašedlé.
2. Na stránkách s připravenými sestavami je lze přepnout v horní části nabídky (**Jednoduché**, **Výchozí**, **Kompletní**). Na ostatních stránkách vrátí tlačítko **Obnovit výchozí** sloupce do výchozího stavu.
3. Přepínačem **Hustota** zvolte **Komfortní** (výchozí), nebo **Kompaktní** (víc řádků na obrazovku, menší odstupy).
4. Řazení změníte kliknutím na hlavičku sloupce (cykluje vzestupně, sestupně, výchozí). Pořadí sloupců lze měnit přetažením záhlaví.

**Jak poznáte, že je hotovo:** Při příštím otevření stránky (i z jiného počítače) se obnoví vaše sloupce, hustota a řazení;
výchozí filtr se nastaví sám.

Všechny tři volby (sloupce, hustota, řazení) se ukládají **automaticky**, není potřeba nic potvrzovat. Detaily viz
[§ 96.16.7](#96167-ulozene-filtry-a-predvolby-podrobnosti).

> [!TIP]
> Uložené filtry se hodí pro opakující se pohledy, například „nezaplacené faktury po splatnosti" nebo „doklady
> k zaúčtování za tento měsíc". Místo ručního nastavování filtrů pokaždé znovu si pohled uložte jednou a příště jen
> klikněte na jeho název (nebo si ho nastavte jako výchozí).

Výchozí pracovní zobrazení a vzhled formuláře nebo detailu nastavíte v **Profil → Zobrazení → Vzhled a práce s doklady**. Na stejnou stránku se dostanete přes volbu **Předvolby zobrazení** v nabídce **Zobrazení**. Změny se ukládají do účtu po jednotlivých agendách. Tlačítko **Obnovit vzhled dokladů** vrátí pracovní zobrazení a vzhled na výchozí hodnoty a ponechá nastavení sloupců.

### 96.8.1 Pokročilé podmínky a souhrny dokladů

Pokročilé filtry jsou v seznamech vydaných a přijatých faktur, pokladních a interních dokladů, bankovních pohybů a v účetním deníku.
Běžné filtry v horní liště můžete používat současně.

1. V liště filtrů najděte **Pokročilé filtry**. Ve sbalené liště nejdřív otevřete **Filtry**. Pokročilou podmínku lze otevřít také ikonou filtru u záhlaví sloupce. Vyberte sloupec, operátor a hodnotu.
   Pro výběr více hodnot zvolte **je jedna z hodnot** a načtěte nabídku. U dlouhé nabídky nejdřív napište začátek hledané hodnoty.
   Stav, druh dokladu, způsob úhrady a další pole s pevným výčtem vybíráte z názvů, které znáte ze seznamu.
2. Přidejte další podmínky a zvolte, jestli se mají splnit všechny (**A**), nebo alespoň jedna (**NEBO**).
   Přepínač **Porovnat s jiným sloupcem** umožní například vybrat doklady se splatností pozdější než datum vystavení.
3. Klikněte na **Použít filtr**. Podmínky vidíte nad tabulkou a můžete je postupně odebrat. U buňky s ikonou
   filtru otevřete nabídku **Filtrovat na tuto hodnotu** nebo **Vyloučit tuto hodnotu**. Filtr z buňky musí platit navíc k podmínkám ze skládače.
4. **Souhrny** pod tabulkou ukážou počet, součet, průměr, minimum a maximum za celý filtrovaný výsledek
   včetně dalších stránek. Při zaškrtnutí řádků uvidíte také souhrn výběru. Částky se zobrazují po měnách.
   V deníku se pokročilá podmínka částky a souhrny počítají ze součtu MD každého zápisu. Při omezení na rozsah
   účtů ukazuje sloupec **Částka** v tabulce část zápisu připadající na zvolené účty.

Nabídka sloupců obsahuje i údaje, které v tabulce právě nemáte zobrazené. Nejčastější použití:

<!-- cols: 45 55 -->
| Co hledáte | Podmínka |
|---|---|
| Doklady zaúčtované na určitý účet | **Účet MD** nebo **Účet Dal**, operátor **začíná na** a číslo účtu. Hodnota 518 najde i analytické účty, **rovná se** jen přesně zadaný účet. |
| Doklady, které se na účet neúčtovaly | **Účet MD** nebo **Účet Dal** a operátor **nezačíná na**. Výsledek obsahuje i nezaúčtované doklady. |
| Nezaúčtované doklady | **Účet MD** a operátor **je prázdné** |
| Doklady bez dimenze | **Dimenze** a operátor **je prázdné** |
| Doklady bez střediska, které mají jinou dimenzi | **Dimenze**, operátor **neobsahuje** a název typu s dvojtečkou, například „Středisko:“ |
| Jen příjmy nebo jen výdaje v bance | **Příjem / výdej** a operátor **rovná se** |
| Pohyby podle protiúčtu v bance | U příjmu **Účet Dal**, u výdeje **Účet MD** |

Účet MD, účet Dal a dimenze jsou ve všech uvedených seznamech. Účty vycházejí z platného zaúčtování dokladu, stornované zápisy
se nepočítají. V účetním deníku se hledá v řádcích každého zápisu. Doklad s více účty nebo dimenzemi vyhoví, když podmínku splní
kterákoliv z nich. Účty se nabízejí v podvojném účetnictví a dimenze firmám, které je mají zapnuté. Obojí vyžaduje právo číst účetnictví.

Často používanou kombinaci si uložte přes **Uložené filtry**.

**Filtr firmy** slouží k výběru dimenze, například střediska. Platí v podporovaných seznamech právě otevřené firmy
a uloží se pro uživatele v tomto prohlížeči. V interních dokladech a deníku vychází z dimenzí řádků účetního zápisu.

## 96.9 Krok za krokem: automatické účtování

V sekci **Daňové nastavení** (jen u firem v režimu podvojné účetnictví; u daňové evidence se doklady neúčtují a blok se
vůbec nezobrazí) jsou dva přepínače. Nová právnická osoba je má od založení zapnuté, stejně jako firma po dokončení průvodce aktivací účetnictví:

<!-- cols: 40 60 -->
| Přepínač | Co dělá |
|---|---|
| **Automaticky účtovat vydané faktury** | Po vystavení faktury ji aplikace rovnou zaúčtuje do deníku, stejným mechanismem jako ruční tlačítko Zaúčtovat ([Faktura PDF](16_Faktura_PDF.md#16103-zauctovani-do-deniku)). |
| **Automaticky účtovat přijaté faktury** | Po přechodu přijaté faktury na stav Přijatá ji aplikace rovnou zaúčtuje ([§ 23.11.18](23_Prijate_faktury.md#231118-zauctovani-do-deniku-a-tlacitko-zauctovat)). Na další přechody stavu (uhrazená, stornovaná…) auto-post nereaguje. |

Přepínače jsou totéž nastavení jako řádky **Vystavené faktury** a **Přijaté faktury** v boxu **Automatika účtování**
([§ 96.16.8](#96168-automaticke-uctovani-podrobnosti)): zaškrtnutý přepínač nastaví řádek na **automaticky**, odškrtnutý
na **návrh** (řádek nastavený na **vypnuto** odškrtnutí ponechá). Změna řádku nebo presetu v boxu se naopak promítne
do přepínače, který tak vždy ukazuje, zda se faktury opravdu účtují samy.

Pod přepínači je pole **Účet závazku pro účtenky / paragony**. Zadáte-li závazkový účet třídy 3 z účtové osnovy
firmy (typicky **325** Ostatní závazky), zaúčtují se přijaté doklady druhu **Účtenka / paragon** na tento účet místo
závazku z předkontace (321). Ručně zvolená předkontace s jiným závazkem má přednost. Prázdné pole znamená závazek
z předkontace. Aplikace odmítne účet, který v osnově není nebo není závazkový (například 311 nebo 518).

Vedle něj je pole **Účet závazku pro zahraniční dodavatele**. Zadáte-li závazkový účet třídy 3
(například analytiku **321.300**), zaúčtují se přijaté doklady dodavatelů z jiné země, než je země
firmy, na tento účet. Přednost má účet závazku na kartě dodavatele, protiúčet na řádku dokladu
a ručně zvolená předkontace (viz [§ 23.11.6](23_Prijate_faktury.md#23116-polozky-a-druh-vydaje)).
Syntetický účet s více analytikami zadat nejde, vyberte analytiku. Prázdné pole znamená závazek
z předkontace.

Pole **Datum zápisu přijatého dokladu** určuje, ke kterému dni návrh zaúčtování a automatické zaúčtování
zapíše přijatý doklad. Výchozí **DUZP, jinak datum vystavení** je dosavadní chování. Volba **Datum přijetí**
zapisuje ke dni přijetí dokladu. Období DPH se tím nemění: odpočet patří dál do období podle DUZP a data
přijetí jako v evidenci DPH. Když zápis podle data přijetí padne do jiného měsíce než DPH, náhled zaúčtování
na to upozorní. Datum zápisu jde v náhledu před zaúčtováním vždy ručně změnit.

Úhrady přijatých dokladů z pokladny, banky, platby kartou i zápočty vždy vyrovnávají účet, na kterém závazek dokladu
skutečně vznikl. Účtenka zaúčtovaná na 325 se tedy uhradí 325/211 nebo 325/221 a saldo zůstane na jednom účtu.
Úhrada dokladu, který ještě není zaúčtovaný, jde na závazek z kontace úhrady (321), proto účtenku zaúčtujte dřív,
než ji uhradíte. Nastavení platí pro nově zaúčtované doklady, už zaúčtované se nepřeúčtují.

**Postup:**

1. Otevřete `Firma → Nastavení`, záložku **Daně a účetnictví**, sekci **Daňové nastavení (EPO výkazy DPH/KH)**.
2. Zapněte požadované přepínače, případně vyplňte účet závazku pro účtenky a pro zahraniční dodavatele.
3. V boxu **Automatika účtování** zvolte preset (**Vypnuto**, **Jen návrhy**, **Asistovaná**, **Plná automatika**).
4. Případně upravte jednotlivé typy operací na vypnuto / návrh / automaticky, nastavte **Denní limit automatiky (Kč)** a zapněte **Ranní přehled e-mailem**.
5. Uložte nastavení.

**Jak poznáte, že je hotovo:** Nově vystavená nebo přijatá faktura se zaúčtuje sama; nelze-li ji zaúčtovat, zůstane
v návrhu nebo ve frontě **K doúčtování**.

<!-- cols: 26 74 -->
| Preset | Chování |
|---|---|
| **Vypnuto** | Detektory ani pravidla nevytvářejí automatické zápisy. |
| **Jen návrhy** | Vše se zobrazí ke kontrole ve frontě. |
| **Asistovaná** | Automaticky mohou projít jednoznačné spárované platby, vlastní převody a vlastní pojistné; ostatní zůstává návrhem. |
| **Plná automatika** | Deterministické operace mohou po splnění všech guardů účtovat samy; naučené, nejasné a AI položky zůstávají návrhem. |

> [!WARNING]
> Chyba zaúčtování vystavení nebo přijetí nezablokuje. Pokud automatické zaúčtování selže (chybějící kurz, uzavřené
> období…), doklad se přesto normálně vystaví nebo přijme, jen zůstane nezaúčtovaný a zaúčtujete ho ručně (chyba se
> zapíše do activity logu). Auto-post tak nikdy nemůže shodit vystavení faktury nebo příjem dokladu. Bez zapnutí zůstává
> zaúčtování ryze ruční (tlačítko na detailu nebo hromadná akce v seznamu).

Podrobnosti o pořadí pojistek a limitech jsou v [§ 96.16.8](#96168-automaticke-uctovani-podrobnosti).

## 96.10 Krok za krokem: kategorie nákladů a tržeb

Stránka `Firma → Kategorie` obsahuje číselníky platné jen pro aktuální firmu:

<!-- cols: 30 70 -->
| Záložka | Použití |
|---|---|
| **Kategorie nákladů** | Člení přijaté faktury a další náklady. U kategorie se zadává kód, název, pořadí a druh **fixní / variabilní** pro nákladové přehledy. |
| **Kategorie tržeb** | Člení tržby z vydaných faktur. Zadává se kód, název a pořadí. Volitelnou **vlastní číselnou řadu** a její prioritu popisuje [návod k číselným řadám](95_Multi_supplier.md#956-krok-za-krokem-cislovani-faktur). |

1. Otevřete `Firma → Kategorie` a zvolte záložku.
2. Přidejte kategorii, vyplňte kód, název a pořadí (u nákladů druh fixní / variabilní).
3. Uložte.

**Jak poznáte, že je hotovo:** Kategorie se nabízí v dokladech a přehledech.

U každé kategorie stránka ukazuje počet použití. Nepoužitou kategorii lze smazat; použitá se kvůli zachování historie
pouze archivuje a přestane se nabízet pro nové doklady. Archivované kategorie zůstávají v přehledu označené a lze je
znovu upravit. Kód musí být v rámci dané firmy a druhu kategorie jedinečný.

> [!TIP]
> Kategorie nemění účetní předkontaci ani klasifikaci DPH. Slouží k provoznímu členění nákladů a tržeb v dokladech
> a přehledech.

## 96.11 Krok za krokem: brandingové profily

Brandingové profily jsou volitelný modul, který se zapíná na stránce `Firma → Branding`. Dokud je vypnutý, faktury a e-maily
používají původní údaje a branding dodavatele (viz [§ 95.7](95_Multi_supplier.md#957-krok-za-krokem-branding-e-mailu-a-pdf)).

1. Otevřete `Firma → Branding` a v sekci **Brandingové profily** zapněte **Používat brandingové profily**.
2. Vytvořte profil pro obchodní značku: logo, zobrazovaný název, slogan, barvu, kontaktní údaje a patičku e-mailu. Přepínač **Používat vlastní branding v e-mailech a PDF** v profilu řídí zobrazení jeho loga a barev v e-mailech i PDF. Název vedle loga se zapíná zvlášť pro PDF a zvlášť pro e-maily.
3. Profilu můžete přiřadit **e-mailový profil odesílatele** (SMTP účet, adresa odesílatele, Reply-To, podepisování). Není-li vybrán, použije se výchozí e-mailový profil dodavatele.
4. Označte jeden profil jako výchozí (není povinný) a/nebo ho přiřaďte zákazníkovi. Zpět se vrátíte tlačítkem **Nastavit jako výchozí** u **Výchozí identity dodavatele**. Už založené koncepty si ponechají profil, který mají vybraný.
5. Zkontrolujte **Náhled e-mailu** (logo, barva, zobrazovaný název, kontakty, patička; přepínač české a anglické varianty).

**Jak poznáte, že je hotovo:** Nový koncept faktury převezme profil zákazníka a při vystavení se použitá identita uloží do
snapshotu dokladu.

Právní údaje dodavatele (firma, adresa, IČ a DIČ) zůstávají společné a profilem se nemění. Výchozí profil se použije
vždy, když faktura, pravidelná fakturace ani zákazník neurčují jiný profil. Pozdější změna profilu nebo nahrání nového
loga nezmění již vystavené faktury. Původní konfigurace brandingu e-mailů se používá při vypnutém modulu. Obsahové
e-mailové šablony lze upravovat pro každou firmu zvlášť; společné výchozí šablony se spravují odděleně podle [§ 96.6](#966-krok-za-krokem-e-mailove-sablony).

> [!WARNING]
> E-mailový profil, který používá některý brandingový profil, nelze smazat. Chybová zpráva vypíše dotčené profily;
> nejprve jim nastavte jiného odesílatele nebo výchozí profil dodavatele.

## 96.12 Krok za krokem: vlastní domény klientského rozhraní

Funkce je volitelná a ve výchozím stavu vypnutá. Zapíná ji správce serveru v `cfg.php`
(`'domains' => ['enabled' => true]`, případně `MYINVOICE_DOMAINS_ENABLED=1`). Dokud je vypnutá, sekce s doménami
se v Nastavení vůbec nenabízí a instalace se chová jako bez ní.

> [!WARNING]
> Po zapnutí se hostname stává hranicí firmy, a tím i tvrdým filtrem. Jakýkoli host, který není hostname z `app.url`
> ani aktivní doména některé firmy, dostane `421`. To zahrnuje i variantu s `www` a bez `www`, přístup přes IP adresu
> nebo staging jméno. Zapínejte proto až ve chvíli, kdy reverse proxy posílá na aplikaci jen hostnames, o kterých víte.

**Založit a aktivovat doménu:**

1. Otevřete `Firma → Nastavení`, záložku **Údaje firmy** a sekci **Klientské domény**. Sekce se zobrazí uživateli s oprávněním Vlastní domény alespoň pro čtení; založení, ověření, aktivace a deaktivace vyžadují zápis. Domény se spravují pro právě vybranou firmu.
2. Do pole **Hostname** zadejte hostname bez schématu, portu a cesty, například `portal.klient.cz`. Wildcard není podporovaný.
3. V poli **Účel** vyberte **Klientské rozhraní**, **Veřejné odkazy**, nebo **Klientské rozhraní i veřejné odkazy**, případně zaškrtněte **Použít jako primární doménu pro nové odkazy**, a klikněte na **Přidat doménu**.
4. U poskytovatele DNS publikujte TXT záznam, který aplikace zobrazí, například:

```text
_myucto-challenge.portal.klient.cz TXT myucto-verification=<token>
```

5. Nasměrujte A/AAAA nebo CNAME domény na reverse proxy MyÚčta, zachovejte původní hlavičku `Host` a připravte důvěryhodný TLS certifikát.
6. Klikněte na **Ověřit DNS a HTTPS**.
7. Po úspěšném ověření klikněte na **Aktivovat** a aktivaci potvrďte passkey nebo TOTP.

**Jak poznáte, že je hotovo:** Doména má stav **Aktivní** a obsluhuje svůj účel.

Přihlášení z klientské domény vždy vyžaduje nové ověření heslem a případným druhým faktorem nebo passkey.
Existující přihlášení na hlavní adrese aplikace se automaticky nepřebírá. Můžete se tak na klientské doméně
přihlásit jiným účtem a současně zůstat přihlášeni jako správce v hlavním okně.

Stavy domény: **Čeká na ověření** (publikujte DNS TXT, routing a TLS), **Ověřeno** (poslední kontrola prošla, lze
aktivovat), **Aktivní**, **Ověření selhalo** (karta ukáže důvod), **Deaktivováno** (hostname nevydává firemní data).
Rotace challenge zneplatní předchozí TXT hodnotu a vrátí neaktivní doménu do stavu čekání. Aktivní doménu nejdřív
deaktivujte. Deaktivace se projeví okamžitě; pokud nezůstane jiný aktivní alias daného účelu, nové odkazy použijí výchozí
`app.url`. Podrobnosti viz [§ 96.16.9](#96169-vlastni-domeny-podrobnosti). Provozní nastavení proxy, certifikátů a
Turnstile popisuje [§ 3.8 HTTPS přes reverse proxy](03_Instalace_Docker.md#38-krok-za-krokem-https-pres-reverse-proxy).

## 96.13 Krok za krokem: profil firmy

`Firma → Nastavení`, záložka **Daně a účetnictví**, **Profil firmy** uloží do jednoho souboru nastavení, které firma
vybudovala ručně a které převod z jiného programu nezaloží.

**Stáhnout:** klikněte na **Stáhnout profil firmy**. Uloží se soubor JSON.

**Nahrát:**

1. Klikněte na **Nahrát profil firmy** a vyberte soubor.
2. Zkontrolujte náhled po sekcích: co přibude, co se změní a co zůstane, a upozornění (profil z firmy s jiným IČO, účet, který firma v osnově nemá, klient, kterého nezná). Nic se nezapíše, dokud náhled nepotvrdíte.
3. Klikněte na **Nahrát profil**.

**Jak poznáte, že je hotovo:** Nastavení z profilu je ve firmě. Opakované nahrání téhož profilu nic nezmění.

Profil se hodí hlavně při opakovaném převodu firmy z jiného programu: stáhněte ho před smazáním firmy nebo před novým
převodem a po ostrém převodu ho nahrajte zpět. Průvodci převodem ho nabízejí přímo (viz
[§ 106.10.8](106_Prechod_z_Money_S3.md#106108-opakovany-prevod)). Nahrát profil smí jen uživatel, který smí měnit každou
část nastavení, kterou profil obsahuje (nastavení firmy, účetnictví, pravidla banky). Podrobnosti a příkazy pro
příkazovou řádku viz [§ 96.16.10](#961610-profil-firmy-podrobnosti).

## 96.14 Krok za krokem: diagnostika odeslaných e-mailů a Activity log

**Odeslané e-maily:**

1. Otevřete `Systém → E-maily a certifikáty` a záložku **Odeslané e-maily**. Zahrnuje e-maily k fakturám, upomínky, žádosti o schválení, poděkování za úhradu, připomínky pravidelné fakturace a testovací zprávy.
2. Filtrujte podle typu a výsledku **Odesláno / Selhalo**. U záznamu je čas, typ zprávy, související faktura a zákazník, příjemce, uživatel nebo systém, který odeslání spustil, a u chyby její text. Červený souhrn zobrazí jen neúspěšné pokusy.

Záložka je pouze pro čtení: zprávu z ní nelze znovu odeslat ani smazat. Stav **Odesláno** potvrzuje úspěch odesílacího
kroku aplikace, nikoli přečtení nebo doručení do schránky příjemce. Pro technickou diagnostiku SMTP komunikace použijte
záložku **SMTP log analýza** (jen pro admina, [§ 96.16.11](#961611-smtp-log-analyza)).

**Activity log:**

1. Otevřete `Systém → Log`.
2. Filtrujte podle **akce** a **entity**. V tabulce vidíte čas, uživatele, akci, entitu, payload a IP.
3. Použití: audit chyby („Kdo upravil fakturu?“, filtr entity faktura), bezpečnostní audit („Bylo to z očekávané IP?“; neúspěšné pokusy o přihlášení najdete filtrem akce `auth.login_failed`), časová osa výpadku (všechny akce v intervalu).

**Jak poznáte, že je hotovo:** Dohledali jste událost, kdo a kdy co změnil, případně stav doručení e-mailu.

> [!TIP]
> Activity log se nepromazává vůbec. Cron `cron-cleanup.sh` se ho nedotýká a žádné nastavení retence pro něj neexistuje.
> Je to záměr: auditní stopa nad účetními doklady podléhá stejné povinnosti uchovávat jako doklady samotné (§ 31 zákona
> o účetnictví), takže by ji rotace po několika měsících znehodnotila. Přehled retenčních lhůt najdete na stránce
> `Nástroje → Retenční lhůty` (viz [Nástroje](73_Ucetni_nastroje.md#738-krok-za-krokem-retencni-lhuty-a-zadrzeni-skartace)).

## 96.15 Když něco nejde

<!-- cols: 34 32 34 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| Import zahraničního dokladu se zastaví u sazby | Sazba `PL-23` a podobné má ve sloupci Stát `CZ` | Opravte pole Stát u sazby DPH ([§ 96.3](#963-krok-za-krokem-ciselniky)). |
| Hláška „Číselník v databázi není - chybí migrace" | Po aktualizaci se nespustily databázové migrace | Spusťte `php api/bin/migrate.php`. Do té doby se neověřuje žádný stát a import zahraničních dokladů se nerozběhne. |
| Aplikace hlásí, že sazba v číselníku k datu plnění není | Členský stát změnil sazbu, kterou systémový číselník OSS ještě nemá | Zkraťte systémovou sazbu a založte vlastní s novým procentem. |
| Uživatele nejde smazat | Jsou na něj navázaná firemní, účetní nebo auditní data | Ponechte ho deaktivovaný. |
| Chybí volba nové firmy nebo menu Uživatelé | Chybí potřebná role | Viz [§ 96.4](#964-krok-za-krokem-uzivatele-role-a-pristup-k-firmam). |
| Zkušební e-mail po úpravě šablony nedorazil | Chybný odesílací profil nebo transport | Použijte **Test** v odesílacím profilu ([§ 96.7](#967-krok-za-krokem-odesilaci-e-mailove-profily)) a SMTP log. |
| Uložený filtr nejde uložit | Dosažen limit 30 filtrů, nebo duplicitní název | Smažte nepotřebný filtr nebo zvolte jiný název. |
| Automatické zaúčtování selhalo | Chybějící kurz, uzavřené období a podobně | Doklad zůstal nezaúčtovaný; zaúčtujte ho ručně, chyba je v activity logu. |
| E-mailový profil nejde smazat | Používá ho brandingový profil | Změňte profilům odesílatele ([§ 96.11](#9611-krok-za-krokem-brandingove-profily)). |
| Doména zůstává neaktivní | Změnila se challenge, nebo některá kontrola už neprojde | Opravte DNS, routing nebo TLS a ověření a aktivaci proveďte znovu. |
| Hostname vlastní domény vrací chybu | Kolize s výchozí `app.url` | Obnovte původní canonical adresu, kolidující doménu deaktivujte a smažte, nebo nastavte jiný canonical hostname. |
| Nahrání profilu firmy nic nezapsalo | Chyba v některé sekci (nahrání je atomické) | Přečtěte upozornění v náhledu a opravte příčinu. |

## 96.16 Podrobnosti a pravidla

### 96.16.1 Číselníky: podrobnosti

**Měny a bankovní účty.** Měny a bankovní účty aktuálního dodavatele jsou soustředěné na stránce
`Peníze → Bankovní účty` (viz [Bankovní účty](30_Bankovni_ucty.md)). Každý řádek představuje jeden bankovní účet v dané
měně; pokud máte víc účtů pro stejnou měnu, založte více řádků se stejným kódem měny.

<!-- cols: 30 70 -->
| Pole | Význam |
|---|---|
| Kód | ISO 4217: `CZK`, `EUR`, `USD`, `GBP` |
| Označení | „CZK - KB", „EUR - Fio": rozlišení v UI (víc účtů per měna) |
| Symbol | `Kč`, `€`, `$`, `£` |
| Název CS / EN | „Koruna" / „Crown" |
| Počet desetinných míst | Typicky 2 |
| Aktivní | Vypnutou měnu nelze použít pro nové faktury |
| Default pro kód | Pokud máte víc účtů per měna (například 2× CZK), který je výchozí |
| Účet (CZK) | Číslo účtu (například `1000000005`), kód banky (`0100`) a název banky |
| Účet (EUR) | IBAN, BIC a název banky. IBAN se ověří včetně kontrolních číslic, BIC musí mít 8 nebo 11 znaků (například `GIBACZPX`). Mezery se při uložení odstraní a písmena převedou na velká. |

> [!WARNING]
> Po změně bankovního účtu se automaticky invaliduje cache PDF všech faktur, které renderují bankovní údaje živě
> (koncepty a faktury bez snapshotu). Vystavené faktury mají neměnný snapshot banky.

Na stejné stránce je i konfigurace **bankovních e-mailových avíz**: IMAP účty, mapování bankovní účet → IMAP účet →
parser, parser provideri a přehled zpracovaných e-mailů. Detail viz [Banka](29_Banka.md).

**Sazby DPH.**

![Číselníky - DPH](img/15_ciselniky_dph.webp)

<!-- cols: 30 70 -->
| Pole | Význam |
|---|---|
| Kód | `CZ-21`, `CZ-12`, `CZ-0`, `CZ-RC`, pro OSS například `PL-23` |
| Sazba | `21`, `12`, `0`, `0` |
| Stát | Kód země, ve které sazba platí: `CZ` u tuzemských, `PL` / `SK` / `HU`… u sazeb členských států |
| Popisek CS / EN | Pro UI a PDF |
| Default | Která sazba se předvyplní v editoru |
| Reverse charge | Zatrhne se pro `CZ-RC` |
| Platnost od | Pro historické faktury (15 % v roce 2023) |

Pro OSS založte sazby jednotlivých členských států se správným kódem země, například `SK-23`. V editoru faktury se
zahraniční sazby nabídnou na řádku označeném jako OSS; běžný tuzemský řádek dál používá domácí sazby.

**OSS a daňové nastavení.** V `Firma → Nastavení`, záložce **Daně a účetnictví**, je karta **Režim OSS (One Stop Shop)**,
čtvrtá v řadě za kartami Vést účetnictví, Vést mzdy a Vést skladovou evidenci. Po zaškrtnutí se odkryje země identifikace
(typicky `CZ`), měna podání (typicky `EUR`) a volitelně datum začátku a konce registrace. Zapnutý režim zobrazí OSS pole
v editoru položek a v menu `Daně → OSS přiznání` kvartální přehled a XML export. Zařazení jednotlivých řádků do OSS už řešit
nemusíte: odvozuje se automaticky ze sazby, země odběratele a číselníku sazeb členských států, a to ve všech kanálech
včetně importu a API. Sporné případy aplikace do OSS zařadí (nebo nechá v tuzemsku, podle kanálu) a označí je k ručnímu
posouzení. Čerpání celounijního prahu pro aktuální a předchozí rok najdete v `Daně → Práh OSS 10 000 EUR`
i při vypnutém režimu. Podrobnosti (odvození řádku, plnění k ručnímu posouzení, hromadná úprava, účtování, podání a evidence) má
vlastní kapitola [Režim OSS (One Stop Shop)](45_OSS.md).

**Sazby států OSS.** `Systém → Sazby a číselníky`, záložka **Sazby států OSS**. Číselník obsahuje sazby DPH členských
států, proti kterým se OSS doklady ověřují. Je to kontrolní číselník, ne sazby pro doklad; ty se zakládají v záložce Sazby DPH.
Rozdíl je podstatný: sazby DPH si zakládáte vy (a můžete v nich mít překlep), kdežto tento číselník je společný pro celou
instanci a slouží jako nezávislá autorita při rozhodování, jestli plnění patří do tuzemska, nebo do OSS. Právě proto se
ho aplikace ptá při importu, v editoru i při hromadné úpravě.

<!-- cols: 26 74 -->
| Sloupec | Význam |
|---|---|
| **Stát** | Dvoupísmenný kód členského státu |
| **Typ sazby** | Základní / Snížená / Druhá snížená / Super snížená / Parkovací |
| **Sazba** | Procento |
| **Platí od** / **Platí do** | Historie sazby; prázdné „Platí do" znamená, že sazba platí dosud |
| **Poznámka** | Volný text |
| **Původ** | systémová (dodaná s aplikací) nebo vlastní (přidal uživatel) |

Nahoře je filtr podle státu a zaškrtávátko **Zobrazit vyřazené**. Systémovou sazbu nelze přepsat: její data používá
aktualizační migrace k rozpoznání, co je vlastní záznam a co ne, přepsáním by se vlastní úprava při dalším upgradu
ztratila. Systémové sazbě jde jen **Zkrátit** platnost k datu a vedle ní založit novou. Vlastní sazbu lze plnou měrou
editovat i smazat. Obojí jde **Vyřadit** (schová se z výběru) a zase **Vrátit**. Číselník smí měnit jen správce instance,
protože je společný pro všechny firmy v ní.

Hláška „Číselník v databázi není - chybí migrace" znamená, že se po aktualizaci nespustily databázové migrace
(`php api/bin/migrate.php`). Není to totéž jako „stát v číselníku chybí"; aplikace ty dva stavy rozlišuje a hlásí každý
zvlášť.

Ve stejném bloku nastavení zůstává vedle ID datové schránky také **typ datové schránky** (`FO`, `PFO`, `PO`, `OVM`). Tento
údaj MyÚčto zachovává pro EPO a další elektronická podání; typ poplatníka se přitom nastavuje samostatně podle právní
formy firmy.

**Země.** Statický číselník, nemělo by být potřeba ho editovat. Obsahuje 200+ zemí podle ISO 3166-1.

**Jednotky.** Číselník měrných jednotek pro položky faktury. Globální (sdílený mezi dodavateli), nahrazuje volný textový
vstup za dropdown.

<!-- cols: 30 70 -->
| Pole | Význam |
|---|---|
| Kód | Krátký identifikátor (`h`, `ks`, `den`, `měs.`) |
| Popisek CS / EN | Co se zobrazí v UI a PDF (`hodina` / `hour`) |
| Default | Která jednotka se předvyplní při přidání nové položky (typicky `h`) |
| Pořadí | Číslo pro řazení v dropdownu |
| Desetinná místa množství | Kolik desetinných míst smí mít množství s touto jednotkou: `0` až `3`. Prázdné (v seznamu pomlčka) znamená bez omezení, jako dosud |

Změna popisku se projeví v editoru a detailu faktury. Uložené PDF vystavené faktury má původní popisek.
Při novém vygenerování použije PDF aktuální popisek v jazyce dokladu.

**Desetinná místa množství.** Volba platí pro řádky faktury a pro ruční skladové doklady (příjemka, výdejka, převodka).
Na faktuře se řídí jednotkou řádku, na skladovém dokladu jednotkou skladové karty. Jednotka na kartě i na řádku je volný
text, s číselníkem se páruje podle kódu bez ohledu na velikost písmen (`KS` = `ks`). Jednotka, která v číselníku není,
omezení nemá.

Zadáte-li přesnější množství (například 1,5 u jednotky s `0`), editor pole zvýrazní, pod ním vypíše povolený počet míst
a doklad neuloží. Nic se nezaokrouhluje, množství opravíte sami. API stejný vstup odmítne chybou 400 `validation_failed`
se seznamem řádků (`items`: pořadí řádku, jednotka, povolená místa). Řádek bez jednotky se kontroluje jako `ks`, se kterou
se uloží. Při úpravě dokladu se kontrolují jen nové a změněné řádky: řádek uložený dřív, než jednotka dostala nastavení,
projde beze změny dál, takže doklad jde uložit i se starým množstvím. Časové řádky v hodinách se zadávají jako doba
(h:mm) a nekontrolují se. Importy dokladů, opakovaná fakturace a automatické výdejky k fakturám se nekontrolují
také, převádějí už vzniklá data.

PDF faktury tiskne množství s nastaveným počtem míst (u jednotky se `2` vytiskne 1,5 kg jako `1,50`). Bez nastavení se tiskne jako dosud
jen tolik míst, kolik množství má. Řádek uložený dřív, než jednotka nastavení dostala, se v PDF nezkrátí.

Výchozí jednotka `hodina` dává smysl, protože nová položka přebírá hodinovou sazbu z projektu nebo klienta. Pro jednorázové
položky (paušál, licence, materiál) jednotku ručně přepnete. Při uložení faktury se řádky bez popisu i bez ceny tiše smažou,
takže v editoru můžete přidat víc řádků na zásobu a nepoužité se neuloží.

**Ceníkové položky.** Oprávnění **Ceník** lze přidělit interním i klientským rolím. **Čtení** zpřístupní přehled a detail včetně zákaznických cen; **zápis** dovolí vytvářet, upravovat, archivovat a mazat položky i jejich ceny. Výchozí role Admin a Admin+ mají zápis, Účetní a Pouze pro čtení mají čtení. Klientům a vlastním rolím přístup nastavuje správce v editoru rolí; lze použít i samostatnou roli pro konkrétní firmu. Použití položek ve faktuře či pravidelné šabloně se řídí oprávněním příslušného dokladu a správu ceníku nevyžaduje.

 `Prodej → Ceník` (podle oprávnění **Ceník**) spravuje ceník aktuálního dodavatele. Každá položka má kód,
název, fakturační popis, jednotku, sazbu DPH a povinnou základní cenu v jedné měně. Kód je unikátní pouze v rámci
dodavatele. Přehled lze prohledávat a filtrovat podle měny a aktivního či archivovaného stavu. Tento jednoduchý ceník je
dostupný jen firmám bez aktivního modulu **Sklad**. E-shop je součástí skladového modulu a používá společné skladové karty,
ceny a zákaznické cenové výjimky; po zapnutí skladu se proto samostatný Ceník nezobrazuje v menu ani v editorech dokladů.

Pro další aktivní měny lze zadat vlastní pevnou cenu. Když zapnete **Povolit přepočet kurzem ČNB**, chybějící měnová cena
se dopočte ze základní ceny. Pevná cena v cílové měně má vždy přednost. Náhled ukazuje zdrojovou cenu, výslednou částku,
křížový kurz a skutečné datum použitého kurzovního lístku. V sekci **Individuální ceny zákazníků** lze pro položku,
zákazníka a měnu zadat odlišnou cenu. Pořadí použití je:

1. individuální cena zákazníka v měně dokladu,
2. obecná pevná cena v měně dokladu,
3. individuální cena zákazníka v základní měně přepočtená kurzem,
4. obecná základní cena přepočtená kurzem.

U uložené individuální ceny se zobrazuje také počet opakovaných šablon daného zákazníka, které jsou na položku napojené.
Ceníková položka určuje, zda jsou její ceny s DPH, nebo bez DPH. Do dokladu či šablony ji lze vložit jen při shodném
režimu. Používaná položka se při smazání archivuje, aby zůstaly zachované vazby a pevné snapshoty šablon.

### 96.16.2 Klasifikace DPH

Klasifikační kód určuje směr použití (prodej, nákup nebo oba), řádek přiznání DPHDP3, oddíl kontrolního hlášení, sazbu
a zvláštní režimy, například reverse charge, kód režimu KH, opravu nedobytné pohledávky nebo kód předmětu plnění. Podle
těchto hodnot aplikace zařazuje řádky dokladů do daňových sestav; nejde jen o popisek v editoru.

Vestavěné systémové kódy jsou společné a nelze je upravit ani smazat. Pro aktuální firmu lze vytvořit vlastní kód, upravit
ho a později archivovat. Změnu provádějte jen tehdy, když znáte její dopad na DPHDP3, kontrolní hlášení a Knihu DPH. Význam
jednotlivých polí je podrobně popsán v [Výkazech DPH](41_Vykazy_DPH.md#41139-klasifikacni-kody-dph), kde je
i kompletní tabulka vestavěných kódů.

**Kód předmětu plnění** (jde do vět KH A.1 a B.1) přijímá jednu až dvě číslice s volitelným písmenem. Číselník MFČR
obsahuje i hodnoty jako `1a` nebo `3a`. Hodnotový výčet se záměrně nevaliduje: vlastní seznam by se s číselníkem rozešel
a odmítal by legitimní kódy. Text, který nezačíná číslicí, se neuloží vůbec.

> [!WARNING]
> Kód klasifikace není číslo řádku přiznání. Většina vestavěných kódů se sice jmenuje číslem svého řádku (`1` → ř. 1,
> `40` → ř. 40), ale ne všechny: kód 42 znamená přijaté plnění bez nároku na odpočet a do přiznání nepatří vůbec, kdežto
> řádek 42 je odpočet při dovozu zboží vyměřeném celním úřadem. Podobně kód `3` patří na ř. 50, kód `22` na ř. 21 a kód
> `26` na ř. 22. Řádek přiznání se proto vybírá ze seznamu s popisky, ne opisuje jako text, a uložení dvojice, která
> tyhle záměny reprodukuje, aplikace odmítne s vysvětlením.

Vlastní kód přidávejte pro režim, který vestavěné nepokrývají, ne pro překlopení existujícího na jiný řádek. Vestavěné
varianty už pokrývají tuzemský přenos podle režimu (§ 92c odpad, § 92d nemovitost, § 92e stavební práce), zvláštní režimy
§ 89 (přirážka `1c`/`2c`, zbytek ceny na ř. 26 `26c`) a § 90 i rozlišení vývozu zboží od služby do 3. země. Pokud přesto namapujete kód na jiný řádek přiznání, respektuje
se to; přemapování podle skutečné sazby se spouští jen při rozporu sazby kódu se sazbou řádku, ne proti vašemu mapování.

### 96.16.3 Státní svátky

Záložka **Státní svátky** je číselník státních a ostatních svátků podle zákona č. 245/2000 Sb. Není to jen kalendář:
svátek posouvá podle § 33 odst. 4 daňového řádu všechny lhůty podání (přiznání k DPH, kontrolní i souhrnné hlášení,
přehledy OSVČ i odvody ze mzdy) a stejnou sadu používá fond pracovní doby ve mzdách. Novela zákona se tak řeší řádkem
v číselníku, ne novou verzí aplikace.

Řádek není konkrétní datum, ale pravidlo s datovanou platností:

- **Pevné datum v roce**: den se zadá ve tvaru `MM-DD` (například `07-05`).
- **Posun od Velikonoční neděle**: zadá se počet dnů (Velký pátek −2, Velikonoční pondělí +1). Datum Velikonoc aplikace dopočítá, protože ho neurčuje zákon, ale výpočet.

Platnost od a do říká, ve kterém období svátek platí. Zrušený svátek se proto nemaže, omezí se mu platnost, aby starší
období počítala termíny správně. Vedle tabulky je **náhled roku**: číselník rozpočítaný na konkrétní datumy. Slouží ke
kontrole, protože překlep v pravidle by se jinak poznal až podle propásnutého termínu. Číselník je společný pro celou
instanci, takže ho může měnit jen její správce. Je-li tabulka prázdná (instalace bez spuštěných migrací), počítá aplikace
lhůty ze seznamu zapečeného v kódu a napíše to červeně přímo na stránce.

### 96.16.4 Role a oprávnění

`Systém → Role a oprávnění` nabízí databázový číselník rolí. Superadmin může vytvořit interní roli typu **staff** nebo
externí roli typu **client** a pro každou nastavit oprávnění po modulech a významných akcích:

<!-- cols: 26 74 -->
| Úroveň | Význam |
|---|---|
| **Neviditelné** | Modul ani akce se uživateli nezobrazí a server přístup odmítne. |
| **Pouze čtení** | Uživatel vidí seznamy, detaily, historii a povolené výstupy, ale nemění data. |
| **Zápis** | Zahrnuje čtení a dovoluje příslušnou změnu nebo akci. |

Role má po vytvoření neměnný typ. Klientské role nabízejí jen funkce bezpečné pro klientský portál; interní účetnictví a globální správa se jim nepovolí. Přístup k bance
lze klientské roli přidělit samostatnými právy ke čtení, importu, párování
a ignorování pohybů, viz [Klientský portál](09_Klientsky_portal.md#91113-banka-a-uhrady-dokladu). Čtyři předdefinované správcovské role mají pevná práva a nelze je deaktivovat,
smazat ani upravit jejich matici:

<!-- cols: 22 78 -->
| Role | Rozsah |
|---|---|
| **Superadmin** | Plný přístup k firmám i celému systému. Jako jediný spravuje uživatele, role a přiřazení firem. |
| **Admin** | Může dělat vše v přidělených firmách a pracovat s více firmami, které mu přidělí superadmin. Nemění celosystémové položky v menu Systém. |
| **Admin Plus** | Má práva role Admin a navíc může v `Systém → Firmy` založit novou firmu. K nové firmě automaticky získá práva Admin. |
| **Správce instance** | Technická správa bez přístupu k firemním agendám. Samostatný technický rozsah a schválené SMTP cíle; aktivní účet zabírá licenční místo. |

Vestavěná role **Pouze pro čtení** nabízí u ostatních oprávnění nejvýše **Čtení**.
Výjimkou jsou vlastní **API tokeny**, kde je výchozí **Čtení** a správce může povolit
**Zápis** pro jejich správu. Token nezíská více práv než jeho uživatel. Účet s touto
rolí bez jiných rolí licenční místo nečerpá. Vlastní čtecí role, klientské role
i technické účty se do limitu aktivních uživatelů počítají, a to i při přiřazení
jiné role pouze pro jednu firmu. Podrobnosti jsou v [§ 104.10.3](104_Licence_a_aktivace.md#104103-zkusebni-obdobi-a-stavy-licence).

Provozní nastavení firmy má šest samostatných oprávnění: **Odesílací profily firmy**, **E-mailové šablony firmy**,
**Branding firmy**, **Platební QR firmy**, **Výchozí hodnoty dokladů** a **Firemní podpisové profily a PDF podpisy**. Každou oblast lze
samostatně zakázat nebo povolit pro zápis. V `Firma → Nastavení firmy` se zobrazí jen povolené záložky; totéž platí
pro přímý odkaz a pro vlastní klientskou doménu. Samotné **Nastavení firmy** přístup do těchto editorů nezapíná.
Právo **Měnit nastavení firmy** zůstává interní správě právních, daňových a účetních údajů.
Oprávnění **Branding firmy** umožňuje upravit také vzhled PDF: kompaktní řádky položek, zobrazení autora dokladu, rozpis slevy a balení, bankovní spojení v patičce, kód položky, skrytí sloupce S DPH u položek a sloupce a kompaktní zobrazení výkazu práce. Interní uživatelé nastavují vzhled v `Firma → Branding` nebo v `Firma → Nastavení`; klienti s tímto oprávněním v `Firma → Nastavení firmy` na záložce **Branding**. Kontaktní údaje brandingových profilů se spravují na stejné záložce. Volby vzhledu nemění účetní ani daňové údaje. Změna vzhledu se projeví u konceptů faktur. Již uložená PDF vystavených dokladů zůstávají zachována; výkazy u vystavených faktur zachovávají původní podobu i po přegenerování PDF.

Interní role mají branding v položce `Firma → Branding`, platební QR a e-mailové šablony v `Firma → Nastavení`
a superadmin odesílací profily v `Systém → E-maily a certifikáty`. Položka `Firma → Nastavení firmy` se jim proto
v menu ukáže jen kvůli oblasti, kterou jinde nenajdou: odesílacím profilům, firemním podpisovým profilům, nebo platebnímu QR,
e-mailovým šablonám a výchozím hodnotám dokladů u role bez práva **Měnit nastavení firmy**.

Oprávnění **Výchozí hodnoty dokladů** (`settings.invoice_defaults`) se zápisem dovolí měnit výchozí splatnost včetně jednotky, hodinovou sazbu a zapnutí a český i anglický text poznámky pod položkami. Interní správce je najde v `Firma → Nastavení`; klient a interní uživatel bez práva měnit celé nastavení firmy v `Firma → Nastavení firmy → Výchozí hodnoty dokladů`. Hodnoty se používají při zakládání nových dokladů; již uložené koncepty a vystavené doklady zůstávají beze změny. Měna, DPH a zaokrouhlování do tohoto oprávnění nepatří. Poznámka může mít nejvýše 5 000 znaků a hodinová sazba šest desetinných míst. Běžná klientská a účetní role toto právo ve výchozím stavu nemá. Odebrání práva platí i pro uživatele s právem **Měnit nastavení firmy**.

Klient nebo interní role s právem spravovat firemní podpisové profily může pro firmu nahrát certifikát P12/PFX a nastavit jeho použití
pro PDF výstupy. Pro propojení profilu s odesílacím profilem potřebuje také správu odesílacích profilů. Správa se týká
firemních profilů s nativním backendem a šifrovaným uložením hesla; osobní profily a osobní trezor certifikátů zůstávají
součástí interní správy (právo **Elektronické podepisování**). Superadmin spravuje podpisy jen v `Systém → E-maily a certifikáty`.
Podrobnosti jsou v [kapitole 99](99_Elektronicke_podpisy.md).
Díky přepisu role u konkrétní firmy lze stejnému uživateli povolit například branding ve firmě A a ve firmě B mu jej
zakázat. Podrobný rozsah popisuje [§ 9.11.2 Delegované nastavení firmy](09_Klientsky_portal.md#9112-delegovane-nastaveni-firmy).

Klientským rolím lze přidělit také existující práva **Zakázky**, **Vytvořit zakázku**, **Archivovat zakázku** a práva
pro **Knihu jízd**, její správu, import a mazání. U skladu lze povolit čtení, správu skladových karet a expedici;
provozní akce vyžadují i čtení skladu. Tyto oblasti se běžné klientské roli automaticky nezapínají.

Interní roli lze přidělit i rozsah klienta: **Předávat doklady účetní**, **Připravená podání DPH, KH a SH** a
**Firemní podpisové profily a PDF podpisy**. Hodí se pro roli typu „Fakturace a dokumenty“, která vystavuje faktury
a doklady účetní jen předává. Výchozí systémové role tato práva nemají, dostane je jen role, které je správce přidělí.
Interní role bez modulu **Daně a výkazy** pracuje s připravenými podáními stejně jako klient: jen přiznání k DPH,
kontrolní a souhrnné hlášení, jen z webové aplikace a bez správy nastavení podání, důkazů a mazání. Funkce se zobrazí
v běžném menu (`Dokumenty → Předat doklady účetní`, `Daně → EPO podání a archív`, `Firma → Nastavení firmy`);
podrobnosti jsou v [§ 9.11.10](09_Klientsky_portal.md#91110-opravneni-a-izolace-firem).

Předávání originálů používá záměrně oddělená práva. **Předávat doklady účetní** dovolí pouze vložit a sledovat
vlastní podání aktuální firmy a odpovídat na požadavky účetní. Interní **Příchozí doklady** dovolí účetní frontu číst nebo zpracovávat, včetně nahrání
dokladu, který přišel mimo portál; pro vznik faktury a případnou AI extrakci jsou navíc potřeba jejich vlastní oprávnění.
**Trvale vyřadit z příchozí fronty** je samostatné právo a žádná systémová role kromě správce ho nemá. Odmítnutí dokladu
totiž originál záměrně nemaže (zůstává v Dokumentech i v auditní stopě), takže úklid fronty i s originálem je vědomý zásah.
Komu ho chcete dát, přidejte ho v editoru rolí. Role se dají kopírovat, takže stačí jednou nastavit „správce podatelny"
a dál z něj vycházet.

**Upravit vystavenou fakturu** dovolí opravit už vystavenou fakturu a její výkaz práce (v detailu faktury akce
**Upravit vystavenou**). Bez něj smí vystavenou fakturu upravit jen správce; výchozí role účetní ho nemá a klientským
rolím ho přidělit nejde. Doklad v uzavřeném účetním období upraví i s tímto právem jen správce. Změnu částek, DPH nebo
položek zaúčtované faktury (přeúčtuje deník) provede jen role, která má navíc **Zaúčtovat doklad**. Postup a omezení jsou
v [§ 16.10.14](16_Faktura_PDF.md#161014-admin-akce-nad-vystavenou-fakturou).

**Změnit DPH zařazení přijaté faktury** dovolí opravit nárok na odpočet a členění DPH přijaté faktury i po jejím přijetí
a zaúčtování, bez storna (v detailu akce **Změnit DPH zařazení**). Mají ho správci a výchozí role účetní, klientským rolím
ho přidělit nejde. Přeúčtování zaúčtovaného dokladu chce navíc **Zaúčtovat doklad**; uzavřené účetní období a podané
období DPH dál přebije jen správce. Postup je v [§ 23.11.24](23_Prijate_faktury.md#231124-oprava-dph-zarazeni-bez-storna).

Roli lze duplikovat jako základ nové role. Používanou roli nelze smazat; nejprve je nutné přeřadit uživatele a odstranit její
přepisy u firem. Používanou roli lze deaktivovat, ale její uživatelé tím okamžitě ztratí firemní oprávnění. Při souběžné
editaci aplikace odmítne starší změnu, aby si administrátoři navzájem nepřepsali nastavení.

**Přiřazení firem.** Firma se vyhledá podle názvu, IČO nebo ID; aplikace kvůli tomu nenačítá celý seznam firem. Nabídka
firem se otevře po vstupu do vyhledávacího pole a po opuštění pole se zase zavře. Přepis role u firmy se s výchozí rolí
nesčítá, pro danou firmu ji úplně nahradí. Prázdný seznam přiřazených firem znamená nulový přístup k firemním datům;
přihlášení, změna hesla, 2FA a odhlášení zůstávají dostupné. Po přepnutí firmy aplikace načte oprávnění znovu.

Praktické doporučení: role **accountant** je dobrá pro externí účetní (vidí faktury, banku, exporty i daňové výkazy, ale
nemůže upravit uživatele ani konfiguraci). Roli **readonly** dejte auditorovi nebo klientovi (vidí a exportuje totéž co
účetní, včetně DPH podkladů, ale nemůže nic změnit).

### 96.16.5 E-mailové šablony: seznam a placeholdery

Šablony lze spravovat v češtině (`cs`) a angličtině (`en`); každá jazyková varianta se upravuje samostatně. Ve firemním editoru jsou dostupné tyto typy:

| Kód | Použití |
|---|---|
| `invoice_send` | Odeslání faktury klientovi |
| `invoice_payment_thanks` | Poděkování za úhradu |
| `invoice_reminder` | Upomínka faktury |
| `proforma_reminder` | Připomínka zálohy |
| `invoice_approval` | Žádost o schválení výkazu práce |
| `purchase_invoice_approval` | Žádost o schválení přijatého dokladu |
| `recurring_draft_reminder` | Upozornění na koncept pravidelné faktury |
| `document_request_reminder` | Připomínka chybějícího dokladu |
| `membership_reminder` | Upomínka neuhrazeného členského příspěvku (spolek) |
| `work_report_link` | Odkaz na výkaz práce |
| `work_report_access_code` | Přístupový kód k výkazu práce |

Pouze ve společné správě jsou navíc `password_reset` (obnova hesla), `user_invite` (pozvánka uživatele), `login_otp` (přihlášení), `email_profile_test` (test odesílacího profilu), `payroll_document_secure_link` a `payroll_document_access_code` (doručování mzdových dokumentů). Editor firemní šablony ukazuje v rozbalovací části **Proměnné** proměnné dostupné pro vybraný typ a jejich popis. Například pro `invoice_send`:

<!-- cols: 34 66 -->
| Placeholder | Význam |
|---|---|
| `{{ invoice.varsymbol }}` | Variabilní symbol |
| `{{ amount_to_pay }}` | Částka k úhradě |
| `{{ payment_gateway_name }}` | Název platební brány uložený na dokladu, pokud byl vyplněn |
| `{{ invoice.currency }}` | Měna |
| `{{ invoice.due_date }}` | Splatnost |
| `{{ client_name }}` | Klient |
| `{{ supplier.company_name }}` | Dodavatel |
| `{{ public_url }}` | Veřejný odkaz na fakturu, pokud je dostupný |

### 96.16.6 Odesílací profily: podrobnosti

Profil obsahuje:

- **From e-mail** a **From jméno**: adresa a jméno v hlavičce odesílatele,
- volitelnou volbu **Konfigurovat Reply-To**: po zapnutí lze vyplnit odpovědní adresu a jméno; když není zapnutá, profil hlavičku Reply-To do e-mailu nevkládá a odpovědi tak směřují na From z profilu,
- volitelný **S/MIME profil**: certifikát, který se použije pro podepsané e-mailové výstupy; formulář hlídá shodu certifikační e-mailové identity s From e-mailem a umí From z certifikátu předvyplnit,
- volitelnou volbu **Konfigurovat DKIM**: po zapnutí je nutné vyplnit DKIM doménu i selector pro tento profil; když není zapnutá, profil DKIM podpis nepoužije,
- **Transport**: výchozí globální konfigurace, vlastní SMTP účet nebo lokální `sendmail`; u vlastního SMTP lze nastavit server, port, šifrování, typ autentizace, TLS validaci, timeout a držení spojení, SMTP heslo nebo token se ukládá šifrovaně,
- volitelnou volbu **Ukládat kopii do IMAP složky odeslané pošty**: po úspěšném odeslání přes SMTP se finální MIME zpráva uloží do zadané IMAP složky; IMAP heslo se ukládá šifrovaně; pole složky umí načíst seznam složek z aktuálně vyplněného IMAP účtu a ověřit připojení i cílovou složku včetně testovacího zápisu bez uložení profilu; lze nastavit timeout, označení uložené kopie jako přečtené a chování při chybě IMAP uložení,
- přepínače **Výchozí profil** a **Aktivní**.

Uložené SMTP a IMAP heslo (nebo token) aplikace nikdy nezobrazí a použije ho jen pro server, pro který bylo zadané.
Když v profilu změníte server, port, šifrování, uživatele nebo typ ověření, případně vypnete ověření certifikátu,
je nutné heslo vyplnit znovu. Platí to pro uložení profilu, test i načtení IMAP složek a formulář chybu ukáže přímo
u pole hesla. Přepnutí na výchozí globální transport nebo vypnutí ověření heslo nevyžaduje, uložené heslo se tím smaže.

Akce **Test** je ve formuláři profilu i u každého uloženého profilu. Test použije přímo vybraný profil, i když není výchozí,
takže ověřuje jeho From, Reply-To, DKIM/S/MIME, transport i volitelné uložení do IMAP složky. Po testu formulář zobrazí
buď chybu vrácenou serverem, nebo informaci, že transport e-mail přijal, včetně poslední SMTP odpovědi, pokud ji aplikace
získala. Pokud je zapnuté IMAP ukládání, test zároveň zobrazí, zda se kopie uložila do zadané složky. Při výchozí
politice chyba IMAP uložení nemění fakt, že transport e-mail přijal. Pokud má profil nastaveno **Hlásit chybu
archivace**, chyba uložení do IMAP se zapíše jako chyba archivace po doručení. Aplikace ale e-mail znovu neposílá,
protože transport ho už přijal a opakování by mohlo vytvořit duplicitu u příjemce.

**Jméno aplikace pro poštovní server:** při odesílání přes SMTP (globální konfigurace, SMTP instance i vlastní SMTP účet
v profilu) se aplikace serveru představuje (EHLO) doménou ze své adresy `app.url`. Když tam veřejná doména není, například
u `localhost`, IP adresy nebo `ucto.local`, použije se `[127.0.0.1]`. Některé servery
takové spojení mohou odmítnout, například `smtp-relay.gmail.com` používaný bez přihlášení, s ověřením podle IP adresy
serveru. Jiné jméno nastavíte v `cfg.php` klíčem `smtp.local_domain` nebo proměnnou prostředí
`MYINVOICE_SMTP_LOCAL_DOMAIN`, například `ucto.example.cz`. Adresa aplikace ani odkazy v e-mailech se tím nemění.

Při ručním odeslání faktury z webu včetně zkušebního odeslání lze použít osobní adresu.
Správce instalace v **Odesílacích profilech** založí pro danou firmu aktivní profil,
nastaví adresu odesílatele shodnou s přihlašovacím e-mailem a zapne volbu **Při ručním odesílání faktur
použít tento profil…**. Takový profil nemůže být současně výchozí. Výchozí profil firmy na osobní
přepnout nejde, protože z něj odcházejí upomínky a automatické e-maily: nejdřív otevřete jiný profil,
zaškrtněte u něj **Výchozí profil** a uložte, teprve potom zapněte osobní odesílání. Osobní adresu
použije jen uživatel, který je členem dané firmy. Ověřte, že SMTP server smí z adresy odesílat.
Aktivní odesílací profil značky určený dokladem má přednost.

Pokud osobnímu nastavení neodpovídá právě jeden profil, použije se běžný firemní odesílatel.
Stejná firemní pravidla nadále platí pro automatické zprávy a volání přes API token.
Bez vybraného nebo výchozího profilu se From bere z globální SMTP konfigurace a jméno
odesílatele z dodavatele. Fallback na e-mail dodavatele nebo globální Reply-To z konfigurace se pro Reply-To použije
jen v tomto režimu bez aktivního profilu. Stejně tak globální DKIM doména a selector z konfigurace platí jen bez
aktivního profilu; profil s vypnutým DKIM se nepodepisuje. Ukládání do IMAP složky se také používá jen tehdy, když je
zapnuté přímo v aktivním profilu. Bez profilu ani při vypnuté volbě se žádný globální fallback nepoužije. Privátní DKIM
klíč je stále globální v konfiguraci. Odesílací profil může kromě identity zprávy změnit i samotný transport, pokud je
potřeba posílat pro různé domény přes různé SMTP účty nebo lokální MTA.

### 96.16.7 Uložené filtry a předvolby: podrobnosti

Filtry jsou vázané na konkrétní stránku (uložený filtr pro Vydané faktury se nenabízí na Klientech) a na aktuálního
dodavatele: při [přepnutí firmy](95_Multi_supplier.md) se nabídka filtrů načte znovu pro nově zvolenou firmu. Sloupce,
hustota a řazení naproti tomu nejsou vázané na dodavatele, jsou to čistě osobní preference uživatele, platné napříč
všemi firmami, ke kterým máte přístup.

Filtr označený jako **výchozí** se automaticky aplikuje při otevření stránky, ale jen tehdy, když do stránky nepřicházíte
už s vlastními filtry v adrese (například z odkazu z jiné kapitoly nebo ze záložky). Otevřete-li stránku „načisto"
z menu, výchozí uložený filtr se sám nastaví.

U sloupců systém nedovolí odškrtnout úplně poslední viditelný nepovinný sloupec: tabulka musí mít vždy aspoň jeden viditelný
sloupec navíc k povinným. Některé doplňkové sloupce jsou ve výchozím stavu skryté a zůstanou skryté, dokud si je sami
v nabídce **Sloupce** nezaškrtnete, a to i tehdy, pokud jste si dřív na stránce sloupce už upravovali. Nový doplňkový
sloupec se vám tedy sám od sebe „nevnutí" do už nastavené tabulky. Kompaktní hustota zobrazí víc řádků na obrazovku bez
scrollování, na úkor menších odstupů. Poslední zvolené řazení stránky se pamatuje stejně jako sloupce a hustota; změna se
krátce po kliknutí uloží na pozadí.

Omezení a technické poznámky:

- Na jednu stránku (a dodavatele) lze mít uloženo nejvýše 30 filtrů na uživatele; po překročení limitu ukládání odmítne s hláškou o dosaženém limitu.
- Název uloženého filtru musí být v rámci stránky unikátní; duplicitní název uložení odmítne.
- Sloupce, hustota, řazení i uložené filtry se ukládají pod stránku (například `invoices`, `journal`, `general_ledger`), každá stránka má svůj vlastní, oddělený prostor předvoleb.

### 96.16.8 Automatické účtování: podrobnosti

Pod přepínači je box **Automatika účtování**, který řídí bankovní platby, vlastní převody, odvody, pravidla a budoucí AI
návrhy společnou policy. Jednotlivé typy operací můžete pod presetem upravit na vypnuto / návrh / automaticky. AI typy
nelze nastavit na automatiku. Volitelný **Denní limit automatiky (Kč)** po vyčerpání další položky pouze navrhne
a přepínač **Ranní přehled e-mailem** připravuje souhrn pro automatizační přehled.

Podrobné nastavení je rozdělené do skupin:

- **Platby a převody**: řádky **Vystavené faktury** a **Přijaté faktury**, spárované bankovní platby, vlastní převody a jejich detektor,
- **Odvody**: jednotlivé druhy daní, sociální a zdravotní pojištění a rozpoznávání odvodů,
- **Banka**: poplatky, úroky, vlastní pravidla a naučené kontace,
- **AI**: návrhy bankovních plateb a dokladů; úroveň Automaticky je zde technicky zakázaná.

Řádky **Vystavené faktury** a **Přijaté faktury** odpovídají přepínačům automatického účtování faktur v Daňovém
nastavení ([§ 96.9](#969-krok-za-krokem-automaticke-uctovani)). Dokud řádek v tomto boxu nezměníte, řídí se zaúčtování
faktur přepínačem. Úroveň uložená u řádku má potom přednost a faktura se automaticky zaúčtuje jen na úrovni
**Automaticky**.

Výsledná úroveň je vždy nejvýše tak automatická, jak dovoluje preset a konkrétní řádek. Nastavení **Vypnuto** detektor
nebo typ operace nepustí, **Jen návrhy** vyžaduje potvrzení a **Automaticky** pouze dovoluje motoru pokračovat
k dalším kontrolám. Není to příkaz „zaúčtuj za každou cenu".

**Bezpečnostní pořadí a limity.** Před automatickým zápisem se postupně ověří firma a oprávnění, otevřené období,
jednoznačná vazba, povolený typ operace, limit pravidla, celofiremní denní limit, duplicitní zápis a saldokontní předpis.
Kterákoli nesplněná pojistka přesune položku do návrhu nebo do **K doúčtování**; účetní doklad ani pohyb se neztratí.
Denní limit je korunový součet automaticky zpracovaných bankovních návrhů firmy za den. Prázdná hodnota znamená bez
tohoto globálního stropu, nikoli bez ostatních pojistek. Pravidlo banky může mít navíc vlastní rozsah částky a nižší
**limit pro automatiku**. Nad ním pravidlo stále může sedět, ale výsledek čeká na schválení.

Automaticky se nikdy neprovedou:

- AI návrhy a hromadné schválení AI položek,
- nejednoznačné nebo konfliktní párování,
- zápis do uzavřeného či zamčeného období,
- odvod bez existujícího dostatečného kreditního předpisu na 336/341/342/343/345,
- vlastní převod v různých měnách nebo operace s podezřením na již existující ruční zápis,
- operace nad denním či pravidlovým limitem a nepodporované cizoměnové případy.

Pro vlastní převody nestačí zapnout pouze jeden řádek: na Automaticky musí být jak **Převody mezi vlastními účty**, tak
**Rozpoznávání vlastních převodů**. Účty musí být evidované jako vlastní a mít stejnou měnu; každá noha se účtuje přes
261 a zůstává auditovatelná. Podrobnosti a práce s frontami jsou v [Automatu účtování](53_Automat.md) a kapitole
[Banka](29_Banka.md).

### 96.16.9 Vlastní domény: podrobnosti

Klientské rozhraní zahrnuje přehled, doklady, kontakty, pravidelnou fakturaci i osobní profil podle oprávnění role client;
nejde jen o adresy pod `/portal`. Více aliasů je povolených; pro každý účel může být primární nejvýše jeden aktivní
hostname. Hostname, který používá výchozí `app.url`, nelze současně založit jako vlastní doménu firmy; zadejte jiný
hostname. Pokud správce změní `app.url` až později na už uloženou vlastní doménu, aplikace odmítne běžný provoz na tomto
hostname a v health diagnostice ohlásí kolizi. Obnovte původní canonical adresu, kolidující vlastní doménu deaktivujte
a smažte, nebo nastavte jiný canonical hostname. V hostované instalaci musí vlastní hostname, směrování hlavičky `Host`
a TLS výslovně podporovat provozovatel služby; samotné oprávnění v aplikaci tuto provozní podporu nezajistí.

Přihlášení, správa passkeys a vynucené nastavení MFA používají canonical origin z `app.url`, protože WebAuthn RP ID je
svázané právě s ním. Při otevření správy passkeys nebo nastavení MFA z vlastní domény aplikace provede krátkodobý PKCE
přechod na canonical adresu a následně vytvoří novou host-only session pro původní doménu. Návrat vede jen na serverem
ověřenou stránku klientského rozhraní a zachová firmu určenou aktivním hostname; vlastní doména sama WebAuthn options ani
verify endpointy neobsluhuje. Stejná hranice platí pro výpis, přejmenování a odvolání passkeys i pro WebAuthn odemčení
zamčené session; běžné TOTP operace zůstávají samostatné a na WebAuthn originu nezávisí.

Kontrola **Ověřit DNS a HTTPS** kontroluje TXT challenge i HTTPS odpověď z přesné domény. Kontrola nepovoluje redirect,
privátní cílovou IP ani nedůvěryhodný certifikát. Dokud neprojde, hostname obslouží pouze svůj jednorázový ověřovací
endpoint, nikoli klientské rozhraní nebo firemní data. Aktivace bezprostředně zopakuje DNS i HTTPS kontrolu pro aktuální
hostname a challenge; dříve uložený stav **Ověřeno** sám nestačí. Pokud se challenge mezitím změnila nebo některá kontrola
už neprojde, doména zůstane neaktivní a aplikace zobrazí důvod. Po opravě proveďte ověření a aktivaci znovu. Tím se
zabrání tomu, aby ukradená běžná session nebo zastaralý výsledek kontroly přesměroval klienty na útočníkovu doménu.
Aktivace, změny challenge, ověření i deaktivace se zapisují do activity logu.

### 96.16.10 Profil firmy: podrobnosti

<!-- cols: 34 66 -->
| Sekce | Co obsahuje |
|---|---|
| Volby firmy | sklad, dimenze zapnuté |
| Daňový profil | typ poplatníka pro EPO, účetní vyhláška, příznaky pro přiznání, finanční úřad, sestavitel a oprávněná osoba |
| Výkazy a účetní politiky | rozsah výkazů, audit, čistý obrat, sloupec minulého období z uzavřeného výkazu, souhrnné vykázání daní vůči FÚ a rok, od kterého platí, kurz, drobný majetek, účty PHM a oprav vozidel |
| Výjimky mapování výkazů | všechny výjimky včetně platnosti po letech a korekce za pohledávkou |
| Dimenze | firemní typy a hodnoty včetně názvů, stromu, uzavření a vazby na vůz, středisko a zakázku |
| Výchozí dimenze klientů a zakázek | podle IČO klienta a čísla nebo názvu zakázky |
| Pravidla dimenzí podle účtu | maska účtů, typ dimenze, vynucení, výchozí hodnota (podle kódu, u vozidla i podle registrační značky), vozidlo podle platební karty a platnost |
| Předkontace | předkontace firmy včetně vypnutých |
| Šablony a pravidla banky | šablony bankovních pravidel a pravidla účtování banky včetně automatiky |

Profil neobsahuje doklady, účetní deník ani přístupové údaje. Odkazy v něm jsou přirozené klíče (kód účtu, kód dimenze, IČO
klienta, registrační značka), takže jde nahrát do znovu založené firmy i do jiné instalace MyÚčta.

Při nahrání platí:

- volby firmy, daňový profil a výkazy se přepíšou hodnotami z profilu,
- výjimky mapování každé verze výkazu v profilu se nahradí sadou z profilu,
- dimenze, výchozí dimenze, předkontace, šablony a pravidla banky se doplní a upraví podle kódu; co profil nezná (typicky to, co založil převod), zůstane,
- pravidlo dimenze se páruje podle typu dimenze, masky účtů a začátku platnosti; pravidlo s typem nebo výchozí hodnotou, kterou firma nemá, se přeskočí s upozorněním,
- sekci, kterou starší verze aplikace nezná, nahrání přeskočí s upozorněním,
- automatiku pravidla banky zapne nahrání stejným krokem jako tlačítko Povýšit, v historii pravidla je proto dohledatelná,
- chyba v kterékoli sekci nezapíše nic,
- opakované nahrání téhož profilu nic nezmění.

Z příkazové řádky:

```text
php api/bin/company-profile.php --ico=<IČO> --export --file=profil.json
php api/bin/company-profile.php --ico=<IČO> --import --file=profil.json --dry-run
php api/bin/company-profile.php --ico=<IČO> --import --file=profil.json
```

### 96.16.11 SMTP log analýza

`Systém → E-maily a certifikáty`, záložka **SMTP log analýza**. Přístup pouze pro **admin**.

Zatímco **Odeslané e-maily** ukazují, co se aplikace pokusila poslat (z pohledu aplikace), tato záložka ukazuje, **co se
reálně stalo na poštovním serveru**: kam byla zpráva doručena a kde nastal problém. Čte přímo logy MTA (poštovního
serveru) a převádí je na přehledný seznam událostí. Jen čte; nic neodesílá ani nemění.

Co uvidíte:

- **Souhrnné karty**: počty doručovacích pokusů, doručeno / odloženo / odmítnuto a počet přijatých podání.
- **Cílové servery s problémy**: rychlé dlaždice serverů, kam se nedaří doručovat (klik nastaví filtr na daný server).
- **Tabulka událostí** s filtry (fulltext, typ, stav, rozsah dat). Každý řádek nese čas, stav, od → komu, cílový server a IP, předmět (pokud ho log nese) a doslovnou odpověď serveru.
- **Odkaz na fakturu**: pokud událost patří k e-mailu, který aplikace sama odeslala, doplní se klikací odkaz na příslušnou fakturu. Páruje se přes příjemce a čas odeslání (z interního auditu odeslané pošty); u serverů, které logují předmět, pomůže i číslo faktury v předmětu. Pošta, kterou neposlala aplikace (například jiný systém na stejném serveru), se k faktuře neváže.

Druhy událostí (sloupec typ):

<!-- cols: 22 78 -->
| Typ | Význam |
|---|---|
| **podání** | Zpráva vstoupila na server (klient nebo aplikace → MTA). Tady je vidět obálka tak, jak byla podána, pozná se tu například chybějící příjemce. |
| **doručení** | Pokus o doručení na cílový MX. Nese výsledný stav a odpověď. |
| **událost** | Informativní nebo chybový záznam vázaný na zprávu (odložení, relay na smart host). |

Stavy:

<!-- cols: 22 78 -->
| Stav | Význam |
|---|---|
| **Doručeno** | Cílový server zprávu přijal (2xx po DATA). |
| **Zařazeno** | Přijato k doručení (podání), zatím neodesláno dál. |
| **Odloženo** | Dočasné selhání (4xx): greylisting, plná schránka, rDNS. Server to zkusí znovu. |
| **Odmítnuto** | Trvalé odmítnutí (5xx): antispam politika, neexistující schránka, neověřený odesílatel. |
| **Chyba** | Neúplný dialog nebo chyba spojení. |

**Box „SMTP analýza" v detailu faktury.** Když je analýza zapnutá, najdete u každé odeslané faktury (sekce pod historií PDF
a aktivitou, jen pro admina) rozbalovací box, který na kliknutí dohledá v logu doručení právě této faktury. Prohledá den
odeslání a následující den pro její příjemce a ukáže per-příjemce stav (doručeno / odloženo / odmítnuto) i jednotlivé
pokusy s odpovědí serveru.

Typické použití:

- „Došlo to klientovi?": fulltext na e-mail příjemce ukáže poslední stav doručení a odpověď jeho serveru.
- Diagnostika odložení: `450 4.7.1 cannot find your hostname` značí chybějící PTR/rDNS záznam vaší odchozí IP; `452 inbox out of storage` znamená plnou schránku příjemce.
- Diagnostika odmítnutí: `541/554 antispam policy`, `550 unauthenticated` ukazují na problém s reputací, SPF, DKIM nebo DMARC.

Konfigurace je v `cfg.php` (vzor v `cfg.sample.php`) v sekci `smtp_log`:

<!-- cols: 24 76 -->
| Klíč | Význam |
|---|---|
| `enabled` | `true` = záložka je aktivní. |
| `connector` | Parser pro konkrétní server: `hmailserver`, `mailenable` nebo `postfix`. |
| `path` | Glob vzor k log souborům (absolutní cesta). Hvězdička pokryje denní rotaci. |
| `max_files` | Strop počtu souborů (nejnovější dle data). |
| `max_bytes` | Strop velikosti čteného souboru; větší se čtou od konce. |

Příklady cest:

- **hMailServer**: `C:\Program Files (x86)\hMailServer\Logs\hmailserver_*.log`
- **MailEnable**: `C:\Program Files\Mail Enable\Logging\SMTP\SMTP-Activity-*.log` (čte se sada SMTP-Activity; SMTP-Debug a W3C `ex*` se ignorují)
- **Postfix v Dockeru**: `/data/log/mail/mail.log*` (log z hostitele, viz níže)

**Postfix na hostiteli Docker instalace.** Aplikace v kontejneru posílá poštu přes Postfix na hostiteli, který ve výchozím
stavu loguje jen do systémového journalu. Ten na čerstvém Debianu přežije jen do restartu a kontejner do něj nevidí.
Postfix proto nechte zapisovat přímo do datového svazku aplikace, vedle jejích vlastních logů (`/data/log`). Log tak
přečká restart i aktualizaci a je v zálohách svazku:

```bash
VOL=$(docker volume inspect myucto_app-data --format '{{.Mountpoint}}')
install -d -m 755 "$VOL/log/mail"
postconf -e "maillog_file = $VOL/log/mail/mail.log" maillog_file_permissions=0644
postfix reload
```

Denní rotaci zajistí `logrotate` (`/etc/logrotate.d/postfix-myucto`):

```text
/var/lib/docker/volumes/myucto_app-data/_data/log/mail/mail.log {
    daily
    rotate 90
    dateext
    dateyesterday
    dateformat -%Y-%m-%d
    nocompress
    missingok
    notifempty
    copytruncate
}
```

V `cfg.php` pak `connector` = `postfix` a `path` = `/data/log/mail/mail.log*`. Rotované soubory nesou v názvu den, za který
log je, takže filtr data načte jen potřebné soubory. Chcete-li v přehledu i předmět zprávy, přidejte do Postfixu
`header_checks = regexp:/etc/postfix/header_checks` se řádkem `/^Subject:/ INFO`.

> [!WARNING]
> Uživatelské rozhraní podporuje konektory `hmailserver`, `mailenable` a `postfix`. Pro jiný poštovní server analýzu
> nezapínejte: jeho logy se bez odpovídajícího parseru nenačtou správně.

### 96.16.12 Elektronické podpisy, datová schránka a odesílací brána

Správa elektronických podpisů je na záložce **Certifikáty a elektronické podpisy** ve stránce
`Systém → E-maily a certifikáty` (viz [Elektronické podpisy](99_Elektronicke_podpisy.md)). Konfigurace se skládá ze sady
podpisových profilů a z mapování profilů na jednotlivé výstupy.

`Mzdy → Datová schránka` spravuje přístupy, příchozí zprávy, příjemce, výzvy a odchozí podání právě vybrané firmy. Přehled
všech přihlašovacích metod, ručního inboxu a odeslání je v kapitole [Datová schránka](97_Datova_schranka.md). Globální
registraci externí aplikace spravuje provozovatel v `Mzdy → Odesílací brána ISDS`; popisuje ji kapitola
[Odesílací brána ISDS](98_Odesilaci_brana_ISDS.md). Mzdové formuláře a jejich věcný stav popisuje kapitola
[Podání a hlášení](85_Podani_a_hlaseni.md).

### 96.16.13 Řízený převod z vyhlášky 500 na 504

V nabídce Účetnictví otevřete Převod 500 → 504. Vyberte uzavřené zdrojové období vedené podle
vyhlášky 500 a bezprostředně následující prázdné otevřené období. Původní období musí mít skutečnou
účetní uzávěrku. Převod vytváří počáteční stavy nového období a datovanou změnu účtového rámce.
Výkazy původního období nadále používají původní definice účtů.

Pro každou nabídnutou účetní buňku vyberte cílový účet, hlavní nebo hospodářskou činnost, druh
činnosti a daňový režim. Náhled ukazuje původní středisko, projekt a dimenze. Výsledek zdrojového
období se otevírá na 931, nerozdělené výsledky minulých let na 932. Zisky a ztráty různých buněk se
vzájemně neskrývají ani při celkovém nulovém výsledku.

Zkontrolujte také definice účtů účinné od začátku nového období. Systém zachovává identitu, typ a
nadřazený účet existujícího účtu; názvy a účetní metadata jsou datovaná. Nové cílové účty nevznikají
zpětně v historii. Vyplňte referenci podkladu, vytvořte náhled a po kontrole jej výslovně potvrďte.
Pokud se mezitím účetní podklad změní, vytvořte nový náhled. Při nejistém výsledku přenosu lze
opakovat stejný příkaz jeho nabízenou akcí.

Převod SVJ vyžaduje průkazný podklad pro převzetí jednotek, vlastníků, právních dluhů a krátkodobých
i dlouhodobých záloh. Samotný zůstatek hlavní knihy tyto evidence nenahrazuje. Převod rovněž zastaví
nevyřešené podrozvahové evidence a nativní uzávěrkové zápisy vyžadující navazující převzetí:
saldokontní kurzové převody a jejich storna, otevření skladového uzavření nebo rozpouštění časového
rozlišení drobného majetku. Cenné papíry a účelové fondy vyžadují podklad příslušné evidence.
Zobrazené upozornění uvádí potřebný podklad; nevytváří náhradní evidenci z odhadu.

Dosud nepoužitý převod lze zrušit jeho vlastní akcí po samostatném náhledu. Zrušení odstraní pouze
jeho počáteční zápis a obnoví jeho vlastní změny konfigurace. Původní uzávěrka zůstává zachována.
Pokud již existuje navazující účtování, rozhodnutí o výsledku, párování nebo samostatná změna
konfigurace, zrušení se zablokuje.

Po zrušení převodu lze samostatně vrátit a opravit i původní uzávěrku. Anonymizovaný klon
zachovává zrušený převod jako samostatnou historii včetně původních částek a identit účetních zápisů.
Osobní texty v historických podkladech se anonymizují; novější opravy původní historie se s převodem
nesměšují. Neprůkazný nebo změněný historický podklad klonování zastaví.

### 96.16.14 Odchozí webhooky

Webhook upozorní externí systém na vybrané události vydaných faktur,
přijatých dokladů, skladových dokladů a prodejních objednávek.
Vyžaduje platnou placenou licenci. Každý webhook patří právě jedné firmě.

1. Vyberte firmu a otevřete **Firma → Externí integrace → Webhooky**.
2. Přidejte webhook, zadejte jeho název a veřejnou HTTPS adresu příjemce.
   Vyberte události, které chcete posílat. Odběr událostí vydaných faktur
   můžete omezit na jednu šablonu pravidelné fakturace.
3. Uložte nastavení a podpisový klíč bezpečně uložte na straně příjemce.
   K ověření požadavků použijte stejný klíč.
4. Odešlete test a zkontrolujte historii doručení. Test použije samostatnou
   syntetickou událost bez údajů ze skutečných faktur.

U události úhrady lze volitelně zahrnout i konečné faktury plně kryté
zálohou. Ve výchozím nastavení se posílá plná úhrada vzniklá skutečnou
platbou, včetně skutečné platby zálohové faktury.

Když příjemce neodpoví úspěšně, MyÚčto opakuje doručení s odstupem.
V historii zkontrolujte stav a poslední výsledek. Neúspěšné doručení
můžete zopakovat ručně. Pozastavení ponechá čekající zprávy ve frontě
a vypne odběr nových událostí. Změna výběru událostí nebo filtru zruší
nedokončená doručení podle původního odběru. Pro jinou adresu založte nový webhook.

Nastavení povolených cílů pro celou
instalaci najdete v [§ 5.9.9](05_Po_instalaci.md#599-odchozi-webhooky-na-vlastnim-serveru).
Smlouvu zpráv a ověření podpisu popisuje [§ 103.9.27](103_API.md#103927-odchozi-webhooky).

### 96.16.15 AI a pokladna

V `Firma → Nastavení → AI a pokladna` nastavte postup pro aktuální firmu. Výchozí volba **Ponechat přijaté faktury** zachovává dosavadní import. Pro občasnou práci s hotovostí stačí použít `Peníze → AI účtenky` nebo **Uhradit z pokladny** v seznamu přijatých faktur.

- **Navrhovat VPD pro hotovostní účtenky** otevře kontrolu s návrhem samostatných nákupů. Vystavení potvrdíte ručně.
- **Rozlišovat účtenky a faktury podle platby** umožní navíc zapnout automatické vystavení. Samotná změna režimu nic nezaúčtuje.
- **Navrhovat úhradu hotovostních faktur z pokladny** je samostatná volba. Úhradu faktury vždy potvrdíte.
- **Výchozí korunová pokladna** předvyplní pokladnu pro kontrolu. Můžete ji nechat prázdnou a zvolit až při zpracování.
- **Navrhovat nákladový účet** a **Navrhovat dimenze** využijí údaje dokladu a předchozí nákupy u dodavatele. Při různorodých nákupech u jednoho dodavatele ověřte, zda návrh odpovídá aktuálnímu nákupu.

**Automatické vystavení je ve výchozím stavu vypnuté.** Zapínejte je až po ověření několika ručně potvrzených dávek. Vyžaduje režim rozlišování, výchozí pokladnu a aktivní licenci. Při novém AI importu se může vystavit pouze jednoznačná hotovostní účtenka v Kč s originálem, potvrzením skutečné platby, jistotou způsobu platby alespoň 95 % a platným nákladovým účtem na dokladu. Pouhý návrh účtu z historie dodavatele nestačí. Kontroluje se mimo jiné IČO dodavatele, číslo, datum a částka. Při podezření na duplicitu, schvalování nebo nejasnostech je nutná kontrola. Při vstupu přímo z pokladny, u příchozích dokladů a při opětovném otevření dávky se vždy čeká na potvrzení.

Změny potvrďte tlačítkem **Uložit nastavení pokladny**. Praktický postup popisuje [AI zpracování účtenek](32_Pokladna.md#3291-ai-uctenky-a-hromadna-uhrada-z-pokladny).

## 96.17 Související kapitoly

- [Více dodavatelů z jedné instalace](95_Multi_supplier.md)
- [Elektronické podpisy](99_Elektronicke_podpisy.md)
- [Datová schránka](97_Datova_schranka.md)
- [Odesílací brána ISDS](98_Odesilaci_brana_ISDS.md)
- [Daňové konstanty](100_Danove_konstanty.md)
- [Bezpečnost](101_Bezpecnost.md)
- [Exporty](20_Exporty.md)
