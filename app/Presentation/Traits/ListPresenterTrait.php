<?php

declare(strict_types=1);

namespace App\Presentation\Traits;

use App\Presentation\Components\PaginatorControl;
use App\Presentation\Components\PaginatorItemsPerPageControl;
use App\Presentation\Components\SortingControl;
use Nette;
use Nette\Application\UI\Multiplier;
use Nette\Utils\ArrayHash;
use Nette\Utils\Paginator;

/**
 * Trait for presenters that display paginated and sortable lists.
 *
 * Provides persistent parameters for page, itemsPerPage, sortBy, and sortDir,
 * along with component factories for paginator, sorting, and items per page controls.
 *
 * The presenter using this trait is expected to have a `protected ?Paginator $paginator` property.
 */
trait ListPresenterTrait
{
	/**
	 * Sanitizes sorting parameters against a list of allowed columns.
	 */
	protected function sanitizeSorting(array $allowedColumns, string $defaultColumn): void
	{
		$this->sortDir = strtoupper($this->sortDir) === 'DESC' ? 'DESC' : 'ASC';
		if (!in_array($this->sortBy, $allowedColumns, true)) {
			$this->sortBy = $defaultColumn;
		}
	}

	protected function createComponentSortingControl(): Multiplier
	{
		return new Multiplier(function (string $columnName): SortingControl {
			// Explicitní a robustní logika pro přepínání směru řazení.
			// Původní jednořádkový kód měl chybu, která se projevila u presenterů
			// s výchozím řazením DESC (jako je TrashPresenter).
			if ($this->sortBy === $columnName) {
				// Pokud se řadí podle stejného sloupce, pouze přepneme směr.
				$nextSortDir = ($this->sortDir === 'ASC') ? 'DESC' : 'ASC';
			} else {
				// Pokud se klikne na nový sloupec, vždy začneme řadit vzestupně (ASC).
				$nextSortDir = 'ASC';
			}
			$iconClass = null;
			if ($this->sortBy === $columnName) {
				$iconClass = $this->sortDir === 'ASC' ? 'fa-sort-up' : 'fa-sort-down';
			}
			$url = $this->link('this', ['sortBy' => $columnName, 'sortDir' => $nextSortDir]);
			return new SortingControl($url, $iconClass);
		});
	}

	protected function createComponentPaginator(): PaginatorControl
	{
		$paginator = $this->paginator;
		$pages = [];
		$steps = 2;

		if ($paginator->getPageCount() > 1) {
			$start = max($paginator->firstPage, $paginator->page - $steps);
			$end = min($paginator->lastPage, $paginator->page + $steps);

			if ($start > $paginator->firstPage) {
				$pages[] = ArrayHash::from(['pageNumber' => $paginator->firstPage, 'url' => $this->link('this', ['page' => $paginator->firstPage]), 'isCurrent' => false, 'isSeparator' => false]);
				if ($start > $paginator->firstPage + 1) {
					$pages[] = ArrayHash::from(['isSeparator' => true]);
				}
			}

			for ($p = $start; $p <= $end; $p++) {
				$pages[] = ArrayHash::from(['pageNumber' => $p, 'url' => $this->link('this', ['page' => $p]), 'isCurrent' => $p === $paginator->page, 'isSeparator' => false]);
			}

			if ($end < $paginator->lastPage) {
				if ($end < $paginator->lastPage - 1) {
					$pages[] = ArrayHash::from(['isSeparator' => true]);
				}
				$pages[] = ArrayHash::from(['pageNumber' => $paginator->lastPage, 'url' => $this->link('this', ['page' => $paginator->lastPage]), 'isCurrent' => false, 'isSeparator' => false]);
			}
		}

		return new PaginatorControl(
			$pages,
			$this->link('this', ['page' => $paginator->page - 1]),
			$this->link('this', ['page' => $paginator->page + 1]),
			$paginator->isFirst(),
			$paginator->isLast()
		);
	}

	protected function createComponentItemsPerPageControl(): PaginatorItemsPerPageControl
	{
		return new PaginatorItemsPerPageControl($this->itemsPerPage);
	}
}