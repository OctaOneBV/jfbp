<?php
require __DIR__ . '/../../src/bootstrap.php';

$beheerder = beheerder_vereist();

// Live-overzicht van alle fietsen op basis van de GPS-trackers.
//  rood   = alarm: niet verhuurd en buiten de straal van de vestiging
//  groen  = vrij voor verhuur, staat op de vestiging
//  blauw  = verhuurd (onderweg of nog op te halen)
//  paars  = transport door eigen personeel (verplaatsing vandaag)
//  grijs  = onderhoud of geen tracker gekoppeld

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_controleren();
    $actie = (string) ($_POST['actie'] ?? '');
    if ($actie === 'afhandelen') {
        $notitie = mb_substr(trim((string) ($_POST['notitie'] ?? '')), 0, 500);
        $st = db()->prepare("UPDATE alarmen SET status = 'afgehandeld', afgehandeld_door = ?, afgehandeld_op = NOW(), notitie = ? WHERE id = ? AND status = 'open'");
        $st->execute([$beheerder['id'], $notitie !== '' ? $notitie : null, (int) ($_POST['id'] ?? 0)]);
        flash($st->rowCount() ? 'Alarm afgehandeld.' : 'Dit alarm was al afgehandeld.', $st->rowCount() ? 'ok' : 'info');
    } elseif ($actie === 'vestiging') {
        $lat = str_replace(',', '.', trim((string) ($_POST['lat'] ?? '')));
        $lon = str_replace(',', '.', trim((string) ($_POST['lon'] ?? '')));
        $straal = (int) ($_POST['straal'] ?? 0);
        $leeg = $lat === '' && $lon === '';
        if (!$leeg && (!is_numeric($lat) || !is_numeric($lon) || abs((float) $lat) > 90 || abs((float) $lon) > 180)) {
            flash('Vul geldige coördinaten in, bijvoorbeeld 52.370216 en 4.895168.', 'fout');
        } elseif ($straal < 25 || $straal > 5000) {
            flash('Kies een straal tussen 25 en 5000 meter.', 'fout');
        } else {
            db()->prepare('UPDATE locaties SET lat = ?, lon = ?, straal_m = ? WHERE id = ?')
                ->execute([$leeg ? null : round((float) $lat, 6), $leeg ? null : round((float) $lon, 6), $straal, (int) ($_POST['id'] ?? 0)]);
            flash('Vestiging opgeslagen.');
        }
    }
    redirect('/beheer/live.php');
}

$vloot = vloot();
$locs = locaties_gps();
$tellers = array_fill_keys(['alarm', 'vrij', 'verhuurd', 'transport', 'onderhoud', 'geen_tracker'], 0);
$perGroep = [];
foreach ($vloot as $f) {
    $tellers[$f['status']]++;
    $groep = $f['status'] === 'verhuurd' ? 'onderweg' : (int) $f['locatie_id'];
    $perGroep[$groep][] = $f;
}
$alarmen = db()->query(
    "SELECT a.*, f.nummer, l.naam AS vestiging FROM alarmen a JOIN fietsen f ON f.id = a.fiets_id
       LEFT JOIN locaties l ON l.id = a.locatie_id WHERE a.status = 'open' ORDER BY a.begin DESC"
)->fetchAll();
$afgehandeld = db()->query(
    "SELECT a.begin, a.afgehandeld_op, a.max_afstand_m, a.notitie, f.nummer, l.naam AS vestiging, g.naam AS door
       FROM alarmen a JOIN fietsen f ON f.id = a.fiets_id LEFT JOIN locaties l ON l.id = a.locatie_id
       LEFT JOIN gebruikers g ON g.id = a.afgehandeld_door WHERE a.status = 'afgehandeld' ORDER BY a.afgehandeld_op DESC LIMIT 10"
)->fetchAll();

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

// Gegevens voor de kaart (als JSON in de pagina, geen inline JavaScript i.v.m. de CSP).
$kaartData = [
    'vestigingen' => array_values(array_map(fn ($l) => ['naam' => $l['naam'], 'lat' => (float) $l['lat'], 'lon' => (float) $l['lon'], 'straal' => (int) $l['straal_m']],
        array_filter($locs, fn ($l) => $l['lat'] !== null))),
    'fietsen' => array_values(array_map(fn ($f) => [
        'nummer' => $f['nummer'], 'maat' => $f['maat'], 'lat' => (float) $f['pos_lat'], 'lon' => (float) $f['pos_lon'],
        'status' => $f['status'], 'tekst' => $f['status_tekst'], 'gezien' => geleden($f['pos_tijd']),
        'batterij' => $f['pos_batterij'] !== null ? (int) $f['pos_batterij'] : null,
        'afstand' => $f['afstand'] !== null && !$f['verhuur'] ? afstand_tekst($f['afstand']) . ' van de vestiging' : null,
        // Huurder: alleen wat nodig is om de fiets te kunnen plaatsen; de rest staat op de huurderspagina.
        'huur' => $f['verhuur'] ? [
            'naam' => $f['verhuur']['huurder_naam'],
            'periode' => datum($f['verhuur']['afhaal_datum']) . ' t/m ' . datum($f['verhuur']['terugbreng_datum']),
            'terug' => $locs[(int) $f['verhuur']['terugbreng_locatie_id']]['naam'] ?? '',
            'link' => '/beheer/huurders.php?id=' . (int) $f['verhuur']['id'],
        ] : null,
    ], array_filter($vloot, fn ($f) => $f['pos_lat'] !== null))),
];

const STATUS_LABEL = [
    'alarm' => 'Alarm', 'vrij' => 'Vrij', 'verhuurd' => 'Verhuurd', 'transport' => 'Transport',
    'onderhoud' => 'Onderhoud', 'geen_tracker' => 'Geen tracker',
];

beheer_kop('Live', 'live', 'live');
?>
<div class="balk-kop">
  <h1>Live <small>bijgewerkt <?= date('H:i:s') ?> · ververst elke 30 seconden</small></h1>
</div>

<?php if ($config['tracker_token'] === ''): ?>
  <p class="melding info">Het ontvangen van GPS-posities staat nog uit: er is geen <code>tracker_token</code> ingesteld in de config op de server (zie README).</p>
<?php endif; ?>

<?php if ($alarmen): ?>
  <section class="alarmen" aria-labelledby="alarm-kop">
    <h2 id="alarm-kop">Open alarmen (<?= count($alarmen) ?>)</h2>
    <div class="tabel">
      <table>
        <thead><tr><th>Fiets</th><th>Hoort in</th><th>Sinds</th><th>Afstand nu</th><th>Laatste positie</th><th>Afhandelen</th></tr></thead>
        <tbody>
        <?php foreach ($alarmen as $a): ?>
          <tr>
            <td><strong><?= e($a['nummer']) ?></strong></td>
            <td><?= e($a['vestiging'] ?? '?') ?></td>
            <td><?= e((new DateTimeImmutable($a['begin']))->format('d-m H:i')) ?></td>
            <td><?= afstand_tekst((int) $a['afstand_m']) ?><?= $a['max_afstand_m'] > $a['afstand_m'] ? ' <small>(max ' . afstand_tekst((int) $a['max_afstand_m']) . ')</small>' : '' ?></td>
            <td><a href="<?= e(kaartlink($a['lat'], $a['lon'])) ?>" target="_blank" rel="noopener noreferrer">Op kaart</a> <small><?= e(geleden($a['laatste_positie'])) ?></small></td>
            <td>
              <form method="post" class="afhandelen"><?= csrf_veld() ?>
                <input type="hidden" name="actie" value="afhandelen"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                <input name="notitie" maxlength="500" placeholder="Notitie (bijv. teruggezet, aangifte)" aria-label="Notitie bij alarm <?= e($a['nummer']) ?>">
                <button class="knop klein" type="submit">Afgehandeld</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
<?php endif; ?>

<ul class="vl-tellers" aria-label="Aantallen per status">
  <?php foreach ($tellers as $st => $n): ?>
    <li class="vl-<?= $st ?>"><span class="vl-stip"></span><?= STATUS_LABEL[$st] ?> <strong><?= $n ?></strong></li>
  <?php endforeach; ?>
</ul>

<div class="vl-raster">
  <?php foreach (array_merge(array_keys($locs), ['onderweg']) as $groep):
      $lijst = $perGroep[$groep] ?? [];
      if ($groep === 'onderweg' && !$lijst) { continue; } ?>
    <section class="vl-groep">
      <h3><?= $groep === 'onderweg' ? 'Verhuurd' : e($locs[$groep]['naam']) ?> <small><?= count($lijst) ?></small>
        <?php if ($groep !== 'onderweg' && $locs[$groep]['lat'] === null): ?><small class="let-op">· geen coördinaten, niet bewaakt</small><?php endif; ?></h3>
      <div class="vl-tegels">
        <?php foreach ($lijst as $f):
            $info = $f['status_tekst'];
            if ($f['tracker_id'] !== null) {
                $info .= "\nPositie: " . geleden($f['pos_tijd']);
                if ($f['afstand'] !== null && !$f['verhuur']) { $info .= ', ' . afstand_tekst($f['afstand']) . ' van de vestiging'; }
                if ($f['pos_batterij'] !== null) { $info .= "\nBatterij: " . $f['pos_batterij'] . '%'; }
            }
            if ($f['verhuur']) { $info .= "\n" . $f['verhuur']['huurder_naam'] . ', t/m ' . datum($f['verhuur']['terugbreng_datum']); } ?>
          <a class="vl-tegel vl-<?= $f['status'] ?><?= $f['stil'] ? ' stil' : '' ?>"
             href="<?= $f['verhuur'] ? '/beheer/huurders.php?id=' . (int) $f['verhuur']['id'] : ($f['pos_lat'] !== null ? e(kaartlink($f['pos_lat'], $f['pos_lon'])) : '/beheer/fietsen.php') ?>"
             <?= !$f['verhuur'] && $f['pos_lat'] !== null ? 'target="_blank" rel="noopener noreferrer"' : '' ?>
             title="<?= e($f['nummer'] . ': ' . $info) ?>">
            <strong><?= e($f['nummer']) ?></strong>
            <span><?= e(STATUS_LABEL[$f['status']]) ?></span>
            <small><?= $f['stil'] ? 'geen signaal' : ($f['tracker_id'] !== null ? e(geleden($f['pos_tijd'])) : '–') ?><?= $f['pos_batterij'] !== null && $f['pos_batterij'] < 20 ? ' · batt. ' . (int) $f['pos_batterij'] . '%' : '' ?></small>
          </a>
        <?php endforeach; ?>
        <?php if (!$lijst): ?><p class="klein">Geen fietsen.</p><?php endif; ?>
      </div>
    </section>
  <?php endforeach; ?>
</div>

<h2>Kaart</h2>
<p class="klein">Klik op een stip voor de gegevens van de fiets en, bij verhuur, de huurder. Kaart: OpenStreetMap.</p>
<div id="vloot-kaart" class="vloot-kaart" data-tegels="<?= e($config['tegel_url']) ?>" role="img" aria-label="Kaart met de laatst bekende positie van de fietsen"></div>
<script type="application/json" id="vlootdata"><?= json_encode($kaartData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<?php if (!$kaartData['fietsen']): ?><p class="klein">Nog geen posities ontvangen.</p><?php endif; ?>

<div class="twee-kolommen">
  <section>
    <h2>Vestigingen bewaken</h2>
    <p class="klein">Een niet-verhuurde fiets die verder dan de straal van zijn vestiging komt, geeft een alarm.
      Zoek de coördinaten op via <a href="https://www.openstreetmap.org" target="_blank" rel="noopener noreferrer">openstreetmap.org</a> (rechtsklik → "Toon adres").</p>
    <div class="tabel">
      <table class="smal">
        <thead><tr><th>Vestiging</th><th>Breedte (lat)</th><th>Lengte (lon)</th><th>Straal (m)</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($locs as $l): $fid = 'v' . (int) $l['id']; ?>
          <tr>
            <td><?= e($l['naam']) ?></td>
            <td><input form="<?= $fid ?>" name="lat" value="<?= e($l['lat']) ?>" inputmode="decimal" size="10" aria-label="Breedtegraad <?= e($l['naam']) ?>"></td>
            <td><input form="<?= $fid ?>" name="lon" value="<?= e($l['lon']) ?>" inputmode="decimal" size="10" aria-label="Lengtegraad <?= e($l['naam']) ?>"></td>
            <td><input form="<?= $fid ?>" name="straal" value="<?= (int) $l['straal_m'] ?>" inputmode="numeric" size="5" aria-label="Straal <?= e($l['naam']) ?>"></td>
            <td><form method="post" id="<?= $fid ?>" class="inline"><?= csrf_veld() ?><input type="hidden" name="actie" value="vestiging"><input type="hidden" name="id" value="<?= (int) $l['id'] ?>"><button class="link">Opslaan</button></form></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
  <section>
    <h2>Laatst afgehandelde alarmen</h2>
    <?php if (!$afgehandeld): ?><p class="klein">Nog geen alarmen afgehandeld.</p><?php else: ?>
    <div class="tabel"><table class="smal"><thead><tr><th>Fiets</th><th>Vestiging</th><th>Sinds</th><th>Max.</th><th>Afgehandeld</th><th>Notitie</th></tr></thead><tbody>
      <?php foreach ($afgehandeld as $a): ?>
        <tr><td><?= e($a['nummer']) ?></td><td><?= e($a['vestiging'] ?? '?') ?></td>
          <td><?= e((new DateTimeImmutable($a['begin']))->format('d-m H:i')) ?></td><td><?= afstand_tekst((int) $a['max_afstand_m']) ?></td>
          <td><?= e((new DateTimeImmutable($a['afgehandeld_op']))->format('d-m H:i')) ?> <small><?= e($a['door'] ?? '') ?></small></td>
          <td><?= e($a['notitie'] ?? '') ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
  </section>
</div>
<?php beheer_voet();
