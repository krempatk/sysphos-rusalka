<?php

declare(strict_types=1);

namespace App\Presentation\Components;

use Nette;
use Nette\Application\UI\Control;
use Nette\Application\UI\Form;
use Dibi;
use App\Model\DbRepository;
use Nette\Http\IResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ImportControl extends Control
{
    #[Nette\Application\Attributes\Persistent]
    private string $module;

    public function __construct(
        private DbRepository $dbRepository,
    ) {
    }

    public function setModuleContext(string $module): void
    {
        $this->module = $module;
    }

    public function render(): void
    {
        $this->template->setFile(__DIR__ . '/ImportControl.latte');
		$identity = $this->getPresenter()->getUser()->getIdentity();
		$userRoleIds = json_decode($identity->getData()['roles'] ?? '[]', true);
		$subjectId = $identity->getData()['subject_id'] ?? null;

		$this->template->ponds = $this->dbRepository->findAllActivePondsForSelect($userRoleIds, $subjectId);
        $this->template->module = $this->module;
        $this->template->render();
    }

    protected function createComponentImportForm(): Form
    {
        $form = new Form;
		$identity = $this->getPresenter()->getUser()->getIdentity();
		$userRoleIds = json_decode($identity->getData()['roles'] ?? '[]', true);
		$subjectId = $identity->getData()['subject_id'] ?? null;

		if ($this->module !== 'BalanceConstant') {
			$ponds = $this->dbRepository->findAllActivePondsForSelect($userRoleIds, $subjectId);
			$form->addSelect('pond_id', 'Rybník:', $ponds)->setPrompt('Vyberte rybník')->setRequired('Vyberte rybník');
		}
        
        if ($this->module === 'Measurement') {
            $form->addText('coordinates_gps', 'GPS souřadnice:');
        }

        $form->addUpload('file', 'Importní soubor (Excel, CSV):')
            ->setRequired('Prosím, vyberte soubor k importu.')
            ->addRule(
                Form::MIME_TYPE,
                'Podporované formáty jsou pouze CSV a Excel (XLSX).',
                ['text/csv', 'text/plain', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
            );

        $form->addSubmit('send', 'Importovat');
        $form->onSuccess[] = [$this, 'importFormSucceeded'];
        return $form;
    }

    public function importFormSucceeded(Form $form, \stdClass $values): void
    {
        $presenter = $this->getPresenter();
        /** @var Nette\Http\FileUpload $file */
        $file = $values->file;

        if (!$file->isOk()) {
            $form->addError('Soubor se nepodařilo nahrát.');
            return;
        }

        try {
            $form->getPresenter()->getPayload()->closeModal = false;
            $coordinatesGps = (!empty($values->coordinates_gps)) ? (string)$values->coordinates_gps : null;
            $pondId = isset($values->pond_id) ? (int)$values->pond_id : 0;
            $importResult = $this->processImport($values->file, $pondId, $coordinatesGps);

            $importedRows = is_array($importResult) ? ($importResult['rows'] ?? 0) : $importResult;
            $warnings = is_array($importResult) ? ($importResult['warnings'] ?? []) : [];

            $presenter->flashMessage("Bylo úspěšně naimportováno {$importedRows} řádků.", 'success');

            if (!empty($warnings)) {
                $warningHtml = '<div class="fw-bold mb-1">Následující položky nebyly nalezeny v číselníku a nebyly naimportovány:</div>';
                $warningHtml .= '<ul class="mb-0 ps-3 fs-8">';
                foreach (array_slice($warnings, 0, 15) as $w) {
                    $warningHtml .= '<li>' . htmlspecialchars($w, ENT_QUOTES, 'UTF-8') . '</li>';
                }
                if (count($warnings) > 15) {
                    $warningHtml .= '<li>... a dalších ' . (count($warnings) - 15) . ' neplatných položek.</li>';
                }
                $warningHtml .= '</ul>';

                $presenter->flashMessage(Nette\Utils\Html::el()->setHtml($warningHtml), 'warning');
            }

            // Po úspěšném importu chceme zavřít modální okno
            $form->getPresenter()->getPayload()->closeModal = true;
            $form->setValues([], true); // Vyčistíme formulář

        } catch (\Exception $e) {
            $presenter->flashMessage('Při importu došlo k chybě: ' . $e->getMessage(), 'danger');
        }

        if ($presenter->isAjax()) {
            $this->redrawControl('importFormContent');
            $presenter->redrawControl('flashes');
            $presenter->redrawControl('list'); // Překreslíme seznam dat
        } else {
            $presenter->redirect('this');
        }
    }

    private function processImport(Nette\Http\FileUpload $file, int $pondId, ?string $coordinatesGps): int|array
    {
        if ($this->module === 'Measurement') {
            return $this->processMeasurementImport($file, $pondId, $coordinatesGps);
        } elseif ($this->module === 'Balance') {
            return $this->processBalanceImport($file, $pondId);
        } elseif ($this->module === 'BalanceConstant') {
            return $this->processBalanceConstantImport($file);
        }

        throw new \Exception('Import pro tento modul není podporován.');
    }

    private function processMeasurementImport(Nette\Http\FileUpload $file, int $pondId, ?string $coordinatesGps): int
    {
        $spreadsheet = IOFactory::load($file->getTemporaryFile());
        $worksheet = $spreadsheet->getActiveSheet();
        $data = $worksheet->toArray();
        
        if (count($data) < 2) {
            throw new \Exception('Importní soubor musí obsahovat hlavičku a alespoň jeden řádek dat.');
        }

        // Načteme hlavičku a zbytek dat
        $headerRow = array_shift($data);
        
        // Načteme všechny dostupné měrné jednotky z číselníku
        $availableUnits = $this->dbRepository->getMeasurementUnitsForImport();

        // Vytvoříme mapu mezi indexem sloupce v Excelu a ID jednotky v DB
        $columnIndexToUnitIdMap = [];
        foreach ($headerRow as $columnIndex => $columnName) {
            // První sloupec (index 0) je čas, ten přeskočíme
            if ($columnIndex === 0) {
                continue;
            }
            if (isset($availableUnits[$columnName])) {
                $columnIndexToUnitIdMap[$columnIndex] = $availableUnits[$columnName];
            }
        }

        if (empty($columnIndexToUnitIdMap)) {
            throw new \Exception('V importovaném souboru se nepodařilo najít žádné platné sloupce, které by odpovídaly měrným jednotkám v systému.');
        }

        $importedRows = 0;

        $this->dbRepository->transaction(function() use ($data, $pondId, $coordinatesGps, $columnIndexToUnitIdMap, &$importedRows) {
            foreach ($data as $rowIndex => $row) {
                // Přeskočení prázdných řádků
                if (empty(array_filter($row))) {
                    continue;
                }

                $measurementTimeValue = $row[0] ?? null;
                if (!$measurementTimeValue) {
                    continue; // Přeskočit řádky bez času
                }

                $dt = null;
                $measurementTimeValue = trim((string)$measurementTimeValue);

                // Nahradíme vícenásobné mezery jednou mezerou, abychom ošetřili chyby formátování z Excelu.
                $measurementTimeValue = preg_replace('/\s+/', ' ', $measurementTimeValue);

                // Zpracování data a času
                if (is_numeric($measurementTimeValue)) {
                    try {
                        // Pro číselné hodnoty z Excelu rovnou vytvoříme DateTime objekt
                        $dt = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float)$measurementTimeValue);
                    } catch (\Exception $e) {
                        // Chybu ignorujeme a pokračujeme v parsování textových formátů
                    }
                }

                if (!$dt) {
                    // Pro textové hodnoty zkoušíme různé formáty.
                    // Důležité: Nevytváříme DateTime objekt, ale rovnou formátujeme na string pro DB.
                    $formatsToTry = ['d.m.Y H:i:s', 'd.m.Y H:i', 'j/n/Y H:i', 'd/m/y H:i', 'd/m/Y H:i:s'];
                    foreach ($formatsToTry as $format) {
                        $parsedDate = \DateTime::createFromFormat($format, $measurementTimeValue);
                        if ($parsedDate !== false) {
                            $dt = $parsedDate;
                            break;
                        }
                    }
                }

                if (!$dt) {
                    continue;
                }

                // Převedeme DateTime objekt na řetězec ve formátu Y-m-d H:i:s.
                // Tím zajistíme, že do databáze půjde přesná textová hodnota bez dalších konverzí časových zón.
                $measurementTimeString = $dt->format('Y-m-d H:i:s');

                $this->processMeasurementRow($pondId, $measurementTimeString, $row, $columnIndexToUnitIdMap, $coordinatesGps);
                $importedRows++;
            }
        });

        return $importedRows;
    }

    private function processMeasurementRow(int $pondId, string $measurementTime, array $row, array $columnIndexToUnitIdMap, ?string $coordinatesGps): void
    {
        foreach ($columnIndexToUnitIdMap as $columnIndex => $unitId) {
            $value = $row[$columnIndex] ?? null;

            // Čištění čísel: odstranění mezer (včetně NBSP /u) a převod čárky na tečku
            $value = preg_replace('/[\s\x{00A0}]+/u', '', (string)$value);
            $value = str_replace(',', '.', (string)$value);

            // Přeskočíme pouze pokud hodnota je null, prázdný řetězec nebo přesně 0
            if ($value === null || $value === '' || (float)$value === 0.0) {
                continue;
            }

            // Převod na float
            $value = (float)$value;

            $dataToInsert = [
                'pond_id' => $pondId,
				'unit_id' => $unitId,
                'value' => (float)$value,
                'measurement_time' => $measurementTime,
            ];

            if ($coordinatesGps !== null) {
                $dataToInsert['coordinates_gps'] = $coordinatesGps;
            }

            $this->dbRepository->insertMeasurement($dataToInsert);
        }
    }

    private function processBalanceImport(Nette\Http\FileUpload $file, int $pondId): array
    {
        $spreadsheet = IOFactory::load($file->getTemporaryFile());
        $worksheet = $spreadsheet->getActiveSheet();
        $data = $worksheet->toArray();

        if (count($data) < 2) {
            throw new \Exception('Importní soubor musí obsahovat hlavičku a alespoň jeden řádek dat.');
        }

        $headerRow = array_shift($data);

        // Načteme všechny položky bilance i s názvy skupin
        $items = $this->dbRepository->findBalanceItemsWithGroups();
        
        $itemMap = [];
        foreach ($items as $row) {
            // Mapování podle čistého názvu položky
            $itemMap[$row->name] = ['item_id' => $row->item_id, 'group_id' => $row->group_id, 'data_type' => $row->data_type ?? null];
            // Mapování podle "Skupina > Položka" (pro jednoznačnost a ošetření pomlček v názvech skupin)
            $fullName = $row->group_name . ' > ' . $row->name;
            $itemMap[$fullName] = ['item_id' => $row->item_id, 'group_id' => $row->group_id, 'data_type' => $row->data_type ?? null];
        }

        $colMap = [];
        foreach ($headerRow as $index => $colName) {
            if ($index === 0) continue; // První sloupec je Rok
            if (isset($itemMap[$colName])) {
                $colMap[$index] = array_merge($itemMap[$colName], ['header_name' => $colName]);
            }
        }

        if (empty($colMap)) {
             throw new \Exception('Nebyly nalezeny žádné sloupce odpovídající položkám bilance.');
        }

        // Načteme a zaindexujeme možnosti pro všechny select položky v importu pro párování na ID
        $selectOptionsByItem = [];
        foreach ($colMap as $info) {
            if (($info['data_type'] ?? '') === 'select' && !isset($selectOptionsByItem[$info['item_id']])) {
                $pairs = $this->dbRepository->findCatalogPairs((int)$info['item_id']);
                $optMap = [];
                $subscripts = ['₀'=>'0','₁'=>'1','₂'=>'2','₃'=>'3','₄'=>'4','₅'=>'5','₆'=>'6','₇'=>'7','₈'=>'8','₉'=>'9','ₖ'=>'k','ᵣ'=>'r'];
                foreach ($pairs as $optId => $optName) {
                    $optMap[(string)$optId] = (int)$optId;
                    $optMap[trim((string)$optName)] = (int)$optId;
                    $norm = mb_strtolower(trim((string)$optName));
                    $optMap[$norm] = (int)$optId;
                    $normSub = strtr($norm, $subscripts);
                    $optMap[$normSub] = (int)$optId;
                }
                $selectOptionsByItem[$info['item_id']] = $optMap;
            }
        }

        return $this->dbRepository->transaction(function() use ($data, $pondId, $colMap, $selectOptionsByItem) {
            // 1. Zjistíme roky v importu a smažeme pro ně stará data (prevence duplicit)
            $yearsToClean = [];
            foreach ($data as $row) {
                if (!empty($row[0]) && is_numeric($row[0])) {
                    $yearsToClean[(int)$row[0]] = true;
                }
            }

            if (!empty($yearsToClean)) {
                $this->dbRepository->deleteBalanceData($pondId, array_keys($yearsToClean));
            }

            // 2. Importujeme data
            $rowIndexCounters = []; // year => [group_id => count]
            $importedRows = 0;
            $warnings = [];
            $subscripts = ['₀'=>'0','₁'=>'1','₂'=>'2','₃'=>'3','₄'=>'4','₅'=>'5','₆'=>'6','₇'=>'7','₈'=>'8','₉'=>'9','ₖ'=>'k','ᵣ'=>'r'];

            foreach ($data as $rowIndex => $row) {
                if (empty($row[0])) continue;
                $year = (int)$row[0];
                $fileLineNum = $rowIndex + 2; // +1 hlavička, +1 1-based index

                // Seskupíme hodnoty v tomto řádku podle skupin
                $rowGroups = []; // [groupId => [itemId => ['info' => $info, 'val' => $val]]]
                foreach ($colMap as $colIndex => $info) {
                    $val = $row[$colIndex] ?? null;
                    if ($val === null || $val === '') continue;

                    $groupId = $info['group_id'];
                    $rowGroups[$groupId][$info['item_id']] = [
                        'info' => $info,
                        'val' => $val,
                    ];
                }

                $touchedGroups = [];

                foreach ($rowGroups as $groupId => $groupItems) {
                    // Validace: Pokud skupina obsahuje select (např. Druh), musíme ověřit, zda hodnota existuje v číselníku
                    $hasInvalidSelect = false;
                    $preparedGroupInserts = [];

                    foreach ($groupItems as $itemId => $itemData) {
                        $info = $itemData['info'];
                        $val = $itemData['val'];

                        if (($info['data_type'] ?? '') === 'select') {
                            $strVal = trim((string)$val);
                            $normVal = mb_strtolower($strVal);
                            $normValSub = strtr($normVal, $subscripts);

                            $itemOpts = $selectOptionsByItem[$info['item_id']] ?? [];
                            $matchedId = null;

                            if (isset($itemOpts[$strVal])) {
                                $matchedId = $itemOpts[$strVal];
                            } elseif (isset($itemOpts[$normVal])) {
                                $matchedId = $itemOpts[$normVal];
                            } elseif (isset($itemOpts[$normValSub])) {
                                $matchedId = $itemOpts[$normValSub];
                            }

                            if ($matchedId !== null) {
                                $preparedGroupInserts[] = [
                                    'item_id' => $info['item_id'],
                                    'value' => (string)$matchedId,
                                ];
                            } else {
                                // Neexistuje v číselníku -> neimportovat a zaznamenat varování
                                $hasInvalidSelect = true;
                                $warnings[] = "Řádek {$fileLineNum}: Ve sloupci '{$info['header_name']}' byla nalezena hodnota '{$strVal}', která neexistuje v číselníku (řádek této skupiny byl přeskočen).";
                                break;
                            }
                        } else {
                            // Agresivní čištění hodnoty pro čísla a texty
                            $tmpVal = preg_replace('/[\s\x{00A0}]+/u', '', (string)$val);
                            $tmpVal = str_replace(',', '.', $tmpVal);

                            if (is_numeric($tmpVal)) {
                                $cleanVal = $tmpVal;
                            } else {
                                $cleanVal = trim((string)$val);
                            }

                            $preparedGroupInserts[] = [
                                'item_id' => $info['item_id'],
                                'value' => $cleanVal,
                            ];
                        }
                    }

                    // Pokud je výběr z číselníku neplatný, celou tuto skupinu na tomto řádku neimportujeme
                    if ($hasInvalidSelect || empty($preparedGroupInserts)) {
                        continue;
                    }

                    // Získáme aktuální index řádku pro tuto skupinu v daném roce
                    $idx = $rowIndexCounters[$year][$groupId] ?? 0;

                    foreach ($preparedGroupInserts as $insertData) {
                        $this->dbRepository->insertBalanceData([
                            'pond_id' => $pondId,
                            'year' => $year,
                            'balance_group_id' => $groupId,
                            'balance_item_id' => $insertData['item_id'],
                            'row_index' => $idx,
                            'value' => $insertData['value'],
                            'created_at' => new \DateTime(),
                        ]);
                    }

                    $touchedGroups[$groupId] = true;
                }

                // Inkrementujeme index řádku pro všechny skupiny, které měly v tomto řádku úspěšně naimportovaná data
                foreach ($touchedGroups as $gid => $_) {
                    $rowIndexCounters[$year][$gid] = ($rowIndexCounters[$year][$gid] ?? 0) + 1;
                }
                if (!empty($touchedGroups)) {
                    $importedRows++;
                }
            }

            // 3. Spustíme přepočet pro všechny dotčené roky
            foreach (array_keys($yearsToClean) as $year) {
                $this->dbRepository->recalculatePondBalance($pondId, $year);
            }

            return [
                'rows' => $importedRows,
                'warnings' => $warnings,
            ];
        });
    }

    private function processBalanceConstantImport(Nette\Http\FileUpload $file): int
    {
        $spreadsheet = IOFactory::load($file->getTemporaryFile());
        $worksheet = $spreadsheet->getActiveSheet();
        $data = $worksheet->toArray();

        if (count($data) < 2) {
            throw new \Exception('Importní soubor musí obsahovat hlavičku a alespoň jeden řádek dat.');
        }

        $headerRow = array_shift($data);

        // Nalezneme konstanty (ext = 2) a jejich skupiny/selecty
        $constants = $this->dbRepository->findBalanceConstants();
        $constantMap = [];
        foreach ($constants as $const) {
            // Mapujeme podle "Skupina > Konstanta" (např. "Přikrmování > Pcelk [g/kg]")
            $fullName = $const->group_name . ' > ' . $const->name;
            $constantMap[$fullName] = $const;
            $constantMap[$const->name] = $const; // fallback
        }

        // Najdeme sloupce odpovídající našim konstantám
        $colMap = [];
        foreach ($headerRow as $index => $colName) {
            if (isset($constantMap[$colName])) {
                $colMap[$index] = $constantMap[$colName];
            }
        }

        if (empty($colMap)) {
            throw new \Exception('Nebyly nalezeny žádné sloupce odpovídající bilančním konstantám.');
        }

        return $this->dbRepository->transaction(function() use ($data, $colMap) {
            $importedRows = 0;

            foreach ($data as $row) {
                foreach ($colMap as $colIndex => $const) {
                    // Každá konstanta má název option v sousedním sloupci vlevo (colIndex - 1)
                    $optionColIndex = $colIndex - 1;
                    if ($optionColIndex < 0 || empty($row[$optionColIndex])) {
                         continue;
                    }

                    $optionName = trim((string)$row[$optionColIndex]);

                    // Zkusíme nejprve najít přesně v daném select-boxu v rámci skupiny
                    $selectItem = $this->dbRepository->findSelectItemInGroup((int)$const->group_id);
                    if ($selectItem) {
                        $option = $this->dbRepository->findCatalogValueByNameAndParent($optionName, (int)$selectItem->id);
                    } else {
                        $option = $this->dbRepository->findCatalogValueByName($optionName);
                    }

                    if (!$option) {
                        continue; // Přeskočit pokud se nepodařilo najít option v DB
                    }

                    $optionId = (int)$option->id;
                    $val = $row[$colIndex] ?? null;
                    if ($val === null || $val === '') continue;

                    // Vyčištění hodnoty
                    $tmpVal = preg_replace('/[\s\x{00A0}]+/u', '', (string)$val);
                    $tmpVal = str_replace(',', '.', $tmpVal);
                    $cleanVal = is_numeric($tmpVal) ? $tmpVal : trim((string)$val);

                    $this->dbRepository->saveBalanceConstant(
                        (int)$const->id,
                        (int)$const->group_id,
                        $optionId,
                        $cleanVal
                    );
                }
                $importedRows++;
            }

            return $importedRows;
        });
    }

    public function handleDownloadTemplate(string $format = 'xlsx'): void
    {
        try {
            $templateData = $this->getTemplateData($this->module);
            $ext = ($format === 'csv') ? 'csv' : 'xlsx';
            $filename = $templateData['filename'] . '.' . $ext;

            if ($format === 'csv') {
                $this->exportCsvResponse($templateData['headers'], $templateData['rows'], $filename);
            } else {
                $this->exportXlsxResponse(
                    $templateData['headers'],
                    $templateData['rows'],
                    $templateData['sheetTitle'] ?? 'Šablona',
                    $filename,
                    $templateData['dropdowns'] ?? []
                );
            }
        } catch (Nette\Application\AbortException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->getPresenter()->flashMessage('Chyba při stahování šablony: ' . $e->getMessage(), 'danger');
            $this->getPresenter()->redirect('this');
        }
    }

    private function getTemplateData(string $module): array
    {
        if ($module === 'Balance') {
            // Načteme všechny položky pro bilanci (vynecháme konstanty ext=2 i dopočítávané položky ext=1)
            $items = $this->dbRepository->getConnection()->fetchAll("
                SELECT i.id, i.name, i.data_type, i.ext, g.id as group_id, g.name as group_name
                FROM ubli_catalogs i
                JOIN ubli_catalogs g ON i.parent_id = g.id
                WHERE i.catalog_type = 'balance_item' 
                  AND g.catalog_type = 'balance_group' 
                  AND (i.ext IS NULL OR i.ext = 0)
                  AND i.deleted_at IS NULL 
                  AND g.deleted_at IS NULL
                ORDER BY g.id ASC, i.id ASC
            ");

            $headers = ['Rok'];
            $sampleRow1 = [(int)date('Y') - 1];
            $sampleRow2 = [(int)date('Y') - 1];
            $sampleRow3 = [(int)date('Y')];
            $dropdowns = [];

            foreach ($items as $item) {
                $headerTitle = $item->group_name . ' > ' . $item->name;
                $headers[] = $headerTitle;
                $colIdx = count($headers);

                // Příprava vzorových hodnot pro ukázku
                if ($item->data_type === 'select') {
                    $options = $this->dbRepository->findCatalogPairs((int)$item->id);
                    $optValues = array_values($options);
                    if (!empty($optValues)) {
                        $dropdowns[$colIdx] = [
                            'header' => $headerTitle,
                            'options' => $optValues,
                        ];
                    }
                    $sampleRow1[] = $optValues[0] ?? 'Druh 1';
                    $sampleRow2[] = $optValues[1] ?? ($optValues[0] ?? 'Druh 2');
                    $sampleRow3[] = $optValues[0] ?? 'Druh 1';
                } elseif ($item->data_type === 'bool') {
                    $sampleRow1[] = 1;
                    $sampleRow2[] = 0;
                    $sampleRow3[] = 1;
                } elseif ($item->data_type === 'text') {
                    $sampleRow1[] = 'Poznámka 1';
                    $sampleRow2[] = '';
                    $sampleRow3[] = 'Poznámka 2';
                } else {
                    // Čísla
                    $lowerName = mb_strtolower($item->name);
                    if (str_contains($lowerName, 'počet')) {
                        $sampleRow1[] = 1000;
                        $sampleRow2[] = 500;
                        $sampleRow3[] = 1200;
                    } elseif (str_contains($lowerName, 'dny')) {
                        $sampleRow1[] = 30;
                        $sampleRow2[] = 15;
                        $sampleRow3[] = 45;
                    } else {
                        $sampleRow1[] = 500;
                        $sampleRow2[] = 250;
                        $sampleRow3[] = 600;
                    }
                }
            }

            return [
                'filename' => 'sablona_import_rybnikar_' . date('Ymd'),
                'sheetTitle' => 'Rybníkář',
                'headers' => $headers,
                'rows' => [$sampleRow1, $sampleRow2, $sampleRow3],
                'dropdowns' => $dropdowns,
            ];
        } elseif ($module === 'Measurement') {
            $availableUnits = $this->dbRepository->getMeasurementUnitsForImport();
            $headers = array_merge(['Čas'], array_keys($availableUnits));

            $sampleRow1 = [date('d.m.Y 08:00:00')];
            $sampleRow2 = [date('d.m.Y 14:00:00')];

            $i = 1;
            foreach ($availableUnits as $unitName => $unitId) {
                $sampleRow1[] = round(15.0 + ($i * 1.5), 2);
                $sampleRow2[] = round(17.0 + ($i * 1.8), 2);
                $i++;
            }

            return [
                'filename' => 'sablona_import_monitoring_' . date('Ymd'),
                'sheetTitle' => 'Monitoring',
                'headers' => $headers,
                'rows' => [$sampleRow1, $sampleRow2],
            ];
        } elseif ($module === 'BalanceConstant') {
            $constants = $this->dbRepository->findBalanceConstants();
            $headers = [];
            $sampleRow1 = [];
            $sampleRow2 = [];

            foreach ($constants as $const) {
                $selectItem = $this->dbRepository->findSelectItemInGroup((int)$const->group_id);
                $options = $selectItem ? $this->dbRepository->findCatalogPairs((int)$selectItem->id) : [];
                $optValues = array_values($options);

                $headers[] = 'Druh (' . $const->group_name . ')';
                $headers[] = $const->group_name . ' > ' . $const->name;

                $sampleRow1[] = $optValues[0] ?? 'Položka 1';
                $sampleRow1[] = 4.5;

                $sampleRow2[] = $optValues[1] ?? ($optValues[0] ?? 'Položka 2');
                $sampleRow2[] = 3.8;
            }

            return [
                'filename' => 'sablona_import_konstanty_' . date('Ymd'),
                'sheetTitle' => 'Konstanty',
                'headers' => $headers,
                'rows' => [$sampleRow1, $sampleRow2],
            ];
        }

        throw new \Exception('Není k dispozici šablona pro tento modul.');
    }

    private function exportCsvResponse(array $headers, array $rows, string $filename): void
    {
        $output = fopen('php://temp', 'r+');
        // Vložíme UTF-8 BOM pro správné otevření v Excelu bez potíží s diakritikou
        fputs($output, "\xEF\xBB\xBF");

        // Zapíšeme hlavičku se středníkem jako oddělovačem
        fputcsv($output, $headers, ';');

        foreach ($rows as $row) {
            fputcsv($output, $row, ';');
        }

        rewind($output);
        $csvContent = stream_get_contents($output);
        fclose($output);

        $presenter = $this->getPresenter();
        $presenter->sendResponse(new \Nette\Application\Responses\CallbackResponse(function (\Nette\Http\IRequest $httpRequest, \Nette\Http\IResponse $httpResponse) use ($filename, $csvContent) {
            $httpResponse->setHeader('Content-Type', 'text/csv; charset=utf-8');
            $httpResponse->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"; filename*=utf-8\'\'' . rawurlencode($filename));
            echo $csvContent;
        }));
    }

    private function exportXlsxResponse(array $headers, array $rows, string $sheetTitle, string $filename, array $dropdowns = []): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(mb_substr($sheetTitle, 0, 31));

        // Hlavičky
        $colIndex = 1;
        foreach ($headers as $header) {
            $colLetter = Coordinate::stringFromColumnIndex($colIndex);
            $sheet->setCellValue($colLetter . '1', $header);
            $colIndex++;
        }

        $lastColLetter = Coordinate::stringFromColumnIndex(count($headers));

        // Styl hlavičky
        $headerRange = 'A1:' . $lastColLetter . '1';
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle($headerRange)->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FF2D6A4F'); // Tmavě zelená barva tématu
        $sheet->getStyle($headerRange)->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Řádky dat
        $rowIndex = 2;
        foreach ($rows as $row) {
            $colIndex = 1;
            foreach ($row as $val) {
                $colLetter = Coordinate::stringFromColumnIndex($colIndex);
                $sheet->setCellValue($colLetter . $rowIndex, $val);
                $colIndex++;
            }
            $rowIndex++;
        }

        // Skrytý list s číselníky a rozbalovací seznamy (DataValidation) pro sloupce typu select
        if (!empty($dropdowns)) {
            $catalogSheet = $spreadsheet->createSheet();
            $catalogSheet->setTitle('Číselníky');
            $catalogSheet->setSheetState(Worksheet::SHEETSTATE_HIDDEN);

            $catColIdx = 1;
            foreach ($dropdowns as $targetColIdx => $dropdownInfo) {
                $options = $dropdownInfo['options'] ?? [];
                if (empty($options)) {
                    continue;
                }

                $catColLetter = Coordinate::stringFromColumnIndex($catColIdx);
                $catalogSheet->setCellValue($catColLetter . '1', $dropdownInfo['header'] ?? '');

                $catRow = 2;
                foreach ($options as $optVal) {
                    $catalogSheet->setCellValue($catColLetter . $catRow, $optVal);
                    $catRow++;
                }
                $lastCatRow = $catRow - 1;

                $targetColLetter = Coordinate::stringFromColumnIndex((int)$targetColIdx);
                $validation = $sheet->getCell($targetColLetter . '2')->getDataValidation();
                $validation->setType(DataValidation::TYPE_LIST);
                $validation->setErrorStyle(DataValidation::STYLE_INFORMATION);
                $validation->setAllowBlank(true);
                $validation->setShowInputMessage(true);
                $validation->setShowErrorMessage(true);
                $validation->setShowDropDown(true);
                $validation->setErrorTitle('Neplatná hodnota');
                $validation->setError('Vyberte hodnotu z číselníku.');
                $validation->setFormula1("'Číselníky'!\${$catColLetter}\$2:\${$catColLetter}\${$lastCatRow}");
                $validation->setSqref("{$targetColLetter}2:{$targetColLetter}500");

                $catColIdx++;
            }

            $spreadsheet->setActiveSheetIndex(0);
        }

        // Automatická šířka sloupců
        for ($i = 1; $i <= count($headers); $i++) {
            $colLetter = Coordinate::stringFromColumnIndex($i);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $tempFile = tempnam(sys_get_temp_dir(), 'import_template');
        if ($tempFile === false) {
            $this->getPresenter()->error('Nepodařilo se vytvořit dočasný soubor.', IResponse::S500_INTERNAL_SERVER_ERROR);
        }
        $writer->save($tempFile);

        $presenter = $this->getPresenter();
        $presenter->sendResponse(new \Nette\Application\Responses\CallbackResponse(function (\Nette\Http\IRequest $httpRequest, \Nette\Http\IResponse $httpResponse) use ($tempFile, $filename) {
            $httpResponse->setHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            $httpResponse->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"; filename*=utf-8\'\'' . rawurlencode($filename));
            readfile($tempFile);
            @unlink($tempFile);
        }));
    }
}
