<?php

declare(strict_types=1);

namespace Windwalker\Database\Platform;

use Windwalker\Data\Collection;
use Windwalker\Database\Driver\ConnectionInterface;
use Windwalker\Database\Driver\StatementInterface;
use Windwalker\Database\Schema\Ddl\Column;
use Windwalker\Database\Schema\Ddl\Index;
use Windwalker\Database\Schema\Schema;
use Windwalker\Query\Clause\AlterClause;
use Windwalker\Query\Clause\Clause;
use Windwalker\Query\Escaper;
use Windwalker\Query\Query;
use Windwalker\Utilities\Str;

use function Windwalker\collect;
use function Windwalker\raw;

/**
 * The MysqlPlatform class.
 */
class MySQLPlatform extends AbstractPlatform
{
    protected string $name = self::MYSQL;

    protected ?bool $isMariaDB = null;

    /**
     * @inheritDoc
     */
    public function listDatabasesQuery(): Query
    {
        return $this->listSchemaQuery();
    }

    public function listSchemaQuery(): Query
    {
        return $this->createQuery()
            ->select('SCHEMA_NAME')
            ->from('INFORMATION_SCHEMA.SCHEMATA')
            ->where('SCHEMA_NAME', '!=', 'INFORMATION_SCHEMA');
    }

    public function listTablesQuery(?string $schema): Query
    {
        $query = $this->createQuery()
            ->select(
                [
                    'TABLE_NAME',
                    'TABLE_SCHEMA',
                    'TABLE_TYPE',
                    raw('NULL AS VIEW_DEFINITION'),
                    raw('NULL AS CHECK_OPTION'),
                    raw('NULL AS IS_UPDATABLE'),
                ]
            )
            ->from('INFORMATION_SCHEMA.TABLES')
            ->where('TABLE_TYPE', 'BASE TABLE');

        if ($schema !== null) {
            $query->where('TABLE_SCHEMA', $schema);
        } else {
            $query->where('TABLE_SCHEMA', raw('(SELECT DATABASE())'));
        }

        return $query;
    }

    public function listViewsQuery(?string $schema): Query
    {
        $query = $this->db->select(
            [
                'TABLE_NAME',
                'TABLE_SCHEMA',
                raw('\'VIEW\' AS TABLE_TYPE'),
                'VIEW_DEFINITION',
                'CHECK_OPTION',
                'IS_UPDATABLE',
            ]
        )
            ->from('INFORMATION_SCHEMA.VIEWS');

        if ($schema !== null) {
            $query->where('TABLE_SCHEMA', $schema);
        } else {
            $query->where('TABLE_SCHEMA', raw('(SELECT DATABASE())'));
        }

        return $query;
    }

    public function listColumnsQuery(string $table, ?string $schema): Query
    {
        $query = $this->db->select(
            [
                'ORDINAL_POSITION',
                'COLUMN_DEFAULT',
                'IS_NULLABLE',
                'DATA_TYPE',
                'CHARACTER_MAXIMUM_LENGTH',
                'DATETIME_PRECISION',
                'CHARACTER_OCTET_LENGTH',
                'CHARACTER_SET_NAME',
                'COLLATION_NAME',
                'NUMERIC_PRECISION',
                'NUMERIC_SCALE',
                'COLUMN_NAME',
                'COLUMN_TYPE',
                'COLUMN_COMMENT',
                'EXTRA',
                'GENERATION_EXPRESSION',
            ]
        )
            ->from('INFORMATION_SCHEMA.COLUMNS')
            ->where('TABLE_NAME', $this->db->replacePrefix($table))
            ->order('ORDINAL_POSITION');

        if ($schema !== null) {
            $query->where('TABLE_SCHEMA', $schema);
        } else {
            $query->where('TABLE_SCHEMA', raw('(SELECT DATABASE())'));
        }

        return $query;
    }

    public function listIndexesQuery(string $table, ?string $schema): Query
    {
        $columns = [
            'TABLE_SCHEMA',
            'TABLE_NAME',
            'NON_UNIQUE',
            'INDEX_NAME',
            'COLUMN_NAME',
            'SEQ_IN_INDEX',
            'COLLATION',
            'CARDINALITY',
            'SUB_PART',
            'INDEX_COMMENT',
        ];

        if ($this->supportsIndexExpression()) {
            $columns[] = 'EXPRESSION';
        }

        $query = $this->db->select($columns)
            ->from('INFORMATION_SCHEMA.STATISTICS')
            ->where('TABLE_NAME', $this->db->replacePrefix($table));

        if ($schema !== null) {
            $query->where('TABLE_SCHEMA', $schema);
        } else {
            $query->where('TABLE_SCHEMA', raw('(SELECT DATABASE())'));
        }

        return $query;
    }

    public function listConstraintsQuery(string $table, ?string $schema): Query
    {
        return $this->db->select(
            [
                'TABLE_NAME',
                'CONSTRAINT_NAME',
                'CONSTRAINT_TYPE',
            ]
        )
            ->from('INFORMATION_SCHEMA.TABLE_CONSTRAINTS')
            ->where('TABLE_NAME', $this->db->replacePrefix($table))
            ->tap(
                static function (Query $query) use ($schema) {
                    if ($schema !== null) {
                        $query->where('TABLE_SCHEMA', $schema);
                    } else {
                        $query->where('TABLE_SCHEMA', raw('(SELECT DATABASE())'));
                    }
                }
            );
    }

    /**
     * @inheritDoc
     */
    public function listColumns(string $table, ?string $schema = null): array
    {
        $columns = [];

        $isMariaDB = $this->isMariaDB();

        $checks = $isMariaDB ? $this->listCheckConstraints($schema, $table) : collect();

        foreach ($this->loadColumnsStatement($table, $schema) as $row) {
            $erratas = [];
            $matches = [];

            // Enum/Set
            if (preg_match('/^(?:enum|set)\((.+)\)$/i', $row['COLUMN_TYPE'], $matches)) {
                $permittedValues = $matches[1];

                if (
                    preg_match_all(
                        "/\\s*'((?:[^']++|'')*+)'\\s*(?:,|\$)/",
                        $permittedValues,
                        $matches,
                        PREG_PATTERN_ORDER
                    )
                ) {
                    $permittedValues = str_replace("''", "'", $matches[1]);
                } else {
                    $permittedValues = [$permittedValues];
                }

                $erratas['permitted_values'] = $permittedValues;
            }

            [$type, $scale, $precision] = $this->getDataType()::extract($row['COLUMN_TYPE']);

            if (
                $scale !== ''
                // MSQL 8.0 remove length expr from int type
                && $type !== 'int'
            ) {
                $erratas['custom_length'] = rtrim($scale . ',' . $precision, ',');
            }

            // Timestamp
            if (str_contains($row['EXTRA'], 'on update')) {
                $erratas['on_update'] = 'current_timestamp()';
            }

            // Nullable
            $isNullable = 'YES' === $row['IS_NULLABLE'];

            // Is JSON
            if ($isMariaDB) {
                $erratas['is_json'] = str_contains($checks[$row['COLUMN_NAME']] ?? '', 'json_valid');

                if (
                    is_string($row['COLUMN_DEFAULT'])
                ) {
                    // After MariaDB 10.2.7, the COLUMN_DEFAULT will surround with quotes if is string type.
                    // @see https://mariadb.com/kb/en/information-schema-columns-table/
                    if (
                        Str::startsWith($row['COLUMN_DEFAULT'], "'")
                        && Str::endsWith($row['COLUMN_DEFAULT'], "'")
                    ) {
                        $row['COLUMN_DEFAULT'] = Escaper::stripQuote($row['COLUMN_DEFAULT']);
                    }

                    // MariaDB may return NULL value as `NULL` string. We convert it to real NULL
                    if ($row['COLUMN_DEFAULT'] === 'NULL' && $isNullable) {
                        $row['COLUMN_DEFAULT'] = null;
                    }
                }
            } else {
                $erratas['is_json'] = strtolower($row['DATA_TYPE']) === 'json';
            }

            $columns[$row['COLUMN_NAME']] = [
                'column_name' => $row['COLUMN_NAME'],
                'ordinal_position' => $row['ORDINAL_POSITION'],
                'column_default' => $row['COLUMN_DEFAULT'],
                'is_nullable' => $isNullable,
                'data_type' => $row['DATA_TYPE'],
                'character_maximum_length' => $row['CHARACTER_MAXIMUM_LENGTH']
                    ?? (((int) ($row['DATETIME_PRECISION'] ?? 0)) > 0 ? $row['DATETIME_PRECISION'] : null),
                'character_octet_length' => $row['CHARACTER_OCTET_LENGTH'],
                'character_set_name' => $row['CHARACTER_SET_NAME'],
                'collation_name' => $row['COLLATION_NAME'],
                'numeric_precision' => $row['NUMERIC_PRECISION'],
                'numeric_scale' => $row['NUMERIC_SCALE'],
                'numeric_unsigned' => str_contains($row['COLUMN_TYPE'], 'unsigned'),
                'comment' => $row['COLUMN_COMMENT'],
                'auto_increment' => $row['EXTRA'] === 'auto_increment',
                ...(($row['GENERATION_EXPRESSION'] ?? '') !== '' ? [
                    'generation_expression' => $row['GENERATION_EXPRESSION'],
                    'generated_stored' => str_contains((string) $row['EXTRA'], 'STORED GENERATED'),
                ] : []),
                'erratas' => $erratas,
            ];
        }

        return $columns;
    }

    public function listCheckConstraints(?string $schema, string $table): Collection
    {
        return $this->db->createQuery()
            ->select('cc.CONSTRAINT_NAME', 'cc.CHECK_CLAUSE')
            ->from('information_schema.CHECK_CONSTRAINTS', 'cc')
            ->leftJoin(
                'information_schema.TABLE_CONSTRAINTS',
                'tc',
                [
                    ['tc.CONSTRAINT_SCHEMA', '=', raw('cc.CONSTRAINT_SCHEMA')],
                    ['tc.CONSTRAINT_NAME', '=', raw('cc.CONSTRAINT_NAME')],
                ]
            )
            ->where('cc.CONSTRAINT_SCHEMA', $schema ?? raw('DATABASE()'))
            ->where('tc.TABLE_NAME', $table)
            ->all()
            ->mapWithKeys(fn(Collection $item) => [$item->CONSTRAINT_NAME => $item->CHECK_CLAUSE]);
    }

    /**
     * @inheritDoc
     */
    public function listConstraints(string $table, ?string $schema = null): array
    {
        // JOIN of INFORMATION_SCHEMA table is very slow, we use 3 separate query to get constraints.
        // @see Commit: 4d6e7848268bd9a6add3f7ddc68e879f2f105da5
        // TODO: Test speed with DATABASE()

        // Query 1: TABLE_CONSTRAINTS
        $constraintItems = $this->loadConstraintsStatement($table, $schema)
            ->all()
            ->keyBy('CONSTRAINT_NAME');

        // Query 2: KEY_COLUMN_USAGE
        $query = $this->db->createQuery()
            ->select(
                [
                    'CONSTRAINT_NAME',
                    'COLUMN_NAME',
                    'REFERENCED_TABLE_SCHEMA',
                    'REFERENCED_TABLE_NAME',
                    'REFERENCED_COLUMN_NAME',
                    'REFERENCED_COLUMN_NAME',
                ]
            )
            ->from('INFORMATION_SCHEMA.KEY_COLUMN_USAGE')
            ->where('TABLE_NAME', $this->db->replacePrefix($table))
            ->tap(
                static function (Query $query) use ($schema) {
                    if ($schema !== null) {
                        $query->where('TABLE_SCHEMA', $schema);
                    } else {
                        $query->where('TABLE_SCHEMA', raw('(SELECT DATABASE())'));
                    }
                }
            );

        $kcuGroup = $this->db->prepare($query)->all()->group('CONSTRAINT_NAME');

        // Query 3: REFERENTIAL_CONSTRAINTS
        $query = $this->db->createQuery()
            ->select(
                [
                    'CONSTRAINT_NAME',
                    'MATCH_OPTION',
                    'UPDATE_RULE',
                    'DELETE_RULE',
                ]
            )
            ->from('INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS')
            ->where('TABLE_NAME', $this->db->replacePrefix($table))
            ->tap(
                static function (Query $query) use ($schema) {
                    if ($schema !== null) {
                        $query->where('CONSTRAINT_SCHEMA', $schema);
                    } else {
                        $query->where('CONSTRAINT_SCHEMA', raw('(SELECT DATABASE())'));
                    }
                }
            );

        $rcItems = $this->db->prepare($query)->all()->keyBy('CONSTRAINT_NAME');

        $checks = $constraintItems->filter(fn($row) => $row['CONSTRAINT_TYPE'] === 'CHECK')->count() > 0
            ? $this->listCheckConstraints($schema, $this->db->replacePrefix($table))
            : collect();

        $realName = null;
        $constraints = [];

        foreach ($constraintItems as $name => $row) {
            $kcuItems = $kcuGroup[$name] ?? new Collection();
            $rcItem = $rcItems[$name] ?? new Collection();

            $realName = $row['CONSTRAINT_NAME'];
            $isFK = ('FOREIGN KEY' === $row['CONSTRAINT_TYPE']);

            if ($isFK || $schema !== null) {
                $name = $realName;
            } else {
                $name = $row['TABLE_NAME'] . '_' . $realName;
            }

            $constraints[$name] = [
                'constraint_name' => $realName,
                'constraint_type' => $row['CONSTRAINT_TYPE'],
                'table_name' => $row['TABLE_NAME'],
                'columns' => [],
            ];

            if ('CHECK' === $row['CONSTRAINT_TYPE']) {
                $constraints[$name]['check_clause'] = $checks[$realName] ?? null;
                continue;
            }

            if ($isFK) {
                $constraints[$name]['referenced_table_schema'] = $kcuItems[0]['REFERENCED_TABLE_SCHEMA'];
                $constraints[$name]['referenced_table_name'] = $kcuItems[0]['REFERENCED_TABLE_NAME'];
                $constraints[$name]['referenced_columns'] = [];
                $constraints[$name]['match_option'] = $rcItem['MATCH_OPTION'];
                $constraints[$name]['update_rule'] = $rcItem['UPDATE_RULE'];
                $constraints[$name]['delete_rule'] = $rcItem['DELETE_RULE'];
            }

            foreach ($kcuItems as $kcuItem) {
                $constraints[$name]['columns'][] = $kcuItem['COLUMN_NAME'];

                if ($isFK) {
                    $constraints[$name]['referenced_columns'][] = $kcuItem['REFERENCED_COLUMN_NAME'];
                }
            }
        }

        return $constraints;
    }

    /**
     * @inheritDoc
     */
    public function listIndexes(string $table, ?string $schema = null): array
    {
        $indexGroup = $this->loadIndexesStatement($table, $schema)
            ->all()
            ->groupBy('INDEX_NAME');

        $indexes = [];

        foreach ($indexGroup as $keys) {
            // INFORMATION_SCHEMA does not guarantee the row order.
            $keys = iterator_to_array($keys, false);
            usort($keys, static fn($a, $b) => (int) $a['SEQ_IN_INDEX'] <=> (int) $b['SEQ_IN_INDEX']);

            $index = [];
            $name = $keys[0]['INDEX_NAME'];

            if ($schema === null) {
                $name = $keys[0]['TABLE_NAME'] . '_' . $name;
            }

            $index['table_schema'] = $keys[0]['TABLE_SCHEMA'];
            $index['table_name'] = $keys[0]['TABLE_NAME'];
            $index['is_unique'] = (string) $keys[0]['NON_UNIQUE'] === '0';
            $index['is_primary'] = $keys[0]['INDEX_NAME'] === 'PRIMARY';
            $index['index_name'] = $keys[0]['INDEX_NAME'];
            $index['index_comment'] = $keys[0]['INDEX_COMMENT'];

            $index['columns'] = [];

            foreach ($keys as $i => $key) {
                $isExpression = $key['COLUMN_NAME'] === null;
                $expression = $isExpression ? ($key['EXPRESSION'] ?? null) : null;
                $colName = $key['COLUMN_NAME'] ?? $expression ?? '(expression ' . ($i + 1) . ')';

                $index['columns'][$colName] = [
                    'column_name' => $colName,
                    'erratas' => [
                        'sub_parts' => $key['SUB_PART'],
                        ...($isExpression ? ['expression' => $colName] : []),
                    ],
                ];
            }

            $indexes[$name] = $index;
        }

        return $indexes;
    }

    public function getCurrentDatabase(): ?string
    {
        return $this->db->prepare('SELECT DATABASE()')->result();
    }

    public function createSchema(string $name, array $options = []): StatementInterface
    {
        return $this->createDatabase($name, $options);
    }

    public function dropSchema(string $name, array $options = []): StatementInterface
    {
        return $this->dropDatabase($name, $options);
    }

    public function createTable(Schema $schema, bool $ifNotExists = false, array $options = []): StatementInterface
    {
        $defaultOptions = [
            'auto_increment' => 1,
            'engine' => 'InnoDB',
            'charset' => 'utf8mb4',
            'collate' => 'utf8mb4_unicode_ci',
        ];

        $options = array_merge($defaultOptions, $options);
        $columns = [];
        $table = $schema->getTable();
        $tableName = $this->db->quoteName($table->schemaName . '.' . $table->getName());
        $primaries = [];

        foreach ($schema->getColumns() as $column) {
            $column = $this->prepareColumn(clone $column);

            if ($column->isPrimary()) {
                $primaries[] = $column;

                // Add AI later after table created.
                // $column = clone $column;
                // $column->autoIncrement(false);
            }

            $columns[$column->getColumnName()] = $this->getColumnExpression($column)
                ->setName($this->db->quoteName($column->getColumnName()));
        }

        if ($primaries) {
            $columns[] = sprintf(
                'PRIMARY KEY (%s)',
                implode(',', array_map(fn($col) => $this->getKeyColumnExpression($col), $primaries))
            );
        }

        foreach ($schema->getIndexes() as $index) {
            $columns[] = sprintf(
                'INDEX %s (%s)',
                $this->db->quoteName($index->indexName),
                implode(
                    ',',
                    array_map(fn($col) => $this->getKeyColumnExpression($col), $index->getColumns())
                )
            );
        }

        $sql = $this->getGrammar()::build(
            'CREATE TABLE',
            $ifNotExists ? 'IF NOT EXISTS' : null,
            $tableName,
            "(\n" . implode(",\n", $columns) . "\n)",
            $this->getGrammar()::buildConfig(
                [
                    'ENGINE' => $options['engine'] ?? 'InnoDB',
                    'AUTO_INCREMENT' => $options['auto_increment'] ?? null,
                    'DEFAULT CHARSET' => $options['charset'] ?? null,
                    'COLLATE' => $options['collate'] ?? null,
                ]
            )
        );

        $statement = $this->db->execute($sql);

        // if ($primaries) {
        //     $this->addConstraint(
        //         $table->getName(),
        //         (new Constraint(Constraint::TYPE_PRIMARY_KEY, 'pk_' . $table->getName(), $table->getName()))
        //             ->columns($primaries),
        //         $table->schemaName
        //     );
        //
        //     foreach ($primaries as $column) {
        //         if ($column->isAutoIncrement()) {
        //             $this->modifyColumn($table->getName(), $column, $table->schemaName);
        //         }
        //     }
        // }
        //
        // foreach ($schema->getIndexes() as $index) {
        //     $this->addIndex($table->getName(), $index, $table->schemaName);
        // }

        foreach ($schema->getConstraints() as $constraint) {
            // Should not set constraint name as `PRIMARY`
            if ($constraint->constraintName === 'PRIMARY') {
                throw new \RuntimeException('Should not set constraint name as `PRIMARY`.');
            }
        }

        $this->postTableModify($table, [], $schema->getConstraints(), []);

        return $statement;
    }

    public function getColumnExpression(Column $column): Clause
    {
        $pos = $column->getOption('position') ?? [];

        if ($pos[1] ?? null) {
            $pos[1] = $this->db->quoteName($pos[1]);
        }

        return $this->getGrammar()::build(
            $column->getTypeExpression($this->getDataType()),
            $column->getNumericUnsigned() ? 'UNSIGNED' : '',
            $column->getCharacterSetName() ? 'CHARACTER SET ' . $column->getCharacterSetName() : null,
            $this->getCollateExpression($column),
            $this->getGeneratedExpression($column),
            $column->getIsNullable() ? '' : 'NOT NULL',
            $column->canHasDefaultValue()
                ? 'DEFAULT ' . $this->db->quote($column->getColumnDefault())
                : '',
            $column->isAutoIncrement() ? 'AUTO_INCREMENT' : null,
            $column->getOption('on_update') ? 'ON UPDATE CURRENT_TIMESTAMP' : null,
            $column->getComment() ? 'COMMENT ' . $this->db->quote($column->getComment()) : '',
            implode(' ', $pos),
            $column->getOption('suffix'),
        );
    }

    public function renameTable(string $from, string $to, ?string $schema = null): StatementInterface
    {
        return $this->db->execute(
            $this->getGrammar()::build(
                'RENAME TABLE',
                $this->db->quoteName($schema . '.' . $from),
                'TO',
                $this->db->quoteName($schema . '.' . $to),
            )
        );
    }

    public function renameColumn(string $table, string $from, string $to, ?string $schema = null): StatementInterface
    {
        $toColumn = Column::wrap($this->listColumns($table)[$from]);

        return $this->db->execute(
            $this->getGrammar()::build(
                'ALTER TABLE',
                $this->db->quoteName($schema . '.' . $table),
                'CHANGE COLUMN',
                $this->db->quoteName($from),
                $this->db->quoteName($to),
                (string) $this->getColumnExpression($toColumn)
            )
        );
    }

    public function addIndex(string $table, Index $index, ?string $schema = null): StatementInterface
    {
        return $this->db->execute(
            $this->db->createQuery()
                ->alter('TABLE', $schema . '.' . $table)
                ->tap(
                    fn(AlterClause $alter) => $alter->addIndex(
                        $index->indexName,
                        $this->prepareKeyColumns($index->getColumns())
                    )
                )
        );
    }

    protected function getKeyColumnExpression(Column $column): Clause
    {
        $expr = parent::getKeyColumnExpression($column);

        if ($column->getIndexExpression() !== null) {
            return $expr;
        }

        $subParts = $column->getErratas()['sub_parts'] ?? null;
        $length = $column->getCharacterMaximumLength();

        $types = [
            'varchar',
            'char',
            'text',
            'longtext',
            'mediumtext',
            'blob',
            'json',
        ];

        if (
            $subParts === null
            && (!$length || $length > 150)
            && in_array($column->getDataType(), $types)
        ) {
            $subParts = 150;
        }

        if ($subParts) {
            $expr->setName($expr->getName() . '(' . $subParts . ')');
        }

        return $expr;
    }

    public function dropConstraint(string $table, string $name, ?string $schema = null): ?StatementInterface
    {
        $constraint = array_find(
            $this->listConstraints($table, $schema),
            fn($constraint) => $constraint['constraint_name'] === $name
        );

        if (!$constraint) {
            return null;
        }

        if ($constraint['constraint_type'] === 'UNIQUE') {
            $action = 'DROP INDEX';
        } else {
            $action = 'DROP ' . $constraint['constraint_type'];
        }

        return $this->db->execute(
            $this->getGrammar()::build(
                'ALTER TABLE',
                $this->db->quoteName($schema . '.' . $table),
                $action,
                $this->db->quoteName($name),
            )
        );
    }

    /**
     * start
     *
     * @return  static
     */
    public function transactionStart(): static
    {
        if (!$this->depth) {
            parent::transactionStart();
        } else {
            $savepoint = 'SP_' . $this->depth;
            $this->db->execute('SAVEPOINT ' . $this->db->quoteName($savepoint));

            $this->depth++;
        }

        return $this;
    }

    /**
     * commit
     *
     * @param  bool  $releaseConnection  *
     *
     * @return  static
     */
    public function transactionCommit(bool $releaseConnection = true): static
    {
        if ($this->depth <= 1) {
            parent::transactionCommit($releaseConnection);
        } else {
            $this->depth--;
        }

        return $this;
    }

    public function releaseKeptConnection(): ?ConnectionInterface
    {
        if ($this->depth < 1) {
            return parent::releaseKeptConnection();
        }

        return null;
    }

    /**
     * rollback
     *
     * @param  bool  $releaseConnection  *
     *
     * @return  static
     */
    public function transactionRollback(bool $releaseConnection = true): static
    {
        if ($this->depth <= 1) {
            parent::transactionRollback($releaseConnection);
        } else {
            $savepoint = 'SP_' . ($this->depth - 1);
            $this->db->execute('ROLLBACK TO SAVEPOINT ' . $this->db->quoteName($savepoint));

            $this->depth--;
        }

        return $this;
    }

    public function isMariaDB(): bool
    {
        return $this->isMariaDB ??= str_contains(
            strtolower($this->db->getDriver()->getVersion()),
            'mariadb'
        );
    }

    /**
     * Whether `INFORMATION_SCHEMA.STATISTICS.EXPRESSION` is available to read back the real
     * expression text of functional key parts. MariaDB does not expose this column, and it was
     * only added to MySQL in 8.0.13 (the same version that introduced functional indexes).
     */
    public function supportsIndexExpression(): bool
    {
        if ($this->isMariaDB()) {
            return false;
        }

        $version = (string) $this->db->getDriver()->getVersion();

        preg_match('/^\d+\.\d+\.\d+/', $version, $matches);

        return isset($matches[0]) && version_compare($matches[0], '8.0.13', '>=');
    }

    public function enableStrictMode(?array $modes = null): StatementInterface
    {
        $modes ??= [
            'ONLY_FULL_GROUP_BY',
            'STRICT_TRANS_TABLES',
            'ERROR_FOR_DIVISION_BY_ZERO',
            'NO_ENGINE_SUBSTITUTION',
            'NO_ZERO_IN_DATE',
            'NO_ZERO_DATE',
        ];

        return $this->setModes($modes);
    }

    public function setModes(array $modes): StatementInterface
    {
        return $this->db->execute("SET @@SESSION.sql_mode = '" . implode(',', $modes) . "';");
    }
}
