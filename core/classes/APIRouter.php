<?php
/**
 * REST API Router
 * Handles all API requests with versioning
 */

namespace Modular\API;

class Router {
    private $db;
    private $routes = [];
    private $middleware = [];
    private $csrfExempt = [];
    
    public function __construct($db) {
        $this->db = $db;
    }
    
    public function addRoute($method, $path, $handler, $middleware = []) {
        $this->routes[] = [
            'method' => strtoupper($method),
            'path' => $path,
            'handler' => $handler,
            'middleware' => $middleware
        ];
    }
    
    public function addMiddleware($name, $callback) {
        $this->middleware[$name] = $callback;
    }
    
    /** Paths (as given to addRoute, {params} allowed) that skip the CSRF check. */
    public function csrfExempt(array $paths): void {
        $this->csrfExempt = array_merge($this->csrfExempt, $paths);
    }

    private function csrfRequired(string $path, string $method): bool {
        if (!in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true)) {
            return false;
        }
        foreach ($this->csrfExempt as $exempt) {
            if ($exempt === $path || preg_match($this->pathToRegex($exempt), $path)) {
                return false;
            }
        }
        // A request that authenticates with an Authorization: Bearer header carries no
        // ambient browser credential, so there is nothing to forge across sites.
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        if (isset($headers['Authorization']) && stripos($headers['Authorization'], 'Bearer ') === 0
            && trim(substr($headers['Authorization'], 7)) !== '') {
            // (An empty bearer is no credential: the auth middleware refuses it and it gets no exemption.)
            return false;
        }
        return true;
    }

    public function handle($method, $path) {
        $path = parse_url($path, PHP_URL_PATH);

        if ($this->csrfRequired($path, $method)) {
            $ok = function_exists('csrf_verify') ? csrf_verify() : false;
            if (!$ok) {
                return $this->jsonResponse(['error' => 'Invalid or missing CSRF token'], 403);
            }
        }
        
        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            
            $pattern = $this->pathToRegex($route['path']);
            if (preg_match($pattern, $path, $matches)) {
                // Run middleware
                foreach ($route['middleware'] as $mwName) {
                    if (isset($this->middleware[$mwName])) {
                        $result = $this->middleware[$mwName]();
                        if ($result !== true) {
                            $code = is_array($result) && isset($result['code']) ? (int) $result['code'] : 401;
                            return $this->jsonResponse($result, $code);
                        }
                    }
                }
                
                // Extract params
                array_shift($matches);
                $params = $matches;
                
                // Call handler
                if (is_callable($route['handler'])) {
                    return call_user_func_array($route['handler'], $params);
                } elseif (is_string($route['handler'])) {
                    list($class, $method) = explode('@', $route['handler']);
                    $instance = new $class($this->db);
                    return call_user_func_array([$instance, $method], $params);
                }
            }
        }
        
        return $this->jsonResponse(['error' => 'Not Found'], 404);
    }
    
    private function pathToRegex($path) {
        $pattern = preg_replace('/\{(\w+)\}/', '([^/]+)', $path);
        return '#^' . $pattern . '$#';
    }
    
    /** $status null keeps a status the handler already set (default 200). */
    public function jsonResponse($data, $status = null) {
        http_response_code($status ?? (http_response_code() ?: 200));
        header('Content-Type: application/json');
        echo json_encode($data, JSON_PRETTY_PRINT);
        exit;
    }
}


