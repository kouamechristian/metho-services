<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * API REST : jetons de renouvellement.
 *
 * Le jeton d'accès JWT est volontairement de courte durée — s'il fuit, il
 * n'ouvre pas grand-chose. Le jeton de renouvellement, lui, vit plus longtemps
 * et doit donc être **révocable** : c'est pourquoi il est stocké, là où le
 * jeton d'accès ne l'est pas. Supprimer une ligne suffit à couper l'accès d'un
 * appareil perdu.
 */
final class Version20260802000003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de la table refresh_tokens (API REST)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE refresh_tokens (
                id INT AUTO_INCREMENT NOT NULL,
                refresh_token VARCHAR(128) NOT NULL,
                username VARCHAR(255) NOT NULL,
                valid DATETIME NOT NULL,
                UNIQUE INDEX UNIQ_9BACE7E1C74F2195 (refresh_token),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE refresh_tokens');
    }
}
