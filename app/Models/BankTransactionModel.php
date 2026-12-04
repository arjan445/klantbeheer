<?php

namespace App\Models;

use CodeIgniter\Model;

class BankTransactionModel extends Model
{
    protected $table         = 'bank_transactions';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['account_id', 'external_id', 'date', 'booked_at', 'amount', 'currency', 'counterparty', 'counterparty_iban', 'description', 'type', 'match_type', 'match_id', 'match_by', 'suggest_type', 'suggest_id', 'suggest_why', 'ledger_code'];
}
