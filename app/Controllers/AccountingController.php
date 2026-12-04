<?php

namespace App\Controllers;

use App\Libraries\Invoices;
use App\Libraries\Journal;
use App\Libraries\Ledgers;
use App\Libraries\Setting;
use App\Libraries\Xaf;
use App\Models\BankAccountModel;
use App\Models\InvoiceModel;
use App\Models\JournalEntryModel;
use App\Models\JournalLineModel;
use App\Models\PurchaseDocModel;
use App\Models\VatReturnModel;
use Throwable;

/** Boekhouding: overzicht, btw, grootboek, journaal, memoriaal, openstaand, export */
class AccountingController extends BaseController
{
    private function prepare()
    {
        if (! Journal::ready()) {
            return $this->back('Draai eerst de migratie voor de boekhouding (Beheer › Onderhoud).', 'error', site_url('beheer/onderhoud'));
        }
        try {
            Journal::sync();
        } catch (Throwable $e) {
            session()->setFlashdata('error', 'Journaal bijwerken mislukt: ' . $e->getMessage());
        }

        return null;
    }

    private function year(): int
    {
        $y = (int) $this->request->getGet('jaar');

        return $y >= 2000 && $y <= 2100 ? $y : (int) date('Y');
    }

    private function common(string $tab, array $data): array
    {
        return $data + ['tab' => $tab, 'start' => Journal::start(), 'locked' => Journal::lockedUntil()];
    }

    public function index()
    {
        if ($r = $this->prepare()) {
            return $r;
        }
        $year = $this->year();
        $from = $year . '-01-01';
        $to   = min($year . '-12-31', date('Y-m-d'));
        $to   = $to < $from ? $year . '-12-31' : $to;
        $bal  = Journal::balances(null, $to);
        $checks = [];
        if (abs($bal[Journal::VRAAGPOSTEN]['total'] ?? 0) >= 0.005) {
            $checks[] = ['warning', 'Op ' . Ledgers::label(Journal::VRAAGPOSTEN) . ' staat ' . euro($bal[Journal::VRAAGPOSTEN]['total']) . ': bankmutaties die nog niet gekoppeld of op een rekening geboekt zijn.', site_url('bank')];
        }
        if (abs($bal[Journal::KRUIS]['total'] ?? 0) >= 0.005) {
            $checks[] = ['warning', 'Kruisposten staan niet op nul (' . euro($bal[Journal::KRUIS]['total']) . '): een overboeking tussen eigen rekeningen mist een kant (rekening niet actief?).', site_url('bank/instellingen')];
        }
        if ($u = Journal::unbalanced()) {
            $checks[] = ['danger', count($u) . ' boeking(en) tellen niet op tot nul.', site_url('boekhouding/journaal')];
        }
        if (! model(JournalEntryModel::class)->where('journal', 'begin')->first()) {
            $checks[] = ['info', 'Nog geen beginbalans per ' . datum(Journal::start()) . ' (bank, debiteuren, crediteuren, eigen vermogen). Voer die in als memoriaal met dagboek Beginbalans.', site_url('boekhouding/memoriaal/nieuw?dagboek=begin')];
        }
        if (db_connect()->fieldExists('review', 'purchase_docs') && ($n = model(PurchaseDocModel::class)->whereIn('review', ['nieuw', 'herkend'])->countAllResults())) {
            $checks[] = ['info', $n . ' inkoopdocument(en) wachten op controle en tellen nog niet mee.', site_url('inkoop?tab=postvak')];
        }
        if (Invoices::ready() && ($n = model(InvoiceModel::class)->where('status', 'concept')->countAllResults())) {
            $checks[] = ['info', $n . ' conceptfactu(u)r(en) tellen nog niet mee.', site_url('facturen?tab=concept')];
        }

        return $this->page('accounting/index', $this->common('overzicht', [
            'year'  => $year,
            'from'  => $from,
            'to'    => $to,
            'pl'    => Journal::profitLoss($from, $to),
            'bs'    => Journal::balanceSheet($to),
            'acc'   => Ledgers::all(false),
            'checks' => $checks,
            'monthly' => $this->monthly($year),
        ]), 'Boekhouding');
    }

    /** Omzet en resultaat per maand */
    private function monthly(int $year): array
    {
        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $f = sprintf('%d-%02d-01', $year, $m);
            if ($f > date('Y-m-d')) {
                break;
            }
            $p     = Journal::profitLoss($f, date('Y-m-t', strtotime($f)));
            $out[] = ['m' => $m, 'omzet' => $p['omzet'], 'resultaat' => $p['resultaat']];
        }

        return $out;
    }

    // ------------------------------------------------------------------ btw

    public function vat()
    {
        if ($r = $this->prepare()) {
            return $r;
        }
        $year  = $this->year();
        $filed = [];
        foreach (model(VatReturnModel::class)->where('period_start >=', $year . '-01-01')->where('period_start <=', $year . '-12-31')->findAll() as $v) {
            $filed[$v['period_start']] = $v;
        }
        $quarters = [];
        foreach (Journal::quarters($year) as $q) {
            $q['return'] = isset($filed[$q['from']]) ? json_decode($filed[$q['from']]['boxes'], true) : Journal::vatReturn($q['from'], $q['to']);
            $q['filed']  = $filed[$q['from']] ?? null;
            $quarters[]  = $q;
        }
        $sel = (int) $this->request->getGet('q') ?: (int) ceil((int) date('n') / 3) - ($year === (int) date('Y') ? 1 : 0);
        $sel = max(1, min(4, $sel ?: 1));
        $last = model(VatReturnModel::class)->orderBy('period_end', 'DESC')->first();

        return $this->page('accounting/vat', $this->common('btw', [
            'year' => $year, 'quarters' => $quarters, 'sel' => $sel, 'last' => $last,
            'balance1590' => Journal::balances(null, date('Y-m-d'))[Journal::BTW_AFDRACHT]['total'] ?? 0.0,
        ]), 'Btw-aangifte');
    }

    public function fileVat()
    {
        $from = (string) $this->request->getPost('from');
        $to   = (string) $this->request->getPost('to');
        try {
            Journal::fileVatReturn($from, $to);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('boekhouding/btw?jaar=' . substr($from, 0, 4)));
        }

        return $this->back('Aangifte ' . Journal::periodLabel($from, $to) . ' vastgelegd: de btw staat op 1590 Btw-afdracht en de periode is afgesloten. Vergeet niet de aangifte bij de Belastingdienst in te dienen.', 'message', site_url('boekhouding/btw?jaar=' . substr($from, 0, 4)));
    }

    public function reopenVat()
    {
        try {
            Journal::reopenLast();
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('boekhouding/btw'));
        }

        return $this->back('Laatste aangifte ongedaan gemaakt; die periode is weer open.', 'message', site_url('boekhouding/btw'));
    }

    // ------------------------------------------------------------------ grootboek en journaal

    private function period(): array
    {
        $year = $this->year();
        $from = (string) $this->request->getGet('van');
        $to   = (string) $this->request->getGet('tot');
        $ok   = static fn ($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);

        return [$ok($from) ? $from : $year . '-01-01', $ok($to) ? $to : $year . '-12-31', $year];
    }

    public function ledger()
    {
        if ($r = $this->prepare()) {
            return $r;
        }
        [$from, $to, $year] = $this->period();
        $opening = Journal::balances(null, date('Y-m-d', strtotime($from . ' -1 day')));
        $period  = Journal::balances($from, $to);

        return $this->page('accounting/ledger', $this->common('grootboek', [
            'from' => $from, 'to' => $to, 'year' => $year, 'opening' => $opening, 'period' => $period, 'acc' => Ledgers::all(false),
        ]), 'Grootboek');
    }

    public function account($code)
    {
        if ($r = $this->prepare()) {
            return $r;
        }
        [$from, $to, $year] = $this->period();
        $acc = Ledgers::all(false)[$code] ?? null;
        if (! $acc) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $opening = Journal::balances(null, date('Y-m-d', strtotime($from . ' -1 day')))[$code]['total'] ?? 0.0;
        $rows    = model(JournalLineModel::class)->select('journal_lines.*, e.date, e.journal, e.description AS entry_desc, e.reference, e.source, e.source_id, e.id AS eid')
            ->join('journal_entries e', 'e.id = journal_lines.entry_id')->where('journal_lines.account_code', $code)
            ->where('e.date >=', $from)->where('e.date <=', $to)->orderBy('e.date')->orderBy('e.id')->findAll(5000);

        return $this->page('accounting/account', $this->common('grootboek', [
            'code' => $code, 'acc' => $acc, 'from' => $from, 'to' => $to, 'year' => $year, 'opening' => $opening, 'rows' => $rows,
        ]), 'Rekening ' . $code);
    }

    public function journal()
    {
        if ($r = $this->prepare()) {
            return $r;
        }
        [$from, $to, $year] = $this->period();
        $j = (string) $this->request->getGet('dagboek');
        $q = model(JournalEntryModel::class)->where('date >=', $from)->where('date <=', $to);
        if (isset(Journal::JOURNALS[$j])) {
            $q->where('journal', $j);
        }
        $entries = $q->orderBy('date', 'DESC')->orderBy('id', 'DESC')->findAll(500);
        $lines   = [];
        if ($entries) {
            foreach (model(JournalLineModel::class)->whereIn('entry_id', array_column($entries, 'id'))->orderBy('id')->findAll() as $l) {
                $lines[(int) $l['entry_id']][] = $l;
            }
        }

        return $this->page('accounting/journal', $this->common('journaal', [
            'from' => $from, 'to' => $to, 'year' => $year, 'dagboek' => $j, 'entries' => $entries, 'lines' => $lines, 'acc' => Ledgers::all(false),
            'unbalanced' => array_column(Journal::unbalanced(), 'diff', 'id'),
        ]), 'Journaal');
    }

    /** Link naar het brondocument van een boeking */
    public static function sourceUrl(array $e): ?string
    {
        return match ($e['source'] ?? null) {
            'factuur'   => site_url('facturen/' . $e['source_id']),
            'ontvangst' => ($p = model(\App\Models\InvoicePaymentModel::class)->find($e['source_id'])) ? site_url('facturen/' . $p['invoice_id']) : null,
            'inkoop', 'inkoopbetaling' => ($d = model(PurchaseDocModel::class)->find($e['source_id'])) && ($d['review'] ?? null) !== null ? site_url('inkoop/document/' . $d['id']) : site_url('inkoop?tab=alles'),
            'bank'      => site_url('bank?tab=alles'),
            'btw'       => site_url('boekhouding/btw'),
            'activa'    => ($c = model(\App\Models\AssetChangeModel::class)->find($e['source_id'])) ? site_url('boekhouding/bezittingen/' . $c['asset_id']) : site_url('boekhouding/bezittingen'),
            'kilometers' => site_url('uren'),
            null        => site_url('boekhouding/memoriaal/' . $e['id']),
            default     => null,
        };
    }

    // ------------------------------------------------------------------ memoriaal

    public function memorial($id = null)
    {
        if ($r = $this->prepare()) {
            return $r;
        }
        $entry = $id ? $this->findOr404(JournalEntryModel::class, $id) : null;
        if ($entry && $entry['source'] !== null) {
            return redirect()->to(self::sourceUrl($entry) ?? site_url('boekhouding/journaal'));
        }
        if ($this->request->is('post')) {
            $p = $this->request->getPost();
            $lines = [];
            foreach ((array) ($p['lines'] ?? []) as $l) {
                $lines[] = ['account' => (string) ($l['account'] ?? ''), 'debit' => InvoicesController::parseNumber((string) ($l['debit'] ?? '')), 'credit' => InvoicesController::parseNumber((string) ($l['credit'] ?? '')), 'description' => (string) ($l['description'] ?? '')];
            }
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p['date'] ?? '')) ? $p['date'] : date('Y-m-d');
            try {
                Journal::memorial($date, trim((string) ($p['description'] ?? '')), $lines, (string) ($p['journal'] ?? 'memoriaal'), $entry ? (int) $entry['id'] : null);
            } catch (Throwable $e) {
                return redirect()->back()->withInput()->with('error', $e->getMessage());
            }

            return $this->back('Boeking opgeslagen.', 'message', site_url('boekhouding/journaal?dagboek=' . ($p['journal'] ?? 'memoriaal') . '&jaar=' . substr($date, 0, 4)));
        }
        $journal = $entry['journal'] ?? ((string) $this->request->getGet('dagboek') === 'begin' ? 'begin' : 'memoriaal');

        return $this->page('accounting/memorial', $this->common('journaal', [
            'entry' => $entry, 'lines' => $entry ? model(JournalLineModel::class)->where('entry_id', $entry['id'])->orderBy('id')->findAll() : [],
            'acc' => Ledgers::all(), 'journal' => $journal,
            'defaultDate' => $journal === 'begin' ? Journal::start() : date('Y-m-d'),
        ]), $entry ? 'Boeking wijzigen' : ($journal === 'begin' ? 'Beginbalans' : 'Memoriaalboeking'));
    }

    public function deleteMemorial($id)
    {
        try {
            Journal::deleteMemorial((int) $id);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('boekhouding/memoriaal/' . $id));
        }

        return $this->back('Boeking verwijderd.', 'message', site_url('boekhouding/journaal'));
    }

    // ------------------------------------------------------------------ openstaande posten

    public function open()
    {
        if ($r = $this->prepare()) {
            return $r;
        }
        $deb = Invoices::ready() ? model(InvoiceModel::class)->where('status', 'open')->orderBy('due_date')->findAll() : [];
        $q   = model(PurchaseDocModel::class)->where('paid_at', null)->where('total_incl IS NOT NULL', null, false)
            ->groupStart()->where('state', null)->orWhereNotIn('state', ['paid', 'pending_payment'])->groupEnd();
        if (db_connect()->fieldExists('review', 'purchase_docs')) {
            $q->groupStart()->where('review', null)->orWhere('review', 'geboekt')->groupEnd();
        }
        $cre = $q->orderBy('due_date')->orderBy('date')->findAll(1000);
        $bal = Journal::balances(null, date('Y-m-d'));

        return $this->page('accounting/open', $this->common('openstaand', [
            'deb' => $deb, 'cre' => $cre,
            'ledgerDeb' => $bal[Journal::DEBITEUREN]['total'] ?? 0.0, 'ledgerCre' => -($bal[Journal::CREDITEUREN]['total'] ?? 0.0),
        ]), 'Openstaande posten');
    }

    // ------------------------------------------------------------------ export

    public function export()
    {
        if ($r = $this->prepare()) {
            return $r;
        }
        $what = (string) $this->request->getGet('bestand');
        $year = $this->year();
        if ($what === 'xaf') {
            return $this->response->setContentType('application/xml; charset=utf-8')
                ->setHeader('Content-Disposition', 'attachment; filename="auditfile ' . $year . '.xaf"')->setBody(Xaf::export($year));
        }
        if ($what === 'csv') {
            $acc  = Ledgers::all(false);
            $rows = model(JournalLineModel::class)->select('journal_lines.*, e.date, e.journal, e.description AS entry_desc, e.reference, e.id AS eid')
                ->join('journal_entries e', 'e.id = journal_lines.entry_id')->where('e.date >=', $year . '-01-01')->where('e.date <=', $year . '-12-31')
                ->orderBy('e.date')->orderBy('e.id')->orderBy('journal_lines.id')->findAll();
            $out = fopen('php://temp', 'w+');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Boeking', 'Datum', 'Dagboek', 'Omschrijving', 'Kenmerk', 'Rekening', 'Rekeningnaam', 'Debet', 'Credit', 'Regel', 'Relatie', 'Btw-rubriek'], ';');
            foreach ($rows as $r) {
                $a = (float) $r['amount'];
                fputcsv($out, [$r['eid'], $r['date'], $r['journal'], $r['entry_desc'], $r['reference'], $r['account_code'], $acc[$r['account_code']]['name'] ?? '',
                    $a > 0 ? number_format($a, 2, ',', '') : '', $a < 0 ? number_format(-$a, 2, ',', '') : '', $r['description'], $r['relation'], $r['vat_box']], ';');
            }
            rewind($out);

            return $this->response->setContentType('text/csv; charset=utf-8')->setHeader('Content-Disposition', 'attachment; filename="journaal ' . $year . '.csv"')->setBody(stream_get_contents($out));
        }

        return $this->page('accounting/export', $this->common('export', ['year' => $year]), 'Export');
    }

    /** Bij de Belastingdienst ingediend bedrag (5g) per kwartaal, om te vergelijken */
    public function vatFiled()
    {
        $from = (string) $this->request->getPost('from');
        $raw  = trim((string) $this->request->getPost('amount'));
        $map  = json_decode((string) Setting::get('vat.filed', '{}'), true) ?: [];
        if (preg_match('/^\d{4}-\d{2}-01$/', $from)) {
            if ($raw === '') {
                unset($map[$from]);
            } else {
                $map[$from] = round(InvoicesController::parseNumber($raw), 2);
            }
            Setting::set('vat.filed', json_encode($map));
        }

        return redirect()->to(site_url('boekhouding/btw?jaar=' . substr($from, 0, 4) . '&q=' . (int) ceil((int) substr($from, 5, 2) / 3)));
    }

    // ------------------------------------------------------------------ overstap

    public function switchover()
    {
        if ($r = $this->prepare()) {
            return $r;
        }
        $db    = db_connect();
        $mb    = new \App\Libraries\Moneybird();
        $start = Journal::start();
        $items = [];
        $add   = static function (string $group, string $title, ?bool $ok, string $detail, ?string $url = null, ?string $action = null, ?string $actionLabel = null) use (&$items) {
            $items[$group][] = compact('title', 'ok', 'detail', 'url', 'action', 'actionLabel');
        };

        // 1. Gegevens
        $mbInv = $db->tableExists('mb_journal_docs') ? $db->query('SELECT COUNT(*) n, MIN(invoice_date) a, MAX(invoice_date) b FROM ' . $db->prefixTable('invoices') . " WHERE external_id LIKE 'mb:%'")->getRowArray() : ['n' => 0];
        $bankUntil = (string) Setting::get('mb.importedBankUntil', '');
        $add('gegevens', 'Moneybird-gegevens geïmporteerd', (int) $mbInv['n'] > 0, (int) $mbInv['n'] > 0 ? $mbInv['n'] . ' verkoopfacturen van ' . datum($mbInv['a']) . ' t/m ' . datum($mbInv['b']) . ($bankUntil ? '; bank t/m ' . datum($bankUntil) : '') . '. Importeer tot het moment dat bunq het overneemt.' : 'Nog niets geïmporteerd.', site_url('boekhouding/import'));
        // bunq sluit aan op de Moneybird-bank?
        $gaps = [];
        if (\App\Libraries\Bank::ready()) {
            foreach ($db->query('SELECT a.name, MAX(CASE WHEN t.external_id LIKE \'mb%\' THEN t.date END) mbd, MIN(CASE WHEN t.external_id NOT LIKE \'mb%\' THEN t.date END) bq FROM ' . $db->prefixTable('bank_accounts') . ' a LEFT JOIN ' . $db->prefixTable('bank_transactions') . ' t ON t.account_id = a.id WHERE a.active = 1 GROUP BY a.id, a.name')->getResultArray() as $r) {
                $from = $r['mbd'] ? date('Y-m-d', strtotime($r['mbd'] . ' +1 day')) : $start;
                if ($r['bq'] && $r['bq'] > $from && (strtotime($r['bq']) - strtotime($from)) > 3 * 86400) {
                    $gaps[] = $r['name'] . ': ' . datum($from) . ' t/m ' . datum(date('Y-m-d', strtotime($r['bq'] . ' -1 day')));
                }
            }
        }
        $add('gegevens', 'Bank sluit aan (Moneybird → bunq)', $gaps === [], $gaps === [] ? 'Geen gat tussen de bankmutaties uit Moneybird en die uit bunq.' : 'Mutaties ontbreken: ' . implode('; ', $gaps) . '. Importeer die periode uit Moneybird, of haal bij Bank meer dagen terug op.', site_url('boekhouding/import'));
        $begin = model(JournalEntryModel::class)->where('journal', 'begin')->where('date', $start)->first();
        $add('gegevens', 'Beginbalans per ' . datum($start), (bool) $begin, $begin ? 'Ingevoerd.' : 'De eindbalans van het jaar ervoor (van je boekhouder): bank, debiteuren, crediteuren, btw, eigen vermogen.', site_url($begin ? 'boekhouding/memoriaal/' . $begin['id'] : 'boekhouding/memoriaal/nieuw?dagboek=begin'));
        $checked = Setting::get('journal.mapChecked', '') === '1';
        $add('gegevens', 'Grootboekvertaling gecontroleerd', $checked, 'Hoe de Moneybird-grootboeken op eigen rekeningen terechtkomen (vooral btw, privé, bank).', site_url('boekhouding/instellingen'), $checked ? null : 'mapChecked', 'Gecontroleerd');
        if (\App\Libraries\Assets::ready()) {
            $unl = \App\Libraries\Assets::unlinkedLines();
            $nA  = model(\App\Models\AssetModel::class)->countAllResults();
            $add('gegevens', 'Bezittingen en afschrijving', $unl === [], ($nA ? $nA . ' bezittingen. ' : 'Nog geen bezittingen. ') . ($unl === [] ? 'Alle investeringen staan erin.' : count($unl) . ' investering(en) op een bezittingsrekening zonder bezitting (dus zonder afschrijving).') . ' Bezittingen van vóór de start: boekwaarde in de beginbalans.', site_url('boekhouding/bezittingen'));
        }
        $vraag = Journal::balances(null, date('Y-m-d'))[Journal::VRAAGPOSTEN]['total'] ?? 0.0;
        $add('gegevens', 'Vraagposten weggewerkt', abs($vraag) < 0.005, abs($vraag) < 0.005 ? 'Niets meer op 2999.' : euro($vraag) . ' aan bankmutaties nog niet verwerkt.', site_url('bank'));

        // 2. Btw vergelijken en vastleggen
        $filed = json_decode((string) Setting::get('vat.filed', '{}'), true) ?: [];
        $done  = array_column(model(VatReturnModel::class)->findAll(), null, 'period_start');
        for ($y = (int) substr($start, 0, 4); $y <= (int) date('Y'); $y++) {
            foreach (Journal::quarters($y) as $q) {
                if ($q['to'] >= date('Y-m-d') || $q['to'] < $start) {
                    continue;
                }
                $ours = isset($done[$q['from']]) ? json_decode($done[$q['from']]['boxes'], true) : Journal::vatReturn($q['from'], $q['to']);
                $mine = $ours['rounded']['5c'];
                $f    = $filed[$q['from']] ?? null;
                $diff = $f === null ? null : round($mine - $f, 2);
                $ok   = isset($done[$q['from']]) && $f !== null && abs($diff) <= 1;
                $add('btw', 'Btw ' . Journal::periodLabel($q['from'], $q['to']), $ok,
                    'Klantbeheer: ' . euro($mine) . ($f !== null ? ' · ingediend: ' . euro($f) . ' · verschil ' . euro($diff) : ' · ingediend bedrag nog invullen') . (isset($done[$q['from']]) ? ' · vastgelegd' : ' · nog niet vastgelegd'),
                    site_url('boekhouding/btw?jaar=' . $y . '&q=' . $q['q']));
            }
        }

        // 3. Zelf doen wat Moneybird deed
        $co      = Invoices::company();
        $missing = array_keys(array_filter(['naam' => $co['name'], 'adres' => $co['address'], 'KvK' => $co['kvk'], 'btw-nummer' => $co['vat'], 'IBAN' => $co['iban'], 'e-mail' => $co['email']], static fn ($v) => trim((string) $v) === ''));
        $add('zelf', 'Bedrijfsgegevens op facturen en offertes', $missing === [], $missing === [] ? 'Compleet.' : 'Nog invullen: ' . implode(', ', $missing) . '.', site_url('facturen/instellingen'));
        $lastMb = Invoices::ready() ? model(InvoiceModel::class)->like('external_id', 'mb:', 'after')->like('number', date('Y') . '-', 'both')->orderBy('number', 'DESC')->first() : null;
        $add('zelf', 'Factuurnummering loopt door', true, 'Volgende eigen factuur: ' . Invoices::peekNumber() . ($lastMb ? ' (laatste uit Moneybird: ' . $lastMb['number'] . ')' : '') . '. Pas zo nodig "Volgende nummer" aan.', site_url('facturen/instellingen'));
        $crm = Invoices::setting('invoice.mode') === 'crm';
        $add('zelf', 'Abonnementen factureren in klantbeheer', $crm, $crm ? 'De knop "Factuur in klantbeheer" staat voorop bij Facturatie.' : 'Nu nog via Moneybird.', site_url('facturatie'), $crm ? null : 'invoiceMode', 'Overzetten');
        $hf = (string) Setting::get('invoice.hoursFrom', '');
        $add('zelf', 'Uren factureren vanuit klantbeheer', $hf !== '', $hf !== '' ? 'Uren vanaf ' . datum($hf) . ' worden hier gefactureerd.' : 'Kies vanaf welke datum uren hier gefactureerd worden (ervoor: via Moneybird).', site_url('facturen/uren'));
        $add('zelf', 'Offertes zelf versturen met online akkoord', \App\Libraries\QuoteSender::ready() && $co['email'] !== '', 'Knop "Opslaan & versturen" op de offerte; de klant geeft akkoord via een persoonlijke link.', site_url('offertes'));
        $add('zelf', 'Inkoop zelf binnenhalen', \App\Libraries\ClaudeAi::configured(), (\App\Libraries\ClaudeAi::configured() ? 'AI-herkenning staat aan.' : 'AI-herkenning staat uit.') . (Setting::get('purchase.mailbox', '') ? ' Inkoopmailbox: ' . Setting::get('purchase.mailbox') . '.' : ' Tip: zet een inkoopmailbox op en laat leveranciers daarheen mailen.'), site_url('inkoop/instellingen'));
        $add('zelf', 'Bank via bunq', \App\Libraries\Bunq::connected(), \App\Libraries\Bunq::connected() ? 'Verbonden; mutaties worden elk uur opgehaald.' : 'Nog niet verbonden.', site_url('bank/instellingen'));

        // 4. Moneybird uitzetten
        $off = \App\Libraries\Moneybird::switchedOff();
        $add('uit', 'Moneybird uitzetten in klantbeheer', $off, $off
            ? 'Uit: geen offertes, uren, kilometers of inkoop meer van/naar Moneybird. Kilometers boekt klantbeheer nu zelf.'
            : 'Daarna gaat niets meer naar of uit Moneybird: offertes verstuur je zelf, uren en kilometers blijven hier, inkoop komt via het postvak. Terugzetten kan altijd.',
            null, $off ? 'mbOn' : ($mb->hasCredentials() ? 'mbOff' : null), $off ? 'Weer aanzetten' : 'Moneybird uitzetten');
        $pdf = Invoices::ready() && $db->fieldExists('external_id', 'invoices') ? model(InvoiceModel::class)->like('external_id', 'mb:', 'after')->where('pdf_path', null)->countAllResults() : 0;
        $add('uit', 'Archief compleet', $pdf === 0, ($pdf ? $pdf . ' factuur-PDF\'s nog ophalen uit Moneybird. ' : 'Factuur-PDF\'s staan in klantbeheer. ') . 'Download ook per jaar de auditfile (XAF) en bewaar die 7 jaar. Pas daarna Moneybird opzeggen.', site_url($pdf ? 'boekhouding/import' : 'boekhouding/export'));

        return $this->page('accounting/switchover', $this->common('overstap', ['items' => $items, 'off' => $off]), 'Overstap van Moneybird');
    }

    public function switchoverAction()
    {
        $a       = (string) $this->request->getPost('action');
        $actions = [
            'mapChecked'  => ['journal.mapChecked', '1', 'Gemarkeerd als gecontroleerd.'],
            'invoiceMode' => ['invoice.mode', 'crm', 'Abonnementen worden voortaan in klantbeheer gefactureerd.'],
            'mbOff'       => ['moneybird.off', '1', 'Moneybird staat uit in klantbeheer. Kilometers en offertes lopen nu via klantbeheer zelf.'],
            'mbOn'        => ['moneybird.off', null, 'Moneybird staat weer aan.'],
        ];
        if (! isset($actions[$a])) {
            return $this->back('Onbekende actie.', 'error', site_url('boekhouding/overstap'));
        }
        [$key, $value, $msg] = $actions[$a];
        Setting::set($key, $value);

        return $this->back($msg, 'message', site_url('boekhouding/overstap'));
    }

    // ------------------------------------------------------------------ import uit Moneybird

    public function import()
    {
        if ($r = $this->prepare()) {
            return $r;
        }
        $begin = model(JournalEntryModel::class)->where('journal', 'begin')->orderBy('date')->findAll();

        return $this->page('accounting/import', $this->common('import', [
            'mbOk'     => (new \App\Libraries\Moneybird())->configured(),
            'ready'    => db_connect()->tableExists('mb_journal_docs'),
            'begin'    => $begin,
            'counts'   => db_connect()->tableExists('mb_journal_docs') ? [
                'verkoop'   => model(InvoiceModel::class)->like('external_id', 'mb:', 'after')->countAllResults(),
                'inkoop'    => model(PurchaseDocModel::class)->where('source', 'moneybird')->countAllResults(),
                'memoriaal' => model(\App\Models\MbJournalDocModel::class)->countAllResults(),
                'bank'      => model(\App\Models\BankTransactionModel::class)->like('external_id', 'mb', 'after')->countAllResults(),
                'activa'    => \App\Libraries\Assets::ready() ? model(\App\Models\AssetModel::class)->where('external_id IS NOT NULL', null, false)->countAllResults() : 0,
                'pdf'       => model(InvoiceModel::class)->like('external_id', 'mb:', 'after')->where('pdf_path', null)->countAllResults(),
            ] : [],
        ]), 'Import uit Moneybird');
    }

    /** Eén importstap (JSON), zodat elke stap binnen de tijd blijft */
    public function importStep($step)
    {
        $from = (string) $this->request->getPost('from');
        $to   = (string) $this->request->getPost('to');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) {
            return $this->response->setStatusCode(400)->setJSON(['error' => 'Kies een geldige periode.']);
        }
        if (! db_connect()->tableExists('mb_journal_docs')) {
            return $this->response->setStatusCode(400)->setJSON(['error' => 'Draai eerst migratie 000029.']);
        }
        @set_time_limit(600);
        try {
            if ($step === 'voorbereiden' && $this->request->getPost('start') && $from < Journal::start()) {
                if (Journal::lockedUntil() !== null) {
                    throw new \RuntimeException('De startdatum kan niet meer vervroegd worden: er is al een btw-aangifte vastgelegd.');
                }
                Setting::set('journal.start', $from);
            }
            $r = match ($step) {
                'voorbereiden' => \App\Libraries\MoneybirdImport::prepare(),
                'verkoop'      => \App\Libraries\MoneybirdImport::sales($from, $to),
                'inkoop'       => \App\Libraries\MoneybirdImport::purchases($from, $to),
                'memoriaal'    => \App\Libraries\MoneybirdImport::journals($from, $to),
                'activa'       => \App\Libraries\MoneybirdImport::assets(),
                'bank'         => \App\Libraries\MoneybirdImport::bank($from, $to),
                'pdf'          => \App\Libraries\MoneybirdImport::pdfs(25),
                'journaal'     => Journal::sync(),
                default        => throw new \RuntimeException('Onbekende stap.'),
            };
        } catch (Throwable $e) {
            return $this->response->setStatusCode(500)->setJSON(['error' => $e->getMessage()]);
        }

        return $this->response->setJSON(['ok' => true, 'result' => $r]);
    }

    // ------------------------------------------------------------------ instellingen

    public function settings()
    {
        if (! Journal::ready()) {
            return $this->back('Draai eerst de migratie voor de boekhouding (Beheer › Onderhoud).', 'error', site_url('beheer/onderhoud'));
        }
        if ($this->request->is('post')) {
            $start = (string) $this->request->getPost('start');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
                if (Journal::lockedUntil() !== null && $start !== Journal::start()) {
                    return $this->back('De startdatum kan niet meer veranderen nadat er een aangifte is vastgelegd.', 'error', site_url('boekhouding/instellingen'));
                }
                Setting::set('journal.start', $start);
            }
            Setting::set('journal.moneybird', $this->request->getPost('moneybird') ? '1' : '0');
            $codes = Ledgers::all();
            foreach ((array) $this->request->getPost('bank') as $id => $code) {
                model(BankAccountModel::class)->update((int) $id, ['ledger_code' => isset($codes[$code]) ? $code : null]);
            }
            $map = [];
            foreach ((array) $this->request->getPost('map') as $mb => $code) {
                if (isset($codes[$code])) {
                    $map[(string) $mb] = $code;
                }
            }
            Setting::set('journal.ledgerMap', json_encode($map));
            Journal::sync();

            return $this->back('Instellingen opgeslagen en journaal bijgewerkt.', 'message', site_url('boekhouding/instellingen'));
        }
        $mbLedgers = [];
        foreach (db_connect()->query('SELECT ledger_id, ledger_name, COUNT(*) AS n FROM ' . db_connect()->prefixTable('purchase_doc_lines') . " WHERE ledger_id IS NOT NULL AND ledger_id NOT LIKE 'gb:%' GROUP BY ledger_id, ledger_name ORDER BY ledger_name")->getResultArray() as $l) {
            $mbLedgers[$l['ledger_id']] = ['ledger_id' => $l['ledger_id'], 'ledger_name' => $l['ledger_name'], 'n' => (int) $l['n']];
        }
        // Alle grootboeken uit Moneybird (na de import), met wat er geraden wordt
        foreach (json_decode((string) Setting::get('mb.ledgers', '{}'), true) ?: [] as $id => $l) {
            $mbLedgers[$id] ??= ['ledger_id' => (string) $id, 'ledger_name' => trim($l['code'] . ' ' . $l['name']), 'n' => 0];
        }
        foreach ($mbLedgers as $id => &$l) {
            $l['guess'] = \App\Libraries\MoneybirdImport::guessLedger((string) $id, '4990');
        }
        unset($l);
        uasort($mbLedgers, static fn ($a, $b) => strcmp((string) $a['ledger_name'], (string) $b['ledger_name']));

        return $this->page('accounting/settings', $this->common('instellingen', [
            'acc'       => Ledgers::all(),
            'banks'     => \App\Libraries\Bank::ready() ? model(BankAccountModel::class)->orderBy('name')->findAll() : [],
            'moneybird' => Setting::get('journal.moneybird', '1') === '1',
            'mbLedgers' => $mbLedgers,
            'map'       => json_decode((string) Setting::get('journal.ledgerMap', '{}'), true) ?: [],
        ]), 'Boekhouding-instellingen');
    }
}
