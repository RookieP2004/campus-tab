<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Platform\Domain\SchoolConsole;
use App\Support\Http\ApiException;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Platform console: create a school record (status "pending").
 *
 *   php artisan platform:create-school "Sunrise Public School" --city=Bhopal --email=office@example.test
 *
 * Nobody chooses the code: it is made from the name and city plus three
 * random characters (Platform\Domain\SchoolCodeGenerator, e.g. SPS-BPL-7K3),
 * the same rule as the console form, and printed.
 */
class CreateSchoolCommand extends Command
{
    protected $signature = 'platform:create-school
        {name : Full school name}
        {--city= : Town or city (part of the school code)}
        {--email= : Registered contact email (activation OTP goes here)}
        {--phone= : Registered contact phone (activation OTP goes here)}';

    protected $description = 'Create a school (tenant) record with a new school code, ready for a licence key';

    public function handle(SchoolConsole $schools): int
    {
        try {
            $tenant = $schools->createSchool(null, [
                'name' => (string) $this->argument('name'),
                'city' => $this->option('city'),
                'email' => $this->option('email'),
                'phone' => $this->option('phone'),
            ]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error($message);
                }
            }

            return self::FAILURE;
        } catch (ApiException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Created {$tenant->name}, id {$tenant->id}, status {$tenant->status}.");
        $this->line("School code: {$tenant->code}");
        $this->line("Next: php artisan platform:issue-licence {$tenant->code}");

        return self::SUCCESS;
    }
}
