<?php
declare(strict_types=1);

// GPS-trackers op de fietsen.
//
// Trackers (of het platform van de trackerleverancier) sturen posities naar /api/positie.php.
// Bij elke positie bepalen we of de fiets daar mag zijn:
//  - vandaag verhuurd            -> geen alarm (de huurder rijdt ermee);
//  - vandaag een verplaatsing    -> geen alarm (transport door eigen personeel);
//  - anders                      -> de fiets hoort binnen 'straal_m' meter van zijn vestiging te staan.
//    Staat hij verder weg, dan komt er een alarm: rood in het overzicht en een e-mail aan de beheerders.
// Een alarm blijft open tot een beheerder het afhandelt (ook als de fiets weer terug is), zodat niets gemist wordt.

const POSITIES_BEWAREN_DAGEN = 90;

/** Afstand in meters tussen twee coördinaten (haversine). */
function afstand_m(float $lat1, float $lon1, float $lat2, float $lon2): int
{
    $r = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return (int) round(2 * $r * asin(min(1, sqrt($a))));
}

/** Verplaatsingen (transport) op een dag: [fiets_id => true]. */
function transporten_op(string $dag): array
{
    $st = db()->prepare('SELECT DISTINCT fiets_id FROM verplaatsingen WHERE datum = ?');
    $st->execute([$dag]);
    return array_fill_keys(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
}

/** Locaties met coördinaten, per id. */
function locaties_gps(): array
{
    $uit = [];
    foreach (db()->query('SELECT id, naam, lat, lon, straal_m FROM locaties') as $l) {
        $uit[(int) $l['id']] = $l;
    }
    return $uit;
}

/**
 * Verwerkt één positie van een tracker.
 * @return string 'ok', 'onbekend' (tracker niet gekoppeld) of 'ongeldig'
 */
function positie_verwerken(string $trackerId, float $lat, float $lon, DateTimeImmutable $tijd, ?float $snelheid, ?int $batterij): string
{
    if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180 || ($lat == 0.0 && $lon == 0.0)) {
        return 'ongeldig';
    }
    $pdo = db();
    $st = $pdo->prepare('SELECT id, nummer, pos_tijd FROM fietsen WHERE tracker_id = ?');
    $st->execute([$trackerId]);
    $fiets = $st->fetch();
    if (!$fiets) {
        return 'onbekend';
    }
    $id = (int) $fiets['id'];
    $tijd = $tijd->setTimezone(new DateTimeZone(date_default_timezone_get()));
    $tijdSql = $tijd->format('Y-m-d H:i:s');
    if ($batterij !== null) { $batterij = max(0, min(100, $batterij)); }

    $pdo->prepare('INSERT INTO posities (fiets_id, tijd, lat, lon, snelheid, batterij) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$id, $tijdSql, $lat, $lon, $snelheid, $batterij]);

    // Een oudere positie (achteraf ingestuurd) verandert de huidige stand niet.
    if ($fiets['pos_tijd'] !== null && $fiets['pos_tijd'] > $tijdSql) {
        return 'ok';
    }
    $pdo->prepare('UPDATE fietsen SET pos_lat = ?, pos_lon = ?, pos_tijd = ?, pos_batterij = COALESCE(?, pos_batterij) WHERE id = ?')
        ->execute([$lat, $lon, $tijdSql, $batterij, $id]);

    alarm_controleren($id, $fiets['nummer'], $lat, $lon, $tijd);

    if (random_int(1, 200) === 1) {
        $pdo->exec('DELETE FROM posities WHERE tijd < NOW() - INTERVAL ' . POSITIES_BEWAREN_DAGEN . ' DAY');
    }
    return 'ok';
}

function alarm_controleren(int $fietsId, string $nummer, float $lat, float $lon, DateTimeImmutable $tijd): void
{
    $dag = $tijd->format('Y-m-d');
    $f = fietsen_op_dag($dag)[$fietsId] ?? null;
    if (!$f || $f['verhuur'] || isset(transporten_op($dag)[$fietsId])) {
        return;
    }
    $loc = locaties_gps()[(int) $f['locatie_id']] ?? null;
    if (!$loc || $loc['lat'] === null || $loc['lon'] === null) {
        return; // vestiging heeft nog geen coördinaten: niet te controleren
    }
    $afstand = afstand_m((float) $loc['lat'], (float) $loc['lon'], $lat, $lon);
    if ($afstand <= (int) $loc['straal_m']) {
        return;
    }

    $pdo = db();
    $tijdSql = $tijd->format('Y-m-d H:i:s');
    $st = $pdo->prepare("SELECT id FROM alarmen WHERE fiets_id = ? AND status = 'open' LIMIT 1");
    $st->execute([$fietsId]);
    if ($alarmId = $st->fetchColumn()) {
        $pdo->prepare('UPDATE alarmen SET laatste_positie = ?, lat = ?, lon = ?, afstand_m = ?, max_afstand_m = GREATEST(max_afstand_m, ?) WHERE id = ?')
            ->execute([$tijdSql, $lat, $lon, $afstand, $afstand, $alarmId]);
        return;
    }
    $pdo->prepare('INSERT INTO alarmen (fiets_id, locatie_id, laatste_positie, lat, lon, afstand_m, max_afstand_m) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$fietsId, $loc['id'], $tijdSql, $lat, $lon, $afstand, $afstand]);
    error_log("ALARM: fiets $nummer staat $afstand m buiten vestiging {$loc['naam']}");
    alarm_mailen($nummer, $loc['naam'], $afstand, $lat, $lon, $tijd);
}

function alarm_mailen(string $nummer, string $vestiging, int $afstand, float $lat, float $lon, DateTimeImmutable $tijd): void
{
    global $config;
    $kaart = sprintf('https://www.openstreetmap.org/?mlat=%.6f&mlon=%.6f#map=17/%.6f/%.6f', $lat, $lon, $lat, $lon);
    $tekst = "Fiets $nummer is niet verhuurd, maar staat " . afstand_tekst($afstand) . " buiten vestiging $vestiging.\n\n"
        . 'Tijd van de positie: ' . $tijd->format('d-m-Y H:i') . "\n"
        . "Positie op de kaart: $kaart\n\n"
        . 'Bekijk en handel het alarm af in het beheerportaal: ' . rtrim($config['basis_url'], '/') . "/beheer/live.php\n\n"
        . "Je krijgt deze mail omdat je beheerder bent van {$config['sitenaam']}.\n";
    foreach (db()->query("SELECT email FROM gebruikers WHERE rol = 'beheerder'")->fetchAll(PDO::FETCH_COLUMN) as $email) {
        verstuur_mail($email, "ALARM: fiets $nummer verplaatst", $tekst);
    }
}

// afstand_tekst() staat in src/route.php

function aantal_open_alarmen(): int
{
    try {
        return (int) db()->query("SELECT COUNT(*) FROM alarmen WHERE status = 'open'")->fetchColumn();
    } catch (PDOException) {
        return 0; // tabel bestaat nog niet (migratie mislukt)
    }
}

/**
 * Overzicht van alle fietsen met hun status vandaag.
 * status: alarm (rood), verhuurd (onderweg), transport, onderhoud, geen_tracker, vrij (groen)
 */
function vloot(): array
{
    global $config;
    $vandaag = date('Y-m-d');
    $fietsen = fietsen_op_dag($vandaag);
    $transport = transporten_op($vandaag);
    $locs = locaties_gps();
    $gps = [];
    foreach (db()->query('SELECT id, tracker_id, pos_lat, pos_lon, pos_tijd, pos_batterij FROM fietsen') as $r) {
        $gps[(int) $r['id']] = $r;
    }
    $alarmen = [];
    foreach (db()->query("SELECT * FROM alarmen WHERE status = 'open'") as $a) {
        $alarmen[(int) $a['fiets_id']] = $a;
    }
    $opgehaald = [];
    foreach (db()->query('SELECT fiets_id FROM reserveringen WHERE CURDATE() BETWEEN afhaal_datum AND terugbreng_datum AND opgehaald_op IS NOT NULL') as $r) {
        $opgehaald[(int) $r['fiets_id']] = true;
    }
    $stilNa = time() - $config['tracker_stil_minuten'] * 60;

    foreach ($fietsen as $id => &$f) {
        $f += $gps[$id];
        $f['alarm'] = $alarmen[$id] ?? null;
        $f['stil'] = $f['tracker_id'] !== null && ($f['pos_tijd'] === null || strtotime($f['pos_tijd']) < $stilNa);
        $loc = $locs[(int) $f['locatie_id']] ?? null;
        $f['afstand'] = ($loc && $loc['lat'] !== null && $f['pos_lat'] !== null)
            ? afstand_m((float) $loc['lat'], (float) $loc['lon'], (float) $f['pos_lat'], (float) $f['pos_lon']) : null;
        if ($f['alarm']) {
            [$f['status'], $f['status_tekst']] = ['alarm', 'Alarm: verplaatst'];
        } elseif ($f['verhuur']) {
            [$f['status'], $f['status_tekst']] = isset($opgehaald[$id]) ? ['verhuurd', 'Verhuurd, onderweg'] : ['verhuurd', 'Verhuurd, nog niet opgehaald'];
        } elseif (isset($transport[$id])) {
            [$f['status'], $f['status_tekst']] = ['transport', 'Transport naar andere vestiging'];
        } elseif (!$f['actief']) {
            [$f['status'], $f['status_tekst']] = ['onderhoud', 'In onderhoud'];
        } elseif ($f['tracker_id'] === null) {
            [$f['status'], $f['status_tekst']] = ['geen_tracker', 'Geen tracker gekoppeld'];
        } else {
            [$f['status'], $f['status_tekst']] = ['vrij', 'Vrij voor verhuur'];
        }
    }
    unset($f);
    return $fietsen;
}
