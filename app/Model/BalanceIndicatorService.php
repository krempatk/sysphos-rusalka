<?php

declare(strict_types=1);

namespace App\Model;

final class BalanceIndicatorService
{
	/**
	 * Vybrané kategorie pro výpočet celkového přírůstku [kg/rok]
	 */
	private const GAIN_CATEGORIES = [
		'k1 - sup.', 'k1 - sup', 'k1 - lys.', 'k1 - lys',
		'k2 - sup.', 'k2 - sup', 'k2 - lys.', 'k2 - lys',
		'kr - sup.', 'kr - sup', 'kr - lys.', 'kr - lys',
		'kk - sup.', 'kk - sup', 'kk - lys.', 'kk - lys',
		'k3 - sup.', 'k3 - sup', 'k3 - lys.', 'k3 - lys',
		'k4 - sup.', 'k4 - sup', 'k4 - lys.', 'k4 - lys',
		'k5 - sup.', 'k5 - sup', 'k5 - lys.', 'k5 - lys',
		'kgen',
		'lr', 'l1', 'l2', 'l3', 'l4', 'l5', 'lgen',
		'mak', 'mar', 'ma1', 'ma2', 'ma3', 'ma4',
		'pek', 'per', 'pe1', 'pe2', 'pe3', 'pe4',
		'abk', 'abr', 'ab1', 'ab2', 'ab3', 'ab4', 'ab5', 'abgen',
		'tbk', 'tbr', 'tb1', 'tb2', 'tb3', 'tb4', 'tb5', 'tbgen',
		'tpk', 'tpr', 'tp1', 'tp2', 'tp3', 'tp4', 'tp5', 'tpgen',
		'bila ryba', 'bila',
		'karas stribrity', 'karas',
		'cejn',
		'plotice/perlin', 'plotice', 'perlin',
	];

	/**
	 * Mapování hlavních druhů ryb na jejich dílčí kategorie pro výpočet Přežití [%]
	 */
	private const SPECIES_MAPPING = [
		'Kapr' => [
			'k0 - sup.', 'k0 - sup', 'k0 - lys.', 'k0 - lys', 'k0',
			'k1 - sup.', 'k1 - sup', 'k1 - lys.', 'k1 - lys', 'k1',
			'k2 - sup.', 'k2 - sup', 'k2 - lys.', 'k2 - lys', 'k2',
			'kr - sup.', 'kr - sup', 'kr - lys.', 'kr - lys', 'kr',
			'kk - sup.', 'kk - sup', 'kk - lys.', 'kk - lys', 'kk',
			'k3 - sup.', 'k3 - sup', 'k3 - lys.', 'k3 - lys', 'k3',
			'k4 - sup.', 'k4 - sup', 'k4 - lys.', 'k4 - lys', 'k4',
			'k5 - sup.', 'k5 - sup', 'k5 - lys.', 'k5 - lys', 'k5',
			'kgen',
		],
		'Lín' => [
			'l0', 'lr', 'l1', 'l2', 'l3', 'l4', 'l5', 'lgen',
		],
		'Maréna' => [
			'ma0', 'mak', 'mar', 'ma1', 'ma2', 'ma3', 'ma4',
		],
		'Peleď' => [
			'pe0', 'pek', 'per', 'pe1', 'pe2', 'pe3', 'pe4',
		],
		'Štika' => [
			's0', 'sr', 's1', 's2', 's3', 's4', 's5', 'sgen',
		],
		'Candát' => [
			'cajo/0', 'cajo', 'ca0', 'car', 'ca1', 'ca2', 'ca3', 'ca4', 'cagen',
		],
		'Sumec' => [
			'su0', 'suk', 'sur', 'su1', 'su2', 'su3', 'su4', 'su5', 'sugen',
		],
		'Amur bílý' => [
			'ab0', 'abk', 'abr', 'ab1', 'ab2', 'ab3', 'ab4', 'ab5', 'abgen',
		],
		'Tolstolobik bílý' => [
			'tb0', 'tbk', 'tbr', 'tb1', 'tb2', 'tb3', 'tb4', 'tb5', 'tbgen',
		],
		'Tolstolobec pestrý' => [
			'tp0', 'tpk', 'tpr', 'tp1', 'tp2', 'tp3', 'tp4', 'tp5', 'tpgen',
		],
		'Okoun' => [
			'okjo/0', 'okjo', 'ok0', 'okr', 'ok1', 'ok2', 'ok3', 'ok4', 'okgen',
		],
	];

	/**
	 * Vybrané druhy krmiv pro výpočet RKK
	 */
	private const RKK_FEEDS = [
		'psenice',
		'triticale',
		'jecmen',
		'zito',
		'kukurice',
		'kp1',
		'kp2',
		'oves',
		'krmne testoviny',
		'pekarensky odpad',
		'krmna mouka',
		'len - semeno',
		'sojove boby',
		'len - vylisky',
		'len - extrahovany srot',
		'repka - extrahovany srot',
		'repka - vylisky',
		'slunecnice - extrahovany srot',
		'podzemnice - extrahovany srot',
	];

	/**
	 * Normalizuje název kategorie nebo krmiva:
	 * - převod dolních indexů (₀, ₁, ₂, ₃, ₄, ₅, ₖ, ᵣ) na běžné znaky (0, 1, 2, 3, 4, 5, k, r)
	 * - odstranění diakritiky
	 * - převedení na malá písmena a očištění mezer
	 */
	public static function normalizeString(string $str): string
	{
		$subscripts = [
			'₀' => '0', '₁' => '1', '₂' => '2', '₃' => '3', '₄' => '4', '₅' => '5',
			'₆' => '6', '₇' => '7', '₈' => '8', '₉' => '9',
			'ₖ' => 'k', 'ᵣ' => 'r', 'ₑ' => 'e', 'ₙ' => 'n', 'ⱼ' => 'j', 'ₒ' => 'o',
			'Š' => 'S', 'š' => 's', 'Č' => 'C', 'č' => 'c', 'Ř' => 'R', 'ř' => 'r',
			'Ž' => 'Z', 'ž' => 'z', 'Ý' => 'Y', 'ý' => 'y', 'Á' => 'A', 'á' => 'a',
			'Í' => 'I', 'í' => 'i', 'É' => 'E', 'é' => 'e', 'Ě' => 'e', 'Ú' => 'U', 'ú' => 'u', 'Ů' => 'u', 'ů' => 'u',
		];
		$str = strtr($str, $subscripts);
		
		// Odstranění zbývající diakritiky přes transliteraci
		$translited = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $str);
		if ($translited !== false) {
			$str = $translited;
		}

		$str = mb_strtolower(trim($str));
		// Sjednocení vícenásobných mezer
		$str = preg_replace('/\s+/', ' ', $str);
		return $str ?? '';
	}

	/**
	 * Zkontroluje, zda daná kategorie ryby patří do výběru pro Celkový přírůstek
	 */
	public static function isGainCategory(string $categoryName): bool
	{
		$normalized = self::normalizeString($categoryName);
		if (in_array($normalized, self::GAIN_CATEGORIES, true)) {
			return true;
		}

		foreach (self::GAIN_CATEGORIES as $gainCat) {
			if ($normalized === $gainCat || str_starts_with($normalized, $gainCat . ' ') || str_starts_with($normalized, $gainCat . '-')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Zjistí, pod který hlavní druh ryby patří daná kategorie (pro výpočet Přežití)
	 */
	public static function findSpeciesForCategory(string $categoryName): ?string
	{
		$normalized = self::normalizeString($categoryName);

		foreach (self::SPECIES_MAPPING as $species => $categories) {
			foreach ($categories as $cat) {
				if ($normalized === $cat || str_starts_with($normalized, $cat . ' ') || str_starts_with($normalized, $cat . '-')) {
					return $species;
				}
			}
		}
		return null;
	}

	/**
	 * Zkontroluje, zda dané krmivo patří do výběru pro RKK
	 */
	public static function isRkkFeed(string $feedName): bool
	{
		$normalized = self::normalizeString($feedName);
		if (in_array($normalized, self::RKK_FEEDS, true)) {
			return true;
		}

		foreach (self::RKK_FEEDS as $rkkFeed) {
			if (str_contains($normalized, $rkkFeed)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Spočítá kompletní sadu indikátorů (Přírůstek, Přežití, RKK) pro daný rybník a rok.
	 *
	 * @param array $pondRows Řádky bilance pro daný rybník
	 * @param float $pondArea Plocha rybníka v ha
	 * @param array $structure Struktura modulů, skupin a položek
	 * @param array $selectOptionsMap Mapa [itemId => [optionId => optionName]]
	 * @return array Struktura s indikátory
	 */
	public function calculatePondIndicators(
		array $pondRows,
		float $pondArea,
		array $structure,
		array $selectOptionsMap = [],
		bool $hasHarvest = true,
		array $cycleYears = []
	): array {
		// Pokud v daném roce nebyl výlov, produkční ukazatele se nepočítají (vyhodnotí se až v roce výlovu)
		if (!$hasHarvest) {
			return [
				'has_harvest' => false,
				'is_multi_year_cycle' => false,
				'cycle_years' => $cycleYears,
				'cycle_label' => null,
				'gain' => [
					'total' => 0.0,
					'per_ha' => 0.0,
					'vstup' => 0.0,
					'vystup' => 0.0,
					'has_data' => false,
				],
				'survival' => [],
				'rkk' => [
					'value' => null,
					'feed_weight' => 0.0,
					'has_data' => false,
				],
				'has_any_indicator' => false,
			];
		}

		// 1. Identifikujeme skupiny a jejich klíčové sloupce
		// Potřebujeme:
		// - Obsádka (VSTUP) -> Druh, Celk. hmotnost, Počet
		// - Přikrmování (VSTUP) -> Druh, Hmotnost
		// - Výlov (VÝSTUP) -> Druh, Celk. hmotnost, Počet
		// - Úhyn (VÝSTUP) -> Druh, Celk. hmotnost
		// - Odchyt (VÝSTUP) -> Druh, Celk. hmotnost, Počet

		$groupMappings = []; // [groupId => ['type' => 'stock'|'feed'|'harvest'|'death'|'catch', 'select_item' => id, 'weight_item' => id, 'count_item' => id]]

		foreach ($structure as $moduleId => $moduleData) {
			$moduleName = mb_strtolower(trim((string)$moduleData['info']->name));
			$isVstup = str_contains($moduleName, 'vstup');
			$isVystup = str_contains($moduleName, 'výstup') || str_contains($moduleName, 'vystup');

			foreach ($moduleData['groups'] as $groupId => $groupData) {
				$groupName = mb_strtolower(trim((string)$groupData['info']->name));
				
				$type = null;
				if ($isVstup && (str_contains($groupName, 'obsádka') || str_contains($groupName, 'obsadka'))) {
					$type = 'stock';
				} elseif ($isVstup && (str_contains($groupName, 'přikrm') || str_contains($groupName, 'prikrm') || str_contains($groupName, 'krmiv'))) {
					$type = 'feed';
				} elseif ($isVystup && (str_contains($groupName, 'výlov') || str_contains($groupName, 'vylov'))) {
					$type = 'harvest';
				} elseif ($isVystup && (str_contains($groupName, 'úhyn') || str_contains($groupName, 'uhyn'))) {
					$type = 'death';
				} elseif ($isVystup && (str_contains($groupName, 'odchyt'))) {
					$type = 'catch';
				}

				if ($type !== null) {
					$selectItemId = null;
					$weightItemId = null;
					$countItemId = null;

					foreach ($groupData['items'] as $item) {
						$itemName = mb_strtolower(trim((string)$item->name));
						if ($item->data_type === 'select') {
							$selectItemId = $item->id;
						} elseif (($item->ext === null || $item->ext == 0) && (str_contains($itemName, 'hmotnost') || str_contains($itemName, 'množství'))) {
							if (!str_contains($itemName, '/ha')) {
								$weightItemId = $item->id;
							}
						} elseif (($item->ext === null || $item->ext == 0) && (str_contains($itemName, 'počet') || str_contains($itemName, 'pocet') || str_contains($itemName, 'ks'))) {
							if (!str_contains($itemName, '/ha')) {
								$countItemId = $item->id;
							}
						}
					}

					$groupMappings[$groupId] = [
						'type' => $type,
						'select_item' => $selectItemId,
						'weight_item' => $weightItemId,
						'count_item' => $countItemId,
					];
				}
			}
		}

		// Inicializace mezisoučtů
		$gainVstupWeight = 0.0;
		$gainVystupWeight = 0.0;
		$hasGainData = false;

		$rkkFeedWeight = 0.0;
		$hasRkkFeedData = false;

		// Přežití: [speciesName => ['stock' => int/float, 'out' => int/float]]
		$survivalBySpecies = [];

		foreach ($pondRows as $row) {
			foreach ($groupMappings as $groupId => $info) {
				$selectCol = $info['select_item'] ? ('g' . $groupId . '_i' . $info['select_item']) : null;
				$weightCol = $info['weight_item'] ? ('g' . $groupId . '_i' . $info['weight_item']) : null;
				$countCol = $info['count_item'] ? ('g' . $groupId . '_i' . $info['count_item']) : null;

				$rawOption = $selectCol && isset($row->$selectCol) ? $row->$selectCol : null;
				if ($rawOption === null || $rawOption === '') {
					continue;
				}

				// Získání textového názvu vybrané položky
				$optionName = (string)$rawOption;
				if (is_numeric($rawOption) && isset($selectOptionsMap[$info['select_item']][(int)$rawOption])) {
					$optionName = $selectOptionsMap[$info['select_item']][(int)$rawOption];
				}

				$weight = $weightCol && isset($row->$weightCol) && is_numeric($row->$weightCol) ? (float)$row->$weightCol : 0.0;
				$count = $countCol && isset($row->$countCol) && is_numeric($row->$countCol) ? (float)$row->$countCol : 0.0;

				if ($weight == 0.0 && $count == 0.0) {
					continue;
				}

				// 1. Zpracování pro PŘÍRŮSTEK
				if (self::isGainCategory($optionName)) {
					if ($info['type'] === 'stock') {
						$gainVstupWeight += $weight;
						$hasGainData = true;
					} elseif (in_array($info['type'], ['harvest', 'death', 'catch'], true)) {
						$gainVystupWeight += $weight;
						$hasGainData = true;
					}
				}

				// 2. Zpracování pro PŘEŽITÍ
				$species = self::findSpeciesForCategory($optionName);
				if ($species !== null) {
					if (!isset($survivalBySpecies[$species])) {
						$survivalBySpecies[$species] = ['stock' => 0.0, 'out' => 0.0];
					}

					if ($info['type'] === 'stock') {
						$survivalBySpecies[$species]['stock'] += $count;
					} elseif (in_array($info['type'], ['harvest', 'catch'], true)) {
						$survivalBySpecies[$species]['out'] += $count;
					}
				}

				// 3. Zpracování pro RKK
				if ($info['type'] === 'feed' && self::isRkkFeed($optionName)) {
					$rkkFeedWeight += $weight;
					$hasRkkFeedData = true;
				}
			}
		}

		// Výsledný celkový přírůstek a přírůstek na hektar
		$totalGain = $gainVystupWeight - $gainVstupWeight;
		$gainPerHa = $pondArea > 0 ? ($totalGain / $pondArea) : 0.0;

		// Výsledné přežití podle druhů (pouze druhy se zadanou násadou > 0 ks)
		$speciesSurvivalResults = [];
		foreach ($survivalBySpecies as $speciesName => $counts) {
			if ($counts['stock'] > 0) {
				$survivalRate = ($counts['out'] / $counts['stock']) * 100.0;
				$speciesSurvivalResults[] = [
					'species' => $speciesName,
					'survival' => round($survivalRate, 1),
					'stock' => (int)round($counts['stock']),
					'out' => (int)round($counts['out']),
				];
			}
		}

		// Výsledné RKK
		$rkkValue = null;
		if ($hasRkkFeedData && $totalGain > 0) {
			$rkkValue = round($rkkFeedWeight / $totalGain, 1);
		}

		$isMultiYearCycle = count($cycleYears) > 1;
		$cycleLabel = $isMultiYearCycle ? (min($cycleYears) . ' – ' . max($cycleYears)) : null;

		return [
			'has_harvest' => true,
			'is_multi_year_cycle' => $isMultiYearCycle,
			'cycle_years' => $cycleYears,
			'cycle_label' => $cycleLabel,
			'gain' => [
				'total' => round($totalGain, 2),
				'per_ha' => round($gainPerHa, 2),
				'vstup' => round($gainVstupWeight, 2),
				'vystup' => round($gainVystupWeight, 2),
				'has_data' => $hasGainData,
			],
			'survival' => $speciesSurvivalResults,
			'rkk' => [
				'value' => $rkkValue,
				'feed_weight' => round($rkkFeedWeight, 2),
				'has_data' => $hasRkkFeedData,
			],
			'has_any_indicator' => $hasGainData || !empty($speciesSurvivalResults) || $hasRkkFeedData,
		];
	}
}
