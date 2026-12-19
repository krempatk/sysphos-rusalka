<?php

declare(strict_types=1);

namespace App\Presentation\Document;

use Nette;
use Nette\Application\Responses\FileResponse;
use Nette\Utils\Paginator;
use Nette\Http\IResponse;
use Dibi;
use App\Model\DbRepository;
use App\Presentation\Base\SecuredPresenter;
use App\Presentation\Traits\ListPresenterTrait;
use App\Presentation\Traits\UserSettingsTrait;
use Nette\Utils\Json;

final class DocumentPresenter extends SecuredPresenter
{
	use UserSettingsTrait;
	use ListPresenterTrait;

	#[Nette\Application\Attributes\Persistent]
	public int $page = 1;

	#[Nette\Application\Attributes\Persistent]
	public int $itemsPerPage = 15;

	#[Nette\Application\Attributes\Persistent]
	public string $sortBy = 'd.created_at';

	#[Nette\Application\Attributes\Persistent]
	public string $sortDir = 'DESC';

	#[Nette\Application\Attributes\Persistent]
	public array $filter = [];

	protected ?Paginator $paginator = null;

	private array $allColumns = [];
	private array $visibleColumns = [];
	private array $filterConfig = [];

	public function __construct(
		private DbRepository $dbRepository,
		private string $documentStoragePath,
	) {
	}

	protected function startup(): void
	{
		parent::startup();
		$this->allColumns = $this->getColumnsMetadata();
		$this->initializeFilterConfig();

		$settings = $this->getUserSettings();
		$userVisibleColumns = $settings['documentList']['visibleColumns'] ?? null;
		if ($userVisibleColumns) {
			$this->visibleColumns = array_filter(
				$userVisibleColumns,
				fn($column) => isset($this->allColumns[$column])
			);
		} else {
			$this->visibleColumns = ['name', 'document_type_name', 'pond_name', 'original_filename', 'file_size', 'created_at'];
		}

		$storedItemsPerPage = $settings['documentList']['itemsPerPage'] ?? null;
		if ($storedItemsPerPage !== null && $this->getParameter('itemsPerPage') === null) {
			$this->itemsPerPage = $storedItemsPerPage;
		}
		if ($this->itemsPerPage !== $storedItemsPerPage) {
			if (!isset($settings['documentList']) || !is_array($settings['documentList'])) {
				$settings['documentList'] = [];
			}
			$settings['documentList']['itemsPerPage'] = $this->itemsPerPage;
			$this->saveUserSettings($settings);
		}

		$defaultSortBy = 'd.created_at';
		$this->sanitizeSorting(array_keys($this->allColumns), $defaultSortBy);
	}

	public function actionDefault(): void
	{
		if (!$this->getUser()->isAllowed('Document', 'default')) {
			$this->error('Nemáte oprávnění k prohlížení dokumentů.', IResponse::S403_FORBIDDEN);
		}
	}

	public function renderDefault(): void
	{
		$query = $this->dbRepository->getDocumentsGridQuery($this->filter, $this->filterConfig);

		$this->paginator = new Paginator();
		$this->paginator->setPage($this->page);
		$this->paginator->setItemsPerPage($this->itemsPerPage);
		$this->paginator->setItemCount($query->count());

		if ($this->paginator->getPage() !== $this->page) {
			$this->redirect('this', ['page' => $this->paginator->getPage()]);
		}

		$orderBy = new Dibi\Expression('%n %sql', $this->sortBy, $this->sortDir);
		$documents = $query
			->orderBy($orderBy)
			->limit($this->paginator->getLength())
			->offset($this->paginator->getOffset())
			->fetchAll();

		$this->template->documents = $documents;
		$this->template->paginator = $this->paginator;
		$this->template->allColumns = $this->allColumns;
		$this->template->visibleColumns = $this->visibleColumns;
		$this->template->filter = $this->filter;
		$this->template->filterConfig = array_filter(
			$this->filterConfig,
			fn($key) => in_array($key, $this->visibleColumns, true),
			ARRAY_FILTER_USE_KEY
		);
		$this->template->sortBy = $this->sortBy;
		$this->template->sortDir = $this->sortDir;
		$this->template->totalCount = $this->paginator->getItemCount();
		$this->template->itemsPerPage = $this->itemsPerPage;

		if ($this->isAjax()) {
			$this->redrawControl('filterButton');
			$this->redrawControl('list');
		}
	}

	/**
	 * Handle pro aktualizaci filtrů (AJAX).
	 */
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

	/**
	 * Handle pro uložení viditelných sloupců.
	 */
	public function handleSaveColumnPreferences(array $columns): void
	{
		$allColumns = $this->getColumnsMetadata();
		$columnsToSave = array_values(array_filter(
			$columns,
			fn($column) => isset($allColumns[$column])
		));

		$settings = $this->getUserSettings();
		if (!isset($settings['documentList']) || !is_array($settings['documentList'])) {
			$settings['documentList'] = [];
		}
		$settings['documentList']['visibleColumns'] = $columnsToSave;
		$this->saveUserSettings($settings);

		$this->visibleColumns = $columnsToSave;

		$this->flashMessage('Zobrazení sloupců bylo aktualizováno.', 'success');
		$this->redrawControl('list');
		$this->redrawControl('flashes');
		$this->redrawControl('filterFormWrapper');
	}

	/**
	 * Handle pro smazání dokumentu (přesun do koše - soft delete).
	 */
	public function handleDelete(int $id): void
	{
		if (!$this->getUser()->isAllowed('Document', 'delete')) {
			$this->error('Nemáte oprávnění pro tuto akci.', IResponse::S403_FORBIDDEN);
		}

		$this->dbRepository->softDeleteDocument($id);

		$this->flashMessage('Dokument byl přesunut do koše.', 'success');
		if ($this->isAjax()) {
			$this->redrawControl('list');
			$this->redrawControl('flashes');
		} else {
			$this->redirect('default');
		}
	}

	/**
	 * Handle pro hromadné smazání dokumentů (přesun do koše - soft delete).
	 */
	public function handleBulkDelete(array $documentIds): void
	{
		if (!$this->getUser()->isAllowed('Document', 'delete')) {
			$this->error('Nemáte oprávnění pro tuto akci.', IResponse::S403_FORBIDDEN);
		}

		if (empty($documentIds)) {
			$this->flashMessage('Nebyly vybrány žádné položky.', 'warning');
		} else {
			$ids = array_map('intval', $documentIds);
			$count = $this->dbRepository->bulkSoftDeleteDocuments($ids);

			$label = 'dokumentů';
			if ($count === 1) {
				$label = 'dokument';
			} elseif ($count >= 2 && $count <= 4) {
				$label = 'dokumenty';
			}
			$this->flashMessage("{$count} {$label} bylo přesunuto do koše.", 'success');
		}

		$this->redrawControl('list');
		$this->redrawControl('flashes');
	}

	/**
	 * Handle pro stažení souboru z disku nebo zobrazení v prohlížeči.
	 */
	public function handleDownload(int $documentId, bool $inline = false): void
	{
		$document = $this->dbRepository->findDocumentById($documentId);

		if (!$document) {
			$this->error('Dokument nebyl nalezen.', IResponse::S404_NOT_FOUND);
		}

		$fullPath = $this->documentStoragePath . '/' . $document->file_path;

		if (!is_file($fullPath)) {
			$this->error('Soubor na serveru neexistuje.', IResponse::S500_INTERNAL_SERVER_ERROR);
		}

		$response = new FileResponse($fullPath, $document->original_filename, $document->mime_type, forceDownload: !$inline);
		$this->sendResponse($response);
	}

	/**
	 * Vrací metadata sloupců pro dokumenty.
	 */
	private function getColumnsMetadata(): array
	{
		$columns = $this->dbRepository->getDocumentsColumnsMetadata();

		$excludedColumns = [
			'id',
			'parent_id',
			'module',
			'file_path',
			'mime_type',
			'file_content',
			'document_type_id',
			'deleted_at',
			'updated_at',
		];

		// Vlastní popisky pro sloupce, které nemají COMMENT v DB
		$customLabels = [
			'name' => 'Název',
			'document_type_id' => 'Typ dokumentu',
			'document_type_name' => 'Typ dokumentu',
			'pond_name' => 'Rybník',
			'original_filename' => 'Soubor',
			'file_size' => 'Velikost',
			'created_at' => 'Nahráno',
		];

		$metadata = [];
		foreach ($columns as $name => $comment) {
			if (!in_array($name, $excludedColumns, true)) {
				$metadata[$name] = $customLabels[$name] ?? (!empty($comment) ? $comment : ucfirst(str_replace('_', ' ', $name)));
			}
		}

		// Přidáme virtuální sloupce z JOINů
		$metadata['document_type_name'] = $customLabels['document_type_name'];
		$metadata['pond_name'] = $customLabels['pond_name'];

		return $metadata;
	}

	/**
	 * Inicializuje konfiguraci filtrů.
	 */
	private function initializeFilterConfig(): void
	{
		$user = $this->getUser();
		$userRoleIds = json_decode($user->getIdentity()->getData()['roles'] ?? '[]', true);
		$subjectId = $user->getIdentity()->getData()['subject_id'] ?? null;
		$ponds = $this->dbRepository->findPondsWithDocumentsForPairs($userRoleIds, $subjectId);
		$documentTypes = $this->dbRepository->findActiveCatalogPairsByType('document', 'ubli_documents', 'document_type_id');

		$specificConfig = [
			'name' => ['label' => 'Název', 'db_operator' => 'LIKE', 'db_format' => '%%%s%%', 'db_column' => 'd.name'],
			'document_type_name' => [
				'type' => 'select',
				'label' => 'Typ dokumentu',
				'db_operator' => '=',
				'db_format' => '%d',
				'db_column' => 'd.document_type_id',
				'items' => $documentTypes
			],
			'pond_name' => [
				'type' => 'select',
				'label' => 'Rybník',
				'db_operator' => '=',
				'db_format' => '%d',
				'db_column' => 'd.parent_id',
				'items' => $ponds
			],
			'original_filename' => ['label' => 'Soubor', 'db_operator' => 'LIKE', 'db_format' => '%%%s%%', 'db_column' => 'd.original_filename'],
			'created_at' => ['label' => 'Nahráno od', 'db_operator' => '>=', 'db_format' => '%s', 'db_column' => 'DATE(d.created_at)'],

			// Sloupce, které nechceme filtrovat
			'id' => false,
			'parent_id' => false,
			'module' => false,
			'file_path' => false,
			'mime_type' => false,
			'file_size' => false,
			'document_type_id' => false,
			'updated_at' => false,
			'deleted_at' => false,
		];

		$dynamicConfig = [];
		foreach ($this->allColumns as $columnName => $label) {
			$override = $specificConfig[$columnName] ?? [];

			if ($override === false) {
				continue;
			}

			$defaultFilter = ['type' => 'text', 'label' => $label, 'db_operator' => '=', 'db_format' => '%s', 'db_column' => 'd.' . $columnName];
			$dynamicConfig[$columnName] = array_merge($defaultFilter, $override);
		}
		$this->filterConfig = $dynamicConfig;
	}
}