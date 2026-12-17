<?php
/**
 * PDF forma OKR testa za stampu (mPDF), po obrascu skole: memorandum, naslov "Ime Prezime Online engleski ciljevi N",
 * tabela OBJECTIVE | KEY RESULTS | YES / NO. Zakljucen test ima upisano YES ili NO i komentar; forma testa koji
 * jos nije zakljucen i forma samih ciljeva su prazne ("YES / NO") za rucno zaokruzivanje.
 * Pozivalac prethodno proverava prava (okr::sme_test / sme_povezivanje).
 */
class okr_pdf
{
    const PLAVA = '#003366';

    /** [ime fajla, PDF] jednog testa; null ako test ne postoji ili je otkazan. */
    public static function test(okr $okr, int $id): ?array
    {
        $t = $okr->test($id);
        if (!$t || (int) $t['status'] === okr::OTKAZAN) {
            return null;
        }
        $odrzan = (int) $t['status'] === okr::ODRZAN;
        $ciljevi = $odrzan ? [] : $okr->ciljevi((int) $t['fk_ciljevi']);
        if ($odrzan) {
            foreach ($okr->stavke($id) as $s) {
                $ciljevi[$s['cilj_broj']]['tekst'] = $s['cilj'];
                $ciljevi[$s['cilj_broj']]['rezultati'][] = $s['kljucni_rezultat'];
                $ciljevi[$s['cilj_broj']]['ispunjeno'][] = (bool) $s['ispunjeno'];
            }
        }
        $podaci = ['Datum testa' => date('d.m.Y.', strtotime($t['datum'])), 'Grupa' => $t['grupa'], 'Profesor' => $t['profesor']];
        if ($odrzan) {
            $podaci['Ispunjeno'] = (int) $t['ispunjeno'] . ' od ' . (int) $t['ukupno'];
        }
        return self::napravi($t, (int) $t['ciljevi_broj'], $podaci, $ciljevi, (string) $t['komentar'] !== '' && $odrzan ? $t['komentar'] : null,
            $odrzan ? ' test ' . (int) $t['redni_broj'] : '');
    }

    /** [ime fajla, PDF] tekucih ciljeva polaznika u grupi; null ako nisu uneti. */
    public static function ciljevi(okr $okr, int $fk_povezivanje): ?array
    {
        $p = $okr->povezivanje($fk_povezivanje);
        $set = $okr->aktivan_set($fk_povezivanje);
        return $p && $set ? self::napravi($p, (int) $set['redni_broj'], ['Grupa' => $p['grupa']], $set['ciljevi'], null, '') : null;
    }

    private static function napravi(array $djak, int $broj, array $podaci, array $ciljevi, ?string $komentar, string $dodatak): array
    {
        $ime = self::tekst(trim($djak['firstname'] . ' ' . $djak['lastname']));
        $naslov = "$ime Online engleski ciljevi $broj";
        $mpdf = new \Mpdf\Mpdf([
            'format' => 'A4', 'default_font' => 'dejavusans', 'default_font_size' => 10,
            'margin_left' => 22, 'margin_right' => 22, 'margin_top' => 36, 'margin_bottom' => 42,
            'tempDir' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mpdf',
        ]);
        $mpdf->SetTitle($naslov);
        $mpdf->SetDefaultBodyCSS('background', "url('" . str_replace('\\', '/', dirname(__DIR__)) . "/images/okr_memorandum.jpg')");
        $mpdf->SetDefaultBodyCSS('background-image-resize', 6);
        $mpdf->WriteHTML(self::html($naslov, $podaci, $ciljevi, $komentar));
        $fajl = trim(preg_replace('/[^\p{L}\p{N} .-]+/u', '', "OKR $ime ciljevi $broj$dodatak")) . '.pdf';
        return [$fajl, $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN)];
    }

    private static function html(string $naslov, array $podaci, array $ciljevi, ?string $komentar): string
    {
        $e = function ($v) { return nl2br(htmlspecialchars(self::tekst($v), ENT_QUOTES, 'UTF-8')); };
        $info = [];
        foreach ($podaci as $k => $v) {
            $info[] = $k . ': <b>' . $e($v) . '</b>';
        }
        $redovi = '';
        foreach ($ciljevi as $c) {
            $n = count($c['rezultati']);
            foreach (array_values($c['rezultati']) as $i => $r) {
                $stanje = isset($c['ispunjeno']) ? '<b>' . ($c['ispunjeno'][$i] ? 'YES' : 'NO') . '</b>' : 'YES / NO';
                $redovi .= '<tr>' . ($i === 0 ? '<td class="cilj" rowspan="' . $n . '">' . $e($c['tekst']) . '</td>' : '')
                    . '<td>' . $e($r) . '</td><td class="da-ne">' . $stanje . '</td></tr>';
            }
        }
        $plava = self::PLAVA;
        return "<style>
    body { font-family: dejavusans; font-size: 10pt; color: #000; }
    .naslov { background-color: $plava; color: #fff; font-size: 16pt; padding: 6pt 8pt; }
    .info { margin: 8pt 0 12pt 0; font-size: 9pt; }
    table { border-collapse: collapse; }
    th { background-color: $plava; color: #fff; font-weight: normal; border: 0.8pt solid #000; padding: 4pt; }
    td { border: 0.8pt solid #000; padding: 5pt 6pt; vertical-align: top; }
    .da-ne { text-align: center; white-space: nowrap; }
</style>
<div class=\"naslov\">" . $e($naslov) . '</div>
<div class="info">' . implode(' &nbsp;&nbsp;|&nbsp;&nbsp; ', $info) . '</div>
<table width="100%" repeat_header="1"><thead><tr><th width="34%">OBJECTIVE</th><th width="50%">KEY RESULTS</th><th width="16%">YES / NO</th></tr></thead><tbody>'
            . $redovi . '</tbody></table>'
            . ($komentar !== null ? '<p style="margin-top: 14pt;"><b>Komentar</b><br>' . $e($komentar) . '</p>' : '');
    }

    /** Stari podaci su ponegde vec sacuvani kao HTML entiteti. */
    private static function tekst($v): string
    {
        return html_entity_decode((string) $v, ENT_QUOTES, 'UTF-8');
    }
}
