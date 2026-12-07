<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\MilestoneTemplate;
use Illuminate\Support\Facades\DB;

class MilestoneTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $milestones = [
            [
                'name' => 'Seminar course',
                'slug' => 'seminar_as_a_course',
                'order' => 1,
                'requires_submission' => true,
                'requires_approval' => true,
                'required_approvers' => ['Admin'],
                'allow_defence_date' => true,
                'defence_type' => 'seminar',
                'defence_date_role' => 'Admin',
                'has_chat' => true,
                'submission_type' => ['ppt'],
                'description' => 'Student uploads PPT for presentation. Admin records result and approves milestone.'
            ],
            [
                'name' => 'Supervisors assigned',
                'slug' => 'supervisors_assigned',
                'order' => 2,
                'requires_submission' => true,
                'submission_type' => ['file'],
                'requires_approval' => true,
                'required_approvers' => ['Program Coordinator'],
                'show_supervisor_assignment' => true,
                'description' => 'Student uploads tentative proposal. Program Coordinator assigns supervisors based on level (MSc: 2, PhD: 3).'
            ],
            [
                'name' => 'Proposal defence',
                'slug' => 'proposal_defence',
                'order' => 3,
                'requires_submission' => true,
                'submission_type' => ['file', 'ppt'],
                'submission_requires_approval' => false,
                'submission_approver_roles' => null,
                'requires_approval' => true,
                'required_approvers' => ['Supervisor'],
                'allow_defence_date' => true,
                'defence_type' => 'proposal',
                'defence_date_role' => 'Program Coordinator',
                'description' => 'Student uploads proposal document and PPT. Supervisor approves, then defence is scheduled.'
            ],
            [
                'name' => 'Progress Report 1',
                'slug' => 'progress_report_1',
                'order' => 4,
                'requires_submission' => true,
                'submission_type' => ['file', 'ppt'],
                'submission_requires_approval' => false,
                'submission_approver_roles' => null,
                'requires_approval' => true,
                'required_approvers' => ['Supervisor'],
                'allow_defence_date' => true,
                'defence_type' => 'progress_report_1',
                'defence_date_role' => 'Program Coordinator',
                'description' => 'First progress report document and PPT upload with supervisor validation and presentation.'
            ],
            [
                'name' => 'Progress Report 2',
                'slug' => 'progress_report_2',
                'order' => 5,
                'requires_submission' => true,
                'submission_type' => ['file', 'ppt'],
                'submission_requires_approval' => false,
                'submission_approver_roles' => null,
                'requires_approval' => true,
                'required_approvers' => ['Supervisor'],
                'allow_defence_date' => true,
                'defence_type' => 'progress_report_2',
                'defence_date_role' => 'Program Coordinator',
                'description' => 'Second progress report document upload and supervisor validation.'
            ],
            [
                'name' => 'Internal defence',
                'slug' => 'internal_defence',
                'order' => 6,
                'requires_submission' => true,
                'submission_type' => ['file', 'publications'], // Thesis document and publications
                'submission_requires_approval' => false,
                'submission_approver_roles' => null,
                'requires_approval' => true,
                'required_approvers' => ['Supervisor', 'Internal Examiner'],
                'allow_defence_date' => true,
                'defence_type' => 'internal',
                'defence_date_role' => 'Program Coordinator',
                'show_internal_examiner_assignment' => true,
                'description' => 'Student uploads thesis manuscript and publications. Admin or Program Coordinator assigns Internal Examiner and sets defence date. Post-defence, student uploads corrected thesis, which must be approved by the Internal Examiner to advance.'
            ],
            [
                'name' => 'Viva',
                'slug' => 'viva',
                'order' => 7,
                'requires_submission' => true,
                'submission_type' => ['file', 'publications'],
                'submission_requires_approval' => false,
                'submission_approver_roles' => null,
                'requires_approval' => true,
                'required_approvers' => ['Program Coordinator', 'External Examiner', 'Director'],
                'allow_defence_date' => true,
                'defence_type' => 'external',
                'defence_date_role' => 'Admin',
                'show_external_examiner_assignment' => true,
                'is_final_archival' => true,
                'description' => 'Student submits thesis manuscript and compulsory Scopus-indexed co-authored paper(s). Admin performs plagiarism audit, External Examiner is assigned, Admin schedules Viva defence, student uploads post-Viva corrections for Internal Examiner approval, and uploads final thesis for permanent repository archival.'
            ],
        ];

        // Delete templates that are not in the new list to ensure ONLY these exist
        $slugsToKeep = array_column($milestones, 'slug');
        MilestoneTemplate::whereNotIn('slug', $slugsToKeep)->delete();

        foreach ($milestones as $milestone) {
            MilestoneTemplate::updateOrCreate(
                ['slug' => $milestone['slug'], 'program_id' => null],
                $milestone
            );
        }
    }
}
