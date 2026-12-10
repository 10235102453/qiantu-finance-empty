<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Ledger;
use PHPUnit\Framework\TestCase;

final class LedgerServiceTest extends TestCase
{
    public function test_decimal_normalization_and_cents_conversion(): void
    {
        $this->assertSame('46.00', Ledger::normalizeDecimal('46'));
        $this->assertSame('46.50', Ledger::normalizeDecimal('46.5'));
        $this->assertSame('46.00', Ledger::normalizeDecimal('46.00'));
        $this->assertSame('0.01', Ledger::normalizeDecimal('0.01'));
        $this->assertSame('99999999.99', Ledger::normalizeDecimal('99999999.99'));

        // 正数金额禁止 0、负数、超位
        $this->assertNull(Ledger::normalizeDecimal('0'));
        $this->assertNull(Ledger::normalizeDecimal('0.00'));
        $this->assertNull(Ledger::normalizeDecimal('-10.00'));
        $this->assertNull(Ledger::normalizeDecimal('100000000.00'));
        $this->assertNull(Ledger::normalizeDecimal('12.345'));

        // 初始余额允许 0 与负数，且 -0.00 归一为 0.00
        $this->assertSame('0.00', Ledger::normalizeDecimal('0', allowNegative: true));
        $this->assertSame('0.00', Ledger::normalizeDecimal('-0.00', allowNegative: true));
        $this->assertSame('-1250.50', Ledger::normalizeDecimal('-1250.5', allowNegative: true));

        // 精确分转换（无浮点误差）
        $this->assertSame(4600, Ledger::decimalToCents('46.00'));
        $this->assertSame(1999, Ledger::decimalToCents('19.99'));
        $this->assertSame(-125050, Ledger::decimalToCents('-1250.50'));
        $this->assertSame('19.99', Ledger::centsToDecimal(1999));
        $this->assertSame('-1250.50', Ledger::centsToDecimal(-125050));
    }

    public function test_iso8601_timezone_parsing_and_utc_formatting(): void
    {
        $utc = Ledger::parseIso8601ToEpoch('2026-12-10T06:25:00Z');
        $bj = Ledger::parseIso8601ToEpoch('2026-12-10T14:25:00+08:00');

        $this->assertNotNull($utc);
        $this->assertSame($utc, $bj);
        $this->assertSame(1796883900, $utc);
        $this->assertSame('2026-12-10T06:25:00Z', Ledger::epochToUtcIso($bj));

        // 缺少时区、缺少秒或非法日期须拒绝
        $this->assertNull(Ledger::parseIso8601ToEpoch('2026-12-10T14:25:00'));
        $this->assertNull(Ledger::parseIso8601ToEpoch('2026-12-10T14:25+08:00'));
        $this->assertNull(Ledger::parseIso8601ToEpoch('2026-02-30T10:00:00Z'));
    }

    public function test_beijing_day_week_month_boundaries(): void
    {
        // 2026-12-10 为周四；周一为 2026-12-07 00:00+08:00，下周一为 2026-12-14 00:00+08:00
        $day = Ledger::beijingRangeBounds('day', '2026-12-10');
        $this->assertSame(Ledger::parseIso8601ToEpoch('2026-12-10T00:00:00+08:00'), $day['start']);
        $this->assertSame(Ledger::parseIso8601ToEpoch('2026-12-11T00:00:00+08:00'), $day['end']);

        $week = Ledger::beijingRangeBounds('week', '2026-12-10');
        $this->assertSame(Ledger::parseIso8601ToEpoch('2026-12-07T00:00:00+08:00'), $week['start']);
        $this->assertSame(Ledger::parseIso8601ToEpoch('2026-12-14T00:00:00+08:00'), $week['end']);

        $month = Ledger::beijingRangeBounds('month', '2026-12-10');
        $this->assertSame(Ledger::parseIso8601ToEpoch('2026-12-01T00:00:00+08:00'), $month['start']);
        $this->assertSame(Ledger::parseIso8601ToEpoch('2027-01-01T00:00:00+08:00'), $month['end']);
    }

    public function test_idempotency_request_hash_is_deterministic_and_sensitive_to_changes(): void
    {
        $base = [
            'direction' => 'expense',
            'amount' => '46.00',
            'accountId' => 1,
            'categoryId' => 1,
            'occurredTime' => 1796883900,
            'note' => '午餐补记',
            'tags' => ['工作餐'],
        ];

        $same = $base;
        $diffAmount = [...$base, 'amount' => '46.01'];
        $diffNote = [...$base, 'note' => '晚餐'];

        $this->assertSame(
            Ledger::computeTransactionRequestHash($base),
            Ledger::computeTransactionRequestHash($same)
        );
        $this->assertNotSame(
            Ledger::computeTransactionRequestHash($base),
            Ledger::computeTransactionRequestHash($diffAmount)
        );
        $this->assertNotSame(
            Ledger::computeTransactionRequestHash($base),
            Ledger::computeTransactionRequestHash($diffNote)
        );
    }
}
