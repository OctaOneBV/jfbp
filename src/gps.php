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
    alarm_mailen($fietsId, $nummer, $loc['naam'], $afstand, $lat, $lon, $tijd);
}

function alarm_mailen(int $fietsId, string $nummer, string $vestiging, int $afstand, float $lat, float $lon, DateTimeImmutable $tijd): void
{
    global $config;
    $duiding = alarm_duiding($fietsId, $tijd->format('Y-m-d'));
    $tekst = "Fiets $nummer is niet verhuurd, maar staat " . afstand_tekst($afstand) . " buiten vestiging $vestiging.\n\n"
        . $duiding['label'] . ': ' . $duiding['tekst'] . "\n\n"
        . 'Tijd van de positie: ' . $tijd->format('d-m-Y H:i') . "\n"
        . 'Positie op de kaart: ' . kaartlink($lat, $lon) . "\n\n"
        . 'Bekijk en handel het alarm af: ' . rtrim($config['basis_url'], '/') . "/beheer/fiets.php?id=$fietsId\n\n"
        . "Je krijgt deze mail omdat je beheerder bent van {$config['sitenaam']}.\n";
    foreach (db()->query("SELECT email FROM gebruikers WHERE rol = 'beheerder'")->fetchAll(PDO::FETCH_COLUMN) as $email) {
        verstuur_mail($email, "ALARM ({$duiding['label']}): fiets $nummer, $vestiging", $tekst);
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
    $demo = schema_versie() >= 3 ? 'demo' : '0 AS demo';
    foreach (db()->query("SELECT id, tracker_id, pos_lat, pos_lon, pos_tijd, pos_batterij, $demo FROM fietsen") as $r) {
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
        // Demofietsen (beheer → Demodata) sturen geen echte posities en tellen dus nooit als "geen signaal".
        $f['stil'] = !$f['demo'] && $f['tracker_id'] !== null && ($f['pos_tijd'] === null || strtotime($f['pos_tijd']) < $stilNa);
        $loc = $locs[(int) $f['locatie_id']] ?? null;
        $f['afstand'] = ($loc && $loc['lat'] !== null && $f['pos_lat'] !== null)
            ? afstand_m((float) $loc['lat'], (float) $loc['lon'], (float) $f['pos_lat'], (float) $f['pos_lon']) : null;
        // Kleur van een alarm: geel = huurder te vroeg of te laat, rood = mogelijke diefstal.
        $f['alarm_kleur'] = null;
        if ($f['alarm']) {
            $duiding = alarm_duiding($id, substr($f['alarm']['begin'], 0, 10));
            $f['alarm_kleur'] = $duiding['soort'] === 'diefstal' ? 'rood' : 'geel';
            [$f['status'], $f['status_tekst']] = ['alarm', 'Alarm: ' . mb_strtolower($duiding['label'])];
        } elseif ($f['verhuur']) {
            [$f['status'], $f['status_tekst']] = isset($opgehaald[$id]) ? ['verhuurd', 'Verhuurd, onderweg'] : ['verhuurd', 'Verhuurd, nog niet opgehaald'];
        } elseif (isset($transport[$id])) {
            [$f['status'], $f['status_tekst']] = ['transport', 'Transport naar andere vestiging'];
        } elseif (!$f['actief']) {
            [$f['status'], $f['status_tekst']] = ['onderhoud', 'In reparatie'];
        } elseif ($f['tracker_id'] === null) {
            [$f['status'], $f['status_tekst']] = ['geen_tracker', 'Geen tracker gekoppeld'];
        } else {
            [$f['status'], $f['status_tekst']] = ['vrij', 'Vrij voor verhuur'];
        }
    }
    unset($f);
    return $fietsen;
}

// ---------- duiding van een alarm ----------
// Is een fiets buiten de huurperiode verplaatst, dan kijken we naar de huur er vlak voor en vlak na:
//  - huur eindigde kort ervoor  -> waarschijnlijk gebruikt de huurder de fiets langer dan afgesproken (te laat);
//  - huur begint kort erna      -> waarschijnlijk heeft de huurder de fiets te vroeg meegenomen (te vroeg);
//  - geen huur in de buurt      -> mogelijke diefstal vanaf de vestiging.
const ALARM_MARGE_DAGEN = 1;

const DUIDING_LABEL = ['te_laat' => 'Huurder te laat', 'te_vroeg' => 'Huurder te vroeg', 'diefstal' => 'Mogelijke diefstal'];

/**
 * @return array{soort:string, label:string, tekst:string, vorige:?array, volgende:?array}
 *   soort: te_laat, te_vroeg of diefstal (bij te laat én te vroeg geldt te_laat, beide teksten staan erin)
 */
function alarm_duiding(int $fietsId, string $dag): array
{
    $sql = 'SELECT r.id, r.huurder_naam, r.afhaal_datum, r.terugbreng_datum, r.afhaal_locatie_id, r.terugbreng_locatie_id, r.opgehaald_op
              FROM reserveringen r WHERE r.fiets_id = ? AND ';
    $st = db()->prepare($sql . 'r.terugbreng_datum < ? ORDER BY r.terugbreng_datum DESC LIMIT 1');
    $st->execute([$fietsId, $dag]);
    $vorige = $st->fetch() ?: null;
    $st = db()->prepare($sql . 'r.afhaal_datum > ? ORDER BY r.afhaal_datum LIMIT 1');
    $st->execute([$fietsId, $dag]);
    $volgende = $st->fetch() ?: null;

    $d = new DateTimeImmutable($dag);
    $teLaat = $vorige && $vorige['terugbreng_datum'] >= $d->modify('-' . ALARM_MARGE_DAGEN . ' days')->format('Y-m-d');
    $teVroeg = $volgende && $volgende['afhaal_datum'] <= $d->modify('+' . ALARM_MARGE_DAGEN . ' days')->format('Y-m-d');
    $teksten = [];
    if ($teLaat) {
        $teksten[] = 'De huur van ' . $vorige['huurder_naam'] . ' liep tot en met ' . datum($vorige['terugbreng_datum'])
            . '. Waarschijnlijk gebruikt de huurder de fiets langer dan afgesproken.';
    }
    if ($teVroeg) {
        $teksten[] = 'De huur van ' . $volgende['huurder_naam'] . ' begint op ' . datum($volgende['afhaal_datum'])
            . '. Waarschijnlijk heeft de huurder de fiets te vroeg meegenomen.';
    }
    $soort = $teLaat ? 'te_laat' : ($teVroeg ? 'te_vroeg' : 'diefstal');
    if (!$teksten) {
        $teksten[] = 'Er was geen verhuur kort voor of na dit moment. Mogelijke diefstal vanaf de vestiging.';
    }
    return ['soort' => $soort, 'label' => DUIDING_LABEL[$soort], 'tekst' => implode(' ', $teksten), 'vorige' => $vorige, 'volgende' => $volgende];
}

/** Open alarmen met fiets, vestiging en duiding, nieuwste eerst. */
function open_alarmen(?int $locatieId = null): array
{
    $sql = "SELECT a.*, f.nummer, f.maat, l.naam AS vestiging FROM alarmen a JOIN fietsen f ON f.id = a.fiets_id
              LEFT JOIN locaties l ON l.id = a.locatie_id WHERE a.status = 'open'" . ($locatieId ? ' AND a.locatie_id = ?' : '') . ' ORDER BY a.begin DESC';
    $st = db()->prepare($sql);
    $st->execute($locatieId ? [$locatieId] : []);
    $uit = [];
    foreach ($st as $a) {
        $a['duiding'] = alarm_duiding((int) $a['fiets_id'], substr($a['begin'], 0, 10));
        $uit[] = $a;
    }
    return $uit;
}

function alarm_afhandelen(int $alarmId, int $beheerderId, string $notitie): bool
{
    $notitie = mb_substr(trim($notitie), 0, 500);
    $st = db()->prepare("UPDATE alarmen SET status = 'afgehandeld', afgehandeld_door = ?, afgehandeld_op = NOW(), notitie = ? WHERE id = ? AND status = 'open'");
    $st->execute([$beheerderId, $notitie !== '' ? $notitie : null, $alarmId]);
    return $st->rowCount() > 0;
}

/** Tijd sinds een moment in woorden. */
function geleden(?string $tijd): string
{
    if ($tijd === null) { return 'nog geen positie'; }
    $s = time() - strtotime($tijd);
    return match (true) {
        $s < 90    => 'zojuist',
        $s < 3600  => round($s / 60) . ' min geleden',
        $s < 86400 => round($s / 3600) . ' uur geleden',
        default    => (new DateTimeImmutable($tijd))->format('d-m H:i'),
    };
}

function kaartlink(float|string $lat, float|string $lon): string
{
    return sprintf('https://www.openstreetmap.org/?mlat=%.6f&mlon=%.6f#map=17/%.6f/%.6f', $lat, $lon, $lat, $lon);
}

/** Batterij onder dit percentage telt als "bijna leeg". */
const BATTERIJ_LAAG = 20;

/** Samenvatting per vestiging voor het overzicht. */
function vestigingen_overzicht(array $vloot): array
{
    $uit = [];
    foreach (locaties_gps() as $id => $l) {
        $uit[$id] = $l + ['alarm' => 0, 'alarm_rood' => 0, 'alarm_geel' => 0, 'vrij' => 0, 'verhuurd' => 0, 'transport' => 0, 'onderhoud' => 0, 'geen_tracker' => 0,
                          'stil' => 0, 'batterij' => 0, 'totaal' => 0];
    }
    foreach ($vloot as $f) {
        $id = (int) $f['locatie_id'];
        if (!isset($uit[$id])) { continue; }
        $uit[$id][$f['status']]++;
        $uit[$id]['totaal']++;
        if ($f['alarm_kleur']) { $uit[$id]['alarm_' . $f['alarm_kleur']]++; }
        if ($f['stil'] && !$f['verhuur']) { $uit[$id]['stil']++; }
        if ($f['pos_batterij'] !== null && $f['pos_batterij'] < BATTERIJ_LAAG) { $uit[$id]['batterij']++; }
    }
    // Alarm eerst, dan vestigingen met storingen, dan op naam.
    uasort($uit, fn ($a, $b) => [$b['alarm_rood'] > 0, $b['alarm'] > 0, $b['stil'] > 0, $a['naam']] <=> [$a['alarm_rood'] > 0, $a['alarm'] > 0, $a['stil'] > 0, $b['naam']]);
    return $uit;
}
