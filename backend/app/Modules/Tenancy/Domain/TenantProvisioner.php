<?php

namespace App\Modules\Tenancy\Domain;

use App\Modules\Audit\Domain\AuditRecorder;
use App\Modules\Identity\Domain\SystemRoles;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use MongoDB\Driver\Exception\BulkWriteException;

/**
 * Platform side: creates a school record in "pending" state, with its
 * system roles. The school becomes active when its contact activates the
 * licence key.
 */
class TenantProvisioner
{
    public const CODE_TAKEN = 'This school code is already taken.';

    /**
     * @param  array{code: string, name: string, city?: string|null, email?: string|null, phone?: string|null}  $input
     */
    public function create(array $input): Tenant
    {
        $input['code'] = Tenant::normaliseCode($input['code']);

        Validator::make($input, [
            'code' => ['required', 'string', 'min:3', 'max:30', 'regex:/^[A-Z0-9]+(-[A-Z0-9]+)*$/'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'city' => ['nullable', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'required_without:phone'],
            'phone' => ['nullable', 'regex:/^\+?[0-9]{10,15}$/', 'required_without:email'],
        ], [
            'code.regex' => 'The school code may use letters, digits and single dashes, e.g. SUNRISE-BPL.',
        ])->after(function ($validator) use ($input): void {
            if (Tenant::findByCode($input['code']) !== null) {
                $validator->errors()->add('code', self::CODE_TAKEN);
            }
        })->validate();

        try {
            $tenant = Tenant::create([
                'code' => $input['code'],
                'name' => $input['name'],
                'city' => isset($input['city']) && trim($input['city']) !== '' ? trim($input['city']) : null,
                'contact' => [
                    'email' => isset($input['email']) ? mb_strtolower($input['email']) : null,
                    'phone' => $input['phone'] ?? null,
                ],
            ]);
        } catch (BulkWriteException $e) {
            // Two creates with the same code at once: the unique index on code
            // lets one in; the other gets the same answer as the check above.
            if (str_contains($e->getMessage(), 'E11000')) {
                throw ValidationException::withMessages(['code' => self::CODE_TAKEN]);
            }

            throw $e;
        }

        // Every school starts with the system roles (nine levels, two duties) and the default matrix.
        app(TenantContext::class)->run($tenant->id, function (): void {
            $created = AuditRecorder::muted(fn () => SystemRoles::seed());
            app(AuditRecorder::class)->record('roles.seeded', 'admin', 'roles', null, meta: ['created' => $created]);
        });

        return $tenant;
    }
}
