/**
 * Thème « Horizon Ivoirien » — jetons repris de DESIGN.md tel quel.
 *
 * Les couleurs suivent la nomenclature Material 3 (surface / on-surface /
 * container) : c'est celle des maquettes, et la conserver permet de coller un
 * bloc de maquette dans un gabarit sans rien traduire.
 *
 * Trois couleurs sémantiques distinguent les pôles, comme le prévoit la
 * charte : vert pour Marché, bleu royal pour Prestations, ardoise pour
 * Location.
 */
module.exports = {
    content: [
        './assets/**/*.js',
        './templates/**/*.html.twig',
    ],
    darkMode: 'class',
    /**
     * Tailwind ne génère que les classes qu'il lit **littéralement** dans les
     * sources. Or plusieurs gabarits colorent un bloc selon le pôle courant —
     * `bg-{{ pole }}`, `border-{{ pole }}` — une chaîne qu'aucune analyse
     * statique ne peut reconstituer.
     *
     * Elles sont donc déclarées ici. Le coût est de quelques règles CSS ; le
     * défaut inverse est bien pire : une page qui s'affiche sans sa couleur,
     * sans erreur nulle part pour le signaler.
     */
    safelist: [
        ...['marche', 'prestation', 'location'].flatMap((pole) => [
            `bg-pole-${pole}`,
            `bg-pole-${pole}/10`,
            `bg-pole-${pole}/85`,
            `text-pole-${pole}`,
            `border-pole-${pole}`,
            `from-pole-${pole}/10`,
            // Halo de l'étape courante, dans la frise d'avancement partagée
            // par les trois pôles (templates/_frise_commande.html.twig).
            `ring-pole-${pole}/20`,
        ]),
        // La page d'inscription réutilise les mêmes macros en passant
        // `primary` là où les pages de pôle passent leur couleur : l'espace
        // client n'appartient à aucun des trois pôles. Les variantes pleines
        // (`bg-primary`, `text-primary`…) sont écrites littéralement ailleurs
        // et Tailwind les voit ; les deux teintées à 10 %, non.
        'bg-primary/10',
        'from-primary/10',
        // Même raison pour l'échelle d'occupation du parc : le calendrier
        // écrit `occupation-{{ etat }}`, une case par jour et par véhicule.
        ...['libre', 'demande', 'reserve', 'en_cours', 'termine', 'maintenance']
            .map((etat) => `occupation-${etat}`),
    ],
    theme: {
        extend: {
            colors: {
                'surface': '#f9f9fc',
                'surface-dim': '#dadadc',
                'surface-bright': '#f9f9fc',
                'surface-container-lowest': '#ffffff',
                'surface-container-low': '#f3f3f6',
                'surface-container': '#eeeef0',
                'surface-container-high': '#e8e8ea',
                'surface-container-highest': '#e2e2e5',
                'on-surface': '#1a1c1e',
                'on-surface-variant': '#3e4945',
                'inverse-surface': '#2f3133',
                'inverse-on-surface': '#f0f0f3',
                'outline': '#6e7975',
                'outline-variant': '#bec9c4',
                'surface-tint': '#006b59',
                'primary': '#005344',
                'on-primary': '#ffffff',
                'primary-container': '#006d5b',
                'on-primary-container': '#96ebd5',
                'inverse-primary': '#81d6c0',
                'secondary': '#7e5700',
                'on-secondary': '#ffffff',
                'secondary-container': '#feb72a',
                'on-secondary-container': '#6c4a00',
                'tertiary': '#7e2f00',
                'on-tertiary': '#ffffff',
                'tertiary-container': '#a54000',
                'on-tertiary-container': '#ffd1bf',
                'error': '#ba1a1a',
                'on-error': '#ffffff',
                'error-container': '#ffdad6',
                'on-error-container': '#93000a',
                'primary-fixed': '#9df3dc',
                'primary-fixed-dim': '#81d6c0',
                'on-primary-fixed': '#00201a',
                'on-primary-fixed-variant': '#005143',
                'secondary-fixed': '#ffdeac',
                'secondary-fixed-dim': '#ffba36',
                'on-secondary-fixed': '#281900',
                'on-secondary-fixed-variant': '#604100',
                'tertiary-fixed': '#ffdbcd',
                'tertiary-fixed-dim': '#ffb595',
                'on-tertiary-fixed': '#351000',
                'on-tertiary-fixed-variant': '#7c2e00',
                'background': '#f9f9fc',
                'on-background': '#1a1c1e',
                'surface-variant': '#e2e2e5',
                // Couleurs de pôle, pour que l'œil situe un écran d'un coup.
                'pole-marche': '#005344',
                'pole-prestation': '#1e40af',
                'pole-location': '#334155',
            },
            fontFamily: {
                'headline': ['Montserrat', 'system-ui', 'sans-serif'],
                'body': ['Inter', 'system-ui', 'sans-serif'],
                /*
                 * Alias portant le nom du *style* et non celui de la famille.
                 *
                 * Les maquettes du site vitrine écrivent `font-display-lg` ou
                 * `font-body-md` là où le back office écrit `font-headline` /
                 * `font-body` : c'est la nomenclature Material 3, où un style
                 * désigne d'un seul nom une famille et une taille.
                 *
                 * Les deux nomenclatures cohabitent volontairement. Renommer
                 * les classes des maquettes pour les faire entrer dans la
                 * nôtre obligerait à retraduire chaque bloc collé depuis
                 * Figma — exactement ce que la reprise des jetons Material 3
                 * cherchait à éviter.
                 */
                'display-lg': ['Montserrat', 'system-ui', 'sans-serif'],
                'display-lg-mobile': ['Montserrat', 'system-ui', 'sans-serif'],
                'headline-md': ['Montserrat', 'system-ui', 'sans-serif'],
                'body-lg': ['Inter', 'system-ui', 'sans-serif'],
                'body-md': ['Inter', 'system-ui', 'sans-serif'],
                'label-sm': ['Inter', 'system-ui', 'sans-serif'],
            },
            fontSize: {
                'display-lg': ['48px', { lineHeight: '56px', letterSpacing: '-0.02em', fontWeight: '700' }],
                // Déclinaison mobile du grand titre, employée par les maquettes
                // du site vitrine.
                'display-lg-mobile': ['32px', { lineHeight: '40px', fontWeight: '700' }],
                'headline-md': ['24px', { lineHeight: '32px', fontWeight: '600' }],
                'body-lg': ['18px', { lineHeight: '28px' }],
                'body-md': ['16px', { lineHeight: '24px' }],
                'label-sm': ['12px', { lineHeight: '16px', letterSpacing: '0.05em', fontWeight: '600' }],
            },
            borderRadius: {
                DEFAULT: '0.5rem',
                'md': '0.75rem',
                'lg': '1rem',
                'xl': '1.5rem',
            },
            spacing: {
                // Pas de base de l'échelle, employé par les maquettes de pôle
                // (`gap-base`) là où le back office écrit `gap-2`.
                'base': '8px',
                'stack-sm': '4px',
                'stack-md': '12px',
                'stack-lg': '24px',
                'gutter': '24px',
                'margin-mobile': '16px',
                'margin-desktop': '64px',
            },
        },
    },
    plugins: [],
};
