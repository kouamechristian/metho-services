# Construit les deux applications web et les installe sous `public/mobile/`.
#
#     .\deployer_web.ps1                       # pour XAMPP (sous-dossier)
#     .\deployer_web.ps1 -Cible production     # pour le VPS (racine du domaine)
#     .\deployer_web.ps1 -Application collecteur
#
# Pourquoi un script plutot que deux lignes notees quelque part : la commande
# porte trois reglages qu'on ne peut pas deviner et dont chacun casse
# silencieusement s'il manque.
#
#  * `--base-href` doit finir par `/` et correspondre exactement au dossier de
#    destination, sinon la page charge mais aucun asset ne suit ;
#  * `API_BASE_URL` est *relatif*, pour que la page et l'API partagent la meme
#    origine : c'est ce qui evite d'avoir a installer un bundle CORS ;
#  * le `.htaccess` doit etre recopie a la main — `flutter build` ignore les
#    fichiers caches, et sans lui Apache renvoie le dossier vers Symfony, qui
#    repond 404.
#
# ---------------------------------------------------------------------------
#  LES DEUX CIBLES
#
#  En local, Symfony est servi depuis un sous-dossier d'Apache :
#  l'application vit sous `/metho-services/public/mobile/client/`, et c'est ce
#  prefixe que porte l'API. Sur le VPS, la racine du domaine EST `public/` :
#  le prefixe disparait, l'application vit sous `/mobile/client/` et l'API
#  repond a `/api/...`.
#
#  Compiler avec le mauvais prefixe donne une page qui s'affiche et qui ne
#  joint rien — l'erreur ne se voit qu'a la premiere connexion. D'ou le
#  parametre, plutot qu'une constante qu'on modifie a la main avant chaque
#  mise en ligne.
# ---------------------------------------------------------------------------

param(
    # `client`, `collecteur`, ou `tout`.
    [ValidateSet('client', 'collecteur', 'tout')]
    [string]$Application = 'tout',

    # `local` (XAMPP, sous-dossier) ou `production` (VPS, racine du domaine).
    [ValidateSet('local', 'production')]
    [string]$Cible = 'local'
)

$ErrorActionPreference = 'Stop'

$mobile = $PSScriptRoot
$public = Join-Path (Split-Path $mobile -Parent) 'public\mobile'

# Chaine vide en production : l'application et l'API partagent la racine du
# domaine. Dio recoit alors une `baseUrl` vide, et les chemins — qui commencent
# tous par `/` — sont resolus par le navigateur contre l'origine de la page.
$baseUrlApi = if ($Cible -eq 'production') { '' } else { '/metho-services/public' }

# Ce que `web/` ne peut pas porter tout seul.
#
# Le dossier `web/` est unique et sert aux deux compilations : son
# `index.html` et son `manifest.json` seraient donc identiques des deux cotes.
# Les icones, le titre de l'onglet et le nom affiche a l'installation sont
# reappliques ici, apres la copie.
$identites = @{
    'client'     = @{
        Titre       = 'Metho Services'
        Description = 'Commandez au marche, demandez une prestation, reservez un vehicule et suivez vos dossiers.'
    }
    'collecteur' = @{
        Titre       = 'Metho Collecteur'
        Description = 'Vos missions affectees, la saisie des depenses et la photo des recus.'
    }
}

function Publier([string]$nom) {
    $href = "$baseUrlApi/mobile/$nom/"
    $cible = Join-Path $public $nom

    Write-Host "`n=== $nom ===" -ForegroundColor Cyan
    Write-Host "  compilation ($href)"

    Push-Location $mobile
    try {
        # `flutter` ecrit ses avertissements sur stderr. Sous Windows
        # PowerShell 5.1, chaque ligne de stderr d'un executable natif devient
        # un ErrorRecord — avec `$ErrorActionPreference = 'Stop'`, un simple
        # avertissement ferait donc echouer un build parfaitement reussi. On
        # relache la preference le temps de l'appel et on juge sur le seul
        # critere fiable : le code de retour.
        $prefPrecedente = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        try {
            & flutter build web --release `
                -t "lib/main_$nom.dart" `
                "--base-href=$href" `
                "--dart-define=API_BASE_URL=$baseUrlApi" `
                --no-wasm-dry-run
        }
        finally {
            $ErrorActionPreference = $prefPrecedente
        }

        if ($LASTEXITCODE -ne 0) { throw "echec de la compilation de $nom" }
    }
    finally {
        Pop-Location
    }

    Write-Host "  installation dans $cible"
    if (Test-Path $cible) { Remove-Item $cible -Recurse -Force }
    New-Item -ItemType Directory -Force -Path $public | Out-Null
    Copy-Item (Join-Path $mobile 'build\web') $cible -Recurse

    # Flutter ne recopie pas les fichiers caches : sans cette ligne, l'URL du
    # dossier tombe sur le controleur frontal de Symfony.
    Copy-Item (Join-Path $mobile 'web\.htaccess') (Join-Path $cible '.htaccess') -Force

    Marquer $nom $cible

    $hote = if ($Cible -eq 'production') { 'http://metho-services.31.207.39.182.nip.io' } else { "http://localhost$baseUrlApi" }
    Write-Host "  OK  ->  $hote/mobile/$nom/" -ForegroundColor Green
}

function Marquer([string]$nom, [string]$cible) {
    $identite = $identites[$nom]
    $icones = Join-Path $mobile "web\icones\$nom"

    Write-Host '  identite : icones, manifeste, titre'

    Copy-Item (Join-Path $icones 'Icon-*.png') (Join-Path $cible 'icons') -Force
    Copy-Item (Join-Path $icones 'favicon.png') (Join-Path $cible 'favicon.png') -Force
    Copy-Item (Join-Path $mobile "web\manifestes\$nom.json") (Join-Path $cible 'manifest.json') -Force

    # Le titre de l'onglet, et le nom que iOS retient quand la page est
    # ajoutee a l'ecran d'accueil. Les deux viennent du gabarit de Flutter et
    # affichent encore `metho_services_mobile` si on n'y touche pas.
    $index = Join-Path $cible 'index.html'
    $html = [System.IO.File]::ReadAllText($index)

    $html = $html -replace '<title>[^<]*</title>', "<title>$($identite.Titre)</title>"
    $html = $html -replace '(<meta name="apple-mobile-web-app-title" content=")[^"]*(")', "`${1}$($identite.Titre)`${2}"
    $html = $html -replace '(<meta name="description" content=")[^"]*(")', "`${1}$($identite.Description)`${2}"

    # UTF8Encoding($false) : sans le `$false`, .NET ecrit une marque d'ordre
    # des octets en tete de fichier.
    [System.IO.File]::WriteAllText($index, $html, (New-Object System.Text.UTF8Encoding($false)))
}

$aFaire = if ($Application -eq 'tout') { @('client', 'collecteur') } else { @($Application) }
foreach ($nom in $aFaire) { Publier $nom }

Write-Host "`nTermine." -ForegroundColor Green
