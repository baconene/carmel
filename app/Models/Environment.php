<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A CCS environment the application talks to (e.g. CARMEL-DEV, CARMEL-TEST).
 *
 * Environments are a global setting (Settings > Environments). Each user works
 * against one "current" environment, shown in the app header; any feature that
 * calls CCS (the IWS tester, and IWS-driven screens) should use
 * Environment::current(). Connection details live here; the {{variables}} used
 * by the IWS tester are kept per environment in `variables` and edited from the
 * tester.
 *
 * The OUAF basic-auth password is stored encrypted and is never serialized.
 *
 * @property int $id
 * @property string $name
 * @property string $base_url
 * @property string|null $username
 * @property string|null $password
 * @property bool $verify_ssl
 * @property int $timeout_seconds
 * @property array<string, string>|null $variables
 * @property array<string, string>|null $default_headers
 * @property string|null $notes
 * @property bool $is_default
 * @property bool $is_production
 */
class Environment extends Model
{
    protected $table = 'environments';

    protected $fillable = [
        'name',
        'base_url',
        'username',
        'password',
        'verify_ssl',
        'timeout_seconds',
        'variables',
        'default_headers',
        'notes',
        'is_default',
        'is_production',
    ];

    protected $hidden = ['password'];

    protected $appends = ['has_password'];

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'verify_ssl' => 'boolean',
            'is_default' => 'boolean',
            'is_production' => 'boolean',
            'timeout_seconds' => 'integer',
            'variables' => 'array',
            'default_headers' => 'array',
        ];
    }

    public function getHasPasswordAttribute(): bool
    {
        return filled($this->attributes['password'] ?? null);
    }

    /**
     * Variables available for {{name}} substitution, including built-ins.
     *
     * @return array<string, string>
     */
    public function resolvedVariables(): array
    {
        return array_merge(
            ['baseUrl' => rtrim($this->base_url, '/')],
            array_map('strval', $this->variables ?? []),
        );
    }

    /**
     * The environment a user is working against: their own choice if it still
     * exists, otherwise the default, otherwise the first one.
     */
    public static function current(?User $user = null): ?self
    {
        if ($user?->active_environment_id) {
            $chosen = static::find($user->active_environment_id);
            if ($chosen) {
                return $chosen;
            }
        }

        return static::query()->ordered()->first();
    }

    /**
     * Default first, then by name.
     *
     * @param  Builder<Environment>  $query
     * @return Builder<Environment>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderByDesc('is_default')->orderBy('name');
    }

    /**
     * What the header and other screens need to show the environment.
     *
     * @return array{id: int, name: string, base_url: string, is_production: bool, is_default: bool}
     */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'base_url' => $this->base_url,
            'is_production' => $this->is_production,
            'is_default' => $this->is_default,
        ];
    }

    /** @return HasMany<IwsTestRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(IwsTestRun::class);
    }
}
