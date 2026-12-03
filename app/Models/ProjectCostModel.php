<?php

namespace App\Models;

use CodeIgniter\Model;

class ProjectCostModel extends Model
{
    protected $table         = 'project_costs';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['project_id', 'date', 'category', 'description', 'amount'];
}
