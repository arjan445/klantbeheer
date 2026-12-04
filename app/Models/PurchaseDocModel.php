<?php

namespace App\Models;

use CodeIgniter\Model;

class PurchaseDocModel extends Model
{
    protected $table         = 'purchase_docs';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['source', 'external_id', 'kind', 'supplier_name', 'supplier_ref', 'reference', 'date', 'due_date', 'total_excl', 'total_incl', 'state', 'file_path', 'review', 'supplier_id', 'supplier_vat', 'supplier_iban', 'supplier_kvk', 'currency', 'total_vat', 'file_name', 'file_mime', 'file_hash', 'ai_json', 'ai_error', 'ai_at', 'mail_from', 'mail_subject', 'notes', 'paid_total', 'paid_at', 'paid_method', 'booked_at', 'booked_by', 'paid_ref'];
}
