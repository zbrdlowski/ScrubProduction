# DarkScrub - fitting kategórie - 22. 12. 2026

## Nasadenie

1. Zálohuj produkčnú tabuľku `product_spec_options` a súbor `includes/vykaz_prace.php`.
2. V phpMyAdmin vyber produkčnú databázu DarkScrubu a importuj `db/orders/fitting_categories.sql` z tohto balíka. SQL je možné spustiť opakovane bez vytvárania duplicitných možností.
3. Nahraj obsah priečinka `upload/` do koreňa aplikácie so zachovaním adresárovej štruktúry. Nahrádza sa jediný PHP súbor: `includes/vykaz_prace.php`.
4. Znovu otvor detail objednávky alebo obnov stránku. Ak produkčný OPcache nekontroluje zmeny PHP súborov, obnov ho bežným postupom nasadenia.
5. Skontroluj výber Fitting na stránkach Custom Orders (3. Products), Orders (Items) a Product Builder (Product components). Výber musí obsahovať osem možností v tomto poradí: Category 1, Category 2, Category 3, Category 3-A, Category 3-B, Category 3-C, TFP, Parts.

Samotné nahratie PHP súboru nezmení možnosti v builderoch; rozhodujúci je import SQL v kroku 2. Súbor `scripts/orders/get_order_detail.php` už číta tento spoločný zoznam a netreba ho nahrávať.

## Rozsah

SQL aktualizuje spoločné možnosti v `product_spec_options`, ktoré používajú uvedené buildery aj ručné pridávanie položiek v Orders. Interné hodnoty `jm-*` ostávajú zachované pre existujúce objednávky a výpočty. Category 3 používa hodnotu `jm-3`, TFP používa `tfp` a Parts používa `parts`.

PHP súbor zjednocuje názvy vo výkaze práce so spoločným zoznamom. Existujúce sadzby práce sa nemenia. Pre Category 3, TFP a Parts tento balík neurčuje novú sadzbu práce.

Balík nadväzuje na existujúci helper `includes/get_order_detail_product_spec_selects.php` a tabuľku `product_spec_options`. Neobsahuje konfiguráciu databázy ani údaje objednávok.

## Overenie

Lokálne prešla kontrola PHP syntaxe, migrácia na dočasnej tabuľke vrátane opakovaného spustenia a zachovania pôvodných ID, hodnôt a ostatných špecifikácií. Overené boli aj spoločné renderery a všetkých osem možností v Custom Orders a Product Builder v prehliadači vrátane zachovania výberu pri prepínaní komponentov.

## Návrat

Obnov zálohu PHP súboru a pôvodné riadky fittingu v `product_spec_options`. Ak sa nové možnosti už použili v objednávkach, ponechaj ich hodnoty a podľa potreby ich deaktivuj; uložené objednávky spätne neprepisuj.
