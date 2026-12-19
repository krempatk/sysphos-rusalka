<?php

declare(strict_types=1);

namespace App\Presentation\Api;

use Nette;
use Nette\Application\Responses\JsonResponse;
use Nette\Application\UI\Presenter;
use Nette\Http\IResponse;

final class ApiPresenter extends Presenter
{
	private string $uploadDir;
	private string $apiToken;

	public function __construct(
		array $apiConfig,
		private Nette\Http\IRequest $request,
	) {
		// Cesty jsou definovány v neon konfiguraci
		$this->uploadDir = $apiConfig['uploadDir'];
		$this->apiToken = $apiConfig['token'];
		parent::__construct();
	}

	/**
	 * Helper method to send JSON responses.
	 */
	private function sendApiResponseJson(array $data, int $statusCode = IResponse::S200_OK): void
	{
		$this->getHttpResponse()->setCode($statusCode);
		$this->getHttpResponse()->setHeader('Access-Control-Allow-Origin', '*');
		// Použijeme JsonResponse pro správné odeslání a ukončení v Nette
		$this->sendResponse(new JsonResponse($data));
	}

	/**
	 * Spustí se před každou akcí presenteru.
	 * Ověřuje API token.
	 */
	protected function startup(): void
	{
		parent::startup();

		// =========================== LOG ===========================
		$headers = $this->getHttpRequest()->getHeaders();
		$body = $this->getHttpRequest()->getRawBody();
		$logFile = $this->uploadDir.'/'.date('Y-m-d H:i:s').'_api-debug.txt'; // uprav cestu podle struktury projektu
		$logEntry = sprintf(
			"--- %s ---\nHEADERS:\n%s\n\nBODY:\n%s\n\n\n",
			(date('Y-m-d H:i:s')),
			var_export($headers, true),
			$body
		);
		file_put_contents($logFile, $logEntry, FILE_APPEND);
		// =========================== LOG ===========================

		
		$authHeader = $this->getHttpRequest()->getHeader('Authorization');

		if (!$authHeader || !str_starts_with($authHeader, 'Basic ')) {
			$this->sendApiResponseJson([
				'status' => 'error',
				'message' => 'Invalid or missing Authorization header.'
			], IResponse::S401_Unauthorized);
		}

		$encoded = substr($authHeader, 6);
		$decoded = base64_decode($encoded);
		if (!$decoded || !str_contains($decoded, ':')) {
			$this->sendApiResponseJson([
				'status' => 'error',
				'message' => 'Invalid Authorization header format.'
			], IResponse::S401_Unauthorized);
		}

		[$username, $password] = explode(':', $decoded, 2);

		if ($username != 'urbido' || $password != $this->apiToken) {
			$this->sendApiResponseJson([
				'status' => 'error',
				'message' => 'Invalid credentials.'
			], IResponse::S401_Unauthorized);
		}
	}


	/**
	 * Akce pro import měření z CSV.
	 * Očekává data v těle POST požadavku.
	 */
	public function actionImport($debug = 0): void // Přidán parametr $debug
	{
		$csvData = $this->request->getRawBody();

		if (empty($csvData)) {
			$this->sendApiResponseJson(['status' => 'error', 'message' => 'No data received.']); // terminate() je již v sendApiResponseJson
			return;
		}

		$targetDir = $this->uploadDir; // Výchozí adresář pro ukládání
		$messageSuffix = '';

		if ((int) $debug === 1) { // Pokud je debug režim aktivní
			$messageSuffix = ' (debug mode)';
		}

		// Zajistíme, že cílový adresář existuje
		if (!is_dir($targetDir)) {
			mkdir($targetDir, 0775, true);
		}

		$filename = date('YmdHis') . '_' . uniqid() . '.csv';
		$filePath = $targetDir . '/' . $filename;

		if (file_put_contents($filePath, $csvData) === false) {
			throw new \Exception('Failed to save CSV data.');
		}

		$this->sendApiResponseJson(['status' => 'success', 'message' => 'CSV data saved successfully' . $messageSuffix, 'file' => $filename, 'path' => $filePath]);
		return;
	}
}