<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Appareils mobiles et file d'attente des notifications.
 *
 * Deux tables :
 *
 *  • `appareil_mobile` — le registre des jetons Firebase. La contrainte
 *    d'unicité sur le jeton est essentielle : c'est elle qui fait qu'un
 *    téléphone changeant de main cesse de recevoir les notifications de son
 *    ancien propriétaire, au lieu de recevoir les deux.
 *
 *  • `messenger_messages` — la file de Messenger. Doctrine plutôt qu'AMQP :
 *    le VPS n'héberge pas de courtier, et le volume ne le justifie pas.
 */
final class Version20260802000004 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Appareils mobiles (notifications push) et file Messenger.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE appareil_mobile (
                id INT AUTO_INCREMENT NOT NULL,
                user_id INT NOT NULL,
                jeton VARCHAR(255) NOT NULL,
                plateforme VARCHAR(20) NOT NULL,
                modele VARCHAR(100) DEFAULT NULL,
                date_enregistrement DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                date_derniere_activite DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                UNIQUE INDEX uniq_appareil_jeton (jeton),
                INDEX idx_appareil_utilisateur (user_id),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        // ON DELETE CASCADE : supprimer un compte retire ses appareils. Sans
        // cela, Firebase continuerait de pousser vers des téléphones dont
        // plus personne ne répond.
        $this->addSql(<<<'SQL'
            ALTER TABLE appareil_mobile
                ADD CONSTRAINT fk_appareil_utilisateur
                FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE messenger_messages (
                id BIGINT AUTO_INCREMENT NOT NULL,
                body LONGTEXT NOT NULL,
                headers LONGTEXT NOT NULL,
                queue_name VARCHAR(190) NOT NULL,
                created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                available_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                delivered_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                INDEX IDX_75EA56E0FB7336F0 (queue_name),
                INDEX IDX_75EA56E0E3BD61CE (available_at),
                INDEX IDX_75EA56E016BA31DB (delivered_at),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE appareil_mobile DROP FOREIGN KEY fk_appareil_utilisateur');
        $this->addSql('DROP TABLE appareil_mobile');
        $this->addSql('DROP TABLE messenger_messages');
    }
}
