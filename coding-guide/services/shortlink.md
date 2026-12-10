# LinHub 服务接入指南 · shortlink 短链服务 V1.0

> **文档创建时间**：2026-11-16 23:55:00
> **最后修改时间**：2026-11-16 23:55:00
> **当前版本**：V\_1.0
> **适用对象**：功能包（插件）开发者 / 平台服务维护者 / 智能体
> **核心目标**：给出 shortlink 短链服务的契约方法、全部参数、解析语义与状态码，供功能包接入与超管运维对照。
> **文档简略描述**：本文是《08\_平台服务接入指引》的子路由，只讲 shortlink 一个服务：把公开入口 `/s/{code}` 指向固定资源（站内路径或白名单外部 URL），支持方法白名单、参数透传、有效期、启停、软删除与命中统计。

---

## 一、文档大纲

1. 服务速览
2. 接入方式
3. 契约方法速查（含全部参数）
4. 解析语义与状态码
5. 目标与安全边界（白名单）
6. 数据存储、归属与统计
7. 管理端 GUI 与 HTTP 入口
8. 使用要点与避坑

---

## 二、服务速览

| 项 | 值 |
| --- | --- |
| 服务 id | `shortlink` |
| 服务类型 | 托管服务（hosted） |
| 契约接口 | `linhub\host\services\shortlink\ShortLink` |
| 宿主实现 | `linhub\host\services\shortlink\ShortLinkService` |
| 版本 | 1.0.0 |
| 数据表 | `lg_mgt_short_link`（短链）、`lg_mgt_short_link_setting`（设置） |
| 公开入口 | `GET/POST/PUT /s/{code}` |
| 超管入口 | `/admin/ShortLinkAdmin/index` |
| 状态 | 已实现，可注入 |

---

## 三、接入方式

```php
// manifest.php
'services' => ['requires' => ['shortlink'], ...]

use linhub\host\communication\HostServiceApi;

$sl = HostServiceApi::getService($this->app, 'shortlink', 'demo');

// 1) 建一条站内短链（归属自动记为 demo）
$link = $sl->create('/admin/home', [
    'title'    => '工作台首页',
    'methods'  => ['GET'],
]);

// 2) 建一条外部短链（域名须先加入白名单，否则抛 ShortLinkDenied）
$ext = $sl->create('https://example.com/landing', [
    'title'      => '活动落地页',
    'targetType' => 'url',
    'passQuery'  => true,
    'expiresAt'  => '2026-12-31 23:59:59',
]);

// 3) 解析（通常由平台公开入口自动完成，包内自检也可直接调）
$hit = $sl->resolve($link['code'], 'GET', ['from' => 'pkg']);
// => ['code'=>'...', 'location'=>'/admin/home?from=pkg', 'status'=>302,
//     'target_type'=>'path', 'pass_query'=>true]
```

> 注入结果统一套 `RecordingServiceProxy` 调用统计代理，**不要用 `instanceof ShortLinkService` 判断**，按方法消费即可。

---

## 四、契约方法速查（含全部参数）

| 方法 | 签名 | 说明 |
| --- | --- | --- |
| `create` | `create(string $target, array $options = [], ?string $package = null): array` | 创建短链，返回完整条目（含 `code`/`short_url`） |
| `update` | `update(string $code, array $data, bool $asAdmin = false): array` | 更新短链，返回更新后条目 |
| `remove` | `remove(string $code, bool $asAdmin = false): bool` | 软删除（`status=deleted`）；不存在/已删返回 false |
| `get` | `get(string $code, bool $asAdmin = false): ?array` | 读取单条；不存在返回 null；已软删仍可读到 |
| `list` | `list(array $filter = [], int $page = 1, int $size = 20, bool $asAdmin = false): array` | 分页检索，返回 `{total,page,size,items}` |
| `resolve` | `resolve(string $code, string $method = 'GET', array $query = []): array` | 解析跳转并记录命中 |
| `stats` | `stats(): array` | 统计 `{total,active,inactive,expired,hits}` |
| `settings` | `settings(): array` | 读取设置 `{allowed_domains,allowed_domains_text}` |
| `saveSettings` | `saveSettings(array $data, bool $asAdmin = false): array` | 保存外部域名白名单（**仅宿主/超管**，功能包调用抛 `ShortLinkDenied`） |

### 4.1 create 参数

| 参数 | 类型 | 必填 | 默认 | 说明 |
| --- | --- | --- | --- | --- |
| `$target` | string | 是 | — | 站内路径（`/` 开头）或外部地址（http/https） |
| `$options.title` | string | 否 | `''` | 后台识别名称，≤255 字符 |
| `$options.targetType` | string | 否 | 自动判定 | `path` / `url`；不传时按 target 是否 `http(s)://` 自动判定 |
| `$options.methods` | array\|string | 否 | `['GET']` | `GET`/`POST`/`PUT` 子集，数组或逗号分隔字符串 |
| `$options.passQuery` | bool | 否 | `false` | 是否把请求 query 合并到跳转目标 |
| `$options.expiresAt` | string | 否 | `''` | 任意 `strtotime` 可解析时间；空=永久；必须晚于当前时间 |
| `$options.status` | string | 否 | `active` | `active` / `inactive` |
| `$options.remark` | string | 否 | `''` | 备注，≤500 字符 |
| `$package` | string\|null | 否 | 调用链回溯 | 归属功能包短名；宿主调用为空时记 `host` |

### 4.2 update 参数

`$data` 只接受以下键（未传的字段保持不变）：`title`、`targetType`、`target`、`methods`、`passQuery`、`expiresAt`、`status`、`remark`。

- `target` 与 `targetType` 任一变化都会重新校验目标与白名单；
- `expiresAt` 传空串表示改为永久有效；传与当前相同的值不会触发“必须晚于当前时间”校验（便于编辑已过期短链的其他字段）。

### 4.3 list 过滤参数

| 过滤键 | 取值 | 说明 |
| --- | --- | --- |
| `keyword` | string | 模糊匹配 `code` / `title` / `target` |
| `status` | `active`\|`inactive`\|`deleted` | 不传时默认排除 `deleted` |
| `target_type` | `path`\|`url` | 目标类型 |
| `expired` | `yes`\|`no` | 是否已过期 |

非超管视角只返回 `owner_pkg = 调用方包` 的短链；`$asAdmin=true` 跨包可见。

### 4.4 resolve 参数与返回

| 参数 | 类型 | 默认 | 说明 |
| --- | --- | --- | --- |
| `$code` | string | — | 短码，大小写不敏感（内部转小写） |
| `$method` | string | `GET` | 请求方法，必须命中 methods 白名单 |
| `$query` | array | `[]` | 请求 query 参数（passQuery=true 时合并） |

返回结构：

```php
[
    'code'        => 'hvy4v972c7',
    'location'    => '/admin/home?from=pkg', // 最终跳转地址
    'status'      => 302,                     // GET=302；非 GET=307
    'target_type' => 'path',                  // path|url
    'pass_query'  => true,
]
```

---

## 五、解析语义与状态码

| 场景 | 结果 |
| --- | --- |
| GET 命中 | `302 Found`，`Location` 为目标 |
| POST / PUT 命中 | `307 Temporary Redirect`（保留方法与请求体） |
| 短码不存在 / 已软删除 | `404 Not Found` |
| 已过有效期 | `410 Gone` |
| 已停用 | `403 Forbidden` |
| 请求方法不在白名单 | `405 Method Not Allowed`，响应带 `Allow` 头 |
| 外部目标当前不在白名单 | `403 Forbidden` |

- **参数透传**：`passQuery=true` 时把请求 query 合并到目标；目标原有参数保留，同名以**请求参数**为准，`#fragment` 保留。
- **不开放 301**：避免浏览器永久缓存导致短链目标与状态无法调整。
- **命中统计**：每次成功解析 `hit_count + 1` 并写 `last_hit_at`；统计失败不阻断跳转。

---

## 六、目标与安全边界（白名单）

- **站内路径**：必须 `/` 开头；禁止 `//` 开头（协议相对地址）与任何协议前缀（`http:`、`javascript:` 等）。
- **外部地址**：只允许 `http` / `https`，域名必须命中白名单：
  - `example.com` 精确匹配该域名；
  - `*.example.com` 匹配其子域名（不含 `example.com` 本身）；
  - **白名单为空 = 拒绝全部外部地址**；
  - 解析时会按当前白名单**复验**，白名单收紧后已建外链立即失效。
- `allowed_domains` 保存时统一小写、去重、去协议与末尾 `/`，只接受域名（不含端口/路径）；非法项直接抛 `InvalidArgumentException`。
- 白名单是**平台级安全配置**：`saveSettings` 仅宿主/超管可调用，功能包调用会抛 `ShortLinkDenied`；功能包只能 `settings()` 只读查看。
- 短码：10 位小写字母+数字，剔除 `0/o/1/l/i`。

---

## 七、数据存储、归属与统计

- 主表 `lg_mgt_short_link`：一行一条短链，`code` 唯一。
- 设置表 `lg_mgt_short_link_setting`：`setting_key=allowed_domains`，值为 JSON 数组。
- 归属 `owner_pkg`：功能包创建记包短名，宿主/超管创建记 `host`。非超管只能读写本包短链，越权抛 `ShortLinkDenied`。
- 软删除不进入回收站：`remove` 仅置 `status=deleted`，数据保留、默认列表不可见；需要物理清理时由运维按需处理。

---

## 八、管理端 GUI 与 HTTP 入口

| 方法 | 路径 | 说明 |
| --- | --- | --- |
| GET/POST/PUT | `/s/{code}` | 公开跳转入口（根级路由，不挂登录守卫） |
| GET | `/admin/ShortLinkAdmin/index` | 超管短链管理页 |
| GET | `/admin/ShortLinkAdmin/rows` | 分页检索 + 统计 + 白名单（JSON） |
| POST | `/admin/ShortLinkAdmin/save` | 新建/更新（`code` 为空=新建） |
| POST | `/admin/ShortLinkAdmin/delete` | 软删除 |
| POST | `/admin/ShortLinkAdmin/toggle` | 启停（`status=active|inactive`） |
| GET | `/admin/ShortLinkAdmin/settings` | 读取白名单 |
| POST | `/admin/ShortLinkAdmin/settingsSave` | 保存白名单（`allowed_domains` 多行文本） |

权限点：`host:link:view`（查看）、`host:link:manage`（管理）；超管菜单「平台服务管理 → 短链服务」。

---

## 九、使用要点与避坑

1. **外链先配白名单**：不配 `allowed_domains` 时所有外部地址都会被拒；报错是 `ShortLinkDenied`，不要当成参数错误。
2. **站内路径不要带协议**：`https://本站/xxx` 会被判为 `url` 类型并走白名单；站内请直接写 `/xxx`。
3. **POST/PUT 一定是 307**：短链只要允许非 GET 方法，`status_code` 即为 307；GET 仍然 302。
4. **透传不是无条件信任**：请求 query 会覆盖目标同名参数；敏感参数请勿开启透传。
5. **归属影响可见性**：非超管 `list/get/update/remove` 只作用于本包短链；平台运维请用 `asAdmin=true`。
6. **短码大小写不敏感**：平台路由不区分大小写，服务内部统一转小写，不要依赖大小写区分不同短链。
7. **别 new 实现类**：功能包只面向 `ShortLink` 契约，经 `HostServiceApi` 获取实例。
8. **白名单只读**：功能包可 `settings()` 查看，但 `saveSettings()` 会抛 `ShortLinkDenied`；需要新增外部域名时找超管在「访问设置」配置。
9. **包归属自动绑定**：`HostServiceApi::getService($app, 'shortlink', '<包短名>')` 后创建/查询的短链自动记 `owner_pkg=<包短名>`，无需也不能伪造归属。
