<?php

declare(strict_types=1);

namespace App\Features\Mcp\EntryPoints\Mcp\Methods;

use App\Features\Mcp\Services\McpDocumentationContext;
use App\Features\Mcp\Services\McpDocumentationPreflight;
use App\Features\Mcp\Services\VerifiedDocumentationCatalog;
use App\Platform\Mcp\Methods\Concerns\BuildsToolJsonRpcResponse;
use App\Platform\Mcp\Methods\Concerns\LogsMcpToolExecution;
use Generator;
use Illuminate\Container\Container;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Contracts\Errable;
use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Throwable;

class CallToolWithDocumentationPreflight extends CallTool implements Errable, Method
{
    use BuildsToolJsonRpcResponse;
    use LogsMcpToolExecution;

    /**
     * @return JsonRpcResponse|Generator<JsonRpcResponse>
     *
     * @throws JsonRpcException
     */
    #[\Override]
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $name = $request->get('name');
        if (! is_string($name)) {
            return parent::handle($request, $context);
        }

        $tool = $context
            ->tools()
            ->first(
                fn ($tool): bool => $tool->name() === $name,
                fn () => throw new JsonRpcException(
                    "Tool [{$name}] not found.",
                    -32602,
                    $request->id,
                ));

        $startedAt = microtime(true);
        $toolName = $tool->name();
        $this->logToolExecutionStarted($request, $toolName, 'admin');

        $container = Container::getInstance();

        /** @var Request $mcpRequest */
        $mcpRequest = $container->make('mcp.request');

        try {
            McpDocumentationContext::keys($mcpRequest);
        } catch (ValidationException) {
            throw new JsonRpcException('Invalid or ambiguous MCP session metadata.', -32602, $request->id);
        }

        /** @var McpDocumentationPreflight $documentationPreflight */
        $documentationPreflight = $container->make(McpDocumentationPreflight::class);
        $transport = $container->bound('mcp.transport')
            ? $container->make('mcp.transport')
            : null;

        if ($documentationPreflight->shouldBlockOperationalToolCall($mcpRequest, $toolName, $transport)) {
            /** @var VerifiedDocumentationCatalog $catalog */
            $catalog = $container->make(VerifiedDocumentationCatalog::class);
            $guideDocument = $catalog->fetch(McpDocumentationPreflight::GUIDE_DOCUMENT_ID);

            if ($guideDocument !== null) {
                $documentationPreflight->markGuideInContext($mcpRequest);
                $this->logToolExecutionBlocked($request, $toolName, 'admin', 'documentation_preflight');

                return $this->toJsonRpcResponse(
                    $request,
                    $documentationPreflight->guideInjectionResponse($toolName, $guideDocument),
                    $this->serializable($tool),
                );
            }

            $this->logToolExecutionBlocked($request, $toolName, 'admin', 'documentation_preflight');

            throw new JsonRpcException('Required MCP documentation is unavailable.', -32603, $request->id);
        }

        try {
            $response = parent::handle($request, $context);

            $this->logToolExecutionCompleted(
                $request,
                $toolName,
                'admin',
                $response instanceof Generator,
                $startedAt,
            );

            return $response;
        } catch (Throwable $exception) {
            $this->logToolExecutionFailed($request, $toolName, 'admin', $exception, $startedAt);

            throw $exception;
        }
    }
}
