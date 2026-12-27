<?php

declare(strict_types=1);

it('requires an explicit analytics preference on the public website and respects withdrawal', function (): void {
    $this->withoutVite();

    $preferences = route('signals.consent.show');
    $page = route('privacy');

    $this->get($page)
        ->assertOk()
        ->assertSee($preferences)
        ->assertDontSee('data-signals-tracker', false);

    $this->get($preferences)
        ->assertOk()
        ->assertSee('tidak dibenarkan');

    $this->post($preferences, ['action' => 'reject_all'])
        ->assertRedirect($preferences);

    $response = $this->post($preferences, ['action' => 'accept_all'])
        ->assertRedirect($preferences);

    $cookies = array_values(array_filter(
        $response->headers->getCookies(),
        static fn ($cookie): bool => str_starts_with($cookie->getName(), 'signals_consent_'),
    ));

    expect($cookies)->toHaveCount(1);

    $name = $cookies[0]->getName();
    $cookie = $response->getCookie($name);

    expect($cookie)->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue();

    $this->withCookie($name, $cookie->getValue())
        ->get($preferences)
        ->assertOk()
        ->assertSee('kini dibenarkan');

    $this->get($page)
        ->assertOk()
        ->assertSee('data-signals-tracker', false)
        ->assertDontSee($cookie->getValue(), false);

    $this->post($preferences, ['action' => 'reject_all'])
        ->assertRedirect($preferences)
        ->assertCookieExpired($name);

    $this->get($page)
        ->assertOk()
        ->assertDontSee('data-signals-tracker', false);
});
