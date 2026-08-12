<?php

namespace App\Tests\Service;

use App\Entity\CompteurDocument;
use App\Enum\TypeDocument;
use App\Repository\CompteurDocumentRepository;
use App\Service\NumeroteurDocuments;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * La numérotation des factures doit être **continue, sans trou et sans
 * doublon** : c'est une exigence comptable, opposable en contrôle. Ce test est
 * celui qui la tient.
 *
 * Le dépôt est simulé par un compteur en mémoire ; ce qui est éprouvé, c'est
 * la logique de série. Le verrou pessimiste, lui, ne se teste pas
 * unitairement — il est posé par CompteurDocumentRepository::trouverVerrouille()
 * et vérifié à la lecture du SQL.
 */
class NumeroteurDocumentsTest extends TestCase
{
    public function testLaSerieAvanceDUnEnUnSansTrou(): void
    {
        $numeroteur = $this->numeroteur();
        $date = new \DateTimeImmutable('2026-03-15');

        $attendus = ['FA-2026-00001', 'FA-2026-00002', 'FA-2026-00003', 'FA-2026-00004'];

        foreach ($attendus as $attendu) {
            $this->assertSame($attendu, $numeroteur->prochainNumero(TypeDocument::FACTURE, $date));
        }
    }

    public function testDevisEtFacturesTiennentDeuxSeriesDistinctes(): void
    {
        $numeroteur = $this->numeroteur();
        $date = new \DateTimeImmutable('2026-03-15');

        $this->assertSame('FA-2026-00001', $numeroteur->prochainNumero(TypeDocument::FACTURE, $date));
        $this->assertSame('DV-2026-00001', $numeroteur->prochainNumero(TypeDocument::DEVIS, $date));
        $this->assertSame('FA-2026-00002', $numeroteur->prochainNumero(TypeDocument::FACTURE, $date));
        $this->assertSame('DV-2026-00002', $numeroteur->prochainNumero(TypeDocument::DEVIS, $date));
    }

    /**
     * Chaque année repart à un : sans quoi les rangs atteindraient six
     * chiffres et le numéro cesserait de se lire d'un coup d'œil.
     */
    public function testChaqueAnneeOuvreUneNouvelleSerie(): void
    {
        $numeroteur = $this->numeroteur();

        $this->assertSame(
            'FA-2026-00001',
            $numeroteur->prochainNumero(TypeDocument::FACTURE, new \DateTimeImmutable('2026-12-31')),
        );
        $this->assertSame(
            'FA-2027-00001',
            $numeroteur->prochainNumero(TypeDocument::FACTURE, new \DateTimeImmutable('2027-01-01')),
        );
        // La série 2026 poursuit là où elle s'était arrêtée.
        $this->assertSame(
            'FA-2026-00002',
            $numeroteur->prochainNumero(TypeDocument::FACTURE, new \DateTimeImmutable('2026-12-31')),
        );
    }

    public function testAucunNumeroNEstAttribueDeuxFois(): void
    {
        $numeroteur = $this->numeroteur();
        $date = new \DateTimeImmutable('2026-03-15');
        $numeros = [];

        for ($i = 0; $i < 250; ++$i) {
            $numero = $numeroteur->prochainNumero(TypeDocument::FACTURE, $date);
            $this->assertArrayNotHasKey($numero, $numeros, sprintf('%s attribué deux fois.', $numero));
            $numeros[$numero] = true;
        }

        $this->assertCount(250, $numeros);
        $this->assertArrayHasKey('FA-2026-00250', $numeros);
    }

    public function testLeFormatSeLitEtSeTrieNaturellement(): void
    {
        $numeroteur = $this->numeroteur();

        $this->assertSame('FA-2026-00001', $numeroteur->formater(TypeDocument::FACTURE, 2026, 1));
        $this->assertSame('DV-2026-00042', $numeroteur->formater(TypeDocument::DEVIS, 2026, 42));
        $this->assertSame('FA-2026-99999', $numeroteur->formater(TypeDocument::FACTURE, 2026, 99999));

        // Le remplissage par des zéros est ce qui rend le tri alphabétique
        // équivalent au tri numérique.
        $serie = [
            $numeroteur->formater(TypeDocument::FACTURE, 2026, 9),
            $numeroteur->formater(TypeDocument::FACTURE, 2026, 100),
            $numeroteur->formater(TypeDocument::FACTURE, 2026, 10),
        ];
        sort($serie);

        $this->assertSame(['FA-2026-00009', 'FA-2026-00010', 'FA-2026-00100'], $serie);
    }

    public function testLeCompteurConnaitSonDernierRang(): void
    {
        $compteur = new CompteurDocument(TypeDocument::FACTURE, 2026);

        $this->assertSame(0, $compteur->getDernierNumero());
        $this->assertSame(1, $compteur->suivant());
        $this->assertSame(2, $compteur->suivant());
        $this->assertSame(2, $compteur->getDernierNumero());
    }

    /**
     * Le numéroteur monté sur un dépôt en mémoire : chaque série garde son
     * compteur d'un appel à l'autre, comme le ferait la base.
     */
    private function numeroteur(): NumeroteurDocuments
    {
        /** @var array<string, CompteurDocument> $series */
        $series = [];

        $compteurs = $this->createMock(CompteurDocumentRepository::class);
        $compteurs->method('trouverVerrouille')->willReturnCallback(
            static function (TypeDocument $type, int $annee) use (&$series): ?CompteurDocument {
                return $series[$type->value.'-'.$annee] ?? null;
            }
        );

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(
            static fn (callable $traitement) => $traitement($em)
        );
        // persist() enregistre la série nouvellement créée, comme le ferait la
        // base : les appels suivants la retrouveront.
        $em->method('persist')->willReturnCallback(
            static function (object $entite) use (&$series): void {
                if ($entite instanceof CompteurDocument) {
                    $series[$entite->getType()->value.'-'.$entite->getAnnee()] = $entite;
                }
            }
        );

        return new NumeroteurDocuments($em, $compteurs);
    }
}
