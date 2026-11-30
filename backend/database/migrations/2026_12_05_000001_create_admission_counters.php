<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

/**
 * Admission numbers given automatically (People\Domain\AdmissionNumbers):
 * one counter document per school and key (e.g. admission:2026), only ever
 * incremented atomically.
 */
return new class extends Migration
{
    protected $connection = 'mongodb';

    public function up(): void
    {
        Schema::create('admission_counters', function (Blueprint $c): void {
            $c->index(['tenant_id', 'key'], 'tenant_key_unique', null, ['unique' => true]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_counters');
    }
};
