<?php

declare(strict_types=1);

namespace linhub\host\services\shortlink;

/**
 * 短链不存在或已软删除（对应 404）。
 */
final class ShortLinkNotFound extends \RuntimeException
{
}
