<?php
declare(strict_types=1);

// Demodata voor het beheerportaal: 10 huurders met reserveringen rond december en 5 probleemgevallen (alarmen).
// Alles krijgt demo = 1 en de huurdersnamen eindigen op "(demo)", zodat het herkenbaar is en in één keer weg kan.
// Er gaan geen e-mails uit. Demo-accounts kunnen niet inloggen (onbekend, willekeurig wachtwoord).

const DEMO_HUURDERS = [
    'Anna de Wit', 'Bram Kuipers', 'Chantal Verbeek', 'Daan Hoekstra', 'Eva Brouwer',
    'Floris van Dam', 'Gerda Postma', 'Hamza El Amrani', 'Iris Wouters', 'Joost Dekker',
];
const DEMO_DOMEIN = 'demo.jfbp.invalid';
// Terugval als een vestiging nog geen coördinaten heeft (alleen voor de demoposities, de vestiging zelf blijft leeg).
const DEMO_CENTRA = [
    'Amsterdam' => [52.373100, 4.892200], 'Utrecht' => [52.090700, 5.121400],
    'Groningen' => [53.219400, 6.566500], 'Maastricht' => [50.851400, 5.691000],
];

/** Aantallen demorecords: ['huurders' => n, 'reserveringen' => n, 'alarmen' => n]. */
function demo_status(): array
{
    $pdo = db();
    return [
        'huurders' => (int) $pdo->query('SELECT COUNT(*) FROM gebruikers WHERE demo = 1')->fetchColumn(),
        'reserveringen' => (int) $pdo->query('SELECT COUNT(*) FROM reserveringen WHERE demo = 1')->fetchColumn(),
        'alarmen' => (int) $pdo->query('SELECT COUNT(*) FROM alarmen WHERE demo = 1')->fetchColumn(),
    ];
}

/** Punt op ongeveer $m meter in een vaste richting (graden) vanaf $p. */
function demo_verschuif(array $p, float $m, float $graden): array
{
    $h = deg2rad($graden);
    return [round($p[0] + $m * cos($h) / 111320, 6), round($p[1] + $m * sin($h) / (111320 * cos(deg2rad($p[0]))), 6)];
}

/**
 * Vult de demodata. Geeft een lijst met regels terug die beschrijven wat er is aangemaakt.
 * @throws RuntimeException als er al demodata is of er geen passende fietsen zijn
 */
function demo_vullen(int $beheerderId): array
{
    $status = demo_status();
    if (array_sum($status)) {
        throw new RuntimeException('Er staat al demodata in de database. Verwijder die eerst.');
    }
    $pdo = db();
    $vandaag = new DateTimeImmutable('today');
    $dag = fn (int $n) => $vandaag->modify(($n >= 0 ? '+' : '') . $n . ' days')->format('Y-m-d');
    $maten = array_column(maten(), 'prijs_per_dag', 'maat');

    // Vestigingen met een bruikbaar middelpunt voor de posities.
    $vestigingen = [];
    foreach (locaties_gps() as $id => $l) {
        $basis = $l['lat'] !== null ? [(float) $l['lat'], (float) $l['lon']] : (DEMO_CENTRA[$l['naam']] ?? null);
        $vestigingen[$id] = ['id' => $id, 'naam' => $l['naam'], 'basis' => $basis, 'straal' => (int) $l['straal_m']];
    }
    $metBasis = array_values(array_filter($vestigingen, fn ($v) => $v['basis'] !== null));
    if (!$metBasis) {
        // Geen coördinaten en geen bekende plaatsnaam: gebruik het midden van Nederland voor de demoposities.
        $eerste = reset($vestigingen);
        $eerste['basis'] = [52.0907, 5.1214];
        $metBasis = [$eerste];
    }
    $actieveLoc = array_map('intval', array_column(locaties(), 'id'));

    $pdo->beginTransaction();
    try {
        // Huurders.
        $huurders = [];
        foreach (DEMO_HUURDERS as $i => $naam) {
            $email = sprintf('demo%02d@%s', $i + 1, DEMO_DOMEIN);
            $pdo->prepare("INSERT INTO gebruikers (naam, email, wachtwoord, rol, demo) VALUES (?, ?, ?, 'klant', 1)")
                ->execute([$naam . ' (demo)', $email, password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
            $huurders[] = ['id' => (int) $pdo->lastInsertId(), 'naam' => $naam . ' (demo)'];
        }

        $gebruikteFietsen = [];
        // Zoekt een fiets die van $van t/m $tot vrij is en op $van op vestiging $loc staat.
        $kies = function (int $loc, string $van, string $tot) use ($pdo, &$gebruikteFietsen): ?array {
            $st = $pdo->query('SELECT id, nummer, maat, tracker_id FROM fietsen WHERE actief = 1 ORDER BY id');
            foreach ($st as $f) {
                if (isset($gebruikteFietsen[(int) $f['id']])) { continue; }
                if (fiets_past((int) $f['id'], $van, $tot, $loc, $loc)) {
                    $gebruikteFietsen[(int) $f['id']] = true;
                    return $f;
                }
            }
            return null;
        };
        $reserveer = function (array $huurder, array $f, int $loc, string $van, string $tot, bool $opgehaald) use ($pdo, $maten): int {
            $dagen = aantal_dagen($van, $tot);
            $pdo->prepare('INSERT INTO reserveringen (gebruiker_id, huurder_naam, fiets_id, afhaal_locatie_id, afhaal_datum,
                             terugbreng_locatie_id, terugbreng_datum, aantal_dagen, prijs_per_dag, opgehaald_op, demo)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)')
                ->execute([$huurder['id'], $huurder['naam'], $f['id'], $loc, $van, $loc, $tot, $dagen, $maten[$f['maat']] ?? 15,
                           $opgehaald ? $van . ' 10:15:00' : null]);
            return (int) $pdo->lastInsertId();
        };
        // Alarm met een klein spoor van posities. $open = nog niet afgehandeld; $tijd = moment van het verplaatsen.
        $alarm = function (array $f, array $v, DateTimeImmutable $tijd, bool $open, ?string $notitie, float $richting)
                 use ($pdo, $beheerderId): void {
            $afstanden = [350, 800, 1300, 1900];
            $punten = [];
            foreach ($afstanden as $k => $m) {
                $p = demo_verschuif($v['basis'], $m, $richting + $k * 6);
                $t = $tijd->modify('+' . ($k * 12) . ' minutes');
                $punten[] = [$p, $t];
                $pdo->prepare('INSERT INTO posities (fiets_id, tijd, lat, lon, snelheid, batterij, demo) VALUES (?, ?, ?, ?, ?, ?, 1)')
                    ->execute([$f['id'], $t->format('Y-m-d H:i:s'), $p[0], $p[1], 16.5, 74]);
            }
            [$laatstePunt, $laatsteTijd] = end($punten);
            $pdo->prepare('INSERT INTO alarmen (fiets_id, locatie_id, begin, laatste_positie, lat, lon, afstand_m, max_afstand_m,
                             status, afgehandeld_door, afgehandeld_op, notitie, demo)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)')
                ->execute([$f['id'], $v['id'], $punten[0][1]->format('Y-m-d H:i:s'), $laatsteTijd->format('Y-m-d H:i:s'),
                           $laatstePunt[0], $laatstePunt[1], end($afstanden), end($afstanden), $open ? 'open' : 'afgehandeld',
                           $open ? null : $beheerderId, $open ? null : $laatsteTijd->modify('+2 hours')->format('Y-m-d H:i:s'), $notitie]);
            // Fietsen zonder echte tracker krijgen de demopositie als laatste positie (wordt bij opruimen gewist).
            if ($open && $f['tracker_id'] === null) {
                $pdo->prepare('UPDATE fietsen SET pos_lat = ?, pos_lon = ?, pos_tijd = ?, pos_batterij = 74 WHERE id = ?')
                    ->execute([$laatstePunt[0], $laatstePunt[1], $laatsteTijd->format('Y-m-d H:i:s'), $f['id']]);
            }
        };

        $verslag = [];
        $nu = new DateTimeImmutable();
        $vandaagUur = fn (int $uur, int $min = 0) => $vandaag->setTime($uur, $min);
        // Een alarm van vandaag mag niet in de toekomst liggen.
        $alarmTijd = min($vandaagUur(9, 40), $nu->modify('-1 hour'));
        $v = fn (int $i) => $metBasis[$i % count($metBasis)];

        // --- Probleemgevallen ---
        // 1. Huurder te laat (open): huur liep t/m gisteren, vandaag nog onderweg.
        $loc = $v(0);
        if ($f = $kies($loc['id'], $dag(-3), $dag(1))) {
            $reserveer($huurders[0], $f, $loc['id'], $dag(-3), $dag(-1), true);
            $alarm($f, $loc, $alarmTijd, true, null, 40);
            $verslag[] = "Fiets {$f['nummer']} ({$loc['naam']}): huurder te laat, alarm open.";
        }
        // 2. Huurder te vroeg (open): huur begint morgen, fiets vandaag al weg.
        $loc = $v(1);
        if ($f = $kies($loc['id'], $dag(-1), $dag(3))) {
            $reserveer($huurders[1], $f, $loc['id'], $dag(1), $dag(3), false);
            $alarm($f, $loc, $alarmTijd->modify('+20 minutes'), true, null, 120);
            $verslag[] = "Fiets {$f['nummer']} ({$loc['naam']}): huurder te vroeg, alarm open.";
        }
        // 3. Mogelijke diefstal (open): geen huur in de buurt.
        $loc = $v(2);
        if ($f = $kies($loc['id'], $dag(-2), $dag(2))) {
            $alarm($f, $loc, $alarmTijd->modify('-50 minutes'), true, null, 210);
            $verslag[] = "Fiets {$f['nummer']} ({$loc['naam']}): mogelijke diefstal, alarm open.";
        }
        // 4. Huurder te laat (afgehandeld), een paar dagen geleden.
        $loc = $v(3);
        if ($f = $kies($loc['id'], $dag(-6), $dag(-3))) {
            $reserveer($huurders[2], $f, $loc['id'], $dag(-6), $dag(-5), true);
            $alarm($f, $loc, $vandaag->modify('-4 days')->setTime(11, 5), false, 'Huurder gebeld, fiets dezelfde middag teruggebracht. (demo)', 300);
            $verslag[] = "Fiets {$f['nummer']} ({$loc['naam']}): huurder te laat, afgehandeld.";
        }
        // 5. Mogelijke diefstal (afgehandeld), een paar dagen geleden.
        $loc = $v(4);
        if ($f = $kies($loc['id'], $dag(-5), $dag(-1))) {
            $alarm($f, $loc, $vandaag->modify('-3 days')->setTime(22, 30), false, 'Fiets teruggevonden bij het station, schade gecontroleerd. (demo)', 15);
            $verslag[] = "Fiets {$f['nummer']} ({$loc['naam']}): mogelijke diefstal, afgehandeld.";
        }

        // --- Gewone verhuur: 2 lopend, 5 later in december ---
        $december = (int) $vandaag->format('n') === 12 ? $vandaag : $vandaag->modify('first day of december');
        $eindDec = (new DateTimeImmutable($vandaag->format('Y') . '-12-31'));
        $plannen = [[-1, 2, true], [0, 3, true]];
        foreach ([3, 8, 13, 19, 24] as $na) {
            $start = $december->modify("+$na days");
            if ($start > $eindDec) { $start = $eindDec->modify('-2 days'); }
            $plannen[] = [(int) $vandaag->diff($start)->format('%r%a'), (int) $vandaag->diff($start)->format('%r%a') + 2, false];
        }
        foreach ($plannen as $k => [$van, $tot, $opgehaald]) {
            $huurder = $huurders[3 + $k];
            $gelukt = false;
            foreach ($actieveLoc as $j => $_) {
                $locId = $actieveLoc[($k + $j) % count($actieveLoc)];
                if ($f = $kies($locId, $dag($van), $dag($tot))) {
                    $reserveer($huurder, $f, $locId, $dag($van), $dag($tot), $opgehaald);
                    $verslag[] = "{$huurder['naam']}: fiets {$f['nummer']}, " . datum($dag($van)) . ' t/m ' . datum($dag($tot))
                        . ', ' . ($vestigingen[$locId]['naam'] ?? '?') . '.';
                    $gelukt = true;
                    break;
                }
            }
            if (!$gelukt) { $verslag[] = "{$huurder['naam']}: geen vrije fiets gevonden, overgeslagen."; }
        }
        $pdo->commit();
        return $verslag;
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/** Verwijdert alle demodata. Geeft het aantal verwijderde reserveringen en alarmen terug. */
function demo_opruimen(): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $fietsen = $pdo->query('SELECT DISTINCT fiets_id FROM alarmen WHERE demo = 1')->fetchAll(PDO::FETCH_COLUMN);
        $alarmen = $pdo->exec('DELETE FROM alarmen WHERE demo = 1');
        $pdo->exec('DELETE FROM posities WHERE demo = 1');
        if ($fietsen) {
            // Alleen fietsen zonder echte tracker: hun positie kwam uit de demo.
            $in = implode(',', array_map('intval', $fietsen));
            $pdo->exec("UPDATE fietsen SET pos_lat = NULL, pos_lon = NULL, pos_tijd = NULL, pos_batterij = NULL WHERE tracker_id IS NULL AND id IN ($in)");
        }
        $pdo->exec('DELETE s FROM scans s JOIN reserveringen r ON r.id = s.reservering_id WHERE r.demo = 1');
        $reserveringen = $pdo->exec('DELETE FROM reserveringen WHERE demo = 1');
        $pdo->exec('DELETE FROM reserveringen WHERE gebruiker_id IN (SELECT id FROM gebruikers WHERE demo = 1)');
        $huurders = $pdo->exec('DELETE FROM gebruikers WHERE demo = 1');
        $pdo->commit();
        return ['huurders' => $huurders, 'reserveringen' => $reserveringen, 'alarmen' => $alarmen];
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}
