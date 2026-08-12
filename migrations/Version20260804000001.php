<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Retire les commentaires « (DC2Type:datetime_immutable) » d'appareil_mobile.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI CETTE MIGRATION EXISTE
 *
 *  DBAL 3 marquait les colonnes de type immuable par un commentaire SQL, faute
 *  de pouvoir les distinguer d'un DATETIME ordinaire. DBAL 4 ne s'en sert plus
 *  et ne les écrit plus.
 *
 *  Les colonnes créées par Version20260802000004 portent encore ce commentaire.
 *  Le type stocké est pourtant identique à celui qu'attend le mapping : seule
 *  la mention diffère. `doctrine:schema:validate` la signale malgré tout, et
 *  reste rouge.
 *
 *  C'est ce point-là qu'on corrige — pas le type. Un `schema:validate` qui
 *  échoue en permanence finit par n'être plus lu, et la vraie dérive du jour
 *  où elle survient passe inaperçue.
 *
 *  La migration d'origine n'est pas retouchée : elle a déjà été jouée, ici et
 *  ailleurs. On ne réécrit pas une migration passée, on en ajoute une.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class Version20260804000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Retrait des commentaires DC2Type hérités de DBAL 3 sur appareil_mobile.';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf(
            !$this->connexionEstMySql(),
            'Commentaires de colonne propres à MySQL/MariaDB.',
        );

        $this->addSql('
            ALTER TABLE appareil_mobile
                CHANGE date_enregistrement date_enregistrement DATETIME NOT NULL,
                CHANGE date_derniere_activite date_derniere_activite DATETIME NOT NULL
        ');
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(
            !$this->connexionEstMySql(),
            'Commentaires de colonne propres à MySQL/MariaDB.',
        );

        $this->addSql("
            ALTER TABLE appareil_mobile
                CHANGE date_enregistrement date_enregistrement DATETIME NOT NULL
                    COMMENT '(DC2Type:datetime_immutable)',
                CHANGE date_derniere_activite date_derniere_activite DATETIME NOT NULL
                    COMMENT '(DC2Type:datetime_immutable)'
        ");
    }

    private function connexionEstMySql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
    }
}
