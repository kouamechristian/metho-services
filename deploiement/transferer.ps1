# Transfere sur le VPS ce qui est compile sur le poste : les APK Android et les
# applications web. A lancer DEPUIS LE POSTE DE DEVELOPPEMENT.
#
#     .\deploiement\transferer.ps1
#     .\deploiement\transferer.ps1 -Quoi apk
#
# ---------------------------------------------------------------------------
#  POURQUOI CES FICHIERS NE PASSENT PAS PAR GIT
#
#  Un APK pese ~55 Mo et l'application web compilee ~35 Mo. Versionnes, ils
#  ajouteraient une centaine de mega-octets a l'historique A CHAQUE
#  publication — un depot qu'on ne clone plus. Ils sont donc exclus (voir
#  .gitignore) et transferes a part : `git pull` apporte le code, ce script
#  apporte les binaires.
#
#  Consequence a connaitre : une mise en ligne qui ne fait que `git pull`
#  laisse en place les APK de la publication precedente. C'est voulu — publier
#  une application mobile est une decision, pas un effet de bord d'un
#  deploiement.
# ---------------------------------------------------------------------------

param(
    # `apk`, `web`, ou `tout`.
    [ValidateSet('apk', 'web', 'tout')]
    [string]$Quoi = 'tout',

    [string]$Hote = 'root@31.207.39.182',

    [string]$Racine = '/var/www/metho-services'
)

$ErrorActionPreference = 'Stop'

$projet = Split-Path (Split-Path -Parent $PSCommandPath) -Parent

if (-not (Get-Command scp -ErrorAction SilentlyContinue)) {
    throw @'
scp est introuvable. Il est fourni par le client OpenSSH de Windows :
  Parametres > Systeme > Fonctionnalites facultatives > Client OpenSSH
'@
}

function Envoyer([string]$source, [string]$destination, [string]$libelle) {
    if (-not (Test-Path $source)) {
        Write-Host "  ignore : $libelle (rien a envoyer dans $source)" -ForegroundColor Yellow
        return
    }

    Write-Host "`n=== $libelle ===" -ForegroundColor Cyan
    Write-Host "  $source"
    Write-Host "  -> ${Hote}:$destination"

    # `mkdir -p` avant chaque envoi : scp ne cree pas les repertoires
    # intermediaires et echouerait sur une installation fraiche.
    & ssh $Hote "mkdir -p '$destination'"
    if ($LASTEXITCODE -ne 0) { throw "impossible de creer $destination sur le serveur" }

    # `-r` sur le CONTENU du dossier (`\*`), et non sur le dossier lui-meme :
    # `scp -r dossier cible/` cree `cible/dossier`, ce qui produirait
    # `public/apk/apk/` a la deuxieme execution.
    & scp -r "$source\*" "${Hote}:$destination/"
    if ($LASTEXITCODE -ne 0) { throw "echec du transfert de $libelle" }

    Write-Host '  OK' -ForegroundColor Green
}

if ($Quoi -in @('apk', 'tout')) {
    Envoyer (Join-Path $projet 'public\apk') "$Racine/public/apk" 'Applications Android (APK + manifeste)'
}

if ($Quoi -in @('web', 'tout')) {
    Envoyer (Join-Path $projet 'public\mobile') "$Racine/public/mobile" 'Applications web (Flutter web)'
}

# Les fichiers arrivent avec le compte utilise pour la connexion ; le serveur
# web doit pouvoir les lire.
Write-Host "`nRemise des droits sur le serveur..." -ForegroundColor Cyan
& ssh $Hote "chown -R www-data:www-data '$Racine/public/apk' '$Racine/public/mobile' 2>/dev/null; chmod -R a+rX '$Racine/public/apk' '$Racine/public/mobile' 2>/dev/null; true"

Write-Host "`nTermine." -ForegroundColor Green
Write-Host "Verifiez : http://metho-services.31.207.39.182.nip.io/telechargements"
