<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Livewire\Pages\Dashboard\Events;

use App\Features\Contributions\Api\ContributionUpdateContextReader;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\EntryPoints\Livewire\Pages\SuggestUpdate;
use App\Features\Contributions\EntryPoints\Ui\ContributionSubjectPresenter;
use App\Features\Events\Models\Event;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;

#[Layout('layouts.app')]
class Edit extends SuggestUpdate
{
    public function mount(
        ?string $subjectType = null,
        ?string $subjectId = null,
        ?ContributionUpdateContextReader $contributionUpdateContextReader = null,
        ?ContributionSubjectPresenter $contributionSubjectPresenter = null,
        ?Event $event = null,
        ?string $returnTo = null,
    ): void {
        $user = auth()->user();

        abort_unless(
            $event instanceof Event
            && $user instanceof User
            && $user->can('update', $event),
            403,
        );

        parent::mount(
            ContributionSubjectType::Event->publicRouteSegment(),
            filled($event->slug) ? (string) $event->slug : (string) $event->getKey(),
            $contributionUpdateContextReader ?? app(ContributionUpdateContextReader::class),
            $contributionSubjectPresenter ?? app(ContributionSubjectPresenter::class),
        );

        $this->subjectPresentation['redirect_url'] = $this->resolveReturnUrl($event, $returnTo ?? request()->query('return_to'));
    }

    public function hydrate(): void
    {
        $event = $this->entity;
        $user = auth()->user();

        abort_unless(
            $event instanceof Event
            && $user instanceof User
            && $user->can('update', $event)
            && $user->can('view', $event),
            403,
        );

        abort_unless($user->canSubmitDirectoryFeedback(), 403, $user->directoryFeedbackBanMessage());
    }

    public function render(): View
    {
        return view('livewire.pages.dashboard.events.edit');
    }

    public function rendering(object $view): void
    {
        if (method_exists($view, 'title')) {
            $view->title(__('Edit Event').' - '.config('app.name'));
        }
    }

    private function isAllowedReturnOrigin(string $scheme, string $host, ?int $port): bool
    {
        $candidatePort = $port ?? ($scheme === 'https' ? 443 : 80);

        if ($this->originMatches(
            $scheme,
            $host,
            $candidatePort,
            request()->getScheme(),
            request()->getHost(),
            (int) request()->getPort(),
        )) {
            return true;
        }

        $appUrl = config('app.url');

        if (! is_string($appUrl)) {
            return false;
        }

        $appParts = parse_url($appUrl);

        if (! is_array($appParts)) {
            return false;
        }

        $appScheme = $appParts['scheme'] ?? null;
        $appHost = $appParts['host'] ?? null;

        if (! is_string($appScheme) || ! is_string($appHost)) {
            return false;
        }

        $appPort = $appParts['port'] ?? ($appScheme === 'https' ? 443 : 80);

        return $this->originMatches(
            $scheme,
            $host,
            $candidatePort,
            $appScheme,
            $appHost,
            (int) $appPort,
        );
    }

    private function originMatches(
        string $scheme,
        string $host,
        int $port,
        string $expectedScheme,
        string $expectedHost,
        int $expectedPort,
    ): bool {
        return $scheme === $expectedScheme
            && strcasecmp($host, $expectedHost) === 0
            && $port === $expectedPort;
    }

    private function resolveReturnUrl(Event $event, mixed $returnTo): string
    {
        $fallback = route('events.show', $event);
        $candidate = $returnTo;

        if (! is_string($candidate) || trim($candidate) === '') {
            return $fallback;
        }

        $candidate = trim($candidate);

        if (str_contains($candidate, '\\') || preg_match('/[\x00-\x1f\x7f]/', $candidate)) {
            return $fallback;
        }

        if (str_starts_with($candidate, '/')) {
            if (str_starts_with($candidate, '//')) {
                return $fallback;
            }

            $path = parse_url($candidate, PHP_URL_PATH);

            if (! is_string($path)) {
                return $fallback;
            }

            $normalized = url($candidate);
        } else {
            $parts = parse_url($candidate);

            if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
                return $fallback;
            }

            $scheme = $parts['scheme'] ?? null;
            $host = $parts['host'] ?? null;
            $port = $parts['port'] ?? null;

            if (
                ! is_string($scheme)
                || ! in_array($scheme, ['http', 'https'], true)
                || ! is_string($host)
                || ! $this->isAllowedReturnOrigin($scheme, $host, $port)
            ) {
                return $fallback;
            }

            $path = $parts['path'] ?? null;

            if (! is_string($path)) {
                return $fallback;
            }

            $normalized = $candidate;
        }

        foreach ([
            '/dashboard',
            '/majlis',
            '/institusi',
            '/penceramah',
            '/rujukan',
            '/organisasi-awam',
            '/tempat',
            '/lokasi',
            '/siri',
        ] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return $normalized;
            }
        }

        return $fallback;
    }
}
