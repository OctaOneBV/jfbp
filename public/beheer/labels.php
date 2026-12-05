<?php
require __DIR__ . '/../../src/bootstrap.php';

beheerder_vereist();

// Optioneel filteren (vestiging, maat, nummer), zodat je per vestiging kunt printen.
$filter = fietsfilter();
$trackers = db()->query('SELECT id, tracker_id FROM fietsen')->fetchAll(PDO::FETCH_KEY_PAIR);
$fietsen = array_filter(fietsen_op_dag(date('Y-m-d')), fn ($f) => fietsfilter_past($filter, $f, $trackers[$f['id']] ?? null));

beheer_kop('Barcodelabels', 'fietsen', 'labels');
?>
<div class="niet-printen">
  <h1>Barcodelabels</h1>
  <p class="lead">Eén label per fiets. De QR-code bevat het adres <code><?= e(scan_url('…')) ?></code>; scannen met een telefooncamera opent direct de juiste pagina.
    Print op stickervellen of plastificeer de labels en bevestig ze goed zichtbaar op het frame.</p>
  <form method="get" class="filterbalk">
    <?php fietsfilter_velden($filter); ?>
    <button class="knop klein" type="submit">Toon</button>
  </form>
  <p><?= count($fietsen) ?> labels. <button class="knop" type="button" id="printen">Printen</button> <a class="knop secundair" href="/beheer/fietsen.php">Terug naar fietsen</a></p>
</div>

<div class="labels">
  <?php foreach ($fietsen as $f): ?>
    <div class="label">
      <div class="qr" data-qr="<?= e(scan_url($f['code'])) ?>" role="img" aria-label="Barcode fiets <?= e($f['nummer']) ?>"></div>
      <div class="label-tekst">
        <strong><?= e($f['nummer']) ?></strong>
        <span>Maat <?= e($f['maat']) ?></span>
        <span class="code"><?= e($f['code']) ?></span>
        <span class="klein">Scan om de fiets op te halen</span>
      </div>
    </div>
  <?php endforeach; ?>
</div>
<?php beheer_voet();
