<?php

declare(strict_types=1);

namespace App\Presentation\Traits;

use Nette\Utils\Json;

/**
 * Trait for presenters that need to access and modify user settings stored in a JSON column.
 *
 * Requires the presenter to have a `App\Model\DbRepository $dbRepository` property and access to the current user
 * via `$this->getUser()`.
 */
trait UserSettingsTrait
{
	private function getUserSettings(): array
	{
		/** @var \Nette\Security\User $user */
		$user = $this->getUser();
		$json = $this->dbRepository->getUserSettings($user->getId());

		return $json ? Json::decode($json, Json::FORCE_ARRAY) : [];
	}

	private function saveUserSettings(array $settings): void
	{
		/** @var \Nette\Security\User $user */
		$user = $this->getUser();
		$json = empty($settings) ? null : Json::encode($settings);
		$this->dbRepository->saveUserSettings($user->getId(), $json);
	}
}