<?php

declare(strict_types=1);

namespace App\Presentation\Sign;

use Nette;
use Nette\Application\UI\Form;
use Nette\Application\UI\Presenter;
use Nette\Security\AuthenticationException;

/**
 * @layout false
 * Použitím `@layout false` říkáme Nette, aby pro tento presenter nepoužívalo žádný layout.
 */
final class SignPresenter extends Presenter
{
	/**
	 * Zabrání přihlášenému uživateli v přístupu na přihlašovací stránku.
	 */
	public function startup(): void
	{
		parent::startup();
		if ($this->getUser()->isLoggedIn() && $this->getAction() === 'default') {
			$this->redirect('Dashboard:default');
		}
	}


	public function renderDefault(): void
	{
		// Předá do šablony informaci, že se nemá vykreslovat horní lišta
		$this->template->showNavbar = false;
	}

	/**
	 * Továrnička na přihlašovací formulář.
	 */
	protected function createComponentSignInForm(): Form
	{
		$form = new Form;
		// Pole se stále jmenuje 'username' interně, ale pro uživatele se zobrazí jako 'E-mail'.
		$form->addText('username', 'E-mail')
			->setRequired('Prosím, zadejte svůj e-mail.')
			->setHtmlAttribute('placeholder', ' ');

		$form->addPassword('password', 'Heslo')
			->setRequired('Prosím, zadejte své heslo.')
			->setHtmlAttribute('placeholder', ' ');

		$form->addSubmit('send', 'Přihlásit');

		$form->onSuccess[] = [$this, 'signInFormSucceeded'];
		return $form;
	}


	public function signInFormSucceeded(Form $form, \stdClass $data): void
	{
		try {
			$this->getUser()->setExpiration('2 hours');
			$this->getUser()->login($data->username, $data->password);
			$this->redirect('Dashboard:default');

		} catch (AuthenticationException $e) {
			$form->addError('Nesprávné přihlašovací jméno nebo heslo.');
		}
	}


	public function actionOut(): void
	{
		$this->getUser()->logout();
		$this->flashMessage('Byli jste úspěšně odhlášeni.');
		$this->redirect('default');
	}
}