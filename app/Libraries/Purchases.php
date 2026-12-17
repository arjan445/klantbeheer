<?php

namespace App\Libraries;

use App\Models\PurchaseDocLineModel;
use App\Models\PurchaseDocModel;
use RuntimeException;
use Throwable;

/**
 * Inkoopadministratie: inkoopfacturen en bonnetjes met regels.
 *
 * Eerste bron is Moneybird (overgangsperiode). Elke regel heeft een grootboek en
 * daarmee een soort: materiaal (moet op een project), kleinmateriaal of overig.
 * De indeling per grootboek stel je in; zonder instelling raden we op de naam.
 */
class Purchases
{
    public const KINDS = ['materiaal' => 'Materiaal (op project)', 'kleinmateriaal' => 'Kleinmateriaal', 'overig' => 'Overig'];

    /** Grootboek-ID => soort, zoals ingesteld */
    public static function ledgerKinds(): array
    {
        $m = json_decode((string) Setting::get('purchase.ledgerKinds', ''), true);

        return is_array($m) ? $m : [];
    }

    public static function saveLedgerKinds(array $map): void
    {
        $clean = [];
        foreach ($map as $id => $kind) {
            if (isset(self::KINDS[$kind]) && $id !== '') {
                $clean[(string) $id] = $kind;
            }
        }
        Setting::set('purchase.ledgerKinds', $clean === [] ? null : json_encode($clean));
    }

    /** Soort van een grootboek: ingesteld, anders geraden op de naam */
    public static function kindOf(?string $ledgerId, ?string $ledgerName): string
    {
        if (($code = Ledgers::codeOf($ledgerId)) !== null) {
            return Ledgers::kind($code) ?? 'overig';
        }
        static $map = null;
        $map ??= self::ledgerKinds();
        if ($ledgerId !== null && isset($map[$ledgerId])) {
            return $map[$ledgerId];
        }

        return self::guessKind((string) $ledgerName);
    }

    public static function guessKind(string $name): string
    {
        $n = mb_strtolower($name);
        if (preg_match('/klein\s*materia|kleinmateria|verbruiksmateria|gereedschap/', $n)) {
            return 'kleinmateriaal';
        }
        if (preg_match('/materia|inkoop(waarde)?\s*(omzet|goederen|materia)|kostprijs omzet|inkoopwaarde/', $n)) {
            return 'materiaal';
        }

        return 'overig';
    }

    /**
     * Inkoopfacturen en bonnetjes uit Moneybird ophalen (en bijwerken).
     * Gekoppelde projecten blijven staan.
     *
     * @return array{docs:int, new:int, lines:int}
     */
    public static function importMoneybird(?string $from = null, ?string $to = null): array
    {
        $mb = new Moneybird();
        if (! $mb->configured()) {
            throw new RuntimeException('Moneybird is niet ingesteld.');
        }
        $from ??= date('Y-m-d', strtotime('-3 months'));
        $to ??= date('Y-m-d');
        $period = str_replace('-', '', $from) . '..' . str_replace('-', '', $to);

        $ledgers = [];
        foreach ($mb->ledgerAccounts() as $l) {
            $ledgers[(string) $l['id']] = trim(($l['account_id'] ?? '') . ' ' . ($l['name'] ?? ''));
        }

        $docs  = model(PurchaseDocModel::class);
        $lines = model(PurchaseDocLineModel::class);
        $out   = ['docs' => 0, 'new' => 0, 'lines' => 0];
        $db    = db_connect();

        foreach (['purchase_invoices' => 'invoice', 'receipts' => 'receipt'] as $type => $kind) {
            for ($page = 1; $page <= 50; $page++) {
                $list = $mb->purchaseDocuments($type, $period, $page);
                foreach ($list as $d) {
                    $c    = is_array($d['contact'] ?? null) ? $d['contact'] : [];
                    $name = trim((string) ($c['company_name'] ?? '')) ?: trim(($c['firstname'] ?? '') . ' ' . ($c['lastname'] ?? ''));
                    $row  = [
                        'source'        => 'moneybird',
                        'external_id'   => (string) $d['id'],
                        'kind'          => $kind,
                        'supplier_name' => $name !== '' ? mb_substr($name, 0, 255) : null,
                        'supplier_ref'  => isset($d['contact_id']) ? (string) $d['contact_id'] : null,
                        'reference'     => isset($d['reference']) ? mb_substr((string) $d['reference'], 0, 255) : null,
                        'date'          => $d['date'] ?? null,
                        'due_date'      => $d['due_date'] ?? null,
                        'total_excl'    => isset($d['total_price_excl_tax']) ? (float) $d['total_price_excl_tax'] : null,
                        'total_incl'    => isset($d['total_price_incl_tax']) ? (float) $d['total_price_incl_tax'] : null,
                        'state'         => $d['state'] ?? null,
                    ];
                    if ($row['total_incl'] !== null && $row['total_excl'] !== null && db_connect()->fieldExists('total_vat', 'purchase_docs')) {
                        $row['total_vat'] = round($row['total_incl'] - $row['total_excl'], 2);
                    }
                    $db->transStart();
                    $existing = $docs->where('source', 'moneybird')->where('external_id', $row['external_id'])->first();
                    if ($existing) {
                        $docs->update($existing['id'], $row);
                        $docId = (int) $existing['id'];
                    } else {
                        $docId = (int) $docs->insert($row);
                        $out['new']++;
                    }
                    $out['docs']++;
                    self::moneybirdPayment($docId, $d);

                    $have = [];
                    foreach ($lines->where('doc_id', $docId)->findAll() as $l) {
                        $have[(string) $l['external_id']] = $l;
                    }
                    $seen = [];
                    foreach ($d['details'] ?? [] as $det) {
                        $ext = (string) ($det['id'] ?? '');
                        $lid = isset($det['ledger_account_id']) ? (string) $det['ledger_account_id'] : null;
                        $tot = $det['total_price_excl_tax_with_discount'] ?? null;
                        if ($tot === null) {
                            $tot = (float) ($det['price'] ?? 0) * (float) ($det['amount_decimal'] ?? $det['amount'] ?? 1);
                        }
                        $l = [
                            'doc_id'      => $docId,
                            'external_id' => $ext,
                            'description' => mb_substr(trim((string) ($det['description'] ?? '')), 0, 500) ?: null,
                            'quantity'    => is_numeric($det['amount_decimal'] ?? null) ? (float) $det['amount_decimal'] : (is_numeric($det['amount'] ?? null) ? (float) $det['amount'] : null),
                            'price'       => is_numeric($det['price'] ?? null) ? (float) $det['price'] : null,
                            'total_excl'  => round((float) $tot, 2),
                            'ledger_id'   => $lid,
                            'ledger_name' => $lid !== null ? mb_substr($ledgers[$lid] ?? '', 0, 150) ?: null : null,
                        ];
                        if ($vc = MoneybirdImport::vatCode(isset($det['tax_rate_id']) ? (string) $det['tax_rate_id'] : null)) {
                            $l['vat_code'] = $vc;
                        }
                        if (isset($have[$ext])) {
                            $lines->update($have[$ext]['id'], $l); // project blijft staan
                        } else {
                            $lines->insert($l);
                        }
                        $seen[$ext] = true;
                        $out['lines']++;
                    }
                    // Regels die in Moneybird weg zijn
                    foreach ($have as $ext => $l) {
                        if (! isset($seen[$ext])) {
                            $lines->delete($l['id']);
                        }
                    }
                    $db->transComplete();
                }
                if (count($list) < 100) {
                    break;
                }
            }
        }
        Setting::set('purchase.importedAt', date('Y-m-d H:i:s'));

        return $out;
    }

    /**
     * Betaling van een Moneybird-inkoopdocument zonder bankmutatie (contant, privé, ...) overnemen.
     * Betalingen via de bank komen met de bankimport; een bunq-koppeling blijft altijd staan.
     */
    private static function moneybirdPayment(int $docId, array $d): void
    {
        if (! db_connect()->fieldExists('paid_ref', 'purchase_docs')) {
            return;
        }
        $doc = model(PurchaseDocModel::class)->find($docId);
        if (! $doc || in_array($doc['paid_method'], ['bunq', 'mbbank'], true)) {
            return;
        }
        $manual = array_values(array_filter($d['payments'] ?? [], static fn ($p) => empty($p['financial_mutation_id'])));
        if ($manual === []) {
            return;
        }
        $p      = end($manual);
        $method = match ((string) ($p['manual_payment_action'] ?? '')) {
            'private_payment' => 'prive', 'cash_payment' => 'contant', default => null,
        };
        if ($method === null) {
            return; // handmatig "betaald" via de bank: de bankmutatie (bunq of import) koppelt hem
        }
        model(PurchaseDocModel::class)->update($docId, ['paid_at' => substr((string) $p['payment_date'], 0, 10), 'paid_total' => $doc['total_incl'], 'paid_method' => $method, 'paid_ref' => 'mb:' . $p['id']]);
    }

    /** Voor de geplande taak: laatste 3 maanden bijwerken */
    public static function cron(): string
    {
        $out = [];
        if ((new Moneybird())->configured()) {
            try {
                $r     = self::importMoneybird();
                $out[] = 'Inkoop uit Moneybird: ' . $r['docs'] . ' documenten (' . $r['new'] . ' nieuw), ' . $r['lines'] . ' regels.';
            } catch (Throwable $e) {
                $out[] = 'Inkoop uit Moneybird mislukt: ' . $e->getMessage();
            }
        }
        if (db_connect()->fieldExists('review', 'purchase_docs')) {
            try {
                $m = PurchaseIntake::fetchMail();
                if ($m['mails']) {
                    $out[] = 'Inkoopmailbox: ' . $m['mails'] . ' mails, ' . $m['docs'] . ' nieuwe documenten' . ($m['skipped'] ? ', ' . $m['skipped'] . ' bijlagen overgeslagen' : '') . '.';
                }
            } catch (Throwable $e) {
                $out[] = 'Inkoopmailbox mislukt: ' . $e->getMessage();
            }
            $a = PurchaseIntake::recognizePending();
            if ($a['ok'] || $a['fail']) {
                $out[] = 'Herkend met AI: ' . $a['ok'] . ($a['fail'] ? ', ' . $a['fail'] . ' mislukt' : '') . '.';
            }
        }

        return $out ? implode(' ', $out) : 'Inkoop: niets te doen.';
    }

    /**
     * Materiaalregels zonder project (moeten nog geboekt worden).
     *
     * @return list<array>
     */
    public static function splitsReady(): bool
    {
        return db_connect()->tableExists('purchase_line_splits');
    }

    /** Verdelingen per regel: regel-ID => lijst [project_id, quantity, amount, project_number, project_title] */
    public static function splitsFor(array $lineIds): array
    {
        $lineIds = array_values(array_filter(array_map('intval', $lineIds)));
        if ($lineIds === [] || ! self::splitsReady()) {
            return [];
        }
        $out = [];
        foreach (model(\App\Models\PurchaseLineSplitModel::class)->select('purchase_line_splits.*, projects.number AS project_number, projects.title AS project_title')
            ->join('projects', 'projects.id = purchase_line_splits.project_id', 'left')
            ->whereIn('line_id', $lineIds)->orderBy('purchase_line_splits.id')->findAll() as $s) {
            $out[(int) $s['line_id']][] = $s;
        }

        return $out;
    }

    public static function clearSplits(array $lineIds): void
    {
        $lineIds = array_values(array_filter(array_map('intval', $lineIds)));
        if ($lineIds !== [] && self::splitsReady()) {
            model(\App\Models\PurchaseLineSplitModel::class)->whereIn('line_id', $lineIds)->delete();
        }
    }

    /**
     * Regel verdelen. $parts = lijst [project_id, quantity|null, amount]. Leeg = verdeling weghalen.
     * Geeft een foutmelding terug, of null als het gelukt is.
     */
    public static function saveSplits(array $line, array $parts, array $validProjects): ?string
    {
        $total = round((float) $line['total_excl'], 2);
        $sum   = 0.0;
        $rows  = [];
        foreach ($parts as $p) {
            $pid = (int) ($p['project_id'] ?? 0);
            $amt = round((float) str_replace(',', '.', (string) ($p['amount'] ?? '0')), 2);
            $qty = trim(str_replace(',', '.', (string) ($p['quantity'] ?? '')));
            if ($pid === 0 && $amt == 0.0) {
                continue; // lege rij
            }
            if ($pid === 0 || ! isset($validProjects[$pid])) {
                return 'Kies bij elk deel een project.';
            }
            if (($total >= 0 && $amt <= 0) || ($total < 0 && $amt >= 0)) {
                return 'Elk deel moet een bedrag hebben.';
            }
            $sum += $amt;
            $rows[] = ['line_id' => (int) $line['id'], 'project_id' => $pid, 'quantity' => is_numeric($qty) ? (float) $qty : null, 'amount' => $amt];
        }
        if (abs($sum) > abs($total) + 0.01) {
            return 'De delen zijn samen ' . euro($sum) . ', meer dan de regel (' . euro($total) . ').';
        }
        $db = db_connect();
        $db->transStart();
        self::clearSplits([(int) $line['id']]);
        foreach ($rows as $r) {
            model(\App\Models\PurchaseLineSplitModel::class)->insert($r);
        }
        // De regel zelf staat dan niet meer op één project (rechtstreeks, zodat de model-events de delen laten staan)
        $db->table('purchase_doc_lines')->where('id', (int) $line['id'])
            ->update(['project_id' => null, 'project_set_by' => $rows ? 'verdeeld' : null, 'updated_at' => date('Y-m-d H:i:s')]);
        $db->transComplete();

        return null;
    }

    /** Totaal van de verdeelde delen per project (alleen van regels die nog bestaan) */
    public static function splitTotal(int $projectId): float
    {
        if (! self::splitsReady()) {
            return 0.0;
        }

        return (float) (model(\App\Models\PurchaseLineSplitModel::class)->selectSum('purchase_line_splits.amount', 's')
            ->join('purchase_doc_lines l', 'l.id = purchase_line_splits.line_id')
            ->where('purchase_line_splits.project_id', $projectId)->first()['s'] ?? 0);
    }

    public static function unassignedMaterial(int $limit = 300): array
    {
        $rows = model(PurchaseDocLineModel::class)
            ->select('purchase_doc_lines.*, d.supplier_name, d.reference, d.date, d.kind AS doc_kind, d.external_id AS doc_ext, d.source')
            ->join('purchase_docs d', 'd.id = purchase_doc_lines.doc_id')
            ->where('purchase_doc_lines.project_id', null);
        if (db_connect()->fieldExists('review', 'purchase_docs')) {
            $rows->groupStart()->where('d.review', null)->orWhere('d.review', 'geboekt')->groupEnd(); // nog te controleren: daar kies je het project
        }
        $rows = $rows->orderBy('d.date', 'DESC')->findAll(2000);

        $rows   = array_values(array_filter($rows, static fn ($l) => self::kindOf($l['ledger_id'], $l['ledger_name']) === 'materiaal'));
        $splits = self::splitsFor(array_column($rows, 'id'));
        $rows   = array_filter(array_map(static function ($l) use ($splits) {
            $l['split_sum'] = round(array_sum(array_column($splits[(int) $l['id']] ?? [], 'amount')), 2);

            return $l;
        }, $rows), static fn ($l) => abs((float) $l['total_excl']) - abs($l['split_sum']) > 0.009); // helemaal verdeeld = klaar

        return array_slice(array_values($rows), 0, $limit);
    }
}
