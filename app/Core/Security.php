<?php
declare(strict_types=1);

namespace App\Core;

final class Security
{
    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function csrf(): string
    {
        return (string) ($_SESSION['_csrf'] ?? '');
    }

    public static function verifyCsrf(): void
    {
        $token = (string) ($_POST['_csrf'] ?? '');

        if ($token === '' || !hash_equals(self::csrf(), $token)) {
            http_response_code(419);
            $isAjax = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
                || str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

            if ($isAjax) {
                header('Content-Type: application/json; charset=UTF-8');
                header('Cache-Control: no-store');
                echo json_encode(
                    ['success' => false, 'message' => 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید و دوباره تلاش کنید.', 'field' => 'csrf'],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                );
                return;
            }

            exit('درخواست نامعتبر است.');
        }
    }

    public static function redirect(string $path): never
    {
        if ($path !== '' && $path[0] === '/') {
            $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');

            if ($base !== '' && $base !== '/' && strncasecmp($path, $base, strlen($base)) !== 0) {
                $path = $base . $path;
            }
        }

        header('Location: ' . $path);
        exit;
    }
}
