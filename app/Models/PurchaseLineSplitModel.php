<?php

namespace App\Models;

use CodeIgniter\Model;

/** Deel van een inkoopregel dat op een project staat */
class PurchaseLineSplitModel extends Model
{
    protected $table         = 'purchase_line_splits';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['line_id', 'project_id', 'quantity', 'amount'];
}
