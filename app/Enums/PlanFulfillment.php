<?php

namespace App\Enums;

enum PlanFulfillment: string
{
    case Expense = 'expense';
    case SavingsTransfer = 'savings_transfer';
}
