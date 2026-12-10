<?php

declare(strict_types=1);

namespace linhub\host\services\shortlink;

/**
 * 短链已过有效期（对应 410 Gone）。
 */
final class ShortLinkExpired extends \RuntimeException
{
}
