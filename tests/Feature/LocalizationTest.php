<?php

namespace Tests\Feature;

use App\Http\Middleware\SetRequestLocale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class LocalizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/__locale-probe', function () {
            $validator = Validator::make([], ['name' => ['required']]);

            return response()->json([
                'message' => __('messages.profile_updated'),
                'errors' => $validator->errors(),
            ], $validator->fails() ? 422 : 200);
        })->middleware(SetRequestLocale::class);
    }

    public function test_english_is_the_default_locale_with_unchanged_json_shape_and_status(): void
    {
        $response = $this->getJson('/__locale-probe');

        $response->assertStatus(422)
            ->assertExactJson([
                'message' => 'Profile updated successfully.',
                'errors' => ['name' => ['The name field is required.']],
            ]);
    }

    public function test_sinhala_and_tamil_are_returned_as_utf8(): void
    {
        $this->withHeader('X-Locale', 'si-LK')->getJson('/__locale-probe')
            ->assertStatus(422)
            ->assertJsonPath('message', 'පැතිකඩ සාර්ථකව යාවත්කාලීන කරන ලදී.')
            ->assertJsonPath('errors.name.0', 'නම අවශ්‍ය වේ.');

        $response = $this->withHeader('X-Locale', 'ta-LK')->getJson('/__locale-probe');
        $response->assertStatus(422)
            ->assertJsonPath('message', 'சுயவிவரம் வெற்றிகரமாகப் புதுப்பிக்கப்பட்டது.')
            ->assertJsonPath('errors.name.0', 'பெயர் கட்டாயம் தேவை.');
    }

    public function test_explicit_locale_takes_precedence_and_unsupported_locale_falls_back(): void
    {
        $this->withHeaders(['X-Locale' => 'si', 'Accept-Language' => 'ta-LK'])
            ->getJson('/__locale-probe')
            ->assertJsonPath('message', 'පැතිකඩ සාර්ථකව යාවත්කාලීන කරන ලදී.');

        $this->withHeaders(['X-Locale' => 'fr-FR', 'Accept-Language' => 'fr,ta-LK;q=0.8'])
            ->getJson('/__locale-probe')
            ->assertJsonPath('message', 'சுயவிவரம் வெற்றிகரமாகப் புதுப்பிக்கப்பட்டது.');

        $this->withHeaders(['X-Locale' => 'fr', 'Accept-Language' => 'de'])
            ->getJson('/__locale-probe')
            ->assertJsonPath('message', 'Profile updated successfully.');
    }

    public function test_accept_language_quality_and_locale_isolation_between_requests(): void
    {
        $this->getJson('/__locale-probe', ['Accept-Language' => 'en-US;q=0.4, ta-LK;q=0.9, si;q=0.8'])
            ->assertJsonPath('message', 'சுயவிவரம் வெற்றிகரமாகப் புதுப்பிக்கப்பட்டது.');

        $this->getJson('/__locale-probe', [])
            ->assertJsonPath('message', 'Profile updated successfully.');
    }

    public function test_login_failures_are_translated_without_changing_status_or_error_keys(): void
    {
        $this->postJson('/api/login', [
            'email' => 'unknown@example.test',
            'password' => 'incorrect-password',
        ], ['X-Locale' => 'si'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'ලබාදුන් ගිණුම් විස්තර වැරදියි.');
    }

    public function test_login_still_returns_the_existing_authenticated_response(): void
    {
        $user = User::factory()->create([
            'password' => bcrypt('CorrectPassword731!'),
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'CorrectPassword731!',
        ], ['X-Locale' => 'ta'])
            ->assertOk()
            ->assertJsonStructure(['message', 'user', 'token'])
            ->assertJsonPath('message', 'உள்நுழைவு வெற்றிகரமாக முடிந்தது.');
    }
}
