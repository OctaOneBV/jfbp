<?php
declare(strict_types=1);

// Opmaak van het beheerportaal (/beheer/).

const BEHEER_MENU = [
    'live'           => ['/beheer/live.php', 'Live'],
    'tijdbalk'       => ['/beheer/', 'Tijdbalk'],
    'beschikbaarheid'=> ['/beheer/beschikbaarheid.php', 'Beschikbaarheid'],
    'huurders'       => ['/beheer/huurders.php', 'Huurders'],
    'statistiek'     => ['/beheer/statistiek.php', 'Statistiek'],
    'fietsen'        => ['/beheer/fietsen.php', 'Fietsen'],
    'vestigingen'    => ['/beheer/vestigingen.php', 'Vestigingen'],
    'beheerders'     => ['/beheer/beheerders.php', 'Beheerders'],
    'demodata'       => ['/beheer/demodata.php', 'Demodata'],
];

function beheer_kop(string $titel, string $actief, string $extra = ''): void
{
    global $config;
    $g = gebruiker();
    ?>
<!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title><?= e($titel) ?> · Beheer · <?= e($config['sitenaam']) ?></title>
<link rel="stylesheet" href="<?= asset('style.css') ?>">
<link rel="stylesheet" href="<?= asset('beheer.css') ?>">
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<?php if ($extra === 'labels'): ?>
<script src="/assets/qrcode/qrcode.min.js" defer></script>
<script src="<?= asset('labels.js') ?>" defer></script>
<?php elseif ($extra === 'live'): ?>
<link rel="stylesheet" href="/assets/leaflet/leaflet.css">
<script src="/assets/leaflet/leaflet.js" defer></script>
<script src="<?= asset('live.js') ?>" defer></script>
<?php endif; ?>
</head>
<body class="beheer">
<header class="beheer-kop">
  <div class="wrap breed">
    <a class="logo" href="/beheer/">JFBP <span>Beheer</span></a>
    <?php if ($g && $g['rol'] === 'beheerder'): ?>
      <nav aria-label="Beheer">
        <?php foreach (BEHEER_MENU as $sleutel => [$url, $label]): ?>
          <a href="<?= $url ?>" <?= $sleutel === $actief ? 'aria-current="page"' : '' ?>><?= $label ?></a>
        <?php endforeach; ?>
        <span class="wie"><?= e($g['naam']) ?></span>
        <a href="/" class="naar-site">Website</a>
        <form method="post" action="/uitloggen.php" class="inline"><?= csrf_veld() ?><button class="link">Uitloggen</button></form>
      </nav>
    <?php endif; ?>
  </div>
</header>
<?php if ($g && $g['rol'] === 'beheerder' && ($n = aantal_open_alarmen()) > 0): ?>
  <div class="alarmbalk" role="alert"><div class="wrap breed">
    <strong>Alarm:</strong> <?= $n ?> fiets<?= $n === 1 ? '' : 'en' ?> verplaatst zonder verhuur.
    <?php if ($actief !== 'live'): ?><a href="/beheer/live.php">Bekijk in Live</a><?php endif; ?>
  </div></div>
<?php endif; ?>
<main class="wrap breed inhoud">
<?php
    if ($f = flash()) {
        echo '<p class="melding ' . e($f['soort']) . '" role="status">' . e($f['tekst']) . '</p>';
    }
}

function beheer_voet(): void
{
    ?>
</main>
</body>
</html>
<?php
}

/** Filter op vestiging, maat en zoekterm (fietsnummer of tracker) uit GET, voor lange fietslijsten. */
function fietsfilter(): array
{
    $v = (int) ($_GET['v'] ?? 0);
    return [
        'v' => isset(array_column(locaties(), 'naam', 'id')[$v]) ? $v : 0,
        'maat' => in_array($_GET['maat'] ?? '', array_column(maten(), 'maat'), true) ? $_GET['maat'] : '',
        'q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 64),
    ];
}

function fietsfilter_past(array $filter, array $f, ?string $tracker = null): bool
{
    return (!$filter['v'] || (int) $f['locatie_id'] === $filter['v'])
        && ($filter['maat'] === '' || $f['maat'] === $filter['maat'])
        && ($filter['q'] === '' || stripos($f['nummer'], $filter['q']) !== false || ($tracker !== null && stripos($tracker, $filter['q']) !== false));
}

/** Querystring van het filter, voor links en terugsturen na een formulier. */
function fietsfilter_query(array $filter, array $extra = []): string
{
    $q = http_build_query(array_filter($filter + $extra));
    return $q === '' ? '' : '?' . $q;
}

/** Filtervelden (vestiging, maat, zoeken) voor in een <form method="get">. */
function fietsfilter_velden(array $filter): void
{ ?>
  <label>Vestiging
    <select name="v">
      <option value="">Alle vestigingen</option>
      <?php foreach (locaties() as $l): ?><option value="<?= (int) $l['id'] ?>" <?= $filter['v'] === (int) $l['id'] ? 'selected' : '' ?>><?= e($l['naam']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Maat
    <select name="maat">
      <option value="">Alle maten</option>
      <?php foreach (maten() as $m): ?><option value="<?= e($m['maat']) ?>" <?= $filter['maat'] === $m['maat'] ? 'selected' : '' ?>><?= e($m['maat']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Fiets <input name="q" value="<?= e($filter['q']) ?>" placeholder="nummer of tracker" size="14"></label>
<?php }

/** Korte locatienaam voor in krappe cellen (eerste 3 letters). */
function kort(string $naam): string
{
    return mb_substr($naam, 0, 3);
}

/** Datum uit GET met standaardwaarde. */
function get_datum(string $sleutel, DateTimeImmutable $standaard): DateTimeImmutable
{
    return geldige_datum((string) ($_GET[$sleutel] ?? '')) ?? $standaard;
}
