<?php

declare(strict_types=1);

namespace App\Presentation\Role;

use App\Model\Security\MyAuthorizator;
use App\Model\DbRepository;
use App\Presentation\Base\SecuredPresenter; // Předpokládám, že toto je správná cesta
use App\Presentation\Traits\ListPresenterTrait;
use Dibi;
use Nette;
use Nette\Application\Responses\CallbackResponse;
use Nette\Application\UI\Form;
use Nette\Utils\ArrayHash;
use Nette\Utils\Paginator;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class RolePresenter extends SecuredPresenter
{
	use ListPresenterTrait;

	// Persistentní parametry pro výpis, sjednocené s ostatními presentery.
	#[Nette\Application\Attributes\Persistent]
	public int $page = 1;
	#[Nette\Application\Attributes\Persistent]
	public int $itemsPerPage = 15;
	#[Nette\Application\Attributes\Persistent]
	public string $sortBy = 'name';
	#[Nette\Application\Attributes\Persistent]
	public string $sortDir = 'ASC';

	#[Nette\Application\Attributes\Persistent]
	public array $filter = [];

	private const ALLOWED_SORT_COLUMNS = ['id', 'name'];
	private array $filterConfig = [
		'name' => ['type' => 'text', 'label' => 'Název', 'db_operator' => 'LIKE', 'db_format' => '%%%s%%'],
	];
	protected ?Paginator $paginator = null;

	public function __construct(
		private DbRepository $dbRepository,
	) {
		parent::__construct();
	}

	protected function startup(): void
	{
		parent::startup();
		if (!$this->isGlobalAdmin()) {
			$this->error('Správa rolí je dostupná pouze pro administrátory s globálním rozsahem správy.', \Nette\Http\IResponse::S403_FORBIDDEN);
		}
	}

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

	public function renderDefault(): void
	{
		$this->sanitizeSorting(self::ALLOWED_SORT_COLUMNS, 'name');
		$rolesQuery = $this->dbRepository->getRolesGridQuery($this->filter, $this->filterConfig);

		$this->paginator = new Paginator();
		$this->paginator->setPage($this->page);
		$this->paginator->setItemsPerPage($this->itemsPerPage);
		$this->paginator->setItemCount($rolesQuery->count());

		$this->template->roles = $rolesQuery
			->orderBy($this->sortBy, $this->sortDir)
			->limit($this->paginator->getLength())
			->offset($this->paginator->getOffset())
			->fetchAll();

		$this->template->paginator = $this->paginator;
		$this->template->sortBy = $this->sortBy;
		$this->template->sortDir = $this->sortDir;
		$this->template->filter = $this->filter;
		$this->template->filterConfig = $this->filterConfig;

		if ($this->isAjax()) {
			$this->redrawControl('filterButton');
			$this->redrawControl('list');
		}
	}

	public function actionEdit(int $roleId): void
	{
		if (!$this->getUser()->isAllowed('Role', 'edit')) {
			$this->error('K této akci nemáte oprávnění.', \Nette\Http\IResponse::S403_FORBIDDEN);
		}

		$role = $this->dbRepository->findRoleById($roleId);
		if (!$role) {
			$this->error('Role not found');
		}

		$defaults = $role->toArray();
		// Dekódujeme JSON s oprávněními a předáme pole IDček do formuláře
		$defaults['permissions'] = json_decode($role->permissions ?? '[]', true);

		// Dekódujeme JSON s pravidly a předáme hodnoty do jednotlivých selectů
		// Původní struktura: {"ponds": {"scope": "all"}}
		// Cílová struktura pro formulář: {"ponds": "all"}
		$accessPolicies = json_decode($role->access_policies ?? '{}', true);
		$defaults['access_policies'] = array_map(function ($policy) {
			return $policy['scope'] ?? null;
		}, $accessPolicies);

		$this['roleForm']->setDefaults($defaults);
		$this->template->modulesConfig = self::getModulesConfig();
	}

	public function renderAdd(): void
	{
		$this->setView('edit');
		$this->template->modulesConfig = self::getModulesConfig();
	}

	/**
	 * Vrátí krátkou zkratku pro název role (např. do titulku záložky prohlížeče).
	 */
	public static function getRoleAbbreviation(string $roleName): string
	{
		$normalized = mb_strtolower(trim($roleName));
		$map = [
			'programátor' => 'DEV',
			'vývojář' => 'DEV',
			'superadmin' => 'SA',
			'admin subjektu' => 'AS',
			'rybář' => 'RYB',
			'rybníkář' => 'RYB',
			'správce povodí' => 'SP',
			'státní správa' => 'SS',
			'samospráva' => 'SS',
			'vědecká obec' => 'VO',
			'čtení' => 'ČT',
		];

		foreach ($map as $needle => $abbr) {
			if (str_contains($normalized, $needle)) {
				return $abbr;
			}
		}

		// Fallback pro případné nové role: první 3 písmena názvu
		return mb_strtoupper(mb_substr(preg_replace('/\s+/', '', $roleName) ?? $roleName, 0, 3));
	}

	public static function getModulesConfig(): array
	{
		return [
			'ponds' => [
				'title' => 'Rybníky a vodní plochy',
				'icon' => 'fa-solid fa-water',
				'policy_field' => 'ponds',
				'policy_label' => 'Rozsah přístupu k rybníkům',
				'groups' => [
					[
						'title' => null,
						'items' => [
							1 => ['label' => 'Číst data rybníků', 'desc' => 'Nahlížení na karty, geometrii a mapu rybníků', 'is_read' => true],
							2 => ['label' => 'Vytvářet a upravovat rybníky', 'desc' => 'Přidávání nových rybníků a editace parametrů', 'is_read' => false],
							3 => ['label' => 'Mazat rybníky', 'desc' => 'Odstraňování rybníků (přesun do koše)', 'is_read' => false],
						],
					],
				],
			],
			'balance' => [
				'title' => 'Rybníkář (Hospodářská bilance)',
				'icon' => 'fa-solid fa-scale-balanced',
				'policy_field' => 'balance_detail',
				'policy_label' => 'Režim hospodářských dat',
				'groups' => [
					[
						'title' => null,
						'items' => [
							11 => ['label' => 'Číst bilance', 'desc' => 'Nahlížení do bilancí a přehledů', 'is_read' => true],
							12 => ['label' => 'Zapisovat a upravovat bilance', 'desc' => 'Zápis krmiv, hnojení a přepočet bilancí', 'is_read' => false],
							13 => ['label' => 'Mazat záznamy v bilancích', 'desc' => 'Mazání bilančních záznamů a položek', 'is_read' => false],
						],
					],
				],
			],
			'monitoring' => [
				'title' => 'Monitoring a měření',
				'icon' => 'fa-solid fa-chart-line',
				'policy_field' => 'monitoring',
				'policy_label' => 'Rozsah profilů a měření',
				'groups' => [
					[
						'title' => 'Měření a časové řady',
						'items' => [
							4 => ['label' => 'Číst data měření', 'desc' => 'Nahlížení do mapy, analytických grafů a řad', 'is_read' => true],
							5 => ['label' => 'Zápis a editace měření', 'desc' => 'Zadávání a úprava naměřených hodnot', 'is_read' => false],
							6 => ['label' => 'Mazat měření', 'desc' => 'Odstraňování naměřených dat', 'is_read' => false],
							10 => ['label' => 'Export dat měření', 'desc' => 'Export hodnot do CSV / Excel', 'is_read' => true],
						],
					],
					[
						'title' => 'Monitorovací profily',
						'items' => [
							14 => ['label' => 'Zakládat monitorovací profily', 'desc' => 'Založení nového profilu dle typu subjektu', 'is_read' => false],
							15 => ['label' => 'Editovat monitorovací profily', 'desc' => 'Úprava parametrů profilu a vazby na rybník', 'is_read' => false],
							16 => ['label' => 'Mazat monitorovací profily', 'desc' => 'Odstraňování monitorovacích profilů', 'is_read' => false],
						],
					],
				],
			],
			'admin' => [
				'title' => 'Administrace a systém',
				'icon' => 'fa-solid fa-gear',
				'policy_field' => 'contacts',
				'policy_label' => 'Rozsah uživatelů a administrace',
				'groups' => [
					[
						'title' => null,
						'items' => [
							7 => ['label' => 'Číst administraci', 'desc' => 'Nahlížení na uživatele, číselníky, konstanty a koš', 'is_read' => true],
							8 => ['label' => 'Editovat administraci', 'desc' => 'Správa uživatelů, číselníků, konstant a koše', 'is_read' => false],
							9 => ['label' => 'Mazat v administraci', 'desc' => 'Mazání uživatelů a trvalé vysypání koše', 'is_read' => false],
						],
					],
				],
			],
		];
	}

	protected function createComponentRoleForm(): Form
	{
		$form = new Form;
		$form->addText('name', 'Název:')
			->setRequired();

		// Připravíme dva formáty pole oprávnění:
		// 1. Seskupené pole pro vizuální zobrazení v šabloně (optgroups).
		$groupedPermissions = [];
		// 2. Ploché pole [id => label] pro interní logiku Nette Forms.
		$flatPermissions = [];

		foreach (MyAuthorizator::MODULES as $module => $privileges) {
			$group = [];
			foreach ($privileges as $id => $label) {
				$group[$id] = $label;
				$flatPermissions[$id] = "$module - $label";
			}
			$groupedPermissions[$module] = $group;
		}

		// Použijeme plochý seznam pro interní logiku a seskupený předáme do šablony přes option.
		$form->addCheckboxList('permissions', 'Oprávnění k modulům:', $flatPermissions)
			->setOption('grouped_items', $groupedPermissions)
			->checkDefaultValue(false);

		// --- Uživatelsky přívětivé nastavení přístupových rozsahů (scopes) ---
		$policiesContainer = $form->addContainer('access_policies');

		foreach (self::getPolicyModulesConfig() as $module => $config) {
			$policiesContainer->addSelect($module, $config['label'], $config['scopes'])
				->setPrompt('- Výchozí (žádný přístup) -');
		}
		$form->addSubmit('send', 'Uložit');
		$form->onSuccess[] = [$this, 'roleFormSucceeded'];
		return $form;
	}

	/**
	 * Definice modulů pro rozsahy přístupu (access_policies) sdílená mezi formulářem a exportem.
	 */
	public static function getPolicyModulesConfig(): array
	{
		return [
			'ponds' => [
				'label' => 'Rozsah přístupu k rybníkům',
				'scopes' => [
					'all' => 'Všechny rybníky v celém IS',
					'subject' => 'Pouze rybníky v gesci subjektu',
				],
			],
			'balance_detail' => [
				'label' => 'Režim hospodářských dat',
				'scopes' => [
					'full' => 'Plná hospodářská data (krmiva, výlovy, bilance)',
					'drp_aggregate' => 'Pouze agregovaná DRP bilance (fosfor)',
				],
			],
			'monitoring' => [
				'label' => 'Rozsah profilů a měření',
				'scopes' => [
					'all' => 'Všechny profily a měření v celém IS',
					'subject' => 'V gesci subjektu (katalog všech profilů, měření pouze u vlastních a nasdílených)',
				],
			],
			'contacts' => [
				'label' => 'Rozsah uživatelů a kontaktů',
				'scopes' => [
					'all' => 'Všichni uživatelé v celém IS (globální správa)',
					'subject' => 'Pouze uživatelé v gesci subjektu (lokální správa)',
				],
			],
		];
	}

	public function roleFormSucceeded(Form $form, ArrayHash $data): void
	{
		$roleId = $this->getParameter('roleId') ? (int)$this->getParameter('roleId') : null;

		// Zpracování oprávnění
		// Nette formulář již vrací pole IDček, není třeba sahat do POST.
		$data->permissions = array_map('intval', $data->permissions ?? []);

		// Zpracování přístupových práv z nových select boxů
		$accessPolicies = [];
		foreach ($data->access_policies as $module => $scope) {
			// Ukládáme pouze pokud je vybrána nějaká hodnota (ne výchozí prompt)
			if (!empty($scope)) {
				$accessPolicies[$module] = ['scope' => $scope];
			}
		}

		$values = [
			'name' => $data->name,
			'permissions' => json_encode($data->permissions),
			'access_policies' => json_encode($accessPolicies),
		];

		if ($roleId) {
			$this->dbRepository->updateRole($roleId, $values);
			$this->flashMessage('Role byla úspěšně upravena.', 'success');
		} else {
			$this->dbRepository->insertRole($values);
			$this->flashMessage('Role byla úspěšně vytvořena.', 'success');
		}

		$this->redirect('default');
	}

	public function handleDelete(int $roleId): void
	{
		if (!$this->getUser()->isAllowed('Role', 'delete')) {
			$this->flashMessage('K této akci nemáte oprávnění.', 'danger');
			$this->redirect('this');
			return;
		}

		// Zde by měla být kontrola, zda role není nikde použita

		$this->dbRepository->deleteRole($roleId);
		$this->flashMessage('Role byla úspěšně smazána.', 'success');

		if ($this->isAjax()) {
			$this->redrawControl('list');
			$this->redrawControl('flashes');
		} else {
			$this->redirect('this');
		}
	}

	public function handleBulkDelete(array $roleIds): void
	{
		if (!$this->getUser()->isAllowed('Role', 'delete')) {
			$this->flashMessage('K této akci nemáte oprávnění.', 'danger');
		} elseif (!empty($roleIds)) {
			$count = $this->dbRepository->bulkDeleteRoles($roleIds);
			$this->flashMessage('Vybrané role byly úspěšně smazány.', 'success');
		}
		$this->redrawControl('list');
		$this->redrawControl('flashes');
	}

	/**
	 * Exportuje matici rolí a jejich oprávnění do souboru Excel (.xlsx).
	 */
	public function handleExportXlsx(): void
	{
		$this->sanitizeSorting(self::ALLOWED_SORT_COLUMNS, 'name');
		$roles = $this->dbRepository->getRolesGridQuery($this->filter, $this->filterConfig)
			->orderBy($this->sortBy, $this->sortDir)
			->fetchAll();

		$spreadsheet = new Spreadsheet();
		$sheet = $spreadsheet->getActiveSheet();
		$sheet->setTitle('Matice oprávnění');

		// Předpřipravená pole oprávnění a přístupových politik pro každou roli
		$rolePermissionsMap = [];
		$rolePoliciesMap = [];
		foreach ($roles as $role) {
			$perms = json_decode($role->permissions ?? '[]', true);
			$rolePermissionsMap[$role->id] = is_array($perms) ? array_flip(array_map('intval', $perms)) : [];
			$policies = json_decode($role->access_policies ?? '{}', true);
			$rolePoliciesMap[$role->id] = is_array($policies) ? $policies : [];
		}

		$totalCols = 2 + count($roles);
		$lastColLetter = Coordinate::stringFromColumnIndex($totalCols);

		// Hlavička tabulky (řádek 1)
		$sheet->setCellValue('A1', 'Modul / Oprávnění');
		$sheet->setCellValue('B1', 'Popis');
		foreach ($roles as $index => $role) {
			$colLetter = Coordinate::stringFromColumnIndex(3 + $index);
			$sheet->setCellValue($colLetter . '1', $role->name);
			$sheet->getColumnDimension($colLetter)->setWidth(22);
		}

		$sheet->getColumnDimension('A')->setWidth(36);
		$sheet->getColumnDimension('B')->setWidth(48);
		$sheet->getRowDimension(1)->setRowHeight(28);
		$sheet->getStyle("A1:{$lastColLetter}1")->applyFromArray([
			'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
			'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '198754']],
			'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
		]);
		if ($totalCols >= 3) {
			$sheet->getStyle("C1:{$lastColLetter}1")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
		}

		$row = 2;

		// Sekce funkčních oprávnění podle modulů
		foreach (self::getModulesConfig() as $module) {
			$sheet->setCellValue("A{$row}", $module['title']);
			$sheet->mergeCells("A{$row}:{$lastColLetter}{$row}");
			$sheet->getRowDimension($row)->setRowHeight(24);
			$sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->applyFromArray([
				'font' => ['bold' => true, 'color' => ['rgb' => '1E293B'], 'size' => 10],
				'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
				'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
			]);
			$row++;

			foreach ($module['groups'] as $group) {
				if (!empty($group['title'])) {
					$sheet->setCellValue("A{$row}", '  ' . $group['title']);
					$sheet->mergeCells("A{$row}:{$lastColLetter}{$row}");
					$sheet->getRowDimension($row)->setRowHeight(20);
					$sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->applyFromArray([
						'font' => ['bold' => true, 'italic' => true, 'color' => ['rgb' => '475569'], 'size' => 9],
						'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
						'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
					]);
					$row++;
				}

				foreach ($group['items'] as $permId => $permInfo) {
					$sheet->setCellValue("A{$row}", $permInfo['label']);
					$sheet->setCellValue("B{$row}", $permInfo['desc']);
					$sheet->getRowDimension($row)->setRowHeight(20);
					$sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(10);
					$sheet->getStyle("B{$row}")->getFont()->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('64748B'))->setSize(9);
					$sheet->getStyle("A{$row}:B{$row}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);

					foreach ($roles as $index => $role) {
						$colLetter = Coordinate::stringFromColumnIndex(3 + $index);
						$hasPerm = isset($rolePermissionsMap[$role->id][$permId]);
						$sheet->setCellValue("{$colLetter}{$row}", $hasPerm ? '✓' : '-');
						$sheet->getStyle("{$colLetter}{$row}")->applyFromArray([
							'font' => [
								'bold' => $hasPerm,
								'color' => ['rgb' => $hasPerm ? '0F5132' : 'ADB5BD'],
								'size' => 11,
							],
							'fill' => [
								'fillType' => Fill::FILL_SOLID,
								'startColor' => ['rgb' => $hasPerm ? 'D1E7DD' : 'FFFFFF'],
							],
							'alignment' => [
								'horizontal' => Alignment::HORIZONTAL_CENTER,
								'vertical' => Alignment::VERTICAL_CENTER,
							],
						]);
					}
					$row++;
				}
			}
		}

		// Sekce rozsahů přístupu (access_policies)
		$sheet->setCellValue("A{$row}", 'Rozsahy přístupu (Access Policies)');
		$sheet->mergeCells("A{$row}:{$lastColLetter}{$row}");
		$sheet->getRowDimension($row)->setRowHeight(24);
		$sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->applyFromArray([
			'font' => ['bold' => true, 'color' => ['rgb' => '1E293B'], 'size' => 10],
			'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2E8F0']],
			'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
		]);
		$row++;

		foreach (self::getPolicyModulesConfig() as $policyKey => $policyConfig) {
			$sheet->setCellValue("A{$row}", $policyConfig['label']);
			$sheet->setCellValue("B{$row}", 'Rozsah dat v modulu');
			$sheet->getRowDimension($row)->setRowHeight(26);
			$sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(10);
			$sheet->getStyle("B{$row}")->getFont()->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('64748B'))->setSize(9);
			$sheet->getStyle("A{$row}:B{$row}")->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);

			foreach ($roles as $index => $role) {
				$colLetter = Coordinate::stringFromColumnIndex(3 + $index);
				$scope = $rolePoliciesMap[$role->id][$policyKey]['scope'] ?? null;
				$label = $scope !== null ? ($policyConfig['scopes'][$scope] ?? $scope) : '-';
				$isGlobal = in_array($scope, ['all', 'full'], true);
				$bgColor = $scope === null ? 'FFFFFF' : ($isGlobal ? 'CFE2FF' : 'FFF3CD');
				$textColor = $scope === null ? 'ADB5BD' : ($isGlobal ? '084298' : '664D03');

				$sheet->setCellValue("{$colLetter}{$row}", $label);
				$sheet->getStyle("{$colLetter}{$row}")->applyFromArray([
					'font' => [
						'bold' => $scope !== null,
						'color' => ['rgb' => $textColor],
						'size' => 9,
					],
					'fill' => [
						'fillType' => Fill::FILL_SOLID,
						'startColor' => ['rgb' => $bgColor],
					],
					'alignment' => [
						'horizontal' => Alignment::HORIZONTAL_CENTER,
						'vertical' => Alignment::VERTICAL_CENTER,
						'wrapText' => true,
					],
				]);
			}
			$row++;
		}

		$lastRow = $row - 1;
		$sheet->getStyle("A1:{$lastColLetter}{$lastRow}")->getBorders()->getAllBorders()->applyFromArray([
			'borderStyle' => Border::BORDER_THIN,
			'color' => ['rgb' => 'CBD5E1'],
		]);
		$sheet->freezePane('C2');

		$writer = new Xlsx($spreadsheet);
		$tempFile = tempnam(sys_get_temp_dir(), 'roles_export');
		if ($tempFile === false) {
			$this->error('Nepodařilo se vytvořit dočasný soubor.', \Nette\Http\IResponse::S500_INTERNAL_SERVER_ERROR);
		}
		$writer->save($tempFile);

		$filename = 'role_opravneni_' . date('Ymd_His') . '.xlsx';
		$this->sendResponse(new CallbackResponse(function (\Nette\Http\IRequest $httpRequest, \Nette\Http\IResponse $httpResponse) use ($tempFile, $filename) {
			$httpResponse->setHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
			$httpResponse->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"; filename*=utf-8\'\'' . rawurlencode($filename));
			readfile($tempFile);
			@unlink($tempFile);
		}));
	}
}
