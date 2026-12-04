<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Deel 5: overstap van Moneybird.
 *
 *  - quotes: eigen offertes versturen (nummer, geldigheid, PDF, mail) en online akkoord
 *    via een persoonlijke link (token), met wie/wanneer/IP.
 */
class Switchover extends Migration
{
    public function up(): void
    {
        if (! $this->db->fieldExists('number', 'quotes')) {
            $this->forge->addColumn('quotes', [
                'number'      => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
                'intro'       => ['type' => 'TEXT', 'null' => true],
                'quote_date'  => ['type' => 'DATE', 'null' => true],
                'valid_until' => ['type' => 'DATE', 'null' => true],
                'sent_at'     => ['type' => 'DATETIME', 'null' => true],
                'sent_to'     => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'token'       => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
                'viewed_at'   => ['type' => 'DATETIME', 'null' => true],
                'answered_at' => ['type' => 'DATETIME', 'null' => true],
                'answered_by' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'answer_ip'   => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
                'answer_note' => ['type' => 'TEXT', 'null' => true],
                'pdf_path'    => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'log'         => ['type' => 'TEXT', 'null' => true],
            ]);
            $this->forge->addUniqueKey('number');
            $this->forge->addUniqueKey('token');
            $this->forge->processIndexes('quotes');
        }
    }

    public function down(): void
    {
        $this->forge->dropColumn('quotes', ['number', 'intro', 'quote_date', 'valid_until', 'sent_at', 'sent_to', 'token', 'viewed_at', 'answered_at', 'answered_by', 'answer_ip', 'answer_note', 'pdf_path', 'log']);
    }
}
