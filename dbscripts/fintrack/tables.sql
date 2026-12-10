-- 钱途财经（FinTrack）实验室 MariaDB / MySQL 业务建表脚本
-- 用途：仅用于空库或可重建的测试库初始化（执行顺序：tables.sql -> viewsoftables.sql -> tabledata.sql -> views.sql）
-- 实验室接入说明：正式接入时需确认 APPID 与表编号规范，并使用审核后的正式迁移脚本。

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS changes;
DROP TABLE IF EXISTS auditlogs;
DROP TABLE IF EXISTS transactions;
DROP TABLE IF EXISTS categories;
DROP TABLE IF EXISTS accounts;
DROP TABLE IF EXISTS ledgers;

CREATE TABLE ledgers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owneruuid VARCHAR(64) NOT NULL COMMENT '所属已认证用户 UUID（xauth）',
    name VARCHAR(64) NOT NULL DEFAULT '个人账本' COMMENT '账本名称',
    currency CHAR(3) NOT NULL DEFAULT 'CNY' COMMENT '默认币种',
    version BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '账本版本号，从 0 开始递增',
    creatoruuid VARCHAR(64) NOT NULL,
    createtime BIGINT NOT NULL COMMENT 'Unix 秒级时间戳',
    modifieruuid VARCHAR(64) NOT NULL,
    modifytime BIGINT NOT NULL COMMENT 'Unix 秒级时间戳',
    deletedtime BIGINT NULL DEFAULT NULL COMMENT '软删除 Unix 秒级时间戳',
    PRIMARY KEY (id),
    UNIQUE KEY uq_ledgers_owneruuid (owneruuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='个人账本表';

CREATE TABLE accounts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ledgerid BIGINT UNSIGNED NOT NULL COMMENT '所属账本 ID',
    name VARCHAR(40) NOT NULL COMMENT '账户名称',
    accounttype VARCHAR(32) NOT NULL COMMENT '账户类型（cash/bank/alipay 等）',
    initialamount DECIMAL(18,2) NOT NULL DEFAULT 0.00 COMMENT '初始余额，允许为负',
    currency CHAR(3) NOT NULL DEFAULT 'CNY' COMMENT '账户币种',
    icon VARCHAR(64) NOT NULL DEFAULT '' COMMENT '前端图标标识',
    enabled TINYINT(1) NOT NULL DEFAULT 1 COMMENT '是否启用：1 启用，0 停用',
    creatoruuid VARCHAR(64) NOT NULL,
    createtime BIGINT NOT NULL,
    modifieruuid VARCHAR(64) NOT NULL,
    modifytime BIGINT NOT NULL,
    PRIMARY KEY (id),
    KEY idx_accounts_ledgerid (ledgerid, id),
    CONSTRAINT chk_accounts_enabled CHECK (enabled IN (0, 1)),
    CONSTRAINT fk_accounts_ledgerid FOREIGN KEY (ledgerid) REFERENCES ledgers (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='账本账户表';

CREATE TABLE categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ledgerid BIGINT UNSIGNED NOT NULL COMMENT '所属账本 ID',
    name VARCHAR(40) NOT NULL COMMENT '分类名称',
    direction VARCHAR(16) NOT NULL COMMENT '收支方向：income 或 expense，创建后固定',
    icon VARCHAR(64) NOT NULL DEFAULT '' COMMENT '前端图标标识',
    sortorder INT NOT NULL DEFAULT 0 COMMENT '排序权重',
    enabled TINYINT(1) NOT NULL DEFAULT 1 COMMENT '是否启用：1 启用，0 停用',
    creatoruuid VARCHAR(64) NOT NULL,
    createtime BIGINT NOT NULL,
    modifieruuid VARCHAR(64) NOT NULL,
    modifytime BIGINT NOT NULL,
    PRIMARY KEY (id),
    KEY idx_categories_ledger_sort (ledgerid, sortorder, id),
    CONSTRAINT chk_categories_direction CHECK (direction IN ('income', 'expense')),
    CONSTRAINT chk_categories_enabled CHECK (enabled IN (0, 1)),
    CONSTRAINT fk_categories_ledgerid FOREIGN KEY (ledgerid) REFERENCES ledgers (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='账本分类表';

CREATE TABLE transactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ledgerid BIGINT UNSIGNED NOT NULL COMMENT '所属账本 ID',
    accountid BIGINT UNSIGNED NOT NULL COMMENT '关联账户 ID',
    categoryid BIGINT UNSIGNED NOT NULL COMMENT '关联分类 ID',
    direction VARCHAR(16) NOT NULL COMMENT '收支方向：income 或 expense',
    amount DECIMAL(18,2) NOT NULL COMMENT '正数金额，方向决定余额加减',
    currency CHAR(3) NOT NULL DEFAULT 'CNY' COMMENT '币种',
    occurredtime BIGINT NOT NULL COMMENT '实际发生时间（Unix 秒）',
    recordedtime BIGINT NOT NULL COMMENT '首次录入时间（Unix 秒，编辑不可变更）',
    note VARCHAR(200) NOT NULL DEFAULT '' COMMENT '备注，最多 200 字符',
    taglist TEXT NOT NULL COMMENT '去重后 JSON 字符串数组',
    version INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '账目乐观锁版本号，从 1 开始',
    idempotencykey VARCHAR(80) NULL DEFAULT NULL COMMENT '客户端幂等键（16~80 位）',
    requesthash CHAR(64) NULL DEFAULT NULL COMMENT '校验后字段 SHA-256 摘要',
    creatoruuid VARCHAR(64) NOT NULL,
    createtime BIGINT NOT NULL COMMENT '服务端创建时间（Unix 秒）',
    modifieruuid VARCHAR(64) NOT NULL,
    modifytime BIGINT NOT NULL COMMENT '最近修改/删除/恢复时间（Unix 秒）',
    deletedtime BIGINT NULL DEFAULT NULL COMMENT '软删除时间（Unix 秒，恢复后清空）',
    PRIMARY KEY (id),
    KEY idx_transactions_ledger_order (ledgerid, deletedtime, occurredtime, createtime, id),
    UNIQUE KEY uq_transactions_ledger_idempotency (ledgerid, idempotencykey),
    KEY idx_transactions_ledger_account (ledgerid, accountid),
    KEY idx_transactions_ledger_category (ledgerid, categoryid),
    CONSTRAINT chk_transactions_direction CHECK (direction IN ('income', 'expense')),
    CONSTRAINT chk_transactions_amount CHECK (amount > 0),
    CONSTRAINT chk_transactions_version CHECK (version >= 1),
    CONSTRAINT fk_transactions_ledgerid FOREIGN KEY (ledgerid) REFERENCES ledgers (id) ON DELETE RESTRICT,
    CONSTRAINT fk_transactions_accountid FOREIGN KEY (accountid) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT fk_transactions_categoryid FOREIGN KEY (categoryid) REFERENCES categories (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='收支账目明细表';

CREATE TABLE auditlogs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ledgerid BIGINT UNSIGNED NOT NULL COMMENT '所属账本 ID',
    objecttype VARCHAR(32) NOT NULL COMMENT '对象类型：ledger/transaction/account/category',
    objectid BIGINT UNSIGNED NOT NULL COMMENT '对象主键 ID',
    operation VARCHAR(32) NOT NULL COMMENT '操作类型：init/create/update/delete/restore',
    requestid VARCHAR(64) NULL DEFAULT NULL COMMENT '预留：请求链路 ID',
    beforejson LONGTEXT NULL DEFAULT NULL COMMENT '预留：变更前快照 JSON',
    afterjson LONGTEXT NULL DEFAULT NULL COMMENT '预留：变更后快照 JSON',
    creatoruuid VARCHAR(64) NOT NULL COMMENT '操作人 UUID',
    createtime BIGINT NOT NULL COMMENT '操作时间（Unix 秒）',
    PRIMARY KEY (id),
    KEY idx_auditlogs_ledger_time (ledgerid, createtime, id),
    CONSTRAINT fk_auditlogs_ledgerid FOREIGN KEY (ledgerid) REFERENCES ledgers (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='业务操作审计日志表';

CREATE TABLE changes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ledgerid BIGINT UNSIGNED NOT NULL COMMENT '所属账本 ID',
    version BIGINT UNSIGNED NOT NULL COMMENT '对应账本变更后版本号',
    objecttype VARCHAR(32) NOT NULL COMMENT '变更对象类型',
    objectid BIGINT UNSIGNED NOT NULL COMMENT '变更对象主键 ID',
    operation VARCHAR(32) NOT NULL COMMENT '变更操作类型',
    creatoruuid VARCHAR(64) NOT NULL COMMENT '操作人 UUID',
    createtime BIGINT NOT NULL COMMENT '变更时间（Unix 秒）',
    PRIMARY KEY (id),
    UNIQUE KEY uq_changes_ledger_version (ledgerid, version),
    CONSTRAINT fk_changes_ledgerid FOREIGN KEY (ledgerid) REFERENCES ledgers (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='账本增量变更流水表';

SET FOREIGN_KEY_CHECKS = 1;
