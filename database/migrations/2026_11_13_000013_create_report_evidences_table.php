<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('report_evidences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('report_id')
                ->constrained('reports')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->foreignId('followup_id')
                ->nullable()
                ->constrained('report_followups')
                ->cascadeOnUpdate()
                ->nullOnDelete();
            $table->foreignId('uploaded_by')
                ->constrained('people')
                ->cascadeOnUpdate()
                ->restrictOnDelete();
            $table->string('file_name', 255);
            $table->string('storage_key', 500);
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('file_size_bytes')->nullable();
            $table->timestamp('uploaded_at')->useCurrent();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('report_evidences');
    }
};
