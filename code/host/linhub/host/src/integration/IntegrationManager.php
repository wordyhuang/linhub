<?php

declare(strict_types=1);

namespace linhub\host\integration;

use linhub\host\lifecycle\Files;
use linhub\host\migration\DbGateway;
use linhub\host\services\PlatformDataImporter;
use linhub\host\services\approval\ApprovalFlowSeeder;
use linhub\host\services\approval\ApprovalService;
use linhub\host\services\printtpl\PrintTplService;
use linhub\host\services\recyclebin\RecycleBinService;
use linhub\host\services\scheduler\SchedulerService;
use linhub\host\services\support\PlatformStore;
use linhub\host\services\translation\TranslationSeeder;

/**
 * 插件接入点编排器（T4.1–T4.7 聚合）
 *
 * 统一封装权限/菜单/工作台/界面替换四个注册表，提供"按包安装/覆盖/清理"的接入编排，
 * 并向 PackageInstaller/Upgrader 的 integrate 槽位提供可调用 handler。
 * 读取已在 loadRoot/{short}/ 落地源码中的 permissions.php / menus.php / workspace.php / ui_replace.php / shortcuts.php 并登记到注册文件。
 * 另在安装/升级时导入包内 translations/ 翻译种子（安装 upsert、升级全量覆盖）、data/ 目录的数据随包服务数据（按 manifest.data 声明，见 PlatformDataImporter）与 resource/approvals/ 审批流程声明（统一 upsert；未注入 DB 网关时两者均跳过）。
 */
final class IntegrationManager
{
    private IntegrationRegistry $store;
    /** @var list<string> 平台可替换页面清单 */
    private array $replaceablePages;
    /** @var callable|null 路由存在性判定：function(string $route): bool */
    private $routeExists;
    /** @var callable|null 工作台插槽权限回调（S5） */
    private $permChecker;
    /** @var DbGateway|null 翻译种子导入用数据库网关（未注入则跳过种子步骤） */
    private ?DbGateway $db;
    /** @var list<string> 最近一次装配的警告 */
    private array $warnings = [];

    public function __construct(
        IntegrationRegistry $store,
        array $replaceablePages = [],
        ?callable $routeExists = null,
        ?callable $permChecker = null,
        ?DbGateway $db = null,
    ) {
        $this->store = $store;
        $this->replaceablePages = $replaceablePages;
        $this->routeExists = $routeExists;
        $this->permChecker = $permChecker;
        $this->db = $db;
    }

    /**
     * 按 manifest 装配一个包的全部接入点（源码已落地到 $loadRoot/{short}/）。
     *
     * @param string $loadRoot 宿主加载目录（源码落地根）
     */
    public function install(string $loadRoot, array $manifest): void
    {
        $this->integrate($loadRoot, $manifest, false);
    }

    /** 覆盖式更新：与 install 相同（注册表按分区覆盖写入），翻译种子按全量覆盖重导。 */
    public function upgrade(string $loadRoot, array $manifest): void
    {
        $this->integrate($loadRoot, $manifest, true);
    }

    private function integrate(string $loadRoot, array $manifest, bool $overwrite): void
    {
        $short = (string) ($manifest['short'] ?? '');
        if ($short === '' || $short === IntegrationRegistry::GLOBAL) {
            throw new \RuntimeException('manifest 缺失合法 short，无法接入');
        }
        $loadRoot = rtrim($loadRoot, '/\\');
        $root = $loadRoot . '/' . $short;

        $this->warnings = array_merge(
            $this->warnings,
            (new PermissionRegistry($this->store))->register($short, $this->loadDecl($root, 'permissions.php')),
            (new MenuRegistry($this->store))->register($short, $this->loadDecl($root, 'menus.php'), $this->routeExists),
        );

        $ws = $this->loadDecl($root, 'workspace.php');
        if ($ws !== []) {
            (new WorkspaceRegistry($this->store, $this->permChecker))->registerSlots($short, $ws);
        }
        $ui = $this->loadDecl($root, 'ui_replace.php');
        if ($ui !== []) {
            (new UiReplaceRegistry($this->store, $this->replaceablePages))->registerCandidates($short, $ui);
        }

        // 首页快捷入口声明（default ≤3 / optional ≤20，超限截断并告警）
        $sc = $this->loadDecl($root, 'shortcuts.php');
        if ($sc !== []) {
            $this->warnings = array_merge(
                $this->warnings,
                (new ShortcutRegistry($this->store))->register($short, $sc),
            );
        }

        // 包静态资源发布（SOP F-11）：public/lgg/<short>/ → Web 根 /lgg/<short>/
        // 失败仅告警不阻断接入（与翻译种子等可选步骤同级）
        try {
            $this->publishAssets($loadRoot, $manifest);
        } catch (\Throwable $e) {
            $this->warnings[] = '包静态资源发布失败：' . $e->getMessage();
        }

        // 翻译种子：安装 upsert、升级全量覆盖（未注入 DB 网关时跳过，容忍无 DB 环境）
        if ($this->db !== null) {
            $seeder = new TranslationSeeder(new PlatformStore($this->db));
            if ($overwrite) {
                $seeder->overwritePackage($short, $root);
            } else {
                $seeder->importPackage($short, $root);
            }
        }

        // 数据随包导入（P1）：种子之后、能力接管之前，按 manifest.data 声明导入包内 data/ 目录的服务数据
        // DB 不可用或包内无 data/index.json 时静默跳过；单服务失败仅告警不阻断（详情见 PlatformDataImporter::importFromDir）
        try {
            $stats = PlatformDataImporter::importFromDir($root, $short, $this->db, $manifest);
            $this->warnings = array_merge($this->warnings, $stats['warnings']);
        } catch (\Throwable $e) {
            $this->warnings[] = '服务数据随包导入失败：' . $e->getMessage();
        }

        // 包声明式审批流程：resource/approvals/*.json 自动注册（安装/升级 upsert；失败仅告警不阻断）
        // 必须先于 adoptPackage：在途单据重新解析节点审批人时依赖新流程定义已入库
        if ($this->db !== null) {
            try {
                $seeded = (new ApprovalFlowSeeder(new ApprovalService(new PlatformStore($this->db))))->importPackage($short, $root);
                $this->warnings = array_merge($this->warnings, $seeded['warnings']);
            } catch (\Throwable $e) {
                $this->warnings[] = '审批流程声明加载失败：' . $e->getMessage();
            }
        }

        // 回收站接管：重装/升级同名包时清掉孤儿态，恢复对既有托管条目的正常读写（失败不阻断接入）
        if ($this->db !== null) {
            try {
                (new RecycleBinService(new PlatformStore($this->db)))->adoptPackage($short);
            } catch (\Throwable $e) {
                $this->warnings[] = '回收站接管失败：' . $e->getMessage();
            }
            // 审批单据接管：清孤儿态并按 flow 定义重新解析在途节点审批人快照
            try {
                (new ApprovalService(new PlatformStore($this->db)))->adoptPackage($short);
            } catch (\Throwable $e) {
                $this->warnings[] = '审批单据接管失败：' . $e->getMessage();
            }
            // 打印模板接管：重装/升级同名包时清掉孤儿态，恢复包级私有模板可用（失败不阻断接入）
            try {
                PrintTplService::instance(new PlatformStore($this->db))->adoptPackage($short);
            } catch (\Throwable $e) {
                $this->warnings[] = '打印模板接管失败：' . $e->getMessage();
            }
            // 任务定义与执行实例接管：重装/升级同名包时清孤儿态，恢复周期定义与历史实例（失败不阻断接入）
            try {
                (new SchedulerService(new PlatformStore($this->db)))->adoptPackage($short);
            } catch (\Throwable $e) {
                $this->warnings[] = '任务调度接管失败：' . $e->getMessage();
            }
        }
    }

    /** 按包定向清理其全部接入点，并清空指向该包的界面替换生效选择。 */
    public function remove(string $short, ?string $hostPublicRoot = null): void
    {
        $data = $this->store->read();
        unset($data[$short]);
        // 清理该包曾作为生效选择的界面替换条目
        if (isset($data[IntegrationRegistry::GLOBAL]['active_ui']) && is_array($data[IntegrationRegistry::GLOBAL]['active_ui'])) {
            foreach ($data[IntegrationRegistry::GLOBAL]['active_ui'] as $target => $pkg) {
                if ($pkg === $short) {
                    unset($data[IntegrationRegistry::GLOBAL]['active_ui'][$target]);
                }
            }
        }
        $this->store->write($data);
        // 卸载同步清理已发布的包静态资源（Web 根 lgg/<short>/），失败不阻断卸载
        if ($hostPublicRoot !== null) {
            try {
                self::unpublishAssets($hostPublicRoot, $short);
            } catch (\Throwable) {
                // 容忍为孤儿目录，不影响卸载结果
            }
        }
    }

    /**
     * 发布包静态资源到宿主 Web 根（SOP F-11）。
     *
     * 声明强制：仅发布 manifest（功能包主文件）resources.files 中以 public/ 开头的声明项，
     * 未在主文件声明的静态资源一律不发布（平台不做任何隐式扫描发布）。
     * 包内 public/ 目录不经发布不可被 Web 访问（Web 根为 code/host/public），
     * 而 SOP 约定包页面以 URL /lgg/<short>/... 引用包内静态资源。本方法将声明项
     * 同步到 Web 根同名相对路径（public/ 前缀剥离），保证「页面 URL ↔ 包内文件 ↔
     * manifest files 声明」三方一致。同步前清空目标目录（升级时移除已废弃资源）。
     *
     * 生命周期回收：禁用（ToggleManager onDisable → remove）、删除（卸载 destroy → remove）
     * 均经 unpublishAssets 回收；启用（onEnable → install）与升级（upgradeHandler）重新发布。
     */
    public function publishAssets(string $loadRoot, array $manifest): void
    {
        $short = (string) ($manifest['short'] ?? '');
        $root = rtrim($loadRoot, '/\\') . '/' . $short;
        $hostPublic = self::hostPublicFromLoadRoot($loadRoot);
        $decls = (array) ($manifest['resources']['files'] ?? []);

        // 声明强制审计：包内 public/ 下存在未被主文件声明覆盖的文件时告警（不发布、不阻断）
        $this->auditUndeclaredAssets($root, $short, $decls);

        foreach ($decls as $rel) {
            $rel = str_replace('\\', '/', trim((string) $rel, '/\\'));
            if ($rel === '' || !str_starts_with($rel, 'public/')) {
                continue; // 仅发布 public/ 声明；其余路径不属于 Web 静态资源
            }
            $targetRel = substr($rel, strlen('public/'));
            if ($targetRel === '') {
                continue;
            }
            $src = $root . '/' . $rel;
            $realRoot = realpath($root);
            $realSrc = realpath($src);
            if ($realRoot === false || $realSrc === false) {
                $this->warnings[] = "静态资源声明缺失，跳过发布：{$rel}";
                continue;
            }
            if (!str_starts_with(str_replace('\\', '/', $realSrc), str_replace('\\', '/', $realRoot) . '/')) {
                $this->warnings[] = "静态资源声明越出包根，拒绝发布：{$rel}";
                continue;
            }
            $dst = $hostPublic . '/' . $targetRel;
            $realHostPublic = realpath($hostPublic);
            if ($realHostPublic === false) {
                throw new \RuntimeException("宿主 Web 根不存在：{$hostPublic}");
            }
            // 先确保目标父目录存在（包级目录按需创建），再做越界校验
            if (!is_dir(dirname($dst))) {
                mkdir(dirname($dst), 0777, true);
            }
            $dstParent = realpath(dirname($dst));
            if ($dstParent === false || !str_starts_with(str_replace('\\', '/', $dstParent), str_replace('\\', '/', $realHostPublic))) {
                $this->warnings[] = "静态资源目标越出 Web 根，拒绝发布：{$targetRel}";
                continue;
            }
            if (is_dir($realSrc)) {
                if (is_dir($dst)) {
                    Files::deleteTree($dst); // 同步式发布：清空旧目录再拷贝，升级后无残留废弃资源
                }
                Files::copyDir($realSrc, $dst);
            } elseif (is_file($realSrc)) {
                if (!is_dir($dstParent)) {
                    mkdir($dstParent, 0777, true);
                }
                copy($realSrc, $dst);
            }
        }
    }

    /** 清理某包已发布的静态资源（Web 根 lgg/<short>/）。 */
    public static function unpublishAssets(string $hostPublicRoot, string $short): void
    {
        $target = rtrim($hostPublicRoot, '/\\') . '/lgg/' . $short;
        if (is_dir($target)) {
            Files::deleteTree($target);
        }
    }

    /**
     * 未声明静态资源审计：包内 public/ 下实际存在、但未被 resources.files 声明覆盖的文件。
     *
     * 静态资源必须经功能包主文件（manifest.php）声明才会发布——未声明一律不发布，
     * 此处仅产出告警供安装结果/审核页可见，防「文件在包里却 404」的静默缺口。
     */
    private function auditUndeclaredAssets(string $root, string $short, array $decls): void
    {
        $publicDir = $root . '/public';
        if (!is_dir($publicDir)) {
            return;
        }
        // 把声明项展开为「public/ 之后」的相对路径前缀集合（目录声明带尾 /）
        $prefixes = [];
        foreach ($decls as $rel) {
            $rel = str_replace('\\', '/', trim((string) $rel, '/\\'));
            if ($rel === '' || !str_starts_with($rel, 'public/')) {
                continue;
            }
            $prefixes[] = substr($rel, strlen('public/')) . '/';
        }
        if ($prefixes === []) {
            $this->warnings[] = '包内存在 public/ 静态资源但 manifest.resources.files 未声明，均不发布';
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($publicDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );
        foreach ($iterator as $f) {
            $rel = str_replace('\\', '/', substr((string) $f->getPathname(), strlen($publicDir) + 1));
            $covered = false;
            foreach ($prefixes as $p) {
                if (str_starts_with($rel . '/', $p) || str_starts_with($rel, $p)) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                $this->warnings[] = "静态资源未在 manifest.resources.files 声明，不发布：public/{$rel}";
            }
        }
    }

    /** 由 loadRoot（code/plugins）推导宿主 Web 根（code/host/public）。 */
    private static function hostPublicFromLoadRoot(string $loadRoot): string
    {
        return dirname(rtrim($loadRoot, '/\\')) . '/host/public';
    }

    /** 最近一次装配产生的警告（无效权限代码 / 无效 route 等）。 */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function permissions(): PermissionRegistry
    {
        return new PermissionRegistry($this->store);
    }

    public function menus(): MenuRegistry
    {
        return new MenuRegistry($this->store);
    }

    public function workspace(): WorkspaceRegistry
    {
        return new WorkspaceRegistry($this->store, $this->permChecker);
    }

    public function uiReplace(): UiReplaceRegistry
    {
        return new UiReplaceRegistry($this->store, $this->replaceablePages);
    }

    public function shortcuts(): ShortcutRegistry
    {
        return new ShortcutRegistry($this->store);
    }

    /** 读取声明文件（不存在返回空数组）。 */
    private function loadDecl(string $root, string $file): array
    {
        $path = $root . '/' . $file;
        if (!is_file($path)) {
            return [];
        }
        $v = include $path;
        return is_array($v) ? $v : [];
    }

    /**
     * 供 PackageInstaller 的 integrate 槽位使用：返回 function(array $manifest): void。
     * 内部按 $manifest['short'] 从 $loadRoot/{short}/ 读取声明文件并登记。
     *
     * @param list<string> $replaceablePages 平台可替换页面清单
     * @param DbGateway|null $db 翻译种子导入网关（null 时跳过种子步骤）
     */
    public static function installHandler(string $loadRoot, string $registryFile, array $replaceablePages = [], ?DbGateway $db = null): callable
    {
        $loadRoot = rtrim($loadRoot, '/\\');
        return static function (array $manifest) use ($loadRoot, $registryFile, $replaceablePages, $db): void {
            (new self(new IntegrationRegistry($registryFile), $replaceablePages, null, null, $db))->install($loadRoot, $manifest);
        };
    }

    /** 覆盖式更新 handler：同 installHandler，供 Upgrader 的 integrate 槽位使用（翻译种子全量覆盖）。 */
    public static function upgradeHandler(string $loadRoot, string $registryFile, array $replaceablePages = [], ?DbGateway $db = null): callable
    {
        $loadRoot = rtrim($loadRoot, '/\\');
        return static function (array $manifest) use ($loadRoot, $registryFile, $replaceablePages, $db): void {
            (new self(new IntegrationRegistry($registryFile), $replaceablePages, null, null, $db))->upgrade($loadRoot, $manifest);
        };
    }

    /** 按包清理 handler：返回 function(string $short): void，供删除流程定向清理接入点。 */
    public static function removeHandler(string $registryFile): callable
    {
        return static function (string $short) use ($registryFile): void {
            // registryFile 位于 code/host/data/...，由其推导宿主 Web 根（code/host/public）用于资源清理
            $hostPublic = dirname($registryFile, 3) . DIRECTORY_SEPARATOR . 'public';
            (new self(new IntegrationRegistry($registryFile)))->remove($short, is_dir($hostPublic) ? $hostPublic : null);
        };
    }
}