<?php

declare(strict_types=1);

namespace App\Presentation\Components;

use Nette\Application\UI\Control;
use Nette\Application\UI\Form;

final class FilterControl extends Control
{
	public function __construct(
		private readonly array $filterConfig,
		private readonly array $defaultValues,
		private readonly ?array $visibleColumns = null,
	) {
	}

	public function render(): void
	{
		$this->getTemplate()->setFile(__DIR__ . '/FilterControl.latte');
		$this->getTemplate()->render();
	}

	protected function createComponentFilterForm(): Form
	{
		$form = new Form;
		// Přidáme třídu 'ajax', aby se o odeslání formuláře postaral nette.ajax.js.
		// Toto je klíčový krok, který zabrání plnému reloadu stránky.
		$form->getElementPrototype()->class('ajax');

		foreach ($this->getActiveConfig() as $name => $config) {
			$label = $config['label'] ?? ucfirst($name);
			switch ($config['type']) {
				case 'text':
					$form->addText($name, $label);
					break;
				case 'select':
					$control = $form->addSelect($name, $label, $config['items']);
					$control->setPrompt('- Vše -');
					break;
			}
		}

		$form->addSubmit('send', 'Filtrovat');
		$form->addSubmit('reset', 'Zrušit filtr')
			->setValidationScope([]) // Při resetu se neprovádí validace
			->onClick[] = fn() => $this->getPresenter()->redirect('this', ['filter' => null, 'page' => 1]);


		$form->onSuccess[] = function (Form $form, \stdClass $values): void {
			$this->getPresenter()->redirect('this', ['filter' => array_filter((array)$values), 'page' => 1]);
		};
		$form->setDefaults($this->defaultValues);
		return $form;
	}

	/**
	 * Returns the configuration for filters that should actually be displayed.
	 * This allows for dynamically showing/hiding filters based on visible columns.
	 */
	private function getActiveConfig(): array
	{
		// If visibleColumns was not provided, we are in backward compatibility mode.
		// Return the full configuration.
		if ($this->visibleColumns === null) {
			return $this->filterConfig;
		}

		// Dynamic mode: return only filters for visible columns.
		return array_filter($this->filterConfig, fn($key) => in_array($key, $this->visibleColumns, true), ARRAY_FILTER_USE_KEY);
	}
}
