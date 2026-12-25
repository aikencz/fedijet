<?php

declare(strict_types=1);

namespace Fedijet\Db;

final class Connection
{
    private ?\PDO $pdo = null;

    /** @param array<string, mixed> $params */
    public function __construct(private readonly array $params)
    {
    }

    public function pdo(): \PDO
    {
        if ($this->pdo === null) {
            $p = $this->params;
            $dsn = sprintf(
                'pgsql:host=%s;port=%d;dbname=%s',
                $p['host'] ?? '127.0.0.1',
                (int) ($p['port'] ?? 5432),
                $p['dbname'] ?? 'fedijet'
            );
            $this->pdo = new \PDO($dsn, (string) $p['user'], (string) ($p['password'] ?? ''), [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        }

        return $this->pdo;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function prepareParams(array $params): array
    {
        // PDO's pgsql driver binds PHP false as '' (invalid for boolean columns);
        // bind booleans as 't'/'f' instead, which PostgreSQL accepts everywhere.
        foreach ($params as $k => $v) {
            if (is_bool($v)) {
                $params[$k] = $v ? 't' : 'f';
            }
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function query(string $sql, array $params = []): array
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($this->prepareParams($params));

        /** @var array<int, array<string, mixed>> */
        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function queryOne(string $sql, array $params = []): ?array
    {
        $rows = $this->query($sql, $params);

        return $rows[0] ?? null;
    }

    /**
     * @param array<string, mixed> $params
     * @return mixed
     */
    public function execute(string $sql, array $params = []): int
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($this->prepareParams($params));

        return $stmt->rowCount();
    }

    public function lastInsertId(string $sequence): int
    {
        return (int) $this->pdo()->lastInsertId($sequence);
    }

    public function transaction(callable $fn): mixed
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
