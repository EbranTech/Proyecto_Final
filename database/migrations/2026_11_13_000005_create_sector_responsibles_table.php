<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('sector_responsibles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sector_id')
                ->constrained('sectors')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('person_id')
                ->constrained('people')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->string('responsibility', 120)->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->boolean('is_primary')->default(false);

            $table->unique(['sector_id', 'person_id', 'starts_on'], 'uq_sector_responsible_start');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE sector_responsibles ADD CONSTRAINT chk_responsible_dates CHECK (ends_on IS NULL OR ends_on >= starts_on)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sector_responsibles');
    }
};
