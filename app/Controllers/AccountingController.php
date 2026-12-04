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
