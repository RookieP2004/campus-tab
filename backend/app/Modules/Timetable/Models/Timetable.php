<?php

namespace App\Modules\Timetable\Models;

use App\Modules\Audit\Domain\Recyclable;
use App\Modules\Identity\Domain\Scopes\AccessSubject;
use App\Support\Http\ApiException;
use App\Support\Models\SchoolModel;
use Illuminate\Support\Carbon;

/**
 * One version of one section's weekly timetable.
 *
 * A version starts as a draft (built by the Clerk, the Principal or a Vice
 * Principal for their wing), then the Principal or the wing's Vice
 * Principal publishes it with an "effective from" date. Published versions
 * are never changed or deleted: the one in force on a date is the published
 * version with the latest effective_from on or before it, so old versions
 * stay as the record of what was taught. Only a draft can be edited or
 * deleted (to the recycle bin).
 *
 *   slots[]  {day: 1-7 (ISO weekday), period: int, subject_id, subject_name,
 *             teacher_id: staff id|null, teacher_name|null, room|null}
 *
 * `revision` is the draft's ETag: a save must send If-Match with it.
 *
 * @property string $year_id
 * @property string $section_id
 * @property string $section_label
 * @property string|null $wing
 * @property string $status draft | published
 * @property string|null $draft_key the section id while this is a live draft (unique)
 * @property int $version 1, 2, ... per section
 * @property int $revision
 * @property string|null $effective_from Y-m-d
 * @property list<array{day: int, period: int, subject_id: string, subject_name: string, teacher_id: string|null, teacher_name: string|null, room: string|null}> $slots
 * @property array{id: string, name: string} $created_by
 * @property array{id: string, name: string}|null $published_by
 * @property Carbon|null $published_at
 */
class Timetable extends SchoolModel implements AccessSubject, Recyclable
{
    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    protected $table = 'timetables';

    /** @var list<string> */
    protected $fillable = ['tenant_id', 'year_id', 'section_id', 'section_label', 'wing', 'status', 'draft_key', 'version', 'revision', 'effective_from', 'slots', 'created_by', 'published_by', 'published_at'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::DRAFT, 'draft_key' => null, 'revision' => 1, 'slots' => [], 'published_by' => null, 'published_at' => null, 'effective_from' => null];

    /**
     * One live draft per section: draft_key holds the section id while this
     * is a live draft, under a unique index. A deleted draft lets go of it;
     * restoring one is refused while the section has another draft.
     */
    protected static function booted(): void
    {
        static::deleting(function (Timetable $t): void {
            if ($t->isDraft() && ! $t->isForceDeleting()) {
                self::query()->where('_id', (string) $t->getKey())->update(['draft_key' => null]);
                $t->draft_key = null;
            }
        });
        static::restoring(function (Timetable $t): void {
            if (! $t->isDraft()) {
                return;
            }
            $other = self::query()->where('section_id', $t->section_id)->where('status', self::DRAFT)->where('_id', '!=', (string) $t->getKey())->first();
            if ($other instanceof self) {
                throw new ApiException('timetable_draft_exists', 'This section already has a draft. Delete or publish it before restoring this one.', 409, ['id' => (string) $other->getKey()]);
            }
            $t->draft_key = $t->section_id;
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['version' => 'integer', 'revision' => 'integer', 'published_at' => 'datetime'];
    }

    /**
     * @return list<string>
     */
    public function auditIgnored(): array
    {
        return ['updated_at', 'revision'];
    }

    public function accessFacts(): array
    {
        return ['section_id' => $this->section_id, 'wing' => $this->wing];
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function etag(): string
    {
        return '"r'.$this->revision.'"';
    }

    public function recycleType(): string
    {
        return 'timetable';
    }

    public function recycleLabel(): string
    {
        return $this->section_label.' · draft v'.$this->version;
    }
}
