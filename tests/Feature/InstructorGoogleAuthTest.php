<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\GoogleIdTokenVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class InstructorGoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_passwordless_instructor_can_sign_in_with_google(): void
    {
        $instructor = $this->createUser();

        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock) use ($instructor): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('instructor-google-token')
                    ->andReturn([
                        'sub' => 'instructor-google-subject',
                        'email' => $instructor->email,
                        'email_verified' => true,
                    ]);
            },
        );

        $response = $this->postJson('/api/instructor/auth/google', [
            'id_token' => 'instructor-google-token',
        ])->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.id', $instructor->id)
            ->assertJsonPath('user.role', 'instructor')
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('user.google_id');

        $this->assertDatabaseHas('users', [
            'id' => $instructor->id,
            'google_id' => 'instructor-google-subject',
        ]);

        $this->withToken($response->json('token'))
            ->getJson('/api/instructor/dashboard')
            ->assertOk();
    }

    public function test_unprovisioned_or_non_instructor_google_accounts_are_rejected(): void
    {
        $student = $this->createUser('student');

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

        $this->postJson('/api/instructor/auth/google', [
            'id_token' => 'student-google-token',
        ])->assertForbidden();
    }

    public function test_google_identity_linked_to_another_subject_cannot_be_replaced(): void
    {
        $instructor = $this->createUser();
        $instructor->google_id = 'original-instructor-google-subject';
        $instructor->save();

        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock) use ($instructor): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('different-google-token')
                    ->andReturn([
                        'sub' => 'different-google-subject',
                        'email' => $instructor->email,
                        'email_verified' => true,
                    ]);
            },
        );

        $this->postJson('/api/instructor/auth/google', [
            'id_token' => 'different-google-token',
        ])->assertForbidden();

        $this->assertDatabaseHas('users', [
            'id' => $instructor->id,
            'google_id' => 'original-instructor-google-subject',
        ]);
    }

    private function createUser(string $role = 'instructor'): User
    {
        $user = new User;
        $user->first_name = 'Test';
        $user->last_name = 'Instructor';
        $user->email = fake()->unique()->safeEmail();
        $user->password = null;
        $user->role = $role;
        $user->status = 'active';
        $user->save();

        return $user;
    }
}
