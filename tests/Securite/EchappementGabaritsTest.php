<?php

namespace App\Tests\Securite;

use PHPUnit\Framework\TestCase;

/**
 * Aucun gabarit ne doit rendre de donnée avec `|raw` sans qu'on l'ait voulu.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  CE QUE CE TEST GARDE
 *
 *  Twig échappe tout par défaut ; `|raw` désactive cette protection. Le filtre
 *  a des usages légitimes — une macro qui reçoit du balisage composé par un
 *  autre gabarit — mais chacun est une porte ouverte le jour où la valeur
 *  passée vient d'un formulaire.
 *
 *  C'est précisément ce qui s'était produit : la macro `fiche()` rendait
 *  `ligne.valeur|raw`, et les appelants lui passaient le lieu de livraison
 *  saisi par un visiteur anonyme. Le script déposé s'exécutait dans la session
 *  du personnel.
 *
 *  Le test ne cherche pas à interdire `|raw` : il en fige la liste. Un nouvel
 *  emploi fait échouer la suite, ce qui force à se demander d'où vient la
 *  valeur — la seule question qui compte.
 * ─────────────────────────────────────────────────────────────────────────
 */
class EchappementGabaritsTest extends TestCase
{
    /**
     * Emplacements où `|raw` est admis, avec la raison.
     *
     * Tous reçoivent du balisage composé par un gabarit, jamais une valeur
     * lue en base : les macros de mise en page (`entete`, `carte`, `fiche`…)
     * et les blocs d'aide dont le texte est écrit dans le gabarit appelant.
     *
     * @var array<string, int> chemin relatif => nombre d'emplois admis
     */
    private const EMPLOIS_ADMIS = [
        // 11 emplois réels, plus une occurrence dans la note de la macro
        // `fiche()`, que la recherche textuelle compte aussi.
        'templates/admin/_ui.html.twig' => 12,
        'templates/site/_ui.html.twig' => 3,
        'templates/site/espace/_dossier.html.twig' => 1,
    ];

    public function testAucunGabaritNAjouteDeRawNonExamine(): void
    {
        $constates = $this->emploisDeRaw();

        foreach ($constates as $fichier => $nombre) {
            $this->assertArrayHasKey(
                $fichier,
                self::EMPLOIS_ADMIS,
                sprintf(
                    "%s emploie |raw, ce qui désactive l'échappement de Twig.\n"
                    ."Si la valeur rendue vient d'un formulaire ou de la base, c'est une faille : "
                    ."échappez-la (|e) ou laissez Twig faire.\n"
                    ."Si elle est composée par un gabarit, ajoutez le fichier à EMPLOIS_ADMIS.",
                    $fichier,
                ),
            );

            $this->assertLessThanOrEqual(
                self::EMPLOIS_ADMIS[$fichier],
                $nombre,
                sprintf(
                    '%s emploie |raw %d fois, %d admises. Vérifiez la provenance de la valeur ajoutée.',
                    $fichier,
                    $nombre,
                    self::EMPLOIS_ADMIS[$fichier],
                ),
            );
        }
    }

    /**
     * L'échappement automatique de Twig ne doit être désactivé nulle part :
     * un `{% autoescape false %}` annulerait la protection sur tout un bloc,
     * sans qu'aucun `|raw` ne le signale.
     */
    public function testLEchappementAutomatiqueNEstDesactiveNullePart(): void
    {
        foreach ($this->gabarits() as $chemin => $source) {
            $this->assertStringNotContainsString(
                'autoescape false',
                $source,
                sprintf('%s désactive l\'échappement automatique de Twig.', $chemin),
            );
        }
    }

    /**
     * @return array<string, int>
     */
    private function emploisDeRaw(): array
    {
        $emplois = [];

        foreach ($this->gabarits() as $chemin => $source) {
            $nombre = preg_match_all('/\|\s*raw\b/', $source);

            if ($nombre > 0) {
                $emplois[$chemin] = $nombre;
            }
        }

        return $emplois;
    }

    /**
     * @return array<string, string> chemin relatif => contenu
     */
    private function gabarits(): array
    {
        $racine = \dirname(__DIR__, 2);
        $gabarits = [];

        $parcours = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($racine.'/templates')
        );

        foreach ($parcours as $fichier) {
            if (!$fichier->isFile() || !str_ends_with($fichier->getFilename(), '.twig')) {
                continue;
            }

            $relatif = str_replace('\\', '/', substr($fichier->getPathname(), \strlen($racine) + 1));
            $gabarits[$relatif] = (string) file_get_contents($fichier->getPathname());
        }

        $this->assertNotEmpty($gabarits, 'Aucun gabarit trouvé : le test ne prouve plus rien.');

        return $gabarits;
    }
}
