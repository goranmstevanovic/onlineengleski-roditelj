<?php
/**
 * OKR testovi (migracija 054): ciljevi kursa (Objective - Key Results) po polazniku u grupi i periodicni
 * usmeni testovi: profesor stiklira ispunjene kljucne rezultate (YES), ostali su NO, i moze da upise komentar.
 * Sve je vezano za povezivanje.id. Broj testova nije ogranicen (najcesce 3) i vise njih moze biti zakazano.
 *
 * Prava: Admin i Sekretar rade sa svima; profesor (Customer) samo sa polaznicima svojih grupa
 * (grupe.fk_profesor) i sa testom koji mu je dodeljen. Pozivalac prvo pita sme_povezivanje() / sme_test().
 *
 * Grupa sa vise polaznika: prvi uneti ciljevi se prepisuju ostalima (prenesi_na_grupu), a zatim se menjaju
 * pojedinacno; test se zakazuje svima u isto vreme, ali svaki polaznik ima svoj red u okr_testovi i svoj rezultat.
 *
 * Test nije cas: ne ide u kalendar, zaduzenja ni platu. Tekst ciljeva se prepisuje u test kad se otvori,
 * a dok test nije zakljucen uskladjuje se sa ciljevima; posle zakljucivanja se vise ne menja.
 * Neispravan unos baca okr_greska sa porukom za korisnika.
 */
class okr_greska extends RuntimeException
{
}

class okr
{
    const ZAKAZAN = 1;
    const ODRZAN = 2;
    const OTKAZAN = 3;

    const RAZMACI = [1, 2, 3, 4, 6, 12];   // meseci
    const MAX_TEKST = 2000;                // karaktera po cilju / kljucnom rezultatu / komentaru

    const SQL_TEST = "
        SELECT t.*, p.fk_djak, p.fk_grupa, dj.firstname, dj.lastname, g.alias AS grupa, c.redni_broj AS ciljevi_broj,
               CONCAT(u.firstname, ' ', u.lastname) AS profesor, uc.ime AS ucionica, uc.kaltura_link,
               (SELECT COUNT(*) FROM okr_testovi_stavke s WHERE s.fk_test = t.id) AS ukupno,
               (SELECT COUNT(*) FROM okr_testovi_stavke s WHERE s.fk_test = t.id AND s.ispunjeno = 1) AS ispunjeno,
               COALESCE(t.odrzan, t.start) AS datum
        FROM okr_testovi t
        JOIN povezivanje p ON p.id = t.fk_povezivanje
        JOIN djaci dj ON dj.id = p.fk_djak
        JOIN grupe g ON g.id = p.fk_grupa
        JOIN ciljevi_kursa c ON c.id = t.fk_ciljevi
        LEFT JOIN users u ON u.id = t.fk_profesor
        LEFT JOIN ucionice uc ON uc.id = t.fk_ucionica";

    private $conn;

    public function __construct($db)
    {
        $this->conn = $db;
    }

    // ------------------------------------------------------------------ prava

    private static function uprava(string $access_level): bool
    {
        return $access_level === 'Admin' || $access_level === 'Sekretar';
    }

    public function sme_povezivanje(int $fk_povezivanje, int $user, string $access_level): bool
    {
        if (!self::uprava($access_level) && $access_level !== 'Customer') {
            return false;
        }
        $p = $this->povezivanje($fk_povezivanje);
        return $p && (self::uprava($access_level) || (int) $p['fk_profesor'] === $user);
    }

    public function sme_test(int $id, int $user, string $access_level): bool
    {
        $t = $this->red("SELECT fk_povezivanje, fk_profesor FROM okr_testovi WHERE id = ?", [$id]);
        return $t && ($this->sme_povezivanje((int) $t['fk_povezivanje'], $user, $access_level)
            || ($access_level === 'Customer' && (int) $t['fk_profesor'] === $user));
    }

    // ------------------------------------------------------------------ polaznik u grupi

    /** Polaznik u grupi; 'u_toku' = aktivan polaznik, clanstvo i grupa (samo tada se menja i zakazuje). */
    public function povezivanje(int $id): ?array
    {
        return $this->red("
            SELECT p.id, p.fk_djak, p.fk_grupa, p.okr_razmak_meseci, g.alias AS grupa, g.fk_profesor,
                   dj.firstname, dj.lastname, (p.status = 1 AND g.status = 1 AND dj.status = 1) AS u_toku
            FROM povezivanje p
            JOIN grupe g ON g.id = p.fk_grupa
            JOIN djaci dj ON dj.id = p.fk_djak
            WHERE p.id = ?
        ", [$id]);
    }

    /** Ostali aktivni polaznici iste grupe: id, ime, broj (najveci redni broj ciljeva, 0 = nema), fk_ciljevi (tekuci set). */
    public function ostali_u_grupi(int $fk_povezivanje): array
    {
        return $this->redovi("
            SELECT p.id, dj.firstname, dj.lastname, c.id AS fk_ciljevi,
                   (SELECT COALESCE(MAX(s.redni_broj), 0) FROM ciljevi_kursa s WHERE s.fk_povezivanje = p.id) AS broj
            FROM povezivanje ovaj
            JOIN povezivanje p ON p.fk_grupa = ovaj.fk_grupa AND p.id <> ovaj.id AND p.status = 1
            JOIN grupe g ON g.id = p.fk_grupa AND g.status = 1
            JOIN djaci dj ON dj.id = p.fk_djak AND dj.status = 1
            LEFT JOIN ciljevi_kursa c ON c.fk_povezivanje = p.id AND c.aktivan = 1
            WHERE ovaj.id = ?
            ORDER BY dj.firstname, dj.lastname, p.id
        ", [$fk_povezivanje]);
    }

    public function postavi_razmak(int $fk_povezivanje, ?int $meseci): void
    {
        $this->u_toku($fk_povezivanje);
        if ($meseci !== null && !in_array($meseci, self::RAZMACI, true)) {
            throw new okr_greska('Izaberite razmak između testova sa liste.');
        }
        $this->izvrsi("UPDATE povezivanje SET okr_razmak_meseci = ? WHERE id = ?", [$meseci, $fk_povezivanje]);
    }

    // ------------------------------------------------------------------ ciljevi kursa

    /** Svi setovi ciljeva polaznika u grupi, najnoviji prvi, sa stavkama. */
    public function setovi(int $fk_povezivanje): array
    {
        return $this->sa_ciljevima($this->redovi(
            "SELECT * FROM ciljevi_kursa WHERE fk_povezivanje = ? ORDER BY redni_broj DESC", [$fk_povezivanje]));
    }

    public function aktivan_set(int $fk_povezivanje): ?array
    {
        $s = $this->red("SELECT * FROM ciljevi_kursa WHERE fk_povezivanje = ? AND aktivan = 1", [$fk_povezivanje]);
        return $s ? $this->sa_ciljevima([$s])[0] : null;
    }

    /** [['tekst' => cilj, 'rezultati' => [tekst, ...]], ...] po redosledu. */
    public function ciljevi(int $fk_ciljevi): array
    {
        $out = [];
        foreach ($this->redovi("SELECT id, fk_cilj, tekst FROM ciljevi_kursa_stavke WHERE fk_ciljevi = ? ORDER BY redosled, id", [$fk_ciljevi]) as $r) {
            if ($r['fk_cilj'] === null) {
                $out[(int) $r['id']] = ['tekst' => $r['tekst'], 'rezultati' => []];
            } else {
                $out[(int) $r['fk_cilj']]['rezultati'][] = $r['tekst'];
            }
        }
        return array_values($out);
    }

    /** Menja tekuci set ciljeva; ako ga nema, otvara prvi. Vraca id seta. */
    public function snimi_ciljeve(int $fk_povezivanje, array $ciljevi, int $user): int
    {
        $ciljevi = self::proveri_ciljeve($ciljevi);
        return $this->transakcija(function () use ($fk_povezivanje, $ciljevi, $user) {
            $this->u_toku($fk_povezivanje, true);
            $set = $this->red("SELECT id FROM ciljevi_kursa WHERE fk_povezivanje = ? AND aktivan = 1", [$fk_povezivanje]);
            if (!$set) {
                return $this->otvori_set($fk_povezivanje, $ciljevi, $user, null);
            }
            $id = (int) $set['id'];
            $this->izvrsi("DELETE FROM ciljevi_kursa_stavke WHERE fk_ciljevi = ?", [$id]);
            $this->upisi_stavke($id, $ciljevi);
            $this->izvrsi("UPDATE ciljevi_kursa SET izmenio = ?, updated = ? WHERE id = ?", [$user, self::sada(), $id]);
            return $id;
        });
    }

    /**
     * Novi set (ciljevi 2, 3...); prethodni ostaje sacuvan. Zakazani a neodrzani testovi prelaze na novi set.
     * $fk_preuzeto_iz: set istog polaznika iz druge grupe (promena grupe).
     */
    public function novi_set(int $fk_povezivanje, array $ciljevi, int $user, ?int $fk_preuzeto_iz = null): int
    {
        $ciljevi = self::proveri_ciljeve($ciljevi);
        return $this->transakcija(function () use ($fk_povezivanje, $ciljevi, $user, $fk_preuzeto_iz) {
            $p = $this->u_toku($fk_povezivanje, true);
            if ($fk_preuzeto_iz !== null && !in_array($fk_preuzeto_iz, array_map('intval', array_column($this->za_preuzimanje($p), 'id')), true)) {
                throw new okr_greska('Ciljevi za preuzimanje ne pripadaju ovom polazniku.');
            }
            return $this->otvori_set($fk_povezivanje, $ciljevi, $user, $fk_preuzeto_iz);
        });
    }

    /**
     * Tekuce ciljeve i razmak prepisuje ostalim polaznicima grupe koji jos nemaju ciljeve sa tim rednim brojem;
     * ko ih vec ima, ne dira se. Kopije su samostalne i menjaju se pojedinacno. Vraca polaznike kojima je upisano.
     */
    public function prenesi_na_grupu(int $fk_povezivanje, int $user): array
    {
        return $this->transakcija(function () use ($fk_povezivanje, $user) {
            $p = $this->u_toku($fk_povezivanje, true);
            $set = $this->aktivan_set($fk_povezivanje);
            $kome = $set ? self::bez_ciljeva($this->ostali_u_grupi($fk_povezivanje), (int) $set['redni_broj']) : [];
            foreach ($kome as $o) {
                $this->otvori_set((int) $o['id'], $set['ciljevi'], $user, null);
                $this->izvrsi("UPDATE povezivanje SET okr_razmak_meseci = ? WHERE id = ?", [$p['okr_razmak_meseci'], (int) $o['id']]);
            }
            return $kome;
        });
    }

    /** Iz ostali_u_grupi() izdvaja one koji jos nemaju ciljeve sa rednim brojem $broj. */
    public static function bez_ciljeva(array $ostali, int $broj): array
    {
        return array_values(array_filter($ostali, function ($o) use ($broj) { return (int) $o['broj'] < $broj; }));
    }

    /** Tekuci setovi istog polaznika iz drugih grupa (i ranijih clanstava), za preuzimanje. $p = red iz povezivanje(). */
    public function za_preuzimanje(array $p): array
    {
        return $this->sa_ciljevima($this->redovi("
            SELECT c.id, c.redni_broj, c.created, g.alias AS grupa
            FROM ciljevi_kursa c
            JOIN povezivanje p ON p.id = c.fk_povezivanje
            JOIN grupe g ON g.id = p.fk_grupa
            WHERE p.fk_djak = ? AND p.id <> ? AND c.aktivan = 1
            ORDER BY c.id DESC
        ", [(int) $p['fk_djak'], (int) $p['id']]));
    }

    private function sa_ciljevima(array $setovi): array
    {
        foreach ($setovi as $i => $s) {
            $setovi[$i]['ciljevi'] = $this->ciljevi((int) $s['id']);
        }
        return $setovi;
    }

    private function otvori_set(int $fk_povezivanje, array $ciljevi, int $user, ?int $fk_preuzeto_iz): int
    {
        $broj = 1 + (int) $this->red("SELECT COALESCE(MAX(redni_broj), 0) AS n FROM ciljevi_kursa WHERE fk_povezivanje = ?", [$fk_povezivanje])['n'];
        $this->izvrsi("UPDATE ciljevi_kursa SET aktivan = 0 WHERE fk_povezivanje = ?", [$fk_povezivanje]);
        $this->izvrsi("INSERT INTO ciljevi_kursa (fk_povezivanje, redni_broj, fk_preuzeto_iz, upisao, created) VALUES (?, ?, ?, ?, ?)",
            [$fk_povezivanje, $broj, $fk_preuzeto_iz, $user, self::sada()]);
        $id = (int) $this->conn->lastInsertId();
        $this->upisi_stavke($id, $ciljevi);
        $this->izvrsi("UPDATE okr_testovi SET fk_ciljevi = ? WHERE fk_povezivanje = ? AND status = ?", [$id, $fk_povezivanje, self::ZAKAZAN]);
        return $id;
    }

    private function upisi_stavke(int $fk_ciljevi, array $ciljevi): void
    {
        $sql = "INSERT INTO ciljevi_kursa_stavke (fk_ciljevi, fk_cilj, redosled, tekst) VALUES (?, ?, ?, ?)";
        $red = 0;
        foreach ($ciljevi as $c) {
            $this->izvrsi($sql, [$fk_ciljevi, null, ++$red, $c['tekst']]);
            $fk_cilj = (int) $this->conn->lastInsertId();
            foreach ($c['rezultati'] as $r) {
                $this->izvrsi($sql, [$fk_ciljevi, $fk_cilj, ++$red, $r]);
            }
        }
    }

    /** Skida prazne redove; svaki cilj mora imati tekst i bar jedan kljucni rezultat. */
    private static function proveri_ciljeve(array $ciljevi): array
    {
        $out = [];
        foreach ($ciljevi as $c) {
            $tekst = self::tekst($c['tekst'] ?? '');
            $rezultati = [];
            foreach ((array) ($c['rezultati'] ?? []) as $r) {
                $r = self::tekst($r);
                if ($r !== '') {
                    $rezultati[] = $r;
                }
            }
            if ($tekst === '' && !$rezultati) {
                continue;
            }
            if ($tekst === '') {
                throw new okr_greska('Upišite cilj (Objective) za unete ključne rezultate.');
            }
            if (!$rezultati) {
                throw new okr_greska('Svaki cilj mora imati bar jedan ključni rezultat (Key Result).');
            }
            $out[] = ['tekst' => $tekst, 'rezultati' => $rezultati];
        }
        if (!$out) {
            throw new okr_greska('Upišite bar jedan cilj.');
        }
        return $out;
    }

    // ------------------------------------------------------------------ zakazivanje

    /** Test sa podacima o polazniku, grupi, profesoru i ucionici. */
    public function test(int $id): ?array
    {
        return $this->red(self::SQL_TEST . " WHERE t.id = ?", [$id]);
    }

    /** Svi testovi polaznika u grupi, najnoviji prvi ('datum' = kad je odrzan, a za neodrzan zakazano vreme). */
    public function testovi(int $fk_povezivanje): array
    {
        return $this->redovi(self::SQL_TEST . " WHERE t.fk_povezivanje = ? ORDER BY datum DESC, t.id DESC", [$fk_povezivanje]);
    }

    /** $start 'Y-m-d H:i'. Vise testova moze biti zakazano unapred, ali ne u isto vreme. Vraca id testa. */
    public function zakazi(int $fk_povezivanje, string $start, int $trajanje, int $fk_profesor, ?int $fk_ucionica, int $user): int
    {
        [$start, $kraj] = $this->proveri_termin($start, $trajanje, $fk_profesor, $fk_ucionica);
        return $this->transakcija(function () use ($fk_povezivanje, $start, $kraj, $fk_profesor, $fk_ucionica, $user) {
            $this->u_toku($fk_povezivanje, true);
            $set = $this->red("SELECT id FROM ciljevi_kursa WHERE fk_povezivanje = ? AND aktivan = 1", [$fk_povezivanje]);
            if (!$set) {
                throw new okr_greska('Prvo unesite ciljeve kursa, pa zakažite test.');
            }
            if ($this->red("SELECT id FROM okr_testovi WHERE fk_povezivanje = ? AND status = ? AND start = ?", [$fk_povezivanje, self::ZAKAZAN, $start])) {
                throw new okr_greska('Polaznik već ima zakazan OKR test u to vreme.');
            }
            $this->izvrsi("INSERT INTO okr_testovi (fk_povezivanje, fk_ciljevi, start, kraj, fk_profesor, fk_ucionica, status, zakazao, created)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$fk_povezivanje, (int) $set['id'], $start, $kraj, $fk_profesor, $fk_ucionica, self::ZAKAZAN, $user, self::sada()]);
            return (int) $this->conn->lastInsertId();
        });
    }

    /**
     * Isti termin i za ostale polaznike grupe koji imaju ciljeve (ko tada vec ima zakazan test, preskace se).
     * $id = vec zakazan test jednog polaznika. Vraca polaznike koji su ostali bez testa jer nemaju ciljeve.
     */
    public function zakazi_i_ostalima(int $id, int $user): array
    {
        return $this->transakcija(function () use ($id, $user) {
            $this->zakazan($id);
            $t = $this->red("SELECT * FROM okr_testovi WHERE id = ?", [$id]);
            $bez = [];
            foreach ($this->ostali_u_grupi((int) $t['fk_povezivanje']) as $o) {
                if (!$o['fk_ciljevi']) {
                    $bez[] = $o;
                } elseif (!$this->red("SELECT id FROM okr_testovi WHERE fk_povezivanje = ? AND status = ? AND start = ?", [(int) $o['id'], self::ZAKAZAN, $t['start']])) {
                    $this->izvrsi("INSERT INTO okr_testovi (fk_povezivanje, fk_ciljevi, start, kraj, fk_profesor, fk_ucionica, status, zakazao, created)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                        [(int) $o['id'], (int) $o['fk_ciljevi'], $t['start'], $t['kraj'], $t['fk_profesor'], $t['fk_ucionica'], self::ZAKAZAN, $user, self::sada()]);
                }
            }
            return $bez;
        });
    }

    /** Zajednicki test grupe: svi neotkazani testovi iste grupe u istom terminu kod istog profesora, ukljucujuci i ovaj. */
    public function zajednicki(int $id): array
    {
        return $this->redovi(self::SQL_TEST . "
            JOIN okr_testovi ovaj ON ovaj.id = ? AND ovaj.start = t.start AND ovaj.fk_profesor = t.fk_profesor
            JOIN povezivanje po ON po.id = ovaj.fk_povezivanje AND po.fk_grupa = p.fk_grupa
            WHERE t.status <> ? ORDER BY dj.firstname, dj.lastname, t.id", [$id, self::OTKAZAN]);
    }

    /** Id testa, ili id-jevi svih jos zakazanih testova iz zajednickog. */
    private function za_izmenu(int $id, bool $grupi): array
    {
        $this->zakazan($id);
        $ids = [$id];
        foreach ($grupi ? $this->zajednicki($id) : [] as $t) {
            if ((int) $t['id'] !== $id && (int) $t['status'] === self::ZAKAZAN) {
                $ids[] = (int) $t['id'];
            }
        }
        return $ids;
    }

    /** $grupi: menja se termin i ostalim polaznicima iz zajednickog testa (isto i za otkazi). */
    public function pomeri(int $id, string $start, int $trajanje, int $fk_profesor, ?int $fk_ucionica, int $user, bool $grupi = false): void
    {
        [$start, $kraj] = $this->proveri_termin($start, $trajanje, $fk_profesor, $fk_ucionica);
        $this->transakcija(function () use ($id, $start, $kraj, $fk_profesor, $fk_ucionica, $user, $grupi) {
            foreach ($this->za_izmenu($id, $grupi) as $t) {
                $this->izvrsi("UPDATE okr_testovi SET start = ?, kraj = ?, fk_profesor = ?, fk_ucionica = ?, izmenio = ?, updated = ? WHERE id = ?",
                    [$start, $kraj, $fk_profesor, $fk_ucionica, $user, self::sada(), $t]);
            }
        });
    }

    public function otkazi(int $id, string $razlog, int $user, bool $grupi = false): void
    {
        $razlog = self::tekst($razlog);
        if ($razlog === '') {
            throw new okr_greska('Upišite razlog otkazivanja.');
        }
        if (mb_strlen($razlog) > 500) {
            throw new okr_greska('Razlog otkazivanja može imati najviše 500 karaktera.');
        }
        $this->transakcija(function () use ($id, $razlog, $user, $grupi) {
            foreach ($this->za_izmenu($id, $grupi) as $t) {
                $this->izvrsi("UPDATE okr_testovi SET status = ?, razlog_otkazivanja = ?, izmenio = ?, updated = ? WHERE id = ?",
                    [self::OTKAZAN, $razlog, $user, self::sada(), $t]);
            }
        });
    }

    /** Casovi i drugi OKR testovi profesora koji se preklapaju sa terminom (upozorenje, ne zabrana): opis, start, kraj.
     *  $osim_testa izuzima taj test i testove iste grupe u istom terminu (zajednicki test). */
    public function zauzece(int $fk_profesor, string $start, string $kraj, ?int $osim_testa = null): array
    {
        // dva upita umesto UNION: grupe i djaci imaju razlicite kolacije
        $casovi = $this->redovi("
            SELECT CONCAT('čas – ', g.alias) AS opis, k.start, k.`end` AS kraj
            FROM kalendar k JOIN grupe g ON g.id = k.fk_grupa
            WHERE k.start < ? AND k.`end` > ? AND k.status IN (1, 2) AND COALESCE(k.fk_profesor, g.fk_profesor) = ?
        ", [$kraj, $start, $fk_profesor]);
        $testovi = $this->redovi("
            SELECT CONCAT('OKR test – ', dj.firstname, ' ', COALESCE(dj.lastname, '')) AS opis, t.start, t.kraj
            FROM okr_testovi t JOIN povezivanje p ON p.id = t.fk_povezivanje JOIN djaci dj ON dj.id = p.fk_djak
            WHERE t.start < ? AND t.kraj > ? AND t.status = ? AND t.fk_profesor = ?
              AND NOT EXISTS (SELECT 1 FROM okr_testovi o JOIN povezivanje po ON po.id = o.fk_povezivanje
                              WHERE o.id = ? AND po.fk_grupa = p.fk_grupa AND o.start = t.start)
        ", [$kraj, $start, self::ZAKAZAN, $fk_profesor, (int) $osim_testa]);
        $sve = array_merge($casovi, $testovi);
        usort($sve, function ($a, $b) { return strcmp($a['start'], $b['start']); });
        return $sve;
    }

    /** Predlog datuma narednog testa: poslednji odrzan ili zakazan + razmak, ali ne u proslosti; null kad nema razmaka ili testa. */
    public function predlog_datuma(int $fk_povezivanje): ?string
    {
        $r = $this->red("
            SELECT DATE(DATE_ADD(MAX(COALESCE(t.odrzan, t.start)), INTERVAL p.okr_razmak_meseci MONTH)) AS datum
            FROM okr_testovi t JOIN povezivanje p ON p.id = t.fk_povezivanje
            WHERE t.fk_povezivanje = ? AND t.status IN (?, ?)
            GROUP BY p.id, p.okr_razmak_meseci
        ", [$fk_povezivanje, self::ZAKAZAN, self::ODRZAN]);
        return $r && $r['datum'] ? max($r['datum'], date('Y-m-d')) : null;
    }

    private function proveri_termin(string $start, int $trajanje, int $fk_profesor, ?int $fk_ucionica): array
    {
        $start = str_replace('T', ' ', trim($start));
        $d = DateTime::createFromFormat('!Y-m-d H:i', $start);
        if (!$d || $d->format('Y-m-d H:i') !== $start) {
            throw new okr_greska('Unesite ispravan datum i vreme testa.');
        }
        if ($trajanje < 5 || $trajanje > 240) {
            throw new okr_greska('Trajanje testa je od 5 do 240 minuta.');
        }
        if (!$this->red("SELECT id FROM users WHERE id = ? AND status = 1", [$fk_profesor])) {
            throw new okr_greska('Izaberite profesora koji drži test.');
        }
        if ($fk_ucionica !== null && !$this->red("SELECT id FROM ucionice WHERE id = ? AND active = 1", [$fk_ucionica])) {
            throw new okr_greska('Izabrana učionica ne postoji.');
        }
        $kraj = (clone $d)->modify("+$trajanje minutes");
        return [$d->format('Y-m-d H:i:s'), $kraj->format('Y-m-d H:i:s')];
    }

    private function zakazan(int $id): void
    {
        $t = $this->red("SELECT status FROM okr_testovi WHERE id = ? FOR UPDATE", [$id]);
        if (!$t || (int) $t['status'] !== self::ZAKAZAN) {
            throw new okr_greska('Test više nije zakazan – osvežite stranicu.');
        }
    }

    // ------------------------------------------------------------------ odrzavanje testa

    /** Stavke testa po redosledu: id, cilj_broj, cilj, kljucni_rezultat, ispunjeno. */
    public function stavke(int $id): array
    {
        return $this->redovi("SELECT * FROM okr_testovi_stavke WHERE fk_test = ? ORDER BY redosled, id", [$id]);
    }

    /**
     * Priprema testa za rad: ciljevi se prepisuju u test. Ako su ciljevi u medjuvremenu menjani, nezakljucen test
     * se uskladjuje, a stiklirano ostaje tamo gde su cilj i kljucni rezultat isti. Zakljucen test se ne dira.
     */
    public function otvori(int $id): array
    {
        $this->transakcija(function () use ($id) {
            $t = $this->red("SELECT * FROM okr_testovi WHERE id = ? FOR UPDATE", [$id]);
            if (!$t) {
                throw new okr_greska('Test ne postoji.');
            }
            if ((int) $t['status'] !== self::ZAKAZAN) {
                return;
            }
            $staro = $this->stavke($id);
            $novo = $this->stavke_iz_ciljeva((int) $t['fk_ciljevi']);
            if (self::samo_tekst($staro) === $novo) {
                return;
            }
            $ispunjeno = [];
            foreach ($staro as $s) {
                $ispunjeno[$s['cilj'] . "\0" . $s['kljucni_rezultat']] = (int) $s['ispunjeno'];
            }
            $this->izvrsi("DELETE FROM okr_testovi_stavke WHERE fk_test = ?", [$id]);
            foreach ($novo as $i => [$broj, $cilj, $rezultat]) {
                $this->izvrsi("INSERT INTO okr_testovi_stavke (fk_test, cilj_broj, redosled, cilj, kljucni_rezultat, ispunjeno) VALUES (?, ?, ?, ?, ?, ?)",
                    [$id, $broj, $i + 1, $cilj, $rezultat, $ispunjeno[$cilj . "\0" . $rezultat] ?? 0]);
            }
        });
        return $this->stavke($id);
    }

    /**
     * Cuva stiklirane stavke ($ispunjeni = id-jevi iz stavke(); ostale nisu ispunjene) i komentar.
     * $zakljuci: test postaje odrzan, bez obzira da li je pre ili posle zakazanog vremena.
     * Na vec odrzanom testu je to ispravka; belezi se ko je i kada menjao.
     */
    public function snimi_test(int $id, array $ispunjeni, string $komentar, bool $zakljuci, int $user): void
    {
        $komentar = self::tekst($komentar);
        $ispunjeni = array_map('intval', $ispunjeni);
        $this->transakcija(function () use ($id, $ispunjeni, $komentar, $zakljuci, $user) {
            $t = $this->red("SELECT * FROM okr_testovi WHERE id = ? FOR UPDATE", [$id]);
            if (!$t || (int) $t['status'] === self::OTKAZAN) {
                throw new okr_greska('Test ne postoji ili je otkazan.');
            }
            $odrzan = (int) $t['status'] === self::ODRZAN;
            $stavke = $this->stavke($id);
            $ids = array_map('intval', array_column($stavke, 'id'));
            if (!$ids || array_diff($ispunjeni, $ids)
                || (!$odrzan && self::samo_tekst($stavke) !== $this->stavke_iz_ciljeva((int) $t['fk_ciljevi']))) {
                throw new okr_greska('Ciljevi su u međuvremenu promenjeni – osvežite stranicu.');
            }
            foreach ($ids as $s) {
                $this->izvrsi("UPDATE okr_testovi_stavke SET ispunjeno = ? WHERE id = ?", [in_array($s, $ispunjeni, true) ? 1 : 0, $s]);
            }
            $this->izvrsi("UPDATE okr_testovi SET komentar = ?, izmenio = ?, updated = ? WHERE id = ?",
                [$komentar === '' ? null : $komentar, $user, self::sada(), $id]);
            if ($zakljuci && !$odrzan) {
                $broj = 1 + (int) $this->red("SELECT COALESCE(MAX(redni_broj), 0) AS n FROM okr_testovi WHERE fk_ciljevi = ?", [(int) $t['fk_ciljevi']])['n'];
                $this->izvrsi("UPDATE okr_testovi SET status = ?, redni_broj = ?, zakljucio = ?, zakljucen = ?, odrzan = ? WHERE id = ?",
                    [self::ODRZAN, $broj, $user, self::sada(), min($t['start'], self::sada()), $id]);
            }
        });
    }

    /** [[broj cilja, cilj, kljucni rezultat], ...] iz seta ciljeva. */
    private function stavke_iz_ciljeva(int $fk_ciljevi): array
    {
        $out = [];
        foreach ($this->ciljevi($fk_ciljevi) as $i => $c) {
            foreach ($c['rezultati'] as $r) {
                $out[] = [$i + 1, $c['tekst'], $r];
            }
        }
        return $out;
    }

    private static function samo_tekst(array $stavke): array
    {
        return array_map(function ($s) {
            return [(int) $s['cilj_broj'], $s['cilj'], $s['kljucni_rezultat']];
        }, $stavke);
    }

    // ------------------------------------------------------------------ pregledi

    /**
     * Zakazani (najskoriji prvi) ili odrzani / otkazani (najnoviji prvi).
     * $f: 'od', 'do' (Y-m-d), 'grupa', 'djak', 'profesor' (grupe ili testa) - za profesora pozivalac uvek salje njegov id.
     */
    public function spisak(int $status, array $f = []): array
    {
        $uslovi = ['t.status = ?'];
        $par = [$status];
        foreach (['od' => 'COALESCE(t.odrzan, t.start) >= ?', 'do' => 'COALESCE(t.odrzan, t.start) < DATE_ADD(?, INTERVAL 1 DAY)', 'grupa' => 'p.fk_grupa = ?', 'djak' => 'p.fk_djak = ?'] as $k => $sql) {
            if (!empty($f[$k])) {
                $uslovi[] = $sql;
                $par[] = $f[$k];
            }
        }
        if (!empty($f['profesor'])) {
            $uslovi[] = '(g.fk_profesor = ? OR t.fk_profesor = ?)';
            array_push($par, (int) $f['profesor'], (int) $f['profesor']);
        }
        return $this->redovi(self::SQL_TEST . ' WHERE ' . implode(' AND ', $uslovi)
            . ' ORDER BY datum ' . ($status === self::ZAKAZAN ? 'ASC' : 'DESC') . ', t.id', $par);
    }

    /** Aktivni polaznici u aktivnim grupama, i oni bez ciljeva: ciljevi_broj (null = nisu uneti), odrzano, sledeci. $f: 'grupa', 'profesor'. */
    public function polaznici(array $f = []): array
    {
        $uslovi = '';
        $par = [self::ODRZAN, self::ZAKAZAN];
        foreach (['grupa' => 'p.fk_grupa', 'profesor' => 'g.fk_profesor'] as $k => $kolona) {
            if (!empty($f[$k])) {
                $uslovi .= " AND $kolona = ?";
                $par[] = (int) $f[$k];
            }
        }
        return $this->redovi("
            SELECT p.id, dj.firstname, dj.lastname, g.alias AS grupa, CONCAT(u.firstname, ' ', u.lastname) AS profesor, c.redni_broj AS ciljevi_broj,
                   (SELECT COUNT(*) FROM okr_testovi t WHERE t.fk_povezivanje = p.id AND t.status = ?) AS odrzano,
                   (SELECT MIN(t.start) FROM okr_testovi t WHERE t.fk_povezivanje = p.id AND t.status = ?) AS sledeci
            FROM povezivanje p
            JOIN grupe g ON g.id = p.fk_grupa AND g.status = 1
            JOIN djaci dj ON dj.id = p.fk_djak AND dj.status = 1
            LEFT JOIN ciljevi_kursa c ON c.fk_povezivanje = p.id AND c.aktivan = 1
            LEFT JOIN users u ON u.id = g.fk_profesor
            WHERE p.status = 1$uslovi
            ORDER BY g.alias, dj.firstname, dj.lastname
        ", $par);
    }

    /**
     * Polaznici kojima test treba zakazati: imaju ciljeve, nemaju zakazan test, a jos nisu bili na testu
     * ili je razmak istekao ('rok'). $f: 'grupa', 'djak', 'profesor'.
     */
    public function treba_zakazati(array $f = []): array
    {
        $uslovi = '';
        $par = [self::ODRZAN, self::ZAKAZAN];
        foreach (['grupa' => 'p.fk_grupa', 'djak' => 'p.fk_djak', 'profesor' => 'g.fk_profesor'] as $k => $kolona) {
            if (!empty($f[$k])) {
                $uslovi .= " AND $kolona = ?";
                $par[] = (int) $f[$k];
            }
        }
        return $this->redovi("
            SELECT x.*, DATE(DATE_ADD(x.poslednji, INTERVAL x.okr_razmak_meseci MONTH)) AS rok
            FROM (
                SELECT p.id, p.fk_djak, p.fk_grupa, p.okr_razmak_meseci, dj.firstname, dj.lastname, g.alias AS grupa, g.fk_profesor,
                       CONCAT(u.firstname, ' ', u.lastname) AS profesor, c.redni_broj AS ciljevi_broj,
                       (SELECT MAX(t.odrzan) FROM okr_testovi t WHERE t.fk_povezivanje = p.id AND t.status = ?) AS poslednji
                FROM povezivanje p
                JOIN grupe g ON g.id = p.fk_grupa AND g.status = 1
                JOIN djaci dj ON dj.id = p.fk_djak AND dj.status = 1
                JOIN ciljevi_kursa c ON c.fk_povezivanje = p.id AND c.aktivan = 1
                LEFT JOIN users u ON u.id = g.fk_profesor
                WHERE p.status = 1
                  AND NOT EXISTS (SELECT 1 FROM okr_testovi t WHERE t.fk_povezivanje = p.id AND t.status = ?)$uslovi
            ) x
            WHERE x.poslednji IS NULL OR DATE(DATE_ADD(x.poslednji, INTERVAL x.okr_razmak_meseci MONTH)) <= CURDATE()
            ORDER BY x.poslednji IS NULL, rok, x.firstname, x.lastname
        ", $par);
    }

    // ------------------------------------------------------------------ pomocne

    /** Baca gresku ako polaznik nije aktivan u grupi; $zakljucaj = red ostaje zakljucan do kraja transakcije. */
    private function u_toku(int $fk_povezivanje, bool $zakljucaj = false): array
    {
        if ($zakljucaj) {
            $this->red("SELECT id FROM povezivanje WHERE id = ? FOR UPDATE", [$fk_povezivanje]);
        }
        $p = $this->povezivanje($fk_povezivanje);
        if (!$p || !$p['u_toku']) {
            throw new okr_greska('Polaznik više nije aktivan u ovoj grupi.');
        }
        return $p;
    }

    private static function tekst($v): string
    {
        $v = trim(str_replace("\r\n", "\n", (string) $v));
        if (mb_strlen($v) > self::MAX_TEKST) {
            throw new okr_greska('Tekst je predugačak (najviše ' . self::MAX_TEKST . ' karaktera).');
        }
        return $v;
    }

    private static function sada(): string
    {
        return date('Y-m-d H:i:s');
    }

    private function transakcija(callable $f)
    {
        $this->conn->beginTransaction();
        try {
            $rez = $f();
            $this->conn->commit();
            return $rez;
        } catch (Throwable $e) {
            $this->conn->rollBack();
            throw $e;
        }
    }

    private function izvrsi(string $sql, array $par): PDOStatement
    {
        $stmt = $this->conn->prepare($sql);
        $stmt->execute($par);
        return $stmt;
    }

    private function red(string $sql, array $par): ?array
    {
        return $this->izvrsi($sql, $par)->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function redovi(string $sql, array $par): array
    {
        return $this->izvrsi($sql, $par)->fetchAll(PDO::FETCH_ASSOC);
    }
}
