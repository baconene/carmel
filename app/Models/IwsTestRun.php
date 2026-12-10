<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $iws_test_case_id
 * @property int|null $iws_environment_id
 * @property int|null $user_id
 * @property string $http_method
 * @property string $url
 * @property array<string, string>|null $request_headers
 * @property string|null $request_body
 * @property int|null $status_code
 * @property int|null $duration_ms
 * @property array<string, string>|null $response_headers
 * @property string|null $response_body
 * @property string|null $error
 * @property array<int, array<string, mixed>>|null $assertion_results
 * @property bool $passed
 */
class IwsTestRun extends Model
{
    protected $fillable = [
        'iws_test_case_id',
        'iws_environment_id',
        'user_id',
        'http_method',
        'url',
        'request_headers',
        'request_body',
        'status_code',
        'duration_ms',
        'response_headers',
        'response_body',
        'error',
        'assertion_results',
        'passed',
    ];

    protected function casts(): array
    {
        return [
            'request_headers' => 'array',
            'response_headers' => 'array',
            'assertion_results' => 'array',
            'passed' => 'boolean',
            'status_code' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    /** @return BelongsTo<IwsTestCase, $this> */
    public function testCase(): BelongsTo
    {
        return $this->belongsTo(IwsTestCase::class, 'iws_test_case_id');
    }

    /** @return BelongsTo<IwsEnvironment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(IwsEnvironment::class, 'iws_environment_id');
    }
}
