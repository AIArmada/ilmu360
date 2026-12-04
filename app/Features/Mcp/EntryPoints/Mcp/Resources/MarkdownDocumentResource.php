<?php

declare(strict_types=1);

namespace App\Features\Mcp\EntryPoints\Mcp\Resources;

use App\Features\Mcp\Services\McpDocumentationContext;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Resource;

abstract class MarkdownDocumentResource extends Resource
{
    #[\Override]
    protected string $mimeType = 'text/markdown';

    final public function handle(Request $request): Response
    {
        McpDocumentationContext::keys($request);

        $contents = file_get_contents($this->documentAbsolutePath());

        if (! is_string($contents)) {
            return Response::error('Unable to read the markdown documentation resource.');
        }

        $this->markGuideRead($request);

        return Response::text($contents);
    }

    final public function shouldRegister(): bool
    {
        return is_file($this->documentAbsolutePath());
    }

    abstract protected function markGuideRead(Request $request): void;

    abstract protected function documentRelativePath(): string;

    final protected function documentAbsolutePath(): string
    {
        return base_path($this->documentRelativePath());
    }
}
