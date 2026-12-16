<?php

namespace App\Services\Costs;

class BudgetExceeded extends \RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'daily_budget_denied')
    {
        parent::__construct($message);
    }
}
