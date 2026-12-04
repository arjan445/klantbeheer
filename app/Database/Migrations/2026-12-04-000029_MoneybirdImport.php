<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Import van een periode uit Moneybird (verkoop, inkoop, memoriaal, bank).
 *
 *  - invoices.external_id / invoice_payments.external_id: "mb:<id>", om bij opnieuw importeren bij te werken.
 *  - purchase_docs.paid_ref: de Moneybird-bankmutatie van een betaling.
 *  - mb_journal_docs: memoriaalboekingen uit Moneybird (het journaal maakt er boekingen van,
 *    met de grootboek-vertaling uit Boekhouding › Instellingen).
 *  - bank_transactions.ledger_code breder ("mb:<grootboek-id>").
 */
class MoneybirdImport extends Migration
{
    public function up(): void
    {
        if (! $this->db->fieldExists('external_id', 'invoices')) {
            $this->forge->addColumn('invoices', ['external_id' => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true]]);
            $this->forge->addKey('external_id');
            $this->forge->processIndexes('invoices');
        }
        if (! $this->db->fieldExists('external_id', 'invoice_payments')) {
            $this->forge->addColumn('invoice_payments', ['external_id' => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true]]);
        }
        if (! $this->db->fieldExists('paid_ref', 'purchase_docs')) {
            $this->forge->addColumn('purchase_docs', ['paid_ref' => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true]]);
        }
        $this->forge->modifyColumn('bank_transactions', ['ledger_code' => ['name' => 'ledger_code', 'type' => 'VARCHAR', 'constraint' => 40, 'null' => true]]);
        if (! $this->db->tableExists('mb_journal_docs')) {
            $this->forge->addField([
                'id'          => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
                'external_id' => ['type' => 'VARCHAR', 'constraint' => 40],
                'date'        => ['type' => 'DATE'],
                'reference'   => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'entries'     => ['type' => 'TEXT'], // JSON: [{ledger, debit, credit, description}]
                'created_at'  => ['type' => 'DATETIME', 'null' => true],
                'updated_at'  => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addUniqueKey('external_id');
            $this->forge->createTable('mb_journal_docs');
        }
    }

    public function down(): void
    {
        $this->forge->dropTable('mb_journal_docs', true);
        $this->forge->dropColumn('invoices', ['external_id']);
        $this->forge->dropColumn('invoice_payments', ['external_id']);
        $this->forge->dropColumn('purchase_docs', ['paid_ref']);
    }
}
