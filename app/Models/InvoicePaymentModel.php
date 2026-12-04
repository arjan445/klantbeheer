<?php

namespace App\Models;

use CodeIgniter\Model;

class InvoicePaymentModel extends Model
{
    protected $table         = 'invoice_payments';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $updatedField  = '';
    protected $allowedFields = ['invoice_id', 'date', 'amount', 'method', 'reference', 'user_id', 'external_id'];
}
