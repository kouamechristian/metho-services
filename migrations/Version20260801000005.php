<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Pôle Prestations : prestations et livrables associés.
 */
final class Version20260801000005 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création des tables prestation et livrable';
    }

    public function up(Schema $schema): void
    {
        // Les colonnes tarif_* portent l'objet embarqué MontantFige : le tarif
        // est recopié à l'engagement, jamais relu depuis la formule.
        $this->addSql(<<<'SQL'
            CREATE TABLE prestation (
                id INT AUTO_INCREMENT NOT NULL,
                client_id INT NOT NULL,
                agent_affecte_id INT DEFAULT NULL,
                type VARCHAR(30) NOT NULL,
                options JSON NOT NULL,
                date_prevue DATETIME DEFAULT NULL,
                lieu VARCHAR(255) DEFAULT NULL,
                statut VARCHAR(20) NOT NULL,
                date_creation DATETIME NOT NULL,
                tarif_montant INT NOT NULL,
                tarif_libelle VARCHAR(255) NOT NULL,
                tarif_formule_id INT DEFAULT NULL,
                tarif_palier_id INT DEFAULT NULL,
                tarif_date_application DATETIME NOT NULL,
                INDEX IDX_51C88FAD19EB6921 (client_id),
                INDEX IDX_51C88FAD5B50C48F (agent_affecte_id),
                INDEX idx_prestation_statut (statut, date_prevue),
                INDEX idx_prestation_type (type),
                INDEX idx_prestation_agent (agent_affecte_id, statut),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE livrable (
                id INT AUTO_INCREMENT NOT NULL,
                prestation_id INT NOT NULL,
                description LONGTEXT NOT NULL,
                fichier VARCHAR(255) DEFAULT NULL,
                date_livraison DATETIME DEFAULT NULL,
                INDEX idx_livrable_prestation (prestation_id),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        // RESTRICT : une fiche client ne disparaît pas tant qu'elle porte des
        // prestations — l'historique commercial doit rester lisible.
        $this->addSql(<<<'SQL'
            ALTER TABLE prestation
                ADD CONSTRAINT FK_51C88FAD19EB6921
                FOREIGN KEY (client_id) REFERENCES client (id) ON DELETE RESTRICT
        SQL);

        // La prestation survit au départ de l'agent : elle est désaffectée et
        // devra être réattribuée.
        $this->addSql(<<<'SQL'
            ALTER TABLE prestation
                ADD CONSTRAINT FK_51C88FAD5B50C48F
                FOREIGN KEY (agent_affecte_id) REFERENCES agent (id) ON DELETE SET NULL
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE livrable
                ADD CONSTRAINT FK_9E78008C9E45C554
                FOREIGN KEY (prestation_id) REFERENCES prestation (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE livrable DROP FOREIGN KEY FK_9E78008C9E45C554');
        $this->addSql('ALTER TABLE prestation DROP FOREIGN KEY FK_51C88FAD5B50C48F');
        $this->addSql('ALTER TABLE prestation DROP FOREIGN KEY FK_51C88FAD19EB6921');
        $this->addSql('DROP TABLE livrable');
        $this->addSql('DROP TABLE prestation');
    }
}
