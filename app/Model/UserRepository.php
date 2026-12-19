<?php

declare(strict_types=1);

namespace App\Model;

use Dibi;

final class UserRepository
{
	private const FILTER_MAP = [
		'username' => ['operator' => 'LIKE', 'format' => '%%%s%%'],
		'email' => ['operator' => 'LIKE', 'format' => '%%%s%%'],
		'role' => ['operator' => '='],
	];

	public function __construct(
		private readonly Dibi\Connection $db,
	) {
	}

	/**
	 * Vrací základní dotaz pro výběr uživatelů.
	 * Ideální místo pro budoucí přidání filtrování.
	 */
	public function getUsersQuery(array $filter = []): Dibi\Fluent
	{
		$query = $this->db->select('*')->from('ubli_users');

		foreach ($filter as $key => $value) {
			if (empty($value)) continue;

			if (isset(self::FILTER_MAP[$key])) {
				$config = self::FILTER_MAP[$key];
				$formattedValue = isset($config['format']) ? sprintf($config['format'], $value) : $value;
				$query->where('%n %sql %s', $key, $config['operator'], $formattedValue);
			}
		}

		// Speciální případy, které se nevejdou do jednoduché mapy
		if (isset($filter['status']) && $filter['status'] !== '') {
			$query->where('deleted_at IS ' . ($filter['status'] === 'active' ? 'NULL' : 'NOT NULL'));
		}

		return $query;
	}
}