<?php

declare(strict_types=1);

namespace App\Presentation\Contact;

use App\Presentation\Base\SecuredPresenter;
use App\Model\DbRepository;
use App\Presentation\Traits\ListPresenterTrait;
use Dibi;
use Nette;
use Nette\Utils\Paginator;
use Nette\Application\UI\Form;
use Nette\Security\Passwords;
use Nette\Utils\ArrayHash;
use Nette\Http\IResponse;

final class ContactPresenter extends SecuredPresenter
{
	use ListPresenterTrait;

	#[Nette\Application\Attributes\Persistent]
	public int $page = 1;
	#[Nette\Application\Attributes\Persistent]
	public int $itemsPerPage = 15;
	#[Nette\Application\Attributes\Persistent]
	public string $sortBy = 'name';
	#[Nette\Application\Attributes\Persistent]
	public string $sortDir = 'ASC';

	private const ALLOWED_SORT_COLUMNS = ['id', 'name', 'email', 'phone'];
	private array $filterConfig = [
		'name' => ['type' => 'text', 'label' => 'Jméno', 'db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
		'email' => ['type' => 'text', 'label' => 'Email', 'db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
		'phone' => ['type' => 'text', 'label' => 'Telefon', 'db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
		'subject_type_code' => ['type' => 'select', 'label' => 'Typ subjektu', 'db_operator' => '=', 'db_format' => '%s', 'db_column' => 's.catalog_type'],
		'subject_id' => ['type' => 'select', 'label' => 'Název subjektu', 'db_operator' => '=', 'db_format' => '%d', 'db_column' => 'c.subject_id'],
	];

	protected ?Paginator $paginator = null;

	#[Nette\Application\Attributes\Persistent]
	public array $filter = [];

	private const CATALOG_TYPES = [
		'economic_entity' => 'Hospodařící subjekt',
		'center' => 'Středisko',
		'bastion' => 'Bašta',
		'manager' => 'Správce (povodí/toku)',
		'region' => 'Kraj',
		'orp' => 'ORP',
	];

	public function __construct(
		private DbRepository $dbRepository,
		private Passwords $passwords,
	) {
		parent::__construct();
	}

	/**
	 * Zjistí, zda má přihlášený uživatel globální rozsah správy kontaktů/uživatelů.
	 */
	private function isGlobalAdmin(): bool
	{
		$identity = $this->getUser()->getIdentity();
		if (!$identity) return false;
		$userRolesJson = $identity->getData()['roles'] ?? '[]';
		$userRoleIds = json_decode($userRolesJson, true);
		if (empty($userRoleIds) || !is_array($userRoleIds)) return false;

		$rolesDefinitions = $this->dbRepository->findRolesAccessPolicies($userRoleIds);
		foreach ($rolesDefinitions as $roleDef) {
			$policies = json_decode($roleDef->access_policies ?? '{}', true);
			$scope = $policies['contacts']['scope'] ?? $policies['ponds']['scope'] ?? null;
			if ($scope === 'all') {
				return true;
			}
		}
		return false;
	}

	/**
	 * Vrátí ID subjektu pro lokálního administrátora (nebo null pro globálního administrátora).
	 */
	private function getScopedSubjectId(): ?int
	{
		if ($this->isGlobalAdmin()) {
			return null;
		}
		$identity = $this->getUser()->getIdentity();
		$subjectId = $identity ? ($identity->getData()['subject_id'] ?? null) : null;
		return $subjectId ? (int)$subjectId : 0;
	}

	/**
	 * Vrátí název subjektu přihlášeného lokálního administrátora.
	 */
	private function getScopedSubjectName(): ?string
	{
		$subjectId = $this->getScopedSubjectId();
		if (!$subjectId) return null;
		$subject = $this->dbRepository->findCatalogById($subjectId);
		return $subject ? $subject->name : null;
	}

	public function actionDefault(): void
	{
		// Komponenty (filterForm, bulkForm) se vytvoří automaticky díky traitu ListPresenterTrait.
	}

	public function renderDefault(): void
	{
		$this->sanitizeSorting(self::ALLOWED_SORT_COLUMNS, 'name');
		$scopedSubjectId = $this->getScopedSubjectId();
		$contactsQuery = $this->dbRepository->getContactsGridQuery($this->filter, $this->filterConfig, $scopedSubjectId);

		$this->paginator = new Paginator();
		$this->paginator->setPage($this->page);
		$this->paginator->setItemsPerPage($this->itemsPerPage);
		$this->paginator->setItemCount($contactsQuery->count());

		$this->template->contacts = $contactsQuery
			->orderBy($this->sortBy, $this->sortDir)
			->limit($this->paginator->getLength())
			->offset($this->paginator->getOffset())
			->fetchAll();

		$this->template->paginator = $this->paginator;
		$this->template->sortBy = $this->sortBy;
		$this->template->sortDir = $this->sortDir;
		$this->template->filter = $this->filter;
		$this->template->filterConfig = $this->filterConfig;

		$this->template->isGlobalAdmin = $this->isGlobalAdmin();
		$this->template->scopedSubjectId = $scopedSubjectId;
		$this->template->scopedSubjectName = $this->getScopedSubjectName();

		$subjectType = $this->filter['subject_type_code'] ?? null;
		$this->template->subjects = $subjectType ? $this->dbRepository->findAllCatalogPairsByType($subjectType) : [];
		$this->template->currentFilterSubjectIdJson = Nette\Utils\Json::encode($this->filter['subject_id'] ?? null);
		$this->template->catalogTypes = self::CATALOG_TYPES;

		if ($this->isAjax()) {
			$this->redrawControl('list');
			$this->redrawControl('filterButton');
		}
	}

	public function actionEdit(int $contactId): void
	{
		$contact = $this->dbRepository->findContactById($contactId);
		if (!$contact) {
			$this->error('Kontakt nebyl nalezen.');
		}

		$scopedSubjectId = $this->getScopedSubjectId();
		if ($scopedSubjectId !== null && (int)$contact->subject_id !== $scopedSubjectId) {
			$this->error('K tomuto kontaktu nemáte oprávnění.', IResponse::S403_FORBIDDEN);
		}

		$defaults = $contact->toArray();
		$defaults['is_user'] = $this->dbRepository->isUserActive($contactId);

		// Načtení subject_id a jeho typu pro formulář (pouze pro globálního administrátora)
		if ($contact->subject_id && $this->isGlobalAdmin()) {
			$subjectCatalogItem = $this->dbRepository->findCatalogById($contact->subject_id);
			if ($subjectCatalogItem) {
				$defaults['subject_id'] = $contact->subject_id;
				$defaults['subject_type'] = $subjectCatalogItem->catalog_type;
			}
		}

		// Načtení rolí
		$rolesJson = $this->dbRepository->findUserRolesById($contactId);
		if ($rolesJson !== null) {
			$defaults['user']['roles'] = json_decode($rolesJson ?: '[]', true);
		}

		// Naplníme select box pro primární subjekt na základě načteného typu
		if (isset($defaults['subject_type']) && isset($this['contactForm']['subject_id'])) {
			$this->populateSubjectSelect($defaults['subject_type'], $this['contactForm']['subject_id']);
		}

		$this['contactForm']->setDefaults($defaults);
	}

	public function renderEdit(int $contactId): void
	{
		$this->template->isGlobalAdmin = $this->isGlobalAdmin();
		$this->template->scopedSubjectId = $this->getScopedSubjectId();
		$this->template->scopedSubjectName = $this->getScopedSubjectName();
	}

	public function renderAdd(): void
	{
		$this->setView('edit');
		$this->template->isGlobalAdmin = $this->isGlobalAdmin();
		$this->template->scopedSubjectId = $this->getScopedSubjectId();
		$this->template->scopedSubjectName = $this->getScopedSubjectName();
	}

	protected function createComponentContactForm(): Form
	{
		$form = new Form;
		$form->addText('name', 'Jméno a příjmení')->setRequired();
		$form->addEmail('email', 'Email');
		$form->addText('phone', 'Telefon');

		$form->addCheckbox('is_user', 'Vytvořit/přiřadit systémový účet')
			->setCaption('');

		$userContainer = $form->addContainer('user');
		$userContainer->addPassword('password', 'Heslo')
			->setOption('description', 'Vyplňte pouze pro nastavení nového nebo změnu stávajícího hesla.');

		$isGlobalAdmin = $this->isGlobalAdmin();
		$roles = $this->dbRepository->findAssignableRolesPairs($isGlobalAdmin);
		$userContainer->addMultiSelect('roles', 'Uživatelské role', $roles);

		// --- Výběr primárního subjektu uživatele ---
		$subjectTypes = [
			'economic_entity' => 'Hospodařící subjekt',
			'center' => 'Středisko',
			'bastion' => 'Bašta',
			'manager' => 'Správce (povodí/toku)',
			'region' => 'Kraj',
			'orp' => 'ORP',
		];

		if ($isGlobalAdmin) {
			$form->addSelect('subject_type', 'Typ primárního subjektu:', $subjectTypes)
				->setPrompt('- Vyberte typ subjektu -')
				->setHtmlAttribute('data-nette-toggle-dependent-select', $this->link('updateSubjectSelect!'));

			$subjectIdSelect = $form->addSelect('subject_id', 'Primární subjekt:', [])
				->setPrompt('- Vyberte subjekt -');

			$form->onAnchor[] = function (Form $form) use ($subjectIdSelect): void {
				$submittedData = $form->getHttpData();
				$type = $submittedData['subject_type'] ?? null;
				if ($type) {
					$this->populateSubjectSelect($type, $subjectIdSelect);
				}
			};
		} else {
			$scopedSubjectId = $this->getScopedSubjectId();
			$form->addHidden('subject_id', (string)$scopedSubjectId);
		}

		$form->addSubmit('send', 'Uložit');
		$form->onSuccess[] = [$this, 'contactFormSucceeded'];
		return $form;
	}

	public function contactFormSucceeded(Form $form, ArrayHash $data): void
	{
		$contactId = $this->getParameter('contactId') ? (int)$this->getParameter('contactId') : null;
		$isGlobalAdmin = $this->isGlobalAdmin();
		$scopedSubjectId = $this->getScopedSubjectId();

		if ($contactId && $scopedSubjectId !== null) {
			$existing = $this->dbRepository->findContactById($contactId);
			if (!$existing || (int)$existing->subject_id !== $scopedSubjectId) {
				$this->error('K tomuto kontaktu nemáte oprávnění.', IResponse::S403_FORBIDDEN);
			}
		}

		try {
			$this->dbRepository->transaction(function() use ($form, $data, $contactId, $isGlobalAdmin, $scopedSubjectId) {
				$subjectId = $isGlobalAdmin
					? (($data->subject_id ?? null) ?: null)
					: $scopedSubjectId;

				$contactData = [
					'name' => $data->name,
					'email' => $data->email,
					'phone' => $data->phone,
					'subject_id' => $subjectId,
				];

				if ($data->is_user) {
					if (empty($data->email)) {
						throw new \Exception('EMAIL_REQUIRED');
					}

					$submittedRoles = array_map('intval', $data->user['roles'] ?? []);

					// Lokální administrátor nesmí přiřadit role s globálním rozsahem
					if (!$isGlobalAdmin) {
						$assignableRoles = array_keys($this->dbRepository->findAssignableRolesPairs(false));
						foreach ($submittedRoles as $rId) {
							if (!in_array($rId, $assignableRoles, true)) {
								throw new \Exception('UNAUTHORIZED_ROLE');
							}
						}
					}

					$contactData['roles'] = json_encode(array_values($submittedRoles));

					if (!empty($data->user['password'])) {
						$contactData['password'] = $this->passwords->hash($data->user['password']);
					} elseif (!$contactId || !$this->dbRepository->isUserActive($contactId)) {
						$contactData['password'] = $this->passwords->hash(Nette\Utils\Random::generate(12));
						$this->flashMessage('Byl vytvořen nový systémový účet s náhodným heslem.', 'info');
					}
				} else {
					if (!$contactId || $contactId !== $this->getUser()->getId()) {
						$contactData['password'] = null;
						$contactData['roles'] = null;
					}
				}

				if ($contactId) {
					$this->dbRepository->updateContact($contactId, $contactData);
					$this->flashMessage('Kontakt byl úspěšně upraven.', 'success');
				} else {
					$contactId = $this->dbRepository->insertContact($contactData);
					$this->flashMessage('Kontakt byl úspěšně vytvořen.', 'success');
				}
			});
		} catch (Dibi\UniqueConstraintViolationException $e) {
			$form->addError('Uživatel s tímto e-mailem již existuje.');
			return;
		} catch (\Exception $e) {
			if ($e->getMessage() === 'EMAIL_REQUIRED') {
				$form->addError('Pro vytvoření systémového účtu je nutné vyplnit e-mail.');
				return;
			}
			if ($e->getMessage() === 'UNAUTHORIZED_ROLE') {
				$form->addError('Nemáte oprávnění přiřadit vybranou roli.');
				return;
			}
			$this->flashMessage('Při ukládání došlo k chybě.', 'danger');
			\Tracy\Debugger::log($e, \Tracy\ILogger::EXCEPTION);
			return;
		}

		$this->redirect('default');
	}

	/**
	 * Handler pro AJAX požadavek na aktualizaci select boxu pro primární subjekt.
	 */
	public function handleUpdateSubjectSelect(?string $subjectType = null): void
	{
		$items = [];
		if ($subjectType && $this->isGlobalAdmin()) {
			$items = $this->dbRepository->findAllCatalogPairsByType($subjectType);
		}
		$this->sendJson(['subjects' => $items]);
	}

	private function populateSubjectSelect(?string $subjectType, \Nette\Forms\Controls\SelectBox $subjectSelect): void
	{
		if ($subjectType) {
			$items = $this->dbRepository->findAllCatalogPairsByType($subjectType);
			$subjectSelect->setItems($items);
		}
	}

	public function handleDelete(int $contactId): void
	{
		if ($contactId === $this->getUser()->getId()) {
			$this->flashMessage('Nelze smazat vlastní uživatelský kontakt.', 'danger');
			$this->redirect('default');
			return;
		}

		$scopedSubjectId = $this->getScopedSubjectId();
		if ($scopedSubjectId !== null) {
			$contact = $this->dbRepository->findContactById($contactId);
			if (!$contact || (int)$contact->subject_id !== $scopedSubjectId) {
				$this->error('K této akci nemáte oprávnění.', IResponse::S403_FORBIDDEN);
			}
		}

		$this->dbRepository->softDeleteContact($contactId);
		$this->flashMessage('Kontakt byl přesunut do koše.', 'success');
		$this->redirect('default');
	}

	public function handleBulkDelete(array $contactIds): void
	{
		if (!$this->getUser()->isAllowed('Contact', 'delete')) {
			$this->error('Nemáte oprávnění pro tuto akci.', IResponse::S403_FORBIDDEN);
		}

		$currentUserId = $this->getUser()->getId();
		$scopedSubjectId = $this->getScopedSubjectId();

		$filteredContactIds = array_filter($contactIds, function($id) use ($currentUserId, $scopedSubjectId) {
			if ((int)$id === $currentUserId) return false;
			if ($scopedSubjectId !== null) {
				$contact = $this->dbRepository->findContactById((int)$id);
				return $contact && (int)$contact->subject_id === $scopedSubjectId;
			}
			return true;
		});

		if (empty($filteredContactIds)) {
			$this->flashMessage('Nebyly vybrány žádné platné položky ke smazání.', 'warning');
		} else {
			$count = $this->dbRepository->bulkSoftDeleteContacts($filteredContactIds);
			$label = 'kontaktů';
			if ($count === 1) {
				$label = 'kontakt';
			} elseif ($count >= 2 && $count <= 4) {
				$label = 'kontakty';
			}
			$this->flashMessage("Bylo úspěšně smazáno {$count} {$label}.", 'success');
		}

		if ($this->isAjax()) {
			$this->redrawControl('list');
			$this->redrawControl('flashes');
		} else {
			$this->redirect('default');
		}
	}
}