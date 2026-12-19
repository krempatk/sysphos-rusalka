<?php

declare(strict_types=1);

namespace App\Presentation\Components;

use Nette\Application\UI\Control;
use Nette\Utils\Paginator;

final class PaginatorControl extends Control
{
	public function __construct(
		private readonly array $pages,
		private readonly string $prevUrl,
		private readonly string $nextUrl,
		private readonly bool $isFirst,
		private readonly bool $isLast,
	) {
	}

	public function render(): void
	{
		$this->getTemplate()->setFile(__DIR__ . '/PaginatorControl.latte');
		$this->getTemplate()->pages = $this->pages;
		$this->getTemplate()->prevUrl = $this->prevUrl;
		$this->getTemplate()->nextUrl = $this->nextUrl;
		$this->getTemplate()->isFirst = $this->isFirst;
		$this->getTemplate()->isLast = $this->isLast;
		$this->getTemplate()->render();
	}
}