-- 钱途财经（FinTrack）本地开发模拟 xauth 用户视图
-- 用途：本地 MariaDB/MySQL 实验库模拟实验室 xauth 用户来源；正式环境由真实 xauth 视图与会话提供。

SET NAMES utf8mb4;

DROP VIEW IF EXISTS v_xauth_users;
DROP TABLE IF EXISTS xauth_users_mock;

CREATE TABLE xauth_users_mock (
    useruuid VARCHAR(64) NOT NULL COMMENT '模拟 xauth 全局用户 UUID',
    username VARCHAR(64) NOT NULL COMMENT '登录名',
    displayname VARCHAR(64) NOT NULL COMMENT '显示名称',
    email VARCHAR(128) NULL DEFAULT NULL COMMENT '邮箱',
    status TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 正常，0 停用',
    createtime BIGINT NOT NULL COMMENT 'Unix 秒级时间戳',
    modifytime BIGINT NOT NULL COMMENT 'Unix 秒级时间戳',
    PRIMARY KEY (useruuid),
    UNIQUE KEY uq_xauth_users_mock_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='本地开发模拟 xauth 用户基础表';

CREATE VIEW v_xauth_users AS
SELECT
    useruuid,
    username,
    displayname,
    email,
    status,
    createtime,
    modifytime
FROM xauth_users_mock
WHERE status = 1;
