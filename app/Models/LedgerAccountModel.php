<?php

namespace App\Models;

use CodeIgniter\Model;

class LedgerAccountModel extends Model
{
    protected $table         = 'ledger_accounts';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['code', 'name', 'category', 'kind', 'vat_code', 'active'];
}
