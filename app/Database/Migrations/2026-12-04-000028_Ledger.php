<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Deel 4: dubbel boekhouden.
 *
 *  - ledger_accounts: balans-, btw- en omzetrekeningen erbij.
 *  - journal_entries / journal_lines: het journaal. Boekingen uit verkoopfacturen, ontvangsten,
 *    inkoop, de bank en memoriaal. Bedrag per regel met teken: + debet, - credit.
 *    Regels krijgen de btw-rubriek (1a, 1b, 1e, 2a, 4b, 5b) mee voor de aangifte.
 *  - vat_returns: vastgelegde btw-aangiftes; daarmee wordt de periode afgesloten.
 *  - bank_accounts.ledger_code, bank_transactions.ledger_code (direct op een rekening boeken).
 */
class Ledger extends Migration
{
    public function up(): void
    {
        $id  = ['id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true]];
        $now = date('Y-m-d H:i:s');

        $accounts = [
            ['0900', 'Eigen vermogen', 'passiva', 'overig', 'vrij'],
            ['0910', 'Privé-opnamen', 'passiva', 'overig', 'vrij'],
            ['0920', 'Privé-stortingen', 'passiva', 'overig', 'vrij'],
            ['1000', 'Kas', 'activa', 'overig', 'vrij'],
            ['1050', 'Kruisposten (overboekingen eigen rekeningen)', 'activa', 'overig', 'vrij'],
            ['1100', 'Bank', 'activa', 'overig', 'vrij'],
            ['1110', 'Spaarrekening', 'activa', 'overig', 'vrij'],
            ['1300', 'Debiteuren', 'activa', 'overig', 'vrij'],
            ['1500', 'Te vorderen btw (voorbelasting)', 'activa', 'overig', 'vrij'],
            ['1510', 'Af te dragen btw hoog tarief', 'passiva', 'overig', 'vrij'],
            ['1511', 'Af te dragen btw laag tarief', 'passiva', 'overig', 'vrij'],
            ['1520', 'Af te dragen btw verlegd', 'passiva', 'overig', 'vrij'],
            ['1590', 'Btw-afdracht (rekening-courant Belastingdienst)', 'passiva', 'overig', 'vrij'],
            ['1600', 'Crediteuren', 'passiva', 'overig', 'vrij'],
            ['2999', 'Nog te verwerken (vraagposten)', 'activa', 'overig', 'vrij'],
            ['4980', 'Oninbare debiteuren', 'kosten', 'overig', 'vrij'],
            ['8000', 'Omzet hoog tarief (21%)', 'omzet', 'overig', '21'],
            ['8010', 'Omzet laag tarief (9%)', 'omzet', 'overig', '9'],
            ['8020', 'Omzet 0%', 'omzet', 'overig', '0'],
            ['8030', 'Omzet btw verlegd', 'omzet', 'overig', 'verlegd'],
            ['8040', 'Omzet vrijgesteld', 'omzet', 'overig', 'vrij'],
            ['9999', 'Afrondingsverschillen', 'kosten', 'overig', 'vrij'],
        ];
        $have = array_column($this->db->table('ledger_accounts')->select('code')->get()->getResultArray(), 'code');
        $add  = [];
        foreach ($accounts as $a) {
            if (! in_array($a[0], $have, true)) {
                $add[] = ['code' => $a[0], 'name' => $a[1], 'category' => $a[2], 'kind' => $a[3], 'vat_code' => $a[4], 'active' => 1, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        if ($add) {
            $this->db->table('ledger_accounts')->insertBatch($add);
        }

        if (! $this->db->tableExists('journal_entries')) {
            $this->forge->addField($id + [
                'date'        => ['type' => 'DATE'],
                'journal'     => ['type' => 'VARCHAR', 'constraint' => 12], // verkoop | inkoop | bank | memoriaal | begin
                'source'      => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => true], // factuur | ontvangst | inkoop | inkoopbetaling | bank | btw | null (handmatig)
                'source_id'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'description' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'reference'   => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => true],
                'hash'        => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
                'late'        => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0], // na afsluiten in de eerste open periode gezet
                'user_id'     => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'created_at'  => ['type' => 'DATETIME', 'null' => true],
                'updated_at'  => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey('date');
            $this->forge->addKey(['source', 'source_id']);
            $this->forge->createTable('journal_entries');
        }
        if (! $this->db->tableExists('journal_lines')) {
            $this->forge->addField($id + [
                'entry_id'     => ['type' => 'INT', 'unsigned' => true],
                'account_code' => ['type' => 'VARCHAR', 'constraint' => 10],
                'amount'       => ['type' => 'DECIMAL', 'constraint' => '12,2'], // + debet, - credit
                'description'  => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'relation'     => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true], // C<klant-id> | S<leverancier-id>
                'vat_box'      => ['type' => 'VARCHAR', 'constraint' => 3, 'null' => true],
                'vat_part'     => ['type' => 'VARCHAR', 'constraint' => 4, 'null' => true], // base | vat
            ]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey('entry_id');
            $this->forge->addKey('account_code');
            $this->forge->createTable('journal_lines');
        }
        if (! $this->db->tableExists('vat_returns')) {
            $this->forge->addField($id + [
                'period_start' => ['type' => 'DATE'],
                'period_end'   => ['type' => 'DATE'],
                'boxes'        => ['type' => 'TEXT'], // JSON
                'total'        => ['type' => 'DECIMAL', 'constraint' => '12,2'],
                'entry_id'     => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'user_id'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
                'created_at'   => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addUniqueKey('period_start');
            $this->forge->createTable('vat_returns');
        }
        if (! $this->db->fieldExists('ledger_code', 'bank_accounts')) {
            $this->forge->addColumn('bank_accounts', ['ledger_code' => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true]]);
        }
        if (! $this->db->fieldExists('ledger_code', 'bank_transactions')) {
            $this->forge->addColumn('bank_transactions', ['ledger_code' => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true]]);
        }
    }

    public function down(): void
    {
        foreach (['vat_returns', 'journal_lines', 'journal_entries'] as $t) {
            $this->forge->dropTable($t, true);
        }
        $this->forge->dropColumn('bank_accounts', ['ledger_code']);
        $this->forge->dropColumn('bank_transactions', ['ledger_code']);
    }
}
