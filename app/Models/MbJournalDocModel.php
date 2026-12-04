<?php

namespace App\Models;

use CodeIgniter\Model;

class MbJournalDocModel extends Model
{
    protected $table         = 'mb_journal_docs';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['external_id', 'date', 'reference', 'entries'];
}
