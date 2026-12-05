<?php
require __DIR__ . '/../../src/bootstrap.php';

beheerder_vereist();

// Vestigingen (afhaal- en terugbrenglocaties) beheren: naam, adres, coördinaten en bewaakte straal.
// Een vestiging zonder coördinaten wordt niet bewaakt. Een inactieve vestiging is niet te kiezen bij reserveren.

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_controleren();
    $id = (int) ($_POST['id'] ?? 0);
    $naam = trim((string) ($_POST['naam'] ?? ''));
    $adres = trim((string) ($_POST['adres'] ?? ''));
    $lat = str_replace(',', '.', trim((string) ($_POST['lat'] ?? '')));
    $lon = str_replace(',', '.', trim((string) ($_POST['lon'] ?? '')));
    $straal = (int) ($_POST['straal'] ?? 150);
    $actief = !empty($_POST['actief']) ? 1 : 0;
    $leeg = $lat === '' && $lon === '';
    $fout = match (true) {
        $naam === '' || mb_strlen($naam) > 100 => 'Vul een naam in (maximaal 100 tekens).',
        mb_strlen($adres) > 255 => 'Het adres is te lang.',
        !$leeg && (!is_numeric($lat) || !is_numeric($lon) || abs((float) $lat) > 90 || abs((float) $lon) > 180)
            => 'Vul geldige coördinaten in, bijvoorbeeld 52.370216 en 4.895168, of laat beide leeg.',
        $straal < 25 || $straal > 5000 => 'Kies een straal tussen 25 en 5000 meter.',
        default => null,
    };
    if ($fout) {
        flash($fout, 'fout');
        redirect('/beheer/vestigingen.php' . ($id ? '?id=' . $id : '?nieuw=1'));
    }
    $waarden = [$naam, $adres, $leeg ? null : round((float) $lat, 6), $leeg ? null : round((float) $lon, 6), $straal, $actief];
    if ($id) {
        db()->prepare('UPDATE locaties SET naam = ?, adres = ?, lat = ?, lon = ?, straal_m = ?, actief = ? WHERE id = ?')->execute([...$waarden, $id]);
        flash('Vestiging ' . $naam . ' is opgeslagen.');
    } else {
        db()->prepare('INSERT INTO locaties (naam, adres, lat, lon, straal_m, actief) VALUES (?, ?, ?, ?, ?, ?)')->execute($waarden);
        flash('Vestiging ' . $naam . ' is toegevoegd.');
    }
    redirect('/beheer/vestigingen.php');
}

$alle = db()->query(
    'SELECT l.*, (SELECT COUNT(*) FROM fietsen f WHERE f.thuis_locatie_id = l.id) AS fietsen_thuis FROM locaties l ORDER BY l.actief DESC, l.naam'
)->fetchAll();
$bewerk = null;
if (isset($_GET['id'])) {
    foreach ($alle as $l) { if ((int) $l['id'] === (int) $_GET['id']) { $bewerk = $l; } }
} elseif (isset($_GET['nieuw'])) {
    $bewerk = ['id' => 0, 'naam' => '', 'adres' => '', 'lat' => null, 'lon' => null, 'straal_m' => 150, 'actief' => 1];
}

beheer_kop('Vestigingen', 'vestigingen');
?>
<div class="balk-kop">
  <h1>Vestigingen <small><?= count(array_filter($alle, fn ($l) => $l['actief'])) ?> actief</small></h1>
  <a class="knop klein" href="?nieuw=1">Vestiging toevoegen</a>
</div>

<?php if ($bewerk): ?>
  <section class="kaart bewerk" aria-labelledby="bewerk-kop">
    <h2 id="bewerk-kop"><?= $bewerk['id'] ? 'Vestiging ' . e($bewerk['naam']) . ' bewerken' : 'Nieuwe vestiging' ?></h2>
    <form method="post" class="beheer-form"><?= csrf_veld() ?>
      <input type="hidden" name="id" value="<?= (int) $bewerk['id'] ?>">
      <label>Naam <input name="naam" value="<?= e($bewerk['naam']) ?>" maxlength="100" required></label>
      <label>Adres <input name="adres" value="<?= e($bewerk['adres']) ?>" maxlength="255"></label>
      <label>Breedtegraad (lat) <input name="lat" value="<?= e($bewerk['lat']) ?>" inputmode="decimal" placeholder="52.370216"></label>
      <label>Lengtegraad (lon) <input name="lon" value="<?= e($bewerk['lon']) ?>" inputmode="decimal" placeholder="4.895168"></label>
      <label>Bewaakte straal in meters <input name="straal" value="<?= (int) $bewerk['straal_m'] ?>" inputmode="numeric" required></label>
      <label class="vinkje"><input type="checkbox" name="actief" value="1" <?= $bewerk['actief'] ? 'checked' : '' ?>> Actief (te kiezen bij reserveren)</label>
      <p class="klein">Coördinaten vind je op <a href="https://www.openstreetmap.org" target="_blank" rel="noopener noreferrer">openstreetmap.org</a>: rechtsklik op de plek → "Toon adres".
        Een niet-verhuurde fiets die verder dan de straal van zijn vestiging komt, geeft een alarm. Kies de straal ruim genoeg voor GPS-afwijking (minimaal 100 m aanbevolen).</p>
      <p><button class="knop" type="submit">Opslaan</button> <a href="/beheer/vestigingen.php">Annuleren</a></p>
    </form>
  </section>
<?php endif; ?>

<div class="tabel">
  <table>
    <thead><tr><th>Vestiging</th><th>Adres</th><th>Coördinaten</th><th>Straal</th><th>Fietsen (thuis)</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($alle as $l): ?>
      <tr class="<?= $l['actief'] ? '' : 'onderhoud' ?>">
        <td><a href="/beheer/live.php?v=<?= (int) $l['id'] ?>"><strong><?= e($l['naam']) ?></strong></a></td>
        <td><?= e($l['adres']) ?></td>
        <td><?= $l['lat'] !== null ? '<a href="' . e(kaartlink($l['lat'], $l['lon'])) . '" target="_blank" rel="noopener noreferrer">' . e($l['lat']) . ', ' . e($l['lon']) . '</a>' : '<span class="let-op">ontbreekt: niet bewaakt</span>' ?></td>
        <td><?= (int) $l['straal_m'] ?> m</td>
        <td><?= (int) $l['fietsen_thuis'] ?></td>
        <td><?= $l['actief'] ? 'Actief' : 'Inactief' ?></td>
        <td><a href="?id=<?= (int) $l['id'] ?>">Bewerken</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php beheer_voet();
