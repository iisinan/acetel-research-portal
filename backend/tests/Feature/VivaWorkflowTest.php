<?php

namespace Tests\Feature;

use App\Models\Cohort;
use App\Models\CoordinatorProfile;
use App\Models\DefenceEvent;
use App\Models\Evaluation;
use App\Models\ExaminerAssignment;
use App\Models\ExternalExaminerProfile;
use App\Models\InternalExaminerProfile;
use App\Models\Level;
use App\Models\MilestoneTemplate;
use App\Models\PanelMember;
use App\Models\Program;
use App\Models\StudentMilestone;
use App\Models\StudentProfile;
use App\Models\Submission;
use App\Models\SupervisionAssignment;
use App\Models\SupervisorProfile;
use App\Models\ThesisProject;
use App\Models\User;
use App\Services\MilestoneWorkflowService;
use App\Services\ScopusVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class VivaWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Cohort $cohort;
    private Level $mscLevel;
    private Level $phdLevel;
    private Program $mscProg;
    private Program $progA;
    private Program $progB;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        Mail::fake();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $this->cohort = Cohort::create([
            'name' => '2026/2027 Cohort',
            'code' => '2026-VIVA',
            'intake_year' => 2026,
            'status' => 'active',
            'start_date' => now()->subMonths(3),
            'end_date' => now()->addYear(),
        ]);

        $this->mscLevel = Level::firstOrCreate(['name' => 'MSc']);
        $this->phdLevel = Level::firstOrCreate(['name' => 'PhD']);

        $this->mscProg = Program::create([
            'name' => 'Data Science Masters',
            'code' => 'DSM-' . substr(uniqid(), -3),
            'degree_type' => 'MSc',
            'serial_number' => '40',
        ]);

        $this->progA = Program::create([
            'name' => 'Artificial Intelligence Viva',
            'code' => 'AIV-' . substr(uniqid(), -3),
            'degree_type' => 'PhD',
            'serial_number' => '41',
        ]);

        $this->progB = Program::create([
            'name' => 'Cybersecurity Viva',
            'code' => 'CYV-' . substr(uniqid(), -3),
            'degree_type' => 'PhD',
            'serial_number' => '42',
        ]);

        $this->admin = User::factory()->create(['name' => 'Viva Admin']);
        $this->admin->assignRole('Admin');
    }

    private function makeCandidateAtViva(Level $level, Program $program, array $supervisorNames = ['Prof. Alice One']): array
    {
        $studentUser = User::factory()->create(['name' => 'Candidate ' . $level->name]);
        $studentUser->assignRole('Student');

        $studentProfile = StudentProfile::create([
            'user_id' => $studentUser->id,
            'program_id' => $program->id,
            'level_id' => $level->id,
            'cohort_id' => $this->cohort->id,
            'student_id_number' => 'ACE/' . $level->name . '/' . rand(100, 999),
            'enrollment_date' => now()->subYear(),
        ]);

        $thesis = ThesisProject::create([
            'student_profile_id' => $studentProfile->id,
            'title' => 'AI Optimization Thesis (' . $level->name . ')',
            'abstract' => 'Initial draft abstract.',
            'status' => 'internal_passed',
            'start_date' => now()->subMonths(8),
        ]);

        $supervisors = [];
        foreach ($supervisorNames as $idx => $supName) {
            $supUser = User::factory()->create(['name' => $supName]);
            $supUser->assignRole('Supervisor');
            $supProfile = SupervisorProfile::create([
                'user_id' => $supUser->id,
                'program_id' => $program->id,
                'department' => 'Computer Science',
                'max_load' => 10,
                'current_load' => 1,
                'active' => true,
            ]);
            SupervisionAssignment::create([
                'thesis_project_id' => $thesis->id,
                'supervisor_profile_id' => $supProfile->id,
                'role' => $idx === 0 ? 'primary' : 'co_supervisor',
                'status' => 'active',
                'assigned_at' => now()->subMonths(6),
            ]);
            $supervisors[] = $supProfile;
        }

        $ieUser = User::factory()->create(['name' => 'Dr. Internal Examiner']);
        $ieUser->assignRole('Internal Examiner');
        $ieProfile = InternalExaminerProfile::create([
            'user_id' => $ieUser->id,
            'program_id' => $program->id,
            'department' => 'Computer Science',
            'active' => true,
        ]);
        $thesis->update(['internal_examiner_profile_id' => $ieProfile->id]);
        ExaminerAssignment::create([
            'thesis_project_id' => $thesis->id,
            'examiner_id' => $ieUser->id,
            'type' => 'internal_examiner',
            'assigned_by' => $this->admin->id,
            'active' => true,
        ]);

        $thesis->syncMilestones();

        $milestones = StudentMilestone::where('thesis_project_id', $thesis->id)
            ->with('template')
            ->get()
            ->sortBy(fn ($m) => $m->template?->order ?? 99);

        $viva = null;
        foreach ($milestones as $m) {
            if (($m->template?->slug ?? '') === 'viva') {
                $m->update(['status' => 'in_progress', 'unlocked_at' => now()]);
                $viva = $m->fresh();
            } else {
                $m->update(['status' => 'approved', 'approved_at' => now()]);
            }
        }

        return [$studentUser, $thesis->fresh(), $viva, $supervisors, $ieUser];
    }

    private function fakeScopusDoiResponses(array $doiConfigs): void
    {
        Http::fake(function ($request) use ($doiConfigs) {
            $url = $request->url();

            foreach ($doiConfigs as $doi => $cfg) {
                $encodedDoi = urlencode($doi);
                if (str_contains($url, 'api.elsevier.com/content/abstract/doi/')) {
                    if (str_contains($url, $doi) || str_contains($url, $encodedDoi)) {
                        if ($cfg['scopus']) {
                            return Http::response([
                                'abstracts-retrieval-response' => [
                                    'coredata' => [
                                        'eid' => '2-s2.0-' . substr(md5($doi), 0, 11),
                                        'dc:title' => $cfg['title'] ?? 'Scopus Research Article',
                                        'prism:publicationName' => $cfg['journal'] ?? 'Future Generation Computer Systems',
                                    ],
                                ],
                            ], 200);
                        }

                        return Http::response([], 404);
                    }
                }

                if (str_contains($url, 'api.crossref.org/works/' . $doi) || str_contains($url, 'api.crossref.org/works/' . $encodedDoi)) {
                    $authors = collect($cfg['authors'])->map(function ($name) {
                        $parts = explode(' ', trim($name));
                        $family = array_pop($parts);
                        $given = implode(' ', $parts);
                        return ['given' => $given, 'family' => $family];
                    })->all();

                    return Http::response([
                        'message' => [
                            'title' => [$cfg['title'] ?? 'Scopus Research Article'],
                            'container-title' => [$cfg['journal'] ?? 'Future Generation Computer Systems'],
                            'ISSN' => [$cfg['issn'] ?? '0167-739X'],
                            'author' => $authors,
                            'URL' => "https://doi.org/{$doi}",
                        ],
                    ], 200);
                }
            }

            return Http::response([], 404);
        });
    }

    #[Test]
    public function viva_template_rules_and_all_supervisors_scopus_verification_work(): void
    {
        $vivaTemplate = MilestoneTemplate::where('slug', 'viva')->firstOrFail();
        $this->assertFalse((bool) $vivaTemplate->submission_requires_approval);
        $this->assertEquals('Admin', $vivaTemplate->defence_date_role);
        $this->assertTrue((bool) $vivaTemplate->show_external_examiner_assignment);

        $doiOneSup = '10.1016/j.future.2026.0001';
        $doiBothSups = '10.1016/j.future.2026.0002';

        $this->fakeScopusDoiResponses([
            $doiOneSup => [
                'title' => 'Single Supervisor Paper',
                'authors' => ['John Candidate', 'Alice One'],
                'scopus' => true,
            ],
            $doiBothSups => [
                'title' => 'All Supervisors Paper',
                'authors' => ['John Candidate', 'Alice One', 'Bob Two'],
                'scopus' => true,
            ],
        ]);

        $service = app(ScopusVerificationService::class);
        $supNames = ['Prof. Alice One', 'Dr. Bob Two'];

        $partialRes = $service->verify($doiOneSup, $supNames);
        $this->assertTrue($partialRes['valid']);
        $this->assertTrue($partialRes['is_scopus_indexed']);
        $this->assertFalse($partialRes['has_all_supervisors']);
        $this->assertFalse($partialRes['has_supervisor_coauthor']);
        $this->assertEquals(['Dr. Bob Two'], $partialRes['missing_supervisors']);

        $fullRes = $service->verify($doiBothSups, $supNames);
        $this->assertTrue($fullRes['valid']);
        $this->assertTrue($fullRes['is_scopus_indexed']);
        $this->assertTrue($fullRes['has_all_supervisors']);
        $this->assertTrue($fullRes['has_supervisor_coauthor']);
        $this->assertEmpty($fullRes['missing_supervisors']);

        // Live AJAX verify-doi endpoint also returns has_all_supervisors & missing_supervisors for multi-supervisor candidate
        [$studentUser, , $viva] = $this->makeCandidateAtViva($this->phdLevel, $this->progA, ['Prof. Alice One', 'Dr. Bob Two']);
        $this->actingAs($studentUser)
            ->getJson(route('publications.verify_doi', ['doi' => $doiOneSup, 'milestone_id' => $viva->id]))
            ->assertOk()
            ->assertJson([
                'valid' => true,
                'is_scopus_indexed' => true,
                'has_all_supervisors' => false,
                'has_supervisor_coauthor' => false,
                'missing_supervisors' => ['Dr. Bob Two'],
            ]);

        $this->actingAs($studentUser)
            ->getJson(route('publications.verify_doi', ['doi' => $doiBothSups, 'milestone_id' => $viva->id]))
            ->assertOk()
            ->assertJson([
                'valid' => true,
                'is_scopus_indexed' => true,
                'has_all_supervisors' => true,
                'has_supervisor_coauthor' => true,
                'missing_supervisors' => [],
            ]);
    }

    #[Test]
    public function msc_requires_one_and_phd_requires_two_compulsory_scopus_publications_with_all_supervisors(): void
    {
        $doiValid1 = '10.1016/j.future.2026.1001';
        $doiValid2 = '10.1016/j.future.2026.1002';
        $doiMissingSup = '10.1016/j.future.2026.1003';
        $doiNonScopus = '10.9999/non.scopus.1004';

        $this->fakeScopusDoiResponses([
            $doiValid1 => [
                'title' => 'Valid Scopus Paper 1',
                'authors' => ['Student A', 'Alice One', 'Bob Two'],
                'scopus' => true,
            ],
            $doiValid2 => [
                'title' => 'Valid Scopus Paper 2',
                'authors' => ['Student A', 'Alice One', 'Bob Two'],
                'scopus' => true,
            ],
            $doiMissingSup => [
                'title' => 'Missing Co-Supervisor Paper',
                'authors' => ['Student A', 'Alice One'],
                'scopus' => true,
            ],
            $doiNonScopus => [
                'title' => 'Unindexed Preprint',
                'authors' => ['Student A', 'Alice One', 'Bob Two'],
                'scopus' => false,
                'journal' => 'Personal Blog',
                'issn' => '0000-0000',
            ],
        ]);

        // MSc Candidate
        [$mscUser, , $mscViva] = $this->makeCandidateAtViva($this->mscLevel, $this->mscProg, ['Prof. Alice One', 'Dr. Bob Two']);

        // Fail: missing compulsory paper
        $this->actingAs($mscUser)->post(route('milestones.store', $mscViva), [
            'file' => UploadedFile::fake()->create('viva_draft.pdf', 1200, 'application/pdf'),
        ])->assertSessionHasErrors();

        // Fail: missing 2nd supervisor on paper
        $this->actingAs($mscUser)->post(route('milestones.store', $mscViva), [
            'file' => UploadedFile::fake()->create('viva_draft.pdf', 1200, 'application/pdf'),
            'publications' => [
                [
                    'title' => 'Missing Sup Paper',
                    'doi' => $doiMissingSup,
                    'file' => UploadedFile::fake()->create('paper1.pdf', 500, 'application/pdf'),
                ],
            ],
        ])->assertSessionHasErrors('publications');

        // Fail: non-Scopus paper
        $this->actingAs($mscUser)->post(route('milestones.store', $mscViva), [
            'file' => UploadedFile::fake()->create('viva_draft.pdf', 1200, 'application/pdf'),
            'publications' => [
                [
                    'title' => 'Non Scopus Paper',
                    'doi' => $doiNonScopus,
                    'file' => UploadedFile::fake()->create('paper_ns.pdf', 500, 'application/pdf'),
                ],
            ],
        ])->assertSessionHasErrors('publications');

        // Pass: MSc with 1 compliant Scopus paper
        $this->actingAs($mscUser)->post(route('milestones.store', $mscViva), [
            'file' => UploadedFile::fake()->create('viva_draft.pdf', 1200, 'application/pdf'),
            'publications' => [
                [
                    'title' => 'Valid Scopus Paper 1',
                    'doi' => $doiValid1,
                    'file' => UploadedFile::fake()->create('paper1.pdf', 500, 'application/pdf'),
                ],
            ],
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('submissions', [
            'student_milestone_id' => $mscViva->id,
            'type' => 'publication',
            'doi' => $doiValid1,
            'is_scopus_indexed' => 1,
            'has_supervisor_coauthor' => 1,
        ]);

        // Admin received notification of Viva submission
        $this->assertDatabaseHas('inbox_message_recipients', [
            'user_id' => $this->admin->id,
        ]);

        // PhD Candidate requires 2 Scopus papers
        [$phdUser, , $phdViva] = $this->makeCandidateAtViva($this->phdLevel, $this->progB, ['Prof. Alice One', 'Dr. Bob Two']);

        // Fail: PhD with only 1 paper
        $this->actingAs($phdUser)->post(route('milestones.store', $phdViva), [
            'file' => UploadedFile::fake()->create('phd_viva.pdf', 1500, 'application/pdf'),
            'publications' => [
                [
                    'title' => 'Valid Scopus Paper 1',
                    'doi' => $doiValid1,
                    'file' => UploadedFile::fake()->create('p1.pdf', 400, 'application/pdf'),
                ],
            ],
        ])->assertSessionHasErrors('publications');

        // Fail: PhD with duplicate DOI
        $this->actingAs($phdUser)->post(route('milestones.store', $phdViva), [
            'file' => UploadedFile::fake()->create('phd_viva.pdf', 1500, 'application/pdf'),
            'publications' => [
                ['title' => 'Dup 1', 'doi' => $doiValid1, 'file' => UploadedFile::fake()->create('p1.pdf', 400, 'application/pdf')],
                ['title' => 'Dup 2', 'doi' => $doiValid1, 'file' => UploadedFile::fake()->create('p2.pdf', 400, 'application/pdf')],
            ],
        ])->assertSessionHasErrors('publications');

        // Pass: PhD with 2 distinct compliant Scopus papers
        $this->actingAs($phdUser)->post(route('milestones.store', $phdViva), [
            'file' => UploadedFile::fake()->create('phd_viva.pdf', 1500, 'application/pdf'),
            'publications' => [
                ['title' => 'Valid Scopus Paper 1', 'doi' => $doiValid1, 'file' => UploadedFile::fake()->create('p1.pdf', 400, 'application/pdf')],
                ['title' => 'Valid Scopus Paper 2', 'doi' => $doiValid2, 'file' => UploadedFile::fake()->create('p2.pdf', 400, 'application/pdf')],
            ],
        ])->assertSessionHas('success');
    }

    #[Test]
    public function full_end_to_end_viva_workflow_through_final_archival_and_repository_publication(): void
    {
        $doi1 = '10.1016/j.future.2026.7701';
        $doi2 = '10.1016/j.future.2026.7702';

        $this->fakeScopusDoiResponses([
            $doi1 => [
                'title' => 'Federated Learning for Clinical Data',
                'authors' => ['Candidate PhD', 'Alice One'],
                'scopus' => true,
            ],
            $doi2 => [
                'title' => 'Privacy Guarantees in Clinical Networks',
                'authors' => ['Candidate PhD', 'Alice One'],
                'scopus' => true,
            ],
        ]);

        [$studentUser, $thesis, $viva, $supervisors, $ieUser] = $this->makeCandidateAtViva($this->phdLevel, $this->progA, ['Prof. Alice One']);

        // Coordinator A (in progA) & Coordinator B (in progB)
        $coordAUser = User::factory()->create(['name' => 'Coord A']);
        $coordAUser->assignRole('Program Coordinator');
        CoordinatorProfile::create(['user_id' => $coordAUser->id, 'program_id' => $this->progA->id]);

        $coordBUser = User::factory()->create(['name' => 'Coord B']);
        $coordBUser->assignRole('Program Coordinator');
        CoordinatorProfile::create(['user_id' => $coordBUser->id, 'program_id' => $this->progB->id]);

        $extUser = User::factory()->create(['name' => 'Prof. External Assessor']);
        $extUser->assignRole('External Examiner');
        $extProfile = ExternalExaminerProfile::create([
            'user_id' => $extUser->id,
            'program_id' => $this->progA->id,
            'institution' => 'MIT',
            'active' => true,
        ]);

        // 1. Student uploads Viva draft + 2 compulsory Scopus papers
        $this->actingAs($studentUser)->post(route('milestones.store', $viva), [
            'file' => UploadedFile::fake()->create('viva_thesis_draft.pdf', 2000, 'application/pdf'),
            'publications' => [
                ['title' => 'Federated Learning for Clinical Data', 'doi' => $doi1, 'file' => UploadedFile::fake()->create('pub1.pdf', 600, 'application/pdf')],
                ['title' => 'Privacy Guarantees in Clinical Networks', 'doi' => $doi2, 'file' => UploadedFile::fake()->create('pub2.pdf', 600, 'application/pdf')],
            ],
        ])->assertSessionHas('success');

        // 2. Scheduling before plagiarism + external examiner is blocked
        $this->actingAs($this->admin)->postJson(route('milestones.set_defence_date', $viva), [
            'defence_date' => now()->addDays(5)->toDateString(),
        ])->assertStatus(422);

        // 3. Admin uploads plagiarism check report
        $this->actingAs($this->admin)->post(route('milestones.upload_plagiarism', $viva), [
            'similarity_score' => 9.4,
            'plagiarism_report' => UploadedFile::fake()->create('viva_plagiarism.pdf', 300, 'application/pdf'),
        ])->assertSessionHas('success');

        $plagiarismSub = Submission::where('student_milestone_id', $viva->id)
            ->where('type', 'plagiarism_report')
            ->firstOrFail();

        // Still blocked without External Examiner
        $this->actingAs($this->admin)->postJson(route('milestones.set_defence_date', $viva), [
            'defence_date' => now()->addDays(5)->toDateString(),
        ])->assertStatus(422);

        // 4. Out-of-scope Coordinator B forbidden; in-scope Coordinator A succeeds assigning External Examiner
        $this->actingAs($coordBUser)->post(route('theses.assign_external_examiner', $thesis), [
            'external_examiner_profile_id' => $extProfile->id,
        ])->assertForbidden();

        $this->actingAs($coordAUser)->post(route('theses.assign_external_examiner', $thesis), [
            'external_examiner_profile_id' => $extProfile->id,
        ])->assertSessionHas('success');

        // Non-Admin cannot schedule Viva
        $this->actingAs($coordAUser)->postJson(route('milestones.set_defence_date', $viva), [
            'defence_date' => now()->addDays(5)->toDateString(),
        ])->assertForbidden();

        // 5. Admin schedules Viva
        $this->actingAs($this->admin)->postJson(route('milestones.set_defence_date', $viva), [
            'defence_date' => now()->addDays(5)->toDateString(),
            'defence_time' => '10:00',
            'meeting_link' => 'https://zoom.us/j/viva-room',
        ])->assertOk()->assertJson(['success' => true]);

        $vivaEvent = DefenceEvent::where('thesis_project_id', $thesis->id)
            ->where('type', 'external')
            ->firstOrFail();

        // Advance clock past presentation end so pending evaluation opens for External Examiner
        $viva->fresh()->update(['defence_date' => now()->subDay()->toDateString()]);
        $vivaEvent->update([
            'schedule_start' => now()->subHours(4),
            'schedule_end' => now()->subHours(2),
        ]);

        $pending = DefenceEvent::pendingEvaluationsForUser($extUser);
        $this->assertTrue($pending->contains('id', $vivaEvent->id));

        // 6. External Examiner records passing evaluation via HTTP endpoint
        $this->actingAs($extUser)->post(route('evaluations.store', $vivaEvent), [
            'verdict' => 'pass',
            'comments' => 'Strong defence with minor formatting edits required.',
        ])->assertRedirect();

        // 7. Admin concludes Viva presentation -> enters Post-Viva Corrections (does NOT complete thesis)
        $this->actingAs($this->admin)->postJson(route('milestones.end_presentation', $viva))
            ->assertOk()
            ->assertJson(['success' => true]);

        $viva->refresh();
        $thesis->refresh();
        $workflow = app(MilestoneWorkflowService::class);

        $this->assertEquals('awaiting_post_viva_corrections', $workflow->getVivaStage($viva));
        $this->assertTrue($workflow->isPostDefencePhase($viva));
        $this->assertNotEquals('approved', $viva->status);
        $this->assertNotEquals('completed', $thesis->status);

        // 8. Student uploads Post-Viva corrected thesis; Internal Examiner requests revision once, student re-uploads, IE approves
        $this->actingAs($studentUser)->post(route('milestones.store', $viva), [
            'file' => UploadedFile::fake()->create('post_viva_v1.pdf', 1800, 'application/pdf'),
        ])->assertSessionHas('success');

        $this->actingAs($ieUser)->post(route('milestones.reject_upload', $viva), [
            'remarks' => 'Please fix figure 4 numbering on page 32.',
        ])->assertSessionHas('success');

        $this->actingAs($studentUser)->post(route('milestones.store', $viva), [
            'file' => UploadedFile::fake()->create('post_viva_v2.pdf', 1850, 'application/pdf'),
        ])->assertSessionHas('success');

        // Internal Examiner approves Post-Viva corrections -> unlocks Final Thesis archival upload
        $this->actingAs($ieUser)->post(route('milestones.accept_upload', $viva), [
            'remarks' => 'All corrections verified. Proceed to Final Thesis archival upload.',
        ])->assertSessionHas('success');

        $viva->refresh();
        $this->assertTrue((bool) $viva->viva_final_upload_unlocked);
        $this->assertEquals('awaiting_final_upload', $workflow->getVivaStage($viva));
        $this->assertNotEquals('approved', $viva->status);

        // 9. Student uploads Final Thesis Version + Metadata -> completes Viva & permanently archives
        $this->actingAs($studentUser)->post(route('milestones.store', $viva), [
            'title' => 'Final Published Archival Thesis Title',
            'abstract' => 'This permanent archival abstract summarizes clinical federated learning breakthroughs.',
            'keywords' => 'Federated Learning, Healthcare AI, Privacy',
            'file' => UploadedFile::fake()->create('final_bound_thesis.pdf', 2500, 'application/pdf'),
        ])->assertSessionHas('success');

        $viva->refresh();
        $thesis->refresh();

        $this->assertEquals('approved', $viva->status);
        $this->assertEquals('completed', $thesis->status);
        $this->assertEquals('Final Published Archival Thesis Title', $thesis->title);
        $this->assertEquals('This permanent archival abstract summarizes clinical federated learning breakthroughs.', $thesis->abstract);

        // Active supervisor assignments ended & load decremented
        $this->assertEquals(0, $thesis->assignments()->where('status', 'active')->count());
        $this->assertEquals(0, $supervisors[0]->fresh()->current_load);

        $finalCopy = $thesis->library_copy;
        $this->assertNotNull($finalCopy);
        $this->assertEquals('final_thesis', $finalCopy->type);
        $this->assertCount(2, $thesis->published_papers);

        // 10. ACETEL Scholar & Digital Repository pages display Final Thesis + Published Papers
        $this->get(route('repository.index', ['search' => 'Federated Learning for Clinical Data']))
            ->assertOk()
            ->assertSee('Final Published Archival Thesis Title')
            ->assertSee('Federated Learning for Clinical Data')
            ->assertSee('Privacy Guarantees in Clinical Networks')
            ->assertSee('DOI: ' . $doi1);

        $this->get(route('repository.show', $thesis))
            ->assertOk()
            ->assertSee('Official Final Thesis Copy')
            ->assertSee('Final Published Archival Thesis Title')
            ->assertSee('Federated Learning for Clinical Data')
            ->assertSee('Privacy Guarantees in Clinical Networks')
            ->assertSee('Candidate PhD, Alice One')
            ->assertSee('DOI: ' . $doi1);

        // Public repository viewer serves Final Thesis & Published Papers, but blocks Plagiarism Report
        $this->get(route('repository.submissions.view', $finalCopy))->assertOk();
        $this->get(route('repository.submissions.view', $thesis->published_papers->first()))->assertOk();
        $this->get(route('repository.submissions.view', $plagiarismSub))->assertForbidden();
    }

    #[Test]
    public function viva_fail_outcome_resets_viva_for_repeat(): void
    {
        $doi = '10.1016/j.future.2026.8801';
        $this->fakeScopusDoiResponses([
            $doi => ['title' => 'Valid Paper', 'authors' => ['Cand', 'Alice One'], 'scopus' => true],
        ]);

        [$studentUser, $thesis, $viva] = $this->makeCandidateAtViva($this->mscLevel, $this->mscProg, ['Prof. Alice One']);

        $extUser = User::factory()->create(['name' => 'Strict External Examiner']);
        $extUser->assignRole('External Examiner');
        $extProfile = ExternalExaminerProfile::create([
            'user_id' => $extUser->id,
            'program_id' => $this->progA->id,
            'institution' => 'Oxford',
            'active' => true,
        ]);

        $this->actingAs($studentUser)->post(route('milestones.store', $viva), [
            'file' => UploadedFile::fake()->create('viva.pdf', 1000, 'application/pdf'),
            'publications' => [
                ['title' => 'Valid Paper', 'doi' => $doi, 'file' => UploadedFile::fake()->create('p.pdf', 400, 'application/pdf')],
            ],
        ])->assertSessionHas('success');

        $this->actingAs($this->admin)->post(route('milestones.upload_plagiarism', $viva), [
            'similarity_score' => 11,
            'plagiarism_report' => UploadedFile::fake()->create('plag.pdf', 200, 'application/pdf'),
        ])->assertSessionHas('success');

        $this->actingAs($this->admin)->post(route('theses.assign_external_examiner', $thesis), [
            'external_examiner_profile_id' => $extProfile->id,
        ])->assertSessionHas('success');

        $this->actingAs($this->admin)->postJson(route('milestones.set_defence_date', $viva), [
            'defence_date' => now()->addDays(3)->toDateString(),
        ])->assertOk();

        $event = DefenceEvent::where('thesis_project_id', $thesis->id)->where('type', 'external')->firstOrFail();

        Evaluation::create([
            'defence_event_id' => $event->id,
            'evaluator_id' => $extUser->id,
            'score' => ['total' => 38, 'verdict' => 'fail'],
            'recommendation' => 'reject',
            'comments' => 'Major conceptual flaws require repeat Viva.',
            'submitted_at' => now(),
        ]);

        $this->actingAs($this->admin)->postJson(route('milestones.end_presentation', $viva))
            ->assertOk()
            ->assertJson(['success' => false, 'repeated' => true]);

        $viva->refresh();
        $this->assertEquals('revision_required', $viva->status);
        $this->assertNull($viva->defence_date);
        $this->assertFalse((bool) $viva->viva_final_upload_unlocked);
        $this->assertDatabaseHas('submissions', [
            'student_milestone_id' => $viva->id,
            'type' => 'publication',
            'doi' => $doi,
        ]);
    }
}
