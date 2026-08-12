<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Deux pièges à robots, à greffer sur tout formulaire public.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI PAS UN CAPTCHA
 *
 *  Un captcha fait payer à chaque visiteur légitime — souvent sur un
 *  téléphone, parfois avec une connexion médiocre — le prix d'une nuisance
 *  qu'il ne cause pas. Il dépend en outre d'un service tiers, donc d'une
 *  disponibilité et d'une confidentialité qu'on ne maîtrise pas.
 *
 *  Les deux pièges ci-dessous n'imposent rien à l'utilisateur : il ne les voit
 *  pas et n'a rien à prouver. Ils arrêtent les robots ordinaires, qui
 *  remplissent tout ce qu'ils trouvent et postent aussitôt. Ils n'arrêteront
 *  pas une attaque ciblée — c'est la limitation de débit qui s'en charge
 *  (voir App\Controller\Site\DemandeController).
 * ─────────────────────────────────────────────────────────────────────────
 *
 *  1. **Le pot de miel** : un champ que personne ne voit, mais qu'un robot
 *     remplit parce qu'il remplit tout. S'il est rempli, la soumission est
 *     refusée. Son nom ressemble à un vrai champ — un robot qui repère
 *     « honeypot » l'éviterait.
 *
 *  2. **Le temps de saisie** : un humain met plusieurs secondes à remplir un
 *     formulaire ; un robot le poste dans la seconde. L'horodatage voyage
 *     dans un champ caché, et un envoi trop rapide est refusé.
 */
class ProtectionAntiSpamType extends AbstractType
{
    /**
     * Délai minimal entre l'affichage du formulaire et son envoi.
     *
     * Trois secondes : au-dessous, personne n'a eu le temps de lire, encore
     * moins de saisir une adresse de livraison. Assez court pour ne jamais
     * gêner quelqu'un qui colle un texte préparé.
     */
    public const DELAI_MINIMAL_SECONDES = 3;

    /**
     * Au-delà, la page est restée ouverte trop longtemps : le formulaire est
     * réputé périmé et doit être rechargé. Cela limite aussi la réutilisation
     * d'un formulaire capturé.
     */
    public const DELAI_MAXIMAL_SECONDES = 7200;

    /**
     * Ce qu'on dit à qui vient d'être refusé par l'un des deux pièges.
     *
     * ─────────────────────────────────────────────────────────────────────
     *  NEUTRE, MAIS PAS MUET
     *
     *  Le motif reste tu : expliquer lequel des deux pièges s'est déclenché
     *  reviendrait à publier le mode d'emploi du contournement.
     *
     *  Le message dit en revanche **quoi faire**, et c'est indispensable :
     *  renvoyer suffit à passer, l'horodatage voyageant avec la soumission
     *  refusée — le second envoi est donc mesuré depuis l'affichage initial,
     *  et le délai est alors écoulé.
     *
     *  Il ne dit pas « sans rien modifier », et c'est un piège dans lequel on
     *  est tombé : Symfony ne réaffiche jamais un champ mot de passe, par
     *  sécurité. Sur un formulaire qui en porte un, renvoyer tel quel échoue
     *  donc sur « Choisissez un mot de passe » — un second refus, pour une
     *  raison encore différente. D'où la mention explicite.
     *
     *  Il ne répète pas non plus la phrase de la bannière. Il l'a fait, et le
     *  résultat était un cul-de-sac : « corrigez les points signalés
     *  ci-dessous », suivi du même texte au mot près, sans aucun champ en
     *  cause. On ne pouvait ni comprendre ni agir.
     * ─────────────────────────────────────────────────────────────────────
     */
    private const REFUS_NEUTRE = 'Votre envoi n\'a pas abouti. Renvoyez le formulaire — '
        .'les mots de passe, s\'il y en a, sont à ressaisir.';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            // Le pot de miel. Masqué en CSS et retiré de l'ordre de
            // tabulation : ni vu, ni atteint au clavier.
            ->add('complement', TextType::class, [
                'label' => false,
                'required' => false,
                'mapped' => false,
                'attr' => [
                    'autocomplete' => 'off',
                    'tabindex' => '-1',
                    'aria-hidden' => 'true',
                ],
                'row_attr' => ['class' => 'hidden', 'aria-hidden' => 'true'],
            ])
            ->add('ouvertureLe', HiddenType::class, [
                'mapped' => false,
                'data' => (string) time(),
            ])
        ;

        $builder->addEventListener(FormEvents::POST_SUBMIT, $this->verifier(...));
    }

    /**
     * Le contrôle est fait ici plutôt que dans le contrôleur : greffer le
     * type suffit à protéger un formulaire, sans qu'on puisse oublier
     * l'appel.
     */
    private function verifier(FormEvent $evenement): void
    {
        $formulaire = $evenement->getForm();

        if ('' !== (string) $formulaire->get('complement')->getData()) {
            $formulaire->addError(new FormError(self::REFUS_NEUTRE));

            return;
        }

        $ouverture = (int) $formulaire->get('ouvertureLe')->getData();
        $ecoule = time() - $ouverture;

        if ($ouverture <= 0 || $ecoule < self::DELAI_MINIMAL_SECONDES) {
            $formulaire->addError(new FormError(self::REFUS_NEUTRE));

            return;
        }

        if ($ecoule > self::DELAI_MAXIMAL_SECONDES) {
            $formulaire->addError(new FormError(
                'Cette page est restée ouverte trop longtemps. Rechargez-la et renvoyez votre demande.'
            ));
        }
    }

    /**
     * Greffe les deux pièges sur un formulaire existant.
     */
    public static function greffer(FormBuilderInterface $builder): void
    {
        $builder->add('antispam', self::class, ['label' => false]);
    }

    /**
     * Le formulaire porte-t-il la protection ? Sert aux tests, et à éviter
     * qu'un formulaire public soit publié sans.
     */
    public static function estProtege(FormInterface $formulaire): bool
    {
        return $formulaire->has('antispam')
            && $formulaire->get('antispam')->has('complement')
            && $formulaire->get('antispam')->has('ouvertureLe');
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'mapped' => false,
            'inherit_data' => false,
        ]);
    }
}
