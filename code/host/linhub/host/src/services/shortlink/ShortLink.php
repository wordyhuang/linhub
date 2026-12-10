<?php

declare(strict_types=1);

namespace linhub\host\services\shortlink;

/**
 * 短链服务契约（SL-1 ~ SL-8）。
 *
 * 一条短链把公开入口 /s/{code} 指向一个固定资源：
 *  - targetType=path：站内相对路径（如 /admin/home、/attachment/download?token=xxx）；
 *  - targetType=url ：外部绝对地址（http/https），域名必须命中平台白名单（白名单为空 = 全部拒绝）。
 *
 * 命中入口时按 methods 白名单校验请求方法：GET 走 302、非 GET 走 307（保留方法与请求体）；
 * passQuery=true 时把请求 query 合并到跳转目标（目标原有参数优先保留，同名以请求参数为准）。
 * 到期返回 410，停用 / 无权返回 403，不存在或已删除返回 404，方法不允许返回 405。
 *
 * 归属：功能包创建时 owner_pkg=包短名；宿主/超管创建为 host。非超管只能读写本包短链。
 */
interface ShortLink
{
    /**
     * 创建短链（SL-1）。
     *
     * @param string      $target  跳转目标：站内路径（/ 开头）或外部 http(s) 地址
     * @param array       $options 可选配置：
     *                             title(string)        名称/备注短标题
     *                             targetType(string)   path|url，缺省 path（按 target 形态自动判定）
     *                             methods(array|string) GET/POST/PUT 子集，缺省 ['GET']
     *                             passQuery(bool)      是否透传请求参数，缺省 false
     *                             expiresAt(string)    有效期（任意 strtotime 可解析时间，空=永久）
     *                             status(string)       active|inactive，缺省 active
     *                             remark(string)       备注
     * @param string|null $package 归属功能包短名；null=按调用链回溯，宿主为空时记 host
     * @return array 落库后的完整短链条目（含 code 与 short_url）
     * @throws ShortLinkDenied  外部目标未命中白名单
     * @throws \InvalidArgumentException 参数不合法
     */
    public function create(string $target, array $options = [], ?string $package = null): array;

    /**
     * 更新短链（SL-2）。仅允许字段：title、targetType、target、methods、passQuery、expiresAt、status、remark。
     *
     * @param string $code    短码
     * @param array  $data    待更新字段（键同 create options）
     * @param bool   $asAdmin 超管视角（跨包可写）
     * @return array 更新后的完整条目
     * @throws ShortLinkNotFound 短链不存在或已删除
     * @throws ShortLinkDenied   越权
     */
    public function update(string $code, array $data, bool $asAdmin = false): array;

    /**
     * 软删除短链（SL-3）：status 置 deleted，不再解析，不进入回收站。
     *
     * @return bool 条目不存或已删除返回 false
     */
    public function remove(string $code, bool $asAdmin = false): bool;

    /**
     * 读取单条短链（SL-4）。已软删除条目仍可读到（status=deleted），由调用方自行判断。
     *
     * @return array|null 不存在返回 null
     * @throws ShortLinkDenied 非超管读取他包短链
     */
    public function get(string $code, bool $asAdmin = false): ?array;

    /**
     * 分页检索（SL-5）。
     *
     * 过滤键（下划线）：keyword（code/title/target 模糊）、status（active|inactive|deleted，
     * 缺省不含 deleted）、target_type（path|url）、expired（yes|no）。
     * 非超管仅可见本包短链。
     */
    public function list(array $filter = [], int $page = 1, int $size = 20, bool $asAdmin = false): array;

    /**
     * 解析并记录一次命中（SL-6）。公开入口与包内自检共用。
     *
     * @param string $code   短码（大小写不敏感，内部统一小写）
     * @param string $method 请求方法（GET/POST/PUT/...）
     * @param array  $query  请求 query 参数
     * @return array{code:string,location:string,status:int,target_type:string,pass_query:bool}
     * @throws ShortLinkNotFound           不存在或已软删除
     * @throws ShortLinkExpired            已过有效期
     * @throws ShortLinkMethodNotAllowed   请求方法不在白名单
     * @throws ShortLinkDenied             已停用或外部目标当前不在白名单
     */
    public function resolve(string $code, string $method = 'GET', array $query = []): array;

    /** 用量统计（SL-7）：total/active/inactive/expired/hits。 */
    public function stats(): array;

    /** 服务设置（SL-8）：allowed_domains 数组 + allowed_domains_text 多行文本。 */
    public function settings(): array;

    /**
     * 保存服务设置（SL-8）。外部域名白名单是平台级配置，仅宿主/超管可改。
     *
     * @param array $data allowed_domains（数组或多行/逗号分隔字符串）
     * @param bool  $asAdmin 超管视角（宿主调用可省略）
     * @return array 保存后的 settings 结构
     * @throws ShortLinkDenied 功能包越权修改平台白名单
     */
    public function saveSettings(array $data, bool $asAdmin = false): array;
}
