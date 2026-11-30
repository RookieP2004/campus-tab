<?php

namespace App\Modules\People\Models;

use App\Support\Models\SchoolModel;

/**
 * A school's running admission number for one academic year, e.g. the
 * year starting 2026 (key admission:2026), so numbers restart each year.
 * Only ever incremented, atomically (AdmissionNumbers).
 *
 * @property string $key
 * @property int $value
 */
class AdmissionCounter extends SchoolModel
{
    protected $table = 'admission_counters';

    /** @var list<string> */
    protected $fillable = ['tenant_id', 'key', 'value'];

    /** @var array<string, mixed> */
    protected $attributes = ['value' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'integer'];
    }

    /** @return list<string> */
    public function auditIgnored(): array
    {
        return ['value', 'updated_at'];
    }
}
