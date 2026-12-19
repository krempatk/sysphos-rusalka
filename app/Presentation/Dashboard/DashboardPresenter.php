<?php

declare(strict_types=1);

namespace App\Presentation\Dashboard;

use Nette;
use Nette\Utils\Json;
use Nette\Utils\JsonException;
use Nette\Http\IResponse;
use Nette\Utils\Strings; // Přidáno pro použití Strings::webalize
use App\Presentation\Traits\ApiProxyTrait;
use App\Model\DbRepository;
use Dibi;
use App\Presentation\Traits\UserSettingsTrait;
use App\Presentation\Traits\MapTrait;
use App\Presentation\Traits\MeasurementVisualizationTrait;

final class DashboardPresenter extends \Nette\Application\UI\Presenter
{
	use UserSettingsTrait;
	use MapTrait;
	use ApiProxyTrait; // Use the new trait
	use MeasurementVisualizationTrait;

	private string $geoJsonApiUrl;

	#[Nette\Application\Attributes\Persistent]
	public array $analyticsFrames = ['f1'];

	#[Nette\Inject]
	public function __construct(
		private Nette\Caching\Storage $cacheStorage,
		private DbRepository $dbRepository,
		array $apiCredentials, // Nette automaticky předá parametry z config.neon
	) {
		$this->apiLoginEmail = $apiCredentials['loginEmail'];
		$this->apiPassword = $apiCredentials['password'];
		$this->geoJsonApiUrl = $apiCredentials['geoJsonApiUrl'];
		$this->initializeApiProxyTrait($this, $this->cacheStorage); // Initialize the trait with cache
		$this->apiBaseUrl = $apiCredentials['baseUrl'];
	}

	/**
	 * Ensures the user is logged in before accessing the dashboard.
	 * This presenter has its own security check because it's accessible
	 * to all logged-in users, unlike other presenters that require specific permissions.
	 */
	protected function startup(): void
	{
		parent::startup();
		if (!$this->getUser()->isLoggedIn()) {
			$this->redirect('Sign:default');
		}
	}

	protected function beforeRender(): void
	{
		parent::beforeRender();
		$identity = $this->getUser()->getIdentity();
		if ($identity) {
			$data = $identity->getData();
			$roleNames = $data['role_names'] ?? null;
			if ($roleNames === null) {
				$roleIds = json_decode((string)($data['roles'] ?? '[]'), true);
				$roleNames = [];
				if (is_array($roleIds) && !empty($roleIds)) {
					foreach ($this->dbRepository->findRolesByIds(array_map('intval', $roleIds)) as $roleRow) {
						$roleNames[] = $roleRow->name;
					}
				}
			}
			$this->template->loggedUserRoleNames = $roleNames;
		}
	}

	public function renderDefault(): void
	{
		$settings = $this->getUserSettings();
		$layout = $settings['dashboardLayout'] ?? null;

		// Pass the raw layout string, or the string 'null' if it's empty/null for JS
		$this->template->dashboardLayoutJs = $layout ? Json::encode($layout) : 'null';

		$identity = $this->getUser()->getIdentity();
		$userRoleIds = json_decode($identity->getData()['roles'] ?? '[]', true);
		$subjectId = $identity->getData()['subject_id'] ?? null;

		// --- Map Data Logic ---
		$pondsForMap = $this->dbRepository->findAllActiveWithCoordinates($userRoleIds, $subjectId);

		// Data pro select box na mapě (rybníky s osm_id)
		$pondsForSelectArray = array_filter($pondsForMap, fn($pond) => !empty($pond->osm_id));
		$pondsForSelectArray = array_map(fn($pond) => ['id' => $pond->id, 'osm_id' => $pond->osm_id, 'name' => $pond->name], $pondsForSelectArray);
		// Seřadíme pole pro select box podle názvu
		usort($pondsForSelectArray, fn($a, $b) => strcoll($a['name'], $b['name']));
		$this->template->pondsForSelect = $pondsForSelectArray;

		// Mapa OSM ID → DB ID pro JavaScript (rybníky, které jsou v DB)
		$osmToIdMap = [];
		foreach ($pondsForSelectArray as $pond) {
			$osmToIdMap[(string)$pond['osm_id']] = (int)$pond['id'];
		}
		$this->template->pondsOsmToIdMapJs = Json::encode($osmToIdMap);

		// Data pro GeoJSON polygony
		$features = [];
		foreach ($pondsForMap as $pond) {
			if (isset($pond->coordinates_gps) && !empty($pond->coordinates_gps)) {
				// Ořízneme 'SRID=...;POLYGON((' a koncové '))'
				$coordString = preg_replace('/^SRID=\d+;POLYGON\(\((.*)\)\)$/', '$1', trim($pond->coordinates_gps));
				if ($coordString === trim($pond->coordinates_gps)) { // Pokud se regex neaplikoval, zkusíme starší metodu
					$coordString = substr(trim($pond->coordinates_gps), 3, -3);
				}

				$ringsStrings = explode('],[', $coordString);
				$polygonCoordinates = [];
				foreach ($ringsStrings as $ringString) {
					if (empty(trim($ringString))) continue;
					$pairs = explode(',', $ringString);
					$ringCoordinates = [];
					foreach ($pairs as $pair) {
						$parts = explode(' ', trim($pair));
						if (count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
							$ringCoordinates[] = [(float)$parts[0], (float)$parts[1]];
						}
					}
					if (!empty($ringCoordinates)) {
						$polygonCoordinates[] = $ringCoordinates;
					}
				}
				if (!empty($polygonCoordinates)) {
					$features[] = [
						'type' => 'Feature',
						'properties' => [
							'name' => $pond->name,
							'osm_id' => $pond->osm_id, // Přidáno osm_id do vlastností
							'chp_4_max' => $pond->hydrological_number ?? null,
							'editUrl' => $this->link('Pond:show', ['id' => $pond->id]),
						],
						'geometry' => [
							'type' => 'Polygon',
							'coordinates' => $polygonCoordinates,
						],
					];
				}
			}
		}

		// --- Measurement Points Data (for the map) ---
		$pointsForMap = $this->dbRepository->findMeasurementPointsForMap(null, null, $userRoleIds, $subjectId);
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
						'source' => $point->source ?? null,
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

		$this->template->pondsGeoJson = Json::encode([
			'type' => 'FeatureCollection',
			'features' => $features,
		]);

		// Předáme URL pro proxy endpoint pro statistiky, aby je JavaScript mohl bezpečně použít
		// Použijeme Json::encode pro bezpečné předání do JS. V Latte pak použijeme |noescape
		$this->template->wqDataProxyUrl = Json::encode($this->link('apiProxy!', ['endpoint' => 'get_wqdata_date']));
		$this->template->datesListProxyUrl = Json::encode($this->link('apiProxy!', ['endpoint' => 'get_dates_list']));
		$this->template->apiGeoJsonProxyUrl = Json::encode($this->geoJsonApiUrl . '/wq_points_results.php');

		$this->template->wmsLayers = $this->getWmsLayersConfig();
		// Předáme URL pro proxy endpoint pro statistiky, aby je JavaScript mohl bezpečně použít
		// Použijeme Json::encode pro bezpečné předání do JS. V Latte pak použijeme |noescape
		$this->template->statsBatchProxyUrl = Json::encode($this->link('getStatsBatch!'));
		$this->template->vegetationStatsProxyUrl = Json::encode($this->link('getVegetationStats!'));
		$this->template->vegetationAvailableYearsProxyUrl = Json::encode($this->link('getVegetationAvailableYears!'));
		
		$this->template->analyticsFrames = $this->analyticsFrames;
	}

	/**
	 * Uloží nové rozložení dashboardu pro aktuálně přihlášeného uživatele.
	 * Voláno přes AJAX.
	 */
	public function handleSaveLayout(): void
	{
		if (!$this->isAjax()) {
			$this->error('This action can only be called via AJAX.');
		}

		try {
			// Decode and validate the JSON payload
			$layout = Json::decode($this->getHttpRequest()->getRawBody());

			$settings = $this->getUserSettings();
			$settings['dashboardLayout'] = $layout;
			$this->saveUserSettings($settings);

			$this->sendJson(['status' => 'ok']);

		} catch (JsonException $e) {
			$this->getHttpResponse()->setCode(IResponse::S400_BAD_REQUEST);
			$this->sendJson(['status' => 'error', 'message' => 'Neplatná data ve formátu JSON.']);
		} catch (Nette\Application\AbortException $e) {
			throw $e; // Nette používá tuto výjimku pro ukončení požadavku, je třeba ji znovu vyhodit.
		} catch (\Exception $e) {
			\Tracy\Debugger::log($e, \Tracy\ILogger::EXCEPTION);
			$this->getHttpResponse()->setCode(IResponse::S500_INTERNAL_SERVER_ERROR);
			$this->sendJson(['status' => 'error', 'message' => 'Při ukládání rozložení nastala chyba.']);
		}
	}

	/**
	 * Resets the dashboard layout to default by clearing the saved configuration.
	 */
	public function handleResetLayout(): void
	{
		$settings = $this->getUserSettings();
		unset($settings['dashboardLayout']);
		$this->saveUserSettings($settings);
		$this->flashMessage('Rozložení nástěnky bylo obnoveno na výchozí.', 'success');
		$this->redirect('this');
	}

	public function handleGetLatestMeasurements(): void
	{
		$this->getHttpResponse()->setContentType('application/json');
		// Dočasně odstraněn try-catch blok pro zobrazení celé chybové stránky Tracy

		// 1. Získáme mapování jednotek
		$measurementUnitsMap = $this->getMeasurementUnits(true);

		$identity = $this->getUser()->getIdentity();
		$userRoleIds = json_decode($identity->getData()['roles'] ?? '[]', true);
		$subjectId = $identity->getData()['subject_id'] ?? null;

		// 2. Získání dat z repository
		$data = $this->dbRepository->getLatestMeasurementsPivot($measurementUnitsMap, $userRoleIds, $subjectId);

		// Přeformátujeme datum do ISO 8601 formátu, aby mu JavaScript spolehlivě rozuměl.
		// Formát "YYYY-MM-DD HH:MM:SS" může v některých prohlížečích způsobovat "Invalid Date".
		foreach ($data as &$row) {
			if (is_object($row) && isset($row->measurement_time) && $row->measurement_time instanceof \DateTimeInterface) {
				$row->measurement_time = $row->measurement_time->format('Y-m-d\TH:i:s');
			}
			// Přidáme URL pro proklik na detail rybníka
			if (is_object($row) && isset($row->pond_id)) {
				$row->pond_edit_url = $this->link('Pond:show', ['id' => $row->pond_id]);
			}
		}
		unset($row); // Zrušíme referenci po dokončení cyklu

		// Obohatíme data o barevné odznaky pro vizualizaci
		foreach ($data as &$row) {
			foreach ($measurementUnitsMap as $pivotedColumnName => $originalUnitName) {
				if (isset($row->$pivotedColumnName) && (is_numeric($row->$pivotedColumnName) || is_float($row->$pivotedColumnName))) {
					$value = (float) $row->$pivotedColumnName;
					$bgColor = $this->getMeasurementValueColor($pivotedColumnName, $value);
					$textColor = $this->getMeasurementValueTextColor($bgColor);
					
					// Nahradíme původní hodnotu objektem, který obsahuje všechny potřebné informace pro šablonu.
					$row->$pivotedColumnName = (object) [
						'value' => $value, 'bgColor' => $bgColor, 'textColor' => $textColor,
					];
				}
			}
		}
		unset($row); // Zrušíme referenci po dokončení cyklu

		// 6. Připravíme hlavičky a data pro odeslání
		$headers = [
			'point_details' => 'Monitorovací profil<br><small class="fw-normal">Čas měření</small>'
		];
		// Zobrazíme jen prvních pár jednotek, aby widget nebyl přeplněný
		$visibleUnits = array_slice($measurementUnitsMap, 0, 4, true);
		foreach ($visibleUnits as $key => $label) {
			$headers[$key] = $label;
		}

		$responsePayload = [
			'headers' => $headers,
			'unitsMap' => $measurementUnitsMap,
			'data' => $data,
		];

		$this->sendJson($responsePayload);
	}

	/**
	 * Proxy pro volání externího API pro endpoint get_stats_batch.
	 * Frontend volá tento zabezpečený endpoint, který následně na straně serveru
	 * volá nezabezpečené HTTP API.
	 */
	public function handleGetStatsBatch(): void
	{
		$maxRetries = 1; // Povolíme jeden pokus o opakování v případě vypršení tokenu.
		$attempt = 0;
		$response = null;
		$statusCode = 0;

		// 1. Sestavíme URL pro volání externího API
		$queryParams = $this->getHttpRequest()->getQuery();
		unset($queryParams['do']); // Odstraníme parametr pro Nette signál

		$queryParams['point_count_threshold'] = 10;
		$endpoint = 'get_stats_batch';

		// Voláme obecnou metodu z traitu pro provedení API volání
		$result = $this->callExternalApi($endpoint, $queryParams);

		// Pokud volání API bylo úspěšné, obohatíme data o barvy
		if ($result['statusCode'] === 200 && $result['responseBody']) {
			try {
				$data = Json::decode($result['responseBody'], Json::FORCE_ARRAY);

				// Projdeme data pro každý rybník a jeho statistiky
				foreach ($data as &$pondData) {
					if (isset($pondData['stats']) && is_array($pondData['stats'])) {
						foreach ($pondData['stats'] as &$stat) {
							$chlaValue = (float)($stat['median'] ?? 0);
							$bgColor = $this->getChlaColor($chlaValue);
							$stat['color'] = $bgColor;
							$stat['textColor'] = $this->getChlaTextColor($bgColor);
						}
					}
				}
				$result['responseBody'] = Json::encode($data);
			} catch (JsonException $e) {
				// Pokud dekódování selže, necháme původní responseBody a chyba se projeví na frontendu.
			}
		}

		// Nastavíme HTTP status kód a odešleme odpověď
		$this->getHttpResponse()->setCode($result['statusCode']);
		$this->getHttpResponse()->setContentType('application/json');
		$this->getHttpResponse()->setExpiration(null);
		$this->sendResponse(new Nette\Application\Responses\TextResponse($result['responseBody'] ?: '[]'));
	}

	/**
	 * Získá seznam dostupných let pro vegetační období podle vybraných rybníků.
	 * Volá externí API get_dates_list pro každý rybník a extrahuje unikátní roky.
	 */
	public function handleGetVegetationAvailableYears(?array $pondIds = null): void
	{
		$identity = $this->getUser()->getIdentity();
		$userRoleIds = json_decode($identity->getData()['roles'] ?? '[]', true);
		$subjectId = $identity->getData()['subject_id'] ?? null;

		$pondsForMap = $this->dbRepository->findAllActiveWithCoordinates($userRoleIds, $subjectId);
		$ponds = array_filter($pondsForMap, fn($pond) => !empty($pond->osm_id));

		if ($pondIds !== null && !empty($pondIds)) {
			$pondIds = array_map('intval', $pondIds);
			$ponds = array_filter($ponds, fn($pond) => in_array((int)$pond->id, $pondIds, true));
		}

		$osmIds = array_map(fn($pond) => $pond->osm_id, $ponds);
		if (empty($osmIds)) {
			$this->sendJson([]);
		}

		$allYears = [];
		\Tracy\Debugger::log('handleGetVegetationAvailableYears - osmIds: ' . json_encode($osmIds), 'vegetation');
		foreach ($osmIds as $osmId) {
			$queryParams = [
				'osm_id' => $osmId,
				'feature' => 'ChlA'
			];

			$result = $this->callExternalApi('get_dates_list', $queryParams);
			\Tracy\Debugger::log('get_dates_list for osm_id=' . $osmId . ' status=' . $result['statusCode'] . ' body=' . ($result['responseBody'] ?? 'null'), 'vegetation');
			if ($result['statusCode'] === 200 && $result['responseBody'] && $result['responseBody'] !== '[]') {
				try {
					$decoded = Json::decode($result['responseBody'], Json::FORCE_ARRAY);
					$datesList = [];
					if (isset($decoded['date']) && is_array($decoded['date'])) {
						$datesList = $decoded['date'];
					} elseif (is_array($decoded)) {
						$datesList = $decoded;
					}

					foreach ($datesList as $dateItem) {
						$dateStr = null;
						if (is_string($dateItem)) {
							$dateStr = $dateItem;
						} elseif (is_array($dateItem) && isset($dateItem['date'])) {
							$dateStr = $dateItem['date'];
						} elseif (is_object($dateItem) && isset($dateItem->date)) {
							$dateStr = $dateItem->date;
						}
						if ($dateStr) {
							$yearStr = substr(trim((string)$dateStr), 0, 4);
							if (is_numeric($yearStr)) {
								$year = (int)$yearStr;
								if ($year >= 1990 && $year <= 2100) {
									$allYears[$year] = true;
								}
							}
						}
					}
				} catch (JsonException $e) {
					\Tracy\Debugger::log('JsonException: ' . $e->getMessage(), 'vegetation');
				}
			}
		}
		\Tracy\Debugger::log('handleGetVegetationAvailableYears - result years: ' . json_encode(array_keys($allYears)), 'vegetation');

		$years = array_keys($allYears);
		rsort($years);
		$this->sendJson($years);
	}

	public function handleGetVegetationStats(?array $years = null, ?array $pondIds = null): void
	{
		if ($years === null || empty($years)) {
			$years = [(int)date('Y')];
		}

		if ($pondIds === null || empty($pondIds)) {
			$this->sendJson([]);
		}

		$identity = $this->getUser()->getIdentity();
		$userRoleIds = json_decode($identity->getData()['roles'] ?? '[]', true);
		$subjectId = $identity->getData()['subject_id'] ?? null;

		$pondsForMap = $this->dbRepository->findAllActiveWithCoordinates($userRoleIds, $subjectId);
		$ponds = array_filter($pondsForMap, fn($pond) => !empty($pond->osm_id));

		$pondIds = array_map('intval', $pondIds);
		$ponds = array_filter($ponds, fn($pond) => in_array((int)$pond->id, $pondIds, true));

		$osmIds = array_map(fn($pond) => $pond->osm_id, $ponds);
		if (empty($osmIds)) {
			$this->sendJson([]);
		}

		$idList = implode(',', $osmIds);

		// Normalizace let: převedeme stringy na inty
		$years = array_map('intval', $years);
		$years = array_unique($years);

		$isSingleYear = count($years) === 1;
		$isSinglePond = count($ponds) === 1;
		$singleYear = reset($years);

		if ($isSinglePond && !$isSingleYear) {
			// Speciální zobrazení: 1 rybník a více roků -> v řádcích jednotlivé roky, ve sloupcích 4 vegetační období
			rsort($years);
			$singlePond = reset($ponds);
			$osmId = $singlePond->osm_id;
			$response = [];

			foreach ($years as $yr) {
				$periods = [
					'period1' => ['start' => "$yr-05-01", 'end' => "$yr-07-15"],
					'period2' => ['start' => "$yr-07-16", 'end' => "$yr-09-30"],
					'period3' => ['start' => "$yr-05-01", 'end' => "$yr-09-30"],
					'period4' => ['start' => "$yr-01-01", 'end' => "$yr-12-31"],
				];

				$yearStats = [
					'period1' => null,
					'period2' => null,
					'period3' => null,
					'period4' => null,
				];

				foreach ($periods as $key => $dates) {
					$queryParams = [
						'id_list' => $idList,
						'date_start' => $dates['start'],
						'date_end' => $dates['end'],
						'feature' => 'ChlA',
						'point_count_threshold' => 10
					];

					$result = $this->callExternalApi('get_stats_batch', $queryParams);
					$periodStats = [];
					if ($result['statusCode'] === 200 && $result['responseBody']) {
						try {
							$decoded = Json::decode($result['responseBody'], Json::FORCE_ARRAY);
							foreach ($decoded as $pondData) {
								if (isset($pondData['stats']) && is_array($pondData['stats'])) {
									$stat = $this->calculatePeriodAggregateStats($pondData['stats']);
									if ($stat !== null) {
										$yearStats[$key] = $stat;
									}
								}
							}
						} catch (JsonException $e) {
							// ignore
						}
					}
				}

				$response[] = [
					'id' => $singlePond->id,
					'name' => $singlePond->name,
					'osm_id' => $osmId,
					'year' => $yr,
					'mode' => 'single_pond_multi_year',
					'p1' => $yearStats['period1'],
					'p2' => $yearStats['period2'],
					'p3' => $yearStats['period3'],
					'p4' => $yearStats['period4'],
				];
			}
		} elseif ($isSingleYear) {
			sort($years);
			// Původní chování - 4 období pro jeden rok
			$periods = [
				'period1' => ['start' => "$singleYear-05-01", 'end' => "$singleYear-07-15"],
				'period2' => ['start' => "$singleYear-07-16", 'end' => "$singleYear-09-30"],
				'period3' => ['start' => "$singleYear-05-01", 'end' => "$singleYear-09-30"],
				'period4' => ['start' => "$singleYear-01-01", 'end' => "$singleYear-12-31"],
			];

			$statsByPeriod = [];
			foreach ($periods as $key => $dates) {
				$queryParams = [
					'id_list' => $idList,
					'date_start' => $dates['start'],
					'date_end' => $dates['end'],
					'feature' => 'ChlA',
					'point_count_threshold' => 10
				];

				$result = $this->callExternalApi('get_stats_batch', $queryParams);
				$periodStats = [];
				if ($result['statusCode'] === 200 && $result['responseBody']) {
					try {
						$decoded = Json::decode($result['responseBody'], Json::FORCE_ARRAY);
						foreach ($decoded as $pondData) {
							if (isset($pondData['stats']) && is_array($pondData['stats'])) {
								$stat = $this->calculatePeriodAggregateStats($pondData['stats']);
								if ($stat !== null) {
									$periodStats[$pondData['osm_id']] = $stat;
								}
							}
						}
					} catch (JsonException $e) {
						// ignore
					}
				}
				$statsByPeriod[$key] = $periodStats;
			}

			$response = [];
			foreach ($ponds as $pond) {
				$osmId = $pond->osm_id;
				$response[] = [
					'id' => $pond->id,
					'name' => $pond->name,
					'osm_id' => $osmId,
					'mode' => 'single',
					'p1' => $statsByPeriod['period1'][$osmId] ?? null,
					'p2' => $statsByPeriod['period2'][$osmId] ?? null,
					'p3' => $statsByPeriod['period3'][$osmId] ?? null,
					'p4' => $statsByPeriod['period4'][$osmId] ?? null,
				];
			}
		} else {
			sort($years);
			// Více let - zobrazíme jen Vegetační období (period3) pro každý rok
			$yearsStats = [];
			foreach ($years as $yr) {
				$queryParams = [
					'id_list' => $idList,
					'date_start' => "$yr-05-01",
					'date_end' => "$yr-09-30",
					'feature' => 'ChlA',
					'point_count_threshold' => 10
				];

				$result = $this->callExternalApi('get_stats_batch', $queryParams);
				$yearPondStats = [];
				if ($result['statusCode'] === 200 && $result['responseBody']) {
					try {
						$decoded = Json::decode($result['responseBody'], Json::FORCE_ARRAY);
						foreach ($decoded as $pondData) {
							if (isset($pondData['stats']) && is_array($pondData['stats'])) {
								$stat = $this->calculatePeriodAggregateStats($pondData['stats']);
								if ($stat !== null) {
									$yearPondStats[$pondData['osm_id']] = $stat;
								}
							}
						}
					} catch (JsonException $e) {
						// ignore
					}
				}
				$yearsStats[$yr] = $yearPondStats;
			}

			$response = [];
			foreach ($ponds as $pond) {
				$osmId = $pond->osm_id;
				$item = [
					'id' => $pond->id,
					'name' => $pond->name,
					'osm_id' => $osmId,
					'mode' => 'multi',
					'years' => [],
				];
				foreach ($years as $yr) {
					$item['years'][(string)$yr] = $yearsStats[$yr][$osmId] ?? null;
				}
				$response[] = $item;
			}

			$response = array_merge(...array_map(function($pond) use ($yearsStats, $years) {
				return [$pond];
			}, $response));
		}

		if (!$isSinglePond || $isSingleYear) {
			usort($response, fn($a, $b) => strcoll($a['name'], $b['name']));
		}

		$this->sendJson($response);
	}

	/**
	 * Spočítá agregované statistiky za období (medián Chl-a ze všech měření v daném období).
	 */
	private function calculatePeriodAggregateStats(array $pondStats): ?array
	{
		if (empty($pondStats)) {
			return null;
		}

		$medians = [];
		foreach ($pondStats as $stat) {
			if (isset($stat['median']) && is_numeric($stat['median'])) {
				$medians[] = (float)$stat['median'];
			}
		}

		if (empty($medians)) {
			return null;
		}

		sort($medians);
		$count = count($medians);
		$mid = (int)floor($count / 2);
		if ($count % 2 === 0) {
			$periodMedian = ($medians[$mid - 1] + $medians[$mid]) / 2.0;
		} else {
			$periodMedian = $medians[$mid];
		}

		$chlaValue = round($periodMedian, 2);
		$bgColor = $this->getChlaColor($chlaValue);

		$letter = 'F+';
		if ($chlaValue < 30) $letter = 'A';
		elseif ($chlaValue < 60) $letter = 'B';
		elseif ($chlaValue < 90) $letter = 'C';
		elseif ($chlaValue < 120) $letter = 'D';
		elseif ($chlaValue < 200) $letter = 'E';
		elseif ($chlaValue < 350) $letter = 'F';

		$statsCount = count($pondStats);
		$avgCountPercent = 0.0;
		if ($statsCount > 0) {
			$sum = array_sum(array_column($pondStats, 'count_percent'));
			$avgCountPercent = $sum / $statsCount;
		}

		return [
			'median' => $chlaValue,
			'letter' => $letter,
			'color' => $bgColor,
			'textColor' => $this->getChlaTextColor($bgColor),
			'count' => $statsCount,
			'count_percent' => round($avgCountPercent, 1)
		];
	}

	public function handleApiProxy(string $endpoint): void
	{
		// Získáme všechny parametry z původního požadavku (osm_id, date, atd.)
		$queryParams = $this->getHttpRequest()->getQuery();
		unset($queryParams['do']); // Odstraníme parametr pro Nette signál
		unset($queryParams['endpoint']); // Odstraníme i duplicitní endpoint, protože ten se předává jako první argument

		// Dle zadání API je pro některé endpointy povinný parametr 'feature'.
		// Přidáme ho, pokud již není v požadavku.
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
		$this->sendResponse(new Nette\Application\Responses\TextResponse($result['responseBody'] ?: '[]'));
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
			return new \App\Presentation\Components\AnalyticsControl\AnalyticsControl($this->dbRepository, $this->cacheStorage, ['loginEmail' => $this->apiLoginEmail, 'password' => $this->apiPassword, 'baseUrl' => $this->apiBaseUrl, 'geoJsonApiUrl' => $this->geoJsonApiUrl], $this);
		});
	}
}
