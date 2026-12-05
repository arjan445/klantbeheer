<?php

namespace App\Controllers;

use App\Libraries\Billing as BillingLib;
use App\Libraries\Moneybird;
use App\Models\CustomerModel;
use App\Models\DeviceModel;
use App\Models\InvoiceLineModel;
use App\Models\SiteModel;
use App\Models\SubscriptionModel;

class Customers extends BaseController
{
    private const FIELDS = ['name', 'contact_name', 'email', 'phone', 'address', 'zipcode', 'city', 'moneybird_contact_id', 'notes', 'vat_number', 'invoice_email'];

    private const RULES = [
        'name'                 => 'required|max_length[255]',
        'email'                => 'permit_empty|valid_email',
        'moneybird_contact_id' => 'permit_empty|numeric|max_length[32]',
    ];

    public function index()
    {
        $db = db_connect();
        $customers = model(CustomerModel::class)
            ->select('customers.*,
                (SELECT COUNT(*) FROM sites WHERE sites.customer_id = customers.id) AS site_count,
                (SELECT COUNT(*) FROM subscriptions WHERE subscriptions.customer_id = customers.id AND subscriptions.status = \'active\') AS sub_count,
                (SELECT COUNT(*) FROM devices WHERE devices.customer_id = customers.id) AS device_count')
            ->orderBy('active', 'DESC')->orderBy('name')
            ->findAll();

        return $this->page('customers/index', [
            'customers' => $customers,
            'network'   => user_can('vault.view') ? \App\Libraries\Network::byCustomer() : null,
            'dupCount'  => user_can('customers.manage') ? array_sum(array_map(static fn ($g) => count($g['ids']) - 1, \App\Libraries\CustomerMerge::duplicates())) : 0,
        ], 'Klanten');
    }

    /**
     * Zoekgegevens voor het klant-zoekveld (alle keuzelijsten met klanten):
     * naam, contactpersoon, plaats en adressen van de locaties.
     */
    public function pick()
    {
        $sites = [];
        foreach (model(SiteModel::class)->select('customer_id, name, address, zipcode, city')->findAll() as $s) {
            $sites[(int) $s['customer_id']][] = trim($s['name'] . ' ' . $s['address'] . ' ' . $s['zipcode'] . ' ' . $s['city']);
        }
        $out = [];
        foreach (model(CustomerModel::class)->select('id, name, contact_name, address, zipcode, city, active, internal')->findAll() as $c) {
            $out[(int) $c['id']] = [
                'c' => (string) $c['contact_name'],
                'p' => (string) $c['city'],
                'x' => trim($c['address'] . ' ' . $c['zipcode'] . ' ' . implode(' ', $sites[(int) $c['id']] ?? [])),
                'a' => (int) $c['active'],
            ];
        }

        return $this->response->setJSON($out)->setHeader('Cache-Control', 'private, max-age=60');
    }

    public function show($id)
    {
        if (! model(CustomerModel::class)->find($id) && ($to = \App\Libraries\CustomerMerge::mergedInto((int) $id))) {
            return redirect()->to(site_url('klanten/' . $to));
        }
        $customer = $this->findOr404(CustomerModel::class, $id);

        $data = [
            'customer' => $customer,
            'sites'    => model(SiteModel::class)->where('customer_id', $id)->orderBy('name')->findAll(),
            'mb'       => new Moneybird(),
        ];

        if (user_can('billing.view')) {
            $data['subscriptions'] = model(SubscriptionModel::class)->withDetails()
                ->where('subscriptions.customer_id', $id)
                ->orderBy('subscriptions.status')->orderBy('services.type')->orderBy('subscriptions.label')
                ->findAll();
            $data['yearly'] = array_sum(array_map(
                static fn ($s) => $s['status'] === 'active' ? BillingLib::yearly($s) : 0,
                $data['subscriptions']
            ));
            $data['domains']  = Domains::overview((int) $id);
            $data['invoices'] = model(InvoiceLineModel::class)->where('customer_id', $id)
                ->orderBy('created_at', 'DESC')->limit(100)->findAll();
        }

        if (user_can('vault.view')) {
            $data['network'] = \App\Libraries\Network::byCustomer((int) $id)[(int) $id] ?? null;
            $data['devices'] = model(DeviceModel::class)->where('customer_id', $id)
                ->orderBy('site_id')->orderBy('type')->orderBy('name')->findAll();
        }

        $data['todos'] = model(\App\Models\TodoModel::class)->open((int) $id);

        if (user_can('billing.view') && \App\Libraries\Invoices::ready()) {
            $data['custInvoices'] = model(\App\Models\InvoiceModel::class)->where('customer_id', $id)
                ->orderBy('invoice_date IS NULL', 'DESC', false)->orderBy('invoice_date', 'DESC')->orderBy('id', 'DESC')->findAll(15);
        }
        if (user_can('billing.view')) {
            $data['projects'] = model(\App\Models\ProjectModel::class)->where('customer_id', $id)
                ->orderBy("CASE WHEN status IN ('offerte','lopend','opgeleverd') THEN 0 ELSE 1 END", '', false)->orderBy('number', 'DESC')->findAll(20);
        }

        if (user_can('hours.manage')) {
            $data['hours'] = model(\App\Models\TimeEntryModel::class)
                ->select('time_entries.*, sites.name AS site_name')
                ->join('sites', 'sites.id = time_entries.site_id', 'left')
                ->where('time_entries.customer_id', $id)
                ->orderBy('date', 'DESC')->orderBy('start_time', 'DESC')->findAll(10);
        }

        return $this->page('customers/show', $data, $customer['name']);
    }

    public function create()
    {
        if (! $this->request->is('post')) {
            return $this->page('customers/form', ['customer' => null], 'Nieuwe klant');
        }

        $post = $this->nullify($this->request->getPost(self::FIELDS));
        if (! $this->validateData($post, self::RULES)) {
            return $this->page('customers/form', ['customer' => $post, 'validation' => true], 'Nieuwe klant');
        }

        $post['active']   = $this->request->getPost('active') ? 1 : 0;
        $post['internal'] = $this->request->getPost('internal') ? 1 : 0;
        $id = model(CustomerModel::class)->insert($post);

        // Meteen een eerste locatie op het klantadres
        if ($this->request->getPost('create_site')) {
            model(SiteModel::class)->insert([
                'customer_id' => $id,
                'name'        => 'Hoofdlocatie',
                'address'     => $post['address'],
                'zipcode'     => $post['zipcode'],
                'city'        => $post['city'],
            ]);
        }

        return $this->back('Klant aangemaakt.', 'message', site_url('klanten/' . $id));
    }

    public function edit($id)
    {
        $customer = $this->findOr404(CustomerModel::class, $id);

        if (! $this->request->is('post')) {
            return $this->page('customers/form', ['customer' => $customer], 'Klant bewerken');
        }

        $post = $this->nullify($this->request->getPost(self::FIELDS));
        if (! $this->validateData($post, self::RULES)) {
            return $this->page('customers/form', ['customer' => $post + ['id' => $id], 'validation' => true], 'Klant bewerken');
        }

        $post['active']   = $this->request->getPost('active') ? 1 : 0;
        $post['internal'] = $this->request->getPost('internal') ? 1 : 0;
        model(CustomerModel::class)->update($id, $post);

        return $this->back('Klant opgeslagen.', 'message', site_url('klanten/' . $id));
    }

    /** Mogelijke dubbele klanten */
    public function duplicates()
    {
        $groups = \App\Libraries\CustomerMerge::duplicates();
        $ids    = array_merge(...array_map(static fn ($g) => $g['ids'], $groups ?: [['ids' => []]]));
        $byId   = $ids ? array_column(model(CustomerModel::class)->whereIn('id', $ids)->findAll(), null, 'id') : [];
        $counts = \App\Libraries\CustomerMerge::counts($ids);
        foreach ($groups as &$g) {
            $g['keep'] = \App\Libraries\CustomerMerge::suggestKeep(array_map(static fn ($i) => $byId[$i], $g['ids']), $counts);
        }
        unset($g);

        return $this->page('customers/duplicates', ['groups' => $groups, 'byId' => $byId, 'counts' => $counts], 'Dubbele klanten');
    }

    public function ignoreDuplicates()
    {
        $ids = array_filter(array_map('intval', (array) $this->request->getPost('ids')));
        if (count($ids) >= 2) {
            \App\Libraries\CustomerMerge::ignore($ids);
        }

        return $this->back('Deze klanten worden niet meer als dubbel voorgesteld.', 'message', site_url('klanten/dubbel'));
    }

    /** Samenvoegen: kiezen welke klant blijft en welke gegevens, dan uitvoeren */
    public function merge()
    {
        $req   = $this->request;
        $keep  = (int) ($req->getPost('keep') ?? $req->getGet('houd') ?? $req->getGet('keep'));
        $drops = array_values(array_unique(array_filter(array_map('intval', (array) ($req->getPost('drops') ?? $req->getGet('met') ?? $req->getGet('drops'))), static fn ($i) => $i > 0 && $i !== $keep)));
        $model = model(CustomerModel::class);

        if ($req->is('post')) {
            $choices = [];
            foreach (array_keys(\App\Libraries\CustomerMerge::FIELDS) as $f) {
                if (($v = (int) $req->getPost('f_' . $f)) > 0) {
                    $choices[$f] = $v;
                }
            }
            try {
                $name = $model->find($keep)['name'] ?? '';
                $r    = \App\Libraries\CustomerMerge::merge($keep, $drops, $choices);
            } catch (\Throwable $e) {
                return $this->back($e->getMessage(), 'error', site_url('klanten/samenvoegen?houd=' . $keep . '&' . http_build_query(['met' => $drops])));
            }
            $parts = [];
            foreach ($r['moved'] as $t => $n) {
                if ($t !== 'vault_log') {
                    $parts[] = $n . ' ' . (\App\Libraries\CustomerMerge::LABELS[$t] ?? $t);
                }
            }
            $msg = count($drops) . ' klant(en) samengevoegd in ' . ($model->find($keep)['name'] ?? $name) . '.' . ($parts ? ' Overgezet: ' . implode(', ', $parts) . '.' : '')
                . ($r['sites'] ? ' ' . $r['sites'] . ' dubbele locatie(s) op hetzelfde adres samengevoegd.' : '');
            $back = $req->getPost('back') === 'dubbel' ? site_url('klanten/dubbel') : site_url('klanten/' . $keep);

            return $this->back($msg, 'message', $back);
        }

        $ids       = array_values(array_filter(array_merge([$keep], $drops)));
        $customers = $ids ? array_column($model->whereIn('id', $ids)->findAll(), null, 'id') : [];
        if (! isset($customers[$keep])) {
            return $this->back('Klant niet gevonden.', 'error', site_url('klanten'));
        }
        $drops = array_values(array_filter($drops, static fn ($i) => isset($customers[$i])));

        return $this->page('customers/merge', [
            'keep' => $keep, 'drops' => $drops, 'customers' => $customers, 'counts' => \App\Libraries\CustomerMerge::counts($ids),
            'all' => $model->select('id, name, city, active')->orderBy('name')->findAll(), 'from' => (string) $req->getGet('van'),
        ], 'Klanten samenvoegen');
    }

    public function delete($id)
    {
        $customer = $this->findOr404(CustomerModel::class, $id);

        $used = model(SubscriptionModel::class)->where('customer_id', $id)->countAllResults()
            + model(DeviceModel::class)->where('customer_id', $id)->countAllResults()
            + model(InvoiceLineModel::class)->where('customer_id', $id)->countAllResults();

        if ($used > 0) {
            return $this->back('Deze klant heeft nog abonnementen, apparaten of factuurhistorie. Zet de klant op inactief in plaats van te verwijderen.', 'error');
        }

        model(SiteModel::class)->where('customer_id', $id)->delete();
        model(\App\Models\DomainModel::class)->where('customer_id', $id)->delete();
        model(CustomerModel::class)->delete($id);

        return $this->back('Klant ' . $customer['name'] . ' verwijderd.', 'message', site_url('klanten'));
    }
}
