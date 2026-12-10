<?php
declare(strict_types=1);

namespace App;

final class View
{
    public static function render(string $tpl, array $vars = [], ?string $layout = 'layout'): string
    {
        $content = self::partial($tpl, $vars);
        if ($layout === null) {
            return $content;
        }
        return self::partial($layout, $vars + ['content' => $content]);
    }

    public static function partial(string $tpl, array $vars = []): string
    {
        $file = APP_ROOT . '/views/' . $tpl . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('view ' . $tpl);
        }
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            include $file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }

    public static function send(string $tpl, array $vars = [], int $status = 200, ?string $layout = 'layout'): never
    {
        $html = self::render($tpl, $vars, $layout);
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        echo $html;
        exit;
    }
}
