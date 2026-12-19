<?php

declare(strict_types=1);

namespace App\Presentation\Components;

use Nette\Application\UI\Control;
use Nette\Application\UI\Form;

final class PaginatorItemsPerPageControl extends Control
{
	/** @var array<int> */
	private array $steps = [15, 30, 50, 100];

	public function __construct(
		private int $itemsPerPage,
	) {
	}

	public function render(): void
	{
		$this->getTemplate()->setFile(__DIR__ . '/PaginatorItemsPerPageControl.latte');
		$this->getTemplate()->render();
	}

	protected function createComponentForm(): Form
	{
		$form = new Form;
		$form->addSelect('itemsPerPage', 'Stránkování:', array_combine($this->steps, $this->steps))
			->setDefaultValue($this->itemsPerPage)
			->setHtmlAttribute('onchange', 'this.form.submit()');

		$form->onSuccess[] = function (Form $form, \stdClass $data): void {
			$this->getPresenter()->redirect('this', [
				'itemsPerPage' => $data->itemsPerPage,
				'page' => 1, // Reset page to 1 when changing items per page
			]);
		};

		return $form;
	}
}