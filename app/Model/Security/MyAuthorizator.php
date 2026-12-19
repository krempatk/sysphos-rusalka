<?php

declare(strict_types=1);

namespace App\Model\Security;

use Nette;
use App\Model\DbRepository;

enum SCOPE: string {
	case ALL = 'all';
	case SUBJECT = 'subject';
	case ASSIGNED = 'assigned';
}

final class MyAuthorizator implements Nette\Security\Authorizator
{
	public function __construct(
		private Nette\Security\UserStorage $storage,
		private DbRepository $dbRepository,
	) {
	}

	/**
	 * Definuje strukturu modulů a oprávnění v celé aplikaci.
	 * Klíč je název modulu, hodnota je pole privilegií.
	 * Každé privilegium má unikátní číselné ID a popisek.
	 */
	public const MODULES = [
		'Rybníky' => [
			1 => 'Číst rybníky',
			2 => 'Editovat rybníky',
			3 => 'Mazat rybníky',
		],
		'Rybníkář' => [
			11 => 'Číst data bilance',
			12 => 'Zapisovat / editovat bilanci',
			13 => 'Mazat bilanci',
		],
		'Monitoring' => [
			4 => 'Číst měření a profily',
			5 => 'Zapisovat / editovat měření',
			6 => 'Mazat měření',
			10 => 'Export dat',
			14 => 'Zakládat monitorovací profily',
			15 => 'Editovat monitorovací profily',
			16 => 'Mazat monitorovací profily',
		],
		'Administrace' => [
			7 => 'Číst administraci',       // Zobrazit uživatele, číselníky, konstanty, koš
			8 => 'Editovat administraci',   // Přidat/upravit uživatele, číselníky, konstanty, obnovit z koše
			9 => 'Mazat v administraci',    // Smazat uživatele, číselníky, konstanty, spravovat koš
		],
	];

	/**
	 * Vrací plochý seznam všech definovaných oprávnění pro použití ve formulářích.
	 * @return array<int, string>
	 */
	public static function getPermissionsList(): array
	{
		$list = [];
		foreach (self::MODULES as $module => $privileges) {
			foreach ($privileges as $id => $label) {
				$list[$id] = "$module - $label";
			}
		}
		return $list;
	}

	/**
	 * Mapa pro rychlé vyhledání požadovaného ID oprávnění.
	 * Klíč: "PresenterName:ActionName", Hodnota: ID oprávnění nebo pole ID oprávnění (stačí libovolné z nich).
	 */
	private const RESOURCE_MAP = [
		// Rybníky - Číst (1)
		'Pond:default' => 1,
		'Pond:show' => 1,
		'Document:default' => 1,

		// Rybníky - Editovat (2)
		'Pond:add' => 2,
		'Pond:edit' => 2,

		// Rybníky - Mazat (3)
		'Pond:delete' => 3,
		'Document:delete' => 3,

		// Rybníkář - Číst (11, zpětná kompatibilita s 1)
		'Balance:default' => [11, 1],
		'Balance:show' => [11, 1],

		// Rybníkář - Editovat (12, zpětná kompatibilita s 2)
		'Balance:edit' => [12, 2],
		'Balance:recalculateAll' => [12, 2],

		// Rybníkář - Mazat (13, zpětná kompatibilita s 3)
		'Balance:delete' => [13, 3],

		// Monitoring - Číst (4)
		'Measurement:default' => 4,
		'Measurement:show' => 4,

		// Monitoring - Zápis/Editace měření (5)
		'Measurement:add' => 5,
		'Measurement:edit' => 5,

		// Monitoring - Mazání měření (6)
		'Measurement:delete' => 6,

		// Monitorovací profily
		'MeasurementPoint:default' => [4, 7, 14, 15],
		'MeasurementPoint:show' => [4, 7, 14, 15],
		'MeasurementPoint:add' => [14, 8],
		'MeasurementPoint:edit' => [15, 14, 8],
		'MeasurementPoint:delete' => [16, 9],

		// Administrace - Číst (7)
		'Admin:default' => 7,
		'Contact:default' => 7,
		'Role:default' => 7,
		'Catalog:default' => 7,
		'BalanceConstant:default' => 7,
		'Trash:default' => 7,
		'AuditLog:default' => 7,
		'AuditLog:detail' => 7,

		// Administrace - Editovat (8)
		'Admin:add' => 8,
		'Admin:edit' => 8,
		'Contact:add' => 8,
		'Contact:edit' => 8,
		'Role:add' => 8,
		'Role:edit' => 8,
		'Catalog:add' => 8,
		'Catalog:edit' => 8,
		'BalanceConstant:add' => 8,
		'BalanceConstant:edit' => 8,
		'Trash:restore' => 8,

		// Administrace - Mazat (9)
		'Admin:delete' => 9,
		'Contact:delete' => 9,
		'Role:delete' => 9,
		'Catalog:delete' => 9,
		'BalanceConstant:delete' => 9,
		'Trash:forceDelete' => 9,
		'Trash:bulkFormSucceeded' => 9,

		// Monitoring / Analytika - Export dat (10)
		'Analytics:export' => 10,
		'Monitoring:export' => 10,
		'Dashboard:export' => 10,
		'Pond:export' => 10,
	];

	/**
	 * @param int|null $resourceId ID konkrétního záznamu, pokud se ověřuje přístup na úrovni dat.
	 */
	public function isAllowed($role, $resource, $privilege): bool
	{
		// Zpracujeme nový formát předávání zdroje s ID
		$resourceName = is_array($resource) ? $resource['resource'] : $resource;
		$resourceId = is_array($resource) ? ($resource['id'] ?? null) : null;

		[$loggedIn, $identity] = $this->storage->getState();
		if (!$loggedIn) {
			return $resource === 'Sign' && in_array($privilege, ['in', 'out'], true);
		}
		if (!$identity) {
			return false; // Pro jistotu, pokud by uživatel byl přihlášen bez identity.
		}
		if ($resource === 'Dashboard') {
			return true; // Každý přihlášený uživatel má přístup na Dashboard (společná funkcionalita)
		}

		$userRolesJson = $identity->getData()['roles'] ?? '[]';
		$userRoleIds = json_decode($userRolesJson, true);

		if (empty($userRoleIds) || !is_array($userRoleIds)) {
			return false; // Uživatel bez rolí nemá žádná oprávnění.
		}

		$rolesDefinitions = $this->dbRepository->findRolesByIds($userRoleIds);

		// KROK 1: Má uživatel vůbec oprávnění pro danou akci (např. 'Pond:edit')?
		$key = "$resourceName:$privilege";
		if (!isset(self::RESOURCE_MAP[$key])) {
			return false; // Akce není v mapě oprávnění.
		}
		$required = self::RESOURCE_MAP[$key];
		$requiredList = is_array($required) ? $required : [$required];

		$hasPermissionForAction = false;
		foreach ($rolesDefinitions as $roleDef) {
			$rolePermissions = json_decode($roleDef->permissions, true);
			if (is_array($rolePermissions)) {
				foreach ($requiredList as $reqId) {
					if (in_array($reqId, $rolePermissions, true)) {
						$hasPermissionForAction = true;
						break 2;
					}
				}
			}
		}

		if (!$hasPermissionForAction) {
			return false; // Uživatel nemá oprávnění pro tuto akci.
		}

		// KROK 2: Pokud se jedná o akci nad konkrétním záznamem, ověříme přístup k němu.
		if ($resourceId === null) {
			return true; // Akce se netýká konkrétního záznamu, takže oprávnění stačí.
		}

		// Ověření přístupu k datům (Row-Level Security)
		$userSubjectId = $identity->getData()['subject_id'] ?? null;

		foreach ($rolesDefinitions as $roleDef) {
			$policies = json_decode($roleDef->access_policies ?? '{}', true);

			// Mapování zdroje na konkrétní nakonfigurovanou politiku
			$scope = null;
			if ($resourceName === 'Pond' || $resourceName === 'Balance') {
				$scope = $policies['ponds']['scope'] ?? null;
			} elseif ($resourceName === 'MeasurementPoint' || $resourceName === 'Measurement') {
				$scope = $policies['monitoring']['scope'] ?? $policies['ponds']['scope'] ?? null;
			} elseif ($resourceName === 'Contact' || $resourceName === 'User') {
				$scope = $policies['contacts']['scope'] ?? $policies['ponds']['scope'] ?? null;
			} else {
				$policy = $policies[strtolower($resourceName) . 's'] ?? null;
				$scope = $policy['scope'] ?? null;
			}

			if ($scope === SCOPE::ALL->value) {
				return true; // Role má přístup ke všem záznamům v IS.
			}

			if ($scope === SCOPE::SUBJECT->value && ($resourceName === 'Pond' || $resourceName === 'Balance')) {
				if ($userSubjectId && $this->dbRepository->isPondInSubject((int)$resourceId, (int)$userSubjectId)) {
					return true;
				}
			}

			if ($scope === SCOPE::SUBJECT->value && $resourceName === 'MeasurementPoint') {
				// Pro čtení detailu profilu (show/default) umožníme zobrazení, aby uživatel viděl metadata a mohl požádat o nasdílení
				if (in_array($privilege, ['show', 'default', 'detail'], true)) {
					return true;
				}

				$point = $this->dbRepository->findMeasurementPointById((int)$resourceId);
				if ($point) {
					// Editace a mazání je povolena pouze vlastníku profilu
					if ($userSubjectId && (int)$point->subject_id === (int)$userSubjectId) {
						return true;
					}
					if ($userSubjectId && $point->pond_id && $this->dbRepository->isPondInSubject((int)$point->pond_id, (int)$userSubjectId)) {
						return true;
					}
				}
			}

			if ($scope === SCOPE::SUBJECT->value && $resourceName === 'Measurement') {
				$measurement = $this->dbRepository->findMeasurementById((int)$resourceId);
				$pointId = $measurement ? (int)$measurement->point_id : (int)$resourceId;
				$point = $this->dbRepository->findMeasurementPointById($pointId);
				if ($point) {
					// 1. Vlastník profilu
					if ($userSubjectId && (int)$point->subject_id === (int)$userSubjectId) {
						return true;
					}
					// 2. Rybník v gesci subjektu
					if ($userSubjectId && $point->pond_id && $this->dbRepository->isPondInSubject((int)$point->pond_id, (int)$userSubjectId)) {
						return true;
					}
					// 3. Nasdílený profil (čtení dat)
					if ($userSubjectId && !empty($point->shared_subjects) && !in_array($privilege, ['edit', 'delete'], true)) {
						$shared = is_array($point->shared_subjects) ? $point->shared_subjects : json_decode((string)$point->shared_subjects, true);
						if (is_array($shared) && in_array((int)$userSubjectId, array_map('intval', $shared), true)) {
							return true;
						}
					}
				}
			}

			if ($scope === SCOPE::SUBJECT->value && ($resourceName === 'Contact' || $resourceName === 'User')) {
				$contact = $this->dbRepository->findContactById((int)$resourceId);
				if ($contact && $userSubjectId && (int)$contact->subject_id === (int)$userSubjectId) {
					return true;
				}
			}

			if ($scope === SCOPE::ASSIGNED->value && ($resourceName === 'Pond' || $resourceName === 'Balance')) {
				$pond = $this->dbRepository->findPondById((int)$resourceId);
				if ($pond && $this->isResourceAssignedToUser($identity->getId(), $pond)) {
					return true; // Uživatel je k záznamu přiřazen.
				}
			}
		}

		return false; // Žádná politika neumožnila přístup k tomuto konkrétnímu záznamu.
	}

	/**
	 * Pomocná metoda pro kontrolu přiřazení zdroje k uživateli.
	 */
	private function isResourceAssignedToUser(int $userId, \Dibi\Row $resource): bool
	{
		return $this->dbRepository->isUserAssignedToPond($userId, $resource->id);
	}
}