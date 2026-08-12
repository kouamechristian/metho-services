<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Documents commerciaux : devis, factures et leur numérotation.
 */
final class Version20260802000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création des tables document_commercial et compteur_document';
    }

    public function up(Schema $schema): void
    {
        // Un compteur par type de document et par année. C'est cette table,
        // verrouillée le temps de l'incrément, qui garantit une numérotation
        // continue et sans doublon (voir App\Service\NumeroteurDocuments).
        $this->addSql(<<<'SQL'
            CREATE TABLE compteur_document (
                id INT AUTO_INCREMENT NOT NULL,
                type VARCHAR(20) NOT NULL,
                annee INT NOT NULL,
                dernier_numero INT NOT NULL,
                UNIQUE INDEX uniq_compteur_serie (type, annee),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        // Tout ce qui s'imprime est recopié dans cette table : lignes, totaux,
        // taux de TVA et identité du client. Un document réédité dans deux ans
        // doit sortir à l'identique, même si le dossier a changé depuis.
        $this->addSql(<<<'SQL'
            CREATE TABLE document_commercial (
                id INT AUTO_INCREMENT NOT NULL,
                commande_marche_id INT DEFAULT NULL,
                prestation_id INT DEFAULT NULL,
                reservation_id INT DEFAULT NULL,
                client_id INT DEFAULT NULL,
                numero VARCHAR(30) NOT NULL,
                type VARCHAR(20) NOT NULL,
                pole VARCHAR(20) NOT NULL,
                date_emission DATE NOT NULL,
                date_echeance DATE NOT NULL,
                client_nom VARCHAR(150) NOT NULL,
                client_adresse VARCHAR(255) DEFAULT NULL,
                client_telephone VARCHAR(100) DEFAULT NULL,
                client_email VARCHAR(180) DEFAULT NULL,
                objet VARCHAR(255) NOT NULL,
                lignes JSON NOT NULL,
                taux_tva INT NOT NULL,
                total_ht INT NOT NULL,
                total_tva INT NOT NULL,
                total_ttc INT NOT NULL,
                total_non_taxable INT NOT NULL,
                mentions LONGTEXT DEFAULT NULL,
                date_creation DATETIME NOT NULL,
                INDEX IDX_D79058F819EB6921 (client_id),
                INDEX idx_document_type (type, date_emission),
                INDEX idx_document_commande (commande_marche_id),
                INDEX idx_document_prestation (prestation_id),
                INDEX idx_document_reservation (reservation_id),
                UNIQUE INDEX uniq_document_numero (numero),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        // RESTRICT sur les trois rattachements : un dossier qui porte des
        // documents ne disparaît pas. Une facture émise reste opposable.
        $this->addSql(<<<'SQL'
            ALTER TABLE document_commercial
                ADD CONSTRAINT FK_D79058F88E451353
                FOREIGN KEY (commande_marche_id) REFERENCES commande_marche (id) ON DELETE RESTRICT
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE document_commercial
                ADD CONSTRAINT FK_D79058F89E45C554
                FOREIGN KEY (prestation_id) REFERENCES prestation (id) ON DELETE RESTRICT
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE document_commercial
                ADD CONSTRAINT FK_D79058F8B83297E7
                FOREIGN KEY (reservation_id) REFERENCES reservation (id) ON DELETE RESTRICT
        SQL);

        // SET NULL : la fiche client peut disparaître, le document garde
        // l'identité recopiée au moment de l'émission.
        $this->addSql(<<<'SQL'
            ALTER TABLE document_commercial
                ADD CONSTRAINT FK_D79058F819EB6921
                FOREIGN KEY (client_id) REFERENCES client (id) ON DELETE SET NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE document_commercial DROP FOREIGN KEY FK_D79058F819EB6921');
        $this->addSql('ALTER TABLE document_commercial DROP FOREIGN KEY FK_D79058F8B83297E7');
        $this->addSql('ALTER TABLE document_commercial DROP FOREIGN KEY FK_D79058F89E45C554');
        $this->addSql('ALTER TABLE document_commercial DROP FOREIGN KEY FK_D79058F88E451353');
        $this->addSql('DROP TABLE document_commercial');
        $this->addSql('DROP TABLE compteur_document');
    }
}
