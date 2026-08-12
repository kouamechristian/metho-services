/*
 * Animations de la coquille publique, reprises de la maquette
 * `site_vitrine_metho_services.html`.
 *
 * Le comportement est celui de la maquette, à deux réserves près, toutes deux
 * sans effet visible :
 *
 *  • la barre de navigation est cherchée une fois, et non à chaque défilement
 *    — l'écouteur d'origine faisait un `querySelector` à chaque pixel parcouru ;
 *  • l'écouteur de défilement est déclaré `passive`, ce qui laisse le
 *    navigateur défiler sans attendre le script.
 *
 * Le site public n'a besoin d'aucun JavaScript pour fonctionner : la
 * navigation, le menu mobile et les formulaires tiennent sans lui. Ce fichier
 * n'ajoute que de l'agrément.
 */

const barre = document.querySelector('nav');

if (null !== barre) {
    /* Barre de navigation : se resserre dès que la page défile. */
    const ajusterLaBarre = () => {
        const defile = window.scrollY > 50;

        barre.classList.toggle('py-2', defile);
        barre.classList.toggle('shadow-md', defile);
        barre.classList.toggle('py-4', !defile);
        barre.classList.toggle('shadow-sm', !defile);
    };

    window.addEventListener('scroll', ajusterLaBarre, { passive: true });

    /* Une page rouverte à mi-hauteur doit trouver la barre déjà resserrée. */
    ajusterLaBarre();
}

/*
 * Enfoncement des boutons.
 *
 * L'écouteur est posé sur le document plutôt que sur chaque bouton : les
 * gabarits en produisent un nombre variable, et certains apparaissent après le
 * chargement. Un écouteur unique les couvre tous, y compris ceux à venir.
 *
 * Les boutons qui déclarent déjà `active:scale-*` dans leurs classes — ceux des
 * maquettes de pôle — sont laissés de côté : ils obtiennent l'effet par CSS, et
 * l'ajouter une seconde fois ferait se disputer deux facteurs d'échelle.
 */
const aDejaSonEffet = (bouton) => bouton.className.includes('active:scale-');

document.addEventListener('mousedown', (evenement) => {
    const bouton = evenement.target.closest('button');

    if (null !== bouton && !aDejaSonEffet(bouton)) {
        bouton.classList.add('scale-95');
    }
});

const relacher = (evenement) => {
    const bouton = evenement.target.closest('button');

    if (null !== bouton) {
        bouton.classList.remove('scale-95');
    }
};

document.addEventListener('mouseup', relacher);
document.addEventListener('mouseleave', relacher, true);

/*
 * Apparition au défilement (maquette Prestations).
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI RETIRER `visible` AVANT DE L'AJOUTER
 *
 *  La maquette pose `reveal-on-scroll visible` sur ses blocs : ils sont donc
 *  déjà révélés dans le fichier livré, et l'observateur n'y change rien.
 *
 *  Le gabarit conserve cette paire, et pour une bonne raison :
 *  `.reveal-on-scroll` seul vaut `opacity: 0`. Si le contenu naissait masqué,
 *  toute personne dont le script ne s'exécute pas — réseau coupé en cours de
 *  chargement, extension bloquante, navigateur ancien — verrait une page
 *  blanche.
 *
 *  L'ordre est donc inversé : c'est le script qui masque, juste avant
 *  d'observer. Sans lui, `visible` reste en place et tout s'affiche.
 * ─────────────────────────────────────────────────────────────────────────
 */
const aReveler = document.querySelectorAll('.reveal-on-scroll');

if (aReveler.length > 0 && 'IntersectionObserver' in window) {
    const observateur = new IntersectionObserver((entrees) => {
        entrees.forEach((entree) => {
            if (entree.isIntersecting) {
                entree.target.classList.add('visible');
                /* Une fois révélé, un bloc n'a plus à être suivi. */
                observateur.unobserve(entree.target);
            }
        });
    }, { threshold: 0.1 });

    aReveler.forEach((bloc) => {
        bloc.classList.remove('visible');
        observateur.observe(bloc);
    });
}

/*
 * Flèches du carrousel de témoignages.
 *
 * La maquette dessine les deux boutons mais ne les branche sur rien : au clic,
 * il ne se passe rien. La bande défile déjà au doigt et à la molette ; ces
 * écouteurs rendent simplement les flèches conformes à ce qu'elles annoncent.
 *
 * Le pas est la largeur de la première carte, gouttière comprise — une carte
 * par clic, et le calage `snap-start` fait le reste.
 */
document.querySelectorAll('[data-defilement]').forEach((bouton) => {
    bouton.addEventListener('click', () => {
        const bande = bouton.closest('section')?.querySelector('[data-carrousel]');
        const carte = bande?.firstElementChild;

        if (!bande || !carte) {
            return;
        }

        const gouttiere = parseFloat(getComputedStyle(bande).columnGap) || 0;
        const pas = (carte.getBoundingClientRect().width + gouttiere)
            * Number(bouton.dataset.defilement);

        bande.scrollBy({ left: pas, behavior: 'smooth' });
    });
});
