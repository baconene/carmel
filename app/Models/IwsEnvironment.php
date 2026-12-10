<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A CCS environment the IWS tester can call (e.g. CARMEL-DEV, CARMEL-TEST).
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
class IwsEnvironment extends Model
{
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

    /** @return HasMany<IwsTestRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(IwsTestRun::class);
    }
}
