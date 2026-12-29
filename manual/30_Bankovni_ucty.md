# 30. Bankovní účty, přímé napojení a e-mailová avíza (IMAP)

> Návod, jak v MyÚčtu založit bankovní účty firmy, napojit banku přímo přes API,
> odeslat platební příkaz a načítat bankovní avíza, PDF výpisy a PDF faktury
> z e-mailové schránky. Pro správce firmy, účetní a administrátory.
> Cesta: `Peníze → Bankovní účty`.

Stránka `Peníze → Bankovní účty` má tyto záložky:

<!-- cols: 34 66 -->
| Záložka | K čemu slouží |
|---|---|
| **Bankovní výpisy** | Import výpisů a párování plateb (viz [Banka](29_Banka.md)). |
| **Všechny pohyby** | Přehled všech transakcí napříč výpisy, účty a roky s filtry a párováním. Vidí ji každá firma (viz [Banka § 29.13.3](29_Banka.md#29133-vsechny-pohyby)). |
| **K zaúčtování**, **Kontace účtů** | Účetní automatika. Vidí je jen firma s podvojným účetnictvím (viz [§ 30.11.2](#30112-kontace-uctu-analytika-221-jen-podvojne-ucetnictvi) a [Banka](29_Banka.md)). |
| **Měny a účty** | Seznam bankovních účtů a přímé napojení na banku. Vidí ji ten, kdo smí číst nastavení bankovních účtů. |
| **Stavy na účtech** | Aktuální zůstatky a jejich vývoj. |
| **Bankovní avíza a PDF z e-mailu** | Nastavení IMAP, mapování avíz, parsery. Vidí ji administrátor. |

Bankovní avízo je e-mail od banky s údaji o platbě. MyÚčto ho umí pravidelně načítat, vytěžit z něj variabilní symbol, částku, měnu, datum a vlastní účet a vytvořit z něj bankovní transakci stejně jako z [výpisu](29_Banka.md).

## 30.1 Kdy to potřebujete

- Zakládáte firmu v MyÚčtu a potřebujete zadat bankovní účty pro PDF faktury, QR platby a výpisy.
- Chcete, aby se pohyby z banky stahovaly samy, bez ručního nahrávání GPC.
- Chcete z aplikace poslat platební příkaz bance.
- Banka posílá avíza o platbách e-mailem a vy je chcete automaticky párovat s fakturami.
- Banka posílá PDF výpisy nebo dodavatelé posílají faktury do stejné schránky a vy je chcete načíst bez ručního nahrávání.
- Potřebujete vidět, kolik peněz je na kterém účtu.
- V podvojném účetnictví potřebujete každému účtu přidělit analytiku 221 a dokladovou řadu.

<!-- cols: 24 40 36 -->
| Kdy | Co udělat | Kde v aplikaci |
|---|---|---|
| jednou při zavádění | Přidat bankovní účty | záložka **Měny a účty**, [§ 30.3](#303-krok-za-krokem-pridani-bankovniho-uctu) |
| jednou při zavádění (podvojné účetnictví) | Zkontrolovat analytiku 221 a dokladovou řadu | záložka **Kontace účtů**, [§ 30.4](#304-krok-za-krokem-analytika-221-a-dokladova-rada) |
| jednou za účet | Napojit banku přímo | záložka **Měny a účty**, sekce **Přímé napojení na banku**, [§ 30.5](#305-krok-za-krokem-prime-napojeni-banky) |
| podle potřeby | Odeslat platební příkaz | `Nákup → Platební příkazy`, [§ 30.6](#306-krok-za-krokem-odeslani-platebniho-prikazu-do-banky) |
| jednou za schránku | Nastavit IMAP a mapování avíz | záložka **Bankovní avíza a PDF z e-mailu**, [§ 30.7](#307-krok-za-krokem-nacitani-bankovnich-aviz-z-e-mailu) |
| průběžně | Podívat se na zůstatky | záložka **Stavy na účtech** |

## 30.2 Než začnete

1. **Oprávnění.** Správa napojení a ruční načítání vyžadují právo zápisu k bankovním účtům. Odeslání příkazu vyžaduje právo zápisu k bankovním účtům i platebním příkazům. Záložku s IMAP a parsery vidí administrátor. Záložky účetní automatiky vidí jen firma s podvojným účetnictvím.
2. **Smlouva s bankou.** Pro přímé napojení potřebujete u banky aktivovanou službu API (podle banky token, certifikát nebo souhlas). Co konkrétně, najdete v [§ 30.11.5](#30115-podporovane-banky-a-jejich-pozadavky).
3. **Šifrovací klíč serveru.** Přístupové údaje k bance se ukládají šifrovaně. Správce instalace musí mít nastavený samostatný šifrovací klíč serveru (viz [§ 30.11.4](#30114-prime-napojeni-spolecna-pravidla)).
4. **IMAP schránka** pro avíza a PDF: server, uživatel a heslo schránky, do které banka avíza posílá.
5. **Podvojné účetnictví** pro analytiku 221, kontace a automatické zaúčtování.

## 30.3 Krok za krokem: přidání bankovního účtu

Sekce **Měny + bankovní účty** je čistý seznam účtů firmy. Účet zde nastavujete stejně pro PDF faktury, QR platby a GPC výpisy.

1. Otevřete `Peníze → Bankovní účty`, záložku **Měny a účty**.
2. Klikněte na **Nový bankovní účet**. Pro více účtů ve stejné měně použijte totéž tlačítko a vyberte stejný kód měny.
3. Vyplňte **Měna**, **Název účtu**, **Číslo účtu** a **Kód banky**, případně **Název banky**, **IBAN** a **BIC**.
4. Zapněte **Aktivní účet**. Chcete-li, aby byl účet výchozí pro měnu, zaškrtněte **Výchozí účet pro tuto měnu** (pro jeden kód měny může být jen jeden).
5. Uložte.

**Jak poznáte, že je hotovo:** Zobrazí se hláška „Bankovní účet uložen“ (nebo „přidán“) a účet je v seznamu. Neaktivní účet se v nabídkách nepoužije. Smazat účet jde ikonou u řádku po potvrzení.

> [!TIP]
> Slovenský účet můžete zadat slovenským IBANem, se správným kódem banky a měnou EUR.

U zahraničního účtu zadejte do **Kód banky** národní kód banky, například britský sort code `60-84-64` (nejvýše 10 znaků). Faktura ho vytiskne na samostatném řádku („Sort code: 60-84-64“) vedle čísla účtu, takže z něj zaplatí i odběratel domácím převodem. Necháte-li pole prázdné, vezme faktura sort code z britského IBANu. Výpisy, párování a QR platba pracují jen s českým kódem banky, u zahraničního účtu proto rozhoduje IBAN.

## 30.4 Krok za krokem: analytika 221 a dokladová řada

Jen pro podvojné účetnictví. Každý bankovní účet má vlastní analytiku syntetického účtu 221 (221.100, 221.200 …), která se přidělí automaticky.

1. Otevřete `Peníze → Bankovní účty`, záložku **Kontace účtů**. Účty se v ní objeví po importu prvního výpisu.
2. U každého účtu zkontrolujte **Název**, **Druh** (běžný účet, spořicí účet, termínovaný vklad), **Analytika**, **Dokladová řada** a **Aktivní**. Účet kreditní karty (231) se tu nenastavuje, spravuje ho stránka Kreditní karty.
3. Potřebujete-li účet namapovat na konkrétní analytiku, kterou už v osnově používáte (například termínovaný vklad na 221.100), přepište číslo za tečkou (1 až 6 číslic). Vedle se ukáže výsledný účet.
4. Chcete-li změnit dokladovou řadu zápisů (například `BCR`), přepište ji. Smí obsahovat písmena A-Z a číslice, nejvýše 10 znaků, a jedna řada patří vždy jen jednomu účtu.
5. Máte-li zapnuté [dimenze](114_Dimenze.md), můžete účtu nastavit **Výchozí dimenze**: ve sloupci klikněte na **Upravit** a pro každý typ vyberte nejvýše jednu hodnotu. Dostane je řádek banky pohybů na účtu, které hodnotu typu nemají samy ani z hrazených dokladů, a u pohybů bez dokladu (úroky, srážková daň, poplatky) i jejich protiúčet (viz [§ 114.11.5](114_Dimenze.md#114115-vychozi-dimenze)).
6. Klikněte na **Uložit**.

**Jak poznáte, že je hotovo:** Zobrazí se hláška „Bankovní účty byly uloženy.“ a u každého účtu je vidět jeho analytika (například `221.200`). Po změně řady aplikace ukáže počet přečíslovaných bankovních zápisů v otevřených obdobích.

> [!WARNING]
> Analytiku, kterou už používá jiný účet, systém odmítne. Jednou přidělenou analytiku nelze zrušit, jen změnit na jiné číslo. Zápisy zaúčtované před přidělením analytiky zůstávají na syntetice 221 (viz [§ 30.11.2](#30112-kontace-uctu-analytika-221-jen-podvojne-ucetnictvi)).

## 30.5 Krok za krokem: přímé napojení banky

Přímé napojení stahuje pohyby z banky samo. Podrobnosti pro každou banku (certifikáty, tokeny, souhlasy) jsou v [§ 30.11.5](#30115-podporovane-banky-a-jejich-pozadavky). Postup je u všech bank podobný:

1. Otevřete `Peníze → Bankovní účty`, záložku **Měny a účty**. Pod seznamem účtů je sekce **Přímé napojení na banku**.
2. U účtu klikněte na **Napojení banky** a vyberte banku.
3. Vyplňte údaje podle banky (například **API token** u Fio a MONETA, **Číslo smlouvy ČSOB CEB** a certifikát u ČSOB, certifikát u Raiffeisenbank). Účet musí mít zapnuté **Aktivní účet**.
4. Klikněte na **Ověřit a uložit**. U bank s OAuth (Česká spořitelna, KB+) pokračujte do banky tlačítkem a udělte souhlas, pak se aplikace sama vrátí na záložku **Měny a účty**.
5. Klikněte na **Načíst pohyby**. Prázdné pole **Od data** navazuje na předchozí načítání. Pro ruční načtení vyplňte obě data, nejvýše 31 dní včetně krajních dnů.

**Jak poznáte, že je hotovo:** Zobrazí se hláška „Načtení dokončeno“ s počtem nových, spárovaných a přeskočených pohybů a odkaz **Otevřít načtený výpis**. Napojení má stav **Napojení je aktivní**.

Vypnutím napojení ho pozastavíte. **Odpojit** odstraní uložený token, načtené pohyby a historie odeslaných příkazů zůstanou. Při změně nastavení nechte pole tokenu prázdné, chcete-li ho zachovat.

> [!TIP]
> Pravidelné načítání obstará cron (viz [§ 29.13.20 Přímé napojení na banku](29_Banka.md#291320-prime-napojeni-na-banku-api)). Ruční tlačítko **Načíst pohyby** nepotřebujete, když cron běží.

## 30.6 Krok za krokem: odeslání platebního příkazu do banky

Přímé předání příkazu bance je určené pro tuzemské příkazy v CZK. Přijetí bankou je jen předání k autorizaci, ne úhrada.

1. Otevřete `Nákup → Platební příkazy`, vyberte tuzemské faktury a účet plátce v CZK.
2. Klikněte na **Připravit příkaz pro banku**. Příkaz se uloží a nabídne v sekci **Odeslání platebního příkazu do banky** pod přehledem faktur (vybrat lze i dříve uložený příkaz z historie).
3. Zkontrolujte napojení účtu a klikněte na **Odeslat do banky**. V potvrzení zkontrolujte účet, počet plateb a částku.
4. V internetovém bankovnictví příkaz zkontrolujte a autorizujte. U České spořitelny klikněte na **Podepsat v George**: aplikace vás přesměruje do banky, dávku tam podepíšete a vrátíte se zpět na platební příkazy.

**Jak poznáte, že je hotovo:** Aplikace ukáže výsledek odeslání a referenci banky. U České spořitelny se stav změní z **čeká na podpis** na podepsáno a po provedení plateb na provedeno; ověřit ho můžete tlačítkem **Ověřit stav v bance**. Skutečnou úhradu prokáže až bankovní pohyb.

> [!WARNING]
> Přijatý, odmítnutý i nejasný výsledek blokuje další odeslání stejného příkazu. Při výpadku spojení nebo nejasném výsledku nejdřív ověřte příkaz v internetovém bankovnictví, než vytvoříte jakoukoli další platbu.

## 30.7 Krok za krokem: načítání bankovních avíz z e-mailu

Aby se avíza načítala, potřebujete IMAP účet, mapování na bankovní účet a parser.

1. Otevřete záložku **Bankovní avíza a PDF z e-mailu** a rozbalte nastavení.
2. V části **Vaše nastavení pro načítání bankovních avíz a PDF z e-mailů** klikněte na **Nový IMAP účet** a vyplňte **Název**. Pro Exchange Online zvolte **Microsoft 365 (OAuth 2.0)**. Připojuje se přes aplikaci, kterou si zaregistrujete ve svém Microsoft Entra; správce organizace jí v Exchange Online povolí přístup ke schránce. Formulář to připomene a odkáže na [návod pro Microsoft Entra, Exchange a MyÚčto](96_Nastaveni.md#9671-pripojeni-schranky-microsoft-365-pres-imap). U schránky s přihlášením heslem vyplňte **Host**, **Port**, **Šifrování**, **Uživatel** a **Heslo**. Klikněte na **Procházet** a vyberte **Složku**.
3. Zapněte **Povolit zpracování bankovních avíz z tohoto účtu** a **Načítat bankovní avíza**. Zkontrolujte **Vyžadovat ověření autenticity (DKIM/DMARC)** a vyplňte **Důvěryhodný authserv-id** (viz [§ 30.11.9](#30119-overeni-autenticity-e-mailu-dkimdmarc)).
4. Klikněte na **Uložit IMAP účet**, potom u účtu v seznamu na **Test**.
5. V části **Mapování bankovních avíz** u každého bankovního účtu vyberte **IMAP účet**, **Parser** (nebo nechte **Automatický výběr**) a **Toleranci**. Klikněte na **Uložit mapování**.
6. Klikněte na **Spustit scan**.

**Jak poznáte, že je hotovo:** Hláška „Scan bankovních avíz dokončen“ a v přehledu **Zpracované e-maily** je u zprávy stav a navázaná transakce. Avízo se zobrazí jako transakce stejně jako pohyb z výpisu.

Automatická úloha `cron-bank-email-notices` prochází zapnuté IMAP schránky všech firem. V přehledu úloh její report uvádí počet firem (`suppliers`), skenovaných schránek (`accounts`) a načtených zpráv (`fetched`). Čas **Poslední scan** u schránky se aktualizuje i při skenu bez nových zpráv.
Selhání připojení ke schránce se promítne do chybového stavu celé úlohy; report uvede ID firmy, ID schránky a důvod chyby. Ostatní schránky se dál zpracují.

> [!WARNING]
> Nové mapování začíná volbou **Žádný IMAP účet**. Takový řádek se při scanu nepoužije, dokud nezvolíte konkrétní IMAP účet nebo vědomě nepovolíte **Všechny IMAP účty**.

Nezpracuje-li se vaše avízo, vyzkoušejte parser v sekci **Parser provideri**: vložte text e-mailu, odesílatele a předmět a klikněte na **Otestovat parser**. Systémový parser se přímo neupravuje, použijte u něj **Duplikovat** (viz [§ 30.11.12](#301112-parser-provideri)).

Pravidelný scan zařídí cron `cmd/cron-bank-email-notices.sh` každých 30 minut (viz [§ 30.11.17](#301117-cron-pro-e-mailova-aviza)).

## 30.8 Krok za krokem: načítání PDF faktur a výpisů z příloh

U každého IMAP účtu zapnete dvě samostatné větve zpracování příloh.

1. U IMAP účtu zapněte **Načítat PDF faktury z příloh** (výchozí je vypnuto). Doklady adresované vaší firmě se založí do `Nákup → Příchozí doklady`.
2. Případně zapněte **Načítat PDF výpisy z příloh** (výchozí je vypnuto). Výpis banky, kterou aplikace umí číst a který patří k účtu vaší firmy, se naimportuje včetně párování plateb s fakturami.
3. Chodí-li vám od banky avízo i PDF výpis na tentýž pohyb, vypněte **Načítat bankovní avíza**, ať se pohyby nezdvojí.
4. Vedete-li víc firem a chodí-li jejich doklady do jedné schránky, zapněte **Načítat pro všechny firmy**. Výpisy, avíza i doklady se pak rozdělí mezi firmy, do kterých smíte zapisovat (viz [§ 30.11.19](#301119-jedna-schranka-pro-vice-firem)).
5. Výsledek každé přílohy najdete v tabulce **PDF doklady z příloh** pod přehledem zpracovaných zpráv.

**Jak poznáte, že je hotovo:** U příloh je výsledek **Přidáno do příchozích dokladů** (faktura) nebo **Naimportován bankovní výpis** (výpis). Příloha mimo vás skončí jako **Není doklad pro nás** nebo **Výpis k cizímu účtu** a nic se nezaloží.

> [!TIP]
> Skenované PDF bez textové vrstvy aplikace nerozpozná (nemá OCR). Takový doklad nahrajte do fronty příchozích dokladů ručně.

## 30.9 Krok za krokem: kontrola stavů na účtech

1. Otevřete záložku **Stavy na účtech**.
2. V tabulce **Aktuální stav na účtech** zkontrolujte u každého účtu **Aktuální stav**, **Stav v CZK** a datum **K datu**. Štítek **z API**, **z avíza** nebo **z převodu** říká, odkud údaj pochází.
3. Pod tabulkou je graf měsíčních konečných zůstatků každého účtu v jeho měně a graf **Celkový vývoj v CZK** s řadou **Celkem**.

**Jak poznáte, že je hotovo:** Zůstatek sedí na poslední výpis nebo na internetové bankovnictví. Vychází z posledního oficiálního GPC nebo PDF výpisu (viz [§ 30.11.1](#30111-stavy-na-uctech)).

## 30.10 Když něco nejde

<!-- cols: 30 34 36 -->
| Co vidíte | Proč | Co udělat |
|---|---|---|
| „Bankovní účet je v MyÚčto neaktivní“ | Účet nemá zapnuté **Aktivní účet** | V seznamu **Měny a účty** otevřete úpravu účtu, zapněte **Aktivní účet** a uložte. |
| „Žádný z vašich účtů zatím nemá podporované přímé napojení“ | Kód banky účtu nemá konektor | Pohyby nahrávejte jako GPC nebo PDF výpis (viz [Banka](29_Banka.md)). |
| Server nedokázal přeložit adresu banky (DNS), nemůže se připojit nebo komunikace překročila časový limit | Síťový problém na straně serveru | Správce ověří síť, firewall a proxy. Pak akci zopakujte. |
| Bankovní server vrátil neúspěšnou HTTP odpověď | Chybné přístupové údaje, neaktivní služba | Ověřte přístupové údaje, aktivaci služby u banky a dostupnost banky. |
| „Zkontroluj Fio API token…“ | Token vypršel nebo nemá oprávnění | Vytvořte token v bance znovu a vyměňte ho. |
| Zkontrolujte Client ID, certifikát PKCS#12 a heslo | Chybný certifikát nebo heslo (největší velikost 24 kB) | Zadejte údaje znovu. |
| Server potřebuje PHP cURL s podporou klientského certifikátu | Chybí rozšíření na serveru | Správce doplní PHP cURL s OpenSSL. |
| Správce musí zkontrolovat šifrovací klíč | Chybí nebo se změnil šifrovací klíč | Správce nastaví `MYINVOICE_SECRET_KEY` a zkontroluje klíč, kterým byl token uložen. |
| Banka omezila četnost požadavků, nebo na účtu probíhá jiná operace | Limit banky nebo souběžné načítání | Počkejte alespoň 30 sekund a akci zopakujte. |
| „Zvol kratší období s oběma daty, nejvýše 31 dní“ | Příliš dlouhý interval nebo konec v budoucnosti | Zvolte kratší období. |
| Načítání nabízí potvrdit shody pohybů | Nejednoznačné dvojice s dřívějším importem | Porovnejte datum, částku, popisy a platební údaje a potvrďte jen shodné platby (viz [§ 30.11.4](#30114-prime-napojeni-spolecna-pravidla)). |
| Příkaz má datum v minulosti | Datum splatnosti se při přenosu neposouvá | Připravte nový příkaz s aktuálním datem. |
| Odeslání příkazu je zablokované | Výsledek odeslání už existuje, nebo není aktivní ověřené napojení | Ověřte stav v internetovém bankovnictví. Napojení nastavte v Bankovních účtech. |
| „Přímo do banky lze odeslat jen tuzemské platby v CZK“ | Příkaz obsahuje platbu se zahraničním IBAN nebo v cizí měně | Takové platby exportujte a zadejte v bankovnictví; přímo do banky pošlete jen tuzemský CZK příkaz. |
| „Souhlas České spořitelny nezahrnuje odesílání plateb“ | Připojení vzniklo jen pro čtení pohybů | V napojení ČS udělte souhlas znovu se zapnutou volbou **Povolit odesílání platebních příkazů** (viz [§ 30.11.5.2](#301152-ceska-sporitelna-0800)). |
| Příkaz je ve stavu **Odesílání do banky bylo přerušeno** | Spojení nebo server se přerušil během zakládání plateb v ČS | Klikněte na **Pokračovat v odeslání**. Dokončí se jen položky, které banka ještě nezaložila (viz [§ 30.11.6](#30116-odeslani-prikazu-do-banky-pravidla)). |
| E-mail skončí ve stavu `security_rejected` | Chybí hlavička `Authentication-Results` nebo nesedí **Důvěryhodný authserv-id** | Zkontrolujte authserv-id přijímacího serveru (viz [§ 30.11.9](#30119-overeni-autenticity-e-mailu-dkimdmarc)). |
| Avízo se nezpracuje | Odesílatel provideru není ve whitelistu, nebo mapování není nastavené | Vyplňte **Odesílatele**, nastavte mapování a otestujte parser. |
| Regex provider nezpracuje nic | Prázdný odesílatel | Vyplňte pole **Odesílatel** (viz [§ 30.11.12](#301112-parser-provideri)). |
| Výpis z přílohy skončí jako **Výpis k cizímu účtu** | Číslo účtu nesedí na žádný účet firmy | Doplňte účet v záložce **Měny a účty**, výpis se při dalším scanu doimportuje. |

## 30.11 Podrobnosti a pravidla

### 30.11.1 Stavy na účtech

Záložka **Stavy na účtech** zobrazuje každý bankovní účet samostatně podle čísla účtu, kódu banky a měny. Aktuální stav vychází z posledního oficiálního GPC nebo PDF výpisu, novějšího API výpisu s dostupným zůstatkem nebo e-mailového avíza s disponibilním zůstatkem. U bankovního API se použije také zůstatek vypočtený z předchozího bankovního výpisu a navazujících pohybů. Datum odpovídá použitému výpisu a údaj je označen **z API**. Stejný zůstatek se promítá do měsíčního vývoje i přepočtu do CZK. Neověřitelný výpočet nenahrazuje poslední známý stav; při shodném datu má GPC nebo PDF přednost.

Pod tabulkou je pro každý účet samostatný graf měsíčních konečných zůstatků v jeho vlastní měně. Graf **Celkový vývoj v CZK** zobrazuje jednotlivé účty i řadu **Celkem**. Cizoměnové účty se pro tento graf přepočítávají kurzem ČNB ke konci příslušného měsíce.

Pokud mají dva účty stejné číslo před lomítkem, rozlišují se kódem banky. Starý výpis bez uloženého kódu banky se při více možných bankách do zůstatku nezapočte, protože jej nelze bezpečně přiřadit.

### 30.11.2 Kontace účtů: analytika 221 (jen podvojné účetnictví)

Záložka **Kontace účtů** drží účetní pohled na tytéž účty. **Každý bankovní účet má vlastní analytiku syntetického účtu 221**: 221.100, 221.200, 221.300 … (tečkovaný zápis, viz [§ 66.8.4](66_Ucetni_osnova.md#6684-teckovany-zapis-analytik)). Číslo se přiděluje **automaticky** (první volné, které v [účtovém rozvrhu](66_Ucetni_osnova.md) nekoliduje s už existujícím účtem) a analytika se zároveň založí v rozvrhu pod 221.

Proč to tak je:

- **zůstatek analytiky sedí na výpis** konkrétního účtu - na ploché 221 leží několik reálných účtů najednou a zůstatek pak neodpovídá ničemu,
- **inventarizace k rozvahovému dni** (§ 29-30 zákona o účetnictví) se dá doložit výpisem daného účtu,
- **cizoměnové účty se přeceňují automaticky** - jednoměnová analytika už nemíchá měny, takže ji [uzávěrkové přecenění](72_Uzaverka.md) nabídne samo,
- **převod mezi vlastními účty** je v deníku vidět (obě nohy jsou různé účty).

V tabulce u každého účtu nastavíte:

| Pole | Význam |
|---|---|
| **Název** | Vlastní pojmenování účtu (použije se i jako název analytiky v rozvrhu) |
| **Druh** | Běžný účet / spořicí účet / termínovaný vklad |
| **Analytika** | Číslo za tečkou - vedle se hned ukáže výsledný účet (např. `221.200`) |
| **Dokladová řada** | Řada, pod kterou se bankovní zápisy účtu číslují v deníku (např. `BCR`) |
| **Výchozí dimenze** | Jen se zapnutými dimenzemi. Hodnoty, které zaúčtování doplní řádku banky a u pohybu bez dokladu i protiúčtu, když je řádek nemá z pohybu, hrazeného dokladu ani pravidla dimenzí |
| **Aktivní** | Neaktivní účet se do kontací nenabízí, ale své číslo si drží |

Číslo můžete **přepsat**, typicky když už některý účet v rozvrhu vedete pod konkrétní analytikou a chcete na ni bankovní účet **namapovat** (například termínovaný vklad na 221.100). Analytiku, kterou už používá jiný účet, systém odmítne, a jednou přidělenou analytiku **nelze zrušit**, jde ji jen změnit na jiné číslo. Analytika, na které už leží účetní zápisy, se sama nikdy nepřidělí, aby nový účet nezdědil cizí zůstatek.

> [!WARNING]
> Zápisy zaúčtované dřív, než účet analytiku dostal, zůstávají na syntetice 221. Jejich přesun je **účetní reklasifikace k datu**: účtuje se ručně jako interní doklad (`221.xxx` / 221) v **otevřeném** období. Do uzavřených a schválených let se nezasahuje a rozvahový řádek „Peněžní prostředky na účtech“ se rozpadem uvnitř 221 stejně nemění.

### 30.11.3 Dokladová řada bankovních zápisů

Bankovní zápis má v deníku, hlavní knize i opisu účtu jako **číslo dokladu** dokladovou řadu účtu a pořadové číslo měsíčního výpisu: `BCR-08` je srpnový výpis účtu s řadou BCR. Za rok má každý účet dvanáct čísel, rok určuje účetní období. Číslo se odvozuje z měsíce data zaúčtování pohybu, nikoli z konkrétního výpisu, takže je stejné, ať pohyb přišel z denního načtení přes přímé napojení, z měsíčního výpisu, nebo po smazání a novém načtení výpisu. Storno nese číslo stornovaného zápisu s předponou `STORNO`. Stejné číslo jako zápis platby dostane i vypořádání platby kartou s dokladem, protože vychází ze stejného výpisu. Bankovní zápisy převzaté z jiného účetního programu si nechávají číslo dokladu z původního programu.

Výchozí řadu dostane každý účet automaticky podle druhu a měny:

| Účet | Řada |
|---|---|
| Běžný účet v Kč | `BCR` |
| Běžný účet v cizí měně | `BC` + první písmeno měny (EUR → `BCE`) |
| Spořicí účet | `BCS` |
| Termínovaný vklad | `BCT` |
| Kreditní karta | `BCK` |

Má-li firma víc účtů se stejnou výchozí řadou, další dostanou pořadové číslo (`BCR2`, `BCR3` …). Řadu můžete přepsat na libovolnou kombinaci písmen A-Z a číslic (nejvýše 10 znaků), jedna řada patří vždy jen jednomu účtu.

Po uložení nové řady se **přečíslují bankovní zápisy účtu v otevřených obdobích** a aplikace ukáže jejich počet. Uzavřená a schválená období si ponechají čísla, se kterými byla uzavřena. Původní identifikátor pohybu z banky se neztrácí: deník ho ukazuje drobně pod číslem dokladu a pole **Číslo dokladu** i fulltext podle něj dál vyhledávají.

Stejné přečíslování jde spustit i z příkazové řádky, například po převzetí dat: `php api/bin/bank-document-series-backfill.php` vypíše, co by se změnilo, s `--apply` změny zapíše (volitelně `--supplier=<id>` a `--from-date=RRRR-MM-DD`). Po aktualizaci aplikace ho spouští automaticky i `php api/bin/migrate.php`.

### 30.11.4 Přímé napojení: společná pravidla

Pohyby ukládané přes bankovní API se zobrazují v jednom měsíčním výpisu pro danou firmu, číslo účtu, kód banky a měnu. Opakované načtení doplní stejný měsíc; překrývající se pohyby se nezapočítají podruhé. Pohyby z odpovědi přesahující více měsíců se rozdělí podle data zaúčtování. Prázdné načtení nezakládá další výpis téhož měsíce. Původní odpovědi banky zůstávají uložené jako podklady a původní odkazy na pohyby zůstávají platné. Měsíční přehled se průběžně doplňuje a nelze jej samostatně smazat. Úplný GPC nahraný pro tentýž účet a měsíc jej nahradí jako hlavní výpis se zachováním odkazu, párování a zaúčtování. Nové pohyby se doplní. Pokud GPC některé evidované pohyby neobsahuje, zůstanou v měsíčním přehledu; neúplný dokument je uložený jako podklad.

Na záložce **Měny a účty** je pod seznamem účtů sekce **Přímé napojení na banku** (shrnutí možností je v [§ 29.13.20 Přímé napojení na banku](29_Banka.md#291320-prime-napojeni-na-banku-api)). U názvů bank se nezobrazuje označení dostupnosti; seznam účtů obsahuje pouze účty podporované konektorem a přehled bank i celý box zůstávají viditelné i bez podporovaných účtů. Každý měnový účet má vlastní nastavení a přístupové údaje.

Výsledek načítání ukáže počet nových, spárovaných a přeskočených duplicitních pohybů a odkaz na výpis. Pohyby vstupují do stejného párování a účtování jako ručně nahrané výpisy, včetně převzetí vazeb z odpovídajících e-mailových avíz. Překrývající se období můžete načíst znovu.

Měsíční GPC při jednoznačné shodě použije již načtený pohyb z API. Zachová jeho ID, párování faktur, mzdové vazby i účetní zápisy a připojí k němu další zdrojový výpis. Pohyb je vidět také v detailu GPC, v účetní evidenci však existuje pouze jednou. Původní API údaje se nepřepisují méně podrobným GPC. Stejná ochrana platí i při následném načtení API po GPC. Dosud nespárované pohyby se znovu zkusí spárovat.

Shoda vyžaduje stejnou firmu, vlastní účet, banku, měnu, den a částku se znaménkem. Kontrolují se dostupné symboly a protiúčet. Automatické spojení rozpozná společnou bankovní referenci, shodný protiúčet s neprázdným variabilním symbolem nebo shodný dostatečně podrobný popis platby. U popisu se ignorují mezery a interpunkce; rozpozná se také zpráva doplněná názvem před oddělovačem. Každá platba musí mít jediný protějšek. Tyto shody automaticky zpracuje i cron a uloží jejich vazbu pro další načítání bez zásahu uživatele. Samotná shoda částky a dne nestačí, protože může jít o další skutečnou platbu.

Nahrané GPC pozná pohyb sám i bez reference a variabilního symbolu, pokud je v GPC i v načtených pohybech jediný pohyb téhož dne a částky se stejným protiúčtem. Při nedostatku dalších údajů načítání nabídne jednoznačné dvojice ke kontrole (**Potvrzení shod bankovních pohybů**, tlačítko **Potvrdit shody (počet) a načíst znovu**). Porovnejte datum, částku, popisy a dostupné platební údaje s původním výpisem. Potvrďte je pouze tehdy, když jde o stejné platby. Potvrzení připojí nový výpis k existujícím pohybům a další překrývající se načítání už tyto vazby pozná. Při zrušení se nový výpis neuloží. Automatické načítání samo slabé shody nepotvrzuje; vyřešte je ručním načtením se stejným rozsahem nebo s prázdným datem **Od data**. Pokud nelze odlišit několik stejných plateb, import se zastaví bez možnosti hromadného potvrzení a pohyby je potřeba jednotlivě prověřit. Již zaúčtované pohyby se tím nemění. Historické duplicity vytvořené staršími importy se automaticky nemažou.

Selhání načítání aktivního účtu se zobrazí také v přehledu **Akce pro tebe** uživateli s oprávněním spravovat bankovní účty. Upozornění rozliší nejednoznačné shody od ostatních chyb a otevře nastavení konkrétního účtu. Po úspěšném načtení samo zmizí.

Seznam i detail výpisu ukazují také připojené pohyby z jiného importu, včetně stavu párování a zaúčtování. Sdílený pohyb je v účetních součtech stále jen jednou.

Vypnutím napojení pozastavíte jeho používání. **Odpojit** odstraní uložený token; načtené pohyby a historie odeslaných příkazů zůstanou zachované. Správa napojení a ruční načítání vyžadují právo zápisu k bankovním účtům.

**Šifrování.** Token se ukládá šifrovaně a nelze jej zpětně zobrazit. Správce instalace musí mít nastavený samostatný šifrovací klíč serveru (`app.secret_encryption_key` v konfiguraci nebo proměnná prostředí `MYINVOICE_SECRET_KEY`, 32 náhodných bajtů v base64). Klíč bezpečně zálohujte, bez něj uložené tokeny nelze přečíst. Při změně nastavení nechte token prázdný, pokud jej chcete zachovat; nový token původní nahradí. Po vypršení platnosti vytvořte token v bance znovu a zde jej vyměňte.

### 30.11.5 Podporované banky a jejich požadavky

Načítání pohybů podporuje Fio ČR (kód **2010**) i Fio SR (kód **8330**) přes stejné API.

#### 30.11.5.1 ČSOB (0300)

1. **Stáhněte nástroj ČSOB Business Connector pro tvorbu certifikátu do účetního programu.** Najdete ho v části **Dokumenty a software ke stažení** na [stránce ČSOB Business Connector](https://www.csob.cz/firmy/prehled-on-line-kanalu-a-aplikaci/business-connector). V nástroji vytvořte žádost, nahrajte ji do ČSOB CEB a vydaný certifikát spárujte a vyexportujte s privátním klíčem. Podrobný postup uvádí [návod ČSOB k Business Connectoru](https://www.csob.cz/firmy/jaknato/business-connector).
2. **Povolte služby v ČSOB CEB.** V **Nastavení → Business Connector** ověřte, že je komunikační certifikát zaregistrovaný, a v části **Účty** povolte stahování výpisů a avíz pro konkrétní účet na dané smlouvě. V **Účty → Výpisy a avíza → Nastavení** zapněte vytváření denních výpisů **GPC** a průběžných avíz **BBF**. Pokud chcete z MyÚčta posílat platební příkazy, povolte v nastavení Business Connectoru také odesílání platebních dávek pro daný účet.
3. **Připojte účet v MyÚčtu.** Vyplňte **Číslo smlouvy ČSOB CEB**, vyberte certifikát `.p12` nebo `.pfx` a zadejte jeho heslo, pokud je jím chráněný. Účet musí mít zapnuté **Aktivní účet**.

Ověření kontroluje certifikát a přístup ke smlouvě. Připojit lze i nový účet bez výpisů. Oprávnění ke konkrétnímu účtu nastavujete v CEB. MyÚčto ověřuje číslo účtu a měnu při importu každého výpisu nebo avíza. Prázdný seznam nevytváří žádný umělý výpis.

Datum při načítání určuje vytvoření souboru v bance. Oba formáty načítá tlačítko **Načíst výpisy a avíza** i pravidelná synchronizace. Avíza doplňují pohyby a průběžný zůstatek, denní výpis je následně potvrdí. Předané platební příkazy je nutné zkontrolovat a autorizovat v bankovnictví.

Business Connector zpřístupní jen soubory vytvořené po aktivaci služby, starší pohyby nahrajte jednorázově ručně jako výpisy GPC z CEB. Denní výpis vzniká obvykle následující ráno a jen za den, kdy byl na účtu pohyb.

Napojení u účtu hlásí dvě upozornění, která synchronizaci nezastaví a napravují se nastavením v CEB:

- **Soubory v nepodporovaném formátu.** Banka pro smlouvu vytváří výpisy nebo avíza v jiném formátu než GPC a BBF (například MT940 nebo PDF) a pro účet nepřišlo nic čitelného. Upozornění uvádí nalezené formáty. Soubor jiného formátu může patřit i jinému účtu smlouvy, proto jde jen o upozornění. Pokud se pohyby účtu nenačítají, nastavte v CEB výpisy ve formátu GPC a avíza ve formátu BBF.
- **Žádný soubor od připojení.** Od připojení uplynulo aspoň pět pracovních dní a banka pro účet nevytvořila žádný výpis ani avízo. Pokud na účtu byly pohyby, zkontrolujte v CEB formáty i oprávnění certifikátu k účtu. Jakmile banka první soubor dodá, upozornění zmizí.

Štítek napojení v přehledu bankovních účtů je při upozornění žlutý.

Při neočekávaném formátu odpovědi ČSOB zkuste znovu načíst výpisy a avíza. Pokud se chyba opakuje, předejte správci čas pokusu.

#### 30.11.5.2 Česká spořitelna (0800)

Česká spořitelna používá Premium Accounts API v3 pro pohyby a Premium Payments API v1 pro odesílání platebních příkazů. Na [Erste Developer Portal](https://developers.erstegroup.com) vytvořte aplikaci, přidejte Premium Accounts API, pro odesílání příkazů také Premium Payments API, a OAuth2 Authorization Code. V jejím nastavení zaregistrujte přesnou návratovou adresu z formuláře MyÚčta (**Návratová adresa pro registraci aplikace**). Produkční přístup musí být schválený a služba aktivovaná u banky. Zadejte produkční **WEB-API-key**, **OAuth Client ID** a **OAuth Client Secret** a pokračujte do banky k udělení souhlasu (**Udělit nebo obnovit souhlas v bance**). MyÚčto připojí účet se shodným číslem a měnou. Banka si při každém připojení vyžádá nové přihlášení. Máte-li v George Business víc pracovních prostorů (firem), vyberte prostor firmy, jejíž účet právě připojujete. Souhlas udělený za jinou firmu MyÚčto odmítne a u účtu vysvětlí proč. Přístupové údaje jsou šifrované, přístup se automaticky obnovuje refresh tokenem. Po vypršení nebo odvolání souhlasu připojení zopakujte. Správce má vypnout logování citlivých parametrů návratu z banky; samotné upozornění připojení neblokuje.

**Klíče provozovatele.** Má-li správce instalace u ČS registrovanou vlastní aplikaci, může její klíče nastavit pro celou instalaci v `bank_connectors.csas.platform` (`api_key`, `client_id`, `client_secret` a `redirect_uri`). Formulář pak klíče ani návratovou adresu nezobrazuje, firma jen zvolí, zda povolit odesílání příkazů, a udělí souhlas v George Business. Klíče se nikde v aplikaci nezobrazují. Banka vrací přihlášení na společnou adresu provozovatele, například `https://myucto.cz/oauth/csas/callback`. Ta podle adresy instance uvedené v parametru `state` předá návrat zpět do MyÚčta, a to jen instancím ze svého seznamu povolených adres. Neúplná konfigurace klíčů je chyba, aplikace se nevrací k zadávání vlastních klíčů. Účty připojené dříve vlastními klíči firmy fungují dál beze změny.

**Hosting MyÚčto.cz a spravované instalace.** Na instalaci, kterou provozujeme (`*.myucto.online` a velké instalace, které spravujeme), je Česká spořitelna připravená bez jakéhokoli nastavení. Firma klíče nezadává, jen udělí souhlas v George Business. Výměnu a obnovu přístupu zajišťuje server MyÚčto.cz, pohyby i příkazy si instalace s bankou vyměňuje přímo. Vlastní instalace (Docker, vlastní server) tuto službu nemá a používá klíče firmy nebo klíče provozovatele.

**Účty více firem jedním souhlasem.** Spravujete-li v George Business účty několika firem a banka v souhlasu jedné firmy vrací i účty ostatních firem z této instalace, MyÚčto je napojí přes tento souhlas samo. Firma, jejíž souhlas účet napojil jako první, se pro něj stává nosnou. Ostatní firmy tak nic nepřipojují a pohyby se jim načítají automaticky do jejich vlastních bankovních výpisů. Banka se volá jedním tokenem: přístup se obnovuje jednou a seznam účtů se načítá jednou za běh. Převzaté napojení má stejný rozsah jako souhlas nosné firmy. Zahrnuje-li souhlas odesílání plateb a banka účet pro platby označí, odesílá firma z účtu platební příkazy stejně jako s vlastním souhlasem. Podepisuje je v George ten, kdo souhlas udělil. Připojí-li firma účet vlastním souhlasem, ten převzaté napojení jejích účtů nahradí. Účet, který má firma připojený vlastním souhlasem nebo který uživatel odpojil, se nepřebírá. Odpojí-li nosná firma svůj účet, převzaté účty se přestanou načítat, dokud je nepokryje jiný připojený souhlas nebo dokud je firma nepřipojí sama. Propojení probíhá při připojení účtu a v pravidelném běhu bankovních spojení. Hned ho lze spustit příkazem `php api/bin/bank-link-sibling-accounts.php --apply` (bez `--apply` jen vypíše, co by propojil). Správce instalace může sdílení vypnout volbou `bank_connectors.csas.shared_consent` na `false`, nebo ho omezit na souhlas jedné firmy: `'shared_consent' => ['supplier_id' => ID firmy]`.

Pro testování nastavte v `cfg.php` volbu `bank_connectors.csas.sandbox` na `true`:

```php
'bank_connectors' => [
    'csas' => ['sandbox' => true],
],
```

Výchozí hodnota je `false` (produkce). Přepínač společně mění adresy Accounts API, Payments API, OAuth přihlášení a obnovování tokenů. Sandbox je v nastavení účtu výrazně označený (**Sandbox České spořitelny: testovací data**) a vyžaduje sandboxový WEB-API-key, Client ID a Client Secret. V registraci aplikace připojte Accounts API v3 (a pro příkazy Payments API v1) a nastavte scope `siblings.accounts` (a `siblings.payments`). Sandbox vrací i u plateb statická data a jeho stránka podpisu se do aplikace nevrací. Použijte uvedenou callback adresu a samostatnou testovací firmu s číslem účtu ze sandboxu. Sandbox vrací statická data, ne pohyby vašeho skutečného účtu. Po změně prostředí připojte účet znovu: uložený token z jiného prostředí se nikdy neodešle do banky. Starší uložené přístupy bez označení prostředí se považují za produkční.

**Další účty firmy ze stejného souhlasu.** Souhlas v George pokrývá všechny účty, které v něm povolíte, nejen ten, ze kterého připojení zahájíte. Po připojení proto MyÚčto propojí i další aktivní účty firmy s kódem banky 0800, které banka v souhlasu vrací se shodným číslem účtu a měnou (typicky EUR účet vedle CZK). Účet, který má vlastní připojení jiným souhlasem, zůstává beze změny. Při opětovném udělení souhlasu se převezmou i účty, které patřily k předchozímu souhlasu. Každý účet má v MyÚčtu vlastní napojení a lze ho samostatně pozastavit nebo odpojit. Obnovu přístupu sdílí všechny účty souhlasu a seznam účtů se při automatickém načítání stahuje jednou za souhlas, aby se zbytečně nezvyšoval počet volání API banky. Chybí-li účet v souhlasu, přidejte ho v George a souhlas udělte znovu. Účty připojené dříve propojí správce serveru příkazem `php api/bin/bank-link-sibling-accounts.php` (bez `--apply` jen vypíše, co by propojil).

Pokud byl účet dříve doplňován ručně nahranými výpisy (GPC), první automatické načtení se může zastavit s výzvou k potvrzení shod: banka tytéž pohyby v API popisuje jinak a aplikace je bez potvrzení nespojí. Klikněte u účtu na **Načíst pohyby** a shody potvrďte. Po zapnutí napojení už výpisy tohoto účtu ručně nenahrávejte.

Konektor načítá zaúčtované pohyby (`BOOK`) jako `bank_api` do společné evidence výpisů a automatického načítání. Informační položky (`INFO`) se neúčtují. Prázdný účet lze připojit. Identita účtu se ověřuje podle IBANu, nikoli podle proměnlivého systémového ID. Načítání má bezpečnostní limit 10 000 pohybů; při jeho překročení zvolte kratší interval. Zůstatek se z pohybů neodhaduje. Notifikace a originální soubory výpisů tento konektor nepodporuje.

**Odesílání platebních příkazů.** Souhlas v bance se žádá i pro zakládání plateb (`siblings.payments`), jen když zapnete volbu **Povolit odesílání platebních příkazů**. Volba je ve výchozím stavu vypnutá a připojení pak slouží jen ke čtení. Napojení ukazuje, zda je odesílání pro účet povolené. Připojení, které vzniklo jen pro čtení, pohyby načítá dál. Chcete-li z něj odesílat příkazy, zvolte **Udělit nebo obnovit souhlas v bance** se zapnutou volbou odesílání; nový souhlas jen nahradí uložený přístup a čtení výpisů nepřeruší. Banka musí účet označit jako vhodný pro platby přes Premium API a váš uživatel potřebuje dispoziční právo k zadávání plateb (George: **Platby**, George Business: **Zadávat platební příkazy**). U dávky v George se spolupodpisem je potřeba právo podepisovat hromadné platby. Banka účtuje za každý účet připojený k Premium API poplatek podle svého ceníku.

Odesílat lze jen tuzemské platby v CZK na český účet, nejvýše 400 položek v jednom příkazu. Banka příkaz jen připraví k podpisu. Podepíšete ho tlačítkem **Podepsat v George**, které vás přesměruje do banky a po podpisu zpět do MyÚčta. V George (i George Business) se platby založené přes API objeví až po zahájení podpisu tímto tlačítkem. Bez podpisu se žádná platba neprovede a nepodepsaný příkaz po 30 dnech propadne. Pravidla odeslání a stavy jsou v [§ 30.11.6](#30116-odeslani-prikazu-do-banky-pravidla).

#### 30.11.5.3 Raiffeisenbank (5500)

Raiffeisenbank používá Premium API. Nejdříve kontaktujte bankéře, který ověří dostupnost pro daný účet a nastaví službu i oprávnění **import hromadných plateb a stažení výpisů**. Služba může být zpoplatněna. Viz [postup RB](https://www.rb.cz/podnikatele/ucty-a-platebni-styk/prime-bankovnictvi/premium-api) a [návod k certifikátu](https://www.rb.cz/attachments/podnikatele/vytvoreni-certifikatu-premium-api-rbcz.pdf). Pokud generování certifikátu v bankovnictví chybí, ověřte aktivaci a oprávnění s bankéřem. V nastavení internetového bankovnictví vytvořte certifikát pro Premium API, povolte přístup k účtu a stáhněte soubor `.p12`. V napojení nahrajte certifikát a zadejte jeho heslo. Aplikaci u RB registrovat nemusíte: MyÚčto volá Premium API jako svou vlastní aplikaci a k vašim účtům se dostane jen s vaším certifikátem. Pole **Vlastní Client ID aplikace** vyplňte, jen pokud chcete volat přes aplikaci, kterou jste si zaregistrovali sami na [developers.rb.cz](https://developers.rb.cz/premium/documentation/01rbczpremiumapi). Její název musí být bez diakritiky, jinak RB odmítá platební dávky. Ověření kontroluje číslo účtu včetně předčíslí a aktivní měnovou složku. Certifikát i heslo se ukládají šifrovaně; soukromý klíč se při komunikaci předává pouze v paměti.

RB poskytuje pohyby nejvýše 90 dní zpětně. Aplikace načte všechny stránky požadovaného období; původní odpověď lze stáhnout jako JSON (**Stáhnout původní API data (JSON)**). Tento přehled pohybů neobsahuje konečný zůstatek výpisu. Certifikát je potřeba pravidelně odblokovat v bankovnictví. Při zachování přístupu nechte všechna pole prázdná; při výměně zadejte znovu všechny přístupové údaje.

#### 30.11.5.4 KB Business (KB+, 0100)

KB Business napojuje bankovní produkt **Extra služba API Business**. KB+ je název bankovnictví, nikoli API služby. Nezaměňujte jej se starším **KB Business API** pro MojeBanku / MojeBanku Business.

Pro podnikatelský či firemní účet KB požaduje placený bankovní tarif **Standard Business, Komfort Business nebo Exclusive Business** a zvlášť sjednanou Extra službu API Business. Samotné KB+ nebo Start Business nestačí. KB ve svém FAQ uvádí také možnost pro nepodnikající osoby s aktivní službou Premium; konkrétní dostupnost ověřte u banky.

Bankovní tarif Business není totéž co varianta API Business **Basic / Plus / Pro**. Sjednanou variantu nastavte v napojení KB+ v přepínači **Varianta Extra služby API Business**; u připojeného účtu se volba uloží hned a banku to nekontaktuje.

- **Basic** je zdarma a poskytuje jen výpisy z účtu. MyÚčto je stahuje službou **STATDA** ve formátu **KM** (GPC) za předchozí obchodní dny, nejdéle do včerejška. KB povoluje nejvýše 50 stažení měsíčně, automatické načítání proto běží jednou denně. Odesílání příkazů není dostupné. Varianta potřebuje registraci i souhlas s oprávněním `statda`. Po přepnutí z Plus sekce napojení ukáže, zda stačí **Zahájit nové ověření v KB+**, nebo je třeba **Zadat klíče znovu** a zaregistrovat aplikaci pro výpisy.
- **Plus** čte pohyby službou **ADAA** včetně dnešních, automaticky nejvýše jednou za 61 minut, a umožňuje odesílat hromadné příkazy. Zvolte ji i při variantě **Pro** (KB u ní povoluje interval 10 minut, aplikace drží odstup jako u Plus).

U čtení se do limitů započítávají datové stránky. Cena a rozsah podléhají aktuálním podmínkám banky. Když KB přístup k účtu odmítne, zkontrolujte nejdřív zvolenou variantu a souhlas v KB+.

Nejprve v KB+ vyberte variantu API služby a uzavřete smlouvu, potom pokračujte v MyÚčtu. Již udělené souhlasy spravujete přes **Nastavení → Nastavení služeb → Přístupy k účtům → Přístupy třetích stran**. Chybějící volbu či oprávnění řešte s KB na `kbplus@kb.cz`. [Podmínky a varianty](https://www.kb.cz/cs/kbapi/extra-sluzba-api-business), [FAQ a správa souhlasů](https://www.kb.cz/cs/kbapi/caste-dotazy-rozcestnik/caste-dotazy-extra-sluzba-api-business), [limity ADAA](https://www.kb.cz/cs/kbapi/extra-sluzba-api-business/primy-pristup-k-uctu-v-kb).

U varianty Plus konektor čte pohyby přes **ADAA** a příkazy odesílá přes **BATCHDA**. U varianty Basic stahuje výpisy ve formátu KM přes **STATDA** a čísla účtů z vnitřního formátu KB převádí na běžný tvar. Notifikace **NOTDA** zde nejsou implementované. Registrace aplikace a následné udělení přístupu k účtu probíhá přes OAuth. Technické klíče nenahrazují smlouvu o API službě ani souhlas majitele účtu. Před prvním připojením správce na developer portálu KB připraví API klíče pro služby **Client Registration**, **OAuth** a **ADAA** (účty a pohyby). U varianty Basic předplaťte navíc **Statements Direct API (STATDA)**; samostatný klíč se pro výpisy nezadává, autorizuje je přístupový token se scope `statda`. Platební dávky (**BATCHDA**) samostatný API klíč nepotřebují, autorizuje je přístupový token se scope `bpisp`. Chcete-li odesílat příkazy, zaškrtněte při připojení **Chci i hromadné platby**; bez toho připojení slouží jen k načítání pohybů a odeslání příkazu aplikace odmítne dřív, než cokoli předá bance. Hromadné platby jde doplnit později přes **Zadat klíče znovu** (rozšíří registraci o `bpisp`) nebo, má-li registrace `bpisp` už povolený, přes **Zahájit nové ověření v KB+**. Podrobně v [§ 29.13.20 Přímé napojení na banku](29_Banka.md#291320-prime-napojeni-na-banku-api). Potřebujete také kvalifikovaný certifikát v souboru `.p12` nebo `.pfx` včetně soukromého klíče a jeho heslo, pokud je chráněný. Samotné číslo účtu nebo jeden API klíč k připojení nestačí.

Správce musí předem nastavit veřejnou HTTPS adresu aplikace (`app.url`), serverový šifrovací klíč a platný kontaktní e-mail (`smtp.from_email`, nejvýše 43 znaků). Pro oba návratové endpointy KB musí zajistit, že webový server, reverzní proxy ani aplikační logy neukládají parametry URL obsahující registrační nebo autorizační údaje:

- `/api/settings/bank-connections/kb-plus/registration/callback`
- `/api/settings/bank-connections/kb-plus/oauth/callback`

Aplikace na riziko logování upozorňuje, ale připojení kvůli němu neblokuje. Žádný potvrzovací příznak pro logování není vyžadován. Upozornění samo nastavení logů nemění; doporučujeme citlivé parametry nelogovat nebo anonymizovat.

U účtu otevřete napojení KB+, vyplňte požadované údaje a zvolte **Pokračovat do KB+**. Na stránkách banky dokončete registraci a udělte souhlas s přístupem ke správnému účtu. Bankovní návrat zpracuje server a vrátí vás do záložky **Měny a účty**; žádné kódy ani návratové URL ručně nekopírujte. Připojení je dokončené až po ověření účtu a měny bankou. Pokud už má firma aplikaci zaregistrovanou, znovu nezadáváte API klíče ani certifikát a pokračujete rovnou udělením přístupu k dalšímu účtu. Při přerušení použijte **Obnovit stav připojení**. Nové ověření zneplatní předchozí nedokončený odkaz; vypršelý postup je nutné zahájit znovu.

**Všechny účty z jednoho souhlasu.** Souhlas v KB+ platí pro všechny účty, které v něm povolíte. Po připojení prvního účtu MyÚčto napojí i ostatní aktivní účty KB se stejným číslem a měnou, které souhlas pokrývá: další účty firmy a účty dalších firem, ve kterých smí uživatel, který souhlas udělil, spravovat bankovní účty. Firma se 40 účty tak potřebuje jednu registraci a jeden souhlas. Účet připojený vlastním souhlasem i účet, který jste odpojili, zůstávají beze změny. Obnovu přístupu sdílí všechny takto napojené účty.

**Hosting MyÚčto.cz a spravované instalace.** Na instalaci, kterou provozujeme (`*.myucto.online` a velké instalace, které spravujeme), je KB+ připravená bez klíčů a certifikátu. MyÚčto se u KB registruje jako svá vlastní aplikace, vy jen zvolíte variantu, případně hromadné platby, v KB+ schválíte registraci a udělíte souhlas. Certifikát a registrační klíč aplikace zůstávají na serveru MyÚčto.cz, pohyby i příkazy si instalace s KB vyměňuje přímo.

Při hlášce **Registrační služba KB+ je dočasně nedostupná** se přihlášení do banky ještě neotevřelo. Zkuste připojení později tlačítkem **Pokračovat do KB+**. Pokud se chyba opakuje, pošlete správci přesný čas pokusu a adresu instalace. Správce spravované instalace může chybu u KB dohledat podle korelačního identifikátoru v logu služby.

#### 30.11.5.5 Banka CREDITAS (2250)

CREDITAS vyžaduje bezpečnostní klíč (**Bearer token**) pro konkrétní účet a jeho systémový identifikátor. Přístup pomocí ručně vygenerovaného klíče lze použít bez klientského certifikátu. Certifikát pro vzájemnou TLS autentizaci (**mTLS**) je volitelný, pokud jej banka vyžaduje pro konkrétní typ přístupu.

V internetovém bankovnictví vytvořte klíč s potřebnými oprávněními. V MyÚčtu zadejte jeho 64 písmen a číslic, **Account ID** z detailu účtu u aktivního API klíče a zvolte typ **Běžný účet** nebo **Spořicí účet**. Account ID je systémový identifikátor banky, nikoli číslo účtu ani IBAN. Pokud váš přístup vyžaduje certifikát, vyberte `.p12` nebo `.pfx` včetně soukromého klíče a případně zadejte heslo. Po volbě **Ověřit a uložit připojení** aplikace kontroluje shodu účtu a měny. Pro odesílání příkazů musí klíč navíc dovolovat zadávání plateb.

Uložené údaje zůstávají skryté. Pozastavení nebo opětovné zapnutí nevyžaduje jejich nové zadání. Při volbě **Změnit přístupové údaje** vyplňte znovu celou sadu přístupových údajů. Certifikát přiložte jen při použití mTLS; jeho vynechání při změně údajů přepne CREDITAS na přístup bez certifikátu. Certifikáty pro KB+ a CREDITAS lze vybrat do velikosti 24 KiB. Přístupové údaje se ukládají na serveru šifrovaně, nikoli do úložiště prohlížeče.

#### 30.11.5.6 MONETA Money Bank (0600)

MONETA se připojuje přes MONETA API jen tokenem, který si vytvoříte sami v Internet Bance. Registrace u banky ani certifikát nejsou potřeba.

1. V Internet Bance MONETA otevřete **Nastavení / Ostatní / Správa API tokenů / Vytvořit token** a token potvrďte ve Smart Bance. Při vytváření zapněte automatické prodlužování, jinak token po uplynutí platnosti přestane fungovat.
2. U účtu v MyÚčtu otevřete **Napojení banky**, zvolte **MONETA Money Bank**, vložte token a zvolte **Ověřit a uložit**.

Token platí pro všechny vaše účty u MONETY. Aplikace si podle IBANu nastaveného účtu najde odpovídající účet a z tokenu nikdy nečte jiný. Pro další účet (například EUR) stačí vložit stejný token. Načítají se jen zaúčtované pohyby, blokace karet se objeví až po zaúčtování. MONETA vydá pohyby nejvýše 2 roky zpět a starší období může vyžadovat dvoufázové ověření v Internet Bance. Odeslaný hromadný příkaz (nejvýše 200 plateb) najdete v Internet Bance v sekci **Zprávy a oznámení**, kde ho podepíšete. Bez podpisu se neprovede.

#### 30.11.5.7 Fio banka (2010, 8330)

1. Založte účet se správným číslem, kódem banky a měnou.
2. Ve Fio internetovém bankovnictví vytvořte API token pro tento konkrétní účet. Pro načítání pohybů stačí právo číst. Pro odesílání příkazů musí token umožňovat i import plateb. Token má omezenou platnost podle nastavení v bance.
3. U účtu otevřete **Napojení banky**, vložte token a zvolte **Ověřit a uložit**. Aplikace při ukládání ověří, že bankovní účet odpovídá připojení.
4. Klikněte na **Načíst pohyby**. Prázdné datum **Od data** automaticky navazuje na předchozí načítání; pole **Do data** je v tomto režimu vypnuté a nepoužívá se. Pro ruční načtení vyplňte obě data, nejvýše 31 dní včetně krajních dnů. Starší historii může být potřeba dočasně odemknout u tokenu v internetovém bankovnictví.

Pohyby se načítají ve formátu Fio XML. U zahraničních plateb tak má pohyb celý IBAN a název protiúčtu a v popisu je i zpráva pro příjemce, podle které se platba páruje na fakturu. Pohyb, který už v evidenci je (například z nahraného GPC), se znovu nezaloží ani nepřepíše.

### 30.11.6 Odeslání příkazu do banky: pravidla

Akce **Připravit příkaz pro banku** uloží příkaz a nabídne jej v sekci **Odeslání platebního příkazu do banky** pod přehledem faktur. Tento způsob přípravy faktury neoznačí jako zaplacené ani při zaškrtnuté volbě pro ruční označení úhrady. Vybrat lze i dříve uložený příkaz z historie.

Pro přímé odeslání musí existovat aktivní ověřené napojení stejného účtu plátce v CZK s podporou příkazů: Fio ČR (2010), ČSOB (0300), Raiffeisenbank (5500), Banka CREDITAS (2250), MONETA Money Bank (0600), KB+ (0100) nebo Česká spořitelna (0800). Přímé odesílání slovenských EUR příkazů zatím není implementované; přímé předání je určené pro tuzemské CZK příkazy. Příkaz s platbou na zahraniční IBAN nebo v cizí měně aplikace odmítne dřív, než cokoli předá bance. Příkaz, který už při vytvoření označil faktury jako zaplacené, se tímto způsobem znovu neposílá. Odeslání vyžaduje právo zápisu k bankovním účtům i platebním příkazům.

Po **Odeslat do banky** zkontrolujte potvrzení s účtem, počtem plateb a částkou. Přijetí bankou znamená pouze předání příkazu k autorizaci. Příkaz musíte dále zkontrolovat a potvrdit v internetovém bankovnictví. Skutečná úhrada se prokáže bankovním pohybem, samotné odeslání ji nepotvrzuje.

Aplikace ukládá výsledek odeslání a referenci banky. Pokud banka vrátí počty přijatých a odmítnutých položek, zobrazí se u výsledku také tyto počty. Částečné přijetí příkazu vyžaduje kontrolu v bance. **Načíst uložený stav** znovu načte tuto evidenci aplikace, ne stav autorizace nebo provedení v bance. Přijatý, odmítnutý i nejasný výsledek blokuje další odeslání stejného příkazu. Při výpadku spojení nebo nejasném výsledku nejdříve ověřte příkaz v internetovém bankovnictví, než vytvoříte jakoukoli další platbu.

Stav zahájeného importu znamená pouze převzetí dávky ke zpracování, nikoli dokončenou kontrolu jednotlivých příkazů, autorizaci nebo provedení platby. Výsledek importu i následnou autorizaci zkontrolujte v bankovnictví. Datum splatnosti se při přenosu automaticky neposouvá.

#### 30.11.6.1 Česká spořitelna: zakládání plateb, podpis a stav

Česká spořitelna nepřijímá soubor. Aplikace založí každou platbu příkazu zvlášť a pak je seskupí do jedné dávky k podpisu. Příkaz s jedinou platbou se do dávky neseskupuje a podepisuje se přímo tato platba. API banky nemá ochranu proti dvojímu odeslání, proto aplikace každou platbu zapíše do evidence dřív, než ji bance pošle, a k tomu uloží identifikátor, který banka vrátí. Částky se bance posílají přesně na haléře (číslo s nejvýše dvěma desetinnými místy).

| Stav u příkazu | Co znamená | Co udělat |
|---|---|---|
| Čeká na podpis | Banka příkaz přijala a připravila k podpisu | Klikněte na **Podepsat v George** a příkaz podepište. |
| Odmítnuto | Banka odmítla platbu nebo dávku; žádná platba se neprovede | Podle důvodu banky u příkazu a u jednotlivých plateb opravte příkaz a připravte nový. |
| Podepsáno | Dávka je podepsaná, banka platby zpracovává | Nic, stav se ověřuje automaticky. |
| Provedeno | Banka provedla všechny platby | Úhrady faktur potvrdí výpis. |
| Část plateb odmítnuta | Některé platby banka odmítla | Ověřte je v bankovnictví a nezaplacené doklady uhraďte novým příkazem. |
| Propadlo | Dávka nebyla včas podepsaná | Žádná platba se neprovedla, připravte nový příkaz. |
| Odesílání bylo přerušeno | Zakládání plateb se přerušilo (výpadek spojení, server) | Klikněte na **Pokračovat v odeslání**. |
| Výsledek není známý | U jedné platby nebo u dávky banka nepotvrdila výsledek | Ověřte v George, které platby čekají na podpis. Odeslání se samo neopakuje. |

- **Pokračování po přerušení** založí jen platby, které banka podle evidence ještě nemá, a dokončí dávku. Už založené platby se znovu neposílají. Pokračuje se jen přes stejné napojení a jen u nezměněného příkazu. Když pokračování narazí na přechodnou překážku (na účtu právě běží načítání výpisů, bezpečnostní odstup mezi požadavky), aplikace ji ohlásí a odeslání zůstane připravené k dalšímu pokusu.
- **Shodné platby** (stejný účet příjemce, částka i symboly) aplikace odmítne dřív, než cokoli založí, a vypíše čísla řádků. Banka by takovou dávku odmítla až po založení plateb. Sloučte je do jedné platby, nebo je odlište například specifickým symbolem.
- **Odmítnutí bankou.** Když banka některou platbu odmítne, aplikace pošle i zbývající platby, aby u každé ukázala odpověď banky, ale dávku k podpisu nezaloží. U příkazu se zobrazí důvod banky (text hlášky, kód chyby a pole platby, např. `WRONG_DECIMAL_PLACES`, pole `amount.instructedAmount.value`) a seznam plateb: odmítnuté s důvodem a přijaté s identifikátorem banky. Přijaté platby zůstanou bez podpisu, neprovedou se a po 30 dnech propadnou. Stejně skončí příkaz, jehož dávku banka odmítla. Tentýž příkaz nelze odeslat znovu; po opravě připravte nový.
- **Nejasný výsledek** nastane, když spojení vypadne v okamžiku, kdy banka platbu nebo dávku zakládala. Takovou položku aplikace znovu neposílá a odeslání zastaví k ruční kontrole. U příkazu se pak zobrazí seznam plateb, které banka založila nebo mohla založit (částka, účet, VS a identifikátor banky). Zkontrolujte je v George a nepotřebné zrušte dřív, než připravíte nový příkaz. Nepodepsané platby se neprovedou a po 30 dnech propadnou.
- **Archivace a zahození.** API České spořitelny založené platby zrušit neumí. Než archivujete příkaz nebo zahodíte mzdovou dávku, zrušte platby a dávku čekající na podpis v George ručně. Archivovaný příkaz ani zahozenou dávku už aplikace nepodepíše, nedokončí ani se na ně nedotazuje.
- **Podpis** probíhá vždy v bance a zahajuje ho aplikace tlačítkem **Podepsat v George**; dokud ho nezahájíte, platby v George nenajdete. Tlačítko lze použít znovu, když podpis vyprší nebo ho nedokončíte; podepisuje se stále stejná dávka nebo platba, žádné nové platby nevznikají.
- **Stav** banka nehlásí sama. Aplikace se dotáže po návratu z podpisu, na tlačítko **Ověřit stav v bance** a automaticky v cronu bankovních napojení: během podpisu zhruba po minutě, u podepsané dávky před splatností dvakrát denně, kolem splatnosti po 2 hodinách a později jednou denně. Banka stav celé dávky nevrací, ptá se proto na jednotlivé platby, jen dokud nemají konečný stav, a jeden běh cronu má omezený počet dotazů. Banka stav plateb drží 34 dní, potom se dotazy zastaví.
- Podpis a ověření stavu vyžadují stejná oprávnění jako odeslání (zápis k bankovním účtům a platebním příkazům, u mezd k mzdovým platbám) a přihlášení v aplikaci; přes API token je dokončit nelze.

### 30.11.7 Mapování bankovních avíz

Sekce **Mapování bankovních avíz** určuje, jak se vytěžený e-mail napojí na konkrétní bankovní účet firmy. Vazba je bankovní účet → IMAP účet → parser.

<!-- cols: 26 74 -->
| Sloupec | Význam |
|---|---|
| **Bankovní účet** | Účet z měn firmy, proti kterému se porovnává cílový účet v e-mailu |
| **IMAP účet** | Konkrétní schránka, ze které se má avízo pro tento účet brát; „Žádný IMAP účet“ = výchozí stav bez skenování, „Všechny IMAP účty“ = neomezeno |
| **Parser** | Konkrétní parser provider; „Automatický výběr“ = systém zkusí všechny aktivní providery |
| **Tolerance** | Povolená odchylka částky při párování faktury, např. `1.00` pro ±1 Kč |
| **Aktivní** | Vypnutý řádek se při scanování nepoužije |

Mapování se vyhodnocuje až po úspěšném vytěžení e-mailu. Pokud e-mail přijde z jiného IMAP účtu nebo ho zpracoval jiný parser, než je v mapování nastaveno, řádek se nepoužije. Nové nebo nenastavené mapování začíná volbou **Žádný IMAP účet**. Takový řádek se při scanování nepoužije, dokud nezvolíte konkrétní IMAP účet nebo vědomě nepovolíte variantu **Všechny IMAP účty**.

### 30.11.8 Nastavení IMAP účtu

Každá firma může mít více IMAP účtů, typicky jeden pro každou banku.

<!-- cols: 30 70 -->
| Pole | Význam |
|---|---|
| **Název** | Popisek v UI, např. „RB avíza“ |
| **Přihlášení k IMAP** | **Heslo** nebo **Microsoft 365 (OAuth 2.0)** podle poskytovatele schránky |
| **Host**, **Port**, **Šifrování** | Připojení k IMAP serveru v režimu **Heslo** |
| **Uživatel**, **Heslo** | Přístup ke schránce v režimu **Heslo**. Heslo se ukládá šifrovaně a při úpravě účtu ho zachováte prázdným polem. Při změně serveru, portu, šifrování nebo uživatele je nutné heslo zadat znovu, a to i pro **Procházet**. |
| **Tenant ID**, **Client ID**, **Client Secret**, **Adresa schránky** | Přístup přes Microsoft 365, viz [nastavení v Microsoft Entra a Exchange](96_Nastaveni.md#9671-pripojeni-schranky-microsoft-365-pres-imap) |
| **Složka** | IMAP složka, např. `INBOX` nebo `INBOX.Banka` |
| **Procházet** | Ověří připojení a nabídne složky ze serveru |
| **Max. zpráv na běh** | Kolik nejnovějších e-mailů cron načte při jednom běhu |
| **Zpracovat od data** | Starší e-maily se ignorují i když spadnou do limitu |
| **Vyžadovat ověření autenticity (DKIM/DMARC)** | Zpracují se jen e-maily, u kterých přijímací server potvrdil DKIM/DMARC; **zapnuto** |
| **Důvěryhodný authserv-id** | Povinné při zapnutém ověření autenticity; přesný identifikátor přijímacího serveru z jeho hlavičky `Authentication-Results` (např. `mx.mojedomena.cz`) |
| **Načítat bankovní avíza** | Z těla e-mailu se čte avízo o pohybu a zakládá se z něj bankovní transakce. Vypněte, když vám banka posílá i PDF výpisy a avíza by pohyby zdvojovala; přílohy se dál zpracují podle přepínačů níže; **zapnuto** |
| **Po načtení avíza označit jako přečtené** | Označí e-mail po úspěšném uložení bankovního pohybu, i když zatím není spárovaný s fakturou. Vyžaduje zápis do schránky; **vypnuto** |
| **Přijímat přeposlaná (FW) avíza** | Rozpozná banku i z těla e-mailu, když avíza chodí do schránky přeposlaná (odesílatel je vaše adresa, ne banka) |
| **E-mail přeposílatele (volitelně)** | Volitelné omezení, od koho smí přeposlaná avíza chodit - adresa (`jan@firma.cz`) nebo doména (`firma.cz`); prázdné = libovolný |
| **Načítat PDF faktury z příloh** | Vedle avíz se z každé zprávy posoudí i PDF přílohy a doklady adresované vaší firmě se založí do Nákup → Příchozí doklady; **vypnuto** |
| **Načítat PDF výpisy z příloh** | Vedle avíz se z každé zprávy posoudí i PDF přílohy a bankovní výpis k některému z účtů vaší firmy se rovnou naimportuje včetně párování plateb; **vypnuto** |
| **Načítat pro všechny firmy** | Výpisy, avíza a PDF doklady se rozdělí mezi všechny firmy, do kterých smíte zapisovat, a do příchozích dokladů jde každé PDF kromě výpisů. Nabízí se jen při přístupu aspoň do dvou firem (viz [§ 30.11.19](#301119-jedna-schranka-pro-vice-firem)); **vypnuto** |
| **Po úspěchu** | Co udělat se zpracovanou zprávou: **Neměnit zprávu**, **Přidat flag**, **Přesunout**, **Označit jako přečtené** |

Pokud do schránky chodí avíza **přeposlaná** (například z firemní schránky na sběrnou adresu), zapněte **Přijímat přeposlaná (FW) avíza**. U přímého avíza se banka pozná podle odesílatele, ale přeposláním se odesílatelem stáváte vy, proto se pak banka hledá i z těla e-mailu. Volitelně omezte **E-mail přeposílatele**, ať se zpracují jen avíza od vaší adresy.

Polling zprávy standardně **neoznačuje jako přečtené**. Systém si úspěšně zpracované e-maily pamatuje v databázi podle `Message-ID` / UID / fallback hashe, takže funguje i s účtem, kde aplikace nemůže zprávy přesouvat nebo označovat. Zprávu větší než 32 MB nestahuje: zapamatuje si ji podle UID v rámci UIDVALIDITY složky a podle `Message-ID` a přeskakuje ji bez chyby načtení. Ruční **Spustit scan** u nových takových zpráv ukáže upozornění s počtem. Pod tabulkou IMAP účtů je uvidíte v seznamu **Příliš velké zprávy**, kde je po ručním zpracování skryjete ([§ 23.11.26](23_Prijate_faktury.md#231126-doklady-z-e-mailu)). Pokud má účet zápis povolený, můžete zvolit doplňkovou akci po úspěchu: neměnit zprávu, přidat flag, přesunout do jiné složky nebo označit jako přečtené.

Chcete-li označit i dosud **nespárovaná avíza**, zapněte **Po načtení avíza označit jako přečtené**. U avíz tato volba nezávisí na akci **Po úspěchu**, která se provádí při spárování během načtení. Označení se provede před případným přesunem zprávy. Zprávy odmítnuté kontrolou autenticity, nerozpoznaná avíza a avíza bez mapování účtu tato volba neoznačí; nevztahuje se ani na samotný import PDF příloh. Chyba označení zůstane uvedená u zpracované zprávy a uložená platba se tím nezruší. Volba platí pro nově zpracovávaná avíza; dříve evidované zprávy se znovu neoznačují a neúspěšné označení se automaticky neopakuje.

### 30.11.9 Ověření autenticity e-mailu (DKIM/DMARC)

Odesílatel e-mailu se dá podvrhnout, takže samotná adresa v poli *Od* nic negarantuje. **Vyžadovat ověření autenticity** je proto u nových účtů zapnuté: systém sám podpisy nepřepočítává, ale věří verdiktu, který k doručené zprávě připsal váš přijímací server do hlavičky `Authentication-Results`. Proto musíte zároveň vyplnit jeho přesné **Důvěryhodný authserv-id**. Zpracuje se jen e-mail, jehož první hlavička má právě toto authserv-id a obsahuje `dmarc=pass` s doménou `header.from` zarovnanou na odesílatele, nebo `dkim=pass` se stejně zarovnanou doménou `header.d`.

**Chybějící hlavička nebo authserv-id je odmítnutí, ne výjimka.** Když zprávě hlavička chybí, první hlavičku nepřidal připnutý server nebo verdikt nesedí, avízo se nezpracuje a v přehledu zpracovaných zpráv skončí ve stavu `security_rejected` s uvedeným důvodem. Pokud váš poštovní server hlavičku `Authentication-Results` vůbec nepřidává, kontrolu u daného účtu vypněte. Je to ale vědomé snížení ochrany, po kterém stačí k označení faktury za zaplacenou jediný podvržený e-mail.

Hlavičku `Authentication-Results` si umí do těla zprávy vložit kdokoli. Důvěryhodná je jen první, kterou přidal váš server. Server musí při přijetí zvenčí odstranit podvržené hlavičky se svým authserv-id a vlastní výsledek vložit navrch. Hodnota v poli **Důvěryhodný authserv-id** se porovnává celá, bez částečné shody, a systém při neúspěchu nehledá jiný výsledek v nižších hlavičkách. U přeposlaných avíz platí, že přeposláním původní podpis banky zaniká, takže se ověření vztahuje na přeposílatele, ne na banku.

### 30.11.10 Načítání PDF faktur z příloh

Do schránky, kam chodí bankovní avíza, obvykle posílají faktury i dodavatelé. Přepínač **Načítat PDF faktury z příloh** proto u daného IMAP účtu zapne druhou, nezávislou větev zpracování: u každé nové zprávy se projdou PDF přílohy a ty, které projdou rozpoznáním, se založí jako podání ve frontě [Nákup → Příchozí doklady](23_Prijate_faktury.md).

Jak načítání funguje a kolik dokladů z e-mailu přišlo, ukazuje stránka `Nákup → Doklady z e-mailu` ([§ 23.11.26](23_Prijate_faktury.md#231126-doklady-z-e-mailu)).

Příloha projde, jen když splní **obě** podmínky:

1. **Je to doklad** - v textu PDF je označení dokladu: faktura, daňový doklad, zálohová faktura, dobropis, účtenka, vyúčtování, splátkový kalendář, invoice.
2. **Je adresovaný vám** - v textu je vaše **IČO** (shoda na všechny číslice; mezery uvnitř čísla nevadí), vaše **DIČ**, nebo **název vaší firmy** shodný nejméně na 70 % (bez ohledu na diakritiku a právní formu).

Výjimka: PDF se strojově čitelným ISDOC uvnitř (PDF/A-3) se bere jako doklad bez dalšího zkoumání, data v něm jsou průkazná sama o sobě.

Co se z přílohy **nestane**: nic se neúčtuje ani nezakládá jako přijatá faktura. Vznikne jen podání ve frontě příchozích dokladů, které účetní zpracuje stejně jako doklad z klientského portálu. Rozpoznání dat z dokladu (ISDOC nebo AI) se spouští až tam, takže se za nepřečtenou přílohu neplatí žádné AI volání.

Výsledek posouzení každé přílohy, včetně zamítnuté, najdete v tabulce **PDF doklady z příloh** pod přehledem zpracovaných zpráv:

| Výsledek | Význam |
|---|---|
| Přidáno do příchozích dokladů | Vzniklo podání ve frontě |
| Duplicita | Stejný soubor už systém zná (podle otisku obsahu) |
| Není doklad pro nás | Chybí označení dokladu, nebo identita vaší firmy |
| Odmítnuto | Příloha není PDF, nebo je větší než 20 MiB |
| Chyba | Založení podání selhalo, důvod je ve sloupci Důvod |

Skenované PDF bez textové vrstvy rozpoznat nejde (aplikace nemá OCR) a skončí jako *Není doklad pro nás* s vysvětlením. Takový doklad nahrajte do fronty ručně.

Jednou posouzená příloha se už znovu neposuzuje, takže změna nastavení zpětně nepřehodnotí staré zprávy; projeví se až na nově načtených e-mailech.

E-mail s fakturou samozřejmě není bankovní avízo, takže ho parser avíz odmítne. Pokud z něj vzniklo podání, zpráva skončí ve stavu `attachment_imported` a post-processing (přesun, příznak) s ní zachází jako s úspěšně zpracovanou, do složky chyb se nepřesune.

Přílohy se posuzují **až po** ověření autenticity e-mailu ([§ 30.11.9](#30119-overeni-autenticity-e-mailu-dkimdmarc)). Zpráva zamítnutá jako `security_rejected` do fronty dokladů nedostane nic.

### 30.11.11 Načítání PDF výpisů z příloh

Banky bez přímého API posílají výpisy e-mailem jako PDF. Komerční banka navíc umí **denní výpis při pohybu**: za každý den, kdy se na účtu něco stalo, jedno PDF, a zvlášť za každou měnu účtu. Samotná avíza jde vypnout přepínačem **Načítat bankovní avíza**. Hodí se, když od banky chodí avízo i výpis na tentýž pohyb: vypnutím avíz zůstane jako zdroj jen výpis a pohyby se nezdvojí. Vypnout celý účet by znamenalo přijít i o ty výpisy.

Přepínač **Načítat PDF výpisy z příloh** u IMAP účtu zapne třetí větev zpracování: u každé nové zprávy se PDF přílohy zkusí přečíst jako bankovní výpis a ten, který k vaší firmě patří, se naimportuje - stejnou cestou jako ruční *Nahrát PDF*, tedy **včetně párování plateb s fakturami**.

Aby se výpis naimportoval, musí splnit obě podmínky:

1. **Je to výpis banky, kterou umíme přečíst** - Komerční banka, ČSOB, Česká spořitelna, MONETA Money Bank, Raiffeisenbank, Banka CREDITAS, Revolut Business. Rozhoduje textová vrstva PDF, ne název souboru.
2. **Je k účtu vaší firmy** - číslo účtu z hlavičky výpisu musí sedět na právě jeden bankovní účet firmy (záložka *Měny a účty*). U víceměnového účtu se sdíleným číslem rozhoduje ještě měna výpisu.

Cizí výpis se tím nikdy nestane vaším dokladem: kdyby vám někdo poslal do schránky výpis jiné firmy, skončí jako *Výpis k cizímu účtu* a nic nezaloží.

#### 30.11.11.1 Denní výpisy se skládají do měsíčního

Kdyby se každý denní výpis ukázal v přehledu samostatně, byl by seznam výpisů po měsíci nepoužitelný. Denní výpisy jednoho účtu se proto **skládají do jednoho měsíčního výpisu**, úplně stejně jako pohyby z přímého bankovního API:

- v přehledu je jeden řádek za měsíc a účet, označený `PDF-RRRR-MM`,
- **počáteční zůstatek** měsíce je počáteční zůstatek prvního načteného dne, **konečný zůstatek** konečný zůstatek posledního, obojí je údaj banky,
- jednotlivé dny zůstávají jako podklady měsíce: v detailu výpisu je najdete pod tlačítkem „…“ (otevřít den, stáhnout jeho původní PDF),
- když některý den chybí, přepočet zůstatků to ohlásí jako rozdíl proti bankovnímu výpisu, nechybí vám tedy pohyby potichu.

Každý výpis se navíc před uložením sám kontroluje: součet pohybů musí na haléř sedět na rozdíl počátečního a konečného zůstatku z hlavičky, a v denním výpisu musí všechny pohyby patřit dni výpisu. Když to nesedí, výpis se nenaimportuje a důvod zůstane v logu příloh; částečná nebo posunutá data se do banky nedostanou.

U karetních plateb pozor na dvě data: nákup se mohl stát v neděli a banka ho zúčtovala v pondělí. Do výpisu pohyb patří **dnem zúčtování**, a tak ho aplikace také eviduje; původní částka v cizí měně a kurz zůstávají v popisu pohybu.

Výsledek posouzení přílohy najdete ve stejné tabulce jako u faktur:

| Výsledek | Význam |
|---|---|
| Naimportován bankovní výpis | Vznikl výpis (a u denního i měsíc, do kterého patří) |
| Duplicita | Stejný výpis už v systému je |
| Výpis k cizímu účtu | Číslo účtu nesedí na žádný bankovní účet vaší firmy |
| Chyba | Výpis se nepodařilo přečíst, důvod je ve sloupci Důvod |

Příloha, která výpisem není, se tím nezdrží: posoudí ji větev PDF faktur ([§ 30.11.10](#301110-nacitani-pdf-faktur-z-priloh)). Naopak výpis, který se naimportuje, se už jako faktura neposuzuje; bez toho by mohl skončit ve frontě příchozích dokladů, protože na sobě má jméno i adresu vaší firmy. Stav *Výpis k cizímu účtu* se při dalším scanu posuzuje znovu, takže když účet do nastavení firmy doplníte, výpis se doimportuje.

### 30.11.12 Parser provideri

Provider říká, jak poznat e-mail dané banky a jak z něj vytěžit platební údaje.

Typy providerů:

- **Systémový provider** - dodaný aplikací, např. Raiffeisenbank, UniCredit Bank, ČSOB, Česká spořitelna, Fio banka, Banka CREDITAS, MONETA Money Bank nebo Air Bank.
- **Regex provider** - vlastní provider firmy, konfigurovaný v UI (**Nový regex provider**).

Předpřipravený společný provider **Česká spořitelna** je zapnutý a má vyplněný whitelist odesílatelů (`csas.cz`), stejně jako banky s vlastním parserem, které si odesílatele ověřují samy. Prázdný whitelist nepustí nic (viz [§ 30.11.12.1](#3011121-odesilatel-je-povinny)). Posílá-li vaše ČS avíza z jiné adresy, klikněte na **Duplikovat**, v kopii adresu upravte a přepněte na ni mapování účtu.

Systémový provider se přímo needituje (je společný pro všechny). Když ho chcete upravit, použijte u něj tlačítko **Duplikovat** - vytvoří se editovatelná kopie, ve které si doladíte vzory a otestujete ji přes **Test parseru**. V mapování účtu pak přepnete účet z původního providera na svou kopii. Duplikovat lze i vlastní regex provider.

Tlačítko **Vypnout pro firmu** u společného provideru platí **jen pro vaši firmu** a ostatních se nedotkne. Hodí se, když nechcete, aby se společný provider vůbec pokoušel vaše e-maily zpracovat; stejným tlačítkem (**Zapnout pro firmu**) ho zapnete zpátky. Vzory se u společného provideru měnit nedají - pokus o to skončí hláškou s odkazem na **Duplikovat**.

Systémový provider Raiffeisenbank rozlišuje směr převodu podle úvodního textu o příchozí nebo odchozí platbě; u starší či odlišné šablony použije jako záložní údaj znaménko částky. U odchozí úhrady je vlastním účtem pole **Z účtu** a protiúčtem pole **Na účet**; u příchozí úhrady je to opačně. Díky tomu se odchozí avízo mapuje na účet, ze kterého byla platba skutečně odepsána. U karetní transakce se vlastní účet načte z pole **Účet** a obchodník z pole **Detaily**; chybějící variabilní symbol ani bankovní protiúčet importu nebrání.

U Air Bank se avíza zapínají v internetovém bankovnictví pod **Účty a karty → Možnosti → Info o dění na účtu** (odesílatel `info@airbank.cz`, předměty „Zvýšení/Snížení zůstatku“). Nastavení v IB není úplně intuitivní, praktický postup je například v návodu FAPI [Nastavení zasílání e-mailů o příchozích platbách z Air Bank](https://napoveda.fapi.cz/article/40-nastaveni-zasilani-e-mailu-o-prichozich-platbach-z-air-bank) (místo FAPI adresy uveďte mailbox napojený v MyÚčtu).

Detekce e-mailu i vytěžení polí pracují **tolerantně k diakritice**: pokud avízo dorazí v jiném kódování nebo s rozbitou diakritikou (typicky u přeposlaných zpráv), vzory `Směr platby` a `Smer platby` se vyhodnotí stejně. Když přesto nějaký provider zlobí, můžete si vzory napsat rovnou bez diakritiky.

U regex provideru nastavujete:

| Pole | Význam |
|---|---|
| **Název** / **Kód** | Interní identifikace provideru |
| **Odesílatel** | **Povinný** whitelist odesílatelů, např. `info@rb.cz` |
| **Regex předmětu** | Volitelný pattern pro subject, např. `Pohyb\s+na\s+účtě` |
| **Regex těla** | Volitelný pattern, který musí být v těle e-mailu |
| **Vytěžená pole** | Regexy pro VS, částku, měnu, datum, cílový účet atd. |

#### 30.11.12.1 Odesílatel je povinný

Pole **Odesílatel** vyplňte vždy. Regex provider s prázdným odesílatelem **nezpracuje nic** - prázdná hodnota neznamená „přijmout od kohokoli“. Vzory předmětu a těla samy o sobě nechrání: text avíza si dokáže napsat kdokoli a čísla účtu i variabilní symbol jsou vytištěné na každé vydané faktuře, takže bez whitelistu by stačil jeden podvržený e-mail do sledované schránky k označení faktury za zaplacenou.

Whitelist může obsahovat víc položek oddělených mezerou, čárkou nebo středníkem a rozlišuje dva tvary:

- **adresa** (`info@rb.cz`) - musí sedět přesně; funguje i tvar `Název <info@rb.cz>`,
- **doména** (`rb.cz`) - projde libovolná adresa v této doméně i v jejích subdoménách (`noreply@mail.rb.cz`), ale ne `info@rb.cz.podvod.example`.

Doménový tvar použijte u bank, které rozesílají avíza z několika adres. Odesílatel je ale jen první filtr, skutečnou ochranu dělá **Vyžadovat ověření autenticity** u IMAP účtu a povinné mapování cílového účtu avíza na váš bankovní účet.

Povinná vytěžená pole: `amount`, `currency`, `posted_at`, `recipient_account`. Volitelná pole:

- `direction` (směr platby, viz níže)
- `variable_symbol` (avízo bez něj se zaeviduje, jen se nespáruje podle VS)
- `counterparty_account`
- `counterparty_name`
- `constant_symbol`
- `message`
- `bank_ref`
- `balance` (disponibilní zůstatek účtu z avíza - zobrazí se v detailu měsíčního avízo-výpisu a promítne se do přehledu **Stavy na účtech**)
- `original_amount` a `original_currency` (částka a měna nákupu u platby kartou v cizí měně; `amount` a `currency` pak nesou částku v měně účtu)

Pohyb se na účtu eviduje vždy v měně účtu. Avízo o platbě kartou v cizí měně, které uvádí jen částku nákupu (například 18,00 EUR na korunovém účtu), pohyb nezaloží: banka v tu chvíli částku jen blokuje a korunovou částku určí až při zúčtování svým kurzem. Zpráva skončí ve stavu **match_failed** s vysvětlením a pohyb doplní bankovní výpis (GPC/ABO, CAMT nebo API). Uvádí-li avízo i částku v měně účtu, zachyťte ji do `amount` a `currency` a cizí částku do `original_amount` a `original_currency`; pohyb pak nese obě. Měnu účtu přebírá pohyb jen u avíz, která měnu vůbec neuvádějí.

Regex parser používá první zachycenou skupinu nebo pojmenovanou skupinu se stejným názvem jako pole. Pro částku umí formáty typu `+1.234,56` i mezery mezi tisíci, datum například `01. 06. 2026 10:15`.

Částka se bere se znaménkem z avíza. Avízo bez znaménka určí směr polem `direction`: výdej znamená zachycený text obsahující například `odchozí`, `odešla`, `výdaj`, `debet`, `odepsáno` nebo `platba kartou`, jakýkoli jiný text příjem. U avíza, které je vždy výdejem, stačí vzor zachytit slovo z jeho věty, například `(?<value>platbu\s+kartou)`. Když vzor v avízu nic nenajde, zůstane znaménko z částky.

### 30.11.13 Příklad regex provideru pro Raiffeisenbank

Následující příklad je **anonymizovaný**. Čísla účtů, variabilní symbol, název protistrany i zpráva jsou fiktivní. Do manuálu nikdy nedávejte reálné e-maily z banky s osobními údaji, zůstatky nebo skutečnými čísly účtů.

Testovací text e-mailu může vypadat například takto:

```text
Datum a čas
01. 06. 2026 10:15
Na účet
123456789/5500Firma Test s.r.o.
Částka v měně účtu
+1.234,56 CZK
Z účtu
987654321/5500Plátce Demo s.r.o.
Variabilní symbol
2606001
Konstantní symbol
308
Zpráva pro příjemce
Faktura 2606001
Disponibilní zůstatek po pohybu
+99.999,99 CZK
```

Základní nastavení provideru:

| Pole | Hodnota |
|---|---|
| Název | `Raiffeisenbank regex test` |
| Kód | `raiffeisenbank_regex` |
| Aktivní provider | Ano |
| Odesílatel | `info@rb.cz` |
| Regex předmětu | viz níže |
| Regex těla | `Variabilní\s+symbol` |
| Normalizer config | `{}` |

Regex předmětu:

```text
Pohyb\s+na\s+účtě|Pohyb\s+na\s+ucte
```

Regexy pro vytěžená pole:

| Pole | Regex |
|---|---|
| Datum platby | `Datum\s+a\s+čas\s*(\d{1,2}\.\s*\d{1,2}\.\s*\d{4}\s+\d{1,2}:\d{2})` |
| Cílový účet | `Na\s+účet\s*([0-9-]+/[0-9]{4})` |
| Částka | `Částka\s+v\s+měně\s+účtu\s*([+\-]?[0-9 .]+,[0-9]{2})\s*[A-Z]{3}` |
| Měna | `Částka\s+v\s+měně\s+účtu\s*[+\-]?[0-9 .]+,[0-9]{2}\s*([A-Z]{3})` |
| Protiúčet | `Z\s+účtu\s*([0-9-]+/[0-9]{4})` |
| Název protistrany | `Z\s+účtu\s*[0-9-]+/[0-9]{4}\s*([^\n]+?)\s*Variabilní\s+symbol` |
| Variabilní symbol | `Variabilní\s+symbol\s*([0-9]+)` |
| Konstantní symbol | `Konstantní\s+symbol\s*([0-9]+)` |
| Zpráva | `Zpráva\s+pro\s+příjemce\s*(.*?)\s*Disponibilní\s+zůstatek` |
| Reference banky | prázdné |
| Disponibilní zůstatek | `Disponibilní\s+zůstatek(?:\s+po\s+pohybu)?\s*([+\-]?[0-9 .]+,[0-9]{2})` |

> [!TIP]
> Do UI zadávejte regex bez krajních oddělovačů (`/.../`). Parser je doplní sám.

### 30.11.14 Test parseru a zpracované e-maily

V sekci **Parser provideri** můžete vložit testovací e-mail, odesílatele a předmět a kliknout na **Otestovat parser**. Test ukáže, který provider se použil a jaká pole se vytěžila.

Sekce **Zpracované e-maily** je debug přehled:

- zobrazuje `Message-ID` / fallback hash,
- IMAP účet,
- datum a čas zpracování,
- stav zpracování,
- použitý provider,
- vytěžené platební údaje,
- navázanou transakci nebo fakturu.

Tlačítko **Náhled** v řádku otevře odesílatele, předmět, datum a začátek těla
zprávy jako prostý text. Formátování odstavců zůstane čitelné. Náhled nenačítá
obrázky, přílohy ani vzdálený obsah a odkazy se zobrazují jako text. U starších
záznamů bez uloženého těla a u schránek rozdělujících zprávy mezi firmy se
otevřou pouze hlavičky.

Hlavní stav se průběžně odvozuje z aktuálního párování transakce. Pokud byla platba úspěšně spárovaná, případná chyba následného přesunu nebo označení e-mailu v IMAP už nezobrazuje párování jako neúspěšné; původní post-processing chyba zůstane viditelná jako upozornění.

Smazání záznamu (**Smazat záznam**) zde nemaže transakci ani fakturu. Maže jen deduplikační záznam, takže je možné stejný e-mail znovu zpracovat při dalším scanu. Používejte to jen jako emergency/debug akci.

### 30.11.14a Nepřečtené avízo v Akcích pro tebe

E-mail, který parser nepřečetl (stav **parse_failed**), nezaloží pohyb. Chybí pak nejen
v párování, ale i v kontrole plateb bez dokladu a v součtech výpisu — a opakovaný scan
ho už nezpracuje, protože zprávu zná. Typickou příčinou je šablona banky, kterou provider
nepokrývá: platba bez variabilního symbolu, jiný formát datumu u karetní transakce.

Takové avízo se proto objeví v **Akcích pro tebe** na přehledu jako položka *Zkontrolujte
nezpracovaná bankovní avíza* s odkazem do sekce avíz. Počítají se zprávy za posledních
180 dnů; starší už neupozorňují. Stav **match_failed** (pohyb vznikl, jen se nenašla
faktura) se tu nepočítá — ten řeší párování.

Co s tím: otevřít **Zpracované e-maily**, u zprávy zkontrolovat důvod a pohyb do evidence
doplnit — ručně, nebo úpravou parser provideru tak, aby šablonu pokryl, a následným
smazáním deduplikačního záznamu (viz § 30.11.14). Položku lze z přehledu odložit;
nově propadlé avízo se objeví znovu.

### 30.11.15 Když k avízu dorazí GPC výpis

Zdroj pravdy je GPC. Když se importuje transakce, která už předtím přišla avízem a je spárovaná, aplikace **párování převezme z avíza na GPC transakci**: platba se přepojí, avízo zůstane rozpárované a nevznikne dvojí započtení. Je to důležité i účetně: **avízo se nikdy neúčtuje**, takže dokud platba visí na něm, nedostane se platební noha (u cizoměnové faktury včetně kurzového rozdílu) do deníku vůbec.

Převzetí je záměrně opatrné - proběhne jen při **právě jednom** kandidátovi se shodou účtu, měny, částky na haléř a data v okně ±5 dní. Identita se hledá takto:

| Situace | Podmínka převzetí |
|---------|-------------------|
| GPC má variabilní symbol | VS musí číselně sedět s VS avíza |
| GPC nemá VS, ale avízo nese VS nebo protiúčet | musí sedět protiúčet |
| Ani jedna strana nemá VS ani protiúčet (karetní platba, „Blokace“) | stačí výše uvedená shoda účtu, měny, částky a data |

Poslední řádek pokrývá karetní úhrady, které VS ani protiúčet nenesou. Pokud by avízo bylo bez identity, ale GPC protistranu znal, jde nejspíš o běžný převod a k převzetí nedojde. Dvě stejné blokace ve stejném okně jsou nejednoznačné - aplikace nechá párování na vás.

> [!WARNING]
> Karetní **blokace** se může od finálně zúčtované částky lišit. Pak se částky neshodují, převzetí neproběhne a platbu je potřeba přepárovat ručně.

Převzaté avízo zůstane ve svém výpisu se štítkem **Nahrazeno výpisem** a je vyřešené. Seznam výpisů ho počítá mezi spárované, filtr **Nespárováno**, export a odeslání nespárovaných pohybů ani nástěnka ho neukazují a nenabízí se v návrzích párování ani v přehledu plateb kartou. Automatické párování ani **Přepárovat výpis** ho znovu nespárují, jinak by vedle úhrady na výpisu vznikla druhá. Ručně ho spárovat můžete, například když oficiální výpis smažete.

### 30.11.16 Nespárovaná avíza

Karetní výdaje, bankovní poplatky a výběry se nemají s čím párovat, takže zůstanou v avízu jako nespárované a předchozí odstavec na ně nedosáhne - převzít u nich není co. Aby tentýž pohyb nezůstal v seznamu dvakrát, označí je import výpisu (a stejně tak tlačítko **Přepárovat výpis**) za **nahrazené oficiálním výpisem**: avízo dostane stav *Ignorováno* s poznámkou a v evidenci zůstane jediný pohyb - ten z výpisu. Kolik avíz se takhle odklidilo, ukáže hlášení po přepárování.

Podmínky jsou přísnější než u převzetí, protože tu chybí doklad, na kterém by se dvojice potkala:

- částka musí sedět **na haléř** (žádná tolerance na kurz blokace),
- avízo nesmí nic nést - žádnou evidovanou úhradu, mzdový signál ani zálohu na daň,
- den avíza musí spadat do **období, které importovaný výpis opravdu pokrývá** (jinak by výpis od 3. do 30. „nahradil“ avízo z 1., které v něm vůbec není),
- kandidát musí být **právě jeden**; dvě nerozlišitelná avíza zůstanou obě.

Nic se nepřepojuje. Avízo nese štítek **Nahrazeno výpisem** a platí pro něj totéž co pro převzaté avízo v předchozí kapitole.

**Smazání avízového výpisu** (e-mailová avíza i iDoklad) smí každý, kdo má zápis do banky a není klient. Jde to, jen když na výpisu nezůstala žádná spárovaná položka, typicky poté, co úhrady převzal oficiální výpis. Do té doby je tlačítko **Smazat výpis** neaktivní a vysvětlí proč.

### 30.11.17 Cron pro e-mailová avíza

Pro automatické zpracování nastavte samostatný cron:

```bash
cmd/cron-bank-email-notices.sh   # každých 30 minut
```

Skript spustí `php api/bin/cron-bank-email-notices.php`, projde aktivní IMAP účty firmy, načte nejnovější zprávy podle limitu a zapíše heartbeat do plánovaných úloh.

### 30.11.18 Automatické zaúčtování bankovních transakcí (jen podvojné účetnictví)

Bankovní výpis ([Banka](29_Banka.md)) i e-mailové avízo řeší jen **párování na faktury**. Transakce, které s fakturou nesouvisí - bankovní poplatky, úroky, odvody sociálního a zdravotního pojištění, splátky leasingu, převody mezi vlastními účty - potřebují vlastní **účetní zápis** (MD/D dle [Předkontace](73_Ucetni_nastroje.md#73113-predkontace-kurzy-a-repo-sazba)). O to se stará fronta **K zaúčtování** na téže stránce a pravidla účtování, která se spravují v `Nástroje → Šablony účtování` na záložce **Pravidla účtování**. Viditelné jsou jen firmě s **podvojným účetnictvím**.

Kompletní popis (pravidla, režim **Návrh** a **Automaticky**, schvalování návrhů, založení pravidla přímo z platby) je v kapitole Banka, [§ 29.13.14 Pravidla účtování opakovaných plateb](29_Banka.md#291314-pravidla-uctovani-opakovanych-plateb) a [§ 29.13.14.1 Schvalování návrhů](29_Banka.md#2913141-schvalovani-navrhu).

### 30.11.19 Jedna schránka pro více firem

Účetní, která vede víc firem, může mít jednu sběrnou schránku pro všechny. Přepínač **Načítat pro všechny firmy** u IMAP účtu rozděluje výpisy, avíza a doklady mezi firmy, do kterých smíte zapisovat. Nabízí se jen tomu, kdo má oprávnění k importu banky nebo k příchozím dokladům aspoň ve dvou firmách. Uživatel s jedinou firmou ho neuvidí. Výchozí stav je vypnuto.

| Co přijde | Kam patří |
|---|---|
| PDF výpis (přepínač **Načítat PDF výpisy z příloh**) | Firmě, které patří číslo účtu a měna výpisu. Odpovídá-li víc účtům, nenaimportuje se nikam. |
| Avízo v těle e-mailu | Nejdřív mapování firmy, které schránka patří. Bez něj firmě, které patří cílový účet avíza. Účet s vypnutým mapováním a účet namapovaný na vlastní schránku jiné firmy se přeskočí, aby se pohyb nezdvojil. |
| Ostatní PDF (přepínač **Načítat PDF faktury z příloh**) | Do příchozích dokladů jde každé PDF ze složky kromě výpisů, i účtenka bez označení dokladu. Firma se určí podle odběratele: ze strojového ISDOC, jinak podle IČO nebo DIČ v textu, a teprve bez nich podle názvu firmy. |

Doklad, u kterého se odběratel nenajde nebo odpovídá víc firmám, zůstane v příchozích dokladech firmy, které schránka patří. Odtud ho přesunete ručně ([§ 23.11.3](23_Prijate_faktury.md#23113-prichozi-doklady)). V tabulce **PDF doklady z příloh** i v přehledu zpracovaných zpráv je u každé položky, která odešla do jiné firmy, uvedena cílová firma. Správce schránky bez přístupu do té firmy vidí jen „jiná firma“.

Rozsah firem se řídí oprávněními uživatele, který rozdělování zapnul. Jméno uživatele i počet firem jsou u IMAP účtu vidět. Oprávnění se ověřují při každém skenu, takže odebraný přístup k firmě rozdělování do ní hned zastaví. Je-li uživatel deaktivovaný, schránka zpracuje jen vlastní firmu a sken to ohlásí. Úprava účtu jiným správcem rozsah nemění. Změní ho jen vypnutí a nové zapnutí.

Cron prochází jen firmy, kterým schránka patří. Rozdělování proto funguje bez toho, že by cron musel skenovat všechny firmy instalace.

## 30.12 Související kapitoly

- [Banka](29_Banka.md) - import výpisů, párování plateb, automatické zaúčtování a přímé napojení v souhrnu.
- [Platební karty](31_Platebni_karty.md) - karty k bankovním účtům.
- [Kreditní karty](112_Kreditni_karty.md) - úvěrové účty ke kreditním kartám.
- [Příchozí doklady a přijaté faktury](23_Prijate_faktury.md) - fronta příchozích dokladů z IMAP příloh.
- [Účtová osnova](66_Ucetni_osnova.md) - analytiky 221 a rozvrh.
- [Uzávěrka](72_Uzaverka.md) - přecenění cizoměnových účtů.
