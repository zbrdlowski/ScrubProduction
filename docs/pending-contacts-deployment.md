# Pending objednávky – evidencia kontaktovania a WhatsApp (v6.2)

Balík dopĺňa stránku index.php?page=orders&status=PENDING.
Platbu naďalej potvrdzuje pôvodné tlačidlo v detaile so zadaním prijatej sumy.

## Zmena vo v6.2: osobná WhatsApp správa

Predvolená správa používa oslovenie `Hello #NAME#,`, dodaný text o nedokončenej
platbe a podpis `#SCRUB_USER#` / `SCRUB Designz`. Riadkovanie sa zachová aj v odkaze
do aplikácie. `#NAME#` sa doplní z `customers.name` zákazníka objednávky,
`#SCRUB_USER#` z mena aktuálne prihláseného používateľa v serverovej session
(rovnaké meno ako v navigácii). Pri chýbajúcom mene zostane `Hello,`, resp. podpis
`SCRUB Designz`; interné ID ani zástupné značky sa do správy nevkladajú.

Text sa upravuje v `scripts/orders/pending_contacts.js` pri `whatsApp.setContact`.
Pri aktualizácii z v6.1 nahrať `scripts/orders/pending_contacts.php` a potom
`scripts/orders/pending_contacts.js`. Obnoviť stránku cez Ctrl+F5.
Databázová migrácia ani zmena cronu nie sú potrebné.

## Chrome a Edge: otvorenie aplikácie bez opakovaného potvrdenia

Na každom Windows počítači pracovníka spustiť pod jeho bežným používateľským účtom
`scripts/windows/configure_whatsapp_app_links.ps1`. Toto nastavenie patrí do Windows,
nie do SSH spojenia na Debian. Pracuje s `HKCU` a spravidla nevyžaduje administrátora.

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "F:\www\darkscrub\scripts\windows\configure_whatsapp_app_links.ps1"
```

Na inom počítači stačí skopírovať tento samostatný skript a v príkaze upraviť cestu.
`-ExecutionPolicy Bypass` platí iba pre spustený proces, nemení trvalé nastavenie Windows.
Pre náhľad bez zápisu pridať `-WhatIf`. Pre odstránenie dvoch pravidiel pridať `-Remove`.

Skript nastaví `AutoLaunchProtocolsFromOrigins` pre Chrome aj Edge. Povolí iba
protokol `whatsapp` z HTTP adries `localhost` a `192.168.100.38` na porte 80.
Presné vzory sú `http://.localhost:80` (bodka vypína zhodu subdomén) a
`http://192.168.100.38:80`. Nepridáva wildcard ani iné protokoly. Predpokladá sa HTTP
podľa uvedených adries; HTTPS a iný port vyžadujú samostatnú úpravu pravidla.
Prehliadače nepodporujú obmedzenie tejto výnimky na `/darkscrub`: platí pre všetky
cesty na uvedenom pôvode. Existujúce pravidlá sa zachovajú a opakovaný beh ich neduplikuje.

Pred zmenou sa pôvodná hodnota uloží do `%LOCALAPPDATA%\Darkscrub\BrowserPolicyBackups`.
Odstránenie cez `-Remove` vymaže iba uvedené dva presné vzory; ostatné pravidlá ostanú.
Ak už presne rovnaké vzory existovali pred prvým spustením, odstráni ich tiež.

Po spustení otvoriť `chrome://policy` a `edge://policy`, stlačiť **Reload policies**
a pri `AutoLaunchProtocolsFromOrigins` skontrolovať stav **OK**. Potom v Darkscrube
vyskúšať **Open WhatsApp App**. Ak je potrebné, prehliadač úplne zatvoriť a znovu
otvoriť. Celopodnikové alebo strojové pravidlo môže mať prednosť pred pravidlom
používateľa; vtedy je rozhodujúci efektívny stav na stránke policy.

Na Debian sa kvôli tomuto nastaveniu nenahráva žiadny súbor. Windows skript nepotrebuje
bežiaci Darkscrub, databázu ani internetové pripojenie. Samotné otvorenie aplikácie
naďalej vyžaduje nainštalovaný WhatsApp. Hlásenie o čísle bez WhatsApp účtu je samostatná vec.

Zdroje: [Microsoft Edge policy](https://learn.microsoft.com/en-us/deployedge/microsoft-edge-policies/autolaunchprotocolsfromorigins),
[formát presných hostov a portov](https://learn.microsoft.com/en-us/deployedge/edge-learnmmore-url-list-filter-format),
[Chromium policy reference](https://chromium.googlesource.com/chromium/src/out/+/HEAD/android-Debug/gen/chrome/app/policy/common/html/en-US/chrome_policy_list.html).

## Zmena vo v6.1: priamo do aplikácie WhatsApp

Hlavné tlačidlo **Open WhatsApp App** používa odkaz
`whatsapp://send?phone=...&text=...`. Prehliadač odovzdá číslo a pripravenú správu
nainštalovanej aplikácii, bez medzistránky wa.me a bez novej prázdnej karty.
Prehliadač môže žiadať potvrdenie otvorenia aplikácie; toto riadi jeho nastavenie.
Odkaz **Open in browser** ponecháva pôvodnú cestu cez wa.me napríklad pre počítač
bez nainštalovanej aplikácie. Automatické presmerovanie po časovači sa nepoužíva.

Pri aktualizácii z v6 stačí nahrať `scripts/shared/whatsapp.js` a obnoviť stránku
cez Ctrl+F5. Ostatné produkčné súbory sa pri tejto aktualizácii nenahrávajú.
Číslo je pri oboch spôsoboch rovnaké: kompletné medzinárodné číslo bez `+`, `00`
a oddeľovačov. Existenciu účtu na danom čísle overuje WhatsApp, nie Darkscrub.
Hlásenie „The number ... isn't on WhatsApp“ znamená, že WhatsApp číslo nerozpoznal
ako registrovaný účet. Skontrolovať treba celé číslo aj medzinárodnú predvoľbu;
pri britskom čísle sa napríklad `077…` zapisuje ako `+44 77…`, bez úvodnej nuly.
Samotný priamy odkaz túto chybu neodstraňuje. Predchádzajúca konverzácia ani uložený
kontakt nie sú podmienkou začatia nového chatu.

Odkazy: [WhatsApp URL scheme](https://faq.whatsapp.com/425247423114725/),
[click to chat](https://faq.whatsapp.com/5913398998672934/).

## Zmena vo v6: otvorenie WhatsApp správy

Modal obsahuje číslo zákazníka, upraviteľný text správy s číslom objednávky a tlačidlo
**Open WhatsApp App**. Otvorí chat s pripravenou správou v WhatsAppe prihlásenom na danom
zariadení; pracovník tam skontroluje adresáta a stlačí Odoslať. Funguje aj s bežným
osobným WhatsApp účtom. Ide o oficiálne [click to chat](https://faq.whatsapp.com/5913398998672934/).

- Telefón musí obsahovať medzinárodnú predvoľbu začínajúcu `+` alebo `00`, napríklad
  `+421 905 123 456`. Pri lokálnom alebo nejednoznačnom čísle pracovník opraví číslo
  priamo vo formulári. Táto úprava nemení uložený telefón zákazníka.
- Správa je oddelená od internej poznámky. Do WhatsAppu sa prenesie iba číslo a text
  v sekcii WhatsApp message. Zmeny textu sa prenášajú vrátane diakritiky a nových riadkov.
- Otvorenie nastaví Contact method na WhatsApp. Pracovník po odoslaní zvolí výsledok
  (napríklad Message sent), doplní poznámku/ďalší termín a stlačí Save.
- Otvorenie chatu samo nezapisuje kontakt, nepotvrdzuje odoslanie ani doručenie.
  Odpovede zostávajú vo WhatsAppe. Darkscrub tu nesynchronizuje konverzácie.
- Komponent sa zobrazuje iba pri PENDING objednávke s oprávnením `orders.work`.
  Pri zmene objednávky sa príjemca a správa znova načítajú; pri prezeraní staršej
  histórie aktuálnej objednávky zostáva rozpísaná správa zachovaná.

Pri aktualizácii z v5 nahrať tieto tri súbory (nový spoločný skript ako prvý):

1. `scripts/shared/whatsapp.js`
2. `scripts/orders/pending_contacts.js`
3. `includes/orders_pending_contact_modal.php`

SQL migrácia ani zmena cronu nie sú potrebné. Potom obnoviť stránku cez Ctrl+F5.

### Použitie v ďalších častiach Darkscrubu

Spoločný `scripts/shared/whatsapp.js` funguje bez jQuery a bez serverového endpointu.
Po jeho načítaní možno pripojiť formulár do samostatného kontajnera:

```javascript
var composer = DarkscrubWhatsApp.mount(document.getElementById('whatsapp-contact'), {
  onOpen: function () { /* Predvoliť kanál; samotné otvorenie nie je odoslanie. */ }
});
composer.setContact({phone: '+421905123456', message: 'Hello, regarding your order…'});
// composer.setDisabled(true); počas ukladania alebo pri chýbajúcich oprávneniach
// composer.reset(); pri prepnutí zákazníka alebo zatvorení formulára
```

Pre vlastné tlačidlo je dostupné `DarkscrubWhatsApp.buildAppLink(phone, message)`
pre nainštalovanú aplikáciu a `DarkscrubWhatsApp.buildLink(phone, message)` pre wa.me.
Pri neplatnom čísle vracajú prázdny reťazec. Hostiteľská stránka riadi oprávnenia
a evidenciu kontaktov. Komponent neukladá osobné údaje do localStorage.

Overenie bez produkčnej databázy a bez odosielania správ:
`node tests/orders_pending_whatsapp_test.js` (Playwright, Chrome a PHP).

## Zmena vo v5: tlačidlá formulára

Tlačidlo Save contact sa teraz volá **Save** a je vpravo v spodnom riadku formulára. **Cancel** je v tom istom riadku vľavo. Save zostáva prepojené s validáciou formulára a počas ukladania je vypnuté; pri histórii iba na čítanie sa nezobrazuje.

Z v4 sa menia iba includes/orders_pending_contact_modal.php a scripts/orders/pending_contacts.js. Ak už máte databázu aktualizovanú na v4, ďalšiu migráciu nespúšťajte; stačí nahrať súbory a Ctrl+F5.

## Zmena vo v4: Cancellation requested bez ďalšieho termínu

- Pri výsledku **Cancellation requested** sa pole **Next contact** skryje a nevyžaduje, bez ohľadu na spôsob kontaktu.
- Žiadosť sa uloží bez ďalšieho termínu a zobrazí vo filtri **To cancel**. V stĺpci Next contact bude **To cancel / No follow-up**.
- Takáto objednávka sa už nevracia do **To contact**. Platí to aj pre staršie žiadosti o zrušenie, pri ktorých predchádzajúca verzia vynútila dátum.
- Záznam žiadosti nemení stav objednávky: samotné zrušenie vykonajte existujúcou akciou v detaile.
- Pri ostatných výsledkoch zostáva dátum povinný. Ak zákazník zmení názor, nový kontakt s iným výsledkom a termínom obnoví bežný proces.
- Kompaktné stĺpce Last contact a Next contact z v3 zostávajú zachované.

**Pri aktualizácii na v4 treba na serveri znovu spustiť inštalátor.** Stĺpec next_contact_at sa upraví tak, aby povolil NULL. Existujúce kontakty a objednávky sa nemenia.

## Nasadenie alebo aktualizácia

1. Zálohujte serverové súbory z nižšie uvedeného zoznamu, ktoré budete prepisovať.
2. Obsah priečinka upload/ nahrajte do koreňa aplikácie darkscrub/ so zachovaním podpriečinkov. Konfigurácia ani prihlasovacie údaje nie sú súčasťou balíka.
3. Prihláste sa ako administrátor a otvorte darkscrub/scripts/orders/install_pending_contacts_2026_11.php. Kliknite na **Install / update**. Tento krok je potrebný pri novej inštalácii alebo prechode z v1, v2 či v3. Ak už bola databáza aktualizovaná na v4, krok preskočte.
   - Inštalátor vytvorí chýbajúcu tabuľku a podľa potreby povolí prázdny termín v existujúcej tabuľke. Opakované spustenie je bezpečné.
   - Alternatíva cez SSH z koreňa aplikácie: php scripts/orders/install_pending_contacts_2026_11.php --execute.
   - Alternatíva cez phpMyAdmin: najprv spustite db/orders/pending_contacts_2026_11.sql a potom db/orders/pending_contacts_optional_next_2026_11.sql v databáze aplikácie. Vyberte jeden spôsob inštalácie.
4. Otvorte Pending objednávky a obnovte stránku pomocou Ctrl+F5.
5. Po úspešnom dokončení môžete zo servera odstrániť scripts/orders/install_pending_contacts_2026_11.php. Ostatné súbory ponechajte.

Kým nie je databáza aktualizovaná, Pending zobrazí upozornenie na spustenie inštalátora. Existujúce objednávky zostávajú dostupné.

## Súbory na server

- includes/orders.php
- includes/orders_pending_contact_helpers.php
- includes/orders_pending_contact_modal.php
- scripts/orders/get_order_detail.php
- scripts/orders/pending_contacts.php
- scripts/orders/pending_contacts.js
- scripts/shared/whatsapp.js
- scripts/orders/install_pending_contacts_2026_11.php
- db/orders/pending_contacts_2026_11.sql
- db/orders/pending_contacts_optional_next_2026_11.sql

Staršie ZIP balíky v1–v5 neobsahujú nový WhatsApp komponent; pri ich použití treba navyše nahrať vyššie uvedené súbory v6.

## Používanie

- **Pending: to contact** otvorí objednávky, ktorým uplynula lehota na prvý alebo ďalší kontakt.
- Prvý kontakt sa ponúkne po 72 hodinách od order_date. Výpočet používa čas databázy pri načítaní stránky; nepridáva sa cron.
- Filtre sú **All**, **To contact**, **To cancel**, **Contacted**, **Under 3 days** a podľa potreby **Missing date**.
- V All sú najprv žiadosti o zrušenie, potom kontakty po termíne od najstaršieho dátumu. Pending sa nezoskupuje podľa dňa importu.
- Počítadlá rešpektujú ostatné filtre a zahŕňajú všetky výsledky, aj nad limit 1 000 zobrazených objednávok. Horná záložka má celkový počet rovnako ako ostatné stavové záložky.
- **Last contact** nahrádza pri Pending stĺpec Assigned. Zobrazuje spôsob, čas, výsledok a autora. Celá poznámka je dostupná po podržaní kurzora a v histórii.
- **Next contact** zobrazuje stav, termín a tlačidlo vedľa seba. Ostatné zoznamy si zachovávajú Assigned a svoje pôvodné rozloženie.
- **Record contact** otvorí telefón/e-mail zákazníka, formulár a históriu. Bežný ďalší termín je predvolene o dva dni, od začiatku daného dňa.
- Uloží sa prihlásený používateľ a čas databázy. Neúspešný telefonát má označenie **Contact attempt**.
- **Contacted** čaká na ďalší termín; potom prejde do **To contact** ako **Follow-up due**. Žiadosti o zrušenie sa riadia samostatným procesom opísaným vyššie.
- Chýbajúci pôvodný dátum sa neodhaduje podľa importu; objednávka má **Missing order date**.
- Po potvrdení platby alebo zrušení objednávky zostáva **Contact history** dostupná v detaile. História sa načítava po 50 záznamoch.
- Aplikácia eviduje vykonaný kontakt a pripraví WhatsApp správu; pracovník ju odošle vo WhatsAppe.

## Oprávnenia a údaje

Zobrazenie histórie vyžaduje orders.view, záznam orders.work, platba orders.financial a inštalátor orders.admin.
Kontaktná história je oddelená od importovaných údajov a čisteného order_activity.
CSRF token chráni formulár; opakovanie požiadavky nevytvorí duplicitu. Zastaraný formulár sa odmietne, ak už vznikol novší kontakt.
Zápis kontroluje stav a uzamkne objednávku rovnako ako potvrdenie platby.

## Overenie

- Databázové testy: lehota 72 hodín, filtre, počty, radenie, validácia, bezpečné zobrazenie a zachovanie histórie.
- Testy v4: všetky spôsoby kontaktu bez dátumu pri zrušení, NULL v databáze, staršie vynútené termíny, To cancel, obnovenie kontaktovania a zachovanie stavu objednávky.
- Opakovaný upgrade pôvodnej tabuľky zachová všetky hodnoty kontaktov.
- API: oprávnenia, CSRF, konflikty, chýbajúci dátum pri bežnom kontakte, žiadosť bez dátumu a história.
- Edge: otvorenie/zatvorenie, prepínanie výsledkov, skrytie dátumu, obnovenie povinného dátumu, uloženie, obnova zoznamu a filter To cancel.
- Kontrola pôvodného potvrdenia platby, PHP a JavaScript syntaxe.

Testovacie zápisy prebiehajú v dočasných tabuľkách. Na produkčný server sa zmeny automaticky nenahrávajú.

## Návrat na predchádzajúcu verziu

Obnovte zálohované súbory aplikácie. Tabuľku ani jej históriu nemažte. Ponechajte next_contact_at ako nullable, aby zostali zachované žiadosti uložené bez termínu.
