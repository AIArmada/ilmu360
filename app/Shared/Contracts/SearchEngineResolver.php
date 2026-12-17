<?php

declare(strict_types=1);

namespace App\Shared\Contracts;

interface SearchEngineResolver
{
    public function activeDriver(): string;

    public function usesScout(): bool;

    public function usesTypesense(): bool;

    public function isRemoteEngineAvailable(): bool;

    public function admitRemoteSearch(): ?string;

    public function recordRemoteSuccess(string $admission): void;

    public function recordRemoteFailure(string $admission): void;

    public function resultLimit(): int;
}
