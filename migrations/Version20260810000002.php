<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Création de la table article_commande : la liste de courses en lignes.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  DEUX CHOIX DE SCHÉMA QUI PORTENT UNE RÈGLE
 *
 *  1. **`depense_id` est UNIQUE.** Une dépense solde au plus un article. Le
 *     contrôle applicatif écarte déjà les articles déjà soldés du formulaire
 *     de saisie ; c'est l'index qui a le dernier mot si deux saisies
 *     arrivaient en même temps.
 *
 *  2. **`ON DELETE SET NULL` sur `depense_id`**, et non CASCADE. Supprimer
 *     une dépense saisie par erreur ne doit pas emporter la ligne de
 *     courses : l'article redevient simplement à acheter. CASCADE ferait
 *     disparaître du tableau un article que le client a bel et bien demandé.
 *
 *  La table ne porte **aucun montant dépensé** — seulement un prix unitaire
 *  *estimé*. L'argent réellement sorti reste dans depense_marche, seule
 *  source du bilan (voir docs/finance-marche.md).
 * ─────────────────────────────────────────────────────────────────────────
 */
final class Version20260810000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de la table article_commande (liste de courses par ligne).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE article_commande (
                id INT AUTO_INCREMENT NOT NULL,
                commande_id INT NOT NULL,
                depense_id INT DEFAULT NULL,
                libelle VARCHAR(150) NOT NULL,
                `precision` VARCHAR(255) DEFAULT NULL,
                quantite INT NOT NULL,
                unite VARCHAR(30) DEFAULT NULL,
                prix_unitaire_estime INT DEFAULT NULL,
                statut VARCHAR(20) NOT NULL,
                INDEX idx_article_commande (commande_id),
                UNIQUE INDEX uniq_article_depense (depense_id),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE article_commande
                ADD CONSTRAINT fk_article_commande
                    FOREIGN KEY (commande_id) REFERENCES commande_marche (id) ON DELETE CASCADE,
                ADD CONSTRAINT fk_article_depense
                    FOREIGN KEY (depense_id) REFERENCES depense_marche (id) ON DELETE SET NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE article_commande');
    }
}
