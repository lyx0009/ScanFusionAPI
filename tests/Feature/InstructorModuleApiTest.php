<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InstructorModuleApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_instructor_can_view_dashboard(): void
    {
        Sanctum::actingAs($this->createInstructor());

        $this->getJson('/api/instructor/dashboard')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'stats' => ['total_subjects', 'total_topics', 'total_materials'],
                    'upcoming_availability',
                    'recent_activity',
                ],
            ]);
    }

    public function test_instructor_can_list_and_show_their_subjects(): void
    {
        $instructor = $this->createInstructor();
        $department = $this->createDepartment();
        $subject = $this->createSubject($instructor, $department);

        Sanctum::actingAs($instructor);

        $this->getJson('/api/instructor/subjects')
            ->assertOk()
            ->assertJsonPath('data.0.id', $subject->id);

        $this->getJson("/api/instructor/subjects/{$subject->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $subject->id)
            ->assertJsonStructure(['data' => ['topic_count', 'material_count']]);
    }

    public function test_instructor_cannot_see_another_instructors_subject(): void
    {
        $instructor = $this->createInstructor();
        $other = $this->createInstructor();
        $department = $this->createDepartment();
        $subject = $this->createSubject($other, $department);

        Sanctum::actingAs($instructor);

        $this->getJson("/api/instructor/subjects/{$subject->id}")->assertNotFound();
    }

    public function test_instructor_can_manage_syllabus_topics(): void
    {
        $instructor = $this->createInstructor();
        $department = $this->createDepartment();
        $subject = $this->createSubject($instructor, $department);

        Sanctum::actingAs($instructor);

        $created = $this->postJson("/api/instructor/subjects/{$subject->id}/topics", [
            'week_number' => 1,
            'topic_title' => 'Introduction to the Subject',
            'objectives' => 'Understand the basics.',
        ])->assertCreated()
            ->assertJsonPath('data.topic_title', 'Introduction to the Subject');

        $topicId = $created->json('data.id');

        $this->getJson("/api/instructor/subjects/{$subject->id}/topics")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->patchJson("/api/instructor/subjects/{$subject->id}/topics/{$topicId}", [
            'topic_title' => 'Updated Topic Title',
        ])->assertOk()
            ->assertJsonPath('data.topic_title', 'Updated Topic Title');

        $this->patchJson("/api/instructor/subjects/{$subject->id}/topics/{$topicId}/lock", [
            'is_locked' => false,
        ])->assertOk()
            ->assertJsonPath('data.is_locked', false);

        $this->deleteJson("/api/instructor/subjects/{$subject->id}/topics/{$topicId}")
            ->assertOk();

        $this->assertDatabaseMissing('syllabus', ['id' => $topicId]);
    }

    public function test_instructor_can_manage_materials(): void
    {
        $instructor = $this->createInstructor();
        $department = $this->createDepartment();
        $subject = $this->createSubject($instructor, $department);

        Sanctum::actingAs($instructor);

        $topicId = DB::table('syllabus')->insertGetId([
            'subject_id' => $subject->id,
            'week_number' => 1,
            'topic_title' => 'Test Topic',
            'is_locked' => true,
        ]);

        DB::table('qr_codes')->insert(['topic_id' => $topicId, 'token' => 'testtoken123456']);

        $created = $this->postJson("/api/instructor/subjects/{$subject->id}/topics/{$topicId}/materials", [
            'type' => 'pdf',
            'label' => 'Chapter 1 Notes',
            'file_path' => 'uploads/materials/test.pdf',
        ])->assertCreated()
            ->assertJsonPath('data.label', 'Chapter 1 Notes');

        $materialId = $created->json('data.id');

        $this->getJson("/api/instructor/subjects/{$subject->id}/topics/{$topicId}/materials")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->deleteJson("/api/instructor/subjects/{$subject->id}/topics/{$topicId}/materials/{$materialId}")
            ->assertOk();
    }

    public function test_instructor_can_manage_availability(): void
    {
        $instructor = $this->createInstructor();
        $department = $this->createDepartment();
        $instructor->departments()->attach($department->id);
        Sanctum::actingAs($instructor);

        $created = $this->postJson('/api/instructor/availability', [
            'date' => now()->addDay()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '10:00',
            'note' => 'Room 301',
            'is_for_all' => false,
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'section' => 'A',
        ])->assertCreated()
            ->assertJsonPath('data.note', 'Room 301')
            ->assertJsonPath('data.department_id', $department->id)
            ->assertJsonPath('data.year_level', '1st Year')
            ->assertJsonPath('data.section', 'A');

        $slotId = $created->json('data.id');

        $this->getJson('/api/instructor/availability')
            ->assertOk()
            ->assertJsonStructure(['data' => ['upcoming', 'past']]);

        $this->patchJson("/api/instructor/availability/{$slotId}", [
            'start_time' => '11:00',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');

        $this->patchJson("/api/instructor/availability/{$slotId}", [
            'note' => 'Room 302',
        ])->assertOk()
            ->assertJsonPath('data.note', 'Room 302');

        $this->deleteJson("/api/instructor/availability/{$slotId}")->assertOk();
    }

    public function test_only_active_instructors_can_access_instructor_routes(): void
    {
        $this->getJson('/api/instructor/dashboard')->assertUnauthorized();

        Sanctum::actingAs($this->createUser('student'));
        $this->getJson('/api/instructor/dashboard')->assertForbidden();

        Sanctum::actingAs($this->createUser('superadmin'));
        $this->getJson('/api/instructor/dashboard')->assertForbidden();
    }

    private function createInstructor(): User
    {
        return $this->createUser('instructor');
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

    private function createDepartment(): Department
    {
        return Department::create([
            'department_code' => fake()->unique()->lexify('??'),
            'department_name' => fake()->unique()->company(),
        ]);
    }

    private function createSubject(User $instructor, Department $department): Subject
    {
        return Subject::create([
            'subject_code' => fake()->unique()->lexify('???101'),
            'subject_name' => fake()->unique()->words(3, true),
            'department_id' => $department->id,
            'year_level' => '1st Year',
            'section' => 'A',
            'semester' => '1st Semester',
            'units' => 3,
            'instructor_id' => $instructor->id,
            'school_year' => '2024-2025',
        ]);
    }
}
