<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $slug
 * @property bool $is_public
 * @property int|null $updated_by
 */
class PresentationSetting extends Model
{
    protected $fillable = [
        'slug',
        'is_public',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_public' => 'boolean',
        ];
    }
}
