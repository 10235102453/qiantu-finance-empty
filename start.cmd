@echo off
setlocal enabledelayedexpansion

REM 钱途财经（FinTrack）本机启动脚本（对应文档 6.1 节）
REM 启动回环地址 127.0.0.1:8765，首次自动执行 php artisan ledger:init

cd /d "%~dp0"

where php >nul 2>nul
if errorlevel 1 (
    echo [ERROR] 未检测到 php 命令，请先安装 PHP 8.3+ 并加入 PATH。
    exit /b 1
)

if not exist ".env" (
    if exist ".env.example" (
        copy /Y ".env.example" ".env" >nul
        echo [INFO] 已根据 .env.example 创建 .env（后续升级请保留原有 .env）。
    )
)

set "APP_ENV=local"
set "QIANTU_LOCAL_LEDGER=true"
set "DB_CONNECTION=sqlite"

echo [INFO] 正在初始化本机环境（密钥、SQLite 迁移、默认账本）...
php artisan ledger:init
if errorlevel 1 (
    echo [ERROR] ledger:init 初始化失败，请检查上述输出。
    exit /b 1
)

echo [INFO] 正在启动钱途财经本机服务：http://127.0.0.1:8765
echo [INFO] 用户数据位置：database\database.sqlite（更新程序前请先停止服务并备份数据库文件）
php artisan serve --host=127.0.0.1 --port=8765

endlocal
