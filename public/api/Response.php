<?php
/**
 * Helper class for JSON standardized responses.
 */
class Response {
    private const ALLOWED_ORIGINS = [
        'https://asisve.org',
        'https://www.asisve.org',
        'http://localhost:4321',
        'http://127.0.0.1:4321',
    ];

    /**
     * Send CORS headers strictly for allowlisted origins.
     */
    public static function sendCorsHeaders(): void {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Vary: Origin');

        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '' && in_array($origin, self::ALLOWED_ORIGINS, true)) {
            header("Access-Control-Allow-Origin: $origin");
            header('Access-Control-Allow-Methods: POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type');
        }
    }

    /**
     * Handle CORS preflight requests safely.
     */
    public static function handlePreflight(): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            self::sendCorsHeaders();
            http_response_code(204);
            exit;
        }
    }

    /**
     * Set JSON headers and output the standardized response.
     */
    public static function json($success, $message, $data = [], $code = 200) {
        self::sendCorsHeaders();

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }

        http_response_code($code);

        echo json_encode([
            'success' => $success,
            'message' => $message,
            'data'    => $data,
            'ts'      => time()
        ]);
        exit;
    }

    /**
     * Send an error response.
     */
    public static function error($message, $code = 400, $data = []) {
        self::json(false, $message, $data, $code);
    }
}
