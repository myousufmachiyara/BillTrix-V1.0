<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;

class Business extends Model
{
    use Auditable;

    protected $attributes = ['is_active' => true, 'category' => 'retail', 'currency' => 'PKR'];

    protected $fillable = ['name', 'category', 'plan', 'legal_name', 'ntn', 'strn', 'phone', 'email', 'address', 'province', 'logo_path', 'currency', 'settings', 'is_active'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'is_active' => 'boolean'];
    }

    /** Effective setting: business override, else category preset, else global default. */
    public function setting(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->allSettings(), $key, $default);
    }

    /** A switch is on only when the plan includes it and the business has it switched on. */
    public function feature(string $key): bool
    {
        return $this->planAllows($key) && (bool) $this->setting($key, false);
    }

    /** basic | standard … falls back to the install's default plan. */
    public function plan(): string
    {
        $plan = $this->plan ?: config('billtrix.default_plan', 'standard');

        return array_key_exists($plan, config('billtrix.plans', [])) ? $plan : array_key_last(config('billtrix.plans'));
    }

    public function planLabel(?string $plan = null): string
    {
        return __(config('billtrix.plans.'.($plan ?? $this->plan()).'.label', ucfirst((string) $plan)));
    }

    /** True when this business's plan includes the feature (features not tied to a plan are always included). */
    public function planAllows(string $key): bool
    {
        $needs = config("billtrix.plan_features.{$key}");
        if (! $needs) {
            return true;
        }
        $order = array_keys(config('billtrix.plans', []));

        return array_search($this->plan(), $order, true) >= array_search($needs, $order, true);
    }

    /** The plan a feature needs, or null when every plan has it. */
    public static function planFor(string $key): ?string
    {
        return config("billtrix.plan_features.{$key}");
    }

    public function maxBranches(): ?int
    {
        return config('billtrix.plans.'.$this->plan().'.max_branches');
    }

    public function allSettings(): array
    {
        return array_replace(
            config('billtrix.settings', []),
            config("billtrix.presets.{$this->category}", []),
            $this->settings ?? [],
        );
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function warehouses(): HasMany
    {
        return $this->hasMany(Warehouse::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
