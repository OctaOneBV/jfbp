<?php
require __DIR__ . '/../../src/bootstrap.php';

$beheerder = beheerder_vereist();

// Detail van één fiets: status, alarm met duiding, huurders ervoor en erna, spoor op de kaart, reserveringen.
//   /beheer/fiets.php?id=ID     of     /beheer/fiets.php?q=M-012  (zoeken op fietsnummer of tracker-ID)

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_controleren();
    $id = (int) ($_POST['fiets'] ?? 0);
    if (($_POST['actie'] ?? '') === 'afhandelen') {
        $ok = alarm_afhandelen((int) ($_POST['id'] ?? 0), (int) $beheerder['id'], (string) ($_POST['notitie'] ?? ''));
        flash($ok ? 'Alarm afgehandeld.' : 'Dit alarm was al afgehandeld.', $ok ? 'ok' : 'info');
    }
    redirect('/beheer/fiets.php?id=' . $id);
}

// ---------- zoeken ----------
if (!isset($_GET['id'])) {
    $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 64);
    $treffers = [];
    if ($q !== '') {
        $st = db()->prepare('SELECT id FROM fietsen WHERE nummer = ? OR tracker_id = ?');
        $st->execute([$q, $q]);
        if ($id = $st->fetchColumn()) {
            redirect('/beheer/fiets.php?id=' . (int) $id);
        }
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $st = db()->prepare('SELECT f.id, f.nummer, f.maat, f.tracker_id FROM fietsen f JOIN maten m ON m.maat = f.maat
                              WHERE f.nummer LIKE ? OR f.tracker_id LIKE ? ORDER BY m.volgorde, f.nummer LIMIT 50');
        $st->execute([$like, $like]);
        $treffers = $st->fetchAll();
        if (count($treffers) === 1) {
            redirect('/beheer/fiets.php?id=' . (int) $treffers[0]['id']);
        }
    }
    beheer_kop('Fiets zoeken', 'live');
    ?>
    <nav class="kruimel" aria-label="Kruimelpad"><a href="/beheer/live.php">Alle vestigingen</a> › <span>Zoeken</span></nav>
    <h1>Fiets zoeken</h1>
    <form method="get" class="zoekfiets" role="search">
      <label class="vh" for="zoek-fiets">Zoek fiets</label>
      <input id="zoek-fiets" name="q" value="<?= e($q) ?>" placeholder="Fietsnummer of tracker-ID" required autofocus>
      <button class="knop klein" type="submit">Zoek</button>
    </form>
    <?php if ($q !== ''): ?>
      <?php if (!$treffers): ?><p class="lead">Geen fiets gevonden voor “<?= e($q) ?>”.</p><?php else: ?>
        <p><?= count($treffers) ?> fietsen gevonden<?= count($treffers) === 50 ? ' (eerste 50)' : '' ?>:</p>
        <ul class="treffers">
          <?php foreach ($treffers as $t): ?><li><a href="?id=<?= (int) $t['id'] ?>"><strong><?= e($t['nummer']) ?></strong></a> <small>maat <?= e($t['maat']) ?><?= $t['tracker_id'] ? ' · ' . e($t['tracker_id']) : '' ?></small></li><?php endforeach; ?>
        </ul>
      <?php endif; ?>
    <?php endif; ?>
    <?php
    beheer_voet();
    exit;
}

// ---------- detail ----------
$id = (int) $_GET['id'];
$vloot = vloot();
if (!isset($vloot[$id])) {
    http_response_code(404);
    beheer_kop('Niet gevonden', 'live');
    echo '<h1>Fiets niet gevonden</h1><p><a href="/beheer/live.php">Terug naar Live</a></p>';
    beheer_voet();
    exit;
}
$f = $vloot[$id];
$locs = locaties_gps();
$loc = $locs[(int) $f['locatie_id']] ?? null;
$locNaam = array_column($locs, 'naam', 'id');

$alarm = null;
if ($f['alarm']) {
    $alarm = $f['alarm'];
    $alarm['duiding'] = alarm_duiding($id, substr($alarm['begin'], 0, 10));
}

/** Reservering met contactgegevens van het account. */
function reservering_met_contact(?array $r): ?array
{
    if (!$r) { return null; }
    $st = db()->prepare('SELECT g.email, g.telefoon FROM reserveringen r JOIN gebruikers g ON g.id = r.gebruiker_id WHERE r.id = ?');
    $st->execute([$r['id']]);
    return $r + ($st->fetch() ?: ['email' => null, 'telefoon' => null]);
}

// Reserveringen rond vandaag.
$res = function (string $waar, string $volgorde, int $max) use ($id): array {
    $st = db()->prepare("SELECT r.*, g.email, g.telefoon FROM reserveringen r JOIN gebruikers g ON g.id = r.gebruiker_id
                          WHERE r.fiets_id = ? AND $waar ORDER BY $volgorde LIMIT $max");
    $st->execute([$id]);
    return $st->fetchAll();
};
$eerder = $res('r.terugbreng_datum < CURDATE()', 'r.terugbreng_datum DESC', 5);
$nu = $res('CURDATE() BETWEEN r.afhaal_datum AND r.terugbreng_datum', 'r.afhaal_datum', 1);
$later = $res('r.afhaal_datum > CURDATE()', 'r.afhaal_datum', 5);

// Spoor: de posities van de laatste 24 uur. Bij een lopende verhuur zonder alarm tonen we alleen de huidige positie
// (de route van een huurder volgen we niet zonder reden).
$spoor = [];
if ($f['tracker_id'] !== null && ($alarm || !$f['verhuur'])) {
    $st = db()->prepare('SELECT lat, lon, tijd FROM posities WHERE fiets_id = ? AND tijd >= NOW() - INTERVAL 24 HOUR ORDER BY tijd LIMIT 2000');
    $st->execute([$id]);
    foreach ($st as $p) { $spoor[] = [(float) $p['lat'], (float) $p['lon']]; }
}
$historie = db()->prepare(
    "SELECT a.begin, a.status, a.afgehandeld_op, a.max_afstand_m, a.notitie, g.naam AS door FROM alarmen a
       LEFT JOIN gebruikers g ON g.id = a.afgehandeld_door WHERE a.fiets_id = ? ORDER BY a.begin DESC LIMIT 10"
);
$historie->execute([$id]);
$historie = $historie->fetchAll();

$kaartData = [
    'modus' => 'fiets',
    'vestigingen' => $loc && $loc['lat'] !== null ? [['id' => (int) $loc['id'], 'naam' => $loc['naam'], 'lat' => (float) $loc['lat'], 'lon' => (float) $loc['lon'], 'straal' => (int) $loc['straal_m']]] : [],
    'fietsen' => $f['pos_lat'] !== null ? [[
        'id' => $id, 'nummer' => $f['nummer'], 'lat' => (float) $f['pos_lat'], 'lon' => (float) $f['pos_lon'],
        'status' => $f['status'], 'kleur' => $f['alarm_kleur'], 'tekst' => $f['status_tekst'], 'gezien' => geleden($f['pos_tijd']),
    ]] : [],
    'spoor' => $spoor,
];

function contactregel(array $r): string
{
    $delen = ['<a href="/beheer/huurders.php?id=' . (int) $r['id'] . '">' . e($r['huurder_naam']) . '</a>'];
    if (!empty($r['telefoon'])) { $delen[] = '<a href="tel:' . e(preg_replace('/[^0-9+]/', '', $r['telefoon'])) . '">' . e($r['telefoon']) . '</a>'; }
    if (!empty($r['email'])) { $delen[] = '<a href="mailto:' . e($r['email']) . '">' . e($r['email']) . '</a>'; }
    return implode(' · ', $delen);
}
function reserveringsrijen(array $lijst, array $locNaam): void
{
    foreach ($lijst as $r): ?>
      <tr>
        <td><?= datum($r['afhaal_datum']) ?> – <?= datum($r['terugbreng_datum']) ?></td>
        <td><?= e($locNaam[$r['afhaal_locatie_id']] ?? '?') ?> → <?= e($locNaam[$r['terugbreng_locatie_id']] ?? '?') ?></td>
        <td><?= contactregel($r) ?></td>
        <td><?= $r['opgehaald_op'] ? 'opgehaald ' . e((new DateTimeImmutable($r['opgehaald_op']))->format('d-m H:i')) : '–' ?></td>
      </tr>
    <?php endforeach;
}

beheer_kop('Fiets ' . $f['nummer'], 'live', 'live');
?>
<nav class="kruimel" aria-label="Kruimelpad">
  <a href="/beheer/live.php">Alle vestigingen</a> ›
  <?php if ($loc): ?><a href="/beheer/live.php?v=<?= (int) $loc['id'] ?>"><?= e($loc['naam']) ?></a> ›<?php endif; ?>
  <span>Fiets <?= e($f['nummer']) ?></span>
</nav>
<div class="balk-kop">
  <h1>Fiets <?= e($f['nummer']) ?> <span class="statuslabel vl-<?= e($f['status']) ?><?= $f['alarm_kleur'] === 'geel' ? ' geel' : '' ?>"><span class="vl-stip"></span><?= e($f['status_tekst']) ?></span></h1>
  <a class="knop klein secundair" href="/beheer/fietsen.php?q=<?= e(urlencode($f['nummer'])) ?>">Tracker, verplaatsen, reparatie</a>
</div>

<?php if ($alarm): $d = $alarm['duiding']; ?>
  <section class="alarmkader d-<?= e($d['soort']) ?>" aria-labelledby="alarm-kop" role="alert">
    <h2 id="alarm-kop">Alarm: <?= e($d['label']) ?></h2>
    <p><?= e($d['tekst']) ?></p>
    <p class="klein">Verplaatst sinds <?= e((new DateTimeImmutable($alarm['begin']))->format('d-m-Y H:i')) ?> ·
      nu <?= afstand_tekst((int) $alarm['afstand_m']) ?> van <?= e($loc['naam'] ?? 'de vestiging') ?> (max <?= afstand_tekst((int) $alarm['max_afstand_m']) ?>) ·
      laatste positie <?= e(geleden($alarm['laatste_positie'])) ?> ·
      <a href="<?= e(kaartlink($alarm['lat'], $alarm['lon'])) ?>" target="_blank" rel="noopener noreferrer">open in OpenStreetMap</a></p>
    <dl class="rondom">
      <dt>Huur ervoor</dt>
      <dd><?php if ($v = reservering_met_contact($d['vorige'])): ?><?= datum($v['afhaal_datum']) ?> t/m <?= datum($v['terugbreng_datum']) ?> · <?= contactregel($v) ?><?php else: ?>geen<?php endif; ?></dd>
      <dt>Huur erna</dt>
      <dd><?php if ($v = reservering_met_contact($d['volgende'])): ?><?= datum($v['afhaal_datum']) ?> t/m <?= datum($v['terugbreng_datum']) ?> · <?= contactregel($v) ?><?php else: ?>geen<?php endif; ?></dd>
    </dl>
    <form method="post" class="afhandelen"><?= csrf_veld() ?>
      <input type="hidden" name="actie" value="afhandelen"><input type="hidden" name="id" value="<?= (int) $alarm['id'] ?>"><input type="hidden" name="fiets" value="<?= $id ?>">
      <label class="vh" for="notitie">Notitie</label>
      <input id="notitie" name="notitie" maxlength="500" placeholder="Wat is er gebeurd? (bijv. huurder gebeld, fiets terug, aangifte gedaan)">
      <button class="knop" type="submit">Alarm afhandelen</button>
    </form>
  </section>
<?php endif; ?>

<div class="fiets-indeling">
  <div>
    <div class="grid samenvatting">
      <div class="kaart"><h3>Vestiging</h3><p><?= $loc ? '<a href="/beheer/live.php?v=' . (int) $loc['id'] . '">' . e($loc['naam']) . '</a>' : '?' ?></p></div>
      <div class="kaart"><h3>Maat</h3><p><?= e($f['maat']) ?></p></div>
      <div class="kaart"><h3>Laatste positie</h3><p><?= e(geleden($f['pos_tijd'])) ?><?php if ($f['afstand'] !== null && !$f['verhuur']): ?><br><small><?= afstand_tekst($f['afstand']) ?> van de vestiging</small><?php endif; ?><?php if ($f['stil']): ?><br><small class="let-op">geen recent signaal</small><?php endif; ?></p></div>
      <div class="kaart"><h3>Batterij</h3><p><?= $f['pos_batterij'] !== null ? (int) $f['pos_batterij'] . '%' : '–' ?></p></div>
      <div class="kaart"><h3>Tracker</h3><p><?= $f['tracker_id'] !== null ? '<code>' . e($f['tracker_id']) . '</code>' : 'niet gekoppeld' ?></p></div>
    </div>

    <h2>Reserveringen</h2>
    <div class="tabel">
      <table>
        <thead><tr><th>Periode</th><th>Route</th><th>Huurder</th><th>Opgehaald</th></tr></thead>
        <?php if ($later): ?><tbody class="groep"><tr><th colspan="4">Gepland</th></tr><?php reserveringsrijen(array_reverse($later), $locNaam); ?></tbody><?php endif; ?>
        <?php if ($nu): ?><tbody class="groep nu"><tr><th colspan="4">Nu verhuurd</th></tr><?php reserveringsrijen($nu, $locNaam); ?></tbody><?php endif; ?>
        <?php if ($eerder): ?><tbody class="groep"><tr><th colspan="4">Eerder</th></tr><?php reserveringsrijen($eerder, $locNaam); ?></tbody><?php endif; ?>
      </table>
      <?php if (!$later && !$nu && !$eerder): ?><p class="klein">Nog geen reserveringen voor deze fiets.</p><?php endif; ?>
    </div>

    <?php if ($historie): ?>
      <h2>Alarmen van deze fiets</h2>
      <div class="tabel"><table class="smal"><thead><tr><th>Sinds</th><th>Max.</th><th>Status</th><th>Notitie</th></tr></thead><tbody>
        <?php foreach ($historie as $h): ?>
          <tr><td><?= e((new DateTimeImmutable($h['begin']))->format('d-m-Y H:i')) ?></td><td><?= afstand_tekst((int) $h['max_afstand_m']) ?></td>
            <td><?= $h['status'] === 'open' ? '<strong class="let-op">open</strong>' : 'afgehandeld ' . e((new DateTimeImmutable($h['afgehandeld_op']))->format('d-m H:i')) . ' <small>' . e($h['door'] ?? '') . '</small>' ?></td>
            <td><?= e($h['notitie'] ?? '') ?></td></tr>
        <?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
  </div>
  <aside>
    <div id="vloot-kaart" class="vloot-kaart" data-tegels="<?= e($config['tegel_url']) ?>" role="img" aria-label="Kaart met de positie van fiets <?= e($f['nummer']) ?>"></div>
    <script type="application/json" id="vlootdata"><?= json_encode($kaartData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
    <p class="klein"><?php if ($spoor): ?>De lijn is het spoor van de laatste 24 uur.<?php elseif ($f['verhuur']): ?>Verhuurd: alleen de huidige positie, geen route.<?php endif; ?>
      <?php if ($f['pos_lat'] !== null): ?><a href="<?= e(kaartlink($f['pos_lat'], $f['pos_lon'])) ?>" target="_blank" rel="noopener noreferrer">Open in OpenStreetMap</a><?php endif; ?></p>
  </aside>
</div>
<?php beheer_voet();
