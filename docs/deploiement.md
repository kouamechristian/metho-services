# Mise en ligne — VPS `metho-services.31.207.39.182.nip.io`

Procédure complète de mise en ligne : le site Symfony, l'API que joignent les applications
mobiles, et la distribution des APK Android.

| Élément | Emplacement |
|---|---|
| VirtualHost Apache | [`deploiement/apache/metho-services.conf`](../deploiement/apache/metho-services.conf) |
| Script de mise en ligne (serveur) | [`deploiement/mise_en_ligne.sh`](../deploiement/mise_en_ligne.sh) |
| Transfert des binaires (poste) | [`deploiement/transferer.ps1`](../deploiement/transferer.ps1) |
| Compilation des APK | [`mobile/construire_apk.ps1`](../mobile/construire_apk.ps1) |
| Compilation des applications web | [`mobile/deployer_web.ps1`](../mobile/deployer_web.ps1) |
| Écran de suivi | Back office → **Outils → Applications mobiles** |

---

## 1. Ce que le nom `nip.io` change, et ce qu'il ne change pas

`metho-services.31.207.39.182.nip.io` se résout tout seul vers `31.207.39.182` : nip.io répond
à toute requête DNS de la forme `<libre>.<ip>.nip.io` par l'adresse qu'elle contient. Aucune
zone à déclarer, aucun délai de propagation.

C'est un **vrai nom d'hôte** : Apache peut le servir en VirtualHost, Let's Encrypt peut le
certifier, et les applications mobiles peuvent l'appeler. Ce n'est pas une adresse
provisoire au sens technique — seulement au sens commercial.

Le jour où un domaine propre est acheté, trois endroits changent :

1. `ServerName` dans le VirtualHost ;
2. l'adresse compilée dans les APK (`-UrlApi`) — **les applications déjà installées gardent
   l'ancienne** et devront être remplacées ;
3. l'hôte autorisé dans `mobile/android/app/src/main/res/xml/network_security_config.xml`,
   tant que le service est en HTTP.

---

## 2. Première mise en ligne

### 2.1 Prérequis sur le serveur

```bash
sudo apt update
sudo apt install -y apache2 php8.2 php8.2-{cli,mysql,xml,mbstring,curl,zip,intl,gd} \
                    mariadb-server composer git unzip
sudo a2enmod rewrite headers expires
```

`php-intl` n'est pas facultatif : les dates et les montants des documents sont formatés par
`twig/intl-extra`, qui s'appuie dessus.

### 2.2 Récupérer le code

```bash
sudo mkdir -p /var/www/metho-services
sudo chown "$USER" /var/www/metho-services
git clone <url-du-depot> /var/www/metho-services
cd /var/www/metho-services
```

### 2.3 Base de données

```bash
sudo mariadb
```

```sql
CREATE DATABASE metho_services CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'metho'@'localhost' IDENTIFIED BY '<mot-de-passe-solide>';
GRANT ALL PRIVILEGES ON metho_services.* TO 'metho'@'localhost';
FLUSH PRIVILEGES;
SELECT VERSION();   -- à reporter dans serverVersion, à l'identique
```

> `serverVersion` n'est pas une indication : Doctrine s'en sert pour choisir sa plateforme SQL.
> Déclarer MariaDB devant un MySQL fait échouer toute lecture du schéma sur un message qui ne
> dit rien de la vraie cause.

### 2.4 Configuration — `.env.local`

Ce fichier n'est **pas versionné** : il porte les secrets de ce serveur, et lui seul.

```bash
cat > /var/www/metho-services/.env.local <<'EOF'
APP_ENV=prod
APP_DEBUG=0

# php -r "echo bin2hex(random_bytes(16));"
APP_SECRET=<32 caractères hexadécimaux>

# « localhost » et non 127.0.0.1 : la connexion passe alors par le socket Unix.
DATABASE_URL="mysql://metho:<mot-de-passe>@localhost:3306/metho_services?serverVersion=<version-relevée>&charset=utf8mb4"

# Déverrouille config/jwt/private.pem — générée à l'étape suivante.
JWT_PASSPHRASE=<phrase longue, propre à ce serveur>

# Mentions légales imprimées sur les devis et factures (docs/documents.md).
SOCIETE_ADRESSE=""
SOCIETE_TELEPHONE=""
SOCIETE_EMAIL=""
SOCIETE_RCCM=""
SOCIETE_COMPTE_CONTRIBUABLE=""
EOF

chmod 600 /var/www/metho-services/.env.local
```

**Les clés JWT ne se recopient pas depuis le poste de développement.** Une clé privée qui a
circulé n'est plus privée : le script de mise en ligne en génère une paire sur le serveur.

### 2.5 VirtualHost

```bash
sudo cp deploiement/apache/metho-services.conf /etc/apache2/sites-available/
sudo a2ensite metho-services
sudo apache2ctl configtest && sudo systemctl reload apache2
```

### 2.6 Lancer la mise en ligne

```bash
cd /var/www/metho-services
chmod +x deploiement/mise_en_ligne.sh   # une fois : git ne conserve pas le bit d'exécution sous Windows
./deploiement/mise_en_ligne.sh
```

La première exécution télécharge le binaire autonome de Tailwind (~10 Mo, une seule fois) : le
serveur doit pouvoir sortir sur Internet.

Le script installe les dépendances sans les outils de développement, génère les clés JWT si
elles manquent, applique les migrations, compile le CSS et les assets, reconstruit le cache et
remet les droits. Il est **rejouable** : c'est le même script à chaque mise à jour.

### 2.7 Créer le premier compte

Une base fraîche n'a aucun compte : personne ne peut se connecter au back office, et aucun
écran ne permet d'en créer un — c'est ce qui empêche un inconnu de se déclarer administrateur
sur une installation neuve.

```bash
php bin/console app:create-admin
```

La commande demande l'adresse, le nom et le mot de passe (8 caractères minimum). Les options
`--email`, `--nom`, `--prenom` et `--password` permettent de tout passer en une ligne — à
éviter, l'historique du shell garderait le mot de passe.

---

## 3. Mises à jour suivantes

```bash
cd /var/www/metho-services
git pull
./deploiement/mise_en_ligne.sh
```

`git pull` apporte le code ; il n'apporte **pas** les APK ni les applications web, qui ne sont
pas versionnés (§ 5).

---

## 4. Applications mobiles — API et compilation

### 4.1 L'adresse de l'API est *dans* le binaire

Une application Flutter reçoit l'adresse de l'API par `--dart-define` au moment de la
compilation : elle est **gravée dans le binaire**. Il n'existe aucun écran de réglage, et
c'est délibéré — un utilisateur n'a pas à connaître l'adresse d'un serveur.

Conséquence : changer l'adresse du serveur oblige à recompiler et à rediffuser. Le défaut, dans
[`environnement.dart`](../mobile/lib/noyau/config/environnement.dart), vise la production, de
sorte qu'un binaire compilé sans option soit utilisable plutôt que muet.

### 4.2 Compiler les APK

Sur le poste de développement (Windows, Flutter et Android SDK installés) :

```powershell
cd mobile
.\construire_apk.ps1                     # les deux applications
.\construire_apk.ps1 -Application client # une seule
```

Le script refuse de partir si la clé de signature manque, si l'adresse d'API finit par `/`, ou
si elle est en HTTP sans que l'hôte figure dans la politique réseau Android — les trois erreurs
qui ne se voient qu'une fois l'APK installé chez quelqu'un.

Il dépose `metho-client.apk`, `metho-collecteur.apk` et `applications.json` dans `public/apk/`.

### 4.3 Compiler les applications web

```powershell
cd mobile
.\deployer_web.ps1 -Cible production
```

`-Cible production` compile pour la **racine du domaine** ; sans lui, le préfixe
`/metho-services/public` du poste XAMPP est embarqué, et la page s'affiche sans jamais joindre
l'API.

---

## 5. Publier les binaires sur le serveur

```powershell
.\deploiement\transferer.ps1            # APK + applications web
.\deploiement\transferer.ps1 -Quoi apk
```

Le transfert se fait par `scp` ; adaptez `-Hote` et `-Racine` si l'accès diffère.

Une fois en place :

- page publique : <http://metho-services.31.207.39.182.nip.io/telechargements> ;
- suivi interne : back office → **Outils → Applications mobiles** (version, taille, empreinte,
  QR code, adresse à recopier).

L'écran de suivi affiche **l'empreinte SHA-256** du binaire servi. C'est ce qui permet de
répondre à « la version que j'ai sur mon téléphone est-elle celle du serveur ? » sans avoir à
deviner.

---

## 6. Clé de signature Android

`mobile/android/key.properties` et `mobile/android/metho-services.jks` ne sont pas versionnés,
et **ne doivent pas l'être** : le fichier `.jks` porte la clé privée qui signe les
applications.

> **Sauvegardez ces deux fichiers hors du poste.** Android identifie une mise à jour par la
> signature de l'APK : un binaire signé avec une autre clé n'est pas « la version suivante »,
> c'est une autre application. Le système refuse alors l'installation par-dessus, et le seul
> chemin restant est de désinstaller — donc de faire perdre à chaque utilisateur ses données
> locales et sa session. La clé ne se régénère pas ; il n'existe aucune procédure de
> récupération.

Si `key.properties` est absent, la compilation ne s'arrête pas : elle retombe sur la clé de
débogage, en l'annonçant. Un tel binaire s'installe très bien — et devient impossible à mettre
à jour six mois plus tard. `construire_apk.ps1` refuse donc de produire une publication dans ce
cas.

---

## 7. HTTPS

Le service est aujourd'hui servi **en clair**. Les identifiants et les jetons de session
circulent donc sans chiffrement : un jeton intercepté vaut la session de son porteur pendant
quinze minutes.

Deux points en dépendent :

- Android refuse le HTTP en clair depuis l'API 28. L'application ne fonctionne que grâce à une
  exception **nominative** posée dans
  [`network_security_config.xml`](../mobile/android/app/src/main/res/xml/network_security_config.xml),
  limitée à l'hôte de production.
- Aucun en-tête HSTS n'est posé : il forcerait les navigateurs vers une adresse HTTPS qui
  n'existe pas encore.

### Poser le certificat

```bash
sudo apt install -y certbot python3-certbot-apache
sudo certbot --apache -d metho-services.31.207.39.182.nip.io
```

Let's Encrypt délivre pour les domaines `nip.io`.

### Puis, sans quoi rien ne change côté mobile

1. recompiler les APK : `.\construire_apk.ps1 -UrlApi https://metho-services.31.207.39.182.nip.io` ;
2. vider le bloc `<domain-config>` de `network_security_config.xml` (le fichier explique quoi
   retirer) ;
3. recompiler les applications web, republier, et prévenir les utilisateurs : **un APK déjà
   installé garde l'adresse compilée en lui** et continuera d'appeler en clair jusqu'à son
   remplacement ;
4. ajouter HSTS dans le VirtualHost.

---

## 8. Vérifications après mise en ligne

| Vérification | Adresse | Attendu |
|---|---|---|
| Site public | `/` | page d'accueil |
| Back office | `/admin` | redirection vers la connexion |
| API — documentation | `/api/doc` | interface Swagger |
| API — catalogue public | `/api/catalogue/formules` | JSON, sans jeton |
| API — connexion | `POST /api/auth/connexion` | jeton JWT |
| Page de téléchargement | `/telechargements` | les deux applications |
| Binaire servi | `/apk/metho-client.apk` | téléchargement, type `application/vnd.android.package-archive` |
| Application web client | `/mobile/client/` | écran de connexion |

Le type MIME du binaire se vérifie sans le télécharger :

```bash
curl -sI http://metho-services.31.207.39.182.nip.io/apk/metho-client.apk | grep -i content-type
```

Un type absent ou `text/html` signale que le `.htaccess` de `public/apk/` n'est pas pris en
compte — `AllowOverride All` manque dans le VirtualHost. Le fichier se télécharge quand même
sur la plupart des navigateurs, mais certains navigateurs mobiles l'affichent comme une page
illisible au lieu de lancer l'installation.

---

## 9. Journaux

| Quoi | Où |
|---|---|
| Erreurs applicatives | `var/log/prod.log` |
| Erreurs Apache | `/var/log/apache2/metho-services_error.log` |
| Accès Apache | `/var/log/apache2/metho-services_access.log` |

```bash
tail -f var/log/prod.log
```

En production, `APP_DEBUG=0` : une erreur affiche une page neutre et n'écrit le détail que
dans le journal. C'est là qu'il faut regarder — la page ne dira rien.
