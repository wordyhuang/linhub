<?php

declare(strict_types=1);

namespace app\index\controller;

use app\BaseController;
use linhub\host\services\shortlink\ShortLinkDenied;
use linhub\host\services\shortlink\ShortLinkExpired;
use linhub\host\services\shortlink\ShortLinkMethodNotAllowed;
use linhub\host\services\shortlink\ShortLinkNotFound;
use linhub\host\services\shortlink\ShortLinkService;
use think\Response;

/**
 * 短链公开入口（SL-6）。
 *
 * 统一 URL：/s/{code}（index 应用，不挂登录中间件）。
 *  - GET 命中 → 302；POST/PUT 命中 → 307（保留方法与请求体）；
 *  - pass_query=true 时请求 query 合并到跳转目标；
 *  - 到期 410、停用/白名单拒绝 403、不存在或已删除 404、方法不允许 405（带 Allow）。
 */
class ShortLink extends BaseController
{
    public function resolve(): Response
    {
        $code = (string) $this->request->param('code', '');
        $method = strtoupper((string) $this->request->method());
        $query = (array) $this->request->get();

        try {
            $result = (new ShortLinkService())->resolve($code, $method, $query);
        } catch (ShortLinkNotFound $e) {
            return $this->text($e->getMessage() ?: '短链不存在', 404);
        } catch (ShortLinkExpired $e) {
            return $this->text($e->getMessage() ?: '短链已过期', 410);
        } catch (ShortLinkMethodNotAllowed $e) {
            return $this->text($e->getMessage(), 405, ['Allow' => implode(', ', $e->allowed())]);
        } catch (ShortLinkDenied $e) {
            return $this->text($e->getMessage() ?: '禁止访问', 403);
        } catch (\Throwable $e) {
            return $this->text('短链解析失败', 500);
        }

        return redirect((string) $result['location'], (int) $result['status'])->header([
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @param array<string, string> $headers */
    private function text(string $message, int $status, array $headers = []): Response
    {
        return response($message, $status)
            ->contentType('text/plain; charset=utf-8')
            ->header(array_merge(['Cache-Control' => 'no-store'], $headers));
    }
}
