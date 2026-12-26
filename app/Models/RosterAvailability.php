<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A family's Yes/No for one tea-roster date, given while enrolling.
 *
 * @property int $parent_id
 * @property int $school_year
 * @property Carbon $roster_date
 * @property string $response
 * @property Carbon $responded_at
 */
class RosterAvailability extends Model
{
    public const YES = 'yes';

    public const NO = 'no';

    protected $table = 'roster_availability';

    protected $fillable = ['parent_id', 'school_year', 'roster_date', 'response', 'responded_at'];

    protected $casts = [
        'school_year' => 'integer',
        'roster_date' => 'date',
        'responded_at' => 'datetime',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(ParentModel::class, 'parent_id');
    }
}
