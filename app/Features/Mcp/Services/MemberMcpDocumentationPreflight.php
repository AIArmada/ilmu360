<?php

declare(strict_types=1);

namespace App\Features\Mcp\Services;

use App\Features\Mcp\Api\McpDocumentationAudience;
use App\Features\Mcp\Api\McpDocumentationPreflightState;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Contracts\Transport;
use Laravel\Mcp\Server\Transport\FakeTransporter;

class MemberMcpDocumentationPreflight
{
    public const GUIDE_DOCUMENT_ID = 'docs-member-mcp-guide';

    public const GUIDE_RESOURCE_URI = 'file://docs/ilmu360_mcp_member_agent_guide.md';

    public function __construct(private readonly McpDocumentationPreflightState $preflightState) {}

    public function shouldBlockOperationalToolCall(Request $request, string $toolName, ?Transport $transport = null): bool
    {
        if ($this->isDocumentationTool($toolName)) {
            return false;
        }

        if ($this->hasGuideInContext($request)) {
            return false;
        }

        return ! ($transport instanceof FakeTransporter);
    }

    public function markGuideInContext(Request $request): void
    {
        $this->preflightState->markGuideSeen(McpDocumentationAudience::Member, McpDocumentationContext::keys($request));
    }

    public function hasGuideInContext(Request $request): bool
    {
        return $this->preflightState->hasGuideBeenSeen(McpDocumentationAudience::Member, McpDocumentationContext::keys($request));
    }

    public function isDocumentationTool(string $toolName): bool
    {
        return in_array($toolName, ['search', 'fetch'], true);
    }

    /**
     * @param  array{id: string, title: string, text: string, url: string, metadata: array<string, mixed>}  $guideDocument
     */
    public function guideInjectionResponse(string $toolName, array $guideDocument): ResponseFactory
    {
        $notice = sprintf(
            '[Guide auto-loaded] The member MCP guide has been loaded and the preflight is now satisfied. Re-invoke [%s] to continue.',
            $toolName,
        );

        return Response::make(Response::text($notice."\n\n".$guideDocument['text']))
            ->withStructuredContent([
                'action' => 'documentation_preflight_injected',
                'notice' => $notice,
                'document' => $guideDocument,
                'retry' => [
                    'tool_name' => $toolName,
                    'instructions' => 'Read the guide above, then re-invoke the requested tool.',
                ],
            ]);
    }
}
