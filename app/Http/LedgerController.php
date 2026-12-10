<?php

declare(strict_types=1);

namespace App\Http;

use App\Exceptions\LedgerHttpException;
use App\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 钱途财经 `/v1/ledger` 接口控制器。
 *
 * 负责请求参数校验、ISO 8601 带时区时间解析与当前时间上限校验、
 * 幂等键/版本参数检查、业务委托以及标准错误响应组装。
 */
final class LedgerController
{
    public function __construct(
        private readonly Ledger $ledger,
    ) {
    }

    /**
     * GET /v1/ledger
     */
    public function snapshot(Request $request): JsonResponse
    {
        try {
            $ownerUuid = LedgerIdentity::ownerUuid($request);
            $afterVersion = $this->parseOptionalNonNegativeInt($request->query('after_version'), 'after_version');

            $result = $this->ledger->getSnapshot($ownerUuid, $afterVersion);

            return response()->json($result, 200);
        } catch (LedgerHttpException $e) {
            return $e->toResponse();
        }
    }

    /**
     * POST /v1/ledger/transactions
     */
    public function createTransaction(Request $request): JsonResponse
    {
        try {
            $ownerUuid = LedgerIdentity::ownerUuid($request);
            $idempotencyKey = $this->validateIdempotencyKey($request);
            $payload = $this->validateTransactionPayload($request, requireVersion: false);

            $result = $this->ledger->createTransaction(
                ownerUuid: $ownerUuid,
                idempotencyKey: $idempotencyKey,
                payload: $payload['data'],
                requestId: $this->extractRequestId($request),
            );

            return response()->json($result, 200);
        } catch (LedgerHttpException $e) {
            return $e->toResponse();
        }
    }

    /**
     * PATCH /v1/ledger/transactions/{id}
     */
    public function updateTransaction(Request $request, string $id): JsonResponse
    {
        try {
            $ownerUuid = LedgerIdentity::ownerUuid($request);
            $transactionId = $this->parsePositiveId($id, 'id');
            $payload = $this->validateTransactionPayload($request, requireVersion: true);

            $result = $this->ledger->updateTransaction(
                ownerUuid: $ownerUuid,
                transactionId: $transactionId,
                expectedVersion: $payload['version'],
                payload: $payload['data'],
                requestId: $this->extractRequestId($request),
            );

            return response()->json($result, 200);
        } catch (LedgerHttpException $e) {
            return $e->toResponse();
        }
    }

    /**
     * DELETE /v1/ledger/transactions/{id}
     */
    public function deleteTransaction(Request $request, string $id): JsonResponse
    {
        try {
            $ownerUuid = LedgerIdentity::ownerUuid($request);
            $transactionId = $this->parsePositiveId($id, 'id');
            $version = $this->validateVersionBody($request);

            $result = $this->ledger->deleteTransaction(
                ownerUuid: $ownerUuid,
                transactionId: $transactionId,
                expectedVersion: $version,
                requestId: $this->extractRequestId($request),
            );

            return response()->json($result, 200);
        } catch (LedgerHttpException $e) {
            return $e->toResponse();
        }
    }

    /**
     * POST /v1/ledger/transactions/{id}/restore
     */
    public function restoreTransaction(Request $request, string $id): JsonResponse
    {
        try {
            $ownerUuid = LedgerIdentity::ownerUuid($request);
            $transactionId = $this->parsePositiveId($id, 'id');
            $version = $this->validateVersionBody($request);

            $result = $this->ledger->restoreTransaction(
                ownerUuid: $ownerUuid,
                transactionId: $transactionId,
                expectedVersion: $version,
                requestId: $this->extractRequestId($request),
            );

            return response()->json($result, 200);
        } catch (LedgerHttpException $e) {
            return $e->toResponse();
        }
    }

    /**
     * POST /v1/ledger/settings/{kind}
     */
    public function createSetting(Request $request, string $kind): JsonResponse
    {
        try {
            $ownerUuid = LedgerIdentity::ownerUuid($request);
            $requestId = $this->extractRequestId($request);

            $result = match ($kind) {
                'accounts' => $this->ledger->createAccount(
                    $ownerUuid,
                    $this->validateAccountPayload($request, isUpdate: false),
                    $requestId,
                ),
                'categories' => $this->ledger->createCategory(
                    $ownerUuid,
                    $this->validateCategoryPayload($request, isUpdate: false),
                    $requestId,
                ),
                default => throw new LedgerHttpException(404, '不支持的配置类型'),
            };

            return response()->json($result, 200);
        } catch (LedgerHttpException $e) {
            return $e->toResponse();
        }
    }

    /**
     * PATCH /v1/ledger/settings/{kind}/{id}
     */
    public function updateSetting(Request $request, string $kind, string $id): JsonResponse
    {
        try {
            $ownerUuid = LedgerIdentity::ownerUuid($request);
            $objectId = $this->parsePositiveId($id, 'id');
            $requestId = $this->extractRequestId($request);

            $result = match ($kind) {
                'accounts' => $this->ledger->updateAccount(
                    $ownerUuid,
                    $objectId,
                    $this->validateAccountPayload($request, isUpdate: true),
                    $requestId,
                ),
                'categories' => $this->ledger->updateCategory(
                    $ownerUuid,
                    $objectId,
                    $this->validateCategoryPayload($request, isUpdate: true),
                    $requestId,
                ),
                default => throw new LedgerHttpException(404, '不支持的配置类型'),
            };

            return response()->json($result, 200);
        } catch (LedgerHttpException $e) {
            return $e->toResponse();
        }
    }

    private function validateIdempotencyKey(Request $request): string
    {
        $raw = $request->header('Idempotency-Key');
        if (!is_string($raw) || preg_match('/^[A-Za-z0-9-]{16,80}$/', $raw) !== 1) {
            throw new LedgerHttpException(422, 'Idempotency-Key 请求头无效', [
                'idempotencyKey' => ['Idempotency-Key 必填，须为 16 至 80 位英文字母、数字或连字符'],
            ]);
        }

        return $raw;
    }

    /**
     * @return array{
     *   data: array{
     *     direction: string,
     *     amount: string,
     *     accountId: int,
     *     categoryId: int,
     *     occurredTime: int,
     *     note: string,
     *     tags: list<string>
     *   },
     *   version: int
     * }
     */
    private function validateTransactionPayload(Request $request, bool $requireVersion): array
    {
        $input = $this->jsonBody($request);
        $errors = [];

        // direction
        $direction = $input['direction'] ?? null;
        if (!is_string($direction) || !in_array($direction, ['income', 'expense'], true)) {
            $errors['direction'] = ['direction 必填，仅支持 income 或 expense'];
        }

        // amount
        $rawAmount = $input['amount'] ?? null;
        $normalizedAmount = null;
        if (!is_string($rawAmount)) {
            $errors['amount'] = ['amount 必填，须为正数十进制字符串（整数最多 8 位，小数最多 2 位）'];
        } else {
            $normalizedAmount = Ledger::normalizeDecimal($rawAmount, allowNegative: false);
            if ($normalizedAmount === null) {
                $errors['amount'] = ['amount 须为大于 0 的十进制字符串，整数部分最多 8 位，小数部分最多 2 位'];
            }
        }

        // accountId & categoryId
        $accountId = $this->parsePositiveIntField($input['accountId'] ?? null);
        if ($accountId === null) {
            $errors['accountId'] = ['accountId 必填，须为正整数标识'];
        }

        $categoryId = $this->parsePositiveIntField($input['categoryId'] ?? null);
        if ($categoryId === null) {
            $errors['categoryId'] = ['categoryId 必填，须为正整数标识'];
        }

        // occurredAt
        $rawOccurredAt = $input['occurredAt'] ?? null;
        $occurredTime = null;
        if (!is_string($rawOccurredAt)) {
            $errors['occurredAt'] = ['occurredAt 必填，须为精确到秒且带时区的 ISO 8601 字符串'];
        } else {
            $occurredTime = Ledger::parseIso8601ToEpoch($rawOccurredAt);
            if ($occurredTime === null) {
                $errors['occurredAt'] = ['occurredAt 格式无效，须精确到秒并携带时区偏移或 Z'];
            } elseif ($occurredTime > $this->ledger->now()) {
                $errors['occurredAt'] = ['发生时间不得晚于服务端当前时间'];
            }
        }

        // note
        $rawNote = $input['note'] ?? null;
        $note = '';
        if ($rawNote !== null) {
            if (!is_string($rawNote)) {
                $errors['note'] = ['note 必须为字符串或空'];
            } elseif (mb_strlen($rawNote, 'UTF-8') > 200) {
                $errors['note'] = ['note 最多 200 个字符'];
            } else {
                $note = $rawNote;
            }
        }

        // tags（必须提供数组，可为空，最多 10 项，每项最多 40 字符，写入前去重）
        $tags = [];
        if (!array_key_exists('tags', $input) || !is_array($input['tags']) || !array_is_list($input['tags'])) {
            $errors['tags'] = ['tags 必须提供字符串数组（可为空数组）'];
        } elseif (count($input['tags']) > 10) {
            $errors['tags'] = ['tags 最多包含 10 项'];
        } else {
            $seen = [];
            foreach ($input['tags'] as $tag) {
                if (!is_string($tag)) {
                    $errors['tags'] = ['tags 中每一项都必须为字符串'];
                    break;
                }
                $trimmed = trim($tag);
                if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > 40) {
                    $errors['tags'] = ['每个标签不能为空且最多 40 个字符'];
                    break;
                }
                if (!isset($seen[$trimmed])) {
                    $seen[$trimmed] = true;
                    $tags[] = $trimmed;
                }
            }
        }

        // version（编辑时必填正整数）
        $version = 0;
        if ($requireVersion) {
            $parsedVersion = $this->parseStrictPositiveInt($input['version'] ?? null);
            if ($parsedVersion === null) {
                $errors['version'] = ['version 必填，须为正整数'];
            } else {
                $version = $parsedVersion;
            }
        }

        if ($errors !== []) {
            throw new LedgerHttpException(422, '账目字段校验失败', $errors);
        }

        return [
            'data' => [
                'direction' => (string) $direction,
                'amount' => (string) $normalizedAmount,
                'accountId' => (int) $accountId,
                'categoryId' => (int) $categoryId,
                'occurredTime' => (int) $occurredTime,
                'note' => $note,
                'tags' => $tags,
            ],
            'version' => $version,
        ];
    }

    private function validateVersionBody(Request $request): int
    {
        $input = $this->jsonBody($request);
        $version = $this->parseStrictPositiveInt($input['version'] ?? null);
        if ($version === null) {
            throw new LedgerHttpException(422, '账目版本号校验失败', [
                'version' => ['version 必填，须为正整数'],
            ]);
        }

        return $version;
    }

    /**
     * @return array{name: string, type: string, initialBalance: string, enabled: bool, icon: ?string}
     */
    private function validateAccountPayload(Request $request, bool $isUpdate): array
    {
        $input = $this->jsonBody($request);
        $errors = [];

        $rawName = $input['name'] ?? null;
        $name = '';
        if (!is_string($rawName) || trim($rawName) === '') {
            $errors['name'] = ['账户名称必填'];
        } elseif (mb_strlen(trim($rawName), 'UTF-8') > 40) {
            $errors['name'] = ['账户名称最多 40 个字符'];
        } else {
            $name = trim($rawName);
        }

        $rawType = $input['type'] ?? null;
        $type = '';
        if (!is_string($rawType) || trim($rawType) === '') {
            $errors['type'] = ['账户类型必填'];
        } elseif (mb_strlen(trim($rawType), 'UTF-8') > 32) {
            $errors['type'] = ['账户类型最多 32 个字符'];
        } else {
            $type = trim($rawType);
        }

        $rawInitialBalance = $input['initialBalance'] ?? null;
        $initialBalance = null;
        if (!is_string($rawInitialBalance)) {
            $errors['initialBalance'] = ['initialBalance 必填，须为十进制字符串（整数最多 8 位，小数最多 2 位，可带负号）'];
        } else {
            $initialBalance = Ledger::normalizeDecimal($rawInitialBalance, allowNegative: true);
            if ($initialBalance === null) {
                $errors['initialBalance'] = ['initialBalance 格式无效，整数部分最多 8 位，小数部分最多 2 位，可带负号'];
            }
        }

        $enabled = $input['enabled'] ?? null;
        if (!is_bool($enabled)) {
            $errors['enabled'] = ['enabled 必填，须为布尔值'];
        }

        $icon = $isUpdate ? null : '';
        if (array_key_exists('icon', $input) && $input['icon'] !== null) {
            if (!is_string($input['icon']) || mb_strlen($input['icon'], 'UTF-8') > 64) {
                $errors['icon'] = ['icon 必须为字符串且最多 64 个字符'];
            } else {
                $icon = trim($input['icon']);
            }
        }

        if ($errors !== []) {
            throw new LedgerHttpException(422, '账户字段校验失败', $errors);
        }

        return [
            'name' => $name,
            'type' => $type,
            'initialBalance' => (string) $initialBalance,
            'enabled' => (bool) $enabled,
            'icon' => $icon,
        ];
    }

    /**
     * @return array{name: string, direction: string, enabled: bool, icon: ?string, sortOrder: ?int}
     */
    private function validateCategoryPayload(Request $request, bool $isUpdate): array
    {
        $input = $this->jsonBody($request);
        $errors = [];

        $rawName = $input['name'] ?? null;
        $name = '';
        if (!is_string($rawName) || trim($rawName) === '') {
            $errors['name'] = ['分类名称必填'];
        } elseif (mb_strlen(trim($rawName), 'UTF-8') > 40) {
            $errors['name'] = ['分类名称最多 40 个字符'];
        } else {
            $name = trim($rawName);
        }

        $direction = $input['direction'] ?? null;
        if (!is_string($direction) || !in_array($direction, ['income', 'expense'], true)) {
            $errors['direction'] = ['direction 必填，仅支持 income 或 expense'];
        }

        $enabled = $input['enabled'] ?? null;
        if (!is_bool($enabled)) {
            $errors['enabled'] = ['enabled 必填，须为布尔值'];
        }

        $icon = $isUpdate ? null : '';
        if (array_key_exists('icon', $input) && $input['icon'] !== null) {
            if (!is_string($input['icon']) || mb_strlen($input['icon'], 'UTF-8') > 64) {
                $errors['icon'] = ['icon 必须为字符串且最多 64 个字符'];
            } else {
                $icon = trim($input['icon']);
            }
        }

        $sortOrder = null;
        if (array_key_exists('sortOrder', $input) && $input['sortOrder'] !== null) {
            if (!is_int($input['sortOrder']) || $input['sortOrder'] < 0) {
                $errors['sortOrder'] = ['sortOrder 须为非负整数'];
            } else {
                $sortOrder = $input['sortOrder'];
            }
        }

        if ($errors !== []) {
            throw new LedgerHttpException(422, '分类字段校验失败', $errors);
        }

        return [
            'name' => $name,
            'direction' => (string) $direction,
            'enabled' => (bool) $enabled,
            'icon' => $icon,
            'sortOrder' => $sortOrder,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(Request $request): array
    {
        $raw = $request->getContent();
        if (trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                throw new LedgerHttpException(422, '请求体必须为合法 JSON 对象');
            }

            return $decoded;
        }

        return $request->all();
    }

    private function parseOptionalNonNegativeInt(mixed $value, string $field): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/', $value) === 1) {
            return (int) $value;
        }

        throw new LedgerHttpException(422, "{$field} 须为非负整数", [
            $field => ["{$field} 须为非负整数"],
        ]);
    }

    private function parsePositiveId(string $value, string $field): int
    {
        if (preg_match('/^[1-9][0-9]*$/', $value) !== 1) {
            throw new LedgerHttpException(404, '对象标识无效');
        }

        return (int) $value;
    }

    private function parsePositiveIntField(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^[1-9][0-9]*$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    private function parseStrictPositiveInt(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^[1-9][0-9]*$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    private function extractRequestId(Request $request): ?string
    {
        $reqId = $request->header('X-Request-Id');
        if (!is_string($reqId) || trim($reqId) === '') {
            return null;
        }

        return substr(trim($reqId), 0, 64);
    }
}
