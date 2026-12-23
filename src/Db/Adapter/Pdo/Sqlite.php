<?php

/**
 * This file is part of the Phalcon Framework.
 *
 * (c) Phalcon Team <team@phalcon.io>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Phalcon\Db\Adapter\Pdo;

use Phalcon\Contracts\Db\DbTypes;
use Phalcon\Db\Adapter\Pdo\AbstractPdo as PdoAdapter;
use Phalcon\Db\Column;
use Phalcon\Db\ColumnInterface;
use Phalcon\Db\Dialect\Sqlite as SqliteDialect;
use Phalcon\Db\Enum;
use Phalcon\Db\Exception;
use Phalcon\Db\Exceptions\MissingSqliteDatabase;
use Phalcon\Db\Index;
use Phalcon\Db\IndexInterface;
use Phalcon\Db\RawValue;
use Phalcon\Db\Reference;
use Phalcon\Db\ReferenceInterface;
use Phalcon\Support\Traits\WeakTypesTrait;

use function preg_match;
use function strcasecmp;
use function strtolower;
use function trigger_error;

/**
 * Specific functions for the SQLite database system
 *
 * ```php
 * use Phalcon\Db\Adapter\Pdo\Sqlite;
 *
 * $connection = new Sqlite(
 *     [
 *         "dbname" => "/tmp/test.sqlite",
 *     ]
 * );
 * ```
 *
 * @phpstan-import-type db_describe_row from DbTypes
 * @phpstan-import-type db_dsn_defaults from DbTypes
 * @phpstan-import-type db_index_columns from DbTypes
 * @phpstan-import-type db_reference_build from DbTypes
 */
class Sqlite extends PdoAdapter
{
    use WeakTypesTrait;

    protected string $dialectType = "sqlite";

    protected string $type = "sqlite";

    /**
     * Constructor for Phalcon\Db\Adapter\Pdo\Sqlite
     */
    public function __construct(array $descriptor)
    {
        if (isset($descriptor["charset"])) {
            trigger_error(
                "SQLite does not allow the charset to be changed in the DSN."
            );
        }

        parent::__construct($descriptor);
    }

    /**
     * This method is automatically called in Phalcon\Db\Adapter\Pdo
     * constructor. Call it when you need to restore a database connection.
     *
     * @throws Exception
     */
    public function connect(array $descriptor = []): void
    {
        if (empty($descriptor)) {
            $descriptor = $this->descriptor;
        }

        if (isset($descriptor["dbname"])) {
            $descriptor["dsn"] = $descriptor["dbname"];

            unset($descriptor["dbname"]);
        } elseif (!isset($descriptor["dsn"])) {
            throw new MissingSqliteDatabase();
        }

        parent::connect($descriptor);
    }

    /**
     * Returns an array of Phalcon\Db\Column objects describing a table
     *
     * ```php
     * print_r(
     *     $connection->describeColumns("posts")
     * );
     * ```
     *
     * @param string $schema
     *
     * @return array|ColumnInterface[]
     * @throws Exception
     */
    public function describeColumns(
        string $table,
        string | null $schema = null
    ): array {
        $oldColumn   = null;
        $sizePattern = "#\\((\d+)(?:,\\s*(\d+))*\\)#";
        $columns     = [];

        /**
         * We're using FETCH_NUM to fetch the columns
         */
        $fields = $this->fetchAll(
            $this->dialect->describeColumns($table, $schema),
            Enum::FETCH_NUM
        );

        /**
         * $field[5] is the position of the column in the primary key (1, 2,
         * ...). A position above 1 means a composite primary key. SQLite
         * does not generate the columns of a composite primary key.
         */
        $compositeKey = false;

        foreach ($fields as $field) {
            if ($field[5] > 1) {
                $compositeKey = true;

                break;
            }
        }

        foreach ($fields as $field) {
            /**
             * By default, the bind types is 2 (string). SQLite hands back
             * native types, so a row value is any scalar.
             *
             * @var array<array-key, scalar|null> $field
             */
            $definition = [
                "bindType" => Column::BIND_PARAM_STR,
            ];

            /**
             * By checking every column type we convert it to a
             * Phalcon\Db\Column
             */
            /** @var string $columnType */
            $columnType = $field[2];

            /**
             * The order of these IF statements matters. Since we are using
             * memstr to figure out whether a particular string exists in the
             * columnType we will end up with false positives if the order
             * changes.
             *
             * For instance if we have a `varchar` column and we check for
             * `char` first, then that will match. Therefore we have firs the IF
             * statements that are "unique" and further down the ones that can
             * appear a substrings of the columnType above them.
             *
             * BIGINT/INT
             */
            $lowerType = strtolower($columnType);
            switch (true) {
                case str_contains($lowerType, "bigint"):
                    /**
                     * Bigint are int
                     */
                    $definition["type"]      = Column::TYPE_BIGINTEGER;
                    $definition["isNumeric"] = true;
                    $definition["bindType"]  = Column::BIND_PARAM_STR;

                    break;
                case str_contains($lowerType, "tinyint(1)"):
                    /**
                     * Tinyint(1) is boolean
                     */
                    $definition["type"]     = Column::TYPE_BOOLEAN;
                    $definition["bindType"] = Column::BIND_PARAM_BOOL;
                    $columnType             = "boolean"; // Change column type to skip size check

                    break;
                case str_contains($lowerType, "int"):
                    /**
                     * Smallint/Integers/Int are int
                     */
                    $definition["type"]      = Column::TYPE_INTEGER;
                    $definition["isNumeric"] = true;
                    $definition["bindType"]  = Column::BIND_PARAM_INT;

                    if (!$compositeKey && $field[5]) {
                        $definition["autoIncrement"] = true;
                    }

                    break;
                    /**
                     * ENUM
                     */
                case str_contains($lowerType, "enum"):
                    /**
                     * Enum are treated as char
                     */
                    $definition["type"] = Column::TYPE_CHAR;

                    break;
                    /**
                     * DATE/DATETIME
                     */
                case str_contains($lowerType, "datetime"):
                    /**
                     * Special type for datetime
                     */
                    $definition["type"] = Column::TYPE_DATETIME;

                    break;
                    /**
                     * ENUM
                     */
                case str_contains($lowerType, "date"):
                    /**
                     * Date/Datetime are varchars
                     */
                    $definition["type"] = Column::TYPE_DATE;

                    break;
                    /**
                     * FLOAT/DECIMAL/DOUBLE
                     */
                case str_contains($lowerType, "decimal"):
                    /**
                     * Decimals are floats
                     */
                    $definition["type"]      = Column::TYPE_DECIMAL;
                    $definition["isNumeric"] = true;
                    $definition["bindType"]  = Column::BIND_PARAM_DECIMAL;

                    break;
                case str_contains($lowerType, "float"):
                    /**
                     * Float/Smallfloats/Decimals are float
                     */
                    $definition["type"]      = Column::TYPE_FLOAT;
                    $definition["isNumeric"] = true;
                    $definition["bindType"]  = Column::BIND_PARAM_DECIMAL;

                    break;
                case str_contains($lowerType, "real"):
                    /**
                     * Real are float
                     */
                    $definition["type"]      = Column::TYPE_FLOAT;
                    $definition["isNumeric"] = true;
                    $definition["bindType"]  = Column::BIND_PARAM_DECIMAL;

                    break;
                    /**
                     * TIMESTAMP
                     */
                case str_contains($lowerType, "timestamp"):
                    /**
                     * Timestamp as date
                     */
                    $definition["type"] = Column::TYPE_TIMESTAMP;

                    break;
                    /**
                     * TEXT/VARCHAR/CHAR
                     */
                case str_contains($lowerType, "varchar"):
                    /**
                     * Varchar are varchars
                     */
                    $definition["type"] = Column::TYPE_VARCHAR;

                    break;
                case str_contains($lowerType, "char"):
                    /**
                     * Chars are chars
                     */
                    $definition["type"] = Column::TYPE_CHAR;

                    break;
                    /**
                     * TEXT
                     */
                case str_contains($lowerType, "text"):
                    $definition["type"] = Column::TYPE_TEXT;

                    break;
                    /**
                     * TINYBLOB/MEDIUMBLOB/LONGBLOB/BLOB
                     *
                     * The `blob` check must be last because the other names contain it.
                     */
                case str_contains($lowerType, "tinyblob"):
                    $definition["type"] = Column::TYPE_TINYBLOB;

                    break;
                case str_contains($lowerType, "mediumblob"):
                    $definition["type"] = Column::TYPE_MEDIUMBLOB;

                    break;
                case str_contains($lowerType, "longblob"):
                    $definition["type"] = Column::TYPE_LONGBLOB;

                    break;
                case str_contains($lowerType, "blob"):
                    $definition["type"] = Column::TYPE_BLOB;

                    break;
                default:
                    /**
                     * By default is string
                     */
                    $definition["type"] = Column::TYPE_VARCHAR;
            }

            /**
             * If the column type has a parentheses we try to get the column
             * size from it
             */
            $matches = [];
            if (
                str_contains($columnType, "(") &&
                preg_match($sizePattern, $columnType, $matches)
            ) {
                if (isset($matches[1])) {
                    $definition["size"] = (int)$matches[1];
                }

                if (isset($matches[2])) {
                    $definition["scale"] = (int)$matches[2];
                }
            }

            /**
             * Check if the column is unsigned, only MySQL support this
             */
            if (str_contains($columnType, "unsigned")) {
                $definition["unsigned"] = true;
            }

            /**
             * Positions
             */
            if (null === $oldColumn) {
                $definition["first"] = true;
            } else {
                $definition["after"] = $oldColumn;
            }

            /**
             * Check if the field is primary key
             */
            if ($field[5]) {
                $definition["primary"] = true;
            }

            /**
             * Check if the column allows null values
             */
            if ($field[3] === 0) {
                $definition["notNull"] = false;
            }

            /**
             * Detect a generated/computed column from the `table_xinfo`
             * `hidden` flag (field index 6). 2 = VIRTUAL, 3 = STORED.
             * SQLite does not expose the expression through any pragma, so
             * `getGenerationExpression()` round-trips as an empty string.
             */
            $hiddenFlag = isset($field[6]) ? (int) $field[6] : 0;

            if ($hiddenFlag === 2 || $hiddenFlag === 3) {
                $definition['generated']        = '';
                $definition['generationStored'] = ($hiddenFlag === 3);
            } else {
                /**
                 * Check if the column is default values
                 * When field is empty default value is null
                 */
                /** @var string $rawDefault */
                $rawDefault = $field[4] ?? '';

                if (
                    '' !== $rawDefault &&
                    0 !== strcasecmp($rawDefault, "null")
                ) {
                    $definition["default"] = preg_replace(
                        "/(?:^')|(?:'$)/",
                        "",
                        $rawDefault
                    );
                }
            }

            /**
             * Every route is stored as a Phalcon\Db\Column
             */
            /** @var string $columnName */
            $columnName = $field[1];
            $columns[]  = new Column($columnName, $definition);
            $oldColumn  = $columnName;
        }

        return $columns;
    }

    /**
     * Lists table indexes
     *
     * ```php
     * print_r(
     *     $connection->describeIndexes("co_orders_x_products")
     * );
     * ```
     *
     * @param string $schema
     *
     * @return array|IndexInterface[]
     */
    public function describeIndexes(
        string $table,
        string | null $schema = null
    ): array {
        /** @var array<string, array{columns: db_index_columns, type: string}> $indexes */
        $indexes = [];

        /** @var SqliteDialect $dialect */
        $dialect = $this->dialect;

        foreach ($this->fetchAll($dialect->describeIndexes($table, $schema)) as $index) {
            /** @var db_describe_row $index */
            $keyName = (string) $index["name"];

            if (!isset($indexes[$keyName])) {
                $indexes[$keyName] = [];
            }

            $columns = $indexes[$keyName]["columns"] ?? [];

            $describeIndexes = $this->fetchAll(
                $dialect->describeIndex($keyName),
                Enum::FETCH_ASSOC
            );

            foreach ($describeIndexes as $describeIndex) {
                /** @var db_describe_row $describeIndex */
                $columns[] = (string) $describeIndex["name"];
            }

            $indexes[$keyName]["columns"] = $columns;

            $indexSql = $this->fetchColumn(
                $dialect->listIndexesSql($table, $schema, $keyName)
            );

            $indexes[$keyName]["type"] = "";
            if ($index["unique"]) {
                if (preg_match("# UNIQUE #i", (string) $indexSql)) {
                    $indexes[$keyName]["type"] = "UNIQUE";
                } else {
                    $indexes[$keyName]["type"] = "PRIMARY";
                }
            }
        }

        $indexObjects = [];
        foreach ($indexes as $name => $index) {
            /** @var array{columns: db_index_columns, type: string} $index */
            /** @var Index $indexObject */
            $indexObject         = self::weakNew(Index::class, [
                $name,
                $index["columns"],
                $index["type"],
            ]);
            $indexObjects[$name] = $indexObject;
        }

        return $indexObjects;
    }

    /**
     * Lists table references
     *
     * @param string $schema
     *
     * @return array|ReferenceInterface[]
     * @throws Exception
     */
    public function describeReferences(
        string $table,
        string | null $schema = null
    ): array {
        /** @var array<string, db_reference_build> $references */
        $references  = [];
        $primaryKeys = [];
        $records     = $this->fetchAll(
            $this->dialect->describeReferences($table, $schema),
            Enum::FETCH_NUM
        );

        /**
         * PRAGMA foreign_key_list gives one row for each column of a key. The
         * rows of one key have the same id (column 0), in the order of the
         * key columns (column 1).
         */
        foreach ($records as $reference) {
            /** @var db_describe_row $reference */
            $constraintName = "foreign_key_" . $reference[0];

            $referencedSchema  = $references[$constraintName]["referencedSchema"] ?? null;
            $referencedTable   = $references[$constraintName]["referencedTable"] ?? $reference[2];
            $columns           = $references[$constraintName]["columns"] ?? [];
            $referencedColumns = $references[$constraintName]["referencedColumns"] ?? [];

            $referencedColumn = $reference[4];

            /**
             * A key with no referenced columns references the primary key of
             * the referenced table, and its rows have null in column 4. The
             * primary key columns come in the order of pk (column 5 of
             * PRAGMA table_xinfo), and match the key columns by position.
             */
            if (null === $referencedColumn) {
                if (!isset($primaryKeys[$referencedTable])) {
                    $primaryKey = [];
                    $rows       = $this->fetchAll(
                        $this->dialect->describeColumns((string) $referencedTable),
                        Enum::FETCH_NUM
                    );

                    foreach ($rows as $column) {
                        /** @var db_describe_row $column */
                        $position = (int) $column[5];

                        if ($position > 0) {
                            $primaryKey[$position - 1] = $column[1];
                        }
                    }

                    $primaryKeys[$referencedTable] = $primaryKey;
                }

                $referencedColumn = $primaryKeys[$referencedTable][(int) $reference[1]] ?? null;
            }

            $columns[]           = $reference[3];
            $referencedColumns[] = $referencedColumn;

            $references[$constraintName] = [
                "referencedSchema"  => $referencedSchema,
                "referencedTable"   => $referencedTable,
                "columns"           => $columns,
                "referencedColumns" => $referencedColumns,
            ];
        }

        $referenceObjects = [];
        foreach ($references as $name => $arrayReference) {
            /** @var db_reference_build $arrayReference */
            $referenceObjects[$name] = new Reference(
                (string) $name,
                [
                    "referencedSchema"  => $arrayReference["referencedSchema"],
                    "referencedTable"   => $arrayReference["referencedTable"],
                    "columns"           => $arrayReference["columns"],
                    "referencedColumns" => $arrayReference["referencedColumns"],
                ]
            );
        }

        return $referenceObjects;
    }

    /**
     * Returns the default value to make the RBDM use the default value declared
     * in the table definition
     *
     *```php
     * // Inserting a new invoice with a valid default value for the column 'inv_total'
     * $success = $connection->insert(
     *     "co_invoices",
     *     [
     *         "Test Invoice",
     *         $connection->getDefaultValue(),
     *     ],
     *     [
     *         "inv_title",
     *         "inv_total",
     *     ]
     * );
     *```
     */
    public function getDefaultValue(): RawValue
    {
        return new RawValue("NULL");
    }

    /**
     * SQLite does not support the DEFAULT keyword
     *
     * @deprecated Will re removed in the next version
     */
    public function supportsDefaultValue(): bool
    {
        return false;
    }

    /**
     * Check whether the database system requires an explicit value for identity
     * columns
     */
    public function useExplicitIdValue(): bool
    {
        return true;
    }

    /**
     * Returns PDO adapter DSN defaults as a key-value map.
     *
     * @phpstan-return db_dsn_defaults
     */
    protected function getDsnDefaults(): array
    {
        return [];
    }
}
