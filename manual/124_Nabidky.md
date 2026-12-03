# 124. Nabídky

> V sekci **Prodej → Nabídky** vytvoříte cenový návrh, odešlete jej jako PDF a z přijatého rozsahu vytvoříte fakturu, zálohovou fakturu nebo prodejní objednávku.

Nabídky jsou součástí [licence účetnictví](104_Licence_a_aktivace.md) a jsou dostupné také během zkušební doby.

## 124.1 Vytvoření nabídky

1. Zvolte **Nová nabídka**. Vyplňte předmět, odběratele a platnost. Podle potřeby přiřaďte zakázku a nastavte měnu a jazyk.
2. Do obsahu nabídky přidejte libovolně pojmenované sekce. Typ **Zahrnuto v ceně** vstupuje do základní ceny. **Volitelné** sekce mají vlastní mezisoučet. Typ **Informace** slouží pro text, například úvod, harmonogram nebo podmínky.
3. Do cenové sekce přidejte položky typu **Zboží nebo výrobek**, **Práce nebo služba** nebo **Materiál**. U položky vyplňte popis, množství, jednotku, cenu, slevu a DPH. Položku můžete napsat ručně nebo převzít z dostupného katalogu či ceníku. Karta služby umožňuje pracovat s opakovaně používanými sazbami a nemá zásobu.
4. Text upravte ve vizuálním editoru nebo přepněte na **Markdown**. Sekce lze přejmenovat a přesunout šipkami. Potom nabídku uložte.

Se zapnutou volbou **Používat interní štítky** (viz [§ 96.16.15](96_Nastaveni.md#961615-interni-stitky)) vyplníte u nové nabídky pole **Štítky**. Nabízejí se štítky s kategorií **Nabídky**. U uložené nabídky v libovolném stavu je upravíte odkazem **Upravit štítky** pod hlavičkou. Štítky nejsou součástí obsahu nabídky, a proto jejich změna nevytváří novou verzi a do PDF se nedostanou. V přehledu nabídek filtrujete podle štítků vedle stavu, hledání najde nabídku i podle části názvu štítku.

Na detailu klienta najdete pod zakázkami přehled jeho posledních nabídek. Odtud otevřete konkrétní nabídku, celý seznam klienta nebo založíte novou. V přehledu **Prodej → Nabídky** můžete filtr **Odběratel** změnit nebo vymazat.

## 124.2 Obrázky, PDF a odeslání

Po uložení nahrajte soubory v části **Obrázky a přílohy**. Zvolte způsob použití:

- **Obrázek do textu** vyberete v editoru sekce pomocí **Vložit obrázek**.
- **Připojit stránky k PDF** doplní stránky přílohy na konec PDF nabídky.
- **Samostatná příloha e-mailu** odejde spolu s nabídkou jako samostatný soubor.
- **Interní soubor** zůstane u nabídky v aplikaci.

V **Náhledu PDF nabídky** zkontrolujte výsledek a použijte **Odeslat klientovi**. Dialog zobrazí příjemce, předmět, text zprávy a přílohy. Po odeslání najdete přesné PDF a výsledek odeslání v historii. Změny odeslaného obsahu začněte tlačítkem **Vytvořit další verzi**. Předchozí znění je dostupné v seznamu verzí.

## 124.3 Přijetí a fakturace

Jakmile klient odpoví, zvolte vedle označení stavu **Změnit stav** a zaznamenejte přijetí nebo odmítnutí. Při přijetí zaškrtněte volitelné sekce, které si klient objednal. Telefonát, odpověď e-mailem nebo interní poznámku lze doplnit v historii.

Pokud jste nabídku omylem stáhli, zvolte **Změnit stav → Obnovit nabídku**. Rozpracovaná nabídka se vrátí do konceptu. Odeslaná nabídka se obnoví se stejnou platností a verzí. Stažení i obnovení zůstanou v historii.

Chybně zaznamenanou odpověď opravíte přes **Změnit stav → Znovu otevřít nabídku**, pokud k ní zatím není navázaný doklad ani prodejní objednávka. Potom zaznamenejte správnou odpověď. Pokud blokuje změnu navázaný koncept, odstraňte ho v detailu dokladu nebo objednávky.

Z přijaté nabídky lze vytvořit **vydanou fakturu** nebo **zálohovou fakturu**. Ve výběru ponechte vše, nebo označte jednotlivé sekce, položky a množství. U zálohy lze zadat celou cenu výběru, procento nebo pevnou částku. MyÚčto otevře koncept dokladu k úpravě nebo vystavení.

Přehled na nabídce ukazuje vyfakturované plnění, množství v konceptech a zbývající část. Vystavené a uhrazené zálohy se zobrazují zvlášť. Odpočet zálohy při vyúčtování upravuje platbu podle faktury, vyfakturované plnění se v přehledu počítá jednou.

Máte-li zapnutý sklad a odpovídající oprávnění, můžete z přijaté nabídky vytvořit koncept **prodejní objednávky**. Rezervace zboží se provádí až při potvrzení objednávky. Podrobnosti najdete v kapitole [Sklad](37_Sklad.md#371214-prodejni-objednavky-a-tvrde-rezervace).
