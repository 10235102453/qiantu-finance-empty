-- 钱途财经（FinTrack）跨项目共享视图（预留）
-- 用途：为实验室跨项目视图保留，当前提供只读有效明细示例视图。

SET NAMES utf8mb4;

DROP VIEW IF EXISTS v_fintrack_active_transactions;

CREATE VIEW v_fintrack_active_transactions AS
SELECT
    t.id AS transaction_id,
    t.ledgerid,
    l.owneruuid,
    t.accountid,
    a.name AS account_name,
    t.categoryid,
    c.name AS category_name,
    t.direction,
    t.amount,
    t.currency,
    t.occurredtime,
    t.recordedtime,
    t.createtime,
    t.modifytime,
    t.note,
    t.taglist,
    t.version
FROM transactions t
INNER JOIN ledgers l ON l.id = t.ledgerid AND l.deletedtime IS NULL
INNER JOIN accounts a ON a.id = t.accountid
INNER JOIN categories c ON c.id = t.categoryid
WHERE t.deletedtime IS NULL;
