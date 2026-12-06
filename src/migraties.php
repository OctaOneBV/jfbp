<?php
declare(strict_types=1);

// Databasewijzigingen na de eerste installatie (database/schema.sql).
//
// De site voert openstaande migraties zelf uit bij het eerste verzoek na een nieuwe versie,
// zodat er op de server niemand met de hand SQL hoeft te draaien. Elke migratie is zo geschreven
// dat hij veilig nog eens kan worden uitgevoerd (IF NOT EXISTS). Voeg nieuwe migraties alleen
// achteraan toe en wijzig nooit een bestaande.

const MIGRATIES = [
    1 => [
        // GPS-trackers: positie van de vestiging en toegestane straal.
        "ALTER TABLE locaties
           ADD COLUMN IF NOT EXISTS lat DECIMAL(9,6) NULL,
           ADD COLUMN IF NOT EXISTS lon DECIMAL(9,6) NULL,
           ADD COLUMN IF NOT EXISTS straal_m SMALLINT UNSIGNED NOT NULL DEFAULT 150",
        // Per fiets: tracker en laatst bekende positie.
        "ALTER TABLE fietsen
           ADD COLUMN IF NOT EXISTS tracker_id   VARCHAR(64)  NULL,
           ADD COLUMN IF NOT EXISTS pos_lat      DECIMAL(9,6) NULL,
           ADD COLUMN IF NOT EXISTS pos_lon      DECIMAL(9,6) NULL,
           ADD COLUMN IF NOT EXISTS pos_tijd     DATETIME     NULL,
           ADD COLUMN IF NOT EXISTS pos_batterij TINYINT UNSIGNED NULL",
        "CREATE UNIQUE INDEX IF NOT EXISTS uq_fiets_tracker ON fietsen (tracker_id)",
        // Ontvangen posities (geschiedenis, wordt na 90 dagen opgeruimd).
        "CREATE TABLE IF NOT EXISTS posities (
           id        BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
           fiets_id  INT UNSIGNED NOT NULL,
           tijd      DATETIME     NOT NULL,
           lat       DECIMAL(9,6) NOT NULL,
           lon       DECIMAL(9,6) NOT NULL,
           snelheid  DECIMAL(5,1) NULL,
           batterij  TINYINT UNSIGNED NULL,
           ontvangen_op DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
           CONSTRAINT fk_pos_fiets FOREIGN KEY (fiets_id) REFERENCES fietsen(id),
           INDEX idx_pos_fiets_tijd (fiets_id, tijd)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        // Alarm: een niet-verhuurde fiets is buiten de straal van zijn vestiging gekomen.
        "CREATE TABLE IF NOT EXISTS alarmen (
           id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
           fiets_id        INT UNSIGNED NOT NULL,
           locatie_id      INT UNSIGNED NULL,
           begin           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
           laatste_positie DATETIME     NOT NULL,
           lat             DECIMAL(9,6) NOT NULL,
           lon             DECIMAL(9,6) NOT NULL,
           afstand_m       INT UNSIGNED NOT NULL,
           max_afstand_m   INT UNSIGNED NOT NULL,
           status          ENUM('open','afgehandeld') NOT NULL DEFAULT 'open',
           afgehandeld_door INT UNSIGNED NULL,
           afgehandeld_op  DATETIME     NULL,
           notitie         VARCHAR(500) NULL,
           CONSTRAINT fk_alarm_fiets   FOREIGN KEY (fiets_id)   REFERENCES fietsen(id),
           CONSTRAINT fk_alarm_locatie FOREIGN KEY (locatie_id) REFERENCES locaties(id),
           CONSTRAINT fk_alarm_door    FOREIGN KEY (afgehandeld_door) REFERENCES gebruikers(id) ON DELETE SET NULL,
           INDEX idx_alarm_status (status, fiets_id)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ],
    2 => [
        // Demodata (beheer → Demodata) herkenbaar maken, zodat die in één keer weer te verwijderen is.
        'ALTER TABLE gebruikers    ADD COLUMN IF NOT EXISTS demo TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE reserveringen ADD COLUMN IF NOT EXISTS demo TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE alarmen       ADD COLUMN IF NOT EXISTS demo TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE posities      ADD COLUMN IF NOT EXISTS demo TINYINT(1) NOT NULL DEFAULT 0',
    ],
    3 => [
        // Demovestigingen en -fietsen (beheer → Demodata); klanten zien die niet.
        'ALTER TABLE locaties ADD COLUMN IF NOT EXISTS demo TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE fietsen  ADD COLUMN IF NOT EXISTS demo TINYINT(1) NOT NULL DEFAULT 0',
    ],
    4 => [
        // Mijn gegevens: adres van de huurder (optioneel).
        "ALTER TABLE gebruikers
           ADD COLUMN IF NOT EXISTS adres      VARCHAR(150) NULL,
           ADD COLUMN IF NOT EXISTS postcode   VARCHAR(10)  NULL,
           ADD COLUMN IF NOT EXISTS woonplaats VARCHAR(80)  NULL",
    ],
];

/** Voert openstaande migraties uit. Fouten worden gelogd; de site blijft dan op de oude versie draaien. */
function migreer(): void
{
    $doel = max(array_keys(MIGRATIES));
    try {
        $pdo = db();
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_versie (versie INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        $huidig = (int) $pdo->query('SELECT COALESCE(MAX(versie), 0) FROM schema_versie')->fetchColumn();
        if ($huidig >= $doel) {
            return;
        }
        // Maar één verzoek tegelijk mag migreren.
        if (!(int) $pdo->query("SELECT GET_LOCK('jfbp_migratie', 10)")->fetchColumn()) {
            return;
        }
        try {
            $huidig = (int) $pdo->query('SELECT COALESCE(MAX(versie), 0) FROM schema_versie')->fetchColumn();
            foreach (MIGRATIES as $versie => $opdrachten) {
                if ($versie <= $huidig) { continue; }
                foreach ($opdrachten as $sql) {
                    $pdo->exec($sql);
                }
                $pdo->prepare('INSERT INTO schema_versie (versie) VALUES (?)')->execute([$versie]);
                error_log("Database bijgewerkt naar versie $versie");
            }
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('jfbp_migratie')");
        }
    } catch (PDOException $ex) {
        error_log('Migratie mislukt: ' . $ex->getMessage());
    }
}

function schema_versie(): int
{
    static $v = null;
    return $v ??= (int) db()->query('SELECT COALESCE(MAX(versie), 0) FROM schema_versie')->fetchColumn();
}
