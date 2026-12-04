<?php

namespace App\Models;

use CodeIgniter\Model;

class BankAccountModel extends Model
{
    protected $table         = 'bank_accounts';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['source', 'external_id', 'iban', 'name', 'balance', 'currency', 'active', 'synced_at', 'ledger_code'];
}
