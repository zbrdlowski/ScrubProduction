# Samostatné oprávnenia administrácie

## Nasadenie na produkciu

1. V phpMyAdmin vyber databázu DarkScrubu a importuj `db/administration_permissions.sql` z tohto balíka.
2. Nahraj obsah priečinka `upload/` do koreňa aplikácie so zachovaním podpriečinkov. Ako prvý nahraj nový `scripts/settings/controls_access.php`, potom ostatné súbory.
3. Otvor **Administration → User Permissions**, vyber používateľa a v sekcii **Administration** nájdi **System Controls**, **Status Policies** a **Warehouse Maintenance**.
4. Pre každý blok nastav **Podľa rolí**, **Povoliť navyše** alebo **Zakázať výnimkou** a ulož zmeny. Používateľovi sa prejavia pri ďalšom načítaní stránky.

Zákaz skryje príslušný blok a zablokuje aj priamy prístup na stránku a jej akcie.
Údržba skladu má vlastné oprávnenie a dá sa zakázať bez odobratia ostatných práv na správu skladu.
Existujúce pravidlo núdzového administrátora zostáva: účet s legacy level 900 má vždy prístup.

Pri prvom importe sa zachovajú doterajšie prístupy. System Controls a Status Policies dostanú priame povolenie používatelia s legacy level nad 300. Warehouse Maintenance prevezme pôvodné rolové práva a individuálne výnimky z plastics.manage. Roly Administrator dostanú nové oprávnenia.
Opakovaný import neprepíše následné voľby používateľov ani zmeny rolových práv.

Balík nadväzuje na opravu PHP kompatibility z 13. 12. 2026 a nepridáva syntax vyžadujúcu PHP 8.
Lokálne prešla kontrola syntaxe, 180 kontrol pôvodných pravidiel a 111 integračných kontrol vrátane opakovania migrácie a blokovania priamych endpointov. Integračný test používa vlastnú dočasnú MySQL databázu.
