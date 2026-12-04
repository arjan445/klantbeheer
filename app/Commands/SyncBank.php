<?php

namespace App\Commands;

use App\Libraries\Bank;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Bankmutaties uit bunq ophalen en aan facturen koppelen.
 * Cron, bijv. elk uur:  25 * * * *  cd /pad && php spark klantbeheer:bank
 */
class SyncBank extends BaseCommand
{
    protected $group       = 'Klantbeheer';
    protected $name        = 'klantbeheer:bank';
    protected $description = 'Haal bankmutaties op uit bunq en koppel ze aan facturen.';

    public function run(array $params)
    {
        $msg = Bank::cron();
        CLI::write($msg, str_contains($msg, 'mislukt') ? 'red' : 'green');

        return EXIT_SUCCESS;
    }
}
