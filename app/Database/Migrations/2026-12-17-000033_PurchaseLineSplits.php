<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Inkoopregel verdelen over projecten (bijv. 2 switches op één regel voor twee projecten).
 * De regel zelf blijft zoals hij uit Moneybird of de factuur komt; alleen de nacalculatie rekent met de delen.
 */
class PurchaseLineSplits extends Migration
{
    public function up(): void
    {
        if ($this->db->tableExists('purchase_line_splits')) {
            return;
        }
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'line_id'    => ['type' => 'INT', 'unsigned' => true],
            'project_id' => ['type' => 'INT', 'unsigned' => true],
            'quantity'   => ['type' => 'DECIMAL', 'constraint' => '12,3', 'null' => true],
            'amount'     => ['type' => 'DECIMAL', 'constraint' => '12,2'],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('line_id');
        $this->forge->addKey('project_id');
        $this->forge->createTable('purchase_line_splits');
    }

    public function down(): void
    {
        $this->forge->dropTable('purchase_line_splits', true);
    }
}
