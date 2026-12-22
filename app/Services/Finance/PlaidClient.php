<?php

namespace App\Services\Finance;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use App\Models\User;

/**
 * Thin wrapper over the Plaid API: every call is a JSON POST carrying the
 * client id and secret, and an error is a JSON body with a non-2xx status.
 * Only PlaidConnections calls it.
 *
 * Balances come from /accounts/get, which returns what Plaid last fetched
 * and costs nothing; the real-time /accounts/balance/get is billed per call
 * on a paid plan, and a figure from earlier today is all a balance update needs.
 */
class PlaidClient
{
    /**
     * A token that opens Plaid's Link for this user: to connect a new bank,
     * or given an access token, to sign in again to one already connected
     * (update mode, which asks for no products). Names the page a bank that
     * signs in on its own site sends the user back to, where there is one.
     */
    public function linkToken(User $user, ?string $accessToken = null): string
    {
        $redirectUri = $this->redirectUri();

        return $this->post('/link/token/create', [
            'client_name' => config('services.plaid.client_name'),
            'language' => 'en',
            'country_codes' => config('services.plaid.country_codes'),
            'user' => ['client_user_id' => (string) $user->id],
            ...($redirectUri === null ? [] : ['redirect_uri' => $redirectUri]),
            ...($accessToken === null ? ['products' => config('services.plaid.products')] : ['access_token' => $accessToken]),
        ])['link_token'];
    }

    /**
     * Trades the public token Link hands back for the item's lasting access
     * token.
     *
     * @return array{access_token: string, item_id: string}
     */
    public function exchange(string $publicToken): array
    {
        $body = $this->post('/item/public_token/exchange', ['public_token' => $publicToken]);

        return ['access_token' => $body['access_token'], 'item_id' => $body['item_id']];
    }

    /**
     * The item's accounts with their balances, and the item itself
     * (institution_id, institution_name).
     *
     * @return array{accounts: list<array<string, mixed>>, item: array<string, mixed>}
     */
    public function accounts(string $accessToken): array
    {
        $body = $this->post('/accounts/get', ['access_token' => $accessToken]);

        return ['accounts' => $body['accounts'] ?? [], 'item' => $body['item'] ?? []];
    }

    /**
     * One page of a bank's transaction changes since `$cursor` (from the
     * start without one): added, modified and removed, the cursor to carry
     * on from, whether more pages follow, and whether Plaid has its history
     * ready yet (`transactions_update_status`).
     *
     * @return array{added: list<array<string, mixed>>, modified: list<array<string, mixed>>, removed: list<array{transaction_id: string}>, next_cursor: string, has_more: bool, status: string|null}
     */
    public function transactionsSync(string $accessToken, ?string $cursor): array
    {
        $body = $this->post('/transactions/sync', [
            'access_token' => $accessToken,
            'count' => 500,
            ...($cursor === null ? [] : ['cursor' => $cursor]),
        ]);

        return [
            'added' => $body['added'] ?? [],
            'modified' => $body['modified'] ?? [],
            'removed' => $body['removed'] ?? [],
            'next_cursor' => $body['next_cursor'] ?? $cursor ?? '',
            'has_more' => (bool) ($body['has_more'] ?? false),
            'status' => $body['transactions_update_status'] ?? null,
        ];
    }

    /**
     * Ends the item at Plaid, so it is no longer read or billed.
     */
    public function removeItem(string $accessToken): void
    {
        $this->post('/item/remove', ['access_token' => $accessToken]);
    }

    /**
     * The connections page, by the app's own URL so it is always exactly the
     * address allowed in Plaid's Dashboard. None without HTTPS, which Plaid
     * insists on: Link then relies on the bank opening in its own window.
     */
    private function redirectUri(): ?string
    {
        $appUrl = rtrim((string) config('app.url'), '/');

        return str_starts_with($appUrl, 'https://') ? $appUrl.route('finance.connections', absolute: false) : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        if (blank(config('services.plaid.client_id')) || blank(config('services.plaid.secret'))) {
            throw new PlaidException('Plaid is not configured. Set PLAID_CLIENT_ID and PLAID_SECRET in .env.');
        }

        try {
            $response = Http::baseUrl($this->baseUrl())
                ->timeout((int) config('services.plaid.timeout'))
                ->retry((int) config('services.plaid.retries'), 300, fn ($exception): bool => $exception instanceof ConnectionException, throw: false)
                ->acceptJson()
                ->post($path, [
                    'client_id' => config('services.plaid.client_id'),
                    'secret' => config('services.plaid.secret'),
                    ...$payload,
                ]);
        } catch (ConnectionException $e) {
            throw new PlaidException('Could not reach Plaid: '.$e->getMessage());
        }

        return $this->unwrap($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(Response $response): array
    {
        $body = $response->json() ?? [];

        if ($response->failed() || isset($body['error_code'])) {
            throw new PlaidException(
                'Plaid refused the request: '.($body['error_code'] ?? "HTTP {$response->status()}").(isset($body['error_message']) ? " ({$body['error_message']})" : ''),
                $body['error_type'] ?? null,
                $body['error_code'] ?? null,
                $body['display_message'] ?? null,
            );
        }

        return $body;
    }

    private function baseUrl(): string
    {
        return config('services.plaid.hosts.'.config('services.plaid.env')) ?? config('services.plaid.hosts.sandbox');
    }
}
