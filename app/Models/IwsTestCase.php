<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A saved request against one IWS operation, with assertions.
 *
 * Assertion shape: {type, target?, operator?, expected?}
 *   type = status | duration_max | body_contains | body_not_contains
 *        | json_path_exists | json_path_equals | header_exists | xml_contains
 *
 * @property int $id
 * @property int $iws_service_id
 * @property string $name
 * @property string|null $operation_name
 * @property string $http_method
 * @property string|null $operation_uri
 * @property array<string, string>|null $path_params
 * @property array<string, string>|null $query_params
 * @property array<string, string>|null $headers
 * @property string|null $content_type
 * @property string|null $body
 * @property array<int, array<string, mixed>>|null $assertions
 * @property bool $is_mutating
 * @property string|null $description
 * @property int $order
 * @property-read IwsService $service
 */
class IwsTestCase extends Model
{
    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    public const ASSERTION_TYPES = [
        'status',
        'duration_max',
        'body_contains',
        'body_not_contains',
        'json_path_exists',
        'json_path_equals',
        'json_path_not_equals',
        'header_exists',
        'xml_contains',
    ];

    protected $fillable = [
        'iws_service_id',
        'name',
        'operation_name',
        'http_method',
        'operation_uri',
        'path_params',
        'query_params',
        'headers',
        'content_type',
        'body',
        'assertions',
        'is_mutating',
        'description',
        'order',
    ];

    protected function casts(): array
    {
        return [
            'path_params' => 'array',
            'query_params' => 'array',
            'headers' => 'array',
            'assertions' => 'array',
            'is_mutating' => 'boolean',
            'order' => 'integer',
        ];
    }

    /** @return BelongsTo<IwsService, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(IwsService::class, 'iws_service_id');
    }

    /** @return HasMany<IwsTestRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(IwsTestRun::class);
    }
}
