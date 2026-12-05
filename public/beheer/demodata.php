<?php
require __DIR__ . '/../../src/bootstrap.php';
require __DIR__ . '/../../src/demodata.php';

$beheerder = beheerder_vereist();

// Demodata vullen en weer verwijderen, om het beheer te laten zien zonder echte huurders en trackers.

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_controleren();
    $actie = (string) ($_POST['actie'] ?? '');
    if (empty($_POST['akkoord'])) {
        flash('Vink eerst aan dat je begrijpt wat deze knop doet.', 'fout');
    } elseif ($actie === 'vullen') {
        try {
            $verslag = demo_vullen((int) $beheerder['id']);
            $_SESSION['demo_verslag'] = $verslag;
            flash('Demodata aangemaakt.');
        } catch (RuntimeException $ex) {
            flash($ex->getMessage(), 'fout');
        }
    } elseif ($actie === 'opruimen') {
        $n = demo_opruimen();
        unset($_SESSION['demo_verslag']);
        flash("Demodata verwijderd: {$n['vestigingen']} vestigingen, {$n['fietsen']} fietsen, {$n['huurders']} huurders, {$n['reserveringen']} reserveringen, {$n['alarmen']} alarmen.");
    }
    redirect('/beheer/demodata.php');
}

$status = demo_status();
$verslag = $_SESSION['demo_verslag'] ?? [];
$aanwezig = array_sum($status) > 0;

beheer_kop('Demodata', 'demodata');
?>
<h1>Demodata</h1>
<p class="lead">Vul de site met voorbeelddata om het beheer op ware grootte te laten zien: demovestigingen en demofietsen
  tot <?= DEMO_TOTAAL_VESTIGINGEN ?> vestigingen en <?= DEMO_TOTAAL_FIETSEN ?> fietsen, 10 huurders met reserveringen rond december en
  5 probleemgevallen (huurder te laat, huurder te vroeg, mogelijke diefstal; 3 open en 2 afgehandeld).</p>

<div class="grid samenvatting">
  <div class="kaart"><h3>Demovestigingen</h3><p class="prijs"><?= $status['vestigingen'] ?></p></div>
  <div class="kaart"><h3>Demofietsen</h3><p class="prijs"><?= $status['fietsen'] ?></p></div>
  <div class="kaart"><h3>Demohuurders</h3><p class="prijs"><?= $status['huurders'] ?></p></div>
  <div class="kaart"><h3>Demoreserveringen</h3><p class="prijs"><?= $status['reserveringen'] ?></p></div>
  <div class="kaart"><h3>Demo-alarmen</h3><p class="prijs"><?= $status['alarmen'] ?></p></div>
</div>

<div class="melding info">
  <p><strong>Let op, dit is de echte site.</strong></p>
  <ul>
    <li>Demovestigingen en demofietsen eindigen op “(demo)” of “-D…”. Klanten zien ze niet bij het reserveren en op de startpagina.</li>
    <li>Reserveringen en alarmen staan alleen op demofietsen: echte fietsen blijven vrij.</li>
    <li>Demohuurders herken je aan “(demo)” achter de naam en een adres op <code>@<?= e(DEMO_DOMEIN) ?></code>. Ze kunnen niet inloggen en krijgen geen e-mail.</li>
    <li>De alarmen sturen geen e-mail. Ze tellen wel mee in de rode alarmbalk, de tijdbalk en de statistiek.</li>
    <li>Met <em>Alles verwijderen</em> gaat alle demodata in één keer weg; echte gegevens blijven staan.</li>
  </ul>
</div>

<?php if ($verslag): ?>
  <h2>Aangemaakt</h2>
  <ul><?php foreach ($verslag as $r): ?><li><?= e($r) ?></li><?php endforeach; ?></ul>
  <p><a class="knop klein" href="/beheer/live.php">Bekijk in Live</a> <a class="knop klein secundair" href="/beheer/?alarm=1">Bekijk in de tijdbalk</a></p>
<?php endif; ?>

<div class="twee-kolommen">
  <form method="post" class="kaart"><?= csrf_veld() ?>
    <h2>Vullen</h2>
    <input type="hidden" name="actie" value="vullen">
    <label class="vinkje"><input type="checkbox" name="akkoord" value="1" required> Ik begrijp dat dit voorbeelddata op de echte site zet.</label>
    <p><button class="knop" type="submit" <?= $aanwezig ? 'disabled' : '' ?>>Demodata vullen</button></p>
    <?php if ($aanwezig): ?><p class="klein">Er staat al demodata. Verwijder die eerst als je opnieuw wilt vullen.</p><?php endif; ?>
  </form>
  <form method="post" class="kaart"><?= csrf_veld() ?>
    <h2>Opruimen</h2>
    <input type="hidden" name="actie" value="opruimen">
    <label class="vinkje"><input type="checkbox" name="akkoord" value="1" required> Verwijder alle demovestigingen, -fietsen, -huurders, -reserveringen en -alarmen.</label>
    <p><button class="knop secundair" type="submit" <?= $aanwezig ? '' : 'disabled' ?>>Alles verwijderen</button></p>
    <?php if (!$aanwezig): ?><p class="klein">Er staat nu geen demodata in de database, dus er is niets te verwijderen. Gebruik <strong>Demodata vullen</strong>.</p><?php endif; ?>
  </form>
</div>
<?php beheer_voet();
