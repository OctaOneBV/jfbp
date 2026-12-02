<?php
// GPS-simulator om de trackerkoppeling te testen zonder echte trackers. ALLEEN VOOR TESTEN.
//
//   php bin/simulator.php --koppel                 testtrackers (SIM-M-01 …) koppelen en ontbrekende coördinaten
//                                                  van vestigingen invullen met het stadscentrum
//   php bin/simulator.php                          één ronde posities insturen voor alle fietsen met een tracker
//   php bin/simulator.php --diefstal=M-03          idem, maar M-03 wordt ~800 m van zijn vestiging verplaatst
//   php bin/simulator.php --rondes=10 --pauze=5    tien rondes, 5 seconden ertussen
//   php bin/simulator.php --url=http://localhost:8080
//
// Posities gaan via HTTP naar /api/positie.php met de tracker_token uit de config, precies zoals een echte tracker.
// Gebruik --koppel nooit op de live site: het koppelt nep-trackers en zet vestigingen op het stadscentrum.
if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../src/bootstrap.php';

$opties = getopt('', ['koppel', 'diefstal:', 'rondes:', 'pauze:', 'url:']);
$url = rtrim($opties['url'] ?? $config['basis_url'], '/') . '/api/positie.php';

const CENTRA = [
    'Amsterdam' => [52.373100, 4.892200], 'Utrecht' => [52.090700, 5.121400],
    'Groningen' => [53.219400, 6.566500], 'Maastricht' => [50.851400, 5.691000],
];

if (isset($opties['koppel'])) {
    $n = db()->exec("UPDATE fietsen SET tracker_id = CONCAT('SIM-', nummer) WHERE tracker_id IS NULL");
    echo "$n fietsen gekoppeld aan een testtracker.\n";
    foreach (locaties_gps() as $l) {
        if ($l['lat'] === null && isset(CENTRA[$l['naam']])) {
            db()->prepare('UPDATE locaties SET lat = ?, lon = ? WHERE id = ?')->execute([...CENTRA[$l['naam']], $l['id']]);
            echo "Vestiging {$l['naam']}: coördinaten van het stadscentrum ingevuld.\n";
        }
    }
    exit(0);
}

if ($config['tracker_token'] === '') {
    fwrite(STDERR, "Geen tracker_token in de config; zet die eerst.\n");
    exit(1);
}

/** Punt op ongeveer $m meter in een willekeurige richting. */
function verschuif(array $p, float $m): array
{
    $hoek = mt_rand(0, 359) / 180 * M_PI;
    return [$p[0] + $m * cos($hoek) / 111320, $p[1] + $m * sin($hoek) / (111320 * cos(deg2rad($p[0])))];
}

$rondes = max(1, (int) ($opties['rondes'] ?? 1));
for ($r = 1; $r <= $rondes; $r++) {
    $locs = locaties_gps();
    $posities = [];
    foreach (vloot() as $f) {
        if ($f['tracker_id'] === null) { continue; }
        $thuis = $locs[(int) $f['locatie_id']];
        $basis = $thuis['lat'] !== null ? [(float) $thuis['lat'], (float) $thuis['lon']] : CENTRA[$thuis['naam']] ?? [52.1, 5.3];
        if ($f['verhuur']) {
            // Onderweg: ergens tussen afhaal- en terugbrengvestiging.
            $doel = $locs[(int) $f['verhuur']['terugbreng_locatie_id']];
            $eind = $doel['lat'] !== null ? [(float) $doel['lat'], (float) $doel['lon']] : CENTRA[$doel['naam']] ?? $basis;
            $t = mt_rand(10, 90) / 100;
            $p = verschuif([$basis[0] + ($eind[0] - $basis[0]) * $t, $basis[1] + ($eind[1] - $basis[1]) * $t], 300);
            $snelheid = mt_rand(0, 22);
        } elseif (($opties['diefstal'] ?? '') === $f['nummer']) {
            $p = verschuif($basis, 800 + 200 * $r);
            $snelheid = 14;
        } else {
            $p = verschuif($basis, mt_rand(0, 25)); // GPS-afwijking op de vestiging
            $snelheid = 0;
        }
        $posities[] = ['tracker' => $f['tracker_id'], 'lat' => round($p[0], 6), 'lon' => round($p[1], 6),
                       'tijd' => date(DATE_ATOM), 'snelheid' => $snelheid, 'batterij' => mt_rand(15, 100)];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $config['tracker_token']],
        CURLOPT_POSTFIELDS => json_encode($posities),
    ]);
    $antwoord = curl_exec($ch);
    echo "Ronde $r: " . count($posities) . ' posities -> HTTP ' . curl_getinfo($ch, CURLINFO_RESPONSE_CODE) . ' ' . $antwoord . "\n";
    if ($r < $rondes) { sleep(max(1, (int) ($opties['pauze'] ?? 5))); }
}
