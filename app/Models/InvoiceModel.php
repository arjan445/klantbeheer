<?php

namespace App\Models;

use CodeIgniter\Model;

class InvoiceModel extends Model
{
    protected $table         = 'invoices';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = [
        'number', 'kind', 'credit_of', 'status', 'customer_id', 'project_id', 'quote_id', 'title', 'intro',
        'invoice_date', 'due_date', 'term_days', 'cust_name', 'cust_contact', 'cust_address', 'cust_zipcode', 'cust_city',
        'cust_email', 'cust_vat', 'total_excl', 'total_vat', 'total_incl', 'paid_total', 'paid_at', 'finalized_at',
        'sent_at', 'sent_to', 'reminders', 'reminded_at', 'pdf_path', 'log', 'user_id', 'external_id',
    ];
}
