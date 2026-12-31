<?php

declare(strict_types=1);

namespace Fedijet\Web;

use Fedijet\Container;
use Fedijet\Log\Log;

/**
 * Outgoing mail for the web client. Global settings steer it:
 *  - web.mail_from:      sender address (fallback: no-reply@<request host>)
 *  - web.mail_spool_dir: when set, mail is written there as .eml instead of
 *                        being sent — handy for testing and debugging.
 */
final class Mail
{
    public static function send(Container $c, string $to, string $subject, string $body, string $fallbackHost): bool
    {
        $from = self::setting($c, 'web.mail_from');
        if ($from === '' || $from === null) {
            $from = 'no-reply@' . preg_replace('/[^a-z0-9.\-]/', '', strtolower($fallbackHost));
        }
        $headers = "From: Fedijet <{$from}>\r\n"
            . "Content-Type: text/plain; charset=utf-8\r\n"
            . "Content-Transfer-Encoding: 8bit";

        $spool = (string) (self::setting($c, 'web.mail_spool_dir') ?? '');
        if ($spool !== '') {
            $file = rtrim($spool, '/') . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.eml';
            $ok = @file_put_contents($file, "To: {$to}\r\nSubject: {$subject}\r\n{$headers}\r\n\r\n{$body}") !== false;
            if ($ok) {
                Log::info('web: mail spooled', ['to' => $to, 'file' => $file]);
            } else {
                Log::warning('web: mail spool write failed', ['to' => $to, 'dir' => $spool]);
            }

            return $ok;
        }

        $ok = @mail($to, $subject, $body, $headers);
        if (!$ok) {
            Log::warning('web: mail send failed', ['to' => $to]);
        }

        return $ok;
    }

    private static function setting(Container $c, string $key): ?string
    {
        $row = $c->db()->queryOne(
            'SELECT value FROM config WHERE domain_id = 0 AND key = :k',
            ['k' => $key]
        );
        if ($row === null) {
            return null;
        }
        $decoded = json_decode((string) $row['value'], true);

        return is_string($decoded) ? $decoded : null;
    }
}
