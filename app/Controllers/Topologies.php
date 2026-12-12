<?php

namespace App\Controllers;

use App\Libraries\Network;
use App\Libraries\Topology;
use App\Models\NetworkDeviceModel;
use App\Models\NetworkSiteModel;
use App\Models\SiteModel;
use Throwable;

/**
 * Topologie van een netwerksite: tekenen, en verbindingen zelf corrigeren.
 */
class Topologies extends BaseController
{
    public function show($id)
    {
        $site = $this->findOr404(NetworkSiteModel::class, $id);
        // Onderdeel van een gecombineerde installatie: naar de hoofdsite
        if (($main = Topology::primary((int) $site['id'])) !== (int) $site['id']) {
            return redirect()->to(site_url('netwerk/topologie/' . $main));
        }
        $loc  = $site['site_id'] ? model(SiteModel::class)->select('sites.*, customers.name AS customer_name')
            ->join('customers', 'customers.id = sites.customer_id')->where('sites.id', $site['site_id'])->first() : null;

        // Andere topologieën om naar te springen
        $others = array_values(array_filter(model(NetworkSiteModel::class)->select('id, platform, name')->where('ignored', 0)
            ->notLike('external_id', 'host:', 'after')->orderBy('name')->findAll(), static fn ($o) => Topology::primary((int) $o['id']) === (int) $o['id']));
        $parts = model(NetworkSiteModel::class)->whereIn('id', Topology::group((int) $site['id']))->findAll();

        return $this->page('network/topology', [
            'site'    => $site,
            'loc'     => $loc,
            'nodes'   => Topology::nodes((int) $site['id']),
            'addable' => user_can('vault.manage') ? Topology::addable((int) $site['id']) : [],
            'vaultOptions' => user_can('vault.manage') ? Topology::vaultOptions((int) $site['id']) : [],
            'manualTypes'  => Topology::MANUAL_TYPES,
            'manualIcons'  => Topology::MANUAL_ICONS,
            'types'   => Topology::TYPES,
            'others'  => $others,
            'parts'   => $parts,
            'manage'  => user_can('vault.manage'),
            'lastAt'  => (int) Network::setting('topology.at.' . $site['id']) ?: null,
            'manual'  => $site['platform'] === 'manual',
            'realSite' => $site['platform'] === 'manual' && $site['site_id'] ? Topology::realSiteFor((int) $site['site_id']) : null,
            'matches' => user_can('vault.manage') ? array_values(array_filter(Topology::matches((int) $site['id']), static fn ($m) => ! $m['sure'])) : [],
        ], 'Topologie · ' . $site['name']);
    }

    /** Afdrukversie (Opslaan als PDF) */
    public function pdf($id)
    {
        $site = $this->findOr404(NetworkSiteModel::class, $id);
        if (($main = Topology::primary((int) $site['id'])) !== (int) $site['id']) {
            return redirect()->to(site_url('netwerk/topologie/' . $main . '/pdf'));
        }
        $loc  = $site['site_id'] ? model(SiteModel::class)->select('sites.*, customers.name AS customer_name')
            ->join('customers', 'customers.id = sites.customer_id')->where('sites.id', $site['site_id'])->first() : null;

        return view('network/topology_print', [
            'site'        => $site,
            'loc'         => $loc,
            'nodes'       => Topology::nodes((int) $site['id']),
            'types'       => Topology::TYPES,
            'manualIcons' => Topology::MANUAL_ICONS,
        ]);
    }

    /** Verbinding zelf instellen (vast) */
    public function save($id)
    {
        $site = $this->findOr404(NetworkSiteModel::class, $id);
        $post = $this->request->getPost(['child_id', 'parent_id', 'parent_port', 'local_port', 'link_type', 'note']);
        $child = (int) $post['child_id'];
        $parent = (int) $post['parent_id'] ?: null;
        if (! $this->inView($child, (int) $site['id']) || ($parent !== null && ! $this->inView($parent, (int) $site['id']))) {
            return $this->json(['error' => 'Apparaat hoort niet bij deze topologie.'], 422);
        }
        try {
            Topology::setParent($child, $parent, $post['parent_port'], $post['local_port'], (string) $post['link_type'], $post['note'], (int) $site['id']);
        } catch (Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        }

        return $this->json(['nodes' => Topology::nodes((int) $site['id'])]);
    }

    /** Terug naar automatisch */
    public function auto($id)
    {
        $site  = $this->findOr404(NetworkSiteModel::class, $id);
        $child = (int) $this->request->getPost('child_id');
        if (! $this->inView($child, (int) $site['id'])) {
            return $this->json(['error' => 'Apparaat hoort niet bij deze topologie.'], 422);
        }
        Topology::unlock($child);

        return $this->json(['nodes' => Topology::nodes((int) $site['id'])]);
    }

    /** Apparaat uit een andere site (bv. UISP-straalverbinding) toevoegen */
    public function add($id)
    {
        $site  = $this->findOr404(NetworkSiteModel::class, $id);
        $child = (int) $this->request->getPost('child_id');
        if (model(NetworkDeviceModel::class)->find($child) === null) {
            return $this->json(['error' => 'Apparaat niet gevonden.'], 422);
        }
        Topology::addToView($child, (int) $site['id']);

        return $this->json(['nodes' => Topology::nodes((int) $site['id']), 'added' => $child]);
    }

    /** Zelf een apparaat toevoegen (unmanaged switch, PoE-injector, modem, ...) */
    public function addManual($id)
    {
        $site = $this->findOr404(NetworkSiteModel::class, $id);
        $p    = $this->request->getPost(['name', 'type', 'model', 'ip']);
        try {
            $new = Topology::addManual((int) $site['id'], (string) $p['name'], (string) $p['type'], $p['model'], $p['ip']);
        } catch (Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        }

        return $this->json(['nodes' => Topology::nodes((int) $site['id']), 'added' => $new]);
    }

    /** Apparaat uit de kluis toevoegen (Hikvision, Ajax, ...) */
    public function addVault($id)
    {
        $site = $this->findOr404(NetworkSiteModel::class, $id);
        try {
            $new = Topology::addVault((int) $site['id'], (int) $this->request->getPost('device_id'));
        } catch (Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        }

        return $this->json(['nodes' => Topology::nodes((int) $site['id']), 'added' => $new, 'vault' => Topology::vaultOptions((int) $site['id'])]);
    }

    /** Zelf toegevoegd apparaat hernoemen */
    public function rename($id)
    {
        $site  = $this->findOr404(NetworkSiteModel::class, $id);
        $child = (int) $this->request->getPost('child_id');
        if (! $this->inView($child, (int) $site['id'])) {
            return $this->json(['error' => 'Apparaat hoort niet bij deze topologie.'], 422);
        }
        try {
            Topology::updateManual($child, $this->request->getPost('name'), $this->request->getPost('model'), $this->request->getPost('ip'));
        } catch (Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        }

        return $this->json(['nodes' => Topology::nodes((int) $site['id'])]);
    }

    /** Zelf toegevoegd of kluis-apparaat uit de topologie halen */
    public function remove($id)
    {
        $site  = $this->findOr404(NetworkSiteModel::class, $id);
        $child = (int) $this->request->getPost('child_id');
        if (! $this->inView($child, (int) $site['id'])) {
            return $this->json(['error' => 'Apparaat hoort niet bij deze topologie.'], 422);
        }
        try {
            Topology::remove($child);
        } catch (Throwable $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        }

        return $this->json(['nodes' => Topology::nodes((int) $site['id']), 'vault' => Topology::vaultOptions((int) $site['id'])]);
    }

    /** UniFi-verbindingen nu opnieuw ophalen */
    public function refresh($id)
    {
        $site = $this->findOr404(NetworkSiteModel::class, $id);
        @set_time_limit(120);
        $notes = [];
        foreach (model(NetworkSiteModel::class)->whereIn('id', Topology::group((int) $site['id']))->where('platform', 'unifi')->findAll() as $part) {
            array_push($notes, ...Topology::refreshUnifi((int) $part['id']));
        }

        return $this->json(['nodes' => Topology::nodes((int) $site['id']), 'notes' => $notes]);
    }

    /** Topologie beginnen voor een locatie zonder UniFi/UISP */
    public function createForLocation($locationId)
    {
        $loc = $this->findOr404(SiteModel::class, $locationId);
        if ($real = Topology::realSiteFor((int) $loc['id'])) {
            return redirect()->to(site_url('netwerk/topologie/' . Topology::primary((int) $real['id'])));
        }
        try {
            $id = Topology::createManual((int) $loc['id']);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('klanten/' . $loc['customer_id']));
        }

        return $this->back('Topologie gemaakt. De apparaten uit de kluis van deze locatie staan er al in: sleep ze naar het apparaat waar ze aan hangen, en voeg zelf modem, switches en dergelijke toe.', 'message', site_url('netwerk/topologie/' . $id));
    }

    /** Eigen topologie laten opgaan in de UniFi/UISP-site van dezelfde locatie */
    public function absorb($id)
    {
        $site = $this->findOr404(NetworkSiteModel::class, $id);
        $real = $site['platform'] === 'manual' && $site['site_id'] ? Topology::realSiteFor((int) $site['site_id']) : null;
        if (! $real) {
            return $this->back('Er is (nog) geen UniFi- of UISP-site op deze locatie.', 'error', site_url('netwerk/topologie/' . $id));
        }
        try {
            $r = Topology::absorbManual((int) $site['id'], (int) $real['id']);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('netwerk/topologie/' . $id));
        }

        return $this->back(self::absorbMessage($r), 'message', site_url('netwerk/topologie/' . Topology::primary((int) $real['id'])));
    }

    public static function absorbMessage(array $r): string
    {
        return 'Je getekende topologie is samengevoegd met de UniFi/UISP-site: ' . $r['moved'] . ($r['moved'] === 1 ? ' apparaat' : ' apparaten') . ' meegenomen'
            . ($r['replaced'] ? ', waarvan ' . $r['replaced'] . ' meteen vervangen door het echte apparaat' : '') . '. Controleer de voorstellen bovenaan de topologie.';
    }

    /** Getekend apparaat vervangen door het echte (of: niet hetzelfde) */
    public function replace($id)
    {
        $site = $this->findOr404(NetworkSiteModel::class, $id);
        $old  = (int) $this->request->getPost('old');
        $new  = (int) $this->request->getPost('new');
        $ok   = false;
        foreach (Topology::matches((int) $site['id']) as $m) {
            $ok = $ok || ($m['old'] === $old && $m['new'] === $new);
        }
        if (! $ok) {
            return $this->back('Dat voorstel bestaat niet (meer).', 'error', site_url('netwerk/topologie/' . $id));
        }
        try {
            if ($this->request->getPost('reject')) {
                Topology::rejectMatch($old, $new);

                return $this->back('Oké, die worden niet meer als hetzelfde voorgesteld.', 'message', site_url('netwerk/topologie/' . $id));
            }
            Topology::replaceNode($old, $new);
        } catch (Throwable $e) {
            return $this->back($e->getMessage(), 'error', site_url('netwerk/topologie/' . $id));
        }

        return $this->back('Vervangen: de verbindingen gaan nu via het echte apparaat.', 'message', site_url('netwerk/topologie/' . $id));
    }

    /** Eigen topologie helemaal weggooien (getekende apparaten weg, kluis-apparaten zelf blijven) */
    public function deleteManual($id)
    {
        $site = $this->findOr404(NetworkSiteModel::class, $id);
        if ($site['platform'] !== 'manual') {
            return $this->back('Alleen een eigen topologie kun je verwijderen.', 'error', site_url('netwerk/topologie/' . $id));
        }
        $db  = db_connect();
        $ids = array_column($db->table('network_devices')->select('id')->where('network_site_id', $site['id'])->whereIn('platform', ['manual', 'vault'])->get()->getResultArray(), 'id');
        if ($ids) {
            $db->table('network_links')->whereIn('network_device_id', $ids)->delete();
            $db->table('network_links')->whereIn('parent_id', $ids)->update(['parent_id' => null]);
            $db->table('network_devices')->whereIn('id', $ids)->delete();
        }
        $db->table('network_links')->where('view_site_id', $site['id'])->update(['view_site_id' => null]);
        model(NetworkSiteModel::class)->delete($site['id']);
        $loc = $site['site_id'] ? model(SiteModel::class)->find($site['site_id']) : null;

        return $this->back('Topologie verwijderd.', 'message', $loc ? site_url('klanten/' . $loc['customer_id']) : site_url('netwerk'));
    }

    private function inView(int $networkDeviceId, int $siteId): bool
    {
        return in_array($networkDeviceId, array_column(Topology::nodes($siteId), 'id'), true);
    }

    private function json(array $data, int $status = 200)
    {
        return $this->response->setStatusCode($status)->setHeader('Cache-Control', 'no-store')->setJSON($data + ['csrf' => csrf_hash()]);
    }
}
