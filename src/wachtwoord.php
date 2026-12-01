<?php
declare(strict_types=1);

// Wachtwoord vergeten: resetlink per e-mail.
//
// De link bevat geen opgeslagen token maar een handtekening (HMAC) over gebruiker + vervaltijd,
// met de huidige wachtwoordhash als sleutel. Daardoor:
//  - is er geen extra databasetabel nodig;
//  - werkt een link maar één keer: na het instellen van een nieuw wachtwoord verandert de hash
//    en is elke eerdere link ongeldig;
//  - kan niemand zonder toegang tot de database een geldige link maken.

const RESET_GELDIG_MINUTEN = 60;

function reset_handtekening(array $g, int $tot): string
{
    global $config;
    return hash_hmac('sha256', $g['id'] . '|' . $tot . '|' . $g['email'], $config['geheim'] . $g['wachtwoord']);
}

function reset_link(array $g): string
{
    global $config;
    $tot = time() + RESET_GELDIG_MINUTEN * 60;
    return rtrim($config['basis_url'], '/') . '/wachtwoord-herstellen.php?'
        . http_build_query(['id' => $g['id'], 'tot' => $tot, 'h' => reset_handtekening($g, $tot)]);
}

/** Gebruiker bij een geldige resetlink, anders null. */
function reset_gebruiker(int $id, int $tot, string $handtekening): ?array
{
    if ($id <= 0 || $tot < time() || $tot > time() + RESET_GELDIG_MINUTEN * 60 + 60 || strlen($handtekening) !== 64) {
        return null;
    }
    $st = db()->prepare('SELECT id, naam, email, wachtwoord, rol FROM gebruikers WHERE id = ?');
    $st->execute([$id]);
    $g = $st->fetch();
    return $g && hash_equals(reset_handtekening($g, $tot), $handtekening) ? $g : null;
}

/**
 * Verstuurt een resetlink als het adres bestaat. Geeft altijd dezelfde uitkomst terug,
 * zodat niet te achterhalen is welke e-mailadressen een account hebben.
 * @return string|null foutmelding (alleen bij te veel aanvragen), anders null
 */
function reset_aanvragen(string $email): ?string
{
    global $config;
    $ip = client_ip();
    $st = db()->prepare('SELECT COUNT(*) FROM inlogpogingen WHERE ip = ? AND tijd > NOW() - INTERVAL ? MINUTE');
    $st->execute([$ip, BLOKKEER_MINUTEN]);
    if ((int) $st->fetchColumn() >= MAX_POGINGEN) {
        return 'Te veel pogingen. Probeer het over ' . BLOKKEER_MINUTEN . ' minuten opnieuw.';
    }
    // Elke aanvraag telt mee voor de limiet, zodat niemand de site kan gebruiken om mail te spammen.
    db()->prepare('INSERT INTO inlogpogingen (ip) VALUES (?)')->execute([$ip]);

    $st = db()->prepare('SELECT id, naam, email, wachtwoord FROM gebruikers WHERE email = ?');
    $st->execute([$email]);
    if ($g = $st->fetch()) {
        $tekst = "Hallo {$g['naam']},\n\n"
            . "Je hebt gevraagd om een nieuw wachtwoord voor je account bij {$config['sitenaam']}.\n"
            . "Kies een nieuw wachtwoord via deze link:\n\n"
            . reset_link($g) . "\n\n"
            . 'De link is ' . RESET_GELDIG_MINUTEN . " minuten geldig en werkt maar één keer.\n\n"
            . "Heb je dit niet zelf aangevraagd? Dan kun je deze mail negeren; je wachtwoord blijft hetzelfde.\n\n"
            . "Met vriendelijke groet,\n{$config['sitenaam']}\n";
        if (!verstuur_mail($g['email'], 'Nieuw wachtwoord instellen', $tekst)) {
            error_log('Resetlink niet verstuurd voor gebruiker ' . $g['id']);
        }
    }
    return null;
}
