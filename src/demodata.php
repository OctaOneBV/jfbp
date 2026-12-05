<?php
declare(strict_types=1);

// Demodata voor het beheerportaal, om het beheer op ware grootte te laten zien:
//  - demovestigingen (met coördinaten) tot 20 vestigingen in totaal, en demofietsen tot 400 fietsen in totaal,
//    met een demotracker en een positie op hun vestiging;
//  - 10 demohuurders met reserveringen rond december;
//  - 5 probleemgevallen (huurder te laat, huurder te vroeg, mogelijke diefstal; 3 open en 2 afgehandeld).
// Alles krijgt demo = 1 en de namen eindigen op "(demo)", zodat het herkenbaar is en in één keer weg kan.
// Klanten zien de demovestigingen en -fietsen niet (zie locaties(true)); reserveringen en alarmen staan alleen op
// demofietsen, dus echte fietsen blijven vrij. Er gaan geen e-mails uit. Demo-accounts kunnen niet inloggen.

const DEMO_HUURDERS = [
    'Anna de Wit', 'Bram Kuipers', 'Chantal Verbeek', 'Daan Hoekstra', 'Eva Brouwer',
    'Floris van Dam', 'Gerda Postma', 'Hamza El Amrani', 'Iris Wouters', 'Joost Dekker',
];
const DEMO_DOMEIN = 'demo.jfbp.invalid';
const DEMO_TOTAAL_VESTIGINGEN = 20;
const DEMO_TOTAAL_FIETSEN = 400;
// Plaatsen voor demovestigingen (stadscentrum, ongeveer).
const DEMO_PLAATSEN = [
    'Rotterdam' => [51.9225, 4.4792], 'Den Haag' => [52.0705, 4.3007], 'Eindhoven' => [51.4416, 5.4697],
    'Nijmegen' => [51.8126, 5.8372], 'Arnhem' => [51.9851, 5.8987], 'Zwolle' => [52.5168, 6.0830],
    'Leiden' => [52.1601, 4.4970], 'Haarlem' => [52.3874, 4.6462], 'Amersfoort' => [52.1561, 5.3878],
    "'s-Hertogenbosch" => [51.6978, 5.3037], 'Breda' => [51.5719, 4.7683], 'Leeuwarden' => [53.2012, 5.7999],
    'Deventer' => [52.2550, 6.1639], 'Delft' => [52.0116, 4.3571], 'Alkmaar' => [52.6324, 4.7534],
    'Enschede' => [52.2215, 6.8937], 'Amsterdam' => [52.3731, 4.8922], 'Utrecht' => [52.0907, 5.1214],
    'Groningen' => [53.2194, 6.5665], 'Maastricht' => [50.8514, 5.6910], 'Apeldoorn' => [52.2112, 5.9699],
    'Tilburg' => [51.5555, 5.0913], 'Almere' => [52.3508, 5.2647], 'Dordrecht' => [51.8133, 4.6901],
];

/** Aantallen demorecords. */
function demo_status(): array
{
    $pdo = db();
    $tel = fn (string $tabel) => (int) $pdo->query("SELECT COUNT(*) FROM $tabel WHERE demo = 1")->fetchColumn();
    return [
        'vestigingen' => $tel('locaties'), 'fietsen' => $tel('fietsen'),
        'huurders' => $tel('gebruikers'), 'reserveringen' => $tel('reserveringen'), 'alarmen' => $tel('alarmen'),
    ];
}

/** Punt op ongeveer $m meter in richting $graden vanaf $p. */
function demo_verschuif(array $p, float $m, float $graden): array
{
    $h = deg2rad($graden);
    return [round($p[0] + $m * cos($h) / 111320, 6), round($p[1] + $m * sin($h) / (111320 * cos(deg2rad($p[0]))), 6)];
}

/**
 * Vult de demodata. Geeft regels terug die beschrijven wat er is aangemaakt.
 * @throws RuntimeException als er al demodata is
 */
function demo_vullen(int $beheerderId): array
{
    if (array_sum(demo_status())) {
        throw new RuntimeException('Er staat al demodata in de database. Verwijder die eerst.');
    }
    $pdo = db();
    $vandaag = new DateTimeImmutable('today');
    $nu = new DateTimeImmutable();
    $dag = fn (int $n) => $vandaag->modify(($n >= 0 ? '+' : '') . $n . ' days')->format('Y-m-d');
    $prijzen = array_column(maten(), 'prijs_per_dag', 'maat');
    $maatLijst = array_keys($prijzen);
    $verslag = [];

    $pdo->beginTransaction();
    try {
        // --- Vestigingen ---
        $bestaand = array_map('mb_strtolower', $pdo->query('SELECT naam FROM locaties')->fetchAll(PDO::FETCH_COLUMN));
        $nodig = max(1, DEMO_TOTAAL_VESTIGINGEN - (int) $pdo->query('SELECT COUNT(*) FROM locaties WHERE actief = 1')->fetchColumn());
        $vestigingen = [];
        foreach (DEMO_PLAATSEN as $plaats => $coord) {
            if (count($vestigingen) >= $nodig) { break; }
            if (in_array(mb_strtolower($plaats), $bestaand, true)) { continue; }
            $pdo->prepare('INSERT INTO locaties (naam, adres, lat, lon, straal_m, actief, demo) VALUES (?, ?, ?, ?, 150, 1, 1)')
                ->execute(["$plaats (demo)", "Demo-adres, $plaats", $coord[0], $coord[1]]);
            $vestigingen[] = ['id' => (int) $pdo->lastInsertId(), 'naam' => "$plaats (demo)", 'basis' => $coord];
        }
        $verslag[] = count($vestigingen) . ' demovestigingen met coördinaten.';

        // --- Fietsen, met demotracker en een positie op de vestiging ---
        $aantal = max(count($vestigingen) * 5, DEMO_TOTAAL_FIETSEN - (int) $pdo->query('SELECT COUNT(*) FROM fietsen')->fetchColumn());
        $volg = array_fill_keys($maatLijst, 0);
        $insert = $pdo->prepare('INSERT INTO fietsen (nummer, maat, code, actief, thuis_locatie_id, tracker_id, pos_lat, pos_lon, pos_tijd, pos_batterij, demo)
                                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)');
        for ($i = 0; $i < $aantal; $i++) {
            $maat = $maatLijst[$i % count($maatLijst)];
            $nummer = sprintf('%s-D%03d', $maat, ++$volg[$maat]);
            $v = $vestigingen[$i % count($vestigingen)];
            $p = demo_verschuif($v['basis'], random_int(0, 35), random_int(0, 359));
            $insert->execute([
                $nummer, $maat, strtoupper(bin2hex(random_bytes(6))), $i % 41 === 7 ? 0 : 1, $v['id'], 'DEMO-' . $nummer,
                $p[0], $p[1], $nu->modify('-' . random_int(1, 25) . ' minutes')->format('Y-m-d H:i:s'),
                $i % 53 === 11 ? random_int(8, 18) : random_int(35, 100),
            ]);
        }
        $verslag[] = "$aantal demofietsen met een demotracker.";

        // --- Huurders ---
        $huurders = [];
        foreach (DEMO_HUURDERS as $i => $naam) {
            $pdo->prepare("INSERT INTO gebruikers (naam, email, wachtwoord, rol, demo) VALUES (?, ?, ?, 'klant', 1)")
                ->execute([$naam . ' (demo)', sprintf('demo%02d@%s', $i + 1, DEMO_DOMEIN), password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
            $huurders[] = ['id' => (int) $pdo->lastInsertId(), 'naam' => $naam . ' (demo)'];
        }

        $gebruikt = [];
        // Een demofiets die van $van t/m $tot vrij is en op $van op vestiging $loc staat.
        $kies = function (int $loc, string $van, string $tot) use ($pdo, &$gebruikt): ?array {
            $st = $pdo->prepare('SELECT id, nummer, maat FROM fietsen WHERE demo = 1 AND actief = 1 AND thuis_locatie_id = ? ORDER BY id');
            $st->execute([$loc]);
            foreach ($st as $f) {
                if (!isset($gebruikt[(int) $f['id']]) && fiets_past((int) $f['id'], $van, $tot, $loc, $loc)) {
                    $gebruikt[(int) $f['id']] = true;
                    return $f;
                }
            }
            return null;
        };
        $reserveer = function (array $huurder, array $f, array $v, string $van, string $tot, bool $opgehaald) use ($pdo, $prijzen): void {
            $pdo->prepare('INSERT INTO reserveringen (gebruiker_id, huurder_naam, fiets_id, afhaal_locatie_id, afhaal_datum,
                             terugbreng_locatie_id, terugbreng_datum, aantal_dagen, prijs_per_dag, opgehaald_op, demo)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)')
                ->execute([$huurder['id'], $huurder['naam'], $f['id'], $v['id'], $van, $v['id'], $tot, aantal_dagen($van, $tot),
                           $prijzen[$f['maat']] ?? 15, $opgehaald ? $van . ' 10:15:00' : null]);
            if ($opgehaald && $van <= date('Y-m-d') && $tot >= date('Y-m-d')) {
                // Onderweg: ergens in de stad.
                $p = demo_verschuif($v['basis'], random_int(1500, 6000), random_int(0, 359));
                $pdo->prepare('UPDATE fietsen SET pos_lat = ?, pos_lon = ? WHERE id = ?')->execute([$p[0], $p[1], $f['id']]);
            }
        };
        // Alarm met een spoor van 4 posities vanaf $tijd. $open = nog niet afgehandeld.
        $alarm = function (array $f, array $v, DateTimeImmutable $tijd, bool $open, ?string $notitie, float $richting) use ($pdo, $beheerderId): void {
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
            if ($open) {
                $pdo->prepare('UPDATE fietsen SET pos_lat = ?, pos_lon = ?, pos_tijd = ? WHERE id = ?')
                    ->execute([$laatstePunt[0], $laatstePunt[1], $laatsteTijd->format('Y-m-d H:i:s'), $f['id']]);
            }
        };

        $v = fn (int $i) => $vestigingen[$i % count($vestigingen)];
        $alarmTijd = min($vandaag->setTime(9, 40), $nu->modify('-1 hour'));

        // --- Probleemgevallen ---
        if ($f = $kies(($l = $v(0))['id'], $dag(-3), $dag(1))) {
            $reserveer($huurders[0], $f, $l, $dag(-3), $dag(-1), true);
            $alarm($f, $l, $alarmTijd, true, null, 40);
            $verslag[] = "Fiets {$f['nummer']} ({$l['naam']}): huurder te laat, alarm open.";
        }
        if ($f = $kies(($l = $v(1))['id'], $dag(-1), $dag(3))) {
            $reserveer($huurders[1], $f, $l, $dag(1), $dag(3), false);
            $alarm($f, $l, $alarmTijd->modify('+20 minutes'), true, null, 120);
            $verslag[] = "Fiets {$f['nummer']} ({$l['naam']}): huurder te vroeg, alarm open.";
        }
        if ($f = $kies(($l = $v(2))['id'], $dag(-2), $dag(2))) {
            $alarm($f, $l, $alarmTijd->modify('-50 minutes'), true, null, 210);
            $verslag[] = "Fiets {$f['nummer']} ({$l['naam']}): mogelijke diefstal, alarm open.";
        }
        if ($f = $kies(($l = $v(3))['id'], $dag(-6), $dag(-3))) {
            $reserveer($huurders[2], $f, $l, $dag(-6), $dag(-5), true);
            $alarm($f, $l, $vandaag->modify('-4 days')->setTime(11, 5), false, 'Huurder gebeld, fiets dezelfde middag teruggebracht. (demo)', 300);
            $verslag[] = "Fiets {$f['nummer']} ({$l['naam']}): huurder te laat, afgehandeld.";
        }
        if ($f = $kies(($l = $v(4))['id'], $dag(-5), $dag(-1))) {
            $alarm($f, $l, $vandaag->modify('-3 days')->setTime(22, 30), false, 'Fiets teruggevonden bij het station, schade gecontroleerd. (demo)', 15);
            $verslag[] = "Fiets {$f['nummer']} ({$l['naam']}): mogelijke diefstal, afgehandeld.";
        }

        // --- Gewone verhuur: 2 lopend, 5 later in december ---
        $basis = (int) $vandaag->format('n') === 12 ? $vandaag : $vandaag->modify('first day of december');
        $eindDec = new DateTimeImmutable($vandaag->format('Y') . '-12-31');
        $plannen = [[-1, 2, true], [0, 3, true]];
        foreach ([3, 8, 13, 19, 24] as $na) {
            $start = min($basis->modify("+$na days"), $eindDec->modify('-2 days'));
            $n = (int) $vandaag->diff($start)->format('%r%a');
            $plannen[] = [$n, $n + 2, false];
        }
        foreach ($plannen as $k => [$van, $tot, $opgehaald]) {
            $huurder = $huurders[3 + $k];
            $l = $v(5 + $k);
            if ($f = $kies($l['id'], $dag($van), $dag($tot))) {
                $reserveer($huurder, $f, $l, $dag($van), $dag($tot), $opgehaald);
                $verslag[] = "{$huurder['naam']}: fiets {$f['nummer']}, " . datum($dag($van)) . ' t/m ' . datum($dag($tot)) . ", {$l['naam']}.";
            } else {
                $verslag[] = "{$huurder['naam']}: geen vrije demofiets gevonden, overgeslagen.";
            }
        }
        $pdo->commit();
        return $verslag;
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/** Verwijdert alle demodata. Echte gegevens blijven staan. */
function demo_opruimen(): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $demoFiets = 'SELECT id FROM fietsen WHERE demo = 1';
        $demoRes = "SELECT id FROM reserveringen WHERE demo = 1 OR fiets_id IN ($demoFiets)";
        // Fietsen die door de eerste versie van de demo een positie kregen zonder echte tracker.
        $oudeDemo = $pdo->query("SELECT DISTINCT fiets_id FROM alarmen WHERE demo = 1 AND fiets_id NOT IN ($demoFiets)")->fetchAll(PDO::FETCH_COLUMN);
        $alarmen = $pdo->exec("DELETE FROM alarmen WHERE demo = 1 OR fiets_id IN ($demoFiets)");
        $pdo->exec("DELETE FROM posities WHERE demo = 1 OR fiets_id IN ($demoFiets)");
        if ($oudeDemo) {
            $in = implode(',', array_map('intval', $oudeDemo));
            $pdo->exec("UPDATE fietsen SET pos_lat = NULL, pos_lon = NULL, pos_tijd = NULL, pos_batterij = NULL WHERE tracker_id IS NULL AND id IN ($in)");
        }
        $pdo->exec("DELETE FROM scans WHERE fiets_id IN ($demoFiets) OR reservering_id IN (SELECT id FROM ($demoRes) x)");
        $reserveringen = $pdo->exec("DELETE FROM reserveringen WHERE demo = 1 OR fiets_id IN ($demoFiets)
                                        OR gebruiker_id IN (SELECT id FROM gebruikers WHERE demo = 1)");
        $pdo->exec("DELETE FROM verplaatsingen WHERE fiets_id IN ($demoFiets) OR naar_locatie_id IN (SELECT id FROM locaties WHERE demo = 1)");
        $fietsen = $pdo->exec('DELETE FROM fietsen WHERE demo = 1');
        $vestigingen = $pdo->exec('DELETE FROM locaties WHERE demo = 1');
        $huurders = $pdo->exec('DELETE FROM gebruikers WHERE demo = 1');
        $pdo->commit();
        return ['vestigingen' => $vestigingen, 'fietsen' => $fietsen, 'huurders' => $huurders, 'reserveringen' => $reserveringen, 'alarmen' => $alarmen];
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}
