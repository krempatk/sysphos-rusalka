<?php

declare(strict_types=1);

namespace App\Presentation\MeasurementPoint;

use App\Model\DbRepository;
use App\Presentation\Base\SecuredPresenter;
use App\Presentation\Traits\ListPresenterTrait;
use App\Presentation\Traits\MapTrait;
use App\Presentation\Traits\UserSettingsTrait;
use Nette;
use Nette\Application\UI\Form;
use Nette\Utils\ArrayHash;
use Nette\Utils\Paginator;
use Nette\Utils\Json;

final class MeasurementPointPresenter extends SecuredPresenter
{
	use ListPresenterTrait;
	use MapTrait;
	use UserSettingsTrait;

	#[Nette\Application\Attributes\Persistent]
	public int $page = 1;
	#[Nette\Application\Attributes\Persistent]
	public int $itemsPerPage = 15;
	#[Nette\Application\Attributes\Persistent]
	public string $sortBy = 'id';
	#[Nette\Application\Attributes\Persistent]
	public string $sortDir = 'DESC';

	#[Nette\Application\Attributes\Persistent]
	public array $filter = [];

	#[Nette\Application\Attributes\Persistent]
	public bool $showMap = false;

	private string $geoJsonApiUrl;

	private const ALLOWED_SORT_COLUMNS = ['id', 'name', 'source', 'pond_name', 'type'];
	private array $filterConfig = [
		'name' => ['type' => 'text', 'label' => 'Název', 'db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
		'source' => ['type' => 'text', 'label' => 'Zdroj dat', 'db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
		'pond_id' => ['type' => 'select', 'label' => 'Rybník', 'db_operator' => '=', 'db_format' => '%s'],
		'type' => ['type' => 'select', 'label' => 'Typ', 'db_operator' => '=', 'db_format' => '%s'],
	];

	private const TYPES = [
		2 => 'Řeka',
		1 => 'Rybník',
		0 => 'MMS'
	];

	protected ?Paginator $paginator = null;

	public function __construct(
		private DbRepository $dbRepository,
		private array $apiCredentials
	) {
		parent::__construct();
		$this->geoJsonApiUrl = $apiCredentials['geoJsonApiUrl'];
	}

	protected function startup(): void
	{
		\Nette\Application\UI\Presenter::startup();
		if (!$this->getUser()->isLoggedIn()) {
			if ($this->getUser()->getLogoutReason() === \Nette\Security\User::LogoutInactivity) {
				$this->flashMessage('Byli jste odhlášeni z důvodu neaktivity.', 'info');
			}
			$this->redirect('Sign:in', ['backlink' => $this->storeRequest()]);
		}

		$action = $this->getAction();
		// Akce edit slouží zároveň jako detail profilu (pro uživatele bez editačních práv se zobrazí v režimu detailu)
		$privilegeToCheck = ($action === 'edit') ? 'show' : $action;
		if (!$this->getUser()->isAllowed($this->getName(), $privilegeToCheck)) {
			$this->error('Přístup odepřen. K této akci nemáte dostatečná oprávnění.', \Nette\Http\IResponse::S403_Forbidden);
		}
	}

	/**
	 * Zjistí, zda má přihlášený uživatel globální rozsah monitorovacích profilů.
	 */
	private function isGlobalAdmin(): bool
	{
		$identity = $this->getUser()->getIdentity();
		if (!$identity) return false;
		$userRolesJson = $identity->getData()['roles'] ?? '[]';
		$userRoleIds = json_decode($userRolesJson, true);
		if (empty($userRoleIds) || !is_array($userRoleIds)) return false;

		$rolesDefinitions = $this->dbRepository->findRolesAccessPolicies($userRoleIds);
		foreach ($rolesDefinitions as $roleDef) {
			$policies = json_decode($roleDef->access_policies ?? '{}', true);
			$scope = $policies['monitoring']['scope'] ?? $policies['ponds']['scope'] ?? null;
			if ($scope === 'all') {
				return true;
			}
		}
		return false;
	}

	private function getScopedSubjectId(): ?int
	{
		if ($this->isGlobalAdmin()) {
			return null;
		}
		$identity = $this->getUser()->getIdentity();
		$subjectId = $identity ? ($identity->getData()['subject_id'] ?? null) : null;
		return $subjectId ? (int)$subjectId : 0;
	}

	private function getScopedSubjectName(): ?string
	{
		$subjectId = $this->getScopedSubjectId();
		if (!$subjectId) return null;
		$subject = $this->dbRepository->findCatalogById($subjectId);
		return $subject ? $subject->name : null;
	}

	private function getAllowedPointTypes(): array
	{
		if ($this->isGlobalAdmin()) {
			return self::TYPES;
		}

		$scopedSubjectId = $this->getScopedSubjectId();
		if (!$scopedSubjectId) {
			return [1 => self::TYPES[1]];
		}

		$subject = $this->dbRepository->findCatalogById($scopedSubjectId);
		if (!$subject) {
			return [1 => self::TYPES[1]];
		}

		switch ($subject->catalog_type) {
			case 'manager':
				return [
					0 => self::TYPES[0], // MMS
					1 => self::TYPES[1], // Rybník
					2 => self::TYPES[2], // Řeka
				];
			case 'orp':
			case 'region':
				return [
					1 => self::TYPES[1], // Rybník
					2 => self::TYPES[2], // Řeka
				];
			case 'economic_entity':
			case 'center':
			case 'bastion':
			default:
				return [
					1 => self::TYPES[1], // Rybník
				];
		}
	}

	public function actionDefault(): void
	{
		$settings = $this->getUserSettings();
		$this->showMap = $settings['measurementPointList']['showMap'] ?? false;
	}

	public function renderDefault(): void
	{
		$this->sanitizeSorting(self::ALLOWED_SORT_COLUMNS, 'id');
		$query = $this->dbRepository->getMeasurementPointsGridQuery($this->filter, $this->filterConfig);

		$scopedSubjectId = $this->getScopedSubjectId();
		$isGlobalAdmin = $this->isGlobalAdmin();

		// V tabulce profilů zobrazujeme pouze přístupné profily (vlastní a nasdílené)
		if (!$isGlobalAdmin && $scopedSubjectId) {
			$identity = $this->getUser()->getIdentity();
			$userRolesJson = $identity ? ($identity->getData()['roles'] ?? '[]') : '[]';
			$userRoleIds = json_decode($userRolesJson, true) ?: [];
			$this->dbRepository->applyMeasurementSecurity($query, $userRoleIds, $scopedSubjectId, 'mp', 'p');
		}

		$this->paginator = new Paginator();
		$this->paginator->setPage($this->page);
		$this->paginator->setItemsPerPage($this->itemsPerPage);
		$this->paginator->setItemCount($query->count());

		$points = $query
			->orderBy($this->sortBy, $this->sortDir)
			->limit($this->paginator->getLength())
			->offset($this->paginator->getOffset())
			->fetchAll();

		foreach ($points as $point) {
			$shared = !empty($point->shared_subjects) ? json_decode((string)$point->shared_subjects, true) : [];
			if (!is_array($shared)) $shared = [];

			if ($isGlobalAdmin) {
				$point->access_status = 'owner';
			} elseif ($scopedSubjectId && (int)$point->subject_id === (int)$scopedSubjectId) {
				$point->access_status = 'owner';
			} elseif ($scopedSubjectId && $point->pond_id && $this->dbRepository->isPondInSubject((int)$point->pond_id, (int)$scopedSubjectId)) {
				$point->access_status = 'owner';
			} elseif ($scopedSubjectId && in_array((int)$scopedSubjectId, array_map('intval', $shared), true)) {
				$point->access_status = 'shared';
			} else {
				$point->access_status = 'unshared';
			}
		}

		$this->template->points = $points;
		$this->template->isGlobalAdmin = $isGlobalAdmin;
		$this->template->scopedSubjectId = $scopedSubjectId;
		$this->template->paginator = $this->paginator;
		$this->template->sortBy = $this->sortBy;
		$this->template->sortDir = $this->sortDir;
		$this->template->filter = $this->filter;
		$this->template->filterConfig = $this->filterConfig;
		$this->template->ponds = $this->dbRepository->findAllPondsForSelect($scopedSubjectId);
		$this->template->types = self::TYPES;
		$this->template->allowedTypes = $this->getAllowedPointTypes();
		$this->template->showMap = $this->showMap;

		// --- Map Data Logic ---
		$this->prepareMapData();

		if ($this->isAjax()) {
			$this->redrawControl('filterButton');
			$this->redrawControl('list');
			$this->payload->measurementPointsGeoJson = $this->template->measurementPointsGeoJson;
		}
	}

	public function actionAdd(): void
	{
		if (!$this->getUser()->isAllowed('MeasurementPoint', 'add')) {
			$this->error('K této akci nemáte oprávnění.', \Nette\Http\IResponse::S403_FORBIDDEN);
		}
	}

	public function actionEdit(int $id): void
	{
		$point = $this->dbRepository->findMeasurementPointById($id);
		if (!$point) {
			$this->error('Monitorovací profil nebyl nalezen.');
		}

		$isGlobalAdmin = $this->isGlobalAdmin();
		$scopedSubjectId = $this->getScopedSubjectId();
		$canEdit = $isGlobalAdmin || $this->getUser()->isAllowed(['resource' => 'MeasurementPoint', 'id' => $id], 'edit');

		$defaults = $point->toArray();
		if (!empty($defaults['shared_subjects'])) {
			$defaults['shared_subjects'] = json_decode((string)$defaults['shared_subjects'], true) ?: [];
		} else {
			$defaults['shared_subjects'] = [];
		}

		// Profil může patřit k rybníku jiného subjektu (zamčený / nasdílený profil),
		// který není v nabídce rybníků přihlášeného subjektu -> doplníme ho do položek selectu.
		if (!empty($defaults['pond_id'])) {
			$pondSelect = $this['pointForm']['pond_id'];
			$pondItems = $pondSelect->getItems();
			if (!array_key_exists($defaults['pond_id'], $pondItems)) {
				$pond = $this->dbRepository->findPondById((int)$defaults['pond_id']);
				$pondItems[$defaults['pond_id']] = $pond ? $pond->name : ('Rybník #' . $defaults['pond_id']);
				$pondSelect->setItems($pondItems);
			}
		}

		$this['pointForm']->setDefaults($defaults);

		$ownerSubject = $point->subject_id ? $this->dbRepository->findCatalogById((int)$point->subject_id) : null;
		$ownerContact = $point->subject_id ? $this->dbRepository->findContactForSubject((int)$point->subject_id) : null;

		$shared = is_array($defaults['shared_subjects']) ? $defaults['shared_subjects'] : [];
		$isShared = $scopedSubjectId && in_array((int)$scopedSubjectId, array_map('intval', $shared), true);

		// Příprava mailto odkazu pro žádost o sdílení
		$mailtoUrl = null;
		if (!$canEdit && !$isShared) {
			$identity = $this->getUser()->getIdentity();
			$userName = $identity ? ($identity->getData()['name'] ?? '') : '';
			$userEmail = $identity ? ($identity->getData()['email'] ?? '') : '';
			$mySubjectName = $this->getScopedSubjectName() ?? 'Náš subjekt';
			$subjectTitle = rawurlencode('Žádost o nasdílení monitorovacího profilu: ' . $point->name);
			$bodyText = "Dobrý den,\n\n"
				. "obracím se na Vás se žádostí o nasdílení monitorovacího profilu v informačním systému Urbido:\n\n"
				. "• Profil: {$point->name} (ID: {$point->id})\n"
				. "• Vlastník profilu: " . ($ownerSubject ? $ownerSubject->name : 'Nespecifikován') . "\n"
				. "• Žadatel: {$userName} ({$userEmail})\n"
				. "• Subjekt žadatele: {$mySubjectName}\n\n"
				. "Prosím o nasdílení tohoto profilu našemu subjektu v administraci profilů v Urbido Lite pro zpřístupnění naměřených dat.\n\n"
				. "Děkuji.";
			$targetEmail = $ownerContact?->email ?? '';
			$mailtoUrl = 'mailto:' . $targetEmail . '?subject=' . $subjectTitle . '&body=' . rawurlencode($bodyText);
		}

		$this->template->point = $point;
		$this->template->pointPondName = $point->pond_id ? ($this->dbRepository->findPondById((int)$point->pond_id)?->name) : null;
		$this->template->pointTypeLabel = self::TYPES[(int)$point->type] ?? null;
		$this->template->pointStats = $this->dbRepository->findMeasurementPointStats($id);
		$this->template->canEdit = $canEdit;
		$this->template->isShared = $isShared;
		$this->template->ownerSubject = $ownerSubject;
		$this->template->ownerContact = $ownerContact;
		$this->template->mailtoUrl = $mailtoUrl;
		$this->template->focusPoint = $point->coordinates_gps;
		$this->template->scopedSubjectName = $point->subject_id ? ($ownerSubject?->name) : $this->getScopedSubjectName();

		// Připravíme mapu pro editaci
		$this->prepareMapData($point->pond_id ? (int)$point->pond_id : null);
	}

	public function renderAdd(): void
	{
		$this->setView('edit');
		$this->template->point = null;
		$this->template->canEdit = true;
		$this->template->isShared = false;
		$this->template->focusPoint = null;
		$this->template->scopedSubjectName = $this->getScopedSubjectName();
		$this->prepareMapData();
	}

	/**
	 * Společná metoda pro přípravu GeoJSON dat a konfiguraci mapy
	 */
	protected function prepareMapData(?int $currentPondId = null): void
	{
		$this->template->wmsLayers = $this->getWmsLayersConfig();
		$this->template->apiGeoJsonProxyUrl = Json::encode($this->geoJsonApiUrl . '/wq_points_results.php');
		
		// Načtení OSM ID pro zvýraznění rybníka, pokud je vybrán
		$this->template->pondOsmId = null;
		if ($currentPondId) {
			$this->template->pondOsmId = $this->dbRepository->findPondOsmId($currentPondId);
		}

		// Pokud jsme v defaultu, filtrujeme body podle gridu, jinak bereme vše (pro editaci)
		if ($this->getAction() === 'default') {
			$queryForPoints = $this->dbRepository->getMeasurementPointsGridQuery($this->filter, $this->filterConfig);
		} else {
			$queryForPoints = $this->dbRepository->getMeasurementPointsGridQuery([], []);
		}
		$filteredPointIds = (clone $queryForPoints)->removeClause('SELECT')->select('DISTINCT mp.id')->fetchAll();
		$pointIds = array_column($filteredPointIds, 'id');

		$scopedSubjectId = $this->getScopedSubjectId();
		$isGlobalAdmin = $this->isGlobalAdmin();

		$features = [];
		if (!empty($pointIds)) {
			$pointsForMap = $this->dbRepository->getMeasurementPointsForMap($pointIds);
			foreach ($pointsForMap as $point) {
				$coords = explode(',', (string)$point->coordinates_gps);
				if (count($coords) === 2 && is_numeric(trim($coords[0])) && is_numeric(trim($coords[1]))) {
					$lat = (float)trim($coords[0]);
					$lon = (float)trim($coords[1]);

					$shared = !empty($point->shared_subjects) ? json_decode((string)$point->shared_subjects, true) : [];
					if (!is_array($shared)) $shared = [];

					$accessStatus = 'unshared';
					if ($isGlobalAdmin) {
						$accessStatus = 'owner';
					} elseif ($scopedSubjectId && (int)$point->subject_id === (int)$scopedSubjectId) {
						$accessStatus = 'owner';
					} elseif ($scopedSubjectId && in_array((int)$scopedSubjectId, array_map('intval', $shared), true)) {
						$accessStatus = 'shared';
					}

					$features[] = [
						'type' => 'Feature',
						'properties' => [
							'id' => $point->id,
							'pond_id' => $point->pond_id ?? null,
							'name' => $point->name,
							'source' => $point->source ?? null,
							'type' => $point->type,
							'access_status' => $accessStatus,
							'subject_name' => $point->subject_name ?? null,
							'edit_url' => $this->link('edit', $point->id),
							'variables' => $point->variables ?? null,
							'unit_ids' => $point->unit_ids ?? null,
							'min_time' => isset($point->min_time) ? ($point->min_time instanceof \DateTimeInterface ? $point->min_time->format('d.m.Y') : $point->min_time) : null,
							'max_time' => isset($point->max_time) ? ($point->max_time instanceof \DateTimeInterface ? $point->max_time->format('d.m.Y') : $point->max_time) : null,
						],
						'geometry' => ['type' => 'Point', 'coordinates' => [$lon, $lat]],
					];
				}
			}
		}
		$this->template->measurementPointsGeoJson = Json::encode(['type' => 'FeatureCollection', 'features' => $features]);
	}

	protected function createComponentPointForm(): Form
	{
		$form = new Form;
		$form->addText('name', 'Název profilu:')
			->setRequired('Zadejte název profilu.');

		$form->addText('source', 'Zdroj dat:')
			->setNullable()
			->setHtmlAttribute('placeholder', 'např. ČHMÚ, VÚV TGM, Vlastní měření');

		$scopedSubjectId = $this->getScopedSubjectId();
		$ponds = $this->dbRepository->findAllPondsForSelect($scopedSubjectId);

		$form->addSelect('pond_id', 'Rybník:', $ponds)
			->setPrompt('- Bez rybníka -');

		$id = $this->getParameter('id') ? (int)$this->getParameter('id') : null;
		$allowedTypes = $id ? self::TYPES : $this->getAllowedPointTypes();
		$form->addSelect('type', 'Typ profilu:', $allowedTypes)
			->setDefaultValue(array_key_first($allowedTypes) ?? 1)
			->setRequired();

		$form->addText('coordinates_gps', 'GPS souřadnice:')
			->setNullable()
			->setHtmlAttribute('placeholder', 'např. 49.123, 15.456');

		$subjects = $this->dbRepository->findAllSubjectsForSelect();
		$form->addMultiSelect('shared_subjects', 'Sdílení profilu s dalšími subjekty', $subjects)
			->setHtmlAttribute('class', 'form-select tom-select')
			->setHtmlAttribute('data-placeholder', 'Vyberte subjekty, které uvidí naměřená data...');

		$form->addSubmit('send', 'Uložit');
		$form->onSuccess[] = [$this, 'pointFormSucceeded'];
		$form->getElementPrototype()->class('ajax');

		return $form;
	}

	public function pointFormSucceeded(Form $form, ArrayHash $data): void
	{
		$id = $this->getParameter('id') ? (int)$this->getParameter('id') : null;
		$privilege = $id ? 'edit' : 'add';
		$resourceCheck = $id ? ['resource' => 'MeasurementPoint', 'id' => $id] : 'MeasurementPoint';

		if (!$this->isGlobalAdmin() && !$this->getUser()->isAllowed($resourceCheck, $privilege)) {
			$this->error('K této akci nemáte oprávnění.', \Nette\Http\IResponse::S403_FORBIDDEN);
		}

		if (!$id) {
			$allowedTypes = $this->getAllowedPointTypes();
			if (!array_key_exists((int)$data->type, $allowedTypes)) {
				$form['type']->addError('Nemáte oprávnění vytvářet tento typ monitorovacího profilu.');
				return;
			}
		}

		$scopedSubjectId = $this->getScopedSubjectId();

		if ((int)$data->type === 1 && !empty($data->pond_id)) {
			if (!$this->isGlobalAdmin() && $scopedSubjectId) {
				if (!$this->dbRepository->isPondInSubject((int)$data->pond_id, $scopedSubjectId)) {
					$form['pond_id']->addError('Vybraný rybník nespadá do vaší působnosti.');
					return;
				}
			}
		} else {
			$data->pond_id = null;
		}

		$pointData = (array)$data;
		if (array_key_exists('shared_subjects', $pointData)) {
			$sharedArr = !empty($pointData['shared_subjects']) ? array_filter(array_map('intval', (array)$pointData['shared_subjects'])) : [];
			$pointData['shared_subjects'] = !empty($sharedArr) ? json_encode(array_values($sharedArr)) : null;
		}

		if (!$id && $scopedSubjectId) {
			$pointData['subject_id'] = $scopedSubjectId;
		}

		if ($id) {
			$this->dbRepository->updateMeasurementPoint($id, $pointData);
			$this->flashMessage('Monitorovací profil byl úspěšně upraven.', 'success');
		} else {
			$this->dbRepository->insertMeasurementPoint($pointData);
			$this->flashMessage('Monitorovací profil byl úspěšně vytvořen.', 'success');
		}

		if ($this->isAjax()) {
			$this->sendJson(['redirect' => $this->link('default')]);
		} else {
			$this->redirect('default');
		}
	}

	public function handleToggleMap(): void
	{
		if (!$this->isAjax()) {
			$this->error('Pouze AJAX.');
		}

		$visible = $this->getParameter('visible') === '1';
		try {
			$settings = $this->getUserSettings();
			if (!isset($settings['measurementPointList'])) {
				$settings['measurementPointList'] = [];
			}
			$settings['measurementPointList']['showMap'] = $visible;
			$this->saveUserSettings($settings);
			$this->sendJson(['status' => 'ok']);
		} catch (Nette\Application\AbortException $e) {
			throw $e;
		} catch (\Exception $e) {
			\Tracy\Debugger::log($e, \Tracy\ILogger::EXCEPTION);
			$this->getHttpResponse()->setCode(500);
			$this->sendJson(['status' => 'error', 'message' => $e->getMessage()]);
		}
	}

	public function handleBulkDelete(array $pointIds): void
	{
		if (!$this->getUser()->isAllowed('MeasurementPoint', 'delete')) {
			$this->flashMessage('K této akci nemáte oprávnění.', 'danger');
		} elseif (!empty($pointIds)) {
			if (!$this->isGlobalAdmin()) {
				$allowedIds = [];
				foreach ($pointIds as $pId) {
					if ($this->getUser()->isAllowed(['resource' => 'MeasurementPoint', 'id' => (int)$pId], 'delete')) {
						$allowedIds[] = (int)$pId;
					}
				}
				$pointIds = $allowedIds;
			}

			if (!empty($pointIds)) {
				$this->dbRepository->bulkSoftDeleteMeasurementPoints($pointIds);
				$this->flashMessage('Vybrané profily byly smazány.', 'success');
			} else {
				$this->flashMessage('Nebyly vybrány žádné profily, ke kterým máte oprávnění mazat.', 'warning');
			}
		}
		$this->redrawControl('list');
		$this->redrawControl('flashes');
	}
}
