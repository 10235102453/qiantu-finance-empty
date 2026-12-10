<?php

declare(strict_types=1);

namespace App\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * 账本身份中间件（路由别名：authcheck）。
 *
 * - 实验室环境：从 xauth 接入后的 Laravel 会话或认证用户读取 owneruuid。
 * - 本机运行模式：仅在同时满足 5 项安全前置条件时允许固定本机身份。
 * - 客户端请求中的任意用户字段均不参与账本归属判定。
 */
final class LedgerIdentity
{
    public const REQUEST_ATTRIBUTE = 'ledger_owner_uuid';

    private const LOOPBACK_IPS = ['127.0.0.1', '::1'];
    private const LOCAL_HOSTS = ['127.0.0.1', 'localhost', '::1'];

    /** @var Closure(): string */
    private readonly Closure $sapiResolver;

    /**
     * @param (Closure(): string)|null $sapiResolver
     */
    public function __construct(?Closure $sapiResolver = null)
    {
        $this->sapiResolver = $sapiResolver ?? static fn (): string => PHP_SAPI;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $ownerUuid = $this->resolveOwnerUuid($request);

        if ($ownerUuid === null) {
            return response()->json([
                'message' => '未登录或认证身份已失效，请重新登录后重试',
            ], 401);
        }

        $request->attributes->set(self::REQUEST_ATTRIBUTE, $ownerUuid);

        return $next($request);
    }

    public static function ownerUuid(Request $request): string
    {
        $uuid = $request->attributes->get(self::REQUEST_ATTRIBUTE);
        if (!is_string($uuid) || trim($uuid) === '') {
            abort(401, '未获取到有效认证身份');
        }

        return $uuid;
    }

    public function resolveOwnerUuid(Request $request): ?string
    {
        $sessionUuid = $this->resolveFromSessionOrAuth($request);
        if ($sessionUuid !== null) {
            return $sessionUuid;
        }

        if ($this->isLocalFixedIdentityAllowed($request)) {
            $localUuid = trim((string) config('ledger.local_owner_uuid', '00000000-0000-4000-8000-000000000001'));
            if ($this->isValidOwnerUuid($localUuid)) {
                return $localUuid;
            }
        }

        return null;
    }

    /**
     * 本机固定身份需同时满足 5 项条件（文档 6.1 节）：
     * 1. QIANTU_LOCAL_LEDGER 已开启
     * 2. 运行环境为 local
     * 3. 通过 PHP 内置开发服务器运行（cli-server）
     * 4. 请求来自回环地址（REMOTE_ADDR 与解析 IP 均为回环）
     * 5. 主机名为本机地址（127.0.0.1 / localhost / ::1）
     */
    public function isLocalFixedIdentityAllowed(Request $request): bool
    {
        $localEnabled = filter_var(config('ledger.local_ledger', false), FILTER_VALIDATE_BOOL);
        if (!$localEnabled) {
            return false;
        }

        if (!app()->environment('local')) {
            return false;
        }

        if (($this->sapiResolver)() !== 'cli-server') {
            return false;
        }

        $remoteAddr = trim((string) $request->server('REMOTE_ADDR', ''));
        $clientIp = trim((string) $request->ip());
        if (!in_array($remoteAddr, self::LOOPBACK_IPS, true) || !in_array($clientIp, self::LOOPBACK_IPS, true)) {
            return false;
        }

        $host = strtolower(trim($request->getHost(), " \t\n\r\0\x0B[]"));
        if (!in_array($host, self::LOCAL_HOSTS, true)) {
            return false;
        }

        return true;
    }

    private function resolveFromSessionOrAuth(Request $request): ?string
    {
        $sessionKey = (string) config('ledger.xauth_session_key', 'xauth_user_uuid');

        if ($request->hasSession()) {
            $candidates = [
                $request->session()->get($sessionKey),
                $request->session()->get('xauth.useruuid'),
                $request->session()->get('xauth.uuid'),
            ];

            foreach ($candidates as $candidate) {
                if (is_string($candidate) && $this->isValidOwnerUuid(trim($candidate))) {
                    return trim($candidate);
                }
            }
        }

        $user = Auth::user();
        if (is_object($user)) {
            foreach (['useruuid', 'uuid', 'owneruuid'] as $property) {
                $val = $user->{$property} ?? null;
                if (is_string($val) && $this->isValidOwnerUuid(trim($val))) {
                    return trim($val);
                }
            }
        }

        return null;
    }

    private function isValidOwnerUuid(string $value): bool
    {
        return $value !== ''
            && strlen($value) <= 64
            && preg_match('/^[A-Za-z0-9._-]+$/', $value) === 1;
    }
}
