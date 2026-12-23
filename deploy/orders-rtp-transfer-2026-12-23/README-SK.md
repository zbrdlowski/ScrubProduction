# DarkScrub – upozornenie na Transfer pri RTP_READY – 23. 12. 2026, oprava v2

1. Zálohuj produkčný súbor `scripts/orders/order_detail_actions.js`.
2. Nahraj obsah priečinka `upload/` do koreňa aplikácie so zachovaním podpriečinkov.
3. Obnov stránku Orders alebo profil. Ak prehliadač používa starú verziu skriptu, použi Ctrl+F5.
4. Zmeň status neprenesenej položky G na RTP_READY. Po úspešnom uložení sa zobrazí červené okno s veľkým výkričníkom, nadpisom „Urobiť Transfer ?“ a tlačidlami Transfer a Netreba.

Netreba zatvorí okno. Transfer použije existujúcu akciu prenosu do Transfer D-base; červené okno nahrádza jej pôvodnú potvrdzovaciu otázku. Obe voľby ponechajú položku v RTP_READY. Pri chybe prenosu ostáva RTP_READY a prenos možno zopakovať pôvodným tlačidlom v riadku.

Okno sa neotvára pri neúspešnom uložení statusu, pri iných typoch položiek alebo statusoch, pri uložení nezmeneného RTP_READY ani pri už prenesenej položke alebo nedostupnom Transfere.

Zmena používa spoločný JavaScript pre detail objednávky v Orders aj v profile. `scripts/orders/get_order_detail.php` sa nemení. Databázová migrácia nie je potrebná. Tento balík obsahuje iba túto úpravu; predchádzajúci balík kategórií fittingu sa nasadzuje samostatne.

Oprava v2: Orders načítava Bootstrap 4 aj 5. Aktívny Bootstrap 5 ignoroval voľbu show:true, preto sa modal vytvoril, ale nezobrazil. Otvorenie a obe tlačidlá teraz používajú explicitné show/hide volania kompatibilné s oboma verziami.

Overené: JavaScript syntax, pôvodný test Transferu, regresný test s poradím načítania skriptov podľa index.php (Bootstrap 5 + druhý jQuery + Bootstrap 4), samostatný Bootstrap 4, Orders aj profil a mobilné zobrazenie. Na reálnom HTML celého index.php a detailu objednávky prešli obe voľby; Transfer odoslal jeden prenos a ponechal RTP_READY. Testy zachytávali požiadavky na zmenu statusu a transfer, takže nemenili údaje objednávok ani nevytvárali transfery v databáze.

Návrat: obnov pôvodný JavaScript zo zálohy a znovu načítaj stránku. Už uložené statusy a vytvorené transfery zostanú zachované.
