<?php

declare(strict_types=1);

namespace Fedijet\Repo;

use Fedijet\Db\Connection;

final class EmojiRepo
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function add(string $shortcode, string $filename): int
    {
        $shortcode = strtolower(trim($shortcode, ':'));
        if (!preg_match('/^[a-z0-9_]{2,64}$/', $shortcode)) {
            throw new \InvalidArgumentException('Shortcode must be 2-64 chars: a-z, 0-9, underscore.');
        }
        $this->db->execute(
            'INSERT INTO custom_emojis (shortcode, filename) VALUES (:s, :f)
             ON CONFLICT (shortcode) DO UPDATE SET filename = excluded.filename, disabled = false',
            ['s' => $shortcode, 'f' => $filename]
        );

        return (int) $this->db->queryOne('SELECT id FROM custom_emojis WHERE shortcode = :s', ['s' => $shortcode])['id'];
    }

    public function remove(string $shortcode): void
    {
        $this->db->execute(
            'DELETE FROM custom_emojis WHERE shortcode = :s',
            ['s' => strtolower(trim($shortcode, ':'))]
        );
    }

    /** @return array<string, string> shortcode => public URL filename map (enabled only) */
    public function map(string $baseUrl): array
    {
        $out = [];
        foreach ($this->db->query('SELECT shortcode, filename FROM custom_emojis WHERE disabled = false ORDER BY shortcode') as $row) {
            $out[(string) $row['shortcode']] = $baseUrl . '/media/emojis/' . (string) $row['filename'];
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> serialized Mastodon emoji objects */
    public function all(string $baseUrl): array
    {
        return array_map(
            static fn (array $row): array => [
                'shortcode' => (string) $row['shortcode'],
                'static_url' => $baseUrl . '/media/emojis/' . (string) $row['filename'],
                'url' => $baseUrl . '/media/emojis/' . (string) $row['filename'],
                'visible_in_picker' => true,
                'category' => '',
            ],
            $this->db->query('SELECT * FROM custom_emojis WHERE disabled = false ORDER BY shortcode')
        );
    }
}
