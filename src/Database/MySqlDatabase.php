<?php

declare(strict_types=1);

namespace MarekSkopal\ORM\Database;

use PDO;
use SensitiveParameter;

class MySqlDatabase extends AbstractDatabase
{
    public function __construct(
        private readonly string $host,
        #[SensitiveParameter] string $username,
        #[SensitiveParameter] string $password,
        private readonly string $database,
        private readonly string $charset = 'utf8mb4',
        private readonly int $port = 3306,
        int $statementCacheSize = self::DefaultStatementCacheSize,
    ) {
        self::checkDsnValue('host', $host);
        self::checkDsnValue('name', $database);
        self::checkDsnValue('charset', $charset);

        parent::__construct($username, $password, $statementCacheSize);
    }

    protected function getDsn(): string
    {
        return 'mysql:host=' . $this->host . ';port=' . $this->port . ';dbname=' . $this->database . ';charset=' . $this->charset;
    }

    public function getIdentifierQuoteChar(): string
    {
        return '`';
    }

    public function getInsertReturningClause(string $primaryColumnName): string
    {
        return '';
    }

    /** @return array<int, mixed> */
    protected function getOptions(): array
    {
        // array_replace, not spread: spreading re-indexes the integer PDO::ATTR_* keys
        return array_replace(parent::getOptions(), [PDO::ATTR_EMULATE_PREPARES => false]);
    }
}
