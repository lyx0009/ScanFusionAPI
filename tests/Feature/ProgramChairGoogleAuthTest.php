<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\User;
use App\Services\GoogleIdTokenVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class ProgramChairGoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_program_chair_can_sign_in_and_receive_a_sanctum_token(): void
    {
        $chair = $this->createProgramChair();

        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock) use ($chair): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('test-google-id-token')
                    ->andReturn([
                        'sub' => 'google-subject-123',
                        'email' => $chair->email,
                        'email_verified' => true,
                    ]);
            },
        );

        $response = $this->postJson('/api/program-chair/auth/google', [
            'id_token' => 'test-google-id-token',
        ])->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.id', $chair->id)
            ->assertJsonPath('user.role', 'program_chair')
            ->assertJsonMissingPath('user.google_id')
            ->assertJsonMissingPath('user.password');

        $this->assertDatabaseHas('users', [
            'id' => $chair->id,
            'google_id' => 'google-subject-123',
        ]);

        $this->withToken($response->json('token'))
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.email', $chair->email);
    }

    public function test_invalid_google_token_is_rejected(): void
    {
        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('invalid-token')
                    ->andReturn(null);
            },
        );

        $this->postJson('/api/program-chair/auth/google', [
            'id_token' => 'invalid-token',
        ])->assertUnauthorized();
    }

    public function test_unprovisioned_google_account_is_rejected(): void
    {
        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('unknown-account-token')
                    ->andReturn([
                        'sub' => 'unknown-google-subject',
                        'email' => 'unknown@example.edu',
                        'email_verified' => true,
                    ]);
            },
        );

        $this->postJson('/api/program-chair/auth/google', [
            'id_token' => 'unknown-account-token',
        ])->assertForbidden();
    }

    public function test_unverified_google_email_is_rejected(): void
    {
        $chair = $this->createProgramChair();

        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock) use ($chair): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('unverified-token')
                    ->andReturn([
                        'sub' => 'unverified-google-subject',
                        'email' => $chair->email,
                        'email_verified' => false,
                    ]);
            },
        );

        $this->postJson('/api/program-chair/auth/google', [
            'id_token' => 'unverified-token',
        ])->assertUnauthorized();
    }

    public function test_google_identity_linked_to_another_subject_cannot_be_replaced_by_email_match(): void
    {
        $chair = $this->createProgramChair();
        $chair->google_id = 'original-google-subject';
        $chair->save();

        $this->mock(
            GoogleIdTokenVerifier::class,
            function (MockInterface $mock) use ($chair): void {
                $mock->shouldReceive('verify')
                    ->once()
                    ->with('different-google-token')
                    ->andReturn([
                        'sub' => 'different-google-subject',
                        'email' => $chair->email,
                        'email_verified' => true,
                    ]);
            },
        );

        $this->postJson('/api/program-chair/auth/google', [
            'id_token' => 'different-google-token',
        ])->assertForbidden();
    }

    private function createProgramChair(): User
    {
        $department = Department::create([
            'department_code' => fake()->unique()->lexify('??'),
            'department_name' => fake()->unique()->company(),
        ]);

        $chair = new User;
        $chair->first_name = 'Program';
        $chair->last_name = 'Chair';
        $chair->email = fake()->unique()->safeEmail();
        $chair->password = null;
        $chair->role = 'program_chair';
        $chair->status = 'active';
        $chair->department_id = $department->id;
        $chair->save();

        return $chair;
    }
}