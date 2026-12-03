<?php

namespace App\Models;

use CodeIgniter\Model;

class ProjectModel extends Model
{
    protected $table         = 'projects';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['number', 'customer_id', 'site_id', 'title', 'status', 'start_date', 'end_date', 'hour_cost', 'notes', 'user_id'];
}
