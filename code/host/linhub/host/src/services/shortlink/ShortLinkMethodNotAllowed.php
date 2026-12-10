<?php

declare(strict_types=1);

namespace linhub\host\services\shortlink;

/**
 * 请求方法不在短链 methods 白名单（对应 405，响应须带 Allow 头）。
 */
final class ShortLinkMethodNotAllowed extends \RuntimeException
{
    /** @var list<string> */
    private array $allowed;

    /** @param list<string> $allowed 该短链允许的方法 */
    public function __construct(array $allowed)
    {
        $this->allowed = array_values($allowed);
        parent::__construct('该方法未被该短链允许，允许：' . implode(', ', $this->allowed));
    }

    /** @return list<string> */
    public function allowed(): array
    {
        return $this->allowed;
    }
}
