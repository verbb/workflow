<?php
namespace verbb\workflow\helpers;

use Craft;
use craft\console\controllers\McpController as ConsoleMcpController;
use craft\controllers\McpController;

/**
 * Keeps submissions out of Craft's MCP server (Craft 5.12+) for users who can't view them.
 *
 * Craft's generic MCP tools, such as `search_query` and `elements_list`, query every registered element type and only
 * check `canView()` on the page they return. Pagination is worked out before that check, so it would reveal how many
 * submissions match a search. Workflow's own MCP tools authorize each submission against the user's Workflow role
 * instead, because reviewers don't need the Submissions permission.
 */
class McpBoundary
{
    // Static Methods
    // =========================================================================

    public static function restrictsSubmissionQueries(): bool
    {
        if (self::$_authorizing) {
            return false;
        }

        // Neither controller class exists before Craft 5.12, which `instanceof` allows.
        $controller = Craft::$app->controller;

        if (!$controller instanceof McpController && !$controller instanceof ConsoleMcpController) {
            return false;
        }

        $user = Craft::$app->getUser()->getIdentity();

        return !$user || !$user->can('workflow-overview') || !$user->can('accessPlugin-workflow');
    }

    /**
     * Runs a Workflow MCP tool that checks the user's access to each submission itself.
     */
    public static function authorizeSubmissions(callable $callback): mixed
    {
        $authorizing = self::$_authorizing;
        self::$_authorizing = true;

        try {
            return $callback();
        } finally {
            self::$_authorizing = $authorizing;
        }
    }


    // Properties
    // =========================================================================

    private static bool $_authorizing = false;
}
