<?php

namespace App\Models;

use CodeIgniter\Model;

class PurchaseDocModel extends Model
{
    protected $table         = 'purchase_docs';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['source', 'external_id', 'kind', 'supplier_name', 'supplier_ref', 'reference', 'date', 'due_date', 'total_excl', 'total_incl', 'state', 'file_path'];
}
