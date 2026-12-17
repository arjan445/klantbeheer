<?php

namespace App\Controllers;

use App\Libraries\Projects;
use App\Libraries\Purchases;
use App\Libraries\Setting;
use App\Models\CustomerModel;
use App\Models\ProjectCostModel;
use App\Models\ProjectModel;
use App\Models\PurchaseDocLineModel;
use App\Models\QuoteModel;
use App\Models\SiteModel;
use App\Models\TimeEntryModel;

/** Projecten: offertes/calculaties, uren, inkoop, kosten en nacalculatie */
class ProjectsController extends BaseController
{
    public function index()
    {
        $status = (string) ($this->request->getGet('status') ?? 'open');
        $q      = model(ProjectModel::class)->select('projects.*, customers.name AS customer_name')
            ->join('customers', 'customers.id = projects.customer_id');
        if ($status === 'open') {
            $q->whereIn('projects.status', ['offerte', 'lopend', 'opgeleverd']);
        } elseif (isset(Projects::STATUSES[$status])) {
            $q->where('projects.status', $status);
        }
        $projects = $q->orderBy('projects.number', 'DESC')->findAll();
        $calc     = [];
        foreach ($projects as $p) {
            $calc[(int) $p['id']] = Projects::calc($p);
        }

        return $this->page('projects/index', [
            'projects'   => $projects,
            'calc'       => $calc,
            'status'     => $status,
            'unassigned' => count(Purchases::unassignedMaterial(999)),
        ], 'Projecten');
    }

    public function create()
    {
        $customers = model(CustomerModel::class)->where('active', 1)->orderBy('internal')->orderBy('name')->findAll();
        if (! $this->request->is('post')) {
            return $this->page('projects/form', [
                'project'   => ['customer_id' => (int) $this->request->getGet('klant') ?: null, 'status' => 'offerte', 'title' => '', 'site_id' => null, 'start_date' => null, 'end_date' => null, 'hour_cost' => null, 'notes' => ''],
                'customers' => $customers,
                'sites'     => $this->sitesByCustomer(),
                'isNew'     => true,
            ], 'Nieuw project');
        }
        $data = $this->input();
        if ($err = $this->invalid($data)) {
            return redirect()->back()->withInput()->with('error', $err);
        }
        $data['number']  = Projects::nextNumber();
        $data['user_id'] = auth()->id();
        $id              = (int) model(ProjectModel::class)->insert($data);

        return $this->back('Project ' . $data['number'] . ' aangemaakt.', 'message', site_url('projecten/' . $id));
    }

    public function edit($id)
    {
        $project = $this->findOr404(ProjectModel::class, $id);
        if (! $this->request->is('post')) {
            return $this->page('projects/form', [
                'project'   => $project,
                'customers' => model(CustomerModel::class)->where('active', 1)->orderBy('internal')->orderBy('name')->findAll(),
                'sites'     => $this->sitesByCustomer(),
                'isNew'     => false,
            ], 'Project bewerken');
        }
        $data = $this->input();
        if ($err = $this->invalid($data)) {
            return redirect()->back()->withInput()->with('error', $err);
        }
        model(ProjectModel::class)->update($project['id'], $data);

        return $this->back('Project opgeslagen.', 'message', site_url('projecten/' . $project['id']));
    }

    public function status($id)
    {
        $project = $this->findOr404(ProjectModel::class, $id);
        $status  = (string) $this->request->getPost('status');
        if (isset(Projects::STATUSES[$status])) {
            $set = ['status' => $status];
            if ($status === 'lopend' && ! $project['start_date']) {
                $set['start_date'] = date('Y-m-d');
            }
            if (in_array($status, ['opgeleverd', 'afgesloten'], true) && ! $project['end_date']) {
                $set['end_date'] = date('Y-m-d');
            }
            model(ProjectModel::class)->update($project['id'], $set);
        }

        return redirect()->to(site_url('projecten/' . $project['id']));
    }

    public function show($id)
    {
        $project  = $this->findOr404(ProjectModel::class, $id);
        $customer = model(CustomerModel::class)->find($project['customer_id']);
        $entries  = model(TimeEntryModel::class)->where('project_id', $project['id'])->orderBy('date', 'DESC')->orderBy('start_time', 'DESC')->findAll();
        $lines    = model(PurchaseDocLineModel::class)->select('purchase_doc_lines.*, d.supplier_name, d.reference, d.date, d.kind AS doc_kind, d.external_id AS doc_ext, d.source')
            ->join('purchase_docs d', 'd.id = purchase_doc_lines.doc_id')->where('purchase_doc_lines.project_id', $project['id'])
            ->orderBy('d.date', 'DESC')->findAll();
        if (\App\Libraries\Purchases::splitsReady()) {
            foreach (model(\App\Models\PurchaseLineSplitModel::class)->select('purchase_doc_lines.*, purchase_line_splits.amount AS split_amount, purchase_line_splits.quantity AS split_qty, d.supplier_name, d.reference, d.date, d.kind AS doc_kind, d.external_id AS doc_ext, d.source')
                ->join('purchase_doc_lines', 'purchase_doc_lines.id = purchase_line_splits.line_id')
                ->join('purchase_docs d', 'd.id = purchase_doc_lines.doc_id')
                ->where('purchase_line_splits.project_id', $project['id'])->findAll() as $s) {
                $s['line_total'] = $s['total_excl'];
                $s['total_excl'] = $s['split_amount'];
                $lines[]         = $s;
            }
            usort($lines, static fn ($a, $b) => strcmp((string) $b['date'], (string) $a['date']));
        }

        return $this->page('projects/show', [
            'project'  => $project,
            'customer' => $customer,
            'site'     => $project['site_id'] ? model(SiteModel::class)->find($project['site_id']) : null,
            'calc'     => Projects::calc($project),
            'entries'  => $entries,
            'lines'    => $lines,
            'costs'    => model(ProjectCostModel::class)->where('project_id', $project['id'])->orderBy('date', 'DESC')->findAll(),
            'mb'       => new \App\Libraries\Moneybird(),
            'invoices' => \App\Libraries\Invoices::invoicedForProject((int) $project['id']),
            // Nog los: offertes en uren van deze klant zonder project
            'freeQuotes' => model(QuoteModel::class)->where('customer_id', $project['customer_id'])->where('project_id', null)->orderBy('id', 'DESC')->findAll(100),
            'freeHours'  => model(TimeEntryModel::class)->select('time_entries.*, sites.name AS site_name')->join('sites', 'sites.id = time_entries.site_id', 'left')
                ->where('time_entries.customer_id', $project['customer_id'])->where('time_entries.project_id', null)
                ->orderBy('date', 'DESC')->orderBy('start_time', 'DESC')->findAll(200),
        ], $project['number'] . ' · ' . $project['title']);
    }

    public function addCost($id)
    {
        $project = $this->findOr404(ProjectModel::class, $id);
        $amount  = str_replace(',', '.', trim((string) $this->request->getPost('amount')));
        $desc    = trim((string) $this->request->getPost('description'));
        $cat     = (string) $this->request->getPost('category');
        $date    = (string) $this->request->getPost('date');
        if ($desc === '' || ! is_numeric($amount) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $this->back('Vul datum, omschrijving en bedrag in.', 'error', site_url('projecten/' . $project['id'] . '#kosten'));
        }
        model(ProjectCostModel::class)->insert([
            'project_id'  => $project['id'],
            'date'        => $date,
            'category'    => isset(Projects::COST_CATEGORIES[$cat]) ? $cat : 'overig',
            'description' => mb_substr($desc, 0, 255),
            'amount'      => round((float) $amount, 2),
        ]);

        return $this->back('Kosten toegevoegd.', 'message', site_url('projecten/' . $project['id'] . '#kosten'));
    }

    public function deleteCost($id, $costId)
    {
        $project = $this->findOr404(ProjectModel::class, $id);
        model(ProjectCostModel::class)->where('project_id', $project['id'])->delete((int) $costId);

        return $this->back('Kosten verwijderd.', 'message', site_url('projecten/' . $project['id'] . '#kosten'));
    }

    /** Inkoopregel loskoppelen van dit project */
    public function unlink($id, $lineId)
    {
        $project = $this->findOr404(ProjectModel::class, $id);
        model(PurchaseDocLineModel::class)->where('project_id', $project['id'])->set(['project_id' => null, 'project_set_by' => null])->update((int) $lineId);
        if (\App\Libraries\Purchases::splitsReady()) {
            model(\App\Models\PurchaseLineSplitModel::class)->where('line_id', (int) $lineId)->where('project_id', $project['id'])->delete();
        }

        return $this->back('Inkoopregel losgekoppeld.', 'message', site_url('projecten/' . $project['id'] . '#inkoop'));
    }

    /** Bestaande offertes/calculaties van de klant aan dit project koppelen */
    public function linkQuotes($id)
    {
        $project = $this->findOr404(ProjectModel::class, $id);
        $ids     = array_filter(array_map('intval', (array) $this->request->getPost('quote')));
        $n       = 0;
        if ($ids) {
            $model = model(QuoteModel::class);
            $n     = count($model->select('id')->where('customer_id', $project['customer_id'])->where('project_id', null)->whereIn('id', $ids)->findAll());
            model(QuoteModel::class)->where('customer_id', $project['customer_id'])->where('project_id', null)->whereIn('id', $ids)
                ->set(['project_id' => $project['id']])->update();
        }

        return $this->back($n === 1 ? 'Offerte gekoppeld.' : $n . ' offertes gekoppeld.', 'message', site_url('projecten/' . $project['id'] . '#offertes'));
    }

    public function unlinkQuote($id, $quoteId)
    {
        $project = $this->findOr404(ProjectModel::class, $id);
        model(QuoteModel::class)->where('project_id', $project['id'])->set(['project_id' => null])->update((int) $quoteId);

        return $this->back('Offerte losgekoppeld van het project (blijft bestaan onder de klant).', 'message', site_url('projecten/' . $project['id'] . '#offertes'));
    }

    /** Bestaande uren van de klant aan dit project koppelen */
    public function linkHours($id)
    {
        $project = $this->findOr404(ProjectModel::class, $id);
        $ids     = array_filter(array_map('intval', (array) $this->request->getPost('entry')));
        $n       = 0;
        if ($ids) {
            $n = count(model(TimeEntryModel::class)->select('id')->where('customer_id', $project['customer_id'])->where('project_id', null)->whereIn('id', $ids)->findAll());
            model(TimeEntryModel::class)->where('customer_id', $project['customer_id'])->where('project_id', null)->whereIn('id', $ids)
                ->set(['project_id' => $project['id']])->update();
        }

        return $this->back($n . ' urenregel' . ($n === 1 ? '' : 's') . ' gekoppeld.', 'message', site_url('projecten/' . $project['id'] . '#uren'));
    }

    public function unlinkHours($id, $entryId)
    {
        $project = $this->findOr404(ProjectModel::class, $id);
        model(TimeEntryModel::class)->where('project_id', $project['id'])->set(['project_id' => null])->update((int) $entryId);

        return $this->back('Uren losgekoppeld van het project.', 'message', site_url('projecten/' . $project['id'] . '#uren'));
    }

    public function settings()
    {
        $v = str_replace(',', '.', trim((string) $this->request->getPost('hour_cost')));
        if (is_numeric($v) && (float) $v >= 0) {
            Setting::set('projects.hourCost', (string) round((float) $v, 2));
        }

        return $this->back('Standaard kostprijs per uur opgeslagen.', 'message', site_url('projecten'));
    }

    private function input(): array
    {
        $p   = $this->request->getPost();
        $num = static fn ($v) => ($v = trim(str_replace(',', '.', (string) $v))) === '' || ! is_numeric($v) ? null : round((float) $v, 2);
        $dt  = static fn ($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? (string) $v : null;

        return [
            'customer_id' => (int) ($p['customer_id'] ?? 0),
            'site_id'     => (int) ($p['site_id'] ?? 0) ?: null,
            'title'       => mb_substr(trim((string) ($p['title'] ?? '')), 0, 255),
            'status'      => isset(Projects::STATUSES[$p['status'] ?? '']) ? $p['status'] : 'offerte',
            'start_date'  => $dt($p['start_date'] ?? ''),
            'end_date'    => $dt($p['end_date'] ?? ''),
            'hour_cost'   => $num($p['hour_cost'] ?? ''),
            'notes'       => trim((string) ($p['notes'] ?? '')) ?: null,
        ];
    }

    private function invalid(array &$d): ?string
    {
        if (! model(CustomerModel::class)->find($d['customer_id'])) {
            return 'Kies een klant.';
        }
        if ($d['title'] === '') {
            return 'Geef het project een naam.';
        }
        if ($d['site_id'] && ! model(SiteModel::class)->where('customer_id', $d['customer_id'])->find($d['site_id'])) {
            $d['site_id'] = null;
        }

        return null;
    }

    private function sitesByCustomer(): array
    {
        $out = [];
        foreach (model(SiteModel::class)->select('id, customer_id, name')->orderBy('name')->findAll() as $s) {
            $out[$s['customer_id']][] = ['id' => (int) $s['id'], 'name' => $s['name']];
        }

        return $out;
    }
}
