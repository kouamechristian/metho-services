<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tarification paramétrable : formules, paliers et historique des montants.
 */
final class Version20260801000003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création des tables formule, palier_tarifaire et tarif_historique';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE formule (
                id INT AUTO_INCREMENT NOT NULL,
                libelle VARCHAR(150) NOT NULL,
                pole VARCHAR(20) NOT NULL,
                type_tarif VARCHAR(20) NOT NULL,
                montant INT NOT NULL,
                actif TINYINT(1) NOT NULL,
                description LONGTEXT DEFAULT NULL,
                UNIQUE INDEX uniq_formule_libelle_pole (libelle, pole),
                INDEX idx_formule_pole (pole, actif),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE palier_tarifaire (
                id INT AUTO_INCREMENT NOT NULL,
                formule_id INT NOT NULL,
                libelle VARCHAR(100) NOT NULL,
                montant INT NOT NULL,
                valeur_min INT DEFAULT NULL,
                valeur_max INT DEFAULT NULL,
                position INT NOT NULL,
                actif TINYINT(1) NOT NULL,
                INDEX IDX_AECB44F12A68F4D1 (formule_id),
                INDEX idx_palier_formule (formule_id, position),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE tarif_historique (
                id INT AUTO_INCREMENT NOT NULL,
                formule_id INT NOT NULL,
                palier_id INT DEFAULT NULL,
                montant INT NOT NULL,
                date_debut DATETIME NOT NULL,
                date_fin DATETIME DEFAULT NULL,
                INDEX IDX_BC52D00E2A68F4D1 (formule_id),
                INDEX IDX_BC52D00E60E28355 (palier_id),
                INDEX idx_historique_courant (formule_id, palier_id, date_fin),
                INDEX idx_historique_periode (date_debut),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE palier_tarifaire
                ADD CONSTRAINT FK_AECB44F12A68F4D1
                FOREIGN KEY (formule_id) REFERENCES formule (id) ON DELETE CASCADE
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE tarif_historique
                ADD CONSTRAINT FK_BC52D00E2A68F4D1
                FOREIGN KEY (formule_id) REFERENCES formule (id) ON DELETE CASCADE
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE tarif_historique
                ADD CONSTRAINT FK_BC52D00E60E28355
                FOREIGN KEY (palier_id) REFERENCES palier_tarifaire (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tarif_historique DROP FOREIGN KEY FK_BC52D00E60E28355');
        $this->addSql('ALTER TABLE tarif_historique DROP FOREIGN KEY FK_BC52D00E2A68F4D1');
        $this->addSql('ALTER TABLE palier_tarifaire DROP FOREIGN KEY FK_AECB44F12A68F4D1');
        $this->addSql('DROP TABLE tarif_historique');
        $this->addSql('DROP TABLE palier_tarifaire');
        $this->addSql('DROP TABLE formule');
    }
}
