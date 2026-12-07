<?php
require __DIR__ . '/../src/bootstrap.php';

// Mijn gegevens: naam, adres en contactgegevens bekijken en wijzigen, en het wachtwoord veranderen.

$gebruiker = login_vereist();
$metAdres = schema_versie() >= 4;

function eigen_gegevens(int $id, bool $metAdres): array
{
    $st = db()->prepare('SELECT id, naam, email, telefoon, wachtwoord, aangemaakt_op'
        . ($metAdres ? ', adres, postcode, woonplaats' : '') . ' FROM gebruikers WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() + ['adres' => null, 'postcode' => null, 'woonplaats' => null];
}

/** Huidig wachtwoord controleren, met dezelfde limiet per IP-adres als bij inloggen. */
function huidig_wachtwoord_klopt(array $g, string $wachtwoord, array &$fouten): bool
{
    $ip = client_ip();
    $st = db()->prepare('SELECT COUNT(*) FROM inlogpogingen WHERE ip = ? AND tijd > NOW() - INTERVAL ? MINUTE');
    $st->execute([$ip, BLOKKEER_MINUTEN]);
    if ((int) $st->fetchColumn() >= MAX_POGINGEN) {
        $fouten['huidig'] = 'Te veel mislukte pogingen. Probeer het over ' . BLOKKEER_MINUTEN . ' minuten opnieuw.';
        return false;
    }
    if (!password_verify($wachtwoord, $g['wachtwoord'])) {
        db()->prepare('INSERT INTO inlogpogingen (ip) VALUES (?)')->execute([$ip]);
        $fouten['huidig'] = 'Je huidige wachtwoord klopt niet.';
        return false;
    }
    return true;
}

$g = eigen_gegevens((int) $gebruiker['id'], $metAdres);
$fouten = [];
$invoer = $g;
$actie = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_controleren();
    $actie = (string) ($_POST['actie'] ?? '');

    if ($actie === 'gegevens') {
        foreach (['naam', 'email', 'telefoon', 'adres', 'postcode', 'woonplaats'] as $veld) {
            $invoer[$veld] = trim((string) ($_POST[$veld] ?? ''));
        }
        $invoer['email'] = mb_strtolower($invoer['email']);
        $invoer['postcode'] = strtoupper(preg_replace('/\s+/', ' ', $invoer['postcode']));

        if ($invoer['naam'] === '' || mb_strlen($invoer['naam']) > 100) {
            $fouten['naam'] = 'Vul je naam in (maximaal 100 tekens).';
        }
        if (!filter_var($invoer['email'], FILTER_VALIDATE_EMAIL) || strlen($invoer['email']) > 190) {
            $fouten['email'] = 'Vul een geldig e-mailadres in.';
        }
        if ($invoer['telefoon'] !== '' && !preg_match('/^[0-9 +()-]{8,20}$/', $invoer['telefoon'])) {
            $fouten['telefoon'] = 'Vul een geldig telefoonnummer in, of laat het leeg.';
        }
        if (mb_strlen($invoer['adres']) > 150) {
            $fouten['adres'] = 'Maximaal 150 tekens.';
        }
        if ($invoer['postcode'] !== '' && !preg_match('/^[0-9A-Z][0-9A-Z \-]{2,9}$/', $invoer['postcode'])) {
            $fouten['postcode'] = 'Vul een geldige postcode in, bijvoorbeeld 1234 AB.';
        }
        if (mb_strlen($invoer['woonplaats']) > 80) {
            $fouten['woonplaats'] = 'Maximaal 80 tekens.';
        }
        // Een ander e-mailadres is ook je inlognaam: alleen met je huidige wachtwoord.
        $emailAnders = $invoer['email'] !== $g['email'];
        if (!$fouten && $emailAnders) {
            huidig_wachtwoord_klopt($g, (string) ($_POST['huidig'] ?? ''), $fouten);
        }

        if (!$fouten) {
            $leeg = fn(string $v): ?string => $v !== '' ? $v : null;
            try {
                $sql = 'UPDATE gebruikers SET naam = ?, email = ?, telefoon = ?' . ($metAdres ? ', adres = ?, postcode = ?, woonplaats = ?' : '') . ' WHERE id = ?';
                $waarden = [$invoer['naam'], $invoer['email'], $leeg($invoer['telefoon'])];
                if ($metAdres) {
                    array_push($waarden, $leeg($invoer['adres']), $leeg($invoer['postcode']), $leeg($invoer['woonplaats']));
                }
                $waarden[] = $g['id'];
                db()->prepare($sql)->execute($waarden);
                if ($emailAnders) {
                    // Melding naar het oude adres, voor het geval iemand anders dit heeft gedaan.
                    verstuur_mail($g['email'], 'Je e-mailadres is gewijzigd',
                        "Hallo {$g['naam']},\n\nHet e-mailadres van je account bij {$config['sitenaam']} is zojuist gewijzigd.\n"
                        . "Heb je dit niet zelf gedaan? Neem dan direct contact met ons op.\n\nMet vriendelijke groet,\n{$config['sitenaam']}\n");
                    error_log('E-mailadres gewijzigd door gebruiker ' . $g['id']);
                }
                flash('Je gegevens zijn opgeslagen.');
                redirect('/gegevens.php');
            } catch (PDOException $ex) {
                if ((int) ($ex->errorInfo[1] ?? 0) !== 1062) {
                    throw $ex;
                }
                $fouten['email'] = 'Dit e-mailadres is al in gebruik bij een ander account.';
            }
        }
    } elseif ($actie === 'wachtwoord') {
        $nieuw = (string) ($_POST['wachtwoord'] ?? '');
        if (huidig_wachtwoord_klopt($g, (string) ($_POST['huidig'] ?? ''), $fouten)) {
            if (mb_strlen($nieuw) < 10) {
                $fouten['wachtwoord'] = 'Kies een wachtwoord van minimaal 10 tekens.';
            } elseif ($nieuw !== (string) ($_POST['wachtwoord2'] ?? '')) {
                $fouten['wachtwoord2'] = 'De wachtwoorden zijn niet gelijk.';
            } elseif (password_verify($nieuw, $g['wachtwoord'])) {
                $fouten['wachtwoord'] = 'Dit is je huidige wachtwoord. Kies een ander.';
            }
        }
        if (!$fouten) {
            $hash = password_hash($nieuw, PASSWORD_DEFAULT);
            db()->prepare('UPDATE gebruikers SET wachtwoord = ? WHERE id = ?')->execute([$hash, $g['id']]);
            // Hier ingelogd blijven; andere apparaten worden uitgelogd (zie gebruiker() in bootstrap.php).
            session_regenerate_id(true);
            $_SESSION['vingerafdruk'] = sessie_vingerafdruk($hash);
            verstuur_mail($g['email'], 'Je wachtwoord is gewijzigd',
                "Hallo {$g['naam']},\n\nHet wachtwoord van je account bij {$config['sitenaam']} is zojuist gewijzigd.\n"
                . "Heb je dit niet zelf gedaan? Vraag dan via de site een nieuw wachtwoord aan en neem contact met ons op.\n\n"
                . "Met vriendelijke groet,\n{$config['sitenaam']}\n");
            error_log('Wachtwoord gewijzigd door gebruiker ' . $g['id']);
            flash('Je wachtwoord is gewijzigd. Op andere apparaten moet je opnieuw inloggen.');
            redirect('/gegevens.php');
        }
    }
}

$adresRegel = trim((string) $g['adres']);
$plaatsRegel = trim(((string) $g['postcode']) . ' ' . ((string) $g['woonplaats']));
$openGegevens = $actie === 'gegevens' && $fouten;
$openWachtwoord = $actie === 'wachtwoord' && $fouten;

kop('Mijn gegevens');
?>
<div class="mijn-gegevens">
  <h1>Mijn gegevens</h1>

  <dl class="gegevens-lijst">
    <dt>Naam</dt><dd><?= e($g['naam']) ?></dd>
    <dt>E-mailadres</dt><dd><?= e($g['email']) ?> <small>(inlognaam)</small></dd>
    <dt>Telefoon</dt><dd><?= $g['telefoon'] ? e($g['telefoon']) : '<span class="leeg">niet ingevuld</span>' ?></dd>
    <?php if ($metAdres): ?>
    <dt>Adres</dt><dd><?= $adresRegel || $plaatsRegel ? e($adresRegel) . ($adresRegel && $plaatsRegel ? '<br>' : '') . e($plaatsRegel) : '<span class="leeg">niet ingevuld</span>' ?></dd>
    <?php endif; ?>
    <dt>Klant sinds</dt><dd><?= datum(substr((string) $g['aangemaakt_op'], 0, 10)) ?></dd>
  </dl>

  <details class="uitklap"<?= $openGegevens ? ' open' : '' ?>>
    <summary class="knop klein">Gegevens wijzigen</summary>
    <form method="post" class="velden" novalidate>
      <?= csrf_veld() ?>
      <input type="hidden" name="actie" value="gegevens">
      <label class="breed">Naam
        <input name="naam" value="<?= e($invoer['naam']) ?>" autocomplete="name" required maxlength="100">
        <?= fout($fouten, 'naam') ?>
      </label>
      <?php if ($metAdres): ?>
      <label class="breed">Straat en huisnummer <small>(optioneel)</small>
        <input name="adres" value="<?= e($invoer['adres']) ?>" autocomplete="street-address" maxlength="150">
        <?= fout($fouten, 'adres') ?>
      </label>
      <label>Postcode <small>(optioneel)</small>
        <input name="postcode" value="<?= e($invoer['postcode']) ?>" autocomplete="postal-code" maxlength="10">
        <?= fout($fouten, 'postcode') ?>
      </label>
      <label>Woonplaats <small>(optioneel)</small>
        <input name="woonplaats" value="<?= e($invoer['woonplaats']) ?>" autocomplete="address-level2" maxlength="80">
        <?= fout($fouten, 'woonplaats') ?>
      </label>
      <?php endif; ?>
      <label>Telefoon <small>(optioneel)</small>
        <input type="tel" name="telefoon" value="<?= e($invoer['telefoon']) ?>" autocomplete="tel" maxlength="20">
        <?= fout($fouten, 'telefoon') ?>
      </label>
      <label>E-mailadres
        <input type="email" name="email" value="<?= e($invoer['email']) ?>" autocomplete="email" required maxlength="190">
        <?= fout($fouten, 'email') ?>
      </label>
      <label class="breed">Huidig wachtwoord <small>(alleen nodig bij een nieuw e-mailadres)</small>
        <input type="password" name="huidig" autocomplete="current-password">
        <?= $actie === 'gegevens' ? fout($fouten, 'huidig') : '' ?>
      </label>
      <p class="breed knoppen"><button class="knop" type="submit">Opslaan</button> <a href="/gegevens.php">Annuleren</a></p>
    </form>
  </details>

  <details class="uitklap"<?= $openWachtwoord ? ' open' : '' ?>>
    <summary class="knop klein secundair">Wachtwoord wijzigen</summary>
    <form method="post" class="velden" novalidate>
      <?= csrf_veld() ?>
      <input type="hidden" name="actie" value="wachtwoord">
      <input type="email" name="email" value="<?= e($g['email']) ?>" autocomplete="username" hidden>
      <label class="breed">Huidig wachtwoord
        <input type="password" name="huidig" autocomplete="current-password" required>
        <?= $actie === 'wachtwoord' ? fout($fouten, 'huidig') : '' ?>
      </label>
      <label>Nieuw wachtwoord <small>(min. 10 tekens)</small>
        <input type="password" name="wachtwoord" autocomplete="new-password" required minlength="10">
        <?= fout($fouten, 'wachtwoord') ?>
      </label>
      <label>Herhaal nieuw wachtwoord
        <input type="password" name="wachtwoord2" autocomplete="new-password" required minlength="10">
        <?= fout($fouten, 'wachtwoord2') ?>
      </label>
      <p class="breed knoppen"><button class="knop" type="submit">Wachtwoord opslaan</button> <a href="/gegevens.php">Annuleren</a></p>
      <p class="breed klein">Je blijft hier ingelogd; op andere apparaten moet je opnieuw inloggen.
        Wachtwoord vergeten? <a href="/wachtwoord-vergeten.php">Vraag een nieuw wachtwoord aan</a>.</p>
    </form>
  </details>

  <p class="klein"><a href="/account.php">‹ Naar mijn reserveringen</a></p>
</div>
<?php voet();
