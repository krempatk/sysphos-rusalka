# iv) Programátorská dokumentace

**Informační systém RUSALKA (IS Sysphos)** – *Systémová podpora pro vyrovnanou bilanci fosforu v rybničních soustavách*  
**Projekt TA ČR:** SS07010043

---

## 1. Struktura zdrojového kódu

Projekt je organizován podle standardů Nette Framework 3.2 (PSR-4 autoloading `App\` → `app/`):

```text
sysphos-rusalka/
├── app/
│   ├── Bootstrap.php                      # Inicializace Nette DI kontejneru, Tracy a konfigurace
│   ├── Core/
│   │   └── RouterFactory.php              # Definice URL rout (/api/<action>, <presenter>/<action>[/<id>])
│   ├── Model/
│   │   ├── DbRepository.php               # Centrální datová vrstva (Dibi 5), applyPondSecurity(), audit log
│   │   ├── BalanceIndicatorService.php    # Výpočet indikátorů hospodaření (přírůstek, přežití, RKK)
│   │   ├── MyAuthenticator.php            # Autentizace uživatelů proti ubli_contacts
│   │   ├── UserRepository.php             # Pomocné operace nad uživateli
│   │   └── Security/
│   │       └── MyAuthorizator.php         # RBAC (MODULES, RESOURCE_MAP) + Row-Level Security
│   └── Presentation/
│       ├── @layout.latte                  # Hlavní šablona aplikace (navigace, hlavička, TomSelect)
│       ├── Base/SecuredPresenter.php      # Základní presenter pro autentizované sekce
│       ├── Sign/                          # Přihlášení a odhlášení (2h timeout)
│       ├── Dashboard/                     # Mapa, časová osa a analytické grafy
│       ├── Pond/                          # Evidence a pasport rybníků
│       ├── Balance/                       # Modul Rybníkář (bilance fosforu, DRP, editace)
│       ├── BalanceConstant/               # Správa bilančních konstant a rozsahů ryb
│       ├── MeasurementPoint/              # Správa monitorovacích profilů a sdílení
│       ├── Measurement/                   # Evidence a správa naměřených dat
│       ├── Document/                      # Správa a stahování příloh
│       ├── Catalog/                       # Centrální hierarchický číselník
│       ├── Contact/                       # Správa uživatelů a kontaktů
│       ├── Role/                          # Správa rolí, access_policies a XLSX export matice
│       ├── AuditLog/                      # Prohlížení auditního logu
│       ├── Trash/                         # Koš (obnovení a trvalé mazání soft-deleted záznamů)
│       ├── Api/ApiPresenter.php           # REST endpoint pro příjem CSV měření
│       ├── Components/                    # Znovupoužitelné komponenty (ImportControl, AnalyticsControl, ...)
│       └── Traits/                        # Sdílené traity (ListPresenterTrait, MapTrait, ApiProxyTrait, ...)
├── config/
│   ├── common.neon                        # Společná konfigurace aplikace, session, Latte
│   ├── services.neon                      # Registrace služeb a Dibi připojení
│   └── local.neon.example                 # Šablona lokální konfigurace (hesla a API tokeny)
├── database/
│   └── schema.sql                         # Kompletní DDL schéma databáze
├── docs/                                  # Dokumentace pro TA ČR (kapitoly i–v) + screenshoty
├── www/                                   # Veřejný kořen webu (index.php, css, js, files)
├── composer.json                          # PHP závislosti a skripty (phpstan, tester)
└── phpstan.neon                           # Konfigurace statické analýzy
```

---

## 2. Klíčové třídy a jejich odpovědnosti

| Třída | Soubor | Odpovědnost |
| :--- | :--- | :--- |
| `App\Bootstrap` | `app/Bootstrap.php` | Sestavení DI kontejneru, načtení `common.neon`, `services.neon` a volitelného `local.neon`, zapnutí Tracy v debug režimu pro localhost. |
| `App\Model\DbRepository` | `app/Model/DbRepository.php` | Veškerá komunikace s databází přes Dibi 5, centrální bezpečnostní filtr `applyPondSecurity()`, přepočet bilancí `recalculatePondBalance()`, auditní logování `logAudit()`. |
| `App\Model\Security\MyAuthorizator` | `app/Model/Security/MyAuthorizator.php` | Implementace `Nette\Security\Authorizator` – ověření modulových oprávnění (`MODULES`, `RESOURCE_MAP`) a datových politik (`SCOPE::ALL`, `SCOPE::SUBJECT`, `SCOPE::ASSIGNED`). |
| `App\Presentation\Balance\BalancePresenter` | `app/Presentation/Balance/BalancePresenter.php` | Zobrazení a editace bilancí, přepínání režimu `isDrpOnlyView()`, výpočet DRP bilance `calculateDrpBalance()`, kumulace víceletých cyklů, formátování věkových indexů ryb. |
| `App\Model\BalanceIndicatorService` | `app/Model/BalanceIndicatorService.php` | Výpočet indikátorů hospodaření (přírůstek, přežití podle druhů ryb, RKK). |
| `App\Presentation\Components\ImportControl` | `app/Presentation/Components/ImportControl.php` | Generování `.xlsx` šablony s datovou validací z číselníků a hromadný import bilančních dat. |
| `App\Presentation\Role\RolePresenter` | `app/Presentation/Role/RolePresenter.php` | Správa rolí a `access_policies`, export kompletní matice oprávnění do Excelu (`handleExportXlsx`). |

---

## 3. Ukázky klíčového zdrojového kódu

Kompletní zdrojový kód je součástí tohoto GitHub repozitáře. Níže jsou uvedeny ukázky tří klíčových mechanismů aplikace.

### 3.1 Centrální Row-Level Security pro rybníky (`app/Model/DbRepository.php`)
```php
public function applyPondSecurity(Dibi\Fluent $query, array $userRoleIds, ?int $subjectId, string $tableAlias = null): void
{
	if (empty($userRoleIds)) {
		$query->where('1=0');
		return;
	}

	$rolesDefinitions = $this->findRolesAccessPolicies($userRoleIds);
	$bestScope = null;
	foreach ($rolesDefinitions as $roleDef) {
		$policies = json_decode($roleDef->access_policies ?? '{}', true);
		$scope = $policies['ponds']['scope'] ?? null;
		if ($scope === 'all') { $bestScope = 'all'; break; }
		if ($scope === 'subject') { $bestScope = 'subject'; }
	}

	if ($bestScope === 'subject') {
		if (!$subjectId) { $query->where('1=0'); return; }
		$subject = $this->findCatalogById((int)$subjectId);
		if (!$subject) { $query->where('1=0'); return; }

		$prefix = $tableAlias ? $tableAlias . '.' : '';
		switch ($subject->catalog_type) {
			case 'economic_entity':
				$query->where($prefix . 'economic_entity = %i', $subjectId);
				break;
			case 'center':
				$query->where($prefix . 'center = %i', $subjectId);
				break;
			case 'bastion':
				$query->where($prefix . 'bastion = %i', $subjectId);
				break;
			case 'orp':
				$query->where($prefix . 'orp = %i', $subjectId);
				break;
			case 'region':
				$query->where($prefix . 'region = %i', $subjectId);
				break;
			case 'manager':
				$query->where($prefix . 'catchment = %i OR JSON_CONTAINS(' . $prefix . 'watercourse, %s, %s)', $subjectId, (string)$subjectId, '$');
				break;
			default:
				$query->where('1=0');
				break;
		}
	} elseif ($bestScope === null) {
		$query->where('1=0');
	}
}
```

### 3.2 Vyhodnocení režimu DRP agregace (`app/Presentation/Balance/BalancePresenter.php`)
```php
public function isDrpOnlyView(): bool
{
	$identity = $this->getUser()->getIdentity();
	if (!$identity) return true;
	$userRolesJson = $identity->getData()['roles'] ?? '[]';
	$userRoleIds = json_decode($userRolesJson, true);
	if (empty($userRoleIds) || !is_array($userRoleIds)) return true;

	$rolesDefinitions = $this->dbRepository->findRolesAccessPolicies($userRoleIds);
	$hasDrp = false;
	foreach ($rolesDefinitions as $roleDef) {
		$policies = json_decode($roleDef->access_policies ?? '{}', true);
		$scope = $policies['balance_detail']['scope'] ?? null;
		if ($scope === 'full') {
			return false;
		}
		if ($scope === 'drp_aggregate') {
			$hasDrp = true;
		}
	}
	return $hasDrp;
}
```

### 3.3 Nastavení expirace přihlášení (`app/Presentation/Sign/SignPresenter.php`)
```php
public function signInFormSucceeded(Form $form, \stdClass $data): void
{
	try {
		$this->getUser()->setExpiration('2 hours');
		$this->getUser()->login($data->username, $data->password);
		$this->redirect('Dashboard:default');
	} catch (AuthenticationException $e) {
		$form->addError('Nesprávné přihlašovací jméno nebo heslo.');
	}
}
```

---

## 4. Instalace a nasazení

### 4.1 Požadavky na prostředí
- **PHP:** 8.1 nebo vyšší (rozšíření `mysqli`, `pdo_mysql`, `mbstring`, `json`, `zip`, `xml`, `gd`, `curl`, `intl`)
- **Databáze:** MySQL 8.0+ nebo MariaDB 10.4+
- **Webový server:** Apache 2.4 (`mod_rewrite`) nebo Nginx
- **Správce balíčků:** Composer 2.x

### 4.2 Postup instalace
1. **Stažení zdrojového kódu a závislostí:**
   ```bash
   git clone https://github.com/krempatk/sysphos-rusalka.git
   cd sysphos-rusalka
   composer install --no-dev --optimize-autoloader
   ```
2. **Vytvoření databáze a import schématu:**
   ```bash
   mysql -u root -p -e "CREATE DATABASE sysphos_rusalka CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   mysql -u root -p sysphos_rusalka < database/schema.sql
   ```
3. **Konfigurace prostředí (`config/local.neon`):**
   Zkopírujte `config/local.neon.example` na `config/local.neon` a vyplňte parametry databáze (`parameters.database`) a přístupové údaje k API (`parameters.api`).
4. **Oprávnění k adresářům:**
   Webový server musí mít právo zápisu do `temp/`, `log/`, `storage/documents/` a `www/files/measurements/`.
5. **Konfigurace webového serveru:**
   DocumentRoot musí směřovat výhradně do adresáře `www/`. Adresáře `app/`, `config/`, `database/`, `log/`, `storage/`, `temp/` a `vendor/` nesmí být veřejně dostupné přes HTTP.
6. **Vymazání cache při nasazení aktualizace:**
   Po každé změně NEON konfigurace nebo šablon vymažte obsah adresáře `temp/cache/`.

### 4.3 Vývojářské příkazy
- **Kontrola syntaxe PHP:** `php -l <soubor.php>`
- **Statická analýza kódu:** `composer phpstan`
- **Spuštění testů (Nette Tester):** `composer tester`
