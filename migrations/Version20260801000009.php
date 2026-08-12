<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Règlements clients, tous pôles confondus.
 */
final class Version20260801000009 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de la table paiement';
    }

    public function up(Schema $schema): void
    {
        // Rattachement polymorphe par trois clés étrangères nullables : une et
        // une seule est renseignée, la contrainte étant vérifiée à la
        // validation (App\Entity\Paiement::validerRattachement). Le couple
        // (moyen, référence) est unique : une même transaction d'opérateur ne
        // peut pas être encaissée deux fois. MySQL n'applique pas l'unicité
        // aux lignes dont une colonne est NULL — les espèces, sans référence,
        // ne sont donc pas concernées.
        $this->addSql(<<<'SQL'
            CREATE TABLE paiement (
                id INT AUTO_INCREMENT NOT NULL,
                commande_marche_id INT DEFAULT NULL,
                prestation_id INT DEFAULT NULL,
                reservation_id INT DEFAULT NULL,
                montant INT NOT NULL,
                moyen VARCHAR(20) NOT NULL,
                type VARCHAR(20) NOT NULL,
                reference_transaction VARCHAR(100) DEFAULT NULL,
                date DATETIME NOT NULL,
                statut VARCHAR(20) NOT NULL,
                date_enregistrement DATETIME NOT NULL,
                INDEX IDX_B1DC7A1E8E451353 (commande_marche_id),
                INDEX IDX_B1DC7A1E9E45C554 (prestation_id),
                INDEX IDX_B1DC7A1EB83297E7 (reservation_id),
                INDEX idx_paiement_statut (statut, date),
                INDEX idx_paiement_commande (commande_marche_id, statut),
                INDEX idx_paiement_prestation (prestation_id, statut),
                INDEX idx_paiement_reservation (reservation_id, statut),
                UNIQUE INDEX uniq_paiement_reference (moyen, reference_transaction),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        // RESTRICT sur les trois : un dossier qui porte des règlements ne
        // disparaît pas. L'historique de caisse doit rester lisible.
        $this->addSql(<<<'SQL'
            ALTER TABLE paiement
                ADD CONSTRAINT FK_B1DC7A1E8E451353
                FOREIGN KEY (commande_marche_id) REFERENCES commande_marche (id) ON DELETE RESTRICT
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE paiement
                ADD CONSTRAINT FK_B1DC7A1E9E45C554
                FOREIGN KEY (prestation_id) REFERENCES prestation (id) ON DELETE RESTRICT
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE paiement
                ADD CONSTRAINT FK_B1DC7A1EB83297E7
                FOREIGN KEY (reservation_id) REFERENCES reservation (id) ON DELETE RESTRICT
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE paiement DROP FOREIGN KEY FK_B1DC7A1EB83297E7');
        $this->addSql('ALTER TABLE paiement DROP FOREIGN KEY FK_B1DC7A1E9E45C554');
        $this->addSql('ALTER TABLE paiement DROP FOREIGN KEY FK_B1DC7A1E8E451353');
        $this->addSql('DROP TABLE paiement');
    }
}
