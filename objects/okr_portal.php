<?php
/**
 * OKR za polaznika i roditelja (samo citanje). Isti fajl je u onlineengleski-student i onlineengleski-roditelj;
 * okr.php i okr_pdf.php su kopije iz aplikacije skole. Pozivalac salje id polaznika iz sesije,
 * odnosno dete provereno u config/resolve_djak.php - upiti nikad ne izlaze van tog polaznika.
 * Sto je profesor stiklirao i upisao vidi se tek kad zakljuci test.
 */
class okr_portal
{
    private $db;
    private $okr;
    private $djak;

    public function __construct(PDO $db, int $fk_djak)
    {
        $this->db = $db;
        $this->okr = new okr($db);
        $this->djak = $fk_djak;
    }

    /**
     * Grupe polaznika koje imaju ciljeve, tekuce prve: povezivanje + 'setovi' (najnoviji prvi),
     * 'predstojeci' (zakazani, najskoriji prvi; i otkazani kojima termin nije prosao) i 'odrzani' (najnoviji prvi, sa 'stavke').
     */
    public function grupe(): array
    {
        $stmt = $this->db->prepare("SELECT DISTINCT p.id FROM povezivanje p JOIN ciljevi_kursa c ON c.fk_povezivanje = p.id WHERE p.fk_djak = ? ORDER BY p.id DESC");
        $stmt->execute([$this->djak]);
        $tekuce = $ranije = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $g = $this->okr->povezivanje((int) $id);
            $g['setovi'] = $this->okr->setovi((int) $id);
            $g['predstojeci'] = $g['odrzani'] = [];
            foreach ($this->okr->testovi((int) $id) as $t) {
                if ((int) $t['status'] === okr::ODRZAN) {
                    $t['stavke'] = $this->okr->stavke((int) $t['id']);
                    $g['odrzani'][] = $t;
                } elseif ((int) $t['status'] === okr::ZAKAZAN || $t['start'] >= date('Y-m-d H:i:s')) {
                    unset($t['komentar'], $t['ispunjeno'], $t['razlog_otkazivanja']);   // interno dok test nije zakljucen
                    array_unshift($g['predstojeci'], $t);
                }
            }
            if ($g['u_toku']) {
                $tekuce[] = $g;
            } else {
                $ranije[] = $g;
            }
        }
        return array_merge($tekuce, $ranije);
    }

    /** Zakazani testovi koji jos nisu prosli, najskoriji prvi (najava na pocetnoj). */
    public function najava(): array
    {
        return array_values(array_filter($this->okr->spisak(okr::ZAKAZAN, ['djak' => $this->djak]), function ($t) {
            return $t['kraj'] >= date('Y-m-d H:i:s');
        }));
    }

    /** [ime fajla, PDF] odrzanog testa ($test) ili tekucih ciljeva grupe ($povezivanje); null ako ne pripada ovom polazniku. */
    public function pdf(int $test, int $povezivanje): ?array
    {
        if ($test) {
            $t = $this->okr->test($test);
            return $t && (int) $t['fk_djak'] === $this->djak && (int) $t['status'] === okr::ODRZAN ? okr_pdf::test($this->okr, $test) : null;
        }
        $p = $this->okr->povezivanje($povezivanje);
        return $p && (int) $p['fk_djak'] === $this->djak ? okr_pdf::ciljevi($this->okr, $povezivanje) : null;
    }

    public static function e($v): string
    {
        return htmlspecialchars(html_entity_decode((string) $v, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
    }
}
