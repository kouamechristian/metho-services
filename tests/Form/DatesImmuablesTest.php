<?php

namespace App\Tests\Form;

use App\Form\PlanificationPrestationType;
use App\Form\ReservationType;
use App\Form\Site\DemandePrestationType;
use App\Form\Site\RechercheDisponibiliteType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;

/**
 * Tout champ de date doit produire un \DateTimeImmutable.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI CE TEST EXISTE
 *
 *  `DateTimeType` rend un \DateTime **mutable** par défaut. Or les entités du
 *  projet n'acceptent que des \DateTimeImmutable : `Reservation::setDateDebut`,
 *  `Prestation::setDatePrevue`, le constructeur de `Periode`. Le décalage ne
 *  se voit ni à l'affichage du formulaire, ni au `lint`, ni à l'analyse
 *  statique — il éclate à la soumission, en TypeError, donc en erreur 500 pour
 *  qui remplissait le formulaire.
 *
 *  Les quatre formulaires concernés ont été trouvés dans cet état. Le test
 *  garde la porte : il lit l'option `input` déclarée sur chaque champ de date
 *  et échoue si l'un d'eux revient au défaut.
 * ─────────────────────────────────────────────────────────────────────────
 */
class DatesImmuablesTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string, list<string>}>
     */
    public static function formulairesADates(): iterable
    {
        yield 'recherche de disponibilité' => [RechercheDisponibiliteType::class, ['du', 'au']];
        yield 'réservation (back office)' => [ReservationType::class, ['dateDebut', 'dateFin']];
        yield 'planification de prestation' => [PlanificationPrestationType::class, ['datePrevue']];
        yield 'demande de prestation' => [DemandePrestationType::class, ['datePrevue']];
    }

    /**
     * @param class-string $classe
     * @param list<string> $champs
     */
    #[DataProvider('formulairesADates')]
    public function testChaqueChampDeDateProduitUnDateTimeImmutable(string $classe, array $champs): void
    {
        $source = file_get_contents($this->fichierDe($classe));
        $this->assertNotFalse($source);

        foreach ($champs as $champ) {
            $declaration = $this->declarationDuChamp($source, $champ);

            $this->assertStringContainsString(
                "'input' => 'datetime_immutable'",
                $declaration,
                sprintf(
                    'Le champ « %s » de %s doit déclarer input: datetime_immutable, '
                    .'sans quoi il produit un \DateTime que les entités refusent.',
                    $champ,
                    $classe,
                ),
            );
        }
    }

    /**
     * Aucun champ de date ne doit s'ajouter ailleurs sans la même précaution :
     * ce test compte les `DateTimeType` déclarés dans src/Form/ et les
     * confronte aux options `input` trouvées au même endroit.
     */
    public function testAucunChampDeDateNEchappeALaRegle(): void
    {
        $declarations = 0;
        $immuables = 0;

        foreach ($this->fichiersDeFormulaire() as $fichier) {
            $source = (string) file_get_contents($fichier);

            $declarations += substr_count($source, 'DateTimeType::class, [');
            $immuables += substr_count($source, "'input' => 'datetime_immutable'");
        }

        $this->assertGreaterThan(0, $declarations, 'Aucun champ de date trouvé : le test ne prouve plus rien.');
        $this->assertSame(
            $declarations,
            $immuables,
            'Un champ de date déclaré dans src/Form/ ne produit pas de \DateTimeImmutable.',
        );
    }

    /**
     * Extrait le bloc d'options d'un champ, du `->add('champ'` jusqu'au
     * `->add(` suivant — assez pour y chercher une option.
     */
    private function declarationDuChamp(string $source, string $champ): string
    {
        $debut = mb_strpos($source, sprintf("->add('%s'", $champ));

        $this->assertNotFalse($debut, sprintf('Champ « %s » introuvable.', $champ));

        $suivant = mb_strpos($source, '->add(', $debut + 6);

        return false === $suivant
            ? mb_substr($source, $debut)
            : mb_substr($source, $debut, $suivant - $debut);
    }

    /**
     * @param class-string $classe
     */
    private function fichierDe(string $classe): string
    {
        $chemin = \dirname(__DIR__, 2).'/src/'.str_replace(
            ['App\\', '\\'],
            ['', '/'],
            $classe,
        ).'.php';

        $this->assertFileExists($chemin);

        return $chemin;
    }

    /**
     * @return list<string>
     */
    private function fichiersDeFormulaire(): array
    {
        $fichiers = [];

        $parcours = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(\dirname(__DIR__, 2).'/src/Form')
        );

        foreach ($parcours as $fichier) {
            if ($fichier->isFile() && 'php' === $fichier->getExtension()) {
                $fichiers[] = $fichier->getPathname();
            }
        }

        return $fichiers;
    }
}
