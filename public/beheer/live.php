<?php
require __DIR__ . '/../../src/bootstrap.php';

$beheerder = beheerder_vereist();

// Live-overzicht op basis van de GPS-trackers, in twee niveaus:
//   /beheer/live.php        alle vestigingen: waar is een alarm of storing?
//   /beheer/live.php?v=ID   één vestiging: de fietsen, alarmen in rood; klik door naar /beheer/fiets.php
// Kleuren: groen = vrij, blauw = verhuurd, geel = huurder te vroeg/te laat, rood = mogelijke diefstal,
// oranje = reparatie, paars = transport, grijs = geen tracker.

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_controleren();
    if (($_POST['actie'] ?? '') === 'afhandelen') {
        $ok = alarm_afhandelen((int) ($_POST['id'] ?? 0), (int) $beheerder['id'], (string) ($_POST['notitie'] ?? ''));
        flash($ok ? 'Alarm afgehandeld.' : 'Dit alarm was al afgehandeld.', $ok ? 'ok' : 'info');
    }
    $terug = (int) ($_POST['v'] ?? 0);
    redirect('/beheer/live.php' . ($terug ? '?v=' . $terug : ''));
}

const STATUS_LABEL = [
    'alarm' => 'Alarm', 'vrij' => 'Vrij', 'verhuurd' => 'Verhuurd', 'transport' => 'Transport',
    'onderhoud' => 'Reparatie', 'geen_tracker' => 'Geen tracker',
];
// Volgorde in de lijst van een vestiging: wat aandacht vraagt bovenaan.
const STATUS_VOLGORDE = ['alarm' => 0, 'geen_tracker' => 1, 'onderhoud' => 2, 'transport' => 3, 'vrij' => 4, 'verhuurd' => 5];

$vloot = vloot();
$locs = locaties_gps();
$v = (int) ($_GET['v'] ?? 0);
if ($v && !isset($locs[$v])) {
    redirect('/beheer/live.php');
}
$tellers = array_fill_keys(array_keys(STATUS_LABEL), 0);
foreach ($vloot as $f) { $tellers[$f['status']]++; }

/** Fietsgegevens voor de kaart (zonder huurdersgegevens: die staan op de fietspagina). */
function kaartfiets(array $f): array
{
    return [
        'id' => (int) $f['id'], 'nummer' => $f['nummer'], 'maat' => $f['maat'], 'lat' => (float) $f['pos_lat'], 'lon' => (float) $f['pos_lon'],
        'status' => $f['status'], 'kleur' => $f['alarm_kleur'], 'tekst' => $f['status_tekst'], 'gezien' => geleden($f['pos_tijd']),
        'batterij' => $f['pos_batterij'] !== null ? (int) $f['pos_batterij'] : null,
        'afstand' => $f['afstand'] !== null && !$f['verhuur'] ? afstand_tekst($f['afstand']) . ' van de vestiging' : null,
    ];
}
function kaartvestiging(array $l, array $extra = []): array
{
    return ['id' => (int) $l['id'], 'naam' => $l['naam'], 'lat' => (float) $l['lat'], 'lon' => (float) $l['lon'], 'straal' => (int) $l['straal_m']] + $extra;
}

function zoekbalk(): void
{ ?>
  <form method="get" action="/beheer/fiets.php" class="zoekfiets" role="search">
    <label class="vh" for="zoek-fiets">Zoek fiets</label>
    <input id="zoek-fiets" name="q" placeholder="Fietsnummer of tracker-ID" autocomplete="off" required>
    <button class="knop klein" type="submit">Zoek fiets</button>
  </form>
<?php }

function alarmtabel(array $alarmen, int $v): void
{ ?>
  <div class="tabel">
    <table class="alarmtabel">
      <thead><tr><th>Fiets</th><th>Duiding</th><th>Vestiging</th><th>Sinds</th><th>Afstand</th><th>Afhandelen</th></tr></thead>
      <tbody>
      <?php foreach ($alarmen as $a): ?>
        <tr>
          <td><a href="/beheer/fiets.php?id=<?= (int) $a['fiets_id'] ?>"><strong><?= e($a['nummer']) ?></strong></a></td>
          <td><span class="duiding d-<?= e($a['duiding']['soort']) ?>"><?= e($a['duiding']['label']) ?></span></td>
          <td><a href="/beheer/live.php?v=<?= (int) $a['locatie_id'] ?>"><?= e($a['vestiging'] ?? '?') ?></a></td>
          <td><?= e((new DateTimeImmutable($a['begin']))->format('d-m H:i')) ?><br><small>laatste positie <?= e(geleden($a['laatste_positie'])) ?></small></td>
          <td><?= afstand_tekst((int) $a['afstand_m']) ?><?= $a['max_afstand_m'] > $a['afstand_m'] ? '<br><small>max ' . afstand_tekst((int) $a['max_afstand_m']) . '</small>' : '' ?></td>
          <td>
            <form method="post" class="afhandelen"><?= csrf_veld() ?>
              <input type="hidden" name="actie" value="afhandelen"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><input type="hidden" name="v" value="<?= $v ?>">
              <input name="notitie" maxlength="500" placeholder="Notitie" aria-label="Notitie bij alarm <?= e($a['nummer']) ?>">
              <button class="knop klein" type="submit">Afgehandeld</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php }

// =====================================================================
// Niveau 2: één vestiging
// =====================================================================
if ($v) {
    $loc = $locs[$v];
    $hier = array_filter($vloot, fn ($f) => (int) $f['locatie_id'] === $v);
    $filter = isset(STATUS_LABEL[$_GET['status'] ?? '']) ? $_GET['status'] : '';
    $teller = array_fill_keys(array_keys(STATUS_LABEL), 0);
    foreach ($hier as $f) { $teller[$f['status']]++; }
    $lijst = $filter ? array_filter($hier, fn ($f) => $f['status'] === $filter) : $hier;
    uasort($lijst, fn ($a, $b) => [STATUS_VOLGORDE[$a['status']], !$a['stil'], $a['nummer']] <=> [STATUS_VOLGORDE[$b['status']], !$b['stil'], $b['nummer']]);
    $alarmen = open_alarmen($v);

    // Vandaag en morgen ophalen, gisteren en vandaag terugbrengen op deze vestiging.
    $st = db()->prepare(
        "SELECT r.id, r.huurder_naam, r.afhaal_datum, r.terugbreng_datum, r.afhaal_locatie_id, r.terugbreng_locatie_id, r.opgehaald_op, f.nummer, f.id AS fiets_id
           FROM reserveringen r JOIN fietsen f ON f.id = r.fiets_id
          WHERE (r.afhaal_locatie_id = ? AND r.afhaal_datum BETWEEN CURDATE() AND CURDATE() + INTERVAL 1 DAY)
             OR (r.terugbreng_locatie_id = ? AND r.terugbreng_datum BETWEEN CURDATE() - INTERVAL 1 DAY AND CURDATE())
          ORDER BY f.nummer"
    );
    $st->execute([$v, $v]);
    $planning = ['ophalen' => [], 'terug' => []];
    foreach ($st as $r) {
        if ((int) $r['afhaal_locatie_id'] === $v && $r['afhaal_datum'] >= date('Y-m-d')) { $planning['ophalen'][] = $r; }
        if ((int) $r['terugbreng_locatie_id'] === $v && $r['terugbreng_datum'] <= date('Y-m-d')) { $planning['terug'][] = $r; }
    }

    // Op de kaart: fietsen die hier horen en niet verhuurd zijn (de positie van huurders tonen we hier niet).
    $kaartData = [
        'modus' => 'vestiging',
        'vestigingen' => $loc['lat'] !== null ? [kaartvestiging($loc)] : [],
        'fietsen' => array_values(array_map('kaartfiets', array_filter($hier, fn ($f) => $f['pos_lat'] !== null && $f['status'] !== 'verhuurd'))),
    ];

    beheer_kop($loc['naam'] . ' · Live', 'live', 'live');
    ?>
    <nav class="kruimel" aria-label="Kruimelpad"><a href="/beheer/live.php">Alle vestigingen</a> › <span><?= e($loc['naam']) ?></span></nav>
    <div class="balk-kop">
      <h1><?= e($loc['naam']) ?> <small><?= count($hier) ?> fietsen · bijgewerkt <?= date('H:i:s') ?></small></h1>
      <?php zoekbalk(); ?>
    </div>
    <?php if ($loc['lat'] === null): ?>
      <p class="melding fout">Deze vestiging heeft nog geen coördinaten en wordt dus niet bewaakt. <a href="/beheer/vestigingen.php?id=<?= $v ?>">Coördinaten invullen</a></p>
    <?php endif; ?>

    <?php if ($alarmen): ?>
      <section class="alarmen" aria-labelledby="alarm-kop">
        <h2 id="alarm-kop">Alarm op deze vestiging (<?= count($alarmen) ?>)</h2>
        <?php alarmtabel($alarmen, $v); ?>
      </section>
    <?php endif; ?>

    <ul class="vl-tellers filters" aria-label="Filter op status">
      <li><a href="?v=<?= $v ?>" <?= $filter === '' ? 'aria-current="true"' : '' ?>>Alle <strong><?= count($hier) ?></strong></a></li>
      <?php foreach ($teller as $s => $n): if (!$n) { continue; } ?>
        <li class="vl-<?= $s ?>"><a href="?v=<?= $v ?>&amp;status=<?= $s ?>" <?= $filter === $s ? 'aria-current="true"' : '' ?>><span class="vl-stip"></span><?= STATUS_LABEL[$s] ?> <strong><?= $n ?></strong></a></li>
      <?php endforeach; ?>
    </ul>

    <div class="vestiging-indeling">
      <section aria-labelledby="fietsen-kop">
        <h2 id="fietsen-kop" class="vh">Fietsen</h2>
        <div class="vl-tegels groot">
          <?php foreach ($lijst as $f): ?>
            <a class="vl-tegel vl-<?= $f['status'] ?><?= $f['alarm_kleur'] === 'geel' ? ' geel' : '' ?><?= $f['stil'] ? ' stil' : '' ?>" href="/beheer/fiets.php?id=<?= (int) $f['id'] ?>">
              <strong><?= e($f['nummer']) ?></strong>
              <span><?= e($f['status'] === 'alarm' ? ($f['alarm_kleur'] === 'rood' ? 'Diefstal?' : 'Te vroeg/laat') : STATUS_LABEL[$f['status']]) ?></span>
              <small><?php
                if ($f['status'] === 'alarm' && $f['afstand'] !== null) { echo e(afstand_tekst($f['afstand'])) . ' weg'; }
                elseif ($f['verhuur']) { echo 't/m ' . e(datum($f['verhuur']['terugbreng_datum'])); }
                elseif ($f['stil']) { echo 'geen signaal'; }
                elseif ($f['tracker_id'] !== null) { echo e(geleden($f['pos_tijd'])); }
                else { echo '–'; }
                if ($f['pos_batterij'] !== null && $f['pos_batterij'] < BATTERIJ_LAAG) { echo ' · batt. ' . (int) $f['pos_batterij'] . '%'; } ?></small>
            </a>
          <?php endforeach; ?>
          <?php if (!$lijst): ?><p class="klein">Geen fietsen<?= $filter ? ' met deze status' : '' ?>.</p><?php endif; ?>
        </div>
        <p class="legenda klein">Klik op een fiets voor de details, de huurders en de route. Gestreept = al een tijd geen signaal van de tracker.
          Verhuurde fietsen staan bij de vestiging waar ze zijn opgehaald.</p>
      </section>
      <aside>
        <div id="vloot-kaart" class="vloot-kaart" data-tegels="<?= e($config['tegel_url']) ?>" role="img" aria-label="Kaart van vestiging <?= e($loc['naam']) ?> met de fietsen die er staan"></div>
        <script type="application/json" id="vlootdata"><?= json_encode($kaartData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
        <p class="klein">Kaart: OpenStreetMap. Stippellijn = bewaakte straal (<?= (int) $loc['straal_m'] ?> m).</p>

        <h3>Ophalen vandaag en morgen <small><?= count($planning['ophalen']) ?></small></h3>
        <?php if (!$planning['ophalen']): ?><p class="klein">Niets gepland.</p><?php else: ?>
          <ul class="planning"><?php foreach ($planning['ophalen'] as $r): ?>
            <li><a href="/beheer/fiets.php?id=<?= (int) $r['fiets_id'] ?>"><?= e($r['nummer']) ?></a> · <?= e($r['huurder_naam']) ?>
              <small><?= $r['afhaal_datum'] === date('Y-m-d') ? 'vandaag' : 'morgen' ?><?= $r['opgehaald_op'] ? ', opgehaald' : '' ?></small></li>
          <?php endforeach; ?></ul>
        <?php endif; ?>
        <h3>Terugbrengen gisteren en vandaag <small><?= count($planning['terug']) ?></small></h3>
        <?php if (!$planning['terug']): ?><p class="klein">Niets gepland.</p><?php else: ?>
          <ul class="planning"><?php foreach ($planning['terug'] as $r): ?>
            <li><a href="/beheer/fiets.php?id=<?= (int) $r['fiets_id'] ?>"><?= e($r['nummer']) ?></a> · <?= e($r['huurder_naam']) ?>
              <small><?= $r['terugbreng_datum'] === date('Y-m-d') ? 'vandaag' : 'gisteren' ?></small></li>
          <?php endforeach; ?></ul>
        <?php endif; ?>
      </aside>
    </div>
    <?php
    beheer_voet();
    exit;
}

// =====================================================================
// Niveau 1: alle vestigingen
// =====================================================================
$overzicht = vestigingen_overzicht($vloot);
$alarmen = open_alarmen();
$alarmFietsen = array_filter($vloot, fn ($f) => $f['status'] === 'alarm' && $f['pos_lat'] !== null);
$afgehandeld = db()->query(
    "SELECT a.begin, a.afgehandeld_op, a.max_afstand_m, a.notitie, a.fiets_id, f.nummer, l.naam AS vestiging, g.naam AS door
       FROM alarmen a JOIN fietsen f ON f.id = a.fiets_id LEFT JOIN locaties l ON l.id = a.locatie_id
       LEFT JOIN gebruikers g ON g.id = a.afgehandeld_door WHERE a.status = 'afgehandeld' ORDER BY a.afgehandeld_op DESC LIMIT 5"
)->fetchAll();

$kaartData = [
    'modus' => 'overzicht',
    'vestigingen' => array_values(array_map(fn ($l) => kaartvestiging($l, ['alarm' => $l['alarm'], 'rood' => $l['alarm_rood'], 'stil' => $l['stil'], 'vrij' => $l['vrij'], 'totaal' => $l['totaal']]),
        array_filter($overzicht, fn ($l) => $l['lat'] !== null))),
    'fietsen' => array_values(array_map('kaartfiets', $alarmFietsen)),
];

beheer_kop('Live', 'live', 'live');
?>
<div class="balk-kop">
  <h1>Live <small><?= count($vloot) ?> fietsen op <?= count($locs) ?> vestigingen · bijgewerkt <?= date('H:i:s') ?></small></h1>
  <?php zoekbalk(); ?>
</div>

<?php if ($config['tracker_token'] === ''): ?>
  <p class="melding info">Het ontvangen van GPS-posities staat nog uit: er is geen <code>tracker_token</code> ingesteld in de config op de server (zie README).</p>
<?php endif; ?>

<?php if ($alarmen): ?>
  <section class="alarmen" aria-labelledby="alarm-kop">
    <h2 id="alarm-kop">Open alarmen (<?= count($alarmen) ?>)</h2>
    <?php alarmtabel($alarmen, 0); ?>
  </section>
<?php endif; ?>

<ul class="vl-tellers" aria-label="Aantallen per status">
  <?php foreach ($tellers as $st => $n): ?>
    <li class="vl-<?= $st ?>"><span class="vl-stip"></span><?= STATUS_LABEL[$st] ?> <strong><?= $n ?></strong></li>
  <?php endforeach; ?>
</ul>

<div class="overzicht-indeling">
  <section aria-labelledby="vest-kop">
    <h2 id="vest-kop">Vestigingen <small>klik voor de fietsen</small></h2>
    <div class="vest-raster">
      <?php foreach ($overzicht as $l):
          $klasse = $l['alarm_rood'] ? 'v-alarm' : ($l['alarm'] ? 'v-geel' : ($l['stil'] || $l['lat'] === null ? 'v-let-op' : 'v-ok')); ?>
        <a class="vest-tegel <?= $klasse ?>" href="?v=<?= (int) $l['id'] ?>">
          <span class="vest-naam"><?= e($l['naam']) ?></span>
          <span class="vest-status"><?php
            if ($l['alarm']) { echo implode(', ', array_filter([$l['alarm_rood'] ? $l['alarm_rood'] . ' mogelijke diefstal' : '', $l['alarm_geel'] ? $l['alarm_geel'] . ' te vroeg/laat' : ''])); }
            elseif ($l['lat'] === null) { echo 'Niet bewaakt'; }
            elseif ($l['stil']) { echo $l['stil'] . ' zonder signaal'; }
            else { echo 'In orde'; } ?></span>
          <span class="vest-cijfers">
            <span title="Vrij"><span class="vl-stip s-vrij"></span><?= $l['vrij'] ?></span>
            <span title="Verhuurd"><span class="vl-stip s-verhuurd"></span><?= $l['verhuurd'] ?></span>
            <?php if ($l['onderhoud']): ?><span title="Reparatie"><span class="vl-stip s-reparatie"></span><?= $l['onderhoud'] ?></span><?php endif; ?>
            <?php if ($l['geen_tracker']): ?><span title="Geen tracker"><span class="vl-stip s-grijs"></span><?= $l['geen_tracker'] ?></span><?php endif; ?>
            <?php if ($l['transport']): ?><span title="Transport"><span class="vl-stip s-transport"></span><?= $l['transport'] ?></span><?php endif; ?>
            <?php if ($l['batterij']): ?><span title="Batterij bijna leeg">batt. <?= $l['batterij'] ?></span><?php endif; ?>
          </span>
        </a>
      <?php endforeach; ?>
    </div>
  </section>
  <aside>
    <div id="vloot-kaart" class="vloot-kaart" data-tegels="<?= e($config['tegel_url']) ?>" role="img" aria-label="Kaart met alle vestigingen; rood = alarm"></div>
    <script type="application/json" id="vlootdata"><?= json_encode($kaartData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
    <p class="klein">Klik op een vestiging op de kaart om in te zoomen. Rood = mogelijke diefstal, geel = huurder te vroeg of te laat. Kaart: OpenStreetMap.</p>
  </aside>
</div>

<?php if ($afgehandeld): ?>
  <h2>Laatst afgehandeld</h2>
  <div class="tabel"><table class="smal"><thead><tr><th>Fiets</th><th>Vestiging</th><th>Sinds</th><th>Max.</th><th>Afgehandeld</th><th>Notitie</th></tr></thead><tbody>
    <?php foreach ($afgehandeld as $a): ?>
      <tr><td><a href="/beheer/fiets.php?id=<?= (int) $a['fiets_id'] ?>"><?= e($a['nummer']) ?></a></td><td><?= e($a['vestiging'] ?? '?') ?></td>
        <td><?= e((new DateTimeImmutable($a['begin']))->format('d-m H:i')) ?></td><td><?= afstand_tekst((int) $a['max_afstand_m']) ?></td>
        <td><?= e((new DateTimeImmutable($a['afgehandeld_op']))->format('d-m H:i')) ?> <small><?= e($a['door'] ?? '') ?></small></td>
        <td><?= e($a['notitie'] ?? '') ?></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
<?php beheer_voet();
