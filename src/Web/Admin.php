<?php

declare(strict_types=1);

namespace Fedijet\Web;

use Fedijet\Api\ApiError;
use Fedijet\Container;
use Fedijet\Ctx;
use Fedijet\Http\Request;
use Fedijet\Http\Response;

/**
 * Web administration: general server settings stored in the DB config.
 * superadmin edits global and any domain's settings; a domain_admin only
 * the settings of their own domain; regular users get 403.
 */
final class Admin
{
    /**
     * The editable settings registry: key, scope, field type, label and
     * the default shown when nothing is configured.
     */
    private const SETTINGS = [
        ['key' => 'instance.description', 'scope' => 'global', 'type' => 'text', 'label' => 'Rozšířený popis instance', 'default' => ''],
        ['key' => 'instance.privacy_policy', 'scope' => 'global', 'type' => 'text', 'label' => 'Zásady ochrany osobních údajů', 'default' => ''],
        ['key' => 'instance.terms', 'scope' => 'global', 'type' => 'text', 'label' => 'Podmínky užívání', 'default' => ''],
        ['key' => 'instance.rules', 'scope' => 'global', 'type' => 'lines', 'label' => 'Pravidla instance', 'default' => []],
        ['key' => 'status.max_chars', 'scope' => 'global', 'type' => 'int', 'label' => 'Maximální délka zprávy (znaky)', 'default' => 500],
        ['key' => 'media.proxy_cache_ttl_hours', 'scope' => 'global', 'type' => 'int', 'label' => 'TTL proxy cache médií (hodiny, 0 = bez expirace)', 'default' => 720],
        ['key' => 'media.proxy_cache_max_mb', 'scope' => 'global', 'type' => 'int', 'label' => 'Maximální objem proxy cache médií (MB, 0 = bez limitu)', 'default' => 512],
        ['key' => 'domain.default', 'scope' => 'global', 'type' => 'domain', 'label' => 'Výchozí doména', 'default' => ''],
        ['key' => 'web.password_reset_days', 'scope' => 'global', 'type' => 'int', 'label' => 'Platnost odkazu pro obnovu hesla (dny)', 'default' => 1],
        ['key' => 'web.mail_from', 'scope' => 'global', 'type' => 'text', 'label' => 'Adresa odesílatele e-mailů', 'default' => ''],
        ['key' => 'fed.host_map', 'scope' => 'global', 'type' => 'hostmap', 'label' => 'Mapa hostů federace (doména → URL)', 'default' => []],
        ['key' => 'http.base_url', 'scope' => 'domain', 'type' => 'url', 'label' => 'Základní URL domény', 'default' => ''],
    ];

    /** @return array<string, mixed>|null the current web session's user and account */
    private static function current(Ctx $x, Request $q): ?array
    {
        // Reuse the session resolution from the web controller.
        $resolved = \Fedijet\Web\Web::currentUser($x, $q);

        return $resolved;
    }

    /** @return array{user: array<string, mixed>, account: array<string, mixed>, domain: array<string, mixed>} */
    private static function requireAdmin(Ctx $x, Request $q): array
    {
        $current = self::current($x, $q);
        if ($current === null) {
            throw new ApiError(401, 'Not signed in.');
        }
        if (!in_array((string) $current['user']['role'], ['superadmin', 'domain_admin'], true)) {
            throw new ApiError(403, 'K administraci nemáte přístup.');
        }

        return $current;
    }

    /** May this admin edit this scope/domain? */
    private static function mayEdit(array $user, string $scope, ?int $targetDomainId, Ctx $x): bool
    {
        if ((string) $user['role'] === 'superadmin') {
            return true;
        }
        if ($scope !== 'domain') {
            return false;
        }

        return $targetDomainId !== null
            && $targetDomainId === (int) ($user['domain_id'] ?? $x->domain['id']);
    }

    /**
     * GET /web/admin/settings — the settings this admin may edit, with
     * current values, grouped by scope.
     */
    /** The admin may act on this target user (same domain rules). */
    private static function mayManageUser(array $current, array $target): bool
    {
        if ((string) $current['user']['role'] === 'superadmin') {
            return true;
        }

        return (string) $current['user']['role'] === 'domain_admin'
            && (int) $target['domain_id'] === (int) $current['user']['domain_id'];
    }

    /** @return array{user: array<string, mixed>, domain: array<string, mixed>} */
    private static function requireTarget(Ctx $x, Request $q): array
    {
        $current = self::requireAdmin($x, $q);
        $target = $x->c->users()->findById((int) $q->str('user_id'));
        if ($target === null) {
            throw new ApiError(422, 'Neznámý uživatel.');
        }
        if ((int) $target['id'] === (int) $current['user']['id']) {
            throw new ApiError(422, 'Vlastní účet si upravte v záložce Profil.');
        }
        if (!self::mayManageUser($current, $target)) {
            throw new ApiError(403, 'Na tohoto uživatele nemáte práva.');
        }

        return ['current' => $current, 'target' => $target];
    }

    /**
     * GET /web/admin/users?domain_id= — users of one domain.
     */
    public static function users(Ctx $x, Request $q): Response
    {
        $current = self::requireAdmin($x, $q);
        $role = (string) $current['user']['role'];
        $domainId = $role === 'superadmin' ? (int) $q->query('domain_id', 0) : (int) $current['user']['domain_id'];
        $domain = $x->c->domains()->find($domainId);
        if ($domain === null) {
            throw new ApiError(422, 'Neznámá doména.');
        }
        $users = [];
        foreach ($x->c->users()->all($domainId) as $user) {
            $users[] = [
                'id' => (int) $user['id'],
                'username' => (string) $user['username'],
                'email' => (string) ($user['email'] ?? ''),
                'role' => (string) $user['role'],
                'disabled' => (bool) $user['disabled'],
                'created_at' => (string) $user['created_at'],
                'is_self' => (int) $user['id'] === (int) $current['user']['id'],
            ];
        }
        usort($users, static fn (array $a, array $b): int => $a['username'] <=> $b['username']);

        return Response::json([
            'role' => $role,
            'domain' => ['id' => $domainId, 'host' => (string) $domain['host']],
            'can_manage_roles' => $role === 'superadmin',
            'users' => $users,
        ]);
    }

    /** POST /web/admin/users — create a user in a domain. */
    public static function addUser(Ctx $x, Request $q): Response
    {
        \Fedijet\Web\Web::assertSameOrigin($x, $q);
        $current = self::requireAdmin($x, $q);
        if ((string) $current['user']['role'] === 'superadmin') {
            $domainId = (int) $q->str('domain_id');
        } else {
            // A domain admin can only create users in their own domain;
            // an explicit different domain is refused, not silently redirected.
            $domainId = (int) $current['user']['domain_id'];
            if ($q->str('domain_id') !== '' && (int) $q->str('domain_id') !== $domainId) {
                throw new ApiError(403, 'Na tuto doménu nemáte práva.');
            }
        }
        if ($x->c->domains()->find($domainId) === null) {
            throw new ApiError(422, 'Neznámá doména.');
        }
        try {
            $userId = $x->c->users()->add($domainId, $q->str('username'), $q->str('password'));
        } catch (\InvalidArgumentException $e) {
            throw new ApiError(422, 'Uživatele nelze vytvořit: ' . $e->getMessage());
        }
        \Fedijet\Log\Log::info('admin: user created', [
            'user_id' => $userId, 'domain_id' => $domainId, 'by' => (int) $current['user']['id'],
        ]);

        return Response::json(['id' => $userId, 'username' => $q->str('username')]);
    }

    /** POST /web/admin/users/role — change a user's role (superadmin only). */
    public static function setUserRole(Ctx $x, Request $q): Response
    {
        \Fedijet\Web\Web::assertSameOrigin($x, $q);
        $ctx = self::requireTarget($x, $q);
        if ((string) $ctx['current']['user']['role'] !== 'superadmin') {
            throw new ApiError(403, 'Role může měnit jen superadmin.');
        }
        $role = $q->str('role');
        if (!in_array($role, ['user', 'domain_admin', 'superadmin'], true)) {
            throw new ApiError(422, 'Neznámá role.');
        }
        $x->c->users()->setRole((int) $ctx['target']['id'], $role);
        \Fedijet\Log\Log::info('admin: user role changed', [
            'user_id' => (int) $ctx['target']['id'], 'role' => $role, 'by' => (int) $ctx['current']['user']['id'],
        ]);

        return Response::json(['ok' => true, 'role' => $role]);
    }

    /** POST /web/admin/users/disabled — enable or disable a user. */
    public static function setUserDisabled(Ctx $x, Request $q): Response
    {
        \Fedijet\Web\Web::assertSameOrigin($x, $q);
        $ctx = self::requireTarget($x, $q);
        $disabled = $q->str('disabled') === 'true' || $q->str('disabled') === '1';
        $x->c->users()->setDisabled((int) $ctx['target']['id'], $disabled);
        // Disabled users must not keep working sessions or tokens.
        if ($disabled) {
            $x->c->db()->execute('DELETE FROM web_sessions WHERE user_id = :u', ['u' => (int) $ctx['target']['id']]);
            $x->c->db()->execute('DELETE FROM oauth_tokens WHERE user_id = :u', ['u' => (int) $ctx['target']['id']]);
        }
        \Fedijet\Log\Log::info('admin: user ' . ($disabled ? 'disabled' : 'enabled'), [
            'user_id' => (int) $ctx['target']['id'], 'by' => (int) $ctx['current']['user']['id'],
        ]);

        return Response::json(['ok' => true, 'disabled' => $disabled]);
    }

    /** POST /web/admin/users/password — set a new password for a user. */
    public static function setUserPassword(Ctx $x, Request $q): Response
    {
        \Fedijet\Web\Web::assertSameOrigin($x, $q);
        $ctx = self::requireTarget($x, $q);
        try {
            $x->c->users()->setPassword((int) $ctx['target']['id'], $q->str('password'));
        } catch (\InvalidArgumentException $e) {
            throw new ApiError(422, 'Heslo musí mít alespoň 8 znaků.');
        }
        $x->c->db()->execute('DELETE FROM web_sessions WHERE user_id = :u', ['u' => (int) $ctx['target']['id']]);
        \Fedijet\Log\Log::info('admin: user password set', [
            'user_id' => (int) $ctx['target']['id'], 'by' => (int) $ctx['current']['user']['id'],
        ]);

        return Response::json(['ok' => true]);
    }

    /**
     * GET /web/admin/domains — domains this admin may see.
     */
    public static function domains(Ctx $x, Request $q): Response
    {
        $current = self::requireAdmin($x, $q);
        $role = (string) $current['user']['role'];
        $defaultHost = (string) ($x->c->domains()->getSetting(null, 'domain.default') ?? '');
        $rows = $role === 'superadmin'
            ? $x->c->domains()->all()
            : [array_merge($current['domain'], ['id' => (int) $current['domain']['id']])];
        $out = [];
        foreach ($rows as $row) {
            $domainId = (int) $row['id'];
            $out[] = [
                'id' => $domainId,
                'host' => (string) $row['host'],
                'base_url' => (string) ($x->c->domains()->getSetting($domainId, 'http.base_url', '') ?? ''),
                'users' => (int) ($x->c->db()->queryOne(
                    'SELECT count(*) AS n FROM users WHERE domain_id = :d AND disabled = false',
                    ['d' => $domainId]
                )['n'] ?? 0),
                'is_default' => (string) $row['host'] === $defaultHost,
                'can_edit' => self::mayEdit($current['user'], 'domain', $domainId, $x),
                'can_add' => false, // only filled for superadmin below
            ];
        }
        foreach ($out as &$entry) {
            $entry['can_add'] = $role === 'superadmin';
        }

        return Response::json(['role' => $role, 'domains' => $out]);
    }

    /** POST /web/admin/domains — create a domain (superadmin only). */
    public static function addDomain(Ctx $x, Request $q): Response
    {
        \Fedijet\Web\Web::assertSameOrigin($x, $q);
        $current = self::requireAdmin($x, $q);
        if ((string) $current['user']['role'] !== 'superadmin') {
            throw new ApiError(403, 'Domény může přidávat jen superadmin.');
        }
        $host = strtolower(trim($q->str('host')));
        if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/', $host) !== 1) {
            throw new ApiError(422, 'Zadejte platné doménové jméno, např. „moje-domena.cz“.');
        }
        if ($x->c->domains()->findByHost($host) !== null) {
            throw new ApiError(422, 'Doména „' . $host . '“ už je nastavena.');
        }
        $id = $x->c->domains()->add($host);
        \Fedijet\Log\Log::info('admin: domain added', ['host' => $host, 'by' => (int) $current['user']['id']]);

        return Response::json(['id' => $id, 'host' => $host]);
    }

    /** POST /web/admin/domains/settings — edit a domain's base_url. */
    public static function saveDomain(Ctx $x, Request $q): Response
    {
        \Fedijet\Web\Web::assertSameOrigin($x, $q);
        $current = self::requireAdmin($x, $q);
        $domainId = (int) $q->str('domain_id');
        $domain = $x->c->domains()->find($domainId);
        if ($domain === null) {
            throw new ApiError(422, 'Neznámá doména.');
        }
        if (!self::mayEdit($current['user'], 'domain', $domainId, $x)) {
            throw new ApiError(403, 'Na tuto doménu nemáte práva.');
        }
        $base = rtrim(trim($q->str('base_url')), '/');
        $parts = parse_url($base);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array($parts['scheme'], ['http', 'https'], true)) {
            throw new ApiError(422, 'Zadejte absolutní URL, např. „https://domena.cz“.');
        }
        $x->c->domains()->setSetting($domainId, 'http.base_url', $base);
        \Fedijet\Log\Log::info('admin: domain settings saved', [
            'domain' => (string) $domain['host'],
            'by' => (int) $current['user']['id'],
        ]);

        return Response::json(['domain_id' => $domainId, 'base_url' => $base]);
    }

    public static function settings(Ctx $x, Request $q): Response
    {
        $current = self::requireAdmin($x, $q);
        $role = (string) $current['user']['role'];
        $groups = [
            ['id' => 'global', 'title' => 'Server (globální nastavení)', 'settings' => []],
        ];
        if ($role === 'superadmin') {
            // Superadmins also see the visited domain's own settings.
            $groups[] = [
                'id' => 'domain:' . (string) $x->domain['id'],
                'title' => 'Doména ' . (string) $x->domain['host'],
                'scope' => 'domain',
                'domain_id' => (int) $x->domain['id'],
                'settings' => [],
            ];
        } elseif ($role === 'domain_admin') {
            $groups[] = [
                'id' => 'domain:' . (string) $current['domain']['id'],
                'title' => 'Doména ' . (string) $current['domain']['host'],
                'scope' => 'domain',
                'domain_id' => (int) $current['domain']['id'],
                'settings' => [],
            ];
        }
        foreach (self::SETTINGS as $setting) {
            if ($setting['scope'] === 'global') {
                if ($role !== 'superadmin') {
                    continue;
                }
                $groups[0]['settings'][] = self::settingValue($x, $setting, null);
            } else {
                foreach ($groups as $i => $group) {
                    if (($group['scope'] ?? '') === 'domain') {
                        $domainId = (int) $group['domain_id'];
                        if (!self::mayEdit($current['user'], 'domain', $domainId, $x)) {
                            continue;
                        }
                        $groups[$i]['settings'][] = self::settingValue($x, $setting, $domainId);
                    }
                }
            }
        }
        // Drop empty groups.
        $groups = array_values(array_filter($groups, static fn (array $g): bool => $g['settings'] !== []));

        return Response::json([
            'role' => $role,
            'groups' => $groups,
        ]);
    }

    /** @param array<string, mixed> $setting */
    private static function settingValue(Ctx $x, array $setting, ?int $domainId): array
    {
        $raw = $x->c->domains()->getSetting($domainId, $setting['key'], $setting['default']);

        return [
            'key' => $setting['key'],
            'scope' => $setting['scope'],
            'type' => $setting['type'],
            'label' => $setting['label'],
            'value' => self::toForm($setting['type'], $raw),
        ];
    }

    /** Normalizes a stored value into a plain string for the form. */
    private static function toForm(string $type, mixed $raw): string
    {
        if ($type === 'lines') {
            return implode("\n", is_array($raw) ? array_map('strval', $raw) : []);
        }
        if ($type === 'hostmap') {
            $pairs = [];
            foreach (is_array($raw) ? $raw : [] as $host => $url) {
                $pairs[] = $host . ' = ' . $url;
            }

            return implode("\n", $pairs);
        }

        return is_scalar($raw) ? (string) $raw : '';
    }

    /** POST /web/admin/settings — save one setting. */
    public static function save(Ctx $x, Request $q): Response
    {
        \Fedijet\Web\Web::assertSameOrigin($x, $q);
        $current = self::requireAdmin($x, $q);
        $key = $q->str('key');
        $scope = $q->str('scope');
        $definition = null;
        foreach (self::SETTINGS as $setting) {
            if ($setting['key'] === $key && $setting['scope'] === $scope) {
                $definition = $setting;
                break;
            }
        }
        if ($definition === null) {
            throw new ApiError(422, 'Neznámé nastavení.');
        }
        $domainId = $scope === 'domain' ? (int) $q->str('domain_id') : null;
        if ($scope === 'domain' && $x->c->domains()->find($domainId) === null) {
            throw new ApiError(422, 'Neznámá doména.');
        }
        if (!self::mayEdit($current['user'], $scope, $domainId, $x)) {
            throw new ApiError(403, 'Na toto nastavení nemáte práva.');
        }
        $value = self::fromForm($definition['type'], $q->str('value'), $x, $definition);
        $x->c->domains()->setSetting($scope === 'domain' ? $domainId : null, $key, $value);
        \Fedijet\Log\Log::info('admin: setting saved', [
            'key' => $key,
            'scope' => $scope,
            'by' => (int) $current['user']['id'],
        ]);

        return Response::json([
            'key' => $key,
            'scope' => $scope,
            'domain_id' => $domainId,
            'value' => self::toForm($definition['type'], $value),
        ]);
    }

    /** Validates and normalizes the submitted form string. @param array<string, mixed> $definition */
    private static function fromForm(string $type, string $raw, Ctx $x, array $definition): mixed
    {
        switch ($type) {
            case 'int':
                if (!preg_match('/^\d+$/', trim($raw))) {
                    throw new ApiError(422, $definition['label'] . ': zadejte celé nezáporné číslo.');
                }

                return (int) $raw;
            case 'text':
                return trim($raw);
            case 'lines':
                $lines = array_values(array_filter(array_map('trim', explode("\n", $raw)), static fn (string $l): bool => $l !== ''));

                return $lines;
            case 'url':
                $raw = rtrim(trim($raw), '/');
                $parts = parse_url($raw);
                if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array($parts['scheme'], ['http', 'https'], true)) {
                    throw new ApiError(422, $definition['label'] . ': zadejte absolutní URL, např. https://domena.cz');
                }

                return $raw;
            case 'domain':
                $raw = strtolower(trim($raw));
                if ($x->c->domains()->findByHost($raw) === null) {
                    throw new ApiError(422, $definition['label'] . ': doména není na serveru nastavena.');
                }

                return $raw;
            case 'hostmap':
                $map = [];
                foreach (explode("\n", $raw) as $line) {
                    $line = trim($line);
                    if ($line === '') {
                        continue;
                    }
                    if (preg_match('/^([a-z0-9.-]+)\s*=\s*(\S+)$/i', $line, $m) !== 1) {
                        throw new ApiError(422, $definition['label'] . ': řádek "' . $line . '" není ve tvaru "doména = URL".');
                    }
                    $parts = parse_url($m[2]);
                    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
                        throw new ApiError(422, $definition['label'] . ': "' . $m[2] . '" není platná URL.');
                    }
                    $map[strtolower($m[1])] = $m[2];
                }

                return $map;
        }

        throw new ApiError(422, 'Nepodporovaný typ nastavení.');
    }
}
