<?php
// Wachtwoord van een account opnieuw instellen, of een nieuw account aanmaken. Alleen vanaf de commandoregel.
// Het wachtwoord wordt gevraagd zonder het op het scherm te tonen; het komt nergens in een bestand of de shellgeschiedenis.
//
//   php bin/wachtwoord.php naam@voorbeeld.nl                              -> nieuw wachtwoord voor bestaand account
//   php bin/wachtwoord.php naam@voorbeeld.nl --beheerder                  -> idem, en account beheerder maken
//   php bin/wachtwoord.php naam@voorbeeld.nl --beheerder --naam="Voornaam" -> account aanmaken als het nog niet bestaat
//
// Op de server uitvoeren als de gebruiker van de site, zodat de online config wordt gebruikt, bijvoorbeeld:
//   sudo -u k-jfbp php <map met de code>/bin/wachtwoord.php naam@voorbeeld.nl --beheerder
if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../src/bootstrap.php';

$email = mb_strtolower(trim($argv[1] ?? ''));
$opties = [];
foreach (array_slice($argv, 2) as $arg) {
    if ($arg === '--beheerder') { $opties['beheerder'] = true; }
    elseif (str_starts_with($arg, '--naam=')) { $opties['naam'] = substr($arg, 7); }
    else { fwrite(STDERR, "Onbekende optie: $arg\n"); exit(1); }
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Gebruik: php bin/wachtwoord.php <e-mailadres> [--beheerder] [--naam=\"Naam\"]\n");
    exit(1);
}

$st = db()->prepare('SELECT id, naam, rol FROM gebruikers WHERE email = ?');
$st->execute([$email]);
$g = $st->fetch();
$naam = trim((string) ($opties['naam'] ?? ''));
if (!$g && $naam === '') {
    fwrite(STDERR, "Geen account met $email. Geef --naam=\"Naam\" mee om het aan te maken.\n");
    exit(1);
}

function vraag_verborgen(string $vraag): string
{
    fwrite(STDOUT, $vraag);
    $tty = stream_isatty(STDIN);
    if ($tty) { shell_exec('stty -echo'); }
    $invoer = rtrim((string) fgets(STDIN), "\r\n");
    if ($tty) { shell_exec('stty echo'); fwrite(STDOUT, "\n"); }
    return $invoer;
}

$wachtwoord = vraag_verborgen('Nieuw wachtwoord (minimaal 10 tekens): ');
if (mb_strlen($wachtwoord) < 10) { fwrite(STDERR, "Te kort; er is niets gewijzigd.\n"); exit(1); }
if ($wachtwoord !== vraag_verborgen('Herhaal wachtwoord: ')) { fwrite(STDERR, "De wachtwoorden zijn niet gelijk; er is niets gewijzigd.\n"); exit(1); }

$hash = password_hash($wachtwoord, PASSWORD_DEFAULT);
$rol = isset($opties['beheerder']) ? 'beheerder' : ($g['rol'] ?? 'klant');
if ($g) {
    db()->prepare('UPDATE gebruikers SET wachtwoord = ?, rol = ? WHERE id = ?')->execute([$hash, $rol, $g['id']]);
    echo "Wachtwoord van $email is opnieuw ingesteld" . ($rol === 'beheerder' ? ' (beheerder)' : '') . ".\n";
} else {
    db()->prepare('INSERT INTO gebruikers (naam, email, wachtwoord, rol) VALUES (?, ?, ?, ?)')->execute([$naam, $email, $hash, $rol]);
    echo "Account $email is aangemaakt als $rol.\n";
}
