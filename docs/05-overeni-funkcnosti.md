# v) Popis ověření funkčnosti software

**Informační systém RUSALKA (IS Sysphos)** – *Systémová podpora pro vyrovnanou bilanci fosforu v rybničních soustavách*  
**Projekt TA ČR:** SS07010043

---

## 1. Prostředí ověření

Ověření funkčnosti informačního systému proběhlo jak v lokálním vývojovém/testovacím prostředí, tak v pilotním produkčním provozu na veřejném aplikačním serveru:

- **Pilotní / produkční instance:** `https://sysphos.urbido.cz`
- **Vývojové a testovací prostředí:** Windows + XAMPP (Apache 2.4, PHP 8.x, MariaDB/MySQL, HTTPS)
- **Testované prohlížeče:** Google Chrome, Microsoft Edge, Mozilla Firefox (včetně automatizovaného ověření pomocí Chromium / Playwright)

---

## 2. Ověření na reálném datovém souboru

Funkčnost systému byla ověřena na reálných datech rybničních soustav, hospodářských evidencí a kontinuálního i jednorázového monitoringu kvality vody. Přehled zpracovaného rozsahu dat v testovací/pilotní databázi:

| Datová entita | Tabulka | Ověřený objem záznamů |
| :--- | :--- | ---: |
| Evidované rybníky | `ubli_ponds` | 43 |
| Bilanční záznamy (vstupy, výstupy, doplňkové) | `ubli_balance_data` | 5 055 |
| Položky hierarchického číselníku (vč. 101 druhů ryb) | `ubli_catalogs` | 13 771 |
| Monitorovací profily (rybníky, toky, MMS) | `ubli_measurement_points` | 19 |
| Naměřené hodnoty kvality vody | `ubli_measurements` | 120 349 |
| Definované uživatelské role | `ubli_roles` | 8 |
| Přiložené dokumenty | `ubli_documents` | 9 |
| Zaznamenané auditní události | `ubli_audit_log` | 1 112 |

---

## 3. Testovací scénáře a výsledky ověření

| ID | Oblast | Popis testovacího scénáře | Očekávaný výsledek | Výsledek |
| :--- | :--- | :--- | :--- | :---: |
| **TC-01** | Autentizace | Přihlášení platnými i neplatnými údaji, ověření zobrazení jména a zkratky role v hlavičce a titulku stránky, odhlášení a expirace relace po 2 h nečinnosti. | Neplatné údaje zamítnuty, platné přihlášení vytvoří relaci s 2h timeoutem, po odhlášení přístup k chráněným stránkám přesměruje na přihlášení. | **Splněno** |
| **TC-02** | Izolace dat (Rybníkář) | Přihlášení v roli *Rybář / Rybníkář* s přiřazeným hospodařícím subjektem a otevření modulů *Rybníky* a *Rybníkář*. | Uživatel vidí a může editovat pouze rybníky a bilance svého subjektu; rybníky jiných subjektů nejsou přístupné ani přímou URL. | **Splněno** |
| **TC-03** | Izolace dat a DRP (Správce povodí) | Přihlášení v roli *Správce povodí* (`ponds: subject`, `balance_detail: drp_aggregate`). | Uživatel vidí pouze rybníky ve svém povodí/na svých tocích; v modulu *Rybníkář* vidí pouze agregovanou DRP bilanci a indikátory, detailní hospodářská data jsou skryta. | **Splněno** |
| **TC-04** | DRP pohled (Státní správa, Vědecká obec) | Přihlášení v rolích *Státní správa* a *Vědecká obec* (`ponds: all`, `balance_detail: drp_aggregate`). | Přístup ke všem rybníkům v režimu pouze pro čtení; v *Rybníkáři* zobrazena výhradně agregovaná DRP bilance a indikátory bez rozpadu skupin a rozšířeného filtru. | **Splněno** |
| **TC-05** | Výpočet bilance $P_{\text{celk}}$ | Zadání vstupů (obsádka, přikrmování, hnojení) a výstupů (výlov, rybožraví predátoři, odtěžení bahna) a spuštění přepočtu. | Správný výpočet $P_{\text{celk}}$ [kg/rok] i [kg/ha/rok]; odtěžení bahna zobrazeno v samostatné kartě mimo běžnou DRP bilanci; predátoři správně započteni. | **Splněno** |
| **TC-06** | Priorita rybích konstant a interval min–max | Nastavení individuální konstanty pro vybraný druh ryby v `fish_species` a ponechání ostatních bez hodnoty při aktivním globálním rozsahu min–max. | Pro druh s individuální konstantou se použije přesná hodnota; pro druhy bez konstanty se automaticky aplikuje globální rozsah a zobrazí intervalová bilance. | **Splněno** |
| **TC-07** | Víceletý hospodářský cyklus | Rybník bez výlovu v roce $Y-1$ a s výlovem v roce $Y$. | V roce $Y-1$ zobrazen štítek *Bez výlovu*; v roce $Y$ systém automaticky nakumuluje vstupy z obou let a označí kartu štítkem *Víceletý cyklus*. | **Splněno** |
| **TC-08** | Indikátory hospodaření | Ověření výpočtu celkového přírůstku, přežití podle druhů ryb a RKK u rybníků s kompletní evidencí. | Hodnoty přírůstku, přežití [%] a RKK odpovídají kontrolnímu výpočtu a jsou korektně zobrazeny v kartě rybníka. | **Splněno** |
| **TC-09** | Hromadný Excel import a šablona | Stažení `.xlsx` šablony, vyplnění hodnot pomocí rozbalovacích seznamů a nahrání zpět do modulu *Rybníkář*. | Šablona obsahuje skrytý list *Číselníky* a funkční DataValidation; import uloží řádky do `ubli_balance_data` a spustí přepočet. | **Splněno** |
| **TC-10** | Dashboard, mapa a analytické grafy | Zobrazení mapy rybníků, výběr rybníka a vykreslení časových řad v `AnalyticsControl`. | Mapa vykreslí rybníky v gesci uživatele, grafy zobrazují naměřené řady s přesnými popisky nejbližšího bodu a českým formátem data. | **Splněno** |
| **TC-11** | Monitoring a sdílení profilů | Založení měřicího profilu, přiřazení sdíleného subjektu a kontrola viditelnosti měření pod účtem druhého subjektu. | Sdílený subjekt vidí naměřená data ke čtení, nemůže však profil ani měření upravovat či mazat. | **Splněno** |
| **TC-12** | REST API pro příjem CSV | Odeslání požadavku na `/api/import` bez autorizace, s neplatným tokenem a s platnou HTTP Basic autorizací. | Neautorizované požadavky vracejí `401 Unauthorized`; platný požadavek uloží CSV soubor do `www/files/measurements`. | **Splněno** |
| **TC-13** | Administrace, export matice rolí a koš | Export matice oprávnění do `.xlsx`, měkké smazání záznamu a jeho obnovení z modulu *Koš*, kontrola záznamu v `ubli_audit_log`. | Export vygeneruje validní Excel soubor se všemi rolemi a politikami; koš záznam korektně obnoví; operace jsou zapsány v auditním logu. | **Splněno** |
| **TC-14** | Sjednocení číselníku druhů ryb (migrace) | Spuštění migrační akce `migrateFishSpecies` na testovací i produkční databázi `sysphos.urbido.cz`. | Úspěšné povýšení 101 druhů ryb do `fish_species`, přemapování 346 záznamů, odstranění duplicitních a výchozích konstant (8,2) bez ztráty dat. | **Splněno** |

---

## 4. Technická a bezpečnostní kontrola

- **Kontrola syntaxe PHP (`php -l`):** Všechny upravené a klíčové PHP soubory byly ověřeny bez syntaktických chyb.
- **Validace konfigurace (`Nette\Neon`):** Konfigurační soubory `config/common.neon`, `config/services.neon` a `config/local.neon` byly ověřeny parserem NEON i reálným startem DI kontejneru.
- **Bezpečnost repozitáře před publikací:** Přístupové údaje k databázi a externím API byly vyčleněny do lokální konfigurace `config/local.neon` (uvedené v `.gitignore`), přičemž v repozitáři je uložena pouze anonymizovaná šablona `config/local.neon.example`.
- **Automatizovaná kontrola UI (Playwright):** Byla ověřena dostupnost a vykreslení hlavních obrazovek (*Přihlášení, Dashboard, Rybníky, Rybníkář, Monitorovací profily, Bilanční konstanty, Správa rolí*) bez chyb aplikace.

---

## 5. Závěr ověření

Všechny definované funkční i nefunkční požadavky z kapitoly [ii) Analýza funkčních požadavků](02-analyza-funkcnich-pozadavku.md) byly úspěšně ověřeny na reálných datech i v pilotním provozu na serveru `sysphos.urbido.cz`. Software je plně funkční a připraven k nasazení a předání jako výsledek projektu TA ČR SS07010043.
