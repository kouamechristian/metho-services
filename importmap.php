<?php

/**
 * Returns the importmap for this application.
 *
 * - "path" is a path inside the asset mapper system. Use the
 *     "debug:asset-map" command to see the full list of paths.
 *
 * - "entrypoint" (JavaScript only) set to true for any module that will
 *     be used as an "entrypoint" (and passed to the importmap() Twig function).
 *
 * The "importmap:require" command can be used to add new entries to this file.
 */
return [
    'app' => [
        'path' => './assets/app.js',
        'entrypoint' => true,
    ],
    /*
     * Animations de la coquille publique. Point d'entrée distinct, et non un
     * import depuis `app.js` : `app.js` est chargé partout, y compris par le
     * back office, dont la barre latérale n'a que faire d'un effet de
     * défilement écrit pour l'en-tête du site vitrine.
     */
    'vitrine' => [
        'path' => './assets/vitrine.js',
        'entrypoint' => true,
    ],
];
