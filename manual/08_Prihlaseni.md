# 8. Přihlášení a uživatelský profil

> Návod, jak se přihlásit (heslem nebo přístupovým klíčem), obnovit zapomenuté
> heslo, nastavit silné ověření, upravit profil a zamknout aplikaci. Pro každého
> uživatele MyÚčta.

## 8.1 Kdy to potřebujete

- Přihlašujete se poprvé nebo po odhlášení.
- Zapomněli jste heslo.
- Chcete přidat přístupový klíč (passkey), zapnout TOTP nebo si vytvořit záložní kódy.
- Chcete změnit jazyk, jméno nebo heslo.
- Odcházíte od počítače a chcete aplikaci zamknout, nebo chcete nastavit
  automatické zamknutí po nečinnosti.
- Aplikace je zamčená a potřebujete ji odemknout.
- Aplikace vás zablokovala po několika neúspěšných pokusech.

## 8.2 Než začnete

- Máte účet, který pro vás založil správce (první účet vzniká v
  [setup wizardu](07_Setup_wizard.md)).
- Pro přihlášení bez hesla musí správce passwordless přihlášení povolit a vy
  musíte mít zaregistrovanou passkey.
- Pro obnovu hesla e-mailem musí mít instalace nastavené SMTP.

## 8.3 Krok za krokem: přihlášení

![Přihlašovací obrazovka](img/04_login.webp)

### 8.3.1 Přístupovým klíčem (bez hesla)

1. Na přihlašovací obrazovce klikněte na **Přihlásit přístupovým klíčem**.
2. V systémovém dialogu vyberte účet a potvrďte otiskem, obličejem, PINem nebo
   jinou metodou zařízení. E-mail ani heslo nezadáváte.

### 8.3.2 E-mailem a heslem

1. Zadejte **E-mail** a **Heslo**.
2. Klikněte na **Přihlásit**.
3. Má-li účet zapnuté silné vícefaktorové ověření, potvrďte passkey nebo zadejte
   kód z autentikátoru (**Ověřovací kód (2FA)**).

### 8.3.3 Účtem organizace (Microsoft Entra ID)

Tlačítko **Přihlásit se přes Microsoft Entra ID** se zobrazí, jen když správce instalace
přihlášení přes Microsoft Entra ID zapnul ([§ 101.6.1](101_Bezpecnost.md#10161-prihlaseni-pres-microsoft-entra-id-spravce)).

1. Poprvé otevřete odkaz z pozvánky, kterou vám poslal správce e-mailem.
   Přihlásíte se u Microsoftu a váš účet v MyÚčto se tím s účtem organizace
   propojí. Odkaz platí 3 dny a jde použít jen jednou. Přihlásit se musíte účtem se stejnou e-mailovou adresou, na kterou pozvánka přišla.
2. Příště klikněte na přihlašovací obrazovce na **Přihlásit se přes Microsoft Entra ID**.
3. Přihlaste se u Microsoftu, včetně ověření, které vaše organizace vyžaduje.
   Výchozně heslo ani kód z autentikátoru v MyÚčto nezadáváte. Pokud správce
   vyžaduje také místní MFA (`skip_mfa = false`), po návratu potvrdíte passkey
   nebo zadáte kód stejně jako při přihlášení heslem.

Propojit účet můžete i sami: **Profil → Propojené účty → Propojit s Microsoft Entra ID**.
Před propojením potvrdíte svou totožnost heslem nebo druhým faktorem.

Propojení účtu i ověření citlivé operace dokončete před zamčením aplikace.
Po ručním nebo automatickém zamčení je potřeba aplikaci odemknout a ověření
zahájit znovu.

Vyžaduje-li instalace přihlášení přes Microsoft, přihlašovací obrazovka nabízí
jen tlačítko Microsoft Entra ID. Heslo se v aplikaci pak nepoužívá vůbec: nezadáváte
ho při přihlášení, nemění se a citlivé operace (například podání EPO, práci
s certifikátem nebo vytvoření API tokenu) potvrdíte novým přihlášením u Microsoftu
v okně, které se otevře nad rozdělanou prací.

### 8.3.4 Účtem Google, Apple nebo Seznam

Tlačítka **Přihlásit se přes Google**, **Přihlásit se přes Apple** a
**Přihlásit se přes Seznam** se zobrazí jen u poskytovatelů, které správce
instalace zapnul.

1. Poprvé si účet propojte: přihlaste se heslem a otevřete **Profil →
   Propojené účty → Propojit s …**, nebo otevřete odkaz z pozvánky od správce.
2. Příště klikněte na přihlašovací obrazovce na tlačítko poskytovatele a
   přihlaste se u něj.
3. Po návratu aplikace ukáže **Přihlašujete se přes …**. Máte-li zapnuté
   vícefaktorové ověření, potvrďte passkey nebo zadejte kód z autentikátoru,
   případně kód z e-mailu. E-mail ani heslo už nezadáváte.

Přihlášení přes Google, Apple nebo Seznam nahrazuje jen heslo, druhý faktor dál ověřuje
MyÚčto. Proto jím nejde potvrzovat citlivé operace a firma ho nemůže vyžadovat
místo hesla. Tlačítkem **Přihlásit se jinak** se vrátíte k běžnému formuláři.
Vyprší-li přihlášení (po zhruba 10 minutách nebo v jiném prohlížeči), začněte
znovu tlačítkem poskytovatele.

**Jak poznáte, že je hotovo:** otevře se [Přehled (dashboard)](10_Prehled.md).

| Pole | Význam |
|---|---|
| Přihlásit přístupovým klíčem | Přihlášení bez e-mailu a hesla; zobrazí se jen při povolení správcem |
| E-mail | Login zadaný při registraci |
| Heslo | Heslo zadané při registraci |
| Zapomenuté heslo? | Odkaz na obnovu, viz [§ 8.4](#84-krok-za-krokem-zapomenute-heslo) |

## 8.4 Krok za krokem: zapomenuté heslo

![Reset hesla](img/04_reset.webp)

1. Na přihlašovací obrazovce klikněte na **Zapomenuté heslo?**.
2. Zadejte e-mail účtu a klikněte na **Poslat odkaz na obnovu**.
3. V e-mailu otevřete odkaz (platí 1 hodinu) a nastavte nové heslo.

**Jak poznáte, že je hotovo:** přihlásíte se novým heslem.

Úspěšná obnova i změna hesla v profilu zneplatní všechny dosud nepoužité
odkazy pro obnovu nebo prvotní nastavení hesla. Starší e-mail už nelze použít.

Nedorazil-li e-mail, zkontrolujte spam a požádejte správce, ať ověří SMTP
(`cfg.php` → `smtp.*`). V krajním případě správce nastaví heslo z CLI, viz
[§ 8.9](#89-kdyz-neco-nejde).

## 8.5 Krok za krokem: silné ověření (passkey, TOTP, záložní kódy)

### 8.5.1 Přidání přístupového klíče

1. V pravém horním rohu klikněte na své jméno a v nabídce zvolte **Přístupové klíče**.
2. Klikněte na **Přidat přístupový klíč**.
3. Zadejte **Název přístupového klíče** (např. Pixel 9).
4. Potvrďte registraci. Podle stavu účtu aplikace vyžádá ověření (viz tabulka v
   [§ 8.10.3](#8103-cerstve-overeni-pri-zmene-passkey)).
5. Nejlépe přidejte dva klíče, případně jeden klíč a aktivní TOTP.

**Jak poznáte, že je hotovo:** klíč je v seznamu s datem vytvoření.

Klíč můžete **Přejmenovat** nebo **Odebrat**. Odebrání je citlivá operace a
potvrzuje se jiným klíčem, nebo TOTP kódem.

Přístupový klíč je uložený jen v zařízení nebo ve správci hesel, kde jste ho
vytvořili (Windows Hello, iCloud Klíčenka, Google Password Manager, 1Password
a podobně). V jiném prohlížeči nebo na jiném počítači fungovat nemusí. Pokud
účet používáte na více počítačích, přidejte klíč na každém z nich, nebo
zapněte TOTP, které funguje všude. U každého klíče vidíte, kdy byl naposledy
použit.

### 8.5.2 Zapnutí TOTP

1. Klikněte vpravo nahoře na své jméno a zvolte **2FA / TOTP**.
2. Klikněte na **Nastavit TOTP**.
3. Naskenujte QR kód v autentikační aplikaci (doporučujeme
   [Proton Authenticator](https://proton.me/authenticator) nebo
   [Ente Auth](https://ente.com/auth/), případně
   [Google Authenticator](https://support.google.com/accounts/answer/1066447) nebo
   [Microsoft Authenticator](https://support.microsoft.com/cs-cz/authenticator/download-microsoft-authenticator);
   funguje i 1Password nebo Bitwarden), případně vložte secret ručně.
4. Zadejte šestimístný kód a klikněte na **Aktivovat TOTP**.

**Jak poznáte, že je hotovo:** stav ukazuje „TOTP je aktivní.“ Při dalším
přihlášení se zeptá na kód.

### 8.5.3 Záložní kódy

1. Klikněte vpravo nahoře na své jméno a zvolte **Přístupové klíče**.
2. V sekci **Záložní kódy** klikněte na **Vygenerovat záložní kódy**.
3. Kódy hned uložte (**Stáhnout jako soubor** nebo **Kopírovat**) mimo počítač,
   ze kterého se přihlašujete.

**Jak poznáte, že je hotovo:** vidíte „Zbývá N z N kódů.“ Kódy se zobrazí jen
při vygenerování, server je podruhé neukáže.

Novou sadu vygeneruje jen skutečný faktor (přístupový klíč nebo TOTP), záložním
kódem to nejde. Když vám zbývají nejvýš tři kódy, aplikace to po přihlášení
ukáže v pruhu nahoře a trvale v profilu s tlačítkem **Vygenerovat nové záložní
kódy**. Pokud po přihlášení záložním kódem zbývají nejvýš tři kódy, přijde vám
navíc e-mail s časem a adresou přihlášení.

### 8.5.4 Přihlášení s druhým faktorem

- Zadáte-li správné heslo, nabídne se jen metoda, kterou účet skutečně má.
- Máte-li passkey i TOTP, můžete místo passkey zvolit **Použít kód z autentikátoru**
  a zadat aktuální šestimístný kód.
- Nemáte-li klíč ani autentikátor, zvolte **Nemám klíč ani autentikátor - použít
  záložní kód** a zadejte jeden ze záložních kódů (každý funguje jen jednou).

### 8.5.5 Když přestane fungovat přístupový klíč

Záložní kód je nouzová cesta dovnitř, ne náhrada klíče. Po přihlášení záložním
kódem aplikace ukáže nahoře červený pruh **Přihlásili jste se záložním kódem.**
s počtem zbývajících kódů. Pruh nejde zavřít, dokud si nezřídíte nový faktor.

1. V pruhu klikněte na **Přidat přístupový klíč** (klíč pro zařízení, které
   právě používáte), nebo na **Zapnout autentikátor (TOTP)**, který funguje na
   všech počítačích.
2. Operaci potvrďte **dalším** záložním kódem. Kód, kterým jste se přihlásili,
   už je spotřebovaný. Formulář pro záložní kód je po přihlášení kódem
   předvybraný.
3. Nový klíč hned ověřte tlačítkem **Vyzkoušet**, TOTP zadáním kódu
   z aplikace.
4. Až nový faktor funguje, klikněte v sekci **Záložní kódy** na **Vygenerovat
   novou sadu** a uložte si ji.
5. Starý nefunkční klíč odeberte. Klíč, který se při přihlašování záložními kódy
   nepoužil déle než 14 dní, aplikace v seznamu označí jako zřejmě nefunkční.

**Jak poznáte, že je hotovo:** červený pruh zmizí a při dalším přihlášení použijete
nový klíč nebo kód z autentikátoru.

Pokud vám nezbývá žádný další záložní kód, nový faktor nemáte čím potvrdit.
Požádejte správce firmy o reset dvoufázového ověření (viz
[101. Bezpečnost](101_Bezpecnost.md)), potom si klíč nebo TOTP zřídíte znovu.

## 8.6 Krok za krokem: změna profilu a hesla

![Můj profil](img/04_profil.webp)

1. Klikněte na své jméno vpravo nahoře a zvolte **Změna hesla**. Otevře se
   stránka **Profil** se záložkami.
2. Vyplňte **Aktuální heslo**, **Nové heslo** a **Potvrzení nového hesla**.
3. Klikněte na **Změnit heslo**.

**Jak poznáte, že je hotovo:** aplikace ohlásí „Heslo úspěšně změněno“. Na tomto
zařízení zůstanete přihlášeni, ostatní přihlášení (mobil, jiný prohlížeč) se z
bezpečnostních důvodů odhlásí.

Stránka **Profil** má tyto záložky:

| Záložka | Význam |
|---|---|
| Změna hesla | Změna stávajícího hesla (vyžaduje původní) |
| 2FA / TOTP | Zobrazit stav a aktivovat pomocí QR a ověřovacího kódu |
| Přístupové klíče | Přidat, pojmenovat, přejmenovat nebo odvolat přístupový klíč; záložní kódy |
| Zámek aplikace | Převzít interval správce nebo zvolit vlastní přísnější interval |
| Klávesové zkratky | Přehled klávesových zkratek |

Jazyk rozhraní přepnete tlačítkem s vlajkou v horní liště. **Jméno** (zobrazuje
se v rozhraní a v logu činnosti) a **Jazyk** účtu (`cs` nebo `en`, používá se
i pro e-mailové šablony) mění správce v `Systém → Uživatelé`.

### 8.6.1 Předvolby zobrazení

Výchozí podobu sekcí a přepínačů na stránkách si nastavíte jednou a platí pro váš
účet na všech zařízeních.

1. Klikněte na své jméno vpravo nahoře a zvolte **Předvolby zobrazení**.
2. Zapněte nebo vypněte požadované volby. Změny se ukládají automaticky.

Bez vlastní předvolby zůstanou sekce Zaúčtování a Dimenze sbalené a náhled PDF se
otevře vedle formuláře. Výkazy se otevřou v Kč se skrytými nulovými účty,
zobrazenými analytikami, průběžným časovým rozlišením a odpisy a rozbaleným
rozpadem odhadu do konce roku.

| Volba | Co ovlivní |
|---|---|
| Rozbalovat sekci Zaúčtování v detailu dokladů | Kontace se na detailu vydané a přijaté faktury a ostatní položky ukáže hned, bez rozkliknutí. Výchozí stav je sbalená sekce. |
| Rozbalovat sekci Dimenze v detailu dokladů | Dimenze hlavičky dokladu jsou na detailu faktury hned vidět. Chybí-li povinná dimenze, sekce se rozbalí vždy. |
| Vystavování dokladů | Pro běžnou fakturu, zálohovou fakturu a dobropis můžete zvlášť zapnout vystavení bez potvrzení. Ve výchozím stavu se aplikace vždy zeptá. Po zapnutí stačí v detailu konceptu kliknout na **Vystavit**. Povinné schválení dokladu i potvrzení hromadného vystavení zůstávají v platnosti. |
| Otevírat náhled automaticky | Náhled originálu (PDF) se v detailu a editoru přijaté a vydané faktury a pokladního dokladu otevře sám. |
| Umístění náhledu | **Vedle formuláře**, nebo **Pod formulářem**. Když se náhled vedle formuláře nevejde, ukáže se pod ním. |
| Výchozí záložka výkazů | Na které záložce se rozvaha a výsledovka otevřou z nabídky: **Výkaz**, nebo **Po účtech** (účet 702 a 710, u vyhlášky 504 průběžný účetní přehled). |
| Jednotky výkazu | V jakých jednotkách (**Kč**, nebo **tis. Kč**) se otevře rozvaha a výsledovka. |
| Skrýt nulové účty, Zobrazit analytiky | Výchozí stav přepínačů v pohledu **Po účtech** rozvahy a výsledovky. |
| Průběžné časové rozlišení a odpisy | Výchozí stav přepínače ve výkazu a v pohledu **Po účtech**. |
| Rozbalovat rozpad odhadu do konce roku | Blok **Odhad do konce roku** ve výkazech ukáže rovnou podrobný rozpad. |

Předvolba určuje jen to, jak se stránka otevře. Když sekci na detailu rozbalíte
nebo sbalíte ručně, případně přepnete jednotky či přepínač na výkazu, předvolba
se nezmění. Náhled originálu si detail a editor pamatují zvlášť pro každou
agendu; změna předvolby náhledu tento zapamatovaný stav přepíše, takže nová
předvolba začne platit všude. Tlačítkem **Obnovit výchozí** vrátíte všechny
volby do původního stavu.

### 8.6.2 Co je nového v aplikaci

Po aktualizaci aplikace se nahoře jednou ukáže pruh s novou verzí. Tlačítkem
**Co je nového** otevřete přehled vydání od nejnovějšího, křížkem pruh skryjete.
Vydání, která přibyla od Vaší poslední návštěvy, mají štítek **Nové** a nejvýš tři
nejnovější z nich jsou rovnou rozbalená. Přehled otevřete kdykoli i z nabídky pod
svým jménem vpravo nahoře, kde číslo ukazuje počet vydání, která jste ještě neviděli.

## 8.7 Krok za krokem: zamknutí a odemknutí aplikace

### 8.7.1 Zamknutí hned

1. Klikněte vpravo nahoře na své jméno a zvolte **Zamknout**.

**Jak poznáte, že je hotovo:** obsah aplikace překryje zamčená obrazovka.

### 8.7.2 Automatické zamknutí po nečinnosti

1. Klikněte vpravo nahoře na své jméno a zvolte **Zámek aplikace**.
2. Zvolte **Použít nastavení správce**, nebo **Vlastní interval** a zadejte počet minut.
3. Klikněte na **Uložit interval**.

**Jak poznáte, že je hotovo:** aplikace potvrdí uložení a po zvolené době
nečinnosti se sama zamkne.

Vlastní kladný interval může být jen kratší nebo stejný jako limit správce.
Pokud správce automatický zámek nevynucuje (`0`), můžete jej pro svůj účet
dobrovolně zapnout v rozsahu 1 až 1440 minut.

### 8.7.3 Odemknutí

1. Na zamčené obrazovce klikněte na **Odemknout přístupovým klíčem** a potvrďte
   systémový dialog. E-mail a heslo znovu zadávat nemusíte.
2. Není-li passkey dostupná, klikněte na **Odhlásit** a přihlaste se znovu
   včetně MFA. Aplikace nejprve bezpečně ukončí zamčenou session.

**Jak poznáte, že je hotovo:** vrátíte se tam, kde jste skončili.

## 8.8 Krok za krokem: odhlášení

1. V pravém horním rohu klikněte na své jméno.
2. V nabídce zvolte **Odhlásit**. Na mobilu je tlačítko **Odhlásit** dole v
   postranním menu.

**Jak poznáte, že je hotovo:** vidíte přihlašovací obrazovku. Session se zruší
okamžitě i na serveru.

Zavřete-li jen okno bez odhlášení, session má absolutní platnost nejvýše
**30 dní**. Během ní se může dříve zamknout po nečinnosti.

## 8.9 Když něco nejde

<!-- cols: 34 30 36 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| Objevila se CAPTCHA | Dosažen práh neúspěšných pokusů pro účet a síť, případně ji vyžádal Turnstile | Vyřešte ji a pokračujte. Hláška „Vyřešte prosím ověření CAPTCHA.“ znamená, že jste ji vynechali |
| „Příliš mnoho pokusů. Zkuste to později.“ | Překročen práh pro účet a síť (výchozí 10 selhání za 15 minut = blok 15 minut) | Počkejte podle hlášky; při opakování požádejte správce o prověření blokace. Samotná změna hesla čítač nemaže |
| E-mail s obnovou hesla nedorazil | Spam nebo nenastavené SMTP | Zkontrolujte spam, správce ověří `smtp.*` v `cfg.php`, v krajním případě nastaví heslo z CLI |
| „Tento prohlížeč přístupové klíče nepodporuje.“ | Prohlížeč nebo zařízení passkey neumí | Použijte e-mail a heslo, kód z autentikátoru, nebo požádejte správce o obnovu MFA |
| „Ověření přístupovým klíčem bylo zrušeno.“ | Zrušili jste systémový dialog | Zkuste to znovu, nebo použijte **Použít kód z autentikátoru** |
| Přišli jste o passkey i autentikátor | Není čím se ověřit | Použijte záložní kód, jinou passkey nebo TOTP, případně správce provede CLI rescue ([101. Bezpečnost](101_Bezpecnost.md)) |
| „Přihlásili jste se záložním kódem.“ | Přístupový klíč nebo autentikátor zřejmě nefunguje | Přidejte nový klíč nebo zapněte TOTP a potvrďte to dalším záložním kódem, viz [§ 8.5.5](#855-kdyz-prestane-fungovat-pristupovy-klic) |
| Klíč na jiném počítači nefunguje | Klíč je uložený jen v zařízení nebo správci hesel, kde vznikl | Přidejte klíč i na tomto počítači, nebo zapněte TOTP |
| „Další záložní kód už nemáte.“ | Všechny kódy jsou spotřebované | Požádejte správce firmy o reset dvoufázového ověření |
| Aplikace se opakovaně přepíná mezi úvodní stránkou a přihlášením | Service worker z jiné aplikace na stejné adrese | V nástrojích prohlížeče pro vývojáře zvolte Application → Storage → Clear site data a přihlaste se znovu |
| „Tuto session nelze odemknout přístupovým klíčem.“ | Účet nemá passkey | Klikněte na **Odhlásit** a přihlaste se znovu |
| Po zamknutí zmizel rozepsaný formulář | Android ukončil stránku v paměti | Neuložené změny se ztratily. Před zamčením ukládejte rozpracovanou práci |

## 8.10 Podrobnosti a pravidla

### 8.10.1 Brute-force ochrana

Výchozí prahy jsou **5 neúspěšných pokusů za 5 minut** pro CAPTCHA,
**10 selhání za 15 minut** pro blokaci na 15 minut a **30 selhání za hodinu**
pro blokaci na 24 hodin. Čítač se váže na kombinaci účtu a sítě
(/24 u IPv4, /64 u IPv6), ne na samotnou IP. Turnstile může ověření
vyžádat i nezávisle na prahu. Při blokaci vznikne záznam v auditu,
přihlašovací brána sama e-mailové upozornění neposílá.

Zapomenete-li heslo a omylem se 5× spletete, CAPTCHA se objeví: vyřešte ji a
pokračujte. Pokud se zablokujete, počkejte podle hlášky nebo požádejte
správce o prověření aktivního čítače. Obnova zapomenutého hesla a odblokování
jsou samostatné úkony.

### 8.10.2 Vícefaktorové ověření

Passkey lze použít přímo k přihlášení bez e-mailu a hesla, pokud tuto možnost
povolil správce, nebo jako silný druhý krok po zadání e-mailu a hesla.
Systémový dialog zařízení může použít otisk prstu, obličej, PIN, gesto, heslo
zařízení nebo externí bezpečnostní klíč. MyÚčto konkrétní metodu nevybírá a
biometrická data nikdy nedostane.

Druhý krok nabízí pouze metody, které účet skutečně má. Vybírá je server až po
ověření hesla. Účtu bez zaregistrované passkey se tedy passkey nenabídne a při
jediné dostupné metodě se rovnou zobrazí pole pro kód, bez mezikroku s výběrem.
Tlačítko **Přihlásit přístupovým klíčem** patří k prvnímu kroku (nahrazuje
e-mail a heslo), takže po odeslání hesla zmizí.

Zrušení systémového dialogu passkey TOTP samo nespustí.

Pro případ, že přijdete o passkey i autentikátor, si vygenerujte záložní kódy
(viz [§ 8.5.3](#853-zalozni-kody)). Obnova přístupu jde také jinou passkey, TOTP
nebo administrátorským CLI rescue. Podrobnosti jsou v
[101. Bezpečnost](101_Bezpecnost.md).

### 8.10.3 Čerstvé ověření při změně passkey

Přidání nebo odvolání passkey vyžaduje čerstvé ověření existujícím silným
faktorem, a to podle toho, co účet zrovna má:

| Stav účtu | Co registrace vyžádá |
|---|---|
| Žádný silný faktor | Aktuální heslo |
| Aktivní TOTP, zatím žádná passkey | **Povinně kód z autentikátoru**, jiný silný faktor k ověření neexistuje |
| Alespoň jedna passkey | Potvrzení existující passkey; kód z autentikátoru je volitelná alternativa |
| Klíč nefunguje | Další záložní kód (**Klíč nefunguje? Použít záložní kód**); platí pro přidání klíče, jeho odebrání i zapnutí TOTP |

### 8.10.4 E-maily o hesle ve spravované instalaci

Ve spravované instalaci posílá obnovu hesla, pozvánku k nastavení hesla a
přihlašovací kódy systém pod odesílatelem nastaveným provozovatelem hostingu.
Tyto zprávy nepřebírají firemní odesílací profil, logo ani kontaktní patičku a
neobsahují hlavičku Reply-To. Odesílání faktur nadále používá firemní nastavení.
Ve vlastní (self-hosted) instalaci se i u systémových zpráv používá nastavený
firemní profil a jeho obvyklé náhradní hodnoty.

### 8.10.5 Zámek aplikace

Zámek je uložený na serveru: nejde jen o překryv obrazovky a zamčená session
nemůže číst ani měnit business data přes API.

Zámek zachová rozepsaný formulář pouze po dobu, kdy prohlížeč drží stránku
v paměti. Pokud Android stránku ukončí, neuložené změny se ztratí. Webová PWA
také nedokáže garantovat zákaz screenshotu ani skrytí náhledu v Android Recents.

## 8.11 Související kapitoly

- [První spuštění (setup wizard)](07_Setup_wizard.md)
- [Přehled (dashboard)](10_Prehled.md)
- [Bezpečnost](101_Bezpecnost.md)
- [Řešení problémů](999_Reseni_problemu.md)
