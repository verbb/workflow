<?php

// Calls an MCP tool inside the request worker, as Craft's MCP controller would after authenticating the user.
// Tools run with the controller set, so query boundaries that check for an MCP request apply.
$mcpCall = $input['mcp'];
$mcp = $app->get('mcp');
$app->controller = new craft\controllers\McpController('mcp', $app);
$mcp->tokenScopes = $mcpCall['scopes'] ?? null;
$container = $mcp->getCapabilityContainer();
$mcpArguments = $mcpCall['arguments'] ?? [];
$mcpContext = fn(string $name) => new Mcp\Server\RequestContext(
    new Mcp\Server\Session\Session(new Mcp\Server\Session\InMemorySessionStore()),
    new Mcp\Schema\Request\CallToolRequest($name, $mcpArguments),
);
try {
    $mcpTools = $container->get(verbb\workflow\integrations\SubmissionMcpTools::class);
    $mcpElements = $container->get(craft\mcp\capabilities\Elements::class);
    $mcpResult = match ($mcpCall['tool']) {
        'workflow_submissions_list' => $mcpTools->listSubmissions(...$mcpArguments),
        'workflow_submissions_get' => $mcpTools->getSubmission(...$mcpArguments),
        'workflow_submissions_approve' => $mcpTools->approve(...$mcpArguments),
        'workflow_submissions_reject' => $mcpTools->reject(...$mcpArguments),
        'elements_list' => $mcpElements->list($mcpContext('elements_list'), ...$mcpArguments)->structuredContent,
        'elements_get' => $mcpElements->get(...$mcpArguments),
        'elements_update' => $mcpElements->update(...$mcpArguments),
        'elements_delete' => $mcpElements->delete(...$mcpArguments),
        'search_query' => $container->get(craft\mcp\capabilities\Search::class)->query($mcpContext('search_query'), ...$mcpArguments)->structuredContent,
        'discover' => (function() use ($app, $mcp, $mcpCall) {
            $discovery = new craft\mcp\CapabilityDiscovery($app->getConfig()->getGeneral(), $mcp->getCapabilityRegistry());
            $state = match ($mcpCall['server'] ?? 'http') {
                'stdio' => $discovery->discoverStdio(CRAFT_BASE_PATH, []),
                'public' => $discovery->discoverPublic(CRAFT_BASE_PATH, []),
                default => $discovery->discover(CRAFT_BASE_PATH, []),
            };
            return array_map(fn($reference) => ['annotations' => $reference->tool->annotations?->jsonSerialize(), 'inputSchema' => $reference->tool->inputSchema], $state->getTools());
        })(),
        'schema' => $mcpElements->schema($mcpArguments['type']),
    };
    $out['mcp'] = ['result' => $mcpResult];
} catch (Mcp\Exception\ToolCallException $e) {
    $out['mcp'] = ['error' => $e->getMessage()];
} finally {
    // The worker inspects the outcome afterwards, outside the MCP request.
    $app->controller = null;
}
