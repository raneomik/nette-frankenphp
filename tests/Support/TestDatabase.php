<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConfigurator;
use Nette\Caching\Storages\DevNullStorage;
use Nette\Database\Connection;
use Nette\Database\Conventions\DiscoveredConventions;
use Nette\Database\Explorer;
use Nette\Database\Structure;

final class TestDatabase
{
    /**
     * in-memory SQLite with the `-- migrate:up` section of every db/migrations/*.sql applied in order
     */
    public static function create(): Explorer
    {
        $connection = new Connection('sqlite::memory:');
        new SqliteConfigurator()->configure($connection);
        self::migrate($connection);

        $storage = new DevNullStorage();
        $structure = new Structure($connection, $storage);

        return new Explorer($connection, $structure, new DiscoveredConventions($structure), $storage);
    }

    public static function migrate(Connection $connection): void
    {
        $files = glob(__DIR__ . '/../../db/migrations/*.sql') ?: [];
        sort($files);
        foreach ($files as $file) {
            $sql = (string) file_get_contents($file);
            $up = explode('-- migrate:down', explode('-- migrate:up', $sql, 2)[1] ?? '', 2)[0];
            $connection->getPdo()->exec($up);
        }
    }
}
