<?php

namespace App\Controllers;

use App\Libraries\Invoices;
use App\Libraries\Setting;
use App\Models\CustomerModel;
use App\Models\InvoiceModel;
use App\Models\InvoicePaymentModel;
use App\Models\ProjectModel;
use App\Models\TimeEntryModel;
use Throwable;

/** Eigen verkoopfacturen */
class InvoicesController extends BaseController
{
    public const TABS = ['open' => 'Open', 'te-laat' => 'Te laat', 'concept' => 'Concept', 'betaald' => 'Betaald', 'alle' => 'Alle'];

    public function index()
    {
        if (! Invoices::ready()) {
            return $this->back('Draai eerst de migratie voor facturen (Beheer › Onderhoud).', 'error', site_url('beheer/onderhoud'));
        }
        $tab  = (string) ($this->request->getGet('tab') ?: 'open');
        $tab  = isset(self::TABS[$tab]) ? $tab : 'open';
        $year = (string) $this->request->getGet('jaar');
        $q    = model(InvoiceModel::class)->select('invoices.*, customers.name AS customer_name')->join('customers', 'customers.id = invoices.customer_id');
        match ($tab) {
            'open'    => $q->where('invoices.status', 'open'),
            'te-laat' => $q->where('invoices.status', 'open')->where('invoices.due_date <', date('Y-m-d'))->where('invoices.kind', 'factuur'),
            'concept' => $q->where('invoices.status', 'concept'),
            'betaald' => $q->whereIn('invoices.status', ['betaald', 'oninbaar']),
            default   => null,
        };
        if (preg_match('/^\d{4}$/', $year)) {
            $q->where('invoices.invoice_date >=', $year . '-01-01')->where('invoices.invoice_date <=', $year . '-12-31');
        }
        $rows = $q->orderBy('invoices.invoice_date IS NULL', 'DESC', false)->orderBy('invoices.invoice_date', 'DESC')->orderBy('invoices.id', 'DESC')->findAll(500);

        // Kerncijfers
        $all     = model(InvoiceModel::class)->where('status !=', 'concept')->findAll();
        $kpi     = ['credit' => 0.0, 'open' => 0.0, 'overdue' => 0.0, 'overdueN' => 0, 'year' => 0.0, 'quarterVat' => 0.0, 'concepts' => model(InvoiceModel::class)->where('status', 'concept')->countAllResults()];
        $qStart  = date('Y') . '-' . str_pad((string) ((intdiv((int) date('n') - 1, 3) * 3) + 1), 2, '0', STR_PAD_LEFT) . '-01';
        foreach ($all as $i) {
            if ($i['status'] === 'open' && $i['kind'] === 'creditnota') {
                $kpi['credit'] += Invoices::openAmount($i);
            } elseif ($i['status'] === 'open') {
                $kpi['open'] += Invoices::openAmount($i);
                if (Invoices::isOverdue($i)) {
                    $kpi['overdue'] += Invoices::openAmount($i);
                    $kpi['overdueN']++;
                }
            }
            if (substr((string) $i['invoice_date'], 0, 4) === date('Y')) {
                $kpi['year'] += (float) $i['total_excl'];
            }
            if ($i['invoice_date'] >= $qStart) {
                $kpi['quarterVat'] += (float) $i['total_vat'];
            }
        }
        $years = array_values(array_unique(array_filter(array_map(static fn ($i) => substr((string) $i['invoice_date'], 0, 4), $all))));
        rsort($years);

        return $this->page('invoices/index', compact('rows', 'tab', 'year', 'kpi', 'years', 'qStart'), 'Facturen');
    }

    // ------------------------------------------------------------------ nieuw / bewerken

    public function create()
    {
        if ($this->request->is('post')) {
            $cid = (int) $this->request->getPost('customer_id');
            if (! model(CustomerModel::class)->find($cid)) {
                return $this->back('Kies een klant.', 'error', site_url('facturen/nieuw'));
            }
            $pid = (int) $this->request->getPost('project_id');
            $pid = $pid && model(ProjectModel::class)->where('customer_id', $cid)->find($pid) ? $pid : null;
            $id  = Invoices::create($cid, ['project_id' => $pid, 'title' => trim((string) $this->request->getPost('title')) ?: null], []);

            return redirect()->to(site_url('facturen/' . $id));
        }

        return $this->page('invoices/create', [
            'customers'  => model(CustomerModel::class)->where('active', 1)->where('internal', 0)->orderBy('name')->findAll(),
            'customerId' => (int) $this->request->getGet('klant') ?: null,
            'projectId'  => (int) $this->request->getGet('project') ?: null,
            'projects'   => \App\Libraries\Projects::options(),
        ], 'Nieuwe factuur');
    }

    public function show($id)
    {
        $inv      = $this->findOr404(InvoiceModel::class, $id);
        $customer = model(CustomerModel::class)->find($inv['customer_id']);
        $data     = [
            'invoice'  => $inv,
            'customer' => $customer,
            'items'    => Invoices::items((int) $id),
            'project'  => $inv['project_id'] ? model(ProjectModel::class)->find($inv['project_id']) : null,
            'payments' => model(InvoicePaymentModel::class)->where('invoice_id', $id)->orderBy('date')->findAll(),
            'credits'  => model(InvoiceModel::class)->where('credit_of', $id)->findAll(),
            'original' => $inv['credit_of'] ? model(InvoiceModel::class)->find($inv['credit_of']) : null,
            'log'      => array_reverse(json_decode((string) $inv['log'], true) ?: []),
            'projects' => \App\Libraries\Projects::options((int) $inv['customer_id']),
            'rate'     => Invoices::hourlyRate(),
        ];
        if ($inv['status'] === 'concept') {
            $data['customers'] = model(CustomerModel::class)->where('internal', 0)->groupStart()->where('active', 1)->orWhere('id', $inv['customer_id'])->groupEnd()->orderBy('name')->findAll();
        }
        $title = ($inv['kind'] === 'creditnota' ? 'Creditnota ' : 'Factuur ') . ($inv['number'] ?: 'concept');

        return $this->page($inv['status'] === 'concept' ? 'invoices/edit' : 'invoices/show', $data, $title);
    }

    /** Concept opslaan: kop + regels (JSON uit de editor) */
    public function save($id)
    {
        $inv = $this->findOr404(InvoiceModel::class, $id);
        if ($inv['status'] !== 'concept') {
            return $this->back('Een definitieve factuur kan niet meer gewijzigd worden. Maak een creditnota.', 'error', site_url('facturen/' . $id));
        }
        $p    = $this->request->getPost();
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p['invoice_date'] ?? '')) ? $p['invoice_date'] : null;
        $pid  = (int) ($p['project_id'] ?? 0);
        $set  = [
            'title'        => mb_substr(trim((string) ($p['title'] ?? '')), 0, 255) ?: null,
            'intro'        => trim((string) ($p['intro'] ?? '')) ?: null,
            'invoice_date' => $date,
            'term_days'    => max(0, min(365, (int) ($p['term_days'] ?? 14))),
            'project_id'   => $pid && model(ProjectModel::class)->where('customer_id', $inv['customer_id'])->find($pid) ? $pid : null,
        ];
        $cid = (int) ($p['customer_id'] ?? 0);
        if ($cid && $cid !== (int) $inv['customer_id'] && model(CustomerModel::class)->find($cid)) {
            $set['customer_id'] = $cid; // andere klant: project vervalt
            $set['project_id']  = null;
        }
        model(InvoiceModel::class)->update($id, $set);
        $items = json_decode((string) ($p['items'] ?? '[]'), true);
        if (is_array($items)) {
            $num = static fn ($v) => $v === null || trim((string) $v) === '' ? null : self::parseNumber((string) $v);
            Invoices::setItems((int) $id, array_map(static fn ($i) => [
                'description'  => (string) ($i['description'] ?? ''),
                'quantity'     => ($i['text'] ?? false) ? null : ($num($i['quantity'] ?? null) ?? 0),
                'unit'         => (string) ($i['unit'] ?? ''),
                'price'        => $num($i['price'] ?? null),
                'vat_code'     => (string) ($i['vat_code'] ?? '21'),
                'cost_price'   => $num($i['cost_price'] ?? null),
                'source'       => (string) ($i['source'] ?? 'handmatig') ?: 'handmatig',
                'source_id'    => (int) ($i['source_id'] ?? 0) ?: null,
                'period_start' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($i['period_start'] ?? '')) ? $i['period_start'] : null,
                'period_end'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($i['period_end'] ?? '')) ? $i['period_end'] : null,
            ], $items));
        }
        $after = (string) ($p['after'] ?? '');
        if ($after === 'definitief' || $after === 'versturen') {
            return $this->finalize($id, $after === 'versturen');
        }

        return $this->back('Concept opgeslagen.', 'message', site_url('facturen/' . $id));
    }

    /** "1.234,50" en "1234.5" allebei goed lezen */
    public static function parseNumber(string $v): float
    {
        $v = str_replace([' ', '€'], '', trim($v));
        if (str_contains($v, ',')) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        }

        return is_numeric($v) ? (float) $v : 0.0;
    }

    public function finalize($id, bool $thenSend = false)
    {
        if (\App\Libraries\MoneybirdShadow::enabled()) {
            return $this->finalizeViaMoneybird((int) $id);
        }
        try {
            $inv = Invoices::finalize((int) $id);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('facturen/' . $id));
        }
        if ($thenSend || $this->request->getPost('send')) {
            return redirect()->to(site_url('facturen/' . $id . '/versturen'))->with('message', ($inv['kind'] === 'creditnota' ? 'Creditnota ' : 'Factuur ') . $inv['number'] . ' is definitief. Controleer de mail en verstuur.');
        }

        return $this->back(($inv['kind'] === 'creditnota' ? 'Creditnota ' : 'Factuur ') . $inv['number'] . ' is definitief.', 'message', site_url('facturen/' . $id));
    }

    /** Schaduw met Moneybird: definitief, in Moneybird aanmaken en daar laten mailen */
    private function finalizeViaMoneybird(int $id)
    {
        try {
            Invoices::finalize($id, null, true);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('facturen/' . $id));
        }
        try {
            $r = \App\Libraries\MoneybirdShadow::push($id);
        } catch (Throwable $e) {
            if (! model(InvoiceModel::class)->find($id)['external_id']) {
                Invoices::unfinalize($id);

                return $this->back('Naar Moneybird lukte niet, de factuur is weer een concept: ' . $e->getMessage(), 'error', site_url('facturen/' . $id));
            }

            return $this->back($e->getMessage(), 'error', site_url('facturen/' . $id));
        }
        $inv = Invoices::settle($id);

        return $this->back(($inv['kind'] === 'creditnota' ? 'Creditnota ' : 'Factuur ') . $r['number'] . ' staat in Moneybird en is door Moneybird verstuurd.' . ($r['warning'] ? ' ' . $r['warning'] : ''), $r['warning'] ? 'error' : 'message', site_url('facturen/' . $id));
    }

    /** Bestaande definitieve factuur alsnog naar Moneybird */
    public function toMoneybird($id)
    {
        $inv = $this->findOr404(InvoiceModel::class, $id);
        try {
            $r = \App\Libraries\MoneybirdShadow::push((int) $inv['id'], $this->request->getPost('delivery') === 'Manual' ? 'Manual' : 'Email');
            Invoices::settle((int) $inv['id']);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('facturen/' . $id));
        }

        return $this->back('Staat nu in Moneybird als ' . $r['number'] . ($this->request->getPost('delivery') === 'Manual' ? ' (niet opnieuw gemaild).' : ' en is door Moneybird gemaild.') . ($r['warning'] ? ' ' . $r['warning'] : ''), $r['warning'] ? 'error' : 'message', site_url('facturen/' . $id));
    }

    public function delete($id)
    {
        try {
            Invoices::deleteConcept((int) $id);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('facturen/' . $id));
        }

        return $this->back('Concept verwijderd. Gekoppelde uren en abonnementen zijn weer vrij.', 'message', site_url('facturen?tab=concept'));
    }

    public function pdf($id)
    {
        $inv = $this->findOr404(InvoiceModel::class, $id);
        $pdf = $inv['status'] === 'concept' ? Invoices::pdf((int) $id) : Invoices::storedPdf($inv);

        return $this->response->setContentType('application/pdf')
            ->setHeader('Content-Disposition', ($this->request->getGet('download') ? 'attachment' : 'inline') . '; filename="' . Invoices::fileName($inv) . '"')
            ->setHeader('Cache-Control', 'private, no-store')
            ->setBody($pdf);
    }

    // ------------------------------------------------------------------ versturen

    public function send($id)
    {
        $inv      = $this->findOr404(InvoiceModel::class, $id);
        $reminder = (bool) $this->request->getGetPost('herinnering');
        if ($inv['status'] === 'concept') {
            return $this->back('Maak de factuur eerst definitief.', 'error', site_url('facturen/' . $id));
        }
        if ($this->request->is('post')) {
            try {
                Invoices::send((int) $id, Invoices::addresses((string) $this->request->getPost('to')), trim((string) $this->request->getPost('subject')), trim((string) $this->request->getPost('body')), $reminder);
            } catch (Throwable $e) {
                return redirect()->back()->withInput()->with('error', 'Versturen mislukt: ' . $e->getMessage());
            }

            return $this->back($reminder ? 'Herinnering verstuurd.' : 'Factuur verstuurd.', 'message', site_url('facturen/' . $id));
        }

        return $this->page('invoices/send', [
            'invoice'  => $inv,
            'reminder' => $reminder,
            'to'       => old('to') ?? (string) $inv['cust_email'],
            'subject'  => old('subject') ?? Invoices::fill(Invoices::setting($reminder ? 'invoice.remindSubject' : 'invoice.mailSubject'), $inv),
            'body'     => old('body') ?? Invoices::fill(Invoices::setting($reminder ? 'invoice.remindBody' : 'invoice.mailBody'), $inv),
        ], $reminder ? 'Herinnering versturen' : 'Factuur versturen');
    }

    // ------------------------------------------------------------------ betalingen, crediteren

    public function payment($id)
    {
        $inv    = $this->findOr404(InvoiceModel::class, $id);
        $raw    = trim((string) $this->request->getPost('amount'));
        $amount = self::parseNumber($raw);
        $date   = (string) $this->request->getPost('date');
        if ($raw === '' || $amount == 0 || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $this->back('Vul een datum en bedrag in.', 'error', site_url('facturen/' . $id));
        }
        try {
            \App\Libraries\Journal::assertOpen($date, 'Deze betaling');
            Invoices::addPayment((int) $id, $date, (float) $amount, (string) $this->request->getPost('method'), trim((string) $this->request->getPost('reference')) ?: null);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('facturen/' . $id));
        }
        $inv = model(InvoiceModel::class)->find($id);

        return $this->back($inv['status'] === 'betaald' ? 'Betaling geregistreerd: factuur is betaald.' : 'Betaling geregistreerd, nog open: ' . euro(Invoices::openAmount($inv)) . '.', 'message', site_url('facturen/' . $id));
    }

    public function deletePayment($id, $paymentId)
    {
        $p = model(InvoicePaymentModel::class)->where('invoice_id', $id)->find((int) $paymentId);
        if ($p && \App\Libraries\Journal::isLocked($p['date'])) {
            return $this->back('Deze betaling valt in een afgesloten periode.', 'error', site_url('facturen/' . $id));
        }
        Invoices::deletePayment((int) $id, (int) $paymentId);

        return $this->back('Betaling verwijderd.', 'message', site_url('facturen/' . $id));
    }

    public function credit($id)
    {
        try {
            $new = Invoices::credit((int) $id);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('facturen/' . $id));
        }

        return $this->back('Creditnota als concept gemaakt. Pas de regels aan voor een gedeeltelijke creditering en maak hem definitief.', 'message', site_url('facturen/' . $new));
    }

    public function uncollectible($id)
    {
        $inv = $this->findOr404(InvoiceModel::class, $id);
        if ($inv['status'] === 'open') {
            model(InvoiceModel::class)->update($id, ['status' => 'oninbaar']);
            Invoices::log((int) $id, 'Afgeboekt als oninbaar');
        } elseif ($inv['status'] === 'oninbaar') {
            model(InvoiceModel::class)->update($id, ['status' => 'open']);
            Invoices::log((int) $id, 'Weer op open gezet');
            Invoices::refreshPaid((int) $id);
        }

        return redirect()->to(site_url('facturen/' . $id));
    }

    // ------------------------------------------------------------------ uit uren en offertes

    public function hours()
    {
        $from = (string) ($this->request->getGet('vanaf') ?: Setting::get('invoice.hoursFrom', date('Y-m-01')));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $from = date('Y-m-01');
        }
        if ($this->request->getGet('vanaf') && user_can('billing.manage')) {
            Setting::set('invoice.hoursFrom', $from);
        }
        $rows = model(TimeEntryModel::class)->select('time_entries.*, customers.name AS customer_name, sites.name AS site_name, projects.number AS project_number')
            ->join('customers', 'customers.id = time_entries.customer_id')
            ->join('sites', 'sites.id = time_entries.site_id', 'left')
            ->join('projects', 'projects.id = time_entries.project_id', 'left')
            ->where('time_entries.billable', 1)->where('time_entries.invoice_id', null)->where('customers.internal', 0)
            ->where('time_entries.date >=', $from)
            ->orderBy('customers.name')->orderBy('time_entries.date')->orderBy('time_entries.start_time')->findAll(2000);
        $byCustomer = [];
        foreach ($rows as $r) {
            $byCustomer[(int) $r['customer_id']]['name']      = $r['customer_name'];
            $byCustomer[(int) $r['customer_id']]['entries'][] = $r;
        }

        return $this->page('invoices/hours', ['byCustomer' => $byCustomer, 'from' => $from, 'rate' => Invoices::hourlyRate()], 'Uren factureren');
    }

    public function fromHours()
    {
        $cid = (int) $this->request->getPost('customer_id');
        $pid = (int) $this->request->getPost('project_id') ?: null;
        try {
            $id = Invoices::fromHours($cid, array_map('intval', (array) $this->request->getPost('entry')), $this->request->getPost('grouped') === '1', $pid);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('facturen/uren'));
        }

        return $this->back('Conceptfactuur gemaakt van de uren.', 'message', site_url('facturen/' . $id));
    }

    public function fromQuote($quoteId)
    {
        $mode    = $this->request->getPost('mode') === 'termijn' ? 'termijn' : 'volledig';
        $percent = (float) str_replace(',', '.', (string) $this->request->getPost('percent'));
        try {
            $id = Invoices::fromQuote((int) $quoteId, $mode, $percent ?: 100);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('offertes/' . $quoteId));
        }

        return $this->back('Conceptfactuur gemaakt van de offerte.', 'message', site_url('facturen/' . $id));
    }

    // ------------------------------------------------------------------ instellingen en export

    public function settings()
    {
        if ($this->request->is('post')) {
            foreach (array_keys(Invoices::SETTINGS + \App\Libraries\QuoteSender::SETTINGS) as $k) {
                $field = str_replace('.', '_', $k);
                if ($k === 'invoice.autoRemind' || $k === 'invoice.shadow') {
                    Setting::set($k, $this->request->getPost($field) ? '1' : '0');
                } elseif (($v = $this->request->getPost($field)) !== null) {
                    Setting::set($k, trim((string) $v));
                }
            }
            $next = (int) $this->request->getPost('next_number');
            if ($next > 0 && $next !== (int) substr(Invoices::peekNumber(), -4)) {
                Invoices::setNext(date('Y'), $next);
            }

            return $this->back('Instellingen opgeslagen.', 'message', site_url('facturen/instellingen'));
        }
        $values = [];
        foreach (array_keys(Invoices::SETTINGS + \App\Libraries\QuoteSender::SETTINGS) as $k) {
            $values[$k] = (string) Setting::get($k, (Invoices::SETTINGS + \App\Libraries\QuoteSender::SETTINGS)[$k]);
        }

        return $this->page('invoices/settings', ['values' => $values, 'next' => Invoices::peekNumber()], 'Factuurinstellingen');
    }

    /** CSV van facturen in een periode, met btw per tarief (voor de accountant / btw-aangifte) */
    public function export()
    {
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $this->request->getGet('van')) ? $this->request->getGet('van') : date('Y') . '-01-01';
        $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $this->request->getGet('tot')) ? $this->request->getGet('tot') : date('Y-m-d');
        $rows = model(InvoiceModel::class)->where('status !=', 'concept')->where('invoice_date >=', $from)->where('invoice_date <=', $to)->orderBy('number')->findAll();
        $out  = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Nummer', 'Soort', 'Datum', 'Vervaldatum', 'Klant', 'Btw-nummer klant', 'Omschrijving', 'Omzet 21%', 'Btw 21%', 'Omzet 9%', 'Btw 9%', 'Omzet 0%', 'Verlegd', 'Vrijgesteld', 'Totaal excl', 'Btw', 'Totaal incl', 'Betaald', 'Status'], ';');
        $nf = static fn ($v) => number_format((float) $v, 2, ',', '');
        foreach ($rows as $r) {
            $t = Invoices::totals(Invoices::items((int) $r['id']))['rates'];
            fputcsv($out, [$r['number'], $r['kind'], $r['invoice_date'], $r['due_date'], $r['cust_name'], $r['cust_vat'], $r['title'],
                $nf($t['21']['base'] ?? 0), $nf($t['21']['vat'] ?? 0), $nf($t['9']['base'] ?? 0), $nf($t['9']['vat'] ?? 0), $nf($t['0']['base'] ?? 0),
                $nf($t['verlegd']['base'] ?? 0), $nf($t['vrij']['base'] ?? 0), $nf($r['total_excl']), $nf($r['total_vat']), $nf($r['total_incl']), $nf($r['paid_total']), $r['status']], ';');
        }
        rewind($out);

        return $this->response->setContentType('text/csv; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="facturen ' . $from . ' tot ' . $to . '.csv"')
            ->setBody(stream_get_contents($out));
    }
}
