<?php

declare(strict_types=1);

namespace Fedijet\Console;

use Fedijet\Container;

final class Console
{
    public function __construct(private readonly Container $c)
    {
    }

    /** @param array<int, string> $argv */
    public function run(array $argv): int
    {
        try {
            return $this->dispatch($argv);
        } catch (\InvalidArgumentException $e) {
            fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");

            return 1;
        }
    }

    /** @param array<int, string> $argv @return array<string, string> */
    private function opts(array $argv): array
    {
        $opts = [];
        foreach ($argv as $arg) {
            if (preg_match('/^--([a-z_-]+)=(.*)$/D', $arg, $m)) {
                $opts[$m[1]] = $m[2];
            } elseif (str_starts_with($arg, '--')) {
                $opts[substr($arg, 2)] = 'true';
            }
        }

        return $opts;
    }

    /** @param array<int, string> $argv */
    private function dispatch(array $argv): int
    {
        $cmd = $argv[1] ?? 'help';
        $args = array_slice($argv, 2);
        $opts = $this->opts($args);
        $positional = array_values(array_filter($args, static fn (string $a): bool => !str_starts_with($a, '--')));

        switch ($cmd) {
            case 'migrate':
                $applied = (new \Fedijet\Db\Migrator($this->c->db()))->migrate(__DIR__ . '/../../migrations');
                echo $applied === [] ? "Nothing to migrate.\n" : 'Applied: ' . implode(', ', $applied) . "\n";

                return 0;

            case 'deliver:retry':
                $due = $this->c->db()->query(
                    'SELECT * FROM delivery_queue WHERE next_attempt <= now() AND attempts < 6 ORDER BY id LIMIT 50'
                );
                $sent = 0;
                $failed = 0;
                foreach ($due as $row) {
                    $sender = $this->c->users()->findById((int) $row['sender_user_id']);
                    if ($sender === null || (bool) $sender['disabled']) {
                        $this->c->db()->execute('DELETE FROM delivery_queue WHERE id = :i', ['i' => (int) $row['id']]);
                        continue;
                    }
                    $activity = json_decode((string) $row['activity'], true);
                    if (!is_array($activity)) {
                        $this->c->db()->execute('DELETE FROM delivery_queue WHERE id = :i', ['i' => (int) $row['id']]);
                        continue;
                    }
                    if (\Fedijet\Fed\Deliver::toInbox($this->c, $activity, $sender, (string) $row['inbox'], requeue: false)) {
                        $this->c->db()->execute('DELETE FROM delivery_queue WHERE id = :i', ['i' => (int) $row['id']]);
                        $sent++;
                    } else {
                        // Exponential backoff: 5, 10, 20, 40, 80 minutes.
                        $delay = 5 * (2 ** (int) $row['attempts']);
                        $this->c->db()->execute(
                            'UPDATE delivery_queue
                             SET attempts = attempts + 1, next_attempt = now() + (:m || \' minutes\')::interval
                             WHERE id = :i',
                            ['m' => $delay, 'i' => (int) $row['id']]
                        );
                        $failed++;
                    }
                }
                echo "Delivery retry: {$sent} delivered, {$failed} still failing, " . (count($due) - $sent - $failed) . " dropped.\n";

                return 0;

            case 'schedule:publish':
                $due = $this->c->statuses()->dueScheduled();
                $published = 0;
                foreach ($due as $row) {
                    try {
                        $domain = $this->c->domains()->find((int) $row['domain_id']);
                        $user = $this->c->users()->findById((int) $row['user_id']);
                        $account = $this->c->accounts()->find((int) $row['account_id']);
                        if ($domain === null || $user === null || $account === null || (bool) $domain['disabled'] || (bool) $user['disabled']) {
                            $this->c->statuses()->deleteScheduledRow((int) $row['id']);
                            continue;
                        }
                        $ctx = new \Fedijet\Ctx($this->c, $domain, $user, $account);
                        \Fedijet\Api\Publisher::publish(
                            $ctx,
                            (string) $row['text'],
                            (string) $row['visibility'],
                            $row['in_reply_to_id'] === null ? null : (int) $row['in_reply_to_id'],
                            $row['language'],
                            (string) $row['spoiler_text'],
                            (bool) $row['sensitive'],
                            json_decode((string) $row['media_ids'], true) ?? [],
                            json_decode((string) $row['mentioned_ids'], true) ?? [],
                        );
                        $this->c->statuses()->deleteScheduledRow((int) $row['id']);
                        $published++;
                    } catch (\Throwable $e) {
                        fwrite(STDERR, "Failed to publish scheduled status #{$row['id']}: {$e->getMessage()}\n");
                        \Fedijet\Log\Log::error('schedule: publish failed', [
                            'id' => (int) $row['id'],
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
                echo "Published {$published} scheduled status(es).\n";

                return 0;

            case 'emoji:add':
                $shortcode = $positional[0] ?? throw new \InvalidArgumentException('Usage: emoji:add <shortcode> <image-file>');
                $source = $positional[1] ?? throw new \InvalidArgumentException('Usage: emoji:add <shortcode> <image-file>');
                if (!is_file($source)) {
                    throw new \InvalidArgumentException("File not found: {$source}");
                }
                $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION));
                if (!in_array($ext, ['png', 'gif', 'webp', 'jpg', 'jpeg'], true)) {
                    throw new \InvalidArgumentException('Supported formats: png, gif, webp, jpg.');
                }
                $dir = __DIR__ . '/../../public/emoji';
                if (!is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
                $filename = strtolower(preg_replace('/[^a-z0-9_]/', '', $shortcode) ?? bin2hex(random_bytes(4))) . '.' . $ext;
                if (!copy($source, $dir . '/' . $filename)) {
                    throw new \InvalidArgumentException('Could not copy the emoji file into public/emoji.');
                }
                $id = $this->c->emojis()->add($shortcode, $filename);
                echo "Emoji :{$shortcode}: added (id {$id}) as public/emoji/{$filename}\n";

                return 0;

            case 'emoji:remove':
                $shortcode = $positional[0] ?? throw new \InvalidArgumentException('Usage: emoji:remove <shortcode>');
                $this->c->emojis()->remove($shortcode);
                echo "Emoji :{$shortcode}: removed\n";

                return 0;

            case 'domain:add':
                $host = $positional[0] ?? throw new \InvalidArgumentException('Usage: domain:add <host>');
                $id = $this->c->domains()->add($host);
                echo "Domain {$host} added (id {$id}).\n";

                return 0;

            case 'domain:list':
                foreach ($this->c->domains()->all() as $d) {
                    echo sprintf("%d\t%s\t%s\n", $d['id'], $d['host'], $d['disabled'] ? 'disabled' : 'active');
                }

                return 0;

            case 'config:set':
                $key = $positional[0] ?? throw new \InvalidArgumentException('Usage: config:set <key> <value> [--domain=<host>]');
                $value = $positional[1] ?? throw new \InvalidArgumentException('Missing value.');
                $domainId = $this->domainIdFromOpt($opts);
                $decoded = json_decode($value, true);
                $this->c->domains()->setSetting($domainId, $key, $decoded === null && strtolower($value) !== 'null' ? $value : $decoded);
                echo ($domainId === null ? 'Global' : 'Domain') . " setting '{$key}' saved.\n";

                return 0;

            case 'config:get':
                $key = $positional[0] ?? throw new \InvalidArgumentException('Usage: config:get <key> [--domain=<host>]');
                $domainId = $this->domainIdFromOpt($opts);
                $value = $this->c->domains()->getSetting($domainId, $key, '<unset>');
                echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

                return 0;

            case 'user:add':
                $username = $positional[0] ?? throw new \InvalidArgumentException('Usage: user:add <username> --domain=<host> [--password=<pw>] [--email=<email>] [--role=<user|domain_admin|superadmin>]');
                $host = $opts['domain'] ?? throw new \InvalidArgumentException('--domain=<host> is required.');
                $domain = $this->c->domains()->findByHost($host) ?? throw new \InvalidArgumentException("Unknown domain '{$host}'.");
                $password = $opts['password'] ?? $this->promptPassword();
                $id = $this->c->users()->add($domain['id'], $username, $password, $opts['role'] ?? 'user', $opts['email'] ?? null);
                echo "User {$username} created in {$host} (user id {$id}).\n";

                return 0;

            case 'user:list':
                $domainId = null;
                if (isset($opts['domain'])) {
                    $domainId = $this->domainFromOptOrFail($opts['domain'])['id'];
                }
                foreach ($this->c->users()->all($domainId) as $u) {
                    echo sprintf("%d\t%s\t%s\t%s\n", $u['id'], $u['username'], $u['role'], $u['disabled'] ? 'disabled' : 'active');
                }

                return 0;

            case 'user:role':
                $user = $this->userByIdOrName($positional, $opts);
                $role = $positional[1] ?? throw new \InvalidArgumentException('Usage: user:role <username|id> <role>');
                $this->c->users()->setRole($user['id'], $role);
                echo "User {$user['username']} is now '{$role}'.\n";

                return 0;

            case 'user:passwd':
                $user = $this->userByIdOrName($positional, $opts);
                $password = $opts['password'] ?? $this->promptPassword();
                $this->c->users()->setPassword($user['id'], $password);
                echo "Password updated for {$user['username']}.\n";

                return 0;

            case 'user:disable':
            case 'user:enable':
                $user = $this->userByIdOrName($positional, $opts);
                $this->c->users()->setDisabled($user['id'], $cmd === 'user:disable');
                echo "{$user['username']} " . ($cmd === 'user:disable' ? 'disabled' : 'enabled') . ".\n";

                return 0;

            case 'token:revoke':
                $token = $positional[0] ?? throw new \InvalidArgumentException('Usage: token:revoke <token>');
                echo $this->c->tokenService()->revokeByHash($token) ? "Token revoked.\n" : "Unknown or already-revoked token.\n";

                return 0;

            case 'status:list-boosts':
                foreach ($this->c->db()->query(
                    'SELECT s.id AS wrapper_id, s.account_id AS booster_account_id,
                            u.username AS booster, s.reblog_of_id AS original_id,
                            s.created_at
                     FROM statuses s
                     JOIN accounts a ON a.id = s.account_id
                     JOIN users u ON u.id = a.user_id
                     WHERE s.deleted_at IS NULL AND s.reblog_of_id IS NOT NULL
                     ORDER BY s.id'
                ) as $row) {
                    echo sprintf(
                        "wrapper=%s booster=%s original=%s created=%s\n",
                        $row['wrapper_id'],
                        $row['booster'],
                        $row['original_id'],
                        $row['created_at']
                    );
                }

                return 0;

            case 'status:delete':
                $id = (int) ($positional[0] ?? 0);
                if ($id < 1) {
                    throw new \InvalidArgumentException('Usage: status:delete <status-or-wrapper-id>');
                }
                $row = $this->c->statuses()->find($id);
                if ($row === null) {
                    echo "No active status with id {$id}.\n";

                    return 1;
                }
                $this->c->statuses()->softDelete($id);
                if ($row['reblog_of_id'] === null) {
                    $this->c->statuses()->softDeleteWhere('reblog_of_id = :i', ['i' => $id]);
                    echo "Status {$id} deleted (including its boosts).\n";
                } else {
                    echo "Boost wrapper {$id} (of status {$row['reblog_of_id']}) deleted.\n";
                }

                return 0;

            case 'tags:backfill':
                // Federated posts ingested before tag extraction existed have
                // no status_tags rows; re-extract hashtags from their content.
                $rows = $this->c->db()->query(
                    'SELECT s.id, s.content, s.content_is_html
                     FROM statuses s
                     JOIN accounts a ON a.id = s.account_id
                     WHERE a.is_remote = true AND s.deleted_at IS NULL
                       AND NOT EXISTS (SELECT 1 FROM status_tags st WHERE st.status_id = s.id)'
                );
                $count = 0;
                foreach ($rows as $row) {
                    $tags = \Fedijet\Repo\StatusRepo::extractTags(
                        (string) $row['content'],
                        (bool) $row['content_is_html']
                    );
                    if ($tags !== []) {
                        $this->c->statuses()->setTags((int) $row['id'], $tags);
                        $count += count($tags);
                    }
                }
                echo 'Backfilled tags for ' . count($rows) . " remote statuses ({$count} tags).\n";

                return 0;

            case 'keys:generate':
                foreach ($this->c->users()->all() as $user) {
                    $row = $this->c->db()->queryOne('SELECT public_key FROM users WHERE id = :i', ['i' => $user['id']]);
                    if ($row !== null && $row['public_key'] !== null) {
                        continue;
                    }
                    [$publicKey, $privateKey] = \Fedijet\Fed\Keys::generate();
                    $this->c->db()->execute(
                        'UPDATE users SET public_key = :pk, private_key = :pr WHERE id = :i',
                        ['pk' => $publicKey, 'pr' => $privateKey, 'i' => $user['id']]
                    );
                    echo "Generated keypair for {$user['username']}.\n";
                }

                return 0;

            default:
                echo <<<'TXT'
Fedijet console

Usage: php bin/console <command> [args]

Commands:
  migrate                       Apply database migrations
  domain:add <host>             Register a domain served by this instance
  domain:list                   List domains
  config:set <key> <value> [--domain=<host>]   Store configuration in the DB
  config:get <key> [--domain=<host>]           Read configuration from the DB
  user:add <username> --domain=<host> [--password=<pw>] [--email=<e>] [--role=<role>]
  user:list [--domain=<host>]
  user:role <username|id> <user|domain_admin|superadmin>
  user:passwd <username|id> [--password=<pw>]
  user:disable <username|id>
  user:enable <username|id>
  token:revoke <token>
  status:list-boosts
  status:delete <status-or-wrapper-id>
  tags:backfill                 Re-extract hashtags from federated statuses missing them
  keys:generate                   Generate missing ActivityPub keypairs for users

TXT;

                return $cmd === 'help' ? 0 : 2;
        }
    }

    /** @param array<int, string> $positional @param array<string, string> $opts */
    private function userByIdOrName(array $positional, array $opts): array
    {
        $ref = $positional[0] ?? throw new \InvalidArgumentException('Missing user reference.');
        if (ctype_digit($ref)) {
            return $this->c->users()->findById((int) $ref) ?? throw new \InvalidArgumentException("No user with id {$ref}.");
        }
        $host = $opts['domain'] ?? throw new \InvalidArgumentException('Use --domain=<host> to resolve a username.');
        $domain = $this->c->domains()->findByHost($host) ?? throw new \InvalidArgumentException("Unknown domain '{$host}'.");

        return $this->c->users()->findByUsername($domain['id'], $ref) ?? throw new \InvalidArgumentException("No user '{$ref}' in {$host}.");
    }

    /** @param array<string, string> $opts */
    private function domainIdFromOpt(array $opts): ?int
    {
        if (!isset($opts['domain'])) {
            return null;
        }

        return $this->domainFromOptOrFail($opts['domain'])['id'];
    }

    private function domainFromOptOrFail(string $host): array
    {
        return $this->c->domains()->findByHost($host) ?? throw new \InvalidArgumentException("Unknown domain '{$host}'.");
    }

    private function promptPassword(): string
    {
        echo 'Password: ';
        $password = trim((string) fgets(STDIN));
        echo 'Repeat: ';
        $repeat = trim((string) fgets(STDIN));
        if ($password === '' || $password !== $repeat) {
            throw new \InvalidArgumentException('Passwords do not match.');
        }

        return $password;
    }
}
