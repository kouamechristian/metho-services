<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Pôle Location : réservations de véhicules.
 */
final class Version20260801000007 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de la table reservation';
    }

    public function up(Schema $schema): void
    {
        // Les colonnes periode_* portent l'objet embarqué Periode, bornes
        // semi-ouvertes `[début, fin[` ; les colonnes tarif_* portent
        // MontantFige, recopié à l'engagement et jamais relu depuis la formule.
        $this->addSql(<<<'SQL'
            CREATE TABLE reservation (
                id INT AUTO_INCREMENT NOT NULL,
                vehicule_id INT NOT NULL,
                client_id INT NOT NULL,
                chauffeur_id INT DEFAULT NULL,
                avec_chauffeur TINYINT(1) NOT NULL,
                caution INT DEFAULT NULL,
                statut VARCHAR(20) NOT NULL,
                date_creation DATETIME NOT NULL,
                periode_debut DATETIME NOT NULL,
                periode_fin DATETIME NOT NULL,
                tarif_montant INT NOT NULL,
                tarif_libelle VARCHAR(255) NOT NULL,
                tarif_formule_id INT DEFAULT NULL,
                tarif_palier_id INT DEFAULT NULL,
                tarif_date_application DATETIME NOT NULL,
                INDEX IDX_42C849554A4A3511 (vehicule_id),
                INDEX IDX_42C8495519EB6921 (client_id),
                INDEX IDX_42C8495585C0B3BE (chauffeur_id),
                INDEX idx_reservation_statut (statut, periode_debut),
                INDEX idx_reservation_vehicule (vehicule_id, periode_debut, periode_fin),
                INDEX idx_reservation_chauffeur (chauffeur_id, statut),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        // RESTRICT : un véhicule qui porte des réservations ne quitte pas le
        // parc, et une fiche client qui a loué reste en place — l'historique
        // de location doit demeurer lisible.
        $this->addSql(<<<'SQL'
            ALTER TABLE reservation
                ADD CONSTRAINT FK_42C849554A4A3511
                FOREIGN KEY (vehicule_id) REFERENCES vehicule (id) ON DELETE RESTRICT
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE reservation
                ADD CONSTRAINT FK_42C8495519EB6921
                FOREIGN KEY (client_id) REFERENCES client (id) ON DELETE RESTRICT
        SQL);

        // La réservation survit au départ du chauffeur : elle est désaffectée
        // et devra être réattribuée avant le départ du véhicule.
        $this->addSql(<<<'SQL'
            ALTER TABLE reservation
                ADD CONSTRAINT FK_42C8495585C0B3BE
                FOREIGN KEY (chauffeur_id) REFERENCES agent (id) ON DELETE SET NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE reservation DROP FOREIGN KEY FK_42C8495585C0B3BE');
        $this->addSql('ALTER TABLE reservation DROP FOREIGN KEY FK_42C8495519EB6921');
        $this->addSql('ALTER TABLE reservation DROP FOREIGN KEY FK_42C849554A4A3511');
        $this->addSql('DROP TABLE reservation');
    }
}
