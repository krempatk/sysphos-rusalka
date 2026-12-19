<?php

declare(strict_types=1);

namespace App\Presentation\Components\DocumentControl;

use Nette;
use Nette\Application\UI\Control;
use Nette\Application\UI\Form;
use Dibi;
use App\Model\DbRepository;
use Nette\Application\Responses\FileResponse; // Ponecháno pro kompatibilitu, ale již se nepoužívá pro download
use Nette\Http\IResponse;
use Nette\Application\Responses\TextResponse; // Nově pro odesílání obsahu z DB

class DocumentControl extends Control
{
    #[Nette\Application\Attributes\Persistent]
    private int $parentId;

    #[Nette\Application\Attributes\Persistent]
    private string $module;

    private bool $isViewMode = true;

    public function __construct(
        private DbRepository $dbRepository,
        private string $documentStoragePath
    ) {
    }

    /**
     * Nastaví kontext modulu a jeho ID. Volá se z presenteru před prvním vykreslením.
     * Díky #[Persistent] se hodnota zachová pro další AJAXové požadavky.
     */
    public function setModuleContext(string $module, int $parentId): void
    {
        $this->module = $module;
        $this->parentId = $parentId;
    }

    /**
     * Nastaví režim zobrazení (pouze pro čtení).
     */
    public function setViewMode(bool $isViewMode): void
    {
        $this->isViewMode = $isViewMode;
    }

    public function render(): void
    {
        // Načteme typy dokumentů zde v komponentě a předáme je do šablony
        $docTypes = $this->dbRepository->getDocumentTypes();
        $this->template->docTypesJson = \Nette\Utils\Json::encode($docTypes);
        $this->template->isViewMode = $this->isViewMode;

        // Upravíme dotaz tak, aby načítal i název typu dokumentu.
        $this->template->documents = $this->dbRepository->findDocumentsByContext($this->module ?? '', $this->parentId ?? 0);

        $this->template->setFile(__DIR__ . '/DocumentsControl.latte');
        $this->template->render();
    }

    /**
     * Handle pro AJAXové nahrání souboru z Dropzone.js
     */
    public function handleUpload(): void
    {
        $presenter = $this->getPresenter();
        $request = $presenter->getHttpRequest();
        $file = $request->getFile('file');
        $name = $request->getPost('name');
        $typeId = $request->getPost('typeId');        
        // Přečteme isViewMode z POST dat a převedeme na boolean.
        // Porovnání s 'false' je bezpečnější.
        $isViewMode = $request->getPost('isViewMode', 'true') !== 'false';

        // Použijeme persistentní parametry, které jsou vždy spolehlivě nastaveny.
        $parentId = $this->parentId;
        $module = $this->module;

        $this->setViewMode($isViewMode);

        if (!$file || !$file->isOk() || !isset($parentId) || $parentId === 0 || empty($module)) {
            // Po odeslání JSON odpovědi musíme ukončit běh, aby se Nette nepokoušelo odeslat další data.
            $presenter->getHttpResponse()->setCode(IResponse::S400_BAD_REQUEST);
            $presenter->sendJson([
                ['status' => 'error', 'message' => 'Chybná data, chybějící soubor nebo neplatný kontext. (parentId: ' . ($parentId ?? 'null') . ', module: ' . ($module ?? 'null') . ')']
            ]);
        }

        // --- NOVÁ LOGIKA UKLÁDÁNÍ ---
        // 1. Sestavíme cílový adresář podle modulu a ID rodiče.
        $targetDir = $this->documentStoragePath . '/' . $module . '/' . $parentId;
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0777, true);
        }

        // 2. Zajistíme unikátní název souboru v cílovém adresáři.
        $finalFilename = $file->getSanitizedName();
        $targetPath = $targetDir . '/' . $finalFilename;
        $counter = 1;
        // Pokud soubor již existuje, přidáme k názvu číselný sufix (např. soubor(1).pdf).
        while (file_exists($targetPath)) {
            $filenameWithoutExt = pathinfo($file->getSanitizedName(), PATHINFO_FILENAME);
            $extension = pathinfo($file->getSanitizedName(), PATHINFO_EXTENSION);
            $finalFilename = $filenameWithoutExt . '(' . $counter++ . ').' . $extension;
            $targetPath = $targetDir . '/' . $finalFilename;
        }

        $file->move($targetPath);

        // 3. Sestavíme relativní cestu pro uložení do databáze.
        $relativePath = $module . '/' . $parentId . '/' . $finalFilename;

        try {
            $dataToInsert = [
                'module' => $module,
                'parent_id' => $parentId,
                'document_type_id' => $typeId ?: null,
                'name' => $name ?: pathinfo($file->getSanitizedName(), PATHINFO_FILENAME), // Použijeme jen název bez přípony
                'file_path' => $relativePath, // Uložíme pouze relativní cestu
                'original_filename' => $file->getName(), 'mime_type' => $file->getContentType(), 'file_size' => $file->getSize(),
            ];

            // 1. Vložíme data do databáze.
            $newDocumentId = $this->dbRepository->insertDocument($dataToInsert);
        } catch (\Dibi\Exception $e) {
            $presenter->getHttpResponse()->setCode(IResponse::S500_INTERNAL_SERVER_ERROR);
            $presenter->sendJson(['status' => 'error', 'message' => 'Chyba při ukládání do databáze: ' . $e->getMessage()]);
        } catch (\Throwable $e) { // Zachytíme i jiné neočekávané chyby
            $presenter->getHttpResponse()->setCode(IResponse::S500_INTERNAL_SERVER_ERROR);
            $presenter->sendJson(['status' => 'error', 'message' => 'Neočekávaná chyba serveru: ' . $e->getMessage()]);
        }

        // Po úspěšném uložení jednoho souboru vždy překreslíme seznam a pošleme JSON odpověď.
        if ($this->getPresenter()->isAjax()) {
            $this->redrawControl('documentList');
        }
    }

    /**
     * Handle pro bezpečné stažení nebo náhled souboru s původním názvem.
     */
    public function handleDownload(int $documentId, bool $inline = false): void
    {
        // Načteme záznam včetně cesty k souboru
        $document = $this->dbRepository->findDocumentById($documentId);

        if (!$document) {
            $this->getPresenter()->error('Dokument nebyl nalezen.', IResponse::S404_NOT_FOUND);
        }

        // === Bezpečnostní kontrola ===
        // Ověříme, zda má uživatel právo přistupovat k rodičovskému záznamu.
        $resourceWithId = ['resource' => ucfirst($document->module), 'id' => $document->parent_id];
        if (!$this->getPresenter()->getUser()->isAllowed($resourceWithId, 'show')) {
            $this->getPresenter()->error('Nemáte oprávnění ke stažení tohoto dokumentu.', \Nette\Http\IResponse::S403_FORBIDDEN);
        }

        // Sestavíme absolutní cestu spojením základní cesty z konfigurace a relativní cesty z DB.
        $fullPath = $this->documentStoragePath . '/' . $document->file_path;

        if (!is_file($fullPath)) {
            $this->getPresenter()->error('Soubor na serveru neexistuje.', \Nette\Http\IResponse::S500_INTERNAL_SERVER_ERROR);
        }

        // Odešleme soubor z disku jako odpověď. Pokud je inline true, otevře se v záložce prohlížeče.
        $response = new FileResponse($fullPath, $document->original_filename, $document->mime_type, forceDownload: !$inline);
        $this->getPresenter()->sendResponse($response);
    }


    /**
     * Handle pro smazání dokumentu
     */
    public function handleDelete(int $documentId, bool $isViewMode): void
    {
        // 1. Nastavíme režim zobrazení podle parametru ze signálu.
        // Tím zajistíme, že se komponenta překreslí ve správném stavu.
        $this->setViewMode($isViewMode);

        // 2. Provedeme smazání
        $document = $this->dbRepository->findDocumentById($documentId);

        if ($document) {
            $resourceWithId = ['resource' => ucfirst($document->module), 'id' => $document->parent_id];
            if (!$this->getPresenter()->getUser()->isAllowed($resourceWithId, 'edit')) { // Pro mazání vyžadujeme právo 'edit' na rodiči
                 $this->getPresenter()->error('Nemáte oprávnění smazat tento dokument.', \Nette\Http\IResponse::S403_FORBIDDEN);
            }

            // Fyzicky smažeme soubor z disku
            $fullPath = $this->documentStoragePath . '/' . $document->file_path;
            if (is_file($fullPath)) {
                @unlink($fullPath); // Potlačíme chybu, pokud soubor neexistuje
            }

            // Smažeme záznam z databáze
            $this->dbRepository->deleteDocument($documentId);
        }

        if ($this->getPresenter()->isAjax()) {
            // Pouze invalidujeme snippet, o znovunačtení dat se postará metoda render(), která se zavolá automaticky.
            $this->redrawControl('documentList');
        } else {
            $this->redirect('this');
        }
    }
}
