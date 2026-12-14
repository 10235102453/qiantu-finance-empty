# 钱途财经（FinTrack）个人记账系统

**代码仓库**　[https://github.com/10235102453/qiantu-finance-empty](https://github.com/10235102453/qiantu-finance-empty)

钱途财经用于记录个人收入与支出。用户可以按账户和分类记账，补录过去的消费，核对月度结余，并在误删后 30 天内恢复账目。系统分别记录消费发生时间和首次录入时间，让补记的流水归入实际消费日期。

## 快速体验

在仓库中打开 [fintrack-demo.html](https://github.com/10235102453/qiantu-finance-empty/blob/main/fintrack-demo.html)，点击 **Download raw file** 下载原文件，再用 Edge、Chrome 等现代浏览器打开。也可以在仓库首页选择 **Code → Download ZIP**，解压后双击根目录中的同名文件。

演示页将 HTML、CSS 和 JavaScript 放在一个文件里，打开即可使用。首次打开时会生成本月和上月的示例流水。页面使用浏览器本地时间，数据保存在当前浏览器的 `localStorage` 中。若浏览器限制本地文件存储，页面会在保存时提示。演示页独立运行，数据与 Laravel 后端分开保存。

### 示例：补记一笔 25.50 元的晚餐

1. 打开 **账本总览**，选择本月并查看收入、支出、结余及分类图表。
2. 点击 **记一笔**，选择“支出”，输入 `25.50`，账户选“微信钱包”，分类选“餐饮”。选择本月已经发生的日期和时间，备注填“晚餐补记”，点击 **保存账目**。
3. 打开 **收支明细**，搜索“晚餐补记”。核对发生时间是否精确到秒。点 **编辑 → 删除 → 删除账目**，再到 **回收站** 点击 **恢复**。
4. 返回 **账本总览**。以首次生成的示例账本为准，三项汇总应按下表变化。

| 操作 | 本月收入（元） | 本月支出（元） | 本月结余（元） |
| --- | ---: | ---: | ---: |
| 初始状态 | 8,530.00 | 3,780.50 | 4,749.50 |
| 保存晚餐支出 | 8,530.00 | 3,806.00 | 4,724.00 |
| 删除该笔账目 | 8,530.00 | 3,780.50 | 4,749.50 |
| 恢复该笔账目 | 8,530.00 | 3,806.00 | 4,724.00 |

如需验证跨月补记，可把这笔支出的发生时间改为上月最后一天的 `23:59:59`。本月支出将减少 25.50 元，上月支出相应增加，两个月的支出合计保持一致。

## 环境与依赖

| 使用场景 | 所需环境 |
| --- | --- |
| 前端演示 | 支持 JavaScript、原生对话框与本地存储的现代浏览器，免构建 |
| 本地验证 | Python 3.11 或 3.12，使用标准库 `sqlite3` 等模块 |
| 后端服务 | PHP 8.3 及以上的 8.x 版本、Composer 2、Laravel 13 应用骨架。PHP 需启用框架所需扩展，包括 PDO、Mbstring、OpenSSL 和 XML |
| 数据存储 | 本机使用 SQLite 和 `pdo_sqlite`。实验室方案使用 MariaDB 或 MySQL、`pdo_mysql` 和 xauth 登录会话 |
| PHP 测试 | 仓库的 `composer.json` 声明 PHPUnit `^11.5`，测试配置见 `phpunit.xml` |

## 目录结构

```text
qiantu-finance-empty/
├── fintrack-demo.html             浏览器演示页，包含样例数据和图表
├── app/
│   ├── Ledger.php                账本初始化、流水读写、版本控制和审计
│   ├── Http/
│   │   ├── LedgerIdentity.php    识别用户并确定账本归属
│   │   └── LedgerController.php  校验参数并返回 JSON
│   └── Exceptions/               业务异常与 HTTP 状态码
├── bootstrap/app.php             注册路由、中间件和异常处理
├── config/ledger.php             时区、恢复期限和快照重试次数
├── routes/
│   ├── web.php                   七个账本接口
│   └── console.php               ledger:init 初始化命令
├── database/
│   ├── local-schema.sql          SQLite 建表、外键及索引
│   └── migrations/               Laravel 数据库迁移
├── dbscripts/fintrack/           MariaDB / MySQL 建表、示例数据和视图
├── scripts/verify_schema_and_logic.py   本地自动化验证
├── tests/                        单元测试和接口测试
├── .env.example                  环境配置示例
├── composer.json                 PHP 依赖与自动加载配置
├── phpunit.xml                   PHPUnit 测试配置
└── start.cmd                     Windows 本机后端启动脚本
```

## 获取代码与运行验证

安装 Git 后，在终端执行以下命令。通过 ZIP 下载的用户可直接进入解压后的项目根目录，执行最后一行。

```bash
git clone https://github.com/10235102453/qiantu-finance-empty.git
cd qiantu-finance-empty
python scripts/verify_schema_and_logic.py
```

请在原始仓库目录中执行验证。脚本会扫描目录下的 PHP 文件，并在临时目录创建 SQLite 数据库。它检查补记排序、时区边界、游标分页、重复提交约束、旧版本更新、软删除与恢复、用户隔离及重新打开数据库后的记录。所有检查通过后，终端最后一行显示 `ALL LOCAL VERIFICATIONS PASSED.`。

其中一组样例先记录 16:18 的超市采购 209 元，再补录 14:25 的午餐 46 元。最近流水中采购在前，按发生时间升序查询时午餐在前，两笔共 25,500 分。脚本还会静态核对四份 MariaDB 脚本和七个路由的控制器方法。PHP 接口运行测试及 MariaDB 实库验证需单独执行。

## 部署说明

### 前端演示

本地演示可直接打开 HTML 文件。部署到静态网站时，只需将 `fintrack-demo.html` 放入站点的公开目录，访问该文件对应的网址即可。不同站点使用各自的浏览器存储。

### Windows 本机后端与 SQLite

仓库提供 Laravel 业务模块，独立启动还需要标准应用骨架中的 `artisan`、`public/index.php`、框架配置及运行目录。下面以新建的独立目录 `fintrack-app` 为例。在克隆得到的仓库根目录打开 PowerShell，先创建 Laravel 13 应用，再把业务模块合入新应用。框架环境要求见 [Laravel 13 部署文档](https://laravel.com/docs/13.x/deployment#server-requirements)。

```powershell
composer create-project laravel/laravel ../fintrack-app "^13.0"
```

创建成功后，在同一个 PowerShell 窗口执行以下命令。目标目录应为上一步刚创建的应用，复制时会替换该应用的默认路由和引导文件。

```powershell
$target = Resolve-Path ../fintrack-app
foreach ($dir in 'app', 'bootstrap', 'config', 'database', 'routes', 'tests') {
    Copy-Item -Path "./$dir/*" -Destination "$target/$dir" -Recurse -Force
}
Copy-Item -LiteralPath ./start.cmd, ./phpunit.xml -Destination $target -Force
Set-Location $target
composer dump-autoload
```

保留新应用生成的 `APP_KEY`。在新应用的 `.env` 中设置下列选项。SQLite 默认文件为应用目录下的 `database/database.sqlite`，如已设置 `DB_DATABASE`，请使用该文件的绝对路径。

```dotenv
APP_ENV=local
APP_URL=http://127.0.0.1:8765
DB_CONNECTION=sqlite
DB_FOREIGN_KEYS=true
SESSION_DRIVER=file
QIANTU_LOCAL_LEDGER=true
```

在新应用目录运行 `php artisan config:clear`，再运行 `.\start.cmd`。脚本调用 `php artisan ledger:init` 执行迁移并创建默认账本，随后启动本机服务。访问 [本机账本接口](http://127.0.0.1:8765/v1/ledger) 可查看 JSON 快照。首次初始化会建立现金、银行卡、支付宝三个账户及十二个收支分类。

### 实验室数据库

在仓库根目录启动 MariaDB 或 MySQL 命令行客户端，选中专用的空测试库。**建表脚本会删除并重建同名表**，请先确认当前数据库。依次加载业务表、模拟用户视图、样例数据和有效流水视图。

```sql
SELECT DATABASE();
SOURCE dbscripts/fintrack/tables.sql;
SOURCE dbscripts/fintrack/viewsoftables.sql;
SOURCE dbscripts/fintrack/tabledata.sql;
SOURCE dbscripts/fintrack/views.sql;
SELECT transaction_id, amount, note FROM v_fintrack_active_transactions;
```

接入实验室服务时，将 `QIANTU_LOCAL_LEDGER` 设为 `false`，按实际环境配置数据库连接，并由 xauth 登录流程将用户标识写入 Laravel 会话。默认会话键为 `xauth_user_uuid`。模拟用户表仅用于测试数据准备。

## 账本接口

所有接口共用 `/v1/ledger` 前缀，使用同源会话。写入请求需携带有效的 CSRF 令牌。`{id}` 是对应记录的正整数编号，`{kind}` 可取 `accounts` 或 `categories`。

| 方法 | 完整路径 | 作用 |
| --- | --- | --- |
| GET | `/v1/ledger` | 读取账本快照。若 `after_version` 等于当前版本，仅返回版本号 |
| POST | `/v1/ledger/transactions` | 新增收支，使用 `Idempotency-Key` 避免重复记账 |
| PATCH | `/v1/ledger/transactions/{id}` | 提交完整账目字段和当前版本，修改金额、分类或发生时间 |
| DELETE | `/v1/ledger/transactions/{id}` | 按版本软删除账目 |
| POST | `/v1/ledger/transactions/{id}/restore` | 按版本恢复删除后 30 天内的账目 |
| POST | `/v1/ledger/settings/{kind}` | 新增账户或分类 |
| PATCH | `/v1/ledger/settings/{kind}/{id}` | 编辑账户或分类，可修改启用状态 |

新增一笔支出时，先从快照中取得当前账本已启用的账户和支出分类编号。以下示例假定二者编号均为 `1`，请求头使用 `Idempotency-Key: dinner-20261210-001`。

```json
{
  "direction": "expense",
  "amount": "25.50",
  "accountId": 1,
  "categoryId": 1,
  "occurredAt": "2026-12-10T18:29:16+08:00",
  "note": "晚餐补记",
  "tags": []
}
```

请求金额使用以元为单位的十进制字符串，快照中的金额使用整数分，因此示例返回 `2550`。发生时间须带时区、精确到秒且不晚于服务器当前时间。重试同一次提交时沿用原幂等键，新账目使用新键。若返回 `409`，应检查幂等键是否被用于不同内容，或重新读取账目版本。
