<?php

declare(strict_types=1);

namespace App\Model;

use Dibi;
use Nette;

class DbRepository
{
	public function __construct(
		private Dibi\Connection $db,
		private ?Nette\Security\UserStorage $userStorage = null,
		private ?Nette\Http\IRequest $httpRequest = null,
	) {
	}

	public function getConnection(): Dibi\Connection
	{
		return $this->db;
	}

	/**
	 * Centrální metoda pro záznam do auditního logu.
	 * Automaticky doplní user_id, subject_id a ip_address z kontextu přihlášeného uživatele.
	 */
	public function logAudit(
		string $action,
		string $entityTable,
		?int $entityId = null,
		?array $oldValues = null,
		?array $newValues = null,
		?int $userId = null,
		?int $subjectId = null,
		?string $ipAddress = null
	): int {
		if ($userId === null && $this->userStorage !== null) {
			try {
				[$loggedIn, $identity] = $this->userStorage->getState();
				if ($loggedIn && $identity) {
					$userId = $identity->getId();
					if ($subjectId === null) {
						$data = $identity->getData();
						$subjectId = isset($data['subject_id']) ? (int)$data['subject_id'] : null;
					}
				}
			} catch (\Throwable) {
				// Bezpečné ignorování výjimky mimo session
			}
		}

		if ($ipAddress === null && $this->httpRequest !== null) {
			try {
				$ipAddress = $this->httpRequest->getRemoteAddress();
			} catch (\Throwable) {
				// Bezpečné ignorování výjimky
			}
		}

		return $this->insertAuditLog($action, $entityTable, $entityId, $oldValues, $newValues, $userId, $subjectId, $ipAddress);
	}

	/**
	 * Vrací aktivní rybníky s GPS souřadnicemi.
	 */
	public function findAllActiveWithCoordinates(array $userRoleIds, ?int $subjectId): array
	{
		$query = $this->db->select('id, name, osm_id, coordinates_gps, hydrological_number')
			->from('ubli_ponds')
			->where('deleted_at IS NULL')
			->where('coordinates_gps IS NOT NULL AND coordinates_gps != %s', '');

		$this->applyPondSecurity($query, $userRoleIds, $subjectId);

		return $query->fetchAll();
	}

	/**
	 * Vrací nejnovější měření pro všechny body, pivotovaná podle jednotek.
	 * Ideální místo pro budoucí implementaci omezení přístupu k datům.
	 */
	public function getLatestMeasurementsPivot(array $measurementUnitsMap, array $userRoleIds, ?int $subjectId): array
	{
		// 1. Sestavíme pivotovací část SELECT klauzule
		$selectClause = "m.point_id, m.point_name, m.point_source, m.pond_id, m.pond_name, m.measurement_time";
		foreach ($measurementUnitsMap as $pivotedColumnName => $originalUnitName) {
			$escapedUnitName = $this->db->getDriver()->escapeText($originalUnitName);
			$escapedColumnName = $this->db->getDriver()->escapeIdentifier($pivotedColumnName);
			$selectClause .= ", MAX(CASE WHEN m.unit_name = {$escapedUnitName} THEN m.value END) AS {$escapedColumnName}";
		}
		$selectExpression = new Dibi\Expression($selectClause);

		// 2. Subdotaz pro nalezení posledního času měření pro každý monitorovací profil
		$latestTimesSubquery = $this->db->select('m.point_id, MAX(m.measurement_time) as max_time')
			->from('ubli_measurements', 'm')
			->join('ubli_measurement_points', 'mp')->on('m.point_id = mp.id')
			->where('m.deleted_at IS NULL')
			->where('mp.deleted_at IS NULL')
			->groupBy('m.point_id');

		// 3. Základní dotaz pro surová data posledních měření
		$baseQuery = $this->db->select('mp.id as point_id, mp.name as point_name, mp.source as point_source, p.id as pond_id, p.name as pond_name, m.measurement_time, m.value, u.name as unit_name')
			->from('ubli_measurements', 'm')
			->join('ubli_measurement_points', 'mp')->on('m.point_id = mp.id')
			->innerJoin($latestTimesSubquery, 'latest')->on('m.point_id = latest.point_id AND m.measurement_time = latest.max_time')
			->leftJoin('ubli_ponds', 'p')->on('mp.pond_id = p.id')
			->leftJoin('ubli_catalogs', 'u')->on('m.unit_id = u.id');

		$this->applyPondSecurity($baseQuery, $userRoleIds, $subjectId, 'p');

		// 4. Finální pivotovací dotaz
		return $this->db->select($selectExpression)
			->from($baseQuery, 'm')
			->groupBy('m.point_id, m.point_name, m.point_source, m.pond_id, m.pond_name, m.measurement_time')
			->orderBy('m.measurement_time', 'DESC')
			->fetchAll();
	}

	/**
	 * Metody pro UserSettingsTrait
	 */
	public function getUserSettings(int $userId): ?string
	{
		return $this->db->select('settings')
			->from('ubli_contacts')
			->where('id = %i', $userId)
			->fetchSingle();
	}

	public function saveUserSettings(int $userId, ?string $settingsJson): void
	{
		$this->db->update('ubli_contacts', ['settings' => $settingsJson])
			->where('id = %i', $userId)
			->execute();
	}

	/**
	 * Metody pro MeasurementVisualizationTrait
	 */
	public function getMeasurementUnitsRaw(): array
	{
		return $this->db->select('id, name')
			->from('ubli_catalogs')
			->where('catalog_type = %s', 'measurement')
			->fetchPairs('name', 'name');
	}

	/**
	 * Metody pro MyAuthenticator
	 */
	public function findUserForAuthentication(string $email): ?Dibi\Row
	{
		return $this->db->select('id, name, password, roles, settings, subject_id')
			->from('ubli_contacts')
			->where('email = %s', $email)
			->where('deleted_at IS NULL')
			->fetch();
	}

	/**
	 * Metody pro DocumentsControl
	 */
	public function getDocumentTypes(): array
	{
		return $this->db->select('id, name')
			->from('ubli_catalogs')
			->where('catalog_type = %s', 'document')
			->fetchPairs('id', 'name');
	}

	public function findDocumentsByContext(string $module, int $parentId): array
	{
		return $this->db->select('d.*, c.name as document_type_name')
			->from('ubli_documents', 'd')
			->leftJoin('ubli_catalogs', 'c')->on('d.document_type_id = c.id')
			->where('d.module = %s', $module)
			->where('d.parent_id = %i', $parentId)
			->where('d.deleted_at IS NULL')
			->orderBy('d.created_at DESC')
			->fetchAll();
	}

	public function insertDocument(array $data): int
	{
		$this->db->insert('ubli_documents', $data)->execute();
		return $this->db->getInsertId();
	}

	public function findDocumentById(int $id): ?Dibi\Row
	{
		return $this->db->select('*')->from('ubli_documents')->where('id = %i', $id)->fetch();
	}

	public function softDeleteDocument(int $id): void
	{
		$this->db->update('ubli_documents', ['deleted_at' => new \DateTime()])
			->where('id = %i', $id)
			->execute();
	}
	
	public function deleteDocument(int $id): void
	{
		$this->db->delete('ubli_documents')->where('id = %i', $id)->execute();
	}
	
	public function bulkSoftDeleteDocuments(array $ids): int
	{
		if (empty($ids)) return 0;
		$this->db->update('ubli_documents', ['deleted_at' => new \DateTime()])
			->where('id IN %in', $ids)
			->execute();
		return $this->db->getAffectedRows();
	}
	
	public function forceDeleteDocument(int $id): void
	{
		$this->db->delete('ubli_documents')->where('id = %i', $id)->execute();
	}

	public function restoreDocument(int $id): void
	{
		$this->db->update('ubli_documents', ['deleted_at' => null])
			->where('id = %i', $id)
			->execute();
	}

	/**
	 * Vrací základní dotaz pro dokumenty s podporou filtrů.
	 */
	public function getDocumentsGridQuery(array $filters, array $filterConfig): Dibi\Fluent
	{
		$query = $this->db->select('d.*, c.name as document_type_name, p.name as pond_name')
			->from('ubli_documents', 'd')
			->leftJoin('ubli_catalogs', 'c')->on('d.document_type_id = c.id')
			->leftJoin('ubli_ponds', 'p')->on('d.parent_id = p.id')
			->where('d.deleted_at IS NULL');

		foreach ($filters as $key => $value) {
			if (empty($value) || !isset($filterConfig[$key])) continue;

			$config = $filterConfig[$key];
			$columnToFilter = $config['db_column'] ?? 'd.' . $key;
			if (is_array($value)) {
				$query->where('%n IN %in', $columnToFilter, $value);
			} else {
				$formattedValue = sprintf($config['db_format'], $value);
				$query->where('%n %sql %s', $columnToFilter, $config['db_operator'], $formattedValue);
			}
		}

		return $query;
	}

	/**
	 * Vrací všechny dokumenty (pro seznam dokumentů) se stránkováním a typem dokumentu.
	 */
	public function findAllDocuments(int $limit, int $offset, string $sortBy = 'd.created_at', string $sortDir = 'DESC'): array
	{
		return $this->db->select('d.*, c.name as document_type_name, p.name as pond_name')
			->from('ubli_documents', 'd')
			->leftJoin('ubli_catalogs', 'c')->on('d.document_type_id = c.id')
			->leftJoin('ubli_ponds', 'p')->on('d.parent_id = p.id')
			->where('d.deleted_at IS NULL')
			->orderBy('%n %sql', $sortBy, $sortDir)
			->limit($limit)
			->offset($offset)
			->fetchAll();
	}

	/**
	 * Vrací celkový počet všech dokumentů (pro paginaci).
	 */
	public function countAllDocuments(): int
	{
		return (int) $this->db->select('COUNT(*)')
			->from('ubli_documents')
			->where('deleted_at IS NULL')
			->fetchSingle();
	}

	/**
	 * Metody pro dokumenty - metadata sloupců
	 */
	public function getDocumentsColumnsMetadata(): array
	{
		return $this->db->query('
			SELECT COLUMN_NAME, COLUMN_COMMENT
			FROM INFORMATION_SCHEMA.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s
		', 'ubli_documents')->fetchPairs('COLUMN_NAME', 'COLUMN_COMMENT');
	}

	/**
	 * Metody pro ImportControl a transakce
	 */
	public function transaction(callable $callback): mixed
	{
		return $this->db->transaction($callback);
	}

	public function findAllPondsForPairs(array $userRoleIds, ?int $subjectId): array
	{
		$query = $this->db->select('id, name')
			->from('ubli_ponds')
			->where('deleted_at IS NULL');
		
		$this->applyPondSecurity($query, $userRoleIds, $subjectId);
		return $query->fetchPairs('id', 'name');
	}

	public function findMeasurementPointsForPairs(array $userRoleIds, ?int $subjectId): array
	{
		$query = $this->db->select('mp.id, mp.name')
			->from('ubli_measurement_points', 'mp')
			->leftJoin('ubli_ponds', 'p')->on('mp.pond_id = p.id')
			->where('mp.deleted_at IS NULL');
		
		$this->applyPondSecurity($query, $userRoleIds, $subjectId, 'p');
		return $query->orderBy('mp.name ASC')->fetchPairs('id', 'name');
	}

	public function findActiveCatalogPairsByType(string $type, string $referencingTable, string $referencingColumn): array
	{
		$query = $this->db->select('c.id')
			->from('ubli_catalogs', 'c')
			->innerJoin($referencingTable, 'ref')->on('c.id = ref.%n', $referencingColumn)
			->where('c.catalog_type = %s', $type)
			->where('c.deleted_at IS NULL');

		if ($referencingTable === 'ubli_ponds' || $referencingTable === 'ubli_documents' || $referencingTable === 'ubli_measurement_points' || $referencingTable === 'ubli_contacts') {
			$query->where('ref.deleted_at IS NULL');
		}

		if ($type === 'center') {
			$query->select('CONCAT(p.name, " > ", c.name) AS name')
				->leftJoin('ubli_catalogs', 'p')->on('c.parent_id = p.id');
		} elseif ($type === 'bastion') {
			$query->select('CONCAT(gp.name, " > ", p.name, " > ", c.name) AS name')
				->leftJoin('ubli_catalogs', 'p')->on('c.parent_id = p.id')
				->leftJoin('ubli_catalogs', 'gp')->on('p.parent_id = gp.id');
		} else {
			$query->select('c.name');
		}

		return $query->groupBy('c.id, c.name')->orderBy('name')->fetchPairs('id', 'name');
	}

	public function findPondsWithDocumentsForPairs(array $userRoleIds, ?int $subjectId): array
	{
		$query = $this->db->select('p.id, p.name')
			->from('ubli_ponds', 'p')
			->innerJoin('ubli_documents', 'd')->on('p.id = d.parent_id AND d.module = %s AND d.deleted_at IS NULL', 'pond')
			->where('p.deleted_at IS NULL');
		
		$this->applyPondSecurity($query, $userRoleIds, $subjectId, 'p');
		return $query->groupBy('p.id, p.name')->orderBy('p.name')->fetchPairs('id', 'name');
	}

	public function findPondsWithMeasurementsForPairs(array $userRoleIds, ?int $subjectId): array
	{
		$query = $this->db->select('p.id, p.name')
			->from('ubli_ponds', 'p')
			->innerJoin('ubli_measurement_points', 'mp')->on('p.id = mp.pond_id AND mp.deleted_at IS NULL')
			->innerJoin('ubli_measurements', 'm')->on('mp.id = m.point_id AND m.deleted_at IS NULL')
			->where('p.deleted_at IS NULL');
		
		$this->applyPondSecurity($query, $userRoleIds, $subjectId, 'p');
		return $query->groupBy('p.id, p.name')->orderBy('p.name')->fetchPairs('id', 'name');
	}

	public function findMeasurementPointsWithMeasurementsForPairs(array $userRoleIds, ?int $subjectId): array
	{
		$query = $this->db->select('mp.id, IF(mp.source IS NOT NULL AND mp.source != "", CONCAT(mp.name, " (", mp.source, ")"), mp.name) AS name')
			->from('ubli_measurement_points', 'mp')
			->innerJoin('ubli_measurements', 'm')->on('mp.id = m.point_id AND m.deleted_at IS NULL')
			->leftJoin('ubli_ponds', 'p')->on('mp.pond_id = p.id')
			->where('mp.deleted_at IS NULL');
		
		$this->applyPondSecurity($query, $userRoleIds, $subjectId, 'p');
		return $query->groupBy('mp.id, mp.name, mp.source')->orderBy('mp.name')->fetchPairs('id', 'name');
	}

	public function findPondsWithBalanceDataForPairs(array $userRoleIds, ?int $subjectId): array
	{
		$query = $this->db->select('p.id, p.name')
			->from('ubli_ponds', 'p')
			->innerJoin('ubli_balance_data', 'bd')->on('p.id = bd.pond_id')
			->where('p.deleted_at IS NULL');
		
		$this->applyPondSecurity($query, $userRoleIds, $subjectId, 'p');
		return $query->groupBy('p.id, p.name')->orderBy('p.name')->fetchPairs('id', 'name');
	}

	public function findActiveCatalogTypes(): array
	{
		return $this->db->select('DISTINCT catalog_type')
			->from('ubli_catalogs')
			->where('deleted_at IS NULL')
			->fetchPairs(null, 'catalog_type');
	}



	public function getMeasurementUnitsForImport(): array
	{
		return $this->db->fetchPairs('SELECT name, id FROM ubli_catalogs WHERE catalog_type = ?', 'measurement');
	}

	public function insertMeasurement(array $data): int
	{
		$this->db->insert('ubli_measurements', $data)->execute();
		$id = $this->db->getInsertId();
		$this->logAudit('INSERT', 'ubli_measurements', $id, null, $data);
		return $id;
	}

	public function findBalanceItemsWithGroups(): array
	{
		return $this->db->fetchAll('
            SELECT i.name, i.id as item_id, i.parent_id as group_id, i.data_type, g.name as group_name
            FROM ubli_catalogs i 
            JOIN ubli_catalogs g ON i.parent_id = g.id
            WHERE i.catalog_type = %s AND g.catalog_type = %s AND i.ext != 2
        ', 'balance_item', 'balance_group');
	}

	public function deleteBalanceData(int $pondId, array $years): void
	{
		$this->db->delete('ubli_balance_data')
			->where('pond_id = %i', $pondId)
			->where('year IN %in', $years)
			->execute();
		$this->logAudit('DELETE', 'ubli_balance_data', $pondId, null, ['years' => $years]);
	}

	public function insertBalanceData(array $data): void
	{
		$this->db->insert('ubli_balance_data', $data)->execute();
		$this->logAudit('INSERT', 'ubli_balance_data', (int)($data['pond_id'] ?? 0), null, [
			'year' => $data['year'] ?? null,
			'balance_group_id' => $data['balance_group_id'] ?? null,
			'balance_item_id' => $data['balance_item_id'] ?? null,
			'row_index' => $data['row_index'] ?? null,
			'value' => $data['value'] ?? null,
		]);
	}

	/**
	 * Vrací seznam unikátních měrných jednotek, pro které existují měření.
	 */
	public function findDistinctMeasurementUnits(?int $pondId): array
	{
		$query = $this->db->select('DISTINCT u.id, u.name')
			->from('ubli_measurements', 'm')
			->join('ubli_catalogs', 'u')->on('m.unit_id = u.id')
			->where('m.deleted_at IS NULL');

		if ($pondId !== null) {
			$query->join('ubli_measurement_points', 'mp')->on('m.point_id = mp.id')
				->where('mp.pond_id = %i', $pondId);
		}

		return $query->fetchPairs('id', 'name');
	}

	/**
	 * Vrací název měrné jednotky podle jejího ID.
	 */
	public function findMeasurementUnitName(int $id): ?string
	{
		return $this->db->select('name')->from('ubli_catalogs')->where('id = %i', $id)->fetchSingle();
	}

	public function findAllActivePondsForSelect(array $userRoleIds, ?int $subjectId): array
	{
		$query = $this->db->select('id, name')
			->from('ubli_ponds')
			->where('deleted_at IS NULL')
			->orderBy('name');
		
		$this->applyPondSecurity($query, $userRoleIds, $subjectId);
		return $query->fetchPairs('id', 'name');
	}

	public function findMeasurementPointsByPondId(int $pondId): array
	{
		return $this->db->fetchPairs('SELECT id, name FROM ubli_measurement_points WHERE pond_id = %i AND deleted_at IS NULL ORDER BY name', $pondId);
	}

	public function findAllMeasurementPointsWithPondNames(): array
	{
		return $this->db->fetchAll('
			SELECT mp.id, mp.name, mp.source, mp.pond_id, p.name as pond_name
			FROM ubli_measurement_points mp
			LEFT JOIN ubli_ponds p ON mp.pond_id = p.id
			WHERE mp.deleted_at IS NULL
			ORDER BY p.name, mp.name
		');
	}

	public function findMeasurementPointIdsByPondIds(array $pondIds): array
	{
		if (empty($pondIds)) return [];
		return $this->db->fetchPairs('
			SELECT id, id
			FROM ubli_measurement_points
			WHERE pond_id IN %in AND deleted_at IS NULL', $pondIds
		);
	}

	public function findPondOsmId(int $pondId): ?string
	{
		$val = $this->db->fetchSingle('SELECT osm_id FROM ubli_ponds WHERE id = %i', $pondId);
		return $val !== null && $val !== false ? (string) $val : null;
	}

	public function findPondOsmIdsForMap(int $limit): array
	{
		return $this->db->fetchPairs('SELECT id, osm_id FROM ubli_ponds WHERE osm_id IS NOT NULL AND osm_id != "" AND deleted_at IS NULL LIMIT %i', $limit);
	}

	/**
	 * Vrátí minimální a maximální datum měření pro jednotlivé body, rybníky a celkově.
	 *
	 * @return array{points: array<string, array{min: string, max: string}>, ponds: array<string, array{min: string, max: string}>, global: array{min: ?string, max: ?string}}
	 */
	public function findMeasurementDateRanges(): array
	{
		$rows = $this->db->fetchAll('
			SELECT 
				mp.id AS point_id,
				mp.pond_id,
				DATE_FORMAT(MIN(m.measurement_time), "%Y-%m-%d") AS min_date,
				DATE_FORMAT(MAX(m.measurement_time), "%Y-%m-%d") AS max_date
			FROM ubli_measurements m
			JOIN ubli_measurement_points mp ON m.point_id = mp.id AND mp.deleted_at IS NULL
			WHERE m.deleted_at IS NULL AND m.measurement_time IS NOT NULL
			GROUP BY mp.id, mp.pond_id
		');

		$points = [];
		$ponds = [];
		$globalMin = null;
		$globalMax = null;

		foreach ($rows as $row) {
			$min = $row->min_date ? (string)$row->min_date : null;
			$max = $row->max_date ? (string)$row->max_date : null;
			if (!$min || !$max) {
				continue;
			}

			$points[(string)$row->point_id] = ['min' => $min, 'max' => $max];

			if (!empty($row->pond_id)) {
				$pId = (string)$row->pond_id;
				if (!isset($ponds[$pId])) {
					$ponds[$pId] = ['min' => $min, 'max' => $max];
				} else {
					if ($min < $ponds[$pId]['min']) {
						$ponds[$pId]['min'] = $min;
					}
					if ($max > $ponds[$pId]['max']) {
						$ponds[$pId]['max'] = $max;
					}
				}
			}

			if ($globalMin === null || $min < $globalMin) {
				$globalMin = $min;
			}
			if ($globalMax === null || $max > $globalMax) {
				$globalMax = $max;
			}
		}

		return [
			'points' => $points,
			'ponds' => $ponds,
			'global' => ['min' => $globalMin, 'max' => $globalMax],
		];
	}

	public function getMeasurementDataForPoint(int $pointId, int $unitId, \DateTimeInterface $dateStart, \DateTimeInterface $dateEnd): array
	{
		return $this->db->select('measurement_time, value')
			->from('ubli_measurements')
			->where('point_id = %i', $pointId)
			->where('unit_id = %i', $unitId)
			->where('measurement_time >= %s', $dateStart->format('Y-m-d H:i:s'))
			->where('measurement_time <= %s', $dateEnd->format('Y-m-d H:i:s'))
			->where('deleted_at IS NULL')
			->orderBy('measurement_time ASC')
			->fetchAll();
	}

	public function findPointMetricsMap(): array
	{
		$rows = $this->db->select('m.point_id, GROUP_CONCAT(DISTINCT m.unit_id) as unit_ids')
			->from('ubli_measurements', 'm')
			->where('m.deleted_at IS NULL')
			->groupBy('m.point_id')
			->fetchAll();

		$map = [];
		foreach ($rows as $row) {
			$unitIds = array_filter(explode(',', (string)$row->unit_ids), 'is_numeric');
			$map[(string)$row->point_id] = array_map(fn($id) => 'db_' . $id, $unitIds);
		}
		return $map;
	}

	public function findMeasurementPointsByIds(array $pointIds): array
	{
		if (empty($pointIds)) return [];
		return $this->db->fetchAll('SELECT id, name, source FROM ubli_measurement_points WHERE id IN %in', $pointIds);
	}

	public function findPondsByIds(array $pondIds): array
	{
		if (empty($pondIds)) return [];
		return $this->db->fetchAll('SELECT id, name, osm_id FROM ubli_ponds WHERE id IN %in', $pondIds);
	}

	public function getMeasurementDataForPond(int $pondId, int $unitId, \DateTimeInterface $dateStart, \DateTimeInterface $dateEnd): array
	{
		return $this->db->select('m.measurement_time, m.value')
			->from('ubli_measurements', 'm')
			->join('ubli_measurement_points', 'mp')->on('m.point_id = mp.id')
			->where('mp.pond_id = %i', $pondId)
			->where('m.unit_id = %i', $unitId)
			->where('m.measurement_time >= %s', $dateStart->format('Y-m-d H:i:s'))
			->where('m.measurement_time <= %s', $dateEnd->format('Y-m-d H:i:s'))
			->where('m.deleted_at IS NULL')
			->orderBy('m.measurement_time ASC')
			->fetchAll();
	}

	/**
	 * Načte měření pro více rybníků a/nebo měřicích bodů pro export.
	 */
	public function getMeasurementDataForExport(array $pondIds, array $pointIds, array $unitIds, \DateTimeInterface $dateStart, \DateTimeInterface $dateEnd): array
	{
		if (empty($pondIds) && empty($pointIds)) {
			return [];
		}
		if (empty($unitIds)) {
			return [];
		}

		$query = $this->db->select('m.measurement_time, m.value, m.point_id, m.unit_id, mp.name AS point_name, mp.source AS point_source, mp.pond_id, p.name AS pond_name, u.name AS unit_name')
			->from('ubli_measurements', 'm')
			->join('ubli_measurement_points', 'mp')->on('m.point_id = mp.id')
			->join('ubli_ponds', 'p')->on('mp.pond_id = p.id')
			->join('ubli_catalogs', 'u')->on('m.unit_id = u.id')
			->where('m.unit_id IN %in', $unitIds)
			->where('m.measurement_time >= %s', $dateStart->format('Y-m-d H:i:s'))
			->where('m.measurement_time <= %s', $dateEnd->format('Y-m-d H:i:s'))
			->where('m.deleted_at IS NULL')
			->where('mp.deleted_at IS NULL')
			->where('p.deleted_at IS NULL');

		if (!empty($pointIds)) {
			$query->where('m.point_id IN %in', $pointIds);
		} else {
			$query->where('mp.pond_id IN %in', $pondIds);
		}

		return $query->orderBy('p.name ASC, mp.name ASC, m.measurement_time ASC')
			->fetchAll();
	}


	public function findRolesByIds(array $roleIds): array
	{
		if (empty($roleIds)) {
			return [];
		}
		return $this->db->select('*')->from('ubli_roles')
			->where('id IN %in', $roleIds)
			->fetchAll();
	}

	public function findPondById(int $id): ?Dibi\Row
	{
		return $this->db->select('*')->from('ubli_ponds')->where('id = %i', $id)->fetch();
	}

	/**
	 * Metody pro BalancePresenter
	 */
	public function findCatalogsByType(string $type, ?int $parentId = null): array
	{
		$query = $this->db->select('*')
			->from('ubli_catalogs')
			->where('catalog_type = %s', $type)
			->where('deleted_at IS NULL');

		if ($parentId !== null) {
			$query->where('parent_id = %i', $parentId);
		}

		return $query->orderBy('id ASC')->fetchAll();
	}

	public function findBalanceGroupsAndItems(): array
	{
		return $this->db->select('g.id as group_id, g.name as group_name, i.id as item_id, i.name as item_name')
			->from('ubli_catalogs', 'g')
			->join('ubli_catalogs', 'i')->on('i.parent_id = g.id')
			->where('g.catalog_type = %s', 'balance_group')
			->where('i.catalog_type = %s', 'balance_item')
			->where('g.deleted_at IS NULL AND i.deleted_at IS NULL')
			->orderBy('g.id, i.id')
			->fetchAll();
	}

	public function findBalanceModulesAndGroups(): array
	{
		return $this->db->select('id, name, parent_id, catalog_type')
			->from('ubli_catalogs')
			->where('catalog_type IN %in', ['balance_module', 'balance_group'])
			->where('deleted_at IS NULL')
			->orderBy('catalog_type DESC, id ASC')
			->fetchAll();
	}

	/**
	 * Sestaví SUM(CASE...) výraz pro pivotování bilancí.
	 */
	public function getBalancePivotExpression(array $visibleItems, array $textItemIds = [], bool $aggregateByPondOnly = false): Dibi\Expression
	{
		$selectClause = 'p.name as pond_name, p.id as pond_id, p.area_pond as pond_area';
		if (!$aggregateByPondOnly) {
			$selectClause .= ', bd.row_index';
		}

		foreach ($visibleItems as $columnKey => $columnLabel) {
			if ($columnKey === 'pond_name') continue;
			if (preg_match('/g(\d+)_i(\d+)/', $columnKey, $matches)) {
				$groupId = (int) $matches[1];
				$itemId = (int) $matches[2];
				
				$escapedColumnKey = $this->db->getDriver()->escapeIdentifier($columnKey);
				
				if (in_array($itemId, $textItemIds)) {
					$selectClause .= ", GROUP_CONCAT(DISTINCT CASE WHEN bd.balance_item_id = {$itemId} AND bd.balance_group_id = {$groupId} THEN bd.value END SEPARATOR ', ') AS {$escapedColumnKey}";
				} else {
					$selectClause .= ", SUM(CASE WHEN bd.balance_item_id = {$itemId} AND bd.balance_group_id = {$groupId} THEN CAST(bd.value AS DECIMAL(15,4)) ELSE 0 END) AS {$escapedColumnKey}";
				}
			}
		}

		return new Dibi\Expression($selectClause);
	}

	public function getBalanceGridQuery(int $year, Dibi\Expression $select, bool $aggregateByPondOnly = false): Dibi\Fluent
	{
		return $this->db->select($select)
			->from('ubli_ponds', 'p')
			->join('ubli_balance_data', 'bd')->on('p.id = bd.pond_id AND bd.year = %i', $year)
			->where('p.deleted_at IS NULL')
			->groupBy('p.id, p.name' . ($aggregateByPondOnly ? '' : ', bd.row_index'));
	}

	public function deleteBalanceDataSingleYear(int $pondId, int $year): void
	{
		$this->db->delete('ubli_balance_data')
			->where('pond_id = %i', $pondId)
			->where('year = %i', $year)
			->execute();
	}

	public function findBalanceDataRows(int $pondId, int $year): array
	{
		return $this->db->select('*')
			->from('ubli_balance_data')
			->where('pond_id = %i', $pondId)
			->where('year = %i', $year)
			->fetchAll();
	}

	/**
	 * Zjistí, zda měl rybník v daném roce evidovaný výlov (hmotnost > 0 nebo počet > 0).
	 */
	public function hasPondHarvestInYear(int $pondId, int $year): bool
	{
		$rows = $this->db->fetchAll('
			SELECT bd.value
			FROM ubli_balance_data bd
			JOIN ubli_catalogs g ON bd.balance_group_id = g.id
			JOIN ubli_catalogs i ON bd.balance_item_id = i.id
			WHERE bd.pond_id = %i
			  AND bd.year = %i
			  AND g.catalog_type = "balance_group"
			  AND (LOWER(g.name) LIKE "%výlov%" OR LOWER(g.name) LIKE "%vylov%")
			  AND (i.ext IS NULL OR i.ext = 0)
			  AND (
				  LOWER(i.name) LIKE "%hmotnost%" 
				  OR LOWER(i.name) LIKE "%množství%" 
				  OR LOWER(i.name) LIKE "%počet%" 
				  OR LOWER(i.name) LIKE "%pocet%"
			  )
		', $pondId, $year);

		foreach ($rows as $row) {
			$val = str_replace([' ', ','], ['', '.'], trim((string)$row->value));
			if (is_numeric($val) && (float)$val > 0.001) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Zjistí, zda pro daný rybník existují jakákoliv bilanční data v zadaném roce.
	 */
	public function hasPondBalanceDataInYear(int $pondId, int $year): bool
	{
		return (bool)$this->db->select('1')
			->from('ubli_balance_data')
			->where('pond_id = %i AND year = %i', $pondId, $year)
			->fetchSingle();
	}

	/**
	 * Vyhledá předchozí roky bez výlovu, které tvoří víceletý cyklus zakončený aktuálním rokem.
	 * Hledá zpětně od ($currentYear - 1). Pro každý rok zkontroluje, zda má data a zda v něm byl výlov.
	 * Pokud výlov nebyl, rok se zařadí do cyklu. Jakmile narazí na rok s výlovem (nebo rok bez dat), cyklus končí.
	 *
	 * @return int[] Seřazené roky bez výlovu, např. [2023, 2024]
	 */
	public function findUnharvestedCycleYears(int $pondId, int $currentYear, int $maxYearsBack = 10): array
	{
		if (!$this->hasPondHarvestInYear($pondId, $currentYear)) {
			return [];
		}

		$unharvestedYears = [];
		for ($y = $currentYear - 1; $y >= $currentYear - $maxYearsBack; $y--) {
			if (!$this->hasPondBalanceDataInYear($pondId, $y)) {
				break;
			}

			if ($this->hasPondHarvestInYear($pondId, $y)) {
				break;
			}

			$unharvestedYears[] = $y;
		}

		sort($unharvestedYears);
		return $unharvestedYears;
	}

	public function getParentId(int $id): ?int
	{
		return $this->db->select('parent_id')->from('ubli_catalogs')->where('id = %i', $id)->fetchSingle();
	}

	/**
	 * Pomocná metoda pro escapování identifikátorů (potřeba pro dynamické SQL v presenteru)
	 */
	public function escapeIdentifier(string $ident): string
	{
		return $this->db->getDriver()->escapeIdentifier($ident);
	}

	public const FISH_SELECT_ITEM_IDS = [13318, 13331, 13339, 13346];
	public const FISH_GROUP_IDS = [13298, 13300, 13301, 13302];
	public const CANONICAL_FISH_GROUP_ID = 13298;
	public const CANONICAL_FISH_CONSTANT_ITEM_ID = 13321;
	public const REDUNDANT_FISH_CONSTANT_ITEM_IDS = [13334, 13342, 13349];

	/**
	 * Načte dvojice (id => název) z číselníku pro konkrétního rodiče.
	 * Pro rybí položky (Obsádka, Výlov, Úhyn, Odchyt) vrací sdílený číselník fish_species.
	 */
	public function findCatalogPairs(int $parentId): array
	{
		if (in_array($parentId, self::FISH_SELECT_ITEM_IDS, true)) {
			$fishPairs = $this->db->select('id, name')
				->from('ubli_catalogs')
				->where('catalog_type = %s', 'fish_species')
				->where('deleted_at IS NULL')
				->orderBy('id ASC')
				->fetchPairs('id', 'name');
			if (!empty($fishPairs)) {
				return $fishPairs;
			}
		}

		return $this->db->select('id, name')
			->from('ubli_catalogs')
			->where('parent_id = %i', $parentId)
			->where('deleted_at IS NULL')
			->fetchPairs('id', 'name');
	}

	/**
	 * Zkontroluje, zda je uživatel přiřazen k danému rybníku (přes JSON v poli contacts).
	 */
	public function isUserAssignedToPond(int $userId, int $pondId): bool
	{
		$contactsJson = $this->db->select('contacts')
			->from('ubli_ponds')
			->where('id = %i', $pondId)
			->fetchSingle();

		if (!$contactsJson) return false;

		$assignedContacts = \Nette\Utils\Json::decode($contactsJson, \Nette\Utils\Json::FORCE_ARRAY);
		return (bool) array_filter($assignedContacts, fn($c) => isset($c['contact']) && (int)$c['contact'] === $userId);
	}

	/**
	 * Zkontroluje, zda daný rybník spadá do gesce subjektu.
	 */
	public function isPondInSubject(int $pondId, int $subjectId): bool
	{
		$subject = $this->findCatalogById($subjectId);
		if (!$subject) return false;

		$query = $this->db->select('1')->from('ubli_ponds')->where('id = %i AND deleted_at IS NULL', $pondId);
		switch ($subject->catalog_type) {
			case 'economic_entity':
				$query->where('economic_entity = %i', $subjectId);
				break;
			case 'center':
				$query->where('center = %i', $subjectId);
				break;
			case 'bastion':
				$query->where('bastion = %i', $subjectId);
				break;
			case 'orp':
				$query->where('orp = %i', $subjectId);
				break;
			case 'region':
				$query->where('region = %i', $subjectId);
				break;
			case 'manager':
				$query->where('catchment = %i OR JSON_CONTAINS(watercourse, %s, %s)', $subjectId, (string)$subjectId, '$');
				break;
			default:
				return false;
		}
		return (bool) $query->fetchSingle();
	}

	/**
	 * Vrací základní dotaz pro rybníky s aplikovanými filtry.
	 */
	public function getPondsGridQuery(array $filters, array $filterConfig): Dibi\Fluent
	{
		$query = $this->db->select('*')
			->from('ubli_ponds')
			->where('deleted_at IS NULL');

		foreach ($filters as $key => $value) {
			if ($value === '' || $value === null || $value === [] || !isset($filterConfig[$key])) continue;

			$config = $filterConfig[$key];
			if ($key === 'cadastral' || $key === 'watercourse') {
				$values = is_array($value) ? $value : [$value];
				$jsonConds = [];
				foreach ($values as $val) {
					if ($val === '' || $val === null) continue;
					$valStr = (string)$val;
					$valInt = (int)$val;
					$jsonConds[] = $this->db->translate('(JSON_VALID(%n) AND (JSON_CONTAINS(%n, %s) OR JSON_CONTAINS(%n, %s))) OR %n = %s', $key, $key, (string)$valInt, $key, '"' . $valStr . '"', $key, $valStr);
				}
				if (!empty($jsonConds)) {
					$query->where('%sql', implode(' OR ', $jsonConds));
				}
			} elseif (is_array($value)) {
				$filtered = array_values(array_filter($value, fn($v) => $v !== '' && $v !== null));
				if (!empty($filtered)) {
					$query->where('%n IN %in', $key, $filtered);
				}
			} else {
				$operator = $config['db_operator'] ?? '=';
				$format = $config['db_format'] ?? '%s';
				$cleanNum = str_replace(',', '.', (string)$value);

				if (is_numeric($cleanNum) && in_array($operator, ['>=', '<=', '>', '<', '='], true) && ($format === '%f' || $format === '%d' || in_array($key, ['area_pond', 'volume', 'altitude', 'area_flood'], true))) {
					$query->where('%n %sql %f', $key, $operator, (float)$cleanNum);
				} elseif ($operator === 'LIKE') {
					$formattedValue = sprintf($format, $value);
					$query->where('%n LIKE %s', $key, $formattedValue);
				} else {
					$formattedValue = sprintf($format, $value);
					$query->where('%n %sql %s', $key, $operator, $formattedValue);
				}
			}
		}

		return $query;
	}

	/**
	 * Vrací názvy číselníků pro seznam ID (např. pro katastrální území).
	 */
	public function findCatalogNames(string $type, array $ids): array
	{
		if (empty($ids)) return [];
		return $this->db->select('id, name')
			->from('ubli_catalogs')
			->where('catalog_type = %s', $type)
			->where('id IN %in', array_unique($ids))
			->fetchPairs('id', 'name');
	}

	/**
	 * Vrací OSM ID a názvy pro mapu na základě seznamu ID.
	 */
	public function findPondsOsmData(array $ids): array
	{
		if (empty($ids)) return [];
		return $this->db->select('osm_id, name')
			->from('ubli_ponds')
			->where('id IN %in', $ids)
			->where('osm_id IS NOT NULL AND osm_id != %s', '')
			->orderBy('name ASC')
			->fetchAll();
	}

	/**
	 * Vrací metadata sloupců z informačního schématu (pro automatické labely a filtry).
	 */
	public function getColumnsMetadata(string $tableName): array
	{
		return $this->db->query('
            SELECT COLUMN_NAME, COLUMN_COMMENT
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s
        ', $tableName)->fetchPairs('COLUMN_NAME', 'COLUMN_COMMENT');
	}

	public function insertPond(array $data): int
	{
		$this->db->insert('ubli_ponds', $data)->execute();
		$id = $this->db->getInsertId();
		$this->logAudit('INSERT', 'ubli_ponds', $id, null, $data);
		return $id;
	}

	public function updatePond(int $id, array $data): void
	{
		$old = $this->findPondById($id)?->toArray();
		$this->db->update('ubli_ponds', $data)->where('id = %i', $id)->execute();
		$this->logAudit('UPDATE', 'ubli_ponds', $id, $old, $data);
	}

	public function softDeletePond(int $id): void
	{
		$this->db->update('ubli_ponds', ['deleted_at' => new \DateTime()])
			->where('id = %i', $id)
			->execute();
		$this->logAudit('DELETE', 'ubli_ponds', $id);
	}

	public function bulkSoftDeletePonds(array $ids): int
	{
		if (empty($ids)) return 0;
		$this->db->update('ubli_ponds', ['deleted_at' => new \DateTime()])
			->where('id IN %in', $ids)
			->execute();
		$count = $this->db->getAffectedRows();
		foreach ($ids as $id) {
			$this->logAudit('DELETE', 'ubli_ponds', (int)$id);
		}
		return $count;
	}

	/**
	 * Vrací monitorovací profily rybníka pro zobrazení na mapě.
	 */
	public function findMeasurementPointsForMap(?int $pondId = null, ?int $type = null, ?array $userRoleIds = null, ?int $subjectId = null): array
	{
		$query = $this->db->select('mp.id, mp.name, mp.source, mp.coordinates_gps, mp.type, mp.pond_id, MIN(m.measurement_time) AS min_time, MAX(m.measurement_time) AS max_time, GROUP_CONCAT(DISTINCT u.name ORDER BY u.name SEPARATOR ", ") AS variables, GROUP_CONCAT(DISTINCT m.unit_id ORDER BY u.name SEPARATOR ",") AS unit_ids')
			->from('ubli_measurement_points', 'mp')
			->leftJoin('ubli_measurements', 'm')->on('m.point_id = mp.id AND m.deleted_at IS NULL')
			->leftJoin('ubli_catalogs', 'u')->on('m.unit_id = u.id')
			->where('mp.coordinates_gps IS NOT NULL AND mp.coordinates_gps != ""')
			->where('mp.deleted_at IS NULL');

		if ($pondId !== null) {
			$query->where('mp.pond_id = %i', $pondId);
		}
		if ($type !== null) {
			$query->where('mp.type = %i', $type);
		}

		if ($pondId === null && $userRoleIds !== null) {
			$query->leftJoin('ubli_ponds', 'p')->on('mp.pond_id = p.id');
			$this->applyPondSecurity($query, $userRoleIds, $subjectId, 'p');
		}

		$query->groupBy('mp.id');

		return $query->fetchAll();
	}

	public function findRolesAccessPolicies(array $roleIds): array
	{
		if (empty($roleIds)) return [];
		return $this->db->select('access_policies')
			->from('ubli_roles')
			->where('id IN %in', $roleIds)
			->fetchAll();
	}

	/**
	 * Centrální metoda pro aplikaci bezpečnostních filtrů na rybníky.
	 */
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

	/**
	 * Načte dvojice (id => název) z číselníku pro konkrétní typ.
	 */
	public function findAllCatalogPairsByType(string $type): array
	{
		$query = $this->db->select('c.id')
			->from('ubli_catalogs', 'c')
			->where('c.catalog_type = %s', $type)
			->where('c.deleted_at IS NULL');

		if ($type === 'center') {
			$query->select('CONCAT(p.name, " > ", c.name) AS name')
				->leftJoin('ubli_catalogs', 'p')->on('c.parent_id = p.id');
		} elseif ($type === 'bastion') {
			$query->select('CONCAT(gp.name, " > ", p.name, " > ", c.name) AS name')
				->leftJoin('ubli_catalogs', 'p')->on('c.parent_id = p.id')
				->leftJoin('ubli_catalogs', 'gp')->on('p.parent_id = gp.id');
		} else {
			$query->select('c.name');
		}

		return $query->orderBy('name')->fetchPairs('id', 'name');
	}

	/**
	 * Vrací historii měření pro konkrétní rybník, pivotovanou podle jednotek.
	 */
	public function getPondMeasurementHistoryPivot(int $pondId, array $measurementUnitsMap): array
	{
		$selectClause = "m.measurement_time";
		foreach ($measurementUnitsMap as $pivotedColumnName => $originalUnitName) {
			$escapedUnitName = $this->db->getDriver()->escapeText($originalUnitName);
			$escapedColumnName = $this->db->getDriver()->escapeIdentifier($pivotedColumnName);
			$selectClause .= ", MAX(CASE WHEN m.unit_name = {$escapedUnitName} THEN m.value END) AS {$escapedColumnName}";
		}
		$selectExpression = new Dibi\Expression($selectClause);

		$baseQuery = $this->db->select('m.measurement_time, m.value, u.name as unit_name')
			->from('ubli_measurements', 'm')
			->join('ubli_measurement_points', 'mp')->on('m.point_id = mp.id')
			->leftJoin('ubli_catalogs', 'u')->on('m.unit_id = u.id')
			->where('mp.pond_id = %i', $pondId)
			->where('m.deleted_at IS NULL');

		return $this->db->select($selectExpression)
			->from($baseQuery, 'm')
			->groupBy('m.measurement_time')
			->orderBy('m.measurement_time', 'DESC')
			->fetchAll();
	}

	/**
	 * Vrací chronologickou historii jednotlivých měření pro konkrétní rybník.
	 */
	public function getPondMeasurementHistory(int $pondId): array
	{
		return $this->db->select('m.id, m.measurement_time, m.value, m.point_id, mp.name AS point_name, mp.source AS point_source, u.id AS unit_id, u.name AS unit_name')
			->from('ubli_measurements', 'm')
			->join('ubli_measurement_points', 'mp')->on('m.point_id = mp.id')
			->leftJoin('ubli_catalogs', 'u')->on('m.unit_id = u.id')
			->where('mp.pond_id = %i', $pondId)
			->where('m.deleted_at IS NULL')
			->where('mp.deleted_at IS NULL')
			->orderBy('m.measurement_time DESC, mp.name ASC, u.name ASC')
			->fetchAll();
	}

	/**
	 * Vrací základní dotaz pro číselníky včetně názvů rodičů a prarodičů.
	 */
	public function getCatalogsGridQuery(array $filters, array $filterConfig): Dibi\Fluent
	{
		$query = $this->db->select('c.*')
			->select('CONCAT(p.name, IF(gp.name IS NOT NULL, CONCAT(" (", gp.name, ")"), ""))')->as('parent_name')
			->from('ubli_catalogs', 'c')
			->leftJoin('ubli_catalogs', 'p')->on('c.parent_id = p.id')
			->leftJoin('ubli_catalogs', 'gp')->on('p.parent_id = gp.id')
			->where('c.deleted_at IS NULL');

		foreach ($filters as $key => $value) {
			if (empty($value) || !isset($filterConfig[$key])) {
				continue;
			}

			$config = $filterConfig[$key];
			$columnToFilter = $config['db_column'] ?? 'c.' . $key;

			if (is_array($value)) {
				$cleanValues = array_filter($value, fn($v) => $v !== '' && $v !== null);
				if (!empty($cleanValues)) {
					$query->where('%n IN %in', $columnToFilter, $cleanValues);
				}
			} else {
				$formattedValue = sprintf($config['db_format'], $value);
				$query->where('%n %sql %s', $columnToFilter, $config['db_operator'], $formattedValue);
			}
		}

		return $query;
	}

	/**
	 * Načte potenciální rodiče pro daný typ číselníku (včetně názvu jejich rodiče pro kontext).
	 */
	public function findPotentialParents(string $parentType): array
	{
		return $this->db->select('c.id')
			->select('CONCAT(c.name, IF(p.name IS NOT NULL, CONCAT(" (", p.name, ")"), ""))')->as('name')
			->from('ubli_catalogs', 'c')
			->leftJoin('ubli_catalogs', 'p')->on('c.parent_id = p.id')
			->where('c.catalog_type = %s', $parentType)
			->where('c.deleted_at IS NULL')
			->orderBy('c.name')
			->fetchPairs('id', 'name');
	}

	public function findCatalogById(int $id): ?Dibi\Row
	{
		return $this->db->select('*')->from('ubli_catalogs')->where('id = %i', $id)->fetch();
	}

	public function insertCatalog(array $data): int
	{
		$this->db->insert('ubli_catalogs', $data)->execute();
		$id = $this->db->getInsertId();
		$this->logAudit('INSERT', 'ubli_catalogs', $id, null, $data);
		return $id;
	}

	public function updateCatalog(int $id, array $data): void
	{
		$old = $this->findCatalogById($id)?->toArray();
		$this->db->update('ubli_catalogs', $data)->where('id = %i', $id)->execute();
		$this->logAudit('UPDATE', 'ubli_catalogs', $id, $old, $data);
	}

	public function softDeleteCatalog(int $id): void
	{
		$this->db->update('ubli_catalogs', ['deleted_at' => new \DateTime()])
			->where('id = %i', $id)
			->execute();
		$this->logAudit('DELETE', 'ubli_catalogs', $id);
	}

	public function bulkSoftDeleteCatalogs(array $ids): void
	{
		if (empty($ids)) return;
		$this->db->update('ubli_catalogs', ['deleted_at' => new \DateTime()])
			->where('id IN %in', $ids)
			->execute();
		foreach ($ids as $id) {
			$this->logAudit('DELETE', 'ubli_catalogs', (int)$id);
		}
	}

	/**
	 * Sestaví SQL výraz pro CASE řazení typů číselníků.
	 */
	public function getCatalogTypeOrderExpression(array $catalogTypes): string
	{
		$cases = [];
		foreach ($catalogTypes as $key => $label) {
			$cases[] = "WHEN '{$key}' THEN " . $this->db->getDriver()->escapeText($label);
		}
		return "CASE c.catalog_type " . implode(' ', $cases) . " END";
	}

	/**
	 * Metody pro TrashPresenter
	 */
	private function buildTrashUnionQuery(array $trashConfig): array
	{
		$sqlParts = [];
		$sqlArgs = [];
		foreach ($trashConfig as $table => $config) {
			if ($table === 'ubli_measurements') {
				$sql = "SELECT id, CONCAT('Měření #', id) COLLATE utf8mb4_unicode_ci AS name, deleted_at, %s AS type FROM %n WHERE deleted_at IS NOT NULL";
				$sqlParts[] = "($sql)";
				$sqlArgs[] = $config['label'];
				$sqlArgs[] = $table;
			} else {
				$sql = 'SELECT id, %n COLLATE utf8mb4_unicode_ci AS name, deleted_at, %s AS type FROM %n WHERE deleted_at IS NOT NULL';
				$sqlParts[] = "($sql)";
				$sqlArgs[] = $config['name_column'];
				$sqlArgs[] = $config['label'];
				$sqlArgs[] = $table;
			}
		}
		return [implode(' UNION ALL ', $sqlParts), $sqlArgs];
	}

	public function getTrashedItemsCount(array $trashConfig): int
	{
		[$unionSql, $args] = $this->buildTrashUnionQuery($trashConfig);
		$countSql = "SELECT COUNT(*) FROM ($unionSql) as subquery";
		return (int) $this->db->query($countSql, ...$args)->fetchSingle();
	}

	public function getTrashedItems(array $trashConfig, int $limit, int $offset, string $sortBy, string $sortDir): array
	{
		[$unionSql, $args] = $this->buildTrashUnionQuery($trashConfig);
		$orderBy = ($sortBy === 'id') ? "CAST(id AS UNSIGNED) $sortDir" : "`$sortBy` $sortDir";
		$finalSql = "($unionSql) ORDER BY $orderBy LIMIT %i OFFSET %i";
		return $this->db->query($finalSql, ...array_merge($args, [$limit, $offset]))->fetchAll();
	}

	public function restoreTrashedItem(string $table, int $id): void
	{
		$this->db->update($table, ['deleted_at' => null])->where('id = %i', $id)->execute();
	}

	public function forceDeleteTrashedItem(string $table, int $id): void
	{
		$this->db->delete($table)->where('id = %i', $id)->execute();
	}

	public function bulkRestoreTrashedItems(array $groupedItems): int
	{
		$count = 0;
		foreach ($groupedItems as $table => $ids) {
			$this->db->update($table, ['deleted_at' => null])->where('id IN %in', $ids)->execute();
			$count += $this->db->getAffectedRows();
		}
		return $count;
	}

	public function bulkForceDeleteTrashedItems(array $groupedItems): int
	{
		$count = 0;
		foreach ($groupedItems as $table => $ids) {
			$this->db->delete($table)->where('id IN %in', $ids)->execute();
			$count += $this->db->getAffectedRows();
		}
		return $count;
	}

	/**
	 * Metody pro ContactPresenter
	 */
	public function getContactsGridQuery(array $filters, array $filterConfig, ?int $scopedSubjectId = null): Dibi\Fluent
	{
		$query = $this->db->select('c.*, IF(c.password IS NOT NULL, c.email, NULL) AS username, s.name AS subject_name, s.catalog_type AS subject_type_code')
			->from('ubli_contacts', 'c')
			->leftJoin('ubli_catalogs', 's')->on('c.subject_id = s.id AND s.deleted_at IS NULL')
			->where('c.deleted_at IS NULL');

		if ($scopedSubjectId !== null) {
			$query->where('c.subject_id = %i', $scopedSubjectId);
		}

		foreach ($filters as $key => $value) {
			if (empty($value) || !isset($filterConfig[$key])) continue;
			$config = $filterConfig[$key];
			$columnToFilter = $config['db_column'] ?? 'c.' . $key;
			if (is_array($value)) {
				$cleanValues = array_filter($value, fn($v) => $v !== '' && $v !== null);
				if (!empty($cleanValues)) {
					$query->where('%n IN %in', $columnToFilter, $cleanValues);
				}
			} else {
				$formattedValue = sprintf($config['db_format'], $value);
				$query->where('%n %sql %s', $columnToFilter, $config['db_operator'], $formattedValue);
			}
		}

		return $query;
	}

	public function findContactById(int $id): ?Dibi\Row
	{
		return $this->db->select('*')->from('ubli_contacts')->where('id = %i', $id)->fetch();
	}

	public function isUserActive(int $id): bool
	{
		return (bool) $this->db->select('1')->from('ubli_contacts')
			->where('id = %i', $id)
			->where('password IS NOT NULL')
			->where('deleted_at IS NULL')
			->fetch();
	}

	public function findUserRolesById(int $id): ?string
	{
		return $this->db->select('roles')->from('ubli_contacts')->where('id = %i', $id)->fetchSingle();
	}

	public function findAllRolesPairs(): array
	{
		return $this->db->select('id, name')->from('ubli_roles')->orderBy('name')->fetchPairs('id', 'name');
	}

	/**
	 * Vrátí role, které smí uživatel přiřadit.
	 * Lokální administrátor subjektu nesmí přiřazovat globální role s rozsahem 'all' (Superadmin, Programátor apod.).
	 */
	public function findAssignableRolesPairs(bool $isGlobalAdmin = false): array
	{
		$roles = $this->db->select('id, name, access_policies')->from('ubli_roles')->orderBy('name')->fetchAll();
		$pairs = [];
		foreach ($roles as $r) {
			if (!$isGlobalAdmin) {
				$policies = json_decode($r->access_policies ?? '{}', true);
				$contactsScope = $policies['contacts']['scope'] ?? $policies['ponds']['scope'] ?? null;
				if ($contactsScope === 'all') {
					continue;
				}
			}
			$pairs[$r->id] = $r->name;
		}
		return $pairs;
	}

	public function updateContact(int $id, array $data): void
	{
		$old = $this->findContactById($id)?->toArray();
		$this->db->update('ubli_contacts', $data)->where('id = %i', $id)->execute();

		$auditData = $data;
		if (isset($auditData['password'])) {
			$auditData['password'] = '***';
		}
		if (isset($old['password'])) {
			$old['password'] = '***';
		}
		$this->logAudit('UPDATE', 'ubli_contacts', $id, $old, $auditData);
	}

	public function insertContact(array $data): int
	{
		$this->db->insert('ubli_contacts', $data)->execute();
		$id = $this->db->getInsertId();

		$auditData = $data;
		if (isset($auditData['password'])) {
			$auditData['password'] = '***';
		}
		$this->logAudit('INSERT', 'ubli_contacts', $id, null, $auditData);
		return $id;
	}

	public function softDeleteContact(int $id): void
	{
		$this->db->update('ubli_contacts', ['deleted_at' => new \DateTime()])->where('id = %i', $id)->execute();
		$this->logAudit('DELETE', 'ubli_contacts', $id);
	}

	public function bulkSoftDeleteContacts(array $ids): int
	{
		$now = new \DateTime();
		$this->db->update('ubli_contacts', ['deleted_at' => $now])->where('id IN %in', $ids)->execute();
		$count = $this->db->getAffectedRows();
		foreach ($ids as $id) {
			$this->logAudit('DELETE', 'ubli_contacts', (int)$id);
		}
		return $count;
	}

	/**
	 * Metody pro RolePresenter
	 */
	public function getRolesGridQuery(array $filters, array $filterConfig): Dibi\Fluent
	{
		$query = $this->db->select('*')->from('ubli_roles');

		foreach ($filters as $key => $value) {
			if (empty($value) || !isset($filterConfig[$key])) continue;
			$config = $filterConfig[$key];
			$columnToFilter = $config['db_column'] ?? $key;
			if (is_array($value)) {
				$cleanValues = array_filter($value, fn($v) => $v !== '' && $v !== null);
				if (!empty($cleanValues)) {
					$query->where('%n IN %in', $columnToFilter, $cleanValues);
				}
			} else {
				$formattedValue = sprintf($config['db_format'], $value);
				$query->where('%n %sql %s', $columnToFilter, $config['db_operator'], $formattedValue);
			}
		}

		return $query;
	}

	public function findRoleById(int $id): ?Dibi\Row
	{
		return $this->db->select('*')->from('ubli_roles')->where('id = %i', $id)->fetch();
	}

	public function updateRole(int $id, array $data): void
	{
		$old = $this->findRoleById($id)?->toArray();
		$this->db->update('ubli_roles', $data)->where('id = %i', $id)->execute();
		$this->logAudit('UPDATE', 'ubli_roles', $id, $old, $data);
	}

	public function insertRole(array $data): int
	{
		$this->db->insert('ubli_roles', $data)->execute();
		$id = $this->db->getInsertId();
		$this->logAudit('INSERT', 'ubli_roles', $id, null, $data);
		return $id;
	}

	public function deleteRole(int $id): void
	{
		$this->db->delete('ubli_roles')->where('id = %i', $id)->execute();
		$this->logAudit('DELETE', 'ubli_roles', $id);
	}

	public function bulkDeleteRoles(array $ids): int
	{
		$this->db->delete('ubli_roles')->where('id IN %in', $ids)->execute();
		$count = $this->db->getAffectedRows();
		foreach ($ids as $id) {
			$this->logAudit('DELETE', 'ubli_roles', (int)$id);
		}
		return $count;
	}

	/**
	 * Metody pro MeasurementPresenter
	 */

	/**
	 * Vrací základní dotaz pro měření, volitelně s pivotováním jednotek.
	 */
	public function getMeasurementGridQuery(array $filters, array $filterConfig, array $measurementUnitsMap, bool $withPivot = true): Dibi\Fluent
	{
		$query = $this->db->select()
			->from('ubli_measurements', 'm')
			->join('ubli_measurement_points', 'mp')->on('m.point_id = mp.id')
			->leftJoin('ubli_ponds', 'p')->on('mp.pond_id = p.id')
			->leftJoin('ubli_catalogs', 'u')->on('m.unit_id = u.id AND u.catalog_type = %s', 'measurement')
			->where('m.deleted_at IS NULL');

		if ($withPivot) {
			$selectClause = "p.name as pond_name, mp.name as point_name, mp.source as point_source, m.measurement_time";
			foreach ($measurementUnitsMap as $pivotedColumnName => $originalUnitName) {
				$escapedUnitName = $this->db->getDriver()->escapeText($originalUnitName);
				$escapedColumnName = $this->db->getDriver()->escapeIdentifier($pivotedColumnName);
				$selectClause .= ", MAX(CASE WHEN u.name = {$escapedUnitName} THEN m.value END) AS {$escapedColumnName}";
			}
			$query->select(new Dibi\Expression($selectClause));
			$query->groupBy('m.point_id, m.measurement_time');
		} else {
			$query->select('m.point_id, m.measurement_time, p.name as pond_name, mp.name as point_name, mp.source as point_source');
		}

		// Apply WHERE filters
		foreach ($filters as $key => $value) {
			if (empty($value) || !isset($filterConfig[$key])) {
				continue;
			}

			$config = $filterConfig[$key];
			$columnToFilter = $config['db_column'] ?? $key;

			if ($key === 'pond_name') {
				if (is_array($value)) {
					$query->where('p.id IN %in', $value);
				} elseif (is_numeric($value)) {
					$query->where('p.id = %i', (int)$value);
				} else {
					$formattedValue = sprintf($config['db_format'], $value);
					$query->where('p.name %sql %s', $config['db_operator'], $formattedValue);
				}
			} elseif ($key === 'point_name') {
				if (is_array($value)) {
					$query->where('mp.id IN %in', $value);
				} elseif (is_numeric($value)) {
					$query->where('mp.id = %i', (int)$value);
				} else {
					$formattedValue = sprintf($config['db_format'], $value);
					$query->where('mp.name %sql %s', $config['db_operator'], $formattedValue);
				}
			} elseif (!str_starts_with($key, 'unit_')) { // Apply other non-pivot filters
				if (is_array($value)) {
					$query->where('%sql IN %in', $columnToFilter, $value);
				} else {
					if (is_string($value) && str_contains($columnToFilter, 'measurement_time')) {
						$value = str_replace('T', ' ', $value);
					}
					$formattedValue = sprintf($config['db_format'], $value);
					$query->where('%sql %sql %s', $columnToFilter, $config['db_operator'], $formattedValue);
				}
			}
		}

		// Apply HAVING filters for pivoted columns
		if ($withPivot) {
			foreach ($filters as $key => $value) {
				if (!empty($value) && str_starts_with($key, 'unit_') && isset($filterConfig[$key])) {
					$config = $filterConfig[$key];
					$formattedValue = sprintf($config['db_format'], $value);
					$columnToFilter = $config['db_column'] ?? $key;
					$query->having('%n %sql %s', $columnToFilter, $config['db_operator'], $formattedValue);
				}
			}
		}

		return $query;
	}

	/**
	 * Počítá záznamy pro grid měření, s ohledem na pivotování a filtry.
	 */
	public function countMeasurementGridItems(array $filters, array $filterConfig, array $measurementUnitsMap, bool $isUnitFilterActive): int
	{
		if (!$isUnitFilterActive) {
			// Rychlá varianta: Počítáme unikátní události měření (rybník + čas) přímo z tabulky.
			$baseQuery = $this->getMeasurementGridQuery($filters, $filterConfig, $measurementUnitsMap, false);
			$baseQuery->removeClause('SELECT')->select('COUNT(DISTINCT m.point_id, m.measurement_time)');
			return (int) $baseQuery->fetchSingle();
		} else {
			// Pomalá varianta (fallback): Musíme použít subselect kvůli filtrům nad pivotovanými daty
			$pivotedQuery = $this->getMeasurementGridQuery($filters, $filterConfig, $measurementUnitsMap, true);
			$countSql = "SELECT COUNT(*) FROM (" . $pivotedQuery->removeClause('ORDER BY')->removeClause('LIMIT')->removeClause('OFFSET')->__toString() . ") as subquery";
			return (int) $this->db->query($countSql)->fetchSingle();
		}
	}

	public function findMeasurementById(int $id): ?Dibi\Row
	{
		return $this->db->select('*')->from('ubli_measurements')->where('id = %i', $id)->where('deleted_at IS NULL')->fetch();
	}

	public function findMeasurementPointPondId(int $pointId): ?int
	{
		return $this->db->select('pond_id')->from('ubli_measurement_points')->where('id = %i', $pointId)->fetchSingle();
	}

	public function updateMeasurement(int $id, array $data): void
	{
		$old = $this->findMeasurementById($id)?->toArray();
		$this->db->update('ubli_measurements', $data)->where('id = %i', $id)->execute();
		$this->logAudit('UPDATE', 'ubli_measurements', $id, $old, $data);
	}

	public function softDeleteMeasurement(int $id): void
	{
		$this->db->update('ubli_measurements', ['deleted_at' => new \DateTime()])->where('id = %i', $id)->execute();
		$this->logAudit('DELETE', 'ubli_measurements', $id);
	}

	public function bulkSoftDeleteMeasurements(array $ids): int
	{
		if (empty($ids)) return 0;
		$this->db->update('ubli_measurements', ['deleted_at' => new \DateTime()])->where('id IN %in', $ids)->execute();
		$count = $this->db->getAffectedRows();
		foreach ($ids as $id) {
			$this->logAudit('DELETE', 'ubli_measurements', (int)$id);
		}
		return $count;
	}

	public function findAllPondsForSelect(?int $subjectId = null): array
	{
		$query = $this->db->select('id, name')->from('ubli_ponds')->where('deleted_at IS NULL');
		if ($subjectId !== null && $subjectId > 0) {
			$subject = $this->findCatalogById($subjectId);
			if ($subject) {
				switch ($subject->catalog_type) {
					case 'economic_entity':
						$query->where('economic_entity = %i', $subjectId);
						break;
					case 'center':
						$query->where('center = %i', $subjectId);
						break;
					case 'bastion':
						$query->where('bastion = %i', $subjectId);
						break;
					case 'orp':
						$query->where('orp = %i', $subjectId);
						break;
					case 'region':
						$query->where('region = %i', $subjectId);
						break;
					case 'manager':
						$query->where('catchment = %i OR JSON_CONTAINS(watercourse, %s, %s)', $subjectId, (string)$subjectId, '$');
						break;
				}
			}
		}
		return $query->orderBy('name')->fetchPairs('id', 'name');
	}

	public function findAllMeasurementUnitsForSelect(): array
	{
		return $this->db->select('id, name')->from('ubli_catalogs')->where('catalog_type = %s', 'measurement')->fetchPairs('id', 'name');
	}

	public function findMeasurementPointsForSelect(?int $pondId, int $type = 1): array
	{
		$query = $this->db->select('id, IF(source IS NOT NULL AND source != "", CONCAT(name, " (", source, ")"), name) AS name')->from('ubli_measurement_points')->where('deleted_at IS NULL')->where('type = %i', $type);
		if ($pondId !== null) {
			$query->where('pond_id = %i', $pondId);
		}
		return $query->fetchPairs('id', 'name');
	}

	/**
	 * Vrací základní dotaz pro monitorovací profily s aplikovanými filtry.
	 */
	public function getMeasurementPointsGridQuery(array $filters, array $filterConfig): Dibi\Fluent
	{
		$query = $this->db->select('mp.*, p.name as pond_name, s.name as subject_name')
			->from('ubli_measurement_points', 'mp')
			->leftJoin('ubli_ponds', 'p')->on('mp.pond_id = p.id')
			->leftJoin('ubli_catalogs', 's')->on('mp.subject_id = s.id')
			->where('mp.deleted_at IS NULL');

		foreach ($filters as $key => $value) {
			if (empty($value) || !isset($filterConfig[$key])) continue;

			$config = $filterConfig[$key];
			$columnToFilter = $config['db_column'] ?? 'mp.' . $key;
			if (is_array($value)) {
				$cleanValues = array_filter($value, fn($v) => $v !== '' && $v !== null);
				if (!empty($cleanValues)) {
					$query->where('%n IN %in', $columnToFilter, $cleanValues);
				}
			} else {
				$formattedValue = sprintf($config['db_format'], $value);
				$query->where('%n %sql %s', $columnToFilter, $config['db_operator'], $formattedValue);
			}
		}

		return $query;
	}

	public function findMeasurementPointById(int $id): ?Dibi\Row
	{
		return $this->db->select('*')
			->from('ubli_measurement_points')
			->where('id = %i', $id)
			->where('deleted_at IS NULL')
			->fetch();
	}

	public function findMeasurementPointStats(int $id): ?Dibi\Row
	{
		return $this->db->select('MIN(m.measurement_time) AS min_time, MAX(m.measurement_time) AS max_time, GROUP_CONCAT(DISTINCT u.name ORDER BY u.name SEPARATOR ", ") AS variables, COUNT(m.id) AS measurements_count')
			->from('ubli_measurements', 'm')
			->leftJoin('ubli_catalogs', 'u')->on('m.unit_id = u.id')
			->where('m.point_id = %i AND m.deleted_at IS NULL', $id)
			->fetch();
	}

	public function insertMeasurementPoint(array $data): int
	{
		if (!isset($data['subject_id']) && $this->userStorage) {
			try {
				[$loggedIn, $identity] = $this->userStorage->getState();
				if ($loggedIn && $identity) {
					$userData = $identity->getData();
					$data['subject_id'] = isset($userData['subject_id']) ? (int)$userData['subject_id'] : null;
				}
			} catch (\Throwable) {}
		}

		$this->db->insert('ubli_measurement_points', $data)->execute();
		$id = $this->db->getInsertId();
		$this->logAudit('INSERT', 'ubli_measurement_points', $id, null, $data);
		return $id;
	}

	public function updateMeasurementPoint(int $id, array $data): void
	{
		$old = $this->findMeasurementPointById($id)?->toArray();
		$this->db->update('ubli_measurement_points', $data)->where('id = %i', $id)->execute();
		$this->logAudit('UPDATE', 'ubli_measurement_points', $id, $old, $data);
	}

	public function bulkSoftDeleteMeasurementPoints(array $ids): void
	{
		if (empty($ids)) return;
		$this->db->update('ubli_measurement_points', ['deleted_at' => new \DateTime()])
			->where('id IN %in', $ids)
			->execute();
		foreach ($ids as $id) {
			$this->logAudit('DELETE', 'ubli_measurement_points', (int)$id);
		}
	}

	public function findPondsOsmIdsMap(): array
	{
		return $this->db->select('id, osm_id')->from('ubli_ponds')->where('deleted_at IS NULL AND osm_id IS NOT NULL AND osm_id != ""')->fetchPairs('id', 'osm_id');
	}

	public function findAllSubjectsForSelect(?int $excludeSubjectId = null): array
	{
		$types = ['economic_entity', 'manager', 'center', 'bastion', 'region', 'orp'];
		$typeLabels = [
			'economic_entity' => 'Hospodářské subjekty',
			'manager' => 'Správci povodí a toků',
			'center' => 'Střediska',
			'bastion' => 'Bašty',
			'region' => 'Kraje',
			'orp' => 'ORP',
		];

		$query = $this->db->select('id, name, catalog_type')
			->from('ubli_catalogs')
			->where('catalog_type IN %in', $types)
			->where('deleted_at IS NULL');
		if ($excludeSubjectId) {
			$query->where('id != %i', $excludeSubjectId);
		}
		$items = $query->orderBy('catalog_type, name')->fetchAll();

		$result = [];
		foreach ($items as $item) {
			$group = $typeLabels[$item->catalog_type] ?? $item->catalog_type;
			$result[$group][$item->id] = $item->name;
		}
		return $result;
	}

	public function findContactForSubject(int $subjectId): ?\Dibi\Row
	{
		return $this->db->select('id, name, email, phone')
			->from('ubli_contacts')
			->where('subject_id = %i', $subjectId)
			->where('deleted_at IS NULL')
			->where('email IS NOT NULL AND email != ""')
			->orderBy('id ASC')
			->fetch();
	}

	public function applyMeasurementSecurity(\Dibi\Fluent $query, array $userRoleIds, ?int $subjectId, string $pointAlias = 'mp', string $pondAlias = 'p'): void
	{
		if (empty($userRoleIds)) {
			$query->where('1=0');
			return;
		}

		$rolesDefinitions = $this->findRolesAccessPolicies($userRoleIds);
		$bestScope = null;
		foreach ($rolesDefinitions as $roleDef) {
			$policies = json_decode($roleDef->access_policies ?? '{}', true);
			$scope = $policies['monitoring']['scope'] ?? $policies['ponds']['scope'] ?? null;
			if ($scope === 'all') { $bestScope = 'all'; break; }
			if ($scope === 'subject') { $bestScope = 'subject'; }
		}

		if ($bestScope === 'all') {
			return; // Plný globální přístup
		}

		if ($bestScope === 'subject') {
			if (!$subjectId) {
				$query->where('1=0');
				return;
			}
			$subject = $this->findCatalogById((int)$subjectId);
			if (!$subject) {
				$query->where('1=0');
				return;
			}

			$pPrefix = $pondAlias ? $pondAlias . '.' : '';
			$ptPrefix = $pointAlias ? $pointAlias . '.' : '';

			$pondCond = '1=0';
			switch ($subject->catalog_type) {
				case 'economic_entity':
					$pondCond = $pPrefix . 'economic_entity = ' . (int)$subjectId;
					break;
				case 'center':
					$pondCond = $pPrefix . 'center = ' . (int)$subjectId;
					break;
				case 'bastion':
					$pondCond = $pPrefix . 'bastion = ' . (int)$subjectId;
					break;
				case 'orp':
					$pondCond = $pPrefix . 'orp = ' . (int)$subjectId;
					break;
				case 'region':
					$pondCond = $pPrefix . 'region = ' . (int)$subjectId;
					break;
				case 'manager':
					$pondCond = '(' . $pPrefix . 'catchment = ' . (int)$subjectId . ' OR JSON_CONTAINS(' . $pPrefix . 'watercourse, "' . (int)$subjectId . '", "$"))';
					break;
			}

			$query->where(
				'(' . $ptPrefix . 'subject_id = %i OR JSON_CONTAINS(' . $ptPrefix . 'shared_subjects, %s, "$") OR JSON_CONTAINS(' . $ptPrefix . 'shared_subjects, %s, "$") OR ' . $pondCond . ')',
				(int)$subjectId,
				(string)$subjectId,
				'"' . $subjectId . '"'
			);
		} else {
			$query->where('1=0');
		}
	}

	/**
	 * Vrací monitorovací profily pro zobrazení na mapě.
	 * @param array|null $ids Pokud je zadáno, filtruje body podle ID.
	 * @param int|null $type Pokud je zadáno, filtruje body podle typu.
	 */
	public function getMeasurementPointsForMap(?array $ids = null, ?int $type = null): array
	{
		$query = $this->db->select('mp.id, mp.name, mp.source, mp.coordinates_gps, mp.type, mp.subject_id, s.name as subject_name, mp.shared_subjects, MIN(m.measurement_time) AS min_time, MAX(m.measurement_time) AS max_time, GROUP_CONCAT(DISTINCT u.name ORDER BY u.name SEPARATOR ", ") AS variables')
			->from('ubli_measurement_points', 'mp')
			->leftJoin('ubli_catalogs', 's')->on('mp.subject_id = s.id')
			->leftJoin('ubli_measurements', 'm')->on('m.point_id = mp.id AND m.deleted_at IS NULL')
			->leftJoin('ubli_catalogs', 'u')->on('m.unit_id = u.id')
			->where('mp.coordinates_gps IS NOT NULL AND mp.coordinates_gps != ""')
			->where('mp.deleted_at IS NULL');

		if ($ids !== null) {
			$query->where('mp.id IN %in', $ids);
		}
		if ($type !== null) {
			$query->where('mp.type = %i', $type);
		}

		$query->groupBy('mp.id');

		return $query->fetchAll();
	}

	public function initializeConstantsSchema(): void
	{
		$this->db->query("UPDATE ubli_catalogs SET ext = 2 WHERE catalog_type = 'balance_item' AND (name LIKE '%[g/kg]%' OR name LIKE '%[g/ks/den]%')");
	}

	public const ROW_INDEX_MIN = 999001;
	public const ROW_INDEX_MAX = 999002;

	public function findBalanceConstants(): array
	{
		return $this->db->fetchAll("
			SELECT i.id, i.name, i.parent_id as group_id,
				CASE WHEN i.id = %i THEN 'Ryby (společné pro obsádku, výlov, úhyn, odchyt)' ELSE g.name END as group_name
			FROM ubli_catalogs i
			JOIN ubli_catalogs g ON i.parent_id = g.id
			WHERE i.catalog_type = 'balance_item'
			  AND i.ext = 2
			  AND i.deleted_at IS NULL
			  AND i.id NOT IN %in
			ORDER BY group_name, i.name
		", self::CANONICAL_FISH_CONSTANT_ITEM_ID, self::REDUNDANT_FISH_CONSTANT_ITEM_IDS);
	}

	public function findSelectItemInGroup(int $groupId): ?Dibi\Row
	{
		return $this->db->select('id, name')
			->from('ubli_catalogs')
			->where('catalog_type = %s AND parent_id = %i AND data_type = %s AND deleted_at IS NULL', 'balance_item', $groupId, 'select')
			->fetch();
	}

	public function findSavedConstantValues(int $itemId): array
	{
		return $this->db->select('row_index, value')
			->from('ubli_balance_data')
			->where('pond_id = 0 AND year = 0 AND balance_item_id = %i', $itemId)
			->fetchPairs('row_index', 'value');
	}

	public function getGlobalFishConstantRange(): ?array
	{
		$rows = $this->db->select('row_index, value')
			->from('ubli_balance_data')
			->where('pond_id = 0 AND year = 0 AND balance_group_id = 0 AND balance_item_id = 0 AND row_index IN (%i, %i)', self::ROW_INDEX_MIN, self::ROW_INDEX_MAX)
			->fetchPairs('row_index', 'value');

		$min = isset($rows[self::ROW_INDEX_MIN]) && $rows[self::ROW_INDEX_MIN] !== '' && $rows[self::ROW_INDEX_MIN] !== null ? (float)$rows[self::ROW_INDEX_MIN] : null;
		$max = isset($rows[self::ROW_INDEX_MAX]) && $rows[self::ROW_INDEX_MAX] !== '' && $rows[self::ROW_INDEX_MAX] !== null ? (float)$rows[self::ROW_INDEX_MAX] : null;

		if ($min === null && $max === null) {
			return null;
		}

		return [
			'min' => $min,
			'max' => $max,
		];
	}

	public function saveGlobalFishConstantRange(?string $min, ?string $max): void
	{
		// Smažeme případné staré globální i skupinové rozsahy
		$this->db->delete('ubli_balance_data')
			->where('pond_id = 0 AND year = 0 AND row_index IN (%i, %i)', self::ROW_INDEX_MIN, self::ROW_INDEX_MAX)
			->execute();

		if ($min !== null && $min !== '') {
			$this->db->insert('ubli_balance_data', [
				'pond_id' => 0,
				'year' => 0,
				'balance_group_id' => 0,
				'balance_item_id' => 0,
				'row_index' => self::ROW_INDEX_MIN,
				'value' => $min,
				'created_at' => new \DateTime(),
			])->execute();
		}

		if ($max !== null && $max !== '') {
			$this->db->insert('ubli_balance_data', [
				'pond_id' => 0,
				'year' => 0,
				'balance_group_id' => 0,
				'balance_item_id' => 0,
				'row_index' => self::ROW_INDEX_MAX,
				'value' => $max,
				'created_at' => new \DateTime(),
			])->execute();
		}
	}

	public function saveBalanceConstant(int $itemId, int $groupId, int $optionId, ?string $value): void
	{
		$this->db->delete('ubli_balance_data')
			->where('pond_id = 0 AND year = 0 AND balance_item_id = %i AND row_index = %i', $itemId, $optionId)
			->execute();

		if ($value !== null && $value !== '') {
			$this->db->insert('ubli_balance_data', [
				'pond_id' => 0,
				'year' => 0,
				'balance_group_id' => $groupId,
				'balance_item_id' => $itemId,
				'row_index' => $optionId,
				'value' => $value,
				'created_at' => new \DateTime(),
			])->execute();
		}
	}

	public function findBalanceConstantsWithNames(): array
	{
		return $this->db->fetchAll("
			SELECT i.id as item_id, i.parent_id as group_id, i.name as item_name, d.row_index as option_id, o.name as option_name, d.value
			FROM ubli_catalogs i
			JOIN ubli_balance_data d ON d.balance_item_id = i.id
			LEFT JOIN ubli_catalogs o ON d.row_index = o.id AND o.catalog_type IN ('balance_value', 'fish_species')
			WHERE i.catalog_type = 'balance_item' AND i.ext = 2 AND d.pond_id = 0 AND d.year = 0 AND d.row_index < 999000 AND i.deleted_at IS NULL
		");
	}

	public function findCatalogValueByName(string $name): ?Dibi\Row
	{
		return $this->db->select('*')
			->from('ubli_catalogs')
			->where('catalog_type IN %in AND name = %s AND deleted_at IS NULL', ['fish_species', 'balance_value'], $name)
			->fetch();
	}

	public function findCatalogValueByNameAndParent(string $name, int $parentId): ?Dibi\Row
	{
		if (in_array($parentId, self::FISH_SELECT_ITEM_IDS, true)) {
			$fish = $this->db->select('*')
				->from('ubli_catalogs')
				->where('catalog_type = %s AND name = %s AND deleted_at IS NULL', 'fish_species', $name)
				->fetch();
			if ($fish) {
				return $fish;
			}
		}

		return $this->db->select('*')
			->from('ubli_catalogs')
			->where('catalog_type = %s AND name = %s AND parent_id = %i AND deleted_at IS NULL', 'balance_value', $name, $parentId)
			->fetch();
	}

	public function findPondArea(int $pondId): float
	{
		return (float) $this->db->select('area_pond')->from('ubli_ponds')->where('id = %i', $pondId)->fetchSingle();
	}

	public function recalculatePondBalance(int $pondId, int $year): void
	{
		// 1. Získáme plochu rybníka
		$pondArea = $this->findPondArea($pondId);

		// 2. Načteme všechny existující záznamy pro tento rybník a rok
		$rows = $this->findBalanceDataRows($pondId, $year);

		// Seskupíme data do struktury: [group_id][row_index][item_id] = value
		$groupedData = [];
		foreach ($rows as $row) {
			$groupedData[$row->balance_group_id][$row->row_index][$row->balance_item_id] = $row->value;
		}

		// 3. Načteme celou bilanční strukturu (moduly -> skupiny -> položky)
		$allItems = $this->db->fetchAll("
			SELECT i.id, i.name, i.parent_id as group_id, i.data_type, i.ext, g.name as group_name
			FROM ubli_catalogs i
			JOIN ubli_catalogs g ON i.parent_id = g.id
			WHERE i.catalog_type = 'balance_item' AND i.deleted_at IS NULL
		");

		// Seskupíme položky podle group_id
		$itemsByGroup = [];
		foreach ($allItems as $item) {
			$itemsByGroup[$item->group_id][] = $item;
		}

		// Načteme konstanty pro výpočty (indexované podle group_id, aby se nekolidovaly položky se stejným názvem napříč skupinami)
		$constants = [];
		$constRows = $this->findBalanceConstantsWithNames();
		foreach ($constRows as $c) {
			$gId = (int)$c->group_id;
			$constants[$gId][$c->item_name][$c->option_id] = (float)$c->value;
			if (!empty($c->option_name)) {
				$cleanName = mb_strtolower(trim((string)$c->option_name));
				$constants[$gId][$c->item_name][$cleanName] = (float)$c->value;
			}
		}

		$getConstantValue = function(int $groupId, string $namePart, $option) use ($constants) {
			$lookupGroupId = in_array($groupId, self::FISH_GROUP_IDS, true) ? self::CANONICAL_FISH_GROUP_ID : $groupId;
			if (!isset($constants[$lookupGroupId])) {
				return 0.0;
			}
			foreach ($constants[$lookupGroupId] as $itemName => $options) {
				if (str_contains(mb_strtolower($itemName), mb_strtolower($namePart))) {
					if (is_numeric($option)) {
						$optId = (int)$option;
						if (isset($options[$optId])) return $options[$optId];
					}
					$optName = mb_strtolower(trim((string)$option));
					if (isset($options[$optName])) return $options[$optName];
					return $options[0] ?? 0.0;
				}
			}
			return 0.0;
		};

		// Projdeme každou skupinu a řádek, spočítáme ext=1 a uložíme zpět
		foreach ($groupedData as $groupId => $rowIndexes) {
			if (!isset($itemsByGroup[$groupId])) continue;
			$itemsDefinition = $itemsByGroup[$groupId];

			foreach ($rowIndexes as $rowIndex => $rowValues) {
				// Vytvoříme pomocné funkce pro vyhledávání hodnot v tomto řádku
				$getValueByName = function(string $namePart) use ($rowValues, $itemsDefinition) {
					$needle = mb_strtolower($namePart);
					foreach ($itemsDefinition as $item) {
						$fullContextName = mb_strtolower(($item->group_name ?? '') . ' ' . $item->name);
						if (str_contains(mb_strtolower($item->name), $needle) || str_contains($fullContextName, $needle)) {
							return (float) ($rowValues[$item->id] ?? 0);
						}
					}
					return 0.0;
				};

				$getSelectValue = function() use ($rowValues, $itemsDefinition) {
					foreach ($itemsDefinition as $item) {
						if ($item->data_type === 'select') {
							return $rowValues[$item->id] ?? null;
						}
					}
					return null;
				};

				// Spočítáme hodnoty pro položky s ext = 1
				foreach ($itemsDefinition as $item) {
					if ($item->ext != 1) continue;

					$val = 0.0;

					// 1. Přepočty na hektar
					if (str_contains($item->name, '/ha') && $pondArea > 0) {
						if (str_contains($item->name, '[kg/ha]')) {
							$base = $getValueByName('Hmotnost') ?: $getValueByName('Celk. hmotnost') ?: $getValueByName('Množství');
						} elseif (str_contains($item->name, '[ks/ha]')) {
							$base = $getValueByName('Počet');
						} else {
							$base = $getValueByName('Hmotnost') ?: $getValueByName('Počet');
						}
						$val = $base / $pondArea;
					}

					// 2. Výpočet Pcelk
					if (str_contains($item->name, 'Pcelk [kg/rok]')) {
						$weight = $getValueByName('Hmotnost') ?: $getValueByName('Celk. hmotnost') ?: $getValueByName('Množství');
						$option = $getSelectValue();
						$pCoef = $getConstantValue((int)$groupId, 'Pcelk [g/kg]', $option);

						if ($pCoef > 0 && $weight > 0) {
							$val = ($weight * $pCoef) / 1000;
						} else {
							$volume = $getValueByName('Objem');
							$pCoefM3 = $getValueByName('Pcelk [g/m3]') ?: $getConstantValue((int)$groupId, 'Pcelk [g/m3]', $option);
							if ($volume > 0 && $pCoefM3 > 0) {
								// Bahno / sediment: Objem [m3] * Pcelk [g/m3] / 1000
								$val = ($volume * $pCoefM3) / 1000;
							} else {
								$count = $getValueByName('Počet');
								$days = $getValueByName('Pobytové dny');
								$pCoefDay = $getConstantValue((int)$groupId, 'Pcelk [g/ks/den]', $option);
								if ($pCoefDay > 0 && $count > 0 && $days > 0) {
									// Vodní ptactvo: g/ks/den * počet * dny / 1000
									$val = ($pCoefDay * $count * $days) / 1000;
								} else {
									$fishConsumption = $getConstantValue((int)$groupId, 'Spotřeba ryb [g/den]', $option);
									if ($fishConsumption > 0 && $count > 0 && $days > 0) {
										// Rybožraví predátoři: (Počet * Dny * Spotřeba ryb [g/den] / 1000) [kg ryb] * 8.2 [g P/kg ryb] / 1000
										$fishKg = ($fishConsumption * $count * $days) / 1000;
										$val = ($fishKg * 8.2) / 1000;
									}
								}
							}
						}
					}

					// 3. Průměrná hmotnost
					if (str_contains($item->name, 'Průměrná hmotnost')) {
						$totalWeight = $getValueByName('Celk. hmotnost');
						$count = $getValueByName('Počet');
						if ($count > 0) {
							$val = $totalWeight / $count;
						}
					}

					// Uložíme nebo aktualizujeme v DB
					$this->db->delete('ubli_balance_data')
						->where('pond_id = %i AND year = %i AND balance_group_id = %i AND row_index = %i AND balance_item_id = %i', $pondId, $year, $groupId, $rowIndex, $item->id)
						->execute();

					$this->db->insert('ubli_balance_data', [
						'pond_id' => $pondId,
						'year' => $year,
						'balance_group_id' => $groupId,
						'balance_item_id' => $item->id,
						'row_index' => $rowIndex,
						'value' => (string)$val,
						'created_at' => new \DateTime(),
					])->execute();
				}
			}
		}
	}

	public function fixBalanceTextValuesToIds(): array
	{
		$rows = $this->db->fetchAll("
			SELECT d.id, d.balance_item_id, d.value, i.name as item_name
			FROM ubli_balance_data d
			JOIN ubli_catalogs i ON d.balance_item_id = i.id
			WHERE i.catalog_type = 'balance_item' AND i.data_type = 'select' AND d.value IS NOT NULL AND d.value != ''
		");

		$subscripts = ['₀'=>'0','₁'=>'1','₂'=>'2','₃'=>'3','₄'=>'4','₅'=>'5','₆'=>'6','₇'=>'7','₈'=>'8','₉'=>'9','ₖ'=>'k','ᵣ'=>'r'];
		$selectOptionsByItem = [];
		$updated = 0;
		$unmatched = [];

		foreach ($rows as $row) {
			$rawVal = trim((string)$row->value);
			if (is_numeric($rawVal) && (int)$rawVal > 0) {
				continue; // Již je uloženo jako ID
			}

			$itemId = (int)$row->balance_item_id;
			if (!isset($selectOptionsByItem[$itemId])) {
				$pairs = $this->findCatalogPairs($itemId);
				$optMap = [];
				foreach ($pairs as $optId => $optName) {
					$optMap[(string)$optId] = (int)$optId;
					$optMap[trim((string)$optName)] = (int)$optId;
					$norm = mb_strtolower(trim((string)$optName));
					$optMap[$norm] = (int)$optId;
					$normSub = strtr($norm, $subscripts);
					$optMap[$normSub] = (int)$optId;
				}
				$selectOptionsByItem[$itemId] = $optMap;
			}

			$itemOpts = $selectOptionsByItem[$itemId];
			$normVal = mb_strtolower($rawVal);
			$normValSub = strtr($normVal, $subscripts);

			$matchedId = null;
			if (isset($itemOpts[$rawVal])) {
				$matchedId = $itemOpts[$rawVal];
			} elseif (isset($itemOpts[$normVal])) {
				$matchedId = $itemOpts[$normVal];
			} elseif (isset($itemOpts[$normValSub])) {
				$matchedId = $itemOpts[$normValSub];
			}

			if ($matchedId !== null) {
				$this->db->update('ubli_balance_data', ['value' => (string)$matchedId])
					->where('id = %i', $row->id)
					->execute();
				$updated++;
			} else {
				$unmatched[$row->item_name][] = $rawVal;
			}
		}

		// Odstranění duplicit v nenalezených
		foreach ($unmatched as $k => $v) {
			$unmatched[$k] = array_values(array_unique($v));
		}

		return [
			'updated' => $updated,
			'unmatched' => $unmatched,
		];
	}

	public function recalculateAllBalances(): void
	{
		$pairs = $this->db->select('DISTINCT pond_id, year')
			->from('ubli_balance_data')
			->where('pond_id > 0 AND year > 0')
			->fetchAll();

		foreach ($pairs as $p) {
			$this->recalculatePondBalance((int)$p->pond_id, (int)$p->year);
		}
	}

	/**
	 * Jednorázová idempotentní migrace pro sjednocení druhů ryb do sdíleného číselníku fish_species
	 * a sjednocení rybích konstant Pcelk [g/kg] pod kanonickou položku 13321 (skupina 13298).
	 */
	public function migrateFishSpeciesToSharedCatalog(bool $deleteDefault82 = true): array
	{
		$normalizeName = static fn(string $name): string => mb_strtolower(trim($name));

		$this->db->begin();
		try {
			$canonicalByNormName = [];
			$existingFish = $this->db->fetchAll("SELECT id, name FROM ubli_catalogs WHERE catalog_type = 'fish_species' AND deleted_at IS NULL ORDER BY id ASC");
			foreach ($existingFish as $ef) {
				$canonicalByNormName[$normalizeName((string)$ef->name)] = (int)$ef->id;
			}

			$oldValues = $this->db->fetchAll("
				SELECT id, name, parent_id
				FROM ubli_catalogs
				WHERE catalog_type = 'balance_value'
				  AND parent_id IN %in
				  AND deleted_at IS NULL
				ORDER BY FIELD(parent_id, 13318, 13331, 13339, 13346), id ASC
			", self::FISH_SELECT_ITEM_IDS);

			$promoted = 0;
			$oldIdToCanonical = [];
			$toSoftDeleteIds = [];

			foreach ($oldValues as $row) {
				$oldId = (int)$row->id;
				$norm = $normalizeName((string)$row->name);
				if (!isset($canonicalByNormName[$norm])) {
					$this->db->update('ubli_catalogs', [
						'catalog_type' => 'fish_species',
						'parent_id' => null,
					])->where('id = %i', $oldId)->execute();
					$canonicalByNormName[$norm] = $oldId;
					$oldIdToCanonical[$oldId] = $oldId;
					$promoted++;
				} else {
					$canonicalId = $canonicalByNormName[$norm];
					$oldIdToCanonical[$oldId] = $canonicalId;
					if ($oldId !== $canonicalId) {
						$toSoftDeleteIds[] = $oldId;
					}
				}
			}

			$remappedData = 0;
			$balanceRows = $this->db->fetchAll("
				SELECT id, value
				FROM ubli_balance_data
				WHERE pond_id > 0 AND balance_item_id IN %in
			", self::FISH_SELECT_ITEM_IDS);
			foreach ($balanceRows as $br) {
				$val = trim((string)$br->value);
				if (is_numeric($val)) {
					$oldId = (int)$val;
					if (isset($oldIdToCanonical[$oldId]) && $oldIdToCanonical[$oldId] !== $oldId) {
						$this->db->update('ubli_balance_data', ['value' => (string)$oldIdToCanonical[$oldId]])
							->where('id = %i', (int)$br->id)
							->execute();
						$remappedData++;
					}
				}
			}

			$existingCanonicalConsts = $this->db->select('row_index, value')
				->from('ubli_balance_data')
				->where('pond_id = 0 AND year = 0 AND balance_item_id = %i', self::CANONICAL_FISH_CONSTANT_ITEM_ID)
				->fetchPairs('row_index', 'value');

			$redundantConsts = $this->db->fetchAll("
				SELECT id, row_index, value
				FROM ubli_balance_data
				WHERE pond_id = 0 AND year = 0 AND balance_item_id IN %in AND row_index < 999000
			", self::REDUNDANT_FISH_CONSTANT_ITEM_IDS);

			$migratedConsts = 0;
			foreach ($redundantConsts as $rc) {
				$oldOptId = (int)$rc->row_index;
				$canonicalOptId = $oldIdToCanonical[$oldOptId] ?? $oldOptId;
				if (!isset($existingCanonicalConsts[$canonicalOptId]) && $rc->value !== null && $rc->value !== '') {
					$this->db->insert('ubli_balance_data', [
						'pond_id' => 0,
						'year' => 0,
						'balance_group_id' => self::CANONICAL_FISH_GROUP_ID,
						'balance_item_id' => self::CANONICAL_FISH_CONSTANT_ITEM_ID,
						'row_index' => $canonicalOptId,
						'value' => (string)$rc->value,
						'created_at' => new \DateTime(),
					])->execute();
					$existingCanonicalConsts[$canonicalOptId] = (string)$rc->value;
					$migratedConsts++;
				}
			}

			$this->db->delete('ubli_balance_data')
				->where('pond_id = 0 AND year = 0 AND balance_item_id IN %in', self::REDUNDANT_FISH_CONSTANT_ITEM_IDS)
				->execute();
			$deletedRedundantConsts = $this->db->getAffectedRows();

			$deletedDefault82 = 0;
			if ($deleteDefault82) {
				$this->db->delete('ubli_balance_data')
					->where('pond_id = 0 AND year = 0 AND balance_item_id = %i AND CAST(REPLACE(value, ",", ".") AS DECIMAL(10,4)) = 8.2000', self::CANONICAL_FISH_CONSTANT_ITEM_ID)
					->execute();
				$deletedDefault82 = $this->db->getAffectedRows();
			}

			$softDeleted = 0;
			if (!empty($toSoftDeleteIds)) {
				$this->db->update('ubli_catalogs', ['deleted_at' => new \DateTime()])
					->where('id IN %in', $toSoftDeleteIds)
					->execute();
				$softDeleted = $this->db->getAffectedRows();
			}

			$this->db->commit();

			return [
				'promoted' => $promoted,
				'total_fish' => count($canonicalByNormName),
				'remapped_data' => $remappedData,
				'migrated_consts' => $migratedConsts,
				'deleted_redundant_consts' => $deletedRedundantConsts,
				'deleted_default_82' => $deletedDefault82,
				'soft_deleted' => $softDeleted,
			];
		} catch (\Throwable $e) {
			$this->db->rollback();
			throw $e;
		}
	}

	/**
	 * Vloží záznam do auditního logu.
	 */
	public function insertAuditLog(
		string $action,
		string $entityTable,
		?int $entityId = null,
		?array $oldValues = null,
		?array $newValues = null,
		?int $userId = null,
		?int $subjectId = null,
		?string $ipAddress = null
	): int {
		$data = [
			'action' => $action,
			'entity_table' => $entityTable,
			'entity_id' => $entityId,
			'old_values' => $oldValues !== null ? json_encode($oldValues, JSON_UNESCAPED_UNICODE) : null,
			'new_values' => $newValues !== null ? json_encode($newValues, JSON_UNESCAPED_UNICODE) : null,
			'user_id' => $userId,
			'subject_id' => $subjectId,
			'ip_address' => $ipAddress,
			'created_at' => new \DateTime(),
		];
		$this->db->insert('ubli_audit_log', $data)->execute();
		return $this->db->getInsertId();
	}

	/**
	 * Vrátí dotaz pro výpis auditního logu.
	 */
	public function getAuditLogsQuery(array $filters = []): Dibi\Fluent
	{
		$query = $this->db->select('a.*, u.name as user_name, s.name as subject_name')
			->from('ubli_audit_log', 'a')
			->leftJoin('ubli_contacts', 'u')->on('a.user_id = u.id')
			->leftJoin('ubli_catalogs', 's')->on('a.subject_id = s.id');

		if (!empty($filters['scoped_subject_id'])) {
			$query->where('a.subject_id = %i', (int)$filters['scoped_subject_id']);
		}

		if (!empty($filters['entity_table'])) {
			if (is_array($filters['entity_table'])) {
				$clean = array_values(array_filter($filters['entity_table'], fn($v) => $v !== '' && $v !== null));
				if (!empty($clean)) {
					$query->where('a.entity_table IN %in', $clean);
				}
			} else {
				$query->where('a.entity_table = %s', $filters['entity_table']);
			}
		}

		if (!empty($filters['action'])) {
			if (is_array($filters['action'])) {
				$clean = array_values(array_filter($filters['action'], fn($v) => $v !== '' && $v !== null));
				if (!empty($clean)) {
					$query->where('a.action IN %in', $clean);
				}
			} else {
				$query->where('a.action = %s', $filters['action']);
			}
		}

		if (!empty($filters['user_id'])) {
			if (is_array($filters['user_id'])) {
				$clean = array_values(array_filter($filters['user_id'], fn($v) => $v !== '' && $v !== null));
				if (!empty($clean)) {
					$query->where('a.user_id IN %in', array_map('intval', $clean));
				}
			} else {
				$query->where('a.user_id = %i', (int)$filters['user_id']);
			}
		}

		if (!empty($filters['subject_id'])) {
			if (is_array($filters['subject_id'])) {
				$clean = array_values(array_filter($filters['subject_id'], fn($v) => $v !== '' && $v !== null));
				if (!empty($clean)) {
					$query->where('a.subject_id IN %in', array_map('intval', $clean));
				}
			} else {
				$query->where('a.subject_id = %i', (int)$filters['subject_id']);
			}
		}

		if (!empty($filters['entity_id'])) {
			$query->where('a.entity_id = %i', (int)$filters['entity_id']);
		}

		if (!empty($filters['date_from'])) {
			$query->where('a.created_at >= %s', $filters['date_from'] . ' 00:00:00');
		}

		if (!empty($filters['date_to'])) {
			$query->where('a.created_at <= %s', $filters['date_to'] . ' 23:59:59');
		}

		if (!empty($filters['search'])) {
			$val = '%' . $filters['search'] . '%';
			$query->where('a.old_values LIKE %s OR a.new_values LIKE %s OR a.ip_address LIKE %s OR u.name LIKE %s', $val, $val, $val, $val);
		}

		return $query;
	}

	public function findAuditLogById(int $id): ?Dibi\Row
	{
		return $this->db->select('a.*, u.name as user_name, u.email as user_email, s.name as subject_name')
			->from('ubli_audit_log', 'a')
			->leftJoin('ubli_contacts', 'u')->on('a.user_id = u.id')
			->leftJoin('ubli_catalogs', 's')->on('a.subject_id = s.id')
			->where('a.id = %i', $id)
			->fetch();
	}

	public function findAuditUsersPairs(): array
	{
		return $this->db->select('DISTINCT u.id, u.name')
			->from('ubli_contacts', 'u')
			->innerJoin('ubli_audit_log', 'a')->on('a.user_id = u.id')
			->where('u.name IS NOT NULL AND u.name != ""')
			->orderBy('u.name ASC')
			->fetchPairs('id', 'name');
	}

	public function findAuditSubjectsPairs(): array
	{
		return $this->db->select('DISTINCT s.id, s.name')
			->from('ubli_catalogs', 's')
			->innerJoin('ubli_audit_log', 'a')->on('a.subject_id = s.id')
			->where('s.name IS NOT NULL AND s.name != ""')
			->orderBy('s.name ASC')
			->fetchPairs('id', 'name');
	}
}

