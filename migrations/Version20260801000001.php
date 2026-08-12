<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Journal d'audit : trace des opérations sur les entités sensibles.
 */
final class Version20260801000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de la table audit_log (journal d\'audit)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE audit_log (
                id INT AUTO_INCREMENT NOT NULL,
                utilisateur_id INT DEFAULT NULL,
                utilisateur_email VARCHAR(180) DEFAULT NULL,
                action VARCHAR(20) NOT NULL,
                entite_classe VARCHAR(255) NOT NULL,
                entite_libelle VARCHAR(100) NOT NULL,
                entite_id VARCHAR(64) DEFAULT NULL,
                entite_description VARCHAR(255) DEFAULT NULL,
                donnees_avant JSON DEFAULT NULL,
                donnees_apres JSON DEFAULT NULL,
                adresse_ip VARCHAR(45) DEFAULT NULL,
                horodatage DATETIME NOT NULL,
                INDEX IDX_F6E1C0F5FB88E14F (utilisateur_id),
                INDEX idx_audit_horodatage (horodatage),
                INDEX idx_audit_entite (entite_classe, entite_id),
                INDEX idx_audit_action (action),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        // La suppression d'un compte ne doit jamais effacer la trace de ses
        // actions : le lien est rompu, l'e-mail conservé prend le relais.
        $this->addSql(<<<'SQL'
            ALTER TABLE audit_log
                ADD CONSTRAINT FK_F6E1C0F5FB88E14F
                FOREIGN KEY (utilisateur_id) REFERENCES `user` (id) ON DELETE SET NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE audit_log DROP FOREIGN KEY FK_F6E1C0F5FB88E14F');
        $this->addSql('DROP TABLE audit_log');
    }
}
