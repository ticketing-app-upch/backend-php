<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LoginRecaptchaTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://www.google.com/recaptcha/api/siteverify';

    private const INVALID = 'Verificación reCAPTCHA no válida. Inténtalo de nuevo';

    private const UNAVAILABLE = 'No pudimos validar el reCAPTCHA. Inténtalo en unos minutos';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        config()->set('services.recaptcha.secret_key', 'test-secret');
        Http::preventStrayRequests();
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'email' => 'login@example.test',
            'password' => 'TestPass123!',
            'recaptchaToken' => 'test-token',
        ], $overrides);
    }

    private function fakeGoogle(array $body, int $status = 200): void
    {
        Http::fake([self::URL => Http::response($body, $status)]);
    }

    public static function malformedTokens(): array
    {
        return [
            'missing' => [null, true],
            'empty' => ['', false],
            'spaces' => ['   ', false],
            'number' => [123, false],
            'array' => [['token'], false],
            'boolean' => [true, false],
        ];
    }

    #[DataProvider('malformedTokens')]
    public function test_missing_or_malformed_token_is_400_before_validation_or_auth(mixed $token, bool $remove): void
    {
        $payload = $this->payload(['email' => 'invalid', 'recaptchaToken' => $token]);
        if ($remove) {
            unset($payload['recaptchaToken']);
        }
        Http::fake();
        Auth::shouldReceive('guard')->never();

        $this->postJson('/api/auth/login', $payload)->assertStatus(400)->assertExactJson(['message' => self::INVALID]);
        Http::assertNothingSent();
    }

    public function test_google_rejection_is_400_for_correct_and_incorrect_credentials_without_auth(): void
    {
        $user = User::factory()->create([
            'email' => 'login@example.test', 'password' => 'TestPass123!',
            'role_id' => Role::where('name', 'CLIENT')->value('id'),
        ]);
        $this->fakeGoogle(['success' => false, 'error-codes' => ['invalid-input-response']]);
        Auth::shouldReceive('guard')->never();

        foreach (['TestPass123!', 'WrongPass123!'] as $password) {
            $this->postJson('/api/auth/login', $this->payload(['email' => $user->email, 'password' => $password]))
                ->assertStatus(400)->assertExactJson(['message' => self::INVALID]);
        }
        Http::assertSentCount(2);
    }

    public function test_expired_or_reused_token_is_rejected(): void
    {
        $this->fakeGoogle(['success' => false, 'error-codes' => ['timeout-or-duplicate']]);
        $this->postJson('/api/auth/login', $this->payload())->assertStatus(400)
            ->assertExactJson(['message' => self::INVALID]);
        Http::assertSentCount(1);
    }

    public function test_google_receives_one_form_post_with_only_the_expected_parameters(): void
    {
        $this->fakeGoogle(['success' => false, 'error-codes' => ['invalid-input-response']]);
        $this->postJson('/api/auth/login', $this->payload())->assertStatus(400);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === self::URL
            && $request->method() === 'POST'
            && str_contains($request->header('Content-Type')[0] ?? '', 'application/x-www-form-urlencoded')
            && $request->data() === ['secret' => 'test-secret', 'response' => 'test-token']);
    }

    public static function unavailableResponses(): array
    {
        return [
            'http error' => [['success' => true], 500],
            'missing success' => [['hostname' => 'localhost'], 200],
            'string success' => [['success' => 'true', 'hostname' => 'localhost'], 200],
            'missing hostname' => [['success' => true, 'challenge_ts' => '2026-11-30T12:00:00Z'], 200],
            'missing timestamp' => [['success' => true, 'hostname' => 'localhost'], 200],
            'rejected secret' => [['success' => false, 'error-codes' => ['invalid-input-secret']], 200],
            'missing secret error' => [['success' => false, 'error-codes' => ['missing-input-secret']], 200],
        ];
    }

    #[DataProvider('unavailableResponses')]
    public function test_provider_and_configuration_failures_are_503(array $body, int $status): void
    {
        $this->fakeGoogle($body, $status);
        Auth::shouldReceive('guard')->never();
        $this->postJson('/api/auth/login', $this->payload())->assertStatus(503)
            ->assertExactJson(['message' => self::UNAVAILABLE]);
        Http::assertSentCount(1);
    }

    public function test_missing_secret_is_503_without_contacting_google(): void
    {
        config()->set('services.recaptcha.secret_key', null);
        Http::fake();
        $this->postJson('/api/auth/login', $this->payload())->assertStatus(503)
            ->assertExactJson(['message' => self::UNAVAILABLE]);
        Http::assertNothingSent();
    }

    public function test_malformed_json_from_google_is_503(): void
    {
        Http::fake([self::URL => Http::response('not-json', 200)]);
        $this->postJson('/api/auth/login', $this->payload())->assertStatus(503)
            ->assertExactJson(['message' => self::UNAVAILABLE]);
        Http::assertSentCount(1);
    }

    public static function connectionFailures(): array
    {
        return [
            'connection' => ['test connection failure'],
            'timeout' => ['test connection timeout'],
        ];
    }

    #[DataProvider('connectionFailures')]
    public function test_connection_failure_or_timeout_is_503_without_retry(string $reason): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts, $reason) {
            $attempts++;
            throw new ConnectionException($reason);
        });
        $this->postJson('/api/auth/login', $this->payload())->assertStatus(503)
            ->assertExactJson(['message' => self::UNAVAILABLE]);
        $this->assertSame(1, $attempts);
    }

    public function test_valid_captcha_keeps_email_and_password_validation(): void
    {
        $this->fakeGoogle([
            'success' => true, 'hostname' => 'localhost', 'challenge_ts' => '2026-11-30T12:00:00Z',
        ]);
        $this->postJson('/api/auth/login', $this->payload(['email' => 'invalid']))
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_registration_does_not_require_recaptcha(): void
    {
        $this->postJson('/api/auth/register', [])->assertUnprocessable()->assertJsonValidationErrors('email');
        Http::assertNothingSent();
    }
}
