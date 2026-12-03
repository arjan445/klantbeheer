<?php

namespace App\Controllers;

use App\Libraries\PriceHistory;
use App\Models\ServiceModel;

/** Marge per jaar: per dienst over de jaren, en het prijsverloop per dienst */
class Margins extends BaseController
{
    public function index()
    {
        PriceHistory::sync('auto');
        $yearly   = PriceHistory::yearly();
        $services = model(ServiceModel::class)->orderBy('active', 'DESC')->orderBy('type')->orderBy('name')->findAll();
        $years    = [];
        foreach ($yearly as $per) {
            $years = array_merge($years, array_keys($per));
        }
        $years   = array_values(array_unique(array_merge($years, [(int) date('Y')])));
        sort($years);
        $years   = array_slice($years, -5);

        return $this->page('services/margins', [
            'services' => array_values(array_filter($services, static fn ($s) => $s['active'] || isset($yearly[(int) $s['id']]))),
            'yearly'   => $yearly,
            'years'    => $years,
            'now'      => $this->runRate(),
        ], 'Marge per jaar');
    }

    public function show($id)
    {
        $service = $this->findOr404(ServiceModel::class, $id);
        PriceHistory::sync('auto');
        $yearly  = PriceHistory::yearly((int) $service['id'])[(int) $service['id']] ?? [];
        ksort($yearly);

        return $this->page('services/margin', [
            'service' => $service,
            'yearly'  => $yearly,
            'history' => PriceHistory::forService((int) $service['id']),
            'now'     => $this->runRate()[(int) $service['id']] ?? null,
        ], 'Marge · ' . $service['name']);
    }

    /** Geschatte inkoop van oude factuurregels (vóór de prijsgeschiedenis) corrigeren */
    public function estimate($id)
    {
        $service = $this->findOr404(ServiceModel::class, $id);
        $year    = (int) $this->request->getPost('year');
        $price   = str_replace(',', '.', trim((string) $this->request->getPost('purchase')));
        if ($year < 2000 || ! is_numeric($price)) {
            return $this->back('Vul een geldige inkoopprijs in.', 'error', site_url('diensten/' . $service['id'] . '/marge'));
        }
        $n = PriceHistory::setEstimated((int) $service['id'], $year, (float) $price);

        return $this->back($n . ' factuurregels uit ' . $year . ' bijgewerkt met inkoop ' . euro((float) $price) . ' per eenheid.', 'message', site_url('diensten/' . $service['id'] . '/marge'));
    }

    /**
     * Huidige stand per dienst, omgerekend naar een jaar (actieve abonnementen,
     * prijzen van nu). Geen klanten voor eigen gebruik.
     *
     * @return array<int,array{revenue:float,purchase:float,subs:int}>
     */
    private function runRate(): array
    {
        $out = [];
        foreach (model(\App\Models\SubscriptionModel::class)->withDetails()->where('subscriptions.status', 'active')->where('customers.internal', 0)->findAll() as $s) {
            $f   = 12 / max(1, (int) $s['interval_months']);
            $sid = (int) $s['service_id'];
            $out[$sid] ??= ['revenue' => 0.0, 'purchase' => 0.0, 'subs' => 0];
            $out[$sid]['revenue'] += (float) $s['eff_price'] * (float) $s['quantity'] * $f;
            $out[$sid]['purchase'] += (float) $s['eff_purchase'] * (float) $s['quantity'] * $f;
            $out[$sid]['subs']++;
        }

        return $out;
    }
}
