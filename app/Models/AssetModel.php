<?php

namespace App\Models;

use CodeIgniter\Model;

class AssetModel extends Model
{
    protected $table         = 'assets';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['name', 'ledger_code', 'cost_code', 'purchase_date', 'purchase_value', 'residual_value', 'lifespan_months', 'depreciate', 'dep_start',
        'purchase_doc_id', 'purchase_line_id', 'external_id', 'disposal_date', 'disposal_reason', 'disposal_proceeds', 'disposal_account', 'note'];
}
