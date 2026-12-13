# DarkScrub – Administration a história cronov

Aktualizácia existujúcej inštalácie DarkScrubu na Debiane.

1. Zálohuj prepisované súbory. Ak má produkcia vlastné úpravy týchto súborov, pred nahratím ich porovnaj s balíkom.
2. V phpMyAdmin vyber databázu DarkScrubu a cez **Import** nahraj `db/cron_run_history.sql` z balíka alebo samostatne dodaný SQL súbor. Oba sú rovnaké. Migrácia vytvára iba tabuľku histórie behov a dá sa zopakovať.
3. Nahraj obsah priečinka `upload/` do koreňa existujúcej aplikácie so zachovaním adresárovej štruktúry. Najprv nahraj nové súbory `includes/administration_navigation.php`, `includes/administration.php`, `includes/cron_run_history.php` a `includes/cron_run_history_view.php`. Pri postupnom kopírovaní nahraj `index.php` až po ostatných súboroch.
4. V aplikácii otvor **Administration** a potom **Application Settings → Cron Run History**. Rozcestník filtruje odkazy podľa oprávnení používateľa.
5. Po najbližšom plánovanom spustení skontroluj nový riadok histórie. Plánovanie na Debiane aj presmerovanie do existujúcich súborových logov zostáva rovnaké. História sa plní od nasadenia.

Ak cron nedokáže zapísať do databázy, podrobnosti hľadaj v jeho súborovom logu.
