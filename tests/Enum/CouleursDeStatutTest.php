<?php

namespace App\Tests\Enum;

use PHPUnit\Framework\TestCase;

/**
 * Le vocabulaire des couleurs de statut, partagé par toutes les énumérations.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI CE TEST EXISTE
 *
 *  La macro `badge_statut` de admin/_ui.html.twig traduit trois mots — et
 *  trois seulement — en tons de badge. Tout autre mot retombe silencieusement
 *  sur le ton neutre : le badge s'affiche en gris, sans erreur, sans trace.
 *
 *  Une faute de frappe dans un `match` produirait donc un écran *presque*
 *  juste, du genre qu'on ne remarque pas avant plusieurs semaines. Ce test
 *  ferme cette porte.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * L'énumération nomme une **intention** — favorable, neutre, défavorable — et
 * non une classe CSS : changer de feuille de style ne doit pas toucher au
 * domaine.
 */
class CouleursDeStatutTest extends TestCase
{
    /**
     * Les seuls tons que la macro sait traduire.
     *
     * @see templates/admin/_ui.html.twig, macro badge_statut()
     */
    private const TONS_CONNUS = ['creation', 'modification', 'suppression'];

    /**
     * @return list<class-string<\BackedEnum>>
     */
    private function enumerationsColorees(): array
    {
        $enumerations = [];

        foreach (glob(\dirname(__DIR__, 2).'/src/Enum/*.php') ?: [] as $fichier) {
            $classe = 'App\\Enum\\'.basename($fichier, '.php');

            if (enum_exists($classe) && method_exists($classe, 'couleur')) {
                $enumerations[] = $classe;
            }
        }

        return $enumerations;
    }

    public function testChaqueEnumerationColoreeExposeUnTonConnu(): void
    {
        $enumerations = $this->enumerationsColorees();

        self::assertNotEmpty($enumerations, 'Les énumérations colorées vivent dans src/Enum.');

        foreach ($enumerations as $classe) {
            foreach ($classe::cases() as $cas) {
                self::assertContains(
                    $cas->couleur(),
                    self::TONS_CONNUS,
                    sprintf(
                        '%s::%s renvoie « %s », que badge_statut() ne sait pas traduire : '
                        .'le badge s\'afficherait en gris sans le signaler.',
                        $classe,
                        $cas->name,
                        $cas->couleur(),
                    ),
                );
            }
        }
    }

    /**
     * Une énumération dont tous les cas rendraient le même ton n'apprend rien
     * à celui qui lit l'écran : autant ne pas colorer du tout.
     */
    public function testUneEnumerationColoreeDistingueAuMoinsDeuxSituations(): void
    {
        foreach ($this->enumerationsColorees() as $classe) {
            if (count($classe::cases()) < 2) {
                continue;
            }

            $tons = array_unique(array_map(
                static fn (\BackedEnum $cas): string => $cas->couleur(),
                $classe::cases(),
            ));

            self::assertGreaterThan(
                1,
                count($tons),
                sprintf('%s colore tous ses cas pareil : la couleur n\'y distingue rien.', $classe),
            );
        }
    }

    /**
     * La macro se lit dans le gabarit ; si ses tons changeaient sans que ce
     * test le sache, il validerait un vocabulaire périmé.
     */
    public function testLaMacroConnaitBienLesTonsAttendus(): void
    {
        $gabarit = (string) file_get_contents(
            \dirname(__DIR__, 2).'/templates/admin/_ui.html.twig'
        );

        foreach (self::TONS_CONNUS as $ton) {
            self::assertStringContainsString(
                sprintf("'%s':", $ton),
                $gabarit,
                sprintf('badge_statut() ne mentionne plus le ton « %s ».', $ton),
            );
        }
    }
}
