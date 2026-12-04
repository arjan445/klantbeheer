<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Bezittingen (vaste activa) met afschrijving.
 *
 *  - assets: de bezitting (aanschaf, levensduur, restwaarde, rekeningen, afvoeren)
 *  - asset_changes: elke waardeverandering (lineaire afschrijving, handmatig, verkoop, afboeking),
 *    net als in Moneybird; het journaal boekt er een memoriaal van.
 *  - rekeningen 4850 Afschrijvingen en 4860 Boekresultaat bezittingen
 */
class Assets extends Migration
{
    public function up(): void
    {
        $id    = ['id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true]];
        $ts    = ['created_at' => ['type' => 'DATETIME', 'null' => true], 'updated_at' => ['type' => 'DATETIME', 'null' => true]];
        $fk    = static fn () => ['type' => 'INT', 'unsigned' => true, 'null' => true];
        $money = static fn (bool $null = true) => ['type' => 'DECIMAL', 'constraint' => '12,2', 'null' => $null];
        $str   = static fn (int $len) => ['type' => 'VARCHAR', 'constraint' => $len, 'null' => true];

        if (! $this->db->tableExists('assets')) {
            $this->forge->addField($id + [
                'name'              => ['type' => 'VARCHAR', 'constraint' => 255],
                'ledger_code'       => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => '0200'], // balans
                'cost_code'         => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => '4850'], // afschrijvingskosten
                'purchase_date'     => ['type' => 'DATE'],
                'purchase_value'    => $money(false),
                'residual_value'    => ['type' => 'DECIMAL', 'constraint' => '12,2', 'default' => 0],
                'lifespan_months'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'depreciate'        => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                'dep_start'         => ['type' => 'DATE', 'null' => true],
                'purchase_doc_id'   => $fk(),
                'purchase_line_id'  => $fk(),
                'external_id'       => $str(40),
                'disposal_date'     => ['type' => 'DATE', 'null' => true],
                'disposal_reason'   => $str(20), // verkocht | afgedankt | prive
                'disposal_proceeds' => $money(),
                'disposal_account'  => $str(10),
                'note'              => ['type' => 'TEXT', 'null' => true],
            ] + $ts);
            $this->forge->addPrimaryKey('id');
            $this->forge->addUniqueKey('external_id');
            $this->forge->addKey('purchase_line_id');
            $this->forge->createTable('assets');
        }

        if (! $this->db->tableExists('asset_changes')) {
            $this->forge->addField($id + [
                'asset_id'    => ['type' => 'INT', 'unsigned' => true],
                'date'        => ['type' => 'DATE'],
                'type'        => ['type' => 'VARCHAR', 'constraint' => 12], // lineair | handmatig | verkoop | afboeking
                'amount'      => $money(false), // negatief = waarde omlaag
                'description' => $str(255),
                'external_id' => $str(60),
                'external'    => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0], // al elders geboekt (bijv. memoriaal)
            ] + $ts);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey(['asset_id', 'date']);
            $this->forge->addUniqueKey('external_id');
            $this->forge->createTable('asset_changes');
        }

        if ($this->db->tableExists('ledger_accounts')) {
            $now  = date('Y-m-d H:i:s');
            $have = array_column($this->db->table('ledger_accounts')->select('code')->get()->getResultArray(), 'code');
            $add  = [];
            foreach ([['4850', 'Afschrijvingen'], ['4860', 'Boekresultaat verkoop bezittingen']] as [$c, $n]) {
                if (! in_array($c, $have, true)) {
                    $add[] = ['code' => $c, 'name' => $n, 'category' => 'kosten', 'kind' => 'overig', 'vat_code' => 'vrij', 'active' => 1, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            if ($add) {
                $this->db->table('ledger_accounts')->insertBatch($add);
            }
        }
    }

    public function down(): void
    {
        $this->forge->dropTable('asset_changes', true);
        $this->forge->dropTable('assets', true);
    }
}
