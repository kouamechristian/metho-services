#!/usr/bin/env bash
#
# Mise en ligne de Metho Services sur le VPS. À lancer SUR LE SERVEUR.
#
#     cd /var/www/metho-services
#     ./deploiement/mise_en_ligne.sh
#
# Le script est fait pour être relancé autant de fois qu'on veut : il n'installe
# rien qui existe déjà et ne touche ni à `.env.local`, ni aux clés JWT, ni aux
# binaires déposés dans `public/apk/`. Une deuxième exécution ne casse rien.
#
# Ce qu'il ne fait PAS, volontairement :
#
#   * il ne crée pas la base ni l'utilisateur MySQL — un mot de passe ne se
#     laisse pas dans un script versionné ;
#   * il ne transfère pas les APK ni les applications web, qui sont compilés
#     sur le poste de développement (voir deploiement/transferer.ps1) ;
#   * il ne pose pas le certificat TLS (voir deploiement/apache/).
#
# Voir docs/deploiement.md pour la procédure complète, première fois comprise.

set -euo pipefail

racine="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$racine"

titre() { printf '\n\033[1;36m=== %s ===\033[0m\n' "$1"; }
ok()    { printf '\033[0;32m  ✓ %s\033[0m\n' "$1"; }
alerte(){ printf '\033[0;33m  ! %s\033[0m\n' "$1"; }
erreur(){ printf '\033[0;31m  ✗ %s\033[0m\n' "$1" >&2; exit 1; }

# ---------------------------------------------------------------------------
#  Garde-fous
# ---------------------------------------------------------------------------

titre 'Vérifications'

[[ -f composer.json ]] || erreur "à lancer depuis la racine du projet (composer.json introuvable)"

# `.env.local` porte les secrets de CE serveur : identifiants de base, secret
# applicatif, passphrase JWT. Il n'est pas versionné — donc absent d'un clone
# frais. Poursuivre sans lui produirait un site qui démarre avec la
# configuration de développement, base locale comprise.
[[ -f .env.local ]] || erreur ".env.local est absent : voir docs/deploiement.md § Configuration"

grep -q '^APP_ENV=prod' .env.local || alerte "APP_ENV=prod n'apparaît pas dans .env.local"

command -v composer >/dev/null || erreur 'composer est introuvable'
command -v php >/dev/null || erreur 'php est introuvable'

php -r 'exit(version_compare(PHP_VERSION, "8.2", ">=") ? 0 : 1);' \
    || erreur "PHP 8.2 minimum (version installée : $(php -r 'echo PHP_VERSION;'))"

ok "PHP $(php -r 'echo PHP_VERSION;')"

# ---------------------------------------------------------------------------
#  Dépendances
# ---------------------------------------------------------------------------

titre 'Dépendances PHP'

# `--no-dev` : ni PHPUnit, ni le profiler, ni MakerBundle sur un serveur
# public. `--optimize-autoloader` construit la table de classes complète, ce
# qui supprime les recherches de fichiers à chaque requête.
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
ok 'dépendances installées'

# ---------------------------------------------------------------------------
#  Clés de signature des jetons d'API
# ---------------------------------------------------------------------------

titre 'Clés JWT'

if [[ -f config/jwt/private.pem ]]; then
    ok 'clés déjà en place (inchangées)'
else
    # Les clés du poste de développement ne doivent PAS être recopiées ici :
    # une clé privée qui a circulé n'est plus privée. Celles-ci sont générées
    # sur le serveur, et la passphrase lue dans `.env.local`.
    php bin/console lexik:jwt:generate-keypair --no-interaction
    ok 'paire de clés générée'
    alerte 'les jetons déjà émis (applications mobiles connectées) deviennent invalides'
fi

chmod 640 config/jwt/private.pem

# ---------------------------------------------------------------------------
#  Base de données
# ---------------------------------------------------------------------------

titre 'Base de données'

# `--allow-no-migration` : une mise en ligne sans nouvelle migration est le cas
# courant, et ne doit pas rendre un code d'erreur qui ferait échouer le script.
php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
ok 'migrations appliquées'

# ---------------------------------------------------------------------------
#  Assets
# ---------------------------------------------------------------------------

titre 'Feuilles de style et assets'

# Tailwind analyse les gabarits Twig pour ne garder que les classes réellement
# utilisées : une page ajoutée depuis la dernière compilation s'afficherait
# sans ses styles si cette étape était sautée.
php bin/console tailwind:build --minify
ok 'CSS compilé'

# AssetMapper : copie et versionne les fichiers de `assets/` sous
# `public/assets/`. En production, les gabarits pointent sur ces noms
# versionnés — sans compilation, ils sont introuvables et la page arrive nue.
php bin/console asset-map:compile
ok 'assets compilés'

# ---------------------------------------------------------------------------
#  Cache
# ---------------------------------------------------------------------------

titre 'Cache applicatif'

php bin/console cache:clear
php bin/console cache:warmup
ok 'cache reconstruit'

# ---------------------------------------------------------------------------
#  Droits
# ---------------------------------------------------------------------------

titre 'Droits'

# Le serveur web écrit dans `var/` (cache, journaux) et dans `var/uploads/`
# (justificatifs, livrables, photos). Le reste lui est accessible en lecture
# seule : un serveur qui peut réécrire son propre code transforme n'importe
# quelle faille d'envoi de fichier en exécution de code.
utilisateur_web="${UTILISATEUR_WEB:-www-data}"

if id -u "$utilisateur_web" >/dev/null 2>&1; then
    mkdir -p var/uploads public/apk
    chown -R "$utilisateur_web":"$utilisateur_web" var public/apk
    find var -type d -exec chmod 750 {} +
    ok "var/ et public/apk/ appartiennent à $utilisateur_web"
else
    alerte "utilisateur $utilisateur_web inconnu : droits non modifiés"
    alerte 'relancer avec UTILISATEUR_WEB=<utilisateur du serveur web>'
fi

# ---------------------------------------------------------------------------
#  État de la publication mobile
# ---------------------------------------------------------------------------

titre 'Applications mobiles'

for application in client collecteur; do
    if [[ -f "public/apk/metho-$application.apk" ]]; then
        ok "metho-$application.apk présent ($(du -h "public/apk/metho-$application.apk" | cut -f1))"
    else
        alerte "metho-$application.apk absent — à transférer depuis le poste de développement"
    fi
done

[[ -d public/mobile/client ]] || alerte 'public/mobile/ absent : les versions web ne sont pas publiées'

printf '\n\033[0;32mMise en ligne terminée.\033[0m\n'
printf 'Vérifiez : http://metho-services.31.207.39.182.nip.io/\n\n'
