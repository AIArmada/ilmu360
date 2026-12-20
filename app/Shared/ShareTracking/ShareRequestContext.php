<?php

declare(strict_types=1);

namespace App\Shared\ShareTracking;

use Illuminate\Http\Request;

final readonly class ShareRequestContext
{
    private function __construct(
        private Request $request,
    ) {}

    public static function fromRequest(Request $request): self
    {
        return new self($request);
    }

    public static function current(): self
    {
        return self::fromRequest(request());
    }

    public function toRequest(): Request
    {
        return $this->request;
    }
}
