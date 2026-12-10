<?php

declare(strict_types=1);

namespace app\admin\controller;

use linhub\capability\auth\Identity;
use linhub\host\services\shortlink\ShortLinkDenied;
use linhub\host\services\shortlink\ShortLinkNotFound;
use linhub\host\services\shortlink\ShortLinkService;

/**
 * 短链服务超管管理页（SL 管理 GUI）—— admin 应用，仅超管
 *
 *  - GET  /admin/ShortLinkAdmin/index          页面空壳
 *  - GET  /admin/ShortLinkAdmin/rows           分页检索 JSON（keyword/status/target_type/expired）+ 统计 + 白名单
 *  - POST /admin/ShortLinkAdmin/save           新建 / 更新短链（code 为空=新建）
 *  - POST /admin/ShortLinkAdmin/delete         软删除
 *  - POST /admin/ShortLinkAdmin/toggle         启停
 *  - GET  /admin/ShortLinkAdmin/settings       服务设置（外部域名白名单）
 *  - POST /admin/ShortLinkAdmin/settingsSave   保存白名单
 *
 * 全部读写走 asAdmin=true 跨包视角，写操作审计留痕。
 */
class ShortLinkAdmin extends AdminController
{
    private function service(): ShortLinkService
    {
        return new ShortLinkService();
    }

    public function index()
    {
        $gate = $this->gate();
        if (!$gate instanceof Identity) {
            return $gate;
        }
        return $this->app->view->fetch('shortlink_admin/index');
    }

    /** JSON：短链分页检索 + 用量统计 + 白名单设置。 */
    public function rows()
    {
        $gate = $this->gateForJson();
        if (!$gate instanceof Identity) {
            return $gate;
        }
        $req = $this->request;
        $filter = [];
        foreach (['keyword', 'status', 'target_type', 'expired'] as $k) {
            $v = trim((string) $req->get($k, ''));
            if ($v !== '') {
                $filter[$k] = $v;
            }
        }
        $page = max(1, (int) $req->get('page', 1));
        $size = max(1, min(200, (int) $req->get('size', 20)));

        try {
            $svc = $this->service();
            $result = $svc->list($filter, $page, $size, true);
            $stats = $svc->stats();
            $settings = $svc->settings();
        } catch (\Throwable $e) {
            return $this->jsonFail('读取失败：' . $e->getMessage());
        }

        return $this->jsonOk([
            'list'        => (array) ($result['items'] ?? []),
            'total'       => (int) ($result['total'] ?? 0),
            'currentPage' => (int) ($result['page'] ?? $page),
            'pageSize'    => (int) ($result['size'] ?? $size),
            'stats'       => $stats,
            'settings'    => $settings,
        ]);
    }

    /** 新建（code 为空）或更新短链。 */
    public function save()
    {
        $gate = $this->gateForJson();
        if (!$gate instanceof Identity) {
            return $gate;
        }
        $req = $this->request;
        $code = strtolower(trim((string) $req->post('code', '')));
        $target = trim((string) $req->post('target', ''));
        $methods = $req->post('methods', 'GET');
        if (is_array($methods)) {
            $methods = implode(',', array_map('strval', $methods));
        }
        $data = [
            'title'       => trim((string) $req->post('title', '')),
            'targetType'  => trim((string) $req->post('target_type', '')),
            'target'      => $target,
            'methods'     => (string) $methods,
            'passQuery'   => (int) $req->post('pass_query', 0) === 1,
            'expiresAt'   => trim((string) $req->post('expires_at', '')),
            'status'      => trim((string) $req->post('status', 'active')) ?: 'active',
            'remark'      => trim((string) $req->post('remark', '')),
        ];

        try {
            $svc = $this->service();
            if ($code === '') {
                $row = $svc->create($target, [
                    'title'      => $data['title'],
                    'targetType' => $data['targetType'],
                    'methods'    => $data['methods'],
                    'passQuery'  => $data['passQuery'],
                    'expiresAt'  => $data['expiresAt'],
                    'status'     => $data['status'],
                    'remark'     => $data['remark'],
                ], 'host');
                $this->audit($gate, 'shortlink.create', (string) $row['code']);
                return $this->jsonOk($row, '短链已创建');
            }
            $row = $svc->update($code, $data, true);
            $this->audit($gate, 'shortlink.update', $code);
            return $this->jsonOk($row, '短链已更新');
        } catch (ShortLinkDenied $e) {
            return $this->jsonFail($e->getMessage(), -403);
        } catch (ShortLinkNotFound $e) {
            return $this->jsonFail($e->getMessage(), -404);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonFail($e->getMessage(), -422);
        } catch (\Throwable $e) {
            return $this->jsonFail('保存失败：' . $e->getMessage());
        }
    }

    /** 软删除短链。 */
    public function delete()
    {
        $gate = $this->gateForJson();
        if (!$gate instanceof Identity) {
            return $gate;
        }
        $code = strtolower(trim((string) $this->request->post('code', '')));
        if ($code === '') {
            return $this->jsonFail('缺少 code');
        }
        try {
            $removed = $this->service()->remove($code, true);
        } catch (\Throwable $e) {
            return $this->jsonFail('删除失败：' . $e->getMessage());
        }
        if (!$removed) {
            return $this->jsonFail('短链不存在或已删除', -404);
        }
        $this->audit($gate, 'shortlink.delete', $code);
        return $this->jsonOk(null, '短链已删除');
    }

    /** 启用 / 停用。 */
    public function toggle()
    {
        $gate = $this->gateForJson();
        if (!$gate instanceof Identity) {
            return $gate;
        }
        $code = strtolower(trim((string) $this->request->post('code', '')));
        $status = trim((string) $this->request->post('status', ''));
        if ($code === '' || !in_array($status, ['active', 'inactive'], true)) {
            return $this->jsonFail('缺少 code 或 status 不合法');
        }
        try {
            $this->service()->update($code, ['status' => $status], true);
        } catch (\Throwable $e) {
            return $this->jsonFail('操作失败：' . $e->getMessage());
        }
        $this->audit($gate, 'shortlink.toggle', $code . ' -> ' . $status);
        return $this->jsonOk(null, $status === 'active' ? '短链已启用' : '短链已停用');
    }

    /** 服务设置（白名单）。 */
    public function settings()
    {
        $gate = $this->gateForJson();
        if (!$gate instanceof Identity) {
            return $gate;
        }
        try {
            return $this->jsonOk($this->service()->settings());
        } catch (\Throwable $e) {
            return $this->jsonFail('读取失败：' . $e->getMessage());
        }
    }

    /** 保存服务设置（外部域名白名单）。 */
    public function settingsSave()
    {
        $gate = $this->gateForJson();
        if (!$gate instanceof Identity) {
            return $gate;
        }
        $raw = $this->request->post('allowed_domains', '');
        try {
            $settings = $this->service()->saveSettings(
                ['allowed_domains' => is_array($raw) ? $raw : (string) $raw],
                true
            );
        } catch (\InvalidArgumentException $e) {
            return $this->jsonFail($e->getMessage(), -422);
        } catch (\Throwable $e) {
            return $this->jsonFail('保存失败：' . $e->getMessage());
        }
        $this->audit($gate, 'shortlink.settings', 'allowlist=' . count($settings['allowed_domains']) . ' 条');
        return $this->jsonOk($settings, '白名单已保存');
    }

    /** 超管操作留痕，失败不阻断。 */
    private function audit(Identity $identity, string $action, string $target): void
    {
        try {
            $this->bootstrap->auditTrail()->log($action, $target, $identity->id, ['via' => 'admin-gui']);
        } catch (\Throwable $e) {
        }
    }
}
