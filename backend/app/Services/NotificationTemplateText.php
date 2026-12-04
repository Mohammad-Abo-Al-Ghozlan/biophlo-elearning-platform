<?php

namespace App\Services;

use App\Enums\NotificationEvent;

final class NotificationTemplateText
{
    private const TOKEN = '/\{\{[ \t]*([a-z][a-z0-9_]*)[ \t]*\}\}/';

    public static function isValid(string $text, NotificationEvent $event): bool
    {
        preg_match_all(self::TOKEN, $text, $tokens);
        $literal = preg_replace(self::TOKEN, '', $text) ?? '';

        return array_diff($tokens[1], $event->placeholders()) === []
            && strpbrk($literal, '{}<>') === false;
    }

    /** @param array<string, string> $payload */
    public static function render(string $text, array $payload): string
    {
        return preg_replace_callback(self::TOKEN, fn (array $token): string => $payload[$token[1]], $text) ?? '';
    }
}
