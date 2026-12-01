<?php

declare (strict_types=1);
namespace MuchoCore\V71;

use PDO;
use RuntimeException;
final class SchemaInspector
{
    public function __construct(PDO $db)
    {
        $this->db = $db;
    }
    public function inspect(array $tables): array
    {
        $valid = array();
        foreach ($tables as $table) {
            if (is_string($table) && preg_match('/^[A-Za-z0-9_]+$/D', $table) === 1) {
                $valid[$table] = $table;
            }
        }
        $tables = array_values($valid);
        if ($tables === array()) {
            return array();
        }

        $holders = array();
        $parameters = array();
        foreach ($tables as $index => $table) {
            $key = 'table_' . $index;
            $holders[] = ':' . $key;
            $parameters[$key] = $table;
        }

        $stmt = $this->db->prepare('SELECT table_name AS table_name, column_name AS column_name
            FROM information_schema.columns
            WHERE table_schema = DATABASE()
              AND table_name IN (' . implode(',', $holders) . ')');
        if ($stmt === false || !$stmt->execute($parameters)) {
            throw new RuntimeException('Unable to inspect database schema.');
        }
        $schema = array();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $table = (string)$row['table_name'];
            $column = (string)$row['column_name'];
            $schema[$table][$column] = true;
        }
        $stmt->closeCursor();
        return $schema;
    }

    public function tableExists(string $table): bool
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = :table');
        $stmt->execute([':table' => $table]);
        return (int) $stmt->fetchColumn() > 0;
    }
    public function columnExists(string $table, string $column): bool
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE()
               AND table_name = :table
               AND column_name = :column');
        $stmt->execute([':table' => $table, ':column' => $column]);
        return (int) $stmt->fetchColumn() > 0;
    }
    private $db;
}
