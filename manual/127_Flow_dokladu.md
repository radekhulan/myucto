# 127. Flow dokladů

> Kdo potvrdí dodávku, kdo zkontroluje fakturu a kdo povolí přípravu platby? V řízeném oběhu si firma tyto úkoly rozdělí. Postup funguje i bez středisek a zakázek. Zapíná se pro každou firmu zvlášť.

## 127.1 Kde začít

| Co potřebuji | Kam jít |
|---|---|
| Nastavit pravidla a vyzkoušet je | **Firma → Nastavení → Schvalování dokladů** |
| Zpracovat soubory | **Nákup → Flow dokladů → Podatelna** |
| Rozhodnout o své části | **Nákup → Flow dokladů → Moje úkoly** |
| Najít vrácenou fakturu nebo chybějícího schvalovatele | **Vyžaduje zásah** |
| Dohledat konkrétní doklad, včetně neodeslaného konceptu | **Nákup → Přijaté faktury** |
| Přijmout schválenou fakturu | **Čeká na účetní** a následně detail dokladu |
| Zkontrolovat bankovní údaje | **Čeká na uvolnění úhrady** a následně detail dokladu |

Položky závisejí na roli a volbách firmy. Když řízený oběh nezapnete, můžete nadále používat samostatné [schvalování podle dimenzí](114_Dimenze.md) nebo [schvalovací cesty](23_Prijate_faktury.md#231127-schvalovaci-cesty) a nabídku **Ke schválení**. Doklady ve firmě bez schvalování přijímáte běžným způsobem.

## 127.2 První nastavení bez dimenzí

Příklad pro malou firmu. Provozní tým ověří každý nákup. Od 50 000 Kč bez DPH jej má navíc schválit ředitelka. Účetní chce před přijetím vidět originál a zvlášť potvrdit účet příjemce.

1. V nastavení vyberte **Schvalování dokladů → Připravit řízený oběh**. Rozpracovaný návrh zůstává v otevřené záložce do aktivace. Před odchodem si pravidla případně stáhněte jako šablonu.
2. Vyberte návrh **Tým a finanční schválení od částky**, zadejte 50 000 a použijte **Přidat návrh ze šablony**. Na záložce **Lidé a týmy** doplňte členy týmu. V **Pravidlech** zkontrolujte výchozí cestu i finanční krok a vyberte ředitelku.
3. Zkontrolujte, že nad limitem se uplatní oba požadované souhlasy. Výchozí cesta se používá při chybějící základní shodě. Pro souhlas navíc použijte **Vždy přidat při splnění podmínek**. Pokud má finanční krok vždy čekat na rozhodnutí týmu, dejte oba kroky za sebe do stejné cesty pro vyšší částku.
4. V **Přehledu** zaškrtněte **Vyloučit předkladatele ze schvalování jeho dokladů**. Má-li člen týmu předkládat vlastní účtenky, musí zbýt jiná oprávněná osoba. Samotná skupina se dvěma členy při volbě jednoho souhlasu nezaručuje dva podpisy.
5. Zapněte **Po schválení předat doklad účetnímu k přijetí** a **Pozastavit přípravu úhrady do ukončení schvalování**. Druhá volba přidává samostatnou kontrolu před uvolněním platby.
6. Na záložce **Vyzkoušet** porovnejte 49 999,99 Kč, 50 000 Kč a 50 000,01 Kč. Ověřte jména, počet kroků i to, kdo fakturu přijme. Pokud schází člověk nebo nesedí pořadí, vraťte se do **Pravidel**.
7. Použijte **Aktivovat řízený oběh** a potvrďte změnu. Zkontrolujte první skutečný koncept ještě před odesláním. Aktivace sama neodešle všechny staré koncepty.

Pro jednodušší postup vyberte **Jeden odpovědný tým**. Pro firmu s vlastními cestami zvolte **Převzít dnešní nastavení**. Šablona **Vedoucí jednotlivých středisek či zakázek** využije odpovědné osoby u jednotlivých hodnot jedné dimenze.

## 127.3 Kdo co smí

Správce nejprve přidělí lidem přístup k dané firmě a potřebná práva. Potom je vybere v pravidlech. Výběr do týmu ani zástup nerozšiřuje oprávnění k ostatním agendám.

| Role v postupu | Co nastavit a ověřit |
|---|---|
| Předkladatel | Vytvoření či změna přijatého dokladu a příslušná akce pro změnu stavu. Klient může předat podklady přes portál. |
| Schvalovatel | **Schvalovat přijaté doklady**. Úkol může vykonat přidělený člověk nebo platný zástupce. Pro práci s celým seznamem faktur jsou potřeba samostatná práva. |
| Účetní | Zápis do **Přijatých faktur** pro pracovní fronty a opravy, **Změnit stav přijaté faktury** pro přijetí. Přístup do podatelny a k žádostem klienta se řídí jejich vlastními právy. |
| Nákupčí | Přístup ke skladu a objednávkám. Odeslání ke schválení a rozhodnutí o objednávce patří různým lidem. Rozhodující potřebuje **Schvalování objednávek dodavatelům**. |
| Správce smluv | **Spravovat kontroly opakovaných výdajů** pro pravidla, přiřazení a výjimky. |
| Pracovník plateb | Čtení faktur a zápis do **Platebních příkazů**. Pro souhlas s dávkou zajistěte druhého oprávněného uživatele. |

Práva prakticky ověřte přihlášením za jednotlivé role. Uživatel s právem pouze k vlastním úkolům nemusí vidět účetní fronty. Pro uvolnění platby se přihlaste do aplikace interním uživatelským účtem.

## 127.4 Jak se vybere schvalovatel

1. **Rozsah.** Pravidlo může platit pro celý doklad, konkrétní hodnotu dimenze nebo všechny použité hodnoty jednoho typu. Dále můžete omezit druh dokladu, dodavatele a dolní hranici částky.
2. **Částka.** Hranice je včetně uvedené hodnoty, v Kč bez DPH. Pro rozsah dimenze se hodnotí její část. U cizí měny se použije přepočet na Kč. U dobropisů rozhoduje nastavení firmy, zda se porovnává částka se znaménkem nebo její absolutní hodnota.
3. **Pořadí.** Pro každý rozsah vyhraje první základní shoda shora. Specifické pravidlo pro dodavatele nebo vyšší limit proto obvykle umístěte nad obecné pravidlo. Podmíněné kroky označené **Vždy přidat** se použijí navíc.
4. **Bez shody.** Nenajde-li se základní pravidlo pro doklad ani pro některou dimenzi, použije se **Výchozí cesta bez shody**. Nastavte ji i pro faktury bez dimenze. U hodnot nepokrytých konkrétní cestou se zohledňuje i samostatné schvalování nastavené u dimenzí.
5. **Kroky.** V kroku určete osoby, tým nebo odpovědnou osobu dimenze. Zvolte, zda stačí jeden souhlas, nebo jsou nutné všechny. Stejné pořadí u více dimenzí může běžet souběžně. Celodokladové kroky následují po dimenzích.
6. **Dostupnost.** Zohlední se oprávnění, aktuální zástupy a případné vyloučení předkladatele. Prázdný povinný krok se nepovažuje za souhlas. Doplňte odpovědnou osobu nebo práva a požádejte o schválení znovu.

**Příklad rozdělení.** Z faktury na 80 000 Kč bez DPH patří 30 000 Kč středisku Servis a 50 000 Kč středisku Výroba. Při limitu 40 000 Kč na středisko vyhoví Výroba. Pravidlo pro celý doklad od 75 000 Kč vyhoví také. V náhledu ověřte, zda Servis nemá vlastní schvalování u dimenze. Hodnota celého dokladu s DPH v kartě slouží pro orientaci.

## 127.5 Simulace, změny a více firem

Na záložce **Vyzkoušet** zvolte **Modelový doklad**, **Vybraný koncept** nebo **Vzorek historie**. U vzorku lze vybrat 1 až 30 posledních dostupných dokladů. Použijí se uložené údaje dokladů a lidé i zástupy podle dnešního nastavení. Simulace nevyžádá rozhodnutí a nezmění stav faktur.

Projděte použité a překryté shody, výchozí cestu, kroky a chyby. Zkuste i doklad bez střediska, chybějícího vlastníka, cizí měnu, dobropis a nákup předložený jediným schvalovatelem.

- **Historie** ukazuje záznamy o změnách nastavení. Pokud mezitím uložil změnu jiný správce, znovu načtěte platnou konfiguraci a porovnejte ji se svým návrhem.
- **Stáhnout šablonu** přenese strukturu pravidel ve formátu JSON. V cílové firmě zvolte **Načíst šablonu** a vyberte soubor do 1 MB. Načtení nahradí pravidla a výchozí cestu rozpracovaného formuláře. Doplňte místní osoby, týmy, dimenze a dodavatele. Každou firmu vyzkoušejte a nastavení zvlášť potvrďte.
- **Vypnout řízený oběh** obnoví předchozí nastavení schvalovacích cest. Rozhodnutí zůstanou v historii. Před vypnutím projděte otevřená kola, schválené koncepty, pozastavené platby a čekající příkazy. Změnu nastavení nepoužívejte k uvolnění konkrétní platby.

## 127.6 Podatelna, originály a AI

1. V **Podatelně** otevřete příchozí podání. Podle používaných kanálů sem mohou přijít podklady z portálu, výzvy klientovi, ručního nahrání, e-mailu nebo nastavených složek. Podrobnosti připojení najdete v [Přijatých fakturách](23_Prijate_faktury.md).
2. V části **Příjem a zdroje dokladu** zkontrolujte původ, opakované doručení a související soubory. U rozděleného PDF si ověřte původní stránky. Pokud PDF obsahuje více faktur, rozdělte je podle stránek. Ke každé faktuře ponechte její vlastní přílohy.
3. Faktura v PDF a ISDOC mohou popisovat stejné plnění. Porovnejte dodavatele, číslo, měnu a částku. Pomocí **Přiřadit přílohu** propojte další podobu téhož dokladu nebo podpůrný soubor, například předávací protokol. Omylem přiřazený soubor lze **Vrátit do fronty**. Opakované doručení nejprve porovnejte s existujícím dokladem.
4. Ověřte, zda údaje pocházejí z ISDOC, z vytěžení nebo z ručního přepisu. Původ se eviduje u podání. Vždy porovnejte s originálem především dodavatele, číslo, hodnoty DPH, měnu, splatnost, účet, variabilní symbol a rozdělení nákladů.
5. V **AI vytěžování v podatelně** lze povolit jednotlivé zdroje a nastavit měsíční počet pokusů. Prázdné pole ponechá limit otevřený, nula nepovolí další pokus. Také opakované zpracování může spotřebovat pokus. Po vyčerpání limitu použijte ISDOC nebo ruční přepis. Tento limit platí pro podatelnu. Základní konfiguraci poskytovatele řeší [AI extrakce](25_AI_extrakce.md).
6. Připravte koncept a ověřte náhled schválení. Hromadný provozní import přijatých faktur v řízeném režimu ukládá koncepty. Po importu je najdete v přijatých fakturách. Samotné nahrání podkladů neznamená souhlas s nákupem.

## 127.7 Odeslání a rozhodnutí

V editoru zvolte **Uložit a odeslat ke schválení** nebo v detailu konceptu **Odeslat ke schválení**. Po uložení zkontrolujte nabídnuté osoby a postup po posledním souhlasu. Volba **Nechat v konceptech** ponechá uložená data pro pozdější doplnění. Při chybě plánu lze doklad předat k vyřešení. Zůstane konceptem.

Schvalovatel otevře **Moje úkoly** nebo použije odkaz ze žádosti. Na telefonu vidí dodavatele, svou část bez DPH, celkovou částku s DPH a splatnost. Před rozhodnutím porovná obsah s objednávkou nebo převzatou službou.

| Rozhodnutí | Následující krok |
|---|---|
| **Schválit mou část** nebo souhlas s dokladem | Započítá se hlas pro příslušný krok. Po splnění podmínek se otevře další krok nebo se dokončí schvalování. |
| **Vrátit k doplnění** | Uveďte konkrétní důvod, například chybějící číslo zakázky. Účetní doplní údaje a použije **Odeslat znovu ke schválení**. |
| **Zamítnout** | Uveďte důvod nesouhlasu. Účetní rozhodne, zda věc dořeší s dodavatelem, opraví a znovu předloží, nebo koncept stornuje. |
| **Interní dotaz** | Vyžádejte vysvětlení, pokud zatím nechcete rozhodnout. Odpověď sama nepřidá žádný souhlas. |

Při změně rozhodných údajů, například částky, dodavatele, účtu, originálu či rozdělení, se rozpracované schválení znovu posoudí. Použitelné souhlasy k nedotčeným částem se mohou převzít. V historii dokladu zkontrolujte aktuální kolo a záznamy rozhodnutí. Když starý odkaz přestal platit, otevřete aktuální úkol v aplikaci.

## 127.8 Denní práce účetní a zastupování

Začněte v **Oběhu dokladů**. U pracovních front sledujte splatnost, stáří a odpovědnou osobu. Jeden doklad může čekat na více schvalovatelů. Počet vašich úkolů se proto může lišit od počtu dokladů, které řeší účetní tým.

| Záložka | Postup |
|---|---|
| **Moje úkoly** | Rozhodněte o přidělených žádostech. |
| **Vyžaduje zásah** | Otevřete vrácené, zamítnuté a zablokované případy. Najdete tu i zablokované kolo bez přidělené žádosti. Dosud nepředložený koncept hledejte v přijatých fakturách. |
| **Čeká na ostatní** | Zkontrolujte otevřené kroky, připomeňte konkrétní žádost nebo ji předejte zástupci. |
| **Čeká na účetní** | Ověřte schválené koncepty, jejichž přijetí ještě neproběhlo. |
| **Interní dotazy** | Doplňte odpověď nebo uzavřete dořešené vlákno. |
| **Čeká na uvolnění úhrady** | Ověřte schválené přijaté nebo zaúčtované doklady čekající na kontrolu bankovního převodu. |
| **Hotovo** | Zkontrolujte dokončené případy. Doklad může stále čekat na skutečnou úhradu. |
| **Moje historie** | Dohledáte vlastní předchozí rozhodnutí. |

**Přehled čekání** seskupuje případy podle schvalovatelů a dodavatelů. Projděte zejména položky po splatnosti a opakované výjimky. Při kontrole seznamu přijatých faktur použijte také filtr stavu schvalování, funguje i ve firmě bez dimenzí.

**Zástup při dovolené.** V nastavení pod **Zástupy** určete zastupovaného, zástupce a platnost. Dva zástupy téže osoby nesmějí mít společný den. Otevřený úkol v řízené cestě lze v přehledu předat akcí **Předat zástupu**. Vyplňte důvod. Původní odkaz přestane platit a rozhodne platný zástupce. Před odchodem pracovníka projděte i jeho další otevřené žádosti a upravte složení týmů pro nové doklady.

**Připomenutí a upozornění.** Připomínku lze odeslat z otevřeného úkolu. Automatické připomínky vyžadují naplánovanou úlohu serveru. U řízených úkolů se od dvou dnů před splatností mohou připomínat již po dni od poslední žádosti či připomínky. Platí také nastavený maximální počet připomínek. Když e-mail nedorazí, použijte **Moje úkoly** a zkontrolujte adresu a nastavení odesílání.

V **Mých úkolech** zvolte **Zapnout upozornění**. Volba platí pro tento účet, firmu a prohlížeč. Při otevřené, viditelné a odemčené aplikaci se nové žádosti kontrolují po 30 sekundách. Dostupná systémová oznámení vyžadují souhlas prohlížeče, jinak se upozornění zobrazí v aplikaci. Po zavření aplikace se na tuto kontrolu nespoléhejte. Stávající úkoly uvidíte v počtu bez opětovného upozorňování.

**Účetní kancelář.** V nabídce **Úkoly podle firem** projděte počty svých čekajících žádostí a vyberte **Otevřít oběh**. Zkontrolujte název firmy, teprve poté rozhodněte. Okno pevně přiřazené firmě přepínání nenabízí. **Další práce** odkazuje podle práv také na nákupní objednávky ke schválení, žádosti o doklady a zprávy. Každou z těchto věcí vyřídíte v příslušné agendě.

## 127.9 Dotaz kolegovi a žádost klientovi

V kartě úkolu nebo detailu faktury otevřete **Interní dotazy → Položit dotaz**. Podle nabídky zvolte příjemce nebo účetní tým. Napište, co chybí, například kdo převzal dodávku. Odpověď zůstane u faktury. Po kontrole použijte **Označit jako vyřešené**. Interní obsah je přístupný účastníkům dotazu a oprávněnému účetnímu týmu.

Chybí-li podklad od klienta, přejděte na **Žádosti pro klienta**. Přes **Otevřít vyžádané doklady klienta** připravte samostatnou žádost s textem určeným pro klienta. Před odesláním ověřte osobu a popis požadovaného podkladu. Na faktuře použijte **Vybrat existující žádost** a propojte ji. Propojení samo neodesílá klientovi obsah interní diskuse. Po dodání ověřte přílohu a pokračujte v rozhodování.

## 127.10 Objednávka, příjemka a faktura

Ve firmě se [skladovou evidencí](37_Sklad.md) zapněte v přehledu řízeného oběhu **Kontrola nákupu → Zapnout předběžnou kontrolu objednávek a dokladů**. Podle potřeby zadejte tolerance množství a ceny v procentech a měsíční rozpočet v Kč bez DPH.

1. Připravte objednávku dodavateli s položkami. Vyžádejte schválení před odesláním. Rozhodnout musí někdo jiný než autor a předkladatel. Po úpravě schválené objednávky zkontrolujte stav a předložte ji znovu.
2. Pokud je nastavený rozpočet, kontroluje se měsíc data objednávky za firmu. Schválené závazky rezervují prostředky. Napojené přijaté, zaúčtované a zaplacené fakturované položky se promítají do čerpání, dobropisy se zohledňují. Čerpaná část snižuje zbývající rezervaci. Při chybějícím kurzu nebo nedostatku rozpočtu nejprve vyřešte příčinu.
3. Na konceptu faktury před schvalováním vyberte objednávku téhož dodavatele a přiřaďte jednotlivé řádky. Nabídka je omezená na poslední objednávky. Dopravu či další položku bez odpovídajícího řádku posuďte zvlášť. Pro řádek objednávky bez skladové karty lze potvrdit převzetí služby.
4. Porovnejte objednané a přijaté množství, dosavadní fakturaci, zbývající množství a jednotkovou cenu bez DPH. U různých jednotek nejdřív sjednoťte podklady. Pro porovnání různých měn doplňte kurzy. Kontrola hlásí překročení tolerancí. Neprovádí skladový příjem ani účetní opravu.
5. U odchylky zvolte **Předat nákupčímu**, vyberte člověka a napište, co má ověřit. Nákupčí najde **Moje odchylky k vyřízení** a zaznamená výsledek nebo případ vrátí zadavateli. Po opravě zkontrolujte skutečné hodnoty znovu. Vyřešení úkolu samo nemění fakturu.

**Částečná dodávka.** Objednáno 100 ks, přijato 60 ks, dříve vyfakturováno 40 ks. Při nulové toleranci nyní odpovídá příjmu dalších 20 ks. Faktura na 25 ks se vejde do objednávky, ale o 5 ks překročí příjem. Ověřte dodací list, případnou vratku a dobropis. Rozpočet pokrývá napojené nákupy, nezahrnuje automaticky všechny ostatní výdaje firmy.

## 127.11 Pravidelné výdaje a smlouvy

V detailu přijaté faktury zvolte **Porovnat s předchozími doklady**. Rychlé porovnání ukáže měsíc, součet s DPH v měně dokladu, podobné doklady a případnou změnu částky či účtu. Zadaný měsíční strop slouží tomuto porovnání. Pro trvalé sledování použijte **Smluvní kontrola výdajů → Otevřít kontrolu**.

1. Klikněte na **Nové pravidlo**, pojmenujte je a nastavte platnost, měsíc, čtvrtletí nebo rok. Částky se zde na rozdíl od schvalovacího limitu zadávají **s DPH v měně faktury**.
2. Vyplňte minimum a maximum jednoho dokladu, případně limit období. Ověřte účet podle smlouvy a teprve poté potvrďte účet dokladu jako výchozí. Můžete zapnout vyhledávání možných duplicit.
3. Bez reference se výchozí pravidlo použije pro nepřiřazené doklady stejného dodavatele, měny a druhu. U více smluv zadejte jejich reference. Ke konkrétní smlouvě přiřaďte každý související doklad přes **Smluvní pravidlo dokladu**, zvolte den v období plnění a doplňte důvod. Zkontrolujte počátek a konec vykázaného kalendářního období.
4. Při odchylce nejdříve ověřte dodatek, číslo dokladu a účet příjemce. U přiřazeného dokladu může správce použít **Zaznamenat výjimku** a doplnit důvod. Změna rozhodných údajů může vyžádat nové posouzení. Výjimka nepřijme doklad ani neuvolní platbu.
5. Při změně smlouvy upravte pravidlo s důvodem. **Pozastavit kontrolu** a **Obnovit kontrolu** použijte při dočasné změně. Dřívější úkony najdete v **Historii smluvní kontroly**.

Při sloučení duplicitních karet dodavatele se smluvní pravidla přesunou na cílovou kartu. Pokud mají obě karty pravidlo se stejnou referencí, měnou a druhem dokladu, nejprve odlište reference. Odkazuje-li na zdrojovou kartu schvalovací pravidlo, převeďte ho před sloučením na cílovou kartu a v simulaci ověřte, kdo bude za dodavatele schvalovat.

Například dva měsíční doklady na 8 000 a 9 000 Kč mohou samostatně vyhovět maximu 10 000 Kč. Při stropu období 15 000 Kč už součet překračuje limit o 2 000 Kč.

Upozornění **Doklady těsně pod stejným limitem** prověřuje blízké doklady dodavatele v okolí tří dnů u hranice schvalování. Otevřete související doklady a zjistěte, zda patří k jednomu plnění. Jde o podnět pro člověka, který může mít běžné vysvětlení, třeba dvě dílčí dodávky.

## 127.12 Přijetí, zaúčtování a úhrada

**Přijetí.** Podle nastavení poslední souhlas spustí přijetí nebo ponechá schválený koncept účetnímu. Ve druhém případě použijte **Čeká na účetní → Zkontrolovat a přijmout**. Ověřte číslo, účetní období, datum plnění, DPH, zařazení a vazby na sklad. Zaúčtování se řídí pravidly firmy. U již zaplacené účtenky doložte skutečnou úhradu, abyste ji podruhé nepřipravili k platbě.

**Uvolnění převodu.** Při zapnutém pozastavení zkontrolujte v detailu přijatého dokladu příjemce, částku, měnu, účet nebo IBAN a variabilní symbol. Neznámou změnu účtu potvrďte s dodavatelem přes dříve ověřený kontakt. Zvolte **Uvolnit platbu → Potvrdit**. Teprve poté připravte QR platbu nebo zařaďte fakturu do příkazu. Při změně údajů proveďte novou kontrolu. Funkce **Pozastavit platbu** zablokuje další přípravu či export. Již předaný příkaz případně řešte přímo v bance.

**Druhý člověk u příkazu.** V nastavení zadejte **Schválení platebního příkazu druhou osobou od částky v Kč**. Prázdné pole tuto volbu vypne. Nula ji vynutí pro každý nový příkaz obsahující přijatou fakturu. U vyšší hranice se kontroluje celá příslušná dávka od této částky včetně. Je-li limit nastavený, kontrola platí i pro všechny takové příkazy v cizí měně.

1. První pracovník vytvoří [platební příkaz](26_Platebni_prikazy.md).
2. Druhý oprávněný uživatel v historii otevře **Kontrola dávky**, porovná položky a použije **Schválit příkaz**.
3. Před stažením nebo předáním bance se znovu kontroluje platnost souhlasu a dostupnost úhrad. Pokud se položky změnily, znovu ověřte doklady a aktuální příkaz. Zastaralou dávku případně sestavte znovu.
4. Autorizaci dokončete podle pravidel banky. Skutečnou úhradu doložte výpisem nebo spárováním. Záznam již proběhlého bankovního pohybu je možný i při probíhajícím sporu.

## 127.13 Když se práce zastaví

| Co vidím | Co ověřit |
|---|---|
| Chybí Flow dokladů | Ověřte aktivní firmu, aktivaci řízeného oběhu a svou roli. Při samostatném schvalování hledejte **Ke schválení**. |
| Nikdo nedostal úkol | V přijatých fakturách ověřte, zda byl koncept odeslán. V **Vyžaduje zásah** zkontrolujte chybějícího vlastníka, vypršený zástup, jediného předkladatele a kurz. |
| Částka spadla pod jiné pravidlo | Porovnejte základ bez DPH, použitý kurz, rozdělení mezi dimenze, znaménko dobropisu a pořadí pravidel v simulaci. |
| Všichni schválili a doklad je stále koncept | Projděte **Čeká na účetní** a případné chyby přijetí. Zkontrolujte uzamčené období a povinná pole. |
| Chybí QR nebo doklad v příkazu | Prověřte stav přijetí, způsob úhrady, zbývající částku, účet příjemce a aktuální uvolnění. |
| Příkaz nelze předat bance | Porovnejte autora a schvalující osobu, verzi dávky a změny jednotlivých dokladů od její přípravy. |
| Klient nevidí požadavek | Ověřte, že existuje samostatná klientská žádost se správným adresátem. Interní dotaz zůstává ve firmě. |

Pro přenos změn do jiné aplikace lze v [nastavení webhooků](96_Nastaveni.md#961614-odchozi-webhooky) vybrat událost `purchase_invoice.flow_changed`. Popis obsahu a ověřování najdete v [API](103_API.md#103927-odchozi-webhooky).

## 127.14 Řízený nákup od objednávky po úhradu

Pokud firma rozhoduje o výdaji předem, předložte nejprve objednávku nebo smlouvu. Rozpočtář schválí konkrétní plnění a jeho cenu. Když následná faktura přesně odpovídá schválenému nákupu, mohou její věcnou správnost potvrdit jen žadatelé dotčených položek. Účetní kontrola a uvolnění platby se dál řídí pravidly firmy.

### 127.14.1 Zapnutí a pravidla

1. V **Firma → Nastavení → Schvalování dokladů** aktivujte a uložte řízený oběh. Připravte také záložní cestu pro doklady, které nevyhoví žádnému pravidlu.
2. V přehledu otevřete část **Řízený nákup**. Zaškrtněte **Zapnout řízený nákup**. Samostatně zvolte smlouvy, potvrzování žadateli, rozpočty, výhled plateb, upozornění a návrhy při vytěžení. Stiskněte **Uložit nastavení nákupu**. Pro první vyzkoušení ponechte obě tolerance na nule.
3. V pravidlech zvolte druh dokladu **Nákupní objednávka** nebo **Nákupní smlouva**. Zkontrolujte i pravidla platná pro všechny druhy. Pro souhlas vedoucího každého střediska použijte pravidlo podle typu dimenze s odpovědnou osobou. Pro nákup od 100 000 Kč bez DPH přidejte pravidlo za celý doklad s finančním ředitelem. Hranice se uplatní i při přesných 100 000 Kč.
4. V **Nákup → Řízený nákup** zkontrolujte dostupné záložky. Nabídka závisí na aktivních volbách a právech pro přijaté faktury. Správce firmy může měnit rozpočty. Schvalovatel otevře vlastní úkol v **Nákup → Flow dokladů → Moje úkoly**.

Nákupy jsou volitelné pro každou firmu. Před vypnutím dokončete nebo stornujte otevřené podklady, včetně konceptů a vrácených dokladů. Před vypnutím řízeného oběhu vypněte nejprve řízený nákup. Dřívější samostatná kontrola skladových objednávek je popsaná v § 127.10.

### 127.14.2 Objednání služby a zboží

**Bez skladu.** V záložce **Objednávky** založte nákupní objednávku. Vyberte dodavatele a uveďte účel. Číslo můžete převzít z vlastního systému, aby je dodavatel uvedl na faktuře. Při prázdném čísle jej aplikace přidělí. U cizí měny zadejte plánovací kurz v Kč za jednotku měny.

- **Autor** je uživatel, který doklad pořídil. **Nákupčí** nákup zajišťuje. **Žadatel** potvrdí obsah dodávky a může být na každém řádku jiný. Vybírejte osoby s právem schvalovat přijaté faktury.
- U paušálu použijte čerpání částkou a jako cenu zadejte celkový základ. U hodin nebo kusů vyberte množstevní čerpání a uveďte jednotku, množství a cenu za jednotku. Ověřte sazbu DPH, očekávané dodání a datum platby.
- Výchozí dimenze použijte při přidávání položek. Na řádku lze spojit například středisko Výroba a zakázku A. Pro další středisko rozdělte nákup do samostatných řádků. Dva pohledy na stejnou částku se do firemního součtu promítnou jen jednou.
- Do pole pro přílohu vložte HTTPS odkaz na dokument v úložišti, ke kterému mají schvalovatelé přístup. Prokazatelnou verzi uchovejte v úložišti, aplikace ukládá adresu.

**Se skladem.** Pro zboží na skladové kartě začněte v **Sklad → Objednávky**. Uložte koncept. Před jeho běžným schválením vyberte **Uložit a předat do řízeného nákupu**. Doplňte odpovědné osoby, dimenze a termíny. Ceny a množství jsou převzaté ze skladového podkladu. Pokud potřebujete před odesláním opravit tyto údaje, stornujte nepoužitý podklad v řízeném nákupu, opravte skladový koncept a předejte jej znovu. Po schválení objednávku odešlete ze skladu. Příjemku založte z této objednávky a zaúčtujte ji.

**Schválení.** Po uložení zvolte **Zobrazit schvalovací cestu**. Ověřte osoby, částky a kroky a zvolte **Předat ke schválení**. Vlastní výdaj nesmí žadatel schválit místo nezávislé odpovědné osoby. V **Moje úkoly → Objednávky a smlouvy k mému schválení** zvolte **Otevřít ke schválení**. Nákup můžete schválit, vrátit nebo zamítnout. V historii dokladu ověříte rozhodnutí i verze. U dosud nečerpaného nákupu použijte při změně **Připravit novou verzi** a předložte ji znovu. Přenést lze pouze souhlasy ke krokům, pro které se podklady a pravidla nezměnily.

### 127.14.3 Smlouvy, dodatky a kalendář

| Druh smlouvy | Jak ji zadat |
|---|---|
| Pevná částka | Zadejte sjednaná plnění a data očekávaných plateb. |
| Pravidelná platba | Připravte první položku. V **Rozpis pravidelných plateb** vyberte první termín, počet a četnost. **Vytvořit rozpis** nahradí první řádek jednotlivými termíny. Ověřte poslední datum i součet za smlouvu. |
| Platby za milníky | Zadejte samostatný řádek pro každý milník. Převzetí a fakturaci kontrolujte postupně. |
| Rámcový limit | Zadejte strop a platnost rámce. Po schválení zvolte rámec na dílčí objednávce téhož dodavatele ve stejné měně. Čerpání a volný limit uvidíte v detailu smlouvy. Do plánu a rozpočtu vstupují objednávky, samotný rámec se k nim nepřičítá. |

**Dodatek k již čerpané smlouvě.** Vytvořte novou smlouvu pro téhož dodavatele ve stejné měně. V poli **Dodatek ke smlouvě** zvolte původní nerámcovou smlouvu. Uveďte pouze nová plnění, vlastní číslo dodatku a odkaz na jeho znění. Dodatek má samostatné schválení a rozpočet. Při zmenšení rozsahu nejprve ukončete nahrazovaný zbytek původního plnění. Původní fakturace se tím nepřepíše. Před uzavřením smlouvy dořešte její otevřené dodatky nebo dílčí objednávky.

### 127.14.4 Přiřazení faktury a návrhy AI

1. Na konceptu přijaté faktury otevřete **Čerpání schválených nákupů**. Při povoleném vytěžení AI hledá číslo objednávky nebo smlouvy přímo na dokladu. Zkontrolujte je podle originálu. Přes **Upravit přiřazení** je můžete zadat či opravit ručně. Po uložení se návrhy vyhodnotí znovu.
2. Aplikace porovná referenci, dodavatele, měnu a položky. U zboží využije také dostupné kódy skladových karet. U jednoznačné shody použijte **Použít návrh**. Více jednoznačných shod lze vložit najednou. Projděte částky i množství před uložením. Bez reference se podobné položky nabízejí k ruční kontrole. Pokud návrh chybí, vyhledejte podklad podle čísla.
3. Souhrnnou položku faktury rozdělte na několik částí. Pro každou vyberte zdrojový řádek a zadejte částku bez DPH, při množstevním čerpání také množství. Součet částí musí pro zkrácení odpovídat celé položce. Zkontrolujte přenesená střediska a zakázky.
4. U služby označte **Služba převzata** jen po ověření skutečného plnění. U skladového zboží se převzetí kontroluje proti příjemkám. Návrh AI sám žádnou část dodávky nepotvrzuje.
5. Uložte přiřazení. Uvidíte schválenou hodnotu, dřívější čerpání, tuto fakturu, zbytek a případné překážky. Při splnění všech podmínek uvidíte jména žadatelů. Poté zahajte schvalování faktury. Každý dotčený žadatel rozhoduje přímo v aplikaci. Pokud firma vylučuje předkladatele ze schvalování a fakturu předloží některý z jejích žadatelů, použije se úplná cesta. Je-li aktivní závěrečná kontrola účetním, dokončete ji i u tohoto dokladu.

**Kdy zůstane plná cesta.** Zkrácení vyžaduje běžnou kladnou fakturu ve stejné měně, úplné pokrytí všech položek platným schválením a oprávněné žadatele. Doprava bez podkladu, změněné dimenze, chybějící příjem, možné duplicity, nesprávná sazba nebo překročení limitu se musí prověřit. Tolerance dovoluje podle nastavení odchylku jednotkové ceny a přijatého množství. Nezvyšuje sjednaný finanční strop. Při změně podkladu či nastavení se při dalším rozhodnutí nebo přijetí znovu ověří, zda lze krátkou cestu použít.

**Zvláštní doklady.** Zálohy, vyúčtování se zálohou, dobropisy, vratky a úhrady v jiné měně posuďte samostatně. Dobropis automaticky neobjedná náhradní plnění. Po stornu zkontrolujte saldo i historii čerpání před přiřazením náhradního dokladu. Pokud se závazek neuskuteční, ukončete nevyčerpaný zbytek. U náhradní dodávky zajistěte nové schválení. U nepřiřazené faktury a u záloh zkontrolujte ručně, zda plán nezůstal vedle skutečného výdaje.

### 127.14.5 Rozpočet, saldo a výhled

- **Rozpočty** se vedou měsíčně v Kč bez DPH za firmu nebo hodnotu dimenze. Zvolte vlastníka a limit. Vlastník je evidovaná odpovědná osoba, schvalovací právo určují pravidla Flow. U objednávek a pevných smluv rozhoduje měsíc dokladu. U pravidelných plateb a milníků se použije měsíc termínu platby, bez něj měsíc dokladu. Poslední souhlas ověřuje dostupné limity. Při překročení upravte rozsah nebo nechte správce opravit rozpočet.
- **Saldo nákupů** rozlišuje objednanou hodnotu, čerpání a zbývající rezervaci. Čerpání vzniká při přijetí odpovídající faktury. Koncept zůstává návrhem. Filtrujte podle dodavatele, žadatele, dimenze a období. Ze zdrojové položky přejdete na nákup a z přiřazeného čísla na fakturu.
- **Výhled plateb** ukazuje zbytek k fakturaci včetně DPH. Částka bez termínu je vyčíslená zvlášť. Týdenní prognóza obsahuje jen datované položky vybrané měny v daném časovém okně. Po přijetí faktury se za vyčerpanou část použije její skutečná splatnost a zbývající úhrada. Souhrn v Kč používá plánovací kurz z nákupu. Pro další práci použijte **Export CSV**.
- **Ukončit zbytek položky** uvolní nevyčerpanou část konkrétní položky mimo sklad. U skladové objednávky nejdříve zavřete nedodaný zbytek ve skladu. Doručené, dosud nevyfakturované zboží před konečným ukončením prověřte. **Ukončit zbývající plnění** ukončí zbytek celého dokladu. Vždy uveďte důvod.

**Příklad.** Dvě střediska objednala plnění za 60 000 a 40 000 Kč bez DPH. Při 21 % DPH činí plán 121 000 Kč. Po přijetí faktury za 20 000 a 10 000 Kč bez DPH zbývá 70 000 Kč rezervace. Týdenní výhled při splatnosti v jeho rozsahu obsahuje 36 300 Kč na faktuře a 84 700 Kč na nevyfakturovaném zbytku. Po úhradě zbývá 84 700 Kč. Ukončením nedodané části druhého střediska za 30 000 Kč bez DPH se plán sníží na 48 400 Kč.

### 127.14.6 Upozornění

V záložce **Upozornění** otevřete příslušnou položku. Kontrolujte čekající rozhodnutí, koncept faktury před převzetím, blížící se konec platnosti smlouvy, chybějící či uplynulý termín, očekávané dodání a dlouho nevyčerpaný nákup. U opakovaných objednávek téhož dodavatele aplikace upozorní na částky od 90 % do méně než 100 % hranice za celý doklad v období 30 dní. Prověřte, zda spolu nákupy věcně souvisejí. Upozornění samo platbu ani schválení nezastaví. Počty a upozornění najdete v aplikaci.
