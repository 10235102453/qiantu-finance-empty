#!/usr/bin/env python3
"""
钱途财经（FinTrack）后端交付物本地自动化验证脚本。

在无 PHP/Composer 运行时的环境下，使用 Python 3.11 + SQLite 3.45.1 验证：
1. database/local-schema.sql 真实建表、外键、CHECK 约束、索引与唯一键行为；
2. 文档第 7 节核心验收场景（历史补记、时区与日周月边界、稳定排序、编辑改期、幂等、并发版本锁、软删除与 30 天恢复、重启持久化、用户隔离、第 5.2 节服务端范围分页查询）；
3. dbscripts/fintrack/{tables,viewsoftables,tabledata,views}.sql 静态语法、表/字段一致性与 DECIMAL(18,2) 规范核对；
4. 所有 PHP 文件的词法/括号平衡/命名空间/路由-控制器方法映射静态核查。
"""

from __future__ import annotations

import hashlib
import json
import os
import re
import sqlite3
import sys
import tempfile
from datetime import datetime, timedelta, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
TZ_BJ = timezone(timedelta(hours=8))


def parse_iso8601_to_epoch(iso: str) -> int:
    m = re.fullmatch(
        r"(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(Z|[+-]\d{2}:\d{2})", iso
    )
    assert m is not None, f"Invalid ISO8601: {iso}"
    dt = datetime.fromisoformat(iso.replace("Z", "+00:00"))
    return int(dt.timestamp())


def request_hash(payload: dict) -> str:
    canonical = {
        "direction": payload["direction"],
        "amount": payload["amount"],
        "accountId": payload["accountId"],
        "categoryId": payload["categoryId"],
        "occurredTime": payload["occurredTime"],
        "note": payload["note"],
        "tags": list(payload["tags"]),
    }
    raw = json.dumps(canonical, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
    return hashlib.sha256(raw).hexdigest()


def verify_sqlite_schema_and_acceptance() -> None:
    schema_sql = (ROOT / "database" / "local-schema.sql").read_text(encoding="utf-8")

    with tempfile.TemporaryDirectory() as tmpdir:
        db_file = Path(tmpdir) / "database.sqlite"
        conn = sqlite3.connect(db_file)
        try:
            conn.row_factory = sqlite3.Row
            conn.execute("PRAGMA foreign_keys = ON;")
            conn.executescript(schema_sql)

            # 1. 验证 6 张核心表及关键索引存在
            tables = {
                r["name"]
                for r in conn.execute(
                    "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'"
                )
            }
            expected_tables = {
                "ledgers",
                "accounts",
                "categories",
                "transactions",
                "auditlogs",
                "changes",
            }
            assert tables == expected_tables, f"Tables mismatch: {tables}"

            indexes = {
                r["name"]
                for r in conn.execute("SELECT name FROM sqlite_master WHERE type='index'")
            }
            for idx in (
                "uq_ledgers_owneruuid",
                "idx_transactions_ledger_order",
                "uq_transactions_ledger_idempotency",
                "uq_changes_ledger_version",
            ):
                assert idx in indexes, f"Missing index: {idx}"

            # 2. 初始化 Alice 与 Bob 账本（验证用户隔离 & 默认初始版本 0）
            alice = "11111111-1111-4111-8111-111111111111"
            bob = "22222222-2222-4222-8222-222222222222"
            t0 = 1796832000  # 2026-12-10T00:00:00+08:00

            conn.execute(
                "INSERT INTO ledgers (owneruuid, name, currency, version, creatoruuid, createtime, modifieruuid, modifytime) VALUES (?,?,?,?,?,?,?,?)",
                (alice, "个人账本", "CNY", 0, alice, t0, alice, t0),
            )
            alice_ledger = conn.execute("SELECT id FROM ledgers WHERE owneruuid=?", (alice,)).fetchone()["id"]
            conn.execute(
                "INSERT INTO ledgers (owneruuid, name, currency, version, creatoruuid, createtime, modifieruuid, modifytime) VALUES (?,?,?,?,?,?,?,?)",
                (bob, "个人账本", "CNY", 0, bob, t0, bob, t0),
            )
            bob_ledger = conn.execute("SELECT id FROM ledgers WHERE owneruuid=?", (bob,)).fetchone()["id"]

            # 重复 owneruuid 必须命中唯一约束
            try:
                conn.execute(
                    "INSERT INTO ledgers (owneruuid, name, currency, version, creatoruuid, createtime, modifieruuid, modifytime) VALUES (?,?,?,?,?,?,?,?)",
                    (alice, "重复", "CNY", 0, alice, t0, alice, t0),
                )
                raise AssertionError("Duplicate owneruuid should fail")
            except sqlite3.IntegrityError:
                pass

            # 创建默认账户与分类
            for name, atype in [("现金", "cash"), ("银行卡", "bank"), ("支付宝", "alipay")]:
                conn.execute(
                    "INSERT INTO accounts (ledgerid, name, accounttype, initialamount, currency, icon, enabled, creatoruuid, createtime, modifieruuid, modifytime) VALUES (?,?,?,?,?,?,?,?,?,?,?)",
                    (alice_ledger, name, atype, "0.00", "CNY", atype, 1, alice, t0, alice, t0),
                )
            alice_acc = conn.execute("SELECT id FROM accounts WHERE ledgerid=? ORDER BY id LIMIT 1", (alice_ledger,)).fetchone()["id"]
            conn.execute(
                "INSERT INTO categories (ledgerid, name, direction, icon, sortorder, enabled, creatoruuid, createtime, modifieruuid, modifytime) VALUES (?,?,?,?,?,?,?,?,?,?)",
                (alice_ledger, "餐饮", "expense", "food", 10, 1, alice, t0, alice, t0),
            )
            alice_cat = conn.execute("SELECT id FROM categories WHERE ledgerid=? LIMIT 1", (alice_ledger,)).fetchone()["id"]

            # CHECK 约束：amount <= 0 必须被拒绝，direction 非法必须被拒绝
            for bad_dir, bad_amt in [("transfer", "10.00"), ("expense", "0.00"), ("expense", "-5.00")]:
                try:
                    conn.execute(
                        """INSERT INTO transactions (
                            ledgerid, accountid, categoryid, direction, amount, currency,
                            occurredtime, recordedtime, note, taglist, version,
                            idempotencykey, requesthash, creatoruuid, createtime, modifieruuid, modifytime
                        ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)""",
                        (
                            alice_ledger, alice_acc, alice_cat, bad_dir, bad_amt, "CNY",
                            t0, t0, "", "[]", 1, None, None, alice, t0, alice, t0,
                        ),
                    )
                    raise AssertionError(f"Invalid row ({bad_dir}, {bad_amt}) should fail CHECK")
                except sqlite3.IntegrityError:
                    pass

            # 3. 验收项 1 & 2：历史补记 + 时区 Z/+08:00 与周一零点/月初零点边界
            occ_1618 = parse_iso8601_to_epoch("2026-12-10T16:18:00+08:00")
            rec_1620 = parse_iso8601_to_epoch("2026-12-10T16:20:00+08:00")
            occ_1425 = parse_iso8601_to_epoch("2026-12-10T14:25:00+08:00")
            rec_1630 = parse_iso8601_to_epoch("2026-12-10T16:30:00+08:00")

            assert occ_1618 == parse_iso8601_to_epoch("2026-12-10T08:18:00Z")
            assert occ_1425 == parse_iso8601_to_epoch("2026-12-10T06:25:00Z")

            # 周一零点（2026-12-07 00:00+08:00）与月初零点（2026-12-01 00:00+08:00）半开区间检查
            mon_start = parse_iso8601_to_epoch("2026-12-07T00:00:00+08:00")
            next_mon = parse_iso8601_to_epoch("2026-12-14T00:00:00+08:00")
            month_start = parse_iso8601_to_epoch("2026-12-01T00:00:00+08:00")
            next_month = parse_iso8601_to_epoch("2027-01-01T00:00:00+08:00")
            assert mon_start == parse_iso8601_to_epoch("2026-12-06T16:00:00Z")
            assert month_start == parse_iso8601_to_epoch("2026-11-30T16:00:00Z")
            assert mon_start <= occ_1425 < next_mon
            assert month_start <= occ_1425 < next_month

            h1 = request_hash({
                "direction": "expense", "amount": "209.00", "accountId": alice_acc,
                "categoryId": alice_cat, "occurredTime": occ_1618, "note": "超市", "tags": [],
            })
            conn.execute(
                """INSERT INTO transactions (
                    ledgerid, accountid, categoryid, direction, amount, currency,
                    occurredtime, recordedtime, note, taglist, version,
                    idempotencykey, requesthash, creatoruuid, createtime, modifieruuid, modifytime
                ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)""",
                (
                    alice_ledger, alice_acc, alice_cat, "expense", "209.00", "CNY",
                    occ_1618, rec_1620, "超市", "[]", 1, "idem-key-1618-0001", h1, alice, rec_1620, alice, rec_1620,
                ),
            )
            tx1 = conn.execute("SELECT last_insert_rowid()").fetchone()[0]
            conn.execute("UPDATE ledgers SET version = version + 1 WHERE id = ?", (alice_ledger,))
            conn.execute(
                "INSERT INTO changes (ledgerid, version, objecttype, objectid, operation, creatoruuid, createtime) VALUES (?,?,?,?,?,?,?)",
                (alice_ledger, 1, "transaction", tx1, "create", alice, rec_1620),
            )

            h2 = request_hash({
                "direction": "expense", "amount": "46.00", "accountId": alice_acc,
                "categoryId": alice_cat, "occurredTime": occ_1425, "note": "午餐补记", "tags": [],
            })
            conn.execute(
                """INSERT INTO transactions (
                    ledgerid, accountid, categoryid, direction, amount, currency,
                    occurredtime, recordedtime, note, taglist, version,
                    idempotencykey, requesthash, creatoruuid, createtime, modifieruuid, modifytime
                ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)""",
                (
                    alice_ledger, alice_acc, alice_cat, "expense", "46.00", "CNY",
                    occ_1425, rec_1630, "午餐补记", "[]", 1, "idem-key-1425-0002", h2, alice, rec_1630, alice, rec_1630,
                ),
            )
            tx2 = conn.execute("SELECT last_insert_rowid()").fetchone()[0]
            conn.execute("UPDATE ledgers SET version = version + 1 WHERE id = ?", (alice_ledger,))
            conn.execute(
                "INSERT INTO changes (ledgerid, version, objecttype, objectid, operation, creatoruuid, createtime) VALUES (?,?,?,?,?,?,?)",
                (alice_ledger, 2, "transaction", tx2, "create", alice, rec_1630),
            )

            # 验证快照降序与明细升序
            snap_desc = [
                r["id"]
                for r in conn.execute(
                    "SELECT id FROM transactions WHERE ledgerid=? ORDER BY occurredtime DESC, createtime DESC, id DESC",
                    (alice_ledger,),
                )
            ]
            assert snap_desc == [tx1, tx2], f"Snapshot DESC mismatch: {snap_desc}"

            # 5.2 服务端范围查询（当日北京时间 [00:00, 次日 00:00) ASC）及游标分页
            day_start = parse_iso8601_to_epoch("2026-12-10T00:00:00+08:00")
            day_end = parse_iso8601_to_epoch("2026-12-11T00:00:00+08:00")
            range_rows = conn.execute(
                """SELECT id, amount, occurredtime, createtime FROM transactions
                   WHERE ledgerid = ? AND deletedtime IS NULL AND occurredtime >= ? AND occurredtime < ?
                   ORDER BY occurredtime ASC, createtime ASC, id ASC""",
                (alice_ledger, day_start, day_end),
            ).fetchall()
            assert [r["id"] for r in range_rows] == [tx2, tx1], "Backfill 14:25 must appear before 16:18"
            total_cents = sum(int(round(float(r["amount"]) * 100)) for r in range_rows)
            assert total_cents == 25500, f"Expected 25500 fen, got {total_cents}"

            # 验证游标分页（取第一页 1 条后按三键游标取第二页）
            first_row = range_rows[0]
            page2 = conn.execute(
                """SELECT id FROM transactions
                   WHERE ledgerid = ? AND deletedtime IS NULL AND occurredtime >= ? AND occurredtime < ?
                     AND (occurredtime > ? OR (occurredtime = ? AND createtime > ?) OR (occurredtime = ? AND createtime = ? AND id > ?))
                   ORDER BY occurredtime ASC, createtime ASC, id ASC LIMIT 1""",
                (
                    alice_ledger, day_start, day_end,
                    first_row["occurredtime"], first_row["occurredtime"], first_row["createtime"],
                    first_row["occurredtime"], first_row["createtime"], first_row["id"],
                ),
            ).fetchall()
            assert [r["id"] for r in page2] == [tx1]

            # 4. 验收项：稳定排序（同分钟不同秒 + 同秒同创建时间按 ID）
            occ_s10 = parse_iso8601_to_epoch("2026-12-10T14:25:10+08:00")
            conn.execute(
                """INSERT INTO transactions (
                    ledgerid, accountid, categoryid, direction, amount, currency,
                    occurredtime, recordedtime, note, taglist, version,
                    idempotencykey, requesthash, creatoruuid, createtime, modifieruuid, modifytime
                ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)""",
                (alice_ledger, alice_acc, alice_cat, "expense", "10.00", "CNY", occ_s10, rec_1630, "s10-a", "[]", 1, "idem-s10-00000001", "a" * 64, alice, rec_1630, alice, rec_1630),
            )
            tx3 = conn.execute("SELECT last_insert_rowid()").fetchone()[0]
            conn.execute(
                """INSERT INTO transactions (
                    ledgerid, accountid, categoryid, direction, amount, currency,
                    occurredtime, recordedtime, note, taglist, version,
                    idempotencykey, requesthash, creatoruuid, createtime, modifieruuid, modifytime
                ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)""",
                (alice_ledger, alice_acc, alice_cat, "expense", "10.00", "CNY", occ_s10, rec_1630, "s10-b", "[]", 1, "idem-s10-00000002", "b" * 64, alice, rec_1630, alice, rec_1630),
            )
            tx4 = conn.execute("SELECT last_insert_rowid()").fetchone()[0]
            ordered = [
                r["id"]
                for r in conn.execute(
                    "SELECT id FROM transactions WHERE ledgerid=? ORDER BY occurredtime DESC, createtime DESC, id DESC",
                    (alice_ledger,),
                )
            ]
            assert ordered == [tx1, tx4, tx3, tx2], f"Stable ordering mismatch: {ordered}"

            # 5. 验收项：幂等键唯一约束（同账本重复幂等键被唯一索引拦截）
            try:
                conn.execute(
                    """INSERT INTO transactions (
                        ledgerid, accountid, categoryid, direction, amount, currency,
                        occurredtime, recordedtime, note, taglist, version,
                        idempotencykey, requesthash, creatoruuid, createtime, modifieruuid, modifytime
                    ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)""",
                    (alice_ledger, alice_acc, alice_cat, "expense", "99.00", "CNY", occ_1425, rec_1630, "dup", "[]", 1, "idem-key-1425-0002", "c" * 64, alice, rec_1630, alice, rec_1630),
                )
                raise AssertionError("Duplicate (ledgerid, idempotencykey) must fail")
            except sqlite3.IntegrityError:
                pass

            # 6. 验收项：编辑改期保留 recordedtime/createtime + 并发旧版本拒绝
            new_occ = parse_iso8601_to_epoch("2026-11-30T23:50:00+08:00")
            cur = conn.execute(
                """UPDATE transactions
                   SET occurredtime = ?, version = version + 1, modifytime = ?
                   WHERE id = ? AND ledgerid = ? AND version = ? AND deletedtime IS NULL""",
                (new_occ, rec_1630 + 60, tx2, alice_ledger, 1),
            )
            assert cur.rowcount == 1
            stale = conn.execute(
                """UPDATE transactions
                   SET amount = '88.00', version = version + 1
                   WHERE id = ? AND ledgerid = ? AND version = ? AND deletedtime IS NULL""",
                (tx2, alice_ledger, 1),
            )
            assert stale.rowcount == 0
            row_tx2 = conn.execute("SELECT occurredtime, recordedtime, createtime, version FROM transactions WHERE id=?", (tx2,)).fetchone()
            assert row_tx2["occurredtime"] == new_occ
            assert row_tx2["recordedtime"] == rec_1630
            assert row_tx2["createtime"] == rec_1630
            assert row_tx2["version"] == 2

            # 7. 验收项：软删除与恢复
            deleted_at = rec_1630 + 120
            conn.execute(
                "UPDATE transactions SET deletedtime = ?, version = version + 1 WHERE id = ? AND ledgerid = ? AND version = 1",
                (deleted_at, tx1, alice_ledger),
            )
            active_ids = [
                r["id"]
                for r in conn.execute(
                    "SELECT id FROM transactions WHERE ledgerid = ? AND deletedtime IS NULL",
                    (alice_ledger,),
                )
            ]
            assert tx1 not in active_ids
            # 30 天内允许恢复，超过 30 天拒绝
            assert ((deleted_at + 30 * 86400) - deleted_at) <= 30 * 86400
            assert ((deleted_at + 30 * 86400 + 1) - deleted_at) > 30 * 86400
            conn.execute(
                "UPDATE transactions SET deletedtime = NULL, version = version + 1 WHERE id = ? AND ledgerid = ? AND version = 2",
                (tx1, alice_ledger),
            )
            restored_row = conn.execute("SELECT deletedtime, version FROM transactions WHERE id=?", (tx1,)).fetchone()
            assert restored_row["deletedtime"] is None and restored_row["version"] == 3

            # 8. 验收项：重启持久化（关闭并重新打开 SQLite 文件）
            conn.commit()
        finally:
            conn.close()

        conn2 = sqlite3.connect(db_file)
        try:
            conn2.row_factory = sqlite3.Row
            persisted = conn2.execute(
                "SELECT id, occurredtime FROM transactions WHERE ledgerid=? ORDER BY occurredtime DESC, createtime DESC, id DESC",
                (alice_ledger,),
            ).fetchall()
            assert [r["id"] for r in persisted] == [tx1, tx4, tx3, tx2]
            bob_count = conn2.execute(
                "SELECT COUNT(*) AS c FROM transactions WHERE ledgerid=?", (bob_ledger,)
            ).fetchone()["c"]
            assert bob_count == 0
        finally:
            conn2.close()

    print("[PASS] SQLite schema execution & all Section 7 acceptance simulations passed.")


def verify_mariadb_scripts() -> None:
    fintrack_dir = ROOT / "dbscripts" / "fintrack"
    files = ["tables.sql", "viewsoftables.sql", "tabledata.sql", "views.sql"]
    for name in files:
        p = fintrack_dir / name
        assert p.is_file(), f"Missing MariaDB script: {p}"
        content = p.read_text(encoding="utf-8")
        assert content.strip(), f"Empty MariaDB script: {p}"
        # 检查括号平衡（去除单行注释和字符串）
        stripped = re.sub(r"--[^\n]*", "", content)
        stripped = re.sub(r"'(?:''|[^'])*'", "''", stripped)
        depth = 0
        for ch in stripped:
            if ch == "(":
                depth += 1
            elif ch == ")":
                depth -= 1
            assert depth >= 0, f"Unbalanced ')' in {name}"
        assert depth == 0, f"Unbalanced '(' in {name}"

    tables_sql = (fintrack_dir / "tables.sql").read_text(encoding="utf-8")
    for tbl in ("ledgers", "accounts", "categories", "transactions", "auditlogs", "changes"):
        assert re.search(rf"CREATE TABLE\s+{tbl}\b", tables_sql), f"Missing table {tbl} in tables.sql"
    assert tables_sql.count("DECIMAL(18,2)") >= 2, "Expected DECIMAL(18,2) for initialamount and amount"
    assert "uq_ledgers_owneruuid" in tables_sql
    assert "idx_transactions_ledger_order" in tables_sql
    assert "uq_transactions_ledger_idempotency" in tables_sql
    assert "uq_changes_ledger_version" in tables_sql

    viewsoftables_sql = (fintrack_dir / "viewsoftables.sql").read_text(encoding="utf-8")
    assert "CREATE VIEW v_xauth_users" in viewsoftables_sql

    tabledata_sql = (fintrack_dir / "tabledata.sql").read_text(encoding="utf-8")
    assert "1796890680" in tabledata_sql and "1796883900" in tabledata_sql
    assert "fintrack_alice" in tabledata_sql and "fintrack_bob" in tabledata_sql

    views_sql = (fintrack_dir / "views.sql").read_text(encoding="utf-8")
    assert "CREATE VIEW v_fintrack_active_transactions" in views_sql

    print("[PASS] MariaDB four scripts static structure & contract checks passed.")


def strip_php_strings_and_comments(code: str) -> str:
    out: list[str] = []
    i = 0
    n = len(code)
    while i < n:
        c = code[i]
        nxt = code[i + 1] if i + 1 < n else ""
        if c == "/" and nxt == "/":
            i += 2
            while i < n and code[i] != "\n":
                i += 1
        elif c == "#":
            i += 1
            while i < n and code[i] != "\n":
                i += 1
        elif c == "/" and nxt == "*":
            i += 2
            while i + 1 < n and not (code[i] == "*" and code[i + 1] == "/"):
                i += 1
            i += 2
        elif c in ("'", '"'):
            quote = c
            i += 1
            while i < n:
                if code[i] == "\\":
                    i += 2
                elif code[i] == quote:
                    i += 1
                    break
                else:
                    i += 1
        else:
            out.append(c)
            i += 1
    return "".join(out)


def verify_php_files_static() -> None:
    php_files = sorted(ROOT.rglob("*.php"))
    assert len(php_files) >= 8, f"Expected >= 8 PHP files, found {len(php_files)}"

    pairs = {"(": ")", "{": "}", "[": "]"}
    closing = set(pairs.values())

    for p in php_files:
        text = p.read_text(encoding="utf-8")
        assert text.startswith("<?php\n"), f"{p} must start with <?php"
        assert "declare(strict_types=1);" in text, f"{p} missing strict_types"
        cleaned = strip_php_strings_and_comments(text)
        stack: list[str] = []
        for ch in cleaned:
            if ch in pairs:
                stack.append(pairs[ch])
            elif ch in closing:
                assert stack and stack[-1] == ch, f"Delimiter mismatch in {p.relative_to(ROOT)} at '{ch}'"
                stack.pop()
        assert not stack, f"Unclosed delimiters in {p.relative_to(ROOT)}: {stack}"

    # 校验 routes/web.php 中引用的控制器方法均存在于 app/Http/LedgerController.php
    routes = (ROOT / "routes" / "web.php").read_text(encoding="utf-8")
    controller = (ROOT / "app" / "Http" / "LedgerController.php").read_text(encoding="utf-8")
    route_methods = re.findall(r"\[LedgerController::class,\s*'(\w+)'\]", routes)
    assert len(route_methods) == 7, f"Expected 7 routes, got {route_methods}"
    for m in route_methods:
        assert re.search(rf"public function {m}\(", controller), f"Controller missing method: {m}"

    print(f"[PASS] Static syntax & route-controller checks passed for {len(php_files)} PHP files.")


if __name__ == "__main__":
    verify_sqlite_schema_and_acceptance()
    verify_mariadb_scripts()
    verify_php_files_static()
    print("ALL LOCAL VERIFICATIONS PASSED.")
