<?php

namespace App\Exceptions;

use LogicException;

/** Transactions are cancelled, never deleted (spec 2026-12-16). */
class TransactionDeletionForbidden extends LogicException
{
    public function __construct()
    {
        parent::__construct('Transactions are never deleted: cancel them instead (TransactionCanceller).');
    }
}
