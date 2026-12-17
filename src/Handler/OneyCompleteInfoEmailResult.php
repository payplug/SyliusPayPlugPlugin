<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Handler;

enum OneyCompleteInfoEmailResult: string
{
    case Updated = 'updated';
    case Unchanged = 'unchanged';
    case GuestCustomerReused = 'guest_customer_reused';
    case Taken = 'taken';
}
