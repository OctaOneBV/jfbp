<?php
require __DIR__ . '/../../src/bootstrap.php';

beheerder_vereist();

// Weektijdbalk: per fiets de verhuur van maandag t/m zondag.
$vandaag = new DateTimeImmutable('today');
$maandag = maandag_van(get_datum('week', $vandaag));
$zondag  = $maandag->modify('+6 days');
$dagen   = [];
for ($i = 0; $i < 7; $i++) {
    $dagen[] = $maandag->modify("+$i days");
}

$filter = fietsfilter();
$maatFilter = $filter['maat'];
$alleenVerhuurd = !empty($_GET['verhuurd']);
$alleenAlarm = !empty($_GET['alarm']);
$locNaam = array_column(locaties(), 'naam', 'id');

$st = db()->prepare(
    'SELECT r.id, r.fiets_id, r.huurder_naam, r.afhaal_datum, r.terugbreng_datum, r.opgehaald_op,
            r.afhaal_locatie_id, r.terugbreng_locatie_id, g.email
       FROM reserveringen r JOIN gebruikers g ON g.id = r.gebruiker_id
      WHERE r.afhaal_datum <= ? AND r.terugbreng_datum >= ?
      ORDER BY r.afhaal_datum'
);
$st->execute([$zondag->format('Y-m-d'), $maandag->format('Y-m-d')]);
$perFiets = [];
foreach ($st as $r) {
    $perFiets[(int) $r['fiets_id']][] = $r;
}

// Alarmen in deze week: van het begin tot de laatste positie buiten de vestiging.
// Geel = huurder te vroeg of te laat (huur vlak ervoor of erna), rood = mogelijke diefstal (geen huur in de buurt).
$st = db()->prepare(
    'SELECT a.id, a.fiets_id, a.begin, a.laatste_positie, a.status, a.max_afstand_m, a.notitie
       FROM alarmen a WHERE DATE(a.begin) <= ? AND DATE(a.laatste_positie) >= ? ORDER BY a.begin'
);
$st->execute([$zondag->format('Y-m-d'), $maandag->format('Y-m-d')]);
$alarmPerFiets = [];
foreach ($st as $a) {
    $a['duiding'] = alarm_duiding((int) $a['fiets_id'], substr($a['begin'], 0, 10));
    $alarmPerFiets[(int) $a['fiets_id']][] = $a;
}

$fietsen = fietsen_op_dag($maandag->format('Y-m-d'));
$fietsen = array_filter($fietsen, fn ($f) => fietsfilter_past($filter, $f)
                                         && (!$alleenVerhuurd || isset($perFiets[(int) $f['id']]))
                                         && (!$alleenAlarm || isset($alarmPerFiets[(int) $f['id']])));

// Fietsen waar mogelijk iets mee aan de hand is bovenaan: eerst open alarmen (rood, dan geel),
// dan afgehandelde alarmen van deze week (rood, dan geel), daarna de rest in de gewone volgorde.
function alarm_rang(array $alarmen): int
{
    $rang = 4;
    foreach ($alarmen as $a) {
        $r = ($a['status'] === 'open' ? 0 : 2) + ($a['duiding']['soort'] === 'diefstal' ? 0 : 1);
        $rang = min($rang, $r);
    }
    return $rang;
}
uasort($fietsen, fn ($a, $b) => alarm_rang($alarmPerFiets[(int) $a['id']] ?? []) <=> alarm_rang($alarmPerFiets[(int) $b['id']] ?? []));
$aantalAlarm = count(array_filter($fietsen, fn ($f) => isset($alarmPerFiets[(int) $f['id']])));

// Vrije fietsen per locatie per dag (onder de tijdbalk).
$vrij = [];
foreach ($dagen as $d) {
    foreach (vrij_per_locatie($d->format('Y-m-d')) as $loc => $perMaat) {
        $vrij[$loc][$d->format('Y-m-d')] = $maatFilter ? $perMaat[$maatFilter] : array_sum($perMaat);
    }
}
$verhuurdPerDag = [];
foreach ($dagen as $d) {
    $dag = $d->format('Y-m-d');
    $verhuurdPerDag[$dag] = 0;
    foreach ($perFiets as $fid => $lijst) {
        if (!isset($fietsen[$fid])) { continue; }
        foreach ($lijst as $r) {
            if ($r['afhaal_datum'] <= $dag && $r['terugbreng_datum'] >= $dag) { $verhuurdPerDag[$dag]++; }
        }
    }
}

function week_link(DateTimeImmutable $maandag, array $extra = []): string
{
    global $filter;
    $q = array_filter(['week' => $maandag->format('Y-m-d'), 'verhuurd' => $_GET['verhuurd'] ?? '', 'alarm' => $_GET['alarm'] ?? ''] + $filter + $extra);
    return '?' . http_build_query($q);
}

beheer_kop('Tijdbalk', 'tijdbalk');
?>
<div class="balk-kop">
  <h1>Week <?= (int) $maandag->format('W') ?> <small><?= datum($maandag->format('Y-m-d')) ?> – <?= datum($zondag->format('Y-m-d')) ?></small></h1>
  <div class="weeknav">
    <a class="knop klein secundair" href="<?= e(week_link($maandag->modify('-7 days'))) ?>" aria-label="Vorige week">‹ Vorige</a>
    <a class="knop klein secundair" href="<?= e(week_link(maandag_van($vandaag))) ?>">Deze week</a>
    <a class="knop klein secundair" href="<?= e(week_link($maandag->modify('+7 days'))) ?>" aria-label="Volgende week">Volgende ›</a>
  </div>
</div>

<form method="get" class="filterbalk">
  <label>Ga naar datum <input type="date" name="week" value="<?= $maandag->format('Y-m-d') ?>"></label>
  <?php fietsfilter_velden($filter); ?>
  <label class="vinkje"><input type="checkbox" name="verhuurd" value="1" <?= $alleenVerhuurd ? 'checked' : '' ?>> Alleen verhuurde fietsen</label>
  <label class="vinkje"><input type="checkbox" name="alarm" value="1" <?= $alleenAlarm ? 'checked' : '' ?>> Alleen fietsen met alarm</label>
  <button class="knop klein" type="submit">Toon</button>
</form>

<div class="tijdbalk-scroll">
  <div class="tijdbalk" role="table" aria-label="Verhuur per fiets in week <?= (int) $maandag->format('W') ?>">
    <div class="tb-rij tb-kop" role="row">
      <div class="tb-fiets" role="columnheader">Fiets</div>
      <?php foreach ($dagen as $d): ?>
        <div class="tb-dag <?= $d == $vandaag ? 'vandaag' : '' ?> <?= (int) $d->format('N') >= 6 ? 'weekend' : '' ?>" role="columnheader">
          <?= DAGNAMEN[(int) $d->format('N')] ?> <strong><?= $d->format('j') ?></strong> <?= MAANDEN[(int) $d->format('n')] ?>
        </div>
      <?php endforeach; ?>
    </div>

    <?php $n = 0; foreach ($fietsen as $f): $n++; ?>
      <div class="tb-rij <?= $f['actief'] ? '' : 'onderhoud' ?><?= isset($alarmPerFiets[(int) $f['id']]) ? ' met-alarm' . (alarm_rang($alarmPerFiets[(int) $f['id']]) % 2 ? ' alarm-geel' : '') : '' ?><?= $n === $aantalAlarm && $n < count($fietsen) ? ' laatste-alarm' : '' ?>" role="row">
        <div class="tb-fiets" role="rowheader">
          <strong><?= e($f['nummer']) ?></strong>
          <small title="<?= e($locNaam[$f['locatie_id']] ?? '?') ?>"><?= e(kort($locNaam[$f['locatie_id']] ?? '?')) ?><?= $f['actief'] ? '' : ' · rep.' ?></small>
        </div>
        <div class="tb-dagen" role="cell">
          <?php foreach ($dagen as $d): ?><span class="tb-vak <?= $d == $vandaag ? 'vandaag' : '' ?> <?= (int) $d->format('N') >= 6 ? 'weekend' : '' ?>"></span><?php endforeach; ?>
          <?php foreach ($perFiets[(int) $f['id']] ?? [] as $r):
              $van = max(new DateTimeImmutable($r['afhaal_datum']), $maandag);
              $tot = min(new DateTimeImmutable($r['terugbreng_datum']), $zondag);
              $start = (int) $maandag->diff($van)->days + 1;
              $lengte = (int) $van->diff($tot)->days + 1;
              $klassen = 'tb-blok s' . $start . ' l' . $lengte
                  . ($r['afhaal_datum'] < $maandag->format('Y-m-d') ? ' door-links' : '')
                  . ($r['terugbreng_datum'] > $zondag->format('Y-m-d') ? ' door-rechts' : '')
                  . ($r['opgehaald_op'] ? ' opgehaald' : '');
              $titel = $r['huurder_naam'] . ' (' . $r['email'] . ")\n" . datum($r['afhaal_datum']) . ' ' . $locNaam[$r['afhaal_locatie_id']]
                  . ' → ' . datum($r['terugbreng_datum']) . ' ' . $locNaam[$r['terugbreng_locatie_id']]; ?>
            <a class="<?= $klassen ?>" href="/beheer/huurders.php?id=<?= (int) $r['id'] ?>" title="<?= e($titel) ?>">
              <span class="naam"><?= e($r['huurder_naam']) ?></span>
              <span class="route"><?= e(kort($locNaam[$r['afhaal_locatie_id']])) ?> → <?= e(kort($locNaam[$r['terugbreng_locatie_id']])) ?></span>
            </a>
          <?php endforeach; ?>
          <?php foreach ($alarmPerFiets[(int) $f['id']] ?? [] as $a):
              $begin = new DateTimeImmutable(substr($a['begin'], 0, 10));
              $eind = new DateTimeImmutable(substr($a['laatste_positie'], 0, 10));
              $van = max($begin, $maandag);
              $tot = min($eind, $zondag);
              $start = (int) $maandag->diff($van)->days + 1;
              $lengte = (int) $van->diff($tot)->days + 1;
              $rood = $a['duiding']['soort'] === 'diefstal';
              $klassen = 'tb-blok tb-alarm ' . ($rood ? 'a-rood' : 'a-geel') . ' s' . $start . ' l' . $lengte
                  . ($begin < $maandag ? ' door-links' : '') . ($eind > $zondag ? ' door-rechts' : '')
                  . ($a['status'] === 'afgehandeld' ? ' afgehandeld' : '');
              $titel = $a['duiding']['label'] . ($a['status'] === 'afgehandeld' ? ' (afgehandeld)' : ' (open)') . "\n"
                  . $a['duiding']['tekst'] . "\nVerplaatst sinds " . (new DateTimeImmutable($a['begin']))->format('d-m H:i')
                  . ', max ' . afstand_tekst((int) $a['max_afstand_m']) . ($a['notitie'] ? "\nNotitie: " . $a['notitie'] : ''); ?>
            <a class="<?= $klassen ?>" href="/beheer/fiets.php?id=<?= (int) $f['id'] ?>" title="<?= e($titel) ?>">
              <span class="naam"><?= $rood ? 'Diefstal?' : ($a['duiding']['soort'] === 'te_vroeg' ? 'Te vroeg' : 'Te laat') ?></span>
              <span class="route"><?= $a['status'] === 'afgehandeld' ? 'afgehandeld' : 'open' ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
    <?php if (!$fietsen): ?><p class="leeg">Geen fietsen voor deze selectie.</p><?php endif; ?>
  </div>
</div>
<p class="legenda klein"><?= count($fietsen) ?> fietsen getoond<?= $aantalAlarm ? ', waarvan ' . $aantalAlarm . ' met een alarm deze week (bovenaan)' : '' ?>.
  <span class="tb-voorbeeld"></span> gereserveerd (blauw gestippeld)
  <span class="tb-voorbeeld opgehaald"></span> verhuurd en opgehaald (blauw)
  <span class="tb-voorbeeld a-geel"></span> buiten de huurperiode verplaatst: huurder te vroeg of te laat
  <span class="tb-voorbeeld a-rood"></span> mogelijke diefstal (geen huur ervoor of erna)
  <span class="tb-voorbeeld a-geel afgehandeld"></span> afgehandeld
  <span class="tb-voorbeeld reparatie"></span> in reparatie (oranje gestreept)
  · Locatie onder het fietsnummer = waar de fiets op maandag staat of vertrekt. Klik op een blok voor de details.
</p>

<h2>Beschikbaar per locatie<?= $maatFilter ? ' (maat ' . e($maatFilter) . ')' : '' ?></h2>
<div class="tabel">
  <table class="week-tabel">
    <thead><tr><th>Locatie</th><?php foreach ($dagen as $d): ?><th><?= DAGNAMEN[(int) $d->format('N')] ?> <?= $d->format('j-n') ?></th><?php endforeach; ?></tr></thead>
    <tbody>
      <?php foreach (locaties() as $l): ?>
        <tr>
          <td><?= e($l['naam']) ?></td>
          <?php foreach ($dagen as $d): $n = $vrij[(int) $l['id']][$d->format('Y-m-d')] ?? 0; ?>
            <td class="<?= $n === 0 ? 'nul' : '' ?>"><a href="/beheer/beschikbaarheid.php?datum=<?= $d->format('Y-m-d') ?>"><?= $n ?></a></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      <tr class="totaal">
        <td>Verhuurd</td>
        <?php foreach ($dagen as $d): ?><td><?= $verhuurdPerDag[$d->format('Y-m-d')] ?></td><?php endforeach; ?>
      </tr>
    </tbody>
  </table>
</div>
<?php beheer_voet();
