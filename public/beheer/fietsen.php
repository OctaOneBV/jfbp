<?php
require __DIR__ . '/../../src/bootstrap.php';

$beheerder = beheerder_vereist();
$locNaam = array_column(locaties(), 'naam', 'id');
$filter = fietsfilter();
// Status vandaag, in de kleuren van het hele beheer: groen = vrij, blauw = verhuurd (ophalen/terugbrengen vandaag),
// geel = huurder te vroeg/te laat, rood = mogelijke diefstal, oranje = reparatie.
const FIETS_STATUS = [
    'rood' => ['Mogelijke diefstal', 'rood'], 'geel' => ['Te vroeg / te laat', 'geel'],
    'vrij' => ['Vrij', 'vrij'], 'ophalen' => ['Ophalen vandaag', 'ophalen'], 'verhuurd' => ['Verhuurd', 'verhuurd'],
    'terug' => ['Terugbrengen vandaag', 'terug'], 'onderhoud' => ['Reparatie', 'onderhoud'],
];
$statusFilter = isset(FIETS_STATUS[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$extra = $statusFilter ? ['status' => $statusFilter] : [];
$vandaag = new DateTimeImmutable('today');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_controleren();
    $fietsId = (int) ($_POST['fiets'] ?? 0);
    $st = db()->prepare('SELECT id, nummer FROM fietsen WHERE id = ?');
    $st->execute([$fietsId]);
    $fiets = $st->fetch();
    if (!$fiets) {
        flash('Onbekende fiets.', 'fout');
    } elseif (($_POST['actie'] ?? '') === 'onderhoud') {
        db()->prepare('UPDATE fietsen SET actief = 1 - actief WHERE id = ?')->execute([$fietsId]);
        flash('Status van fiets ' . $fiets['nummer'] . ' is aangepast.');
    } elseif (($_POST['actie'] ?? '') === 'tracker') {
        $tracker = trim((string) ($_POST['tracker'] ?? ''));
        if ($tracker !== '' && !preg_match('/^[0-9A-Za-z._:-]{1,64}$/', $tracker)) {
            flash('Een tracker-ID bestaat uit maximaal 64 letters, cijfers of . _ : -', 'fout');
        } else {
            try {
                db()->prepare('UPDATE fietsen SET tracker_id = ?, pos_lat = NULL, pos_lon = NULL, pos_tijd = NULL, pos_batterij = NULL WHERE id = ?')
                    ->execute([$tracker !== '' ? $tracker : null, $fietsId]);
                flash($tracker !== '' ? 'Tracker ' . $tracker . ' is gekoppeld aan fiets ' . $fiets['nummer'] . '.' : 'Tracker van fiets ' . $fiets['nummer'] . ' is ontkoppeld.');
            } catch (PDOException $ex) {
                if ((int) ($ex->errorInfo[1] ?? 0) !== 1062) { throw $ex; }
                flash('Tracker ' . $tracker . ' is al aan een andere fiets gekoppeld.', 'fout');
            }
        }
    } elseif (($_POST['actie'] ?? '') === 'verplaatsen') {
        $datum = geldige_datum((string) ($_POST['datum'] ?? ''));
        $naar = (int) ($_POST['naar'] ?? 0);
        if (!$datum || !isset($locNaam[$naar])) {
            flash('Kies een geldige datum en locatie.', 'fout');
        } else {
            $pdo = db();
            $pdo->beginTransaction();
            $pdo->prepare('SELECT id FROM fietsen WHERE id = ? FOR UPDATE')->execute([$fietsId]);
            if ($probleem = verplaatsing_probleem($fietsId, $datum->format('Y-m-d'), $naar)) {
                $pdo->rollBack();
                flash('Verplaatsen van ' . $fiets['nummer'] . ' kan niet: ' . $probleem, 'fout');
            } else {
                $pdo->prepare('INSERT INTO verplaatsingen (fiets_id, datum, naar_locatie_id, door_gebruiker_id) VALUES (?, ?, ?, ?)')
                    ->execute([$fietsId, $datum->format('Y-m-d'), $naar, $beheerder['id']]);
                $pdo->commit();
                flash('Fiets ' . $fiets['nummer'] . ' staat vanaf ' . datum($datum->format('Y-m-d')) . ' in ' . $locNaam[$naar] . '.');
            }
        }
    }
    redirect('/beheer/fietsen.php' . fietsfilter_query($filter, $extra));
}

$fietsenAlle = fietsen_op_dag($vandaag->format('Y-m-d'));
$trackers = db()->query('SELECT id, tracker_id FROM fietsen')->fetchAll(PDO::FETCH_KEY_PAIR);
// Open alarmen per fiets met hun kleur (geel/rood).
$alarmKleur = [];
foreach (open_alarmen() as $a) {
    $alarmKleur[(int) $a['fiets_id']] = $a['duiding']['soort'] === 'diefstal' ? 'rood' : 'geel';
}
function fiets_status_vandaag(array $f): string
{
    global $alarmKleur;
    $v = $f['verhuur'];
    return match (true) {
        isset($alarmKleur[(int) $f['id']]) => $alarmKleur[(int) $f['id']],
        !$v && !$f['actief'] => 'onderhoud',
        !$v => 'vrij',
        $v['terugbreng_datum'] === date('Y-m-d') => 'terug',
        $v['afhaal_datum'] === date('Y-m-d') => 'ophalen',
        default => 'verhuurd',
    };
}
$fietsen = array_filter($fietsenAlle, fn ($f) => fietsfilter_past($filter, $f, $trackers[$f['id']] ?? null));
$telling = array_fill_keys(array_keys(FIETS_STATUS), 0);
foreach ($fietsen as $f) { $telling[fiets_status_vandaag($f)]++; }
if ($statusFilter) {
    $fietsen = array_filter($fietsen, fn ($f) => fiets_status_vandaag($f) === $statusFilter);
}
$volgende = [];
foreach (db()->query(
    "SELECT r.fiets_id, r.huurder_naam, r.afhaal_datum, r.afhaal_locatie_id, r.id
       FROM reserveringen r
      WHERE r.afhaal_datum > CURDATE()
        AND r.afhaal_datum = (SELECT MIN(r2.afhaal_datum) FROM reserveringen r2 WHERE r2.fiets_id = r.fiets_id AND r2.afhaal_datum > CURDATE())"
) as $r) {
    $volgende[(int) $r['fiets_id']] = $r;
}
$verplaatsingen = db()->query(
    'SELECT v.datum, v.naar_locatie_id, v.aangemaakt_op, f.nummer, g.naam FROM verplaatsingen v JOIN fietsen f ON f.id = v.fiets_id
       LEFT JOIN gebruikers g ON g.id = v.door_gebruiker_id ORDER BY v.id DESC LIMIT 20'
)->fetchAll();
$scans = db()->query(
    'SELECT s.tijd, s.resultaat, s.reservering_id, f.nummer, g.naam
       FROM scans s LEFT JOIN fietsen f ON f.id = s.fiets_id LEFT JOIN gebruikers g ON g.id = s.gebruiker_id
      ORDER BY s.id DESC LIMIT 50'
)->fetchAll();

const RESULTAAT = [
    'bekeken' => 'Gescand', 'geopend' => 'Opgehaald', 'geen_reservering' => 'Geweigerd: niet gereserveerd',
    'onbekende_fiets' => 'Onbekende code', 'slot_fout' => 'Fout',
];

beheer_kop('Fietsen', 'fietsen');
?>
<div class="balk-kop">
  <h1>Fietsen <small><?= count($fietsen) ?> van <?= count($fietsenAlle) ?> · vandaag <?= datum($vandaag->format('Y-m-d')) ?></small></h1>
  <a class="knop klein" href="/beheer/labels.php<?= e(fietsfilter_query($filter)) ?>">Barcodelabels printen<?= $filter['v'] || $filter['maat'] || $filter['q'] ? ' (deze selectie)' : '' ?></a>
</div>
<form method="get" class="filterbalk">
  <?php fietsfilter_velden($filter); ?>
  <button class="knop klein" type="submit">Toon</button>
  <?php if ($statusFilter): ?><input type="hidden" name="status" value="<?= e($statusFilter) ?>"><?php endif; ?>
  <?php if ($filter['v'] || $filter['maat'] || $filter['q'] || $statusFilter): ?><a href="/beheer/fietsen.php">Filter wissen</a><?php endif; ?>
</form>

<ul class="vl-tellers filters" aria-label="Filter op status vandaag">
  <li><a href="<?= e(fietsfilter_query($filter) ?: '?') ?>" <?= $statusFilter === '' ? 'aria-current="true"' : '' ?>>Alle <strong><?= array_sum($telling) ?></strong></a></li>
  <?php foreach (FIETS_STATUS as $st => [$label, $kleur]): ?>
    <li><a href="<?= e(fietsfilter_query($filter, ['status' => $st])) ?>" <?= $statusFilter === $st ? 'aria-current="true"' : '' ?>><span class="tel k-<?= $kleur ?>"><?= $telling[$st] ?></span> <?= $label ?></a></li>
  <?php endforeach; ?>
</ul>

<div class="tabel">
  <table>
    <thead><tr><th>Fiets</th><th>Maat</th><th>Locatie</th><th>Vandaag</th><th>Volgende verhuur</th><th>Verplaatsen</th><th>GPS-tracker</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($fietsen as $f): $v = $f['verhuur']; $n = $volgende[(int) $f['id']] ?? null; ?>
      <?php $st = fiets_status_vandaag($f); ?>
      <tr class="rij-<?= FIETS_STATUS[$st][1] ?><?= $f['actief'] ? '' : ' onderhoud' ?>">
        <td><a href="/beheer/fiets.php?id=<?= (int) $f['id'] ?>"><strong><?= e($f['nummer']) ?></strong></a><br><small class="code"><?= e($f['code']) ?></small></td>
        <td><?= e($f['maat']) ?></td>
        <td><?= $v ? '<small>onderweg</small>' : e($locNaam[$f['locatie_id']] ?? '?') ?></td>
        <td><span class="tel k-<?= FIETS_STATUS[$st][1] ?>"><?= FIETS_STATUS[$st][0] ?></span><?= $v ? '<br><a href="/beheer/huurders.php?id=' . (int) $v['id'] . '">' . e($v['huurder_naam']) . '</a><br><small>' . e($locNaam[$v['afhaal_locatie_id']] ?? '?') . ' → ' . e($locNaam[$v['terugbreng_locatie_id']] ?? '?') . ', t/m ' . datum($v['terugbreng_datum']) . '</small>' : '' ?></td>
        <td><?= $n ? '<a href="/beheer/huurders.php?id=' . (int) $n['id'] . '">' . e($n['huurder_naam']) . '</a><br><small>' . datum($n['afhaal_datum']) . ', ' . e($locNaam[$n['afhaal_locatie_id']]) . '</small>' : '–' ?></td>
        <td>
          <form method="post" class="verplaats" action="<?= e(fietsfilter_query($filter, $extra)) ?>"><?= csrf_veld() ?>
            <input type="hidden" name="fiets" value="<?= (int) $f['id'] ?>"><input type="hidden" name="actie" value="verplaatsen">
            <input type="date" name="datum" value="<?= $vandaag->format('Y-m-d') ?>" aria-label="Datum verplaatsing <?= e($f['nummer']) ?>" required>
            <select name="naar" aria-label="Naar locatie" required>
              <?php foreach ($locNaam as $id => $naam): ?><option value="<?= (int) $id ?>"><?= e($naam) ?></option><?php endforeach; ?>
            </select>
            <button class="link">Verplaats</button>
          </form>
        </td>
        <td>
          <form method="post" class="verplaats" action="<?= e(fietsfilter_query($filter, $extra)) ?>"><?= csrf_veld() ?>
            <input type="hidden" name="fiets" value="<?= (int) $f['id'] ?>"><input type="hidden" name="actie" value="tracker">
            <input name="tracker" value="<?= e($trackers[$f['id']] ?? '') ?>" maxlength="64" placeholder="IMEI / ID" aria-label="Tracker-ID fiets <?= e($f['nummer']) ?>">
            <button class="link">Opslaan</button>
          </form>
        </td>
        <td>
          <form method="post" class="inline" action="<?= e(fietsfilter_query($filter, $extra)) ?>"><?= csrf_veld() ?><input type="hidden" name="fiets" value="<?= (int) $f['id'] ?>"><input type="hidden" name="actie" value="onderhoud">
            <button class="link"><?= $f['actief'] ? 'Actief · naar reparatie' : 'In reparatie · activeren' ?></button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if (!$fietsen): ?><p class="leeg">Geen fietsen voor deze selectie.</p><?php endif; ?>
</div>
<p class="klein">Een fiets in reparatie wordt niet meer toegewezen aan nieuwe reserveringen; bestaande reserveringen blijven staan.
  Verplaatsen kan alleen als de fiets op die dag niet verhuurd is en een latere reservering daarna nog klopt.</p>

<div class="twee-kolommen">
  <section>
    <h2>Laatste verplaatsingen</h2>
    <?php if (!$verplaatsingen): ?><p>Nog geen verplaatsingen.</p><?php else: ?>
    <div class="tabel"><table><thead><tr><th>Fiets</th><th>Vanaf</th><th>Naar</th><th>Door</th></tr></thead><tbody>
      <?php foreach ($verplaatsingen as $v): ?><tr><td><?= e($v['nummer']) ?></td><td><?= datum($v['datum']) ?></td><td><?= e($locNaam[$v['naar_locatie_id']] ?? '?') ?></td><td><?= e($v['naam'] ?? '–') ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
  </section>
  <section>
    <h2>Laatste scans</h2>
    <?php if (!$scans): ?><p>Nog geen scans.</p><?php else: ?>
    <div class="tabel hoog"><table><thead><tr><th>Tijd</th><th>Fiets</th><th>Gebruiker</th><th>Resultaat</th></tr></thead><tbody>
      <?php foreach ($scans as $s): ?>
        <tr>
          <td><?= e((new DateTimeImmutable($s['tijd']))->format('d-m H:i')) ?></td>
          <td><?= e($s['nummer'] ?? '–') ?></td>
          <td><?= e($s['naam'] ?? '–') ?></td>
          <td><?= $s['reservering_id'] ? '<a href="/beheer/huurders.php?id=' . (int) $s['reservering_id'] . '">' . e(RESULTAAT[$s['resultaat']] ?? $s['resultaat']) . '</a>' : e(RESULTAAT[$s['resultaat']] ?? $s['resultaat']) ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
  </section>
</div>
<?php beheer_voet();
