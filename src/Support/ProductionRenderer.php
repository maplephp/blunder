<?php

namespace MaplePHP\Blunder\Support;

/** @internal Formats diagnostics using only the selected public HTTP status. */
final class ProductionRenderer
{
    /**
     * Return the generic message for the status class.
     * @param int $status Selected response status.
     * @return string A message containing no exception data.
     */
    public static function message(int $status = 500): string
    {
        return $status < 500 ? 'Request failed' : 'Internal Server Error';
    }

    /**
     * Format a generic body without consulting the error or request.
     * @param string $type Handler-selected media type.
     * @param int $status Selected response status.
     * @return string A generic report matching the response media type.
     */
    public static function format(string $type, int $status): string
    {
        $message = self::message($status);
        return match ($type) {
            'application/json; charset=utf-8' => '{"status":"error","message":"' . $message . '"}',
            'application/vnd.api+json' => '{"errors":[{"status":"' . $status . '","title":"' . $message . '"}]}',
            'application/xml; charset=utf-8' => '<?xml version="1.0" encoding="UTF-8"?><xml><message>' . $message . '</message></xml>',
            'text/html; charset=utf-8' => '<!doctype html><html lang="en"><meta charset="utf-8"><title>' . $message .
                '</title><h1>' . $message . '</h1></html>',
            default => $message . PHP_EOL,
        };
    }
}
