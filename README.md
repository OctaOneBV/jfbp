# jfbp.nl – fietsverhuur

PHP-website waarop klanten een account aanmaken, inloggen en een fiets huren:
naam van de huurder, afhaalplaats en -datum, terugbrengplaats en -datum, maat M, L of XL,
en optioneel een fietstocht met route op de kaart. Bij het ophalen scant de huurder de barcode (QR) op de fiets.
Elke fiets heeft een GPS-tracker: het beheerportaal toont live welke fiets vrij, verhuurd of verplaatst is,
en geeft een alarm (rood + e-mail) als een niet-verhuurde fiets van zijn vestiging verdwijnt.

- PHP 8.2+ met `pdo_mysql` en `curl`, MariaDB 10.5+/MySQL 8. Geen frameworks of Composer-packages.
- Webroot: `public/`. Code buiten de webroot: `src/`, `database/`, config.

## Opbouw

| Pad | Functie |
|---|---|
| `public/index.php` | Homepage met de maten en beschikbaarheid vandaag |
| `public/registreren.php` | Account aanmaken |
| `public/inloggen.php` / `uitloggen.php` | Inloggen (blokkade na 10 mislukte pogingen per IP in 15 min) |
| `public/reserveren.php` | Huurder, afhalen, terugbrengen, maat, fietstocht; tabel met beschikbaarheid komende 14 dagen |
| `public/account.php` | Overzicht van eigen reserveringen |
| `public/reservering.php` | Details van één reservering: toegewezen fietsnummer, route op de kaart en fietstijd |
| `public/scan.php` | Pagina achter de barcode: controleert de reservering en registreert het ophalen |
| `public/api/positie.php` | Ontvangt GPS-posities van de trackers (zie *GPS-trackers*) |
| `public/beheer/` | Beheerportaal met eigen inlog (zie *Beheerportaal*) |
| `bin/beheerder.php` | Commandoregel: account beheerder maken |
| `bin/wachtwoord.php` | Commandoregel: wachtwoord resetten of account aanmaken (vraagt het wachtwoord verborgen) |
| `bin/simulator.php` | GPS-simulator voor testen (niet op de live site gebruiken) |
| `src/fietsen.php` | Locatie per fiets, beschikbaarheid, toewijzen van een vrije fiets, scanlog |
| `src/beheer.php` | Opmaak en menu van het beheerportaal |
| `src/gps.php` | Posities verwerken, alarmen, status per fiets |
| `src/migraties.php` | Databasewijzigingen; worden automatisch uitgevoerd na een nieuwe versie |
| `src/mail.php` / `src/wachtwoord.php` | E-mail via SMTP, wachtwoord vergeten |
| `src/route.php` | Nominatim (plaatsnamen) en BRouter (fietsroute); fietstijd bij 15 km/u |
| `src/bootstrap.php` | Config, database, sessie, CSRF, rollen, opmaak. Constanten `MAX_HUURDAGEN`, `GEMIDDELDE_SNELHEID_KMH` |
| `database/schema.sql` | Tabellen, maten, 30 fietsen met willekeurige barcodes, 4 locaties |

### Fietsen en beschikbaarheid

- 30 fietsen: M-01 t/m M-10, L-01 t/m L-10, XL-01 t/m XL-10 (tabel `fietsen`). Elke fiets heeft
  een willekeurige code van 12 tekens; `schema.sql` maakt die bij installatie aan.
- De klant kiest een maat; de site wijst bij het reserveren een vrije fiets van die maat toe
  (bij voorkeur een fiets die het laatst op de afhaalplaats is teruggebracht).
- Een reservering bezet de fiets van de afhaaldatum **t/m** de terugbrengdatum. Overlappende
  reserveringen voor dezelfde fiets zijn niet mogelijk (vergrendeld in een transactie).
- **Locatie per fiets.** Elke fiets begint op zijn thuislocatie (`fietsen.thuis_locatie_id`, startverdeling 3/3/2/2
  per maat; pas aan naar de werkelijkheid). Na een verhuur staat hij vanaf de dag ná de terugbrengdatum op de
  terugbrenglocatie. Beheerders kunnen fietsen verplaatsen (tabel `verplaatsingen`).
- Een fiets wordt alleen toegewezen als hij op de afhaaldag op de afhaallocatie staat, en als een latere reservering
  van die fiets daarna nog aansluit. Een verplaatsing die een latere reservering zou breken, wordt geweigerd.

### Barcode en ophalen

- De QR-code op de fiets bevat `<basis_url>/scan.php?c=<code>`. Scannen met de gewone camera van de
  telefoon opent die pagina; niet ingelogd → eerst inloggen, daarna terug naar de fiets.
- Met "Fiets ophalen" legt de huurder vast dat hij de fiets heeft meegenomen (`reserveringen.opgehaald_op`).
  Dat kan alleen als de ingelogde klant een reservering heeft voor **deze** fiets die **vandaag** loopt.
  Elke scan komt in de tabel `scans`, ook geweigerde.
- Er is geen slotkoppeling meer (de pagina Sloten en `src/slot.php` zijn verwijderd). De oude tabel
  `slotvrijgaven` mag op een bestaande installatie blijven staan of met de hand worden verwijderd.
- Labels printen: beheerportaal → Fietsen → Barcodelabels printen. Zet eerst `basis_url` goed.

### GPS-trackers

- **Koppelen:** beheerportaal → Fietsen → kolom *GPS-tracker*: vul per fiets het ID van de tracker in (meestal het IMEI-nummer).
- **Vestigingen:** beheerportaal → *Vestigingen*: vul per vestiging de coördinaten en de straal
  (standaard 150 m) in. Een vestiging zonder coördinaten wordt niet bewaakt.
- **Posities insturen:** de tracker of het trackerplatform stuurt posities naar `<basis_url>/api/positie.php`,
  beveiligd met `tracker_token` uit de config (header `Authorization: Bearer …` of parameter `token=`).
  Ondersteund: JSON (`{"tracker":"…","lat":…,"lon":…,"tijd":"…","snelheid":…,"batterij":…}`, ook als lijst)
  en het OsmAnd-protocol (`?id=…&lat=…&lon=…&timestamp=…&speed=…&batt=…`) dat veel trackers en Traccar kennen.
  Zonder `tracker_token` staat ontvangen uit.
- **Alarm:** een fiets die vandaag niet verhuurd is en geen verplaatsing (transport) heeft, moet binnen de straal
  van zijn vestiging staan. Daarbuiten: rood in *Live*, een rode balk bovenaan elke beheerpagina en een e-mail aan
  alle beheerders (als SMTP is ingesteld). Het alarm blijft staan tot een beheerder het afhandelt.
- **Duiding van een alarm** (op de fietspagina en in de mail), op basis van de huur vlak ervoor en erna
  (marge `ALARM_MARGE_DAGEN` = 1 dag in `src/gps.php`): *Huurder te laat* (huur eindigde kort ervoor),
  *Huurder te vroeg* (huur begint kort erna) of *Mogelijke diefstal* (geen huur in de buurt). Met contactgegevens
  van die huurders, zodat je direct kunt bellen.
- **Kleuren in het hele beheer:** groen = vrij, blauw = verhuurd (ook ophalen/terugbrengen), geel = huurder te vroeg
  of te laat, rood = mogelijke diefstal, oranje = in reparatie; paars = transport, grijs = geen tracker. Gestreept = al langer dan `tracker_stil_minuten` geen positie.
- **Privacy:** tijdens de huurperiode is de positie van de fiets ook die van de huurder. Verhuurde fietsen staan daarom
  niet op de vestigingskaart; op de fietspagina alleen de huidige positie (een route alleen bij een alarm of als de fiets
  niet verhuurd is); posities worden na 90 dagen verwijderd. Laat de privacyverklaring (tekst staat klaar, met
  `[Laten controleren]`) en de grondslag/DPIA controleren vóór de trackers in gebruik gaan.
- **Testen zonder trackers:** `php bin/simulator.php --koppel` (testtrackers + stadscentra als coördinaten),
  daarna `php bin/simulator.php --diefstal=M-03`. Alleen lokaal of op een testomgeving.

### Beheerportaal

Inloggen op `/beheer/` (alleen accounts met de rol *beheerder*; klanten krijgen geen toegang).

| Pagina | Wat je ziet |
|---|---|
| **Live** | Drie niveaus. 1) Alle vestigingen als tegels en op de kaart, alarm in rood bovenaan, plus de open alarmen met duiding. 2) Klik op een vestiging: de fietsen in kleur (alarm eerst), filter op status, kaart met de straal, ophalen/terugbrengen van vandaag. 3) Klik op een fiets: alarm met duiding en de huurders ervoor/erna, spoor van 24 uur, reserveringen, alarmhistorie. Zoeken op fietsnummer of tracker-ID kan overal. |
| **Tijdbalk** | Week (ma–zo) met per fiets de verhuurblokken, filter op vestiging, maat en fietsnummer; daaronder vrije fietsen per locatie per dag |
| **Beschikbaarheid** | Elke willekeurige dag: vrije fietsen per locatie en maat, ophalen/terugbrengen, welke fietsnummers er staan |
| **Huurders** | Zoeken op periode, naam/e-mail/fiets, locatie en maat; details per reservering met scans; export naar CSV (Excel) |
| **Statistiek** | Bezetting per week of maand (gerealiseerd en gepland), per weekdag, per locatie en maat, drukste dagen |
| **Fietsen** | Status vandaag (filter op vestiging, maat, nummer), onderhoud aan/uit, fietsen verplaatsen, GPS-tracker koppelen, laatste verplaatsingen en scans, QR-labels per selectie |
| **Vestigingen** | Vestigingen toevoegen en bewerken: naam, adres, coördinaten, bewaakte straal, actief |
| **Demodata** | Voorbeelddata vullen (10 demohuurders met reserveringen rond december, 5 probleemgevallen) en in één klik weer verwijderen. Demo-records zijn gemarkeerd (`demo = 1`, naam eindigt op "(demo)"); er gaan geen e-mails uit |
| **Beheerders** | Nieuw beheerdersaccount aanmaken, een bestaand account beheerder maken, beheerrechten intrekken (niet je eigen) |

De eerste beheerder maak je op de commandoregel (eerst gewoon registreren op de website). Daarna kan een beheerder andere beheerders aanmaken via de pagina Beheerders.

    php bin/beheerder.php naam@voorbeeld.nl

## E-mail en wachtwoord vergeten

Op `/wachtwoord-vergeten.php` vraagt een klant of beheerder een resetlink aan (60 minuten geldig, werkt één keer).
De webserver heeft geen eigen mailserver, dus de site verstuurt via SMTP bij een externe mailprovider.
Zet daarvoor in `config.local.php` op de server:

    'mail_van'         => 'noreply@jfbp.nl',
    'smtp_host'        => 'smtp.<provider>',
    'smtp_poort'       => 587,
    'smtp_beveiliging' => 'starttls',   // of 'ssl' met poort 465
    'smtp_gebruiker'   => '...',
    'smtp_wachtwoord'  => '...',
    'geheim'           => '<lange willekeurige tekst>',   // optioneel, maakt resetlinks extra sterk

Zonder `smtp_host` staat mail uit en meldt de pagina dat aanvragen per e-mail nog niet kan.
Zorg dat het afzenderdomein SPF/DKIM heeft bij de provider, anders komt de mail in de spam.

## Beveiliging

- Alle databasequery's gebruiken prepared statements; alle uitvoer gaat door `e()`; elk formulier heeft een CSRF-token.
- Headers (src/bootstrap.php): strikte Content-Security-Policy (geen inline scripts), HSTS (1 jaar, alleen via https),
  X-Frame-Options, nosniff, Referrer-Policy, Cross-Origin-Opener-Policy en een Permissions-Policy die camera, microfoon,
  locatie en betalingen in de browser uitzet.
- Sessiecookie: Secure, HttpOnly, SameSite=Lax, strict mode. Na inloggen een nieuwe sessie-id.
- Sessies verlopen na 2 uur niets doen of uiterlijk na 12 uur. Een gewijzigd wachtwoord (resetlink of `bin/wachtwoord.php`)
  maakt alle bestaande sessies van dat account ongeldig.
- Maximaal 10 mislukte inlogpogingen, resetaanvragen of registraties per IP-adres per 15 minuten.
- Klanten zien alleen hun eigen reserveringen; het beheer vereist de rol beheerder.
- Mijn gegevens (`/gegevens.php`): klanten wijzigen zelf naam, adres en telefoon. Een nieuw e-mailadres of wachtwoord
  vraagt om het huidige wachtwoord; het oude adres krijgt daar een melding van, en andere apparaten worden uitgelogd.

## Installatie (server)

1. Maak een lege MariaDB-database en -gebruiker aan, en voer `database/schema.sql` uit.
2. Zet de databasegegevens in `/srv/klanten/jfbp/config.local.php` (zie `config.example.php`):
   buiten de uitrolmap en binnen de open_basedir van de PHP-pool. Rechten: `root:k-jfbp`, `640`.
   Andere plek? Verwijs ernaar met de omgevingsvariabele `JFBP_CONFIG`.
3. Webroot naar `public/` (Raziel-type *php*).
4. Route en kaart gebruiken standaard de openbare servers van OpenStreetMap (Nominatim, kaarttegels)
   en brouter.de. Die zijn bedoeld voor licht gebruik; lees de gebruiksvoorwaarden en zet bij meer
   verkeer eigen servers neer (zie *Fietstocht*). Stel in productie een herkenbare User-Agent met
   contactadres in via `JFBP_ROUTE_USER_AGENT` (vereist door Nominatim).

## Fietstocht

Bij het reserveren kan de klant een vertrek- en aankomstplaats invullen. Na het reserveren toont
`reservering.php` de fietsroute op een kaart, met de afstand en de fietstijd bij een gemiddelde
snelheid van 15 km/u (constante `GEMIDDELDE_SNELHEID_KMH`).
Alles is open source, er wordt geen Google gebruikt:

| Onderdeel | Dienst | Standaard | Instelling |
|---|---|---|---|
| Plaatsnaam → coördinaten | Nominatim | nominatim.openstreetmap.org | `JFBP_GEOCODER_URL` |
| Route en afstand | BRouter (profiel *trekking*) | brouter.de | `JFBP_ROUTING_URL` |
| Kaart | Leaflet 1.9.4 (lokaal in `public/assets/leaflet`) + OSM-tegels | tile.openstreetmap.org | `tegel_url` in config |

- Coördinaten worden 90 dagen bewaard in `geocache`; afstand en routelijn één keer per reservering.
- Nominatim staat maximaal 1 verzoek per seconde toe; de code wacht daar zelf op.
- Gebruiksvoorwaarden: https://operations.osmfoundation.org/policies/nominatim/ en
  https://operations.osmfoundation.org/policies/tiles/
- Voor productie met meer verkeer: draai BRouter zelf (Java, met de segmentbestanden voor NL/BE)
  en eventueel Nominatim, of kies een Europese aanbieder van kaarttegels.
