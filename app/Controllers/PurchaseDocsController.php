<?php

namespace App\Controllers;

use App\Libraries\ClaudeAi;
use App\Libraries\Ledgers;
use App\Libraries\Network;
use App\Libraries\Projects;
use App\Libraries\PurchaseIntake;
use App\Libraries\Setting;
use App\Models\LedgerAccountModel;
use App\Models\PurchaseDocLineModel;
use App\Models\PurchaseDocModel;
use Throwable;

/** Eigen inkoopdocumenten: uploaden, herkennen (AI/UBL), controleren en boeken */
class PurchaseDocsController extends BaseController
{
    private function ready()
    {
        if (! db_connect()->fieldExists('review', 'purchase_docs')) {
            return $this->back('Draai eerst de migratie voor inkoop en bank (Beheer › Onderhoud).', 'error', site_url('beheer/onderhoud'));
        }

        return null;
    }

    /** Bestanden uploaden (meerdere tegelijk, ook foto's van de telefoon) */
    public function upload()
    {
        if ($r = $this->ready()) {
            return $r;
        }
        $files = array_merge($this->request->getFileMultiple('files') ?: [], array_filter([$this->request->getFile('photo')]));
        $new   = $dup = 0;
        $ids   = [];
        $errs  = [];
        @set_time_limit(300);
        foreach ($files as $f) {
            if (! $f || ! $f->isValid()) {
                if ($f && $f->getError() !== UPLOAD_ERR_NO_FILE) {
                    $errs[] = $f->getClientName() . ': ' . $f->getErrorString();
                }

                continue;
            }
            try {
                $r = PurchaseIntake::addFile((string) file_get_contents($f->getTempName()), $f->getClientName(), $f->getClientMimeType(), 'upload');
                $r['new'] ? $new++ : $dup++;
                $ids[] = $r['id'];
            } catch (Throwable $e) {
                $errs[] = $e->getMessage();
            }
        }
        // Meteen herkennen (een paar; de rest doet de geplande taak of de knop)
        $recognized = 0;
        if (ClaudeAi::configured()) {
            foreach (array_slice($ids, 0, 5) as $id) {
                $d = model(PurchaseDocModel::class)->find($id);
                if ($d && $d['review'] === 'nieuw') {
                    try {
                        PurchaseIntake::recognize($id);
                        $recognized++;
                    } catch (Throwable $e) {
                        if (count($ids) > 1) { // bij één bestand toont de documentpagina de fout al
                            $errs[] = ($d['file_name'] ?: 'Bestand') . ': herkennen mislukt (' . $e->getMessage() . ')';
                        }
                    }
                }
            }
        }
        $msg = $new . ' document' . ($new === 1 ? '' : 'en') . ' toegevoegd' . ($recognized ? ', ' . $recognized . ' herkend' : '') . ($dup ? ', ' . $dup . ' stond' . ($dup === 1 ? '' : 'en') . ' er al' : '') . '.';
        if ($errs) {
            session()->setFlashdata('error', implode(' ', $errs));
        }
        if (count($ids) === 1) {
            return redirect()->to(site_url('inkoop/document/' . $ids[0]))->with('message', $msg);
        }

        return $this->back($msg, 'message', site_url('inkoop?tab=postvak'));
    }

    public function show($id)
    {
        if ($r = $this->ready()) {
            return $r;
        }
        $doc = $this->findOr404(PurchaseDocModel::class, $id);
        if ($doc['review'] === null) {
            return redirect()->to(site_url('inkoop?tab=alles&maand=' . substr((string) $doc['date'], 0, 7)));
        }
        $lines = model(PurchaseDocLineModel::class)->where('doc_id', $id)->orderBy('id')->findAll();
        $queue = array_column(model(PurchaseDocModel::class)->select('id')->whereIn('review', ['nieuw', 'herkend'])->orderBy('created_at')->findAll(), 'id');
        $pos   = array_search((int) $id, array_map('intval', $queue), true);

        return $this->page('purchases/doc', [
            'doc'      => $doc,
            'lines'    => $lines,
            'ledgers'  => Ledgers::forPurchases(),
            'projects' => Projects::options(),
            'dup'      => PurchaseIntake::duplicateOf($doc),
            'next'     => $pos !== false && isset($queue[$pos + 1]) ? (int) $queue[$pos + 1] : null,
            'ai'       => ClaudeAi::configured(),
            'ai_data'  => json_decode((string) $doc['ai_json'], true) ?: null,
            'assets'   => \App\Libraries\Assets::ready() && $lines ? array_column(model(\App\Models\AssetModel::class)->whereIn('purchase_line_id', array_column($lines, 'id'))->findAll(), null, 'purchase_line_id') : [],
        ], 'Inkoopdocument');
    }

    /** Gecontroleerde gegevens opslaan (en eventueel boeken) */
    public function save($id)
    {
        $doc = $this->findOr404(PurchaseDocModel::class, $id);
        if ($doc['review'] === null) {
            return $this->back('Dit document komt uit Moneybird.', 'error', site_url('inkoop'));
        }
        if ($doc['review'] === 'geboekt' && $this->request->getPost('after') !== 'boeken') {
            return $this->back('Dit document is geboekt. Zet het eerst terug naar controle om te wijzigen.', 'error', site_url('inkoop/document/' . $id));
        }
        $p    = $this->request->getPost();
        $num  = static fn ($v) => trim((string) $v) === '' ? null : InvoicesController::parseNumber((string) $v);
        $date = static fn ($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? (string) $v : null;
        $set  = [
            'supplier_name' => mb_substr(trim((string) ($p['supplier_name'] ?? '')), 0, 255) ?: null,
            'supplier_vat'  => PurchaseIntake::normVat($p['supplier_vat'] ?? null),
            'supplier_iban' => PurchaseIntake::normIban($p['supplier_iban'] ?? null),
            'supplier_kvk'  => trim((string) ($p['supplier_kvk'] ?? '')) ?: null,
            'reference'     => mb_substr(trim((string) ($p['reference'] ?? '')), 0, 255) ?: null,
            'kind'          => ($p['kind'] ?? '') === 'receipt' ? 'receipt' : 'invoice',
            'date'          => $date($p['date'] ?? ''),
            'due_date'      => $date($p['due_date'] ?? ''),
            'total_excl'    => $num($p['total_excl'] ?? ''),
            'total_vat'     => $num($p['total_vat'] ?? ''),
            'total_incl'    => $num($p['total_incl'] ?? ''),
            'notes'         => trim((string) ($p['notes'] ?? '')) ?: null,
        ];
        if (! empty($p['paid'])) {
            $set['paid_at']     = $date($p['paid_at'] ?? '') ?? ($doc['paid_at'] ?: ($set['date'] ?? date('Y-m-d')));
            $set['paid_total']  = $set['total_incl'];
            $set['paid_method'] = in_array($p['paid_method'] ?? '', ['bunq', 'bank', 'kaart', 'contant', 'prive'], true) ? $p['paid_method'] : 'bank';
        } elseif ($doc['paid_method'] !== 'bunq') { // een bunq-koppeling haal je weg bij Bank
            $set += ['paid_at' => null, 'paid_total' => null, 'paid_method' => null];
        }
        if ($doc['review'] === 'nieuw') {
            $set['review'] = 'herkend';
        }
        $ledgers = Ledgers::all();
        $valid   = array_flip(array_map('intval', array_column(Projects::options(), 'id')));
        $db      = db_connect();
        $db->transStart();
        model(PurchaseDocModel::class)->update($id, $set);
        $keep = [];
        foreach ((array) ($p['lines'] ?? []) as $l) {
            $desc = trim((string) ($l['description'] ?? ''));
            $tot  = $num($l['total_excl'] ?? '');
            if ($desc === '' && $tot === null) {
                continue;
            }
            $code = (string) ($l['ledger'] ?? '');
            $pid  = (int) ($l['project_id'] ?? 0);
            $row  = [
                'doc_id'      => (int) $id,
                'description' => mb_substr($desc, 0, 500),
                'quantity'    => $num($l['quantity'] ?? ''),
                'price'       => $num($l['price'] ?? ''),
                'total_excl'  => $tot ?? 0,
                'vat_code'    => in_array($l['vat_code'] ?? '', ['21', '9', '0', 'verlegd', 'eu', 'vrij'], true) ? $l['vat_code'] : null,
                'ledger_id'   => isset($ledgers[$code]) ? Ledgers::id($code) : null,
                'ledger_name' => isset($ledgers[$code]) ? Ledgers::label($code) : null,
                'project_id'  => $pid && isset($valid[$pid]) ? $pid : null,
            ];
            $row['project_set_by'] = $row['project_id'] ? 'hand' : null;
            $lid = (int) ($l['id'] ?? 0);
            if ($lid && model(PurchaseDocLineModel::class)->where('doc_id', $id)->find($lid)) {
                model(PurchaseDocLineModel::class)->update($lid, $row);
                $keep[] = $lid;
            } else {
                $keep[] = (int) model(PurchaseDocLineModel::class)->insert($row + ['external_id' => 'h' . bin2hex(random_bytes(4))]);
            }
        }
        $del = model(PurchaseDocLineModel::class)->where('doc_id', $id);
        if ($keep) {
            $del->whereNotIn('id', $keep);
        }
        $del->delete();
        $db->transComplete();

        if (($p['after'] ?? '') === 'boeken') {
            try {
                $warn = PurchaseIntake::book((int) $id);
            } catch (Throwable $e) {
                return $this->back('Opgeslagen, maar nog niet geboekt: ' . $e->getMessage(), 'error', site_url('inkoop/document/' . $id));
            }
            // Investering? Dan meteen de bezitting aanmaken (levensduur), zodat hij afgeschreven wordt
            if (! $warn && \App\Libraries\Assets::ready()) {
                $bal = \App\Libraries\Assets::balanceAccounts();
                foreach (model(\App\Models\PurchaseDocLineModel::class)->where('doc_id', $id)->findAll() as $l) {
                    if (isset($bal[(string) \App\Libraries\Ledgers::codeOf($l['ledger_id'])]) && ! model(\App\Models\AssetModel::class)->where('purchase_line_id', $l['id'])->first()) {
                        return $this->back('Geboekt. Dit is een investering: controleer de levensduur en restwaarde, dan wordt hij automatisch afgeschreven.', 'message', site_url('boekhouding/bezittingen/nieuw?regel=' . $l['id']));
                    }
                }
            }
            $next = model(PurchaseDocModel::class)->whereIn('review', ['nieuw', 'herkend'])->orderBy('created_at')->first();
            $msg  = 'Geboekt.' . ($warn ? ' Let op: ' . implode(' ', $warn) : '');

            return $this->back($msg, $warn ? 'error' : 'message', $next ? site_url('inkoop/document/' . $next['id']) : site_url('inkoop?tab=postvak'));
        }

        return $this->back('Opgeslagen.', 'message', site_url('inkoop/document/' . $id));
    }

    public function recognize($id)
    {
        $doc = $this->findOr404(PurchaseDocModel::class, $id);
        if ($doc['review'] === 'geboekt') {
            return $this->back('Zet het document eerst terug naar controle.', 'error', site_url('inkoop/document/' . $id));
        }
        if ($doc['review'] === 'herkend') {
            model(PurchaseDocModel::class)->update($id, ['review' => 'nieuw']);
        }
        try {
            PurchaseIntake::recognize((int) $id);
        } catch (Throwable $e) {
            return $this->back('Herkennen mislukt: ' . $e->getMessage(), 'error', site_url('inkoop/document/' . $id));
        }

        return $this->back('Opnieuw herkend. Controleer de gegevens.', 'message', site_url('inkoop/document/' . $id));
    }

    /** Geboekt document terug naar controle */
    public function unbook($id)
    {
        $doc = $this->findOr404(PurchaseDocModel::class, $id);
        if ($msg = $this->lockedEntry((int) $id)) {
            return $this->back($msg, 'error', site_url('inkoop/document/' . $id));
        }
        if ($doc['review'] === 'geboekt') {
            model(PurchaseDocModel::class)->update($id, ['review' => 'herkend', 'booked_at' => null, 'booked_by' => null]);
        }

        return redirect()->to(site_url('inkoop/document/' . $id));
    }

    public function delete($id)
    {
        $doc = $this->findOr404(PurchaseDocModel::class, $id);
        if ($doc['review'] === null || $doc['review'] === 'geboekt') {
            return $this->back('Een geboekt document verwijder je niet (bewaarplicht). Zet het eerst terug naar controle als het echt weg moet.', 'error', site_url('inkoop/document/' . $id));
        }
        if ($doc['paid_method'] === 'bunq') {
            return $this->back('Dit document is gekoppeld aan een bankmutatie; haal die koppeling eerst weg bij Bank.', 'error', site_url('inkoop/document/' . $id));
        }
        $db = db_connect();
        $db->transStart();
        model(PurchaseDocLineModel::class)->where('doc_id', $id)->delete();
        model(PurchaseDocModel::class)->delete($id);
        $db->transComplete();
        if ($doc['file_path'] && ! str_contains((string) $doc['file_path'], '..') && is_file(WRITEPATH . $doc['file_path'])) {
            @unlink(WRITEPATH . $doc['file_path']);
        }

        return $this->back('Document verwijderd.', 'message', site_url('inkoop?tab=postvak'));
    }

    /** Staat de boeking van dit document in een afgesloten periode? */
    private function lockedEntry(int $id): ?string
    {
        if (! \App\Libraries\Journal::ready()) {
            return null;
        }
        $e = model(\App\Models\JournalEntryModel::class)->where('source', 'inkoop')->where('source_id', $id)->first();

        return $e && \App\Libraries\Journal::isLocked($e['date']) ? 'Dit document is geboekt in een afgesloten periode (t/m ' . datum(\App\Libraries\Journal::lockedUntil()) . ') en kan niet meer terug naar controle. Corrigeer met een memoriaalboeking.' : null;
    }

    /** Het originele bestand tonen */
    public function file($id)
    {
        $doc     = $this->findOr404(PurchaseDocModel::class, $id);
        $content = PurchaseIntake::file($doc);
        if ($content === null) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $mime = (string) ($doc['file_mime'] ?: 'application/octet-stream');

        return $this->response->setContentType($mime === 'application/xml' ? 'text/plain' : $mime)
            ->setHeader('Content-Disposition', ($this->request->getGet('download') ? 'attachment' : 'inline') . '; filename="' . str_replace('"', '', (string) ($doc['file_name'] ?: 'document')) . '"')
            ->setHeader('Cache-Control', 'private, max-age=3600')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setBody($content);
    }

    // ------------------------------------------------------------------ instellingen en rekeningschema

    public function settings()
    {
        if ($r = $this->ready()) {
            return $r;
        }
        if ($this->request->is('post')) {
            Network::saveSecretIf('ai.apiKey', $this->request->getPost('ai_key'), (bool) $this->request->getPost('ai_key_clear'));
            Setting::set('ai.model', trim((string) $this->request->getPost('ai_model')) ?: ClaudeAi::DEFAULT_MODEL);
            $box = trim((string) $this->request->getPost('mailbox'));
            Setting::set('purchase.mailbox', filter_var($box, FILTER_VALIDATE_EMAIL) ? $box : '');
            if ($this->request->getPost('test') === 'mail') {
                try {
                    $m = PurchaseIntake::fetchMail();

                    return $this->back('Mailbox gelezen: ' . $m['mails'] . ' ongelezen mails, ' . $m['docs'] . ' nieuwe documenten.', 'message', site_url('inkoop/instellingen'));
                } catch (Throwable $e) {
                    return $this->back($e->getMessage(), 'error', site_url('inkoop/instellingen'));
                }
            }

            return $this->back('Instellingen opgeslagen.', 'message', site_url('inkoop/instellingen'));
        }

        return $this->page('purchases/settings', [
            'aiSet'   => ClaudeAi::configured(),
            'model'   => ClaudeAi::model(),
            'mailbox' => (string) Setting::get('purchase.mailbox', ''),
            'graph'   => \App\Libraries\Mailer::settings()['transport'] === 'graph',
            'ledgers' => model(LedgerAccountModel::class)->orderBy('code')->findAll(),
        ], 'Inkoop-instellingen');
    }

    /** Rekeningschema bijwerken: bestaande rekeningen en een nieuwe */
    public function ledgerAccounts()
    {
        $m = model(LedgerAccountModel::class);
        foreach ((array) $this->request->getPost('acc') as $id => $a) {
            $m->update((int) $id, [
                'name'     => mb_substr(trim((string) ($a['name'] ?? '')), 0, 150) ?: 'Naamloos',
                'category' => isset(Ledgers::CATEGORIES[$a['category'] ?? '']) ? $a['category'] : 'kosten',
                'kind'     => in_array($a['kind'] ?? '', ['materiaal', 'kleinmateriaal', 'overig'], true) ? $a['kind'] : 'overig',
                'active'   => empty($a['active']) ? 0 : 1,
            ]);
        }
        $new = (array) $this->request->getPost('new');
        $code = preg_replace('/\D/', '', (string) ($new['code'] ?? ''));
        if ($code !== '' && trim((string) ($new['name'] ?? '')) !== '') {
            if ($m->where('code', $code)->first()) {
                return $this->back('Rekening ' . $code . ' bestaat al.', 'error', site_url('inkoop/instellingen#rekeningen'));
            }
            $m->insert([
                'code' => $code, 'name' => mb_substr(trim((string) $new['name']), 0, 150), 'active' => 1,
                'category' => isset(Ledgers::CATEGORIES[$new['category'] ?? '']) ? $new['category'] : 'kosten',
                'kind'     => in_array($new['kind'] ?? '', ['materiaal', 'kleinmateriaal', 'overig'], true) ? $new['kind'] : 'overig',
            ]);
        }

        return $this->back('Rekeningschema opgeslagen.', 'message', site_url('inkoop/instellingen#rekeningen'));
    }
}
