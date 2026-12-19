<?php

declare(strict_types=1);

namespace App\Presentation\Traits;

use Nette;
use Nette\Application\UI\Presenter;
use Nette\Http\IResponse;
use Nette\Utils\Json;
use Nette\Utils\JsonException;

/**
 * Trait ApiProxyTrait
 *
 * Provides methods for authenticating with an external API and proxying requests to it.
 * This helps in avoiding "Mixed Content" errors and centralizes API interaction logic.
 *
 * Requires the consuming class to extend Nette\Application\UI\Presenter
 * and define the following protected properties:
 * - protected string $apiLoginEmail;
 * - protected string $apiPassword;
 * - protected string $apiBaseUrl;
 * @property-read string $apiLoginEmail
 * @property-read string $apiPassword
 * @property-read string $apiBaseUrl
 */
trait ApiProxyTrait
{
    /**
     * @var Presenter The presenter instance using this trait.
     *                This is a workaround to access Presenter methods like getUser() and getSession().
     *                In a real-world scenario, these dependencies would ideally be injected
     *                into a dedicated service, and the trait would then use that service.
     */
    private Presenter $traitPresenter;
    private Nette\Caching\Cache $apiCache;
    protected string $apiLoginEmail;
    protected string $apiPassword;
    protected string $apiBaseUrl;

    /**
     * Initializes the trait with the presenter instance.
     * This method should be called in the constructor of the consuming presenter.
     *
     * @param Presenter $presenter The presenter instance.
     * @param Nette\Caching\Storage $cacheStorage The cache storage.
     */
    protected function initializeApiProxyTrait(Presenter $presenter, Nette\Caching\Storage $cacheStorage): void
    {
        $this->traitPresenter = $presenter;
        $this->apiCache = new Nette\Caching\Cache($cacheStorage);
    }


    /**
     * Získá API token pro aktuálně přihlášeného uživatele.
     * Token se pokusí načíst ze session. Pokud tam není nebo je starý,
     * provede login na externí API a uloží si ho do session pro další použití.
     */
    private function getApiTokenForCurrentUser(): ?string // Návratový typ je ?string
    {
        // Pokusíme se načíst access token z cache
        $accessToken = $this->apiCache->load('access_token');
        if ($accessToken) {
            return $accessToken;
        }

        // Pokud access token v cache není, zkusíme ho obnovit pomocí refresh tokenu
        $refreshToken = $this->apiCache->load('refresh_token');
        if ($refreshToken) {
            $newAccessToken = $this->refreshAccessToken($refreshToken);
            if ($newAccessToken) {
                // Pokud se obnovení podařilo, vrátíme nový token
                return $newAccessToken;
            }
            // Pokud obnovení selhalo, nevadí, budeme pokračovat a zkusíme se přihlásit znovu.
			// Logování by zde bylo vhodné pro sledování, že došlo k fallbacku.
			\Tracy\Debugger::log('API Proxy Trait: Refresh token failed, falling back to full login.', \Tracy\ILogger::INFO);
        }

		// Pokud nebyl refresh token nalezen NEBO pokud jeho obnovení selhalo,
		// provedeme kompletní nové přihlášení.
		return $this->loginAndStoreTokens();
    }

	private function loginAndStoreTokens(): ?string // Změna návratového typu na ?string
	{
        try {
            $loginUrl = $this->apiBaseUrl . '/login';
			$ch = curl_init($loginUrl);
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
			curl_setopt($ch, CURLOPT_POST, true);
			curl_setopt($ch, CURLOPT_POSTFIELDS, Json::encode(['email' => $this->apiLoginEmail, 'password' => $this->apiPassword]));
			curl_setopt($ch, CURLOPT_HTTPHEADER, [
				'Content-Type: application/json',
				'Content-Length: ' . strlen(Json::encode(['email' => $this->apiLoginEmail, 'password' => $this->apiPassword]))
			]);

			$response = curl_exec($ch);
			$statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$curlError = curl_error($ch);
			curl_close($ch);

			if ($curlError) {
				throw new \RuntimeException("cURL Error on login: " . $curlError);
			}

            if ($statusCode === 200 && $response) {
                $data = Json::decode($response, Json::FORCE_ARRAY);
                $accessToken = $data['access_token'] ?? null;
				$refreshToken = $data['refresh_token'] ?? null;

				if (!$accessToken || !$refreshToken) {
					\Tracy\Debugger::log("API Login: access_token or refresh_token is missing in response.", \Tracy\ILogger::ERROR);
					return null;
				}

                // Uložíme access token do cache s expirací 25 minut
                $this->apiCache->save('access_token', $accessToken, [
                    Nette\Caching\Cache::EXPIRE => '25 minutes',
                ]);

                // Uložíme refresh token do cache s expirací 7 dní
                $this->apiCache->save('refresh_token', $refreshToken, [
                    Nette\Caching\Cache::EXPIRE => '7 days',
                ]);

                return $accessToken; // Vracíme pouze access_token
            }
        } catch (\Throwable $e) {
            \Tracy\Debugger::log('API Login failed: ' . $e->getMessage(), \Tracy\ILogger::EXCEPTION);
        }
        return null; // Při chybě vracíme null
    }

	private function refreshAccessToken(string $refreshToken): ?string // Změna návratového typu na ?string
	{
		try {
			$refreshUrl = $this->apiBaseUrl . '/refresh';

			$ch = curl_init($refreshUrl);
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
			curl_setopt($ch, CURLOPT_POST, true);
			curl_setopt($ch, CURLOPT_POSTFIELDS, Json::encode(['refresh_token' => $refreshToken]));
			curl_setopt($ch, CURLOPT_HTTPHEADER, [
				'Content-Type: application/json',
				'Content-Length: ' . strlen(Json::encode(['refresh_token' => $refreshToken]))
			]);

			$response = curl_exec($ch);
			$statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$curlError = curl_error($ch);
			curl_close($ch);

			if ($curlError) {
				throw new \RuntimeException("cURL Error on refresh token: " . $curlError);
			}

			if ($statusCode === 200 && $response) {
				$data = Json::decode($response, Json::FORCE_ARRAY);
				$accessToken = $data['access_token'] ?? null;

				if (!$accessToken) {
					\Tracy\Debugger::log("API Refresh: access_token is missing in response.", \Tracy\ILogger::ERROR);
					return null;
				}

				// Uložíme nový access token do cache s expirací 25 minut
                $this->apiCache->save('access_token', $accessToken, [
                    Nette\Caching\Cache::EXPIRE => '25 minutes',
                ]);
				return $accessToken; // Vracíme pouze access_token
			}
		} catch (\Throwable $e) {
			\Tracy\Debugger::log('API Refresh token failed: ' . $e->getMessage(), \Tracy\ILogger::EXCEPTION);
		}
		return null; // Při chybě vracíme null
	}

    /**
     * Internal method to call an external API endpoint via proxy.
     * Handles token management and retries.
     *
     * @param string $endpoint The API endpoint to call (e.g., 'get_stats_batch', 'wq_points_results.php').
     * @param array $queryParams Query parameters to append to the URL.
     * @param string $method HTTP method (GET, POST, etc.).
     * @param string|null $body Request body for POST/PUT.
     * @return array{statusCode: int, responseBody: string}
     */
    protected function callExternalApi(string $endpoint, array $queryParams = [], string $method = 'GET', ?string $body = null): array
    {
        $maxRetries = 1; // Allow one retry in case of token expiry.
        $attempt = 0;
        $responseBody = '';
        $statusCode = 0;

        $targetUrl = $this->apiBaseUrl . '/' . $endpoint;
        if (!empty($queryParams)) {
            $targetUrl .= '?' . http_build_query($queryParams);
        }
        \Tracy\Debugger::log($targetUrl, 'Target API URL (via proxy trait)');

        do {
            $attempt++;

            try {
                $token = $this->getApiTokenForCurrentUser(); // Nyní vrací ?string

                if ($token === null) {
                    return ['statusCode' => IResponse::S401_UNAUTHORIZED, 'responseBody' => Json::encode(['error' => 'Authentication required, failed to get token.'])];
                }
				$options = [
                    'http' => [
                        'method' => $method,
                        'header' => "Authorization: Bearer " . $token . "\r\n" . "Content-type: application/json\r\n",
                        'ignore_errors' => true,
                    ],
                ];
                if ($body !== null) {
                    $options['http']['content'] = $body;
                }

                $context = stream_context_create($options);
                $responseBody = @file_get_contents($targetUrl, false, $context);

                if ($responseBody === false) {
                    $lastError = error_get_last();
                    $errorMessage = "Failed to fetch data from API. Last error: " . ($lastError['message'] ?? 'unknown');
                    throw new \RuntimeException($errorMessage);
                }

                $http_response_header = $http_response_header ?? [];
                preg_match('{HTTP\/\S*\s(\d{3})}', $http_response_header[0] ?? '', $match);
                $statusCode = (int)($match[1] ?? 500);

                if ($statusCode === 401 && $attempt <= $maxRetries) {
                    // Pokud dostaneme 401, znamená to, že access token je neplatný. Smažeme ho z cache.
                    $this->apiCache->remove('access_token');
                    \Tracy\Debugger::log('API Proxy Trait: Received 401, clearing session token and retrying.', \Tracy\ILogger::INFO);
                    continue;
                }

                break;

            } catch (\Throwable $e) {
                \Tracy\Debugger::log($e, \Tracy\ILogger::EXCEPTION);
                return ['statusCode' => IResponse::S500_INTERNAL_SERVER_ERROR, 'responseBody' => Json::encode(['error' => 'API proxy failed', 'details' => $e->getMessage()])];
            }
        } while ($attempt <= $maxRetries);

		return ['statusCode' => $statusCode, 'responseBody' => $responseBody];
    }


}
