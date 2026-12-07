<?php

namespace Tests\Feature;

use App\Models\Program;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SelfRegistrationDisabledTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
    }

    #[Test]
    public function landing_and_login_pages_do_not_expose_registration_buttons_or_links(): void
    {
        $welcome = $this->get('/');
        $welcome->assertOk();
        $welcome->assertSee('Sign In');
        $welcome->assertDontSee('Student Register');
        $welcome->assertDontSee('Start Journey');
        $welcome->assertDontSee('/register');
        $this->assertDoesNotMatchRegularExpression('/>\s*Register\s*<\/a>/i', $welcome->getContent());

        $login = $this->get('/login');
        $login->assertOk();
        $login->assertDontSee('Register as Student');
        $login->assertDontSee('/register');
    }

    #[Test]
    public function web_and_api_self_registration_endpoints_reject_all_attempts(): void
    {
        $program = Program::first();

        $this->get('/register')->assertForbidden();

        $this->post('/register', [
            'name' => 'Self Registrant',
            'email' => 'self.student@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'matric_number' => 'ACE2519999',
            'program_id' => $program?->id,
            'phone_number' => '08011112222',
            'gender' => 'Male',
            'nationality' => 'Nigerian',
        ])->assertForbidden();

        $this->postJson('/register/validate-step1', [
            'email' => 'self.student@example.com',
            'matric_number' => 'ACE2519999',
        ])->assertForbidden();

        $this->postJson('/api/register', [
            'name' => 'API Self Registrant',
            'email' => 'api.student@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'self.student@example.com']);
        $this->assertDatabaseMissing('users', ['email' => 'api.student@example.com']);
    }
}
