<?php

declare(strict_types=1);

use App\Ledger;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| 钱途财经（FinTrack）控制台命令
|--------------------------------------------------------------------------
| `php artisan ledger:init` 用于本机首次运行或启动检查：
| 1. 生成缺失的 APP_KEY
| 2. 准备 SQLite 数据库文件并执行迁移
| 3. 初始化本机默认个人账本、默认账户及默认分类
*/

Artisan::command('ledger:init {--owner= : 指定初始化账本的用户 UUID}', function (Ledger $ledger): int {
    $envPath = base_path('.env');
    $envExamplePath = base_path('.env.example');

    if (!is_file($envPath) && is_file($envExamplePath)) {
        copy($envExamplePath, $envPath);
        $this->info('已从 .env.example 生成 .env 配置文件。');
    }

    if (empty(config('app.key'))) {
        $this->info('检测到 APP_KEY 为空，正在生成应用密钥...');
        $this->call('key:generate', ['--force' => true]);
    }

    $connection = (string) config('database.default', 'sqlite');
    if ($connection === 'sqlite') {
        $dbPath = (string) config('database.connections.sqlite.database', database_path('database.sqlite'));
        if ($dbPath !== ':memory:') {
            $dir = dirname($dbPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            if (!is_file($dbPath)) {
                touch($dbPath);
                $this->info("已创建 SQLite 数据库文件: {$dbPath}");
            }
        }
        Config::set('database.connections.sqlite.foreign_key_constraints', true);
        DB::purge('sqlite');
    }

    $this->info('正在执行数据库迁移...');
    $exitCode = $this->call('migrate', ['--force' => true]);
    if ($exitCode !== 0) {
        $this->error('数据库迁移失败。');

        return $exitCode;
    }

    $ownerUuid = (string) ($this->option('owner') ?: config('ledger.local_owner_uuid', '00000000-0000-4000-8000-000000000001'));
    $record = $ledger->ensureLedger($ownerUuid);

    $this->info("默认账本已就绪：id={$record->id}, owneruuid={$record->owneruuid}, version={$record->version}");

    return 0;
})->purpose('本机运行初始化：生成应用密钥、执行 SQLite 迁移并准备默认账本');
