# Construit les APK de distribution et les depose sous `public/apk/`.
#
#     .\construire_apk.ps1
#     .\construire_apk.ps1 -Application collecteur
#     .\construire_apk.ps1 -UrlApi http://192.168.1.42/metho-services/public
#
# ---------------------------------------------------------------------------
#  CE QUE CE SCRIPT PROTEGE
#
#  Trois erreurs se paient apres coup, une fois l'APK sur le telephone des
#  utilisateurs :
#
#   * compiler sans `--dart-define=API_BASE_URL` embarque le defaut du code —
#     aujourd'hui le serveur de production, ce qui va, mais un `flutter build`
#     lance depuis un poste ou ce defaut a ete modifie ne le dirait pas ;
#   * `--flavor` est obligatoire des lors que des variantes existent, et une
#     erreur de couple flavor/point d'entree produit un binaire qui porte le
#     nom d'une application et le code de l'autre — rien ne le signale ;
#   * un APK non signe par la cle de distribution s'installe tres bien, et se
#     revele impossible a mettre a jour six mois plus tard.
#
#  Le script fixe les trois, puis ecrit `applications.json` — le manifeste que
#  lit le back office pour afficher version, taille et empreinte.
# ---------------------------------------------------------------------------

param(
    # `client`, `collecteur`, ou `tout`.
    [ValidateSet('client', 'collecteur', 'tout')]
    [string]$Application = 'tout',

    # Racine de l'API que joindra l'application. Sans `/` final : tous les
    # chemins du code en portent un au debut.
    [string]$UrlApi = 'http://metho-services.31.207.39.182.nip.io',

    # Identifiant client *web* du projet Google, pour la connexion par compte
    # Google. Vide — le defaut — desactive le bouton, exactement comme sur le
    # site sans identifiants. Voir docs/connexion-google.md.
    [string]$IdentifiantGoogle = ''
)

$ErrorActionPreference = 'Stop'

$mobile = Split-Path -Parent $PSCommandPath
$racine = Split-Path $mobile -Parent

# `apk` et non `telechargements` : la page qui presente les applications occupe
# l'adresse /telechargements cote Symfony, et un repertoire de meme nom la
# masquerait — Apache sert ce qui existe sur le disque avant de passer la main.
$destination = Join-Path $racine 'public\apk'

$libelles = @{
    'client'     = 'Metho Services'
    'collecteur' = 'Metho Collecteur'
}

# --- Garde-fous ------------------------------------------------------------

if (-not (Test-Path (Join-Path $mobile 'android\key.properties'))) {
    throw @'
android/key.properties est absent : les APK seraient signes avec la cle de
debogage et ne pourraient plus etre mis a jour. Voir docs/deploiement.md,
section « Cle de signature ».
'@
}

if ($UrlApi.EndsWith('/')) {
    throw "UrlApi ne doit pas finir par '/' : $UrlApi"
}

# Une adresse en clair reste possible — le serveur n'a pas encore de
# certificat — mais elle exige que l'hote figure dans
# android/app/src/main/res/xml/network_security_config.xml, faute de quoi
# Android coupe chaque requete sans que l'application puisse le distinguer
# d'une panne reseau.
if ($UrlApi.StartsWith('http://')) {
    $hote = ([Uri]$UrlApi).Host
    $politique = Get-Content (Join-Path $mobile 'android\app\src\main\res\xml\network_security_config.xml') -Raw

    if ($politique -notmatch [regex]::Escape($hote)) {
        throw @"
$hote est joint en HTTP mais n'est pas autorise dans
android/app/src/main/res/xml/network_security_config.xml. L'application se
compilerait, s'installerait, et echouerait sur chaque appel reseau.
"@
    }

    Write-Host "ATTENTION : l'API est jointe en clair ($UrlApi)." -ForegroundColor Yellow
    Write-Host "            Les jetons de session circulent sans chiffrement." -ForegroundColor Yellow
}

# --- Compilation -----------------------------------------------------------

function Construire([string]$nom) {
    Write-Host "`n=== $nom ===" -ForegroundColor Cyan
    Write-Host "  compilation (API : $UrlApi)"

    Push-Location $mobile
    try {
        # `flutter` et Gradle ecrivent leurs avertissements sur stderr. Sous
        # PowerShell 5.1, chaque ligne de stderr d'un executable natif devient
        # un ErrorRecord : avec `$ErrorActionPreference = 'Stop'`, un simple
        # avertissement ferait echouer une compilation reussie. On relache la
        # preference et on juge sur le code de retour, seul critere fiable.
        $prefPrecedente = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        try {
            # `| Out-Host` et non un appel nu : la fonction rend le descriptif
            # de l'application, et TOUT ce qu'un appel ecrit sur la sortie
            # standard s'ajouterait a cette valeur de retour. Sans cette
            # redirection, les centaines de lignes de `flutter build` se
            # retrouvent dans le manifeste JSON, qui devient illisible pour le
            # back office.
            & flutter build apk --release `
                --flavor $nom `
                -t "lib/main_$nom.dart" `
                "--dart-define=API_BASE_URL=$UrlApi" `
                "--dart-define=GOOGLE_SERVER_CLIENT_ID=$IdentifiantGoogle" | Out-Host
        }
        finally {
            $ErrorActionPreference = $prefPrecedente
        }

        if ($LASTEXITCODE -ne 0) { throw "echec de la compilation de $nom" }
    }
    finally {
        Pop-Location
    }

    # Flutter range les variantes par flavor puis par type de compilation.
    $produit = Join-Path $mobile "build\app\outputs\flutter-apk\app-$nom-release.apk"
    if (-not (Test-Path $produit)) { throw "APK introuvable : $produit" }

    New-Item -ItemType Directory -Force -Path $destination | Out-Null

    # Nom de fichier STABLE, sans numero de version : c'est lui qui figure dans
    # les liens deja envoyes par courriel ou colles dans un message. Un nom
    # versionne casserait chaque lien a la publication suivante ; la version
    # reelle est portee par le manifeste, que le back office affiche.
    $fichier = Join-Path $destination "metho-$nom.apk"
    Copy-Item $produit $fichier -Force

    $version = (Get-Content (Join-Path $mobile 'pubspec.yaml') |
        Select-String '^version:\s*(.+)$' |
        Select-Object -First 1).Matches[0].Groups[1].Value.Trim()

    Write-Host ("  OK  ->  {0} ({1:N1} Mo)" -f $fichier, ((Get-Item $fichier).Length / 1MB)) -ForegroundColor Green

    return [ordered]@{
        application = $nom
        libelle     = $libelles[$nom]
        fichier     = "metho-$nom.apk"
        version     = $version
        urlApi      = $UrlApi
        octets      = (Get-Item $fichier).Length
        empreinte   = (Get-FileHash $fichier -Algorithm SHA256).Hash.ToLower()
        compileLe   = (Get-Date).ToString('o')
    }
}

$aFaire = if ($Application -eq 'tout') { @('client', 'collecteur') } else { @($Application) }

# Le manifeste decrit ce qui est REELLEMENT dans le dossier. Compiler une seule
# application ne doit donc pas effacer la ligne de l'autre : on relit l'existant
# et on remplace la seule entree reconstruite.
$manifeste = Join-Path $destination 'applications.json'
$entrees = [ordered]@{}

if (Test-Path $manifeste) {
    $precedent = Get-Content $manifeste -Raw | ConvertFrom-Json
    foreach ($e in $precedent.applications) { $entrees[$e.application] = $e }
}

foreach ($nom in $aFaire) { $entrees[$nom] = Construire $nom }

New-Item -ItemType Directory -Force -Path $destination | Out-Null

# UTF8Encoding($false) : sans le `$false`, .NET ecrit une marque d'ordre des
# octets en tete de fichier — et `json_decode` cote PHP la refuse, sur un
# message qui ne mentionne pas la BOM.
$json = @{ applications = @($entrees.Values) } | ConvertTo-Json -Depth 5
[System.IO.File]::WriteAllText($manifeste, $json, (New-Object System.Text.UTF8Encoding($false)))

Write-Host "`nManifeste : $manifeste" -ForegroundColor Green
Write-Host "Termine." -ForegroundColor Green
