<?php

declare(strict_types=1);

namespace Windwalker\Cache\Storage;

use Throwable;
use Windwalker\Database\DatabaseAdapter;
use Windwalker\Database\Driver\StatementInterface;
use Windwalker\Database\Platform\AbstractPlatform;
use Windwalker\Database\Schema\Schema;
use Windwalker\ORM\ORM;
use Windwalker\Query\Query;

use function Windwalker\raw;

class DatabaseStorage implements
    StorageInterface,
    PrunableStorageInterface,
    GroupedStorageInterface,
    TouchableStorageInterface
{
    protected ORM $orm {
        get => $this->db->orm();
    }

    protected array $locked = [];

    protected array $columns = [
        'id' => 'id',
        'key' => 'key',
        'group' => 'group',
        'payload' => 'payload',
        'expired_at' => 'expired_at',
    ];

    public string $keyField {
        get => $this->columns['key'];
    }

    public string $groupField {
        get => $this->columns['group'];
    }

    public string $payloadField {
        get => $this->columns['payload'];
    }

    public string $expiredAtField {
        get => $this->columns['expired_at'];
    }

    public function __construct(
        protected DatabaseAdapter $db,
        public protected(set) string $group = '',
        protected string $table = 'cache_items',
        array $columns = [],
        protected float $pruneProbability = 0.01,
        protected bool $autoCreateTable = true,
    ) {
        $this->columns = array_merge($this->columns, $columns);
    }

    public function save(string $key, mixed $value, int $expiration = 0): bool
    {
        try {
            return $this->saveInternal($key, $value, $expiration);
        } catch (Throwable $e) {
            // Lazy create table only when first save fails and table is missing.
            if (!$this->autoCreateTable || $this->tableExists()) {
                throw $e;
            }

            $this->ensureTableExists();

            return $this->saveInternal($key, $value, $expiration);
        }
    }

    public function get(string $key): mixed
    {
        $payload = $this->orm->select($this->payloadField)
            ->from($this->table)
            ->where($this->keyField, $key)
            ->where($this->groupField, $this->group)
            // AND (A OR B)
            ->orWhereGroup(
                function (Query $query) {
                    $query->where($this->expiredAtField, null);
                    $query->where(
                        $this->expiredAtField,
                        '>',
                        raw($this->getCurrentTimestampStatement())
                    );
                }
            )
            ->result();

        return $payload;
    }

    public function has(string $key): bool
    {
        try {
            return $this->get($key) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    public function clear(): bool
    {
        try {
            $this->orm->delete($this->table)
                ->where($this->groupField, $this->group)
                ->execute();
        } catch (Throwable $e) {
            // A table which is not lazy created yet has nothing to clear.
            if (!$this->autoCreateTable || $this->tableExists()) {
                throw $e;
            }
        }

        return true;
    }

    public function remove(string $key): bool
    {
        try {
            $this->orm->delete($this->table)
                ->where($this->keyField, $key)
                ->where($this->groupField, $this->group)
                ->execute();

            return true;
        } catch (Throwable) {
            // A table which is not lazy created yet has nothing to remove.
            try {
                return $this->autoCreateTable && !$this->tableExists();
            } catch (Throwable) {
                return false;
            }
        }
    }

    private function saveInternal(string $key, mixed $value, int $expiration = 0): bool
    {
        $expiredAt = 'NULL';

        if ($expiration) {
            $expiredAt = (string) $expiration;
        }

        // Upsert
        $query = $this->upsertQuery($key, $this->group, $value, $expiredAt);

        if ($query) {
            $query->execute();

            if ($this->shouldPrune()) {
                $this->prune();
            }

            return true;
        }

        // Fallback
        $this->orm->transaction(
            function () use ($expiredAt, $value, $key) {
                $item = $this->orm->from($this->table)
                    ->where($this->keyField, $key)
                    ->where($this->groupField, $this->group)
                    ->forUpdate()
                    ->get();

                $isNew = !$item;

                if ($isNew) {
                    $this->orm->insert($this->table)
                        ->columns(
                            $this->keyField,
                            $this->groupField,
                            $this->payloadField,
                            $this->expiredAtField,
                        )
                        ->values(
                            [
                                $key,
                                $this->group,
                                $value,
                                raw($expiredAt),
                            ]
                        )
                        ->execute();
                } else {
                    $this->orm->update($this->table)
                        ->where($this->keyField, $key)
                        ->where($this->groupField, $this->group)
                        ->set($this->payloadField, $value)
                        ->set($this->expiredAtField, raw($expiredAt))
                        ->execute();
                }
            }
        );

        if ($this->shouldPrune()) {
            $this->prune();
        }

        return true;
    }

    public function prune(): int
    {
        try {
            return $this->runPruneStatement($this->group)->countAffected();
        } catch (Throwable $e) {
            if (!$this->autoCreateTable || $this->tableExists()) {
                throw $e;
            }

            return 0;
        }
    }

    public function pruneAll(): int
    {
        return $this->runPruneStatement()->countAffected();
    }

    public function shouldPrune(): bool
    {
        return random_int(0, 100_000) / 100_000 < $this->pruneProbability;
    }

    /**
     * Get the prune probability (0.0 to 1.0)
     */
    public function getPruneProbability(): float
    {
        return $this->pruneProbability;
    }

    /**
     * Set the prune probability (0.0 to 1.0)
     *
     * @param  float  $probability
     *
     * @return  static  Return self to support chaining.
     */
    public function setPruneProbability(float $probability): static
    {
        $this->pruneProbability = max(0.0, min(1.0, $probability));

        return $this;
    }

    #[\NoDiscard]
    public function withGroup(string $group): static
    {
        $new = clone $this;
        $new->group = $group;

        return $new;
    }

    public function updateExpiration(string $key, int $expiration = 0): bool
    {
        // An expiration of 0 means "never expires", consistent with save()/saveInternal(),
        // which is represented as SQL NULL rather than the literal integer 0.
        $query = $this->db->createQuery();

        $stmt = $query->update($this->table)
            ->set($this->expiredAtField, $expiration ?: null)
            ->where($this->keyField, $key)
            ->where($this->groupField, $this->group)
            ->execute();

        return $stmt->countAffected() !== 0;
    }

    private function upsertQuery(string $key, string $group, string $payload, string $expiredAt): ?Query
    {
        $platform = $this->db->getPlatform();

        if (
            $platform->getName() === AbstractPlatform::SQLSERVER
            && version_compare($this->db->getDriver()->getVersion(), '10', '<')
        ) {
            return null;
        }

        return $this->db->createQuery()
            ->upsert($this->table)
            ->set($this->keyField, $key)
            ->set($this->groupField, $group)
            ->set($this->payloadField, $payload)
            ->set($this->expiredAtField, $expiredAt === 'NULL' ? null : (int) $expiredAt)
            ->onConflict($this->keyField, $this->groupField)
            ->onConflictUpdateColumns($this->payloadField, $this->expiredAtField);
    }

    private function runPruneStatement(?string $group = null): StatementInterface
    {
        $query = $this->orm->delete($this->table)
            ->where($this->expiredAtField, '<', raw($this->getCurrentTimestampStatement()));

        if ($group !== null) {
            $query->where($this->groupField, $group);
        }

        return $query->execute();
    }

    private function getCurrentTimestampStatement(): string
    {
        return match ($this->db->getPlatform()->getName()) {
            AbstractPlatform::MYSQL => 'UNIX_TIMESTAMP(NOW(6))',
            AbstractPlatform::SQLITE => "(julianday('now') - 2440587.5) * 86400.0",
            AbstractPlatform::POSTGRESQL => 'CAST(EXTRACT(epoch FROM NOW()) AS DOUBLE PRECISION)',
            // 'oci' => "(CAST(systimestamp AT TIME ZONE 'UTC' AS DATE) - DATE '1970-01-01') * 86400 + TO_NUMBER(TO_CHAR(systimestamp AT TIME ZONE 'UTC', 'SSSSS.FF'))",
            AbstractPlatform::SQLSERVER => "CAST(DATEDIFF_BIG(ms, '1970-01-01', SYSUTCDATETIME()) AS FLOAT) / 1000.0",
            default => new \DateTimeImmutable()->format('U.u'),
        };
    }

    public static function createTable(DatabaseAdapter $db, string $table = 'cache_items'): void
    {
        $db->getTableManager($table)->create(
            function (Schema $schema) use ($db) {
                if ($db->getPlatform()->getName() === AbstractPlatform::SQLITE) {
                    $schema->primary('id');
                } else {
                    $schema->primaryBigint('id');
                }

                $schema->varchar('key');
                $schema->varchar('group');
                $schema->longtext('payload');
                $schema->integer('expired_at')->nullable(true);

                $schema->addUniqueKey(['key', 'group']);
                $schema->addIndex('expired_at');
            }
        );
    }

    protected function ensureTableExists(): void
    {
        static::createTable($this->db, $this->table);
    }

    protected function tableExists(): bool
    {
        return $this->db->getTableManager($this->table)->exists();
    }
}
