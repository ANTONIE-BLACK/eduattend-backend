<?php

class Request
{
    /** @return array<string,mixed> */
    public static function body(): array
    {
        $raw = file_get_contents('php://input');
        $data = json_decode((string)$raw, true);
        return is_array($data) ? $data : [];
    }
}
