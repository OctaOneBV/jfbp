<?php
declare(strict_types=1);

// E-mail versturen (alleen platte tekst). Er draait geen mailserver op de webserver, dus de site
// verstuurt via SMTP bij een externe mailprovider. Instellingen in config.local.php:
//
//   'mail_modus'       => 'smtp',              // 'smtp', 'bestand' (testen: schrijft naar mail_bestand) of 'uit'
//   'mail_van'         => 'noreply@jfbp.nl',   // afzender; moet bij de provider zijn toegestaan (SPF/DKIM)
//   'smtp_host'        => 'smtp.voorbeeld.nl',
//   'smtp_poort'       => 587,
//   'smtp_beveiliging' => 'starttls',          // 'starttls' (poort 587) of 'ssl' (poort 465)
//   'smtp_gebruiker'   => '...',
//   'smtp_wachtwoord'  => '...',               // alleen in de config op de server, nooit in de repo
//
// Zonder instellingen staat mail 'uit': er wordt niets verstuurd, alleen gelogd dat het niet kon.

/** @return bool true als de mail is afgeleverd bij de SMTP-server (of in het testbestand staat) */
function verstuur_mail(string $aan, string $onderwerp, string $tekst): bool
{
    global $config;
    if (!filter_var($aan, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $van = $config['mail_van'];
    $bericht = mail_opmaken($van, $config['sitenaam'], $aan, $onderwerp, $tekst);

    try {
        switch ($config['mail_modus']) {
            case 'smtp':
                smtp_verstuur($van, $aan, $bericht);
                return true;
            case 'bestand':
                return file_put_contents($config['mail_bestand'], $bericht . "\r\n\r\n", FILE_APPEND | LOCK_EX) !== false;
            default:
                error_log('Mail niet verstuurd: geen mailinstellingen (mail_modus = uit)');
                return false;
        }
    } catch (RuntimeException $ex) {
        error_log('Mail niet verstuurd: ' . $ex->getMessage());
        return false;
    }
}

function mail_opmaken(string $van, string $naam, string $aan, string $onderwerp, string $tekst): string
{
    $kop = fn (string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
    $domein = substr(strrchr($van, '@') ?: '@jfbp.nl', 1);
    return implode("\r\n", [
        'Date: ' . date(DATE_RFC2822),
        'From: ' . $kop($naam) . ' <' . $van . '>',
        'To: <' . $aan . '>',
        'Subject: ' . $kop($onderwerp),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domein . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        'Auto-Submitted: auto-generated',
        '',
        rtrim(chunk_split(base64_encode($tekst), 76, "\r\n")),
    ]);
}

/** Minimale SMTP-client met STARTTLS of SSL en AUTH LOGIN. Gooit RuntimeException bij een fout. */
function smtp_verstuur(string $van, string $aan, string $bericht): void
{
    global $config;
    $beveiliging = $config['smtp_beveiliging'];
    $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $config['smtp_host']]]);
    $adres = ($beveiliging === 'ssl' ? 'ssl://' : 'tcp://') . $config['smtp_host'] . ':' . (int) $config['smtp_poort'];
    $fp = @stream_socket_client($adres, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
    if (!$fp) {
        throw new RuntimeException("SMTP-verbinding met $adres mislukt: $errstr");
    }
    stream_set_timeout($fp, 15);

    $lees = function (int $verwacht) use ($fp): string {
        $antwoord = '';
        while (($regel = fgets($fp, 1024)) !== false) {
            $antwoord .= $regel;
            if (strlen($regel) < 4 || $regel[3] === ' ') { break; }
        }
        if ((int) substr($antwoord, 0, 3) !== $verwacht) {
            throw new RuntimeException('SMTP: onverwacht antwoord ' . trim($antwoord));
        }
        return $antwoord;
    };
    $stuur = function (string $regel, int $verwacht) use ($fp, $lees): string {
        fwrite($fp, $regel . "\r\n");
        return $lees($verwacht);
    };

    try {
        $lees(220);
        $ehlo = 'EHLO ' . (parse_url($config['basis_url'], PHP_URL_HOST) ?: 'localhost');
        $stuur($ehlo, 250);
        if ($beveiliging === 'starttls') {
            $stuur('STARTTLS', 220);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException('SMTP: STARTTLS mislukt');
            }
            $stuur($ehlo, 250);
        }
        if ($config['smtp_gebruiker'] !== '') {
            $stuur('AUTH LOGIN', 334);
            $stuur(base64_encode($config['smtp_gebruiker']), 334);
            $stuur(base64_encode($config['smtp_wachtwoord']), 235);
        }
        $stuur('MAIL FROM:<' . $van . '>', 250);
        $stuur('RCPT TO:<' . $aan . '>', 250);
        $stuur('DATA', 354);
        // Regels die met een punt beginnen verdubbelen (dot-stuffing).
        $stuur(preg_replace('/^\./m', '..', $bericht) . "\r\n.", 250);
        $stuur('QUIT', 221);
    } finally {
        fclose($fp);
    }
}
