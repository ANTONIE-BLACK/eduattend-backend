<?php

class Response
{
    public static function json($data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    /** @param array<string,mixed> $data */
    public static function success(array $data = [], string $message = ''): void
    {
        $payload = array_merge(['success' => true], $data);
        if ($message !== '') {
            $payload['message'] = $message;
        }
        self::json($payload, 200);
    }

    public static function error(string $message, int $status = 400): void
    {
        self::json(['success' => false, 'error' => $message], $status);
    }
}
