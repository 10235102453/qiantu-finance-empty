<?php

declare(strict_types=1);

return [
    // 仅本机运行模式开启；实验室部署必须为 false
    'local_ledger' => filter_var(env('QIANTU_LOCAL_LEDGER', false), FILTER_VALIDATE_BOOL),

    // 本机固定身份对应的默认用户 UUID
    'local_owner_uuid' => env('QIANTU_LOCAL_OWNER_UUID', '00000000-0000-4000-8000-000000000001'),

    // 实验室 xauth 接入后写入 Laravel 会话的用户 UUID 键名
    'xauth_session_key' => env('QIANTU_XAUTH_SESSION_KEY', 'xauth_user_uuid'),

    // 默认账本展示配置
    'default_name' => env('QIANTU_DEFAULT_LEDGER_NAME', '个人账本'),
    'default_currency' => env('QIANTU_DEFAULT_CURRENCY', 'CNY'),
    'timezone' => 'Asia/Shanghai',

    // 软删除恢复窗口（天）
    'restore_window_days' => 30,

    // 快照一致性读取最大尝试次数
    'snapshot_max_attempts' => 3,
];
