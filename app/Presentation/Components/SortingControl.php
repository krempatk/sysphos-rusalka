<?php

declare(strict_types=1);

namespace App\Presentation\Components;

use Nette\Application\UI\Control;

final class SortingControl extends Control
{
	public function __construct(
		private readonly string $url,
		private readonly ?string $iconClass,
	) {
	}

	public function render(string $label): void
	{
		$this->getTemplate()->setFile(__DIR__ . '/SortingControl.latte');
		$this->getTemplate()->label = $label;
		$this->getTemplate()->url = $this->url;
		$this->getTemplate()->iconClass = $this->iconClass;
		$this->getTemplate()->render();
	}
}