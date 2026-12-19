<?php

declare(strict_types=1);

namespace App\Presentation\AuditLog;

use App\Model\DbRepository;
use App\Presentation\Base\SecuredPresenter;
use App\Presentation\Traits\ListPresenterTrait;
use App\Presentation\Traits\UserSettingsTrait;
use Dibi;
use Nette;
use Nette\Http\IResponse;
use Nette\Utils\Json;
use Nette\Utils\Paginator;

final class AuditLogPresenter extends SecuredPresenter
{
	use ListPresenterTrait;
	use UserSettingsTrait;

	#[Nette\Application\Attributes\Persistent]
	public int $page = 1;
	#[Nette\Application\Attributes\Persistent]
	public int $itemsPerPage = 15;
	#[Nette\Application\Attributes\Persistent]
	public string $sortBy = 'created_at';
	#[Nette\Application\Attributes\Persistent]
	public string $sortDir = 'DESC';

	#[Nette\Application\Attributes\Persistent]
	public array $filter = [];

	private const ALLOWED_SORT_COLUMNS = ['id', 'created_at', 'action', 'entity_table', 'entity_id', 'user_name', 'subject_name', 'ip_address'];

	public const TABLE_LABELS = [
		'ubli_ponds' => 'Rybníky',
		'ubli_catalogs' => 'Číselníky',
		'ubli_contacts' => 'Kontakty / Uživatelé',
		'ubli_roles' => 'Role',
		'ubli_measurement_points' => 'Monitorovací profily',
		'ubli_measurements' => 'Měření',
		'ubli_documents' => 'Dokumenty',
		'ubli_balance_data' => 'Bilance',
	];

	public const ACTION_LABELS = [
		'INSERT' => 'Vytvoření (INSERT)',
		'UPDATE' => 'Úprava (UPDATE)',
		'DELETE' => 'Smazání (DELETE)',
		'RESTORE' => 'Obnovení (RESTORE)',
		'LOGIN' => 'Přihlášení (LOGIN)',
	];

	protected ?Paginator $paginator = null;
	private array $filterConfig = [];

	public function __construct(
		private DbRepository $dbRepository,
	) {
		parent::__construct();
	}

	/**
	 * Zjistí, zda má přihlášený uživatel globální rozsah správy.
	 */
	public function isGlobalAdmin(): bool
	{
		$identity = $this->getUser()->getIdentity();
		if (!$identity) return false;
		$userRolesJson = $identity->getData()['roles'] ?? '[]';
		$userRoleIds = json_decode($userRolesJson, true);
		if (empty($userRoleIds) || !is_array($userRoleIds)) return false;

		$rolesDefinitions = $this->dbRepository->findRolesAccessPolicies($userRoleIds);
		foreach ($rolesDefinitions as $roleDef) {
			$policies = json_decode($roleDef->access_policies ?? '{}', true);
			$scope = $policies['contacts']['scope'] ?? $policies['ponds']['scope'] ?? null;
			if ($scope === 'all') {
				return true;
			}
		}
		return false;
	}

	/**
	 * Vrátí ID subjektu pro lokálního administrátora (nebo null pro globálního administrátora).
	 */
	private function getScopedSubjectId(): ?int
	{
		if ($this->isGlobalAdmin()) {
			return null;
		}
		$identity = $this->getUser()->getIdentity();
		$subjectId = $identity ? ($identity->getData()['subject_id'] ?? null) : null;
		return $subjectId ? (int)$subjectId : 0;
	}

	/**
	 * Vrátí název subjektu přihlášeného lokálního administrátora.
	 */
	private function getScopedSubjectName(): ?string
	{
		$subjectId = $this->getScopedSubjectId();
		if (!$subjectId) return null;
		$subject = $this->dbRepository->findCatalogById($subjectId);
		return $subject ? $subject->name : null;
	}

	public function actionDefault(): void
	{
		$settings = $this->getUserSettings();
		$storedItemsPerPage = $settings['auditLogList']['itemsPerPage'] ?? null;

		if ($storedItemsPerPage !== null && $this->getParameter('itemsPerPage') === null) {
			$this->itemsPerPage = $storedItemsPerPage;
		}

		if ($this->itemsPerPage !== $storedItemsPerPage) {
			if (!isset($settings['auditLogList']) || !is_array($settings['auditLogList'])) {
				$settings['auditLogList'] = [];
			}
			$settings['auditLogList']['itemsPerPage'] = $this->itemsPerPage;
			$this->saveUserSettings($settings);
		}
	}

	public function renderDefault(): void
	{
		$this->sanitizeSorting(self::ALLOWED_SORT_COLUMNS, 'created_at');
		$scopedSubjectId = $this->getScopedSubjectId();

		$userPairs = $this->dbRepository->findAuditUsersPairs();
		$subjectPairs = $this->dbRepository->findAuditSubjectsPairs();

		$this->filterConfig = [
			'search' => ['type' => 'text', 'label' => 'Hledat v datech / IP', 'placeholder' => 'Hledat...'],
			'action' => ['type' => 'select', 'label' => 'Akce', 'items' => self::ACTION_LABELS, 'multiple' => true],
			'entity_table' => ['type' => 'select', 'label' => 'Typ záznamu', 'items' => self::TABLE_LABELS, 'multiple' => true],
			'entity_id' => ['type' => 'number', 'label' => 'ID záznamu', 'placeholder' => 'ID'],
			'user_id' => ['type' => 'select', 'label' => 'Uživatel', 'items' => $userPairs, 'multiple' => true],
			'date_from' => ['type' => 'date', 'label' => 'Od data'],
			'date_to' => ['type' => 'date', 'label' => 'Do data'],
		];

		if ($this->isGlobalAdmin()) {
			$this->filterConfig['subject_id'] = ['type' => 'select', 'label' => 'Subjekt', 'items' => $subjectPairs, 'multiple' => true];
		}

		$effectiveFilters = $this->filter;
		if ($scopedSubjectId !== null) {
			$effectiveFilters['scoped_subject_id'] = $scopedSubjectId;
		}

		$query = $this->dbRepository->getAuditLogsQuery($effectiveFilters);

		$this->paginator = new Paginator();
		$this->paginator->setPage($this->page);
		$this->paginator->setItemsPerPage($this->itemsPerPage);
		$this->paginator->setItemCount($query->count());

		$items = $query
			->orderBy($this->sortBy, $this->sortDir)
			->limit($this->paginator->getLength())
			->offset($this->paginator->getOffset())
			->fetchAll();

		// Obohacení položek o souhrn změn pro tabulku
		foreach ($items as $item) {
			$item->changes_summary = $this->getChangesSummary($item);
		}

		$this->template->items = $items;
		$this->template->paginator = $this->paginator;
		$this->template->sortBy = $this->sortBy;
		$this->template->sortDir = $this->sortDir;
		$this->template->filter = $this->filter;
		$this->template->filterConfig = $this->filterConfig;
		$this->template->tableLabels = self::TABLE_LABELS;
		$this->template->actionLabels = self::ACTION_LABELS;
		$this->template->isGlobalAdmin = $this->isGlobalAdmin();
		$this->template->scopedSubjectName = $this->getScopedSubjectName();

		if ($this->isAjax()) {
			$this->redrawControl('filterButton');
			$this->redrawControl('list');
		}
	}

	public function handleDetail(int $id): void
	{
		$log = $this->dbRepository->findAuditLogById($id);
		if (!$log) {
			$this->error('Záznam audit logu nebyl nalezen.', IResponse::S404_NotFound);
		}

		$scopedSubjectId = $this->getScopedSubjectId();
		if ($scopedSubjectId !== null && (int)$log->subject_id !== $scopedSubjectId) {
			$this->error('K tomuto záznamu nemáte přístup.', IResponse::S403_Forbidden);
		}

		$oldValues = $log->old_values ? json_decode($log->old_values, true) : null;
		$newValues = $log->new_values ? json_decode($log->new_values, true) : null;

		$this->template->modalLog = $log;
		$this->template->modalDiff = $this->prepareDiff($oldValues, $newValues, $log->action);
		$this->template->tableLabels = self::TABLE_LABELS;
		$this->template->actionLabels = self::ACTION_LABELS;

		if ($this->isAjax()) {
			$this->redrawControl('detailModal');
			$this->getPayload()->openDetailModal = true;
		} else {
			$this->redirect('detail', ['id' => $id]);
		}
	}

	public function actionDetail(int $id): void
	{
		$log = $this->dbRepository->findAuditLogById($id);
		if (!$log) {
			$this->error('Záznam audit logu nebyl nalezen.', IResponse::S404_NotFound);
		}

		$scopedSubjectId = $this->getScopedSubjectId();
		if ($scopedSubjectId !== null && (int)$log->subject_id !== $scopedSubjectId) {
			$this->error('K tomuto záznamu nemáte přístup.', IResponse::S403_Forbidden);
		}

		$oldValues = $log->old_values ? json_decode($log->old_values, true) : null;
		$newValues = $log->new_values ? json_decode($log->new_values, true) : null;

		$this->template->log = $log;
		$this->template->diff = $this->prepareDiff($oldValues, $newValues, $log->action);
		$this->template->tableLabels = self::TABLE_LABELS;
		$this->template->actionLabels = self::ACTION_LABELS;
	}

	/**
	 * Připraví stručné shrnutí změn pro řádek tabulky.
	 */
	private function getChangesSummary(Dibi\Row $item): array
	{
		$old = $item->old_values ? json_decode($item->old_values, true) : null;
		$new = $item->new_values ? json_decode($item->new_values, true) : null;

		if ($item->action === 'INSERT') {
			$count = is_array($new) ? count($new) : 0;
			return [
				'type' => 'insert',
				'text' => $count > 0 ? "Vloženo $count hodnot" : 'Nový záznam',
				'fields' => is_array($new) ? array_slice(array_keys($new), 0, 5) : [],
			];
		}

		if ($item->action === 'DELETE') {
			return [
				'type' => 'delete',
				'text' => 'Záznam smazán',
				'fields' => [],
			];
		}

		if ($item->action === 'UPDATE') {
			$changedKeys = [];
			if (is_array($old) && is_array($new)) {
				foreach ($new as $k => $v) {
					$oldVal = $old[$k] ?? null;
					if ($this->normalizeForCompare($oldVal) !== $this->normalizeForCompare($v)) {
						$changedKeys[] = $k;
					}
				}
				foreach ($old as $k => $v) {
					if (!array_key_exists($k, $new) && !in_array($k, $changedKeys, true)) {
						$changedKeys[] = $k;
					}
				}
			} elseif (is_array($new)) {
				$changedKeys = array_keys($new);
			}

			$count = count($changedKeys);
			return [
				'type' => 'update',
				'count' => $count,
				'text' => $count > 0 ? "Změněno $count polí" : 'Bez změny hodnot',
				'fields' => $changedKeys,
			];
		}

		return [
			'type' => 'other',
			'text' => $item->action,
			'fields' => [],
		];
	}

	/**
	 * Sestaví strukturovaný diff polí.
	 */
	private function prepareDiff(?array $old, ?array $new, string $action): array
	{
		$allKeys = array_unique(array_merge(
			is_array($old) ? array_keys($old) : [],
			is_array($new) ? array_keys($new) : []
		));
		sort($allKeys);

		$diff = [];
		foreach ($allKeys as $key) {
			$hasOld = is_array($old) && array_key_exists($key, $old);
			$hasNew = is_array($new) && array_key_exists($key, $new);

			$oldVal = $hasOld ? $old[$key] : null;
			$newVal = $hasNew ? $new[$key] : null;

			// Bezpečnostní maskování hesel
			if (str_contains(strtolower($key), 'password')) {
				$oldVal = $hasOld && $oldVal !== null ? '***' : null;
				$newVal = $hasNew && $newVal !== null ? '***' : null;
			}

			$isChanged = $this->normalizeForCompare($oldVal) !== $this->normalizeForCompare($newVal);

			$status = 'unchanged';
			if (!$hasOld && $hasNew) {
				$status = 'added';
			} elseif ($hasOld && !$hasNew) {
				$status = 'removed';
			} elseif ($isChanged) {
				$status = 'modified';
			}

			$diff[] = [
				'key' => $key,
				'old' => $oldVal,
				'new' => $newVal,
				'has_old' => $hasOld,
				'has_new' => $hasNew,
				'status' => $status,
				'is_changed' => $isChanged,
			];
		}

		return $diff;
	}

	private function normalizeForCompare(mixed $val): string
	{
		if ($val === null) return '';
		if (is_bool($val)) return $val ? '1' : '0';
		if (is_array($val)) return json_encode($val);
		return (string)$val;
	}
}
