<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 *
 * Races the real OrderRateLimiter with parallel processes on a real database. It
 * uses its own empty table, not a store database. Needs pcntl and pdo_mysql.
 *
 *   mysql -e "CREATE DATABASE race_test"
 *   php Test/RedTeam/rate-limit-race.php 'mysql:host=127.0.0.1;dbname=race_test' user password
 *
 * Exit code: 0 when no round admitted more requests than the limit.
 */
// phpcs:ignoreFile
declare(strict_types=1);

use Angeo\McpCheckout\Model\Config;
use Angeo\McpCheckout\Model\OrderRateLimiter;
use Magento\Framework\App\ResourceConnection;

require getenv('RACE_BOOTSTRAP') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $dsn, $user, $password] = $argv + [null, '', '', ''];
const TABLE = 'angeo_mcp_order_log';
const PROCESSES = 40;
const ROUNDS = 200;

final class RaceSelect
{
    private string $sql = '';

    public function __construct(private PDO $pdo)
    {
    }

    public function from(string $table, string $column): self
    {
        $this->sql = "SELECT $column FROM $table WHERE 1 = 1";

        return $this;
    }

    public function where(string $condition, mixed $value): self
    {
        $this->sql .= ' AND ' . str_replace('?', is_int($value) ? (string)$value : (string)$this->pdo->quote((string)$value), $condition);

        return $this;
    }

    public function __toString(): string
    {
        return $this->sql;
    }
}

final class RaceConnection
{
    public function __construct(public PDO $pdo)
    {
    }

    public function select(): RaceSelect
    {
        return new RaceSelect($this->pdo);
    }

    public function insert(string $table, array $bind): void
    {
        $marks = implode(', ', array_fill(0, count($bind), '?'));
        $this->pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', array_keys($bind)), $marks))
            ->execute(array_values($bind));
    }

    public function lastInsertId(string $table): string
    {
        return (string)$this->pdo->lastInsertId();
    }

    public function fetchOne(RaceSelect $select): mixed
    {
        return $this->pdo->query((string)$select)->fetchColumn();
    }

    public function delete(string $table, array $where): void
    {
        $conditions = [];
        foreach ($where as $condition => $value) {
            $conditions[] = str_replace('?', (string)(int)$value, $condition);
        }
        $this->pdo->exec(sprintf('DELETE FROM %s WHERE %s', $table, implode(' AND ', $conditions)));
    }
}

$connect = static function () use ($dsn, $user, $password): PDO {
    return new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
};

$admin = $connect();
$admin->exec(
    'CREATE TABLE IF NOT EXISTS ' . TABLE . ' (entity_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, '
    . 'remote_ip VARCHAR(45) NOT NULL, store_id SMALLINT UNSIGNED NOT NULL DEFAULT 0, order_id INT UNSIGNED NOT NULL, '
    . 'quote_id INT UNSIGNED NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
    . 'KEY store_created_entity (store_id, created_at, entity_id)) ENGINE=InnoDB'
);

$failedRounds = 0;
foreach ([5, 1] as $limit) {
    $highest = 0;
    for ($round = 0; $round < ROUNDS; $round++) {
        $admin->exec('TRUNCATE ' . TABLE);
        $tally = (string)tempnam(sys_get_temp_dir(), 'race');
        $startAt = microtime(true) + 0.15;
        $children = [];
        for ($i = 0; $i < PROCESSES; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $connection = new RaceConnection($connect());
                $resource = new class ($connection) extends ResourceConnection {
                    public function __construct(private RaceConnection $raceConnection)
                    {
                    }

                    public function getConnection($resourceName = 'default')
                    {
                        return $this->raceConnection;
                    }

                    public function getTableName($modelEntity, $connectionName = 'default')
                    {
                        return $modelEntity;
                    }
                };
                $config = new class ($limit) extends Config {
                    public function __construct(private int $limit)
                    {
                    }

                    public function getOrdersPerHour(?int $storeId = null): int
                    {
                        return $this->limit;
                    }

                    public function getOrdersPerHourPerIp(?int $storeId = null): int
                    {
                        return 0;
                    }
                };
                $limiter = new OrderRateLimiter($resource, $config);
                while (microtime(true) < $startAt) {
                    // All processes start together.
                }
                try {
                    $limiter->reserve('10.0.0.' . $i, 1);
                    file_put_contents($tally, 'x', FILE_APPEND);
                } catch (InvalidArgumentException $e) {
                    // Refused by the limit.
                }
                posix_kill(getmypid(), SIGKILL);
            }
            $children[] = $pid;
        }
        foreach ($children as $child) {
            pcntl_waitpid($child, $status);
        }
        $admitted = strlen((string)file_get_contents($tally));
        unlink($tally);
        $highest = max($highest, $admitted);
        $failedRounds += $admitted > $limit ? 1 : 0;
    }
    printf("limit %d, %d processes, %d rounds: most admitted in one round = %d\n", $limit, PROCESSES, ROUNDS, $highest);
}

$admin->exec('DROP TABLE ' . TABLE);
echo $failedRounds === 0 ? "No round went over the limit.\n" : "$failedRounds rounds went over the limit.\n";
exit($failedRounds === 0 ? 0 : 1);
