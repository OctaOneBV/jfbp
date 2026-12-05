<?php
require __DIR__ . '/../../src/bootstrap.php';

beheerder_vereist();

// Beschikbaarheid op een willekeurige dag, per locatie en maat.
$dag  = get_datum('datum', new DateTimeImmutable('today'));
$dagS = $dag->format('Y-m-d');
$maten = maten();
$fietsen = fietsen_op_dag($dagS);

$perLocatie = [];
foreach (locaties() as $l) {
    $perLocatie[(int) $l['id']] = ['naam' => $l['naam'], 'vrij' => array_fill_keys(array_column($maten, 'maat'), 0),
                                   'vrijeFietsen' => [], 'onderhoud' => [], 'ophalen' => 0, 'terug' => 0];
}
foreach ($fietsen as $f) {
    $loc = (int) $f['locatie_id'];
    if (!isset($perLocatie[$loc])) { continue; }
    if (!$f['actief'] && !$f['verhuur']) {
        $perLocatie[$loc]['onderhoud'][] = $f;
    } elseif (!$f['verhuur']) {
        $perLocatie[$loc]['vrij'][$f['maat']]++;
        $perLocatie[$loc]['vrijeFietsen'][] = $f;
    }
}
// Verwacht ophalen en terugbrengen op deze dag.
// Verwacht ophalen en terugbrengen op deze dag, met de fietsen erbij.
foreach (['ophalen' => 'afhaal', 'terug' => 'terugbreng'] as $soort => $kol) {
    $st = db()->prepare("SELECT r.{$kol}_locatie_id AS loc, r.huurder_naam, f.id, f.nummer, f.maat
                           FROM reserveringen r JOIN fietsen f ON f.id = r.fiets_id WHERE r.{$kol}_datum = ? ORDER BY f.nummer");
    $st->execute([$dagS]);
    foreach ($st as $r) {
        if (isset($perLocatie[(int) $r['loc']])) { $perLocatie[(int) $r['loc']][$soort . 'Fietsen'][] = $r; }
    }
}
foreach ($perLocatie as &$p) {
    $p['ophalenFietsen'] ??= [];
    $p['terugFietsen'] ??= [];
    $p['ophalen'] = count($p['ophalenFietsen']);
    $p['terug'] = count($p['terugFietsen']);
}
unset($p);

$verhuurd = count(array_filter($fietsen, fn ($f) => $f['verhuur']));

beheer_kop('Beschikbaarheid', 'beschikbaarheid');
?>
<div class="balk-kop">
  <h1>Beschikbaarheid <small><?= DAGNAMEN[(int) $dag->format('N')] ?> <?= datum($dagS) ?></small></h1>
  <div class="weeknav">
    <a class="knop klein secundair" href="?datum=<?= $dag->modify('-1 day')->format('Y-m-d') ?>">‹ Vorige dag</a>
    <a class="knop klein secundair" href="?">Vandaag</a>
    <a class="knop klein secundair" href="?datum=<?= $dag->modify('+1 day')->format('Y-m-d') ?>">Volgende dag ›</a>
  </div>
</div>
<form method="get" class="filterbalk">
  <label>Datum <input type="date" name="datum" value="<?= $dagS ?>"></label>
  <button class="knop klein" type="submit">Toon</button>
</form>

<p class="lead"><?= $verhuurd ?> van de <?= count($fietsen) ?> fietsen zijn op deze dag verhuurd.</p>

<div class="tabel">
  <table>
    <thead><tr><th>Locatie</th><?php foreach ($maten as $m): ?><th>Maat <?= e($m['maat']) ?></th><?php endforeach; ?><th class="k-vrij">Totaal vrij</th><th class="k-ophalen">Ophalen</th><th class="k-terug">Terugbrengen</th><th class="k-onderhoud">Reparatie</th></tr></thead>
    <tbody>
    <?php $totaal = array_fill_keys(array_column($maten, 'maat'), 0);
    $som = ['ophalen' => 0, 'terug' => 0, 'onderhoud' => 0];
    // Getal als gekleurd label (0 blijft neutraal): groen = vrij, blauw = ophalen (vol) en terugbrengen (omlijnd), oranje = reparatie.
    $tel = fn (int $n, string $soort) => $n ? '<span class="tel k-' . $soort . '">' . $n . '</span>' : '<span class="tel nul">0</span>';
    foreach ($perLocatie as $p):
        foreach ($p['vrij'] as $maat => $n) { $totaal[$maat] += $n; }
        $som['ophalen'] += $p['ophalen']; $som['terug'] += $p['terug']; $som['onderhoud'] += count($p['onderhoud']); ?>
      <tr>
        <td><strong><?= e($p['naam']) ?></strong></td>
        <?php foreach ($p['vrij'] as $n): ?><td class="<?= $n === 0 ? 'nul' : '' ?>"><?= $n ?></td><?php endforeach; ?>
        <td><?= $tel(array_sum($p['vrij']), 'vrij') ?></td>
        <td><?= $tel($p['ophalen'], 'ophalen') ?></td>
        <td><?= $tel($p['terug'], 'terug') ?></td>
        <td><?= $tel(count($p['onderhoud']), 'onderhoud') ?></td>
      </tr>
    <?php endforeach; ?>
      <tr class="totaal">
        <td>Totaal</td>
        <?php foreach ($totaal as $n): ?><td><?= $n ?></td><?php endforeach; ?>
        <td><?= $tel(array_sum($totaal), 'vrij') ?></td><td><?= $tel($som['ophalen'], 'ophalen') ?></td>
        <td><?= $tel($som['terug'], 'terug') ?></td><td><?= $tel($som['onderhoud'], 'onderhoud') ?></td>
      </tr>
    </tbody>
  </table>
</div>
<p class="legenda klein"><span class="tel k-vrij">vrij</span> <span class="tel k-ophalen">ophalen</span>
  <span class="tel k-terug">terugbrengen</span> <span class="tel k-onderhoud">in reparatie</span></p>
<p class="klein">"Ophalen" en "Terugbrengen" zijn de reserveringen die op deze dag op die locatie beginnen of eindigen.
  Een fiets die vandaag wordt teruggebracht, is vanaf morgen weer beschikbaar.</p>

<h2>Fietsen per locatie</h2>
<p class="legenda klein"><span class="tel k-vrij">vrij</span> <span class="tel k-ophalen">ophalen</span>
  <span class="tel k-terug">terugbrengen</span> <span class="tel k-onderhoud">in reparatie</span> · klik op een fiets voor de details</p>
<?php
/** Rij gekleurde fietsnummers; $huurder = naam van de huurder in de tooltip. */
function fietschips(array $lijst, string $soort): void
{
    foreach ($lijst as $f): ?><a class="chip k-<?= $soort ?>" href="/beheer/fiets.php?id=<?= (int) $f['id'] ?>" title="<?= e('Maat ' . $f['maat'] . (isset($f['huurder_naam']) ? ' · ' . $f['huurder_naam'] : '')) ?>"><?= e($f['nummer']) ?></a><?php endforeach;
}
?>
<div class="grid">
  <?php foreach ($perLocatie as $p): ?>
    <div class="kaart">
      <h3><?= e($p['naam']) ?></h3>
      <p class="chips-kop"><span class="tel k-vrij"><?= array_sum($p['vrij']) ?></span> vrij</p>
      <?php if ($p['vrijeFietsen']): ?>
        <p class="chips"><?php fietschips($p['vrijeFietsen'], 'vrij'); ?></p>
      <?php else: ?>
        <p class="klein">Geen vrije fietsen.</p>
      <?php endif; ?>
      <?php foreach (['ophalenFietsen' => ['ophalen', 'ophalen'], 'terugFietsen' => ['terug', 'terugbrengen'], 'onderhoud' => ['onderhoud', 'in reparatie']] as $sleutel => [$soort, $label]):
          if (!$p[$sleutel]) { continue; } ?>
        <p class="chips-kop"><span class="tel k-<?= $soort ?>"><?= count($p[$sleutel]) ?></span> <?= $label ?></p>
        <p class="chips"><?php fietschips($p[$sleutel], $soort); ?></p>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
</div>
<?php beheer_voet();
