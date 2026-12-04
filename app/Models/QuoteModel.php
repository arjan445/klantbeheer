<?php

namespace App\Models;

use CodeIgniter\Model;

class QuoteModel extends Model
{
    protected $table         = 'quotes';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['customer_id', 'title', 'notes', 'status', 'moneybird_estimate_id', 'moneybird_number', 'user_id', 'project_id', 'kind', 'number', 'intro', 'quote_date', 'valid_until', 'sent_at', 'sent_to', 'token', 'viewed_at', 'answered_at', 'answered_by', 'answer_ip', 'answer_note', 'pdf_path', 'log'];
}
