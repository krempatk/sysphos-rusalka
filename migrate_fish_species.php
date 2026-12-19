<?php

declare(strict_types=1);

/**
 * Jednorázová idempotentní migrace pro sjednocení druhů ryb do sdíleného číselníku `fish_species`
 * a sjednocení rybích konstant Pcelk [g/kg] pod kanonickou položku 13321 (skupina 13298).
 *
 * Spuštění z CLI: php migrate_fish_species.php
 */

require __DIR__ . '/vendor/autoload.php';

$bootstrap = new App\Bootstrap;
$container = $bootstrap->bootWebApplication();
$db = $container->getByType(Dibi\Connection::class);
$repo = $container->getByType(App\Model\DbRepository::class);

$fishSelectItemIds = App\Model\DbRepository::FISH_SELECT_ITEM_IDS; // [13318, 13331, 13339, 13346]
$canonicalGroupId = App\Model\DbRepository::CANONICAL_FISH_GROUP_ID; // 13298
$canonicalConstItemId = App\Model\DbRepository::CANONICAL_FISH_CONSTANT_ITEM_ID; // 13321
$redundantConstItemIds = App\Model\DbRepository::REDUNDANT_FISH_CONSTANT_ITEM_IDS; // [13334, 13342, 13349]

$normalizeName = static fn(string $name): string => mb_strtolower(trim($name));

// 0. Snapshot Pcelk před migrací pro kontrolu
$pcelkBefore = (float) $db->fetchSingle("
	SELECT COALESCE(SUM(CAST(d.value AS DECIMAL(15,4))), 0)
	FROM ubli_balance_data d
	JOIN ubli_catalogs i ON d.balance_item_id = i.id
	WHERE d.pond_id > 0 AND i.name LIKE '%Pcelk [kg/rok]%'
");
echo "Celkový součet Pcelk [kg/rok] před migrací: " . number_format($pcelkBefore, 4, '.', '') . "\n";

$db->begin();
try {
	// 1. Načteme již existující fish_species (pro idempotenci)
	$canonicalByNormName = []; // normName => id
	$existingFish = $db->fetchAll("SELECT id, name FROM ubli_catalogs WHERE catalog_type = 'fish_species' AND deleted_at IS NULL ORDER BY id ASC");
	foreach ($existingFish as $ef) {
		$canonicalByNormName[$normalizeName((string)$ef->name)] = (int)$ef->id;
	}

	// 2. Načteme všechny aktivní balance_value pod rybími skupinami (nejdříve 13318, pak 13331, 13339, 13346)
	$oldValues = $db->fetchAll("
		SELECT id, name, parent_id
		FROM ubli_catalogs
		WHERE catalog_type = 'balance_value'
		  AND parent_id IN %in
		  AND deleted_at IS NULL
		ORDER BY FIELD(parent_id, 13318, 13331, 13339, 13346), id ASC
	", $fishSelectItemIds);

	$promotedCount = 0;
	$oldIdToCanonical = []; // old_id => canonical_id
	$toSoftDeleteIds = [];

	foreach ($oldValues as $row) {
		$oldId = (int)$row->id;
		$norm = $normalizeName((string)$row->name);

		if (!isset($canonicalByNormName[$norm])) {
			// Povýšíme tento záznam in-place na sdílený číselník fish_species
			$db->update('ubli_catalogs', [
				'catalog_type' => 'fish_species',
				'parent_id' => null,
			])->where('id = %i', $oldId)->execute();

			$canonicalByNormName[$norm] = $oldId;
			$oldIdToCanonical[$oldId] = $oldId;
			$promotedCount++;
		} else {
			$canonicalId = $canonicalByNormName[$norm];
			$oldIdToCanonical[$oldId] = $canonicalId;
			if ($oldId !== $canonicalId) {
				$toSoftDeleteIds[] = $oldId;
			}
		}
	}

	// 3. Přemapujeme ubli_balance_data.value u rybích položek (pond_id > 0)
	$remappedDataRows = 0;
	$balanceRows = $db->fetchAll("
		SELECT id, value
		FROM ubli_balance_data
		WHERE pond_id > 0 AND balance_item_id IN %in
	", $fishSelectItemIds);

	foreach ($balanceRows as $br) {
		$val = trim((string)$br->value);
		if (is_numeric($val)) {
			$oldId = (int)$val;
			if (isset($oldIdToCanonical[$oldId]) && $oldIdToCanonical[$oldId] !== $oldId) {
				$db->update('ubli_balance_data', ['value' => (string)$oldIdToCanonical[$oldId]])
					->where('id = %i', (int)$br->id)
					->execute();
				$remappedDataRows++;
			}
		}
	}

	// 4. Sjednocení rybích konstant Pcelk [g/kg] (pond_id = 0, year = 0) pod položku 13321
	$existingCanonicalConsts = $db->select('row_index, value')
		->from('ubli_balance_data')
		->where('pond_id = 0 AND year = 0 AND balance_item_id = %i', $canonicalConstItemId)
		->fetchPairs('row_index', 'value');

	$redundantConsts = $db->fetchAll("
		SELECT id, row_index, value
		FROM ubli_balance_data
		WHERE pond_id = 0 AND year = 0 AND balance_item_id IN %in AND row_index < 999000
	", $redundantConstItemIds);

	$migratedConsts = 0;
	foreach ($redundantConsts as $rc) {
		$oldOptId = (int)$rc->row_index;
		$canonicalOptId = $oldIdToCanonical[$oldOptId] ?? $oldOptId;
		if (!isset($existingCanonicalConsts[$canonicalOptId]) && $rc->value !== null && $rc->value !== '') {
			$db->insert('ubli_balance_data', [
				'pond_id' => 0,
				'year' => 0,
				'balance_group_id' => $canonicalGroupId,
				'balance_item_id' => $canonicalConstItemId,
				'row_index' => $canonicalOptId,
				'value' => (string)$rc->value,
				'created_at' => new \DateTime(),
			])->execute();
			$existingCanonicalConsts[$canonicalOptId] = (string)$rc->value;
			$migratedConsts++;
		}
	}

	// Smažeme duplicitní rybí konstanty pro položky 13334, 13342, 13349
	$deletedRedundantConsts = 0;
	if (!empty($redundantConstItemIds)) {
		$db->delete('ubli_balance_data')
			->where('pond_id = 0 AND year = 0 AND balance_item_id IN %in', $redundantConstItemIds)
			->execute();
		$deletedRedundantConsts = $db->getAffectedRows();
	}

	// 5. Soft-delete starých duplicitních balance_value řádků
	$softDeletedCount = 0;
	if (!empty($toSoftDeleteIds)) {
		$db->update('ubli_catalogs', ['deleted_at' => new \DateTime()])
			->where('id IN %in', $toSoftDeleteIds)
			->execute();
		$softDeletedCount = $db->getAffectedRows();
	}

	$db->commit();

	echo "Migrace DB úspěšně dokončena:\n";
	echo "  - Povýšeno do fish_species: $promotedCount (celkem v fish_species: " . count($canonicalByNormName) . ")\n";
	echo "  - Přemapováno řádků ubli_balance_data: $remappedDataRows\n";
	echo "  - Doplněno chybějících konstant pod 13321: $migratedConsts\n";
	echo "  - Odstraněno duplicitních rybích konstant: $deletedRedundantConsts\n";
	echo "  - Soft-smazáno duplicitních balance_value: $softDeletedCount\n";
} catch (\Throwable $e) {
	$db->rollback();
	fwrite(STDERR, "Chyba při migraci (rollback proveden): " . $e->getMessage() . "\n");
	exit(1);
}

// 6. Přepočet všech bilancí a ověření součtu Pcelk
$repo->recalculateAllBalances();
$pcelkAfter = (float) $db->fetchSingle("
	SELECT COALESCE(SUM(CAST(d.value AS DECIMAL(15,4))), 0)
	FROM ubli_balance_data d
	JOIN ubli_catalogs i ON d.balance_item_id = i.id
	WHERE d.pond_id > 0 AND i.name LIKE '%Pcelk [kg/rok]%'
");
echo "Celkový součet Pcelk [kg/rok] po migraci a přepočtu: " . number_format($pcelkAfter, 4, '.', '') . "\n";
echo "Rozdíl: " . number_format($pcelkAfter - $pcelkBefore, 4, '.', '') . "\n";
