<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InstructorUploadAndParseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.uploads_disk' => 'local']);
        Storage::fake('local');
    }

    public function test_instructor_can_parse_syllabus_pdf_into_weekly_topics_without_saving(): void
    {
        config(['services.groq.key' => 'test-key']);

        Http::fake([
            '*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            [
                                'week_number' => 1,
                                'week_label' => 'Week 1',
                                'topic_title' => 'Introduction to Networking',
                                'summary' => 'Basics of networks.',
                                'objectives' => "Define a network\nIdentify network types",
                                'study_instructions' => 'Read chapter 1.',
                                'key_concepts' => 'LAN, WAN, protocols',
                            ],
                            [
                                'week_number' => 2,
                                'topic_title' => 'The OSI Model',
                                'summary' => 'Layers of OSI.',
                            ],
                        ]),
                    ],
                ]],
            ]),
        ]);

        $instructor = $this->createInstructor();
        $department = $this->createDepartment();
        $subject = $this->createSubject($instructor, $department);

        Sanctum::actingAs($instructor);

        $pdf = $this->makePdfUpload('syllabus.pdf', 'Week 1: Introduction to Networking. Week 2: The OSI Model.');

        $response = $this->postJson("/api/instructor/subjects/{$subject->id}/syllabus/parse", [
            'file' => $pdf,
        ])->assertOk()
            ->assertJsonPath('data.saved', false)
            ->assertJsonCount(2, 'data.topics')
            ->assertJsonPath('data.topics.0.week_number', 1)
            ->assertJsonPath('data.topics.0.topic_title', 'Introduction to Networking')
            ->assertJsonPath('data.topics.1.topic_title', 'The OSI Model');

        $this->assertNotEmpty($response->json('data.file_path'));

        $this->assertDatabaseCount('syllabus', 0);
    }

    public function test_instructor_can_parse_and_save_topics_with_qr_codes(): void
    {
        config(['services.groq.key' => 'test-key']);

        Http::fake([
            '*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => '```json'.json_encode([
                            [
                                'week_number' => 1,
                                'topic_title' => 'Topic One',
                                'summary' => 'Summary one.',
                            ],
                        ]).'```',
                    ],
                ]],
            ]),
        ]);

        $instructor = $this->createInstructor();
        $department = $this->createDepartment();
        $subject = $this->createSubject($instructor, $department);

        Sanctum::actingAs($instructor);

        $this->postJson("/api/instructor/subjects/{$subject->id}/syllabus/parse", [
            'file' => $this->makePdfUpload('syllabus.pdf', 'Week 1: Topic One'),
            'save' => true,
        ])->assertCreated()
            ->assertJsonPath('data.saved', true)
            ->assertJsonPath('data.topics.0.topic_title', 'Topic One');

        $this->assertDatabaseHas('syllabus', [
            'subject_id' => $subject->id,
            'topic_title' => 'Topic One',
            'is_locked' => true,
        ]);
        $this->assertDatabaseHas('qr_codes', [
            'topic_id' => DB::table('syllabus')->where('topic_title', 'Topic One')->value('id'),
        ]);
    }

    public function test_parse_fails_gracefully_when_ai_returns_nothing(): void
    {
        config(['services.groq.key' => null]);

        $instructor = $this->createInstructor();
        $department = $this->createDepartment();
        $subject = $this->createSubject($instructor, $department);

        Sanctum::actingAs($instructor);

        $this->postJson("/api/instructor/subjects/{$subject->id}/syllabus/parse", [
            'file' => $this->makePdfUpload('syllabus.pdf', 'Week 1: Topic One'),
        ])->assertStatus(502);
    }

    public function test_instructor_can_upload_material_file_and_text_is_extracted(): void
    {
        $instructor = $this->createInstructor();
        $department = $this->createDepartment();
        $subject = $this->createSubject($instructor, $department);
        $topicId = $this->createTopic($subject);

        Sanctum::actingAs($instructor);

        $response = $this->postJson(
            "/api/instructor/subjects/{$subject->id}/topics/{$topicId}/materials/upload",
            [
                'type' => 'pdf',
                'label' => 'Chapter 1 Notes',
                'file' => $this->makePdfUpload('chapter1.pdf', 'Subnetting is the practice of dividing a network.'),
            ],
        )->assertCreated()
            ->assertJsonPath('data.label', 'Chapter 1 Notes')
            ->assertJsonPath('data.original_name', 'chapter1.pdf');

        $material = DB::table('materials')->where('id', $response->json('data.id'))->first();
        $this->assertNotNull($material->text_content);
        $this->assertStringContainsString('Subnetting', $material->text_content);
        Storage::disk('local')->assertExists($material->file_path);

        $this->getJson(
            "/api/instructor/subjects/{$subject->id}/topics/{$topicId}/materials/{$material->id}/download",
        )->assertOk();

        $this->deleteJson(
            "/api/instructor/subjects/{$subject->id}/topics/{$topicId}/materials/{$material->id}",
        )->assertOk();
        $this->assertDatabaseMissing('materials', ['id' => $material->id]);
        Storage::disk('local')->assertMissing($material->file_path);
    }

    public function test_instructor_cannot_parse_or_upload_on_another_instructors_subject(): void
    {
        $owner = $this->createInstructor();
        $other = $this->createInstructor();
        $department = $this->createDepartment();
        $subject = $this->createSubject($owner, $department);
        $topicId = $this->createTopic($subject);

        Sanctum::actingAs($other);

        $this->postJson("/api/instructor/subjects/{$subject->id}/syllabus/parse", [
            'file' => $this->makePdfUpload('syllabus.pdf', 'Week 1: Topic'),
        ])->assertNotFound();

        $this->postJson(
            "/api/instructor/subjects/{$subject->id}/topics/{$topicId}/materials/upload",
            [
                'type' => 'pdf',
                'label' => 'Notes',
                'file' => $this->makePdfUpload('notes.pdf', 'Some notes'),
            ],
        )->assertNotFound();
    }

    private function makePdfUpload(string $name, string $text): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->minimalPdf($text));
    }

    /**
     * Build a tiny valid PDF whose text is readable by smalot/pdfparser.
     */
    private function minimalPdf(string $text): string
    {
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);

        $stream = "BT /F1 12 Tf 72 720 Td ({$escaped}) Tj ET";

        $objects = [];
        $objects[] = '1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj';
        $objects[] = '2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj';
        $objects[] = '3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >> endobj';
        $objects[] = '4 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> endobj';
        $objects[] = '5 0 obj << /Length '.strlen($stream).' >> stream'."\n".$stream."\nendstream endobj";

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $object) {
            $offsets[] = strlen($pdf);
            $pdf .= $object."\n";
        }

        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= 'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";

        return $pdf;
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

    private function createTopic(Subject $subject): int
    {
        $topicId = DB::table('syllabus')->insertGetId([
            'subject_id' => $subject->id,
            'week_number' => 1,
            'topic_title' => 'Test Topic',
            'is_locked' => true,
        ]);

        DB::table('qr_codes')->insert([
            'topic_id' => $topicId,
            'token' => fake()->unique()->bothify('??##########'),
        ]);

        return $topicId;
    }
}
