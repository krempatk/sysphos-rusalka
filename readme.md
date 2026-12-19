# RUSALKA (IS Sysphos)

**Systémová podpora pro vyrovnanou bilanci fosforu v rybničních soustavách**

Webový informační systém vyvinutý pro evidenci rybníků, hospodaření v rybníkářství, výpočet roční i víceleté bilance celkového fosforu ($P_{\text{celk}}$ / DRP), sledování indikátorů hospodaření a monitoring kvality vody na rybničních soustavách a tocích.

> **Projekt TA ČR:** Tento software vznikl jako výsledek výzkumu a vývoje v rámci projektu **[SS07010043](https://starfos.tacr.cz/projekty/SS07010043)** realizovaného za finanční podpory **Technologické agentury České republiky (TA ČR)**.

![Logo TA ČR](www/files/logo_TACR.png)

---

## Dokumentace k softwarovému výsledku (TA ČR)

Kompletní dokumentace projektu je členěna v souladu s náležitostmi pro softwarový výsledek (druh R – software):

| Část | Dokument | Popis |
| :--- | :--- | :--- |
| **i)** | [Uživatelská příručka (Uživatelský manuál)](docs/01-uzivatelska-prirucka.md) | Přihlášení, uživatelské role, pracovní postupy a ukázky obrazovek jednotlivých modulů. |
| **ii)** | [Analýza funkčních požadavků](docs/02-analyza-funkcnich-pozadavku.md) | Účel systému, cílové role, matice oprávnění, funkční (FP) a nefunkční (NFP) požadavky. |
| **iii)** | [Technická dokumentace](docs/03-technicka-dokumentace.md) | Architektura, bezpečnostní model (RBAC + RLS), datový model (ER diagram), algoritmy výpočtu bilance fosforu a rozhraní API. |
| **iv)** | [Programátorská dokumentace](docs/04-programatorska-dokumentace.md) | Adresářová struktura, klíčové třídy, ukázky zdrojového kódu, instalace a nasazení. |
| **v)** | [Popis ověření funkčnosti software](docs/05-overeni-funkcnosti.md) | Testovací prostředí, testovací scénáře (TC), ověření na reálných datech a statická kontrola kódu. |

Databázové schéma pro nasazení je uloženo v [database/schema.sql](database/schema.sql).

---

## Hlavní funkce systému

- **Dashboard a interaktivní mapa:** přehled rybníků v mapě (GeoJSON/OSM), časová osa satelitních a monitorovacích ukazatelů kvality vody, interaktivní analytické grafy a export dat.
- **Evidence rybníků:** pasport rybníků (katastrální údaje, hydrologické pořadí, plochy, objemy, správce povodí, hospodařící subjekt, středisko, bašta), správa příloh/dokumentů a napojených měřicích profilů.
- **Modul Rybníkář (Bilance fosforu $P_{\text{celk}}$):**
  - evidence vstupů (obsádka, přikrmování, hnojení, ostatní vstupy) a výstupů (výlov, odtěžení bahna, rybožraví predátoři),
  - podpora jednoletých i víceletých hospodářských cyklů bez výlovu,
  - výpočet DRP bilance fosforu (včetně prioritního využití individuálních konstant druhů ryb a záložního intervalu min–max),
  - výpočet indikátorů hospodaření (přírůstek, přežití podle druhů, RKK krmiv),
  - hromadný import z Excelu (`.xlsx`) včetně generování šablony s číselníky.
- **Monitoring kvality vody:** správa měřicích profilů (rybník, řeka, MMS), zadávání a vizualizace měření, řízené sdílení profilů mezi subjekty a příjem CSV dat přes zabezpečené REST API.
- **Řízení přístupu (RBAC + Row-Level Security):** 8 předdefinovaných rolí, oddělení plných hospodářských dat (`full`) od agregované DRP bilance (`drp_aggregate`), omezení viditelnosti dat dle subjektu/povodí, auditní log a soft-delete (koš).

---

## Technologický stack

- **Backend:** PHP 8.1+, Nette Framework 3.2 (`nette/application`, `nette/security`, `nette/forms`, `nette/di`), Latte 3, Dibi 5
- **Databáze:** MySQL 8 / MariaDB 10.4+ (`utf8mb4`)
- **Frontend:** Bootstrap 5, Chart.js, TomSelect, Leaflet / GeoJSON, Font Awesome
- **Import / Export:** PhpSpreadsheet 5.3 (`.xlsx`)

---

## Rychlé spuštění (lokální vývoj)

1. Naklonujte repozitář a nainstalujte závislosti:
   ```bash
   composer install
   ```
2. Vytvořte databázi a importujte schéma:
   ```bash
   mysql -u root -p sysphos_rusalka < database/schema.sql
   ```
3. Zkopírujte šablonu lokální konfigurace a doplňte přihlašovací údaje k DB a API:
   ```bash
   cp config/local.neon.example config/local.neon
   ```
4. Zajistěte právo zápisu do adresářů `temp/`, `log/` a `storage/`.
5. Nastavte kořenový adresář webového serveru (Apache/Nginx) na složku `www/` nebo spusťte vestavěný server:
   ```bash
   php -S localhost:8000 -t www
   ```

Podrobný instalační a nasazovací postup je uveden v [Programátorské dokumentaci](docs/04-programatorska-dokumentace.md).
