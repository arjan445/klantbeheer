<?php

namespace App\Libraries;

/**
 * Factuur/creditnota als PDF (A4 staand) in de huisstijl, met SimplePdf (geen extra pakketten).
 *
 * Bevat wat wettelijk op een factuur moet: nummer, datum, gegevens en btw-nummer van
 * leverancier, gegevens van de klant (en zijn btw-nummer bij verlegging), omschrijving,
 * aantal, prijs, btw-tarief, btw per tarief en totalen, en "btw verlegd" waar nodig.
 */
class InvoicePdf
{
    private const NAVY  = '#0b1150';
    private const TEXT  = '#1d2433';
    private const MUTED = '#6c757d';
    private const LINE  = '#dfe3ea';
    private const M     = 50;     // marge
    private const BOTTOM = 770;   // tot hier mogen regels lopen

    /** Kolommen (rechterkant): aantal, prijs, btw, bedrag */
    private const C_QTY = 360;
    private const C_PRICE = 440;
    private const C_VAT = 485;
    private const C_TOTAL = 545;

    private SimplePdf $pdf;
    private array $inv;
    private array $co;
    private int $page = 1;

    public static function render(array $inv, array $items, array $cust, array $co): string
    {
        $self      = new self();
        $self->pdf = new SimplePdf('A4', false);
        $self->inv = $inv;
        $self->co  = $co;

        return $self->build($items, $cust);
    }

    private function build(array $items, array $cust): string
    {
        $p      = $this->pdf;
        $isCredit = $this->inv['kind'] === 'creditnota';
        $isQuote  = $this->inv['kind'] === 'offerte';
        $concept  = $this->inv['status'] === 'concept';
        $label    = $isQuote ? 'Offerte' : ($isCredit ? 'Creditnota' : 'Factuur');
        $logo   = SimplePdf::pngToJpeg(FCPATH . 'img/logo.png');
        $right  = 545;

        // Kop: logo links, eigen gegevens rechts
        if ($logo) {
            $p->jpeg($logo, self::M, 42, 150);
        } else {
            $p->text(self::M, 70, $this->co['name'] ?: 'Factuur', 18, self::NAVY, true);
        }
        $y = 48;
        foreach (array_filter([
            [$this->co['name'], true],
            [$this->co['address'], false],
            [trim($this->co['zipcode'] . '  ' . $this->co['city']), false],
            [$this->co['phone'], false],
            [$this->co['email'], false],
            [$this->co['website'], false],
        ], static fn ($r) => trim((string) $r[0]) !== '') as [$t, $b]) {
            $p->text($right, $y, $t, 9, $b ? self::TEXT : self::MUTED, $b, 'right');
            $y += 12;
        }

        // Adres klant
        $y = 150;
        $p->text(self::M, $y - 14, $label . ' voor', 8, self::MUTED);
        foreach (array_filter([
            [$cust['name'], true],
            [trim((string) $cust['contact']) !== '' && $cust['contact'] !== $cust['name'] ? 't.a.v. ' . $cust['contact'] : '', false],
            [$cust['address'], false],
            [trim(($cust['zipcode'] ?? '') . '  ' . ($cust['city'] ?? '')), false],
        ], static fn ($r) => trim((string) $r[0]) !== '') as [$t, $b]) {
            $p->text(self::M, $y, SimplePdf::fit($t, 260, 10.5, $b), 10.5, self::TEXT, $b);
            $y += 14;
        }

        // Titel en kenmerken rechts
        $p->text(330, 150, strtoupper($label), 20, self::NAVY, true);
        if ($concept) {
            $p->rect(330, 160, 70, 16, '#fff3cd', '#e0a020', 0.8, 3);
            $p->text(365, 171.5, 'CONCEPT', 8, '#8a5300', true, 'center');
        }
        $meta = [
            [$label . 'nummer', $this->inv['number'] ?: ($isQuote ? '(volgt bij versturen)' : '(volgt bij definitief)')],
            ['Datum', $this->inv['invoice_date'] ? datum($this->inv['invoice_date']) : datum(date('Y-m-d'))],
        ];
        if ($isQuote) {
            $meta[] = ['Geldig tot', $this->inv['due_date'] ? datum($this->inv['due_date']) : datum(date('Y-m-d', strtotime('+' . (int) $this->inv['term_days'] . ' days')))];
        } elseif (! $isCredit) {
            $meta[] = ['Vervaldatum', $this->inv['due_date'] ? datum($this->inv['due_date']) : datum(date('Y-m-d', strtotime('+' . (int) $this->inv['term_days'] . ' days')))];
        }
        $meta[] = ['Klantnummer', (string) $cust['id']];
        if (! empty($cust['vat'])) {
            $meta[] = ['Uw btw-nummer', $cust['vat']];
        }
        $my = $concept ? 194 : 178;
        foreach ($meta as [$k, $v]) {
            $p->text(330, $my, $k, 9, self::MUTED);
            $p->text($right, $my, $v, 9, self::TEXT, true, 'right');
            $my += 13;
        }

        $y = max($y, $my) + 22;
        if (trim((string) $this->inv['title']) !== '') {
            foreach (SimplePdf::wrap((string) $this->inv['title'], $right - self::M, 12, true) as $l) {
                $p->text(self::M, $y, $l, 12, self::TEXT, true);
                $y += 16;
            }
            $y += 2;
        }
        if (trim((string) $this->inv['intro']) !== '') {
            foreach (SimplePdf::wrap((string) $this->inv['intro'], $right - self::M, 9.5) as $l) {
                $p->text(self::M, $y, $l, 9.5, self::TEXT);
                $y += 13;
            }
            $y += 6;
        }

        // Regels
        $y = $this->tableHead($y + 4);
        $hasVerlegd = false;
        foreach ($items as $it) {
            $text  = $it['quantity'] === null;
            $lines = SimplePdf::wrap((string) $it['description'], ($text ? $right : self::C_QTY - 50) - self::M, 9.5, $text);
            if ($it['period_start'] && $it['source'] !== 'uren' && ! str_contains((string) $it['description'], datum($it['period_start']))) {
                $lines[] = "\x01" . 'Periode ' . datum($it['period_start']) . ($it['period_end'] && $it['period_end'] !== $it['period_start'] ? ' t/m ' . datum($it['period_end']) : '');
            }
            $h = count($lines) * 12.5 + 8;
            if ($y + $h > self::BOTTOM) {
                $y = $this->newPage();
            }
            $first = $y + 12;
            foreach ($lines as $i => $l) {
                $small = str_starts_with($l, "\x01");
                $p->text(self::M, $first + $i * 12.5, $small ? substr($l, 1) : $l, $small ? 8.5 : 9.5, $small ? self::MUTED : self::TEXT, $text && ! $small);
            }
            if (! $text) {
                $unit = $it['unit'] ? ' ' . $it['unit'] : '';
                $p->text(self::C_QTY, $first, aantal($it['quantity']) . $unit, 9.5, self::TEXT, false, 'right');
                $p->text(self::C_PRICE, $first, self::money((float) $it['price']), 9.5, self::TEXT, false, 'right');
                $p->text(self::C_VAT, $first, Invoices::VAT[$it['vat_code']][0] ?? $it['vat_code'], 9, self::MUTED, false, 'right');
                $p->text(self::C_TOTAL, $first, self::money((float) $it['total_excl']), 9.5, self::TEXT, false, 'right');
                $hasVerlegd = $hasVerlegd || $it['vat_code'] === 'verlegd';
            }
            $y += $h;
            $p->line([[self::M, $y - 2], [$right, $y - 2]], self::LINE, 0.5);
        }

        // Totalen
        $t    = Invoices::totals($items);
        $need = 30 + count($t['rates']) * 14 + 40 + 90;
        if ($y + $need > 800) {
            $y = $this->newPage();
        }
        $y += 16;
        $lx = 360;
        $row = function (string $k, string $v, bool $bold = false, float $size = 9.5) use (&$y, $lx, $right) {
            $this->pdf->text($lx, $y, $k, $size, $bold ? self::TEXT : self::MUTED, $bold);
            $this->pdf->text($right, $y, $v, $size, self::TEXT, $bold, 'right');
            $y += $size + 5;
        };
        $row('Subtotaal excl. btw', self::money($t['excl']));
        foreach ($t['rates'] as $code => $r) {
            if ($code === 'verlegd') {
                $row('Btw verlegd over ' . self::money($r['base']), self::money(0));
            } elseif ($code === 'vrij') {
                $row('Vrijgesteld van btw', self::money(0));
            } else {
                $row('Btw ' . Invoices::VAT[$code][0] . ' over ' . self::money($r['base']), self::money($r['vat']));
            }
        }
        $y += 3;
        $p->rect($lx - 8, $y - 6, $right - $lx + 16, 24, '#eef1f8', null, 0, 4);
        $y += 10;
        $row('Totaal', self::money($t['incl']), true, 11.5);
        $y += 14;

        // Betaalinstructie en btw-verlegd
        $notes = [];
        if ($hasVerlegd) {
            $notes[] = [true, 'Btw verlegd' . (! empty($cust['vat']) ? ' naar ' . $cust['vat'] : '') . ' (artikel 12 lid 3 Wet OB).'];
        }
        if ($isQuote) {
            $valid   = $this->inv['due_date'] ? datum($this->inv['due_date']) : datum(date('Y-m-d', strtotime('+' . (int) $this->inv['term_days'] . ' days')));
            $notes[] = [false, 'Deze offerte is geldig tot en met ' . $valid . '. Akkoord? ' . (! empty($this->inv['accept_url']) ? 'Geef het online door via ' . $this->inv['accept_url'] . ' of reageer op de mail.' : 'Laat het ons weten door op de mail te reageren.')];
        } elseif ($isCredit) {
            $notes[] = [false, 'Dit bedrag wordt verrekend' . ($this->inv['credit_of'] ? ' met de oorspronkelijke factuur' : '') . ' of aan u terugbetaald.'];
        } elseif ($t['incl'] > 0) {
            $due  = $this->inv['due_date'] ? datum($this->inv['due_date']) : datum(date('Y-m-d', strtotime('+' . (int) $this->inv['term_days'] . ' days')));
            $iban = $this->co['iban'] !== '' ? ' op ' . $this->co['iban'] . ($this->co['bic'] !== '' ? ' (BIC ' . $this->co['bic'] . ')' : '') . ($this->co['name'] !== '' ? ' t.n.v. ' . $this->co['name'] : '') : '';
            $notes[] = [false, 'Wij verzoeken u het totaalbedrag van ' . self::money($t['incl']) . ' vóór ' . $due . ' over te maken' . $iban . ', onder vermelding van ' . ($this->inv['number'] ? 'factuurnummer ' . $this->inv['number'] : 'het factuurnummer') . '.'];
        }
        if (trim(Invoices::setting('invoice.footer')) !== '') {
            $notes[] = [false, Invoices::setting('invoice.footer')];
        }
        foreach ($notes as [$bold, $n]) {
            foreach (SimplePdf::wrap($n, $right - self::M, 9, $bold) as $l) {
                if ($y > 790) {
                    $y = $this->newPage(false);
                }
                $p->text(self::M, $y, $l, 9, $bold ? self::TEXT : self::MUTED, $bold);
                $y += 12;
            }
            $y += 4;
        }

        $this->footer();

        return $p->output();
    }

    private function tableHead(float $y): float
    {
        $p = $this->pdf;
        $p->rect(self::M - 6, $y, 545 - self::M + 12, 20, self::NAVY, null, 0, 3);
        $ty = $y + 13.5;
        $p->text(self::M, $ty, 'Omschrijving', 8.5, '#ffffff', true);
        $p->text(self::C_QTY, $ty, 'Aantal', 8.5, '#ffffff', true, 'right');
        $p->text(self::C_PRICE, $ty, 'Prijs', 8.5, '#ffffff', true, 'right');
        $p->text(self::C_VAT, $ty, 'Btw', 8.5, '#ffffff', true, 'right');
        $p->text(self::C_TOTAL, $ty, 'Bedrag', 8.5, '#ffffff', true, 'right');

        return $y + 24;
    }

    private function newPage(bool $head = true): float
    {
        $this->footer();
        $this->pdf->addPage();
        $this->page++;
        $label = (['creditnota' => 'Creditnota ', 'offerte' => 'Offerte '][$this->inv['kind']] ?? 'Factuur ') . ($this->inv['number'] ?: '(concept)');
        $this->pdf->text(self::M, 50, $label, 10, self::NAVY, true);
        $this->pdf->text(545, 50, 'vervolg', 9, self::MUTED, false, 'right');

        return $head ? $this->tableHead(66) : 70;
    }

    private function footer(): void
    {
        $bits = array_filter([
            $this->co['name'],
            $this->co['kvk'] !== '' ? 'KvK ' . $this->co['kvk'] : '',
            $this->co['vat'] !== '' ? 'Btw ' . $this->co['vat'] : '',
            $this->co['iban'] !== '' ? 'IBAN ' . $this->co['iban'] : '',
        ]);
        $this->pdf->line([[self::M, 808], [545, 808]], self::LINE, 0.5);
        $this->pdf->text(self::M, 821, SimplePdf::fit(implode('  ·  ', $bits), 430, 8), 8, self::MUTED);
        $this->pdf->text(545, 821, 'Pagina ' . $this->page, 8, self::MUTED, false, 'right');
    }

    private static function money(float $v): string
    {
        return ($v < 0 ? '- ' : '') . '€ ' . number_format(abs($v), 2, ',', '.');
    }
}
