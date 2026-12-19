<?php

declare(strict_types=1);

namespace App\Presentation\Measurement;

use Nette;
use Dibi;
use Nette\Application\UI\Form;
use Nette\Http\IResponse;
use Nette\Utils\Paginator;
use App\Presentation\Components\PaginatorControl;
use App\Presentation\Components\PaginatorItemsPerPageControl;
use App\Presentation\Components\ImportControl;
use App\Model\DbRepository;
use App\Presentation\Base\SecuredPresenter;
use App\Presentation\Traits\MapTrait;
use App\Presentation\Traits\ListPresenterTrait;
use App\Presentation\Traits\UserSettingsTrait;
use App\Presentation\Traits\MeasurementVisualizationTrait;
use Nette\Utils\Json;

final class MeasurementPresenter extends SecuredPresenter
{
	use UserSettingsTrait;
	use MapTrait;
	use ListPresenterTrait;
	use MeasurementVisualizationTrait;

	private ?\Dibi\Row $measurement = null;
	protected ?Paginator $paginator = null;
	private array $allColumns = [];
	private array $visibleColumns = [];

	#[Nette\Application\Attributes\Persistent]
	public int $page = 1;
	#[Nette\Application\Attributes\Persistent]
	public int $itemsPerPage = 15;
	#[Nette\Application\Attributes\Persistent]
	public string $sortBy = 'measurement_time';
	#[Nette\Application\Attributes\Persistent]
	public string $sortDir = 'DESC';

	#[Nette\Application\Attributes\Persistent]
	public array $filter = [];
	
	#[Nette\Application\Attributes\Persistent]
	public bool $showMap = false;
	#[Nette\Application\Attributes\Persistent]
	public bool $showChart = false;

	#[Nette\Application\Attributes\Persistent]
	public array $analyticsFrames = ['f1'];

	private array $filterConfig = [];
	private string $geoJsonApiUrl;

	public function __construct(
		private DbRepository $dbRepository,
		private Nette\Caching\Storage $cacheStorage,
		private array $apiCredentials
	) {
		$this->geoJsonApiUrl = $apiCredentials['geoJsonApiUrl'];
	}

	protected function startup(): void
	{
		// 1. Zajištění přihlášení (převzato z SecuredPresenter)
		// Voláme startup() z Nette\Application\UI\Presenter, abychom přeskočili
		// problematickou kontrolu oprávnění v našem vlastním SecuredPresenter.
		\Nette\Application\UI\Presenter::startup();
		if (!$this->getUser()->isLoggedIn()) {
			if ($this->getUser()->getLogoutReason() === Nette\Security\User::LogoutInactivity) {
				$this->flashMessage('Byli jste odhlášeni z důvodu neaktivity.', 'info');
			}
			$this->redirect('Sign:in', ['backlink' => $this->storeRequest()]);
		}

		// 2. Vlastní kontrola oprávnění pro tento presenter
		$action = $this->getAction();
		$resource = $this->getName(); // Např. 'Measurement'
		$privilege = $action; // Akce jako privilegium (např. 'default', 'edit', 'add')

		if (!$this->getUser()->isAllowed($resource, $privilege)) {
			$this->error('Přístup odepřen. K této akci nemáte dostatečná oprávnění.', IResponse::S403_Forbidden);
		}
	}

	public function actionDefault(): void
	{
		// Ensure Nette\Utils\Strings is loaded for webalize
		if (!class_exists(Nette\Utils\Strings::class)) {
			class_alias(Nette\Utils\Strings::class, 'Nette\Utils\Strings');
		}
		$settings = $this->getUserSettings();
		// Load map visibility from user settings
		$this->showMap = $settings['measurementList']['showMap'] ?? false;
		$this->showChart = $settings['measurementList']['showChart'] ?? false;

		$this->allColumns = $this->getColumnsMetadata();
		$this->initializeFilterConfig();

		// Očistíme případné staré filtry pro hodnoty parametrů (unit_*), které již ve filtru nenabízíme
		if (!empty($this->filter)) {
			$this->filter = array_filter(
				$this->filter,
				fn($key) => !str_starts_with($key, 'unit_'),
				ARRAY_FILTER_USE_KEY
			);
		}

		$userVisibleColumns = $settings['measurementList']['visibleColumns'] ?? null;
		if ($userVisibleColumns) {
			$this->visibleColumns = array_filter(
				$userVisibleColumns,
				fn($column) => isset($this->allColumns[$column])
			);
		} else { // Default visible columns for the pivoted view
			$this->visibleColumns = ['pond_name', 'point_name', 'measurement_time'];
			$measurementUnitsMap = $this->getMeasurementUnits();
			$defaultUnits = array_slice(array_keys($measurementUnitsMap), 0, 3); // Vezmeme první 3 webalizované názvy jednotek
			$this->visibleColumns = array_merge($this->visibleColumns, $defaultUnits);
		}

		$storedItemsPerPage = $settings['measurementList']['itemsPerPage'] ?? null;
		if ($storedItemsPerPage !== null && $this->getParameter('itemsPerPage') === null) {
			$this->itemsPerPage = $storedItemsPerPage;
		}

		if ($this->itemsPerPage !== $storedItemsPerPage) {
			if (!isset($settings['measurementList']) || !is_array($settings['measurementList'])) {
				$settings['measurementList'] = [];
			}
			$settings['measurementList']['itemsPerPage'] = $this->itemsPerPage;
			$this->saveUserSettings($settings);
		}

		$defaultSortBy = 'measurement_time';
		if (!empty($this->visibleColumns) && !in_array($defaultSortBy, $this->visibleColumns, true)) {
			$defaultSortBy = $this->visibleColumns[0];
		}
		$this->sanitizeSorting($this->visibleColumns, $defaultSortBy);
	}

	public function renderDefault(): void
	{
		// --- Map Data Logic ---
		$queryForPoints = $this->getPivotedQuery(false); // Get base query
		$this->applyFiltersToQuery($queryForPoints, false); // Apply WHERE filters
		
		$filteredPointIds = (clone $queryForPoints)->removeClause('SELECT')->select('DISTINCT m.point_id')->fetchAll();
		$pointIds = array_column($filteredPointIds, 'point_id');

		// Prepare GeoJSON for the map using these IDs
		$this->template->measurementPointsGeoJson = '{"type": "FeatureCollection", "features": []}';
		if (!empty($pointIds)) {
			$pointsForMap = $this->dbRepository->getMeasurementPointsForMap($pointIds);

			$features = [];
			foreach ($pointsForMap as $point) {
				// Try to parse "lat, lon" format first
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
							'source' => $point->source ?? null,
							'raw_gps' => $point->coordinates_gps,
							'type' => $point->type,
							'variables' => $point->variables ?? null,
							'unit_ids' => $point->unit_ids ?? null,
							'min_time' => isset($point->min_time) ? ($point->min_time instanceof \DateTimeInterface ? $point->min_time->format('d.m.Y') : $point->min_time) : null,
							'max_time' => isset($point->max_time) ? ($point->max_time instanceof \DateTimeInterface ? $point->max_time->format('d.m.Y') : $point->max_time) : null,
						],
						'geometry' => ['type' => 'Point', 'coordinates' => [$lon, $lat]], // GeoJSON is [longitude, latitude]
					];
				}
			}
			$this->template->measurementPointsGeoJson = Json::encode(['type' => 'FeatureCollection', 'features' => $features]);
		}

		// --- List and Pagination Logic ---
		$this->paginator = new Paginator();
		$this->paginator->setPage($this->page);
		$this->paginator->setItemsPerPage($this->itemsPerPage);

		// Tabulku načítáme pokud: není to AJAX, nebo je tabulka invalidní (filtry/řazení), 
		// nebo se nejedná o pouhou aktualizaci analytických grafů.
		$shouldLoadList = !$this->isAjax() || $this->isControlInvalid('list') || !$this->isControlInvalid('analyticsSnippet');

		$measurements = [];
		if ($shouldLoadList) {
			$pivotedQuery = $this->getPivotedQuery(true);
			// Zjistíme, zda je aktivní filtr na konkrétní hodnotu (např. unit_ph) pro potřeby počítání.
			$isUnitFilterActive = false;
			foreach ($this->filter as $key => $value) {
				if (!empty($value) && str_starts_with($key, 'unit_')) {
					$isUnitFilterActive = true;
					break;
				}
			}

			$this->paginator->setItemCount($this->dbRepository->countMeasurementGridItems($this->filter, $this->filterConfig, $this->getMeasurementUnits(true), $isUnitFilterActive));

			if ($this->paginator->getPage() !== $this->page) {
				$this->redirect('this', ['page' => $this->paginator->getPage()]);
			}
			
			$orderByColumn = $this->sortBy;
			$orderBy = null;

			// Adjust orderBy for pivoted columns
			if ($this->sortBy === 'pond_name') {
				$orderBy = new Dibi\Expression('p.name %sql', $this->sortDir);
			} elseif ($this->sortBy === 'measurement_time') {
				$orderBy = new Dibi\Expression('m.measurement_time %sql', $this->sortDir);
			} elseif ($this->sortBy === 'point_name') {
				$orderBy = new Dibi\Expression('mp.name %sql', $this->sortDir);
			} else {
				$orderBy = new Dibi\Expression('%n %sql', $this->sortBy, $this->sortDir); // Pro pivotované sloupce
			}

			if ($orderBy) {
				$pivotedQuery->orderBy($orderBy);
			}

			$measurements = $pivotedQuery
				->limit($this->paginator->getLength())
				->offset($this->paginator->getOffset())
				->fetchAll();
		}
			
		$measurementUnitsMap = $this->getMeasurementUnits(true);
		// Obohatíme data o barevné odznaky pro vizualizaci
		foreach ($measurements as $measurement) {
			foreach ($measurementUnitsMap as $pivotedColumnName => $originalUnitName) {
				if (isset($measurement->$pivotedColumnName) && (is_numeric($measurement->$pivotedColumnName) || is_float($measurement->$pivotedColumnName))) {
					$value = (float) $measurement->$pivotedColumnName;
					$bgColor = $this->getMeasurementValueColor($pivotedColumnName, $value);
					$textColor = $this->getMeasurementValueTextColor($bgColor);
					
					// Nahradíme původní hodnotu objektem
					$measurement->$pivotedColumnName = (object) [
						'value' => $value,
						'bgColor' => $bgColor,
						'textColor' => $textColor,
					];
				}
			}
		}

		$this->template->measurements = $measurements;
			
		$this->template->allColumns = $this->allColumns;
		$this->template->visibleColumns = $this->visibleColumns;
		$this->template->paginator = $this->paginator;
		$this->template->itemCount = $this->paginator->getItemCount();
		$this->template->filter = $this->filter;
		// Do šablony předáme pouze konfiguraci filtrů pro aktuálně viditelné sloupce
		// a speciální filtry (čas od-do), které jsou viditelné vždy.
		$this->template->filterConfig = array_filter(
			$this->filterConfig,
			fn($key) => in_array($key, $this->visibleColumns, true) || str_contains($key, 'measurement_time'),
			ARRAY_FILTER_USE_KEY
		);
		$this->template->sortBy = $this->sortBy;
		$this->template->sortDir = $this->sortDir;
		$this->template->showMap = $this->showMap;
		$this->template->apiGeoJsonProxyUrl = Json::encode($this->geoJsonApiUrl . '/wq_points_results.php');
		$this->template->wmsLayers = $this->getWmsLayersConfig();
		$this->template->showChart = $this->showChart;
		$this->template->analyticsFrames = $this->analyticsFrames; // Přidáno: Předání persistentní proměnné do šablony

		if ($this->isAjax()) {
			$this->redrawControl('filterButton');
			if ($shouldLoadList) {
				$this->redrawControl('list');
			}
			$this->payload->measurementPointsGeoJson = $this->template->measurementPointsGeoJson;
		}
	}

	private function getPivotedQuery(bool $withPivot = true): Dibi\Fluent
	{
		if (empty($this->filterConfig)) {
			if (empty($this->allColumns)) {
				$this->allColumns = $this->getColumnsMetadata();
			}
			$this->initializeFilterConfig();
		}
		$query = $this->dbRepository->getMeasurementGridQuery($this->filter, $this->filterConfig, $this->getMeasurementUnits(true), $withPivot);
		$this->applyAccessPolicies($query); // Apply access policies after base query is built
		return $query;
	}

	private function applyFiltersToQuery(Dibi\Fluent $query, bool $isPivoted = false): void
	{
		// Filters are now applied directly within DbRepository::getMeasurementGridQuery
		// This method can be removed or adapted if additional presenter-specific filtering is needed.
	}
	
	public function actionEdit(int $id): void
	{
		$this->measurement = $this->dbRepository->findMeasurementById($id);
		if (!$this->measurement) {
			$this->error('Měření nebylo nalezeno.');
		}

		$resourceWithId = ['resource' => 'Measurement', 'id' => $this->measurement->id];
		if (!$this->getUser()->isAllowed($resourceWithId, 'edit')) {
			$this->error('K tomuto měření nemáte oprávnění.', IResponse::S403_FORBIDDEN);
		}

		// Načtení dat pro formulář včetně dopočítání pond_id z point_id
		$defaults = $this->measurement->toArray();
		if (!empty($defaults['point_id']) && ($pondId = $this->dbRepository->findMeasurementPointPondId($defaults['point_id']))) {
			$defaults['pond_id'] = $pondId;
			$this->populateMeasurementPoints($defaults['pond_id'], $this['measurementForm']['point_id']);
		}
		$this['measurementForm']->setDefaults($defaults);
		$this->template->measurementId = $id;
		$this->template->title = 'Upravit měření';
		$this->setView('edit');
		$this->prepareMapData();
	}

	public function actionAdd(): void
	{
		if (!$this->getUser()->isAllowed('Measurement', 'add')) {
			$this->error('Nemáte oprávnění pro tuto akci.', IResponse::S403_FORBIDDEN);
		}
		$this->template->title = 'Přidat měření';
		$this->setView('edit');
		$this->template->measurementForm = $this['measurementForm'];
		$this->prepareMapData();
	}

	public function handleDelete(int $id): void
	{
		$measurement = $this->dbRepository->findMeasurementById($id); // Check if exists and not deleted
		if (!$measurement) {
			$this->error('Měření nebylo nalezeno.');
		}

		// Ověření oprávnění pro konkrétní záznam
		$resourceWithId = ['resource' => 'Measurement', 'id' => $id];
		if (!$this->getUser()->isAllowed($resourceWithId, 'delete')) {
			$this->error('Nemáte oprávnění pro tuto akci.', IResponse::S403_FORBIDDEN);
		}

		$this->dbRepository->softDeleteMeasurement($id);

		$this->flashMessage('Měření bylo úspěšně smazáno.', 'success');
		if ($this->isAjax()) {
			$this->redrawControl('list');
			$this->redrawControl('flashes');
		} else {
			$this->redirect('default');
		}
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
		} else {
			$this->redirect('this');
		}
	}

	public function handleBulkDelete(array $measurementIds): void
	{
		if (!$this->getUser()->isAllowed('Measurement', 'delete')) {
			$this->error('Nemáte oprávnění pro tuto akci.', IResponse::S403_FORBIDDEN);
		}

		if (empty($measurementIds)) {
			$this->flashMessage('Nebyly vybrány žádné položky.', 'warning');
		} else {
			$count = $this->dbRepository->bulkSoftDeleteMeasurements($measurementIds);
			$this->flashMessage("Bylo úspěšně smazáno {$count} měření.", 'success');
		}

		$this->redrawControl('list');
		$this->redrawControl('flashes');
	}

	public function handleToggleMap(): void
	{
		if (!$this->isAjax()) {
			$this->error('This action can only be called via AJAX.');
		}

		$visible = $this->getParameter('visible') === '1';

		try {
			$settings = $this->getUserSettings();
			if (!isset($settings['measurementList']) || !is_array($settings['measurementList'])) {
				$settings['measurementList'] = [];
			}
			$settings['measurementList']['showMap'] = $visible;
			$this->saveUserSettings($settings);
			$this->sendJson(['status' => 'ok']);
		} catch (Nette\Application\AbortException $e) {
			throw $e;
		} catch (\Exception $e) {
			\Tracy\Debugger::log($e, \Tracy\ILogger::EXCEPTION);
			$this->getHttpResponse()->setCode(500);
			$this->sendJson(['status' => 'error', 'message' => 'Došlo k chybě při ukládání nastavení.']);
		}
	}
	
	public function handleToggleChart(): void
	{
		if (!$this->isAjax()) {
			$this->error('This action can only be called via AJAX.');
		}

		$visible = $this->getParameter('visible') === '1';

		try {
			$settings = $this->getUserSettings();
			if (!isset($settings['measurementList']) || !is_array($settings['measurementList'])) {
				$settings['measurementList'] = [];
			}
			$settings['measurementList']['showChart'] = $visible;
			$this->saveUserSettings($settings);
			$this->sendJson(['status' => 'ok']);
		} catch (Nette\Application\AbortException $e) {
			throw $e;
		} catch (\Exception $e) {
			\Tracy\Debugger::log($e, \Tracy\ILogger::EXCEPTION);
			$this->getHttpResponse()->setCode(500);
			$this->sendJson(['status' => 'error', 'message' => 'Došlo k chybě při ukládání nastavení.']);
		}
	}

	public function handleSaveColumnPreferences(array $columns): void
	{
		$allColumns = $this->getColumnsMetadata();
		$columnsToSave = array_values(array_filter(
			$columns,
			fn($column) => isset($allColumns[$column])
		));

		$settings = $this->getUserSettings();
		if (!isset($settings['measurementList']) || !is_array($settings['measurementList'])) {
			$settings['measurementList'] = [];
		}
		$settings['measurementList']['visibleColumns'] = $columnsToSave;
		$this->saveUserSettings($settings);

		$this->visibleColumns = $columnsToSave;

		$this->flashMessage('Zobrazení sloupců bylo aktualizováno.', 'success');
		$this->redrawControl('list');
		$this->redrawControl('flashes');
		$this->redrawControl('filterFormWrapper');
	}

	protected function createComponentImportControl(): ImportControl
	{
		$control = new ImportControl($this->dbRepository);
		$control->setModuleContext('Measurement');
		return $control;
	}

	public function handleAddAnalyticsFrame(): void
	{
		$this->analyticsFrames[] = 'f' . (count($this->analyticsFrames) + 1);
		$this->redrawControl('analyticsSnippet');
	}

	public function handleRemoveAnalyticsFrame(string $frame): void
	{
		$this->analyticsFrames = array_diff($this->analyticsFrames, [$frame]);
		$this->redrawControl('analyticsSnippet');
	}

	protected function createComponentAnalytics(): Nette\Application\UI\Multiplier
	{
		return new Nette\Application\UI\Multiplier(function ($name) {
			return new \App\Presentation\Components\AnalyticsControl\AnalyticsControl($this->dbRepository, $this->cacheStorage, $this->apiCredentials, $this);
		});
	}

	protected function createComponentMeasurementForm(): Form
	{
		$form = new Form;

		$ponds = $this->dbRepository->findAllPondsForSelect();
		$pondSelect = $form->addSelect('pond_id', 'Rybník:', $ponds)
			->setPrompt('- Vyberte rybník -')
			->setHtmlAttribute('data-url', $this->link('updateMeasurementPoints!'));

		$pointSelect = $form->addSelect('point_id', 'Monitorovací profil:', [])->setPrompt('- Vyberte monitorovací profil -')
			->setRequired('Prosím, vyberte monitorovací profil.');

		$units = $this->dbRepository->findAllMeasurementUnitsForSelect();
		$form->addSelect('unit_id', 'Měřící velíčina:', $units)->setPrompt('Vyberte jednotku');

		$form->addText('value', 'Naměřená hodnota:')
			->setRequired('Prosím, zadejte naměřenou hodnotu.')
			->setHtmlType('number')
			->setHtmlAttribute('step', '0.01')
			->addRule(Form::FLOAT, 'Hodnota musí být číslo.');
			
		$form->addText('measurement_time', 'Čas měření:')
			->setRequired()
			->setHtmlType('datetime-local');

		// Pokud byl formulář odeslán, musíme naplnit selectbox bodů, aby prošla validace
		if ($this->getRequest()->isMethod('POST')) {
			$post = $this->getRequest()->getPost();
			// pond_id může být '0', což je validní hodnota pro "Bez rybníka"
			$submittedPondId = isset($post['pond_id']) && $post['pond_id'] !== '' ? (int)$post['pond_id'] : null;
			$this->populateMeasurementPoints($submittedPondId, $pointSelect);
		} else {
			// Při prvním načtení (např. actionAdd) naplníme všemi body typu 1
			$this->populateMeasurementPoints(null, $pointSelect);
		}

		$form->addSubmit('send', 'Uložit');
		$form->onSuccess[] = [$this, 'measurementFormSucceeded'];
		return $form;
	}

	public function handleUpdateMeasurementPoints(string|int|null $pondId = null): void
	{
		// When the select is reset, Nette can pass an empty string "", which is not a valid ?int.
		$pondIdInt = ($pondId !== '' && $pondId !== null) ? (int)$pondId : null;
		$points = $this->dbRepository->findMeasurementPointsForSelect($pondIdInt);
		$this->sendJson(['points' => $points]);
	}

	public function measurementFormSucceeded(Form $form, array $values): void
	{
		$id = $this->getParameter('id');

		// Převedeme lokální čas z formuláře na databázový formát
		if ($values['measurement_time'] instanceof \Nette\Utils\DateTime) {
			$values['measurement_time'] = $values['measurement_time']->format('Y-m-d H:i:s');
		}

		// Odstraníme pond_id, protože v tabulce měření už není (vazba je přes bod)
		unset($values['pond_id']);

		if ($id) {
			$this->dbRepository->updateMeasurement((int)$id, $values);
			$this->flashMessage('Měření bylo úspěšně upraveno.', 'success');
		} else {
			$this->dbRepository->insertMeasurementData($values);
			$this->flashMessage('Měření bylo úspěšně přidáno.', 'success');
		}
		$this->redirect('default');
	}

	private function populateMeasurementPoints(?int $pondId, \Nette\Forms\Controls\SelectBox $select): void
	{
		$select->setItems($this->dbRepository->findMeasurementPointsForSelect($pondId));
	}

	private function getColumnsMetadata(): array
	{
		$columns = $this->dbRepository->getColumnsMetadata('ubli_measurements');

		// Seznam sloupců, které nechceme uživateli nabízet k zobrazení.
		$excludedColumns = [
			'id',
			'pond_id', // Skryjeme ID rybníka
			'point_id', // Skryjeme ID bodu
			'unit_id', // Skryjeme ID jednotky
			'created_at',
			'updated_at',
			'deleted_at',
			'value', // 'value' will be pivoted into unit-specific columns
			'coordinates_gps', // Tento sloupec se v pivotovaném pohledu nepoužívá
		];

		$metadata = [];
		// Manuálně přidáme sloupce z joinovaných tabulek
		$metadata['pond_name'] = 'Rybník';
		$metadata['point_name'] = 'Monitorovací profil';

		$measurementUnitsMap = $this->getMeasurementUnits();
		foreach ($measurementUnitsMap as $pivotedColumnName => $originalUnitName) {
			$metadata[$pivotedColumnName] = $originalUnitName; // Use original name as label
		}

		foreach ($columns as $name => $comment) {
			if (!in_array($name, $excludedColumns, true)) {
				$metadata[$name] = !empty($comment) ? $comment : ucfirst(str_replace('_', ' ', $name));
			}
		}
		return $metadata;
	}

	private function initializeFilterConfig(): void
	{
		$specificConfig = [
			// 'value' is no longer a direct filterable column in the pivoted view
			'measurement_time_from' => ['type' => 'datetime-local', 'label' => 'Čas měření od', 'db_operator' => '>=', 'db_column' => 'm.measurement_time', 'db_format' => '%s'],
			'measurement_time_to' => ['type' => 'datetime-local', 'label' => 'Čas měření do', 'db_operator' => '<=', 'db_column' => 'm.measurement_time', 'db_format' => '%s'],
			'measurement_time' => false, // Zakážeme původní filtr pro 'measurement_time'
			'id' => false,
			'created_at' => false,
			'updated_at' => false,
			'deleted_at' => false,
		];

		$dynamicConfig = [];

		$user = $this->getUser();
		$userRoleIds = json_decode($user->getIdentity()->getData()['roles'] ?? '[]', true);
		$subjectId = $user->getIdentity()->getData()['subject_id'] ?? null;
		$ponds = $this->dbRepository->findPondsWithMeasurementsForPairs($userRoleIds, $subjectId);
		$points = $this->dbRepository->findMeasurementPointsWithMeasurementsForPairs($userRoleIds, $subjectId);

		// Manuálně přidáme filtr pro název rybníka, protože je v joinu a není v metadatech `ubli_measurements`
		$dynamicConfig['pond_name'] = [
			'type' => 'select',
			'label' => 'Rybník',
			'db_operator' => '=',
			'db_format' => '%d',
			'items' => $ponds
		];
		$dynamicConfig['point_name'] = [
			'type' => 'select',
			'label' => 'Monitorovací profil',
			'db_operator' => '=',
			'db_format' => '%d',
			'items' => $points
		];

		// Nejprve přidáme specifické filtry, které nejsou odvozeny od sloupců (např. čas od-do)
		if (isset($specificConfig['measurement_time_from'])) {
			$dynamicConfig['measurement_time_from'] = $specificConfig['measurement_time_from'];
		}
		if (isset($specificConfig['measurement_time_to'])) {
			$dynamicConfig['measurement_time_to'] = $specificConfig['measurement_time_to'];
		}

		// Poté projdeme všechny sloupce a přidáme pro ně filtry, pokud již neexistují nebo nejsou zakázané
		foreach ($this->allColumns as $columnName => $label) {
			$override = $specificConfig[$columnName] ?? [];
			if ($override === false || isset($dynamicConfig[$columnName])) {
				continue;
			}

			// Hodnoty parametrů (unit_*) ve filtru tabulky nenabízíme (filtrování rozsahem nebo vůbec -> varianta vůbec)
			if (str_starts_with($columnName, 'unit_')) {
				continue;
			}

			$defaultFilter = ['type' => 'text', 'label' => $label, 'db_operator' => '=', 'db_format' => '%s'];
			$dynamicConfig[$columnName] = array_merge($defaultFilter, $override);
		}

		$this->filterConfig = $dynamicConfig;
	}

	private function applyAccessPolicies(Dibi\Fluent $query): void
	{
		$user = $this->getUser();
		if (!$user->isLoggedIn()) {
			$query->where('1=0');
			return;
		}

		$identity = $user->getIdentity();
		$userRolesJson = $identity ? ($identity->getData()['roles'] ?? '[]') : '[]';
		$userRoleIds = json_decode($userRolesJson, true) ?: [];
		$subjectId = $identity ? ($identity->getData()['subject_id'] ?? null) : null;

		$this->dbRepository->applyMeasurementSecurity(
			$query,
			$userRoleIds,
			$subjectId ? (int)$subjectId : null,
			'mp',
			'p'
		);
	}

	protected function createComponentPointForm(): Form
	{
		$form = new Form;
		$form->getElementPrototype()->class('ajax'); // Formulář bude odesílán AJAXem

		$form->addSelect('pond_id', 'Rybník', $this->dbRepository->findAllPondsForSelect())->setPrompt('- Bez rybníka -')
			->setHtmlAttribute('class', 'form-select')
			->setHtmlAttribute('id', 'point-pond-id');

		$form->addText('name', 'Název profilu')
			->setRequired('Zadejte název profilu.')
			->setHtmlAttribute('class', 'form-control');

		$form->addSelect('type', 'Typ profilu', [
			2 => 'Řeka',
			1 => 'Rybník',
			0 => 'MMS'
		])->setDefaultValue(1)
			->setHtmlAttribute('class', 'form-select')
			->setHtmlAttribute('id', 'point-type-select');

		$form->addText('coordinates_gps', 'GPS souřadnice')
			->setNullable()
			->setHtmlAttribute('placeholder', 'např. 49.123, 15.456')
			->setHtmlAttribute('class', 'form-control');

		$form->addSubmit('save', 'Uložit')
			->setHtmlAttribute('class', 'btn btn-green');

		$form->onSuccess[] = [$this, 'pointFormSucceeded'];

		return $form;
	}

	public function pointFormSucceeded(Form $form, array $values): void
	{
		if (!$this->getUser()->isAllowed('Measurement', 'add')) {
			$this->error('Nemáte oprávnění.', IResponse::S403_FORBIDDEN);
		}

		$newId = $this->dbRepository->insertMeasurementPoint($values);

		$this->flashMessage('Monitorovací profil byl úspěšně přidán.', 'success');

		// Pokud jde o AJAX, pošleme payload s novým bodem pro aktualizaci selectboxu v JS
		if ($this->isAjax()) {
			$this->payload->newPoint = [
				'id' => $newId,
				'name' => $values['name'],
				'pond_id' => $values['pond_id'],
				'coordinates_gps' => $values['coordinates_gps'],
				'type' => $values['type']
			];
			$this->redrawControl('flashes');
		} else {
			$this->redirect('this');
		}
	}

	private function prepareMapData(): void
	{
		$points = $this->dbRepository->findMeasurementPointsForMap(null, 1); // type = 1 for user points

		$features = [];
		foreach ($points as $point) {
			$coords = explode(',', $point->coordinates_gps);
			if (count($coords) === 2 && is_numeric(trim($coords[0])) && is_numeric(trim($coords[1]))) {
				$lat = (float)trim($coords[0]);
				$lon = (float)trim($coords[1]);
				$features[] = [
					'type' => 'Feature',
					'properties' => [
						'id' => $point->id,
						'name' => $point->name,
						'source' => $point->source ?? null,
						'type' => $point->type,
						'pond_id' => $point->pond_id,
						'variables' => $point->variables ?? null,
						'unit_ids' => $point->unit_ids ?? null,
						'min_time' => isset($point->min_time) ? ($point->min_time instanceof \DateTimeInterface ? $point->min_time->format('d.m.Y') : $point->min_time) : null,
						'max_time' => isset($point->max_time) ? ($point->max_time instanceof \DateTimeInterface ? $point->max_time->format('d.m.Y') : $point->max_time) : null,
					],
					'geometry' => ['type' => 'Point', 'coordinates' => [$lon, $lat]],
				];
			}
		}
		$this->template->measurementPointsGeoJson = Json::encode(['type' => 'FeatureCollection', 'features' => $features]);
		$this->template->pondsOsmIdMap = Json::encode($this->dbRepository->findPondsOsmIdsMap());
		$this->template->geoJsonApiUrl = Json::encode($this->geoJsonApiUrl . '/wq_points_results.php');
		$this->template->wmsLayers = $this->getWmsLayersConfig();
	}
}
