<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Pôle Location : parc de véhicules.
 */
final class Version20260801000006 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de la table vehicule';
    }

    public function up(Schema $schema): void
    {
        // La colonne photo porte un chemin relatif dans le répertoire de
        // stockage (hors de public/), jamais le fichier lui-même.
        $this->addSql(<<<'SQL'
            CREATE TABLE vehicule (
                id INT AUTO_INCREMENT NOT NULL,
                immatriculation VARCHAR(20) NOT NULL,
                marque VARCHAR(60) NOT NULL,
                modele VARCHAR(60) NOT NULL,
                categorie VARCHAR(20) NOT NULL,
                nombre_places INT NOT NULL,
                etat VARCHAR(20) NOT NULL,
                photo VARCHAR(255) DEFAULT NULL,
                UNIQUE INDEX uniq_vehicule_immatriculation (immatriculation),
                INDEX idx_vehicule_etat (etat),
                INDEX idx_vehicule_categorie (categorie, etat),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE vehicule');
    }
}
