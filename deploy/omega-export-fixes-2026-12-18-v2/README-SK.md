# DarkScrub – OMEGA export – 18. 12. 2026 – v2

## Nasadenie

1. Zálohuj existujúci súbor `scripts/accounting/omega_export_helpers.php` na produkcii.
2. Nahraj obsah priečinka `upload/` do koreňa aplikácie DarkScrub a zachovaj adresárovú štruktúru. Prepisuje sa iba `scripts/accounting/omega_export_helpers.php`.
3. Databázová migrácia ani zmena konfigurácie nie sú potrebné.
4. Ak produkčný PHP OPcache nekontroluje zmeny súborov, obnov ho bežným spôsobom nasadenia.
5. Pri najbližšom plánovanom exporte skontroluj Estónsko (24 % DPH) a objednávku s upsell seat coverom: samostatná položka za 50 € vrátane DPH za kus a zníženie príslušnej grafiky o rovnakú sumu. Celková suma objednávky zostáva zachovaná.

## Nové vo verzii v2 – eBay IČ DPH

Táto verzia zahŕňa aj všetky opravy z predchádzajúceho balíka.

Ak eBay objednávka obsahuje `eBay Reference Value`, prenesie sa celý identifikátor do IČ DPH dokladu (R01, stĺpec AW). Platí pre ľubovoľnú krajinu, napríklad UK, Austráliu a Singapur. Na objednávke `25-15554-01611` bolo overené `GB 365 6085 76`; na dvoch austrálskych objednávkach `ABN#64652016681`.

Pole sa číta priamo z JSON položky alebo z `_source_raw`. Ak chýba, zachová sa pôvodné spracovanie. Sadzby DPH, sumy a firemné zaradenie sa naďalej určujú podľa existujúcich pravidiel. Rozdielne referencie medzi položkami vyvolajú chybu s číslom objednávky na kontrolu.

Prenos identifikátora platí pre NOVÉ balíky. Už uložené nemenné balíky bez tohto údaja zachovajú pôvodný obsah IČ DPH.

Nový test eBay identifikátorov, test upsellu, KVDPH a payout mien prešli. Výsledný TXT bol overený na troch reálnych objednávkach iba na čítanie, bez uloženia balíka alebo zmien do databázy.

## Obsah predchádzajúcej opravy

- Estónsko (EE): sadzba DPH 24 %.
- Upsell `SHOPTET_AUTO_SEATCOVER`: samostatný Seat Cover s úplným popisom, colnými kódmi, účtom 601/001 a DPH podľa krajiny. Cena 50 € za kus sa odpočíta z príslušnej grafiky až po rozpočítaní zľavy.
- Samostatne kúpené seat covery a poťahy v kompletných setoch si ponechávajú pôvodné spracovanie. Mid-Forks zostáva zahrnutý v grafike.
- Rozdelenie upsellu platí pre NOVÉ balíky. Už uložené nemenné balíky sa spätne nerozdeľujú.
- Sadzba Estónska sa opraví aj pri opätovnom stiahnutí staršieho balíka. Už stiahnuté TXT súbory sa nemenia.

## Variabilný symbol – zostáva na overenie v OMEGE

Export už zapisuje číslo objednávky do poľa BS (VS) v hlavičke R01. Balík nemení tento spôsob zápisu. Nová regresná kontrola v zdrojovom projekte ho overuje pre SHOPTET, EBAY aj CUSTOM.

Pri nesprávnom VS na výslednej faktúre porovnaj symbol najprv na importovanej došlej objednávke a potom na faktúre vytvorenej z nej. Nastavenie dopĺňania VS je v OMEGE cez Fakturácia – Odoslané faktúry – Možnosti – Nastavenie formulára. Zmena symbolu pri ďalšom spracovaní v OMEGE nie je týmto balíkom vyriešená.

## Overenie pred zabalením

Nové testy upsellu, DPH a VS prešli, rovnako súvisiace testy KVDPH, parsera, pracovných dní a payout mien. Kontrola 20 reálnych objednávok iba na čítanie potvrdila zachovanie celkových súm. Pôvodný test výberu starších CUSTOM objednávok zlyhával už pred úpravou a nesúvisí s týmto balíkom.

## Návrat

Obnov zálohu pôvodného PHP súboru. Podľa nastavenia servera obnov OPcache. Návrat súboru nemení už vytvorené exportné balíky.

