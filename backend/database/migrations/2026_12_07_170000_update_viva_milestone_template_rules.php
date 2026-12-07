<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('milestone_templates')
            ->where('slug', 'viva')
            ->update([
                'submission_type' => json_encode(['file', 'publications']),
                'submission_requires_approval' => false,
                'submission_approver_roles' => null,
                'defence_type' => 'external',
                'defence_date_role' => 'Admin',
                'show_external_examiner_assignment' => true,
                'is_final_archival' => true,
                'description' => 'Student submits thesis manuscript and compulsory Scopus-indexed co-authored paper(s). Admin performs plagiarism audit, External Examiner is assigned, Admin schedules Viva defence, student uploads post-Viva corrections for Internal Examiner approval, and uploads final thesis for permanent repository archival.',
                'updated_at' => now(),
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('milestone_templates')
            ->where('slug', 'viva')
            ->update([
                'submission_requires_approval' => true,
                'submission_approver_roles' => json_encode(['Program Coordinator']),
                'defence_date_role' => 'Director',
                'updated_at' => now(),
            ]);
    }
};
