<?php
// Kopieer naar config.local.php (buiten de webroot, staat in .gitignore) of zet het pad
// in de omgevingsvariabele JFBP_CONFIG. Zet dit bestand NOOIT in git of in een chat.
return [
    'db_dsn'  => 'mysql:host=localhost;dbname=jfbp;charset=utf8mb4',
    'db_user' => 'jfbp',
    'db_pass' => 'VUL-HIER-HET-WACHTWOORD-IN',
    // Route en kaart (optioneel aanpassen, zie README > Fietstocht):
    // 'geocoder_url'     => 'https://nominatim.openstreetmap.org/search',
    // 'routing_url'      => 'https://brouter.de/brouter',
    // 'route_user_agent' => 'fietsverhuur-website/1.0 (contact: [e-mailadres])',
    // 'tegel_url'        => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
    // Adres dat in de barcodes op de fietsen komt (pas aan vóór het printen van de labels):
    // 'basis_url'        => 'https://jfbp.nl',
    // GPS-trackers, zie src/gps.php en README. Lange willekeurige sleutel, bijv. uit: openssl rand -hex 32
    // 'tracker_token'        => 'ZET-HIER-EEN-LANGE-WILLEKEURIGE-SLEUTEL',
    // 'tracker_stil_minuten' => 60,
    // E-mail (alarmmeldingen, wachtwoord vergeten), zie README:
    // 'mail_van' => 'noreply@jfbp.nl', 'smtp_host' => '…', 'smtp_poort' => 587, 'smtp_beveiliging' => 'starttls',
    // 'smtp_gebruiker' => '…', 'smtp_wachtwoord' => '…',
];
