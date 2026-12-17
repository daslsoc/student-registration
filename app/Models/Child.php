<?php

namespace App\Models;

use App\Support\GradeLevels;
use App\Support\SchoolYear;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Log;

/**
 * Child model representing each child's details.
 *
 * @property int $id
 * @property int $parent_id
 * @property string $first_name
 *                              ...
 */
class Child extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'children';

    protected $fillable = [
        'parent_id',
        'first_name',
        'last_name',
        'gender',
        'age_at_april',
        'age_reference_year',
        'residency_status',
        'day_school_name',
        'day_school_year',
        'grade_confirmed_year',
        'allergies',
        'special_needs',
        'allocated_dhamma_class',
        'allocated_sinhala_class',
        'student_number',
        'year_of_first_registration',
        'photography_allowed',
    ];

    protected $casts = [
        'age_at_april' => 'integer',
        'age_reference_year' => 'integer',
        'grade_confirmed_year' => 'integer',
    ];

    /**
     * Boot method to log creation/updates/deletions of child records.
     */
    protected static function booted()
    {
        // Log identifiers only — child names/DOB/allergies are PII.
        static::created(function ($model) {
            Log::info('Child created', ['id' => $model->id, 'parent_id' => $model->parent_id, 'student_number' => $model->student_number]);
        });
        static::updated(function ($model) {
            Log::info('Child updated', ['id' => $model->id, 'parent_id' => $model->parent_id, 'student_number' => $model->student_number]);
        });
        static::deleted(function ($model) {
            Log::info('Child deleted', ['id' => $model->id, 'parent_id' => $model->parent_id]);
        });
    }

    /**
     * Child belongs to one parent.
     *
     * @return BelongsTo
     */
    public function parent()
    {
        return $this->belongsTo(ParentModel::class, 'parent_id');
    }

    /**
     * The school years this child was enrolled and paid for. Never reset.
     *
     * @return HasMany
     */
    public function enrolments()
    {
        return $this->hasMany(Enrolment::class);
    }

    /**
     * Years attended = number of enrolment rows, estimated years included.
     * Lists that load `enrolments_count` (withCount) avoid a query per child.
     */
    public function yearsAttended(): int
    {
        return $this->enrolments_count ?? $this->enrolments()->count();
    }

    /**
     * Age on 30 April of $schoolYear (default: the current school year),
     * projected from the stored age and the year it was given for. Null when
     * no age is on file.
     */
    public function ageAtApril(?int $schoolYear = null): ?int
    {
        if ($this->age_at_april === null || $this->age_reference_year === null) {
            return null;
        }

        return $this->age_at_april + (($schoolYear ?? SchoolYear::current()) - $this->age_reference_year);
    }

    /**
     * Children paid for in the CURRENT school year: the family has paid this
     * year AND the child has this year's enrolment row.
     *
     * Families pay every year. The roll-over (school:start-year, see
     * docs/operations.md) flips `parents.registration_status` back to
     * `pending` but keeps payment history, so the status is the per-year truth
     * for the family. The enrolment row is the per-child truth: it is written
     * only when a payment (or a $0 top-up, or an admin mark-paid) settles that
     * child (App\Services\EnrolmentRecorder). A child added to a paid family
     * afterwards, by the update form or directly in the database, therefore
     * stays unpaid until the difference is settled; in 2026 seven children got
     * onto the roster that way.
     */
    public function scopePaid(Builder $query): Builder
    {
        return $query
            ->whereHas('parent', fn ($q) => $q->where('registration_status', ParentModel::STATUS_COMPLETED))
            ->whereHas('enrolments', fn ($q) => $q->where('school_year', SchoolYear::current()));
    }

    /**
     * Children NOT paid for in the current school year: the exact inverse of
     * {@see scopePaid()}. Includes last year's families after the roll-over,
     * which is what makes them show up as removals in the sync.
     */
    public function scopeUnpaid(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q
            ->whereHas('parent', fn ($p) => $p->where('registration_status', '!=', ParentModel::STATUS_COMPLETED))
            ->orWhereDoesntHave('enrolments', fn ($e) => $e->where('school_year', SchoolYear::current())));
    }

    /**
     * The grade to suggest on the form: the grade on file moved up one grade
     * per school year since it was last confirmed (re-enrolment), or as it is.
     */
    public function suggestedGrade(?int $schoolYear = null): ?string
    {
        $schoolYear ??= SchoolYear::current();
        $confirmed = $this->grade_confirmed_year;

        if ($confirmed === null || $confirmed >= $schoolYear) {
            return $this->day_school_year;
        }

        return GradeLevels::advance($this->day_school_year, $schoolYear - $confirmed);
    }
}
