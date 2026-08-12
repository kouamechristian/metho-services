<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Relie un compte applicatif à un compte Google.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  DEUX CHANGEMENTS, ET LE SECOND EST LE MOINS ÉVIDENT
 *
 *  1. `google_id` conserve le « sub » du jeton d'identité Google — et non
 *     l'adresse e-mail. Une adresse Google peut être renommée ou changer de
 *     titulaire ; le « sub » est stable et propre à un compte. L'index unique
 *     est ce qui interdit qu'un même compte Google ouvre deux comptes ici :
 *     le contrôle applicatif ne suffirait pas si deux connexions arrivaient
 *     en même temps.
 *
 *  2. `password` devient facultatif. Un compte créé par Google n'a pas de mot
 *     de passe : lui en inventer un, fût-il aléatoire, laisserait croire qu'il
 *     existe une seconde façon d'entrer. Symfony refuse d'authentifier un
 *     compte dont le mot de passe est nul — le compte ne se connecte donc que
 *     par Google, ce qui est exactement l'intention.
 *
 *  La colonne reste NULLABLE dans `down()` : la remettre en NOT NULL
 *  échouerait sur toute base contenant déjà un compte Google, et il n'y a pas
 *  de valeur honnête à écrire à la place.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class Version20260810000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajout de google_id sur user et passage du mot de passe en facultatif.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE `user`
                ADD google_id VARCHAR(40) DEFAULT NULL,
                CHANGE password password VARCHAR(255) DEFAULT NULL
        SQL);

        $this->addSql('CREATE UNIQUE INDEX uniq_user_google_id ON `user` (google_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_user_google_id ON `user`');
        $this->addSql('ALTER TABLE `user` DROP google_id');
    }
}
