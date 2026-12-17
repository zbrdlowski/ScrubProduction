# Shoptet → Darkscrub: Apps Script a katalóg stĺpcov

Upravený skript: [darkscrub_import_spec.js](../scripts/google_apps_script/darkscrub_import_spec.js).
Je určený na vloženie do existujúceho Google Apps Script projektu pri tabuľke.
Výstup zostáva v hárku `DARKSCRUB_IMPORT` s pôvodnými 64 stĺpcami.

## Čo ukázala kontrola

Priložený pôvodný skript už čítal stĺpce podľa názvov: `readObjectsFromSheet_()`
zostavil objekt z prvého riadka a mapovanie používalo napríklad `val_(r, 'itemCode')`.
Číselný index pri párovaní hlavičky s jej bunkou je v poriadku; nie je to pevná pozícia
poľa v exporte. Aj pôvodný skript v lokálnom teste správne spracoval dodané surové CSV
so všetkými 105 stĺpcami. Samotné pridanie dvoch stĺpcov sa ako príčina chyby nepotvrdilo.

Príčinou môže byť vloženie dát pod starý prvý riadok alebo iná verzia skriptu v Google Sheets.
Živá tabuľka a nasadená verzia neboli k dispozícii, preto presnú príčinu nemožno potvrdiť.
Ak hlavička zostane stará, skript nevie spoľahlivo určiť, čo znamenajú posunuté hodnoty.
Nové kontroly zachytia chýbajúce či duplicitné hlavičky a vyplnené bunky bez hlavičky.
Neodhalia každý prípad starej hlavičky, ak má rovnaký počet stĺpcov a platné názvy.

## Nasadenie a každodenné použitie

1. V existujúcom Apps Script projekte nahraď obsah pôvodného skriptu celým obsahom
   nového súboru a ulož ho. Nepridávaj druhú kópiu rovnakých funkcií vedľa pôvodnej.
2. Pri každom novom exporte nahraď celý obsah hárka `SHOPTET_RAW`
   surovým CSV od bunky A1, **vrátane jeho aktuálneho prvého riadka s názvami stĺpcov**.
   Odstráň staré dáta v tomto hárku aj za hranicami nového exportu, aby nezostali staré riadky
   alebo hlavičky. Nemaž `itemHsCode` ani `graphics-parts-versions`.
3. Zabezpeč, aby sa CSV rozdelilo do samostatných stĺpcov. Dodaná vzorka používa čiarku
   ako oddeľovač, úvodzovky na ohraničenie textu a desatinnú čiarku vo vnútri hodnôt.
   Čísla objednávok, telefóny, PSČ a kódy položiek importuj ako text, aby Sheets nezmenil
   ich obsah. Skript číta zobrazené hodnoty a nedokáže obnoviť nuly stratené pri importe.
4. Zachovaj existujúci hárok `COUNTRIES` s mapovaním krajín.
   Obnov tabuľku, ak sa menu nezobrazuje, a spusti
   `Scrub Scripts → Generate unified import`.
5. Exportuj hárok `DARKSCRUB_IMPORT` ako CSV obvyklým spôsobom.
   Skript stále spracúva aj údaje v `EBAY_RAW` a `MX_RAW`,
   ak sú tieto hárky prítomné a obsahujú dáta.

## Správanie novej verzie

- Poradie vstupných stĺpcov môže byť ľubovoľné. Pridané pomenované stĺpce sa zachovajú
  v `source_raw_json`, aj keď ich skript ešte nepozná.
- Hlavičky tolerujú BOM, medzery na okrajoch, úvodzovky a rozdiel vo veľkosti písmen.
  Pevné poradie má iba výstupný import, pretože je súčasťou jeho formátu.
- Povinné názvy hlavičiek pre Shoptet sú `code`, `date`, `itemName`, `itemAmount`, `itemCode`.
  To neznamená povinné vyplnenie každej bunky; prázdne SKU na doprave či platbe ostáva podporované.
  Ostatné vstupné stĺpce sú voliteľné.
- Duplicitné názvy po očistení a zjednotení veľkosti písmen vyvolajú chybu.
  Úplne prázdny nepomenovaný stĺpec je prípustný. Nepomenovaný stĺpec s údajom vyvolá chybu
  s číslom riadka a stĺpca.
- Kontrola a mapovanie všetkých vstupov prebehnú pred vymazaním výstupu.
  Chyba pri čítaní alebo mapovaní preto ponechá predchádzajúci import.
  Toto nie je transakčná záruka pri zlyhaní samotného zápisu do Sheets.
- Neprázdne `graphics-parts-versions` sa ukladajú aj do `options_json`.
  `itemHsCode` a ostatné nemapované polia zostávajú v `source_raw_json`.
- eBay podporuje pôvodné názvy `Post to ...` / `postcode` aj názvy `Ship To ...` / `Zip`
  z exportu zo 16. 11. 2026. Pri súčasnom výskyte oboch názvov má prednosť prvý neprázdny
  pôvodný názov. Mapovanie MX Locker, krajín, číslovanie riadkov a poznámky MX Locker ostávajú zachované.
- Textový formát telefónov, PSČ a sledovacích čísel sa nastavuje pred zápisom výstupu.
  Úvodné nuly stratené už pri importe do RAW hárka však nie je možné spätne obnoviť.

## Katalóg prebytočných polí

Podklad: `Y:\ORDERS_DOWNLOAD\2026\NOV\13\shoptet_raw.csv`
a referenčný `Darkscrub.csv` v rovnakom priečinku.
Vzorka obsahuje 13 dátových riadkov a 105 vstupných stĺpcov.
Dva nižšie uvedené stĺpce chýbali v `source_raw_json` referenčného importu.
Čísla stĺpcov sú iba informácia o tejto vzorke, skript ich nepoužíva.

### Dva doteraz ručne odstraňované stĺpce

| Názov | Stĺpec vo vzorke | Vyplnené riadky | Uloženie v novej verzii | Význam a budúce použitie |
| --- | ---: | ---: | --- | --- |
| `itemHsCode` | 67 | 0 / 13 | `source_raw_json.itemHsCode` | Podľa názvu HS kód položky. Možné budúce použitie pri colných údajoch. Typ a formát reálnych hodnôt treba potvrdiť na neprázdnom exporte; uchovávať ako text. |
| `graphics-parts-versions` | 70 | 0 / 13 | `source_raw_json["graphics-parts-versions"]` a pri neprázdnej hodnote aj `options_json["graphics-parts-versions"]` | Pole verzie alebo výberu dielov grafiky. Konkrétne prípustné hodnoty vzorka neobsahuje. Hodnota sa zachová bez rozdeľovania a bez odvodzovania výrobných pravidiel. |

Prázdna hodnota vo vzorke neznamená, že stĺpec bude vždy prázdny.
V teste sa použila výslovne syntetická hodnota `Full kit`
na overenie prenosu `graphics-parts-versions`;
nejde o potvrdenú hodnotu zo Shoptetu.

### Ďalšie polia bez samostatného mapovania v generátore

Tieto polia už boli v pôvodnom `source_raw_json`.
Nová verzia ich naďalej uchováva pod rovnakými názvami.
Význam nižšie je odvodený z názvov polí a dostupných hodnôt,
nie z dodanej dokumentácie schémy Shoptetu.

| Názov | Stĺpec vo vzorke | Vyplnené riadky | Pozorované hodnoty / možné použitie |
| --- | ---: | ---: | --- |
| `customerIdentificationNumber` | 17 | 0 / 13 | Dodatočný identifikátor zákazníka; presný význam treba potvrdiť. |
| `deliveryVatId` | 20 | 0 / 13 | Daňový identifikátor na doručovacej adrese. |
| `varchar1` | 30 | 0 / 13 | Vlastné krátke textové pole; význam závisí od konfigurácie exportu. |
| `varchar2` | 31 | 0 / 13 | Vlastné krátke textové pole. |
| `varchar3` | 32 | 0 / 13 | Vlastné krátke textové pole. |
| `text1` | 33 | 0 / 13 | Vlastné textové pole. |
| `text2` | 34 | 0 / 13 | Vlastné textové pole. |
| `text3` | 35 | 0 / 13 | Vlastné textové pole. |
| `itemUnitPriceVat` | 54 | 13 / 13 | Všetky hodnoty `0,00`; DPH jednotkovej ceny. |
| `itemTotalPriceVat` | 58 | 13 / 13 | Všetky hodnoty `0,00`; DPH celkovej ceny položky. |
| `itemUnitDiscountPriceWithVat` | 62 | 13 / 13 | Pozorované hodnoty od `0,00` do `227,40`; podľa názvu jednotková zľavnená cena s DPH. |
| `itemUnitDiscountPriceWithoutVat` | 63 | 13 / 13 | Pozorované hodnoty od `0,00` do `227,40`; podľa názvu jednotková zľavnená cena bez DPH. |
| `billVatIdValidationStatus` | 66 | 0 / 13 | Stav validácie fakturačného daňového identifikátora; možné hodnoty zatiaľ neznáme. |

Pôvodný generátor nemal osobitné mapovanie pre 15 z 105 polí.
Nová verzia pridáva `graphics-parts-versions` medzi produktové voľby.
Zvyšných 14 polí sa uchováva v surovom JSON; žiadne z nich netreba z CSV odstrániť.

### Ako tieto údaje použiť neskôr

V Apps Scripte je dostupné:

```javascript
const graphicsVersion = val_(r, 'graphics-parts-versions');
const hsCode = val_(r, 'itemHsCode');
```

Zo vzniknutého importného riadka:

```javascript
const raw = JSON.parse(importRow.source_raw_json || '{}');
const graphicsVersion = raw['graphics-parts-versions'] || '';
const hsCode = raw.itemHsCode || '';
```

Ak má ďalší nový stĺpec patriť medzi produktové voľby, stačí jeho názov doplniť do
`SHOPTET_OPTION_FIELDS`. Bez tejto úpravy bude stále zachovaný v `source_raw_json`.

Existujúci PHP importér `scripts/import_darkscrub_unified.php` uchováva
celý raw objekt pod `options_json._source_raw` a niektoré jeho polia
kopíruje aj na najvyššiu úroveň volieb. Samotná prítomnosť hodnoty
neznamená, že už existuje výrobná logika alebo ovládací prvok pre dané pole.

## Overenie

Pri pôvodnej úprave Shoptet lokálne prešlo 16 regresných testov v
[tests/darkscrub_import_spec_test.js](../tests/darkscrub_import_spec_test.js), vrátane:

- 25 rôznych poradí stĺpcov a vloženia nového stĺpca na začiatok, do stredu i na koniec;
- starších exportov bez dvoch nových polí;
- neprázdnych syntetických hodnôt oboch nových polí a zachovania neznámych polí;
- chýbajúcich, duplicitných, nesprávne rozdelených a prázdnych hlavičiek;
- zachovania posledného výstupu pri chybe vstupu;
- porovnania eBay a MX Locker s pôvodným skriptom;
- všetkých 13 riadkov referenčného CSV a celého obráteného poradia reálnych stĺpcov.

Hodnoty všetkých 64 výstupných polí sa porovnali.
Pri telefóne test zohľadňuje apostrof používaný Sheets na označenie textu.
Pri čase zohľadňuje zobrazenie hodiny bez úvodnej nuly (`04:55:13` / `4:55:13`).
JSON sa porovnáva podľa kľúčov a hodnôt. Jediným zámerným rozdielom reálnej vzorky
sú dva nové prázdne kľúče v `source_raw_json`.

Testy používajú lokálnu náhradu rozhrania SpreadsheetApp.
Nový skript zatiaľ nebol nasadený ani spustený v živej Google tabuľke.

Spustenie bez súkromných CSV:

```powershell
node tests/darkscrub_import_spec_test.js
```

Spustenie aj s dodanými referenciami:

```powershell
node tests/darkscrub_import_spec_test.js --raw 'Y:\ORDERS_DOWNLOAD\2026\NOV\13\shoptet_raw.csv' --expected 'Y:\ORDERS_DOWNLOAD\2026\NOV\13\Darkscrub.csv' --original 'C:\Users\PC\OneDrive\Desktop\darkscrub_import_spec.js'
```

## Oprava eBay kontaktov zo 16. 11. 2026

V `Y:\ORDERS_DOWNLOAD\2026\NOV\16\Darkscrubfix.csv` bolo 37 položiek:
3 Shoptet a 34 eBay položiek patriacich k 33 rôznym eBay objednávkam.
Všetkým 34 eBay riadkom chýbali vo výsledných stĺpcoch `phone`, `bill_zip`
a `delivery_zip` hodnoty, hoci všetky boli zachované v `source_raw_json`.

Príčinou sú odlišné názvy hlavičiek exportu, nie poradie stĺpcov.
Oprava v Apps Scripte podporuje tieto dvojice:

| Pôvodný názov | Alternatívny názov z dnešného CSV | Výstup |
| --- | --- | --- |
| `Post to phone` | `Ship To Phone` | `phone` |
| `Buyer postcode` | `Buyer Zip` | `bill_zip` |
| `Post to postcode` | `Ship To Zip` | `delivery_zip` |
| `Post to name` | `Ship To Name` | `delivery_name` |
| `Post to address 1` | `Ship To Address 1` | prvá časť `delivery_street` |
| `Post to address 2` | `Ship To Address 2` | druhá časť `delivery_street` |
| `Post to city` | `Ship To City` | `delivery_city` |
| `Post to country` | `Ship To Country` | `delivery_country` cez existujúci hárok `COUNTRIES` |
| `Postage and packaging` | `Shipping And Handling` | `shipping_price` |
| `Delivery service` | `Shipping Service` | `shipping_method` |

Pri prázdnej hodnote pod pôvodným názvom sa použije alternatíva.
Hlavičky naďalej ignorujú rozdiel vo veľkosti písmen a poradie stĺpcov.
Pôvodný raw JSON sa uchová bez premenovania alebo dopĺňania aliasových kľúčov.
PSČ položky (`Item Zip Code`) ani daňové PSČ (`Tax Zip`) sa nepoužijú ako náhrada adresy zákazníka.

Aktuálne prešlo 25 testov vrátane reálnej vzorky, starého i nového eBay formátu,
prázdnych aliasov, úvodných núl, alfanumerických PSČ a formátovania pred zápisom.
Test zároveň preukázal, že pôvodný skript na tejto vzorke stráca všetky tri kontaktné polia.

Spustenie celej kontroly s oboma reálnymi vzorkami:

```powershell
node tests/darkscrub_import_spec_test.js --raw 'Y:\ORDERS_DOWNLOAD\2026\NOV\13\shoptet_raw.csv' --expected 'Y:\ORDERS_DOWNLOAD\2026\NOV\13\Darkscrub.csv' --original 'C:\Users\PC\OneDrive\Desktop\darkscrub_import_spec.js' --ebay-unified 'Y:\ORDERS_DOWNLOAD\2026\NOV\16\Darkscrubfix.csv'
```

Nahraď existujúci Apps Script opraveným súborom a vygeneruj nový `DARKSCRUB_IMPORT`
z pôvodného `EBAY_RAW` s celou hlavičkou. Živý Apps Script a databáza sa pri tejto oprave nemenili.

### Už importované objednávky

Zmena generátora sama nedoplní údaje v už uložených objednávkach.
Režim `skip` v `scripts/import_darkscrub_unified.php` ich preskočí.
Režim `update` obnovuje aj položky (vrátane volania `oi_delete_items_for_order`),
preto ho nepoužívaj iba na opravu kontaktov v rozpracovaných objednávkach.
Na tieto objednávky treba samostatné cielené doplnenie adries a telefónov z uchovaného raw JSON;
taká databázová oprava sa v tomto kroku nevykonala.

## Oprava dolárových mien zo 17. 12. 2026

Generátor eBay objednávok rozpoznáva samotný znak `$` podľa krajiny kupujúceho
(`Buyer Country`). Používa existujúci hárok `COUNTRIES`; podporované bežné názvy
krajín, dvojpísmenové a trojpísmenové kódy fungujú aj bez neho. Ak krajina
kupujúceho chýba, použije `Post to country` alebo `Ship To Country`.

| Krajina | Mena pri samotnom `$` |
| --- | --- |
| USA | USD |
| Austrália | AUD |
| Kanada | CAD |
| Nový Zéland | NZD |
| Singapur | SGD |
| Hongkong | HKD |
| Ostatné krajiny alebo chýbajúca krajina | USD |

Výslovná mena v cene má prednosť pred krajinou: `US$`, `A$`/`AU$`,
`C$`/`CA$`, `NZ$`, `S$`/`SG$`, `HK$` a ISO označenia USD, AUD, CAD,
NZD, SGD, HKD, EUR a GBP. Naďalej fungujú symboly `€` a `£`.
Pri číselných sumách sa odstráni aj označenie meny, napríklad `A$269.90`
sa uloží ako mena `AUD` a suma `269.90`. Cena bez symbolu či označenia meny
sa samotnou krajinou nedopĺňa.

Krajina pri samotnom `$` je dohodnutý odhad, nie dôkaz meny transakcie:
zákazník môže nakúpiť v inej mene. Výslovné označenie meny preto vždy vyhráva.
Kontrola 36 objednávok z balíka 67 sa zhodovala s payoutmi pri 35 objednávkach.
Výnimka `03-15571-98493` má kupujúceho z Kanady, ale payout v USD; samotný `$`
sa v generátore podľa krajiny vyhodnotí ako CAD. Darkscrub následne použije
skutočnú menu USD z payoutu podľa pravidiel nižšie; krajina sama menu neurčí.

V Google Apps Scripte nahraď existujúci skript obsahom
`scripts/google_apps_script/darkscrub_import_spec.js`, ulož ho a znovu
vygeneruj `DARKSCRUB_IMPORT` z pôvodného `EBAY_RAW`.
Zmena generátora opravuje nové generovanie. Doplnenie meny existujúcich
objednávok rieši serverová oprava nižšie; uložené nemenné OMEGA balíky
zostávajú zachované.

Overenie: `node tests/darkscrub_import_spec_test.js` — 27 testov vrátane
pôvodnej chyby `$269.90`, krajiny kupujúceho a doručenia, slovníka krajín,
výslovných mien a zachovania číselných súm.

### Serverové overenie meny z payoutu

Darkscrub používa `transaction_currency` z transakcie typu `ORDER` ako
potvrdenie pôvodnej meny. Kanada preto neznamená CAD, ak payout uvádza USD.
Refundácie sa na určenie meny nepoužívajú. Pomocné položkové riadky s
prázdnou menou alebo `--` sa pri určení meny preskočia; rozhoduje riadok
platby. Bez platnej meny alebo pri rozporných menách sa mena neprepisuje. Payout už priradený inej objednávke sa nepoužije.

- Pri importe payoutu sa opravia meny jeho spárovaných eBay objednávok.
  Platí to aj pre opakovaný a prekrývajúci sa report, pričom sa použijú
  už uložené platobné údaje.
- Pri vytvorení alebo aktualizácii objednávky sa preverí aj skorší payout
  podľa ID, externého čísla alebo čísla objednávky. Import v režime `skip`
  ponechá existujúcu objednávku bez zmeny.
- Mení sa iba `orders.currency`. Suma `orders.total`, položky, výrobný stav,
  ručné finančné úpravy v EUR a uložené OMEGA balíky zostávajú zachované.
- OMEGA preverí payout aj pri historickej chýbajúcej či nesprávnej mene
  objednávky. Pri cudzej mene použije hrubú sumu v EUR a príslušný kurz.
  Neznáma mena bez payoutu čaká; neplatný prepočet je blokovaný.

Na server nahraď tieto súbory spolu:

- `scripts/accounting/payout_order_currency.php` (nový helper),
- `scripts/accounting/import_payout.php`,
- `scripts/accounting/omega_export_helpers.php`,
- `scripts/order_import_lib.php`,
- `includes/accounting_omega_export.php`.

Pre hromadné doplnenie mien z už uložených payoutov nahraj tiež
`scripts/maintenance/sync_ebay_payout_currencies.php`. Bez parametra `--apply`
vypíše iba náhľad a databázu nemení. Nepotrebuje migráciu schémy.

```sh
php scripts/maintenance/sync_ebay_payout_currencies.php
php scripts/maintenance/sync_ebay_payout_currencies.php --apply
```

Kontrolu alebo opravu možno obmedziť parametrom `--order=03-15571-98493`.
Príkaz je opakovateľný, zhodné meny nemení. Staré nemenné OMEGA balíky
neopravuje; ich opätovné stiahnutie vráti pôvodne uložené sumy.

Overenie serverovej opravy:
`php tests/accounting_payout_currency_test.php` a
`php tests/accounting_payout_matching_test.php`. Regresné scenáre zahŕňajú
Kanadu s USD, chýbajúcu menu, skorší aj neskorší payout, opakovaný report,
konflikt mien, chybný kurz, iný zdroj objednávky a zachovanie finančných úprav
aj historických exportov.
