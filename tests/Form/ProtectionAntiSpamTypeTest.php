<?php

namespace App\Tests\Form;

use App\Form\ProtectionAntiSpamType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Test\TypeTestCase;

/**
 * Les deux pièges posés sur les formulaires publics.
 *
 * Ils doivent arrêter le robot **sans jamais gêner l'humain** : un test qui
 * ne vérifierait que le refus laisserait passer une protection trop zélée,
 * bien plus coûteuse qu'un peu de courrier indésirable.
 */
class ProtectionAntiSpamTypeTest extends TypeTestCase
{
    public function testUneSaisieNormaleEstAcceptee(): void
    {
        $formulaire = $this->formulaireGreffe();
        $formulaire->submit($this->soumission(ilYaSecondes: 30));

        self::assertTrue($formulaire->isValid(), 'Une saisie humaine ordinaire doit passer.');
    }

    public function testLePotDeMielRempliFaitEchouerLaSoumission(): void
    {
        $formulaire = $this->formulaireGreffe();
        $formulaire->submit($this->soumission(ilYaSecondes: 30, potDeMiel: 'https://exemple.test'));

        self::assertFalse($formulaire->isValid());
    }

    /**
     * Le message ne dit pas *ce qui* a trahi : l'expliquer reviendrait à
     * publier le mode d'emploi du contournement.
     */
    public function testLeMotifDuRefusNestPasDivulgue(): void
    {
        $formulaire = $this->formulaireGreffe();
        $formulaire->submit($this->soumission(ilYaSecondes: 30, potDeMiel: 'x'));

        $message = (string) $formulaire->getErrors(true)[0]->getMessage();

        self::assertStringNotContainsStringIgnoringCase('complement', $message);
        self::assertStringNotContainsStringIgnoringCase('robot', $message);
        self::assertStringNotContainsStringIgnoringCase('spam', $message);
    }

    public function testUnEnvoiInstantaneEstRefuse(): void
    {
        $formulaire = $this->formulaireGreffe();
        $formulaire->submit($this->soumission(ilYaSecondes: 0));

        self::assertFalse($formulaire->isValid(), 'Personne ne remplit un formulaire en zéro seconde.');
    }

    public function testUnHorodatageAbsentOuFalsifieEstRefuse(): void
    {
        $formulaire = $this->formulaireGreffe();
        $formulaire->submit([
            'nom' => 'Konan',
            'antispam' => ['complement' => '', 'ouvertureLe' => ''],
        ]);

        self::assertFalse($formulaire->isValid());
    }

    /**
     * Un horodatage postérieur à maintenant — donc bricolé — donne un délai
     * écoulé négatif, qui doit être traité comme un envoi trop rapide.
     */
    public function testUnHorodatageDansLeFuturEstRefuse(): void
    {
        $formulaire = $this->formulaireGreffe();
        $formulaire->submit($this->soumission(ilYaSecondes: -600));

        self::assertFalse($formulaire->isValid());
    }

    public function testUnePageRestreeOuverteTropLongtempsDoitEtreRechargee(): void
    {
        $formulaire = $this->formulaireGreffe();
        $formulaire->submit($this->soumission(
            ilYaSecondes: ProtectionAntiSpamType::DELAI_MAXIMAL_SECONDES + 60,
        ));

        self::assertFalse($formulaire->isValid());
        self::assertStringContainsStringIgnoringCase(
            'rechargez',
            (string) $formulaire->getErrors(true)[0]->getMessage(),
            'Ici le visiteur est de bonne foi : il doit savoir quoi faire.',
        );
    }

    /**
     * Le seuil lui-même : juste au-dessus doit passer, faute de quoi la
     * marge n'est pas celle qu'annonce la constante.
     */
    public function testLeSeuilMinimalEstBienCeluiAnnonce(): void
    {
        $formulaire = $this->formulaireGreffe();
        $formulaire->submit($this->soumission(
            ilYaSecondes: ProtectionAntiSpamType::DELAI_MINIMAL_SECONDES + 1,
        ));

        self::assertTrue($formulaire->isValid());
    }

    public function testGrefferPoseLesDeuxPieges(): void
    {
        self::assertTrue(
            ProtectionAntiSpamType::estProtege($this->formulaireGreffe()),
            'greffer() doit suffire à protéger un formulaire.',
        );
    }

    public function testUnFormulaireSansGreffeNestPasProtege(): void
    {
        $nu = $this->factory->createBuilder()->add('nom', TextType::class)->getForm();

        self::assertFalse(ProtectionAntiSpamType::estProtege($nu));
    }

    /**
     * Le vrai risque n'est pas qu'un piège fonctionne mal, c'est qu'on
     * publie un formulaire sans y penser.
     *
     * Les types de App\Form\Site sont, par construction, ceux qu'un visiteur
     * anonyme peut soumettre. La vérification porte sur le code source :
     * les monter réellement demanderait Doctrine, pour une garantie moindre.
     * Seule exception admise : un formulaire de recherche, qui n'écrit rien.
     */
    public function testAucunFormulairePublicNestPublieSansProtection(): void
    {
        $dossier = \dirname(__DIR__, 2).'/src/Form/Site';
        $types = glob($dossier.'/*Type.php') ?: [];

        self::assertNotEmpty($types, 'Les formulaires publics sont attendus dans src/Form/Site.');

        foreach ($types as $fichier) {
            $nom = basename($fichier, '.php');

            if (str_starts_with($nom, 'Recherche')) {
                continue;
            }

            self::assertStringContainsString(
                'ProtectionAntiSpamType::greffer',
                (string) file_get_contents($fichier),
                sprintf('%s dépose une demande : il doit être protégé.', $nom),
            );
        }
    }

    // -----------------------------------------------------------------

    /**
     * Un formulaire minimal, protégé comme le sont ceux du site public.
     */
    private function formulaireGreffe(): FormInterface
    {
        $constructeur = $this->factory->createBuilder();
        $constructeur->add('nom', TextType::class);
        ProtectionAntiSpamType::greffer($constructeur);

        return $constructeur->getForm();
    }

    /**
     * @return array<string, mixed>
     */
    private function soumission(int $ilYaSecondes, string $potDeMiel = ''): array
    {
        return [
            'nom' => 'Konan',
            'antispam' => [
                'complement' => $potDeMiel,
                'ouvertureLe' => (string) (time() - $ilYaSecondes),
            ],
        ];
    }
}
