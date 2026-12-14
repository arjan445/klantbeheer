<?php

namespace App\Libraries;

use App\Models\DomainModel;
use App\Models\TodoModel;

/**
 * Maandelijkse WordPress-updates: per domein aangeven of het een WordPress-site is.
 * Elke maand komt er een taak "WordPress-updates" (en daarmee in de agenda-feed) met
 * de lijst sites. Zet je een site op "bijgewerkt", dan wordt de taak bijgewerkt; zijn ze
 * allemaal gedaan, dan is de taak klaar. Te laat? Dan schuift hij in de agenda mee naar vandaag.
 */
class WordpressUpdates
{
    public const MONTHS = [1 => 'januari', 'februari', 'maart', 'april', 'mei', 'juni', 'juli', 'augustus', 'september', 'oktober', 'november', 'december'];

    public static function ready(): bool
    {
        static $ok = null;

        return $ok ??= db_connect()->fieldExists('wordpress', 'domains');
    }

    public static function enabled(): bool
    {
        return Setting::get('wp.reminder', '1') === '1';
    }

    /** Dag van de maand (1–28) */
    public static function day(): int
    {
        return max(1, min(28, (int) Setting::get('wp.day', '1')));
    }

    /** Tijd (HH:MM) of leeg = hele dag */
    public static function time(): string
    {
        $t = (string) Setting::get('wp.time', '09:00');

        return preg_match('/^\d{2}:\d{2}$/', $t) ? $t : '';
    }

    public static function sites(): array
    {
        if (! self::ready()) {
            return [];
        }

        return model(DomainModel::class)->select('domains.*, customers.name AS customer_name')->join('customers', 'customers.id = domains.customer_id', 'left')
            ->where('domains.wordpress', 1)->orderBy('domains.name')->findAll();
    }

    public static function adminUrl(array $d): string
    {
        return trim((string) ($d['wp_admin_url'] ?? '')) !== '' ? (string) $d['wp_admin_url'] : 'https://' . $d['name'] . '/wp-admin/';
    }

    public static function doneThisMonth(array $d, ?string $today = null): bool
    {
        return ! empty($d['wp_updated_at']) && $d['wp_updated_at'] >= substr($today ?? date('Y-m-d'), 0, 7) . '-01';
    }

    public static function markUpdated(array $ids, ?string $date = null): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (! $ids) {
            return 0;
        }
        model(DomainModel::class)->whereIn('id', $ids)->where('wordpress', 1)->set(['wp_updated_at' => $date ?? date('Y-m-d')])->update();
        self::ensure();

        return count($ids);
    }

    /**
     * Taak van deze maand aanmaken of bijwerken (titel, lijst, klaar als alles gedaan is).
     * Wordt aangeroepen bij de agenda-feed, de takenlijst en de domeinen.
     */
    public static function ensure(?string $today = null): ?int
    {
        if (! self::ready() || ! self::enabled()) {
            return null;
        }
        $sites = self::sites();
        if ($sites === []) {
            return null;
        }
        $today ??= date('Y-m-d');
        $ym    = substr($today, 0, 7);
        $key   = 'wp.todo.' . $ym;
        $m     = model(TodoModel::class);
        $id    = (int) Setting::get($key, '0');
        $todo  = $id ? $m->find($id) : null;
        if ($id && ! $todo) {
            return null; // zelf verwijderd: deze maand niet opnieuw
        }
        $done  = array_filter($sites, static fn ($d) => self::doneThisMonth($d, $today));
        $n     = count($sites);
        $title = 'WordPress-updates ' . self::MONTHS[(int) substr($ym, 5, 2)] . ' (' . (count($done) ? count($done) . ' van ' . $n . ' gedaan' : $n . ' site' . ($n === 1 ? '' : 's')) . ')';
        $lines = [];
        foreach ($sites as $d) {
            $lines[] = (self::doneThisMonth($d, $today) ? '✓ ' : '☐ ') . $d['name'] . ($d['customer_name'] ? ' (' . $d['customer_name'] . ')' : '')
                . ($d['wp_updated_at'] ? ' · laatst ' . date('d-m-Y', strtotime($d['wp_updated_at'])) : '') . "\n   " . self::adminUrl($d);
        }
        $notes = implode("\n", $lines) . "\n\nAfvinken per site: " . site_url('domeinen?wp=1');
        $all   = count($done) === $n;

        if (! $todo) {
            if ($all) {
                return null;
            }
            // Taak van vorige maand nog open? Die is vervangen door deze.
            $prev = (int) Setting::get('wp.todo.' . date('Y-m', strtotime($ym . '-01 -1 month')), '0');
            if ($prev && ($p = $m->find($prev)) && ! $p['done']) {
                $m->update($prev, ['done' => 1, 'done_at' => date('Y-m-d H:i:s')]);
            }
            $due = $ym . '-' . str_pad((string) self::day(), 2, '0', STR_PAD_LEFT);
            $id  = (int) $m->insert(['title' => $title, 'notes' => $notes, 'due_date' => $due, 'due_time' => self::time() ?: null,
                'duration' => min(240, max(30, 10 * $n)), 'done' => 0, 'created_by' => null]);
            Setting::set($key, (string) $id);

            return $id;
        }
        if (! $todo['done']) {
            $set = [];
            if ($todo['title'] !== $title) {
                $set['title'] = $title;
            }
            if ($todo['notes'] !== $notes) {
                $set['notes'] = $notes;
            }
            if ($all) {
                $set['done']    = 1;
                $set['done_at'] = date('Y-m-d H:i:s');
            }
            if ($set) {
                $m->update($todo['id'], $set);
            }
        }

        return (int) $todo['id'];
    }
}
