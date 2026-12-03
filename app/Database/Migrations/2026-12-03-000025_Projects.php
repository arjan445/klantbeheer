<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Projecten & nacalculatie, en de basis van de eigen inkoopadministratie.
 *
 *  - projects: project met nummer, klant, locatie, status.
 *  - quotes: project_id en soort (offerte naar de klant | interne calculatie).
 *  - time_entries: project_id (uren op het project).
 *  - purchase_docs / purchase_doc_lines: inkoopfacturen en bonnetjes met regels,
 *    grootboek, soort (materiaal | kleinmateriaal | overig) en project. Eerste bron
 *    is Moneybird; upload/mail/UBL volgen op dezelfde tabellen.
 *  - project_costs: overige kosten op een project (onderaanneming, huur …).
 */
class Projects extends Migration
{
    public function up(): void
    {
        $id = ['id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true]];
        $ts = ['created_at' => ['type' => 'DATETIME', 'null' => true], 'updated_at' => ['type' => 'DATETIME', 'null' => true]];
        $fk = static fn (bool $null = true) => ['type' => 'INT', 'unsigned' => true, 'null' => $null];
        $money = static fn (bool $null = true) => ['type' => 'DECIMAL', 'constraint' => '12,2', 'null' => $null];

        if (! $this->db->tableExists('projects')) {
            $this->forge->addField($id + [
                'number'      => ['type' => 'VARCHAR', 'constraint' => 20],
                'customer_id' => $fk(false),
                'site_id'     => $fk(),
                'title'       => ['type' => 'VARCHAR', 'constraint' => 255],
                'status'      => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'offerte'], // offerte | lopend | opgeleverd | afgesloten | vervallen
                'start_date'  => ['type' => 'DATE', 'null' => true],
                'end_date'    => ['type' => 'DATE', 'null' => true],
                'hour_cost'   => $money(),  // eigen kostprijs per uur (leeg = standaard)
                'notes'       => ['type' => 'TEXT', 'null' => true],
                'user_id'     => $fk(),
            ] + $ts);
            $this->forge->addPrimaryKey('id');
            $this->forge->addUniqueKey('number');
            $this->forge->addKey('customer_id');
            $this->forge->createTable('projects');
        }

        if (! $this->db->fieldExists('project_id', 'quotes')) {
            $this->forge->addColumn('quotes', [
                'project_id' => $fk(),
                'kind'       => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'offerte'], // offerte | calculatie
            ]);
        }
        if (! $this->db->fieldExists('project_id', 'time_entries')) {
            $this->forge->addColumn('time_entries', ['project_id' => $fk()]);
        }

        if (! $this->db->tableExists('purchase_docs')) {
            $this->forge->addField($id + [
                'source'        => ['type' => 'VARCHAR', 'constraint' => 20],            // moneybird | upload | mail | ubl
                'external_id'   => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
                'kind'          => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'invoice'], // invoice | receipt
                'supplier_name' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'supplier_ref'  => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
                'reference'     => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'date'          => ['type' => 'DATE', 'null' => true],
                'due_date'      => ['type' => 'DATE', 'null' => true],
                'total_excl'    => $money(),
                'total_incl'    => $money(),
                'state'         => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
                'file_path'     => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            ] + $ts);
            $this->forge->addPrimaryKey('id');
            $this->forge->addUniqueKey(['source', 'external_id']);
            $this->forge->addKey('date');
            $this->forge->createTable('purchase_docs');
        }

        if (! $this->db->tableExists('purchase_doc_lines')) {
            $this->forge->addField($id + [
                'doc_id'         => $fk(false),
                'external_id'    => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
                'description'    => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
                'quantity'       => ['type' => 'DECIMAL', 'constraint' => '12,3', 'null' => true],
                'price'          => ['type' => 'DECIMAL', 'constraint' => '12,4', 'null' => true],
                'total_excl'     => $money(false),
                'ledger_id'      => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
                'ledger_name'    => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true],
                'project_id'     => $fk(),
                'project_set_by' => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true], // hand | auto
            ] + $ts);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey('doc_id');
            $this->forge->addKey('project_id');
            $this->forge->addKey('ledger_id');
            $this->forge->createTable('purchase_doc_lines');
        }

        if (! $this->db->tableExists('project_costs')) {
            $this->forge->addField($id + [
                'project_id'  => $fk(false),
                'date'        => ['type' => 'DATE'],
                'category'    => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'overig'], // overig | onderaanneming | materiaal
                'description' => ['type' => 'VARCHAR', 'constraint' => 255],
                'amount'      => $money(false),
            ] + $ts);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey('project_id');
            $this->forge->createTable('project_costs');
        }
    }

    public function down(): void
    {
        foreach (['project_costs', 'purchase_doc_lines', 'purchase_docs', 'projects'] as $t) {
            $this->forge->dropTable($t, true);
        }
        $this->forge->dropColumn('quotes', ['project_id', 'kind']);
        $this->forge->dropColumn('time_entries', ['project_id']);
    }
}
