<?php

declare(strict_types=1);

namespace acme\webguard\Support;

/**
 * Формирование HTML и HTTP-строк страницы блокировки.
 *
 * Перенос AdvancedWebGuardUtils::buildBlockHtml()/getHttpStatusLine()/
 * buildBlockHtmlNginx() в виде чистых функций.
 *
 * @package acme\webguard\Support
 */
final class BlockHtml
{
    /** @var array<int, string> Карта HTTP-код → статусная строка */
    public const STATUS_LINES = [
        403 => '403 Forbidden',
        404 => '404 Not Found',
        503 => '503 Service Unavailable',
    ];

    /** @var string Плейсхолдер виджета капчи в шаблоне */
    public const CAPTCHA_PLACEHOLDER = '{{captcha_widget}}';

    /**
     * Статусная строка по коду (неизвестный код → 403).
     */
    public static function statusLine(int $code): string
    {
        return self::STATUS_LINES[$code] ?? self::STATUS_LINES[403];
    }

    /**
     * Приводит код статуса к одному из поддерживаемых значений.
     */
    public static function normalizeStatus(int $code): int
    {
        return isset(self::STATUS_LINES[$code]) ? $code : 403;
    }

    /**
     * Формирует HTML страницы блокировки.
     *
     * Если $message начинается с '<' (после trim) — считается готовым HTML
     * и возвращается как есть (так работало и в плагине). Иначе оборачивается
     * в минимальный шаблон с экранированием.
     */
    public static function build(string $message, int $httpStatus = 403): string
    {
        $trimmed = trim($message);

        if ($trimmed !== '' && $trimmed[0] === '<') {
            return $message;
        }

        $statusLine = self::statusLine($httpStatus);

        return '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta name="robots" content="noindex, nofollow"><title>'
            . htmlspecialchars($statusLine, ENT_QUOTES, 'UTF-8')
            . '</title></head><body><p>'
            . htmlspecialchars($message, ENT_QUOTES, 'UTF-8')
            . '</p></body></html>';
    }

    /**
     * Вставляет виджет капчи в шаблон вместо плейсхолдера.
     *
     * Если плейсхолдера нет — возвращает шаблон без изменений (как в плагине
     * str_replace работал и в этом случае).
     */
    public static function withCaptcha(string $template, string $widget): string
    {
        return str_replace(self::CAPTCHA_PLACEHOLDER, $widget, $template);
    }

    /**
     * Убирает плейсхолдер капчи из шаблона (жёсткая блокировка).
     */
    public static function withoutCaptcha(string $template): string
    {
        return str_replace(self::CAPTCHA_PLACEHOLDER, '', $template);
    }

    /**
     * Экранирует HTML для вставки в nginx-директиву set с двойными кавычками.
     *
     * Nginx не поддерживает escape-последовательности в одинарных кавычках,
     * поэтому экранируем \, ", $, {, } — порядок важен.
     *
     * @deprecated используется только при генерации set-директивы (старый путь);
     *             актуальная синхронизация пишет статический HTML-файл.
     */
    public static function escapeForNginx(string $html): string
    {
        $html = str_replace('\\', '\\\\', $html);
        $html = str_replace('"', '\\"', $html);
        $html = str_replace('$', '\\$', $html);
        $html = str_replace('{', '\\{', $html);
        $html = str_replace('}', '\\}', $html);

        return $html;
    }
}
