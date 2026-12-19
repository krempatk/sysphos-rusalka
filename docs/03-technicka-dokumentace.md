# iii) Technická dokumentace

**Informační systém RUSALKA (IS Sysphos)** – *Systémová podpora pro vyrovnanou bilanci fosforu v rybničních soustavách*  
**Projekt TA ČR:** SS07010043

---

## 1. Architektura systému

IS RUSALKA je navržen jako třívrstvá webová aplikace na platformě **PHP 8.1+ / Nette Framework 3.2** s relační databází **MySQL / MariaDB** a responzivním frontendem (**Bootstrap 5**, **Chart.js**, **Leaflet**, **TomSelect**). Aplikace využívá návrhový vzor **MVP (Model–View–Presenter)** se vstřikováním závislostí (Dependency Injection).

```mermaid
flowchart LR
    U["Uživatel (Webový prohlížeč)"] -->|HTTPS / AJAX| W["Webový server (Apache / Nginx)\nwww/index.php"]
    EXT_CSV["Externí snímače / skripty"] -->|HTTP Basic POST /api/import| W

    subgraph APP["Aplikační vrstva (Nette 3.2 / PHP 8.1+)"]
        R["RouterFactory"] --> P["Presentery\n(Dashboard, Pond, Balance, Measurement,\nMeasurementPoint, Role, Catalog, ...)"]
        P --> SEC["Bezpečnost\nMyAuthenticator + MyAuthorizator"]
        P --> SRV["Služby & Komponenty\nBalanceIndicatorService, ImportControl,\nAnalyticsControl, DocumentsControl"]
        P --> REPO["Datová vrstva\nDbRepository (Dibi 5)"]
        SRV --> REPO
    end

    W --> R
    REPO -->|SQL / PDO-MySQLi| DB[("MySQL / MariaDB\nsysphos_rusalka")]
    P -->|REST Proxy + Cache| API1["rwqforecast.com/api\n(Satelitní & kvalita vody)"]
    P -->|REST Proxy + Cache| API2["geojson.urbido.cz/api\n(GeoJSON geometrie rybníků)"]
    SRV -->|XLSX| XLS["PhpSpreadsheet 5.3"]
```

### Použité klíčové principy návrhu
- **Dependency Injection (`Nette\DI`):** Služby, databázové připojení (`Dibi\Connection`), autentizace a autorizace jsou konfigurovány deklarativně v NEON souborech (`config/common.neon`, `config/services.neon`, `config/local.neon`).
- **Oddělení konfigurace prostředí:** Citlivé údaje (hesla k DB, API klíče) jsou izolovány v `config/local.neon` mimo verzovací systém.
- **Komponentová architektura:** Znovupoužitelné prvky UI (filtry, stránkování, řazení, dokumenty, analytické grafy, Excel import) jsou zapouzdřeny jako samostatné `Nette\Application\UI\Control` komponenty.
- **Sdílené chování přes Traity:** `ListPresenterTrait`, `UserSettingsTrait`, `MapTrait`, `ApiProxyTrait`, `MeasurementVisualizationTrait` eliminují duplicitu kódu mezi presentery.

---

## 2. Bezpečnostní návrh (Autentizace, RBAC a Row-Level Security)

### 2.1 Autentizace a správa relace
- Přihlašování obsluhuje `App\Model\MyAuthenticator` proti tabulce `ubli_contacts` (ověření hesla přes `Nette\Security\Passwords` / bcrypt).
- Po úspěšném přihlášení se do identity uloží ID uživatele, e-mail, jméno, přiřazené role (`roles`) a vazba na subjekt (`subject_id`).
- Platnost relace je omezena na **2 hodiny nečinnosti** (`session.expiration: 2 hours` v `config/common.neon` + `$user->setExpiration('2 hours')` v `SignPresenter`).
- Všechny chráněné presentery dědí z `App\Presentation\Base\SecuredPresenter`, který při neplatné relaci přesměruje uživatele na přihlášení s hláškou o vypršení relace.

### 2.2 Dvoustupňová autorizace (`MyAuthorizator`)
Autorizace v `App\Model\Security\MyAuthorizator::isAllowed()` probíhá ve dvou krocích:
1. **Modulové oprávnění (RBAC):** Ověří se, zda alespoň jedna z rolí uživatele obsahuje požadované ID oprávnění z `RESOURCE_MAP` (např. `Balance:edit => [12, 2]`).
2. **Oprávnění na úrovni záznamu (Row-Level Security):** Pro konkrétní záznam (`$resourceId`) se vyhodnotí `access_policies` role:
   - `scope: all` – přístup ke všem záznamům v IS.
   - `scope: subject` – přístup omezen na záznamy v gesci `subject_id` uživatele.

### 2.3 Centrální filtrování rybníků (`DbRepository::applyPondSecurity`)
Každý seznamový dotaz nad rybníky a bilancemi prochází centrální metodou `DbRepository::applyPondSecurity()`. Při `scope = subject` se typ subjektu dynamicky vyhodnocuje podle `ubli_catalogs.catalog_type`:
- `economic_entity` → `p.economic_entity = subject_id`
- `center` → `p.center = subject_id`
- `bastion` → `p.bastion = subject_id`
- `orp` → `p.orp = subject_id`
- `region` → `p.region = subject_id`
- `manager` (správce povodí) → `p.catchment = subject_id OR JSON_CONTAINS(p.watercourse, subject_id, '$')`
- neznámý nebo nepřiřazený rozsah → **fail-closed (`1=0`)**.

### 2.4 Oddělení plných dat a DRP agregace (`balance_detail`)
Metoda `BalancePresenter::isDrpOnlyView()` vyhodnocuje politiku `balance_detail.scope`:
- `full` – zobrazí plná hospodářská data (skupinový rozpad, detailní řádky, výběr sloupců, rozšířený filtr).
- `drp_aggregate` – zobrazí pouze agregovanou DRP bilanci fosforu a indikátory hospodaření; detailní položky hospodaření jsou v šabloně skryty.

---

## 3. Datový model (ER diagram a popis tabulek)

Databáze používá engine **InnoDB** a kódování **utf8mb4**. Kompletní DDL schéma je uloženo v [database/schema.sql](../database/schema.sql).

```mermaid
erDiagram
    ubli_catalogs ||--o{ ubli_catalogs : "parent_id (hierarchie)"
    ubli_catalogs ||--o{ ubli_contacts : "subject_id"
    ubli_catalogs ||--o{ ubli_documents : "document_type_id"
    ubli_catalogs ||--o{ ubli_measurement_points : "subject_id"
    ubli_ponds ||--o{ ubli_balance_data : "pond_id"
    ubli_ponds ||--o{ ubli_measurement_points : "pond_id"
    ubli_measurement_points ||--o{ ubli_measurements : "point_id"

    ubli_ponds {
        int id PK
        varchar name
        bigint osm_id
        varchar zabaged_id
        int economic_entity FK
        int center FK
        int bastion FK
        decimal area_pond
        decimal volume_storage
        int orp FK
        int region FK
        int catchment FK
        text watercourse
        datetime deleted_at
    }

    ubli_balance_data {
        int id PK
        int pond_id FK
        int year
        int balance_group_id FK
        int balance_item_id FK
        int row_index
        text value
    }

    ubli_catalogs {
        int id PK
        varchar catalog_type
        varchar name
        int parent_id FK
        varchar data_type
        tinyint ext
        datetime deleted_at
    }

    ubli_measurement_points {
        int id PK
        int pond_id FK
        int subject_id FK
        text shared_subjects
        varchar name
        tinyint type
        varchar coordinates_gps
        datetime deleted_at
    }

    ubli_measurements {
        int id PK
        int point_id FK
        int unit_id FK
        decimal value
        datetime measurement_time
        timestamp deleted_at
    }

    ubli_contacts {
        int id PK
        varchar name
        varchar email
        int subject_id FK
        varchar password
        text roles
        text settings
        datetime deleted_at
    }

    ubli_roles {
        int id PK
        varchar name
        json permissions
        json access_policies
    }

    ubli_documents {
        int id PK
        varchar module
        int parent_id
        int document_type_id FK
        varchar name
        varchar file_path
        varchar mime_type
        int file_size
        timestamp deleted_at
    }

    ubli_audit_log {
        int id PK
        int user_id
        int subject_id
        varchar action
        varchar entity_table
        int entity_id
        json old_values
        json new_values
        varchar ip_address
        timestamp created_at
    }
```

### Popis tabulek
| Tabulka | Účel |
| :--- | :--- |
| `ubli_ponds` | Pasport rybníků (katastrální, hydrologické, prostorové a organizační údaje), soft-delete přes `deleted_at`. |
| `ubli_balance_data` | EAV/pivotní úložiště bilančních dat pro rybník, rok, skupinu (`balance_group_id`), položku (`balance_item_id`) a řádek (`row_index`). |
| `ubli_catalogs` | Centrální hierarchický číselník: subjekty, střediska, bašty, ORP, kraje, správci povodí, druhy ryb (`fish_species`), struktura bilance (`balance_module`, `balance_group`, `balance_item`), krmiva, hnojiva, bilanční konstanty (`balance_constant`) a globální rozsah ryb (`fish_constant_min`, `fish_constant_max`). |
| `ubli_measurement_points` | Monitorovací profily (MMS, rybník, řeka) s vazbou na rybník, vlastníka (`subject_id`) a JSON seznam sdílených subjektů (`shared_subjects`). |
| `ubli_measurements` | Časové řady naměřených hodnot s vazbou na profil (`point_id`) a měřenou veličinu (`unit_id`). |
| `ubli_contacts` | Uživatelské účty, hash hesla, JSON pole ID rolí (`roles`), uživatelské předvolby (`settings`) a vazba na subjekt. |
| `ubli_roles` | Definice rolí – JSON pole modulových oprávnění (`permissions`) a JSON datových politik (`access_policies`). |
| `ubli_documents` | Metadata a odkazy na přílohy/dokumenty navázané na entity systému (`module`, `parent_id`). |
| `ubli_audit_log` | Auditní stopa operací (`INSERT`, `UPDATE`, `DELETE`, `LOGIN`) včetně JSON snímku původních a nových hodnot. |

---

## 4. Klíčové výpočetní algoritmy

### 4.1 Bilance celkového fosforu ($P_{\text{celk}}$)
Výpočty probíhají v `BalancePresenter` a `DbRepository::recalculatePondBalance()`:
- **Standardní vstupy a výstupy (krmiva, hnojiva, obsádka, výlov):**
  $$P_{\text{celk}}\ [\text{kg/rok}] = \frac{\text{Hmotnost}\ [\text{kg}] \times \text{Konstanta } P_{\text{celk}}\ [\text{g/kg}]}{1000}$$
- **Odtěžení bahna (skupina `13304`):**
  $$P_{\text{celk, bahno}}\ [\text{kg/rok}] = \frac{\text{Objem}\ [\text{m}^3] \times P_{\text{celk}}\ [\text{g/m}^3]}{1000}$$
  Odtěžení bahna je vykazováno samostatně mimo běžnou DRP bilanci vstupů/výstupů.
- **Rybožraví predátoři:**
  $$P_{\text{celk, predátoři}}\ [\text{kg/rok}] = \frac{\text{Počet} \times \text{Dny} \times \text{Spotřeba ryb}\ [\text{g/den}]}{1000} \times \frac{8{,}2}{1000}$$
- **Priorita rybích konstant (individuální vs. globální rozsah):**
  Pro rybí skupiny (obsádka, výlov) se nejprve hledá individuální konstanta zadaná u konkrétního druhu v jednotném číselníku `fish_species`. Pokud není vyplněna, aplikuje se globální rozsah `[min, max]` a výsledek se vypočte jako bodová i intervalová hodnota (`min`–`max`).
- **Víceletý hospodářský cyklus:**
  Pokud rybník v roce $Y$ neměl výlov (`hasPondHarvestInYear`), je označen jako bez výlovu. V roce výlovu metoda `findUnharvestedCycleYears()` dohledá souvislé předchozí roky bez výlovu a nakumuluje jejich vstupy do celkové bilance cyklu.
- **Přepočet na hektar:** Všechny souhrnné metriky se přepočítávají na jednotkovou plochu rybníka (`area_pond` [ha]).

### 4.2 Indikátory hospodaření (`BalanceIndicatorService`)
Služba `App\Model\BalanceIndicatorService` na základě nakumulovaných dat cyklu počítá:
- **Celkový přírůstek ryb** [kg/rok a kg/ha] nad definovanou množinou produkčních kategorií (`GAIN_CATEGORIES`),
- **Přežití podle hlavních druhů ryb** [%] (Kapr, Lín, Maréna, Peleď, Štika, Candát, Sumec, Amur, Tolstolobik, Tolstolobec, Okoun) mapováním dílčích věkových kategorií (`SPECIES_MAPPING`),
- **Relativní krmný koeficient (RKK)** pro obiloviny a krmné směsi (`RKK_FEEDS`).

---

## 5. Externí a interní rozhraní (API a import/export)

| Rozhraní | Směr | Protokol / Formát | Autentizace | Popis |
| :--- | :--- | :--- | :--- | :--- |
| `/api/import` (`ApiPresenter`) | Příchozí | HTTP POST, CSV | HTTP Basic (`urbido:<token>`) | Automatický příjem a uložení měření ve formátu CSV do `www/files/measurements`. |
| `https://rwqforecast.com/api` | Odchozí (proxy) | HTTPS REST / JSON | E-mail + heslo (Bearer/session) | Načítání satelitních a predikčních dat kvality vody přes `ApiProxyTrait` s kešováním. |
| `https://geojson.urbido.cz/api` | Odchozí (proxy) | HTTPS REST / GeoJSON | Dle konfigurace | Načítání polygonů a geometrie rybníků pro mapový podklad. |
| Excel Import (`ImportControl`) | Příchozí / Odchozí | `.xlsx` (PhpSpreadsheet) | Webová relace (`Balance:edit`) | Generování validované šablony s listem *Číselníky* a hromadný import bilancí. |
| Export matice rolí (`RolePresenter`) | Odchozí | `.xlsx` (PhpSpreadsheet) | Webová relace (Globální admin) | Export kompletní matice modulových oprávnění a datových politik všech rolí. |
