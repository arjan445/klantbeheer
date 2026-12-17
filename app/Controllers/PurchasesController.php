<?php

namespace App\Controllers;

use App\Libraries\Moneybird;
use App\Libraries\Projects;
use App\Libraries\Purchases;
use App\Libraries\Setting;
use App\Models\ProjectModel;
use App\Models\PurchaseDocLineModel;
use App\Models\PurchaseDocModel;
use Throwable;

/** Inkoop: documenten, materiaal op projecten boeken, grootboek-indeling */
class PurchasesController extends BaseController
{
    public function index()
    {
        $own   = db_connect()->fieldExists('review', 'purchase_docs');
        $queue = $own ? model(PurchaseDocModel::class)->whereIn('review', ['nieuw', 'herkend'])->orderBy('created_at')->findAll(200) : [];
        $tab   = (string) ($this->request->getGet('tab') ?: ($queue ? 'postvak' : 'koppelen'));
        $data  = ['tab' => $tab, 'last' => Setting::get('purchase.importedAt'), 'mb' => new Moneybird(), 'own' => $own, 'queue' => $queue,
            'aiSet' => $own && \App\Libraries\ClaudeAi::configured(), 'mailbox' => (string) Setting::get('purchase.mailbox', '')];
        $lines = Purchases::unassignedMaterial();
        $data['unassigned'] = $lines;
        $data['splitsOk']   = Purchases::splitsReady();
        $data['suggest']    = $tab === 'koppelen' ? Projects::suggest($lines) : [];
        $data['projects']   = Projects::options();

        if ($tab === 'alles') {
            $month = preg_match('/^\d{4}-\d{2}$/', (string) $this->request->getGet('maand')) ? (string) $this->request->getGet('maand') : date('Y-m');
            $docs  = model(PurchaseDocModel::class)->where('date >=', $month . '-01')->where('date <=', date('Y-m-t', strtotime($month . '-01')))
                ->orderBy('date', 'DESC')->findAll();
            $byDoc = [];
            if ($docs) {
                foreach (model(PurchaseDocLineModel::class)->select('purchase_doc_lines.*, projects.number AS project_number')
                    ->join('projects', 'projects.id = purchase_doc_lines.project_id', 'left')
                    ->whereIn('doc_id', array_column($docs, 'id'))->findAll() as $l) {
                    $byDoc[(int) $l['doc_id']][] = $l;
                }
            }
            $lineIds = [];
            foreach ($byDoc as $ls) {
                $lineIds = array_merge($lineIds, array_column($ls, 'id'));
            }
            $data += ['docs' => $docs, 'byDoc' => $byDoc, 'month' => $month, 'splits' => Purchases::splitsFor($lineIds)];
        }
        if ($tab === 'grootboeken') {
            $ledgers = [];
            foreach (db_connect()->query('SELECT ledger_id, ledger_name, COUNT(*) AS n, SUM(total_excl) AS total FROM ' . db_connect()->prefixTable('purchase_doc_lines') . ' WHERE ledger_id IS NOT NULL AND ledger_id NOT LIKE \'gb:%\' GROUP BY ledger_id, ledger_name ORDER BY ledger_name')->getResultArray() as $r) {
                $ledgers[] = $r + ['kind' => Purchases::kindOf($r['ledger_id'], $r['ledger_name']), 'set' => isset(Purchases::ledgerKinds()[$r['ledger_id']])];
            }
            $data['ledgers'] = $ledgers;
        }

        return $this->page('purchases/index', $data, 'Inkoop');
    }

    /** Ophalen uit Moneybird (standaard 3 maanden, of vanaf een datum) */
    public function import()
    {
        $from = (string) $this->request->getPost('from');
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : null;
        @set_time_limit(300);
        try {
            $r = Purchases::importMoneybird($from);
        } catch (Throwable $e) {
            return $this->back('Ophalen mislukt: ' . $e->getMessage(), 'error', site_url('inkoop'));
        }

        return $this->back($r['docs'] . ' inkoopdocumenten opgehaald (' . $r['new'] . ' nieuw, ' . $r['lines'] . ' regels).', 'message', site_url('inkoop'));
    }

    /** Regels aan projecten koppelen: line[id] = project-ID */
    public function assign()
    {
        $set   = 0;
        $valid = array_flip(array_map('intval', array_column(model(ProjectModel::class)->select('id')->findAll(), 'id')));
        // "Alle inkoop": elke regel staat in het formulier; alleen gewijzigde regels opslaan, leeg = van het project halen
        $all  = $this->request->getPost('mode') === 'alles';
        $orig = (array) $this->request->getPost('orig');
        foreach ((array) $this->request->getPost('line') as $lineId => $projectId) {
            $projectId = (int) $projectId;
            if ($all) {
                if (! array_key_exists($lineId, $orig) || (int) $orig[$lineId] === $projectId || ($projectId !== 0 && ! isset($valid[$projectId]))) {
                    continue;
                }
                model(PurchaseDocLineModel::class)->update((int) $lineId, ['project_id' => $projectId ?: null, 'project_set_by' => 'hand']);
                $set++;

                continue;
            }
            if ($projectId === 0 || ! isset($valid[$projectId])) {
                continue;
            }
            model(PurchaseDocLineModel::class)->update((int) $lineId, ['project_id' => $projectId, 'project_set_by' => 'hand']);
            $set++;
        }
        $back = (string) $this->request->getPost('return');
        $msg  = $all ? ($set ? $set . ' inkoopregels aangepast.' : 'Niets gewijzigd.') : $set . ' inkoopregels op een project geboekt.';

        return $this->back($msg, 'message', str_starts_with($back, site_url()) ? $back : site_url('inkoop'));
    }

    /** Eén inkoopregel over meerdere projecten verdelen */
    public function split($lineId)
    {
        if (! Purchases::splitsReady()) {
            return $this->back('Draai eerst de database-update (Beheer › Onderhoud).', 'error', site_url('inkoop'));
        }
        $line = model(PurchaseDocLineModel::class)->select('purchase_doc_lines.*, d.supplier_name, d.reference, d.date, d.kind AS doc_kind, d.external_id AS doc_ext, d.source')
            ->join('purchase_docs d', 'd.id = purchase_doc_lines.doc_id')->where('purchase_doc_lines.id', (int) $lineId)->first();
        if (! $line) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $back = (string) ($this->request->getPost('return') ?? $this->request->getGet('terug') ?? '');
        $back = str_starts_with($back, site_url()) ? $back : site_url('inkoop?tab=alles&maand=' . substr((string) $line['date'], 0, 7));

        if ($this->request->getMethod() === 'POST') {
            $valid = array_flip(array_map('intval', array_column(model(ProjectModel::class)->select('id')->findAll(), 'id')));
            $parts = [];
            if ($this->request->getPost('clear') === null) {
                foreach ((array) $this->request->getPost('project') as $i => $pid) {
                    $parts[] = ['project_id' => $pid, 'quantity' => $this->request->getPost('quantity')[$i] ?? null, 'amount' => $this->request->getPost('amount')[$i] ?? 0];
                }
            }
            if ($err = Purchases::saveSplits($line, $parts, $valid)) {
                return $this->back($err, 'error', current_url());
            }
            $n = count(array_filter($parts, static fn ($p) => (int) $p['project_id'] > 0));

            return $this->back($n ? 'Regel verdeeld over ' . $n . ' project' . ($n === 1 ? '' : 'en') . '.' : 'Verdeling weggehaald.', 'message', $back);
        }

        $splits = Purchases::splitsFor([(int) $line['id']])[(int) $line['id']] ?? [];
        if ($splits === []) {
            // Voorstel: per stuk één regel, of anders twee lege delen
            $qty    = (float) ($line['quantity'] ?? 0);
            $unit   = $qty > 0 ? (float) $line['total_excl'] / $qty : 0;
            $first  = $line['project_id'] ? (int) $line['project_id'] : 0;
            $splits = $qty >= 2 && floor($qty) == $qty
                ? [['project_id' => $first, 'quantity' => 1, 'amount' => round($unit, 2)], ['project_id' => 0, 'quantity' => $qty - 1, 'amount' => round((float) $line['total_excl'] - round($unit, 2), 2)]]
                : [['project_id' => $first, 'quantity' => null, 'amount' => (float) $line['total_excl']], ['project_id' => 0, 'quantity' => null, 'amount' => '']];
        }

        return $this->page('purchases/split', ['line' => $line, 'splits' => $splits, 'projects' => Projects::options(), 'back' => $back, 'mb' => new Moneybird()], 'Regel verdelen');
    }

    public function ledgers()
    {
        $map = [];
        foreach ((array) $this->request->getPost('kind') as $id => $kind) {
            $map[(string) $id] = (string) $kind;
        }
        Purchases::saveLedgerKinds($map);

        return $this->back('Indeling van de grootboeken opgeslagen.', 'message', site_url('inkoop?tab=grootboeken'));
    }
}
