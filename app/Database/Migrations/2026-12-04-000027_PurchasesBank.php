<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Deel 3: eigen inkoopadministratie en de bank (bunq, alleen lezen).
 *
 *  - ledger_accounts: eigen rekeningschema (basis; deel 4 breidt uit met balans en omzet).
 *    Inkoopregels verwijzen ernaar als ledger_id "gb:<code>".
 *  - purchase_docs: herkenning (AI/UBL), controle en boeken, betaalstatus, bestand.
 *  - purchase_doc_lines: btw-code.
 *  - purchase_suppliers: wat we van een leverancier geleerd hebben (btw-nr, IBAN, grootboek).
 *  - bank_accounts / bank_transactions: rekeningen en mutaties, gekoppeld aan facturen.
 */
class PurchasesBank extends Migration
{
    public function up(): void
    {
        $id    = ['id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true]];
        $ts    = ['created_at' => ['type' => 'DATETIME', 'null' => true], 'updated_at' => ['type' => 'DATETIME', 'null' => true]];
        $fk    = static fn (bool $null = true) => ['type' => 'INT', 'unsigned' => true, 'null' => $null];
        $money = static fn () => ['type' => 'DECIMAL', 'constraint' => '12,2', 'null' => true];
        $str   = static fn (int $len) => ['type' => 'VARCHAR', 'constraint' => $len, 'null' => true];

        if (! $this->db->tableExists('ledger_accounts')) {
            $this->forge->addField($id + [
                'code'     => ['type' => 'VARCHAR', 'constraint' => 10],
                'name'     => ['type' => 'VARCHAR', 'constraint' => 150],
                'category' => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'kosten'], // kosten | inkoop | omzet | activa | passiva
                'kind'     => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'overig'], // materiaal | kleinmateriaal | overig
                'vat_code' => ['type' => 'VARCHAR', 'constraint' => 8, 'default' => '21'],
                'active'   => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            ] + $ts);
            $this->forge->addPrimaryKey('id');
            $this->forge->addUniqueKey('code');
            $this->forge->createTable('ledger_accounts');

            $now  = date('Y-m-d H:i:s');
            $rows = [
                ['0200', 'Inventaris en apparatuur (investering)', 'activa', 'overig'],
                ['0300', 'Vervoermiddelen (investering)', 'activa', 'overig'],
                ['4000', 'Gereedschap (onder € 450)', 'kosten', 'overig'],
                ['4100', 'Huisvestingskosten', 'kosten', 'overig'],
                ['4200', 'Auto: brandstof en laden', 'kosten', 'overig'],
                ['4210', 'Auto: onderhoud en reparatie', 'kosten', 'overig'],
                ['4220', 'Auto: lease, verzekering en belasting', 'kosten', 'overig'],
                ['4300', 'Telefoon en internet', 'kosten', 'overig'],
                ['4310', 'Software en abonnementen', 'kosten', 'overig'],
                ['4400', 'Kantoorbenodigdheden', 'kosten', 'overig'],
                ['4500', 'Reclame en website', 'kosten', 'overig'],
                ['4600', 'Representatie en relatiegeschenken', 'kosten', 'overig'],
                ['4610', 'Reis- en verblijfkosten', 'kosten', 'overig'],
                ['4620', 'Opleiding en vakliteratuur', 'kosten', 'overig'],
                ['4700', 'Verzekeringen', 'kosten', 'overig'],
                ['4800', 'Advies- en administratiekosten', 'kosten', 'overig'],
                ['4900', 'Bankkosten', 'kosten', 'overig'],
                ['4990', 'Overige kosten', 'kosten', 'overig'],
                ['7000', 'Inkoop materiaal', 'inkoop', 'materiaal'],
                ['7010', 'Kleinmateriaal', 'inkoop', 'kleinmateriaal'],
                ['7020', 'Inkoop licenties en abonnementen (doorverkoop)', 'inkoop', 'overig'],
                ['7030', 'Onderaanneming', 'inkoop', 'overig'],
            ];
            $this->db->table('ledger_accounts')->insertBatch(array_map(static fn ($r) => [
                'code' => $r[0], 'name' => $r[1], 'category' => $r[2], 'kind' => $r[3], 'vat_code' => $r[0] === '4900' ? 'vrij' : '21', 'active' => 1, 'created_at' => $now, 'updated_at' => $now,
            ], $rows));
        }

        if (! $this->db->fieldExists('review', 'purchase_docs')) {
            $this->forge->addColumn('purchase_docs', [
                'review'        => ['type' => 'VARCHAR', 'constraint' => 12, 'null' => true], // nieuw | herkend | geboekt (null = uit Moneybird)
                'supplier_id'   => $fk(),
                'supplier_vat'  => $str(30),
                'supplier_iban' => $str(40),
                'supplier_kvk'  => $str(20),
                'currency'      => ['type' => 'VARCHAR', 'constraint' => 3, 'default' => 'EUR'],
                'total_vat'     => $money(),
                'file_name'     => $str(255),
                'file_mime'     => $str(80),
                'file_hash'     => $str(64),
                'ai_json'       => ['type' => 'MEDIUMTEXT', 'null' => true],
                'ai_error'      => $str(500),
                'ai_at'         => ['type' => 'DATETIME', 'null' => true],
                'mail_from'     => $str(255),
                'mail_subject'  => $str(255),
                'notes'         => ['type' => 'TEXT', 'null' => true],
                'paid_total'    => $money(),
                'paid_at'       => ['type' => 'DATE', 'null' => true],
                'paid_method'   => $str(20),
                'booked_at'     => ['type' => 'DATETIME', 'null' => true],
                'booked_by'     => $fk(),
            ]);
            $this->forge->addKey('file_hash');
            $this->forge->processIndexes('purchase_docs');
        }
        if (! $this->db->fieldExists('vat_code', 'purchase_doc_lines')) {
            $this->forge->addColumn('purchase_doc_lines', ['vat_code' => ['type' => 'VARCHAR', 'constraint' => 8, 'null' => true]]);
        }

        if (! $this->db->tableExists('purchase_suppliers')) {
            $this->forge->addField($id + [
                'name'        => ['type' => 'VARCHAR', 'constraint' => 255],
                'vat'         => $str(30),
                'iban'        => $str(40),
                'kvk'         => $str(20),
                'ledger_code' => $str(10),   // gebruikelijk grootboek
                'doc_count'   => ['type' => 'INT', 'default' => 0],
                'notes'       => ['type' => 'TEXT', 'null' => true], // geleerde regels: omschrijving => grootboek (JSON)
            ] + $ts);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey('vat');
            $this->forge->addKey('iban');
            $this->forge->createTable('purchase_suppliers');
        }

        if (! $this->db->tableExists('bank_accounts')) {
            $this->forge->addField($id + [
                'source'      => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'bunq'],
                'external_id' => ['type' => 'VARCHAR', 'constraint' => 40],
                'iban'        => $str(40),
                'name'        => $str(150),
                'balance'     => $money(),
                'currency'    => ['type' => 'VARCHAR', 'constraint' => 3, 'default' => 'EUR'],
                'active'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                'synced_at'   => ['type' => 'DATETIME', 'null' => true],
            ] + $ts);
            $this->forge->addPrimaryKey('id');
            $this->forge->addUniqueKey(['source', 'external_id']);
            $this->forge->createTable('bank_accounts');
        }
        if (! $this->db->tableExists('bank_transactions')) {
            $this->forge->addField($id + [
                'account_id'        => $fk(false),
                'external_id'       => ['type' => 'VARCHAR', 'constraint' => 40],
                'date'              => ['type' => 'DATE'],
                'booked_at'         => ['type' => 'DATETIME', 'null' => true],
                'amount'            => ['type' => 'DECIMAL', 'constraint' => '12,2'],
                'currency'          => ['type' => 'VARCHAR', 'constraint' => 3, 'default' => 'EUR'],
                'counterparty'      => $str(255),
                'counterparty_iban' => $str(40),
                'description'       => ['type' => 'TEXT', 'null' => true],
                'type'              => $str(30),
                'match_type'        => $str(12), // verkoop | inkoop | genegeerd
                'match_id'          => $fk(),
                'match_by'          => $str(8),  // auto | hand
                'suggest_type'      => $str(12),
                'suggest_id'        => $fk(),
                'suggest_why'       => $str(120),
            ] + $ts);
            $this->forge->addPrimaryKey('id');
            $this->forge->addUniqueKey(['account_id', 'external_id']);
            $this->forge->addKey('date');
            $this->forge->addKey('match_type');
            $this->forge->createTable('bank_transactions');
        }
    }

    public function down(): void
    {
        foreach (['bank_transactions', 'bank_accounts', 'purchase_suppliers', 'ledger_accounts'] as $t) {
            $this->forge->dropTable($t, true);
        }
        $this->forge->dropColumn('purchase_docs', ['review', 'supplier_id', 'supplier_vat', 'supplier_iban', 'supplier_kvk', 'currency', 'total_vat', 'file_name', 'file_mime', 'file_hash',
            'ai_json', 'ai_error', 'ai_at', 'mail_from', 'mail_subject', 'notes', 'paid_total', 'paid_at', 'paid_method', 'booked_at', 'booked_by']);
        $this->forge->dropColumn('purchase_doc_lines', ['vat_code']);
    }
}
