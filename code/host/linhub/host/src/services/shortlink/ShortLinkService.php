<?php

declare(strict_types=1);

namespace linhub\host\services\shortlink;

use linhub\host\services\support\PlatformStore;

/**
 * 短链服务实现（SL-1 ~ SL-8）。
 *
 * 存储于 lg_mgt_short_link（一行一条短链）与 lg_mgt_short_link_setting（key/value 设置）。
 * 短码为 10 位小写字母+数字，剔除 0/o/1/l/i 等易混字符；平台路由 url_case_sensitive=false，
 * 解析时统一转小写。
 *
 * 无参构造（自读 env 建 PlatformStore），满足 ServiceInjector 的 app->make()；
 * 归属按调用链回溯 plugins/<short> 判定，宿主管控入口传 asAdmin=true 跨包操作。
 */
final class ShortLinkService implements ShortLink
{
    /** 短码字符集：小写字母去 o/l/i + 数字去 0/1。 */
    public const CODE_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    /** 短码长度。 */
    public const CODE_LENGTH = 10;

    /** 允许的请求方法（顺序固定）。 */
    public const ALLOWED_METHODS = ['GET', 'POST', 'PUT'];

    /** 跳转目标类型。 */
    public const TARGET_TYPES = ['path', 'url'];

    /** 短链状态（deleted 为软删除）。 */
    public const STATUSES = ['active', 'inactive', 'deleted'];

    /** 外部域名白名单设置键。 */
    public const SETTING_ALLOWED_DOMAINS = 'allowed_domains';

    /** 单条目标最大长度。 */
    public const MAX_TARGET_LENGTH = 1000;

    /** 短码冲突重试次数。 */
    private const CODE_RETRY = 5;

    private PlatformStore $store;

    public function __construct(?PlatformStore $store = null)
    {
        $this->store = $store ?? new PlatformStore();
        $this->store->ensureShortLinkTables();
    }

    public function create(string $target, array $options = [], ?string $package = null): array
    {
        $targetType = $this->resolveTargetType($target, (string) ($options['targetType'] ?? $options['target_type'] ?? ''));
        $target = $this->assertTarget($targetType, $target);
        $methods = $this->normalizeMethods($options['methods'] ?? ['GET']);
        $passQuery = !empty($options['passQuery'] ?? $options['pass_query'] ?? false) ? 1 : 0;
        $title = $this->assertText((string) ($options['title'] ?? ''), 255, '名称');
        $remark = $this->assertText((string) ($options['remark'] ?? ''), 500, '备注');
        $status = (string) ($options['status'] ?? 'active');
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new \InvalidArgumentException('状态只支持 active / inactive');
        }
        $expiresAt = $this->normalizeExpiresAt($options['expiresAt'] ?? $options['expires_at'] ?? '');
        $owner = $this->resolveOwner($package);
        $statusCode = $this->statusCodeFor($methods);
        $now = date('c');

        $code = '';
        for ($attempt = 0; $attempt < self::CODE_RETRY; $attempt++) {
            $code = $this->generateCode();
            try {
                $this->store->db()->exec(
                    'INSERT INTO ' . PlatformStore::SHORT_LINK_TABLE
                    . ' (code, title, target_type, target, status_code, methods, pass_query, status, owner_pkg, remark, expires_at, hit_count, last_hit_at, created_at, updated_at) VALUES ('
                    . $this->store->quote($code) . ', '
                    . $this->store->quote($title) . ', '
                    . $this->store->quote($targetType) . ', '
                    . $this->store->quote($target) . ', '
                    . $statusCode . ', '
                    . $this->store->quote(implode(',', $methods)) . ', '
                    . $passQuery . ', '
                    . $this->store->quote($status) . ', '
                    . $this->store->quote($owner) . ', '
                    . $this->store->quote($remark) . ', '
                    . $this->store->quote($expiresAt) . ', '
                    . '0, '
                    . "'', "
                    . $this->store->quote($now) . ', '
                    . $this->store->quote($now) . ')'
                );
                return $this->decorate((array) $this->rowByCode($code));
            } catch (\Throwable $e) {
                if ($this->isDuplicateError($e)) {
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('短码生成失败（连续冲突），请重试');
    }

    public function update(string $code, array $data, bool $asAdmin = false): array
    {
        $row = $this->requireRow($code);
        $this->assertWritable($row, $asAdmin);

        $targetType = $this->resolveTargetType(
            (string) ($data['target'] ?? $row['target']),
            (string) ($data['targetType'] ?? $data['target_type'] ?? $row['target_type'])
        );
        $target = $this->assertTarget($targetType, (string) ($data['target'] ?? $row['target']));
        $methods = array_key_exists('methods', $data)
            ? $this->normalizeMethods($data['methods'])
            : $this->splitMethods((string) $row['methods']);
        $passQuery = array_key_exists('passQuery', $data) || array_key_exists('pass_query', $data)
            ? (!empty($data['passQuery'] ?? $data['pass_query']) ? 1 : 0)
            : (int) $row['pass_query'];
        $title = array_key_exists('title', $data)
            ? $this->assertText((string) $data['title'], 255, '名称')
            : (string) $row['title'];
        $remark = array_key_exists('remark', $data)
            ? $this->assertText((string) $data['remark'], 500, '备注')
            : (string) $row['remark'];
        $status = array_key_exists('status', $data) ? (string) $data['status'] : (string) $row['status'];
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new \InvalidArgumentException('状态只支持 active / inactive');
        }
        $expiresAt = (string) $row['expires_at'];
        if (array_key_exists('expiresAt', $data) || array_key_exists('expires_at', $data)) {
            $raw = trim((string) ($data['expiresAt'] ?? $data['expires_at']));
            $oldTs = $expiresAt !== '' ? strtotime($expiresAt) : false;
            $newTs = $raw !== '' ? strtotime($raw) : false;
            // 未改动（含已过期短链只改其他字段）时保留原值，不做「必须晚于当前」校验
            if (!($oldTs !== false && $newTs !== false && $oldTs === $newTs)) {
                $expiresAt = $this->normalizeExpiresAt($raw);
            }
        }

        $this->store->db()->exec(
            'UPDATE ' . PlatformStore::SHORT_LINK_TABLE . ' SET '
            . 'title=' . $this->store->quote($title) . ', '
            . 'target_type=' . $this->store->quote($targetType) . ', '
            . 'target=' . $this->store->quote($target) . ', '
            . 'status_code=' . $this->statusCodeFor($methods) . ', '
            . 'methods=' . $this->store->quote(implode(',', $methods)) . ', '
            . 'pass_query=' . $passQuery . ', '
            . 'status=' . $this->store->quote($status) . ', '
            . 'remark=' . $this->store->quote($remark) . ', '
            . 'expires_at=' . $this->store->quote($expiresAt) . ', '
            . 'updated_at=' . $this->store->quote(date('c'))
            . ' WHERE id=' . (int) $row['id']
        );

        return $this->decorate((array) $this->rowByCode((string) $row['code']));
    }

    public function remove(string $code, bool $asAdmin = false): bool
    {
        $row = $this->rowByCode($code);
        if ($row === null) {
            return false;
        }
        $this->assertWritable($row, $asAdmin);
        if ((string) $row['status'] === 'deleted') {
            return false;
        }
        $this->store->db()->exec(
            'UPDATE ' . PlatformStore::SHORT_LINK_TABLE
            . ' SET status=' . $this->store->quote('deleted') . ', updated_at=' . $this->store->quote(date('c'))
            . ' WHERE id=' . (int) $row['id']
        );
        return true;
    }

    public function get(string $code, bool $asAdmin = false): ?array
    {
        $row = $this->rowByCode($code);
        if ($row === null) {
            return null;
        }
        $this->assertWritable($row, $asAdmin);
        return $this->decorate($row);
    }

    public function list(array $filter = [], int $page = 1, int $size = 20, bool $asAdmin = false): array
    {
        $where = [];
        $status = trim((string) ($filter['status'] ?? ''));
        if ($status !== '') {
            if (!in_array($status, self::STATUSES, true)) {
                throw new \InvalidArgumentException('状态过滤只支持 active / inactive / deleted');
            }
            $where[] = 'status=' . $this->store->quote($status);
        } else {
            $where[] = "status != 'deleted'";
        }
        $targetType = trim((string) ($filter['target_type'] ?? ''));
        if ($targetType !== '') {
            if (!in_array($targetType, self::TARGET_TYPES, true)) {
                throw new \InvalidArgumentException('目标类型过滤只支持 path / url');
            }
            $where[] = 'target_type=' . $this->store->quote($targetType);
        }
        if (($filter['keyword'] ?? '') !== '') {
            $kw = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $filter['keyword'])) . '%';
            $where[] = '(code LIKE ' . $this->store->quote($kw)
                . ' OR title LIKE ' . $this->store->quote($kw)
                . ' OR target LIKE ' . $this->store->quote($kw) . ')';
        }
        $expired = trim((string) ($filter['expired'] ?? ''));
        if ($expired === 'yes') {
            $where[] = "expires_at != '' AND expires_at <= " . $this->store->quote(date('c'));
        } elseif ($expired === 'no') {
            $where[] = "(expires_at = '' OR expires_at > " . $this->store->quote(date('c')) . ')';
        }
        if (!$asAdmin) {
            $where[] = 'owner_pkg=' . $this->store->quote($this->resolveOwner(null));
        }
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $page = max(1, $page);
        $size = max(1, min(200, $size));
        $totalRows = $this->store->db()->query(
            'SELECT COUNT(*) AS c FROM ' . PlatformStore::SHORT_LINK_TABLE . $whereSql
        );
        $total = (int) ($totalRows[0]['c'] ?? 0);
        $rows = $this->store->db()->query(
            'SELECT * FROM ' . PlatformStore::SHORT_LINK_TABLE . $whereSql
            . ' ORDER BY id DESC LIMIT ' . $size . ' OFFSET ' . (($page - 1) * $size)
        );

        return [
            'total' => $total,
            'page'  => $page,
            'size'  => $size,
            'items' => array_map(fn (array $r): array => $this->decorate($r), $rows),
        ];
    }

    public function resolve(string $code, string $method = 'GET', array $query = []): array
    {
        $code = strtolower(trim($code));
        if ($code === '' || !preg_match('/^[a-z0-9]{4,32}$/', $code)) {
            throw new ShortLinkNotFound('短链不存在');
        }
        $row = $this->rowByCode($code);
        if ($row === null || (string) $row['status'] === 'deleted') {
            throw new ShortLinkNotFound('短链不存在');
        }
        if ((string) $row['status'] !== 'active') {
            throw new ShortLinkDenied('该短链已停用');
        }
        $expiresAt = (string) ($row['expires_at'] ?? '');
        if ($expiresAt !== '') {
            $ts = strtotime($expiresAt);
            if ($ts !== false && time() >= $ts) {
                throw new ShortLinkExpired('该短链已过有效期');
            }
        }

        $method = strtoupper(trim($method)) ?: 'GET';
        $allowed = $this->splitMethods((string) $row['methods']);
        if (!in_array($method, $allowed, true)) {
            throw new ShortLinkMethodNotAllowed($allowed);
        }

        $targetType = (string) $row['target_type'];
        // 解析时复验目标：白名单可能在创建后收紧
        $location = $this->assertTarget($targetType, (string) $row['target']);
        $passQuery = (int) $row['pass_query'] === 1;
        if ($passQuery && $query !== []) {
            $location = $this->mergeQuery($location, $query);
        }

        $this->bumpHit((int) $row['id']);
        return [
            'code'        => $code,
            'location'    => $location,
            'status'      => $method === 'GET' ? 302 : 307,
            'target_type' => $targetType,
            'pass_query'  => $passQuery,
        ];
    }

    public function stats(): array
    {
        $now = $this->store->quote(date('c'));
        $total = $this->scalar("SELECT COUNT(*) AS c FROM " . PlatformStore::SHORT_LINK_TABLE . " WHERE status != 'deleted'");
        $active = $this->scalar(
            "SELECT COUNT(*) AS c FROM " . PlatformStore::SHORT_LINK_TABLE
            . " WHERE status='active' AND (expires_at='' OR expires_at > {$now})"
        );
        $inactive = $this->scalar("SELECT COUNT(*) AS c FROM " . PlatformStore::SHORT_LINK_TABLE . " WHERE status='inactive'");
        $expired = $this->scalar(
            "SELECT COUNT(*) AS c FROM " . PlatformStore::SHORT_LINK_TABLE
            . " WHERE status != 'deleted' AND expires_at != '' AND expires_at <= {$now}"
        );
        $hits = $this->scalar("SELECT COALESCE(SUM(hit_count), 0) AS c FROM " . PlatformStore::SHORT_LINK_TABLE . " WHERE status != 'deleted'");
        return [
            'total'    => $total,
            'active'   => $active,
            'inactive' => $inactive,
            'expired'  => $expired,
            'hits'     => $hits,
        ];
    }

    public function settings(): array
    {
        $list = $this->allowedDomains();
        return [
            'allowed_domains'      => $list,
            'allowed_domains_text' => implode("\n", $list),
        ];
    }

    public function saveSettings(array $data, bool $asAdmin = false): array
    {
        // 外部域名白名单是平台级安全配置：功能包不可自行放开
        if (!$asAdmin && $this->callerFromTrace() !== '') {
            throw new ShortLinkDenied('外部域名白名单是平台级配置，仅宿主/超管可修改');
        }
        $raw = $data['allowed_domains'] ?? [];
        if (is_string($raw)) {
            $raw = preg_split('/[\s,，]+/u', $raw) ?: [];
        }
        $clean = [];
        foreach ((array) $raw as $item) {
            $item = strtolower(trim((string) $item));
            if ($item === '') {
                continue;
            }
            $item = preg_replace('#^https?://#i', '', $item) ?? $item;
            $item = rtrim($item, '/');
            if ($item === '') {
                continue;
            }
            if (str_contains($item, '/') || str_contains($item, ':') || str_contains($item, '?')) {
                throw new \InvalidArgumentException('白名单只填域名（不含协议、端口、路径）：' . $item);
            }
            if (!preg_match('/^(\*\.)?[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)*$/', $item)) {
                throw new \InvalidArgumentException('域名格式不合法：' . $item);
            }
            $clean[$item] = true;
        }
        $list = array_keys($clean);
        sort($list);
        $this->setSetting(
            self::SETTING_ALLOWED_DOMAINS,
            json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]'
        );
        return $this->settings();
    }

    /* ── 内部：目标与方法校验 ── */

    private function resolveTargetType(string $target, string $explicit): string
    {
        $explicit = strtolower(trim($explicit));
        if ($explicit === '') {
            return preg_match('#^https?://#i', trim($target)) ? 'url' : 'path';
        }
        if (!in_array($explicit, self::TARGET_TYPES, true)) {
            throw new \InvalidArgumentException('目标类型只支持 path / url');
        }
        return $explicit;
    }

    private function assertTarget(string $type, string $target): string
    {
        $target = trim($target);
        if ($target === '') {
            throw new \InvalidArgumentException('跳转目标不能为空');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $target)) {
            throw new \InvalidArgumentException('跳转目标不能包含控制字符');
        }
        if (mb_strlen($target) > self::MAX_TARGET_LENGTH) {
            throw new \InvalidArgumentException('跳转目标不能超过 ' . self::MAX_TARGET_LENGTH . ' 字符');
        }

        if ($type === 'url') {
            $parts = parse_url($target);
            if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
                throw new \InvalidArgumentException('外部跳转目标必须是完整的 http/https 地址');
            }
            $scheme = strtolower((string) $parts['scheme']);
            if (!in_array($scheme, ['http', 'https'], true)) {
                throw new \InvalidArgumentException('外部跳转目标只支持 http / https');
            }
            $host = strtolower((string) $parts['host']);
            if (!$this->hostAllowed($host)) {
                throw new ShortLinkDenied('外部域名 ' . $host . ' 未在白名单内（白名单为空时全部拒绝）');
            }
            return $target;
        }

        if (str_starts_with($target, '//')) {
            throw new \InvalidArgumentException('站内路径不能以 // 开头（禁止协议相对地址）');
        }
        if (!str_starts_with($target, '/')) {
            throw new \InvalidArgumentException('站内路径必须以 / 开头');
        }
        if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.\-]*:#', $target)) {
            throw new \InvalidArgumentException('站内路径不能包含协议前缀，外部地址请选择 url 类型');
        }
        return $target;
    }

    /** @return list<string> */
    private function normalizeMethods(mixed $methods): array
    {
        if (is_string($methods)) {
            $methods = preg_split('/[\s,，]+/u', $methods) ?: [];
        }
        if (!is_array($methods)) {
            throw new \InvalidArgumentException('methods 必须是数组或逗号分隔字符串');
        }
        $picked = [];
        foreach ($methods as $m) {
            $m = strtoupper(trim((string) $m));
            if ($m === '') {
                continue;
            }
            if (!in_array($m, self::ALLOWED_METHODS, true)) {
                throw new \InvalidArgumentException('只支持 GET / POST / PUT，收到：' . $m);
            }
            $picked[$m] = true;
        }
        if ($picked === []) {
            throw new \InvalidArgumentException('至少允许一种请求方法');
        }
        return array_values(array_filter(
            self::ALLOWED_METHODS,
            static fn (string $m): bool => isset($picked[$m])
        ));
    }

    /** @return list<string> */
    private function splitMethods(string $stored): array
    {
        $out = [];
        foreach (explode(',', $stored) as $m) {
            $m = strtoupper(trim($m));
            if ($m !== '') {
                $out[] = $m;
            }
        }
        return $out === [] ? ['GET'] : $out;
    }

    /** GET 走 302；含非 GET 方法时统一 307（保留方法与请求体）。 */
    private function statusCodeFor(array $methods): int
    {
        foreach ($methods as $m) {
            if ($m !== 'GET') {
                return 307;
            }
        }
        return 302;
    }

    private function normalizeExpiresAt(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        $ts = strtotime($value);
        if ($ts === false) {
            throw new \InvalidArgumentException('有效期格式无法解析：' . $value);
        }
        if ($ts <= time()) {
            throw new \InvalidArgumentException('有效期必须晚于当前时间');
        }
        return date('c', $ts);
    }

    private function assertText(string $value, int $max, string $label): string
    {
        $value = trim($value);
        if (mb_strlen($value) > $max) {
            throw new \InvalidArgumentException($label . '不能超过 ' . $max . ' 字符');
        }
        return $value;
    }

    private function resolveOwner(?string $package): string
    {
        if ($package !== null && trim($package) !== '') {
            $pkg = trim($package);
            if (!preg_match('/^[A-Za-z0-9_.\-]+$/', $pkg)) {
                throw new \InvalidArgumentException('功能包短名不合法：' . $pkg);
            }
            return $pkg;
        }
        $caller = $this->callerFromTrace();
        return $caller !== '' ? $caller : 'host';
    }

    /* ── 内部：数据访问 ── */

    private function rowByCode(string $code): ?array
    {
        $rows = $this->store->db()->query(
            'SELECT * FROM ' . PlatformStore::SHORT_LINK_TABLE
            . ' WHERE code=' . $this->store->quote(strtolower(trim($code))) . ' LIMIT 1'
        );
        return isset($rows[0]) && is_array($rows[0]) ? $rows[0] : null;
    }

    private function requireRow(string $code): array
    {
        $row = $this->rowByCode($code);
        if ($row === null || (string) $row['status'] === 'deleted') {
            throw new ShortLinkNotFound('短链不存在：' . $code);
        }
        return $row;
    }

    private function assertWritable(array $row, bool $asAdmin): void
    {
        if ($asAdmin) {
            return;
        }
        if ((string) $row['owner_pkg'] !== $this->resolveOwner(null)) {
            throw new ShortLinkDenied('只有短链归属方或超管可操作该短链');
        }
    }

    private function decorate(array $row): array
    {
        $row['methods'] = $this->splitMethods((string) ($row['methods'] ?? 'GET'));
        $row['pass_query'] = (int) ($row['pass_query'] ?? 0) === 1;
        $row['status_code'] = (int) ($row['status_code'] ?? 302);
        $row['hit_count'] = (int) ($row['hit_count'] ?? 0);
        $row['short_url'] = '/s/' . (string) ($row['code'] ?? '');
        $expiresAt = (string) ($row['expires_at'] ?? '');
        $row['is_expired'] = $expiresAt !== ''
            && ($ts = strtotime($expiresAt)) !== false
            && time() >= $ts;
        return $row;
    }

    private function scalar(string $sql): int
    {
        $rows = $this->store->db()->query($sql);
        return (int) ($rows[0]['c'] ?? 0);
    }

    /** 命中统计：主表自增计数，失败不阻断跳转。 */
    private function bumpHit(int $id): void
    {
        try {
            $this->store->db()->exec(
                'UPDATE ' . PlatformStore::SHORT_LINK_TABLE
                . ' SET hit_count=hit_count+1, last_hit_at=' . $this->store->quote(date('c'))
                . ' WHERE id=' . $id
            );
        } catch (\Throwable) {
        }
    }

    private function generateCode(): string
    {
        $alphabet = self::CODE_ALPHABET;
        $max = strlen($alphabet) - 1;
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= $alphabet[random_int(0, $max)];
        }
        return $code;
    }

    private function isDuplicateError(\Throwable $e): bool
    {
        $message = strtolower($e->getMessage());
        return str_contains($message, 'duplicate')
            || str_contains($message, 'unique')
            || str_contains($message, 'constraint');
    }

    /* ── 内部：设置读写与白名单 ── */

    /** @return list<string> */
    private function allowedDomains(): array
    {
        $raw = $this->getSetting(self::SETTING_ALLOWED_DOMAINS, '[]');
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $item) {
            $item = strtolower(trim((string) $item));
            if ($item !== '') {
                $out[] = $item;
            }
        }
        return array_values(array_unique($out));
    }

    private function getSetting(string $key, string $default = ''): string
    {
        $rows = $this->store->db()->query(
            'SELECT setting_value FROM ' . PlatformStore::SHORT_LINK_SETTING_TABLE
            . ' WHERE setting_key=' . $this->store->quote($key) . ' LIMIT 1'
        );
        return isset($rows[0]['setting_value']) ? (string) $rows[0]['setting_value'] : $default;
    }

    private function setSetting(string $key, string $value): void
    {
        $now = date('c');
        $existing = $this->store->db()->query(
            'SELECT id FROM ' . PlatformStore::SHORT_LINK_SETTING_TABLE
            . ' WHERE setting_key=' . $this->store->quote($key) . ' LIMIT 1'
        );
        if (isset($existing[0]['id'])) {
            $this->store->db()->exec(
                'UPDATE ' . PlatformStore::SHORT_LINK_SETTING_TABLE
                . ' SET setting_value=' . $this->store->quote($value)
                . ', updated_at=' . $this->store->quote($now)
                . ' WHERE id=' . (int) $existing[0]['id']
            );
            return;
        }
        $this->store->db()->exec(
            'INSERT INTO ' . PlatformStore::SHORT_LINK_SETTING_TABLE
            . ' (setting_key, setting_value, updated_at) VALUES ('
            . $this->store->quote($key) . ', '
            . $this->store->quote($value) . ', '
            . $this->store->quote($now) . ')'
        );
    }

    private function hostAllowed(string $host): bool
    {
        $host = strtolower(trim($host));
        foreach ($this->allowedDomains() as $rule) {
            if (str_starts_with($rule, '*.')) {
                $suffix = substr($rule, 1); // .example.com
                if ($host !== ltrim($suffix, '.') && str_ends_with($host, $suffix)) {
                    return true;
                }
                continue;
            }
            if ($host === $rule) {
                return true;
            }
        }
        return false;
    }

    /**
     * 把请求 query 合并到跳转目标：保留目标原有参数，同名以请求参数为准；
     * 保留 #fragment。
     */
    private function mergeQuery(string $target, array $query): string
    {
        $fragment = '';
        $hashPos = strpos($target, '#');
        if ($hashPos !== false) {
            $fragment = substr($target, $hashPos);
            $target = substr($target, 0, $hashPos);
        }
        $parts = explode('?', $target, 2);
        $base = $parts[0];
        $existing = [];
        if (isset($parts[1]) && $parts[1] !== '') {
            parse_str($parts[1], $existing);
        }
        $merged = array_merge($existing, $query);
        return $base . '?' . http_build_query($merged, '', '&', PHP_QUERY_RFC3986) . $fragment;
    }

    /** 调用方功能包短名（调试回溯定位 plugins/<short>，与 RecycleBin/Dictionary 同法）。 */
    private function callerFromTrace(): string
    {
        $root = rtrim(str_replace('\\', '/', dirname(__DIR__, 6) . '/plugins'), '/') . '/';
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = str_replace('\\', '/', (string) ($frame['file'] ?? ''));
            if ($file === '' || strpos($file, $root) !== 0) {
                continue;
            }
            $short = explode('/', substr($file, strlen($root)), 2)[0];
            if ($short !== '' && preg_match('/^[A-Za-z0-9_.\-]+$/', $short)) {
                return $short;
            }
        }
        return '';
    }
}
