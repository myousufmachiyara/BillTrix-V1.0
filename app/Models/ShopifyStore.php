<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A connected Shopify store. Credentials are stored encrypted. Two ways to connect:
 *  - an Admin API access token (shpat_…, from a custom app), or
 *  - a Dev Dashboard app's client id + secret: a 24-hour token is requested and renewed automatically.
 */
class ShopifyStore extends Model
{
    use Auditable, BelongsToBusiness;

    protected $fillable = ['name', 'shop_domain', 'status', 'warehouse_id', 'location_id', 'party_id', 'account_id', 'brands', 'sync_orders', 'sync_stock',
        'orders_since', 'last_sync_at', 'last_error', 'oauth_state'];

    protected $hidden = ['encrypted_token', 'encrypted_client_id', 'encrypted_client_secret', 'oauth_state'];

    protected function casts(): array
    {
        return ['token_expires_at' => 'datetime', 'orders_since' => 'datetime', 'last_sync_at' => 'datetime', 'sync_orders' => 'boolean', 'sync_stock' => 'boolean'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function links(): HasMany
    {
        return $this->hasMany(ShopifyLink::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(ShopifyOrder::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(ShopifyLog::class);
    }

    /** "YourStore.myshopify.com/admin" or "https://…" → "yourstore.myshopify.com"; null when it isn't a myshopify address. */
    public static function normalizeDomain(?string $input): ?string
    {
        $host = strtolower(trim((string) $input));
        $host = preg_replace('#^https?://#', '', $host);
        $host = explode('/', $host)[0];
        if (preg_match('/^admin\.shopify\.com$/', $host)) {
            return null;
        }

        return preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $host) ? $host : null;
    }

    public function setToken(string $token, ?int $expiresIn = null): void
    {
        $this->forceFill(['encrypted_token' => Crypt::encryptString($token), 'token_expires_at' => $expiresIn ? now()->addSeconds($expiresIn) : null])->save();
    }

    public function setClientCredentials(string $id, string $secret): void
    {
        $this->forceFill(['encrypted_client_id' => Crypt::encryptString($id), 'encrypted_client_secret' => Crypt::encryptString($secret)])->save();
    }

    public function token(): ?string
    {
        return $this->decrypt($this->encrypted_token);
    }

    public function clientId(): ?string
    {
        return $this->decrypt($this->encrypted_client_id);
    }

    public function clientSecret(): ?string
    {
        return $this->decrypt($this->encrypted_client_secret);
    }

    public function hasClientCredentials(): bool
    {
        return $this->clientId() !== null && $this->clientSecret() !== null;
    }

    public function isConnected(): bool
    {
        return $this->status === 'connected' && ($this->token() !== null || $this->hasClientCredentials());
    }

    /** Client-credentials grant (Dev Dashboard app installed on this store). Returns an error message or null. */
    public function requestToken(): ?string
    {
        if (! $this->hasClientCredentials()) {
            return __('Client ID / secret are not saved for this store.');
        }
        try {
            $response = Http::timeout(20)->asForm()->acceptJson()->post("https://{$this->shop_domain}/admin/oauth/access_token", [
                'grant_type' => 'client_credentials', 'client_id' => $this->clientId(), 'client_secret' => $this->clientSecret(),
            ]);
        } catch (\Throwable $e) {
            return __('Could not reach Shopify: :m', ['m' => $e->getMessage()]);
        }
        $token = $response->json('access_token');
        if (! $response->successful() || ! $token) {
            $detail = (string) ($response->json('error_description') ?? $response->json('error') ?? Str::limit($response->body(), 200));

            return match (true) {
                $response->status() === 404 => __(':d was not found. Use the store\'s real *.myshopify.com address and make sure the app is installed on it.', ['d' => $this->shop_domain]),
                str_contains($detail, 'shop_not_permitted') => __('The app and the store are in different Shopify organizations. Create the app from the store\'s own admin (Settings → Apps → Develop apps).'),
                str_contains($detail, 'invalid_client') || str_contains($detail, 'application_cannot_be_found') => __('The client ID or secret is wrong. Copy both again from the app\'s settings.'),
                default => __('Shopify refused the connection (HTTP :s): :d', ['s' => $response->status(), 'd' => $detail]),
            };
        }
        $this->setToken($token, (int) ($response->json('expires_in') ?: 86399));

        return null;
    }

    /** A usable token, renewed when it is about to expire (client-credentials tokens last 24 hours). */
    public function validToken(): ?string
    {
        $soon = $this->token_expires_at && $this->token_expires_at->lte(now()->addMinutes(5));
        if ((! $this->token() || $soon) && $this->hasClientCredentials()) {
            $this->requestToken();
            $this->refresh();
        }

        return $this->token();
    }

    /** Brands whose products go to this store (lower-case); empty = all. */
    public function brandList(): array
    {
        return collect(preg_split('/[\r\n,]+/', (string) $this->brands))->map(fn ($b) => mb_strtolower(trim($b)))->filter()->unique()->values()->all();
    }

    private function decrypt(?string $value): ?string
    {
        if (! $value) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
