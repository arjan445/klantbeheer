<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Prijsgeschiedenis en marge per jaar.
 *
 *  - price_history: elke wijziging van verkoop- of inkoopprijs van een dienst of
 *    abonnement, met ingangsdatum en bron (handmatig, vimexx, dsd, kostenpool …).
 *  - invoice_lines: ook de dienst en de inkoopprijs van dat moment, zodat de marge
 *    van een gefactureerde regel vast blijft staan. Bestaande regels krijgen de
 *    huidige inkoopprijs, gemarkeerd als geschat (per jaar aan te passen).
 */
class PriceHistory extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('price_history')) {
            $this->forge->addField([
                'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
                'entity'     => ['type' => 'VARCHAR', 'constraint' => 12],   // service | subscription
                'entity_id'  => ['type' => 'INT', 'unsigned' => true],
                'field'      => ['type' => 'VARCHAR', 'constraint' => 20],   // price | purchase_price
                'value'      => ['type' => 'DECIMAL', 'constraint' => '12,4', 'null' => true],
                'valid_from' => ['type' => 'DATETIME'],
                'source'     => ['type' => 'VARCHAR', 'constraint' => 30],
                'user_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            ]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey(['entity', 'entity_id', 'field', 'valid_from']);
            $this->forge->createTable('price_history');
        }

        $add = [];
        foreach ([
            'service_id'         => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'purchase_price'     => ['type' => 'DECIMAL', 'constraint' => '10,2', 'null' => true],
            'purchase_total'     => ['type' => 'DECIMAL', 'constraint' => '10,2', 'null' => true],
            'purchase_estimated' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
        ] as $f => $def) {
            if (! $this->db->fieldExists($f, 'invoice_lines')) {
                $add[$f] = $def;
            }
        }
        if ($add !== []) {
            $this->forge->addColumn('invoice_lines', $add);
        }

        // Bestaande factuurregels: dienst en (geschatte) inkoop van nu
        $il  = $this->db->prefixTable('invoice_lines');
        $sub = $this->db->prefixTable('subscriptions');
        $svc = $this->db->prefixTable('services');
        $this->db->query("UPDATE {$il} SET service_id = (SELECT s.service_id FROM {$sub} s WHERE s.id = {$il}.subscription_id) WHERE service_id IS NULL");
        $this->db->query("UPDATE {$il} SET purchase_price = (SELECT COALESCE(s.purchase_price, v.purchase_price) FROM {$sub} s JOIN {$svc} v ON v.id = s.service_id WHERE s.id = {$il}.subscription_id),
            purchase_estimated = 1 WHERE purchase_price IS NULL");
        $this->db->query("UPDATE {$il} SET purchase_total = ROUND(purchase_price * quantity, 2) WHERE purchase_price IS NOT NULL AND purchase_total IS NULL");

        // Beginstand van de prijsgeschiedenis: wat er nu staat, vanaf het aanmaken
        if ($this->db->table('price_history')->countAllResults() === 0) {
            $now  = date('Y-m-d H:i:s');
            $rows = [];
            foreach (['service' => 'services', 'subscription' => 'subscriptions'] as $entity => $table) {
                foreach ($this->db->table($table)->select('id, price, purchase_price, created_at')->get()->getResultArray() as $r) {
                    foreach (['price', 'purchase_price'] as $field) {
                        $rows[] = ['entity' => $entity, 'entity_id' => $r['id'], 'field' => $field, 'value' => $r[$field],
                            'valid_from' => $r['created_at'] ?: $now, 'source' => 'begin', 'user_id' => null];
                    }
                }
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                $this->db->table('price_history')->insertBatch($chunk);
            }
        }
    }

    public function down(): void
    {
        $this->forge->dropTable('price_history', true);
        $this->forge->dropColumn('invoice_lines', ['service_id', 'purchase_price', 'purchase_total', 'purchase_estimated']);
    }
}
