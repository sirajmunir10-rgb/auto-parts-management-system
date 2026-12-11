<?php
/**
 * Activity log helper.
 *
 * Ye function kabhi exception nahi phenkta. Agar log likhne mein koi masla
 * aaye to sirf error_log mein likhta hai, taake asli kaam (sale, login,
 * return wagaira) na ruke.
 *
 * Istemal:
 *   log_activity($pdo, 'SALE', 'Bill #5, total 2000.00');
 *   log_activity($pdo, 'LOGIN_FAILED', 'Galat password',
 *                ['id' => null, 'name' => $username, 'role' => null]);
 *
 * Password ya koi secret yahan kabhi na bhejein.
 */

if (!function_exists('log_activity')) {

    function log_activity(PDO $pdo, string $action, string $details = '', ?array $actor = null): void
    {
        try {

            $session = (isset($_SESSION) && is_array($_SESSION)) ? $_SESSION : [];

            if ($actor !== null) {
                $userId = array_key_exists('id', $actor) ? $actor['id'] : null;
                $userName = $actor['name'] ?? null;
                $role = $actor['role'] ?? null;
            } else {
                $userId = $session['user_id'] ?? null;
                $userName = $session['user_name'] ?? ($session['username'] ?? null);
                $role = $session['user_role'] ?? null;
            }

            $clean = function ($value, int $max): ?string {
                if ($value === null) {
                    return null;
                }

                $text = preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string)$value);

                if ($text === null) {
                    $text = '';
                }

                return mb_substr($text, 0, $max);
            };

            $stmt = $pdo->prepare("
                INSERT INTO audit_logs
                (user_id, user_name, user_role, action, details, ip_address)
                VALUES (?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $userId !== null ? (int)$userId : null,
                $clean($userName, 100),
                $clean($role, 20),
                $clean($action, 40),
                $details !== '' ? $clean($details, 500) : null,
                $clean($_SERVER['REMOTE_ADDR'] ?? null, 45)
            ]);

        } catch (Throwable $e) {
            error_log('log_activity failed: ' . $e->getMessage());
        }
    }
}