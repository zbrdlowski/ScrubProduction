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

## Variabilný symbol

Export vyplňuje číslo objednávky do poľa **VS** v stĺpci **BS** hlavičky R01
(`C110_VariabilnySymbol`, 71. stĺpec). Rovnaké číslo je v poli objednávky
v stĺpci AH. Číslo zostáva vrátane prefixov a pomlčiek.

Ak má výsledná faktúra v OMEGE ako VS číslo faktúry, porovnajte VS najprv
na importovanej došlej objednávke a potom na faktúre vytvorenej z nej.
Nastavenie dopĺňania VS je v OMEGE cez **Fakturácia – Odoslané faktúry –
Možnosti – Nastavenie formulára**. Prázdny VS môže OMEGA doplniť podľa
nastavenia; export ho preto odovzdáva explicitne. Samotné správanie prevodu
objednávky na faktúru treba overiť v OMEGE.

Zdroj: [KROS – import a export od roku 2025](https://podpora.kros.sk/migration/faq/import-%C3%BAdajov-z-in%C3%A9ho-softv%C3%A9ru-pre-rok-2025),
[špecifikácia importných polí, list Fakturacia](https://ftpkros.sk/files/documents/general/omega/2025/FAQ/ImportExport_28_00_2025.xls).

## Zákaznícky seed

Seed je posledný použitý číselný kód zákazníka. Bežne ho nemeňte. Ak ho treba upraviť, zadáva sa celý kód, napríklad `M2602995`. Nasledujúci nový zákazník dostane ďalšie číslo. Seed sa nedá znížiť pod najvyšší už pridelený kód.

## DPH a ceny

- Slovensko používa typ `03` a sadzbu DPH 23 %.
- EÚ mimo Slovenska používa typ `OSSzd` a sadzbu cieľovej krajiny. Estónsko (`EE`) používa 24 %.
- Krajiny mimo EÚ používajú typ `15t`, dopravu `15s` a nulovú DPH.
- V položke R02 je množstvo samostatne a jednotková cena je bez DPH.
- Firemné objednávky majú v každej položke R02 vrátane dopravy v stĺpci BB (Oddiel KVDPH) hodnotu `A1`. Rozhoduje názov firmy alebo IČO vo fakturačnej adrese, rovnako ako pri ikonke budovy v objednávkach. Ostatné objednávky ponechávajú hodnotu `X`.
- Pri cudzej mene sa použije hrubá suma v EUR pred odpočítaním poplatkov a kurz zo spárovaného payoutu. Čisté Netto po poplatkoch nie je fakturovanou sumou.
- Chýbajúca mena bez payoutu už neznamená EUR. Payout s neplatným kurzom, chýbajúcou hrubou sumou, výplatnou menou inou ako EUR alebo rozpornými menami transakcie objednávku zablokuje.
- Oprava meny nemení už uložené sumy a kurzy nemenných balíkov.

## IČ DPH z eBay Reference Value

Ak má eBay objednávka v JSON položky vyplnené `eBay Reference Value`, export
uvedie túto hodnotu v poli **IČ DPH** dokladu, stĺpec **AW** hlavičky R01
(`C025_PartnerIDpreDPH`). Pravidlo platí pre všetky cieľové krajiny, napríklad
UK, Austráliu alebo Singapur, a nevyžaduje konkrétnu hodnotu `Tax Status`.
Prenesie sa celý identifikátor vrátane prefixu a medzier, napríklad
`GB 365 6085 76` alebo `ABN#64652016681`.

Hodnota sa hľadá vo všetkých aktívnych exportovaných položkách. Prednosť má
vyplnené pole priamo v JSON položky; pri staršom formáte sa použije rovnaké
pole v `_source_raw`. Prázdne hodnoty a zástupné hodnoty `-`, `--`, `N/A`
sa preskočia. Pri rozdielnych identifikátoroch medzi položkami sa vytvorenie
balíka zastaví s číslom objednávky na kontrolu.

Ak eBay referencia chýba, pole IČ DPH si zachová doterajšie plnenie.
Identifikátor sa ukladá samostatne od firemných údajov zákazníka; sadzby DPH,
celkové sumy a firemné zaradenie KVDPH sa určujú podľa existujúcich pravidiel.

Pravidlo platí pre nové balíky. Ich snímka uchová identifikátor aj pri neskoršej
zmene JSON objednávky. Staršie balíky bez tohto údaja zachovajú pôvodný obsah
poľa IČ DPH. Databázová migrácia nie je potrebná.

## Seat Cover prikúpený ku grafike

Pri upselle **Seatcover as on picture** sa za príslušnou grafikou vytvorí
samostatná položka Seat Cover s úplným popisom, colnými kódmi a účtom
`601/001`. Cena je **50 € za kus vrátane DPH**; základ DPH sa vypočíta
podľa cieľovej krajiny. Pre krajiny mimo EÚ je cena bez DPH 50 €.

Za každý upsell seat cover sa z príslušnej grafiky odpočíta 50 €.
Rozdelenie sa vykoná až po rozpočítaní zľavy alebo prepočte sumy na EUR,
takže upsell má vždy 50 € a súčet tovaru aj celková suma objednávky zostávajú
zachované. Pri dvoch kusoch sa oddelí 2 × 50 €.

Rozhoduje aktívna automatická položka s príznakom `SHOPTET_AUTO_SEATCOVER`.
Samostatne kúpené seat covery a poťahy v kompletných setoch sa týmto pravidlom
nemenia. Mid-Forks zostáva zahrnutý v grafike. Ak chýba príslušná grafika
alebo jej suma nestačí na odpočítanie upsellu, vytvorenie balíka skončí
s vysvetlením chyby, aby nevznikla nesprávna alebo záporná cena.

Rozdelenie sa uloží pri vytvorení nového balíka. Staršie nemenné balíky
neobsahujú pôvodné upsell metadáta, preto sa ich položky spätne nerozdeľujú.
Oprava estónskej sadzby sa uplatní aj pri novom stiahnutí staršieho balíka,
keďže sadzba sa určuje pri tvorbe TXT. Už stiahnuté súbory sa nemenia.
Databázová migrácia nie je potrebná.

## Technická inštalácia

Pri prvom nasadení musí správca spustiť databázový súbor `db/accounting_omega_exports.sql`.
Pre evidenciu zberných faktúr treba navyše spustiť
`db/accounting_omega_manual_invoices.sql`. Počiatočný posledný použitý
zákaznícky kód je `M2602995`.
