<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Pôle Location : la caution devient un objet-valeur.
 *
 * Elle ne se résume plus à un montant : il faut savoir ce qu'elle est devenue
 * au retour du véhicule — restituée, ou retenue pour un motif justifié.
 */
final class Version20260801000008 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Caution des réservations : statut, part retenue, motif et date de règlement';
    }

    public function up(Schema $schema): void
    {
        // La colonne `caution` devient `caution_montant` : c'est le préfixe de
        // l'objet embarqué App\Entity\Caution. Un CHANGE conserve les valeurs
        // déjà saisies.
        $this->addSql(<<<'SQL'
            ALTER TABLE reservation
                CHANGE caution caution_montant INT DEFAULT NULL,
                ADD caution_statut VARCHAR(20) DEFAULT NULL,
                ADD caution_montant_retenu INT DEFAULT NULL,
                ADD caution_motif VARCHAR(255) DEFAULT NULL,
                ADD caution_date_reglement DATETIME DEFAULT NULL
        SQL);

        // Toute caution déjà enregistrée est, par construction, encore
        // consignée : aucune n'a pu être réglée avant l'existence du statut.
        $this->addSql(<<<'SQL'
            UPDATE reservation
                SET caution_statut = 'consignee'
                WHERE caution_montant IS NOT NULL AND caution_montant > 0
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE reservation
                DROP caution_statut,
                DROP caution_montant_retenu,
                DROP caution_motif,
                DROP caution_date_reglement,
                CHANGE caution_montant caution INT DEFAULT NULL
        SQL);
    }
}
