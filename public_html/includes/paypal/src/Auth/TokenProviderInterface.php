<?php

declare(strict_types=1);

namespace LiteCartPayPal\Auth;

interface TokenProviderInterface
{
    public function getAccessToken(): string;
}
