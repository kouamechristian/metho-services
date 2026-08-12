<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Pôle Marché : commandes et postes de dépense associés.
 */
final class Version20260801000004 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création des tables commande_marche et depense_marche';
    }

    public function up(Schema $schema): void
    {
        // Les colonnes frais_* portent l'objet embarqué MontantFige : les
        // frais de service sont recopiés à la commande, jamais relus depuis
        // la formule tarifaire.
        $this->addSql(<<<'SQL'
            CREATE TABLE commande_marche (
                id INT AUTO_INCREMENT NOT NULL,
                client_id INT NOT NULL,
                agent_collecteur_id INT DEFAULT NULL,
                liste_courses LONGTEXT NOT NULL,
                budget_confie INT NOT NULL,
                lieu_livraison VARCHAR(255) NOT NULL,
                telephone VARCHAR(20) NOT NULL,
                statut VARCHAR(20) NOT NULL,
                date_commande DATETIME NOT NULL,
                date_livraison DATETIME DEFAULT NULL,
                frais_montant INT NOT NULL,
                frais_libelle VARCHAR(255) NOT NULL,
                frais_formule_id INT DEFAULT NULL,
                frais_palier_id INT DEFAULT NULL,
                frais_date_application DATETIME NOT NULL,
                INDEX IDX_B8F5711919EB6921 (client_id),
                INDEX IDX_B8F571191AD4A635 (agent_collecteur_id),
                INDEX idx_commande_statut (statut, date_commande),
                INDEX idx_commande_agent (agent_collecteur_id, statut),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE depense_marche (
                id INT AUTO_INCREMENT NOT NULL,
                commande_id INT NOT NULL,
                libelle VARCHAR(150) NOT NULL,
                montant INT NOT NULL,
                justificatif VARCHAR(255) DEFAULT NULL,
                INDEX idx_depense_commande (commande_id),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        // RESTRICT : une fiche client ne peut pas disparaître tant qu'elle
        // porte des commandes — l'historique commercial doit rester lisible.
        $this->addSql(<<<'SQL'
            ALTER TABLE commande_marche
                ADD CONSTRAINT FK_B8F5711919EB6921
                FOREIGN KEY (client_id) REFERENCES client (id) ON DELETE RESTRICT
        SQL);

        // La commande survit au départ de l'agent : elle est simplement
        // désaffectée et devra être réattribuée.
        $this->addSql(<<<'SQL'
            ALTER TABLE commande_marche
                ADD CONSTRAINT FK_B8F571191AD4A635
                FOREIGN KEY (agent_collecteur_id) REFERENCES agent (id) ON DELETE SET NULL
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE depense_marche
                ADD CONSTRAINT FK_122A7C0B82EA2E54
                FOREIGN KEY (commande_id) REFERENCES commande_marche (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE depense_marche DROP FOREIGN KEY FK_122A7C0B82EA2E54');
        $this->addSql('ALTER TABLE commande_marche DROP FOREIGN KEY FK_B8F571191AD4A635');
        $this->addSql('ALTER TABLE commande_marche DROP FOREIGN KEY FK_B8F5711919EB6921');
        $this->addSql('DROP TABLE depense_marche');
        $this->addSql('DROP TABLE commande_marche');
    }
}
