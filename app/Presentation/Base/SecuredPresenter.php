<?php

declare(strict_types=1);

namespace App\Presentation\Base;

use App\Model\DbRepository;
use Nette;

abstract class SecuredPresenter extends Nette\Application\UI\Presenter
{
	#[Nette\DI\Attributes\Inject]
	public DbRepository $layoutDbRepository;

	protected function beforeRender(): void
	{
		parent::beforeRender();
		$identity = $this->getUser()->getIdentity();
		if ($identity) {
			$data = $identity->getData();
			$roleNames = $data['role_names'] ?? null;
			if ($roleNames === null) {
				$roleIds = json_decode((string)($data['roles'] ?? '[]'), true);
				$roleNames = [];
				if (is_array($roleIds) && !empty($roleIds)) {
					foreach ($this->layoutDbRepository->findRolesByIds(array_map('intval', $roleIds)) as $roleRow) {
						$roleNames[] = $roleRow->name;
					}
				}
			}
			$this->template->loggedUserRoleNames = $roleNames;
		}
	}

	protected function startup(): void
	{
		parent::startup();
		if (!$this->getUser()->isLoggedIn()) {
			if ($this->getUser()->getLogoutReason() === Nette\Security\User::LogoutInactivity) {
				$this->flashMessage('Byli jste odhlášeni z důvodu neaktivity.', 'info');
			}
			$this->redirect('Sign:in', ['backlink' => $this->storeRequest()]);
		}

		if (!$this->getUser()->isAllowed($this->getName(), $this->getAction())) {
			$this->error('Přístup odepřen. K této akci nemáte dostatečná oprávnění.', Nette\Http\IResponse::S403_Forbidden);
		}
	}

	public function handleUpdateFilters(): void
    {
        // Načteme data filtru z POST požadavku
        $filterData = $this->getRequest()->getPost();
        
        // Odstraníme interní parametry Nette, pokud existují
        unset($filterData['_do']);

        // Naplníme persistentní parametr 'filter' v potomkovi (např. PondPresenter)
        // Je důležité, aby presenter, který toto používá, měl public #[Persistent] vlastnost $filter.
        $this->filter = array_filter($filterData);

        // Překreslíme snippet se seznamem položek
        if ($this->isAjax()) {
            $this->redrawControl('list');
            $this->redrawControl('items');
            $this->redrawControl('filterButton');
        }
    }
}