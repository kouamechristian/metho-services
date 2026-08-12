<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Clients (avec leurs numéros de téléphone) et agents de terrain.
 */
final class Version20260801000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création des tables client, client_telephone et agent';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE client (
                id INT AUTO_INCREMENT NOT NULL,
                user_id INT DEFAULT NULL,
                nom VARCHAR(150) NOT NULL,
                email VARCHAR(180) DEFAULT NULL,
                lieu_habitation VARCHAR(255) NOT NULL,
                date_creation DATETIME NOT NULL,
                UNIQUE INDEX UNIQ_C7440455A76ED395 (user_id),
                INDEX idx_client_nom (nom),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE client_telephone (
                id INT AUTO_INCREMENT NOT NULL,
                client_id INT NOT NULL,
                numero VARCHAR(20) NOT NULL,
                libelle VARCHAR(50) DEFAULT NULL,
                principal TINYINT(1) NOT NULL,
                INDEX IDX_AE2F201F19EB6921 (client_id),
                INDEX idx_telephone_numero (numero),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE agent (
                id INT AUTO_INCREMENT NOT NULL,
                user_id INT NOT NULL,
                type VARCHAR(20) NOT NULL,
                disponibilite VARCHAR(20) NOT NULL,
                UNIQUE INDEX UNIQ_268B9C9DA76ED395 (user_id),
                INDEX idx_agent_affectation (type, disponibilite),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        // La fiche client survit à la suppression de son compte : seul le lien
        // est rompu.
        $this->addSql(<<<'SQL'
            ALTER TABLE client
                ADD CONSTRAINT FK_C7440455A76ED395
                FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE SET NULL
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE client_telephone
                ADD CONSTRAINT FK_AE2F201F19EB6921
                FOREIGN KEY (client_id) REFERENCES client (id) ON DELETE CASCADE
        SQL);

        // Une fiche agent n'a aucune existence sans son compte.
        $this->addSql(<<<'SQL'
            ALTER TABLE agent
                ADD CONSTRAINT FK_268B9C9DA76ED395
                FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE client_telephone DROP FOREIGN KEY FK_AE2F201F19EB6921');
        $this->addSql('ALTER TABLE client DROP FOREIGN KEY FK_C7440455A76ED395');
        $this->addSql('ALTER TABLE agent DROP FOREIGN KEY FK_268B9C9DA76ED395');
        $this->addSql('DROP TABLE client_telephone');
        $this->addSql('DROP TABLE client');
        $this->addSql('DROP TABLE agent');
    }
}
