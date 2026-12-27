<?php

namespace Tests\Feature;

use App\Http\Middleware\SetRequestLocale;
use App\Mail\OtpMail;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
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

        Route::get('/__locale-catalog-probe', fn () => response()->json([
            'message' => 'Pet rental listing updated successfully.',
            'errors' => ['status' => ['Review rejected.']],
        ], 409))->middleware(SetRequestLocale::class);

        Route::get('/__locale-validation-probe', function () {
            $validator = Validator::make(
                ['email' => 'invalid-email'],
                ['email' => ['required', 'email']],
            );

            return response()->json(['errors' => $validator->errors()], 422);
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

    public function test_standard_validation_errors_are_localized_for_sinhala_and_tamil(): void
    {
        $this->getJson('/__locale-validation-probe', ['X-Locale' => 'si'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'විද්‍යුත් තැපැල් ලිපිනය වලංගු විද්‍යුත් තැපැල් ලිපිනයක් විය යුතුය.');

        $this->getJson('/__locale-validation-probe', ['X-Locale' => 'ta'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'மின்னஞ்சல் முகவரி சரியான மின்னஞ்சல் முகவரியாக இருக்க வேண்டும்.');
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

    public function test_shared_response_catalog_localizes_module_messages_and_errors(): void
    {
        $this->getJson('/__locale-catalog-probe', ['X-Locale' => 'si'])
            ->assertStatus(409)
            ->assertExactJson([
                'message' => 'සුරතල් සතෙකු කුලියට දීමේ දැන්වීම යාවත්කාලීන කරන ලදී.',
                'errors' => ['status' => ['සමාලෝචනය ප්‍රතික්ෂේප කරන ලදී.']],
            ]);

        $this->getJson('/__locale-catalog-probe', ['X-Locale' => 'ta'])
            ->assertStatus(409)
            ->assertExactJson([
                'message' => 'செல்லப்பிராணி வாடகைப் பட்டியல் புதுப்பிக்கப்பட்டது.',
                'errors' => ['status' => ['மதிப்புரை நிராகரிக்கப்பட்டது.']],
            ]);
    }

    public function test_response_catalog_keys_exist_in_all_supported_languages(): void
    {
        $english = \Illuminate\Support\Facades\Lang::get('responses', [], 'en');

        foreach (['si', 'ta'] as $locale) {
            $translated = \Illuminate\Support\Facades\Lang::get('responses', [], $locale);

            $this->assertSame(array_keys($english), array_keys($translated), $locale);
        }
    }

    public function test_generated_notifications_render_in_the_request_locale_without_changing_stored_data(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $notification = app(NotificationService::class)->smartMatchFound(
            $user,
            10,
            'lost',
            20,
            92.5,
        );
        Sanctum::actingAs($user);

        $this->getJson('/api/notifications', ['X-Locale' => 'ta'])
            ->assertOk()
            ->assertJsonPath('data.0.title', 'செல்லப்பிராணிப் பொருத்தம் கிடைத்துள்ளது!')
            ->assertJsonPath('data.0.body', 'உங்கள் தொலைந்த செல்லப்பிராணி அறிக்கைக்கு ஒரு பொருத்தம் கிடைத்துள்ளது. பொருத்த நம்பகத்தன்மை: 92.5%.');

        $this->assertSame('Possible match found!', $notification->fresh()->title);
    }

    public function test_otp_email_uses_the_request_locale(): void
    {
        Mail::fake();

        $this->postJson('/api/register', [
            'name' => 'Locale Email',
            'email' => 'locale-email@example.test',
            'password' => 'ValidPassword731!',
            'password_confirmation' => 'ValidPassword731!',
        ], ['X-Locale' => 'ta'])->assertCreated();

        Mail::assertSent(OtpMail::class, function (OtpMail $mail): bool {
            return $mail->locale === 'ta'
                && str_contains($mail->render(), 'இந்தக் குறியீட்டைப் பயன்படுத்தவும்');
        });
    }

    public function test_static_response_messages_are_present_in_every_locale_catalog(): void
    {
        $catalogs = [
            'en' => Lang::get('responses', [], 'en'),
            'si' => Lang::get('responses', [], 'si'),
            'ta' => Lang::get('responses', [], 'ta'),
        ];

        foreach (File::allFiles(base_path('app')) as $file) {
            preg_match_all(
                "/'message'\\s*=>\\s*'([^']+)'/",
                $file->getContents(),
                $matches,
            );

            foreach ($matches[1] as $message) {
                if ($message === 'required|string|max:2000') {
                    continue;
                }

                foreach ($catalogs as $locale => $catalog) {
                    $this->assertArrayHasKey($message, $catalog, "{$locale}: {$message}");
                }
            }
        }
    }

    public function test_interpolation_placeholders_match_for_mail_and_notification_translations(): void
    {
        foreach (['messages', 'notifications', 'mail'] as $group) {
            $english = $this->flatten(Lang::get($group, [], 'en'));

            foreach (['si', 'ta'] as $locale) {
                $translated = $this->flatten(Lang::get($group, [], $locale));

                foreach ($english as $key => $value) {
                    if (! array_key_exists($key, $translated) || ! is_string($value)) {
                        continue;
                    }

                    preg_match_all('/:([A-Za-z_][A-Za-z0-9_]*)/', $value, $englishTokens);
                    preg_match_all('/:([A-Za-z_][A-Za-z0-9_]*)/', $translated[$key], $translatedTokens);
                    $englishPlaceholders = array_values(array_unique($englishTokens[1]));
                    $translatedPlaceholders = array_values(array_unique($translatedTokens[1]));
                    sort($englishPlaceholders);
                    sort($translatedPlaceholders);
                    $this->assertSame($englishPlaceholders, $translatedPlaceholders, "{$group}.{$key} in {$locale}");
                }
            }
        }
    }

    public function test_admin_status_update_is_localized_and_still_updates_the_account(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $target = User::factory()->create(['is_active' => false]);
        Sanctum::actingAs($admin);

        $this->patchJson('/api/admin/users/'.$target->id.'/status', [
            'is_active' => true,
        ], ['X-Locale' => 'si'])
            ->assertOk()
            ->assertJsonPath('message', 'පරිශීලක ගිණුම සක්‍රිය කරන ලදී.')
            ->assertJsonStructure(['message', 'user']);

        $this->assertTrue($target->fresh()->is_active);
    }

    /** @return array<string, mixed> */
    private function flatten(array $values, string $prefix = ''): array
    {
        $result = [];

        foreach ($values as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $result += $this->flatten($value, $path);
            } else {
                $result[$path] = $value;
            }
        }

        return $result;
    }
}
