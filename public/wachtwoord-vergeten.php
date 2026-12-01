<?php
require __DIR__ . '/../src/bootstrap.php';

if (gebruiker()) {
    redirect('/account.php');
}

$email = '';
$fout = '';
$verstuurd = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $config['mail_modus'] !== 'uit') {
    csrf_controleren();
    $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $fout = 'Vul een geldig e-mailadres in.';
    } else {
        $fout = reset_aanvragen($email) ?? '';
        $verstuurd = $fout === '';
    }
}

kop('Wachtwoord vergeten');
?>
<div class="formulier">
  <h1>Wachtwoord vergeten</h1>
  <?php if ($config['mail_modus'] === 'uit'): ?>
    <p class="melding info" role="status">Een nieuw wachtwoord aanvragen per e-mail is nog niet beschikbaar. Neem contact met ons op, dan helpen we je verder.</p>
    <p><a href="/inloggen.php">Terug naar inloggen</a></p>
  <?php elseif ($verstuurd): ?>
    <p class="melding" role="status">Als er een account bestaat met <?= e($email) ?>, ontvang je binnen enkele minuten een e-mail met een link om een nieuw wachtwoord te kiezen.</p>
    <p class="klein">Geen mail gekregen? Kijk ook in je map met ongewenste e-mail. De link is <?= RESET_GELDIG_MINUTEN ?> minuten geldig.</p>
    <p><a href="/inloggen.php">Terug naar inloggen</a></p>
  <?php else: ?>
    <p class="klein">Vul het e-mailadres van je account in. Je krijgt dan een link om een nieuw wachtwoord te kiezen.</p>
    <form method="post">
      <?= csrf_veld() ?>
      <label>E-mailadres
        <input type="email" name="email" value="<?= e($email) ?>" autocomplete="email" required maxlength="190">
      </label>
      <?php if ($fout): ?><p class="fout" role="alert"><?= e($fout) ?></p><?php endif; ?>
      <button class="knop" type="submit">Stuur resetlink</button>
    </form>
    <p class="klein"><a href="/inloggen.php">Terug naar inloggen</a></p>
  <?php endif; ?>
</div>
<?php voet();
