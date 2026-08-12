<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Passerelles de paiement mobile : suivi des transactions.
 *
 * Un règlement passé par Wave, Orange Money ou MTN MoMo a besoin de garder le
 * fil de sa transaction — la référence que nous transmettons à l'opérateur et
 * qu'il nous renvoie, l'URL où envoyer le client, puis le motif et l'instant
 * de sa résolution.
 */
final class Version20260802000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Suivi des transactions de passerelle sur les paiements';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE paiement
                ADD reference_interne VARCHAR(64) DEFAULT NULL,
                ADD url_paiement VARCHAR(500) DEFAULT NULL,
                ADD code_echec VARCHAR(255) DEFAULT NULL,
                ADD date_resolution DATETIME DEFAULT NULL
        SQL);

        // Unique : cette référence est ce qui rattache une notification à son
        // règlement. Deux règlements qui la partageraient rendraient le
        // rattachement ambigu — et le premier trouvé l'emporterait,
        // silencieusement. MySQL n'applique pas l'unicité aux valeurs NULL :
        // les encaissements au comptoir, qui n'en portent aucune, ne sont pas
        // concernés.
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX UNIQ_B1DC7A1E27B53334 ON paiement (reference_interne)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_B1DC7A1E27B53334 ON paiement');
        $this->addSql(<<<'SQL'
            ALTER TABLE paiement
                DROP reference_interne,
                DROP url_paiement,
                DROP code_echec,
                DROP date_resolution
        SQL);
    }
}
