<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Auth;
use App\Core\Env;
use App\Core\Request;

final class ApiDocsController extends ApiBaseController
{
    private function guardDocsAccess(): void
    {
        if (Env::isProduction() && !Env::isDebug() && !Auth::isAdmin() && !Auth::isTenantAdmin()) {
            $this->jsonError('API documentation is restricted in production.', 403, 'FORBIDDEN');
        }
    }

    public function ui(Request $request): void
    {
        $this->guardDocsAccess();
        $filePath = dirname(__DIR__, 3) . '/docs/index.html';
        if (!file_exists($filePath)) {
            $this->jsonError('Swagger UI documentation file not found.', 404);
            return;
        }

        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
        }
        readfile($filePath);

        if (defined('DOODHBEE_TEST_RUNNER')) {
            return;
        }
        exit;
    }

    public function spec(Request $request): void
    {
        $this->guardDocsAccess();
        $filePath = dirname(__DIR__, 3) . '/docs/openapi.json';
        if (!file_exists($filePath)) {
            $this->jsonError('OpenAPI specification not found.', 404);
            return;
        }

        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Access-Control-Allow-Origin: *');
        }
        readfile($filePath);

        if (defined('DOODHBEE_TEST_RUNNER')) {
            return;
        }
        exit;
    }
}
