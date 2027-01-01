<?php

/**
 * This file is part of the Phalcon Framework.
 *
 * (c) Phalcon Team <team@phalcon.io>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * Implementation of this file has been influenced by AtlasPHP
 *
 * @link    https://github.com/atlasphp/Atlas.Query
 * @license https://github.com/atlasphp/Atlas.Query/blob/1.x/LICENSE.md
 */

declare(strict_types=1);

namespace Phalcon\DataMapper\Query;

use Phalcon\Contracts\DataMapper\DataMapperTypes;
use Phalcon\DataMapper\Pdo\Connection;
use Phalcon\Support\Traits\WeakTypesTrait;

use function array_merge;
use function array_values;
use function is_int;
use function ltrim;

/**
 * Insert Query
 *
 * @phpstan-import-type datamapper_clauses from DataMapperTypes
 * @phpstan-import-type datamapper_column_values from DataMapperTypes
 * @phpstan-import-type datamapper_write_store from DataMapperTypes
 *
 * @property datamapper_write_store $store
 */
class Insert extends AbstractQuery
{
    use WeakTypesTrait;

    /**
     * Insert constructor.
     */
    public function __construct(Connection $connection, Bind $bind)
    {
        parent::__construct($connection, $bind);

        $this->store["FROM"]      = "";
        $this->store["RETURNING"] = [];
    }

    /**
     * Sets a column for the `INSERT` query
     */
    public function column(string $column, mixed $value = null, int $type = -1): Insert
    {
        $this->store["COLUMNS"][$column] = ":" . $column;

        $this->bindColumn($column, $value, $type);

        return $this;
    }

    /**
     * Mass sets columns and values for the `INSERT`
     *
     * @phpstan-param datamapper_column_values $columns
     */
    public function columns(array $columns): Insert
    {
        foreach ($columns as $column => $value) {
            if (is_int($column)) {
                self::weakCallMethod($this, 'column', [$value]);
            } else {
                $this->column($column, $value);

                if (null === $value) {
                    $this->bind->setValue($column, null);
                }
            }
        }

        return $this;
    }

    /**
     * Returns the id of the last inserted record
     */
    public function getLastInsertId(?string $name = null): string
    {
        return $this->connection->lastInsertId($name);
    }

    public function getStatement(): string
    {
        return "INSERT"
            . $this->buildFlags()
            . " INTO " . $this->store["FROM"]
            . $this->buildColumns()
            . $this->buildReturning();
    }

    /**
     * Adds table(s) in the query
     */
    public function into(string $table): Insert
    {
        $this->store["FROM"] = $table;

        return $this;
    }

    /**
     * Resets the internal store
     */
    public function reset(): void
    {
        parent::reset();

        $this->store["FROM"]      = "";
        $this->store["RETURNING"] = [];
    }

    /**
     * Adds the `RETURNING` clause
     *
     * @phpstan-param datamapper_clauses $columns
     */
    public function returning(array $columns): Insert
    {
        $this->store["RETURNING"] = array_merge(
            $this->store["RETURNING"],
            $columns
        );

        return $this;
    }

    /**
     * Sets a column = value condition
     *
     * @phpstan-param string|null $value
     */
    public function set(string $column, mixed $value = null): Insert
    {
        if (null === $value) {
            $value = "NULL";
        }

        $this->store["COLUMNS"][$column] = $value;

        $this->bind->remove($column);

        return $this;
    }

    /**
     * Builds the column list
     */
    private function buildColumns(): string
    {
        $columns = [];

        foreach ($this->store["COLUMNS"] as $column => $value) {
            /** @var string $quoted */
            $quoted    = self::weakCallMethod($this, 'quoteIdentifier', [$column]);
            $columns[] = $quoted;
        }

        return " ("
            . ltrim($this->indent($columns, ","))
            . ") VALUES ("
            . ltrim($this->indent(array_values($this->store["COLUMNS"]), ","))
            . ")";
    }
}
