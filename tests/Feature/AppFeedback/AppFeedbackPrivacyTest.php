<?php

use App\Features\Feedback\Actions\SubmitAppFeedbackAction;
use App\Features\Feedback\Enums\AppFeedbackCategory;
use App\Features\Feedback\Models\AppFeedback;
use App\Features\Feedback\Support\AppFeedbackInput;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

it('sanitizes same-origin page urls and strips query strings and fragments', function () {
    config()->set('app.url', 'https://ilmu360.test');

    expect(AppFeedbackInput::sanitizePageUrl('https://ilmu360.test/majlis/contoh?utm_source=test#bahagian'))
        ->toBe('https://ilmu360.test/majlis/contoh')
        ->and(AppFeedbackInput::sanitizePageUrl('/institusi/contoh?tab=about'))
        ->toBe('https://ilmu360.test/institusi/contoh');
});

it('preserves private dashboard path without query or fragment', function () {
    config()->set('app.url', 'https://ilmu360.test');

    expect(AppFeedbackInput::sanitizePageUrl('https://ilmu360.test/dashboard/majlis/pendaftaran?token=abc#top'))
        ->toBe('https://ilmu360.test/dashboard/majlis/pendaftaran');
});

it('accepts relative related page paths', function () {
    config()->set('app.url', 'https://ilmu360.test');

    expect(AppFeedbackInput::sanitizePageUrl('tambah-majlis'))
        ->toBe('https://ilmu360.test/tambah-majlis')
        ->and(AppFeedbackInput::sanitizePageUrl('majlis/contoh?tab=about'))
        ->toBe('https://ilmu360.test/majlis/contoh')
        ->and(AppFeedbackInput::sanitizePageUrl('javascript:alert(1)'))
        ->toBeNull();
});

it('blocks invitation token routes but allows plain pages', function () {
    config()->set('app.url', 'https://ilmu360.test');

    expect(AppFeedbackInput::sanitizePageUrl('/jemputan/abc123'))->toBeNull()
        ->and(AppFeedbackInput::sanitizePageUrl('/jemputan-ahli/abc123'))->toBeNull()
        ->and(AppFeedbackInput::sanitizePageUrl('/dashboard'))->toBe('https://ilmu360.test/dashboard');
});

it('normalizes stored urls to the application origin', function () {
    config()->set('app.url', 'https://ilmu360.test');

    $request = Request::create('https://evil.example/dashboard/majlis');

    expect(AppFeedbackInput::sanitizePageUrl('https://evil.example/dashboard/majlis', $request))
        ->toBe('https://ilmu360.test/dashboard/majlis')
        ->and(AppFeedbackInput::sanitizePageUrl('HTTPS://ILMU360.TEST/Majlis', $request))
        ->toBe('https://ilmu360.test/Majlis');
});

it('rejects external, credential-bearing, and tokenized page urls', function () {
    config()->set('app.url', 'https://ilmu360.test');

    expect(AppFeedbackInput::sanitizePageUrl('https://evil.example/majlis'))->toBeNull()
        ->and(AppFeedbackInput::sanitizePageUrl('https://user:pass@ilmu360.test/majlis'))->toBeNull()
        ->and(AppFeedbackInput::sanitizePageUrl('/dashboard'))->toBe('https://ilmu360.test/dashboard')
        ->and(AppFeedbackInput::sanitizePageUrl('/sumbangan'))->toBe('https://ilmu360.test/sumbangan')
        ->and(AppFeedbackInput::sanitizePageUrl('/majlis/contoh/pas/abc'))->toBeNull()
        ->and(AppFeedbackInput::sanitizePageUrl('/majlis/contoh/pendaftaran/abc'))->toBeNull()
        ->and(AppFeedbackInput::sanitizePageUrl('/maklum-balas'))->toBeNull();
});

it('always stores sanitized technical diagnostics', function () {
    Notification::fake();

    $user = User::factory()->create();

    $feedback = app(SubmitAppFeedbackAction::class)->handle($user, [
        'submission_key' => (string) Str::uuid(),
        'category' => AppFeedbackCategory::Bug->value,
        'title' => 'Ujian diagnostik',
        'description' => 'Ini ialah ujian diagnostik maklum balas.',
    ], request());

    expect($feedback->diagnostics)->toBeArray()
        ->and($feedback->diagnostics)->toHaveKey('user_agent')
        ->and($feedback->diagnostics)->not->toHaveKey('ip_address');
});

it('does not expose internal notes or diagnostics on the member page', function () {
    $user = User::factory()->create();

    $feedback = AppFeedback::factory()->create([
        'reporter_id' => $user->getKey(),
        'title' => 'Maklum balas awam',
        'description' => 'Penerangan yang boleh dilihat oleh penghantar.',
        'internal_notes' => 'Nota dalaman yang sangat sensitif.',
        'diagnostics' => ['user_agent' => 'Sensitive browser agent'],
    ]);

    $this->actingAs($user)
        ->get('/maklum-balas')
        ->assertSuccessful()
        ->assertSee('Maklum balas awam')
        ->assertDontSee('Nota dalaman yang sangat sensitif.')
        ->assertDontSee('Sensitive browser agent')
        ->assertDontSee('/storage/');
});

it('bounds reporter feedback pagination and rejects malformed account identifiers', function (): void {
    $reader = app(\App\Features\Feedback\Api\AppFeedbackReader::class);
    $reporter = User::factory()->create();
    $id = (string) $reporter->getKey();
    $feedback = AppFeedback::factory()->create(['reporter_id' => $id]);

    $page = $reader->pageForReporter($id, PHP_INT_MAX, PHP_INT_MAX);

    expect($page->perPage)->toBe(100)
        ->and($page->items)->toBeEmpty()
        ->and($page->total)->toBe(1)
        ->and($reader->recentForReporter($id, 0))->toBeEmpty()
        ->and($reader->pageForReporter('invalid')->items)->toBeEmpty()
        ->and($reader->recentForReporter('invalid'))->toBeEmpty()
        ->and($reader->countsByStatusForReporter('invalid'))->toBeEmpty()
        ->and($reader->findForReporter('invalid', (string) $feedback->getKey()))->toBeNull();
});
