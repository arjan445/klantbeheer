<?php

namespace App\Controllers;

use App\Libraries\Bank;
use App\Libraries\Bunq;
use App\Libraries\Invoices;
use App\Libraries\Network;
use App\Libraries\Setting;
use App\Models\BankAccountModel;
use App\Models\BankTransactionModel;
use App\Models\InvoiceModel;
use App\Models\PurchaseDocModel;
use Throwable;

/** Bank (bunq, alleen lezen): mutaties en koppelingen met facturen */
class BankController extends BaseController
{
    public const TABS = ['open' => 'Te koppelen', 'gekoppeld' => 'Gekoppeld', 'alles' => 'Alles'];

    public function index()
    {
        if (! Bank::ready()) {
            return $this->back('Draai eerst de migratie voor inkoop en bank (Beheer › Onderhoud).', 'error', site_url('beheer/onderhoud'));
        }
        $tab = (string) ($this->request->getGet('tab') ?: 'open');
        $tab = isset(self::TABS[$tab]) ? $tab : 'open';
        $acc = (int) $this->request->getGet('rekening');
        $q   = model(BankTransactionModel::class)->select('bank_transactions.*, bank_accounts.name AS account_name')
            ->join('bank_accounts', 'bank_accounts.id = bank_transactions.account_id');
        if ($tab === 'open') {
            $q->where('match_type', null);
        } elseif ($tab === 'gekoppeld') {
            $q->where('match_type IS NOT NULL', null, false);
        }
        if ($acc) {
            $q->where('account_id', $acc);
        }
        $rows = $q->orderBy('suggest_type IS NULL', 'ASC', false)->orderBy('date', 'DESC')->orderBy('bank_transactions.id', 'DESC')->findAll(400);

        // Doelen voor de koppelingen (naam en bedrag)
        $salesIds = $purchIds = [];
        foreach ($rows as $r) {
            foreach ([['match_type', 'match_id'], ['suggest_type', 'suggest_id']] as [$t, $i]) {
                if ($r[$t] === 'verkoop' && $r[$i]) {
                    $salesIds[] = (int) $r[$i];
                } elseif ($r[$t] === 'inkoop' && $r[$i]) {
                    $purchIds[] = (int) $r[$i];
                }
            }
        }
        $sales = $salesIds && Invoices::ready() ? array_column(model(InvoiceModel::class)->whereIn('id', array_unique($salesIds))->findAll(), null, 'id') : [];
        $purch = $purchIds ? array_column(model(PurchaseDocModel::class)->whereIn('id', array_unique($purchIds))->findAll(), null, 'id') : [];

        // Keuzelijsten voor handmatig koppelen
        $openSales = Invoices::ready() ? model(InvoiceModel::class)->where('status', 'open')->orderBy('invoice_date', 'DESC')->findAll(300) : [];
        $openPurch = model(PurchaseDocModel::class)->where('paid_at', null)->where('total_incl IS NOT NULL', null, false)
            ->groupStart()->where('state', null)->orWhereNotIn('state', ['paid', 'pending_payment'])->groupEnd()
            ->orderBy('date', 'DESC')->findAll(300);

        return $this->page('bank/index', [
            'tab'       => $tab,
            'rows'      => $rows,
            'accounts'  => model(BankAccountModel::class)->orderBy('name')->findAll(),
            'account'   => $acc,
            'sales'     => $sales,
            'purch'     => $purch,
            'openSales' => $openSales,
            'openPurch' => $openPurch,
            'counts'    => [
                'open'    => model(BankTransactionModel::class)->where('match_type', null)->countAllResults(),
                'suggest' => model(BankTransactionModel::class)->where('match_type', null)->where('suggest_type IS NOT NULL', null, false)->countAllResults(),
            ],
            'connected' => Bunq::connected(),
            'syncedAt'  => Setting::get('bank.syncedAt'),
            'ledgers'   => \App\Libraries\Ledgers::all(),
        ], 'Bank');
    }

    public function sync()
    {
        @set_time_limit(300);
        try {
            $r = Bank::sync();
        } catch (Throwable $e) {
            return $this->back('Ophalen mislukt: ' . $e->getMessage(), 'error', site_url('bank'));
        }

        return $this->back($r['new'] . ' nieuwe mutaties, ' . $r['auto'] . ' automatisch gekoppeld, ' . $r['suggest'] . ' voorstellen.', 'message', site_url('bank'));
    }

    /** Koppelen: target = "verkoop:12" | "inkoop:34" (of voorstel bevestigen) */
    public function link($id)
    {
        $t = $this->findOr404(BankTransactionModel::class, $id);
        $target = (string) $this->request->getPost('target');
        if ($target === '' && $t['suggest_type']) {
            $target = $t['suggest_type'] . ':' . $t['suggest_id'];
        }
        if (! preg_match('/^(verkoop|inkoop):(\d+)$/', $target, $m)) {
            return $this->back('Kies een factuur om te koppelen.', 'error', $this->ret());
        }
        try {
            Bank::link((int) $id, $m[1], (int) $m[2], 'hand');
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', $this->ret());
        }

        return $this->back('Gekoppeld.', 'message', $this->ret());
    }

    public function ignore($id)
    {
        $this->findOr404(BankTransactionModel::class, $id);
        try {
            Bank::link((int) $id, 'genegeerd', 0, 'hand');
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', $this->ret());
        }

        return $this->back('Gemarkeerd als niet te koppelen.', 'message', $this->ret());
    }

    /** Direct op een grootboekrekening boeken (bankkosten, privé, belastingen, ...) */
    public function book($id)
    {
        $this->findOr404(BankTransactionModel::class, $id);
        try {
            Bank::link((int) $id, 'grootboek', 0, 'hand', (string) $this->request->getPost('ledger'));
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', $this->ret());
        }

        return $this->back('Geboekt op ' . \App\Libraries\Ledgers::label((string) $this->request->getPost('ledger')) . '.', 'message', $this->ret());
    }

    public function unlink($id)
    {
        $this->findOr404(BankTransactionModel::class, $id);
        Bank::unlink((int) $id);

        return $this->back('Koppeling ongedaan gemaakt.', 'message', $this->ret());
    }

    private function ret(): string
    {
        $r = (string) $this->request->getPost('return');

        return str_starts_with($r, site_url()) ? $r : site_url('bank');
    }

    // ------------------------------------------------------------------ instellingen

    public function settings()
    {
        if (! Bank::ready()) {
            return $this->back('Draai eerst de migratie voor inkoop en bank (Beheer › Onderhoud).', 'error', site_url('beheer/onderhoud'));
        }
        if ($this->request->is('post')) {
            $newKey = trim((string) $this->request->getPost('api_key'));
            Network::saveSecretIf('bank.apiKey', $newKey, (bool) $this->request->getPost('api_key_clear'));
            Setting::set('bank.env', $this->request->getPost('env') === 'sandbox' ? 'sandbox' : 'production');
            Setting::set('bank.ips', preg_replace('/[^0-9a-fA-F.:,* ]/', '', (string) $this->request->getPost('ips')));
            Setting::set('bank.days', (string) max(7, min(730, (int) $this->request->getPost('days'))));
            Setting::set('bank.autoMatch', $this->request->getPost('auto') ? '1' : '0');
            foreach (model(BankAccountModel::class)->findAll() as $a) {
                model(BankAccountModel::class)->update($a['id'], ['active' => in_array((string) $a['id'], (array) $this->request->getPost('active'), true) ? 1 : 0]);
            }
            if ($this->request->getPost('api_key_clear')) {
                foreach (['bunq.installationToken', 'bunq.sessionToken', 'bunq.privateKey'] as $k) {
                    Setting::set($k, null);
                }
                Setting::set('bunq.userId', '');
            }
            if ($newKey !== '' || $this->request->getPost('connect')) {
                try {
                    $u = Bunq::connect();

                    return $this->back('Verbonden met bunq als ' . ($u['display_name'] ?? $u['name'] ?? 'gebruiker ' . $u['id']) . '. Haal nu de mutaties op.', 'message', site_url('bank/instellingen'));
                } catch (Throwable $e) {
                    return $this->back('Verbinden met bunq mislukt: ' . $e->getMessage(), 'error', site_url('bank/instellingen'));
                }
            }

            return $this->back('Instellingen opgeslagen.', 'message', site_url('bank/instellingen'));
        }

        return $this->page('bank/settings', [
            'keySet'    => Bunq::configured(),
            'connected' => Bunq::connected(),
            'user'      => (string) Setting::get('bunq.userName', ''),
            'env'       => (string) Setting::get('bank.env', 'production'),
            'ips'       => (string) Setting::get('bank.ips', ''),
            'days'      => (int) Setting::get('bank.days', '90'),
            'auto'      => Setting::get('bank.autoMatch', '1') === '1',
            'accounts'  => model(BankAccountModel::class)->orderBy('name')->findAll(),
            'serverIp'  => $_SERVER['SERVER_ADDR'] ?? '',
        ], 'Bank-instellingen');
    }
}
