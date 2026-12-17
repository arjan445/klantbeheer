<?php

namespace App\Models;

use CodeIgniter\Model;

class PurchaseDocLineModel extends Model
{
    protected $table         = 'purchase_doc_lines';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['doc_id', 'external_id', 'description', 'quantity', 'price', 'total_excl', 'ledger_id', 'ledger_name', 'project_id', 'project_set_by', 'vat_code'];

    protected $afterUpdate = ['dropSplitsOnProject'];
    protected $afterDelete = ['dropSplits'];

    /** Regel krijgt weer één project: een eventuele verdeling vervalt */
    protected function dropSplitsOnProject(array $data): array
    {
        if (! empty($data['data']['project_id']) && ! empty($data['id'])) {
            \App\Libraries\Purchases::clearSplits((array) $data['id']);
        }

        return $data;
    }

    protected function dropSplits(array $data): array
    {
        if (! empty($data['id'])) {
            \App\Libraries\Purchases::clearSplits((array) $data['id']);
        }

        return $data;
    }
}
