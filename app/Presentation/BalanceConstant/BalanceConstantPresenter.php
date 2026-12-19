<?php

declare(strict_types=1);

namespace App\Presentation\BalanceConstant;

use App\Model\DbRepository;
use App\Presentation\Base\SecuredPresenter;
use Nette;
use Nette\Application\UI\Form;

final class BalanceConstantPresenter extends SecuredPresenter
{
	public function __construct(
		private DbRepository $dbRepository,
	) {
		parent::__construct();
	}

	public function startup(): void
	{
		parent::startup();
		if (!$this->getUser()->isAllowed('Admin', 'default')) {
			$this->error('K této sekci nemáte přístup.', \Nette\Http\IResponse::S403_FORBIDDEN);
		}
		
		// Run auto-flagging of constant items in database on startup
		$this->dbRepository->initializeConstantsSchema();
	}

	public function renderDefault(): void
	{
		$constants = $this->dbRepository->findBalanceConstants();
		$globalFishRange = $this->dbRepository->getGlobalFishConstantRange();
		
		$grouped = [];
		foreach ($constants as $const) {
			$selectItem = $this->dbRepository->findSelectItemInGroup((int)$const->group_id);
			if ($selectItem) {
				$options = $this->dbRepository->findCatalogPairs((int)$selectItem->id);
			} else {
				$options = [0 => 'Globální hodnota'];
			}

			$grouped[$const->group_name][] = [
				'info' => $const,
				'options' => $options,
			];
		}

		$this->template->groupedConstants = $grouped;
		$this->template->globalFishRange = $globalFishRange;
	}

	protected function createComponentConstantsForm(): Form
	{
		$form = new Form;

		$globalFishRange = $this->dbRepository->getGlobalFishConstantRange();
		$minInput = $form->addText('fish_range_min', 'Min rozsah pro ryby [g/kg]')
			->setHtmlType('number')
			->setHtmlAttribute('step', 'any')
			->setNullable();
		$maxInput = $form->addText('fish_range_max', 'Max rozsah pro ryby [g/kg]')
			->setHtmlType('number')
			->setHtmlAttribute('step', 'any')
			->setNullable();

		if ($globalFishRange) {
			if ($globalFishRange['min'] !== null) {
				$minInput->setDefaultValue($globalFishRange['min']);
			}
			if ($globalFishRange['max'] !== null) {
				$maxInput->setDefaultValue($globalFishRange['max']);
			}
		}

		$constants = $this->dbRepository->findBalanceConstants();

		foreach ($constants as $const) {
			$selectItem = $this->dbRepository->findSelectItemInGroup((int)$const->group_id);
			if ($selectItem) {
				$options = $this->dbRepository->findCatalogPairs((int)$selectItem->id);
			} else {
				$options = [0 => 'Globální hodnota'];
			}

			$savedValues = $this->dbRepository->findSavedConstantValues((int)$const->id);

			foreach ($options as $optionId => $optionName) {
				$name = 'constant_' . $const->id . '_option_' . $optionId;
				$input = $form->addText($name, $optionName)
					->setHtmlType('number')
					->setHtmlAttribute('step', 'any')
					->setNullable();
				
				if (isset($savedValues[$optionId])) {
					$input->setDefaultValue($savedValues[$optionId]);
				}
			}
		}

		$form->addSubmit('save', 'Uložit konstanty');
		$form->onSuccess[] = [$this, 'constantsFormSucceeded'];

		return $form;
	}

	public function constantsFormSucceeded(Form $form, array $values): void
	{
		$this->dbRepository->saveGlobalFishConstantRange(
			isset($values['fish_range_min']) && $values['fish_range_min'] !== '' ? (string)$values['fish_range_min'] : null,
			isset($values['fish_range_max']) && $values['fish_range_max'] !== '' ? (string)$values['fish_range_max'] : null
		);

		$constants = $this->dbRepository->findBalanceConstants();

		foreach ($constants as $const) {
			$selectItem = $this->dbRepository->findSelectItemInGroup((int)$const->group_id);
			if ($selectItem) {
				$options = $this->dbRepository->findCatalogPairs((int)$selectItem->id);
			} else {
				$options = [0 => 'Globální hodnota'];
			}

			foreach ($options as $optionId => $optionName) {
				$key = 'constant_' . $const->id . '_option_' . $optionId;
				if (array_key_exists($key, $values)) {
					$val = $values[$key];
					$this->dbRepository->saveBalanceConstant(
						(int)$const->id,
						(int)$const->group_id,
						(int)$optionId,
						$val !== '' && $val !== null ? (string)$val : null
					);
				}
			}
		}

		$this->flashMessage('Bilanční konstanty byly úspěšně uloženy.', 'success');
		$this->redirect('this');
	}

	/**
	 * AJAX handler pro okamžité uložení jedné konstanty při změně hodnoty v poli.
	 */
	public function handleSaveConstant(int $itemId, int $groupId, int $optionId, ?string $value = null): void
	{
		$this->dbRepository->saveBalanceConstant($itemId, $groupId, $optionId, $value);
		
		// Pokud je to AJAX požadavek, pošleme JSON odpověď
		if ($this->isAjax()) {
			$this->sendJson(['success' => true, 'itemId' => $itemId, 'optionId' => $optionId]);
		} else {
			$this->flashMessage('Hodnota byla uložena.', 'success');
			$this->redirect('this');
		}
	}

	/**
	 * AJAX handler pro okamžité uložení globálního rozsahu min a max pro ryby.
	 */
	public function handleSaveGlobalFishRange(?string $min = null, ?string $max = null): void
	{
		$this->dbRepository->saveGlobalFishConstantRange(
			$min !== '' && $min !== null ? (string)$min : null,
			$max !== '' && $max !== null ? (string)$max : null
		);

		if ($this->isAjax()) {
			$this->sendJson(['success' => true]);
		} else {
			$this->flashMessage('Globální rozsah pro ryby byl uložen.', 'success');
			$this->redirect('this');
		}
	}

	protected function createComponentImportControl(): \App\Presentation\Components\ImportControl
	{
		$control = new \App\Presentation\Components\ImportControl($this->dbRepository);
		$control->setModuleContext('BalanceConstant');
		return $control;
	}
}