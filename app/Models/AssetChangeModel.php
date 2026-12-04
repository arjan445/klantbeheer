<?php

namespace App\Models;

use CodeIgniter\Model;

class AssetChangeModel extends Model
{
    protected $table         = 'asset_changes';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['asset_id', 'date', 'type', 'amount', 'description', 'external_id', 'external'];
}
