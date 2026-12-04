<?php

namespace App\Controllers;

use App\Libraries\Assets;
use App\Libraries\Journal;
use App\Libraries\Ledgers;
use App\Libraries\Setting;
use App\Models\AssetChangeModel;
use App\Models\AssetModel;
use App\Models\PurchaseDocModel;
use RuntimeException;
use Throwable;

/** Boekhouding › Bezittingen: vaste activa met afschrijving */
class AssetsController extends BaseController
{
    private function prepare()
    {
        if (! Journal::ready() || ! Assets::ready()) {
            return $this->back('Draai eerst de migraties (Beheer › Onderhoud).', 'error', site_url('beheer/onderhoud'));
        }
        try {
            Journal::sync();
        } catch (Throwable $e) {
            session()->setFlashdata('error', 'Journaal bijwerken mislukt: ' . $e->getMessage());
        }

        return null;
    }

    private function common(array $data): array
    {
        return $data + ['tab' => 'bezittingen', 'start' => Journal::start(), 'locked' => Journal::lockedUntil()];
    }

    public function index()
    {
        if ($r = $this->prepare()) {
            return $r;
        }
        $assets  = model(AssetModel::class)->orderBy('disposal_date IS NOT NULL', '', false)->orderBy('purchase_date', 'DESC')->findAll();
        $changes = [];
        foreach (model(AssetChangeModel::class)->orderBy('date')->findAll() as $c) {
            $changes[(int) $c['asset_id']][] = $c;
        }
        $year = (int) ($this->request->getGet('jaar') ?: date('Y'));
        $rows = [];
        foreach ($assets as $a) {
            $ch  = $changes[(int) $a['id']] ?? [];
            $dep = 0.0;
            foreach ($ch as $c) {
                if (substr($c['date'], 0, 4) === (string) $year && in_array($c['type'], ['lineair', 'handmatig'], true)) {
                    $dep -= (float) $c['amount'];
                }
            }
            $rows[] = $a + ['book' => Assets::bookValue($a, null, $ch), 'yearDep' => round($dep, 2), 'mbLeads' => Assets::moneybirdLeads($a)];
        }

        return $this->page('accounting/assets', $this->common([
            'rows' => $rows, 'year' => $year, 'unlinked' => Assets::unlinkedLines(), 'kia' => Assets::perYearTotals(), 'accounts' => Assets::balanceAccounts(),
            'perYear' => Assets::perYear(),
        ]), 'Bezittingen');
    }

    /** Nieuw (eventueel vanuit een inkoopregel) of wijzigen */
    public function edit($id = null)
    {
        if ($r = $this->prepare()) {
            return $r;
        }
        $a = $id ? $this->findOr404(AssetModel::class, $id) : null;
        if ($this->request->is('post')) {
            return $this->save($a);
        }
        if (! $a) {
            $line = (int) $this->request->getGet('regel');
            $a    = ($line ? Assets::fromLine($line) : null) ?? ['name' => '', 'ledger_code' => '0200', 'purchase_date' => date('Y-m-d'), 'purchase_value' => null, 'lifespan_months' => 60, 'residual_value' => 0, 'depreciate' => 1];
            $a += ['id' => null, 'cost_code' => Assets::COST, 'dep_start' => null, 'purchase_doc_id' => null, 'purchase_line_id' => null, 'external_id' => null, 'note' => null,
                'disposal_date' => null, 'disposal_reason' => null, 'disposal_proceeds' => null, 'disposal_account' => null];
        }
        $changes = $a['id'] ? Assets::changes((int) $a['id']) : [];
        $doc     = $a['purchase_doc_id'] ? model(PurchaseDocModel::class)->find($a['purchase_doc_id']) : null;

        return $this->page('accounting/asset', $this->common([
            'a' => $a, 'changes' => $changes, 'doc' => $doc, 'accounts' => Assets::balanceAccounts(),
            'costs' => array_filter(Ledgers::all(), static fn ($l) => $l['category'] === 'kosten'),
            'mbLeads' => $a['id'] ? Assets::moneybirdLeads($a) : false,
        ]), $a['id'] ? $a['name'] : 'Nieuwe bezitting');
    }

    private function save(?array $a)
    {
        $p   = $this->request->getPost();
        $num = static fn ($k) => InvoicesController::parseNumber((string) ($p[$k] ?? ''));
        try {
            if ($a) {
                Assets::assertEditable($a);
            }
            $name = trim((string) ($p['name'] ?? ''));
            $date = (string) ($p['purchase_date'] ?? '');
            $val  = $num('purchase_value');
            if ($name === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $val <= 0) {
                throw new RuntimeException('Vul naam, aanschafdatum en aanschafwaarde (excl. btw) in.');
            }
            $years  = $num('years');
            $months = (int) round($years * 12);
            $res    = $num('residual_value');
            if ($res < 0 || $res >= $val) {
                throw new RuntimeException('De restwaarde moet lager zijn dan de aanschafwaarde.');
            }
            $acc  = Assets::balanceAccounts();
            $all  = Ledgers::all();
            $data = [
                'name' => mb_substr($name, 0, 255), 'purchase_date' => $date, 'purchase_value' => round($val, 2), 'residual_value' => round($res, 2),
                'lifespan_months' => $months > 0 ? $months : null, 'depreciate' => ! empty($p['depreciate']) && $months > 0 ? 1 : 0,
                'dep_start' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($p['dep_start'] ?? '')) ? $p['dep_start'] : null,
                'ledger_code' => isset($acc[$p['ledger_code'] ?? '']) ? $p['ledger_code'] : '0200',
                'cost_code' => isset($all[$p['cost_code'] ?? '']) ? $p['cost_code'] : Assets::COST,
                'note' => trim((string) ($p['note'] ?? '')) ?: null,
            ];
            if (! $a) {
                $data['purchase_doc_id']  = (int) ($p['purchase_doc_id'] ?? 0) ?: null;
                $data['purchase_line_id'] = (int) ($p['purchase_line_id'] ?? 0) ?: null;
            } elseif (Journal::lockedUntil() !== null && $a['purchase_date'] <= Journal::lockedUntil()
                && ($data['purchase_date'] !== $a['purchase_date'] || abs($data['purchase_value'] - (float) $a['purchase_value']) >= 0.005)) {
                throw new RuntimeException('Aanschafdatum en -waarde liggen in een afgesloten periode en kunnen niet meer veranderen.');
            }
            if ($a) {
                model(AssetModel::class)->update($a['id'], $data);
                $id = (int) $a['id'];
            } else {
                $id = (int) model(AssetModel::class)->insert($data);
            }
            Assets::regenerate(model(AssetModel::class)->find($id));
        } catch (Throwable $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        return $this->back('Bezitting opgeslagen; de afschrijving is bijgewerkt.', 'message', site_url('boekhouding/bezittingen/' . $id));
    }

    /** Handmatige waardeverandering (afwaarderen, correctie) */
    public function change($id)
    {
        $a = $this->findOr404(AssetModel::class, $id);
        $p = $this->request->getPost();
        try {
            Assets::assertEditable($a);
            $date = (string) ($p['date'] ?? '');
            $amt  = InvoicesController::parseNumber((string) ($p['amount'] ?? ''));
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || abs($amt) < 0.005) {
                throw new RuntimeException('Vul datum en bedrag in.');
            }
            Journal::assertOpen($date, 'Een waardeverandering');
            $amt = ($p['dir'] ?? 'af') === 'op' ? abs($amt) : -abs($amt);
            if (Assets::bookValue($a, $date) + $amt < -0.004) {
                throw new RuntimeException('De boekwaarde kan niet onder nul.');
            }
            model(AssetChangeModel::class)->insert(['asset_id' => $a['id'], 'date' => $date, 'type' => 'handmatig', 'amount' => round($amt, 2),
                'description' => mb_substr(trim((string) ($p['description'] ?? '')) ?: 'Waardeverandering', 0, 255), 'external' => 0]);
            Assets::regenerate($a);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('boekhouding/bezittingen/' . $id));
        }

        return $this->back('Waardeverandering geboekt; de afschrijving daarna is aangepast.', 'message', site_url('boekhouding/bezittingen/' . $id));
    }

    public function deleteChange($id, $changeId)
    {
        $a = $this->findOr404(AssetModel::class, $id);
        $c = model(AssetChangeModel::class)->where('asset_id', $id)->find($changeId);
        try {
            if (! $c || $c['type'] !== 'handmatig' || $c['external_id'] !== null) {
                throw new RuntimeException('Alleen eigen handmatige waardeveranderingen kun je verwijderen.');
            }
            Journal::assertOpen($c['date'], 'Deze waardeverandering');
            model(AssetChangeModel::class)->delete($c['id']);
            Assets::regenerate($a);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('boekhouding/bezittingen/' . $id));
        }

        return $this->back('Waardeverandering verwijderd.', 'message', site_url('boekhouding/bezittingen/' . $id));
    }

    /** Verkopen, afdanken of privé nemen (of dat ongedaan maken) */
    public function dispose($id)
    {
        $a = $this->findOr404(AssetModel::class, $id);
        $p = $this->request->getPost();
        try {
            Assets::assertEditable($a);
            if (! empty($p['undo'])) {
                if (! $a['disposal_date']) {
                    throw new RuntimeException('Deze bezitting is niet afgevoerd.');
                }
                Journal::assertOpen($a['disposal_date'], 'Het afvoeren');
                model(AssetModel::class)->update($a['id'], ['disposal_date' => null, 'disposal_reason' => null, 'disposal_proceeds' => null, 'disposal_account' => null]);
                Assets::regenerate(model(AssetModel::class)->find($a['id']));

                return $this->back('Afvoeren ongedaan gemaakt.', 'message', site_url('boekhouding/bezittingen/' . $id));
            }
            $date   = (string) ($p['disposal_date'] ?? '');
            $reason = (string) ($p['disposal_reason'] ?? '');
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! isset(Assets::REASONS[$reason])) {
                throw new RuntimeException('Kies datum en reden.');
            }
            if ($date < $a['purchase_date'] || $date > date('Y-m-d')) {
                throw new RuntimeException('De datum moet tussen aanschaf en vandaag liggen.');
            }
            Journal::assertOpen($date, 'Het afvoeren');
            $proceeds = $reason === 'afgedankt' ? 0.0 : max(0.0, InvoicesController::parseNumber((string) ($p['disposal_proceeds'] ?? '')));
            $account  = match ($reason) { 'verkocht' => (string) ($p['disposal_account'] ?? '8000'), 'prive' => '0910', default => null };
            if ($account !== null && ! isset(Ledgers::all()[$account])) {
                $account = $reason === 'prive' ? '0910' : '8000';
            }
            model(AssetModel::class)->update($a['id'], ['disposal_date' => $date, 'disposal_reason' => $reason, 'disposal_proceeds' => $proceeds > 0 ? round($proceeds, 2) : null, 'disposal_account' => $proceeds > 0 ? $account : null]);
            Assets::regenerate(model(AssetModel::class)->find($a['id']));
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('boekhouding/bezittingen/' . $id));
        }

        return $this->back('Afgevoerd: de afschrijving loopt tot ' . datum($date) . ' en de rest van de boekwaarde is geboekt als boekresultaat.', 'message', site_url('boekhouding/bezittingen/' . $id));
    }

    public function delete($id)
    {
        $a = $this->findOr404(AssetModel::class, $id);
        try {
            if ($a['external_id'] !== null) {
                throw new RuntimeException('Een bezitting uit Moneybird verwijder je in Moneybird (anders komt hij met de volgende import terug).');
            }
            $locked = Journal::lockedUntil();
            if ($locked !== null && model(AssetChangeModel::class)->where('asset_id', $id)->where('date <=', $locked)->countAllResults() > 0) {
                throw new RuntimeException('Er zijn al afschrijvingen in een afgesloten periode geboekt; voer de bezitting liever af.');
            }
            model(AssetChangeModel::class)->where('asset_id', $id)->delete();
            model(AssetModel::class)->delete($id);
            Journal::sync();
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('boekhouding/bezittingen/' . $id));
        }

        return $this->back('Bezitting verwijderd.', 'message', site_url('boekhouding/bezittingen'));
    }

    /** Inkoopregel op een bezittingsrekening negeren (bijv. onderdeel van een andere bezitting) */
    public function ignoreLine($lineId)
    {
        $ids   = array_map('intval', json_decode((string) Setting::get('assets.ignoredLines', '[]'), true) ?: []);
        $ids[] = (int) $lineId;
        Setting::set('assets.ignoredLines', json_encode(array_values(array_unique($ids))));

        return $this->back('Regel genegeerd: daar hoort geen aparte bezitting bij.', 'message', site_url('boekhouding/bezittingen'));
    }

    public function settings()
    {
        Setting::set('assets.period', $this->request->getPost('period') === 'jaar' ? 'jaar' : null);
        try {
            Journal::sync();
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('boekhouding/bezittingen'));
        }

        return $this->back('Afschrijven gaat nu per ' . (Assets::perYear() ? 'jaar (op 31 december)' : 'maand') . '. Alleen open periodes zijn aangepast.', 'message', site_url('boekhouding/bezittingen'));
    }
}
