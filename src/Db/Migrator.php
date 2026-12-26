<?php

declare(strict_types=1);

namespace Fedijet\Db;

final class Migrator
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array<int, string> applied versions, ascending */
    public function migrate(string $dir): array
    {
        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version text PRIMARY KEY,
                applied_at timestamptz NOT NULL DEFAULT now()
            )'
        );
        /** @var array<int, array{version: string}> $applied */
        $applied = array_column($this->db->query('SELECT version FROM schema_migrations'), 'version');

        $files = glob(rtrim($dir, '/') . '/*.sql') ?: [];
        sort($files);

        $new = [];
        foreach ($files as $file) {
            $version = basename($file, '.sql');
            if (in_array($version, $applied, true)) {
                continue;
            }
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new \RuntimeException("Cannot read migration {$file}");
            }
            $this->db->transaction(function () use ($sql, $version): void {
                // Migration files contain multiple statements; exec() allows that,
                // execute() (prepared statements) does not.
                $this->db->pdo()->exec($sql);
                $this->db->execute(
                    'INSERT INTO schema_migrations (version) VALUES (:v)',
                    ['v' => $version]
                );
            });
            $new[] = $version;
        }

        return $new;
    }
}
