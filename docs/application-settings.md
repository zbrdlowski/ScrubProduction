# Application Settings

## Co je hotove

Menu: **Administration > Application Settings** (opravnenie `settings.manage`).

- General: nazov aplikacie v titulku prehliadaca a casova zona PHP.
- FedEx: API/Secret key, sandbox/production, zapnutie syncu, jazyk, limity a timeouty.
- Base.com: token, zapnutie API a read-only test spojenia. Import objednavok z Base.com este nie je implementovany.
- Kluc sa po ulozeni nezobrazuje. Prazdne pole ponecha existujuci kluc, checkbox Remove ho odstrani. Pri zmene sandbox/production treba nahradit obidva kluce.
- Audit uchovava len nazvy zmenenych poli a ID pouzivatela, nikdy hodnoty klucov.
- Test connection pouziva ulozene nastavenia. FedEx test overuje OAuth, nie opravnenie Track API; Base.com pouziva read-only getInventories.

## História cronov

História cronov je v **Administration → Application Settings → Cron Run History**.
Na Debiane importuj `db/cron_run_history.sql` do aplikačnej databázy a nasaď
`includes/app_settings.php`, `includes/app_settings_view.php`,
`includes/cron_run_history.php`, `includes/cron_run_history_view.php`,
`assets/css/app-settings.css` a nové verzie týchto troch skriptov:

- `scripts/orders/sync_fedex_delivery_status.php`
- `scripts/orders/advance_stalled_priorities.php`
- `scripts/custom_orders/advance_statuses.php`

Existujúci crontab a presmerovanie do súborových logov nechaj aktívne. História
sa začne plniť od nasadenia. Keď databáza nie je dostupná, dôvod hľadaj v
logu cronu. Po násilnom ukončení procesu môže záznam zostať bez výsledku.
História oddeľuje vývoj a produkciu a náhľad sa nepočíta ako ostrý beh.
Na lokálnu kontrolu po importe SQL spusti
`php scripts/orders/advance_stalled_priorities.php --dry-run` na vývojovej databáze.

## Lokalny vyvoj

Na tomto PC je uz vytvoreny `F:\darkscrub-private\config.php`. Obsahuje DB pripojenie, nahodny sifrovaci kluc, `environment = development` a `allow_integrations = false`.
Netreba pripojenie na Debian. Pracuje sa s lokalnou databazou a vlastnymi nastaveniami. Externe API sa doma predvolene nevolaju ani pri zapnuti prepinaca v DB.

Na dalsom PC vytvor vlastny sukromny config podla `docs/private-config.example.php`. Nikdy tam nekopiruj produkcny config.
Po prenose DB z produkcie budu pouzite len riadky `environment = development`, nie produkcne nastavenia.
Ak prenesies aj vyvojove sifrovane kluce z ineho PC, bez jeho sifrovacieho kluca ich nebude mozne precitat; v nastaveniach zadaj nove vyvojove kluce alebo integraciu vypni.

Na vedome testovanie sandboxu mozno v sukromnom lokalnom configu nastavit `allow_integrations` na `true` a vo FedEx sekcii pouzit Sandbox + testovacie kluce. Tento prepinac nie je pristupny cez web.

## Debian: dolezite poradie

**Nenahravaj novy `includes/conn.php`, kym nie je hotovy krok 2.**
Vsetky prikazy spustaj jednotlivo. Do prikazov nekopiruj text `scrub@debian:...$` ani `PS C:\...>`.

### 1. Windows PowerShell, nie SSH

Najprv prenes LEN tieto dva bootstrap subory:

```powershell
scp "F:\www\darkscrub\includes\app_config.php" scrub@192.168.100.38:/var/www/darkscrub/includes/app_config.php
scp "F:\www\darkscrub\scripts\setup_app_settings.php" scrub@192.168.100.38:/var/www/darkscrub/scripts/setup_app_settings.php
ssh scrub@192.168.100.38
```

### 2. Debian: zaloha a sukromna konfiguracia

Pocas nasadenia nevykonavaj zmeny nastaveni a zvol cas mimo cron behov 06:00 a 14:00.
Zalohuj aj databazu standardnym postupom; SQL migracia existujuce data nemaze.

```bash
cd /var/www/darkscrub
umask 077
tar -czf "/home/scrub/darkscrub-before-settings-$(date +%Y%m%d-%H%M%S).tar.gz" includes index.php scripts/orders/sync_fedex_delivery_status.php
sudo install -d -o scrub -g www-data -m 750 /etc/darkscrub
php scripts/setup_app_settings.php --init-private --environment=production
sudo chown scrub:www-data /etc/darkscrub/config.php
sudo chmod 640 /etc/darkscrub/config.php
sudo -u www-data test -r /etc/darkscrub/config.php
```

Posledny prikaz pri uspechu nic nevypise. Predpoklada sa, ze PHP web server bezi ako `www-data`; pri inom pouzivatelovi prisposob skupinu a test.
Inicializacia precita DB pripojenie z POVODNEHO produkcneho conn.php a vytvori novy produkcny sifrovaci kluc. Nic netreba posielat do chatu.
Ak oznami, ze config uz existuje, nevymazavaj ho ani negeneruj kluc znova. Over existujucu konfiguraciu.

Subor `/etc/darkscrub/config.php` bezpecne zalohuj oddelene od databazy. Bez jeho kluca sa sifrovane API udaje nedaju obnovit.
Nekopiruj na Debian `F:\darkscrub-private\config.php`, obsahuje ine lokalne pripojenie a iny kluc.

### 3. Prenos aplikacie

V SSH napis `exit`. Nasledujuce prikazy patria do WINDOWS POWERSHELLU.

**Pred prepisom porovnaj spolocne subory `includes/auth.php`, `includes/sidebar.php` a `index.php` s produkciou. V lokalnom projekte uz obsahovali aj ine rozpracovane zmeny (social calendar); tato uprava ich zachovala. Nasad iba zlucenu, vzajomne kompatibilnu verziu tychto suborov.** Orders UI sa nemenilo.

```powershell
scp "F:\www\darkscrub\includes\app_config.php" "F:\www\darkscrub\includes\app_settings_store.php" "F:\www\darkscrub\includes\app_settings.php" "F:\www\darkscrub\includes\app_settings_view.php" "F:\www\darkscrub\includes\app_integration_test.php" "F:\www\darkscrub\includes\fedex_tracking_api.php" scrub@192.168.100.38:/var/www/darkscrub/includes/
scp "F:\www\darkscrub\db\app_settings.sql" scrub@192.168.100.38:/var/www/darkscrub/db/app_settings.sql
scp "F:\www\darkscrub\assets\css\app-settings.css" scrub@192.168.100.38:/var/www/darkscrub/assets/css/app-settings.css
scp "F:\www\darkscrub\scripts\admin\app_settings.php" scrub@192.168.100.38:/var/www/darkscrub/scripts/admin/app_settings.php
scp "F:\www\darkscrub\scripts\setup_app_settings.php" scrub@192.168.100.38:/var/www/darkscrub/scripts/setup_app_settings.php
scp "F:\www\darkscrub\includes\conn.php" scrub@192.168.100.38:/var/www/darkscrub/includes/conn.php
ssh scrub@192.168.100.38
```

Na Debiane spusti migraciu (vyzaduje uz existujucu centralnu schemu opravneni):

```bash
cd /var/www/darkscrub
php scripts/setup_app_settings.php --migrate
exit
```

V PowerShelli dokonci prenos kompatibilnych spolocnych suborov a cron skriptu:

```powershell
scp "F:\www\darkscrub\includes\auth.php" "F:\www\darkscrub\includes\sidebar.php" scrub@192.168.100.38:/var/www/darkscrub/includes/
scp "F:\www\darkscrub\index.php" scrub@192.168.100.38:/var/www/darkscrub/index.php
scp "F:\www\darkscrub\scripts\orders\sync_fedex_delivery_status.php" scrub@192.168.100.38:/var/www/darkscrub/scripts/orders/sync_fedex_delivery_status.php
ssh scrub@192.168.100.38
```

### 4. Debian: presun existujucich FedEx klucov do DB

Ak chces zachovat sucasne funkcne FedEx udaje bez ich opatovneho pisania:

```bash
cd /var/www/darkscrub
set -a
. /home/scrub/.darkscrub-fedex.env
set +a
php scripts/setup_app_settings.php --import-fedex-env
php scripts/orders/sync_fedex_delivery_status.php --dry-run --limit=10 --force
```

Import iba raz vytvori sifrovany FedEx zaznam; existujuce nastavenia DB neprepise. Kluce nevypisuje. Ak uz bol FedEx ulozeny cez web, import odmietne; pouzi webovu administraciu.
Alternativa: zadaj oba produkcne kluce priamo vo webovej sekcii FedEx, zvol Production, zapni Tracking synchronization a uloz.
Pouzivaj HTTPS pri zadavani klucov cez web. Sifrovanie DB nechrani prenos cez obycajne HTTP.

Po ulozeni DB nastaveni sa pre FedEx uz necitaju stare hodnoty z `.env`, ani ked integraciu vypnes alebo odstranis kluc. Zmeny v administracii platiace pre produkciu vidi aj cron.
Ak FedEx DB zaznam este neexistuje, produkcia moze docasne pouzivat stare env udaje (`allow_legacy_fedex = true`). Web aj cron vsak musia mat skutocne nacitane svoje env; shell env sa automaticky neprenasa do PHP webservera.

### 5. Kontrola a cron

```bash
php -l includes/conn.php
php -l includes/app_settings_store.php
php -l scripts/admin/app_settings.php
php -l scripts/orders/sync_fedex_delivery_status.php
```

Otvor Administration > Application Settings, skontroluj oznacenie Production a pouzi Test connection.
Najprv over vysledok dry-run. Az potom spustaj sync bez `--dry-run`, ktory zapisuje dorucenia.

Po uspechu mozes zjednodusit existujuci crontab, aby uz nepotreboval `.env`. Nepridavaj druhy duplicitny riadok:

```cron
0 6,14 * * * cd /var/www/darkscrub && /usr/bin/php scripts/orders/sync_fedex_delivery_status.php >> /home/scrub/darkscrub-fedex-sync.log 2>&1
```

Cas cron spustenia nadalej riadi casova zona Debianu; nastavenie General > Time zone meni PHP, nie systemovy cron.
Po potvrdeni funkcnosti nastav v `/etc/darkscrub/config.php` `allow_legacy_fedex` na `false` a stary `.env` uchovaj len ako zabezpecenu docasnu zalohu alebo ho odstran podla vlastnych pravidiel.

## Bezpecnost a obnova

- API kluce: AES-256-GCM, nahodny nonce pri kazdom novom ulozeni, vazba na prostredie a nazov pola. DB obsahuje len ciphertext; sifrovaci kluc je mimo webu a DB.
- Web: existujuce prihlasenie + `settings.manage`, CSRF, POST, validacia, ochrana pred prepisanim zmien z druheho otvoreneho okna.
- Pri chybe konfiguracie sa nepristupuje k API. Vypnuty cron vrati `skipped: true`.
- DB udaje ostavaju v sukromnom subore, pretoze bez nich aplikacia nemoze precitat nastavenia z DB.
- Obnova vyzaduje konzistentnu zalohu DB a prislusneho sukromneho configu. Menit len sifrovaci kluc bez opatovneho zadania API udajov sa nesmie.
- Pre alternativne umiestnenie configu je podporovane `DARKSCRUB_CONFIG_FILE`. Musi byt rovnake pre PHP webserver aj cron. Standardne cesty tuto dalsiu konfiguraciu nepotrebuju.
- Pri navrate na predoslu verziu obnov vzajomne kompatibilne zdrojove subory zo zalohy. Tabulky app_settings mozno ponechat. Sifrovaci config nevymazavaj.

## Overenie vo vyvoji

```powershell
php tests/app_settings_test.php
php tests/authorization_test.php
php tests/app_settings_ui_fixture.php
node tests/app_settings_ui_test.js
```

Browserovy test vyzaduje Playwright a Chrome. Spusta izolovany PHP server na 127.0.0.1:8110, docasne sessions mimo webrootu a po teste ich odstrani. Na realnej DB testuje pristup a odmietnutie neplatneho vstupu; uspesne UI zapisy su mockovane. Ulozenie/sifrovanie sa testuje nad izolovanou SQLite DB. Ziadne realne API kluce ani zive API volania nie su potrebne.

Technicke podklady: [PHP OpenSSL](https://www.php.net/manual/en/function.openssl-encrypt.php), [Base.com getInventories](https://api.baselinker.com/index.php?method=getInventories).
