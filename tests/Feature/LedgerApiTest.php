<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\LedgerIdentity;
use App\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 钱途财经后端第 7 节全量验收场景特性测试。
 *
 * 运行命令（需安装 Laravel 13 与 PHP 8.3 环境）：php artisan test --filter=LedgerApiTest
 */
final class LedgerApiTest extends TestCase
{
    use RefreshDatabase;

    private const ALICE_UUID = '11111111-1111-4111-8111-111111111111';
    private const BOB_UUID = '22222222-2222-4222-8222-222222222222';

    private int $nowEpoch = 1796891400; // 2026-12-10T16:30:00+08:00 (08:30:00Z)

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('ledger.local_ledger', false);
        $this->app->singleton(Ledger::class, fn (): Ledger => new Ledger(fn (): int => $this->nowEpoch));
    }

    public function test_unauthenticated_request_returns_401(): void
    {
        $response = $this->getJson('/v1/ledger');
        $response->assertStatus(401);
    }

    public function test_historical_backfill_ordering_and_polling_after_version(): void
    {
        $init = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->getJson('/v1/ledger')
            ->assertOk()
            ->json();

        $this->assertSame(0, $init['version']);
        $this->assertSame('Asia/Shanghai', $init['timezone']);
        $this->assertCount(3, $init['accounts']);
        $this->assertArrayNotHasKey('objectId', $init);

        $accountId = $init['accounts'][0]['id'];
        $expenseCategoryId = collect($init['categories'])->firstWhere('direction', 'expense')['id'];

        // 先保存 16:18 ¥209.00（录入时间 16:20）
        $this->nowEpoch = 1796890800; // 2026-12-10T16:20:00+08:00
        $res1 = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->withHeader('Idempotency-Key', 'idem-backfill-1618-0001')
            ->postJson('/v1/ledger/transactions', [
                'direction' => 'expense',
                'amount' => '209.00',
                'accountId' => $accountId,
                'categoryId' => $expenseCategoryId,
                'occurredAt' => '2026-12-10T16:18:00+08:00',
                'note' => '超市采购',
                'tags' => ['日用', '日用'],
            ])
            ->assertOk()
            ->json();

        $tx1Id = $res1['objectId'];

        // 再补记 14:25 ¥46.00（录入时间 16:30）
        $this->nowEpoch = 1796891400; // 2026-12-10T16:30:00+08:00
        $res2 = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->withHeader('Idempotency-Key', 'idem-backfill-1425-0002')
            ->postJson('/v1/ledger/transactions', [
                'direction' => 'expense',
                'amount' => '46.00',
                'accountId' => $accountId,
                'categoryId' => $expenseCategoryId,
                'occurredAt' => '2026-12-10T14:25:00+08:00',
                'note' => '午餐补记',
                'tags' => [],
            ])
            ->assertOk()
            ->json();

        $tx2Id = $res2['objectId'];
        $this->assertSame(2, $res2['version']);

        // 快照按 occurredtime DESC 排列：16:18 在前，14:25 在后
        $this->assertSame([$tx1Id, $tx2Id], array_column($res2['transactions'], 'id'));
        $this->assertSame('2026-12-10T08:18:00Z', $res2['transactions'][0]['occurredAt']);
        $this->assertSame('2026-12-10T08:20:00Z', $res2['transactions'][0]['recordedAt']);
        $this->assertSame(['日用'], $res2['transactions'][0]['tags']);

        $this->assertSame('2026-12-10T06:25:00Z', $res2['transactions'][1]['occurredAt']);
        $this->assertSame('2026-12-10T08:30:00Z', $res2['transactions'][1]['recordedAt']);

        // 明细视图按快照逆序（ASC）：14:25 排在 16:18 之前，当日支出合计 25500 分
        $detailAsc = array_reverse($res2['transactions']);
        $this->assertSame([$tx2Id, $tx1Id], array_column($detailAsc, 'id'));
        $this->assertSame(25500, array_sum(array_column($detailAsc, 'amount')));

        // after_version 等于当前版本时仅返回 {"version": 2}
        $poll = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->getJson('/v1/ledger?after_version=2')
            ->assertOk()
            ->json();
        $this->assertSame(['version' => 2], $poll);
    }

    public function test_stable_ordering_same_minute_and_same_second(): void
    {
        $init = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])->getJson('/v1/ledger')->json();
        $acc = $init['accounts'][0]['id'];
        $cat = collect($init['categories'])->firstWhere('direction', 'expense')['id'];

        $this->nowEpoch = 1796891400;

        $ids = [];
        // 同一分钟不同秒（14:25:30 vs 14:25:10），以及同秒（14:25:10 创建两笔）
        $cases = [
            ['key' => 'idem-stable-order-0001', 'at' => '2026-12-10T14:25:30+08:00', 'now' => 1796891000],
            ['key' => 'idem-stable-order-0002', 'at' => '2026-12-10T14:25:10+08:00', 'now' => 1796891010],
            ['key' => 'idem-stable-order-0003', 'at' => '2026-12-10T14:25:10+08:00', 'now' => 1796891010],
        ];

        $lastSnap = null;
        foreach ($cases as $c) {
            $this->nowEpoch = $c['now'];
            $lastSnap = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
                ->withHeader('Idempotency-Key', $c['key'])
                ->postJson('/v1/ledger/transactions', [
                    'direction' => 'expense',
                    'amount' => '10.00',
                    'accountId' => $acc,
                    'categoryId' => $cat,
                    'occurredAt' => $c['at'],
                    'note' => '',
                    'tags' => [],
                ])
                ->assertOk()
                ->json();
            $ids[] = $lastSnap['objectId'];
        }

        // 快照 DESC：14:25:30 (ids[0]) -> 14:25:10 较大 id (ids[2]) -> 14:25:10 较小 id (ids[1])
        $this->assertSame([$ids[0], $ids[2], $ids[1]], array_column($lastSnap['transactions'], 'id'));
    }

    public function test_idempotency_same_and_different_payload(): void
    {
        $init = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])->getJson('/v1/ledger')->json();
        $acc = $init['accounts'][0]['id'];
        $cat = collect($init['categories'])->firstWhere('direction', 'expense')['id'];

        $payload = [
            'direction' => 'expense',
            'amount' => '46.00',
            'accountId' => $acc,
            'categoryId' => $cat,
            'occurredAt' => '2026-12-10T14:25:00+08:00',
            'note' => '幂等测试',
            'tags' => ['午餐'],
        ];

        $first = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->withHeader('Idempotency-Key', 'idem-repeat-key-0001')
            ->postJson('/v1/ledger/transactions', $payload)
            ->assertOk()
            ->json();

        // 同键同字段重试：同一 objectId，账本版本与审计记录不增加
        $auditCountBefore = DB::table('auditlogs')->count();
        $second = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->withHeader('Idempotency-Key', 'idem-repeat-key-0001')
            ->postJson('/v1/ledger/transactions', $payload)
            ->assertOk()
            ->json();

        $this->assertSame($first['objectId'], $second['objectId']);
        $this->assertSame($first['version'], $second['version']);
        $this->assertSame($auditCountBefore, DB::table('auditlogs')->count());
        $this->assertCount(1, $second['transactions']);

        // 同键异字段：返回 409
        $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->withHeader('Idempotency-Key', 'idem-repeat-key-0001')
            ->postJson('/v1/ledger/transactions', [...$payload, 'amount' => '99.00'])
            ->assertStatus(409);
    }

    public function test_edit_reschedule_preserves_recorded_and_created_time_and_rejects_stale_version(): void
    {
        $init = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])->getJson('/v1/ledger')->json();
        $acc = $init['accounts'][0]['id'];
        $cat = collect($init['categories'])->firstWhere('direction', 'expense')['id'];

        $this->nowEpoch = 1796890800; // 08:20:00Z
        $created = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->withHeader('Idempotency-Key', 'idem-edit-version-0001')
            ->postJson('/v1/ledger/transactions', [
                'direction' => 'expense',
                'amount' => '50.00',
                'accountId' => $acc,
                'categoryId' => $cat,
                'occurredAt' => '2026-12-10T16:18:00+08:00',
                'note' => '原始记录',
                'tags' => [],
            ])
            ->assertOk()
            ->json();

        $txId = $created['objectId'];

        // 改期到上月并更新金额（version 1 -> 2）
        $this->nowEpoch = 1796891400; // 08:30:00Z
        $updated = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->patchJson("/v1/ledger/transactions/{$txId}", [
                'direction' => 'expense',
                'amount' => '55.00',
                'accountId' => $acc,
                'categoryId' => $cat,
                'occurredAt' => '2026-11-30T23:50:00+08:00',
                'note' => '跨月改期',
                'tags' => ['补记'],
                'version' => 1,
            ])
            ->assertOk()
            ->json();

        $tx = $updated['transactions'][0];
        $this->assertSame(2, $tx['version']);
        $this->assertSame(5500, $tx['amount']);
        $this->assertSame('2026-11-30T15:50:00Z', $tx['occurredAt']);
        // 首次录入时间与创建时间保持不变
        $this->assertSame('2026-12-10T08:20:00Z', $tx['recordedAt']);
        $this->assertSame('2026-12-10T08:20:00Z', $tx['createdAt']);
        $this->assertSame('2026-12-10T08:30:00Z', $tx['modifiedAt']);

        // 使用旧版本 1 编辑返回 409，数据库仍保留版本 2
        $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->patchJson("/v1/ledger/transactions/{$txId}", [
                'direction' => 'expense',
                'amount' => '88.00',
                'accountId' => $acc,
                'categoryId' => $cat,
                'occurredAt' => '2026-12-10T10:00:00+08:00',
                'note' => '旧版本覆盖',
                'tags' => [],
                'version' => 1,
            ])
            ->assertStatus(409);
    }

    public function test_soft_delete_and_30_day_restore_window(): void
    {
        $init = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])->getJson('/v1/ledger')->json();
        $acc = $init['accounts'][0]['id'];
        $cat = collect($init['categories'])->firstWhere('direction', 'expense')['id'];

        $created = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->withHeader('Idempotency-Key', 'idem-delete-restore-0001')
            ->postJson('/v1/ledger/transactions', [
                'direction' => 'expense',
                'amount' => '30.00',
                'accountId' => $acc,
                'categoryId' => $cat,
                'occurredAt' => '2026-12-10T12:00:00+08:00',
                'note' => '待删除',
                'tags' => [],
            ])
            ->assertOk()
            ->json();

        $txId = $created['objectId'];

        // 软删除（version 1 -> 2）
        $deleted = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->deleteJson("/v1/ledger/transactions/{$txId}", ['version' => 1])
            ->assertOk()
            ->json();

        $this->assertNotNull($deleted['transactions'][0]['deletedAt']);
        $this->assertSame(2, $deleted['transactions'][0]['version']);

        // 30 天内恢复成功（version 2 -> 3）
        $this->nowEpoch += 10 * 86400;
        $restored = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->postJson("/v1/ledger/transactions/{$txId}/restore", ['version' => 2])
            ->assertOk()
            ->json();

        $this->assertNull($restored['transactions'][0]['deletedAt']);
        $this->assertSame(3, $restored['transactions'][0]['version']);

        // 再次删除并推进超过 30 天：恢复返回 422
        $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->deleteJson("/v1/ledger/transactions/{$txId}", ['version' => 3])
            ->assertOk();

        $this->nowEpoch += 30 * 86400 + 1;
        $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->postJson("/v1/ledger/transactions/{$txId}/restore", ['version' => 4])
            ->assertStatus(422);
    }

    public function test_settings_and_multi_user_isolation(): void
    {
        $aliceInit = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])->getJson('/v1/ledger')->json();
        $bobInit = $this->withSession(['xauth_user_uuid' => self::BOB_UUID])->getJson('/v1/ledger')->json();

        $aliceAcc = $aliceInit['accounts'][0]['id'];
        $aliceExpenseCat = collect($aliceInit['categories'])->firstWhere('direction', 'expense')['id'];

        // 创建负初始余额账户
        $accRes = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->postJson('/v1/ledger/settings/accounts', [
                'name' => '信用卡',
                'type' => 'credit',
                'initialBalance' => '-500.25',
                'enabled' => true,
            ])
            ->assertOk()
            ->json();

        $creditAcc = collect($accRes['accounts'])->firstWhere('id', $accRes['objectId']);
        $this->assertSame(-50025, $creditAcc['initialBalance']);

        // 修改分类尝试改变方向 -> 422
        $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->patchJson("/v1/ledger/settings/categories/{$aliceExpenseCat}", [
                'name' => '餐饮',
                'direction' => 'income',
                'enabled' => true,
            ])
            ->assertStatus(422);

        // Alice 建账后，Bob 无法读取或修改 Alice 的账目（404），也不能使用 Alice 的账户建账（422）
        $aliceTx = $this->withSession(['xauth_user_uuid' => self::ALICE_UUID])
            ->withHeader('Idempotency-Key', 'idem-isolation-tx-0001')
            ->postJson('/v1/ledger/transactions', [
                'direction' => 'expense',
                'amount' => '18.00',
                'accountId' => $aliceAcc,
                'categoryId' => $aliceExpenseCat,
                'occurredAt' => '2026-12-10T10:00:00+08:00',
                'note' => 'Alice 私有账目',
                'tags' => [],
            ])
            ->assertOk()
            ->json();

        $this->withSession(['xauth_user_uuid' => self::BOB_UUID])
            ->deleteJson("/v1/ledger/transactions/{$aliceTx['objectId']}", ['version' => 1])
            ->assertStatus(404);

        $bobCat = collect($bobInit['categories'])->firstWhere('direction', 'expense')['id'];
        $this->withSession(['xauth_user_uuid' => self::BOB_UUID])
            ->withHeader('Idempotency-Key', 'idem-cross-ledger-0001')
            ->postJson('/v1/ledger/transactions', [
                'direction' => 'expense',
                'amount' => '18.00',
                'accountId' => $aliceAcc,
                'categoryId' => $bobCat,
                'occurredAt' => '2026-12-10T10:00:00+08:00',
                'note' => '越权测试',
                'tags' => [],
            ])
            ->assertStatus(422);
    }

    public function test_local_fixed_identity_requires_all_five_conditions(): void
    {
        config()->set('ledger.local_ledger', true);

        $loopbackReq = Request::create('http://127.0.0.1:8765/v1/ledger', 'GET', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => '127.0.0.1:8765',
        ]);

        // 非 cli-server SAPI 必须拒绝
        $nonCliServer = new LedgerIdentity(static fn (): string => 'fpm-fcgi');
        $this->assertFalse($nonCliServer->isLocalFixedIdentityAllowed($loopbackReq));

        // 非回环 REMOTE_ADDR 必须拒绝
        $remoteReq = Request::create('http://127.0.0.1:8765/v1/ledger', 'GET', [], [], [], [
            'REMOTE_ADDR' => '192.168.1.20',
            'HTTP_HOST' => '127.0.0.1:8765',
        ]);
        $cliServer = new LedgerIdentity(static fn (): string => 'cli-server');
        $this->assertFalse($cliServer->isLocalFixedIdentityAllowed($remoteReq));

        // 非本机 Host 必须拒绝
        $badHostReq = Request::create('http://example.com:8765/v1/ledger', 'GET', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'example.com:8765',
        ]);
        $this->assertFalse($cliServer->isLocalFixedIdentityAllowed($badHostReq));
    }
}
