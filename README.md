# 钱途财经（FinTrack）后端实现与数据库脚本

严格按照《钱途财经后端设计文档》V1.0 实现，面向 **PHP 8.3 / Laravel 13 / SQLite** 本机独立运行模式及 **MariaDB/MySQL + xauth** 实验室接入目标。

## 目录结构

| 路径 | 说明 |
| --- | --- |
| `routes/web.php` | 注册 `/v1/ledger` 全部 7 个业务接口、路径参数约束与 `authcheck` 中间件 |
| `routes/console.php` | `php artisan ledger:init` 初始化命令（生成 `APP_KEY`、执行迁移、创建默认账本） |
| `app/Http/LedgerIdentity.php` | `authcheck` 中间件：本机 5 条件固定身份校验 + 实验室 xauth 会话隔离 |
| `app/Http/LedgerController.php` | 字段校验、ISO 8601 带时区时间解析与服务端当前时间上限、幂等键与版本冲突处理 |
| `app/Ledger.php` | 账本初始化、事务互斥边界、3 次快照一致性重试（503）、分/十进制精确转换、审计与变更写入、软删除与 30 天恢复、第 5.2 节服务端范围分页查询 |
| `app/Exceptions/LedgerHttpException.php` | 统一业务 HTTP 异常封装（401/404/409/422/503） |
| `bootstrap/app.php` | Laravel 13 引导配置（注册 `authcheck` 别名及 `/v1/ledger/*` 的 `419` JSON 响应） |
| `config/ledger.php` | 账本运行配置项（`QIANTU_LOCAL_LEDGER`、时区、恢复窗口、快照重试次数） |
| `database/local-schema.sql` | 本机 SQLite 建表脚本（含 6 张业务表、外键、CHECK 与唯一索引） |
| `database/migrations/2026_12_10_000001_create_ledger_tables.php` | 兼容 SQLite 与 MariaDB/MySQL 的 Laravel 迁移文件 |
| `dbscripts/fintrack/tables.sql` | 实验室 MariaDB/MySQL 业务建表脚本（`DECIMAL(18,2)`） |
| `dbscripts/fintrack/viewsoftables.sql` | 本地开发模拟 xauth 用户表与 `v_xauth_users` 视图 |
| `dbscripts/fintrack/tabledata.sql` | 测试双账号、账本、默认账户/分类及 2026-12-10 补记示例数据 |
| `dbscripts/fintrack/views.sql` | 跨项目预留只读视图（`v_fintrack_active_transactions`） |
| `start.cmd` | 本机回环 `127.0.0.1:8765` 一键初始化与启动脚本 |
| `tests/Unit/LedgerServiceTest.php` | 金额转换、ISO 8601 时区、北京时间日/周/月边界与幂等摘要单元测试 |
| `tests/Feature/LedgerApiTest.php` | 第 7 节全量接口验收特性测试 |
| `scripts/verify_schema_and_logic.py` | Python + SQLite 3.45.1 本地自动化验证脚本 |

## 快速使用

### 本机运行（SQLite）

```cmd
composer install
start.cmd
```

`start.cmd` 会自动在缺失时复制 `.env.example` 为 `.env`、运行 `php artisan ledger:init` 初始化 `database/database.sqlite` 和默认账本，并监听 `http://127.0.0.1:8765`。升级程序前请先停止服务、备份 `database/database.sqlite` 及同目录附属文件并保留 `.env`。

### 实验室 MariaDB/MySQL 初始化

按文档 6.2 节顺序执行（仅限空库或可重建测试库）：

```sql
SOURCE dbscripts/fintrack/tables.sql;
SOURCE dbscripts/fintrack/viewsoftables.sql;
SOURCE dbscripts/fintrack/tabledata.sql;
SOURCE dbscripts/fintrack/views.sql;
```

### 验证命令

- 有 PHP 8.3 / Composer 环境时：
  ```bash
  composer install
  php artisan test
  ```
- 无 PHP 环境时可通过内置验证脚本直接校验 SQLite 建表、约束、核心验收场景、MariaDB 四脚本及 PHP 静态结构：
  ```bash
  python scripts/verify_schema_and_logic.py
  ```
