# OMEGA TXT export – návod pre účtovníctvo

Modul pripravuje dva prepojené súbory na import do OMEGY:

- `OMEGA_partneri_*.txt` – evidencia T04, zákazníci,
- `OMEGA_objednavky_*.txt` – evidencia T01, došlé objednávky a ich položky.

Oba súbory sú tabulátorové TXT v kódovaní Windows-1250. Neupravujte ich v Exceli.

## Bežný denný postup

1. Vyberte interval, v ktorom boli objednávky importované do Darkscrubu.
2. Ako **Deň spracovania** ponechajte deň, keď súbory pripravujete.
3. Kliknite na **Skontrolovať**.
4. Preverte pripravené, čakajúce a blokované objednávky. Objednávky, ktoré v tomto balíku nemajú ísť do OMEGY, odznačte.
5. Kliknite na **Vytvoriť nemenný balík**.
6. Z vytvoreného balíka stiahnite najprv **Zákazníci TXT** a potom **Objednávky TXT**.
7. Oba súbory importujte do OMEGY v rovnakom poradí.

Pole **Import objednávok od** sa predvolí na predchádzajúci pracovný deň.
Preskakujú sa víkendy, sviatky zo súboru `sviatky.php`, Veľký piatok,
Veľkonočný pondelok a schválené dovolenky označené **Company-wide holiday**.
Ak evidencia dovoleniek ešte nie je dostupná, použijú sa víkendy a sviatky.
Polia **Import objednávok do** a **Deň spracovania** zostávajú predvolené na dnešok.
Ručne zadaný dátum sa zachová.

## Zberné a manuálne faktúry

CUSTOM objednávky, ktoré účtovníctvo fakturuje ručne alebo spolu na jednej
zbernej faktúre, nevkladajte do falošného OMEGA balíka. Kliknite na
**Zberná faktúra**, vyberte zákazníka, zadajte číslo a dátum faktúry a označte
objednávky, ktoré faktúra obsahuje. Jedna zberná faktúra môže obsahovať iba
objednávky jedného zákazníka.

Objednávky sa nevymažú ani sa im nezmení cena. Prestanú sa iba ponúkať medzi
objednávkami na vytvorenie OMEGA TXT balíka. Platí to aj pre objednávky s nulovou
alebo symbolickou cenou.

V **Histórii zberných faktúr** možno faktúru otvoriť a omylom označenú
objednávku tlačidlom **Vrátiť** znovu zaradiť do ponuky OMEGA exportu.

## Čo znamenajú karty

- **Pripravené objednávky** – majú všetky potrebné údaje a môžu ísť do balíka.
- **Čakajú na payout** – eBay objednávky v cudzej alebo neznámej mene, ku ktorým k zvolenému koncovému dátumu chýba payout.
- **Neexportované Custom** – všetky zákazkové objednávky, ktoré ešte neboli zaradené do žiadneho nemenného balíka.
- **Blokované chybou dát** – objednávky s chýbajúcou alebo neplatnou fakturovanou sumou či iným povinným údajom.

## Ako sa objednávky vyberajú

- **Shoptet** – objednávky importované vo zvolenom intervale.
- **eBay v EUR** – objednávky importované vo zvolenom intervale.
- **eBay v inej alebo neznámej mene** – skutočnú menu overuje payout aj pri prázdnej alebo nesprávnej mene objednávky. Vyberú sa nové objednávky s už dostupným payoutom (aj zo skoršieho dátumu) a staršie objednávky s payoutom importovaným vo zvolenom intervale. Payouty po koncovom dátume sa nezohľadnia.
- **Custom** – všetky výrobné objednávky so zdrojom CUSTOM, ktoré ešte neboli zaradené do žiadneho nemenného balíka. Dátum ich pridania výber neobmedzuje.

Objednávka bez kladnej fakturovanej sumy sa zobrazí ako blokovaná a do balíka sa nezaradí.

## Nemenný balík

Balík je nemenná snímka vybraných objednávok. Opakované stiahnutie nemení zákaznícke kódy ani obsah. Jedna výrobná objednávka môže byť zaradená iba do jedného balíka.

História balíkov ukazuje, či už boli súbory zákazníkov a objednávok stiahnuté. Starší balík môžete kedykoľvek otvoriť a stiahnuť znova.

Oprava Oddielu KVDPH sa uplatní aj pri opätovnom stiahnutí staršieho balíka podľa firemných údajov uložených v jeho snímke. Už stiahnuté TXT súbory sa spätne nemenia. Kvôli tejto úprave netreba vytvárať nový balík ani spúšťať databázovú migráciu.

## Zákaznícky seed

Seed je posledný použitý číselný kód zákazníka. Bežne ho nemeňte. Ak ho treba upraviť, zadáva sa celý kód, napríklad `M2602995`. Nasledujúci nový zákazník dostane ďalšie číslo. Seed sa nedá znížiť pod najvyšší už pridelený kód.

## DPH a ceny

- Slovensko používa typ `03` a sadzbu DPH 23 %.
- EÚ mimo Slovenska používa typ `OSSzd` a sadzbu cieľovej krajiny.
- Krajiny mimo EÚ používajú typ `15t`, dopravu `15s` a nulovú DPH.
- V položke R02 je množstvo samostatne a jednotková cena je bez DPH.
- Firemné objednávky majú v každej položke R02 vrátane dopravy v stĺpci BB (Oddiel KVDPH) hodnotu `A1`. Rozhoduje názov firmy alebo IČO vo fakturačnej adrese, rovnako ako pri ikonke budovy v objednávkach. Ostatné objednávky ponechávajú hodnotu `X`.
- Pri cudzej mene sa použije hrubá suma v EUR pred odpočítaním poplatkov a kurz zo spárovaného payoutu. Čisté Netto po poplatkoch nie je fakturovanou sumou.
- Chýbajúca mena bez payoutu už neznamená EUR. Payout s neplatným kurzom, chýbajúcou hrubou sumou, výplatnou menou inou ako EUR alebo rozpornými menami transakcie objednávku zablokuje.
- Oprava meny nemení už uložené sumy a kurzy nemenných balíkov.

## Technická inštalácia

Pri prvom nasadení musí správca spustiť databázový súbor `db/accounting_omega_exports.sql`.
Pre evidenciu zberných faktúr treba navyše spustiť
`db/accounting_omega_manual_invoices.sql`. Počiatočný posledný použitý
zákaznícky kód je `M2602995`.
