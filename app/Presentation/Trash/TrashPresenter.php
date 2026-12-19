<?php

declare(strict_types=1);

namespace App\Presentation\Trash;

use App\Presentation\Components\PaginatorControl;
use App\Presentation\Components\PaginatorItemsPerPageControl;
use App\Presentation\Traits\ListPresenterTrait;
use App\Presentation\Traits\UserSettingsTrait;
use App\Presentation\Base\SecuredPresenter;
use App\Model\DbRepository;
use Dibi;
use Nette;
use Nette\Application\UI\Form;
use Nette\Utils\ArrayHash;
use Nette\Utils\Paginator;

final class TrashPresenter extends SecuredPresenter
{
	use ListPresenterTrait;
	use UserSettingsTrait;

	// Persistent parameters for list views, defined here with presenter-specific defaults.
	#[Nette\Application\Attributes\Persistent]
	public int $page = 1;
	#[Nette\Application\Attributes\Persistent]
	public int $itemsPerPage = 15;
	#[Nette\Application\Attributes\Persistent]
	public string $sortBy = 'deleted_at';
	#[Nette\Application\Attributes\Persistent]
	public string $sortDir = 'DESC';

	private const ALLOWED_SORT_COLUMNS = ['id', 'name', 'type', 'deleted_at'];

  protected ?Paginator $paginator = null;

	/**
	 * Konfigurace tabulek, které podporují "koš".
	 * Klíč je název tabulky, hodnota je pole s konfigurací.
	 */
	private const TRASH_CONFIG = [
		'ubli_catalogs' => ['label' => 'Číselník', 'name_column' => 'name'],
		'ubli_ponds' => ['label' => 'Rybník', 'name_column' => 'name'],
		'ubli_contacts' => ['label' => 'Kontakt', 'name_column' => 'name'],
		'ubli_documents' => ['label' => 'Dokument', 'name_column' => 'name'],
		'ubli_measurements' => ['label' => 'Měření', 'name_column' => 'id'], // Použijeme ID jako základ pro název
		'ubli_measurement_points' => ['label' => 'Monitorovací profil', 'name_column' => 'name'],
	];

	private array $typeToTableMap = [];

	public function __construct(
		private DbRepository $dbRepository,
		private string $documentStoragePath,
	) {
		foreach (self::TRASH_CONFIG as $table => $config) {
			$this->typeToTableMap[$config['label']] = $table;
		}
	}

	public function actionDefault(): void
	{
		$settings = $this->getUserSettings();
		$storedItemsPerPage = $settings['trashList']['itemsPerPage'] ?? null;

		// Pokud uživatel přichází na stránku poprvé (bez parametru v URL) a má uložené nastavení, použijeme ho.
		if ($storedItemsPerPage !== null && $this->getParameter('itemsPerPage') === null) {
			$this->itemsPerPage = $storedItemsPerPage;
		}

		// Pokud se aktuální hodnota (z URL nebo výchozí) liší od uložené, uložíme novou pro příští návštěvu.
		if ($this->itemsPerPage !== $storedItemsPerPage) {
			if (!isset($settings['trashList']) || !is_array($settings['trashList'])) {
				$settings['trashList'] = [];
			}
			$settings['trashList']['itemsPerPage'] = $this->itemsPerPage;
			$this->saveUserSettings($settings);
		}
		$this->sanitizeSorting(self::ALLOWED_SORT_COLUMNS, 'deleted_at');

		$this->paginator = new Paginator();
		if (empty(self::TRASH_CONFIG)) {
			return;
		}

		$count = $this->dbRepository->getTrashedItemsCount(self::TRASH_CONFIG);

		// Nastavení paginatoru
		$this->paginator->setPage($this->page);
		$this->paginator->setItemsPerPage($this->itemsPerPage);
		$this->paginator->setItemCount($count);

		if ($this->paginator->getPage() !== $this->page) {
			$this->redirect('this', ['page' => $this->paginator->getPage()]);
		}
	}

	public function renderDefault(): void
	{
		$this->template->items = $this->dbRepository->getTrashedItems(
			self::TRASH_CONFIG,
			$this->paginator->getLength(),
			$this->paginator->getOffset(),
			$this->sortBy,
			$this->sortDir
		);
		$this->template->sortBy = $this->sortBy;
		$this->template->sortDir = $this->sortDir;
		$this->template->paginator = $this->paginator;
		$this->template->itemCount = $this->paginator->getItemCount();
		$this->template->itemsPerPage = $this->itemsPerPage;
		$this->template->currentPage = $this->paginator->getPage();

		if ($this->isAjax()) {
			$this->redrawControl('trashList');
		}
	}

	public function handleRestore(string $type, int $id): void
	{
		if (!$this->getUser()->isAllowed($this->getName(), 'restore')) {
			$this->error('K této akci nemáte oprávnění.', Nette\Http\IResponse::S403_Forbidden);
		}
		$table = $this->getTableNameByType($type);
		if ($table) {
			$this->dbRepository->restoreTrashedItem($table, $id);
			$this->flashMessage("Záznam '$type' byl úspěšně obnoven z koše.", 'success');
		} else {
			$this->flashMessage("Neznámý typ záznamu '$type'. Obnova se nezdařila.", 'danger');
		}
		$this->redrawControl('trashList');
		$this->redrawControl('flashes');
	}

	public function handleForceDelete(string $type, int $id): void
	{
		if (!$this->getUser()->isAllowed($this->getName(), 'forceDelete')) {
			$this->error('K této akci nemáte oprávnění.', Nette\Http\IResponse::S403_Forbidden);
		}
		$table = $this->getTableNameByType($type);
		if ($table) {
			// Pro dokumenty smažeme nejdříve fyzický soubor, pak DB záznam
			if ($table === 'ubli_documents') {
				$this->deleteDocumentFile($id);
			}
			$this->dbRepository->forceDeleteTrashedItem($table, $id);
			$this->flashMessage("Záznam '$type' byl trvale smazán.", 'success');
		} else {
			$this->flashMessage("Neznámý typ záznamu '$type'. Smazání se nezdařilo.", 'danger');
		}
		$this->redrawControl('trashList');

		$this->redrawControl('flashes');



		$this->redrawControl('flashes');
	}

	public function handleBulkRestore(array $items): void
	{
		if (!$this->getUser()->isAllowed($this->getName(), 'restore')) {
			$this->flashMessage('K této akci nemáte oprávnění.', 'danger');
			$this->redrawControl('trashList');
			$this->redrawControl('flashes');
			return;
		}

		if (empty($items)) {
			$this->flashMessage('Nebyly vybrány žádné položky.', 'warning');
			$this->redrawControl('trashList');
			$this->redrawControl('flashes');
			return;
		}

		// Seskupíme položky podle typu, abychom mohli provést jeden dotaz na tabulku
		$groupedItems = [];
		foreach ($items as $item) {
			[$type, $id] = explode(':', $item, 2);
			$table = $this->getTableNameByType($type);
			if ($table) {
				$groupedItems[$table][] = (int)$id;
			}
		}

		$restoredCount = $this->dbRepository->bulkRestoreTrashedItems($groupedItems);

		if ($restoredCount > 0) $this->flashMessage("Úspěšně obnoveno $restoredCount položek.", 'success');
		$this->redrawControl('trashList');
		$this->redrawControl('flashes');
	}

	public function handleBulkForceDelete(array $items): void
	{
		if (!$this->getUser()->isAllowed($this->getName(), 'forceDelete')) {
			$this->flashMessage('K této akci nemáte oprávnění.', 'danger');
			$this->redrawControl('trashList');
			$this->redrawControl('flashes');
			return;
		}

		if (empty($items)) {
			$this->flashMessage('Nebyly vybrány žádné položky.', 'warning');
			$this->redrawControl('trashList');
			$this->redrawControl('flashes');
			return;
		}

		// Seskupíme položky podle typu pro efektivní smazání
		$groupedItems = [];
		foreach ($items as $item) {
			[$type, $id] = explode(':', $item, 2);
			$table = $this->getTableNameByType($type);
			if ($table) {
				$groupedItems[$table][] = (int)$id;
			}
		}

		// Nejdříve smažeme fyzické soubory dokumentů (ještě před smazáním DB záznamů)
		if (isset($groupedItems['ubli_documents'])) {
			foreach ($groupedItems['ubli_documents'] as $docId) {
				$this->deleteDocumentFile($docId);
			}
		}

		$deletedCount = $this->dbRepository->bulkForceDeleteTrashedItems($groupedItems);

		if ($deletedCount > 0) $this->flashMessage("Úspěšně trvale smazáno $deletedCount položek.", 'success');

		$this->redrawControl('trashList');
		$this->redrawControl('flashes');
	}

	private function getTableNameByType(string $type): ?string
	{
		return $this->typeToTableMap[$type] ?? null;
	}

	/**
	 * Smaže fyzický soubor dokumentu z disku.
	 */
	private function deleteDocumentFile(int $id): void
	{
		$document = $this->dbRepository->findDocumentById($id);
		if ($document && !empty($document->file_path)) {
			$fullPath = $this->documentStoragePath . '/' . $document->file_path;
			if (is_file($fullPath)) {
				@unlink($fullPath);
			}
		}
	}

}