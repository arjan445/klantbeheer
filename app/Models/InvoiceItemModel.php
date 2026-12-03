<?php

namespace App\Models;

use CodeIgniter\Model;

class InvoiceItemModel extends Model
{
    protected $table         = 'invoice_items';
    protected $returnType    = 'array';
    protected $allowedFields = ['invoice_id', 'sort', 'description', 'quantity', 'unit', 'price', 'vat_code', 'total_excl', 'cost_price', 'source', 'source_id', 'period_start', 'period_end'];
}
