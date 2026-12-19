<?php

declare(strict_types=1);

namespace App\Presentation\Catalog;

use App\Model\DbRepository;
use App\Presentation\Base\SecuredPresenter; // Předpokládám, že toto je správná cesta
use App\Presentation\Traits\ListPresenterTrait;
use Dibi;
use Nette;
use Nette\Application\UI\Form;
use Nette\Utils\ArrayHash;
use Nette\Utils\Paginator;

final class CatalogPresenter extends SecuredPresenter
{
	use ListPresenterTrait;

	// Persistentní parametry pro výpis, sjednocené s ostatními presentery.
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

	private const ALLOWED_SORT_COLUMNS = ['id', 'name', 'parent_name', 'catalog_type_name'];
	private array $filterConfig = [
		'name' => ['type' => 'text', 'label' => 'Název', 'db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
		'catalog_type' => ['type' => 'select', 'label' => 'Typ', 'db_operator' => '=', 'db_format' => '%s', 'items' => self::CATALOG_TYPES],
	];
	protected ?Paginator $paginator = null;
	private const CATALOG_TYPES = [
		'economic_entity' => 'Hospodařící subjekt',
		'center' => 'Středisko',
		'bastion' => 'Bašta',
		'use_case'=> 'Způsob využití',
		'water_mode' => 'Vodní režim',
		'cadastral' => 'Katastrální území',
		'orp' => 'ORP',
		'region' => 'Kraj',
		'document' => 'Dokument',
		'measurement' => 'Měřící velíčina',
		'balance_module' => 'Bilanční údaje - modul',
		'balance_group' => 'Bilanční údaje - skupina',
		'balance_item' => 'Bilanční údaje - input',
		'balance_value' => 'Bilanční údaje - hodnoty',
		'fish_species' => 'Druhy ryb',
		'manager' => 'Správce',
	];

	private const TYPES_WITH_PARENT = ['center', 'bastion', 'balance_group', 'balance_item', 'balance_value'];

	public function __construct(
		private DbRepository $dbRepository,
	) {
		parent::__construct();
	}

	public function renderDefault(): void
	{
		$this->sanitizeSorting(self::ALLOWED_SORT_COLUMNS, 'id');
		$catalogsQuery = $this->dbRepository->getCatalogsGridQuery($this->filter, $this->filterConfig);

		$this->paginator = new Paginator();
		$this->paginator->setPage($this->page);
		$this->paginator->setItemsPerPage($this->itemsPerPage);
		$this->paginator->setItemCount($catalogsQuery->count());

		// Pokud se řadí podle typu číselníku, musíme použít speciální řazení
		// podle přeložených názvů, nikoli podle klíčů v databázi.
		if ($this->sortBy === 'catalog_type_name') {
			$orderExpression = $this->dbRepository->getCatalogTypeOrderExpression(self::CATALOG_TYPES);
			$catalogsQuery->orderBy($orderExpression, $this->sortDir);
		} else {
			$catalogsQuery->orderBy($this->sortBy, $this->sortDir);
		}

		$activeTypes = $this->dbRepository->findActiveCatalogTypes();
		$activeCatalogTypes = array_intersect_key(self::CATALOG_TYPES, array_flip($activeTypes));
		$this->filterConfig['catalog_type']['items'] = $activeCatalogTypes;

		$this->template->catalogs = $catalogsQuery
			->limit($this->paginator->getLength())
			->offset($this->paginator->getOffset())
			->fetchAll();

		$this->template->paginator = $this->paginator;
		$this->template->sortBy = $this->sortBy;
		$this->template->sortDir = $this->sortDir;
		$this->template->filter = $this->filter;
		$this->template->filterConfig = $this->filterConfig;
		$this->template->catalogTypes = $activeCatalogTypes;

		if ($this->isAjax()) {
			$this->redrawControl('filterButton');			
			$this->redrawControl('list');
		}
	}

	public function actionEdit(int $catalogId): void
	{
		if (!$this->getUser()->isAllowed('Catalog', 'edit')) {
			$this->error('K této akci nemáte oprávnění.', \Nette\Http\IResponse::S403_FORBIDDEN);
		}

		$catalog = $this->dbRepository->findCatalogById($catalogId);
		if (!$catalog) {
			$this->error('Catalog not found');
		}

		// Nejdříve naplníme select boxy podle dat z databáze
		$this->populateParentSelect($catalog->catalog_type, $this['catalogForm']['parent_id']);

		// Až poté nastavíme výchozí hodnoty
		$defaults = $catalog->toArray();
		$this['catalogForm']->setDefaults($defaults);
	}

	public function renderAdd(): void
	{
		$this->setView('edit');
	}

	protected function createComponentCatalogForm(): Form
	{
		$form = new Form;
		$form->addText('name', 'Název:')
			->setRequired("Název je povinné pole");

		$catalogTypeSelect = $form->addSelect('catalog_type', 'Typ číselníku:', self::CATALOG_TYPES)
			->setPrompt('- Vyberte typ -')
			->setRequired("Vyberte typ číselníku");

		$parentSelect = $form->addSelect('parent_id', 'Nadřazená položka:', [])
			->setPrompt('- Vyberte nadřazenou položku -');

		$catalogTypeSelect->addCondition(Form::IS_IN, self::TYPES_WITH_PARENT)
			->toggle($form->getComponent('parent_id')->getHtmlId() . '-container');

		// Přidáme server-side validační pravidlo pro parent_id, pokud to typ číselníku vyžaduje
		$parentSelect->addConditionOn($catalogTypeSelect, Form::IS_IN, self::TYPES_WITH_PARENT)
			->setRequired('Pro vybraný typ číselníku je nutné vybrat nadřazenou položku.');

		$form->addSubmit('send', 'Uložit');		
		$form->onSuccess[] = [$this, 'catalogFormSucceeded'];

		// Při odeslání formuláře (POST) musíme zjistit typ číselníku přímo z dat,
		// abychom mohli správně naplnit a validovat parent_id.
		$submittedType = $this->getHttpRequest()->getPost('catalog_type');
		$this->populateParentSelect($submittedType ?? $catalogTypeSelect->getValue(), $parentSelect);

		$form->getElementPrototype()->class('ajax');

		return $form;
	}

	// Pomocná metoda pro naplnění parentSelect
	private function populateParentSelect(?string $selectedType, \Nette\Forms\Controls\SelectBox $parentSelect): void
	{
		$parentType = null;
		$requiredMessage = null;

		switch ($selectedType) {
			case 'center':
				$parentType = 'economic_entity';
				$requiredMessage = 'Pro středisko je nutné vybrat hospodařící subjekt.';
				break;
			case 'bastion':
				$parentType = 'center';
				$requiredMessage = 'Pro baštu je nutné vybrat středisko.';
				break;
			case 'balance_group':
				$parentType = 'balance_module';
				$requiredMessage = 'Pro skupinu rybníkář je nutné vybrat modul.';
				break;
			case 'balance_item':
				$parentType = 'balance_group';
				$requiredMessage = 'Pro položku rybníkář je nutné vybrat skupinu.';
				break;
			case 'balance_value':
				$parentType = 'balance_item';
				$requiredMessage = 'Pro hodnotu rybníkář je nutné vybrat položku.';
				break;
		}

		if ($parentType) {
			$parents = $this->dbRepository->findPotentialParents($parentType);
			$parentSelect->setItems($parents)->setRequired($requiredMessage);
		} else {
			$parentSelect->setItems([])->setRequired(false);
		}
	}

	// Tento handler zpracovává AJAX požadavek na aktualizaci select boxu parent_id.
	public function handleUpdateParentSelect(?string $catalogType = null): void
	{
		// Místo překreslování snippetu pošleme data jako JSON.
		$items = [];
		$parentType = null;

		switch ($catalogType) {
			case 'center':
				$parentType = 'economic_entity';
				break;
			case 'bastion':
				$parentType = 'center';
				break;
			case 'balance_group':
				$parentType = 'balance_module';
				break;
			case 'balance_item':
				$parentType = 'balance_group';
				break;
			case 'balance_value':
				$parentType = 'balance_item';
				break;
		}

		if ($parentType) {
			$items = $this->dbRepository->findPotentialParents($parentType);
		}

		$this->sendJson(['parents' => $items]);
	}

	public function catalogFormSucceeded(Form $form, ArrayHash $data): void
	{
		$catalogId = $this->getParameter('catalogId') ? (int)$this->getParameter('catalogId') : null;

		$values = [
			'name' => $data->name,
			'catalog_type' => $data->catalog_type,
			'parent_id' => in_array($data->catalog_type, self::TYPES_WITH_PARENT) ? $data->parent_id : null,
		];

		if ($catalogId) {
			$this->dbRepository->updateCatalog($catalogId, $values);
			$this->flashMessage('Číselník byl úspěšně upraven.', 'success');
		} else {
			$this->dbRepository->insertCatalog($values);
			$this->flashMessage('Číselník byl úspěšně vytvořen.', 'success');
		}

		if ($this->isAjax()) {
			$this->sendJson(['redirect' => $this->link('default')]);
		} else {
			$this->redirect('default');
		}
	}

	public function handleDelete(int $catalogId): void
	{
		if (!$this->getUser()->isAllowed('Catalog', 'delete')) {
			$this->flashMessage('K této akci nemáte oprávnění.', 'danger');
			$this->redirect('this');
			return;
		}

		// Zde by měla být kontrola, zda číselník není nikde použita

		$this->dbRepository->softDeleteCatalog($catalogId);

		$this->flashMessage('Číselník byl úspěšně smazán.', 'success');

		if ($this->isAjax()) {
			$this->redrawControl('list');
			$this->redrawControl('flashes');
		} else {
			$this->redirect('this');
		}
	}

	public function handleBulkDelete(array $catalogIds): void
	{
		if (!$this->getUser()->isAllowed('Catalog', 'delete')) {
			$this->flashMessage('K této akci nemáte oprávnění.', 'danger');
		} elseif (!empty($catalogIds)) {
			$this->dbRepository->bulkSoftDeleteCatalogs($catalogIds);
			$this->flashMessage('Vybrané číselníky byly úspěšně smazány.', 'success');
		}
		$this->redrawControl('list');
		$this->redrawControl('flashes');
	}
}
