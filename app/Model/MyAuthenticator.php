<?php

declare(strict_types=1);

namespace App\Model;

use Dibi;
use Nette;
use Nette\Security\Authenticator;
use Nette\Security\SimpleIdentity;
use Nette\Security\Passwords;
use Nette\Security\AuthenticationException;

/**
 * User authenticator.
 */
final class MyAuthenticator implements Authenticator
{
	public function __construct(
		private DbRepository $dbRepository,
		private Passwords $passwords,
	) {
	}

	public function authenticate(string $user, string $password): SimpleIdentity
	{
		// Spojíme tabulky kontaktů a uživatelů, abychom našli uživatele podle e-mailu
		// a zároveň ověřili, že má aktivní systémový účet.
		$userRow = $this->dbRepository->findUserForAuthentication($user);

		if (!$userRow) {
			throw new AuthenticationException('Uživatel s tímto e-mailem neexistuje.');
		}

		// Ověříme, zda existuje propojený uživatelský účet (u.password nebude NULL)
		// a zda sedí heslo.
		if ($userRow->password === null || !$this->passwords->verify($password, $userRow->password)) {
			throw new AuthenticationException('Nesprávné heslo.');
		}

		$userData = $userRow->toArray();
		unset($userData['password']);

		$roleIds = json_decode((string)($userData['roles'] ?? '[]'), true);
		$roleNames = [];
		if (is_array($roleIds) && !empty($roleIds)) {
			foreach ($this->dbRepository->findRolesByIds(array_map('intval', $roleIds)) as $roleRow) {
				$roleNames[] = $roleRow->name;
			}
		}
		$userData['role_names'] = $roleNames;

		// Vytvoříme identitu s ID, rolemi a ostatními daty. Druhý parametr (role) může být null, Nette si je vezme z pole dat.
		return new SimpleIdentity($userRow->id, null, $userData);
	}
}