<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A runtime setting, keyed by name. Read and written through typed helpers
 * such as App\Support\SchoolYear rather than directly.
 *
 * @property string $key
 * @property string $value
 */
class Setting extends Model
{
    protected $fillable = [
        'key',
        'value',
    ];
}
