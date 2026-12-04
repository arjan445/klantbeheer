<?php

namespace App\Models;

use CodeIgniter\Model;

class VatReturnModel extends Model
{
    protected $table         = 'vat_returns';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $updatedField  = '';
    protected $allowedFields = ['period_start', 'period_end', 'boxes', 'total', 'entry_id', 'user_id'];
}
