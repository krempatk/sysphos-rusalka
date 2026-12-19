<?php

declare(strict_types=1);

namespace App\Presentation\Balance;

use Nette;
use Dibi;
use Dibi\Fluent;
use Nette\Application\UI\Form;
use Nette\Utils\Paginator;
use App\Presentation\Base\SecuredPresenter;
use App\Model\DbRepository;
use App\Model\BalanceIndicatorService;
use App\Presentation\Traits\UserSettingsTrait;
use App\Presentation\Traits\ListPresenterTrait;
use App\Presentation\Components\ImportControl;

final class BalancePresenter extends SecuredPresenter
{
	use UserSettingsTrait;
	use ListPresenterTrait;

	// Properties for BalancePresenter specific logic
	private array $selectableColumnsStructure = []; // Hierarchical structure for column selection dropdown
	private ?\Dibi\Row $pond = null;

	// --- ListPresenterTrait properties ---
	protected ?Paginator $paginator = null;
	private array $allColumns = [];
	private array $visibleColumns = [];
	private array $filterConfig = [];
	private array $effectiveVisibleItemColumns = []; // Flat list of item columns actually displayed

	#[Nette\Application\Attributes\Persistent]
	public int $page = 1;
	#[Nette\Application\Attributes\Persistent]
	public int $itemsPerPage = 15;
	#[Nette\Application\Attributes\Persistent]
	public string $sortBy = 'pond_name'; // Default sort
	#[Nette\Application\Attributes\Persistent]
	public string $sortDir = 'ASC';
	#[Nette\Application\Attributes\Persistent]
	public array $filter = []; // Filter for pond_name
	// --- End of ListPresenterTrait properties ---


	#[Nette\Application\Attributes\Persistent]
	public ?int $pondId = null;

	#[Nette\Application\Attributes\Persistent]
	public int $year;

	public function __construct(
		private DbRepository $dbRepository,
		private BalanceIndicatorService $indicatorService,
	) {
		// Default year is set in actionDefault
		$this->year = (int)date('Y') - 1;
	}

	/**
	 * Repository Layer: Načtení struktury bilancí z číselníků
	 */
	private function getBalanceStructure(): array
	{
		// 1. Načteme Moduly (Vstup, Výstup, Doplňkové)
		$modules = $this->dbRepository->findCatalogsByType('balance_module');

		$structure = [];
		foreach ($modules as $module) {
			// 2. Pro každý modul načteme Skupiny (Přikrmování, Hnojení...)
			$groups = $this->dbRepository->findCatalogsByType('balance_group', $module->id);

			$moduleData = [
				'info' => $module,
				'groups' => []
			];

			foreach ($groups as $group) {
				// 3. Pro každou skupinu načteme Položky (Druh, Hmotnost, Pcelk...)
				$items = $this->dbRepository->findCatalogsByType('balance_item', $group->id);

				$moduleData['groups'][$group->id] = [
					'info' => $group,
					'items' => $items
				];
			}
			$structure[$module->id] = $moduleData;
		}

		return $structure;
	}

	/**
	 * Helper pro načtení možností pro selectboxy (balance_value)
	 */
	private function getSelectOptions(int $itemId): array
	{
		return $this->dbRepository->findCatalogPairs($itemId);
	}

	private function getFlatItemColumnsMetadata(): array
	{
		$metadata = ['pond_name' => 'Rybník'];
		$groups = $this->dbRepository->findBalanceGroupsAndItems();

		foreach ($groups as $item) {
			$columnKey = 'g' . $item->group_id . '_i' . $item->item_id;
			$metadata[$columnKey] = $item->group_name . ' > ' . $item->item_name;
		}

		return $metadata;
	}

	private function expandSelectedGroupsToItems(array $selectedGroups): array
	{
		$expandedItems = [];
		$structure = $this->getBalanceStructure(); // Get full structure to expand groups

		if (in_array('pond_name', $selectedGroups)) {
			$expandedItems['pond_name'] = 'Rybník';
		}

		// Iterate structure to ensure correct order of columns (Module -> Group -> Item)
		foreach ($structure as $moduleId => $moduleData) {
			foreach ($moduleData['groups'] as $groupId => $groupData) {
				if (in_array('group_' . $groupId, $selectedGroups)) {
					foreach ($groupData['items'] as $item) {
						$itemColumnKey = 'g' . $groupId . '_i' . $item->id;
						$expandedItems[$itemColumnKey] = $moduleData['groups'][$groupId]['info']->name . ' > ' . $item->name;
					}
				}
			}
		}
		return $expandedItems;
	}

	private function getHierarchicalSelectableColumns(): array
	{
		$structure = ['pond_name' => 'Rybník', 'modules' => []];
		$data = $this->dbRepository->findBalanceModulesAndGroups();

		foreach ($data as $row) {
			if ($row->catalog_type === 'balance_module') {
				$moduleKey = 'module_' . $row->id;
				$structure['modules'][$moduleKey] = [
					'info' => $row,
					'groups' => []
				];
			} elseif ($row->catalog_type === 'balance_group') {
				$moduleKey = 'module_' . $row->parent_id;
				if (isset($structure['modules'][$moduleKey])) {
					$groupKey = 'group_' . $row->id;
					$structure['modules'][$moduleKey]['groups'][$groupKey] = [
						'info' => $row,
						'items' => []
					];
				}
			}
		}
		bdump($structure);
		return $structure;
	}

	private function findGroupInStructure(array $modules, string $groupKey): bool
	{
		foreach ($modules as $module) {
			if (isset($module['groups'][$groupKey])) {
				return true;
			}
		}
		return false;
	}

	private function initializeFilterConfig(): void
	{
		$user = $this->getUser();
		$userRoleIds = json_decode($user->getIdentity()->getData()['roles'] ?? '[]', true);
		$subjectId = $user->getIdentity()->getData()['subject_id'] ?? null;
		$ponds = $this->dbRepository->findPondsWithBalanceDataForPairs($userRoleIds, $subjectId);

		$this->filterConfig['pond_name'] = [
			'type' => 'select',
			'label' => 'Rybník',
			'db_operator' => '=',
			'db_format' => '%d',
			'db_column' => 'pond_id',
			'items' => $ponds
		];
		$this->filterConfig['economic_entity'] = [
			'type' => 'select',
			'label' => 'Hospodařící subjekt',
			'db_operator' => '=',
			'db_format' => '%d',
			'db_column' => 'economic_entity',
			'items' => $this->dbRepository->findActiveCatalogPairsByType('economic_entity', 'ubli_ponds', 'economic_entity'),
		];
		$this->filterConfig['center'] = [
			'type' => 'select',
			'label' => 'Středisko',
			'db_operator' => '=',
			'db_format' => '%d',
			'db_column' => 'center',
			'items' => $this->dbRepository->findActiveCatalogPairsByType('center', 'ubli_ponds', 'center'),
		];
		$this->filterConfig['bastion'] = [
			'type' => 'select',
			'label' => 'Bašta',
			'db_operator' => '=',
			'db_format' => '%d',
			'db_column' => 'bastion',
			'items' => $this->dbRepository->findActiveCatalogPairsByType('bastion', 'ubli_ponds', 'bastion'),
		];
		
		// Add filters for all possible balance item columns
		// We need to get all items from the structure to create filters for them
		$structure = $this->getBalanceStructure(); // This gives us modules -> groups -> items
		foreach ($structure as $moduleId => $moduleData) {
			foreach ($moduleData['groups'] as $groupId => $groupData) {
				foreach ($groupData['items'] as $item) {
					$columnName = 'g' . $groupId . '_i' . $item->id;
					$label = $groupData['info']->name . ' > ' . $item->name;

					if ($item->data_type === 'select') {
						$options = $this->getSelectOptions($item->id);
						$this->filterConfig[$columnName] = [
							'type' => 'select',
							'label' => $label,
							'db_operator' => '=',
							'db_format' => '%s',
							'items' => $options,
						];
					} elseif ($item->data_type === 'text') {
						$this->filterConfig[$columnName] = [
							'type' => 'text',
							'label' => $label,
							'db_operator' => 'LIKE',
							'db_format' => '%%%s%%',
						];
					} else {
						$this->filterConfig[$columnName] = [
							'type' => 'number',
							'label' => $label,
							'db_operator' => '>=',
							'db_format' => '%f',
						];
					}
				}
			}
		}
	}

	public function actionDefault(): void
	{
		if (!$this->getUser()->isAllowed('Balance', 'default')) {
			$this->error('Nemáte oprávnění pro zobrazení bilancí.', Nette\Http\IResponse::S403_FORBIDDEN);
		}

		$settings = $this->getUserSettings();
		if (!isset($settings['balanceList']) || !is_array($settings['balanceList'])) {
			$settings['balanceList'] = [];
		}
		$settingsChanged = false;

		// Handle filter parameter and persistence
		// We use $this->getRequest()->getParameter('filter') because $this->getParameter('filter')
		// always returns default value [] for persistent array property.
		$requestFilter = $this->getRequest()?->getParameter('filter');
		if ($requestFilter !== null) {
			$rawFilter = (array)$requestFilter;
			$cleanFilter = [];
			foreach ($rawFilter as $k => $v) {
				if ($k === 'year') {
					continue;
				}
				if (is_array($v)) {
					$v = array_values(array_filter($v, fn($item) => $item !== '' && $item !== null));
					if (!empty($v)) {
						$cleanFilter[$k] = $v;
					}
				} elseif ($v !== '' && $v !== null) {
					$cleanFilter[$k] = $v;
				}
			}
			$this->filter = $cleanFilter;
			$settings['balanceList']['filter'] = $cleanFilter;
			$settingsChanged = true;
		} else {
			$storedFilter = $settings['balanceList']['filter'] ?? null;
			if (!empty($storedFilter) && is_array($storedFilter)) {
				$this->filter = $storedFilter;
			} else {
				$this->filter = [];
			}
		}

		$this->allColumns = $this->getFlatItemColumnsMetadata();
		$this->selectableColumnsStructure = $this->getHierarchicalSelectableColumns();
		$this->initializeFilterConfig();

		// Load selected groups from user setting		
		$userSelectedGroups = $settings['balanceList']['selectedGroups'] ?? null;
		if ($userSelectedGroups) {
			$this->visibleColumns = array_filter(
				$userSelectedGroups,
				fn($key) => $key === 'pond_name' || (isset($this->selectableColumnsStructure['modules']) && $this->findGroupInStructure($this->selectableColumnsStructure['modules'], $key))
			);
		} else { // Default visible columns
			$this->visibleColumns = ['pond_name'];
			// Select first few groups by default if none are saved
			if (!empty($this->selectableColumnsStructure['modules'])) {
				$firstModule = reset($this->selectableColumnsStructure['modules']);
				if (!empty($firstModule['groups'])) {
					$this->visibleColumns[] = array_key_first($firstModule['groups']);
				}
			}
		}

		$this->effectiveVisibleItemColumns = $this->expandSelectedGroupsToItems($this->visibleColumns);

		// Load items per page from user settings
		$storedItemsPerPage = $settings['balanceList']['itemsPerPage'] ?? null;
		if ($storedItemsPerPage !== null && $this->getParameter('itemsPerPage') === null) {
			$this->itemsPerPage = $storedItemsPerPage;
		}

		if ($this->itemsPerPage !== $storedItemsPerPage) {
			$settings['balanceList']['itemsPerPage'] = $this->itemsPerPage;
			$settingsChanged = true;
		}

		if ($settingsChanged) {
			$this->saveUserSettings($settings);
		}

		// Sanitize sorting based on effective visible item columns
		$this->sanitizeSorting(array_keys($this->effectiveVisibleItemColumns), 'pond_name');
	}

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

	public function calculateDrpBalance(
		array $pondRows,
		float $pondArea,
		array $structure,
		?array $globalFishRange = null,
		bool $hasHarvest = true,
		array $cycleYears = []
	): array
	{
		$vstupTotal = 0.0;
		$vstupMin = 0.0;
		$vstupMax = 0.0;

		$vystupTotal = 0.0;
		$vystupMin = 0.0;
		$vystupMax = 0.0;

		$mudPcelk = 0.0;

		$groupsBreakdown = [];
		$hasAnyRange = false;
		$hasFishRange = $globalFishRange !== null && ($globalFishRange['min'] !== null || $globalFishRange['max'] !== null);
		$fishGroupIds = [13298, 13300, 13301, 13302];
		$mudGroupId = 13304;

		foreach ($structure as $moduleId => $moduleData) {
			$moduleName = mb_strtolower(trim((string)$moduleData['info']->name));
			$isVstup = str_contains($moduleName, 'vstup');
			$isVystup = str_contains($moduleName, 'výstup') || str_contains($moduleName, 'vystup');
			if (!$isVstup && !$isVystup) continue;

			foreach ($moduleData['groups'] as $groupId => $groupData) {
				$groupName = (string)$groupData['info']->name;
				$groupPcelk = 0.0;
				$groupPcelkMin = 0.0;
				$groupPcelkMax = 0.0;
				$groupWeight = 0.0;
				$groupVolume = 0.0;

				$isFish = in_array((int)$groupId, $fishGroupIds, true);
				$isMud = ((int)$groupId === $mudGroupId) || str_contains(mb_strtolower(trim($groupName)), 'bahno');
				$hasGroupRange = $isFish && $hasFishRange;

				foreach ($groupData['items'] as $item) {
					$itemNameLower = mb_strtolower($item->name);
					if (str_contains($item->name, 'Pcelk [kg/rok]')) {
						$col = 'g' . $groupId . '_i' . $item->id;
						$colMin = $col . '_min';
						$colMax = $col . '_max';

						foreach ($pondRows as $row) {
							$hasNumericVal = isset($row->$col) && is_numeric($row->$col);
							$hasRowRange = $hasGroupRange && isset($row->$colMin) && isset($row->$colMax);
							if ($hasNumericVal || $hasRowRange) {
								$val = $hasNumericVal ? (float)$row->$col : 0.0;
								$groupPcelk += $val;

								if ($hasRowRange) {
									$groupPcelkMin += (float)$row->$colMin;
									$groupPcelkMax += (float)$row->$colMax;
									$hasAnyRange = true;
								} else {
									$groupPcelkMin += $val;
									$groupPcelkMax += $val;
								}
							}
						}
					} elseif (
						($item->ext === null || $item->ext == 0)
						&& !str_contains($itemNameLower, '/ha')
						&& !str_contains($itemNameLower, 'průměrná')
						&& (str_contains($itemNameLower, 'hmotnost') || str_contains($itemNameLower, 'množství'))
					) {
						$col = 'g' . $groupId . '_i' . $item->id;
						foreach ($pondRows as $row) {
							if (isset($row->$col) && is_numeric($row->$col)) {
								$groupWeight += (float)$row->$col;
							}
						}
					} elseif (($item->ext === null || $item->ext == 0) && str_contains($itemNameLower, 'objem')) {
						$col = 'g' . $groupId . '_i' . $item->id;
						foreach ($pondRows as $row) {
							if (isset($row->$col) && is_numeric($row->$col)) {
								$groupVolume += (float)$row->$col;
							}
						}
					}
				}

				if (round($groupPcelk, 2) != 0.0 || round($groupPcelkMin, 2) != 0.0 || round($groupPcelkMax, 2) != 0.0 || round($groupWeight, 2) != 0.0 || round($groupVolume, 2) != 0.0) {
					$groupsBreakdown[] = [
						'group_id' => (int)$groupId,
						'group_name' => $groupName,
						'is_vstup' => $isVstup,
						'is_fish' => $isFish,
						'is_mud' => $isMud,
						'weight' => $groupWeight,
						'weight_ha' => $pondArea > 0 ? ($groupWeight / $pondArea) : null,
						'volume' => $groupVolume,
						'pcelk' => $groupPcelk,
						'pcelk_ha' => $pondArea > 0 ? ($groupPcelk / $pondArea) : null,
						'pcelk_min' => $groupPcelkMin,
						'pcelk_max' => $groupPcelkMax,
						'pcelk_min_ha' => $pondArea > 0 ? ($groupPcelkMin / $pondArea) : null,
						'pcelk_max_ha' => $pondArea > 0 ? ($groupPcelkMax / $pondArea) : null,
						'has_range' => ($hasGroupRange && abs($groupPcelkMax - $groupPcelkMin) > 0.001),
					];
				}

				if ($isVstup) {
					$vstupTotal += $groupPcelk;
					$vstupMin += $groupPcelkMin;
					$vstupMax += $groupPcelkMax;
				} elseif ($isMud) {
					$mudPcelk += $groupPcelk;
				} else {
					$vystupTotal += $groupPcelk;
					$vystupMin += $groupPcelkMin;
					$vystupMax += $groupPcelkMax;
				}
			}
		}

		$isMultiYearCycle = count($cycleYears) > 1;
		$cycleLabel = $isMultiYearCycle ? (min($cycleYears) . ' – ' . max($cycleYears)) : null;

		$netBalance = $vstupTotal - $vystupTotal;
		$netBalanceMin = $vstupMin - $vystupMax;
		$netBalanceMax = $vstupMax - $vystupMin;

		return [
			'has_harvest' => $hasHarvest,
			'is_multi_year_cycle' => $isMultiYearCycle,
			'cycle_years' => $cycleYears,
			'cycle_label' => $cycleLabel,

			'vstup_total' => $vstupTotal,
			'vstup_total_ha' => $pondArea > 0 ? ($vstupTotal / $pondArea) : null,
			'vstup_min' => $vstupMin,
			'vstup_max' => $vstupMax,
			'vstup_min_ha' => $pondArea > 0 ? ($vstupMin / $pondArea) : null,
			'vstup_max_ha' => $pondArea > 0 ? ($vstupMax / $pondArea) : null,

			'vystup_total' => $vystupTotal,
			'vystup_total_ha' => $pondArea > 0 ? ($vystupTotal / $pondArea) : null,
			'vystup_min' => $vystupMin,
			'vystup_max' => $vystupMax,
			'vystup_min_ha' => $pondArea > 0 ? ($vystupMin / $pondArea) : null,
			'vystup_max_ha' => $pondArea > 0 ? ($vystupMax / $pondArea) : null,

			'mud_pcelk' => $mudPcelk,
			'mud_pcelk_ha' => $pondArea > 0 ? ($mudPcelk / $pondArea) : null,
			'has_mud' => round($mudPcelk, 2) != 0.0,

			'net_balance' => $hasHarvest ? $netBalance : null,
			'net_balance_ha' => ($hasHarvest && $pondArea > 0) ? ($netBalance / $pondArea) : null,
			'net_balance_min' => $hasHarvest ? $netBalanceMin : null,
			'net_balance_max' => $hasHarvest ? $netBalanceMax : null,
			'net_balance_min_ha' => ($hasHarvest && $pondArea > 0) ? ($netBalanceMin / $pondArea) : null,
			'net_balance_max_ha' => ($hasHarvest && $pondArea > 0) ? ($netBalanceMax / $pondArea) : null,

			'groups_breakdown' => $groupsBreakdown,
			'has_range' => ($hasFishRange && $hasAnyRange),
			'has_data' => (
				round($vstupTotal, 2) != 0.0
				|| round($vystupTotal, 2) != 0.0
				|| round($vstupMin, 2) != 0.0
				|| round($vstupMax, 2) != 0.0
				|| round($vystupMin, 2) != 0.0
				|| round($vystupMax, 2) != 0.0
				|| round($mudPcelk, 2) != 0.0
			),
		];
	}

	private function populateRowConstants(array $rows, array $structure, ?array $globalFishRange): void
	{
		$hasFishRange = $globalFishRange !== null && ($globalFishRange['min'] !== null || $globalFishRange['max'] !== null);
		$minConst = $hasFishRange ? ($globalFishRange['min'] ?? null) : null;
		$maxConst = $hasFishRange ? ($globalFishRange['max'] ?? null) : null;
		$fishGroupIds = [13298, 13300, 13301, 13302];

		foreach ($rows as $row) {
			foreach ($structure as $moduleId => $moduleData) {
				foreach ($moduleData['groups'] as $groupId => $groupData) {
					$selectItemId = null;
					$weightItemId = null;
					$pcelkItemId = null;

					foreach ($groupData['items'] as $item) {
						if ($item->data_type === 'select') {
							$selectItemId = $item->id;
						} elseif (($item->ext === null || $item->ext == 0) && (str_contains(mb_strtolower($item->name), 'hmotnost') || str_contains(mb_strtolower($item->name), 'množství'))) {
							if (!str_contains($item->name, '/ha')) {
								$weightItemId = $item->id;
							}
						} elseif ($item->ext == 1 && str_contains($item->name, 'Pcelk [kg/rok]')) {
							$pcelkItemId = $item->id;
						}
					}
					
					$optionId = 0;
					if ($selectItemId !== null) {
						$selectColKey = 'g' . $groupId . '_i' . $selectItemId;
						$optionId = isset($row->$selectColKey) ? $row->$selectColKey : 0;
					}

					$isFishGroup = in_array((int)$groupId, $fishGroupIds, true);

					$rowHasOwnFishConst = false;
					foreach ($groupData['items'] as $item) {
						if ($item->ext == 2) {
							$constColKey = 'g' . $groupId . '_i' . $item->id;
							$origConst = $this->getConstantValueByName($item->name, $optionId, (int)$groupId);
							$row->$constColKey = $origConst;

							if ($isFishGroup && $origConst > 0.0) {
								$rowHasOwnFishConst = true;
							} elseif ($isFishGroup && $hasFishRange && $origConst == 0.0) {
								// Pokud konkrétní druh ryby nemá vlastní konstantu, použije se globální rozsah Min - Max
								$cMinKey = $constColKey . '_min';
								$cMaxKey = $constColKey . '_max';
								$row->$cMinKey = $minConst !== null ? $minConst : $maxConst;
								$row->$cMaxKey = $maxConst !== null ? $maxConst : $minConst;
							}
						}
					}

					if ($isFishGroup && !$rowHasOwnFishConst && $hasFishRange && $pcelkItemId !== null && $weightItemId !== null) {
						$weightColKey = 'g' . $groupId . '_i' . $weightItemId;
						$weightVal = isset($row->$weightColKey) && is_numeric($row->$weightColKey) ? (float)$row->$weightColKey : 0.0;
						$pcelkColKey = 'g' . $groupId . '_i' . $pcelkItemId;

						$pMinKey = $pcelkColKey . '_min';
						$pMaxKey = $pcelkColKey . '_max';
						$effectiveMin = $minConst !== null ? $minConst : ($maxConst !== null ? $maxConst : 8.2);
						$effectiveMax = $maxConst !== null ? $maxConst : ($minConst !== null ? $minConst : 8.2);
						$row->$pMinKey = ($weightVal * $effectiveMin) / 1000;
						$row->$pMaxKey = ($weightVal * $effectiveMax) / 1000;
					}
				}
			}
		}
	}

	public function renderDefault(): void
	{
		// Build hierarchical header structure for the view
		$structure = $this->getBalanceStructure();
		$headerModules = [];

		foreach ($structure as $moduleId => $moduleData) {
			$visibleGroups = [];
			foreach ($moduleData['groups'] as $groupId => $groupData) {
				if (in_array('group_' . $groupId, $this->visibleColumns)) {
					$visibleGroups[$groupId] = [
						'name' => $groupData['info']->name,
						'items' => $groupData['items'],
						'colspan' => count($groupData['items'])
					];
				}
			}

			if (!empty($visibleGroups)) {
				$modColspan = 0;
				foreach ($visibleGroups as $g) $modColspan += $g['colspan'];

				$headerModules[$moduleId] = [
					'name' => $moduleData['info']->name,
					'groups' => $visibleGroups,
					'colspan' => $modColspan
				];
			}
		}
		$this->template->headerModules = $headerModules;
		
		// Identifikace textových polí a vypočtených polí pro šablonu
		$textItemIds = [];
		$calculatedColumns = [];
		foreach ($structure as $m) {
			foreach ($m['groups'] as $g) {
				foreach ($g['items'] as $i) {
					if ($i->data_type === 'text' || $i->data_type === 'select') $textItemIds[] = $i->id;
					if ($i->ext == 1) $calculatedColumns['g' . $g['info']->id . '_i' . $i->id] = true;
				}
			}
		}

		// Vždy načítáme detailní řádky (podle row_index), abychom předešli nechtěnému 
		// slévání textů a čísel v SQL. Seskupení pro karty vyřešíme v PHP.
		$aggregateByPondOnly = false;

		// Vždy se dotážeme na všechny sloupce Pcelk [kg/rok], sloupce z aktivního filtru i sloupce potřebné pro indikátory
		$columnsToQuery = $this->effectiveVisibleItemColumns;
		foreach ($structure as $moduleId => $moduleData) {
			$moduleName = mb_strtolower(trim((string)$moduleData['info']->name));
			$isVstupOrVystup = str_contains($moduleName, 'vstup') || str_contains($moduleName, 'výstup') || str_contains($moduleName, 'vystup');

			foreach ($moduleData['groups'] as $groupId => $groupData) {
				$groupName = mb_strtolower(trim((string)$groupData['info']->name));
				$isIndicatorGroup = $isVstupOrVystup && (
					str_contains($groupName, 'obsádka') || str_contains($groupName, 'obsadka') ||
					str_contains($groupName, 'přikrm') || str_contains($groupName, 'prikrm') || str_contains($groupName, 'krmiv') ||
					str_contains($groupName, 'výlov') || str_contains($groupName, 'vylov') ||
					str_contains($groupName, 'úhyn') || str_contains($groupName, 'uhyn') ||
					str_contains($groupName, 'odchyt')
				);

				foreach ($groupData['items'] as $item) {
					$columnKey = 'g' . $groupId . '_i' . $item->id;
					$itemNameLower = mb_strtolower($item->name);
					if (str_contains($item->name, 'Pcelk [kg/rok]') || str_contains($itemNameLower, 'hmotnost') || str_contains($itemNameLower, 'objem') || str_contains($itemNameLower, 'množství') || isset($this->filter[$columnKey]) || $isIndicatorGroup) {
						if (!isset($columnsToQuery[$columnKey])) {
							$columnsToQuery[$columnKey] = $groupData['info']->name . ' > ' . $item->name;
						}
					}
				}
			}
		}

		// Dynamically build SUM(CASE...) expressions for each queried balance item
		$selectExpression = $this->dbRepository->getBalancePivotExpression($columnsToQuery, $textItemIds, $aggregateByPondOnly);

		$query = $this->dbRepository->getBalanceGridQuery($this->year, $selectExpression, $aggregateByPondOnly);

		$identity = $this->getUser()->getIdentity();
		$userRoleIds = $identity ? json_decode($identity->getData()['roles'] ?? '[]', true) : [];
		$subjectId = $identity ? ($identity->getData()['subject_id'] ?? null) : null;
		$this->dbRepository->applyPondSecurity($query, is_array($userRoleIds) ? $userRoleIds : [], $subjectId !== null ? (int)$subjectId : null, 'p');

		$this->applyFilters($query);

		$query->orderBy($this->sortBy, $this->sortDir)
			->orderBy('row_index', 'ASC');

		$balances = $query->fetchAll();

		// Populating constants (ext = 2) in grid rows based on selected option IDs
		$selectOptionsMap = [];
		foreach ($structure as $m) {
			foreach ($m['groups'] as $g) {
				foreach ($g['items'] as $i) {
					if ($i->data_type === 'select') {
						$selectOptionsMap[$i->id] = $this->getSelectOptions($i->id);
					}
				}
			}
		}

		$globalFishRange = $this->dbRepository->getGlobalFishConstantRange();
		$hasFishRange = $globalFishRange !== null && ($globalFishRange['min'] !== null || $globalFishRange['max'] !== null);
		$minConst = $hasFishRange ? ($globalFishRange['min'] ?? null) : null;
		$maxConst = $hasFishRange ? ($globalFishRange['max'] ?? null) : null;
		$fishGroupIds = [13298, 13300, 13301, 13302];

		$this->populateRowConstants($balances, $structure, $globalFishRange);

		// Seskupení podle rybníka v PHP
		$grouped = [];
		foreach ($balances as $row) {
			$grouped[$row->pond_id][] = $row;
		}

		$this->paginator = new Paginator();
		$this->paginator->setPage($this->page);
		$this->paginator->setItemsPerPage($this->itemsPerPage);
		$this->paginator->setItemCount(count($grouped));

		$pageGrouped = array_slice($grouped, $this->paginator->getOffset(), $this->paginator->getLength(), true);

		$isDrpView = $this->isDrpOnlyView();
		$this->template->isDrpView = $isDrpView;

		// Výpočet DRP bilance fosforu a indikátorů hospodaření pro zobrazené rybníky
		$indicators = [];
		$drpBalances = [];
		foreach ($pageGrouped as $pondId => $pondRows) {
			$firstRow = reset($pondRows);
			$pondArea = (float)($firstRow->pond_area ?? $this->dbRepository->findPondArea($pondId));

			$hasHarvest = $this->dbRepository->hasPondHarvestInYear($pondId, $this->year);
			$unharvestedYears = $hasHarvest ? $this->dbRepository->findUnharvestedCycleYears($pondId, $this->year) : [];
			$allCycleYears = array_merge($unharvestedYears, [$this->year]);

			// Pokud v aktuálním roce proběhl výlov a předcházely mu roky bez výlovu, načteme a nakumulujeme data předchozích let cyklu
			$calculationRows = $pondRows;
			if ($hasHarvest && !empty($unharvestedYears)) {
				$prevCycleRows = [];
				foreach ($unharvestedYears as $prevYear) {
					$prevYearQuery = $this->dbRepository->getBalanceGridQuery($prevYear, $selectExpression, false)
						->where('p.id = %i', $pondId)
						->orderBy('bd.row_index', 'ASC');
					$prevRows = $prevYearQuery->fetchAll();
					$this->populateRowConstants($prevRows, $structure, $globalFishRange);
					foreach ($prevRows as $pr) {
						$prevCycleRows[] = $pr;
					}
				}
				$calculationRows = array_merge($prevCycleRows, $pondRows);
			}

			$drpBalances[$pondId] = $this->calculateDrpBalance(
				$calculationRows,
				$pondArea,
				$structure,
				$globalFishRange,
				$hasHarvest,
				$allCycleYears
			);

			$indicators[$pondId] = $this->indicatorService->calculatePondIndicators(
				$calculationRows,
				$pondArea,
				$structure,
				$selectOptionsMap,
				$hasHarvest,
				$allCycleYears
			);
		}
		$this->template->indicators = $indicators;
		$this->template->drpBalances = $drpBalances;
		$this->template->hasFishRange = $hasFishRange;
		$this->template->globalFishRange = $globalFishRange;
		$this->template->selectOptionsMap = $selectOptionsMap;

		$this->template->balances = $pageGrouped;
		$this->template->structure = $structure;

		$this->template->allColumns = $this->allColumns; // Flat list of all item columns (for filter config)
		$this->template->selectableColumnsStructure = $this->selectableColumnsStructure; // Hierarchical for dropdown
		$this->template->visibleColumns = $this->visibleColumns; // Selected group keys (for dropdown checked state)
		$this->template->calculatedColumns = $calculatedColumns;
		$this->template->effectiveVisibleItemColumns = $this->effectiveVisibleItemColumns; // Actual item columns to display
		$this->template->paginator = $this->paginator;
		$this->template->filter = $this->filter;
		// Základní filtr (rybník + vazby z modulu rybníků) a rozšířený filtr (viditelné bilanční položky)
		$basicKeys = ['pond_name', 'economic_entity', 'center', 'bastion'];
		$this->template->basicFilterConfig = array_filter(
			$this->filterConfig,
			fn($key) => in_array($key, $basicKeys, true),
			ARRAY_FILTER_USE_KEY
		);
		$this->template->advancedFilterConfig = array_filter(
			$this->filterConfig,
			fn($key) => !in_array($key, $basicKeys, true) && isset($this->effectiveVisibleItemColumns[$key]),
			ARRAY_FILTER_USE_KEY
		);
		$this->template->filterConfig = array_merge($this->template->basicFilterConfig, $this->template->advancedFilterConfig);
		$this->template->sortBy = $this->sortBy;
		$this->template->sortDir = $this->sortDir;
		$this->template->year = $this->year;
		if ($this->isAjax()) {
			$this->redrawControl('filterButton');
			$this->redrawControl('list');
			$this->redrawControl('columnsMenuItems'); // Redraw column selection dropdown
		}
	}

	public function handleUpdateFilters(): void
	{
		$httpRequest = $this->getHttpRequest();
		if ($httpRequest->isMethod('POST')) {
			$postData = $httpRequest->getPost();
			$filterData = $postData['filter'] ?? $postData;
			$cleanFilter = [];
			foreach ($filterData as $key => $value) {
				if ($key === '_do' || $key === 'year') {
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

			$settings = $this->getUserSettings();
			if (!isset($settings['balanceList']) || !is_array($settings['balanceList'])) {
				$settings['balanceList'] = [];
			}
			$settings['balanceList']['filter'] = $cleanFilter;
			$this->saveUserSettings($settings);
		}

		if ($this->isAjax()) {
			$this->redrawControl('list');
			$this->redrawControl('filterButton');
		} else {
			$this->redirect('this');
		}
	}

	public function handleResetFilter(): void
	{
		$this->filter = [];
		$this->page = 1;

		$settings = $this->getUserSettings();
		if (!isset($settings['balanceList']) || !is_array($settings['balanceList'])) {
			$settings['balanceList'] = [];
		}
		$settings['balanceList']['filter'] = [];
		$this->saveUserSettings($settings);

		if ($this->isAjax()) {
			$this->redrawControl('list');
			$this->redrawControl('filterButton');
		} else {
			$this->redirect('this');
		}
	}

	public function isRowMatchingGroupFilter(object $row, int $groupId): bool
	{
		foreach ($this->filter as $filterKey => $filterVal) {
			if (empty($filterVal) && $filterVal !== '0') continue;
			if (!str_starts_with($filterKey, 'g' . $groupId . '_')) continue;

			$config = $this->filterConfig[$filterKey] ?? null;
			if (!$config) continue;

			$rowVal = isset($row->$filterKey) ? $row->$filterKey : null;
			if ($rowVal === null || $rowVal === '') {
				return false;
			}

			if ($config['type'] === 'select') {
				$options = $config['items'] ?? [];
				$targetValues = [];
				foreach ((array)$filterVal as $val) {
					if ($val === '' || $val === null) continue;
					$targetValues[] = (string)$val;
					if (isset($options[$val])) {
						$targetValues[] = (string)$options[$val];
					}
					if (is_numeric($val) && isset($options[(int)$val])) {
						$targetValues[] = (string)$options[(int)$val];
					}
					$flipped = array_flip($options);
					if (isset($flipped[$val])) {
						$targetValues[] = (string)$flipped[$val];
					}
				}
				$targetValues = array_values(array_unique(array_filter($targetValues, fn($t) => $t !== '')));

				$matched = false;
				foreach ($targetValues as $tv) {
					if ((string)$rowVal === $tv || mb_stripos((string)$rowVal, $tv) !== false) {
						$matched = true;
						break;
					}
				}
				if (!$matched) {
					return false;
				}
			} elseif ($config['type'] === 'text') {
				if (mb_stripos((string)$rowVal, (string)$filterVal) === false) {
					return false;
				}
			} else {
				$numFilter = is_numeric($filterVal) ? (float)$filterVal : 0.0;
				$numRow = is_numeric($rowVal) ? (float)$rowVal : 0.0;
				if ($config['db_operator'] === '>=' && $numRow < $numFilter) {
					return false;
				} elseif ($config['db_operator'] === '<=' && $numRow > $numFilter) {
					return false;
				} elseif ($config['db_operator'] === '=' && $numRow != $numFilter) {
					return false;
				}
			}
		}

		return true;
	}

	public function isGroupVisibleWithActiveFilters(int $groupId): bool
	{
		$activeGroupFilters = [];
		foreach ($this->filter as $key => $val) {
			if (empty($val) && $val !== '0') continue;
			if (preg_match('/^g(\d+)_/', $key, $m)) {
				$activeGroupFilters[(int)$m[1]] = true;
			}
		}

		if (empty($activeGroupFilters)) {
			return true;
		}

		return isset($activeGroupFilters[$groupId]);
	}

	public function actionEdit(int $pondId): void
	{
		// Ověření oprávnění pro konkrétní rybník
		if (!$this->getUser()->isAllowed(['resource' => 'Balance', 'id' => $pondId], 'edit')) {
			$this->error('Nemáte oprávnění upravovat bilanci pro tento rybník.', Nette\Http\IResponse::S403_FORBIDDEN);
		}

		$this->pondId = $pondId;
		$this->pond = $this->dbRepository->findPondById($pondId);

		if (!$this->pond) {
			$this->error('Rybník nebyl nalezen.');
		}

		$this->template->pond = $this->pond;
		$this->template->year = $this->year;
		$this->template->structure = $this->getBalanceStructure();
	}

	private function applyFilters(Dibi\Fluent $query, bool $includeYearFilter = false): void
	{
		foreach ($this->filter as $key => $value) {
			if (empty($value) && $value !== '0') continue;
			if (!isset($this->filterConfig[$key])) continue;
			
			$config = $this->filterConfig[$key];
			if ($key === 'year' && !$includeYearFilter) continue; // Year is handled in JOIN or separately

			if ($key === 'pond_name') {
				if (is_array($value)) {
					$query->where('p.id IN %in', $value);
				} else {
					$query->where('p.id = %i', (int)$value);
				}
				continue;
			}

			if (in_array($key, ['economic_entity', 'center', 'bastion'], true)) {
				$column = $config['db_column'] ?? $key;
				if (is_array($value)) {
					$query->where('p.%n IN %in', $column, array_map('intval', $value));
				} else {
					$query->where('p.%n = %i', $column, (int)$value);
				}
				continue;
			}

			// Pro bilanční položky filtrujeme rybníky, které mají odpovídající záznam v ubli_balance_data
			if (preg_match('/g(\d+)_i(\d+)/', $key, $matches)) {
				$groupId = (int)$matches[1];
				$itemId = (int)$matches[2];

				if ($config['type'] === 'select') {
					$options = $config['items'] ?? [];
					$targetValues = [];
					foreach ((array)$value as $val) {
						if ($val === '' || $val === null) continue;
						$targetValues[] = (string)$val;
						if (isset($options[$val])) {
							$targetValues[] = (string)$options[$val];
						}
						if (is_numeric($val) && isset($options[(int)$val])) {
							$targetValues[] = (string)$options[(int)$val];
						}
						$flipped = array_flip($options);
						if (isset($flipped[$val])) {
							$targetValues[] = (string)$flipped[$val];
						}
					}
					$targetValues = array_values(array_unique(array_filter($targetValues, fn($t) => $t !== '')));

					if (!empty($targetValues)) {
						$subQuery = $this->dbRepository->getConnection()->select('DISTINCT pond_id')
							->from('ubli_balance_data')
							->where('year = %i', $this->year)
							->where('balance_group_id = %i', $groupId)
							->where('balance_item_id = %i', $itemId)
							->where('value IN %in', $targetValues);

						$matchingPondIds = $subQuery->fetchPairs(null, 'pond_id');
						if (empty($matchingPondIds)) {
							$query->where('1=0');
						} else {
							$query->where('p.id IN %in', array_values($matchingPondIds));
						}
					}
				} elseif ($config['type'] === 'text') {
					$formattedValue = sprintf($config['db_format'], $value);
					$subQuery = $this->dbRepository->getConnection()->select('DISTINCT pond_id')
						->from('ubli_balance_data')
						->where('year = %i', $this->year)
						->where('balance_group_id = %i', $groupId)
						->where('balance_item_id = %i', $itemId)
						->where('value %sql %s', $config['db_operator'], $formattedValue);

					$matchingPondIds = $subQuery->fetchPairs(null, 'pond_id');
					if (empty($matchingPondIds)) {
						$query->where('1=0');
					} else {
						$query->where('p.id IN %in', array_values($matchingPondIds));
					}
				} else {
					$numValue = is_numeric($value) ? (float)$value : 0.0;
					$subQuery = $this->dbRepository->getConnection()->select('DISTINCT pond_id')
						->from('ubli_balance_data')
						->where('year = %i', $this->year)
						->where('balance_group_id = %i', $groupId)
						->where('balance_item_id = %i', $itemId)
						->where('CAST(value AS DECIMAL(15,4)) %sql %f', $config['db_operator'], $numValue);

					$matchingPondIds = $subQuery->fetchPairs(null, 'pond_id');
					if (empty($matchingPondIds)) {
						$query->where('1=0');
					} else {
						$query->where('p.id IN %in', array_values($matchingPondIds));
					}
				}
			}
		}	
	}

	public function handleSaveColumnPreferences(array $columns): void
	{
		// $columns will contain 'pond_name' and 'group_X' keys
		$allSelectable = $this->getHierarchicalSelectableColumns(); // Get the full structure for validation
		$columnsToSave = array_values(array_filter(
			$columns,
			fn($key) => $key === 'pond_name' || (isset($allSelectable['modules']) && $this->findGroupInStructure($allSelectable['modules'], $key))
		));

		$settings = $this->getUserSettings();
		if (!isset($settings['balanceList']) || !is_array($settings['balanceList'])) {
			$settings['balanceList'] = [];
		}
		$settings['balanceList']['selectedGroups'] = $columnsToSave; // Store selected groups
		$this->saveUserSettings($settings);

		$this->visibleColumns = $columnsToSave; // Update persistent parameter
		$this->effectiveVisibleItemColumns = $this->expandSelectedGroupsToItems($this->visibleColumns); // Recalculate effective items

		$this->flashMessage('Zobrazení sloupců bylo aktualizováno.', 'success');
		$this->redrawControl('list');
		$this->redrawControl('flashes');
		$this->redrawControl('filterFormWrapper');
	}

	protected function createComponentBalanceForm(): Form
	{
		$form = new Form;

		// Výběr roku pro načtení/uložení dat
		$years = array_combine(range(date('Y') - 5, date('Y') + 1), range(date('Y') - 5, date('Y') + 1));
		$form->addSelect('year', 'Rok', $years)
			->setDefaultValue($this->year)
			->setHtmlAttribute('onchange', 'window.location.href = \'' . $this->link('this', ['year' => 9999]) . '\'.replace(\'9999\', this.value)');

		$structure = $this->getBalanceStructure();

		// Načteme existující data pro tento rybník a rok
		$existingData = $this->loadBalanceData($this->pondId, $this->year);

		foreach ($structure as $moduleId => $moduleData) {
			$moduleContainer = $form->addContainer('module_' . $moduleId);

			foreach ($moduleData['groups'] as $groupId => $groupData) {
				$groupInfo = $groupData['info'];
				$items = $groupData['items'];

				// Použijeme Multiplier pro opakovatelné řádky
				$multiplier = $moduleContainer->addMultiplier('group_' . $groupId, function (Nette\Forms\Container $container, Form $form) use ($items) {
					foreach ($items as $item) {
						if ($item->ext == 2) {
							continue; // Skip constants
						}

						$name = 'item_' . $item->id;
						$label = $item->name . ($item->ext ? ' (auto)' : '');

						if ($item->data_type === 'select') {
							$options = $this->getSelectOptions($item->id);
							$input = $container->addSelect($name, $label, $options)
								->setPrompt('- Vyberte -');
						} elseif ($item->data_type === 'bool') {
							$input = $container->addCheckbox($name, $label);
						} else {
							$input = $container->addText($name, $label);
							if (in_array($item->data_type, ['number', 'decimal'])) {
								$input->setHtmlType('number')->setHtmlAttribute('step', 'any');
							}
						}

						if ($item->ext == 1) {
							$input->setHtmlAttribute('readonly', 'readonly');
						}
					}
				});

				$multiplier->addCreateButton('Přidat řádek: ' . $groupInfo->name);
				$multiplier->addRemoveButton('Smazat');
			}
		}

		if ($existingData) $form->setDefaults($existingData);
		$form->addSubmit('save', 'Uložit bilanci');
		$form->onSuccess[] = [$this, 'balanceFormSucceeded'];
		return $form;
	}

	/**
	 * Ukládání dat a Výpočtová vrstva
	 */
	public function balanceFormSucceeded(Form $form, array $values): void
	{
		// 1. Smazat stará data pro tento rok (jednoduchá strategie "delete & insert")
		$this->dbRepository->deleteBalanceDataSingleYear($this->pondId, $values['year']);

		$structure = $this->getBalanceStructure();

		// Projdeme odeslaná data
		foreach ($structure as $moduleId => $moduleData) {
			$moduleKey = 'module_' . $moduleId;
			if (!isset($values[$moduleKey])) continue;

			foreach ($moduleData['groups'] as $groupId => $groupData) {
				$groupKey = 'group_' . $groupId;
				if (!isset($values[$moduleKey][$groupKey])) continue;

				// Projdeme jednotlivé řádky v Multiplieru
				foreach ($values[$moduleKey][$groupKey] as $rowIndex => $rowValues) {
					// Uložení položek řádku (pouze ne-výpočtová a ne-konstantní pole)
					foreach ($groupData['items'] as $item) {
						if ($item->ext == 1 || $item->ext == 2) {
							continue; // Výpočtová a konstantní pole ukládá/dopočítává DB vrstva
						}

						$itemKey = 'item_' . $item->id;
						$value = $rowValues[$itemKey] ?? null;

						// Ignorujeme prázdné hodnoty, pokud to není boolean
						if ($value === '' || $value === null) continue;

						$this->dbRepository->insertBalanceData([
							'pond_id' => $this->pondId,
							'year' => $values['year'],
							'balance_group_id' => $groupId,
							'row_index' => $rowIndex, // Důležité pro seskupení řádku při načítání
							'balance_item_id' => $item->id,
							'value' => $value,
							'created_at' => new \DateTime(),
						]);
					}
				}
			}
		}

		// Provedeme přepočet všech vypočtených polí (ext = 1)
		$this->dbRepository->recalculatePondBalance($this->pondId, $values['year']);

		$this->flashMessage('Bilance byla úspěšně uložena a přepočítána.', 'success');
		$this->redirect('this', ['year' => $values['year']]);
	}

	public function handleRecalculateAll(): void
	{
		if (!$this->getUser()->isAllowed('Balance', 'edit')) {
			$this->error('Nemáte oprávnění pro přepočet.', Nette\Http\IResponse::S403_FORBIDDEN);
		}

		$this->dbRepository->recalculateAllBalances();
		$this->flashMessage('Všechny bilance byly úspěšně přepočítány.', 'success');
		$this->redirect('this');
	}

	/**
	 * Jednorázová migrace: převod starých textových hodnot v ubli_balance_data na ID z číselníku
	 */
	public function handleMigrateBalanceValues(): void
	{
		if (!$this->getUser()->isAllowed('Admin', 'edit')) {
			$this->error('Nemáte oprávnění.', Nette\Http\IResponse::S403_FORBIDDEN);
		}

		$result = $this->dbRepository->fixBalanceTextValuesToIds();
		$this->dbRepository->recalculateAllBalances();

		$msg = "Jednorázová migrace dokončena. Bylo opraveno {$result['updated']} záznamů na ID z číselníku.";
		if (!empty($result['unmatched'])) {
			$details = [];
			foreach ($result['unmatched'] as $colName => $vals) {
				$details[] = $colName . ': [' . implode(', ', $vals) . ']';
			}
			$this->flashMessage($msg . ' Upozornění: V číselníku nebyly nalezeny tyto hodnoty (zůstaly beze změny): ' . implode('; ', $details), 'warning');
		} else {
			$this->flashMessage($msg, 'success');
		}

		$this->redirect('this');
	}

	/**
	 * Jednorázová migrace přes prohlížeč: sjednocení druhů ryb do fish_species a rybích konstant.
	 * Spuštění: /balance/?do=migrateFishSpecies
	 */
	public function handleMigrateFishSpecies(): void
	{
		if (!$this->getUser()->isAllowed('Admin', 'edit')) {
			$this->error('Nemáte oprávnění.', Nette\Http\IResponse::S403_FORBIDDEN);
		}

		@set_time_limit(0);
		$res = $this->dbRepository->migrateFishSpeciesToSharedCatalog(true);
		$this->dbRepository->recalculateAllBalances();

		$this->flashMessage(
			"Migrace ryb dokončena: fish_species={$res['total_fish']} (povýšeno {$res['promoted']}), přemapováno {$res['remapped_data']} záznamů, odstraněno {$res['deleted_redundant_consts']} duplicitních konstant a {$res['deleted_default_82']} výchozích hodnot 8,2, soft-smazáno {$res['soft_deleted']} duplicitních položek.",
			'success'
		);
		$this->redirect('this');
	}


	private ?array $constantsByGroupAndItem = null;

	private function getConstantValueByName(string $namePart, $option, ?int $groupId = null): float
	{
		if ($this->constantsByGroupAndItem === null) {
			$this->constantsByGroupAndItem = [];
			$constants = $this->dbRepository->findBalanceConstantsWithNames();
			foreach ($constants as $const) {
				$gId = (int)$const->group_id;
				// Index by group_id, item_name and option_id
				$this->constantsByGroupAndItem[$gId][$const->item_name][$const->option_id] = (float)$const->value;

				// Index also by option_name (lowercased/trimmed) if available
				if (!empty($const->option_name)) {
					$cleanName = mb_strtolower(trim((string)$const->option_name));
					$this->constantsByGroupAndItem[$gId][$const->item_name][$cleanName] = (float)$const->value;
				}
			}
		}

		$lookupGroupId = ($groupId !== null && in_array($groupId, DbRepository::FISH_GROUP_IDS, true))
			? DbRepository::CANONICAL_FISH_GROUP_ID
			: $groupId;

		$groupsToSearch = $lookupGroupId !== null
			? (isset($this->constantsByGroupAndItem[$lookupGroupId]) ? [$this->constantsByGroupAndItem[$lookupGroupId]] : [])
			: $this->constantsByGroupAndItem;

		$needle = mb_strtolower($namePart);
		foreach ($groupsToSearch as $itemsInGroup) {
			foreach ($itemsInGroup as $itemName => $options) {
				if (str_contains(mb_strtolower($itemName), $needle)) {
					if (is_numeric($option)) {
						$optId = (int)$option;
						if (isset($options[$optId])) {
							return $options[$optId];
						}
					}

					$optName = mb_strtolower(trim((string)$option));
					if (isset($options[$optName])) {
						return $options[$optName];
					}

					return $options[0] ?? 0.0;
				}
			}
		}
		return 0.0;
	}

	/**
	 * Výpočet automatických polí (ext=1)
	 */
	private function calculateExtendedFields(array $rowValues, array $itemsDefinition, float $pondArea): array
	{
		// Převedeme definici items na asociativní pole podle ID pro snadný přístup
		$itemsById = [];
		$groupId = null;
		foreach ($itemsDefinition as $item) {
			$itemsById[$item->id] = $item;
			if ($groupId === null && isset($item->parent_id)) {
				$groupId = (int)$item->parent_id;
			}
		}

		// Robustnější helper: hledá název v položce, ale kontroluje i název skupiny v definici
		$getValueByName = function(string $namePart) use ($rowValues, $itemsDefinition, $itemsById) {
			$needle = mb_strtolower($namePart);
			foreach ($itemsDefinition as $item) {
				// Zkusíme najít shodu v názvu položky nebo kombinaci Skupina - Položka
				$fullContextName = mb_strtolower(($itemsById[$item->id]->group_name ?? '') . ' ' . $item->name);
				if (str_contains(mb_strtolower($item->name), $needle) || str_contains($fullContextName, $needle)) {
					return (float) ($rowValues['item_' . $item->id] ?? 0);
				}
			}
			return 0.0;
		};

		// Robustní helper: získá ID vybrané položky ze selectu v tomto řádku
		$getSelectValue = function() use ($rowValues, $itemsDefinition) {
			foreach ($itemsDefinition as $item) {
				if ($item->data_type === 'select') {
					return isset($rowValues['item_' . $item->id]) ? (int) $rowValues['item_' . $item->id] : 0;
				}
			}
			return 0;
		};

		// Projdeme položky a hledáme ty s ext=1
		foreach ($itemsDefinition as $item) {
			if ($item->ext != 1) continue;

			$val = 0;
			$key = 'item_' . $item->id;

			// Logika výpočtů podle názvu/typu
			// Zde je implementace logiky podle vašeho zadání
			
			// 1. Přepočty na hektar [kg/ha], [ks/ha]
			if (str_contains($item->name, '/ha') && $pondArea > 0) {
				// Najdeme zdrojovou hodnotu (Hmotnost, Počet, Odchyt, Úhyn...)
				// Hledáme ve stejném řádku položku, která má stejný základ názvu ale bez /ha, nebo specifické mapování
				if (str_contains($item->name, 'Přikrmování')) $base = $getValueByName('Přikrmování [kg/rok]'); // Specifické pro ID 13311
				elseif (str_contains($item->name, 'Hnojení')) $base = $getValueByName('Hmotnost');
				elseif (str_contains($item->name, 'Obsádka')) $base = $getValueByName('Celk. hmotnost');
				elseif (str_contains($item->name, 'Výlov')) $base = $getValueByName('Celk. hmotnost');
				else $base = $getValueByName('Hmotnost') ?: $getValueByName('Počet'); // Fallback

				$val = $base / $pondArea;
			}

			// 2. Výpočet Pcelk (Fosfor celkový) [kg/rok]
			// Vzorec: (Hmotnost * Pcelk_koeficient_g_kg) / 1000
			if (str_contains($item->name, 'Pcelk [kg/rok]')) {
				$weight = $getValueByName('Hmotnost') ?: $getValueByName('Celk. hmotnost') ?: $getValueByName('Množství');
				$optionId = $getSelectValue();
				$pCoef = $this->getConstantValueByName('Pcelk [g/kg]', $optionId, $groupId); // Koeficient
				
				// Specifické pro vodní ptactvo (g/ks/den * počet * dny)
				if ($pCoef == 0.0) {
					$pCoefDay = $this->getConstantValueByName('Pcelk [g/ks/den]', $optionId, $groupId);
					$count = $getValueByName('Počet');
					$days = $getValueByName('Pobytové dny');
					if ($pCoefDay && $count && $days) {
						$val = ($pCoefDay * $count * $days) / 1000;
					}
				} else {
					$val = ($weight * $pCoef) / 1000;
				}
			}

			// 3. Průměrná hmotnost [kg/ks]
			if (str_contains($item->name, 'Průměrná hmotnost')) {
				$totalWeight = $getValueByName('Celk. hmotnost');
				$count = $getValueByName('Počet');
				if ($count > 0) {
					$val = $totalWeight / $count;
				}
			}

			$rowValues[$key] = $val;
		}

		return $rowValues;
	}

	/**
	 * Převede textové suffixy rybích kategorií (gen, jo/0), které nemají plný Unicode dolní index, na HTML <sub>.
	 */
	public static function formatFishSubscripts(string $text): string
	{
		$escaped = htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		return preg_replace('/^(K|L|Š|Ca|Su|Ab|Tb|Tp|Ok)(gen|jo\/0)$/u', '$1<sub>$2</sub>', $escaped) ?? $escaped;
	}

	/**
	 * Načtení dat z DB a transformace do struktury formuláře
	 */
	private function loadBalanceData(int $pondId, int $year): array
	{
		$rows = $this->dbRepository->findBalanceDataRows($pondId, $year);

		$data = [];
		foreach ($rows as $row) {
			// Získáme parent_id (module_id) pro danou group
			$groupId = $row->balance_group_id;
			$moduleId = $this->dbRepository->getParentId($groupId);

			if ($moduleId) {
				$data['module_' . $moduleId]['group_' . $groupId][$row->row_index]['item_' . $row->balance_item_id] = $row->value;
			}
		}

		return $data;
	}

	protected function createComponentImportControl(): ImportControl
	{
		$control = new ImportControl($this->dbRepository);
		$control->setModuleContext('Balance');
		return $control;
	}

}
