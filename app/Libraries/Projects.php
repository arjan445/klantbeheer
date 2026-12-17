<?php

namespace App\Libraries;

use App\Models\ProjectCostModel;
use App\Models\ProjectModel;
use App\Models\PurchaseDocLineModel;
use App\Models\QuoteLineModel;
use App\Models\QuoteModel;
use App\Models\TimeEntryModel;

/**
 * Projecten en nacalculatie.
 *
 * Begroot = de geaccepteerde offertes van het project (meerwerk is een extra
 * offerte). Is er nog niets geaccepteerd, dan alle offertes behalve de afgewezen,
 * als voorlopige begroting. Calculaties zijn intern rekenwerk en tellen niet mee.
 *
 * Werkelijk = uren op het project × kostprijs per uur, materiaalinkoop op het
 * project, en overige kosten.
 */
class Projects
{
    public const STATUSES = [
        'offerte'    => ['Offerte', 'secondary'],
        'lopend'     => ['Lopend', 'primary'],
        'opgeleverd' => ['Opgeleverd', 'info'],
        'afgesloten' => ['Afgesloten', 'success'],
        'vervallen'  => ['Vervallen', 'light'],
    ];

    public const COST_CATEGORIES = ['overig' => 'Overig', 'onderaanneming' => 'Onderaanneming', 'materiaal' => 'Materiaal'];

    /** Volgend projectnummer: P2026-001 */
    public static function nextNumber(): string
    {
        $prefix = 'P' . date('Y') . '-';
        $last   = model(ProjectModel::class)->like('number', $prefix, 'after')->orderBy('number', 'DESC')->first();
        $n      = $last ? (int) substr($last['number'], strlen($prefix)) + 1 : 1;

        return $prefix . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }

    /** Eigen kostprijs per uur (project, anders standaard) */
    public static function hourCost(?array $project = null): float
    {
        if ($project !== null && $project['hour_cost'] !== null && $project['hour_cost'] !== '') {
            return (float) $project['hour_cost'];
        }

        return (float) (Setting::get('projects.hourCost', '40') ?: 40);
    }

    /**
     * Begroot en werkelijk voor één project.
     *
     * @return array{
     *   basis:string, quotes:list<array>,
     *   plan:array{material:float, materialSell:float, hours:float, laborSell:float, laborCost:float, other:float, revenue:float, cost:float, margin:float},
     *   real:array{material:float, hours:float, laborCost:float, other:float, revenue:float, cost:float, margin:float, perHour:?float},
     *   hourCost:float
     * }
     */
    public static function calc(array $project): array
    {
        $pid      = (int) $project['id'];
        $hourCost = self::hourCost($project);
        $quotes   = model(QuoteModel::class)->where('project_id', $pid)->orderBy('id')->findAll();
        $offers   = array_values(array_filter($quotes, static fn ($q) => ($q['kind'] ?? 'offerte') === 'offerte' && $q['status'] !== 'afgewezen'));
        $accepted = array_values(array_filter($offers, static fn ($q) => $q['status'] === 'geaccepteerd'));
        $basis    = 'geaccepteerd';
        $use      = $accepted;
        if ($use === [] && $offers !== []) {
            $use   = $offers;
            $basis = 'voorlopig';
        } elseif ($use === []) {
            $basis = 'geen';
        }

        $plan = ['material' => 0.0, 'materialSell' => 0.0, 'hours' => 0.0, 'laborSell' => 0.0, 'laborCost' => 0.0, 'other' => 0.0, 'revenue' => 0.0];
        if ($use !== []) {
            foreach (model(QuoteLineModel::class)->whereIn('quote_id', array_column($use, 'id'))->findAll() as $l) {
                $qty  = (float) $l['quantity'];
                $sell = (float) $l['sell_price'] * $qty;
                if ($l['type'] === 'material') {
                    $plan['material'] += (float) $l['cost_price'] * $qty;
                    $plan['materialSell'] += $sell;
                } elseif ($l['type'] === 'labor') {
                    $plan['hours'] += $qty;
                    $plan['laborSell'] += $sell;
                }
                $plan['revenue'] += $sell;
            }
        }
        $plan['laborCost'] = $plan['hours'] * $hourCost;
        $plan['cost']      = $plan['material'] + $plan['laborCost'] + $plan['other'];
        $plan['margin']    = $plan['revenue'] - $plan['cost'];

        // Werkelijk
        $minutes = 0;
        foreach (model(TimeEntryModel::class)->where('project_id', $pid)->findAll() as $t) {
            $minutes += TimeEntryModel::minutes($t);
        }
        $real = ['material' => 0.0, 'hours' => round($minutes / 60, 2), 'laborCost' => 0.0, 'other' => 0.0, 'revenue' => $plan['revenue']];
        $real['material'] = (float) (model(PurchaseDocLineModel::class)->selectSum('total_excl', 's')->where('project_id', $pid)->first()['s'] ?? 0)
            + Purchases::splitTotal($pid);
        foreach (model(ProjectCostModel::class)->where('project_id', $pid)->findAll() as $c) {
            if ($c['category'] === 'materiaal') {
                $real['material'] += (float) $c['amount'];
            } else {
                $real['other'] += (float) $c['amount'];
            }
        }
        // Opbrengst: wat er gefactureerd is zodra het project opgeleverd is (anders de opdracht uit de offertes)
        $invoiced = Invoices::invoicedForProject($pid)['total'];
        $revenueFrom = 'offerte';
        if (in_array($project['status'], ['opgeleverd', 'afgesloten'], true) && abs($invoiced) > 0.004) {
            $real['revenue'] = $invoiced;
            $revenueFrom     = 'factuur';
        }
        $real['laborCost'] = $real['hours'] * $hourCost;
        $real['cost']      = $real['material'] + $real['laborCost'] + $real['other'];
        $real['margin']    = $real['revenue'] - $real['cost'];
        // Wat een uur werk opleverde: opbrengst min materiaal en overige kosten, gedeeld door de uren
        $real['perHour'] = $real['hours'] > 0 ? ($real['revenue'] - $real['material'] - $real['other']) / $real['hours'] : null;
        $plan['perHour'] = $plan['hours'] > 0 ? ($plan['revenue'] - $plan['material'] - $plan['other']) / $plan['hours'] : null;

        return ['basis' => $basis, 'quotes' => $quotes, 'used' => array_column($use, 'id'), 'plan' => $plan, 'real' => $real, 'hourCost' => $hourCost,
            'invoiced' => $invoiced, 'revenueFrom' => $revenueFrom];
    }

    /**
     * Voorstel per inkoopregel: welk project? Op omschrijving (komt het product voor
     * in een offerte van het project?) en datum (binnen de looptijd).
     *
     * @param list<array> $lines
     * @return array<int,array{project_id:int, why:string}>
     */
    public static function suggest(array $lines): array
    {
        $projects = model(ProjectModel::class)->whereIn('status', ['offerte', 'lopend', 'opgeleverd'])->findAll();
        if ($projects === [] || $lines === []) {
            return [];
        }
        $byProject = [];
        $qlines    = model(QuoteLineModel::class)->select('quote_lines.description, quotes.project_id, products.sku, products.supplier_sku')
            ->join('quotes', 'quotes.id = quote_lines.quote_id')->join('products', 'products.id = quote_lines.product_id', 'left')
            ->whereIn('quotes.project_id', array_column($projects, 'id'))->where('quote_lines.type', 'material')->findAll();
        foreach ($qlines as $q) {
            $byProject[(int) $q['project_id']][] = $q;
        }
        $norm  = static fn (?string $s) => trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower((string) $s)));
        $codes = static fn (?string $s) => array_filter(explode(' ', $norm($s)), static fn ($w) => strlen($w) >= 4 && preg_match('/\d/', $w)); // typenummers

        $out = [];
        foreach ($lines as $l) {
            $best = null;
            $bestScore = 0;
            $why = '';
            $desc = $norm($l['description']);
            $lineCodes = $codes($l['description']);
            foreach ($projects as $p) {
                $score = 0;
                $reason = '';
                foreach ($byProject[(int) $p['id']] ?? [] as $q) {
                    $qc = array_merge($codes($q['description']), $codes($q['sku']), $codes($q['supplier_sku']));
                    if (array_intersect($lineCodes, $qc)) {
                        $score += 10;
                        $reason = 'staat in de offerte';
                        break;
                    }
                    similar_text($desc, $norm($q['description']), $pct);
                    if ($pct >= 70) {
                        $score += 6;
                        $reason = 'lijkt op een offerteregel';
                        break;
                    }
                }
                if ($score > 0 && $l['date'] && $p['start_date']) {
                    $from = strtotime($p['start_date'] . ' -30 days');
                    $to   = strtotime(($p['end_date'] ?: date('Y-m-d')) . ' +30 days');
                    $t    = strtotime($l['date']);
                    $score += $t >= $from && $t <= $to ? 2 : -3;
                }
                if ($score > $bestScore) {
                    [$best, $bestScore, $why] = [$p, $score, $reason];
                }
            }
            if ($best !== null && $bestScore >= 6) {
                $out[(int) $l['id']] = ['project_id' => (int) $best['id'], 'why' => $why];
            }
        }

        return $out;
    }

    /** Projecten om uit te kiezen (open eerst) */
    public static function options(?int $customerId = null): array
    {
        $q = model(ProjectModel::class)->select('projects.id, projects.number, projects.title, projects.status, projects.customer_id, customers.name AS customer_name')
            ->join('customers', 'customers.id = projects.customer_id')->where('projects.status !=', 'vervallen');
        if ($customerId !== null) {
            $q->where('projects.customer_id', $customerId);
        }

        return $q->orderBy("CASE WHEN projects.status IN ('lopend','offerte','opgeleverd') THEN 0 ELSE 1 END", '', false)->orderBy('projects.number', 'DESC')->findAll();
    }
}
