<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Eigen verkoopfacturen (deel 2 van de boekhouding).
 *
 *  - invoices: factuur of creditnota. Concept heeft nog geen nummer; bij "definitief"
 *    krijgt hij het volgende doorlopende nummer en worden de klantgegevens vastgelegd
 *    (een definitieve factuur verandert niet meer, corrigeren = crediteren).
 *  - invoice_items: regels met btw-code (21, 9, 0, verlegd, vrij) en herkomst
 *    (abonnement, uren, offerte, termijn, handmatig).
 *  - invoice_payments: ontvangsten (handmatig, later bunq) en verrekening met creditnota's.
 *  - invoice_lines (abonnementen-historie) en time_entries krijgen invoice_id.
 *  - customers: btw-nummer en een apart factuur-e-mailadres.
 */
class Invoices extends Migration
{
    public function up(): void
    {
        $id    = ['id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true]];
        $ts    = ['created_at' => ['type' => 'DATETIME', 'null' => true], 'updated_at' => ['type' => 'DATETIME', 'null' => true]];
        $fk    = static fn (bool $null = true) => ['type' => 'INT', 'unsigned' => true, 'null' => $null];
        $money = static fn (bool $null = true) => ['type' => 'DECIMAL', 'constraint' => '12,2', 'null' => $null, 'default' => $null ? null : 0];
        $str   = static fn (int $len, bool $null = true) => ['type' => 'VARCHAR', 'constraint' => $len, 'null' => $null];

        if (! $this->db->tableExists('invoices')) {
            $this->forge->addField($id + [
                'number'        => $str(30),
                'kind'          => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'factuur'], // factuur | creditnota
                'credit_of'     => $fk(),
                'status'        => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'concept'], // concept | open | betaald | oninbaar
                'customer_id'   => $fk(false),
                'project_id'    => $fk(),
                'quote_id'      => $fk(),
                'title'         => $str(255),
                'intro'         => ['type' => 'TEXT', 'null' => true],
                'invoice_date'  => ['type' => 'DATE', 'null' => true],
                'due_date'      => ['type' => 'DATE', 'null' => true],
                'term_days'     => ['type' => 'INT', 'default' => 14],
                // Vastgelegd bij definitief maken
                'cust_name'     => $str(255),
                'cust_contact'  => $str(255),
                'cust_address'  => $str(255),
                'cust_zipcode'  => $str(20),
                'cust_city'     => $str(100),
                'cust_email'    => $str(255),
                'cust_vat'      => $str(30),
                'total_excl'    => $money(false),
                'total_vat'     => $money(false),
                'total_incl'    => $money(false),
                'paid_total'    => $money(false),
                'paid_at'       => ['type' => 'DATE', 'null' => true],
                'finalized_at'  => ['type' => 'DATETIME', 'null' => true],
                'sent_at'       => ['type' => 'DATETIME', 'null' => true],
                'sent_to'       => $str(255),
                'reminders'     => ['type' => 'INT', 'default' => 0],
                'reminded_at'   => ['type' => 'DATETIME', 'null' => true],
                'pdf_path'      => $str(255),
                'log'           => ['type' => 'TEXT', 'null' => true], // JSON: [{at, what, by}]
                'user_id'       => $fk(),
            ] + $ts);
            $this->forge->addPrimaryKey('id');
            $this->forge->addUniqueKey('number');
            $this->forge->addKey('customer_id');
            $this->forge->addKey('status');
            $this->forge->addKey('project_id');
            $this->forge->createTable('invoices');
        }

        if (! $this->db->tableExists('invoice_items')) {
            $this->forge->addField($id + [
                'invoice_id'   => $fk(false),
                'sort'         => ['type' => 'INT', 'default' => 0],
                'description'  => ['type' => 'TEXT'],
                'quantity'     => ['type' => 'DECIMAL', 'constraint' => '12,2', 'null' => true], // null = tekstregel
                'unit'         => $str(20),
                'price'        => ['type' => 'DECIMAL', 'constraint' => '12,2', 'null' => true],
                'vat_code'     => ['type' => 'VARCHAR', 'constraint' => 8, 'default' => '21'],
                'total_excl'   => $money(false),
                'cost_price'   => $money(),
                'source'       => $str(16), // abonnement | uren | offerte | termijn | handmatig | credit
                'source_id'    => $fk(),
                'period_start' => ['type' => 'DATE', 'null' => true],
                'period_end'   => ['type' => 'DATE', 'null' => true],
            ]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey('invoice_id');
            $this->forge->createTable('invoice_items');
        }

        if (! $this->db->tableExists('invoice_payments')) {
            $this->forge->addField($id + [
                'invoice_id' => $fk(false),
                'date'       => ['type' => 'DATE'],
                'amount'     => $money(false),
                'method'     => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'bank'], // bank | contant | pin | creditnota | bunq
                'reference'  => $str(255),
                'user_id'    => $fk(),
                'created_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey('invoice_id');
            $this->forge->createTable('invoice_payments');
        }

        if (! $this->db->fieldExists('invoice_id', 'invoice_lines')) {
            $this->forge->addColumn('invoice_lines', ['invoice_id' => $fk()]);
        }
        if (! $this->db->fieldExists('invoice_id', 'time_entries')) {
            $this->forge->addColumn('time_entries', ['invoice_id' => $fk()]);
        }
        if (! $this->db->fieldExists('vat_number', 'customers')) {
            $this->forge->addColumn('customers', [
                'vat_number'    => $str(30),
                'invoice_email' => $str(255),
            ]);
        }
    }

    public function down(): void
    {
        foreach (['invoice_payments', 'invoice_items', 'invoices'] as $t) {
            $this->forge->dropTable($t, true);
        }
        $this->forge->dropColumn('invoice_lines', ['invoice_id']);
        $this->forge->dropColumn('time_entries', ['invoice_id']);
        $this->forge->dropColumn('customers', ['vat_number', 'invoice_email']);
    }
}
