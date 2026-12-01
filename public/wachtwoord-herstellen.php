<?php
require __DIR__ . '/../src/bootstrap.php';

// De link staat in de URL: niet doorgeven aan andere sites.
header('Referrer-Policy: no-referrer');

$id  = (int) ($_REQUEST['id'] ?? 0);
$tot = (int) ($_REQUEST['tot'] ?? 0);
$h   = (string) ($_REQUEST['h'] ?? '');
$g = reset_gebruiker($id, $tot, $h);
$fouten = [];

if ($g && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_controleren();
    $wachtwoord = (string) ($_POST['wachtwoord'] ?? '');
    if (mb_strlen($wachtwoord) < 10) {
        $fouten['wachtwoord'] = 'Kies een wachtwoord van minimaal 10 tekens.';
    } elseif ($wachtwoord !== (string) ($_POST['wachtwoord2'] ?? '')) {
        $fouten['wachtwoord2'] = 'De wachtwoorden zijn niet gelijk.';
    }
    if (!$fouten) {
        db()->prepare('UPDATE gebruikers SET wachtwoord = ? WHERE id = ?')
            ->execute([password_hash($wachtwoord, PASSWORD_DEFAULT), $g['id']]);
        db()->prepare('DELETE FROM inlogpogingen WHERE ip = ?')->execute([client_ip()]);
        error_log('Wachtwoord opnieuw ingesteld via resetlink: gebruiker ' . $g['id']);
        // Uitloggen als er nog iemand anders in deze browser was ingelogd.
        unset($_SESSION['gebruiker_id']);
        session_regenerate_id(true);
        flash('Je nieuwe wachtwoord is ingesteld. Log in met je nieuwe wachtwoord.');
        redirect($g['rol'] === 'beheerder' ? '/beheer/inloggen.php' : '/inloggen.php');
    }
}

kop('Nieuw wachtwoord');
?>
<div class="formulier">
  <h1>Nieuw wachtwoord</h1>
  <?php if (!$g): ?>
    <p class="melding fout" role="alert">Deze link is verlopen, al gebruikt of ongeldig.</p>
    <p><a class="knop" href="/wachtwoord-vergeten.php">Vraag een nieuwe link aan</a></p>
  <?php else: ?>
    <p class="klein">Kies een nieuw wachtwoord voor <?= e($g['email']) ?>.</p>
    <form method="post" novalidate>
      <?= csrf_veld() ?>
      <input type="hidden" name="id" value="<?= (int) $id ?>">
      <input type="hidden" name="tot" value="<?= (int) $tot ?>">
      <input type="hidden" name="h" value="<?= e($h) ?>">
      <input type="email" name="email" value="<?= e($g['email']) ?>" autocomplete="username" hidden>
      <label>Nieuw wachtwoord <small>(minimaal 10 tekens)</small>
        <input type="password" name="wachtwoord" autocomplete="new-password" required minlength="10">
        <?= fout($fouten, 'wachtwoord') ?>
      </label>
      <label>Herhaal wachtwoord
        <input type="password" name="wachtwoord2" autocomplete="new-password" required minlength="10">
        <?= fout($fouten, 'wachtwoord2') ?>
      </label>
      <button class="knop" type="submit">Wachtwoord opslaan</button>
    </form>
  <?php endif; ?>
</div>
<?php voet();
