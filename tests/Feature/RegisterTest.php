<?php

namespace Tests\Feature;

use App\Models\ClientProfile;
use App\Models\OrganizerProfile;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegisterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => str_repeat('test-only-secret', 4)]);
        $this->seed(RoleSeeder::class);
        config()->set('services.recaptcha.secret_key', 'test-secret');
        Http::preventStrayRequests();
        Http::fake(['https://www.google.com/recaptcha/api/siteverify' => Http::response([
            'success' => true, 'hostname' => 'localhost', 'challenge_ts' => '2026-11-30T12:00:00Z',
        ])]);
    }

    private function payload(string $role = 'CLIENT'): array
    {
        return [
            'fullName' => 'Juan Perez',
            'email' => 'juan@example.com',
            'password' => 'Secret123!',
            'role' => $role,
            'acceptedTerms' => true,
            ...($role === 'CLIENT'
                ? ['profile' => ['docNumber' => '01234567']]
                : ['organizer' => ['displayName' => 'Eventos SAC', 'taxId' => '20123456789']]),
        ];
    }

    public function test_minimal_client_registration_and_login(): void
    {
        $payload = $this->payload();
        $response = $this->postJson('/api/auth/register', $payload)
            ->assertCreated()
            ->assertJsonPath('user.role', 'CLIENT')
            ->assertJsonMissingPath('user.profile.docType')
            ->assertJsonPath('user.profile.docNumber', '01234567')
            ->assertJsonMissingPath('user.profile.city')
            ->assertJsonMissingPath('user.profile.hasPeruvianNationality')
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('user.organizer');

        $this->assertNotEmpty($response->json('token'));
        $user = User::sole();
        $this->assertTrue(Hash::check($payload['password'], $user->password));
        $this->assertNotNull($user->terms_accepted_at);
        $this->assertSame($user->id, ClientProfile::sole()->user_id);
        $this->assertDatabaseCount('organizer_profiles', 0);

        auth('api')->forgetUser();
        $this->postJson('/api/auth/login', [
            'email' => $payload['email'], 'password' => $payload['password'], 'recaptchaToken' => 'test-token',
        ])->assertOk()->assertJsonPath('user.profile.docNumber', '01234567');
    }

    public function test_minimal_organizer_registration_and_login(): void
    {
        $payload = $this->payload('ORGANIZER');
        $this->postJson('/api/auth/register', $payload)
            ->assertCreated()
            ->assertJsonPath('user.organizer.taxId', '20123456789')
            ->assertJsonPath('user.organizer.displayName', 'Eventos SAC')
            ->assertJsonMissingPath('user.organizer.orgType')
            ->assertJsonMissingPath('user.organizer.verificationStatus')
            ->assertJsonMissingPath('user.profile')
            ->assertJsonMissingPath('user.password');

        $this->assertSame(User::sole()->id, OrganizerProfile::sole()->user_id);
        $this->assertSame(['displayName' => 'Eventos SAC'], OrganizerProfile::sole()->details);
        $this->assertDatabaseCount('client_profiles', 0);
        auth('api')->forgetUser();
        $this->postJson('/api/auth/login', [
            'email' => $payload['email'], 'password' => $payload['password'], 'recaptchaToken' => 'test-token',
        ])->assertOk()->assertJsonPath('user.organizer.taxId', '20123456789')
            ->assertJsonPath('user.organizer.displayName', 'Eventos SAC');
    }

    public static function invalidFields(): array
    {
        return [
            'missing name' => ['CLIENT', 'fullName', null],
            'oversized name' => ['CLIENT', 'fullName', str_repeat('a', 256)],
            'invalid email' => ['CLIENT', 'email', 'invalid'],
            'weak password' => ['CLIENT', 'password', '12345678'],
            'public admin' => ['CLIENT', 'role', 'ADMIN'],
            'missing terms' => ['CLIENT', 'acceptedTerms', null],
            'rejected terms' => ['CLIENT', 'acceptedTerms', false],
            'rejected terms as string' => ['CLIENT', 'acceptedTerms', 'false'],
            'organizer rejected terms' => ['ORGANIZER', 'acceptedTerms', false],
            'missing DNI' => ['CLIENT', 'profile.docNumber', null],
            'short DNI' => ['CLIENT', 'profile.docNumber', '1234567'],
            'long DNI' => ['CLIENT', 'profile.docNumber', '123456789'],
            'alphabetic DNI' => ['CLIENT', 'profile.docNumber', '1234567A'],
            'numeric DNI' => ['CLIENT', 'profile.docNumber', 12345678],
            'missing company name' => ['ORGANIZER', 'organizer.displayName', null],
            'empty company name' => ['ORGANIZER', 'organizer.displayName', ''],
            'blank company name' => ['ORGANIZER', 'organizer.displayName', '   '],
            'short company name' => ['ORGANIZER', 'organizer.displayName', 'A'],
            'oversized company name' => ['ORGANIZER', 'organizer.displayName', str_repeat('a', 256)],
            'numeric company name' => ['ORGANIZER', 'organizer.displayName', 123456],
            'missing RUC' => ['ORGANIZER', 'organizer.taxId', null],
            'DNI as RUC' => ['ORGANIZER', 'organizer.taxId', '12345678'],
            'long RUC' => ['ORGANIZER', 'organizer.taxId', '201234567890'],
            'alphabetic RUC' => ['ORGANIZER', 'organizer.taxId', '2012345678A'],
            'invalid RUC prefix' => ['ORGANIZER', 'organizer.taxId', '99123456789'],
            'numeric RUC' => ['ORGANIZER', 'organizer.taxId', 20123456789],
        ];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_registration_creates_no_records(string $role, string $field, mixed $value): void
    {
        $payload = $this->payload($role);
        data_set($payload, $field, $value);

        $this->postJson('/api/auth/register', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('client_profiles', 0);
        $this->assertDatabaseCount('organizer_profiles', 0);
    }

    public static function weakPasswords(): array
    {
        $cases = [];

        foreach (['CLIENT', 'ORGANIZER'] as $role) {
            foreach ([
                'too short' => 'Abc12!x',
                'without uppercase' => 'secret123!',
                'without number' => 'Secretabc!',
                'without special character' => 'Secret123',
            ] as $label => $password) {
                $cases["{$role} {$label}"] = [$role, $password];
            }
        }

        return $cases;
    }

    #[DataProvider('weakPasswords')]
    public function test_each_password_requirement_is_enforced_for_both_roles(string $role, string $password): void
    {
        $payload = $this->payload($role);
        $payload['password'] = $password;

        $this->postJson('/api/auth/register', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('client_profiles', 0);
        $this->assertDatabaseCount('organizer_profiles', 0);
    }

    public static function unacceptedTerms(): array
    {
        $cases = [];

        foreach (['CLIENT', 'ORGANIZER'] as $role) {
            foreach ([
                'null' => null,
                'false' => false,
                'true string' => 'true',
                'false string' => 'false',
                'yes string' => 'yes',
                'on string' => 'on',
                'one string' => '1',
                'one integer' => 1,
                'one float' => 1.0,
                'zero integer' => 0,
                'array' => [true],
            ] as $label => $value) {
                $cases["{$role} {$label}"] = [$role, $value];
            }

            $cases["{$role} missing field"] = [$role, null, true];
        }

        return $cases;
    }

    #[DataProvider('unacceptedTerms')]
    public function test_terms_must_be_boolean_true_for_both_roles(string $role, mixed $value, bool $omitField = false): void
    {
        $payload = $this->payload($role);

        if ($omitField) {
            unset($payload['acceptedTerms']);
        } else {
            $payload['acceptedTerms'] = $value;
        }

        $this->postJson('/api/auth/register', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('acceptedTerms');
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('client_profiles', 0);
        $this->assertDatabaseCount('organizer_profiles', 0);
    }

    public function test_an_eight_character_password_satisfying_the_policy_is_accepted(): void
    {
        $payload = $this->payload();
        $payload['password'] = 'Abcd12!x';

        $this->postJson('/api/auth/register', $payload)->assertCreated();
        $this->assertTrue(Hash::check($payload['password'], User::sole()->password));
    }

    public function test_duplicate_email_is_case_insensitive(): void
    {
        $this->postJson('/api/auth/register', $this->payload())->assertCreated();
        $payload = $this->payload('ORGANIZER');
        $payload['email'] = 'JUAN@example.com';
        $this->postJson('/api/auth/register', $payload)->assertConflict();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('organizer_profiles', 0);
    }

    public function test_profile_failure_rolls_back_user_creation(): void
    {
        $dispatcher = ClientProfile::getEventDispatcher();
        ClientProfile::setEventDispatcher(clone $dispatcher);
        ClientProfile::creating(function () {
            throw new \RuntimeException('Simulated profile failure');
        });

        try {
            $this->withoutExceptionHandling();
            $this->postJson('/api/auth/register', $this->payload());
            $this->fail('Expected the profile insert to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated profile failure', $exception->getMessage());
            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('client_profiles', 0);
        } finally {
            ClientProfile::setEventDispatcher($dispatcher);
        }
    }

    public static function duplicateDatabaseErrors(): array
    {
        return [
            'mysql' => ['23000', 1062],
            'postgresql' => ['23505', 7],
        ];
    }

    #[DataProvider('duplicateDatabaseErrors')]
    public function test_database_unique_violation_returns_409_and_rolls_back(string $sqlState, int $driverCode): void
    {
        $dispatcher = ClientProfile::getEventDispatcher();
        ClientProfile::setEventDispatcher(clone $dispatcher);
        ClientProfile::creating(function () use ($sqlState, $driverCode) {
            $previous = new \PDOException('Simulated concurrent unique violation');
            $previous->errorInfo = [$sqlState, $driverCode, 'Duplicate document'];

            throw new QueryException('testing', 'insert into client_profiles', [], $previous);
        });

        try {
            $this->postJson('/api/auth/register', $this->payload())
                ->assertConflict()->assertExactJson(['message' => 'Ese dato ya está registrado.']);
            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('client_profiles', 0);
        } finally {
            ClientProfile::setEventDispatcher($dispatcher);
        }
    }

    public function test_duplicate_dni_creates_no_orphan_user(): void
    {
        $payload = $this->payload();
        $this->postJson('/api/auth/register', $payload)->assertCreated();
        $payload['email'] = 'another@example.com';
        $this->postJson('/api/auth/register', $payload)->assertConflict();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('client_profiles', 1);
    }

    public function test_duplicate_ruc_creates_no_orphan_user(): void
    {
        $payload = $this->payload('ORGANIZER');
        $this->postJson('/api/auth/register', $payload)->assertCreated();
        $payload['email'] = 'another@example.com';
        $this->postJson('/api/auth/register', $payload)->assertConflict();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('organizer_profiles', 1);
    }

    public function test_extra_client_registration_fields_are_ignored(): void
    {
        $payload = $this->payload();
        $payload['marketingOptIn'] = true;
        $payload['profile'] += [
            'docType' => 'DNI',
            'country' => 'PE', 'city' => 'Lima', 'district' => 'Miraflores',
            'hasPeruvianNationality' => true, 'gender' => 'M',
            'phoneCode' => '+51', 'phone' => '987654321',
        ];
        $payload['organizer'] = ['displayName' => 'Otra empresa', 'taxId' => '20123456789', 'phone' => '987654321'];

        $response = $this->postJson('/api/auth/register', $payload)->assertCreated()
            ->assertJsonMissingPath('user.marketingOptIn')
            ->assertJsonMissingPath('user.acceptedTerms')
            ->assertJsonMissingPath('user.organizer');
        $this->assertSame(['docNumber' => '01234567'], $response->json('user.profile'));
        $this->assertNull(ClientProfile::sole()->details);
        $this->assertNull(User::sole()->marketing_opt_in);
        $this->assertDatabaseCount('organizer_profiles', 0);
    }

    public function test_extra_organizer_registration_fields_are_ignored(): void
    {
        $payload = $this->payload('ORGANIZER');
        $payload['organizer'] += [
            'orgType' => 'EMPRESA',
            'legalName' => 'Eventos SAC', 'repName' => 'Juan Perez',
            'country' => 'PE', 'city' => 'Lima', 'phone' => '987654321',
            'website' => 'https://example.com',
        ];
        $payload['marketingOptIn'] = true;
        $response = $this->postJson('/api/auth/register', $payload)->assertCreated();
        $this->assertSame(['displayName' => 'Eventos SAC', 'taxId' => '20123456789'], $response->json('user.organizer'));
        $response->assertJsonMissingPath('user.marketingOptIn');
        $this->assertSame(['displayName' => 'Eventos SAC'], OrganizerProfile::sole()->details);
        $this->assertNull(User::sole()->marketing_opt_in);
    }

    public function test_untrusted_fields_cannot_override_role_or_create_another_profile(): void
    {
        $payload = $this->payload('ORGANIZER');
        $payload['role_id'] = 1;
        $payload['organizer']['verificationStatus'] = 'VERIFIED';
        $payload['profile'] = ['docNumber' => '01234567'];

        $this->postJson('/api/auth/register', $payload)->assertCreated()
            ->assertJsonPath('user.role', 'ORGANIZER')
            ->assertJsonMissingPath('user.organizer.verificationStatus');
        $this->assertDatabaseCount('client_profiles', 0);
    }
}
