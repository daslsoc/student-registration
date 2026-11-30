<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One school year a child was enrolled and paid for. This is the permanent
 * attendance history, so rows are never reset or deleted.
 *
 * `estimated` rows are back-filled for years before the app kept payment
 * records (see the enrolments:backfill command). They assume the family paid,
 * and they carry no class allocation.
 *
 * @property int $child_id
 * @property int $school_year
 * @property string|null $day_school_year
 * @property string|null $allocated_dhamma_class
 * @property string|null $allocated_sinhala_class
 * @property Carbon|null $paid_at
 * @property bool $estimated
 */
class Enrolment extends Model
{
    use HasFactory;

    protected $fillable = [
        'child_id',
        'school_year',
        'day_school_year',
        'allocated_dhamma_class',
        'allocated_sinhala_class',
        'paid_at',
        'estimated',
    ];

    protected $casts = [
        'school_year' => 'integer',
        'paid_at' => 'datetime',
        'estimated' => 'boolean',
    ];

    public function child(): BelongsTo
    {
        return $this->belongsTo(Child::class);
    }
}
