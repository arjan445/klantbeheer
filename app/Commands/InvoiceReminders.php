<?php

namespace App\Commands;

use App\Libraries\Invoices;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Automatische betalingsherinneringen voor verlopen facturen (als ingeschakeld).
 * Cron, bijv. dagelijks:  40 9 * * *  cd /pad && php spark klantbeheer:facturen
 */
class InvoiceReminders extends BaseCommand
{
    protected $group       = 'Klantbeheer';
    protected $name        = 'klantbeheer:facturen';
    protected $description = 'Verstuur betalingsherinneringen voor verlopen facturen.';

    public function run(array $params)
    {
        if (! Invoices::ready()) {
            CLI::write('Migratie voor facturen is nog niet gedraaid.', 'yellow');

            return EXIT_SUCCESS;
        }
        $msg = Invoices::cron();
        CLI::write($msg, str_contains($msg, 'mislukt') ? 'red' : 'green');

        return EXIT_SUCCESS;
    }
}
