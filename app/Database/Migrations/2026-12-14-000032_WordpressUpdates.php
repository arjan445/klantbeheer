<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Domeinen: is het een WordPress-site, waar is het beheer, wanneer laatst bijgewerkt */
class WordpressUpdates extends Migration
{
    public function up(): void
    {
        $add = [];
        if (! $this->db->fieldExists('wordpress', 'domains')) {
            $add['wordpress'] = ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0];
        }
        if (! $this->db->fieldExists('wp_admin_url', 'domains')) {
            $add['wp_admin_url'] = ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true];
        }
        if (! $this->db->fieldExists('wp_updated_at', 'domains')) {
            $add['wp_updated_at'] = ['type' => 'DATE', 'null' => true];
        }
        if ($add) {
            $this->forge->addColumn('domains', $add);
        }
    }

    public function down(): void
    {
        foreach (['wordpress', 'wp_admin_url', 'wp_updated_at'] as $f) {
            if ($this->db->fieldExists($f, 'domains')) {
                $this->forge->dropColumn('domains', $f);
            }
        }
    }
}
