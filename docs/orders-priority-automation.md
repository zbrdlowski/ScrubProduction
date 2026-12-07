# Orders: automatický Deadline po 7 pracovných dňoch

Cron sleduje položky produkčných objednávok z `index.php?page=orders`. Ak sa počas
7 pracovných dní nezmenil status **žiadnej nevylúčenej položky** objednávky, nastaví
`orders.priority = 10` (Deadline) a `orders.priority_date` na najbližší pracovný deň
po dni spustenia. Stačí zmena jednej sledovanej položky a lehota začína znova.
Zmeny názvu, poznámky, ceny alebo rovnaká hodnota uloženého statusu lehotu neobnovia.

Pracovné dni sú pondelok až piatok okrem sviatkov zo súboru `sviatky.php` v koreni
projektu. Súbor používa formát `DD-MM`; rovnaký kalendár sa použije na sedemdňovú
lehotu aj nový Deadline. Nepridávajú sa ďalšie sviatky ani firemné dovolenky mimo
tohto súboru. Deň zmeny sa nepočíta a zachová sa čas zmeny: napríklad zmena vo štvrtok
26. 11. 2026 o 10:00 dosiahne sedem pracovných dní v pondelok 7. 12. o 10:00;
Deadline bude 8. 12. Výpočet používa databázový čas `NOW()`.

## Výnimky a ochrana ručných nastavení

Vynechajú sa objednávky s `status_override != 0` a celkovými statusmi:

- `READY_TO_SHIP` (Ready for Label), `READY_TO_INVOICE` (Ready for Invoice),
- staršie aliasy `READY_FOR_LABEL`, `READY_FOR_INVOICE`,
- `SHIPPED`, `DELIVERED`, `CANCELLED`, `PENDING`.

Do sledovania nevstupujú odstránené položky, položky bez statusu a položky aktuálne
v niektorom zo statusov:

- `ON_THE_WAY`
- `OUT_OF_STOCK_ORDERED`
- `OUT_OF_STOCK_ORDERED_COMM`
- `PREORDER_ORDERED`
- `ABO_ORDERED`
- `BARTOS_PRODUCTION`

Ak sú vylúčené všetky položky, objednávka sa nemení. Pri viacerých sledovaných
položkách rozhoduje najnovší čas zmeny medzi nimi, nie najstaršia stojaca položka.

Existujúca vyššia Priority (20) a skorší alebo rovnaký Deadline sa zachovajú.
Neskorší Deadline sa môže skrátiť na najbližší pracovný deň. Opakované spustenie
neposúva termín dopredu a nevytvára ďalšie zápisy bez zmeny priority. Ak pracovník
zruší Deadline a vráti Normal, pri ďalšom behu môže cron opäť nastaviť Deadline,
pokiaľ objednávka stále spĺňa podmienky nečinnosti.

## História a označenie v tabuľke

Zdrojom zmeny je `order_item_statuses.changed_at`, kontroluje sa zhodnosť posledného
skutočného prechodu s aktuálnym statusom položky. Opakované uloženia rovnakej hodnoty
sa ignorujú. Ak existujú iba uloženia rovnakej hodnoty, najstaršie také uloženie je
konzervatívny začiatok lehoty. Pri položke bez statusovej histórie možno použiť
activity udalosť `item_added`, ak jej status zodpovedá aktuálnemu.

Ak sa čas nedá spoľahlivo určiť pri čo i len jednej sledovanej položke, objednávka
sa nemení a report obsahuje `missing_history` s `order_id` a `missing_item_ids`.
Neodhaduje sa čas podľa všeobecného `updated_at` ani dátumu celej objednávky.
Importované položky bez statusovej histórie či udalosti vytvorenia patria do tohto
reportu. História sa automaticky nedopisuje odhadnutými starými dátumami.

Automatická zmena zapisuje do `order_activity` udalosť `priority_changed` so zdrojom
`inactivity_cron`, autorom NULL, starou/novou prioritou a dátumom, poslednou zmenou
položiek a termínom uplynutia lehoty. Priority a audit sa ukladajú v jednej transakcii.
Cron zamyká najprv objednávku, potom položky, rovnako ako ručná zmena statusu položky.
Pred zápisom preto znovu vyhodnotí aktuálne údaje, aj keď náhľad bol starší.

V ľavej časti bunky Status, hneď pri stĺpci Priority, je zvislo vycentrovaný žltý kruh
`!` s tooltipom presne **Pushed by Ai**. Označenie sa zobrazuje iba pri aktuálnej priorite pochádzajúcej
z tohto cronu. Po ručnom uložení Priority sa odstráni; samotná zmena statusu položky
už nastavenú prioritu ani jej označenie automaticky neruší. Audit zostáva dostupný.

## Produkčný upload

Nahrať tieto súbory so zachovaním ciest od koreňa `darkscrub`:

1. `includes/orders_priority_automation.php` — nový; nahrať ako prvý.
2. `scripts/orders/advance_stalled_priorities.php` — nový CLI cron.
3. `scripts/orders/update_order_priority.php` — transakčný ručný zápis a audit.
4. `includes/orders.php` — indikátor v ľavej časti bunky Status.
5. `scripts/orders/order_detail_actions.js` — zachovanie indikátora pri obnove statusu.

Nie je potrebná SQL migrácia. Používajú sa existujúce tabuľky `orders`, `order_items`,
`order_item_statuses` a `order_activity`, ktoré majú byť InnoDB. `sviatky.php` sa nemení;
cron načíta verziu súboru na serveri pri každom spustení. Testy a tento návod sa na
produkciu nahrávať nemusia. Existujúci cron Custom Orders aj FedEx zostávajú zachované.

## Debian

Náhľad bez zápisu:

```bash
/usr/bin/php /var/www/darkscrub/scripts/orders/advance_stalled_priorities.php --dry-run
```

Výsledky `due` sú navrhované zmeny. `not_due` znamená, že lehota ešte neuplynula,
`preserved_priority` chránenú vyššiu prioritu alebo skorší/rovnaký termín,
`no_items` žiadne sledované položky. `missing_history` treba skontrolovať podľa ID.
Vopred vylúčené objednávky sa nepočítajú medzi kandidátov; `excluded` zachytí kandidáta,
ktorý sa stal vylúčeným pred zamknutím pri spracovaní.

Prvý ostrý beh (spracuje aj existujúce staré objednávky):

```bash
/usr/bin/php /var/www/darkscrub/scripts/orders/advance_stalled_priorities.php --apply
```

Pravidelný beh ako používateľ `scrub` každú hodinu päť minút po celej:

```bash
mkdir -p "$HOME/.local/state/darkscrub"
EDITOR=nano crontab -e
```

Do editora doplniť nový samostatný riadok, existujúce riadky ponechať:

```cron
5 * * * * /usr/bin/php /var/www/darkscrub/scripts/orders/advance_stalled_priorities.php --apply >> "$HOME/.local/state/darkscrub/order-priority-automation.log" 2>&1
```

Uložiť Ctrl+O, Enter, ukončiť Ctrl+X. Tento cron riadok nepatrí do príkazovej výzvy.

```bash
crontab -l
systemctl is-active cron
tail -n 30 "$HOME/.local/state/darkscrub/order-priority-automation.log"
```

Log sa vytvorí pri prvom plánovanom spustení. Bez `--apply` je skript vždy len náhľad.
HTTP prístup vracia 403. Pri chybe skončí s nenulovým exit kódom; už dokončené objednávky
zostávajú spracované, opakovaný beh bezpečne pokračuje. Log treba zapojiť do bežnej
rotácie logov servera.

## Testy

```bash
php tests/orders_priority_automation_test.php
php tests/orders_priority_automation_test.php --database
node tests/orders_priority_automation_ui_test.js
```

Databázové testy zapisujú iba do dočasných tabuliek vlastného pripojenia. Predvolené
testovacie spojenie je `127.0.0.1:13317`, databáza `mysql`, používateľ `root`, prázdne
heslo. Možno ho upraviť premennými `ORDER_PRIORITY_TEST_HOST`, `ORDER_PRIORITY_TEST_PORT`,
`ORDER_PRIORITY_TEST_DATABASE`, `ORDER_PRIORITY_TEST_USER`, `ORDER_PRIORITY_TEST_PASSWORD`.
UI test vyžaduje Playwright a Chrome. Používa produkčný renderer indikátora a jeho CSS.
