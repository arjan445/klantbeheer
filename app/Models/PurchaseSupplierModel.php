<?php

namespace App\Models;

use CodeIgniter\Model;

class PurchaseSupplierModel extends Model
{
    protected $table         = 'purchase_suppliers';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['name', 'vat', 'iban', 'kvk', 'ledger_code', 'doc_count', 'notes'];
}
