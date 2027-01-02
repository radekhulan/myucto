# 43. Daň z příjmů (DPFO / DPPO)

> Návod, jak z účetních dat sestavit roční přiznání k dani z příjmů, zkontrolovat
> ho a stáhnout XML pro EPO. Pro OSVČ (DPFO, formulář DPFDP7) i pro s.r.o. a a.s.
> (DPPO, formuláře DPPDP9 a DPPD10) a pro účetní, která za ně přiznání připravuje.

**DPPO za rok 2026.** MyÚčto vybírá podle začátku a konce období [strukturu EPO](https://adisspr.mfcr.cz/dpr/adis/idpr_pub/epo2_info/popis_struktury_seznam.faces).
Pro rok 2026 a části období roku 2027 používá **DPPD10 (vzor 37)**, pro podporovaná
starší období od roku 2021 **DPPDP9**. Hospodářský rok začínající v roce 2025
a končící v roce 2026 obvykle zůstává na DPPDP9. Starší finální soubor se
při stažení nemění. Pokud byl za rok 2026 vytvořen na DPPDP9, před podáním
vraťte přiznání do konceptu, zkontrolujte výpočet a znovu finalizujte.
U podaných přiznání zachovejte archiv a před opravou zvolte správný druh přiznání.

Upravte rozpis nákladů v tabulce A podle účtových skupin. Při samostatném základu
daně zkontrolujte ř. 130, dopočítejte ř. 331 až 335 a ověřte výslednou daň
i doplatek. Při změně daňové ztráty doplňte ř. 4 až 6 IV. oddílu.

Životní cyklus finálního XML, potvrzení podání a porovnání proti podanému souboru
shrnuje samostatná kapitola [Archiv podání a daňová
rekonciliace](49_Archiv_podani_a_rekonciliace.md).

## 43.1 Kdy to potřebujete

- Končí rok nebo zdaňovací období a potřebujete roční přiznání k dani z příjmů.
- Jste OSVČ a potřebujete spolu s přiznáním i přehledy pojistného pro ČSSZ a zdravotní pojišťovnu.
- Chcete znát odhad daně před uzávěrkou nebo plánované zálohy na další období.
- Zjistili jste chybu v podaném přiznání a potřebujete opravné nebo dodatečné.
- Máte podané přiznání z jiného programu a chcete ho porovnat s účetnictvím nebo převzít jeho vstupy.
- Platíte nerezidentovi licenční poplatek, dividendu nebo úrok a musíte podat oznámení do zahraničí.
- Chcete vyloučit z daně z příjmů osvobozený příjem nebo přefakturaci.

<!-- cols: 26 40 34 -->
| Kdy | Co udělat | Kde v aplikaci |
|---|---|---|
| po uzavření roku | Sestavit přiznání, projít kontroly, uzamknout, stáhnout XML a podat | `Daně → Daň z příjmů` |
| 1. 4. následujícího roku | Podat přiznání FO (bez poradce) a PO (řádně, podle účetního období) | viz [§ 43.11.17](#431117-terminy-podani) |
| 1. 5. (v roce 2026 4. 5.) | Podat přiznání FO elektronicky | `Daně → EPO podání a archív` |
| 1. 7. | Podat přiznání se zastoupením daňovým poradcem nebo advokátem, u PO i s povinným auditem | viz [§ 43.11.17](#431117-terminy-podani) |
| měsíc po lhůtě k přiznání | Podat přehledy pojistného OSVČ | karta **Export**, část **Pojistné OSVČ (Přehledy)** |
| po finalizaci řádného přiznání | Vygenerovat zálohy na příští rok a párovat platby | karta **Zálohy na daň a pojistné** |
| při každé platbě nerezidentovi | Podat oznámení podle § 38da, případně hlášení podle § 38e | `Daně → Příjmy do zahraničí` |

## 43.2 Než začnete

- Mějte zaúčtované doklady a uzavřené nebo schválené účetní období roku (u DPPO). U DPFO z daňové evidence se skutečnými výdaji dokončete roční uzávěrku (viz [Daňová evidence](74_Danova_evidence.md#7499-rocni-uzaverka-danove-evidence)). Při výdajích procentem z příjmů se uzávěrka nevyžaduje a tabulka majetku a dluhů podle § 7b se do přiznání neposílá: daňová evidence a výdajový paušál se v přiznání vylučují.
- U DPPO dokončete účetní závěrku (viz [Účetní závěrka](72_Uzaverka.md)).
- U účtů nákladů mějte na účtovém rozvrhu správně nastavenou daňovou uznatelnost (viz [Účtová osnova](66_Ucetni_osnova.md)).
- V `Nastavení → Daně a účetnictví` zkontrolujte část **Přiznání k dani z příjmů - povaha poplatníka**. Výchozí hodnoty odpovídají běžné firmě a OSVČ, takže je ponechte, pokud se vás netýkají (viz [§ 43.11.10](#431110-situace-ktere-aplikace-v-priznani-neumi)).
- U OSVČ můžete v `Nastavení → Daně a účetnictví`, části **Osobní údaje podnikatele**, doplnit titul, jméno a příjmení. Titul je nepovinný; použije se také v XML přiznání DPFO a v XML přehledu pro ČSSZ.
- Chcete-li prodloužení lhůty, vyplňte zastoupení daňovým poradcem v `Nastavení → Daně a účetnictví`, část **Zastoupení a podepisující osoba**.
- Pro párování záloh potřebujete naimportované bankovní výpisy.
- Pro stažení XML a PDF potřebujete oprávnění k exportu výkazů.

> [!WARNING]
> Výpočty jsou pomůckou pro poplatníka a účetní. Sazby, minima a limity se každý rok mění. Před podáním hodnoty ověřte a případně konzultujte s daňovým poradcem. Vygenerované XML se ověřuje proti oficiálnímu XSD schématu finanční správy a archivuje.

DPPO pro účetní rámec 504 vychází z potvrzeného právního profilu a daňového
posouzení konkrétního účetního období. Aplikace samostatně ukazuje dostupnost
výpočtu, finalizace, XML a podání. Pro rok 2026 používá DPPD10.
Správce firmy musí akceptovat výpočet pro tuto verzi formuláře. Předchozí souhlas
pro DPPDP9 se nepřenáší. V části **Dostupné operace přiznání** zkontrolujte
podmínky finalizace. Historická období s rámcem 500 zůstávají
dostupná i po změně současného rámce firmy. Rozhoduje rámec příslušného období.

## 43.3 Krok za krokem: sestavení a podání přiznání

1. Otevřete `Daně → Daň z příjmů`.
2. Nahoře zvolte **DPFO** nebo **DPPO** (nabízí se jen typ odpovídající vaší firmě), druh **Řádné** a rok. Vedle roku vidíte zdaňovací období a stav **Rozpracováno** nebo **Finální**.
3. Prohlédněte si upozornění nad kartami: **Situace, které aplikace v přiznání neumí** a **Předfinalizační kontrola**. Nález si přečtěte a vyřešte nebo ověřte (viz [§ 43.10](#4310-kdyz-neco-nejde)).
4. Na kartě **Podklady** zkontrolujte načtená data. U DPPO je to výsledek hospodaření, nedaňové náklady, rozdíl odpisů a vyřazený majetek. U DPFO příjmy a výdaje § 7, případně činnosti.
5. Na kartě **Úpravy a odpočty** doplňte ruční položky, které systém nezná: ztrátu, dary, odečty, slevy, zálohy, příjmy podle § 6, § 8 až § 10 (u DPFO). Klikněte na **Uložit**.
6. Na kartě **Náhled přiznání** projděte řádky formuláře (číslo řádku, popis, hodnota, zdroj), **celkovou daň** a **doplatek nebo přeplatek**. U DPPO uvidíte i předpis záloh na další období.
7. Klikněte na **Uzamknout (finální)**. Tím se zmrazí snímek vypočtených řádků.
8. Na kartě **Export** klikněte na **Stáhnout XML**. XML se ověří proti XSD a uloží do archivu.
9. Soubor nahrajte na [mojedane.gov.cz](https://mojedane.gov.cz) přes „Načtení souboru" nebo ho předejte do předvyplněného formuláře EPO z archivu podání a podání odešlete.
10. Přetáhněte do archivu odeslané XML a potvrzení a záznam označte jako podaný (viz [Archiv podání](49_Archiv_podani_a_rekonciliace.md)).

**Jak poznáte, že je hotovo:** Přiznání má stav **Finální**, v `Daně → EPO podání a archív` je záznam s XML a máte uložené potvrzení z portálu.

> [!TIP]
> Chcete-li přiznání zkontrolovat s účetní, klikněte na **PDF sestava**. Je to pracovní sestava, ne tiskopis pro finanční úřad. Nic se tím neuzamyká ani neukládá do archivu.

K dispozici je i **Pracovní XML** pro rozpracované přiznání. Nearchivuje se a není určeno k podání. Podrobnosti o kartách a exportu jsou v [§ 43.11.1](#43111-karty-a-stavy-priznani) a [§ 43.11.5](#43115-export).

Rozpracované přiznání se ukládá. Uzamčené přiznání lze znovu **Odemknout**. Souběžnou editaci chrání verzování: při konfliktu se stránka znovu načte.

## 43.4 Krok za krokem: opravné nebo dodatečné přiznání

Použijte, když potřebujete změnit už podané přiznání (§ 141 daňového řádu).

1. Otevřete `Daně → Daň z příjmů` a zvolte typ a rok.
2. V přepínači nahoře zvolte **Opravné** (před uplynutím lhůty k podání, jen jedno) nebo **Dodatečné** (po lhůtě). Každý druh je samostatný záznam za totéž období.
3. U dodatečného se pod přepínačem zobrazí výběr pořadí **Dodatečné č. N**. Další dodatečné založíte tlačítkem **Nové dodatečné**. Časová osa ukazuje dosavadní podání za období se stavem a datem.
4. Údaje z předchozího přiznání (dary, odečty, ruční úpravy, zálohy) jsou převzaté a stránka uvádí odkud. Upravte jen to, co se mění.
5. Zkontrolujte předvyplněnou **Poslední známou daň** a podle potřeby ji přepište. Vyplňte **Datum zjištění** a **Důvody podání**.
6. Dokončete podklady, úpravy a náhled jako u řádného přiznání, uzamkněte a stáhněte XML (viz [§ 43.3](#433-krok-za-krokem-sestaveni-a-podani-priznani)).

**Jak poznáte, že je hotovo:** V náhledu je přehled **Dodatečné přiznání - přehled** s nově zjištěnou daní, poslední známou daní a rozdílem a záznam v archivu je označený jako podaný.

Pravidla výpočtu poslední známé daně jsou v [§ 43.11.13](#431113-opravne-a-dodatecne-priznani-141-dr).

## 43.5 Krok za krokem: zálohy na daň a pojistné

1. Finalizujte řádné přiznání za rok (viz [§ 43.3](#433-krok-za-krokem-sestaveni-a-podani-priznani)).
2. Otevřete kartu **Zálohy na daň a pojistné**. Předpisy záloh na příští rok se založí automaticky, případně je vyvoláte tlačítkem **Vygenerovat předpisy**. Aplikace ohlásí rok a počet předpisů. Uvidíte je, když na tento rok přepnete a na kartě kliknete na **Spočítat**; u právnické osoby jsou i v přehledu na kartě **Rozhodnutí FÚ o zálohách**. Zálohy pro rok bez finalizace minulého přiznání vytvoříte tlačítkem v části **Zálohy pro tento rok**.
3. Změnil-li výši záloh finanční úřad rozhodnutím, zadejte ho na kartě **Rozhodnutí FÚ o zálohách** (viz [§ 43.11.8](#43118-zalohy-na-dan-a-pojistne)).
4. Po úhradě záloh klikněte na **Spárovat platby**. Aplikace v bankovních výpisech najde odchozí úhrady, označí předpisy jako zaplacené a předvyplní zaplacené zálohy do rozpracovaného přiznání nebo přehledu daného roku.
5. Platbu, kterou párování nenašlo, potvrďte ručně tlačítkem **Potvrdit úhradu** u předpisu a zadejte skutečně zaplacenou částku a den. Všechny v předepsané výši najednou potvrdíte tlačítkem **Vše zaplaceno**.

**Jak poznáte, že je hotovo:** Předpisy mají stav **Zaplaceno** nebo **Uhrazeno**. Nejbližší splatnosti vidíte také na widgetu **Nadcházející zálohy na daň a pojistné** na Přehledu.

> [!TIP]
> Zálohy se nepárují na doklady, jen na bankovní pohyby. Bez naimportovaných výpisů je nespárujete.

## 43.6 Krok za krokem: pojistné OSVČ

1. V `Daně → Daň z příjmů` zvolte **DPFO** a rok.
2. Otevřete kartu **Export** a v části **Pojistné OSVČ (Přehledy)** klikněte na **Spočítat** (po změně podkladů na **Přepočítat**).
3. Zkontrolujte u sociálního (ČSSZ) a zdravotního pojištění vyměřovací základ, pojistné, doplatek po zálohách, **novou měsíční zálohu** a případně nemocenské. Nová sociální záloha se počítá jako 55 % základu § 7 vydělených počtem měsíců výkonu činnosti a nesmí klesnout pod minimum roku, ve kterém ji budete platit (u přehledu za 2026 je to 5 281 Kč pro hlavní činnost).
4. Stáhněte výstup: **Stáhnout PDF přehledů** (souhrnná pomůcka), **Stáhnout XML ČSSZ** (validovaná datová věta za rok 2025 nebo 2026, každý rok ve své verzi ČSSZ) nebo **Přehled pro ZP** (PDF ve struktuře oficiálního formuláře). Pojišťovnu podle kódu a číslo pojištěnce aplikace bere z **Nastavení firmy**.
5. XML nahrajte na ePortál ČSSZ nebo do datové schránky. Přehled pro zdravotní pojišťovnu přepište do formuláře pojišťovny.

**Jak poznáte, že je hotovo:** Máte odeslaný přehled pro ČSSZ i pro zdravotní pojišťovnu a v bance nastavenou novou měsíční zálohu.

> [!WARNING]
> XML ČSSZ umí jen jeden režim hlavní nebo vedlejší činnosti na celý rok. Při změně režimu, přerušení činnosti, zaměstnání nebo nové OSVČ údaje ručně dokončete (viz [§ 43.11.16](#431116-pojistne-osvc-dulezita-omezeni)).

## 43.7 Krok za krokem: kontrola proti podanému DPPO a převzetí vstupů

Použijte u firmy převedené z jiného programu nebo od účetní kanceláře, která má podaná přiznání za minulé roky.

1. Otevřete `Daně → Daň z příjmů`, zvolte **DPPO** a rok, který chcete porovnat.
2. Na kartě **Export** v části **Rekonciliace proti podanému přiznání** vyberte soubor s XML skutečně podaného přiznání DPPDP9 nebo DPPD10.
3. Klikněte na **Porovnat**. Uvidíte shody, rozdíly a hodnoty přítomné jen v podaném souboru. Uložené údaje přiznání
   neziskové organizace, které už neplatí, porovnání vynechá stejně jako rozpracované přiznání a vypíše je v upozornění.
   Odečet ztráty, ke kterému jen nejde sestavit příloha ztrát, dál používá. Pod řádky II. oddílu je
   zvlášť **tabulka B přílohy č. 1** (odpisy podle odpisových skupin, fotovoltaika § 30b, nehmotný majetek). Rozdíl v ní
   opravíte na kartě majetku: odpisová skupina, příznak fotovoltaiky § 30b, datum pořízení nehmotného majetku.
   Příznak fotovoltaiky jde změnit kdykoli. Odpisová skupina je po prvním potvrzeném daňovém odpisu zamčená a datum
   pořízení po zařazení do užívání (viz [§ 28.12.3](28_Majetek.md#28123-zamky-po-zarazeni-a-potvrzeni)); u karty
   s převzatým odpisovým plánem je zamčená celá běžná editace. Chybu z převodu proto opravte takto:
   - Karta má potvrzené odpisy jen v otevřeném období: v plánu odpisů smažte zaúčtované roky od posledního
     (viz [§ 28.5](28_Majetek.md#285-krok-za-krokem-zkontrolovat-plan-odpisu)), opravte skupinu a roky zaúčtujte znovu.
   - Chybné datum pořízení nebo převzatý odpisový plán: smažte zaúčtované roky, kartu smažte (smazat jde jen karta
     bez potvrzených odpisů) a založte ji znovu jako historický majetek se správnými údaji
     (viz [§ 28.3.3](28_Majetek.md#2833-historicky-majetek-prevzaty-z-jineho-programu)).
   - Leží-li potvrzené odpisy v uzavřeném období, smazat je půjde až po jeho znovuotevření.
4. Chcete-li převzít vstupy, klikněte na **Náhled převzetí do vstupů** a zkontrolujte navržené vstupy.
   Po změně souboru, roku nebo druhu přiznání otevřete nový náhled. Pokud mezitím někdo upravil koncept,
   převzetí se zastaví. Zkontrolujte načtenou verzi a spusťte náhled znovu.
5. Klikněte na **Převzít do vstupů přiznání** a potvrďte případné přepsání ručních položek.
6. Roky převádějte od nejstaršího.

**Jak poznáte, že je hotovo:** Aplikace potvrdí, že vstupy přiznání byly převzaty. Řádky ze vstupů pak sedí na podání a případné rozdíly zbývají jen na řádcích spočtených z účetnictví.

Pravidla převzetí a hromadný převod více let jsou v [§ 43.11.14](#431114-prevzeti-podaneho-dppo-do-vstupu-priznani).

## 43.8 Krok za krokem: osvobozený příjem a přefakturace

Použijte u vydaných dokladů, které nejsou základem daně z příjmů (osvobozený prodej movité věci, přefakturace).

1. Otevřete vydanou fakturu v editoru.
2. Zaškrtněte **Osvobozeno od daně z příjmů** a volitelně doplňte důvod.
3. Fakturu uložte.

**Jak poznáte, že je hotovo:** Částka je ve výkazech a v optimalizátoru vedena odděleně jako osvobozená. V přiznání DPH a v obratu zůstává beze změny.

Pravidla jsou v [§ 43.11.12](#431112-prijem-mimo-zaklad-dane-z-prijmu-osvobozeny-prefakturace).

## 43.9 Krok za krokem: oznámení o příjmech do zahraničí

1. Otevřete `Daně → Příjmy do zahraničí`. Tiskopisy najdete také v archivu podání ve složce **Příjmy nerezidentů**.
2. Zvolte tiskopis: oznámení podle § 38da, nebo hlášení podle § 38e.
3. Vyplňte poplatníka (typ, jméno nebo název, daňovou identifikaci ve státě rezidence, adresu, stát rezidence) a údaje o příjmu. Údaje se zadávají ručně.
4. Klikněte na **Vygenerovat a stáhnout XML**. Podání se uloží do archivu a stáhne.
5. Pokračujte jako u ostatních písemností EPO (viz [Archiv podání](49_Archiv_podani_a_rekonciliace.md)).

**Jak poznáte, že je hotovo:** Podání je v archivu ve složce **Příjmy nerezidentů** a po odeslání ho označíte jako podané.

> [!WARNING]
> Ani jedna z těchto písemností není mzdové podání. Týkají se plateb do zahraničí, typicky licenčních poplatků, dividend, úroků nebo odměn za služby. Podrobnosti a omezení jsou v [§ 43.11.18](#431118-oznameni-o-prijmech-plynoucich-do-zahranici-a-zajisteni-dane).

## 43.10 Když něco nejde

<!-- cols: 30 34 36 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| Panel **Situace, které aplikace v přiznání neumí** s varováním | Povaha poplatníka nebo data zasahují do případu, který aplikace nepodporuje | Přečtěte si, **co s tím**, a daný údaj dokončete v EPO ručně. Finalizace i export zůstávají povolené. Co v přiznání chybí, říká [§ 43.11.19](#431119-rozsah-a-co-aplikace-vedome-nepodporuje). |
| Panel **Předfinalizační kontrola** s upozorněním | Kontrola našla nesoulad (odpisy, dary, výsledek hospodaření, období, DPH) | Otevřete rozpad u problému a opravte podklady, případně nález ověřte (viz [§ 43.11.9](#43119-predfinalizacni-kontrola)) |
| Přiznání DPPO nejde finalizovat, předfinalizační kontrola hlásí **Účetní vyhláška závěrky** | Firma v daném roce nevedla podvojné účetnictví a v nastavení má uloženou vyhlášku 501, 502, 503, 325 nebo 410. Aplikace umí výkazy jen podle vyhlášky 500, XML by proto nevydala. | Je-li vyhláška zadaná omylem, opravte ji v `Nastavení → Daně a účetnictví`, část **Přiznání k dani z příjmů - povaha poplatníka**, a přiznání finalizujte. Jinak ho podejte v EPO. |
| Přiznání neziskové organizace (vyhláška 504) nejde finalizovat, předfinalizační kontrola hlásí **Příloha účetní závěrky 504** | Příloha v účetní závěrce nemá vyplněné všechny části. Otevřete ji tlačítkem **Doplnit přílohu**, u částí, které se vás netýkají, to uveďte, nebo k přiznání nahrajte vlastní PDF přílohy. |
| Finalizované DPPO nejde stáhnout, hláška o účetní vyhlášce nebo účetním rámci | Vyhláška, účetní rámec nebo režim firmy se od finalizace změnily, nebo přiznání vzniklo dřív, než kontrola vyhlášky finalizaci zastavila. | Opravte vyhlášku v `Nastavení → Daně a účetnictví` a XML stáhněte znovu. Po změně rámce nebo režimu přiznání vraťte do rozpracovaného stavu a finalizujte znovu. |
| Varování, že chybí finanční úřad nebo že kód není v číselníku EPO | V nastavení firmy není vyplněn platný kód FÚ, nebo pracoviště patří jinému úřadu | Opravte ho v `Nastavení → Daně a účetnictví` |
| Varování, že dary pod 2 000 Kč se neodečtou | Dar pod zákonnou hranicí systém vyloučí | Ověřte položky darů |
| Varování o daňové ztrátě k převodu | Ztráta se uplatní až v dalších obdobích | Zkontrolujte přehled **Daňové ztráty** na kartě **Úpravy a odpočty** |
| Pracovní XML bylo staženo s obsahovými nesrovnalostmi | Podklady jsou neúplné nebo nesouhlasí | Zkontrolujte podklady a uvedená upozornění před podáním |
| XML bylo staženo, ale neprošlo kontrolou schématu | Údaje jsou chybné | Opravte chyby uvedené u exportu. U archivovaných souborů je najdete také v archivu podání. |
| Není vybrán druh příjmu § 10 | Druh příjmu je povinný, finanční úřad podání vytkne | Vyberte druh příjmu v kartě **Úpravy a odpočty** |
| Zálohy se nespárovaly | Chybí výpis, nesedí variabilní symbol, částka nebo datum | Naimportujte výpis nebo potvrďte úhradu ručně |
| Přiznání je uzamčené, nelze upravit | Je ve stavu **Finální** | Klikněte na **Odemknout** |
| Databáze nepřijala tak velké přiznání | Přiznání s PDF přesahuje limit příkazu v databázi | Přiložte menší PDF, nebo správce zvýší `max_allowed_packet` alespoň na 64 MB |
| Tlačítko pro stažení XML nebo PDF chybí | Chybí oprávnění k exportu výkazů | Požádejte správce firmy o oprávnění |

## 43.11 Podrobnosti a pravidla

### 43.11.1 Karty a stavy přiznání

Stránka vede od podkladů k exportu v kartách **Podklady**, **Úpravy a odpočty**, **Náhled přiznání** a **Export**. K nim přistupují karty **Zálohy na daň a pojistné** a **Rozhodnutí FÚ o zálohách**. Rozpracované přiznání se ukládá (stav **Rozpracováno**), po dokončení jde **Uzamknout (finální)**, čímž se zmrazí snímek vypočtených řádků. Uzamčené přiznání lze **Odemknout**. Souběžnou editaci chrání verzování, při konfliktu se stránka znovu načte.

### 43.11.2 Podklady

Automaticky načtená data ze systému:

- **DPPO:** výsledek hospodaření (Σ výnosy − Σ náklady mimo daň z příjmů, **bez uzávěrkových
   zápisů**), daňově **neuznatelné náklady dle § 25** (účty označené v osnově), **rozdíl
   daňových a účetních odpisů** a **daňová zůstatková cena vyřazeného majetku** (§ 24/§ 25).
- **DPFO:** dílčí základ **§ 7** - příjmy a výdaje z **kasové báze** (daňová evidence) nebo
  **výdajovým paušálem**. Každá činnost má vlastní název, CZ-NACE, sazbu a příjmy;
  příjmy činností musí přesně navazovat na příjem deníku. Zákonný strop se u činností
  se stejnou paušální sazbou uplatní jednou za celou skupinu a výdaj se mezi ně
  poměrně rozdělí. **Fyzická osoba s podvojným
  účetnictvím** má § 7 odvozený z **výsledku hospodaření** deníku (výnosy − náklady, § 23/2);
  mimoúčetní úpravy základu (nedaňové náklady, rozdíl odpisů) je nutné případně doplnit ručně.
  Nemáte-li v roce žádné příjmy ani výdaje § 7 (například paušalista bez tržeb), XML
  Přílohu č. 1 nepřikládá a ř. 37 nechává prázdný: přílohy bez věcné náplně se podle
  pokynů k přiznání nepřikládají.
  Osobní odpočty (§ 15), měsíční nároky na děti a manžela/manželku, invalidita,
  ZTP/P a měsíční režim OSVČ se spravují přímo v daňovém profilu. U dítěte se
  eviduje identita, pořadí, oprávněné měsíce a ZTP/P; neúplný nárok vyvolá varování.

### 43.11.3 Úpravy a odpočty

Ruční položky, které systém nezná a které **přežijí mezi sezeními**:

- **DPPO:** odečet ztráty minulých let (§ 34), dary (§ 20/8) - buď souhrnně, nebo **položkově**
  (dary v hodnotě pod **2 000 Kč** se dle § 20/8 neodečtou a systém je vyloučí), **odečet na
  podporu výzkumu a vývoje** (§ 34/4, ř. 242) a **na podporu odborného vzdělávání** (§ 34/4,
  ř. 243), přepočtený počet zaměstnanců se zdravotním postižením (sleva § 35), **sleva za
  zastavené exekuce (§ 35 odst. 4)**, zaplacené zálohy na daň a volné položky § 23
  zvyšující/snižující základ.
- **DPFO:** příjmy a sražené zálohy ze **závislé činnosti (§ 6)**, dílčí základy **§ 8/§ 9**
  a položkové druhy příjmů **§ 10** (výdaj se u každého druhu omezí jeho příjmem),
  (kapitál, nájem, ostatní), **samostatný základ daně (§ 16a)**, **odečet daňové ztráty minulých
  let (§ 34)** - uplatní se max do výše úhrnu § 7-§ 10 (ř. 41), zaplacené zálohy na daň i na
  **pojistné** (sociální/zdravotní).

#### Odečty § 34 odst. 4 (DPPO)

Výši odečtu na **výzkum a vývoj** ani na **odborné vzdělávání** systém z účetnictví spočítat
nemůže - plyne z projektu výzkumu a vývoje, resp. z evidence odborného vzdělávání. Zadává ji
poplatník a systém hlídá **pořadí a strop**: odborné vzdělávání se odečítá až od základu
sníženého o ztrátu a o odečet na výzkum a vývoj, limit darů § 20/8 se počítá až ze základu
sníženého podle § 34. V ručních vstupech rozbalte **Tabulka F a odpočtový celek**.
Pro každý nárok uveďte počátek a konec období vzniku, původní částku, dřívější
a nynější čerpání. U zaniklého zbytku zaškrtněte **Nárok na zbytek zanikl**.
Přes **Přenést součet do přiznání** srovnejte čerpání s ř. 242 nebo 243.
Rozpis musí sedět na vypočtený ř. 242 nebo 243. Je-li základ daně nižší, aplikace
u tabulky ukáže vypočtenou částku a sloupec **Uplatněno nyní** podle ní upravte.
Starší přiznání se samotnou částkou rozpis automaticky nedoplní. Před podáním
zkontrolujte i nevyužité nároky, jejich lhůty a případná zkrácená období.
DPPD10 má pro každý druh šest řádků a součet na sedmém, DPPDP9 čtyři a součet na pátém.

U odpočtového celku vyplňte údaje nejvýše postavené ovládající osoby včetně
dvoupísmenného kódu státu a případného identifikátoru. Do výdajů zadejte částku
před násobením 150 %. Za celý odpočtový celek ověřte společný limit 50 mil. Kč
za období končící ve stejném kalendářním roce, aplikace ho hlídá u každé osoby
zvlášť. Celek má jednu ovládající osobu (§ 34aa odst. 1), víc osob proto uvádí
jen společně ovládaný poplatník, jehož výdaje se dělí mezi více celků
(§ 34a odst. 4). Přesáhne-li součet za všechny celky 50 mil. Kč, aplikace upozorní.
MyÚčto nemá údaje ostatních členů.

Mimo odpočtový celek aplikace limit nepočítá, do ř. 242 zadejte už hotový odpočet
z projektové evidence: 150 % výdajů do limitu a 100 % výdajů nad něj. Limit 50 mil. Kč
platí pro období dlouhé 12 měsíců. U kratšího nebo delšího období ho vynásobte počtem dnů
období děleným 365, podíl zaokrouhlete na 4 desetinná místa (§ 34a odst. 5). Období od
1. 1. do 31. 3. 2026 má 90 dnů, podíl 0,2466 a limit 12 330 000 Kč.

 Pro oba odpočty je rozhodující začátek období vzniku nároku.
Před rokem 2026 lze zbytek uplatnit v následujících **3 obdobích**, od roku 2026
v následujících **5 obdobích** podle [zákona č. 360/2025 Sb., čl. VI a VII](https://www.zakonyprolidi.cz/cs/2025-360).

Lhůta se počítá v obdobích firmy, ne v kalendářních letech. Zkrácené i prodloužené
období je jedno období. Aplikace bere účetní období z evidence a období z tabulky F,
neznámý úsek před zavedením MyÚčta počítá po celých rocích. Měla-li firma v tomto
úseku zkrácené období, zkontrolujte lhůtu sami.

#### Sleva na zaměstnance se zdravotním postižením (§ 35, DPPO)

Zadává se průměrný roční přepočtený počet na dvě desetinná místa, aplikace ho násobí částkou
18 000 Kč nebo 60 000 Kč. Počet je podíl hodin, které zaměstnanci v období připadly podle rozvrhu
pracovní doby, a **ročního** fondu pracovní doby jednoho zaměstnance na plný úvazek. U zkráceného
období proto vyjde nižší sám a částku slevy už nekraťte. U hospodářského roku a jiného období přes
dva kalendářní roky spočítejte podíl za každý kalendářní rok zvlášť s jeho fondem pracovní doby
a do pole zadejte součet obou (§ 35 odst. 2 a 3).

#### Sleva za zastavené exekuce (§ 35 odst. 4, DPPO)

Odpovídá výši náhrady, kterou přiznal exekutor v usnesení o zastavení exekuce. Z účetnictví
ji odvodit nelze - nárok zakládá usnesení, ne doklad - proto se zadává ručně. Vstupuje do
ř. 3 tabulky H přílohy č. 1 II. oddílu a spolu se slevami za zaměstnance se zdravotním
postižením do úhrnu na ř. 4 a dál na **ř. 300** přiznání, nejvýše však do výše daně na ř. 290.

#### Opravné položky a rezervy - tabulka C přílohy č. 1 II. oddílu (DPPO)

Účtuje-li firma o zákonných opravných položkách k pohledávkám nebo o zákonné rezervě na
opravy hmotného majetku, přiznání dostane **tabulku C přílohy č. 1 II. oddílu**. Systém ji
staví z účetnictví a z uzávěrkového kroku **Opravné položky**:

- **stav** opravných položek a rezerv ke konci období z účtů **391** a **451**,
- **tvorbu** za období z účtů **558** (zákonné OP) a **552** (zákonná rezerva § 7),
- **odpis pohledávky** podle § 24 odst. 2 písm. y) z účtu **546** (ř. 12 tabulky),
- **rozpad podle paragrafu** (§ 8 insolvence, § 8a nepromlčené pohledávky, § 8b ručení
  za celní dluh, § 8c drobné pohledávky) z volby účetní v kroku Opravné položky.

Paragraf z hlavní knihy odvodit nejde - kontace 558/391 je pro všechny stejná. Proto u každé
zákonné opravné položky vyberte v uzávěrce sloupec **Paragraf ZoR**. Chybí-li volba, nebo
zůstatek účtu 391 neodpovídá evidenci kroku, systém rozpad **nevyplní** a přiznání na to
upozorní varováním - tabulku C pak doplňte ručně v EPO.

Systém eviduje jedinou zákonnou rezervu, a to na opravy hmotného majetku podle § 7 zákona
o rezervách (kontace 552/451, ř. 25 a 26 tabulky). Rezervu podle § 9, § 10 nebo § 11a-11c
přesuňte na ř. 27-31 ručně. U zdaňovacího období kratšího než 12 měsíců se ř. 25 a 26 podle
pokynů nevyplňují a systém na to upozorní. Účetní (daňově neuznatelné) opravné položky na
účtu 559 a ostatní rezervy na 554/459 do tabulky C nepatří - vykazují se na ř. 40.

#### Samostatný základ daně (§ 16a, DPFO)

Zahraniční podíly na zisku a obdobné příjmy podle § 8 odst. 1 lze **volitelně** zdanit
samostatně sazbou **15 %**. Příjmy zahrnuté sem se v § 8 (ř. 38) neuvádějí a slevy § 35ba
ani § 35c se na tuto daň neuplatňují - přičítá se až k výsledné dani. Do XML se údaj
**nezapisuje** (atributy nejsou v úředním schématu popsané), příslušné řádky vyplňte ručně v EPO;
systém na to u nenulové částky upozorní.

#### Přirážka EET OFF a sleva na evidenci tržeb (DPFO, od roku 2027)

Od zdaňovacího období 2027 nabízí daňový profil v části odpočtů a slev dvě pole:

- **Přirážka EET OFF - měsíce:** počet měsíců, kdy jste byli přihlášeni k přirážce
  zprošťující povinnosti evidovat tržby, ale daň za rok se nerovná paušální dani (například
  po překročení limitu pásma). Přirážka **1 400 Kč** za každý měsíc zvýší daň, případně
  nejdřív sníží daňový bonus (§ 16ab odst. 4 až 6 ZDP).
- **Sleva na evidenci tržeb:** zaškrtněte jen za první zdaňovací období, ve kterém jste
  zaevidovali tržbu, kterou jste evidovat museli. Sleva je **5 000 Kč**, nebo kladný rozdíl
  15 % dílčího základu podle § 7 a základní slevy na poplatníka, je-li nižší (§ 35be ZDP).
  Tržby evidované podle dřívějšího zákona o evidenci tržeb se nepočítají.

Obojí se promítne do výpočtu daně a doplatku. Tiskopis přiznání za rok 2027 zatím není
vydaný, proto XML samostatné údaje pro přirážku ani pro slevu nenese; systém na to upozorní
a příslušné řádky doplňte ručně v EPO.

#### Sleva na studenta a školkovné (DPFO, od roku 2027)

Od zdaňovacího období 2027 lze v přiznání i v odhadu daně uplatnit další dvě slevy podle
§ 35ba ZDP:

- **Sleva na studenta - měsíce** (daňový profil, část odpočtů a slev): počet měsíců, na
  jejichž počátku jste se soustavně připravovali na budoucí povolání (do 26 let, prezenční
  doktorské studium do 28 let). Sleva je **335 Kč** za měsíc, nejvýše **4 020 Kč** ročně
  (§ 35bc ZDP). Uplatní ji i daňový nerezident (§ 35ba odst. 2 ZDP).
- **Školkovné (Kč za rok)** u každého dítěte v daňovém profilu: výdaje za umístění dítěte
  v předškolním zařízení (mateřská škola, dětská skupina) podle potvrzení zařízení, bez
  stravného. Sleva se rovná výdajům, nejvýše **minimální mzdě** na dítě (pro rok 2027
  24 900 Kč, § 35bd ZDP). Strop počítá s tím, že dítě žije jen ve vaší domácnosti a slevu
  za něj neuplatňuje nikdo jiný; při sdílené péči je strop podílem a výpočet na to upozorní.
  Výdaje uplatněné jako výdaj podnikání do slevy nepatří. Výpočet předpokládá daňového
  rezidenta ČR. Nerezident má na slevu nárok jen jako rezident EU nebo EHP s nejméně 90 %
  příjmů ze zdrojů v ČR (§ 35ba odst. 2 ZDP), systém na to upozorní.

Obě slevy snižují daň nejvýše do její výše, před daňovým zvýhodněním na děti. Částky jsou
tytéž, které používá roční zúčtování ve mzdách. Tiskopis přiznání za rok 2027 zatím není
vydaný, XML proto samostatné údaje pro tyto slevy nenese; slevy jsou v úhrnu slev a systém
připomene doplnit je ručně v EPO.

#### Paušální výdaj na dopravu (§ 24/2/zt, DPPO)

U volných položek § 23 lze zaškrtnout **Paušál na dopravu**. Zvyšující položka (náklady na
pohonné hmoty a parkovné, které paušál nahrazuje) se vykáže na **ř. 40**, snižující položka
(paušální výdaj) na **ř. 162** a její text jde do zvláštní přílohy. Vyberete-li u snižující
položky jiný řádek, platí váš výběr. Bez zaškrtnutí se systém pokusí paušál rozpoznat z textu
položky, a když si není jistý, upozorní na to.

#### Řádek přiznání u ručních položek (DPPO)

Každé volné položce § 23 lze vybrat **řádek přiznání**, na kterém se vykáže: zvyšující ř. 20, 30,
40, 61 nebo 65, snižující ř. 100, 101, 109 až 112, 120, 130, 140, 160, 161 nebo 165. Bez volby jde položka
na obecný ř. 62, resp. 162. Základ daně se volbou nemění, mění se jen řádek v přiznání a v XML.
U ř. 20, 30, 109 až 112, 140, 160 a 162 se text položky přenese i do zvláštní přílohy k řádku.

**Ř. 65 a 165** jsou pro nerealizované kurzové rozdíly, které firma vylučuje ze základu daně
(§ 23i ZDP). Režim platí pro zdaňovací období započatá od 1. 1. 2024 a předpokládá oznámení
finančnímu úřadu. Částky aplikace nepočítá, zadáte je ručními položkami.

#### Neplatná částka u ruční položky

Volné položky § 23 a dary zadávejte kladnou částkou. Zápornou aplikace neuloží: pole označí,
vypíše důvod a rozepsaný formulář nechá beze změny.

- **Oprava jiné položky téhož řádku** (třeba dobropis k nedaňovému nákladu na ř. 40): upravte přímo
  částku původní položky, aby na řádku zůstal správný úhrn.
- **Samostatná úprava opačným směrem:** zadejte ji kladně v druhém seznamu a vyberte příslušný řádek.
- **Dar, jehož část se v témže období vrátila:** snižte přímo částku daru. Vrácení daru odečteného
  v dřívějším roce se touto položkou neřeší.

Stejně odmítne text, který není číslo (třeba „1 234,50“ s mezerou), částku nad 1 000 000 000 000 Kč
a seznam delší než 200 položek; nic z nich sama nezmění ani nevynechá. Dary neslučujte, limit
2 000 Kč platí pro každý zvlášť. Máte-li jich přes 200, sečtěte si dary od 2 000 Kč, položky
odeberte a součet zadejte do souhrnného pole **Dary**. Text položky má nejvýš 255 znaků.
Přiznání podle vyhlášky 504 ruční úpravy základu nepřijímá. Ztráta ze zahraniční provozovny se
v části Zahraniční příjmy dál zadává záporně.

#### Neplatná částka v ostatních polích

Stejně aplikace hlídá odpočty, zálohy, slevy a příjmy podle § 6 a § 8 až § 10 na kartě **Úpravy a odpočty**:
zápornou, nečitelnou nebo nad 1 000 000 000 000 Kč označí u pole a přiznání neuloží. Prázdné pole je nula,
s výjimkou polí, která si hodnotu doplní sama: úhrn mezd se převezme z modulu Mzdy, poslední známá daň a ztráta
se odvodí z předchozího přiznání a podíl komplementářů je zákonná polovina.
Neexistující nebo nečitelné datum označí také a přiznání neuloží, dokud datum neopravíte nebo pole nevymažete.

- **Ztrátu**, uplatňovanou i poslední známou, zadávejte bez znaménka minus.
- **Vrácený příjem z minulých let** u § 9 a § 10 zadejte jako výdaj, **vrácený výdaj** jako příjem (§ 5 odst. 6 ZDP).
- **Sražené zálohy** podle § 6 snižte o přeplatek vrácený z ročního zúčtování.
- **Poslední známá daň u dodatečného DPFO** smí být záporná: byl-li jí daňový bonus, zadejte ho se znaménkem
  minus (ř. 78).
- **Počet zaměstnanců se zdravotním postižením** je nejvýš 1 000 000.
- **Položek § 10** může být nejvýš 200.
- **Daňový profil** (činnosti, odpočty, slevy, děti, manžel nebo manželka): zápornou, nečitelnou nebo příliš vysokou
  částku, počet měsíců mimo 0 až 12 a neexistující datum aplikace neuloží a důvod napíše k poli. U dítěte a u manžela
  nebo manželky zadejte rodné číslo (9 nebo 10 číslic), nebo datum narození. Totéž platí na stránce daňového optimalizátoru.
- **Zahraniční příjmy** (DPPO) a **údaje komanditní společnosti**: záporná a nečitelná částka se označí u pole.
  Záporně jde zadat jen příjem s metodou vynětí, je-li to ztráta stálé provozovny.
- **Poznámka** a **důvod dodatečného přiznání** mají nejvýš 2000 znaků, texty v § 10 a u zahraničních příjmů 255.
  Delší text aplikace nezkrátí, přiznání neuloží a důvod napíše.

#### Zahraniční příjmy a samostatný základ daně (DPPO)

Oddíl **Zahraniční příjmy a samostatný základ daně** v kartě **Úpravy a odpočty** vyplňte jen
tehdy, když firma měla příjmy ze zahraničí. Způsob zamezení dvojího zdanění určuje smlouva
s daným státem, z účetnictví ho poznat nelze. Částky se zadávají v celých korunách a stát
vyberete ze seznamu.

<!-- cols: 34 66 -->
| Část | Co se z ní vyplní |
|---|---|
| Samostatný základ daně 15 % | Podíly na zisku, vypořádací podíly a obdobné příjmy podle § 20b ZDP před zdaněním. Základ po odečtení nabývací ceny se zaokrouhlí na tisíce dolů (ř. 331), daň 15 % je na ř. 333, zápočet zahraniční daně na ř. 334 a výsledek na ř. 335. |
| Příjmy s metodou vynětí | Vyňatý základ daně nebo ztráta po státech (ř. 210). O tuto částku se základ na ř. 220 sníží, u ztráty zvýší. |
| Zápočet daně zaplacené v zahraničí | Daň k úplnému zápočtu a prostý zápočet po státech (ř. 320, tabulka I a její samostatné přílohy). |

Příjmy v samostatném základu bývají i ve výsledku hospodaření. Tlačítko **Doplnit na ř. 130**
je vyjme z obecného základu, jinak by se zdanily dvakrát. Když se ř. 130 a součet příjmů liší,
přiznání na to upozorní.

U **prostého zápočtu** zadejte za každý stát hrubé příjmy, související výdaje a zaplacenou daň.
Započíst lze nejvýš daň na ř. 310 v poměru, v jakém je základ ze zahraničí k ř. 220, a to za
každý stát zvlášť (§ 38f ZDP). Náhled ukáže započtenou i nezapočtenou část. Při daňové ztrátě
se zahraniční daň nezapočítává.

Daň ze samostatného základu se platí i při ztrátě z běžné činnosti. Do **záloh** na další
období se nepočítá (ř. 360). U v.o.s. a organizací podle vyhlášky 504/2002 Sb. se oddíl nezobrazuje.

#### Daňové ztráty (§ 34)

Na kartě **Úpravy a odpočty** je přehled **Daňové ztráty (§ 34)**: každá ztráta z minulých let
(rok vzniku, evidovaná výše, kolik už bylo uplatněno, zbývající zůstatek a **rok expirace** =
rok vzniku + 5). Ztráta vzniká **automaticky** při finalizaci přiznání se záporným základem
(FO i PO) a v následujících **5 obdobích** ji lze uplatnit. Systém nabídne **návrh uplatnění
(FIFO** - od nejstarší ztráty) tlačítkem **Uplatnit návrh**; uplatnění se eviduje k roku
uplatnění (při vrácení přiznání do rozpracovaného stavu se automaticky uvolní). Poplatník
uplatňující ztrátu přikládá k přiznání **samostatnou přílohu podle § 34 odst. 1**.

Finalizace ověřuje, že lze celý vypočtený odpočet přiřadit k dostupným evidovaným
ztrátám. Pokud evidence nestačí nebo nelze ověřit vlastníka dosavadního uplatnění,
přiznání zůstane rozpracované a archiv ani evidence ztrát se nezmění. Opravte výši
odpočtu nebo doplňte průkazné podklady. Uvolňuje se jen uplatnění nahrazovaného
účinného přiznání; práce s nižší variantou nemění uplatnění vyšší finální varianty.

Ztrátu z let, kdy se účetnictví vedlo mimo MyÚčto, zaevidujte tlačítkem **Zaevidovat
ztrátu** v přehledu ztrát. Údaje opište z podaných přiznání: rok a skutečné období vzniku
(u hospodářského roku jeho první a poslední den, aplikace je předvyplní), výši ztráty v celých Kč, část už
uplatněnou v přiznáních podaných mimo MyÚčto a rok, kdy byla uplatněna naposledy,
a podklad, ze kterého údaje pocházejí (zapíše se do historie změn). Ručně zaevidovanou
ztrátu lze upravit nebo smazat, dokud ji neuplatnilo přiznání v MyÚčtu. Ztrátu, kterou
stanovilo přiznání v MyÚčtu, takto přepsat nejde.

Zdaňovací období před prvním účetním obdobím v MyÚčtu dokládá zaevidovaná nebo převzatá
ztráta. Uvnitř vedení účetnictví v MyÚčtu musí mít každý rok mezi vznikem a uplatněním
ztráty právě jedno celé dvanáctiměsíční období (kalendářní nebo hospodářský rok); mezera
nebo zkrácené období odpočet ztráty zablokuje. Výjimkou je první období nové firmy, zkrácené
i prodloužené: ztrátu z něj lze uplatnit. Zkrácené období před změnou účetního roku
není zdaňovacím obdobím, do pěti období pro odpočet se proto nepočítá. Ztrátu z minulých let v něm
odečíst jde (pokyn GFŘ D-59 k § 34 odst. 1 ZDP) a ztráta vzniklá v něm se odečítá v dalších letech. Stejně jde
ztrátu odečíst i v částech roku před vstupem do likvidace a po něm.

Předfinalizační kontrola ověří odečet ztráty stejně jako finalizace. Nález **Odečet daňové
ztráty proti evidenci** blokuje finalizaci a tlačítkem otevře evidenci ztrát.

U DPPO se k odečtu ztráty i ke ztrátě roku sestaví **tabulka E** přílohy č. 1 II. oddílu
(období vzniku, výše ztráty, dříve uplatněno, uplatněno nyní, zbývá); sloupec 4 celkem
se rovná ř. 230.

**Obecně prospěšná společnost** (právní forma 141) daňovou ztrátu neodečítá ani nepřenáší
(§ 34 odst. 3 ZDP). Odečet zadaný v přiznání se neuplatní a ztráta roku se do evidence
nezapíše. Výjimkou je o.p.s., která je vysokou školou nebo poskytovatelem zdravotních
služeb; vyberte ji v poli **Výjimka z § 34 odst. 3** u odečtu ztráty. Právní formu firmy
doplníte v **Nastavení → Firma** (kód podle ARES, načte se i tlačítkem z ARES).

### 43.11.4 Náhled přiznání

Tabulka řádků formuláře (číslo řádku, popis, hodnota, zdroj) + **celková daň**,
**doplatek/přeplatek** a u DPPO **předpis záloh na další období** (§ 38a, prahy 30/150 tis. Kč).
Nad tabulkou se zobrazují **upozornění** (chybějící FÚ, nadlimitní dary, daňová ztráta k převodu...).

#### Příloha k účetní závěrce u DPPO

V **Účetnictví → Uzávěrka** otevřete uzávěrkový balíček pro příslušné období.
U položky **Příloha k účetní závěrce (§ 18/1/c)** klikněte na **Vyplnit přílohu**.
Zkontrolujte předvyplněné údaje, doplňte povinné sekce a změny uložte. Při převzetí
z minulého roku zkontrolujte každý převzatý text. Před finalizací se vraťte do
přiznání a ověřte jeho náhled.

Rozvaha a výsledovka se do přiznání předávají strukturovaně. Příloha k účetní
závěrce je samostatný soubor PDF, který najdete v XML pod kódem `PP_OPISPUV`.
U vyhlášky 500 MyÚčto upozorní na neúplné povinné sekce a takové PDF nepřiloží.
Připojení k přiznání je nezávislé na volbě **Požádat o předání Přílohy účetní
závěrky do sbírky listin**. Volba se týká zveřejnění a sama nevytvoří přílohu.
U vyhlášky 504 se v MyÚčtu žádost o předání do sbírky listin nevytváří.

Máte-li vlastní hotové PDF, otevřete rozpracované DPPO a v záložce **Úpravy a odpočty**
zvolte **Příloha k účetní závěrce → Nahrát vlastní PDF**. Zkontrolujte firmu, období,
druh přiznání, obsah a případné zveřejnění ve sbírce listin. Po potvrzení se soubor
uloží ihned jen pro tuto variantu přiznání. Nahrazuje automatické PDF i při nevyplněných
sekcích uzávěrky. Obsah uzávěrkového balíčku se nezmění. Aplikace ověří čitelnost PDF,
věcnou správnost a úplnost ověřte před podáním sami.

Použijte PDF bez hesla, skriptů a vložených souborů. Při odmítnutí aplikace napíše
konkrétní důvod, většinou pomůže uložit dokument znovu tiskem do PDF. Celkový limit všech e-příloh je
10 MiB. Při dalších povinných přehledech ponechte dostatek místa a ověřte náhled XML.
Soubor můžete **stáhnout**, **nahradit** nebo zvolit **Vrátit automatickou přílohu**.
Tím se vlastní PDF z konceptu odstraní. Změny finálního přiznání vyžadují jeho
znovuotevření. U opravného a dodatečného přiznání vždy ověřte zdroj přílohy zvlášť.

Pokud upravujete podání až v EPO, v předepsaných elektronických přílohách zkontrolujte
**Přílohu účetní závěrky**.
Ověřte údaje žádosti o předání závěrky, znovu spusťte kontrolu v EPO a uložte
skutečně odeslané XML a potvrzení. Po ruční úpravě se XML liší od kopie v MyÚčtu.
Původní verzi z MyÚčta už znovu neposílejte.

### 43.11.5 Export

- **Pracovní XML** - pracovní XML rozpracovaného přiznání; nearchivuje se a není určeno
  k podání.
- **Stáhnout XML** - DPPDP9 / DPPD10 / DPFDP7 pro finalizované přiznání. Aplikace provede technickou kontrolu schématu a dostupné věcné kontroly.
  Finalizované **DPFO i DPPO** uchovávají neměnný výpočet a XML včetně příloh.
  Opakované stažení vrátí stejné uložené XML. Pokud starší finální DPPO uložené XML
  nemá, export jej sestaví z uloženého výpočtu a aktuálních identifikačních údajů
  a příloh. Chybí-li i výpočet, použije aktuální podklady. Obrazovka na tuto
  rekonstrukci upozorní. Nová finalizace vytvoří další
  revizi; původní uložené XML zůstává zachované. Soubor nahrajete na
  [mojedane.gov.cz](https://mojedane.gov.cz) přes „Načtení souboru". Ostrý export se
  **archivuje**. Při věcné chybě DPFO aplikace poskytne XML ke kontrole s upozorněním bez záznamu v archivu.
  Pokud už je stejná verze v archivu, blokuje její předání do EPO a datové schránky.
  Při zjištěných nesrovnalostech zůstane stránka po stažení otevřená s varováním.
  U úspěšného finálního exportu aplikace otevře **Daně → EPO podání a archív**.
  Způsobilý archivovaný soubor lze předat do předvyplněného formuláře EPO a po odeslání k němu přetáhnout XML a potvrzení.
  Po odemčení přiznání starší XML z archivu odeslat nejde, viz
  [§ 49.9.11](49_Archiv_podani_a_rekonciliace.md#49911-radne-opravne-a-dodatecne-podani).
  Dokumenty DPFO a DPPO se ukládají pod samostatně konfigurovatelný kořen
  **Daň z příjmů** a dále podle roku a typu formuláře.
- Finalizované **DPPO** si pamatuje stav účetnictví období, ze kterého vzniklo (výsledkové
  účty bez daně z příjmů 59x a u neziskové organizace i činnost a daňový režim řádků).
  Když se účetnictví po finalizaci změní, detail přiznání upozorní **Účetnictví se po
  finalizaci přiznání změnilo, zvažte dodatečné přiznání** a průvodce uzávěrkou přestane
  daň z tohoto přiznání nabízet (navrhne ji z aktuálních knih). Zaúčtování samotné daně
  z příjmů, odložené daně ani uzavření knih upozornění nevyvolá.
  Přiznání finalizované dřív, které stav účetnictví uložený nemá, se porovná podle výsledku
  hospodaření uloženého v podkladech přiznání s výsledkem z aktuálních knih. Při shodě je
  přiznání aktuální. Liší-li se výsledek jen tak, že základ daně po zaokrouhlení na celé
  tisíce i daň zůstávají stejné, detail přiznání rozdíl jen ukáže jako informaci a průvodce
  uzávěrkou daň z přiznání dál navrhuje. Mění-li rozdíl základ daně, platí stejné upozornění
  jako u změněného účetnictví i s výší rozdílu.
- **PDF sestava** (tlačítko **Stáhnout PDF sestavu**) - přehledná pracovní sestava přiznání (DPPO i DPFO) pro kontrolu
  s účetní a do archivu. Není podáním pro finanční úřad a netváří se jako tiskopis; každá
  strana to uvádí. Obsahuje identifikaci poplatníka, zdaňovací období, druh a stav
  přiznání, souhrn (základ daně, sazba, daň, slevy, zálohy, doplatek nebo přeplatek,
  zálohy podle § 38a), řádky přiznání a upozornění k podání. U DPPO přidává rozvahu
  a výkaz zisku a ztráty v celých tisících Kč v rozsahu přílohy přiznání, u DPFO
  Přílohu č. 1 (příjmy a výdaje, činnosti, úpravy podle § 23, majetek a dluhy), Přílohu
  č. 2, děti a manžela nebo manželku. Na konci jsou daňové ztráty podle § 34 a vstupy
  zadané v přiznání. Všechny částky přiznání se čtou z téhož XML, které se stahuje pro
  EPO (u rozpracovaného DPFO z pracovního XML), takže se od něj nemohou lišit; otisk
  XML je v hlavičce sestavy. Stažení sestavy nic nearchivuje a nevyžaduje finalizaci.
  Přehledy pojistného OSVČ se tisknou zvlášť, viz níže.
- **DPFO - Pojistné OSVČ (Přehledy):** část **sociálního** a **zdravotního** pojištění OSVČ - vyměřovací
  základ, pojistné, doplatek po zálohách, **nová měsíční záloha**, případně **nemocenské**
  (dobrovolné). Tlačítka: **Stáhnout PDF přehledů** (souhrnná pomůcka), **Stáhnout XML ČSSZ** (validovaná datová
  věta) a **Přehled pro ZP** - PDF „Přehled OSVČ pro zdravotní pojišťovnu" ve struktuře
  oficiálního formuláře (výběr pojišťovny dle kódu a číslo pojištěnce z **Nastavení firmy**).
  Oba přehledy vycházejí ze stejného základu § 7, ale používají vlastní sazby, minima
  a pravidla. Shodný zdroj proto neznamená shodný vyměřovací základ ani částku.

### 43.11.6 Jak se počítá DPFO

Výpočet odděluje dílčí základy § 6, § 7, § 8, § 9 a položkové § 10. Výdaj u každého
druhu § 10 je nejvýše jeho příjem. Záporný úhrn § 7 až § 10 může vytvořit daňovou
ztrátu, ale nesnižuje dílčí základ § 6. Ztrátu minulých let lze odečíst jen od kladného
úhrnu § 7 až § 10.

Výdaje se s příjmem porovnávají za celý druh, ne za položku (§ 10 odst. 4 zákona). Prodáte-li dva cenné papíry,
jeden se ziskem 30 000 Kč a druhý se ztrátou 10 000 Kč, zdaní se 20 000 Kč. Aplikace takové položky spojí v Příloze č. 2
do jednoho řádku a upozorní na to. Písmeno F je sběrné, spojí se v něm jen položky se stejným popisem. Příjmy
s kódem Z (zahraniční) a P (zemědělská výroba s výdaji procentem) se s ostatními nespojují.

Každý druh ostatního příjmu podle § 10 se zadává jako samostatná položka: **druh příjmu**
z číselníku A až H podle § 10 odst. 1 zákona (příležitostná činnost, prodej nemovitostí,
movitých věcí, cenných papírů, převod podle písm. c), jiné ostatní příjmy, bezúplatné
příjmy, loterie a tomboly), volitelný **kód** P/S/Z/N (zemědělská výroba s výdaji procentem
z příjmů, majetek ve společném jmění manželů, zdroj v zahraničí, bezúplatný příjem, který
je nemovitostí) a slovní popis. Druh příjmu je povinný - bez něj finanční úřad podání
vytkne; aplikace zobrazí varování a finalizaci umožní.

V Příloze č. 1 se u daňové evidence vykazuje také údaj **Mzdy**, tedy celkový objem
zúčtovaných mezd za období. Předvyplní se ze mzdové agendy (mzdové běhy modulu Mzdy
i ruční mzdová rekapitulace); ručním vstupem jde přebít, když se mzdy zpracovávaly
mimo aplikaci.

Od základu se následně odečtou položky § 15. Úroky z bytové potřeby používají roční
limit podle data obstarání a počtu měsíců; penzijní produkty, soukromé životní pojištění,
DIP a pojištění dlouhodobé péče sdílejí zákonný roční limit. Do pole penzijního příspěvku
se nezadává hrubá roční platba, ale rovnou odčitatelná částka z ročního potvrzení penzijní
společnosti - tedy příspěvek snížený o částky připadající na měsíce, kdy nepřevýšil hranici
pro maximální státní příspěvek; systém dál pracuje jen s touto (již sníženou) hodnotou.
Dary musí splnit spodní hranici a souhrnný procentní strop. Základ po odpočtech se zaokrouhlí
dolů na celé stokoruny, daň v pásmech 15/23 % se zaokrouhlí nahoru na celé Kč.
Řádky přiznání i příloh jsou v celých korunách a součtové řádky (úhrn dílčích základů,
základ daně, úhrn odpočtů, dílčí základ v příloze č. 1) se sčítají z už zaokrouhlených
řádků, jak je kontroluje EPO.

Sleva na poplatníka je roční. Manžel/manželka, invalidita, ZTP/P a děti se posuzují
podle zadaných měsíců a podmínek; ZTP/P zdvojnásobuje příslušný nárok. U dětí záleží
také na pořadí a daňový bonus má vlastní příjmový test. Systém nekontroluje pravost
doložených potvrzení; na chybějící podklady upozorní při finalizaci.

U daňové evidence vstupují do § 7 příjmy a skutečné výdaje peněžního deníku,
potvrzené daňové odpisy a nepeněžní zvýšení či snížení z roční uzávěrky. Pokud deník
selže, náhled může zobrazit nouzový fakturační součet. Na neúplné podklady upozorní
varování, které finalizaci ani export nezakáže.
U podvojného účetnictví FO vychází § 7 z účtovaných výnosů a nákladů; rozdíl účetních
a daňových odpisů a neobvyklé mimoúčetní úpravy je nutné prověřit ručně. Přiznání pak nese
i rozvahu a výkaz zisku a ztráty účetního období roku (ke konci období, v tisících Kč),
sestavené stejně jako příloha DPPO. Chybí-li účetní období, předfinalizační kontrola nabídne
jeho založení; nepodaří-li se výkazy sestavit, upozorní na to varování u XML přiznání.

Nepeněžní úpravy se v oddílu E přílohy č. 1 rozepisují jednotlivě. Pokud je v jednom
směru více než 99 úprav, export zachová prvních 98 samostatně a ostatní sloučí do
posledního označeného souhrnného řádku. Na sloučení upozorní varování; úplný rozpis
zůstává v roční uzávěrce daňové evidence. Částky se rozdělují na celé koruny tak,
aby jejich součet odpovídal zaokrouhlenému součtu podkladů. Skutečný nesoulad
podkladů s úhrnem na řádku 105 nebo 106 se hlásí samostatně.

### 43.11.7 Jak se počítá DPPO

Výchozí řádek 10 je výsledek hospodaření z účtů 6xx minus 5xx bez daně z příjmů a bez
technických uzávěrkových zápisů. Základ upravují nedaňové náklady, ruční položky § 23,
rozdíl daňových a účetních odpisů a rozdíl zůstatkových cen vyřazeného majetku.
Následují ztráty, dary a slevy.

Rozdíl odpisů (**ř. 50** a **ř. 150**) porovnává po kartách majetku daňové odpisy
s účetními odpisy, které jsou v knihách: odpisy zaúčtované modulem majetku (i se stornem)
a u karty převzaté z jiného programu měsíce roku, které pokrývá její počáteční stav.
Ty jsou v převzatém deníku a přiznání je najde podle čísla dokladu rovného inventárnímu
číslu karty; storno takového zápisu patří ke stejné kartě. Když zápisy karty v deníku
nejsou, odhadne odpis z počátečního stavu karty (nejvýš do obratu 551, který žádné kartě
nepatří) a upozorní na to. Zůstatkovou cenu vyřazené převzaté karty pozná v zápisu
vyřazení s číslem karty v měsíci vyřazení nebo v měsíci před a po něm (připsání na
majetkový účet karty a odepsání oprávek) a do odpisů ji nepočítá; odpis posledního měsíce
(MD 551 / D 08x) v témže zápisu zůstává odpisem a storno zápisu vyřazení vrací i jeho
zůstatkovou cenu. Když ji z řádků zápisu určit nejde, nechá celý zápis mimo odpisy
a upozorní. U nehmotného
majetku s daňovým odpisem rovným účetnímu jsou převzaté měsíce i daňovým odpisem.
V tabulce B přílohy č. 1 II. oddílu je nehmotný majetek pořízený před rokem 2021 na ř. 10
(odpisy podle § 32a) a pořízený od roku 2021 na ř. 12 (účetní odpisy podle § 24 odst. 2
písm. v), mimo úhrn na ř. 11). Rozhoduje datum pořízení na kartě majetku.
Karty v konceptu se nepočítají účetně ani daňově a obrat účtu 551 mimo odpisy karet
(zůstatková cena vyřazeného majetku, opravné položky, ruční zápisy) do rozdílu odpisů
nevstupuje. Podklady, podklad úprav základu daně i odhad daně do konce roku to ukážou
jako upozornění s částkou, stejně jako odpis roku, který je v převzatém deníku a modul
majetku ho zaúčtoval znovu.

Rozdíl zůstatkových cen prodaného nebo zlikvidovaného majetku jde podle pokynů
k přiznání na dva řádky: účetní ZC vyšší než daňová zvyšuje základ na **ř. 40**,
daňová ZC vyšší než účetní ho snižuje na **ř. 160** (se zvláštní přílohou podle účtové
skupiny nákladů). Účetní ZC se bere ze zápisu vyřazení v modulu majetku. Majetek
vyřazený mimo modul, třeba převzatý z jiného účetního programu, kde vyřazení
zaúčtoval převzatý deník, má účetní ZC z karty (vstupní cena po zhodnocení minus
oprávky) a aplikace ji porovná s deníkem (MD 54x proti oprávkám karty ke dni
vyřazení). Když nesedí, podklady ukážou obě čísla. Daňová ZC se bere z daňových
odpisů karty. Karta bez nich má daňovou ZC rovnou účetní (nehmotný majetek „daňový
= účetní"), vstupní ceně (neodpisovaný majetek, třeba pozemek), nebo vstupní ceně
minus počáteční daňový stav. U odpisovaného majetku bez jakékoli daňové historie je
daňová ZC **neznámá**: přiznání rozdíl nedopočítá, podklady na to upozorní a rozdíl
zadáte ruční položkou. Základ se před sazbou zaokrouhluje dolů na celé tisíce
Kč; jednotlivé zálohy na další období se zaokrouhlují nahoru na celé stokoruny.

**Tabulku A** přílohy č. 1 II. oddílu aplikace vyplní sama: ř. 40 rozepíše podle účtových skupin
nedaňových nákladů a připojí ruční položky zařazené na ř. 40. Součet tabulky se vždy rovná
ř. 40. U organizace podle vyhlášky 504/2002 Sb. nese tabulka jeden souhrnný řádek.

Daň **do 200 Kč** včetně se neplatí (§ 38b ZDP). Přiznání ji na ř. 340 uvede, doplatek ale bude
nulový a zaplacené zálohy se vrátí celé.

Každý řádek přiznání se vyplňuje v celých korunách. Částka z účetnictví se zaokrouhlí
matematicky a součtové řádky (70, 170, 200 a navazující) jsou součtem už
zaokrouhlených řádků, protože přesně tak je kontroluje EPO. Strop odečtu darů se
zaokrouhluje dolů, aby odečet nepřekročil zákonné procento.

Výsledkové zápisy skladové uzávěrky se do výpočtu zahrnují. Technický zápis
uzavření knih se vylučuje, aby převod na uzávěrkové účty nevynuloval výsledek.

Panel **Projekce závěrkových operací** ukáže odhad výsledku a daně po zaúčtování
uzávěrkových kroků, které v neuzavřeném roce ještě zaúčtované nejsou: časové rozlišení
drobného majetku a nákladů příštích období, kurzové rozdíly, rozpuštění rozlišení
z minulého roku, konečný stav zásob (způsob B) a odpisy roku podle odpisového plánu.
Účetní odpis sníží výsledek, rozdíl proti daňovému odpisu jde do ř. 50 nebo ř. 150
stejně jako u zaúčtovaných odpisů. Rok, jehož účetní odpisy pokrývá počáteční stav
karty převzaté z jiného programu (odpisy jsou v převzatém deníku), se účetně znovu
neodpisuje; projekce v něm přidá jen daňový odpis. Opravné a dohadné položky jsou jen návrhy
k potvrzení, zobrazí se šedě a do projekce se nesčítají. Každá položka odkazuje na
uzávěrku období, odpisy na Majetek. Zaúčtovaný krok z projekce zmizí, takže se nic
nezapočte dvakrát. Když náhled některého kroku selže (například kvůli neplatnému
nastavení časového rozlišení), projekce ho nezahrne a nad panelem se zobrazí varování
**Projekce uzávěrky je neúplná** s krokem a důvodem. Projektovaný výsledek a daň jsou
pak bez tohoto kroku, opravte jeho nastavení v uzávěrce období. Samotné přiznání (řádky
a XML) počítá jen se zaúčtovanými položkami a schválenými ručními úpravami. Účetní
závěrku dokončete podle
[kapitoly Účetní závěrka](72_Uzaverka.md).

#### Veřejná obchodní a komanditní společnost (DPPO)

Aplikace pozná osobní společnost podle právní formy firmy (111 v.o.s., 113 k.s.).

- **Veřejná obchodní společnost:** základ daně (ř. 200) se celý rozděluje mezi společníky podle podílu na zisku
  a daní se v jejich přiznáních (§ 7 odst. 4 a § 20 odst. 5 ZDP). Přiznání ho ukáže na ř. 201, ř. 220 a daň jsou nulové,
  protože v.o.s. daň ze zisku neplatí (§ 18b odst. 1 ZDP). Přiznání k DPPO v.o.s. podávat nemusí (§ 38mb písm. c) ZDP),
  aplikace na to upozorní. V uzávěrce kroky Daň z příjmů a Odložená daň přeskočte.
- **Komanditní společnost:** základ daně se sníží o část připadající komplementářům (ř. 201, § 20 odst. 4 ZDP), stejně
  i daňová ztráta (§ 34 odst. 2). Daň se počítá ze zbytku na ř. 220. Podíl komplementářů na zisku zadejte v poli
  **Podíl komplementářů na zisku (%)** podle společenské smlouvy; bez něj aplikace použije zákonnou polovinu (§ 126 odst. 1
  zákona o obchodních korporacích) a upozorní na to.

V DPPD10 MyÚčto přenáší rozdělení základu daně nebo ztráty a darů do přílohy č. 4.
V ručních vstupech rozbalte **Příloha č. 4 komanditní společnosti**. Do ř. 3, 4 a 7 zadejte
nároky komplementářů na odpočet za odborné vzdělávání, výzkum a vývoj a na slevy na dani
za vykazované období v celých Kč. Pokud nárok připadá pouze komanditistům, zadejte 0.
V tabulkách F a H uvádějte částky připadající na komanditisty. Při zahraničních příjmech
doplňte v EPO ř. 2 a 9 přílohy a související údaje podle použité metody zamezení dvojího zdanění.

Výsledek hospodaření na ř. 10 je před převodem podílů společníkům (účtová skupina 59 se do něj nepočítá).

### 43.11.8 Zálohy na daň a pojistné

Na kartě **Zálohy na daň a pojistné** se z **finalizovaného
řádného** přiznání automaticky (nebo tlačítkem **Vygenerovat předpisy**) založí předpisy
záloh na **příští rok**:

- **DPPO - daň § 38a:** dle poslední známé daňové povinnosti (ř. 340) - **žádné** zálohy do
  30 000 Kč, **pololetní** (40 %) do 150 000 Kč, **čtvrtletní** (25 %) nad 150 000 Kč. Splatnost
  15. den příslušného měsíce. U kalendářního roku jsou pololetní zálohy splatné 15. 6. a
  15. 12.; čtvrtletní 15. 6., 15. 9., 15. 12. a 15. 3. následujícího roku. Březnová záloha
  před podáním přiznání ještě patří do předchozího zálohového období. Při prodloužené lhůtě
  do července začíná nový harmonogram až zářijovou, resp. prosincovou zálohou.
  U **hospodářského roku** se splatnosti řídí jeho začátkem: 15. den 6. a 12., u čtvrtletních
  3., 6., 9. a 12. měsíce zdaňovacího období. Pro období duben až březen jsou to pololetně 15. 9.
  a 15. 3., čtvrtletně 15. 6., 15. 9., 15. 12. a 15. 3. Stejně se posouvá i lhůta pro podání,
  po které nové zálohy začínají (pro toto období 1. 7.).
- **OSVČ (DPFO) - sociální a zdravotní:** nové **měsíční** zálohy dle přehledů pojistného.
  Nová výše se použije až od měsíce podání přehledu; do té doby platí dosavadní výše,
  nejméně aktuální zákonné minimum. Sociální je splatná do konce kalendářního měsíce,
  zdravotní do **8. dne** následujícího měsíce.
- **OSVČ (DPFO) - daň § 38a:** stejné prahy 30/150 tis. Kč jako u DPPO, ale výše
  se krátí podle podílu příjmů ze závislé činnosti (§ 6). Při podílu alespoň 50 %
  zálohy nevzniknou; při podílu 15-50 % se počítají v poloviční výši.

Tlačítko **Spárovat platby** najde v **bankovních výpisech** odchozí úhrady podle **variabilního
symbolu**, částky, data a vlastnictví účtu (daň = kmenová část DIČ, sociální = VS ČSSZ,
zdravotní = číslo pojištěnce), označí
odpovídající předpisy jako **zaplacené** a **předvyplní** zaplacené zálohy do rozpracovaného
přiznání / přehledu daného roku. Výsledek se ukáže nad tabulkou předpisů. Platby se
párují i samy při otevření rozpracovaného řádného přiznání, aplikace pak ohlásí, kolik jich je v tabulce
spárovaných. Platbu daně s výrazně jinou částkou, než je předepsaná, jen ohlásí a nespáruje. Patří-li
k záloze, upravte u předpisu částku na zaplacenou a spárujte platby znovu. Předpis první zálohy
v období (u kalendářního roku březnové) bývá v tabulce předchozího roku: částku upravte tam a platby párujte v roce, do kterého splatnost patří. 
Platbu, která v bance není nebo se nespárovala, zapíšete tlačítkem **Potvrdit úhradu**. Pole **Zaplacená částka**
a **Datum úhrady** jsou předvyplněná předpisem a splatností, upravte je podle skutečné platby. Do přiznání se
započte zaplacená částka, ne předepsaná.

Pojistné s jinou částkou se spáruje, ale do přiznání se nezapočítá, dokud ho neověříte. Tlačítkem **Potvrdit**
s částkou započtete platbu ve skutečné výši. Tlačítkem **Zrušit spárování** se předpis vrátí mezi nezaplacené
a zaplacené zálohy předvyplněné v rozpracovaném přiznání se sníží. Aplikace si zrušení pamatuje a tutéž platbu už sama nepřiřadí.
Znovu ji spáruje jen tlačítko **Spárovat platby**, a to při shodné částce. Údaj, který jste do přiznání zadali ručně, se nemění.

Nejbližší splatnosti ukazuje i **widget na Přehledu** (dashboard).
Zálohy se **nepárují na doklady**, jen na bankovní pohyby - proto je nutné mít naimportované výpisy.

**Které zálohy na daň se do přiznání započtou** (§ 38a odst. 1 ZDP):

- Rozhoduje **splatnost v průběhu zdaňovacího období**, ne rok předpisu. Záloha splatná 15. 3. 2027
  z předpisů roku 2026 patří u kalendářního roku na daň za rok 2027.
- Opožděná záloha se započte, jen když byla **zaplacená do lhůty pro podání přiznání**. Aplikace bere
  datum z pole **Lhůta pro podání přiznání**. Když je prázdné, počítá čtyři měsíce od konce období,
  s daňovým poradcem evidovaným v nastavení firmy šest měsíců. U DPPO platí šest měsíců i pro firmu
  s povinným auditem.
- Zálohy, které se nezapočetly, vypíše upozornění u náhledu přiznání s částkou, splatností a datem
  úhrady. Platí-li pro vás jiná lhůta (například povolené prodloužení), vyplňte ji. Částku můžete zadat i ručně
  do pole **Zaplacené zálohy na daň**, ruční údaj má vždy přednost.

Zálohy OSVČ na sociální a zdravotní pojištění se dál sčítají podle roku předpisu.

Karta **Rozhodnutí FÚ o zálohách** (§ 174 DŘ) umožní zadat rozhodnutí finančního úřadu o změně výše záloh na daň napříč roky. Každé rozhodnutí platí pro zvolené období (**Účinnost OD** až **Účinnost DO**, případně otevřený konec): uvnitř období se zálohy počítají podle rozhodnutí (výše a periodicita), mimo něj podle predikce z přiznání (§ 38a). Rozsahy se nesmí překrývat. Výši zálohy zadejte kladně; nula znamená, že se zálohy neplatí. Prázdnou, zápornou, nečíselnou nebo příliš vysokou částku, neexistující datum ani poznámku nad 255 znaků aplikace neuloží. Předpisy vzniknou pro první rok rozhodnutí a při zadaném konci i pro další roky, nejdál do roku 2050. U otevřeného konce předpisy každého dalšího roku založíte na kartě **Zálohy na daň a pojistné** tlačítkem **Zálohy pro tento rok**. Změna nebo smazání rozhodnutí přepočte nezaplacené předpisy ve všech rocích, kterých se týká, i ty s ručně upravenou výší; zaplacené zůstanou. Změna samotné poznámky předpisy nepřepočte. Nepodaří-li se některý rok přepočítat (například chybí daňové konstanty), rozhodnutí se uloží a předpisy toho roku zůstanou v původní výši. Upozornění nahoře na stránce rok i důvod vypíše. Příčinu odstraňte a klikněte na **Zopakovat přepočet**; stejně poslouží i tlačítko **Zálohy pro tento rok** v dotčeném roce. Karta ukazuje i předpis placení záloh napříč roky se stavem úhrady, který se určuje automaticky spárováním s bankovními platbami.

> [!TIP]
> QR platba záloh není součástí. Předpis slouží jako plánovací a párovací pomůcka.

### 43.11.9 Předfinalizační kontrola

Než přiznání **finalizujete**, systém nad kartami zobrazí panel **Předfinalizační kontrola** - sadu
kontrol, které dělá zkušená účetní ručně, aby se do XML nedostala tichá chyba. Každá kontrola má
stav **OK / upozornění** (nebo **nerelevantní** tam, kde se netýká daného typu poplatníka),
u problémů rovnou ukáže **částky a prokliknutelný rozpad**:

- **Účetní období uzavřeno** - období roku má být `uzavřené`/`schválené`, ne otevřené. Tlačítko
  otevře uzávěrku, chybí-li období, jeho založení s předvyplněným rokem. U DPPO firmy s podvojným
  účetnictvím (včetně neziskové organizace v režimu 504) je chybějící období **blokující**: přiznání
  by neslo nuly, které účetnictví nepodkládá, a finalizovat ho nejde. Kromě založení období nabídne
  kontrola tlačítko **Převzít podané přiznání**, které otevře na záložce Export převzetí přiznání
  podaného jinde. První zkrácený rok nové firmy ani období před změnou účetního roku blokaci
  nespouští, protože mají vlastní účetní období roku. U DPFO zůstává chybějící období upozorněním.
- **Neplatné uložené údaje** (jen nezisková organizace v režimu 504) - uložené snížení základu podle § 20
  odst. 7, dary, odečet ztráty, daňová úprava, doložený řádek nebo ruční úprava základu, která po pozdější změně účetnictví, daňového
  posouzení, právního profilu, evidence ztrát nebo po převodu roku na režim 504 už neplatí. Přiznání se načte a daň spočítá **bez** tohoto
  údaje, výpočet je proto jen **předběžný**. Nad kartami přiznání i v přehledu DPPO neziskové organizace je
  vidět uložená částka a zákonný limit nebo důvod. Uložená hodnota se sama nezmění: opravte ji, nebo ji
  odeberte tlačítkem **Odstranit z přiznání** a potvrzením. Když přílohu ztrát nejde
  sestavit kvůli evidenci, výpočet uložený odečet použije dál a upozorní jen na evidenci. Ručně zaevidovanou ztrátu
  pak smažte v kartě **Daňové ztráty** na záložce **Úpravy a odpočty**, její úprava nepomůže.
  Dokud přílohu nejde sestavit, odečet ztráty nejde ani zvýšit. Když hranice účetního období
  neodpovídají zdaňovacímu období (období nekončí posledním dnem měsíce), opravte je v **Nástroje → Uzávěrka**. Ostatní pole můžete mezitím ukládat. Kontrola je
  **blokující**: do opravy nejde přiznání finalizovat, vytvořit XML ani tiskovou sestavu, ani předepsat zálohy.
- **Obrat účtu 551 = účetní odpisy** - obrat účtu 551 musí odpovídat účetním odpisům karet
  majetku, se kterými počítá rozdíl odpisů (ř. 50/150); rozdíl = zápisy na 551 mimo odpisy karet,
  například karty v konceptu, zůstatková cena vyřazeného majetku nebo ruční zápis. Upozorní i na
  odpis roku, který je v převzatém deníku a modul majetku ho zaúčtoval podruhé. Tlačítka otevřou
  karty majetku a zápisy na 551 v deníku za období přiznání.
- **Karty majetku v konceptu bez odpisů na 551** (jen DPPO) - karta v konceptu, k níž jsou v deníku
  roku účetní odpisy, snižuje základ bez daňového odpisu. Jde-li o kladné odpisy v deníku převzatém
  z jiného programu, je kontrola **blokující**: přiznání nejde finalizovat, dokud karty nedoplníte
  a nezařadíte do užívání. Tlačítko **Zařadit převzaté karty** otevře hromadné zařazení
  (kapitola [Majetek](28_Majetek.md), 28.4.1). Ruční zápis se stejným číslem jako karta, záporný zůstatek (storno)
  a nezisková organizace dostanou jen upozornění.
- **Uzávěrkové zápisy mimo uzávěrkový typ** (jen účtující) - ruční zápis s řádky na 701, 702 nebo 710,
  typicky uzávěrka původního programu převedená jako běžný zápis. Převádí-li výsledkové účty, vynuluje
  výsledovku a výsledek hospodaření pro přiznání vyjde 0, proto je kontrola **blokující**. Seznam odkazuje
  na zápisy v deníku, tlačítko **Přeznačit na převzatou uzávěrku** jim s uvedeným důvodem změní typ
  (zaúčtování zůstane, viz [Uzávěrka](72_Uzaverka.md#prevzata-uzaverka-roku)). Druhou cestou je zápis stornovat.
- **Obrat účtu 543 = zadané dary (§ 20/8)** - dary na účtu 543 musí sedět s dary zadanými do přiznání.
  Tlačítko **Převzít dary z účtu 543** doplní obrat do souhrnné částky darů (u položkových darů
  otevře jejich úpravu); dar pod 2 000 Kč se odečíst nedá, proto ho ověřte.
- **Odečet daňové ztráty proti evidenci** (blokující) - viz [Daňové ztráty](#danove-ztraty-34).
- **Lhůta pro odpočty na výzkum, vývoj a vzdělávání** (blokující, DPPO) - nárok v tabulce F se
  uplatňuje nebo převádí po lhůtě § 34 odst. 4. Tlačítko **Otevřít tabulku F** vede k opravě:
  částku **Uplatněno nyní** vynulujte a zaškrtněte **Nárok na zbytek zanikl**
  (viz [Odečty § 34 odst. 4](#odecty-34-odst-4-dppo)).
- **Opravy nákladů proti původnímu nákladu** (blokující, jen nezisková organizace v režimu 504) - dobropis nebo
  storno má v daňovém posouzení jinou uznatelnou část, než jakou měl původní náklad, a základ daně kvůli tomu
  vychází nižší. Příklad: ostatní zdanitelný výsledek je 1 000 Kč, letošní neuznaný náklad 500 Kč a dobropis 119 Kč k nákladu
  loni uznanému. Zadáte-li dobropis jako neuznaný, vyjde základ 1 000 Kč, správně je 1 119 Kč. Původní náklad
  kontrola najde podle vazby dobropisu na fakturu, storna zápisu nebo společné alokace, dřívější rok čte z finálního přiznání, bez něj
  z potvrzeného daňového posouzení. Tlačítko **Otevřít daňové posouzení** vede
  k opravě, posouzení pak znovu potvrďte. V uzavřeném období ho nejdřív v uzávěrce znovu otevřete
  (u zkontrolovaného období před tím zrušte kontrolu, uzavřené následující období otevřete jako první). Schválené období
  a období po lhůtě pro znovuotevření knih otevřít nejde, opravu pak řeší přiznání připravené mimo tento výpočet.
  Rozhoduje společný výsledek: kontrola opraví všechny prokázané rozpory najednou a zastaví, jen když by
  základ vyšel vyšší. Zastaví i tehdy, když dopad opravené uznatelné části nejde spočítat.
  Opravy v činnosti, která není předmětem daně v uloženém posouzení ani po opravě, základ nemění a finalizaci nezastaví. K ověření se vypíše jen oprava bez doloženého původu
  nebo taková, která by ztrátu činnosti zmenšila.
- **Opravy nákladů k ověření** (upozornění, jen režim 504) - rozpory, které dohromady základ nesnižují
  (opravte je všechny najednou), oprava zčásti uznaného
  nákladu nebo odpisu (dobropis dokladu s uznanými i neuznanými řádky finalizaci zastaví, jen když do základu
  prokazatelně chybí jeho uznatelná část; má-li doklad řádky více činností, porovnejte dobropis s řádkem stejné činnosti;
  u dobropisu na nedaňovém účtu nebo dokladu je nula v pořádku, dokud se neuznané části všech dobropisů
  faktury dohromady vejdou do její neuznané části a faktura nemá stejnou činnost uznanou celou; dobropis z dřívějšího roku se
  počítá celý jako neuznaný a oprava v činnosti mimo předmět daně jako uznaná nejvýš do výše, v jaké byla tato činnost na faktuře uznaná)
  a oprava, u které účetnictví původní náklad neprokazuje (kromě oprav na nedaňovém účtu nebo dokladu). Patří sem i oprava loňského
  nákladu ve stejném fondu nákladů s letošním nákladem hrazeným z dotace nebo daru, když fond je čerpáním vyplněný a některá dotace
  nebo dar v letošním posouzení má ještě zbytek. Příklad: na náklad 100 Kč je dotace 100 Kč, dobropis 30 Kč k loňsku je ve stejném fondu a zadat jde
  jen 70 Kč. Zaplatilo-li se z dotace celých 100 Kč, přesuňte opravu do fondu jiného letošního nákladu téže činnosti a čerpání
  doplňte. Není-li takový náklad, zrušte vazbu na dotaci a jako uznatelnou zadejte jen část, kterou dotace nepokryje;
  dotace se pak v posouzení dál ukazuje jako nevyčerpaná, další rok ji proto znovu nečerpejte. Použilo-li se jen 70 Kč, protože se dobropis započetl proti platbě, je posouzení správné. Upozornění se ukáže i tehdy, když kontrolu
  nejde provést kvůli poškozeným vazbám zápisů nebo dřívějšího posouzení. Rezerv, opravných položek, aktivace,
  změny stavu zásob a odkladu nákladů na příští období se kontrola netýká. Ruční odklad v jednom zápisu s dalšími
  protiúčty (třeba 389 nebo 321) vypíše k ověření, protože v něm nejde poznat, co k čemu patří.
- **Právní forma firmy** (jen DPPO) - bez právní formy přiznání nepozná osobní společnost (ř. 201)
  ani obecně prospěšnou společnost. Tlačítko otevře **Nastavení → Firma**.
- **Oprávněná osoba podepisující přiznání** (jen DPPO) - jméno, příjmení a vztah k firmě (např. jednatel).
  EPO podání právnické osoby bez nich odmítne. Nepotřebuje je firma zastoupená daňovým poradcem nebo
  jinou fyzickou osobou. Tlačítko otevře část **Oprávněná osoba** v `Nastavení → Daně a účetnictví`.
- **Kód finančního úřadu a pracoviště** (DPPO i DPFO) - kód úřadu musí být z číselníku EPO
  (čtyřmístný kód pro mzdová podání sem nepatří) a pracoviště musí patřit k vybranému úřadu.
  Tlačítko otevře `Nastavení → Daně a účetnictví`.
- **VH přiznání = VH výsledovky** - výsledek hospodaření z přiznání se porovná s výsledovkou
  (nezávislá cesta výpočtu přes výkaz zisku a ztráty); rozdíl signalizuje chybu v mapování osnovy.
- **Rozvaha v příloze přiznání: aktiva = pasiva** (podvojné účetnictví podle vyhlášky 500/2002 Sb.) -
  rozvaha, kterou přiznání nese v příloze, se musí rovnat. Nejčastěji v ní chybí výsledek hospodaření
  minulého roku, jehož uzávěrka není dokončená. Kontrola tento rok pozná a tlačítko **Otevřít uzávěrku
  roku** k němu vede. Jiný rozdíl prověřte tlačítkem **Otevřít rozvahu** (počáteční stavy, zařazení účtů).
- **Nedaňové účty s obratem (ř. 40)** - informativní výčet nedaňových účtů s nenulovým obratem
  a částkami (drill-down do deníku), ať máte jistotu o řádku 40.
- **Zásoby způsobem A**. Porovnejte přičtení na řádku 40 s protokoly a tabulkou A.
  Při pozdější náhradě zkontrolujte výnos a dostupnou část dříve neuznaného
  nákladu po opravách ceny. Na řádku 140 neuplatňujte tutéž náhradu dvakrát.
  Změní-li se po přecenění splnění limitu reklamního předmětu nebo klesne
  náklad až po dříve uplatněné náhradě, projděte upozornění a s poradcem
  určete dotčené období. Starší podání se automaticky neopraví.
- **DPH přiznání za rok podána** - u plátce kontrola, že za všechna měsíční nebo čtvrtletní období DPH
  ve zdaňovacím období (u hospodářského roku i přes přelom kalendářních let) je přiznání k DPH označené
  jako podané. Vygenerované nebo stažené XML se nepočítá. Přiznání podaná předchozím programem nebo přímo
  v EPO zapíšete tlačítkem **Zapsat podání mimo MyÚčto** (viz [§ 49.6.2](49_Archiv_podani_a_rekonciliace.md#4962-zapiste-podani-mimo-myucto)).
  Kontrola je upozorněním a nenahrazuje doručenky z EPO.

U DPFO se jako **varování** zobrazují také nedokončená roční uzávěrka daňové evidence,
nezařazený příjem, bankovní
úhrada mimo vlastněný výpis, chyba peněžního deníku, nevyřešený přechod § 23 odst. 8,
neúplné osoby, činnosti nebo měsíce OSVČ. Výsledek kontrol se ukládá do neměnného
snapshotu. Nálezy finalizaci ani export nezakazují; před podáním je ověřte.

### 43.11.10 Situace, které aplikace v přiznání neumí

Nad předfinalizační kontrolou se u obou přiznání zobrazuje panel **Situace, které
aplikace v přiznání neumí**. Vzniká z povahy poplatníka a z účetních dat.
Všechny nálezy jsou žlutá **varování**. Finalizaci ani export nezastaví. Výjimky
jsou dvě: ručně zadaná účetní vyhláška u firmy, která v daném roce nevedla podvojné účetnictví (viz tabulka níže), a chybějící účetní období
(viz [§ 43.11.9](#43119-predfinalizacni-kontrola)). Aplikace tedy přiznání vydá, i když ho pro
danou situaci neumí sestavit správně, a kontrola schématu takovou chybu neodhalí. XML proto
nepodávejte, dokud neuděláte, co je u nálezu napsané.

Ke každému nálezu je napsané, **co s tím** - typicky „podejte přiznání za toto období
v portálu EPO ručně" nebo „opravte údaj v nastavení firmy".

Část povahy poplatníka aplikace z účetnictví poznat nemůže, proto se zadává
v `Nastavení → Daně a účetnictví`, část **Přiznání k dani z příjmů - povaha poplatníka**:

<!-- cols: 36 64 -->
| Pole | K čemu je |
|---|---|
| Typ poplatníka (§ 17 ZDP) | Kód z tiskopisu DPPO. Aplikace umí sestavit přiznání jen pro typ **1 (ostatní)**. Dokud typ nepotvrdíte, staví se přiznání jako pro typ 1. V účetním rámci 504 typ 1 nebo 3 určí [právní profil](#431120-pravni-profil-organizace-v-rezimu-504); na jiný typ zadaný v nastavení, například 2 (nerezident), aplikace upozorní. |
| Účetní vyhláška závěrky | V podvojném účetnictví se odvozuje z účinného účetního rámce, v daňové evidenci se zadává ručně. S vyhláškou **501, 502, 503, 325 nebo 410** aplikace přiznání DPPO s výkazy za rok mimo podvojné účetnictví nefinalizuje, s vyhláškou 504 ho ani neotevře; sestavte ho v EPO. Zůstala-li taková vyhláška uložená po přechodu na podvojné účetnictví, ukáže se pole **Vyhláška pro roky před podvojným účetnictvím**: vyberte v něm 500 a nastavení uložte. |
| Stav poplatníka + rozhodný den | Běžný / v likvidaci / v insolvenci / po fúzi nebo přeměně. |
| Veřejně prospěšný poplatník (§ 17a) | Spolek, nadace, ústav, církev, veřejná vysoká škola. |
| Investiční pobídka (§ 35a/§ 35b) | Nositel příslibu investiční pobídky. |
| ATAD / CFC (§ 23e-23h, § 38fa) | Omezení nadměrných výpůjčních výdajů, příjmy ovládané zahraniční společnosti. |
| Spolupracující osoba (§ 13) - OSVČ | Rozdělení příjmů a výdajů na spolupracující osobu. |
| Zahraniční příjmy se zápočtem (§ 38f) - OSVČ | Zápočet daně zaplacené v zahraničí, Příloha č. 3. |

Výchozí hodnoty odpovídají běžné firmě a OSVČ, takže je nechte být, pokud se vás netýkají.
Je-li rozhodný den změny stavu až po konci období přiznání, tento stav starší
přiznání neovlivňuje a upozornění se u něj neukáže. Výjimkou je OSVČ po rozhodnutí o úpadku:
dosud nepodané přiznání za předcházející rok může mít kód G (viz [§ 43.11.19](#431119-rozsah-a-co-aplikace-vedome-nepodporuje)). Při chybějícím nebo neplatném datu se zobrazí varování.
Vypnutý příznak ale **není tichý předpoklad**: kde jde podezření poznat z dat, aplikace se
ozve sama - u firmy s převažující činností z **finančního sektoru** (banky, investiční
fondy, pojišťovny, penzijní společnosti) upozorní na nepotvrzený typ poplatníka,
u **organizací sdružujících osoby** varuje na veřejně prospěšného poplatníka
a u **výroby elektřiny** upozorní na odpisy fotovoltaiky podle § 30b.

Ruční seznam nepodporovaných situací z [roční uzávěrky daňové evidence](74_Danova_evidence.md)
se do stejného panelu slévá - nálezy jsou na jednom místě, ne ve dvou seznamech.

### 43.11.11 Daňová (ne)uznatelnost nákladů (§ 25) - DPPO

Nedaňové náklady se u DPPO poznají podle příznaku **Daňová uznatelnost** na účtu v
[účtovém rozvrhu](66_Ucetni_osnova.md). Šablona rovnou označí jako nedaňové syntetiky
**513** (reprezentace), **528** (ostatní sociální), **543** (dary), **545** (pokuty a
penále), **549** (manka nad náhrady), **554** (účetní rezervy), **559** (účetní opravné
položky), **579** (finanční opravné položky). Rozpuštění účetních rezerv a opravných položek nad jejich
tvorbou v období (554, 559, 574 a 579 s nedaňovým příznakem) se vykáže na ř. 112. Analytiky **dědí** příznak ze syntetiky, a to při ručním založení i při importu z XLSX.
Změníte ho v účtovém rozvrhu tlačítkem **Označit jako nedaňový** nebo **Označit jako daňový**
([§ 66.3](66_Ucetni_osnova.md#663-krok-za-krokem-zalozit-analytiku)), případně sloupcem
`danove_uznatelny` v importu. Odpisy (551) a
daň z příjmů (59x) se neflagují - řeší se vlastní mechanikou (rozdíl odpisů, resp. vyloučení
z výsledku hospodaření).

### 43.11.12 Příjem mimo základ daně z příjmů (osvobozený, přefakturace)

Některé **vydané** doklady nejsou základem daně z příjmů - typicky:

- **Prodej movité věci osvobozený dle § 4 odst. 1 písm. c) ZDP** - např. vozidlo prodané po
  více než 1 roce od nabytí; u OSVČ na paušálu, kde věc nebyla v obchodním majetku, neběží
  ani 5letý test po vyřazení.
- **Přefakturace / průběžné položky** (§ 23 odst. 4 ZDP) - částka, která není ani příjmem,
  ani výdajem.

U takové faktury zaškrtněte v editoru **Osvobozeno od daně z příjmů** (volitelně doplňte důvod).
Příznak **nezahrne částku do základu daně z příjmů** (výkaz i optimalizátor; osvobozená část
se ukáže odděleně) a **nedotkne se DPH** - doklad zůstává v přiznání DPH i v obratu beze změny.

Osvobozený příjem nevstupuje ani do **rozhodných příjmů pro pásmo paušálního režimu** -
rozhodnými příjmy jsou podle § 2a odst. 5 ZDP příjmy ze samostatné činnosti a § 7a odst. 1
písm. b) bod 1 ZDP uvádí příjmy od daně osvobozené jako kategorii, kterou poplatník smí mít
*vedle* rozhodných příjmů. Na teploměru limitu 2 mil. Kč v Optimalizátoru se proto neobjeví.
U plátce DPH se počítá **částka bez DPH**, stejně jako u zdanitelného příjmu.

#### Souvislost se sociálním a zdravotním pojištěním (OSVČ)

U OSVČ se **vyměřovací základ** pojistného odvozuje z **daňového základu § 7**. Když částka
nevstoupí do základu daně z příjmů, zmizí i z vyměřovacího základu SP a ZP - jeden příznak
sedí na daň i na pojistné.

<!-- cols: 24 40 36 -->
| Veličina | Co znamená | OSVČ |
|---|---|---|
| **Vyměřovací základ** | z čeho se pojistné počítá | 55 % (SP) / 50 % (ZP) daňového základu § 7, nejméně roční **minimum**; u SP nejvýše 48× průměrná mzda |
| **Sazba odvodu** | kolik se odvádí | SP 29,2 %, ZP 13,5 %, nemocenské 2,7 % (drží roční daňové konstanty) |

> [!TIP]
> Snížení pojistného se projeví **jen nad rámec minimálního vyměřovacího základu**. OSVČ
> na zákonném minimu osvobozením příjmu na pojistném neušetří. U **s.r.o.** se SP/ZP z obratu
> netýká; příznak tam ovlivní jen základ DPPO. Vedlejší činnost pod **rozhodnou částkou**
> neplatí sociální pojistné vůbec.

### 43.11.13 Opravné a dodatečné přiznání (§ 141 DŘ)

Přepínačem **Řádné / Opravné / Dodatečné** nahoře zvolíte druh přiznání; každý druh je samostatný
záznam za totéž období.

- **Opravné** - plná náhrada řádného přiznání **před uplynutím lhůty** k podání (jen jedno).
- **Dodatečné** - po lhůtě, počítá se **rozdílově** proti **poslední známé dani**. Za jedno období
  jich lze podat **víc** (dodatečné č. 1, č. 2, ...). Pod přepínačem se u dodatečného zobrazí výběr
  **pořadí (č. N)**, tlačítko **Nové dodatečné** a **časová osa** dosavadních podání za období
  (stav, kdy bylo změněno/podáno).

Nové opravné nebo dodatečné přiznání převezme vstupy z posledního předchozího přiznání, přednost má uzamčené.
Nepřevezme důvody podání, datum zjištění, poslední známou daň a ztrátu ani přílohu účetní závěrky.
Dokud údaje neuložíte, stránka nahoře ukazuje, odkud pocházejí.

Omylem založené opravné nebo dodatečné přiznání odstraníte tlačítkem **Smazat koncept**. Jde to, dokud nebylo uzamčené
ani stažené do archivu, u dodatečných jen u posledního. Další dodatečné založíte, až předchozí dokončíte nebo smažete.

**Poslední známá daň** je daň, jak ji dosud pravomocně stanovil správce daně (§ 141 odst. 1 DŘ).
Aplikace ji u dodatečného předvyplní z **posledního podaného přiznání**, které tomu počítanému
předchází v řetězu **řádné → opravné → dodatečné č. 1 → č. 2 → ...** Rozdíl proti nově zjištěné dani
ukáže v přiznání a přenese do XML.

- Podané je přiznání, jehož podání je doložené v archivu podání. Přiznání, které je jen finalizované,
  základ nemění. Když podané přiznání vrátíte, přepočtete a znovu finalizujete, rozdíl se dál počítá
  proti částkám, které jste skutečně podali.
- Když je v archivu víc podaných přiznání téhož druhu, například dvě opravná, rozhoduje zapsaný čas podání.
  U dodatečně zaznamenaného podání proto zadejte skutečné datum, ne den zápisu.
- Pokud v archivu není doložené podání žádného předchozího přiznání (podávali jste mimo aplikaci),
  předvyplní se částka z posledního předchozího finálního a aplikace na to upozorní. Podání v archivu zaznamenejte, nebo částku ověřte.
- Pokud částky z podaných přiznání nejde spolehlivě určit, aplikace je neodhaduje a vyzve vás k ručnímu zadání.
  Dokud částku nezadáte, počítá se rozdíl proti nule.
- Aplikace předpokládá, že finanční úřad daň stanovil podle vašeho podání. Stanovil-li ji jinak, přepište
  částku podle jeho rozhodnutí. Ruční hodnota má vždy přednost. Když se liší od podaného přiznání, aplikace na to upozorní.
  K částce z podaného přiznání se vrátíte tak, že pole vymažete a přiznání uložíte.
- Dokud do pole nic nezapíšete, řídí se předvyplněná částka dalšími zaznamenanými podáními. Zapsaná částka
  zůstane, i když se s předvyplněnou shoduje. Změní-li se částka od posledního zobrazení, aplikace na to upozorní
  a přiznání finalizuje až po dalším potvrzení.

U **DPFO** se vyplní 6. oddíl: poslední známá a nově zjištěná daň s rozdílem (ř. 78 až 80) a daňová ztráta
s rozdílem (ř. 81 až 83). Daní se rozumí výsledek po slevách a daňovém zvýhodnění včetně daně ze samostatného
základu podle § 16a, daňový bonus má znaménko minus. Příklad: podaný bonus 5 000 Kč a nová daň 2 000 Kč dají rozdíl
7 000 Kč. Přiznání finalizovaná ve starší verzi bonus v podkladech nést nemusí; aplikace pak částku neodhaduje a
požádá vás o ruční zadání.

U **DPPO** se vyplní celý IV. oddíl: poslední známá a nově zjištěná daň s rozdílem (ř. 1 až 3)
a poslední známá a nově zjištěná **daňová ztráta** s rozdílem (ř. 4 až 6). Poslední známou
ztrátu aplikace předvyplní ze stejného přiznání jako daň, lze ji přepsat. Dodatečné přiznání tak
podáte i tehdy, když se mění jen ztráta. **Důvody podání** se přenesou do zvláštní přílohy XML.
V. oddíl a žádost o vrácení přeplatku se u dodatečného přiznání nevyplňují.

### 43.11.14 Převzetí podaného DPPO do vstupů přiznání

U DPPO lze v kartě **Export** v části **Rekonciliace proti podanému přiznání** nahrát XML DPPDP9 nebo DPPD10, které bylo skutečně podáno účetní nebo
upraveno na EPO. Aplikace nejprve zkontroluje typ formuláře a zdaňovací období (viz [pravidla období](#431114-prevzeti-podaneho-dppo-do-vstupu-priznani)) a potom porovná
formulářové řádky s aktuálním výpočtem. Zobrazí shody, rozdíly a hodnoty přítomné jen
v podaném souboru. Jde o read-only kontrolu: nahrání nic nezaúčtuje, nepřepíše přiznání
a soubor samo neoznačí jako přijatý finanční správou. Importní rekonciliace
skutečně podaného DPFO, DPHDP3 a KH není k dispozici.

Firma převedená z jiného programu nebo od účetní kanceláře má podaná přiznání za minulé roky,
ale v MyÚčtu jen účetnictví. Tlačítko **Náhled převzetí do vstupů** ve stejném bloku převezme
z podaného XML údaje, které z účetnictví neplynou:

- úpravy základu na jejich řádcích (ř. 20, 30, 61, 62, 65, 100 až 165 kromě ř. 150), texty ze
  zvláštní přílohy podání, když ji podání má;
- z ř. 40 a ř. 160 jen část nad to, co MyÚčto spočte samo (nedaňové účty, rozdíl zůstatkových
  cen vyřazeného majetku);
- zápočet daně zaplacené v zahraničí z tabulky I; vyňaté příjmy (ř. 210) a samostatný základ
  daně (ř. 331) podání po jednotlivých příjmech nenese, aplikace na ně upozorní a doplníte je ručně;
- odečet ztráty (ř. 230), odečty § 34 odst. 4 (ř. 242, 243), dary (ř. 260), slevy § 35 z tabulky H
  a zaplacené zálohy;
- u komanditní společnosti z přílohy č. 4 tiskopisu DPPD10 podíly komplementářů na odpočtech
  a slevách. Podíl na zisku a zahraniční příjmy doplňte ručně, náhled na to upozorní.

Výsledek hospodaření, odpisy a nedaňové účty spočte MyÚčto z účetnictví jako u každého
přiznání. Náhled nic neukládá: ukáže navržené vstupy a porovnání přiznání s nimi proti podání.
U každého řádku je vidět, zda je spočtený z účetnictví, ze vstupů, nebo jde o mezisoučet.
Po převzetí mají řádky ze vstupů sedět; rozdíl na řádcích z účetnictví je skutečný rozdíl mezi
účetnictvím a podáním a převzetí ho nezakrývá.

Tlačítko **Převzít do vstupů přiznání** vstupy uloží. U existujícího rozpracovaného přiznání se
po potvrzení přepíšou jen ruční položky, ztráta, odečty, dary a slevy; lhůta, účet pro přeplatek
a poznámky zůstanou. Finální přiznání převzetí nezmění. Převzít lze jen přiznání stejné firmy
(IČO) a roku, který je na obrazovce vybraný.

Rok podání se u porovnání i převzetí určuje podle účetního období se stejným začátkem a koncem. Přiznání za hospodářský
rok 1. 7. 2025 – 30. 6. 2026 proto patří k roku, pod kterým toto období vedete (2025):

- Liší-li se jen začátek a oba dny leží ve stejném kalendářním roce (podání od vzniku firmy 15. 3., účetní období
  od 1. 1.), porovnání i převzetí projde a aplikace ukáže upozornění s oběma rozmezími.
- Při jiné neshodě aplikace vypíše obě rozmezí a nic nepřevezme. Zkontrolujte, že jste
  nahráli správný soubor, případně opravte data účetního období.
- Není-li pro podání účetní období založené, jde převzít jen celý nebo zkrácený kalendářní rok (konec 31. 12. téhož
  roku). U hospodářského roku nebo prodlouženého prvního období nejdřív založte účetní období se stejnými daty.

Převzetí zároveň zapíše do evidence **daňových ztrát** ztrátu vzniklou v roce podání a ztrátu
uplatněnou na ř. 230, takže ztráty navazují mezi převzatými roky. Přebírejte proto roky od
nejstaršího. Když podání uplatňuje ztrátu, jejíž rok vzniku v evidenci chybí, aplikace na to
upozorní. Pokud jste například přiznání za období od července 2025 do června 2026 dříve převzali
do roku 2026 a jeho ztráta nebo uplatnění je tam stále evidované, aplikace zabrání druhému
zápisu při převzetí do roku 2025. Starší zápisy se samy nepřesunou, postupujte takto:

1. V náhledu převzetí použijte tlačítko **Zrušit převzetí za rok 2026**. Uplatnila-li ztrátu už další
   přiznání, náhled je nabídne také; začněte nejnovějším rokem.
2. Finální přiznání otevřete tlačítkem **Otevřít přiznání**, vraťte ho do rozpracovaného stavu
   a převzetí zrušte v kartě **Úpravy a odpočty** u převzatých položek.
3. Převezměte podání do správného roku.

Tlačítko **Zrušit převzetí** najdete v kartě **Úpravy a odpočty** u každého rozpracovaného přiznání se vstupy z podání.
Vymaže ruční položky, ztrátu, odečty, dary, slevy a ručně zadané zálohy přiznání a zápis ztráty, který
převzetí udělalo. Zálohy předvyplněné z banky, poznámky, ostatní vstupy a ručně evidované ztráty zůstanou.

Pro převod více let najednou slouží příkaz

```
php api/bin/tax-return-import.php --ico=<IČO> --filed=<soubor nebo adresář s XML> [--dry-run]
```

který z adresáře vybere za každý rok poslední podání firmy (dodatečné má přednost před
opravným a řádným) a roky zpracuje vzestupně. U více dodatečných přiznání rozhoduje pozdější datum
zjištění důvodů. Při shodném datu má přednost dodatečné opravné přiznání. Podání, jehož období nesouhlasí s účetním
obdobím, a rok s finálním přiznáním přeskočí, vypíše důvod a pokračuje dalším rokem. Nejde-li převzít pozdější
podání, nepřevezme místo něj ani starší přiznání se stejným začátkem nebo koncem období. Po odmítnutém podání nebo roce
končí kódem 2, i když ostatní roky převzal. S volbou `--year=RRRR` rozhoduje o kódu jen zvolený rok. Po opravě spusťte příkaz znovu; pokud už další roky
převzal a uplatňují ztrátu opraveného roku, přidejte `--replace-draft`, aby se uplatnění doplnilo do evidence ztrát. Volba `--replace-draft` přepíše existující
rozpracovaná přiznání, `--loss=RRRR:ČÁSTKA` doplní ztrátu roku, za který podání není,
a `--dry-run` jen vypíše náhled. Jednotlivou ztrátu bez podání lze zaevidovat i v aplikaci
tlačítkem **Zaevidovat ztrátu** v přehledu daňových ztrát.

### 43.11.15 Roční uzávěrka daňové evidence a snapshot DPFO

DPFO ze skutečných výdajů upozorní na nedokončenou roční uzávěrku podle § 7b.
Přiznání lze finalizovat i exportovat s tímto varováním.
Kontrolní seznam pokrývá deník, nepeněžní operace, majetek, zásoby, pohledávky,
závazky, vysoké nákupy, změny režimu a cizí měny. Zadávají se počáteční a konečné
stavy majetku, hotovosti, banky, zásob, pohledávek, ostatních aktiv, dluhů a rezerv.

Nepeněžní úpravy mohou být například zápočet, barter, naturální příjem, prominutý dluh,
soukromá spotřeba, manko, škoda nebo jiná úprava § 23. Směr **Zvýšení základu** nebo **Snížení základu** přímo
ovlivní § 7; volba **Pouze stavová evidence** pouze uloží auditní stopu. Aplikace právní směr neurčuje.
Tlačítko **Dokončit uzávěrku** rozepsané úpravy uzávěrky nejdřív uloží; když se uložení nepovede, uzávěrka zůstane rozpracovaná.
Zápornou, nečitelnou nebo příliš vysokou částku a datum úpravy mimo uzavíraný rok aplikace neuloží a důvod napíše
k poli. Směr úpravy proto vždy určujte volbou, ne znaménkem; prázdná částka je nula.
Finalizace uzávěrky vyžaduje všechny kontroly, vypořádaný roční koeficient § 76, vyřešené
blokery deníku a posouzené nadlimitní nákupy. Checklist potvrzuje provedení inventury,
nenahrazuje její fyzické podklady.

Finální DPFO uloží výpočet, podklady, kontroly, seznam zdrojových pohybů, XML a jejich
kontrolní otisky. Oprava podkladů vyžaduje znovu otevřít uzávěrku i přiznání a vytvořit
nový snapshot. Podrobnosti jsou v [Daňové evidenci](74_Danova_evidence.md#7499-rocni-uzaverka-danove-evidence).

### 43.11.16 Pojistné OSVČ - důležitá omezení

Měsíční profil eviduje aktivní, hlavní, vedlejší a přerušenou činnost a příznak, zda
se v daném měsíci uplatní minimum zdravotního pojištění. Tato data se používají při
orientačním výpočtu minim. Sociální vyměřovací základ vychází z 55 % základu § 7,
zdravotní z 50 %, oba s příslušnými minimy a maximem; vyměřovací základ i pojistné se
zaokrouhlují nahoru na celé Kč.

Export do XML pro ČSSZ je k dispozici pro roky 2025 (datová věta OSVC25) a 2026 (OSVC26).
Pro ostatní roky použijte výpočet z MyÚčta jako podklad pro odpovídající formulář na
ePortálu ČSSZ.

Přehled za 2026 obsahuje povinný oddíl H (údaje o daňovém přiznání). Povinnost podat
přiznání (ř. 39) MyÚčto odvodí ze stejného výpočtu jako přiznání DPFO: vzniká, když roční
příjmy přesáhnou zákonnou hranici nebo vyjde daňová ztráta. Výjimku zaměstnance s
podepsaným prohlášením aplikace neověří, v takovém případě ř. 39 upravte ručně. Je-li
přiznání DPFO za rok v MyÚčtu finalizované, označí podání elektronicky (ř. 40), a pokud vás
v **Nastavení firmy** zastupuje daňový poradce, i podání přes poradce (ř. 41). Prodlouženou
lhůtu (ř. 42) aplikace nezná, doplňte ji na ePortálu ČSSZ.

Oddíl F (ř. 35 až 37) nese novou měsíční zálohu na důchodové pojištění na příští rok
a měsíční pojistné na nemocenské pojištění (2,7 % z vyměřovacího základu na měsíc výkonu,
nejméně z minima roku, na který se platí; u přehledu za 2026 tedy 270 Kč). Při výkonu činnosti
méně než ve 4 měsících je ř. 37 nulový. Minimum 25 % průměrné mzdy (ř. 13), nižší sazbu
pracujícího důchodce ani paušální režim v příštím roce aplikace neeviduje; týkají-li se
vás, upravte oddíly B a F na ePortálu ČSSZ.

Exportované XML umí plně vyčíslit pouze jeden režim hlavní/vedlejší činnosti za rok.
Neodesílejte je bez ručního dokončení, pokud činnost začala, skončila či byla přerušena,
střídala hlavní a vedlejší režim, existovalo zaměstnání ovlivňující maximální základ,
nebo jde o novou OSVČ či jiný zvláštní režim. Údaje **Státní pojištěnec**, **Zaměstnání**,
**Nová OSVČ** a individuální vyměřovací základ nejsou do konečného pojistného zapojeny
ve všech zákonných kombinacích. Zdravotní přehled je pouze PDF pomůcka bez jednotného
podávacího XML. V těchto případech přepište údaje do formuláře instituce a ověřte je.

### 43.11.17 Termíny podání

- **Daň z příjmů FO (bez poradce):** **1. 4.** následujícího roku · **elektronicky:** **1. 5.**, připadne-li na víkend nebo svátek, nejbližší následující pracovní den (v roce 2026 tedy 4. 5.), **s poradcem:** **1. 7.**
- **Daň z příjmů PO:** dle účetního období (řádně 1. 4., elektronicky 1. 5., s auditem nebo poradcem 1. 7., vždy s posunem na pracovní den). U hospodářského roku se počítá od konce účetního období: tři měsíce, elektronicky čtyři, s daňovým poradcem nebo povinným auditem šest. Za období do 30. 6. 2026 je tedy termín 1. 10. 2026, elektronicky 2. 11. 2026 a s poradcem nebo auditem 4. 1. 2027. Stejně aplikace počítá termín v [Daňovém kalendáři](10_Prehled.md#10107-danovy-kalendar), splatnost doplatku na Přehledu i termín v Přehledu firem. Povinný audit bere z nastavení účetnictví firmy. Za období před změnou účetního roku jsou to vždy tři měsíce od jeho konce a za část roku před vstupem do likvidace 30 dnů ode dne vstupu, tyto lhůty prodloužit nejde.
- **Přehledy pojistného OSVČ:** do **1 měsíce** po lhůtě pro daňové přiznání.

Lhůtu do 1. 7. prodlužuje zastoupení daňovým poradcem nebo advokátem (kód
podepisující osoby 4b nebo 4c v `Nastavení → Daně a účetnictví`, část **Zastoupení a
podepisující osoba**). Obecný zmocněnec, například účetní kancelář bez osvědčení daňového
poradce, lhůtu neprodlužuje, u DPPO ji ale prodlouží i povinný audit (viz [Zastoupení a podepisující osoba](41_Vykazy_DPH.md#zastoupeni-a-podepisujici-osoba)).

### 43.11.18 Oznámení o příjmech plynoucích do zahraničí a zajištění daně

Platí-li firma daňovému nerezidentovi příjem ze zdrojů v České republice, vzniká
vedle vlastní srážky ještě samostatná oznamovací povinnost. MyÚčto pro ni
připraví dvě písemnosti:

- **Oznámení o příjmech plynoucích do zahraničí** podle § 38da (tiskopis
  25 5478). Podává se za každý jednotlivý příjem a každý druh příjmu zvlášť,
  nikoli souhrnně za rok. U licenčních poplatků, dividend a úroků se oznamuje
  i tehdy, když je příjem od daně osvobozený nebo když smlouva o zamezení
  dvojímu zdanění přiznává zdanění druhému státu.
- **Hlášení plátce daně o provedení srážky zajištění daně** podle § 38e
  (tiskopis 25 5544). Podává se ke každému zajištění daně sraženému poplatníkovi,
  který není daňovým rezidentem státu EU ani EHP, a to z příjmu, který srážkové
  dani nepodléhá.

> [!WARNING]
> Ani jedna z těchto písemností není mzdové podání. Týkají se plateb
> do zahraničí, typicky licenčních poplatků, dividend, úroků nebo odměn za služby,
> a s výplatní listinou nemají nic společného. Mzdový modul zdaňuje srážkovou daní
> jedině příjmy podle § 6 odst. 4, a ty jsou z oznamovací povinnosti výslovně
> vyloučené (§ 38da odst. 5 písm. b)). Zajištění daně se ze záloh na příjem ze
> závislé činnosti nesráží vůbec (§ 38e odst. 1 poslední věta). Číselník druhů
> příjmu proto pro závislou činnost žádný kód nemá. Obrazovka je z téhož důvodu
> dostupná i firmě, která mzdy vůbec nevede: kdo platí licenční poplatek do třetí
> země, má povinnost stejně.

**Kde to najdete.** Obrazovka je v menu `Daně → Příjmy do zahraničí` (komerční modul). Oba tiskopisy
se v archivu podání řadí do složky **Příjmy nerezidentů**. Ke čtení stačí
oprávnění pro sestavy, ke stažení XML navíc právo exportovat.

**Údaje zadáváte ručně, a je to záměr.** Aplikace tyto platby nikde neeviduje:
z mezd nevznikají a přijaté doklady srážkovou daň ani zajištění nenesou. Cokoli
by se tu odvozovalo, by znamenalo podat nepravdivé oznámení, proto je formulář
prázdný. Sám doplní jen to, co skutečně ví:

- větu o plátci z údajů firmy,
- cílový finanční úřad podle nastaveného kódu FÚ; není-li vyplněný, dosadí se
  FÚ pro Prahu 1 a podání dostane varování, ať kód ověříte,
- skupinu druhu příjmu podle vybraného kódu z číselníku,
- kontroly proti tiskopisu a validaci proti XSD.

Vyplňuje se poplatník, tedy typ (fyzická osoba, obchodní společnost, sdružení,
jiná právnická osoba, státní nebo mezinárodní organizace, ostatní), jméno nebo
název, daňová identifikace ve státě rezidence a adresa. **Stát daňové rezidence
je povinný a nesmí být Česká republika** - jde z definice o nerezidenta.
U fyzické osoby musí být uvedeno buď datum narození, nebo daňová identifikace.

U oznámení podle § 38da se dále zadává druh příjmu ze zveřejněného číselníku,
sazba daně, způsob úhrady, datum úhrady **nebo** rok úhrady (právě jedno z toho),
částky, kurz a jeden odvod sražené daně. Nulovou sazbu, tedy osvobozený příjem,
formulář přijme jen u licenčních poplatků, dividend a úroků; u osvobozeného
příjmu se naopak odvody nevyplňují. U hlášení podle § 38e se zadává druh
zdanitelného příjmu volným textem, sazba zajištění (1 %, 10 %, odkaz na § 16
nebo § 21, případně nula jen v následném hlášení), příjem před srážkou,
zajištěná částka a rozhodná data. Zajištění se zaokrouhluje na celé koruny
nahoru.

**Co aplikace nehlídá.** Osvobozené úroky se oznamují až od okamžiku, kdy jejich
úhrn za kalendářní měsíc přesáhne 300 000 Kč (§ 38da odst. 5 písm. a)). Aplikace
takový úhrn nevede, protože platby do zahraničí neeviduje, takže limit posoudíte
sami a pod ním oznámení prostě nezakládáte. Nehlídá ani lhůty: oznámení se podává
ve lhůtě pro odvod sražené daně, u osvobozeného příjmu do 31. ledna
následujícího roku. Tyto tiskopisy proto nemají řádek v daňovém kalendáři.
**Vyúčtování zajištění daně se nepodává vůbec** (§ 38e odst. 12).

**Výstup a odeslání.** Tlačítko **Vygenerovat a stáhnout XML** vytvoří jedno
podání k jedné platbě, uloží je do archivu podání i s otiskem a stáhne. Odtud
pokračujete stejně jako u ostatních písemností EPO, tedy asistovaným nebo přímým
podáním; postup je v kapitole
[EPO podání, archív a daňová rekonciliace](49_Archiv_podani_a_rekonciliace.md).
Obrazovka sama nevede seznam ani koncepty: každé odeslání formuláře je jedno
hotové podání, historii hledejte v archivu. Na uzávěrku DPH se tato podání
nenavazují, protože se týkají jednotlivé platby.

Nesrovnalosti, které podání nezablokují, se uloží jako varování, například
následné hlášení bez data zjištění důvodů nebo bez poznámky, ke které původní
písemnosti patří, chybějící odvod u neosvobozeného příjmu, nebo úhrn odvodů
odlišný od sražené daně. Přečtěte si je před odesláním.

Formulář zatím neumí víc odvodů sražené daně v jednom oznámení, byť je tiskopis
připouští, a nepracuje s řádky 27a a 27b (příjem navýšený o povinné pojistné).
Nevytváří textovou přílohu; takový případ dokončete v EPO.

**Zástupce.** Je-li ke dni vytvoření XML v evidenci zastoupení platný zástupce
(`Nastavení → Daně a účetnictví`, část **Zastoupení a podepisující osoba**), vyplní se
jako podepisující osoba do obou písemností, stejně jako u přiznání DPH a daně z příjmů.
Oznámení ani hlášení nemají pole "podává daňový poradce", uvede se jen zástupce
a jeho kód. Lhůtu prodlužují jen kódy 4b a 4c; u ostatních kódů, například obecného
zmocněnce 4a, aplikace uloží k podání varování.

### 43.11.19 Rozsah a co aplikace vědomě nepodporuje

Aplikace pokrývá **řádné, opravné i dodatečné** přiznání DPPO (s.r.o./a.s., kalendářní rok i
**hospodářský rok**, česká rezidence) a DPFO (OSVČ § 7 automaticky; § 6 z potvrzení
zaměstnavatele, § 8/§ 9/§ 10 jako ruční vstupy), pojistné OSVČ vč. nemocenského, XML
validované proti XSD a **e-podání pro ČSSZ** (Přehled OSVČ jako validovaná XML datová věta
k nahrání na ePortál ČSSZ / do datové schránky).

Pojistné (sociální i zdravotní) se v přehledech zaokrouhluje **na celé koruny nahoru**.
Shodu s datovou větou ČSSZ lze očekávat jen u podporovaného celoročního režimu.

Přehled pro **zdravotní pojišťovny** je pouze PDF pomůcka, protože pojišťovny
nemají jednotné veřejné schéma. Přímé odeslání na EPO ani ePortál ČSSZ tato
obrazovka neprovádí: XML stáhněte a nahrajte na mojedane.gov.cz, resp. ePortál ČSSZ.

Pokud náhled nebo XSD projde, znamená to strukturální a implementovanou obsahovou
kontrolu, nikoli potvrzení věcné správnosti každého daňového případu. Chybějící případ
dokončete v EPO a archivujte právě finální odeslanou verzi.

#### Typ přiznání (položka 04)

U DPPO ho najdete na kartě **Úpravy a odpočty** v poli **Typ přiznání (položka 04)**. Bez vlastní
volby ho aplikace určí sama:

- **M** (za období počínající dnem vzniku poplatníka, bez ohledu na délku) použije, když první
  účetní období v aplikaci začíná dnem vzniku firmy podle ARES.
- **L** (za období předcházející změně zdaňovacího období) použije u období před změnou účetního roku.
- **B** (při vstupu do likvidace) použije u části roku před vstupem, **C** (v průběhu likvidace) u období po něm.
- **A** (za zdaňovací období) použije ve všech ostatních případech.

Je-li období v aplikaci první a den vzniku není známý, panel **Situace, které aplikace v přiznání
neumí** na to upozorní a nabídne volbu M, A nebo L i tlačítko **Ověřit den vzniku v ARES**. Typ A
vyberte, existovala-li firma dřív a jen vedla daňovou evidenci nebo účtovala v jiném programu.
Vaše volba má přednost, zapíše se do XML a už finalizované přiznání nezmění.

#### Co aplikace vědomě nepodporuje

Následující případy nejsou „zatím", ale rozhodnutí. Aplikace
na ně upozorní v panelu [Situace, které aplikace v přiznání neumí](#431110-situace-ktere-aplikace-v-priznani-neumi)
ještě před podáním, pokud je pozná z dat nebo je máte zadané v nastavení firmy. Prázdný panel proto
neznamená, že se vás žádný netýká. Upozornění přiznání nezastaví: jde finalizovat i stáhnout
a kontrola schématu v něm chybu nenajde. Přiznání proto dokončete v EPO.

<!-- cols: 34 66 -->
| Případ | Jak se projeví |
|---|---|
| Investiční fond, investiční nebo penzijní společnost, banka, pojišťovna | Aplikace jen upozorní. Přiznání sestaví jako pro běžnou firmu: zadaný typ poplatníka do XML zapíše, ale chybí údaje, sazby a výkazy zvláštních režimů a vyhlášek 501/502/503. Sestavte ho v EPO. Vyhlášku zadanou ručně popisuje [§ 43.11.10](#431110-situace-ktere-aplikace-v-priznani-neumi). |
| Daňový nerezident, stálá provozovna | Při typu poplatníka 2 aplikace jen upozorní. Do XML zapíše typ 2 (v účetním rámci 504 typ podle právního profilu), ale základ daně počítá jako rezidentovi, tedy ze všech příjmů v účetnictví. Přiznání sestavte v EPO jen z příjmů, které se v ČR zdaňují. Sídlo mimo ČR samo o sobě nerezidenta nedělá (rozhoduje místo vedení podle § 17 odst. 3 ZDP), proto je samotné zahraniční sídlo jen upozorněním. |
| Likvidace | Po akci **Vstup do likvidace** v účetních obdobích aplikace sestaví přiznání za část roku před vstupem (typ B) i za období v průběhu likvidace (typ C), viz [§ 72.3](72_Uzaverka.md#723-krok-za-krokem-zalozit-ucetni-obdobi). Úpravu základu daně ke dni vstupu (§ 23 odst. 8 zákona o daních z příjmů) zadejte ručně. Dokud období rozdělené není, na likvidaci jen upozorní. Přiznání při podání návrhu na rozdělení likvidačního zůstatku sestavte v EPO. |
| Insolvence, fúze nebo přeměna | Aplikace jen upozorní. Přiznání DPPO vydá za celé účetní období s běžným typem (A, M nebo L), i když úřad čeká jiný typ a často i kratší období. Hláška vám řekne, který typ to je; s ním přiznání podejte v EPO. OSVČ v insolvenci podává zvláštní přiznání za část roku (ř. 04, kód A po rozhodnutí o úpadku, kód B po konečné zprávě) a s kódem G za rok před úpadkem, pokud ho ještě nepodala a lhůta neuplynula. Ostatní lhůty pro podání zůstávají v průběhu insolvence zachované. Aplikace kód nevyplní a přiznání sestaví za celý kalendářní rok. Kód G doplňte v EPO, u přiznání za rok před úpadkem na něj aplikace neupozorní. Za část roku elektronický formulář podat nejde, způsob podání i přiznání za zbytek roku úpadku ověřte u finančního úřadu. |
| Investiční pobídky (§ 35a/§ 35b) | Aplikace jen upozorní. Slevu na dani nespočítá a do přiznání ji nezapíše, její podmínky se sledují roky zpětně mimo účetnictví. Přiznání sestavte v EPO včetně tabulky H. |
| ATAD, CFC (§ 23e-23h, § 38fa) | Aplikace jen upozorní. Úpravy základu daně nepočítá, základ v přiznání může být podhodnocený. Úpravy spočítejte ručně a doplňte je v EPO. |
| Atypické zdaňovací období | Aplikace jen upozorní, pokud období neodpovídá kalendářnímu ani hospodářskému roku, nebo je delší než dvanáct měsíců a nejde o prodloužené první období. Změnu účetního roku a vstup do likvidace zadejte v účetních obdobích ([§ 72.3](72_Uzaverka.md#723-krok-za-krokem-zalozit-ucetni-obdobi)), taková období aplikace podporuje a neupozorňuje na ně. **Hospodářský rok podporovaný je** - jen na něj upozorní, protože se posouvají lhůty a zálohy. Sazba daně a roční konstanty se u každého období berou z roku, ve kterém období začalo (§ 21 odst. 7 zákona o daních z příjmů). Platí to i pro prodloužené první období. Limit odečtu darů se řídí koncem období. U zkráceného prvního období hospodářského roku aplikace daň takto spočítá, přiznání ale podejte v EPO. |
| První období nové firmy | Aplikace typ přiznání M použije sama, začíná-li první účetní období dnem vzniku firmy podle ARES. Není-li den vzniku známý, upozorní a typ vyberete sami, viz [Typ přiznání](#typ-priznani-polozka-04). |
| Spolupracující osoba (§ 13) - OSVČ | Aplikace jen upozorní. Vazbu mezi poplatníky nevede a podíl spolupracující osoby neodečte, dílčí základ § 7 je proto v přiznání vyšší, než jaký vám náleží. Rozdělení příjmů a výdajů doplňte v EPO. |
| Zahraniční příjmy se zápočtem (§ 38f, Příloha č. 3) - OSVČ | Aplikace jen upozorní. Evidenci příjmů a daní po státech nevede, Příloha č. 3 v přiznání chybí a zápočet se neuplatní. Přílohu vyplňte v EPO. Na samostatný základ daně podle § 16a upozorní i bez zapnutého příznaku. |
| Ř. 63, 163 a 319 DPPO (§ 23e až 23h a § 38fa ZDP) | Řádky pro omezení výpůjčních výdajů a ovládané zahraniční společnosti se nevyplňují. Doplňte je v EPO. |
| Účetní odpisy hmotného majetku mimo zákonnou definici (§ 24 odst. 2 písm. v) | Evidence majetku ten režim nerozlišuje, ř. 12 tabulky B za hmotný majetek zůstane prázdný - doplňte ho v EPO. Fotovoltaiku § 30b (ř. 9) i nehmotný majetek pořízený od roku 2021 (ř. 12) aplikace vyplní sama. |
| Zvláštní příloha k ř. 62 | Slovní popis, ne dopočet. Aplikace na ni upozorňuje, text napíšete v EPO. U rámce 504 ji k částkám převedeným z daňového posouzení (řádky 62 a 162) doplní aplikace. |

### 43.11.20 Právní profil organizace v režimu 504

V nabídce Účetnictví otevřete **DPPO neziskové organizace**. Obrazovka předvybere poslední
ukončené období, které ještě není uzavřené. Uzavřené období předvybere, jen když má potvrzený
právní profil. Jinak otevře období, které právě běží, stejně jako když poslední ukončené období
má jiný účetní rámec nebo leží mimo podporovaná pravidla. Odkaz z jiné stránky otevře své období
a jiné období vyberete přímo pod nadpisem, vedle stavu období. Máte-li na stránce rozepsané údaje, změna období
i **Obnovit podklady** se nejdřív zeptá, zda je zahodit.

Obrazovka se ovládá stejně jako průvodce uzávěrkou: vlevo je seznam kroků **Postup**, vpravo jen vybraný krok.
Po otevření je vybraný krok, který je na řadě. Kliknutím otevřete kterýkoli jiný, i hotový nebo zatím nedostupný;
nedostupný krok řekne proč. Přepnutím kroku se rozepsaný formulář neztratí, seznam u něj uvede **neuložené změny**.
Po dokončení kroku obrazovka potvrdí, co se uložilo, a přejde na další. Když se uložení nepovede, zůstane u svého
kroku i s hláškou. Je-li výsledek nejistý, například po výpadku spojení, nabídne u profilu a úspor **Ověřit a zopakovat
stejné potvrzení** a u snížení **Ověřit výsledek uložení návrhu**. Akceptaci a odstranění neplatného vstupu ověří sama;
když se to nepovede, zvolte **Obnovit podklady**.

1. **Právní profil:** výběr právní formy, daňového postavení a právního základu, viz níže. Potvrzený profil ukáže souhrn
   a upravíte ho přes **Změnit profil**. V uzavřeném období profil změnit nejde.
2. **Daňové posouzení:** stav posouzení období a odkaz na něj. Jeho dílčí kroky jsou popsané
   v [§ 72.13](72_Uzaverka.md#7213-danove-posouzeni-cinnosti-v-ramci-504).
3. **Připravenost výpočtu:** kontrola podkladů, viz níže.
4. **Snížení podle § 20:** nepovinné. Dokud výpočet není k dispozici, krok řekne proč. Uložené snížení obrazovka
   zná až po ověření připravenosti, do té doby je krok **neověřeno**.
5. **Použití daňové úspory:** ukáže se, jen když nějaká úspora existuje, viz níže.
6. **Akceptace výpočtu:** potvrzení správce firmy, viz níže.
7. **Přiznání DPPO:** dostupné operace a odkaz na přiznání. Krok je **připraveno**, když přiznání jde dokončit
   a podat, a **hotovo**, až je dokončené; stránka to pozná po ověření připravenosti.

Plné tlačítko je v panelu kroku nejvýš jedno a ukazuje, co udělat teď. Když k němu nemáte právo, krok řekne, kdo ho udělá.
V hlavičce zůstávají **Obnovit podklady** a **Daňové posouzení**.

V právním profilu nabídne pole **Daňové postavení** jen možnosti přípustné pro zvolenou právní formu; jedinou možnost
vyplní samo. **Právní základ rozhodnutí** vyberete ze seznamu ustanovení pro danou formu, jiný text zapíšete přes
**Jiné ustanovení**. Když změna právní formy zruší volbu, která k ní nepatří, obrazovka na to upozorní. Před potvrzením
profilu i použití úspory se pod formulářem ukáže rekapitulace po položkách.

Krok **Použití daňové úspory** nabídne formulář v období, ve kterém se úspora používá, u ostatních úspor nabídne přepnutí
na toto období. Seznam kroků uvádí, kolik je použito a kolik zbývá, a krok vypíše náklady, na které jste úsporu použili.
Úsporu použijte před dokončením přiznání, jinak se její nevyužitá část přičte k základu daně.

Když se posouzení, profil, akceptace nebo přiznání mezitím změní v jiné záložce prohlížeče, obrazovka se po návratu načte znovu
a připravenost je potřeba ověřit znovu. Máte-li na ní rozepsané údaje, zůstanou a všechny kroky jsou **neověřeno**. Platný stav
ukáže, až údaje uložíte, zrušíte, nebo zvolíte **Obnovit podklady**.

Právní profil obsahuje výslovně zvolené postavení poplatníka, druh organizace a doložené
rozhodné skutečnosti. Oprávněný uživatel jej může potvrdit; předchozí potvrzení zůstávají
v historii. Změna podkladů vyžaduje nové potvrzení profilu. Daňové posouzení přebírá postavení
z profilu a připíná jeho revizi; nová revize se stejným postavením potvrzené posouzení nezneplatní,
jiné postavení vyžaduje obnovu konceptu a nové potvrzení posouzení; do té doby změnu hlásí kontrola před uzávěrkou ([§ 72.13](72_Uzaverka.md#7213-danove-posouzeni-cinnosti-v-ramci-504)).

Výpočet vyžaduje podvojné účetnictví a rámec 504 v celém skutečném období,
potvrzený právní profil a aktuální potvrzené daňové posouzení. Podporovaný
interval musí celý ležet uvnitř pravidel pro roky 2024 až 2026. Snížení
základu a související úsporu upravujte podle doloženého právního titulu;
uložení změny vyžaduje oprávnění k zápisu výkazů.

Obrazovka rozlišuje **Výpočet**, **Finalizaci**, **Export XML** a **Podání**.
U nedostupné operace ukáže konkrétní důvod a připnutou verzi formuláře.
Nedostupnost formuláře nebrání samostatně podporovanému výpočtu. Převzetí
výpočtu neautorizuje podání. Finalizace vytváří neměnný důkaz podkladů,
daňových ztrát, výkazů a XML. Export a odeslání znovu kontrolují příslušné
podmínky; před odesláním musí odpovídat také aktuální finální podklady.

Načtení obrazovky podklady DPPO nesestavuje. Připravenost výpočtu ověříte
tlačítkem **Ověřit připravenost výpočtu**. Obrazovka pak v části **Připravenost
výpočtu** ukáže v tabulce čtyři kontroly se závažností a důvodem; opravu nabídne tlačítko u příslušného řádku:

- **Podklady a daňové posouzení:** podklady bez zjištění a aktuální potvrzené
  posouzení. Odkaz vede do daňového posouzení období. U neúplných podkladů kontrola ukáže počet
  řádků, které nejde použít, i počet zjištění na nich; jeden řádek jich může mít víc. V uzavřeném období posouzení změnit nejde a krok to vysvětlí. Přibude-li po potvrzení řádek bez
  úplného členění, krok žádá nejdřív opravu podkladů, nové potvrzení by s nimi neprošlo.
- **Právní profil:** potvrzený profil vybraného období. Chybí-li, tlačítko přejde na první krok a začíná se u něj.
- **Shoda profilu s posouzením:** postavení v posouzení odpovídá právnímu profilu.
  Krok ukáže také revizi profilu připnutou potvrzeným posouzením a aktuální revizi;
  jiná revize se stejným postavením chybou není. Odkaz vede do daňového posouzení.
- **Návaznost na výkazy:** výsledek posouzení navazuje na řádek 62 výsledovky
  a podklady výpočtu DPPO jsou úplné. Úpravy, dary a snížení zadané v přiznání
  ověří až výpočet přiznání, kde je také opravíte. Je-li výsledek minulého roku stále ve
  schvalovacím řízení (účet 931), rozvaha pro přiznání nejde sestavit a krok vyžaduje opravu.
  Odkaz otevře uzávěrku období s kartou **Rozhodnutí o výsledku hospodaření**; vidí ho uživatel
  s právem uzavírat období. Je-li předchozí rok v MyÚčtu, musí být schválený; výsledek převzatý
  počátečními stavy prvního roku jde rozhodnout rovnou. Výsledek z převodu z vyhlášky 500 se
  rozhoduje v detailu převodu. Karta v obou případech ukáže důvod a odkaz. Stejný důvod a odkaz ukáže i obrazovka **Daň z příjmů**.
  Dokud přiznání nejde spočítat, chybí odhad doplatku DPPO i v přehledech a predikcích.

Hláška „Některé účetní řádky nejdou použít pro daňové posouzení“ znamená, že řádkům
výnosů a nákladů chybí činnost, druh činnosti, daňové zařazení nebo společná alokace,
členění nemá platný význam, není doložen jeho původ, nebo nesouhlasí se společnou
alokací. V daňovém posouzení se ukáže i u složeného zápisu fondu, který nejde
jednoznačně rozdělit. Které řádky to jsou, proč a jak je opravit, ukáže část
**Zjištění podkladů** v daňovém posouzení období. Rozepsaný koncept posouzení po opravě
ještě obnovte, pracuje s podklady zachycenými při svém založení nebo poslední obnově.

Když výpočet neziskové organizace zastaví chyba v **Daně → Daň z příjmů**, stránka
pod hláškou nabídne cestu k opravě: u neúplného členění **Otevřít zjištění podkladů**,
u nevypořádaného výsledku minulého roku rozhodnutí o výsledku v uzávěrce období,
u ostatních chyb DPPO neziskové organizace **Otevřít DPPO neziskové organizace**. Jiné
chyby vysvětlí jen hláška, u nezařazeného účtu s jeho číslem. Vše se otevře ve stejném
účetním období, jaké máte zvolené v přiznání. Když stránka období zvoleného roku
nezná, nabídne DPPO neziskové organizace; pokud období roku neexistuje, DPPO upozorní,
že zobrazuje jiné období. Až období založíte, přepne na něj akce **Obnovit podklady**.
Když uložení nebo finalizaci zastaví chyba výpočtu, odkaz se otevře v nové záložce
a rozepsané úpravy přiznání zůstanou na stránce. Pokud ale přiznání mezitím změnil
někdo jiný, stránka načte jeho aktuální verzi. Odkazy vidí uživatel s přístupem do
účetnictví, odkaz na rozhodnutí o výsledku uživatel s právem uzavírat období.

Výpočet se zastaví na první chybě; kroky, ke kterým se nedostal, zůstanou
neověřené. Chybějící právní profil a chybějící potvrzené posouzení se ale ukážou
současně. Chyba, která nepatří žádnému kroku (například jiný účetní rámec v části
období nebo období mimo podporovaná pravidla), se ukáže samostatně pod kroky.

Teprve po úspěšné kontrole jde zadat snížení a akceptovat výpočet. Akceptaci provede správce firmy
v kroku **Akceptace výpočtu**; odvolat ji může kdykoli. Akceptace ani její odvolání výsledek kontroly nemění,
použití úspory ano a připravenost je pak potřeba ověřit znovu. Akceptované a připravené přiznání otevře
**Otevřít přiznání a podání**. Samotný výpočet otevře už před akceptací odkaz **Zobrazit výpočet daně**.

V **Uzávěrka → Daňové posouzení** zvolte u řádku podkladů **Posoudit**. Rozhodnutí se otevře v bočním panelu nad seznamem, takže v podkladech zůstanete na stejném místě. **Právní titul** vyberete ze seznamu titulů, které pravidla pro daný řádek a postavení poplatníka připouštějí. U nerozhodnutého výnosu na účtech **682** (dary), **684** (členské příspěvky) a **691** (provozní dotace) i na jejich analytikách je titul předvyplněný s označením **Návrh podle účtu**. Návrh ověřte podle smlouvy nebo rozhodnutí o poskytnutí dotace. U příspěvku obce zaúčtovaného na 682 změňte navržený dar na **Provozní dotace z veřejného rozpočtu** jen tehdy, pokud podklady tento titul dokládají. Při použití tohoto titulu musíte veřejný zdroj dotace výslovně potvrdit i u účtu 691. Titul platí až po uložení. Do té doby zůstává řádek neposouzený. Rozhodné skutečnosti i odůvodnění vyplňujete vždy sami. Uložené rozhodnutí návrh nemění. Stejně předvyplní titul i panel **Rozhodnout skupinu** (viz níže), pokud ve skupině není řádek rozhodnutý jiným titulem. Návrh se nezobrazí u řádku, který už má rozhodnutí uložené k období, ani u skupiny s takovým řádkem; použijte ho v oddílu **Posouzení uložené k období**, a pokud se řádek od uložení změnil, zvolte tam v náhledu **Rozhodnout řádek**. Rozhodnutí uložené pro jiné postavení poplatníka návrh neovlivní. Po náhledu uložení nebo použití rozhodnutí k období a po jejich zrušení se návrhy přestanou nabízet, dokud v konceptu neuložíte další rozhodnutí nebo stránku neotevřete znovu. Nezobrazí se ani, dokud po obnově konceptu čekají nevyřízené návrhy přenosu, a na účtu 684 u společenství vlastníků jednotek a u ručního konceptu bez doloženého druhu organizace, protože příspěvek vlastníka na správu domu není členský příspěvek. Podle titulu a dalších odpovědí panel nabídne jen rozhodné skutečnosti, které pravidla čtou; povinná pole mají hvězdičku a chybějící hodnotu aplikace označí přímo u pole. Skutečnosti, které nový titul nepoužívá, se po změně titulu neuloží. U nákladu záleží titul na postavení poplatníka, nápověda pod výběrem říká, co platí pro váš koncept. U úzkého základu daně (§ 18a odst. 1 písm. a) ZDP) patří náklad nepodnikatelské činnosti pod **Náklad nepodnikatelské činnosti pro roční test**. Aplikace do ročního testu dané činnosti zahrne jen uznatelnou část nákladů s tímto titulem. Běžný náklad podnikatelské činnosti patří pod **Náklad na dosažení zdanitelných příjmů**. U ostatních postavení poplatníka aplikace roční test činností neprovádí. U obou titulů záleží na zadané uznatelné částce. U ruční metody rozhoduje konečný režim, který zvolíte. U nákladu zadejte **Uznatelnou část nákladu před vyloučením financování** v Kč. U záporného nákladu zadejte zápornou uznatelnou část nebo nulu. U povinně neuznatelného nebo vyloučeného nákladu aplikace nastaví nulu, stejně jako u nákladu, u kterého nulu určuje podklad (například náklad společenství vlastníků jednotek s podkladem z modulu nemovitostí), a u ruční metody při konečném režimu **Osvobozeno** nebo **Mimo předmět daně**. Má-li druh činnosti řádku na záložce **Činnosti** doložené cenové skupiny, je **Skupina činnosti** povinná u příjmu, nákladu i zúčtování fondu a u daru přijatého na fond, který vstupuje do ročního testu činnosti (viz níže); bez doložených skupin se neuvádí. U ruční metody panel nabídne jen **Způsob zdanění**, který pravidla ke zvolenému konečnému režimu připouštějí; má-li režim jediný způsob, doplní ho sám. Po uložení zůstanete na stejné stránce podkladů a uložené rozhodnutí uvidíte u řádku. Pak spusťte **Náhled**.

Úrok z prostředků **veřejné sbírky** je od daně osvobozený podle § 19 odst. 1 písm. y) ZDP a patří na řádek 110. U titulu **Bankovní úrok** odpovězte **Ano** na otázku **Jde o úrok z prostředků veřejné sbírky?** a potvrďte, že se sbírka koná k účelu podle § 15 odst. 1 nebo § 20 odst. 8 ZDP. Do doložení uveďte osvědčení o sbírce a účet, na kterém jsou její prostředky. Hrubý úrok ani sraženou daň pak nezadáváte. Otázka je nepovinná: bez odpovědi, nebo s odpovědí **Ne** zůstává úrok úzkého veřejně prospěšného poplatníka a společenství vlastníků jednotek ve srážkové dani a úrok ostatních poplatníků v základu daně. Úrok z účtu, na kterém jsou prostředky sbírky i ostatní peníze, rozdělte na samostatné řádky.

U úroku zdaněného konečnou srážkou zadáváte **Hrubý úrok na tomto řádku** a **Sraženou daň na tomto řádku**. Hrubý úrok mínus sražená daň musí dát částku řádku. Co zadat, záleží na tom, jak je úrok zaúčtovaný (příklad: hrubý úrok 100 Kč, daň 19 Kč):

| Řádek v podkladech | Hrubý úrok | Sražená daň |
|---|---|---|
| Čistý úrok v jedné částce, 81 Kč | 100 | 19 |
| Hrubý úrok, 100 Kč (daň je na jiném řádku nebo účtu) | 100 | 0 |
| Malý úrok, ze kterého se daň zaokrouhlila na nulu, 3 Kč | 3 | 0 |
| Sražená daň na samostatném řádku, −19 Kč | 0 | 19 |
| Storno hrubého úroku, −100 Kč | −100 | 0 |
| Storno sražené daně, 19 Kč | 0 | −19 |

Sraženou daň zaúčtovanou na účtu 591 krok **Daň z příjmů** v uzávěrce ohlásí jako daň zaúčtovanou mimo průvodce. Pokud způsob účtování teprve volíte, účtujte ji ke stejnému výnosovému účtu jako úrok (například 644 nebo 662). Je-li daň v jiném nákladu (například 538), musí být tento náklad v posouzení neuznatelný.

Úrok i daň posuďte stejným titulem se stejnými odpověďmi, jinak by daň zůstala v základu daně a snížila ho. **Náhled** na to upozorní, když je na jednom účtu samostatný řádek úroku nebo daně s konečnou srážkou a záporný řádek téhož účtu zůstal v základu daně, nebo když má konečnou srážku sražená daň, žádný úrok v období ji nemá a na účtu daně zůstal v základu kladný výnos. Jsou-li úrok a daň na různých účtech, náhled rozdílné posouzení poznat nemusí. Upozornění vyjmenuje řádky s částkou a potvrzení neblokuje: storno jiného výnosu na stejném účtu je v pořádku. Máte-li řádek daně rozhodnutý jako záporný hrubý úrok s nulovou daní, výsledek posouzení je stejný, ale doložený údaj neodpovídá skutečnosti. Rozhodnutí opravte v editoru řádku; u potvrzeného posouzení se oprava projeví až novým potvrzením.

Mnoho stejných řádků (například členské příspěvky na jednom účtu nebo náklady jedné činnosti) rozhodnete najednou přepínačem **Skupiny** nad podklady. Skupinu tvoří řádky se stejnou větví pravidel (výnos, náklad, povinně neuznatelný náklad), stejným účtem, činností, druhem činnosti a daňovým režimem. U skupiny vidíte počet rozhodnutých řádků, částku, uložené tituly a výjimky. Výjimky se skupinově nezapisují a rozhodnete je po řádku: řádky se zjištěním v podkladech, zúčtování a úbytek fondu, přijetí na fond, platby vlastníků jednotek a řádky neznámého druhu. **Zobrazit řádky** otevře tabulku podkladů s filtrem skupiny, která ukáže právě řádky skupiny; filtr zrušíte jako ostatní filtry tabulky. Skupina řádků se zjištěním, jejíž činnost nebo daňový režim nejsou v číselníku, otevře tabulku s filtrem účtu (čip ukazuje účet). **Rozhodnout skupinu** otevře panel se šablonou rozhodnutí: titul, rozhodné skutečnosti, odůvodnění a u nákladu uznatelnou část jako **Celá částka řádku**, nebo **Nula** (u povinně neuznatelného nákladu a vyloučeného nákladu je nula pevná). Není-li nula pevná, uznatelnou část zvolte sami, předvybraná není a po změně titulu ji zvolíte znovu. U nákladu nepodnikatelské činnosti **Nula** znamená, že náklad do ročního testu nic nepřidá. U titulu, který chce hrubý úrok a sraženou daň, zvolte, co vybrané řádky jsou: **Hrubý úrok (sražená daň je zaúčtovaná jinde, nebo se zaokrouhlila na nulu)**, nebo **Sražená daň**. Částky doplní aplikace podle řádku. Jsou-li ve skupině úroky i daň, omezte výběr řádků na jeden druh a pak rozhodněte druhý. Řádky s opačným znaménkem (záporný úrok, kladná daň) ověření vypíše i s částkou. Řádky, které do volby nepatří (daň mezi úroky, úrok mezi daní), označte a tlačítkem **Vyřadit označené řádky z ověření** vynechte; storna do volby patří a před zápisem je potvrdíte. Čistý úrok v jedné částce skupinově zapsat nejde, rozhodněte ho po řádcích. Šablona se použije na všechny nerozhodnuté řádky skupiny bez výjimky. Přes **Vybrat řádky** ji omezíte jen na vybrané řádky (výběr ukazuje jen řádky skupiny; do 1 000 nerozhodnutých řádků hledá podle dokladu, protistrany a popisu a řadí v celé skupině, u větší skupiny na stránce), takže skupinu rozdělíte například podle cenové skupiny činnosti nebo podle dárce, protože protistrana ani cenová skupina součástí skupiny nejsou. **Ověřit šablonu** projde pravidla výpočtu u každého řádku a ukáže, kolik řádků se zapíše, kolik jich pravidla odmítla a u prvních odmítnutých i pole a důvod. Neodmítla-li žádný, ukáže i součet částek zapisovaných řádků a u nákladu jeho uznatelnou a neuznatelnou část; výjimky, nevybrané a vyřazené řádky v něm nejsou. Dopad na celé přiznání ukáže až **Náhled**. Dokud pravidla některý řádek odmítají, zapsat nejde: upravte šablonu, nebo **Vyřadit odmítnuté řádky z ověření** odmítnuté řádky vynechá a ověří znovu; odmítnuté řádky pak rozhodnete po řádku. Výběr řádků se tím nemění a změna šablony nebo výběru vyřazení zruší; **Pokračovat** po přerušeném zápisu vyřazení ponechá, pokud se mezitím nezměnila pole šablony. Zapsat jde jen šablonu, kterou pravidla neodmítla u žádného řádku. Po zápisu aplikace řekne, kolik řádků skupiny zůstalo nerozhodnutých (výjimky, nevybrané a vyřazené řádky). Vazby mezi řádky (financování, roční test činnosti, volbu u daru) ověří až **Náhled**. Zápis probíhá po dávkách. Přerušíte-li ho, nebo se koncept mezitím změní (jiná záložka, obnova konceptu), aplikace ukáže, kolik rozhodnutí už zapsala, a **Pokračovat** znovu ověří jen řádky, které ještě rozhodnuté nejsou; zápis pak spustíte znovu tlačítkem **Zapsat rozhodnutí**. Byl-li koncept mezitím obnoven nad novými podklady, aplikace to řekne zvlášť: pokračování ověří šablonu nad novým snímkem, proto zkontrolujte počty ve skupině. Změna šablony nebo výběru po přerušení hlášku i **Pokračovat** zruší a šablonu ověříte znovu. Skupinové rozhodnutí je dostupné jen u úplného podkladu, bez nevyřízených návrhů z obnovy konceptu, nad aktuálními podklady a pravidly, v otevřeném období a bez rozporu s potvrzeným právním profilem. Úplnost podkladu, návrhy obnovy, profil, právo úprav a otevřené období ověří i server při **Ověřit šablonu**; změnu pravidel a podkladů od načtení konceptu zachytí nejpozději **Náhled**. Když některá podmínka chybí, souhrn skupin řekne proč a kde to jde, nabídne nápravu: obnovu konceptu, zjištění v podkladech, nevyřízené návrhy obnovy nebo volbu daňového postavení. Po resetu konceptu skupiny rozhodněte znovu, nebo použijte rozhodnutí uložená k období (níže).

Rozhodnutí, fondy financování a vazby na náklady z konceptu můžete **uložit k období**, aby je mohli použít i kolegové a aby zůstaly po resetu konceptu. Oddíl **Posouzení uložené k období** najdete nad konceptem. Uložit a použít jde celý koncept, nebo jedna skupina z nabídky **…** na kartě **Skupiny** (jen rozhodnutí a doložení činností):

- **Uložit k období** nejdřív ukáže, co se uloží, a zapíše to až po potvrzení. Spolu s rozhodnutím se uloží i doložení činnosti, na které stojí. Liší-li se něco od uloženého, přepíše se to jen se zaškrtnutou volbou **Přepsat uložená rozhodnutí, doložení činností, fondy a vazby**. Zrušil-li někdo rozhodnutí nebo doložení činnosti u období už dřív, náhled uvede kdo, kdy a proč; uložením ho zavedete znovu. Změní-li se doložení činnosti nebo její cenové skupiny, náhled uvede, kolika dosud uložených rozhodnutí se to týká; počítá i řádky, které právě ukládáte.
- **Použít uložená** doplní uložená rozhodnutí do vašeho konceptu. Vaše ruční rozhodnutí zůstanou, pokud nezaškrtnete jejich nahrazení. Rozhodnutí nebo doložení činnosti, které jste sami k období uložili, už ruční není a řídí se uloženou verzí: změní-li ji kolega, další použití ho aktualizuje, zruší-li ji, odebere ho. Totéž platí pro ruční rozhodnutí a doložení shodné s uloženým od chvíle, kdy uložená použijete nebo koncept uložíte k období. Náhled to vypíše dřív, než se cokoli zapíše. Vlastní doložení činnosti, které se od uloženého liší, zůstane vždy; chcete-li uložené, svoje nejdřív na kartě **Činnosti** odeberte. Rozhodnutí, které u období mezitím někdo zrušil, se z konceptu odebere. Náhled ho vypíše i s tím, kdo, kdy a proč ho zrušil, a tlačítko **Rozhodnout řádek** nabídne jeho původní obsah; stejně vypíše i zrušená rozhodnutí řádků, které v konceptu rozhodnuté nemáte. Máte-li vlastní rozhodnutí, zůstane a náhled jen řekne, kdo a proč uložené zrušil.
- Liší-li se rozhodnutí nebo doložení činnosti v konceptu od uloženého, náhled vypíše každé rozdílné pole s oběma hodnotami, například **Důkaz**. Je-li obsah stejný a změnil se jen řádek nebo verze, řekne to. Řádky se stejným datem, účtem a částkou rozlišíte podle dokladu a popisu; u řádku, který v deníku už není, chybí.
- Po zápisu panel shrne provedené změny. **Zobrazit, co zbývá** otevře nový náhled téhož rozsahu s řádky, které je ještě potřeba vyřešit. Změníte-li při otevřeném náhledu koncept nebo zrušíte uložené rozhodnutí (třeba když z náhledu rozhodnete řádek), nabídne se **Obnovit náhled**. Změnu od kolegy zjistí až zápis: zastaví se a zbytek ukáže nový náhled.
- **Zobrazit uložená** otevře seznam rozhodnutí, činností, fondů a vazeb s autorem, verzí a historií. **Zrušit uložené** vyžaduje důvod. U jedné skupiny (tlačítko **Jen tato skupina**) a na kartě **Zaniklé řádky**, kde jsou záznamy, jejichž řádek už v podkladech není, můžete zrušit všechny zobrazené záznamy najednou, nejvýš 500. Další načte **Načíst další**. Karta **Zrušené** ukazuje, co kdo u období zrušil a proč, i když řádek už v podkladech není.

Chcete-li skupinu rozhodnout jinak, zvolte v nabídce **…** u skupiny **Rozhodnout znovu**. Aplikace řekne, kolik rozhodnutí z konceptu smaže a kolik z nich k období uloženo není, a po potvrzení otevře panel skupiny. Právní titul v něm vyberete sami, návrh podle účtu se po smazání nepředvyplní. Uložené k období se tím nezmění, dokud skupinu neuložíte znovu.

Nový řádek se podle uložených rozhodnutí nikdy nerozhodne sám. Změnila-li se u řádku po uložení částka, datum, účet nebo dimenze, použití ho podle uloženého nerozhodne a vypíše ho k potvrzení. Převzal-li koncept rozhodnutí takového řádku z dřívější verze, použití ho odebere; stejně odebere převzaté rozhodnutí, které už neprojde pravidly výpočtu. Náhled obojí řekne předem. Tlačítko **Rozhodnout řádek** otevře editor předvyplněný uloženým rozhodnutím; po kontrole ho uložte a pak uložte k období znovu. Uložená rozhodnutí platí pro postavení poplatníka, pod kterým vznikla; po změně postavení se nepoužijí. Potvrzené posouzení jejich změna ani zrušení neovlivní. V uzavřeném období uložená rozhodnutí jen zobrazíte.

**Fondy financování a vazby na náklady** se ukládají a používají až po rozhodnutích, na kterých stojí:

- Fond se ukládá i použije vždy celý, se všemi členy včetně vratek. Všechny jeho řádky musí mít rozhodnutí uložené k období ve stejné podobě jako v konceptu; při uložení celého konceptu se o to postará pořadí kroků. Stejně vazba potřebuje uložené rozhodnutí výnosu i nákladu a fond, ze kterého čerpá. Řádek smí být jen v jednom fondu výnosů a jednom fondu nákladů. Drží-li ho už jiný uložený fond, náhled oba fondy vypíše a nic nepřesune.
- Uložený fond nebo vazba platí, dokud se nezmění to, na čem stojí: částka nebo rozhodnutí některého řádku, u vazby i uznatelná část nákladu a čerpání z modulu fondů na týž náklad. Potom použití záznam nedoplní, vypíše důvod a nabídne **Převzít k úpravě**. Ukáže, co se od uložení změnilo, s částkami tehdy a dnes, a po potvrzení zapíše uložený obsah do konceptu jako váš ruční záznam. Upravte ho a uložte k období znovu. Částku vazby aplikace sama nikdy nezmění.
- Výnos z dřívějšího roku (dotace čerpaná i letos) se opírá o potvrzené posouzení svého roku. Je-li odvolané, neplatí-li už jeho podklady nebo se v něm řádek změnil, fond i vazba čekají na potvrzení.
- Karty **Fondy a skupiny** a **Použití prostředků** v konceptu ukazují u každého záznamu jeho stav proti období a jednotlivě ho uloží nebo použijí. V seznamu uložených vidíte u fondu zdroj, vratky a čistou částku, u použití prostředků čerpanou částku a její uznatelnou část, nebo **nezadáno**.
- Zrušíte-li uložený fond, přestanou platit i uložené vazby, které na něm stojí. Zrušíte-li uložené rozhodnutí, přestanou platit fondy a vazby, které se o něj opírají. Potvrzovací okno uvede jejich počet.

Chybí-li v konceptu některý uložený fond nebo vazba, výpočet s ním nepočítá a náklad hrazený dotací by zůstal daňově uznatelný celý. Má-li koncept jeho starší nebo už neplatnou podobu, počítá výpočet s ní. Proto karty **Fondy a skupiny** a **Použití prostředků** i náhled posouzení takové záznamy vypíšou s důvodem a nápravou: **Použít uložené**, **Uložit znovu k období**, **Převzít k úpravě** nebo **Zrušit u období**. U záznamu, kterému chybí jen uložená rozhodnutí nebo fond, poradí použít uložená s celým konceptem. Patří mezi ně i záznamy uložené pro jiné postavení poplatníka. Zbude-li v náhledu některý, posouzení jde potvrdit jen s výslovným zaškrtnutím, že ho nepoužívá v platné uložené podobě. Změní-li seznam mezitím kolega, aplikace potvrzení odmítne a chce nový náhled.

Dar přijatý na fond (kredit účtu **911**) se posuzuje v roce přijetí, i když se o něm účtuje mimo výnosy. Mezi podklady je jako řádek **přijetí na fond**. Rozhodněte, zda jde o dar (titul **Bezúplatný příjem (dar)** a volba **Uplatnit osvobození daru**), nebo o částku, která není příjmem (titul **Není příjmem**, například převod jiného vlastního zdroje). U neosvobozeného daru odpovězte také na otázku **Je dar účelově určen na pořízení hmotného majetku?**, a není-li, uveďte **Příslušnost neosvobozeného příjmu** (samostatně zdanitelný příjem, nebo příjem nepodnikatelské činnosti pro roční test) s **Doložením příslušnosti příjmu k činnosti**. U osvobozeného daru odpovězte na otázku **Je splněn zákonný účel osvobození?** a vyplňte **Doložení volby osvobození**. Neosvobozený dar se přičte k výsledku hospodaření na řádek 30 přiznání podle § 23 odst. 3 písm. a) bodu 14 ZDP. Dar účelově určený na pořízení hmotného majetku se v roce přijetí nepřičítá, zdaní se až při zúčtování z fondu do výnosů. U úzce vymezeného veřejně prospěšného poplatníka vstupuje neosvobozený dar do nepodnikatelské činnosti do ročního testu činnosti stejně jako dar zaúčtovaný do výnosů; řádek fondu proto musí mít dimenzi druhu činnosti, a má-li druh činnosti doložené cenové skupiny, uveďte u daru také povinnou **Skupinu činnosti**. Vyjde-li činnost mimo předmět daně, dar se nepřičítá. Přijetím nejsou rozdělení zisku do fondu, počáteční stavy (i zápis otevření účtů převzatý z jiného programu, s účtem 961 k prvnímu dni období bez účtů tříd 5 a 6), zápisy modulu fondů, vrácení zúčtování do fondu (kredit 911 proti debetu 648) ani kredit 911 proti účtu třídy 9 (příděl z výsledku hospodaření 931 nebo 932, převod mezi fondy, převod z vlastního jmění). U zápisu rozděleného na dvojice se posuzuje protistrana dvojice: přeúčtování dvojice daru zaúčtovaného omylem do výnosů (648) na fond je přijetím a zrcadlový debet 648 opravuje výnos. Storno přijetí se odečte a posuzuje se stejně jako stornované přijetí; u zápisu s více řádky fondu se páruje po řádcích.

Zúčtování daru z fondu do výnosů (911/648 z modulu fondů nebo ruční zápis s výnosem na účtu 648) posuďte jako dar s odkazem na **řádek přijetí daru na fond** (u modulu fondů je předvyplněný). Uveďte stejnou volbu osvobození a u neosvobozeného daru stejné účelové určení na hmotný majetek jako v roce přijetí; jiné hodnoty aplikace odmítne. Zacházení se řídí rozhodnutím roku přijetí. Osvobozený dar zůstává osvobozený i v roce, kdy organizace už není veřejně prospěšným poplatníkem (řádek 109). Náklad hrazený přes modul fondů z daru osvobozeného nebo mimo předmět daně je v rozsahu čerpání daňově neuznatelný (§ 25 odst. 1 písm. i) ZDP); u zúčtování daru, o kterém rozhoduje roční test činnosti, podle výsledku testu. Čerpání fondu ze zisku ani jiného zdroje, který není darem nebo dotací, náklad nekrátí; náklad činnosti mimo předmět daně je neuznatelný už sám. U ručního zápisu 911/648 snižte uznatelnou část nákladu sami, nebo zúčtování spojte s hrazeným nákladem vazbou financování (viz [Skutečné použití](117_Granty_a_ucelove_dary.md#1173-skutecne-pouziti)): náklad se pak krátí podle zařazení zúčtování, a je-li přijetí v ročním testu téhož posouzení, podle výsledku tohoto testu. Pořadí krácení je u čerpání přes modul fondů i u vazby financování stejné jako u daru zaúčtovaného přímo do výnosů: náklad jiného druhu činnosti se krátí před jejím ročním testem, náklad téhož druhu činnosti jako přijetí už v tomto testu, takže výsledek testu závisí na předpokládaném zařazení přijetí. Nemá-li takový test právě jedno řešení, aplikace vyžádá samostatné posouzení. Čerpání přesahující náklad, ke kterému patří, aplikace odmítne, jestliže náklad krátí nebo o jeho zařazení rozhoduje roční test, a to bez ohledu na to, jak test dopadne; čerpání, o kterém je předem známo, že je zdanitelné, náklad nekrátí. Přesáhnou-li náklad až čerpání a financování (přímým darem nebo zúčtováním daru) dohromady, počítá se náklad v ročním testu nulou a aplikace stav odmítne jen tehdy, když náklad zůstane uznatelný. Zúčtování z modulu fondů zdrojem vazby financování není, náklad, na který čerpá, krátí modul sám. Dar zdaněný v roce přijetí se podruhé nezahrnuje (§ 23 odst. 4 písm. d) ZDP, řádek 140). Zúčtování neosvobozeného daru účelově určeného na hmotný majetek je zdanitelný výnos. Storno zúčtování (debet 648 proti kreditu 911) posuďte stejně jako stornované zúčtování. Zúčtování všech let z jednoho přijetí nesmí přesáhnout jeho částku a stornované přijetí čerpat nelze. Zúčtování fondu, který nevznikl z daru (například příděl ze zisku), posuďte jiným titulem; ruční zápis 911/648 i tehdy odkazuje na řádek fondu, ze kterého se čerpá. Odkazovaný řádek musí být na stejném analytickém účtu fondu, ze kterého zápis čerpá. U ručního zúčtování vyberte kladné přijetí zaúčtované nejpozději v den zúčtování. Zúčtování z řádku vzniklého přídělem ze zisku aplikace jako dar odmítne. Čerpání z přijetí posouzeného jako dar jiným titulem aplikace odmítne. Vyšel-li dar úzce vymezeného veřejně prospěšného poplatníka v roce přijetí podle ročního testu mimo předmět daně, zvolte ve **výsledku ročního testu činnosti** „mimo předmět daně“; zúčtování pak zůstane mimo předmět daně (řádek 101). Pole se nabízí jen u neosvobozeného daru, který není účelově určený na hmotný majetek, a u storna zúčtování daru na majetek (viz níže); jinde se výsledek testu neuvádí. Podle zvoleného výsledku nabídne aplikace i řádky přijetí: přijetí z dřívějšího roku, které roční test vyřadil mimo předmět daně, uvidíte v nabídce až po volbě „mimo předmět daně“. Je-li přijetí ve stejném posouzení jako zúčtování, výsledek uvádět nemusíte: ponecháte-li volbu **Neuvedeno**, zúčtování převezme výsledek ročního testu tohoto posouzení. Uvedete-li výsledek, který se s ročním testem neshoduje, aplikace ho při potvrzení odmítne. U přijetí z dřívějšího roku znamená volba **Neuvedeno**, že dar byl v roce přijetí přičten. U zúčtování daru účelově určeného na hmotný majetek uveďte **Příslušnost neosvobozeného příjmu** podle činnosti, ve které se majetek užívá; v nepodnikatelské činnosti úzce vymezeného veřejně prospěšného poplatníka vstupuje do ročního testu roku zúčtování. Když rok přijetí nemá potvrzené daňové posouzení (například přijetí před zavedením posouzení nebo počáteční stav fondu), uveďte řádek přijetí nebo počátečního stavu a do pole **Doložení zacházení s darem v roce přijetí** doložte, jak se s darem tehdy naložilo. Doložená zúčtování téhož přijetí musí uvést stejnou volbu osvobození. U počátečního stavu fondu, který nese více dřívějších darů, doložte volbu i zacházení u každého zúčtování zvlášť. Odkazovat lze jen na počáteční stav, kterému na stejném účtu fondu nepředchází žádný pohyb; pozdější počáteční stavy jen převádějí zůstatek a čerpání odkazuje na původní přijetí (u fondu ze zisku na jeho příděl). Má-li zdroj v modulu fondů doložený na takovém počátečním stavu, aplikace u zúčtování upozorní a jako řádek přijetí uveďte původní přijetí na stejném analytickém účtu fondu; strop částky i volba osvobození se pak posuzují u něj.

Změnu rozhodnutí o daru v roce přijetí, které už převzalo potvrzené zúčtování pozdějšího roku, aplikace odmítne a vypíše období, jejichž posouzení je nutné nejdřív přehodnotit. Posouzení vypsaných období nejdřív odvolejte. Potom potvrďte rok přijetí a zúčtování posuďte znovu podle nového rozhodnutí. Odvolané zúčtování změnu rozhodnutí přijetí nebrání, s výjimkou doložené volby u zúčtování daru, jehož přijetí v té době ještě nemělo potvrzené posouzení. Volbu osvobození veřejně prospěšného poplatníka lze uvolnit jen při doložené opravě postavení v roce přijetí (viz [Volba osvobození daru](72_Uzaverka.md#7213-danove-posouzeni-cinnosti-v-ramci-504)). Stejně odmítne odvolání posouzení roku přijetí a nové posouzení roku přijetí po stornu přijetí, ze kterého už potvrzená zúčtování čerpají. Storno přijetí z dřívějšího roku se do řádku 30 ani do ročního testu činnosti pozdějšího roku nepromítá. Storno slouží k opravě chybně zaúčtovaného přijetí; skutečné vrácení daru dárci zaúčtujte jako úbytek fondu (viz níže). Přiznání pozdějšího roku lze sestavit, zobrazí ale upozornění: u přičteného daru, jehož přijetí bylo zaúčtováno chybně, opravte posouzení a přiznání roku přijetí, u osvobozeného daru, daru mimo předmět daně nebo daru, ze kterého se už čerpalo, i roku zúčtování (dodatečné přiznání).

Storno zúčtování z dřívějšího roku posuďte stejně jako stornované zúčtování (osvobození, účelové určení a příslušnost k činnosti); jiné zařazení, než jaké má stornované zúčtování v posouzení svého roku, aplikace odmítne. Stejně odmítne nové posouzení roku zúčtování s jiným zařazením, než jaké převzalo už potvrzené storno, a vypíše období storna, které je nutné nejdřív přehodnotit. Je-li rok zúčtování uzamčený a posouzený ještě před pravidly darů přes fond, posouzení už změnit nejde: projde proti němu storno, které základ pozdějšího roku nesnižuje (vyrovná řádek 109, 101 nebo 140), storno snižující základ jen tehdy, když staré posouzení výnos zahrnulo do základu daně. Rok zúčtování pak prověřte podle upozornění v kontrole uzávěrky. Storno převezme zařazení se záporným znaménkem. Zúčtování vyloučené z výnosů (řádek 109, 101 nebo 140) vyrovná na tomtéž řádku, takže základ daně pozdějšího roku nesníží a rok zúčtování opravu nepotřebuje. Storno zdanitelného zúčtování daru na hmotný majetek základ pozdějšího roku sníží, protože zúčtování bylo zdaněno. Byl-li v roce zúčtování kvůli osvobozenému daru krácen náklad (§ 25 odst. 1 písm. i) zákona o daních z příjmů), lze rok zúčtování opravit dodatečným přiznáním na nižší daň. Stornované zúčtování přijetí nečerpá, stornovanou částku lze z přijetí zúčtovat znovu. Převýší-li storno zúčtování téhož řádku v pozdějším roce, řádek se nezáporní (záporný řádek podat nelze): přebytek zvýší výsledek hospodaření na řádku 62 a aplikace k němu doplní zvláštní přílohu. Základ daně se tím nemění. Zvláštní přílohu doplní i k řádkům 30 a 140 s dary přes fond. Samotné storno zúčtování povinnost podat přiznání nezakládá; kladné storno (storno ručního protizápisu) ji zakládá jako jiný zdanitelný výnos. U storna zúčtování neosvobozeného daru na hmotný majetek uveďte u odkazu na přijetí výsledek ročního testu činnosti v roce stornovaného zúčtování: zdaněno (i tehdy, když výnos testem neprocházel), nebo mimo předmět daně. Pole se u storna jmenuje **Výsledek ročního testu činnosti v roce stornovaného zúčtování**; u doložené ruční metody rozhoduje konečný režim. Výsledek je povinný, rozhoduje rok stornovaného zúčtování (i když se mezitím změnilo postavení organizace). Vyšla-li činnost mimo předmět daně, storno vyrovná řádek 101 a základ daně nesníží; byl-li výnos zdaněn, storno zůstane ve výsledku hospodaření a základ sníží. Jiný výsledek, než jaký má posouzení roku zúčtování, aplikace odmítne. U storna daru, který není účelově určený na majetek, znamená pole dál výsledek testu v roce přijetí.

Také jiné příjmy vyloučené ze základu daně mohou za období vyjít záporně, například když období obsahuje jen opravu úroku s konečnou srážkou, daru nebo členského příspěvku. Aplikace nejdřív sečte všechny částky téhož řádku. Vyjde-li na řádku 100, 101, 109, 110 nebo 120 záporný součet, uvede na něm nulu, stejnou částkou zvýší výsledek hospodaření na řádku 62 a do zvláštní přílohy doplní, ze kterého řádku částka pochází. Porovnání s dřív podaným přiznáním, které má částku ještě zápornou na původním řádku, na přesun upozorní. Řádek 62 se zaokrouhlí na koruny jednou z přesného součtu; mají-li částky haléře, příloha je ukáže. Základ daně se přesunem nemění (nejvýš o zaokrouhlení na koruny). Stejně aplikace naloží se záporným součtem na řádku 40, který vznikne třeba dobropisem k nákladu z dřívějšího roku, který tehdy nebyl daňově uznaný: na řádku 40 uvede nulu, stejnou částkou sníží výsledek hospodaření na řádku 162 a doplní zvláštní přílohu. Přesun na řádek 62 platí jen pro opravu výnosu, který byl mimo základ daně: oprava dříve zdaněného výnosu se ze základu nevylučuje, zařaďte ji v posouzení jako zdanitelnou. Přiznání finalizované dřív se záporným řádkem zůstává čitelné a beze změny a daňovou úsporu z něj lze dál používat. Aplikace u něj i u staženého XML na záporný řádek upozorní a přímé podání odmítne. Pokud ho teprve budete podávat, vraťte ho do rozpracovaného stavu a znovu finalizujte. Je-li daňová úspora z přiznání už použitá, nejdřív její použití odvolejte, jinak přiznání znovu otevřít nejde. Pokud už je přiznání podané, základ daně se přesunem může lišit jen o zaokrouhlení na koruny. Vyjde-li daň i ztráta stejně, povinnost podat kvůli tomu dodatečné přiznání nevzniká. Opravit ho ale můžete: ve lhůtě pro podání opravným přiznáním, po ní dodatečným přiznáním, kterým se mění jen údaje (§ 141 odst. 4 daňového řádu). Vyjde-li daň nebo ztráta jinak (základ se zaokrouhluje na tisíce dolů, koruna proto může výjimečně změnit i daň), posuďte dodatečné přiznání podle § 141 odst. 1 a 2 daňového řádu. Také před finalizací opravného nebo dodatečného přiznání nejdřív odvolejte použitou daňovou úsporu.

U fondu kapitálového dovybavení veřejně prospěšného poplatníka (příznak **Kapitálové dovybavení** u zdroje v modulu fondů) zůstává náklad hrazený z osvobozeného daru uznatelný, protože se § 25 odst. 1 písm. i) ZDP na použití prostředků z kapitálového dovybavení nepoužije. V roce, kdy poplatník veřejně prospěšný není, se omezení použije.

Období s přijetím na fond nebo se zúčtováním fondu se posuzuje jen stránkovaným daňovým posouzením.

Aplikace nehádá, co zápis s fondem znamená. Složený zápis bez očíslovaných dvojic, ve kterém je kredit fondu spolu s debetem 648 nebo účtu třídy 9 i s debetem jiného účtu (například dar i převod mezi fondy v jednom zápisu), je zjištěním v podkladech. Stejně se posoudí zápis bez dvojic, ve kterém je debet fondu spolu s kreditem 648 nebo účtu třídy 9 i s kreditem jiného účtu (čerpání spolu s úhradou). Zápis stornujte a zaúčtujte jednotlivé pohyby zvlášť nebo s očíslovanými dvojicemi. Otevření účtů (počáteční stav nebo převzatý zápis s účtem 961 k prvnímu dni období bez účtů tříd 5 a 6) zjištěním není, jen převádí zůstatky.

Úbytek fondu proti jinému účtu než 648 a třídě 9, který není stornem (například 911/221), je mezi podklady jako řádek **úbytek fondu**. Rozhodněte, co se s prostředky stalo:

- **Dar poskytnutý z fondu**,
- **Vrácení přijatého daru** dárci. Uveďte **Řádek přijetí daru na fond**, ze kterého se vrací,
- **Jiné použití fondu**. V poli **Důkaz** popište, k čemu fond posloužil.

Pokud fond vznikl z přijatého daru, uveďte i u daru poskytnutého z fondu a jiného použití řádek přijetí daru. Úbytek s odkazem snižuje, co lze z přijetí ještě čerpat: zúčtování všech let a úbytky dohromady nesmí přesáhnout částku přijetí. Stornovaný úbytek přijetí nesnižuje. Po potvrzení posouzení snižuje úbytek i zůstatek zdroje v modulu fondů ([kapitola 119](119_Investicni_zdroje_a_fondy.md)). Odkazované přijetí musí být darem (ne přídělem ze zisku ani částkou, která není příjmem) a musí předcházet úbytku. Úbytek se zápornou částkou aplikace nepřijme: opravu zápisu fondu zaúčtujte stornem.

Úbytek je mimo výsledek hospodaření i roční test činnosti a do řádků přiznání se nepromítá. Případný dopad vrácení daru do základu daně roku vrácení aplikace nepočítá, posuďte ho v přiznání ručně. Použití fondu na náklady zaúčtujte zúčtováním na 648.

Potvrzené posouzení se ověřuje podle pravidel čtení podkladů, se kterými vzniklo (verze je uložená v podkladech posouzení). Výjimkou je posouzení potvrzené podle pravidel, která dary přes fond nečtou, v roce, jehož podklady přijetí na fond, zúčtování fondu, úbytek fondu nebo zjištění k fondu obsahují (systémové zápisy uzávěrky, přídělu ze zisku a otevření účtů se nepočítají):

- **Otevřené období:** posouzení zastará a je potřeba ho potvrdit znovu. Nové posouzení může změnit řádky přiznání (např. řádek 30 nebo 140); finalizované přiznání pak finalizujte znovu. Rok bez řádků fondu (např. jen s přídělem ze zisku do fondu) nezastará. Přiznání z takového posouzení nejde sestavit, dokud se posouzení znovu nepotvrdí.
- **Uzamčené období:** posouzení znovu potvrdit nejde, proto platí dál a přiznání z něj vychází beze změny. Kontrola uzávěrky i přiznání ale zobrazí upozornění, že podklady obsahují řádky fondu; přiznání prověřte a případnou opravu řešte dodatečným přiznáním. Upozornění se zobrazí i tehdy, když podklady podle nových pravidel nejde sestavit (např. zápis modulu fondů bez dohledatelné události).

Stejně se ověřuje i rozpracovaný koncept posouzení. Koncept rozepsaný podle pravidel, která dary přes fond nečtou, v roce bez řádků fondu potvrdíte beze změny. Pokud rok řádky fondu obsahuje (i když přibyly až po náhledu), náhled ani potvrzení nejdou a koncept nabídne **Obnovit koncept** (postup v kapitole Uzávěrka, Obnova konceptu). Obnova načte podklady podle platných pravidel a převezme rozhodnutí řádků, které se věcně nezměnily; řádek, který podle pravidel fondu nově nese čerpání fondu, je změněný a jeho rozhodnutí čeká jako návrh přenosu. Nové řádky fondu pak čekají na posouzení.

Daňové posouzení sleduje dary přijaté na fond (účet 911). Dar zaúčtovaný přes výnosy příštích období (účet 384) nebo jiný rozvahový účet posouzení jako přijetí daru nerozpozná; jeho zacházení posuďte a zadejte samostatně.

Finalizace, export XML a podání DPPO 504 jsou dostupné až po **akceptaci výpočtu**.
Akceptaci zapíná pouze správce firmy v kroku **Akceptace výpočtu**: výslovně potvrdí, že výpočet
ověřil, a do pole **Jak jste výpočet ověřili** způsob popíše (například porovnání s ručním výpočtem
a kde je uložené). Výchozí stav je vypnutý. Akceptace platí pro firmu a konkrétní verzi pravidel
a formuláře, ne pro jeden rok; po jejich změně je potřeba ji potvrdit znovu.
Správce ji může kdykoli odvolat, záznamy akceptací zůstávají v historii.

Příloha daňových ztrát používá doložená zdaňovací období, přesné částky
v celých Kč a stejný plán uplatnění jako evidence ztrát. Funguje pro kalendářní
i hospodářský rok a pro zkrácené nebo prodloužené první období. Respektuje také
zpětné uplatnění a jeho limity. Historický záznam ztráty
bez průkazného období nelze automaticky použít v této příloze.

Přehled daňových úspor zobrazuje doložené uložené záznamy podle oprávnění uživatele.
Právní profily a interní podklady úspor vyžadují přihlášenou aplikaci
nebo API token s **Plným zápisem** a odpovídajícími právy
([§ 103.9.7.3](103_API.md#103973-plny-zapis-tokenem-systemwrite)).
Běžný token ani katalog MCP tyto interní podklady nezpřístupňují.

#### Použití daňové úspory v následujícím období

Daňová úspora vznikne finalizací přiznání, které uplatní snížení základu daně podle
§ 20 odst. 7. Úsporu použijete v bezprostředně následujícím účetním období v sekci
**Použití daňové úspory podle § 20** na stejné obrazovce:

1. Zvolte zdrojovou úsporu. Obrazovka ukáže její výši a zbývající částku.
2. Vyberte zaúčtovaný náklad následujícího období. Nabídka obsahuje jen náklady, které
   aktuální potvrzené daňové posouzení tohoto období vede jako způsobilé. Posouzení
   může být v obou formátech, nabídku i dostupnou částku ověřuje server.
   Má-li období vzniku úspory nebo následující období v podkladech řádky k opravě, obrazovka
   místo nabídky ukáže důvod, období, kterého se týká, a odkaz na jeho **Zjištění podkladů**.
   U nákladu vedeného v hospodářské činnosti zaškrtněte, že patří k činnosti, kterou
   organizace neprovozuje jako podnikání, a doplňte zdůvodnění. Zákon váže úsporu na
   nepodnikatelskou činnost, ne na účetní hlavní činnost. Potvrzení i zdůvodnění zůstanou
   v evidenci použití. Bez nich aplikace takový náklad nepřijme.
3. Zadejte použitou částku a doložený účel a stiskněte **Zkontrolovat použití úspory**.
4. V kontrole před potvrzením zaškrtněte, že jste uvedené skutečnosti ověřili, a použití
   potvrďte.

Použití lze později zrušit stejným postupem přes **Zkontrolovat zrušení použití**
s uvedením důvodu; původní záznam zůstává v historii. Dokud použití trvá, náklad, na
který navazuje, nelze změnit ani stornovat.

DPPO následujícího období převezme evidenci použití automaticky. Je-li úspora použita
celá, k základu daně se nic nepřičítá. Nepoužitou část aplikace přičte k základu daně
v poměru nepoužité úspory k celé úspoře: například při snížení 100 000 Kč, úspoře
21 000 Kč a použití 10 500 Kč přičte 50 000 Kč. Přičtená částka jde na řádek 30 přiznání
a aplikace ji rozvede na zvláštní příloze k řádku 30. Finální přiznání, jehož XML tuto přílohu
nemá, aplikace označí upozorněním. Pokud jste ho ještě nepodali, vraťte ho do rozpracovaného
stavu a znovu finalizujte.

**Zkrácené následující období.** Úspora se používá v období, které začíná dnem po konci
období se snížením, bez ohledu na jeho délku. Založíte-li ho jako zkrácené, nevyužitá část
se přičte v přiznání za toto zkrácené období.

**Navazující období chybí.** Obrazovka na to upozorní u zadání snížení i u zdrojové úspory
a přiznání pozdějšího období se při mezeře mezi obdobími nespočítá. Postupujte podle situace:

- Organizace pokračuje: v `Nástroje → Uzávěrka` založte chybějící účetní období.
- Činnost skončila v období, za které bylo snížení uplatněno: nevyužitá část se podle § 23
  odst. 3 písm. a) bod 8 ZDP přičítá už v tomto období. Vraťte přiznání do rozpracovaného
  stavu a snížení zrušte. Podané přiznání opravte opravným nebo dodatečným přiznáním bez
  snížení.

Ukončení činnosti aplikace sama nepozná. Přiznání za období předcházející zániku
nesestavuje. Typ přiznání určuje podle účetních období, viz [Typ přiznání](#typ-priznani-polozka-04).

Osvobozené příjmy na řádcích 109 (§ 19b) a 110 (§ 19) aplikace rozvede na zvláštní příloze
podle právního základu osvobození z potvrzeného posouzení, například bezúplatné příjmy podle
§ 19b odst. 2 písm. b) nebo členské příspěvky podle § 19 odst. 1 písm. a) bod 2. Ručně doložené
osvobození dostane obecný text řádku. Součet položek přílohy se rovná částce řádku. Příloha
nevstupuje do otisku podkladů ani do důkazu výpočtu, takže dříve finalizované přiznání se kvůli
ní neukáže jako změněné. Jeho uložené XML ale přílohu nemá a EPO na to upozorní; chcete-li ji
v podání mít, vraťte přiznání do rozpracovaného stavu a znovu finalizujte.

Pracovní plocha **Daňové posouzení J6** (nadpis uvádí i období) načítá podklady po stránkách.
Nejprve zobrazí pouze souhrn zdrojů a potvrzenou historii. Koncept otevřete výslovně po volbě
právního profilu a jeho důkazu; teprve potom procházíte účetní řádky, rozhodnutí,
činnosti a vazby použitých prostředků v záložkách. Další stránka se načte jen po stisknutí
tlačítka, takže ani dlouhé účetní období nestahuje celý rok do prohlížeče.

Záložka **Podklady** ukazuje u každého řádku datum, doklad, popis, protistranu, účet a druh
řádku, druh činnosti, předběžné daňové zařazení, částku v Kč, zjištění a stav posouzení.
Doklad, popis a protistrana se berou ze současného deníku; zápis smazaný od zachycení podkladů
je označen a podklad dál platí. Odkaz vede na prvotní doklad, jinak na zápis v deníku.
Filtry účet, druh řádku, druh činnosti a posouzené / neposouzené řádky prohledávají celé
podklady období a zůstávají v adrese stránky. Pokud v prohledané části žádný řádek filtru
neodpovídá, stránka to oznámí a pokračuje tlačítkem další stránky. Na úzké obrazovce se
řádky zobrazují jako karty.

Každé uložení posune revizi konceptu. Staré stránkovací odkazy a starý náhled tím
pozbudou platnost. Náhled slouží ke kontrole rozhodnutí, výsledku, pokrytí a doloženého
použití prostředků. Potvrzení výsledek náhledu slepě nepřebírá: znovu načte aktuální
účetní podklady, ověří poslední potvrzené posouzení a až poté vytvoří neměnný záznam.
Pokud po odeslání není kvůli přerušení spojení zřejmý výsledek, obrazovka nabídne
opakování přesně stejného požadavku bez vzniku dvojí revize.

Rozpracovaný koncept se při dalším otevření obrazovky načte automaticky. Každý
uživatel má pro účetní období nejvýše jeden vlastní koncept.

Potvrzenou historii lze opět procházet po stránkách. Pokud mezitím vznikne nová
revize, obrazovka historii načte znovu od začátku. U každé revize otevřete její
neměnné zdroje (s dokladem a popisem) a výsledkové části v tabulkách, stáhnete souhrn v PDF nebo XLSX, případně úplný
proudový NDJSON export. Souhrn obsahuje přechod od účetního výsledku k výsledku
posouzení; úplné podklady jsou jen v NDJSON exportu.

Aktuální potvrzené posouzení může oprávněný uživatel **odvolat**. Uvede důvod
a potvrdí zaškrtnutím u tlačítka. Odvolání vytvoří novou revizi a původní potvrzení
zůstane v historii. Odvolat nelze posouzení, na jehož zdroje financování navazuje
potvrzené čerpání v pozdějším období.

Revize uložená ve starším formátu je označena **Starší formát, vyžaduje převod**.
Oprávněný uživatel ji převede tlačítkem **Převést do nového formátu**. Převod
zachová číslo revize i původní uložená data, výsledek znovu přepočítá a uloží jen
tehdy, když se s původním výsledkem shoduje. Samotné zobrazení žádný převod ani jiný
zápis nespouští.

DPPO 504 přebírá aktuální potvrzenou revizi v obou formátech. Pokud se po potvrzení
změnily účetní podklady období, výpočet DPPO posouzení odmítne a je potřeba je potvrdit znovu.
Výpočet, finalizace i XML DPPO navazujícího období a kontrola posouzení v roční uzávěrce
fungují i tehdy, když jsou předchozí období posouzená v novém formátu. Starším
formátem ale navazující období posoudit nelze: aplikace takové posouzení odmítne
a vyzve k potvrzení v novém formátu.

U SVJ jsou doložené příspěvky vlastníků na správu domu a pozemku a úhrady služeb
vedeny odděleně jako příjmy mimo předmět daně. Toto zařazení nelze změnit ani ručním
posouzením historického období. Původ příspěvků musí navazovat na skutečný předpis
nebo na úplné převzetí záloh s doloženým účelem, vlastníky a účetní návazností.
Samotný zůstatek účtu dlouhodobých záloh není daňovým podkladem.

Celý doložený náklad správy je daňově neuznatelný, i když byla čerpána pouze část záloh
nebo bylo čerpání stornováno. Náklad související také s vlastním zdanitelným příjmem SVJ
musí být předem průkazně rozdělen na samostatné účelové řádky. Nejasné rozdělení aplikace
odmítne; zbývající částku nelze určit podle výše nevyčerpaných záloh. Úroky z bankovního
účtu, přijaté sankce a příjmy vlastníků ze společných částí se posuzují samostatně.

### Manko, škoda a pozdější náhrada ve způsobu A

V [sestavách skladu](37_Sklad.md) vyberte výdejku, doložte způsob posouzení
a zkontrolujte nedaňovou část. U škody 1 000 Kč s doloženým předpisem náhrady
400 Kč ve stejném období zvolte odpovídající zápis 335 nebo 378 proti 648.
Po schválení má v tomto příkladu zůstat k vyloučení 600 Kč. Nepřičítejte
celých 1 000 Kč ještě jednou ručně. Zkontrolujte také nedaňovou tvorbu
a následné rozpuštění účetních opravných položek.

Pokud výnos z náhrady vznikne až v dalším období, otevřete původní schválené
manko nebo škodu a vyberte **Náhrada v pozdějším období**. Uveďte zápis výnosu,
datum, doložené dřívější vyloučení z nákladů a odkaz na původní přiznání.
Ověřte podmínky [§ 23 odst. 4 písm. e) ZDP](https://www.zakonyprolidi.cz/cs/1992-586#p23).
Při výnosu 1 200 Kč a dřívějším dosud nevyužitém vyloučení 1 000 Kč smí
v tomto příkladu úprava činit nejvýše 1 000 Kč. Po schválení ověřte řádek
140 DPPO nebo rozpis úprav § 7 DPFO v podvojném účetnictví. Před změnou
dokladu náhrady zrušte schválení a zkontrolujte dotčené období.

## 43.12 Související kapitoly

- [Archiv podání a daňová rekonciliace](49_Archiv_podani_a_rekonciliace.md)
- [Výkazy DPH](41_Vykazy_DPH.md)
- [Daňová evidence](74_Danova_evidence.md)
- [Účetní závěrka](72_Uzaverka.md)
- [Účtová osnova](66_Ucetni_osnova.md)
