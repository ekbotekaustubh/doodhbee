<?php
declare(strict_types=1);

namespace App\Core;

final class Router
{
    private array $routes = [];

    public function get(string $pattern, array|callable $handler, array $middleware = []): void
    {
        $this->addRoute('GET', $pattern, $handler, $middleware);
    }

    public function post(string $pattern, array|callable $handler, array $middleware = []): void
    {
        $this->addRoute('POST', $pattern, $handler, $middleware);
    }

    public function put(string $pattern, array|callable $handler, array $middleware = []): void
    {
        $this->addRoute('PUT', $pattern, $handler, $middleware);
    }

    public function delete(string $pattern, array|callable $handler, array $middleware = []): void
    {
        $this->addRoute('DELETE', $pattern, $handler, $middleware);
    }

    public function patch(string $pattern, array|callable $handler, array $middleware = []): void
    {
        $this->addRoute('PATCH', $pattern, $handler, $middleware);
    }

    public function any(string $pattern, array|callable $handler, array $middleware = []): void
    {
        $this->addRoute('ANY', $pattern, $handler, $middleware);
    }

    private function addRoute(string $method, string $pattern, array|callable $handler, array $middleware): void
    {
        $normalizedPattern = '/' . trim($pattern, '/');
        if ($normalizedPattern !== '/') {
            $regex = preg_replace('/\{([a-zA-Z0-9_]+)\}/', '(?P<$1>[^/]+)', $normalizedPattern);
            $regex = '#^' . $regex . '$#';
        } else {
            $regex = '#^/$#';
        }

        $this->routes[] = [
            'method' => $method,
            'pattern' => $normalizedPattern,
            'regex' => $regex,
            'handler' => $handler,
            'middleware' => $middleware,
        ];
    }

    public function dispatch(Request $request): void
    {
        $method = $request->method();
        $path = '/' . trim($request->path(), '/');

        // Enforce CSRF token protection on non-API state-changing requests
        if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            if (!str_starts_with($path, '/api')) {
                if (!$request->validateCsrf()) {
                    http_response_code(419);
                    Auth::flash('error', 'Your session or security token expired. Please try again.');
                    Response::redirect($_SERVER['HTTP_REFERER'] ?? url('/login'));
                    return;
                }
            } else {
                // API CSRF Protection: If an external HTTP call mutates state via session cookies rather than a Bearer token,
                // enforce X-CSRF-Token or X-Requested-With header to eliminate Cross-Site Request Forgery.
                $isPublicAuth = in_array($path, [
                    '/api/auth/login',
                    '/api/auth/register',
                    '/api/auth/forgot-password',
                    '/api/auth/reset-password',
                    '/api/admin/auth/login',
                ], true);
                $isPublicWebhook = str_starts_with($path, '/api/webhooks/');
                if (!$request->isInternal() && !$isPublicAuth && !$isPublicWebhook && !$request->hasBearerToken()) {
                    $hasAntiCsrfHeader = strtolower((string)$request->getHeader('x-requested-with')) === 'xmlhttprequest';
                    if (!$hasAntiCsrfHeader && !$request->validateCsrf()) {
                        Response::json([
                            'success' => false,
                            'error' => 'CSRF verification failed: State-changing API requests using session cookies require an X-CSRF-Token or X-Requested-With header. Alternatively, use Bearer token authentication.',
                            'code' => 'CSRF_ERROR'
                        ], 419);
                    }
                }
            }
        }

        foreach ($this->routes as $route) {
            $isHeadForGet = ($method === 'HEAD' && $route['method'] === 'GET');
            if ($route['method'] !== 'ANY' && $route['method'] !== $method && !$isHeadForGet) {
                continue;
            }

            if (preg_match($route['regex'], $path, $matches)) {
                // Apply middleware
                foreach ($route['middleware'] as $mw) {
                    $this->runMiddleware($mw);
                }

                // Extract named params
                $params = [];
                foreach ($matches as $k => $v) {
                    if (is_string($k)) {
                        $params[$k] = $v;
                    }
                }

                $handler = $route['handler'];
                if (is_callable($handler)) {
                    $handler($request, $params);
                    return;
                }

                if (is_array($handler) && count($handler) === 2) {
                    [$class, $action] = $handler;
                    $controller = new $class();
                    $controller->$action($request, $params);
                    return;
                }
            }
        }

        // 404
        http_response_code(404);
        if (str_starts_with($path, '/api') || str_contains((string)($request->getHeader('accept') ?? ''), 'application/json')) {
            Response::json([
                'success' => false,
                'error' => "API endpoint not found: {$method} {$path}",
                'code' => 'NOT_FOUND'
            ], 404);
        }
        View::render('errors/404', ['path' => $path], 'main');
    }

    private function runMiddleware(string $middleware): void
    {
        match ($middleware) {
            'tenant' => Auth::requireTenant(),
            'admin' => Auth::requireAdmin(),
            'api.tenant' => Auth::requireApiTenant(),
            'api.admin' => Auth::requireApiAdmin(),
            default => null,
        };
    }
}
