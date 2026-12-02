<?php

declare(strict_types=1);

namespace ERCHub;

use PDO;
use PDOException;
use RuntimeException;

final class Database
{
    private ?PDO $connection = null;

    public function __construct(private readonly array $config)
    {
    }

    public function pdo(): PDO
    {
        if ($this->connection instanceof PDO) {
            return $this->connection;
        }

        try {
            $this->connection = new PDO(
                $this->config['dsn'],
                $this->config['username'],
                $this->config['password'],
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    (defined('Pdo\\Mysql::ATTR_INIT_COMMAND')
                        ? \Pdo\Mysql::ATTR_INIT_COMMAND
                        : PDO::MYSQL_ATTR_INIT_COMMAND) => "SET time_zone = '+00:00'",
                ]
            );
        } catch (PDOException $exception) {
            throw new RuntimeException('The hub cannot reach its database right now.', 0, $exception);
        }

        return $this->connection;
    }
}

