<?php

declare(strict_types=1);

use App\Http\LedgerController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| 钱途财经（FinTrack）账本 Web 路由
|--------------------------------------------------------------------------
| 所有业务接口均使用同源 Laravel 会话（web 中间件组含会话与 CSRF 校验，失效返回 419），
| 并挂载 authcheck（App\Http\LedgerIdentity）验证已认证用户 UUID。
*/

Route::prefix('v1/ledger')
    ->middleware(['authcheck'])
    ->group(function (): void {
        Route::get('/', [LedgerController::class, 'snapshot'])
            ->name('ledger.snapshot');

        Route::post('/transactions', [LedgerController::class, 'createTransaction'])
            ->name('ledger.transactions.create');

        Route::patch('/transactions/{id}', [LedgerController::class, 'updateTransaction'])
            ->where('id', '[1-9][0-9]*')
            ->name('ledger.transactions.update');

        Route::delete('/transactions/{id}', [LedgerController::class, 'deleteTransaction'])
            ->where('id', '[1-9][0-9]*')
            ->name('ledger.transactions.delete');

        Route::post('/transactions/{id}/restore', [LedgerController::class, 'restoreTransaction'])
            ->where('id', '[1-9][0-9]*')
            ->name('ledger.transactions.restore');

        Route::post('/settings/{kind}', [LedgerController::class, 'createSetting'])
            ->whereIn('kind', ['accounts', 'categories'])
            ->name('ledger.settings.create');

        Route::patch('/settings/{kind}/{id}', [LedgerController::class, 'updateSetting'])
            ->whereIn('kind', ['accounts', 'categories'])
            ->where('id', '[1-9][0-9]*')
            ->name('ledger.settings.update');
    });
