<?php

namespace App\Modules\People;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\SchoolClass;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\AcademicStructure\Models\Subject;
use App\Modules\AcademicStructure\Models\TeachingAssignment;
use App\Modules\AcademicStructure\Policies\AcademicStructurePolicy;
use App\Modules\Customisation\Models\CustomField;
use App\Modules\Customisation\Policies\CustomFieldPolicy;
use App\Modules\Identity\Domain\Scopes\AccessScopeSource;
use App\Modules\People\Domain\Electives;
use App\Modules\People\Domain\ParentLogins;
use App\Modules\People\Domain\RecordAccessScopes;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\ImportBatch;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\People\Policies\PeoplePolicy;
use App\Modules\Tenancy\Domain\SchoolConfigService;
use App\Modules\Tenancy\Models\SchoolConfig;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * People, academic structure and customisation. Registers their policies, binds the real scope facts (guardians,
 * Class Mentors, teaching assignments, wings) and forgets them whenever one
 * of those records changes.
 */
class PeopleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(AccessScopeSource::class, RecordAccessScopes::class);
        $this->app->scoped(Electives::class);
    }

    public function boot(): void
    {
        foreach ([AcademicYear::class, SchoolClass::class, Section::class, Subject::class, TeachingAssignment::class] as $model) {
            Gate::policy($model, AcademicStructurePolicy::class);
        }

        foreach ([Student::class, Guardian::class, Staff::class, ImportBatch::class] as $model) {
            Gate::policy($model, PeoplePolicy::class);
        }

        Gate::policy(CustomField::class, CustomFieldPolicy::class);

        // A school turning automatic parent logins back on gives the guardians admitted meanwhile theirs.
        Event::listen(SchoolConfigService::SAVED_EVENT, function (SchoolConfig $previous, SchoolConfig $saved): void {
            $was = ($previous->body['sign_in']['automatic_parent_logins'] ?? true) !== false;
            $now = ($saved->body['sign_in']['automatic_parent_logins'] ?? true) !== false;

            if (! $was && $now) {
                app(ParentLogins::class)->backfill();
            }
        });

        $flush = fn () => app(AccessScopeSource::class)->flush();

        foreach ([Guardian::class, Staff::class, Section::class, Subject::class, TeachingAssignment::class] as $model) {
            $model::saved($flush);
            $model::deleted($flush);
        }

        // Who takes which elective (decision 0021).
        $flushElectives = fn () => app(Electives::class)->flush();
        foreach ([Subject::class, TeachingAssignment::class, Enrolment::class] as $model) {
            $model::saved($flushElectives);
            $model::deleted($flushElectives);
        }
    }
}
