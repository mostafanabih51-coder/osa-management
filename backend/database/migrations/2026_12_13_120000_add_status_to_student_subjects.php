<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_subjects') && !Schema::hasColumn('student_subjects', 'status')) {
            Schema::table('student_subjects', function (Blueprint $table) {
                $table->string('status', 20)->default('active')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('student_subjects') && Schema::hasColumn('student_subjects', 'status')) {
            Schema::table('student_subjects', function (Blueprint $table) {
                $table->dropIndex(['status']);
                $table->dropColumn('status');
            });
        }
    }
};
