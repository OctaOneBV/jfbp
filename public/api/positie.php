<?php
// Ontvangst van GPS-posities van de trackers op de fietsen.
//
// Beveiligd met de geheime sleutel 'tracker_token' uit de config: als header
// "Authorization: Bearer <sleutel>" of, voor trackers die geen headers kunnen zetten, als parameter token=<sleutel>.
//
// Twee formaten:
//  1. JSON (POST, Content-Type: application/json), één positie of een lijst:
//       {"tracker":"352093081234567","lat":52.37,"lon":4.89,"tijd":"2026-12-02T10:15:00+01:00","snelheid":12.5,"batterij":87}
//     Ook toegestaan: id/deviceId voor tracker, latitude/longitude, timestamp (ISO of Unix-seconden/-milliseconden),
//     speed (km/u), battery/batt (%).
//  2. OsmAnd-protocol (GET of POST-formulier), zoals Traccar Client en veel trackers het kennen:
//       /api/positie.php?token=…&id=352093081234567&lat=52.37&lon=4.89&timestamp=1764666900&speed=3.5&batt=87
//     (snelheid in knopen bij OsmAnd).
//
// Antwoord: JSON {"verwerkt":n,"onbekend":["tracker-id",…],"ongeldig":n}
define('JFBP_GEEN_SESSIE', true);
require __DIR__ . '/../../src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function antwoord(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($config['tracker_token'] === '') {
    antwoord(503, ['fout' => 'Ontvangen van posities staat uit (geen tracker_token ingesteld).']);
}
$sleutel = '';
if (preg_match('/^Bearer\s+(\S+)$/i', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $m)) {
    $sleutel = $m[1];
} else {
    $sleutel = (string) ($_REQUEST['token'] ?? '');
}
if (!hash_equals($config['tracker_token'], $sleutel)) {
    usleep(200000);
    antwoord(401, ['fout' => 'Ongeldige sleutel.']);
}

// Posities verzamelen.
$invoer = [];
$type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_contains($type, 'json')) {
    $json = json_decode((string) file_get_contents('php://input', false, null, 0, 1_000_000), true);
    if (!is_array($json)) {
        antwoord(400, ['fout' => 'Ongeldige JSON.']);
    }
    $invoer = array_is_list($json) ? $json : [$json];
    $osmand = false;
} else {
    $invoer = [$_REQUEST];
    $osmand = true;
}
if (count($invoer) > 500) {
    antwoord(413, ['fout' => 'Maximaal 500 posities per verzoek.']);
}

function veld(array $p, array $namen): mixed
{
    foreach ($namen as $n) {
        if (isset($p[$n]) && $p[$n] !== '') { return $p[$n]; }
    }
    return null;
}

function tijd_lezen(mixed $t): DateTimeImmutable
{
    $nu = new DateTimeImmutable();
    try {
        if ($t === null) {
            return $nu;
        }
        if (is_numeric($t)) {
            $s = (float) $t;
            $d = (new DateTimeImmutable())->setTimestamp((int) ($s > 1e11 ? $s / 1000 : $s)); // ms of s
        } else {
            $d = new DateTimeImmutable((string) $t);
        }
    } catch (Exception) {
        return $nu;
    }
    // Tijd in de toekomst (klok van de tracker loopt voor) telt als nu.
    return $d > $nu->modify('+5 minutes') ? $nu : $d;
}

$resultaat = ['verwerkt' => 0, 'onbekend' => [], 'ongeldig' => 0];
foreach ($invoer as $p) {
    if (!is_array($p)) { $resultaat['ongeldig']++; continue; }
    $tracker = veld($p, ['tracker', 'id', 'deviceId', 'deviceid', 'imei']);
    $lat = veld($p, ['lat', 'latitude']);
    $lon = veld($p, ['lon', 'lng', 'longitude']);
    if (!is_scalar($tracker) || !is_numeric($lat) || !is_numeric($lon) || strlen((string) $tracker) > 64) {
        $resultaat['ongeldig']++;
        continue;
    }
    $snelheid = veld($p, ['snelheid', 'speed']);
    $snelheid = is_numeric($snelheid) ? round((float) $snelheid * ($osmand ? 1.852 : 1), 1) : null; // OsmAnd: knopen -> km/u
    $batterij = veld($p, ['batterij', 'battery', 'batt']);
    $uitkomst = positie_verwerken(
        trim((string) $tracker), (float) $lat, (float) $lon,
        tijd_lezen(veld($p, ['tijd', 'timestamp', 'time', 'fixTime'])),
        $snelheid !== null ? min(999.9, max(0, $snelheid)) : null,
        is_numeric($batterij) ? (int) round((float) $batterij) : null
    );
    match ($uitkomst) {
        'ok'       => $resultaat['verwerkt']++,
        'onbekend' => $resultaat['onbekend'][] = (string) $tracker,
        default    => $resultaat['ongeldig']++,
    };
}
$resultaat['onbekend'] = array_values(array_unique($resultaat['onbekend']));
antwoord(200, $resultaat);
