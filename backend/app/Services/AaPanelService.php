<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin wrapper for the AAPanel (BT Panel) HTTP API.
 *
 * Used to keep AAPanel's database list in sync when we create tenant
 * databases directly via MySQL DDL (bypassing the panel UI).
 *
 * Docs: https://www.aapanel.com/new/api.html
 */
class AaPanelService
{
    private string $url;

    private string $key;

    public function __construct()
    {
        $this->url = rtrim((string) config('services.aapanel.url', ''), '/');
        $this->key = (string) config('services.aapanel.key', '');
    }

    public function isConfigured(): bool
    {
        return $this->url !== '' && $this->key !== '';
    }

    /**
     * Tell AAPanel to scan the MySQL server and register any databases it
     * doesn't already know about. Equivalent to clicking "Get DB from server"
     * followed by "Sync all" in the panel UI.
     *
     * Silent on failure — panel sync is non-critical; provisioning must still succeed.
     */
    public function syncDatabases(): void
    {
        if (! $this->isConfigured()) {
            return;
        }

        try {
            $this->post('/database?action=SyncDataBase');
        } catch (\Throwable $e) {
            Log::warning('AAPanel syncDatabases failed', ['error' => $e->getMessage()]);
        }
    }

    private function post(string $path, array $body = []): array
    {
        $requestTime = time();
        $token = md5($requestTime.md5($this->key));

        $payload = array_merge($body, [
            'request_token' => $token,
            'request_time' => $requestTime,
        ]);

        $response = Http::asForm()
            ->timeout(10)
            ->post($this->url.$path, $payload);

        return $response->json() ?? [];
    }
}
