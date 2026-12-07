<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per Excel template upload that was saved: who imported it, for
 * which unit and indicator, and whether it was cancelled later. Its
 * observations point back to it, so a wrong upload can be undone at once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('observation_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('unit_id')->constrained('units');
            $table->foreignId('indicator_id')->constrained('indicators');
            $table->foreignId('indicator_form_version_id')->constrained('indicator_form_versions');
            $table->string('original_name');
            $table->char('file_hash', 64);
            $table->unsignedInteger('row_count');
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['unit_id', 'indicator_id', 'file_hash']);
        });

        Schema::table('observations', function (Blueprint $table) {
            $table->foreignId('observation_import_id')->nullable()->after('user_id')
                ->constrained('observation_imports')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('observations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('observation_import_id');
        });

        Schema::dropIfExists('observation_imports');
    }
};
