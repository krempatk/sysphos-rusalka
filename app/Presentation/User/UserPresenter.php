<?php

declare(strict_types=1);

namespace App\Presentation\User;

use App\Model\Security\MyAuthorizator;
use App\Presentation\Base\SecuredPresenter;
use App\Presentation\Traits\ListPresenterTrait;
use App\Presentation\Traits\UserSettingsTrait;
use Dibi;
use Nette;
use Nette\Utils\Paginator;
use Nette\Application\UI\Form;
use Nette\Security\Passwords;
use Nette\Utils\ArrayHash;

final class UserPresenter extends SecuredPresenter
{
	use ListPresenterTrait;
	use UserSettingsTrait;

	// Persistent parameters for list views, defined here with presenter-specific defaults.
	#[Nette\Application\Attributes\Persistent]
	public int $page = 1;
	#[Nette\Application\Attributes\Persistent]
	public int $itemsPerPage = 15;
	#[Nette\Application\Attributes\Persistent]
	public string $sortBy = 'id';
	#[Nette\Application\Attributes\Persistent]
	public string $sortDir = 'ASC';

	private const ALLOWED_SORT_COLUMNS = ['id', 'username', 'email'];
	private array $filterConfig = [
		'username' => ['type' => 'text', 'label' => 'Uživatelské jméno', 'db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
		'email' => ['type' => 'text', 'label' => 'Email', 'db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
	];

	protected ?Paginator $paginator = null;
	private ?Dibi\Fluent $usersQuery = null;

	#[Nette\Application\Attributes\Persistent]
	public ?int $userId = null;

	#[Nette\Application\Attributes\Persistent]
	public array $filter = [];

	public function __construct(
		private Dibi\Connection $db,
		private Passwords $passwords,
	) {
		// Dynamicky přidáme filtr pro oprávnění
		$this->filterConfig['permissions'] = [
			'type' => 'select', 'label' => 'Uživatelská práva',
			'items' => MyAuthorizator::getPermissionsList(),
			// Použijeme speciální klíč pro surovou WHERE podmínku, která využije JSON_CONTAINS
			'db_raw_where' => 'JSON_CONTAINS(permissions, %i)',
		];
	}

	public function actionDefault(): void
	{
		$settings = $this->getUserSettings();
		$storedItemsPerPage = $settings['userList']['itemsPerPage'] ?? null;

		// Pokud uživatel přichází na stránku poprvé (bez parametru v URL) a má uložené nastavení, použijeme ho.
		if ($storedItemsPerPage !== null && $this->getParameter('itemsPerPage') === null) {
			$this->itemsPerPage = $storedItemsPerPage;
		}

		// Pokud se aktuální hodnota (z URL nebo výchozí) liší od uložené, uložíme novou pro příští návštěvu.
		if ($this->itemsPerPage !== $storedItemsPerPage) {
			if (!isset($settings['userList']) || !is_array($settings['userList'])) {
				$settings['userList'] = [];
			}
			$settings['userList']['itemsPerPage'] = $this->itemsPerPage;
			$this->saveUserSettings($settings);
		}
	}

	public function renderDefault(): void
	{
		$this->sanitizeSorting(self::ALLOWED_SORT_COLUMNS, 'id');
		$this->usersQuery = $this->getUsersQuery();
		$this->paginator = new Paginator();
		$this->paginator->setPage($this->page);
		$this->paginator->setItemsPerPage($this->itemsPerPage);
		// Set total item count efficiently by running `SELECT COUNT(*)`
		$this->paginator->setItemCount($this->usersQuery->count());

		if ($this->paginator->getPage() !== $this->page) {
			$this->redirect('this', ['page' => $this->paginator->getPage()]);
		}

		// Zajištění správného řazení
		$orderBy = new Dibi\Expression('%n %sql', $this->sortBy, $this->sortDir);
		// Pro sloupec 'id' explicitně vynutíme numerické řazení pomocí CAST.
		// Tím zajistíme správné chování a sjednotíme ho napříč aplikací.
		if ($this->sortBy === 'id') {
			$orderBy = new Dibi\Expression('CAST(id AS UNSIGNED) %sql', $this->sortDir);
		}
		$this->template->users = $this->usersQuery
			->orderBy($orderBy)
			->limit($this->paginator->getLength())
			->offset($this->paginator->getOffset())
			->fetchAll();

		$this->template->sortBy = $this->sortBy;
		$this->template->sortDir = $this->sortDir;
		$this->template->paginator = $this->paginator;
		$this->template->itemCount = $this->paginator->getItemCount();
		$this->template->itemsPerPage = $this->itemsPerPage;
		$this->template->currentPage = $this->paginator->getPage();

		$this->template->filterConfig = $this->filterConfig; // Předáme konfiguraci filtrů do šablony
		$this->template->filter = $this->filter;

		$activeFilterTexts = [];
		foreach ($this->filter as $key => $value) {
			if (!empty($value) && isset($this->filterConfig[$key])) {
				$config = $this->filterConfig[$key];
				$displayValue = $value;
				if ($config['type'] === 'select' && isset($config['items'][$value])) {
					$displayValue = $config['items'][$value];
				}
				$activeFilterTexts[] = $config['label'] . ': ' . $displayValue;
			}
		}
		$this->template->activeFiltersTooltip = implode("\n", $activeFilterTexts);

		if ($this->isAjax()) {
			$this->redrawControl('filterButton');
			$this->redrawControl('list'); // Změníme název snippetu na 'listWrapper'
		}
	}

	private function getUsersQuery(): Dibi\Fluent
	{
		$query = $this->db->select('*')->from('ubli_users')
			->where('deleted_at IS NULL');

		foreach ($this->filter as $key => $value) {
			// Použijeme explicitní kontrolu, aby hodnota '0' byla považována za platný filtr.
			if (($value === '' || $value === null) || !isset($this->filterConfig[$key])) {
				continue;
			}

			$config = $this->filterConfig[$key];

			if (isset($config['db_raw_where'])) {
				$query->where($config['db_raw_where'], $value);
			} elseif (isset($config['db_operator'])) {
				$formattedValue = isset($config['db_format']) ? sprintf($config['db_format'], $value) : $value;
				$query->where('%n %sql %s', $key, $config['db_operator'], $formattedValue);
			}
		}
		return $query;
	}

	public function renderEdit(int $userId): void
	{
		$this->userId = $userId;
		$user = $this->db->select('id, username, email, permissions')
			->from('ubli_users')
			->where('id = %i', $userId)
			->fetch();

		if (!$user) {
			$this->error('Uživatel nebyl nalezen.'); // Zobrazí 404 stránku
		}

		$defaults = $user->toArray();
		// Dekódujeme JSON a předáme pole IDček do formuláře
		$defaults['permissions'] = json_decode($user->permissions ?? '[]', true);

		$this['userForm']->setDefaults($defaults);
		$this['userForm']['send']->setCaption('Uložit');
		$this->template->title = 'Upravit uživatele: ' . $user->username;
	}


	public function actionAdd(): void
	{
		$this->userId = null;
		$this['userForm']['password']->setRequired('Je nutné zadat heslo pro nového uživatele.');
		$this['userForm']['send']->setCaption('Uložit');
	}


	public function renderAdd(): void
	{
		$this->template->title = 'Přidat nového uživatele';
		// Explicitně řekneme, aby se použila šablona z editace
		$this->getTemplate()->setFile(__DIR__ . '/edit.latte');
	}


	protected function createComponentUserForm(): Form
	{
		$form = new Form;
		$form->addText('username', 'Uživatelské jméno')
			->setRequired()
			->setHtmlAttribute('placeholder', ' ');

		$form->addEmail('email', 'Email')
			->setRequired()
			->setHtmlAttribute('placeholder', ' ');

		// Připravíme pole oprávnění pro CheckboxList
		$permissions = [];
		foreach (MyAuthorizator::MODULES as $module => $privileges) {
			$group = [];
			foreach ($privileges as $id => $label) {
				$group[$id] = $label;
			}
			$permissions[$module] = $group;
		}

		$form->addCheckboxList('permissions', 'Uživatelská práva', $permissions)
			->checkDefaultValue(false); // Vypne validaci výchozích hodnot proti klíčům

		$form->addPassword('password', 'Nové heslo')
			->setOption('description', 'Vyplňte pouze v případě změny hesla.')
			->setHtmlAttribute('placeholder', ' ');
		$form->addSubmit('send', 'Uložit');
		$form->onSuccess[] = [$this, 'userFormSucceeded'];
		return $form;
	}

	public function userFormSucceeded(Form $form, ArrayHash $data): void
	{
		// WORKAROUND: Nette Forms CheckboxList nezpracovává správně odeslané hodnoty,
		// pokud jsou položky seskupeny. Načteme je proto přímo z HTTP požadavku.
		$permissionsData = $this->getHttpRequest()->getPost('permissions');
		// Přepíšeme (pravděpodobně prázdná) data z formuláře těmi skutečnými z POST.
		$data->permissions = $permissionsData;
		try {
			$this->saveUser($this->userId, $data);
			$this->flashMessage(
				$this->userId ? 'Uživatel byl úspěšně upraven.' : 'Uživatel byl úspěšně přidán.',
				'success'
			);
			$this->redirect('default');

		} catch (Dibi\UniqueConstraintViolationException $e) {
			$form->addError('Uživatel s tímto jménem nebo e-mailem již existuje.');
		}
	}


	public function handleDelete(int $userId): void
	{
		if (!$this->getUser()->isAllowed('User', 'delete')) {
			$this->flashMessage('K této akci nemáte oprávnění.', 'danger');
			$this->redirect('this');
			return;
		}
		if ($this->checkSelfDelete($userId)) {
			return; // The method handles the redirect
		}
		$this->db->update('ubli_users', [
			'deleted_at' => new \DateTimeImmutable(), // Použijeme DateTimeImmutable pro konzistenci
		])->where('id = %i', $userId)->execute();

		$this->flashMessage('Uživatel byl přesunut do koše.', 'success');
		if ($this->isAjax()) {
			$this->redrawControl('userList');
		} else {
			$this->redirect('this');
		}
	}

	/**
	 * Handles the bulk deletion of users via an AJAX request.
	 * @param array $userIds
	 */
	public function handleBulkDelete(array $userIds): void
	{
		if (!$this->getUser()->isAllowed($this->getName(), 'delete')) {
			$this->flashMessage('K této akci nemáte oprávnění.', 'danger');
		} elseif (empty($userIds)) {
			$this->flashMessage('Nebyly vybrány žádné položky.', 'warning');
		} else {
			// Převedeme všechna ID na integer pro bezpečnost
			$userIds = array_map('intval', $userIds);
			$currentUserId = $this->getUser()->getId();

			// Zkontrolujeme, zda se uživatel nepokouší smazat sám sebe
			if (in_array($currentUserId, $userIds, true)) {
				$this->flashMessage('Nemůžete smazat sami sebe. Tato akce byla pro váš účet přeskočena.', 'warning');
				// Odfiltrujeme ID aktuálního uživatele
				$userIds = array_filter($userIds, fn($id) => $id !== $currentUserId);
			}

			if (!empty($userIds)) {
				// Provedeme jeden efektivní databázový dotaz
				$this->db->update('ubli_users', ['deleted_at' => new \DateTime()])->where('id IN %in', $userIds)->execute();
				$deletedCount = $this->db->getAffectedRows(); // Použijeme getAffectedRows() pro získání počtu smazaných řádků

				if ($deletedCount > 0) {
					$this->flashMessage("Úspěšně přesunuto $deletedCount uživatelů do koše.", 'success');
				}
			}
		}

		$this->redrawControl('list'); // Změníme název snippetu na 'listWrapper'
		$this->redrawControl('flashes');
	}


	/**
	 * Zabrání uživateli smazat sám sebe.
	 */
	private function checkSelfDelete(int $userId, bool $isBulk = false): bool
	{
		if ($userId === $this->getUser()->getId()) {
			$this->flashMessage('Nemůžete smazat sami sebe. Tato akce byla přeskočena.', 'warning');
			if (!$isBulk) {
				$this->redirect('this');
			}
			return true; // Indicate that deletion should be skipped
		}
		return false;
	}


	private function saveUser(?int $userId, ArrayHash $data): void
	{
		$values = [
			'username' => $data->username,
			'email' => $data->email,
			// Z POST dat získáme klíče (což jsou ID oprávnění), převedeme je na integery
			// a uložíme jako JSON pole. Tím zajistíme správný formát pro MyAuthorizator.
			'permissions' => json_encode(
				array_map('intval', array_values($data->permissions ?? []))
			),
		];

		if (!empty($data->password)) {
			$values['password'] = $this->passwords->hash($data->password);
		}

		if ($userId) {
			$this->db->update('ubli_users', $values)->where('id = %i', $userId)->execute();
		} else {
			$this->db->insert('ubli_users', $values)->execute();
		}
	}
}