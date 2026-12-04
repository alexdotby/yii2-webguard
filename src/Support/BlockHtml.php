<?php

/**
 * Формирование HTML и HTTP-строк страницы блокировки.
 *
 * Перенос AdvancedWebGuardUtils::buildBlockHtml()/getHttpStatusLine()/
 * buildBlockHtmlNginx() в виде чистых функций.
 *
 * @package alexdotby\webguard\Support
 */

namespace alexdotby\webguard\Support;

final class BlockHtml
{
    /** @var array<int, string> Карта HTTP-код → статусная строка */
    const STATUS_LINES = [
        403 => '403 Forbidden',
        404 => '404 Not Found',
        503 => '503 Service Unavailable',
    ];

    /** @var string Плейсхолдер виджета капчи в шаблоне */
    const CAPTCHA_PLACEHOLDER = '{{captcha_widget}}';

    /**
     * Статусная строка по коду (неизвестный код → 403).
     *
     * @param int $code
     * @return string
     */
    public static function statusLine($code)
    {
        return isset(self::STATUS_LINES[$code]) ? self::STATUS_LINES[$code] : self::STATUS_LINES[403];
    }

    /**
     * Приводит код статуса к одному из поддерживаемых значений.
     *
     * @param int $code
     * @return int
     */
    public static function normalizeStatus($code)
    {
        return isset(self::STATUS_LINES[$code]) ? (int) $code : 403;
    }

    /**
     * Формирует HTML страницы блокировки.
     *
     * Если $message начинается с '<' (после trim) — считается готовым HTML
     * и возвращается как есть (так работало и в плагине). Иначе оборачивается
     * в минимальный шаблон с экранированием.
     *
     * @param string $message
     * @param int    $httpStatus
     * @return string
     */
    public static function build($message, $httpStatus = 403)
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
     *
     * @param string $template
     * @param string $widget
     * @return string
     */
    public static function withCaptcha($template, $widget)
    {
        return str_replace(self::CAPTCHA_PLACEHOLDER, $widget, $template);
    }

    /**
     * Убирает плейсхолдер капчи из шаблона (жёсткая блокировка).
     *
     * @param string $template
     * @return string
     */
    public static function withoutCaptcha($template)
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
     * @param string $html
     * @return string
     */
    public static function escapeForNginx($html)
    {
        $html = str_replace('\\', '\\\\', $html);
        $html = str_replace('"', '\\"', $html);
        $html = str_replace('$', '\\$', $html);
        $html = str_replace('{', '\\{', $html);
        $html = str_replace('}', '\\}', $html);

        return $html;
    }
}
