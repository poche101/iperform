<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Extra supervisors a staff member can send tasks to (the main one stays in users.supervisor_id)
        Schema::create('staff_supervisors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('supervisor_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['staff_id', 'supervisor_id']);
        });

        // The supervisor the staff chose when logging the task (NULL = the staff's main supervisor)
        Schema::table('task_logs', function (Blueprint $table) {
            $table->foreignId('supervisor_id')->nullable()->after('staff_id')->constrained('users')->nullOnDelete();
        });

        // Appraisal sent back to the staff for correction
        Schema::table('appraisals', function (Blueprint $table) {
            $table->timestamp('returned_at')->nullable();
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('return_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('appraisals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('returned_by');
            $table->dropColumn(['returned_at', 'return_reason']);
        });
        Schema::table('task_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supervisor_id');
        });
        Schema::dropIfExists('staff_supervisors');
    }
};
