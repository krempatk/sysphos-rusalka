<?php

declare(strict_types=1);

namespace App\Presentation\Components\AnalyticsControl;

use Nette;
use Nette\Application\UI\Control;
use Nette\Application\UI\Presenter;
use Dibi;
use Nette\Caching\Cache;
use App\Model\DbRepository;
use App\Presentation\Traits\ApiProxyTrait;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Nette\Application\Responses\FileResponse;

class AnalyticsControl extends Control
{
    use ApiProxyTrait;
	private Cache $cache;
	private ?int $pondId = null;

    public function __construct(
		private DbRepository $dbRepository,
		private Nette\Caching\Storage $cacheStorage,
		array $apiCredentials,
		Presenter $presenter
	) {
		$this->cache = new Cache($cacheStorage, 'analytics_control');
		$this->apiLoginEmail = $apiCredentials['loginEmail'];
		$this->apiPassword = $apiCredentials['password'];
		$this->apiBaseUrl = $apiCredentials['baseUrl'];
		$this->initializeApiProxyTrait($presenter, $this->cacheStorage);
	}

	/**
	 * Nastaví kontext rybníka. Pokud je null, komponenta může zobrazovat globální data.
	 */
	public function setPondId(?int $pondId): void
	{
		$this->pondId = $pondId;
	}

	public function render(): void
	{
        // Načteme dostupné veličiny pro selectbox
		$metrics = [];
		
		// 1. API Veličiny
		// Dočasně skryto pro monitoring, ale logika v handleGetData zůstává pro budoucí použití
		$metrics['api_chla'] = 'Eutrofizace (Chl-a) [Satelitní data]';

		$cacheKey = 'db_units_' . ($this->pondId ?? 'global');
		$dbUnits = $this->cache->load($cacheKey, function () {
			return $this->dbRepository->findDistinctMeasurementUnits($this->pondId);
		}, [Cache::EXPIRE => '1 hour']);

		// 2. DB Veličiny (Monitoring)
		foreach ($dbUnits as $id => $name) {
			$metrics["db_$id"] = "$name [Monitoring]";
		}

		// Načtení seznamu rybníků pro filtr (pokud není nastaven napevno)
		$ponds = [];
		if ($this->pondId === null) {
			$identity = $this->getPresenter()->getUser()->getIdentity();
			$userRoleIds = json_decode($identity->getData()['roles'] ?? '[]', true);
			$subjectId = $identity->getData()['subject_id'] ?? null;

			$cacheKey = 'all_active_ponds_' . md5(json_encode($userRoleIds) . $subjectId);
			$ponds = $this->cache->load($cacheKey, function () use ($userRoleIds, $subjectId) {
				return $this->dbRepository->findAllActivePondsForSelect($userRoleIds, $subjectId);
			}, [Cache::EXPIRE => '1 hour']);
		}

		$this->template->ponds = $ponds;
		$this->template->currentPondId = $this->pondId;

		// Načtení bodů pro aktuální rybník (pokud je nastaven)
		$points = [];
		if ($this->pondId) {
			$cacheKey = 'points_by_pond_' . $this->pondId;
			$points = $this->cache->load($cacheKey, function () {
				return $this->dbRepository->findMeasurementPointsByPondId($this->pondId);
			}, [Cache::EXPIRE => '1 hour']);
		} else {
			// Globální pohled - načteme všechny body
			$cacheKey = 'all_measurement_points_with_pond_names';
			$pointsData = $this->cache->load($cacheKey, function () {
				return $this->dbRepository->findAllMeasurementPointsWithPondNames();
			}, [Cache::EXPIRE => '1 hour']);
			foreach ($pointsData as $p) {
				// Tato logika pro formátování labelu zůstává v komponentě, protože je prezentační.
				$label = $p->name;
				if (!empty($p->source)) {
					$label .= ' (' . $p->source . ')';
				}
				if (!empty($p->pond_name)) {
					$label = $p->pond_name . ': ' . $label;
				}
				$points[$p->id] = $label;
			}
		}
		$this->template->points = $points;

		// Mapování rybníků na jejich body
		$pondPointsMap = [];
		if ($this->pondId) {
			$pondPointsMap[(string)$this->pondId] = array_map('strval', array_keys($points));
		} elseif (isset($pointsData)) {
			foreach ($pointsData as $p) {
				if (!empty($p->pond_id)) {
					$pondPointsMap[(string)$p->pond_id][] = (string)$p->id;
				}
			}
		}
		$this->template->pondPointsMap = $pondPointsMap;

		$cacheKey = 'point_metrics_map_' . ($this->pondId ?? 'global');
		$pointMetricsMap = $this->cache->load($cacheKey, function () {
			return $this->dbRepository->findPointMetricsMap();
		}, [Cache::EXPIRE => '1 hour']);
		$this->template->pointMetricsMap = $pointMetricsMap;

		$cacheKey = 'measurement_date_ranges_' . ($this->pondId ?? 'global');
		$measurementDateRanges = $this->cache->load($cacheKey, function () {
			return $this->dbRepository->findMeasurementDateRanges();
		}, [Cache::EXPIRE => '1 hour']);
		$this->template->measurementDateRanges = $measurementDateRanges;

		$this->template->metrics = $metrics;
		$this->template->render(__DIR__ . '/AnalyticsControl.latte');
	}

	public function handleGetPoints(string $pondIds): void
	{
		$ids = [];
		if ($pondIds !== '') {
			$ids = array_filter(explode(',', $pondIds), 'is_numeric');
		}

		if (empty($ids)) {
			$this->presenter->sendJson([]);
			return;
		}

		// Načteme pouze ID bodů pro vybrané rybníky pro automatický výběr
		$pointIds = $this->dbRepository->findMeasurementPointIdsByPondIds($ids);

		$this->presenter->sendJson(array_values($pointIds));
	}

	/**
	 * AJAX signál pro načtení dat do grafu.
	 * Volá se z JavaScriptu uvnitř komponenty.
	 */
	public function handleGetData(string $metrics, string $range, string $chartTypes, string $pondIds = '', string $pointIds = '', ?string $dateFrom = null, ?string $dateTo = null, ?string $pondNames = null): void
	{
		$datasets = [];
		$requestedMetrics = array_filter(explode(',', $metrics));

		$decodedNames = [];
		if ($pondNames) {
			try {
				$decodedNames = Nette\Utils\Json::decode($pondNames, Nette\Utils\Json::FORCE_ARRAY);
			} catch (\Exception $e) {
				// Ignorujeme případnou chybu při dekódování JSONu
			}
		}
		$colors = [
			'#0d6efd', // 1. Sytá modrá
			'#f97316', // 2. Výrazná oranžová (maximální kontrast k modré)
			'#16a34a', // 3. Lesní zelená
			'#dc2626', // 4. Výrazná červená
			'#7c3aed', // 5. Fialová
			'#0891b2', // 6. Petrolejová / azurová (Teal)
			'#db2777', // 7. Sytě růžová (Magenta)
			'#b45309', // 8. Jantarově hnědá
			'#475569', // 9. Břidlicově šedá
			'#65a30d', // 10. Trávově zelená
		];

		// Určení časového rozsahu
		$dateStart = new \DateTime();
		$dateEnd = new \DateTime();
		
		if ($dateFrom && $dateTo) {
			try {
				$dateStart = new \DateTime($dateFrom);
				$dateEnd = new \DateTime($dateTo);
				$dateEnd->setTime(23, 59, 59); // Zahrneme celý koncový den
			} catch (\Exception $e) {
				// V případě chyby parsování data použijeme fallback na range
			}
		}

		if (!$dateFrom || !$dateTo) {
			$dateRanges = $this->dbRepository->findMeasurementDateRanges();
			$globalMax = $dateRanges['global']['max'] ?? null;
			$globalMin = $dateRanges['global']['min'] ?? null;

			$currentYear = (int)$dateEnd->format('Y');
			switch ($range) {
				case 'LAST_12_MONTHS':
					if ($globalMax) {
						$dateEnd = new \DateTime($globalMax);
						$dateEnd->setTime(23, 59, 59);
						$dateStart = (clone $dateEnd)->modify('-1 year')->setTime(0, 0, 0);
					} else {
						$dateStart = (clone $dateEnd)->modify('-1 year')->setTime(0, 0, 0);
					}
					break;
				case 'ALL_TIME':
					if ($globalMin && $globalMax) {
						$dateStart = new \DateTime($globalMin);
						$dateStart->setTime(0, 0, 0);
						$dateEnd = new \DateTime($globalMax);
						$dateEnd->setTime(23, 59, 59);
					} else {
						$dateStart->setDate(2000, 1, 1)->setTime(0, 0, 0);
					}
					break;
				case 'THIS_YEAR':
					$dateStart->setDate($currentYear, 1, 1)->setTime(0, 0, 0);
					$dateEnd->setDate($currentYear, 12, 31)->setTime(23, 59, 59);
					break;
				case 'LAST_YEAR':
					$dateStart->setDate($currentYear - 1, 1, 1)->setTime(0, 0, 0);
					$dateEnd->setDate($currentYear - 1, 12, 31)->setTime(23, 59, 59);
					break;
				case 'YEAR_BEFORE_LAST':
					$dateStart->setDate($currentYear - 2, 1, 1)->setTime(0, 0, 0);
					$dateEnd->setDate($currentYear - 2, 12, 31)->setTime(23, 59, 59);
					break;
				default:
					if ($globalMax) {
						$dateEnd = new \DateTime($globalMax);
						$dateEnd->setTime(23, 59, 59);
						$dateStart = (clone $dateEnd)->modify('-1 year')->setTime(0, 0, 0);
					} else {
						$dateStart = (clone $dateEnd)->modify('-1 year')->setTime(0, 0, 0);
					}
					break;
			}
		}

		// Zpracování IDček
		// Rozdělíme ID rybníků na DB ID (numerická) a externí OSM ID (s prefixem osm_)
		$pIds = [];
		$externalOsmIds = [];
		if ($this->pondId) {
			$pIds = [$this->pondId];
		} elseif ($pondIds !== '') {
			$allIds = array_filter(explode(',', $pondIds), fn($v) => $v !== '');
			foreach ($allIds as $id) {
				if (str_starts_with($id, 'osm_')) {
					$externalOsmIds[] = substr($id, 4); // odstraníme prefix 'osm_'
				} elseif (is_numeric($id)) {
					$pIds[] = (int)$id;
				}
			}
		}
		$ptIds = $pointIds !== '' ? array_filter(explode(',', $pointIds), 'is_numeric') : [];

		$seriesDataMap = []; // label => [date => value]
		$seriesUnitMap = []; // label => unitName
		$seriesMetricIndexMap = []; // label => index v $requestedMetrics (pro přiřazení typu grafu)
		$seriesMetricKeyMap = []; // label => metricKey
		$unitsMap = []; // Mapa pro určení Y os (jednotka => axisID)
		$colorIndex = 0;

		// Zpracování typů grafů pro jednotlivé veličiny (indexově shodné s $requestedMetrics)
		$chartTypeList = array_filter(explode(',', $chartTypes));
		// Pokud není dostatek typů, doplníme výchozí 'line'
		while (count($chartTypeList) < count($requestedMetrics)) {
			$chartTypeList[] = 'line';
		}

		foreach ($requestedMetrics as $metricIdx => $metric) {
			$metricChartType = $chartTypeList[$metricIdx] ?? 'line';
			if ($metric === 'api_chla') {
			// 1. Data z API (Eutrofizace)
			if (empty($pIds) && empty($externalOsmIds)) continue; // Pokud nejsou vybrány rybníky, eutrofizaci (satelit) vynecháme
			$unit = 'µg/l';

			$osmToName = [];
			$osmIds = [];
			
			// Načteme názvy rybníků pro popisky legendy z DB
			if (!empty($pIds)) {
				$pondsData = $this->dbRepository->findPondsByIds($pIds);
				foreach ($pondsData as $p) {
					if ($p->osm_id) {
						$osmIds[] = $p->osm_id;
						$osmToName[(string)$p->osm_id] = $p->name;
					}
				}
			}
			
			// Přidáme externí OSM ID (vodní plochy, které nejsou v DB)
			foreach ($externalOsmIds as $extOsmId) {
				if (!in_array($extOsmId, $osmIds)) {
					$osmIds[] = $extOsmId;
					
					$clientName = $decodedNames['osm_' . $extOsmId] ?? null;
					if ($clientName) {
						// Odstraníme případný suffix " (OSM)" nebo " (Satelit)"
						$clientName = preg_replace('/\s*\((eutrofie|Satelit)\)$/i', '', $clientName);
					}
					
					$osmToName[$extOsmId] = $clientName ?? $osmToName[$extOsmId] ?? "Rybník $extOsmId";
				}
			}

			if (!empty($osmIds)) {
				$queryParams = [
					'id_list' => implode(',', $osmIds),
					'date_start' => $dateStart->format('Y-m-d'),
					'date_end' => $dateEnd->format('Y-m-d'),
					'feature' => 'ChlA'
				];
				
				$result = $this->callExternalApi('get_stats_batch', $queryParams);
				if ($result['statusCode'] === 200 && $result['responseBody']) {
					$apiData = Nette\Utils\Json::decode($result['responseBody'], Nette\Utils\Json::FORCE_ARRAY);
					

					foreach ($apiData as $pondData) {
						$osmId = (string)$pondData['osm_id'];
						$pondName = $osmToName[$osmId] ?? "Rybník $osmId";
						$label = "$pondName";
						
						$pondSeries = []; // [ISO_datetime_string => value]
						if (isset($pondData['stats'])) {
							foreach ($pondData['stats'] as $stat) {
								$dt = (new \DateTime($stat['date']))->format('Y-m-d 00:00:00'); // Použijeme ISO datetime formát, pro denní data nastavíme čas na 00:00:00
								$pondSeries[$dt] = round((float)($stat['mean'] ?? 0), 2);
							}
						}
						$seriesDataMap[$label] = $pondSeries;
						$seriesUnitMap[$label] = $unit;
						$seriesMetricIndexMap[$label] = $metricIdx;
						$seriesMetricKeyMap[$label] = $metric;
					}

				}
			}

		} elseif (str_starts_with($metric, 'db_')) {
			// 2. Data z DB (Monitoring)
			$unitId = (int)substr($metric, 3);
			$unitName = $this->dbRepository->findMeasurementUnitName($unitId) ?: 'hodnota';

			if (!empty($ptIds)) {
				// A) Jsou vybrány konkrétní body -> zobrazíme každý bod jako samostatnou čáru
				$points = $this->dbRepository->findMeasurementPointsByIds($ptIds);
				
				foreach ($points as $point) {
					$rows = $this->dbRepository->getMeasurementDataForPoint($point->id, $unitId, $dateStart, $dateEnd);
					$data = []; // [ISO_datetime_string => value]
					foreach ($rows as $row) {
						// Použijeme ISO datetime formát pro přesnost
						$dt = $row->measurement_time->format('Y-m-d H:i:s'); // Již ve formátu Y-m-d H:i:s
						$data[$dt] = (float)$row->value;
					}
					$pointDisplayName = !empty($point->source) ? "$point->name ($point->source)" : $point->name;
					$seriesKey = count($requestedMetrics) > 1 ? "$pointDisplayName ($unitName)" : $pointDisplayName;
					$seriesDataMap[$seriesKey] = $data;
					$seriesUnitMap[$seriesKey] = $unitName;
					$seriesMetricIndexMap[$seriesKey] = $metricIdx;
					$seriesMetricKeyMap[$seriesKey] = $metric;
				}

			} elseif (!empty($pIds)) {
				// B) Jsou vybrány rybníky (ale ne body) -> zobrazíme průměry za rybníky
				$ponds = $this->dbRepository->findPondsByIds($pIds);
				
				foreach ($ponds as $pond) {
					$rows = $this->dbRepository->getMeasurementDataForPond($pond->id, $unitId, $dateStart, $dateEnd);
					
					// Agregace po dnech
					$dailyStats = [];
					foreach ($rows as $row) {
						$dt = $row->measurement_time->format('Y-m-d');
						if (!isset($dailyStats[$dt])) { $dailyStats[$dt] = ['sum' => 0.0, 'count' => 0]; }
						$dailyStats[$dt]['sum'] += $row->value;
						$dailyStats[$dt]['count']++;
					}

					$data = [];
					foreach ($dailyStats as $dt => $stat) {
						$val = round($stat['sum'] / $stat['count'], 2); // $dt je 'Y-m-d' z předchozího cyklu
						$data[$dt . ' 00:00:00'] = $val; // Přidáme čas pro konzistenci
					}
					$seriesKey = count($requestedMetrics) > 1 ? "$pond->name ($unitName)" : $pond->name;
					$seriesDataMap[$seriesKey] = $data;
					$seriesUnitMap[$seriesKey] = $unitName;
					$seriesMetricIndexMap[$seriesKey] = $metricIdx;
					$seriesMetricKeyMap[$seriesKey] = $metric;
				}
			}	
		}
		}

		// Vytvoření finálních datasetů pro Chart.js
		foreach ($seriesDataMap as $seriesLabel => $seriesData) {
			$unitName = $seriesUnitMap[$seriesLabel];
			$datasetValues = [];
			// Seřadíme data podle data (ISO formátu), aby se Chart.js správně vykreslil
			ksort($seriesData);
			foreach ($seriesData as $dateString => $value) {
				$datasetValues[] = ['x' => $dateString, 'y' => $value];
			}

			if (!isset($unitsMap[$unitName])) $unitsMap[$unitName] = 'y' . (count($unitsMap) + 1);

			$c = $colors[$colorIndex % count($colors)];
			
			// Zjistíme typ grafu pro tuto sérii podle indexu veličiny
			$seriesMetricIdx = $seriesMetricIndexMap[$seriesLabel] ?? 0;
			$seriesChartType = $chartTypeList[$seriesMetricIdx] ?? 'line';
			$seriesMetricKey = $seriesMetricKeyMap[$seriesLabel] ?? '';
			
			// Základní konfigurace datasetu
			$datasetConfig = [
				'label' => str_contains($seriesLabel, $unitName) ? $seriesLabel : $seriesLabel . " [$unitName]",
				'data' => $datasetValues,
				'borderColor' => $c,
				'backgroundColor' => $c . '33',
				'yAxisID' => $unitsMap[$unitName],
				'borderWidth' => 2,
				'pointRadius' => 3,
				'pointHoverRadius' => 5,
				'spanGaps' => true,
				'type' => $seriesChartType, // Přidáme typ grafu pro tento dataset
				'isChla' => ($seriesMetricKey === 'api_chla'),
				'metricType' => $seriesMetricKey,
			];
			
			// Pro čárový graf přidáme propriety specifické pro line
			if ($seriesChartType === 'line') {
				$datasetConfig['tension'] = 0.3;
				$datasetConfig['fill'] = false;
			}
			
			// Pro sloupcový graf přidáme propriety specifické pro bar
			if ($seriesChartType === 'bar') {
				$datasetConfig['tension'] = 0;
				$datasetConfig['fill'] = false;
			}
			
			$datasets[] = $datasetConfig;
			$colorIndex++;
		}

		// Zjištění veličin, pro které ve vybraném období nebyla nalezena žádná data
		$emptyMetrics = [];
		foreach ($requestedMetrics as $metric) {
			$hasDataForMetric = false;
			foreach ($seriesMetricKeyMap as $sKey => $mKey) {
				if ($mKey === $metric && !empty($seriesDataMap[$sKey])) {
					$hasDataForMetric = true;
					break;
				}
			}
			if (!$hasDataForMetric) {
				if ($metric === 'api_chla') {
					$emptyMetrics[] = 'Eutrofizace (Chl-a)';
				} elseif (str_starts_with($metric, 'db_')) {
					$uId = (int)substr($metric, 3);
					$uName = $this->dbRepository->findMeasurementUnitName($uId);
					$emptyMetrics[] = $uName ?: "Veličina $uId";
				}
			}
		}

		// Sestavení dat pro Chart.js
		$data = [
			'datasets' => $datasets,
			'yAxes' => $unitsMap, // Předáme informaci o osách
			'emptyMetrics' => $emptyMetrics,
		];

		$this->presenter->sendJson($data);
	}

	public function handleExportExcel(
		string $metrics,
		string $range,
		string $pondIds = '',
		string $pointIds = '',
		?string $dateFrom = null,
		?string $dateTo = null,
		string $scope = 'selected',
		string $layout = 'flat',
		string $metricsScope = 'selected',
		?string $downloadToken = null
	): void {
		// 1. Oprávnění uživatele
		if (!$this->getPresenter()->getUser()->isAllowed('Analytics', 'export')) {
			$this->getPresenter()->error('K této akci nemáte oprávnění.', \Nette\Http\IResponse::S403_FORBIDDEN);
		}

		$identity = $this->getPresenter()->getUser()->getIdentity();
		$userRoleIds = json_decode($identity->getData()['roles'] ?? '[]', true);
		$subjectId = $identity->getData()['subject_id'] ?? null;

		// 2. Časový rozsah
		$dateStart = new \DateTime();
		$dateEnd = new \DateTime();
		
		if ($dateFrom && $dateTo) {
			try {
				$dateStart = new \DateTime($dateFrom);
				$dateEnd = new \DateTime($dateTo);
				$dateEnd->setTime(23, 59, 59);
			} catch (\Exception $e) {
			}
		}

		if (!$dateFrom || !$dateTo) {
			$dateRanges = $this->dbRepository->findMeasurementDateRanges();
			$globalMax = $dateRanges['global']['max'] ?? null;
			$globalMin = $dateRanges['global']['min'] ?? null;

			$currentYear = (int)$dateEnd->format('Y');
			switch ($range) {
				case 'LAST_12_MONTHS':
					if ($globalMax) {
						$dateEnd = new \DateTime($globalMax);
						$dateEnd->setTime(23, 59, 59);
						$dateStart = (clone $dateEnd)->modify('-1 year')->setTime(0, 0, 0);
					} else {
						$dateStart = (clone $dateEnd)->modify('-1 year')->setTime(0, 0, 0);
					}
					break;
				case 'ALL_TIME':
					if ($globalMin && $globalMax) {
						$dateStart = new \DateTime($globalMin);
						$dateStart->setTime(0, 0, 0);
						$dateEnd = new \DateTime($globalMax);
						$dateEnd->setTime(23, 59, 59);
					} else {
						$dateStart->setDate(2000, 1, 1)->setTime(0, 0, 0);
					}
					break;
				case 'THIS_YEAR':
					$dateStart->setDate($currentYear, 1, 1)->setTime(0, 0, 0);
					$dateEnd->setDate($currentYear, 12, 31)->setTime(23, 59, 59);
					break;
				case 'LAST_YEAR':
					$dateStart->setDate($currentYear - 1, 1, 1)->setTime(0, 0, 0);
					$dateEnd->setDate($currentYear - 1, 12, 31)->setTime(23, 59, 59);
					break;
				case 'YEAR_BEFORE_LAST':
					$dateStart->setDate($currentYear - 2, 1, 1)->setTime(0, 0, 0);
					$dateEnd->setDate($currentYear - 2, 12, 31)->setTime(23, 59, 59);
					break;
				default:
					if ($globalMax) {
						$dateEnd = new \DateTime($globalMax);
						$dateEnd->setTime(23, 59, 59);
						$dateStart = (clone $dateEnd)->modify('-1 year')->setTime(0, 0, 0);
					} else {
						$dateStart = (clone $dateEnd)->modify('-1 year')->setTime(0, 0, 0);
					}
					break;
			}
		}

		// 3. Určení rybníků
		$pIds = [];
		$externalOsmIds = [];
		$allActivePonds = $this->dbRepository->findAllActivePondsForSelect($userRoleIds, $subjectId);

		if ($scope === 'all') {
			$pIds = array_keys($allActivePonds);
		} else {
			if ($this->pondId) {
				$pIds = [$this->pondId];
			} elseif ($pondIds !== '') {
				$allIds = array_filter(explode(',', $pondIds), fn($v) => $v !== '');
				foreach ($allIds as $id) {
					if (str_starts_with($id, 'osm_')) {
						$externalOsmIds[] = substr($id, 4);
					} elseif (is_numeric($id)) {
						$pIds[] = (int)$id;
					}
				}
			}
		}

		// Filtrujeme pIds tak, aby uživatel mohl stahovat jen ty, ke kterým má přístup
		$pIds = array_intersect($pIds, array_keys($allActivePonds));

		$ptIds = ($scope === 'selected' && $pointIds !== '') ? array_filter(explode(',', $pointIds), 'is_numeric') : [];

		// 4. Parsování veličin
		$dbUnitIds = [];
		$hasApiChla = false;

		if ($metricsScope === 'all') {
			// Načteme všechny veličiny z DB
			$allUnits = $this->dbRepository->findDistinctMeasurementUnits(null);
			$dbUnitIds = array_keys($allUnits);
			$hasApiChla = true;
		} else {
			$requestedMetrics = array_filter(explode(',', $metrics));
			foreach ($requestedMetrics as $metric) {
				if ($metric === 'api_chla') {
					$hasApiChla = true;
				} elseif (str_starts_with($metric, 'db_')) {
					$dbUnitIds[] = (int)substr($metric, 3);
				}
			}
		}

		// 5. Načtení dat z DB
		$dbData = [];
		if (!empty($pIds) && !empty($dbUnitIds)) {
			$dbData = $this->dbRepository->getMeasurementDataForExport($pIds, $ptIds, $dbUnitIds, $dateStart, $dateEnd);
		}

		// 6. Načtení dat z API (Satelit)
		$apiData = [];
		$osmIds = [];
		$pondsData = [];
		if (!empty($pIds)) {
			$pondsData = $this->dbRepository->findPondsByIds($pIds);
			foreach ($pondsData as $p) {
				if ($p->osm_id) {
					$osmIds[] = (string)$p->osm_id;
				}
			}
		}

		// Přidáme externí OSM ID, pokud nejsme v režimu "všechny rybníky"
		if ($scope === 'selected') {
			foreach ($externalOsmIds as $extOsmId) {
				if (!in_array($extOsmId, $osmIds)) {
					$osmIds[] = $extOsmId;
				}
			}
		}

		if ($hasApiChla && !empty($osmIds)) {
			$queryParams = [
				'id_list' => implode(',', $osmIds),
				'date_start' => $dateStart->format('Y-m-d'),
				'date_end' => $dateEnd->format('Y-m-d'),
				'feature' => 'ChlA'
			];

			$result = $this->callExternalApi('get_stats_batch', $queryParams);
			if ($result['statusCode'] === 200 && $result['responseBody']) {
				try {
					$apiData = Nette\Utils\Json::decode($result['responseBody'], Nette\Utils\Json::FORCE_ARRAY);
				} catch (\Exception $e) {
				}
			}
		}

		// Mapování rybníků a OSM ID na názvy
		$pondNamesMap = $allActivePonds; // dbId => name
		foreach ($pondsData as $p) {
			if ($p->osm_id) {
				$pondNamesMap['osm_' . $p->osm_id] = $p->name;
			}
		}

		// Sloučení a příprava všech řádků pro export
		$exportRows = [];

		// Přidáme řádky z DB
		foreach ($dbData as $row) {
			$metricName = $row->unit_name;
			$unit = '';
			if (preg_match('/^(.*)\s+\[(.*?)\]$/u', $row->unit_name, $matches)) {
				$metricName = trim($matches[1]);
				$unit = trim($matches[2]);
			}

			$pointDisplayName = $row->point_name;
			if (!empty($row->point_source)) {
				$pointDisplayName .= ' (' . $row->point_source . ')';
			}

			$exportRows[] = [
				'pond_id' => $row->pond_id,
				'pond_name' => $row->pond_name,
				'point_name' => $pointDisplayName,
				'metric' => $metricName,
				'time' => $row->measurement_time->format('Y-m-d H:i:s'),
				'value' => $row->value !== null ? (float)$row->value : null,
				'unit' => $unit
			];
		}

		// Přidáme řádky z API
		if (!empty($apiData)) {
			foreach ($apiData as $pondApi) {
				$osmId = (string)$pondApi['osm_id'];
				$pondName = $pondNamesMap['osm_' . $osmId] ?? 'Rybník ' . $osmId;
				
				if (isset($pondApi['stats'])) {
					foreach ($pondApi['stats'] as $stat) {
						$exportRows[] = [
							'pond_id' => 'osm_' . $osmId,
							'pond_name' => $pondName,
							'point_name' => 'Satelitní data',
							'metric' => 'Eutrofizace (Chl-a)',
							'time' => (new \DateTime($stat['date']))->format('Y-m-d 00:00:00'),
							'value' => $stat['mean'] !== null ? round((float)$stat['mean'], 2) : null,
							'unit' => 'µg/l'
						];
					}
				}
			}
		}

		// Seřadíme data
		usort($exportRows, function ($a, $b) {
			$cmpPond = strcmp($a['pond_name'], $b['pond_name']);
			if ($cmpPond !== 0) return $cmpPond;
			$cmpPoint = strcmp($a['point_name'], $b['point_name']);
			if ($cmpPoint !== 0) return $cmpPoint;
			return strcmp($a['time'], $b['time']);
		});

		// Generování XLSX přes PhpSpreadsheet
		$spreadsheet = new Spreadsheet();
		$spreadsheet->removeSheetByIndex(0); // Odstraníme výchozí prázdný list

		if ($layout === 'flat') {
			$sheet = $spreadsheet->createSheet();
			$sheet->setTitle('Analytická data');

			// Hlavička
			$headers = ['Rybník', 'Měřicí profil / Zdroj', 'Veličina', 'Datum a čas', 'Hodnota', 'Jednotka'];
			$sheet->fromArray($headers, null, 'A1');

			// Styl hlavičky
			$sheet->getStyle('A1:F1')->getFont()->setBold(true);
			$sheet->getStyle('A1:F1')->getFill()
				->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
				->getStartColor()->setARGB('FFE0E0E0');

			$rowIndex = 2;
			foreach ($exportRows as $row) {
				$sheet->setCellValue('A' . $rowIndex, $row['pond_name']);
				$sheet->setCellValue('B' . $rowIndex, $row['point_name']);
				$sheet->setCellValue('C' . $rowIndex, $row['metric']);
				$sheet->setCellValue('D' . $rowIndex, $row['time']);
				$sheet->setCellValue('E' . $rowIndex, $row['value']);
				$sheet->setCellValue('F' . $rowIndex, $row['unit']);
				$rowIndex++;
			}

			// Automatická šířka sloupců
			foreach (range('A', 'F') as $col) {
				$sheet->getColumnDimension($col)->setAutoSize(true);
			}

		} else {
			// Vícelistový sešit
			// 1. List - Přehled
			$summarySheet = $spreadsheet->createSheet();
			$summarySheet->setTitle('Přehled');
			
			$summarySheet->setCellValue('A1', 'Export analytických dat');
			$summarySheet->getStyle('A1')->getFont()->setSize(16)->setBold(true);
			
			$summarySheet->setCellValue('A3', 'Datum generování:');
			$summarySheet->setCellValue('B3', (new \DateTime())->format('d.m.Y H:i:s'));
			$summarySheet->setCellValue('A4', 'Časové období:');
			$summarySheet->setCellValue('B4', $dateStart->format('d.m.Y') . ' - ' . $dateEnd->format('d.m.Y'));
			$summarySheet->setCellValue('A5', 'Rozsah exportu:');
			$summarySheet->setCellValue('B5', $scope === 'all' ? 'Všechny rybníky' : 'Vybrané rybníky');
			
			$summarySheet->getColumnDimension('A')->setAutoSize(true);
			$summarySheet->getColumnDimension('B')->setAutoSize(true);

			// Rozdělíme řádky podle rybníků
			$pondRows = [];
			foreach ($exportRows as $row) {
				$pondRows[$row['pond_name']][] = $row;
			}

			$sheetTitles = ['přehled']; // pro hlídání unikátnosti názvů listů

			foreach ($pondRows as $pondName => $rows) {
				// Ošetření názvu listu (max 30 znaků, nepovolené znaky pryč)
				$sheetTitle = preg_replace('/[\\\\\/\?\*\:\[\]]/', '', $pondName);
				$sheetTitle = mb_substr($sheetTitle, 0, 30);
				if ($sheetTitle === '') {
					$sheetTitle = 'Rybník';
				}

				// Unikátnost názvu listu
				$title = $sheetTitle;
				$counter = 1;
				while (in_array(strtolower($title), $sheetTitles)) {
					$suffix = " ($counter)";
					$title = mb_substr($sheetTitle, 0, 30 - strlen($suffix)) . $suffix;
					$counter++;
				}
				$sheetTitles[] = strtolower($title);

				$sheet = $spreadsheet->createSheet();
				$sheet->setTitle($title);

				// Hlavička
				$headers = ['Datum a čas', 'Měřicí profil / Zdroj', 'Veličina', 'Hodnota', 'Jednotka'];
				$sheet->fromArray($headers, null, 'A1');
				$sheet->getStyle('A1:E1')->getFont()->setBold(true);
				$sheet->getStyle('A1:E1')->getFill()
					->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
					->getStartColor()->setARGB('FFE0E0E0');

				$rowIndex = 2;
				foreach ($rows as $row) {
					$sheet->setCellValue('A' . $rowIndex, $row['time']);
					$sheet->setCellValue('B' . $rowIndex, $row['point_name']);
					$sheet->setCellValue('C' . $rowIndex, $row['metric']);
					$sheet->setCellValue('D' . $rowIndex, $row['value']);
					$sheet->setCellValue('E' . $rowIndex, $row['unit']);
					$rowIndex++;
				}

				// Automatická šířka sloupců
				foreach (range('A', 'E') as $col) {
					$sheet->getColumnDimension($col)->setAutoSize(true);
				}
			}
		}

		$writer = new Xlsx($spreadsheet);
		$tempFile = tempnam(sys_get_temp_dir(), 'analytics_export');
		if ($tempFile === false) {
			$this->presenter->error('Nepodařilo se vytvořit dočasný soubor.', \Nette\Http\IResponse::S500_INTERNAL_SERVER_ERROR);
		}
		
		$writer->save($tempFile);
		
		$filename = 'export_analytika_' . date('Ymd_His') . '.xlsx';
		
		// Nastavení stahovací cookie pro JavaScript (httpOnly = false, aby ji mohl JS přečíst)
		if ($downloadToken) {
			$this->presenter->getHttpResponse()->setCookie($downloadToken, '1', 0, '/', null, null, false, null);
		}
		
		$this->presenter->sendResponse(new \Nette\Application\Responses\CallbackResponse(function (\Nette\Http\IRequest $httpRequest, \Nette\Http\IResponse $httpResponse) use ($tempFile, $filename) {
			$httpResponse->setHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
			$httpResponse->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"; filename*=utf-8\'\'' . rawurlencode($filename));
			readfile($tempFile);
			@unlink($tempFile);
		}));
	}
}
