<?php

namespace Tests\Feature;

use App\Models\BlockedEnrollment;
use App\Models\Department;
use App\Models\Subject;
use App\Models\User;
use App\Services\GoogleIdTokenVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

class StudentModuleApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_view_dashboard(): void
    {
        $student = $this->createStudent();
        $this->createSubjectFor($student);
        Sanctum::actingAs($student);

        $this->getJson('/api/student/dashboard')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'stats' => [
                        'total_viewed',
                        'total_completed',
                        'avg_score',
                        'enrolled_subjects',
                    ],
                    'last_topic',
                    'next_topic',
                    'review_suggestion',
                    'recent_activity',
                ],
            ])
            ->assertJsonPath('data.stats.enrolled_subjects', 1);
    }

    public function test_student_can_list_and_show_enrolled_subjects(): void
    {
        $student = $this->createStudent();
        $subject = $this->createSubjectFor($student);
        $topicId = $this->createTopic($subject, unlocked: true);
        $this->createTopic($subject, unlocked: false);

        Sanctum::actingAs($student);

        $this->getJson('/api/student/subjects')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $subject->id)
            ->assertJsonPath('data.0.topic_count', 2)
            ->assertJsonPath('data.0.unlocked_topic_count', 1);

        $this->getJson("/api/student/subjects/{$subject->id}")
            ->assertOk()
            ->assertJsonPath('data.total_topics', 1)
            ->assertJsonPath('data.completed_count', 0)
            ->assertJsonPath('data.progress', 0);

        $this->assertDatabaseHas('syllabus', ['id' => $topicId]);
    }

    public function test_student_cannot_view_subject_of_another_profile_or_blocked(): void
    {
        $student = $this->createStudent();
        $other = $this->createStudent();
        $blockedSubject = $this->createSubjectFor($student);
        BlockedEnrollment::create([
            'student_id' => $student->id,
            'subject_id' => $blockedSubject->id,
            'blocked_by' => $student->id,
            'reason' => 'Irregular student',
        ]);
        $foreignSubject = $this->createSubjectFor($other, yearLevel: '4th Year');

        Sanctum::actingAs($student);

        $this->getJson('/api/student/subjects')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson("/api/student/subjects/{$blockedSubject->id}")->assertNotFound();
        $this->getJson("/api/student/subjects/{$foreignSubject->id}")->assertNotFound();
    }

    public function test_student_can_scan_valid_qr_and_records_view(): void
    {
        $student = $this->createStudent();
        $subject = $this->createSubjectFor($student);
        $topicId = $this->createTopic($subject, unlocked: true);
        $token = DB::table('qr_codes')->where('topic_id', $topicId)->value('token');

        Sanctum::actingAs($student);

        $this->postJson('/api/student/scan', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('data.id', $topicId)
            ->assertJsonPath('data.progress.status', 'viewed');

        $this->assertDatabaseHas('student_progress', [
            'student_id' => $student->id,
            'topic_id' => $topicId,
            'status' => 'viewed',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'student_id' => $student->id,
            'topic_id' => $topicId,
        ]);

        $this->postJson('/api/student/scan', ['token' => 'does-not-exist'])
            ->assertNotFound();
    }

    public function test_student_cannot_open_locked_topic_or_blocked_subject(): void
    {
        $student = $this->createStudent();
        $subject = $this->createSubjectFor($student);
        $lockedTopicId = $this->createTopic($subject, unlocked: false);

        Sanctum::actingAs($student);

        $this->postJson('/api/student/scan', [
            'token' => DB::table('qr_codes')->where('topic_id', $lockedTopicId)->value('token'),
        ])->assertForbidden();

        $unlockedTopicId = $this->createTopic($subject, unlocked: true);
        BlockedEnrollment::create([
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'blocked_by' => $student->id,
            'reason' => 'Blocked',
        ]);

        $this->getJson("/api/student/topics/{$unlockedTopicId}")->assertForbidden();
    }

    public function test_student_can_view_progress_and_instructors(): void
    {
        $student = $this->createStudent();
        $subject = $this->createSubjectFor($student);
        $topicId = $this->createTopic($subject, unlocked: true);

        DB::table('student_progress')->insert([
            'student_id' => $student->id,
            'topic_id' => $topicId,
            'status' => 'completed',
            'score' => 80,
        ]);

        Sanctum::actingAs($student);

        $this->getJson('/api/student/progress')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'completed')
            ->assertJsonPath('data.0.score', 80);

        $this->getJson('/api/student/instructors')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subjects.0.id', $subject->id);
    }

    public function test_student_can_view_instructor_consultation_slots(): void
    {
        $student = $this->createStudent();
        $subject = $this->createSubjectFor($student);
        $instructor = $subject->instructor;

        DB::table('availability')->insert([
            [
                'instructor_id' => $instructor->id,
                'date' => now()->addDay()->toDateString(),
                'start_time' => '09:00:00',
                'end_time' => '10:00:00',
                'note' => 'Room 101',
                'is_for_all' => true,
            ],
            [
                'instructor_id' => $instructor->id,
                'date' => now()->addDay()->toDateString(),
                'start_time' => '10:00:00',
                'end_time' => '11:00:00',
                'note' => 'Room 102',
                'is_for_all' => true,
            ],
        ]);

        Sanctum::actingAs($student);

        $this->getJson('/api/student/consultations')
            ->assertOk()
            ->assertJsonPath('data.0.id', $instructor->id);

        $this->getJson("/api/student/consultations/{$instructor->id}/slots")
            ->assertOk()
            ->assertJsonCount(2, 'data.slots')
            ->assertJsonCount(1, 'data.calendar');
    }

    public function test_quiz_generation_uses_uploaded_material_text(): void
    {
        config(['services.groq.key' => 'test-key']);

        Http::fake([
            '*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([[
                            'question' => 'Q1',
                            'choice_a' => 'A',
                            'choice_b' => 'B',
                            'choice_c' => 'C',
                            'choice_d' => 'D',
                            'correct_answer' => 'a',
                            'explanation' => 'Because A.',
                        ]]),
                    ],
                ]],
            ]),
        ]);

        $student = $this->createStudent();
        $subject = $this->createSubjectFor($student);
        $topicId = $this->createTopic($subject, unlocked: true);

        DB::table('materials')->insert([
            'topic_id' => $topicId,
            'type' => 'pdf',
            'label' => 'Chapter 1',
            'file_path' => 'materials/1/chapter1.pdf',
            'text_content' => 'UNIQUE_MATERIAL_PHRASE about subnetting.',
        ]);

        Sanctum::actingAs($student);

        $this->postJson('/api/student/quizzes/generate', [
            'topic_id' => $topicId,
            'count' => 3,
        ])->assertCreated();

        Http::assertSent(function ($request): bool {
            $content = $request->data()['messages'][0]['content'] ?? '';

            return str_contains((string) $content, 'UNIQUE_MATERIAL_PHRASE');
        });
    }

    public function test_student_can_generate_and_submit_quiz(): void
    {
        config(['services.groq.key' => 'test-key']);

        Http::fake([
            '*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode(array_map(fn ($i): array => [
                            'question' => "Question {$i}",
                            'choice_a' => 'A',
                            'choice_b' => 'B',
                            'choice_c' => 'C',
                            'choice_d' => 'D',
                            'correct_answer' => 'a',
                            'explanation' => 'Because A.',
                        ], range(1, 3))),
                    ],
                ]],
            ]),
        ]);

        $student = $this->createStudent();
        $subject = $this->createSubjectFor($student);
        $topicId = $this->createTopic($subject, unlocked: true);
        Sanctum::actingAs($student);

        $generated = $this->postJson('/api/student/quizzes/generate', [
            'topic_id' => $topicId,
            'type' => 'mcq',
            'difficulty' => 'easy',
            'count' => 3,
        ])->assertCreated()
            ->assertJsonCount(3, 'data.questions');

        $answers = [];
        foreach ($generated->json('data.questions') as $question) {
            $answers[$question['id']] = 'a';
        }

        $this->postJson('/api/student/quizzes/submit', [
            'topic_id' => $topicId,
            'answers' => $answers,
            'type' => 'mcq',
            'difficulty' => 'easy',
        ])->assertOk()
            ->assertJsonPath('data.score', 100)
            ->assertJsonPath('data.correct', 3)
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.completed', false);

        $this->assertDatabaseHas('student_progress', [
            'student_id' => $student->id,
            'topic_id' => $topicId,
            'status' => 'viewed',
            'score' => 100,
        ]);

        $this->getJson('/api/student/quizzes/attempts?topic_id='.$topicId)
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_student_can_download_material_for_unlocked_enrolled_topic(): void
    {
        config(['filesystems.uploads_disk' => 'local']);
        Storage::fake('local');

        $student = $this->createStudent();
        $subject = $this->createSubjectFor($student);
        $topicId = $this->createTopic($subject, unlocked: true);

        Storage::disk('local')->put('materials/'.$topicId.'/notes.pdf', 'fake-pdf-content');
        $materialId = DB::table('materials')->insertGetId([
            'topic_id' => $topicId,
            'type' => 'pdf',
            'label' => 'Chapter 1',
            'file_path' => 'materials/'.$topicId.'/notes.pdf',
            'original_name' => 'chapter1.pdf',
        ]);

        Sanctum::actingAs($student);

        $this->get('/api/student/topics/'.$topicId.'/materials/'.$materialId.'/download')
            ->assertOk()
            ->assertDownload('chapter1.pdf');
    }

    public function test_student_cannot_download_material_for_locked_or_blocked_topic(): void
    {
        config(['filesystems.uploads_disk' => 'local']);
        Storage::fake('local');

        $student = $this->createStudent();
        $subject = $this->createSubjectFor($student);
        $lockedTopicId = $this->createTopic($subject, unlocked: false);

        Storage::disk('local')->put('materials/x/notes.pdf', 'content');
        $lockedMaterialId = DB::table('materials')->insertGetId([
            'topic_id' => $lockedTopicId,
            'type' => 'pdf',
            'label' => 'Locked notes',
            'file_path' => 'materials/x/notes.pdf',
        ]);

        Sanctum::actingAs($student);

        $this->getJson('/api/student/topics/'.$lockedTopicId.'/materials/'.$lockedMaterialId.'/download')
            ->assertForbidden();

        $unlockedTopicId = $this->createTopic($subject, unlocked: true);
        $unlockedMaterialId = DB::table('materials')->insertGetId([
            'topic_id' => $unlockedTopicId,
            'type' => 'pdf',
            'label' => 'Open notes',
            'file_path' => 'materials/x/notes.pdf',
        ]);
        BlockedEnrollment::create([
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'blocked_by' => $student->id,
            'reason' => 'Blocked',
        ]);

        $this->getJson('/api/student/topics/'.$unlockedTopicId.'/materials/'.$unlockedMaterialId.'/download')
            ->assertForbidden();
    }

    public function test_student_cannot_download_material_for_another_departments_subject(): void
    {
        config(['filesystems.uploads_disk' => 'local']);
        Storage::fake('local');

        $student = $this->createStudent();
        $foreign = $this->createStudent();
        $foreignSubject = $this->createSubjectFor($foreign, yearLevel: '4th Year');
        $topicId = $this->createTopic($foreignSubject, unlocked: true);

        Storage::disk('local')->put('materials/y/notes.pdf', 'content');
        $materialId = DB::table('materials')->insertGetId([
            'topic_id' => $topicId,
            'type' => 'pdf',
            'label' => 'Foreign notes',
            'file_path' => 'materials/y/notes.pdf',
        ]);

        Sanctum::actingAs($student);

        $this->getJson('/api/student/topics/'.$topicId.'/materials/'.$materialId.'/download')
            ->assertForbidden();
    }

    public function test_quiz_generation_fails_gracefully_without_api_key(): void
    {
        config(['services.groq.key' => null]);

        $student = $this->createStudent();
        $subject = $this->createSubjectFor($student);
        $topicId = $this->createTopic($subject, unlocked: true);
        Sanctum::actingAs($student);

        $this->postJson('/api/student/quizzes/generate', [
            'topic_id' => $topicId,
        ])->assertStatus(502);
    }

    public function test_active_student_can_sign_in_with_google(): void
    {
        $student = $this->createStudent();

        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock) use ($student): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('student-google-token')
                    ->andReturn([
                        'sub' => 'student-google-subject',
                        'email' => $student->email,
                        'email_verified' => true,
                    ]);
            },
        );

        $response = $this->postJson('/api/student/auth/google', [
            'id_token' => 'student-google-token',
        ])->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.id', $student->id)
            ->assertJsonPath('user.role', 'student')
            ->assertJsonPath('user.student_id', $student->student_id)
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('user.google_id');

        $this->assertDatabaseHas('users', [
            'id' => $student->id,
            'google_id' => 'student-google-subject',
        ]);

        $this->withToken($response->json('token'))
            ->getJson('/api/student/dashboard')
            ->assertOk();
    }

    public function test_archived_or_unprovisioned_google_accounts_are_rejected(): void
    {
        $archived = $this->createStudent();
        $archived->is_archived = true;
        $archived->save();

        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock) use ($archived): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->andReturn([
                        'sub' => 'archived-student-subject',
                        'email' => $archived->email,
                        'email_verified' => true,
                    ]);
            },
        );

        $this->postJson('/api/student/auth/google', [
            'id_token' => 'archived-student-token',
        ])->assertForbidden();
    }

    public function test_only_active_non_archived_students_can_access_student_routes(): void
    {
        $this->getJson('/api/student/dashboard')->assertUnauthorized();

        Sanctum::actingAs($this->createUser('instructor'));
        $this->getJson('/api/student/dashboard')->assertForbidden();

        $archived = $this->createStudent();
        $archived->is_archived = true;
        $archived->save();
        Sanctum::actingAs($archived);
        $this->getJson('/api/student/dashboard')->assertForbidden();
    }

    private function createStudent(): User
    {
        $department = Department::firstOrCreate(
            ['department_code' => 'IT'],
            ['department_name' => 'Information Technology'],
        );

        $student = new User;
        $student->student_id = (string) fake()->unique()->numerify('##########');
        $student->first_name = 'Test';
        $student->last_name = 'Student';
        $student->email = fake()->unique()->safeEmail();
        $student->password = null;
        $student->role = 'student';
        $student->status = 'active';
        $student->department_id = $department->id;
        $student->year_level = '1st Year';
        $student->section = 'A';
        $student->school_year = '2024-2025';
        $student->save();

        return $student;
    }

    private function createUser(string $role): User
    {
        $user = new User;
        $user->first_name = 'Test';
        $user->last_name = 'User';
        $user->email = fake()->unique()->safeEmail();
        $user->password = Hash::make('Password123!');
        $user->role = $role;
        $user->status = 'active';
        $user->save();

        return $user;
    }

    private function createSubjectFor(User $student, ?string $yearLevel = null): Subject
    {
        $instructor = $this->createUser('instructor');

        return Subject::create([
            'subject_code' => fake()->unique()->lexify('???101'),
            'subject_name' => fake()->unique()->words(3, true),
            'department_id' => $student->department_id,
            'year_level' => $yearLevel ?? $student->year_level,
            'section' => $student->section,
            'semester' => '1st Semester',
            'units' => 3,
            'instructor_id' => $instructor->id,
            'school_year' => $student->school_year,
        ]);
    }

    private function createTopic(Subject $subject, bool $unlocked): int
    {
        $topicId = DB::table('syllabus')->insertGetId([
            'subject_id' => $subject->id,
            'week_number' => 1,
            'topic_title' => fake()->sentence(3),
            'summary' => 'Topic summary content.',
            'is_locked' => ! $unlocked,
        ]);

        DB::table('qr_codes')->insert([
            'topic_id' => $topicId,
            'token' => fake()->unique()->bothify('??##########'),
        ]);

        return $topicId;
    }
}
