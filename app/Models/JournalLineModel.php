<?php

namespace App\Models;

use CodeIgniter\Model;

class JournalLineModel extends Model
{
    protected $table         = 'journal_lines';
    protected $returnType    = 'array';
    protected $allowedFields = ['entry_id', 'account_code', 'amount', 'description', 'relation', 'vat_box', 'vat_part'];
}
