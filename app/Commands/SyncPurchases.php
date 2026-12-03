<?php

namespace App\Commands;

use App\Libraries\Purchases;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Inkoopfacturen en bonnetjes uit Moneybird ophalen (laatste 3 maanden).
 * Cron, bijv. elk uur:  15 * * * *  cd /pad && php spark klantbeheer:inkoop
 */
class SyncPurchases extends BaseCommand
{
    protected $group       = 'Klantbeheer';
    protected $name        = 'klantbeheer:inkoop';
    protected $description = 'Haal inkoopfacturen en bonnetjes uit Moneybird op.';

    public function run(array $params)
    {
        $msg = Purchases::cron();
        CLI::write($msg, str_contains($msg, 'mislukt') ? 'red' : 'green');

        return str_contains($msg, 'mislukt') ? EXIT_ERROR : EXIT_SUCCESS;
    }
}
