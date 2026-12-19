<?php

declare(strict_types=1);

namespace App;

use Nette;
use Nette\Bootstrap\Configurator;


class Bootstrap
{
	private Configurator $configurator;
	private string $rootDir;


	public function __construct()
	{
		$this->rootDir = dirname(__DIR__);
		$this->configurator = new Configurator;
		$this->configurator->setTempDirectory($this->rootDir . '/temp');
	}


	public function bootWebApplication(): Nette\DI\Container
	{
		$this->initializeEnvironment();
		$this->setupContainer();
		return $this->configurator->createContainer();
	}


	public function initializeEnvironment(): void
	{
		// Debug mód (Tracy lišta a podrobné výpisy chyb) je zapnut pouze na localhostu
		// a pro vybrané vývojářské IP adresy. Na ostrém serveru je debug mód automaticky vypnutý.
		$this->configurator->setDebugMode([
			'127.0.0.1',
			'::1',
		]);
		$this->configurator->enableTracy($this->rootDir . '/log');

		$this->configurator->createRobotLoader()
			->addDirectory(__DIR__)
			->register();
	}


	private function setupContainer(): void
	{
		$configDir = $this->rootDir . '/config';
		$this->configurator->addConfig($configDir . '/common.neon');
		$this->configurator->addConfig($configDir . '/services.neon');

		if (file_exists($configDir . '/local.neon')) {
			$this->configurator->addConfig($configDir . '/local.neon');
		}
	}
}
