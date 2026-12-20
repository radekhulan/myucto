# 126. Kontrola dat po převodu

> Sada kontrol nejčastějších chyb dat převzatých z jiného účetního programu (POHODA, Money S3,
> ABRA Flexi a další). Každá kontrola ukáže stav, nálezy po dokladech s proklikem a tam, kde je
> oprava jednoznačná, náhled opravy a opravu. Ostatní nálezy jen ohlásí s postupem v této kapitole.

## 126.1 Kdy to potřebujete

Kontrolu spusťte:

- hned po ostrém převodu z POHODY ([§ 107.6](107_Prechod_z_POHODY.md#1076-krok-za-krokem-kontrola-prevzeti))
  nebo z Money S3 ([§ 106.6](106_Prechod_z_Money_S3.md#1066-krok-za-krokem-kontrola-prevzeti)),
- u firmy převedené dřív, když nesedí DPH, saldokonto, stav bankovního účtu nebo se uhrazený doklad
  vrátil mezi neuhrazené,
- před první uzávěrkou nebo prvním přiznáním k DPH v MyÚčtu.

Kontrola nic nemění, dokud opravu sami nepotvrdíte. Spouštět ji můžete opakovaně.

## 126.2 Krok za krokem: kontrola a oprava

1. Otevřete `Systém → Přechod z jiných účetních systémů` a poslední dlaždici **Kontrola dat po převodu**.
   Stejnou stránku otevře tlačítko **Zkontrolovat data po převodu** na konci průvodce převodu
   z POHODY a z Money S3.
2. Stránka ukáže programy, ze kterých firma data převzala, a jen kontroly, které se jich týkají.
   U každé kontroly vidíte stav, počet nálezů, kolik jich jde opravit a částku:
   - **V pořádku**: kontrola nic nenašla,
   - **K opravě**: aspoň jeden nález oprava opraví,
   - **Ke kontrole**: nálezy, které oprava nezmění (oprava není jednoznačná nebo leží v chráněném období).
3. Otevřete **Detail** kontroly. Nálezy můžete filtrovat podle stavu (K opravě, Chráněné období,
   Ke kontrole). Odkaz u nálezu otevře doklad, výpis, kartu majetku nebo saldokonto účtu.
4. U kontroly s opravou zvolte **Opravit**. Náhled ukáže, které doklady se změní, jakou částkou
   a co oprava jen ohlásí. Kontrola bankovních účtů nabízí v náhledu volbu pro výpisy nahrané po převodu.
5. Zkontrolujte náhled a zvolte **Provést opravu**. Když se data mezi náhledem a potvrzením změnila
   (souběžná úprava), oprava neproběhne a náhled se načte znovu.
6. Po opravě se kontrola spustí znovu a ukáže zbylé nálezy.

**Jak poznáte, že je hotovo:** Kontroly s opravou nemají nálezy ve stavu K opravě a nálezy ke kontrole
máte projité podle postupu u jednotlivých kontrol.

## 126.3 Úhrady faktur bez záznamu platby

**Co kontrola hledá:** vydanou fakturu nebo zálohovou fakturu, jejíž uhrazená částka je vyšší než
součet evidovaných plateb. Převod nesl část úhrad jen v uhrazené částce dokladu:

- **POHODA**: úhrady z let před začátkem převedené agendy,
- **Money S3**: zápočty, úhrady interním dokladem a úhrady bez čísla dokladu úhrady.

Bez evidované platby by první spárování nebo smazání platby uhrazenou částku přepočetlo ze součtu
plateb, doklad by se vrátil mezi neuhrazené a odešla by na něj upomínka.

**Oprava:** doklad dostane chybějící platbu (u POHODY k poslednímu dni před začátkem agendy s poznámkou
„Převzato z POHODY, úhrada v minulém roce", u Money S3 k datu úhrady), u Money S3 přednostně zápočet
interním dokladem, na který převod navázal ruční zápis. Platba nemá bankovní pohyb ani zápis v deníku.
Deník, uhrazená částka, stav ani DPH dokladu se nemění. U Money S3 oprava zároveň doplní krytí přijatých
dokladů ([§ 126.8](#1268-prijate-doklady-uhrazene-bez-kryti)) a vazbu platby zálohy na DDKP z Money. Náhled
ukazuje všechny tyto změny po dokladech, i přijaté doklady, kterým oprava jen nahradí úhradu mimo evidenci
zápočtem, a oprava zapíše přesně to, co ukázal náhled.

**Jen ke kontrole:**

- doklad vystavený v roce převedené agendy POHODY s uhrazenou částkou vyšší než platby: úhradou minulých
  let to být nemůže. Chybějící dorovnání úhrady doplní správce instance skriptem
  `api/bin/repair-issued-remainders.php --source=pohoda` (k datu úhrady podle POHODY, bez data úhrady k DUZP),
  doklady vyrovnané ručním zápisem v deníku jen ohlásí,
- doklad Money S3, jehož úhrada je spárovaná s pohybem převedené banky bez evidované platby: platbu
  doplní opakovaný převod z Money S3 ([§ 106.10.8](106_Prechod_z_Money_S3.md#106108-opakovany-prevod)).

Oprava jen doplní evidenci úhrady, kterou doklad už nese, proto ji uzavřené účetní období (ani převedené
roky, které převod z Money S3 uzavřel) neblokuje. Neopraví úhradu za zámkem účtování k datu ani v podaném
období DPH ([§ 126.12](#12612-opravneni-a-pojistky)). Oprava opravuje firmu jen celou: leží-li některý
nález za zámkem nebo v podaném období, neopraví se nic a nálezy zůstanou ke kontrole.

## 126.4 Bankovní účet v cizí měně převedený v Kč

**Co kontrola hledá:** bankovní účet převzatý z POHODY v Kč, jehož pohyby jsou ve skutečnosti
přepočtem z cizí měny kurzem ČNB, a výpisy nahrané po převodu (GPC, PDF, banka) v jiné měně, než má
účet. Měnu účtu pozná podle pohybů (shoda s kurzem ČNB), zkratky a názvu účtu a měnových účtů firmy.
Kontrola pracuje jen s uloženými kurzy ČNB; chybí-li kurz, ukáže nález ke kontrole s postupem doplnění
kurzů.

**Oprava:** převede výpisy, pohyby, párování a deník analytiky 221 na měnu účtu, stavy výpisů spočte
od počátečního stavu v měně a upraví evidenci účtů. Korunové obraty analytiky v deníku se nezmění.
Korunový účet se stejným číslem (víceměnový účet banky) dostane stavy znovu od deníku. Výpisy
nahrané po převodu přepne na měnu účtu jen s volbou **Přepnout i výpisy nahrané po převodu** a jen ty,
které k účtu podle souboru jednoznačně patří a nemají spárování, úhradu ani zápis.

**Jen ke kontrole:** účet s nižší shodou s kurzem ČNB, s chybějícím kurzem ČNB, s pohyby, které nezaložil
převod, se společnou analytikou s jiným účtem, s úhradami ostatních položek, nebo v uzavřeném či zamčeném
období (i když v něm leží jen otevírací zápis analytiky, do kterého oprava doplní měnu). U každého
nálezu je doporučený ruční postup. Nahraný výpis, který nenavazuje na předchozí výpis, nemažte: rozdíl
banky proti deníku dorovnejte zápisem na analytiku účtu.

## 126.5 Stavy převzatých výpisů proti deníku

**Co kontrola hledá:** převzaté výpisy korunového účtu, jejichž počáteční stav v roce se liší od
počátečního stavu analytiky 221 v deníku, nebo jejichž stavy nenavazují na pohyby. Stavy mohl posunout
první nahraný výpis banky (dorovnání převzatých výpisů podle banky) nebo převod, který spojil výpisy dvou
účtů se stejným číslem.

**Oprava:** stavy řetězu převzatých výpisů v roce se spočtou znovu od počátečního stavu v deníku a výpisy
vypadnou z evidence dorovnání, aby je smazání výpisu banky znovu neposunulo. Pohyby ani deník se nemění.
Oprava proběhne jen tam, kde je jednoznačná: všechny zápisy pohybů účtu jdou na jednu analytiku, výpisy
patří k jednomu účtu původního programu, deník má otevírací zápis analytiky v roce, stavy neposunul výpis
banky a období je otevřené a bez zámku. Přibude-li od náhledu pohyb nebo se změní stav výpisu, oprava
neproběhne a náhled se načte znovu.

**Jen ke kontrole:** výpisy různých účtů původního programu se stejným číslem (nejdřív opravte měnu účtu,
[§ 126.4](#1264-bankovni-ucet-v-cizi-mene-prevedeny-v-kc)), deník bez počátečního stavu analytiky, zápisy
pohybů na více analytikách a stavy, které dorovnal nahraný výpis banky: ten dokládá stav u banky, rozdíl
proti deníku je proto rozdíl banky a deníku a posuzuje se ručně. Výpisy v uzavřeném roce jsou ve stavu
**Chráněné období**. Rozdíl mezi stavem banky a deníkem po opravě ukáže první nahraný výpis banky
jako chybějící pohyb. Výpisy v cizí měně tahle kontrola neporovnává.

## 126.6 Mzdové závazky v ostatních závazcích

**Co kontrola hledá:** rozdíl mezi zůstatkem mzdových účtů 331 (zaměstnanci), 336 (pojistné) a 342
(daň ze mzdy) v hlavní knize a neuhrazenými ostatními závazky na těchto účtech, ke konci posledního
převedeného roku (nejvýš k dnešku). Starší převody z POHODY a z ABRA Flexi nechaly mzdové závazky jen
v deníku, takže v agendě Ostatní pohledávky a závazky chyběly a nešly párovat s úhradami.

**Postup (oprava není automatická):**

1. Porovnejte rozdíl s neuhrazenými mzdovými předpisy v původním programu.
2. Je-li převod z POHODY, převeďte poslední rok znovu ([§ 107.9.7](107_Prechod_z_POHODY.md#10797-opakovany-prevod)):
   převod mzdové závazky založí bez nového zaúčtování.
3. Jinak chybějící závazky založte v `Účetnictví → Ostatní pohledávky a závazky` jako potvrzené bez
   zaúčtování (předpis už je v deníku) a spárujte je s úhradami.

## 126.7 Saldokonto proti hlavní knize

**Co kontrola hledá:** rozdíl mezi součtem otevřených položek saldokonta a zůstatkem účtu v hlavní knize
na účtech 311, 314, 315, 321, 324 a 325, ke konci každého účetního roku s deníkem (nebo k poslednímu zápisu).
Rozdíly do koruny jsou zaokrouhlení a kontrola je nehlásí.

**Postup:** číslo účtu otevře saldokonto k danému dni. Rozdíl může být oprávněný (přeplatek bez dokladu,
ruční zápis bez dokladu). Neoprávněný rozdíl má obvykle příčinu v jiné kontrole: úhrada bez záznamu
platby ([§ 126.3](#1263-uhrady-faktur-bez-zaznamu-platby)), přijatý doklad bez krytí
([§ 126.8](#1268-prijate-doklady-uhrazene-bez-kryti)) nebo doklad bez zápisu v deníku.

## 126.8 Přijaté doklady uhrazené bez krytí

**Co kontrola hledá:** přijatý doklad uhrazený podle původního programu (do konce posledního převedeného
roku), který evidované úhrady (banka, pokladna, zápočty, úhrada mimo evidenci) nepokrývají. Párování banky
by k němu nabídlo platbu se stejným symbolem znovu a úhradu by započetlo dvakrát.

**Oprava:** doplní chybějící krytí jako úhradu mimo evidenci (úhrada je už v deníku), u Money S3 přednostně
zápočet interním dokladem navázaným na doklad. Deník ani DPH se nemění, a proto opravu neblokuje uzavřené
účetní období, jen zámek účtování k datu a podané období DPH.

U dokladu z POHODY v cizí měně se doplní zbytek v měně dokladu: úhrady POHODY jsou v Kč, ale uhrazený
stav znamená nulový zůstatek v Kč a rozdíl (kurzový rozdíl, zápočet) vyrovnala POHODA mimo převedené pohyby.

**Jen ke kontrole:** doklad s úhradou za zámkem účtování k datu nebo v podaném období DPH.

## 126.9 DDKP bez vazby na zálohu

**Co kontrola hledá:** vydaný daňový doklad k přijaté platbě (DDKP) bez vazby na zálohovou fakturu. Bez
vazby **Odečíst zálohu** na konceptu konečné faktury zálohu nenabídne, **Vystavit fakturu k záloze**
neodečte DPH z DDKP a ruční spárování se zálohou DPH zdvojí.

**Oprava:** naváže DDKP na zálohu, když:

- text DDKP uvádí číslo zálohy (POHODA ho píše jako „Daňový doklad k přijaté platbě (zálohová faktura
  č. …)" nebo „… k uhrazené zálohové faktuře č. …"),
- s tímto číslem existuje právě jedna nestornovaná záloha téhož odběratele ve stejné měně, DDKP i záloha
  pocházejí z převodu a záloha nevznikla po DDKP,
- celková částka DDKP a zálohy se liší nejvýš o 1 Kč a součet DDKP navázaných na zálohu nepřekročí její
  částku,
- DDKP neleží v uzavřeném či zamčeném účetním období ani v podaném období DPH.

Vazbu zapíše stejně jako tlačítko **Navázat na zálohu** v detailu dokladu: má-li záloha jedinou platbu se
stejnou částkou jako DDKP, naváže DDKP i na ni. Částky, DPH ani zaúčtování DDKP se nemění.

**Jen ke kontrole:** převzatý DDKP bez čísla zálohy v textu, záloha nenalezená nebo nejednoznačná, jiná
částka, záloha už vyčerpaná jinými DDKP, záloha založená v MyÚčtu nebo vystavená po DDKP (shoda jen podle
čísla a částky). Takový DDKP navažte na zálohu ručně tlačítkem **Navázat na zálohu**
v detailu dokladu, patří-li k nějaké.

## 126.10 Konečná faktura s DPH ze zálohy podruhé

**Co kontrola hledá:** konečnou fakturu, která zálohu s DDKP odečítá jen v hlavičce (uhrazeno zálohou)
bez odpočtových řádků. DPH zálohy je pak v přiznání dvakrát: jednou z DDKP, podruhé z celé konečné faktury.
Částka nálezu je DPH z DDKP. Když částkou odpočtu sedí víc DDKP, nález ukáže všechny a je jen k ověření.

**Postup (oprava není automatická):** opravte konečnou fakturu odpočtem zálohy řádkem podle
[§ 15.4.3](15_Faktura_editor.md#1543-konecna-faktura-k-zaloze-s-danovym-dokladem-jak-nezdvojit-dph).
Leží-li faktura v podaném období DPH, nález to uvádí a opravu podejte dodatečným přiznáním a následným
kontrolním hlášením.

## 126.11 Přijaté doklady v cizí měně převzaté v Kč

**Co kontrola hledá:** přijatou fakturu v EUR nebo jiné měně se samovyměřením DPH (služba nebo zboží od
zahraničního dodavatele), kterou převod z POHODY převzal v Kč. Poznámka dokladu končí textem „doklad v EUR,
převzat v Kč (samovyměření DPH …)". DPH, kontrolní hlášení i deník takového dokladu jsou správně, chybí jen
měna, kurz a částka v měně: platbu v měně nejde spárovat a kurzový rozdíl ani přecenění ke konci roku se
nespočítá.

Kontrola ukáže také přijatý doklad s převzatým přeceněním, který zůstal v Kč.
U neověřeného přecenění je potřeba doložit původní zápis a částky v měně dokladu.

**Oprava:** měnu a kurz databáze nezná (POHODA je bere k různým datům i ručně), proto je oprava čte
z původního exportu z POHODY a spouští ji správce instalace z příkazové řádky:

```bash
php api/bin/repair-pohoda-foreign-purchases.php --all-pohoda                                   # přehled dotčených firem
php api/bin/repair-pohoda-foreign-purchases.php --supplier=12 --export=/cesta/12345678_2026.zip # nanečisto
php api/bin/repair-pohoda-foreign-purchases.php --supplier=12 --export=/cesta/12345678_2026.zip --commit
```

Export je tentýž ZIP (nebo rozbalený adresář), ze kterého se převádělo. K firmě se přiřadí podle IČO;
IČO každého souboru exportu i agenda a rok převodu, který doklad založil, musí sedět. Dvě firmy se
stejným IČO dostanou export jen výslovně přes `--supplier`.
Doklad dostane měnu a kurz z POHODY a jednu položku s částkou v měně. Když POHODA vyměřila daň jiným kurzem
(ke dni plnění), nese položka základ samovyměření v Kč z POHODY a poznámka dokladu to uvádí. Položka
„Rozdíl proti základu samovyměření (kurz)" zanikne. Přiznání DPH, kontrolní hlášení, deník, úhrady
a párování se nemění. Oprava doklady zapíše v transakci pod zámkem období a podání, porovná evidenci DPH,
saldokonto v Kč a peněžní deník před a po zápisu a doklad, kterému by se cokoli změnilo, vrátí a ukáže
ke kontrole. Nanečisto proběhne totéž a na konci se vrátí všechno.

**Jen ke kontrole:** doklad s odečtenou zálohou, se zápočtem nebo úhradou mimo evidenci, s úhradou bez
bankovního pohybu i pokladního dokladu (v měně by se úhrada přecenila kurzem dne úhrady), s dimenzí
přiřazenou položce, s tuzemskou daní dodavatele, se samovyměřením ve více sazbách nebo s kurzem, který
nedává Kč dokladu na haléř. Takový doklad zůstává v Kč,
měnu a kurz lze opravit ručně v detailu dokladu. Doklad v chráněném období (i podle data účetního zápisu) oprava nemění
([§ 126.12](#12612-opravneni-a-pojistky)).

## 126.12 Oprávnění a pojistky

- **Zobrazení a náhled opravy:** role s přístupem do účetnictví (čtení).
- **Oprava:** správce firmy nebo role se zápisem do účetnictví, jen v aplikaci. API token a MCP server
  kontroly jen čtou.
- **Chráněné období:** co oprava nesmí změnit, ukáže ve stavu **Chráněné období**. Záleží na tom, na co
  oprava sahá:
  - doplnění evidence úhrad ([§ 126.3](#1263-uhrady-faktur-bez-zaznamu-platby),
    [§ 126.8](#1268-prijate-doklady-uhrazene-bez-kryti)) nemění deník, DPH ani uhrazenou částku. Brání mu jen
    zámek účtování k datu a podané období DPH, uzavřené účetní období ne,
  - převod účtu na měnu, přepočet stavů výpisů a vazba DDKP na zálohu mění podklady deníku, uzávěrky nebo DPH.
    Brání jim uzavřené účetní období, období v uzávěrce a zámek účtování k datu, vazbě DDKP i podané období DPH.

  Opravit je jde po otevření období nebo posunu zámku
  ([§ 52.14.10](52_Ucetni_denik.md#521410-zamek-uctovani-k-datu)), jinak se opravují ručně.
- **Jedna transakce, auditní stopa:** každá oprava proběhne celá, nebo vůbec. Každou změnu i souhrn opravy
  zapíše do auditní stopy (`Systém → Log`). Opakované spuštění nic nezdvojí.
- **Souběh:** dvě opravy téže firmy neběží současně.

## 126.13 Příkazová řádka a MCP

Správce instalace spustí tytéž kontroly z příkazové řádky:

```bash
php api/bin/migration-data-check.php --all                     # nanečisto, všechny firmy s převodem
php api/bin/migration-data-check.php --supplier=12 --verbose   # nálezy jedné firmy
php api/bin/migration-data-check.php --supplier=12 --check=tax_document_advance_link --fix
php api/bin/migration-data-check.php --supplier=12 --check=foreign_bank_in_czk --option=include_uploaded --fix
```

Bez `--fix` nic nemění. S `--fix` doplní nejdřív chybějící kurzy ČNB pro přepočet počátečních stavů výpisů
v cizí měně (§ 126.18). Pojistky jsou stejné jako v aplikaci. AI asistent napojený přes MCP server čte
kontroly nástrojem `migration_data_checks` (přehled, nebo nálezy jedné kontroly); opravu nespustí.

## 126.14 Neurčený majetkový účet karty z POHODY

Kontrola hledá koncepty a zařazené karty s poznámkou z převodu o neurčeném majetkovém účtu.
Kontroluje také karty převzaté z POHODY, na nichž je účet majetku nebo účet oprávek uložený
na syntetice, ke které má firma v osnově analytiky.

Oprava hledá používané účty v deníku podle vazby na kartu nebo inventárního čísla. U převzatého
historického majetku používá také počáteční stavy. Při doplnění neurčeného majetkového účtu
podle počátečních stavů zohlední vstupní cenu s dřívějšími technickými zhodnoceními a účet oprávek.
Součet cen přiřazených karet smí počáteční stav majetkového účtu přesáhnout nejvýše o 1 Kč.
Náhled ukáže původní a navržené účty. Potvrzením opravíte účty na kartě a odstraníte vyřešenou
poznámku o neurčeném účtu. Existující zápisy o zařazení a odpisech musí odpovídat účtům na kartě po opravě.

Pokud nelze účet jednoznačně určit, jeho počáteční stav nestačí nebo zápisy používají jiné účty,
otevřete kartu a ověřte její účty proti původní evidenci POHODY.

## 126.15 Vydané doklady v cizí měně převzaté v Kč

Kontrola ukáže vydané faktury, zálohové faktury, dobropisy a daňové doklady k přijaté platbě z POHODY, které mají v poznámce
„doklad v EUR, převzat v Kč" (případně jinou měnu). Počet dokladů, které čekají na původní export,
najdete v detailu kontroly. Při novém převodu se drobné rozdíly zaokrouhlení ukládají jako částky
v Kč ze zdroje vedle částek v měně dokladu.
Doklady s datem vystavení i DUZP před začátkem účetnictví firma najde ve výpisu příkazu
pod označením „minulé období, ponecháno v Kč".

Opravu spouští správce instalace. Použijte původní ZIP z exportního nástroje nebo rozbalenou složku
agendy. IČO firmy, IČO souborů exportu a rok agendy musí odpovídat běhu převodu, který doklad založil.
Pokud skupina dokladů pochází z více agend, zadejte všechny odpovídající exporty opakováním volby `--export`.

```bash
php api/bin/repair-pohoda-foreign-issued.php --all-pohoda
php api/bin/repair-pohoda-foreign-issued.php --supplier=12 --export=/cesta/12345678_2026.zip
php api/bin/repair-pohoda-foreign-issued.php --supplier=12 --export=/cesta/12345678_2026.zip --commit
```

První příkaz vypíše dotčené doklady. Druhý provede celý zápis nanečisto a vrátí ho. Třetí potvrdí
převod dokladů, u kterých evidence DPH, kontrolní hlášení, saldokonto v Kč a peněžní deník zůstaly
stejné. Převod se zapisuje do auditní stopy. Volba `--quiet` vypíše jen souhrny.

Oprava převede úhradu z bankovního pohybu ve stejné měně jako doklad. U rozděleného pohybu
převede všechny jeho alokace společně a jejich součet dorovná na částku pohybu. Úhrady minulých
let a částku uhrazenou bez řádku úhrady přepočte poměrem k částce k úhradě. Převzaté účetní
zápisy v bance zůstanou stejné. Výpis u dokladu uvádí počet převedených úhrad, souhrn za firmu
ukazuje i důvody ruční kontroly a počet dokladů, u kterých chybí export. Při nesouladu plné úhrady
výpis uvede částku k úhradě i bankovní úhradu v měně dokladu.

Oprava podle MDB exportu umí doložit i uzávěrkové přecenění z POHODY. Pokud převod jeho
částku vykázal jako úhradu, oprava ji z uhrazené částky odebere. Původní přecenění ponechá
v deníku a zohlední je v korunovém saldu i při další úhradě. Doklad převzatý v Kč zůstává
v kontrole, dokud jej oprava nepřevede.

Zálohová faktura, konečná faktura a případný daňový doklad k přijaté platbě se ověřují společně.
U nedaňové zálohy se použije částka odpočtu v měně z exportu. Pokud export uvádí jen Kč, plný
odpočet převezme celkovou částku zálohy v její měně. Částečný odpočet se vypočte poměrem a musí
se zpětně shodovat na haléř s částkou v Kč. Pokud už je zálohová faktura ve správné měně, její
částky a úhrady zůstanou stejné.

Doklady v chráněném období se pouze ohlásí. Ke kontrole patří platby v Kč nebo v jiné měně
než doklad, zápočty, doklady odeslané z MyÚčta, upomínky, uložená PDF a položky OSS.
Původní export musí doložit vazbu daňového dokladu k přijaté platbě na zálohu. Pokud podklady
chybí, částky překračují toleranci, vznikl by nový návrh kurzového rozdílu nebo by se v účetních
výstupech změnil byť jen haléř v Kč, oprava vrátí převod celé skupiny.

## 126.16 Majetek pořízený v roce převodu bez zařazení na účet majetku

Kontrola hledá koncepty a zařazené karty majetku pořízeného od začátku účetnictví v MyÚčtu
do konce prvního účetního období. Kartu ohlásí, pokud v deníku chybí zápis s její pořizovací cenou
na účtu majetku (01x nebo 02x) a účet pořízení (04x) má otevřený zůstatek.

V detailu nálezu otevřete kartu a ověřte, která část zůstatku na účtu pořízení jí patří. Pokud je karta
zařazená, použijte akci **Vrátit do konceptu**. Poté kartu zařaďte a vyberte **Zaúčtovat zařazení (02x / 04x)**.
Kontrola zobrazuje nález a zůstatek účtu k ručnímu ověření.

## 126.17 Daňová evidence z POHODY bez pokladních dokladů nebo úhrad

**Co kontrola hledá:** firmu v daňové evidenci převedenou z agendy POHODY, u které převod nepřevzal
pokladní doklady (v historii převodů hláška „Pokladní doklad … nemá pokladnu, nepřevzat") nebo nenašel
úhrady z pokladny („Úhrada … v převedené pokladně není"). Hlásí vydané doklady uhrazené jen doplatkem
z převodu bez pohybu v bance nebo pokladně, přijaté doklady uhrazené v roce agendy úhradou mimo evidenci
a doklady, které POHODA uhradila pokladnou a v MyÚčtu je evidované úhrady nepokrývají.

**Proč na tom záleží:** peněžní deník počítá jen skutečné pohyby. Příjem uhrazený v hotovosti v něm bez
pokladního dokladu chybí, výdaj uhrazený mimo evidenci v něm je bez dokladu úhrady a otevřený doklad do něj
nevstoupí vůbec. Mění se tak základ daně z příjmů.

**Oprava:** kontrola jen hlásí, oprava potřebuje nový export agendy z POHODY (stejný rok, úplný export
včetně pokladny a pokladních dokladů). Správce instalace spustí opravný převod z příkazové řádky:

```bash
php api/bin/pohoda-relink.php --supplier=12 --zip=/cesta/export.zip --year=2026            # nanečisto
php api/bin/pohoda-relink.php --supplier=12 --zip=/cesta/export.zip --year=2026 --commit   # zápis
```

Opravný převod založí pokladnu z POHODY, převezme chybějící pokladní doklady a naváže z nich úhrady dokladů.
Krytí úhrady, které dřívější převod zapsal bez pohybu, sníží jen o část, kterou teď pokrývá navázaná nebo
v MyÚčtu zadaná úhrada. Krytí úhrady, kterou se navázat nepodařilo, zůstane a protokol vypíše úplný seznam
takových dokladů. U přijatého dokladu s navázanou částí úhrady a zbytkem krytí z dřívějšího převodu peněžní
deník počítá výdaj jen ve výši navázaných úhrad, protokol takové doklady vypíše zvlášť. Úhradu dokladu
uhrazeného mezitím úhradou zadanou v MyÚčtu nenaváže podruhé a vypíše ho. Úhrady POHODY jsou v Kč, k dokladům
v cizí měně je převod nenaváže a vypíše je k ručnímu navázání.

Doklady, výpisy a pokladní doklady zadané v MyÚčtu nechá beze změny. Má-li firma vlastní pokladnu, pokladna
POHODY se založí vedle ní a protokol na to upozorní. Pokladní doklady POHODY ode dne prvního zaúčtovaného
pokladního dokladu roku zadaného v MyÚčtu s tržbou, nákupem nebo úhradou dokladu nepřevezme a vypíše je.
Vklad, výběr ani počáteční stav pokladny tuto hranici neurčují.

Pokladní doklad s DPH do období DPH podaného v MyÚčtu převod nepřevezme a vypíše. Převezme ho až s volbou
`--allow-filed-vat`, potom podejte dodatečné přiznání a následné kontrolní hlášení. Do roku s dokončenou
roční uzávěrkou daňové evidence a za zámek dokladů převod nezapisuje. Opravný převod je jedna transakce:
když skončí chybou, nezapíše se nic.

## 126.18 Převzaté výpisy v cizí měně bez stavů

**Co kontrola hledá:** převzaté výpisy bankovního účtu v cizí měně, které nemají počáteční nebo konečný
stav, příjmy nebo výdaje. Převod je takhle nechal, když počáteční stav účtu v měně neuměl určit: chyběl
kurz ČNB k poslednímu dni před převáděným rokem, nebo starší převod daňové evidence přebral doklad
„Počáteční stav bankovního účtu“ jako pohyb prvního výpisu. Opakovaný převod existující výpisy nemění.

**Oprava:** stavy výpisů účtu v roce se spočtou od počátečního stavu v měně a příjmy a výdaje z pohybů
výpisů. Počáteční stav musí být jednoznačný: konečný stav výpisů téhož účtu v předchozím roce, pohyb
počátečního stavu na začátku roku (před ním je účet prázdný), nebo korunový počáteční stav analytiky 221
v deníku přepočtený kurzem ČNB posledního dne před obdobím, stejně jako při převodu. Pohyby ani deník se
nemění, každá oprava je v auditní stopě.

**Jen ke kontrole:** účet bez analytiky 221 i bez pohybu počátečního stavu, pohyby účtu na více
analytikách a chybějící kurz ČNB. Kurzy aplikace sama nestahuje; doplní je příkazová řádka
(`php api/bin/migration-data-check.php --supplier=ID --check=imported_foreign_statement_balances --fix`
nebo `php api/bin/backfill-cnb-rates.php --from=ROK --to=ROK --apply`). Výpisy v uzavřeném nebo
zamčeném období jsou ve stavu **Chráněné období**.

## 126.19 Role účtů po převodu osnovy

Některé účty vybírá aplikace sama podle role: PHM, servis vozidel, DPH na vstupu
a na výstupu, zúčtování DPH, DPH v režimu OSS, ostatní materiál a mzdové závazky
(sociální a zdravotní pojištění, daň ze závislé činnosti, srážky ze mzdy). Výchozí
účty jsou analytiky směrné osnovy MyÚčta, například PHM na 501.100 a sociální
pojištění na 336.100. Program, ze kterého převádíte, vede pod stejným číslem často
něco jiného (v Money S3 bývá na 501.100 drobný hmotný majetek a na 336.100 zdravotní
pojištění).

Krok osnovy převodu z Money S3, POHODY a PREMIER proto každou roli posoudí podle
názvu účtu ve zdroji. U DPH vezme v úvahu i převzaté předkontace po sazbách: účet,
na který zdroj účtuje daň na vstupu, nesmí nést DPH na výstupu. Když účet roli
neodpovídá:

- **Přesměruje roli**, jestliže zdroj prokazatelně vede roli na jiném účtu: jediný
  účet téže syntetiky, jehož název ve zdroji význam role nese (PHM na 501.600
  „Pohonné hmoty"), u DPH jediný účet převzatých předkontací po sazbách.
- **Vypne roli PHM nebo servisu vozidel**, když takový účet není. Náklad se pak
  zařadí podle druhu výdaje jako u firmy bez těchto analytik.
- **Ponechá a ohlásí** role předkontací a mezd, které vypnout nejde.

O každé takové roli zapíše převod varování do protokolu a uvede, kde roli nastavíte.
Roli, kterou si firma nastavila sama (jiný účet než výchozí, vlastní předkontace),
převod nemění. Opakovaný převod rozhodnutí neopakuje.

Kde role nastavíte:

| Role | Kde |
|---|---|
| PHM, servis vozidel | `Účetní nastavení → Role účtů` |
| DPH na vstupu a výstupu, zúčtování DPH, DPH OSS, ostatní materiál | `Účetní nastavení → Předkontace` |
| mzdové závazky | `Mzdy → Nastavení mezd → Předkontace mezd` |

Záložka **Role účtů** ukazuje u každé role účet, na který míří, odkud ho bere
(nastavení firmy, předkontace, výchozí účet) a zda jeho název roli odpovídá.
Firmy převedené dřív zkontroluje Diagnostika
([Řešení problémů](999_Reseni_problemu.md#9995611-diagnostika-hlasi-role-uctu-s-jinym-vyznamem)).

### Kontrola počátku zásob při převzetí způsobu A

1. Vyžádejte k jednomu dni inventurní soupis s množstvím a hodnotou podle
   skladů a karet, hlavní knihu po analytikách, seznam otevřených dodávek
   a původní podklady k odpočtu. Zvolte způsob v nastavení před prvními pohyby.
   Import účetního deníku sám nezapíná A ani neobnovuje skladové vrstvy FIFO.
2. Porovnejte rozsah zdrojových dat podle tabulky. Chybějící oceněný počátek
   převeďte jednou. Vylučte cizí zboží a prověřte záporné stavy a jednotky.
3. V **Kontrole způsobu A** porovnejte 112, 132 a 123 po analytikách.
   Pokud deník obsahuje například 4 400 Kč na 132 a sklad je prázdný,
   dohledávejte chybějící kartu a počátek. Nový nákup by zdvojil pořízení.
4. U každého nenulového 111, 131, 119, 139 nebo 389 doložte partnera, položku,
   zbývající množství a částku. Připojte přesně odpovídající převzatý zápis,
   pokud jej případ nabídne. Bez podkladů k řádku nelze z pouhého zůstatku
   vytvořit vazby na budoucí příjem nebo fakturu. Tyto případy evidujte
   samostatně a nechte posoudit účetní.
5. Uložte protokol, výstup kontroly a seznam ručně sledovaných případů.
   Při opakovaném převodu ověřte zachování párování, vedlejších nákladů
   a ocenění. Rok s nevyřešenými rozdíly ponechte otevřený.

| Zdroj | Co v cíli zkontrolovat |
|---|---|
| POHODA | Export zásob může přenést sklady, karty a oceněný počátek. Ověřte druh karty a datum účetní sestavy. |
| PREMIER | K deníku doplňte oceněnou skladovou evidenci zvlášť. Zkontrolujte, které roky čekají na kontrolu před uzavřením. |
| Money S3 | Porovnejte zápisy a doklady se samostatnou skladovou sestavou. Při opakování převodu zkontrolujte hlášení o chráněných fakturách a zápisech. Převod chrání také přímou spotřebu, položky pořízení, převzaté dohady, navázané zápisy k rozdílům a podklady pro vyrovnání odpočtu. Rozdíly porovnejte s originálem, aby se stejná operace nezaúčtovala podruhé. |
| ABRA Flexi | Prověřte převedené produkty a kladné počátky, chybějící sklady, nulové a záporné stavy a haléřové rozdíly. |
| Stereo NX | Ke kartám a skladům doplňte počáteční množství a hodnotu. |
| CSV nebo XLSX | Rozlište počáteční stav a historii. Import historie včetně vyrovnání dokončete před účinností prvního A. |
| MyÚčto | Pro kompletní převzetí firmy s vazbami použijte plný archiv. Samostatný profil ani výběr dokladů jej nenahradí. |

Při převodu uprostřed roku je nutný individuální postup včetně již zaúčtovaných
výdejů a oprav. Samotný import počátku nezajistí rekonstrukci celého roku.

## 126.20 Související kapitoly

- [Přechod z Money S3](106_Prechod_z_Money_S3.md)
- [Přechod z POHODY](107_Prechod_z_POHODY.md)
- [Přechod z ABRA Flexi](110_Prechod_z_ABRA_Flexi.md)
- [Faktura: konečná faktura k záloze](15_Faktura_editor.md#1543-konecna-faktura-k-zaloze-s-danovym-dokladem-jak-nezdvojit-dph)
- [Souběh se starým systémem](111_Soubeh_se_starym_systemem.md)
- [Měsíční kontrola: kontroly po převodu dat](62_Mesicni_kontrola.md#6269-kontroly-po-prevodu-dat) a [opakované interní doklady](52_Ucetni_denik.md#5214158-krok-za-krokem-opakovany-interni-doklad)
- [Řešení problémů](999_Reseni_problemu.md)
