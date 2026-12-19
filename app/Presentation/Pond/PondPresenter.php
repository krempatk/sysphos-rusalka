<?php

declare(strict_types=1);

namespace App\Presentation\Pond;

use Nette;
use Dibi;
use Nette\Application\UI\Form;
use Nette\Utils\Json;
use Nette\Http\IResponse;
use Nette\Utils\Paginator;
use App\Presentation\Components\PaginatorControl;
use App\Model\DbRepository;
use App\Presentation\Components\PaginatorItemsPerPageControl;
use App\Presentation\Base\SecuredPresenter;
use App\Presentation\Traits\ListPresenterTrait;
use App\Presentation\Traits\ApiProxyTrait;
use App\Presentation\Traits\MapTrait;
use App\Presentation\Traits\UserSettingsTrait;
use App\Presentation\Traits\MeasurementVisualizationTrait;
use App\Presentation\Components\DocumentControl\DocumentControl;
use Nette\Utils\Strings;

// Pro sjednocení zabezpečení použijeme SecuredPresenter jako základní třídu.
final class PondPresenter extends SecuredPresenter
{
	use UserSettingsTrait;
	use MapTrait;
	use ListPresenterTrait;
	use ApiProxyTrait; // Use the new trait
	use MeasurementVisualizationTrait;

	private ?\Dibi\Row $pond = null;
	private ?\Dibi\Fluent $pondsQuery = null;
	protected ?Paginator $paginator = null;
	private array $allColumns = [];
	private array $visibleColumns = [];

	// Persistent parameters for list views, defined here with presenter-specific defaults.
	#[Nette\Application\Attributes\Persistent]
	public int $page = 1;
	#[Nette\Application\Attributes\Persistent]
	public int $itemsPerPage = 15;
	#[Nette\Application\Attributes\Persistent]
	public string $sortBy = 'name';
	#[Nette\Application\Attributes\Persistent]
	public string $sortDir = 'ASC';

	#[Nette\Application\Attributes\Persistent]
	public array $filter = [];
	
	#[Nette\Application\Attributes\Persistent]
	public string $activeWidgetTab = 'mapa-widget-tab';

	#[Nette\Application\Attributes\Persistent]
	public ?int $pondId = null;

	#[Nette\Application\Attributes\Persistent]
	public array $analyticsFrames = ['f1'];

	private array $filterConfig = [];

	private string $geoJsonApiUrl;
    private string $documentStoragePath;

    public function __construct(
        private DbRepository $dbRepository,
        private Nette\Caching\Storage $cacheStorage,
        string $documentStoragePath, // Přidáme závislost na cestě k úložišti
        array $apiCredentials, // Nette automaticky předá parametry z config.neon
    ) {
        $this->apiLoginEmail = $apiCredentials['loginEmail'];
        $this->apiPassword = $apiCredentials['password'];
		$this->geoJsonApiUrl = $apiCredentials['geoJsonApiUrl'];
        $this->initializeApiProxyTrait($this, $this->cacheStorage); // Initialize the trait with cache
        $this->apiBaseUrl = $apiCredentials['baseUrl'];
        $this->documentStoragePath = $documentStoragePath;
    }

	private function getPondsQuery(): Dibi\Fluent
	{
		if (empty($this->filterConfig)) {
			if (empty($this->allColumns)) {
				$this->allColumns = $this->getColumnsMetadata();
			}
			$this->initializeFilterConfig();
		}
		$query = $this->dbRepository->getPondsGridQuery($this->filter, $this->filterConfig);
		// Metoda applyAccessPolicies bude nyní také používat repository
		$this->applyAccessPolicies($query);
		return $query;
	}

	public function actionDefault(): void
	{

		// --- Column and Settings Logic ---
		$settings = $this->getUserSettings();
		$this->allColumns = $this->getColumnsMetadata();
		$this->initializeFilterConfig();

		// Load visible columns from user settings
		$userVisibleColumns = $settings['pondList']['visibleColumns'] ?? null;
		if ($userVisibleColumns) {
			$this->visibleColumns = $userVisibleColumns;
			// Sanitize: Filter out any saved columns that no longer exist in the database.
			// This prevents errors if a column is ever removed from the 'ubli_ponds' table.
			$this->visibleColumns = array_filter(
				$this->visibleColumns,
				fn($column) => isset($this->allColumns[$column])
			);
		} else {
			// Default columns if not set by user
			$this->visibleColumns = ['id', 'name', 'land_owner', 'area_pond'];
		}

		// Load items per page from user settings
		$storedItemsPerPage = $settings['pondList']['itemsPerPage'] ?? null;

		// If the user visits the page for the first time in a session (no URL parameter)
		// and has a saved setting, we apply it.
		if ($storedItemsPerPage !== null && $this->getParameter('itemsPerPage') === null) {
			$this->itemsPerPage = $storedItemsPerPage;
		}

		// Pokud se aktuální hodnota (z URL nebo výchozí) liší od uložené, uložíme novou pro příští návštěvu.
		if ($this->itemsPerPage !== $storedItemsPerPage) {
			if (!isset($settings['pondList']) || !is_array($settings['pondList'])) {
				$settings['pondList'] = [];
			}
			$settings['pondList']['itemsPerPage'] = $this->itemsPerPage;
			$this->saveUserSettings($settings);
		}

		// Umožníme řazení podle všech viditelných sloupců.
		// Jako výchozí sloupec pro řazení použijeme 'name', pokud je viditelný.
		// Pokud není, použijeme první viditelný sloupec, což činí řešení robustním.
		$defaultSortBy = 'id'; // Fallback pro případ, že by nebyly žádné viditelné sloupce.
		if (in_array('name', $this->visibleColumns, true)) {
			$defaultSortBy = 'name';
		} elseif (!empty($this->visibleColumns)) {
			$defaultSortBy = $this->visibleColumns[0];
		}
		$this->sanitizeSorting($this->visibleColumns, $defaultSortBy);
	}

	public function handleUpdateFilters(): void
	{
		$httpRequest = $this->getHttpRequest();
		if ($httpRequest->isMethod('POST')) {
			$postData = $httpRequest->getPost();
			$cleanFilter = [];
			foreach ($postData as $key => $value) {
				if ($key === '_do') {
					continue;
				}
				if (is_array($value)) {
					$filteredArray = array_values(array_filter($value, fn($v) => $v !== '' && $v !== null));
					if (!empty($filteredArray)) {
						$cleanFilter[$key] = $filteredArray;
					}
				} elseif ($value !== '' && $value !== null) {
					$cleanFilter[$key] = $value;
				}
			}
			$this->filter = $cleanFilter;
			$this->page = 1;
		}

		if ($this->isAjax()) {
			$this->redrawControl('list');
			$this->redrawControl('filterButton');
			$this->redrawControl('pondSelector');
		} else {
			$this->redirect('this');
		}
	}

	public function renderDefault(): void
	{
		// 1. Získáme základní dotaz se všemi aplikovanými filtry.
		$this->pondsQuery = $this->getPondsQuery();

		// 2. Získáme pole ID všech vyfiltrovaných rybníků.
		// Klonujeme dotaz, abychom neovlivnili původní, a vybereme jen ID.
		// `fetchPairs()` je efektivní způsob, jak získat pole ID.
		$allFilteredIds = (clone $this->pondsQuery)->select('id')->fetchPairs(null, 'id');

		// 3. Připravíme data pro mapu (select box a polygony), ale pouze pokud je mapa zapnutá.
		$this->template->pondsForSelect = [];
		$features = [];
		$settings = $this->getUserSettings();
		$this->template->showMap = $settings['pondList']['showMap'] ?? false;

		// Pokud je mapa viditelná a máme nějaké vyfiltrované výsledky...
		$filteredOsmIds = [];
		if ($this->template->showMap && !empty($allFilteredIds)) {
			// 3a. Načteme data pro select box na mapě.
			$allRoles = json_decode($this->getUser()->getIdentity()->getData()['roles'] ?? '[]', true);
			$this->template->pondsForSelect = $this->dbRepository->findPondsOsmData($allFilteredIds); // Zde už ID jsou vyfiltrovaná

			// 3b. Místo generování GeoJSON jen získáme pole OSM ID.
			$filteredOsmIds = array_filter(
				array_map(fn($p) => $p->osm_id, $this->template->pondsForSelect)
			);
		}

		// --- Measurement Points Data (for the map) ---
		$identity = $this->getUser()->getIdentity();
		$pointsForMap = $this->dbRepository->findMeasurementPointsForMap(
			null, null, 
			json_decode($identity->getData()['roles'] ?? '[]', true), 
			$identity->getData()['subject_id'] ?? null);
		$pointFeatures = [];
		foreach ($pointsForMap as $point) {
			$coords = explode(',', $point->coordinates_gps);
			if (count($coords) === 2 && is_numeric(trim($coords[0])) && is_numeric(trim($coords[1]))) {
				$lat = (float)trim($coords[0]);
				$lon = (float)trim($coords[1]);
				$pointFeatures[] = [
					'type' => 'Feature',
					'properties' => [
						'id' => $point->id,
						'pond_id' => $point->pond_id ?? null,
						'name' => $point->name,
						'type' => $point->type,
						'variables' => $point->variables ?? null,
						'unit_ids' => $point->unit_ids ?? null,
						'min_time' => isset($point->min_time) ? ($point->min_time instanceof \DateTimeInterface ? $point->min_time->format('d.m.Y') : $point->min_time) : null,
						'max_time' => isset($point->max_time) ? ($point->max_time instanceof \DateTimeInterface ? $point->max_time->format('d.m.Y') : $point->max_time) : null,
					],
					'geometry' => ['type' => 'Point', 'coordinates' => [$lon, $lat]],
				];
			}
		}
		$this->template->measurementPointsGeoJson = Json::encode(['type' => 'FeatureCollection', 'features' => $pointFeatures]);

		// 4. Sestavíme finální GeoJSON. Pokud se mapa nezobrazuje nebo nejsou data, bude prázdný.
		$this->template->pondsGeoJson = Json::encode([
			'type' => 'FeatureCollection',
			'features' => $features,
		]);
		$this->template->filteredOsmIds = Json::encode($filteredOsmIds);

		// 5. Zpracujeme paginaci a načteme data pro tabulku (pouze aktuální stránku).
		$this->paginator = new Paginator();
		$this->paginator->setPage($this->page);
		$this->paginator->setItemsPerPage($this->itemsPerPage);
		$this->paginator->setItemCount($this->pondsQuery->count());

		if ($this->paginator->getPage() !== $this->page) {
			$this->redirect('this', ['page' => $this->paginator->getPage()]);
		}
		$orderBy = new Dibi\Expression('%n %sql', $this->sortBy, $this->sortDir);
		if ($this->sortBy === 'id') {
			$orderBy = new Dibi\Expression('CAST(id AS UNSIGNED) %sql', $this->sortDir);
		}
		$ponds = $this->pondsQuery
			->orderBy($orderBy)
			->limit($this->paginator->getLength())
			->offset($this->paginator->getOffset())
			->fetchAll();

		// Příprava pro hromadné načtení názvů z číselníků (optimalizace dotazů)
		$allCadastralIds = [];
		$allManagerIds = [];
		$allEconomicEntityIds = [];
		$allCenterIds = [];
		$allBastionIds = [];
		$allRegionIds = [];
		$allOrpIds = [];
		$allUseCaseIds = [];
		$allWaterModeIds = [];
		foreach ($ponds as $pond) {
			if (!empty($pond->cadastral)) {
				$decoded = json_decode($pond->cadastral, true);
				$ids = is_array($decoded) ? $decoded : [$pond->cadastral];
				$allCadastralIds = array_merge($allCadastralIds, $ids);
			}
			if (!empty($pond->catchment) && $pond->catchment !== 0 && $pond->catchment !== '0') {
				$allManagerIds[] = $pond->catchment;
			}
			if (!empty($pond->watercourse)) {
				$decoded = json_decode($pond->watercourse, true);
				$ids = is_array($decoded) ? $decoded : [$pond->watercourse];
				$allManagerIds = array_merge($allManagerIds, $ids);
			}
			if (!empty($pond->economic_entity) && $pond->economic_entity !== 0 && $pond->economic_entity !== '0') $allEconomicEntityIds[] = $pond->economic_entity;
			if (!empty($pond->center) && $pond->center !== 0 && $pond->center !== '0') $allCenterIds[] = $pond->center;
			if (!empty($pond->bastion) && $pond->bastion !== 0 && $pond->bastion !== '0') $allBastionIds[] = $pond->bastion;
			if (!empty($pond->region) && $pond->region !== 0 && $pond->region !== '0') $allRegionIds[] = $pond->region;
			if (!empty($pond->orp) && $pond->orp !== 0 && $pond->orp !== '0') $allOrpIds[] = $pond->orp;
			if (!empty($pond->use_case) && $pond->use_case !== 0 && $pond->use_case !== '0') $allUseCaseIds[] = $pond->use_case;
			if (!empty($pond->water_mode) && $pond->water_mode !== 0 && $pond->water_mode !== '0') $allWaterModeIds[] = $pond->water_mode;
		}

		// Hromadné načtení názvů
		$cadastralNames = !empty($allCadastralIds) ? $this->dbRepository->findCatalogNames('cadastral', $allCadastralIds) : [];
		$managerNames = !empty($allManagerIds) ? $this->dbRepository->findCatalogNames('manager', $allManagerIds) : [];
		$economicEntityNames = !empty($allEconomicEntityIds) ? $this->dbRepository->findCatalogNames('economic_entity', $allEconomicEntityIds) : [];
		$centerNames = !empty($allCenterIds) ? $this->dbRepository->findCatalogNames('center', $allCenterIds) : [];
		$bastionNames = !empty($allBastionIds) ? $this->dbRepository->findCatalogNames('bastion', $allBastionIds) : [];
		$regionNames = !empty($allRegionIds) ? $this->dbRepository->findCatalogNames('region', $allRegionIds) : [];
		$orpNames = !empty($allOrpIds) ? $this->dbRepository->findCatalogNames('orp', $allOrpIds) : [];
		$useCaseNames = !empty($allUseCaseIds) ? $this->dbRepository->findCatalogNames('use_case', $allUseCaseIds) : [];
		$waterModeNames = !empty($allWaterModeIds) ? $this->dbRepository->findCatalogNames('water_mode', $allWaterModeIds) : [];

		// Transformace ID/JSON na čitelné názvy pro šablonu
		foreach ($ponds as $pond) {
			if (!empty($pond->cadastral)) {
				$decoded = json_decode($pond->cadastral, true);
				$ids = is_array($decoded) ? $decoded : [$pond->cadastral];
				$names = array_intersect_key($cadastralNames, array_flip($ids));
				$pond->cadastral = implode(', ', $names);
			}
			if (!empty($pond->catchment) && $pond->catchment !== 0 && $pond->catchment !== '0') {
				$pond->catchment = $managerNames[$pond->catchment] ?? null;
			} else {
				$pond->catchment = null;
			}
			if (!empty($pond->watercourse)) {
				$decoded = json_decode($pond->watercourse, true);
				$ids = is_array($decoded) ? $decoded : [$pond->watercourse];
				$names = array_intersect_key($managerNames, array_flip($ids));
				$pond->watercourse = implode(', ', $names);
			}
			if (!empty($pond->economic_entity) && $pond->economic_entity !== 0 && $pond->economic_entity !== '0') {
				$pond->economic_entity = $economicEntityNames[$pond->economic_entity] ?? null;
			} else {
				$pond->economic_entity = null;
			}
			if (!empty($pond->center) && $pond->center !== 0 && $pond->center !== '0') {
				$pond->center = $centerNames[$pond->center] ?? null;
			} else {
				$pond->center = null;
			}
			if (!empty($pond->bastion) && $pond->bastion !== 0 && $pond->bastion !== '0') {
				$pond->bastion = $bastionNames[$pond->bastion] ?? null;
			} else {
				$pond->bastion = null;
			}
			if (!empty($pond->region) && $pond->region !== 0 && $pond->region !== '0') {
				$pond->region = $regionNames[$pond->region] ?? null;
			} else {
				$pond->region = null;
			}
			if (!empty($pond->orp) && $pond->orp !== 0 && $pond->orp !== '0') {
				$pond->orp = $orpNames[$pond->orp] ?? null;
			} else {
				$pond->orp = null;
			}
			if (!empty($pond->use_case) && $pond->use_case !== 0 && $pond->use_case !== '0') {
				$pond->use_case = $useCaseNames[$pond->use_case] ?? null;
			} else {
				$pond->use_case = null;
			}
			if (!empty($pond->water_mode) && $pond->water_mode !== 0 && $pond->water_mode !== '0') {
				$pond->water_mode = $waterModeNames[$pond->water_mode] ?? null;
			} else {
				$pond->water_mode = null;
			}
		}
		$this->template->ponds = $ponds;
		$this->template->allColumns = $this->allColumns;
		$this->template->visibleColumns = $this->visibleColumns;

		// 6. Předáme zbývající proměnné do šablony.
		$this->template->paginator = $this->paginator;
		$this->template->itemCount = $this->paginator->getItemCount();
		$this->template->filter = $this->filter;

		// Předáme API token do šablony
		$this->template->apiToken = $this->getApiTokenForCurrentUser();

		// Předáme URL pro proxy endpointy, aby je JavaScript mohl bezpečně použít.
		// URL adresy obalíme do uvozovek přímo v presenteru, aby byly v JS platným řetězcem.
		// V Latte pak stačí použít |noescape.
		$this->template->wqDataProxyUrl = Json::encode($this->link('apiProxy!', ['endpoint' => 'get_wqdata_date']));
		$this->template->datesListProxyUrl = Json::encode($this->link('apiProxy!', ['endpoint' => 'get_dates_list']));
		$this->template->apiGeoJsonProxyUrl = Json::encode($this->geoJsonApiUrl . '/wq_points_results.php');

		// Do šablony předáme pouze konfiguraci filtrů pro aktuálně viditelné sloupce.
		$this->template->wmsLayers = $this->getWmsLayersConfig();
		// Tím zajistíme, že se ve formuláři zobrazí jen relevantní políčka.
		$this->template->filterConfig = array_filter(
			$this->filterConfig,
			fn($key) => in_array($key, $this->visibleColumns, true),
			ARRAY_FILTER_USE_KEY
		);
		$this->template->sortBy = $this->sortBy;
		$this->template->sortDir = $this->sortDir;

		// 7. Při AJAXovém požadavku překreslíme všechny relevantní snippety a pošleme data pro mapu.
		if ($this->isAjax()) {
			$this->redrawControl('filterButton');
			$this->redrawControl('list');
			// Přidáme překreslení select boxu a odeslání GeoJSON dat v payloadu.
			$this->redrawControl('pondSelector');
			$this->payload->filteredOsmIds = $this->template->filteredOsmIds;
		}
	}

	public function actionShow(int $id): void
	{
		$this->pondId = $id;
		$this->loadPond($id);
		if (!$this->pond) {
			$this->error('Rybník nebyl nalezen.');
		}

		// Ověříme, zda má uživatel právo rybník alespoň číst.
		if (!$this->getUser()->isAllowed('Pond', 'show')) {
			$this->error('K tomuto rybníku nemáte oprávnění.', IResponse::S403_FORBIDDEN);
		}

		// Zjistíme, zda má uživatel právo rybník i editovat, a předáme tuto informaci do šablony.
		$this->template->canEdit = $this->getUser()->isAllowed('Pond', 'edit');
		$this->template->isViewMode = true; // Říkáme šabloně, že je v režimu pro čtení.

		$defaults = $this->pond->toArray();
		//$defaults['contacts'] = json_decode($this->pond->contacts ?? '[]', true);
		// Zkontrolujeme, zda je hodnota region platná, jinak ji nastavíme na null.
		$regions = array_keys($this['pondForm']['region']->getItems());
		if (!in_array($defaults['region'], $regions, true)) {
			$defaults['region'] = null;
		}

		// Ošetření neplatné hodnoty pro 'water_mode'
		$waterModes = array_keys($this['pondForm']['water_mode']->getItems());
		if (!in_array($defaults['water_mode'], $waterModes, true)) {
			$defaults['water_mode'] = null;
		}

		// Ošetření neplatné hodnoty pro 'use_case'
		$useCases = array_keys($this['pondForm']['use_case']->getItems());
		if (!in_array($defaults['use_case'], $useCases, true)) {
			$defaults['use_case'] = null;
		}

		// Dekódujeme katastrální území z JSONu pro MultiSelect
		if (isset($defaults['cadastral'])) {
			$decoded = json_decode($defaults['cadastral'], true);
			$defaults['cadastral'] = is_array($decoded) ? $decoded : ($defaults['cadastral'] ? [$defaults['cadastral']] : []);
		}
		
		// Dekódujeme správce toku z JSONu pro MultiSelect
		if (isset($defaults['watercourse'])) {
			$decoded = json_decode($defaults['watercourse'], true);
			$defaults['watercourse'] = is_array($decoded) ? $decoded : ($defaults['watercourse'] ? [$defaults['watercourse']] : []);
		}

		$this->populateDependentFormControls($this['pondForm'], $defaults);

		// Ošetření neplatné hodnoty pro 'orp'
		$orps = array_keys($this['pondForm']['orp']->getItems());
		if (!in_array($defaults['orp'], $orps, true)) {
			$defaults['orp'] = null;
		}

		// Ošetření neplatné hodnoty pro 'economic_entity'
		$economicEntities = array_keys($this['pondForm']['economic_entity']->getItems());
		if (!in_array($defaults['economic_entity'], $economicEntities, true)) {
			$defaults['economic_entity'] = null;
		}

		// Ošetření neplatné hodnoty pro 'center'
		$centers = array_keys($this['pondForm']['center']->getItems());
		if (!in_array($defaults['center'], $centers, true)) {
			$defaults['center'] = null;
		}

		// Ošetření neplatné hodnoty pro 'bastion'
		$bastions = array_keys($this['pondForm']['bastion']->getItems());
		if (!in_array($defaults['bastion'], $bastions, true)) {
			$defaults['bastion'] = null;
		}

		// Nastavíme výchozí hodnoty pouze pokud formulář nebyl odeslán.
		if (!$this['pondForm']->isSubmitted()) {
			$this['pondForm']->setDefaults($defaults, true);
		}

		$this->template->pondId = $id;
		$this->template->activeWidgetTab = $this->activeWidgetTab;
		$this->template->title = 'Detail rybníka';
		$this->setView('edit'); // Použijeme stejnou šablonu jako pro editaci
		$this->prepareMapDataForTemplate();
	}

	public function actionEdit(int $id): void
	{
		$this->pondId = $id;
		$this->loadPond($id);
		$resourceWithId = ['resource' => 'Pond', 'id' => $this->pond->id];
		$this->template->isViewMode = false; // Jsme v editačním režimu.

		$this->preparePondForm();
		$this->template->pondId = $id;
		$this->template->activeWidgetTab = $this->activeWidgetTab;
		$this->template->title = 'Upravit rybník';
		$this->template->pondOsmId = $this->pond->osm_id ?? null;
		$this->setView('edit');
		$this->prepareMapDataForTemplate();
	}

	/**
	 * Tato metoda se volá automaticky před každým vykreslením šablony.
	 * Zajišťuje, že klíčové proměnné jsou vždy v šabloně dostupné.
	 */
	public function beforeRender(): void
	{
		// Zajistíme, že proměnná pro zobrazení widgetu je vždy předána do šablony.
		// Předáme URL pro proxy endpoint pro statistiky, aby je JavaScript mohl bezpečně použít
		if ($this->pond) {
			$this->template->statsProxyUrl = $this->link('loadEutrofizaceWidget!', ['pondId' => $this->pond->id]);
		} else {
			$this->template->statsProxyUrl = null;
		}

		$this->template->activeWidgetTab = $this->activeWidgetTab;
		$this->template->analyticsFrames = $this->analyticsFrames; // Předání persistentní proměnné do šablony
	}

	public function actionAdd(): void
	{
		$this->template->isViewMode = false; // Vždy v editačním režimu
		$this->template->title = 'Přidat nový rybník';
		$this->template->activeWidgetTab = $this->activeWidgetTab;
		$this->setView('edit');
		$this->template->pondOsmId = null;
		$this->template->apiGeoJsonProxyUrl = $this->geoJsonApiUrl . '/wq_points_results.php';
		$this->template->wqDataProxyUrl = $this->link('apiProxy!', ['endpoint' => 'get_wqdata_date']);
		$this->template->wmsLayers = $this->getWmsLayersConfig();
		$this->template->datesListProxyUrl = $this->link('apiProxy!', ['endpoint' => 'get_dates_list']);
		$this->template->measurementPointsGeoJson = ['type' => 'FeatureCollection', 'features' => []];
	}

	public function handleToggleEditMode(int $id, bool $viewMode): void
	{
		// --- OPRAVA ---
		// Musíme zajistit, že vlastnost $this->pond je nastavena i v tomto handleru,
		// protože je vyžadována pro vytvoření komponenty documentWidget.
		$this->loadPond($id);

		// Získáme aktivní záložku z parametrů požadavku a uložíme ji.

		$this->activeWidgetTab = $this->getParameter('activeWidgetTab') ?? 'mapa-widget-tab';

		// --- OPRAVA ---
		// Musíme explicitně nastavit i `isViewMode` pro šablonu, protože se z ní čte
		// při vytváření komponenty `documentWidget`.
		$this->template->isViewMode = $viewMode;
		
		// Nastavíme režim zobrazení a naplníme formulář výchozími daty
		$this->template->isViewMode = $viewMode;
		$defaults = $this->pond->toArray();
		//$defaults['contacts'] = json_decode($this->pond->contacts ?? '[]', true);
		// Zkontrolujeme, zda je hodnota region platná, jinak ji nastavíme na null.
		$regions = array_keys($this['pondForm']['region']->getItems());
		if (!in_array($defaults['region'], $regions, true)) {
			$defaults['region'] = null;
		}

		// Ošetření neplatné hodnoty pro 'water_mode'
		$waterModes = array_keys($this['pondForm']['water_mode']->getItems());
		if (!in_array($defaults['water_mode'], $waterModes, true)) {
			$defaults['water_mode'] = null;
		}

		// Ošetření neplatné hodnoty pro 'use_case'
		$useCases = array_keys($this['pondForm']['use_case']->getItems());
		if (!in_array($defaults['use_case'], $useCases, true)) {
			$defaults['use_case'] = null;
		}

		// Dekódujeme katastrální území z JSONu pro MultiSelect
		if (isset($defaults['cadastral'])) {
			$decoded = json_decode($defaults['cadastral'], true);
			$defaults['cadastral'] = is_array($decoded) ? $decoded : ($defaults['cadastral'] ? [$defaults['cadastral']] : []);
		}
		
		// Dekódujeme správce toku z JSONu pro MultiSelect
		if (isset($defaults['watercourse'])) {
			$decoded = json_decode($defaults['watercourse'], true);
			$defaults['watercourse'] = is_array($decoded) ? $decoded : ($defaults['watercourse'] ? [$defaults['watercourse']] : []);
		}

		$this->populateDependentFormControls($this['pondForm'], $defaults);

		// Ošetření neplatné hodnoty pro 'orp'
		$orps = array_keys($this['pondForm']['orp']->getItems());
		if (!in_array($defaults['orp'], $orps, true)) {
			$defaults['orp'] = null;
		}

		// Ošetření neplatné hodnoty pro 'economic_entity'
		$economicEntities = array_keys($this['pondForm']['economic_entity']->getItems());
		if (!in_array($defaults['economic_entity'], $economicEntities, true)) {
			$defaults['economic_entity'] = null;
		}

		// Ošetření neplatné hodnoty pro 'center'
		$centers = array_keys($this['pondForm']['center']->getItems());
		if (!in_array($defaults['center'], $centers, true)) {
			$defaults['center'] = null;
		}

		// Ošetření neplatné hodnoty pro 'bastion'
		$bastions = array_keys($this['pondForm']['bastion']->getItems());
		if (!in_array($defaults['bastion'], $bastions, true)) {
			$defaults['bastion'] = null;
		}

		// Nastavíme výchozí hodnoty pouze pokud formulář nebyl odeslán.
		if (!$this['pondForm']->isSubmitted()) {
			$this['pondForm']->setDefaults($defaults, true);
		}
		$this->template->pondId = $id;
		$this->template->pondForm = $this['pondForm'];
		$this->redrawControl('pondDetail');

		// Pokud je záložka s dokumenty aktivní, překreslíme i její obsah,
		// aby se komponenta `documentWidget` znovu vytvořila se správným `isViewMode`.
		$this->redrawControl('documentWidgetSnippet');
		$this->redrawControl('widgetTabsSnippet'); // <-- KLÍČOVÁ ZMĚNA: Překreslíme i záložky
	}

	/**
	 * Naplní závislé selectboxy ve formuláři daty na základě výchozích hodnot.
	 * Volá se před setDefaults(), aby se předešlo chybě "out of allowed set".
	 */
	private function populateDependentFormControls(Form $form, array $defaults): void
	{
		// Naplnění ORP a Katastrálního území na základě Kraje
		$regionId = $defaults['region'] ?? null;
		if (!empty($regionId)) {
			$orps = $this->dbRepository->findCatalogPairs((int)$regionId); // Použijeme existující metodu pro parent_id
			if ($orps) {
				$form['orp']->setItems($orps)->setDisabled(false);
			}

			$cadastrals = $this->dbRepository->findCatalogPairs((int)$regionId); // Zde by v budoucnu mohlo být rozlišení typu, pokud parent_id nestačí
			if ($cadastrals) {
				$form['cadastral']->setItems($cadastrals)->setDisabled(false);
			}
		}

		// Naplnění Střediska na základě Hospodařícího subjektu
		$economicEntityId = $defaults['economic_entity'] ?? null;
		if (!empty($economicEntityId)) {
			$form['center']->setItems($this->dbRepository->findCatalogPairs((int)$economicEntityId))->setDisabled(false);
		}

		// Naplnění Bašty na základě Střediska
		$centerId = $defaults['center'] ?? null;
		if ($centerId) {
			$bastions = $this->dbRepository->findCatalogPairs((int)$centerId);
			if ($bastions) {
				$form['bastion']->setItems($bastions)->setDisabled(false);
			}
		}
	}

	/**
	 * Načte historická data pro widget eutrofizace.
	 */
	public function handleLoadEutrofizaceWidget(int $pondId): void
	{
		$this->loadPond($pondId);
		$this->activeWidgetTab = 'eutrofizace-widget-tab';

		$stats = [];
		if ($this->pond && $this->pond->osm_id) {
			$dateEnd = new \DateTime();
			$dateStart = (new \DateTime())->modify('-1 year');

			$queryParams = [
				'id_list' => $this->pond->osm_id,
				'date_start' => $dateStart->format('Y-m-d'),
				'date_end' => $dateEnd->format('Y-m-d'),
				'feature' => 'ChlA',
				'point_count_threshold' => 10
			];

			$result = $this->callExternalApi('get_stats_batch', $queryParams);

			if ($result['statusCode'] === 200 && $result['responseBody']) {
				$data = Json::decode($result['responseBody'], Json::FORCE_ARRAY);
				// API vrací pole, i když je jen jeden rybník, vezmeme první prvek
				if (isset($data[0]['stats'])) {
					$stats = $data[0]['stats'];
					// Seřadíme data od nejnovějšího
					usort($stats, fn($a, $b) => strtotime($b['date']) - strtotime($a['date']));
				}
			}
		}
		$this->template->stats = $stats;
		$this->redrawControl('eutrofizaceWidgetSnippet');
		$this->redrawControl('widgetTabsSnippet');
	}

	/**
	 * Načte historická data měření pro widget.
	 */
	public function handleLoadMonitoringHistoryWidget(int $pondId): void
	{
		$this->loadPond($pondId);
		$this->activeWidgetTab = 'monitoring-history-widget-tab';

		// 1. Získání chronologických měření pro rybník
		$rawMeasurements = $this->dbRepository->getPondMeasurementHistory($pondId);

		// 2. Seskupení podle času měření a monitorovacího profilu
		$grouped = [];
		foreach ($rawMeasurements as $m) {
			$timeStr = $m->measurement_time instanceof \DateTimeInterface
				? $m->measurement_time->format('Y-m-d H:i:s')
				: (string) $m->measurement_time;
			$groupKey = $timeStr . '_' . $m->point_id;

			if (!isset($grouped[$groupKey])) {
				$grouped[$groupKey] = [
					'time' => $m->measurement_time,
					'formatted_time' => $m->measurement_time instanceof \DateTimeInterface
						? $m->measurement_time->format('d. m. Y H:i')
						: $timeStr,
					'point_id' => $m->point_id,
					'point_name' => $m->point_name ?: 'Monitorovací profil',
					'point_source' => $m->point_source,
					'values' => [],
				];
			}

			if ($m->unit_name !== null && $m->value !== null) {
				$webalizedName = 'unit_' . str_replace('-', '_', Strings::webalize($m->unit_name));
				$valFloat = (float) $m->value;
				$bgColor = $this->getMeasurementValueColor($webalizedName, $valFloat);
				$textColor = $this->getMeasurementValueTextColor($bgColor);

				$grouped[$groupKey]['values'][] = (object) [
					'unit_name' => $m->unit_name,
					'value' => $valFloat,
					'bgColor' => $bgColor,
					'textColor' => $textColor,
				];
			}
		}

		$historyRecords = array_values($grouped);
		$pointCount = count(array_unique(array_filter(array_column($historyRecords, 'point_id'))));

		$this->template->monitoringHistory = [
			'data' => $historyRecords,
			'totalCount' => count($historyRecords),
			'pointCount' => $pointCount,
			'latestDate' => $historyRecords[0]['formatted_time'] ?? null,
		];

		$this->redrawControl('monitoringHistoryWidgetSnippet');
		$this->redrawControl('widgetTabsSnippet');
	}

	/**
	 * Načte data pro analytický widget.
	 */
	public function handleLoadAnalyticsWidget(int $pondId): void
	{
		$this->loadPond($pondId);
		$this->activeWidgetTab = 'analytics-widget-tab';

		// Nastavíme ID rybníka do komponenty
		$this['analytics'][reset($this->analyticsFrames)]->setPondId($pondId);

		$this->redrawControl('analyticsWidgetSnippet');
		$this->redrawControl('widgetTabsSnippet');
	}

	public function handleAddAnalyticsFrame(): void
	{
        $this->analyticsFrames[] = 'f' . (count($this->analyticsFrames) + 1);
		$this->redrawControl('analyticsWidgetSnippet');
	}

	public function handleRemoveAnalyticsFrame(string $frame): void
	{
		$this->analyticsFrames = array_diff($this->analyticsFrames, [$frame]);
		$this->redrawControl('analyticsWidgetSnippet');
	}

	protected function createComponentAnalytics(): Nette\Application\UI\Multiplier
	{
		return new Nette\Application\UI\Multiplier(function ($name) {
			$control = new \App\Presentation\Components\AnalyticsControl\AnalyticsControl($this->dbRepository, $this->cacheStorage, ['loginEmail' => $this->apiLoginEmail, 'password' => $this->apiPassword, 'baseUrl' => $this->apiBaseUrl], $this);
			if ($this->pondId) $control->setPondId($this->pondId);
			return $control;
		});
	}

	/**
	 * Centrální metoda pro přípravu formuláře.
	 * Načte data z $this->pond, ošetří neplatné hodnoty a nastaví je jako výchozí.
	 */
	private function preparePondForm(): void
	{
		if ($this->pond === null) {
			return; // Nelze připravit formulář bez dat o rybníku
		}

		$defaults = $this->pond->toArray();
		//$defaults['contacts'] = json_decode($this->pond->contacts ?? '[]', true);

		// Ošetření neplatné hodnoty pro 'region'
		$regions = array_keys($this['pondForm']['region']->getItems());
		if (!in_array($defaults['region'], $regions, true)) {
			$defaults['region'] = null;
		}

		// Ošetření neplatné hodnoty pro 'water_mode'
		$waterModes = array_keys($this['pondForm']['water_mode']->getItems());
		if (!in_array($defaults['water_mode'], $waterModes, true)) {
			$defaults['water_mode'] = null;
		}

		// Ošetření neplatné hodnoty pro 'use_case'
		$useCases = array_keys($this['pondForm']['use_case']->getItems());
		if (!in_array($defaults['use_case'], $useCases, true)) {
			$defaults['use_case'] = null;
		}

		// Dekódujeme katastrální území z JSONu pro MultiSelect
		if (isset($defaults['cadastral'])) {
			$decoded = json_decode($defaults['cadastral'], true);
			$defaults['cadastral'] = is_array($decoded) ? $decoded : ($defaults['cadastral'] ? [$defaults['cadastral']] : []);
		}
		
		// Dekódujeme správce toku z JSONu pro MultiSelect
		if (isset($defaults['watercourse'])) {
			$decoded = json_decode($defaults['watercourse'], true);
			$defaults['watercourse'] = is_array($decoded) ? $decoded : ($defaults['watercourse'] ? [$defaults['watercourse']] : []);
		}

		$this->populateDependentFormControls($this['pondForm'], $defaults);

		// Ošetření neplatné hodnoty pro 'orp'
		$orps = array_keys($this['pondForm']['orp']->getItems());
		if (!in_array($defaults['orp'], $orps, true)) {
			$defaults['orp'] = null;
		}

		// Ošetření neplatné hodnoty pro 'economic_entity'
		$economicEntities = array_keys($this['pondForm']['economic_entity']->getItems());
		if (!in_array($defaults['economic_entity'], $economicEntities, true)) {
			$defaults['economic_entity'] = null;
		}

		// Ošetření neplatné hodnoty pro 'center'
		$centers = array_keys($this['pondForm']['center']->getItems());
		if (!in_array($defaults['center'], $centers, true)) {
			$defaults['center'] = null;
		}

		// Ošetření neplatné hodnoty pro 'bastion'
		$bastions = array_keys($this['pondForm']['bastion']->getItems());
		if (!in_array($defaults['bastion'], $bastions, true)) {
			$defaults['bastion'] = null;
		}

		// Nastavíme výchozí hodnoty pouze pokud formulář nebyl odeslán.
		if (!$this['pondForm']->isSubmitted()) {
			$this['pondForm']->setDefaults($defaults, true);
		}
	}

	/**
	 * Helper metoda pro přípravu dat pro mapu v detailu/editaci.
	 */
	private function prepareMapDataForTemplate(): void
	{
		// Předáme osm_id rybníka (pokud existuje) a základní URL API do šablony.
		// JavaScript na frontendu si pak GeoJSON načte sám.
		$osmId = $this->pond->osm_id ?? null; // Ensure osmId is passed as a string or null
		$this->template->apiGeoJsonProxyUrl = $this->geoJsonApiUrl . '/wq_points_results.php';
		$this->template->pondOsmId = $osmId;
		$this->template->wqDataProxyUrl = $this->link('apiProxy!', ['endpoint' => 'get_wqdata_date']);
		$this->template->datesListProxyUrl = $this->link('apiProxy!', ['endpoint' => 'get_dates_list']);
		$this->template->wmsLayers = $this->getWmsLayersConfig();
	
		// --- Načtení měřících bodů pro mapu ---
		$features = [];
		if ($this->pond) {
			$pointsForMap = $this->dbRepository->findMeasurementPointsForMap($this->pond->id);

			foreach ($pointsForMap as $point) {
				// Zkusíme nejprve formát "lat, lon"
				$coords = explode(',', $point->coordinates_gps);
				if (count($coords) === 2 && is_numeric(trim($coords[0])) && is_numeric(trim($coords[1]))) {
					$lat = (float)trim($coords[0]);
					$lon = (float)trim($coords[1]);
					$features[] = [
						'type' => 'Feature',
						'properties' => [
							'id' => $point->id,
							'pond_id' => $point->pond_id ?? null,
							'name' => $point->name,
							'raw_gps' => $point->coordinates_gps,
							'type' => $point->type,
							'variables' => $point->variables ?? null,
							'unit_ids' => $point->unit_ids ?? null,
							'min_time' => isset($point->min_time) ? ($point->min_time instanceof \DateTimeInterface ? $point->min_time->format('d.m.Y') : $point->min_time) : null,
							'max_time' => isset($point->max_time) ? ($point->max_time instanceof \DateTimeInterface ? $point->max_time->format('d.m.Y') : $point->max_time) : null,
						],
						'geometry' => ['type' => 'Point', 'coordinates' => [$lon, $lat]], // GeoJSON je [longitude, latitude]
					];
				} // Fallback na WKT formát 'POINT(lon lat)'
				elseif (preg_match('/POINT\s*\(\s*([0-9\.\-]+)\s+([0-9\.\-]+)\s*\)/i', $point->coordinates_gps, $matches)) {
					$features[] = [
						'type' => 'Feature',
						'properties' => [
							'id' => $point->id,
							'pond_id' => $point->pond_id ?? null,
							'name' => $point->name,
							'raw_gps' => $point->coordinates_gps,
							'type' => $point->type,
							'variables' => $point->variables ?? null,
							'unit_ids' => $point->unit_ids ?? null,
							'min_time' => isset($point->min_time) ? ($point->min_time instanceof \DateTimeInterface ? $point->min_time->format('d.m.Y') : $point->min_time) : null,
							'max_time' => isset($point->max_time) ? ($point->max_time instanceof \DateTimeInterface ? $point->max_time->format('d.m.Y') : $point->max_time) : null,
						],
						'geometry' => ['type' => 'Point', 'coordinates' => [(float)$matches[1], (float)$matches[2]]],
					];
				}
			}
		}
		$this->template->measurementPointsGeoJson = ['type' => 'FeatureCollection', 'features' => $features];
	}

	/**
	 * Proxy pro volání externího API, aby se předešlo chybám "Mixed Content".
	 * Frontend volá tento zabezpečený endpoint, který následně na straně serveru
	 * volá nezabezpečené HTTP API.
	 *
	 * @param string $endpoint Název API endpointu (např. 'wq_points_results.php').
	 */
	public function handleApiProxy(string $endpoint): void
	{
		// Získáme všechny parametry z původního požadavku (osm_id, date, atd.)
		$queryParams = $this->getHttpRequest()->getQuery();
		unset($queryParams['do']); // Odstraníme parametr pro Nette signál
		unset($queryParams['endpoint']); // Odstraníme i duplicitní endpoint, protože ten se předává jako první argument

		// Dle zadání API je pro některé endpointy povinný parametr 'feature'.
		// Přidáme ho, pokud již není v požadavku.
		// OPRAVA: Kontrolujeme proměnnou $endpoint, nikoliv neexistující $queryParams['action'].
		if (in_array($endpoint, ['get_wqdata_date', 'get_dates_list', 'get_wqdata', 'get_stats']) && !isset($queryParams['feature'])) {
			$queryParams['feature'] = 'ChlA';
		}

		// Voláme obecnou metodu z traitu pro provedení API volání
		$result = $this->callExternalApi($endpoint, $queryParams);

		// Nastavíme HTTP status kód a odešleme odpověď
		$this->getHttpResponse()->setCode($result['statusCode']);
		$this->getHttpResponse()->setContentType('application/json');
		$this->getHttpResponse()->setExpiration(null);
		// Odesíláme raw response body. Pokud je to JSON, frontend si ho dekóduje.
		// Pokud je to HTML chyba, frontend ji uvidí jako text.
		// Tím se vyhneme JsonException na straně serveru.
		$this->sendResponse(new Nette\Application\Responses\TextResponse($result['responseBody'] ?: '[]'));
		// Dočasné logování pro zjištění obsahu odpovědi z API
	}

	public function handleDelete(int $id): void
	{
		// Oprávnění kontrolujeme zde, aby byla logika konzistentní s ostatními presentery.
		if (!$this->getUser()->isAllowed('Pond', 'delete')) {
			$this->error('Nemáte oprávnění pro tuto akci.', IResponse::S403_FORBIDDEN);
		}
		$this->dbRepository->softDeletePond($id);

		$this->flashMessage('Rybník byl úspěšně smazán.', 'success');
		if ($this->isAjax()) {
			$this->redrawControl('list');
			$this->redrawControl('flashes');
		} else {
			$this->redirect('default');
		}
	}

	public function handleBulkDelete(array $pondIds): void
	{
		// Oprávnění pro hromadnou akci mapujeme na oprávnění 'delete'.
		if (!$this->getUser()->isAllowed('Pond', 'delete')) {
			$this->error('Nemáte oprávnění pro tuto akci.', IResponse::S403_FORBIDDEN);
		}

		if (empty($pondIds)) {
			$this->flashMessage('Nebyly vybrány žádné položky.', 'warning');
		} else {
			$count = $this->dbRepository->bulkSoftDeletePonds($pondIds);

			// Správné skloňování pro češtinu
			$label = 'rybníků';
			if ($count === 1) {
				$label = 'rybník';
			} elseif ($count >= 2 && $count <= 4) {
				$label = 'rybníky';
			}
			$this->flashMessage("Bylo úspěšně smazáno {$count} {$label}.", 'success');
		}

		$this->redrawControl('list');
		$this->redrawControl('flashes');
	}

	public function handleSaveColumnPreferences(array $columns): void
	{
		$allColumns = $this->getColumnsMetadata();
		// Sanitize input: filter only valid, existing columns.
		// Use array_values to re-index the array from 0, ensuring a clean JSON array `["a", "b"]`
		// instead of a potential JSON object `{"0":"a", "2":"b"}`.
		$columnsToSave = array_values(array_filter(
			$columns,
			fn($column) => isset($allColumns[$column])
		));

		$settings = $this->getUserSettings();
		if (!isset($settings['pondList']) || !is_array($settings['pondList'])) {
			$settings['pondList'] = [];
		}
		$settings['pondList']['visibleColumns'] = $columnsToSave;
		$this->saveUserSettings($settings);

		// Aktualizujeme interní stav presenteru pro aktuální životní cyklus požadavku.
		// Tím zajistíme, že překreslený snippet 'list' použije nově zvolené sloupce.
		$this->visibleColumns = $columnsToSave;

		$this->flashMessage('Zobrazení sloupců bylo aktualizováno.', 'success');
		// Redraw both list and flashes to show the message
		$this->redrawControl('list');
		$this->redrawControl('flashes');
		$this->redrawControl('filterFormWrapper'); // Přidáme překreslení snippetu s formulářem filtru
		// $this->redrawControl('columnsMenuItems'); // Tuto řádku zakomentujeme, aby se menu nepřekreslovalo
	}

	public function handleToggleMap(): void
	{
		if (!$this->isAjax()) {
			$this->error('This action can only be called via AJAX.');
		}

		// Parametr získáváme z requestu, abychom se vyhnuli chybě při generování odkazu,
		// který v tu chvíli ještě hodnotu 'visible' nezná. JS posílá '1' nebo '0'.
		$visible = $this->getParameter('visible') === '1';

		try {
			$settings = $this->getUserSettings();
			// Zajistíme, že klíč 'pondList' existuje a je polem, než do něj zapíšeme.
			// Tím se předejde chybě "Cannot use a scalar value as an array", pokud by
			// uživatel měl v nastavení jiné hodnoty, ale žádné pro 'pondList'.
			if (!isset($settings['pondList']) || !is_array($settings['pondList'])) {
				$settings['pondList'] = [];
			}
			$settings['pondList']['showMap'] = $visible;
			$this->saveUserSettings($settings);
			$this->sendJson(['status' => 'ok']);
		} catch (Nette\Application\AbortException $e) {
			throw $e; // Nette používá tuto výjimku pro ukončení požadavku, je třeba ji znovu vyhodit.
		} catch (\Exception $e) {
			\Tracy\Debugger::log($e, \Tracy\ILogger::EXCEPTION); // Logování skutečné chyby pro snadnější ladění
			$this->getHttpResponse()->setCode(500);
			$this->sendJson(['status' => 'error', 'message' => 'Došlo k chybě při ukládání nastavení.']);
		}
	}

	protected function createComponentDocumentWidget(): DocumentControl
	{
		// Zajistíme načtení dat o rybníku, pokud ještě nejsou načtena.
		// To je důležité pro AJAXové požadavky, které neprochází action metodami.
		if ($this->pondId && !$this->pond) {
			$this->loadPond($this->pondId);
		}

		$control = new \App\Presentation\Components\DocumentControl\DocumentControl($this->dbRepository, $this->documentStoragePath);
		// Vlastnost $this->pond je spolehlivě naplněna v action a handle metodách.
		// Zavoláme metodu pro nastavení kontextu (modul a ID).
		if ($this->pond) {
			$control->setModuleContext('pond', $this->pond->id);
		}
		// Předáme komponentě aktuální stav viewMode.
		$control->setViewMode($this->template->isViewMode ?? true);
		return $control;
	}

	/**
	 * Handle pro AJAXové načtení komponenty s dokumenty.
	 */
	public function handleLoadDocumentWidget(bool $viewMode): void
	{
		// --- OPRAVA ---
		// Musíme zajistit, že data o rybníku jsou načtena i v tomto AJAXovém požadavku.
		// Použijeme persistentní parametr `pondId`, který je nyní k dispozici.
		// Metoda loadPond() zajistí, že $this->pond bude naplněno.
		$this->loadPond($this->pondId);

		// --- OPRAVA ---
		// Explicitně nastavíme, že aktivní záložkou jsou nyní dokumenty.
		// Tím zajistíme, že se po překreslení snippetu správně označí aktivní záložka.
		$this->activeWidgetTab = 'dokumenty-widget-tab';

		// Aktualizujeme isViewMode v presenteru, aby se správně předalo komponentě.
		$this->template->isViewMode = $viewMode;
		// Tento handler má za úkol pouze překreslit snippet.
		// O zobrazení a správný stav se postará továrnička a šablona.
		$this->redrawControl('documentWidgetSnippet');
		$this->redrawControl('widgetTabsSnippet'); // <-- KLÍČOVÁ ZMĚNA: Překreslíme i záložky
	}

	/**
	 * Privátní metoda pro načtení dat o rybníku. Zajišťuje, že $this->pond je vždy načten.
	 */
	private function loadPond(int $id): void
	{
		if ($this->pond === null || $this->pond->id !== $id) {
			// Ověření, zda má uživatel k rybníku skutečně přístup
			$query = $this->dbRepository->getPondsGridQuery(['id' => $id], ['id' => ['db_operator' => '=', 'db_format' => '%d']]);
			$query = $this->dbRepository->getPondsGridQuery(['id' => $id], ['id' => ['db_operator' => '=', 'db_format' => '%d']]);
			$this->applyAccessPolicies($query);
			
			$pond = $query->fetch();
			if (!$pond) {
				$this->error('Rybník nebyl nalezen.');
			}
			$this->pond = $pond;
		}
	}

	protected function createComponentPondForm(): Form
	{
		$form = new Form;
		$form->addText('name', 'Název:')
			->setRequired()
			->setHtmlAttribute('placeholder', ' ');
		$form->addText('osm_id', 'OpenStreetMap ID')
			->setHtmlAttribute('placeholder', ' ');
		$form->addText('zabaged_id', 'ZABAGED ID')
			->setHtmlAttribute('placeholder', ' ');
		$form->addText('pond_system', 'Rybniční soustava')
			->setHtmlAttribute('placeholder', ' ');
		$form->addText('land_owner', 'Vlastník rybníka/pozemku')
			->setHtmlAttribute('placeholder', ' ');
		$form->addText('area_pond', 'Vodní plocha rybníka [Ha]')
			->setHtmlAttribute('type', 'number')
			->setHtmlAttribute('step', '0.01')
			->setHtmlAttribute('placeholder', ' ')
			->addCondition(Form::FILLED)
			->addRule(Form::FLOAT, 'Vodní plocha rybníka musí být číslo.');
		$form->addText('area_cadastral', 'Plocha katastrální [Ha]')
			->setHtmlAttribute('type', 'number')
			->setHtmlAttribute('step', '0.01')
			->setHtmlAttribute('placeholder', ' ')
			->addCondition(Form::FILLED)
			->addRule(Form::FLOAT, 'Plocha katastrální musí být číslo.');
		$form->addText('volume_storage', 'Objem stálého nadržení [m3]')
			->setHtmlAttribute('type', 'number')
			->setHtmlAttribute('step', '0.01')
			->setHtmlAttribute('placeholder', ' ')
			->addCondition(Form::FILLED)
			->addRule(Form::FLOAT, 'Objem stálého nadržení musí být číslo.');
		$form->addText('altitude_storage', 'Nadm. výška stálého nadržení [n.m.n.]')
			->setHtmlAttribute('type', 'number')
			->setHtmlAttribute('step', '0.01')
			->setHtmlAttribute('placeholder', ' ')
			->addCondition(Form::FILLED)
			->addRule(Form::FLOAT, 'Nadmořská výška musí být číslo.');
		$form->addText('volume_max', 'Objem - maximální [m3]')
			->setHtmlAttribute('type', 'number')
			->setHtmlAttribute('step', '0.01')
			->setHtmlAttribute('placeholder', ' ')
			->addCondition(Form::FILLED)
			->addRule(Form::FLOAT, 'Objem maximální musí být číslo.');
		$form->addText('altitude_max', 'Nadm. výška max [n.m.n.]')
			->setHtmlAttribute('type', 'number')
			->setHtmlAttribute('step', '0.01')
			->setHtmlAttribute('placeholder', ' ')
			->addCondition(Form::FILLED)
			->addRule(Form::FLOAT, 'Nadmořská výška max musí být číslo.');
		$form->addText('hydrological_number', 'Č. hydrologického pořadí')
			->setHtmlAttribute('placeholder', ' ');

		$useCases = $this->dbRepository->findAllCatalogPairsByType('use_case');
		$form->addSelect('use_case', 'Způsob využití', $useCases)
			->setPrompt('- Vyberte -');
		$waterModes = $this->dbRepository->findAllCatalogPairsByType('water_mode');
		$form->addSelect('water_mode', 'Vodní režim', $waterModes)
			->setPrompt('- Vyberte -');
		$form->addSelect('protected_area', 'Chráněné území', [0 => 'Ne', 1 => 'Ano'])
			->setPrompt('- Vyberte -');

		$regions = $this->dbRepository->findAllCatalogPairsByType('region');
		$regionSelect = $form->addSelect('region', 'Kraj', $regions)
			->setPrompt('- Vyberte kraj -');

		$cadastralSelect = $form->addMultiSelect('cadastral', 'Katastrální území', [])
			->setDisabled(); // Disabled by default, enabled by JS
		$orpSelect = $form->addSelect('orp', 'ORP:', [])
			->setPrompt('- Vyberte ORP -')
			->setDisabled();

		// --- OPRAVA: ŘEŠENÍ PRO ZÁVISLÉ SELECTBOXY ---
		// Logiku pro naplnění závislých selectboxů při odeslání formuláře
		// přesuneme do handleru události onAnchor. Ta se spustí, až když je
		// formulář připojen k presenteru a může bezpečně zjišťovat, zda byl odeslán.
		$form->onAnchor[] = function (Form $form) use ($orpSelect, $cadastralSelect): void {
			if ($form->isSubmitted()) {
				$values = $form->getHttpData();
				$regionId = $values['region'] ?? null;
				if (!empty($regionId)) {
					$orps = $this->dbRepository->findCatalogPairs((int) $regionId);
					$orpSelect->setItems($orps)->setDisabled(false); // Enable if items are found
					$cadastrals = $this->dbRepository->findCatalogPairs((int) $regionId);
					$cadastralSelect->setItems($cadastrals)->setDisabled(false);
				}
			}
		};

		$managers = $this->dbRepository->findAllCatalogPairsByType('manager');
		$form->addSelect('catchment', 'Správce povodí', $managers)
			->setPrompt('- Vyberte -');
		$form->addMultiSelect('watercourse', 'Správce vodního toku', $managers);

		$form->addText('parcel_number', 'Parcelní číslo')
			->setHtmlAttribute('placeholder', ' ');
		$form->addTextArea('note', 'Poznámka')
			->setHtmlAttribute('placeholder', ' ');

		// --- Kaskádové select boxy pro hospodářskou strukturu ---
		$economicEntities = $this->dbRepository->findAllCatalogPairsByType('economic_entity');
		$economicEntitySelect = $form->addSelect('economic_entity', 'Hospodařící subjekt', $economicEntities)
			->setPrompt('- Vyberte -');

		$centerSelect = $form->addSelect('center', 'Středisko', [])
			->setPrompt('- Vyberte -')
			->setDisabled();

		$bastionSelect = $form->addSelect('bastion', 'Bašta', [])
			->setPrompt('- Vyberte -')
			->setDisabled();

		$form->getElementPrototype()->class('ajax');


		// --- Kontejner pro opakovatelné kontakty ---
		//$contactRoles = $this->dbRepository->findAllCatalogPairsByType('contact_role');

		/*$contactNames = $this->db->select('id, name')
			->from('ubli_contacts')
			->where('deleted_at IS NULL')
			->orderBy('name')
			->fetchPairs('id', 'name');*/

		/*$multiplier = $form->addMultiplier('contacts', function (Nette\Forms\Container $contact, Form $form) use ($contactRoles, $contactNames) {
			$contact->addSelect('role', 'Role', $contactRoles)->setPrompt('Vyberte roli');
			$contact->addSelect('contact', 'Kontakt', $contactNames)->setPrompt('Vyberte Kontakt');
		},0);
		$multiplier->setMinCopies(0); // Povolíme smazání všech řádků
		$multiplier->addRemoveButton('Odstranit')
			->addClass('btn btn-sm btn-danger ajax');

		$multiplier->addCreateButton('Přidat kontakt')
			->addClass('btn btn-sm btn-success ajax');

		$multiplier->onCreate[] = fn() => $this->redrawControl('pondDetail');
		$multiplier->onRemove[] = fn() => $this->redrawControl('pondDetail');*/

		$form->addSubmit('send', 'Uložit');
		$form->onSuccess[] = [$this, 'pondFormSucceeded'];
		return $form;
	}

	private function populateDependentSelects(?string $economicEntityId, ?string $centerId, Nette\Forms\Controls\SelectBox $centerSelect, Nette\Forms\Controls\SelectBox $bastionSelect): void
	{
		if ($economicEntityId) {
			$centers = $this->dbRepository->findCatalogPairs((int)$economicEntityId);
			$centerSelect->setItems($centers);
		}
		if ($centerId) {
			$bastions = $this->dbRepository->findCatalogPairs((int)$centerId);
			$bastionSelect->setItems($bastions);
		}
	}

	public function handleUpdateDependentSelects(string $parentType, ?string $parentId = null): void
	{
		$items = [];
		// Převedeme parentId na integer, prázdný řetězec se stane 0.
		$parentIdInt = (int)$parentId;

		// Pokračujeme pouze pokud je ID platné (větší než 0)
		if ($parentIdInt > 0) {
			$childType = ($parentType === 'economic_entity') ? 'center' : 'bastion';
			$items = $this->dbRepository->findCatalogPairs($parentIdInt);
		}
		$this->sendJson(['items' => $items]);
	}

	public function handleUpdateDependentSelects2(string $parentType, string $childType, ?string $parentId = null): void
	{
		$items = [];
		// Převedeme parentId na integer, prázdný řetězec se stane 0.
		$parentIdInt = (int)$parentId;

		// Pokračujeme pouze pokud je ID platné (větší než 0)
		// a childType je povolený, abychom předešli nechtěným dotazům.
		if ($parentIdInt > 0 && in_array($childType, ['orp', 'cadastral'], true)) {
			// $childType je nyní bezpečně předán z JavaScriptu
			$items = $this->dbRepository->findCatalogPairs($parentIdInt);
		}
		$this->sendJson(['items' => $items]);
	}

	public function pondFormSucceeded(Form $form, array $values): void
	{
		$id = $this->getParameter('id');
		// Odfiltrujeme prázdné řádky kontaktů (kde není vyplněno jméno)
		// a převedeme zbytek na JSON.
		/*$filledContacts = [];
		if (!empty($values['contacts']) && is_array($values['contacts'])) {
			$filledContacts = array_filter($values['contacts'], function ($contactData) {
				return !empty($contactData['contact']); // Kontrolujeme, zda je vybrán kontakt, nikoliv neexistující pole 'name'
			});
		}

		$pondData['contacts'] = json_encode(array_values($filledContacts));*/

		// Připravíme data pro uložení přímo z hodnot formuláře.
		$pondData = $values;

		// Hodnota z MultiSelectu je pole, převedeme ho na JSON pro uložení do DB.
		$pondData['cadastral'] = Json::encode($values['cadastral']);
		$pondData['watercourse'] = Json::encode($values['watercourse']);

		if ($id) { // Editace
			$this->dbRepository->updatePond((int)$id, $pondData);
			$this->flashMessage('Rybník byl úspěšně upraven.', 'success');
		} else { // Přidání
			$newId = $this->dbRepository->insertPond($pondData);
			$id = $newId;
			$this->flashMessage('Rybník byl úspěšně přidán.', 'success');
		}
		$this->redirect('default');
	}

	/**
	 * Fetches column metadata (names and comments) from the database.
	 * Comments are used as user-friendly labels.
	 */
	private function getColumnsMetadata(): array
	{
		$columns = $this->dbRepository->getColumnsMetadata('ubli_ponds');

		// Seznam sloupců, které nechceme uživateli nabízet k zobrazení.
		$excludedColumns = [
			'id',
			'coordinates_gps',
			'created_at',
			'updated_at',
			'deleted_at',
		];

		$metadata = [];
		foreach ($columns as $name => $comment) {
			if (!in_array($name, $excludedColumns, true)) {
				$metadata[$name] = !empty($comment) ? $comment : ucfirst(str_replace('_', ' ', $name));
			}
		}
		return $metadata;
	}

	/**
	 * Dynamically builds the filter configuration based on database columns.
	 * This makes the component more maintainable as it automatically adapts
	 * to schema changes.
	 */
	private function initializeFilterConfig(): void
	{
		// Define specific configurations only for columns that deviate from the default.
		// `false` means the column will be excluded from filtering.
		$specificConfig = [
			'name' => ['label' => 'Název rybníka', 'db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
			'land_owner' => ['label' => 'Vlastník', 'db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
			'zabaged_id' => ['db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
			'osm_id' => ['db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
			'vet_id' => ['db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
			'area_pond' => ['db_operator' => '>=', 'label' => 'Plocha (ha) od', 'db_format' => '%f'],
			'volume' => ['db_operator' => '>=', 'label' => 'Objem (tis. m³) od', 'db_format' => '%f'],
			'use_case' => [
				'type' => 'select',
				'db_operator' => '=',
				'db_format' => '%s',
				'items' => $this->dbRepository->findActiveCatalogPairsByType('use_case', 'ubli_ponds', 'use_case'),
			],
			'water_mode' => [
				'type' => 'select',
				'db_operator' => '=',
				'db_format' => '%s',
				'items' => $this->dbRepository->findActiveCatalogPairsByType('water_mode', 'ubli_ponds', 'water_mode'),
			],
			'protected_area' => [
				'type' => 'select',
				'db_operator' => '=',
				'db_format' => '%s',
				'items' => [0 => 'Ne', 1 => 'Ano'],
			],
			'region' => [
				'type' => 'select',
				'db_operator' => '=',
				'db_format' => '%s',
				'items' => $this->dbRepository->findActiveCatalogPairsByType('region', 'ubli_ponds', 'region'),
			],
			'orp' => [
				'type' => 'select',
				'db_operator' => '=',
				'db_format' => '%s',
				'items' => $this->dbRepository->findActiveCatalogPairsByType('orp', 'ubli_ponds', 'orp'),
			],
			'cadastral' => [
				'type' => 'select',
				'db_operator' => '=',
				'db_format' => '%s',
				'items' => $this->dbRepository->findAllCatalogPairsByType('cadastral'),
			],
			'economic_entity' => [
				'type' => 'select',
				'db_operator' => '=',
				'db_format' => '%s',
				'items' => $this->dbRepository->findActiveCatalogPairsByType('economic_entity', 'ubli_ponds', 'economic_entity'),
			],
			'center' => [
				'type' => 'select',
				'db_operator' => '=',
				'db_format' => '%s',
				'items' => $this->dbRepository->findActiveCatalogPairsByType('center', 'ubli_ponds', 'center'),
			],
			'bastion' => [
				'type' => 'select',
				'db_operator' => '=',
				'db_format' => '%s',
				'items' => $this->dbRepository->findActiveCatalogPairsByType('bastion', 'ubli_ponds', 'bastion'),
			],
			'catchment' => [
				'type' => 'select',
				'db_operator' => '=',
				'db_format' => '%s',
				'items' => $this->dbRepository->findAllCatalogPairsByType('manager'),
			],
			'watercourse' => [
				'type' => 'select',
				'db_operator' => '=',
				'db_format' => '%s',
				'items' => $this->dbRepository->findAllCatalogPairsByType('manager'),
			],

			// Columns to explicitly exclude from filtering
			'coordinates_gps' => false,
			'created_at' => false,
			'updated_at' => false,
			'deleted_at' => false,
		];

		$dynamicConfig = [];
		foreach ($this->allColumns as $columnName => $label) {
			$override = $specificConfig[$columnName] ?? [];

			if ($override === false) {
				continue; // Skip this column
			}

			$defaultFilter = ['type' => 'text', 'label' => $label, 'db_operator' => '=', 'db_format' => '%s'];
			$dynamicConfig[$columnName] = array_merge($defaultFilter, $override);
		}
		$this->filterConfig = $dynamicConfig;
	}

	/**
	 * Aplikuje na dotaz pravidla přístupu (access policies) na základě rolí přihlášeného uživatele.
	 * Pokud má uživatel roli s přístupem 'all', neaplikuje žádné omezení.
	 * Pokud má pouze role s přístupem 'assigned', omezí dotaz jen na přiřazené rybníky.
	 */
	private function applyAccessPolicies(Dibi\Fluent $query): void
	{
		$user = $this->getUser();
		if (!$user->isLoggedIn()) {
			$query->where('1=0'); // Nepřihlášený uživatel nevidí nic
			return;
		}
		
		$identity = $user->getIdentity();
		$this->dbRepository->applyPondSecurity(
			$query, 
			json_decode($identity->getData()['roles'] ?? '[]', true), 
			$identity->getData()['subject_id'] ?? null
		);
	}
}