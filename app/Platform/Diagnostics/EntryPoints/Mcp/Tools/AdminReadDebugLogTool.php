<?php

declare(strict_types=1);

namespace App\Platform\Diagnostics\EntryPoints\Mcp\Tools;

use App\Platform\Mcp\Tools\Admin\AbstractAdminTool;
use App\Platform\Mcp\Tools\Concerns\ReadsDebugLog;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class AdminReadDebugLogTool extends AbstractAdminTool
{
    use ReadsDebugLog;

    #[\Override]
    protected string $name = 'admin-read-debug-log';

    #[\Override]
    protected string $title = 'Read Debug Log';

    #[\Override]
    protected string $description = 'Read recent filtered lines from the application debug log. Defaults to `mcp.tool_execution` so you can inspect MCP tool execution traces. Set `all=true` to request up to 5000 matches within the latest 8 MiB and 1 MiB response limit.';

    public function handle(Request $request): ResponseFactory|Response
    {
        return $this->structuredResponse(function () use ($request): array {
            $user = $this->authorizeAdmin($request);
            abort_unless($user->hasGlobalAdminAccess(), 403);

            $validated = $this->validateArguments($request, [
                'filter' => ['nullable', 'string', 'max:256'],
                'lines' => ['nullable', 'integer', 'min:1', 'max:5000'],
                'all' => ['nullable', 'boolean'],
            ]);

            $filter = array_key_exists('filter', $validated) && is_string($validated['filter'])
                ? $validated['filter']
                : 'mcp.tool_execution';
            $lines = is_int($validated['lines'] ?? null) ? $validated['lines'] : 500;
            $all = (bool) ($validated['all'] ?? false);

            return $this->readFilteredDebugLog($filter, $lines, $all);
        });
    }

    /**
     * @return array<string, Type>
     */
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return $this->debugLogInputSchema($schema);
    }

    /**
     * @return array<string, Type>
     */
    #[\Override]
    public function outputSchema(JsonSchema $schema): array
    {
        return $this->debugLogOutputSchema($schema);
    }
}
