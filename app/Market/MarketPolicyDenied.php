<?php

declare(strict_types=1);

namespace Talyvane\Market;

use DomainException;

final class MarketPolicyDenied extends DomainException
{
    public function __construct(public readonly string $reasonCode)
    {
        parent::__construct('The requested service is not approved for this jurisdiction.');
    }
}
