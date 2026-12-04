<?php

namespace App\Controllers;

use App\Libraries\Invoices;
use App\Libraries\QuoteSender;
use App\Models\QuoteModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use Throwable;

/** Publieke pagina voor de klant: offerte bekijken en akkoord geven (zonder inloggen) */
class QuotePortal extends BaseController
{
    private function find(string $token): array
    {
        $q = QuoteSender::byToken($token);
        if (! $q) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $q;
    }

    public function show($token)
    {
        $q = $this->find((string) $token);
        if (! $q['viewed_at'] && ! (function_exists('auth') && auth()->loggedIn())) {
            model(QuoteModel::class)->update($q['id'], ['viewed_at' => date('Y-m-d H:i:s')]);
            QuoteSender::log((int) $q['id'], 'Bekeken door de klant');
        }

        return view('portal/quote', [
            'quote'   => $q,
            'lines'   => QuoteSender::lines((int) $q['id']),
            'totals'  => Quotes::totals(QuoteSender::lines((int) $q['id'])),
            'company' => Invoices::company(),
            'cust'    => QuoteSender::customer($q),
            'token'   => (string) $token,
        ]);
    }

    public function pdf($token)
    {
        $q = $this->find((string) $token);

        return $this->response->setContentType('application/pdf')
            ->setHeader('Content-Disposition', 'inline; filename="' . QuoteSender::fileName($q) . '"')
            ->setHeader('Cache-Control', 'private, no-store')->setBody(QuoteSender::pdf($q));
    }

    public function answer($token)
    {
        $this->find((string) $token);
        $accept = $this->request->getPost('answer') === 'akkoord';
        if ($accept && ! $this->request->getPost('agree')) {
            return redirect()->back()->withInput()->with('error', 'Vink aan dat je akkoord gaat met de offerte.');
        }
        try {
            QuoteSender::answer((string) $token, $accept, (string) $this->request->getPost('name'), (string) $this->request->getPost('note'), (string) $this->request->getIPAddress());
        } catch (Throwable $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->to(site_url('offerte-bekijken/' . $token))->with('message', $accept ? 'Bedankt! We hebben je akkoord ontvangen en nemen contact met je op voor de planning.' : 'Bedankt voor je reactie. We hebben doorgekregen dat je de offerte niet aanneemt.');
    }
}
