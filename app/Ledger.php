<?php

declare(strict_types=1);

namespace App;

use App\Exceptions\LedgerHttpException;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 钱途财经账本核心领域服务。
 *
 * 负责个人账本初始化、数据库事务与写入互斥边界、快照一致性读取、
 * 金额（分 <-> 十进制）与时间戳转换、审计日志与变更流水写入、软删除与 30 天恢复窗口。
 */
final class Ledger
{
    public const TIMEZONE = 'Asia/Shanghai';
    public const DEFAULT_CURRENCY = 'CNY';
    public const DEFAULT_LEDGER_NAME = '个人账本';
    public const RESTORE_WINDOW_SECONDS = 30 * 86400;
    public const SNAPSHOT_MAX_ATTEMPTS = 3;

    /** @var list<array{name: string, type: string, icon: string}> */
    private const DEFAULT_ACCOUNTS = [
        ['name' => '现金', 'type' => 'cash', 'icon' => 'cash'],
        ['name' => '银行卡', 'type' => 'bank', 'icon' => 'bank'],
        ['name' => '支付宝', 'type' => 'alipay', 'icon' => 'alipay'],
    ];

    /** @var list<array{name: string, direction: string, icon: string, sortorder: int}> */
    private const DEFAULT_CATEGORIES = [
        ['name' => '餐饮', 'direction' => 'expense', 'icon' => 'food', 'sortorder' => 10],
        ['name' => '交通', 'direction' => 'expense', 'icon' => 'transport', 'sortorder' => 20],
        ['name' => '购物', 'direction' => 'expense', 'icon' => 'shopping', 'sortorder' => 30],
        ['name' => '居住', 'direction' => 'expense', 'icon' => 'housing', 'sortorder' => 40],
        ['name' => '娱乐', 'direction' => 'expense', 'icon' => 'entertainment', 'sortorder' => 50],
        ['name' => '医疗', 'direction' => 'expense', 'icon' => 'medical', 'sortorder' => 60],
        ['name' => '其他支出', 'direction' => 'expense', 'icon' => 'other-expense', 'sortorder' => 70],
        ['name' => '工资', 'direction' => 'income', 'icon' => 'salary', 'sortorder' => 10],
        ['name' => '奖金', 'direction' => 'income', 'icon' => 'bonus', 'sortorder' => 20],
        ['name' => '理财', 'direction' => 'income', 'icon' => 'investment', 'sortorder' => 30],
        ['name' => '兼职', 'direction' => 'income', 'icon' => 'parttime', 'sortorder' => 40],
        ['name' => '其他收入', 'direction' => 'income', 'icon' => 'other-income', 'sortorder' => 50],
    ];

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param (Closure(): int)|null $clock 仅用于测试时注入确定性时钟，默认使用服务端当前 Unix 秒
     */
    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    /**
     * 获取或首次初始化当前用户的个人账本（初始版本为 0，含默认账户与默认分类）。
     */
    public function ensureLedger(string $ownerUuid, ?string $name = null): object
    {
        $existing = DB::selectOne(
            'SELECT id, owneruuid, name, currency, version, deletedtime FROM ledgers WHERE owneruuid = ?',
            [$ownerUuid]
        );

        if ($existing !== null) {
            if ($existing->deletedtime !== null) {
                throw new LedgerHttpException(404, '账本不可用');
            }

            return $existing;
        }

        $now = $this->now();
        $ledgerName = $name !== null && trim($name) !== ''
            ? trim($name)
            : (string) config('ledger.default_name', self::DEFAULT_LEDGER_NAME);
        $currency = (string) config('ledger.default_currency', self::DEFAULT_CURRENCY);

        try {
            $ledgerId = DB::transaction(function () use ($ownerUuid, $ledgerName, $currency, $now): int {
                $recheck = DB::selectOne(
                    'SELECT id, deletedtime FROM ledgers WHERE owneruuid = ?',
                    [$ownerUuid]
                );
                if ($recheck !== null) {
                    if ($recheck->deletedtime !== null) {
                        throw new LedgerHttpException(404, '账本不可用');
                    }

                    return (int) $recheck->id;
                }

                $id = (int) DB::table('ledgers')->insertGetId([
                    'owneruuid' => $ownerUuid,
                    'name' => $ledgerName,
                    'currency' => $currency,
                    'version' => 0,
                    'creatoruuid' => $ownerUuid,
                    'createtime' => $now,
                    'modifieruuid' => $ownerUuid,
                    'modifytime' => $now,
                    'deletedtime' => null,
                ]);

                foreach (self::DEFAULT_ACCOUNTS as $account) {
                    DB::table('accounts')->insert([
                        'ledgerid' => $id,
                        'name' => $account['name'],
                        'accounttype' => $account['type'],
                        'initialamount' => '0.00',
                        'currency' => $currency,
                        'icon' => $account['icon'],
                        'enabled' => 1,
                        'creatoruuid' => $ownerUuid,
                        'createtime' => $now,
                        'modifieruuid' => $ownerUuid,
                        'modifytime' => $now,
                    ]);
                }

                foreach (self::DEFAULT_CATEGORIES as $category) {
                    DB::table('categories')->insert([
                        'ledgerid' => $id,
                        'name' => $category['name'],
                        'direction' => $category['direction'],
                        'icon' => $category['icon'],
                        'sortorder' => $category['sortorder'],
                        'enabled' => 1,
                        'creatoruuid' => $ownerUuid,
                        'createtime' => $now,
                        'modifieruuid' => $ownerUuid,
                        'modifytime' => $now,
                    ]);
                }

                DB::table('auditlogs')->insert([
                    'ledgerid' => $id,
                    'objecttype' => 'ledger',
                    'objectid' => $id,
                    'operation' => 'init',
                    'requestid' => null,
                    'beforejson' => null,
                    'afterjson' => null,
                    'creatoruuid' => $ownerUuid,
                    'createtime' => $now,
                ]);

                return $id;
            });
        } catch (QueryException $e) {
            // 并发首次初始化命中 owneruuid 唯一约束时，回查已创建账本
            $concurrent = DB::selectOne(
                'SELECT id, owneruuid, name, currency, version, deletedtime FROM ledgers WHERE owneruuid = ?',
                [$ownerUuid]
            );
            if ($concurrent === null) {
                throw $e;
            }
            if ($concurrent->deletedtime !== null) {
                throw new LedgerHttpException(404, '账本不可用');
            }

            return $concurrent;
        }

        $created = DB::selectOne(
            'SELECT id, owneruuid, name, currency, version, deletedtime FROM ledgers WHERE id = ?',
            [$ledgerId]
        );
        if ($created === null || $created->deletedtime !== null) {
            throw new LedgerHttpException(404, '账本不可用');
        }

        return $created;
    }

    /**
     * 读取账本快照；当 afterVersion 与数据库版本一致时仅返回 {"version": n}。
     *
     * @return array<string, mixed>
     */
    public function getSnapshot(string $ownerUuid, ?int $afterVersion = null): array
    {
        $ledger = $this->ensureLedger($ownerUuid);

        if ($afterVersion !== null && (int) $ledger->version === $afterVersion) {
            return ['version' => (int) $ledger->version];
        }

        return $this->readConsistentSnapshot((int) $ledger->id);
    }

    /**
     * 快照一致性读取（文档 4.3 节）：
     * 先读账本及版本 -> 再读明细、分类与账户 -> 最后核对版本；版本变化最多重试 3 次，持续冲突返回 503。
     *
     * @return array<string, mixed>
     */
    public function readConsistentSnapshot(int $ledgerId): array
    {
        $maxAttempts = max(1, (int) config('ledger.snapshot_max_attempts', self::SNAPSHOT_MAX_ATTEMPTS));

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $ledgerBefore = DB::selectOne(
                'SELECT id, name, currency, version, deletedtime FROM ledgers WHERE id = ?',
                [$ledgerId]
            );

            if ($ledgerBefore === null || $ledgerBefore->deletedtime !== null) {
                throw new LedgerHttpException(404, '账本不可用');
            }

            $versionBefore = (int) $ledgerBefore->version;

            $transactions = DB::select(
                'SELECT id, direction, amount, accountid, categoryid, occurredtime, recordedtime, createtime, modifytime, deletedtime, version, note, taglist
                 FROM transactions
                 WHERE ledgerid = ?
                 ORDER BY occurredtime DESC, createtime DESC, id DESC',
                [$ledgerId]
            );

            $accounts = DB::select(
                'SELECT id, name, accounttype, initialamount, enabled, icon
                 FROM accounts
                 WHERE ledgerid = ?
                 ORDER BY id ASC',
                [$ledgerId]
            );

            $categories = DB::select(
                'SELECT id, name, direction, enabled, icon
                 FROM categories
                 WHERE ledgerid = ?
                 ORDER BY sortorder ASC, id ASC',
                [$ledgerId]
            );

            $ledgerAfter = DB::selectOne(
                'SELECT version, deletedtime FROM ledgers WHERE id = ?',
                [$ledgerId]
            );

            if ($ledgerAfter === null || $ledgerAfter->deletedtime !== null) {
                throw new LedgerHttpException(404, '账本不可用');
            }

            if ((int) $ledgerAfter->version === $versionBefore) {
                return [
                    'version' => $versionBefore,
                    'name' => (string) $ledgerBefore->name,
                    'timezone' => (string) config('ledger.timezone', self::TIMEZONE),
                    'transactions' => array_map([self::class, 'formatTransaction'], $transactions),
                    'accounts' => array_map([self::class, 'formatAccount'], $accounts),
                    'categories' => array_map([self::class, 'formatCategory'], $categories),
                ];
            }
        }

        throw new LedgerHttpException(503, '快照读取期间账本连续发生变更，请稍后重新读取');
    }

    /**
     * 新增账目（含幂等键校验与摘要比对）。
     *
     * @param array{
     *   direction: string,
     *   amount: string,
     *   accountId: int,
     *   categoryId: int,
     *   occurredTime: int,
     *   note: string,
     *   tags: list<string>
     * } $payload
     * @return array<string, mixed>
     */
    public function createTransaction(
        string $ownerUuid,
        string $idempotencyKey,
        array $payload,
        ?string $requestId = null,
    ): array {
        $ledger = $this->ensureLedger($ownerUuid);
        $ledgerId = (int) $ledger->id;
        $requestHash = self::computeTransactionRequestHash($payload);
        $now = $this->now();

        $objectId = DB::transaction(function () use (
            $ledgerId,
            $ownerUuid,
            $idempotencyKey,
            $requestHash,
            $payload,
            $now,
            $requestId
        ): int {
            $lockedLedger = $this->acquireLedgerWriteLock($ledgerId);

            // 步骤 2：检查幂等键（同键同字段返回原对象且不升版本；同键异字段返回 409）
            $existing = DB::selectOne(
                'SELECT id, requesthash FROM transactions WHERE ledgerid = ? AND idempotencykey = ?',
                [$ledgerId, $idempotencyKey]
            );

            if ($existing !== null) {
                if ((string) ($existing->requesthash ?? '') === $requestHash) {
                    return (int) $existing->id;
                }

                throw new LedgerHttpException(409, '幂等键已被用于不同的创建请求，请刷新快照后重试');
            }

            // 步骤 3：核对账户与分类归属、方向及启用状态
            $this->assertValidAccountAndCategory(
                ledgerId: $ledgerId,
                accountId: $payload['accountId'],
                categoryId: $payload['categoryId'],
                direction: $payload['direction'],
                existingAccountId: null,
                existingCategoryId: null,
            );

            $txId = (int) DB::table('transactions')->insertGetId([
                'ledgerid' => $ledgerId,
                'accountid' => $payload['accountId'],
                'categoryid' => $payload['categoryId'],
                'direction' => $payload['direction'],
                'amount' => $payload['amount'],
                'currency' => (string) $lockedLedger->currency,
                'occurredtime' => $payload['occurredTime'],
                'recordedtime' => $now,
                'note' => $payload['note'],
                'taglist' => json_encode($payload['tags'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'version' => 1,
                'idempotencykey' => $idempotencyKey,
                'requesthash' => $requestHash,
                'creatoruuid' => $ownerUuid,
                'createtime' => $now,
                'modifieruuid' => $ownerUuid,
                'modifytime' => $now,
                'deletedtime' => null,
            ]);

            // 步骤 4：递增账本版本，写入 auditlogs 与 changes
            $this->recordLedgerMutation(
                ledgerId: $ledgerId,
                currentLedgerVersion: (int) $lockedLedger->version,
                objectType: 'transaction',
                objectId: $txId,
                operation: 'create',
                actorUuid: $ownerUuid,
                now: $now,
                requestId: $requestId,
            );

            return $txId;
        });

        // 步骤 5：事务提交后读取一致快照并附带 objectId
        $snapshot = $this->readConsistentSnapshot($ledgerId);
        $snapshot['objectId'] = (string) $objectId;

        return $snapshot;
    }

    /**
     * 编辑账目（保留首次录入时间 recordedtime 与创建时间 createtime，校验乐观锁 version）。
     *
     * @param array{
     *   direction: string,
     *   amount: string,
     *   accountId: int,
     *   categoryId: int,
     *   occurredTime: int,
     *   note: string,
     *   tags: list<string>
     * } $payload
     * @return array<string, mixed>
     */
    public function updateTransaction(
        string $ownerUuid,
        int $transactionId,
        int $expectedVersion,
        array $payload,
        ?string $requestId = null,
    ): array {
        $ledger = $this->ensureLedger($ownerUuid);
        $ledgerId = (int) $ledger->id;
        $now = $this->now();

        DB::transaction(function () use (
            $ledgerId,
            $ownerUuid,
            $transactionId,
            $expectedVersion,
            $payload,
            $now,
            $requestId
        ): void {
            $lockedLedger = $this->acquireLedgerWriteLock($ledgerId);

            $tx = DB::selectOne(
                'SELECT id, accountid, categoryid, version, deletedtime FROM transactions WHERE id = ? AND ledgerid = ?',
                [$transactionId, $ledgerId]
            );

            if ($tx === null) {
                throw new LedgerHttpException(404, '当前账本内找不到该账目');
            }

            if ($tx->deletedtime !== null) {
                throw new LedgerHttpException(409, '账目已经删除，请刷新快照后重试');
            }

            if ((int) $tx->version !== $expectedVersion) {
                throw new LedgerHttpException(409, '账目版本已变化，请刷新快照后重试');
            }

            // 停用的分类或账户可继续用于原先关联它的账目
            $this->assertValidAccountAndCategory(
                ledgerId: $ledgerId,
                accountId: $payload['accountId'],
                categoryId: $payload['categoryId'],
                direction: $payload['direction'],
                existingAccountId: (int) $tx->accountid,
                existingCategoryId: (int) $tx->categoryid,
            );

            $updated = DB::update(
                'UPDATE transactions
                 SET direction = ?,
                     amount = ?,
                     accountid = ?,
                     categoryid = ?,
                     occurredtime = ?,
                     note = ?,
                     taglist = ?,
                     version = version + 1,
                     modifieruuid = ?,
                     modifytime = ?
                 WHERE id = ? AND ledgerid = ? AND version = ? AND deletedtime IS NULL',
                [
                    $payload['direction'],
                    $payload['amount'],
                    $payload['accountId'],
                    $payload['categoryId'],
                    $payload['occurredTime'],
                    $payload['note'],
                    json_encode($payload['tags'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    $ownerUuid,
                    $now,
                    $transactionId,
                    $ledgerId,
                    $expectedVersion,
                ]
            );

            if ($updated !== 1) {
                throw new LedgerHttpException(409, '账目版本已变化，请刷新快照后重试');
            }

            $this->recordLedgerMutation(
                ledgerId: $ledgerId,
                currentLedgerVersion: (int) $lockedLedger->version,
                objectType: 'transaction',
                objectId: $transactionId,
                operation: 'update',
                actorUuid: $ownerUuid,
                now: $now,
                requestId: $requestId,
            );
        });

        $snapshot = $this->readConsistentSnapshot($ledgerId);
        $snapshot['objectId'] = (string) $transactionId;

        return $snapshot;
    }

    /**
     * 软删除账目（设置 deletedtime，账目版本递增）。
     *
     * @return array<string, mixed>
     */
    public function deleteTransaction(
        string $ownerUuid,
        int $transactionId,
        int $expectedVersion,
        ?string $requestId = null,
    ): array {
        $ledger = $this->ensureLedger($ownerUuid);
        $ledgerId = (int) $ledger->id;
        $now = $this->now();

        DB::transaction(function () use (
            $ledgerId,
            $ownerUuid,
            $transactionId,
            $expectedVersion,
            $now,
            $requestId
        ): void {
            $lockedLedger = $this->acquireLedgerWriteLock($ledgerId);

            $tx = DB::selectOne(
                'SELECT id, version, deletedtime FROM transactions WHERE id = ? AND ledgerid = ?',
                [$transactionId, $ledgerId]
            );

            if ($tx === null) {
                throw new LedgerHttpException(404, '当前账本内找不到该账目');
            }

            if ($tx->deletedtime !== null) {
                throw new LedgerHttpException(409, '账目已经删除，请刷新快照后重试');
            }

            if ((int) $tx->version !== $expectedVersion) {
                throw new LedgerHttpException(409, '账目版本已变化，请刷新快照后重试');
            }

            $updated = DB::update(
                'UPDATE transactions
                 SET deletedtime = ?,
                     version = version + 1,
                     modifieruuid = ?,
                     modifytime = ?
                 WHERE id = ? AND ledgerid = ? AND version = ? AND deletedtime IS NULL',
                [$now, $ownerUuid, $now, $transactionId, $ledgerId, $expectedVersion]
            );

            if ($updated !== 1) {
                throw new LedgerHttpException(409, '账目版本已变化，请刷新快照后重试');
            }

            $this->recordLedgerMutation(
                ledgerId: $ledgerId,
                currentLedgerVersion: (int) $lockedLedger->version,
                objectType: 'transaction',
                objectId: $transactionId,
                operation: 'delete',
                actorUuid: $ownerUuid,
                now: $now,
                requestId: $requestId,
            );
        });

        $snapshot = $this->readConsistentSnapshot($ledgerId);
        $snapshot['objectId'] = (string) $transactionId;

        return $snapshot;
    }

    /**
     * 恢复软删除账目（自删除时刻起 30 天内有效，超期返回 422）。
     *
     * @return array<string, mixed>
     */
    public function restoreTransaction(
        string $ownerUuid,
        int $transactionId,
        int $expectedVersion,
        ?string $requestId = null,
    ): array {
        $ledger = $this->ensureLedger($ownerUuid);
        $ledgerId = (int) $ledger->id;
        $now = $this->now();
        $windowSeconds = ((int) config('ledger.restore_window_days', 30)) * 86400;

        DB::transaction(function () use (
            $ledgerId,
            $ownerUuid,
            $transactionId,
            $expectedVersion,
            $now,
            $windowSeconds,
            $requestId
        ): void {
            $lockedLedger = $this->acquireLedgerWriteLock($ledgerId);

            $tx = DB::selectOne(
                'SELECT id, version, deletedtime FROM transactions WHERE id = ? AND ledgerid = ?',
                [$transactionId, $ledgerId]
            );

            if ($tx === null) {
                throw new LedgerHttpException(404, '当前账本内找不到该账目');
            }

            if ($tx->deletedtime === null) {
                throw new LedgerHttpException(409, '账目未处于已删除状态，请刷新快照后重试');
            }

            if ((int) $tx->version !== $expectedVersion) {
                throw new LedgerHttpException(409, '账目版本已变化，请刷新快照后重试');
            }

            $deletedAt = (int) $tx->deletedtime;
            if (($now - $deletedAt) > $windowSeconds) {
                throw new LedgerHttpException(422, '已超过 30 天恢复时限，无法恢复该账目', [
                    'id' => ['已超过 30 天恢复时限，无法恢复该账目'],
                ]);
            }

            $updated = DB::update(
                'UPDATE transactions
                 SET deletedtime = NULL,
                     version = version + 1,
                     modifieruuid = ?,
                     modifytime = ?
                 WHERE id = ? AND ledgerid = ? AND version = ? AND deletedtime IS NOT NULL',
                [$ownerUuid, $now, $transactionId, $ledgerId, $expectedVersion]
            );

            if ($updated !== 1) {
                throw new LedgerHttpException(409, '账目版本已变化，请刷新快照后重试');
            }

            $this->recordLedgerMutation(
                ledgerId: $ledgerId,
                currentLedgerVersion: (int) $lockedLedger->version,
                objectType: 'transaction',
                objectId: $transactionId,
                operation: 'restore',
                actorUuid: $ownerUuid,
                now: $now,
                requestId: $requestId,
            );
        });

        $snapshot = $this->readConsistentSnapshot($ledgerId);
        $snapshot['objectId'] = (string) $transactionId;

        return $snapshot;
    }

    /**
     * 新增账户。
     *
     * @param array{name: string, type: string, initialBalance: string, enabled: bool, icon: string} $payload
     * @return array<string, mixed>
     */
    public function createAccount(string $ownerUuid, array $payload, ?string $requestId = null): array
    {
        $ledger = $this->ensureLedger($ownerUuid);
        $ledgerId = (int) $ledger->id;
        $now = $this->now();

        $accountId = DB::transaction(function () use ($ledgerId, $ownerUuid, $payload, $now, $requestId): int {
            $lockedLedger = $this->acquireLedgerWriteLock($ledgerId);

            $id = (int) DB::table('accounts')->insertGetId([
                'ledgerid' => $ledgerId,
                'name' => $payload['name'],
                'accounttype' => $payload['type'],
                'initialamount' => $payload['initialBalance'],
                'currency' => (string) $lockedLedger->currency,
                'icon' => $payload['icon'],
                'enabled' => $payload['enabled'] ? 1 : 0,
                'creatoruuid' => $ownerUuid,
                'createtime' => $now,
                'modifieruuid' => $ownerUuid,
                'modifytime' => $now,
            ]);

            $this->recordLedgerMutation(
                ledgerId: $ledgerId,
                currentLedgerVersion: (int) $lockedLedger->version,
                objectType: 'account',
                objectId: $id,
                operation: 'create',
                actorUuid: $ownerUuid,
                now: $now,
                requestId: $requestId,
            );

            return $id;
        });

        $snapshot = $this->readConsistentSnapshot($ledgerId);
        $snapshot['objectId'] = (string) $accountId;

        return $snapshot;
    }

    /**
     * 更新账户。
     *
     * @param array{name: string, type: string, initialBalance: string, enabled: bool, icon: ?string} $payload
     * @return array<string, mixed>
     */
    public function updateAccount(string $ownerUuid, int $accountId, array $payload, ?string $requestId = null): array
    {
        $ledger = $this->ensureLedger($ownerUuid);
        $ledgerId = (int) $ledger->id;
        $now = $this->now();

        DB::transaction(function () use ($ledgerId, $ownerUuid, $accountId, $payload, $now, $requestId): void {
            $lockedLedger = $this->acquireLedgerWriteLock($ledgerId);

            $account = DB::selectOne(
                'SELECT id, icon FROM accounts WHERE id = ? AND ledgerid = ?',
                [$accountId, $ledgerId]
            );
            if ($account === null) {
                throw new LedgerHttpException(404, '当前账本内找不到该账户');
            }

            $icon = $payload['icon'] ?? (string) $account->icon;

            DB::update(
                'UPDATE accounts
                 SET name = ?,
                     accounttype = ?,
                     initialamount = ?,
                     enabled = ?,
                     icon = ?,
                     modifieruuid = ?,
                     modifytime = ?
                 WHERE id = ? AND ledgerid = ?',
                [
                    $payload['name'],
                    $payload['type'],
                    $payload['initialBalance'],
                    $payload['enabled'] ? 1 : 0,
                    $icon,
                    $ownerUuid,
                    $now,
                    $accountId,
                    $ledgerId,
                ]
            );

            $this->recordLedgerMutation(
                ledgerId: $ledgerId,
                currentLedgerVersion: (int) $lockedLedger->version,
                objectType: 'account',
                objectId: $accountId,
                operation: 'update',
                actorUuid: $ownerUuid,
                now: $now,
                requestId: $requestId,
            );
        });

        $snapshot = $this->readConsistentSnapshot($ledgerId);
        $snapshot['objectId'] = (string) $accountId;

        return $snapshot;
    }

    /**
     * 新增分类。
     *
     * @param array{name: string, direction: string, enabled: bool, icon: string, sortOrder: ?int} $payload
     * @return array<string, mixed>
     */
    public function createCategory(string $ownerUuid, array $payload, ?string $requestId = null): array
    {
        $ledger = $this->ensureLedger($ownerUuid);
        $ledgerId = (int) $ledger->id;
        $now = $this->now();

        $categoryId = DB::transaction(function () use ($ledgerId, $ownerUuid, $payload, $now, $requestId): int {
            $lockedLedger = $this->acquireLedgerWriteLock($ledgerId);

            $sortOrder = $payload['sortOrder'];
            if ($sortOrder === null) {
                $maxRow = DB::selectOne(
                    'SELECT COALESCE(MAX(sortorder), 0) AS max_sort FROM categories WHERE ledgerid = ? AND direction = ?',
                    [$ledgerId, $payload['direction']]
                );
                $sortOrder = ((int) ($maxRow->max_sort ?? 0)) + 10;
            }

            $id = (int) DB::table('categories')->insertGetId([
                'ledgerid' => $ledgerId,
                'name' => $payload['name'],
                'direction' => $payload['direction'],
                'icon' => $payload['icon'],
                'sortorder' => $sortOrder,
                'enabled' => $payload['enabled'] ? 1 : 0,
                'creatoruuid' => $ownerUuid,
                'createtime' => $now,
                'modifieruuid' => $ownerUuid,
                'modifytime' => $now,
            ]);

            $this->recordLedgerMutation(
                ledgerId: $ledgerId,
                currentLedgerVersion: (int) $lockedLedger->version,
                objectType: 'category',
                objectId: $id,
                operation: 'create',
                actorUuid: $ownerUuid,
                now: $now,
                requestId: $requestId,
            );

            return $id;
        });

        $snapshot = $this->readConsistentSnapshot($ledgerId);
        $snapshot['objectId'] = (string) $categoryId;

        return $snapshot;
    }

    /**
     * 更新分类（分类创建后方向固定，必须传入原收支方向）。
     *
     * @param array{name: string, direction: string, enabled: bool, icon: ?string, sortOrder: ?int} $payload
     * @return array<string, mixed>
     */
    public function updateCategory(string $ownerUuid, int $categoryId, array $payload, ?string $requestId = null): array
    {
        $ledger = $this->ensureLedger($ownerUuid);
        $ledgerId = (int) $ledger->id;
        $now = $this->now();

        DB::transaction(function () use ($ledgerId, $ownerUuid, $categoryId, $payload, $now, $requestId): void {
            $lockedLedger = $this->acquireLedgerWriteLock($ledgerId);

            $category = DB::selectOne(
                'SELECT id, direction, icon, sortorder FROM categories WHERE id = ? AND ledgerid = ?',
                [$categoryId, $ledgerId]
            );
            if ($category === null) {
                throw new LedgerHttpException(404, '当前账本内找不到该分类');
            }

            if ((string) $category->direction !== $payload['direction']) {
                throw new LedgerHttpException(422, '分类创建后方向不可变更，请传入原收支方向', [
                    'direction' => ['分类创建后方向不可变更，必须与原收支方向一致'],
                ]);
            }

            $icon = $payload['icon'] ?? (string) $category->icon;
            $sortOrder = $payload['sortOrder'] ?? (int) $category->sortorder;

            DB::update(
                'UPDATE categories
                 SET name = ?,
                     enabled = ?,
                     icon = ?,
                     sortorder = ?,
                     modifieruuid = ?,
                     modifytime = ?
                 WHERE id = ? AND ledgerid = ?',
                [
                    $payload['name'],
                    $payload['enabled'] ? 1 : 0,
                    $icon,
                    $sortOrder,
                    $ownerUuid,
                    $now,
                    $categoryId,
                    $ledgerId,
                ]
            );

            $this->recordLedgerMutation(
                ledgerId: $ledgerId,
                currentLedgerVersion: (int) $lockedLedger->version,
                objectType: 'category',
                objectId: $categoryId,
                operation: 'update',
                actorUuid: $ownerUuid,
                now: $now,
                requestId: $requestId,
            );
        });

        $snapshot = $this->readConsistentSnapshot($ledgerId);
        $snapshot['objectId'] = (string) $categoryId;

        return $snapshot;
    }

    /**
     * 服务端范围查询方案（文档 5.2 节，供实验室版服务端分页使用）。
     *
     * @param array{occurredTime: int, createdTime: int, id: int}|null $cursor
     * @return list<array<string, mixed>>
     */
    public function queryTransactionsInRange(
        int $ledgerId,
        int $startEpoch,
        int $endEpoch,
        ?array $cursor = null,
        int $limit = 100,
    ): array {
        $sql = 'SELECT id, direction, amount, accountid, categoryid, occurredtime, recordedtime, createtime, modifytime, deletedtime, version, note, taglist
                FROM transactions
                WHERE ledgerid = ?
                  AND deletedtime IS NULL
                  AND occurredtime >= ?
                  AND occurredtime < ?';
        $bindings = [$ledgerId, $startEpoch, $endEpoch];

        if ($cursor !== null) {
            $sql .= ' AND (
                occurredtime > ?
                OR (occurredtime = ? AND createtime > ?)
                OR (occurredtime = ? AND createtime = ? AND id > ?)
            )';
            $bindings[] = $cursor['occurredTime'];
            $bindings[] = $cursor['occurredTime'];
            $bindings[] = $cursor['createdTime'];
            $bindings[] = $cursor['occurredTime'];
            $bindings[] = $cursor['createdTime'];
            $bindings[] = $cursor['id'];
        }

        $sql .= ' ORDER BY occurredtime ASC, createtime ASC, id ASC LIMIT ?';
        $bindings[] = max(1, min(1000, $limit));

        $rows = DB::select($sql, $bindings);

        return array_map([self::class, 'formatTransaction'], $rows);
    }

    /**
     * 按北京时间（Asia/Shanghai）计算日/周/月半开区间 [start_epoch, end_epoch)（文档第 5 节）。
     *
     * @return array{start: int, end: int}
     */
    public static function beijingRangeBounds(string $period, string $referenceDateYmd): array
    {
        $tz = new DateTimeZone(self::TIMEZONE);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $referenceDateYmd, $tz);
        if ($dt === false || $dt->format('Y-m-d') !== $referenceDateYmd) {
            throw new LedgerHttpException(422, '日期格式无效，应为 YYYY-MM-DD');
        }

        return match ($period) {
            'day' => [
                'start' => $dt->getTimestamp(),
                'end' => $dt->modify('+1 day')->getTimestamp(),
            ],
            'week' => (static function () use ($dt): array {
                $dayOfWeek = (int) $dt->format('N'); // 1=周一 .. 7=周日
                $monday = $dt->modify('-' . ($dayOfWeek - 1) . ' days');

                return [
                    'start' => $monday->getTimestamp(),
                    'end' => $monday->modify('+7 days')->getTimestamp(),
                ];
            })(),
            'month' => (static function () use ($dt): array {
                $firstDay = $dt->setDate((int) $dt->format('Y'), (int) $dt->format('m'), 1);

                return [
                    'start' => $firstDay->getTimestamp(),
                    'end' => $firstDay->modify('+1 month')->getTimestamp(),
                ];
            })(),
            default => throw new LedgerHttpException(422, '周期类型仅支持 day、week、month'),
        };
    }

    /**
     * 规范化十进制金额文本（整数最多 8 位，小数最多 2 位），非法值返回 null。
     */
    public static function normalizeDecimal(string $value, bool $allowNegative = false): ?string
    {
        $pattern = $allowNegative
            ? '/^(-)?(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,2}))?$/'
            : '/^()(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,2}))?$/';

        if (preg_match($pattern, $value, $matches) !== 1) {
            return null;
        }

        $sign = $matches[1];
        $intPart = $matches[2];
        $fracPart = str_pad($matches[3] ?? '', 2, '0', STR_PAD_RIGHT);

        if ($intPart === '0' && $fracPart === '00') {
            if (!$allowNegative) {
                return null;
            }

            return '0.00';
        }

        return $sign . $intPart . '.' . $fracPart;
    }

    /**
     * 十进制金额文本转整数分（精确字符串运算，避免浮点精度误差）。
     */
    public static function decimalToCents(string $decimal): int
    {
        $trimmed = trim($decimal);
        $negative = str_starts_with($trimmed, '-');
        if ($negative) {
            $trimmed = substr($trimmed, 1);
        }

        $parts = explode('.', $trimmed, 2);
        $intPart = (int) $parts[0];
        $fracPart = (int) str_pad(substr($parts[1] ?? '', 0, 2), 2, '0', STR_PAD_RIGHT);
        $cents = $intPart * 100 + $fracPart;

        return $negative ? -$cents : $cents;
    }

    /**
     * 整数分转规范十进制金额文本。
     */
    public static function centsToDecimal(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);
        $yuan = intdiv($abs, 100);
        $fen = $abs % 100;

        return sprintf('%s%d.%02d', $sign, $yuan, $fen);
    }

    /**
     * 解析精确到秒且带时区偏移或 Z 的 ISO 8601 时间字符串为 Unix 秒。
     */
    public static function parseIso8601ToEpoch(string $iso): ?int
    {
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(Z|([+-])(\d{2}):(\d{2}))$/';
        if (preg_match($pattern, $iso, $m) !== 1) {
            return null;
        }

        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        $hour = (int) $m[4];
        $minute = (int) $m[5];
        $second = (int) $m[6];

        if (!checkdate($month, $day, $year)) {
            return null;
        }
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        if ($m[7] !== 'Z') {
            $tzHour = (int) $m[9];
            $tzMin = (int) $m[10];
            if ($tzHour > 23 || $tzMin > 59) {
                return null;
            }
        }

        try {
            $dt = new DateTimeImmutable($iso);
        } catch (\Exception) {
            return null;
        }

        return $dt->getTimestamp();
    }

    public static function epochToUtcIso(?int $epoch): ?string
    {
        if ($epoch === null) {
            return null;
        }

        return gmdate('Y-m-d\TH:i:s\Z', $epoch);
    }

    /**
     * 计算新增请求校验后规范字段的 SHA-256 摘要，用于幂等冲突判定。
     *
     * @param array{
     *   direction: string,
     *   amount: string,
     *   accountId: int,
     *   categoryId: int,
     *   occurredTime: int,
     *   note: string,
     *   tags: list<string>
     * } $normalized
     */
    public static function computeTransactionRequestHash(array $normalized): string
    {
        $canonical = [
            'direction' => $normalized['direction'],
            'amount' => $normalized['amount'],
            'accountId' => $normalized['accountId'],
            'categoryId' => $normalized['categoryId'],
            'occurredTime' => $normalized['occurredTime'],
            'note' => $normalized['note'],
            'tags' => array_values($normalized['tags']),
        ];

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * 在事务内对账本行执行版本原值更新以建立写入互斥边界（文档 4.1 节步骤 2）。
     */
    private function acquireLedgerWriteLock(int $ledgerId): object
    {
        $affected = DB::update(
            'UPDATE ledgers SET version = version WHERE id = ? AND deletedtime IS NULL',
            [$ledgerId]
        );

        if ($affected !== 1) {
            throw new LedgerHttpException(404, '账本不可用');
        }

        $ledger = DB::selectOne(
            'SELECT id, owneruuid, name, currency, version, deletedtime FROM ledgers WHERE id = ?',
            [$ledgerId]
        );

        if ($ledger === null || $ledger->deletedtime !== null) {
            throw new LedgerHttpException(404, '账本不可用');
        }

        return $ledger;
    }

    private function assertValidAccountAndCategory(
        int $ledgerId,
        int $accountId,
        int $categoryId,
        string $direction,
        ?int $existingAccountId,
        ?int $existingCategoryId,
    ): void {
        $errors = [];

        $account = DB::selectOne(
            'SELECT id, enabled FROM accounts WHERE id = ? AND ledgerid = ?',
            [$accountId, $ledgerId]
        );

        if ($account === null) {
            $errors['accountId'] = ['所选账户不存在或不属于当前账本'];
        } elseif ((int) $account->enabled !== 1 && $existingAccountId !== $accountId) {
            $errors['accountId'] = ['所选账户已停用，仅可用于原先关联该账户的账目'];
        }

        $category = DB::selectOne(
            'SELECT id, direction, enabled FROM categories WHERE id = ? AND ledgerid = ?',
            [$categoryId, $ledgerId]
        );

        if ($category === null) {
            $errors['categoryId'] = ['所选分类不存在或不属于当前账本'];
        } else {
            if ((string) $category->direction !== $direction) {
                $errors['categoryId'] = ['所选分类的收支方向与账目方向不匹配'];
            } elseif ((int) $category->enabled !== 1 && $existingCategoryId !== $categoryId) {
                $errors['categoryId'] = ['所选分类已停用，仅可用于原先关联该分类的账目'];
            }
        }

        if ($errors !== []) {
            throw new LedgerHttpException(422, '账户或分类校验失败', $errors);
        }
    }

    private function recordLedgerMutation(
        int $ledgerId,
        int $currentLedgerVersion,
        string $objectType,
        int $objectId,
        string $operation,
        string $actorUuid,
        int $now,
        ?string $requestId = null,
    ): int {
        $nextVersion = $currentLedgerVersion + 1;

        $updated = DB::update(
            'UPDATE ledgers
             SET version = ?, modifieruuid = ?, modifytime = ?
             WHERE id = ? AND version = ? AND deletedtime IS NULL',
            [$nextVersion, $actorUuid, $now, $ledgerId, $currentLedgerVersion]
        );

        if ($updated !== 1) {
            throw new LedgerHttpException(409, '账本写入冲突，请稍后重试');
        }

        DB::table('auditlogs')->insert([
            'ledgerid' => $ledgerId,
            'objecttype' => $objectType,
            'objectid' => $objectId,
            'operation' => $operation,
            'requestid' => $requestId,
            'beforejson' => null,
            'afterjson' => null,
            'creatoruuid' => $actorUuid,
            'createtime' => $now,
        ]);

        DB::table('changes')->insert([
            'ledgerid' => $ledgerId,
            'version' => $nextVersion,
            'objecttype' => $objectType,
            'objectid' => $objectId,
            'operation' => $operation,
            'creatoruuid' => $actorUuid,
            'createtime' => $now,
        ]);

        return $nextVersion;
    }

    /**
     * @return array<string, mixed>
     */
    private static function formatTransaction(object $row): array
    {
        $decodedTags = json_decode((string) ($row->taglist ?? '[]'), true);
        $tags = is_array($decodedTags)
            ? array_values(array_map(static fn ($t): string => (string) $t, $decodedTags))
            : [];

        return [
            'id' => (string) $row->id,
            'direction' => (string) $row->direction,
            'amount' => self::decimalToCents((string) $row->amount),
            'accountId' => (string) $row->accountid,
            'categoryId' => (string) $row->categoryid,
            'occurredAt' => self::epochToUtcIso((int) $row->occurredtime),
            'recordedAt' => self::epochToUtcIso((int) $row->recordedtime),
            'createdAt' => self::epochToUtcIso((int) $row->createtime),
            'modifiedAt' => self::epochToUtcIso((int) $row->modifytime),
            'deletedAt' => $row->deletedtime === null ? null : self::epochToUtcIso((int) $row->deletedtime),
            'version' => (int) $row->version,
            'note' => (string) ($row->note ?? ''),
            'tags' => $tags,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function formatAccount(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'name' => (string) $row->name,
            'type' => (string) $row->accounttype,
            'initialBalance' => self::decimalToCents((string) $row->initialamount),
            'enabled' => ((int) $row->enabled) === 1,
            'icon' => (string) ($row->icon ?? ''),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function formatCategory(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'name' => (string) $row->name,
            'direction' => (string) $row->direction,
            'enabled' => ((int) $row->enabled) === 1,
            'icon' => (string) ($row->icon ?? ''),
        ];
    }
}
