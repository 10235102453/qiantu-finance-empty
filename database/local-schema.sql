-- 钱途财经（FinTrack）本机 SQLite 业务表结构
-- 对应《钱途财经后端设计文档》V1.0 第 2 节
-- 说明：金额与初始余额在 SQLite 中以十进制文本存储（如 '46.00'、'-100.50'），时间戳使用 Unix 秒级整数。

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS ledgers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owneruuid TEXT NOT NULL,
    name TEXT NOT NULL DEFAULT '个人账本',
    currency TEXT NOT NULL DEFAULT 'CNY',
    version INTEGER NOT NULL DEFAULT 0 CHECK (version >= 0),
    creatoruuid TEXT NOT NULL,
    createtime INTEGER NOT NULL,
    modifieruuid TEXT NOT NULL,
    modifytime INTEGER NOT NULL,
    deletedtime INTEGER NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_ledgers_owneruuid
    ON ledgers (owneruuid);

CREATE TABLE IF NOT EXISTS accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ledgerid INTEGER NOT NULL,
    name TEXT NOT NULL,
    accounttype TEXT NOT NULL,
    initialamount TEXT NOT NULL DEFAULT '0.00',
    currency TEXT NOT NULL DEFAULT 'CNY',
    icon TEXT NOT NULL DEFAULT '',
    enabled INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    creatoruuid TEXT NOT NULL,
    createtime INTEGER NOT NULL,
    modifieruuid TEXT NOT NULL,
    modifytime INTEGER NOT NULL,
    FOREIGN KEY (ledgerid) REFERENCES ledgers (id) ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS idx_accounts_ledgerid
    ON accounts (ledgerid, id);

CREATE TABLE IF NOT EXISTS categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ledgerid INTEGER NOT NULL,
    name TEXT NOT NULL,
    direction TEXT NOT NULL CHECK (direction IN ('income', 'expense')),
    icon TEXT NOT NULL DEFAULT '',
    sortorder INTEGER NOT NULL DEFAULT 0,
    enabled INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    creatoruuid TEXT NOT NULL,
    createtime INTEGER NOT NULL,
    modifieruuid TEXT NOT NULL,
    modifytime INTEGER NOT NULL,
    FOREIGN KEY (ledgerid) REFERENCES ledgers (id) ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS idx_categories_ledger_sort
    ON categories (ledgerid, sortorder, id);

CREATE TABLE IF NOT EXISTS transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ledgerid INTEGER NOT NULL,
    accountid INTEGER NOT NULL,
    categoryid INTEGER NOT NULL,
    direction TEXT NOT NULL CHECK (direction IN ('income', 'expense')),
    amount TEXT NOT NULL CHECK (CAST(amount AS REAL) > 0),
    currency TEXT NOT NULL DEFAULT 'CNY',
    occurredtime INTEGER NOT NULL,
    recordedtime INTEGER NOT NULL,
    note TEXT NOT NULL DEFAULT '',
    taglist TEXT NOT NULL DEFAULT '[]',
    version INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1),
    idempotencykey TEXT NULL,
    requesthash TEXT NULL,
    creatoruuid TEXT NOT NULL,
    createtime INTEGER NOT NULL,
    modifieruuid TEXT NOT NULL,
    modifytime INTEGER NOT NULL,
    deletedtime INTEGER NULL,
    FOREIGN KEY (ledgerid) REFERENCES ledgers (id) ON DELETE RESTRICT,
    FOREIGN KEY (accountid) REFERENCES accounts (id) ON DELETE RESTRICT,
    FOREIGN KEY (categoryid) REFERENCES categories (id) ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS idx_transactions_ledger_order
    ON transactions (ledgerid, deletedtime, occurredtime, createtime, id);

CREATE UNIQUE INDEX IF NOT EXISTS uq_transactions_ledger_idempotency
    ON transactions (ledgerid, idempotencykey);

CREATE INDEX IF NOT EXISTS idx_transactions_ledger_account
    ON transactions (ledgerid, accountid);

CREATE INDEX IF NOT EXISTS idx_transactions_ledger_category
    ON transactions (ledgerid, categoryid);

CREATE TABLE IF NOT EXISTS auditlogs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ledgerid INTEGER NOT NULL,
    objecttype TEXT NOT NULL,
    objectid INTEGER NOT NULL,
    operation TEXT NOT NULL,
    requestid TEXT NULL,
    beforejson TEXT NULL,
    afterjson TEXT NULL,
    creatoruuid TEXT NOT NULL,
    createtime INTEGER NOT NULL,
    FOREIGN KEY (ledgerid) REFERENCES ledgers (id) ON DELETE RESTRICT
);

CREATE INDEX IF NOT EXISTS idx_auditlogs_ledger_time
    ON auditlogs (ledgerid, createtime, id);

CREATE TABLE IF NOT EXISTS changes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ledgerid INTEGER NOT NULL,
    version INTEGER NOT NULL CHECK (version >= 1),
    objecttype TEXT NOT NULL,
    objectid INTEGER NOT NULL,
    operation TEXT NOT NULL,
    creatoruuid TEXT NOT NULL,
    createtime INTEGER NOT NULL,
    FOREIGN KEY (ledgerid) REFERENCES ledgers (id) ON DELETE RESTRICT
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_changes_ledger_version
    ON changes (ledgerid, version);
