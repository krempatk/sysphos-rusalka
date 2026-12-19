<?php

declare(strict_types=1);

namespace App\Presentation\Traits;

use Nette\Utils\Strings;

trait MeasurementVisualizationTrait
{
	/**
	 * Načte a webalizuje jednotky měření.
	 * Předpokládá existenci $this->dbRepository (App\Model\DbRepository).
	 */
	private function getMeasurementUnits(bool $webalize = true): array
	{
		$units = $this->dbRepository->getMeasurementUnitsRaw(); // Tato metoda nyní vrací id i name

		if (!$webalize) {
			return array_column($units, 'name'); // Vracíme jen názvy, pokud nechceme webalizovat
		}

		$webalizedUnits = [];
		foreach ($units as $originalName) {
			$webalizedName = 'unit_' . Strings::webalize($originalName);
			$safeName = str_replace('-', '_', $webalizedName);
			$webalizedUnits[$safeName] = $originalName;
		}
		return $webalizedUnits;
	}

	/**
	 * Vrací barvu pozadí pro naměřenou hodnotu na základě jejího typu a rozsahu.
	 */
	public function getMeasurementValueColor(string $unitName, float $value): string
	{
		switch ($unitName) {
			case 'unit_ph': // pH
				if ($value < 6.5 || $value > 8.5) return '#dc3545'; // Červená (mimo ideál)
				if ($value < 7.0 || $value > 8.0) return '#ffc107'; // Žlutá (na hraně)
				return '#198754'; // Zelená (ideální)

			case 'unit_redox_pot_mv': // Redox
				if ($value < 100) return '#dc3545'; // Červená (špatné)
				if ($value < 300) return '#ffc107'; // Žlutá (střední)
				return '#198754'; // Zelená (dobré)

			case 'unit_p_po4_mg_l': // Fosfáty
				if ($value > 0.1) return '#dc3545'; // Červená (vysoká eutrofizace)
				if ($value > 0.05) return '#ffc107'; // Žlutá (zvýšené)
				return '#198754'; // Zelená (nízké)

			default: // Generická škála pro ostatní
				return '#6c757d'; // Šedá pro neznámé hodnoty
		}
	}

	/**
	 * Vrací barvu textu (bílá/černá) pro danou barvu pozadí.
	 */
	public function getMeasurementValueTextColor(string $bgColor): string
	{
		return (strtolower($bgColor) === '#ffc107') ? '#343a40' : '#ffffff';
	}

	public function getChlaColor(float $value): string
	{
		if ($value < 30) return '#1B3F67';
		if ($value < 60) return '#2F6DB3';
		if ($value < 90) return '#00A651';
		if ($value < 120) return '#FFF200';
		if ($value < 200) return '#FF8C00';
		if ($value < 350) return '#E31A1C';
		return '#7F0000';
	}

	public function getChlaTextColor(string $backgroundColor): string
	{
		$color = strtolower($backgroundColor);
		return ($color === '#fff200' || $color === '#ff8c00') ? '#343a40' : '#ffffff';
	}
}
