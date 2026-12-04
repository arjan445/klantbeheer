<?php

namespace App\Models;

use CodeIgniter\Model;

class JournalEntryModel extends Model
{
    protected $table         = 'journal_entries';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['date', 'journal', 'source', 'source_id', 'description', 'reference', 'hash', 'late', 'user_id'];
}
