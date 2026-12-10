<?php

declare(strict_types=1);

namespace linhub\host\services\shortlink;

/**
 * 短链服务拒绝：跨包读写、短链已停用、外部目标未命中白名单时抛出（对应 403）。
 */
final class ShortLinkDenied extends \RuntimeException
{
}
